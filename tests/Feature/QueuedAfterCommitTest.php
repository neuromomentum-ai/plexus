<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Support\OpenTransactions;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\TestCase;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

/** A queued run asked for inside the host's transaction, on a connection that hands jobs over after the commit. */
class QueuedAfterCommitTest extends TestCase
{
    use ListeningFlow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->decide();
        // The queue that fails by design has a connection of its own to the database: on PostgreSQL its failed insert
        // would else abort the test's transaction, and the run could not be closed after it.
        $own = config('plexus.connection') ?: config('database.default');
        config(['database.connections.plexus_broken_queue' => config("database.connections.{$own}")]);
        $late = ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90, 'after_commit' => true];
        config([
            'queue.connections.late' => $late,
            'queue.connections.broken' => ['table' => 'plexus_no_such_jobs', 'connection' => 'plexus_broken_queue'] + $late,
            'queue.connections.later' => ['driver' => 'sync', 'after_commit' => true],
        ]);
    }

    private function inTransaction(callable $work): mixed
    {
        return DB::connection(config('plexus.connection'))->transaction($work);
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    // Fails without: the hand-over as ask()'s own after-commit callback (the queue's own waiting pushes the job
    // outside ask()'s catch: the row stays queued and no event is raised).
    public function test_on_a_connection_that_waits_for_the_commit_a_failed_hand_over_closes_the_run_at_the_commit(): void
    {
        Event::fake([RunEnded::class]);
        config(['plexus.queue.connection' => 'broken']);
        $returned = null;

        try {
            $this->inTransaction(function () use (&$returned) {
                // The same instance is closed at the commit, so its status is read while the transaction is open.
                $returned = $this->plexus()->queue('decide', ['text' => 'Hi'])->status;
            });
            $this->fail('The failure of the hand-over did not come out of the commit.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('plexus_no_such_jobs', $error->getMessage());
        }

        $this->assertSame('queued', $returned, 'Returned before the commit, while it waited for it.');
        $this->assertSame(1, Run::query()->count());
        $stored = Run::sole();
        $this->assertSame(['failed', 'queue', Run::NOT_HANDED], [$stored->status, $stored->failure, $stored->error]);
        $this->assertNotNull($stored->finished_at);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: addCallback() (handed over at once, the job is pushed inside the transaction; the fake does
    // not wait, so this fails on the code as it was too).
    public function test_the_job_is_handed_over_at_the_commit_and_not_inside_the_transaction(): void
    {
        Queue::fake();
        config(['plexus.queue.connection' => 'late']);
        $returned = null;

        $this->inTransaction(function () use (&$returned) {
            $returned = $this->plexus()->queue('decide', ['text' => 'Hi']);
            Queue::assertNothingPushed();
            $this->assertSame('queued', $returned->status);
        });

        Queue::assertPushed(RunQueued::class, 1);
        $this->assertSame(1, Run::query()->count());
        Queue::assertPushed(RunQueued::class, fn (RunQueued $job) => $job->run === Run::sole()->getKey());
    }

    // Fails without: addCallback().
    public function test_a_rollback_hands_nothing_over_and_leaves_no_row(): void
    {
        Queue::fake();
        config(['plexus.queue.connection' => 'late']);

        try {
            $this->inTransaction(function () {
                $this->plexus()->queue('decide', ['text' => 'Hi']);
                throw new RuntimeException('rolled back');
            });
            $this->fail('The transaction did not throw.');
        } catch (RuntimeException $error) {
            $this->assertSame('rolled back', $error->getMessage());
        }

        Queue::assertNothingPushed();
        $this->assertSame(0, Run::query()->count());
    }

    /** Hands one mail over to a flow that listens for it, inside a transaction that then does $then. */
    private function mailedInTransaction(callable $then): void
    {
        $this->listeningToMail();
        config(['plexus.queue.connection' => 'late']);

        $this->inTransaction(function () use ($then) {
            [$run] = $this->handOver();
            Queue::assertNothingPushed();
            $this->assertSame('queued', $run->status);
            $then();
        });
    }

    // Fails without: a mail's run asked for as Plexus::queue() asks, and not handed to the queue at once
    public function test_a_mail_inside_a_transaction_is_handed_to_the_queue_at_commit(): void
    {
        Queue::fake();

        $this->mailedInTransaction(fn () => null);

        Queue::assertPushed(RunQueued::class, fn (RunQueued $job) => $job->run === Run::sole()->getKey());
    }

    // Fails without: a mail's job kept waiting for the commit
    public function test_a_mail_inside_a_transaction_that_rolls_back_hands_nothing_over(): void
    {
        Queue::fake();

        try {
            $this->mailedInTransaction(fn () => throw new RuntimeException('rolled back'));
            $this->fail('The transaction did not throw.');
        } catch (RuntimeException $error) {
            $this->assertSame('rolled back', $error->getMessage());
        }

        Queue::assertNothingPushed();
        $this->assertSame(0, Run::query()->count());
    }

    // A pin. Fails without: the condition on afterCommit() (a hand-over that always waits pushes nothing inside).
    public function test_a_connection_that_does_not_wait_hands_the_job_over_at_once_inside_a_transaction(): void
    {
        Queue::fake();
        config(['queue.connections.database.after_commit' => false, 'plexus.queue.connection' => 'database']);

        $this->inTransaction(function () {
            $this->plexus()->queue('decide', ['text' => 'Hi']);
            Queue::assertPushed(RunQueued::class, 1);
        });
    }

    // Fails without: ->beforeCommit().
    public function test_the_job_never_waits_a_second_time(): void
    {
        Queue::fake();
        config(['plexus.queue.connection' => 'late']);

        $this->plexus()->queue('decide', ['text' => 'Hi']);

        Queue::assertPushed(RunQueued::class, fn (RunQueued $job) => $job->afterCommit === false);
    }

    // A pin of what holds today. Fails without: addCallback() (handed over at once, the sync driver plays the run
    // inside the transaction and queue() returns it done).
    public function test_on_a_driver_that_plays_at_once_and_waits_for_the_commit_the_run_plays_at_the_commit(): void
    {
        config(['plexus.queue.connection' => 'later']);
        $this->fake($this->answer('Hello.'));
        $returned = null;

        $this->inTransaction(function () use (&$returned) {
            $returned = $this->plexus()->queue('decide', ['text' => 'Hi']);
            $this->assertSame('queued', $returned->status);
            $this->assertSame(1, Run::query()->count());
            $this->assertSame('queued', Run::sole()->status);
        });

        $this->assertSame(1, Run::query()->count());
        $stored = Run::sole();
        $this->assertSame('done', $stored->status);
        $this->assertSame('Hello.', $stored->output['text']);
    }

    // A pin. Fails without: handOver()'s catch.
    public function test_outside_a_transaction_a_failed_hand_over_on_a_waiting_connection_closes_the_run_and_is_let_out_of_queue(): void
    {
        Event::fake([RunEnded::class]);
        config(['plexus.queue.connection' => 'broken']);

        try {
            $this->plexus()->queue('decide', ['text' => 'Hi']);
            $this->fail('The failure of the hand-over was not let out.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('plexus_no_such_jobs', $error->getMessage());
        }

        $this->assertSame(1, Run::query()->count());
        $stored = Run::sole();
        $this->assertSame(['failed', 'queue'], [$stored->status, $stored->failure]);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: `?: config('queue.default')` in afterCommit().
    public function test_on_the_default_connection_that_waits_the_job_is_handed_over_at_the_commit(): void
    {
        Queue::fake();
        config(['plexus.queue.connection' => null, 'queue.default' => 'late']);

        $this->inTransaction(function () {
            $this->plexus()->queue('decide', ['text' => 'Hi']);
            Queue::assertNothingPushed();
        });

        Queue::assertPushed(RunQueued::class, 1);
    }

    /** A connection that is neither Plexus's nor the test's: a transaction begun there is a root. */
    private function other(): Connection
    {
        config(['database.connections.other' => config('database.connections.'.config('database.default'))]);

        return DB::connection('other');
    }

    private function own(): Connection
    {
        return DB::connection(config('plexus.connection'));
    }

    /** @return array{?string, ?string, ?string} */
    private static function ending(Run $run): array
    {
        return [$run->status, $run->failure, $run->error];
    }

    // Fails without: the callback for a rollback
    public function test_a_rollback_on_another_connection_closes_the_run_at_once(): void
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        config(['plexus.queue.connection' => 'late']);

        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->other()->rollBack();

        $stored = Run::sole();
        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending($stored));
        $this->assertNotNull($stored->finished_at);
        Queue::assertNothingPushed();
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: waiting for every open transaction (the innermost alone commits first)
    public function test_the_job_is_handed_over_at_the_last_commit_of_two_connections(): void
    {
        Queue::fake();
        config(['plexus.queue.connection' => 'late']);

        $this->other()->beginTransaction();
        $this->own()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);

        $this->own()->commit();
        Queue::assertNothingPushed();

        $this->other()->commit();
        Queue::assertPushed(RunQueued::class, 1);
        $this->assertSame('queued', Run::sole()->status);
    }

    // Fails without: the closing's own wait for the transactions of Plexus's connection
    public function test_a_rollback_on_another_connection_closes_the_run_when_plexuss_own_transaction_commits(): void
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        config(['plexus.queue.connection' => 'late']);

        $this->own()->beginTransaction();
        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);

        $this->other()->rollBack();
        $this->assertSame('queued', Run::sole()->status);
        Event::assertNotDispatched(RunEnded::class);

        $this->own()->commit();
        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending(Run::sole()));
        Queue::assertNothingPushed();
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: the closing's wait again where the transaction it waited for rolls back
    public function test_the_closing_outlives_a_rollback_of_plexuss_own_transaction_begun_after_the_asking(): void
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        config(['plexus.queue.connection' => 'late']);

        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->own()->beginTransaction();
        $this->other()->rollBack();
        $this->assertSame('queued', Run::sole()->status);

        $this->own()->rollBack();

        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending(Run::sole()));
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: the closing's wait again for those still open as a savepoint it waited for rolls back
    public function test_the_closing_outlives_the_rollback_of_a_savepoint_begun_after_the_asking(): void
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        config(['plexus.queue.connection' => 'late']);

        $this->own()->beginTransaction();
        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->own()->beginTransaction();
        $this->other()->rollBack();

        $this->own()->rollBack();
        $this->assertSame('queued', Run::sole()->status);
        Event::assertNotDispatched(RunEnded::class);

        $this->own()->commit();
        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending(Run::sole()));
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // A pin. Fails without: the ending raised only where the closing met a stored row
    public function test_where_the_row_went_with_its_transaction_after_another_rolled_back_nothing_is_raised(): void
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        Exceptions::fake();
        config(['plexus.queue.connection' => 'late']);

        $this->own()->beginTransaction();
        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->other()->rollBack();
        $this->own()->rollBack();

        $this->assertSame(0, Run::query()->count());
        Event::assertNotDispatched(RunEnded::class);
        Exceptions::assertNothingReported();
    }

    // Fails without: waiting for every open transaction, and leaving a run alone whose row its own rollback took
    public function test_a_rollback_on_plexuss_own_connection_leaves_no_row_and_raises_nothing(): void
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        config(['plexus.queue.connection' => 'late']);

        $this->own()->beginTransaction();
        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        [$outer] = OpenTransactions::on('other');
        $callbacks = [count($outer->getCallbacks()), count($outer->getCallbacksForRollback())];
        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $this->own()->rollBack();
        $this->assertSame($callbacks, [count($outer->getCallbacks()), count($outer->getCallbacksForRollback())]);
        $this->other()->commit();

        $this->assertSame([], $statements);
        $this->assertSame(0, Run::query()->count());
        Queue::assertNothingPushed();
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the callback for a rollback, called once for both levels
    public function test_a_root_rollback_with_a_savepoint_open_closes_the_run_once(): void
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        config(['plexus.queue.connection' => 'late']);

        $this->other()->beginTransaction();
        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->other()->rollBack(0);

        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending(Run::sole()));
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: the callback for a rollback (a listener's fault let out of it would take the host's place)
    public function test_a_listener_that_throws_at_the_rollback_is_reported_and_the_hosts_exception_is_let_out(): void
    {
        Queue::fake();
        Exceptions::fake();
        config(['plexus.queue.connection' => 'late']);
        Event::listen(RunEnded::class, fn () => throw new RuntimeException('The listener.'));

        try {
            $this->other()->transaction(function () {
                $this->plexus()->queue('decide', ['text' => 'Hi']);
                throw new RuntimeException('The host.');
            });
            $this->fail('The transaction did not throw.');
        } catch (RuntimeException $error) {
            $this->assertSame('The host.', $error->getMessage());
        }

        $this->assertSame(['The listener.'], array_map(fn (\Throwable $fault) => $fault->getMessage(), Exceptions::reported()));
        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending(Run::sole()));
    }

    // Fails without: the catch around the closing, and withoutValues() in its report for a run a firing asked for
    public function test_a_closing_that_fails_is_reported_without_the_input_of_a_firing_and_nothing_is_let_out(): void
    {
        Queue::fake();
        Exceptions::fake();
        config(['plexus.queue.connection' => 'late']);
        $called = false;

        $this->own()->beginTransaction();
        $this->other()->beginTransaction();
        $this->app->make(QueuedRuns::class)->ask($this->flow, ['text' => 'A secret.'], 'record');
        $this->own()->beforeExecuting(function (string $sql) {
            if (str_starts_with($sql, 'update')) {
                throw new QueryException('testing', $sql, ['A secret.'], new PDOException('A secret.'));
            }
        });
        $this->other()->rollBack();
        $this->own()->afterCommit(function () use (&$called) {
            $called = true;
        });
        $this->own()->commit();

        $this->assertTrue($called);
        [$reported] = Exceptions::reported();
        $this->assertCount(1, Exceptions::reported());
        $this->assertStringContainsString('A database statement failed', $reported->getMessage());
        $this->assertStringNotContainsString('A secret.', (string) $reported);
        $this->assertSame('queued', Run::sole()->status);
    }

    /** Asks for another run at the ending of each, $times at most. */
    private function askingAgain(int $times): void
    {
        Event::listen(RunEnded::class, function () use (&$times) {
            if ($times-- > 0) {
                $this->plexus()->queue('decide', ['text' => 'Again']);
            }
        });
    }

    // Fails without: OpenTransactions leaving out the transactions of a root being rolled back (the second run would
    // wait for one that is over, its row queued with no job)
    public function test_a_run_asked_for_as_a_rolled_back_one_is_closed_is_queued_with_its_job(): void
    {
        Queue::fake();
        config(['plexus.queue.connection' => 'late']);
        $this->askingAgain(5);

        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->other()->rollBack();

        [$first, $second] = Run::query()->orderBy('id')->get()->all();
        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending($first));
        $this->assertSame(['queued', null, null], self::ending($second));
        $this->assertSame(2, Run::query()->count());
        Queue::assertPushed(RunQueued::class, 1);
        Queue::assertPushed(RunQueued::class, fn (RunQueued $job) => $job->run === $second->getKey());
    }

    // Fails without: waiting for what is open as the second run is asked for (its job would come before its row)
    public function test_a_run_asked_for_so_inside_plexuss_own_transaction_is_handed_over_after_its_commit(): void
    {
        Queue::fake();
        config(['plexus.queue.connection' => 'late']);
        $pushed = [];
        Event::listen(RunEnded::class, function () use (&$pushed) {
            $this->own()->transaction(function () use (&$pushed) {
                $this->plexus()->queue('decide', ['text' => 'Again']);
                $pushed[] = Queue::pushed(RunQueued::class)->count();
            });
            $pushed[] = Queue::pushed(RunQueued::class)->count();
        });

        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->other()->rollBack();

        $this->assertSame([0, 1], $pushed);
        $this->assertSame(['failed', 'queued'], Run::query()->orderBy('id')->pluck('status')->all());
    }

    // Fails without: waiting for what is open at each asking alone, and for all of it
    public function test_a_listener_that_asks_again_at_each_closing_gets_one_run_for_each(): void
    {
        Queue::fake();
        config(['plexus.queue.connection' => 'late']);
        $this->askingAgain(5);

        $this->other()->beginTransaction();
        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);

        $this->other()->rollBack();
        $this->assertSame(['failed', 'queued'], Run::query()->orderBy('id')->pluck('status')->all());
        Queue::assertNothingPushed();

        $this->other()->rollBack();
        $this->assertSame(['failed', 'failed', 'queued'], Run::query()->orderBy('id')->pluck('status')->all());
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: OpenTransactions knowing a root's rollback by its committed savepoint, told first. Two: the
    // manager of RefreshDatabase takes the end of the first level for the end of the whole on this connection.
    public function test_a_run_asked_for_as_one_of_a_committed_nested_transaction_is_closed_is_queued_with_its_job(): void
    {
        Queue::fake();
        config(['plexus.queue.connection' => 'late']);
        $this->askingAgain(5);

        $this->other()->beginTransaction();
        $this->other()->beginTransaction();
        $this->other()->transaction(fn () => $this->plexus()->queue('decide', ['text' => 'Hi']));
        $this->other()->rollBack(0);

        $this->assertSame(['failed', 'queued'], Run::query()->orderBy('id')->pluck('status')->all());
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: the ended ones taken off Laravel's lists (the listener's commit would hand the second job over)
    public function test_two_runs_of_one_transaction_are_both_closed_though_a_listener_writes_on_its_connection(): void
    {
        Queue::fake();
        config(['plexus.queue.connection' => 'late']);
        Event::listen(RunEnded::class, fn () => $this->other()->transaction(fn () => null));

        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'One']);
        $this->plexus()->queue('decide', ['text' => 'Two']);
        $this->other()->rollBack();

        $rolledBack = ['failed', 'queue', Run::ROLLED_BACK];
        $this->assertSame([$rolledBack, $rolledBack], Run::query()->orderBy('id')->get()->map(self::ending(...))->all());
        Queue::assertNothingPushed();
    }

    /** What becomes of an order saved inside a transaction of a third connection, neither the order's nor Plexus's. */
    private function savedInsideAThird(string $queue, \Closure $inside): mixed
    {
        config(['database.connections.third' => config('database.connections.'.config('database.default'))]);
        $this->listening();
        config(['plexus.queue.connection' => $queue]);

        return DB::connection('third')->transaction(function () use ($inside) {
            Order::create(['status' => 'open', 'total' => 1]);

            return $inside();
        });
    }

    // Fails without: Firings asking with $atOnce (put off to the third's commit, the failure comes out of it)
    public function test_a_firings_failed_hand_over_never_comes_out_of_another_connections_commit(): void
    {
        Exceptions::fake();
        $called = false;

        $answer = $this->savedInsideAThird('broken', function () use (&$called) {
            DB::connection('third')->afterCommit(function () use (&$called) {
                $called = true;
            });

            return 'committed';
        });

        $this->assertSame(['committed', true], [$answer, $called]);
        $this->assertSame([RuntimeException::class], array_map(fn (\Throwable $fault) => $fault::class, Exceptions::reported()));
        $stored = Run::sole();
        $this->assertSame(['failed', 'queue', Run::NOT_HANDED], [$stored->status, $stored->failure, $stored->error]);
    }

    // Fails without: withoutValues() around the listener's failure in notHanded(), of a firing's run alone
    public function test_a_listener_of_a_run_not_handed_over_puts_no_field_in_the_report_where_a_firing_asked(): void
    {
        Exceptions::fake();
        Event::listen(RunEnded::class, function (RunEnded $event) {
            $input = json_encode($event->run->input);
            throw new QueryException('testing', 'insert into "seen" ("input") values (?)', [$input], new PDOException('No such table.'));
        });

        $this->savedInsideAThird('broken', fn () => null);
        try {
            $this->plexus()->queue('follow-up', ['text' => 'Hi']);
            $this->fail('The failure of the hand-over was not let out.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('plexus_no_such_jobs', $error->getMessage());
        }

        [$listener, $handOver, $ofQueue] = Exceptions::reported();
        $this->assertStringContainsString('insert into "seen" ("input") values (?)', $listener->getMessage());
        $this->assertStringNotContainsString('orders', $listener->getMessage().$handOver->getMessage());
        $this->assertInstanceOf(QueryException::class, $ofQueue);
    }

    // Fails without: ask() handing the job over at once under $atOnce, with beforeCommit() on it
    public function test_a_firings_job_is_handed_over_at_once_and_stays_when_another_connection_rolls_back(): void
    {
        Queue::fake();

        try {
            $this->savedInsideAThird('late', function () {
                Queue::assertPushed(RunQueued::class, fn (RunQueued $job) => $job->afterCommit === false);
                throw new RuntimeException('rolled back');
            });
            $this->fail('The transaction did not throw.');
        } catch (RuntimeException $error) {
            $this->assertSame('rolled back', $error->getMessage());
        }

        Queue::assertPushed(RunQueued::class, 1);
        $this->assertSame('queued', Run::sole()->status);
    }

    /** Laravel's own table for a database queue; on MariaDB and MySQL making a table commits the test's transaction (SQLite and PostgreSQL's DDL is transactional). */
    private function makeJobsTable(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Making a table here would commit the test\'s transaction on this database.');
        }

        Schema::create('jobs', self::jobsColumns(...));
    }

    /** With no index: MariaDB and MySQL add one by an ALTER TABLE, which commits the test's transaction. */
    private static function jobsColumns(Blueprint $table): void
    {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    }

    /**
     * Sets a `database` queue that does not wait for the commit, `elsewhere`, with its jobs on $connection. Their table
     * is a temporary one: another session does not see it, and it goes with the connection.
     */
    private function jobsOn(string $connection = 'third'): void
    {
        config([
            'database.connections.third' => config('database.connections.'.config('database.default')),
            'queue.connections.elsewhere' => ['connection' => $connection, 'after_commit' => false] + config('queue.connections.late'),
        ]);
        Schema::connection($connection)->create('jobs', function (Blueprint $table) {
            $table->temporary();
            self::jobsColumns($table);
        });
    }

    private function jobs(string $connection = 'third'): int
    {
        return DB::connection($connection)->table('jobs')->count();
    }

    /** Saves an order inside a transaction of `third` that then rolls back, as $inside is called. */
    private function rolledBackThird(string $queue, \Closure $inside): void
    {
        try {
            $this->savedInsideAThird($queue, function () use ($inside) {
                $inside();
                throw new RuntimeException('rolled back');
            });
            $this->fail('The transaction did not throw.');
        } catch (RuntimeException $error) {
            $this->assertSame('rolled back', $error->getMessage());
        }
    }

    // Fails without: the watch of the queue's database connection where the job is handed over at once
    public function test_a_firing_whose_job_a_rollback_takes_away_closes_its_run(): void
    {
        Event::fake([RunEnded::class]);
        $this->jobsOn();

        $this->rolledBackThird('elsewhere', function () {
            $this->assertSame(1, $this->jobs());
            $this->assertSame('queued', Run::sole()->status);
        });

        $this->assertSame(0, $this->jobs());
        $stored = Run::sole();
        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending($stored));
        $this->assertSame('record', $stored->triggered_by);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // A pin. Fails without: the closing at a rollback alone (one at the commit too closes a run that has its job)
    public function test_a_firing_whose_jobs_transaction_commits_is_queued_with_its_job(): void
    {
        Event::fake([RunEnded::class]);
        $this->jobsOn();

        $this->savedInsideAThird('elsewhere', fn () => null);

        $this->assertSame(1, $this->jobs());
        $this->assertSame('queued', Run::sole()->status);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the watch of the queue's database connection where the call does not wait
    public function test_a_run_asked_for_without_after_commit_is_closed_when_the_queues_transaction_rolls_back(): void
    {
        Event::fake([RunEnded::class]);
        $this->jobsOn();
        config(['plexus.queue.connection' => 'elsewhere']);

        DB::connection('third')->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->assertSame(1, $this->jobs());
        DB::connection('third')->rollBack();

        $this->assertSame(0, $this->jobs());
        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending(Run::sole()));
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: the watch of the queue's database connection where the job is handed over at a commit
    public function test_a_job_handed_over_at_a_commit_into_a_transaction_begun_since_is_watched_too(): void
    {
        $this->jobsOn();
        config(['queue.connections.elsewhere.after_commit' => true, 'plexus.queue.connection' => 'elsewhere']);

        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        DB::connection('third')->beginTransaction();
        $this->other()->commit();
        $this->assertSame([1, 'queued'], [$this->jobs(), Run::sole()->status]);
        DB::connection('third')->rollBack();

        $this->assertSame(0, $this->jobs());
        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending(Run::sole()));
    }

    // Fails without: closing at a commit's hand-over whatever the connection (the row was stored before that one began)
    public function test_a_job_handed_over_at_a_commit_into_plexuss_own_transaction_begun_since_is_watched_too(): void
    {
        Event::fake([RunEnded::class]);
        $own = $this->own()->getName();
        $this->jobsOn($own);
        config(['queue.connections.elsewhere.after_commit' => true, 'plexus.queue.connection' => 'elsewhere']);

        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->own()->beginTransaction();
        $this->other()->commit();
        $this->assertSame([1, 'queued'], [$this->jobs($own), Run::sole()->status]);
        $this->own()->rollBack();

        $this->assertSame(0, $this->jobs($own));
        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending(Run::sole()));
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // A pin. Fails without: leaving a run alone whose job was handed over in the call, at its own connection's rollback
    public function test_where_jobs_and_rows_share_a_connection_its_rollback_sends_nothing(): void
    {
        $own = $this->own()->getName();
        $this->jobsOn($own);
        config(['plexus.queue.connection' => 'elsewhere']);
        $this->own()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->assertSame(1, $this->jobs($own));
        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $this->own()->rollBack();

        $this->assertSame([], $statements);
        $this->assertSame([0, 0], [$this->jobs($own), Run::query()->count()]);
    }

    // Fails without: the cut of the suffix in queueDatabase() (Laravel keeps a transaction under the name alone)
    #[TestWith(['third::write'])]
    #[TestWith(['third::read'])]
    #[TestWith(['third::direct'])]
    public function test_a_queue_on_one_side_of_a_connection_is_watched_under_its_name(string $connection): void
    {
        try {
            $this->jobsOn($connection);
        } catch (InvalidArgumentException) {
            $this->markTestSkipped("This Laravel has no {$connection}.");
        }
        config(['plexus.queue.connection' => 'elsewhere']);

        DB::connection($connection)->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->assertSame(1, $this->jobs($connection));
        DB::connection($connection)->rollBack();

        $this->assertSame(0, $this->jobs($connection));
        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending(Run::sole()));
    }

    // Fails without: the ended transactions taken off Laravel's own lists (the record would wait for one of them)
    public function test_a_record_a_listener_saves_on_the_connection_that_rolled_back_starts_its_run(): void
    {
        Queue::fake();
        $this->listening();
        config(['plexus.queue.connection' => 'late']);
        $this->other();
        Schema::connection('other')->create('orders', function (Blueprint $table) {
            $table->temporary();
            $table->id();
            $table->string('status');
            $table->decimal('total');
            $table->timestamps();
        });
        Event::listen(RunEnded::class, fn () => Order::on('other')->create(['status' => 'open', 'total' => 1]));

        $this->other()->beginTransaction();
        $this->plexus()->queue('follow-up', ['text' => 'Hi']);
        $this->other()->rollBack();

        $runs = Run::query()->orderBy('id')->get()->map(fn (Run $run) => [$run->triggered_by, $run->status])->all();
        $this->assertSame([['manual', 'failed'], ['record', 'queued']], $runs);
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: the ended transactions taken off Laravel's own lists (the listener's job would wait for one)
    public function test_a_queued_listener_of_a_rolled_back_run_is_queued_and_played(): void
    {
        $this->jobsOn();
        config(['plexus.queue.connection' => 'late', 'queue.default' => 'elsewhere', 'queue.connections.elsewhere.after_commit' => true]);
        QueuedListener::$told = [];
        Event::listen(RunEnded::class, QueuedListener::class);

        $this->other()->beginTransaction();
        $this->plexus()->queue('decide', ['text' => 'Hi']);
        $this->other()->rollBack();
        $this->assertSame(1, $this->jobs());

        $this->artisan('queue:work', ['connection' => 'elsewhere', '--once' => true])->assertSuccessful();
        $this->assertSame([[Run::sole()->getKey(), Run::ROLLED_BACK]], QueuedListener::$told);
    }

    /** @return array<string, array{array<string, mixed>, bool}> the queue's settings, and whether a route is needed */
    public static function unwatched(): array
    {
        $redis = ['driver' => 'redis', 'connection' => 'third', 'queue' => 'default'];

        return [
            // A redis queue's `connection` names a redis connection, here as the database's is named.
            'another driver' => [['plexus.queue.connection' => 'remote', 'queue.connections.remote' => $redis], false],
            'a failover' => [['plexus.queue.connection' => 'remote', 'queue.connections.remote' => ['driver' => 'failover', 'connections' => ['elsewhere']]], false],
            'a route to another connection' => [['plexus.queue.connection' => null, 'queue.default' => 'elsewhere', 'queue.connections.remote' => $redis], true],
        ];
    }

    // Fails without: the look at the connection's driver, and at whether a route sends the job elsewhere
    #[DataProvider('unwatched')]
    public function test_a_queue_that_is_no_database_queue_is_not_watched(array $settings, bool $routed): void
    {
        if ($routed && ! method_exists(QueueManager::class, 'route')) {
            $this->markTestSkipped('Queue routes are Laravel 13\'s.');
        }
        if ($routed) {
            Queue::route(RunQueued::class, connection: 'remote');
        }
        Queue::fake();
        $this->jobsOn();
        $this->listening();
        config($settings);
        $hooks = fn () => array_map(fn ($open) => [$open->connection, $open->getCallbacksForRollback()], OpenTransactions::all());

        DB::connection('third')->beginTransaction();
        Order::create(['status' => 'open', 'total' => 1]);

        Queue::assertPushed(RunQueued::class, 1);
        $this->assertSame([['third', []]], $hooks());
        DB::connection('third')->rollBack();
        $this->assertSame('queued', Run::sole()->status);
    }

    // Fails without: the closing's condition on `queued`
    #[TestWith(['running'])]
    #[TestWith(['done'])]
    public function test_a_run_taken_or_ended_by_then_is_left_as_it_is_at_the_rollback(string $status): void
    {
        Event::fake([RunEnded::class]);
        $this->jobsOn();

        $this->rolledBackThird('elsewhere', fn () => Run::query()->update(['status' => $status]));

        $this->assertSame([$status, null, null], self::ending(Run::sole()));
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: withoutValues() around a listener's failure for a firing's run
    public function test_a_listener_of_a_firings_run_rolled_back_puts_no_field_in_the_report(): void
    {
        Exceptions::fake();
        $this->jobsOn();
        Event::listen(RunEnded::class, function (RunEnded $event) {
            throw new QueryException('testing', 'insert into "seen" ("input") values (?)', [json_encode($event->run->input)], new PDOException('No such table.'));
        });

        $this->rolledBackThird('elsewhere', fn () => null);

        [$reported] = Exceptions::reported();
        $this->assertCount(1, Exceptions::reported());
        $this->assertStringContainsString('insert into "seen" ("input") values (?)', $reported->getMessage());
        $this->assertStringNotContainsString('orders', (string) $reported);
        $this->assertSame(['failed', 'queue', Run::ROLLED_BACK], self::ending(Run::sole()));
    }

    // Fails without: ->beforeCommit() on the waiting branch alone (set on the at-once branch too, it switches off the
    // queue's own waiting of a failover's member and the job comes before its row).
    public function test_a_failover_connection_whose_member_waits_still_waits_for_the_commit(): void
    {
        $this->makeJobsTable();
        config([
            'queue.connections.failing' => ['driver' => 'failover', 'connections' => ['late']],
            'plexus.queue.connection' => 'failing',
        ]);

        $this->inTransaction(function () {
            $this->plexus()->queue('decide', ['text' => 'Hi']);
            $this->assertSame(0, DB::table('jobs')->count(), 'The job came before its row was committed.');
        });

        $this->assertSame(1, DB::table('jobs')->count());
    }

    // Fails without: the same line as the failover's.
    public function test_a_route_to_a_connection_that_waits_still_waits_for_the_commit(): void
    {
        if (! method_exists(QueueManager::class, 'route')) {
            $this->markTestSkipped('Queue routes are Laravel 13\'s.');
        }
        $this->makeJobsTable();
        config([
            'queue.connections.nowait' => ['after_commit' => false] + config('queue.connections.late'),
            'queue.default' => 'nowait',
            'plexus.queue.connection' => null,
        ]);
        Queue::route(RunQueued::class, connection: 'late');

        $this->inTransaction(function () {
            $this->plexus()->queue('decide', ['text' => 'Hi']);
            $this->assertSame(0, DB::table('jobs')->count(), 'The job came before its row was committed.');
        });

        $this->assertSame(1, DB::table('jobs')->count());
    }

    // Fails without: the job built inside the catch's reach (a failure to build it left the row queued).
    public function test_a_job_that_cannot_be_built_closes_the_run_and_the_exception_is_let_out(): void
    {
        Event::fake([RunEnded::class]);
        // Written past the model's validation, as a host's own SQL or an older version of the package may have.
        Flow::query()->toBase()->where('id', $this->flow->getKey())->update(['settings' => json_encode(['time_limit' => 'soon'])]);

        try {
            $this->plexus()->queue('decide', ['text' => 'Hi']);
            $this->fail('The failure to build the job was not let out.');
        } catch (\TypeError) {
            // the TypeError is let out as it is
        }

        $this->assertSame(1, Run::query()->count());
        $stored = Run::sole();
        $this->assertSame(['failed', 'queue', Run::NOT_HANDED], [$stored->status, $stored->failure, $stored->error]);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }
}

/** A host's listener of a run's ending that plays on the queue. */
class QueuedListener implements ShouldQueue
{
    /** @var list<array{int, ?string}> */
    public static array $told = [];

    public function handle(RunEnded $event): void
    {
        self::$told[] = [$event->run->getKey(), $event->run->error];
    }
}
