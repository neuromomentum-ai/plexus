<?php

namespace NeuroMomentum\Plexus\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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

    public $timestamps = false;

    protected $table = 'plexus_steps';

    protected $guarded = [];

    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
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
