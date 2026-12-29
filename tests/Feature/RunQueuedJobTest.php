<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Fences\Spend;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

class RunQueuedJobTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;
    use WithoutForeignKeys;
    use WithoutSkillsMigration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->decide();
    }

    private function job(Run $run): RunQueued
    {
        return new RunQueued($run->getKey(), 270, time());
    }

    private function handle(RunQueued $job): void
    {
        $this->app->call([$job, 'handle']);
    }

    private function failedByProvider(): AgentResult
    {
        return new AgentResult('', null, [], 'error', new Usage('anthropic', 'm1', 1, 1));
    }

    // Fails without: the close after a refusal passing over a run that went on
    public function test_a_refusal_after_the_taking_leaves_a_run_that_went_on_alone()
    {
        Event::fake([RunEnded::class]);
        $run = $this->queued();
        $this->mock(Fences::class)->shouldReceive('again')->once()->andReturnUsing(function () use ($run) {
            $run->fresh()->forceFill(['resumed_at' => now()])->save();

            return new Refusal('budget', '');
        });

        $this->handle($this->job($run));

        $this->assertSame('running', $run->fresh()->status);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the close of a run whose version is gone passing over one that went on
    public function test_a_version_gone_after_the_taking_leaves_a_run_that_went_on_alone()
    {
        Event::fake([RunEnded::class]);
        $run = $this->queued();
        $sent = false;
        DB::listen(function (QueryExecuted $query) use ($run, &$sent) {
            if (! $sent && str_contains($query->sql, 'plexus_versions')) {
                $sent = true;
                DB::table('plexus_runs')->where('id', $run->getKey())->update(['resumed_at' => now()]);
            }
        });

        $this->withoutForeignKeys(function () use ($run) {
            $run->update(['version_id' => 999_999]);
            $this->handle($this->job($run));
        });

        $this->assertSame([true, 'running'], [$sent, $run->fresh()->status]);
        Event::assertNotDispatched(RunEnded::class);
    }

    public function test_a_job_delivered_twice_plays_its_run_once()
    {
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'), $this->answer('Hello again.'));
        $run = $this->queued();

        $this->handle($this->job($run));
        $this->handle($this->job($run));

        $this->assertCount(1, $fake->specs);
        $stored = $run->fresh();
        $this->assertSame(['done', 'Hello.'], [$stored->status, $stored->output['text']]);
        $this->assertSame(['start', 'decide', 'route', 'answered'], $stored->steps()->pluck('node_id')->all());
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($run) && $event->run->status === 'done');
    }

    public function test_a_job_that_comes_after_the_minutes_closes_its_run_and_plays_nothing()
    {
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));
        $run = $this->queued();
        $this->travel(16)->minutes();

        $this->handle($this->job($run));
        $this->handle($this->job($run));

        $this->assertSame([], $fake->specs);
        $stored = $run->fresh();
        $this->assertSame(['failed', 'expired'], [$stored->status, $stored->failure]);
        $this->assertSame(0, $stored->steps()->count());
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_a_job_asked_for_more_than_the_minutes_ago_expires_its_row_whatever_the_clock_of_the_row_says()
    {
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));
        // The row says one minute: the wall clock was set back in the repeated hour of a change of time.
        $run = $this->queued(['started_at' => now()->subMinute()]);
        $job = new RunQueued($run->getKey(), 270, time() - 16 * 60);

        $this->handle($job);
        $this->handle($job);

        $this->assertSame([], $fake->specs);
        $stored = $run->fresh();
        $this->assertSame(
            ['failed', 'expired', 'The run waited on the queue for more than 15 minutes and was not played.'],
            [$stored->status, $stored->failure, $stored->error],
        );
        $this->assertNotNull($stored->finished_at);
        $this->assertSame(0, $stored->steps()->count());
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($run) && $event->run->failure === 'expired');
    }

    public function test_a_job_asked_for_less_than_the_minutes_ago_plays_its_run()
    {
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));
        $run = $this->queued(['started_at' => now()->subMinute()]);

        $this->handle(new RunQueued($run->getKey(), 270, time() - 14 * 60));

        $this->assertCount(1, $fake->specs);
        $this->assertSame('done', $run->fresh()->status);
    }

    public function test_the_guard_of_the_asking_time_closes_only_a_row_still_queued()
    {
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));
        $run = $this->queued(['status' => 'running']);

        $this->handle(new RunQueued($run->getKey(), 270, time() - 16 * 60));

        $this->assertSame([], $fake->specs);
        $this->assertSame(['running', null], [$run->fresh()->status, $run->fresh()->failure]);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: play()'s expiry and take() passing over a run that went on, and expired() reading when it did
    public function test_a_late_first_job_leaves_a_run_that_went_on_alone()
    {
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));
        $run = $this->queued(['queued_at' => now()->subHour(), 'started_at' => now()->subHour()]);
        $run->forceFill(['resumed_at' => now()])->save();
        $before = $run->fresh()->getAttributes();

        foreach (['past its minutes' => 3600, 'within them' => 0] as $case => $ago) {
            $job = new RunQueued($run->getKey(), 270, time() - $ago);
            $this->handle($job);
            $job->failed(null);

            $this->assertSame($before, $run->fresh()->getAttributes(), $case);
        }

        $this->assertSame([], $fake->specs);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: notHanded() closing only a run that never went on
    public function test_a_first_hand_over_that_fails_leaves_a_run_that_went_on_alone()
    {
        Event::fake([RunEnded::class]);
        $this->mock(Dispatcher::class, fn ($dispatcher) => $dispatcher->shouldReceive('dispatch')->once()->andReturnUsing(function () {
            Run::sole()->forceFill(['resumed_at' => now()])->save();

            throw new \RuntimeException('The queue is down.');
        }));

        try {
            $this->app->make(Plexus::class)->queue('decide', ['text' => 'Hi']);
        } catch (\RuntimeException $error) {
            $this->assertSame('The queue is down.', $error->getMessage());
        }

        $this->assertSame(['queued', null], [Run::sole()->status, Run::sole()->failure]);
        Event::assertNotDispatched(RunEnded::class);
    }

    public function test_the_second_asking_refuses_a_run_the_budget_no_longer_covers()
    {
        Event::fake([RunEnded::class]);
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        // One token in and one out, at a million dollars a million tokens: 2 USD a run, against 1 USD a day.
        config(['plexus.prices' => ['m1' => ['input' => 1_000_000, 'output' => 1_000_000]]]);
        $this->flow->update(['settings' => [
            'budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0],
            'refused' => ['budget' => 'Closed for today.'],
        ]]);
        $fake = $this->fake($this->answer('Hello.'), $this->answer('Hello.'), $this->answer('Hello.'));
        // Asked for in one second, each seeing a spend of nothing.
        $runs = [$this->queued(), $this->queued(), $this->queued()];

        foreach ($runs as $run) {
            $this->handle($this->job($run));
        }

        $this->assertCount(1, $fake->specs, 'Only the first was played.');
        $this->assertSame('done', $runs[0]->fresh()->status);
        foreach ([$runs[1], $runs[2]] as $run) {
            $stored = $run->fresh();
            $this->assertSame(['refused', 'budget', ['text' => 'Closed for today.']], [$stored->status, $stored->failure, $stored->output]);
            $this->assertNotNull($stored->finished_at);
            $this->assertSame(0, $stored->steps()->count());
        }
        Event::assertDispatchedTimes(RunEnded::class, 3);
    }

    public function test_a_job_the_queue_gave_up_closes_its_run_and_a_play_that_ends_after_it_leaves_the_row_closed()
    {
        Event::fake([RunEnded::class]);
        $run = $this->queued();
        $job = $this->job($run);
        // A retry_after shorter than the job: the queue gives the second delivery up while the first copy is in its
        // model call.
        $fake = $this->fake(function () use ($job) {
            $job->failed(new MaxAttemptsExceededException(RunQueued::class.' has been attempted too many times.'));

            return $this->answer('Hello.');
        });

        $this->handle($job);

        $this->assertCount(1, $fake->specs);
        $stored = $run->fresh();
        $this->assertSame(['failed', 'limit', 'The run was abandoned.', null], [$stored->status, $stored->failure, $stored->error, $stored->output]);
        $this->assertSame(4, $stored->steps()->count(), 'Its steps went on to the end.');
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->status === 'failed' && $event->run->error === 'The run was abandoned.');
    }

    public function test_a_run_played_inside_run_raises_no_event_and_holds_no_asking_time_and_no_key()
    {
        Event::fake([RunEnded::class]);
        $this->fake($this->answer('Hello.'));

        $run = $this->app->make(Plexus::class)->run('decide', ['text' => 'Hi']);

        $stored = $run->fresh();
        $this->assertSame(['done', 'manual', null, null], [$stored->status, $stored->triggered_by, $stored->queued_at, $stored->request_key]);
        Event::assertNotDispatched(RunEnded::class);
    }

    public function test_a_run_asked_for_before_midnight_and_started_after_it_spends_in_the_new_day()
    {
        // started_at holds the asking time while a run waits and the real start after: the budget counts a run in the
        // day it spends in, not the day it was asked for.
        $this->travelTo('2026-12-04 23:59:00');
        config(['plexus.prices' => ['m1' => ['input' => 1_000_000, 'output' => 1_000_000]]]);
        $this->flow->update(['settings' => ['budget' => ['day' => 1.0, 'month' => 100.0, 'currency' => 'USD', 'usd_rate' => 1.0]]]);
        $fake = $this->fake($this->answer('Hello.'), $this->answer('Hello.'));
        $late = $this->queued();
        $this->assertSame('2026-12-04 23:59:00', $late->fresh()->started_at->format('Y-m-d H:i:s'));
        $this->travel(2)->minutes();

        $this->handle($this->job($late));

        $stored = $late->fresh();
        $this->assertSame(
            ['done', '2026-12-05 00:01:00', '2026-12-04 23:59:00'],
            [$stored->status, $stored->started_at->format('Y-m-d H:i:s'), $stored->queued_at->format('Y-m-d H:i:s')],
        );
        $this->assertSame(2.0, round(Spend::of($this->flow, now('UTC')->startOfDay()), 6), 'The 5th has spent it.');

        // So the 5th's budget is what the next run meets.
        $next = $this->queued();
        $this->handle($this->job($next));
        $this->assertSame(['refused', 'budget'], [$next->fresh()->status, $next->fresh()->failure]);
        $this->assertCount(1, $fake->specs);
    }

    public function test_each_ending_raises_the_event_once()
    {
        // Done by its play.
        Event::fake([RunEnded::class]);
        $this->fake($this->answer('Hello.'));
        $run = $this->queued();
        $this->handle($this->job($run));
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($run) && $event->run->status === 'done');

        // Failed by its play.
        Event::fake([RunEnded::class]);
        $this->fake($this->failedByProvider());
        $run = $this->queued();
        $this->handle($this->job($run));
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($run) && $event->run->status === 'failed' && $event->run->failure === 'provider');
        $this->assertSame('failed', $run->fresh()->status);

        // Refused at its start.
        Event::fake([RunEnded::class]);
        config(['plexus.prices' => []]);
        $this->flow->update(['settings' => ['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]]);
        $run = $this->queued();
        $this->handle($this->job($run));
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($run) && $event->run->status === 'refused' && $event->run->failure === 'unpriced');
        $this->assertSame('refused', $run->fresh()->status);
        $this->flow->update(['settings' => []]);
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);

        // Expired.
        Event::fake([RunEnded::class]);
        $run = $this->queued(['started_at' => now()->subMinutes(16)]);
        $this->handle($this->job($run));
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($run) && $event->run->failure === 'expired');

        // Abandoned by failed() of a run its worker took and left.
        Event::fake([RunEnded::class]);
        $run = $this->queued();
        $this->assertTrue($run->take());
        $job = $this->job($run);
        $job->failed(null);
        $job->failed(null);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($run) && $event->run->error === Run::ABANDONED);
        $this->assertSame(['failed', 'limit'], [$run->fresh()->status, $run->fresh()->failure]);

        // Abandoned by failed() of a run no job ever took.
        Event::fake([RunEnded::class]);
        $run = $this->queued();
        $this->job($run)->failed(null);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($run) && $event->run->error === Run::ABANDONED);
        $this->assertSame(['failed', 'limit', Run::ABANDONED], [$run->fresh()->status, $run->fresh()->failure, $run->fresh()->error]);
    }

    public function test_a_job_for_a_row_that_is_not_there_or_is_closed_plays_nothing_and_writes_nothing()
    {
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));

        $this->handle(new RunQueued(999_999, 270, time()));
        (new RunQueued(999_999, 270, time()))->failed(null);

        foreach (['done', 'failed', 'refused'] as $status) {
            $run = $this->queued(['status' => $status, 'failure' => $status === 'done' ? null : 'budget']);
            $before = $run->fresh()->getAttributes();

            $this->handle($this->job($run));
            $this->job($run)->failed(null);

            $this->assertSame($before, $run->fresh()->getAttributes(), $status);
            $this->assertSame(0, $run->steps()->count(), $status);
        }

        $this->assertSame([], $fake->specs);
        Event::assertNotDispatched(RunEnded::class);
    }

    public function test_the_play_gets_the_deadline_of_the_flow_or_of_the_config_and_the_budget_as_the_flow_has_it()
    {
        $seen = [];
        $interpreter = new class($this->app->make(Registry::class), $seen) extends Interpreter
        {
            public function __construct($registry, public array &$seen)
            {
                parent::__construct($registry);
            }

            public function play(Run $run, ?float $deadline = null, bool $budgeted = false, ?Thread $thread = null): bool
            {
                $this->seen[] = [$deadline, $budgeted];

                return false;
            }
        };
        $this->app->instance(Interpreter::class, $interpreter);
        Event::fake([RunEnded::class]);

        $cases = [
            [[], [], 240, false],
            [['time_limit' => 300], [], 300, false],
            [[], ['time_limit' => 90], 90, false],
            [['budget' => ['day' => 100.0, 'month' => 1000.0, 'currency' => 'USD', 'usd_rate' => 1.0]], [], 240, true],
        ];
        foreach ($cases as [$settings, $queued, $seconds, $budgeted]) {
            $seen = [];
            $this->flow->update(['settings' => $settings]);
            config(['plexus.queued' => $queued]);
            $before = microtime(true);

            $this->handle(new RunQueued($this->queued()->getKey(), $seconds + QueuedRuns::SLACK_SECONDS, time()));

            $this->assertCount(1, $seen);
            $this->assertEqualsWithDelta($before + $seconds, $seen[0][0], 5);
            $this->assertSame($budgeted, $seen[0][1]);
        }

        Event::assertNotDispatched(RunEnded::class);
    }

    public function test_a_time_limit_raised_after_the_asking_does_not_outlive_the_job()
    {
        $seen = [];
        $interpreter = new class($this->app->make(Registry::class), $seen) extends Interpreter
        {
            public function __construct($registry, public array &$seen)
            {
                parent::__construct($registry);
            }

            public function play(Run $run, ?float $deadline = null, bool $budgeted = false, ?Thread $thread = null): bool
            {
                $this->seen[] = $deadline;

                return false;
            }
        };
        $this->app->instance(Interpreter::class, $interpreter);
        Event::fake([RunEnded::class]);
        // Asked with no time_limit: a job of 270 seconds. The limit is raised before the worker comes.
        $run = $this->queued();
        $job = new RunQueued($run->getKey(), 270, time());
        $this->flow->update(['settings' => ['time_limit' => 600]]);
        $before = microtime(true);

        $this->handle($job);

        $this->assertCount(1, $seen);
        $this->assertEqualsWithDelta($before + 240, $seen[0], 5);
    }

    public function test_a_time_limit_lowered_after_the_asking_is_the_deadline_though_the_job_may_live_longer()
    {
        $seen = [];
        $interpreter = new class($this->app->make(Registry::class), $seen) extends Interpreter
        {
            public function __construct($registry, public array &$seen)
            {
                parent::__construct($registry);
            }

            public function play(Run $run, ?float $deadline = null, bool $budgeted = false, ?Thread $thread = null): bool
            {
                $this->seen[] = $deadline;

                return false;
            }
        };
        $this->app->instance(Interpreter::class, $interpreter);
        Event::fake([RunEnded::class]);
        // Asked with a time_limit of 600 (a job of 630 seconds). The limit is lowered before the worker comes.
        $run = $this->queued();
        $job = new RunQueued($run->getKey(), 630, time());
        $this->flow->update(['settings' => ['time_limit' => 60]]);
        $before = microtime(true);

        $this->handle($job);

        $this->assertCount(1, $seen);
        $this->assertEqualsWithDelta($before + 60, $seen[0], 5);
    }

    public function test_the_seconds_of_a_flow_are_its_time_limit_or_the_configured_one()
    {
        $this->assertSame(240, QueuedRuns::seconds($this->flow));
        $this->flow->update(['settings' => ['time_limit' => 300]]);
        $this->assertSame(300, QueuedRuns::seconds($this->flow->fresh()));
        config(['plexus.queued' => ['time_limit' => 90]]);
        $this->flow->update(['settings' => []]);
        $this->assertSame(90, QueuedRuns::seconds($this->flow->fresh()));
        $this->assertSame(30, QueuedRuns::SLACK_SECONDS);
    }

    // Fails without: QueuedRuns::timeout() adding the slack to the flow's seconds, or to the configured ones for no flow.
    public function test_the_timeout_of_a_job_is_the_flows_seconds_and_the_slack()
    {
        config(['plexus.queued' => ['time_limit' => 90]]);
        $this->assertSame(120, QueuedRuns::timeout(null));
        $this->flow->update(['settings' => ['time_limit' => 300]]);
        $this->assertSame(330, QueuedRuns::timeout($this->flow->fresh()));
    }

    public function test_a_run_failed_by_the_provider_rests_the_flow_for_the_next_job()
    {
        Event::fake([RunEnded::class]);
        $this->flow->update(['settings' => ['breaker' => ['failures' => 1, 'window_minutes' => 10, 'rest_minutes' => 10]]]);
        $fake = $this->fake($this->failedByProvider(), $this->answer('Hello.'));
        $first = $this->queued();
        $second = $this->queued();

        $this->handle($this->job($first));
        $this->handle($this->job($second));

        $this->assertSame(['failed', 'provider'], [$first->fresh()->status, $first->fresh()->failure]);
        $this->assertSame(['refused', 'resting'], [$second->fresh()->status, $second->fresh()->failure]);
        $this->assertCount(1, $fake->specs);
        Event::assertDispatchedTimes(RunEnded::class, 2);
    }

    public function test_the_version_played_is_the_rows_own()
    {
        $this->fake($this->answer('Hello.'));
        $run = $this->queued();
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config']['model'] = 'm1';
        $file['version']['graph']['nodes'][4]['config']['text'] = 'Another.';
        $second = $this->app->make(Plexus::class)->import($file);
        $this->flow->update(['active_version_id' => $second->getKey()]);

        $this->handle($this->job($run));

        $stored = $run->fresh();
        $this->assertSame($this->version->getKey(), $stored->version_id);
        $this->assertSame(['start', 'decide', 'route', 'answered'], $stored->steps()->pluck('node_id')->all());
        $this->assertSame('done', $stored->status);
        // The second version would answer 'Another.'.
        $this->assertSame('Hello.', $stored->output['text']);
    }

    public function test_a_play_whose_row_was_closed_meanwhile_tells_the_breaker_nothing()
    {
        Event::fake([RunEnded::class]);
        $this->flow->update(['settings' => ['breaker' => ['failures' => 1, 'window_minutes' => 10, 'rest_minutes' => 10]]]);
        $breaker = new class($this->app->make(Repository::class)) extends Breaker
        {
            public int $reports = 0;

            public function report(Flow $flow, Run $run): void
            {
                $this->reports++;
                parent::report($flow, $run);
            }
        };
        $this->app->instance(Breaker::class, $breaker);
        $run = $this->queued();
        $job = $this->job($run);
        // The queue gives the job up while its play is in the model call, which then fails as the provider's.
        $this->fake(function () use ($job) {
            $job->failed(null);

            return $this->failedByProvider();
        });

        $this->handle($job);

        $this->assertSame(['failed', 'limit'], [$run->fresh()->status, $run->fresh()->failure]);
        $this->assertSame(0, $breaker->reports);
        $this->assertFalse($breaker->resting($this->flow));
    }

    public function test_a_flow_deleted_while_its_queued_run_plays_lets_the_play_return()
    {
        Event::fake([RunEnded::class]);
        $run = $this->queued();
        $flow = $this->flow;
        $this->fake(function () use ($flow) {
            $flow->delete();

            return $this->answer('Hello.');
        });

        // A worker plays outside any transaction. On PostgreSQL the step the deleted run cannot take fails inside
        // the test's transaction and aborts it, which a worker's autocommit does not: so there the test's transaction
        // is committed before the play, and what the test made is truncated after. Not wholly as a worker does: once
        // the loop has committed, Laravel's testing transaction manager takes the play's own top-level transaction for
        // the wrapping one, so after-commit callbacks inside the play run at once.
        $connection = DB::connection(config('plexus.connection'));
        $commits = $connection->getDriverName() === 'pgsql';
        while ($commits && $connection->transactionLevel() > 0) {
            $connection->commit();
        }

        try {
            $this->handle($this->job($run));
        } catch (\Throwable $error) {
            $this->fail('The play threw '.$error::class.' for a flow deleted meanwhile: '.$error->getMessage());
        } finally {
            if ($commits) {
                $connection->unprepared('TRUNCATE '.implode(', ', self::PLEXUS_TABLES).' CASCADE');
            }
        }

        $this->assertNull(Run::find($run->getKey()));
    }

    /** Runs $change once, right after the write that takes a row, so between the taking and the second asking of the fences. */
    private function afterTheTaking(callable $change): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $change) {
            if ($done || ! str_starts_with(strtolower($query->sql), 'update') || ! str_contains($query->sql, 'plexus_runs') || ! in_array('running', $query->bindings, true)) {
                return;
            }
            $done = true;
            $change();
        });
    }

    public function test_a_version_deleted_between_the_taking_and_the_fences_lets_the_job_return()
    {
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));
        $run = $this->queued();
        $this->afterTheTaking(function () {
            $this->flow->update(['active_version_id' => null]);
            Version::query()->whereKey($this->version->getKey())->delete();
        });

        try {
            $this->handle($this->job($run));
        } catch (\Throwable $error) {
            $this->fail('The job threw '.$error::class.' for a version deleted meanwhile: '.$error->getMessage());
        }

        $this->assertSame([], $fake->specs);
        $stored = Run::find($run->getKey());
        $this->assertTrue($stored === null || ($stored->status === 'failed' && $stored->failure === 'node'));
        Event::assertDispatchedTimes(RunEnded::class, $stored === null ? 0 : 1);
    }

    // Fails without: a run whose version is gone closed failed, node, with Run::GONE
    public function test_a_run_whose_version_is_gone_fails_with_the_sentence_that_says_so()
    {
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));
        $run = $this->queued();
        // A version id no row has, which the foreign key forbids: a deleted version would take its runs with it. The job
        // plays unchecked too: PostgreSQL checks the key again on any write to a row written in the same transaction.
        $this->withoutForeignKeys(function () use ($run) {
            Run::query()->whereKey($run->getKey())->update(['version_id' => 999_999]);
            $this->handle($this->job($run));
        });

        $this->assertSame([], $fake->specs);
        $stored = $run->fresh();
        $this->assertSame(['failed', 'node', Run::GONE], [$stored->status, $stored->failure, $stored->error]);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    public function test_a_flow_deleted_between_the_taking_and_the_fences_lets_the_job_return()
    {
        Event::fake([RunEnded::class]);
        $fake = $this->fake($this->answer('Hello.'));
        $run = $this->queued();
        $this->afterTheTaking(fn () => $this->flow->delete());

        try {
            $this->handle($this->job($run));
        } catch (\Throwable $error) {
            $this->fail('The job threw '.$error::class.' for a flow deleted meanwhile: '.$error->getMessage());
        }

        $this->assertSame([], $fake->specs);
        $stored = Run::find($run->getKey());
        $this->assertTrue($stored === null || ($stored->status === 'failed' && $stored->failure === 'node'));
        Event::assertDispatchedTimes(RunEnded::class, $stored === null ? 0 : 1);
    }

    public function test_a_listener_that_throws_is_let_out_and_the_row_stays_done()
    {
        $this->fake($this->answer('Hello.'));
        Event::listen(RunEnded::class, fn () => throw new \RuntimeException('listener'));
        $run = $this->queued();
        $job = $this->job($run);

        try {
            $this->handle($job);
            $this->fail('The listener\'s exception was swallowed.');
        } catch (\RuntimeException $error) {
            $this->assertSame('listener', $error->getMessage());
        }
        $this->assertSame('done', $run->fresh()->status);

        $job->failed($error);

        $this->assertSame('done', $run->fresh()->status);
        $this->assertNull($run->fresh()->error);
    }

    // Fails without: a first play's ending written only over a run that was never sent on
    public function test_a_first_play_that_ends_after_its_run_was_sent_on_writes_nothing(): void
    {
        Event::fake([RunEnded::class]);
        $sendOn = fn () => Run::query()->whereNull('resumed_at')->update(['resumed_at' => now()]);
        $this->fake(function () use ($sendOn) {
            $sendOn();

            return $this->answer('Late.');
        }, function () use ($sendOn) {
            // Long enough for a sweep to have closed it as abandoned.
            $this->travel(20)->minutes();
            $sendOn();

            return $this->answer('Late.');
        });
        $queued = $this->queued();

        $this->handle($this->job($queued));
        $inRequest = $this->app->make(Plexus::class)->run('decide', ['text' => 'Hi']);

        $this->assertSame(['running', null], [$queued->fresh()->status, $queued->fresh()->output]);
        $this->assertSame(['running', null], [$inRequest->fresh()->status, $inRequest->fresh()->output]);
        Event::assertNotDispatched(RunEnded::class);
    }
}
