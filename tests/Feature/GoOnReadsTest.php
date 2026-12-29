<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * What a going on reads where no transaction is open, as its job does. Without RefreshDatabase, whose transaction
 * makes every read use the write PDO; the schema is migrated afresh here.
 */
class GoOnReadsTest extends TestCase
{
    use EndedRuns;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('A read PDO that stands for a replica is made for SQLite only.');
        }

        $this->artisan('migrate:fresh');
    }

    // Fails without: useWritePdo() on the reads of the answered wait and of the step that asked
    public function test_a_going_on_after_an_answer_reads_the_wait_and_its_step_from_the_write_connection(): void
    {
        $run = $this->failsAfterItsAnswer();
        $job = $this->sentOn($run);
        $this->app->make(Registry::class)->node(new WaitingNode);
        $this->assertSame(0, DB::connection()->transactionLevel());

        // A replica that holds no wait and no step of the run yet; everything else it answers as the write PDO does.
        DB::connection()->setReadPdo(new class(DB::connection()->getPdo()) extends \PDO
        {
            public function __construct(private readonly \PDO $write)
            {
                parent::__construct('sqlite::memory:');
            }

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (str_contains($query, 'from "plexus_waits" where "plexus_waits"."id"') || str_contains($query, '"sequence" = ?')) {
                    $query .= ' offset 1';
                }

                return $this->write->prepare($query, $options);
            }
        });

        $this->work($job);

        DB::connection()->setReadPdo(null);
        $this->assertSame(['done', null], [$run->fresh()->status, $run->fresh()->error]);
    }
}
