<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\TestCase;
use PDOException;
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

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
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
