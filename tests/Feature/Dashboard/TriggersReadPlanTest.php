<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * How real MySQL reads the last runs of flows quiet for the day, in a table whose statistics are those of its rows. No
 * RefreshDatabase: ANALYZE TABLE commits, so the rows are committed, and the tables are made again after the test.
 */
class TriggersReadPlanTest extends TestCase
{
    use ListeningFlow;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $connection = DB::connection();
        if (! $connection instanceof MySqlConnection || $connection->isMaria()) {
            $this->markTestSkipped('Only real MySQL reads each entry of the index for bound values; MariaDB skips through it either way.');
        }
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Queue::fake();
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        $connection = DB::connection();
        // A test skipped elsewhere migrated nothing.
        if ($connection instanceof MySqlConnection && ! $connection->isMaria()) {
            $this->artisan('migrate:fresh');
        }

        parent::tearDown();
    }

    // Fails without: the values written into the statement; with bound ones MySQL reads each run of the quiet flows
    public function test_the_last_runs_of_quiet_flows_are_found_without_reading_each_of_their_runs(): void
    {
        $connection = DB::connection();
        $at = ['triggered_by' => 'record', 'status' => 'done', 'queued_at' => now()->subDays(2), 'started_at' => now()->subDays(2)];
        $few = $this->listening(slug: 'few');
        $this->queued(['flow_id' => $few->getKey(), 'version_id' => $few->active_version_id] + $at);
        $many = $this->listening(slug: 'many');
        $run = $this->queued(['flow_id' => $many->getKey(), 'version_id' => $many->active_version_id] + $at)->getAttributes();
        unset($run['id']);
        foreach (array_chunk(array_fill(0, 3000, $run), 500) as $runs) {
            $connection->table('plexus_runs')->insert($runs);
        }
        $connection->select('analyze table plexus_runs');
        $readNext = fn () => (int) $connection->selectOne("show session status like 'Handler_read_next'")->Value;

        $before = $readNext();
        $this->getJson('/plexus/api/triggers')->assertOk();

        $this->assertLessThan(300, $readNext() - $before);
    }
}
