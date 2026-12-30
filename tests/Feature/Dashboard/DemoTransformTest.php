<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/** The demo's flow `news-digest`, which resources/dashboard/e2e/transform.spec.ts stands on. */
class DemoTransformTest extends TestCase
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

    // Fails without: the seeder holds no flow with a Transform step, so the demo shows none of the four values.
    public function test_the_flow_has_a_step_that_shapes_four_values(): void
    {
        $version = Flow::where('slug', 'news-digest')->firstOrFail()->activeVersion;
        $rows = collect($version->graph['nodes'])->firstWhere('id', 'reshape')['config']['values'];

        $this->assertSame(['titles', 'count', 'headline', 'language'], array_column($rows, 'name'));
        $this->assertEquals([['take' => 'title'], ['first' => 10]], $rows[0]['then']);
        $this->assertEquals([['count' => true]], $rows[1]['then']);
    }

    // Fails without: no run of the flow is seeded, so the demo shows no step's shaped values.
    public function test_one_run_is_done_and_its_step_holds_what_it_read_and_gave(): void
    {
        $listed = $this->getJson('/plexus/api/runs?flow=news-digest')->assertOk()->assertJsonPath('total', 1);
        $run = $this->getJson("/plexus/api/runs/{$listed->json('runs.0.id')}")->assertOk()->json('run');
        $step = collect($run['steps'])->firstWhere('node_id', 'reshape');

        $this->assertSame('done', $run['status']);
        $this->assertEquals([
            'titles' => ['Ferry timetable changes', 'Library opens a reading room', 'Cycle path reaches the park'],
            'count' => 3, 'headline' => 'Top news of 29 December', 'language' => 'lt',
        ], $step['output']);
        $this->assertEqualsCanonicalizing(['titles', 'count', 'headline'], array_keys($step['input']));
        $this->assertSame('Top news of 29 December', $run['answered']);
    }
}
