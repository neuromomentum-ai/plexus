<?php

namespace NeuroMomentum\Plexus\Queued;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\Resources\WaitResource;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Exceptions\WaitAnswered;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\WaitAnswer;
use NeuroMomentum\Plexus\Runs\WaitKind;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\Reporting;

/**
 * The taking on of runs that wait. Not a singleton: Fences, Breaker and the interpreter are resolved at each call, as
 * QueuedRuns resolves them, so one bound later or in a test is the one used.
 *
 * What makes one taker of a wait the only one is a conditional write on the wait and one on its run, never the queue;
 * and the event is raised by whoever's write ended the run.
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
     * Answers a person's wait, yes or no, once. A wait that is not a person's, a name of blanks alone, a note longer
     * than Lengths::NOTE characters once trimmed and a no without a note are refused before anything is written. The
     * answer is written only over a wait still open; when it was, its job is handed over (send()), and a hand-over that throws is reported and the answer kept. When another answer
     * was there first, the same answer is answered with the run as it stands, and any other refused with WaitAnswered.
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
     * Stops a run that waits, once: in one transaction its wait is held, the step it left open at the wait is closed
     * with the failure `stopped`, the wait's snapshot is cleared, and the run is failed with the failure `stopped` and
     * Wait::stoppedBy(); a write of these that fails rolls them all back and is thrown. An open wait is held by closing
     * it `stopped` with the name and the note. A wait answered so that the run goes on and not yet taken on by a job
     * (no queue played it yet, or none plays it) keeps its answer, and the note is not kept: it is held by a locking
     * read while no job has taken it on, the wait's row first as a job's claim writes it, so that the run's own
     * conditional write decides between the stop and a job (claim()): a job that comes after the stop takes nothing.
     * The event is raised after the commit, and a listener that throws is reported; no job is handed over. A run that does not wait, a name of blanks alone and
     * a note longer than Lengths::NOTE characters once trimmed are refused before anything is written; a run whose
     * wait was stopped already, or taken on by a job, is refused with WaitAnswered, and so is a stop that read the
     * wait open when an answer closed it before the stop's write.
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
            $closed = $held && $run->close(['status' => RunStatus::FAILED, 'failure' => RunFailure::STOPPED, 'error' => $sentence, 'finished_at' => now()], RunStatus::WAITING);

            if ($closed) {
                // The step first: it reads its time from the snapshot the wait still holds. Not quietly: a step that
                // cannot be closed undoes the whole stop, so a failed run never holds an open step.
                $interpreter = app(Interpreter::class);
                $interpreter->closeWaitingStep($wait, $sentence, RunFailure::STOPPED, quietly: false);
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

        return $run;
    }

    /**
     * Hands the job that takes an answered wait's run on to the queue: the one hand-over, for an answer and for the
     * sweep. Where no queue plays it later (the connection a ResumeRun goes to, a host's queue route included, is sync,
     * null, deferred or background, or names none: Worker::works()), nothing is written and false is answered, so no answer is ever played inside the call that gives it.
     * Otherwise the wait's `dispatched_at` is set now and the job is handed over once the write's transaction has
     * committed, on the connection and the queue the queued runs use, for the flow's seconds (the default time limit
     * when the flow is gone, for the job to close the run as gone) and the slack; a hand-over that throws is reported,
     * and the answer is kept for the sweep to hand over again. False says only that no queue plays it later.
     */
    public function send(Wait $wait): bool
    {
        if (! Worker::works(ResumeRun::class)) {
            return false;
        }

        $flow = Flow::query()->find($wait->flow_id);
        $seconds = $flow === null ? Config::timeLimit() : QueuedRuns::seconds($flow);

        Wait::query()->whereKey($wait->getKey())->update(['dispatched_at' => now()]);

        DB::connection($wait->getConnectionName())->afterCommit(function () use ($wait, $seconds) {
            try {
                // The job carries beforeCommit(): this is already after the commit, and a queue that waits for one
                // would push it outside this catch.
                $job = (new ResumeRun($wait->getKey(), $seconds + QueuedRuns::SLACK_SECONDS))
                    ->onConnection(PlexusConfig::queueConnection())
                    ->onQueue(Config::queue())
                    ->beforeCommit();
                app(Dispatcher::class)->dispatch($job);
            } catch (\Throwable $error) {
                Reporting::quietly($error);
            }
        });

        return true;
    }

    /**
     * What the per-minute tick does with the waits, found in one statement: the open waits whose due_at has come, and
     * the waits answered so that their run goes on and not taken on by a job (their resumed_at null), still holding their
     * snapshot (a stop clears it), whose hand-over was never written or is older than Config::expireMinutes(). Each answered one whose run still waits is handed over
     * again (`sent`). Each open one is closed by a conditional write, `none` for a person's and `passed` for a time, and
     * when the write changed it, its job is handed over (`closed`). `held` counts what could not be handed over: no queue
     * plays it later. Nothing more is asked when nothing is found. What one wait throws is reported and costs that wait
     * alone; the first of it is returned (`fault`) for the caller to say. The caller asks Wait::migrated() first.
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

        foreach ($due as $wait) {
            // A wait closed and not handed over is handed over by a later tick, as an answer no job took.
            try {
                $answer = $wait->kind === WaitKind::PERSON ? WaitAnswer::NONE : WaitAnswer::PASSED;
                if (Wait::query()->whereKey($wait->getKey())->whereNull('answer')->update(['answer' => $answer, 'answered_at' => $now]) !== 1) {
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
     * The wait as the answer that closed it was committed, for one whose conditional write changed nothing: a locking
     * read, so that inside a transaction whose snapshot is older than that answer (REPEATABLE READ, on MariaDB and
     * MySQL) the answer is read and not the open wait the snapshot still holds.
     */
    private function asItStands(Wait $wait): Wait
    {
        return Wait::query()->useWritePdo()->sharedLock()->findOrFail($wait->getKey());
    }

    /** A name as one is credited (Actor::named()), or a refusal for a name of blanks alone. */
    private static function named(string $by): string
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
     * Takes the run of an answered wait on, once, and plays it on from the wait. The wait (answered so that the run goes
     * on, and not yet taken on) and its run (still waiting) are claimed in one transaction, or nothing is taken and
     * nothing raised. Then a flow or a version gone since fails the run; the fences that speak of the flow are asked
     * again, since what they said when it started may no longer hold, and a refusal fails the run with their reason,
     * an ending and not a refusal, for the run had begun; otherwise the run plays on, for the flow's seconds or the
     * job's $timeout less the slack, whichever is the less. A run failed here has the step it left open at its wait
     * closed with its failure and error. A wait that is not there is nothing.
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
            $this->fail($row, $waitRow, ['status' => RunStatus::FAILED, 'failure' => $refusal->reason, 'error' => self::refusedSentence($refusal), 'finished_at' => now()]);

            return;
        }

        // The flow's limit as it reads now, and never more than the job itself may live.
        $deadline = microtime(true) + min(QueuedRuns::seconds($flow), $timeout - QueuedRuns::SLACK_SECONDS);
        if (app(Interpreter::class)->resume($row, $waitRow, $deadline, $flow->setting('budget') !== null)) {
            app(Breaker::class)->report($flow, $row);
            $this->ended($row);
        }
    }

    /**
     * Closes as abandoned the run a resume job the queue gave up had taken on, and nothing else: only when its wait was
     * taken on (its resumed_at) and is still the run's latest (no later wait of the run), and only over a run still
     * running. Its waiting step is closed, its snapshot cleared, and the event raised. A run that still waits, or that
     * waits or plays in a later round, is left as it is. A wait that is not there is nothing.
     */
    public function abandon(int $wait): void
    {
        $row = Wait::query()->useWritePdo()->find($wait);
        if ($row === null || $row->resumed_at === null) {
            return;
        }

        if (Wait::query()->useWritePdo()->where('run_id', $row->run_id)->where('id', '>', $row->getKey())->exists()) {
            return;
        }

        $run = Run::query()->useWritePdo()->find($row->run_id);
        if ($run !== null) {
            $this->fail($run, $row, Run::abandonedEnding());
        }
    }

    /** What a run says that the fences refused as it went on: the flow's words for the refusal, or which fence it was. */
    private static function refusedSentence(Refusal $refusal): string
    {
        return $refusal->text !== '' ? $refusal->text : "The fences refused the run as it went on ({$refusal->reason}).";
    }

    /**
     * Takes the wait and its run on, now, in one transaction: the wait while it is answered so that the run goes on and
     * no job has taken it on, the run while it waits. True when both were written; otherwise neither is. A claim that
     * throws is rolled back and reported, and answers false: nothing was taken, so the job's failed() abandons nothing,
     * and the sweep sends the job again while the run still waits.
     */
    private function claim(int $wait, int $run): bool
    {
        $connection = DB::connection((new Run)->getConnectionName());
        $now = now();

        $connection->beginTransaction();
        try {
            $claimed = Wait::query()->whereKey($wait)->whereIn('answer', WaitAnswer::GOES_ON)->whereNull('resumed_at')->update(['resumed_at' => $now]) === 1
                && Run::query()->whereKey($run)->where('status', RunStatus::WAITING)->update(['status' => RunStatus::RUNNING, 'resumed_at' => $now]) === 1;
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
     * wait's snapshot and raises the event. A snapshot that cannot be cleared is reported: the run has ended.
     */
    private function fail(Run $run, Wait $wait, array $ending): void
    {
        if ($run->close($ending, RunStatus::RUNNING)) {
            $interpreter = app(Interpreter::class);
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
     * Raises the event once the writes that ended the run have committed; with $reporting, a listener that throws is
     * reported and the call that ended the run answers it as ended.
     */
    private function ended(Run $run, bool $reporting = false): void
    {
        DB::connection($run->getConnectionName())->afterCommit(function () use ($run, $reporting) {
            try {
                event(new RunEnded($run));
            } catch (\Throwable $error) {
                $reporting ? Reporting::quietly($error) : throw $error;
            }
        });
    }
}
