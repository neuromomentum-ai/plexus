<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * The count of a limit read where no transaction is open, as a chat's is read: from the write connection. Without
 * RefreshDatabase, whose transaction makes every read use the write PDO; the schema is migrated afresh here.
 */
class AdmissionOutsideATransactionTest extends TestCase
{
    use QueuedFlow;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('A second database in memory stands for a replica on SQLite only.');
        }

        $this->artisan('migrate:fresh');
    }

    // Fails without: useWritePdo() on the count of rate().
    public function test_the_count_under_the_lock_reads_the_write_connection(): void
    {
        $this->decide(['limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]], 'refused' => ['rate' => 'Slow down.']]);
        Run::create([
            'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'api',
            'caller' => 'ann', 'status' => 'done', 'input' => [], 'started_at' => now(),
        ]);
        $this->assertSame(0, DB::connection()->transactionLevel());
        DB::connection()->setReadPdo(new \PDO('sqlite::memory:'));

        try {
            $refusal = $this->app->make(Fences::class)->admit($this->flow, $this->version, null, 'ann', null, fn () => throw new \LogicException('stored'));
        } catch (QueryException) {
            $this->fail('The count was read from the read connection.');
        }

        $this->assertSame('rate', $refusal->reason);
    }

    // Fails without: useWritePdo() on the question for the run that holds the key, asked after a refusal
    public function test_the_run_that_holds_the_key_is_asked_of_the_write_connection_after_a_refusal(): void
    {
        $this->decide([]);
        $flow = $this->flow->load('activeVersion');
        $holder = Run::create([
            'flow_id' => $flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'event', 'status' => 'queued',
            'input' => [], 'queued_at' => now(), 'started_at' => now(), 'request_key' => 'order-7',
        ]);
        $replica = new \PDO('sqlite::memory:');
        $replica->exec('create table plexus_runs (id integer, flow_id integer, request_key text)');
        DB::connection()->setReadPdo($replica);

        $answered = $this->app->make(QueuedRuns::class)->ask($flow, [], 'event', key: 'order-7', refusedKey: fn () => 'refused-7', origin: new Origin(40, 5, 12));

        $this->assertSame($holder->getKey(), $answered->getKey());
        $this->assertSame(1, Run::query()->useWritePdo()->count());
    }
}
