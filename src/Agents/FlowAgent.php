<?php

namespace NeuroMomentum\Plexus\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchema as Schema;
use Illuminate\Support\Collection;
use Laravel\Ai\Attributes\CacheInstructions;
use Laravel\Ai\Attributes\CacheToolDefinitions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasSkills;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Promptable;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Skills\Skill;
use Laravel\Ai\Tools\LoadSkill;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;

/**
 * A laravel/ai agent made from one AgentSpec. Its instructions are the same for every run of a version, so they are
 * cached. It always implements HasStructuredOutput: the SDK asks for a structure only when schema() is filled, and a
 * second class would need faking apart from this one.
 */
#[CacheInstructions]
#[CacheToolDefinitions]
final class FlowAgent implements Agent, Conversational, HasProviderOptions, HasSkills, HasStructuredOutput, HasTools
{
    use Promptable;

    /** What the turns that have ended used. */
    private TextUsage $used;

    /** Who answered the last turn that ended; null before the first has. */
    private ?Meta $answeredBy = null;

    /** @param  list<Tool>  $tools */
    public function __construct(private readonly AgentSpec $spec, private readonly array $tools = [])
    {
        $this->used = new TextUsage;
    }

    /** The SDK's exception carries no usage, so an agent keeps the count of each turn as the SDK reports its end. */
    public static function turnEnded(StepCompleted $event): void
    {
        if ($event->agent instanceof self) {
            $event->agent->used = $event->agent->used->add($event->response->usage);
            $event->agent->answeredBy = $event->response->meta;
        }
    }

    public function used(): TextUsage
    {
        return $this->used;
    }

    public function answeredBy(): ?Meta
    {
        return $this->answeredBy;
    }

    public function instructions(): string
    {
        return $this->spec->instructions;
    }

    /**
     * Role and text only: no reasoning of an earlier turn is sent back. An assistant message that loaded skills is
     * sent as those loads, answered from this spec's skills, then its text, so the model does not load them again.
     */
    public function messages(): iterable
    {
        $messages = [];
        $count = 0;

        foreach ($this->spec->messages as $message) {
            if ($message['role'] !== 'assistant') {
                $messages[] = new UserMessage($message['text']);

                continue;
            }

            $loads = self::reloads($message, $this->spec->skills);

            if ($loads !== []) {
                $calls = new Collection;
                $results = new Collection;

                foreach ($loads as ['name' => $name, 'text' => $text]) {
                    // A counter over the request's calls, nine alphanumerics: no message key can spoil it, and a
                    // provider that wants short alphanumeric ids accepts it. The same id is the call's result id,
                    // which is all OpenAI, Azure OpenAI and xAI read to pair the call with its output.
                    $id = sprintf('plx%06d', ++$count);
                    $arguments = ['name' => $name];
                    $calls->push(new ToolCall($id, self::loader(), $arguments, resultId: $id));
                    $results->push(new ToolResult($id, self::loader(), $arguments, $text, resultId: $id));
                }

                $messages[] = new AssistantMessage('', $calls);
                $messages[] = new ToolResultMessage($results);
            }

            $messages[] = new AssistantMessage($message['text']);
        }

        return $messages;
    }

    /**
     * The loads an assistant message is sent as before its text, in the order its `loaded` names them; a name the
     * copies do not hold is skipped. Their text counts against `plexus.max_prompt_bytes`.
     *
     * @param  array{role: string, text: string, loaded?: mixed}|\ArrayAccess<string, mixed>  $message
     * @param  list<array{name: string, description: string, instructions: string}>  $skills  a spec's skills
     * @return list<array{name: string, text: string}>
     */
    public static function reloads(array|\ArrayAccess $message, array $skills): array
    {
        $held = array_column($skills, 'name');
        // A host's history builder may put anything under `loaded`: only the strings of an array are names.
        $loaded = is_array($message['loaded'] ?? null) ? $message['loaded'] : [];
        $names = array_values(array_filter($loaded, fn ($name) => is_string($name) && in_array($name, $held, true)));
        if ($names === []) {
            return [];
        }

        $loader = new LoadSkill(array_map(self::skill(...), $skills));

        return array_map(fn (string $name) => ['name' => $name, 'text' => (string) $loader->handle(new Request(['name' => $name]))], $names);
    }

    public function tools(): iterable
    {
        return $this->tools;
    }

    /**
     * The result a successful load of a skill is stored with in place of its instructions, `%s` its name: written by
     * {@see LaravelAiCaller} and matched by the dashboard's run, so the two never differ.
     */
    public const LOADED = 'Loaded the skill "%s".';

