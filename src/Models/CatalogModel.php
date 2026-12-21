<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/**
 * A model set in the dashboard: added to the catalog Plexus brings, repriced, turned off or made the default, who
 * changed it last and how (dashboard, console or code).
 * Its prices keep a whole float as the float, so the file catalog's 4.0 is stored 4.0 (KeepsJson).
 */
class CatalogModel extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    public const CREATED_AT = null;

    protected $table = 'plexus_catalog_models';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['prices' => 'json', 'added' => 'boolean', 'off' => 'boolean', 'is_default' => 'boolean', 'temperature' => 'float'];
    }
}
