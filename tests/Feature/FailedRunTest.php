<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Mail\FailedRun;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\WithoutHaltsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** What a mail says of a failed run, read from what the package kept of it. */
class FailedRunTest extends TestCase
{
    use EndedRuns;
    use RefreshDatabase;
    use WithoutHaltsMigration;

    /** The facts of a run of which nothing is known. */
    private const array NOTHING = [
        'step' => null, 'item' => null, 'endedByStep' => false, 'again' => false,
        'wentOnFrom' => null, 'tried' => 1, 'canGoOn' => false,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.queue.connection' => 'database']);
    }

    /** What is said of the run, without how it was started. */
    private function facts(Run $run): array
    {
        return array_diff_key(get_object_vars(FailedRun::of($run->fresh())), ['startedBy' => true]);
    }

    private function endedAfterAStepTriedThreeTimes(): Run
    {
        $this->sendCanTryAgain();

        return $this->play($this->activated('ending', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'send', 'type' => 'does-send', 'config' => ['try_again' => 2, 'on_failure' => 'error']],
            ['id' => 'give_up', 'type' => 'fail'],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'send'],
            ['from' => 'send', 'port' => 'out', 'to' => 'give_up'],
            ['from' => 'send', 'port' => 'error', 'to' => 'give_up'],
        ]));
    }

    private function atTheLimitAfterAHandledFailure(): Run
    {
        config(['plexus.max_steps' => 2]);

        return $this->play($this->branching(['summarize', 'notify'], ['summarize']));
    }

    private function failsAtTheSameStepAsItWentOn(): Run
    {
        $run = $this->aStepFails();
        $this->work($this->sentOn($run));

        return $run;
    }

    private function failsAtALaterStepAsItWentOn(): Run
    {
        $played = 0;
        $run = $this->play($this->flow([
            'send' => function () use (&$played) {
                return ++$played === 1 ? throw new \RuntimeException('no') : new Outcome('out', []);
            },
            'publish' => self::fails(),
        ]));
        $this->work($this->sentOn($run));

        return $run;
    }

    private function failsAsItWentOnFromItsStart(): Run
    {
        $version = $this->flow(['send' => self::fails()]);
        $run = $this->aQueuedRun($version);
        $this->app->make(QueuedRuns::class)->play($run->getKey(), time() - 200_000, 270);
        $this->work($this->sentOn($run->fresh()));

        return $run;
    }

    /** Taken on where it takes its answer again, with no step left to do it in. */
    private function atTheLimitAsItWentOnFromAnAnswer(): Run
    {
        $run = $this->failsAfterItsAnswer()->fresh();
        $job = $this->sentOn($run);
        config(['plexus.max_steps' => 3]);
        $this->work($job);

        return $run;
    }

    private function stoppedAndSentBackThenFails(): Run
    {
        Queue::fake();

        return $this->sentBackThenFails($this->stopped());
    }

    private function failedThenStoppedAndSentBackThenFails(): Run
    {
        $this->waits();
        $played = 0;
        $this->app->make(Registry::class)->node(new ClosureNode('draft', function () use (&$played) {
            return ++$played === 1 ? throw new \RuntimeException('no') : new Outcome('out', []);
        }));
        $run = $this->plexus()->run('waits', ['text' => 'hi']);
        $this->work($this->sentOn($run));

        return $this->sentBackThenFails($this->plexus()->stop($run->fresh(), 'bob'));
    }

    /** Sends the stopped run back to its wait and answers it, and the step after the wait fails. */
    private function sentBackThenFails(Run $run): Run
    {
        $this->app->make(Registry::class)->node(new ClosureNode('publish', self::fails()));
        $this->app->make(HaltedRuns::class)->goOn($run->fresh(), 'bob');
        $wait = $this->waitOf($run);
        $this->plexus()->answer($wait, true, 'ada');
        $this->app->make(WaitingRuns::class)->resume($wait->getKey(), 270);

        return $run;
    }

    public static function failures(): array
    {
        $goesOn = [...self::NOTHING, 'canGoOn' => true];
        $again = [...$goesOn, 'again' => true];
        $ended = [...self::NOTHING, 'step' => 'give_up', 'endedByStep' => true];
        $brokeOff = [...self::NOTHING, 'again' => true];

        return [
            'a step that threw' => ['aStepFails', [...$goesOn, 'step' => 'send']],
            'a step tried three times' => ['failsThreeTimes', [...$goesOn, 'step' => 'send', 'tried' => 3]],
            'a step that threw as it took its answer' => ['failsAfterItsAnswer', [...$goesOn, 'step' => 'pause']],
            'a step that could not wait' => ['aRefusedWait', [...$goesOn, 'step' => 'pause']],
            'ended by a step' => ['endedWithNoFailedStep', $ended],
            'ended by a step after a failure its error branch took' => [
                'endedAfterAHandledFailure', [...$ended, 'canGoOn' => true],
            ],
            'ended by a step after three tries of another' => [
                'endedAfterAStepTriedThreeTimes', [...$ended, 'canGoOn' => true],
            ],
            'the limit of steps after a failure an error branch took' => [
                'atTheLimitAfterAHandledFailure', self::NOTHING,
            ],
            'closed as expired on the queue' => ['expiredAndClosed', $goesOn],
            'refused by a fence after an answer' => ['refusedAfterItsAnswer', $goesOn],
            'broken off by a fault of the runner' => ['aFaultAtAStep', self::NOTHING],
            'failed before states were kept' => ['failedBeforeStatesWereKept', self::NOTHING],
            'sent on, failed at the same step' => [
                'failsAtTheSameStepAsItWentOn', [...$again, 'step' => 'send', 'wentOnFrom' => 'send'],
            ],
            'sent on, failed at a later step' => [
                'failsAtALaterStepAsItWentOn', [...$again, 'step' => 'publish', 'wentOnFrom' => 'send'],
            ],
            'sent on from its start' => ['failsAsItWentOnFromItsStart', [...$again, 'step' => 'send']],
            'sent on, closed before it played' => ['expiredAsItWentOn', $again],
            'sent on, never taken by the queue' => ['goingOnNotHandedOver', $again],
            'sent on, given up by the queue' => ['abandonedBeforeItWentOn', $again],
            'sent on, broken off' => ['abandonedAsItWentOn', [...$brokeOff, 'wentOnFrom' => 'send']],
            'sent on, at the limit of steps' => [
                'atTheLimitAsItWentOnFromAnAnswer', [...$brokeOff, 'wentOnFrom' => 'pause'],
            ],
            'stopped, sent back, failed' => ['stoppedAndSentBackThenFails', [...$goesOn, 'step' => 'publish']],
            'failed, sent on, stopped, sent back, failed' => [
                'failedThenStoppedAndSentBackThenFails', [...$again, 'step' => 'publish'],
            ],
        ];
    }

    // Fails without: the fact each case is named for
    #[DataProvider('failures')]
    public function test_every_way_a_run_fails_says_what_a_mail_needs(string $failure, array $facts): void
    {
        $run = $this->{$failure}();

        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame($facts, $this->facts($run));
    }

    // Fails without: a host's own reason against queueing a run asked too
    public function test_a_run_cannot_go_on_where_the_host_queues_nothing(): void
    {
        $run = $this->aStepFails();
        $this->plexus()->unableToQueue(fn () => 'The workers are down.');

        $this->assertFalse(FailedRun::of($run)->canGoOn);
    }

    // Fails without: Halt::migrated() asked before the states are read
    public function test_nothing_is_known_before_the_migration_of_the_kept_states(): void
    {
        $this->withoutHaltsMigration(function () {
            $run = $this->aStepFails();

            $this->assertSame(self::NOTHING, $this->facts($run));
            $this->assertSame([$run->getKey() => null], FailedRun::steps(new EloquentCollection([$run])));
        });
    }

    // Fails without: a try of 1, and no step named for a run a step ended, where the row is gone
    public function test_a_run_whose_step_rows_are_gone_says_what_is_left(): void
    {
        $thrown = $this->failsThreeTimes();
        $ended = $this->endedAfterAHandledFailure();
        Step::query()->delete();

        $this->assertSame(['send', 1], [FailedRun::of($thrown)->step, FailedRun::of($thrown)->tried]);
        $this->assertSame([null, false], [FailedRun::of($ended)->step, FailedRun::of($ended)->endedByStep]);
    }

    // Fails without: the words of a kind of start, or of a run the application's code asked for
    public function test_it_says_what_started_the_run(): void
    {
        $version = $this->flow(['send' => self::fails()]);
        $version->activate();
        Queue::fake();
        $said = fn (string $by, ?string $caller = null): string => FailedRun::of(
            $this->app->make(QueuedRuns::class)->ask($version->flow->fresh(), [], $by, $caller),
        )->startedBy;

        $this->assertSame('a webhook', $said(StartedBy::WEBHOOK));
        $this->assertSame('an outside agent', $said(StartedBy::MCP));
        $this->assertSame("the application's code or the console", $said(StartedBy::MANUAL));

        // Fails without: the mail's own words for a draft's run from the editor.
        $this->assertSame('A draft run from the editor, by Ona', $said(StartedBy::DRAFT, 'editor:Ona'));
        $this->assertSame('A draft run from the editor', $said(StartedBy::DRAFT, 'editor'));
        $this->assertSame('Run now on the dashboard, by Ona', $said(StartedBy::MANUAL, 'dashboard:Ona'));
        $this->assertSame("the application's code or the console", $said(StartedBy::MANUAL, 'editor:12'));
    }

    // Fails without: the name of the flow whose run called this one
    public function test_a_called_run_names_the_flow_that_called_it(): void
    {
        $run = $this->calledAndTaken();
        $this->assertSame('a call from the flow Paid-order-thanks', FailedRun::of($run)->startedBy);

        Run::query()->whereKey($run->origin_run_id)->delete();

        $this->assertSame('subflow', FailedRun::of($run->fresh())->startedBy);
    }

    /** @return list<string> the statements $asks ran */
    private function statements(Closure $asks): array
    {
        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements) {
            $statements[] = $query->sql;
        });
        $asks();

        return $statements;
    }

    // Fails without: the states of all the runs read at once, and the rows of those a step ended
    public function test_the_steps_of_many_runs_are_read_in_two_queries(): void
    {
        $failed = $this->aStepFails();
        $ended = $this->endedAfterAHandledFailure();
        $runs = new EloquentCollection([
            $failed, $this->play($failed->version),
            $ended, $this->play($ended->version),
            $this->refusedAfterItsAnswer(),
        ]);
        $steps = [];

        $statements = $this->statements(function () use ($runs, &$steps) {
            $steps = FailedRun::steps($runs);
        });

        $this->assertSame(['send', 'send', 'give_up', 'give_up', null], array_values($steps));
        $this->assertSame($runs->modelKeys(), array_keys($steps));
        $this->assertCount(2, $statements);
        $this->assertCount(1, $this->statements(fn () => FailedRun::steps(new EloquentCollection([$failed]))));
    }
}
