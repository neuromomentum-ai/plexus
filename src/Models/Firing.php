<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/** One match of a listener: what it was given (`input`), its `state`, and when it is due; a trial's state is TRIAL. */
final class Firing extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    public const TRIAL = 'trial';

    /** How many of a flow's firings in trial are kept, the newest. */
    public const KEPT = 100;

    public const UPDATED_AT = null;

    protected $table = 'plexus_firings';

    protected $guarded = [];

    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }

    protected function casts(): array
    {
        return [
            'input' => 'array',
            'due_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
