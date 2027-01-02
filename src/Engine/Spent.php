<?php

namespace NeuroMomentum\Plexus\Engine;

use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Tools\ToolCalls;

/**
 * What a step spent, its model's calls and its tools', as the columns its row holds. Each cost is added to the run's as
 * well. A model with no price keeps the step's cost null whatever its tools count as, so that a sum says it is short.
 */
final class Spent
{
    /**
     * Of a step that is written for the first time.
     *
     * @param  list<float>  $costs
     * @return array<string, mixed>
     */
    public static function of(Step $step, ?Usage $usage, array &$costs): array
    {
        $columns = Prices::columns($usage);
        if ($columns['cost_usd'] !== null) {
            $costs[] = $columns['cost_usd'];
        }
        $tools = self::tools($step, $costs);
        if ($tools !== null && ! self::unpriced($columns['model'], $columns['cost_usd'])) {
            $columns['cost_usd'] = ($columns['cost_usd'] ?? 0.0) + $tools;
        }

        return $columns;
    }

    /**
     * What a step completed after its wait stores of what Waits::resume() spent: nothing when it spent nothing; else
     * its tokens and cost added to the step's, and its cost added to the run's.
     *
     * @param  list<float>  $costs
     * @return array<string, mixed>
     */
    public static function again(Step $step, ?Usage $usage, array &$costs): array
    {
        if ($usage === null) {
            $tools = self::tools($step, $costs);

            return $tools === null ? [] : ['cost_usd' => self::sum($step, null, $tools)];
        }

        $spent = self::of($step, $usage, $costs);
        foreach (['input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens'] as $column) {
            $spent[$column] += (int) $step->{$column};
        }
        $spent['cost_usd'] = self::sum($step, $spent['model'], $spent['cost_usd']);

        return $spent;
    }

    /** The step's cost with what it spent since, null where a model of either has no price. */
    private static function sum(Step $step, ?string $model, ?float $since): ?float
    {
        if (self::unpriced($step->model, $step->cost_usd) || self::unpriced($model, $since)) {
            return null;
        }

        return $step->cost_usd === null ? $since : (float) $step->cost_usd + ($since ?? 0.0);
    }

    private static function unpriced(?string $model, mixed $cost): bool
    {
        return $model !== null && $cost === null;
    }

    /**
     * What the tools the step called since it was last asked count as, added to the run's costs; null with none priced.
     *
     * @param  list<float>  $costs
     */
    private static function tools(Step $step, array &$costs): ?float
    {
        $tools = app(ToolCalls::class)->settle($step);
        if ($tools !== null) {
            $costs[] = $tools;
        }

        return $tools;
    }
}
