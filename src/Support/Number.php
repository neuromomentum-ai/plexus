<?php

namespace NeuroMomentum\Plexus\Support;

final class Number
{
    /** An int, a finite float, or a numeric string as its number; null for anything else. */
    public static function finite(mixed $value): int|float|null
    {
        if (is_string($value) && is_numeric($value)) {
            $value += 0;
        }

        return (is_int($value) || (is_float($value) && is_finite($value))) ? $value : null;
    }
}
