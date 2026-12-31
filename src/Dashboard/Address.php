<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Support\PlexusConfig;

/** Reads `plexus.path` once for the routes and the page, so the two cannot disagree. */
class Address
{
    /**
     * The route prefix: null when the dashboard is off (null, false, or nothing but whitespace), '' for the root
     * (slashes alone), else the path with whitespace and slashes trimmed from both ends.
     */
    public static function prefix(): ?string
    {
        $path = PlexusConfig::path();

        if ($path === null || $path === false || trim((string) $path) === '') {
            return null;
        }

        return trim((string) $path, " \t\n\r\0\x0B/");
    }

    /**
     * Whether the dashboard registers its routes. A path that is off is off; the root is on only with a domain of its
     * own, and a domain is read as PHP reads it, so that '0' is none.
     */
    public static function isOn(): bool
    {
        $prefix = self::prefix();

        return $prefix !== null && ($prefix !== '' || (bool) PlexusConfig::domain());
    }
}
