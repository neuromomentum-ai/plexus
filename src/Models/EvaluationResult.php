<?php

namespace NeuroMomentum\Plexus\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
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

    /**
     * These results in the order case, run: the case ids compared here, not by the database's collation, which may not
     * order them as stored on every driver. The keys stay as they were.
     *
     * @param  Collection<array-key, EvaluationResult>  $results
     * @return Collection<array-key, EvaluationResult>
     */
    public static function inPlayOrder(Collection $results): Collection
    {
        return $results->sort(fn (EvaluationResult $a, EvaluationResult $b) => strcmp($a->case_id, $b->case_id) ?: $a->run_index <=> $b->run_index);
    }

    /**
     * This play's overrule as {@see Evaluation::overrules()} gives it: who, when and why.
     *
     * @return array{case_id: string, run_index: int, by: ?string, at: ?CarbonInterface, note: ?string}
     */
    public function overrule(): array
    {
        return [
            'case_id' => $this->case_id,
            'run_index' => $this->run_index,
            'by' => $this->overruled_by,
            'at' => $this->overruled_at,
            'note' => $this->overrule_note,
        ];
    }
}
