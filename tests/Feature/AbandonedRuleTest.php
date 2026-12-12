<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Tests\Support\WithoutQueuedMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutThreadEntriesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

class AbandonedRuleTest extends TestCase
{
    use RefreshDatabase;
    use WithoutQueuedMigration;
    use WithoutThreadEntriesMigration;

    private Version $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    private function ran(string $status, $startedAt): Run
    {
        return Run::create([
            'flow_id' => $this->version->flow_id,
            'version_id' => $this->version->getKey(),
            'triggered_by' => StartedBy::MANUAL,
            'status' => $status,
            'input' => [],
            'started_at' => $startedAt,
        ]);
    }

    public function test_the_minutes_are_fifteen_when_the_setting_is_not_a_positive_whole_number()
    {
        foreach ([null, 0, -3, 'x'] as $value) {
            config(['plexus.abandoned_minutes' => $value]);
            $this->assertSame(15, app(Options::class)->abandonedMinutes(), var_export($value, true));
        }

        config(['plexus.abandoned_minutes' => 7]);
        $this->assertSame(7, app(Options::class)->abandonedMinutes());
    }

    public function test_a_run_started_exactly_the_minutes_ago_is_not_at_work_and_reads_abandoned()
    {
        $this->freezeSecond();
        config(['plexus.abandoned_minutes' => 15]);

        $edge = $this->ran(RunStatus::RUNNING, now()->subMinutes(15));
        $this->assertSame(0, Run::query()->atWork()->count());
        $this->assertTrue($edge->readsAbandoned());

        $edge->delete();
        $later = $this->ran(RunStatus::RUNNING, now()->subMinutes(15)->addSecond());
        $this->assertSame(1, Run::query()->atWork()->count());
        $this->assertFalse($later->readsAbandoned());

        $later->delete();
        $done = $this->ran(RunStatus::DONE, now()->subDays(3));
        $this->assertSame(0, Run::query()->atWork()->count());
        $this->assertFalse($done->readsAbandoned());
    }

