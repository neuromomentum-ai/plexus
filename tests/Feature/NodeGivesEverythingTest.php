<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Guards;
use NeuroMomentum\Plexus\Nodes\Answer;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\WaitAnswer;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\TestCase;

class NodeGivesEverythingTest extends TestCase
{
    use CallingFlow;
    use RefreshDatabase;

    private const STOPS = ['refused', 'cut'];

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    private function node(string $type): Node
    {
        return $this->registry()->nodeType($type);
    }

    private function fake(AgentResult ...$results): void
    {
        $this->app->instance(Caller::class, new FakeCaller(...$results));
    }

    private function reply(string $text, ?array $structured, string $finish, ?int $turns = null): AgentResult
    {
        return new AgentResult($text, $structured, [], $finish, new Usage('anthropic', 'm1', 10, 5), $turns);
    }

    private function context(string $nodeId, array $input = ['text' => 'hi']): RunContext
    {
        $context = new RunContext($input);
        $context->nodeId = $nodeId;
        $context->put('before', ['text' => 'A reply.']);

        return $context;
    }

    private function answer(string $answer): Answer
    {
        return new Answer($answer, 'A note.', 'ann', CarbonImmutable::now(), 1, CarbonImmutable::now()->addHour());
    }

    /** Fails, naming the key, where a top-level key of the output is not the first part of a path the type gives. */
    private function assertGiven(Node $type, array $config, Outcome $outcome, string $port): void
    {
        $this->assertSame($port, $outcome->port);
        $given = $type->gives($config);
        $this->assertNotNull($given, "{$type->type()} says nothing of what it gives.");
        $firsts = array_map(fn (array $row) => explode('.', $row['path'])[0], $given);
        foreach (array_keys($outcome->output) as $key) {
            $this->assertContains((string) $key, $firsts, "{$type->type()} puts out {$key} by {$port}, and gives() does not name it.");
        }
    }

    // Fails without: AgentNode::gives() naming text, structured, tool_calls, finish and turns.
    public function test_an_agent_gives_what_it_puts_out_by_every_port()
    {
        $agent = $this->node('agent');
        $config = ['instructions' => 'Answer.', 'stops' => self::STOPS];
        $this->fake(
            $this->reply('Words.', null, 'stop'),
            $this->reply('Words.', null, 'stop', 2),
            $this->reply('', null, 'content_filter', 1),
            $this->reply(' ', null, 'length', 1),
        );

        $this->assertGiven($agent, $config, $agent->run($config, $this->context('ask')), 'out');
        $this->assertGiven($agent, $config, $agent->run($config, $this->context('ask')), 'out');
        $this->assertGiven($agent, $config, $agent->run($config, $this->context('ask')), 'refused');
        $this->assertGiven($agent, $config, $agent->run($config, $this->context('ask')), 'cut');
    }

    // Fails without: ClassifyNode::gives() naming each class, the reason, and the text and finish of a stop.
    public function test_a_classify_node_gives_what_it_puts_out_by_every_port()
    {
        $classify = $this->node('classify');
        $config = ['classes' => ['topic' => ['labels' => ['bill' => 'A bill.', 'other' => 'Anything else.']]], 'stops' => self::STOPS];
        $this->fake(
            $this->reply('', ['reason' => 'It asks to pay.', 'topic' => 'bill'], 'stop'),
            $this->reply('', null, 'content_filter'),
            $this->reply('', null, 'length'),
        );

        $this->assertGiven($classify, $config, $classify->run($config, $this->context('sort')), 'bill');
        $this->assertGiven($classify, $config, $classify->run($config, $this->context('sort')), 'refused');
        $this->assertGiven($classify, $config, $classify->run($config, $this->context('sort')), 'cut');
    }

    // Fails without: JudgeNode::gives() naming verdict, reason and attempt.
    public function test_a_judge_gives_what_it_puts_out_by_every_port()
    {
        $judge = $this->node('judge');
        $config = ['rubric' => 'Be kind.'];
        $verdict = fn (string $verdict) => $this->reply('', ['verdict' => $verdict, 'reason' => 'Because.'], 'stop');
        $this->fake($verdict('pass'), $verdict('fail'), $verdict('fail'));

        $this->assertGiven($judge, $config, $judge->run($config, $this->context('check')), 'pass');
        $this->assertGiven($judge, $config, $judge->run($config, $this->context('check')), 'fail');
        $this->assertGiven($judge, ['retries' => 0] + $config, $judge->run(['retries' => 0] + $config, $this->context('check')), 'exhausted');
    }

    // Fails without: the gives() of a guard, a tool and an output, the output's naming each name of its data.
    public function test_a_guard_a_tool_and_an_output_give_what_they_put_out()
    {
        $this->registry()->guard('not_empty', Guards::notEmpty(...), ['fallback']);
        $this->registry()->tool('lookup', LookupTool::class);
        $guard = ['use' => 'not_empty', 'fallback' => 'Nothing.'];
        $tool = ['tool' => 'lookup', 'arguments' => ['q' => '{{ input.text }}']];
        $output = ['data' => ['title' => '{{ last.text }}', 'link' => 'https://example.com']];

        $this->assertGiven($this->node('guard'), $guard, $this->node('guard')->run($guard, $this->context('clean')), 'out');
        $this->assertGiven($this->node('tool'), $tool, $this->node('tool')->run($tool, $this->context('find')), 'out');
        $this->assertGiven($this->node('output'), $output, $this->node('output')->run($output, $this->context('reply')), '');
    }

