<?php

namespace NeuroMomentum\Plexus\Http;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * How the dashboard's lists check the parameters they share, so the runs list and the conversations list cannot
 * drift: which are given, the page, a day and the time a day bounds, and the sentences that refuse them.
 */
final class ListParameters
{
    /**
     * Applies each of the named parameters that is given, in order; the name of the first not allowed, or null.
     * An empty value is no filter, as an absent one; any other that is not a string is not allowed.
     *
     * @param  list<string>  $names
     * @param  callable(string, string): bool  $apply  narrows by one parameter; false when its value is not allowed
     */
    public static function walk(Request $request, array $names, callable $apply): ?string
    {
        foreach ($names as $name) {
            $given = $request->query($name);

            if ($given === null || $given === '') {
                continue;
            }

            if (! is_string($given) || ! $apply($name, $given)) {
                return $name;
            }
        }

        return null;
    }

    /** A page number, or null when the value is not a whole number of 1 or more. */
    public static function page(string $value): ?int
    {
        $digits = ltrim($value, '0');
        if (! ctype_digit($value) || $digits === '') {
            return null;
        }

        // Past any page that could hold a row, yet an offset that stays an integer.
        return strlen($digits) > 9 ? 999999999 : (int) $digits;
    }

    /** A day written YYYY-MM-DD, as a UTC time; null when it is not one. */
    public static function day(string $value): ?CarbonImmutable
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $part) !== 1 || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC') ?: null;
    }

    /** The first or last second of a UTC day, as the application's zone stores a time. */
    public static function edge(CarbonImmutable $day, bool $from): string
    {
        return ($from ? $day->startOfDay() : $day->endOfDay())->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    /** The sentence that refuses a parameter these share, or null for another. */
    public static function sentence(string $name): ?string
    {
        return match ($name) {
            'from', 'to' => $name.' must be a date as YYYY-MM-DD.',
            'page' => 'page must be a whole number of 1 or more.',
            default => null,
        };
    }
}
