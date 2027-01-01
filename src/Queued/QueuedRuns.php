<?php

namespace NeuroMomentum\Plexus\Queued;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Arr;
use NeuroMomentum\Plexus\Engine\Ending;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Exceptions\NoActiveVersion;
use NeuroMomentum\Plexus\Exceptions\NotOfThisFlow;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Jobs\GoOnRun;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Support\OpenTransactions;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\Reporting;
use NeuroMomentum\Plexus\Triggers\Trigger;

/**
 * The playing of queued runs. Not a singleton: Fences, Breaker and the interpreter are resolved at each call, so one
 * bound later or in a test is the one used. A conditional write on the row makes one player the only one, never the
 * queue; the event is raised by whoever's write ended the row.
 */
class QueuedRuns
{
    /** What is said where a run is asked for in a request and the queue would play it there. */
    public const INSIDE = "Nothing was started: this host's queue would play the run inside the request.";

    /** What a job's timeout adds to the flow's deadline: the time to store an ending after the last step. */
    public const SLACK_SECONDS = 30;

    /** The seconds that ask() may wait for the flow's lock under $atOnce: a host's save waits with it. */
    private const LOCK_SECONDS = 1;

    /** The seconds a queued run of this flow may be played for. */
    public static function seconds(Flow $flow): int
    {
        return (int) ceil($flow->setting('time_limit') ?? Config::timeLimit());
    }

    /** The timeout of a job that plays a run of this flow, in seconds; null is a flow that is gone. */
    public static function timeout(?Flow $flow): int
    {
        return ($flow === null ? Config::timeLimit() : self::seconds($flow)) + self::SLACK_SECONDS;
    }

