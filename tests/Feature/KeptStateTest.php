<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Answer;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\FailedFlows;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** A run that ends failed or is stopped leaves a row in plexus_halts: where it can go on from, and with what. */
class KeptStateTest extends TestCase
{
    use CallingFlow;
    use FailedFlows;
    use RefreshDatabase;
    use WaitingFlow;

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    /** A run of the flow `waits`, waiting at `pause`. */
    private function waiting(array $settings = [], array $pause = []): Run
    {
        $this->waits($settings, $pause);

        return $this->plexus()->run('waits', ['text' => 'hi']);
    }

    private function assertIsTheAnswersState(Run $run, Halt $halt, array $snapshot): void
    {
        $wait = $this->waitOf($run);
        $this->assertSame(['answer', 'pause', 3, 3, $wait->getKey()], [$halt->place, $halt->node_id, $halt->from_step, $halt->after_step, $halt->wait_id]);
        $this->assertEqualsCanonicalizing([...array_keys($snapshot), 'failed_steps'], array_keys($halt->context));
        $this->assertEquals($snapshot['data'], $halt->context['data']);
        $this->assertNull($wait->context);
    }

    public static function waitsToStop(): array
    {
        return ['a person' => [[], 3600], 'a time' => [['kind' => 'time'], null], 'a called run' => [null, null]];
    }

    // Fails without: the row stop() writes, with what the wait held
    #[DataProvider('waitsToStop')]
    public function test_a_stopped_run_keeps_what_its_wait_held(?array $pause, ?int $limit)
    {
        $this->freezeSecond();
        if ($pause === null) {
            config(['plexus.queue.connection' => 'database']);
            $this->asks();
            $this->thanks();
            $run = $this->thank();
        } else {
            $run = $this->waiting(pause: $pause);
        }
        $wait = $this->waitOf($run);

        $this->plexus()->stop($run, 'bob');

        $halt = Halt::query()->where('run_id', $run->getKey())->sole();
        $this->assertSame(
            ['stopped', 'wait', $wait->node_id, $wait->step, $wait->step, $wait->getKey(), $limit, $wait->shown],
            [$halt->failure, $halt->place, $halt->node_id, $halt->from_step, $halt->after_step, $halt->wait_id, $halt->limit_seconds, $halt->shown],
        );
        $this->assertEquals($wait->context, $halt->context);
        $this->assertNull($wait->fresh()->context);
    }

    // Fails without: the seconds of the limit bounded by what the column holds on every database
    public function test_a_limit_longer_than_the_column_holds_is_kept_as_the_longest_it_does()
    {
        if (DB::connection() instanceof MySqlConnection) {
            $this->markTestSkipped('A timestamp of MariaDB and MySQL ends in 2038, before such a limit.');
        }
        $run = $this->waiting(pause: ['minutes' => 40_000_000]);

        $this->plexus()->stop($run, 'bob');

        $this->assertSame(2_147_483_647, Halt::sole()->limit_seconds);
    }

    // Fails without: the row written where the stop holds the wait by a lock, its answer given and not taken on
    public function test_a_stop_after_an_answer_keeps_it_too()
    {
        $run = $this->waiting();
        $this->answeredByHand($this->waitOf($run));

        $this->plexus()->stop($run, 'bob');

        $this->assertSame(['wait', $this->waitOf($run)->getKey()], [Halt::sole()->place, Halt::sole()->wait_id]);
    }

    // Fails without: the row written inside the stop's transaction, a failed write thrown
    public function test_a_stop_whose_state_cannot_be_kept_stops_nothing()
    {
        $run = $this->waiting();
        Halt::creating(fn () => throw new \RuntimeException('the write failed'));

        try {
            $this->plexus()->stop($run, 'bob');
            $this->fail('The stop went through.');
        } catch (\RuntimeException $thrown) {
            $this->assertSame('the write failed', $thrown->getMessage());
        }

        $this->assertSame(['waiting', 'waiting'], [$run->status, $run->fresh()->status]);
        $wait = $this->waitOf($run);
        $this->assertSame([null, true], [$wait->answer, $wait->context !== null]);
        $this->assertNull($run->steps()->where('node_id', 'pause')->sole()->finished_at);
    }

