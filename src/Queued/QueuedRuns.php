<?php

namespace NeuroMomentum\Plexus\Queued;

use Illuminate\Contracts\Bus\Dispatcher;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Exceptions\NoActiveVersion;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;

/**
 * The playing of queued runs. Not a singleton: Fences, Breaker and the interpreter are resolved at each call, as
 * Plexus::run() resolves them, so one bound later or in a test is the one used.
 *
 * What makes one player of a row the only one is a conditional write on the row, never the queue; and the event is
 * raised by whoever's write ended the row.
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
     * Asks for a run of the flow's active version and hands its job to the queue, in this order: the kind of start
     * and the key are checked; a run that holds the key is answered as it stands (closed as expired first, and the
     * event raised, when it waited the minutes and no job came), and nothing is asked, stored or queued; the active
     * version; the fences. The fences are asked, and the row stored, under the flow's lock when the flow has a limit
     * (Fences::admit()). A refusal is returned unsaved, as Plexus::run() returns it, unless $keepRefused, and then it
     * is stored as refuse() stores it. Otherwise the row is stored `queued` (a key is held by the unique index, so of
     * two askings at once one row is stored and the other is answered with it) and its job is dispatched. A job that
     * cannot be handed over closes the row at once, and the exception of the queue is let out as it is. On the
     * connection Plexus names (or the default, when it names none) that hands jobs over after the commit, called inside
     * a transaction, the job is handed over when that transaction commits, and a failure then closes the row and comes
     * out of the commit; where the queue itself waits (a failover member, a route to a connection that waits) a failure
     * at the commit leaves the row `queued` to expire. The run is returned read afresh: with a driver that plays at
     * once it has ended. A run this call made has wasRecentlyCreated true; a holder answered has it false.
     *
     * @throws \InvalidArgumentException|NoActiveVersion
     */
    public function ask(Flow $flow, array $input, string $by = 'manual', ?string $caller = null, ?string $tag = null, ?string $key = null, bool $keepRefused = false): Run
    {
        if (! in_array($by, ['manual', 'schedule', 'webhook'], true)) {
            throw new \InvalidArgumentException('A queued run is manual, schedule or webhook.');
        }
        if ($key !== null && (mb_strlen($key) < 1 || mb_strlen($key) > 191)) {
            throw new \InvalidArgumentException('A key is 1 to 191 characters.');
        }

        if ($key !== null && ($held = $this->holder($flow, $key)) !== null) {
            return $held;
        }

        $version = $flow->activeVersion ?? throw NoActiveVersion::of($flow->slug);

        $admitted = app(Fences::class)->admit($flow, $version, null, $caller, $tag, function () use ($flow, $version, $input, $by, $caller, $tag, $key) {
            $now = now();
            $attributes = [
                'flow_id' => $flow->getKey(),
                'version_id' => $version->getKey(),
                'triggered_by' => $by,
                'caller' => $caller,
                'tag' => $tag,
                'status' => 'queued',
                'input' => $input,
                'queued_at' => $now,
                'started_at' => $now,
            ];

            return $key === null
                ? Run::create($attributes)
                : Run::query()->createOrFirst(['flow_id' => $flow->getKey(), 'request_key' => $key], $attributes);
        });
        if ($admitted instanceof Refusal) {
            if ($keepRefused) {
                return $this->refuse($flow, $version, $input, $by, $caller, $tag, $key, $admitted);
            }

            return new Run([
                'flow_id' => $flow->getKey(),
                'version_id' => $version->getKey(),
                'caller' => $caller,
                'tag' => $tag,
                'triggered_by' => $by,
                'status' => 'refused',
                'failure' => $admitted->reason,
                'output' => ['text' => $admitted->text],
            ]);
        }

        $run = $admitted;
        if (! $run->wasRecentlyCreated) {
            return $run;
        }

        try {
            $job = (new RunQueued($run->getKey(), self::seconds($flow) + self::SLACK_SECONDS, time()))
                ->onConnection(config('plexus.queue.connection'))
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
        if ($run->close(['status' => 'failed', 'failure' => 'queue', 'error' => Run::NOT_HANDED, 'finished_at' => now()], 'queued')) {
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
        $name = config('plexus.queue.connection') ?: config('queue.default');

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
     */
    public function refuse(Flow $flow, Version $version, array $input, string $by, ?string $caller, ?string $tag, ?string $key, Refusal $refusal): Run
    {
        $now = now();
        $attributes = [
            'flow_id' => $flow->getKey(),
            'version_id' => $version->getKey(),
            'triggered_by' => $by,
            'caller' => $caller,
            'tag' => $tag,
            'status' => 'refused',
            'failure' => $refusal->reason,
            'input' => $input,
            'output' => ['text' => $refusal->text],
            'queued_at' => $now,
            'started_at' => $now,
            'finished_at' => $now,
        ];
        $run = $key === null
            ? Run::create($attributes)
            : Run::query()->createOrFirst(['flow_id' => $flow->getKey(), 'request_key' => $key], $attributes);

        if ($run->wasRecentlyCreated) {
            $this->ended($run);
        }

        return $run;
    }

    /**
     * Plays the run a job carries, once: closes it as expired when the job was asked for the minutes ago or more, by
     * the seconds the job carries and whatever the row's own clock says; otherwise takes it, or closes it as expired by
     * the row's clock, or finds it taken or closed and does nothing; asks the fences that speak of the flow again,
     * since what they said when it was asked for may no longer hold; then plays it and ends it, for the flow's seconds
     * or the job's $timeout less the slack, whichever is the less. A row that is not there is nothing.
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
            if ($row->close(['status' => 'failed', 'failure' => 'expired', 'error' => Run::expiredSentence(), 'finished_at' => now()], 'queued')) {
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
            if ($row->close(['status' => 'failed', 'failure' => 'node', 'error' => 'The flow or the version of the run no longer exists.', 'finished_at' => now()], 'running')) {
                $this->ended($row);
            }

            return;
        }

        $refusal = app(Fences::class)->again($flow, $version);
        if ($refusal !== null) {
            if ($row->close(['status' => 'refused', 'failure' => $refusal->reason, 'output' => ['text' => $refusal->text], 'finished_at' => now()], 'running')) {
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

    /** Closes a run the queue gave up, taken or not, and raises the event when that write closed it. */
    public function abandon(int $run): void
    {
        $row = Run::query()->useWritePdo()->find($run);
        if ($row === null) {
            return;
        }

        if ($row->close(['status' => 'failed', 'failure' => 'limit', 'error' => Run::ABANDONED, 'finished_at' => now()], 'queued', 'running')) {
            $this->ended($row);
        }
    }

    private function ended(Run $run): void
    {
        event(new RunEnded($run));
    }
}
