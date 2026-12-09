<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Dashboard\Evaluating;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * The order in which a flow's row and a version's row are locked. An activation holds the flow's row for update, then
 * writes its versions; a start of an evaluation and an import hold it first too, in share mode, so that neither holds a
 * version while it waits for a flow an activation holds (a foreign key's check of the flow waits for that lock as a
 * locking read does), and the two can never deadlock. The other session here holds the flow's row as an activation
 * would. Without RefreshDatabase, whose transaction nothing else could see into: the rows are committed, and the schema
 * is migrated afresh and emptied after.
 */
class LockOrderSessionsTest extends TestCase
{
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

    /** The other session holds the flow's row, as an activation does, until it rolls back; this one waits a second. */
    private function holdTheFlow(Flow $flow): void
    {
        $other = $this->otherSession();
        $other->beginTransaction();
        $other->select('select id from plexus_flows where id = ? for update', [$flow->getKey()]);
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
        } catch (QueryException $error) {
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
}