    // Fails without: the values taken out of the fault of a write that failed, before it leaves stop()
    public function test_a_failed_write_of_a_stops_state_names_no_value()
    {
        $run = $this->waiting(pause: ['shown' => 'Write to jonas@example.com']);
        Halt::creating(fn (Halt $halt) => $halt->no_such_column = 1);

        try {
            $this->plexus()->stop($run, 'bob');
            $this->fail('The stop went through.');
        } catch (\RuntimeException $thrown) {
            $this->assertStringNotContainsString('jonas@example.com', (string) $thrown);
        }
    }

    // Fails without: the deadlock's words and code let out as an exception that carries nothing of the write
    public function test_a_deadlock_as_a_stops_state_is_written_reaches_the_caller_in_the_drivers_words()
    {
        $run = $this->waiting(pause: ['shown' => 'Write to jonas@example.com']);
        $driver = new class('Deadlock found when trying to get lock') extends \PDOException
        {
            public function __construct(string $message)
            {
                parent::__construct($message);
                $this->code = '40001';
            }
        };
        Halt::creating(fn () => throw new QueryException('testing', 'insert into plexus_halts values (?)', ['jonas@example.com'], $driver));

        try {
            $this->plexus()->stop($run, 'bob');
            $this->fail('The stop went through.');
        } catch (\PDOException $thrown) {
            $this->assertNotSame($driver, $thrown);
            $this->assertSame([$driver->getMessage(), '40001', null], [$thrown->getMessage(), $thrown->getCode(), $thrown->getPrevious()]);
            // The driver's fault keeps the statement's values in the arguments of its own trace.
            $this->assertNotContains($driver, array_merge(...array_map(fn (array $frame) => array_values($frame['args'] ?? []), $thrown->getTrace())));
        }
    }

    // Fails without: the driver's fault asked, and not the statement's, whose words hold the bound values
    public function test_a_shown_text_with_the_words_of_a_deadlock_makes_no_fault_one()
    {
        $run = $this->waiting(pause: ['shown' => 'database is locked']);
        Halt::creating(fn () => throw new QueryException('testing', 'insert into plexus_halts values (?)', ['database is locked'], new \PDOException('invalid input')));

        try {
            $this->plexus()->stop($run, 'bob');
            $this->fail('The stop went through.');
        } catch (\RuntimeException $thrown) {
            $this->assertNotInstanceOf(\PDOException::class, $thrown);
        }
    }

    // Fails without: the kept text stored as the wait held it, which no Redactor touches
    public function test_the_shown_text_is_kept_whole_and_the_waits_is_masked()
    {
        config(['plexus.redact_steps' => true]);
        $run = $this->waiting(pause: ['shown' => 'Write to jonas@example.com']);

        $this->plexus()->stop($run, 'bob');

        $this->assertSame('Write to jonas@example.com', Halt::sole()->shown);
        $this->assertStringNotContainsString('jonas@example.com', $this->waitOf($run)->shown);
    }

    // Fails without: the state at the failure of resume(), and the costs of the ending in place of the snapshot's
    public function test_a_failure_after_an_answer_keeps_the_answers_wait()
    {
        $run = $this->waiting();
        $snapshot = $this->waitOf($run)->context;
        $this->refusesItsAnswer();

        $this->takenOn($run);

        $halt = Halt::sole();
        $this->assertIsTheAnswersState($run, $halt, $snapshot);
        $this->assertSame(['provider', 0], [$halt->failure, $halt->context['failed_steps']]);
        $this->assertEqualsWithDelta(0.1, array_sum($halt->context['costs']), 1e-9);
        $this->assertEqualsWithDelta((float) $run->fresh()->cost_usd, array_sum($halt->context['costs']), 1e-9);
    }