    /**
     * Asks for a run of the flow's active version and queues its job. The run that holds the key is answered: the
     * unique index makes one row of two askings. A refusal is returned unsaved unless it is kept. A failed hand-over
     * closes the row and is thrown; one at a commit the queue itself waits for leaves the row `queued` to expire.
     *
     * @param  bool  $keepRefused  keeps a refusal: stores it under $key
     * @param  Origin|null  $origin  the run that starts this one; given only where Listener::migrated()
     * @param  Version|null  $version  the version to play, the flow's active one where null
     * @param  (\Closure(Refusal): string)|null  $refusedKey  keeps a refusal under the key it answers, where no run
     *                                                        holds $key by then
     * @param  bool  $atOnce  for a firing, asked inside a host's save after the commits it needs: waits for the flow's
     *                        lock LOCK_SECONDS at most and hands the job over in this call
     *
     * @throws \InvalidArgumentException|NoActiveVersion|InputDoesNotFit
     */
    public function ask(Flow $flow, #[\SensitiveParameter] array $input, string $by = StartedBy::MANUAL, ?string $caller = null, ?string $tag = null, ?string $key = null, bool $keepRefused = false, ?Origin $origin = null, ?\Closure $refusedKey = null, bool $atOnce = false, ?Version $version = null): Run
    {
        if (! in_array($by, StartedBy::QUEUED, true)) {
            throw new \InvalidArgumentException('A queued run is '.Arr::join(StartedBy::QUEUED, ', ', ' or ').'.');
        }
        self::assertKey($key);

        if ($key !== null && ($held = $this->holder($flow, $key)) !== null) {
            return $held;
        }

        $version = self::versionOf($flow, $version);
        InputFields::check($version, $input);

        $starter = $origin?->columns() ?? [];
        $admit = fn () => app(Fences::class)->admit($flow, $version, null, $caller, $tag, function () use ($flow, $version, $input, $by, $caller, $tag, $key, $starter) {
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
        // The admission alone: a listener of the refusal's ending waits for a lock as long as anyone.
        $admitted = Chain::refusal($origin) ?? ($atOnce ? Lock::within(self::LOCK_SECONDS, $admit) : $admit());
        if ($admitted instanceof Refusal) {
            // Its refusal has a key of its own and would not meet the run another asking under $key made meanwhile.
            if ($key !== null && $refusedKey !== null && ($held = $this->held($flow, $key, onWrite: true)) !== null) {
                return $held;
            }
            if ($keepRefused || $refusedKey !== null) {
                return $this->refuse($flow, $version, $input, $by, $caller, $tag, $refusedKey === null ? $key : $refusedKey($admitted), $admitted, $origin);
            }

            return Run::refusedUnsaved(Run::refusedColumns($flow, $version, null, $by, $caller, $tag, $input, $admitted) + $starter);
        }

        $run = $admitted;
        if (! $run->wasRecentlyCreated) {
            return $run;
        }

        $close = fn (string $why): bool => $run->closeUnlessResumed(Run::queueEnding($why), RunStatus::QUEUED);
        $this->send($run, fn () => new RunQueued($run->getKey(), self::timeout($flow), time()), $close, $atOnce);

        // wasRecentlyCreated survives the refresh: it is the one thing that says this call made the run.
        return $run->refresh();
    }

    /** @throws NotOfThisFlow|NoActiveVersion */
    private static function versionOf(Flow $flow, ?Version $version): Version
    {
        NotOfThisFlow::unless($flow, ['version' => $version]);

        return $version ?? $flow->activeVersion ?? throw NoActiveVersion::of($flow->slug);
    }

    /**
     * The job of a run, put on the connection and the queue that runs are played on.
     *
     * @internal for the package's own jobs.
     */
    public static function onItsQueue(RunQueued|GoOnRun|ResumeRun $job): RunQueued|GoOnRun|ResumeRun
    {
        return $job->onConnection(PlexusConfig::queueConnection())->onQueue(Config::queue());
    }

    /**
     * Hands the job of a run that is stored as queued to the queue.
     *
     * @internal for the package's own starts of a queued run.
     *
     * @param  \Closure(): (RunQueued|GoOnRun)  $make  makes the job; one that cannot be made is not handed over
     * @param  \Closure(string): bool  $close  closes the run with the given sentence when the queue does not take the
     *                                         job; true when it wrote the ending, and the event is then raised
     * @param  bool  $atOnce  hands over in this call, whatever the connection says of commits
     */
    public function send(Run $run, \Closure $make, \Closure $close, bool $atOnce = false): void
    {
        try {
            $job = self::onItsQueue($make());
        } catch (\Throwable $error) {
            $this->notHanded($run, $close);

            throw $error;
        }

        if ($atOnce) {
            $this->handOver($run, $job->beforeCommit(), $close);

            return;
        }

        // On a connection the host set to hand jobs over after the commit, the job waits for every transaction that is
        // open here, so that it comes before neither its row nor the host's other changes; but the waiting is this
        // call's, so a hand-over that fails at the last commit closes the row at once, as one outside a transaction
        // does, and so does a rollback. The job itself carries beforeCommit(), so that the queue does not hold it back
        // a second time. Where this call does not wait, the job is left as it was, and the queue makes its own choice
        // (a failover's member, a routed connection).
        if (self::afterCommit() && app()->bound('db.transactions')) {
            $job->beforeCommit();
            OpenTransactions::after(
                OpenTransactions::all(),
                fn () => $this->handOver($run, $job, $close, atCommit: true),
                fn (string $connection) => $this->rolledBack($run, $connection, $close),
            );
        } else {
            $this->handOver($run, $job, $close);
        }
    }

    /** @throws \InvalidArgumentException when a key is given and is not 1 to 191 characters */
    public static function assertKey(?string $key): void
    {
        if ($key !== null && (mb_strlen($key) < 1 || mb_strlen($key) > Lengths::KEY)) {
            throw new \InvalidArgumentException('A key is 1 to 191 characters.');
        }
    }

    /**
     * Hands the job over. One that went into an open transaction of a `database` queue goes with that one's rollback.
     *
     * @param  \Closure(string): bool  $close  see send()
     * @param  bool  $atCommit  the run's row was stored for good before what is open here began
     */
    private function handOver(Run $run, RunQueued|GoOnRun $job, \Closure $close, bool $atCommit = false): void
    {
        try {
            app(Dispatcher::class)->dispatch($job);
        } catch (\Throwable $error) {
            $this->notHanded($run, $close);

            throw $error;
        }

        $database = self::queueDatabase($job::class);
        if ($database !== null) {
            OpenTransactions::after(
                OpenTransactions::on($database),
                fn () => null,
                fn (string $connection) => $atCommit ? $this->closeRolledBack($run, $close) : $this->rolledBack($run, $connection, $close),
            );
        }
    }

    /**
     * Closes a run whose job a rollback on $connection kept from the queue. On the row's own connection the row went
     * with it: those open as the run was asked for are the ones that hold its row.
     *
     * @param  \Closure(string): bool  $close  see send()
     */
    private function rolledBack(Run $run, string $connection, \Closure $close): void
    {
        if ($connection !== $run->getConnection()->getName()) {
            $this->closeRolledBack($run, $close);
        }
    }

    /**
     * Closes the run once no transaction is open on its row's connection, whichever way each ends: one begun since may
     * roll back and leave the row. Called as the host handles its own exception: nothing is let out.
     *
     * @param  \Closure(string): bool  $close  see send()
     */
    private function closeRolledBack(Run $run, \Closure $close): void
    {
        OpenTransactions::after(OpenTransactions::on($run->getConnection()->getName()), function () use ($run, $close) {
            try {
                $this->notHanded($run, $close, Run::ROLLED_BACK);
            } catch (\Throwable $failure) {
                Reporting::quietly(self::reportable($run, $failure));
            }
        }, fn () => $this->closeRolledBack($run, $close));
    }

    /**
     * Closes the row with $why, never the queue's own message, which may name a host or a table; raises the event.
     *
     * @param  \Closure(string): bool  $close  see send()
     */
    private function notHanded(Run $run, \Closure $close, string $why = Run::NOT_HANDED): void
    {
        if ($close($why)) {
            try {
                app(Ending::class)->told($run);
            } catch (\Throwable $listener) {
                // The exception let out is the queue's, or the host's own at a rollback.
                report(self::reportable($run, $listener));
            }
        }
    }

    /** $failure; for a run a firing, a flow's end or a mail asked for, without what a statement was given: fields may be in that. */
    private static function reportable(Run $run, \Throwable $failure): \Throwable
    {
        return in_array($run->triggered_by, Trigger::words(), true) ? Reporting::withoutValues($failure) : $failure;
    }

    /** Whether the host's queue connection hands jobs over after the commit, read as the queue's connectors read it. */
    private static function afterCommit(): bool
    {
        $name = PlexusConfig::queueConnectionOrDefault();

        return is_string($name) && (bool) config("queue.connections.{$name}.after_commit");
    }

    /**
     * The database connection that the jobs of runs are written on, where the queue connection Plexus uses is a
     * `database` one; null for any other driver, a failover's too, and where a host's queue route sends them elsewhere.
     *
     * @param  class-string  $job
     */
    private static function queueDatabase(string $job): ?string
    {
        $name = PlexusConfig::queueConnectionOrDefault();
        if (! is_string($name) || config("queue.connections.{$name}.driver") !== 'database' || Worker::connection($job) !== $name) {
            return null;
        }
        $database = config("queue.connections.{$name}.connection") ?: config('database.default');

        // Laravel takes a name with its suffix for one side of a connection, and keeps transactions under the name.
        return is_string($database) ? preg_replace('/::(read|write)$/', '', $database) : null;
    }

    /**
     * The run that holds the key, as one who asks again is answered of it: a holder no job came for is not answered as
     * waiting but closed first, as prune would close it, and the event raised. Null when none holds the key.
     */
    public function holder(Flow $flow, string $key): ?Run
    {
        $held = $this->held($flow, $key);

        if ($held !== null && $held->expire()) {
            app(Ending::class)->told($held, $flow);
        }

        return $held;
    }

    /** The flow's run that holds the key, as the database compares keys; null when none; $onWrite asks the write connection. */
    public function held(Flow $flow, string $key, bool $onWrite = false): ?Run
    {
        return Run::query()->when($onWrite, fn ($runs) => $runs->useWritePdo())->where('flow_id', $flow->getKey())->where('request_key', $key)->first();
    }

    /**
     * Stores a run that was asked for and refused, `refused` at once, and raises the event for it. With a key that is
     * held, the holder is answered and nothing is raised.
     *
     * @param  Origin|null  $origin  the run that started it; given only where Listener::migrated()
     * @param  bool  $reporting  a host's listener that throws is reported, and the refused run is answered
     */
    public function refuse(Flow $flow, Version $version, #[\SensitiveParameter] array $input, string $by, ?string $caller, ?string $tag, ?string $key, Refusal $refusal, ?Origin $origin = null, bool $reporting = false): Run
    {
        $attributes = Run::refusedNow($flow, $version, $by, $caller, $tag, $input, $refusal, $origin);
        $run = $key === null
            ? Run::create($attributes)
            : Run::query()->createOrFirst(['flow_id' => $flow->getKey(), 'request_key' => $key], $attributes);

        if ($run->wasRecentlyCreated) {
            app(Ending::class)->told($run, $flow, $reporting);
        }

        return $run;
    }

    /**
     * Plays the run a job carries, once: expired if the job's or the row's minutes passed, left alone if taken, closed
     * or sent on, else taken, its chain's budget and flow's fences asked again, and played for the flow's seconds or
     * the job's $timeout less the slack, whichever is less.
     */
    public function play(int $run, int $asked, int $timeout): void
    {
        $row = Run::query()->useWritePdo()->find($run);
        if ($row === null) {
            return;
        }

        if (Config::jobExpired($asked)) {
            if ($row->closeUnlessResumed(Run::expiredEnding(), RunStatus::QUEUED)) {
                app(Ending::class)->told($row);
            }

            return;
        }

        if (! $row->take()) {
            if ($row->expire()) {
                app(Ending::class)->told($row);
            }

            return;
        }

        // A flow or a version deleted since the taking: the row went with the flow, or, if it is still here, is closed.
        $flow = $row->flow;
        $version = $row->version;
        if ($flow === null || $version === null) {
            if ($row->closeUnlessResumed(Run::goneEnding(), RunStatus::RUNNING)) {
                app(Ending::class)->told($row);
            }

            return;
        }

        $refusal = Chain::andFencesAgain($row, $flow, $version);
        if ($refusal !== null) {
            if ($row->closeUnlessResumed(Run::refusal($refusal) + ['finished_at' => now()], RunStatus::RUNNING)) {
                app(Ending::class)->told($row);
            }

            return;
        }

        self::playAndTell(
            $row,
            $timeout,
            fn (float $deadline, bool $budgeted) => app(Interpreter::class)->play($row, $deadline, $budgeted),
            fn (Run $run) => app(Ending::class)->told($run),
        );
    }

    /**
     * Plays a run its job has taken by $play, which is given the deadline and whether the flow has a budget, and tells
     * the breaker and then $ended where this play ended it.
     *
     * @internal for the package's own jobs.
     *
     * @param  \Closure(float, bool): bool  $play
     * @param  \Closure(Run): void  $ended
     */
    public static function playAndTell(Run $run, int $timeout, \Closure $play, \Closure $ended): void
    {
        app(Playing::class)->withEnding(function () use ($run, $timeout, $play, $ended) {
            /** @var Flow $flow */
            $flow = $run->flow;
            if ($play(self::deadline($flow, $timeout), $flow->setting('budget') !== null)) {
                app(Breaker::class)->report($flow, $run);
                $ended($run);
            }
        });
    }

    /**
     * When a play that a job makes now must end: by the flow's limit as it reads now, and never more than the job
     * itself may live, which a limit raised since it was made would outlast.
     */
    private static function deadline(Flow $flow, int $timeout): float
    {
        return microtime(true) + min(self::seconds($flow), $timeout - self::SLACK_SECONDS);
    }

    /**
     * Closes a run the queue gave up, taken or not, and raises the event when that write closed it. A run taken on
     * after a wait or sent on is left as it is.
     */
    public function abandon(int $run): void
    {
        $row = Run::query()->useWritePdo()->find($run);
        if ($row === null) {
            return;
        }
        // A run taken on after a wait is its ResumeRun's to abandon, one sent on its GoOnRun's: the close is written
        // only over a row whose resumed_at is null, in the close's own statement.
        if ($row->closeUnlessResumed(Run::abandonedEnding(), RunStatus::QUEUED, RunStatus::RUNNING)) {
            app(Ending::class)->told($row);
        }
    }
}
