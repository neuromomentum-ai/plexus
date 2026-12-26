<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Exceptions\CannotActivate;
use NeuroMomentum\Plexus\Graph\Graph;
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
use NeuroMomentum\Plexus\Triggers\Listeners;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\NamedFlows;
use NeuroMomentum\Plexus\Triggers\Trigger;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** What a version listens to, the mark of it, and the one row a flow that its active version keeps. */
class ListenersTest extends TestCase
{
    use ListeningFlow;
    use RefreshDatabase;
    use WithoutChainMigration;

    private const ORDERS = Order::class.'|id,total';

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    /** @param  list<string>  $fields */
    private function registerOrders(array $fields = ['id', 'total'], ?string $version = null, string $name = 'orders'): void
    {
        $this->registry()->record($name, Order::class, $fields, $version);
    }

    private function registerOrderPaid(?string $version = null): void
    {
        $this->registry()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total], $version);
    }

    /**
     * @param  list<string>  $on
     * @return array<string, mixed>
     */
    private function atRecord(array $on = ['created', 'updated'], string $record = 'orders'): array
    {
        return ['type' => 'trigger.record', 'config' => ['record' => $record, 'on' => $on]];
    }

    /** @return array<string, mixed> */
    private function atEvent(): array
    {
        return ['type' => 'trigger.event', 'config' => ['event' => 'order-paid']];
    }

    /** @return array<string, mixed> */
    private function atFlow(array $config = []): array
    {
        return ['type' => 'trigger.flow', 'config' => $config + ['flow' => 'first', 'on' => ['done']]];
    }

    private function theFlow(string $slug = 'follow-up'): Flow
    {
        return Flow::query()->firstOrCreate(['slug' => $slug], ['name' => 'Follow up']);
    }

    /** A version of the flow that starts at $trigger and then writes $text. */
    private function draft(array $trigger, string $text = 'Hi', ?Flow $flow = null): Version
    {
        return Version::draft($flow ?? $this->theFlow(), Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start'] + $trigger,
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => $text]],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']]], $this->registry()));
    }

    /** A version as a row would hold it, whatever draft() would say of it. */
    private function stored(mixed $graph, mixed $host = ['record:orders' => self::ORDERS]): Version
    {
        return (new Version)->setRawAttributes(['graph' => json_encode($graph), 'host' => json_encode($host)], true);
    }

    // Fails without: Trigger::of() reading the node's config, and held from the version's components.
    public function test_a_trigger_is_read_from_a_version(): void
    {
        $this->registerOrders();
        $this->registerOrderPaid();

        $record = Trigger::of($this->draft($this->atRecord())->fresh());
        $event = Trigger::of($this->draft($this->atEvent())->fresh());
        $this->registerOrderPaid('2');
        $declared = Trigger::of($this->draft($this->atEvent())->fresh());

        $this->assertSame(['record', 'orders', ['created', 'updated'], self::ORDERS, 'record:orders'], [$record->kind, $record->source, $record->on, $record->held, $record->caller()]);
        $this->assertEquals(['record' => 'orders', 'on' => ['created', 'updated']], $record->config);
        $this->assertSame(['event', 'order-paid', [], null, 'event:order-paid'], [$event->kind, $event->source, $event->on, $event->held, $event->caller()]);
        $this->assertSame(['event' => 'order-paid'], $event->config);
        $this->assertSame('2', $declared->held);
    }

    /** @return array<string, array{string}> */
    public static function otherTriggers(): array
    {
        return ['manual' => ['trigger.manual'], 'chat' => ['trigger.chat'], 'schedule' => ['trigger.schedule'], 'webhook' => ['trigger.webhook']];
    }

    // Fails without: Trigger::of() answering null for a type that KINDS does not name.
    #[DataProvider('otherTriggers')]
    public function test_a_version_that_starts_elsewhere_has_none(string $type): void
    {
        $this->assertNull(Trigger::of($this->draft(['type' => $type])->fresh()));
    }

    /** @return array<string, array{mixed}> */
    public static function unreadableGraphs(): array
    {
        $record = ['id' => 'start', 'type' => 'trigger.record', 'config' => ['record' => 'orders', 'on' => ['created']]];
        $of = fn (mixed ...$nodes) => [['schema' => 1, 'nodes' => $nodes, 'edges' => []]];
        $with = fn (mixed $config) => $of(['config' => $config] + $record);

        return [
            'null' => [null],
            'a number' => [5],
            'a string' => ['trigger.record'],
            'no nodes' => [['schema' => 1]],
            'nodes that are a string' => [['nodes' => 'trigger.record']],
            'no node' => $of(),
            'a node that is a string' => $of('trigger.record'),
            'a type that is a list' => $of(['type' => ['trigger.record']] + $record),
            'two triggers' => $of($record, ['id' => 'other'] + $record),
            'another trigger beside it' => $of(['id' => 'other', 'type' => 'trigger.manual'], $record),
            'no config' => $of(['id' => 'start', 'type' => 'trigger.record']),
            'a config that is a string' => $with('record'),
            'a config that is a list' => $with(['orders', ['created']]),
            'no source' => $with(['on' => ['created']]),
            'an empty source' => $with(['record' => '', 'on' => ['created']]),
            'a source that is a list' => $with(['record' => ['orders'], 'on' => ['created']]),
            'no on' => $with(['record' => 'orders']),
            'an on that is a string' => $with(['record' => 'orders', 'on' => 'created']),
            'an on that is an object' => $with(['record' => 'orders', 'on' => ['first' => 'created']]),
            'an empty on' => $with(['record' => 'orders', 'on' => []]),
            'an on that lists a number' => $with(['record' => 'orders', 'on' => ['created', 3]]),
            'an event that is a number' => $of(['id' => 'start', 'type' => 'trigger.event', 'config' => ['event' => 3]]),
        ];
    }

    // Fails without: each check Trigger::of() makes of the node's config, and startsAt() reading any stored graph.
    #[DataProvider('unreadableGraphs')]
    public function test_a_stored_graph_that_cannot_be_read_has_no_trigger(mixed $graph): void
    {
        $this->assertNull(Trigger::of($this->stored($graph)));
    }

    /** @return array<string, array{mixed}> */
    public static function componentsWithoutTheSource(): array
    {
        return ['null' => [null], 'a string' => ['record:orders'], 'none' => [[]], 'a version that is a number' => [['record:orders' => 5]]];
    }

    // Fails without: held being null where the version's components hold no string for the source.
    #[DataProvider('componentsWithoutTheSource')]
    public function test_a_trigger_whose_source_is_not_among_the_components_holds_none(mixed $host): void
    {
        $this->registerOrders();

        $trigger = Trigger::of($this->stored(['nodes' => [['id' => 'start'] + $this->atRecord()]], $host));

        $this->assertNull($trigger->held);
        $this->assertTrue($trigger->differs($this->registry()));
    }

    // Fails without: the catch around the components in Trigger::of(), where a host refuses a column that was not read.
    public function test_a_version_read_without_its_columns_has_no_trigger(): void
    {
        $this->registerOrders();
        $id = $this->draft($this->atRecord())->getKey();
        Model::preventAccessingMissingAttributes();

        try {
            $this->assertNull(Trigger::of(Version::query()->findOrFail($id, ['id'])));
            $this->assertNull(Trigger::of(Version::query()->findOrFail($id, ['id', 'graph'])));
        } finally {
            Model::preventAccessingMissingAttributes(false);
        }
    }

    // Fails without: the node's whole config and the version held in Trigger::mark(), and nothing else of the version.
    public function test_the_mark_is_the_same_for_the_same_trigger_and_other_for_any_difference(): void
    {
        $this->registerOrders();
        $this->registerOrders(name: 'returns');
        $this->registerOrderPaid();
        $mark = fn (array $trigger, string $text = 'Hi') => Trigger::of($this->draft($trigger, $text)->fresh())->mark();

        $first = $mark($this->atRecord());
        $this->assertSame($first, $mark($this->atRecord(), 'A later node says something else.'));

        $others = [
            'another source' => $mark($this->atRecord(record: 'returns')),
            'fewer events' => $mark($this->atRecord(['created'])),
            'the events in another order' => $mark($this->atRecord(['updated', 'created'])),
            'an event' => $mark($this->atEvent()),
        ];
        $this->registerOrders(['id', 'status', 'total']);
        $others['other registered fields'] = $mark($this->atRecord());
        $this->registerOrders(version: '2');
        $others['a declared version'] = $mark($this->atRecord());
        $this->registerOrderPaid('2');
        $others["an event's declared version"] = $mark($this->atEvent());

        $this->assertCount(1 + count($others), array_unique([$first, ...array_values($others)]), json_encode($others));
    }

    // Fails without: the mark being the sha256 of the canonical JSON; a setting holds it, so it may never change.
    public function test_the_mark_does_not_hang_on_the_order_of_the_keys(): void
    {
        $nodes = fn (array $config) => ['nodes' => [['id' => 'start', 'type' => 'trigger.record', 'config' => $config]]];

        $one = Trigger::of($this->stored($nodes(['record' => 'orders', 'on' => ['created']]), ['record:orders' => 'v']));
        $two = Trigger::of($this->stored($nodes(['on' => ['created'], 'record' => 'orders']), ['record:orders' => 'v']));

        $this->assertSame(hash('sha256', '{"config":{"on":["created"],"record":"orders"},"source":"v","type":"trigger.record"}'), $one->mark());
        $this->assertSame($one->mark(), $two->mark());
    }

    // Fails without: a version holding neither key where none was given, and the mark and the hash v0.5.0 stored.
    public function test_a_trigger_without_the_two_keys_is_stored_and_marked_as_v050_did(): void
    {
        $this->registry()->record('orders', 'App\\Models\\Order', ['id', 'status', 'total']);
        $version = Version::draft($this->theFlow(), Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.record', 'config' => ['record' => 'orders', 'on' => ['created', 'updated']]],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'Hi']],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']]], $this->registry()))->fresh();

        $start = collect($version->graph['nodes'])->firstWhere('id', 'start');
        $this->assertEquals(['record' => 'orders', 'on' => ['created', 'updated']], $start['config']);
        $this->assertSame(['record:orders' => 'App\\Models\\Order|id,status,total'], $version->host);
        $this->assertSame([
            'e2490280a1095912b539772605a804dbe0e935fe8bb7879064191fe13be8e1c5',
            'b5830d5a2bfa0010fc1b96ba803409265b7942c2ba8a570346f1a8bd87ce8c96',
        ], [Trigger::of($version)->mark(), $version->hash]);
    }

    // Fails without: the mark and the hash taking the conditions and the window, so a trigger that is on watches again.
    public function test_conditions_or_a_window_make_another_mark_and_another_hash(): void
    {
        $flow = $this->listening();
        $plain = $this->version->fresh();
        $with = fn (array $more) => ['config' => $more + $this->atRecord()['config']] + $this->atRecord();
        $same = $this->draft($this->atRecord());
        $same->activate();
        $this->assertSame('on', Mode::of($flow->fresh(), Trigger::of($same->fresh()), $this->registry()));

        $marks = [Trigger::of($plain)->mark()];
        $hashes = [$same->hash];
        foreach ([['when' => [['field' => 'status', 'equals' => 'paid']]], ['coalesce_seconds' => 30]] as $more) {
            $version = $this->draft($with($more));
            $version->activate();
            $trigger = Trigger::of($version->fresh());
            $this->assertFalse($trigger->differs($this->registry()));
            $this->assertSame('trial', Mode::of($flow->fresh(), $trigger, $this->registry()));
            $marks[] = $trigger->mark();
            $hashes[] = $version->hash;
        }

        $this->assertCount(3, array_unique($marks));
        $this->assertCount(3, array_unique($hashes));
    }

    // Fails without: Trigger::of() reading `when` and `coalesce_seconds`, and holds() asking the conditions.
    public function test_a_trigger_reads_its_conditions_and_its_window(): void
    {
        $this->registerOrders();
        $this->registerOrderPaid();
        $when = [['field' => 'total', 'equals' => 100]];
        $both = fn (array $trigger) => ['config' => $trigger['config'] + ['when' => $when, 'coalesce_seconds' => 30]] + $trigger;

        foreach ([$this->atRecord(), $this->atEvent()] as $listens) {
            $trigger = Trigger::of($this->draft($both($listens))->fresh());
            $plain = Trigger::of($this->draft($listens)->fresh());

            $this->assertEquals($when, $trigger->when);
            $this->assertSame(30, $trigger->coalesce);
            $this->assertTrue($trigger->holds(['fields' => ['total' => 100]]));
            $this->assertFalse($trigger->holds(['fields' => ['total' => 99]]));
            $this->assertSame([[], null, true], [$plain->when, $plain->coalesce, $plain->holds(['fields' => ['total' => 99]])]);
        }
    }

    /** @return array<string, array{mixed, mixed}> */
    public static function unreadableSettings(): array
    {
        return [
            'a string and nothing' => ['status', 0],
            'an object and too many' => [['field' => 'status', 'equals' => 'paid'], 3601],
            'a number and a string' => [5, '30'],
            'null and null' => [null, null],
            'true and a fraction' => [true, 1.5],
            'an empty list and true' => [[], true],
            'false and a list' => [false, [30]],
        ];
    }

    // Fails without: of() keeping a `when` that is a list and a window from 1 to 3600 alone, and never throwing.
    #[DataProvider('unreadableSettings')]
    public function test_what_cannot_be_read_is_none(mixed $when, mixed $seconds): void
    {
        $config = ['when' => $when, 'coalesce_seconds' => $seconds] + $this->atRecord()['config'];

        $trigger = Trigger::of($this->stored(['nodes' => [['id' => 'start', 'type' => 'trigger.record', 'config' => $config]]]));

        $this->assertSame([[], null, true], [$trigger->when, $trigger->coalesce, $trigger->holds(['fields' => []])]);
    }

    // Fails without: differs() comparing the version held with the one a draft made now would hold.
    public function test_differs_says_when_the_registered_fields_are_not_the_versions(): void
    {
        $this->registerOrders();
        $trigger = Trigger::of($this->draft($this->atRecord())->fresh());
        $this->assertSame([self::ORDERS, false], [$trigger->current($this->registry()), $trigger->differs($this->registry())]);

        $this->registerOrders(['id', 'status', 'total']);

        $this->assertSame([Order::class.'|id,status,total', true], [$trigger->current($this->registry()), $trigger->differs($this->registry())]);
    }

    // Fails without: differs() asking whether the source is registered; an event with no version holds none either way.
    public function test_differs_says_when_the_source_is_no_longer_registered(): void
    {
        $this->registerOrders();
        $this->registerOrderPaid();
        $record = Trigger::of($this->draft($this->atRecord())->fresh());
        $event = Trigger::of($this->draft($this->atEvent())->fresh());
        $this->assertFalse($event->differs($this->registry()));

        // One of the same name and the other kind is another source.
        $without = new Registry;
        $without->record('order-paid', Order::class, ['id']);
        $without->event('orders', OrderPaid::class, fn () => []);

        $this->assertSame([null, true], [$record->current($without), $record->differs($without)]);
        $this->assertSame([null, true], [$event->current($without), $event->differs($without)]);
    }

    // Fails without: current() asking versionsFor(), which puts a host's global of the source's spelling in its place.
    public function test_an_event_with_no_version_beside_a_global_of_its_spelling_does_not_differ(): void
    {
        $this->registry()->version('event:order-paid', 'global-1');
        $this->registerOrderPaid();
        $trigger = Trigger::of($this->draft($this->atEvent())->fresh());

        $this->assertSame(['global-1', 'global-1'], [$trigger->held, $trigger->current($this->registry())]);
        $this->assertFalse($trigger->differs($this->registry()));

        $this->registry()->version('event:order-paid', 'global-2');
        $this->assertTrue($trigger->differs($this->registry()));
    }

    /** @return list<list<mixed>> the flow, kind, source, counter and moment of every row */
    private function rows(): array
    {
        return Listener::query()->orderBy('id')->get()->map(fn (Listener $row) => [
            $row->flow_id, $row->kind, $row->source, $row->watched, $row->watched_since?->toDateTimeString(),
        ])->all();
    }

    /** The flow's row as it is once seven firings were recorded since 1 December. */
    private function sevenWatched(Flow $flow): void
    {
        Listener::query()->where('flow_id', $flow->getKey())->update(['watched' => 7, 'watched_since' => '2026-12-01 08:00:00']);
    }

    // Fails without: Listeners::sync() in Version::activate(), and the flow's row found again by its flow_id.
    public function test_activating_writes_one_row_with_the_counter_at_nothing(): void
    {
        $this->freezeSecond();
        $flow = $this->listening(mode: null);
        $now = now()->toDateTimeString();

        $this->assertSame([[$flow->getKey(), 'record', 'orders', 0, $now]], $this->rows());

        $this->registerOrderPaid();
        $this->draft($this->atEvent())->activate();

        $this->assertSame([[$flow->getKey(), 'event', 'order-paid', 0, $now]], $this->rows());
    }

    // Fails without: the mail's row in Trigger::KINDS, which Listeners::sync() reads the kind and the source from.
    public function test_a_version_with_a_mail_trigger_writes_its_listener_row(): void
    {
        $this->freezeSecond();

        $flow = $this->listeningToMail(mode: null);

        $this->assertSame([[$flow->getKey(), 'mail', 'support', 0, now()->toDateTimeString()]], $this->rows());
    }

    /** @return array<string, array{?string}> */
    public static function modesGiven(): array
    {
        return ['set to trial' => ['trial'], 'set by nobody' => [null]];
    }

    // Fails without: sync() leaving the counter where the version active until then has a trigger of the same mark.
    #[DataProvider('modesGiven')]
    public function test_activating_a_version_with_the_same_trigger_keeps_the_counter(?string $mode): void
    {
        $flow = $this->listening(mode: $mode);
        $this->sevenWatched($flow);

        $this->draft($this->atRecord(), 'A later node says something else.')->activate();

        $this->assertSame([[$flow->getKey(), 'record', 'orders', 7, '2026-12-01 08:00:00']], $this->rows());
    }

    // Fails without: activate() handing sync() the active version where it is the one activated again.
    public function test_activating_the_active_version_again_keeps_the_counter(): void
    {
        $flow = $this->listening(mode: null);
        $this->sevenWatched($flow);

        $this->version->fresh()->activate();

        $this->assertSame([[$flow->getKey(), 'record', 'orders', 7, '2026-12-01 08:00:00']], $this->rows());
    }

    // Fails without: sync() putting the counter back where the version active until then has a trigger of another mark.
    public function test_activating_a_version_with_another_trigger_starts_the_counter_again(): void
    {
        $this->freezeSecond();
        $flow = $this->listening(mode: 'trial');
        $this->sevenWatched($flow);

        $this->draft($this->atRecord(['created']), 'The next version.')->activate();

        $this->assertSame([[$flow->getKey(), 'record', 'orders', 0, now()->toDateTimeString()]], $this->rows());
    }

    // Fails without: sync() comparing with the version active until then, and not with the mark the settings hold.
    public function test_a_trigger_that_comes_back_after_another_one_does_not_take_over_its_count(): void
    {
        $this->freezeSecond();
        $flow = $this->listening(mode: 'trial');
        $first = $this->version;
        $this->draft($this->atRecord(['created']), 'The next version.')->activate();
        $this->sevenWatched($flow);

        $first->fresh()->activate();

        $this->assertSame([[$flow->getKey(), 'record', 'orders', 0, now()->toDateTimeString()]], $this->rows());
    }

    // Fails without: activate() reading the active version only where the new one has a trigger of its own to compare.
    public function test_activating_a_version_that_starts_elsewhere_does_not_read_the_active_one(): void
    {
        $this->listening();
        $manual = $this->draft(['type' => 'trigger.manual']);
        $sent = [];
        DB::listen(function ($query) use (&$sent) {
            $sent[] = preg_replace('/^(\w+).*?(plexus_\w+).*$/s', '$1 $2', $query->sql);
        });

        $manual->activate();

        // From the flow's row, read under its lock, to the end.
        $this->assertSame(
            ['select plexus_flows', 'update plexus_versions', 'update plexus_versions', 'update plexus_flows', 'delete plexus_listeners'],
            array_slice($sent, -5),
        );
    }

    // Fails without: sync() deleting the flow's own row for a version that has no such trigger.
    public function test_activating_a_version_that_starts_elsewhere_deletes_the_row(): void
    {
        $this->listening();
        $other = $this->listeningToEvent();
        $this->assertCount(2, $this->rows());

        $this->draft(['type' => 'trigger.manual'])->activate();

        $this->assertSame([$other->getKey()], array_column($this->rows(), 0));
    }

    // Fails without: sync() setting the counter and its moment on a row that is new, though the trigger is the same.
    public function test_a_row_made_again_for_the_same_trigger_counts_from_now(): void
    {
        $this->freezeSecond();
        $flow = $this->listening();
        Listener::query()->where('flow_id', $flow->getKey())->delete();

        $this->version->fresh()->activate();

        $this->assertSame([[$flow->getKey(), 'record', 'orders', 0, now()->toDateTimeString()]], $this->rows());
    }

    // Fails without: sync() standing inside the activation's transaction: a row written ahead of it would stay.
    public function test_a_flow_that_cannot_be_updated_gets_no_row(): void
    {
        $this->registerOrders();
        $version = $this->draft($this->atRecord());
        Flow::updating(fn () => throw new RuntimeException('The flow cannot be written.'));

        try {
            $version->activate();
            $this->fail('The activation should have failed.');
        } catch (RuntimeException $error) {
            $this->assertSame('The flow cannot be written.', $error->getMessage());
        }

        $this->assertSame([], $this->rows());
    }

    // Fails without: sync() standing inside the activation's transaction, which a row that cannot be written rolls back.
    public function test_the_row_is_written_in_the_activations_transaction(): void
    {
        $this->registerOrders();
        $version = $this->draft($this->atRecord());
        Listener::created(fn () => throw new RuntimeException('The row cannot be written.'));

        try {
            $version->activate();
            $this->fail('The activation should have failed.');
        } catch (RuntimeException $error) {
            $this->assertSame('The row cannot be written.', $error->getMessage());
        }

        $this->assertSame([], $this->rows());
        $this->assertSame([null, 'draft'], [$this->theFlow()->active_version_id, $version->fresh()->state]);
    }

    // Fails without: activate() refusing the version before sync() is called.
    public function test_a_version_that_is_not_activatable_writes_no_row(): void
    {
        $this->registerOrders();
        $version = Version::draft($this->theFlow(), Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start'] + $this->atRecord(),
            ['id' => 'ask', 'type' => 'agent', 'config' => ['provider' => 'anthropic', 'model' => 'm1', 'instructions' => 'Answer.', 'prompt' => 'Hi']],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']]], $this->registry()));

        try {
            $version->activate();
            $this->fail('A version with no passed evaluation should have been refused.');
        } catch (CannotActivate $error) {
            $this->assertSame('A version that calls a model needs a passed evaluation.', $error->getMessage());
        }

        $this->assertSame([], $this->rows());
    }

    // Fails without: NOT_MIGRATED among the reasons against activating, and Listener::migrated() asked by sync().
    public function test_without_the_migration_such_a_version_cannot_be_activated_and_others_can(): void
    {
        Exceptions::fake();
        $this->registerOrders();

        $seen = $this->withoutChainMigration(function () {
            $listens = $this->draft($this->atRecord());
            try {
                $listens->activate();
                $why = 'activated';
            } catch (CannotActivate $error) {
                $why = $error->getMessage();
            }
            $between = $this->theFlow()->active_version_id;
            $manual = $this->draft(['type' => 'trigger.manual']);
            $manual->activate();

            return [$why, $between, $manual->fresh()->state, $this->theFlow()->active_version_id === $manual->getKey()];
        });

        $this->assertSame([Listener::NOT_MIGRATED, null, 'active', true], $seen);
        Exceptions::assertNothingReported();
    }

    // Fails without: the version's trigger looked at ahead of Listener::migrated(), and the active version answered ahead of both.
    public function test_only_a_version_that_listens_and_is_not_active_asks_for_the_migration(): void
    {
        $this->registerOrders();
        $active = $this->draft($this->atRecord());
        $active->activate();
        $manual = $this->draft(['type' => 'trigger.manual']);
        $asked = 0;
        $this->app->bind(Listener::MIGRATED, function () use (&$asked) {
            $asked++;

            return false;
        });

        $this->assertSame([null, null, 0], [$manual->whyNotActivatableAsStored(), $active->whyNotActivatableAsStored(), $asked]);
        $this->assertSame(Listener::NOT_MIGRATED, $this->draft($this->atRecord(['deleted']))->whyNotActivatableAsStored());
        $this->assertSame(1, $asked);
    }

    // Fails without: the built graph's trigger asked for its type ahead of Trigger::of(), which decodes the stored one.
    public function test_a_version_that_starts_elsewhere_is_judged_without_its_stored_graph_read_again(): void
    {
        $stored = $this->draft(['type' => 'trigger.manual'])->fresh();
        $version = new class extends Version
        {
            public int $graphsRead = 0;

            public function getAttribute($key)
            {
                $this->graphsRead += $key === 'graph' ? 1 : 0;

                return parent::getAttribute($key);
            }
        };
        $version->setRawAttributes($stored->getAttributes(), true);

        $this->assertNull($version->whyNotActivatableAsStoredWith($stored->graph($this->registry()), null));
        $this->assertSame(0, $version->graphsRead);
    }

    // Fails without: activate() asking for the migration ahead of its transaction, which a failed check would abort on PostgreSQL.
    public function test_the_migration_is_asked_for_before_the_activations_transaction(): void
    {
        $outside = DB::connection()->transactionLevel();
        $levels = [];
        $this->app->scoped(Listener::MIGRATED, function () use (&$levels) {
            $levels[] = DB::connection()->transactionLevel();

            return Listener::tableThere();
        });

        $this->draft(['type' => 'trigger.manual'])->activate();

        $this->assertSame([$outside], $levels);
    }

    // Fails without: watchAgain() writing the counter and the moment of the flow's own row.
    public function test_watching_again_starts_the_flows_own_counter_at_nothing(): void
    {
        $this->freezeSecond();
        $flow = $this->listening();
        $other = $this->listeningToEvent();
        $this->sevenWatched($flow);
        $this->sevenWatched($other);

        Listeners::watchAgain($flow);

        $this->assertSame([
            [$flow->getKey(), 'record', 'orders', 0, now()->toDateTimeString()],
            [$other->getKey(), 'event', 'order-paid', 7, '2026-12-01 08:00:00'],
        ], $this->rows());
    }

    // Fails without: of() asking for the kind and the source, and keeping the exact name where a collation ignores case.
    public function test_the_rows_of_a_source_are_found_by_its_kind_and_exact_name(): void
    {
        $first = $this->listening();
        $second = $this->listening(slug: 'second');
        $this->registerOrders(name: 'Orders');
        $this->registry()->event('orders', OrderPaid::class, fn () => []);
        $this->draft($this->atRecord(record: 'Orders'), flow: $this->theFlow('capital'))->activate();
        $this->draft(['type' => 'trigger.event', 'config' => ['event' => 'orders']], flow: $this->theFlow('event'))->activate();
        $sent = 0;
        DB::listen(function () use (&$sent) {
            $sent++;
        });

        $rows = Listeners::of('record', 'orders');

        $this->assertSame([[$first->getKey(), $second->getKey()], 1], [$rows->pluck('flow_id')->all(), $sent]);
        $this->assertCount(0, Listeners::of('record', 'returns'));
    }

    // Fails without: giveMode() writing the trigger's mark, and the kept input of ListeningFlow, which other tests read.
    public function test_the_listening_flows_of_the_tests_hold_their_mode_and_keep_what_they_were_given(): void
    {
        $record = $this->listening(mode: 'off');
        $event = $this->listeningToEvent('trial');
        $plexus = $this->app->make(Plexus::class);

        $plexus->run('follow-up', ['event' => 'updated']);
        $plexus->run('paid', ['event' => 'order-paid']);

        $mark = fn (Flow $flow) => Trigger::of($flow->activeVersion)->mark();
        $this->assertEquals(['trigger' => ['listens' => $mark($record), 'mode' => 'off']], $record->settings);
        $this->assertEquals(['trigger' => ['listens' => $mark($event), 'mode' => 'trial']], $event->settings);
        $this->assertSame([['event' => 'updated'], ['event' => 'order-paid']], $this->given);
        $this->assertSame('database', config('plexus.queue.connection'));
    }

    // Fails without: the flow's kind in Trigger::KINDS, its endings put in one order, and its paths.
    public function test_a_flow_trigger_is_read_from_a_version(): void
    {
        $config = ['on' => ['refused', 'done'], 'fields' => ['order.id', 'summary']];

        $trigger = Trigger::of($this->draft($this->atFlow($config))->fresh());

        $this->assertSame(
            ['flow', 'first', ['done', 'refused'], ['order.id', 'summary'], null, 'flow:first'],
            [$trigger->kind, $trigger->source, $trigger->on, $trigger->paths, $trigger->held, $trigger->caller()],
        );
    }

    // Fails without: the whole config of a flow trigger in its mark.
    public function test_its_mark_differs_for_another_flow_other_endings_and_other_fields(): void
    {
        $mark = fn (array $config) => Trigger::of($this->draft($this->atFlow($config))->fresh())->mark();

        $marks = [$mark([]), $mark(['flow' => 'second']), $mark(['on' => ['failed']]), $mark(['fields' => ['summary']])];

        $this->assertCount(4, array_unique($marks));
    }

    // Fails without: the conditions read for a flow trigger, and its window left out whatever the config holds.
    public function test_a_flow_trigger_reads_its_conditions_and_never_a_window(): void
    {
        $when = [['field' => 'summary', 'not_equals' => '']];
        $config = ['flow' => 'first', 'on' => ['done'], 'fields' => ['summary'], 'when' => $when, 'coalesce_seconds' => 60];

        $trigger = Trigger::of($this->stored(['nodes' => [['id' => 'start', 'type' => 'trigger.flow', 'config' => $config]]]));

        $this->assertSame([$when, null], [$trigger->when, $trigger->coalesce]);
    }

    // Fails without: the named fields looked up by their paths before the conditions are asked.
    public function test_its_conditions_are_asked_by_path(): void
    {
        $holds = fn (array $condition, array $fields) => Trigger::of($this->draft($this->atFlow(['fields' => ['order.id'], 'when' => [['field' => 'order.id'] + $condition]]))->fresh())
            ->holds(['fields' => $fields]);

        $this->assertTrue($holds(['equals' => 7], ['order' => ['id' => 7]]));
        $this->assertFalse($holds(['equals' => 7], ['order' => ['id' => '7']]));
        $this->assertTrue($holds(['equals' => null], ['order' => ['id' => null]]));
        foreach ([['equals' => 7], ['not_equals' => 7], ['in' => [7]]] as $condition) {
            $this->assertFalse($holds($condition, []), array_key_first($condition));
        }
    }

    // Fails without: other conditions making another mark for a flow trigger.
    public function test_other_conditions_are_another_mark(): void
    {
        $mark = fn (string $value) => Trigger::of($this->draft($this->atFlow(['fields' => ['summary'], 'when' => [['field' => 'summary', 'equals' => $value]]]))->fresh())->mark();

        $this->assertNotSame($mark('late'), $mark('early'));
    }

    // Fails without: differs() asking the flows and not the registry for a flow trigger, else `on` reads as trial.
    public function test_its_mark_stays_as_the_named_flow_returns_other_fields(): void
    {
        $first = $this->theFlow('first');
        $this->draft(['type' => 'trigger.manual'], flow: $first)->activate();
        $flow = $this->listeningToFlow(fields: ['summary']);
        $mark = Trigger::of($flow->activeVersion)->mark();

        $this->draft(['type' => 'trigger.manual'], 'Other fields now', $first->fresh())->activate();

        $trigger = Trigger::of($flow->fresh()->activeVersion);
        $this->assertSame([$mark, 'on'], [$trigger->mark(), Mode::of($flow->fresh(), $trigger, $this->registry())]);
    }

    // Fails without: a flow trigger's held version left null, whatever a component is spelled.
    public function test_a_flow_trigger_holds_no_version_of_the_flow_it_names(): void
    {
        $graph = ['nodes' => [['id' => 'start'] + $this->atFlow()]];

        $this->assertNull(Trigger::of($this->stored($graph, ['flow:first' => 'v']))->held);
    }

    // Fails without: Listeners::sync() writing a row for a flow trigger.
    public function test_activating_a_flow_trigger_writes_its_row(): void
    {
        $this->freezeSecond();
        $flow = $this->listeningToFlow(mode: null);

        $this->assertSame([[$flow->getKey(), 'flow', 'first', 0, now()->toDateTimeString()]], $this->rows());
    }

    // Fails without: sync() deleting the row of a flow trigger for a version that starts elsewhere.
    public function test_activating_a_flow_trigger_deletes_it_for_a_version_that_starts_elsewhere(): void
    {
        $flow = $this->listeningToFlow();

        $this->draft(['type' => 'trigger.manual'], flow: $flow)->activate();

        $this->assertSame([], $this->rows());
    }

    // Fails without: differs() asking NamedFlows whether a flow has the slug.
    public function test_it_differs_when_no_flow_has_the_slug(): void
    {
        $trigger = Trigger::of($this->draft($this->atFlow())->fresh());
        $differs = function () use ($trigger) {
            $this->app->forgetScopedInstances();

            return $trigger->differs($this->registry());
        };

        $this->assertTrue($differs());
        $first = $this->theFlow('first');
        $this->assertFalse($differs());
        $first->delete();
        $this->assertTrue($differs());
    }

    // Fails without: know() asking once for all, the answer remembered, none found included, and seen().
    public function test_named_flows_are_read_once_for_many_and_not_at_all_for_one_seen(): void
    {
        $first = $this->theFlow('first');
        $second = $this->theFlow('second');
        $sent = 0;
        DB::listen(function () use (&$sent) {
            $sent++;
        });
        $named = $this->app->make(NamedFlows::class);

        $named->seen($second);
        $this->assertSame(['slug' => 'second', 'name' => 'Follow up'], $named->of('second'));
        $this->assertSame(0, $sent);
        $named->know(['first', 'second', 'gone']);
        $this->assertSame([['slug' => 'first', 'name' => 'Follow up'], null], [$named->of('first'), $named->of('gone')]);
        $this->assertSame(1, $sent);
    }

    // Fails without: of() asking again after it found no flow.
    public function test_a_flow_made_after_none_was_found_is_found(): void
    {
        $named = $this->app->make(NamedFlows::class);

        $this->assertNull($named->of('first'));
        $this->theFlow('first');
        $this->assertSame(['slug' => 'first', 'name' => 'Follow up'], $named->of('first'));
    }

    // Fails without: the flow's kind among those that need the migration to be activated.
    public function test_without_the_migration_a_flow_trigger_cannot_be_activated(): void
    {
        $seen = $this->withoutChainMigration(fn () => $this->draft($this->atFlow())->whyNotActivatableAsStored());

        $this->assertSame('A version that starts at a record, an event, the end of a flow\'s run or a mail cannot be activated here yet: run the migrations.', $seen);
    }
}
