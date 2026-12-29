<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\OpenTransactions;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * A run inside the application's transaction that the server ends for a deadlock. Without RefreshDatabase, whose
 * transaction would be the one ended: the rows are committed, and the schema is migrated afresh and emptied after.
 */
class DeadlockSessionsTest extends TestCase
{
    use TwoSessions;
    use WithoutSkillsMigration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->twoSessionsOnly();
        $this->artisan('migrate:fresh');
        Schema::dropIfExists('probe');
        Schema::create('probe', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->integer('n');
        });
        DB::table('probe')->insert(array_map(fn (int $id) => ['id' => $id, 'n' => 0], range(1, 500)));
    }

    protected function tearDown(): void
    {
        $connection = DB::connection(config('plexus.connection'));
        // A test skipped on SQLite migrated nothing.
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::dropIfExists('probe');
            foreach (self::PLEXUS_TABLES as $table) {
                $connection->table($table)->delete();
            }
        }

        TestCase::tearDown();
    }

    /** @var array{0: resource, 1: array<int, resource>, 2: string}|null */
    private ?array $process = null;

    /** Has the server end the open transaction for a deadlock: the failure of the statement is thrown. */
    private function deadlock(): void
    {
        DB::update('update probe set n = 1 where id = 1');
        $this->process = $this->startProcess('another-deadlock.php');
        $this->assertSame('holds', $this->process[2], $this->processErrors($this->process[1]));
        DB::update('update probe set n = 1 where id = 2');
    }

    /** Runs $then in a transaction, rolled back after, and ends the other process. */
    private function inATransaction(Closure $then): void
    {
        DB::beginTransaction();
        try {
            $then();
        } finally {
            DB::rollBack();
            if ($this->process !== null) {
                $this->endProcess($this->process[0], $this->process[1]);
            }
        }
    }

    // Fails without: the statement asked before inTransaction(), which tells MySQL's driver that its transaction ended
    public function test_a_transaction_the_server_has_just_ended_is_known_to_be_ended()
    {
        $this->inATransaction(function () {
            try {
                $this->deadlock();
                $this->fail('No deadlock.');
            } catch (QueryException) {
            }

            $this->assertTrue(OpenTransactions::endedByTheDatabase(DB::connection(), 1));
        });
    }

    // Fails without: the ended transaction asked about before the first writing of a failed run's state
    public function test_a_run_whose_transaction_the_server_ended_earlier_writes_no_row_and_leaves_the_level()
    {
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('deadlocks', fn () => $this->deadlock()));
        $version = Version::draft(Flow::create(['slug' => 'locks', 'name' => 'Locks']), Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'lock', 'type' => 'deadlocks'],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'lock']]], $registry));
        Exceptions::fake();

        $this->inATransaction(function () use ($version) {
            $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'hi']);

            $this->assertStringContainsString('1213', (string) $run->error);
            $this->assertSame(1, DB::transactionLevel());
        });

        Exceptions::assertNothingReported();
    }
}
