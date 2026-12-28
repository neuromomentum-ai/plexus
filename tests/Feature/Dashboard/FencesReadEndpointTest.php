<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\SettingsChange;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The fences of a flow as its answer gives them, with what it has spent and whether it rests, and the history read fifty to a page. */
class FencesReadEndpointTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;

    private const FENCES = [
        'limits' => [['name' => 'per-caller', 'max' => 5, 'per_hours' => 1, 'by' => 'caller']],
        'budget' => ['day' => 5.5, 'month' => 50, 'usd_rate' => 0.5, 'currency' => 'EUR'],
        'breaker' => ['failures' => 3, 'window_minutes' => 10, 'rest_minutes' => 30],
        'time_limit' => 120,
        'refused' => ['budget' => 'Not today'],
    ];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('fencePlexus', fn (?Authenticatable $user) => true);
    }

    private function spent(float $usd, $at): void
    {
        $run = Run::create([
            'flow_id' => $this->flow->getKey(),
            'version_id' => $this->version->getKey(),
            'triggered_by' => 'api',
            'status' => 'done',
            'input' => [],
            'started_at' => $at,
        ]);
        $run->steps()->create(['sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => $usd, 'started_at' => $at]);
    }

    private function fences(): array
    {
        return $this->getJson('/plexus/api/flows/decide')->assertOk()->json('fences');
    }

    public function test_the_flow_answer_carries_its_fences_as_stored_and_their_stamp(): void
    {
        $this->scheduled([$this->entry()], self::FENCES);

        $fences = $this->fences();

        $this->assertSameStored(self::FENCES['limits'], $fences['settings']['limits']);
        $this->assertEquals(self::FENCES['budget'], $fences['settings']['budget']);
        $this->assertSameStored(self::FENCES['breaker'], $fences['settings']['breaker']);
        $this->assertSame(120, $fences['settings']['time_limit']);
        $this->assertSame(['budget' => 'Not today'], $fences['settings']['refused']);
        $this->assertArrayNotHasKey('schedules', $fences['settings']);
        $this->assertSame(FenceWriting::stamp(Flow::bySlug('decide')), $fences['stamp']);
        $this->assertSame([], $fences['problems']);
    }

    public function test_a_fence_not_set_is_absent_not_null(): void
    {
        $this->scheduled([$this->entry()], ['time_limit' => 30]);

        $fences = $this->fences();

        $this->assertSame(['time_limit' => 30], $fences['settings']);
        $this->assertNull($fences['spend']);
    }

    // Fails without: `chain_default` in FenceResource::of()
    public function test_the_read_says_the_applications_default(): void
    {
        $this->scheduled([$this->entry()]);

        $fences = $this->fences();
        $this->assertArrayHasKey('chain_default', $fences);
        $this->assertNull($fences['chain_default']);

        config(['plexus.chain.budget' => '2']);
        $this->assertEquals(2.0, $this->fences()['chain_default']);
    }

    public function test_spend_is_the_day_s_and_month_s_in_the_budget_s_currency(): void
    {
        $this->scheduled([$this->entry()], ['budget' => ['day' => 5, 'month' => 50, 'usd_rate' => 0.5, 'currency' => 'EUR']]);
        $this->travelTo(now('UTC')->startOfMonth()->addDays(10)->setTime(12, 0));
        $this->spent(1.0, now('UTC'));
        $this->spent(3.0, now('UTC')->startOfMonth()->addDay());
        $this->spent(100.0, now('UTC')->startOfMonth()->subMinute());
        // Half of this is no whole number of cents: each sum is given in cents.
        $this->spent(0.01234, now('UTC'));

        $spend = $this->fences()['spend'];

        $this->assertSame(0.51, $spend['day']);
        $this->assertSame(2.01, $spend['month']);
    }

    // Fails without: the steps' started_at in Spend, which the fences' spend reads, as the day a step's cost counts to
    public function test_spend_counts_each_step_to_the_day_it_started(): void
    {
        $this->scheduled([$this->entry()], ['budget' => ['day' => 5, 'month' => 50, 'usd_rate' => 0.5, 'currency' => 'EUR']]);
        $this->travelTo(now('UTC')->startOfMonth()->addDays(10)->setTime(12, 0));
        $this->freezeSecond();
        $today = now('UTC')->startOfDay();
        $this->spent(0.4, $today->copy()->subMinute());
        Run::query()->firstOrFail()->steps()->create(['sequence' => 2, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => 0.6, 'started_at' => $today->copy()->addSeconds(30)]);

        $spend = $this->fences()['spend'];

        $this->assertEqualsWithDelta(0.3, $spend['day'], 1e-9);
        $this->assertEqualsWithDelta(0.5, $spend['month'], 1e-9);
    }

    // Fails without: `'partial' => ['day' => Spend::partial($flow, $day), 'month' => Spend::partial($flow, $month)],` in FenceResource::spend
    public function test_spend_says_for_each_period_whether_it_holds_a_call_with_no_price(): void
    {
        $this->scheduled([$this->entry()], ['budget' => ['day' => 5, 'month' => 50, 'usd_rate' => 0.5, 'currency' => 'EUR']]);
        $this->travelTo(now('UTC')->startOfMonth()->addDays(10)->setTime(12, 0));
        $this->spent(1.0, now('UTC'));
        $run = Run::create([
            'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'api',
            'status' => 'failed', 'input' => [], 'started_at' => now('UTC')->subDays(2),
        ]);
        $run->steps()->create(['sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'model' => 'unpriced-model', 'cost_usd' => null, 'started_at' => now('UTC')->subDays(2)]);

        $this->assertSame(['day' => 0.5, 'month' => 0.5, 'partial' => ['day' => false, 'month' => true]], $this->fences()['spend']);
    }

    // Fails without: `is_numeric($budget['usd_rate'] ?? null)` as the whole guard of FenceResource::spend
    public function test_spend_under_an_odd_stored_budget_asks_only_for_a_numeric_rate(): void
    {
        $this->scheduled([$this->entry()]);
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $this->spent(1.0, now('UTC'));
        $under = function (array $budget) {
            // Past the model, which refuses such settings on save.
            DB::table('plexus_flows')->where('id', $this->flow->getKey())->update(['settings' => json_encode(['budget' => $budget])]);
            $spend = $this->fences()['spend'];

            return $spend === null ? null : [$spend['day'], $spend['month']];
        };

        $this->assertSame([0.9, 0.9], $under(['day' => 5, 'month' => 50, 'usd_rate' => '0.9']));
        $this->assertSame([0, 0], $under(['usd_rate' => 0]));
        $this->assertSame([-0.9, -0.9], $under(['usd_rate' => -0.9]));
        $this->assertNull($under(['day' => 5, 'month' => 50]));
        $this->assertNull($under(['day' => 5, 'month' => 50, 'usd_rate' => 'abc']));
    }

    public function test_spend_is_null_without_a_budget(): void
    {
        $this->scheduled([$this->entry()], ['time_limit' => 30]);
        $this->spent(1.0, now('UTC'));

        $this->assertNull($this->fences()['spend']);
    }

    public function test_resting_until_is_given_while_the_breaker_rests_and_null_otherwise(): void
    {
        $this->scheduled([$this->entry()], ['breaker' => self::FENCES['breaker']]);
        $this->travelTo('2026-12-06 10:00:00');

        $this->assertNull($this->fences()['resting_until']);

        Cache::put('plexus:breaker:'.$this->flow->getKey(), ['failures' => [], 'until' => now()->getTimestamp() + 600], 3600);
        $this->assertSame('2026-12-06T10:10:00Z', $this->fences()['resting_until']);

        $this->travelTo('2026-12-06 10:11:00');
        $this->assertNull($this->fences()['resting_until']);
    }

    public function test_a_breaker_cache_that_throws_is_reported_and_read_as_not_resting(): void
    {
        Exceptions::fake();
        $this->scheduled([$this->entry()], ['breaker' => self::FENCES['breaker']]);
        $cache = \Mockery::mock(Repository::class);
        $cache->shouldReceive('get')->andThrow(new \RuntimeException('The cache is down.'));
        $this->app->instance(Breaker::class, new Breaker($cache));

        $this->assertNull($this->fences()['resting_until']);

        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The cache is down.');
    }

    public function test_stored_settings_that_no_longer_validate_are_listed_in_problems(): void
    {
        $this->scheduled([$this->entry()]);
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => json_encode(['time_limit' => 9000, 'limits' => 'x'])]);

        $problems = $this->fences()['problems'];

        $this->assertContains('settings.time_limit must be an integer from 1 to 600', $problems);
        $this->assertNotEmpty(array_filter($problems, fn (string $p) => str_starts_with($p, 'settings.limits')));
    }

    private function change(Flow $flow, ?array $before, ?array $after, ?string $actor = null, string $via = 'code'): SettingsChange
    {
        return $flow->settingsChanges()->create(['via' => $via, 'actor' => $actor, 'before' => $before, 'after' => $after]);
    }

    public function test_the_last_three_changes_come_with_the_flow(): void
    {
        $flow = $this->scheduled([$this->entry()]);
        SettingsChange::query()->delete();
        foreach ([10, 20, 30, 40] as $limit) {
            $this->change($flow, [], ['time_limit' => $limit], 'ada@example.com', 'dashboard');
        }

        $changes = $this->fences()['changes'];

        $this->assertCount(3, $changes);
        $this->assertSame([40, 30, 20], array_map(fn (array $c) => $c['changes'][0]['became'], $changes));
        $this->assertSame('ada@example.com', $changes[0]['actor']);
        $this->assertSame('dashboard', $changes[0]['via']);
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $changes[0]['at']);
    }

    // Fails without: the null `at` of a change row that holds no time (FenceResource::change).
    public function test_a_change_with_no_stored_time_has_no_time(): void
    {
        $flow = $this->scheduled([$this->entry()]);
        SettingsChange::query()->delete();
        DB::table('plexus_settings_changes')->insert(['flow_id' => $flow->getKey(), 'via' => 'code', 'created_at' => null]);

        $row = $this->fences()['changes'][0];

        $this->assertArrayHasKey('at', $row);
        $this->assertNull($row['at']);
    }

    public function test_the_history_is_fifty_to_a_page_newest_first_with_a_next_page(): void
    {
        $flow = $this->scheduled([$this->entry()]);
        SettingsChange::query()->delete();
        for ($i = 1; $i <= 120; $i++) {
            $this->change($flow, [], ['time_limit' => ($i % 600) + 1]);
        }

        $first = $this->getJson('/plexus/api/flows/decide/settings-changes')->assertOk()->json();
        $this->assertCount(50, $first['data']);
        $this->assertSame(2, $first['next_page']);
        $ids = array_column($first['data'], 'id');
        $sorted = $ids;
        rsort($sorted);
        $this->assertSame($sorted, $ids);

        $second = $this->getJson('/plexus/api/flows/decide/settings-changes?page=2')->assertOk()->json();
        $this->assertCount(50, $second['data']);
        $this->assertSame(3, $second['next_page']);
        $this->assertLessThan(min($ids), max(array_column($second['data'], 'id')));

        $third = $this->getJson('/plexus/api/flows/decide/settings-changes?page=3')->assertOk()->json();
        $this->assertCount(20, $third['data']);
        $this->assertNull($third['next_page']);

        $this->getJson('/plexus/api/flows/decide/settings-changes?page=0')->assertStatus(422)->assertExactJson(['message' => 'page must be a whole number of 1 or more.']);
        $this->getJson('/plexus/api/flows/decide/settings-changes?page[]=1')->assertStatus(422)->assertExactJson(['message' => 'page must be a whole number of 1 or more.']);
        $this->getJson('/plexus/api/flows/nowhere/settings-changes')->assertStatus(404);
    }

    public function test_a_change_lists_only_the_top_keys_that_differ_in_the_fixed_order(): void
    {
        $flow = $this->scheduled([$this->entry()]);
        SettingsChange::query()->delete();
        $before = ['time_limit' => 30, 'budget' => ['day' => 1, 'month' => 2, 'usd_rate' => 1, 'currency' => 'USD'], 'limits' => [['name' => 'a', 'max' => 1, 'per_hours' => 1]]];
        $after = ['refused' => ['budget' => 'No'], 'time_limit' => 60, 'budget' => ['month' => 2, 'day' => 1, 'currency' => 'USD', 'usd_rate' => 1], 'schedules' => [], 'limits' => []];
        $this->change($flow, $before, $after);

        $changes = $this->getJson('/plexus/api/flows/decide/settings-changes')->assertOk()->json('data.0.changes');

        $this->assertSame(['limits', 'time_limit', 'refused', 'schedules'], array_column($changes, 'key'));
        $this->assertSameStored([['name' => 'a', 'max' => 1, 'per_hours' => 1]], $changes[0]['was']);
        $this->assertSame([], $changes[0]['became']);
        $this->assertSame(30, $changes[1]['was']);
        $this->assertSame(60, $changes[1]['became']);
        $this->assertNull($changes[2]['was']);
        $this->assertSame(['budget' => 'No'], $changes[2]['became']);
        $this->assertNull($changes[3]['was']);
    }

    public function test_can_fences_follows_the_gate_by_its_own_name(): void
    {
        $this->scheduled([$this->entry()]);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        $this->assertTrue($this->getJson('/plexus/api/flows/decide')->json('can.fences'));

        Gate::define('fencePlexus', fn (?Authenticatable $user) => false);
        $this->assertFalse($this->getJson('/plexus/api/flows/decide')->json('can.fences'));
    }
}
