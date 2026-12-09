<?php

namespace NeuroMomentum\Plexus\Queued;

/**
 * A five-field cron expression said in words, for the expressions a person writes (a time of day, days of the week,
 * days of the month, every N minutes or hours); null for any other, which the dashboard shows as it is written. Pure,
 * and never throws.
 */
final class CronWords
{
    private const MINUTE_STEPS = [2, 3, 4, 5, 6, 10, 12, 15, 20, 30];

    private const HOUR_STEPS = [2, 3, 4, 6, 8, 12];

    /** Monday first: the position of each day in the words. */
    private const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    private const NAMES = ['SUN' => 7, 'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6];

    public static function of(string $cron): ?string
    {
        $fields = explode(' ', $cron);
        if (count($fields) !== 5) {
            return null;
        }

        [$minute, $hour, $dom, $month, $dow] = $fields;
        if ($month !== '*') {
            return null;
        }

        if ($dom !== '*' && $dow !== '*') {
            return null;
        }

        if ($dom === '*' && $dow === '*') {
            return self::daily($minute, $hour);
        }

        $m = self::number($minute, 0, 59);
        $hours = self::numbers($hour, 0, 23);
        if ($m === null || $hours === null) {
            return null;
        }
        $at = self::at($m, $hours);

        if ($dom === '*') {
            $days = self::weekdays($dow);

            return $days === null ? null : 'Every '.self::dayWords($days)." at {$at}";
        }

        $doms = self::numbers($dom, 1, 31);
        if ($doms === null) {
            return null;
        }

        return (count($doms) === 1 ? 'On day ' : 'On days ').self::join(array_map('strval', $doms))." of every month at {$at}";
    }

    private static function daily(string $minute, string $hour): ?string
    {
        if ($hour === '*') {
            if ($minute === '*' || $minute === '*/1') {
                return 'Every minute';
            }
            if (($step = self::step($minute, self::MINUTE_STEPS)) !== null) {
                return $step === 1 ? 'Every minute' : "Every {$step} minutes";
            }

            return ($m = self::number($minute, 0, 59)) === null ? null : self::everyHour($m);
        }

        if (($m = self::number($minute, 0, 59)) === null) {
            return null;
        }

        if ($hour === '*/1') {
            return self::everyHour($m);
        }

        if (($step = self::step($hour, self::HOUR_STEPS)) !== null) {
            return "Every {$step} hours, ".($m === 0 ? 'on the hour' : "at {$m} past");
        }

        $hours = self::numbers($hour, 0, 23);

        return $hours === null ? null : 'Every day at '.self::at($m, $hours);
    }

    private static function everyHour(int $minute): string
    {
        return 'Every hour, '.($minute === 0 ? 'on the hour' : "at {$minute} past");
    }

    /** N of `*` and a slash and N, when N is one of the allowed steps or 1. */
    private static function step(string $field, array $allowed): ?int
    {
        if (preg_match('/\A\*\/([1-9]\d?)\z/', $field, $found) !== 1) {
            return null;
        }
        $n = (int) $found[1];

        return $n === 1 || in_array($n, $allowed, true) ? $n : null;
    }

    private static function number(string $field, int $min, int $max): ?int
    {
        if (preg_match('/\A\d{1,2}\z/', $field) !== 1) {
            return null;
        }
        $n = (int) $field;

        return $n >= $min && $n <= $max ? $n : null;
    }

    /** A list of numbers as a set, ascending, or null. @return list<int>|null */
    private static function numbers(string $field, int $min, int $max): ?array
    {
        $set = [];
        foreach (explode(',', $field) as $item) {
            if (($n = self::number($item, $min, $max)) === null) {
                return null;
            }
            $set[$n] = $n;
        }
        sort($set);

        return array_values($set);
    }

    /** The days of the week of a field, as numbers 1 (Monday) to 7 (Sunday), ascending, or null. @return list<int>|null */
    private static function weekdays(string $field): ?array
    {
        $set = [];
        foreach (explode(',', $field) as $item) {
            $ends = explode('-', $item);
            if (count($ends) > 2) {
                return null;
            }
            $low = self::raw($ends[0]);
            $high = count($ends) === 2 ? self::raw($ends[1]) : $low;
            if ($low === null || $high === null || $low > $high) {
                return null;
            }
            // 0 and 7 are both Sunday, so 0-6 is the whole week and 5-7 ends on Sunday.
            for ($d = $low; $d <= $high; $d++) {
                $set[$d === 0 ? 7 : $d] = true;
            }
        }
        $days = array_keys($set);
        sort($days);

        return $days;
    }

    /** A day of the week as the field writes it, 0 to 7, the names Sunday as 0. */
    private static function raw(string $item): ?int
    {
        if (preg_match('/\A\d{1,2}\z/', $item) === 1) {
            return (int) $item <= 7 ? (int) $item : null;
        }

        $name = self::NAMES[strtoupper($item)] ?? null;

        return $name === 7 ? 0 : $name;
    }

    /** @param list<int> $days */
    private static function dayWords(array $days): string
    {
        if (count($days) === 7) {
            return 'day';
        }

        if (count($days) >= 3 && end($days) - $days[0] === count($days) - 1) {
            return self::DAYS[$days[0]].' to '.self::DAYS[end($days)];
        }

        return self::join(array_map(fn (int $d) => self::DAYS[$d], $days));
    }

    /** @param list<int> $hours */
    private static function at(int $minute, array $hours): string
    {
        return self::join(array_map(fn (int $h) => sprintf('%02d:%02d', $h, $minute), $hours));
    }

    /** @param list<string> $items */
    private static function join(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? $last : implode(', ', $items).' and '.$last;
    }
}
