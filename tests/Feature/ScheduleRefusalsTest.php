<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Tests\Support\HoldsAToolGone;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\Support\WithoutQueuedMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ScheduleRefusalsTest extends TestCase
{
    use HoldsAToolGone;
    use RefreshDatabase;
    use ScheduledFlow;
    use TakesInput;
    use WithoutQueuedMigration;

    /** A row such as an entry of the flow `decide` could have left, started this many minutes before now. */
    private function earlier(array $attributes = [], int $minutesAgo = 0): Run
    {
        return $this->queued($attributes + [
            'triggered_by' => 'schedule',
            'caller' => 'schedule:every-minute',
            'started_at' => now()->subMinutes($minutesAgo),
            'queued_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    public function test_a_time_that_comes_while_the_entrys_earlier_run_has_not_ended_is_stored_refused_as_overlap()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->scheduled([$this->entry('every-minute', '* * * * *')]);

        $this->tick('2026-12-07 06:00:00');
        $first = Run::sole();
        [$code, $lines] = $this->tick('2026-12-07 06:01:00');

        $this->assertSame(2, Run::count(), 'The second time left a row of its own.');
        $second = Run::query()->whereKeyNot($first->getKey())->sole();
        $this->assertSame([0, ["Stored run {$second->getKey()} of decide as refused (overlap) for the schedule every-minute."]], [$code, $lines]);
        $this->assertSame(
            ['refused', 'overlap', ['text' => ''], 'schedule', 'schedule:every-minute', 'schedule:every-minute:2026-12-07T08:01+02:00', ['text' => 'Summarise last week.']],
            [$second->status, $second->failure, $second->output, $second->triggered_by, $second->caller, $second->request_key, $second->input],
        );
        $this->assertNotNull($second->finished_at);
        $this->assertSame('queued', $first->fresh()->status);
        Queue::assertPushed(RunQueued::class, 1);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($second) && $event->run->failure === 'overlap');

        // The same minute ticked again finds the stored refusal.
        $this->assertSame([0, ["Run {$second->getKey()} of decide already holds this minute of the schedule every-minute."]], $this->tick('2026-12-07 06:01:40'));
        $this->assertSame(2, Run::count());
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: Schedules::fire() catching InputDoesNotFit, where the entry failed in the command's catch and no run was stored
    public function test_a_time_whose_input_does_not_fit_is_stored_refused_as_input_and_the_next_entry_is_asked_for()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $flow = $this->scheduled([$this->entry('morning', '* * * * *', input: []), $this->entry('fits', '* * * * *', input: ['order' => 'a1'])]);
        $this->withInput($flow, [['name' => 'order', 'type' => 'string', 'required' => true]]);

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $refused = Run::query()->where('caller', 'schedule:morning')->sole();
        $this->assertSame(
            ['refused', 'input', 'schedule', [], ['text' => 'The time morning gave an input that version 2 does not take: order is required. Nothing was played and nothing was spent.']],
            [$refused->status, $refused->failure, $refused->triggered_by, $refused->input, $refused->output],
        );
        $this->assertNotNull($refused->finished_at);
        $this->assertSame('schedule:morning:2026-12-07T08:00+02:00', $refused->request_key);
        $fits = Run::query()->where('caller', 'schedule:fits')->sole();
        $this->assertSame('queued', $fits->status);
        $this->assertSame([0, ["Stored run {$refused->getKey()} of decide as refused (input) for the schedule morning.", "Asked for run {$fits->getKey()} of decide for the schedule fits."]], [$code, $lines]);
        Queue::assertPushed(RunQueued::class, 1);
        Event::assertDispatchedTimes(RunEnded::class, 1);

        // The same minute ticked again finds the stored refusal.
        $this->assertSame(2, Run::count());
        $this->tick('2026-12-07 06:00:40');
        $this->assertSame(2, Run::count());
    }

    public function test_two_ticks_of_one_minute_leave_one_run_and_no_refused_row_whatever_the_overlap_says()
    {
        Queue::fake();
        $this->scheduled([$this->entry('every-minute', '* * * * *')]);

        $this->tick('2026-12-07 06:00:05');
        $run = Run::sole();
        $this->assertSame([0, ["Run {$run->getKey()} of decide already holds this minute of the schedule every-minute."]], $this->tick('2026-12-07 06:00:50'));

        $this->assertSame(1, Run::count(), 'The second tick of the minute stored a row of its own.');
        $this->assertSame('queued', $run->fresh()->status);
    }

    public function test_the_second_tick_of_a_minute_whose_first_run_is_queued_never_looks_for_an_overlap()
    {
        Queue::fake();
        $this->scheduled([$this->entry('every-minute', '* * * * *')]);
        $this->tick('2026-12-07 06:00:05');
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            if (str_contains($query->sql, 'plexus_runs')) {
                $statements[] = strtolower($query->sql);
            }
        });

        $this->tick('2026-12-07 06:00:50');

        $this->assertNotEmpty($statements, 'The holder was looked for.');
        foreach ($statements as $sql) {
            $this->assertStringNotContainsString('exists', $sql, 'The look for an overlap was made before the holder was found.');
        }
    }

    #[DataProvider('earlierRuns')]
    public function test_an_earlier_run_that_is_at_it_holds_the_entry_and_one_that_has_ended_does_not(string $status, bool $overlaps)
    {
        Queue::fake();
        $this->scheduled([$this->entry('every-minute', '* * * * *')]);
        $this->travelTo('2026-12-07 06:01:00');
        $old = $this->earlier(['status' => $status], 1);

        $this->tick();

        $this->assertSame(2, Run::count(), 'The time left a row of its own.');
        $next = Run::query()->whereKeyNot($old->getKey())->sole();
        $this->assertSame($overlaps ? ['refused', 'overlap'] : ['queued', null], [$next->status, $next->failure]);
    }

    public static function earlierRuns(): array
    {
        return [
            'running' => ['running', true],
            'queued' => ['queued', true],
            'done' => ['done', false],
            'failed' => ['failed', false],
            'refused' => ['refused', false],
        ];
    }

    #[DataProvider('deadRuns')]
    public function test_a_dead_run_holds_nothing(string $status, int $minutesAgo, bool $overlaps, array $config)
    {
        Queue::fake();
        config($config);
        $this->scheduled([$this->entry('every-minute', '* * * * *')]);
        $this->travelTo('2026-12-07 06:01:00');
        $old = $this->earlier(['status' => $status], $minutesAgo);

        $this->tick();

        $this->assertSame(2, Run::count(), 'The time left a row of its own.');
        $next = Run::query()->whereKeyNot($old->getKey())->sole();
        $this->assertSame($overlaps ? ['refused', 'overlap'] : ['queued', null], [$next->status, $next->failure]);
        $this->assertSame($status, $old->fresh()->status, 'Nothing here closes the old row.');
    }

    public static function deadRuns(): array
    {
        $moved = ['plexus.queued' => ['expire_minutes' => 5], 'plexus.abandoned_minutes' => 30];

        return [
            'queued 14 minutes ago' => ['queued', 14, true, []],
            'queued 16 minutes ago' => ['queued', 16, false, []],
            'running 14 minutes ago' => ['running', 14, true, ['plexus.abandoned_minutes' => 15]],
            'running 16 minutes ago' => ['running', 16, false, ['plexus.abandoned_minutes' => 15]],
            'queued 4 minutes ago, expiry 5' => ['queued', 4, true, $moved],
            'queued 6 minutes ago, expiry 5' => ['queued', 6, false, $moved],
            'running 29 minutes ago, abandoned 30' => ['running', 29, true, $moved],
            'running 31 minutes ago, abandoned 30' => ['running', 31, false, $moved],
        ];
    }

    // Fails without: Run::scopeInFlight casts (int) of 0 or '' to 0 minutes, and a run being played is no longer in flight
    #[DataProvider('unusableMinutes')]
    public function test_a_running_run_is_still_in_flight_when_the_abandoned_minutes_are_unusable($value)
    {
        config(['plexus.abandoned_minutes' => $value]);
        $this->scheduled([$this->entry('every-minute', '* * * * *')]);
        $this->travelTo('2026-12-07 06:01:00');
        $run = $this->earlier(['status' => 'running'], 5);

        $this->assertSame([$run->getKey()], Run::query()->inFlight()->pluck('id')->all());
    }

    public static function unusableMinutes(): array
    {
        return [[0], ['']];
    }

    public function test_only_the_entrys_own_runs_in_flight_overlap_it()
    {
        Queue::fake();
        $this->scheduled([$this->entry('every-minute', '* * * * *')]);
        $mine = $this->flow;
        $this->travelTo('2026-12-07 06:01:00');
        // Another entry of the flow, and the host's own Plexus::queue() under the entry's caller.
        $this->earlier(['caller' => 'schedule:another', 'status' => 'running'], 1);
        $this->earlier(['triggered_by' => 'manual', 'status' => 'running'], 1);
        // The same name in another flow.
        $this->scheduled([], [], 'trigger.schedule', 'other');
        $this->earlier(['status' => 'running'], 1);
        $this->assertSame(3, Run::count());

        [$code, $lines] = $this->tick();

        $this->assertSame(4, Run::count(), 'The time left a row of its own.');
        $run = Run::query()->where('flow_id', $mine->getKey())->where('request_key', 'schedule:every-minute:2026-12-07T08:01+02:00')->sole();
        $this->assertSame([0, 'queued', ["Asked for run {$run->getKey()} of decide for the schedule every-minute."]], [$code, $run->status, $lines]);
    }

    public function test_overlap_is_asked_before_the_fences()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->scheduled([$this->entry('every-minute', '* * * * *'), $this->entry('control', '* * * * *')], ['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0], 'refused' => ['budget' => 'Closed for today.']]);
        $this->travelTo('2026-12-07 06:01:00');
        // The day is spent, and the entry's earlier run is still running; the control entry has nothing in flight.
        $spent = $this->earlier(['status' => 'done'], 30);
        $spent->steps()->create(['sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => 5, 'started_at' => now('UTC')]);
        $this->earlier(['status' => 'running'], 1);

        $this->tick();

        $this->assertSame(4, Run::count(), 'Each time left a row of its own.');
        $next = Run::query()->where('caller', 'schedule:every-minute')->latest('id')->first();
        $this->assertSame(['refused', 'overlap', ['text' => '']], [$next->status, $next->failure, $next->output]);
        // The control: the same tick, the fences asked, and the day is spent.
        $control = Run::query()->where('caller', 'schedule:control')->sole();
        $this->assertSame(['refused', 'budget', ['text' => 'Closed for today.']], [$control->status, $control->failure, $control->output]);
    }

    public function test_two_names_that_differ_by_a_dash_and_an_underscore_are_two_runs_and_do_not_overlap_each_other()
    {
        Queue::fake();
        $this->scheduled([$this->entry('a-b', '* * * * *'), $this->entry('a_b', '* * * * *')]);

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $this->assertSame(2, Run::count(), 'Two runs were asked for.');
        $this->assertSame(0, $code);
        $this->assertSame(['queued', 'queued'], Run::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame(['schedule:a-b', 'schedule:a_b'], Run::query()->orderBy('id')->pluck('caller')->all());
        $this->assertCount(2, $lines);
    }

    public function test_scheduled_runs_do_not_walk_past_a_budget()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->scheduled(
            [$this->entry('a', '* * * * *'), $this->entry('b', '* * * * *')],
            ['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0], 'refused' => ['budget' => 'Closed for today.']],
        );
        // One token in and one out, at a million dollars a million tokens: 2 USD a run, against 1 USD a day.
        config(['plexus.prices' => ['m1' => ['input' => 1_000_000, 'output' => 1_000_000]]]);
        $fake = $this->fake($this->answer('Hello.'), $this->answer('Hello.'), $this->answer('Hello.'), $this->answer('Hello.'));
        $stand = fn () => Run::query()->orderBy('id')->get()->map(fn (Run $run) => [$run->caller, $run->status, $run->failure])->all();

        // Both asked for in one tick, each seeing a spend of nothing.
        $this->tick('2026-12-07 12:00:00');
        $this->assertSame([['schedule:a', 'queued', null], ['schedule:b', 'queued', null]], $stand());
        foreach (Queue::pushed(RunQueued::class) as $job) {
            $this->app->call([$job, 'handle']);
        }
        $this->assertSame([['schedule:a', 'done', null], ['schedule:b', 'refused', 'budget']], $stand());

        // The next minute the day is spent: each entry's run is stored refused where it is asked for, and nothing is queued.
        [$code, $lines] = $this->tick('2026-12-07 12:01:00');
        $this->assertSame(0, $code);
        $this->assertCount(2, $lines);
        $this->assertSame([['schedule:a', 'refused', 'budget'], ['schedule:b', 'refused', 'budget']], array_slice($stand(), 2));
        $this->assertSame(['text' => 'Closed for today.'], Run::query()->latest('id')->first()->output);

        $this->assertCount(1, $fake->specs, 'One play was paid for.');
        Queue::assertPushed(RunQueued::class, 2);
        Event::assertDispatchedTimes(RunEnded::class, 4);
    }

    public function test_a_run_a_schedule_asked_for_is_not_played_after_its_minutes()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->scheduled([$this->entry()]);
        $fake = $this->fake($this->answer('Hello.'));

        // Monday 08:00 in Vilnius.
        $this->tick('2026-12-07 06:00:00');
        $this->assertSame(1, Run::count(), 'A run was asked for.');
        Queue::assertPushed(RunQueued::class, 1);
        $job = Queue::pushed(RunQueued::class)->first();
        $this->assertEqualsWithDelta(time(), $job->asked, 5);

        $this->travelTo('2026-12-07 13:00:00');
        $this->app->call([$job, 'handle']);

        $run = Run::sole();
        $this->assertSame(['failed', 'expired'], [$run->status, $run->failure]);
        $this->assertSame([], $fake->specs, 'No model was asked.');
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_on_a_queue_that_would_play_the_run_inside_the_scheduler_nothing_is_started_and_the_command_fails()
    {
        Event::fake([RunEnded::class]);
        $this->scheduled([$this->entry('a', '* * * * *'), $this->entry('b', '* * * * *')]);
        $fake = $this->fake($this->answer('Hello.'), $this->answer('Hello.'));
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $this->assertSame([1, ['Nothing was started: the queue would play a run inside the scheduler. Set a queue connection a worker plays.']], [$code, $lines]);
        $this->assertSame(0, Run::count());
        $this->assertSame([], $fake->specs);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: an empty PLEXUS_QUEUE_CONNECTION read as the default connection, where the tick read it as none and started nothing.
    public function test_an_empty_queue_connection_starts_a_due_schedule_on_the_default_connection()
    {
        Queue::fake();
        $this->scheduled([$this->entry('a', '* * * * *')]);
        config(['plexus.queue.connection' => '', 'queue.default' => 'database']);

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $this->assertSame(0, $code, implode("\n", $lines));
        $run = Run::sole();
        $this->assertSame(['queued', ["Asked for run {$run->getKey()} of decide for the schedule a."]], [$run->status, $lines]);
        Queue::assertPushed(RunQueued::class, 1);
    }

    #[DataProvider('queuesThatPlayAtOnce')]
    public function test_a_queue_that_plays_at_once_fails_the_command_whatever_makes_it_so(array $config)
    {
        $this->scheduled([$this->entry('a', '* * * * *')]);
        config($config);

        $this->assertSame([1, ['Nothing was started: the queue would play a run inside the scheduler. Set a queue connection a worker plays.']], $this->tick('2026-12-07 06:00:00'));
        $this->assertSame(0, Run::count());
    }

    public static function queuesThatPlayAtOnce(): array
    {
        return [
            'sync' => [['plexus.queue.connection' => null, 'queue.default' => 'sync']],
            'null' => [['plexus.queue.connection' => null, 'queue.default' => 'null', 'queue.connections.null' => ['driver' => 'null']]],
            'not configured' => [['plexus.queue.connection' => 'nowhere']],
        ];
    }

    #[DataProvider('queuesThatPlayAtOnce')]
    public function test_on_a_queue_that_plays_at_once_a_tick_with_nothing_due_is_no_failure(array $config)
    {
        $this->scheduled([$this->entry('monday-morning')]);
        config($config);

        // The host that has the scheduler's line and no schedule due is told nothing.
        $this->assertSame([0, ['No schedule was due.']], $this->tick('2026-12-07 06:01:00'));
    }

    #[DataProvider('queuesThatPlayAtOnce')]
    public function test_on_a_queue_that_plays_at_once_a_tick_whose_only_due_entry_sleeps_is_no_failure(array $config)
    {
        $this->scheduled([$this->entry('monday-morning')], [], 'trigger.chat');
        config($config);

        $this->assertSame([0, ['Left the schedule monday-morning of decide asleep: its active version does not start at a schedule trigger.']], $this->tick('2026-12-07 06:00:00'));
    }

    /** The flow's stored settings, written past the model's check. */
    private function writeSettings(Flow $flow, array $settings): void
    {
        DB::table($flow->getTable())->where($flow->getKeyName(), $flow->getKey())->update(['settings' => json_encode($settings)]);
    }

    /** Three entries a, b and c, each due every minute. */
    private function three(string $slug = 'decide'): Flow
    {
        return $this->scheduled([$this->entry('a', '* * * * *'), $this->entry('b', '* * * * *'), $this->entry('c', '* * * * *')], [], 'trigger.schedule', $slug);
    }

    private function asked(array $lines, string $name): bool
    {
        return count(array_filter($lines, fn (string $line) => preg_match("/^Asked for run \\d+ of \\w+ for the schedule {$name}\\.$/", $line) === 1)) === 1;
    }

    public function test_an_entry_the_library_refuses_costs_that_entry_alone()
    {
        Queue::fake();
        Exceptions::fake();
        $flow = $this->three();
        $entries = $flow->settings['schedules'];
        $entries[1]['cron'] = '61 * * * *';
        $this->writeSettings($flow, ['schedules' => $entries]);

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $this->assertSame(1, $code);
        $this->assertCount(3, $lines);
        $this->assertTrue($this->asked([$lines[0]], 'a'), $lines[0]);
        $this->assertStringStartsWith('The schedule b of decide failed: InvalidArgumentException: ', $lines[1]);
        $this->assertTrue($this->asked([$lines[2]], 'c'), $lines[2]);
        $this->assertSame(['schedule:a', 'schedule:c'], Run::query()->orderBy('id')->pluck('caller')->all());
        Exceptions::assertReported(\InvalidArgumentException::class);
    }

    public function test_an_entry_that_is_not_an_object_costs_that_entry_alone()
    {
        Queue::fake();
        Exceptions::fake();
        $flow = $this->three();
        $entries = $flow->settings['schedules'];
        $entries[1] = 'x';
        $this->writeSettings($flow, ['schedules' => $entries]);

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $this->assertSame(1, $code);
        $this->assertCount(3, $lines);
        $this->assertTrue($this->asked([$lines[0]], 'a'), $lines[0]);
        $this->assertStringStartsWith('The schedule #1 of decide failed: ', $lines[1]);
        $this->assertTrue($this->asked([$lines[2]], 'c'), $lines[2]);
        $this->assertSame(['schedule:a', 'schedule:c'], Run::query()->orderBy('id')->pluck('caller')->all());
        Exceptions::assertReportedCount(1);
    }

    public function test_an_entry_whose_name_the_setting_would_not_have_is_named_by_its_place()
    {
        Queue::fake();
        Exceptions::fake();
        $flow = $this->scheduled([$this->entry('a'), $this->entry('b'), $this->entry('c')]);
        $entries = $flow->settings['schedules'];
        $entries[0]['name'] = '';
        $entries[0]['cron'] = '61 * * * *';
        $entries[1]['name'] = "two words\nand a line break";
        $entries[1]['cron'] = '61 * * * *';
        $this->writeSettings($flow, ['schedules' => $entries]);

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $this->assertSame(1, $code);
        $this->assertCount(3, $lines, 'No line break inside a name: '.json_encode($lines));
        $this->assertStringStartsWith('The schedule #0 of decide failed: InvalidArgumentException: ', $lines[0]);
        $this->assertStringStartsWith('The schedule #1 of decide failed: InvalidArgumentException: ', $lines[1]);
        $this->assertTrue($this->asked([$lines[2]], 'c'), $lines[2]);
    }

    public function test_on_a_database_without_the_queued_migration_an_idle_tick_is_no_fault_and_a_due_entry_costs_that_entry_alone()
    {
        Queue::fake();
        Exceptions::fake();
        $this->scheduled([$this->entry()]);
        $this->scheduled([$this->entry()], [], 'trigger.schedule', 'second');

        [$idle, $due] = $this->withoutQueuedMigration(fn () => [$this->tick('2026-12-07 06:01:00'), $this->tick('2026-12-07 06:00:00')]);

        $this->assertSame([0, ['No schedule was due.']], $idle);
        [$code, $lines] = $due;
        $this->assertSame(1, $code);
        // On PostgreSQL the first failed statement aborts this test's own transaction, so the two sweeps after the
        // schedules fail too; the scheduler runs the command with no transaction around it.
        $aborted = DB::connection()->getDriverName() === 'pgsql';
        if ($aborted) {
            $this->assertStringStartsWith('The waiting firings could not be swept: RuntimeException: A database statement failed with the code 25P02', array_pop($lines));
            $this->assertStringStartsWith('The waits could not be swept: Illuminate\Database\QueryException: SQLSTATE[25P02]: In failed sql transaction: 7 ERROR:  current transaction is aborted', array_pop($lines));
        }
        $this->assertCount(2, $lines, 'Both flows were tried: '.json_encode($lines));
        $this->assertStringStartsWith('The schedule monday-morning of decide failed: Illuminate\Database\QueryException: ', $lines[0]);
        $this->assertStringStartsWith('The schedule monday-morning of second failed: Illuminate\Database\QueryException: ', $lines[1]);
        Exceptions::assertReportedCount($aborted ? 4 : 2);
        Queue::assertNothingPushed();
    }

    public function test_a_queue_that_throws_for_one_run_costs_that_entry_alone_and_the_run_is_not_asked_for_again()
    {
        Event::fake([RunEnded::class]);
        Exceptions::fake();
        $this->scheduled([$this->entry('b', '* * * * *'), $this->entry('a', '* * * * *'), $this->entry('c', '* * * * *')]);
        $calls = 0;
        $bus = Mockery::mock(Dispatcher::class);
        $bus->shouldReceive('dispatch')->andReturnUsing(function () use (&$calls) {
            if ($calls++ === 0) {
                throw new \RuntimeException("The queue is down at db-7.\nSecond line.");
            }

            return null;
        });
        $this->app->instance(Dispatcher::class, $bus);

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $this->assertSame(1, $code);
        $this->assertCount(3, $lines);
        $this->assertSame('The schedule b of decide failed: RuntimeException: The queue is down at db-7.', $lines[0]);
        $this->assertTrue($this->asked([$lines[1]], 'a'), $lines[1]);
        $this->assertTrue($this->asked([$lines[2]], 'c'), $lines[2]);
        $b = Run::query()->where('caller', 'schedule:b')->sole();
        $this->assertSame(['failed', 'queue', Run::NOT_HANDED], [$b->status, $b->failure, $b->error]);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($b));
        Exceptions::assertReported(\RuntimeException::class);

        // The same minute ticked again: a run not handed over keeps its key and is not asked for again.
        [$code, $again] = $this->tick('2026-12-07 06:00:40');
        $this->assertSame(0, $code);
        $this->assertSame("Run {$b->getKey()} of decide already holds this minute of the schedule b.", $again[0]);
        $this->assertSame(3, Run::count());
    }

    public function test_a_listener_that_throws_for_a_stored_refusal_costs_that_entry_alone()
    {
        Queue::fake();
        Exceptions::fake();
        $this->three();
        $this->travelTo('2026-12-07 06:00:00');
        $this->earlier(['caller' => 'schedule:a', 'status' => 'running'], 1);
        Event::listen(RunEnded::class, fn () => throw new \RuntimeException('The listener broke.'));

        [$code, $lines] = $this->tick();

        $this->assertSame(1, $code);
        $this->assertCount(3, $lines);
        $this->assertSame('The schedule a of decide failed: RuntimeException: The listener broke.', $lines[0]);
        $this->assertTrue($this->asked([$lines[1]], 'b'), $lines[1]);
        $this->assertTrue($this->asked([$lines[2]], 'c'), $lines[2]);
        $stored = Run::query()->where('caller', 'schedule:a')->where('status', 'refused')->sole();
        $this->assertSame('overlap', $stored->failure);
        Exceptions::assertReported(\RuntimeException::class);
    }

    public function test_a_flow_whose_schedules_cannot_be_read_costs_that_flow_alone()
    {
        Queue::fake();
        Exceptions::fake();
        $decide = $this->scheduled([$this->entry('a', '* * * * *')]);
        $this->writeSettings($decide, ['schedules' => 'soon']);
        $this->scheduled([$this->entry('a', '* * * * *')], [], 'trigger.schedule', 'other');

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $run = Run::sole();
        $this->assertSame(1, $code);
        $this->assertSame([
            'The schedules of decide could not be read: UnexpectedValueException: The schedules are not a list.',
            "Asked for run {$run->getKey()} of other for the schedule a.",
        ], $lines);
        Exceptions::assertReported(\UnexpectedValueException::class);
    }

    public function test_a_stored_graph_that_no_longer_validates_is_no_fault_of_the_tick()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        Exceptions::fake();
        $this->fake($this->answer('Hello.'));
        $this->scheduled([$this->entry('a', '* * * * *')]);
        $this->holdingAToolGone($this->version);
        $this->scheduled([$this->entry('a', '* * * * *')], [], 'trigger.schedule', 'other');

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $this->assertSame(0, $code);
        $this->assertCount(2, $lines);
        $this->assertSame(2, Run::count());
        Exceptions::assertNothingReported();
        $job = Queue::pushed(RunQueued::class)->first();
        $this->app->call([$job, 'handle']);

        $run = Run::query()->where('flow_id', Flow::bySlug('decide')->getKey())->sole();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString(self::TOOL_GONE, (string) $run->error);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_a_real_database_queue_plays_a_run_a_schedule_asked_for_and_the_next_minute_asks_for_another()
    {
        // The queue's tables are made here, and on MariaDB and MySQL a table made commits the test's transaction, which
        // would leave this test's rows to the next one. SQLite and PostgreSQL make tables inside a transaction, so they run it.
        // What is proven is the framework's, not the database's.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Making a table here would commit the test\'s transaction on this database.');
        }

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
        $this->scheduled([$this->entry('every-minute', '* * * * *')]);
        config([
            'queue.connections.stored' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'],
            'plexus.queue.connection' => 'stored',
        ]);
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'), $this->answer('Hello.'));

        // A tick stores a run and hands one job to the queue.
        $this->assertSame(0, $this->tick('2026-12-07 06:00:00')[0]);
        $first = Run::sole();
        $this->assertSame('queued', $first->status);
        $this->assertSame(1, DB::table('jobs')->count());

        $this->artisan('queue:work', ['connection' => 'stored', '--once' => true])->assertExitCode(0);

        $first = $first->fresh();
        $this->assertSame(['done', 'schedule'], [$first->status, $first->triggered_by]);
        $this->assertSame(4, $first->steps()->count());
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertCount(1, $fake->specs);
        Event::assertDispatchedTimes(RunEnded::class, 1);

        // The next minute asks for another, since the first has ended.
        [$code, $lines] = $this->tick('2026-12-07 06:01:00');
        $this->assertSame(2, Run::count());
        $second = Run::query()->whereKeyNot($first->getKey())->sole();
        $this->assertSame([0, ["Asked for run {$second->getKey()} of decide for the schedule every-minute."]], [$code, $lines]);
        $this->assertSame('queued', $second->status);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_in_flight_splits_runs_as_its_rule_says_and_chains_after_other_conditions()
    {
        $this->scheduled([]);
        $this->travelTo('2026-12-07 06:00:00');
        $held = [
            $this->earlier(['status' => 'queued'], 14)->getKey(),
            $this->earlier(['status' => 'running'], 14)->getKey(),
        ];
        $this->earlier(['status' => 'queued'], 16);
        $this->earlier(['status' => 'running'], 16);
        $this->earlier(['status' => 'done'], 1);
        $this->earlier(['status' => 'refused'], 1);
        $this->assertSame(6, Run::count());

        $this->assertSame($held, Run::query()->inFlight()->orderBy('id')->pluck('id')->all());

        $mine = $this->flow->getKey();
        $this->scheduled([], [], 'trigger.schedule', 'other');
        $this->earlier(['status' => 'running'], 1);
        $this->assertCount(3, Run::query()->inFlight()->get());
        $this->assertSame($held, Run::query()->where('flow_id', $mine)->inFlight()->orderBy('id')->pluck('id')->all());
    }
}
