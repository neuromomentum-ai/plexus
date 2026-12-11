<?php

namespace NeuroMomentum\Plexus\Fences;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Runs\StartedBy;

/** What a flow has spent, counted from its steps. */
final class Spend
{
    /**
     * US dollars spent by the flow's runs started at or after $from, an evaluation's apart. It sums steps, not
     * runs: a run that died while running never wrote its own total, but its steps kept what they spent.
     * A step with no cost adds nothing; {@see partial()} says whether one of them called a model that had no price.
     *
     * $from may be in any zone; it is bound in the application's own, because that is the zone the
     * started_at values were written in and a bound Carbon is formatted without conversion.
     */
    public static function of(Flow $flow, CarbonInterface $from): float
    {
        return (float) self::steps($flow, $from)->sum((new Step)->getTable().'.cost_usd');
    }

    /**
     * Whether the sum of() gives for the same runs is short: true when one of their steps called a model and has no
     * cost, since that model had no price. A step that called no model (a tool, an output) does not count.
     */
    public static function partial(Flow $flow, CarbonInterface $from): bool
    {
        $steps = (new Step)->getTable();

        return self::steps($flow, $from)->whereNotNull("{$steps}.model")->whereNull("{$steps}.cost_usd")->exists();
    }

    /**
     * The steps of the flow's runs started at or after $from, an evaluation's apart.
     *
     * @return Builder<Step>
     */
    private static function steps(Flow $flow, CarbonInterface $from): Builder
    {
        $steps = (new Step)->getTable();
        $runs = (new Run)->getTable();

        return Step::query()
            ->join($runs, "{$runs}.id", '=', "{$steps}.run_id")
            ->where("{$runs}.flow_id", $flow->getKey())
            ->where("{$runs}.triggered_by", '!=', StartedBy::EVALUATION)
            ->where("{$runs}.started_at", '>=', $from->copy()->setTimezone(config('app.timezone')));
    }
}
