<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Trigger;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/**
 * The demo's four chains of runs and its flows that start at the end of a flow's run: what the browser tests of a chain
 * and of a flow trigger (resources/dashboard/e2e) stand on.
 */
class DemoChainTest extends TestCase
{
    use RefreshDatabase;

    private const SPENT = 'The chain this run would join may spend 0.50 USD and has spent 0.5021 USD. The bound is the chain budget of the flow order-follow-up.';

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
        // The served demo plays its runs on a worker's queue; Testbench's own plays them where they are asked for.
        config(['plexus.queue.connection' => 'database']);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    // Fails without: the flows that call flows seeded only where the demo asks for them, so these flows keep their one version.
    public function test_a_demo_that_asks_for_no_flow_that_calls_flows_is_given_none(): void
    {
        $this->assertSame([1, 1], [Flow::where('slug', 'customer-note')->sole()->versions()->count(), Flow::where('slug', 'paid-order-thanks')->sole()->versions()->count()]);
        $this->assertSame(0, Run::where('triggered_by', StartedBy::SUBFLOW)->count());
    }

    /** The id of the first run the list shows for these filters. */
    private function listed(string $query): int
    {
        return $this->getJson("/plexus/api/runs?{$query}")->assertOk()->json('runs.0.id');
    }

    /** @return array<string, mixed> the chain, as the page of that run is given it */
    private function chain(int $run): array
    {
        return $this->getJson("/plexus/api/runs/{$run}")->assertOk()->json('chain');
    }

    /** @return array<string, mixed> what is said of the whole chain */
    private function whole(array $chain): array
    {
        return array_intersect_key($chain, array_flip(['began_at', 'runs', 'deepest', 'unended', 'whole', 'more', 'spent_usd', 'budget', 'reached']));
    }

    /**
     * Each row by what the tree draws of it: the place of its starter among the rows, its depth, its flow, what started
     * it, its status or its reason, the second it began in, how long it took and what it cost.
     *
     * @return list<array<int, mixed>>
     */
    private function drawn(array $chain): array
    {
        $places = array_flip(array_column($chain['rows'], 'id'));
        $began = Carbon::parse($chain['began_at']);

        return array_map(fn (array $row) => [
            $row['origin'] === null ? null : $places[$row['origin']], $row['depth'], $row['flow']['name'], $row['caller'] ?? $row['triggered_by'],
            $row['failure'] ?? $row['status'], (int) $began->diffInSeconds($row['status'] === 'refused' ? $row['at'] : $row['started_at']), $row['duration_ms'], $row['cost_usd'],
        ], $chain['rows']);
    }

    // Fails without: the chain of seven runs with its starters, depths, times and costs, under the budget of the flow that began it.
    public function test_seven_runs_of_seven_flows_are_one_chain_under_its_budget(): void
    {
        $chain = $this->chain($this->listed('flow=daily-digest'));

        $this->assertSame([
            'began_at' => '2026-12-13T10:42:56+00:00', 'runs' => 7, 'deepest' => 2, 'unended' => null, 'whole' => true, 'more' => 0,
            'spent_usd' => '0.0142', 'budget' => ['usd' => '0.50', 'flow' => ['slug' => 'order-follow-up', 'name' => 'Order follow-up'], 'default' => false], 'reached' => false,
        ], $this->whole($chain));
        $this->assertSame([
            [null, 0, 'Order follow-up', 'record:orders', 'done', 0, 2100, '0.003100'],
            [0, 1, 'Stock check', 'flow:order-follow-up', 'done', 2, 1200, '0.001200'],
            [0, 1, 'Paid order, thanks', 'flow:order-follow-up', 'done', 2, 1840, '0.002700'],
            [0, 1, 'Audit trail', 'flow:order-follow-up', 'done', 2, 900, '0.001400'],
            [1, 2, 'Supplier mail', 'record:products', 'done', 3, 3020, '0.004000'],
            [2, 2, 'Customer note', 'manual', 'done', 4, 1100, '0.001800'],
            [2, 2, 'Daily digest', 'flow:paid-order-thanks', 'done', 4, 3540, null],
        ], $this->drawn($chain));
    }

