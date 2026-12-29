<?php

namespace NeuroMomentum\Plexus\Dashboard;

/** The hash of what a page read, sent back with its save. */
final class PageStamp
{
    public const REFUSED = 'stamp must be the stamp the page read';

    public static function reads(mixed $stamp): bool
    {
        return is_string($stamp) && preg_match('/\A[0-9a-f]{64}\z/', $stamp) === 1;
    }
}
