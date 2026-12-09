<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Exceptions\HostRefusedSettings;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Models\Flow;

/**
 * Saves a flow's five fences, and nothing else of the flow: in one transaction that reads the flow's row again for
 * update, compares the stamp the page read, checks the fences as the console checks them and saves through the model,
 * whose own check is the one way settings are written. The times are kept as stored.
 */
final class FenceWriting
{
    public const KEYS = ['limits', 'budget', 'breaker', 'time_limit', 'refused'];

    public const STALE = 'The fences of this flow have been changed since the page read them: read them again.';

    public const UNSOUND = 'The fences have problems.';

    public const APPLICATION = 'The application refused these fences.';

    public const OTHERS = "The flow's other settings have problems, so no fence can be saved: set them right with php artisan plexus:settings.";

    /**
     * What a save of the fences is made from: a hash of the five stored keys as the array cast reads them, in a fixed
     * order, and of nothing else, so that a time, or an activation, does not make a save stale.
     * serialize() never throws, for a value written past every check (INF) as for any other.
     */
    public static function stamp(Flow $flow): string
    {
        $settings = is_array($flow->settings) ? $flow->settings : [];

        return hash('sha256', serialize(array_map(fn (string $key) => $settings[$key] ?? null, self::KEYS)));
    }

    /** @return array{0: int, 1: array<string, mixed>} the status and the answer */
    public function save(Flow $flow, mixed $fences, string $stamp): array
    {
        return (new Flow)->getConnection()->transaction(function () use ($flow, $fences, $stamp) {
            $row = Flow::query()->whereKey($flow->getKey())->lockForUpdate()->first();
            if ($row === null) {
                return [404, ['message' => 'Not found.']];
            }

            if (! hash_equals(self::stamp($row), $stamp)) {
                return [409, ['message' => self::STALE]];
            }

            $problems = self::problems($fences);
            if ($problems !== []) {
                return [422, ['message' => self::UNSOUND, 'problems' => (object) $problems]];
            }

            $settings = is_array($row->settings) ? $row->settings : [];
            $merged = [];
            // A key that stood stays where it stood, one the body gives anew goes last, and one it leaves out is gone.
            foreach ($settings as $key => $value) {
                if (! in_array($key, self::KEYS, true)) {
                    $merged[$key] = $value;
                } elseif (array_key_exists($key, $fences)) {
                    $merged[$key] = self::keep($fences[$key], $value);
                }
            }
            foreach (self::KEYS as $key) {
                if (array_key_exists($key, $fences) && ! array_key_exists($key, $merged)) {
                    $merged[$key] = $fences[$key];
                }
            }

            $row->settings = $merged;
            try {
                $row->save();
            } catch (HostRefusedSettings $refused) {
                // The host's own check refused them: its sentences, told apart from the package's faults.
                return [422, ['message' => self::APPLICATION, 'problems' => ['application' => $refused->problems()]]];
            } catch (InvalidSettings $invalid) {
                // A fault of the times, stored past the check: the model refuses the whole, and nothing is written.
                return [422, ['message' => self::OTHERS, 'problems' => ['settings' => $invalid->problems()]]];
            }

            return [200, ['saved' => true, 'stamp' => self::stamp($row->refresh())]];
        }, 3);
    }

