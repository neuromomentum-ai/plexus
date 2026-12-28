<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\TextResponse;
use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Agents\LaravelAiCaller;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\TestCase;

class LaravelAiCallerTest extends TestCase
{
    private const DECIDE = [
        'type' => 'object',
        'properties' => [
            'kind' => ['type' => 'string', 'enum' => ['answer', 'decline']],
            'lang' => ['type' => 'string'],
            'text' => ['type' => 'string'],
        ],
        'required' => ['kind', 'lang', 'text'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // No key at all, so a request that escaped the fakes could not be billed to anyone.
        config(['ai.providers.anthropic.key' => null]);
        LookupTool::$calls = 0;
    }

    private function caller(): Caller
    {
        return $this->app->make(Caller::class);
    }

    private function spec(array $overrides = []): AgentSpec
    {
        return new AgentSpec(...array_merge([
            'provider' => 'anthropic',
            'model' => 'claude-haiku-5-5',
            'instructions' => 'Be brief.',
            'messages' => [],
            'prompt' => 'hi',
        ], $overrides));
    }

    /** A Messages API reply as Anthropic sends it, for the real gateway behind Http::fake(). */
    private function anthropic(array $content, string $stopReason = 'end_turn', array $usage = ['input_tokens' => 20, 'output_tokens' => 5]): array
    {
        return [
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-haiku-5-5-20261001',
            'content' => $content,
            'stop_reason' => $stopReason,
            'usage' => $usage,
        ];
    }

    public function test_the_container_binds_the_caller_to_laravel_ai()
    {
        $this->assertInstanceOf(LaravelAiCaller::class, $this->caller());
    }

    public function test_a_text_reply_comes_back_with_its_finish_and_usage()
    {
        FlowAgent::fake([
            new TextResponse('Hello.', new TextUsage(12, 3), new Meta('anthropic', 'claude-haiku-5-5-20261001')),
            'Plain.',
        ]);

        $result = $this->caller()->call($this->spec());

        $this->assertSame('Hello.', $result->text);
        $this->assertNull($result->structured);
        $this->assertSame([], $result->toolCalls);
        $this->assertSame('stop', $result->finish);
        $this->assertSame(['anthropic', 'claude-haiku-5-5-20261001', 12, 3, 0, 0], [
            $result->usage->provider, $result->usage->model, $result->usage->input,
            $result->usage->output, $result->usage->cacheRead, $result->usage->cacheWrite,
        ]);

        // A plain fake reports the configured provider name and the model that was asked for.
        $plain = $this->caller()->call($this->spec());
        $this->assertSame('Plain.', $plain->text);
        $this->assertSame(['anthropic', 'claude-haiku-5-5'], [$plain->usage->provider, $plain->usage->model]);
    }

    public function test_cache_tokens_are_taken_out_of_the_input_count()
    {
        FlowAgent::fake([new TextResponse('ok', new TextUsage(1000, 50, 600, 100), new Meta('anthropic', 'm1'))]);

        $usage = $this->caller()->call($this->spec())->usage;

        $this->assertSame([300, 600, 100, 50], [$usage->input, $usage->cacheRead, $usage->cacheWrite, $usage->output]);
    }

    public function test_an_uncached_input_count_below_zero_is_read_as_zero()
    {
        FlowAgent::fake([new TextResponse('ok', new TextUsage(100, 5, 300, 0), new Meta('anthropic', 'm1'))]);

        $this->assertSame(0, $this->caller()->call($this->spec())->usage->input);
    }

    public function test_a_schema_from_the_graph_reaches_the_sdk_and_the_structure_comes_back_as_an_array()
    {
        FlowAgent::fake([['kind' => 'answer', 'lang' => 'en', 'text' => 'Two weeks.']]);

        $result = $this->caller()->call($this->spec(['schema' => self::DECIDE]));

        $this->assertSame(['kind' => 'answer', 'lang' => 'en', 'text' => 'Two weeks.'], $result->structured);
        $this->assertSame('stop', $result->finish);

        // What a gateway sends is ObjectSchema over schema(): the graph's schema, closed to other properties.
        $expected = self::DECIDE;
        $expected['additionalProperties'] = false;
        FlowAgent::assertPrompted(function (AgentPrompt $prompt) use ($expected) {
            $sent = (new ObjectSchema($prompt->agent->schema(new JsonSchemaTypeFactory)))->toSchema();
            $this->assertEquals($expected, $sent);

            return true;
        });
    }

    public function test_a_spec_without_a_schema_gives_the_sdk_an_empty_schema_and_no_structure_comes_back()
    {
        FlowAgent::fake(['words']);

        $result = $this->caller()->call($this->spec());

        $this->assertNull($result->structured);
        FlowAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->agent->schema(new JsonSchemaTypeFactory) === []);
    }

