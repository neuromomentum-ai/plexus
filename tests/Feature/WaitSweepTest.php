<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Exceptions\WaitAnswered;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The per-minute tick closes the waits whose time passed and hands over again an answer no job took. */
class WaitSweepTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;
    use WaitingFlow;

    private const LEFT = 'Left 1 wait(s) unsent: the queue would play a run inside the scheduler. Set a queue connection a worker plays.';

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    /** A run of the flow `waits` stopped at `pause`, and its wait. */
    private function waiting(): array
    {
        $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);
        $this->assertSame('waiting', $run->status);

        return [$run, $this->waitOf($run)];
    }

    // Fails without: the sweep closing each open wait whose time came, by its kind, and handing its job over
    public function test_the_tick_closes_a_wait_whose_time_passed_and_hands_its_job_over()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        $this->waits();
        [, $person] = $this->waiting();
        [, $time] = $this->waiting();
        [, $later] = $this->waiting();
        $person->update(['due_at' => now()]);
        $time->update(['kind' => 'time', 'due_at' => now()->subSecond()]);
        $later->update(['due_at' => now()->addSecond()]);

        $this->assertSame([0, ['No schedule was due.', 'Closed 2 wait(s) whose time had passed.']], $this->tick());

        foreach ([[$person, 'none'], [$time, 'passed']] as [$wait, $answer]) {
            $closed = $wait->fresh();
            $this->assertSame([$answer, null], [$closed->answer, $closed->answered_by]);
            $this->assertEquals(now(), $closed->answered_at);
            $this->assertEquals(now(), $closed->dispatched_at);
        }
        $this->assertSame([null, null], [$later->fresh()->answer, $later->fresh()->dispatched_at]);
        Bus::assertDispatchedTimes(ResumeRun::class, 2);
        $sent = [];
        Bus::assertDispatched(ResumeRun::class, function (ResumeRun $job) use (&$sent) {
            $sent[] = $job->wait;

            return true;
        });
        $this->assertEqualsCanonicalizing([$person->getKey(), $time->getKey()], $sent);
    }

    // Fails without: the answer and the limit at one moment taking effect once.
    public function test_an_answer_after_the_limit_is_refused_with_the_limits_answer()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        $this->waits();
        [, $wait] = $this->waiting();
        $wait->update(['due_at' => now()]);
        $this->tick();

        try {
            $this->plexus()->answer($wait->getKey(), true, 'ada');
            $this->fail('The answer was taken.');
        } catch (WaitAnswered $refused) {
            $this->assertSame(['none', null], [$refused->answer, $refused->by]);
        }
        $this->assertSame('none', $wait->fresh()->answer);
        Bus::assertDispatchedTimes(ResumeRun::class, 1);
    }

    // Fails without: the sweep's second pass, its `dispatched_at` null or older than the queue's minutes, and its three exclusions
    public function test_an_answered_wait_no_job_took_is_handed_over_again_after_the_queues_minutes()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        config(['plexus.queued.expire_minutes' => 15]);
        $this->waits();
        [, $lost] = $this->waiting();
        [, $resumed] = $this->waiting();
        [, $stopped] = $this->waiting();
        [$ended, $endedWait] = $this->waiting();
        $this->answeredByHand($lost);
        $lost->update(['dispatched_at' => now()->subMinutes(15)]);
        // Each would be sent at once were it not left out: answered or closed, and handed over never.
        $this->answeredByHand($resumed);
        $resumed->update(['resumed_at' => now()]);
        $this->answeredByHand($stopped, 'stopped');
        $this->answeredByHand($endedWait);
        Run::query()->whereKey($ended->getKey())->update(['status' => 'failed']);

        $this->assertSame([0, ['No schedule was due.']], $this->tick());
        Bus::assertNothingDispatched();

        $this->travel(1)->seconds();
        $this->assertSame([0, ['No schedule was due.', 'Handed 1 wait(s) to the queue again.']], $this->tick());

        Bus::assertDispatchedTimes(ResumeRun::class, 1);
        Bus::assertDispatched(ResumeRun::class, fn (ResumeRun $job) => $job->wait === $lost->getKey());
        $this->assertEquals(now(), $lost->fresh()->dispatched_at);

        // An answer whose hand-over was never written is handed over at the next tick.
        [, $unsent] = $this->waiting();
        $this->answeredByHand($unsent);
        $this->assertSame([0, ['No schedule was due.', 'Handed 1 wait(s) to the queue again.']], $this->tick());

        Bus::assertDispatchedTimes(ResumeRun::class, 2);
        Bus::assertDispatched(ResumeRun::class, fn (ResumeRun $job) => $job->wait === $unsent->getKey());
        foreach ([$resumed, $stopped, $endedWait] as $never) {
            $this->assertNull($never->fresh()->dispatched_at);
        }
    }

    // Fails without: send()'s false counted as held, said, and failing the tick, and a wait closed once and counted once
    public function test_with_no_queue_that_plays_later_the_tick_closes_the_limit_and_hands_nothing_over()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        $this->waits();
        [, $wait] = $this->waiting();
        $wait->update(['due_at' => now()]);
        config(['plexus.queue.connection' => 'sync']);

        $this->assertSame([1, ['No schedule was due.', 'Closed 1 wait(s) whose time had passed.', self::LEFT]], $this->tick());

        $this->assertSame(['none', null], [$wait->fresh()->answer, $wait->fresh()->dispatched_at]);
        Bus::assertNothingDispatched();
    }

    // Fails without: the sweep's close conditional on a wait still open (an answer between its select and its write)
    public function test_an_answer_given_while_the_tick_reads_the_waits_wins_and_the_tick_closes_nothing()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        $this->waits();
        [, $wait] = $this->waiting();
        $wait->update(['due_at' => now()]);
        // The answer comes once, just after the sweep has read the wait open.
        $answered = false;
        DB::listen(function (QueryExecuted $query) use (&$answered, $wait) {
            if (! $answered && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'plexus_waits')) {
                $answered = true;
                $this->app->make(WaitingRuns::class)->answer($wait, true, 'ada');
            }
        });

        $this->assertSame([0, ['No schedule was due.']], $this->tick());

        $this->assertTrue($answered);
        $this->assertSame(['yes', 'ada'], [$wait->fresh()->answer, $wait->fresh()->answered_by]);
        Bus::assertDispatchedTimes(ResumeRun::class, 1);
    }

    // Fails without: send()'s false counted as held on the answers handed over again, not only on the waits closed
    public function test_with_no_queue_that_plays_later_an_answer_never_handed_over_is_left_unsent()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        $this->waits();
        [, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        config(['plexus.queue.connection' => 'sync']);

        $this->assertSame([1, ['No schedule was due.', self::LEFT]], $this->tick());

        $this->assertSame(['yes', null], [$wait->fresh()->answer, $wait->fresh()->dispatched_at]);
        Bus::assertNothingDispatched();
    }

    // Fails without: the refusal of a schedule kept as a flag, so that the sweep after the schedules still runs
    public function test_a_schedule_refused_on_a_queue_that_plays_at_once_still_lets_the_sweep_close_a_wait()
    {
        Bus::fake([ResumeRun::class]);
        $this->travelTo('2026-12-07 06:00:00');
        $this->freezeSecond();
        $this->waits();
        [, $wait] = $this->waiting();
        $wait->update(['due_at' => now()->subSecond()]);
        $this->scheduled([$this->entry('a', '* * * * *')]);
        config(['plexus.queue.connection' => 'sync']);

        $this->assertSame([1, [
            'Nothing was started: the queue would play a run inside the scheduler. Set a queue connection a worker plays.',
            'Closed 1 wait(s) whose time had passed.',
            self::LEFT,
        ]], $this->tick());

        $this->assertSame('none', $wait->fresh()->answer);
        $this->assertSame(0, Run::query()->where('triggered_by', 'schedule')->count());
    }

    // Fails without: a try about each wait, so that one the tick cannot hand over costs that wait alone
    public function test_a_wait_the_tick_cannot_hand_over_costs_that_wait_alone()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        Exceptions::fake();
        $this->waits();
        [, $bad] = $this->waiting();
        [, $good] = $this->waiting();
        Wait::query()->whereKey([$bad->getKey(), $good->getKey()])->update(['due_at' => now()]);
        $this->app->bind(WaitingRuns::class, fn () => new class($bad->getKey()) extends WaitingRuns
        {
            public function __construct(private int $bad) {}

            public function send(Wait $wait): bool
            {
                return $wait->getKey() === $this->bad ? throw new \RuntimeException('The queue went away.') : parent::send($wait);
            }
        });

        $this->assertSame([1, [
            'No schedule was due.',
            'Closed 2 wait(s) whose time had passed.',
            'The waits could not be swept: RuntimeException: The queue went away.',
        ]], $this->tick());

        // The wait that failed is closed and not handed over: the next tick hands it over as an answer no job took.
        $this->assertSame(['none', null], [$bad->fresh()->answer, $bad->fresh()->dispatched_at]);
        $this->assertSame('none', $good->fresh()->answer);
        Bus::assertDispatchedTimes(ResumeRun::class, 1);
        Bus::assertDispatched(ResumeRun::class, fn (ResumeRun $job) => $job->wait === $good->getKey());
        Exceptions::assertReportedCount(1);
    }

    // Fails without: the sweep inside its own try, its fault reported, said and failing the tick
    public function test_a_sweep_that_throws_is_reported_said_and_fails_the_tick()
    {
        Exceptions::fake();
        $this->app->bind(WaitingRuns::class, fn () => new class extends WaitingRuns
        {
            public function sweep(): array
            {
                throw new \RuntimeException("The database went away.\nSecond line.");
            }
        });

        $this->assertSame([1, ['No schedule was due.', 'The waits could not be swept: RuntimeException: The database went away.']], $this->tick());
        Exceptions::assertReported(\RuntimeException::class);
    }
}
