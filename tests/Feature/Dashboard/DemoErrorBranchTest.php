<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/** The demo's flow `morning-news`, which the browser test of the error branch (resources/dashboard/e2e/error-branch.spec.ts) stands on. */
class DemoErrorBranchTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(DemoServiceProvider::class);
        $this->seed(DemoSeeder::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    // Fails without: the seeder holds no flow with an error branch, so the demo shows no step that is tried again and left by `error`.
    public function test_the_flow_tries_its_summary_again_and_leaves_by_the_error_port(): void
    {
        $versions = Flow::where('slug', 'morning-news')->firstOrFail()->versions()->orderBy('number')->get();
        $this->assertCount(2, $versions);

        foreach ([[$versions[0], 'give_up', 'fail'], [$versions[1], 'notify', 'tool']] as [$version, $next, $type]) {
            $nodes = collect($version->graph['nodes']);
            $this->assertSame([2, 'error'], [$nodes->firstWhere('id', 'summarize')['config']['try_again'], $nodes->firstWhere('id', 'summarize')['config']['on_failure']]);
            $this->assertSame($next, collect($version->graph['edges'])->firstWhere(fn (array $edge) => [$edge['from'], $edge['port']] === ['summarize', 'error'])['to']);
            $this->assertSame($type, $nodes->firstWhere('id', $next)['type']);
        }
    }

    // Fails without: no run is played by the newer version, so the demo has no run that went on after a step failed.
    public function test_one_run_is_done_after_its_summary_failed_three_times(): void
    {
        $run = $this->ofStatus('done');

        $this->assertSame(1, $run['failed_steps']);
        $this->assertSame(['start', 'summarize', 'summarize', 'summarize', 'notify', 'answer'], array_column($run['steps'], 'node_id'));
        $this->assertSame('The news digest was not written today. The editors were told.', $run['answered']);
    }

    // Fails without: no run is played by the older version, so the demo has no run that a step of the flow ended.
    public function test_one_run_is_ended_by_the_step_that_ends_as_failed(): void
    {
        $run = $this->ofStatus('failed');

        $this->assertSame(['ended', 'Summary failed: The provider answered 529.'], [$run['failure'], $run['error']]);
        $this->assertSame(['start', 'summarize', 'summarize', 'summarize', 'give_up'], array_column($run['steps'], 'node_id'));
    }

    /** The one run of `morning-news` with this status, as its page reads it. */
    private function ofStatus(string $status): array
    {
        $listed = $this->getJson("/plexus/api/runs?flow=morning-news&status={$status}")->assertOk()->assertJsonPath('total', 1);

        return $this->getJson("/plexus/api/runs/{$listed->json('runs.0.id')}")->assertOk()->json('run');
    }
}