    // Fails without: the seven begun so late in their minute that the list narrowed to them shows two minutes, as it is drawn.
    public function test_the_list_of_the_seven_runs_goes_from_one_minute_into_the_next(): void
    {
        $first = $this->chain($this->listed('flow=daily-digest'))['rows'][0]['id'];
        $runs = $this->getJson("/plexus/api/runs?chain={$first}")->assertOk()->json('runs');
        $minutes = array_map(fn (array $run) => $run['flow']['slug'].' '.substr($run['started_at'], 11, 5), $runs);

        // The four rows of the drawing, the newest first.
        $this->assertSame(
            ['daily-digest 10:43', 'customer-note 10:43', 'supplier-mail 10:42', 'order-follow-up 10:42'],
            [$minutes[0], $minutes[1], $minutes[2], $minutes[6]],
        );
    }

    // Fails without: the chain over its budget, whose two last starts were refused for it, each with both sums in its words.
    public function test_a_chain_that_spent_its_budget_refused_two_runs(): void
    {
        $follow = $this->listed('flow=supplier-follow-up');
        $chain = $this->chain($follow);

        $this->assertSame(
            ['2026-12-13T10:43:55+00:00', 5, 3, '0.5021', true],
            [$chain['began_at'], $chain['runs'], $chain['deepest'], $chain['spent_usd'], $chain['reached']],
        );
        $this->assertSame([
            [null, 0, 'Order follow-up', 'record:orders', 'done', 0, 1350, '0.214000'],
            [0, 1, 'Stock check', 'flow:order-follow-up', 'done', 1, 1800, '0.188100'],
            [0, 1, 'Audit trail', 'flow:order-follow-up', 'chain_budget', 1, null, null],
            [1, 2, 'Supplier mail', 'record:products', 'done', 3, 2700, '0.100000'],
            [3, 3, 'Supplier follow-up', 'flow:supplier-mail', 'chain_budget', 6, null, null],
        ], $this->drawn($chain));

        foreach ([$follow, $this->listed('flow=audit-trail&status=refused')] as $refused) {
            $this->assertSame(['text' => self::SPENT], $this->getJson("/plexus/api/runs/{$refused}")->json('run.output'));
        }
        // Refused as it was asked for, under the minute's key; the other was refused as a worker took it, under none.
        $this->assertSame(['flow:supplier-mail:refused:chain_budget:2026-12-13T10:44', null], [Run::findOrFail($follow)->request_key, Run::findOrFail($refused)->request_key]);
    }

    // Fails without: the chain of 312 runs, of which the page of one that started 61 is given a part, one of them failed.
    public function test_a_chain_of_312_runs_is_given_in_part(): void
    {
        $restock = $this->listed('flow=restock');
        $chain = $this->chain($restock);

        $this->assertSame([
            'began_at' => '2026-12-13T02:00:00+00:00', 'runs' => 312, 'deepest' => 4, 'unended' => null, 'whole' => false, 'more' => 41,
            'spent_usd' => '1.2048', 'budget' => ['usd' => '5.00', 'flow' => ['slug' => 'nightly-import', 'name' => 'Nightly import'], 'default' => false], 'reached' => false,
        ], $this->whole($chain));
        $drawn = $this->drawn($chain);
        $this->assertCount(23, $drawn);
        $this->assertSame([
            [null, 0, 'Nightly import', 'schedule:nightly', 'done', 0, 1350, '0.000500'],
            [0, 1, 'Product sync', 'flow:nightly-import', 'done', 1, 1800, '0.004100'],
            [1, 2, 'Restock', 'record:products', 'done', 3, 2700, '0.002200'],
            [2, 3, 'Supplier mail', 'flow:restock', 'done', 6, 1350, '0.004000'],
            [2, 3, 'Supplier mail', 'flow:restock', 'done', 6, 1800, '0.004000'],
            [2, 3, 'Supplier mail', 'flow:restock', 'provider', 6, 2250, '0.000200'],
        ], array_slice($drawn, 0, 6));
        $this->assertSame([[2, 3, 'Supplier mail']], array_values(array_unique(array_map(fn (array $row) => array_slice($row, 0, 3), array_slice($drawn, 3)), SORT_REGULAR)));
    }

