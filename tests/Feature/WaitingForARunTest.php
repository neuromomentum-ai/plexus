<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use NeuroMomentum\Plexus\Dashboard\Resources\WaitResource;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Exceptions\WaitAnswered;
use NeuroMomentum\Plexus\Facades\Plexus as PlexusFacade;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Mail\WaitMail;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Nodes\WaitFor;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Redaction\Redactor;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A run that calls a flow whose run waits: it waits for that run, and goes on once that run has ended. */
class WaitingForARunTest extends TestCase
{
    use CallingFlow;
    use RefreshDatabase;
    use ScheduledFlow;
    use WaitingFlow;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('plexus.queue.connection', 'database');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-13 12:31:00');
        Bus::fake([ResumeRun::class]);
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    /** A run of `paid-order-thanks` that waits for the run it called, and that run, which waits for a person. */
    private function waitingForTheCalled(): array
    {
        $this->asks();
        $this->thanks();
        $caller = $this->thank();

        return [$caller, $this->calledBy($caller)];
    }

    /** A run of `top`, which calls `paid-order-thanks`, which calls `customer-note`: the three runs from the top down. */
    private function threeDeep(): array
    {
        $this->asks();
        $this->thanks();
        $this->activated('top', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'call', 'type' => 'subflow', 'config' => ['flow' => 'paid-order-thanks']],
        ], [['from' => 'start', 'port' => 'out', 'to' => 'call']]);
        $top = $this->plexus()->run('top', []);
        $middle = $this->calledBy($top);

        return [$top, $middle, $this->calledBy($middle)];
    }

    /** Plays the one job handed over for the run's latest wait, as a worker does, and answers the run as it is stored. */
    private function takenOn(Run $run): Run
    {
        $wait = $this->waitOf($run)->getKey();
        $job = Bus::dispatched(ResumeRun::class, fn (ResumeRun $job) => $job->wait === $wait)->sole();
        $this->app->forgetScopedInstances();
        $this->app->call([$job, 'handle']);

        return $run->fresh();
    }

    /** Ends the run by a statement of its own, which tells nobody. */
    private function endedUnseen(Run $run, string $status = 'failed'): void
    {
        Run::query()->whereKey($run->getKey())->update(['status' => $status, 'finished_at' => now()]);
    }

    /** Binds the package's own WaitingRuns with a hand-over that throws for a wait for a run. */
    private function handOverThrows(): void
    {
        $this->app->bind(WaitingRuns::class, fn () => new class extends WaitingRuns
        {
            public function send(Wait $wait): bool
            {
                return $wait->kind === 'run' ? throw new \RuntimeException('The queue is away.') : parent::send($wait);
            }
        });
    }

    /** @return list<?string> how the run was ended */
    private function ending(Run $run): array
    {
        $stored = $run->fresh();

        return [$stored->status, $stored->failure, $stored->error];
    }

    private function noteOf(Run $run): Step
    {
        return $run->steps()->where('node_id', 'note')->sole();
    }

    // Fails without: the wait for the run a node called, in the place of a fault, stored and told as any wait is.
    public function test_a_caller_waits_for_the_run_it_called(): void
    {
        $told = [];
        Event::listen(RunWaiting::class, function (RunWaiting $event) use (&$told) {
            $told[] = [$event->run->getKey(), $event->wait->kind];
        });

        [$caller, $called] = $this->waitingForTheCalled();

        $this->assertSame(['waiting', 'waiting'], [$caller->status, $called->status]);
        $wait = $this->waitOf($caller);
        $this->assertSame(['run', $called->getKey(), 'note'], [$wait->kind, $wait->awaited(), $wait->node_id]);
        $this->assertNull($this->waitOf($called)->awaited());
        $this->assertEquals(now(), $wait->due_at);
        $this->assertNull($this->noteOf($caller)->finished_at);
        $this->assertSame([[$called->getKey(), 'person'], [$caller->getKey(), 'run']], $told);
        $this->assertContains($wait->getKey(), $this->plexus()->waiting('paid-order-thanks')->modelKeys());
    }

    // Fails without: the sweep leaving a wait for a run that has not ended, though its time has passed.
    public function test_the_callers_wait_is_not_closed_as_time_passes(): void
    {
        [$caller] = $this->waitingForTheCalled();
        $this->travel(1)->days();

        $this->assertSame([0, ['No schedule was due.']], $this->tick());

        $this->assertNull($this->waitOf($caller)->answer);
        Bus::assertNotDispatched(ResumeRun::class);
    }

    // Fails without: the caller woken by the end of the run it waits for, and its node going on by `out` with that run's output.
    public function test_the_caller_goes_on_by_out_when_the_called_run_is_answered_and_ends(): void
    {
        $spends = fn (int $tokens) => fn () => new Outcome('out', ['text' => 'Dear Ann.'], new Usage('anthropic', 'm1', $tokens));
        $this->asks($spends(100_000));
        $this->thanks(looks: $spends(50_000));
        $caller = $this->thank();
        $called = $this->calledBy($caller);

        $this->plexus()->answer($this->waitOf($called), true, 'ada');
        $called = $this->takenOn($called);
        $wait = $this->waitOf($caller);
        $this->assertSame(['ended', null], [$wait->answer, $wait->answered_by]);
        $caller = $this->takenOn($caller);

        $this->assertSame(['done', 'Sent.'], [$caller->status, $caller->output['text']]);
        $note = $this->noteOf($caller);
        $this->assertSame('out', $note->port);
        $this->assertSame([$called->getKey(), 'Sent.'], [$note->output['run'], $note->output['output']['text']]);
        $this->assertEqualsWithDelta(0.05, (float) $caller->cost_usd, 1e-9);
        $this->assertEqualsWithDelta(0.1, (float) $called->cost_usd, 1e-9);
    }

    // Fails without: a stopped run waking the run that waits for it, whose node leaves by `failed` with why.
    public function test_the_caller_goes_on_by_failed_when_the_called_run_is_stopped(): void
    {
        [$caller, $called] = $this->waitingForTheCalled();

        $this->plexus()->stop($called, 'ada');
        $caller = $this->takenOn($caller);

        $this->assertSame(['done', 'It failed.'], [$caller->status, $caller->output['text']]);
        $this->assertSame('failed', $this->noteOf($caller)->port);
        $this->assertEquals(['run' => $called->getKey(), 'failure' => 'stopped', 'error' => 'The run was stopped by ada.'], $this->noteOf($caller)->output);
    }

    // Fails without: the caller woken by the end of the called run alone, whatever number of times that run waits.
    public function test_a_called_run_that_waits_twice_keeps_its_caller_waiting_until_it_ends(): void
    {
        [$caller, $called] = $this->waitingForTheCalled();

        $this->plexus()->answer($this->waitOf($called), false, 'ada', 'Shorter.');
        $this->assertSame('waiting', $this->takenOn($called)->status);
        $this->assertNull($this->waitOf($caller)->answer);

        $this->plexus()->answer($this->waitOf($called), true, 'ada');
        $this->assertSame('done', $this->takenOn($called)->status);
        $this->assertSame('done', $this->takenOn($caller)->status);
    }

    // Fails without: the sweep answering the wait for a run that has ended, or that is no longer stored.
    public function test_the_sweep_wakes_a_caller_whose_called_run_ended_unseen(): void
    {
        [$caller, $called] = $this->waitingForTheCalled();
        $this->endedUnseen($called);
        $other = $this->thank();
        $gone = $this->calledBy($other);
        $gone->delete();

        $this->assertSame([0, ['No schedule was due.', 'Closed 2 wait(s) whose time had passed.']], $this->tick());

        $this->assertSame('ended', $this->waitOf($caller)->answer);
        $this->takenOn($caller);
        $this->assertSame('failed', $this->noteOf($caller)->port);
        $this->takenOn($other);
        $this->assertSame('failed', $this->noteOf($other)->port);
        $this->assertEquals(['run' => $gone->getKey(), 'failure' => null, 'error' => 'The called run is no longer stored.'], $this->noteOf($other)->output);
    }

    // Fails without: a wake that finds no wait yet answering so, and the next tick answering the wait stored after it.
    public function test_a_called_run_that_ends_before_its_callers_wait_is_stored_is_found_by_the_sweep(): void
    {
        $this->asks();
        $this->thanks();
        $woken = null;
        Wait::creating(function (Wait $wait) use (&$woken) {
            if ($wait->kind === 'run') {
                $called = Run::findOrFail($wait->awaited());
                $this->endedUnseen($called, 'done');
                $woken = $this->app->make(WaitingRuns::class)->wake($called->fresh());
            }
        });

        $caller = $this->thank();
        $this->assertFalse($woken);
        $this->assertNull($this->waitOf($caller)->answer);
        $this->tick();

        $this->assertSame('ended', $this->waitOf($caller)->answer);
        $this->assertSame('done', $this->takenOn($caller)->status);
    }

    // Fails without: one conditional write shared by the wake and the sweep.
    public function test_a_wake_and_a_sweep_together_send_one_job(): void
    {
        [$caller, $called] = $this->waitingForTheCalled();
        $this->endedUnseen($called, 'done');
        $runs = $this->app->make(WaitingRuns::class);
        $woken = null;
        // The wake comes once the sweep has read that the called run ended, before it writes.
        DB::listen(function (QueryExecuted $query) use (&$woken, $runs, $called) {
            if ($woken === null && preg_match('/^select .*status.* from .plexus_runs/', $query->sql) === 1) {
                $woken = false;
                $woken = $runs->wake($called->fresh());
            }
        });

        $counts = $runs->sweep();

        $this->assertTrue($woken);
        $this->assertSame([0, 0, 0, null], array_values($counts));
        $this->assertFalse($runs->wake($called->fresh()));
        Bus::assertDispatchedTimes(ResumeRun::class, 1);
        $this->assertSame('ended', $this->waitOf($caller)->answer);
    }

    // Fails without: the fault of the read of the called runs kept from the waits whose time has come.
    public function test_a_sweep_that_cannot_read_the_called_runs_closes_the_other_waits(): void
    {
        Exceptions::fake();
        [$caller, $called] = $this->waitingForTheCalled();
        $this->endedUnseen($called);
        $this->waits();
        $timed = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);
        $this->travel(2)->hours();
        DB::listen(function (QueryExecuted $query) {
            if (preg_match('/^select .*status.* from .plexus_runs/', $query->sql) === 1) {
                throw new \RuntimeException('The database is away.');
            }
        });

        $counts = $this->app->make(WaitingRuns::class)->sweep();

        $this->assertSame([1, 'The database is away.'], [$counts['closed'], $counts['fault']?->getMessage()]);
        $this->assertSame(['none', null], [$this->waitOf($timed)->answer, $this->waitOf($caller)->answer]);
    }

    // Fails without: a stop going on to the run the stopped one waits for, and from there down, told from the top.
    public function test_stopping_a_caller_stops_the_run_it_waits_for(): void
    {
        $runs = $this->threeDeep();
        $told = [];
        Event::listen(RunEnded::class, function (RunEnded $event) use (&$told) {
            $told[] = $event->run->getKey();
        });

        $this->plexus()->stop($runs[0], 'ada', 'No longer needed.');

        foreach ($runs as $run) {
            $this->assertSame(['failed', 'stopped', 'The run was stopped by ada.'], $this->ending($run));
            $wait = $this->waitOf($run);
            $this->assertSame(['stopped', 'ada', 'No longer needed.'], [$wait->answer, $wait->answered_by, $wait->note]);
        }
        $this->assertSame(array_map(fn (Run $run) => $run->getKey(), $runs), $told);
        Bus::assertNotDispatched(ResumeRun::class);
    }

    // Fails without: a called run that is being played left to end by itself, waking nobody.
    public function test_stopping_a_caller_whose_called_run_is_being_played_leaves_that_run(): void
    {
        Exceptions::fake();
        $caller = null;
        $this->asks(sends: function () use (&$caller) {
            $this->plexus()->stop($caller->fresh(), 'ada');

            return new Outcome('out', ['text' => 'Sent.']);
        });
        $this->thanks();
        $caller = $this->thank();
        $called = $this->calledBy($caller);

        $this->plexus()->answer($this->waitOf($called), true, 'ada');

        $this->assertSame('done', $this->takenOn($called)->status);
        $this->assertSame(['failed', 'stopped', 'The run was stopped by ada.'], $this->ending($caller));
        $this->assertSame('stopped', $this->waitOf($caller)->answer);
        Bus::assertDispatchedTimes(ResumeRun::class, 1);
        Exceptions::assertNothingReported();
    }

    // Fails without: the called run stopped where its caller cannot wait, so that nobody is asked for a run that has ended.
    public function test_a_caller_on_a_thread_fails_and_the_run_it_called_is_stopped(): void
    {
        $this->asks();
        $this->thanks();

        $caller = $this->plexus()->run('paid-order-thanks', ['text' => 'Hi'], $this->plexus()->thread('paid-order-thanks'));

        $this->assertSame(['failed', 'node', Wait::ON_A_THREAD], $this->ending($caller));
        $this->assertSame(['failed', 'stopped', "The run was stopped by run {$caller->getKey()}."], $this->ending($this->calledBy($caller)));
    }

    // Fails without: the called run stopped where the write of its caller's wait throws.
    public function test_a_wait_that_cannot_be_written_stops_the_called_run(): void
    {
        $this->asks();
        $this->thanks();
        Wait::creating(fn (Wait $wait) => $wait->kind === 'run' ? throw new \RuntimeException('The disk is full.') : null);

        $caller = $this->thank();

        $this->assertSame(['failed', 'node', 'RuntimeException: The disk is full.'], $this->ending($caller));
        $this->assertSame(['failed', 'stopped', "The run was stopped by run {$caller->getKey()}."], $this->ending($this->calledBy($caller)));
    }

    // Fails without: the called run stopped where its caller was closed while it called.
    public function test_a_caller_closed_before_it_waits_stops_the_called_run(): void
    {
        $this->asks(writes: function () {
            Run::query()->whereNull('origin_run_id')->update(['status' => 'failed', 'failure' => 'limit', 'error' => Run::ABANDONED]);

            return new Outcome('out', ['text' => 'Dear Ann.']);
        });
        $this->thanks();

        $caller = $this->thank();

        $this->assertSame(['failed', 'limit', Run::ABANDONED], $this->ending($caller));
        $this->assertSame(['failed', 'stopped', "The run was stopped by run {$caller->getKey()}."], $this->ending($this->calledBy($caller)));
    }

    // Fails without: a fault of the called run's stop reported, with the caller's own ending standing.
    public function test_a_stop_of_the_called_run_that_faults_is_reported_and_the_callers_ending_stands(): void
    {
        Exceptions::fake();
        $this->asks();
        $this->thanks();
        $stopped = $this->thank();
        $this->app->bind(WaitingRuns::class, fn () => new class extends WaitingRuns
        {
            public function stop(Run $run, string $by, ?string $note = null): Run
            {
                return $run->origin_run_id === null ? parent::stop($run, $by, $note) : throw new \RuntimeException('The disk is full.');
            }
        });

        $this->plexus()->stop($stopped, 'ada');
        $refused = $this->plexus()->run('paid-order-thanks', ['text' => 'Hi'], $this->plexus()->thread('paid-order-thanks'));

        $this->assertSame(['failed', 'stopped', 'The run was stopped by ada.'], $this->ending($stopped));
        $this->assertSame(['failed', 'node', Wait::ON_A_THREAD], $this->ending($refused));
        $this->assertSame(['waiting', 'waiting'], [$this->calledBy($stopped)->status, $this->calledBy($refused)->status]);
        Exceptions::assertReportedCount(2);
    }

    // Fails without: the fault of the called run's stop let out where the caller's transaction could not be put back.
    public function test_a_stop_of_the_called_run_that_loses_the_callers_transaction_throws(): void
    {
        [$caller] = $this->waitingForTheCalled();
        $this->app->bind(WaitingRuns::class, fn () => new class extends WaitingRuns
        {
            public function stop(Run $run, string $by, ?string $note = null): Run
            {
                if ($run->origin_run_id === null) {
                    return parent::stop($run, $by, $note);
                }
                // The level left one up is what a rollback to a savepoint that is gone leaves.
                DB::connection($run->getConnectionName())->beginTransaction();

                throw new \RuntimeException('SAVEPOINT trans2 does not exist');
            }
        });

        $this->expectExceptionMessage('SAVEPOINT trans2 does not exist');
        try {
            $this->plexus()->stop($caller, 'ada');
        } finally {
            DB::connection($caller->getConnectionName())->rollBack();
        }
    }

    // Fails without: a called run that cannot wait ended as failed, with its caller going on by `failed` and no wait stored.
    public function test_a_called_run_that_no_queue_would_take_on_fails_and_its_caller_goes_on(): void
    {
        config(['plexus.queue.connection' => 'sync']);
        $this->asks();
        $this->thanks();

        $caller = $this->thank();

        $this->assertSame(['failed', 'queue', Wait::NO_QUEUE], $this->ending($this->calledBy($caller)));
        $this->assertSame(['done', 'failed'], [$caller->status, $this->noteOf($caller)->port]);
        $this->assertSame(0, Wait::query()->count());
    }

    // Fails without: the id of the called run kept from the redactor when its caller stops waiting.
    public function test_a_closed_wait_names_the_called_run_where_steps_are_redacted(): void
    {
        config(['plexus.redact_steps' => true]);
        PlexusFacade::redactUsing(new class implements Redactor
        {
            public function redact(string $text): string
            {
                return '[host]';
            }
        });
        [$caller, $called] = $this->waitingForTheCalled();

        $this->plexus()->stop($caller, 'ada');

        $this->assertSame($called->getKey(), $this->waitOf($caller)->awaited());
        $this->assertSame('[host]', $this->waitOf($called)->shown);
    }

    // Fails without: an answer to a wait for a run refused, from PHP and by the dashboard's route.
    public function test_a_wait_for_a_run_cannot_be_answered(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('approvePlexus', fn (?Authenticatable $user) => true);
        $this->plexus()->actor(fn () => 'ada@example.com');
        [$caller] = $this->waitingForTheCalled();
        $wait = $this->waitOf($caller);

        $this->postJson("/plexus/api/waits/{$wait->getKey()}/answer", ['answer' => 'yes'])
            ->assertStatus(409)->assertJsonPath('message', Wait::NOT_A_PERSONS);

        $this->assertNull($wait->fresh()->answer);
        $this->expectExceptionMessage(Wait::NOT_A_PERSONS);
        $this->plexus()->answer($wait, true, 'ada');
    }

    // Fails without: an open wait for a run never late, whose time has passed from the start; one closed is late as any.
    public function test_an_open_wait_for_a_run_is_never_late(): void
    {
        [$caller, $called] = $this->waitingForTheCalled();
        $this->travel(1)->days();
        $this->assertNull(WaitResource::minutesLate($caller, $this->waitOf($caller)));

        $this->plexus()->stop($called, 'ada');
        $this->travel(6)->minutes();
        $this->assertSame(6, WaitResource::minutesLate($caller, $this->waitOf($caller)));
    }

    // Fails without: only the called run's own wait, a person's, mailed.
    public function test_no_mail_goes_out_for_a_wait_for_a_run(): void
    {
        Mail::fake();
        config(['plexus.waits.to' => 'editor@example.com']);

        $this->waitingForTheCalled();

        Mail::assertSent(WaitMail::class, 1);
    }

    // Fails without: a fault of the wake reported, the called run's job ending well and the next tick waking the caller.
    public function test_a_wake_that_faults_is_reported_and_ends_nothing_badly(): void
    {
        Exceptions::fake();
        [$caller, $called] = $this->waitingForTheCalled();
        $this->plexus()->answer($this->waitOf($called), true, 'ada');
        $this->handOverThrows();

        $this->assertSame('done', $this->takenOn($called)->status);

        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The queue is away.');
        $this->app->bind(WaitingRuns::class);
        $this->tick();
        $this->assertSame('done', $this->takenOn($caller)->status);
    }

    // Fails without: the caller woken though a listener of the called run's end throws.
    public function test_a_listener_that_throws_at_the_called_runs_end_leaves_the_caller_woken(): void
    {
        [$caller, $called] = $this->waitingForTheCalled();
        $this->plexus()->answer($this->waitOf($called), true, 'ada');
        Event::listen(RunEnded::class, fn () => throw new \RuntimeException('listener'));

        try {
            $this->takenOn($called);
            $this->fail('The listener did not throw.');
        } catch (\RuntimeException $thrown) {
            $this->assertSame('listener', $thrown->getMessage());
        }

        $this->assertSame('ended', $this->waitOf($caller)->answer);
    }

    // Fails without: a wait for a run in an evaluation failing its run, with no answer of the case taken for it.
    public function test_a_case_cannot_answer_a_wait_for_a_run(): void
    {
        $version = $this->waits();
        $this->app->make(Registry::class)->node(new class extends WaitingNode
        {
            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome(wait: WaitFor::run(1));
            }
        });

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'Hi', 'n' => 1.0], trigger: StartedBy::EVALUATION, answers: new CaseAnswers(['pause' => [['answer' => 'yes']]]));

        $this->assertSame(['failed', 'node', 'A case cannot answer a wait for a run.'], $this->ending($run));
    }

    // Fails without: the rule of a chat flow's nodes passing by the node that calls, though its type can wait.
    public function test_a_chat_flow_may_hold_the_node(): void
    {
        $this->customerNote();
        $graph = $this->thanks(trigger: 'trigger.chat')->graph;
        $graph['nodes'] = array_map(fn (array $node) => $node['id'] === 'broke' ? ['id' => 'broke', 'type' => 'approval', 'config' => ['question' => 'Send it?', 'show' => 'Dear Ann.']] : $node, $graph['nodes']);

        $this->assertSame(['broke' => [Graph::CHAT_CANNOT_WAIT]], Graph::check($graph, $this->app->make(Registry::class))['nodes']);
    }

    // Fails without: each run that ends waking the one above it.
    public function test_three_runs_deep_each_wakes_the_one_above(): void
    {
        $runs = $this->threeDeep();
        $this->plexus()->answer($this->waitOf($runs[2]), true, 'ada');

        foreach (array_reverse($runs) as $run) {
            $this->assertSame('done', $this->takenOn($run)->status);
        }
        $this->assertSame('Sent.', $this->calledBy($runs[0])->output['text']);
    }

    // Fails without: the sentence of a wait that a called run's end closed; a time's stays as it is.
    public function test_a_stop_after_the_called_run_ended_and_the_caller_was_taken_on_says_so(): void
    {
        $this->waits();

        foreach ([
            ['run', 'ended', 'The wait has already ended: the called run ended at 13 Dec 12:31.'],
            ['time', 'passed', 'The wait has already ended: passed at 13 Dec 12:31.'],
        ] as [$kind, $answer, $sentence]) {
            $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);
            $this->waitOf($run)->update(['kind' => $kind, 'answer' => $answer, 'answered_at' => now(), 'resumed_at' => now()]);

            try {
                $this->plexus()->stop($run, 'ada');
                $this->fail('The run was stopped.');
            } catch (WaitAnswered $late) {
                $this->assertSame([$sentence, $answer, null], [$late->getMessage(), $late->answer, $late->by]);
            }
        }
    }
}
