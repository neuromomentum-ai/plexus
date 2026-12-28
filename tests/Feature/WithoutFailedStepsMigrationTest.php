<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\WithoutFailedStepsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A run whose step failed goes on as it should on a host that has not run the migration of failed_steps. */
class WithoutFailedStepsMigrationTest extends TestCase
{
    use RefreshDatabase;
    use WithoutFailedStepsMigration;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    // Fails without: Run::countsFailedSteps() before the count is written
    public function test_a_handled_failure_still_ends_done_and_is_counted_nowhere()
    {
        Exceptions::fake();
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('boom', fn () => throw new \RuntimeException('no')));

        $seen = $this->withoutFailedStepsMigration(function () use ($registry) {
            $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'mid', 'type' => 'boom', 'config' => ['on_failure' => 'error']],
                ['id' => 'end', 'type' => 'output'],
            ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'mid'], ['from' => 'mid', 'port' => 'error', 'to' => 'end']]], $registry);
            $version = Version::draft(Flow::create(['slug' => 'booms', 'name' => 'Booms']), $graph);
            $version->flow->update(['active_version_id' => $version->getKey()]);

            $run = $this->app->make(Plexus::class)->run('booms', []);

            return [$run->status, $run->failedSteps(), (new RunEnded($run))->failedSteps];
        });

        $this->assertSame(['done', 0, 0], $seen);
        Exceptions::assertNothingReported();
    }

    // Fails without: the guard of the column in the list's select and in its `done_failed_step` filter.
    public function test_the_runs_list_answers_with_no_step_failed_and_the_filter_with_no_run()
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $flow = Flow::create(['slug' => 'plain', 'name' => 'Plain']);
        $version = Version::draft($flow, Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'end', 'type' => 'output'],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']]], $this->app->make(Registry::class)));
        $version->flow->update(['active_version_id' => $version->getKey()]);

        $seen = $this->withoutFailedStepsMigration(function () {
            $this->app->make(Plexus::class)->run('plain', []);

            $connection = (new Run)->getConnection();
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $listed = array_column($this->getJson('/plexus/api/runs')->assertOk()->json('runs'), 'failed_steps');
            // SQLite takes the quoted name of a column that is not there for a text, so the statements are read.
            $this->assertStringNotContainsString('"failed_steps"', implode("\n", array_column($connection->getQueryLog(), 'query')));

            return [
                $listed,
                $this->getJson('/plexus/api/runs?status=done_failed_step')->assertOk()->json('runs'),
            ];
        });

        $this->assertSame([[0], []], $seen);
    }

    // Fails without: the list asking once, for its select and its filter together, whether the column is there
    public function test_the_filtered_list_asks_once_whether_the_column_is_there()
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);

        [$asking, $listing] = $this->withoutFailedStepsMigration(function () {
            $connection = (new Run)->getConnection();
            $connection->enableQueryLog();
            $connection->flushQueryLog();
            Run::countsFailedSteps();
            $asking = array_column($connection->getQueryLog(), 'query');

            $connection->flushQueryLog();
            $this->getJson('/plexus/api/runs?status=done_failed_step')->assertOk();

            return [$asking, array_column($connection->getQueryLog(), 'query')];
        });

        $this->assertNotEmpty($asking);
        $this->assertCount(count($asking), array_intersect($listing, $asking));
    }
}
