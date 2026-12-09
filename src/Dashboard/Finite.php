<?php

namespace NeuroMomentum\Plexus\Dashboard;

/**
 * JSON has no infinity: a body such as `1e999` is read as INF, and an answer that echoes it cannot be encoded.
 * An endpoint that takes a graph from a body asks this of the decoded graph before it uses it.
 */
final class Finite
{
    /** True unless a float anywhere in the decoded value is INF, -INF or NAN. */
    public static function holds(mixed $value): bool
    {
        if (is_float($value)) {
            return is_finite($value);
        }
        if (is_array($value)) {
            foreach ($value as $inner) {
                if (! self::holds($inner)) {
                    return false;
                }
            }
        }

        return true;
    }
}
