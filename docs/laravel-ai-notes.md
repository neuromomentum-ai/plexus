# laravel/ai 1.4.2: what Plexus relies on

Findings from reading `vendor/laravel/ai/src` (v1.4.2, Laravel 13.44, Testbench 11.3) while the caller was built.
Paths are relative to `vendor/laravel/ai/src` unless they start with `vendor/`. Each finding that a
test proves names the test in `tests/Feature/LaravelAiCallerTest.php`.

## What was assumed and was wrong

1. **`JsonSchema::fromArray()` does not return what `HasStructuredOutput::schema()` returns.**
   `fromArray()` returns one `Type` (an `ObjectType` for the graph's schema)
   (`vendor/laravel/framework/src/Illuminate/JsonSchema/JsonSchema.php:32`), while `schema()` must
   return the object's *properties* as `array<string, Type>` (`Contracts/HasStructuredOutput.php`),
   which every gateway wraps in `new ObjectSchema($schema)` itself
   (`Gateway/Anthropic/Concerns/BuildsTextRequests.php:49`). `ObjectType` keeps its properties
   protected and has no getter (`vendor/.../JsonSchema/Types/ObjectType.php:17`). So `FlowAgent`
   calls `fromArray()` once per property and marks the `required` ones. `ObjectSchema` always adds
   `additionalProperties: false` at every object level (`ObjectSchema.php:22-50`). What happens to the
   rest of a graph's schema is in "What a graph's schema becomes" below: some constructs throw, many
   keywords are dropped without a word.
   Proved by `test_a_schema_from_the_graph_reaches_the_sdk_and_the_structure_comes_back_as_an_array`.
2. **`HasStructuredOutput` cannot be implemented "only when the spec has a schema"** by one class,
   and a second class would be faked separately (`Ai::fakeAgent()` keys the fake by the agent's exact
   class, `Concerns/InteractsWithFakeAgents.php:35-41` and `46-52`). Every reader of the schema tests
   it with `filled()` (`Providers/Concerns/GeneratesText.php:94`,
   `Gateway/Anthropic/AnthropicGateway.php:75`, `BuildsTextRequests.php:44`, and the OpenAI, Groq,
   Ollama, DeepSeek, Cohere and xAI gateways alike), so `FlowAgent` always implements it and returns
   `[]` when the spec has no schema; the SDK then treats the call as unstructured. A graph schema of
   `{"type": "object"}` with no properties would also be sent unstructured and fail every run after a
   paid call, so `AgentNode::problems()` refuses an `output` without at least one property. The one reader that
   tests `is_null()` is the fake gateway inventing data for a prompt nobody queued an answer for
   (`Gateway/FakeTextGateway.php:214`).
3. **With `maxSteps` 1 a called tool is never executed.** The single step is the final step
   (`Gateway/TextGenerationLoop.php:137-140`), and a tool call on the final step gets the result
   `The agent reached its maximum number of steps without running this tool call.` with
   `failed: true` instead of running (`TextGenerationLoop.php:836-843`, line 840). An unknown tool name
   on the final step does not throw either (`TextGenerationLoop.php:899-929`, line 920). So in Plexus a
   tool runs inside an agent node only when `max_steps` is at least 2; with 1, the node reports the
   call (name and arguments, `result` null, finish `tool_calls`) and a `tool` node can act on it.
   Proved by `test_a_called_tool_is_reported_with_its_name_and_arguments`.
4. **The fake cannot express a finish reason other than `stop` and `tool_calls`.** A string, an array,
   a `TextResponse` or an `AgentResponse` all become a step with `FinishReason::Stop`
   (`FakeTextGateway.php:161-165`, `178-181`); a `ToolCall` becomes `ToolCalls` (`:155-159`), and so
   does a `TextResponse` with pending approvals (`:167-177`). The refusal is therefore tested through
   the real Anthropic gateway with `Http::fake()` (the gateway posts through Laravel's `Http` facade,
   `Gateway/Concerns/CreatesClient.php:28`), which also lets a test read the exact request body. Tests
   hand the fake `TextResponse` objects (for usage), but none calls the mapping with a hand-built
   `AgentResponse`: every result goes through `prompt()`.
5. **The registered tool name is not the name the model sees.** The SDK names a tool by its `name()`
   method if it has one, else by its class basename (`Tools/ToolNameResolver.php`), and finds the tool
   for a call by that name (`Gateway/Concerns/InvokesTools.php:56`). `Registry::tool('lookup', ...)`
   does not rename it. `AgentResult::$toolCalls[*]['name']` is the SDK's (the model's) name.

