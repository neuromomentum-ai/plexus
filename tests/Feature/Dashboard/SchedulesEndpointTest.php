<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Tick;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\Support\WithoutTicksMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** Every flow's times in one answer, with the scheduler's last tick and what keeps the times from running. */
class SchedulesEndpointTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;
    use TakesInput;
    use WithoutTicksMigration;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    private function schedules(): array
    {
        return $this->getJson('/plexus/api/schedules')->assertOk()->json();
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
        $this->schedules();
        $listening = false;

        return $sql;
    }

    // Fails without: the route in the group behind viewPlexus
    public function test_a_reader_without_view_plexus_is_refused(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);

        $this->getJson('/plexus/api/schedules')->assertForbidden();
    }

    // Fails without: triggerPlexus asked for this reader; the page would show its buttons to everyone
    public function test_can_says_whether_the_reader_may_set_times(): void
    {
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        $this->assertSame(['trigger' => true], $this->schedules()['can']);

        Gate::define('triggerPlexus', fn (?Authenticatable $user) => false);
        $this->assertSame(['trigger' => false], $this->schedules()['can']);
    }

    // Fails without: updated_at among the columns read; a time that started no run would be told on the flow's page alone
    public function test_a_flow_with_times_answers_them_as_its_own_page_does(): void
    {
        $this->travelTo('2026-12-07 04:00:00');
        $this->scheduled([$this->entry('morning', '0 7 * * *', input: []), $this->entry('odd', '0 9-17 * * *', 'America/New_York'), $this->entry('off', on: false)]);
        $this->queued(['triggered_by' => 'schedule', 'caller' => 'schedule:morning', 'status' => 'done', 'cost_usd' => '0.030000', 'queued_at' => '2026-12-06 05:00:00', 'started_at' => '2026-12-06 05:01:00']);
        $this->travelTo('2026-12-07 05:10:00');

        $flows = $this->schedules()['flows'];
        $trigger = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('trigger');

        $this->assertCount(1, $flows);
        $this->assertSame(['slug', 'name', 'active', 'kind', 'asleep', 'stamp', 'schedules', 'takes', 'runs_now'], array_keys($flows[0]));
        $this->assertSame(['decide', 'Decide', 1, 'trigger.schedule', null], [$flows[0]['slug'], $flows[0]['name'], $flows[0]['active'], $flows[0]['kind'], $flows[0]['asleep']]);
        $this->assertSame(['2026-12-07T07:00:00+02:00', '0.030000'], [$flows[0]['schedules'][0]['missed'], $flows[0]['schedules'][0]['last']['cost_usd']]);
        $this->assertSame([$trigger['schedules'], $trigger['stamp']], [$flows[0]['schedules'], $flows[0]['stamp']]);
    }

    // Fails without: `takes` read of the newest version and `runs_now` of the active one, in TriggerResource::times()
    public function test_a_flow_takes_what_its_newest_version_names_and_says_which_version_runs_now(): void
    {
        $this->scheduled([$this->entry('morning', '0 7 * * *', input: [])]);
        $fields = [['name' => 'order', 'type' => 'integer', 'required' => true]];
        $newest = $this->withInput($this->flow, $fields);
        $this->flow->update(['active_version_id' => $this->version->getKey()]);

        $flow = $this->schedules()['flows'][0];
        $trigger = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('trigger');

        $this->assertSame(['version' => 2, 'trigger' => 'trigger.schedule', 'source' => null, 'on' => [], 'named' => [], 'fields' => $fields], $flow['takes']);
        $this->assertSame([2, 1, 1], [$newest->number, $flow['runs_now'], $flow['active']]);
        $this->assertSame([$flow['takes'], $flow['runs_now']], [$trigger['takes'], $trigger['runs_now']]);
    }

    // Fails without: the trigger asked beside the times; a flow with no time yet could be given none on the page
    public function test_a_flow_that_starts_at_a_schedule_trigger_and_holds_no_time_is_listed_with_none(): void
    {
        $this->scheduled([]);

        $flows = $this->schedules()['flows'];

        $this->assertCount(1, $flows);
        $this->assertSame(['decide', 'trigger.schedule', null, []], [$flows[0]['slug'], $flows[0]['kind'], $flows[0]['asleep'], $flows[0]['schedules']]);
        $this->assertSame($this->getJson('/plexus/api/flows/decide')->json('trigger.stamp'), $flows[0]['stamp']);
    }

    // Fails without: the filter; every flow would be listed
    public function test_a_flow_with_neither_is_not_listed(): void
    {
        $this->scheduled([], trigger: 'trigger.chat', slug: 'chat');
        $this->scheduled([], slug: 'timed');

        $this->assertSame(['timed'], array_column($this->schedules()['flows'], 'slug'));
    }

    // Fails without: id as what the flows are ordered by; by name apple would come first
    public function test_the_flows_are_in_the_order_they_were_made(): void
    {
        foreach (['zebra', 'apple', 'mango'] as $slug) {
            $this->scheduled([$this->entry()], slug: $slug);
        }

        $this->assertSame(['zebra', 'apple', 'mango'], array_column($this->schedules()['flows'], 'slug'));
    }

    // Fails without: the sentence for one time; the page says it of each, and would say these 2 times of one
    public function test_a_flow_with_times_started_by_hand_is_listed_asleep_with_its_reason(): void
    {
        $this->scheduled([$this->entry('one'), $this->entry('two')], trigger: 'trigger.manual');

        $flow = $this->schedules()['flows'][0];

        $this->assertSame([1, 'trigger.manual', 'Version 1 of this flow does not start at a schedule trigger, so this time starts nothing.'], [$flow['active'], $flow['kind'], $flow['asleep']]);
        $this->assertSame([null, null], array_column($flow['schedules'], 'next'));
    }

    // Fails without: a sentence of its own for no active version; it would name a version with no number
    public function test_a_flow_with_times_and_no_active_version_is_listed_asleep(): void
    {
        $this->scheduled([$this->entry()]);
        $this->flow->update(['active_version_id' => null]);

        $flow = $this->schedules()['flows'][0];

        $this->assertSame([null, null, 'This flow has no active version, so this time starts nothing.'], [$flow['active'], $flow['kind'], $flow['asleep']]);
        $this->assertCount(1, $flow['schedules']);
    }

    // Fails without: the catch around each time; one that cannot be read would take its flow's others with it
    public function test_a_time_that_cannot_be_read_carries_its_fault_and_the_other_flows_are_answered(): void
    {
        $this->scheduled([], slug: 'nul');
        DB::table('plexus_flows')->where('slug', 'nul')->update(['settings' => json_encode(['schedules' => [$this->entry(timezone: "Europe/Vilnius\0x"), 'no entry']])]);
        $this->scheduled([], slug: 'text');
        DB::table('plexus_flows')->where('slug', 'text')->update(['settings' => json_encode(['schedules' => 'daily'])]);
        $this->scheduled([], trigger: 'trigger.chat', slug: 'chat-text');
        DB::table('plexus_flows')->where('slug', 'chat-text')->update(['settings' => json_encode('daily')]);
        $this->scheduled([$this->entry()], slug: 'fine');

        $flows = $this->schedules()['flows'];

        $this->assertSame(['nul', 'text', 'fine'], array_column($flows, 'slug'));
        $this->assertSame([1, 0, 1], array_map(fn (array $flow) => count($flow['schedules']), $flows));
        $this->assertSame('This time cannot be read on this host, so it starts nothing: its timezone, Europe/Vilniusx, is not one PHP lists here. Edit it or switch it off.', $flows[0]['schedules'][0]['fault']);
        $this->assertSame([null, true], [$flows[2]['schedules'][0]['fault'], $flows[2]['schedules'][0]['next'] !== null]);
    }

    // Fails without: the ending of TriggerResource::fault() told by the time's switch and the flow's trigger, the queue left out
    public function test_the_fault_of_a_time_says_to_switch_it_off_only_where_it_is_on_in_a_flow_that_is_awake(): void
    {
        $fault = function (bool $on, string $trigger = 'trigger.schedule', bool $active = true, string $queue = 'database'): string {
            $this->scheduled([], trigger: $trigger, slug: $slug = 'flow-'.Flow::query()->count());
            DB::table('plexus_flows')->where('slug', $slug)->update(['settings' => json_encode(['schedules' => [$this->entry(timezone: 'Mars/Olympus', on: $on)]])] + ($active ? [] : ['active_version_id' => null]));
            config(['plexus.queue.connection' => $queue]);

            $listed = array_column($this->schedules()['flows'], 'schedules', 'slug')[$slug][0]['fault'];
            $this->assertSame($this->getJson("/plexus/api/flows/{$slug}")->assertOk()->json('trigger.schedules.0.fault'), $listed, 'The two pages say the same.');

            return $listed;
        };
        $cause = 'This time cannot be read on this host, so it starts nothing: its timezone, Mars/Olympus, is not one PHP lists here.';

        $this->assertSame("{$cause} Edit it or switch it off.", $fault(true));
        $this->assertSame("{$cause} Edit it or switch it off.", $fault(true, queue: 'sync'));
        $this->assertSame("{$cause} Edit it or delete it.", $fault(false));
        $this->assertSame("{$cause} Edit it or delete it.", $fault(true, 'trigger.manual'));
        $this->assertSame("{$cause} Edit it or delete it.", $fault(true, active: false));
    }

    // Fails without: the times asked beside the trigger; a flow with no known trigger would not be listed
    public function test_a_flow_whose_active_version_cannot_be_read_here_is_answered_asleep_beside_the_others(): void
    {
        foreach (['gone' => ['nodes' => [['id' => 'start', 'type' => 'trigger.gone', 'config' => []]], 'edges' => []], 'broken' => 'no graph'] as $slug => $graph) {
            $this->scheduled([$this->entry()], slug: $slug);
            DB::table('plexus_versions')->where('id', $this->version->getKey())->update(['graph' => json_encode($graph)]);
        }
        $this->scheduled([$this->entry()], slug: 'fine');

        $flows = $this->schedules()['flows'];

        $this->assertSame(['gone', 'broken', 'fine'], array_column($flows, 'slug'));
        $asleep = 'Version 1 of this flow does not start at a schedule trigger, so this time starts nothing.';
        $this->assertSame([[null, null, 'trigger.schedule'], [$asleep, $asleep, null]], [array_column($flows, 'kind'), array_column($flows, 'asleep')]);
        $this->assertNotNull($flows[2]['schedules'][0]['next']);
    }

    // Fails without: the try around times(); one flow's last runs that cannot be read would fail every flow's answer
    public function test_a_flow_whose_times_throw_is_reported_and_answers_none_with_a_stamp_no_save_takes(): void
    {
        Exceptions::fake();
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        $this->scheduled([$this->entry('bad')], slug: 'bad');
        $this->scheduled([$this->entry('fine')], slug: 'fine');
        DB::connection(config('plexus.connection'))->beforeExecuting(function (string $query, array $bindings) {
            if (in_array('schedule:bad', $bindings, true)) {
                throw new \RuntimeException('The last runs would not be read.');
            }
        });

        $flows = $this->schedules()['flows'];

        Exceptions::assertReportedCount(1);
        $this->assertSame([['bad', 'trigger.schedule', 0], ['fine', 'trigger.schedule', 1]], array_map(fn (array $flow) => [$flow['slug'], $flow['kind'], count($flow['schedules'])], $flows));
        $this->putJson('/plexus/api/flows/bad/schedules', ['schedules' => [], 'stamp' => $flows[0]['stamp']])->assertUnprocessable();
        $this->assertSame('bad', $this->flow->newQuery()->where('slug', 'bad')->sole()->setting('schedules.0.name'));
    }

    // Fails without: the queue's sentence kept for a listed flow; a host with no flow would be warned of its queue
    public function test_no_flow_answers_an_empty_list(): void
    {
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);

        $answer = $this->schedules();

        $this->assertSame(['scheduler', 'queue', 'can', 'flows'], array_keys($answer));
        $this->assertSame([[], null], [$answer['flows'], $answer['queue']]);
    }

    // Fails without: the queue's sentence in the answer
    public function test_the_queue_sentence_is_given_when_a_listed_flow_starts_at_a_schedule_trigger_and_the_queue_is_sync(): void
    {
        $this->scheduled([$this->entry()]);
        $this->assertNull($this->schedules()['queue']);

        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $answer = $this->schedules();
        $this->assertSame('The times cannot run on this host: its queue would play a run inside the scheduler.', $answer['queue']);
        $this->assertNull($answer['flows'][0]['schedules'][0]['next']);
    }

    // Fails without: the queue's sentence kept for a flow that starts at a schedule trigger
    public function test_the_queue_sentence_is_null_when_no_listed_flow_starts_at_one(): void
    {
        $this->scheduled([$this->entry()], trigger: 'trigger.chat');
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);

        $answer = $this->schedules();

        $this->assertCount(1, $answer['flows']);
        $this->assertNull($answer['queue']);
    }

    // Fails without: ran_at read from the tick's row
    public function test_the_scheduler_is_known_with_its_instant_after_a_tick(): void
    {
        $this->scheduled([]);
        $this->tick('2026-12-12 18:14:20');
        $this->travelTo('2026-12-12 18:15:00');

        $this->assertSame(['known' => true, 'ran_at' => '2026-12-12T18:14:20+00:00', 'now' => '2026-12-12T18:15:00+00:00'], $this->schedules()['scheduler']);
    }

    // Fails without: known asked of the table; of the row, a host that has only just migrated would not be known
    public function test_the_scheduler_is_known_with_no_instant_before_any_tick(): void
    {
        $scheduler = $this->schedules()['scheduler'];

        $this->assertSame([true, null], [$scheduler['known'], $scheduler['ran_at']]);
    }

    // Fails without: Tick::migrated() asked before the row; the missing table would be reported as a fault
    public function test_the_scheduler_is_not_known_without_the_table(): void
    {
        Exceptions::fake();
        $this->scheduled([$this->entry()]);

        $this->withoutTicksMigration(function () {
            $answer = $this->schedules();

            $this->assertSame([false, null], [$answer['scheduler']['known'], $answer['scheduler']['ran_at']]);
            $this->assertSame(['decide'], array_column($answer['flows'], 'slug'));
            Exceptions::assertNothingReported();
        });
    }

    // Fails without: the try around lastRan(); a table rolled back after it was seen is still remembered as there
    public function test_the_scheduler_is_not_known_when_its_row_cannot_be_read(): void
    {
        Exceptions::fake();
        $this->scheduled([$this->entry()]);

        $this->withoutTicksMigration(function () {
            Cache::forever('plexus:ticks-table', true);
            $this->assertTrue(Tick::migrated());

            $answer = $this->schedules();

            Exceptions::assertReportedCount(1);
            $this->assertSame([false, null], [$answer['scheduler']['known'], $answer['scheduler']['ran_at']]);
            $this->assertSame(['decide'], array_column($answer['flows'], 'slug'));
        });
    }

    // Fails without: now taken in UTC, as ran_at is stored
    public function test_now_is_the_servers_clock(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Vilnius');

        try {
            $this->travelTo('2026-12-12 20:15:00');

            $this->assertSame('2026-12-12T18:15:00+00:00', $this->schedules()['scheduler']['now']);
        } finally {
            date_default_timezone_set($previous);
        }
    }

    // Fails without: the active versions read in one statement, and the times asked only of a flow that is listed
    public function test_a_flow_that_is_not_listed_costs_no_statement_of_its_own(): void
    {
        $this->scheduled([$this->entry()], slug: 'timed');
        $this->scheduled([], trigger: 'trigger.webhook', slug: 'hook-1');
        $this->statements();
        $one = $this->statements();

        foreach (range(2, 20) as $number) {
            $this->scheduled([], trigger: 'trigger.webhook', slug: "hook-{$number}");
        }
        $twenty = $this->statements();

        $this->assertNotEmpty($one);
        $this->assertSame(count($one), count($twenty), implode("\n", $twenty));
        $this->assertSame([], array_values(array_filter($twenty, fn (string $sql) => str_contains($sql, 'plexus_hook_tokens'))));
    }

    // Fails without: the columns of the flows named in SchedulesResource
    public function test_the_flows_are_read_without_their_cases(): void
    {
        $this->scheduled([$this->entry()]);

        $flows = array_values(array_filter($this->statements(), fn (string $sql) => str_contains($sql, 'plexus_flows')));

        $this->assertCount(1, $flows);
        $this->assertStringNotContainsString('cases', $flows[0]);
        $this->assertStringNotContainsString('*', $flows[0]);
    }

    // Fails without: a read made of selects alone
    public function test_the_read_writes_nothing(): void
    {
        $this->scheduled([$this->entry()]);
        $this->queued(['triggered_by' => 'schedule', 'caller' => 'schedule:monday-morning', 'queued_at' => now()->subMinutes(20), 'started_at' => now()->subMinutes(20)]);

        $statements = $this->statements();

        $this->assertNotEmpty($statements);
        foreach ($statements as $sql) {
            $this->assertStringStartsWith('select', strtolower(ltrim($sql, '( ')), $sql);
        }
    }
}
