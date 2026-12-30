<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Loops;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Nodes\Answer;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Nodes\SubflowNode;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\FailedFlows;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A failed run played on from the state it kept. */
class GoesOnTest extends TestCase
{
    use CallingFlow;
    use FailedFlows;
    use RefreshDatabase;
    use WaitingFlow;

    protected function setUp(): void
    {
        parent::setUp();

        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
    }

    /** What a node does that fails the first time, after a billed call, and then does $then. */
    private static function failsOnce(?Closure $then = null): Closure
    {
        $failed = false;

        return function (array $config, RunContext $context) use ($then, &$failed) {
            if (! $failed) {
                $failed = true;

                throw new AgentFailed('no', new Usage('anthropic', 'm1', 100_000));
            }

            return ($then ?? ClosureNode::spends())($config, $context);
        };
    }

    /** Takes the failed run for a going on, as the job that sends it on does; the halt still holds its state. */
    private function take(Run $run): Halt
    {
        $halt = Halt::latestOf($run);
        // A run with no step goes from its start.
        if (! $run->steps()->exists()) {
            $halt->place = 'start';
        }
        $state = $halt->context ?? [];
        Halt::query()->whereKey($halt->getKey())->update(['taken_at' => now(), 'context' => null]);
        Run::findOrFail($run->getKey())->update(['status' => 'running', 'resumed_at' => now(), 'failure' => null, 'error' => null, 'finished_at' => null, 'output' => null]
            + (isset($state['failed_steps']) ? ['failed_steps' => $state['failed_steps']] : []));

        return $halt;
    }

    private function goesOn(Run $run, ?Thread $thread = null): Run
    {
        $halt = $this->take($run);
        $this->assertTrue($this->app->make(Interpreter::class)->goOn(Run::findOrFail($run->getKey()), $halt, $thread, null, false));

        return $run->fresh();
    }

    /** @return array<int, string> the node of each step, by the step's number */
    private function played(Run $run): array
    {
        return $run->steps()->orderBy('sequence')->orderBy('id')->get()->map(fn ($step) => "{$step->sequence} {$step->node_id}")->all();
    }

    private function cost(Run $run): float
    {
        return (float) $run->steps()->sum('cost_usd');
    }

    // Fails without: goOn()
    public function test_a_run_goes_on_from_the_step_that_failed()
    {
        $first = 0;
        $run = $this->play($this->flow(['a' => function () use (&$first) {
            $first++;
            usleep(20_000);

            return new Outcome('out', ['text' => 'a'], new Usage('anthropic', 'm1', 100_000));
        }, 'b' => ClosureNode::spends(), 'c' => self::failsOnce()]));
        $kept = Halt::sole()->context['played_ms'];

        $run = $this->goesOn($run);

        $this->assertSame('done', $run->status);
        $this->assertSame(['1 start', '2 a', '3 b', '4 c', '5 c'], $this->played($run));
        $this->assertSame(1, $first);
        $this->assertSame(['start', 'a', 'b', 'c'], array_column($run->output['route'], 'node'));
        $this->assertEqualsWithDelta(0.4, (float) $run->cost_usd, 0.000001);
        $this->assertEqualsWithDelta($this->cost($run), (float) $run->cost_usd, 0.000001);
        $this->assertGreaterThanOrEqual(max(20, $kept), $run->duration_ms);
    }

    // Fails without: the costs of the ending, and the new row's number in the walk
    public function test_the_cost_and_the_numbers_hold_after_a_step_that_failed_with_its_answer()
    {
        $this->waits();
        $this->app->make(Registry::class)->node(new class extends WaitingNode
        {
            private bool $failed = false;

            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                if (! $this->failed) {
                    $this->failed = true;

                    throw new AgentFailed('no', new Usage('anthropic', 'm1', 100_000));
                }

                return new Outcome('yes', [], new Usage('anthropic', 'm1', 100_000));
            }
        });
        $run = $this->play($this->version);
        $this->takenOn($run);

        $run = $this->goesOn($run->fresh());

