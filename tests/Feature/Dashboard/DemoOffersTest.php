<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Carbon\Carbon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/** The demo's flows offered to outside agents, their tokens and calls (e2e/outside-agents, layout, accessibility). */
class DemoOffersTest extends TestCase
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

    // Fails without: the seeder offers no flow and stores no call, so the demo's two boxes are empty.
    public function test_two_flows_are_offered_one_called_and_one_not_shown(): void
    {
        $offered = $this->getJson('/plexus/api/triggers')->assertOk()->json('agents.offered');

        $this->assertSame([
            ['name' => 'morning_stories', 'flow' => ['slug' => 'morning-stories', 'name' => 'Morning stories'],
                'calls' => 0, 'shown' => false],
            ['name' => 'tenders', 'flow' => ['slug' => 'tenders', 'name' => 'Tenders'], 'calls' => 14, 'shown' => true],
        ], $offered);
        $this->getJson('/plexus/api/runs?triggered_by=mcp')->assertOk()
            ->assertJsonPath('total', 14)->assertJsonPath('runs.0.status', 'done');
    }

    // Fails without: no token is seeded, or the second may call more than the one flow chosen for it, or was used.
    public function test_one_token_may_call_every_flow_and_one_a_chosen_flow(): void
    {
        $tokens = $this->getJson('/plexus/api/triggers')->assertOk()->json('agents.tokens');

        $this->assertSame(['editor-assistant', 'desk-agent'], array_column($tokens, 'name'));
        $this->assertSame([null, ['morning_stories']], array_column($tokens, 'flows'));
        $this->assertNotNull($tokens[0]['last_used_at']);
        $this->assertNull($tokens[1]['last_used_at']);
    }

    // Fails without: the demo names no address, so neither box shows one.
    public function test_the_demo_names_the_address(): void
    {
        $this->assertSame('agents/mcp', config('plexus.mcp.path'));
    }

    // Fails without: the flow `tenders`, its offer or a token dated after the first call made with them.
    public function test_the_flow_the_offer_and_the_tokens_precede_the_first_call(): void
    {
        $flow = Flow::where('slug', 'tenders')->sole();
        $first = Run::where('triggered_by', StartedBy::MCP)->min('queued_at');
        $since = Carbon::parse($flow->settings['tool']['since'])->toDateTimeString();

        $this->assertLessThanOrEqual($since, $flow->activeVersion->created_at->toDateTimeString());
        $this->assertLessThanOrEqual($since, $flow->created_at->toDateTimeString());
        $this->assertLessThanOrEqual($first, $since);
        $this->assertLessThanOrEqual($first, (string) AgentToken::max('created_at'));
    }
}
