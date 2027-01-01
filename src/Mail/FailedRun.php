<?php

namespace NeuroMomentum\Plexus\Mail;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Runs\HaltPlace;
use NeuroMomentum\Plexus\Runs\LoopItems;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Runs\Tries;

/**
 * What a mail says of a failed run, read from the states the package kept of it.
 *
 * @phpstan-import-type Item from LoopItems
 */
final class FailedRun
{
    /**
     * The failures that are a step's own. A limit, a stop and a fence's refusal end a run at a step too, and its
     * state names that step to go on from.
     */
    private const array OF_A_STEP = [...AgentFailed::KINDS, RunFailure::NODE, RunFailure::QUEUE];

    private function __construct(
        /** The node whose own failure ended the run, or that ended it as failed. */
        public readonly ?string $step,
        /** @var ?Item The item of a loop that node was played in. */
        public readonly ?array $item,
        /** Whether that node ended the run as failed, as its author meant it to. */
        public readonly bool $endedByStep,
        /** Whether the run had failed, was sent on, and failed. */
        public readonly bool $again,
        /** The node it played on from, where it played again from a step. */
        public readonly ?string $wentOnFrom,
        /** Which try of the step failed. */
        public readonly int $tried,
        public readonly bool $canGoOn,
        /** What started it, in words. */
        public readonly string $startedBy,
    ) {}

    public static function of(Run $run): self
    {
        $verdict = app(HaltedRuns::class)->verdicts(new Collection([$run]))[$run->getKey()] ?? null;
        /** @var Collection<int, Halt> $kept */
        $kept = $verdict['kept'] ?? new Collection;
        $own = self::own($kept);
        $sentOn = $kept->whereNotNull('went_on_at');
        $from = $sentOn->last();
        $fromAStep = $from?->taken_at !== null && in_array($from->place, HaltPlace::AT_A_STEP, true);
        $at = self::sequence($own);
        $steps = $at === null ? new EloquentCollection : self::rows($run);
        $row = $steps->firstWhere('sequence', $at);
        $step = self::node($own, $row?->node_id);
        $ended = $step !== null && $own?->failure === RunFailure::ENDED;

        return new self(
            step: $step,
            item: self::item($run, $steps, $sentOn, $row),
            endedByStep: $ended,
            again: $sentOn->contains(fn (Halt $halt) => $halt->failure !== RunFailure::STOPPED),
            wentOnFrom: $fromAStep ? $from->node_id : null,
            tried: $row === null || $ended ? 1 : self::tried($steps, $row, $sentOn),
            canGoOn: $verdict !== null && $verdict['why'] === null && app(RunNow::class)->hostReason() === null,
            startedBy: self::startedBy($run),
        );
    }

    /**
     * The step of each of these failed runs, by run id, as of() names it: one read of their states, and one of step
     * rows where a step ended one of them as failed.
     *
     * @param  EloquentCollection<int, Run>  $runs
     * @return array<int, ?string>
     */
    public static function steps(EloquentCollection $runs): array
    {
        $ids = $runs->modelKeys();
        $kept = $ids !== [] && Halt::migrated() ? app(HaltedRuns::class)->kept($ids) : new Collection;

        return self::named(
            (new Collection($ids))->mapWithKeys(fn (int $id) => [$id => $kept->get($id) ?? new Collection]),
        );
    }

    /**
     * The state of the ending the run has now: its latest, unless the run was sent on from it and closed since
     * without one.
     *
     * @param  Collection<int, Halt>  $kept
     */
    private static function own(Collection $kept): ?Halt
    {
        $latest = $kept->last();

        return $latest?->went_on_at === null ? $latest : null;
    }

    /**
     * The node of the step whose own failure ended each run, or that ended it as failed.
     *
     * @param  Collection<int, Collection<int, Halt>>  $kept  the states of each run, oldest first, by its id
     * @return array<int, ?string>
     */
    private static function named(Collection $kept): array
    {
        $own = $kept->map(self::own(...));
        // The state of a run a step ended names the failed step before it, to go on from.
        $endings = self::endings($own->filter(fn (?Halt $halt) => $halt?->failure === RunFailure::ENDED));

        return $own->map(fn (?Halt $halt, int $run) => self::node($halt, $endings->get($run)))->all();
    }

