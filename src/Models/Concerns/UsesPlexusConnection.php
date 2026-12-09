<?php

namespace NeuroMomentum\Plexus\Models\Concerns;

/** Every Plexus table lives on the connection config('plexus.connection') names, the default when null. */
trait UsesPlexusConnection
{
    public function getConnectionName(): ?string
    {
        return config('plexus.connection');
    }
}
