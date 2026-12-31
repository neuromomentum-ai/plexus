<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Pending;
use NeuroMomentum\Plexus\Triggers\Trigger;
use Workbench\App\DemoOrder;
use Workbench\App\DemoOrderPaid;
use Workbench\App\DemoProduct;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/** The demo's flows that start at a record, at an event and at a mail: what listener.spec.ts, listener-setting.spec.ts and triggers-page.spec.ts of resources/dashboard/e2e stand on. */
class DemoListenersTest extends TestCase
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
        // The demo's times are counted from now, so now stands still.
        $this->freezeSecond();
        $this->seed(DemoSeeder::class);
        // The served demo plays its runs on a worker's queue; Testbench's own plays them where they are asked for.
        config(['plexus.queue.connection' => 'database']);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    // Fails without: the flow of a record's trigger in trial, its counter and the hundred firings it kept, all of the watch under way.
    public function test_the_flow_at_a_record_watches_with_its_count_and_a_hundred_kept(): void
    {
        $trigger = $this->getJson('/plexus/api/flows/order-follow-up')->assertOk()->json('trigger');

        $this->assertNull($trigger['queue']);
        $this->assertSame(
            ['record', 'orders', ['created', 'updated'], ['id', 'status', 'total'], 'trial', null, null, false, 4012, '2026-12-09T14:20:00+00:00', true, 100],
            array_map(fn (string $key) => $trigger['listener'][$key], ['kind', 'source', 'events', 'fields', 'mode', 'given', 'note', 'fixed', 'watched', 'watched_since', 'more', 'kept']),
        );
        $this->assertSameStored(
            [
                ['2026-12-13T10:42:31+00:00', 'updated', '4713', ['total'], ['id' => 4713, 'status' => 'new', 'total' => 58]],
                ['2026-12-13T10:42:19+00:00', 'created', '4713', [], ['id' => 4713, 'status' => 'new', 'total' => 0]],
                ['2026-12-13T10:42:07+00:00', 'updated', '4711', ['status'], ['id' => 4711, 'status' => 'paid', 'total' => 129.5]],
                ['2026-12-13T10:41:55+00:00', 'created', '4712', [], ['id' => 4712, 'status' => 'new', 'total' => 42]],
                ['2026-12-13T10:40:12+00:00', 'updated', '4698', ['status', 'total'], ['id' => 4698, 'status' => 'refunded', 'total' => 0]],
            ],
            array_map(fn (array $firing) => [$firing['at'], $firing['event'], $firing['subject'], $firing['changed'], $firing['fields']], $trigger['listener']['firings']),
        );
    }

    /** @return Collection<int, Firing> what `order-follow-up` has kept, the oldest first */
    private function kept(): Collection
    {
        return Firing::query()->whereRelation('flow', 'slug', 'order-follow-up')->where('state', Firing::TRIAL)->orderBy('id')->get();
    }

    // Fails without: the older firings kept in the order they happened, each field in `changed` one the order had another value of before.
    public function test_each_firing_kept_is_a_thing_that_could_have_happened_to_its_order(): void
    {
        $orders = $expected = $kept = [];
        foreach ($this->kept() as $firing) {
            $fields = $firing->input['fields'];
            $before = $orders[$firing->subject] ?? null;
            $expected[] = $before === null
                ? [$firing->subject, 'created', []]
                : [$firing->subject, 'updated', array_values(array_filter(['id', 'status', 'total'], fn (string $field) => $fields[$field] !== $before[$field]))];
            $kept[] = [(string) $fields['id'], $firing->event, $firing->input['changed']];
            $orders[$firing->subject] = $fields;
        }

        $this->assertSame($expected, $kept);
        $this->assertNotContains(['updated', []], array_map(fn (array $one) => [$one[1], $one[2]], $kept));
    }

    // Fails without: the flow and its version dated before the watch that its activation began, and the older firings within it.
    public function test_the_flow_and_its_version_are_older_than_the_watch_and_the_watch_than_what_it_kept(): void
    {
        $flow = Flow::where('slug', 'order-follow-up')->sole();
        $since = Listener::where('flow_id', $flow->getKey())->sole()->watched_since;
        $dates = array_map(fn (mixed $date) => $date->toDateTimeString(), [
            $flow->created_at, $flow->activeVersion->created_at, $flow->updated_at, $flow->activeVersion->updated_at, $since,
            ...$this->kept()->map(fn (Firing $firing) => $firing->created_at),
        ]);

        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates);
        $this->assertLessThan($since->toDateTimeString(), $flow->activeVersion->created_at->toDateTimeString());
    }

    // Fails without: the flow of an event's trigger that is on, its two done runs and the one the chain's bound refused.
    public function test_the_flow_at_an_event_is_on_and_has_two_done_runs_and_one_refused(): void
    {
        $listener = $this->getJson('/plexus/api/flows/paid-thanks')->assertOk()->json('trigger.listener');
        $runs = $this->getJson('/plexus/api/runs?triggered_by=event')->assertOk()->json('runs');

        $this->assertSame(['event', 'order-paid', 'on', 'on', false], [$listener['kind'], $listener['source'], $listener['mode'], $listener['given'], $listener['fixed']]);
        $this->assertSame(
            [['paid-thanks', 'refused', 'chain'], ['paid-thanks', 'done', null], ['paid-thanks', 'done', null]],
            array_map(fn (array $run) => [$run['flow']['slug'], $run['status'], $run['failure']], $runs),
        );
        $this->assertSame(
            'A chain of runs may be 5 deep here, and this run would be at depth 6. The bound is plexus.chain.max_depth.',
            $this->getJson("/plexus/api/runs/{$runs[0]['id']}")->assertOk()->json('run.output.text'),
        );
    }

    // Fails without: the refused run stored as Firings::ask() stores one, started by a run of the demo that is itself at the bound, in a chain an earlier one began.
    public function test_the_refused_run_is_stored_as_a_firing_stores_it(): void
    {
        [$first, $deepest, $refused] = Run::query()->where('triggered_by', 'event')->orderBy('id')->get()->all();

        $this->assertSame(
            [[5, $first->getKey()], ['event:order-paid', "event:order-paid:refused:chain:{$refused->queued_at->utc()->format('Y-m-d\TH:i')}", $deepest->getKey(), 6, $first->getKey()]],
            [[$deepest->origin_depth, $deepest->chain_run_id], [$refused->caller, $refused->request_key, $refused->origin_run_id, $refused->origin_depth, $refused->chain_run_id]],
        );
    }

    // Fails without: the flow whose trigger has conditions and a window, on, its runs, the last of which cost money, and its two firings an hour from their time, which is kept in UTC.
    public function test_the_flow_with_conditions_and_a_window_has_four_done_runs_one_refused_and_two_firings_that_wait(): void
    {
        $listener = $this->getJson('/plexus/api/flows/paid-order-thanks')->assertOk()->json('trigger.listener');
        $runs = $this->getJson('/plexus/api/runs?flow=paid-order-thanks&triggered_by=record')->assertOk()->json('runs');

        $this->assertSameStored(
            ['orders', ['created', 'updated'], 'on', [['field' => 'status', 'is' => 'changed', 'value' => null], ['field' => 'status', 'is' => 'equals', 'value' => 'paid']], ['seconds' => 30, 'subject' => true], 2],
            array_map(fn (string $key) => $listener[$key], ['source', 'events', 'mode', 'when', 'coalesce', 'pending']),
        );
        $this->assertSame(
            [['done', null], ['refused', 'rate'], ['done', null], ['done', null], ['done', null]],
            array_map(fn (array $run) => [$run['status'], $run['failure']], $runs),
        );

        $this->assertSame(0, $this->app->make(Pending::class)->sweep()['started']);
        $flow = Flow::where('slug', 'paid-order-thanks')->sole();
        $trigger = Trigger::of($flow->activeVersion);
        $waiting = Firing::query()->where('state', Firing::PENDING)->orderBy('id')->get();
        $this->assertCount(2, $waiting);
        foreach ($waiting as $firing) {
            $this->assertSame(Pending::key($flow, $firing->subject), $firing->pending_key);
            $this->assertTrue($trigger->holds($firing->input));
            $this->assertSame(now('UTC')->addHour()->toDateTimeString(), $firing->getRawOriginal('due_at'));
        }
    }

    // Fails without: the eleven flows of the Triggers page: two off, and the runs of each within the day, the last of one with a cost.
    public function test_the_triggers_page_lists_eleven_flows_with_their_last_runs_and_their_day(): void
    {
        $read = $this->getJson('/plexus/api/triggers')->assertOk()->json();

        $this->assertNull($read['queue']);
        $this->assertSame([
            ['order-archive', ['deleted'], 'off', null, ['started' => 0, 'refused' => 0]],
            ['order-follow-up', ['created', 'updated'], 'trial', ['done', null, '0.214000'], ['started' => 0, 'refused' => 0]],
            ['paid-order-thanks', ['created', 'updated'], 'on', ['done', null, '0.003000'], ['started' => 4, 'refused' => 1]],
            ['paid-thanks-digest', ['done', 'failed'], 'trial', null, ['started' => 0, 'refused' => 0]],
            ['paid-thanks', [], 'on', ['refused', 'chain', null], ['started' => 2, 'refused' => 1]],
            ['product-sync', ['created'], 'on', ['done', null, '0.001100'], ['started' => 0, 'refused' => 0]],
            ['refund-note', ['done'], 'trial', null, ['started' => 0, 'refused' => 0]],
            ['restock', ['updated'], 'on', ['done', null, '0.002200'], ['started' => 0, 'refused' => 0]],
            ['supplier-follow-up', ['done'], 'on', ['refused', 'chain_budget', null], ['started' => 0, 'refused' => 0]],
            ['support-mail', [], 'trial', null, ['started' => 0, 'refused' => 0]],
            ['thanks-note', [], 'off', null, ['started' => 0, 'refused' => 0]],
        ], array_map(fn (array $flow) => [
            $flow['slug'], $flow['listener']['events'], $flow['listener']['mode'],
            $flow['last'] === null ? null : [$flow['last']['status'], $flow['last']['failure'], $flow['last']['cost_usd']], $flow['day'],
        ], $read['flows']));
    }

    // Fails without: the demo's mailbox, the flow that listens to it, and the mail handed over while it watched.
    public function test_the_demo_has_a_mail_trigger_with_a_kept_mail(): void
    {
        $listener = $this->getJson('/plexus/api/flows/support-mail')->assertOk()->json('trigger.listener');
        $starts = $this->getJson('/plexus/api/flows/support-mail/starts')->assertOk()->json('starts');

        $this->assertSame(['mail', 'support', 'trial', 1], [$listener['kind'], $listener['source'], $listener['mode'], $listener['kept']]);
        $this->assertSame(['Invoice 1042 is wrong'], array_column(array_column(array_column($starts, 'input'), 'fields'), 'subject'));
    }

    // Fails without: a refusal for the rate stored as Firings::ask() stores one.
    public function test_the_run_refused_for_the_rate_is_stored_as_a_firing_stores_it(): void
    {
        $refused = Run::query()->where('triggered_by', 'record')->where('status', 'refused')->sole();

        $this->assertSame(['record:orders', "record:orders:refused:rate:{$refused->queued_at->utc()->format('Y-m-d\TH:i')}"], [$refused->caller, $refused->request_key]);
    }

    // Fails without: the outside agents' calls stored before the runs listed first: the first run of the
    // list, which other browser tests make into theirs, would be another.
    public function test_the_runs_listed_first_are_those_they_were(): void
    {
        $first = Run::query()->with('flow')->orderByDesc('id')->limit(11)->get()->map(fn (Run $run) => $run->flow->slug)->all();

        $this->assertSame(['fenced', 'newsletter', 'supplier-digest', 'weekly-report', 'weekly-report', 'weekly-report', 'morning-news', 'morning-news', 'tenders', 'tenders', 'tenders'], $first);
    }

    // Fails without: the demo's records and event registered by its provider under the names its flows listen to.
    public function test_the_sources_are_the_demos_own_classes(): void
    {
        $registry = $this->app->make(Registry::class);

        $this->assertSame([DemoOrder::class, DemoProduct::class], [$registry->recordSource('orders')->class, $registry->recordSource('products')?->class]);
        $this->assertSame(['order' => 4711, 'total' => 129.5], ($registry->eventsOf(DemoOrderPaid::class)[0]->fields)(new DemoOrderPaid(4711, 129.5)));
    }
}
