<?php

namespace NeuroMomentum\Plexus\Queued;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\Resources\WaitResource;
use NeuroMomentum\Plexus\Engine\Ending;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Exceptions\WaitAnswered;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Runs\HaltPlace;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\WaitAnswer;
use NeuroMomentum\Plexus\Runs\WaitKind;
use NeuroMomentum\Plexus\Support\OpenTransactions;
use NeuroMomentum\Plexus\Support\Reporting;
use NeuroMomentum\Plexus\Triggers\Firings;

/**
 * The taking on of runs that wait. A conditional write on the wait and one on its run make one taker the only one,
 * never the queue, and the event is raised by whoever's write ended the run. Fences, Breaker and the interpreter are
 * resolved at each call, so one bound later is the one used.
 */
class WaitingRuns
{
    /**
     * The waits still open (no answer), of the flow or of all, each with its run, in the order they were stored, read
     * without the snapshot (`context`). None on a database the waits' migration has not reached.
     *
     * @return Collection<int, Wait>
     */
    public function waiting(?Flow $flow = null): Collection
    {
        if (! Wait::migrated()) {
            return new Collection;
        }

        return Wait::query()
            ->whereNull('answer')
            ->when($flow !== null, fn ($query) => $query->where('flow_id', $flow->getKey()))
            ->with('run')
            ->orderBy('id')
            ->get([...WaitResource::COLUMNS, 'dispatched_at']);
    }

    /**
     * Answers a person's wait, yes or no, once: written only over a wait still open, its job then handed over (send()).
     * An equal answer given later gets the run as it stands, any other is refused with WaitAnswered. A hand-over that
     * throws is reported, and the answer kept.
     *
     * @throws \InvalidArgumentException|WaitAnswered
     */
    public function answer(Wait $wait, bool $yes, string $by, ?string $note = null): Run
    {
        if ($wait->kind !== WaitKind::PERSON) {
            throw new \InvalidArgumentException(Wait::NOT_A_PERSONS);
        }
        $name = self::named($by);
        $why = Wait::whyNotAnswered($yes, $note);
        if ($why !== null) {
            throw new \InvalidArgumentException($why);
        }
        $note = self::noted($note);

        $answer = $yes ? WaitAnswer::YES : WaitAnswer::NO;
        $written = Wait::query()->whereKey($wait->getKey())->whereNull('answer')
            ->update(['answer' => $answer, 'note' => $note, 'answered_by' => $name, 'answered_at' => now()]) === 1;

        if ($written) {
            // The answer is kept; a hand-over that fails is reported, and the tick's sweep hands it over again.
            try {
                $this->send($wait);
            } catch (\Throwable $error) {
                Reporting::quietly($error);
            }
        } else {
            $stored = $this->asItStands($wait);
            if ($stored->answer !== $answer) {
                throw WaitAnswered::of($stored);
            }
        }

        return Run::query()->useWritePdo()->findOrFail($wait->run_id);
    }

