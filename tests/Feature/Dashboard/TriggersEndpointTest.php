<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Tick;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Trigger;

/** Every flow that starts at a record or an event, in one read: the last run its trigger asked for, and its day. */
class TriggersEndpointTest extends TestCase
{
    use ListeningFlow;
    use RefreshDatabase;
    use WithoutChainMigration;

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

    private function triggers(): array
    {
        return $this->getJson('/plexus/api/triggers')->assertOk()->json();
    }

    /** @return array<string, mixed> the row of the flow of this slug */
    private function row(string $slug = 'follow-up'): array
    {
        $rows = array_column($this->triggers()['flows'], null, 'slug');
        $this->assertArrayHasKey($slug, $rows);

        return $rows[$slug];
    }

    /** A run of the flow as stored: asked for at this moment, or at the one $more gives. */
    private function ran(Flow $flow, string $by = 'record', string $status = 'done', array $more = []): Run
    {
        return $this->queued($more + ['flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'triggered_by' => $by, 'status' => $status]);
    }

    /** A run of the flow's trigger asked for and played at $at. */
    private function ranAt(Flow $flow, \DateTimeInterface $at, string $by = 'record', string $status = 'done'): Run
    {
        return $this->ran($flow, $by, $status, ['queued_at' => $at, 'started_at' => $at]);
    }

    /** The flow's next version, active, which starts at $trigger. */
    private function nextVersion(Flow $flow, array $trigger): void
    {
        Version::draft($flow->fresh(), Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start'] + $trigger,
            ['id' => 'keep-2', 'type' => 'keeps'],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'keep-2']]], $this->app->make(Registry::class)))->activate();
    }

    /** Firings of the flow that wait, stored past the model. */
    private function wait(Flow $flow, int $times): void
    {
        Firing::query()->insert(array_fill(0, $times, [
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'kind' => 'record', 'source' => 'orders', 'event' => 'created',
            'subject' => '1', 'input' => '{"fields":{"id":1},"changed":[]}', 'state' => 'pending', 'created_at' => now(),
        ]));
    }

    /** @return list<string> the statements one read makes */
    private function statements(): array
    {
        $sql = [];
        $listening = true;
        DB::listen(function (QueryExecuted $query) use (&$sql, &$listening) {
            if ($listening) {
                $sql[] = $query->sql;
            }
        });
        $this->triggers();
        $listening = false;

        return $sql;
    }

    /** @return list<string> those of the statements that name the table */
    private static function on(string $table, array $statements): array
    {
        return array_values(array_filter($statements, fn (string $sql) => str_contains($sql, $table)));
    }

    // Fails without: the gate of the group asked before this read
    public function test_a_reader_without_view_plexus_is_refused(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);

        $this->getJson('/plexus/api/triggers')->assertForbidden();
    }

    // Fails without: triggerPlexus asked for this reader; the page would show its buttons to everyone
    public function test_can_says_whether_the_reader_may_set_a_trigger(): void
    {
        $this->assertSame(['trigger' => true], $this->triggers()['can']);

        Gate::define('triggerPlexus', fn (?Authenticatable $user) => false);
        $this->assertSame(['trigger' => false], $this->triggers()['can']);
    }

    // Fails without: the registry's names beside the flows, and the queue's sentence kept for a listed flow
    public function test_a_host_with_no_listening_flow_answers_an_empty_list_and_the_registered_names(): void
    {
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $plexus = $this->app->make(Plexus::class);
        $plexus->record('orders', Order::class, ['id']);
        $plexus->record('invoices', Order::class, ['id']);
        $plexus->event('order-paid', \stdClass::class, fn () => []);

        $this->assertSame([
            'migrated' => true,
            'queue' => null,
            'can' => ['trigger' => true],
            'registered' => ['records' => ['invoices', 'orders'], 'events' => ['order-paid'], 'mailboxes' => []],
            'flows' => [],
            'agents' => [
                'address' => null,
                'off' => 'No address answers on this host: its configuration names no path for outside agents.',
                'offered' => [], 'tokens' => [],
            ],
        ], $this->triggers());
    }

    // Fails without: `listener` built by ListenerResource as the flow's own read builds it, what was recorded left out
    public function test_a_listening_flow_answers_its_listener_as_its_own_page_does_without_what_was_recorded(): void
    {
        $this->listening(mode: null);
        for ($orders = 0; $orders < 6; $orders++) {
            Order::create(['status' => 'new', 'total' => 129.5]);
        }
        $this->wait($this->listening(slug: 'gathers', coalesce: 30), 2);
        $this->nextVersion($this->listening(slug: 'again'), ['type' => 'trigger.record', 'config' => ['record' => 'orders', 'on' => ['created']]]);
        Tick::record(Tick::SCHEDULE, now()->subMinutes(4));

        $flows = $this->triggers()['flows'];

        $this->assertSame(['again', 'follow-up', 'gathers'], array_column($flows, 'slug'));
        $this->assertSame(['slug', 'name', 'listener', 'last', 'day'], array_keys($flows[1]));
        $this->assertSame('Follow-up', $flows[1]['name']);
        foreach ($flows as $flow) {
            $own = $this->getJson("/plexus/api/flows/{$flow['slug']}")->assertOk()->json('trigger.listener');
            $this->assertSame(array_replace($own, ['firings' => [], 'more' => false, 'kept' => 0]), $flow['listener'], $flow['slug']);
        }
        $this->assertSame([6, 2, 'Version 2 listens to less than version 1 did: updated was taken away. The trigger watches again until you turn it on.'], [
            $flows[1]['listener']['watched'], $flows[2]['listener']['pending'], $flows[0]['listener']['note']['words'],
        ]);
        $this->putJson('/plexus/api/flows/follow-up/trigger', ['mode' => 'on', 'stamp' => $flows[1]['listener']['stamp']])->assertOk();
    }

    // Fails without: the flows sorted by their names lowered and then by their slugs, each as text
    public function test_the_flows_stand_in_the_order_of_their_names(): void
    {
        foreach (['a' => 'beta', 'z' => 'Alpha', 'b' => 'alpha two', 'y' => '9', 'c' => '10', 'd' => 'alpha'] as $slug => $name) {
            $this->listening(slug: $slug)->update(['name' => $name]);
        }

        $this->assertSame(['10', '9', 'alpha', 'Alpha', 'alpha two', 'beta'], array_column($this->triggers()['flows'], 'name'));
    }

    // Fails without: Trigger::of() asked of each row's active version; a row left behind would be listed or fail a read
    public function test_a_flow_that_starts_elsewhere_or_has_no_active_version_is_not_listed(): void
    {
        $this->listening();
        $this->flowAt(['type' => 'trigger.schedule'], null, 'timed');
        $byHand = $this->flowAt(['type' => 'trigger.manual'], null, 'by-hand');
        Listener::query()->create(['flow_id' => $byHand->getKey(), 'kind' => 'record', 'source' => 'orders']);
        $this->listening(slug: 'draft')->update(['active_version_id' => null]);
        $this->assertSame(3, Listener::query()->count());

        $this->assertSame(['follow-up'], array_column($this->triggers()['flows'], 'slug'));
    }

    // Fails without: the newest run of a kind of trigger, of any day and any status, read as a time's last run is
    public function test_the_last_run_is_the_newest_the_trigger_asked_for(): void
    {
        $today = $this->listening(slug: 'today');
        $before = $this->listening(slug: 'before');
        $this->listening(slug: 'none');
        $this->ran($today, 'record', 'refused');
        $newest = $this->ran($today, 'record', 'failed', ['failure' => 'node', 'cost_usd' => '0.003', 'queued_at' => now()->subHours(2), 'started_at' => now()->subHour()]);
        $this->ranAt($before, now()->subDays(4), 'record', 'refused');
        $this->ranAt($before, now()->subDays(3), 'event', 'done');
        $older = $this->ranAt($before, now()->subDays(2), 'record', 'done');
        foreach (['manual', 'schedule'] as $by) {
            $this->ran($today, $by);
            $this->ran($before, $by);
        }

        $last = array_column($this->triggers()['flows'], 'last', 'slug');

        $this->assertSame([
            'id' => $newest->getKey(), 'status' => 'failed', 'failure' => 'node', 'expired' => false, 'at' => '2026-12-13T06:00:20+00:00',
            'cost_usd' => '0.003000', 'called_model' => false,
        ], $last['today']);
        $this->assertSame([$older->getKey(), 'done', '2026-12-11T08:00:20+00:00'], [$last['before']['id'], $last['before']['status'], $last['before']['at']]);
        $this->assertNull($last['none']);
    }

    // Fails without: the quiet flows' ids and each of Trigger::words() written into the statement for the last runs
    public function test_the_last_runs_of_flows_quiet_for_the_day_are_asked_for_with_no_bound_value(): void
    {
        $this->ranAt($this->listening(slug: 'one'), now()->subDays(2));
        $this->ranAt($this->listening(slug: 'two'), now()->subDays(3), 'event');

        $older = array_values(array_filter(self::on('plexus_runs', $this->statements()), fn (string $sql) => str_contains($sql, 'max(id)') && ! str_contains($sql, 'count(')));

        $this->assertCount(1, $older);
        $this->assertStringNotContainsString('?', $older[0]);
        $this->assertStringContainsString("triggered_by in ('".implode("', '", Trigger::words())."')", $older[0]);
    }

    // Fails without: the kinds of a trigger alone counted, the refused ones apart
    public function test_the_day_counts_what_the_trigger_started_and_what_was_refused(): void
    {
        $flow = $this->listening();
        foreach (['done', 'done', 'running', 'queued', 'refused'] as $status) {
            $this->ran($flow, 'record', $status);
        }
        foreach (['manual', 'evaluation', 'schedule'] as $by) {
            $this->ran($flow, $by);
        }
        $this->ran($this->listening(slug: 'other'), 'event', 'refused');
        $this->listening(slug: 'quiet');

        $this->assertSame([
            'follow-up' => ['started' => 4, 'refused' => 1],
            'other' => ['started' => 0, 'refused' => 1],
            'quiet' => ['started' => 0, 'refused' => 0],
        ], array_column($this->triggers()['flows'], 'day', 'slug'));
    }

    // Fails without: the edge of 24 hours before now, asked of queued_at; a run is counted by when it was asked for
    public function test_a_run_a_second_older_than_24_hours_is_not_counted_and_one_a_second_younger_is(): void
    {
        $flow = $this->listening();
        $edge = now()->subHours(24);
        $this->ranAt($flow, $edge->copy()->subSecond());
        // Asked for before the edge and played after it.
        $this->ran($flow, 'record', 'done', ['queued_at' => $edge->copy()->subSecond(), 'started_at' => now()]);
        $this->assertSame(['started' => 0, 'refused' => 0], $this->row()['day']);

        $this->ranAt($flow, $edge->copy()->addSecond());
        $this->assertSame(['started' => 1, 'refused' => 0], $this->row()['day']);
    }

    // Fails without: started_at asked from two hours before the edge, for a worker's clock that runs behind
    public function test_a_run_asked_for_inside_the_day_and_started_up_to_two_hours_before_its_edge_is_counted(): void
    {
        $flow = $this->listening();
        $edge = now()->subHours(24);
        $this->ran($flow, 'record', 'done', ['queued_at' => $edge->copy()->addSecond(), 'started_at' => $edge->copy()->subHours(2)->addMinute()]);

        $this->assertSame(['started' => 1, 'refused' => 0], $this->row()['day']);
    }

    // Fails without: the edge in the application's own timezone, as the runs' times are stored, and `at` in UTC
    public function test_the_counts_are_the_same_under_another_timezone(): void
    {
        $previous = date_default_timezone_get();
        config(['app.timezone' => 'Europe/Vilnius']);
        date_default_timezone_set('Europe/Vilnius');

        try {
            $this->travelTo('2026-12-13 10:00:20');
            $flow = $this->listening();
            $this->ranAt($flow, now()->subHours(24)->subSecond(), status: 'refused');
            $this->ranAt($flow, now()->subHours(24)->addSecond());

            $row = $this->row();

            $this->assertSame(['started' => 1, 'refused' => 0], $row['day']);
            $this->assertSame('2026-12-12T08:00:21+00:00', $row['last']['at']);
        } finally {
            date_default_timezone_set($previous);
        }
    }

    // Fails without: the runs counted for every listed flow, whatever its mode
    public function test_the_counts_hold_whatever_the_mode_is_now(): void
    {
        $flow = $this->listening();
        foreach (range(1, 3) as $ignored) {
            $this->ran($flow);
        }
        $this->giveMode($this->version, 'off');

        $row = $this->row();

        $this->assertSame(['off', ['started' => 3, 'refused' => 0]], [$row['listener']['mode'], $row['day']]);
    }

    // Fails without: Pending::waitingOf() given to each row by its flow, where the trigger gathers and is on
    public function test_a_trigger_that_gathers_and_is_on_says_how_many_wait(): void
    {
        $this->wait($this->listening(slug: 'on', coalesce: 30), 2);
        $this->wait($this->listening(slug: 'on-too', coalesce: 30), 3);
        $this->listening(slug: 'none', coalesce: 30);
        $this->wait($this->listening(slug: 'plain'), 1);
        $this->wait($this->listening(mode: 'trial', slug: 'watches', coalesce: 30), 4);

        $pending = array_map(fn (array $flow) => $flow['listener']['pending'], array_column($this->triggers()['flows'], null, 'slug'));

        $this->assertSame(['none' => 0, 'on' => 2, 'on-too' => 3, 'plain' => 0, 'watches' => 0], $pending);
    }

    // Fails without: the scheduler asked before the rows, for all of them, and only where one has a window
    public function test_the_scheduler_is_asked_once_and_only_where_a_trigger_has_a_window(): void
    {
        $this->listening();
        $this->statements();
        $this->assertSame([], self::on('plexus_ticks', $this->statements()));

        $this->listening(slug: 'gathers', coalesce: 30);
        $this->listening(slug: 'gathers-too', coalesce: 30);
        $this->statements();
        $this->assertCount(1, self::on('plexus_ticks', $this->statements()));
    }

    // Fails without: Worker::works() asked where a flow is listed, and the sentence of all the triggers
    public function test_queue_is_the_sentence_where_the_queue_would_play_a_run_where_it_is_asked_for(): void
    {
        $this->listening();
        $this->assertNull($this->triggers()['queue']);

        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $this->assertSame('No trigger can start a run on this host: its queue would play the run inside the process that asked for it.', $this->triggers()['queue']);
    }

    // Fails without: Listener::migrated() asked before either table is named
    public function test_without_the_tables_it_answers_not_migrated_and_asks_nothing_of_them(): void
    {
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $this->app->make(Plexus::class)->record('orders', Order::class, ['id']);

        $this->withoutChainMigration(function () {
            $this->assertFalse(Listener::migrated());
            $statements = $this->statements();

            $this->assertSame([], self::on('plexus_listeners', $statements));
            $this->assertSame([], self::on('plexus_firings', $statements));
            $this->assertSame([
                'migrated' => false, 'queue' => null, 'can' => ['trigger' => true], 'registered' => ['records' => ['orders'], 'events' => [], 'mailboxes' => []], 'flows' => [],
                'agents' => [
                    'address' => null,
                    'off' => 'No address answers on this host: its configuration names no path for outside agents.',
                    'offered' => [], 'tokens' => [],
                ],
            ], $this->triggers());
        });
    }

    // Fails without: a graph that Trigger::of() cannot read left out, and settings that are no object read as none
    public function test_a_flow_whose_version_or_settings_cannot_be_read_leaves_the_others_as_they_are(): void
    {
        $this->listening(slug: 'fine');
        foreach (['broken' => 'no graph', 'no-source' => ['nodes' => [['id' => 'start', 'type' => 'trigger.record', 'config' => ['record' => 7]]], 'edges' => []]] as $slug => $graph) {
            $this->listening(slug: $slug);
            DB::table('plexus_versions')->where('id', $this->version->getKey())->update(['graph' => json_encode($graph)]);
        }
        foreach (['text' => 'daily', 'text-in' => ['trigger' => 'on'], 'list-in' => ['trigger' => ['mode' => ['on'], 'listens' => 7]]] as $slug => $settings) {
            $this->listening(slug: $slug);
            DB::table('plexus_flows')->where('slug', $slug)->update(['settings' => json_encode($settings)]);
        }

        $modes = array_map(fn (array $flow) => $flow['listener']['mode'], array_column($this->triggers()['flows'], null, 'slug'));

        $this->assertSame(['fine' => 'on', 'list-in' => 'trial', 'text' => 'trial', 'text-in' => 'trial'], $modes);
    }

    // Fails without: the try around each row; one flow's fault would fail the answer of every other
    public function test_a_flow_whose_listener_throws_is_reported_and_left_out(): void
    {
        Exceptions::fake();
        $this->listening(slug: 'fine');
        $bad = $this->listening(slug: 'bad');
        $this->nextVersion($bad, ['type' => 'trigger.record', 'config' => ['record' => 'orders', 'on' => ['created']]]);
        DB::connection(config('plexus.connection'))->beforeExecuting(function (string $query, array $bindings) use ($bad) {
            if (str_contains($query, 'plexus_versions') && str_contains($query, 'order by') && in_array($bad->getKey(), $bindings)) {
                throw new \RuntimeException('The earlier versions would not be read.');
            }
        });

        $flows = $this->triggers()['flows'];

        Exceptions::assertReportedCount(1);
        $this->assertSame(['fine'], array_column($flows, 'slug'));
    }

    // Fails without: the flows, their versions, their runs and what waits each read in one statement for all the flows
    public function test_fifteen_flows_make_no_more_statements_than_three(): void
    {
        // Of each three one gathers and ran today, one ran before the day and one starts at a mail.
        $three = function (int $number): void {
            $this->ran($this->listening(slug: "gathers-{$number}", coalesce: 30));
            $this->ranAt($this->listening(mode: 'trial', slug: "watches-{$number}"), now()->subDays(2));
            $this->ran($this->listeningToMail(slug: "mails-{$number}"), 'mail');
        };
        $three(1);
        $this->statements();
        $ofThree = $this->statements();

        foreach (range(2, 5) as $number) {
            $three($number);
        }
        $ofFifteen = $this->statements();

        $this->assertCount(15, $this->triggers()['flows']);
        $this->assertNotEmpty($ofThree);
        $this->assertSame(count($ofThree), count($ofFifteen), implode("\n", $ofFifteen));
        $this->assertStringNotContainsString('cases', implode("\n", self::on('plexus_flows', $ofFifteen)));
    }

    // Fails without: a flow trigger's flow listed as any, with its conditions, and the runs of the kind `flow` its last and its day's
    public function test_a_flow_trigger_is_a_row_with_its_last_run_and_its_day(): void
    {
        $this->flowAt(['type' => 'trigger.manual'], null, 'first');
        $flow = $this->listeningToFlow(fields: ['text'], when: [['field' => 'text', 'equals' => 'a']]);
        $this->ran($flow, 'flow', 'refused');
        $newest = $this->ran($flow, 'flow');
        $this->ran($flow, 'manual');

        $row = $this->row('after');

        $this->assertSame([['slug' => 'first', 'name' => 'First'], 1], [$row['listener']['flow'], count($row['listener']['when'])]);
        $this->assertSame([$newest->getKey(), ['started' => 1, 'refused' => 1]], [$row['last']['id'], $row['day']]);
    }

    // Fails without: the flows that the triggers name read in one statement for all of them, one that is gone too
    public function test_ten_flow_triggers_make_no_more_statements_than_two(): void
    {
        $listen = function (int $number): void {
            $this->flowAt(['type' => 'trigger.manual'], null, "first-{$number}");
            $this->listeningToFlow("first-{$number}", slug: "after-{$number}");
        };
        $count = function (): int {
            // The answer of a request holds nothing that an earlier one read.
            $this->app->forgetScopedInstances();

            return count($this->statements());
        };
        $listen(1);
        $this->listeningToFlow('gone', slug: 'after-gone');
        $count();
        $ofTwo = $count();

        foreach (range(2, 9) as $number) {
            $listen($number);
        }

        $this->assertSame($ofTwo, $count());
        $flows = array_column($this->triggers()['flows'], 'listener');
        $this->assertSame([10, 1], [count($flows), count(array_filter($flows, fn (array $listener) => $listener['flow'] === null))]);
    }

    // Fails without: a read made of selects alone
    public function test_the_read_writes_nothing(): void
    {
        $flow = $this->listening(coalesce: 30);
        $this->ran($flow, 'record', 'queued', ['queued_at' => now()->subDays(2), 'started_at' => now()->subDays(2)]);
        $this->wait($flow, 1);

        $statements = $this->statements();

        $this->assertNotEmpty($statements);
        foreach ($statements as $sql) {
            $this->assertStringStartsWith('select', strtolower(ltrim($sql, '( ')), $sql);
        }
    }

    // Fails without: a row, a last run and a day for a flow that a mail starts.
    public function test_a_mail_trigger_is_listed(): void
    {
        $this->listeningToMail();
        $this->handOver();

        $row = $this->row('mailed');

        $this->assertSame(['mail', 'support'], [$row['listener']['kind'], $row['listener']['source']]);
        $this->assertSame([Run::query()->sole()->getKey(), ['started' => 1, 'refused' => 0]], [$row['last']['id'], $row['day']]);
    }

    // Fails without: `mailboxes` among the registered names.
    public function test_the_registered_mailboxes_are_handed_sorted(): void
    {
        $plexus = $this->app->make(Plexus::class);
        $plexus->mailbox('support');
        $plexus->mailbox('sales');

        $this->assertSame(['sales', 'support'], $this->triggers()['registered']['mailboxes']);
    }

    // Fails without: the note left out where every listed trigger is a mail's.
    public function test_a_host_with_no_worker_gets_no_note_for_mail_triggers_alone(): void
    {
        $this->listeningToMail();
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);

        $this->assertCount(1, $this->triggers()['flows']);
        $this->assertNull($this->triggers()['queue']);
    }

    // Fails without: the sentence of a list that holds a mail trigger beside another kind.
    public function test_a_host_with_no_worker_says_that_only_a_mail_trigger_can_start_a_run(): void
    {
        $this->listeningToMail();
        $this->listening();
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);

        $this->assertSame("Only a mail trigger can start a run on this host: its queue would play any other trigger's run inside the process that asked for it.", $this->triggers()['queue']);
    }
}
