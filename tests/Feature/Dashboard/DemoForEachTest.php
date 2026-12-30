<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/** The demo's flow `morning-stories`: a loop over twelve stories, and three runs in which item 7 fails. */
class DemoForEachTest extends TestCase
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
        // The served demo plays its runs on a worker's queue; Testbench's own plays them where they are asked for.
        config(['plexus.queue.connection' => 'database']);
    }

    // Fails without: the seeder holds no flow with a loop, or its two versions do the same with an item that fails.
    public function test_the_first_version_ends_the_run_at_a_failed_item_and_the_second_skips_it(): void
    {
        $versions = Flow::where('slug', 'morning-stories')->firstOrFail()->versions()->orderBy('number')->get();
        $loops = $versions->map(fn ($version) => collect($version->graph['nodes'])->firstWhere('id', 'each_item'));
        $passing = $loops->map(fn (array $loop) => $loop['config']['item_fails'] ?? null);

        $this->assertSame(['foreach', 'foreach'], $loops->pluck('type')->all());
        $this->assertSame([null, 'skip'], $passing->all());
    }

    // Fails without: no run of the demo stands failed inside a loop with its state kept, so no page offers to go on.
    public function test_the_newer_run_of_the_first_version_failed_at_item_seven_and_can_go_on(): void
    {
        [, $failed] = $this->runs();

        $this->assertSame(
            [1, 'failed', 'provider'],
            [$failed['version']['number'], $failed['status'], $failed['failure']],
        );
        $this->assertCount(22, $failed['steps']);
        $this->assertSame([true, 'summarize'], [$failed['go_on']['can'], $failed['go_on']['step']]);
        $this->assertSameStored(['loop' => 'each_item', 'number' => 7, 'of' => 12], $failed['go_on']['item']);
    }

    // Fails without: no run of the demo is done with an item skipped, or another item than the seventh is.
    public function test_the_run_of_the_second_version_is_done_with_item_seven_skipped(): void
    {
        [$skipped] = $this->runs();
        $passed = array_values(array_filter($skipped['steps'], fn (array $step) => $step['skipped'] ?? false));

        $this->assertSame(
            [2, 'done', 1],
            [$skipped['version']['number'], $skipped['status'], $skipped['failed_steps']],
        );
        $this->assertCount(40, $skipped['steps']);
        $this->assertSame(
            [['summarize', 7, 'provider']],
            array_map(fn (array $step) => [$step['node_id'], $step['item']['number'], $step['failure']], $passed),
        );
        $this->assertCount(11, $this->given($skipped, 'reshape')['translations']);
    }

    // Fails without: no run of the demo went on inside an item, or it lost the results of the six items before it.
    public function test_the_older_run_of_the_first_version_went_on_from_item_seven_to_its_end(): void
    {
        [, , $went] = $this->runs();
        $seventh = array_filter($went['steps'], fn (array $step) => ($step['item']['number'] ?? null) === 7);

        $this->assertSame([1, 'done', true], [$went['version']['number'], $went['status'], $went['went_on']]);
        $this->assertSame(['each_item', 'summarize', 'summarize', 'translate'], array_column($seventh, 'node_id'));
        $this->assertCount(12, $this->given($went, 'reshape')['translations']);
    }

    /** @return list<array<string, mixed>> the three runs of the flow, newest first, as their pages read them */
    private function runs(): array
    {
        $listed = $this->getJson('/plexus/api/runs?flow=morning-stories')->assertOk()->assertJsonPath('total', 3);

        return array_map(
            fn (int $id) => $this->getJson("/plexus/api/runs/{$id}")->assertOk()->json('run'),
            array_column($listed->json('runs'), 'id'),
        );
    }

    /** @return array<string, mixed> what a step of the run gave */
    private function given(array $run, string $node): array
    {
        return collect($run['steps'])->firstWhere('node_id', $node)['output'];
    }
}
