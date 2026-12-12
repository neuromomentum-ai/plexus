<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Fences\Spend;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Answer;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Nodes\WaitFor;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

/** A run taken on after its wait goes on from the wait's snapshot, at the node that waited, with its answer. */
class RunGoesOnTest extends TestCase
{
    use RefreshDatabase;
    use WaitingFlow;

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    private function interpreter(): Interpreter
    {
        return $this->app->make(Interpreter::class);
    }

    /** A run of `waits` stopped at `pause`, and its wait. */
    private function waiting(): array
    {
        $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);
        $this->assertSame('waiting', $run->status);

        return [$run, $this->waitOf($run)];
    }

    // Fails without: the snapshot restored and the loop gone on with from the node after the wait
    public function test_a_run_goes_on_from_its_wait_and_ends_as_it_would_have_without_it()
    {
        $this->freezeSecond();
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);

        $this->assertTrue($this->interpreter()->resume($this->claimedByHand($wait), $wait));

        $stored = $run->fresh();
        $this->assertSame('done', $stored->status);
        $this->assertSame(1.0, $stored->output['n']);
        $this->assertSame([
            ['node' => 'start', 'port' => 'out'],
            ['node' => 'draft', 'port' => 'out'],
            ['node' => 'pause', 'port' => 'yes'],
            ['node' => 'publish', 'port' => 'out'],
        ], $stored->output['route']);
        $this->assertSame('publish', $stored->output['ended_at']);
        $steps = $run->steps()->orderBy('sequence')->get();
        $this->assertSame([1, 2, 3, 4], $steps->pluck('sequence')->all());
        $this->assertSame(['start', 'draft', 'pause', 'publish'], $steps->pluck('node_id')->all());
        $this->assertSame('yes', $steps[2]->port);
        $this->assertSameStored(['answer' => 'yes', 'note' => null, 'by' => 'ada', 'round' => 1], $steps[2]->output);
        $this->assertNotNull($steps[2]->finished_at);
        $this->assertNull($wait->fresh()->context);
    }

    // Fails without: the snapshot's costs and step count carried into the play after the wait
    public function test_the_cost_and_the_steps_count_the_whole_run()
    {
        $this->freezeSecond();
        $this->waits();
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('draft', fn () => new Outcome('out', ['text' => 'Draft.'], new Usage('anthropic', 'm1', 1000, 100))));
        $registry->node(new ClosureNode('publish', fn () => new Outcome('out', ['text' => 'Published.'], new Usage('anthropic', 'm1', 2000, 200))));

        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        $this->assertTrue($this->interpreter()->resume($this->claimedByHand($wait), $wait));

        $stored = $run->fresh();
        $this->assertSame('done', $stored->status);
        $steps = $run->steps()->get();
        $this->assertEqualsWithDelta(0.0011 + 0.0022, (float) $stored->cost_usd, 1e-9);
        $this->assertEqualsWithDelta((float) $steps->sum('cost_usd'), (float) $stored->cost_usd, 1e-9);

        config(['plexus.max_steps' => 4]);
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait, 'no');
        $this->assertTrue($this->interpreter()->resume($this->claimedByHand($wait), $wait));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'limit', 'The run did not end within 4 steps.'], [$stored->status, $stored->failure, $stored->error]);
        $this->assertSame(['start', 'draft', 'pause', 'draft'], $run->steps()->orderBy('sequence')->pluck('node_id')->all());
    }

    // Fails without: a step left without a cost when its call before the wait, or the one after it, had no price
    #[TestWith(['m1', 'unpriced'])]
    #[TestWith(['unpriced', 'm1'])]
    public function test_a_step_that_spends_on_both_sides_of_its_wait_has_no_cost_when_either_call_has_no_price(string $before, string $after)
    {
        $this->waits();
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $this->app->make(Registry::class)->node(new class($before, $after) extends WaitingNode
        {
            public function __construct(private string $before, private string $after) {}

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('yes', [], new Usage('anthropic', $this->before, 1000, 100), WaitFor::person('Publish this?', now()->addHour()));
            }

            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                return new Outcome('yes', [], new Usage('anthropic', $this->after, 2000, 200));
            }
        });

        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        $this->assertTrue($this->interpreter()->resume($this->claimedByHand($wait), $wait));

        $this->assertSame('done', $run->fresh()->status);
        $step = $run->steps()->where('node_id', 'pause')->sole();
        $this->assertNull($step->cost_usd);
        $this->assertSame([$after, 3000, 300], [$step->model, $step->input_tokens, $step->output_tokens]);
        $this->assertTrue(Spend::partial($run->flow, now()->startOfDay()));
    }

    // Fails without: the round counted from the snapshot's context, and the wait stored again after a going on
    public function test_a_no_leads_back_and_the_run_waits_again_in_round_two()
    {
        $this->freezeSecond();
        Event::fake([RunWaiting::class]);
        $this->waits();
        [$run, $first] = $this->waiting();
        $this->answeredByHand($first, 'no', 'Shorter.');

        $this->assertFalse($this->interpreter()->resume($this->claimedByHand($first), $first));

        $this->assertSame('waiting', $run->fresh()->status);
        $second = $this->waitOf($run);
        $this->assertFalse($second->is($first));
        $this->assertSame([2, 5], [$second->round, $second->step]);
        $this->assertNull($first->fresh()->context);
        Event::assertDispatched(RunWaiting::class, fn (RunWaiting $event) => $event->wait->is($second));
    }

    // Fails without: the shown text put through the redactor when the run goes on
    public function test_with_redact_steps_on_the_shown_text_is_redacted_when_the_run_goes_on()
    {
        $this->freezeSecond();
        config(['plexus.redact_steps' => true]);
        $this->plexus()->redactUsing(fn (string $text) => str_replace('Publish', '[masked]', $text));
        $this->waits();
        [, $wait] = $this->waiting();
        $this->assertSame('Publish this?', $wait->fresh()->shown);
        $this->answeredByHand($wait);

        $this->interpreter()->resume($this->claimedByHand($wait), $wait);

        $this->assertSame('[masked] this?', Wait::findOrFail($wait->getKey())->shown);
    }

    // Fails without: the waiting step closed as failed when the run cannot go on from its wait
    public function test_a_run_whose_graph_no_longer_validates_closes_the_waiting_step_as_failed()
    {
        $this->freezeSecond();
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        $run = $this->claimedByHand($wait);
        // A host that no longer registers the node types: a fresh registry has only the built-in ones.
        $this->app->forgetInstance(Registry::class);

        $this->assertTrue($this->interpreter()->resume($run, $wait));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'node'], [$stored->status, $stored->failure]);
        $pause = $run->steps()->where('node_id', 'pause')->sole();
        $this->assertNotNull($pause->finished_at);
        $this->assertSame('node', $pause->failure);
        $this->assertSame($stored->error, $pause->error);
    }

    // Fails without: the waiting step read as open by what is stored, not by what its model was given
    public function test_a_waiting_step_whose_completion_cannot_be_written_is_closed_as_failed()
    {
        $this->freezeSecond();
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        $thrown = false;
        Step::updating(function (Step $step) use (&$thrown) {
            if (! $thrown && $step->port !== null) {
                $thrown = true;
                throw new \RuntimeException('The disk is full.');
            }
        });

        $this->assertTrue($this->interpreter()->resume($this->claimedByHand($wait), $wait));

        $this->assertSame('failed', $run->fresh()->status);
        $pause = $run->steps()->where('node_id', 'pause')->sole();
        $this->assertSame([null, 'node'], [$pause->port, $pause->failure]);
        $this->assertNotNull($pause->finished_at);
        $this->assertStringContainsString('The disk is full.', $pause->error);
    }

    // Fails without: the node's type asked again whether it waits before its resume() is called
    public function test_a_node_no_longer_of_a_type_that_waits_fails_the_run()
    {
        $this->freezeSecond();
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        $this->app->make(Registry::class)->node(new ClosureNode('pause', fn () => new Outcome('yes'), ['yes', 'no', 'none', 'passed'], ['no']));

        $this->assertTrue($this->interpreter()->resume($this->claimedByHand($wait), $wait));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'node', 'The node pause is no longer of a type that waits.'], [$stored->status, $stored->failure, $stored->error]);
        $this->assertNotNull($run->steps()->where('node_id', 'pause')->sole()->finished_at);
    }

    // Fails without: the snapshot cleared where a fault before its clearing fails the run
    public function test_a_run_that_fails_before_its_snapshot_was_cleared_keeps_none()
    {
        $this->freezeSecond();
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        $claimed = $this->claimedByHand($wait);
        $thrown = false;
        Step::retrieved(function () use (&$thrown) {
            if (! $thrown) {
                $thrown = true;
                throw new \RuntimeException('The step cannot be read.');
            }
        });

        $this->assertTrue($this->interpreter()->resume($claimed, $wait));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'RuntimeException: The step cannot be read.'], [$stored->status, $stored->error]);
        $this->assertNull($wait->fresh()->context);
    }

    // Fails without: a clearing that fails as the run ends reported, and the ending written all the same
    public function test_a_snapshot_that_cannot_be_cleared_does_not_replace_the_ending_of_its_run()
    {
        $this->freezeSecond();
        Exceptions::fake();
        $this->waits();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        $claimed = $this->claimedByHand($wait);
        $tries = 0;
        DB::connection()->beforeExecuting(function (string $sql) use (&$tries) {
            if (preg_match('/^update .plexus_waits. set .context./', $sql) === 1) {
                throw new \RuntimeException('The snapshot cannot be cleared: '.++$tries);
            }
        });

        $this->assertTrue($this->interpreter()->resume($claimed, $wait));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'RuntimeException: The snapshot cannot be cleared: 1'], [$stored->status, $stored->error]);
        $this->assertNotNull($run->steps()->where('node_id', 'pause')->sole()->finished_at);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The snapshot cannot be cleared: 2');
    }
}
