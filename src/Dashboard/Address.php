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
}
