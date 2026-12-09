<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Exceptions\HostRefusedSettings;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Models\Flow;

/**
 * Saves a flow's list of times, and nothing else of the flow: in one transaction that reads the flow's row again for
 * update, compares the stamp the page read, checks the list as the console checks it and saves through the model, whose
 * own check is the one way settings are written.
 */
final class ScheduleWriting
{
    public const STALE = 'The times of this flow have been changed since the page read them: read them again.';

    public const UNSOUND = 'The times have problems.';

    public const APPLICATION = 'The application refused these times.';

    public const NO_OBJECT = 'A time of this flow is stored as something other than an object, so no time can be saved here: set them right with php artisan plexus:settings.';

    public const OTHERS = "The flow's other settings have problems, so no time can be saved: set them right with php artisan plexus:settings.";

    /** @return array{0: int, 1: array<string, mixed>} the status and the answer */
    public function save(Flow $flow, mixed $schedules, string $stamp): array
    {
        return (new Flow)->getConnection()->transaction(function () use ($flow, $schedules, $stamp) {
            $row = Flow::query()->whereKey($flow->getKey())->lockForUpdate()->first();
            if ($row === null) {
                return [404, ['message' => 'Not found.']];
            }

            if (! hash_equals(TriggerResource::stamp($row), $stamp)) {
                return [409, ['message' => self::STALE]];
            }

            $settings = is_array($row->settings) ? $row->settings : [];
            $stored = $settings['schedules'] ?? null;
            $stored = is_array($stored) ? array_values($stored) : [];
            foreach ($stored as $entry) {
                if (! is_array($entry)) {
                    // The page was never given it, so a save from the page would drop it unseen.
                    return [422, ['message' => self::NO_OBJECT]];
                }
            }
            $schedules = self::keep($schedules, $stored);

            $problems = self::problems($schedules);
            if ($problems !== []) {
                return [422, ['message' => self::UNSOUND, 'problems' => (object) $problems]];
            }

            // PHP's spread replaces `schedules` where it stands and adds it last to settings that held none.
            $row->settings = [...$settings, 'schedules' => $schedules];
            try {
                $row->save();
            } catch (HostRefusedSettings $refused) {
                // The host's own check refused them: its sentences, told apart from the package's faults.
                return [422, ['message' => self::APPLICATION, 'problems' => ['application' => $refused->problems()]]];
            } catch (InvalidSettings $invalid) {
                // A fault of another key, stored past the check: the model refuses the whole, and nothing is written.
                return [422, ['message' => self::OTHERS, 'problems' => ['settings' => $invalid->problems()]]];
            }

            return [200, ['saved' => true, 'stamp' => TriggerResource::stamp($row->refresh())]];
        }, 3);
    }

    /**
     * The list sent, with each entry that is a stored entry as the page was given it ({@see TriggerResource::asRead()})
     * replaced by that stored entry, byte for byte as PHP holds it: the page reads JSON in JavaScript, which rounds a
     * whole number above 2^53 and puts an object's integer-like keys first, so what it sends back of an entry it did not
     * change is not what is stored. Each stored entry stands for at most one sent; any other entry is kept as sent.
     *
     * @param  list<array<mixed>>  $stored
     */
    private static function keep(mixed $schedules, array $stored): mixed
    {
        if (! is_array($schedules) || ! array_is_list($schedules)) {
            return $schedules;
        }

        $read = array_map(fn (array $entry) => self::canonical(TriggerResource::asRead($entry)), $stored);
        foreach ($schedules as $index => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $at = array_search(self::canonical($entry), $read, true);
            if ($at !== false) {
                $schedules[$index] = $stored[$at];
                unset($read[$at]);
            }
        }

        return $schedules;
    }

    /**
     * A value as JavaScript tells it apart once it has gone through JSON: an object is an array whatever its keys'
     * order (`{}` is `[]`), and a number is a float, whether written whole or not. A text is never a number.
     */
    public static function canonical(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (is_int($value)) {
            return (float) $value;
        }
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        ksort($value, SORT_STRING);

        return $value;
    }

    /**
     * What is wrong with a list, by place and field as the library's documents' problems are: `{i: {field: [sentence]}}`,
     * a list-level sentence under `schedules`, each sentence whole.
     *
     * @return array<int|string, array<string, list<string>>>
     */
    public static function problems(mixed $schedules): array
    {
        $grouped = [];
        foreach (Settings::problems(['schedules' => $schedules]) as $sentence) {
            if (preg_match('/\Asettings\.schedules\.(\d+)( must be an object\z|\.)/', $sentence, $found) !== 1) {
                $grouped['schedules'][] = $sentence;

                continue;
            }
            $index = (int) $found[1];
            if ($found[2] !== '.') {
                $grouped[$index]['entry'][] = $sentence;

                continue;
            }
            $rest = substr($sentence, strlen("settings.schedules.{$index}."));
            $unknown = ' is not a known key';
            $field = str_ends_with($rest, $unknown) ? substr($rest, 0, -strlen($unknown)) : strtok($rest, ' ');
            $grouped[$index][(string) $field][] = $sentence;
        }

        return $grouped;
    }
}
