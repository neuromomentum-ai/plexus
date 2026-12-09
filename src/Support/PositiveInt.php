<?php

namespace NeuroMomentum\Plexus\Support;

/**
 * Reads a config value that must be a positive whole number: anything else is no setting, and the caller's default
 * stands. An option row, a JSON number or a PHP file may give a whole number as a float (30.0), so a float with no
 * fraction is that number; one with a fraction is no setting.
 */
final class PositiveInt
{
    /**
     * A positive whole number from a config value: an int, a string of digits (spaces around them allowed), or a
     * finite float with no fraction that is at least 1 and fits an int. Anything else is null.
     */
    public static function of(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^\s*\d+\s*$/', $value)) {
            $value = (int) $value;
        }

        // (float) PHP_INT_MAX is 2^63, which does not fit an int, so the float must be below it.
        if (is_float($value) && is_finite($value) && $value >= 1.0 && $value < (float) PHP_INT_MAX && floor($value) === $value) {
            return (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : null;
    }
}
