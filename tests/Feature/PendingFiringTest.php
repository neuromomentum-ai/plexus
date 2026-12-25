<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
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
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\OrderPaid;
use NeuroMomentum\Plexus\Tests\Support\ReadsStoredJson;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Fired;
use NeuroMomentum\Plexus\Triggers\Pending;
use NeuroMomentum\Plexus\Triggers\Trigger;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** The events of one subject within the window of a trigger that gathers: one firing that waits, or one recorded. */
class PendingFiringTest extends TestCase
{
    use ClosureFlow;
    use ListeningFlow;
    use ReadsStoredJson;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->travelTo('2026-12-13 08:00:20');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    /** An order the application made with no event raised. */
    private function orderUnheard(array $attributes = []): Order
    {
        $this->makeOrdersTable();

        return Order::withoutEvents(fn () => Order::create($attributes + ['status' => 'open', 'total' => 129.5]));
    }

    /** Registers the event `order-paid` anew, its subject the order's status; its trigger stays the same one. */
    private function gatherByStatus(): void
    {
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total], null, fn (OrderPaid $event) => $event->order->status);
    }

    /** Raises the event of an order with each of these statuses, one after another. */
    private function payOrdersOf(string ...$statuses): void
    {
        foreach ($statuses as $number => $status) {
            event(new OrderPaid(new Order(['status' => $status]), $number + 0.5));
        }
    }

    /** @return list<Firing> in the order stored */
    private function firings(?Flow $flow = null): array
    {
        return Firing::query()->when($flow !== null, fn ($firings) => $firings->where('flow_id', $flow->getKey()))->orderBy('id')->get()->all();
    }

    /** @return list<string> what each firing's record had as its status, in the order stored */
    private function statuses(): array
    {
        return array_map(fn (Firing $firing) => $firing->input['fields']['status'], $this->firings());
    }

    /** @return list<?int> */
    private function originOf(Firing|Run $row): array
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
        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
    }

    /** What a tick leaves as it takes the row: no later firing finds it by its key. */
    private function takenByATick(Firing $firing): void
    {
        Firing::query()->whereKey($firing->getKey())->update(['pending_key' => null]);
    }

    /** A firing of the flow's source with this subject, as the application's save would give it. */
    private function fired(string $subject, array $fields = []): Fired
    {
        return new Fired('record', 'orders', 'updated', $subject, ['record' => 'orders', 'fields' => $fields], null);
    }

    private function keep(Flow $flow, Fired $fired): void
    {
        (new Pending)->keep($flow, $flow->activeVersion, Trigger::of($flow->activeVersion), $fired);
    }

    /** A newer version of the flow, active, with another node after its trigger and these keys in the trigger's config. */
    private function activateAnother(Flow $flow, array $config = []): Version
    {
        $config += ['record' => 'orders', 'on' => ['created', 'updated'], 'coalesce_seconds' => 30];
        $next = Version::draft($flow, Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.record', 'config' => $config],
            ['id' => 'keep-too', 'type' => 'keeps'],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'keep-too']]], $this->app->make(Registry::class)));
        $next->activate();

        return $next;
    }

    private function oneAnHour(Flow $flow): void
    {
        $flow->update(['settings' => $flow->settings + ['limits' => [['name' => 'each', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]]]);
    }

    /** What a tick's sweep counted, less each 0 and no fault. */
    private function sweep(): array
    {
        return array_filter((new Pending)->sweep());
    }

    private function sweepAfterTheWindow(): array
    {
        $this->travel(30)->seconds();

        return $this->sweep();
    }

    /** Does $then once, before the first statement on the firings that begins with $verb is sent. */
    private function beforeTheFirst(string $verb, Closure $then): void
    {
        $done = false;
        DB::beforeExecuting(function (string $sql) use ($verb, $then, &$done) {
            if (! $done && preg_match("/^{$verb} .*plexus_firings/", $sql) === 1) {
                $done = true;
                $then();
            }
        });
    }

    /** The first run to be stored with SECRET-4711 throws, the value in its message. Answers what reads the exception. */
    private function theRunOfTheSecretFails(): Closure
    {
        $failed = null;
        DB::beforeExecuting(function (string $sql, array $bindings) use (&$failed) {
            if ($failed === null && preg_match('/^insert .*plexus_runs/', $sql) === 1 && str_contains(json_encode($bindings), 'SECRET-4711')) {
                throw $failed = new QueryException('testing', $sql, $bindings, new PDOException('Data too long.'));
            }
        });

        return function () use (&$failed): QueryException {
            return $failed;
        };
    }

    // Fails without: the budget asked again by QueuedRuns::ask() when a kept firing's window ends
    public function test_a_kept_firing_whose_chain_spent_its_budget_since_is_refused_when_its_window_ends(): void
    {
        config(['plexus.chain.budget' => 0.5]);
        $flow = $this->listening(coalesce: 30);
        $maker = $this->flowThat('maker');
        $starter = Run::create([
            'flow_id' => $maker->getKey(), 'version_id' => $maker->active_version_id, 'triggered_by' => 'manual',
            'status' => 'done', 'input' => [], 'cost_usd' => 0.1, 'started_at' => now(), 'finished_at' => now(),
        ]);
        $this->app->make(Playing::class)->during($starter, fn () => Order::create(['status' => 'open', 'total' => 129.5]));
        $this->assertCount(1, $this->firings($flow));
        $starter->update(['cost_usd' => 0.6]);

        $this->sweepAfterTheWindow();

        $this->assertSame([['refused', 'chain_budget']], Run::query()->where('flow_id', $flow->getKey())->get()->map(fn (Run $run) => [$run->status, $run->failure])->all());
        $this->assertSame(0, Firing::count());
    }

    // Fails without: handle() giving a gathered firing to Pending::keep(), which updates the row its subject has
    public function test_three_saves_of_one_record_within_the_window_keep_one_firing_and_ask_for_no_run(): void
    {
        $flow = $this->listening(coalesce: 30);

        $order = Order::create(['status' => 'open', 'total' => 129.5]);
        $this->travel(10)->seconds();
        $order->update(['status' => 'paid']);
        $this->travel(10)->seconds();
        $order->update(['status' => 'sent']);

        $firing = Firing::sole();
        $this->assertSame([
            $flow->getKey(), $flow->active_version_id, 'record', 'orders', 'updated', (string) $order->getKey(), 'pending',
            '2026-12-13 08:00:50', '2026-12-13 08:00:20', [null, 0, null],
        ], [
            $firing->flow_id, $firing->version_id, $firing->kind, $firing->source, $firing->event, $firing->subject, $firing->state,
            $firing->getRawOriginal('due_at'), $firing->getRawOriginal('created_at'), $this->originOf($firing),
        ]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $firing->pending_key);
        $this->assertSameStored([
            'record' => 'orders', 'event' => 'updated', 'key' => (string) $order->getKey(),
            'fields' => ['id' => $order->getKey(), 'status' => 'sent', 'total' => 129.5], 'changed' => ['status'],
        ], $firing->input);
        $this->assertNothingStarted();
        $this->assertSame(0, $this->watched($flow));
    }

    // Fails without: the subject in Pending::key()
    public function test_two_records_keep_a_firing_each(): void
    {
        $this->listening(coalesce: 30);

        $first = Order::create(['status' => 'open', 'total' => 1]);
        $second = Order::create(['status' => 'open', 'total' => 1]);
        $first->update(['status' => 'paid']);

        $this->assertSame([(string) $first->getKey(), (string) $second->getKey()], array_map(fn (Firing $firing) => $firing->subject, $this->firings()));
        $this->assertSame(['paid', 'open'], $this->statuses());
    }

    // Fails without: the flow's id in Pending::key(), and the flow asked of by waiting()
    public function test_two_flows_that_listen_to_one_record_keep_a_firing_each(): void
    {
        $first = $this->listening(coalesce: 30);
        $second = $this->listening(slug: 'second', coalesce: 30);

        $order = Order::create(['status' => 'open', 'total' => 1]);
        $order->update(['status' => 'paid']);

        $this->assertSame([$first->getKey(), $second->getKey()], array_map(fn (Firing $firing) => $firing->flow_id, $this->firings()));
        $this->assertSame([1, 1], [Pending::waiting($first), Pending::waiting($second)]);
    }

    // Fails without: an update that changed no row, the row being alike (MariaDB, MySQL), told from a row that is gone
    public function test_two_like_firings_keep_one_row_and_report_nothing(): void
    {
        Exceptions::fake();
        $this->listening(fields: ['id', 'status'], coalesce: 30);
        $order = $this->orderUnheard();

        $order->update(['note' => 'First.']);
        $sent = $this->statementsOf(fn () => $order->update(['note' => 'Second.']));

        Exceptions::assertNothingReported();
        // As the guide counts them, after the three that find the flow.
        $guide = in_array(DB::connection()->getDriverName(), ['mariadb', 'mysql'], true) ? 7 : 2;
        $ofPlexus = array_filter($sent, fn (string $sql) => preg_match('/\borders\b/', $sql) !== 1);
        $this->assertCount(3 + $guide, $ofPlexus, implode("\n", $ofPlexus));
        $this->assertSame(['open'], $this->statuses());
        $this->assertNothingStarted();
    }

    /** @return array<string, array{string, int}> the mode, and the statements of one firing on SQLite */
    public static function firingsWithNoWindow(): array
    {
        return ['on' => ['on', 5], 'trial' => ['trial', 6]];
    }

    // Fails without: the window asked for before anything is looked for or kept
    #[DataProvider('firingsWithNoWindow')]
    public function test_a_trigger_with_no_window_asks_at_once_as_before(string $mode, int $statements): void
    {
        $flow = $this->listening(mode: $mode);
        $order = Order::create(['status' => 'open', 'total' => 1]);

        $sent = $this->statementsOf(fn () => $order->update(['status' => 'paid']));

        $ofPlexus = array_values(array_filter($sent, fn (string $sql) => preg_match('/\borders\b/', $sql) !== 1));
        $read = $mode === 'trial' && DB::connection()->getDriverName() !== 'sqlite' ? 1 : 0;
        $this->assertCount($statements + $read, $ofPlexus, implode("\n", $ofPlexus));
        $this->assertSame($mode === 'on' ? [2, 0, 0] : [0, 2, 2], [Run::count(), Firing::count(), $this->watched($flow)]);
        $this->assertSame(0, Pending::waiting($flow));
    }

    // Fails without: no subject for a record whose key is empty, which the events of others would be gathered by
    #[DataProvider('modesThatHear')]
    public function test_records_without_a_key_are_not_gathered_as_one(string $mode): void
    {
        $this->makeOrdersTable();
        $this->plexus()->record('orders', OrderWithoutAKey::class, ['status']);
        $this->flowAt(['type' => 'trigger.record', 'config' => ['record' => 'orders', 'on' => ['created'], 'coalesce_seconds' => 30]], $mode, 'lines');

        foreach (['first', 'second'] as $status) {
            OrderWithoutAKey::create(['status' => $status, 'total' => 1]);
        }

        $kept = $mode === 'on' ? Run::query()->orderBy('id')->get() : collect($this->firings());
        $this->assertSame([['', 'first'], ['', 'second']], $kept->map(fn (Run|Firing $row) => [$row->input['key'], $row->input['fields']['status']])->all());
        $this->assertSame(0, Firing::query()->where('state', Firing::PENDING)->count());
    }

    /** @return array<string, array{string}> */
    public static function modesThatHear(): array
    {
        return ['a trigger that is on' => ['on'], 'one that only watches' => ['trial']];
    }

    // Fails without: an event gathered by the subject its closure answers, and asked at once where it answers none
    public function test_an_event_with_a_subject_is_gathered_and_one_without_is_asked_at_once(): void
    {
        $order = $this->orderUnheard();
        $this->listeningToEvent(subject: true, coalesce: 30);

        event(new OrderPaid($order, 12.5));
        event(new OrderPaid($order, 13.5));
        $this->assertNothingStarted();
        $this->assertSame([(string) $order->getKey(), null], [Firing::sole()->subject, Firing::sole()->event]);
        $this->assertSame(13.5, Firing::sole()->input['fields']['total']);

        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);
        event(new OrderPaid($order, 14.5));

        $this->assertSame([1, 14.5], [Firing::count(), Run::sole()->input['fields']['total']]);
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: record() putting a firing in the place of the one its subject has within the window, uncounted
    public function test_while_watching_the_events_of_one_window_are_one_recorded_firing_counted_once(): void
    {
        $flow = $this->listening(mode: 'trial', coalesce: 30);

        $order = Order::create(['status' => 'open', 'total' => 1]);
        $this->travel(10)->seconds();
        $order->update(['status' => 'paid']);
        $this->travel(19)->seconds();
        $order->update(['status' => 'sent']);

        $firing = Firing::sole();
        $this->assertSame(['updated', 'sent', '2026-12-13 08:00:20'], [$firing->event, $firing->input['fields']['status'], $firing->getRawOriginal('created_at')]);
        $this->assertSame(1, $this->watched($flow));

        $this->travel(1)->seconds();
        $order->update(['status' => 'void']);

        $this->assertSame(['sent', 'void'], $this->statuses());
        $this->assertSame([['trial', null, null], ['trial', null, null]], array_map(fn (Firing $firing) => [$firing->state, $firing->due_at, $firing->pending_key], $this->firings()));
        $this->assertSame(2, $this->watched($flow));
        $this->assertNothingStarted();
    }

    // Fails without: what was recorded before the counter began again left out of what a later firing replaces
    public function test_a_firing_recorded_before_the_count_began_again_keeps_its_place(): void
    {
        $flow = $this->listening(mode: 'trial', coalesce: 30);
        $order = Order::create(['status' => 'open', 'total' => 1]);
        $this->travel(5)->seconds();
        $this->giveMode($flow->activeVersion, 'on');
        $this->giveMode($flow->activeVersion, 'trial');

        $order->update(['status' => 'paid']);

        $this->assertSame(['open', 'paid'], $this->statuses());
        $this->assertSame(1, $this->watched($flow));
    }

    // Fails without: the subject compared in PHP (MariaDB and MySQL hold ABC and abc equal), past the newest like it
    public function test_the_counter_says_how_many_runs_on_would_start_for_subjects_that_differ_in_case_alone(): void
    {
        $flow = $this->listeningToEvent('trial', subject: true, coalesce: 30);
        $this->gatherByStatus();

        $this->payOrdersOf('ABC', 'abc', 'ABC');

        $recorded = array_map(fn (Firing $firing) => [$firing->subject, $firing->input['fields']['total']], $this->firings());
        $this->assertSame([['ABC', 2.5], ['abc', 1.5]], $recorded);
        $this->assertSame(2, $this->watched($flow));

        $this->giveMode($flow->activeVersion, 'on');
        $this->payOrdersOf('ABC', 'abc', 'ABC');

        $this->assertSame(2, Pending::waiting($flow));
    }

    // Fails without: handle() leaving out a flow whose mode is off, whatever its window
    public function test_off_keeps_nothing(): void
    {
        $flow = $this->listening(mode: 'off', coalesce: 30);

        Order::create(['status' => 'open', 'total' => 1]);

        $this->assertSame([0, 0], [Firing::count(), $this->watched($flow)]);
        $this->assertNothingStarted();
    }

    // Fails without: Worker::works() asked before a firing is kept
    public function test_a_queue_that_would_play_inside_the_request_keeps_nothing_while_on(): void
    {
        $this->listening(coalesce: 30);
        config(['plexus.queue.connection' => 'sync']);

        Order::create(['status' => 'open', 'total' => 1]);

        $this->assertSame(0, Firing::count());
        $this->assertNothingStarted();
    }

    // Fails without: the origin's three columns among what a firing that waits is stored with
    public function test_a_record_saved_by_a_tool_keeps_the_run_being_played_as_the_firings_origin(): void
    {
        $this->listening(coalesce: 30);
        $this->flowThat('makes-an-order', fn () => Order::create(['status' => 'open', 'total' => 1]));

        $starter = $this->plexus()->run('makes-an-order', []);

        $this->assertSame([$starter->getKey(), 1, $starter->getKey()], $this->originOf(Firing::sole()));
    }

    // Fails without: the origin's three columns among what a later firing changes, null, 0 and null where it has none
    public function test_a_later_firing_puts_its_own_origin_in_the_rows_place(): void
    {
        $this->listening(coalesce: 30);
        $order = Order::create(['status' => 'open', 'total' => 1]);
        $this->flowThat('pays-it', fn () => $order->update(['status' => 'paid']));

        $starter = $this->plexus()->run('pays-it', []);
        $this->assertSame([$starter->getKey(), 1, $starter->getKey()], $this->originOf(Firing::sole()));

        $order->update(['status' => 'sent']);
        $this->assertSame([null, 0, null], $this->originOf(Firing::sole()));
    }

    // Fails without: the version among what a later firing changes
    public function test_a_later_firing_puts_the_version_that_heard_it_in_the_rows_place(): void
    {
        $flow = $this->listening(coalesce: 30);
        $order = Order::create(['status' => 'open', 'total' => 1]);
        $next = $this->activateAnother($flow);

        $order->update(['status' => 'paid']);

        $this->assertSame([$next->getKey(), ['paid']], [Firing::sole()->version_id, $this->statuses()]);
    }

    // Fails without: the key stored with the row, which the unique index holds to one
    public function test_a_second_row_of_one_key_is_never_made(): void
    {
        $flow = $this->listening(coalesce: 30);

        $this->keep($flow, $this->fired('7', ['status' => 'open']));
        $this->keep($flow, $this->fired('7', ['status' => 'paid']));

        $firing = Firing::sole();
        $this->assertSame(['paid', Pending::key($flow, '7')], [$firing->input['fields']['status'], $firing->pending_key]);
        $this->assertSame(0, Firing::query()->insertOrIgnore(Arr::except($firing->getAttributes(), ['id'])));
        $this->assertSame(1, Firing::count());
    }

    // Fails without: keep() making a row where no row has the key
    public function test_a_firing_after_the_row_was_taken_begins_a_new_window(): void
    {
        $flow = $this->listening(coalesce: 30);
        $this->keep($flow, $this->fired('7', ['status' => 'open']));
        $this->takenByATick(Firing::sole());
        $this->travel(5)->seconds();

        $this->keep($flow, $this->fired('7', ['status' => 'paid']));

        $this->assertSame(['open', 'paid'], $this->statuses());
        $this->assertSame(['2026-12-13 08:00:50', '2026-12-13 08:00:55'], array_map(fn (Firing $firing) => $firing->getRawOriginal('due_at'), $this->firings()));
    }

    // Fails without: the row asked for by its key and its state alone, whether or not its time has passed
    public function test_a_firing_takes_the_place_of_one_whose_time_has_passed_and_that_no_tick_has_taken(): void
    {
        $order = $this->orderUnheard();
        $this->listening(coalesce: 30);
        $order->update(['status' => 'paid']);
        $this->travel(45)->seconds();

        $order->update(['status' => 'sent']);

        $this->assertSame([['sent'], '2026-12-13 08:00:50'], [$this->statuses(), Firing::sole()->getRawOriginal('due_at')]);
    }

    // Fails without: due_at brought forward by a later firing that is due sooner, and by no other
    public function test_an_event_of_a_version_with_a_shorter_window_does_not_wait_out_the_longer_one(): void
    {
        $flow = $this->listening(coalesce: 3600);
        $order = Order::create(['status' => 'open', 'total' => 1]);
        $due = [];
        foreach ([5, 5, 60] as $seconds) {
            $this->giveMode($this->activateAnother($flow, ['coalesce_seconds' => $seconds]), 'on');
            $this->travel(2)->seconds();
            $order->update(['note' => "Within {$seconds}, at ".now()->toTimeString()]);
            $due[] = Firing::sole()->getRawOriginal('due_at');
        }

        $this->assertSame(array_fill(0, 3, '2026-12-13 08:00:27'), $due);
    }

    // Fails without: the last question of keep() a locking read, which sees past the snapshot of a transaction
    public function test_a_like_firing_another_session_committed_since_the_snapshot_is_a_firing_kept(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Only MariaDB and MySQL count a row that holds the same values as not changed.');
        }
        $flow = $this->listening(coalesce: 30);
        $fired = $this->fired('7', ['status' => 'open']);
        $row = Firing::of($flow, $flow->activeVersion, $fired)->fill(['state' => 'pending', 'due_at' => now()->addSeconds(30), 'pending_key' => Pending::key($flow, '7')])
            ->setCreatedAt(now())->getAttributes();

        // The flow is in this test's transaction alone, so the other session does not ask for it.
        config(['database.connections.another' => DB::connection()->getConfig()]);
        $another = DB::connection('another');
        $another->statement('set foreign_key_checks = 0');
        $another->table('plexus_firings')->insert($row);
        $this->beforeApplicationDestroyed(function () use ($another, $row) {
            // It holds the row until then.
            DB::rollBack();
            $another->table('plexus_firings')->where('pending_key', $row['pending_key'])->delete();
            $another->disconnect();
        });
        $this->assertSame(0, Firing::count());

        $this->keep($flow, $fired);

        $this->assertSame(1, Firing::query()->sharedLock()->get()->count());
    }

    // Fails without: the question of keep() left to the second round, so that a row another firing made just before the insert is replaced
    public function test_a_row_another_firing_makes_just_before_the_insert_ends_with_the_values_of_this_one(): void
    {
        $flow = $this->listening(coalesce: 30);
        $other = Firing::of($flow, $flow->activeVersion, $this->fired('7', ['status' => 'open']))
            ->fill(['state' => Firing::PENDING, 'due_at' => now('UTC')->addSeconds(30), 'pending_key' => Pending::key($flow, '7')]);
        $row = $other->setCreatedAt($other->freshTimestamp())->getAttributes();
        $made = false;
        DB::beforeExecuting(function (string $sql) use ($row, &$made) {
            if ($made || ! str_starts_with($sql, 'insert')) {
                return;
            }
            $made = true;
            Firing::query()->insert($row);
        });

        $this->keep($flow, $this->fired('7', ['status' => 'paid']));

        $this->assertTrue($made);
        $this->assertSame(['paid'], $this->statuses());
    }

    // Fails without: a third round of update and insert once the question of keep() found the row gone
    public function test_a_row_a_tick_takes_before_the_question_of_keep_is_begun_again(): void
    {
        $flow = $this->listening(coalesce: 30);
        $this->keep($flow, $this->fired('7', ['status' => 'open']));
        $row = Arr::except(Firing::sole()->getAttributes(), ['id']);
        // Until keep() asks whether the row is there, no update changes it and no insert makes it, as on MariaDB and
        // MySQL where a like one stands; the tick takes it just before the question.
        $asked = $answering = false;
        DB::beforeExecuting(function (string $sql) use ($row, &$asked, &$answering) {
            if ($asked || $answering || ! str_contains($sql, 'plexus_firings')) {
                return;
            }
            $answering = true;
            str_starts_with($sql, 'insert') ? Firing::query()->insert($row) : Firing::query()->update(['pending_key' => null]);
            $asked = str_starts_with($sql, 'select');
            $answering = false;
        });

        $this->keep($flow, $this->fired('7', ['status' => 'paid']));

        $this->assertTrue($asked);
        $this->assertSame('paid', Firing::query()->where('pending_key', Pending::key($flow, '7'))->sole()->input['fields']['status']);
    }

    // Fails without: the subject hashed in Pending::key(), and hashed whole though its column keeps 191 characters
    public function test_a_subject_of_191_characters_has_a_key_that_fits_and_a_longer_one_is_told_by_the_whole_of_it(): void
    {
        $flow = $this->listening(coalesce: 30);
        $subject = str_repeat('ą', 191);

        foreach ([$subject, $subject.'a', $subject.'b'] as $one) {
            $this->keep($flow, $this->fired($one));
        }

        $this->assertSame([$subject, $subject, $subject], array_map(fn (Firing $firing) => $firing->subject, $this->firings()));
        $this->assertSame([64, 64, 64], array_map(fn (Firing $firing) => strlen($firing->pending_key), $this->firings()));
    }

    // Fails without: due_at written in UTC, whatever the application's timezone
    public function test_the_time_a_firing_is_due_is_kept_in_utc_under_another_timezone(): void
    {
        config(['app.timezone' => 'Europe/Vilnius']);
        date_default_timezone_set('Europe/Vilnius');
        $this->travelTo('2026-12-13 10:00:20');
        $this->listening(coalesce: 30);

        Order::create(['status' => 'open', 'total' => 1]);

        $this->assertSame('2026-12-13 08:00:50', Firing::sole()->getRawOriginal('due_at'));
    }

    // Fails without: the trim asking for the firings in trial alone
    public function test_a_firing_that_waits_is_not_among_the_hundred_kept_and_the_trim_leaves_it(): void
    {
        $flow = $this->listening(coalesce: 30);
        $this->giveMode($flow->activeVersion, 'trial');
        $this->keep($flow, $this->fired('7'));
        $pending = Firing::sole();

        for ($time = 0; $time < 105; $time++) {
            Order::create(['status' => 'open', 'total' => 1]);
        }

        $this->assertSame('pending', $pending->fresh()?->state);
        $this->assertSame([100, 1], [Firing::query()->where('state', 'trial')->count(), Pending::waiting($flow)]);
        $this->assertSame(105, $this->watched($flow));
    }

    // Fails without: waitingOf() grouping the firings that wait by their flow, in one statement for all the flows
    public function test_waiting_of_counts_by_flow_in_one_statement(): void
    {
        $two = $this->listening(coalesce: 30);
        $this->keep($two, $this->fired('1'));
        $this->keep($two, $this->fired('2'));
        $one = $this->listening(slug: 'one', coalesce: 30);
        $this->keep($one, $this->fired('1'));
        $none = $this->listening(mode: 'trial', slug: 'none', coalesce: 30);
        $this->keep($none, $this->fired('1'));
        Firing::query()->where('flow_id', $none->getKey())->update(['state' => 'trial']);
        $unasked = $this->listening(slug: 'unasked', coalesce: 30);
        $this->keep($unasked, $this->fired('1'));
        $sent = 0;
        DB::listen(function () use (&$sent) {
            $sent++;
        });

        $waiting = Pending::waitingOf([$two->getKey(), $one->getKey(), $none->getKey()]);

        ksort($waiting);
        $this->assertSame([[$two->getKey() => 2, $one->getKey() => 1], 1], [$waiting, $sent]);
        $this->assertSame([[], 1], [Pending::waitingOf([]), $sent]);
    }

    // Fails without: the trigger's conditions asked before a firing is kept
    public function test_conditions_are_asked_before_a_firing_is_kept(): void
    {
        $order = $this->orderUnheard();
        $this->listening(when: [['field' => 'status', 'equals' => 'paid']], coalesce: 30);

        $order->update(['status' => 'new']);
        $this->assertSame(0, Firing::count());

        $order->update(['status' => 'paid']);
        $order->update(['status' => 'void']);
        $this->assertSame(['paid'], $this->statuses());
    }

    // Fails without: `input` encoded by the model, for the row made and for the one changed, as a firing in trial is
    public function test_the_input_is_stored_as_the_model_stores_it_whichever_way_it_is_written(): void
    {
        $flow = $this->listening(coalesce: 30);

        foreach ([12.0, 13.0] as $total) {
            $fired = $this->fired('7', ['total' => $total, 'tags' => [], 'note' => 'Žalia "arbata"/kava', 'of' => ['b' => null, 'a' => [1, 2.0]]]);
            $this->keep($flow, $fired);

            $kept = Firing::query()->where('state', 'pending')->sole();
            $byTheModel = Firing::create(['input' => $fired->input, 'state' => 'trial'] + $kept->only(['flow_id', 'version_id', 'kind', 'source']));
            $this->assertSame($this->raw('plexus_firings', $byTheModel->getKey(), 'input'), $this->raw('plexus_firings', $kept->getKey(), 'input'));
            $this->assertSameStored($fired->input, $kept->input);
        }
    }

    // Fails without: the exception of keep() where no row can be changed or made, and #[\SensitiveParameter] on its way
    public function test_a_firing_that_could_not_be_kept_is_reported_with_no_value_of_the_host(): void
    {
        Exceptions::fake();
        $flow = $this->listening(fields: ['id', 'secret'], coalesce: 30);
        $order = $this->orderUnheard(['secret' => 'SECRET-4711']);
        $this->keep($flow, $this->fired((string) $order->getKey()));
        Firing::query()->update(['state' => 'unknown']);
        $ignored = ini_set('zend.exception_ignore_args', '0');
        try {
            $order->update(['status' => 'paid']);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }

        $this->assertCount(1, Exceptions::reported());
        $reported = Exceptions::reported()[0];
        $this->assertSame('The firing of orders could not be kept.', $reported->getMessage());
        $calls = array_filter($reported->getTrace(), fn (array $call) => str_starts_with($call['class'] ?? '', 'NeuroMomentum\\Plexus\\') && ! str_contains($call['class'], '\\Tests\\'));
        $this->assertContains('keep', array_column($calls, 'function'));
        $given = array_filter(array_merge(...array_column($calls, 'args')), fn (mixed $value) => is_array($value) || $value instanceof Fired);
        $this->assertStringNotContainsString('SECRET-4711', json_encode(array_values($given), JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** @return array<string, array{string, string}> the mode, and how the statement that fails begins */
    public static function failingStatements(): array
    {
        return ['made' => ['on', 'insert'], 'changed' => ['on', 'update'], 'changed while watching' => ['trial', 'update']];
    }

    // Fails without: what a statement of a gathered firing throws going out through Firings::report()
    #[DataProvider('failingStatements')]
    public function test_a_statement_that_fails_puts_no_field_of_the_record_in_the_report(string $mode, string $statement): void
    {
        Exceptions::fake();
        $order = $this->orderUnheard();
        $this->listening(fields: ['id', 'secret'], mode: $mode, coalesce: 30);
        if ($statement === 'update') {
            $order->update(['status' => 'paid']);
        }
        $failed = null;
        DB::beforeExecuting(function (string $sql, array $bindings) use ($statement, &$failed) {
            if (preg_match("/^{$statement} .*plexus_firings/", $sql) === 1) {
                throw $failed = new QueryException('testing', $sql, $bindings, new PDOException('Data too long.'));
            }
        });

        $order->update(['secret' => 'SECRET-4711']);

        $this->assertStringContainsString('SECRET-4711', $failed->getMessage());
        $this->assertCount(1, Exceptions::reported());
        $this->assertStringNotContainsString('SECRET-4711', (string) Exceptions::reported()[0]);
        $this->assertNothingStarted();
    }

    // Fails without: sweep() asking for the run of a firing whose time has passed, and deleting the firing
    public function test_a_firing_whose_time_has_passed_gets_one_queued_run(): void
    {
        $flow = $this->listening(coalesce: 30);
        $order = Order::create(['status' => 'open', 'total' => 129]);
        $order->update(['status' => 'paid']);
        $firing = Firing::sole();

        $this->assertSame(['started' => 1], $this->sweepAfterTheWindow());

        $run = Run::sole();
        $this->assertSame(
            [$flow->getKey(), $flow->active_version_id, 'queued', 'record', 'record:orders', "firing:{$firing->getKey()}"],
            [$run->flow_id, $run->version_id, $run->status, $run->triggered_by, $run->caller, $run->request_key],
        );
        $this->assertSameStored($firing->input, $run->input);
        $this->assertSame('paid', $run->input['fields']['status']);
        Queue::assertPushed(RunQueued::class, 1);
        $this->assertSame(0, Firing::count());
    }

    // Fails without: due_at asked of the rows, and compared in UTC whatever the application's timezone
    public function test_one_whose_time_has_not_passed_is_left(): void
    {
        config(['app.timezone' => 'Europe/Vilnius']);
        date_default_timezone_set('Europe/Vilnius');
        $this->travelTo('2026-12-13 10:00:20');
        $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);

        $this->travelTo('2026-12-13 10:00:49');
        $this->assertSame([], $this->sweep());
        $this->assertSame(1, Firing::count());
        $this->assertNothingStarted();

        $this->travelTo('2026-12-13 10:00:50');
        $this->assertSame(['started' => 1], $this->sweep());
    }

    // Fails without: the firing deleted once its run was asked for
    public function test_two_sweeps_ask_once(): void
    {
        $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);

        $this->assertSame([['started' => 1], []], [$this->sweepAfterTheWindow(), $this->sweep()]);

        $this->assertSame(1, Run::count());
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: the firing read again once its key is null, and the time asked of the row that has the key
    public function test_a_tick_that_finds_the_firing_taken_by_another_does_and_counts_nothing(): void
    {
        $flow = $this->listening(coalesce: 30);
        $this->keep($flow, $this->fired('7', ['status' => 'open']));
        $other = null;
        $this->beforeTheFirst('update', function () use ($flow, &$other) {
            $other = $this->sweep();
            $this->keep($flow, $this->fired('7', ['status' => 'paid']));
        });

        $this->assertSame([], $this->sweepAfterTheWindow());

        $this->assertSame([['started' => 1], 1], [$other, Run::count()]);
        $begun = Firing::sole();
        $this->assertSame(['paid', Pending::key($flow, '7')], [$begun->input['fields']['status'], $begun->pending_key]);
    }

    /** @return array<string, array{string, ?int}> the mode and the window */
    public static function triggersThatKeep(): array
    {
        return ['recorded' => ['trial', null], 'recorded, with a window' => ['trial', 30], 'kept to wait' => ['on', 30]];
    }

    // Fails without: the insert sent where the locking read found no flow, which tells that the event was lost
    #[DataProvider('triggersThatKeep')]
    public function test_an_event_whose_flow_is_deleted_meanwhile_is_reported_and_not_kept(string $mode, ?int $coalesce): void
    {
        Exceptions::fake();
        $flow = $this->listening(mode: $mode, coalesce: $coalesce);
        $deleted = false;
        DB::listen(function (QueryExecuted $query) use ($flow, &$deleted) {
            if (! $deleted && preg_match('/^select .*plexus_versions/', $query->sql) === 1) {
                $deleted = true;
                DB::table('plexus_flows')->delete($flow->getKey());
            }
        });

        Order::create(['status' => 'open', 'total' => 1]);

        $this->assertTrue($deleted);
        $this->assertCount(1, Exceptions::reported());
        // MariaDB and MySQL ignore the foreign key that fails too, where an insert ignores the key that is taken.
        $this->assertMatchesRegularExpression(
            $mode === 'on' && in_array(DB::connection()->getDriverName(), ['mariadb', 'mysql'], true)
                ? '/^The firing of orders could not be kept\.$/'
                : '/^A database statement failed .*: insert (or ignore )?into .plexus_firings. /',
            Exceptions::reported()[0]->getMessage(),
        );
        $this->assertSame(0, Firing::count());
    }

    /** Gives Plexus a SQLite file of its own, outside the test's transaction. Answers a second connection to it. */
    private function onAFile(): Connection
    {
        $file = tempnam(sys_get_temp_dir(), 'plexus');
        $sqlite = ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true, 'journal_mode' => 'WAL', 'busy_timeout' => 1000];
        config(['database.connections.plexus_file' => $sqlite, 'database.connections.plexus_writer' => $sqlite, 'plexus.connection' => 'plexus_file']);
        $this->beforeApplicationDestroyed(function () use ($file) {
            DB::purge('plexus_file');
            DB::purge('plexus_writer');
            array_map('unlink', array_filter([$file, "{$file}-wal", "{$file}-shm"], 'is_file'));
        });
        $this->artisan('migrate', ['--database' => 'plexus_file'])->assertExitCode(0);

        return DB::connection('plexus_writer');
    }

    // Fails without: holding() reading no flow on SQLite, which refuses at once a write after an outdated read
    #[DataProvider('triggersThatKeep')]
    public function test_an_event_is_kept_on_sqlite_where_another_connection_writes_just_before_its_insert(string $mode, ?int $coalesce): void
    {
        $this->assertKeptWhereAnotherWritesJustBefore($this->onAFile(), $mode, $coalesce);
    }

    // Fails without: the drivers whose flow's row is read first named, so that a driver of another name reads nothing
    public function test_an_event_is_kept_on_a_driver_of_the_hosts_own_name_as_on_sqlite(): void
    {
        $writer = $this->onAFile();
        (fn () => $this->config['driver'] = 'libsql')->call(DB::connection('plexus_file'));

        $this->assertKeptWhereAnotherWritesJustBefore($writer, 'trial', null);
    }

    /** An order saved where $writer, another connection to Plexus's file, writes just before the firing's insert. */
    private function assertKeptWhereAnotherWritesJustBefore(Connection $writer, string $mode, ?int $coalesce): void
    {
        Exceptions::fake();
        $this->listening(mode: $mode, coalesce: $coalesce);
        $written = false;
        DB::connection('plexus_file')->beforeExecuting(function (string $sql) use ($writer, &$written) {
            if (! $written && preg_match('/^insert .*plexus_firings/', $sql) === 1) {
                $written = $writer->table('plexus_flows')->insert(['slug' => 'other', 'name' => 'Other', 'settings' => '{}']);
            }
        });

        Order::create(['status' => 'open', 'total' => 1]);

        $this->assertSame([], array_map(fn (\Throwable $fault) => $fault->getMessage(), Exceptions::reported()));
        $this->assertTrue($written);
        $this->assertSame(1, Firing::count());
    }

    // Fails without: the count outside the transaction of the insert, whose fault would take the event with it
    public function test_a_recorded_event_that_could_not_be_counted_is_reported_and_stays_kept(): void
    {
        Exceptions::fake();
        $flow = $this->listening(mode: 'trial');
        DB::beforeExecuting(function (string $sql) {
            if (preg_match('/^update .*plexus_listeners/', $sql) === 1) {
                throw new RuntimeException('Not counted.');
            }
        });

        Order::create(['status' => 'open', 'total' => 1]);

        $this->assertSame(['Not counted.'], array_map(fn (\Throwable $fault) => $fault->getMessage(), Exceptions::reported()));
        $this->assertSame([1, 0], [Firing::count(), $this->watched($flow)]);
    }

    // Fails without: the trim outside that transaction: a fault of it is reported, and the event stays kept and counted
    public function test_a_recorded_event_stays_kept_and_counted_where_the_trim_throws(): void
    {
        Exceptions::fake();
        $flow = $this->listening(mode: 'trial');
        $this->beforeTheFirst('select', fn () => throw new RuntimeException('Not trimmed.'));

        Order::create(['status' => 'open', 'total' => 1]);

        $this->assertSame(['Not trimmed.'], array_map(fn (\Throwable $fault) => $fault->getMessage(), Exceptions::reported()));
        $this->assertSame([1, 1], [Firing::count(), $this->watched($flow)]);
    }

    // Fails without: the row taken by its key. Taken by its id it may deadlock with keep() on MariaDB and MySQL
    public function test_a_row_is_taken_by_its_key(): void
    {
        $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);

        $sent = $this->statementsOf(fn () => $this->sweepAfterTheWindow());

        $updates = $this->updatesOf($sent, 'plexus_firings');
        $this->assertCount(1, $updates);
        $this->assertMatchesRegularExpression('/ where ["`]?pending_key["`]? = /', $updates[0]);
    }

    // Fails without: a row that was not taken left alone: its key is there, and a later firing may have its place
    public function test_a_row_another_tick_put_off_meanwhile_is_left_to_wait(): void
    {
        $flow = $this->listening(coalesce: 30);
        $this->keep($flow, $this->fired('7'));
        $this->beforeTheFirst('update', fn () => Firing::query()->update(['due_at' => '2026-12-13 08:05:50']));

        $this->assertSame([], $this->sweepAfterTheWindow());

        $this->assertSame([Pending::key($flow, '7'), 0], [Firing::sole()->pending_key, Run::count()]);
    }

    // Fails without: the run's key, and a key of the row that is null already (MariaDB, MySQL) told from a row gone
    public function test_a_row_a_dead_tick_had_taken_is_asked_once_more_and_makes_no_second_run(): void
    {
        $flow = $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);
        $firing = Firing::sole();
        $this->takenByATick($firing);
        $run = $this->app->make(QueuedRuns::class)->ask($flow, $firing->input, 'record', 'record:orders', key: "firing:{$firing->getKey()}");

        $this->assertSame(['started' => 1], $this->sweepAfterTheWindow());

        $this->assertTrue(Run::sole()->is($run));
        Queue::assertPushed(RunQueued::class, 1);
        $this->assertSame(0, Firing::count());
    }

    // Fails without: Mode::set() dropping what waits once the mode is off
    public function test_off_and_on_again_within_the_window_starts_nothing(): void
    {
        $flow = $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);

        $this->giveMode($flow->activeVersion, 'off');
        $this->assertSame(0, Firing::count());
        $this->giveMode($flow->activeVersion, 'on');

        $this->assertSame([], $this->sweepAfterTheWindow());
        $this->assertNothingStarted();
    }

    // Fails without: Mode::set() recording what waits once the trigger only watches, its key let go for a later firing
    public function test_watching_and_on_again_within_the_window_records_the_firing_and_starts_nothing(): void
    {
        $flow = $this->listening(coalesce: 30);
        $order = Order::create(['status' => 'open', 'total' => 1]);
        $waiting = Firing::sole();
        $this->travel(10)->seconds();

        $this->giveMode($flow->activeVersion, 'trial');
        $kept = $waiting->fresh();
        $this->assertSame(
            ['trial', null, null, '2026-12-13 08:00:30', 1],
            [$kept->state, $kept->pending_key, $kept->due_at, $kept->getRawOriginal('created_at'), $this->watched($flow)],
        );
        $this->assertSameStored($waiting->input, $kept->input);
        $this->giveMode($flow->activeVersion, 'on');

        $this->assertSame([], $this->sweepAfterTheWindow());
        $this->assertNothingStarted();

        $order->update(['status' => 'paid']);
        $this->assertSame(['trial', 'pending'], array_map(fn (Firing $firing) => $firing->state, $this->firings()));
    }

    // Fails without: the marks compared, one statement for the rows of each end, and a row that a tick had taken settled too
    public function test_watching_records_at_once_all_that_its_own_trigger_heard_and_drops_the_rest(): void
    {
        $flow = $this->listening(coalesce: 30);
        $second = $this->listening(slug: 'second', coalesce: 30);
        $this->keep($flow, $this->fired('of another trigger'));
        $paid = $this->activateAnother($flow, ['when' => [['field' => 'status', 'equals' => 'paid']]]);
        $this->giveMode($paid, 'on');
        $flow = $flow->fresh();
        foreach (['1', '2', '3', '4'] as $subject) {
            $this->keep($flow, $this->fired($subject));
        }
        $this->takenByATick($this->firings($flow)[4]);
        $this->keep($second, $this->fired('1'));

        $sent = $this->statementsOf(fn () => $this->giveMode($paid, 'trial'));

        $this->assertSame([['1', 'trial'], ['2', 'trial'], ['3', 'trial'], ['4', 'trial']], array_map(fn (Firing $firing) => [$firing->subject, $firing->state], $this->firings($flow)));
        $this->assertSame([4, 1], [$this->watched($flow), Pending::waiting($second)]);
        $this->assertCount(2, $this->updatesOf($sent, 'plexus_firings'), implode("\n", $sent));
    }

    // Fails without: what waits settled after the outermost commit, when the write no longer holds the flow's row
    public function test_what_waits_is_left_until_the_transaction_around_the_mode_is_committed(): void
    {
        $flow = $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);

        try {
            DB::transaction(function () use ($flow) {
                $this->giveMode($flow->activeVersion, 'off');
                throw new RuntimeException('The application went back.');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame(1, Pending::waiting($flow));

        DB::transaction(function () use ($flow) {
            $this->giveMode($flow->activeVersion, 'off');
            $this->assertSame(1, Pending::waiting($flow));
        });
        $this->assertSame(0, Pending::waiting($flow));
    }

    // Fails without: the catch around what is done with the rows, which tells the fault without a value and keeps the mode
    public function test_a_fault_as_what_waits_is_dropped_is_reported_and_the_mode_stands(): void
    {
        Exceptions::fake();
        $flow = $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);
        $key = Firing::sole()->pending_key;
        DB::beforeExecuting(function (string $sql, array $bindings) {
            if (preg_match('/^delete .*plexus_firings/', $sql) === 1) {
                throw new QueryException('testing', $sql, $bindings, new PDOException('The table is locked.'));
            }
        });

        $this->giveMode($flow->activeVersion, 'off');

        $this->assertSame(['off', 1], [$flow->fresh()->setting('trigger.mode'), Pending::waiting($flow)]);
        $this->assertCount(1, Exceptions::reported());
        $this->assertStringContainsString('delete from', Exceptions::reported()[0]->getMessage());
        $this->assertStringNotContainsString($key, (string) Exceptions::reported()[0]);
    }

    // Fails without: the mode asked as the firing is due, before the queue is asked of
    public function test_a_trigger_turned_off_in_the_meantime_starts_nothing(): void
    {
        $flow = $this->listening(coalesce: 30);
        $this->giveMode($flow->activeVersion, 'off');
        // Heard while the trigger was on, and kept just after it was turned off.
        $this->keep($flow, $this->fired('7'));
        config(['plexus.queue.connection' => 'sync']);

        $this->assertSame(['dropped' => 1], $this->sweepAfterTheWindow());

        $this->assertNothingStarted();
        $this->assertSame([0, 0], [Firing::count(), $this->watched($flow)]);
    }

    // Fails without: the row made a trial firing of now, then counted and the kept trimmed as Firings::record() does
    public function test_one_set_to_watching_records_the_firing_and_counts_it(): void
    {
        $flow = $this->listening(mode: 'trial', coalesce: 30);
        for ($time = 0; $time < 100; $time++) {
            Order::create(['status' => 'first', 'total' => 1]);
        }
        $this->giveMode($flow->activeVersion, 'on');
        $next = $this->activateAnother($flow);
        $this->giveMode($next, 'trial');
        // Heard by the version before while the trigger was on, and kept just after it was set to watch.
        $this->keep($flow, $this->fired('7', ['status' => 'open']));
        $waiting = Firing::query()->where('state', 'pending')->sole();

        $this->assertSame(['recorded' => 1], $this->sweepAfterTheWindow());

        $kept = $waiting->fresh();
        $this->assertSame(
            ['trial', null, null, '2026-12-13 08:00:50', $next->getKey()],
            [$kept->state, $kept->pending_key, $kept->due_at, $kept->getRawOriginal('created_at'), $kept->version_id],
        );
        $this->assertSameStored($waiting->input, $kept->input);
        $this->assertSame([100, 1], [Firing::count(), $this->watched($flow)]);
        $this->assertNothingStarted();
    }

    // Fails without: the mark of the trigger that heard the event compared with the active one's
    public function test_another_version_with_other_conditions_drops_the_row_though_its_trigger_was_turned_on(): void
    {
        $flow = $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);
        $this->giveMode($this->activateAnother($flow, ['when' => [['field' => 'status', 'equals' => 'paid']]]), 'on');

        $this->assertSame(['dropped' => 1], $this->sweepAfterTheWindow());

        $this->assertNothingStarted();
        $this->assertSame(0, Firing::count());
    }

    // Fails without: the same comparison, where the trigger that listens now names another record
    public function test_a_version_that_listens_to_another_record_drops_the_row(): void
    {
        $flow = $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);
        $this->plexus()->record('bills', Order::class, ['id']);
        $this->giveMode($this->activateAnother($flow, ['record' => 'bills']), 'on');

        $this->assertSame(['dropped' => 1], $this->sweepAfterTheWindow());

        $this->assertNothingStarted();
        $this->assertSame(0, Firing::count());
    }

    // Fails without: Mode::of(), which compares the fields registered now with the version's
    public function test_other_registered_fields_in_the_meantime_record_and_start_nothing(): void
    {
        $flow = $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);
        $this->plexus()->record('orders', Order::class, ['id', 'status', 'total', 'note']);

        $this->assertSame(['recorded' => 1], $this->sweepAfterTheWindow());

        $this->assertNothingStarted();
        $this->assertSame(['trial', 1], [Firing::sole()->state, $this->watched($flow)]);
    }

    // Fails without: a firing dropped where its flow has no active version
    public function test_a_flow_with_no_active_version_drops_the_row(): void
    {
        $flow = $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);
        Flow::query()->whereKey($flow->getKey())->update(['active_version_id' => null]);

        $this->assertSame(['dropped' => 1], $this->sweepAfterTheWindow());

        $this->assertSame(0, Firing::count());
        $this->assertNothingStarted();
    }

    // Fails without: the row taken first, and what becomes of it decided on the row and the flow as they then are
    public function test_a_firing_of_a_version_activated_before_the_row_is_taken_gets_its_run(): void
    {
        $flow = $this->listening(coalesce: 30);
        $this->keep($flow, $this->fired('7', ['status' => 'open']));
        $next = null;
        $this->beforeTheFirst('update', function () use ($flow, &$next) {
            $next = $this->activateAnother($flow, ['on' => ['updated']]);
            $this->giveMode($next, 'on');
            $this->keep($next->flow()->first(), $this->fired('7', ['status' => 'paid']));
        });

        $this->assertSame(['started' => 1], $this->sweepAfterTheWindow());

        $this->assertSame([$next->getKey(), 'paid'], [Run::sole()->version_id, Run::sole()->input['fields']['status']]);
        $this->assertSame(0, Firing::count());
    }

    // Fails without: the active version's run asked for where its trigger is the one that heard the event
    public function test_a_new_version_with_the_same_trigger_is_what_runs(): void
    {
        $flow = $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);
        $next = $this->activateAnother($flow);

        $this->assertSame(['started' => 1], $this->sweepAfterTheWindow());

        $this->assertSame($next->getKey(), Run::sole()->version_id);
    }

    // Fails without: the refusal's key of the caller, the reason and the minute, and `refused` counting what is stored
    public function test_five_due_firings_under_a_rate_limit_leave_one_refused_row_and_no_pending_row(): void
    {
        $this->oneAnHour($this->listening(coalesce: 30));
        foreach (['queued', 'first', 'second', 'third', 'fourth'] as $status) {
            Order::create(['status' => $status, 'total' => 1]);
        }

        $this->assertSame(['started' => 1, 'refused' => 1], $this->sweepAfterTheWindow());

        $runs = Run::query()->orderBy('id')->get();
        $this->assertSame(
            [['queued', 'queued', null], ['first', 'refused', 'rate']],
            $runs->map(fn (Run $run) => [$run->input['fields']['status'], $run->status, $run->failure])->all(),
        );
        $this->assertSame('record:orders:refused:rate:2026-12-13T08:00', $runs[1]->request_key);
        $this->assertSame(0, Firing::count());
    }

    // Fails without: ask() answering the run its key got while the admission was refused, in place of a refusal's
    public function test_a_tick_refused_by_the_run_another_tick_asked_for_the_same_firing_stores_no_refusal(): void
    {
        $this->oneAnHour($this->listening(coalesce: 30));
        Order::create(['status' => 'open', 'total' => 1]);
        $key = 'firing:'.Firing::sole()->getKey();
        $ended = 0;
        Event::listen(RunEnded::class, function () use (&$ended) {
            $ended++;
        });
        $other = null;
        // As a second tick would, once this one was told that no run holds the firing's key.
        DB::listen(function (QueryExecuted $query) use (&$other, $key) {
            if ($other === null && preg_match('/^select .*plexus_runs.*request_key/', $query->sql) === 1 && in_array($key, $query->bindings, true)) {
                $other = [];
                $other = $this->sweep();
            }
        });

        $counts = $this->sweepAfterTheWindow();

        $this->assertSame([[$key, 'queued']], Run::query()->orderBy('id')->get()->map(fn (Run $run) => [$run->request_key, $run->status])->all());
        $this->assertSame([['started' => 1], ['started' => 1]], [$other, $counts]);
        $this->assertSame([0, 0], [$ended, Firing::count()]);
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: what a listener saves at a refusal's ending heard, as that run's doing, for each flow and window
    public function test_what_a_listener_of_a_refusal_saves_is_heard_as_after_an_immediate_firing(): void
    {
        $refusing = $this->listening(coalesce: 30);
        $this->oneAnHour($refusing);
        Order::create(['status' => 'open', 'total' => 1]);
        $order = Order::create(['status' => 'open', 'total' => 1]);
        $atOnce = $this->listening(slug: 'at-once');
        $gathers = $this->listening(slug: 'gathers', coalesce: 30);
        Event::listen(RunEnded::class, fn (RunEnded $event) => $order->update(['status' => $event->run->failure]));

        $this->assertSame(['started' => 1, 'refused' => 1], $this->sweepAfterTheWindow());

        $refused = Run::query()->where('status', 'refused')->sole()->getKey();
        $run = Run::query()->where('flow_id', $atOnce->getKey())->sole();
        $this->assertSame(['rate', [$refused, 1, $refused]], [$run->input['fields']['status'], $this->originOf($run)]);
        $this->assertSame([$refusing->getKey(), $gathers->getKey()], array_map(fn (Firing $firing) => $firing->flow_id, $this->firings()));
        $this->assertSame(['rate', 'rate'], $this->statuses());
        $this->assertSame([$refused, 1, $refused], $this->originOf($this->firings($gathers)[0]));
    }

    // Fails without: the sweep inside Firings::whileHandling(), as an immediate firing's asking is
    public function test_what_is_saved_as_a_run_is_handed_to_the_queue_starts_nothing(): void
    {
        $this->listening(coalesce: 30);
        $order = Order::create(['status' => 'open', 'total' => 1]);
        $this->app->forgetInstance('queue');
        Queue::clearResolvedInstance('queue');
        Schema::create('jobs', function (Blueprint $table) {
            $table->temporary();
            $table->id();
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        $queued = 0;
        Event::listen(JobQueued::class, function () use ($order, &$queued) {
            $order->update(['note' => 'Queued '.++$queued]);
        });

        $this->assertSame(['started' => 1], $this->sweepAfterTheWindow());

        $this->assertSame(['Queued 1', 0, 1], [$order->fresh()->note, Firing::count(), Run::count()]);
    }

    // Fails without: a firing kept to wait only where its run would be within the chain's bound
    public function test_a_firing_at_the_chains_bound_leaves_the_one_that_waits_and_is_refused_at_once(): void
    {
        config(['plexus.chain.max_depth' => 1]);
        $flow = $this->listening(coalesce: 30);
        $order = Order::create(['status' => 'open', 'total' => 1]);
        $starter = Run::create([
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'triggered_by' => 'record',
            'status' => 'running', 'input' => [], 'started_at' => now(), 'origin_depth' => 1,
        ]);

        $this->app->make(Playing::class)->during($starter, fn () => $order->update(['status' => 'paid']));

        $this->assertSame([['open'], [null, 0, null]], [$this->statuses(), $this->originOf(Firing::sole())]);
        $this->assertSame(['chain', 2], [Run::query()->where('status', 'refused')->sole()->failure, $this->originOf(Run::query()->where('status', 'refused')->sole())[1]]);

        $this->assertSame(['started' => 1], $this->sweepAfterTheWindow());
        $this->assertSame('open', Run::query()->where('status', 'queued')->sole()->input['fields']['status']);
    }

    // Fails without: ask() keeping no firing raised by a run that was itself refused as too deep
    public function test_a_refused_flow_whose_host_saves_the_record_at_each_refusal_ends_at_the_chains_bound(): void
    {
        config(['plexus.chain.max_depth' => 2]);
        $this->oneAnHour($this->listening(coalesce: 30));
        Order::create(['status' => 'open', 'total' => 1]);
        $order = Order::create(['status' => 'open', 'total' => 1]);
        Event::listen(RunEnded::class, fn (RunEnded $event) => $order->update(['note' => "Run {$event->run->getKey()} was refused."]));

        for ($window = 0; $window < 8; $window++) {
            $this->travel(60)->seconds();
            $this->sweep();
        }

        $refused = Run::query()->where('status', 'refused')->orderBy('id')->get();
        $this->assertSame([['rate', 0], ['rate', 1], ['rate', 2], ['chain', 3]], $refused->map(fn (Run $run) => [$run->failure, $this->originOf($run)[1]])->all());
        $this->assertSame(0, Firing::count());
    }

    // Fails without: a firing past the chain's bound asked for at once, where not keeping it alone would tell nobody
    public function test_what_a_run_past_a_bound_lowered_meanwhile_saves_is_refused_at_once_and_told(): void
    {
        $flow = $this->listening(coalesce: 30);
        $order = $this->orderUnheard();
        $starter = Run::create([
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'triggered_by' => 'record',
            'status' => 'running', 'input' => [], 'started_at' => now(), 'origin_depth' => 3,
        ]);
        config(['plexus.chain.max_depth' => 2]);
        $told = [];
        Event::listen(RunEnded::class, function (RunEnded $event) use (&$told) {
            $told[] = [$event->run->failure, $event->run->request_key];
        });

        $this->app->make(Playing::class)->during($starter, fn () => $order->update(['status' => 'paid']));

        $this->assertSame([['chain', 'record:orders:refused:chain:2026-12-13T08:00']], $told);
        $this->assertSame([$starter->getKey(), 4, $starter->getKey()], $this->originOf(Run::query()->where('status', 'refused')->sole()));
        $this->assertSame(0, Firing::count());
    }

    // Fails without: the origin read back from the row and given to ask(), which stores the row's three values again
    public function test_a_flow_whose_tool_saves_its_own_record_is_cut_at_the_depth_bound_through_the_window(): void
    {
        config(['plexus.chain.max_depth' => 2]);
        $this->listening(coalesce: 30);
        $order = Order::create(['status' => 'open', 'total' => 1]);
        $this->app->make(Registry::class)->node(new ClosureNode('keeps', function () use ($order) {
            $order->update(['total' => $order->total + 1]);

            return new Outcome('out', ['text' => 'Saved.']);
        }));

        $swept = [];
        for ($window = 0; $window < 5; $window++) {
            $swept[] = $this->sweepAfterTheWindow();
            foreach (Run::query()->where('status', 'queued')->get() as $run) {
                $this->app->make(QueuedRuns::class)->play($run->getKey(), time(), 270);
            }
        }

        $this->assertSame([['started' => 1], ['started' => 1], ['started' => 1], [], []], $swept);
        $runs = Run::query()->orderBy('id')->get()->all();
        [$first, $second, $third] = array_map(fn (Run $run) => $run->getKey(), $runs);
        $this->assertSame([
            ['done', null, [null, 0, null]],
            ['done', null, [$first, 1, $first]],
            ['done', null, [$second, 2, $first]],
            ['refused', 'chain', [$third, 3, $first]],
        ], array_map(fn (Run $run) => [$run->status, $run->failure, $this->originOf($run)], $runs));
    }

    // Fails without: Worker::works() asked before a run is, and once for the whole tick
    public function test_a_queue_that_would_play_inside_the_scheduler_holds_every_row(): void
    {
        $this->listening(coalesce: 30);
        for ($time = 0; $time < 3; $time++) {
            Order::create(['status' => 'open', 'total' => 1]);
        }
        $before = array_map(fn (Firing $firing) => $firing->getAttributes(), $this->firings());
        // As a host's queue route answers, which Worker::works() asks where Plexus names no connection.
        config(['plexus.queue.connection' => null]);
        $routes = new class
        {
            public int $asked = 0;

            public function getConnection(object $job): string
            {
                $this->asked++;

                return 'sync';
            }
        };
        $this->app->instance('queue.routes', $routes);

        $this->assertSame(['held' => 3], $this->sweepAfterTheWindow());

        $this->assertSame(1, $routes->asked);
        $this->assertSame($before, array_map(fn (Firing $firing) => $firing->getAttributes(), $this->firings()));
        $this->assertNothingStarted();
    }

    // Fails without: the catch around each row, and Reporting::withoutValues() in what it reports and answers
    public function test_one_rows_fault_is_reported_and_the_others_get_their_runs(): void
    {
        Exceptions::fake();
        $this->listening(fields: ['id', 'secret'], coalesce: 30);
        foreach (['SECRET-4711', 'one', 'two'] as $secret) {
            Order::create(['status' => 'open', 'total' => 1, 'secret' => $secret]);
        }
        $failed = $this->theRunOfTheSecretFails();

        $counts = $this->sweepAfterTheWindow();

        $this->assertSame(2, $counts['started']);
        $this->assertSame(['one', 'two'], Run::query()->orderBy('id')->get()->map(fn (Run $run) => $run->input['fields']['secret'])->all());
        $this->assertStringContainsString('SECRET-4711', $failed()->getMessage());
        $this->assertCount(1, Exceptions::reported());
        $this->assertSame($counts['fault'], Exceptions::reported()[0]);
        $this->assertStringContainsString('insert into', $counts['fault']->getMessage());
        $this->assertStringNotContainsString('SECRET-4711', (string) $counts['fault']);
    }

    // Fails without: due_at moved five minutes on, in UTC, for a row whose handling threw
    public function test_a_row_that_faulted_is_due_again_five_minutes_on(): void
    {
        Exceptions::fake();
        config(['app.timezone' => 'Europe/Vilnius']);
        date_default_timezone_set('Europe/Vilnius');
        $this->travelTo('2026-12-13 10:00:20');
        $this->listening(fields: ['id', 'secret'], coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1, 'secret' => 'SECRET-4711']);
        $this->theRunOfTheSecretFails();

        $this->assertSame(['fault'], array_keys($this->sweepAfterTheWindow()));
        $this->assertSame('2026-12-13 08:05:50', Firing::sole()->getRawOriginal('due_at'));

        $this->travel(299)->seconds();
        $this->assertSame([], $this->sweep());
        $this->travel(1)->seconds();
        $this->assertSame(['started' => 1], $this->sweep());
        $this->assertSame([1, 0], [Run::count(), Firing::count()]);
    }

    // Fails without: the firing deleted where its run was stored as refused and a listener of the ending threw
    public function test_a_firing_refused_while_a_listener_of_the_ending_throws_is_done_with(): void
    {
        Exceptions::fake();
        $this->oneAnHour($this->listening(coalesce: 30));
        foreach (['queued', 'refused'] as $status) {
            Order::create(['status' => $status, 'total' => 1]);
        }
        Event::listen(RunEnded::class, fn () => throw new RuntimeException('The mail server is away.'));

        $this->assertSame(['started', 'fault'], array_keys($this->sweepAfterTheWindow()));
        $this->assertSame([['queued', 'queued'], ['refused', 'refused']], Run::query()->orderBy('id')->get()->map(fn (Run $run) => [$run->input['fields']['status'], $run->status])->all());
        $this->assertSame(0, Firing::count());

        // The limit has opened by then.
        $this->travel(61)->minutes();
        $this->assertSame([], $this->sweep());
        $this->assertSame(2, Run::count());
    }

    // Fails without: a firing put off as after any fault where its refusal could not be stored
    public function test_a_firing_whose_refusal_could_not_be_stored_is_asked_for_again(): void
    {
        Exceptions::fake();
        $this->oneAnHour($this->listening(coalesce: 30));
        foreach (['queued', 'refused'] as $status) {
            Order::create(['status' => $status, 'total' => 1]);
        }
        $fails = true;
        Run::creating(function (Run $run) use (&$fails) {
            if ($fails && $run->status === 'refused') {
                throw new RuntimeException('The table is locked.');
            }
        });

        $this->assertSame(['started', 'fault'], array_keys($this->sweepAfterTheWindow()));
        $this->assertSame([1, 1], [Run::count(), Firing::count()]);

        $fails = false;
        $this->travel(5)->minutes();
        $this->assertSame(['refused' => 1], $this->sweep());
        $this->assertSame([2, 0], [Run::count(), Firing::count()]);
    }

    // Fails without: a run that the queue did not take told from one that was asked for
    public function test_a_run_the_queue_did_not_take_is_not_asked_for_again_and_not_counted(): void
    {
        Exceptions::fake();
        $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);
        $bus = Mockery::mock(Dispatcher::class);
        $bus->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('The queue went away.'));
        $this->app->instance(Dispatcher::class, $bus);

        $this->assertSame(['fault'], array_keys($this->sweepAfterTheWindow()));
        $this->assertSame([1, 'failed', 'queue'], [Firing::count(), Run::sole()->status, Run::sole()->failure]);

        $this->travel(5)->minutes();
        $this->assertSame([], $this->sweep());
        $this->assertSame([0, 1], [Firing::count(), Run::count()]);
    }

    // Fails without: the limit of A_TICK rows, and those due first taken before those stored first
    public function test_a_tick_asks_at_most_five_hundred_and_the_next_asks_the_rest(): void
    {
        $flow = $this->listening(coalesce: 30);
        $this->keep($flow, $this->fired('0'));
        $last = Firing::sole();
        $row = Arr::except($last->getAttributes(), ['id']);
        Firing::query()->insert(array_map(fn (int $subject) => [
            'subject' => (string) $subject, 'pending_key' => Pending::key($flow, (string) $subject), 'due_at' => '2026-12-13 08:00:49',
        ] + $row, range(1, 500)));

        $this->assertSame(['started' => 500], $this->sweepAfterTheWindow());
        $this->assertTrue(Firing::sole()->is($last));

        $this->assertSame(['started' => 1], $this->sweep());
        $this->assertSame([501, 0], [Run::count(), Firing::count()]);
    }

    // Fails without: sweep() ending where its one statement finds nothing due
    public function test_a_tick_with_nothing_waiting_makes_one_statement_for_the_firings(): void
    {
        $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);

        $sent = $this->statementsOf(fn () => $this->sweep());

        $this->assertCount(1, $sent, implode("\n", $sent));
        $this->assertStringNotContainsString('input', $sent[0]);
    }
}

/** An order whose key the model does not know, as a pivot's as it is attached. */
class OrderWithoutAKey extends Order
{
    protected $table = 'orders';

    protected $primaryKey = null;

    public $incrementing = false;
}
