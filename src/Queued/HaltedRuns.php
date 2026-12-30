<?php

namespace NeuroMomentum\Plexus\Queued;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Loops;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\GoOnRun;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\FailNode;
use NeuroMomentum\Plexus\Runs\CannotGoOn;
use NeuroMomentum\Plexus\Runs\HaltPlace;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Runs\WaitKind;
use NeuroMomentum\Plexus\Support\LockedRow;
use NeuroMomentum\Plexus\Support\Options;

/** The runs that ended failed or were stopped: whether each can go on, and the going on itself. */
class HaltedRuns
{
    /**
     * What each of these runs offers, by run id: where it would go on (`place`, a HaltPlace, and `node`), the steps
     * after that one (`not_again`), why it cannot go on (`why`, null when it can), its states as kept() reads them
     * (`kept`) and the latest state of the run that called it (`caller`). A run with nothing to offer is left out. Only
     * the ids of $runs are used; the rest is read from the writer.
     *
     * @param  Collection<int, Run>  $runs
     * @return array<int, array{place: ?string, node: ?string, not_again: list<string>, stopped: bool, why: ?CannotGoOn, kept: Collection<int, Halt>, caller: ?Halt}>
     */
    public function verdicts(Collection $runs): array
    {
        if ($runs->isEmpty() || ! Halt::migrated()) {
            return [];
        }

        $ended = $this->ended($runs->map(fn (Run $run) => $run->getKey())->values()->all());
        if ($ended->isEmpty()) {
            return [];
        }

        $callers = $ended->filter(fn (Run $run) => $run->calledBy() !== null)->map(fn (Run $run) => $run->calledBy());
        $kept = $this->kept([...$ended->modelKeys(), ...$callers->values()->all()]);
        // The latest of each run's and each caller's.
        $halts = $kept->map(fn ($states) => $states->last());
        // The number of each run's last step row; a run with none is left out.
        $last = Step::query()->useWritePdo()->whereIn('run_id', $ended->modelKeys())->groupBy('run_id')
            ->select('run_id')->selectRaw('max(sequence) as last')->toBase()->get()
            ->mapWithKeys(fn (object $steps) => [(int) $steps->run_id => (int) $steps->last]);
        $after = $this->playedAfter($halts->toBase()->only($ended->modelKeys()));
        $awaited = $this->awaitedByStoppedCallers($halts->toBase()->only($callers->values()->all()));
        $later = $this->latestTurns($ended->pluck('thread_id')->filter()->unique()->values()->all());
        $max = app(Options::class)->maxSteps();
        $counted = self::counted($last, $halts, $max);
        $works = [];

        $verdicts = [];
        foreach ($ended as $run) {
            $id = $run->getKey();
            $played = $last->get($id);
            $halt = $halts->get($id);
            $untaken = $halt?->taken_at === null ? $halt : null;
            $place = $played === null ? HaltPlace::START : $untaken?->place;
            $from = $played === null ? null : $untaken;
            $caller = $run->calledBy();

            $why = match (true) {
                ! $run->flow_exists || ! $run->version_exists => CannotGoOn::gone(),
                $run->triggered_by === StartedBy::EVALUATION => CannotGoOn::evaluation(),
                $caller !== null && ($awaited[$caller] ?? null) !== $id => CannotGoOn::taken($caller),
                self::hasLaterTurn($run, $later) => CannotGoOn::conversation(),
                default => $played === null ? null : $this->whyNotFromAStep($run, $halt, $counted[$id], $max),
            };
            if ($why === null) {
                // A stopped run goes back to wait and its answer's job takes it on; any other has a job of its own.
                $job = $place === HaltPlace::WAIT ? ResumeRun::class : GoOnRun::class;
                $why = ($works[$job] ??= Worker::works($job)) ? null : CannotGoOn::queue();
            }

            $verdicts[$id] = [
                'place' => $place,
                'node' => $from?->node_id,
                'not_again' => $from === null ? [] : $after->get($id, []),
                'stopped' => $run->failure === RunFailure::STOPPED,
                'why' => $why,
                'kept' => $kept->get($id) ?? new Collection,
                'caller' => $halts->get($caller),
            ];
        }

        return $verdicts;
    }

