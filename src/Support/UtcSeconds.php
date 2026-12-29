<?php

namespace NeuroMomentum\Plexus\Support;

use Carbon\CarbonInterface;

/** An instant in UTC, to the second: `of` ends it in Z, `withOffset` in +00:00, and `stored` is a column's text. */
final class UtcSeconds
{
    public static function of(?CarbonInterface $at): ?string
    {
        return $at?->copy()->utc()->format('Y-m-d\TH:i:s\Z');
    }

    public static function withOffset(?CarbonInterface $at): ?string
    {
        return $at?->copy()->utc()->toIso8601String();
    }

    /** For a dateTime column that keeps UTC. A stored time keeps no zone, so it is read back as UTC. */
    public static function stored(CarbonInterface $at): string
    {
        return $at->copy()->utc()->format('Y-m-d H:i:s');
    }
}