    // Fails without: the line of nine runs, each started by the one before it, two of them deeper than the tree indents.
    public function test_a_line_of_nine_runs_is_eight_deep_and_has_no_budget(): void
    {
        $chain = $this->chain($this->listed('flow=product-sync&triggered_by=record'));

        $this->assertSame([9, 8, null, '0.0099'], [$chain['runs'], $chain['deepest'], $chain['budget'], $chain['spent_usd']]);
        $this->assertSame(
            array_map(fn (int $depth) => [$depth === 0 ? null : $depth - 1, $depth, 'Product sync'], range(0, 8)),
            array_map(fn (array $row) => array_slice($row, 0, 3), $this->drawn($chain)),
        );
    }

    // Fails without: `product-sync` and `restock` beginning at the record `products`, each at the event that its runs tell of.
    public function test_the_flows_of_the_big_and_the_deep_chain_that_a_product_starts_begin_at_it(): void
    {
        foreach (['product-sync' => ['created', 8], 'restock' => ['updated', 10]] as $slug => [$event, $many]) {
            $flow = Flow::with('activeVersion')->where('slug', $slug)->sole();
            $trigger = Trigger::of($flow->activeVersion);
            $runs = Run::query()->with('steps')->where('flow_id', $flow->getKey())->where('triggered_by', 'record')->get();

            $this->assertSame(['record:products', [$event]], [$trigger?->caller(), $trigger?->on]);
            $this->assertCount($many, $runs);
            $this->assertSame([$event], $runs->pluck('input.event')->unique()->values()->all());
            $this->assertTrue($runs->every(fn (Run $run) => $trigger->holds($run->input)));
            $this->assertSame(['trigger.record'], $runs->pluck('steps')->filter->isNotEmpty()->map(fn ($steps) => $steps->sortBy('sequence')->first()->type)->unique()->values()->all());
        }
    }

    /** @param  list<string>  $names  as a database that orders an object's keys itself may give them */
    private function sorted(array $names): array
    {
        sort($names);

        return $names;
    }

    // Fails without: a run of a chain that could not have been stored: one older than its flow, its version or its starter, at another depth, or one that never ended.
    public function test_each_run_of_a_chain_is_one_that_could_have_been_stored(): void
    {
        $runs = Run::query()->with(['flow', 'version'])->withCount('steps')->where('started_at', '<', '2026-12-14')
            ->whereHas('flow', fn ($flow) => $flow->where('slug', '!=', 'assistant'))->orderBy('id')->get()->keyBy('id');
        $this->assertCount(333, $runs);

        $faults = [];
        foreach ($runs as $id => $run) {
            $starter = $run->origin_run_id === null ? null : $runs[$run->origin_run_id];
            $refused = $run->status === 'refused';
            $right = [
                'its flow is older' => $run->flow->created_at <= $run->askedAt() && $run->version->created_at <= $run->askedAt(),
                'its version is the active one' => $run->flow->active_version_id === $run->version_id,
                'it follows its starter' => $starter === null
                    ? [$run->origin_depth, $run->chain_run_id] === [0, null]
                    : Origin::of($starter)->columns() === ['origin_run_id' => $run->origin_run_id, 'origin_depth' => $run->origin_depth, 'chain_run_id' => $run->chain_run_id]
                        && $starter->id < $id && $starter->status !== 'refused' && $run->askedAt() >= $starter->started_at,
                'it began once its starter had ended, where an ending started it' => $run->triggered_by !== 'flow' || $run->askedAt() >= $starter->finished_at,
                'it has ended' => $run->finished_at >= $run->started_at && $run->started_at >= $run->askedAt() && ($run->duration_ms === null) === $refused,
                'its input is what such a start gives' => $this->sorted(array_keys($run->input)) === match ($run->triggered_by) {
                    'record' => ['changed', 'event', 'fields', 'key', 'record'],
                    'flow' => ['failure', 'fields', 'flow', 'run', 'status'],
                    default => [],
                },
                'its steps add up' => $refused ? $run->steps_count === 0 : $run->steps_count === 0 || (float) $run->steps()->sum('cost_usd') === (float) $run->cost_usd,
            ];
            foreach (array_keys($right, false, true) as $fault) {
                $faults[] = "Run {$id} of {$run->flow->slug}: {$fault}.";
            }
        }
        $this->assertSame([], $faults);
    }

    // Fails without: chains older than the days the Flows page counts, so that a run of theirs that failed or was refused is said beside its flow.
    public function test_the_flows_page_counts_no_run_of_a_chain_among_those_that_did_not_end_well(): void
    {
        $unwell = array_filter(array_column($this->getJson('/plexus/api/flows')->assertOk()->json('flows'), 'unattended_unwell', 'slug'));

        $this->assertEquals(['paid-order-thanks' => 1, 'paid-thanks' => 1], $unwell);
    }

