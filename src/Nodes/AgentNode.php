<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Loads;

class AgentNode extends Node
{
    use CallsTheModel;

    /** The history read when the node names none. */
    public const string USUAL_HISTORY = 'thread';

    /** The turns the model may take when the node says no number. */
    public const int USUAL_STEPS = 1;

    private const DEFAULT_PROMPT = '{{ input.text }}';

    public function __construct(private readonly Registry $registry, private readonly Caller|\Closure $caller) {}

    public function type(): string
    {
        return 'agent';
    }

    public function ports(array $config): array
    {
        return ['out', ...$this->stops($config)];
    }

    public function callsModel(): bool
    {
        return true;
    }

    public function uses(array $config): array
    {
        $tools = $config['tools'] ?? [];
        $uses = [];
        foreach (is_array($tools) ? $tools : [] as $tool) {
            if (is_string($tool)) {
                $uses[] = "tool:{$tool}";
            }
        }

        return [...$uses, ...$this->historyUses($config, self::USUAL_HISTORY)];
    }

    public function problems(array $config): array
    {
        $problems = [];

        if (! is_string($config['instructions'] ?? null) || trim($config['instructions']) === '') {
            $problems[] = 'instructions must be a non-empty string';
        }

        array_push($problems, ...$this->historyProblems($config, self::USUAL_HISTORY));

        $tools = $config['tools'] ?? [];
        if (! is_array($tools)) {
            $problems[] = 'tools must be a list of tool names';
        } else {
            foreach ($tools as $tool) {
                if (! is_string($tool) || ! $this->registry->hasTool($tool)) {
                    $problems[] = 'no tool is registered as "'.(is_string($tool) ? $tool : '').'"';
                }
            }
        }

        array_push($problems, ...$this->skillsProblems($config));

        if (array_key_exists('prompt', $config) && ! is_string($config['prompt'])) {
            $problems[] = 'prompt must be a template string';
        }
        if (array_key_exists('max_steps', $config) && (! is_int($config['max_steps']) || $config['max_steps'] < 1 || $config['max_steps'] > 20)) {
            $problems[] = 'max_steps must be a whole number from 1 to 20';
        }

        array_push($problems, ...$this->modelProblems($config), ...$this->stopsProblems($config));

        // Without properties the SDK makes an unstructured call, and the step would fail after it was paid for.
        if (array_key_exists('output', $config)
            && (! is_array($config['output']) || ($config['output']['type'] ?? null) !== 'object'
                || ! is_array($config['output']['properties'] ?? null) || $config['output']['properties'] === [])) {
            $problems[] = 'output must be a JSON Schema object with type object and at least one property';
        }

        return $problems;
    }

    /**
     * What the node's own config can say of its skills. Whether the version holds them, and whether the tools they
     * bring are registered, is the version's to say when it is drafted.
     *
     * @return list<string>
     */
    private function skillsProblems(array $config): array
    {
        $problems = [];
        $skills = [];
        $listed = true;
        if (array_key_exists('skills', $config)) {
            $skills = $config['skills'];
            if (! is_array($skills) || ! array_is_list($skills) || array_filter($skills, fn ($name) => ! is_string($name)) !== []) {
                $problems[] = 'skills must be a list of skill names';
                $listed = false;
                $skills = [];
            }
        }

        // The shape is checked before anything reads the items: a list inside the list would not survive being
        // compared as a string. While it is wrong the turn rule below is left alone, for it cannot be told what is
        // given at once.
        $preload = [];
        $shaped = true;
        if (array_key_exists('preload', $config)) {
            $given = $config['preload'];
            if (! is_array($given) || ! array_is_list($given) || array_filter($given, fn ($name) => ! is_string($name)) !== []) {
                $problems[] = 'preload must be a list of skill names';
                $shaped = false;
            } else {
                // A name written twice is read once, as in `skills`, and an unknown one is said once.
                $preload = array_values(array_unique($given));
                foreach ($preload as $name) {
                    if ($listed && ! in_array($name, $skills, true)) {
                        $problems[] = "preload names \"{$name}\", which is not among the node's skills";
                    }
                }
            }
        }

        // With one step the SDK never runs a called tool, the loader included. A max_steps of the wrong kind is
        // already named on its own. A skill given at once is never loaded, so it takes no turn.
        $steps = $config['max_steps'] ?? self::USUAL_STEPS;
        if ($listed && $shaped && array_diff($skills, $preload) !== [] && is_int($steps) && $steps === 1) {
            $problems[] = 'an agent with skills needs max_steps of at least 2: loading a skill takes a turn of its own';
        }

        return $problems;
    }