    // Fails without: the row written where a fence refuses the run as it goes on
    public function test_a_run_refused_after_an_answer_keeps_it()
    {
        $run = $this->waiting(['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]);
        $snapshot = $this->waitOf($run)->context;
        // What a step spent, written by hand: the day's budget is reached while the run waits.
        $run->steps()->where('node_id', 'draft')->update(['cost_usd' => 2.0]);

        $this->takenOn($run);

        $halt = Halt::sole();
        $this->assertIsTheAnswersState($run, $halt, $snapshot);
        $this->assertSame('budget', $halt->failure);
    }

    public static function resumesNotMade(): array
    {
        return [
            'a damaged wait' => ['damaged', 'none'],
            'a type that no longer waits' => ['no wait', 'answer'],
            'a type that waits again' => ['waits again', 'answer'],
        ];
    }

    // Fails without: no state for a damaged wait, and the answer's for a type that no longer waits or waits again
    #[DataProvider('resumesNotMade')]
    public function test_a_resume_that_could_not_be_made_says_what_it_keeps(string $how, string $place)
    {
        $run = $this->waiting();
        match ($how) {
            'damaged' => $this->waitOf($run)->update(['context' => null]),
            'no wait' => $this->app->make(Registry::class)->node(new ClosureNode('pause', fn () => new Outcome('yes', []), ['yes', 'no', 'none', 'passed'], ['no'])),
            'waits again' => $this->app->make(Registry::class)->node(new class extends WaitingNode
            {
                public function resume(array $config, RunContext $context, Answer $answer): Outcome
                {
                    return $this->run($config, $context);
                }
            }),
        };

        $this->takenOn($run);

        $this->assertSame(['failed', $place, 3], [$run->fresh()->status, Halt::sole()->place, Halt::sole()->after_step]);
    }

    // Fails without: the state of the handled failure held until the step of the type fail ends the run
    public function test_a_run_ended_on_purpose_keeps_the_step_that_failed()
    {
        $run = $this->play($this->branching(['fetch', 'summarize', 'notify', 'give_up'], ['summarize']));

        $halt = Halt::sole();
        $this->assertSame(
            ['ended', 'step', 'summarize', 3, 5, null],
            [$halt->failure, $halt->place, $halt->node_id, $halt->from_step, $halt->after_step, $halt->wait_id],
        );
        $this->assertSame(['start', 'fetch'], array_column($halt->context['route'], 'node'));
        $this->assertSame([0, $run->duration_ms, 'fetch'], [$halt->context['failed_steps'], $halt->context['played_ms'], $halt->context['data']['last']['text']]);
        $this->assertSame([], array_intersect(['place', 'node_id', 'from_step', 'wait_id'], array_keys($halt->context)));
    }

    // Fails without: the later state replacing the held one, which goes along with its own step, row, place and wait
    public function test_the_last_of_two_handled_failures_is_the_one_kept()
    {
        $run = $this->play($this->branching(['hold', 'notify', 'give_up'], ['hold', 'notify']));
        $wait = $this->waitOf($run);
        $this->goOnAnswered($run);

        $halt = Halt::sole();
        $this->assertSame(['notify', 3, 'step', null, 1], [$halt->node_id, $halt->from_step, $halt->place, $halt->wait_id, $halt->context['failed_steps']]);
        $first = $halt->context['handled'];
        $this->assertSame(['hold', 2, 'answer', $wait->getKey(), 0], [$first['node_id'], $first['from_step'], $first['place'], $first['wait_id'], $first['failed_steps']]);
    }

    // Fails without: the key `handled` in the wait's snapshot, and the held state taken from it as the run goes on
    public function test_the_state_of_a_handled_failure_outlives_a_wait()
    {
        $run = $this->play($this->branching(['summarize', 'hold', 'give_up'], ['summarize']));
        $this->assertSame('summarize', $this->waitOf($run)->context['handled']['node_id']);

        $this->goOnAnswered($run);

        $halt = Halt::sole();
        $this->assertSame(['ended', 'step', 'summarize', 2, 4], [$halt->failure, $halt->place, $halt->node_id, $halt->from_step, $halt->after_step]);
    }

    /** How many levels of arrays the value holds. */
    private static function depth(mixed $value): int
    {
        return is_array($value) ? 1 + max([0, ...array_values(array_map(self::depth(...), $value))]) : 0;
    }

    // Fails without: the earlier states side by side, each as what differs (MariaDB takes JSON of 32 levels at most)
    public function test_a_run_with_many_handled_failures_waits_and_its_state_grows_by_as_much_for_each()
    {
        $depths = $sizes = [];
        foreach ([10, 20, 30] as $count) {
            $ids = array_map(fn (int $i) => 's'.($i + 9), range(1, $count));
            $run = $this->play($this->branching([...$ids, 'hold', 'give_up'], $ids));
            $this->assertSame(['waiting', $count], [$run->fresh()->status, $run->fresh()->failedSteps()]);
            $context = $this->waitOf($run)->context;
            $depths[] = self::depth($context);
            $sizes[] = strlen(json_encode($context));
            Flow::query()->where('slug', 'branching')->update(['slug' => "branching-{$count}"]);
        }

        $this->assertCount(1, array_unique($depths));
        $this->assertLessThan(1.1 * ($sizes[1] - $sizes[0]), $sizes[2] - $sizes[1]);
    }

    // Fails without: the row with no state that names the step which ended the run
    public function test_a_run_ended_on_purpose_with_no_failed_step_keeps_no_state()
    {
        $this->play($this->branching(['notify', 'give_up']));

        $halt = Halt::sole();
        $this->assertSame(['ended', 'none', 'give_up', null, 3, null], [$halt->failure, $halt->place, $halt->node_id, $halt->from_step, $halt->after_step, $halt->context]);
    }

    // Fails without: a failed step's own state written over the held one, with the held one as its key `handled`
    public function test_a_later_failure_in_the_branch_keeps_the_later_step()
    {
        $this->play($this->branching(['summarize', 'notify', 'give_up'], ['summarize'], self::fails()));

        $halt = Halt::sole();
        $this->assertSame(['notify', 3, 1], [$halt->node_id, $halt->from_step, $halt->context['failed_steps']]);
        $this->assertSame(['summarize', 2], [$halt->context['handled']['node_id'], $halt->context['handled']['from_step']]);
    }

    // Fails without: the graph asked whether it has a step of the type fail before a state is held
    public function test_a_flow_with_no_step_that_ends_it_keeps_no_second_state_in_its_wait()
    {
        $run = $this->play($this->branching(['summarize', 'hold'], ['summarize']));

        $this->assertArrayNotHasKey('handled', $this->waitOf($run)->context);
    }

    // Fails without: the row a failed step leaves, with the context as it was before that step
    public function test_a_step_that_fails_leaves_the_state_from_before_it()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $run = $this->play($this->flow(['draft' => ClosureNode::spends(), 'send' => function ($config, $context) {
            $context->set('kept.value', 1);

            throw new AgentFailed('no', new Usage('anthropic', 'm1', 100_000));
        }]));

        $halt = Halt::sole();
        $this->assertSame(
            [$run->getKey(), $run->flow_id, 'provider', 'step', 'send', 3, 3, null],
            [$halt->run_id, $halt->flow_id, $halt->failure, $halt->place, $halt->node_id, $halt->from_step, $halt->after_step, $halt->taken_at],
        );
        $this->assertNotNull($halt->halted_at);
        $this->assertEqualsCanonicalizing(['data', 'route', 'costs', 'played_ms', 'failed_steps'], array_keys($halt->context));
        $this->assertSame([false, 'Done.'], [array_key_exists('kept', $halt->context['data']), $halt->context['data']['last']['text']]);
        // The failed step's call was billed: it is among them.
        $this->assertSame([0.1, 0.1], $halt->context['costs']);
        $this->assertSame(['start', 'draft'], array_column($halt->context['route'], 'node'));
        $this->assertSame([$run->duration_ms, 0], [$halt->context['played_ms'], $halt->context['failed_steps']]);
    }

    // Fails without: the state built from the row of the last try
    public function test_the_last_of_several_tries_is_the_step_the_state_names()
    {
        $version = $this->flow(['send' => [null, ['try_again' => 1]]]);
        $this->app->make(Registry::class)->node(new class('does-send', self::fails()) extends ClosureNode
        {
            public function canTryAgain(): bool
            {
                return true;
            }
        });

        $this->play($version);

        $halt = Halt::sole();
        $this->assertSame([3, 3], [$halt->from_step, $halt->after_step]);
    }

    public static function limits(): array
    {
        return ['steps' => [2, null], 'time' => [50, 2.0]];
    }

    // Fails without: the state written at the two checks before a step
    #[DataProvider('limits')]
    public function test_a_limit_leaves_the_next_step(int $maxSteps, ?float $seconds)
    {
        config(['plexus.max_steps' => $maxSteps]);
        $version = $this->flow(['draft' => function ($config, $context) {
            while ($context->deadline !== null && microtime(true) < $context->deadline) {
                usleep(10_000);
            }

            return new Outcome('out', ['text' => 'Draft.']);
        }, 'send' => null]);

        $this->play($version, $seconds === null ? null : microtime(true) + $seconds);

        $halt = Halt::sole();
        $this->assertSame(['limit', 'step', 'send', null, 2], [$halt->failure, $halt->place, $halt->node_id, $halt->from_step, $halt->after_step]);
        $this->assertSame('Draft.', $halt->context['data']['last']['text']);
    }

    // Fails without: the state written where a wait is refused
    public function test_a_refused_wait_leaves_the_step_that_wanted_to_wait()
    {
        $version = $this->waits();
        config(['plexus.queue.connection' => 'sync']);

        $this->app->make(Interpreter::class)->run($version, ['text' => 'hi']);

        $halt = Halt::sole();
        $this->assertSame(['queue', 'step', 'pause', 3, 3], [$halt->failure, $halt->place, $halt->node_id, $halt->from_step, $halt->after_step]);
        $this->assertArrayNotHasKey('waits', $halt->context['data']);
    }

    // Fails without: the row the runner's catch leaves for its own fault
    public function test_a_fault_of_the_runner_leaves_a_row_with_no_state()
    {
        Step::updating(fn (Step $step) => $step->node_id === 'send' ? throw new \RuntimeException('the write failed') : null);

        $this->play($this->flow(['send' => null]));

        $halt = Halt::sole();
        $this->assertSame(['node', 'none', null, null, 2, null], [$halt->failure, $halt->place, $halt->node_id, $halt->from_step, $halt->after_step, $halt->context]);
    }

    // Fails without: the row written where run() ends its own run unconditionally
    public function test_a_run_of_plexus_run_leaves_it_too()
    {
        $this->flow(['send' => self::fails()])->flow->update(['active_version_id' => Version::query()->value('id')]);

        $this->artisan('plexus:run', ['flow' => 'kept', '--input' => 'hi'])->assertExitCode(1);

        $this->assertSame(['step', 'send'], [Halt::sole()->place, Halt::sole()->node_id]);
    }

    // Fails without: the row written only where the ending of a stored row was written
    public function test_a_run_found_closed_leaves_none()
    {
        $run = $this->play($this->flow(['send' => function () {
            Run::query()->update(['status' => 'failed', 'failure' => 'limit', 'error' => Run::ABANDONED]);

            throw new \RuntimeException('no');
        }]));

        $this->assertSame([Run::ABANDONED, 0], [$run->error, Halt::count()]);
    }

    // Fails without: an evaluation's run left out of what is kept
    public function test_an_evaluations_run_leaves_none()
    {
        $run = $this->app->make(Interpreter::class)->run($this->flow(['send' => self::fails()]), ['text' => 'hi'], null, StartedBy::EVALUATION);

        $this->assertSame(['failed', 0], [$run->status, Halt::count()]);
    }

    public static function plays(): array
    {
        return ['a stored run' => [true], 'a run of run()' => [false]];
    }

    // Fails without: the ending written again, with a row of no state, when the state cannot be stored, over a model put back as it was
    #[DataProvider('plays')]
    public function test_a_state_that_cannot_be_stored_never_keeps_a_run_from_ending(bool $stored)
    {
        Exceptions::fake();
        $version = $this->flow(['draft' => function ($config, $context) {
            $context->set('kept.bytes', "\xB1\x31");

            return new Outcome('out', ['text' => 'Draft.']);
        }, 'send' => self::fails()]);

        $run = $stored ? $this->play($version) : $this->app->make(Interpreter::class)->run($version, ['text' => 'hi']);

        $row = $run->fresh();
        $this->assertSame(['failed', 'node', 'RuntimeException: no'], [$row->status, $row->failure, $row->error]);
        $halt = Halt::sole();
        $this->assertSame(['none', 3, null], [$halt->place, $halt->after_step, $halt->context]);
        Exceptions::assertReportedCount(1);
    }

    /** A run of one step that fails, after a step whose answer only the kept state and its own row hold. */
    private function failsAfterAnAddress(): Run
    {
        return $this->play($this->flow(['draft' => fn () => new Outcome('out', ['text' => 'jonas@example.com']), 'send' => self::fails()]));
    }

    public static function refusedInserts(): array
    {
        return ['the state alone' => [1, 1], 'both rows' => [2, 0]];
    }

    // Fails without: a row of no state where the insert fails, the ending alone where both do, and no value in the report
    #[DataProvider('refusedInserts')]
    public function test_a_row_the_database_refuses_never_keeps_a_run_from_ending(int $refused, int $rows)
    {
        Exceptions::fake();
        Halt::creating(function (Halt $halt) use (&$refused) {
            if ($refused-- > 0) {
                $halt->no_such_column = 1;
            }
        });

        $run = $this->failsAfterAnAddress();

        $this->assertSame(['failed', $rows], [$run->fresh()->status, Halt::count()]);
        $this->assertSame($rows === 0 ? [] : ['none'], Halt::query()->pluck('place')->all());
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (\RuntimeException $reported) => ! str_contains($reported->getMessage(), 'jonas@example.com'));
    }

