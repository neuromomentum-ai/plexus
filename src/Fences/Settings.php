<?php

namespace NeuroMomentum\Plexus\Fences;

use Cron\CronExpression;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Triggers\Mode;

/** The shape of a flow's settings, checked where they enter: the console and a flow file's import. */
final class Settings
{
    private const KEYS = ['limits', 'budget', 'chain_budget', 'breaker', 'time_limit', 'schedules', 'refused', 'trigger'];

    public const MAX_SCHEDULES = 50;

    /** What an entry's name must match: 1 to 64 letters, digits, - or _. */
    public const SCHEDULE_NAME = '/\A[A-Za-z0-9_-]{1,64}\z/';

    private const SCHEDULE_KEYS = ['name', 'cron', 'timezone', 'input', 'on'];

    /** The most characters of an entry's expression, and of the timezone of one that is off. */
    private const MAX_TEXT = 100;

    private const REASONS = ['rate', 'budget', 'resting', 'unpriced'];

    private const TRIGGER_KEYS = ['listens', 'mode'];

    /** @return list<string> every fault, none when the settings are sound */
    public static function problems(array $settings): array
    {
        return array_column(self::faults($settings), 'sentence');
    }

    /**
     * Every fault with its place: the keys and indexes that lead to it, as ['limits', 0, 'max'].
     *
     * @return list<array{at: list<string|int>, sentence: string}>
     */
    public static function faults(array $settings): array
    {
        $faults = [];

        foreach (array_keys($settings) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                $faults[] = self::fault([$key], 'is not a known key');
            }
        }

        if (array_key_exists('limits', $settings)) {
            array_push($faults, ...self::limits($settings['limits']));
        }
        if (array_key_exists('budget', $settings)) {
            array_push($faults, ...self::budget($settings['budget']));
        }
        if (array_key_exists('chain_budget', $settings) && ! self::aboveNothing($settings['chain_budget'])) {
            $faults[] = self::fault(['chain_budget'], 'must be a number above 0');
        }
        if (array_key_exists('breaker', $settings)) {
            array_push($faults, ...self::breaker($settings['breaker']));
        }
        if (array_key_exists('time_limit', $settings)) {
            $limit = $settings['time_limit'];
            if (! is_int($limit) || $limit < 1 || $limit > 600) {
                $faults[] = self::fault(['time_limit'], 'must be an integer from 1 to 600');
            }
        }
        if (array_key_exists('schedules', $settings)) {
            array_push($faults, ...self::schedules($settings['schedules']));
        }
        if (array_key_exists('refused', $settings)) {
            array_push($faults, ...self::refused($settings['refused']));
        }
        if (array_key_exists('trigger', $settings)) {
            array_push($faults, ...self::trigger($settings['trigger']));
        }