    /**
     * Stops a run that waits: its wait, the step left open there, the snapshot and the run are written in one
     * transaction, all or none. A wait answered and not yet taken on keeps its answer and is locked first, in claim()'s
     * order: a job after the stop is turned away by the run's status alone, a stop after the job by `resumed_at`.
     *
     * @throws \InvalidArgumentException|WaitAnswered
     */
    public function stop(Run $run, string $by, ?string $note = null): Run
    {
        if ($run->status !== RunStatus::WAITING) {
            throw new \InvalidArgumentException(Wait::NOT_WAITING);
        }
        $name = self::named($by);
        if (($why = Wait::whyNotKept($note)) !== null) {
            throw new \InvalidArgumentException($why);
        }
        $note = self::noted($note);

        // Read once and never again: it holds the snapshot the step's time is read from. The run's cost and time are
        // on its row already, written when it began to wait.
        $wait = Wait::query()->useWritePdo()->where('run_id', $run->getKey())->orderByDesc('id')->firstOrFail();
        $answered = $wait->answer !== null;
        if ($answered && (! in_array($wait->answer, WaitAnswer::GOES_ON, true) || $wait->resumed_at !== null)) {
            throw WaitAnswered::of($wait);
        }

        $sentence = Wait::stoppedBy($name);
        $connection = DB::connection($run->getConnectionName());
        $before = $run->getAttributes();
        $connection->beginTransaction();
        try {
            $held = $answered
                ? Wait::query()->whereKey($wait->getKey())->whereIn('answer', WaitAnswer::GOES_ON)->whereNull('resumed_at')->lockForUpdate()->value('id') !== null
                : Wait::query()->whereKey($wait->getKey())->whereNull('answer')
                    ->update(['answer' => WaitAnswer::STOPPED, 'note' => $note, 'answered_by' => $name, 'answered_at' => now()]) === 1;
            $closed = $held && $run->close(Run::failedEnding(RunFailure::STOPPED, $sentence), RunStatus::WAITING);

            if ($closed) {
                // The step first: it reads its time from the snapshot the wait still holds. Not quietly: a step that
                // cannot be closed undoes the whole stop, so a failed run never holds an open step.
                $interpreter = app(Interpreter::class);
                $interpreter->closeWaitingStep($wait, $sentence, RunFailure::STOPPED, quietly: false);
                // Before the clearing, which takes the snapshot from the row and masks what it showed.
                $interpreter->keep($run, $this->stoppedState($run, $wait));
                $interpreter->clearSnapshot($wait);
            }
        } catch (\Throwable $error) {
            $connection->rollBack();
            // The rollback undid the row but not the model: put it back as stored.
            $run->setRawAttributes($before, true);

            throw $error;
        }

        if (! $closed) {
            // Another answer closed the wait first, or a job took it on, or the run no longer waits; close() left the
            // model as stored.
            $connection->rollBack();

            throw $held
                ? new \InvalidArgumentException(Wait::NOT_WAITING)
                : WaitAnswered::of($this->asItStands($wait));
        }
        $connection->commit();

        $this->ended($run, reporting: true);

        // The run it waited for is stopped after it, so the events come from the top down.
        if (($called = $wait->awaited()) !== null) {
            $level = $connection->transactionLevel();
            try {
                $this->stopCalled($called, $name, $note);
            } catch (\InvalidArgumentException|WaitAnswered) {
                // It has ended, or it is being played and ends by itself, or it was answered since it was read and goes on.
            } catch (\Throwable $error) {
                // The caller's transaction is gone: its commit must not pass in silence.
                if (OpenTransactions::endedByTheDatabase($connection, $level)) {
                    throw $error;
                }
                Reporting::quietly($error);
            }
        }

        return $run;
    }

    /**
     * What a stopped run keeps to be put back to wait: the wait as stop() read it, its snapshot whole, and for a
     * person the seconds its limit was.
     *
     * @return array<string, mixed>
     */
    private function stoppedState(Run $run, Wait $wait): array
    {
        $where = ['node_id' => $wait->node_id, 'from_step' => $wait->step, 'after_step' => $wait->step];
        if (! is_array($wait->context)) {
            return ['place' => HaltPlace::NONE] + $where;
        }
        $since = $wait->kind === WaitKind::PERSON ? $run->steps()->where('sequence', $wait->step)->value('started_at') : null;

        return ['place' => HaltPlace::WAIT, 'wait_id' => $wait->getKey(), 'shown' => $wait->shown] + $where + [
            'limit_seconds' => $since === null || $wait->due_at === null ? null : min(Halt::LONGEST_LIMIT, max(0, (int) $since->diffInSeconds($wait->due_at))),
        ] + $wait->context;
    }

    /**
     * stop() for the run a caller waited for, or was to wait for, by its id; one no longer stored is passed by.
     *
     * @internal for the package's own endings of a caller.
     *
     * @throws \InvalidArgumentException|WaitAnswered
     */
    public function stopCalled(int $run, string $by, ?string $note = null): void
    {
        $called = Run::query()->useWritePdo()->find($run);
        if ($called !== null) {
            $this->stop($called, $by, $note);
        }
    }

    /**
     * Answers the wait of the run that waits for $ended, once, with WaitAnswer::ENDED, and hands its job over (send()).
     * False where nothing waits for it: no origin, a caller that no longer waits, a wait already answered or for another
     * run. A fault is reported and answers false: the sweep does what is left.
     */
    public function wake(Run $ended): bool
    {
        try {
            $wait = Wait::waitingFor($ended);

            return $wait !== null && $this->closeAndSend($wait, WaitAnswer::ENDED);
        } catch (\Throwable $error) {
            Reporting::quietly($error);

            return false;
        }
    }

