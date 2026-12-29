<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Jobs\GoOnRun;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The job that takes a run on once its wait is answered: one taker, the fences asked again, the play's limit, the ending. */
class ResumeRunJobTest extends TestCase
{
    use RefreshDatabase;
    use WaitingFlow;
    use WithoutForeignKeys;

    /** A run of `waits` stopped at `pause`, and its wait. */
    private function waiting(): array
    {
        $run = $this->app->make(Plexus::class)->run('waits', ['text' => 'Hi', 'n' => 1.0]);
        $this->assertSame('waiting', $run->status);

        return [$run, $this->waitOf($run)];
    }

    private function job(Wait $wait): ResumeRun
    {
        return new ResumeRun($wait->getKey(), 270);
    }

    private function handle(ResumeRun $job): void
    {
        $this->app->call([$job, 'handle']);
    }

    /** The step the run stopped at. */
    private function pause(Run $run): Step
    {
        return $run->steps()->where('node_id', 'pause')->sole();
    }

    // Fails without: the claim of the wait and of the run in one conditional write each.
    public function test_two_jobs_for_one_wait_take_the_run_on_once()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);

        $this->handle($this->job($wait));
        $this->handle($this->job($wait));

        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame(1, $run->steps()->where('node_id', 'publish')->count());
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: the wait claimed only once answered, and only while no job has taken it on
    public function test_a_job_for_an_open_wait_or_for_an_earlier_round_takes_nothing()
    {
        $this->freezeSecond();
        $this->waits();
        [$run, $wait] = $this->waiting();

        $this->handle($this->job($wait));

        $this->assertSame('waiting', $run->fresh()->status);
        $this->assertNull($wait->fresh()->resumed_at);

        // A no leads back to the draft and the run waits again, in round 2.
        $this->answeredByHand($wait, 'no');
        $this->handle($this->job($wait));
        $second = $this->waitOf($run);
        $this->assertSame([2, 'waiting'], [$second->round, $run->fresh()->status]);
        $steps = $run->steps()->count();

        $this->handle($this->job($wait));

        $this->assertSame('waiting', $run->fresh()->status);
        $this->assertNull($second->fresh()->resumed_at);
        $this->assertSame($steps, $run->steps()->count());
    }

    // Fails without: the wait's claim rolled back when the run's claim changes no row
    public function test_a_claim_whose_run_no_longer_waits_takes_nothing_of_the_wait()
    {
        $this->freezeSecond();
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        Run::query()->whereKey($run->getKey())->update(['status' => 'failed']);

        $this->handle($this->job($wait));

        $this->assertNull($wait->fresh()->resumed_at);
        $this->assertSame('failed', $run->fresh()->status);
    }

    // Fails without: a run whose version is gone when it is taken on closed with Run::GONE, its waiting step with it
    public function test_a_run_whose_version_is_gone_when_it_is_taken_on_fails_and_closes_its_waiting_step()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        // A version id no row has, which the foreign key forbids: a deleted version would take its runs with it. The job
        // plays unchecked too: PostgreSQL checks the key again on any write to a row written in the same transaction.
        $this->withoutForeignKeys(function () use ($run, $wait) {
            Run::query()->whereKey($run->getKey())->update(['version_id' => 999_999]);
            $this->handle($this->job($wait));
        });

        $stored = $run->fresh();
        $this->assertSame(['failed', 'node', Run::GONE], [$stored->status, $stored->failure, $stored->error]);
        $pause = $this->pause($run);
        $this->assertSame([null, 'node', Run::GONE, $wait->context['step_ms']], [$pause->port, $pause->failure, $pause->error, $pause->duration_ms]);
        $this->assertNotNull($pause->finished_at);
        $this->assertNull($wait->fresh()->context);
        $this->assertSame(0, $run->steps()->where('node_id', 'publish')->count());
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: the fences asked again when the run is taken on, a refusal failing it with their reason
    public function test_a_resume_the_fences_refuse_fails_the_run_with_their_reason()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $budget = ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0];
        $this->waits(['budget' => $budget, 'refused' => ['budget' => 'Spent for today.']]);
        [$run, $wait] = $this->waiting();
        [$other, $otherWait] = $this->waiting();
        // What a step spent, written by hand: the day's budget is reached while the runs wait.
        $run->steps()->where('node_id', 'draft')->update(['cost_usd' => 1]);
        $this->answeredByHand($wait);
        $this->answeredByHand($otherWait);

        $this->handle($this->job($wait));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'budget', 'Spent for today.'], [$stored->status, $stored->failure, $stored->error]);
        $pause = $this->pause($run);
        $this->assertSame([null, 'budget', 'Spent for today.', $wait->context['step_ms']], [$pause->port, $pause->failure, $pause->error, $pause->duration_ms]);
        $this->assertNotNull($pause->finished_at);
        $this->assertSame(0, $run->steps()->where('node_id', 'publish')->count());

        // A flow that gives no words for the refusal: the run says which fence refused it.
        $this->flow->update(['settings' => ['budget' => $budget]]);

        $this->handle($this->job($otherWait));

        $this->assertSame(['failed', 'budget', 'The fences refused the run as it went on (budget).'], [$other->fresh()->status, $other->fresh()->failure, $other->fresh()->error]);
        $this->assertNotNull($this->pause($other)->finished_at);
        Event::assertDispatchedTimes(RunEnded::class, 2);
    }

    // Fails without: the snapshot cleared and the shown text redacted on a run that does not go on from its wait
    public function test_a_resume_the_fences_refuse_still_clears_the_snapshot_and_redacts_the_shown_text()
    {
        $this->freezeSecond();
        config(['plexus.redact_steps' => true]);
        $this->app->make(Plexus::class)->redactUsing(fn (string $text) => str_replace('Publish', '[masked]', $text));
        $this->waits(['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]);
        [$run, $wait] = $this->waiting();
        $this->assertSame('Publish this?', $wait->fresh()->shown);
        $run->steps()->where('node_id', 'draft')->update(['cost_usd' => 1]);
        $this->answeredByHand($wait);

        $this->handle($this->job($wait));

        $this->assertSame('budget', $run->fresh()->failure);
        $stored = $wait->fresh();
        $this->assertSame([null, '[masked] this?'], [$stored->context, $stored->shown]);
    }

    // Fails without: RunEnded and the breaker's report for a run the job ended, whatever started it
    public function test_a_run_that_ends_after_a_wait_raises_the_event_whoever_started_it()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $this->waits(['breaker' => ['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 10]]);
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);

        $this->handle($this->job($wait));

        $this->assertSame('done', $run->fresh()->status);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        $this->assertNull(Cache::get('plexus:breaker:'.$this->flow->getKey()));

        $this->app->make(Registry::class)->node(new ClosureNode('publish', fn () => throw new AgentFailed('down', null, 'provider')));
        [$failing, $failingWait] = $this->waiting();
        $this->answeredByHand($failingWait);

        $this->handle($this->job($failingWait));

        $this->assertSame(['failed', 'provider'], [$failing->fresh()->status, $failing->fresh()->failure]);
        $this->assertCount(1, Cache::get('plexus:breaker:'.$this->flow->getKey())['failures']);
        Event::assertDispatchedTimes(RunEnded::class, 2);
    }

    // Fails without: the play after a wait bounded by the flow's time limit and the job's timeout
    public function test_the_play_after_a_wait_gets_the_flows_time_limit()
    {
        $this->freezeSecond();
        $this->waits(['time_limit' => 20]);
        $deadline = null;
        $this->app->make(Registry::class)->node(new ClosureNode('publish', function ($config, $context) use (&$deadline) {
            $deadline = $context->deadline;

            return new Outcome('out', ['text' => 'Published.']);
        }));
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);

        $this->handle($this->job($wait));

        $this->assertSame('done', $run->fresh()->status);
        $this->assertGreaterThan(microtime(true) + 19, $deadline);
        $this->assertLessThan(microtime(true) + 21, $deadline);
    }

    // Fails without: failed() closing the run its claim took, with its waiting step, and leaving a run that waits
    public function test_a_job_the_queue_gave_up_closes_a_run_it_took_and_leaves_one_that_waits()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        // The worker died with the run taken on: the claim's writes, and nothing after them.
        $this->claimedByHand($wait);

        $this->job($wait)->failed(new MaxAttemptsExceededException(ResumeRun::class.' has been attempted too many times.'));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'limit', Run::ABANDONED], [$stored->status, $stored->failure, $stored->error]);
        $pause = $this->pause($run);
        $this->assertSame([null, 'limit', Run::ABANDONED, $wait->context['step_ms']], [$pause->port, $pause->failure, $pause->error, $pause->duration_ms]);
        $this->assertNull($wait->fresh()->context);
        $this->assertNotNull($pause->finished_at);
        Event::assertDispatchedTimes(RunEnded::class, 1);

        // A job given up before it took its run on: the run still waits, its step open, for the sweep.
        [$other, $otherWait] = $this->waiting();
        $this->answeredByHand($otherWait);

        $this->job($otherWait)->failed(null);

        $this->assertSame('waiting', $other->fresh()->status);
        $this->assertNull($this->pause($other)->finished_at);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: the waiting step closed only while it is open, so a completed one is never overwritten
    public function test_a_job_given_up_after_its_run_went_on_from_the_wait_leaves_the_completed_step_as_it_was()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $this->waits();
        $job = null;
        // The queue gives the job up while its play is past the wait: a shorter retry_after's second delivery.
        $this->app->make(Registry::class)->node(new ClosureNode('publish', function () use (&$job) {
            $job->failed(null);

            return new Outcome('out', ['text' => 'Published.']);
        }));
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        $job = $this->job($wait);

        $this->handle($job);

        $stored = $run->fresh();
        $this->assertSame(['failed', 'limit', Run::ABANDONED], [$stored->status, $stored->failure, $stored->error]);
        $pause = $this->pause($run);
        $this->assertSame(['yes', null, null], [$pause->port, $pause->failure, $pause->error]);
        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: failed() abandoning only at the run's latest wait, so a late job of an earlier round closes nothing
    public function test_an_earlier_rounds_job_given_up_while_round_two_plays_leaves_the_run_running()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait, 'no');
        $this->handle($this->job($wait));
        $second = $this->waitOf($run);
        $this->answeredByHand($second);
        // Round 2's job has taken the run on and plays it.
        $this->claimedByHand($second);

        $this->job($wait)->failed(null);

        $this->assertSame('running', $run->fresh()->status);
        $this->assertNull($run->steps()->where('sequence', $second->step)->sole()->finished_at);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the first play's job leaving a run its ResumeRun has taken on.
    public function test_the_first_plays_job_given_up_after_the_run_was_taken_on_leaves_it_running()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $this->waits();
        $run = $this->queued(['input' => ['text' => 'Hi', 'n' => 1.0]]);
        $this->app->call([new RunQueued($run->getKey(), 270, time()), 'handle']);
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait);
        // The worker of the first play died after the wait was stored and before its job was deleted; the ResumeRun
        // has taken the run on since.
        $this->claimedByHand($wait);

        (new RunQueued($run->getKey(), 270, time()))->failed(null);

        $this->assertSame('running', $run->fresh()->status);
        $this->assertNull($this->pause($run)->finished_at);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the first play's give-up guarding its close by resumed_at in the close's own statement (a claim between its read and its write).
    public function test_the_first_plays_job_given_up_as_the_run_is_taken_on_leaves_it_running()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $this->waits();
        $run = $this->queued(['input' => ['text' => 'Hi', 'n' => 1.0]]);
        $this->app->call([new RunQueued($run->getKey(), 270, time()), 'handle']);
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait);
        // The ResumeRun takes the run on just after the give-up has read it.
        $claimed = false;
        Run::retrieved(function () use (&$claimed, $wait) {
            if (! $claimed) {
                $claimed = true;
                $this->claimedByHand($wait);
            }
        });

        (new RunQueued($run->getKey(), 270, time()))->failed(null);

        $this->assertTrue($claimed);
        $this->assertSame('running', $run->fresh()->status);
        $this->assertNull($this->pause($run)->finished_at);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: a claim that throws reported and answered as nothing taken, its writes rolled back
    public function test_a_claim_that_throws_takes_nothing_and_leaves_the_run_waiting()
    {
        $this->freezeSecond();
        Exceptions::fake();
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        // The connection fails right after the wait's claim is written, before the run's.
        DB::listen(function (QueryExecuted $query) {
            if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'plexus_waits')) {
                throw new \RuntimeException('The database went away.');
            }
        });

        $this->handle($this->job($wait));

        $this->assertSame('waiting', $run->fresh()->status);
        $this->assertNull($wait->fresh()->resumed_at);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The database went away.');
    }

    // Fails without: abandon() leaving a run alone whose ending was kept at or after the wait's step
    public function test_a_late_failure_of_an_earlier_round_leaves_a_run_that_went_on()
    {
        $this->waits();
        [$run, $wait] = $this->waiting();
        $done = 0;
        $seen = null;
        $this->app->make(Registry::class)->node(new ClosureNode('publish', function () use (&$done, &$seen, $run, $wait) {
            if ($done++ === 0) {
                throw new \RuntimeException('no');
            }
            $this->job($wait)->failed(null);
            $seen = $run->fresh()->status;

            return new Outcome('out', ['text' => 'Published.']);
        }));
        $this->answeredByHand($wait);
        $this->handle($this->job($wait));
        $this->assertSame('failed', $run->fresh()->status);

        Queue::fake();
        $this->app->make(HaltedRuns::class)->goOn($run->fresh(), 'bob');
        $this->app->call([Queue::pushed(GoOnRun::class)->sole(), 'handle']);

        $this->assertSame(['running', 'done'], [$seen, $run->fresh()->status]);
    }
}