    /**
     * The kept states of these runs, oldest first, by run id, without context or shown, read from the writer. The
     * table is the caller's to ask after.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Collection<int, Halt>>
     */
    public function kept(array $ids): Collection
    {
        return Halt::query()->useWritePdo()->whereIn('run_id', $ids)->orderBy('id')
            ->get(Halt::KEPT_COLUMNS)
            ->toBase()->groupBy('run_id');
    }

    /**
     * The state a called run goes back to wait from with its caller, its latest; null where it does not go back.
     */
    public function goesOnWith(Run $called): ?Halt
    {
        // Read ahead of the verdict: putBack() writes only over the state read here.
        $read = Halt::latestOf($called);
        // One queued, running or waiting has no verdict, and only a stopped one goes back to wait.
        $verdict = $this->verdicts(new Collection([$called]))[$called->getKey()] ?? null;
        $goes = $verdict !== null && $verdict['stopped'] && $verdict['why'] === null && $verdict['place'] === HaltPlace::WAIT;

        return $goes ? $read : null;
    }

    /**
     * Sends a run on. A failed one: asks the fences, writes it as queued again and hands over a GoOnRun. A stopped one:
     * puts it back to wait, with the called runs stopped under it, and no fence is asked. The host's own reason against
     * it is the caller's to ask first. A refusal is given back and nothing is written.
     *
     * @param  string  $by  who asked, as its caller has cut it to the column
     *
     * @throws CannotGoOn
     */
    public function goOn(Run $run, string $by): Run|Refusal
    {
        if (! Halt::migrated()) {
            throw CannotGoOn::notMigrated();
        }

        // Read before the verdict: the write below is made only if this is still the latest, at this turn.
        $read = Halt::latestOf($run);
        $verdict = $this->verdicts(new Collection([$run]))[$run->getKey()] ?? null;
        if ($verdict === null) {
            throw $this->whyNothingIsOffered($run);
        }
        $why = $verdict['why'];
        if ($why !== null) {
            // A state taken between the two reads of the verdict is another's going on, not one that broke off.
            $sent = $why->reason === CannotGoOn::BROKE_OFF && Halt::latestOf($run)?->taken_at !== null && $this->statusOf($run) !== RunStatus::FAILED;

            throw $sent ? CannotGoOn::already() : $why;
        }
        // A stop or a failure that committed between the two reads left a state this press has not read.
        if ($read === null && ($verdict['place'] === HaltPlace::WAIT || Halt::latestOf($run) !== null)) {
            throw CannotGoOn::already();
        }
        if ($verdict['place'] === HaltPlace::WAIT) {
            return $this->waitAgain($run, $read, $verdict['caller'], $by);
        }

        $row = Run::query()->useWritePdo()->find($run->getKey());
        $flow = $row?->flow;
        $version = $row?->version;
        if ($flow === null || $version === null) {
            throw CannotGoOn::gone();
        }
        $expired = null;
        $sent = null;
        $admitted = Chain::again($row) ?? app(Fences::class)->admit($flow, $version, $row->thread, $row->caller, $row->tag, function () use ($row, $read, $verdict, $by, &$expired, &$sent): Run {
            [$expired, $sent] = $this->queueAgain($row, $read, $verdict['caller'], $by);

            return $row;
        });
        if ($admitted instanceof Refusal) {
            return $admitted;
        }

        if ($expired !== null) {
            app(WaitingRuns::class)->ended($expired, reporting: true);
        }
        $this->handOver($row, $sent, QueuedRuns::timeout($flow));

        return $row->refresh();
    }