        $this->assertSame(['done', ['1 start', '2 draft', '3 pause', '4 pause', '5 publish']], [$run->status, $this->played($run)]);
        $this->assertEqualsWithDelta(0.2, (float) $run->cost_usd, 0.000001);
        $this->assertEqualsWithDelta($this->cost($run), (float) $run->cost_usd, 0.000001);
    }

    // Fails without: the row the catch closes
    public function test_a_fault_as_an_answer_is_given_again_leaves_no_open_step()
    {
        $this->waits();
        $this->app->make(Registry::class)->node(new class extends WaitingNode
        {
            private bool $failed = false;

            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                if (! $this->failed) {
                    $this->failed = true;

                    throw new \RuntimeException('no');
                }

                // No row holds a text that is not UTF-8, so the step's completion is refused.
                return new Outcome('yes', ['text' => "\xB1"]);
            }
        });
        $run = $this->play($this->version);
        $this->takenOn($run);

        $run = $this->goesOn($run->fresh());

        $this->assertSame(['failed', 0, 'none'], [$run->status, $run->steps()->whereNull('finished_at')->count(), Halt::latestOf($run)->place]);
    }

    // Fails without: the handled state given back to the walk
    public function test_a_later_failure_that_passes_leaves_the_earlier_handled_one_to_go_on_from()
    {
        $run = $this->play($this->branching(['summarize', 'notify', 'give_up'], ['summarize'], self::failsOnce()));

        $run = $this->goesOn($run);

        $halt = Halt::latestOf($run);
        $this->assertSame(['ended', 'step', 'summarize'], [$run->failure, $halt->place, $halt->node_id]);
    }

    // Fails without: each earlier handled state given back as it was, and the step played again counted once more
    public function test_a_run_goes_back_to_each_handled_failure_in_turn()
    {
        $seen = [];
        $version = $this->branching(['a', 'x', 'b', 'y', 'c', 'give_up'], ['a', 'b', 'c']);
        foreach (['a', 'x', 'b', 'y', 'c'] as $id) {
            $this->app->make(Registry::class)->node(new ClosureNode("does-{$id}", function (array $config, RunContext $context) use ($id, &$seen) {
                $seen[$id][] = $context->all();
                $context->set('at', $id);
                if (count($seen[$id]) === 1 && in_array($id, ['a', 'b', 'c'], true)) {
                    throw new \RuntimeException('no');
                }

                return new Outcome('out', ['text' => $id.count($seen[$id])]);
            }));
        }
        $run = $this->play($version);

        foreach (['c' => 6, 'b' => 4, 'a' => 2] as $id => $step) {
            $halt = Halt::latestOf($run);
            $this->assertSame(['step', $id, $step], [$halt->place, $halt->node_id, $halt->from_step]);
            $this->assertCount(1, $seen[$id]);
            $run = $this->goesOn($run);
            [$first, $again] = $seen[$id];
            $counted = $first[Loops::KEY]['counted'] + 1;
            $this->assertEquals([Loops::KEY => ['counted' => $counted]] + $first, $again);
        }

        $this->assertSame(['none', 'give_up'], [Halt::latestOf($run)->place, Halt::latestOf($run)->node_id]);
    }

    // Fails without: the context taken from the state before the step
    public function test_what_the_failed_step_had_written_is_gone()
    {
        $seen = [];
        $run = $this->play($this->flow(['a' => function (array $config, RunContext $context) use (&$seen) {
            $seen[] = $context->get('visits.a');
            $context->set('visits.a', 1);
            if (count($seen) === 1) {
                throw new \RuntimeException('no');
            }

            return new Outcome('out', []);
        }]));

        $this->goesOn($run);

        $this->assertSame([null, null], $seen);
    }

    // Fails without: the walk begun at the kept node, which after a limit is the next one
    public function test_a_run_goes_on_from_the_next_step_after_a_limit()
    {
        config(['plexus.max_steps' => 2]);
        $run = $this->play($this->flow(['a' => null, 'b' => null]));
        config(['plexus.max_steps' => 50]);

        $run = $this->goesOn($run);

        $this->assertSame(['done', ['1 start', '2 a', '3 b']], [$run->status, $this->played($run)]);
    }

    // Fails without: the count written back by the caller's taking, and counted on from there
    public function test_a_run_ended_on_purpose_goes_on_from_the_failed_step_and_ends_with_no_mark()
    {
        $marks = [];
        foreach ([['summarize'], ['fetch', 'summarize']] as $fail) {
            $run = $this->play($this->branching(['fetch', 'summarize', 'give_up'], $fail));
            $this->assertSame(count($fail), $run->failedSteps());
            // The application mends the node that failed last.
            $this->app->make(Registry::class)->node(new ClosureNode('does-summarize', fn () => new Outcome('out', [])));

            $run = $this->goesOn($run);
            $marks[] = [$run->failure, $run->failedSteps()];
            Flow::query()->where('slug', 'branching')->update(['slug' => 'branching-'.count($marks)]);
        }

        $this->assertSame([['ended', 0], ['ended', 1]], $marks);
    }

    // Fails without: the failed row's input read at from_step, and the new row numbered after after_step
    public function test_a_handled_answer_failure_is_given_again_after_the_later_steps()
    {
        $run = $this->play($this->branching(['hold', 'notify', 'give_up'], ['hold']));
        $this->goOnAnswered($run);
        $run = $run->fresh();
        $run->steps()->where('node_id', 'hold')->update(['input' => ['shown' => 'kept']]);
        $halt = Halt::latestOf($run);
        $this->assertSame(['answer', 2, 4], [$halt->place, $halt->from_step, $halt->after_step]);

        $run = $this->goesOn($run);

        $this->assertSame(['ended', ['1 start', '2 hold', '3 notify', '4 give_up', '5 hold', '6 notify', '7 give_up']], [$run->failure, $this->played($run)]);
        $this->assertSame(['shown' => 'kept'], $run->steps()->where('sequence', 5)->sole()->input);
    }

    // Fails without: the state at the answer given to the second ending, from the row it failed at
    public function test_an_answer_that_fails_again_keeps_the_state_to_be_given_once_more()
    {
        $this->waits();
        $type = new class extends WaitingNode
        {
            public int $calls = 0;

            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                if (++$this->calls < 3) {
                    throw new \RuntimeException('no');
                }

                return parent::resume($config, $context, $answer);
            }
        };
        $this->app->make(Registry::class)->node($type);
        $run = $this->play($this->version);
        $this->takenOn($run);
        $wait = $this->waitOf($run);

        $run = $this->goesOn($run->fresh());

        $halt = Halt::latestOf($run);
        $this->assertSame(['answer', 4, 4, $wait->id], [$halt->place, $halt->from_step, $halt->after_step, $halt->wait_id]);

        $run = $this->goesOn($run);

        $this->assertSame(['done', ['1 start', '2 draft', '3 pause', '4 pause', '5 pause', '6 publish']], [$run->status, $this->played($run)]);
    }

    // Fails without: the answer's place
    public function test_a_step_that_failed_after_an_answer_is_given_it_again()
    {
        $this->waits();
        $type = new class extends WaitingNode
        {
            public int $runs = 0;

            public array $given = [];

            public function run(array $config, RunContext $context): Outcome
            {
                $this->runs++;

                return parent::run($config, $context);
            }

            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                $this->given[] = [$answer->answer, $answer->note, $answer->by];
                if (count($this->given) === 1) {
                    throw new \RuntimeException('no');
                }

                return parent::resume($config, $context, $answer);
            }
        };
        $this->app->make(Registry::class)->node($type);
        $run = $this->play($this->version);
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait, 'yes', 'Fine.');
        $this->app->make(Interpreter::class)->resume($this->claimedByHand($wait), $wait);

        $this->goesOn($run->fresh());

        $this->assertSame([1, [['yes', 'Fine.', 'ada'], ['yes', 'Fine.', 'ada']]], [$type->runs, $type->given]);
    }

    // Fails without: the limit asked before the answer's row is made
    public function test_an_answer_is_not_given_again_past_the_limit()
    {
        $this->waits();
        $this->refusesItsAnswer();
        $run = $this->play($this->version);
        $this->takenOn($run);
        config(['plexus.max_steps' => 3]);

        $run = $this->goesOn($run->fresh());

        $halt = Halt::latestOf($run);
        $this->assertSame(['limit', 'answer', 3, 3], [$run->failure, $halt->place, $halt->after_step, $run->steps()->count()]);
    }

    // Fails without: the run's own version
    public function test_a_run_goes_on_with_the_version_it_started_with()
    {
        $version = $this->flow(['a' => self::failsOnce()]);
        $run = $this->play($version);
        $this->activated('kept', [['id' => 'start', 'type' => 'trigger.manual']], []);

        $run = $this->goesOn($run);

        $this->assertSame(['1 start', '2 a', '3 a'], $this->played($run));
    }

    // Fails without: after_step as the number the walk counts on from
    public function test_the_steps_played_count_in_the_limit()
    {
        $run = $this->play($this->flow(['a' => self::failsOnce(), 'b' => null]));
        config(['plexus.max_steps' => 3]);

        $run = $this->goesOn($run);

        $this->assertSame(['limit', ['1 start', '2 a', '3 a']], [$run->failure, $this->played($run)]);
    }

    // Fails without: the call made again from the restored context, in a play noted as this run's
    public function test_a_subflow_step_calls_its_flow_again()
    {
        $registry = $this->app->make(Registry::class);
        $registry->node(new class($registry) extends SubflowNode
        {
            private bool $failed = false;

            public function run(array $config, RunContext $context): Outcome
            {
                $outcome = parent::run($config, $context);
                if (! $this->failed) {
                    $this->failed = true;

                    throw new \RuntimeException('no');
                }

                return $outcome;
            }
        });
        $this->customerNote();
        $this->thanks();
        $run = $this->thank();

        $run = $this->goesOn($run);

        $this->assertSame('done', $run->status);
        $this->assertSame([['done', $run->id], ['done', $run->id]], Run::query()->whereKeyNot($run->getKey())->orderBy('id')->get()
            ->map(fn (Run $called) => [$called->status, (int) $called->origin_run_id])->all());
    }

    // Fails without: the thread given on to the context and the walk, and to play() for a run that goes from its start
    public function test_a_chat_run_that_goes_on_writes_its_turn_at_the_end()
    {
        $read = [];
        $answers = function (array $config, RunContext $context) use (&$read) {
            $read[$context->get('input.text')] = $context->thread?->getKey();

            return new Outcome('out', ['text' => 'Answer to '.$context->get('input.text')]);
        };
        $version = $this->flow(['a' => $answers]);
        $interpreter = $this->app->make(Interpreter::class);
        $plexus = $this->app->make(Plexus::class);
        $registry = $this->app->make(Registry::class);
        $turn = fn (string $text, Thread $thread) => $interpreter->run($version->fresh(), ['text' => $text], $thread);
        $written = fn (Thread $thread) => $thread->messages()->pluck('text')->all();

        $thread = $plexus->thread('kept', 'step');
        $turn('one', $thread);
        $registry->node(new ClosureNode('does-a', self::failsOnce($answers)));
        $this->goesOn($turn('two', $thread), $thread);
        $this->assertSame(['one', 'Answer to one', 'two', 'Answer to two'], $written($thread));
        $this->assertSame($thread->getKey(), $read['two']);

        $thread = $plexus->thread('kept', 'start');
        $registry->node($this->throwing('does-a', true));
        $run = $turn('three', $thread);
        $registry->node(new ClosureNode('does-a', $answers));
        $this->goesOn($run, $thread);
        $this->assertSame(['three', 'Answer to three'], $written($thread));

        $thread = $plexus->thread('kept', 'deleted');
        $registry->node(new ClosureNode('does-a', self::failsOnce($answers)));
        $run = $turn('four', $thread);
        $thread->delete();
        $this->assertSame('done', $this->goesOn($run)->status);
        $this->assertSame(6, Message::query()->count());
    }

    // Fails without: the budget given on to the walk and to the answer
    public function test_a_run_that_goes_on_under_a_budget_fails_at_a_call_with_no_price()
    {
        $interpreter = $this->app->make(Interpreter::class);
        $goesOnUnderABudget = function (Run $run) use ($interpreter): array {
            $halt = $this->take($run);
            $interpreter->goOn(Run::findOrFail($run->getKey()), $halt, null, null, true);

            return [$run->fresh()->status, str_contains((string) $run->fresh()->error, 'could not be priced')];
        };

        $run = $this->play($this->flow(['a' => self::failsOnce(ClosureNode::spends('unpriced'))]));
        $this->assertSame(['failed', true], $goesOnUnderABudget($run));

        $this->waits();
        $this->app->make(Registry::class)->node(new class extends WaitingNode
        {
            private bool $failed = false;

            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                if (! $this->failed) {
                    $this->failed = true;

                    throw new \RuntimeException('no');
                }

                return new Outcome('yes', [], new Usage('anthropic', 'unpriced', 100));
            }
        });
        $run = $this->play($this->version);
        $this->takenOn($run);
        $this->assertSame(['failed', true], $goesOnUnderABudget($run->fresh()));
    }

    // Fails without: a fault before the first new step ending the run
    public function test_a_fault_before_the_first_new_step_ends_the_run_and_keeps_no_state()
    {
        $run = $this->play($this->flow(['a' => self::failsOnce()]));
        $this->app->make(Registry::class)->node($this->throwing('does-a', true));

        $run = $this->goesOn($run);

        $this->assertSame(['failed', 'node', 'none', 2], [$run->status, $run->failure, Halt::latestOf($run)->place, $run->steps()->count()]);
    }
}