    /**
     * The version's copies of the skills the node names, in the node's order, each once. The stored column may hold
     * anything, so it is read tolerantly: a name the version does not hold, or a copy that is not one, gives nothing
     * (the version's draft is where such a name is refused), and tools that are not names are left out.
     *
     * @return list<array{name: string, description: string, instructions: string, tools: list<string>}>
     */
    private function heldSkills(array $config, RunContext $context): array
    {
        $names = $config['skills'] ?? [];
        $held = $context->version?->skills;
        if (! is_array($names) || ! is_array($held)) {
            return [];
        }

        $skills = [];
        foreach ($names as $name) {
            $copy = is_string($name) ? ($held[$name] ?? null) : null;
            if (! is_array($copy) || isset($skills[$name])
                || ! is_string($copy['description'] ?? null) || ! is_string($copy['instructions'] ?? null)) {
                continue;
            }
            $tools = is_array($copy['tools'] ?? null) ? $copy['tools'] : [];
            $skills[$name] = [
                'name' => $name,
                'description' => $copy['description'],
                'instructions' => $copy['instructions'],
                'tools' => array_values(array_filter($tools, 'is_string')),
            ];
        }

        return array_values($skills);
    }

    /**
     * The skill names a stored `preload` gives: a list whose string items count, and anything else is none. The run
     * and the version's check of turns both read it so, so that they never differ on an odd shape.
     *
     * @return list<string>
     */
    public static function preloadNames(mixed $preload): array
    {
        if (! is_array($preload) || ! array_is_list($preload)) {
            return [];
        }

        return array_values(array_filter($preload, 'is_string'));
    }

    /**
     * The names of the held skills the node is given at once. The stored config may hold anything, so a `preload`
     * that is not a list is none, and a name that is no string, or not held, is left out.
     *
     * @param  list<array{name: string}>  $held  the skills the version holds for the node
     * @return list<string>
     */
    private function givenAtOnce(array $config, array $held): array
    {
        $preload = self::preloadNames($config['preload'] ?? null);

        return array_values(array_filter(array_column($held, 'name'), fn (string $name) => in_array($name, $preload, true)));
    }

    /**
     * The instructions followed by what a load of each skill given at once answers, in the order the node lists its
     * skills. Nothing of the run goes in, so a cache can hold them.
     *
     * @param  list<array{name: string, description: string, instructions: string}>  $skills
     * @param  list<string>  $given
     */
    private function withSkills(string $instructions, array $skills, array $given): string
    {
        foreach ($skills as $skill) {
            if (in_array($skill['name'], $given, true)) {
                $instructions .= "\n\n".FlowAgent::loadText($skill);
            }
        }

        return $instructions;
    }

    /**
     * The messages with their `loaded` cut to the skills this node may load. A history builder may return anything, so
     * `loaded` is read for its strings. A name is kept only on the first message that carries it, so a reloaded skill
     * is not sent again for every answer; only an assistant message keeps any, and one left with none loses the key.
     *
     * @param  list<string>  $given  the names of the skills the node may load, those not given at once
     */
    private function keepingLoads(array $messages, array $given): array
    {
        $seen = [];
        foreach ($messages as $at => $message) {
            if (! is_array($message) || ! array_key_exists('loaded', $message)) {
                continue;
            }
            $loaded = is_array($message['loaded']) && ($message['role'] ?? null) === 'assistant'
                ? array_values(array_filter(
                    array_unique(array_filter($message['loaded'], fn ($name) => is_string($name) && in_array($name, $given, true))),
                    fn ($name) => ! in_array($name, $seen, true),
                ))
                : [];
            $seen = [...$seen, ...$loaded];
            unset($message['loaded']);
            $messages[$at] = $loaded === [] ? $message : $message + ['loaded' => $loaded];
        }

        return $messages;
    }

