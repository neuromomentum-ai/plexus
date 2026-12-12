<?php

namespace NeuroMomentum\Plexus\Nodes;

/** A length of time as a node's config writes it: a whole number and a unit, as "2 hours". */
final class Duration
{
    public const UNITS = ['minute' => 60, 'hour' => 3600, 'day' => 86400];

    /**
     * The length in seconds, or null when $value is not a string of that form with a unit among $units. The bounds are
     * the caller's.
     *
     * @param  list<string>  $units  keys of UNITS
     */
    public static function seconds(mixed $value, array $units): ?int
    {
        if (! is_string($value) || preg_match('/^([1-9][0-9]{0,5})\s+(minute|hour|day)s?$/D', trim($value), $match) !== 1) {
            return null;
        }

        return in_array($match[2], $units, true) ? (int) $match[1] * self::UNITS[$match[2]] : null;
    }
}