## How a call goes

- `Promptable::prompt()` (`Promptable.php:87-133`) takes `provider` and `model` arguments; a null
  provider falls back to a `provider()` method, the `#[Provider]` attribute, then `config('ai.default')`
  (`:484-513`); a null model to the provider's default text model (`:518-531`). `LaravelAiCaller`
  passes the spec's provider and model as these arguments.
- `GeneratesText::prompt()` builds the messages as `[...AgentPrompt::$messages, ...Conversational::messages()]`,
  then appends the prompt as a `UserMessage` (`Providers/Concerns/GeneratesText.php:62-69`). The
  messages must be `Message` objects: `withoutForeignReplayBlocks()` type-hints them
  (`Providers/Concerns/ResumesToolApprovals.php:39-51`). `Promptable::withMessages()` refuses a
  `Conversational` agent (`Promptable.php:345-347`); `FlowAgent` uses `messages()` only.
- `TextGenerationOptions::forAgent()` reads `maxSteps()`, `maxTokens()`, `temperature()`, `topP()`
  methods before their attributes, and `#[CacheInstructions]` / `#[CacheToolDefinitions]` as attributes
  only (`Gateway/TextGenerationOptions.php:108-122`, `151-168`). `maxSteps` is honoured as given, at
  least 1 (`TextGenerationLoop.php:583-593`); without it the SDK would pick 5, or 1.5 × the tool count.
- Anthropic: `max_tokens` defaults to 64 000 when the agent gives none
  (`Gateway/Anthropic/Concerns/BuildsTextRequests.php:33`); a schema becomes native
  `output_config.format` (`:44-52`) unless the provider config sets `use_native_structured_output`
  false (`:215-224`), in which case a synthetic `output_structured_data` tool is used (`:59-61`,
  `229-242`). The cache attributes put `cache_control` on the system prompt and the last tool
  (`:118-139`). Proved by `test_provider_options_reach_anthropics_request_as_they_are`.
- Anthropic: every request carries the header `anthropic-beta: web-fetch-2025-09-10`, with a tool on
  it or none (`Gateway/Anthropic/Concerns/CreatesAnthropicClient.php:23`). The provider's config key
  `anthropic_beta` replaces the value. Seen in the requests of a live host's first evaluation; nothing in
  Plexus depends on it.

## What a graph's schema becomes

`FlowAgent::schema()` runs inside `prompt()` (`Providers/Concerns/GeneratesText.php:71`), before any
request is sent. Each property goes through `Illuminate\JsonSchema\Deserializer`
(`vendor/laravel/framework/src/Illuminate/JsonSchema/Deserializer.php`), then the gateway's
`ObjectSchema`. Checked by running the three on a sample schema in the container.

- **These throw `InvalidArgumentException`**, so every run of that node ends in an `error` finish
  (nothing billed, since no request was sent). `AgentNode::problems()` does not catch any of them.
  A draft (`Version::draft()`) does refuse a property the installed framework cannot build: see the `agent`
  section of `docs/reference/node-types.md`.
  - A `$ref` to the root's `$defs`. Each property is deserialised with itself as the root, so
    `lookupRef()` cannot find it: "Unable to resolve JSON Schema $ref" (`Deserializer.php:582-610`, line 602).
  - A `oneOf` that is not one schema plus a `null` branch
    (`:477-505`, line 502). An `anyOf` of several schemas is supported (`:121-158`).
  - Tuple `items` (a list of schemas) (`:215-218`).
  - A `default` of `null` (`:338-341`).
  - Also: an unsupported `type` (`:100`), a non-numeric numeric bound (`:308`), a type that cannot be
    inferred (`:379`), and a multi-type union carrying type-specific keywords (`:450-466`).
