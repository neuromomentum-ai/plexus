<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\GoOnRun;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\CannotGoOn;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The job of one going on: what it plays, what it closes instead, and what it leaves alone. */
class GoOnRunJobTest extends TestCase
{
    use EndedRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.queue.connection' => 'database']);
    }

    private function row(Run $run): array
    {
        return (array) DB::table('plexus_runs')->find($run->getKey());
    }

    // Fails without: the state's row looked for at the job's own turn
    public function test_a_job_of_an_earlier_turn_does_nothing(): void
    {
        $run = $this->aStepFails();
        $first = $this->sentOn($run);
        $first->failed(null);
        $this->sentOn($run->fresh());
        Event::fake([RunEnded::class]);
        $before = $this->row($run);

        $this->work($first);
        $first->failed(null);

        $this->assertSame($before, $this->row($run));
        $this->assertNull(Halt::sole()->taken_at);
        Event::assertNotDispatched(RunEnded::class);
    }

    public static function notTaken(): array
    {
        return [
            'the budget' => ['budget', 'budget', 'The fences refused the run as it went on (budget).'],
            'a flow that rests' => ['rest', 'resting', 'The fences refused the run as it went on (resting).'],
            'its minutes on the queue' => ['late', 'expired', 'The run waited on the queue for more than 15 minutes and did not go on.'],
            'its minutes by the job\'s own clock' => ['askedLongAgo', 'expired', 'The run waited on the queue for more than 15 minutes and did not go on.'],
        ];
    }

    private function budget(Run $run): void
    {
        $run->flow->update(['settings' => ['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]]);
        $run->steps()->where('node_id', 'start')->update(['cost_usd' => 2.0]);
    }

    private function rest(Run $run): void
    {
        $run->flow->update(['settings' => ['breaker' => ['failures' => 1, 'window_minutes' => 10, 'rest_minutes' => 10]]]);
        $this->mock(Breaker::class)->shouldReceive('resting')->andReturn(true);
        $this->app->forgetInstance(Fences::class);
    }

    private function late(): void
    {
        $this->travel(20)->minutes();
    }

    private function askedLongAgo(Run $run, GoOnRun $job): void
    {
        $job->asked = time() - 3600;
    }

    // Fails without: the fences and the minutes asked again before the run is taken
    #[DataProvider('notTaken')]
    public function test_a_going_on_refused_or_expired_before_it_is_taken_keeps_the_state(string $case, string $failure, string $error): void
    {
        $run = $this->aStepFails();
        $job = $this->sentOn($run);
        $this->{$case}($run, $job);
        Event::fake([RunEnded::class]);

        $this->work($job);

        $stored = $run->fresh();
        $this->assertSame(['failed', $failure, $error], [$stored->status, $stored->failure, $stored->error]);
        $this->assertNull(Halt::sole()->taken_at);
        $this->assertNotNull(Halt::sole()->context);
        $this->assertSame(2, Step::count());
        Event::assertDispatchedTimes(RunEnded::class, 1);
        $this->travelBack();
        $this->forgetMock(Breaker::class);
        $this->app->forgetInstance(Fences::class);
        $run->flow->update(['settings' => []]);
        $this->sentOn($stored);
        $this->assertSame('queued', $run->fresh()->status);
    }

    // Fails without: the conversation's later turns looked for before the run is taken
    public function test_a_later_turn_begun_after_the_press_keeps_the_old_one_from_going_on(): void
    {
        $this->decide();
        $failed = new AgentResult('', null, [], 'error', new Usage('anthropic', 'm1', 1, 1));
        $this->fake($failed, $this->answer('Hello.'), $failed);
        $thread = $this->plexus()->thread('decide', 'room');
        $turn = fn () => $this->app->make(Interpreter::class)->begin($this->version, ['text' => 'hi'], $thread, StartedBy::CHAT);
        $play = fn (Run $run) => tap($run, fn (Run $run) => $this->app->make(Interpreter::class)->play($run, thread: $thread));

        $old = $play($turn())->fresh();
        $job = $this->sentOn($old);
        $play($turn());
        $play($turn());
        [$steps, $messages] = [Step::count(), Message::count()];

        $this->work($job);

        $stored = $old->fresh();
        $this->assertSame(['failed', $old->failure, 'This run is a turn of a conversation that has later turns, so it cannot go on.'], [$stored->status, $stored->failure, $stored->error]);
        $this->assertSame([$steps, $messages], [Step::count(), Message::count()]);
    }

    // Fails without: failed() closing the run its own going on had taken
    public function test_a_going_on_that_broke_off_cannot_go_on(): void
    {
        $run = $this->abandonedAsItWentOn();

        $this->assertSame(['failed', Run::ABANDONED], [$run->status, $run->error]);
        $verdict = $this->app->make(HaltedRuns::class)->verdicts(Run::whereKey($run->getKey())->get())[$run->getKey()];
        $this->assertSame(CannotGoOn::BROKE_OFF, $verdict['why']?->reason);
    }

    // Fails without: a job finding nothing once its state is no longer the run's latest
    public function test_a_late_failure_of_the_first_going_on_leaves_the_second_alone(): void
    {
        $first = $seen = null;
        $done = 0;
        $run = $this->play($this->flow(['send' => function () use (&$done, &$first, &$seen) {
            if (++$done === 3) {
                $first->failed(null);
                $seen = Run::sole()->status;

                return new Outcome('out', []);
            }

            throw new \RuntimeException('no');
        }]));
        $first = $this->sentOn($run);
        $this->work($first);
        $second = $this->sentOn($run->fresh());
        $queued = $this->row($run);

        $first->failed(null);
        $this->assertSame($queued, $this->row($run));
        $this->work($second);

        $this->assertSame(['running', 'done'], [$seen, $run->fresh()->status]);
    }

    // Fails without: failed() leaving a run that waited since its state was taken
    public function test_a_late_failure_of_the_job_leaves_a_run_that_waited_since(): void
    {
        $done = 0;
        $run = $this->play($this->branching(['notify', 'hold'], later: function () use (&$done) {
            if ($done++ === 0) {
                throw new \RuntimeException('no');
            }

            return new Outcome('out', []);
        }));
        $job = $this->sentOn($run);
        $this->work($job);
        $this->assertSame('waiting', $run->fresh()->status);
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait);
        $this->claimedByHand($wait);
        $before = $this->row($run);

        $job->failed(null);

        $this->assertSame($before, $this->row($run));
    }

    // Fails without: a job whose state went with its run finding nothing
    public function test_a_run_pruned_before_its_job_leaves_nothing_to_do(): void
    {
        $run = $this->aStepFails();
        $job = $this->sentOn($run);
        Run::whereKey($run->getKey())->delete();
        Event::fake([RunEnded::class]);

        $this->work($job);
        $job->failed(null);

        $this->assertSame([0, 0], [Run::count(), Halt::count()]);
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the deadline taken as the job takes the run, not one kept from its first play
    public function test_a_going_on_has_a_fresh_deadline(): void
    {
        $left = [];
        $run = $this->play($this->flow(['send' => function ($config, $context) use (&$left) {
            $left[] = $context->deadline === null ? null : $context->deadline - microtime(true);
            if (count($left) === 1) {
                throw new \RuntimeException('no');
            }

            return new Outcome('out', []);
        }]), microtime(true) + 5);
        $job = $this->sentOn($run);

        $this->travel(10)->minutes();
        $this->work($job);

        $this->assertEqualsWithDelta(240, $left[1], 5);
    }

    // Fails without: the fences asked before the taking's transaction
    public function test_the_fences_are_asked_outside_the_takings_transaction(): void
    {
        $run = $this->aStepFails();
        $job = $this->sentOn($run);
        $outside = DB::transactionLevel();
        $levels = [];
        $this->asked(function () use (&$levels) {
            $levels[] = DB::transactionLevel();
        });

        $this->work($job);

        $this->assertSame([$outside], $levels);
    }

    // Fails without: the turn asked again under the lock, after the fences
    public function test_a_job_overtaken_while_its_fences_were_asked_takes_nothing(): void
    {
        $run = $this->aStepFails();
        $job = $this->sentOn($run);
        $this->asked(function () use ($run, $job) {
            $job->failed(null);
            $this->sentOn($run->fresh());
        });

        $this->work($job);

        $this->assertSame(['queued', null], [$run->fresh()->status, Halt::sole()->taken_at]);
    }

    // Fails without: the ending written only while resumed_at is what this play holds
    public function test_an_older_going_on_from_the_start_writes_no_ending_over_a_newer_one(): void
    {
        $run = $this->aQueuedRun($this->flow(['send' => function () use (&$run) {
            // Sent on again while this play was before its first step.
            DB::table('plexus_runs')->where('id', $run->getKey())->update(['resumed_at' => now()->addMinute()]);

            return new Outcome('out', ['text' => 'sent']);
        }]));
        $this->travel(20)->minutes();
        $run->expire();
        $this->travelBack();
        $job = $this->sentOn($run->fresh());

        $this->work($job);

        $this->assertSame(['running', null], [$run->fresh()->status, $run->fresh()->finished_at]);
    }

    // Fails without: the fences asked under the lock where there was nothing to ask them of before it
    public function test_a_job_that_could_ask_no_fence_ahead_asks_them_at_the_taking(): void
    {
        $run = $this->aStepFails();
        $job = $this->sentOn($run);
        $this->budget($run);
        // As a job that comes before the press's transaction commits reads the run: not yet queued.
        DB::table('plexus_runs')->where('id', $run->getKey())->update(['status' => 'failed']);
        $committed = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($run, &$committed) {
            if (! $committed && preg_match('/^update .plexus_halts. set .turn./', $sql) === 1) {
                $committed = true;
                DB::table('plexus_runs')->where('id', $run->getKey())->update(['status' => 'queued']);
            }
        });

        $this->work($job);

        $this->assertSame([true, 'failed', 'budget'], [$committed, $run->fresh()->status, $run->fresh()->failure]);
    }

    /** Makes $then happen once as the fences are next asked again. */
    private function asked(Closure $then): void
    {
        $this->app->instance(Fences::class, new class($this->app->make(Registry::class), $this->app->make(Breaker::class), $then) extends Fences
        {
            public function __construct(Registry $registry, Breaker $breaker, private ?Closure $then)
            {
                parent::__construct($registry, $breaker);
            }

            public function again($flow, $version): ?Refusal
            {
                [$then, $this->then] = [$this->then, null];
                if ($then !== null) {
                    $then();
                }

                return parent::again($flow, $version);
            }
        });
    }
}
