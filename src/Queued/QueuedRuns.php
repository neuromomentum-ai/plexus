<?php

namespace NeuroMomentum\Plexus\Queued;

use Illuminate\Contracts\Bus\Dispatcher;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Exceptions\NoActiveVersion;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/**
 * The playing of queued runs. Not a singleton: Fences, Breaker and the interpreter are resolved at each call, so one
 * bound later or in a test is the one used. A conditional write on the row makes one player the only one, never the
 * queue; the event is raised by whoever's write ended the row.
 */
class QueuedRuns
{
    /** What a job's timeout adds to the flow's deadline: the time to store an ending after the last step. */
    public const SLACK_SECONDS = 30;

    /** The seconds a queued run of this flow may be played for. */
    public static function seconds(Flow $flow): int
    {
        return (int) ceil($flow->setting('time_limit') ?? Config::timeLimit());
    }

    /**
     * Asks for a run of the flow's active version and queues its job. The run that holds the key is answered: the
     * unique index makes one row of two askings. A refusal is returned unsaved unless $keepRefused. A failed hand-over
     * closes the row and is thrown; one at a commit the queue itself waits for leaves the row `queued` to expire.
     *
     * @param  Origin|null  $origin  the run that starts this one; given only where Listener::migrated()
     *
     * @throws \InvalidArgumentException|NoActiveVersion
     */
    public function ask(Flow $flow, array $input, string $by = StartedBy::MANUAL, ?string $caller = null, ?string $tag = null, ?string $key = null, bool $keepRefused = false, ?Origin $origin = null): Run
    {
        if (! in_array($by, StartedBy::QUEUED, true)) {
            throw new \InvalidArgumentException('A queued run is manual, schedule, webhook, record or event.');
        }
        self::assertKey($key);

        if ($key !== null && ($held = $this->holder($flow, $key)) !== null) {
            return $held;
        }

        $version = $flow->activeVersion ?? throw NoActiveVersion::of($flow->slug);

        $starter = $origin?->columns() ?? [];
        $admitted = Chain::refusal($origin) ?? app(Fences::class)->admit($flow, $version, null, $caller, $tag, function () use ($flow, $version, $input, $by, $caller, $tag, $key, $starter) {
            $now = now();
            $attributes = [
                'flow_id' => $flow->getKey(),
                'version_id' => $version->getKey(),
                'triggered_by' => $by,
                'caller' => $caller,
                'tag' => $tag,
                'status' => RunStatus::QUEUED,
                'input' => $input,
                'queued_at' => $now,
                'started_at' => $now,
            ] + $starter;

            return $key === null
                ? Run::create($attributes)
                : Run::query()->createOrFirst(['flow_id' => $flow->getKey(), 'request_key' => $key], $attributes);
        });
        if ($admitted instanceof Refusal) {
            if ($keepRefused) {
                return $this->refuse($flow, $version, $input, $by, $caller, $tag, $key, $admitted, $origin);
            }

            return Run::refusedUnsaved(Run::refusedColumns($flow, $version, null, $by, $caller, $tag, $input, $admitted) + $starter);
        }

        $run = $admitted;
        if (! $run->wasRecentlyCreated) {
            return $run;
        }

        try {
            $job = (new RunQueued($run->getKey(), self::seconds($flow) + self::SLACK_SECONDS, time()))
                ->onConnection(PlexusConfig::queueConnection())
                ->onQueue(Config::queue());
        } catch (\Throwable $error) {
            $this->notHanded($run);

            throw $error;
        }

        // On a connection the host set to hand jobs over after the commit, the job waits for the commit as the queue
        // would make it wait, so that it never comes before its row; but the waiting is this call's, so a hand-over
        // that fails at the commit closes the row at once, as one outside a transaction does. The job itself carries
        // beforeCommit(), so that the queue does not hold it back a second time. Where this call does not wait, the
        // job is left as it was, and the queue makes its own choice (a failover's member, a routed connection).
        if (self::afterCommit() && app()->bound('db.transactions')) {
            $job->beforeCommit();
            app('db.transactions')->addCallback(fn () => $this->handOver($run, $job));
        } else {
            $this->handOver($run, $job);
        }

        // wasRecentlyCreated survives the refresh: it is the one thing that says this call made the run.
        return $run->refresh();
    }

    /** @throws \InvalidArgumentException when a key is given and is not 1 to 191 characters */
    public static function assertKey(?string $key): void
    {
        if ($key !== null && (mb_strlen($key) < 1 || mb_strlen($key) > 191)) {
            throw new \InvalidArgumentException('A key is 1 to 191 characters.');
        }
    }

    private function handOver(Run $run, RunQueued $job): void
    {
        try {
            app(Dispatcher::class)->dispatch($job);
        } catch (\Throwable $error) {
            $this->notHanded($run);

            throw $error;
        }
    }