    // Fails without: prune closing by the second the dashboard reads abandoned (<=), the edge this release moves.
    public function test_prune_closes_a_run_started_exactly_the_minutes_ago_and_leaves_one_a_second_younger()
    {
        $this->freezeSecond();
        config(['plexus.abandoned_minutes' => 15]);
        Event::fake([RunEnded::class]);

        $edge = $this->ran(RunStatus::RUNNING, now()->subMinutes(15));
        $younger = $this->ran(RunStatus::RUNNING, now()->subMinutes(15)->addSecond());
        $older = $this->ran(RunStatus::RUNNING, now()->subMinutes(15)->subSecond());
        // A run a queue made is closed one by one, by the same edge.
        $queued = $this->ran(RunStatus::RUNNING, now()->subMinutes(15));
        $queued->forceFill(['queued_at' => now()->subMinutes(15)])->save();

        $this->artisan('plexus:prune')->assertExitCode(0);

        foreach (['edge' => $edge, 'older' => $older, 'queued' => $queued] as $name => $run) {
            $run->refresh();
            $this->assertSame(RunStatus::FAILED, $run->status, $name);
            $this->assertSame(RunFailure::LIMIT, $run->failure, $name);
            $this->assertSame(Run::ABANDONED, $run->error, $name);
        }
        $this->assertSame(RunStatus::RUNNING, $younger->fresh()->status);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($queued));
    }

    // Fails without: Run::scopeAbandoned(), the rule prune reads, agreeing with atWork() to the second.
    public function test_abandoned_is_the_complement_of_at_work_among_running_runs()
    {
        $this->freezeSecond();
        config(['plexus.abandoned_minutes' => 15]);

        $edge = $this->ran(RunStatus::RUNNING, now()->subMinutes(15));
        $younger = $this->ran(RunStatus::RUNNING, now()->subMinutes(15)->addSecond());
        $older = $this->ran(RunStatus::RUNNING, now()->subMinutes(15)->subSecond());
        $done = $this->ran(RunStatus::DONE, now()->subMinutes(15));

        $abandoned = Run::query()->abandoned()->pluck('id')->all();
        $atWork = Run::query()->atWork()->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$edge->getKey(), $older->getKey()], $abandoned);
        $this->assertEqualsCanonicalizing([$younger->getKey()], $atWork);
        $this->assertEqualsCanonicalizing(Run::query()->where('status', RunStatus::RUNNING)->pluck('id')->all(), [...$abandoned, ...$atWork]);
        $this->assertNotContains($done->getKey(), [...$abandoned, ...$atWork]);
    }

    // Fails without: the abandoned rule of atWork() and readsAbandoned() reading the later of started_at and resumed_at
    public function test_a_run_taken_on_after_a_wait_is_read_by_when_it_was_taken_on()
    {
        $this->freezeSecond();
        config(['plexus.abandoned_minutes' => 15]);

        $edge = $this->ran(RunStatus::RUNNING, now()->subDays(3));
        $edge->forceFill(['resumed_at' => now()->subMinutes(15)])->save();
        $this->assertSame(0, Run::query()->atWork()->count());
        $this->assertTrue($edge->readsAbandoned());

        $edge->delete();
        $later = $this->ran(RunStatus::RUNNING, now()->subDays(3));
        $later->forceFill(['resumed_at' => now()->subMinutes(15)->addSecond()])->save();
        $this->assertSame(1, Run::query()->atWork()->count());
        $this->assertFalse($later->readsAbandoned());

        $later->delete();
        $never = $this->ran(RunStatus::RUNNING, now()->subDays(3));
        $this->assertSame(0, Run::query()->atWork()->count());
        $this->assertTrue($never->readsAbandoned());
    }

    // Fails without: prune's one-by-one sweep taking a run with a resumed_at, and abandoned() reading it by when it was taken on
    public function test_prune_closes_a_run_taken_on_after_a_wait_one_by_one_and_raises_the_event()
    {
        $this->freezeSecond();
        config(['plexus.abandoned_minutes' => 15]);
        Event::fake([RunEnded::class]);

        $resumed = $this->ran(RunStatus::RUNNING, now()->subDays(3));
        $resumed->forceFill(['resumed_at' => now()->subMinutes(15)->subSecond()])->save();
        $edge = $this->ran(RunStatus::RUNNING, now()->subDays(3));
        $edge->forceFill(['resumed_at' => now()->subMinutes(15)])->save();
        $younger = $this->ran(RunStatus::RUNNING, now()->subDays(3));
        $younger->forceFill(['resumed_at' => now()->subMinutes(15)->addSecond()])->save();
        $never = $this->ran(RunStatus::RUNNING, now()->subMinutes(16));

        $this->artisan('plexus:prune')->assertExitCode(0);

        foreach (['resumed' => $resumed, 'edge' => $edge, 'never' => $never] as $name => $run) {
            $run->refresh();
            $this->assertSame(RunStatus::FAILED, $run->status, $name);
            $this->assertSame(RunFailure::LIMIT, $run->failure, $name);
            $this->assertSame(Run::ABANDONED, $run->error, $name);
        }
        $this->assertSame(RunStatus::RUNNING, $younger->fresh()->status);
        // One event for each run taken on after a wait, and none for the run the bulk write closed.
        Event::assertDispatchedTimes(RunEnded::class, 2);
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($resumed));
        Event::assertDispatched(RunEnded::class, fn (RunEnded $event) => $event->run->is($edge));
    }

    // Fails without: Run::abandonedEnding() and Run::expiredEnding(), the four columns a run closed as abandoned or as
    // expired is written with, each in one place.
    public function test_the_endings_are_the_words_a_row_holds()
    {
        $this->travelTo('2026-12-10 08:00:00');

        $abandoned = Run::abandonedEnding();
        $this->assertSame(['status', 'failure', 'error', 'finished_at'], array_keys($abandoned));
        $this->assertSame(['failed', 'limit', 'The run was abandoned.'], [$abandoned['status'], $abandoned['failure'], $abandoned['error']]);
        $this->assertTrue($abandoned['finished_at']->equalTo(now()));

        $expired = Run::expiredEnding();
        $this->assertSame(['status', 'failure', 'error', 'finished_at'], array_keys($expired));
        $this->assertSame(['failed', 'expired', Run::expiredSentence()], [$expired['status'], $expired['failure'], $expired['error']]);
        $this->assertTrue($expired['finished_at']->equalTo(now()));
    }
}
