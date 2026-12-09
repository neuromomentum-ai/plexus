<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/** One change of a flow's settings: what they were and became, who made it and how (dashboard, console or code). */
class SettingsChange extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    public const UPDATED_AT = null;

    protected $table = 'plexus_settings_changes';

    protected $guarded = [];

    /** Both sides are settings, so both are written as a flow's settings are. */
    protected function jsonMapsOf(string $key): array
    {
        return Flow::JSON_MAPS['settings'];
    }

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array'];
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }
}
