<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Fences\Spend;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Version;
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
        // A host that does not register the node types: a fresh registry has only the built-in ones.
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

    /**
     * A `pause` whose step fails after its wait: resume() throws a provider's failure, having spent. $does says
     * otherwise: it waits again, or it goes on, having spent the same.
     */
    private function failsAfterItsWait(string $model = 'm1', ?string $does = null): void
    {
        $this->app->make(Registry::class)->node(new class($model, $does) extends WaitingNode
        {
            public function __construct(private readonly string $model, private readonly ?string $does) {}

            public function run(array $config, RunContext $context): Outcome
            {
                $context->given(['prompt' => 'asked']);

                return new Outcome('yes', [], new Usage('anthropic', 'm1', 1000, 100), parent::run($config, $context)->wait);
            }

            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                $context->given(['prompt' => 'asked again']);
                $usage = new Usage('anthropic', $this->model, 2000, 200);

                return match ($this->does) {
                    'waits' => new Outcome('yes', [], $usage, parent::run($config, $context)->wait),
                    'passes' => new Outcome('yes', [], $usage),
                    default => throw new AgentFailed('The provider answered 529.', $usage),
                };
            }
        });
    }

    // Fails without: the branch in resume()
    public function test_a_failure_after_a_wait_leaves_by_the_port_error()
    {
        $this->freezeSecond();
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $this->waits(pause: ['on_failure' => 'error']);
        $this->failsAfterItsWait();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);

        $this->assertTrue($this->interpreter()->resume($this->claimedByHand($wait), $wait));

        $stored = $run->fresh();
        $this->assertSame('done', $stored->status);
        $this->assertSame([null, 'Published.'], [$stored->failure, $stored->output['text']]);
        $this->assertContains(['node' => 'pause', 'port' => 'error'], $stored->output['route']);
        $pause = $run->steps()->where('node_id', 'pause')->sole();
        $this->assertSame(['provider', 'error', null], [$pause->failure, $pause->port, $pause->output]);
        $this->assertStringContainsString('529', $pause->error);
        $this->assertSame(['prompt' => 'asked'], $pause->input);
        $this->assertNotNull($pause->finished_at);
        $this->assertSame([3000, 300], [$pause->input_tokens, $pause->output_tokens]);
        $this->assertEqualsWithDelta(0.0033, (float) $pause->cost_usd, 1e-9);
        $this->assertEqualsWithDelta(0.0033, (float) $stored->cost_usd, 1e-9);
    }

    // Fails without: the step's input left as it was before the wait, and its clock set back by the wait's step_ms
    #[TestWith(['passes', [], 'yes'])]
    #[TestWith([null, ['on_failure' => 'error'], 'error'])]
    #[TestWith([null, [], null])]
    public function test_a_step_ended_after_its_wait_keeps_its_input_and_counts_its_time_before_the_wait(?string $does, array $pause, ?string $port)
    {
        $this->waits(pause: $pause);
        $this->failsAfterItsWait(does: $does);
        [$run, $wait] = $this->waiting();
        $wait->update(['context' => ['step_ms' => 60_000] + $wait->context]);
        $this->answeredByHand($wait);

        $this->assertTrue($this->interpreter()->resume($this->claimedByHand($wait), $wait));

        $step = $run->steps()->where('node_id', 'pause')->sole();
        $this->assertSame([$port, ['prompt' => 'asked']], [$step->port, $step->input]);
        $this->assertGreaterThanOrEqual(60_000, $step->duration_ms);
    }

    // Fails without: a step left by `error` after its wait counted, and only while its run's row is running
    #[TestWith([false, 1])]
    #[TestWith([true, 0])]
    public function test_a_step_left_by_error_after_its_wait_is_counted_while_the_run_is_running(bool $closed, int $counted)
    {
        $this->waits(pause: ['on_failure' => 'error']);
        $this->app->make(Registry::class)->node(new class($closed) extends WaitingNode
        {
            public function __construct(private readonly bool $closed) {}

            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                if ($this->closed) {
                    Run::query()->update(['status' => 'failed']);
                }

                throw new \RuntimeException('no');
            }
        });
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);

        $this->assertSame(! $closed, $this->interpreter()->resume($this->claimedByHand($wait), $wait));

        $this->assertSame('error', $run->steps()->where('node_id', 'pause')->sole()->port);
        $this->assertSame($counted, $run->fresh()->failedSteps());
    }

    // Fails without: a branch at resume()'s own throw alone, and only where its call can be priced under a budget
    #[TestWith(['waits again', 'A node cannot wait again as it goes on.'])]
    #[TestWith(['unpriced failed', 'NeuroMomentum\Plexus\Exceptions\AgentFailed: The provider answered 529.'])]
    #[TestWith(['unpriced passed', 'A model call could not be priced: unpriced.'])]
    #[TestWith(['unpriced waits again', 'A model call could not be priced: unpriced.'])]
    #[TestWith(['no snapshot', 'The wait {wait} holds no snapshot to go on from.'])]
    #[TestWith(['no due time', 'The wait {wait} holds no time it was due.'])]
    #[TestWith(['no longer waits', 'The node pause is no longer of a type that waits.'])]
    #[TestWith(['cannot be written', 'RuntimeException: The disk is full.'])]
    public function test_what_the_runner_refuses_after_a_wait_ends_the_run_though_the_port_is_on(string $case, string $error)
    {
        $this->freezeSecond();
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $this->waits(pause: ['on_failure' => 'error']);
        $this->failsAfterItsWait(
            str_starts_with($case, 'unpriced') ? 'unpriced' : 'm1',
            match ($case) {
                'waits again', 'unpriced waits again' => 'waits',
                'unpriced passed', 'cannot be written' => 'passes',
                default => null,
            },
        );
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        $claimed = $this->claimedByHand($wait);
        if ($case === 'no snapshot') {
            $wait->update(['context' => null]);
        }
        if ($case === 'no due time') {
            $wait->update(['due_at' => null]);
        }
        if ($case === 'no longer waits') {
            $this->app->make(Registry::class)->node(new ClosureNode('pause', fn () => new Outcome('yes'), ['yes', 'no', 'none', 'passed'], ['no']));
        }
        if ($case === 'cannot be written') {
            $thrown = false;
            Step::updating(function (Step $step) use (&$thrown) {
                if (! $thrown && $step->port !== null) {
                    $thrown = true;
                    throw new \RuntimeException('The disk is full.');
                }
            });
        }

        $this->assertTrue($this->interpreter()->resume($claimed, $wait, null, str_starts_with($case, 'unpriced')));

        $stored = $run->fresh();
        $this->assertSame('failed', $stored->status);
        $this->assertSame(str_replace('{wait}', (string) $wait->getKey(), $error), $stored->error);
        $this->assertNull($run->steps()->where('node_id', 'pause')->sole()->port);
        $this->assertSame(0, $run->steps()->where('node_id', 'publish')->count());
    }

    /** The flow `waits`, taken by a second shape: `before` fails into `note`, then `pause`, then `after` fails into `end`. */
    private function failingAroundAWait(): Version
    {
        $this->waits();
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('boom', fn () => throw new \RuntimeException('no')));
        $registry->node(new ClosureNode('note', fn ($config, $context) => new Outcome('out', ['text' => $context->get('last.failure').': '.$context->get('nodes.before.error')])));
        $handled = ['on_failure' => 'error'];
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'before', 'type' => 'boom', 'config' => $handled],
            ['id' => 'note', 'type' => 'note'],
            ['id' => 'pause', 'type' => 'pause'],
            ['id' => 'after', 'type' => 'boom', 'config' => $handled],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => '{{ nodes.note.text }}, {{ nodes.before.failure }}']],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'before'],
            ['from' => 'before', 'port' => 'error', 'to' => 'note'],
            ['from' => 'note', 'port' => 'out', 'to' => 'pause'],
            ['from' => 'pause', 'port' => 'yes', 'to' => 'after'],
            ['from' => 'after', 'port' => 'error', 'to' => 'end'],
        ]], $registry);
        $version = Version::draft($this->flow, $graph);
        $this->flow->update(['active_version_id' => $version->getKey()]);

        return $version;
    }

    // Fails without: a count kept on the run's row across the wait
    public function test_a_run_counts_the_failures_handled_on_both_sides_of_its_wait()
    {
        $this->failingAroundAWait();
        [$run, $wait] = $this->waiting();
        $this->assertSame(1, $run->fresh()->failedSteps());
        $this->answeredByHand($wait);

        $this->assertTrue($this->interpreter()->resume($this->claimedByHand($wait), $wait));

        $this->assertSame(['done', 2], [$run->fresh()->status, $run->fresh()->failedSteps()]);
    }

    // Fails without: the wait's snapshot holding what the branch of a failed step read
    public function test_what_the_branch_read_is_there_after_a_wait_answered_through_the_queue()
    {
        Bus::fake([ResumeRun::class]);
        $this->failingAroundAWait();
        [$run, $wait] = $this->waiting();

        $this->plexus()->answer($wait, true, 'ada');
        $job = Bus::dispatched(ResumeRun::class)->sole();
        $this->app->forgetScopedInstances();
        $this->app->call([$job, 'handle']);

        $stored = $run->fresh();
        $this->assertSame(['done', 'node: no, node'], [$stored->status, $stored->output['text']]);
    }

    // Fails without: a fault while a handled step's row is written let out to the run, also as the run goes on
    public function test_a_fault_while_a_step_handled_after_its_wait_is_written_fails_the_run_and_takes_no_branch()
    {
        $this->waits(pause: ['on_failure' => 'error']);
        $this->app->make(Registry::class)->node(new class extends WaitingNode
        {
            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                throw new \RuntimeException('no');
            }
        });
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        Step::updating(function (Step $step) {
            if ($step->port === 'error') {
                throw new \RuntimeException('The database is away.');
            }
        });

        $this->assertTrue($this->interpreter()->resume($this->claimedByHand($wait), $wait));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'RuntimeException: The database is away.'], [$stored->status, $stored->error]);
        $this->assertNotContains('publish', $run->steps()->pluck('node_id')->all());
    }

    // Fails without: $costs taken by reference where the answer's failure closes its step
    public function test_a_run_counts_a_billed_answer_whose_failed_step_cannot_be_written()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $this->waits();
        $this->failsAfterItsWait();
        [$run, $wait] = $this->waiting();
        $this->answeredByHand($wait);
        Step::updating(function (Step $step) {
            if ($step->failure !== null) {
                throw new \RuntimeException('The database is away.');
            }
        });

        $this->assertTrue($this->interpreter()->resume($this->claimedByHand($wait), $wait));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'RuntimeException: The database is away.'], [$stored->status, $stored->error]);
        $this->assertEqualsWithDelta(0.0011 + 0.0022, (float) $stored->cost_usd, 1e-9);
    }
}