- **These are dropped without a word**:
  - On the root: `title` and `description` (only properties are passed on), and `additionalProperties`
    (`ObjectSchema` sets it to `false` whatever the graph said, `ObjectSchema.php:22-50`).
  - At any level: `const`, `allOf`, `not`, `exclusiveMinimum` and `exclusiveMaximum`, `examples`,
    `minProperties` and `maxProperties`, `patternProperties`. The deserialiser never reads them
    (`buildObject` `:168-200`, `buildArray` `:211-235`, `buildString` `:243-262`,
    `applyNumericBounds` `:298-316`, `applyCommon` `:324-346`). Of `additionalProperties`, only
    `false` is honoured (`:196-198`), and `ObjectSchema` forces it to `false` anyway.
- **Kept**: `type` (with `null` unions), `properties`, `required`, `enum`, `default` (not null),
  `title` and `description` below the root; `minLength`, `maxLength`, `pattern`, `format`;
  `minimum`, `maximum`, `multipleOf`; `items`, `minItems`, `maxItems`, `uniqueItems`.
- **The order of `properties` is the order the model writes its fields in.** The SDK sends the
  properties in the order `schema()` returns them and builds the request's `required` from them in
  that same order, so the stored `required` list never reaches the provider as a list. A version
  stores every object's keys sorted, so `FlowAgent::ordered()` puts the properties back in the order
  of the stored `required` list (then the rest as stored), in `properties` and in `items`. Proved by
  `test_a_schemas_properties_reach_the_provider_in_the_order_of_its_required_list` and
  `test_a_stored_versions_schema_reaches_the_model_in_the_order_its_author_listed`. Found by a live host's
  first evaluation: a decision written `kind, lang, text, subject` was asked for as
  `kind, lang, subject, text`.

### Anthropic's sanitiser

On the native structured-output path only (`BuildsTextRequests.php:44-52`; the synthetic
`output_structured_data` tool at `:229-242` is not sanitised),
`Gateway/Anthropic/AnthropicSchemaSanitizer.php` strips what Anthropic rejects and folds most of it
into the node's `description` as a sentence (`node()` `:84-128`, `note()` `:215-238`, `describe()`
`:195-210`):
- `minimum`, `maximum`, `exclusiveMinimum`, `exclusiveMaximum`, `multipleOf` (`:13-15`): "Must be at least 1." and so on.
- `minLength`, `maxLength`, `pattern` (`:20`).
- `maxItems`, `uniqueItems`, `contains` and the like (`:25-28`); a `minItems` above 1 becomes 1, with a note (`:90-93`).
- `minProperties`, `maxProperties`, `patternProperties` and other object keywords (`:33-36`), and
  `not`, `if`/`then`/`else`, `examples`, `$comment` and other annotations (`:41-46`). Those without a
  note are dropped silently.
- A `format` outside `date-time`, `time`, `date`, `duration`, `email`, `hostname`, `uri`, `ipv4`,
  `ipv6`, `uuid` (`:62-65`, `95-99`), and an `enum` with a non-scalar member (`:101-104`, `251-256`).
- `oneOf` is renamed `anyOf` (`:110-113`), and `additionalProperties` is always `false` (`:106-108`).

So for Anthropic a length, pattern or numeric bound in the graph is a request in words, not a
constraint the API enforces.

## Provider options (effort, thinking)