    /**
     * Plays the going on number $turn of the kept state $halt, once: nothing where that is not the run's latest state
     * at that turn, or was taken. A run past its minutes, refused by a fence or with a later turn in its conversation
     * is closed, and its state kept untaken.
     */
    public function play(int $halt, int $turn, int $asked, int $timeout): void
    {
        $ahead = $this->refusalAhead($halt, $turn);

        // The run that was closed, or the run that was taken with the state to play it from.
        [$run, $from] = $this->whileLatest($halt, $turn, function (Run $run, Halt $state) use ($asked, $ahead): ?array {
            if ($state->taken_at !== null || $run->status !== RunStatus::QUEUED) {
                return null;
            }
            if (Config::jobExpired($asked)) {
                return $run->close(Run::expiredEnding(true), RunStatus::QUEUED) ? [$run, null] : null;
            }
            if ($run->expire()) {
                return [$run, null];
            }
            // Asked here, under the lock, where the run could not be read for it before.
            [$refusal] = $ahead ?? $this->refusalOf($run) ?? [null];
            if (($ending = $this->endingInPlaceOfPlay($run, $state, $refusal)) !== null) {
                return $run->close($ending, RunStatus::QUEUED) ? [$run, null] : null;
            }

            return $this->take($run, $state) ? [$run, $state] : null;
        }) ?? [null, null];

        if ($run === null) {
            return;
        }
        if ($from === null) {
            app(WaitingRuns::class)->ended($run);

            return;
        }

        QueuedRuns::playAndTell(
            $run,
            $timeout,
            fn (float $deadline, bool $budgeted) => app(Interpreter::class)
                ->goOn($run, $from, $run->thread, $deadline, $budgeted),
            fn (Run $run) => app(WaitingRuns::class)->ended($run),
        );
    }

    /**
     * Closes as abandoned the run of a GoOnRun the queue gave up: queued before the taking, running after it, and only
     * while this going on is still what the run does.
     */
    public function abandon(int $halt, int $turn): void
    {
        $closed = $this->whileLatest($halt, $turn, function (Run $run, Halt $state): ?Run {
            // A wait after the state's last step: the run went on to it, and another job has it from there.
            if ($state->taken_at !== null && Wait::query()->useWritePdo()->where('run_id', $run->getKey())->where('step', '>', $state->after_step)->exists()) {
                return null;
            }
            $from = $state->taken_at === null ? RunStatus::QUEUED : RunStatus::RUNNING;

            return $run->close(Run::abandonedEnding(), $from) ? $run : null;
        });

        if ($closed !== null) {
            app(WaitingRuns::class)->ended($closed);
        }
    }

    /** What is said of a press on a run that verdicts() leaves out. */
    private function whyNothingIsOffered(Run $run): CannotGoOn
    {
        $underWay = in_array($this->statusOf($run), RunStatus::UNDER_WAY, true)
            && Halt::latestOf($run)?->went_on_at !== null;

        return $underWay ? CannotGoOn::already() : CannotGoOn::notFailed();
    }

    private function statusOf(Run $run): ?string
    {
        return Run::query()->useWritePdo()->whereKey($run->getKey())->value('status');
    }

    /**
     * Puts a stopped run back to wait at the step it was stopped at, and the runs under it that go on with it, all or
     * none. Then, from the top down, raises each event and ends a wait that has nothing to wait for.
     */
    private function waitAgain(Run $run, Halt $read, ?Halt $caller, string $by): Run
    {
        $chain = [[$run, $read], ...$this->calledToGoOn($read)];

        $waiting = $run->getConnection()->transaction(function () use ($run, $read, $caller, $chain, $by) {
            $this->holdCaller($run, $read, $caller);
            $waiting = [];
            foreach ($chain as [$stopped, $state]) {
                try {
                    // A transaction of its own inside the press's, so a link left out has written nothing.
                    $waiting[] = $stopped->getConnection()->transaction(fn () => $this->putBack($stopped, $state, $by));
                } catch (CannotGoOn $error) {
                    if ($waiting === []) {
                        throw $error;
                    }

                    // Another press sent this called run on first: it, and those under it, are that press's.
                    break;
                }
            }

            return $waiting;
        });

        foreach ($waiting as [$row, $wait]) {
            app(Interpreter::class)->raiseWaiting($row, $wait);
            // After a host's commit: an older view of the database may still read the called run as it was.
            $row->getConnection()->afterCommit(fn () => app(WaitingRuns::class)->closeIfOver($wait));
        }

        return $waiting[0][0]->refresh();
    }

