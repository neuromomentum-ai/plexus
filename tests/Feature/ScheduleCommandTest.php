<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Mail\FailuresMail;
use NeuroMomentum\Plexus\Models\FailureMail;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Tick;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\Schedules;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Tests\Support\FailingTransport;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutFailureMailsMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutWaitsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ScheduleCommandTest extends TestCase
{
    use ListeningFlow;
    use RefreshDatabase;
    use ScheduledFlow;
    use TakesInput;
    use WithoutChainMigration;
    use WithoutFailureMailsMigration;
    use WithoutWaitsMigration;

    /** The stored graph's trigger node, `start`, made another type, written past the model. */
    private function startAt(string $trigger): void
    {
        $graph = $this->version->fresh()->graph;
        foreach ($graph['nodes'] as $index => $node) {
            if ($node['id'] === 'start') {
                $graph['nodes'][$index]['type'] = $trigger;
            }
        }
        $this->version->getConnection()->table($this->version->getTable())->where($this->version->getKeyName(), $this->version->getKey())->update(['graph' => json_encode($graph)]);
    }

    public function test_a_due_entry_asks_for_a_queued_run_of_the_active_version_with_the_entrys_input_caller_and_key()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->scheduled([$this->entry()]);

        // Monday 7 December 2026, 08:00:30 in Vilnius, two hours ahead of UTC in winter.
        [$code, $lines] = $this->tick('2026-12-07 06:00:30');

        $this->assertSame(1, Run::count(), 'A run was asked for.');
        $run = Run::sole();
        $this->assertSame([0, ["Asked for run {$run->getKey()} of decide for the schedule monday-morning."]], [$code, $lines]);
        $this->assertSame(
            ['queued', 'schedule', 'schedule:monday-morning', 'schedule:monday-morning:2026-12-07T08:00', ['text' => 'Summarise last week.'], null, null],
            [$run->status, $run->triggered_by, $run->caller, $run->request_key, $run->input, $run->tag, $run->thread_id],
        );
        $this->assertSame($this->version->getKey(), (int) $run->version_id);
        $this->assertSame('2026-12-07 06:00:30', $run->queued_at->format('Y-m-d H:i:s'));
        Queue::assertPushed(RunQueued::class, 1);
        Queue::assertPushed(RunQueued::class, fn (RunQueued $job) => $job->run === $run->getKey() && $job->timeout === 270);
        Event::assertNotDispatched(RunEnded::class);

        // The minute before, the minute after, and Tuesday at the same time: nothing.
        foreach (['2026-12-07 05:59:59', '2026-12-07 06:01:00', '2026-12-08 06:00:00'] as $instant) {
            $this->assertSame([0, ['No schedule was due.']], $this->tick($instant));
        }
        $this->assertSame(1, Run::count());
    }

    public function test_two_ticks_of_one_minute_start_one_run()
    {
        Queue::fake();
        $this->scheduled([$this->entry()]);

        $this->tick('2026-12-07 06:00:05');
        $this->assertSame(1, Run::count(), 'The first tick asked for a run.');
        $run = Run::sole();
        [$code, $lines] = $this->tick('2026-12-07 06:00:50');

        $this->assertSame([0, ["Run {$run->getKey()} of decide already holds this minute of the schedule monday-morning."]], [$code, $lines]);
        $this->assertSame(1, Run::count());
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: the one narrow statement of each sweep, and what each migrated() answers read from the cache
    public function test_a_flow_that_holds_no_schedules_is_untouched_whatever_its_trigger_and_an_idle_tick_asks_the_flows_once_and_the_waits_once()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        // The fixture as it is, a chat trigger, active, with no schedules; a manual one; one that starts at a schedule
        // trigger and holds an empty list; and one whose only entry is not due in any minute ticked here.
        $chat = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $chat->flow->update(['active_version_id' => $chat->getKey()]);
        $this->scheduled([], [], 'trigger.manual', 'manual');
        Flow::bySlug('manual')->update(['settings' => []]);
        $this->scheduled([], [], 'trigger.schedule', 'empty');
        $this->scheduled([$this->entry('yearly', '0 0 1 1 *')], [], 'trigger.schedule', 'yearly');
        $before = Flow::query()->orderBy('id')->get()->map->getAttributes()->all();
        // A host that has seen the tables: the cache remembers them. Each tick is a process of its own, so what each
        // migrated() answered is forgotten before each, and the cache is read again (with the `database` cache store,
        // five selects on `cache` a tick more; the suite's `array` store asks no statement).
        Wait::migrated();
        Tick::migrated();
        Listener::migrated();
        FailureMail::migrated();
        $this->app->make(Options::class)->get('failures.to');
        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements) {
            $statements[] = strtolower($query->sql);
        });

        foreach (['2026-12-07 06:00:00', '2026-12-07 06:01:00', '2026-03-29 01:30:00'] as $instant) {
            $this->app->forgetInstance(Wait::MIGRATED);
            $this->app->forgetInstance(Tick::MIGRATED);
            $this->app->forgetInstance(Listener::MIGRATED);
            $this->app->forgetInstance(FailureMail::MIGRATED);
            $this->app->forgetInstance(Options::class);
            $this->assertSame([0, ['No schedule was due.']], $this->tick($instant));
        }

        $flows = array_filter($statements, fn (string $sql) => str_contains($sql, 'plexus_flows'));
        $waits = array_filter($statements, fn (string $sql) => str_contains($sql, 'plexus_waits'));
        $ticks = array_filter($statements, fn (string $sql) => str_contains($sql, 'plexus_ticks'));
        $this->assertCount(15, $statements, 'Five statements a tick, the last the settings that hold failures.to.');
        $this->assertSame([], array_filter($statements, fn (string $sql) => str_contains($sql, 'plexus_failure_mails')), 'With no address the held mails are not asked for.');
        $this->assertCount(3, $ticks, 'One statement of the ticks a tick, the write.');
        $this->assertCount(3, $flows, 'One statement of the flows a tick.');
        $this->assertCount(3, $waits, 'One statement of the waits a tick.');
        $this->assertCount(3, array_filter($statements, fn (string $sql) => str_contains($sql, 'plexus_firings')), 'One statement of the firings a tick.');
        foreach ($ticks as $sql) {
            $this->assertStringStartsWith('insert', $sql);
        }
        foreach ($flows as $sql) {
            $this->assertStringStartsWith('select', $sql);
            $this->assertStringNotContainsString('cases', $sql);
            $this->assertStringNotContainsString('*', $sql);
        }
        foreach ($waits as $sql) {
            $this->assertStringStartsWith('select', $sql);
            // The snapshot is not read: the answered half asks only whether a wait still holds one.
            $this->assertStringNotContainsString('context', strstr($sql, ' from ', true));
            $this->assertStringNotContainsString('*', $sql);
        }
        $this->assertSame($before, Flow::query()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
        Event::assertNotDispatched(RunEnded::class);

        // On a host that has not run the waits' migration: the ticks' write, the flows' one statement, the firings' one,
        // and the schema asked whether the waits' table is there, in each tick, since a no is never remembered.
        $unmigrated = $this->withoutWaitsMigration(function () use (&$statements) {
            $statements = [];
            foreach (['2026-12-07 06:02:00', '2026-12-07 06:03:00'] as $instant) {
                $this->app->forgetInstance(Wait::MIGRATED);
                $this->assertSame([0, ['No schedule was due.']], $this->tick($instant));
            }

            return $statements;
        });
        $this->assertCount(8, $unmigrated, 'Four statements a tick: the ticks\' write, the flows, the firings and the schema\'s question.');
        $this->assertCount(2, array_filter($unmigrated, fn (string $sql) => str_contains($sql, 'plexus_flows')), 'One statement of the flows a tick.');
        // The schema's question names the table as a quoted string, on each engine.
        $this->assertCount(2, array_filter($unmigrated, fn (string $sql) => str_contains($sql, "'plexus_waits'")), 'The schema asked a tick.');
    }

    public function test_a_second_scheduler_that_stores_the_minute_between_the_looking_and_the_asking_leaves_one_run()
    {
        Queue::fake();
        $this->scheduled([$this->entry()]);
        $key = 'schedule:monday-morning:2026-12-07T08:00';
        $other = null;
        $lookings = 0;
        DB::listen(function (QueryExecuted $query) use (&$other, &$lookings, $key) {
            $sql = strtolower($query->sql);
            if ($other !== null || ! str_starts_with($sql, 'select') || ! str_contains($sql, 'plexus_runs') || ! str_contains($sql, 'request_key')) {
                return;
            }
            // The first look is the command's own (fire() looks for the holder), the second is the one inside ask():
            // the other scheduler stores its row after the first and before the row of ask() is stored.
            if (++$lookings === 2) {
                $other = $this->queued(['triggered_by' => 'schedule', 'caller' => 'schedule:monday-morning', 'request_key' => $key]);
            }
        });

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $this->assertNotNull($other, 'The other scheduler stored its row.');
        $this->assertSame(1, Run::count());
        $this->assertSame([0, ["Run {$other->getKey()} of decide already holds this minute of the schedule monday-morning."]], [$code, $lines]);
        Queue::assertNothingPushed();
    }

    public function test_an_entry_that_is_off_starts_nothing()
    {
        Queue::fake();
        // An entry that is off and holds what this host cannot read is no fault.
        $this->scheduled([$this->entry(on: false), $this->entry('broken', 'nonsense', 'Mars/Olympus', on: false)]);

        $this->assertSame([0, ['No schedule was due.']], $this->tick('2026-12-07 06:00:00'));

        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
    }

    public function test_a_flow_whose_active_version_starts_at_another_trigger_keeps_its_schedules_asleep()
    {
        Queue::fake();
        $this->scheduled([$this->entry()]);

        foreach (['trigger.chat', 'trigger.manual', 'trigger.webhook'] as $trigger) {
            $this->startAt($trigger);
            $this->assertSame(
                [0, ['Left the schedule monday-morning of decide asleep: its active version does not start at a schedule trigger.']],
                $this->tick('2026-12-07 06:00:00'),
                $trigger,
            );
        }
        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();

        $this->startAt('trigger.schedule');
        [$code, $lines] = $this->tick('2026-12-14 06:00:00');

        $this->assertSame(1, Run::count(), 'Awake, the entry was asked for.');
        $this->assertSame([0, ['Asked for run '.Run::sole()->getKey().' of decide for the schedule monday-morning.']], [$code, $lines]);
    }

    public function test_a_flow_with_no_active_version_starts_nothing()
    {
        Queue::fake();
        $this->scheduled([$this->entry()]);
        $this->flow->update(['active_version_id' => null]);

        $this->assertSame([0, ['No schedule was due.']], $this->tick('2026-12-07 06:00:00'));

        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
    }

    public function test_each_due_entry_of_each_flow_is_asked_for_apart()
    {
        Queue::fake();
        $due = '* * * * *';
        $never = '0 0 1 1 *';
        $this->scheduled([$this->entry('a', $due), $this->entry('idle', $never), $this->entry('b', $due)], [], 'trigger.schedule', 'decide');
        $this->scheduled([$this->entry('c', $due), $this->entry('d', $due), $this->entry('idle', $never)], [], 'trigger.schedule', 'second');

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $runs = Run::query()->orderBy('id')->get();
        $this->assertSame(4, $runs->count(), 'Four runs were asked for.');
        $this->assertSame(['schedule:a', 'schedule:b', 'schedule:c', 'schedule:d'], $runs->pluck('caller')->all());
        $this->assertSame(
            ['schedule:a:2026-12-07T08:00+02:00', 'schedule:b:2026-12-07T08:00+02:00', 'schedule:c:2026-12-07T08:00+02:00', 'schedule:d:2026-12-07T08:00+02:00'],
            $runs->pluck('request_key')->all(),
        );
        $this->assertSame([
            "Asked for run {$runs[0]->getKey()} of decide for the schedule a.",
            "Asked for run {$runs[1]->getKey()} of decide for the schedule b.",
            "Asked for run {$runs[2]->getKey()} of second for the schedule c.",
            "Asked for run {$runs[3]->getKey()} of second for the schedule d.",
        ], $lines);
        $this->assertSame(0, $code);
        Queue::assertPushed(RunQueued::class, 4);
    }

    // Fails without: the command reading a refused run of a time whose input does not fit as the entry's failure and exiting 1
    public function test_a_time_whose_input_does_not_fit_is_stored_refused_and_the_command_exits_0()
    {
        Queue::fake();
        $this->withInput($this->scheduled([$this->entry('monday-morning', input: [])]), [['name' => 'order', 'type' => 'string', 'required' => true]]);

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $run = Run::sole();
        $this->assertSame([0, ["Stored run {$run->getKey()} of decide as refused (input) for the schedule monday-morning."], 'input'], [$code, $lines, $run->failure]);
        Queue::assertNothingPushed();
    }

    public function test_a_run_the_fences_refuse_is_stored_refused_with_its_reason_and_its_key()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->scheduled([$this->entry()], [
            'budget' => ['day' => 10, 'month' => 100, 'usd_rate' => 1, 'currency' => 'USD'],
            'refused' => ['unpriced' => 'This flow is not set up to run.'],
        ]);
        config(['plexus.prices' => []]);

        [$code, $lines] = $this->tick('2026-12-07 06:00:00');

        $this->assertSame(1, Run::count(), 'The refusal was stored.');
        $run = Run::sole();
        $this->assertSame([0, ["Stored run {$run->getKey()} of decide as refused (unpriced) for the schedule monday-morning."]], [$code, $lines]);
        $this->assertSame(
            ['refused', 'unpriced', ['text' => 'This flow is not set up to run.'], 'schedule', 'schedule:monday-morning', 'schedule:monday-morning:2026-12-07T08:00'],
            [$run->status, $run->failure, $run->output, $run->triggered_by, $run->caller, $run->request_key],
        );
        $this->assertNotNull($run->finished_at);
        Queue::assertNothingPushed();
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($run));

        $this->assertSame([0, ["Run {$run->getKey()} of decide already holds this minute of the schedule monday-morning."]], $this->tick('2026-12-07 06:00:40'));
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_a_tick_reads_a_version_with_its_graph_on_a_host_with_strict_models()
    {
        Queue::fake();
        // Two flows: Eloquent forbids lazy loading only of models a statement answered more than one of.
        $this->scheduled([$this->entry()]);
        $this->scheduled([$this->entry()], [], 'trigger.schedule', 'second');
        Model::shouldBeStrict();

        try {
            [$code, $lines] = $this->tick('2026-12-07 06:00:00');
        } finally {
            Model::shouldBeStrict(false);
        }

        $runs = Run::query()->orderBy('id')->get();
        $this->assertSame(2, $runs->count(), 'A run was asked for of each flow.');
        $this->assertSame([0, [
            "Asked for run {$runs[0]->getKey()} of decide for the schedule monday-morning.",
            "Asked for run {$runs[1]->getKey()} of second for the schedule monday-morning.",
        ]], [$code, $lines]);
    }

    public function test_on_the_day_an_hour_is_skipped_the_entry_runs_once_an_hour_late()
    {
        Queue::fake();
        $this->scheduled([$this->entry('nightly', '30 3 * * *'), $this->entry('dawn', '0 5 * * *')]);

        // 29 March 2026: at 03:00 Vilnius goes to 04:00, so its 03:30 does not come. Every minute from 00:00 to 06:00 of
        // its own clock, which is five hours: 22:00 to 03:00 UTC.
        for ($minute = Carbon::parse('2026-03-28 22:00:00'); $minute->lt('2026-03-29 03:00:00'); $minute->addMinute()) {
            $this->tick($minute->toDateTimeString());
        }

        $this->assertSame([
            ['schedule:nightly', 'schedule:nightly:2026-03-29T04:30', '2026-03-29 01:30'],
            ['schedule:dawn', 'schedule:dawn:2026-03-29T05:00', '2026-03-29 02:00'],
        ], Run::query()->orderBy('id')->get()->map(fn (Run $run) => [$run->caller, $run->request_key, $run->queued_at->format('Y-m-d H:i')])->all());
    }

    public function test_on_the_day_an_hour_is_repeated_the_entry_runs_once()
    {
        Queue::fake();
        $this->scheduled([$this->entry('nightly', '30 3 * * *'), $this->entry('dawn', '0 5 * * *')]);
        $second = null;

        // 25 October 2026: at 04:00 Vilnius goes back to 03:00, so its 03:30 comes twice, at 00:30 and at 01:30 UTC. Every
        // minute from 00:00 to 06:00 of its own clock, which is seven hours: 21:00 to 04:00 UTC.
        for ($minute = Carbon::parse('2026-10-24 21:00:00'); $minute->lt('2026-10-25 04:00:00'); $minute->addMinute()) {
            [, $lines] = $this->tick($minute->toDateTimeString());
            if ($minute->toDateTimeString() === '2026-10-25 01:30:00') {
                $second = $lines;
            }
        }

        $this->assertSame([
            ['schedule:nightly', 'schedule:nightly:2026-10-25T03:30', '2026-10-25 00:30'],
            ['schedule:dawn', 'schedule:dawn:2026-10-25T05:00', '2026-10-25 03:00'],
        ], Run::query()->orderBy('id')->get()->map(fn (Run $run) => [$run->caller, $run->request_key, $run->queued_at->format('Y-m-d H:i')])->all());
        $nightly = Run::query()->where('caller', 'schedule:nightly')->sole();
        $this->assertSame(["Run {$nightly->getKey()} of decide already holds this minute of the schedule nightly."], $second);
    }

    public function test_on_the_day_an_hour_is_repeated_an_entry_of_the_hour_after_it_runs_once_too()
    {
        Queue::fake();
        $this->scheduled([$this->entry('late', '30 4 * * *'), $this->entry('repeated', '30 3 * * *')]);

        // 25 October 2026 in Vilnius, minute by minute from 00:00 to 04:00 UTC: the library calls 04:30 due at 01:30 UTC
        // (03:30 on the entry's clock) and again at 02:30 UTC (04:30), and only the second is its time of day.
        for ($minute = Carbon::parse('2026-10-25 00:00:00'); $minute->lt('2026-10-25 04:00:00'); $minute->addMinute()) {
            $this->tick($minute->toDateTimeString());
        }

        $this->assertSame([
            ['schedule:repeated', 'schedule:repeated:2026-10-25T03:30', '2026-10-25 00:30'],
            ['schedule:late', 'schedule:late:2026-10-25T04:30', '2026-10-25 02:30'],
        ], Run::query()->orderBy('id')->get()->map(fn (Run $run) => [$run->caller, $run->request_key, $run->queued_at->format('Y-m-d H:i')])->all());
    }

    public function test_a_timezone_ahead_of_utc_is_due_by_its_own_day_of_the_week()
    {
        Queue::fake();
        $this->scheduled([$this->entry('tokyo', '0 8 * * 1', 'Asia/Tokyo')]);

        // Sunday 23:00 in UTC is Monday 08:00 in Tokyo.
        $this->tick('2026-12-06 23:00:00');
        $this->assertSame(1, Run::count(), 'Monday 08:00 in Tokyo asked for a run.');
        $this->assertSame('schedule:tokyo:2026-12-07T08:00', Run::sole()->request_key);

        // Monday 23:00 in UTC is Tuesday in Tokyo; Monday 08:00 in UTC is Monday 17:00 there.
        foreach (['2026-12-07 23:00:00', '2026-12-07 08:00:00'] as $instant) {
            $this->assertSame([0, ['No schedule was due.']], $this->tick($instant));
        }
        $this->assertSame(1, Run::count());
    }

    public function test_the_key_of_an_entry_with_wildcard_hours_carries_the_offset_and_any_other_does_not()
    {
        $utc = new \DateTimeZone('UTC');
        $at = fn (string $instant) => new \DateTimeImmutable($instant, $utc);

        // 25 October 2026 in Vilnius: 03:30 and 03:00 come twice, at +03:00 and again at +02:00.
        $this->assertSame('schedule:poll:2026-10-25T03:30+03:00', Schedules::key('poll', $at('2026-10-25 00:30:00'), 'Europe/Vilnius', '*/5 * * * *'));
        $this->assertSame('schedule:poll:2026-10-25T03:30+02:00', Schedules::key('poll', $at('2026-10-25 01:30:00'), 'Europe/Vilnius', '*/5 * * * *'));
        $this->assertSame('schedule:poll:2026-10-25T03:00+03:00', Schedules::key('poll', $at('2026-10-25 00:00:00'), 'Europe/Vilnius', '0 * * * *'));
        $this->assertSame('schedule:poll:2026-10-25T03:00+02:00', Schedules::key('poll', $at('2026-10-25 01:00:00'), 'Europe/Vilnius', '0 * * * *'));
        $this->assertSame('schedule:poll:2026-10-25T03:00+02:00', Schedules::key('poll', $at('2026-10-25 01:00:00'), 'Europe/Vilnius', '0 */2 * * *'));

        // A time of day, a list or a range of hours is not a wildcard: one key for both passes, no offset.
        foreach (['30 3 * * *' => '03:30', '0 3,4 * * *' => '03:00', '0 0-23 * * *' => '03:00'] as $cron => $minute) {
            $first = $minute === '03:30' ? '2026-10-25 00:30:00' : '2026-10-25 00:00:00';
            $second = $minute === '03:30' ? '2026-10-25 01:30:00' : '2026-10-25 01:00:00';
            $this->assertSame("schedule:poll:2026-10-25T{$minute}", Schedules::key('poll', $at($first), 'Europe/Vilnius', $cron), $cron);
            $this->assertSame("schedule:poll:2026-10-25T{$minute}", Schedules::key('poll', $at($second), 'Europe/Vilnius', $cron), $cron);
        }
    }

    public function test_an_entry_every_five_minutes_goes_straight_through_the_repeated_hour()
    {
        Queue::fake();
        $this->scheduled([$this->entry('poll', '*/5 * * * *')]);

        // 24 October 23:00 to 25 October 03:00 UTC: 02:00 to 05:00 and an hour more on the entry's clock, four hours,
        // forty-eight fifth minutes. Each run is closed before the next tick, so none is an overlap.
        for ($minute = Carbon::parse('2026-10-24 23:00:00'); $minute->lt('2026-10-25 03:00:00'); $minute->addMinute()) {
            $this->tick($minute->toDateTimeString());
            Run::query()->update(['status' => 'done', 'finished_at' => now()]);
        }

        $runs = Run::query()->orderBy('id')->get();
        $this->assertSame(48, $runs->count(), 'A run for every fifth minute of both passes of the hour.');
        $this->assertSame(48, $runs->pluck('request_key')->unique()->count());
        $this->assertSame([], $runs->where('status', 'refused')->all());
        $this->assertSame(
            ['schedule:poll:2026-10-25T03:30+03:00', 'schedule:poll:2026-10-25T03:30+02:00'],
            $runs->pluck('request_key')->filter(fn (string $key) => str_contains($key, 'T03:30'))->values()->all(),
        );
    }

    public function test_an_entry_every_hour_runs_at_each_hour_of_the_night_and_twice_at_the_repeated_one()
    {
        Queue::fake();
        $this->scheduled([$this->entry('hourly', '0 * * * *')]);

        // 21:00 to 04:00 UTC, the entry's 00:00 to 06:00 and the repeated hour: seven hours, seven runs.
        for ($minute = Carbon::parse('2026-10-24 21:00:00'); $minute->lt('2026-10-25 04:00:00'); $minute->addMinute()) {
            $this->tick($minute->toDateTimeString());
            Run::query()->update(['status' => 'done', 'finished_at' => now()]);
        }

        $this->assertSame([
            'schedule:hourly:2026-10-25T00:00+03:00', 'schedule:hourly:2026-10-25T01:00+03:00', 'schedule:hourly:2026-10-25T02:00+03:00',
            'schedule:hourly:2026-10-25T03:00+03:00', 'schedule:hourly:2026-10-25T03:00+02:00',
            'schedule:hourly:2026-10-25T04:00+02:00', 'schedule:hourly:2026-10-25T05:00+02:00',
        ], Run::query()->orderBy('id')->pluck('request_key')->all());
    }

    public function test_on_an_ordinary_day_the_key_of_a_wildcard_entry_carries_the_offset_and_one_minute_is_one_run()
    {
        Queue::fake();
        $this->scheduled([$this->entry('poll', '0 * * * *')]);

        $this->tick('2026-12-07 06:00:05');
        $this->tick('2026-12-07 06:00:50');

        $this->assertSame(['schedule:poll:2026-12-07T08:00+02:00'], Run::query()->pluck('request_key')->all());
        Queue::assertPushed(RunQueued::class, 1);
    }

    public function test_a_timezone_behind_utc_is_due_by_its_own_day_of_the_week()
    {
        Queue::fake();
        $this->scheduled([$this->entry('pacific', '0 20 * * 0', 'America/Los_Angeles')]);

        // Monday 04:00 in UTC is Sunday 20:00 in Los Angeles.
        $this->tick('2026-12-07 04:00:00');
        $this->assertSame(1, Run::count(), 'Sunday 20:00 in Los Angeles asked for a run.');
        $this->assertSame('schedule:pacific:2026-12-06T20:00', Run::sole()->request_key);

        // Sunday 04:00 in UTC is Saturday 20:00 there; Sunday 20:00 in UTC is Sunday 12:00 there.
        foreach (['2026-12-06 04:00:00', '2026-12-06 20:00:00'] as $instant) {
            $this->assertSame([0, ['No schedule was due.']], $this->tick($instant));
        }
        $this->assertSame(1, Run::count());
    }

    public function test_the_applications_own_timezone_does_not_move_an_entrys_minute()
    {
        Queue::fake();
        $this->scheduled([$this->entry('tokyo', '0 8 * * 1', 'Asia/Tokyo')]);
        $default = date_default_timezone_get();
        $app = config('app.timezone');

        try {
            date_default_timezone_set('Pacific/Auckland');
            config(['app.timezone' => 'Pacific/Auckland']);
            $this->travelTo(Carbon::parse('2026-12-07 12:00:00', 'Pacific/Auckland'));

            $this->tick();

            $this->assertSame(1, Run::count(), 'The entry was asked for.');
            $this->assertSame('schedule:tokyo:2026-12-07T08:00', Run::sole()->request_key);
        } finally {
            date_default_timezone_set($default);
            config(['app.timezone' => $app]);
        }
    }

    public function test_a_key_and_a_caller_are_the_name_and_the_minute_of_the_entrys_own_clock()
    {
        $name = str_repeat('a', 64);
        $this->assertSame("schedule:{$name}", Schedules::caller($name));
        $this->assertSame(90, strlen(Schedules::key($name, new \DateTimeImmutable('2026-12-07 06:00:00', new \DateTimeZone('UTC')), 'Europe/Vilnius', '0 8 * * 1')));

        $utc = new \DateTimeImmutable('2026-12-06 23:00:30', new \DateTimeZone('UTC'));
        $auckland = $utc->setTimezone(new \DateTimeZone('Pacific/Auckland'));
        $this->assertSame('schedule:tokyo:2026-12-07T08:00', Schedules::key('tokyo', $utc, 'Asia/Tokyo', '0 8 * * 1'));
        $this->assertSame(Schedules::key('tokyo', $utc, 'Asia/Tokyo', '0 8 * * 1'), Schedules::key('tokyo', $auckland, 'Asia/Tokyo', '0 8 * * 1'));
        $this->assertSame('schedule:night:2026-10-25T03:30', Schedules::key('night', new \DateTimeImmutable('2026-10-25 00:30:00 UTC'), 'Europe/Vilnius', '30 3 * * *'));
        $this->assertSame('schedule:night:2026-10-25T03:30', Schedules::key('night', new \DateTimeImmutable('2026-10-25 01:30:00 UTC'), 'Europe/Vilnius', '30 3 * * *'));
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: bool}> */
    public static function dueTable(): array
    {
        return [
            'skipped hour, its own 02:30' => ['30 3 * * *', 'Europe/Vilnius', '2026-03-29 00:30:00', false],
            'skipped hour, 04:30 summer time' => ['30 3 * * *', 'Europe/Vilnius', '2026-03-29 01:30:00', true],
            'skipped hour, within the minute' => ['30 3 * * *', 'Europe/Vilnius', '2026-03-29 01:30:42', true],
            'next day, summer time' => ['30 3 * * *', 'Europe/Vilnius', '2026-03-30 00:30:00', true],
            'repeated hour, first' => ['30 3 * * *', 'Europe/Vilnius', '2026-10-25 00:30:00', true],
            'repeated hour, second' => ['30 3 * * *', 'Europe/Vilnius', '2026-10-25 01:30:00', true],
            'after the repeated hour' => ['30 3 * * *', 'Europe/Vilnius', '2026-10-26 01:30:00', true],
            'an entry at 04:30 on the skipped day' => ['30 4 * * *', 'Europe/Vilnius', '2026-03-29 01:30:00', true],
            'Tokyo, Monday there' => ['0 8 * * 1', 'Asia/Tokyo', '2026-12-06 23:00:00', true],
            'Tokyo, Tuesday there' => ['0 8 * * 1', 'Asia/Tokyo', '2026-12-07 23:00:00', false],
            'Los Angeles, Sunday there' => ['0 20 * * 0', 'America/Los_Angeles', '2026-12-07 04:00:00', true],
            'Los Angeles, Saturday there' => ['0 20 * * 0', 'America/Los_Angeles', '2026-12-06 04:00:00', false],
            'the thirty-first of February' => ['0 0 31 2 *', 'UTC', '2026-03-03 00:00:00', false],
        ];
    }

    #[DataProvider('dueTable')]
    public function test_an_entry_is_due_by_the_clock_of_its_own_timezone(string $cron, string $timezone, string $instant, bool $due)
    {
        $entry = $this->entry('x', $cron, $timezone);

        $this->assertSame($due, Schedules::due($entry, new \DateTimeImmutable($instant, new \DateTimeZone('UTC'))));
    }

    /**
     * Every hour of the four days the clocks change and of an ordinary day, in a zone ahead of UTC and one behind it:
     * the zone, the local day, the hour, and how many instants of the day the entry may be due at (two only for the
     * hour the clocks repeat).
     *
     * @return array<string, array{0: string, 1: string, 2: int, 3: int}>
     */
    public static function clockDays(): array
    {
        $days = [
            ['Europe/Vilnius', '2026-03-29', null],
            ['Europe/Vilnius', '2026-10-25', 3],
            ['America/New_York', '2026-03-08', null],
            ['America/New_York', '2026-11-01', 1],
            ['Europe/Vilnius', '2026-12-07', null],
            ['America/New_York', '2026-12-07', null],
        ];
        $rows = [];
        foreach ($days as [$zone, $day, $repeated]) {
            for ($hour = 0; $hour < 24; $hour++) {
                $rows["{$zone} {$day} 30 {$hour}"] = [$zone, $day, $hour, $hour === $repeated ? 2 : 1];
            }
        }

        return $rows;
    }

    #[DataProvider('clockDays')]
    public function test_an_entry_of_a_fixed_hour_has_one_key_a_day_and_is_due_once_whatever_the_clocks_do(string $zone, string $day, int $hour, int $instants)
    {
        $entry = $this->entry('h', "30 {$hour} * * *", $zone);
        $start = (new \DateTimeImmutable("{$day} 00:00:00", new \DateTimeZone($zone)))->setTimezone(new \DateTimeZone('UTC'));
        $due = [];

        // Thirty-six hours from the local midnight, every half hour, in UTC: both ends of the day, whatever its length.
        for ($step = 0; $step < 72; $step++) {
            $instant = $start->modify('+'.($step * 30).' minutes');
            $key = Schedules::key('h', $instant, $zone, "30 {$hour} * * *");
            if (Schedules::due($entry, $instant) && str_starts_with($key, "schedule:h:{$day}T")) {
                $due[$key][] = $instant->format('H:i').'Z';
            }
        }

        $this->assertCount(1, $due, 'One key the day: '.json_encode($due));
        $this->assertCount($instants, reset($due), 'The instants the entry is due at: '.json_encode($due));
    }

    // Fails without: the sweep of the waiting firings after the schedules, and a line for each count above nothing
    public function test_the_tick_says_what_became_of_the_firings_whose_time_has_passed()
    {
        Queue::fake();
        $this->travelTo('2026-12-13 08:00:20');
        $this->listening(slug: 'asks', coalesce: 30);
        $limited = $this->listening(slug: 'limited', coalesce: 30);
        $limited->update(['settings' => $limited->settings + ['limits' => [['name' => 'each', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]]]);
        $watching = $this->listening(slug: 'watching', coalesce: 30);
        $off = $this->listening(slug: 'off', coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);
        Order::create(['status' => 'open', 'total' => 1]);
        // Written with the settings whole, as from a file, which leaves what waits to the tick.
        $watching->update(['settings' => []]);
        $off->update(['settings' => ['trigger' => ['mode' => 'off'] + $off->setting('trigger')]]);

        $this->assertSame([0, ['No schedule was due.']], $this->tick('2026-12-13 08:00:49'));
        $this->assertSame([0, [
            'No schedule was due.',
            'Asked for 3 run(s) whose events had waited their time.',
            'Stored 1 run(s) as refused for events that had waited their time.',
            'Recorded 2 firing(s) of a trigger that only watches.',
            'Dropped 2 firing(s) whose trigger is off or no longer listens.',
        ]], $this->tick('2026-12-13 08:01:00'));
        $this->assertSame([0, ['No schedule was due.']], $this->tick());
    }

    // Fails without: the line of the firings left waiting, and the command failed by them
    public function test_a_queue_that_would_play_inside_the_scheduler_leaves_the_firings_and_fails_the_tick()
    {
        Queue::fake();
        $this->travelTo('2026-12-13 08:00:20');
        $this->listening(coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1]);
        config(['plexus.queue.connection' => 'sync']);

        $this->assertSame([1, [
            'No schedule was due.',
            'Left 1 firing(s) waiting: the queue would play a run inside the scheduler. Set a queue connection a worker plays.',
        ]], $this->tick('2026-12-13 08:01:00'));
        $this->assertSame([1, 0], [Firing::count(), Run::count()]);
    }

    // Fails without: the line of the first fault, with no value of its statement in it, and the command failed by it
    public function test_a_firing_whose_run_cannot_be_stored_is_said_with_no_field_of_the_record_and_fails_the_tick()
    {
        Queue::fake();
        Exceptions::fake();
        $this->travelTo('2026-12-13 08:00:20');
        $this->listening(fields: ['secret'], coalesce: 30);
        Order::create(['status' => 'open', 'total' => 1, 'secret' => 'S-4711']);
        DB::beforeExecuting(function (string $sql, array $bindings) {
            if (preg_match('/^insert .*plexus_runs/', $sql) === 1) {
                // Its values first, so that the line's 200 characters would hold them.
                throw new QueryException('testing', $sql, $bindings, new \PDOException(json_encode($bindings)));
            }
        });

        [$code, $lines] = $this->tick('2026-12-13 08:01:00');

        $this->assertSame([1, 2, 'No schedule was due.'], [$code, count($lines), $lines[0]]);
        $this->assertStringStartsWith('The waiting firings could not be swept: RuntimeException: A database statement failed', $lines[1]);
        $this->assertStringNotContainsString('S-4711', $lines[1]);
        Exceptions::assertReportedCount(1);
    }

    // Fails without: the sweep inside its own try, its fault reported, said and failing the tick
    public function test_firings_that_cannot_be_read_are_reported_said_and_fail_the_tick()
    {
        Exceptions::fake();
        DB::beforeExecuting(function (string $sql) {
            if (str_contains($sql, 'plexus_firings')) {
                throw new \RuntimeException("The database went away.\nSecond line.");
            }
        });

        $this->assertSame([1, ['No schedule was due.', 'The waiting firings could not be swept: RuntimeException: The database went away.']], $this->tick());
        Exceptions::assertReportedCount(1);
    }

    // Fails without: Reporting::withoutValues() for a fault of the statement that looks for the firings, in the report and the line
    public function test_a_statement_for_the_firings_that_fails_is_reported_and_said_without_its_values()
    {
        Exceptions::fake();
        DB::beforeExecuting(function (string $sql, array $bindings) {
            if (str_contains($sql, 'plexus_firings')) {
                throw new QueryException('testing', $sql, $bindings, new \PDOException('Near the value '.$bindings[0]));
            }
        });

        [$code, $lines] = $this->tick();

        $this->assertSame([1, 2], [$code, count($lines)]);
        $this->assertStringStartsWith('The waiting firings could not be swept: RuntimeException: A database statement failed', $lines[1]);
        $this->assertCount(1, Exceptions::reported());
        $this->assertStringNotContainsString('Near the value', (string) Exceptions::reported()[0]);
    }

    // Fails without: Listener::migrated() asked before the firings are
    public function test_the_tick_does_as_before_on_a_host_that_has_not_run_the_triggers_migration()
    {
        Exceptions::fake();
        $asked = $this->withoutChainMigration(function () {
            $statements = [];
            DB::listen(function (QueryExecuted $query) use (&$statements) {
                $statements[] = $query->sql;
            });
            $this->assertSame([0, ['No schedule was due.']], $this->tick());

            return array_filter([...$statements], fn (string $sql) => str_contains($sql, 'plexus_firings'));
        });

        $this->assertSame([], $asked);
        Exceptions::assertNothingReported();
    }

    /** Two runs of a flow that failed at 08:00, the second of them held for the mail of the hour. */
    private function twoFailures(): void
    {
        config(['plexus.failures.to' => 'editor@example.com']);
        $flow = $this->scheduled([]);
        $at = Carbon::parse('2026-12-13 08:00:00');
        foreach ([1, 2] as $turn) {
            $run = Run::create([
                'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'triggered_by' => 'schedule',
                'status' => 'failed', 'failure' => 'node', 'input' => [], 'started_at' => $at, 'finished_at' => $at,
            ]);
            FailureMail::note($flow->getKey(), $run->getKey(), $at, $at);
        }
    }

    // Fails without: the sweep of the held mails, and its line where one was sent
    public function test_the_tick_sends_the_mail_of_an_hour_that_has_ended_and_says_so(): void
    {
        Mail::fake();
        $this->twoFailures();

        $this->assertSame([0, ['No schedule was due.']], $this->tick('2026-12-13 08:59:59'));
        $this->assertSame(
            [0, ['No schedule was due.', 'Sent 1 mail(s) of failures held for an hour.']],
            $this->tick('2026-12-13 09:00:00'),
        );
        $this->assertSame([0, ['No schedule was due.']], $this->tick('2026-12-13 09:01:00'));
        Mail::assertSentCount(1);
        Mail::assertSent(FailuresMail::class);
    }

    // Fails without: the sweep's fault said once and failing the tick
    public function test_a_held_mail_that_cannot_be_sent_is_said_and_fails_the_tick(): void
    {
        Exceptions::fake();
        $this->twoFailures();
        $this->app->make('mail.manager')->extend('failing', fn () => new FailingTransport(failOn: 1));
        config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);

        $this->assertSame([1, [
            'No schedule was due.',
            'The held mails of failures could not be sent: RuntimeException: The mail server is down.',
        ]], $this->tick('2026-12-13 09:00:00'));
        Exceptions::assertReportedCount(1);
    }

    // Fails without: the sweep of the held mails in a try of its own, and what it threw reported
    public function test_held_mails_that_cannot_be_read_are_reported_said_and_fail_the_tick(): void
    {
        Exceptions::fake();
        config(['plexus.failures.to' => 'editor@example.com']);
        FailureMail::migrated();
        DB::beforeExecuting(function (string $sql) {
            if (str_contains($sql, 'plexus_failure_mails')) {
                throw new \RuntimeException('The database went away.');
            }
        });

        $this->assertSame([1, [
            'No schedule was due.',
            'The held mails of failures could not be sent: RuntimeException: The database went away.',
        ]], $this->tick());
        Exceptions::assertReportedCount(1);
    }

    // Fails without: FailureMail::migrated() asked before the held mails are
    public function test_the_tick_does_as_before_on_a_host_that_has_not_run_the_failure_mails_migration(): void
    {
        config(['plexus.failures.to' => 'editor@example.com']);

        $this->assertSame(
            [0, ['No schedule was due.']],
            $this->withoutFailureMailsMigration(fn () => $this->tick()),
        );
    }
}
