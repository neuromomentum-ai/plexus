<?php

namespace NeuroMomentum\Plexus\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

class Step extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    /**
     * Where a step holds an object: its `input` and its `output` are each one, a tool step's `arguments` is one, and so is each tool
     * call's `arguments` in an output, so an empty one is stored as {} and not []. Nothing else is declared inside what a node was given or
     * answered: a list nested in it stays [].
     */
    public const JSON_MAPS = ['input' => ['$', 'arguments'], 'output' => ['$', 'tool_calls.*.arguments']];

    /** What is read of a step to say what a run's doing was: never `input`, which holds all an agent was sent. */
    public const array STANDING_COLUMNS = ['id', 'run_id', 'sequence', 'node_id', 'type', 'port', 'failure', 'output'];

    public $timestamps = false;

    protected $table = 'plexus_steps';

    protected $guarded = [];

    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    /** The calls of tools the step made or was refused, the first first. Asked only where ToolCall::migrated(). */
    public function toolCalls(): HasMany
    {
        return $this->hasMany(ToolCall::class)->orderBy('id');
    }

    /** The run this sub-flow step called: the one its output names, or else the one its $wait is for. */
    public function calledRun(?Wait $wait): ?int
    {
        $output = $this->getAttribute('output');
        $called = (is_array($output) ? ($output['run'] ?? null) : null) ?? $wait?->awaited();

        return is_int($called) ? $called : null;
    }

    /** Milliseconds since an hrtime(true) reading, as a `duration_ms` holds them. */
    public static function since(int $started): int
    {
        return intdiv(hrtime(true) - $started, 1_000_000);
    }

    /**
     * What a step ended as failed is written with, finished now. Without $ms its time is left as it is.
     *
     * @return array{failure: string, finished_at: CarbonInterface, duration_ms?: int}
     */
    public static function failedEnding(string $failure, ?int $ms): array
    {
        return ['failure' => $failure, 'finished_at' => now()] + ($ms === null ? [] : ['duration_ms' => $ms]);
    }

    /**
     * The cost of steps together: null where none was priced, else the sum.
     *
     * @param  list<float>  $costs
     */
    public static function costOf(array $costs): ?float
    {
        return $costs === [] ? null : array_sum($costs);
    }

    protected function casts(): array
    {
        return [
            'input' => 'array',
            'output' => 'array',
            'cost_usd' => 'decimal:6',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'duration_ms' => 'integer',
        ];
    }
}