    /**
     * Closes and hands over at once a wait just made that has nothing to wait for: its time has passed, or the run it
     * waits for has ended. A fault is reported: the sweep does what is left.
     *
     * @internal for a run put back to wait.
     */
    public function closeIfOver(Wait $wait): void
    {
        try {
            $over = match ($wait->kind) {
                WaitKind::TIME => $wait->due_at->lte(now()),
                WaitKind::RUN => $this->whoseRunEnded(new Collection([$wait]))->isNotEmpty(),
                default => false,
            };
            if ($over) {
                $this->closeAndSend($wait, self::answerOnceOver($wait));
            }
        } catch (\Throwable $error) {
            Reporting::quietly($error);
        }
    }

    /** close() and then send(): true when this write closed the wait. */
    private function closeAndSend(Wait $wait, string $answer): bool
    {
        if (! $this->close($wait, $answer, now())) {
            return false;
        }
        $this->send($wait);

        return true;
    }

    /**
     * Hands the job of an answered wait to the queue once the write's transaction has committed. False, with nothing
     * written, when no queue plays it later (Worker::works()), so an answer never plays the run inside its own call. A
     * hand-over that throws is reported, and the sweep sends it again.
     */
    public function send(Wait $wait): bool
    {
        if (! Worker::works(ResumeRun::class)) {
            return false;
        }

        $timeout = QueuedRuns::timeout(Flow::query()->find($wait->flow_id));

        Wait::query()->whereKey($wait->getKey())->update(['dispatched_at' => now()]);

        DB::connection($wait->getConnectionName())->afterCommit(function () use ($wait, $timeout) {
            try {
                // The job carries beforeCommit(): this is already after the commit, and a queue that waits for one
                // would push it outside this catch.
                $job = QueuedRuns::onItsQueue(new ResumeRun($wait->getKey(), $timeout))->beforeCommit();
                app(Dispatcher::class)->dispatch($job);
            } catch (\Throwable $error) {
                Reporting::quietly($error);
            }
        });

        return true;
    }

    /**
     * What a tick does with the waits: an open one past its due_at is closed, one for a run once that run has ended, and
     * its job handed over (`closed`); an answered one whose job was never sent or is overdue is sent again (`sent`).
     * `held` counts those no queue plays; `fault` is the first throw. The caller asks Wait::migrated() first.
     *
     * @return array{closed: int, sent: int, held: int, fault: ?\Throwable}
     */
    public function sweep(): array
    {
        $now = now();
        $counts = ['closed' => 0, 'sent' => 0, 'held' => 0, 'fault' => null];

        // Each half reads an index of its own, merged (measured on MariaDB 11.4): (answer, due_at) the open ones by their
        // time, (resumed_at, answer) the answered ones not taken on. Put in the order of their ids here, not by the
        // statement: measured with an ORDER BY and the condition on the snapshot, MariaDB read the table whole.
        // Only what send() and the close read: a wait's context holds its run's snapshot.
        $found = Wait::query()
            ->where(fn ($query) => $query->whereNull('answer')->where('due_at', '<=', $now))
            ->orWhere(fn ($query) => $query
                ->whereIn('answer', WaitAnswer::GOES_ON)
                ->whereNull('resumed_at')
                ->whereNotNull('context')
                ->where(fn ($query) => $query->whereNull('dispatched_at')->orWhere('dispatched_at', '<', $now->copy()->subMinutes(Config::expireMinutes()))))
            ->get(['id', 'run_id', 'flow_id', 'kind', 'answer'])
            ->sortBy('id')
            ->values();
        if ($found->isEmpty()) {
            return $counts;
        }
        [$due, $lost] = $found->partition(fn (Wait $wait) => $wait->answer === null);

        // The runs are read only when an answered wait is found.
        $stillWaiting = $lost->isEmpty() ? [] : Run::query()
            ->whereIn('id', $lost->pluck('run_id')->unique()->values()->all())
            ->where('status', RunStatus::WAITING)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        foreach ($lost as $wait) {
            try {
                if (in_array((int) $wait->run_id, $stillWaiting, true)) {
                    $counts[$this->send($wait) ? 'sent' : 'held']++;
                }
            } catch (\Throwable $error) {
                Reporting::quietly($error);
                $counts['fault'] ??= $error;
            }
        }

        [$forRuns, $due] = $due->partition(fn (Wait $wait) => $wait->kind === WaitKind::RUN);
        try {
            $due = $due->concat($this->whoseRunEnded($forRuns));
        } catch (\Throwable $error) {
            Reporting::quietly($error);
            $counts['fault'] ??= $error;
        }

        foreach ($due as $wait) {
            // A wait closed and not handed over is handed over by a later tick, as an answer no job took.
            try {
                if (! $this->close($wait, self::answerOnceOver($wait), $now)) {
                    continue;
                }
                $counts['closed']++;
                if (! $this->send($wait)) {
                    $counts['held']++;
                }
            } catch (\Throwable $error) {
                Reporting::quietly($error);
                $counts['fault'] ??= $error;
            }
        }

        return $counts;
    }