`HasProviderOptions::providerOptions()` is called with the provider's driver as a `Lab` enum
(`TextGenerationOptions.php:38-51`, `BuildsTextRequests.php:36`). Anthropic merges the returned array
into the top level of the request body as it is (`BuildsTextRequests.php:80`), so `thinking` reaches
the request unchanged. An `output_config` from the options is merged *over* the one the schema made
(`:76-78`): `['output_config' => ['effort' => 'low']]` gives
`output_config: {format: {...schema...}, effort: 'low'}`, but an options `output_config.format` would
replace the schema's. With `thinking` set, a structured call's `tool_choice` is `auto` instead of
forced (`:182-187`). Proved by `test_provider_options_reach_anthropics_request_as_they_are`.

## The response, and where Plexus reads each field

- `AgentResponse` (or `StructuredAgentResponse` when the schema is filled) is built in
  `GeneratesText.php:94-108` from the loop's `TextResponse`.
- **text**: `$response->text`, the final step's text (`TextGenerationLoop.php:1171-1206`). With the
  synthetic structured-output tool it is the JSON of the structure (`ParsesTextResponses.php:97`).
- **structured**: `StructuredAgentResponse::$structured`; it is `[]`, not null, when the last step had
  no structure (`GeneratesText.php:97`, `TextGenerationLoop.php:1187`). `LaravelAiCaller` maps `[]` to
  null, so an empty object answer also reads as "no structure".
- **tool calls**: `$response->toolCalls` and `$response->toolResults` (collections of `ToolCall` and
  `ToolResult`, matched by `id`), gathered from the steps' messages (`Responses/TextResponse.php:55-74`)
  with the synthetic `output_structured_data` call removed (`:82-91`). A `ToolResult` that is
  `failed` (the tool threw, `TextGenerationLoop.php:848-865`, or was not run, `:840`) or `denied` is
  reported by Plexus with `result` null; `ToolResult::text()` is the string of a successful one
  (`Responses/Data/ToolResult.php`).
- **finish**: there is no finish reason on the response itself, only on each step:
  `$response->steps->last()->finishReason` (`Responses/Data/Step.php`, `TextGenerationLoop.php:1144-1157`).
  `FinishReason` has `continue` and `cancelled` besides Plexus's six (`Responses/Data/FinishReason.php`);
  Plexus reads both as `unknown`. Anthropic maps `end_turn`/`stop_sequence` → stop, `tool_use` →
  tool_calls, `pause_turn` → continue, `max_tokens`/`model_context_window_exceeded` → length,
  `refusal` → content_filter, anything else → unknown (`ParsesTextResponses.php:255-265`); it also turns
  an `end_turn` that holds tool calls into tool_calls, and a `tool_use` that is only the synthetic
  structure into stop (`:86-94`).
- **usage**: `$response->usage` is the sum over steps (`TextGenerationLoop.php:1180-1183`).
  `TextUsage::$inputTokens` **includes** cache reads and writes: Anthropic's parser adds them in
  (`ParsesTextResponses.php:236-250`) and `TextUsage::uncachedInputTokens()` takes them out again
  (`Responses/Data/TextUsage.php:43`). Cache counts are null when the provider reported none.
  Provider and model are `$response->meta` (`Responses/Data/Meta.php`): the provider's configured
  name and, for Anthropic, the `model` the API answered with (`ParsesTextResponses.php:49`). Proved by
  `test_cache_tokens_are_taken_out_of_the_input_count`.
  `Usage::$requested` is not from the SDK at all: `LaravelAiCaller` sets it to `AgentSpec::$model`, the id
  the node named (null when the node named none and the SDK chose its default), so a step can still be
  priced when the provider answers with a dated id that has no entry in `plexus.prices`.
- **timeout**: `prompt(..., timeout:)` takes whole seconds and reaches the gateway's HTTP client for each
  request (`Promptable.php:92`, `AgentPrompt::$timeout`); `LaravelAiCaller` passes `AgentSpec::$timeout`, and
  null leaves the agent's own or the SDK's default. Proved by `test_the_specs_timeout_reaches_the_sdk`.

## Errors

