<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/** What one case made of one run index of an evaluation: pass, warn, fail or error, and why. */
class EvaluationResult extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    /**
     * Where a result holds a map: its `output` and its `judge` are each one object, so an empty one is stored as {} and
     * not []; a tool call's `arguments` in the output is one as well, as the run's own output stores it.
     * `overrule_history` is a list and stays [] when empty.
     */
    public const JSON_MAPS = ['output' => ['$', 'tool_calls.*.arguments'], 'judge' => ['$']];

    protected $table = 'plexus_evaluation_results';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'run_index' => 'integer',
            'fixed' => 'boolean',
            'checks_passed' => 'boolean',
            'output' => 'array',
            'judge' => 'array',
            'overruled_at' => 'datetime',
            // A list of {by, at, note, withdrawn_by, withdrawn_at}, oldest first: each overrule of this play withdrawn.
            'overrule_history' => 'array',
        ];
    }

    public function evaluation(): BelongsTo
    {
        return $this->belongsTo(Evaluation::class);
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class, 'plexus_run_id');
    }
}