    // Fails without: an order or a product of its own for each start by a saved record, so that no two chains tell of one change.
    public function test_no_two_runs_of_the_chains_were_started_by_the_same_change(): void
    {
        $changes = Run::query()->where('triggered_by', 'record')->where('started_at', '<', '2026-12-14')->get()
            ->map(fn (Run $run) => "{$run->input['record']} {$run->input['key']}")->countBy();

        $this->assertSame([], $changes->filter(fn (int $times) => $times > 1)->all());
        $this->assertSame([1, 1], [$changes['orders 4706'], $changes['orders 4707']]);
    }

    // Fails without: the output that `paid-order-thanks` ends at, which gives the three fields the digest ticks.
    public function test_the_flow_the_digest_listens_to_returns_what_it_ticks(): void
    {
        $returns = $this->getJson('/plexus/api/flows/paid-order-thanks/returns')->assertOk()->json();

        $this->assertEqualsCanonicalizing(['text', 'fixed', 'order_id', 'summary', 'category'], array_column($returns['rows'], 'path'));
        $this->assertSame([['type' => 'output', 'says' => true]], array_map(fn (array $ending) => ['type' => $ending['type'], 'says' => $ending['says']], $returns['endings']));
    }

    // Fails without: the order's number in the words of the run that another run's end started, handed on as that run returned it.
    public function test_the_paid_order_of_a_run_started_by_a_flow_is_named_in_its_words(): void
    {
        $run = Run::findOrFail($this->listed('flow=paid-order-thanks&triggered_by=flow'));
        $starter = Run::findOrFail($run->origin_run_id);

        $this->assertSame(
            ['4706', 'Thank you: order 4706 is paid.', '4706', 'Order 4706 is paid.'],
            [$starter->input['key'], $run->steps()->where('sequence', 2)->sole()->input['arguments']['text'] ?? null, $run->output['order_id'] ?? null, $run->output['summary'] ?? null],
        );
        $this->assertSame(['id' => $starter->output['id'] ?? null], $run->input['fields']);
    }

    // Fails without: what each of the three flows names: one a flow and no field, one three fields and a condition, one a flow that is gone.
    public function test_three_flows_start_at_the_end_of_a_flows_run(): void
    {
        $flows = array_column($this->getJson('/plexus/api/triggers')->assertOk()->json('flows'), 'listener', 'slug');

        $this->assertSameStored([
            'paid-thanks-digest' => ['paid-order-thanks', ['order_id', 'summary', 'category'], [['field' => 'category', 'is' => 'equals', 'value' => 'complaint']], null, false],
            'refund-note' => ['refund-desk', ['order_id', 'reason'], [], null, true],
            'supplier-follow-up' => ['supplier-mail', [], [], 'on', false],
        ], array_map(
            fn (array $listener) => array_map(fn (string $key) => $listener[$key], ['source', 'fields', 'when', 'given', 'fixed']),
            array_filter($flows, fn (array $listener) => $listener['kind'] === 'flow'),
        ));
    }

    // Fails without: the firings the digest kept, one for each run of its flow that has ended since it began to watch, with what that run returned.
    public function test_the_digest_kept_the_endings_of_its_flows_runs(): void
    {
        $watching = $this->getJson('/plexus/api/flows/paid-thanks-digest')->assertOk()->json('trigger.listener');
        $since = Carbon::parse($watching['watched_since']);
        $ended = Run::query()->where('flow_id', Flow::where('slug', 'paid-order-thanks')->sole()->getKey())
            ->whereIn('status', ['done', 'failed'])->where('finished_at', '>=', $since)->orderByDesc('id')->get();

        $this->assertSame([4, 4, false], [$watching['watched'], $watching['kept'], $watching['more']]);
        $this->assertSameStored(
            $ended->map(fn (Run $run) => ['done', (string) $run->id, ['order_id' => $run->input['key'], 'summary' => "Order {$run->input['key']} is paid.", 'category' => 'complaint']])->all(),
            array_map(fn (array $firing) => [$firing['event'], $firing['subject'], $firing['fields']], $watching['firings']),
        );
    }
}
