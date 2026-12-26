<?php

namespace NeuroMomentum\Plexus\Evaluation;

use Carbon\CarbonInterface;
use NeuroMomentum\Plexus\Engine\Prices;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Versions\Reach;

/** What an evaluation is expected to cost, and the limit a person may set on it; shared by the console and the dashboard. */
class Estimate
{
    private const LIMIT_MAX = 100000;

    /**
     * The cost of the flow's last evaluation played here, per result, times the plays about to be made. Played here
     * only: an imported evaluation was paid for elsewhere, at prices that may not be these.
     *
     * @return ?array{usd: float, evaluation: int, on: CarbonInterface}
     */
    public static function of(Flow $flow, int $plays): ?array
    {
        $last = self::last($flow, false);
        if ($last === null) {
            return null;
        }

        return [
            'usd' => (float) $last->cost_usd * $plays / $last->results_count,
            'evaluation' => $last->getKey(),
            'on' => $last->finished_at ?? $last->started_at,
        ];
    }

    /** The same rule over the flow's imported evaluations alone, as two decimals: a hint, never the estimate. */
    public static function elsewhere(Flow $flow, int $plays): ?string
    {
        $last = self::last($flow, true);
        if ($last === null) {
            return null;
        }

        return number_format((float) $last->cost_usd * $plays / $last->results_count, 2, '.', '');
    }

    private static function last(Flow $flow, bool $imported): ?Evaluation
    {
        return Evaluation::where('flow_id', $flow->getKey())
            ->where('imported', $imported)
            // A cost with unpriced calls left out would scale into an estimate too low.
            ->where('cost_partial', false)
            ->whereIn('status', EvaluationStatus::JUDGED)
            ->where('cost_usd', '>', 0)
            ->has('results')
            ->withCount('results')
            ->orderByDesc('finished_at')->orderByDesc('id')
            ->first();
    }

    /** @param  ?array{usd: float, evaluation: int, on: CarbonInterface}  $estimate */
    public static function line(?array $estimate): string
    {
        if ($estimate === null) {
            return 'unknown: this flow has not been evaluated before';
        }

        return 'about '.number_format($estimate['usd'], 2, '.', '').' USD, from the evaluation of '.$estimate['on']->format('Y-m-d');
    }

    /**
     * What a limit could be: what is spent already plus one and a half times the estimate, up to the cent. Worked in
     * whole millionths of a USD, so float noise cannot tip a cent.
     *
     * @param  ?array{usd: float, evaluation: int, on: CarbonInterface}  $estimate
     */
    public static function suggestedLimit(?array $estimate, string $spent = '0'): ?string
    {
        if ($estimate === null) {
            return null;
        }

        // In half millionths: 1.5 times the estimate is then a whole number.
        $halves = 2 * (int) Chain::millionths((float) $spent) + 3 * (int) Chain::millionths($estimate['usd']);
        $cents = intdiv($halves + 19_999, 20_000);

        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** The limit as a decimal string of USD: a number written with a point as its separator, above 0, of two decimals at most; else null. */
    public static function limit(mixed $given): ?string
    {
        if (is_int($given)) {
            $given = (float) $given;
        }
        if (is_float($given)) {
            if (! is_finite($given)) {
                return null;
            }
            $text = number_format($given, 2, '.', '');
            if (abs($given - (float) $text) > 1e-9) {
                return null;
            }
        } elseif (is_string($given) && preg_match('/^\d+(\.\d{1,2})?$/D', $given) === 1) {
            $text = number_format((float) $given, 2, '.', '');
        } else {
            return null;
        }

        $value = (float) $text;

        return $value > 0 && $value <= self::LIMIT_MAX ? $text : null;
    }

    /**
     * Every model the evaluation will call that has no price, so the estimate is not read as the whole bill: those of
     * the version's own nodes, of the versions it calls, and the judge's. A node that names no model is named by its id,
     * one of a called version with its flow's slug.
     *
     * @return list<string>
     */
    public static function unpriced(Version $version, CaseSet $set, Registry $registry): array
    {
        $called = array_map(fn (array $node) => ['node' => "{$node['node']} of {$node['flow']}"] + $node, app(Reach::class)->of($version)->models);

        $missing = [];
        foreach ([...Reach::models($version->graph($registry), $registry), ...$called] as ['node' => $node, 'model' => $model]) {
            if ($model === null) {
                $missing[] = "node {$node}, which names no model";
            } elseif (Prices::find($model) === null) {
                $missing[] = $model;
            }
        }
        $judge = $set->judge()['model'] ?? null;
        if (is_string($judge) && Prices::find($judge) === null) {
            $missing[] = $judge;
        }

        return array_values(array_unique($missing));
    }
}
