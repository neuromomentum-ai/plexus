<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/** A skill of the library saved in the dashboard; those of SKILL.md directories are read by Skills\Library. */
class Skill extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    protected $table = 'plexus_skills';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['tools' => 'array'];
    }
}