    public function says(): ?string
    {
        return 'Asks a model one question and gives its answer to the next step. '
            .'The model can read the knowledge and call the tools you tick here.';
    }

    public function sections(): array
    {
        return [
            ['name' => 'asked', 'title' => 'What it is asked',
                'says' => 'The two texts the model reads on every call.'],
            ModelFields::section(ModelFields::ANSWERS),
            ['name' => 'sources', 'title' => 'Knowledge, tools and skills', 'when_empty' => ModelFields::NONE_TICKED,
                'says' => 'What the model can read and do beyond its instructions.'],
            ['name' => 'turns', 'title' => 'Conversation and turns',
                'says' => 'What the model remembers of the conversation, '
                    .'and how many times it may act before it answers.'],
            ['name' => 'answer', 'title' => 'What it answers', 'when_empty' => 'A text',
                'says' => 'The form of the answer, and where the run goes when the model gives none.'],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function form(): array
    {
        return [...self::asked(), ...ModelFields::form(), ...self::sources(), ...self::turns(), ...self::answer()];
    }

    /** @return list<array<string, mixed>> */
    private static function asked(): array
    {
        return [
            ['key' => 'instructions', 'label' => 'Instructions', 'kind' => 'long_text',
                'help' => 'Who the model is and how it should answer. It reads this before every message. Required.',
                'section' => 'asked'],
            ['key' => 'prompt', 'label' => 'Prompt', 'kind' => 'long_text',
                'help' => 'The message the model is asked. Leave it empty to ask the text the run was given. '
                    .'Write a text of your own, with values of earlier steps in it, to ask something else.',
                'template' => true, 'default' => self::DEFAULT_PROMPT, 'section' => 'asked'],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function sources(): array
    {
        return [
            ModelFields::knowledgeField('sources'),
            ['key' => 'tools', 'label' => 'Tools', 'kind' => 'names',
                'help' => 'What the model may do while it answers. '
                    .'Each ticked tool is an action of your application the model can call. '
                    .'Tick only what this step needs. The page Tools sets the limits of each.',
                'options' => 'tools', 'section' => 'sources'],
            ['key' => 'skills', 'label' => 'Skills', 'kind' => 'names',
                'help' => 'Instructions for one kind of task, which the model loads when it needs them. '
                    .'The tools a skill brings can be called from the start. '
                    .'Loading takes one turn, so count one more in Max steps for each skill it may load.',
                'options' => 'skills', 'section' => 'sources'],
            ['key' => 'preload', 'label' => 'Given at once', 'kind' => 'names',
                'help' => 'Of the ticked skills, those the model is given with its instructions on every call. '
                    .'No turn is spent on loading them.',
                'options' => 'skills', 'section' => 'sources'],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function turns(): array
    {
        return [
            ['key' => 'history', 'label' => 'History', 'kind' => 'choice',
                'help' => ModelFields::SEES.' '
                    .'With thread it reads every earlier message of this conversation and can follow up on them. '
                    .'With none it reads the prompt alone. Thread when left empty.',
                'options' => 'histories', 'also' => ['none' => 'None'], 'section' => 'turns',
                'when_empty' => self::USUAL_HISTORY],
            ['key' => 'max_steps', 'label' => 'Max steps', 'kind' => 'number',
                'help' => 'How many times the model may act before it must answer, from 1 to 20. '
                    .'Each time it calls tools is one turn and the answer is one more: '
                    .'a step that calls two tools one after the other needs 3. '
                    .'Left empty it is '.self::USUAL_STEPS.', which leaves no turn for a tool.',
                'section' => 'turns', 'when_empty' => self::USUAL_STEPS],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function answer(): array
    {
        return [
            ModelFields::stopsField('answer'),
            ['key' => 'output', 'label' => 'Structured answer', 'kind' => 'schema',
                'help' => 'Name fields here when later steps need parts of the answer, '
                    .'as a number of stars or a list of titles. The model must then answer in these fields, '
                    .'and a condition or a text after this step can read each one. '
                    .'Leave it empty for an answer in plain text.',
                'section' => 'answer'],
        ];
    }

    /** Only the prompt is a template (the instructions are sent as they are); it is {{ input.text }} when absent. */
    public function reads(array $config): array
    {
        return self::placeholders($config['prompt'] ?? null, self::DEFAULT_PROMPT);
    }

    /**
     * The reply, and under `structured` each property of the structured answer in the order a run asks for them: a
     * group and then each of its own, as deep as the groups go, and a list of groups as one row.
     */
    public function gives(array $config): ?array
    {
        $output = $config['output'] ?? null;

        return [
            ['path' => 'text', 'type' => 'string'],
            ['path' => 'finish', 'type' => 'string'],
            ['path' => 'structured', 'type' => 'group'],
            ...(self::isGroup($output) ? self::rowsOf($output, 'structured.') : []),
            ['path' => 'tool_calls', 'type' => 'any'],
            ['path' => 'turns', 'type' => 'integer'],
        ];
    }

    /**
     * The rows of a group's properties, each path under $at, a group's own after it.
     *
     * @return list<array{path: string, type: string, list?: true, fields?: list<array<string, mixed>>}>
     */
    private static function rowsOf(array $group, string $at): array
    {
        $rows = [];
        foreach (FlowAgent::properties($group) as $name => [$definition]) {
            $row = ['path' => "{$at}{$name}", ...self::typeOf($definition)];
            if ($row['type'] === 'group' && isset($row['list'])) {
                $row['fields'] = self::rowsOf($definition['items'], '');
            }
            $rows[] = $row;
            if (self::isGroup($definition)) {
                array_push($rows, ...self::rowsOf($definition, "{$at}{$name}."));
            }
        }

        return $rows;
    }

    /** Whether a schema is a group: an object that has properties, none among them or some. */
    private static function isGroup(mixed $definition): bool
    {
        return is_array($definition) && ($definition['type'] ?? null) === 'object' && is_array($definition['properties'] ?? null);
    }

    /**
     * A property's type as a row of gives() names it: a text, a number, an integer, a yes or no or a group, a list of
     * one of them, or any for every other schema.
     *
     * @return array{type: string, list?: true}
     */
    private static function typeOf(mixed $definition): array
    {
        $scalars = ['string', 'number', 'integer', 'boolean'];
        $type = is_array($definition) ? ($definition['type'] ?? null) : null;
        if (in_array($type, $scalars, true)) {
            return ['type' => $type];
        }
        if (self::isGroup($definition)) {
            return ['type' => 'group'];
        }
        $items = $type === 'array' ? ($definition['items'] ?? null) : null;
        if (self::isGroup($items)) {
            return ['type' => 'group', 'list' => true];
        }
        $item = is_array($items) ? ($items['type'] ?? null) : null;

        return in_array($item, $scalars, true) ? ['type' => $item, 'list' => true] : ['type' => 'any'];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $messages = $this->history($config, $context, self::USUAL_HISTORY);
        $path = 'feedback.'.$context->nodeId;
        $feedback = $context->nodeId === null ? null : $context->get($path);
        $asked = 'asked.'.$context->nodeId;
        $stored = $context->nodeId === null ? null : $context->get($asked);
        $carried = 'loaded.'.$context->nodeId;

        // A judge sent the reply back: the agent sees its turn as it was asked, then the feedback as the new
        // prompt, so the roles alternate as a provider requires. The feedback is used once. The turn is the
        // text kept from the first asking, since the template read now would see what the retry has added to the run.
        if (is_array($feedback) && is_string($stored)) {
            $context->forget($path);
            $messages[] = ['role' => 'user', 'text' => $stored];
            // What the node has loaded on its visits of this run is sent again with its reply, as a thread's turn is:
            // the retry must not load the skill a second time, nor answer without it. A visit that was sent the load
            // loads nothing, so the last visit alone would lose it on the next retry: the names are kept in the run.
            $loaded = array_values(array_unique([
                ...(is_array($kept = $context->get($carried)) ? array_values(array_filter($kept, 'is_string')) : []),
                ...Loads::of($context->get('nodes.'.$context->nodeId.'.tool_calls')),
            ]));
            $context->set($carried, $loaded);
            $messages[] = ['role' => 'assistant', 'text' => (string) $feedback['reply']] + ($loaded === [] ? [] : ['loaded' => $loaded]);
            $prompt = "That reply was not accepted: {$feedback['reason']} Write the reply again.";
        } else {
            $prompt = Template::render($config['prompt'] ?? self::DEFAULT_PROMPT, $context);
            if ($context->nodeId !== null) {
                $context->set($asked, $prompt);
                $context->forget($carried);
            }
        }

        $skills = $this->heldSkills($config, $context);
        $given = $this->givenAtOnce($config, $skills);
        $loadable = array_values(array_filter($skills, fn (array $skill) => ! in_array($skill['name'], $given, true)));
        $messages = $this->keepingLoads($messages, array_column($loadable, 'name'));

        // What the node read from the run, never what the version holds (instructions, knowledge, schema).
        $context->given(['prompt' => $prompt, 'messages' => $messages]);

        $tools = array_values($config['tools'] ?? []);
        foreach ($skills as $skill) {
            foreach ($skill['tools'] as $tool) {
                if (! in_array($tool, $tools, true)) {
                    $tools[] = $tool;
                }
            }
        }

        $spec = new AgentSpec(
            provider: $config['provider'] ?? null,
            model: $config['model'] ?? null,
            instructions: $this->withSkills($this->withKnowledge($config['instructions'], $config, $context), $skills, $given),
            messages: $messages,
            prompt: $prompt,
            tools: $tools,
            schema: $config['output'] ?? null,
            maxTokens: isset($config['max_tokens']) ? (int) $config['max_tokens'] : null,
            maxSteps: (int) ($config['max_steps'] ?? self::USUAL_STEPS),
            options: $config['options'] ?? [],
            timeout: $this->timeout($config, $context),
            skills: array_map(fn (array $skill) => array_diff_key($skill, ['tools' => true]), $loadable),
            temperature: $this->temperature($config),
        );

        $result = $this->callModel($spec);

        // What the node's own port can carry: the structure asked for, or a tool called instead; without a
        // schema, any text that is not blank. A load is not an answer: a reply whose only calls loaded a skill
        // counts as one that called no tool.
        $called = array_filter($result->toolCalls, fn (array $call) => ($call['name'] ?? null) !== FlowAgent::loader()) !== [];
        $usable = $called || ($spec->schema === null ? trim($result->text) !== '' : $result->structured !== null);
        // The turns the call took go beside whatever the step keeps, and only when the caller counted them.
        $turns = $result->turns === null ? [] : ['turns' => $result->turns];
        $stopped = $this->stopped($config, $result, $usable);
        if ($stopped !== null) {
            return new Outcome($stopped->port, $stopped->output + $turns, $stopped->usage);
        }

        if ($spec->schema !== null && ! $usable) {
            throw new AgentFailed('The model did not answer in the structure the node asks for.', $result->usage, 'structure');
        }

        return new Outcome('out', [
            'text' => $result->text,
            'structured' => $result->structured,
            'tool_calls' => $result->toolCalls,
            'finish' => $result->finish,
        ] + $turns, $result->usage);
    }
}
