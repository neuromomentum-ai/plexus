<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\TestCase;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An event kept inside a transaction of the host's, on every database. Without RefreshDatabase: a transaction begun by a
 * statement commits the test's own on MariaDB and MySQL. The schema is migrated afresh and its flows deleted after.
 */
class KeptEventTransactionsTest extends TestCase
{
    use ListeningFlow;
    use TwoSessions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh');
        Queue::fake();
    }

    protected function tearDown(): void
    {
        // Every row of the tests is a flow's, and goes with it. The other session first, with what it holds.
        DB::purge('plexus_other');
        $connection = DB::connection(config('plexus.connection'));
        $connection->table('plexus_flows')->update(['active_version_id' => null]);
        $connection->table('plexus_versions')->delete();
        $connection->table('plexus_flows')->delete();

        parent::tearDown();
    }

    /** @return array<string, array{string, ?int}> the trigger's mode and its window */
    public static function triggersThatKeep(): array
    {
        return ['recorded' => ['trial', null], 'recorded, with a window' => ['trial', 30], 'kept to wait' => ['on', 30]];
    }

    // Fails without: holding() beginning no transaction on SQLite, where PHP 8.3 does not see a BEGIN sent as a statement
    // and SQLite refuses a second (the other databases keep the event in that transaction, as PHP sees it)
    #[DataProvider('triggersThatKeep')]
    public function test_an_event_inside_a_transaction_begun_by_a_statement_is_kept_in_it(string $mode, ?int $coalesce): void
    {
        Exceptions::fake();
        $this->listening(mode: $mode, coalesce: $coalesce);

        DB::connection()->getPdo()->exec('BEGIN');
        Order::create(['status' => 'open', 'total' => 1]);
        $kept = Firing::count();
        DB::connection()->getPdo()->exec('ROLLBACK');

        $this->assertSame([], array_map(fn (\Throwable $fault) => $fault->getMessage(), Exceptions::reported()));
        $this->assertSame([1, 0], [$kept, Firing::count()]);
    }

    // Fails without: the flow's row read `for key share` on PostgreSQL, as the insert's own check of the foreign key
    // reads it: `for share` waits for a transaction that changed the flow by a plain update
    #[DataProvider('triggersThatKeep')]
    public function test_on_postgresql_an_event_is_kept_at_once_while_another_transaction_has_changed_the_flow(string $mode, ?int $coalesce): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('The locks of a row a plain update holds are PostgreSQL\'s.');
        }
        Exceptions::fake();
        $flow = $this->listening(mode: $mode, coalesce: $coalesce);
        $other = $this->otherSession();
        $other->beginTransaction();
        $other->table('plexus_flows')->where('id', $flow->getKey())->update(['name' => 'Renamed']);
        DB::statement("set lock_timeout = '1s'");

        Order::create(['status' => 'open', 'total' => 1]);
        $other->rollBack();

        $this->assertSame([], array_map(fn (\Throwable $fault) => $fault->getMessage(), Exceptions::reported()));
        $this->assertSame(1, Firing::count());
    }

    // Fails without: the flow's row taken for update before the settle by an activation in a caller's transaction
    // (the settle holds the version's row, and the activation then waits for the flow that the event holds)
    public function test_on_postgresql_an_activation_in_a_callers_transaction_waits_for_an_events_flow_before_it_holds_a_version(): void
    {
        $this->postgresqlOnly();
        $flow = $this->listening(mode: 'trial');
        $this->heldAsAnEventHoldsIt($flow->getKey());

        [$sent, $message] = $this->sentUntilItWaits(fn () => DB::transaction(fn () => $flow->activeVersion->activate()));

        $this->assertMatchesRegularExpression('/55P03.* from "plexus_flows" .*for update/s', (string) $message);
        $this->assertSame([], $this->versionsHeld($sent));
    }

    // Fails without: an import in a caller's transaction holding the flow's row for update (`for share` goes beside the
    // event and writes the version, which an activation after it in that transaction holds while it waits for the flow)
    public function test_on_postgresql_an_import_in_a_callers_transaction_waits_for_an_events_flow_before_it_writes_a_version(): void
    {
        $this->postgresqlOnly();
        $flow = $this->listening(mode: 'trial');
        $file = $this->app->make(Plexus::class)->export($flow->activeVersion);
        $file['version']['graph']['nodes'][0]['position'] = ['x' => 40, 'y' => 120];
        $this->heldAsAnEventHoldsIt($flow->getKey());

        [$sent, $message] = $this->sentUntilItWaits(fn () => DB::transaction(fn () => $this->app->make(Plexus::class)->import($file)));

        $this->assertMatchesRegularExpression('/55P03.* from "plexus_flows" .*for update/s', (string) $message);
        $this->assertSame([], $this->versionsHeld($sent));
    }

    private function postgresqlOnly(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('A kept event takes its flow\'s row `for key share` on PostgreSQL alone.');
        }
    }

    /** The other session holds the flow's row as a kept event does on PostgreSQL; this one waits a second. */
    private function heldAsAnEventHoldsIt(mixed $flow): void
    {
        $other = $this->otherSession();
        $other->beginTransaction();
        $other->select('select id from plexus_flows where id = ? for key share', [$flow]);
        DB::statement("set lock_timeout = '1s'");
    }

    /**
     * The statements this session sends while $then runs, and the message of the lock wait it ended in, if any.
     *
     * @return array{0: list<string>, 1: string|null}
     */
    private function sentUntilItWaits(\Closure $then): array
    {
        $sent = [];
        DB::listen(function (QueryExecuted $query) use (&$sent) {
            $sent[] = $query->sql;
        });
        try {
            $then();
        } catch (PDOException $error) {
            return [$sent, $error->getMessage()];
        }

        return [$sent, null];
    }

    /** The statements of $sent that lock or write a version's row. */
    private function versionsHeld(array $sent): array
    {
        return array_values(array_filter($sent, fn (string $sql) => preg_match('/^\s*update\s+"plexus_versions"|"plexus_versions".*for update/is', $sql) === 1));
    }

    // Fails without: the transactions of a root being rolled back taken off Laravel's own lists before its callbacks
    // (the event's own commit would call the callback of Plexus's transaction that rolled back, or the event would wait
    // for that one and be dropped)
    public function test_an_event_kept_as_a_rolled_back_run_is_closed_calls_no_callback_of_the_transaction_that_rolled_back(): void
    {
        Exceptions::fake();
        $this->listening(mode: 'trial');
        config([
            'queue.connections.late' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'after_commit' => true],
            'plexus.queue.connection' => 'late',
            'database.connections.host' => config('database.connections.testing'),
        ]);
        Event::listen(RunEnded::class, fn () => Order::create(['status' => 'open', 'total' => 1]));
        $called = false;

        DB::connection('host')->beginTransaction();
        $this->app->make(Plexus::class)->queue('follow-up', ['text' => 'Hi']);
        DB::beginTransaction();
        DB::afterCommit(function () use (&$called) {
            $called = true;
        });
        DB::connection('host')->rollBack();
        DB::rollBack();

        $this->assertSame([], array_map(fn (\Throwable $fault) => $fault->getMessage(), Exceptions::reported()));
        $this->assertFalse($called, 'The callback of a transaction that rolled back was called.');
        $this->assertSame(1, Firing::count());
    }
}
