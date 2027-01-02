<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/**
 * One change of a value or a model set in the dashboard: the key or the model's id it names, what it was and became,
 * who made it and how (dashboard, console or code). It names a key or a model, so it refers to no row. Its before and
 * after keep a whole float as the float (KeepsJson).
 */
class OptionChange extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    public const UPDATED_AT = null;

    /** What the subject of a change of a tool's limits begins with, before the tool's name. */
    public const TOOL = 'Tool ';

    protected $table = 'plexus_option_changes';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['before' => 'json', 'after' => 'json'];
    }
}