    /**
     * The runs under a stopped run that go on with it, from the top down, each with its latest state: the run its wait
     * was for, where that one was stopped and can go on, and so on under it. Asked before anything is written: once its
     * caller waits again, a run reads as one whose failure was taken.
     *
     * @return list<array{Run, Halt}>
     */
    private function calledToGoOn(Halt $state): array
    {
        $chain = [];
        while (($id = Wait::query()->useWritePdo()->find($state->wait_id, ['id', 'kind', 'shown'])?->awaited()) !== null) {
            $called = Run::query()->useWritePdo()->find($id);
            $read = $called === null ? null : $this->goesOnWith($called);
            if ($read === null) {
                break;
            }
            $state = $read;
            $chain[] = [$called, $state];
        }

        return $chain;
    }

    /**
     * Writes one stopped run of a press as waiting again, over its state as it was read. It begins with a write: SQLite
     * refuses at once one that reads first where another process commits in between.
     *
     * @return array{Run, Wait}
     *
     * @throws CannotGoOn where another press or ending came in between
     */
    private function putBack(Run $run, #[\SensitiveParameter] Halt $read, string $by): array
    {
        $state = self::sendOn($read, $by);
        if (Halt::latestOf($run)?->getKey() !== $state->getKey()) {
            throw CannotGoOn::already();
        }
        $this->leaveFailed($run, RunStatus::WAITING);
        $row = Run::query()->useWritePdo()->findOrFail($run->getKey());

        return [$row, $this->newWait($row, $state)];
    }

    /**
     * The new open step and wait rows of a run put back to wait, made from the state its stop kept, which is then taken.
     * The old rows stay.
     */
    private function newWait(Run $run, #[\SensitiveParameter] Halt $state): Wait
    {
        $stopped = $run->steps()->where('sequence', $state->from_step)->firstOrFail();
        $old = Wait::query()->useWritePdo()->findOrFail($state->wait_id);
        $step = $run->openStep($state->after_step + 1, $stopped->node_id, $stopped->type, ['input' => $stopped->input]);
        // A person has the whole of the first limit again; a time and a called run keep their own.
        $limit = $old->kind === WaitKind::PERSON ? $state->limit_seconds : null;

        $wait = app(Interpreter::class)->withoutState(fn () => Wait::create([
            'run_id' => $run->getKey(),
            'flow_id' => $run->flow_id,
            'node_id' => $old->node_id,
            'step' => $step->sequence,
            'kind' => $old->kind,
            'round' => $old->round,
            'shown' => $state->shown,
            'due_at' => $limit === null ? $old->due_at : now()->addSeconds($limit),
            'context' => ['sequence' => $step->sequence, 'step_ms' => 0] + $state->context,
        ]));
        $state->markTaken();

        return $wait;
    }

    /** What a state is written with as its run is sent on. */
    private static function sent(string $by): array
    {
        return ['went_on_at' => now(), 'by' => $by];
    }

    /**
     * Writes an untaken state as sent on one time more, over it as it was read, and gives it as it is then.
     *
     * @param  array<string, mixed>  $also
     *
     * @throws CannotGoOn where another press or ending came in between
     */
    private static function sendOn(#[\SensitiveParameter] Halt $read, string $by, array $also = []): Halt
    {
        $written = Halt::query()->whereKey($read->getKey())->where('turn', $read->turn)->whereNull('taken_at')
            ->update(self::sent($by) + $also + ['turn' => $read->turn + 1]);
        if ($written !== 1) {
            throw CannotGoOn::already();
        }

        return Halt::query()->useWritePdo()->findOrFail($read->getKey());
    }

    /** The state's row, locked, while it is at $turn; null where it is not. */
    private function held(int $halt, int $turn): ?Halt
    {
        return LockedRow::first(Halt::query()->whereKey($halt)->where('turn', $turn), ['turn' => $turn]);
    }

    /** Writes a failed run over to $status, with nothing of its ending left; ALREADY where it is not failed. */
    private function leaveFailed(Run $run, string $status, ?Closure $also = null): void
    {
        $written = Run::query()->whereKey($run->getKey())->where('status', RunStatus::FAILED)->when($also !== null, $also)->update([
            'status' => $status, 'failure' => null, 'error' => null, 'finished_at' => null, 'output' => null, 'resumed_at' => now(),
        ]);
        if ($written !== 1) {
            throw CannotGoOn::already();
        }
    }

    /**
     * Writes a failed run as queued again and its state as sent on one time more, in one transaction. The rows
     * are locked from the top down, as putBack() does: the caller's state, the run's own and the run.
     *
     * @param  ?Halt  $read  the run's latest state as it was before the verdict
     * @param  ?Halt  $caller  the latest state of the run that called it, as the verdict read it
     * @return array{?Run, Halt} a copy of the run as closed, where it was one no job had come for, and the state
     *
     * @throws CannotGoOn when another press or ending came in between
     */
    private function queueAgain(Run $run, ?Halt $read, ?Halt $caller, string $by): array
    {
        return $run->getConnection()->transaction(function () use ($run, $read, $caller, $by) {
            $this->holdCaller($run, $read, $caller);
            $state = null;
            if ($read !== null && (($state = $this->held($read->getKey(), $read->turn)) === null || Halt::latestOf($run)?->getKey() !== $read->getKey())) {
                throw CannotGoOn::already();
            }

            $expired = null;
            $stored = $run;
            if ($run->status === RunStatus::QUEUED) {
                if ($run->expire()) {
                    $expired = clone $run;
                } else {
                    // The tick closed it first: the ending is what the row has now.
                    $stored = Run::query()->useWritePdo()->lockForUpdate()->findOrFail($run->getKey());
                }
            }
            $ending = ['failure' => $stored->failure, 'halted_at' => $stored->finished_at];

            // Every going on writes resumed_at, so one made since the run was read changed it: the update asks that,
            // which needs no locking read of rows that may not be there. A run with no state read never went on.
            $at = $read === null ? null : $run->getAttributes()['resumed_at'] ?? null;
            $this->leaveFailed($run, RunStatus::QUEUED, fn (Builder $unsent) => $unsent->lastResumedAt($at));

            // A run with no step row goes from its start, whatever its state says.
            $start = $run->steps()->exists() ? [] : ['place' => HaltPlace::START];

            if ($state !== null && $state->taken_at === null) {
                return [$expired, self::sendOn($state, $by, $start)];
            }

            return [$expired, Halt::create(self::sent($by) + $ending + [
                'run_id' => $run->getKey(), 'flow_id' => $run->flow_id, 'place' => HaltPlace::START, 'after_step' => 0, 'turn' => 1,
            ])];
        });
    }

    /**
     * Holds the caller's state until the press commits, so that the caller's own press comes wholly before or after it.
     *
     * @param  ?Halt  $read  the run's latest state as it was before the verdict
     * @param  ?Halt  $caller  the latest state of the run that called it, as the verdict read it
     *
     * @throws CannotGoOn where the caller went on first: with this run, or having taken its failure
     */
    private function holdCaller(Run $run, ?Halt $read, ?Halt $caller): void
    {
        if ($caller === null || $this->held($caller->getKey(), $caller->turn) !== null) {
            return;
        }
        $now = Halt::latestOf($run);
        $same = $now?->only('id', 'turn') === $read?->only('id', 'turn');

        throw $same ? CannotGoOn::taken($caller->run_id) : CannotGoOn::already();
    }

    /** Hands over the job of this going on; a queue that does not take it leaves the run failed and the state as it is. */
    private function handOver(Run $run, Halt $state, int $timeout): void
    {
        [$halt, $turn] = [$state->getKey(), $state->turn];
        // Written over the caller's model, which the event carries.
        $close = fn (string $why): bool => (bool) $this->whileLatest($halt, $turn, fn (Run $stored, Halt $latest): bool => $latest->taken_at === null
            && $run->close(Run::queueEnding($why), RunStatus::QUEUED));

        app(QueuedRuns::class)->send($run, fn () => new GoOnRun($halt, $turn, $timeout, time()), $close);
    }

    /**
     * Calls $then under a lock on the state's row, only while that row is at $turn and the latest of its run, so that a
     * job of an earlier turn or ending finds nothing. Answers what $then answers; null where it is not called.
     *
     * @template T
     *
     * @param  Closure(Run, Halt): T  $then
     * @return T|null
     */
    private function whileLatest(int $halt, int $turn, Closure $then): mixed
    {
        return (new Halt)->getConnection()->transaction(function () use ($halt, $turn, $then) {
            $state = $this->held($halt, $turn);
            $run = $state === null ? null : Run::query()->useWritePdo()->find($state->run_id);

            return $run === null || Halt::latestOf($run)?->getKey() !== $state->getKey() ? null : $then($run, $state);
        });
    }

    /**
     * What the fences say of a queued going on, asked before the transaction that takes it: a fence may read a cache
     * that is a table, whose fault would abort that transaction on PostgreSQL.
     *
     * @return array{?Refusal}|null as refusalOf() answers; null also where the state is taken, moved on or its run is
     *                              not queued: nothing was asked then, which is not nothing against it
     */
    private function refusalAhead(int $halt, int $turn): ?array
    {
        $id = Halt::query()->useWritePdo()->whereKey($halt)->where('turn', $turn)->whereNull('taken_at')->value('run_id');
        $run = $id === null ? null : Run::query()->useWritePdo()->where('status', RunStatus::QUEUED)->find($id);

        return $run === null ? null : $this->refusalOf($run);
    }

    /**
     * What the chain and the fences say against playing the run, null in the list for nothing against it. No list
     * where the run has no flow or version to ask of.
     *
     * @return array{?Refusal}|null
     */
    private function refusalOf(Run $run): ?array
    {
        $flow = $run->flow;
        $version = $run->version;

        return $flow === null || $version === null ? null : [Chain::andFencesAgain($run, $flow, $version)];
    }

    /**
     * The failed ending of a queued going on that is not to be played, or null.
     *
     * @return array<string, mixed>|null
     */
    private function endingInPlaceOfPlay(Run $run, Halt $state, ?Refusal $refusal): ?array
    {
        if ($run->flow === null || $run->version === null) {
            return Run::goneEnding();
        }
        if ($refusal !== null) {
            return Run::failedEnding($refusal->reason, WaitingRuns::refusedSentence($refusal));
        }
        if (self::hasLaterTurn($run, $this->latestTurns(array_filter([$run->thread_id])))) {
            return Run::failedEnding($state->failure, CannotGoOn::conversation()->getMessage());
        }

        return null;
    }

    /** Takes a queued run on from $state, which keeps its context in memory only. */
    private function take(Run $run, Halt $state): bool
    {
        $context = $state->context ?? [];
        $counted = Run::countsFailedSteps() && isset($context['failed_steps']) ? ['failed_steps' => $context['failed_steps']] : [];
        if (! $run->close(['status' => RunStatus::RUNNING, 'resumed_at' => now()] + $counted, RunStatus::QUEUED)) {
            return false;
        }
        $state->markTaken();

        return true;
    }

    /**
     * The node ids of the steps played after the one each of these kept states goes on from, each once and without a
     * step of the type fail, by run id. A state with no such step, as at a limit, has none.
     *
     * @param  Collection<int, Halt>  $halts  the runs' latest
     * @return Collection<int, list<string>>
     */
    private function playedAfter(Collection $halts): Collection
    {
        $from = $halts->filter(fn (Halt $halt) => $halt->taken_at === null && $halt->from_step !== null);
        if ($from->isEmpty()) {
            return $from->toBase();
        }

        $rows = Step::query()->useWritePdo()->where('type', '!=', FailNode::TYPE)
            ->where(function ($query) use ($from) {
                foreach ($from as $halt) {
                    $query->orWhere(fn ($run) => $run->where('run_id', $halt->run_id)->where('sequence', '>', $halt->from_step)->where('sequence', '<=', $halt->after_step));
                }
            })
            ->orderBy('sequence')->toBase()->get(['run_id', 'node_id']);

        return $rows->groupBy('run_id')->map(fn (Collection $steps) => $steps->pluck('node_id')->unique()->values()->all());
    }

    /**
     * Those of these runs that failed, or wait on the queue past their minutes, with whether their flow and version
     * are still stored.
     *
     * @param  list<int>  $ids
     * @return \Illuminate\Database\Eloquent\Collection<int, Run>
     */
    private function ended(array $ids): Collection
    {
        return Run::query()->useWritePdo()->whereKey($ids)->whereIn('status', RunStatus::GOES_ON)
            ->select([
                'id', 'status', 'failure', 'error', 'triggered_by', 'thread_id', 'origin_run_id', 'started_at', 'resumed_at',
                ...(Run::countsFailedSteps() ? ['failed_steps'] : []),
            ])
            ->withExists(['flow', 'version'])
            ->get()
            ->filter(fn (Run $run) => $run->status === RunStatus::FAILED || $run->waitedTooLong());
    }

    /**
     * For each of these callers that is stored and stopped, the run it waited for, by the caller's id: its latest kept
     * state goes back to a wait for a run and is not taken on.
     *
     * @param  Collection<int, Halt>  $halts  the callers' latest, by run id
     * @return array<int, int>
     */
    private function awaitedByStoppedCallers(Collection $halts): array
    {
        $stopped = $halts->filter(fn (Halt $halt) => $halt->place === HaltPlace::WAIT && $halt->taken_at === null);
        if ($stopped->isEmpty()) {
            return [];
        }
        // Without foreign keys a deleted run leaves its kept states behind.
        $stored = Run::query()->useWritePdo()->whereKey($stopped->keys()->all())->pluck('id')->flip()->all();

        return Wait::query()->useWritePdo()->whereKey($stopped->pluck('wait_id')->all())->where('kind', WaitKind::RUN)->get(['id', 'run_id', 'kind', 'shown'])
            ->mapWithKeys(fn (Wait $wait) => [(int) $wait->run_id => $wait->awaited()])
            ->filter()
            ->intersectByKeys($stored)
            ->all();
    }

    /**
     * The id of the last turn of each of these conversations: its latest run that was not refused.
     *
     * @param  list<string>  $threads
     * @return array<string, int>
     */
    private function latestTurns(array $threads): array
    {
        if ($threads === []) {
            return [];
        }

        return Run::query()->useWritePdo()->whereIn('thread_id', $threads)->where('status', '!=', RunStatus::REFUSED)
            ->groupBy('thread_id')->select('thread_id')->selectRaw('max(id) as latest')->toBase()->get()
            ->mapWithKeys(fn (object $turn) => [$turn->thread_id => (int) $turn->latest])
            ->all();
    }

    /**
     * Whether the run's conversation has a turn after it; a run on no thread has none.
     *
     * @param  array<string, int>  $latest  latestTurns() of its conversation
     */
    private static function hasLaterTurn(Run $run, array $latest): bool
    {
        return $run->thread_id !== null && ($latest[$run->thread_id] ?? 0) > $run->getKey();
    }

    /**
     * How many steps of each run count in the limit where it would go on, by run id. The kept state is read only of the
     * runs whose last step's number has reached $max, one at a time, as a state may be large; for any other it is that
     * number.
     *
     * @param  Collection<int, int>  $last  the number of each run's last step row
     * @param  Collection<int, Halt>  $halts  the latest state of each run
     * @return Collection<int, int>
     */
    private static function counted(Collection $last, Collection $halts, int $max): Collection
    {
        return $last->map(function (int $played, int $id) use ($halts, $max): int {
            $halt = $played < $max ? null : $halts->get($id);
            $state = $halt === null ? null : Halt::query()->useWritePdo()->whereKey($halt->id)->value('context');

            return isset($state['data']) ? Loops::counted($state['data'], $halt->node_id, $played) : $played;
        });
    }

    /** Why a run that has step rows cannot go on from its kept state, or null. $counted is counted()'s number of it. */
    private function whyNotFromAStep(Run $run, ?Halt $halt, int $counted, int $max): ?CannotGoOn
    {
        return match (true) {
            // A taken state is that of an earlier ending: the run broke off after it went on.
            $halt?->taken_at !== null || ($halt === null && $run->error === Run::ABANDONED) => CannotGoOn::brokeOff(),
            $halt === null => $run->failure === RunFailure::STOPPED ? CannotGoOn::keptNoneStopped() : CannotGoOn::keptNone(),
            $halt->place === HaltPlace::NONE => match (true) {
                $run->failure !== RunFailure::ENDED => CannotGoOn::brokeOff(),
                // A run ended on purpose after a failure that was handled, whose state nothing held.
                $run->failedSteps() > 0 => CannotGoOn::keptNone(),
                default => CannotGoOn::ended($halt->node_id),
            },
            $counted >= $max => CannotGoOn::limit($max),
            default => null,
        };
    }
}
