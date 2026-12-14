<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/** The demo's flows `reviewed`, `paused` and `first-draft`, which the browser tests of waiting (resources/dashboard/e2e/waiting.spec.ts) stand on. */
class DemoWaitingTest extends TestCase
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

    // Fails without: the seeder holds no flow that waits, so there is nothing for a person to answer or a time to pass on the demo.
    public function test_the_flows_that_wait_are_active_and_have_no_run(): void
    {
        foreach (['reviewed', 'paused'] as $slug) {
            $this->getJson("/plexus/api/flows/{$slug}")->assertOk()->assertJsonPath('flow.active_version.number', 1);
            $this->getJson("/plexus/api/runs?flow={$slug}")->assertOk()->assertJsonPath('total', 0);
        }

        $reviewed = $this->getJson('/plexus/api/flows/reviewed')->json('flow.active_version.id');
        $graph = $this->getJson("/plexus/api/versions/{$reviewed}")->assertOk()->json('version.graph');
        $this->assertSame('approval', collect($graph['nodes'])->firstWhere('id', 'review')['type']);
        $this->assertEqualsCanonicalizing(['yes', 'no', 'none', 'exhausted'], collect($graph['edges'])->where('from', 'review')->pluck('port')->all());

        $paused = $this->getJson('/plexus/api/flows/paused')->json('flow.active_version.id');
        $nodes = collect($this->getJson("/plexus/api/versions/{$paused}")->assertOk()->json('version.graph.nodes'));
        $this->assertSame('delay', $nodes->firstWhere('id', 'wait')['type']);
    }

    // Fails without: the case of `reviewed` is missing or refused, so the demo shows no case that answers an approval.
    public function test_its_case_says_what_the_person_answers(): void
    {
        $answer = $this->getJson('/plexus/api/flows/reviewed/cases')->assertOk();

        $this->assertSame([], $answer->json('problems'));
        $this->assertSame('published-at-the-second-draft', $answer->json('set.cases.0.id'));
        $this->assertSameStored(['review' => [['answer' => 'no', 'note' => 'Shorter.'], ['answer' => 'yes']]], $answer->json('set.cases.0.approvals'));
    }

    // Fails without: the demo holds no flow that has never had an active version and waits for a person, or a run of it.
    public function test_the_first_draft_waits_for_a_person_and_has_no_active_version_no_cases_and_no_run(): void
    {
        $flow = $this->getJson('/plexus/api/flows/first-draft')->assertOk()->json('flow');
        $this->assertSame(['Waiting news, first draft', null, 1], [$flow['name'], $flow['active_version'], $flow['latest_version']['number']]);
        $this->assertFalse($flow['latest_version']['calls_model']);

        $nodes = $this->getJson("/plexus/api/versions/{$flow['latest_version']['id']}")->assertOk()->json('version.graph.nodes');
        $types = array_column($nodes, 'type', 'id');
        $this->assertSame(['trigger.schedule', 'approval'], [$types['start'], $types['review']]);
        $this->assertNull($this->getJson('/plexus/api/flows/first-draft/cases')->assertOk()->json('set'));
        $this->getJson('/plexus/api/runs?flow=first-draft')->assertOk()->assertJsonPath('total', 0);
    }

    // Fails without: the flows are seeded before `checked` and move the ids that the tests of a run's page stand on.
    public function test_the_flows_seeded_before_keep_their_ids(): void
    {
        $id = fn (string $slug) => Flow::where('slug', $slug)->firstOrFail()->getKey();

        $this->assertLessThan($id('reviewed'), $id('checked'));
        $this->assertLessThan($id('paused'), $id('checked'));
        $this->assertLessThan($id('first-draft'), $id('paused'));
    }
}
