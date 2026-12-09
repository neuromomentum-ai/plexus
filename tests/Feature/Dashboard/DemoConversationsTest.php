<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/**
 * The demo's flow `assistant`, which the browser tests of a flow's conversations (resources/dashboard/e2e/
 * conversations.spec.ts) stand on: three conversations, one with runs, the application's entries and a refused turn,
 * one of two runs, and one with no key that was refused alone. Seeded so that the first run listed is still `fenced`'s
 * and no run failed, which other browser tests count on.
 */
class DemoConversationsTest extends TestCase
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

    public function test_the_flows_box_counts_three_conversations_two_with_a_refused_turn_newest_first(): void
    {
        $box = $this->getJson('/plexus/api/flows/assistant')->assertOk()->json('threads_box');

        $this->assertSame(3, $box['count']);
        $this->assertSame(2, $box['refused']);
        $this->assertSame(['user-42', 'user-17', null], array_column($box['latest'], 'key'));
        $this->assertSame(DemoSeeder::KEYLESS_THREAD, $box['latest'][2]['id']);
        $this->assertSame(
            [
                ['2026-12-01T14:02:00+00:00', '2026-12-01T14:09:00+00:00', 7, 1, 'And another draft, for a florist?'],
                ['2026-11-30T11:40:00+00:00', '2026-11-30T11:52:00+00:00', 2, 0, 'Thank you, that helps.'],
                ['2026-11-29T22:15:00+00:00', '2026-11-29T22:15:00+00:00', 1, 1, 'What is your budget?'],
            ],
            array_map(fn (array $row) => [$row['began'], $row['last'], $row['turns'], $row['refused'], $row['last_said']], $box['latest']),
        );
    }

    public function test_the_list_filters_by_key_refused_and_day(): void
    {
        $keys = fn (string $query) => array_column($this->getJson('/plexus/api/flows/assistant/threads'.$query)->assertOk()->json('threads'), 'key');

        $this->assertSame(['user-17'], $keys('?key=user-17'));
        $this->assertSame(['user-42', null], $keys('?refused=1'));
        $this->assertSame(['user-42'], $keys('?from=2026-12-01'));
        $this->assertSame(['user-17', null], $keys('?to=2026-11-30'));
        $this->assertSame([], $keys('?key=nobody'));
    }

    public function test_user_42_reads_runs_entries_and_a_refusal_in_order(): void
    {
        $id = $this->getJson('/plexus/api/flows/assistant')->json('threads_box.latest.0.id');
        $answer = $this->getJson('/plexus/api/threads/'.$id)->assertOk();

        $answer->assertJsonPath('thread.runs', 3)
            ->assertJsonPath('thread.refused', 1)
            ->assertJsonPath('thread.entries', 3)
            ->assertJsonPath('thread.cost_usd', '0.018000')
            ->assertJsonPath('earlier', null);
        $turns = $answer->json('turns');
        $this->assertSame(['run', 'ready', 'run', 'sent', 'form', 'run', 'refused'], array_column($turns, 'kind'));
        $this->assertSame(['done', 'done', 'done'], array_column(array_filter($turns, fn (array $turn) => $turn['kind'] === 'run'), 'status'));
        $this->assertSame([1, 'answered', 'draft', 6400, '0.011000'], [$turns[2]['version'], $turns[2]['ended_at'], $turns[2]['tag'], $turns[2]['duration_ms'], $turns[2]['cost_usd']]);
        $this->assertSameStored(['reason' => 'rate', 'period' => null, 'caller' => 'user-42', 'tag' => 'draft'], $turns[6]['data']);
        $this->assertSame('You have asked a lot today. Please try again tomorrow.', $turns[6]['answered']);

        // The entry whose text is long, with a word that has no place to break, and whose data is large.
        $this->assertGreaterThan(1000, mb_strlen($turns[4]['answered']));
        $this->assertStringContainsString(str_repeat('Lengthy', 40), $turns[4]['answered']);
        $this->assertGreaterThan(5000, strlen(json_encode($turns[4]['data'])));
    }

    public function test_no_run_failed_and_the_first_run_listed_is_still_fenceds(): void
    {
        $this->getJson('/plexus/api/runs?status=failed')->assertOk()->assertJsonPath('total', 0);
        $this->assertSame('fenced', $this->getJson('/plexus/api/runs')->json('runs.0.flow.slug'));
    }
}