    /**
     * The value sent for a fence key, with every part of it that the page did not change, in the page's terms
     * ({@see ScheduleWriting::canonical()}), replaced by the stored part as PHP holds it: the page reads JSON in
     * JavaScript, which cannot tell 1.0 from 1, so what it sends back of a part it did not touch is not always what is
     * stored, and a flip of a number's type alone is a change. A field of an object is kept at any depth, by its name.
     * An entry of a list is kept whole or stored as sent, never part by part: each sent entry is paired with a stored
     * entry equal to it, each stored entry standing for at most one, as {@see ScheduleWriting} pairs the times, so a
     * list that lost or gained an entry, or was reordered, keeps what stands unchanged and an entry that differs is
     * stored as the browser sends it, with no recursion into it. An empty list, and a list met by an object, are
     * stored as sent, since they share no entry with it. What differs, or is not stored, is kept as sent, in the order
     * sent.
     */
    private static function keep(mixed $sent, mixed $stored): mixed
    {
        if (ScheduleWriting::canonical($sent) === ScheduleWriting::canonical($stored)) {
            return $stored;
        }
        if (! is_array($sent) || ! is_array($stored)) {
            return $sent;
        }
        $listed = fn (array $value) => $value !== [] && array_is_list($value);
        if ($listed($sent) || $listed($stored)) {
            if (! $listed($sent) || ! $listed($stored)) {
                return $sent;
            }
            $read = array_map(ScheduleWriting::canonical(...), $stored);
            foreach ($sent as $index => $entry) {
                $at = array_search(ScheduleWriting::canonical($entry), $read, true);
                if ($at !== false) {
                    $sent[$index] = $stored[$at];
                    unset($read[$at]);
                }
            }

            return $sent;
        }
        foreach ($sent as $at => $part) {
            if (array_key_exists($at, $stored)) {
                $sent[$at] = self::keep($part, $stored[$at]);
            }
        }

        return $sent;
    }

    /**
     * What is wrong with the fences, by place and field as the library's documents' problems are: limits by index and
     * field (an object of objects, so that it is encoded as one whatever the indexes), budget and breaker by field, the time limit as a list, refused by reason; a sentence of a whole key or of
     * a key that is no fence under `fences`; each sentence whole.
     *
     * @return array<string, mixed>
     */
    public static function problems(mixed $fences): array
    {
        if (! is_array($fences) || ($fences !== [] && array_is_list($fences))) {
            return ['fences' => ['fences must be an object']];
        }

        $grouped = [];
        $known = [];
        foreach ($fences as $key => $value) {
            if (in_array($key, self::KEYS, true)) {
                $known[$key] = $value;
            } else {
                $grouped['fences'][] = "settings.{$key} is not a fence of the flow";
            }
        }

        foreach (Settings::problems($known) as $sentence) {
            if (preg_match('/\Asettings\.(limits|budget|breaker|time_limit|refused)(\.|\z| )/', $sentence, $found) !== 1) {
                $grouped['fences'][] = $sentence;

                continue;
            }
            $key = $found[1];
            $rest = substr($sentence, strlen("settings.{$key}"));

            if ($key === 'time_limit') {
                $grouped['time_limit'][] = $sentence;
            } elseif ($key === 'limits' && preg_match('/\A\.(\d+)( must be an object\z|\.)/', $rest, $at) === 1) {
                $index = (int) $at[1];
                if ($at[2] !== '.') {
                    $grouped['limits'][$index]['entry'][] = $sentence;
                } else {
                    $field = strtok(substr($rest, strlen(".{$index}.")), ' ');
                    $grouped['limits'][$index][(string) $field][] = $sentence;
                }
            } elseif ($key === 'refused' && str_starts_with($rest, '.')) {
                $reason = substr($rest, 1);
                foreach ([' is not a known reason', ' must be a string'] as $tail) {
                    if (str_ends_with($reason, $tail)) {
                        $reason = substr($reason, 0, -strlen($tail));
                        break;
                    }
                }
                $grouped['refused'][$reason][] = $sentence;
            } elseif (($key === 'budget' || $key === 'breaker') && str_starts_with($rest, '.')) {
                $grouped[$key][(string) strtok(substr($rest, 1), ' ')][] = $sentence;
            } else {
                // The whole key's own: "settings.limits must be a list", "settings.budget must be an object".
                $grouped['fences'][] = $sentence;
            }
        }

        // By index as an object, from the first limit on: a run of faults at 0..n would be encoded as a list.
        if (isset($grouped['limits'])) {
            $grouped['limits'] = (object) array_map(fn (array $row) => (object) $row, $grouped['limits']);
        }

        return $grouped;
    }
}
