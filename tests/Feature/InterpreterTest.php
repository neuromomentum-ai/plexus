<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\ConditionNode;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\TestCase;

class InterpreterTest extends TestCase
{
    use RefreshDatabase;

    private Registry $registry;

    private int $visits = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
        $this->registry->node(new ClosureNode('echo', fn ($c, $ctx) => new Outcome('out', ['text' => 'echo: '.$ctx->get('input.text')])));
        $this->registry->node(new ClosureNode('boom', fn () => throw new \RuntimeException('no')));
        $this->registry->node(new ClosureNode('spend', fn () => new Outcome('out', ['text' => 'paid'], new Usage('anthropic', 'm1', 1000, 100, 2000, 500))));
        $this->registry->node(new ClosureNode('again', function () {
            return new Outcome(++$this->visits < 3 ? 'again' : 'out', ['text' => 'visit '.$this->visits]);
        }, ['again', 'out'], ['again']));
        $this->registry->node(new ConditionNode);
    }

    private function version(array $nodes, array $edges): Version
    {
        $flow = Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']);
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => $edges], $this->registry);

        return Version::draft($flow, $graph);
    }

    private function simple(string $middle = 'echo'): Version
    {
        return $this->version(
            [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'mid', 'type' => $middle], ['id' => 'end', 'type' => 'output']],
            [['from' => 'start', 'port' => 'out', 'to' => 'mid'], ['from' => 'mid', 'port' => 'out', 'to' => 'end']],
        );
    }

    private function interpreter(): Interpreter
    {
        return $this->app->make(Interpreter::class);
    }

    public function test_a_run_played_inside_run_writes_its_own_ending_over_one_written_meanwhile()
    {
        // As plexus:prune closes a run it takes for abandoned while the request that plays it is still alive. What
        // run() does today is kept: only a queued run's ending is conditional.
        $this->registry->node(new ClosureNode('closed', function () {
            Run::query()->update(['status' => 'failed', 'failure' => 'limit', 'error' => 'The run was abandoned.']);

            return new Outcome('out', ['text' => 'late']);
        }));

        $run = $this->interpreter()->run($this->simple('closed'), ['text' => 'hi']);

        $this->assertSame('done', $run->status);
        $this->assertSame('done', $run->fresh()->status);
        // What run() keeps of the ending written meanwhile: the failure and the error stay on the row, now done.
        $stored = $run->fresh();
        $this->assertSame(['done', 'limit', 'The run was abandoned.'], [$stored->status, $stored->failure, $stored->error]);
    }

    public function test_a_step_stores_what_its_node_was_given()
    {
        $this->registry->node(new ClosureNode('reads', function ($c, $ctx) {
            $ctx->given(['prompt' => 'asked: '.$ctx->get('input.text')]);

            return new Outcome('out', ['text' => 'ok']);
        }));

        $run = $this->interpreter()->run($this->simple('reads'), ['text' => 'hi']);

        $steps = $run->steps()->get();
        $this->assertSame(['prompt' => 'asked: hi'], $steps[1]->input);
        $this->assertNull($steps[0]->input);
        $this->assertNull($steps[2]->input);
    }

    public function test_a_step_that_failed_still_stores_what_its_node_was_given()
    {
        $this->registry->node(new ClosureNode('reads_then_fails', function ($c, $ctx) {
            $ctx->given(['prompt' => 'before the call']);

            throw new \RuntimeException('no');
        }));

        $run = $this->interpreter()->run($this->simple('reads_then_fails'), ['text' => 'hi']);

        $this->assertSame('failed', $run->status);
        $this->assertSame(['prompt' => 'before the call'], $run->steps()->where('node_id', 'mid')->first()->input);
    }

    public function test_a_node_that_gives_nothing_stores_null_and_does_not_inherit_the_step_before()
    {
        $this->registry->node(new ClosureNode('reads', function ($c, $ctx) {
            $ctx->given(['prompt' => 'one']);

            return new Outcome('out', ['text' => 'a']);
        }));
        $version = $this->version(
            [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'a', 'type' => 'reads'], ['id' => 'b', 'type' => 'echo'], ['id' => 'end', 'type' => 'output']],
            [['from' => 'start', 'port' => 'out', 'to' => 'a'], ['from' => 'a', 'port' => 'out', 'to' => 'b'], ['from' => 'b', 'port' => 'out', 'to' => 'end']],
        );

        $run = $this->interpreter()->run($version, ['text' => 'hi']);

        $this->assertSame(['prompt' => 'one'], $run->steps()->where('node_id', 'a')->first()->input);
        $this->assertNull($run->steps()->where('node_id', 'b')->first()->input);
    }

    public function test_a_run_walks_from_the_trigger_to_the_output_and_records_each_step()
    {
        $run = $this->interpreter()->run($this->simple(), ['text' => 'hi']);

        $this->assertSame('done', $run->status);
        $this->assertSame(['text' => 'echo: hi', 'fixed' => false, 'ended_at' => 'end', 'route' => [['node' => 'start', 'port' => 'out'], ['node' => 'mid', 'port' => 'out'], ['node' => 'end', 'port' => '']]], $run->output);
        $this->assertNotNull($run->started_at);
        $this->assertNotNull($run->finished_at);
        $steps = $run->steps()->get();
        $this->assertSame([1, 2, 3], $steps->pluck('sequence')->all());
        $this->assertSame(['out', 'out', ''], $steps->pluck('port')->all());
        $this->assertSame(['start', 'mid', 'end'], $steps->pluck('node_id')->all());
        $this->assertNotNull($steps[0]->finished_at);
        $this->assertIsInt($run->fresh()->duration_ms);
        $this->assertGreaterThanOrEqual(0, $run->fresh()->duration_ms);
        $this->assertContainsOnly('int', $steps->pluck('duration_ms')->all());
        $this->assertSame('manual', $run->fresh()->triggered_by);
    }

    public function test_a_condition_sends_the_run_down_the_first_case_that_holds_and_else_otherwise()
    {
        $version = $this->version(
            [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'pick', 'type' => 'condition', 'config' => ['cases' => [
                    ['port' => 'hello', 'path' => 'input.text', 'equals' => 'hi'],
                    ['port' => 'greeting', 'path' => 'input.text', 'in' => ['hi', 'hey']],
                ]]],
                ['id' => 'a', 'type' => 'output', 'config' => ['text' => 'A']],
                ['id' => 'b', 'type' => 'output', 'config' => ['text' => 'B']],
                ['id' => 'c', 'type' => 'output', 'config' => ['text' => 'C']],
            ],
            [
                ['from' => 'start', 'port' => 'out', 'to' => 'pick'],
                ['from' => 'pick', 'port' => 'hello', 'to' => 'a'],
                ['from' => 'pick', 'port' => 'greeting', 'to' => 'b'],
                ['from' => 'pick', 'port' => 'else', 'to' => 'c'],
            ],
        );

        $this->assertSame('A', $this->interpreter()->run($version, ['text' => 'hi'])->output['text']);
        $this->assertSame('B', $this->interpreter()->run($version, ['text' => 'hey'])->output['text']);
        $this->assertSame('C', $this->interpreter()->run($version, ['text' => 'yo'])->output['text']);
    }

    public function test_a_done_run_says_the_route_it_took()
    {
        $version = $this->version(
            [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'pick', 'type' => 'condition', 'config' => ['cases' => [['port' => 'yes', 'path' => 'input.text', 'equals' => 'hi']]]],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'A']],
            ],
            [['from' => 'start', 'port' => 'out', 'to' => 'pick'], ['from' => 'pick', 'port' => 'yes', 'to' => 'end']],
        );

        $run = $this->interpreter()->run($version, ['text' => 'hi']);

        $this->assertSame([
            ['node' => 'start', 'port' => 'out'],
            ['node' => 'pick', 'port' => 'yes'],
            ['node' => 'end', 'port' => ''],
        ], $run->output['route']);
    }

    public function test_a_node_visited_twice_is_in_the_route_twice()
    {
        $visits = 0;
        $this->registry->node(new ClosureNode('agent_like', fn () => new Outcome('out', ['text' => 'draft']), ['out']));
        $this->registry->node(new ClosureNode('judge_like', function () use (&$visits) {
            return new Outcome(++$visits < 2 ? 'fail' : 'pass', ['text' => 'verdict']);
        }, ['fail', 'pass'], ['fail']));
        $version = $this->version(
            [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'write', 'type' => 'agent_like'],
                ['id' => 'check', 'type' => 'judge_like'],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'done']],
            ],
            [
                ['from' => 'start', 'port' => 'out', 'to' => 'write'],
                ['from' => 'write', 'port' => 'out', 'to' => 'check'],
                ['from' => 'check', 'port' => 'fail', 'to' => 'write'],
                ['from' => 'check', 'port' => 'pass', 'to' => 'end'],
            ],
        );

        $run = $this->interpreter()->run($version, ['text' => 'hi']);

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertSame([
            ['node' => 'start', 'port' => 'out'],
            ['node' => 'write', 'port' => 'out'],
            ['node' => 'check', 'port' => 'fail'],
            ['node' => 'write', 'port' => 'out'],
            ['node' => 'check', 'port' => 'pass'],
            ['node' => 'end', 'port' => ''],
        ], $run->output['route']);
    }

    public function test_a_node_that_throws_fails_the_run_and_nothing_escapes()
    {
        $version = $this->version(
            [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'bad', 'type' => 'boom'], ['id' => 'end', 'type' => 'output']],
            [['from' => 'start', 'port' => 'out', 'to' => 'bad'], ['from' => 'bad', 'port' => 'out', 'to' => 'end']],
        );

        $run = $this->interpreter()->run($version, ['text' => 'hi']);

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('RuntimeException: no', $run->error);
        $this->assertNotNull($run->finished_at);
        $steps = $run->steps()->get();
        $this->assertCount(2, $steps);
        $this->assertStringContainsString('RuntimeException: no', $steps[1]->error);
    }

    public function test_a_failed_run_leaves_the_thread_as_it_was_and_a_done_one_adds_both_messages()
    {
        $thread = Thread::create(['flow_id' => Flow::create(['slug' => 't', 'name' => 'T'])->id]);

        $failed = $this->interpreter()->run($this->simple('boom'), ['text' => 'hi'], $thread);
        $this->assertSame('failed', $failed->status);
        $this->assertSame(0, $thread->messages()->count());

        $done = $this->interpreter()->run($this->simple(), ['text' => 'hi'], $thread);
        $messages = $thread->messages()->get();
        $this->assertSame(['user', 'assistant'], $messages->pluck('role')->all());
        $this->assertSame(['hi', 'echo: hi'], $messages->pluck('text')->all());
        $this->assertSame([$done->id, $done->id], $messages->pluck('run_id')->all());
        $this->assertSame($thread->id, $done->thread_id);
        $this->assertNull($messages[1]->tool_calls);
    }

    public function test_a_run_with_blank_text_on_either_side_adds_nothing_to_the_thread()
    {
        $this->registry->node(new ClosureNode('silent', fn () => new Outcome('', ['tool_calls' => [['name' => 'x']]])));
        $silent = $this->version([['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'mid', 'type' => 'silent']], [['from' => 'start', 'port' => 'out', 'to' => 'mid']]);
        $thread = Thread::create(['flow_id' => $silent->flow_id]);

        $unanswered = $this->interpreter()->run($silent, ['text' => 'hi'], $thread);
        $unasked = $this->interpreter()->run($this->simple(), ['text' => '  '], $thread);

        // An empty text block makes a provider refuse every later turn of the thread.
        $this->assertSame(['done', 'done'], [$unanswered->status, $unasked->status]);
        $this->assertSame([['name' => 'x']], $unanswered->output['tool_calls']);
        $this->assertSame(0, $thread->messages()->count());
    }

    public function test_the_tool_calls_of_an_answer_are_kept_on_the_assistant_message()
    {
        $this->registry->node(new ClosureNode('acting', fn () => new Outcome('', ['text' => 'Done.', 'tool_calls' => [['name' => 'x']]])));
        $version = $this->version([['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'mid', 'type' => 'acting']], [['from' => 'start', 'port' => 'out', 'to' => 'mid']]);
        $thread = Thread::create(['flow_id' => $version->flow_id]);

        $this->interpreter()->run($version, ['text' => 'hi'], $thread);

        $assistant = $thread->messages()->get()[1];
        $this->assertSame('Done.', $assistant->text);
        $this->assertSame([['name' => 'x']], $assistant->tool_calls);
    }

    public function test_a_database_error_while_finishing_fails_the_run_and_stores_no_message()
    {
        $thread = Thread::create(['flow_id' => Flow::create(['slug' => 't', 'name' => 'T'])->id]);
        Message::creating(function (Message $message) {
            if ($message->role === 'assistant') {
                throw new \RuntimeException('The disk is full.');
            }
        });

        $run = $this->interpreter()->run($this->simple(), ['text' => 'hi'], $thread);

        $this->assertSame('failed', $run->status);
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertStringContainsString('The disk is full.', $run->fresh()->error);
        $this->assertNull($run->fresh()->output);
        $this->assertSame(0, $thread->messages()->count());
    }

    // Fails without: the loop's costs shared by reference with the catch that fails the run
    public function test_a_run_whose_ending_cannot_be_written_keeps_what_its_steps_spent()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 5, 'cache_read' => 0.1, 'cache_write' => 1.25]]]);
        Run::updating(function (Run $run) {
            if ($run->status === 'done') {
                throw new \RuntimeException('The disk is full.');
            }
        });

        $run = $this->interpreter()->run($this->simple('spend'), ['text' => 'hi']);

        $stored = $run->fresh();
        $this->assertSame('failed', $stored->status);
        $this->assertStringContainsString('The disk is full.', $stored->error);
        $this->assertEqualsWithDelta(0.002325, (float) $stored->cost_usd, 1e-9);
    }

    public function test_usage_is_priced_from_config_and_summed_on_the_run()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 5, 'cache_read' => 0.1, 'cache_write' => 1.25]]]);

        $run = $this->interpreter()->run($this->simple('spend'), ['text' => 'hi']);

        $step = $run->steps()->where('node_id', 'mid')->first();
        $this->assertSame('anthropic', $step->provider);
        $this->assertSame('m1', $step->model);
        $this->assertSame([1000, 100, 2000, 500], [$step->input_tokens, $step->output_tokens, $step->cache_read_tokens, $step->cache_write_tokens]);
        $this->assertEqualsWithDelta(0.002325, (float) $step->cost_usd, 1e-9);
        $this->assertEqualsWithDelta(0.002325, (float) $run->cost_usd, 1e-9);
    }

    public function test_a_step_whose_model_call_failed_records_the_tokens_it_spent_and_the_run_counts_their_cost()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 5, 'cache_read' => 0.1, 'cache_write' => 1.25]]]);
        $this->registry->node(new ClosureNode('spend_and_fail', fn () => throw new AgentFailed(
            'The model call ended in an error: Overloaded.',
            new Usage('anthropic', 'm1', 1000, 100, 2000, 500),
        )));

        $run = $this->interpreter()->run($this->simple('spend_and_fail'), ['text' => 'hi']);

        $this->assertSame('failed', $run->status);
        $step = $run->steps()->where('node_id', 'mid')->first();
        $this->assertStringContainsString('Overloaded.', $step->error);
        $this->assertSame('anthropic', $step->provider);
        $this->assertSame('m1', $step->model);
        $this->assertSame([1000, 100, 2000, 500], [$step->input_tokens, $step->output_tokens, $step->cache_read_tokens, $step->cache_write_tokens]);
        $this->assertEqualsWithDelta(0.002325, (float) $step->cost_usd, 1e-9);
        $this->assertEqualsWithDelta(0.002325, (float) $run->cost_usd, 1e-9);
    }

    public function test_a_model_without_a_price_has_no_cost()
    {
        $run = $this->interpreter()->run($this->simple('spend'), ['text' => 'hi']);

        $this->assertNull($run->steps()->where('node_id', 'mid')->first()->cost_usd);
        $this->assertNull($run->cost_usd);
    }

    public function test_a_loop_runs_until_its_node_lets_go_and_a_run_of_fifty_steps_fails()
    {
        $version = $this->version(
            [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'loop', 'type' => 'again'], ['id' => 'end', 'type' => 'output']],
            [['from' => 'start', 'port' => 'out', 'to' => 'loop'], ['from' => 'loop', 'port' => 'again', 'to' => 'loop'], ['from' => 'loop', 'port' => 'out', 'to' => 'end']],
        );

        $run = $this->interpreter()->run($version, []);
        $this->assertSame('done', $run->status);
        $this->assertSame('visit 3', $run->output['text']);
        $this->assertSame(5, $run->steps()->count());

        $this->visits = -7;
        config(['plexus.max_steps' => 5]);
        $run = $this->interpreter()->run($version, []);
        $this->assertSame('failed', $run->status);
        $this->assertSame('The run did not end within 5 steps.', $run->error);
        $this->assertSame(5, $run->steps()->count());
    }

    public function test_a_port_with_no_edge_ends_the_run_with_that_nodes_output()
    {
        $version = $this->version(
            [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'mid', 'type' => 'echo']],
            [['from' => 'start', 'port' => 'out', 'to' => 'mid']],
        );

        $run = $this->interpreter()->run($version, ['text' => 'hi']);

        $this->assertSame('done', $run->status);
        $this->assertSame(['text' => 'echo: hi', 'ended_at' => 'mid', 'route' => [['node' => 'start', 'port' => 'out'], ['node' => 'mid', 'port' => 'out']]], $run->output);
        $this->assertSame(2, $run->steps()->count());
    }

    public function test_after_a_condition_the_output_reads_the_last_node_that_put_something_out()
    {
        $version = $this->version(
            [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'mid', 'type' => 'echo'],
                ['id' => 'pick', 'type' => 'condition', 'config' => ['cases' => [['port' => 'never', 'path' => 'input.text', 'equals' => 'never']]]],
                ['id' => 'end', 'type' => 'output'],
            ],
            [
                ['from' => 'start', 'port' => 'out', 'to' => 'mid'],
                ['from' => 'mid', 'port' => 'out', 'to' => 'pick'],
                ['from' => 'pick', 'port' => 'else', 'to' => 'end'],
            ],
        );

        $this->assertSame('echo: hi', $this->interpreter()->run($version, ['text' => 'hi'])->output['text']);
    }

    public function test_a_price_is_found_by_the_model_that_answered_and_else_by_the_one_asked_for()
    {
        $this->registry->node(new ClosureNode('dated', fn () => new Outcome('out', ['text' => 'paid'], new Usage('anthropic', 'm1-20261001', 1000, 0, requested: 'm1'))));

        config(['plexus.prices' => ['m1' => ['input' => 1]]]);
        $byRequested = $this->interpreter()->run($this->simple('dated'), ['text' => 'hi']);
        config(['plexus.prices' => ['m1' => ['input' => 1], 'm1-20261001' => ['input' => 2]]]);
        $byAnswered = $this->interpreter()->run($this->simple('dated'), ['text' => 'hi']);

        $this->assertSame('m1-20261001', $byRequested->steps()->where('node_id', 'mid')->first()->model);
        $this->assertEqualsWithDelta(0.001, (float) $byRequested->cost_usd, 1e-9);
        $this->assertEqualsWithDelta(0.002, (float) $byAnswered->cost_usd, 1e-9);
    }

    public function test_a_version_whose_stored_graph_no_longer_validates_fails_the_run_with_no_steps()
    {
        $this->registry->node(new ClosureNode('plugin', fn () => new Outcome('out', ['text' => 'x'])));
        $version = $this->simple('plugin');
        // A host that no longer registers the node type: a fresh registry has only the built-in ones.
        $this->app->forgetInstance(Registry::class);

        $run = $this->interpreter()->run($version->fresh(), ['text' => 'hi']);

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('unknown type "plugin"', $run->error);
        $this->assertSame(0, $run->steps()->count());
    }

    public function test_each_failure_has_its_kind()
    {
        $this->registry->node(new ClosureNode('provider_down', fn () => throw new AgentFailed('The model call ended in an error.', null, 'provider')));
        $this->registry->node(new ClosureNode('no_structure', fn () => throw new AgentFailed('The model did not answer in the structure the node asks for.', null, 'structure')));

        foreach (['provider_down' => 'provider', 'no_structure' => 'structure', 'boom' => 'node'] as $type => $kind) {
            $run = $this->interpreter()->run($this->simple($type), ['text' => 'hi']);

            $this->assertSame('failed', $run->status);
            $this->assertSame($kind, $run->failure, "run of {$type}");
            $this->assertSame($kind, $run->steps()->where('node_id', 'mid')->first()->failure, "step of {$type}");
            $this->assertNull($run->steps()->where('node_id', 'start')->first()->failure);
        }

        $loop = $this->version(
            [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'loop', 'type' => 'again'], ['id' => 'end', 'type' => 'output']],
            [['from' => 'start', 'port' => 'out', 'to' => 'loop'], ['from' => 'loop', 'port' => 'again', 'to' => 'loop'], ['from' => 'loop', 'port' => 'out', 'to' => 'end']],
        );
        $this->visits = -7;
        config(['plexus.max_steps' => 5]);
        $run = $this->interpreter()->run($loop, []);
        $this->assertSame('limit', $run->failure);
        $this->assertNull($run->steps()->get()->last()->failure);

        $done = $this->interpreter()->run($this->simple(), ['text' => 'hi']);
        $this->assertNull($done->failure);
    }

    public function test_a_run_past_its_deadline_fails_before_the_next_step()
    {
        $this->registry->node(new ClosureNode('slow', function () {
            usleep(400_000);

            return new Outcome('out', ['text' => 'slow']);
        }));

        $run = $this->interpreter()->run($this->simple('slow'), ['text' => 'hi'], null, 'manual', microtime(true) + 0.2);

        $this->assertSame('failed', $run->status);
        $this->assertSame('The run did not end in time.', $run->error);
        $this->assertSame('limit', $run->failure);
        $this->assertSame(['start', 'mid'], $run->steps()->pluck('node_id')->all());

        $past = $this->interpreter()->run($this->simple(), ['text' => 'hi'], null, 'manual', microtime(true) - 1);
        $this->assertSame('limit', $past->failure);
        $this->assertSame(0, $past->steps()->count());
    }

    public function test_a_model_node_gets_the_time_that_is_left()
    {
        $fake = new FakeCaller(
            new AgentResult('a', null, [], 'stop', new Usage('anthropic', 'm1', 1, 1)),
            new AgentResult('b', null, [], 'stop', new Usage('anthropic', 'm1', 1, 1)),
            new AgentResult('c', null, [], 'stop', new Usage('anthropic', 'm1', 1, 1)),
        );
        $this->app->instance(Caller::class, $fake);
        $ask = fn (array $config) => $this->version(
            [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'x'] + $config]],
            [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        );

        $this->interpreter()->run($ask(['timeout' => 60]), ['text' => 'hi'], null, 'manual', microtime(true) + 10);
        $this->interpreter()->run($ask(['timeout' => 5]), ['text' => 'hi'], null, 'manual', microtime(true) + 10);
        $this->interpreter()->run($ask([]), ['text' => 'hi']);

        $this->assertLessThanOrEqual(10, $fake->specs[0]->timeout);
        $this->assertGreaterThanOrEqual(9, $fake->specs[0]->timeout);
        $this->assertSame(5, $fake->specs[1]->timeout);
        $this->assertNull($fake->specs[2]->timeout);
    }

    /** A row as a job leaves it once it has taken it. */
    private function taken(Version $version): Run
    {
        return Run::create(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual', 'status' => 'running', 'input' => ['text' => 'hi'], 'queued_at' => now(), 'started_at' => now()]);
    }

    public function test_a_stored_row_is_played_from_its_trigger_and_its_ending_is_written_only_while_it_is_running()
    {
        // A row as a job leaves it once it has taken it.
        $taken = fn (Version $version) => Run::create(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual', 'status' => 'running', 'input' => ['text' => 'hi'], 'queued_at' => now(), 'started_at' => now()]);

        $played = $taken($this->simple());
        $this->assertTrue($this->interpreter()->play($played));
        $stored = $played->fresh();
        $this->assertSame(['done', 'echo: hi', 'end'], [$stored->status, $stored->output['text'], $stored->output['ended_at']]);
        $this->assertSame(['start', 'mid', 'end'], $stored->steps()->pluck('node_id')->all());
        $this->assertNotNull($stored->finished_at);

        // Closed while it plays, as failed() or plexus:prune closes it: the play leaves the row as it found it.
        $this->registry->node(new ClosureNode('closed', function () {
            Run::query()->where('status', 'running')->update(['status' => 'failed', 'failure' => 'limit', 'error' => 'The run was abandoned.']);

            return new Outcome('out', ['text' => 'late']);
        }));
        $closed = $taken($this->simple('closed'));

        $this->assertFalse($this->interpreter()->play($closed));
        $stored = $closed->fresh();
        $this->assertSame(['failed', 'limit', 'The run was abandoned.', null], [$stored->status, $stored->failure, $stored->error, $stored->output]);
        $this->assertSame(3, $stored->steps()->count(), 'Its steps went on to the end.');
        $this->assertSame('failed', $closed->status, 'The model holds the row as stored.');
    }

    public function test_a_stored_row_played_past_its_deadline_fails_with_limit()
    {
        $run = $this->taken($this->simple());

        $this->assertTrue($this->interpreter()->play($run, microtime(true) - 1));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'limit', 'The run did not end in time.'], [$stored->status, $stored->failure, $stored->error]);
        $this->assertSame(0, $stored->steps()->count());
    }

    public function test_a_stored_row_whose_node_throws_fails_with_node()
    {
        $run = $this->taken($this->simple('boom'));

        $this->assertTrue($this->interpreter()->play($run));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'node'], [$stored->status, $stored->failure]);
        $this->assertStringContainsString('no', $stored->error);
        $this->assertNotNull($stored->duration_ms);
    }

    public function test_a_stored_row_whose_graph_no_longer_validates_fails_the_run()
    {
        $version = $this->simple();
        $run = $this->taken($version);
        // A query, not the model: a stored version refuses a change, and a graph that no longer validates is one that was changed under it.
        Version::query()->whereKey($version->getKey())->update(['graph' => json_encode(['schema' => 1, 'nodes' => [], 'edges' => []])]);

        $this->assertTrue($this->interpreter()->play($run->fresh()));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'node'], [$stored->status, $stored->failure]);
        $this->assertSame(0, $stored->steps()->count());
    }

    public function test_a_failed_play_that_finds_its_row_closed_answers_false_and_leaves_the_row()
    {
        $this->registry->node(new ClosureNode('closes', function () {
            Run::query()->where('status', 'running')->update(['status' => 'failed', 'failure' => 'limit', 'error' => 'The run was abandoned.']);

            throw new \RuntimeException('late');
        }));
        $run = $this->taken($this->simple('closes'));

        $this->assertFalse($this->interpreter()->play($run));

        $stored = $run->fresh();
        $this->assertSame(['failed', 'limit', 'The run was abandoned.'], [$stored->status, $stored->failure, $stored->error]);
    }

    // Fails without: the interpreter asking of waits only at an outcome that says wait; a run that reaches no wait makes no statement of waits
    public function test_a_run_that_reaches_no_wait_makes_no_statement_of_waits()
    {
        $named = [];
        DB::listen(function (QueryExecuted $query) use (&$named) {
            if (str_contains($query->sql, 'plexus_waits') || str_contains($query->sql, 'resumed_at')) {
                $named[] = $query->sql;
            }
        });

        $run = $this->interpreter()->run($this->simple(), ['text' => 'hi']);

        $this->assertSame('done', $run->status);
        $this->assertSame([], $named);
    }
}
