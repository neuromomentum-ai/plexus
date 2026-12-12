<?php

namespace NeuroMomentum\Plexus\Fences;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Runs\StartedBy;

/** What a flow has spent, counted from its steps. */
final class Spend
{
    /**
     * How long one play of a run is taken to last at most, from its start or from its taking on after a wait to the
     * start of its last step: a step that started at or after a moment is looked for only among the runs started, or
     * taken on after a wait, at most this many hours before it, so that the runs' index (flow_id, started_at) finds them.
     */
    private const PLAY_HOURS = 24;

    /**
     * US dollars spent by the flow's steps that started at or after $from, an evaluation's runs apart: each step counts
     * to the day and the month it started in, so a run that crosses midnight counts each side to its own day, and a run
     * that waits counts each step after the wait to the day that step started; what the node it waited at spends as it
     * goes on is added to that node's step, so it counts to the day that step started, before the wait. It sums steps,
     * not runs: a run that died while running never wrote its own total, but its steps kept what they spent. A step
     * with no cost adds nothing; {@see partial()} says whether one of them called a model that had no price.
     *
     * It is one statement. Where the waits' migration has run, the steps of the runs taken on after a wait are found
     * by a subquery on plexus_waits in it; where it has not, the statement names only the steps and the runs.
     *
     * $from may be in any zone; it is bound in the application's own, because that is the zone the
     * started_at values were written in and a bound Carbon is formatted without conversion.
     */
    public static function of(Flow $flow, CarbonInterface $from): float
    {
        $cost = (new Step)->getTable().'.cost_usd';
        $played = self::played($flow, $from);
        if (! Wait::migrated()) {
            return (float) $played->sum($cost);
        }

        // The two sets of runs do not overlap, so each step is summed once.
        return (float) $played->select($cost)->unionAll(self::resumed($flow, $from)->select($cost))->sum('cost_usd');
    }

    /**
     * Whether the sum of() gives for the same steps is short: true when one of them called a model and has no
     * cost, since that model had no price. A step that called no model (a tool, an output) does not count.
     */
    public static function partial(Flow $flow, CarbonInterface $from): bool
    {
        $steps = (new Step)->getTable();
        $unpriced = fn (Builder $query) => $query->whereNotNull("{$steps}.model")->whereNull("{$steps}.cost_usd");
        $played = $unpriced(self::played($flow, $from));
        if (! Wait::migrated()) {
            return $played->exists();
        }

        return $played->select("{$steps}.id")->unionAll($unpriced(self::resumed($flow, $from))->select("{$steps}.id"))->exists();
    }

    /**
     * The steps started at or after $from of the flow's runs started at most PLAY_HOURS before it.
     *
     * @return Builder<Step>
     */
    private static function played(Flow $flow, CarbonInterface $from): Builder
    {
        $runs = (new Run)->getTable();

        return self::steps($flow, $from)->where("{$runs}.started_at", '>=', self::since($from));
    }

    /**
     * The steps started at or after $from of the flow's runs started earlier than played() reads and taken on after a
     * wait at most PLAY_HOURS before $from.
     *
     * @return Builder<Step>
     */
    private static function resumed(Flow $flow, CarbonInterface $from): Builder
    {
        $runs = (new Run)->getTable();
        $since = self::since($from);
        $waits = Wait::query()->select('run_id')->where('flow_id', $flow->getKey())->where('resumed_at', '>=', $since);

        return self::steps($flow, $from)->where("{$runs}.started_at", '<', $since)->whereIn("{$runs}.id", $waits);
    }

    /**
     * The steps started at or after $from of the flow's runs, an evaluation's apart.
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
            ->where("{$steps}.started_at", '>=', $from->copy()->setTimezone(config('app.timezone')));
    }

    /** PLAY_HOURS before $from, in the application's zone. */
    private static function since(CarbonInterface $from): CarbonInterface
    {
        return $from->copy()->setTimezone(config('app.timezone'))->subHours(self::PLAY_HOURS);
    }
}
