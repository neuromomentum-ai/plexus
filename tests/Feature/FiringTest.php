<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use ErrorException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\OrderPaid;
use NeuroMomentum\Plexus\Tests\Support\ReadsStoredJson;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Fired;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/** What becomes of a firing after the commit: a run is asked for, or the firing is recorded, or nothing. */
class FiringTest extends TestCase
{
    use ClosureFlow;
    use ListeningFlow;
    use ReadsStoredJson;
    use RefreshDatabase;

    /** More plays than any test here needs: one that would go round fails. */
    private const PLAYS = 20;

    /** @var list<Run> the refused runs whose ending was raised */
    private array $refusals = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo('2026-12-13 08:00:20');
        Event::listen(RunEnded::class, function (RunEnded $event) {
            if ($event->run->status === 'refused') {
                $this->refusals[] = $event->run;
            }
        });
    }

    protected function tearDown(): void
    {
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    private function order(string $status = 'open'): Order
    {
        return Order::create(['status' => $status, 'total' => 129.5]);
    }

    /** An order the application made with no event raised. */
    private function orderUnheard(): Order
    {
        $this->makeOrdersTable();

        return Order::withoutEvents(fn () => $this->order());
    }

    /** The node after the trigger does $does, in the place of keeping what it was given. */
    private function theNodeDoes(Closure $does): void
    {
        $this->app->make(Registry::class)->node(new ClosureNode('keeps', function () use ($does) {
            $does();

            return new Outcome('out', ['text' => 'Done.']);
        }));
    }

    private function oneAnHour(Flow $flow): void
    {
        $flow->update(['settings' => $flow->settings + ['limits' => [['name' => 'each', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]]]);
    }

    /** Plays the queued runs one after another, those they queue too. */
    private function playAll(): void
    {
        for ($plays = 0; ($run = Run::query()->where('status', 'queued')->orderBy('id')->first()) !== null; $plays++) {
            $this->assertLessThan(self::PLAYS, $plays, 'The runs go on starting one another.');
            $this->app->make(QueuedRuns::class)->play($run->getKey(), time(), 270);
        }
    }

    /** @return list<Run> the runs of the flow, or of every one, in the order stored */
    private function runs(?Flow $flow = null): array
    {
        return Run::query()->when($flow !== null, fn ($runs) => $runs->where('flow_id', $flow->getKey()))->orderBy('id')->get()->all();
    }

    /** @return list<?int> the three columns of the origin as the row holds them */
    private function originOf(Run|Firing $row): array
    {
        return array_map(
            fn (string $column) => ($value = $row->getRawOriginal($column)) === null ? null : (int) $value,
            ['origin_run_id', 'origin_depth', 'chain_run_id'],
        );
    }

    private function watched(Flow $flow): int
    {
        return Listener::query()->where('flow_id', $flow->getKey())->sole()->watched;
    }

    private function assertNothingStarted(): void
    {
        $this->assertSame([], $this->runs());
        Queue::assertNothingPushed();
    }

    private function assertNothingRecorded(Flow $flow): void
    {
        $this->assertSame([0, 0], [Firing::count(), $this->watched($flow)]);
    }

    // Fails without: handle() asking QueuedRuns::ask() for a run of the firing's kind, caller and input
    public function test_a_saved_record_queues_one_run_of_the_listening_flow(): void
    {
        $order = $this->orderUnheard();
        $this->listening();

        $order->update(['status' => 'paid']);

        $input = [
            'record' => 'orders', 'event' => 'updated', 'key' => (string) $order->getKey(),
            'fields' => ['id' => $order->getKey(), 'status' => 'paid', 'total' => 129.5], 'changed' => ['status'],
        ];
        $run = Run::sole();
        $this->assertSame(['record', 'record:orders', 'queued', null, null], [$run->triggered_by, $run->caller, $run->status, $run->tag, $run->request_key]);
        $this->assertSameStored($input, $run->input);
        $this->assertSame([null, 0, null], $this->originOf($run));
        $this->assertNothingRecorded($this->flow);
        Queue::assertPushed(RunQueued::class, 1);
        Queue::assertPushed(RunQueued::class, fn (RunQueued $job) => $job->run === $run->getKey());

        $this->playAll();

        $this->assertSame('done', $run->fresh()->status);
        $this->assertSameStored([$input], $this->given);
    }

    // Fails without: the `on` list left unasked of an event's firing: an event's trigger has none
    public function test_a_raised_event_queues_one_run(): void
    {
        $order = $this->orderUnheard();
        $this->listeningToEvent();

        event(new OrderPaid($order, 129.5));

        $run = Run::sole();
        $this->assertSame(['event', 'event:order-paid', 'queued'], [$run->triggered_by, $run->caller, $run->status]);
        $this->assertSameStored(['event' => 'order-paid', 'fields' => ['order' => $order->getKey(), 'total' => 129.5]], $run->input);
        Queue::assertPushed(RunQueued::class, 1);
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['on' => ['on'], 'off' => ['off'], 'trial' => ['trial']];
    }

    // Fails without: handle() leaving out an event that the trigger's `on` does not list
    #[DataProvider('modes')]
    public function test_an_event_the_trigger_does_not_list_starts_nothing_and_records_nothing(string $mode): void
    {
        $order = $this->orderUnheard();
        $flow = $this->listening(['created', 'updated'], mode: $mode);

        $order->delete();

        $this->assertNothingStarted();
        $this->assertNothingRecorded($flow);
    }

    // Fails without: handle() asking the trigger's conditions of a firing's input before the mode
    public function test_a_save_that_meets_the_conditions_queues_a_run_and_one_that_does_not_queues_none(): void
    {
        $order = $this->orderUnheard();
        $this->listening(when: [['field' => 'status', 'equals' => 'paid']]);

        $order->update(['status' => 'new']);
        $this->assertNothingStarted();

        $order->update(['status' => 'paid']);
        $this->assertSame(['paid'], array_map(fn (Run $run) => $run->input['fields']['status'], $this->runs()));
        Queue::assertPushed(RunQueued::class, 1);
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, int}> the condition, the save, the runs */
    public static function conditionsOfEachKind(): array
    {
        return [
            'changed, another field saved' => [['field' => 'status', 'changed' => true], ['note' => 'Call back.'], 0],
            'changed, the field saved' => [['field' => 'status', 'changed' => true], ['status' => 'paid'], 1],
            'not_equals, the value named' => [['field' => 'status', 'not_equals' => 'void'], ['status' => 'void'], 0],
            'not_equals, another value' => [['field' => 'status', 'not_equals' => 'void'], ['status' => 'paid'], 1],
            'in, a value not listed' => [['field' => 'status', 'in' => ['paid', 'sent']], ['status' => 'new'], 0],
            'in, a value listed' => [['field' => 'status', 'in' => ['paid', 'sent']], ['status' => 'sent'], 1],
            'not_equals null, a date not set' => [['field' => 'paid_at', 'not_equals' => null], ['note' => 'Call back.'], 0],
            'not_equals null, a date set' => [['field' => 'paid_at', 'not_equals' => null], ['paid_at' => '2026-12-13 08:00:00'], 1],
            'equals the date as the cast writes it' => [['field' => 'paid_at', 'equals' => '2026-12-13T08:00:00.000000Z'], ['paid_at' => '2026-12-13 08:00:00'], 1],
            'equals a whole number, a float stored' => [['field' => 'rate', 'equals' => 129], ['rate' => 129], 1],
            'equals a whole number, another float' => [['field' => 'rate', 'equals' => 129], ['rate' => 129.5], 0],
        ];
    }

    // Fails without: handle() asking Trigger::holds(), which reads the saved record's fields as a run's input holds them
    #[DataProvider('conditionsOfEachKind')]
    public function test_a_condition_of_each_kind_is_asked_of_a_real_save(array $condition, array $save, int $runs): void
    {
        $order = $this->orderUnheard();
        $this->listening(fields: ['id', 'status', 'total', 'note', 'paid_at', 'rate'], when: [$condition]);

        $order->update($save);

        $this->assertCount($runs, $this->runs());
    }

    // Fails without: the record's casts, which give the run's input a float and a date written as the application's casts write them
    public function test_the_input_of_a_run_holds_a_float_and_a_date_as_the_records_casts_make_them(): void
    {
        $order = $this->orderUnheard();
        $this->listening(fields: ['id', 'rate', 'paid_at']);

        $order->update(['rate' => 129, 'paid_at' => '2026-12-13 08:00:00']);

        $fields = $this->runs()[0]->input['fields'];
        $this->assertSame(129.0, $fields['rate']);
        $this->assertSame('2026-12-13T08:00:00.000000Z', $fields['paid_at']);
    }

    // Fails without: the conditions asked of a created record's fields and of an updated one's changes alike
    public function test_changed_and_equals_together_start_a_run_when_the_record_becomes_what_is_named(): void
    {
        $this->listening(when: [['field' => 'status', 'changed' => true], ['field' => 'status', 'equals' => 'paid']]);

        $created = $this->order('paid');
        $this->assertCount(1, $this->runs());

        $other = $this->order('open');
        $other->update(['status' => 'paid']);
        $this->assertCount(2, $this->runs());

        $created->update(['note' => 'Call back.']);
        $this->assertCount(2, $this->runs());
    }

    /** @return list<string> the statements that leave out the host's own, on its table `orders` */
    private function statementsOfPlexus(callable $step): array
    {
        return array_values(array_filter($this->statementsOf($step), fn (string $sql) => preg_match('/\borders\b/', $sql) !== 1));
    }

    // Fails without: the conditions asked before a run is asked for and before a firing is kept and counted
    #[DataProvider('modes')]
    public function test_an_event_that_does_not_meet_them_leaves_nothing_behind(string $mode): void
    {
        $order = $this->orderUnheard();
        $flow = $this->listening(['updated'], mode: $mode, when: [['field' => 'status', 'equals' => 'paid']]);
        $this->order();

        $droppedByOn = $this->statementsOfPlexus(fn () => $this->order());
        $droppedByConditions = $this->statementsOfPlexus(fn () => $order->update(['status' => 'void']));

        $this->assertNotSame([], $droppedByOn);
        $this->assertSame($droppedByOn, $droppedByConditions);
        $this->assertNothingStarted();
        $this->assertNothingRecorded($flow);
    }

    // Fails without: the step placed before ask(), where the fences count a start
    public function test_the_conditions_are_asked_before_the_fences(): void
    {
        $flow = $this->listening(when: [['field' => 'status', 'equals' => 'paid']]);
        $this->oneAnHour($flow);

        foreach (['open', 'new', 'paid', 'sent', 'void'] as $status) {
            $this->order($status);
        }

        $this->assertSame(['queued'], array_map(fn (Run $run) => $run->status, $this->runs()));
        $this->assertSame([], $this->refusals);
    }

    // Fails without: the conditions of an event's trigger asked of the fields the application's closure answered
    public function test_an_event_triggers_condition_reads_what_the_closure_answered(): void
    {
        $order = $this->orderUnheard();
        $this->listeningToEvent(when: [['field' => 'total', 'equals' => 100]]);

        event(new OrderPaid($order, 50.0));
        $this->assertNothingStarted();

        event(new OrderPaid($order, 100.0));
        $this->assertCount(1, $this->runs());
    }

    // Fails without: a field the input does not hold meeting no condition, not even not_equals
    public function test_a_key_the_closure_did_not_answer_meets_no_condition(): void
    {
        $order = $this->orderUnheard();
        $this->listeningToEvent(when: [['field' => 'status', 'not_equals' => 'void']]);

        event(new OrderPaid($order, 100.0));

        $this->assertNothingStarted();
    }

    // Fails without: the step placed before record(), which keeps and counts a firing
    public function test_while_watching_only_what_meets_the_conditions_is_recorded_and_counted(): void
    {
        $flow = $this->listening(mode: 'trial', when: [['field' => 'status', 'equals' => 'paid']]);

        $this->order('open');
        $paid = $this->order('paid');
        $this->order('void');

        $this->assertSame([(string) $paid->getKey()], Firing::query()->orderBy('id')->pluck('subject')->all());
        $this->assertSame(1, $this->watched($flow));
        $this->assertNothingStarted();
    }

    // Fails without: handle() going on to each row; each flow read with its version, which no host's strictness stops
    public function test_two_flows_that_listen_to_one_source_each_get_a_run_on_a_host_with_strict_models_too(): void
    {
        $first = $this->listening();
        $second = $this->listening(slug: 'second');
        Model::shouldBeStrict();

        try {
            $this->order();
        } finally {
            Model::shouldBeStrict(false);
        }

        $this->assertSame([$first->getKey(), $second->getKey()], array_map(fn (Run $run) => $run->flow_id, $this->runs()));
    }

    // Fails without: the source that fired asked of the listening row, or of the active version's trigger
    public function test_a_flow_that_listens_to_another_source_gets_none(): void
    {
        $records = $this->listening();
        $this->listeningToRuns();

        $this->order();

        $this->assertSame([$records->getKey()], array_map(fn (Run $run) => $run->flow_id, $this->runs()));
    }

    // Fails without: handle() leaving out a row whose active version starts at another source
    public function test_a_row_that_names_another_source_than_the_active_versions_trigger_starts_nothing(): void
    {
        $this->listening();
        $flow = $this->listeningToRuns();
        Listener::query()->where('flow_id', $flow->getKey())->update(['source' => 'orders']);

        $this->order();

        $this->assertSame([], $this->runs($flow));
    }

    // Fails without: handle() leaving out a flow whose mode is off
    public function test_off_starts_nothing_and_records_nothing(): void
    {
        $flow = $this->listening(mode: 'off');

        $this->order();

        $this->assertNothingStarted();
        $this->assertNothingRecorded($flow);
    }

    // Fails without: handle() storing a firing and raising the row's counter where the mode is trial
    public function test_trial_records_the_firing_and_starts_nothing(): void
    {
        $flow = $this->listening(mode: 'trial');

        $order = $this->order();

        $firing = Firing::sole();
        $this->assertSame([
            $flow->getKey(), $flow->active_version_id, 'record', 'orders', 'created', (string) $order->getKey(), 'trial', null, null, '2026-12-13 08:00:20',
        ], [
            $firing->flow_id, $firing->version_id, $firing->kind, $firing->source, $firing->event, $firing->subject, $firing->state,
            $firing->due_at, $firing->pending_key, $firing->created_at->toDateTimeString(),
        ]);
        $this->assertSameStored([
            'record' => 'orders', 'event' => 'created', 'key' => (string) $order->getKey(),
            'fields' => ['id' => $order->getKey(), 'status' => 'open', 'total' => 129.5], 'changed' => [],
        ], $firing->input);
        $this->assertSame([null, 0, null], $this->originOf($firing));
        $this->assertSame(1, $this->watched($flow));
        $this->assertNothingStarted();
    }

    // Fails without: the subject cut to its column's characters (a longer key would lose the firing, and its count)
    public function test_a_records_key_longer_than_its_column_is_cut_there_and_whole_in_the_input(): void
    {
        $flow = $this->listening(mode: 'trial');
        $key = str_repeat('ą', 200);
        $order = (new Order(['status' => 'open', 'total' => 1]))->setKeyType('string')->setIncrementing(false);
        $order->id = $key;

        event('eloquent.created: '.Order::class, [$order]);

        $firing = Firing::sole();
        $this->assertSame([str_repeat('ą', 191), $key], [$firing->subject, $firing->input['key']]);
        $this->assertSame(1, $this->watched($flow));
    }

    // Fails without: the origin's columns stored with a firing in trial
    public function test_a_trial_holds_the_run_whose_tool_saved_the_record(): void
    {
        $this->listening(mode: 'trial');
        $this->flowThat('makes-an-order', fn () => $this->order());

        $starter = $this->plexus()->run('makes-an-order', []);

        $this->assertSame([$starter->getKey(), 1, $starter->getKey()], $this->originOf(Firing::sole()));
    }

    // Fails without: the subject the application gives an event stored with its firing in trial, or null
    public function test_a_trial_of_an_event_holds_the_subject_the_application_gives(): void
    {
        $order = $this->orderUnheard();
        $this->listeningToEvent('trial', subject: true);
        event(new OrderPaid($order, 12.5));
        $given = Firing::sole();
        // The same event registered again, with no subject: the trigger is the same one and goes on watching.
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);
        event(new OrderPaid($order, 12.5));

        $this->assertSame((string) $order->getKey(), $given->subject);
        $this->assertNull(Firing::query()->whereKeyNot($given->getKey())->sole()->subject);
    }

    // Fails without: Firing keeping its JSON as Run does, a whole float with its fraction
    public function test_a_recorded_whole_float_is_stored_as_a_runs_input_stores_it(): void
    {
        $order = $this->orderUnheard();
        $this->listeningToEvent('trial');

        event(new OrderPaid($order, 12.0));

        $this->assertSame(12.0, $this->stored('plexus_firings', Firing::sole()->getKey(), 'input')->fields->total);
    }

    // Fails without: the trim after each firing, of this flow's and in trial alone, and the counter raised by each
    public function test_the_counter_counts_every_firing_and_the_newest_hundred_are_kept(): void
    {
        $paid = $this->listeningToEvent('trial');
        event(new OrderPaid($this->orderUnheard(), 12.5));
        $flow = $this->listening(mode: 'trial');
        $pending = Firing::create([
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'kind' => 'record', 'source' => 'orders',
            'event' => 'created', 'input' => [], 'state' => 'pending',
        ]);

        $keys = [];
        for ($time = 0; $time < 105; $time++) {
            $keys[] = (string) $this->order()->getKey();
        }

        $this->assertSame(105, $this->watched($flow));
        $kept = Firing::query()->where('flow_id', $flow->getKey())->where('state', 'trial')->orderBy('id')->pluck('subject')->all();
        $this->assertSame(array_slice($keys, 5), $kept);
        $this->assertNotNull($pending->fresh());
        $this->assertSame(1, Firing::query()->where('flow_id', $paid->getKey())->count());
    }

    // Fails without: watched_since set with the counter where the row holds none, and left where it holds one
    public function test_a_row_with_no_moment_to_count_from_is_given_the_first_firings(): void
    {
        $flow = $this->listening(mode: 'trial');
        Listener::query()->update(['watched_since' => null]);

        $this->order();
        $this->travel(1)->hours();
        $this->order();

        $row = Listener::query()->where('flow_id', $flow->getKey())->sole();
        $this->assertSame([2, '2026-12-13 08:00:20'], [$row->watched, $row->watched_since->toDateTimeString()]);
    }

    // Fails without: handle() asking Mode::of(), which reads a mode nobody gave as trial
    public function test_a_trigger_nobody_turned_on_only_records(): void
    {
        $this->listening(mode: null);

        $this->order();

        $this->assertSame(1, Firing::count());
        $this->assertNothingStarted();
    }

    // Fails without: handle() asking Mode::of() of the trigger the active version has now
    public function test_a_new_version_with_another_trigger_records_until_it_is_turned_on(): void
    {
        $flow = $this->listening();
        $next = Version::draft($flow, Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.record', 'config' => ['record' => 'orders', 'on' => ['created']]],
            ['id' => 'keep', 'type' => 'keeps'],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'keep']]], $this->app->make(Registry::class)));
        $next->activate();

        $this->order();

        $this->assertSame($next->getKey(), Firing::sole()->version_id);
        $this->assertNothingStarted();

        $this->giveMode($next, 'on');
        $this->order();

        $this->assertSame([1, $next->getKey()], [Firing::count(), Run::sole()->version_id]);
    }

    // Fails without: handle() asking Mode::of(), which compares the fields registered now with the version's
    public function test_other_registered_fields_under_a_trigger_that_is_on_record_and_start_nothing(): void
    {
        $this->listening();
        $this->plexus()->record('orders', Order::class, ['id', 'note']);

        $order = $this->order();

        $this->assertSameStored(['id' => $order->getKey(), 'note' => null], Firing::sole()->input['fields']);
        $this->assertNothingStarted();
    }

    // Fails without: Mode::of() answering off for a trigger that is off, whatever the source's version
    public function test_other_registered_fields_under_a_trigger_that_is_off_neither_record_the_firing_nor_start_a_run(): void
    {
        $flow = $this->listening(mode: 'off');
        $this->plexus()->record('orders', Order::class, ['id', 'note']);

        $this->order();

        $this->assertNothingRecorded($flow);
        $this->assertNothingStarted();
    }

    // Fails without: handle() asking Worker::works() before it asks for a run
    public function test_a_queue_that_would_play_inside_the_request_starts_nothing_and_stores_nothing(): void
    {
        $flow = $this->listening();
        config(['plexus.queue.connection' => 'sync']);

        $this->order();

        $this->assertNothingStarted();
        $this->assertNothingRecorded($flow);
    }

    // Fails without: Worker::works() asked only of a trigger that is on
    public function test_a_trial_is_recorded_all_the_same_there(): void
    {
        $flow = $this->listening(mode: 'trial');
        config(['plexus.queue.connection' => 'sync']);

        $this->order();

        $this->assertSame([1, 1], [Firing::count(), $this->watched($flow)]);
    }

    // Fails without: handle() naming the key of a refusal: the caller, the reason and the minute, in UTC
    public function test_a_fences_refusal_is_stored_once_a_reason_and_a_minute(): void
    {
        $flow = $this->listening();
        $this->oneAnHour($flow);
        date_default_timezone_set('Europe/Vilnius');
        $this->travelTo('2026-12-13 10:00:20');

        foreach (['queued', 'first', 'second', 'third', 'fourth'] as $status) {
            $this->order($status);
        }

        [$queued, $refused] = $this->runs();
        $this->assertCount(2, $this->runs());
        $this->assertSame('queued', $queued->status);
        $this->assertSame(
            ['refused', 'rate', 'record', 'record:orders', 'record:orders:refused:rate:2026-12-13T08:00', 'first'],
            [$refused->status, $refused->failure, $refused->triggered_by, $refused->caller, $refused->request_key, $refused->input['fields']['status']],
        );
        $this->assertCount(1, $this->refusals);
        $this->assertTrue($this->refusals[0]->is($refused));

        $this->travelTo('2026-12-13 10:01:20');
        $this->order('fifth');
        $this->order('sixth');

        $this->assertSame(['queued', 'first', 'fifth'], array_map(fn (Run $run) => $run->input['fields']['status'], $this->runs()));
        $this->assertCount(2, $this->refusals);
        $this->assertNothingRecorded($flow);
    }

    // Fails without: handle() giving ask() the firing's origin, and a key to the bound's refusal as to a fence's
    public function test_a_start_above_the_depth_bound_is_stored_once_a_minute_with_its_origin(): void
    {
        config(['plexus.chain.max_depth' => 2]);
        $this->listening();
        $plays = 0;
        $this->theNodeDoes(function () use (&$plays) {
            $saves = ++$plays === 3 ? 51 : 1;
            for ($time = 0; $time < $saves; $time++) {
                $this->order();
            }
        });

        $this->order();
        $this->playAll();

        $runs = $this->runs();
        $this->assertCount(4, $runs);
        [$first, $second, $third] = array_map(fn (Run $run) => $run->getKey(), $runs);
        $this->assertSame([
            ['done', null, [null, 0, null]],
            ['done', null, [$first, 1, $first]],
            ['done', null, [$second, 2, $first]],
            ['refused', 'chain', [$third, 3, $first]],
        ], array_map(fn (Run $run) => [$run->status, $run->failure, $this->originOf($run)], $runs));
        $this->assertCount(1, $this->refusals);
    }

    // Fails without: ask() keeping a gathered firing only where Chain::refusal(), the budget's too, answers null
    public function test_a_gathering_trigger_whose_chain_spent_its_budget_is_refused_at_once(): void
    {
        config(['plexus.chain.budget' => 0.5]);
        $flow = $this->listening(coalesce: 60);
        $maker = $this->flowThat('maker');
        $starter = Run::create([
            'flow_id' => $maker->getKey(), 'version_id' => $maker->active_version_id, 'triggered_by' => 'manual',
            'status' => 'done', 'input' => [], 'cost_usd' => 1, 'started_at' => now(), 'finished_at' => now(),
        ]);

        $this->app->make(Playing::class)->during($starter, fn () => [$this->order(), $this->order()]);

        $this->assertSame([['refused', 'chain_budget']], array_map(fn (Run $run) => [$run->status, $run->failure], $this->runs($flow)));
        $this->assertNothingRecorded($flow);
        $this->assertCount(1, $this->refusals);
    }

    // Fails without: handle() giving ask() the firing's origin
    public function test_a_run_a_firing_started_goes_on_in_the_chain_of_the_run_whose_tool_saved(): void
    {
        $flow = $this->listening();
        $this->flowThat('makes-an-order', fn () => $this->order());
        $this->flowThat('first', fn () => $this->plexus()->run('makes-an-order', []));

        $first = $this->plexus()->run('first', []);

        $maker = Run::query()->where('origin_run_id', $first->getKey())->sole();
        $this->assertSame([$maker->getKey(), 2, $first->getKey()], $this->originOf($this->runs($flow)[0]));
    }

    // Fails without: the refusal stored by refuse(), which raises its ending as that run's own doing
    public function test_a_listener_of_the_refusals_ending_that_saves_a_record_begins_no_new_chain(): void
    {
        $this->oneAnHour($this->listening());
        $other = $this->listening(slug: 'second');
        Event::listen(RunEnded::class, function (RunEnded $event) {
            $event->run->status === 'refused' && $this->order('by the listener');
        });

        $this->order();
        $this->order();

        $this->assertCount(1, $this->refusals);
        $refused = $this->refusals[0]->getKey();
        $origins = array_map(fn (Run $run) => [$run->input['fields']['status'], $this->originOf($run)], $this->runs($other));
        $this->assertSame([['open', [null, 0, null]], ['by the listener', [$refused, 1, $refused]], ['open', [null, 0, null]]], $origins);
    }

    /** @return array<string, array{0: string, 1: class-string<Model>, 2: bool}> */
    public static function failingInserts(): array
    {
        return [
            'a firing in trial' => ['trial', Firing::class, false],
            'a firing in trial, as the cause of what is thrown' => ['trial', Firing::class, true],
            'a run' => ['on', Run::class, false],
            'a run, as the cause of what is thrown' => ['on', Run::class, true],
        ];
    }

    // Fails without: Reporting::withoutValues() in report(), asked of the whole chain of causes
    #[DataProvider('failingInserts')]
    public function test_a_statement_that_fails_puts_no_field_of_the_record_in_the_report(string $mode, string $stores, bool $asACause): void
    {
        Exceptions::fake();
        $this->listening(fields: ['id', 'secret'], mode: $mode);
        $stores::creating(function (Model $row) use ($asACause) {
            $driver = new class("Data too long: 'SECRET-4711'") extends PDOException
            {
                protected $code = '22001';

                public ?array $errorInfo = ['22001', 1406, "Data too long: 'SECRET-4711'"];
            };
            $failed = new QueryException('testing', 'insert into "it" ("input") values (?)', [$row->getAttributes()['input']], $driver);
            $this->assertStringContainsString('"secret":"SECRET-4711"', $failed->getMessage());
            // As Laravel gives a deadlock inside a transaction: the message copied, the statement's failure its cause.
            throw $asACause ? new DeadlockException($failed->getMessage(), 0, $failed) : $failed;
        });

        $order = Order::create(['status' => 'open', 'total' => 1, 'secret' => 'SECRET-4711']);

        $this->assertTrue($order->exists);
        $this->assertCount(1, Exceptions::reported());
        $reported = Exceptions::reported()[0];
        $this->assertStringNotContainsString('SECRET-4711', (string) $reported);
        $this->assertNull($reported->getPrevious());
        $this->assertNotInstanceOf(PDOException::class, $reported);
        $this->assertStringContainsString('22001, 1406', $reported->getMessage());
        $this->assertStringContainsString('on the connection testing', $reported->getMessage());
        $this->assertStringContainsString('insert into "it" ("input") values (?)', $reported->getMessage());
    }

    // Fails without: #[\SensitiveParameter] on the input of ask() and of refuse(), and on what Firings is handed
    public function test_a_fault_reported_while_a_run_is_asked_for_holds_no_field_in_its_trace(): void
    {
        Exceptions::fake();
        $ignored = ini_set('zend.exception_ignore_args', '0');
        try {
            $this->app->bind(Lock::class, fn () => new class extends Lock
            {
                public function hold(string $what, Closure $then): mixed
                {
                    report(new RuntimeException('The lock is not had.'));

                    return $then();
                }
            });
            $this->oneAnHour($this->listening(fields: ['id', 'secret']));
            Event::listen(RunEnded::class, fn () => report(new RuntimeException('A listener.')));

            Order::create(['status' => 'open', 'total' => 1, 'secret' => 'SECRET-4711']);
            Order::create(['status' => 'open', 'total' => 1, 'secret' => 'SECRET-4711']);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }

        $this->assertCount(3, Exceptions::reported());
        foreach (Exceptions::reported() as $reported) {
            // Plexus's own calls: what the application called its model with is in the trace of its own save.
            $calls = array_filter($reported->getTrace(), fn (array $call) => str_starts_with($call['class'] ?? '', 'NeuroMomentum\\Plexus\\') && ! str_contains($call['class'], '\\Tests\\'));
            $given = array_filter(array_merge(...array_column($calls, 'args')), fn (mixed $value) => is_array($value) || $value instanceof Fired);
            $this->assertStringNotContainsString('SECRET-4711', json_encode(array_values($given), JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
    }

    // Fails without: Lock::within() around admit() alone in ask() (the lock of the second flow is given one second too)
    public function test_a_listener_of_the_refusals_ending_waits_for_a_lock_as_long_as_anyone(): void
    {
        $this->app->bind(Lock::class, fn () => new class extends Lock
        {
            /** @var list<?int> the seconds of within() at each asking for a lock, null for none */
            public static array $within = [];

            public function hold(string $what, Closure $then): mixed
            {
                self::$within[] = (new ReflectionProperty(Lock::class, 'patience'))->getValue();

                return $then();
            }
        });
        $this->oneAnHour($this->listening());
        $this->oneAnHour($this->flowThat('told'));
        Event::listen(RunEnded::class, fn (RunEnded $event) => $event->run->status === 'refused' && $this->plexus()->queue('told', []));

        $this->order();
        $this->order();

        $this->assertCount(1, $this->refusals);
        $this->assertSame([1, 1, null], $this->app->make(Lock::class)::$within);
    }

    // Fails without: the catch around each row in handle()
    public function test_one_flows_fault_is_reported_and_the_other_flow_gets_its_run(): void
    {
        Exceptions::fake();
        $first = $this->listening();
        $second = $this->listening(slug: 'second');
        // Past the settings' check, as a row written by hand.
        Flow::query()->whereKey($first->getKey())->update(['settings' => json_encode($first->settings + ['limits' => 'none'])]);

        $order = $this->order();

        $this->assertTrue($order->exists);
        $this->assertSame([ErrorException::class], array_map(fn (Throwable $fault) => $fault::class, Exceptions::reported()));
        $this->assertSame([$second->getKey()], array_map(fn (Run $run) => $run->flow_id, $this->runs()));
    }

    // Fails without: handle() asking for the listeners first, and ending where there is none
    public function test_a_firing_costs_a_host_with_no_listening_flow_one_statement(): void
    {
        $this->listeningToEvent();
        $this->plexus()->record('orders', Order::class, ['id']);
        $this->assertTrue(Listener::migrated());

        $statements = $this->statementsOf(fn () => $this->order());

        $this->assertCount(2, $statements);
        $this->assertStringStartsWith('insert into', $statements[0]);
        $this->assertMatchesRegularExpression('/^select \* from .plexus_listeners. where .kind. = \? and .source. = \?/', $statements[1]);
    }

    // Fails without: handle() leaving out a flow with no active version
    public function test_a_flow_deactivated_since_its_row_was_written_gets_nothing(): void
    {
        Exceptions::fake();
        $flow = $this->listening();
        Flow::query()->whereKey($flow->getKey())->update(['active_version_id' => null]);

        $this->order();

        $this->assertNothingStarted();
        $this->assertNothingRecorded($flow);
        Exceptions::assertNothingReported();
    }

    /** A flow that listens to the runs Plexus itself stores. */
    private function listeningToRuns(): Flow
    {
        $this->plexus()->record('runs', Run::class, ['id', 'status']);

        return $this->flowAt(['type' => 'trigger.record', 'config' => ['record' => 'runs', 'on' => ['created']]], 'on', 'on-runs');
    }

    // Fails without: hear() leaving out the run that the handling itself stores
    public function test_a_flow_that_listens_to_plexus_own_runs_gets_one_run_for_one_created(): void
    {
        $flow = $this->listeningToRuns();
        $this->flowThat('plain');

        $plain = $this->plexus()->queue('plain', []);

        $this->assertSame([$plain->getKey()], array_map(fn (Run $run) => $run->input['fields']['id'], $this->runs($flow)));
        $this->playAll();
        $this->assertCount(2, $this->runs());
    }

    // Fails without: handle() giving ask() the firing's origin, whose depth ends what the flow would go on starting
    public function test_a_flow_that_listens_to_plexus_own_runs_and_starts_one_ends_at_the_chains_bound(): void
    {
        config(['plexus.chain.max_depth' => 2]);
        $flow = $this->listeningToRuns();
        $this->flowThat('plain');
        $this->theNodeDoes(fn () => $this->plexus()->run('plain', []));

        $this->plexus()->queue('plain', []);
        $this->playAll();

        $this->assertSame([0, 1, 2], array_map(fn (Run $run) => $this->originOf($run)[1], $this->runs($flow)));
    }
}
