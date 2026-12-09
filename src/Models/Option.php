<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/**
 * A value set in the dashboard over config('plexus.'.$key), who set it last and how (dashboard, console or code).
 * Stored values keep a whole float as the float (90.0 is stored 90.0), which KeepsJson explains.
 */
class Option extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    public const CREATED_AT = null;

    protected $table = 'plexus_options';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
