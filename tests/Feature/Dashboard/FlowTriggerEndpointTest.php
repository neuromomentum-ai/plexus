<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Dashboard\Resources\FlowResource;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\HookToken;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Offers\Tokens as AgentTokens;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** How a flow is started, as the flow's answer says it: its times, its address and tokens, and what of it sleeps. */
class FlowTriggerEndpointTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        if (str_starts_with($this->name(), 'test_hooks_on')) {
            $app['config']->set('plexus.hooks', ['path' => 'hooks']);
        }
        if (str_starts_with($this->name(), 'test_hooks_off_by_a_path_with_a_fault')) {
            $app['config']->set('plexus.hooks', ['path' => '/hooks']);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    private function trigger(string $slug = 'decide'): array
    {
        return $this->getJson("/plexus/api/flows/{$slug}")->assertOk()->json('trigger');
    }

    /** @return list<string> the statements one read of the flow's answer makes */
    private function statements(string $slug = 'decide'): array
    {
        $sql = [];
        DB::listen(function (QueryExecuted $query) use (&$sql) {
            $sql[] = $query->sql;
        });
        $this->getJson("/plexus/api/flows/{$slug}")->assertOk();

        return $sql;
    }

    private function named(array $statements, string $table): int
    {
        return count(array_filter($statements, fn (string $sql) => str_contains($sql, $table)));
    }

    private function token(string $name = 'github'): array
    {
        return $this->app->make(Tokens::class)->make($this->flow, $name, 'tests');
    }

    public function test_a_flow_started_by_a_schedule_answers_each_time_in_words_with_its_last_run_and_its_next_time(): void
    {
        $this->travelTo('2026-12-07 06:00:30');
        $this->scheduled([
            $this->entry('monday-morning', '0 8 * * 1'),
            $this->entry('month-end', '0 7 1 * *', on: false),
            $this->entry('odd', '0 9-17 * * *', 'America/New_York'),
        ]);
        $this->queued(['triggered_by' => 'schedule', 'caller' => 'schedule:monday-morning', 'status' => 'done', 'cost_usd' => '0.030000', 'queued_at' => '2026-11-30 06:00:00', 'started_at' => '2026-11-30 06:00:01']);
        $last = $this->queued(['triggered_by' => 'schedule', 'caller' => 'schedule:monday-morning', 'status' => 'done', 'cost_usd' => '0.030000', 'queued_at' => '2026-12-07 06:00:00', 'started_at' => '2026-12-07 06:00:01']);
        $refused = $this->queued(['triggered_by' => 'schedule', 'caller' => 'schedule:month-end', 'status' => 'refused', 'failure' => 'budget', 'queued_at' => '2026-12-01 05:00:00', 'started_at' => '2026-12-01 05:00:00']);
        $this->queued(['triggered_by' => 'manual', 'caller' => 'schedule:monday-morning', 'status' => 'done']);

        $trigger = $this->trigger();

        $this->assertSame(['kind', 'schedules', 'hooks', 'asleep', 'queue', 'stamp', 'takes', 'runs_now', 'listener'], array_keys($trigger));
        $this->assertSame('trigger.schedule', $trigger['kind']);
        $this->assertSame([
            [
                'name' => 'monday-morning', 'cron' => '0 8 * * 1', 'words' => 'Every Monday at 08:00', 'timezone' => 'Europe/Vilnius', 'on' => true,
                'last' => ['id' => $last->getKey(), 'status' => 'done', 'failure' => null, 'expired' => false, 'at' => '2026-12-07T08:00:00+02:00', 'cost_usd' => '0.030000', 'called_model' => false],
                // Each entry carries its input, for a page that saves the whole list.
                'next' => '2026-12-14T08:00:00+02:00', 'fault' => null, 'input' => ['text' => 'Summarise last week.'], 'misfit' => [], 'missed' => null,
            ],
            [
                'name' => 'month-end', 'cron' => '0 7 1 * *', 'words' => 'On day 1 of every month at 07:00', 'timezone' => 'Europe/Vilnius', 'on' => false,
                'last' => ['id' => $refused->getKey(), 'status' => 'refused', 'failure' => 'budget', 'expired' => false, 'at' => '2026-12-01T07:00:00+02:00', 'cost_usd' => null, 'called_model' => false],
                'next' => null, 'fault' => null, 'input' => ['text' => 'Summarise last week.'], 'misfit' => [], 'missed' => null,
            ],
            [
                'name' => 'odd', 'cron' => '0 9-17 * * *', 'words' => null, 'timezone' => 'America/New_York', 'on' => true,
                'last' => null, 'next' => '2026-12-07T09:00:00-05:00', 'fault' => null, 'input' => ['text' => 'Summarise last week.'], 'misfit' => [], 'missed' => null,
            ],
        ], $trigger['schedules']);
        $this->assertSame([[], null], [$trigger['asleep'], $trigger['queue']]);
    }

    public function test_the_stamp_is_of_the_times_alone(): void
    {
        $this->scheduled([$this->entry('monday-morning', '0 8 * * 1')], ['budget' => ['day' => 5, 'month' => 50, 'usd_rate' => 1, 'currency' => 'USD']]);

        $stamp = $this->trigger()['stamp'];
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $stamp);
        $this->assertSame($stamp, $this->trigger()['stamp'], 'Two reads of the same times give the same stamp.');

        $this->flow->update(['settings' => ['budget' => ['day' => 9, 'month' => 90, 'usd_rate' => 1, 'currency' => 'USD'], 'schedules' => [$this->entry('monday-morning', '0 8 * * 1')]]]);
        $this->assertSame($stamp, $this->trigger()['stamp'], 'Another budget does not move the stamp of the times.');

        $before = $this->flow->fresh()->updated_at;
        $this->travel(5)->seconds();
        $this->flow->fresh()->update(['active_version_id' => $this->version->getKey()]);
        $this->flow->fresh()->touch();
        $this->assertNotEquals($before, $this->flow->fresh()->updated_at);
        $this->assertSame($stamp, $this->trigger()['stamp'], 'A flow row that moved for another reason does not move the stamp.');

        $this->flow->fresh()->update(['settings' => ['budget' => ['day' => 9, 'month' => 90, 'usd_rate' => 1, 'currency' => 'USD'], 'schedules' => [$this->entry('monday-morning', '0 8 * * 1', on: false)]]]);
        $this->assertNotSame($stamp, $this->trigger()['stamp'], 'An entry switched off is another stamp.');
    }

    public function test_each_time_answers_its_input_as_an_object_or_none_when_it_is_not_one(): void
    {
        $this->scheduled([
            $this->entry('empty', input: []),
            $this->entry('text', input: ['text' => 'Hello', 'n' => 1.5]),
        ]);

        $answer = $this->getJson('/plexus/api/flows/decide')->assertOk();
        $this->assertSame([], $answer->json('trigger.schedules.0.input'));
        $this->assertStringContainsString('"input":{}', $answer->getContent(), 'An empty input is an object in the JSON.');
        $this->assertSameStored(['text' => 'Hello', 'n' => 1.5], $answer->json('trigger.schedules.1.input'));

        // Written past the check, as a database edited by hand would hold it.
        $this->flow->update(['settings' => ['schedules' => [$this->entry('empty', input: [])]]]);
        foreach (['"x"', '[1,2]'] as $bad) {
            $raw = '{"schedules":[{"name":"bad","cron":"0 8 * * 1","timezone":"UTC","input":'.$bad.',"on":true}]}';
            DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => $raw]);
            $this->assertNull($this->getJson('/plexus/api/flows/decide')->assertOk()->json('trigger.schedules.0.input'), $bad);
        }
    }

    public function test_two_statements_read_every_entrys_last_run_and_one_the_tokens(): void
    {
        $this->scheduled([]);
        $none = $this->statements();

        $entries = [];
        foreach (['one', 'two', 'three', 'four', 'five'] as $name) {
            $entries[] = $this->entry($name);
            $this->queued(['triggered_by' => 'schedule', 'caller' => "schedule:{$name}", 'status' => 'done']);
            $this->queued(['triggered_by' => 'schedule', 'caller' => "schedule:{$name}", 'status' => 'done']);
        }
        $this->flow->update(['settings' => ['schedules' => array_slice($entries, 0, 1)]]);
        $one = $this->statements();
        $this->flow->update(['settings' => ['schedules' => $entries]]);
        $five = $this->statements();
        foreach (['a', 'b', 'c'] as $name) {
            $this->token($name);
        }
        $tokened = $this->statements();

        $this->assertSame($this->named($none, 'plexus_runs') + 2, $this->named($one, 'plexus_runs'));
        $this->assertSame($this->named($one, 'plexus_runs'), $this->named($five, 'plexus_runs'));
        $this->assertSame([1, 1], [$this->named($none, 'plexus_hook_tokens'), $this->named($tokened, 'plexus_hook_tokens')]);
    }

    // Fails without: the ids asked for first, in an index alone; MySQL reads every run for `id in (select max(id) ...)`
    public function test_the_last_runs_are_read_by_ids_that_a_statement_of_their_own_finds_by_the_caller_alone(): void
    {
        $this->scheduled([$this->entry('one'), $this->entry('two')]);
        foreach (['one', 'two', 'two'] as $name) {
            $last[$name] = $this->queued(['triggered_by' => 'schedule', 'caller' => "schedule:{$name}", 'status' => 'done'])->getKey();
        }

        $statements = $this->statements();
        $of = fn (string $part) => array_values(array_filter($statements, fn (string $sql) => str_contains($sql, 'plexus_runs') && str_contains($sql, $part)));

        $this->assertSame(array_values($last), array_column(array_column($this->trigger()['schedules'], 'last'), 'id'));
        $this->assertCount(1, $of('max(id)'));
        // A column that no index holds beside the caller would have each run of the times read.
        $this->assertStringNotContainsString('triggered_by', $of('max(id)')[0]);
        $this->assertCount(1, $of('called_model'));
        $this->assertStringNotContainsString('max(id)', $of('called_model')[0]);
    }

    public function test_a_last_run_whose_caller_is_of_another_case_is_found_by_the_database_that_compares_so(): void
    {
        $this->scheduled([$this->entry('Monday')]);
        $run = $this->queued(['triggered_by' => 'schedule', 'caller' => 'schedule:monday', 'status' => 'done']);

        $schedules = $this->trigger()['schedules'];
        $this->assertCount(1, $schedules);
        $last = $schedules[0]['last'];

        // MariaDB compares a caller without regard to case, so the statement finds it; SQLite does not, and the entry has none.
        if (DB::connection()->getDriverName() === 'mariadb' || DB::connection()->getDriverName() === 'mysql') {
            $this->assertSame($run->getKey(), $last['id']);
        } else {
            $this->assertNull($last);
        }
    }

    public function test_reading_a_flow_whose_last_scheduled_run_is_past_its_minutes_closes_nothing(): void
    {
        $this->travelTo('2026-12-07 06:00:30');
        $this->scheduled([$this->entry('monday-morning')]);
        $run = $this->queued(['triggered_by' => 'schedule', 'caller' => 'schedule:monday-morning', 'queued_at' => now()->subMinutes(20), 'started_at' => now()->subMinutes(20)]);
        Event::fake([RunEnded::class]);

        $statements = $this->statements();
        $schedules = $this->trigger()['schedules'];
        $this->assertCount(1, $schedules);
        $last = $schedules[0]['last'];

        $this->assertSame(['queued', true], [$last['status'], $last['expired']]);
        $this->assertSame('queued', $run->fresh()->status);
        Event::assertNotDispatched(RunEnded::class);
        $this->assertNotEmpty($statements);
        foreach ($statements as $sql) {
            $this->assertStringStartsWith('select', strtolower(ltrim($sql, '( ')), $sql);
        }
    }

    public function test_a_flow_that_holds_times_but_is_started_otherwise_says_what_sleeps(): void
    {
        $two = [$this->entry('one'), $this->entry('two')];

        $this->scheduled($two, trigger: 'trigger.chat', slug: 'chat');
        $trigger = $this->trigger('chat');
        $this->assertSame(['Version 1 of this flow does not start at a schedule trigger, so these 2 times start nothing.'], $trigger['asleep']);
        $this->assertSame([null, null], array_column($trigger['schedules'], 'next'));

        $this->scheduled([$this->entry('one')], trigger: 'trigger.manual', slug: 'manual');
        $this->assertSame(['Version 1 of this flow does not start at a schedule trigger, so this time starts nothing.'], $this->trigger('manual')['asleep']);

        // Two times and two tokens at a webhook: only the times sleep.
        $this->scheduled($two, trigger: 'trigger.webhook', slug: 'hook');
        $this->token('a');
        $this->token('b');
        $this->assertSame(['Version 1 of this flow does not start at a schedule trigger, so these 2 times start nothing.'], $this->trigger('hook')['asleep']);

        $this->scheduled([], trigger: 'trigger.schedule', slug: 'timed');
        $this->token('a');
        $this->token('b');
        $this->assertSame(['This flow holds 2 tokens, and its address answers nobody: its active version, 1, is started by a schedule, not by a webhook.'], $this->trigger('timed')['asleep']);
    }

    public function test_one_token_and_one_time_say_it_in_the_singular(): void
    {
        $this->scheduled([], trigger: 'trigger.schedule');
        $this->token();

        $this->assertSame(['This flow holds 1 token, and its address answers nobody: its active version, 1, is started by a schedule, not by a webhook.'], $this->trigger()['asleep']);
    }

    public function test_a_flow_with_no_active_version_or_a_host_trigger_or_nothing_to_sleep_says_so(): void
    {
        $this->scheduled([$this->entry('one'), $this->entry('two')], trigger: 'trigger.chat');
        $this->flow->update(['active_version_id' => null]);
        $trigger = $this->trigger();
        $this->assertNull($trigger['kind']);
        $this->assertSame(['This flow has no active version, so these 2 times start nothing.'], $trigger['asleep']);

        $this->app->make(Registry::class)->node(new class('trigger.custom', fn () => null) extends ClosureNode
        {
            public function trigger(): bool
            {
                return true;
            }
        });
        $this->scheduled([$this->entry('one'), $this->entry('two')], trigger: 'trigger.custom', slug: 'host');
        $trigger = $this->trigger('host');
        $this->assertSame('trigger.custom', $trigger['kind']);
        $this->assertSame(['Version 1 of this flow does not start at a schedule trigger, so these 2 times start nothing.'], $trigger['asleep']);
        $this->token();
        $this->assertSame(
            ['Version 1 of this flow does not start at a schedule trigger, so these 2 times start nothing.', 'This flow holds 1 token, and its address answers nobody: its active version, 1, does not start at a webhook trigger.'],
            $this->trigger('host')['asleep'],
        );

        $this->scheduled([], trigger: 'trigger.chat', slug: 'plain');
        $this->assertSame([], $this->trigger('plain')['asleep']);
    }

    public function test_a_queue_that_would_play_a_run_where_nobody_waits_is_told_for_a_schedule_or_a_webhook(): void
    {
        $this->scheduled([$this->entry('one')]);
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $trigger = $this->trigger();
        $this->assertSame('The times cannot run on this host: its queue would play a run inside the scheduler.', $trigger['queue']);
        $this->assertNull($trigger['schedules'][0]['next']);

        $this->scheduled([], trigger: 'trigger.webhook');
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $this->assertSame('The address cannot start a run on this host: its queue would play the run inside the request.', $this->trigger()['queue']);

        $this->scheduled([], trigger: 'trigger.chat');
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $this->assertNull($this->trigger()['queue']);
    }

    // Fails without: an empty PLEXUS_QUEUE_CONNECTION read as the default connection, where the trigger warned that nothing could start.
    public function test_an_empty_queue_connection_on_a_default_a_worker_plays_is_no_warning(): void
    {
        $this->scheduled([$this->entry('one')]);
        config(['plexus.queue.connection' => '', 'queue.default' => 'database']);
        $this->assertNull($this->trigger()['queue']);

        $this->scheduled([], trigger: 'trigger.webhook');
        config(['plexus.queue.connection' => '', 'queue.default' => 'database']);
        $this->assertNull($this->trigger()['queue']);
    }

    public function test_an_entry_stored_past_the_check_is_told_not_thrown(): void
    {
        $this->scheduled([]);
        DB::table('plexus_flows')->update(['settings' => json_encode(['schedules' => [
            $this->entry('far', timezone: 'Mars/Olympus'), $this->entry('short', '0 8 * *'), $this->entry('fine'),
        ]])]);

        $schedules = $this->trigger()['schedules'];
        $this->assertCount(3, $schedules);

        $zone = 'This time cannot be read on this host, so it starts nothing: its timezone, Mars/Olympus, is not one PHP lists here. Edit it or switch it off.';
        $cron = 'This time cannot be read on this host, so it starts nothing: its cron expression, 0 8 * *, cannot be read here. Edit it or switch it off.';
        $this->assertSame([$zone, null, 'Every Monday at 08:00'], [$schedules[0]['fault'], $schedules[0]['next'], $schedules[0]['words']]);
        $this->assertSame([$cron, null, null], [$schedules[1]['fault'], $schedules[1]['next'], $schedules[1]['words']]);
        $this->assertNull($schedules[2]['fault']);
        $this->assertNotNull($schedules[2]['next']);
    }

    public function test_an_entry_whose_timezone_holds_a_nul_byte_is_told_not_thrown_and_its_last_run_is_told_in_utc(): void
    {
        $this->scheduled([]);
        DB::table('plexus_flows')->update(['settings' => json_encode(['schedules' => [$this->entry('nul', timezone: "Europe/Vilnius\0x"), $this->entry('fine')]])]);
        $this->queued(['triggered_by' => 'schedule', 'caller' => 'schedule:nul', 'status' => 'done']);

        $schedules = $this->trigger()['schedules'];

        $this->assertCount(2, $schedules);
        $this->assertSame(['This time cannot be read on this host, so it starts nothing: its timezone, Europe/Vilniusx, is not one PHP lists here. Edit it or switch it off.', null], [$schedules[0]['fault'], $schedules[0]['next']]);
        $this->assertStringEndsWith('+00:00', $schedules[0]['last']['at']);
        $this->assertNull($schedules[1]['fault']);
        $this->assertNotNull($schedules[1]['next']);
    }

    /** The fault of the one time stored past the check with these, read from the flow's answer. */
    private function faultOf(string $cron, mixed $timezone): ?string
    {
        DB::table('plexus_flows')->update(['settings' => json_encode(['schedules' => [['cron' => $cron, 'timezone' => $timezone] + $this->entry()]])]);

        return $this->trigger()['schedules'][0]['fault'];
    }

    // Fails without: the timezone tried before the expression in TriggerResource::fault()
    public function test_a_fault_names_the_timezone_first_then_the_expression(): void
    {
        $this->scheduled([]);

        $this->assertSame('This time cannot be read on this host, so it starts nothing: its timezone, Mars/Olympus, is not one PHP lists here. Edit it or switch it off.', $this->faultOf('61 * * * *', 'Mars/Olympus'));
        $this->assertSame('This time cannot be read on this host, so it starts nothing: its cron expression, 61 * * * *, cannot be read here. Edit it or switch it off.', $this->faultOf('61 * * * *', 'Europe/Vilnius'));
        $this->assertNull($this->faultOf('0 8 * * 1', 'Europe/Vilnius'));
    }

    // Fails without: the control characters and line separators removed and the cut at 64 in TriggerResource::quoted()
    public function test_a_fault_quotes_a_stored_value_cut_and_without_control_characters(): void
    {
        $this->scheduled([]);

        $zone = "Ma\0rs/\n\u{1b}[31m\u{202e}\u{2028}\u{2029}".str_repeat('ž', 300);
        $this->assertSame('This time cannot be read on this host, so it starts nothing: its timezone, Mars/[31m'.str_repeat('ž', 55).', is not one PHP lists here. Edit it or switch it off.', $this->faultOf('0 8 * * 1', $zone));
        $this->assertSame('This time cannot be read on this host, so it starts nothing: its cron expression, '.str_repeat('9', 64).', cannot be read here. Edit it or switch it off.', $this->faultOf("\t".str_repeat('9', 300), 'UTC'));
    }

    // Fails without: the sentences that quote nothing, for a value that is empty or that, as quoted, this host does read
    public function test_a_fault_quotes_no_value_that_is_empty_or_that_would_be_read_as_quoted(): void
    {
        $this->scheduled([]);
        $zone = 'This time cannot be read on this host, so it starts nothing: it holds no timezone that can be read here. Edit it or switch it off.';
        $cron = 'This time cannot be read on this host, so it starts nothing: it holds no cron expression that can be read here. Edit it or switch it off.';

        foreach (['', "\0\n", 7, null, "Europe/Vilnius\0"] as $stored) {
            $this->assertSame($zone, $this->faultOf('0 8 * * 1', $stored), var_export($stored, true));
        }
        foreach (['', "\0\n", "0 8 * * 1\0"] as $stored) {
            $this->assertSame($cron, $this->faultOf($stored, 'UTC'), var_export($stored, true));
        }
    }

    // Fails without: an unchanged value always quoted in TriggerResource::quoted(), and a changed one read as NextTimes reads it
    public function test_a_fault_quotes_an_expression_that_is_taken_and_cannot_be_counted(): void
    {
        $sentence = 'This time cannot be read on this host, so it starts nothing: its cron expression, 0 22-2 * * *, cannot be read here. Edit it or switch it off.';

        // An ordinary save stores it: the library refuses it only when its next date is counted.
        $this->scheduled([$this->entry(cron: '0 22-2 * * *')]);
        $this->assertSame($sentence, $this->trigger()['schedules'][0]['fault']);

        $this->assertSame($sentence, $this->faultOf("0 22-2 * * *\0", 'UTC'), 'Cleaned, it still cannot be counted.');

        // Stored as it is quoted, it is quoted whatever a second reading says: the first one threw.
        $fault = (new \ReflectionMethod(TriggerResource::class, 'fault'))->invoke($this->app->make(TriggerResource::class), ['cron' => '0 8 * * 1', 'timezone' => 'UTC', 'on' => true], true);
        $this->assertStringContainsString('its cron expression, 0 8 * * 1, cannot be read here', $fault);
    }

    // Fails without: a timezone left out only when what cleaning made of it would be read
    public function test_a_fault_quotes_a_timezone_unless_cleaning_made_it_one_that_is_read(): void
    {
        $this->scheduled([]);
        $sentence = fn (string $zone) => "This time cannot be read on this host, so it starts nothing: its timezone, {$zone}, is not one PHP lists here. Edit it or switch it off.";

        $this->assertSame($sentence('Europe/Vilnius?'), $this->faultOf('0 8 * * 1', 'Europe/Vilnius?'));
        $this->assertSame($sentence('Mars/Olympus'), $this->faultOf('0 8 * * 1', "Mars/Olympus\0"));
        $this->assertStringContainsString('it holds no timezone that can be read here', $this->faultOf('0 8 * * 1', "Europe/\0Vilnius"));
    }

    // Fails without: a stored time that cannot be read let through switched off
    public function test_a_time_that_cannot_be_read_is_switched_off_and_then_deleted(): void
    {
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        $this->scheduled([]);
        $this->assertStringEndsWith(' Edit it or switch it off.', $this->faultOf('0 8 * * 1', 'Mars/Olympus'));

        $off = $this->entry(timezone: 'Mars/Olympus', on: false);
        $this->putJson('/plexus/api/flows/decide/schedules', ['schedules' => [$off], 'stamp' => $this->trigger()['stamp']])->assertOk();
        $this->assertStringEndsWith(' Edit it or delete it.', $this->trigger()['schedules'][0]['fault']);

        $this->putJson('/plexus/api/flows/decide/schedules', ['schedules' => [], 'stamp' => $this->trigger()['stamp']])->assertOk();
        $this->assertSame([], $this->trigger()['schedules']);
    }

    // Fails without: mb_scrub() in TriggerResource::quoted(); preg_replace() answers null for text that is not UTF-8
    public function test_a_fault_of_a_value_that_is_not_utf_8_is_still_json(): void
    {
        $fault = (new \ReflectionMethod(TriggerResource::class, 'fault'))->invoke($this->app->make(TriggerResource::class), ['cron' => '0 8 * * 1', 'timezone' => "Mars\xff/Olympus", 'on' => true], true);

        $this->assertSame('This time cannot be read on this host, so it starts nothing: its timezone, Mars?/Olympus, is not one PHP lists here. Edit it or switch it off.', $fault);
        $this->assertIsString(json_encode($fault));
    }

    public function test_hooks_off_with_no_path_names_none(): void
    {
        $this->scheduled([]);

        $hooks = $this->trigger()['hooks'];

        $this->assertSame([null, 'No address answers on this host: its configuration names no path for hooks.'], [$hooks['address'], $hooks['off']]);
    }

    public function test_hooks_off_by_a_path_with_a_fault_says_the_fault(): void
    {
        $this->scheduled([]);

        $hooks = $this->trigger()['hooks'];

        $this->assertSame([null, 'No address answers on this host: plexus.hooks.path must be segments of letters, digits, - or _ with one slash between them, at most 100 characters.'], [$hooks['address'], $hooks['off']]);
    }

    public function test_hooks_off_by_a_path_named_after_the_routes_were_cached_says_to_cache_them_again(): void
    {
        $this->scheduled([]);
        config(['plexus.hooks.path' => 'hooks']);

        $hooks = $this->trigger()['hooks'];

        $this->assertSame([null, 'No address answers on this host: its cached routes hold none; cache them again.'], [$hooks['address'], $hooks['off']]);
    }

    public function test_hooks_on_answers_the_address_whatever_the_kind(): void
    {
        $this->scheduled([], trigger: 'trigger.chat');

        $hooks = $this->trigger()['hooks'];

        $this->assertSame(['http://localhost/hooks/decide', null], [$hooks['address'], $hooks['off']]);
    }

    public function test_the_tokens_are_listed_without_their_hash_or_anything_of_it(): void
    {
        $this->travelTo('2026-12-07 06:00:30');
        $this->scheduled([]);
        [$first, $firstToken] = $this->token('github');
        [$second, $secondToken] = $this->token('stripe');
        HookToken::query()->whereKey($second->getKey())->update(['last_used_at' => '2026-12-06 10:00:00']);

        $response = $this->getJson('/plexus/api/flows/decide')->assertOk();
        $tokens = $response->json('trigger.hooks.tokens');

        $this->assertSame([$first->getKey(), $second->getKey()], array_column($tokens, 'id'));
        $this->assertSame([
            ['id' => $first->getKey(), 'name' => 'github', 'last_four' => substr($firstToken, -4), 'author' => 'tests', 'created_at' => '2026-12-07T06:00:30+00:00', 'last_used_at' => null],
            ['id' => $second->getKey(), 'name' => 'stripe', 'last_four' => substr($secondToken, -4), 'author' => 'tests', 'created_at' => '2026-12-07T06:00:30+00:00', 'last_used_at' => '2026-12-06T10:00:00+00:00'],
        ], $tokens);
        $content = $response->getContent();
        foreach ([$firstToken, $secondToken] as $token) {
            $this->assertStringNotContainsString($token, $content);
            $this->assertStringNotContainsString(substr($token, 0, 15), $content);
        }
        foreach (HookToken::query()->pluck('token_hash') as $hash) {
            $this->assertStringNotContainsString($hash, $content);
        }
    }

    /** The site's own time: every morning at 07:00 in Vilnius, an empty input, on. Stored at $at (UTC, the suite's zone). */
    private function morning(string $at = '2026-12-07 04:00:00', bool $on = true, string $trigger = 'trigger.schedule', string $timezone = 'Europe/Vilnius', string $cron = '0 7 * * *'): void
    {
        $this->travelTo($at);
        $this->scheduled([$this->entry('morning', $cron, $timezone, [], $on)], trigger: $trigger);
    }

    /** What the first time of the flow says it missed, read at $at. */
    private function missed(string $at): ?string
    {
        $this->travelTo($at);

        return $this->trigger()['schedules'][0]['missed'];
    }

    private function ran(array $attributes): void
    {
        $this->queued($attributes + ['triggered_by' => 'schedule', 'caller' => 'schedule:morning', 'status' => 'done']);
    }

    public function test_a_time_that_came_ten_minutes_ago_and_started_no_run_says_it_missed(): void
    {
        $this->morning();

        $this->assertSame('2026-12-07T07:00:00+02:00', $this->missed('2026-12-07 05:10:00'));
        $this->assertSame('2026-12-08T07:00:00+02:00', $this->trigger()['schedules'][0]['next'], 'The next time is told as before.');

        // A run of the day before is no run of this time.
        $this->ran(['queued_at' => '2026-12-06 05:00:00', 'started_at' => '2026-12-06 05:01:00']);
        $this->assertSame('2026-12-07T07:00:00+02:00', $this->missed('2026-12-07 05:10:00'));
    }

    public function test_a_run_that_a_worker_started_a_minute_after_the_time_says_none_missed(): void
    {
        $this->morning();
        $this->ran(['queued_at' => '2026-12-07 05:00:00', 'started_at' => '2026-12-07 05:01:00']);
        $this->assertNull($this->missed('2026-12-07 05:10:00'));

        // Even a run whose queued time is later than its minute, or which holds only its start.
        $this->ran(['queued_at' => '2026-12-07 05:01:00', 'started_at' => '2026-12-07 05:01:30']);
        $this->assertNull($this->missed('2026-12-07 05:10:00'));
        $this->ran(['queued_at' => null, 'started_at' => '2026-12-07 05:01:00']);
        $this->assertNull($this->missed('2026-12-07 05:10:00'));
    }

    public function test_a_run_still_queued_or_running_for_the_time_says_none_missed(): void
    {
        $this->morning();
        $this->ran(['status' => 'queued', 'queued_at' => '2026-12-07 05:00:00', 'started_at' => '2026-12-07 05:00:00']);
        $this->assertNull($this->missed('2026-12-07 05:10:00'));

        $this->ran(['status' => 'running', 'queued_at' => '2026-12-07 05:00:00', 'started_at' => '2026-12-07 05:01:00']);
        $this->assertNull($this->missed('2026-12-07 05:10:00'));
    }

    public function test_a_run_refused_for_the_time_by_overlap_or_a_fence_says_none_missed(): void
    {
        // A refused run started nothing, but the scheduler ran: the sentence is of the scheduler, not of the run.
        $this->morning();
        $this->ran(['status' => 'refused', 'failure' => 'overlap', 'queued_at' => '2026-12-07 05:00:00', 'started_at' => '2026-12-07 05:00:00']);
        $this->assertNull($this->missed('2026-12-07 05:10:00'));

        $this->ran(['status' => 'refused', 'failure' => 'budget', 'queued_at' => '2026-12-07 05:00:00', 'started_at' => '2026-12-07 05:00:00']);
        $this->assertNull($this->missed('2026-12-07 05:10:00'));

        $this->ran(['status' => 'failed', 'failure' => 'error', 'queued_at' => '2026-12-07 05:00:00', 'started_at' => '2026-12-07 05:01:00']);
        $this->assertNull($this->missed('2026-12-07 05:10:00'));
    }

    public function test_a_time_that_came_two_minutes_ago_or_less_says_none_missed(): void
    {
        $this->morning();

        $this->assertNull($this->missed('2026-12-07 05:01:30'));
        $this->assertNull($this->missed('2026-12-07 05:02:00'));
        $this->assertSame('2026-12-07T07:00:00+02:00', $this->missed('2026-12-07 05:02:01'));
    }

    public function test_a_time_switched_off_says_none_missed(): void
    {
        $this->morning(on: false);

        $this->assertNull($this->missed('2026-12-07 05:10:00'));
    }

    public function test_a_flow_whose_times_are_asleep_or_whose_queue_would_play_inside_the_scheduler_says_none_missed(): void
    {
        $this->morning(trigger: 'trigger.chat');
        $this->assertNull($this->missed('2026-12-07 05:10:00'));

        $this->flow->update(['active_version_id' => null]);
        $this->assertNull($this->missed('2026-12-07 05:10:00'));

        $this->morning();
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $this->assertNull($this->missed('2026-12-07 05:10:00'));
    }

    public function test_a_time_with_a_fault_says_none_missed(): void
    {
        $this->morning();
        DB::table('plexus_flows')->update(['settings' => json_encode(['schedules' => [
            $this->entry('morning', timezone: 'Mars/Olympus'), $this->entry('short', '0 7 * *'),
        ]])]);

        $this->travelTo('2026-12-14 06:10:00');
        $schedules = $this->trigger()['schedules'];
        $this->assertSame([null, null], array_column($schedules, 'missed'));
        $this->assertSame([
            'This time cannot be read on this host, so it starts nothing: its timezone, Mars/Olympus, is not one PHP lists here. Edit it or switch it off.',
            'This time cannot be read on this host, so it starts nothing: its cron expression, 0 7 * *, cannot be read here. Edit it or switch it off.',
        ], array_column($schedules, 'fault'));
    }

    public function test_a_time_added_or_switched_on_after_its_last_time_came_says_none_missed(): void
    {
        $this->morning('2026-12-07 05:30:00');
        $this->assertNull($this->missed('2026-12-07 05:40:00'), 'Added after its time of the day.');

        // An older run under the same name: its next time came before the flow was changed.
        $this->ran(['queued_at' => '2026-12-05 05:00:00', 'started_at' => '2026-12-05 05:01:00']);
        $this->assertNull($this->missed('2026-12-07 05:40:00'));

        $this->assertSame('2026-12-08T07:00:00+02:00', $this->missed('2026-12-08 05:10:00'), 'The first time after the change that came is told.');
    }

    public function test_a_time_in_vilnius_on_a_host_in_utc_is_due_by_its_own_zone_across_a_change_of_clocks(): void
    {
        $this->assertSame('UTC', date_default_timezone_get());

        // 28 March 2027, the last Sunday of March: Vilnius moves from +02:00 to +03:00, so 07:00 there is 04:00 UTC.
        $this->morning('2027-03-27 03:00:00');
        $this->ran(['queued_at' => '2027-03-27 05:00:00', 'started_at' => '2027-03-27 05:01:00']);

        $this->assertNull($this->missed('2027-03-28 03:59:00'));
        $this->assertSame('2027-03-28T07:00:00+03:00', $this->missed('2027-03-28 04:10:00'), 'Not 05:00 UTC, as a day before.');
    }

    public function test_a_time_in_new_york_on_a_host_in_utc_is_due_by_its_own_zone(): void
    {
        $this->morning('2026-12-07 04:00:00', timezone: 'America/New_York');
        $this->assertNull($this->missed('2026-12-07 05:10:00'), '07:00 in New York is 12:00 UTC.');
        $this->assertSame('2026-12-07T07:00:00-05:00', $this->missed('2026-12-07 12:10:00'));
    }

    public function test_a_time_with_no_run_since_a_change_older_than_the_runs_kept_says_none_missed(): void
    {
        config(['plexus.retention_days' => 90]);
        $this->morning('2026-08-01 00:00:00', cron: '0 7 1 * *');

        // No run, and the flow was changed more than 90 days ago: a pruned run cannot be told from none.
        $this->assertNull($this->missed('2026-12-07 05:10:00'));

        config(['plexus.retention_days' => 200]);
        $this->assertSame('2026-08-01T07:00:00+03:00', $this->missed('2026-12-07 05:10:00'));

        config(['plexus.retention_days' => null]);
        $this->assertSame('2026-08-01T07:00:00+03:00', $this->missed('2026-12-07 05:10:00'), 'Runs kept for ever.');

        // A run kept is evidence whatever the age of the change.
        config(['plexus.retention_days' => 90]);
        $this->ran(['queued_at' => '2026-11-01 05:00:00', 'started_at' => '2026-11-01 05:01:00']);
        $this->assertSame('2026-12-01T07:00:00+02:00', $this->missed('2026-12-07 05:10:00'));
    }

    // Fails without: retention_days read with PositiveInt in TriggerResource, so 0 or '' keeps everything as prune does
    public function test_a_retention_of_zero_or_empty_keeps_everything_so_a_time_with_no_run_still_says_it_missed(): void
    {
        $this->morning('2026-08-01 00:00:00', cron: '0 7 1 * *');

        foreach ([0, '', '0'] as $days) {
            config(['plexus.retention_days' => $days]);
            $this->assertSame('2026-08-01T07:00:00+03:00', $this->missed('2026-12-07 05:10:00'), var_export($days, true).' prunes nothing.');
        }
    }

    public function test_a_missed_time_after_a_run_makes_no_statement_more_than_a_time_switched_off(): void
    {
        $this->morning(on: false);
        $this->ran(['queued_at' => '2026-12-06 05:00:00', 'started_at' => '2026-12-06 05:01:00']);
        $this->travelTo('2026-12-07 05:10:00');
        // Asked of the schema once and remembered, by whichever read asks first.
        Wait::migrated();
        AgentTokens::migrated();
        $off = $this->statements();

        $this->travelTo('2026-12-07 04:00:00');
        $this->flow->update(['settings' => ['schedules' => [$this->entry('morning', '0 7 * * *', input: [])]]]);
        $this->assertSame('2026-12-07T07:00:00+02:00', $this->missed('2026-12-07 05:10:00'));
        $on = $this->statements();

        $this->assertSame($off, $on);
    }

    public function test_a_missed_time_with_no_run_reads_the_days_kept_once_whatever_the_number_of_entries(): void
    {
        $this->morning();
        $this->flow->update(['settings' => ['schedules' => [$this->entry('one', '0 7 * * *', input: []), $this->entry('two', '0 7 * * *', input: []), $this->entry('three', '0 7 * * *', input: [])]]]);
        $this->travelTo('2026-12-07 05:10:00');

        $statements = $this->statements();

        $this->assertSame(['2026-12-07T07:00:00+02:00', '2026-12-07T07:00:00+02:00', '2026-12-07T07:00:00+02:00'], array_column($this->trigger()['schedules'], 'missed'));
        $this->assertSame(1, $this->named($statements, 'max(id)'));
        $this->assertSame(1, count(array_filter($statements, fn (string $sql) => str_starts_with(strtolower($sql), 'select') && str_contains($sql, 'plexus_options') && ! str_contains($sql, 'exists'))));
    }

    // Fails without: times() as of() has them, and no read of the tokens in it
    public function test_the_times_asked_for_alone_are_those_of_the_flows_answer_and_read_no_token(): void
    {
        $this->morning();
        $this->ran(['queued_at' => '2026-12-06 05:00:00', 'started_at' => '2026-12-06 05:01:00']);
        $this->token();
        $this->travelTo('2026-12-07 05:10:00');
        $trigger = $this->trigger();
        $this->assertSame(['2026-12-07T07:00:00+02:00', 'done'], [$trigger['schedules'][0]['missed'], $trigger['schedules'][0]['last']['status']]);

        $sql = [];
        DB::listen(function (QueryExecuted $query) use (&$sql) {
            $sql[] = $query->sql;
        });
        $times = $this->app->make(TriggerResource::class)->times(Flow::bySlug('decide'), true);

        $this->assertSame(['kind', 'schedules', 'asleep', 'stamp', 'takes', 'runs_now'], array_keys($times));
        $this->assertSame([$trigger['kind'], $trigger['schedules'], null, $trigger['stamp']], [$times['kind'], json_decode(json_encode($times['schedules']), true), $times['asleep'], $times['stamp']]);
        $this->assertSame([1, 0], [$this->named($sql, 'plexus_flows'), $this->named($sql, 'plexus_hook_tokens')]);
    }

    // Fails without: the sentence for one time in times(); it would count the flow's two
    public function test_the_times_asked_for_alone_say_why_one_of_them_sleeps(): void
    {
        $resource = $this->app->make(TriggerResource::class);
        $this->scheduled([$this->entry('one'), $this->entry('two')], trigger: 'trigger.manual');
        $this->assertSame('Version 1 of this flow does not start at a schedule trigger, so this time starts nothing.', $resource->times($this->flow, true)['asleep']);
        $this->assertTrue($resource->holdsTimes($this->flow));

        $this->flow->update(['active_version_id' => null]);
        $this->assertSame('This flow has no active version, so this time starts nothing.', $resource->times($this->flow->fresh(), true)['asleep']);

        $this->scheduled([], trigger: 'trigger.manual');
        $this->assertNull($resource->times($this->flow, true)['asleep']);
        $this->assertFalse($resource->holdsTimes($this->flow));
    }

    // Fails without: the $queued that times() is given; a time that the queue would play inside the scheduler has no next
    public function test_the_times_of_a_host_whose_queue_would_play_inside_the_scheduler_have_no_next_time(): void
    {
        $resource = $this->app->make(TriggerResource::class);
        $this->scheduled([$this->entry()]);
        $this->assertNull($resource->scheduleQueue());
        $this->assertNotNull($resource->times($this->flow, true)['schedules'][0]['next']);

        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $this->assertSame('The times cannot run on this host: its queue would play a run inside the scheduler.', $resource->scheduleQueue());
        $this->assertNull($resource->times($this->flow, false)['schedules'][0]['next']);
    }

    public function test_the_summary_is_what_it_was(): void
    {
        $this->scheduled([$this->entry('one')]);

        $response = $this->getJson('/plexus/api/flows/decide')->assertOk();

        $this->assertSame(
            ['flow', 'trigger', 'can', 'fences', 'actor', 'run_now', 'cases_box', 'threads_box', 'tool'],
            array_keys($response->json()),
        );
        $this->assertSame(
            json_decode(json_encode($this->app->make(FlowResource::class)->summary(Flow::bySlug('decide'))), true),
            $response->json('flow'),
        );
        $list = $this->getJson('/plexus/api/flows')->assertOk()->getContent();
        $this->assertStringNotContainsString('"trigger"', $list);
        $this->assertStringNotContainsString('schedules', $list);
    }
}
