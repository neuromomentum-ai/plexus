<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\GoOnRun;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\CannotGoOn;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\QueueOnAnotherDatabase;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** A failed run sent on: what the press writes, refuses and hands to the queue. */
class SendingOnTest extends TestCase
{
    use EndedRuns;
    use ListeningFlow;
    use QueueOnAnotherDatabase;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.queue.connection' => 'database']);
    }

    private function goOn(Run $run): Run|Refusal
    {
        return $this->app->make(HaltedRuns::class)->goOn($run, 'bob');
    }

    private function refusalOf(Run $run): ?string
    {
        try {
            $this->goOn($run);
        } catch (CannotGoOn $error) {
            return $error->reason;
        }

        return null;
    }

    /** A step's work that fails the first $times it is done. */
    private static function failsAtFirst(int $times = 1): Closure
    {
        $done = 0;

        return function () use (&$done, $times) {
            if ($done++ < $times) {
                throw new \RuntimeException('no');
            }

            return new Outcome('out', ['text' => 'sent']);
        };
    }

    /** Plays a queued run as its job does. */
    private function worked(Run $run): Run
    {
        $this->app->make(QueuedRuns::class)->play($run->getKey(), time(), 270);

        return $run->fresh();
    }

    /** Makes the queue's dispatcher throw $times times; the returned closure puts the real one back. */
    private function queueIsDown(int $times = 1): Closure
    {
        $real = $this->app->make(Dispatcher::class);
        $this->mock(Dispatcher::class)->shouldReceive('dispatch')->times($times)->andThrow(new \RuntimeException('no queue'));

        return fn () => $this->app->instance(Dispatcher::class, $real);
    }

    private function failedByProvider(): AgentResult
    {
        return new AgentResult('', null, [], 'error', new Usage('anthropic', 'm1', 1, 1));
    }

    /** A queued run of `decide` whose one call to the model failed, and succeeds from now on. */
    private function aFailedDecision(): Run
    {
        $this->decide();
        $this->fake($this->failedByProvider(), $this->answer('Hello.'));

        return $this->worked($this->queued());
    }

    /** Makes $other happen once between the next press's verdict and its write, where the fences are asked. */
    private function meanwhile(Closure $other): void
    {
        // The other press lands between this one's verdict and its write.
        $this->app->instance(Fences::class, new class($this->app->make(Registry::class), $this->app->make(Breaker::class), $other) extends Fences
        {
            public function __construct(Registry $registry, Breaker $breaker, private ?Closure $other)
            {
                parent::__construct($registry, $breaker);
            }

            public function admit($flow, $version, $thread, $caller, $tag, Closure $store): Refusal|Run
            {
                [$other, $this->other] = [$this->other, null];
                if ($other !== null) {
                    $other();
                }

                return parent::admit($flow, $version, $thread, $caller, $tag, $store);
            }
        });

    }

    private static function rows(): array
    {
        return array_map(
            fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all(),
            ['plexus_runs', 'plexus_steps', 'plexus_waits', 'plexus_halts'],
        );
    }

    // Fails without: HaltedRuns::goOn() writing the run as queued and handing a GoOnRun over
    public function test_a_failed_run_is_queued_again_and_plays_on(): void
    {
        $run = $this->worked($this->aQueuedRun($this->flow(['send' => self::failsAtFirst()])));
        $started = $run->getRawOriginal('started_at');
        $this->assertSame('failed', $run->status);

        $job = $this->sentOn($run);

        $queued = $run->fresh();
        $this->assertSame(['queued', null, null, null, null], [$queued->status, $queued->failure, $queued->error, $queued->output, $queued->finished_at]);
        $this->assertSame($started, $queued->getRawOriginal('started_at'));
        $this->assertNotNull($queued->resumed_at);
        Queue::assertPushed(GoOnRun::class, 1);
        $this->assertSame(['database', 270, 1], [$job->connection, $job->timeout, $job->turn]);
        $this->assertSame(['bob', 1], [Halt::sole()->by, Halt::sole()->turn]);

        $this->work($job);

        $this->assertSame('done', $run->fresh()->status);
        $this->assertNotNull(Halt::sole()->taken_at);
        $this->assertNull(Halt::sole()->context);
    }

    public static function neverBegan(): array
    {
        return [
            'expired and closed' => ['closedAsExpired'],
            'expired and still queued' => ['stillQueuedPastItsMinutes'],
            'not handed over' => ['neverHandedOver'],
            'abandoned on the queue' => ['abandonedOnTheQueue'],
            'a fault before the first step' => ['faultedBeforeItsFirstStep'],
        ];
    }

    private function closedAsExpired(Version $version): Run
    {
        $run = $this->stillQueuedPastItsMinutes($version);
        $run->expire();

        return $run;
    }

    private function stillQueuedPastItsMinutes(Version $version): Run
    {
        $run = $this->aQueuedRun($version);
        $this->travel(20)->minutes();

        return $run;
    }

    private function neverHandedOver(Version $version): Run
    {
        $version->flow->update(['active_version_id' => $version->getKey()]);
        $up = $this->queueIsDown();
        try {
            $this->app->make(QueuedRuns::class)->ask($version->flow->fresh(), ['text' => 'hi']);
        } catch (\RuntimeException) {
        }
        $up();

        return Run::sole();
    }

    private function abandonedOnTheQueue(Version $version): Run
    {
        $run = $this->aQueuedRun($version);
        (new RunQueued($run->getKey(), 270, time()))->failed(null);

        return $run->fresh();
    }

    private function faultedBeforeItsFirstStep(Version $version): Run
    {
        $graph = $version->getRawOriginal('graph');
        $run = $this->aQueuedRun($version);
        $this->unreadable($version);
        $run = $this->worked($run);
        DB::table('plexus_versions')->where('id', $version->getKey())->update(['graph' => $graph]);

        return $run;
    }

    // Fails without: a run with no step row sent on from its start, with a kept state made or set for it
    #[DataProvider('neverBegan')]
    public function test_a_run_that_never_began_plays_from_its_start(string $maker): void
    {
        $run = $this->{$maker}($this->flow(['send' => null]));
        $this->assertSame(0, Step::count());

        $job = $this->sentOn($run);

        $this->assertSame(['queued', 'start'], [$run->fresh()->status, Halt::latestOf($run)->place]);
        $this->work($job);
        $this->assertSame(['done', ['start', 'send']], [$run->fresh()->status, $run->steps()->pluck('node_id')->all()]);
    }

    // Fails without: the stale row closed as expired, and its event raised, before the job is on the queue
    public function test_a_run_still_queued_past_its_minutes_is_told_of_as_expired_first(): void
    {
        $run = $this->stillQueuedPastItsMinutes($this->flow(['send' => null]));
        Queue::fake();
        $told = [];
        Event::listen(RunEnded::class, function (RunEnded $event) use (&$told) {
            $told[] = [$event->run->failure, Queue::pushed(GoOnRun::class)->count()];
        });

        $this->goOn($run);

        $this->assertSame([['expired', 0]], $told);
        Queue::assertPushed(GoOnRun::class, 1);
        $this->assertSame('expired', Halt::sole()->failure);
    }

    public static function cannot(): array
    {
        return array_filter(self::endings(), fn (array $case) => $case[3] !== null);
    }

    // Fails without: the verdict asked before anything is written
    #[DataProvider('cannot')]
    public function test_a_run_that_cannot_go_on_is_not_changed_by_a_press(string $maker): void
    {
        $run = $this->{$maker}();
        Queue::fake();
        Event::fake([RunEnded::class]);
        $before = self::rows();

        $this->assertNotNull($this->refusalOf($run));

        $this->assertSame($before, self::rows());
        Queue::assertNothingPushed();
        Event::assertNotDispatched(RunEnded::class);
    }

    public static function fences(): array
    {
        return [
            'the rate' => ['rate', 'rate'],
            'the budget' => ['budget', 'budget'],
            'a flow that rests' => ['rest', 'resting'],
            'a model with no price' => ['noPrice', 'unpriced'],
            'what its chain spent' => ['chainSpent', 'chain_budget'],
        ];
    }

    private function rate(Run $run): void
    {
        $this->flow->update(['settings' => ['limits' => [['name' => 'each', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]]]);
        DB::table('plexus_runs')->where('id', $run->getKey())->update(['caller' => 'ann']);
        Run::create(['status' => 'done', 'caller' => 'ann'] + array_diff_key($this->queued()->getAttributes(), ['id' => 1, 'input' => 1]) + ['input' => []]);
    }

    private function budget(Run $run): void
    {
        $this->flow->update(['settings' => ['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]]);
        DB::table('plexus_steps')->where('run_id', $run->getKey())->update(['cost_usd' => 2.0]);
    }

    private function rest(): void
    {
        $this->mock(Breaker::class)->shouldReceive('resting')->andReturn(true);
        $this->app->forgetInstance(Fences::class);
    }

    private function noPrice(): void
    {
        $this->flow->update(['settings' => ['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]]);
        config(['plexus.prices' => []]);
    }

    private function chainSpent(Run $run): void
    {
        $this->flow->update(['settings' => ['chain_budget' => 0.5]]);
        DB::table('plexus_runs')->where('id', $run->getKey())->update(['chain_run_id' => $run->getKey(), 'cost_usd' => 2.0]);
    }

    // Fails without: Chain::again() and Fences::admit() asked before the write
    #[DataProvider('fences')]
    public function test_a_press_the_fences_refuse_changes_nothing(string $fence, string $reason): void
    {
        $run = $this->aFailedDecision();
        $this->{$fence}($run);
        Queue::fake();
        Event::fake([RunEnded::class]);
        $before = self::rows();

        $answer = $this->goOn($run->fresh());

        $this->assertSame($reason, $answer->reason ?? null);
        $this->assertSame($before, self::rows());
        Queue::assertNothingPushed();
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the expiry of a stale row made inside the write the fences guard
    public function test_a_refused_press_leaves_a_stale_queued_run_queued(): void
    {
        $run = $this->stillQueuedPastItsMinutes($this->flow(['send' => null]));
        $this->rest();
        $run->flow->update(['settings' => ['breaker' => ['failures' => 1, 'window_minutes' => 10, 'rest_minutes' => 10]]]);
        Event::fake([RunEnded::class]);
        $before = self::rows();

        $this->assertInstanceOf(Refusal::class, $this->goOn($run->fresh()));

        $this->assertSame($before, self::rows());
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: a kept state sent on once more, and a second ending's state sent on in its turn
    public function test_a_run_can_go_on_again_and_again(): void
    {
        $run = $this->worked($this->aQueuedRun($this->flow(['send' => self::failsAtFirst(2)])));

        $this->work($this->sentOn($run));
        $this->assertSame('failed', $run->fresh()->status);
        $this->work($this->sentOn($run->fresh()));

        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame([true, true], Halt::orderBy('id')->get()->map(fn (Halt $halt) => $halt->taken_at !== null)->all());
    }

    // Fails without: a second press told that the run is on its way
    public function test_a_second_press_is_told_the_run_already_goes_on(): void
    {
        $run = $this->aStepFails();
        $job = $this->sentOn($run);

        $this->assertSame(CannotGoOn::ALREADY, $this->refusalOf($run->fresh()));

        DB::table('plexus_runs')->where('id', $run->getKey())->update(['status' => 'running']);
        $this->assertSame(CannotGoOn::ALREADY, $this->refusalOf($run->fresh()));
        DB::table('plexus_runs')->where('id', $run->getKey())->update(['status' => 'done']);
        $this->assertSame(CannotGoOn::NOT_FAILED, $this->refusalOf($run->fresh()));
    }

    // Fails without: a press that another came before told that the run is on its way
    public function test_two_presses_at_once_make_one_going_on(): void
    {
        $run = $this->aStepFails();
        Queue::fake();
        $this->meanwhile(fn () => $this->goOn($run->fresh()));

        $this->assertSame(CannotGoOn::ALREADY, $this->refusalOf($run));

        Queue::assertPushed(GoOnRun::class, 1);
        $this->assertSame(1, Halt::sole()->turn);
    }

    // Fails without: the write made only over the state and turn read before the verdict
    public function test_a_press_overtaken_by_a_whole_going_on_writes_nothing(): void
    {
        $run = $this->aStepFails();
        Queue::fake();
        $this->meanwhile(function () use ($run) {
            $this->goOn($run->fresh());
            $this->work(Queue::pushed(GoOnRun::class)->sole());
        });

        $this->assertSame(CannotGoOn::ALREADY, $this->refusalOf($run));

        Queue::assertPushed(GoOnRun::class, 1);
        $this->assertSame([1, 0], Halt::orderBy('id')->pluck('turn')->all());
    }

    // Fails without: the caller's state held at the turn the verdict read, before the called run is written
    public function test_a_press_on_a_called_run_overtaken_by_its_callers_is_refused(): void
    {
        $called = $this->failedUnderAStoppedCaller();
        $caller = Run::findOrFail($called->origin_run_id);
        Queue::fake();
        $this->meanwhile(fn () => $this->goOn($caller));

        $this->assertSame(CannotGoOn::TAKEN, $this->refusalOf($called));

        Queue::assertNotPushed(GoOnRun::class);
        $this->assertSame(['failed', 'waiting'], [$called->fresh()->status, $caller->fresh()->status]);
        $this->assertSame([0, null], [Halt::latestOf($called)->turn, Halt::latestOf($called)->taken_at]);
    }

    /** What is said of a press on the run that $other gets ahead of as the press begins its transaction. */
    private function refusalOvertakenBy(Run $run, Closure $other): ?string
    {
        $overtaken = false;
        Event::listen(TransactionBeginning::class, function () use ($other, &$overtaken) {
            if (! $overtaken) {
                $overtaken = true;
                $other();
            }
        });

        return $this->refusalOf($run);
    }

    // Fails without: the caller's state held by a press that puts a called run back to wait, as by one that queues it
    public function test_a_press_on_a_stopped_called_run_whose_caller_went_on_first_is_refused(): void
    {
        $called = $this->stoppedWithItsCaller();
        $caller = Halt::latestOf(Run::findOrFail($called->origin_run_id));
        // The caller's press, which left this run out: it read what goes on with it before this run's stop was in.
        $alone = fn () => DB::table('plexus_halts')->where('id', $caller->getKey())->update(['turn' => $caller->turn + 1, 'taken_at' => now()]);

        $this->assertSame(CannotGoOn::TAKEN, $this->refusalOvertakenBy($called, $alone));
        $this->assertSame('failed', $called->fresh()->status);
    }

    // Fails without: the run's own state looked at where its caller's has moved on
    public function test_a_press_on_a_stopped_called_run_that_its_caller_took_along_says_it_already_goes_on(): void
    {
        $called = $this->stoppedWithItsCaller();
        $caller = Run::findOrFail($called->origin_run_id);

        $this->assertSame(CannotGoOn::ALREADY, $this->refusalOvertakenBy($called, fn () => $this->goOn($caller)));
    }

    // Fails without: the state itself compared besides its turn, which begins again with each ending
    public function test_a_press_on_a_called_run_that_went_on_and_was_stopped_again_says_it_already_goes_on(): void
    {
        $called = $this->stoppedWithItsCaller();
        $caller = Run::findOrFail($called->origin_run_id);
        $again = function () use ($caller, $called) {
            $this->goOn($caller);
            $this->app->make(WaitingRuns::class)->stop($called->fresh(), 'ada');
        };

        $this->assertSame(CannotGoOn::ALREADY, $this->refusalOvertakenBy($called, $again));
    }

    /** @return array<string, array{string, string}> the run's maker and the status a press that came first leaves */
    public static function takenMeanwhile(): array
    {
        return ['a failed run' => ['aStepFails', 'running'], 'a stopped run' => ['stopped', 'waiting']];
    }

    // Fails without: the run read again where its state was taken between the verdict's two reads
    #[DataProvider('takenMeanwhile')]
    public function test_a_press_that_meets_a_state_just_taken_is_told_the_run_already_goes_on(string $maker, string $status): void
    {
        $run = $this->{$maker}();
        $sent = false;
        Run::retrieved(function (Run $read) use ($run, $status, &$sent) {
            // The verdict's own read of the run is the one that asks whether its flow is there.
            if (! $sent && array_key_exists('flow_exists', $read->getAttributes())) {
                $sent = true;
                DB::table('plexus_runs')->where('id', $run->getKey())->update(['status' => $status]);
                DB::table('plexus_halts')->where('run_id', $run->getKey())->update(['taken_at' => now(), 'went_on_at' => now()]);
            }
        });

        $this->assertSame(CannotGoOn::ALREADY, $this->refusalOf($run));
    }

    // Fails without: a queued going on left to its job, which only a waiting run's stop may reach
    public function test_a_stop_that_comes_while_a_going_on_is_queued_changes_nothing(): void
    {
        $run = $this->aStepFails();
        $job = $this->sentOn($run);
        Event::fake([RunEnded::class]);
        $before = self::rows();

        try {
            $this->app->make(WaitingRuns::class)->stop($run->fresh(), 'ada');
            $this->fail('A queued run was stopped.');
        } catch (\InvalidArgumentException $error) {
            $this->assertSame(Wait::NOT_WAITING, $error->getMessage());
        }

        $this->assertSame($before, self::rows());
        Event::assertNotDispatched(RunEnded::class);
        $this->work($job);
        $this->assertSame(['failed', 'node'], [$run->fresh()->status, $run->fresh()->failure], 'It was played.');
        $this->assertNotNull(Halt::orderBy('id')->first()->taken_at);
    }

    // Fails without: WaitingRuns::ended() at the end of a going on, as at any ending of a queued run
    public function test_a_run_that_ends_after_going_on_is_told_of_again(): void
    {
        Queue::fake();
        $this->decide();
        $version = $this->version;
        $this->fake($this->failedByProvider(), $this->answer('Hello.'), $this->failedByProvider(), $this->answer('Hello.'));
        $after = $this->listeningToFlow('decide', ['failed', 'done']);
        $this->version = $version;
        config(['mail.default' => 'array', 'plexus.digest.to' => 'owner@example.com']);
        $told = [];
        Event::listen(RunEnded::class, function (RunEnded $event) use (&$told) {
            $told[$event->run->getKey()][] = $event->run->status;
        });

        $queued = $this->worked($this->app->make(QueuedRuns::class)->ask($version->flow->fresh(), ['text' => 'Hi']));
        $this->work($this->sentOn($queued));

        $this->assertSame(['failed', 'done'], $told[$queued->getKey()]);
        $this->assertSame(2, Run::where('flow_id', $after->getKey())->count(), 'The flow that listens starts at each ending.');

        $inRequest = $this->plexus()->run('decide', ['text' => 'Hi']);
        $this->assertArrayNotHasKey($inRequest->getKey(), $told);
        $this->work($this->sentOn($inRequest->fresh()));
        $this->assertSame(['done'], $told[$inRequest->getKey()]);

        $this->artisan('plexus:digest')->expectsOutput('Mailed 2 exchange(s) in 1 mail(s).')->assertExitCode(0);
    }

    // Fails without: the going on's own close where the queue does not take its job, which its clock does not stop
    public function test_a_job_that_cannot_be_handed_over_leaves_the_run_failed_with_its_state(): void
    {
        $run = $this->aStepFails();
        $context = Halt::sole()->context;
        Event::fake([RunEnded::class]);
        $up = $this->queueIsDown();

        try {
            $this->goOn($run);
            $this->fail('The hand-over did not throw.');
        } catch (\RuntimeException $error) {
            $this->assertSame('no queue', $error->getMessage());
        }

        $this->assertClosedUnhanded($run, Run::NOT_HANDED, $context);
        Event::assertDispatchedTimes(RunEnded::class, 1);
        $up();

        $this->jobsOn();
        config(['plexus.queue.connection' => 'elsewhere']);
        DB::connection('third')->beginTransaction();
        $this->goOn($run->fresh());
        DB::connection('third')->rollBack();

        $this->assertClosedUnhanded($run, Run::ROLLED_BACK, $context);
        Event::assertDispatchedTimes(RunEnded::class, 2);
        config(['plexus.queue.connection' => 'database']);
        $this->work($this->sentOn($run->fresh()));
        $this->assertSame(['failed', 'node'], [$run->fresh()->status, $run->fresh()->failure], 'It was played again, and its step fails as it did.');
    }

    private function assertClosedUnhanded(Run $run, string $sentence, ?array $context): void
    {
        $stored = $run->fresh();
        $halt = Halt::sole();
        $this->assertSame(['failed', 'queue', $sentence], [$stored->status, $stored->failure, $stored->error]);
        $this->assertSame([null, $context], [$halt->taken_at, $halt->context]);
    }

    // Fails without: a kept state or a step row looked for after the update, where the press read no state
    public function test_a_press_on_a_run_with_no_state_overtaken_by_a_whole_going_on_writes_nothing(): void
    {
        $run = $this->closedAsExpired($this->flow(['send' => self::fails()]));
        Queue::fake();
        $overtaken = false;
        // The other press, its job and the failed ending come between this one's last look and its update.
        DB::connection()->beforeExecuting(function (string $sql) use ($run, &$overtaken) {
            if (! $overtaken && str_starts_with($sql, 'update') && str_contains($sql, 'plexus_runs')) {
                $overtaken = true;
                $this->goOn($run->fresh());
                $this->work(Queue::pushed(GoOnRun::class)->sole());
            }
        });

        $this->assertSame(CannotGoOn::ALREADY, $this->refusalOf($run));

        $this->assertTrue($overtaken);
        Queue::assertPushed(GoOnRun::class, 1);
    }

    // Fails without: the run written only while resumed_at is what the press read of it
    public function test_a_press_on_a_run_whose_state_was_taken_overtaken_by_a_whole_going_on_writes_nothing(): void
    {
        $run = $this->closedAsExpired($this->flow(['send' => null]));
        // Sent on from its start once, by a job that broke off before the first step.
        $first = ['run_id' => $run->getKey(), 'flow_id' => $run->flow_id, 'place' => 'start', 'after_step' => 0, 'turn' => 1];
        Halt::create($first + ['taken_at' => now()]);
        DB::table('plexus_runs')->where('id', $run->getKey())->update(['resumed_at' => now()->subMinute()]);
        Queue::fake();
        $overtaken = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($run, $first, &$overtaken) {
            if (! $overtaken && str_starts_with($sql, 'update') && str_contains($sql, 'plexus_runs')) {
                $overtaken = true;
                DB::table('plexus_runs')->where('id', $run->getKey())->update(['resumed_at' => now()]);
                Halt::create($first);
            }
        });

        $this->assertSame(CannotGoOn::ALREADY, $this->refusalOf($run->fresh()));

        $this->assertTrue($overtaken);
        Queue::assertNothingPushed();
    }

    // Fails without: a state that came after the press looked for one, which it has not read
    public function test_a_press_that_meets_a_state_it_has_not_read_writes_nothing(): void
    {
        $run = $this->closedAsExpired($this->flow(['send' => null]));
        Queue::fake();
        $came = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($run, &$came) {
            if (! $came && preg_match('/from .plexus_halts. where .run_id. in /', $sql) === 1) {
                $came = true;
                Halt::create(['run_id' => $run->getKey(), 'flow_id' => $run->flow_id, 'place' => 'start', 'after_step' => 0]);
            }
        });

        $this->assertSame(CannotGoOn::ALREADY, $this->refusalOf($run));

        $this->assertSame([true, 1], [$came, Halt::count()]);
    }

    // Fails without: the state held by a write before anything is read, in the press and in the job
    public function test_the_press_and_the_job_begin_their_transactions_with_a_write(): void
    {
        $run = $this->aStepFails();
        $first = $this->firstStatements();

        $job = $this->sentOn($run);
        $this->assertStringStartsWith('update', $first());
        $this->work($job);
        $this->assertStringStartsWith('update', $first());
    }

    /** Listens for the transactions begun; the returned closure gives the first statement since its last call's. */
    private function firstStatements(): Closure
    {
        $begun = false;
        $first = null;
        Event::listen(TransactionBeginning::class, function () use (&$begun) {
            $begun = true;
        });
        DB::listen(function (QueryExecuted $query) use (&$begun, &$first) {
            $first ??= $begun ? $query->sql : null;
        });

        return function () use (&$begun, &$first): string {
            [$sql, $begun, $first] = [(string) $first, false, null];

            return $sql;
        };
    }

    // Fails without: the ending read again where the tick closed the stale row before the press could
    public function test_a_stale_run_the_tick_closed_first_keeps_its_ending_in_the_new_state(): void
    {
        $run = $this->stillQueuedPastItsMinutes($this->flow(['send' => null]));
        Queue::fake();
        $this->meanwhile(fn () => $run->fresh()->expire());

        $this->goOn($run);

        $this->assertSame('expired', Halt::sole()->failure);
        $this->assertNotNull(Halt::sole()->halted_at);
    }

    // A pin. Fails without: the press's writes made in the caller's transaction, which takes them back with it
    public function test_a_press_inside_a_transaction_that_rolls_back_changes_nothing(): void
    {
        $run = $this->aStepFails();
        Queue::fake();
        $before = self::rows();

        try {
            DB::transaction(function () use ($run) {
                $this->assertSame('queued', $this->goOn($run)->status);
                throw new \RuntimeException('rolled back');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame($before, self::rows());
    }

    // A pin. Fails without: the hand-over that waits for the commit where the queue connection says to
    public function test_a_press_inside_a_transaction_hands_over_at_the_commit_on_a_queue_that_waits_for_it(): void
    {
        $run = $this->aStepFails();
        Queue::fake();
        config(['queue.connections.late' => self::databaseQueue(), 'plexus.queue.connection' => 'late']);

        DB::transaction(function () use ($run) {
            $this->goOn($run);
            Queue::assertNothingPushed();
        });

        Queue::assertPushed(GoOnRun::class, 1);
        $this->assertSame('queued', $run->fresh()->status);
    }
}
