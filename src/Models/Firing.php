<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Triggers\Fired;

/** One match of a listener: what it was given (`input`), its `state`, and when it is due where it waits (PENDING). */
final class Firing extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    public const TRIAL = 'trial';

    public const PENDING = 'pending';

    /** How many of a flow's firings in trial are kept, the newest. */
    public const KEPT = 100;

    public const UPDATED_AT = null;

    protected $table = 'plexus_firings';

    protected $guarded = [];

    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }

    /** The row of one flow's firing, not saved: its state and its times are the caller's to give. */
    public static function of(Flow $flow, Version $version, #[\SensitiveParameter] Fired $fired): self
    {
        return new self([
            'flow_id' => $flow->getKey(),
            'version_id' => $version->getKey(),
            'kind' => $fired->kind,
            'source' => $fired->source,
            'event' => $fired->event,
            'subject' => $fired->subject === null ? null : mb_substr($fired->subject, 0, Lengths::KEY),
            'input' => $fired->input,
        ] + ($fired->origin?->columns() ?? ['origin_run_id' => null, 'origin_depth' => 0, 'chain_run_id' => null]));
    }

    /** The subject a page may see; null for a mail, whose stored subject is its hashed key. */
    public function shownSubject(): ?string
    {
        return $this->kind === StartedBy::MAIL ? null : $this->subject;
    }

    /** The run being played as the event was raised, as of() stored it; null when none was. */
    public function origin(): ?Origin
    {
        return $this->origin_run_id === null ? null : new Origin((int) $this->origin_run_id, (int) $this->origin_depth - 1, (int) $this->chain_run_id);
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
