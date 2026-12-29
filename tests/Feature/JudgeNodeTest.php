<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

class JudgeNodeTest extends TestCase
{
    use RefreshDatabase;

    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
    }

    private function agentSays(string $text): AgentResult
    {
        return new AgentResult($text, null, [], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    private function judgeSays(string $verdict, string $reason = 'because'): AgentResult
    {
        return new AgentResult('', ['verdict' => $verdict, 'reason' => $reason], [], 'stop', new Usage('anthropic', 'judge-m', 7, 3));
    }

    private function fake(AgentResult ...$results): FakeCaller
    {
        $fake = new FakeCaller(...$results);
        $this->app->instance(Caller::class, $fake);

        return $fake;
    }

    private function graphArray(array $judge = [], array $agent = []): array
    {
        return [
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'write', 'type' => 'agent', 'config' => $agent + ['instructions' => 'Answer.']],
                ['id' => 'check', 'type' => 'judge', 'config' => $judge + ['rubric' => 'The reply is short.', 'feedback_for' => 'write']],
                ['id' => 'done', 'type' => 'output', 'config' => ['text' => '{{ nodes.write.text }}']],
                ['id' => 'fallback', 'type' => 'output', 'config' => ['text' => 'fallback']],
            ],
            'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'write'],
                ['from' => 'write', 'port' => 'out', 'to' => 'check'],
                ['from' => 'check', 'port' => 'pass', 'to' => 'done'],
                ['from' => 'check', 'port' => 'fail', 'to' => 'write'],
                ['from' => 'check', 'port' => 'exhausted', 'to' => 'fallback'],
            ],
        ];
    }

    private function play(array $judge = [], array $knowledge = [], array $agent = []): Run
    {
        $graph = Graph::fromArray($this->graphArray($judge, $agent), $this->registry);
        $version = Version::draft(Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']), $graph, $knowledge);

        return $this->app->make(Interpreter::class)->run($version, ['text' => 'How long?'], null, 'chat');
    }

    public function test_a_pass_goes_on_and_a_fail_goes_back_with_the_reason()
    {
        $fake = $this->fake(
            $this->agentSays('A1'),
            $this->judgeSays('fail', 'too wide'),
            $this->agentSays('A2'),
            $this->judgeSays('pass'),
        );

        $run = $this->play(['subject' => '{{ nodes.write.text }}']);

        $this->assertSame('done', $run->status);
        $this->assertSame('A2', $run->output['text']);
        // The user's turn, the refused reply, then the feedback as the new prompt: the roles alternate.
        $second = $fake->specs[2];
        $this->assertSame('That reply was not accepted: too wide Write the reply again.', $second->prompt);
        $this->assertSame([
            ['role' => 'user', 'text' => 'How long?'],
            ['role' => 'assistant', 'text' => 'A1'],
        ], $second->messages);
        $this->assertSame([], $fake->specs[0]->messages);
        $this->assertSame('How long?', $fake->specs[0]->prompt);

        $judge = $fake->specs[1];
        $this->assertSame("The input's text:\nHow long?\n\nThe reply to check:\nA1", $judge->prompt);
        $this->assertSame('The reply is short.', $judge->instructions);
        $this->assertSame([], $judge->messages);
        $this->assertSame([], $judge->tools);
        $this->assertSame(1, $judge->maxSteps);
        $this->assertSame(['pass', 'fail'], $judge->schema['properties']['verdict']['enum']);
        $this->assertSame(['verdict', 'reason'], $judge->schema['required']);
    }

    // Fails without: temperature: $this->temperature($config) (JudgeNode::run)
    public function test_the_spec_carries_the_temperature_the_model_takes()
    {
        config(['plexus.temperatures' => ['gpt-5.2' => 1]]);
        $fake = $this->fake($this->agentSays('A1'), $this->judgeSays('pass'));

        $this->play(['model' => 'gpt-5.2', 'temperature' => 0.7]);

        $this->assertSame(0.7, $fake->specs[1]->temperature);
    }

    // Fails without: the node handing on the answer of CallsTheModel::temperature, not its stored number
    public function test_a_temperature_the_model_does_not_take_is_not_carried_and_the_run_goes_on()
    {
        $fake = $this->fake($this->agentSays('A1'), $this->judgeSays('pass'));

        $run = $this->play(['model' => 'claude-opus-5-5', 'temperature' => 0.7]);

        $this->assertSame('done', $run->status);
        $this->assertNull($fake->specs[1]->temperature);
    }

    // Fails without: timeout: $this->timeout($config, $context) in the spec the judge builds
    public function test_the_spec_carries_the_nodes_timeout_or_what_is_left_of_the_run()
    {
        $fake = $this->fake($this->judgeSays('pass'), $this->judgeSays('pass'));

        foreach ([30 => 1000.0, 600 => 20.9] as $own => $left) {
            $context = new RunContext(['text' => 'How long?']);
            $context->deadline = microtime(true) + $left;
            $this->registry->nodeType('judge')->run(['rubric' => 'The reply is short.', 'timeout' => $own], $context);
        }

        $this->assertSame([30, 20], [$fake->specs[0]->timeout, $fake->specs[1]->timeout]);
    }

    public function test_a_judge_given_an_object_as_text_does_not_fail_the_run()
    {
        // Fails without: the (string) cast of an array raises a warning that becomes an ErrorException and the run fails as a node error.
        $fake = $this->fake($this->agentSays('A1'), $this->judgeSays('pass'));
        $graph = Graph::fromArray($this->graphArray(), $this->registry);
        $version = Version::draft(Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']), $graph, []);

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => ['a' => 1]], null, 'chat');

        $this->assertSame('{"a":1}', $fake->specs[0]->prompt);
        $this->assertSame("The input's text:\n{\"a\":1}\n\nThe reply to check:\nA1", $fake->specs[1]->prompt);
        $this->assertNotSame('error', $run->status);
    }

    public function test_the_judge_gives_its_prompt_and_not_its_rubric()
    {
        $this->fake($this->agentSays('A1'), $this->judgeSays('pass'));

        $run = $this->play(['subject' => '{{ nodes.write.text }}']);

        $input = $run->steps()->where('node_id', 'check')->first()->input;
        $this->assertSame(['prompt' => "The input's text:\nHow long?\n\nThe reply to check:\nA1"], $input);
        $this->assertStringNotContainsString('The reply is short.', json_encode($input));
    }

    public function test_a_retry_replays_the_prompt_the_agent_was_asked_not_the_template()
    {
        $fake = $this->fake(
            $this->agentSays('A1'),
            $this->judgeSays('fail', 'too wide'),
            $this->agentSays('A2'),
            $this->judgeSays('pass'),
        );

        // After the first pass, `last` is the judge's output, which has no text: rendering again would give ''.
        $run = $this->play(['subject' => '{{ nodes.write.text }}'], [], ['prompt' => '{{ last.text }}']);

        $this->assertSame('done', $run->status);
        $this->assertSame('How long?', $fake->specs[0]->prompt);
        $this->assertSame([['role' => 'user', 'text' => 'How long?'], ['role' => 'assistant', 'text' => 'A1']], $fake->specs[2]->messages);
    }

    public function test_the_feedback_is_used_once()
    {
        $fake = $this->fake(
            $this->agentSays('A1'),
            $this->judgeSays('fail', 'too wide'),
            $this->agentSays('A2'),
            $this->judgeSays('fail', 'too long'),
            $this->agentSays('A3'),
            $this->judgeSays('pass'),
        );

        $run = $this->play(['retries' => 2]);

        $this->assertSame('A3', $run->output['text']);
        $third = $fake->specs[4];
        $this->assertSame('That reply was not accepted: too long Write the reply again.', $third->prompt);
        $this->assertSame([['role' => 'user', 'text' => 'How long?'], ['role' => 'assistant', 'text' => 'A2']], $third->messages);
        $this->assertStringNotContainsString('too wide', json_encode([$third->messages, $third->prompt]));
        $this->assertStringNotContainsString('A1', json_encode([$third->messages, $third->prompt]));
    }

    public function test_a_cycle_back_through_the_judges_pass_port_is_refused()
    {
        $graph = $this->graphArray();
        $graph['edges'] = [
            ['from' => 'start', 'port' => 'out', 'to' => 'write'],
            ['from' => 'write', 'port' => 'out', 'to' => 'check'],
            ['from' => 'check', 'port' => 'pass', 'to' => 'write'],
            ['from' => 'check', 'port' => 'fail', 'to' => 'done'],
            ['from' => 'check', 'port' => 'exhausted', 'to' => 'fallback'],
        ];

        try {
            Graph::fromArray($graph, $this->registry);
            $this->fail('A loop through the pass port never ends and should be refused.');
        } catch (InvalidGraph $error) {
            $this->assertSame(['a cycle passes through no port that bounds it'], $error->problems());
        }
    }

    public function test_the_feedback_reaches_anthropic_as_alternating_turns_that_open_with_the_users()
    {
        config(['ai.providers.anthropic.key' => null]);
        $reply = fn (string $text) => [
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5-20261001',
            'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 20, 'output_tokens' => 5],
        ];
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($reply('A1'))
            ->push($reply('{"verdict":"fail","reason":"too wide"}'))
            ->push($reply('A2'))
            ->push($reply('{"verdict":"pass","reason":"short"}')),
        ]);
        $model = ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5'];
        $graph = $this->graphArray($model);
        $graph['nodes'][1]['config'] += $model;
        $version = Version::draft(Flow::create(['slug' => 'f', 'name' => 'F']), Graph::fromArray($graph, $this->registry));
        $thread = Thread::create(['flow_id' => $version->flow_id]);
        $thread->messages()->create(['role' => 'user', 'text' => 'Hello.']);
        $thread->messages()->create(['role' => 'assistant', 'text' => 'Hi.']);

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'How long?'], $thread, 'chat');

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertSame('A2', $run->output['text']);
        $bodies = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values();
        $this->assertCount(4, $bodies);
        $turns = fn (array $body) => array_map(fn (array $message) => [$message['role'], $message['content'][0]['text']], $body['messages']);
        $this->assertSame([['user', 'Hello.'], ['assistant', 'Hi.'], ['user', 'How long?']], $turns($bodies[0]));
        $this->assertSame([
            ['user', 'Hello.'],
            ['assistant', 'Hi.'],
            ['user', 'How long?'],
            ['assistant', 'A1'],
            ['user', 'That reply was not accepted: too wide Write the reply again.'],
        ], $turns($bodies[2]));
        foreach ($bodies as $body) {
            $roles = array_column($body['messages'], 'role');
            $this->assertSame('user', $roles[0]);
            foreach (array_slice($roles, 1) as $index => $role) {
                $this->assertNotSame($roles[$index], $role, 'Two turns of one role follow each other.');
            }
        }
    }

    public function test_after_its_retries_a_judge_leaves_by_exhausted()
    {
        $fake = $this->fake(
            $this->agentSays('A1'),
            $this->judgeSays('fail', 'one'),
            $this->agentSays('A2'),
            $this->judgeSays('fail', 'two'),
        );

        $run = $this->play(['retries' => 1]);

        $this->assertSame('done', $run->status);
        $this->assertSame('fallback', $run->output['text']);
        $this->assertCount(4, $fake->specs);
        $this->assertSame(['fail', 'exhausted'], $run->steps()->where('node_id', 'check')->orderBy('sequence')->pluck('port')->all());
        $this->assertSame(2, $run->steps()->where('node_id', 'check')->reorder('sequence', 'desc')->first()->output['attempt']);
    }

    public function test_a_judges_pass_is_not_counted_as_a_visit()
    {
        // Fails without: visits.<id> was raised on every verdict, so a judge that passed on the first lap had
        // used up its retry by the second and its first fail there was exhausted.
        $fake = $this->fake(
            $this->agentSays('A1'),
            $this->judgeSays('pass'),   // judge1, lap 1
            $this->judgeSays('fail'),   // judge2, lap 1
            $this->agentSays('A2'),
            $this->judgeSays('fail'),   // judge1, lap 2: its first fail
            $this->agentSays('A3'),
            $this->judgeSays('pass'),
            $this->judgeSays('pass'),
        );
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'write', 'type' => 'agent', 'config' => ['instructions' => 'Answer.']],
                ['id' => 'judge1', 'type' => 'judge', 'config' => ['rubric' => 'R1', 'retries' => 1]],
                ['id' => 'judge2', 'type' => 'judge', 'config' => ['rubric' => 'R2', 'retries' => 1]],
                ['id' => 'done', 'type' => 'output', 'config' => ['text' => 'done']],
                ['id' => 'fallback', 'type' => 'output', 'config' => ['text' => 'fallback']],
            ],
            'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'write'],
                ['from' => 'write', 'port' => 'out', 'to' => 'judge1'],
                ['from' => 'judge1', 'port' => 'pass', 'to' => 'judge2'],
                ['from' => 'judge1', 'port' => 'fail', 'to' => 'write'],
                ['from' => 'judge1', 'port' => 'exhausted', 'to' => 'fallback'],
                ['from' => 'judge2', 'port' => 'pass', 'to' => 'done'],
                ['from' => 'judge2', 'port' => 'fail', 'to' => 'write'],
                ['from' => 'judge2', 'port' => 'exhausted', 'to' => 'fallback'],
            ],
        ], $this->registry);
        $version = Version::draft(Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']), $graph, []);

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'q'], null, 'chat');

        $this->assertSame('done', $run->status);
        $this->assertSame('done', $run->output['text']);
        $this->assertSame(['pass', 'fail', 'pass'], $run->steps()->where('node_id', 'judge1')->orderBy('sequence')->pluck('port')->all());
    }

    public function test_the_news_shape_counts_as_before()
    {
        // Fails without: (guards the shape agent -> judge -(fail)-> agent: two fails still end in exhausted).
        $fake = $this->fake(
            $this->agentSays('A1'),
            $this->judgeSays('fail', 'one'),
            $this->agentSays('A2'),
            $this->judgeSays('fail', 'two'),
        );

        $run = $this->play(['retries' => 1]);

        $this->assertSame('fallback', $run->output['text']);
        $this->assertCount(4, $fake->specs);
        $this->assertSame(['fail', 'exhausted'], $run->steps()->where('node_id', 'check')->orderBy('sequence')->pluck('port')->all());
        $this->assertSame([1, 2], $run->steps()->where('node_id', 'check')->orderBy('sequence')->get()->map(fn ($s) => $s->output['attempt'])->all());
    }

    public function test_no_retries_means_the_first_fail_is_exhausted()
    {
        $fake = $this->fake($this->agentSays('A1'), $this->judgeSays('fail'));

        $run = $this->play(['retries' => 0]);

        $this->assertSame('fallback', $run->output['text']);
        $this->assertCount(2, $fake->specs);
    }

    public function test_a_judge_that_gives_no_verdict_fails_the_run()
    {
        $this->fake(
            $this->agentSays('A1'),
            $this->agentSays('looks fine to me'),
        );

        $run = $this->play();

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('The judge gave no verdict.', $run->error);
        $step = $run->steps()->where('node_id', 'check')->first();
        $this->assertSame(10, $step->input_tokens);
    }

    public function test_a_verdict_that_is_neither_pass_nor_fail_and_an_errored_call_fail_the_run()
    {
        $this->fake($this->agentSays('A1'), $this->judgeSays('maybe'));
        $this->assertSame('failed', $this->play()->status);

        $this->fake($this->agentSays('A1'), new AgentResult('Overloaded.', null, [], 'error', new Usage('anthropic', 'judge-m', 4, 0)));
        $run = $this->play();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('Overloaded.', $run->error);
    }

    public function test_the_judges_calls_are_steps_with_their_own_usage()
    {
        $this->fake($this->agentSays('A1'), $this->judgeSays('pass'));

        $run = $this->play();

        $step = $run->steps()->where('node_id', 'check')->first();
        $this->assertSame('judge', $step->type);
        $this->assertSame('pass', $step->port);
        $this->assertSame('judge-m', $step->model);
        $this->assertSame(7, $step->input_tokens);
        $this->assertSame(3, $step->output_tokens);
        $this->assertSameStored(['verdict' => 'pass', 'reason' => 'because', 'attempt' => 1], $step->output);
    }

    public function test_the_judge_reads_its_knowledge_like_an_agent()
    {
        $fake = $this->fake($this->agentSays('A1'), $this->judgeSays('pass'));

        $this->play(['knowledge' => ['site']], ['site' => ['documents' => [['name' => 'A.txt', 'text' => 'alpha']]]]);

        $this->assertSame("The reply is short.\n\n=== A.txt ===\nalpha", $fake->specs[1]->instructions);
    }

    public function test_a_cycle_through_a_judge_is_a_valid_graph_and_feedback_for_must_name_an_agent()
    {
        $this->assertNotNull(Graph::fromArray($this->graphArray(), $this->registry));

        foreach (['done', 'nobody'] as $target) {
            try {
                Graph::fromArray($this->graphArray(['feedback_for' => $target]), $this->registry);
                $this->fail('The graph should have been refused.');
            } catch (InvalidGraph $error) {
                $this->assertSame(['check: feedback_for must be the id of an agent node'], $error->problems());
            }
        }
    }

    public function test_the_config_names_its_problems()
    {
        $node = $this->registry->nodeType('judge');

        $this->assertTrue($node->callsModel());
        $this->assertSame(['fail'], $node->bounds());
        $this->assertSame(['pass', 'fail', 'exhausted'], $node->ports([]));
        $this->assertSame([], $node->problems(['rubric' => 'x', 'retries' => 5, 'subject' => '{{ last.text }}', 'knowledge' => ['site']]));
        $this->assertNotSame([], $node->problems([]));
        $this->assertNotSame([], $node->problems(['rubric' => ' ']));
        $this->assertNotSame([], $node->problems(['rubric' => 'x', 'retries' => 6]));
        $this->assertNotSame([], $node->problems(['rubric' => 'x', 'retries' => -1]));
        $this->assertNotSame([], $node->problems(['rubric' => 'x', 'retries' => 'two']));
        $this->assertNotSame([], $node->problems(['rubric' => 'x', 'subject' => 3]));
        $this->assertNotSame([], $node->problems(['rubric' => 'x', 'knowledge' => 'site']));
    }

    public function test_a_config_of_the_wrong_type_is_a_named_problem()
    {
        $node = $this->registry->nodeType('judge');
        $valid = ['rubric' => 'x', 'provider' => 'anthropic', 'model' => 'm1', 'options' => ['effort' => 'low'], 'max_tokens' => 10];

        $this->assertSame([], $node->problems($valid));
        foreach ([
            ['provider', 5, 'provider must be a string'],
            ['model', false, 'model must be a string'],
            ['options', 'low', 'options must be an object'],
            ['max_tokens', -1, 'max_tokens must be a positive whole number'],
        ] as [$key, $value, $problem]) {
            $this->assertSame([$problem], $node->problems([$key => $value] + $valid), $key);
        }
    }
}
