<?php

namespace NeuroMomentum\Plexus\Fences;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Runs\StartedBy;

/** What a flow has spent, counted from its steps. */
final class Spend
{
    /**
     * How long one play of a run is taken to last at most, from its start or its taking on (after a wait, or as it went
     * on) to the start of its last step: a step is looked for only among the runs started or taken on at most this many
     * hours before the moment asked about, so that the indexes find them.
     */
    private const PLAY_HOURS = 24;

    /**
     * US dollars spent by the flow's steps from $from on, an evaluation's runs apart. Steps are summed, not runs, each
     * to the day it started in; {@see partial()} says if one called an unpriced model. $from is bound in the
     * application's zone, the one started_at is written in: a bound Carbon is formatted without conversion.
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

    /** When the UTC day or month (`day` or `month`) that $now is in began. */
    public static function startOf(string $period, CarbonInterface $now): CarbonInterface
    {
        $utc = $now->copy()->utc();

        return match ($period) {
            'day' => $utc->startOfDay(),
            'month' => $utc->startOfMonth(),
        };
    }

    /** of() times $rate, which is taken as the caller holds it: what it trusts of a stored rate is the caller's to say. */
    public static function inCurrency(Flow $flow, CarbonInterface $from, mixed $rate): float
    {
        return self::of($flow, $from) * $rate;
    }

    /** Whether the sum of() gives for the same steps is short: true when one of them is {@see unpriced()}. */
    public static function partial(Flow $flow, CarbonInterface $from): bool
    {
        $id = (new Step)->getTable().'.id';
        $played = self::unpriced(self::played($flow, $from));
        if (! Wait::migrated()) {
            return $played->exists();
        }

        return $played->select($id)->unionAll(self::unpriced(self::resumed($flow, $from))->select($id))->exists();
    }

    /**
     * Those of the steps that called a model and have no cost, since the model had no price: a sum they are in is short.
     * A step that called no model (a tool, an output) is none of them.
     *
     * @param  Builder<Step>  $steps
     * @return Builder<Step>
     */
    public static function unpriced(Builder $steps): Builder
    {
        return $steps->whereNotNull($steps->qualifyColumn('model'))->whereNull($steps->qualifyColumn('cost_usd'));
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
     * The steps started at or after $from of the flow's runs started earlier than played() reads and taken on, after a
     * wait or as they went on, at most PLAY_HOURS before $from.
     *
     * @return Builder<Step>
     */
    private static function resumed(Flow $flow, CarbonInterface $from): Builder
    {
        $runs = (new Run)->getTable();
        $since = self::since($from);
        $waits = Wait::query()->select('run_id')->where('flow_id', $flow->getKey())->where('resumed_at', '>=', $since);

        $halts = Halt::migrated()
            ? Halt::query()->select('run_id')->where('flow_id', $flow->getKey())->where('taken_at', '>=', $since)
            : null;

        $steps = self::steps($flow, $from)->where("{$runs}.started_at", '<', $since);
        if ($halts === null) {
            return $steps->whereIn("{$runs}.id", $waits);
        }

        // Joined as one set of run ids, so that a run that both waited and went on is summed once. Two IN conditions
        // joined by OR make MySQL read every run of the flow.
        return $steps->joinSub($waits->union($halts), 'taken', 'taken.run_id', '=', "{$runs}.id");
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
