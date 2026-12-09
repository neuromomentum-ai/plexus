<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * The take of a queued run, against another process that takes the same run, keeps its row and commits while this
 * worker waits. Without RefreshDatabase, whose transaction nothing else could see into: the rows are committed, and
 * the schema is migrated afresh and emptied after.
 *
 * The mutation this test names is caught on MariaDB 11.4 and on MySQL 8.4. It would be caught on MariaDB with
 * `innodb_snapshot_isolation=ON` (the default from 11.6) too: `Run::take` runs in no `transaction()`, and Laravel
 * retries a statement only inside one with more than one attempt, so a "Record has changed since last read" error
 * would surface as an exception, and the double play would show.
 */
class TakingSessionsTest extends TestCase
{
    use QueuedFlow;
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

    // Fails without the status condition in Run::take (->inQueue()): the update waits for the other's row, then
    // matches the run by its id alone, takes it a second time and plays it: a provider call, steps, and a RunEnded.
    public function test_a_worker_that_read_the_run_queued_and_waited_for_another_workers_take_plays_nothing_once_the_other_commits(): void
    {
        $this->decide();
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));
        $run = $this->queued();
        $id = $run->getKey();
        // A start of a worker a few seconds ago: well inside the minutes inQueue allows, so that its time half cannot
        // stand in for the status half, and not this worker's own second, for this worker stamps its take before it
        // waits, and an update that sets a column to what it already is changes no row.
        $at = now()->subSeconds(10)->format('Y-m-d H:i:s');
        [$process, $pipes, $first] = $this->startProcess(
            'another-write.php', '2',
            json_encode([["update plexus_runs set status = 'running', started_at = ? where id = ? and status = 'queued'", [$at, $id]]]),
            json_encode([]),
        );
        try {
            $this->assertSame('held 1', $first, 'The other process: '.$this->processErrors($pipes));

            $started = microtime(true);
            app(QueuedRuns::class)->play($id, time(), 270);
            $elapsed = microtime(true) - $started;
            $errors = $this->processErrors($pipes);
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The take did not wait for the run\'s row. '.$errors);
        $this->assertCount(0, $fake->specs, 'The run was played by the worker that lost the take.');
        $stored = Run::find($id);
        $this->assertSame('running', $stored->status);
        $this->assertSame($at, $stored->started_at->format('Y-m-d H:i:s'), 'The start is the other worker\'s.');
        $this->assertSame(0, $stored->steps()->count(), 'The worker that lost the take wrote steps.');
        Event::assertNotDispatched(RunEnded::class);
    }
}
