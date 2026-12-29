<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Runs\CannotGoOn;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A press, a job or a sweep that meets another session's write or lock, or is told it met one. */
class GoOnSessionsTest extends TestCase
{
    use EndedRuns;
    use TwoSessions;
    use WithoutSkillsMigration;

    protected function setUp(): void
    {
        parent::setUp();

        // PostgreSQL too: what a statement that waited reads of another table differs there.
        $this->twoSessionsOnly('pgsql');
        $this->artisan('migrate:fresh');
        config(['plexus.queue.connection' => 'database']);
    }

    protected function tearDown(): void
    {
        DB::purge('plexus_other');
        $connection = DB::connection(config('plexus.connection'));
        // A test skipped on SQLite migrated nothing.
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb', 'pgsql'], true)) {
            $connection->table('plexus_flows')->update(['active_version_id' => null]);
            foreach (self::PLEXUS_TABLES as $table) {
                $connection->table($table)->delete();
            }
        }

        TestCase::tearDown();
    }

    /** @return array{Run, Run, int} a failed run, its stopped caller, and the id of the caller's kept state */
    private function failedAndItsCaller(): array
    {
        $called = $this->failedUnderAStoppedCaller();
        $caller = Run::findOrFail($called->origin_run_id);

        return [$called, $caller, Halt::latestOf($caller)->getKey()];
    }

    /** Presses while the other process holds $holds, which then makes $writes and commits. */
    private function pressBeside(Run $run, array $holds, array $writes, string $reason = CannotGoOn::ALREADY): void
    {
        Queue::fake();
        [$process, $pipes, $first] = $this->startProcess('another-write.php', '2', json_encode($holds), json_encode($writes));
        try {
            $this->assertSame('held 1', $first, 'The other process: '.$this->processErrors($pipes));
            $started = microtime(true);
            try {
                $this->app->make(HaltedRuns::class)->goOn($run, 'bob');
                $this->fail('A second going on was made.');
            } catch (CannotGoOn $error) {
                $this->assertSame($reason, $error->reason);
            }
            $this->assertGreaterThanOrEqual(1.5, microtime(true) - $started, 'The press did not wait: '.$this->processErrors($pipes));
        } finally {
            $this->endProcess($process, $pipes);
        }
        Queue::assertNothingPushed();
    }

    // Fails without: the lock on the state's row in the press's write, which reads the turn the other left
    public function test_a_press_that_waits_for_another_press_makes_no_going_on(): void
    {
        $run = $this->aStepFails();
        $now = now()->format('Y-m-d H:i:s');

        $this->pressBeside(
            $run,
            [['select id from plexus_halts where run_id = ? for update', [$run->getKey()]]],
            [
                ['update plexus_halts set turn = 1, went_on_at = ? where run_id = ?', [$now, $run->getKey()]],
                ['update plexus_runs set status = ?, failure = null, resumed_at = ? where id = ?', ['queued', $now, $run->getKey()]],
            ],
        );

        $this->assertSame(1, Halt::sole()->turn);
    }

    // Fails without: the state written only over the turn read, and the run only while it is failed
    public function test_two_presses_on_a_stopped_run_make_one_wait(): void
    {
        $run = $this->stopped();
        $now = now()->format('Y-m-d H:i:s');

        $this->pressBeside(
            $run,
            [['select id from plexus_halts where run_id = ? for update', [$run->getKey()]]],
            [
                ['update plexus_halts set turn = 1, went_on_at = ?, taken_at = ? where run_id = ?', [$now, $now, $run->getKey()]],
                ['update plexus_runs set status = ?, failure = null, resumed_at = ? where id = ?', ['waiting', $now, $run->getKey()]],
            ],
        );

        $this->assertSame(1, Wait::query()->count());
    }

    // Fails without: the lock on the caller's state, which the caller's own press takes first
    public function test_a_press_on_a_called_run_that_waits_for_its_callers_makes_no_going_on(): void
    {
        [$called, $caller, $state] = $this->failedAndItsCaller();
        $now = now()->format('Y-m-d H:i:s');

        $this->pressBeside(
            $called,
            [['select id from plexus_halts where id = ? for update', [$state]]],
            [
                ['update plexus_halts set turn = turn + 1, went_on_at = ?, taken_at = ? where id = ?', [$now, $now, $state]],
                ['update plexus_runs set status = ?, failure = null, resumed_at = ? where id = ?', ['waiting', $now, $caller->getKey()]],
            ],
            CannotGoOn::TAKEN,
        );

        $this->assertSame('failed', $called->fresh()->status);
    }

    // Fails without: the called run looked at after the caller is written, so one sent on first is waited for
    public function test_a_callers_press_that_waits_for_the_called_runs_waits_for_that_run(): void
    {
        [$called, $caller, $state] = $this->failedAndItsCaller();
        $now = now()->format('Y-m-d H:i:s');
        Queue::fake();
        [$process, $pipes, $held] = $this->startProcess('another-write.php', '2',
            json_encode([['update plexus_halts set turn = turn where id = ?', [$state]], ['select id from plexus_halts where id = ? for update', [$state]]]),
            json_encode([
                ['update plexus_halts set turn = turn + 1, went_on_at = ? where run_id = ?', [$now, $called->getKey()]],
                ['update plexus_runs set status = ?, failure = null, resumed_at = ? where id = ?', ['queued', $now, $called->getKey()]],
            ]));
        try {
            $this->assertStringStartsWith('held', $held, 'The other process: '.$this->processErrors($pipes));
            $started = microtime(true);
            $this->app->make(HaltedRuns::class)->goOn($caller, 'bob');
            $this->assertGreaterThanOrEqual(1.5, microtime(true) - $started, 'The press did not wait: '.$this->processErrors($pipes));
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertSame(['queued', 'waiting', null], [$called->fresh()->status, $caller->fresh()->status, $this->waitOf($caller)->answer]);
    }

    // Fails without: no locking read where the run has no state, which holds a gap that the other's insert waits for
    public function test_two_presses_on_a_run_with_no_kept_state_make_one_without_a_deadlock(): void
    {
        $run = $this->aQueuedRun($this->flow(['send' => null]));
        $this->travel(20)->minutes();
        $run->expire();
        $this->travelBack();
        $this->assertSame(0, Halt::count());
        $now = now()->format('Y-m-d H:i:s');

        $this->pressBeside(
            $run,
            [['update plexus_runs set status = ?, resumed_at = ? where id = ?', ['queued', $now, $run->getKey()]]],
            [['insert into plexus_halts (run_id, flow_id, place, after_step, turn) values (?, ?, ?, 0, 1)', [$run->getKey(), $run->flow_id, 'start']]],
        );

        $this->assertSame(1, Halt::count());
    }

    // Fails without: a press that takes no gap of the kept states, so another run's insert does not wait for this one
    public function test_two_runs_with_no_kept_state_pressed_at_once_both_go_on(): void
    {
        $version = $this->flow(['send' => null]);
        [$mine, $theirs] = [$this->aQueuedRun($version), $this->aQueuedRun($version)];
        $this->travel(20)->minutes();
        $mine->expire();
        $theirs->expire();
        $this->travelBack();
        $this->assertSame(0, Halt::count());
        $now = now()->format('Y-m-d H:i:s');

        // The other press, held between its look at the run's kept states and its insert.
        Queue::fake();
        [$process, $pipes, $held] = $this->startProcess('another-write.php', '2',
            json_encode([
                ['update plexus_runs set status = ?, resumed_at = ? where id = ?', ['queued', $now, $theirs->getKey()]],
                ['select id from plexus_halts where run_id = ? for update', [$theirs->getKey()]],
            ]),
            json_encode([['insert into plexus_halts (run_id, flow_id, place, after_step, turn) values (?, ?, ?, 0, 1)', [$theirs->getKey(), $theirs->flow_id, 'start']]]));
        try {
            $this->assertSame('held 1 0', $held, 'The other process: '.$this->processErrors($pipes));
            $this->app->make(HaltedRuns::class)->goOn($mine, 'bob');
        } finally {
            // Read to its end, so that the other's commit is in before it is looked for.
            stream_set_blocking($pipes[2], true);
            $errors = stream_get_contents($pipes[2]);
            $this->endProcess($process, $pipes);
        }

        $this->assertSame([2, ''], [Halt::count(), $errors]);
    }

    // Fails without: the runs locked and deleted one by one, where over a list of ids MySQL reads a small table whole
    public function test_pruning_holds_no_row_of_a_run_that_is_played(): void
    {
        config(['plexus.retention_days' => 30]);
        $version = $this->flow(['send' => null]);
        $old = $this->aQueuedRun($version);
        $row = ['status' => 'done', 'started_at' => now()->subDays(31), 'finished_at' => now()->subDays(31)]
            + array_diff_key((array) DB::table('plexus_runs')->find($old->getKey()), ['id' => true]);
        // Nearly the whole of a small table is old: the shape in which the server reads all of it for a list of ids.
        DB::table('plexus_runs')->insert(array_fill(0, 60, $row));
        DB::table('plexus_runs')->where('id', $old->getKey())->delete();
        $live = $this->aQueuedRun($version);
        $other = $this->otherSession();
        $free = null;
        DB::listen(function (QueryExecuted $query) use ($other, $live, &$free) {
            if ($free === null && preg_match('/^delete from .plexus_runs./', $query->sql) === 1) {
                try {
                    $free = $other->transaction(fn () => $other->table('plexus_runs')->where('id', $live->getKey())->lock('for update nowait')->value('id') !== null);
                } catch (QueryException) {
                    $free = false;
                }
            }
        });

        $this->artisan('plexus:prune')->expectsOutput('Deleted 60 run(s) with their steps.')->assertExitCode(0);

        $this->assertTrue($free);
    }

    /**
     * Prunes sixty old runs, each with its step and its wait, beside another session that stands in the stop of a run
     * that waits, or in the start of a wait: it takes $holds as the sweep comes to delete the runs' rows, and then makes
     * $writes. $meets says that the sweep has to wait for the other session on MySQL and MariaDB.
     *
     * @param  Closure(Run): list<array{string, list<mixed>}>  $holds  of the run that waits
     * @param  Closure(Run): list<array{string, list<mixed>}>  $writes
     */
    private function pruneBesideAStop(Closure $holds, Closure $writes, bool $meets = true): void
    {
        config(['plexus.retention_days' => 30]);
        $live = $this->aWaitingRun();
        $aged = ['status' => 'done', 'started_at' => now()->subDays(31), 'finished_at' => now()->subDays(31)];
        $rows = fn (string $table, int $run) => array_diff_key((array) DB::table($table)->where($table === 'plexus_runs' ? 'id' : 'run_id', $run)->orderByDesc('id')->first(), ['id' => true]);
        foreach (range(1, 60) as $ignored) {
            $old = DB::table('plexus_runs')->insertGetId($aged + $rows('plexus_runs', $live->getKey()));
            DB::table('plexus_steps')->insert(['run_id' => $old] + $rows('plexus_steps', $live->getKey()));
            DB::table('plexus_waits')->insert(['run_id' => $old] + $rows('plexus_waits', $live->getKey()));
        }
        // One of them with a kept state, which the sweep holds and deletes by its own id.
        DB::table('plexus_halts')->insert(['run_id' => $old, 'flow_id' => $live->flow_id, 'place' => 'step', 'after_step' => 1, 'turn' => 0]);
        $process = $pipes = $held = $started = null;
        $undone = 0;
        Event::listen(TransactionRolledBack::class, function () use (&$undone) {
            $undone++;
        });
        DB::connection()->beforeExecuting(function (string $sql) use ($live, $holds, $writes, &$process, &$pipes, &$held, &$started) {
            if ($process === null && preg_match('/^delete from .plexus_(steps|waits)./', $sql) === 1) {
                [$process, $pipes, $held] = $this->startProcess('another-write.php', '2', json_encode($holds($live)), json_encode($writes($live)));
                $started = microtime(true);
            }
        });

        try {
            $this->artisan('plexus:prune')->expectsOutput('Deleted 60 run(s) with their steps.')->assertExitCode(0);
            // PostgreSQL locks rows alone and the sweep touches none of the live run's, so it never waits there.
            if ($meets && DB::connection()->getDriverName() !== 'pgsql') {
                $this->assertGreaterThanOrEqual(1.5, microtime(true) - $started, 'The sweep passed the other session by.');
            }
        } finally {
            stream_set_blocking($pipes[2], true);
            $errors = stream_get_contents($pipes[2]);
            $this->endProcess($process, $pipes);
        }

        $this->assertStringStartsWith('held', $held);
        // Neither side was rolled back, and the aged run's state is gone.
        $this->assertSame(['', 0, 0], [$errors, $undone, DB::table('plexus_halts')->where('run_id', '!=', $live->getKey())->count()]);
    }

    /** @return array{string, list<mixed>} the write of a stop on the run's wait, run or step row */
    private static function stops(string $table, Run $run): array
    {
        return match ($table) {
            'plexus_waits' => ['update plexus_waits set answer = ? where run_id = ?', ['stopped', $run->getKey()]],
            'plexus_runs' => ['update plexus_runs set status = ?, failure = ? where id = ?', ['failed', 'stopped', $run->getKey()]],
            'plexus_steps' => ['update plexus_steps set failure = ? where run_id = ? and port is null', ['stopped', $run->getKey()]],
            'plexus_halts' => ['insert into plexus_halts (run_id, flow_id, place, after_step, turn) values (?, ?, ?, 2, 0)', [$run->getKey(), $run->flow_id, 'wait']],
        };
    }

    // Fails without: the kept states held and deleted by their own ids, which takes no gap that a state is inserted into
    public function test_pruning_does_not_deadlock_a_stop_that_is_about_to_keep_its_state(): void
    {
        $this->pruneBesideAStop(
            fn (Run $run) => [self::stops('plexus_waits', $run), self::stops('plexus_runs', $run), self::stops('plexus_steps', $run)],
            fn (Run $run) => [self::stops('plexus_halts', $run)],
        );
    }

    // Fails without: a sweep that never holds a step while it asks for the wait a stop holds
    public function test_pruning_does_not_deadlock_a_stop_that_holds_its_wait_alone(): void
    {
        $this->pruneBesideAStop(
            fn (Run $run) => [self::stops('plexus_waits', $run)],
            fn (Run $run) => [self::stops('plexus_runs', $run), self::stops('plexus_steps', $run), self::stops('plexus_halts', $run)],
            meets: false,
        );
    }

    // Fails without: the waits deleted by their own ids, which takes no gap that a new wait is inserted into
    public function test_pruning_does_not_deadlock_a_run_that_begins_to_wait(): void
    {
        $row = fn (string $table, Run $run) => array_diff_key((array) DB::table($table)->where('run_id', $run->getKey())->orderByDesc('id')->first(), ['id' => true]);

        $this->pruneBesideAStop(
            fn (Run $run) => [self::insert('plexus_steps', ['sequence' => 99] + $row('plexus_steps', $run))],
            fn (Run $run) => [self::insert('plexus_waits', ['step' => 99] + $row('plexus_waits', $run))],
        );
    }

    // Fails without: the sweep's transaction tried again, with its counts taken from the try that committed
    public function test_pruning_tries_a_deadlocked_sweep_again(): void
    {
        config(['plexus.retention_days' => 30]);
        $run = $this->aStepFails();
        DB::table('plexus_runs')->where('id', $run->getKey())->update(['status' => 'done', 'started_at' => now()->subDays(31), 'finished_at' => now()->subDays(31)]);
        // A step that called a model, so that the run counts as one that was not digested.
        DB::table('plexus_steps')->where('run_id', $run->getKey())->update(['model' => 'any']);
        $met = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$met) {
            if (! $met && preg_match('/^delete from .plexus_messages./', $sql) === 1) {
                $met = true;
                throw new \PDOException('Deadlock found when trying to get lock');
            }
        });

        $this->artisan('plexus:prune')->expectsOutput('Deleted 1 run(s) with their steps.')->expectsOutput('1 of them had not been digested.')->assertExitCode(0);

        $this->assertSame([true, 0], [$met, Run::count()]);
    }

    // Fails without: the run's later wait asked for after the claim's writes (seen on PostgreSQL)
    public function test_a_job_that_waits_while_its_run_is_stopped_and_sent_on_takes_nothing_on(): void
    {
        Queue::fake();
        $run = $this->aWaitingRun();
        $first = $this->waitOf($run);
        $this->app->make(Plexus::class)->answer($first, true, 'ada');
        $this->app->make(Plexus::class)->stop($run, 'bob');
        $this->app->make(HaltedRuns::class)->goOn($run->fresh(), 'bob');
        // What the stop and the press wrote, taken back so that the other process writes it while the job waits.
        $halt = (array) DB::table('plexus_halts')->sole();
        $second = (array) DB::table('plexus_waits')->where('id', '>', $first->getKey())->sole();
        $context = DB::table('plexus_waits')->where('id', $first->getKey())->value('context');
        $this->assertNull($context);
        DB::table('plexus_halts')->delete();
        DB::table('plexus_waits')->where('id', $second['id'])->delete();

        [$process, $pipes, $held] = $this->startProcess('another-write.php', '2',
            json_encode([['select id from plexus_waits where id = ? for update', [$first->getKey()]]]),
            json_encode([
                // A new version of the row, at which PostgreSQL asks the waiting statement's conditions again.
                ['update plexus_waits set context = null where id = ?', [$first->getKey()]],
                self::insert('plexus_halts', $halt),
                self::insert('plexus_waits', $second),
            ]));
        try {
            $this->assertSame('held 1', $held, 'The other process: '.$this->processErrors($pipes));
            $started = microtime(true);
            $this->app->make(WaitingRuns::class)->resume($first->getKey(), 270);
            $this->assertGreaterThanOrEqual(1.5, microtime(true) - $started, 'The job did not wait: '.$this->processErrors($pipes));
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertSame(['waiting', null, null], [$run->fresh()->status, $this->waitOf($run)->answer, $first->fresh()->resumed_at]);
    }

    /** @return array{string, list<mixed>} the statement that stores a row anew, as another-write.php takes it */
    private static function insert(string $table, array $row): array
    {
        $columns = implode(', ', array_map(fn (string $column) => DB::connection()->getQueryGrammar()->wrap($column), array_keys($row)));

        return ["insert into {$table} ({$columns}) values (".implode(', ', array_fill(0, count($row), '?')).')', array_values($row)];
    }
}