A throwable from a gateway leaves `prompt()` as it is, after the `AgentFailed` event
(`GeneratesText.php:118-122`); HTTP failures are turned into `RateLimitedException`,
`ProviderOverloadedException`, `InvalidApiKeyException` and so on
(`Gateway/Concerns/HandlesFailoverErrors.php:25-70`), a body with `type: error` into `AiException`
(`ParsesTextResponses.php:27-36`). `LaravelAiCaller` turns any of them into finish `error` with the
message as text. The SDK's messages are its own and name the provider, not what the provider said:
a 529 gives `AI provider [anthropic] is overloaded.` (`Exceptions/ProviderOverloadedException.php:9-16`),
a 429 `Application rate limited by AI provider [anthropic].` (`Exceptions/RateLimitedException.php:9-16`);
the provider's body stays on the exception's `getPrevious()`, which Plexus does not read.
`LaravelAiCaller` clamps the uncached input at zero, so a provider reporting more cache than input
cannot lower a cost. **The exception carries no usage of the steps that completed before a later step
threw.** The SDK dispatches the event `StepCompleted` with each step's response
(`Gateway/RunContext.php`), in 1.4.0 too, the oldest version Plexus allows. `FlowAgent::turnEnded()`
listens to it and adds the step's usage to its agent, and `LaravelAiCaller` gives that sum with the
finish `error`. A step whose request failed is counted without tokens. An application that swaps the
event dispatcher for a fake (`Event::fake()`) loses the count. Proved by
`test_a_call_that_throws_in_a_later_turn_keeps_what_the_turns_before_it_cost`.

## Reasoning (thinking)

- Plexus never replays reasoning: `FlowAgent::messages()` is built only from `AgentSpec::$messages`
  (role and text) as plain `UserMessage`/`AssistantMessage` with no replay blocks, and Anthropic maps
  an assistant message without replay blocks to text and tool_use only, never to a thinking block
  (`Gateway/Anthropic/Concerns/MapsMessages.php:55-94`, comment at `:66`). Nothing of
  `$response->reasoning`, `$response->messages` or `$response->steps` goes into `AgentResult`.
  Proved by `test_reasoning_is_never_put_back_into_the_messages`.
- Inside one call the SDK does carry reasoning between its own steps: each Anthropic step keeps the
  whole content (thinking blocks with their signatures included) as `replayBlocks`
  (`ParsesTextResponses.php:104`), the next step's assistant message carries them
  (`TextGenerationLoop.php:1135-1142`), and they are sent back verbatim (`MapsMessages.php:57-63`).
  Anthropic requires this for tool use with thinking; it is the SDK's business and ends with the call.
  The response also exposes it: `$response->reasoning` (joined text, `TextGenerationLoop.php:1178`),
  each `Step::$reasoning` and `Step::$replayBlocks`, and `$response->messages`. A host that stored
  those would be storing thinking; Plexus does not read them.

## Fakes

- `FlowAgent::fake($responses)` (`Promptable.php:558-561`) swaps the gateway of whichever provider the
  call resolves to (`AiManager.php:214-221`), so provider and model resolution still run. It records
  each `AgentPrompt` (`GeneratesText.php:154-160`), whose `agent`, `prompt`, `provider` and `model`
  a test can read through `FlowAgent::assertPrompted()`.
- A queued response may be a string (text), an array (structure), a `Laravel\Ai\Responses\Data\ToolCall`
  (one tool call, finish `tool_calls`, empty usage), a closure (called with the prompt; it may throw,
  which is how a provider error is faked), or a `TextResponse`/`StructuredTextResponse` built by hand,
  the only way to give a fake usage (`FakeTextGateway.php:153-236`). Each step takes the next response,
  so `[new ToolCall(...), 'done']` with `maxSteps` 2 runs the tool between them.
- `Http::fake()` with an Anthropic Messages API body exercises the real gateway (request building,
  response parsing, finish mapping) with no network call. With `ai.providers.anthropic.key` null the
  `x-api-key` header is left out (`Gateway/Anthropic/Concerns/CreatesAnthropicClient.php:20-24`).