    /**
     * Those of these waits for a run whose run has ended or is no longer stored.
     *
     * @param  Collection<int, Wait>  $waits
     * @return Collection<int, Wait>
     */
    private function whoseRunEnded(Collection $waits): Collection
    {
        if ($waits->isEmpty()) {
            return $waits;
        }

        // Both from the writer: a wait or a run a replica does not hold yet is not one that is gone.
        $awaited = Wait::query()->useWritePdo()->whereKey($waits->modelKeys())->get(['id', 'kind', 'shown'])
            ->mapWithKeys(fn (Wait $wait) => [$wait->getKey() => $wait->awaited()]);
        $going = Run::query()->useWritePdo()->whereIn('id', $awaited->filter()->values()->all())->get(['id', 'status'])
            ->filter(fn (Run $run) => in_array($run->status, RunStatus::UNDER_WAY, true))
            ->modelKeys();

        return $waits->reject(fn (Wait $wait) => in_array($awaited->get($wait->getKey()), $going, true));
    }

    /** The answer nobody gave that closes a wait that is over, by its kind. */
    private static function answerOnceOver(Wait $wait): string
    {
        return match ($wait->kind) {
            WaitKind::PERSON => WaitAnswer::NONE,
            WaitKind::RUN => WaitAnswer::ENDED,
            default => WaitAnswer::PASSED,
        };
    }

    /** Closes a wait with an answer nobody gave, only while it is open: true when this write closed it. */
    private function close(Wait $wait, string $answer, CarbonInterface $at): bool
    {
        return Wait::query()->whereKey($wait->getKey())->whereNull('answer')->update(['answer' => $answer, 'answered_at' => $at]) === 1;
    }

    /**
     * The wait as the answer that closed it was committed, for one whose conditional write changed nothing: a locking
     * read, so that inside a transaction whose snapshot is older than that answer (REPEATABLE READ, on MariaDB and
     * MySQL) the answer is read and not the open wait the snapshot still holds.
     */
    private function asItStands(Wait $wait): Wait
    {
        return Wait::query()->useWritePdo()->sharedLock()->findOrFail($wait->getKey());
    }

    /**
     * A name as one is credited (Actor::named()), or a refusal for a name of blanks alone.
     *
     * @internal for the package's own actions on a run.
     */
    public static function named(string $by): string
    {
        return Actor::named($by) ?? throw new \InvalidArgumentException(Wait::NAMELESS);
    }

    /** A note as it is kept: trimmed, null when nothing is left (Wait::whyNotKept() judges its length). */
    private static function noted(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : $note;
    }

    /**
     * Takes the run of an answered wait on, once (claim()), and plays it on for the flow's seconds or $timeout less the
     * slack, whichever is less. A flow or version gone, or a fence that refuses by then, fails the run: an ending and
     * not a refusal, for the run had begun.
     */
    public function resume(int $wait, int $timeout): void
    {
        $run = Wait::query()->useWritePdo()->whereKey($wait)->value('run_id');
        if ($run === null || ! $this->claim($wait, $run)) {
            return;
        }

        // Read after the claim, so that the wait holds the answer the claim found. Either is gone with its flow.
        $waitRow = Wait::query()->useWritePdo()->find($wait);
        $row = Run::query()->useWritePdo()->find($run);
        if ($waitRow === null || $row === null) {
            return;
        }

        $flow = $row->flow;
        $version = $row->version;
        if ($flow === null || $version === null) {
            $this->fail($row, $waitRow, Run::goneEnding());

            return;
        }

        $refusal = app(Fences::class)->again($flow, $version);
        if ($refusal !== null) {
            // Nothing was played since the wait: the snapshot's costs and time are those of the ending.
            $state = (Interpreter::answerState($waitRow) ?? ['place' => HaltPlace::NONE]) + ['after_step' => $waitRow->step];
            $this->fail($row, $waitRow, Run::failedEnding($refusal->reason, self::refusedSentence($refusal)), $state);

            return;
        }

        if (app(Interpreter::class)->resume($row, $waitRow, QueuedRuns::deadline($flow, $timeout), $flow->setting('budget') !== null)) {
            app(Breaker::class)->report($flow, $row);
            $this->ended($row);
        }
    }