    /**
     * The name the model sees the SDK's skill loader by, as the SDK resolves it: the one place Plexus reads it, to
     * refuse a host's tool of that name and to tell a load among a reply's tool calls.
     */
    public static function loader(): string
    {
        return ToolNameResolver::resolve(new LoadSkill);
    }

    /**
     * The version's copies, each with no directory and no files behind it, so the SDK's loader can read nothing but
     * the instructions. With none, the SDK adds no loader.
     *
     * @return list<Skill>
     */
    public function skills(): iterable
    {
        return array_map(self::skill(...), $this->spec->skills);
    }

    /**
     * What the SDK's own loader answers for a load of one copy: the text a skill given at once is told in place of
     * a load, so the two never differ.
     *
     * @param  array{name: string, description: string, instructions: string}  $skill
     */
    public static function loadText(array $skill): string
    {
        return (string) (new LoadSkill([self::skill($skill)]))->handle(new Request(['name' => $skill['name']]));
    }

    private static function skill(array $skill): Skill
    {
        return new Skill($skill['name'], $skill['description'], $skill['instructions']);
    }

    public function providerOptions(Lab|string $provider): array
    {
        return $this->spec->options;
    }

    /**
     * The graph's schema as the SDK wants it: its properties, each a Type. JsonSchema::fromArray()
     * makes one ObjectType whose properties cannot be read back, so each property is made alone.
     */
    public function schema(JsonSchema $schema): array
    {
        $types = [];

        foreach (self::properties($this->spec->schema ?? []) as $name => [$definition, $required]) {
            $types[$name] = self::type($definition, $required);
        }

        return $types;
    }

    /**
     * The properties of an output schema as a run builds them, each with whether it is required: the order of
     * {@see ordered()}, the names as stored. A draft asks the same ({@see unbuildable()}), so the two cannot drift.
     *
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function properties(array $schema): array
    {
        $ordered = self::ordered($schema);
        $required = array_flip(array_values(array_filter(is_array($ordered['required'] ?? null) ? $ordered['required'] : [], 'is_string')));
        $properties = [];

        foreach ($ordered['properties'] ?? [] as $name => $definition) {
            $properties[$name] = [$definition, isset($required[$name])];
        }

        return $properties;
    }

    /** One property's type, as the SDK wants it; the SDK's own exception when it cannot build the definition. */
    public static function type(mixed $definition, bool $required): mixed
    {
        $type = Schema::fromArray($definition);
        if ($required) {
            $type->required();
        }

        return $type;
    }

    /**
     * The sentence for each property of an output schema that a run could not build, by property name. An error (a
     * TypeError names a server path) is told without its message; a property that builds is not named.
     *
     * @param  ?\Closure  $build  how a property is built, (definition, required) => type; a run's own by default
     * @return array<string, string>
     */
    public static function unbuildable(array $schema, ?\Closure $build = null): array
    {
        $build ??= self::type(...);
        $failed = [];

        foreach (self::properties($schema) as $name => [$definition, $required]) {
            if (! is_array($definition) || ($definition !== [] && array_is_list($definition))) {
                $failed[$name] = "output.properties.{$name} must be a JSON Schema object";

                continue;
            }
            try {
                $build($definition, $required);
            } catch (\Exception $e) {
                $failed[$name] = "output.properties.{$name} cannot be built: {$e->getMessage()}";
            } catch (\Throwable) {
                $failed[$name] = "output.properties.{$name} cannot be built";
            }
        }

        return $failed;
    }

    /**
     * A schema with every object's properties in the order of its `required` list, then the others as stored. A
     * model writes its fields in the order it is asked for them; a version stores keys sorted, so the list keeps it.
     * It reaches an object in `properties` and in `items`, and no deeper construct.
     */
    private static function ordered(array $schema): array
    {
        if (is_array($schema['properties'] ?? null)) {
            $properties = [];
            foreach (is_array($schema['required'] ?? null) ? $schema['required'] : [] as $name) {
                if (is_string($name) && array_key_exists($name, $schema['properties'])) {
                    $properties[$name] = $schema['properties'][$name];
                }
            }
            $properties += $schema['properties'];
            $schema['properties'] = array_map(fn ($property) => is_array($property) ? self::ordered($property) : $property, $properties);
        }
        if (is_array($schema['items'] ?? null)) {
            $schema['items'] = self::ordered($schema['items']);
        }

        return $schema;
    }

    public function maxTokens(): ?int
    {
        return $this->spec->maxTokens;
    }

    public function maxSteps(): int
    {
        return $this->spec->maxSteps;
    }

    public function temperature(): ?float
    {
        return $this->spec->temperature;
    }
}
