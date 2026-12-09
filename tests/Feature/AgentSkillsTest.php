<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Contracts\HasSkills;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Events\StartingStep;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Skills\Skill;
use Laravel\Ai\Tools\LoadSkill;
use Laravel\Ai\Tools\Request;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Skill as LibraryRow;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\AgentNode;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\Support\SeesResponses;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class AgentSkillsTest extends TestCase
{
    use RefreshDatabase;
    use SeesResponses;

    private const TURNS = 'an agent with skills needs max_steps of at least 2: loading a skill takes a turn of its own';

    private const DRAFT = ['description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.', 'tools' => ['send_message', 'lookup']];

    private const POLICY = ['description' => 'Answer from the refund policy.', 'instructions' => 'Quote the policy.', 'tools' => ['lookup', 'refund']];

    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
        // No key at all, so a request that escaped the fakes could not be billed to anyone.
        config(['ai.providers.anthropic.key' => null]);
        LookupTool::$calls = 0;
    }

    /** The real caller, with the SDK's fake gateway or Http::fake() behind it. */
    private function caller(): Caller
    {
        return $this->app->make(Caller::class);
    }

    private function skillSpec(array $overrides = []): AgentSpec
    {
        return new AgentSpec(...array_merge([
            'provider' => 'anthropic',
            'model' => 'claude-haiku-5-5',
            'instructions' => 'Be brief.',
            'messages' => [],
            'prompt' => 'Write to Ann.',
            'tools' => ['lookup'],
            'maxSteps' => 2,
            'skills' => [['name' => 'draft-message', 'description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.']],
        ], $overrides));
    }

    /** A Messages API reply as Anthropic sends it, for the real gateway behind Http::fake(). */
    private function anthropic(array $content, string $stopReason = 'end_turn'): array
    {
        return [
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-haiku-5-5-20261001',
            'content' => $content,
            'stop_reason' => $stopReason,
            'usage' => ['input_tokens' => 20, 'output_tokens' => 5],
        ];
    }

    private function node(): AgentNode
    {
        return $this->registry->nodeType('agent');
    }

    private function fake(AgentResult ...$results): FakeCaller
    {
        $fake = new FakeCaller(...$results);
        $this->app->instance(Caller::class, $fake);

        return $fake;
    }

    private function answer(string $text = 'ok'): AgentResult
    {
        return new AgentResult($text, null, [], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    /** A run's context whose version holds the given column, as it was read from the database. */
    private function holding(mixed $skills): RunContext
    {
        $version = new Version;
        $version->setRawAttributes(['skills' => $skills === null ? null : json_encode($skills)]);
        $context = new RunContext(['text' => 'hi']);
        $context->version = $version;

        return $context;
    }

    /** The spec the node gives the model for a config, in a context. */
    private function specFor(array $config, RunContext $context): AgentSpec
    {
        $fake = $this->fake($this->answer());
        $this->node()->run(['instructions' => 'x', 'max_steps' => 3] + $config, $context);

        return $fake->specs[0];
    }

    public function test_skills_that_are_not_a_list_of_names_are_a_problem_of_the_config()
    {
        foreach (['draft-message', 5, [5], ['draft-message', null], ['a' => 'draft-message']] as $skills) {
            $this->assertSame(
                ['skills must be a list of skill names'],
                $this->node()->problems(['instructions' => 'x', 'max_steps' => 2, 'skills' => $skills]),
                json_encode($skills),
            );
        }
    }

    public function test_an_agent_with_skills_needs_two_steps_and_one_without_does_not()
    {
        $this->assertSame([self::TURNS], $this->node()->problems(['instructions' => 'x', 'skills' => ['draft-message']]));
        $this->assertSame([self::TURNS], $this->node()->problems(['instructions' => 'x', 'skills' => ['draft-message'], 'max_steps' => 1]));
        $this->assertSame([], $this->node()->problems(['instructions' => 'x', 'skills' => ['draft-message'], 'max_steps' => 2]));
        $this->assertSame([], $this->node()->problems(['instructions' => 'x', 'skills' => [], 'max_steps' => 1]));
        // A max_steps already named wrong is not named twice.
        $this->assertSame(['max_steps must be a whole number from 1 to 20'], $this->node()->problems(['instructions' => 'x', 'skills' => ['draft-message'], 'max_steps' => 0]));
    }

    public function test_the_form_offers_the_skills_right_after_the_tools()
    {
        $form = $this->node()->form();
        $keys = array_column($form, 'key');

        $this->assertSame(array_search('tools', $keys, true) + 1, array_search('skills', $keys, true));
        $this->assertSame([
            'key' => 'skills',
            'label' => 'Skills',
            'kind' => 'names',
            'help' => 'Skills of the library this agent may load when a task calls for one. Each brings its own tools. Loading takes a turn: count one to load, one for each tool call and one to answer in Max steps, unless the skill is given at once (below).',
            'options' => 'skills',
        ], $form[array_search('skills', $keys, true)]);
        $this->assertSame([
            'key' => 'preload',
            'label' => 'Given at once',
            'kind' => 'names',
            'help' => 'Of the skills ticked above, those whose instructions the agent is given with its own on every call. Nothing is loaded and no turn is spent on them.',
            'options' => 'skills',
        ], $form[array_search('skills', $keys, true) + 1]);
    }

    public function test_preload_that_is_not_a_list_of_names_is_a_problem_of_the_config()
    {
        foreach (['draft-message', ['a' => 'draft-message'], ['draft-message', 5], [null], 5, [['draft-message']], [['name' => 'x']], [['draft-message'], ['policy']]] as $preload) {
            $this->assertSame(
                ['preload must be a list of skill names'],
                $this->node()->problems(['instructions' => 'x', 'max_steps' => 2, 'skills' => ['draft-message'], 'preload' => $preload]),
                json_encode($preload),
            );
        }
    }

    public function test_a_name_written_twice_in_preload_is_no_problem_and_is_read_once()
    {
        $config = ['instructions' => 'x', 'max_steps' => 2, 'skills' => ['draft-message'], 'preload' => ['draft-message', 'draft-message']];

        $this->assertSame([], $this->node()->problems($config));

        $spec = $this->specFor($config, $this->holding(['draft-message' => self::DRAFT]));
        $this->assertSame(1, substr_count($spec->instructions, 'Write it short and kind.'));
    }

    public function test_a_refused_preload_does_not_also_draw_the_turn_sentence()
    {
        $this->assertSame(
            ['preload must be a list of skill names'],
            $this->node()->problems(['instructions' => 'x', 'skills' => ['draft-message'], 'preload' => 'draft-message']),
        );
        // The skill is loadable there, so the turn rule holds: the sentence of the name first, then the turn's.
        $this->assertSame(
            ['preload names "gone", which is not among the node\'s skills', self::TURNS],
            $this->node()->problems(['instructions' => 'x', 'skills' => ['draft-message'], 'preload' => ['gone']]),
        );
    }

    public function test_preload_names_a_skill_the_node_does_not_list_once()
    {
        $sentence = 'preload names "ghost", which is not among the node\'s skills';

        $this->assertSame([$sentence], $this->node()->problems(['instructions' => 'x', 'preload' => ['ghost']]));
        $this->assertSame([$sentence], $this->node()->problems(['instructions' => 'x', 'max_steps' => 2, 'skills' => ['draft-message'], 'preload' => ['ghost', 'ghost']]));
        $this->assertSame(
            [$sentence, 'preload names "other", which is not among the node\'s skills'],
            $this->node()->problems(['instructions' => 'x', 'max_steps' => 2, 'skills' => ['draft-message'], 'preload' => ['ghost', 'draft-message', 'other']]),
        );
    }

    public function test_an_agent_whose_every_skill_is_given_at_once_needs_no_turn_to_load()
    {
        $this->assertSame([], $this->node()->problems(['instructions' => 'x', 'skills' => ['draft-message'], 'preload' => ['draft-message'], 'max_steps' => 1]));
        $this->assertSame([], $this->node()->problems(['instructions' => 'x', 'skills' => ['draft-message', 'policy'], 'preload' => ['policy', 'draft-message']]));
        $this->assertSame([self::TURNS], $this->node()->problems(['instructions' => 'x', 'skills' => ['draft-message', 'policy'], 'preload' => ['policy'], 'max_steps' => 1]));
        $this->assertSame([], $this->node()->problems(['instructions' => 'x', 'skills' => ['draft-message', 'policy'], 'preload' => ['policy'], 'max_steps' => 2]));
        $this->assertSame([self::TURNS], $this->node()->problems(['instructions' => 'x', 'skills' => ['draft-message'], 'preload' => [], 'max_steps' => 1]));
    }

    public function test_the_node_uses_only_its_own_tools()
    {
        $this->assertSame(['tool:lookup', 'history:thread'], $this->node()->uses(['instructions' => 'x', 'tools' => ['lookup'], 'skills' => ['draft-message']]));
    }

    public function test_the_spec_carries_the_versions_copies_in_the_nodes_order_and_the_tools_they_bring()
    {
        $spec = $this->specFor(
            ['tools' => ['lookup', 'search'], 'skills' => ['refund-policy', 'draft-message']],
            $this->holding(['draft-message' => self::DRAFT, 'refund-policy' => self::POLICY]),
        );

        $this->assertSame([
            ['name' => 'refund-policy', 'description' => 'Answer from the refund policy.', 'instructions' => 'Quote the policy.'],
            ['name' => 'draft-message', 'description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.'],
        ], $spec->skills);
        $this->assertSame(['lookup', 'search', 'refund', 'send_message'], $spec->tools);
    }

    public function test_a_node_without_skills_gives_a_spec_without_skills()
    {
        $spec = $this->specFor(['tools' => ['lookup']], $this->holding(['draft-message' => self::DRAFT]));

        $this->assertSame([], $spec->skills);
        $this->assertSame(['lookup'], $spec->tools);
    }

    /** What the SDK's own loader answers for a load of one copy, made here with the SDK's classes. */
    private function loadText(string $name, array $copy): string
    {
        return (string) (new LoadSkill([new Skill($name, $copy['description'], $copy['instructions'])]))->handle(new Request(['name' => $name]));
    }

    public function test_a_skill_given_at_once_ends_the_instructions_and_is_left_out_of_what_the_model_may_load()
    {
        $held = ['draft-message' => self::DRAFT, 'policy' => self::POLICY];
        $config = ['skills' => ['policy', 'draft-message'], 'tools' => ['search']];

        $spec = $this->specFor($config + ['preload' => ['draft-message']], $this->holding($held));

        $this->assertSame("x\n\n".$this->loadText('draft-message', self::DRAFT), $spec->instructions);
        $this->assertSame(['policy'], array_column($spec->skills, 'name'));
        $this->assertSame(['search', 'lookup', 'refund', 'send_message'], $spec->tools);

        // Both: in the order the node lists its skills, and nothing left to load.
        $spec = $this->specFor($config + ['preload' => ['draft-message', 'policy']], $this->holding($held));
        $this->assertSame("x\n\n".$this->loadText('policy', self::POLICY)."\n\n".$this->loadText('draft-message', self::DRAFT), $spec->instructions);
        $this->assertSame([], $spec->skills);
        $this->assertSame(['search', 'lookup', 'refund', 'send_message'], $spec->tools);
    }

    public function test_the_documents_of_the_knowledge_come_before_the_skills_given_at_once()
    {
        $context = $this->holding(['draft-message' => self::DRAFT]);
        $context->version->knowledge = ['rules' => ['documents' => [['name' => 'a.md', 'text' => 'Be kind.']]]];

        $spec = $this->specFor(['knowledge' => ['rules'], 'skills' => ['draft-message'], 'preload' => ['draft-message']], $context);

        $this->assertSame("x\n\n=== a.md ===\nBe kind.\n\n".$this->loadText('draft-message', self::DRAFT), $spec->instructions);
    }

    public function test_a_node_without_preload_or_with_an_empty_one_gives_the_spec_it_always_gave()
    {
        $held = ['draft-message' => self::DRAFT, 'policy' => self::POLICY];

        foreach ([[], ['preload' => []]] as $extra) {
            $spec = $this->specFor(['skills' => ['policy', 'draft-message']] + $extra, $this->holding($held));

            $this->assertSame('x', $spec->instructions, json_encode($extra));
            $this->assertSame([
                ['name' => 'policy', 'description' => 'Answer from the refund policy.', 'instructions' => 'Quote the policy.'],
                ['name' => 'draft-message', 'description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.'],
            ], $spec->skills, json_encode($extra));
            $this->assertSame(['lookup', 'refund', 'send_message'], $spec->tools, json_encode($extra));
        }
    }

    public function test_a_stored_preload_of_an_odd_shape_appends_nothing_and_throws_nothing()
    {
        $held = ['draft-message' => self::DRAFT];
        $skills = ['skills' => ['draft-message', 'policy']];

        foreach (['draft-message', 5, ['a' => 'draft-message'], [5, null, ['draft-message']], ['ghost'], ['other']] as $odd) {
            $spec = $this->specFor($skills + ['preload' => $odd], $this->holding($held));

            $this->assertSame('x', $spec->instructions, json_encode($odd));
            $this->assertSame(['draft-message'], array_column($spec->skills, 'name'), json_encode($odd));
        }

        // The version holds no copy of a name the node gives at once: nothing is appended.
        $spec = $this->specFor($skills + ['preload' => ['policy']], $this->holding($held));
        $this->assertSame('x', $spec->instructions);
        $this->assertSame(['draft-message'], array_column($spec->skills, 'name'));

        // A string among the names is read, and a name written twice is given once.
        $spec = $this->specFor($skills + ['preload' => [5, 'draft-message', 'draft-message']], $this->holding($held));
        $this->assertSame("x\n\n".$this->loadText('draft-message', self::DRAFT), $spec->instructions);
        $this->assertSame([], $spec->skills);

        $spec = $this->specFor($skills + ['preload' => ['draft-message']], new RunContext(['text' => 'hi']));
        $this->assertSame('x', $spec->instructions);
    }

    public function test_an_agent_whose_one_skill_is_given_at_once_is_sent_one_request_with_its_text_and_no_loader()
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->anthropic([['type' => 'text', 'text' => 'Dear Ann.']]))]);
        $copy = ['description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.', 'tools' => []];

        $result = $this->node()->run(
            ['instructions' => 'Be brief.', 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'skills' => ['draft-message'], 'preload' => ['draft-message'], 'max_steps' => 1],
            $this->holding(['draft-message' => $copy]),
        );

        $this->assertSame('Dear Ann.', $result->output['text']);
        $bodies = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values();
        $this->assertCount(1, $bodies);
        $system = $bodies[0]['system'];
        $system = is_array($system) ? implode('', array_column($system, 'text')) : $system;
        $this->assertStringEndsWith($this->loadText('draft-message', $copy), $system);
        $this->assertSame([], array_column($bodies[0]['tools'] ?? [], 'name'));
    }

    public function test_a_skill_the_version_does_not_hold_gives_no_entry_and_throws_nothing()
    {
        $named = ['skills' => ['ghost', 'draft-message', 'draft-message']];

        $spec = $this->specFor($named, $this->holding(['draft-message' => self::DRAFT]));
        $this->assertSame(['draft-message'], array_column($spec->skills, 'name'));
        $this->assertSame(['send_message', 'lookup'], $spec->tools);

        $context = new RunContext(['text' => 'hi']);
        $this->assertSame([], $this->specFor($named, $context)->skills);
        $this->assertSame(['draft-message'], array_column($this->specFor(['skills' => [['x'], 5, 'draft-message']], $this->holding(['draft-message' => self::DRAFT]))->skills, 'name'));
        $this->assertSame([], $this->specFor(['skills' => 'draft-message'], $this->holding(['draft-message' => self::DRAFT]))->skills);

        // Whatever the column holds, a copy that is not one gives nothing and never throws.
        foreach ([null, 'x', 5, ['draft-message' => 'x'], ['draft-message' => ['description' => 5, 'instructions' => 'i']], ['draft-message' => ['description' => 'd']]] as $odd) {
            $spec = $this->specFor($named, $this->holding($odd));
            $this->assertSame([], $spec->skills, json_encode($odd));
            $this->assertSame([], $spec->tools, json_encode($odd));
        }

        // Tools that are not a list of names are left out, and the copy is still given.
        $spec = $this->specFor($named, $this->holding(['draft-message' => ['tools' => 'send', 'description' => 'd', 'instructions' => 'i']]));
        $this->assertSame([['name' => 'draft-message', 'description' => 'd', 'instructions' => 'i']], $spec->skills);
        $this->assertSame([], $spec->tools);
        $spec = $this->specFor($named, $this->holding(['draft-message' => ['tools' => ['send', 5], 'description' => 'd', 'instructions' => 'i']]));
        $this->assertSame(['send'], $spec->tools);
    }

    public function test_the_agent_gives_the_sdk_a_skill_for_each_of_the_specs_with_nothing_behind_it()
    {
        $spec = new AgentSpec(provider: null, model: null, instructions: 'x', messages: [], prompt: 'hi', skills: [
            ['name' => 'refund-policy', 'description' => 'Answer from the refund policy.', 'instructions' => 'Quote the policy.'],
        ]);
        $agent = new FlowAgent($spec);

        $this->assertInstanceOf(HasSkills::class, $agent);
        $skills = [...$agent->skills()];
        $this->assertCount(1, $skills);
        $this->assertInstanceOf(Skill::class, $skills[0]);
        $this->assertSame(
            ['refund-policy', 'Answer from the refund policy.', 'Quote the policy.', [], null],
            [$skills[0]->name, $skills[0]->description, $skills[0]->instructions, $skills[0]->files, $skills[0]->path],
        );

        $this->assertSame([], [...(new FlowAgent(new AgentSpec(provider: null, model: null, instructions: 'x', messages: [], prompt: 'hi')))->skills()]);
    }

    public function test_the_loaders_name_is_the_one_the_sdk_gives_it()
    {
        $this->assertSame('LoadSkill', FlowAgent::loader());
    }

    public function test_the_model_loads_a_skill_through_the_sdks_loader_and_the_call_keeps_a_short_result()
    {
        $this->registry->tool('lookup', LookupTool::class);
        $sent = [];
        Event::listen(StartingStep::class, function (StartingStep $step) use (&$sent) {
            $sent[$step->stepNumber] = $step->messages;
        });
        FlowAgent::fake([new ToolCall('call_1', 'LoadSkill', ['name' => 'draft-message']), 'Dear Ann.']);

        $result = $this->caller()->call($this->skillSpec());

        $this->assertSame('Dear Ann.', $result->text);
        $this->assertSame('stop', $result->finish);
        $this->assertSame([['name' => 'LoadSkill', 'arguments' => ['name' => 'draft-message'], 'result' => 'Loaded the skill "draft-message".']], $result->toolCalls);

        // The model's next turn carries the skill's instructions, as the SDK's loader answers them.
        $this->assertCount(2, $sent);
        $results = collect(end($sent))
            ->filter(fn ($message) => $message instanceof ToolResultMessage)
            ->flatMap(fn (ToolResultMessage $message) => $message->toolResults);
        $this->assertSame(["<skill_content name=\"draft-message\">\nWrite it short and kind.\n</skill_content>"], $results->map->text()->values()->all());
    }

    public function test_a_load_of_a_name_the_loader_does_not_know_or_that_never_ran_is_not_a_load()
    {
        $this->registry->tool('lookup', LookupTool::class);
        FlowAgent::fake([
            new ToolCall('call_1', 'LoadSkill', ['name' => 'ghost']),
            'No such skill.',
            new ToolCall('call_2', 'LoadSkill', ['name' => 'draft-message']),
        ]);

        $unknown = $this->caller()->call($this->skillSpec());
        $this->assertSame([['name' => 'LoadSkill', 'arguments' => ['name' => 'ghost'], 'result' => 'Skill [ghost] does not exist.']], $unknown->toolCalls);

        // With one step the SDK runs no tool, the loader included.
        $never = $this->caller()->call($this->skillSpec(['maxSteps' => 1]));
        $this->assertSame([['name' => 'LoadSkill', 'arguments' => ['name' => 'draft-message'], 'result' => null]], $never->toolCalls);
    }

    public function test_a_load_that_asks_for_a_file_keeps_the_loaders_own_sentence()
    {
        // A copy has no directory and no files behind it: the loader reads nothing, and its sentence is the result.
        $this->registry->tool('lookup', LookupTool::class);
        FlowAgent::fake([new ToolCall('call_1', 'LoadSkill', ['name' => 'draft-message', 'path' => 'notes.md']), 'Dear Ann.']);

        $result = $this->caller()->call($this->skillSpec());

        $this->assertSame([[
            'name' => 'LoadSkill',
            'arguments' => ['name' => 'draft-message', 'path' => 'notes.md'],
            'result' => 'File [notes.md] is not bundled with skill [draft-message].',
        ]], $result->toolCalls);
    }

    public function test_an_agent_without_skills_sends_the_model_its_tool_and_no_loader()
    {
        $this->registry->tool('lookup', LookupTool::class);
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->anthropic([['type' => 'text', 'text' => 'Dear Ann.']]))]);

        $result = $this->caller()->call($this->skillSpec(['skills' => []]));

        $this->assertSame('Dear Ann.', $result->text);
        $bodies = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values();
        $this->assertCount(1, $bodies);
        $this->assertSame(['lookup'], array_column($bodies[0]['tools'], 'name'));
    }

    public function test_the_model_is_given_the_catalog_and_the_tools_a_skill_brings_and_its_next_turn_the_instructions()
    {
        $this->registry->tool('lookup', LookupTool::class);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->anthropic([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'LoadSkill', 'input' => ['name' => 'draft-message']]], 'tool_use'))
            ->push($this->anthropic([['type' => 'text', 'text' => 'Dear Ann.']])),
        ]);

        $result = $this->caller()->call($this->skillSpec(['skills' => [
            ['name' => 'draft-message', 'description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.'],
            ['name' => 'refund-policy', 'description' => 'Answer from the refund policy.', 'instructions' => 'Quote the policy.'],
        ]]));

        $this->assertSame('Dear Ann.', $result->text);
        $this->assertSame([['name' => 'LoadSkill', 'arguments' => ['name' => 'draft-message'], 'result' => 'Loaded the skill "draft-message".']], $result->toolCalls);

        $bodies = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values();
        $this->assertCount(2, $bodies);
        $tools = collect($bodies[0]['tools'])->keyBy('name');
        $this->assertSame(['lookup', 'LoadSkill'], $tools->keys()->all());
        $this->assertStringContainsString(
            "Available skills:\n- draft-message: Draft a message to a customer.\n- refund-policy: Answer from the refund policy.",
            $tools['LoadSkill']['description'],
        );
        $this->assertStringNotContainsString('Write it short and kind.', json_encode($bodies[0]));
        $this->assertStringContainsString(
            json_encode("<skill_content name=\"draft-message\">\nWrite it short and kind.\n</skill_content>", JSON_UNESCAPED_SLASHES),
            json_encode($bodies[1]['messages'], JSON_UNESCAPED_SLASHES),
        );
    }

    /** The bodies of the requests Http::fake() recorded, in order. */
    private function bodies(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values()->all();
    }

    /** The two skills a thread's earlier turns may have loaded. */
    private function twoSkills(): array
    {
        return [
            ['name' => 'draft-message', 'description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.'],
            ['name' => 'refund-policy', 'description' => 'Answer from the refund policy.', 'instructions' => 'Quote the policy.'],
        ];
    }

    public function test_an_assistant_message_that_loaded_a_skill_is_sent_as_the_load_its_answer_and_the_text()
    {
        $this->registry->tool('lookup', LookupTool::class);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->anthropic([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'LoadSkill', 'input' => ['name' => 'draft-message']]], 'tool_use'))
            ->push($this->anthropic([['type' => 'text', 'text' => 'Dear Ann.']]))
            ->push($this->anthropic([['type' => 'text', 'text' => 'Dear Bob.']])),
        ]);
        $this->caller()->call($this->skillSpec());
        $kept = $this->bodies()[1]['messages'][2]['content'][0]['content'];

        $this->caller()->call($this->skillSpec([
            'prompt' => 'And to Bob?',
            'messages' => [
                ['role' => 'user', 'text' => 'Write to Ann.'],
                ['role' => 'assistant', 'text' => 'Done.', 'loaded' => ['draft-message']],
            ],
        ]));

        $messages = $this->bodies()[2]['messages'];
        $this->assertSame(['user', 'assistant', 'user', 'assistant', 'user'], array_column($messages, 'role'));
        $this->assertSame([['type' => 'text', 'text' => 'Write to Ann.']], $messages[0]['content']);
        $this->assertCount(1, $messages[1]['content']);
        $call = $messages[1]['content'][0];
        $this->assertSame(['tool_use', 'LoadSkill', ['name' => 'draft-message']], [$call['type'], $call['name'], $call['input']]);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{9}$/', $call['id']);
        $this->assertSame([['type' => 'tool_result', 'tool_use_id' => $call['id'], 'content' => $kept]], $messages[2]['content']);
        $this->assertSame([['type' => 'text', 'text' => 'Done.']], $messages[3]['content']);
        $this->assertSame([['type' => 'text', 'text' => 'And to Bob?']], $messages[4]['content']);
    }

    public function test_two_loads_of_one_message_are_one_assistant_message_with_two_calls_and_one_answer_with_two_results()
    {
        $this->registry->tool('lookup', LookupTool::class);
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->anthropic([['type' => 'text', 'text' => 'Dear Bob.']]))]);

        $this->caller()->call($this->skillSpec([
            'skills' => $this->twoSkills(),
            'prompt' => 'And to Bob?',
            'messages' => [
                ['role' => 'user', 'text' => 'Write to Ann.'],
                ['role' => 'assistant', 'text' => 'Done.', 'loaded' => ['draft-message', 'refund-policy']],
            ],
        ]));

        $messages = $this->bodies()[0]['messages'];
        $this->assertSame(['user', 'assistant', 'user', 'assistant', 'user'], array_column($messages, 'role'));
        $calls = $messages[1]['content'];
        $this->assertSame(['tool_use', 'tool_use'], array_column($calls, 'type'));
        $this->assertSame([['name' => 'draft-message'], ['name' => 'refund-policy']], array_column($calls, 'input'));
        $this->assertCount(2, array_unique(array_column($calls, 'id')));
        $results = $messages[2]['content'];
        $this->assertSame(['tool_result', 'tool_result'], array_column($results, 'type'));
        $this->assertSame(array_column($calls, 'id'), array_column($results, 'tool_use_id'));
        $this->assertSame([
            "<skill_content name=\"draft-message\">\nWrite it short and kind.\n</skill_content>",
            "<skill_content name=\"refund-policy\">\nQuote the policy.\n</skill_content>",
        ], array_column($results, 'content'));
    }

    public function test_two_assistant_messages_that_loaded_use_ids_that_differ()
    {
        $this->registry->tool('lookup', LookupTool::class);
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->anthropic([['type' => 'text', 'text' => 'Dear Bob.']]))]);

        $this->caller()->call($this->skillSpec([
            'prompt' => 'Again?',
            'messages' => [
                ['role' => 'user', 'text' => 'One'],
                ['role' => 'assistant', 'text' => 'A', 'loaded' => ['draft-message']],
                ['role' => 'user', 'text' => 'Two'],
                ['role' => 'assistant', 'text' => 'B', 'loaded' => ['draft-message']],
            ],
        ]));

        $ids = [];
        foreach ($this->bodies()[0]['messages'] as $message) {
            foreach ($message['content'] as $block) {
                if ($block['type'] === 'tool_use') {
                    $ids[] = $block['id'];
                }
            }
        }
        $this->assertCount(2, $ids);
        $this->assertCount(2, array_unique($ids));
        foreach ($ids as $id) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{9}$/', $id);
        }
    }

    public function test_the_ids_do_not_depend_on_the_keys_of_the_messages_array()
    {
        $this->registry->tool('lookup', LookupTool::class);
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->anthropic([['type' => 'text', 'text' => 'Dear Bob.']]))]);

        $this->caller()->call($this->skillSpec([
            'prompt' => 'Again?',
            'messages' => [
                'first' => ['role' => 'user', 'text' => 'One'],
                'a b/c' => ['role' => 'assistant', 'text' => 'A', 'loaded' => ['draft-message']],
            ],
        ]));

        $call = $this->bodies()[0]['messages'][1]['content'][0];
        $this->assertSame('tool_use', $call['type']);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{9}$/', $call['id']);
    }

    public function test_a_loaded_that_is_not_a_list_does_not_stop_the_agent_building_its_messages()
    {
        $agent = fn (mixed $loaded) => new FlowAgent($this->skillSpec(['messages' => [
            ['role' => 'user', 'text' => 'Write to Ann.'],
            ['role' => 'assistant', 'text' => 'Done.', 'loaded' => $loaded],
        ]]));

        foreach (['draft-message', 7] as $loaded) {
            $this->assertCount(2, [...$agent($loaded)->messages()], json_encode($loaded));
        }

        $messages = [...$agent(['draft-message', 5, ['x']])->messages()];
        $this->assertCount(4, $messages);
        $this->assertSame('draft-message', $messages[1]->toolCalls[0]->arguments['name']);
        $this->assertCount(1, $messages[1]->toolCalls);
    }

    // Fails without: public static function reloads(array|\ArrayAccess $message, array $skills): array
    public function test_an_assistant_message_a_history_builder_gives_as_an_array_object_is_sent_as_the_same_message_as_an_array()
    {
        config(['plexus.max_prompt_bytes' => null]);
        $this->registry->tool('lookup', LookupTool::class);
        Http::fake(['api.anthropic.com/*' => Http::response($this->anthropic([['type' => 'text', 'text' => 'Dear Bob.']]))]);
        $assistant = ['role' => 'assistant', 'text' => 'Done.', 'loaded' => ['draft-message']];
        $send = fn (array|\ArrayObject $message) => $this->caller()->call($this->skillSpec([
            'prompt' => 'And to Bob?',
            'messages' => [['role' => 'user', 'text' => 'Write to Ann.'], $message],
        ]));

        $this->assertSame('stop', $send($assistant)->finish);
        $this->assertSame('stop', $send(new \ArrayObject($assistant))->finish);

        [$asArray, $asObject] = $this->bodies();
        $this->assertSame(['user', 'assistant', 'user', 'assistant', 'user'], array_column($asArray['messages'], 'role'));
        $this->assertSame($asArray['messages'], $asObject['messages']);
    }

    public function test_a_replayed_load_carries_the_same_call_id_on_both_items_for_openai()
    {
        $this->registry->tool('lookup', LookupTool::class);
        config(['ai.providers.openai.key' => 'test-key-not-real']);
        Http::fake(['api.openai.com/*' => Http::response([
            'id' => 'resp_1',
            'status' => 'completed',
            'model' => 'gpt-test',
            'output' => [['type' => 'message', 'status' => 'completed', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => 'Dear Bob.']]]],
            'usage' => ['input_tokens' => 20, 'output_tokens' => 5],
        ])]);

        $this->caller()->call($this->skillSpec([
            'provider' => 'openai',
            'model' => 'gpt-test',
            'prompt' => 'And to Bob?',
            'messages' => [
                ['role' => 'user', 'text' => 'Write to Ann.'],
                ['role' => 'assistant', 'text' => 'Done.', 'loaded' => ['draft-message']],
            ],
        ]));

        $input = $this->bodies()[0]['input'];
        $call = array_values(array_filter($input, fn ($item) => ($item['type'] ?? null) === 'function_call'));
        $output = array_values(array_filter($input, fn ($item) => ($item['type'] ?? null) === 'function_call_output'));
        $this->assertCount(1, $call);
        $this->assertCount(1, $output);
        $this->assertNotEmpty($call[0]['call_id'] ?? null);
        $this->assertSame($call[0]['call_id'], $output[0]['call_id'] ?? null);
    }

    public function test_a_replayed_load_is_sent_to_gemini_as_one_function_call_and_its_result_without_a_thought_step()
    {
        // A pin: the body Gemini is sent today. It fails if a thought step comes before the replayed call, if the call
        // is not the loader's with the id FlowAgent::messages() gives it, or if the result's call_id is not that id.
        $this->registry->tool('lookup', LookupTool::class);
        config(['ai.providers.gemini.key' => 'test-key-not-real']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'id' => 'interaction_1',
            'status' => 'completed',
            'model' => 'gemini-test',
            'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => 'Dear Bob.']]]],
            'usage' => ['total_input_tokens' => 20, 'total_output_tokens' => 5],
        ])]);
        $spec = $this->skillSpec([
            'provider' => 'gemini',
            'model' => 'gemini-test',
            'prompt' => 'And to Bob?',
            'messages' => [
                ['role' => 'user', 'text' => 'Write to Ann.'],
                ['role' => 'assistant', 'text' => 'Done.', 'loaded' => ['draft-message']],
            ],
        ]);

        $result = $this->caller()->call($spec);

        // The answer was parsed: an error finish would hide a fixture of the wrong shape.
        $this->assertSame(['stop', 'Dear Bob.'], [$result->finish, $result->text], $result->text);
        $this->assertCount(1, $this->bodies());
        // The body as it was sent: decoded from the request's own bytes, where a call's arguments are a JSON object.
        $input = json_decode(Http::recorded()->first()[0]->body(), true)['input'];
        $this->assertSame(['user_input', 'function_call', 'function_result', 'model_output', 'user_input'], array_column($input, 'type'));
        $this->assertNotContains('thought', array_column($input, 'type'));
        $this->assertSame(['type' => 'function_call', 'id' => 'plx000001', 'name' => FlowAgent::loader(), 'arguments' => ['name' => 'draft-message']], $input[1]);
        $this->assertSame([
            'type' => 'function_result',
            'name' => FlowAgent::loader(),
            'call_id' => $input[1]['id'],
            'result' => [['type' => 'text', 'text' => FlowAgent::loadText($spec->skills[0])]],
        ], $input[2]);
        $this->assertSame([['type' => 'text', 'text' => 'Done.']], $input[3]['content']);
    }

    public function test_an_agent_with_one_step_sends_gemini_one_request_even_when_its_answer_calls_the_loader()
    {
        // A pin: the live test of Gemini is promised to the owner as one paid request, and relies on this. It fails if
        // an answer that calls a tool is followed by a second request although the agent has one step.
        $this->registry->tool('lookup', LookupTool::class);
        config(['ai.providers.gemini.key' => 'test-key-not-real']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'id' => 'interaction_1',
            'status' => 'completed',
            'model' => 'gemini-test',
            'steps' => [['type' => 'function_call', 'id' => 'call_1', 'name' => FlowAgent::loader(), 'arguments' => ['name' => 'draft-message']]],
            'usage' => ['total_input_tokens' => 20, 'total_output_tokens' => 5],
        ])]);

        $result = $this->caller()->call($this->skillSpec([
            'provider' => 'gemini',
            'model' => 'gemini-test',
            'prompt' => 'And to Bob?',
            'maxSteps' => 1,
            'messages' => [
                ['role' => 'user', 'text' => 'Write to Ann.'],
                ['role' => 'assistant', 'text' => 'Done.', 'loaded' => ['draft-message']],
            ],
        ]));

        Http::assertSentCount(1);
        $this->assertSame(1, $result->turns, $result->text);
        // How such an answer finishes: a call that is not run ends the one step as 'tool_calls', which the live test of Gemini accepts.
        $this->assertSame('tool_calls', $result->finish);
    }

    public function test_a_busy_gemini_is_an_error_finish_whose_words_hide_the_status_and_the_responses_seen_show_it()
    {
        // Fails without: SeesResponses::seeResponses() listening for ResponseReceived (the evidence would be "No response was received.").
        $this->seeResponses();
        $this->registry->tool('lookup', LookupTool::class);
        config(['ai.providers.gemini.key' => 'test-key-not-real']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(
            ['error' => ['code' => 503, 'message' => 'The model is overloaded. Please try again later.', 'status' => 'UNAVAILABLE']], 503,
        )]);

        $result = $this->caller()->call($this->skillSpec([
            'provider' => 'gemini', 'model' => 'gemini-test', 'prompt' => 'And to Bob?', 'maxSteps' => 1,
        ]));

        // A 503 without a Retry-After header costs one request: the SDK does not retry it here.
        Http::assertSentCount(1);
        $this->assertSame('error', $result->finish);
        // A pin: laravel/ai's own sentence for a 502 to 504, which names neither the status nor Google's words.
        $this->assertSame('AI provider [gemini] is overloaded.', $result->text);
        $this->assertStringContainsString('HTTP 503: ', $this->responsesSeen());
        $this->assertStringContainsString('The model is overloaded. Please try again later.', $this->responsesSeen());
        $this->assertStringContainsString('UNAVAILABLE', $this->responsesSeen());
    }

    public function test_a_name_the_specs_skills_do_not_hold_sends_nothing()
    {
        $this->registry->tool('lookup', LookupTool::class);
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->anthropic([['type' => 'text', 'text' => 'Dear Bob.']]))]);

        $this->caller()->call($this->skillSpec([
            'prompt' => 'And to Bob?',
            'messages' => [
                ['role' => 'user', 'text' => 'Write to Ann.'],
                ['role' => 'assistant', 'text' => 'Done.', 'loaded' => ['old-pricing']],
            ],
        ]));

        $messages = $this->bodies()[0]['messages'];
        $this->assertSame(['user', 'assistant', 'user'], array_column($messages, 'role'));
        $this->assertSame([['type' => 'text', 'text' => 'Done.']], $messages[1]['content']);
    }

    public function test_of_two_names_the_one_the_spec_holds_is_sent()
    {
        $this->registry->tool('lookup', LookupTool::class);
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->anthropic([['type' => 'text', 'text' => 'Dear Bob.']]))]);

        $this->caller()->call($this->skillSpec([
            'prompt' => 'And to Bob?',
            'messages' => [
                ['role' => 'user', 'text' => 'Write to Ann.'],
                ['role' => 'assistant', 'text' => 'Done.', 'loaded' => ['old-pricing', 'draft-message']],
            ],
        ]));

        $messages = $this->bodies()[0]['messages'];
        $this->assertSame([['name' => 'draft-message']], array_column($messages[1]['content'], 'input'));
        $this->assertCount(1, $messages[2]['content']);
    }

    public function test_a_spec_without_skills_or_loaded_sends_the_request_body_it_always_did()
    {
        $this->registry->tool('lookup', LookupTool::class);
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->anthropic([['type' => 'text', 'text' => 'Dear Bob.']]))]);

        $this->caller()->call($this->skillSpec([
            'skills' => [],
            'prompt' => 'And to Bob?',
            'messages' => [['role' => 'user', 'text' => 'Write to Ann.'], ['role' => 'assistant', 'text' => 'Done.']],
        ]));

        $body = $this->bodies()[0];
        $this->assertSame([
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Write to Ann.']]],
            ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Done.']]],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'And to Bob?']]],
        ], $body['messages']);
        $this->assertSame([['type' => 'text', 'text' => 'Be brief.', 'cache_control' => ['type' => 'ephemeral']]], $body['system']);
        $this->assertSame(
            '[{"name":"lookup","description":"Looks a word up.","input_schema":{"type":"object","properties":{"q":{"type":"string"}},"required":["q"]},"cache_control":{"type":"ephemeral"}}]',
            json_encode($body['tools']),
        );
    }

    private const LOADED_DRAFT = ['name' => 'LoadSkill', 'arguments' => ['name' => 'draft-message'], 'result' => 'Loaded the skill "draft-message".'];

    /** A flow file of a chat trigger, the agent `answer` on the thread history with the skill, and an output. */
    private function threadFile(string $instructions = 'Write it short and kind.', array $answer = ['skills' => ['draft-message']], bool $second = false): array
    {
        $copy = ['description' => 'Draft a message to a customer.', 'instructions' => $instructions, 'tools' => []];
        $nodes = [
            ['id' => 'start', 'type' => 'trigger.chat'],
            ['id' => 'answer', 'type' => 'agent', 'config' => ['instructions' => 'Be brief.', 'max_steps' => 2] + $answer],
        ];
        $edges = [['from' => 'start', 'port' => 'out', 'to' => 'answer']];
        $last = 'answer';
        if ($second) {
            $nodes[] = ['id' => 'other', 'type' => 'agent', 'config' => ['instructions' => 'Check it.', 'max_steps' => 2, 'skills' => ['draft-message']]];
            $edges[] = ['from' => 'answer', 'port' => 'out', 'to' => 'other'];
            $last = 'other';
        }
        $nodes[] = ['id' => 'done', 'type' => 'output', 'config' => ['text' => 'Dear Ann.']];
        $edges[] = ['from' => $last, 'port' => 'out', 'to' => 'done'];

        return [
            'plexus' => 1,
            'flow' => ['slug' => 'kept', 'name' => 'Kept'],
            'version' => ['graph' => ['schema' => 1, 'nodes' => $nodes, 'edges' => $edges], 'skills' => ['draft-message' => $copy]],
        ];
    }

    private function loading(): AgentResult
    {
        return new AgentResult('Dear Ann.', null, [self::LOADED_DRAFT], 'stop', new Usage('anthropic', 'm1', 1, 1));
    }

    private function plain(): AgentResult
    {
        return new AgentResult('Dear Ann.', null, [], 'stop', new Usage('anthropic', 'm1', 1, 1));
    }

    public function test_a_thread_is_sent_the_skill_its_earlier_turn_loaded_whatever_the_later_version_says()
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->threadFile());
        $thread = $plexus->thread('kept');
        $fake = $this->fake($this->loading(), $this->plain(), $this->plain());

        $this->assertSame('done', $plexus->run('kept', ['text' => 'Write to Ann.'], $thread, $version)->status);
        $second = $plexus->run('kept', ['text' => 'And to Bob?'], $thread, $version);

        $this->assertSame('done', $second->status);
        $kept = [['role' => 'user', 'text' => 'Write to Ann.'], ['role' => 'assistant', 'text' => 'Dear Ann.', 'loaded' => ['draft-message']]];
        $this->assertSame($kept, $fake->specs[1]->messages);
        $this->assertSame($kept, $second->steps()->where('node_id', 'answer')->sole()->input['messages']);

        // A new version whose copy says other things is the one that answers: its text is sent, the name is the thread's.
        $version = $plexus->import($this->threadFile('Write it long and formal.'));
        $plexus->run('kept', ['text' => 'A third?'], $thread, $version);

        $this->assertSame([['name' => 'draft-message', 'description' => 'Draft a message to a customer.', 'instructions' => 'Write it long and formal.']], $fake->specs[2]->skills);
        $this->assertSame(['draft-message'], $fake->specs[2]->messages[1]['loaded']);
    }

    public function test_a_version_whose_node_no_longer_names_the_skill_is_sent_no_load_and_the_run_is_done()
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->threadFile());
        $thread = $plexus->thread('kept');
        $fake = $this->fake($this->loading(), $this->plain(), $this->plain());
        $plexus->run('kept', ['text' => 'Write to Ann.'], $thread, $version);

        $version = $plexus->import($this->threadFile('Write it short and kind.', ['skills' => []], second: true));
        $run = $plexus->run('kept', ['text' => 'And to Bob?'], $thread, $version);

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertSame([['role' => 'user', 'text' => 'Write to Ann.'], ['role' => 'assistant', 'text' => 'Dear Ann.']], $fake->specs[1]->messages);
        $this->assertSame([], $fake->specs[1]->skills);
    }

    public function test_a_later_turn_through_the_engine_sends_the_provider_the_load_with_the_answering_versions_text()
    {
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($this->anthropic([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'LoadSkill', 'input' => ['name' => 'draft-message']]], 'tool_use'))
            ->push($this->anthropic([['type' => 'text', 'text' => 'Dear Ann.']]))
            ->push($this->anthropic([['type' => 'text', 'text' => 'Dear Bob.']]))
            ->push($this->anthropic([['type' => 'text', 'text' => 'Dear Cy.']])),
        ]);
        $model = ['skills' => ['draft-message'], 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5'];
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->threadFile(answer: $model));
        $thread = $plexus->thread('kept');

        $plexus->run('kept', ['text' => 'Write to Ann.'], $thread, $version);
        $second = $plexus->run('kept', ['text' => 'And to Bob?'], $thread, $version);

        $this->assertSame('done', $second->status, (string) $second->error);
        $this->assertCount(3, $this->bodies(), 'Turn 2 made one request.');
        $messages = $this->bodies()[2]['messages'];
        $this->assertSame(['user', 'assistant', 'user', 'assistant', 'user'], array_column($messages, 'role'));
        $this->assertSame(['tool_use', 'LoadSkill', ['name' => 'draft-message']], [$messages[1]['content'][0]['type'], $messages[1]['content'][0]['name'], $messages[1]['content'][0]['input']]);
        $this->assertSame('tool_result', $messages[2]['content'][0]['type']);
        $this->assertStringContainsString('Write it short and kind.', $messages[2]['content'][0]['content']);

        // A version whose copy says other things answers the third turn: its text is the one sent.
        $newer = $plexus->import($this->threadFile('Write it long and formal.', $model));
        $plexus->run('kept', ['text' => 'A third?'], $thread, $newer);

        $this->assertCount(4, $this->bodies());
        $result = $this->bodies()[3]['messages'][2]['content'][0]['content'];
        $this->assertStringContainsString('Write it long and formal.', $result);
        $this->assertStringNotContainsString('Write it short and kind.', $result);
    }

    public function test_another_agent_node_of_the_flow_on_the_same_thread_history_is_given_no_load()
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->threadFile(second: true));
        $thread = $plexus->thread('kept');
        // Turn 1: `answer` loads, `other` does not. Turn 2: the same two nodes again.
        $fake = $this->fake($this->loading(), $this->plain(), $this->plain(), $this->plain());

        $plexus->run('kept', ['text' => 'Write to Ann.'], $thread, $version);
        $run = $plexus->run('kept', ['text' => 'And to Bob?'], $thread, $version);

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertSame(['draft-message'], $fake->specs[2]->messages[1]['loaded']);
        $this->assertSame([['role' => 'user', 'text' => 'Write to Ann.'], ['role' => 'assistant', 'text' => 'Dear Ann.']], $fake->specs[3]->messages);
    }

    public function test_a_load_reaches_the_steps_output_with_its_short_result_and_the_tool_it_brings_runs()
    {
        $this->registry->tool('lookup', LookupTool::class);
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'Be brief.', 'skills' => ['draft-message'], 'max_steps' => 3]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->registry);
        $copy = ['description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.', 'tools' => ['lookup']];
        $version = Version::draft(Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']), $graph, skills: ['draft-message' => $copy]);
        FlowAgent::fake([
            new ToolCall('call_1', 'LoadSkill', ['name' => 'draft-message']),
            new ToolCall('call_2', 'lookup', ['q' => 'Ann']),
            'Dear Ann.',
        ]);

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'Write to Ann.'], null, 'chat');

        $this->assertSame('done', $run->status, (string) $run->error);
        $step = $run->steps()->where('node_id', 'ask')->first();
        $this->assertSame('out', $step->port);
        $this->assertSameStored([
            ['name' => 'LoadSkill', 'arguments' => ['name' => 'draft-message'], 'result' => 'Loaded the skill "draft-message".'],
            ['name' => 'lookup', 'arguments' => ['q' => 'Ann'], 'result' => 'found Ann'],
        ], $step->output['tool_calls']);
        $this->assertSame(1, LookupTool::$calls);
    }

    public function test_after_a_run_that_loaded_a_skill_the_threads_message_holds_the_short_line_and_not_the_instructions()
    {
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'Be brief.', 'skills' => ['draft-message'], 'max_steps' => 2]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->registry);
        $copy = ['description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.', 'tools' => []];
        $version = Version::draft(Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']), $graph, skills: ['draft-message' => $copy]);
        $thread = Thread::create(['flow_id' => $version->flow_id]);
        FlowAgent::fake([new ToolCall('call_1', 'LoadSkill', ['name' => 'draft-message']), 'Dear Ann.']);

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'Write to Ann.'], $thread, 'chat');

        $this->assertSame('done', $run->status, (string) $run->error);
        $stored = $thread->messages()->where('role', 'assistant')->sole();
        $this->assertSame('Dear Ann.', $stored->text);
        $this->assertSameStored([['name' => 'LoadSkill', 'arguments' => ['name' => 'draft-message'], 'result' => 'Loaded the skill "draft-message".']], $stored->tool_calls);
        $raw = Thread::query()->getConnection()->table('plexus_messages')->where('id', $stored->id)->value('tool_calls');
        $this->assertStringNotContainsString('Write it short and kind.', $raw);
    }

    public function test_a_judges_feedback_retry_of_an_agent_with_a_skill_sends_the_skills_and_the_tools_again()
    {
        $this->registry->tool('lookup', LookupTool::class);
        $reply = fn (string $text) => $this->anthropic([['type' => 'text', 'text' => $text]]);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push($reply('A1'))
            ->push($reply('{"verdict":"fail","reason":"too wide"}'))
            ->push($reply('A2'))
            ->push($reply('{"verdict":"pass","reason":"short"}')),
        ]);
        $model = ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5'];
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'write', 'type' => 'agent', 'config' => $model + ['instructions' => 'Answer.', 'skills' => ['draft-message'], 'max_steps' => 3]],
                ['id' => 'check', 'type' => 'judge', 'config' => $model + ['rubric' => 'The reply is short.', 'feedback_for' => 'write']],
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
        ], $this->registry);
        $copy = ['description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.', 'tools' => ['lookup']];
        $version = Version::draft(Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']), $graph, skills: ['draft-message' => $copy]);

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'How long?'], null, 'chat');

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertSame('A2', $run->output['text']);
        $bodies = Http::recorded()->map(fn (array $pair) => $pair[0]->data())->values();
        $this->assertCount(4, $bodies);
        foreach ([0, 2] as $call) {
            $tools = collect($bodies[$call]['tools'])->keyBy('name');
            $this->assertSame(['lookup', 'LoadSkill'], $tools->keys()->all(), "The agent's call {$call}.");
            $this->assertStringContainsString("Available skills:\n- draft-message: Draft a message to a customer.", $tools['LoadSkill']['description']);
        }
        $messages = $bodies[2]['messages'];
        $this->assertSame('That reply was not accepted: too wide Write the reply again.', end($messages)['content'][0]['text']);
    }

    /** A chat flow of the agent `write`, a judge that sends it back twice, and an output, with or without a skill. */
    private function judgedFlow(bool $withSkill): Version
    {
        $model = ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5'];
        $write = $model + ['instructions' => 'Answer.', 'max_steps' => 2] + ($withSkill ? ['skills' => ['draft-message']] : []);
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'write', 'type' => 'agent', 'config' => $write],
                ['id' => 'check', 'type' => 'judge', 'config' => $model + ['rubric' => 'The reply is short.', 'retries' => 2, 'feedback_for' => 'write']],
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
        ], $this->registry);
        $copy = ['description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.', 'tools' => []];

        return Version::draft(Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']), $graph, skills: $withSkill ? ['draft-message' => $copy] : []);
    }

    private function verdict(string $verdict): AgentResult
    {
        return new AgentResult('', ['verdict' => $verdict, 'reason' => 'too wide'], [], 'stop', new Usage('anthropic', 'judge-m', 7, 3));
    }

    private function writes(string $text, bool $loaded): AgentResult
    {
        return new AgentResult($text, null, $loaded ? [self::LOADED_DRAFT] : [], 'stop', new Usage('anthropic', 'm1', 1, 1));
    }

    public function test_a_second_retry_of_a_judge_is_sent_the_skill_the_first_visit_loaded_though_the_second_loaded_nothing()
    {
        $fake = $this->fake(
            $this->writes('A1', true), $this->verdict('fail'),
            $this->writes('A2', false), $this->verdict('fail'),
            $this->writes('A3', false), $this->verdict('pass'),
        );
        $run = $this->app->make(Interpreter::class)->run($this->judgedFlow(true), ['text' => 'How long?'], null, 'chat');

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertSame('A3', $run->output['text']);
        foreach ([2, 4] as $call) {
            $messages = $fake->specs[$call]->messages;
            $this->assertSame(['role' => 'assistant', 'text' => 'A'.($call / 2), 'loaded' => ['draft-message']], end($messages), "The agent's call {$call}.");
        }

        // What the judge reads and keeps is what it is with no skill in the flow at all.
        $this->fake(
            $this->writes('A1', false), $this->verdict('fail'),
            $this->writes('A2', false), $this->verdict('fail'),
            $this->writes('A3', false), $this->verdict('pass'),
        );
        $without = $this->app->make(Interpreter::class)->run($this->judgedFlow(false), ['text' => 'How long?'], null, 'chat');
        $this->assertSame('done', $without->status, (string) $without->error);
        $judged = fn ($run) => $run->steps()->where('node_id', 'check')->orderBy('sequence')->get()->map(fn ($step) => [$step->port, $step->input, $step->output])->all();
        $this->assertCount(3, $judged($run));
        $this->assertSame($judged($without), $judged($run));
    }

    /** The spec of a node whose history builder returns these messages, in a version that holds these skills. */
    private function specWithHistory(array $messages, array $config, mixed $skills): AgentSpec
    {
        $this->registry->history('kept', fn () => $messages);
        $context = $this->holding($skills);
        $context->thread = new Thread;

        return $this->specFor(['history' => 'kept'] + $config, $context);
    }

    public function test_an_assistant_message_keeps_of_its_loaded_the_skills_the_node_is_given()
    {
        $messages = [['role' => 'user', 'text' => 'Hi.'], ['role' => 'assistant', 'text' => 'Dear Ann.', 'loaded' => ['draft-message', 'gone']]];
        $held = ['draft-message' => self::DRAFT, 'policy' => self::POLICY];

        $spec = $this->specWithHistory($messages, ['skills' => ['draft-message']], $held);
        $this->assertSame(['role' => 'assistant', 'text' => 'Dear Ann.', 'loaded' => ['draft-message']], $spec->messages[1]);
        $this->assertSame(['role' => 'user', 'text' => 'Hi.'], $spec->messages[0]);

        foreach ([[], ['skills' => ['policy']]] as $config) {
            $spec = $this->specWithHistory($messages, $config, $held);
            $this->assertSame(['role', 'text'], array_keys($spec->messages[1]), json_encode($config));
        }
    }

    public function test_a_load_of_a_skill_the_node_is_now_given_at_once_is_not_kept()
    {
        $held = ['draft-message' => self::DRAFT, 'policy' => self::POLICY];
        $messages = [['role' => 'user', 'text' => 'Hi.'], ['role' => 'assistant', 'text' => 'Dear Ann.', 'loaded' => ['draft-message']], ['role' => 'assistant', 'text' => 'Again.', 'loaded' => ['draft-message', 'policy']]];

        $spec = $this->specWithHistory($messages, ['skills' => ['draft-message', 'policy'], 'preload' => ['draft-message']], $held);

        $this->assertSame(['role', 'text'], array_keys($spec->messages[1]));
        $this->assertSame(['role' => 'assistant', 'text' => 'Again.', 'loaded' => ['policy']], $spec->messages[2]);
        $this->assertSame(1, substr_count($spec->instructions, 'Write it short and kind.'));

        $spec = $this->specWithHistory($messages, ['skills' => ['draft-message', 'policy'], 'preload' => ['draft-message', 'policy']], $held);
        $this->assertSame(['role', 'text'], array_keys($spec->messages[1]));
        $this->assertSame(['role', 'text'], array_keys($spec->messages[2]));
        $this->assertSame(1, substr_count($spec->instructions, 'Write it short and kind.'));
        $this->assertSame(1, substr_count($spec->instructions, 'Quote the policy.'));
        foreach ($spec->messages as $message) {
            $this->assertArrayNotHasKey('loaded', $message);
        }
    }

    public function test_a_loaded_that_is_not_a_list_of_names_is_read_tolerantly()
    {
        $held = ['draft-message' => self::DRAFT, 'policy' => self::POLICY];
        $cases = [
            [['draft-message', 5, null, ['policy'], 'gone', 'policy', 'draft-message'], ['draft-message', 'policy']],
            ['draft-message', null],
            [['a' => 'draft-message'], ['draft-message']],
            [[5, 6], null],
            [[], null],
        ];
        foreach ($cases as [$loaded, $kept]) {
            $spec = $this->specWithHistory([['role' => 'assistant', 'text' => 'Done.', 'loaded' => $loaded]], ['skills' => ['draft-message', 'policy']], $held);
            $this->assertSame($kept === null ? ['role', 'text'] : ['role', 'text', 'loaded'], array_keys($spec->messages[0]), json_encode($loaded));
            if ($kept !== null) {
                $this->assertSame($kept, $spec->messages[0]['loaded'], json_encode($loaded));
            }
        }
    }

    public function test_a_skill_is_kept_on_the_first_message_that_names_it_and_only_an_assistant_message_keeps_any()
    {
        $held = ['draft-message' => self::DRAFT, 'policy' => self::POLICY];
        $config = ['skills' => ['draft-message', 'policy']];

        $spec = $this->specWithHistory([
            ['role' => 'user', 'text' => 'One'],
            ['role' => 'assistant', 'text' => 'A', 'loaded' => ['draft-message']],
            ['role' => 'user', 'text' => 'Two'],
            ['role' => 'assistant', 'text' => 'B', 'loaded' => ['draft-message', 'policy']],
        ], $config, $held);
        $this->assertSame([
            ['role' => 'user', 'text' => 'One'],
            ['role' => 'assistant', 'text' => 'A', 'loaded' => ['draft-message']],
            ['role' => 'user', 'text' => 'Two'],
            ['role' => 'assistant', 'text' => 'B', 'loaded' => ['policy']],
        ], $spec->messages);

        $spec = $this->specWithHistory([
            ['role' => 'assistant', 'text' => 'A', 'loaded' => ['draft-message']],
            ['role' => 'assistant', 'text' => 'B', 'loaded' => ['draft-message']],
        ], $config, $held);
        $this->assertSame([['role' => 'assistant', 'text' => 'A', 'loaded' => ['draft-message']], ['role' => 'assistant', 'text' => 'B']], $spec->messages);

        $spec = $this->specWithHistory([
            ['role' => 'user', 'text' => 'One', 'loaded' => ['draft-message']],
            ['role' => 'assistant', 'text' => 'A', 'loaded' => ['draft-message']],
        ], $config, $held);
        $this->assertSame([['role' => 'user', 'text' => 'One'], ['role' => 'assistant', 'text' => 'A', 'loaded' => ['draft-message']]], $spec->messages);
    }

    public function test_a_skill_two_turns_loaded_is_named_by_the_first_answer_only_on_the_third_turn()
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->threadFile());
        $thread = $plexus->thread('kept');
        $fake = $this->fake($this->loading(), $this->loading(), $this->plain());

        $plexus->run('kept', ['text' => 'One'], $thread, $version);
        $plexus->run('kept', ['text' => 'Two'], $thread, $version);
        $third = $plexus->run('kept', ['text' => 'Three'], $thread, $version);

        $this->assertSame('done', $third->status, (string) $third->error);
        $this->assertSame([
            ['role' => 'user', 'text' => 'One'],
            ['role' => 'assistant', 'text' => 'Dear Ann.', 'loaded' => ['draft-message']],
            ['role' => 'user', 'text' => 'Two'],
            ['role' => 'assistant', 'text' => 'Dear Ann.'],
        ], $fake->specs[2]->messages);
    }

    public function test_the_step_keeps_the_messages_the_spec_was_given()
    {
        $this->registry->history('kept', fn () => [['role' => 'user', 'text' => 'Hi.'], ['role' => 'assistant', 'text' => 'Dear Ann.', 'loaded' => ['draft-message', 'gone']]]);
        $context = $this->holding(['draft-message' => self::DRAFT]);
        $context->thread = new Thread;
        $fake = $this->fake($this->answer());

        $this->node()->run(['instructions' => 'x', 'max_steps' => 3, 'history' => 'kept', 'skills' => ['draft-message']], $context);

        $kept = [['role' => 'user', 'text' => 'Hi.'], ['role' => 'assistant', 'text' => 'Dear Ann.', 'loaded' => ['draft-message']]];
        $this->assertSame($kept, $fake->specs[0]->messages);
        $this->assertSame(['prompt' => 'hi', 'messages' => $kept], $context->taken());
    }

    /** The context of the node write on a judge's retry: its first reply was refused, and its first visit made these calls. */
    private function retrying(mixed $calls): RunContext
    {
        $context = $this->holding(['draft-message' => self::DRAFT]);
        $context->nodeId = 'write';
        $context->put('write', ['text' => 'A1', 'tool_calls' => $calls]);
        $context->set('asked.write', 'How long?');
        $context->set('feedback.write', ['reply' => 'A1', 'reason' => 'too wide']);

        return $context;
    }

    public function test_the_retry_of_an_agent_that_loaded_a_skill_is_sent_the_load_with_its_earlier_reply()
    {
        $load = ['name' => FlowAgent::loader(), 'arguments' => ['name' => 'draft-message'], 'result' => 'Loaded the skill "draft-message".'];
        $context = $this->retrying([$load, $load]);

        $spec = $this->specFor(['skills' => ['draft-message']], $context);

        $this->assertSame(
            [['role' => 'user', 'text' => 'How long?'], ['role' => 'assistant', 'text' => 'A1', 'loaded' => ['draft-message']]],
            $spec->messages,
        );
        $this->assertSame('That reply was not accepted: too wide Write the reply again.', $spec->prompt);
        $this->assertSame(['prompt' => $spec->prompt, 'messages' => $spec->messages], $context->taken());
    }

    public function test_the_retry_of_a_first_visit_that_loaded_nothing_adds_no_key()
    {
        $failed = ['name' => FlowAgent::loader(), 'arguments' => ['name' => 'draft-message'], 'result' => 'Skill [draft-message] does not exist.'];

        foreach ([[], [$failed], 'odd'] as $calls) {
            $spec = $this->specFor(['skills' => ['draft-message']], $this->retrying($calls));

            $this->assertSame([['role' => 'user', 'text' => 'How long?'], ['role' => 'assistant', 'text' => 'A1']], $spec->messages);
        }
    }

    public function test_a_visit_that_is_no_retry_forgets_what_the_retries_before_it_carried()
    {
        // A loop led back to the node without a judge's feedback: its turn starts again, and a retry of that new
        // turn must not name a skill the reply it sends back was written without.
        $context = $this->holding(['draft-message' => self::DRAFT]);
        $context->nodeId = 'write';
        $context->set('loaded.write', ['draft-message']);

        $this->specFor(['skills' => ['draft-message']], $context);
        $context->put('write', ['text' => 'A2', 'tool_calls' => []]);
        $context->set('feedback.write', ['reply' => 'A2', 'reason' => 'too wide']);
        $retry = $this->specFor(['skills' => ['draft-message']], $context);

        $this->assertSame(['role' => 'assistant', 'text' => 'A2'], $retry->messages[1]);
    }

    /** A tool the model sees under the name given, for a test that needs several of them. */
    private static function named(string $name): Tool
    {
        return new class($name) implements Tool
        {
            public function __construct(private readonly string $name) {}

            public function name(): string
            {
                return $this->name;
            }

            public function description(): string
            {
                return "The tool {$this->name}.";
            }

            public function handle(Request $request): string
            {
                return 'done';
            }

            public function schema(JsonSchema $schema): array
            {
                return [];
            }
        };
    }

    public function test_the_catalog_lists_the_skills_by_name_and_the_tools_they_bring_follow_the_nodes_order()
    {
        foreach (['lookup', 'refund', 'send_message'] as $tool) {
            $this->registry->tool($tool, fn () => self::named($tool));
        }
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push($this->anthropic([['type' => 'text', 'text' => 'Done.']]))]);

        $this->node()->run(
            ['instructions' => 'x', 'max_steps' => 3, 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'skills' => ['refund-policy', 'draft-message']],
            $this->holding(['draft-message' => self::DRAFT, 'refund-policy' => self::POLICY]),
        );

        $tools = collect(json_decode(json_encode(Http::recorded()->first()[0]->data()['tools']), true))->keyBy('name');
        // The tools of refund-policy (lookup, refund), then those of draft-message not already given (send_message).
        $this->assertSame(['lookup', 'refund', 'send_message', 'LoadSkill'], $tools->keys()->all());
        // The SDK lists its catalog, and the names the loader takes, by name.
        $this->assertStringEndsWith(
            "Available skills:\n- draft-message: Draft a message to a customer.\n- refund-policy: Answer from the refund policy.",
            $tools['LoadSkill']['description'],
        );
        $this->assertSame(['draft-message', 'refund-policy'], $tools['LoadSkill']['input_schema']['properties']['name']['enum']);
    }

    public function test_a_version_runs_its_own_text_whatever_the_library_holds_since()
    {
        $base = sys_get_temp_dir().'/plexus-agent-skills-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($base.'/other');
        file_put_contents($base.'/other/SKILL.md', "---\ndescription: Another skill.\n---\nAnother text.\n");
        config(['plexus.skills.paths' => [$base]]);
        LibraryRow::create(['name' => 'draft-message', 'description' => 'Draft a message to a customer.', 'instructions' => 'The text the version took.', 'tools' => []]);
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'Be brief.', 'skills' => ['draft-message'], 'max_steps' => 2]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->registry);
        $copies = Version::copiesFor($graph->nodes(), new Library);
        $version = Version::draft(Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']), $graph, skills: $copies['skills']);
        $loaded = [];
        Event::listen(StartingStep::class, function (StartingStep $step) use (&$loaded) {
            $results = collect($step->messages)->filter(fn ($message) => $message instanceof ToolResultMessage)->flatMap(fn (ToolResultMessage $message) => $message->toolResults);
            foreach ($results as $result) {
                $loaded[] = $result->text();
            }
        });
        $changes = [
            'the row edited' => fn () => LibraryRow::query()->update(['instructions' => 'A text written since.']),
            'the row deleted' => fn () => LibraryRow::query()->delete(),
            'the paths emptied' => fn () => config(['plexus.skills.paths' => []]),
        ];

        try {
            foreach ($changes as $change) {
                $change();
                FlowAgent::fake([new ToolCall('call_1', 'LoadSkill', ['name' => 'draft-message']), 'Dear Ann.']);
                $run = $this->app->make(Interpreter::class)->run($version->fresh(), ['text' => 'Write to Ann.'], null, 'chat');
                $this->assertSame('done', $run->status, (string) $run->error);
            }
        } finally {
            File::deleteDirectory($base);
        }

        $this->assertSame(array_fill(0, 3, "<skill_content name=\"draft-message\">\nThe text the version took.\n</skill_content>"), $loaded);
    }

    public function test_a_version_holding_a_skill_is_evaluated_and_activated_by_a_mark_tied_to_the_hash_over_its_copies()
    {
        $plexus = $this->app->make(Plexus::class);
        $copy = ['description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.', 'tools' => []];
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config'] += ['skills' => ['draft-message'], 'max_steps' => 2];
        $file['version']['skills'] = ['draft-message' => $copy];
        unset($file['hash']);
        $version = $plexus->import($file);
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $set['runs'] = 1;
        $plexus->cases('decide', $set);
        $fake = $this->fake(...array_map(fn (array $structured) => new AgentResult('', $structured, [], 'stop', new Usage('anthropic', 'm1', 1, 1)), [
            ['kind' => 'decline', 'lang' => 'en', 'text' => ''], ['kind' => 'decline', 'lang' => 'en', 'text' => ''], ['kind' => 'decline', 'lang' => 'en', 'text' => ''],
            ['kind' => 'answer', 'lang' => 'en', 'text' => 'We build agent flows for Laravel.'], ['kind' => 'answer', 'lang' => 'en', 'text' => 'A flow of 3 steps is quick.'],
        ]));

        $evaluation = $this->app->make(Evaluator::class)->play($version);
        $version = $version->fresh();
        $version->activate();

        $this->assertSame('passed', $evaluation->status);
        $this->assertSame(['draft-message'], array_column($fake->specs[0]->skills, 'name'));
        $this->assertSame(hash('sha256', Canonical::json([
            'graph' => $version->graph, 'knowledge' => $version->knowledge, 'host' => $version->host, 'skills' => ['draft-message' => $copy],
        ])), $version->hash);
        $this->assertSame($version->hash, $evaluation->version_hash);
        $this->assertSame($version->hash, $version->evaluation['hash']);
        $this->assertSame('active', $version->fresh()->state);
    }

    public function test_the_second_turn_of_an_evaluations_case_is_given_the_skill_the_first_turn_loaded()
    {
        $plexus = $this->app->make(Plexus::class);
        $copy = ['description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.', 'tools' => []];
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config'] += ['skills' => ['draft-message'], 'max_steps' => 2];
        $file['version']['skills'] = ['draft-message' => $copy];
        unset($file['hash']);
        $version = $plexus->import($file);
        $plexus->cases('decide', [
            'runs' => 1,
            'groups' => ['answering' => ['kind' => 'quality']],
            'cases' => [[
                'id' => 'two-turns',
                'group' => 'answering',
                'turns' => ['What do you build?', 'And how long does it take?'],
                'checks' => [['use' => 'ends_at', 'node' => 'answered']],
                'good' => [['text' => 'About a day.', 'fixed' => false, 'ended_at' => 'answered']],
                'bad' => [['text' => 'I cannot help with that.', 'fixed' => true, 'ended_at' => 'declined']],
            ]],
        ]);
        $answer = fn (array $calls, string $text) => new AgentResult('', ['kind' => 'answer', 'lang' => 'en', 'text' => $text], $calls, 'stop', new Usage('anthropic', 'm1', 1, 1));
        $fake = $this->fake($answer([self::LOADED_DRAFT], 'Agent flows.'), $answer([], 'About a day.'));

        $evaluation = $this->app->make(Evaluator::class)->play($version);

        $this->assertSame('passed', $evaluation->status);
        $this->assertSame([['role' => 'user', 'text' => 'What do you build?'], ['role' => 'assistant', 'text' => 'Agent flows.', 'loaded' => ['draft-message']]], $fake->specs[1]->messages);
        $this->assertSame([], $fake->specs[0]->messages);
    }

    private const STRUCTURE = ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']];

    private function replied(string $text, array $calls, string $finish): AgentResult
    {
        return new AgentResult($text, null, $calls, $finish, new Usage('anthropic', 'm1', 10, 5));
    }

    private const LOAD = ['name' => 'LoadSkill', 'arguments' => ['name' => 'draft-message'], 'result' => 'Loaded the skill "draft-message".'];

    private const SEND = ['name' => 'send_message', 'arguments' => ['to' => 'Ann'], 'result' => 'sent'];

    public function test_a_reply_that_only_loaded_a_skill_and_gave_no_structure_fails_as_it_would_have_without_it()
    {
        $this->fake($this->replied('', [self::LOAD], 'stop'));

        try {
            $this->node()->run(['instructions' => 'x', 'skills' => ['draft-message'], 'max_steps' => 2, 'output' => self::STRUCTURE], $this->holding(['draft-message' => self::DRAFT]));
            $this->fail('The step should have failed.');
        } catch (AgentFailed $error) {
            $this->assertSame('The model did not answer in the structure the node asks for.', $error->getMessage());
            $this->assertSame('structure', $error->kind);
        }
    }

    public function test_a_reply_that_loaded_a_skill_and_was_cut_short_leaves_by_cut()
    {
        $config = ['instructions' => 'x', 'skills' => ['draft-message'], 'max_steps' => 2, 'stops' => ['cut']];
        $this->fake($this->replied('{"te', [self::LOAD], 'length'), $this->replied('', [self::LOAD], 'length'));

        $structured = $this->node()->run($config + ['output' => self::STRUCTURE], $this->holding(['draft-message' => self::DRAFT]));
        $this->assertSame('cut', $structured->port);
        $this->assertSame(['text' => '', 'finish' => 'length'], $structured->output);

        $this->assertSame('cut', $this->node()->run($config, $this->holding(['draft-message' => self::DRAFT]))->port);
    }

    public function test_a_host_tool_called_counts_as_today_with_or_without_a_load()
    {
        $this->fake(
            $this->replied('', [self::SEND], 'stop'),
            $this->replied('', [self::LOAD, self::SEND], 'length'),
            $this->replied('', [self::SEND], 'length'),
        );
        $config = ['instructions' => 'x', 'skills' => ['draft-message'], 'max_steps' => 3];

        $this->assertSame('out', $this->node()->run($config, $this->holding(['draft-message' => self::DRAFT]))->port);
        $loaded = $this->node()->run($config + ['output' => self::STRUCTURE, 'stops' => ['cut']], $this->holding(['draft-message' => self::DRAFT]));
        $this->assertSame('out', $loaded->port);
        $this->assertSame([self::LOAD, self::SEND], $loaded->output['tool_calls']);
        $this->assertSame('out', $this->node()->run(['instructions' => 'x', 'output' => self::STRUCTURE, 'stops' => ['cut']], new RunContext(['text' => 'hi']))->port);
    }

    /** @return array<string, array{0: \Closure, 1: string}> */
    public static function loaders(): array
    {
        $refused = 'The tool "loader" is laravel/ai\'s skill loader: Plexus gives an agent its skills itself, so it cannot be registered as a tool.';
        $named = 'The tool "loader" is named LoadSkill, as the tool that loads a skill is: give it another name.';

        return [
            'the loader itself' => [fn () => new LoadSkill, $refused],
            'a loader of its own' => [fn () => new class extends LoadSkill {}, $refused],
            'a tool the model would see as the loader' => [fn () => new class implements Tool
            {
                public function name(): string
                {
                    return 'LoadSkill';
                }

                public function description(): string
                {
                    return 'Loads.';
                }

                public function handle(Request $request): string
                {
                    return 'loaded';
                }

                public function schema(JsonSchema $schema): array
                {
                    return [];
                }
            }, $named],
        ];
    }

    #[DataProvider('loaders')]
    public function test_a_refused_loader_run_through_the_interpreter_is_a_failed_step_that_asked_no_model(\Closure $tool, string $sentence)
    {
        $this->registry->tool('loader', $tool);
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'Be brief.', 'tools' => ['loader'], 'skills' => ['draft-message'], 'max_steps' => 3]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->registry);
        $copy = ['description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.', 'tools' => []];
        $version = Version::draft(Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']), $graph, skills: ['draft-message' => $copy]);
        FlowAgent::fake(['ok']);

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'Write to Ann.'], null, 'chat');

        $this->assertSame('failed', $run->status);
        $this->assertNull($run->cost_usd);
        $step = $run->steps()->where('node_id', 'ask')->sole();
        $this->assertSame('UnexpectedValueException: '.$sentence, $step->error);
        $this->assertSame('node', $step->failure);
        $this->assertSame(
            [null, null, 0, 0, 0, 0, null],
            [$step->provider, $step->model, $step->input_tokens, $step->output_tokens, $step->cache_read_tokens, $step->cache_write_tokens, $step->cost_usd],
        );
        FlowAgent::assertNeverPrompted();
    }

    #[DataProvider('loaders')]
    public function test_a_registered_tool_that_is_or_is_named_as_the_loader_is_refused_before_any_call(\Closure $tool, string $sentence)
    {
        $this->registry->tool('lookup', LookupTool::class);
        $this->registry->tool('loader', $tool);

        // With skills and without: the loader is Plexus's to give.
        foreach ([[], $this->skillSpec()->skills] as $skills) {
            FlowAgent::fake(['ok']);
            try {
                $this->caller()->call($this->skillSpec(['tools' => ['lookup', 'loader'], 'skills' => $skills]));
                $this->fail('The tool should have been refused.');
            } catch (\UnexpectedValueException $error) {
                $this->assertSame($sentence, $error->getMessage());
            }
            FlowAgent::assertNeverPrompted();
        }
    }
}