        return $faults;
    }

    /**
     * @param  list<string|int>  $at
     * @return array{at: list<string|int>, sentence: string}
     */
    private static function fault(array $at, string $wrong): array
    {
        return ['at' => $at, 'sentence' => 'settings.'.implode('.', $at)." {$wrong}"];
    }

    /**
     * The settings as a file writes them: PHP reads {} as [], so every map the settings hold (see Flow::JSON_MAPS) is
     * written back as an object when it is empty, as the row stores it.
     */
    public static function written(?array $settings): array|\stdClass
    {
        return Json::objectsAt($settings ?? [], Flow::JSON_MAPS['settings']);
    }

    /** @return list<array{at: list<string|int>, sentence: string}> */
    private static function schedules(mixed $schedules): array
    {
        if (! is_array($schedules) || ! array_is_list($schedules)) {
            return [self::fault(['schedules'], 'must be a list')];
        }
        if (count($schedules) > self::MAX_SCHEDULES) {
            return [self::fault(['schedules'], 'must hold at most '.self::MAX_SCHEDULES.' entries')];
        }

        $faults = [];
        $names = [];
        foreach ($schedules as $index => $entry) {
            $at = ['schedules', $index];
            // [] is what {} reads as: an object that lacks all five.
            if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                $faults[] = self::fault($at, 'must be an object');

                continue;
            }
            foreach (array_keys($entry) as $key) {
                if (! in_array($key, self::SCHEDULE_KEYS, true)) {
                    $faults[] = self::fault([...$at, $key], 'is not a known key');
                }
            }

            $name = $entry['name'] ?? null;
            if (! is_string($name) || preg_match(self::SCHEDULE_NAME, $name) !== 1) {
                $faults[] = self::fault([...$at, 'name'], 'must be 1 to 64 letters, digits, - or _');
            } elseif (isset($names[strtolower($name)])) {
                $faults[] = self::fault([...$at, 'name'], "is already the name of settings.schedules.{$names[strtolower($name)]}, whatever the case of its letters");
            } else {
                $names[strtolower($name)] = $index;
            }

            foreach (($entry['on'] ?? null) === false ? self::texts($entry) : self::times($entry) as [$field, $wrong]) {
                $faults[] = self::fault([...$at, $field], $wrong);
            }

            $input = $entry['input'] ?? null;
            if (! is_array($input) || ($input !== [] && array_is_list($input))) {
                $faults[] = self::fault([...$at, 'input'], 'must be an object');
            }

            if (! is_bool($entry['on'] ?? null)) {
                $faults[] = self::fault([...$at, 'on'], 'must be true or false');
            }
        }

        return $faults;
    }

    /** @return list<array{0: string, 1: string}> by field, what keeps this host from reading the expression and the timezone of an entry */
    private static function times(array $entry): array
    {
        $faults = [];

        $cron = $entry['cron'] ?? null;
        if (! is_string($cron) || mb_strlen($cron, 'UTF-8') > self::MAX_TEXT || preg_match('/\A\S+(?: \S+){4}\z/', $cron) !== 1) {
            $faults[] = ['cron', 'must be five fields with one space between them, at most '.self::MAX_TEXT.' characters'];
        } elseif (! self::accepts($cron)) {
            $faults[] = ['cron', 'is not a cron expression the cron library accepts'];
        }

        $zone = $entry['timezone'] ?? null;
        if (! is_string($zone) || ! in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
            $faults[] = ['timezone', 'must be a timezone identifier, as Europe/Vilnius or UTC'];
        }

        return $faults;
    }

    /** @return list<array{0: string, 1: string}> by field, what is wrong in `cron` and `timezone` of an off entry, which this host need not read */
    private static function texts(array $entry): array
    {
        $faults = [];
        foreach (['cron', 'timezone'] as $key) {
            $text = $entry[$key] ?? null;
            if (! is_string($text) || ! mb_check_encoding($text, 'UTF-8') || mb_strlen($text, 'UTF-8') > self::MAX_TEXT) {
                $faults[] = [$key, 'must be a UTF-8 string of at most '.self::MAX_TEXT.' characters'];
            }
        }

        return $faults;
    }

    /** Whatever the library throws, not only its own exception, is "not accepted". */
    private static function accepts(string $cron): bool
    {
        try {
            new CronExpression($cron);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<array{at: list<string|int>, sentence: string}> */
    private static function limits(mixed $limits): array
    {
        if (! is_array($limits) || ! array_is_list($limits)) {
            return [self::fault(['limits'], 'must be a list')];
        }

        $faults = [];
        foreach ($limits as $index => $limit) {
            $at = ['limits', $index];
            if (! is_array($limit)) {
                $faults[] = self::fault($at, 'must be an object');

                continue;
            }
            if (! is_string($limit['name'] ?? null) || $limit['name'] === '') {
                $faults[] = self::fault([...$at, 'name'], 'must be a non-empty string');
            }
            foreach (['max', 'per_hours'] as $key) {
                if (! is_int($limit[$key] ?? null) || $limit[$key] < 1) {
                    $faults[] = self::fault([...$at, $key], 'must be an integer of at least 1');
                }
            }
            if (! in_array($limit['by'] ?? null, ['caller', 'thread'], true)) {
                $faults[] = self::fault([...$at, 'by'], 'must be caller or thread');
            }
            if (isset($limit['tag']) && ! is_string($limit['tag'])) {
                $faults[] = self::fault([...$at, 'tag'], 'must be a string');
            }
        }

        return $faults;
    }

    /** Whether a value is a number above 0: an int or a float, never a string of one. */
    public static function aboveNothing(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && $value > 0;
    }

    /** @return list<array{at: list<string|int>, sentence: string}> */
    private static function budget(mixed $budget): array
    {
        if (! is_array($budget)) {
            return [self::fault(['budget'], 'must be an object')];
        }

        $faults = [];
        foreach (['day', 'month', 'usd_rate'] as $key) {
            $value = $budget[$key] ?? null;
            if (! self::aboveNothing($value)) {
                $faults[] = self::fault(['budget', $key], 'must be a number above 0');
            }
        }
        if (! is_string($budget['currency'] ?? null) || $budget['currency'] === '') {
            $faults[] = self::fault(['budget', 'currency'], 'must be a non-empty string');
        }

        return $faults;
    }

    /** @return list<array{at: list<string|int>, sentence: string}> */
    private static function breaker(mixed $breaker): array
    {
        if (! is_array($breaker)) {
            return [self::fault(['breaker'], 'must be an object')];
        }

        $faults = [];
        foreach (['failures', 'window_minutes', 'rest_minutes'] as $key) {
            if (! is_int($breaker[$key] ?? null) || $breaker[$key] < 1) {
                $faults[] = self::fault(['breaker', $key], 'must be an integer of at least 1');
            }
        }

        return $faults;
    }

    /** @return list<array{at: list<string|int>, sentence: string}> */
    private static function refused(mixed $refused): array
    {
        if (! is_array($refused)) {
            return [self::fault(['refused'], 'must be an object')];
        }

        $faults = [];
        foreach ($refused as $reason => $text) {
            if (! in_array($reason, self::REASONS, true)) {
                $faults[] = self::fault(['refused', $reason], 'is not a known reason');
            } elseif (! is_string($text)) {
                $faults[] = self::fault(['refused', $reason], 'must be a string');
            }
        }

        return $faults;
    }

    /** @return list<array{at: list<string|int>, sentence: string}> */
    private static function trigger(mixed $trigger): array
    {
        // [] is what {} reads as: an object that lacks both.
        if (! is_array($trigger) || ($trigger !== [] && array_is_list($trigger))) {
            return [self::fault(['trigger'], 'must be an object')];
        }

        $faults = [];
        foreach (array_keys($trigger) as $key) {
            if (! in_array($key, self::TRIGGER_KEYS, true)) {
                $faults[] = self::fault(['trigger', $key], 'is not a known key');
            }
        }
        if (! is_string($trigger['listens'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $trigger['listens']) !== 1) {
            $faults[] = self::fault(['trigger', 'listens'], 'must be 64 hexadecimal characters');
        }
        if (! in_array($trigger['mode'] ?? null, Mode::ALL, true)) {
            $faults[] = self::fault(['trigger', 'mode'], 'must be on, off or trial');
        }

        return $faults;
    }
}