    // Fails without: FailNode::gives() naming its message.
    public function test_a_step_that_ends_the_run_gives_its_message()
    {
        $fail = $this->node('fail');
        $config = ['message' => 'No news about {{ input.text }}.'];

        $this->assertGiven($fail, $config, $fail->run($config, $this->context('give_up')), '');
    }

    // Fails without: SubflowNode::gives() naming the run, its output, its failure and its error.
    public function test_a_sub_flow_node_gives_what_it_puts_out_by_every_port()
    {
        $calls = [
            'out' => [[], null],
            'failed' => [[], fn () => throw new \RuntimeException('No paper.')],
            'refused' => [['input' => [['name' => 'order', 'type' => 'integer', 'required' => true]]], null],
        ];

        foreach ($calls as $port => [$config, $does]) {
            $this->customerNote($config, $does);
            $this->thanks(['order' => 'seven']);
            $step = $this->thank()->steps()->where('node_id', 'note')->sole();

            $this->assertGiven($this->node('subflow'), ['flow' => 'customer-note'], new Outcome($step->port, $step->output), $port);
        }
    }

    // Fails without: ApprovalNode::gives() and DelayNode::gives() naming every key their resume() puts out.
    public function test_an_approval_and_a_delay_give_what_they_resume_with()
    {
        $approval = $this->node('approval');
        $config = ['question' => 'Send it?', 'show' => '{{ last.text }}'];
        $exhausted = ['rounds' => 0] + $config;
        $delay = $this->node('delay');

        $this->assertGiven($approval, $config, $approval->resume($config, $this->context('ok'), $this->answer(WaitAnswer::YES)), 'yes');
        $this->assertGiven($approval, $config, $approval->resume($config, $this->context('ok'), $this->answer(WaitAnswer::NO)), 'no');
        $this->assertGiven($approval, $config, $approval->resume($config, $this->context('ok'), $this->answer(WaitAnswer::NONE)), 'none');
        $this->assertGiven($approval, $exhausted, $approval->resume($exhausted, $this->context('ok'), $this->answer(WaitAnswer::NO)), 'exhausted');
        $this->assertGiven($delay, ['for' => '1 hour'], $delay->resume(['for' => '1 hour'], $this->context('wait'), $this->answer(WaitAnswer::PASSED)), 'out');
    }

    // Fails without: ConditionNode::gives() answering [], which says it puts out nothing.
    public function test_a_condition_gives_nothing_and_puts_out_nothing()
    {
        $condition = $this->node('condition');
        $config = ['cases' => [['port' => 'hi', 'path' => 'input.text', 'equals' => 'hi']]];

        $this->assertSame([], $condition->gives($config));
        $this->assertGiven($condition, $config, $condition->run($config, $this->context('route')), 'hi');
        $this->assertGiven($condition, $config, $condition->run($config, $this->context('route', ['text' => 'bye'])), 'else');
    }

    // Fails without: each trigger's gives() naming every key of the input a run of it is started with.
    public function test_each_trigger_gives_the_input_it_is_started_with()
    {
        $this->registry()->record('order', 'App\\Order', ['id' => 'integer', 'status' => 'string']);
        $this->registry()->event('paid', 'App\\Paid', fn () => [], holds: ['total' => 'number']);
        $this->registry()->mailbox('support');
        $list = ['input' => [['name' => 'order', 'type' => 'integer'], ['name' => 'note', 'type' => 'string']]];
        $listed = ['order' => 7, 'note' => 'Soon.'];
        $starts = [
            ['trigger.manual', $list, $listed],
            ['trigger.webhook', $list, $listed],
            ['trigger.schedule', $list, $listed],
            ['trigger.chat', $list, ['text' => 'hi'] + $listed],
            ['trigger.record', ['record' => 'order', 'on' => ['updated']], [
                'record' => 'order',
                'event' => 'updated',
                'key' => '7',
                'fields' => ['id' => 7, 'status' => 'paid'],
                'changed' => ['status'],
            ]],
            ['trigger.event', ['event' => 'paid'], ['event' => 'paid', 'fields' => ['total' => 12.5]]],
            ['trigger.flow', ['flow' => 'orders', 'on' => ['done'], 'fields' => ['order.id']], ['flow' => 'orders', 'run' => 7, 'status' => 'done', 'failure' => null, 'fields' => ['order' => ['id' => 7]]]],
            ['trigger.mail', ['mailbox' => 'support'], [
                'mailbox' => 'support',
                'fields' => ['from' => 'ann@example.com', 'to' => 'support@example.com', 'subject' => 'Invoice', 'text' => 'Hello'],
            ]],
        ];

        foreach ($starts as [$type, $config, $input]) {
            $outcome = $this->node($type)->run($config, new RunContext($input));
            $this->assertSame($input, $outcome->output);
            $this->assertGiven($this->node($type), $config, $outcome, 'out');
        }
    }
}
