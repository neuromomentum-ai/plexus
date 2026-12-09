<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/**
 * One change of a flow's cases: the sets as stored before and after, with their hashes, who made it and how
 * (dashboard, console or code). The sets are held as JSON in text columns, and read back as arrays.
 */
class CaseChange extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    public const UPDATED_AT = null;

    protected $table = 'plexus_case_changes';

    protected $guarded = [];

    /** Both sides are case sets, so both are written as a flow's cases are. */
    protected function jsonMapsOf(string $key): array
    {
        return Flow::JSON_MAPS['cases'];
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
