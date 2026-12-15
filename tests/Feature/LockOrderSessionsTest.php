<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Dashboard\Evaluating;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Pending;
use NeuroMomentum\Plexus\Triggers\Trigger;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Lock order of a flow's row and a version's row. An activation locks the flow for update, then writes its versions; an
 * evaluation start, an import and an event that is kept lock the flow first too, in share mode (a foreign key check
 * waits on it like a locking read; an import in a caller's transaction for update), and a run's insert asks for it
 * first, so none holds a version while waiting for a flow. The other session holds the flow as an activation would.
 */
class LockOrderSessionsTest extends TestCase
{
    use ListeningFlow;
    use TwoSessions;
    use WithoutSkillsMigration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->twoSessionsOnly();
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        // Before the tables are emptied: the other session's transaction would hold rows.
        DB::purge('plexus_other');
        $connection = DB::connection(config('plexus.connection'));
        // A test skipped on SQLite migrated nothing.
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->table('plexus_flows')->update(['active_version_id' => null]);
            foreach (self::PLEXUS_TABLES as $table) {
                $connection->table($table)->delete();
            }
        }

        TestCase::tearDown();
    }

    /** @return array<string, mixed> The decide flow, its model named and priced, so an evaluation of it may start. */
    private function decideFile(): array
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config']['model'] = 'm1';

        return $file;
    }

    /**
     * The decide flow with its cases, as a start from the dashboard finds it: a queue that a worker plays. Another flow
     * is made first, so that the decide flow's id is not its version's.
     */
    private function decide(): Version
    {
        Flow::create(['slug' => 'aside', 'name' => 'Aside']);
        config([
            'queue.connections.later' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default'],
            'queue.default' => 'later',
        ]);
        $this->app->make(Registry::class)->version('engine', '0.1.0');
        Queue::fake();
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->decideFile());
        $plexus->cases('decide', ['runs' => 1] + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true));

        return Version::findOrFail($version->getKey());
    }

    /** A body that agrees to the estimate a person would be shown. */
    private function body(): \stdClass
    {
        $estimate = $this->app->make(Evaluating::class)->ofVersion(Version::firstOrFail())['estimate']['usd'] ?? null;

        return (object) ['limit' => '2.00', 'estimate' => $estimate];
    }

    /** The other session holds the flow's row, as an activation or (in share mode) an event does; this one waits a second. */
    private function holdTheFlow(Flow $flow, string $lock = 'for update'): void
    {
        $other = $this->otherSession();
        $other->beginTransaction();
        $other->select("select id from plexus_flows where id = ? {$lock}", [$flow->getKey()]);
        DB::connection()->statement('set session innodb_lock_wait_timeout = 1');
    }

    /**
     * The statements this session sends while $then runs, each transaction's beginning among them as `begin`, and the
     * message of the lock wait it ended in, if any.
     *
     * @return array{0: list<string>, 1: string|null}
     */
    private function sent(\Closure $then): array
    {
        $sent = [];
        DB::listen(function (QueryExecuted $query) use (&$sent) {
            $sent[] = $query->sql;
        });
        Event::listen(TransactionBeginning::class, function () use (&$sent) {
            $sent[] = 'begin';
        });
        $message = null;
        try {
            $then();
        } catch (PDOException $error) {
            $message = $error->getMessage();
        }

        return [$sent, $message];
    }

    /** The statements of $sent that lock or write a version's row. */
    private function versionsHeld(array $sent): array
    {
        return array_values(array_filter($sent, fn (string $sql) => preg_match('/^\s*update\s+`?plexus_versions|plexus_versions.*for update/is', $sql) === 1));
    }

    // Fails without: the flow's locking read in alone() (the start holds the version, then waits for the flow).
    public function test_a_start_waits_for_the_flows_row_before_it_holds_the_versions(): void
    {
        $version = $this->decide();
        $this->holdTheFlow($version->flow);

        [$sent, $message] = $this->sent(fn () => $this->app->make(Evaluating::class)->start($version, $this->body()));

        $this->assertNotNull($message, 'The start did not wait for the flow.');
        $this->assertStringContainsString('Lock wait timeout', $message);
        $this->assertMatchesRegularExpression('/from `plexus_flows` .*lock in share mode/', $message);
        $this->assertSame([], $this->versionsHeld($sent));
        $this->assertSame(0, Evaluation::count());

        $this->otherSession()->rollBack();

        [$status] = $this->app->make(Evaluating::class)->start(Version::findOrFail($version->getKey()), $this->body());

        $this->assertSame(201, $status);
        $this->assertSame(1, Evaluation::count());
    }

    // Fails without: the flow's locking read in alone() (the replay holds the version, then the flow is never asked).
    public function test_a_replay_waits_for_the_flows_row_before_it_holds_the_versions(): void
    {
        $version = $this->decide();
        [, $body] = $this->app->make(Evaluating::class)->start($version, $this->body());
        $evaluation = Evaluation::findOrFail($body['evaluation']['id']);
        $evaluation->forceFill(['status' => 'error', 'finished_at' => now()])->save();
        $this->holdTheFlow($version->flow);

        [$sent, $message] = $this->sent(fn () => $this->app->make(Evaluating::class)->replay(Evaluation::findOrFail($evaluation->getKey()), $this->body()));

        $this->assertNotNull($message, 'The replay did not wait for the flow.');
        $this->assertStringContainsString('Lock wait timeout', $message);
        $this->assertMatchesRegularExpression('/from `plexus_flows` .*lock in share mode/', $message);
        $this->assertSame([], $this->versionsHeld($sent));
        $this->assertSame('error', Evaluation::findOrFail($evaluation->getKey())->status);

        $this->otherSession()->rollBack();

        [$status] = $this->app->make(Evaluating::class)->replay(Evaluation::findOrFail($evaluation->getKey()), $this->body());

        $this->assertSame(200, $status);
        $this->assertSame('running', Evaluation::findOrFail($evaluation->getKey())->status);
    }

    // Fails without: the flow's locking read in importWith() (the import moves the version's layout, then ends unasked);
    // and without the read of the flow's id before the transaction (its first read of the flow is firstOrCreate()'s).
    public function test_an_import_waits_for_the_flows_row_before_it_writes_a_version(): void
    {
        $version = $this->decide();
        $file = $this->decideFile();
        $file['version']['graph']['nodes'][0]['position'] = ['x' => 40, 'y' => 120];
        $this->holdTheFlow($version->flow);

        [$sent, $message] = $this->sent(fn () => $this->app->make(Plexus::class)->import($file));

        $this->assertNotNull($message, 'The import did not wait for the flow.');
        $this->assertStringContainsString('Lock wait timeout', $message);
        $this->assertSame([], $this->versionsHeld($sent));
        // What waited is the transaction's first statement, its read of the flow that holds it: no earlier read fixes
        // what the transaction sees of the flow before it is held.
        $this->assertSame([], array_slice($sent, array_search('begin', $sent, true) + 1));
        $this->assertMatchesRegularExpression('/from `plexus_flows` .*lock in share mode/', $message);
        $this->assertNull(Version::findOrFail($version->getKey())->layout['start'] ?? null);

        $this->otherSession()->rollBack();

        $again = $this->app->make(Plexus::class)->import($file);

        $this->assertSame($version->getKey(), $again->getKey());
        $this->assertSame(['x' => 40, 'y' => 120], Version::findOrFail($version->getKey())->layout['start']);
    }

    // Fails without: an import in a caller's transaction holding the flow's row for update from its start (in share mode
    // it goes beside the event, and holds the version as an activation after it waits for the event's flow)
    public function test_an_import_in_a_callers_transaction_waits_for_an_event_before_it_writes_a_version(): void
    {
        $version = $this->decide();
        $file = $this->decideFile();
        $file['version']['graph']['nodes'][0]['position'] = ['x' => 40, 'y' => 120];
        $this->holdTheFlow($version->flow, 'lock in share mode');

        [$sent, $message] = $this->sent(fn () => DB::transaction(fn () => $this->app->make(Plexus::class)->import($file)));

        $this->assertMatchesRegularExpression('/Lock wait timeout.* from `plexus_flows` .*for update/', (string) $message);
        $this->assertSame([], $this->versionsHeld($sent));
    }

    // Fails without: the flow's row taken before the settle by an activation in a caller's transaction
    public function test_an_activation_in_a_callers_transaction_waits_for_the_flows_row_before_it_holds_the_versions(): void
    {
        $flow = $this->listens('trial');
        $this->holdTheFlow($flow, 'lock in share mode');

        [$sent, $message] = $this->sent(fn () => DB::transaction(fn () => $flow->activeVersion->activate()));

        $this->assertMatchesRegularExpression('/Lock wait timeout.* from `plexus_flows` .*for update/', (string) $message);
        $this->assertSame([], $this->versionsHeld($sent));
    }

    /** @return array<string, array{string, ?int}> the trigger's mode and its window */
    public static function triggersThatKeep(): array
    {
        return [
            'one that watches' => ['trial', null],
            'one that watches, with a window' => ['trial', 30],
            'one that is on, with a window' => ['on', 30],
        ];
    }

    /** A flow that listens to the orders. Another is made first, so that its id is not its version's. */
    private function listens(string $mode, ?int $coalesce = null): Flow
    {
        Flow::create(['slug' => 'aside', 'name' => 'Aside']);
        Queue::fake();

        return $this->listening(mode: $mode, coalesce: $coalesce);
    }

    /**
     * An order saved while another process holds the flow's row for two seconds. What that process then says on its
     * standard error: it asks for the version's row without waiting, as the version's holder would be waited for.
     */
    private function askedForTheVersionWhileAnOrderWaits(Flow $flow): string
    {
        [$process, $pipes, $first] = $this->startProcess(
            'another-write.php', '2',
            json_encode([['select id from plexus_flows where id = ? for update', [$flow->getKey()]]]),
            json_encode([['select id from plexus_versions where id = ? for update nowait', [$flow->active_version_id]]]),
        );
        try {
            $this->assertSame('held 1', $first, 'The other process: '.$this->processErrors($pipes));

            $started = microtime(true);
            Order::create(['status' => 'open', 'total' => 1]);
            $elapsed = microtime(true) - $started;
            $errors = $this->processErrors($pipes);
        } finally {
            $this->endProcess($process, $pipes);
        }
        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The save did not wait for the flow\'s row: '.$errors);

        return $errors;
    }

    /** Sets MariaDB's innodb_snapshot_isolation for this session, as newer versions have it on; MySQL has none. */
    private function seeAsASnapshotDoes(): void
    {
        if (DB::select("show variables like 'innodb_snapshot_isolation'") !== []) {
            DB::statement('set session innodb_snapshot_isolation = on');
        }
    }

    // Fails without: the flow's locking read in Listeners::holding(), before the insert of the firing
    #[DataProvider('triggersThatKeep')]
    public function test_a_kept_firing_waits_for_the_flows_row_before_it_holds_the_versions(string $mode, ?int $coalesce): void
    {
        Exceptions::fake();
        $flow = $this->listens($mode, $coalesce);

        $this->assertSame('', $this->askedForTheVersionWhileAnOrderWaits($flow), 'The version\'s row was held.');

        Exceptions::assertNothingReported();
        $this->assertSame(1, Firing::count());
    }

    // Fails without: the same read: what waits too long and is named in the report is that read, and not the insert;
    // and the read of the flow's id alone, so that its cases are never loaded
    #[DataProvider('triggersThatKeep')]
    public function test_a_firing_that_waits_too_long_for_the_flows_row_is_reported_and_not_kept(string $mode, ?int $coalesce): void
    {
        Exceptions::fake();
        $flow = $this->listens($mode, $coalesce);
        $this->holdTheFlow($flow);

        Order::create(['status' => 'open', 'total' => 1]);

        $this->assertCount(1, Exceptions::reported());
        $this->assertMatchesRegularExpression('/code HY000, 1205 .*: select `id` from `plexus_flows` .*lock in share mode$/', Exceptions::reported()[0]->getMessage());
        $this->assertSame([0, 0], [Firing::count(), Listener::sole()->watched]);

        $this->otherSession()->rollBack();
        Order::create(['status' => 'open', 'total' => 1]);

        $this->assertSame(1, Firing::count());
    }

    // Fails without: the update of Pending::record() after the flow's locking read (it would check the version's key,
    // then wait for the flow's while it holds the version)
    public function test_a_tick_that_records_an_event_of_a_version_no_longer_active_waits_for_the_flow_first(): void
    {
        $flow = $this->listens('on', 30);
        Order::create(['status' => 'open', 'total' => 1]);
        $next = Version::draft($flow, Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.record', 'config' => ['record' => 'orders', 'on' => ['created', 'updated'], 'coalesce_seconds' => 30]],
            ['id' => 'keep-too', 'type' => 'keeps'],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'keep-too']]], $this->app->make(Registry::class)));
        $next->activate();
        // Watching from now, set as a host might write it: the flow's save would settle what waits at once.
        $settings = ['trigger' => ['listens' => Trigger::of($next)->mark(), 'mode' => 'trial']];
        DB::table('plexus_flows')->where('id', $flow->getKey())->update(['settings' => json_encode($settings)]);
        $this->travel(31)->seconds();
        $this->holdTheFlow($flow);

        $fault = $this->app->make(Pending::class)->sweep()['fault'];

        $this->assertMatchesRegularExpression('/code HY000, 1205 .*: select `id` from `plexus_flows` .*lock in share mode$/', (string) $fault?->getMessage());
    }

    // Fails without: an index of plexus_runs that begins with flow_id and stands before the one of version_id
    public function test_a_runs_insert_asks_for_the_flows_row_before_the_versions(): void
    {
        $flow = $this->listens('on');

        $this->assertSame('', $this->askedForTheVersionWhileAnOrderWaits($flow), 'The version\'s row was held.');

        $this->assertSame(1, Run::count());
    }

    // Fails without: the update of keep() outside the transaction of its insert, which would hold the gap it locks
    public function test_an_event_that_opens_its_window_leaves_another_subjects_free_to_open(): void
    {
        $flow = $this->listens('on', 30);
        $other = $this->otherSession();
        $other->statement('set session innodb_lock_wait_timeout = 1');
        $opened = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($flow, $other, &$opened) {
            if (! $opened && str_contains($sql, 'insert ignore into `plexus_firings`')) {
                $opened = $other->table('plexus_firings')->insert([
                    'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'kind' => 'record', 'source' => 'orders',
                    'input' => '{}', 'state' => Firing::PENDING, 'pending_key' => str_repeat('0', 64),
                ]);
            }
        });
        Exceptions::fake();

        Order::create(['status' => 'open', 'total' => 1]);

        Exceptions::assertNothingReported();
        $this->assertTrue($opened);
        $this->assertSame(2, Firing::count());
    }

    // Fails without: the look and the count kept out of one transaction, on MariaDB with innodb_snapshot_isolation on
    public function test_two_events_recorded_at_once_by_a_trigger_with_a_window_are_both_counted(): void
    {
        $flow = $this->listens('trial', 30);
        $this->seeAsASnapshotDoes();
        $counted = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($flow, &$counted) {
            if (! $counted && str_contains($sql, 'update `plexus_listeners`')) {
                $counted = $this->otherSession()->table('plexus_listeners')->where('flow_id', $flow->getKey())->increment('watched') === 1;
            }
        });
        Exceptions::fake();

        Order::create(['status' => 'open', 'total' => 1]);

        Exceptions::assertNothingReported();
        $this->assertTrue($counted);
        $this->assertSame([2, 1], [Listener::sole()->watched, Firing::count()]);
    }

    // Fails without: the trim outside the transaction, on MariaDB with innodb_snapshot_isolation on
    public function test_an_event_is_kept_where_another_session_deletes_an_old_one_as_the_kept_are_trimmed(): void
    {
        $flow = $this->listens('trial');
        $firing = [
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'kind' => 'record', 'source' => 'orders',
            'input' => '{}', 'state' => Firing::TRIAL,
        ];
        DB::table('plexus_firings')->insert(array_fill(0, Firing::KEPT + 2, $firing));
        $oldest = Firing::query()->min('id');
        $this->seeAsASnapshotDoes();
        $deleted = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($oldest, &$deleted) {
            if (! $deleted && str_contains($sql, 'delete from `plexus_firings`')) {
                $deleted = $this->otherSession()->table('plexus_firings')->delete($oldest) === 1;
            }
        });
        Exceptions::fake();

        Order::create(['status' => 'open', 'total' => 1]);

        Exceptions::assertNothingReported();
        $this->assertTrue($deleted);
        $this->assertSame([1, Firing::KEPT], [Listener::sole()->watched, Firing::count()]);
    }

    // Fails without: holding() beginning no transaction inside one that the application began on the PDO itself
    #[DataProvider('triggersThatKeep')]
    public function test_an_event_inside_a_transaction_that_laravel_did_not_begin_is_kept_in_it(string $mode, ?int $coalesce): void
    {
        Exceptions::fake();
        $this->listens($mode, $coalesce);

        DB::connection()->getPdo()->beginTransaction();
        Order::create(['status' => 'open', 'total' => 1]);
        $kept = Firing::count();
        DB::connection()->getPdo()->rollBack();

        Exceptions::assertNothingReported();
        $this->assertSame([1, 0], [$kept, Firing::count()]);
    }
}
