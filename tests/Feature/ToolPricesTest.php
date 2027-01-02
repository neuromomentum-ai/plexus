<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Answer;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\OneCase;
use NeuroMomentum\Plexus\Tests\Support\ToolFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\TestCase;

class ToolPricesTest extends TestCase
{
    use CallingFlow;
    use OneCase;
    use RefreshDatabase;
    use ToolFlow;
    use WaitingFlow;

    private const A_DAY = ['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]];

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $this->sends();
        $this->limit(['call_usd' => 0.002]);
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    /** A flow of one step, `one`, that calls `send` $calls times and then does $does. */
    private function calling(int $calls, \Closure $does): Version
    {
        $this->app->make(Registry::class)->node(new ClosureNode('calls', function (array $config, RunContext $context) use ($calls, $does) {
            for ($n = 0; $n < $calls; $n++) {
                $this->send($context);
            }

            return $does();
        }));

        return $this->toolFlow(['one' => ['calls']]);
    }

    /** @return array{?float, ?float} what the step $node cost and what its run cost */
    private function costs(Run $run, string $node = 'one'): array
    {
        $read = fn (mixed $cost) => $cost === null ? null : round((float) $cost, 6);

        return [$read($run->steps()->where('node_id', $node)->sole()->cost_usd), $read($run->fresh()->cost_usd)];
    }

    // Fails without: the price of the calls in a step that called no model
    public function test_a_tool_step_costs_what_its_call_counts_as(): void
    {
        $this->assertSame([0.002, 0.002], $this->costs($this->playTools($this->toolFlow(['one' => self::sendStep()]))));

        $this->limit(['call_usd' => null]);
        $this->assertSame([null, null], $this->costs($this->playTools($this->toolFlow(['one' => self::sendStep()], 'free'))));
    }

    // Fails without: the calls' price added to the model's, on the step and on the run
    public function test_an_agents_calls_are_added_to_what_its_model_cost(): void
    {
        $run = $this->playTools($this->calling(2, ClosureNode::spends()));

        $this->assertSame([0.104, 0.104], $this->costs($run));
    }

    // Fails without: the price of a call kept where its step failed afterwards
    public function test_a_step_that_failed_keeps_the_price_of_its_calls(): void
    {
        $this->assertSame([0.002, 0.002], $this->costs($this->playTools($this->calling(1, fn () => throw new \RuntimeException('no')))));

        $billed = new Usage('anthropic', 'm1', 100_000);
        $failed = fn () => throw new AgentFailed('The provider fell over.', $billed);
        $this->app->make(Registry::class)->node(new ClosureNode('bills', function (array $config, RunContext $context) use ($failed) {
            $this->send($context);

            return $failed();
        }));
        $this->assertSame([0.102, 0.102], $this->costs($this->playTools($this->toolFlow(['one' => ['bills']], 'billed'))));
    }

    // Fails without: the rule of a model with no price, whose step's cost is not known whatever its tools count as
    public function test_a_model_with_no_price_keeps_its_steps_cost_unknown(): void
    {
        $run = $this->playTools($this->calling(1, ClosureNode::spends('unpriced')));

        $this->assertSame([null, 0.002], $this->costs($run));
    }

    // Fails without: budgets that hold for the price of tools alone
    public function test_a_days_budget_is_reached_by_the_price_of_tools_alone(): void
    {
        $this->limit(['call_usd' => 1.0]);
        $this->toolFlow(['one' => self::sendStep()], settings: self::A_DAY);
        $plexus = $this->plexus();
        $this->assertSame('done', $plexus->run('messages', ['text' => 'hi'])->status);

        $refused = $plexus->run('messages', ['text' => 'hi']);

        $this->assertSame(['refused', 'budget'], [$refused->status, $refused->failure]);
    }

    // Fails without: what a called run's tools cost in the spending of the chain it was called in
    public function test_the_price_of_a_called_runs_tools_reaches_its_callers_budget(): void
    {
        $this->limit(['call_usd' => 1.0]);
        $this->customerNote(does: function (array $config, RunContext $context) {
            $this->send($context);

            return new Outcome('out', ['text' => 'Dear Ann.']);
        });
        $calls = ['subflow', ['flow' => 'customer-note']];

        $run = $this->playTools($this->toolFlow(['one' => $calls, 'two' => $calls], settings: ['chain_budget' => 0.5]));

        $called = Run::query()->where('origin_run_id', $run->getKey())->orderBy('id')->get();
        $this->assertSame(['done', 'refused'], $called->pluck('status')->all());
        $this->assertSame([null, 'chain_budget'], $called->pluck('failure')->all());
    }

    // Fails without: nothing counted for a call an evaluation answered
    public function test_a_call_an_evaluation_answers_costs_nothing(): void
    {
        $this->limit(['call_usd' => 0.002, 'evaluated' => false, 'instead' => 'Not sent.']);
        $version = $this->toolFlow(['one' => self::sendStep()]);
        $this->only('messages', $this->endingAt('one'));

        $this->app->make(Evaluator::class)->play($version->fresh());

        $this->assertSame([null, null], $this->costs(Run::query()->latest('id')->firstOrFail()));
    }

    // Fails without: each call's price handed out once, before the wait and after it
    public function test_calls_on_both_sides_of_a_wait_are_each_counted_once(): void
    {
        $version = $this->waits();
        $this->app->make(Registry::class)->node(new class(fn (RunContext $context) => $this->send($context)) extends WaitingNode
        {
            public function __construct(private readonly \Closure $does) {}

            public function run(array $config, RunContext $context): Outcome
            {
                ($this->does)($context);

                return parent::run($config, $context);
            }

            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                ($this->does)($context);

                return parent::resume($config, $context, $answer);
            }
        });
        $run = $this->plexus()->run('waits', ['text' => 'hi']);
        $this->assertSame([0.002, 0.002], $this->costs($run, 'pause'));
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait);

        $this->app->make(Interpreter::class)->resume($this->claimedByHand($wait), $wait);

        $this->assertSame([0.004, 0.004], $this->costs($run, 'pause'));

        $this->only('waits', $this->endingAt('publish', ['pause' => [['answer' => 'yes']]]));
        $this->app->make(Evaluator::class)->play($version->fresh());

        $this->assertSame([0.004, 0.004], $this->costs(Run::query()->latest('id')->firstOrFail(), 'pause'));
    }
}