## Skills

What the SDK does with an agent's skills (`Laravel\Ai\Contracts\HasSkills`), as Plexus relies on it. Each line
names its source in `vendor/laravel/ai/src`.

1. **The loader is added only when there are skills, and merged into one the agent already has.** Both paths
   that make an agent's tools (`Promptable.php:397`, `Providers/Concerns/GeneratesText.php:187`) call
   `LoadSkill::mergeInto()` (`Tools/LoadSkill.php:48-65`). With `skills()` empty it returns the tools as they are
   (line 50): an agent without skills is sent no loader. Otherwise, a tool that is a `LoadSkill` (or a class of
   it) among the agent's own tools takes the skills and a warning is logged (lines 54-62); only without one is a
   new `LoadSkill` appended (line 64). This is why Plexus refuses a registered tool that is the loader.
2. **A loader with no sources reads `resource_path('skills')`** (`Tools/LoadSkill.php:192`, and line 224 for one
   given more sources). Plexus always gives it the version's copies, so it never reads a directory.
3. **The name the model sees is the class's basename.** `LoadSkill` has no `name()`, so
   `ToolNameResolver::resolve()` answers `class_basename()` (`Tools/ToolNameResolver.php:10-12`): `LoadSkill`.
   A host's tool whose `name()` answers that is a second tool of the loader's name, which Plexus refuses too
   (`FlowAgent::loader()` asks the resolver, so it follows the SDK if this changes).
4. **The catalog and the names it takes are sorted by name.** The skills are keyed by name and sorted
   (`Tools/LoadSkill.php:190-200`, `->keyBy('name')->sortKeys()`); the description, which is the catalog
   ("Available skills:", then `- name: description` for each, lines 70-76), and the `name` argument's enum
   (lines 101-114, set only when there is a name, since an empty enum matches nothing) are built from that
   order. So whatever order a node lists its skills in, the request lists them alphabetically.
5. **A `path` reads a bundled file; a skill with no path and no files has none.** `handle()` answers
   `Skill [name] does not exist.` for a name it does not hold (line 88), and with a filled `path` reads that file
   instead of the instructions (lines 91-93): from the skill's `files` when given, else from its directory
   (lines 133-160, `read()` returning null with `path` null, line 152). With neither the answer is
   `File [notes.md] is not bundled with skill [draft-message].`. `Skill` takes `files` and `path` as optional
   (`Skills/Skill.php:16-22`); Plexus gives neither, so a load can return nothing but the instructions.
6. **The instructions come wrapped.** A load answers `<skill_content name="draft-message">`, a newline, the
   instructions, the list of bundled files when there are any, a newline and `</skill_content>`
   (`Tools/LoadSkill.php:120-128`). That whole text is the tool's result, and the next turn carries it; Plexus
   stores `Loaded the skill "draft-message".` in its place.
7. **With `maxSteps` 1 the load is never run.** The loader is a tool like any other: on the final step a call
   gets `The agent reached its maximum number of steps without running this tool call.` and fails
   (`Gateway/TextGenerationLoop.php:137-140` and 840; see point 3 of "What was assumed and was wrong"). So an agent with skills needs 2 turns, and
   one whose skill brings a tool needs 3: load, call, answer.

## The real call

The suite makes none. The tests in `tests/Live` do (group `live`, excluded from the default suite, each
skipped without its provider's key), run only on the owner's word. `LaravelAiLiveTest.php` calls
Anthropic: it builds its agent (the decide schema of
`AgentNodeTest::test_decide_then_act_runs_end_to_end`) inline and does not read the `decide.json`
fixture. `GeminiReplayTest.php` calls Gemini with a replayed skill load. `ThroughTheBoxLiveTest.php` and
`ThroughTheBoxClaudeLiveTest.php` play the same journeys through the package on Gemini and on Claude.
`NewsExampleLiveTest.php` plays the evaluation of `examples/news.json` on Gemini.
