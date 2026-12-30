<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\ApprovalNode;
use NeuroMomentum\Plexus\Nodes\DelayNode;
use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\SubflowNode;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\CannotGoOn;
use NeuroMomentum\Plexus\Runs\HaltPlace;
use NeuroMomentum\Plexus\Runs\LoopItems;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\WaitKind;

/**
 * What runs' answers say of going on: what each offers the reader and when it was sent on. No kept context and no kept
 * `shown` is read. A host that has not migrated offers nothing and no statement is made. Read from the writer, as an
 * answer to a press is made here too.
 *
 * @phpstan-import-type Item from LoopItems
 * @phpstan-import-type Pass from LoopItems
 */
final class GoOnResource
{
    public function __construct(
        private readonly HaltedRuns $halted,
        private readonly RunNow $runNow,
        private readonly Registry $registry,
    ) {}

    /**
     * For each run its `go_on` as the list says it, whether it went on and has ended since, the goings on that count,
     * and what detail() takes: the verdict behind `go_on`, the sentence and the last kept state, by run id.
     *
     * @param  Collection<int, Run>  $runs
     * @param  bool  $page  whether a run's page asks, which lists the goings on of a run under way too
     * @return array<int, array{go_on: ?array<string, mixed>, went_on: bool, halts: Collection<int, Halt>, verdict: ?array, sentence: ?string, last: ?Halt}>
     */
    public function of(Request $request, Collection $runs, bool $page = false): array
    {
        // A run of any other status has nothing to offer, so a page of done runs asks nothing about it.
        $verdicts = $this->halted->verdicts($runs->whereIn('status', RunStatus::GOES_ON)->values());
        // A verdict brings its run's kept states. A row of the list says nothing of them while its run is under way.
        $unread = $runs->reject(fn (Run $run) => isset($verdicts[$run->getKey()]) || (! $page && in_array($run->status, RunStatus::UNDER_WAY, true)));
        $halts = $unread->isEmpty() || ! Halt::migrated() ? new Collection : $this->halted->kept($unread->map->getKey()->values()->all());
        $may = [];
        $host = null;

        $said = [];
        foreach ($runs as $run) {
            $id = $run->getKey();
            $verdict = $verdicts[$id] ?? null;
            $kept = $verdict['kept'] ?? $halts->get($id, new Collection);
            if ($verdict !== null) {
                $ability = Abilities::toGoOn($verdict['stopped']);
                if (! ($may[$ability] ??= Abilities::allows($request, $ability))) {
                    $verdict = null;
                }
            }
            if ($verdict !== null && self::hostCounts($verdict['why'])) {
                // The host is asked once, and only where nothing of the run itself stands in the way.
                $host ??= [$this->runNow->hostReason()];
            }

            [$offer, $sentence] = $verdict === null ? [null, null] : $this->offer($verdict, $kept->last(), $host[0] ?? null);

            $said[$id] = [
                'go_on' => $offer,
                'sentence' => $sentence,
                'last' => $kept->last(),
                'went_on' => $kept->contains(fn (Halt $halt) => $halt->taken_at !== null)
                    && ! in_array($run->status, RunStatus::UNDER_WAY, true),
                'halts' => Halt::goneOn($run, $kept),
                'verdict' => $verdict,
            ];
        }

        return $said;
    }

