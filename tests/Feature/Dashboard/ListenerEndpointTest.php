<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Dashboard\TriggerModeWriting;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\OrderPaid;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\Trigger;
use PHPUnit\Framework\Attributes\DataProvider;

/** A record's or an event's trigger as the dashboard reads it and sets its mode. */
class ListenerEndpointTest extends TestCase
{
    use ListeningFlow;
    use RefreshDatabase;
    use WithoutChainMigration;

    private const MARK = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private const AGAIN = ' The trigger watches again until you turn it on.';

    private const UNTIL = ' The trigger watches until a new version is made, evaluated and turned on.';

    private const STAYS_OFF = ' The trigger is off, and can be turned on again once a new version is made and evaluated.';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        Queue::fake();
        $this->travelTo('2026-12-13 08:00:20');
    }

    /** The flow's trigger as its page reads it; null for a flow that starts elsewhere. */
    private function listener(string $slug = 'follow-up'): ?array
    {
        $trigger = $this->getJson("/plexus/api/flows/{$slug}")->assertOk()->json('trigger');
        $this->assertArrayHasKey('listener', $trigger);

        return $trigger['listener'];
    }

    /** Sends the mode with the stamp given, or with the one the page reads now. */
    private function setMode(mixed $mode, mixed $stamp = null, string $slug = 'follow-up'): TestResponse
    {
        return $this->putJson("/plexus/api/flows/{$slug}/trigger", ['mode' => $mode, 'stamp' => $stamp ?? $this->listener($slug)['stamp']]);
    }

    private function storedSettings(Flow $flow): string
    {
        return (string) DB::table('plexus_flows')->where('id', $flow->getKey())->value('settings');
    }

    /** @return array{firings: list<array<string, mixed>>, more: bool} those older than $before, or the newest */
    private function firings(?int $before = null, string $slug = 'follow-up'): array
    {
        return $this->getJson("/plexus/api/flows/{$slug}/firings".($before === null ? '' : "?before={$before}"))->assertOk()->json();
    }

    /** @return array{?string, list<string>, bool, string} what the note says, the names in it, `fixed` and the mode */
    private function noted(string $slug = 'follow-up'): array
    {
        $listener = $this->listener($slug);

        return [$listener['note']['words'] ?? null, $listener['note']['names'] ?? [], $listener['fixed'], $listener['mode']];
    }

    private function order(string $status = 'new', float $total = 129.5): Order
    {
        return Order::create(['status' => $status, 'total' => $total]);
    }

    /** @param  list<string>  $fields */
    private function registerOrders(array $fields, string $class = Order::class, ?string $version = null): void
    {
        $this->app->make(Plexus::class)->record('orders', $class, $fields, $version);
    }

    private function registerOrderPaid(?string $version): void
    {
        $this->app->make(Plexus::class)->event('order-paid', OrderPaid::class, fn () => [], $version);
    }

    /** The flow's next version, active, which starts at $trigger; never the same as an earlier one. */
    private function nextVersion(Flow $flow, array $trigger): Version
    {
        $keep = 'keep-'.$flow->versions()->count();
        $version = Version::draft($flow->fresh(), Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start'] + $trigger,
            ['id' => $keep, 'type' => 'keeps'],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => $keep]]], $this->app->make(Registry::class)));
        $version->activate();

        return $version;
    }

    /** @param  list<string>  $on */
    private function atOrders(array $on = ['created', 'updated'], string $record = 'orders'): array
    {
        return ['type' => 'trigger.record', 'config' => ['record' => $record, 'on' => $on]];
    }

    /** Rows as a trigger in trial keeps them, stored at this moment past the model. */
    private function keep(Flow $flow, int $times, string $state = 'trial'): void
    {
        Firing::query()->insert(array_fill(0, $times, [
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'kind' => 'record', 'source' => 'orders', 'event' => 'created',
            'subject' => '1', 'input' => '{"fields":{"id":1},"changed":[]}', 'state' => $state, 'created_at' => now(),
        ]));
    }

    /** @return list<int> the ids of the flow's stored firings in trial, the newest first */
    private function ids(Flow $flow): array
    {
        return Firing::query()->where('flow_id', $flow->getKey())->where('state', 'trial')->orderByDesc('id')->pluck('id')->all();
    }

    // Fails without: the key `listener` in TriggerResource::of(), null where Trigger::of() finds no trigger.
    public function test_a_flow_that_starts_elsewhere_answers_no_listener(): void
    {
        $this->flowAt(['type' => 'trigger.manual'], null, 'by-hand');
        Flow::create(['slug' => 'no-version', 'name' => 'No version']);

        $this->assertNull($this->listener('by-hand'));
        $this->assertNull($this->listener('no-version'));
        $this->assertSame(['firings' => [], 'more' => false], $this->firings(slug: 'by-hand'));
    }

    // Fails without: ListenerResource::of() and its keys, their values and their order.
    public function test_a_watching_record_trigger_answers_its_facts_its_counter_and_its_five_newest_firings(): void
    {
        $flow = $this->listening(on: ['updated', 'created'], mode: null);
        for ($orders = 0; $orders < 6; $orders++) {
            $order = $this->order();
        }
        $this->travel(5)->seconds();
        $order->update(['status' => 'paid', 'total' => 58.0]);

        $listener = $this->listener();

        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $listener['stamp']);
        $ids = $this->ids($flow);
        $created = fn (int $newest, int $id) => [
            'id' => $ids[$newest], 'at' => '2026-12-13T08:00:20+00:00', 'event' => 'created', 'subject' => (string) $id, 'changed' => [],
            'fields' => ['id' => $id, 'status' => 'new', 'total' => 129.5],
        ];
        $last = $order->getKey();
        $this->assertSameStored([
            'kind' => 'record',
            'source' => 'orders',
            'events' => ['created', 'updated'],
            'fields' => ['id', 'status', 'total'],
            'mode' => 'trial',
            'given' => null,
            'note' => null,
            'fixed' => false,
            'watched' => 7,
            'watched_since' => '2026-12-13T08:00:20+00:00',
            'firings' => [
                [
                    'id' => $ids[0], 'at' => '2026-12-13T08:00:25+00:00', 'event' => 'updated', 'subject' => (string) $last, 'changed' => ['status', 'total'],
                    'fields' => ['id' => $last, 'status' => 'paid', 'total' => 58],
                ],
                $created(1, $last), $created(2, $last - 1), $created(3, $last - 2), $created(4, $last - 3),
            ],
            'more' => true,
            'kept' => 7,
            'stamp' => $listener['stamp'],
        ], $listener);
        $this->assertSame('listener', array_key_last($this->getJson('/plexus/api/flows/follow-up')->json('trigger')));
    }

    // Fails without: `more` told by the count of this flow's kept firings in trial, and that count cut at Firing::KEPT.
    public function test_more_says_whether_an_older_firing_is_kept(): void
    {
        $other = $this->listening(mode: null, slug: 'other');
        $flow = $this->listening(mode: null);
        $this->keep($other, 3);
        $this->keep($flow, 5);
        $this->keep($flow, 3, 'pending');
        $told = fn (array $listener) => [count($listener['firings']), $listener['more'], $listener['kept']];

        $this->assertSame([5, false, 5], $told($this->listener()));

        $this->keep($flow, 1);
        $this->assertSame([5, true, 6], $told($this->listener()));

        $this->keep($flow, 96);
        $this->assertSame([5, true, 100], $told($this->listener()));
    }

    // Fails without: `events` and `fields` by the trigger's kind, and an event's firing read without `changed`.
    public function test_an_event_trigger_answers_no_fields_and_no_events(): void
    {
        $this->listeningToEvent(null);
        $order = Order::withoutEvents(fn () => $this->order());
        event(new OrderPaid($order, 12.5));

        $listener = $this->listener('paid');

        $this->assertSame(['event', 'order-paid', [], null, 'trial'], [$listener['kind'], $listener['source'], $listener['events'], $listener['fields'], $listener['mode']]);
        $this->assertCount(1, $listener['firings']);
        $firing = $listener['firings'][0];
        $this->assertSame([null, null, []], [$firing['event'], $firing['subject'], $firing['changed']]);
        $this->assertSameStored(['order' => $order->getKey(), 'total' => 12.5], $firing['fields']);
    }

    // Fails without: a firing's empty fields answered as an object.
    public function test_a_firing_with_no_fields_answers_an_empty_object(): void
    {
        $this->listeningToEvent(null);
        $this->registerOrderPaid(null);
        event(new OrderPaid(new Order, 1));

        $listener = json_decode($this->getJson('/plexus/api/flows/paid')->assertOk()->getContent())->trigger->listener;

        $this->assertEquals([new \stdClass], array_column($listener->firings, 'fields'));
    }

    // Fails without: the route of the firings inside the viewPlexus group, and its 404 for a flow that is not there.
    public function test_the_firings_are_behind_the_gate_to_view_and_of_a_flow_that_is_there(): void
    {
        $this->listening(mode: null);
        $this->getJson('/plexus/api/flows/nope/firings')->assertNotFound()->assertExactJson(['message' => 'Not found.']);

        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);

        $this->getJson('/plexus/api/flows/follow-up/firings')->assertForbidden();
    }

    // Fails without: ListenerResource::firings(): its twenty, the bound of `before`, and the one that tells `more`.
    public function test_the_firings_are_twenty_older_than_before_the_newest_first(): void
    {
        $other = $this->listening(mode: null, slug: 'other');
        $flow = $this->listening(mode: null);
        $this->keep($flow, 25);
        $this->keep($other, 2);
        $this->keep($flow, 2, 'pending');
        $this->order();
        $ids = $this->ids($flow);
        $ofIds = fn (array $answer) => [array_column($answer['firings'], 'id'), $answer['more']];

        $this->assertSame([array_slice($ids, 0, 20), true], $ofIds($this->firings()));
        $this->assertSame([array_slice($ids, 5, 20), true], $ofIds($this->firings($ids[4])));
        $this->assertSame([array_slice($ids, 6), false], $ofIds($this->firings($ids[5])));
        $this->assertSame($this->listener()['firings'], array_slice($this->firings()['firings'], 0, 5));
    }

    /** @return array<string, array{string}> */
    public static function badBounds(): array
    {
        return [
            'a word' => ['before=last'], 'nought' => ['before=0'], 'below nought' => ['before=-5'], 'a fraction' => ['before=1.5'],
            'a list' => ['before[]=5'], 'longer than an id' => ['before=12345678901234567890'],
        ];
    }

    // Fails without: `before` read as a whole number above 0 and no longer than an id can be.
    #[DataProvider('badBounds')]
    public function test_a_before_that_is_no_id_is_refused(string $query): void
    {
        $this->listening(mode: null);

        $this->getJson("/plexus/api/flows/follow-up/firings?{$query}")->assertUnprocessable()
            ->assertExactJson(['message' => 'before must be the id of a kept firing.']);
    }

    /** @return array<string, array{string}> */
    public static function settledModes(): array
    {
        return ['on' => ['on'], 'off' => ['off']];
    }

    // Fails without: the firings read only while the mode is trial.
    #[DataProvider('settledModes')]
    public function test_a_trigger_that_is_on_or_off_answers_no_firings(string $mode): void
    {
        $flow = $this->listening(mode: null);
        $this->order();
        $this->order();
        $this->giveMode($this->version, $mode);

        $listener = $this->listener();

        $this->assertSame([$mode, $mode, null, 2], [$listener['mode'], $listener['given'], $listener['note'], $listener['watched']]);
        $this->assertSame([[], false, 0], [$listener['firings'], $listener['more'], $listener['kept']]);
        $this->assertSame(['firings' => [], 'more' => false], $this->firings());
        $this->assertCount(2, $this->ids($flow));
    }

    // Fails without: the counter and its moment answered as the row holds them.
    public function test_nothing_recorded_yet_answers_zero_and_since_when(): void
    {
        $this->listening(mode: null);
        $this->travel(2)->days();

        $listener = $this->listener();

        $this->assertSame([0, '2026-12-13T08:00:20+00:00'], [$listener['watched'], $listener['watched_since']]);
        $this->assertSame([[], false, 0], [$listener['firings'], $listener['more'], $listener['kept']]);
    }

    /** @return array<string, array{\Closure(self, Flow): mixed}> */
    public static function watchesStartedAgain(): array
    {
        return [
            'Watch only was pressed' => [fn (self $test, Flow $flow) => $test->giveMode($flow->activeVersion, 'trial')],
            'a version with another trigger' => [fn (self $test, Flow $flow) => $test->nextVersion($flow, $test->atOrders(['created']))],
        ];
    }

    // Fails without: the firings asked for from the row's watched_since on, that second with them.
    #[DataProvider('watchesStartedAgain')]
    public function test_firings_of_an_earlier_watch_are_answered_nowhere(\Closure $startAgain): void
    {
        $flow = $this->listening(mode: null);
        foreach (['a', 'b', 'c'] as $status) {
            $this->order($status);
        }
        $this->travel(1)->minutes();
        $startAgain($this, $flow);
        $this->order('d');

        $listener = $this->listener();

        $this->assertSame([1, '2026-12-13T08:01:20+00:00', 1, false], [$listener['watched'], $listener['watched_since'], $listener['kept'], $listener['more']]);
        $this->assertSame(['d'], array_column(array_column($listener['firings'], 'fields'), 'status'));
        $this->assertSame(['firings' => $listener['firings'], 'more' => false], $this->firings($this->ids($flow)[0] + 1));
        $this->assertSame(['firings' => [], 'more' => false], $this->firings($this->ids($flow)[0]));
        $this->assertCount(4, $this->ids($flow));
    }

    /** @return array<string, array{?string, string}> the mode given and the one answered */
    public static function modesWhileTheFieldsDiffer(): array
    {
        return ['none given' => [null, 'trial'], 'on' => ['on', 'trial'], 'off' => ['off', 'off']];
    }

    // Fails without: the counter, its moment and the firings kept back while the source differs.
    #[DataProvider('modesWhileTheFieldsDiffer')]
    public function test_while_the_fields_differ_no_count_and_no_firing_is_answered(?string $given, string $mode): void
    {
        $flow = $this->listening(mode: $given);
        $this->registerOrders(['id', 'note', 'status', 'total']);
        $this->order();
        $this->assertCount($mode === 'trial' ? 1 : 0, $this->ids($flow));

        $listener = $this->listener();

        $this->assertSame([$mode, $given, true], [$listener['mode'], $listener['given'], $listener['fixed']]);
        $this->assertSame([null, null, [], false, 0], [$listener['watched'], $listener['watched_since'], $listener['firings'], $listener['more'], $listener['kept']]);
        $this->assertSame(['id', 'status', 'total'], $listener['fields']);
        $this->assertSame(['firings' => [], 'more' => false], $this->firings());
    }

    /** @return array<string, array{?string, string}> the mode given and how the note of a source that differs ends */
    public static function endingsWhileFixed(): array
    {
        return ['none given' => [null, self::UNTIL], 'on' => ['on', self::UNTIL], 'off' => ['off', self::STAYS_OFF]];
    }

    // Fails without: the registered fields that the version does not hold named as added, the ending told by the mode.
    #[DataProvider('endingsWhileFixed')]
    public function test_added_fields_are_named(?string $given, string $ending): void
    {
        $this->listening(mode: $given);
        $this->registerOrders(['id', 'note', 'status', 'total']);

        $this->assertSame([
            'The application now gives other fields of orders than this version was made with: note was added.'.$ending,
            ['orders', 'note'], true, $given === 'off' ? 'off' : 'trial',
        ], $this->noted());
    }

    // Fails without: the held fields that are not registered named as taken away, after the added ones.
    public function test_fields_taken_away_are_named_after_the_added_ones(): void
    {
        $this->listening(mode: 'on');

        $this->registerOrders(['id', 'status']);
        $this->assertSame([
            'The application now gives other fields of orders than this version was made with: total was taken away.'.self::UNTIL,
            ['orders', 'total'], true, 'trial',
        ], $this->noted());

        $this->registerOrders(['id', 'note', 'secret']);
        $this->assertSame([
            'The application now gives other fields of orders than this version was made with: note was added, secret was added, status was taken away and total was taken away.'.self::UNTIL,
            ['orders', 'note', 'secret', 'status', 'total'], true, 'trial',
        ], $this->noted());
    }

    /** @return array<string, array{string, ?string}> the class and the version registered now */
    public static function otherCode(): array
    {
        return ['another class' => [Flow::class, null], 'another version' => [Order::class, '2']];
    }

    // Fails without: the sentence of the application's code where no field differs.
    #[DataProvider('otherCode')]
    public function test_a_record_of_the_same_fields_and_another_class_or_version_is_said_as_code(string $class, ?string $version): void
    {
        $this->listening(mode: 'on');
        $this->registerOrders(['id', 'status', 'total'], $class, $version);

        $this->assertSame([
            "The application's code for orders is not the one this version was made with.".self::UNTIL, ['orders'], true, 'trial',
        ], $this->noted());
    }

    // Fails without: a version that holds no readable fields of its record read as one with none to name.
    public function test_a_version_that_holds_no_fields_of_its_record_names_none(): void
    {
        $this->listening(mode: null);
        DB::table('plexus_versions')->where('id', $this->version->getKey())->update(['host' => '{}']);

        $listener = $this->listener();

        $this->assertSame([[], true], [$listener['fields'], $listener['fixed']]);
        $this->assertSame("The application's code for orders is not the one this version was made with.".self::UNTIL, $listener['note']['words']);
    }

    // Fails without: the sentence of a source that is registered no longer, the same whatever the mode.
    #[DataProvider('modesWhileTheFieldsDiffer')]
    public function test_a_source_that_is_gone_is_said_to_start_nothing(?string $given, string $mode): void
    {
        $this->listening(mode: $given);
        $this->app->forgetInstance(Registry::class);

        $this->assertSame([
            'The application no longer registers orders, so nothing starts this flow.', ['orders'], true, $mode,
        ], $this->noted());
    }

    // Fails without: an event's other version said as the application's code, the ending told by the mode.
    #[DataProvider('endingsWhileFixed')]
    public function test_an_events_other_version_is_said_as_code(?string $given, string $ending): void
    {
        $this->listeningToEvent($given, '1');
        $this->registerOrderPaid('2');

        $this->assertSame([
            "The application's code for order-paid is not the one this version was made with.".$ending, ['order-paid'], true, $given === 'off' ? 'off' : 'trial',
        ], $this->noted('paid'));
    }

    /** @return array<string, array{list<string>, list<string>, string, list<string>}> events, fields, words, names */
    public static function nextTriggers(): array
    {
        return [
            'an event more' => [['created', 'updated', 'deleted'], ['id', 'status', 'total'], 'Version 2 listens to more than version 1 did: deleted was added.', ['deleted']],
            'a field more' => [['created', 'updated'], ['id', 'note', 'status', 'total'], 'Version 2 listens to more than version 1 did: note was added.', ['note']],
            'an event less' => [['created'], ['id', 'status', 'total'], 'Version 2 listens to less than version 1 did: updated was taken away.', ['updated']],
            'both' => [
                ['deleted', 'created'], ['id', 'note', 'status'],
                'Version 2 does not listen as version 1 did: deleted was added, note was added, updated was taken away and total was taken away.',
                ['deleted', 'note', 'updated', 'total'],
            ],
            'nothing but the order' => [['updated', 'created'], ['id', 'status', 'total'], "Version 2's trigger is not the one that was turned on.", []],
        ];
    }

    // Fails without: the active trigger's events and fields set beside those of the version its mode was given to.
    /**
     * @param  list<string>  $on
     * @param  list<string>  $fields
     * @param  list<string>  $names
     */
    #[DataProvider('nextTriggers')]
    public function test_a_new_version_whose_trigger_differs_says_what_changed(array $on, array $fields, string $words, array $names): void
    {
        $flow = $this->listening(mode: 'on');
        $this->registerOrders($fields);
        $this->nextVersion($flow, $this->atOrders($on));

        $this->assertSame([$words.self::AGAIN, $names, false, 'trial'], $this->noted());
        $this->assertNull($this->listener()['given']);
    }

    // Fails without: the events and the fields set beside their own kind: a field may be named as an event is.
    public function test_an_event_added_beside_a_field_of_its_name_is_named(): void
    {
        $flow = $this->listening(fields: ['deleted', 'id'], mode: 'on');
        $this->nextVersion($flow, $this->atOrders(['created', 'updated', 'deleted']));

        $this->assertSame('Version 2 listens to more than version 1 did: deleted was added.'.self::AGAIN, $this->noted()[0]);
    }

    // Fails without: another source told as such, and by no event or field of the two.
    public function test_a_new_version_of_another_source_names_both(): void
    {
        $flow = $this->listening(mode: 'on');
        $this->app->make(Plexus::class)->record('invoices', Order::class, ['id', 'note']);
        $this->nextVersion($flow, $this->atOrders(['deleted'], 'invoices'));

        $this->assertSame(['Version 2 does not listen as version 1 did: it listens to invoices, not orders.'.self::AGAIN, ['invoices', 'orders'], false, 'trial'], $this->noted());
    }

    // Fails without: a source of the same name and the other kind told by the sentence that names nothing.
    public function test_a_new_version_of_the_other_kind_under_one_name_names_nothing(): void
    {
        $flow = $this->listening(mode: 'on');
        $this->app->make(Plexus::class)->event('orders', OrderPaid::class, fn () => []);
        $this->nextVersion($flow, ['type' => 'trigger.event', 'config' => ['event' => 'orders']]);

        $this->assertSame(["Version 2's trigger is not the one that was turned on.".self::AGAIN, [], false, 'trial'], $this->noted());
    }

    /** @return array<string, array{string, string}> the mode given to another trigger, the words */
    public static function modesOfAnother(): array
    {
        return [
            'on' => ['on', "Version 1's trigger is not the one that was turned on."],
            'off' => ['off', "Version 1's trigger is not the one whose mode was set."],
            'trial' => ['trial', "Version 1's trigger is not the one whose mode was set."],
        ];
    }

    // Fails without: the sentence for a mark no earlier version has, which says "turned on" of a stored `on` alone.
    #[DataProvider('modesOfAnother')]
    public function test_a_mark_no_earlier_version_has_is_said_to_be_another_triggers(string $given, string $words): void
    {
        $flow = $this->listening(mode: null);
        $flow->update(['settings' => ['trigger' => ['listens' => self::MARK, 'mode' => $given]]]);

        $this->assertSame([$words.self::AGAIN, [], false, 'trial'], $this->noted());
    }

    // Fails without: the earlier versions read from the newest, twenty of them and no more.
    public function test_the_mark_is_looked_for_among_the_twenty_versions_before_from_the_newest(): void
    {
        $flow = $this->listening(mode: null);
        $second = $this->nextVersion($flow, $this->atOrders());
        $this->giveMode($second, 'on');
        for ($versions = 0; $versions < 20; $versions++) {
            $this->nextVersion($flow, $this->atOrders(['created']));
        }

        $this->assertSame('Version 22 listens to less than version 2 did: updated was taken away.'.self::AGAIN, $this->noted()[0]);

        $this->nextVersion($flow, $this->atOrders(['created']));
        $this->assertSame("Version 23's trigger is not the one that was turned on.".self::AGAIN, $this->noted()[0]);
    }

    // Fails without: the stamp made of the stored mode, the active version and the trigger's mark.
    public function test_the_stamp_moves_with_the_mode_and_the_version_and_with_no_other_setting(): void
    {
        $flow = $this->listening(mode: null);
        $stamps = [$this->listener()['stamp']];

        $flow->update(['settings' => ['time_limit' => 60]]);
        $this->assertSame($stamps[0], $this->listener()['stamp']);

        $this->giveMode($this->version, 'on');
        $stamps[] = $this->listener()['stamp'];
        // The same trigger, so the mode and the mark stand.
        $this->nextVersion($flow, $this->atOrders());
        $stamps[] = $this->listener()['stamp'];

        $this->assertCount(3, array_unique($stamps));
    }

    /** @return array<string, array{\Closure(): mixed}> */
    public static function rowsWithNothingToCountFrom(): array
    {
        return [
            'no row' => [fn () => Listener::query()->delete()],
            'no moment' => [fn () => Listener::query()->update(['watched' => 0, 'watched_since' => null])],
        ];
    }

    // Fails without: a row that is not there, or holds no moment, read as a watch that has recorded nothing.
    #[DataProvider('rowsWithNothingToCountFrom')]
    public function test_a_flow_with_no_moment_to_count_from_answers_no_firing(\Closure $change): void
    {
        $flow = $this->listening(mode: null);
        $this->keep($flow, 2);
        $change();

        $listener = $this->listener();

        $this->assertSame([0, null, [], false, 0], [$listener['watched'], $listener['watched_since'], $listener['firings'], $listener['more'], $listener['kept']]);
    }

    // Fails without: null answered where Trigger::of() cannot read the trigger.
    public function test_a_version_whose_trigger_cannot_be_read_answers_no_listener(): void
    {
        $this->listening(mode: null);
        $graph = ['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger.record', 'config' => ['record' => 7]]], 'edges' => []];
        DB::table('plexus_versions')->where('id', $this->version->getKey())->update(['graph' => json_encode($graph)]);

        $this->assertNull($this->listener());
    }

    // Fails without: Listener::migrated() asked before the row is read.
    public function test_without_the_migration_the_page_answers_no_listener(): void
    {
        $this->app->make(Registry::class)->record('orders', Order::class, ['id']);

        [$trigger, $firings] = $this->withoutChainMigration(function () {
            $flow = Flow::create(['slug' => 'follow-up', 'name' => 'Follow up']);
            $version = Version::draft($flow, Graph::fromArray(['schema' => 1, 'nodes' => [
                ['id' => 'start'] + $this->atOrders(), ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'Hi']],
            ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']]], $this->app->make(Registry::class)));
            // By its id alone: activate() refuses such a version here.
            $flow->update(['active_version_id' => $version->getKey()]);

            return [$this->getJson('/plexus/api/flows/follow-up')->assertOk()->json('trigger'), $this->firings()];
        });

        $this->assertSame(['trigger.record', null, ['firings' => [], 'more' => false]], [$trigger['kind'], $trigger['listener'], $firings]);
    }

    // Fails without: Trigger::of() asked before Listener::migrated() and before the row is read.
    public function test_the_read_costs_a_flow_that_starts_elsewhere_no_statement_more(): void
    {
        $this->flowAt(['type' => 'trigger.manual'], null, 'by-hand');
        $asked = 0;
        $this->app->bind(Listener::MIGRATED, function () use (&$asked) {
            $asked++;

            return true;
        });
        $flow = Flow::bySlug('by-hand');
        $sent = [];
        DB::listen(function (QueryExecuted $query) use (&$sent) {
            $sent[] = preg_match('/plexus_\w+/', $query->sql, $table) === 1 ? $table[0] : $query->sql;
        });

        $this->assertNull($this->app->make(TriggerResource::class)->of($flow)['listener']);

        $this->assertSame([['plexus_versions', 'plexus_hook_tokens'], 0], [$sent, $asked]);
    }

    // Fails without: the sentence of a queue that plays in the request for each of the two kinds.
    public function test_the_queue_sentence_is_given_for_both_kinds_on_a_sync_queue(): void
    {
        $this->listening(mode: null);
        $this->listeningToEvent(null);
        $queue = fn (string $slug) => $this->getJson("/plexus/api/flows/{$slug}")->assertOk()->json('trigger.queue');
        $this->assertSame([null, null], [$queue('follow-up'), $queue('paid')]);

        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);

        $sentence = 'The trigger cannot start a run on this host: its queue would play the run inside the request that raised the event.';
        $this->assertSame([$sentence, $sentence], [$queue('follow-up'), $queue('paid')]);
    }

    // Fails without: the two kinds among the words of what starts a flow.
    public function test_tokens_asleep_under_a_record_trigger_are_said_to_be_started_by_a_records_event(): void
    {
        $tokens = $this->app->make(Tokens::class);
        $tokens->make($this->listening(mode: null), 'github', 'tests');
        $tokens->make($this->listeningToEvent(null), 'github', 'tests');
        $asleep = fn (string $slug) => $this->getJson("/plexus/api/flows/{$slug}")->assertOk()->json('trigger.asleep');
        $says = fn (string $by) => ["This flow holds 1 token, and its address answers nobody: its active version, 1, is started by {$by}, not by a webhook."];

        $this->assertSame([$says("a record's event"), $says('an event')], [$asleep('follow-up'), $asleep('paid')]);
    }

    // Fails without: a read of the trigger that sends selects alone.
    public function test_reading_a_watching_trigger_writes_nothing(): void
    {
        $flow = $this->listening(mode: 'on');
        $this->nextVersion($flow, $this->atOrders(['created']));
        $this->order();
        $sent = [];
        DB::listen(function (QueryExecuted $query) use (&$sent) {
            $sent[] = $query->sql;
        });

        $this->assertSame(1, $this->listener()['watched']);
        $this->assertCount(1, $this->firings()['firings']);

        $this->assertNotEmpty(array_filter($sent, fn (string $sql) => str_contains($sql, 'plexus_listeners')));
        $this->assertSame([], array_values(array_filter($sent, fn (string $sql) => preg_match('/^\s*select\b/i', $sql) !== 1)));
    }

    // Fails without: the route of the write behind triggerPlexus, inside the viewPlexus group.
    public function test_one_who_may_only_view_sets_no_mode(): void
    {
        $flow = $this->listening(mode: 'off');
        $before = $this->storedSettings($flow);
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => false);

        $this->setMode('on')->assertForbidden();

        $this->assertSame($before, $this->storedSettings($flow));
    }

    // Fails without: TriggerModeWriting::save(), the route's plexus.credits, and the stamp of the row as stored.
    public function test_each_mode_is_saved_read_back_and_credited(): void
    {
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        $flow = $this->listening(mode: null);
        $flow->update(['settings' => ['time_limit' => 30]]);

        foreach (['on', 'off', 'trial'] as $mode) {
            $answer = $this->setMode($mode)->assertOk();

            $listener = $this->listener();
            $this->assertSame([$mode, $mode], [$listener['mode'], $listener['given']]);
            $this->assertSame(['saved' => true, 'mode' => $mode, 'stamp' => $listener['stamp']], $answer->json());
            $change = $flow->settingsChanges()->first();
            $this->assertSame(['dashboard', 'ada@example.com'], [$change->via, $change->actor]);
            $this->assertSameStored(['time_limit' => 30, 'trigger' => ['listens' => Trigger::of($this->version)->mark(), 'mode' => $mode]], $change->after);
        }
    }

    // Fails without: the stamp sent compared with the one of the row and of the version active at the save.
    public function test_a_stamp_the_mode_or_the_version_has_moved_from_is_refused(): void
    {
        $flow = $this->listening(mode: null);
        $stamp = $this->listener()['stamp'];
        $stale = fn () => $this->setMode('off', $stamp)->assertStatus(409)
            ->assertExactJson(['message' => 'The trigger of this flow has been changed since the page read it: read it again.']);

        $this->giveMode($this->version, 'on');
        $stale();

        $stamp = $this->listener()['stamp'];
        $this->nextVersion($flow, $this->atOrders());
        $stale();

        $this->assertSame('on', $this->listener()['mode']);
    }

    // Fails without: the flow's row read again inside the save's transaction.
    public function test_a_save_keeps_a_setting_stored_after_the_flow_was_read(): void
    {
        $flow = $this->listening(mode: null);
        $read = Flow::bySlug('follow-up');
        $flow->update(['settings' => ['time_limit' => 60]]);

        [$status] = $this->app->make(TriggerModeWriting::class)->save($read, 'on', $this->listener()['stamp']);

        $this->assertSame([200, 60, 'on'], [$status, $flow->fresh()->setting('time_limit'), $flow->fresh()->setting('trigger.mode')]);
    }

    // Fails without: NONE answered ahead of the stamp's comparison for a flow whose active version has no such trigger.
    public function test_a_flow_that_starts_elsewhere_takes_no_mode(): void
    {
        $this->flowAt(['type' => 'trigger.manual'], null, 'by-hand');
        Flow::create(['slug' => 'no-version', 'name' => 'No version']);

        foreach (['by-hand', 'no-version'] as $slug) {
            $this->setMode('on', self::MARK, $slug)->assertStatus(409)
                ->assertExactJson(['message' => "This flow's active version does not start at a record or an event."]);
        }
    }

    // Fails without: Mode::whyNot() asked before the mode is set; off and trial are not refused.
    public function test_while_the_fields_differ_on_is_refused_and_off_and_trial_are_saved(): void
    {
        $this->listening(mode: 'on');
        $this->registerOrders(['id', 'status']);

        $this->setMode('on')->assertUnprocessable()->assertExactJson(['message' => Mode::FIXED]);
        $this->assertSame('on', $this->listener()['given']);

        $this->setMode('off')->assertOk()->assertJson(['mode' => 'off']);
        $this->assertSame('off', $this->listener()['mode']);
        $this->setMode('trial')->assertOk();
        $this->assertSame('trial', $this->listener()['mode']);
    }

    /** @return array<string, array{array<string, mixed>, array<string, list<string>>}> the body and its problems */
    public static function malformedBodies(): array
    {
        $mode = ['mode' => ['mode must be on, off or trial']];
        $stamp = ['stamp' => ['stamp must be the stamp the page read']];

        return [
            'no such mode' => [['mode' => 'ON', 'stamp' => self::MARK], $mode],
            'a mode that is no text' => [['mode' => true, 'stamp' => self::MARK], $mode],
            'a short stamp' => [['mode' => 'on', 'stamp' => 'abc'], $stamp],
            'a stamp that is no text' => [['mode' => 'on', 'stamp' => [self::MARK]], $stamp],
            'neither' => [['mode' => null], $mode + $stamp],
        ];
    }

    // Fails without: the mode and the stamp checked before anything is asked of the row.
    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, list<string>>  $problems
     */
    #[DataProvider('malformedBodies')]
    public function test_a_malformed_mode_or_stamp_is_named(array $body, array $problems): void
    {
        $flow = $this->listening(mode: 'off');
        $before = $this->storedSettings($flow);

        $this->putJson('/plexus/api/flows/follow-up/trigger', $body)->assertUnprocessable()->assertExactJson(['problems' => $problems]);

        $this->assertSame($before, $this->storedSettings($flow));
    }

    // Fails without: the refusal of the application's own check caught and its sentences answered.
    public function test_a_check_of_the_application_that_refuses_says_why(): void
    {
        $this->listening(mode: 'off');
        $this->app->make(Plexus::class)->settingsCheck(fn () => ['No trigger may be on here.']);

        $this->setMode('on')->assertUnprocessable()
            ->assertExactJson(['message' => 'The application refused this mode.', 'problems' => ['application' => ['No trigger may be on here.']]]);

        $this->assertSame('off', $this->listener()['mode']);
    }

    // Fails without: a fault of another setting, stored past the check, caught and its sentences answered.
    public function test_a_fault_of_another_setting_is_said_and_nothing_is_saved(): void
    {
        $flow = $this->listening(mode: null);
        DB::table('plexus_flows')->where('id', $flow->getKey())->update(['settings' => '{"time_limit":0}']);

        $this->setMode('on')->assertUnprocessable()->assertExactJson([
            'message' => "The flow's other settings have problems, so the mode cannot be set: set them right with php artisan plexus:settings.",
            'problems' => ['settings' => ['settings.time_limit must be an integer from 1 to 600']],
        ]);

        $this->assertSame('trial', $this->listener()['mode']);
    }

    // Fails without: the flow looked for and the body read as JSON before the save.
    public function test_the_write_needs_a_flow_that_is_there_and_a_json_body(): void
    {
        $this->listening(mode: null);

        $this->setMode('on', self::MARK, 'nope')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->put('/plexus/api/flows/follow-up/trigger', ['mode' => 'on'])->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
    }

    // Fails without: the migration asked for ahead of the save's transaction, which PostgreSQL would abort at a fault.
    public function test_the_migration_is_asked_for_before_the_saves_transaction(): void
    {
        $flow = $this->listening(mode: 'on');
        $stamp = $this->listener()['stamp'];
        $outside = DB::connection()->transactionLevel();
        $levels = [];
        $this->app->forgetInstance(Listener::MIGRATED);
        $this->app->scoped(Listener::MIGRATED, function () use (&$levels) {
            $levels[] = DB::connection()->transactionLevel();

            return true;
        });

        $this->app->make(TriggerModeWriting::class)->save($flow, 'trial', $stamp);

        $this->assertSame([$outside], $levels);
    }

    // Fails without: `trigger_on` in a version's summary, by Mode::comesOn()
    public function test_a_flows_versions_say_which_would_turn_its_trigger_on(): void
    {
        $flow = $this->listening();
        $this->nextVersion($flow, $this->atOrders(['deleted']));

        $versions = $this->getJson('/plexus/api/flows/follow-up/versions')->assertOk()->json('versions');

        $this->assertEquals([1 => true, 2 => false], array_column($versions, 'trigger_on', 'number'));
    }

    // Fails without: the active version read once for a flow by comesOn(), however many of its versions ask
    public function test_the_list_of_versions_sends_no_statement_more_for_a_version_that_would_turn_the_trigger_on(): void
    {
        $flow = $this->listening();
        $this->nextVersion($flow, $this->atOrders(['deleted']));
        $sent = function (int $on): int {
            $count = 0;
            $counting = true;
            DB::listen(function () use (&$count, &$counting) {
                $count += (int) $counting;
            });
            $versions = $this->getJson('/plexus/api/flows/follow-up/versions')->assertOk()->json('versions');
            $counting = false;
            $this->assertCount($on, array_filter(array_column($versions, 'trigger_on')));

            return $count;
        };
        $one = $sent(1);

        foreach (['a', 'b'] as $end) {
            Version::draft($flow->fresh(), Graph::fromArray(['schema' => 1, 'nodes' => [
                ['id' => 'start'] + $this->atOrders(), ['id' => $end, 'type' => 'keeps'],
            ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => $end]]], $this->app->make(Registry::class)));
        }

        $this->assertSame($one, $sent(3));
    }
}
