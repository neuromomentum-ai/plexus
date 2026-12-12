<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\Schedules;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\TestCase;

/** What a waiting run is to prune's retention, the rate's count, the schedules' overlap and the digest. */
class WaitingRunToTheRestTest extends TestCase
{
    use RefreshDatabase;
    use WaitingFlow;
    use WithoutForeignKeys;

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    /** A row of the flow `waits` with these columns, started now unless they say otherwise. */
    private function ran(array $columns): Run
    {
        return Run::create($columns + [
            'flow_id' => $this->flow->getKey(),
            'version_id' => $this->version->getKey(),
            'triggered_by' => StartedBy::MANUAL,
            'input' => ['text' => 'Hi', 'n' => 1.0],
            'started_at' => now(),
        ]);
    }

    // Fails without: a waiting run closed or deleted before its limit.
    public function test_prune_leaves_a_waiting_run_of_any_age_and_deletes_it_with_its_wait_once_it_has_ended()
    {
        $this->freezeSecond();
        config(['plexus.retention_days' => 30]);
        $this->waits();

        $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);
        $this->assertSame(RunStatus::WAITING, $run->status);
        $run->forceFill(['started_at' => now()->subDays(40), 'queued_at' => now()->subDays(40)])->save();
        $wait = $this->waitOf($run);
        $wait->update(['due_at' => now()->addDay()]);
        $resumed = $this->ran(['status' => RunStatus::RUNNING, 'started_at' => now()->subDays(40), 'resumed_at' => now()->subHour()]);

        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertSame(RunStatus::WAITING, $run->fresh()->status);
        $this->assertTrue(Wait::query()->whereKey($wait->getKey())->exists());
        // Closed as abandoned by the same prune, but its taking on is within the retention: kept.
        $this->assertTrue(Run::query()->whereKey($resumed->getKey())->exists());

        $this->plexus()->stop($run, 'ada');
        $this->travel(31)->days();
        // With the foreign keys unchecked (no cascade on MariaDB, MySQL and PostgreSQL), so the wait goes only by prune's own delete.
        $this->withoutForeignKeys(fn () => $this->artisan('plexus:prune')->assertExitCode(0)->run());

        $this->assertFalse(Run::query()->whereKey($run->getKey())->exists());
        $this->assertFalse(Wait::query()->where('run_id', $run->getKey())->exists());
    }

    // Fails without: retention reading a stopped run's finished_at, where its start alone deleted it at the next prune.
    public function test_prune_keeps_a_run_stopped_after_a_wait_until_the_retention_after_its_stop()
    {
        $this->freezeSecond();
        config(['plexus.retention_days' => 30]);
        $this->waits();
        $stopped = function (int $started, int $stopped): Run {
            $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);
            $this->plexus()->stop($run, 'ada');
            $run->forceFill(['started_at' => now()->subDays($started), 'finished_at' => now()->subDays($stopped)])->save();
            $this->waitOf($run)->update(['answered_at' => now()->subDays($stopped)]);

            return $run;
        };
        $yesterday = $stopped(41, 1);
        $longAgo = $stopped(71, 31);

        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertTrue(Run::query()->whereKey($yesterday->getKey())->exists());
        $this->assertTrue(Wait::query()->where('run_id', $yesterday->getKey())->exists());
        $this->assertFalse(Run::query()->whereKey($longAgo->getKey())->exists());
    }

    // Fails without: prune's abandoned sweep closing the step a run taken on after a wait left open, and clearing its wait.
    public function test_prune_closes_the_open_step_of_a_run_taken_on_after_a_wait_that_it_closes_as_abandoned()
    {
        $this->freezeSecond();
        config(['plexus.abandoned_minutes' => 15]);
        $this->waits();
        $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait);
        // Taken on by a job whose process then died before it played anything.
        $this->claimedByHand($wait);
        $stepMs = $wait->context['step_ms'];
        $this->travel(16)->minutes();

        $this->artisan('plexus:prune')->assertExitCode(0);

        $run->refresh();
        $this->assertSame([RunStatus::FAILED, RunFailure::LIMIT, Run::ABANDONED], [$run->status, $run->failure, $run->error]);
        $step = $run->steps()->where('sequence', $wait->step)->firstOrFail();
        $this->assertSame([RunFailure::LIMIT, Run::ABANDONED, $stepMs], [$step->failure, $step->error, $step->duration_ms]);
        $this->assertTrue($step->finished_at->equalTo(now()));
        $this->assertNull($wait->fresh()->context);
    }

    // Fails without: catch (\Throwable $e) { report($e); } around Prune::closeWaitingStep()'s body
    public function test_a_wait_that_cannot_be_read_after_prune_closed_its_run_is_reported_and_the_event_still_raised()
    {
        $this->freezeSecond();
        config(['plexus.abandoned_minutes' => 15]);
        Event::fake([RunEnded::class]);
        Exceptions::fake();
        $this->waits();
        $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait);
        $this->claimedByHand($wait);
        $this->travel(16)->minutes();
        $thrown = false;
        Wait::retrieved(function () use (&$thrown) {
            if (! $thrown) {
                $thrown = true;
                throw new \RuntimeException('The database went away.');
            }
        });

        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertTrue($thrown);
        $this->assertSame([RunStatus::FAILED, Run::ABANDONED], [$run->fresh()->status, $run->fresh()->error]);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The database went away.');
    }

    // Fails without: Fences::counted() counting a waiting run beside a done one.
    public function test_a_waiting_run_holds_a_slot_of_a_rate_limit()
    {
        $this->freezeSecond();
        $this->waits(['limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]]);

        $first = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0], caller: 'ada');
        $this->assertSame(RunStatus::WAITING, $first->status);

        $next = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 2.0], caller: 'ada');

        $this->assertSame([RunStatus::REFUSED, 'rate'], [$next->status, $next->failure]);
    }

    // Fails without: a waiting run read as in flight by Schedules::overlapping() (scopeInFlight() left as it is).
    public function test_a_schedule_starts_its_next_run_while_an_earlier_one_waits()
    {
        $this->freezeSecond();
        $this->waits();
        $run = $this->ran(['status' => RunStatus::WAITING, 'triggered_by' => StartedBy::SCHEDULE, 'caller' => Schedules::caller('daily')]);

        $this->assertFalse(Schedules::overlapping($this->flow, 'daily'));

        $run->update(['status' => RunStatus::RUNNING]);
        $this->assertTrue(Schedules::overlapping($this->flow, 'daily'));
    }

    // Fails without: the digest taking only a done run (a waiting run mailed before it has ended).
    public function test_the_digest_does_not_take_a_waiting_run()
    {
        $this->freezeSecond();
        $this->waits();
        $run = $this->ran(['status' => RunStatus::WAITING]);
        $run->steps()->create(['sequence' => 1, 'node_id' => 'draft', 'type' => 'draft', 'model' => 'm1', 'started_at' => now()]);

        $this->assertFalse(Run::query()->undigested()->whereKey($run->getKey())->exists());

        $run->update(['status' => RunStatus::DONE]);
        $this->assertTrue(Run::query()->undigested()->whereKey($run->getKey())->exists());
    }
}
