<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Jobs\GoOnRun;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Mail\WaitMail;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\CannotGoOn;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** A stopped run sent on: back to wait at the step it was stopped at. */
class StoppedRunGoesOnTest extends TestCase
{
    use EndedRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.queue.connection' => 'database']);
        Queue::fake();
    }

    private function goOn(Run $run): Run
    {
        return $this->app->make(HaltedRuns::class)->goOn($run->fresh(), 'bob');
    }

    /** Answers the run's open wait with a yes and plays its job. */
    private function answersYes(Run $run): Run
    {
        $wait = $this->waitOf($run);
        $this->plexus()->answer($wait, true, 'ada');
        $this->app->make(WaitingRuns::class)->resume($wait->getKey(), 270);

        return $run->fresh();
    }

    /** @return list<string> */
    private function played(Run $run): array
    {
        return $run->steps()->orderBy('sequence')->get()->map(fn ($step) => "{$step->sequence} {$step->node_id}")->all();
    }

    // Fails without: the new step and wait rows of a run put back to wait
    public function test_a_stopped_run_waits_again_at_the_same_step()
    {
        $this->freezeSecond();
        $run = $this->stopped();
        $old = [$run->steps()->orderBy('sequence')->get()->toArray(), $this->waitOf($run)->toArray()];
        $first = $this->waitOf($run);
        $this->travel(2)->hours();
        Event::fake([RunWaiting::class]);

        $run = $this->goOn($run);

        $wait = $this->waitOf($run);
        $this->assertSame(['waiting', null, null, null], [$run->status, $run->failure, $run->error, $run->finished_at]);
        $this->assertSame(['1 start', '2 draft', '3 pause', '4 pause'], $this->played($run));
        $this->assertSame([4, $first->round, $first->kind, null, null], [$wait->step, $wait->round, $wait->kind, $wait->answer, $wait->resumed_at]);
        $this->assertNotSame($first->getKey(), $wait->getKey());
        $this->assertTrue($wait->due_at->equalTo(now()->addMinutes(60)));
        $this->assertSame([4, 0], [$wait->context['sequence'], $wait->context['step_ms']]);
        $this->assertSame($old, [$run->steps()->where('sequence', '<', 4)->orderBy('sequence')->get()->toArray(), $first->fresh()->toArray()]);
        Event::assertDispatchedTimes(RunWaiting::class, 1);
    }

    // Fails without: a wait the built answering and resuming can take on
    public function test_the_answer_then_takes_the_run_on_by_the_built_path()
    {
        $run = $this->goOn($this->stopped());

        $run = $this->answersYes($run);

        $this->assertSame(['done', ['1 start', '2 draft', '3 pause', '4 pause', '5 publish']], [$run->status, $this->played($run)]);
        Queue::assertPushed(ResumeRun::class, 1);
        Queue::assertNotPushed(GoOnRun::class);
    }

    // Fails without: the old wait, cleared by its stop, left unclaimed
    public function test_an_answer_given_before_the_stop_is_not_taken_on()
    {
        $run = $this->aWaitingRun();
        $first = $this->waitOf($run);
        $this->plexus()->answer($first, true, 'ada');
        $this->plexus()->stop($run, 'bob');
        $this->goOn($run);

        $this->app->make(WaitingRuns::class)->resume($first->getKey(), 270);

        $this->assertSame(['waiting', null, null], [$run->fresh()->status, $this->waitOf($run)->answer, $first->fresh()->resumed_at]);
    }

    // Fails without: the old due time kept, and a passed one closed and sent at once
    public function test_a_delay_keeps_its_time_and_goes_on_at_once_when_it_has_passed()
    {
        $this->freezeSecond();
        $this->waits(pause: ['kind' => 'time', 'minutes' => 60]);
        $early = $this->plexus()->stop($this->plexus()->run('waits', ['text' => 'hi']), 'bob');
        $late = $this->plexus()->stop($this->plexus()->run('waits', ['text' => 'hi']), 'bob');
        $due = $this->waitOf($early)->due_at;

        $this->travel(10)->minutes();
        $early = $this->goOn($early);

        $this->assertSame([null, true], [$this->waitOf($early)->answer, $this->waitOf($early)->due_at->equalTo($due)]);
        Queue::assertNothingPushed();

        $this->travel(2)->hours();
        $late = $this->goOn($late);

        $this->assertSame('passed', $this->waitOf($late)->answer);
        Queue::assertPushed(ResumeRun::class, 1);
    }

    // Fails without: a wait made from the kept state, and not by the type's run()
    public function test_a_type_of_the_application_is_not_run_again()
    {
        $this->waits();
        $type = new class extends WaitingNode
        {
            public int $runs = 0;

            public function run(array $config, RunContext $context): Outcome
            {
                $this->runs++;

                return parent::run($config, $context);
            }
        };
        $this->app->make(Registry::class)->node($type);
        $run = $this->plexus()->stop($this->plexus()->run('waits', ['text' => 'hi']), 'bob');

        $run = $this->answersYes($this->goOn($run));

        $this->assertSame(['done', 1], [$run->status, $type->runs]);
    }

    // Fails without: the second stop's state read as the latest
    public function test_a_run_stopped_twice_goes_on_twice()
    {
        $run = $this->goOn($this->stopped());

        $run = $this->answersYes($this->goOn($this->plexus()->stop($run, 'bob')));

        $this->assertSame(['done', ['1 start', '2 draft', '3 pause', '4 pause', '5 pause', '6 publish'], 3], [$run->status, $this->played($run), Wait::query()->count()]);
    }

    // Fails without: the text of the halt, which no Redactor has masked
    public function test_the_shown_text_is_asked_whole_with_redaction_on()
    {
        config(['plexus.redact_steps' => true]);
        $this->waits(pause: ['shown' => 'Write to jonas@example.com']);
        $run = $this->plexus()->stop($this->plexus()->run('waits', ['text' => 'hi']), 'bob');

        $run = $this->goOn($run);

        $this->assertSame('Write to jonas@example.com', $this->waitOf($run)->shown);
    }

    // Fails without: a run that waits again counted as one that another press sent on
    public function test_a_second_press_on_a_stopped_run_is_told_it_already_goes_on()
    {
        $run = $this->stopped();
        $this->goOn($run);

        try {
            $this->goOn($run);
            $this->fail('A second wait was made.');
        } catch (CannotGoOn $error) {
            $this->assertSame(CannotGoOn::ALREADY, $error->reason);
        }

        $this->assertSame(2, Wait::query()->count());
    }

    // Fails without: WAITING counted as under way only for a run that went on
    public function test_a_run_that_waits_and_was_never_stopped_cannot_go_on()
    {
        $run = $this->aWaitingRun();

        try {
            $this->goOn($run);
            $this->fail('A waiting run went on.');
        } catch (CannotGoOn $error) {
            $this->assertSame(CannotGoOn::NOT_FAILED, $error->reason);
        }
    }

    // Fails without: a state the verdict found and the press had not read told as ALREADY
    public function test_a_stop_that_commits_as_the_press_reads_is_told_as_one_that_came_between()
    {
        $run = $this->stopped();
        $halt = (array) DB::table('plexus_halts')->first();
        DB::table('plexus_halts')->delete();
        Run::retrieved(function (Run $read) use (&$halt) {
            // The verdict's own read of the run is the one that asks whether its flow is there.
            if ($halt !== null && array_key_exists('flow_exists', $read->getAttributes())) {
                DB::table('plexus_halts')->insert($halt);
                $halt = null;
            }
        });

        try {
            $this->goOn($run);
            $this->fail('A going on was made from a state nobody read.');
        } catch (CannotGoOn $error) {
            $this->assertSame(CannotGoOn::ALREADY, $error->reason);
        }
    }

    // Fails without: the fault of the wait's insert let out without what it was to hold
    public function test_a_fault_as_the_wait_is_written_holds_nothing_of_the_state()
    {
        $this->waits(pause: ['shown' => 'Write to jonas@example.com']);
        $run = $this->plexus()->stop($this->plexus()->run('waits', ['text' => 'hi']), 'bob');
        Wait::creating(fn () => throw new QueryException('testing', 'insert into plexus_waits values (?)', ['Write to jonas@example.com'], new \PDOException('no room')));

        try {
            $this->goOn($run);
            $this->fail('The press went through.');
        } catch (\RuntimeException $error) {
            $this->assertStringNotContainsString('jonas@example.com', (string) $error);
        }

        $this->assertSame('failed', $run->fresh()->status);
    }

    /** A called run stopped with its caller, both stored as stop() leaves them. */
    private function stoppedChain(): array
    {
        $this->asks();
        $this->thanks();
        $caller = $this->plexus()->stop($this->thank(), 'bob');

        return [$caller->fresh(), $this->calledBy($caller)];
    }

    /** @return list<array{int, string}> the runs RunWaiting is raised for from here on, in order */
    private function &waitingEvents(): array
    {
        $raised = [];
        Event::listen(RunWaiting::class, function (RunWaiting $event) use (&$raised) {
            $raised[] = [$event->run->getKey(), $event->run->status];
        });

        return $raised;
    }

    // Fails without: the called run put back to wait with its caller, after it
    public function test_a_called_run_stopped_with_its_caller_goes_on_with_it()
    {
        [$caller, $called] = $this->stoppedChain();
        $raised = &$this->waitingEvents();

        $this->goOn($caller);

        $this->assertSame([[$caller->id, 'waiting'], [$called->id, 'waiting']], $raised);
        $this->assertSame(['waiting', null], [$caller->fresh()->status, $this->waitOf($caller)->answer]);
        Queue::assertNothingPushed();

        $this->answersYes($called);
        $this->app->make(WaitingRuns::class)->resume($this->waitOf($caller)->getKey(), 270);

        $this->assertSame(['done', 'done', 'Sent.'], [$called->fresh()->status, $caller->fresh()->status, $caller->fresh()->output['text']]);
    }

    public static function endedMeanwhile(): array
    {
        return [
            'done alone' => ['wentOnAlone', 'Sent.'],
            'pruned' => ['pruned', 'It failed.'],
            'stopped before this version' => ['stoppedBeforeThisVersion', 'It failed.'],
        ];
    }

    private function wentOnAlone(Run $called): void
    {
        $this->answersYes($this->goOn($called));
    }

    private function pruned(Run $called): void
    {
        $called->delete();
    }

    private function stoppedBeforeThisVersion(Run $called): void
    {
        Halt::query()->where('run_id', $called->getKey())->delete();
    }

    // Fails without: the caller's new wait closed at once where the called run has no going on of its own
    #[DataProvider('endedMeanwhile')]
    public function test_a_caller_takes_the_ending_of_a_called_run_that_ended_meanwhile(string $how, string $text)
    {
        [$caller, $called] = $this->stoppedChain();
        $this->{$how}($called);

        $this->goOn($caller);

        $this->assertSame('ended', $this->waitOf($caller)->answer);
        Queue::assertPushed(ResumeRun::class, fn (ResumeRun $job) => $job->wait === $this->waitOf($caller)->getKey());
        $this->app->make(WaitingRuns::class)->resume($this->waitOf($caller)->getKey(), 270);
        $this->assertSame(['done', $text], [$caller->fresh()->status, $caller->fresh()->output['text']]);
    }

    // Fails without: a called run that failed by itself left alone, though it could go on
    public function test_a_caller_takes_the_failure_of_a_called_run_that_failed_while_it_was_stopped()
    {
        $called = $this->failedUnderAStoppedCaller();
        $caller = Run::findOrFail($called->origin_run_id);

        $this->goOn($caller);
        $this->app->make(WaitingRuns::class)->resume($this->waitOf($caller)->getKey(), 270);

        $this->assertSame(['failed', 'done', 'It failed.'], [$called->fresh()->status, $caller->fresh()->status, $caller->fresh()->output['text']]);
    }

    // Fails without: the caller and the called run written in one transaction
    public function test_no_sweep_sees_a_caller_wait_for_a_run_still_failed()
    {
        [$caller, $called] = $this->stoppedChain();
        $raised = &$this->waitingEvents();
        Step::creating(fn (Step $step) => (int) $step->run_id === $called->getKey() ? throw new \RuntimeException('the write failed') : null);

        try {
            $this->goOn($caller);
            $this->fail('The press went through.');
        } catch (\RuntimeException $error) {
            $this->assertSame('the write failed', $error->getMessage());
        }

        $this->assertSame(['failed', 'failed', 2, []], [$caller->fresh()->status, $called->fresh()->status, Wait::query()->count(), $raised]);
        Queue::assertNothingPushed();
    }

    // Fails without: a called run another press sent on first left out, and the caller's wait kept open
    public function test_a_called_run_another_press_sent_on_first_is_left_to_it()
    {
        [$caller, $called] = $this->stoppedChain();
        Step::creating(function (Step $step) use ($caller, $called) {
            if ((int) $step->run_id === $caller->getKey()) {
                Halt::query()->where('run_id', $called->getKey())->update(['turn' => 1]);
                Run::query()->whereKey($called->getKey())->update(['status' => 'waiting', 'failure' => null]);
            }
        });

        $this->goOn($caller);

        $this->assertSame(['waiting', 'waiting', null, 3], [$caller->fresh()->status, $called->fresh()->status, $this->waitOf($caller)->answer, Wait::query()->count()]);
    }

    // Fails without: no open wait of a stopped caller for its called run to close
    public function test_a_called_run_sent_on_alone_wakes_no_one_while_its_caller_is_stopped()
    {
        [$caller, $called] = $this->stoppedChain();

        $this->answersYes($this->goOn($called));

        $this->assertSame(['done', 'failed'], [$called->fresh()->status, $caller->fresh()->status]);
        Queue::assertPushed(ResumeRun::class, 1);
    }

    // Fails without: the chain walked past its first link
    public function test_a_chain_of_three_goes_on_from_the_top_down()
    {
        $this->asks();
        $this->thanks();
        $this->activated('parcel', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'thank', 'type' => 'subflow', 'config' => ['flow' => 'paid-order-thanks']],
        ], [['from' => 'start', 'port' => 'out', 'to' => 'thank']]);
        $top = $this->plexus()->stop($this->plexus()->run('parcel', []), 'bob');
        $raised = &$this->waitingEvents();

        $this->goOn($top);

        $this->assertSame(Run::query()->orderBy('id')->pluck('id')->all(), array_column($raised, 0));
        $this->assertSame(['waiting', 'waiting', 'waiting'], Run::query()->orderBy('id')->pluck('status')->all());
    }

    // Fails without: the close of the caller's wait left to the commit of the host's transaction
    public function test_a_hosts_transaction_holds_the_close_of_the_callers_wait_until_it_commits()
    {
        [$caller, $called] = $this->stoppedChain();
        $this->pruned($called);

        DB::transaction(function () use ($caller) {
            $this->goOn($caller);

            $this->assertNull($this->waitOf($caller)->answer);
        });

        $this->assertSame('ended', $this->waitOf($caller)->answer);
        Queue::assertPushed(ResumeRun::class, 1);
    }

    // Fails without: a due time on the caller's new wait by which a sweep finds it
    public function test_a_sweep_closes_the_callers_wait_where_the_press_died_before_closing_it()
    {
        [$caller, $called] = $this->stoppedChain();
        $this->stoppedBeforeThisVersion($called);
        $this->partialMock(WaitingRuns::class)->shouldReceive('closeIfOver')->once();
        $this->goOn($caller);
        $this->app->forgetInstance(WaitingRuns::class);
        $this->assertNull($this->waitOf($caller)->answer);

        $this->app->make(WaitingRuns::class)->sweep();

        $this->assertSame('ended', $this->waitOf($caller)->answer);
        Queue::assertPushed(ResumeRun::class, 1);
    }

    public static function hostTransactions(): array
    {
        return ['committed' => [true], 'rolled back' => [false]];
    }

    // Fails without: the event of a run put back to wait held until the host's commit, and dropped with its rollback
    #[DataProvider('hostTransactions')]
    public function test_a_run_sent_on_inside_a_hosts_transaction_is_heard_of_only_once_committed(bool $commits)
    {
        config(['plexus.waits.to' => 'editor@example.com']);
        $run = $this->stopped();
        $before = [$run->fresh()->toArray(), $run->steps()->count(), Wait::query()->count(), (array) DB::table('plexus_halts')->sole()];
        Mail::fake();
        $raised = &$this->waitingEvents();

        DB::beginTransaction();
        $this->goOn($run);
        $this->assertSame([], $raised);
        Mail::assertNothingSent();
        $commits ? DB::commit() : DB::rollBack();

        if ($commits) {
            $this->assertSame([[$run->id, 'waiting']], $raised);
            Mail::assertSent(WaitMail::class, 1);
        } else {
            $this->assertSame($before, [$run->fresh()->toArray(), $run->steps()->count(), Wait::query()->count(), (array) DB::table('plexus_halts')->sole()]);
            $this->assertSame([], $raised);
            Mail::assertNothingSent();
        }
        Queue::assertNothingPushed();
    }
}