    /** Closes the row as not handed over, and raises the event; the queue's own message may name a host or a table. */
    private function notHanded(Run $run): void
    {
        // The row says only that it was not handed over.
        if ($run->close(['status' => RunStatus::FAILED, 'failure' => RunFailure::QUEUE, 'error' => Run::NOT_HANDED, 'finished_at' => now()], RunStatus::QUEUED)) {
            try {
                $this->ended($run);
            } catch (\Throwable $listener) {
                // The queue's exception is the one let out; a listener that threw is reported.
                report($listener);
            }
        }
    }

    /** Whether the host's queue connection hands jobs over after the commit, read as the queue's connectors read it. */
    private static function afterCommit(): bool
    {
        $name = PlexusConfig::queueConnectionOrDefault();

        return is_string($name) && (bool) config("queue.connections.{$name}.after_commit");
    }

    /**
     * The run that holds the key, as one who asks again is answered of it: a holder no job came for is not answered as
     * waiting but closed first, as prune would close it, and the event raised. Null when none holds the key.
     */
    public function holder(Flow $flow, string $key): ?Run
    {
        $held = $this->held($flow, $key);

        if ($held !== null && $held->expire()) {
            $this->ended($held);
        }

        return $held;
    }

    /** The flow's run that holds the key, as the database compares keys; null when none. */
    public function held(Flow $flow, string $key): ?Run
    {
        return Run::query()->where('flow_id', $flow->getKey())->where('request_key', $key)->first();
    }

    /**
     * Stores a run that was asked for and refused, `refused` at once, and raises the event for it. With a key that is
     * held, the holder is answered and nothing is raised.
     *
     * @param  Origin|null  $origin  the run that started it; given only where Listener::migrated()
     */
    public function refuse(Flow $flow, Version $version, array $input, string $by, ?string $caller, ?string $tag, ?string $key, Refusal $refusal, ?Origin $origin = null): Run
    {
        $now = now();
        $attributes = Run::refusedColumns($flow, $version, null, $by, $caller, $tag, $input, $refusal) + ['queued_at' => $now, 'started_at' => $now, 'finished_at' => $now]
            + ($origin?->columns() ?? []);
        $run = $key === null
            ? Run::create($attributes)
            : Run::query()->createOrFirst(['flow_id' => $flow->getKey(), 'request_key' => $key], $attributes);

        if ($run->wasRecentlyCreated) {
            $this->ended($run);
        }

        return $run;
    }

    /**
     * Plays the run a job carries, once: closes it as expired when its minutes have passed, by the job's clock or the
     * row's, leaves a row taken or closed alone, and otherwise takes it, asks the fences that speak of the flow again
     * and plays it for the flow's seconds or the job's $timeout less the slack, whichever is less.
     */
    public function play(int $run, int $asked, int $timeout): void
    {
        $row = Run::query()->useWritePdo()->find($run);
        if ($row === null) {
            return;
        }

        // A second guard that reads no wall clock: the row's own start is a wall-clock string, which a change of time
        // can make earlier than it was.
        if (time() - $asked >= Config::expireMinutes() * 60) {
            if ($row->close(Run::expiredEnding(), RunStatus::QUEUED)) {
                $this->ended($row);
            }

            return;
        }

        if (! $row->take()) {
            if ($row->expire()) {
                $this->ended($row);
            }

            return;
        }

        // A flow or a version deleted since the taking: the row went with the flow, or, if it is still here, is closed.
        $flow = $row->flow;
        $version = $row->version;
        if ($flow === null || $version === null) {
            if ($row->close(Run::goneEnding(), RunStatus::RUNNING)) {
                $this->ended($row);
            }

            return;
        }

        $refusal = app(Fences::class)->again($flow, $version);
        if ($refusal !== null) {
            if ($row->close(Run::refusal($refusal) + ['finished_at' => now()], RunStatus::RUNNING)) {
                $this->ended($row);
            }

            return;
        }

        // The flow's limit as it reads now, and never more than the job itself may live: a limit raised since the
        // asking must not outlive the job the queue was told of.
        $deadline = microtime(true) + min(self::seconds($flow), $timeout - self::SLACK_SECONDS);
        if (app(Interpreter::class)->play($row, $deadline, $flow->setting('budget') !== null)) {
            app(Breaker::class)->report($flow, $row);
            $this->ended($row);
        }
    }

    /**
     * Closes a run the queue gave up, taken or not, and raises the event when that write closed it. A run taken on
     * after a wait is left as it is.
     */
    public function abandon(int $run): void
    {
        $row = Run::query()->useWritePdo()->find($run);
        if ($row === null) {
            return;
        }
        // A run taken on after a wait is its ResumeRun's to abandon (WaitingRuns::abandon()): the close is written only
        // over a row whose resumed_at is null, in the close's own statement.
        if ($row->closeUnlessResumed(Run::abandonedEnding(), RunStatus::QUEUED, RunStatus::RUNNING)) {
            $this->ended($row);
        }
    }

    private function ended(Run $run): void
    {
        app(Playing::class)->during($run, fn () => event(new RunEnded($run)));
    }
}
