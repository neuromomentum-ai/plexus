<?php

namespace NeuroMomentum\Plexus\Models\Concerns;

use NeuroMomentum\Plexus\Support\PlexusConfig;

/** Every Plexus table lives on the connection config('plexus.connection') names, the default when null. */
trait UsesPlexusConnection
{
    public function getConnectionName(): ?string
    {
        return PlexusConfig::connection();
    }
}
