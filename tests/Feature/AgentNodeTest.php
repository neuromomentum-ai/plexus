<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\AgentNode;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\WatchesTheLibrary;
use NeuroMomentum\Plexus\Tests\TestCase;

class AgentNodeTest extends TestCase
{
    use RefreshDatabase;
    use WatchesTheLibrary;

    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
    }

    private function answer(string $text = 'ok', ?array $structured = null, array $toolCalls = [], string $finish = 'stop'): AgentResult
    {
        return new AgentResult($text, $structured, $toolCalls, $finish, new Usage('anthropic', 'm1', 10, 5));
    }

    private function fake(AgentResult|\Closure ...$results): FakeCaller
    {
        $fake = new FakeCaller(...$results);
        $this->app->instance(Caller::class, $fake);

        return $fake;
    }

    private function node(): AgentNode
    {
        return $this->registry->nodeType('agent');
    }

    private function context(array $input = ['text' => 'hi'], ?Version $version = null, ?Thread $thread = null): RunContext
    {
        $context = new RunContext($input);
        $context->version = $version;
        $context->thread = $thread;

        return $context;
    }

    private function flow(): Flow
    {
        return Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']);
    }

    private function versionWith(array $knowledge): Version
    {
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.manual']],
            'edges' => [],
        ], $this->registry);

        return Version::draft($this->flow(), $graph, $knowledge);
    }

    private function play(array $config, array $input, ?Thread $thread = null, ?array $knowledge = null): Run
    {
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.chat'], ['id' => 'ask', 'type' => 'agent', 'config' => $config]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->registry);
        $version = Version::draft($this->flow(), $graph, $knowledge ?? ['site' => ['documents' => [['name' => 'A.txt', 'text' => 'KNOWLEDGE TEXT']]]]);

        return $this->app->make(Interpreter::class)->run($version, $input, $thread, 'chat');
    }

    private function threadWithMessages(): Thread
    {
        $thread = Thread::create(['flow_id' => $this->flow()->getKey()]);
        $thread->messages()->create(['role' => 'user', 'text' => 'one']);
        $thread->messages()->create(['role' => 'assistant', 'text' => 'two']);

        return $thread;
    }

    public function test_the_spec_carries_the_instructions_then_every_document_and_the_rendered_prompt()
    {
        $fake = $this->fake($this->answer());
        $version = $this->versionWith(['site' => ['documents' => [
            ['name' => 'A.txt', 'text' => 'alpha'],
            ['name' => 'B.txt', 'text' => 'beta'],
        ]]]);

        $this->node()->run([
            'instructions' => 'Be brief.',
            'knowledge' => ['site'],
            'prompt' => 'say {{ input.text }}',
            'provider' => 'anthropic',
            'model' => 'm1',
            'max_tokens' => 300,
            'max_steps' => 4,
            'options' => ['effort' => 'low'],
        ], $this->context(['text' => 'hi'], $version));

        $spec = $fake->specs[0];
        $this->assertSame("Be brief.\n\n=== A.txt ===\nalpha\n\n=== B.txt ===\nbeta", $spec->instructions);
        $this->assertSame('say hi', $spec->prompt);
        $this->assertSame('anthropic', $spec->provider);
        $this->assertSame('m1', $spec->model);
        $this->assertSame(300, $spec->maxTokens);
        $this->assertSame(4, $spec->maxSteps);
        $this->assertSame(['effort' => 'low'], $spec->options);
    }

    // Fails without: temperature: $this->temperature($config) (AgentNode::run)
    public function test_the_spec_carries_the_temperature_the_model_takes()
    {
        config(['plexus.temperatures' => ['gpt-5.2' => 1]]);
        $fake = $this->fake($this->answer());

        $this->node()->run(['instructions' => 'x', 'model' => 'gpt-5.2', 'temperature' => 0.7], $this->context());

        $this->assertSame(0.7, $fake->specs[0]->temperature);
    }

    // Fails without: the node handing on the answer of CallsTheModel::temperature, not its stored number
    public function test_a_temperature_the_model_does_not_take_is_not_carried_and_the_run_goes_on()
    {
        $fake = $this->fake($this->answer());

        $outcome = $this->node()->run(['instructions' => 'x', 'model' => 'claude-opus-5-5', 'temperature' => 0.7], $this->context());

        $this->assertSame('out', $outcome->port);
        $this->assertNull($fake->specs[0]->temperature);
    }

    // Fails without: options: $config['options'] ?? null handed to the catalog (CallsTheModel::temperature)
    public function test_a_temperature_is_not_carried_to_a_model_of_the_sdk_set_to_think_and_the_run_goes_on()
    {
        $fake = $this->fake($this->answer());

        $outcome = $this->node()->run([
            'instructions' => 'x',
            'model' => 'claude-haiku-4-5',
            'temperature' => 0.7,
            'options' => ['thinking' => ['type' => 'enabled', 'budget_tokens' => 2048]],
        ], $this->context());

        $this->assertSame('out', $outcome->port);
        $this->assertNull($fake->specs[0]->temperature);
    }

    // Fails without: ModelCatalog::highest() answering a model turned off as any other
    public function test_a_model_turned_off_still_gets_its_temperature()
    {
        CatalogModel::create(['model' => 'gpt-5.2', 'provider' => 'openai', 'temperature' => 1.2, 'added' => true, 'off' => true, 'via' => 'dashboard']);
        $fake = $this->fake($this->answer());

        $this->node()->run(['instructions' => 'x', 'model' => 'gpt-5.2', 'temperature' => 1.1], $this->context());

        $this->assertSame(1.1, $fake->specs[0]->temperature);
    }

    /** A copy of the library and a version's own base of the same documents are told to a model alike, and the run reads no table of the library. */
    public function test_a_run_reads_its_version_alone_and_a_library_copy_is_told_as_a_base_of_the_versions_own()
    {
        $documents = [['name' => 'A.txt', 'text' => 'alpha'], ['name' => 'B.txt', 'text' => 'beta']];
        $config = ['instructions' => 'Be brief.', 'knowledge' => ['faq']];
        $flow = $this->flow();
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.chat'], ['id' => 'ask', 'type' => 'agent', 'config' => $config]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->registry);
        $copy = Version::draft($flow, $graph, ['faq' => ['driver' => 'in_context', 'library' => true, 'documents' => $documents]]);
        $own = Version::draft($flow, $graph, ['faq' => ['driver' => 'in_context', 'documents' => $documents]]);
        $this->assertNotSame($copy->hash, $own->hash);

        $fake = $this->fake($this->answer(), $this->answer());
        // Both runs are watched: a copy and an own base are played without a query on the library's tables.
        $reads = $this->queriesOnTheLibrary(function () use ($flow, $copy, $own) {
            $this->app->make(Plexus::class)->run($flow->slug, ['text' => 'hi'], null, $copy);
            $this->app->make(Plexus::class)->run($flow->slug, ['text' => 'hi'], null, $own);
        });

        $this->assertSame([], $reads);
        $this->assertSame($fake->specs[1]->instructions, $fake->specs[0]->instructions);
        $this->assertSame("Be brief.\n\n=== A.txt ===\nalpha\n\n=== B.txt ===\nbeta", $fake->specs[0]->instructions);
    }

    public function test_the_agent_gives_its_prompt_and_messages_and_not_its_instructions()
    {
        $this->fake($this->answer());
        $thread = $this->threadWithMessages();
        $config = ['instructions' => 'SECRET RULES', 'knowledge' => ['site'], 'history' => 'thread'];

        $run = $this->play($config, ['text' => 'hello'], $thread);

        $input = $run->steps()->where('node_id', 'ask')->first()->input;
        $this->assertSame('hello', $input['prompt']);
        $this->assertSame([['role' => 'user', 'text' => 'one'], ['role' => 'assistant', 'text' => 'two']], $input['messages']);
        $this->assertStringNotContainsString('SECRET RULES', json_encode($input));
        $this->assertStringNotContainsString('KNOWLEDGE TEXT', json_encode($input));
    }

    public function test_a_failed_model_call_keeps_the_prompt_on_its_step()
    {
        $this->fake($this->answer('', null, [], 'error'));

        $run = $this->play(['instructions' => 'x'], ['text' => 'hello']);

        $this->assertSame('failed', $run->status);
        $step = $run->steps()->where('node_id', 'ask')->first();
        $this->assertNotNull($step->error);
        $this->assertSame(['prompt' => 'hello', 'messages' => []], $step->input);
    }

    public function test_the_default_prompt_is_the_input_text()
    {
        $fake = $this->fake($this->answer());

        $this->node()->run(['instructions' => 'x'], $this->context());

        $this->assertSame('hi', $fake->specs[0]->prompt);
        $this->assertSame(1, $fake->specs[0]->maxSteps);
    }

    public function test_the_threads_messages_are_the_history_and_none_means_none()
    {
        $fake = $this->fake($this->answer(), $this->answer(), $this->answer());
        $thread = $this->threadWithMessages();

        $this->node()->run(['instructions' => 'x'], $this->context(thread: $thread));
        $this->node()->run(['instructions' => 'x', 'history' => 'none'], $this->context(thread: $thread));
        $this->node()->run(['instructions' => 'x'], $this->context());

        $this->assertSame([
            ['role' => 'user', 'text' => 'one'],
            ['role' => 'assistant', 'text' => 'two'],
        ], $fake->specs[0]->messages);
        $this->assertSame([], $fake->specs[1]->messages);
        $this->assertSame([], $fake->specs[2]->messages);
    }

    public function test_a_registered_history_builder_replaces_the_threads_own()
    {
        $this->registry->history('last_only', fn (Thread $thread, RunContext $context) => [['role' => 'user', 'text' => 'only']]);
        $fake = $this->fake($this->answer());

        $this->node()->run(['instructions' => 'x', 'history' => 'last_only'], $this->context(thread: $this->threadWithMessages()));

        $this->assertSame([['role' => 'user', 'text' => 'only']], $fake->specs[0]->messages);
    }

    public function test_the_result_becomes_the_nodes_output_and_its_usage_the_steps()
    {
        $calls = [['name' => 'lookup', 'arguments' => ['q' => 'a'], 'result' => 'r']];
        $this->fake($this->answer('words', ['kind' => 'decline'], $calls, 'tool_calls'));

        $outcome = $this->node()->run(['instructions' => 'x'], $this->context());

        $this->assertSame('out', $outcome->port);
        $this->assertSame(['text' => 'words', 'structured' => ['kind' => 'decline'], 'tool_calls' => $calls, 'finish' => 'tool_calls'], $outcome->output);
        $this->assertSame('m1', $outcome->usage->model);
        $this->assertSame(10, $outcome->usage->input);

        $context = $this->context();
        $context->put('decide', $outcome->output);
        $this->assertSame('decline', $context->get('nodes.decide.structured.kind'));
    }

    public function test_structure_asked_for_and_not_given_fails_the_step_unless_a_tool_was_called()
    {
        $calls = [['name' => 'send', 'arguments' => [], 'result' => 'sent']];
        $this->fake($this->answer('plain'), $this->answer('plain', null, $calls, 'tool_calls'));
        $config = ['instructions' => 'x', 'output' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]]];

        try {
            $this->node()->run($config, $this->context());
            $this->fail('The step should have failed.');
        } catch (AgentFailed $error) {
            $this->assertSame('The model did not answer in the structure the node asks for.', $error->getMessage());
        }

        $outcome = $this->node()->run($config, $this->context());
        $this->assertNull($outcome->output['structured']);
    }

    public function test_a_finish_of_error_fails_the_step()
    {
        $this->fake($this->answer('', null, [], 'error'));

        try {
            $this->node()->run(['instructions' => 'x'], $this->context());
            $this->fail('The step should have failed.');
        } catch (AgentFailed $error) {
            $this->assertSame('The model call ended in an error.', $error->getMessage());
        }
    }

    public function test_a_failed_call_carries_the_sdks_message_and_the_tokens_it_spent()
    {
        $spent = new Usage('anthropic', 'm1', 10, 5);
        $this->fake(
            new AgentResult('Overloaded.', null, [], 'error', $spent),
            new AgentResult('plain', null, [], 'stop', $spent),
        );

        try {
            $this->node()->run(['instructions' => 'x'], $this->context());
            $this->fail('The step should have failed.');
        } catch (AgentFailed $error) {
            $this->assertSame('The model call ended in an error: Overloaded.', $error->getMessage());
            $this->assertSame($spent, $error->usage);
        }

        try {
            $this->node()->run(['instructions' => 'x', 'output' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]]], $this->context());
            $this->fail('The step should have failed.');
        } catch (AgentFailed $error) {
            $this->assertSame($spent, $error->usage);
        }
    }

    public function test_the_config_names_its_problems()
    {
        $node = $this->node();
        $this->registry->tool('lookup', fn () => 'x');

        $this->assertTrue($node->callsModel());
        $this->assertSame(['out'], $node->ports([]));
        $this->assertSame([], $node->problems(['instructions' => 'x', 'tools' => ['lookup'], 'history' => 'thread', 'output' => ['type' => 'object', 'properties' => ['kind' => ['type' => 'string']]]]));
        $this->assertNotSame([], $node->problems([]));
        $this->assertNotSame([], $node->problems(['instructions' => '']));
        $this->assertNotSame([], $node->problems(['instructions' => 'x', 'history' => 'nope']));
        $this->assertNotSame([], $node->problems(['instructions' => 'x', 'tools' => ['ghost']]));
        $this->assertNotSame([], $node->problems(['instructions' => 'x', 'output' => ['type' => 'string']]));
        $this->assertNotSame([], $node->problems(['instructions' => 'x', 'output' => 'schema']));
        // An object with no properties would be sent unstructured and fail every run after a paid call.
        $this->assertNotSame([], $node->problems(['instructions' => 'x', 'output' => ['type' => 'object']]));
        $this->assertNotSame([], $node->problems(['instructions' => 'x', 'output' => ['type' => 'object', 'properties' => []]]));
        $this->assertNotSame([], $node->problems(['instructions' => 'x', 'output' => ['type' => 'object', 'properties' => 'kind']]));
    }

    public function test_the_registry_resolves_tools_histories_and_sources_by_name()
    {
        $this->registry->tool('b', 'ClassB');
        $this->registry->tool('a', $closure = fn () => 1);
        $this->registry->source('docs', fn () => [['name' => 'n', 'text' => 't']]);

        $this->assertSame(['a', 'b'], $this->registry->tools());
        $this->assertTrue($this->registry->hasTool('a'));
        $this->assertSame($closure, $this->registry->resolveTool('a'));
        $this->assertSame([['name' => 'n', 'text' => 't']], $this->registry->documents('docs'));
        $this->assertTrue($this->registry->hasHistory('thread'));

        foreach ([
            fn () => $this->registry->resolveTool('zzz'),
            fn () => $this->registry->resolveHistory('zzz'),
            fn () => $this->registry->documents('zzz'),
        ] as $resolve) {
            try {
                $resolve();
                $this->fail('An unknown name should throw.');
            } catch (\OutOfBoundsException $error) {
                $this->assertStringContainsString('zzz', $error->getMessage());
            }
        }
    }

    public function test_a_version_is_not_drafted_for_a_node_that_names_knowledge_it_does_not_hold()
    {
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'decide', 'type' => 'agent', 'config' => ['instructions' => 'x', 'knowledge' => ['site']]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'decide']],
        ], $this->registry);
        $flow = $this->flow();

        try {
            Version::draft($flow, $graph, ['other' => ['documents' => []]]);
            $this->fail('draft() should have refused.');
        } catch (InvalidGraph $error) {
            $this->assertSame(['decide: knowledge "site" is not in this version.'], $error->problems());
        }

        $this->assertSame(0, $flow->versions()->count());
        $this->assertSame(1, Version::draft($flow, $graph, ['site' => ['documents' => []]])->number);
    }

    public function test_decide_then_act_runs_end_to_end()
    {
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'decide', 'type' => 'agent', 'config' => [
                    'instructions' => 'Decide whether to answer.',
                    'output' => ['type' => 'object', 'properties' => [
                        'kind' => ['type' => 'string', 'enum' => ['answer', 'decline']],
                        'lang' => ['type' => 'string'],
                        'text' => ['type' => 'string'],
                    ], 'required' => ['kind', 'lang', 'text']],
                ]],
                ['id' => 'route', 'type' => 'condition', 'config' => ['cases' => [
                    ['port' => 'declined', 'path' => 'nodes.decide.structured.kind', 'equals' => 'decline'],
                ]]],
                ['id' => 'declined', 'type' => 'output', 'config' => ['text' => 'I cannot help with that.']],
                ['id' => 'answered', 'type' => 'output', 'config' => ['text' => '{{ nodes.decide.structured.text }}']],
            ],
            'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'decide'],
                ['from' => 'decide', 'port' => 'out', 'to' => 'route'],
                ['from' => 'route', 'port' => 'declined', 'to' => 'declined'],
                ['from' => 'route', 'port' => 'else', 'to' => 'answered'],
            ],
        ], $this->registry);
        $version = Version::draft($this->flow(), $graph);
        $thread = Thread::create(['flow_id' => $version->flow_id]);
        $fake = $this->fake(
            $this->answer('', ['kind' => 'decline', 'lang' => 'en', 'text' => 'no']),
            $this->answer('', ['kind' => 'answer', 'lang' => 'en', 'text' => 'Two weeks.']),
        );
        $interpreter = $this->app->make(Interpreter::class);

        $first = $interpreter->run($version, ['text' => 'Tell me a joke'], $thread, 'chat');
        $second = $interpreter->run($version, ['text' => 'How long is the trial?'], $thread, 'chat');

        $this->assertSame('done', $first->status);
        $this->assertSame('I cannot help with that.', $first->output['text']);
        $this->assertSame('Two weeks.', $second->output['text']);
        $this->assertSame(4, $thread->messages()->count());
        $this->assertSame([], $fake->specs[0]->messages);
        $this->assertCount(2, $fake->specs[1]->messages);
    }

    public function test_a_fake_caller_with_nothing_queued_refuses_to_answer()
    {
        $this->expectException(\LogicException::class);
        (new FakeCaller)->call(new AgentSpec(null, null, 'x', [], 'p'));
    }

    public function test_a_real_call_is_priced_by_the_model_the_flow_named()
    {
        config(['ai.providers.anthropic.key' => null, 'plexus.prices' => ['claude-haiku-5-5' => ['input' => 1, 'output' => 5]]]);
        Http::fake(['api.anthropic.com/*' => Http::response([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5-20261001',
            'content' => [['type' => 'text', 'text' => 'Hello.']], 'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 100],
        ])]);
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'x', 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5']],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->registry);

        $run = $this->app->make(Interpreter::class)->run(Version::draft($this->flow(), $graph), ['text' => 'hi']);

        $step = $run->steps()->where('node_id', 'ask')->first();
        $this->assertSame('claude-haiku-5-5-20261001', $step->model);
        $this->assertEqualsWithDelta(0.0015, (float) $step->cost_usd, 1e-9);
        $this->assertEqualsWithDelta(0.0015, (float) $run->cost_usd, 1e-9);
    }

    public function test_a_stored_versions_schema_reaches_the_model_in_the_order_its_author_listed()
    {
        config(['ai.providers.anthropic.key' => null]);
        Http::fake(['api.anthropic.com/*' => Http::response([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5-20261001',
            'content' => [['type' => 'text', 'text' => '{"kind":"answer","lang":"en","text":"Two weeks.","subject":""}']],
            'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 10],
        ])]);
        // The text before the subject, as a draft is written: a version stores the keys sorted, subject first.
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'decide', 'type' => 'agent', 'config' => [
                    'instructions' => 'x', 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5',
                    'output' => [
                        'type' => 'object',
                        'properties' => ['kind' => ['type' => 'string'], 'lang' => ['type' => 'string'], 'text' => ['type' => 'string'], 'subject' => ['type' => 'string']],
                        'required' => ['kind', 'lang', 'text', 'subject'],
                    ],
                ]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'decide']],
        ], $this->registry);
        $version = Version::draft($this->flow(), $graph)->fresh();

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'hi']);

        $this->assertSame('done', $run->status);
        $sent = Http::recorded()->last()[0]->data()['output_config']['format']['schema'];
        $this->assertSame(['kind', 'lang', 'text', 'subject'], array_keys($sent['properties']));
    }

    public function test_a_config_of_the_wrong_type_is_a_named_problem()
    {
        $node = $this->node();
        $valid = ['instructions' => 'x', 'provider' => 'anthropic', 'model' => 'm1', 'prompt' => 'p', 'options' => ['effort' => 'low'], 'max_tokens' => 1, 'max_steps' => 20];

        $this->assertSame([], $node->problems($valid));
        $this->assertSame([], $node->problems(['instructions' => 'x', 'options' => [], 'max_steps' => 1]));
        foreach ([
            ['provider', 5, 'provider must be a string'],
            ['model', ['m1'], 'model must be a string'],
            ['prompt', 3, 'prompt must be a template string'],
            ['options', 'low', 'options must be an object'],
            ['options', ['low'], 'options must be an object'],
            ['max_tokens', 0, 'max_tokens must be a positive whole number'],
            ['max_tokens', '300', 'max_tokens must be a positive whole number'],
            ['max_steps', 0, 'max_steps must be a whole number from 1 to 20'],
            ['max_steps', 21, 'max_steps must be a whole number from 1 to 20'],
            ['max_steps', 2.5, 'max_steps must be a whole number from 1 to 20'],
        ] as [$key, $value, $problem]) {
            $this->assertSame([$problem], $node->problems([$key => $value] + $valid), "{$key} = ".json_encode($value));
        }
    }

    private const SCHEMA = ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']];

    private function stopsFixture(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../fixtures/stops.json'), true);
    }

    public function test_a_refused_reply_leaves_by_refused_and_its_step_holds_the_usage_and_the_cost()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 5]]]);
        $this->fake($this->answer('I will not.', null, [], 'content_filter'));
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->stopsFixture());

        $run = $plexus->run('stops', ['text' => 'Something forbidden.'], null, $version);

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertSame('I cannot answer that.', $run->output['text']);
        $this->assertSame('refused', $run->output['ended_at']);
        $step = $run->steps()->where('node_id', 'answer')->first();
        $this->assertSame('refused', $step->port);
        $this->assertEquals(['text' => '', 'finish' => 'content_filter'], $step->output);
        $this->assertSame('m1', $step->model);
        $this->assertSame(10, $step->input_tokens);
        $this->assertSame(5, $step->output_tokens);
        $this->assertEqualsWithDelta(0.000035, (float) $step->cost_usd, 1e-12);
        $this->assertEqualsWithDelta(0.000035, (float) $run->cost_usd, 1e-12);
    }

    public function test_the_turns_a_caller_counted_are_in_the_nodes_output_and_no_key_when_it_counted_none()
    {
        $usage = new Usage('anthropic', 'm1', 10, 5);
        $this->fake(new AgentResult('words', null, [], 'stop', $usage, 2), new AgentResult('words', null, [], 'stop', $usage));

        $counted = $this->node()->run(['instructions' => 'x', 'max_steps' => 3], $this->context());
        $this->assertSame(['text' => 'words', 'structured' => null, 'tool_calls' => [], 'finish' => 'stop', 'turns' => 2], $counted->output);

        $context = $this->context();
        $context->put('ask', $counted->output);
        $this->assertSame(2, $context->get('nodes.ask.turns'));

        $uncounted = $this->node()->run(['instructions' => 'x', 'max_steps' => 3], $this->context());
        $this->assertSame(['text' => 'words', 'structured' => null, 'tool_calls' => [], 'finish' => 'stop'], $uncounted->output);
    }

    public function test_a_reply_that_leaves_by_a_stop_keeps_the_turns_its_caller_counted()
    {
        $usage = new Usage('anthropic', 'm1', 10, 5);
        $this->fake(new AgentResult('I will not.', null, [], 'content_filter', $usage, 1), new AgentResult('{"te', null, [], 'length', $usage, 2));
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->stopsFixture());

        $refused = $plexus->run('stops', ['text' => 'Something forbidden.'], null, $version);
        $this->assertSameStored(['text' => '', 'finish' => 'content_filter', 'turns' => 1], $refused->steps()->where('node_id', 'answer')->first()->output);

        $cut = $plexus->run('stops', ['text' => 'Tell me everything.'], null, $version);
        $this->assertSame('cut', $cut->steps()->where('node_id', 'answer')->first()->port);
        $this->assertSameStored(['text' => '', 'finish' => 'length', 'turns' => 2], $cut->steps()->where('node_id', 'answer')->first()->output);
    }

    public function test_a_reply_cut_short_with_no_structure_leaves_by_cut_and_one_that_still_gave_it_by_out()
    {
        $this->fake(
            $this->answer('{"te', null, [], 'length'),
            $this->answer('{"text":"Whole."}', ['text' => 'Whole.'], [], 'length'),
        );
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->stopsFixture());

        $cut = $plexus->run('stops', ['text' => 'Tell me everything.'], null, $version);
        $this->assertSame('done', $cut->status, (string) $cut->error);
        $this->assertSame('That answer ran too long. Please ask again.', $cut->output['text']);
        $step = $cut->steps()->where('node_id', 'answer')->first();
        $this->assertSame('cut', $step->port);
        $this->assertEquals(['text' => '', 'finish' => 'length'], $step->output);
        $this->assertSame(10, $step->input_tokens);

        $whole = $plexus->run('stops', ['text' => 'Tell me a little.'], null, $version);
        $this->assertSame('done', $whole->status, (string) $whole->error);
        $this->assertSame('Whole.', $whole->output['text']);
        $this->assertSame('out', $whole->steps()->where('node_id', 'answer')->first()->port);
    }

    public function test_without_stops_a_refusal_and_a_cut_off_with_no_structure_fail_the_step_as_structure()
    {
        $this->fake($this->answer('I will not.', null, [], 'content_filter'), $this->answer('{"te', null, [], 'length'));
        $config = ['instructions' => 'x', 'output' => self::SCHEMA];

        foreach (['a refusal', 'a cut-off'] as $what) {
            try {
                $this->node()->run($config, $this->context());
                $this->fail("{$what} should have failed the step.");
            } catch (AgentFailed $error) {
                $this->assertSame('structure', $error->kind, $what);
                $this->assertSame(10, $error->usage->input, $what);
            }
        }
    }

    public function test_a_stop_not_listed_is_not_taken_and_a_stop_listed_is_taken_only_for_its_own_finish()
    {
        $this->fake(
            $this->answer('', null, [], 'content_filter'),
            $this->answer('', null, [], 'length'),
            $this->answer('', null, [], 'stop'),
        );
        $node = $this->node();

        // Listing only cut leaves a refusal to fail the step.
        try {
            $node->run(['instructions' => 'x', 'output' => self::SCHEMA, 'stops' => ['cut']], $this->context());
            $this->fail('The refusal should have failed the step.');
        } catch (AgentFailed $error) {
            $this->assertSame('structure', $error->kind);
        }

        // Listing only refused leaves a cut-off to fail the step.
        try {
            $node->run(['instructions' => 'x', 'output' => self::SCHEMA, 'stops' => ['refused']], $this->context());
            $this->fail('The cut-off should have failed the step.');
        } catch (AgentFailed $error) {
            $this->assertSame('structure', $error->kind);
        }

        // A reply that simply gave no structure is neither: stops is not a default port.
        try {
            $node->run(['instructions' => 'x', 'output' => self::SCHEMA, 'stops' => ['refused', 'cut']], $this->context());
            $this->fail('A missing structure should have failed the step.');
        } catch (AgentFailed $error) {
            $this->assertSame('structure', $error->kind);
        }
    }

    public function test_without_a_schema_a_blank_reply_cut_short_leaves_by_cut_and_a_refusal_by_refused()
    {
        $this->fake(
            $this->answer('  ', null, [], 'length'),
            $this->answer('Half a sent', null, [], 'length'),
            $this->answer('Not this.', null, [], 'content_filter'),
            $this->answer('Not this.', null, [], 'content_filter'),
        );
        $node = $this->node();
        $config = ['instructions' => 'x', 'stops' => ['refused', 'cut']];

        $cut = $node->run($config, $this->context());
        $this->assertSame('cut', $cut->port);
        $this->assertSame(['text' => '', 'finish' => 'length'], $cut->output);
        $this->assertSame(10, $cut->usage->input);

        $this->assertSame('out', $node->run($config, $this->context())->port);

        $refused = $node->run($config, $this->context());
        $this->assertSame('refused', $refused->port);
        $this->assertSame(['text' => '', 'finish' => 'content_filter'], $refused->output);
        $this->assertSame(5, $refused->usage->output);

        // Without stops, a node with no schema leaves a refusal by out.
        $this->assertSame('out', $node->run(['instructions' => 'x'], $this->context())->port);
    }

    public function test_stops_adds_its_ports_names_what_it_does_not_know_and_bounds_nothing()
    {
        $node = $this->node();

        $this->assertSame(['out'], $node->ports([]));
        $this->assertSame(['out'], $node->ports(['stops' => []]));
        $this->assertSame(['out', 'refused'], $node->ports(['stops' => ['refused']]));
        $this->assertSame(['out', 'refused', 'cut'], $node->ports(['stops' => ['cut', 'refused']]));
        $this->assertSame([], $node->bounds());

        $this->assertSame([], $node->problems(['instructions' => 'x', 'stops' => ['refused', 'cut']]));
        $this->assertSame([], $node->problems(['instructions' => 'x', 'stops' => []]));
        $this->assertSame(['stops may hold only refused and cut, not "later"'], $node->problems(['instructions' => 'x', 'stops' => ['later']]));
        $this->assertSame(['stops may hold only refused and cut, not 5'], $node->problems(['instructions' => 'x', 'stops' => ['cut', 5]]));
        foreach (['refused', ['refused' => true], 5] as $wrong) {
            $this->assertSame(['stops must be a list of refused and cut'], $node->problems(['instructions' => 'x', 'stops' => $wrong]), json_encode($wrong));
        }

        // ports() runs on a config whose problems are still being named, so it never throws on one.
        foreach (['refused', 5, null, ['refused' => 'cut'], [['refused'], 5, 'cut']] as $wrong) {
            $ports = $node->ports(['stops' => $wrong]);
            $this->assertTrue(array_is_list($ports));
            $this->assertContains('out', $ports);
        }
    }
}