    public function test_the_specs_messages_provider_model_and_limits_reach_the_sdk()
    {
        FlowAgent::fake(['ok']);

        $this->caller()->call($this->spec([
            'messages' => [['role' => 'user', 'text' => 'one'], ['role' => 'assistant', 'text' => 'two']],
            'prompt' => 'three',
            'maxTokens' => 300,
            'maxSteps' => 3,
            'options' => ['thinking' => ['type' => 'adaptive']],
        ]));

        FlowAgent::assertPrompted(function (AgentPrompt $prompt) {
            $options = TextGenerationOptions::forAgent($prompt->agent);
            $messages = array_map(fn (Message $message) => [$message->role->value, $message->content], [...$prompt->agent->messages()]);

            $this->assertSame('three', $prompt->prompt);
            $this->assertSame('anthropic', $prompt->provider->name());
            $this->assertSame('claude-haiku-5-5', $prompt->model);
            $this->assertSame('Be brief.', (string) $prompt->agent->instructions());
            $this->assertSame([['user', 'one'], ['assistant', 'two']], $messages);
            $this->assertSame(300, $options->maxTokens);
            $this->assertSame(3, $options->maxSteps);
            $this->assertNotNull($options->cacheInstructions);
            $this->assertNotNull($options->cacheToolDefinitions);
            $this->assertSame(['thinking' => ['type' => 'adaptive']], $options->providerOptions('anthropic'));

            return true;
        });
    }

