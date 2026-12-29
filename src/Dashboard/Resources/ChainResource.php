<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Database\Eloquent\Builder;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/**
 * The chain of runs a run belongs to, as that run's page shows it and reads again every few seconds. Its statements do
 * not grow with the number of runs: a big chain costs one more, and one for each run between its first and this one. No
 * run's input or output is read.
 */
final class ChainResource
{
    /** A chain of up to so many runs is answered whole. */
    public const WHOLE = 50;

    /** Of a bigger chain, so many of the runs the run itself started. */
    public const STARTED = 20;

    /** What a row says of a run, and what tells when it was asked for and whether it reads as expired. */
    private const COLUMNS = [
        'id', 'origin_run_id', 'origin_depth', 'flow_id', 'status', 'failure', 'triggered_by', 'caller',
        'queued_at', 'started_at', 'resumed_at', 'finished_at', 'duration_ms', 'cost_usd',
    ];

    /**
     * Null for a run that nothing started and that started nothing, and where the migrations have not run.
     *
     * @return array<string, mixed>|null
     */
    public function of(Run $run): ?array
    {
        // The starter and the depth are columns of the waits' migration, the chain of the listeners'.
        if (! Wait::migrated() || ! Listener::migrated()) {
            return null;
        }

        $first = Origin::of($run)->chain;
        $starter = self::id($run->origin_run_id);
        $sums = self::sums($first, $run);
        $runs = (int) $sums->runs;
        if ($starter === null && $runs < 2) {
            return null;
        }

        $whole = $runs <= self::WHOLE;
        $started = $whole ? [] : self::started($first, $run);
        $rows = Run::query()
            ->ofChain($first)
            ->unless($whole, fn (Builder $part) => $part->whereKey([$first, ...self::upward($run, $first), ...$started]))
            ->select(self::COLUMNS)
            ->withCalledModel()
            ->with('flow:id,slug,name')
            ->get()
            // Sorted here: asked to sort them, SQLite reads the whole table by its key in place of the two indexes.
            ->sortBy('id')
            ->values();
        $budget = Chain::budget($first);
        $spent = (float) $sums->spent;
        $partial = Chain::partial($first);

        return [
            'first' => $first,
            'began_at' => EvaluationResource::date($rows->find($first)?->askedAt()),
            // The server's clock after the rows were read, by which a page counts on from this read.
            'read_at' => EvaluationResource::date(now()),
            'starter' => $starter,
            'runs' => $runs,
            'deepest' => (int) $sums->deepest,
            'unended' => self::unended($sums),
            'whole' => $whole,
            'more' => $whole ? 0 : max(0, (int) $sums->started - count($started)),
            'spent_usd' => Chain::usd($spent),
            'partial' => $partial,
            'budget' => $budget === null ? null : [
                'usd' => Chain::usd($budget['usd']),
                'flow' => self::flow($budget['flow']),
                'default' => $budget['default'],
            ],
            'reached' => $budget !== null && Chain::reached($spent, $budget['usd']),
            'rows' => $rows->map(fn (Run $row) => self::row($row))->all(),
        ];
    }

    /** What is said of the whole chain, in one statement; `started` counts the runs that $run itself started. */
    private static function sums(int $first, Run $run): object
    {
        return Run::query()->ofChain($first)->toBase()->selectRaw(
            'count(*) as runs, max(origin_depth) as deepest, sum(cost_usd) as spent,'
            .' sum(case when origin_run_id = ? then 1 else 0 end) as started,'
            .' sum(case when status = ? then 1 else 0 end) as playing,'
            .' sum(case when status = ? then 1 else 0 end) as held,'
            .' max(case when status = ? then started_at end) as last_queued,'
            .' max(case when status = ? then resumed_at end) as last_sent_on',
            [$run->getKey(), RunStatus::RUNNING, RunStatus::WAITING, RunStatus::QUEUED, RunStatus::QUEUED],
        )->first();
    }

    /**
     * The first of running, waiting and queued that a run of the chain is, or null when none is. Of the queued ones the
     * latest clock tells for all: where it has waited its minutes, every other has.
     */
    private static function unended(object $sums): ?string
    {
        return match (true) {
            $sums->playing > 0 => RunStatus::RUNNING,
            $sums->held > 0 => RunStatus::WAITING,
            $sums->last_queued !== null
                && ! RunResource::readsExpired(new Run(['status' => RunStatus::QUEUED, 'started_at' => $sums->last_queued, 'resumed_at' => $sums->last_sent_on])) => RunStatus::QUEUED,
            default => null,
        };
    }

    /** @return list<int> the first runs, by id, that $run itself started */
    private static function started(int $first, Run $run): array
    {
        // A run is stored before those it starts, so a database that reads the runs by id may begin after it.
        return Run::query()->where('chain_run_id', $first)->where('origin_run_id', $run->getKey())->where('id', '>', $run->getKey())
            ->orderBy('id')->limit(self::STARTED)->pluck('id')->all();
    }

    /**
     * The runs from $run up to the chain's first, which is left out, each found by its key. A run on the way that is no
     * longer stored ends it.
     *
     * @return list<int>
     */
    private static function upward(Run $run, int $first): array
    {
        $ids = [$run->getKey()];
        $up = self::id($run->origin_run_id);
        while ($up !== null && $up !== $first && count($ids) <= PlexusConfig::CHAIN_DEEPEST) {
            $ids[] = $up;
            $up = self::id(Run::query()->whereKey($up)->value('origin_run_id'));
        }

        return $ids;
    }

    /** @return array<string, mixed> */
    private static function row(Run $run): array
    {
        return [
            'id' => $run->getKey(),
            'origin' => self::id($run->origin_run_id),
            'depth' => (int) $run->origin_depth,
            'flow' => self::flow($run->flow),
            'status' => $run->status,
            'failure' => $run->failure,
            'expired' => RunResource::readsExpired($run),
            'triggered_by' => $run->triggered_by,
            'caller' => $run->caller,
            'at' => EvaluationResource::date($run->askedAt()),
            'started_at' => EvaluationResource::date($run->started_at),
            'finished_at' => EvaluationResource::date($run->finished_at),
            'duration_ms' => $run->duration_ms,
            'cost_usd' => $run->cost_usd,
            'called_model' => (bool) $run->getAttribute('called_model'),
        ];
    }

    /** @return array{slug: string, name: string}|null null where the flow is gone */
    private static function flow(?Flow $flow): ?array
    {
        return $flow === null ? null : ['slug' => $flow->slug, 'name' => $flow->name];
    }

    private static function id(mixed $stored): ?int
    {
        return $stored === null ? null : (int) $stored;
    }
}
