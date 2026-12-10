<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/**
 * The demo's flow `fenced`, which the browser tests of a flow's fences (resources/dashboard/e2e/fences.spec.ts) stand on:
 * its five fences and a time, what it has spent today, and the three changes of its settings that led to them.
 */
class DemoFencesTest extends TestCase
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

    public function test_the_flow_holds_its_five_fences_and_a_time_and_they_validate(): void
    {
        $settings = Flow::where('slug', 'fenced')->firstOrFail()->settings;

        $this->assertSame(['questions per caller', 'drafts per conversation', 'drafts per caller'], array_column($settings['limits'], 'name'));
        $this->assertEquals(['day' => 1, 'month' => 10, 'currency' => 'EUR', 'usd_rate' => 0.92], $settings['budget']);
        $this->assertSameStored(['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 10], $settings['breaker']);
        $this->assertSame(30, $settings['time_limit']);
        $this->assertSame(['rate', 'budget', 'resting'], array_keys($settings['refused']));
        $this->assertFalse($settings['schedules'][0]['on']);

        $this->getJson('/plexus/api/flows/fenced')->assertOk()
            ->assertJsonPath('fences.problems', [])
            ->assertJsonPath('fences.resting_until', null);
    }

    public function test_what_it_spent_today_is_read_in_the_budgets_currency(): void
    {
        $spend = $this->getJson('/plexus/api/flows/fenced')->assertOk()->json('fences.spend');

        $this->assertEquals(['day' => 0.46, 'month' => 0.46, 'partial' => ['day' => false, 'month' => false]], $spend);
    }

    public function test_its_three_changes_are_read_newest_first_each_by_whom_and_through_what(): void
    {
        $changes = $this->getJson('/plexus/api/flows/fenced/settings-changes')->assertOk()->assertJsonPath('next_page', null)->json('data');

        $this->assertSame(
            [
                ['2026-12-05T14:02:00Z', 'ada@example.com', 'dashboard', ['budget']],
                ['2026-12-04T09:15:00Z', null, 'console', ['limits', 'breaker']],
                ['2026-12-03T18:40:00Z', 'ben@example.com', 'dashboard', ['schedules']],
            ],
            array_map(fn (array $change) => [$change['at'], $change['actor'], $change['via'], array_column($change['changes'], 'key')], $changes),
        );
        $this->assertEquals(['was' => 0.5, 'became' => 1], [
            'was' => $changes[0]['changes'][0]['was']['day'],
            'became' => $changes[0]['changes'][0]['became']['day'],
        ]);

        // The flow's answer carries the same three.
        $this->assertSame($changes, $this->getJson('/plexus/api/flows/fenced')->json('fences.changes'));
    }

    public function test_its_run_holds_the_steps_the_engine_records_for_its_version(): void
    {
        $seeded = Run::whereHas('flow', fn ($query) => $query->where('slug', 'fenced'))->firstOrFail();
        $steps = Step::where('run_id', $seeded->getKey())->orderBy('sequence')->get();

        $this->assertSame(
            [[1, 'start', 'trigger.chat', 'out'], [2, 'reply', 'output', '']],
            $steps->map(fn (Step $step) => [$step->sequence, $step->node_id, $step->type, $step->port])->all(),
        );
        $this->assertNull($steps[0]->input);
        $this->assertSameStored(['text' => 'Hello?'], $steps[0]->output);
        $this->assertNull($steps[0]->cost_usd);
        $this->assertNull($steps[1]->input);
        $this->assertSameStored(['text' => 'Hello.', 'fixed' => true], $steps[1]->output);
        $this->assertSameStored(
            ['text' => 'Hello.', 'fixed' => true, 'ended_at' => 'reply', 'route' => [['node' => 'start', 'port' => 'out'], ['node' => 'reply', 'port' => '']]],
            $seeded->output,
        );

        // The same version played by the engine (it calls no model) leaves the same shape. Made here and nowhere else:
        // the test of what the flow spent today counts only the seeded run.
        $played = $this->app->make(Plexus::class)->run('fenced', ['text' => 'Hello?'], null, $seeded->version);

        $this->assertSame('done', $played->status);
        $this->assertSame($this->shape($played), $this->shape($seeded));
    }

    /** @return array{0: list<array<int, mixed>>, 1: list<string>} each step's place, kind and the keys it holds, and the run's output's keys */
    private function shape(Run $run): array
    {
        $keys = function (?array $value): ?array {
            if ($value === null) {
                return null;
            }
            $keys = array_keys($value);
            sort($keys);

            return $keys;
        };

        return [
            Step::where('run_id', $run->getKey())->orderBy('sequence')->get()->map(fn (Step $step) => [
                $step->sequence, $step->node_id, $step->type, $step->port,
                $keys($step->input), $keys($step->output),
            ])->all(),
            $keys($run->output),
        ];
    }
}