    public function test_the_specs_timeout_reaches_the_sdk()
    {
        FlowAgent::fake(['ok']);

        $this->caller()->call($this->spec(['timeout' => 7]));

        FlowAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->timeout === 7);
    }

    // Fails without: FlowAgent::temperature() answering the spec's temperature
    public function test_a_models_temperature_reaches_the_sdk()
    {
        FlowAgent::fake(['ok', 'ok']);

        $this->caller()->call($this->spec(['prompt' => 'warm', 'temperature' => 0.2]));
        $this->caller()->call($this->spec(['prompt' => 'plain']));

        FlowAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->prompt === 'warm' && TextGenerationOptions::forAgent($prompt->agent)->temperature === 0.2);
        FlowAgent::assertPrompted(fn (AgentPrompt $prompt) => $prompt->prompt === 'plain' && TextGenerationOptions::forAgent($prompt->agent)->temperature === null);
    }

    public function test_a_called_tool_is_reported_with_its_name_and_arguments()
    {
        $this->app->make(Registry::class)->tool('lookup', LookupTool::class);
        FlowAgent::fake([
            new ToolCall('call_1', 'lookup', ['q' => 'a']),
            new ToolCall('call_2', 'lookup', ['q' => 'b']),
            'Found it.',
        ]);

        // One step: the SDK reports the call but does not run the tool.
        $once = $this->caller()->call($this->spec(['tools' => ['lookup']]));

        $this->assertSame([['name' => 'lookup', 'arguments' => ['q' => 'a'], 'result' => null]], $once->toolCalls);
        $this->assertSame('tool_calls', $once->finish);
        $this->assertSame(0, LookupTool::$calls);

        // Two steps: the SDK runs the tool between them and the model answers after it.
        $twice = $this->caller()->call($this->spec(['tools' => ['lookup'], 'maxSteps' => 2]));

        $this->assertSame([['name' => 'lookup', 'arguments' => ['q' => 'b'], 'result' => 'found b']], $twice->toolCalls);
        $this->assertSame('Found it.', $twice->text);
        $this->assertSame('stop', $twice->finish);
        $this->assertSame(1, LookupTool::$calls);
    }

    public function test_the_result_says_how_many_model_turns_the_call_took()
    {
        $this->app->make(Registry::class)->tool('lookup', LookupTool::class);
        FlowAgent::fake([
            'At once.',
            new ToolCall('call_1', 'lookup', ['q' => 'a']),
            'Found it.',
            new ToolCall('call_2', 'lookup', ['q' => 'b']),
            new ToolCall('call_3', 'lookup', ['q' => 'c']),
            fn () => throw new \RuntimeException('The provider fell over.'),
        ]);

        // An answer on the first turn, with turns to spare.
        $this->assertSame(1, $this->caller()->call($this->spec(['tools' => ['lookup'], 'maxSteps' => 3]))->turns);
        // A tool run, then the answer.
        $this->assertSame(2, $this->caller()->call($this->spec(['tools' => ['lookup'], 'maxSteps' => 3]))->turns);
        // Every turn spent on a tool: the count is the limit.
        $spent = $this->caller()->call($this->spec(['tools' => ['lookup'], 'maxSteps' => 2]));
        $this->assertSame([2, 'tool_calls'], [$spent->turns, $spent->finish]);
        // A call that threw says no count.
        $this->assertNull($this->caller()->call($this->spec())->turns);
    }

    public function test_the_turns_counted_are_the_requests_the_real_gateway_made()
    {
        $this->app->make(Registry::class)->tool('lookup', LookupTool::class);
        $call = fn (string $id, string $q) => $this->anthropic([['type' => 'tool_use', 'id' => $id, 'name' => 'lookup', 'input' => ['q' => $q]]], 'tool_use');
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($call('toolu_1', 'a'))
            ->push($this->anthropic([['type' => 'text', 'text' => 'Found it.']]))
            ->push($call('toolu_2', 'b'))
            ->push($call('toolu_3', 'c')),
        ]);

        $answered = $this->caller()->call($this->spec(['tools' => ['lookup'], 'maxSteps' => 3]));

        $this->assertSame(['Found it.', 'stop', 2], [$answered->text, $answered->finish, $answered->turns]);
        $this->assertCount(2, Http::recorded());

        $spent = $this->caller()->call($this->spec(['tools' => ['lookup'], 'maxSteps' => 2]));

        $this->assertSame(['tool_calls', 2], [$spent->finish, $spent->turns]);
        $this->assertCount(4, Http::recorded());
        // The first call ran its tool; of the second, only the first turn's: no turn was left to run the last.
        $this->assertSame(2, LookupTool::$calls);
    }

    public function test_a_refusal_is_content_filter_and_a_provider_exception_is_finish_error_not_a_throw()
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->anthropic([['type' => 'text', 'text' => 'I will not help with that.']], 'refusal'))
            ->push(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529),
        ]);

        $refused = $this->caller()->call($this->spec());

        $this->assertSame('content_filter', $refused->finish);
        $this->assertSame('I will not help with that.', $refused->text);
        $this->assertSame(['anthropic', 'claude-haiku-5-5-20261001', 20, 5], [$refused->usage->provider, $refused->usage->model, $refused->usage->input, $refused->usage->output]);
        $this->assertSame('claude-haiku-5-5', $refused->usage->requested);

        $overloaded = $this->caller()->call($this->spec());

        $this->assertSame('error', $overloaded->finish);
        // The SDK's own words for a 529; the body's message stays on the exception's previous().
        $this->assertSame('AI provider [anthropic] is overloaded.', $overloaded->text);
        $this->assertSame(0, $overloaded->usage->input + $overloaded->usage->output);

        FlowAgent::fake([fn () => throw new \RuntimeException('The provider fell over.')]);

        $thrown = $this->caller()->call($this->spec());

        $this->assertSame('error', $thrown->finish);
        $this->assertSame('The provider fell over.', $thrown->text);
        $this->assertSame(['anthropic', 'claude-haiku-5-5', 'claude-haiku-5-5'], [$thrown->usage->provider, $thrown->usage->model, $thrown->usage->requested]);

        FlowAgent::fake(['ok']);
        $this->assertNull($this->caller()->call($this->spec(['model' => null]))->usage->requested);
    }

    // Fails without: the usage of the turns that ended in the answer to a call that threw in a later one
    public function test_a_call_that_throws_in_a_later_turn_keeps_what_the_turns_before_it_cost()
    {
        $this->app->make(Registry::class)->tool('lookup', LookupTool::class);
        $call = fn (string $id, array $usage) => $this->anthropic([['type' => 'tool_use', 'id' => $id, 'name' => 'lookup', 'input' => ['q' => 'a']]], 'tool_use', $usage);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($call('toolu_1', ['input_tokens' => 300, 'output_tokens' => 40, 'cache_creation_input_tokens' => 100]))
            ->push($call('toolu_2', ['input_tokens' => 50, 'output_tokens' => 6, 'cache_read_input_tokens' => 100]))
            ->push(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], 529),
        ]);

        $result = $this->caller()->call($this->spec(['tools' => ['lookup'], 'maxSteps' => 5]));

        $this->assertSame(['error', 'AI provider [anthropic] is overloaded.'], [$result->finish, $result->text]);
        $this->assertSame([350, 46, 100, 100], [$result->usage->input, $result->usage->output, $result->usage->cacheRead, $result->usage->cacheWrite]);
        $this->assertSame(['anthropic', 'claude-haiku-5-5-20261001', 'claude-haiku-5-5'], [$result->usage->provider, $result->usage->model, $result->usage->requested]);
    }

    public function test_provider_options_reach_anthropics_request_as_they_are()
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->anthropic(
            [['type' => 'text', 'text' => '{"kind":"answer","lang":"en","text":"Two weeks."}']],
            usage: ['input_tokens' => 300, 'output_tokens' => 40, 'cache_read_input_tokens' => 600, 'cache_creation_input_tokens' => 100],
        ))]);

        $result = $this->caller()->call($this->spec([
            'messages' => [['role' => 'user', 'text' => 'one'], ['role' => 'assistant', 'text' => 'two']],
            'schema' => self::DECIDE,
            'maxTokens' => 300,
            'options' => ['output_config' => ['effort' => 'low'], 'thinking' => ['type' => 'adaptive']],
        ]));

        $this->assertSame(['kind' => 'answer', 'lang' => 'en', 'text' => 'Two weeks.'], $result->structured);
        $this->assertSame([300, 600, 100, 40], [$result->usage->input, $result->usage->cacheRead, $result->usage->cacheWrite, $result->usage->output]);

        Http::assertSent(function (HttpRequest $request) {
            $body = $request->data();

            $this->assertSame('claude-haiku-5-5', $body['model']);
            $this->assertSame(300, $body['max_tokens']);
            $this->assertSame('low', $body['output_config']['effort']);
            $this->assertSame('json_schema', $body['output_config']['format']['type']);
            $this->assertSame(['kind', 'lang', 'text'], $body['output_config']['format']['schema']['required']);
            $this->assertSame(['type' => 'adaptive'], $body['thinking']);
            $this->assertSame([['type' => 'text', 'text' => 'Be brief.', 'cache_control' => ['type' => 'ephemeral']]], $body['system']);
            $this->assertSame([
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'one']]],
                ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'two']]],
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'hi']]],
            ], $body['messages']);
            $this->assertFalse($request->hasHeader('x-api-key'));

            return true;
        });
    }

    /** The schema in the request the last call sent to Anthropic. */
    private function sentSchema(): array
    {
        return Http::recorded()->last()[0]->data()['output_config']['format']['schema'];
    }

    public function test_a_schemas_properties_reach_the_provider_in_the_order_of_its_required_list()
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->anthropic([['type' => 'text', 'text' => '{}']]))]);

        // As a version stores a schema: keys sorted, the `required` list as its author wrote it. The order a
        // model is asked for its fields in is the order it writes them in, so it is the author's to choose.
        $this->caller()->call($this->spec(['schema' => [
            'type' => 'object',
            'properties' => [
                'kind' => ['type' => 'string'],
                'lang' => ['type' => 'string'],
                'note' => ['type' => 'string'],
                'aside' => ['type' => 'string'],
                'subject' => ['type' => 'string'],
                'text' => ['type' => 'string'],
            ],
            'required' => ['kind', 'lang', 'text', 'subject'],
        ]]));

        $schema = $this->sentSchema();
        // The required ones as listed, then the optional ones as stored.
        $this->assertSame(['kind', 'lang', 'text', 'subject', 'note', 'aside'], array_keys($schema['properties']));
        $this->assertSame(['kind', 'lang', 'text', 'subject'], $schema['required']);
    }

    public function test_an_object_inside_a_schema_is_ordered_by_its_own_required_list()
    {
        Http::fake(['api.anthropic.com/*' => Http::response($this->anthropic([['type' => 'text', 'text' => '{}']]))]);

        $this->caller()->call($this->spec(['schema' => [
            'type' => 'object',
            'properties' => [
                'draft' => [
                    'type' => 'object',
                    'properties' => ['body' => ['type' => 'string'], 'subject' => ['type' => 'string']],
                    'required' => ['subject', 'body'],
                ],
                'drafts' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => ['body' => ['type' => 'string'], 'subject' => ['type' => 'string']],
                        'required' => ['subject', 'body'],
                    ],
                ],
            ],
            'required' => ['draft', 'drafts'],
        ]]));

        $properties = $this->sentSchema()['properties'];
        $this->assertSame(['subject', 'body'], array_keys($properties['draft']['properties']));
        $this->assertSame(['subject', 'body'], array_keys($properties['drafts']['items']['properties']));
    }

    public function test_reasoning_is_never_put_back_into_the_messages()
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->anthropic([
                ['type' => 'thinking', 'thinking' => 'The message asks for a greeting.', 'signature' => 'sig'],
                ['type' => 'text', 'text' => 'Hello.'],
            ]))
            ->push($this->anthropic([['type' => 'text', 'text' => 'Again.']])),
        ]);

        $first = $this->caller()->call($this->spec());
        $this->caller()->call($this->spec([
            'messages' => [['role' => 'user', 'text' => 'hi'], ['role' => 'assistant', 'text' => $first->text]],
            'prompt' => 'and again',
        ]));

        $this->assertSame('Hello.', $first->text);
        $this->assertStringNotContainsString('greeting', json_encode([$first->text, $first->structured, $first->toolCalls]));

        $bodies = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values();
        $this->assertCount(2, $bodies);
        $this->assertSame(
            ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Hello.']]],
            $bodies[1]['messages'][1],
        );
        $this->assertStringNotContainsString('thinking', json_encode($bodies[1]['messages']));
    }
}
