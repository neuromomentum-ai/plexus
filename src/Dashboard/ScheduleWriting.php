<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Exceptions\HostRefusedSettings;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;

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
            [$schedules, $known] = self::keep($schedules, $stored);

            $problems = self::problems($schedules, $known);
            [$misfits, $warnings] = self::misfits($row, $schedules, $known);
            foreach ($misfits as $index => $fields) {
                $problems[$index] = ($problems[$index] ?? []) + $fields;
            }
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

            return [200, ['saved' => true, 'stamp' => TriggerResource::stamp($row->refresh())] + ($warnings === [] ? [] : ['warnings' => (object) $warnings])];
        }, 3);
    }

    /**
     * Where a time that is new, changed or switched on does not fit what the newest version takes: its sentences by
     * place under `input.{path}`. And where it fits that, or the newest names no list, but not the active version's
     * list, the sentence that says so, by place. A time kept as stored, or whose input is no object, is not asked.
     *
     * @param  list<int>  $known
     * @return array{0: array<int, array<string, list<string>>>, 1: array<int, list<string>>}
     */
    private static function misfits(Flow $row, mixed $schedules, array $known): array
    {
        $newest = InputFields::newest($row);
        if ($newest === null || ! is_array($schedules) || ! array_is_list($schedules)) {
            return [[], []];
        }
        $fields = is_array($newest->graph) ? InputFields::of($newest->graph) : null;
        $active = $row->active_version_id === null || (int) $row->active_version_id === $newest->getKey()
            ? null
            : Version::query()->whereKey($row->active_version_id)->first(['id', 'number', 'graph']);
        $runs = $active === null || ! is_array($active->graph) ? null : InputFields::of($active->graph);
        if ($fields === null && $runs === null) {
            return [[], []];
        }

        $misfits = [];
        $warnings = [];
        foreach ($schedules as $index => $entry) {
            $input = is_array($entry) ? ($entry['input'] ?? null) : null;
            if (in_array($index, $known, true) || ! is_array($input) || ($input !== [] && array_is_list($input))) {
                continue;
            }
            $problems = $fields === null ? [] : InputFields::misfits($fields, $input);
            foreach ($problems as $path => $sentences) {
                $misfits[$index]["input.{$path}"] = $sentences;
            }
            $older = $problems === [] && $runs !== null ? InputFields::misfits($runs, $input) : [];
            if ($older !== []) {
                $warnings[$index][] = "Version {$active->number}, which runs now, does not take this: ".InputFields::sentences($older)
                    .". This time's runs are refused until version {$newest->number} is activated.";
            }
        }

        return [$misfits, $warnings];
    }

    /**
     * The list sent, each entry equal to a stored one as the page was given it ({@see TriggerResource::asRead()}) put
     * back as stored, and the input of one only switched off, since JavaScript rounds big numbers and moves
     * integer-like keys; and the places of both. A stored entry stands for at most one.
     *
     * @param  list<array<mixed>>  $stored
     * @return array{0: mixed, 1: list<int>}
     */
    private static function keep(mixed $schedules, array $stored): array
    {
        if (! is_array($schedules) || ! array_is_list($schedules)) {
            return [$schedules, []];
        }

        $read = array_map(fn (array $entry) => self::canonical(TriggerResource::asRead($entry)), $stored);
        $known = [];
        foreach ($schedules as $index => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $at = array_search(self::canonical($entry), $read, true);
            if ($at !== false) {
                $schedules[$index] = $stored[$at];
            } elseif (($entry['on'] ?? null) === false) {
                $at = array_search(self::canonical(['on' => true] + $entry), $read, true);
                if ($at !== false) {
                    $schedules[$index]['input'] = $stored[$at]['input'] ?? null;
                }
            }
            if ($at !== false) {
                $known[] = $index;
                unset($read[$at]);
            }
        }

        return [$schedules, $known];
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
     * What is wrong with a list, by place and field: `{i: {field: [sentence]}}`, a list-level sentence under
     * `schedules`, each sentence whole. A time that is off is asked what one that is on is, save at the $known places,
     * where it is stored so.
     *
     * @param  list<int>  $known
     * @return array<int|string, array<string, list<string>>>
     */
    public static function problems(mixed $schedules, array $known = []): array
    {
        if (is_array($schedules)) {
            foreach ($schedules as $index => $entry) {
                if (is_array($entry) && ($entry['on'] ?? null) === false && ! in_array($index, $known, true)) {
                    $schedules[$index]['on'] = true;
                }
            }
        }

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