    // Fails without: the step that ended the run kept on the row written after a fault that passes
    public function test_a_row_written_again_still_names_the_step_that_ended_the_run()
    {
        Exceptions::fake();
        $refused = 1;
        Halt::creating(function (Halt $halt) use (&$refused) {
            if ($refused-- > 0) {
                $halt->no_such_column = 1;
            }
        });

        $this->play($this->branching(['notify', 'give_up']));

        $this->assertSame(['none', 'give_up'], [Halt::sole()->place, Halt::sole()->node_id]);
    }

    // Fails without: the second writing left out where the database has ended the caller's transaction itself
    public function test_no_second_row_is_tried_outside_a_transaction_the_database_ended()
    {
        Exceptions::fake();
        $connection = (new Halt)->getConnection();
        $level = $connection->transactionLevel();
        $tries = 0;
        // As at a deadlock: the database's transaction is gone, and Laravel is told only what the statement said.
        Halt::creating(function () use ($connection, &$tries) {
            $tries++;
            $connection->getPdo()->rollBack();

            // The statement's failure as Laravel gives it: it tells a deadlock by the database's words.
            throw new QueryException($connection->getName(), 'insert into plexus_halts', [], new \PDOException('Deadlock found when trying to get lock'));
        });

        $this->app->make(Interpreter::class)->run($this->flow(['send' => self::fails()]), ['text' => 'hi']);

        $this->assertSame([1, $level], [$tries, $connection->transactionLevel()]);
    }
}