    /** The sequence of the step whose own failure ended a run, or that ended it as failed. */
    private static function sequence(?Halt $own): ?int
    {
        return match (true) {
            $own?->failure === RunFailure::ENDED => $own->after_step,
            in_array($own?->failure, self::OF_A_STEP, true) => $own->from_step,
            default => null,
        };
    }

    /** The node of that step, $ending being that of the run's last row. */
    private static function node(?Halt $own, ?string $ending): ?string
    {
        return match (true) {
            self::sequence($own) === null => null,
            $own->failure === RunFailure::ENDED => $ending,
            default => $own->node_id,
        };
    }

    /**
     * The node of the last step row at each of these endings, by run id; a row that is gone is left out.
     *
     * @param  Collection<int, Halt>  $halts
     * @return Collection<int, string>
     */
    private static function endings(Collection $halts): Collection
    {
        if ($halts->isEmpty()) {
            return new Collection;
        }

        return Step::query()->useWritePdo()->where(function ($query) use ($halts) {
            foreach ($halts as $halt) {
                $query->orWhere(fn ($step) => $step
                    ->where('run_id', $halt->run_id)
                    ->where('sequence', $halt->after_step));
            }
        })->toBase()->pluck('node_id', 'run_id');
    }

    /**
     * The run's step rows, in its order. `output` is read of a loop's own rows alone: it says the item, and any other
     * step's may be large.
     *
     * @return EloquentCollection<int, Step>
     */
    private static function rows(Run $run): EloquentCollection
    {
        return Step::query()->useWritePdo()->where('run_id', $run->getKey())->orderBy('sequence')
            ->select(array_diff(Step::STANDING_COLUMNS, ['output']))
            ->selectRaw('case when type = ? then output end as output', [ForEachNode::TYPE])
            ->get();
    }

    /**
     * Which try the row $failed was.
     *
     * @param  EloquentCollection<int, Step>  $steps
     * @param  Collection<int, Halt>  $sentOn  the states the run was sent on from
     */
    private static function tried(EloquentCollection $steps, Step $failed, Collection $sentOn): int
    {
        return Tries::numbers($steps, $sentOn->pluck('after_step')->values()->all())[$failed->getKey()];
    }

    /**
     * The item of a loop the row $step belongs to. The version is read only of a run that came to a loop.
     *
     * @param  EloquentCollection<int, Step>  $steps
     * @param  Collection<int, Halt>  $sentOn  the states the run was sent on from
     * @return ?Item
     */
    private static function item(Run $run, EloquentCollection $steps, Collection $sentOn, ?Step $step): ?array
    {
        if ($step === null || ! $steps->contains('type', ForEachNode::TYPE)) {
            return null;
        }
        /** @var ?Version $version */
        $version = $run->version;

        return LoopItems::of($steps, $sentOn, $version?->graph)[$step->sequence] ?? null;
    }

    /** A kind with no words, and a call whose caller is gone, are given as stored. */
    private static function startedBy(Run $run): string
    {
        $flow = $run->calledBy() === null ? null : Flow::query()->useWritePdo()
            ->whereIn('id', Run::query()->select('flow_id')->whereKey($run->calledBy()))->value('name');

        return match (true) {
            $flow !== null => "a call from the flow {$flow}",
            $run->triggered_by === StartedBy::DRAFT => self::askedAs('A draft run from the editor', $run),
            $run->triggered_by === StartedBy::MANUAL && RunNow::askedBy($run->triggered_by, $run->caller) => self::askedAs('Run now on the dashboard', $run),
            $run->triggered_by === StartedBy::MANUAL => "the application's code or the console",
            default => StartedBy::WORDS[$run->triggered_by] ?? $run->triggered_by,
        };
    }

    private static function askedAs(string $words, Run $run): string
    {
        $name = RunNow::nameIn($run->triggered_by, $run->caller);

        return $words.($name === null ? '' : ", by {$name}");
    }
}
