<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Exceptions\HostRefusedSettings;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Models\Flow;

/**
 * Saves a flow's fences, and nothing else of the flow: in one transaction that reads the flow's row again for
 * update, compares the stamp the page read, checks the fences as the console checks them and saves through the model,
 * whose own check is the one way settings are written. The times are kept as stored.
 */
final class FenceWriting
{
    public const KEYS = ['limits', 'budget', 'chain_budget', 'breaker', 'time_limit', 'refused'];

    public const STALE = 'The fences of this flow have been changed since the page read them: read them again.';

    public const UNSOUND = 'The fences have problems.';

    public const APPLICATION = 'The application refused these fences.';

    public const OTHERS = "The flow's other settings have problems, so no fence can be saved: set them right with php artisan plexus:settings.";

    /**
     * What a save of the fences is made from: a hash of the fences' stored keys as the array cast reads them, in a fixed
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
            // The chain budget is kept when left out and taken away by a null, so a form without it cannot lift it.
            foreach ($settings as $key => $value) {
                if (! in_array($key, self::KEYS, true) || ($key === 'chain_budget' && $value !== null && ! array_key_exists($key, $fences))) {
                    $merged[$key] = $value;
                } elseif (isset($fences[$key])) {
                    $merged[$key] = self::keep($fences[$key], $value);
                }
            }
            foreach (self::KEYS as $key) {
                if (isset($fences[$key]) && ! array_key_exists($key, $merged)) {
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
                // A fault of a kept value, stored past the check: the model refuses the whole, and nothing is written.
                return [422, ['message' => self::OTHERS, 'problems' => ['settings' => $invalid->problems()]]];
            }

            return [200, ['saved' => true, 'stamp' => self::stamp($row->refresh())]];
        }, 3);
    }

    /**
     * The value sent for a fence key, with each part the page did not change replaced by the stored part. JavaScript
     * cannot tell 1.0 from 1, so an untouched number can come back retyped, and a flip of type alone is a change.
     * A list's entries are paired with equal stored ones as {@see ScheduleWriting} does.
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
     * What is wrong with the fences, by place: limits by index and field (an object of objects, so it is encoded as one
     * whatever the indexes), budget and breaker by field, `refused` by reason, the time limit and the chain budget as
     * lists; a sentence of a whole key or of a key that is no fence goes under `fences`.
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

        // A null takes the chain budget away, which the stored settings' own check would refuse.
        if (array_key_exists('chain_budget', $known) && $known['chain_budget'] === null) {
            unset($known['chain_budget']);
        }

        foreach (Settings::problems($known) as $sentence) {
            if (preg_match('/\Asettings\.(limits|budget|chain_budget|breaker|time_limit|refused)(\.|\z| )/', $sentence, $found) !== 1) {
                $grouped['fences'][] = $sentence;

                continue;
            }
            $key = $found[1];
            $rest = substr($sentence, strlen("settings.{$key}"));

            if ($key === 'time_limit' || $key === 'chain_budget') {
                $grouped[$key][] = $sentence;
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