    /**
     * Closes as abandoned the run a resume job the queue gave up had taken on: only while that wait is still the run's
     * latest, the run is running and it has not ended since, so a late job of an earlier round leaves the round that
     * plays alone.
     */
    public function abandon(int $wait): void
    {
        $row = Wait::query()->useWritePdo()->find($wait);
        if ($row === null || $row->resumed_at === null) {
            return;
        }

        if (Wait::madeAfter($row->run_id, $row->getKey())) {
            return;
        }

        // An ending kept at or after the wait's step: the run has ended since, and what plays it now is a going on.
        if (Halt::migrated() && Halt::query()->useWritePdo()->where('run_id', $row->run_id)->where('after_step', '>=', $row->step)->exists()) {
            return;
        }

        $run = Run::query()->useWritePdo()->find($row->run_id);
        if ($run !== null) {
            $this->fail($run, $row, Run::abandonedEnding());
        }
    }

    /**
     * What a run says that the fences refused as it went on: the flow's words for the refusal, or which fence it was.
     *
     * @internal for the package's own takings on of a run.
     */
    public static function refusedSentence(Refusal $refusal): string
    {
        return $refusal->text !== '' ? $refusal->text : "The fences refused the run as it went on ({$refusal->reason}).";
    }

    /**
     * Takes the wait and its run on in one transaction: true when both were written, else neither is. A write that
     * throws is reported and answers false, so the job's failed() abandons nothing and the sweep sends the job again.
     */
    private function claim(int $wait, int $run): bool
    {
        $connection = DB::connection((new Run)->getConnectionName());
        $now = now();

        $connection->beginTransaction();
        try {
            // A stop keeps an answer no job had taken, whose job may still come once the run waits again, at a later
            // wait. That is asked in a statement of its own: one that waited for a row keeps the older view of others.
            $claimed = Wait::query()->whereKey($wait)->whereIn('answer', WaitAnswer::GOES_ON)->whereNull('resumed_at')
                ->update(['resumed_at' => $now]) === 1
                && Run::query()->whereKey($run)->where('status', RunStatus::WAITING)->update(['status' => RunStatus::RUNNING, 'resumed_at' => $now]) === 1
                && ! Wait::madeAfter($run, $wait);
        } catch (\Throwable $error) {
            $connection->rollBack();
            Reporting::quietly($error);

            return false;
        }
        $claimed ? $connection->commit() : $connection->rollBack();

        return $claimed;
    }

    /**
     * Writes a failed ending over the run this job took on, and when it was written closes its waiting step, clears the
     * wait's snapshot and raises the event. A snapshot that cannot be cleared is reported: the run has ended. $state,
     * where the run can go on, is kept with the ending.
     *
     * @param  array<string, mixed>|null  $state
     */
    private function fail(Run $run, Wait $wait, array $ending, #[\SensitiveParameter] ?array $state = null): void
    {
        $interpreter = app(Interpreter::class);
        $close = fn (): bool => $run->close($ending, RunStatus::RUNNING);
        if ($state === null ? $close() : $interpreter->endKeeping($run, $close, $state)) {
            $interpreter->closeWaitingStep($wait, $run->error, $run->failure);
            try {
                $interpreter->clearSnapshot($wait);
            } catch (\Throwable $clearing) {
                Reporting::quietly($clearing);
            }
            $this->ended($run);
        }
    }

    /**
     * Tells the triggers, then raises the event and wakes the run that waits for this one, once the writes that ended the
     * run have committed; with $reporting, a listener that throws is reported and the call that ended the run answers it
     * as ended.
     *
     * @internal for the package's own endings of a run.
     */
    public function ended(Run $run, bool $reporting = false): void
    {
        // Outside the closure: whether triggers are heard is asked now, and the firing waits for the commit itself.
        app(Firings::class)->ofRun($run);
        DB::connection($run->getConnectionName())->afterCommit(function () use ($run, $reporting) {
            try {
                app(Ending::class)->raise($run, $reporting);
            } finally {
                $this->wake($run);
            }
        });
    }
}