    /**
     * The run's `go_on` as its page says it: the list's, with the sentence, the step and its item, the steps not played
     * again and what a stopped run goes back to wait for. Needs the run's version and steps loaded.
     *
     * @param  array{go_on: ?array<string, mixed>, verdict: ?array, sentence: ?string, last: ?Halt}  $said  what of() says of the run
     * @param  array<int, Item>  $items  as LoopItems::read() answers them of the run
     * @param  array<int|string, Pass>  $loops  the same
     * @return array<string, mixed>|null
     */
    public function detail(Run $run, array $said, array $items, array $loops): ?array
    {
        $verdict = $said['verdict'];
        if ($verdict === null) {
            return null;
        }

        $node = $verdict['node'];
        // A step the failed one leads to by another port than `error` may be played again.
        $graph = $run->version->graph;
        $again = $node === null ? [] : Graph::reachedBut($graph, $node, FailureSettings::PORT);
        $from = $said['last']?->from_step;
        // A limit leaves no row of the step to go on from: its item is the one the run is in.
        $item = match (true) {
            $node === null => null,
            $from !== null => $items[$from] ?? null,
            default => LoopItems::next($node, $loops, $graph),
        };

        return ['sentence' => $said['sentence']] + $said['go_on'] + [
            'step' => $node,
            'not_again' => array_values(array_filter($verdict['not_again'], fn (string $id) => ! isset($again[$id]))),
            'next' => $verdict['place'] === HaltPlace::WAIT ? $this->next($run, $said['last']) : null,
        ] + LoopItems::said($item);
    }

    /**
     * @param  array{place: ?string, why: ?CannotGoOn, stopped: bool}  $verdict
     * @param  ?string  $host  the host's reason against queueing a run
     * @return array{array<string, mixed>, ?string} the offer as the list says it, and the sentence of its reason
     */
    private function offer(array $verdict, ?Halt $last, ?string $host): array
    {
        $why = $verdict['why'];
        $reason = $why?->reason;
        $sentence = $why?->getMessage();
        if ($host !== null && self::hostCounts($why)) {
            [$reason, $sentence] = [RunNow::HOST, $host];
        }

        $offer = [
            'can' => $reason === null,
            'stopped' => $verdict['stopped'],
            'place' => $verdict['place'],
            // A limit leaves no step's row to go on from.
            'failed_step' => ! $verdict['stopped'] && in_array($verdict['place'], HaltPlace::AT_A_STEP, true) && $last?->from_step !== null,
            'reason' => $reason,
        ];

        // The list says the sentence only where the queue or the host stands in the way of every run.
        return [$offer + ($reason === CannotGoOn::QUEUE || $reason === RunNow::HOST ? ['sentence' => $sentence] : []), $sentence];
    }

    /** Whether the host's reason counts beside the run's own: ahead of the queue, as a press asks them, and of nothing else. */
    private static function hostCounts(?CannotGoOn $why): bool
    {
        return $why === null || $why->reason === CannotGoOn::QUEUE;
    }

    /**
     * What the stopped run waited for, and goes back to.
     *
     * @return array{kind: string, due_at: ?string, passed: bool, run: ?int, goes_on: bool, own: bool}|null
     */
    private function next(Run $run, ?Halt $halt): ?array
    {
        $wait = $halt === null ? null : Wait::query()->useWritePdo()->whereKey($halt->wait_id)->first(['id', 'kind', 'due_at', 'shown']);
        if ($wait === null) {
            return null;
        }
        $type = $run->steps->firstWhere('sequence', $halt->from_step)?->type;
        $awaited = $wait->awaited();
        $time = $wait->kind === WaitKind::TIME;

        return [
            'kind' => $wait->kind,
            'due_at' => $time ? EvaluationResource::date($wait->due_at) : null,
            'passed' => $time && $wait->due_at?->isPast() === true,
            'run' => $awaited,
            'goes_on' => $awaited !== null && $this->goesOn($awaited),
            'own' => ! $this->packages($type),
        ];
    }

    /** Whether the called run still plays or goes on with its caller: no where it has ended. */
    private function goesOn(int $id): bool
    {
        $called = Run::query()->useWritePdo()->find($id);

        return $called !== null && (in_array($called->status, RunStatus::UNDER_WAY, true) || $this->halted->goesOnWith($called) !== null);
    }

    /** Whether the step's type is one of the package's own that waits. */
    private function packages(?string $type): bool
    {
        try {
            $class = $type === null ? null : $this->registry->nodeType($type)::class;
        } catch (\Throwable) {
            return false;
        }

        return in_array($class, [ApprovalNode::class, DelayNode::class, SubflowNode::class], true);
    }
}
