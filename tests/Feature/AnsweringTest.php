<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Evaluation\Overruling;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Exceptions\WaitAnswered;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A host lists what waits, answers a wait and stops a waiting run from PHP, one answer winning. */
class AnsweringTest extends TestCase
{
    use RefreshDatabase;
    use WaitingFlow;

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    /** A run of the flow stopped at `pause`, and its wait. */
    private function waiting(string $flow = 'waits'): array
    {
        $run = $this->plexus()->run($flow, ['text' => 'Hi', 'n' => 1.0]);
        $this->assertSame('waiting', $run->status);

        return [$run, $this->waitOf($run)];
    }

    /** What the call throws; fails the test when it throws nothing. */
    private function thrown(callable $call): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $thrown) {
            return $thrown;
        }
        $this->fail('Nothing was thrown.');
    }

    /** The host's exception handler throws on whatever it is given. */
    private function reporterThrows(): void
    {
        $this->app->make(ExceptionHandler::class)->reportable(fn (\Throwable $error) => throw new \LogicException('The log is full.'));
    }

    // Fails without: the job handed over after the commit on the queued runs' connection and queue, the answer written once
    public function test_an_answer_is_stored_once_and_its_job_handed_over_after_the_commit()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        config(['plexus.queued.queue' => 'runs']);
        $this->waits();
        [, $wait] = $this->waiting();
        $connection = DB::connection(config('plexus.connection'));

        $connection->beginTransaction();
        $run = $this->plexus()->answer($wait, true, 'ada', 'Fine.');
        Bus::assertNotDispatched(ResumeRun::class);
        $connection->commit();

        Bus::assertDispatchedTimes(ResumeRun::class, 1);
        Bus::assertDispatched(ResumeRun::class, fn (ResumeRun $job) => $job->wait === $wait->getKey() && $job->timeout === 270 && $job->connection === 'database' && $job->queue === 'runs');
        $stored = $wait->fresh();
        $this->assertSame(['yes', 'Fine.', 'ada'], [$stored->answer, $stored->note, $stored->answered_by]);
        $this->assertEquals(now(), $stored->answered_at);
        $this->assertEquals(now(), $stored->dispatched_at);
        $this->assertSame('waiting', $run->status);
    }

    // Fails without: the conditional write on an open wait, and the row read again when it changed nothing
    public function test_the_same_answer_again_returns_the_run_and_another_is_refused_with_who_and_when()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->plexus()->answer($wait->getKey(), true, 'ada');

        $again = $this->plexus()->answer($wait->getKey(), true, 'bob');

        $this->assertSame([$run->getKey(), 'waiting'], [$again->getKey(), $again->status]);
        Bus::assertDispatchedTimes(ResumeRun::class, 1);
        $refused = $this->thrown(fn () => $this->plexus()->answer($wait->getKey(), false, 'bob', 'Not this.'));
        $this->assertInstanceOf(WaitAnswered::class, $refused);
        $this->assertSame(['yes', 'ada'], [$refused->answer, $refused->by]);
        $this->assertEquals(now(), $refused->at);
        $this->assertSame('The wait was already answered yes by ada at '.now()->utc()->format('j M H:i').'.', $refused->getMessage());
        $this->assertSame(['yes', 'ada', null], [$wait->fresh()->answer, $wait->fresh()->answered_by, $wait->fresh()->note]);

        // A wait the limit closed has no name to give.
        Wait::query()->whereKey($wait->getKey())->update(['answer' => 'none', 'answered_by' => null]);
        $this->assertSame('The wait has already ended: none at '.now()->utc()->format('j M H:i').'.', WaitAnswered::of($wait->fresh())->getMessage());
    }

    // Fails without: the four refusals made before anything is written, the note trimmed and counted in characters
    public function test_an_answer_is_refused_for_a_time_wait_no_name_a_no_without_a_note_and_a_long_note()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        $this->waits();
        [, $wait] = $this->waiting();
        // The same wait, as a wait for a time is read.
        $time = $wait->fresh()->forceFill(['kind' => 'time']);

        $refusals = [
            fn () => $this->plexus()->answer($time, true, 'ada'),
            fn () => $this->plexus()->answer($wait, true, '   '),
            fn () => $this->plexus()->answer($wait, false, 'ada', '   '),
            fn () => $this->plexus()->answer($wait, true, 'ada', str_repeat('ą', 2001)),
        ];
        $sentences = [Wait::NOT_A_PERSONS, Wait::NAMELESS, Wait::NO_NOTE, Overruling::NOTE_TOO_LONG];
        foreach ($refusals as $i => $refusal) {
            $thrown = $this->thrown($refusal);
            $this->assertInstanceOf(\InvalidArgumentException::class, $thrown, "Refusal {$i}.");
            $this->assertSame($sentences[$i], $thrown->getMessage(), "Refusal {$i}.");
            $this->assertNull($wait->fresh()->answer, "Refusal {$i}.");
        }
        Bus::assertNothingDispatched();

        $this->plexus()->answer($wait, false, 'ada', '  '.str_repeat('ą', 2000).'  ');

        $this->assertSame(['no', str_repeat('ą', 2000)], [$wait->fresh()->answer, $wait->fresh()->note]);
    }

    // Fails without: the stop written on its wait as the wait's answer, and an answer or a stop refused over a closed wait
    public function test_a_stop_and_an_answer_at_one_moment_take_effect_once()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        $this->waits();
        [$stopped, $first] = $this->waiting();
        [$answered, $second] = $this->waiting();

        $this->plexus()->stop($stopped, 'bob');
        $late = $this->thrown(fn () => $this->plexus()->answer($first, true, 'ada'));

        $this->assertInstanceOf(WaitAnswered::class, $late);
        $this->assertSame(['stopped', 'bob'], [$late->answer, $late->by]);
        $this->assertSame('failed', $stopped->fresh()->status);

        // A stop after an answer no job has taken on closes the run, and the answer stays on its wait.
        $this->plexus()->answer($second, true, 'ada');
        $this->plexus()->stop($answered->getKey(), 'bob');

        $this->assertSame(['yes', 'ada'], [$second->fresh()->answer, $second->fresh()->answered_by]);
        $this->assertSame('failed', $answered->fresh()->status);
        Bus::assertDispatchedTimes(ResumeRun::class, 1);
    }

    // Fails without: stop() taking a run whose wait is answered and not yet taken on (no queue plays its job), and the tick's answered half reading only waits that still hold their snapshot
    public function test_a_run_whose_answer_no_job_has_taken_on_can_be_stopped_and_keeps_the_answer()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $this->waits();
        [$run, $wait] = $this->waiting();
        config(['plexus.queue.connection' => 'sync']);
        $this->plexus()->answer($wait, false, 'ada', 'Not this one.');
        $answeredAt = $wait->fresh()->answered_at;
        $this->travel(1)->minutes();

        $stopped = $this->plexus()->stop($run, 'bob', 'Never mind.');

        $this->assertSame(['failed', 'stopped', 'The run was stopped by bob.'], [$stopped->status, $stopped->failure, $stopped->error]);
        $this->assertSame('failed', $run->fresh()->status);
        $kept = $wait->fresh();
        $this->assertSame(['no', 'Not this one.', 'ada', null, null], [$kept->answer, $kept->note, $kept->answered_by, $kept->resumed_at, $kept->context]);
        $this->assertEquals($answeredAt, $kept->answered_at);
        $step = $run->steps()->where('node_id', 'pause')->sole();
        $this->assertSame(['stopped', 'The run was stopped by bob.'], [$step->failure, $step->error]);
        Event::assertDispatchedTimes(RunEnded::class, 1);

        // The answer stays, and no tick hands it over again: its run no longer waits, and an idle tick asks only the
        // one statement that finds what waits, where the stopped wait would add the read of its run each minute.
        config(['plexus.queue.connection' => 'database']);
        $this->travel(20)->minutes();
        $statements = 0;
        DB::listen(function () use (&$statements) {
            $statements++;
        });
        $this->assertSame(['closed' => 0, 'sent' => 0, 'held' => 0, 'fault' => null], $this->app->make(WaitingRuns::class)->sweep());
        $this->assertSame(1, $statements);
    }

    // Fails without: the claim's write on the run conditional on a run that waits (a job after the stop would play it)
    public function test_a_job_that_comes_after_a_stop_takes_nothing()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->plexus()->answer($wait, true, 'ada');
        $this->plexus()->stop($run, 'bob');
        Event::fake([RunEnded::class]);

        Bus::dispatched(ResumeRun::class)->each(fn (ResumeRun $job) => $this->app->call([$job, 'handle']));

        $this->assertSame(['failed', 'stopped'], [$run->fresh()->status, $run->fresh()->failure]);
        $this->assertNull($wait->fresh()->resumed_at);
        $this->assertSame(0, $run->steps()->where('node_id', 'publish')->count());
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the stop of an answered wait refused once a job has taken the run on, and its lock read conditional on no job having taken it (a claim between its read and its write)
    public function test_a_stop_after_a_job_took_the_run_on_is_refused_and_writes_nothing()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        Bus::fake([ResumeRun::class]);
        $this->waits();
        [$run, $wait] = $this->waiting();
        [$racing, $racingWait] = $this->waiting();
        $this->plexus()->answer($wait, true, 'ada');
        $this->plexus()->answer($racingWait, true, 'ada');

        // Taken on before the stop: the run as the caller holds it still says waiting.
        $this->claimedByHand($wait);
        $late = $this->thrown(fn () => $this->plexus()->stop($run, 'bob'));
        $this->assertInstanceOf(WaitAnswered::class, $late);
        $this->assertInstanceOf(\InvalidArgumentException::class, $this->thrown(fn () => $this->plexus()->stop($run->getKey(), 'bob')));

        // Taken on just after the stop has read the wait.
        $claimed = false;
        Wait::retrieved(function (Wait $read) use (&$claimed) {
            if (! $claimed) {
                $claimed = true;
                Wait::query()->whereKey($read->getKey())->update(['resumed_at' => now()]);
                Run::query()->whereKey($read->run_id)->update(['status' => 'running', 'resumed_at' => now()]);
            }
        });
        $late = $this->thrown(fn () => $this->plexus()->stop($racing, 'bob'));

        $this->assertInstanceOf(WaitAnswered::class, $late);
        foreach ([$run, $racing] as $taken) {
            $this->assertSame('running', $taken->fresh()->status);
            $this->assertNull($taken->steps()->where('node_id', 'pause')->sole()->finished_at);
        }
        $this->assertNotNull($racingWait->fresh()->context);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the stop closing the run, its wait and its open step, and raising the event once
    public function test_stop_fails_the_run_closes_its_wait_and_step_and_raises_the_event()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        Event::fake([RunEnded::class]);
        $this->waits();
        [$run, $wait] = $this->waiting();
        [$done] = $this->waiting();
        Run::query()->whereKey($done->getKey())->update(['status' => 'done']);

        foreach ([fn () => $this->plexus()->stop($done->getKey(), 'ada'), fn () => $this->plexus()->stop($run, '  '), fn () => $this->plexus()->stop($run, 'ada', str_repeat('ą', 2001))] as $i => $refusal) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $this->thrown($refusal), "Refusal {$i}.");
        }
        $this->assertSame('waiting', $run->fresh()->status);
        $this->assertNull($wait->fresh()->answer);

        $stopped = $this->plexus()->stop($run, 'ada', 'Not now.');

        $this->assertSame(['failed', 'stopped', 'The run was stopped by ada.'], [$stopped->status, $stopped->failure, $stopped->error]);
        $stored = $run->fresh();
        $this->assertSame(['failed', 'stopped', 'The run was stopped by ada.'], [$stored->status, $stored->failure, $stored->error]);
        $this->assertNotNull($stored->finished_at);
        $closed = $wait->fresh();
        $this->assertSame(['stopped', 'Not now.', 'ada', null], [$closed->answer, $closed->note, $closed->answered_by, $closed->context]);
        $this->assertEquals(now(), $closed->answered_at);
        $step = $run->steps()->where('node_id', 'pause')->sole();
        $this->assertSame(['stopped', 'The run was stopped by ada.'], [$step->failure, $step->error]);
        $this->assertNotNull($step->finished_at);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        Bus::assertNothingDispatched();
    }

    // Fails without: a stop that cannot close the step undoing the whole stop.
    public function test_a_stop_whose_step_cannot_be_closed_writes_nothing_and_the_run_still_waits()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $this->waits();
        [$run, $wait] = $this->waiting();
        DB::listen(function (QueryExecuted $query) {
            if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'plexus_steps')) {
                throw new \RuntimeException('The lock wait timed out.');
            }
        });

        $thrown = $this->thrown(fn () => $this->plexus()->stop($run, 'ada'));

        $this->assertSame([\RuntimeException::class, 'The lock wait timed out.'], [$thrown::class, $thrown->getMessage()]);
        $this->assertSame(['waiting', 'waiting'], [$run->status, $run->fresh()->status]);
        $open = $wait->fresh();
        $this->assertNull($open->answer);
        $this->assertSame($wait->context, $open->context);
        $this->assertNull($run->steps()->where('node_id', 'pause')->sole()->finished_at);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the stop's write on the wait conditional on an open wait (an answer between its read and its write)
    public function test_an_answer_given_while_a_stop_reads_the_wait_wins_and_the_stop_writes_nothing()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $this->waits();
        [$run, $wait] = $this->waiting();
        // The answer comes once, just after the stop has read the wait open.
        $answered = false;
        Wait::retrieved(function (Wait $read) use (&$answered) {
            if (! $answered) {
                $answered = true;
                Wait::query()->whereKey($read->getKey())->update(['answer' => 'yes', 'answered_by' => 'ada', 'answered_at' => now()]);
            }
        });

        $late = $this->thrown(fn () => $this->plexus()->stop($run, 'bob'));

        $this->assertInstanceOf(WaitAnswered::class, $late);
        $this->assertSame(['yes', 'ada'], [$late->answer, $late->by]);
        $this->assertSame('waiting', $run->fresh()->status);
        $this->assertSame(['yes', 'ada'], [$wait->fresh()->answer, $wait->fresh()->answered_by]);
        $this->assertNull($run->steps()->where('node_id', 'pause')->sole()->finished_at);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the stop clearing the snapshot through clearSnapshot(), which redacts the shown text
    public function test_a_stop_with_redaction_on_clears_the_snapshot_and_redacts_the_shown_text()
    {
        $this->freezeSecond();
        config(['plexus.redact_steps' => true]);
        $this->plexus()->redactUsing(fn (string $text) => str_replace('Publish', '[masked]', $text));
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->assertSame('Publish this?', $wait->fresh()->shown);

        $this->plexus()->stop($run, 'ada');

        $stored = $wait->fresh();
        $this->assertSame([null, '[masked] this?'], [$stored->context, $stored->shown]);
    }

    // Fails without: the stop's RunEnded raised through afterCommit()
    public function test_a_stop_inside_the_host_transaction_raises_its_event_at_the_commit()
    {
        $this->freezeSecond();
        Event::fake([RunEnded::class]);
        $this->waits();
        [$run] = $this->waiting();
        $connection = DB::connection(config('plexus.connection'));

        $connection->beginTransaction();
        $this->plexus()->stop($run, 'ada');
        Event::assertNotDispatched(RunEnded::class);
        $connection->commit();

        Event::assertDispatchedTimes(RunEnded::class, 1);
    }

    // Fails without: waiting() reading only the open waits, of the flow named
    public function test_waiting_lists_the_open_waits_of_one_flow_or_of_all()
    {
        $this->freezeSecond();
        $version = $this->waits();
        $other = Version::draft(Flow::create(['slug' => 'other', 'name' => 'Other']), $version->graph($this->app->make(Registry::class)));
        $other->flow->update(['active_version_id' => $other->getKey()]);
        [, $first] = $this->waiting();
        [, $answered] = $this->waiting();
        $this->answeredByHand($answered);
        [, $second] = $this->waiting('other');

        $all = $this->plexus()->waiting();
        $one = $this->plexus()->waiting('waits');

        $this->assertSame([$first->getKey(), $second->getKey()], $all->modelKeys());
        $this->assertTrue($all->every(fn (Wait $wait) => $wait->relationLoaded('run') && $wait->run->getKey() === $wait->run_id));
        $this->assertSame([$first->getKey()], $one->modelKeys());
        $this->assertInstanceOf(UnknownFlow::class, $this->thrown(fn () => $this->plexus()->waiting('nope')));
    }

    // Fails without: `context` hidden on the model, and every column but it named in waiting()
    public function test_the_snapshot_goes_out_neither_with_the_list_of_what_waits_nor_with_the_event()
    {
        $this->freezeSecond();
        Event::fake([RunWaiting::class]);
        $this->waits();
        [, $stored] = $this->waiting();

        $listed = $this->plexus()->waiting()->sole();
        $event = Event::dispatched(RunWaiting::class)->sole()[0];

        $columns = array_values(array_diff(Schema::getColumnListing('plexus_waits'), ['context']));
        $this->assertEqualsCanonicalizing($columns, array_keys($listed->getAttributes()));
        $this->assertNotNull($stored->context);
        foreach ([$listed, $event->wait, $stored] as $wait) {
            $this->assertArrayNotHasKey('context', json_decode(json_encode($wait), true));
        }
    }

    // Fails without: an answer and a stop that read of a listed wait only what the list holds
    public function test_a_listed_wait_is_answered_and_its_run_stopped_on_a_host_with_strict_models()
    {
        $this->freezeSecond();
        Queue::fake();
        $this->waits();
        $this->waiting();
        $this->waiting();

        Model::shouldBeStrict();
        try {
            [$first, $second] = $this->plexus()->waiting()->all();
            $this->plexus()->answer($first, true, 'ada');
            $stopped = $this->plexus()->stop($second->run, 'ada');
        } finally {
            Model::shouldBeStrict(false);
        }

        $this->assertSame('yes', $first->fresh()->answer);
        Queue::assertPushed(ResumeRun::class, 1);
        $this->assertSame('failed', $stopped->status);
        $this->assertNull($second->fresh()->context);
    }

    // Fails without: the hand-over's failure caught and reported inside the after-commit callback
    public function test_an_answer_whose_job_cannot_be_handed_over_is_kept_and_the_failure_reported()
    {
        $this->freezeSecond();
        // The queue that fails by design has a connection of its own to the database: on PostgreSQL its failed insert
        // would else abort the test's transaction.
        $own = config('plexus.connection') ?: config('database.default');
        config(['database.connections.plexus_broken_queue' => config("database.connections.{$own}")]);
        config(['queue.connections.broken' => ['driver' => 'database', 'table' => 'plexus_no_such_jobs', 'queue' => 'default', 'retry_after' => 90, 'connection' => 'plexus_broken_queue']]);
        $this->waits();
        [$run, $wait] = $this->waiting();
        config(['plexus.queue.connection' => 'broken']);
        Exceptions::fake();

        $returned = $this->plexus()->answer($wait, true, 'ada');

        $this->assertSame([$run->getKey(), 'waiting'], [$returned->getKey(), $returned->status]);
        $this->assertSame('yes', $wait->fresh()->answer);
        Exceptions::assertReported(fn (QueryException $error) => str_contains($error->getMessage(), 'plexus_no_such_jobs'));
    }

    // Fails without: the answer's hand-over caught around send(), whatever it throws, so a kept answer is not told as a failure
    public function test_an_answer_whose_send_throws_is_kept_reported_and_handed_over_by_the_next_sweep()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        Exceptions::fake();
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->app->bind(WaitingRuns::class, fn () => new class extends WaitingRuns
        {
            public function send(Wait $wait): bool
            {
                throw new \RuntimeException('The queue went away.');
            }
        });

        $returned = $this->plexus()->answer($wait, true, 'ada');

        $this->assertSame([$run->getKey(), 'yes'], [$returned->getKey(), $wait->fresh()->answer]);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The queue went away.');
        Bus::assertNothingDispatched();

        $this->app->bind(WaitingRuns::class, fn () => new WaitingRuns);
        $this->app->make(WaitingRuns::class)->sweep();

        Bus::assertDispatchedTimes(ResumeRun::class, 1);
    }

    // Fails without: the listener's throw reported in stop() alone, so the run that is stopped is answered as stopped
    public function test_a_listener_of_run_ended_that_throws_leaves_a_stop_answered_and_reported()
    {
        $this->freezeSecond();
        Exceptions::fake();
        $this->waits();
        [$run] = $this->waiting();
        Event::listen(RunEnded::class, fn () => throw new \RuntimeException('The listener broke.'));

        $stopped = $this->plexus()->stop($run, 'ada');

        $this->assertSame(['failed', 'stopped'], [$stopped->status, $stopped->failure]);
        $this->assertSame('failed', $run->fresh()->status);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The listener broke.');
    }

    // Fails without: the guarded report around each failure of the hand-over, the sending's and the job's after the host's commit
    public function test_a_reporter_that_throws_does_not_undo_a_kept_answer()
    {
        $this->freezeSecond();
        $this->waits();
        [$run, $wait] = $this->waiting();
        [, $inside] = $this->waiting();
        $this->reporterThrows();
        $this->app->bind(WaitingRuns::class, fn () => new class extends WaitingRuns
        {
            public function send(Wait $wait): bool
            {
                throw new \RuntimeException('The queue went away.');
            }
        });

        $this->assertSame($run->getKey(), $this->plexus()->answer($wait, true, 'ada')->getKey());

        $this->app->bind(WaitingRuns::class, fn () => new WaitingRuns);
        $this->mock(Dispatcher::class)->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('The queue went away.'));
        DB::connection(config('plexus.connection'))->transaction(fn () => $this->plexus()->answer($inside, true, 'ada'));

        $this->assertSame(['yes', 'yes'], [$wait->fresh()->answer, $inside->fresh()->answer]);
    }

    // Fails without: the guarded report of a listener's throw in stop()
    public function test_a_reporter_that_throws_does_not_undo_a_stop()
    {
        $this->freezeSecond();
        $this->waits();
        [$run] = $this->waiting();
        $this->reporterThrows();
        Event::listen(RunEnded::class, fn () => throw new \RuntimeException('The listener broke.'));

        $this->assertSame(['failed', 'stopped'], [$this->plexus()->stop($run, 'ada')->status, $run->fresh()->failure]);
    }

    // Fails without: no answer is played inside the call that gives it.
    public function test_on_a_queue_that_plays_at_once_an_answer_is_kept_and_nothing_is_played()
    {
        $this->freezeSecond();
        $this->waits();
        [$run, $wait] = $this->waiting();
        config(['plexus.queue.connection' => 'sync']);

        $this->plexus()->answer($wait, true, 'ada');

        $this->assertSame('yes', $wait->fresh()->answer);
        $this->assertNull($wait->fresh()->dispatched_at);
        $this->assertSame('waiting', $run->fresh()->status);
    }

    // Fails without: send() asking whether a worker plays ResumeRun, the job it hands over, on the connection a host's queue route names.
    public function test_a_queue_route_that_plays_the_resume_at_once_keeps_the_answer_and_plays_nothing()
    {
        if (! method_exists(QueueManager::class, 'route')) {
            $this->markTestSkipped('Queue routes are Laravel 13\'s.');
        }
        $this->freezeSecond();
        $this->waits();
        [$run, $wait] = $this->waiting();
        config(['plexus.queue.connection' => null, 'queue.default' => 'database']);
        Queue::route(ResumeRun::class, connection: 'sync');

        $this->plexus()->answer($wait, true, 'ada');

        $this->assertSame('yes', $wait->fresh()->answer);
        $this->assertNull($wait->fresh()->dispatched_at);
        $this->assertSame('waiting', $run->fresh()->status);
    }

    // Fails without: an empty PLEXUS_QUEUE_CONNECTION read as the default connection, where send() kept the answer and handed nothing over.
    public function test_an_empty_queue_connection_hands_an_answer_over_on_the_default_connection()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        $this->waits();
        [, $wait] = $this->waiting();
        config(['plexus.queue.connection' => '', 'queue.default' => 'database']);

        $this->plexus()->answer($wait, true, 'ada');

        Bus::assertDispatched(ResumeRun::class, fn (ResumeRun $job) => $job->wait === $wait->getKey());
        $this->assertEquals(now(), $wait->fresh()->dispatched_at);
    }

    // Fails without: the job handed to the connection Worker::works() approved, where an empty setting names the default.
    public function test_with_an_empty_queue_connection_the_job_goes_to_the_default_connection_works_approved()
    {
        $this->waits();
        [, $wait] = $this->waiting();
        $pushed = new \ArrayObject;
        Queue::extend('recording', fn () => new class($pushed) implements ConnectorInterface
        {
            public function __construct(private \ArrayObject $pushed) {}

            public function connect(array $config)
            {
                return new class($this->pushed) extends NullQueue
                {
                    public function __construct(private \ArrayObject $pushed) {}

                    public function push($job, $data = '', $queue = null)
                    {
                        $this->pushed[] = [$this->getConnectionName(), $job::class];

                        return null;
                    }
                };
            }
        });
        config(['queue.connections.recorded' => ['driver' => 'recording'], 'plexus.queue.connection' => '', 'queue.default' => 'recorded']);

        $this->plexus()->answer($wait, true, 'ada');

        $this->assertSame([['recorded', ResumeRun::class]], $pushed->getArrayCopy());
    }

    // Fails without: a wait whose flow is gone handed over all the same, for its job to close the run as gone
    public function test_a_wait_whose_flow_is_gone_is_handed_over_on_the_default_time_limit()
    {
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
        $this->waits();
        [, $wait] = $this->waiting();
        // A flow no row has, as a database with no cascading foreign key leaves the wait of a deleted flow.
        $wait->flow_id = 999_999;

        $this->assertTrue($this->app->make(WaitingRuns::class)->send($wait));

        Bus::assertDispatched(ResumeRun::class, fn (ResumeRun $job) => $job->wait === $wait->getKey() && $job->timeout === 240 + 30);
        $this->assertEquals(now(), $wait->fresh()->dispatched_at);
    }
}
