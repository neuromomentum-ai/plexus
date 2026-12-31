<?php

namespace NeuroMomentum\Plexus\Support;

use Carbon\Carbon;

/** A time given as ISO 8601 text, as a flow file and a flow's settings hold one. */
final class IsoTime
{
    /**
     * Whether a text is an ISO 8601 date-time with a date that exists. A date alone is not one, nor is a time a
     * timestamp column cannot hold (MySQL and MariaDB: 1970-01-01 00:00:01 to 2038-01-19 03:14:07 UTC).
     */
    public static function reads(string $time): bool
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/D', $time, $parts) !== 1) {
            return false;
        }
        try {
            $parsed = Carbon::parse($time);
        } catch (\Throwable) {
            return false;
        }

        // An impossible date (the 30th of February) would roll over into another; it is refused instead.
        return $parsed->format('Y-m-d') === $parts[1]
            && $parsed->getTimestamp() >= 1 && $parsed->getTimestamp() <= 2147483647;
    }
}
