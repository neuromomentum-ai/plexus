<?php

namespace NeuroMomentum\Plexus;

use Illuminate\Contracts\Container\Container;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Contracts\Tool;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Nodes\ToolNode;
use NeuroMomentum\Plexus\Skills\Library;
use Throwable;

/**
 * The description a registered tool gives the model and the arguments it names, read by making the tool as a run
 * makes it. A tool is made at most once a request, however many skills name it; what was read, or that it could not
 * be read, is kept by name. Scoped, not static, so a long-lived worker (Octane, a queue) makes it again next request.
 */
final class ToolDescriptions
{
    /** @var array<string, array{description: ?string, arguments: ?list<array<string, mixed>>}> */
    private array $read = [];

    public function __construct(private readonly Registry $registry, private readonly Container $container) {}

    /**
     * Making a tool runs the host's code, which may throw or fail to make a tool: the description is then null, which
     * the page says in a sentence of its own. It is not reported: the registry is read on every opening of a canvas,
     * and a run that makes the tool fails and says so. Text that is not UTF-8 is cleaned as the library's is.
     */
    public function of(string $name): ?string
    {
        return $this->read($name)['description'];
    }

    /**
     * The arguments the tool names, in its order, each as a field of an input is written, with its description:
     * `{name, description, type, required, one_of?, list?, fields?}`. One no form has a piece for is of the type `any`
     * and says `from_run`. Null where the tool cannot be made here or its schema cannot be read.
     *
     * @return ?list<array<string, mixed>>
     */
    public function arguments(string $name): ?array
    {
        return $this->read($name)['arguments'];
    }

    /**
     * What a tool's schema says of each argument, by name, with `field` for a list and a group, as arguments() says
     * it; empty where it cannot be read or names none.
     *
     * @return array<string, array{type: string, one_of: list<string>, required: bool, nullable: bool, field?: array<string, mixed>}>
     */
    public static function declared(Tool $tool): array
    {
        try {
            $schema = self::schema($tool);
        } catch (Throwable) {
            return [];
        }

        $required = $schema['required'] ?? [];
        $declared = [];
        foreach ($schema['properties'] ?? [] as $name => $said) {
            $declared[$name] = [
                'type' => self::type($said) ?? 'string',
                'one_of' => self::oneOf($said['enum'] ?? []),
                'required' => in_array((string) $name, $required, true),
                'nullable' => self::nullable($said),
            ] + (in_array(self::type($said), ['array', 'object'], true) ? ['field' => self::field((string) $name, $said, $required)] : []);
        }

        return $declared;
    }

    /**
     * The tool's arguments as one JSON Schema of an object; throws what the host's schema throws.
     *
     * @return array<string, mixed>
     */
    private static function schema(Tool $tool): array
    {
        $types = new JsonSchemaTypeFactory;

        return $types->object($tool->schema($types))->toArray();
    }

    /**
     * One argument, or a field of a group, as a field of an input is written. What must be given and may be null is not
     * required of a person.
     *
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private static function field(string $name, array $said, array $required): array
    {
        $description = $said['description'] ?? null;
        $list = (self::type($said) ?? 'string') === 'array';
        $item = $list ? (is_array($said['items'] ?? null) ? $said['items'] : []) : $said;
        $shape = self::shape($item, self::type($item) ?? ($list ? null : 'string'));

        return [
            'name' => $name,
            'description' => is_string($description) ? Library::text($description) : null,
            'type' => $shape['type'],
            'required' => in_array($name, $required, true) && ! self::nullable($said),
        ] + ($list ? ['list' => true] : []) + $shape;
    }

    /**
     * What a value is of a type: a plain one with the values it may be, a group of plain fields, or one too deep for
     * the form, which a run alone gives.
     *
     * @return array{type: string, one_of?: list<string>, fields?: list<array<string, mixed>>, from_run?: true}
     */
    private static function shape(array $said, ?string $type): array
    {
        $fields = $type === 'object' ? self::plainFields($said) : null;
        if ($fields !== null) {
            return ['type' => 'group', 'fields' => $fields];
        }
        if (in_array($type, [null, 'array', 'object'], true)) {
            return ['type' => 'any', 'from_run' => true];
        }
        $oneOf = self::oneOf($said['enum'] ?? []);

        return ['type' => $type] + ($oneOf === [] ? [] : ['one_of' => $oneOf]);
    }

    /**
     * The fields of an object that holds plain ones alone; null where it names none or one goes deeper.
     *
     * @return ?list<array<string, mixed>>
     */
    private static function plainFields(array $object): ?array
    {
        $fields = [];
        foreach ($object['properties'] ?? [] as $name => $said) {
            $type = self::type($said) ?? 'string';
            if ($type === 'array' || $type === 'object' || ! mb_check_encoding((string) $name, 'UTF-8')) {
                return null;
            }
            $field = self::field((string) $name, $said, $object['required'] ?? []);
            // A field's values are texts, and a number is none of them.
            $fields[] = $type === 'string' ? $field : array_diff_key($field, ['one_of' => true]);
        }

        return $fields === [] ? null : $fields;
    }

    /** The type a schema names beside null; null where it names none, as an `anyOf` does. */
    private static function type(array $said): ?string
    {
        return array_values(array_diff((array) ($said['type'] ?? []), ['null']))[0] ?? null;
    }

    private static function nullable(array $said): bool
    {
        return in_array('null', (array) ($said['type'] ?? []), true);
    }

    /** @return list<string> the named values as a template writes each */
    private static function oneOf(array $values): array
    {
        $named = array_filter($values, fn (mixed $value) => $value !== null);

        $written = fn (mixed $value) => Template::text($value instanceof \BackedEnum ? $value->value : $value);

        return array_values(array_map($written, $named));
    }

    /** @return array{description: ?string, arguments: ?list<array<string, mixed>>} */
    private function read(string $name): array
    {
        if (array_key_exists($name, $this->read)) {
            return $this->read[$name];
        }

        try {
            $tool = ToolNode::resolve($this->registry, $this->container, $name);
        } catch (Throwable) {
            return $this->read[$name] = ['description' => null, 'arguments' => null];
        }

        try {
            $description = Library::text((string) $tool->description());
        } catch (Throwable) {
            $description = null;
        }

        // An application's own Type throws as it is written out: the arguments are then not said.
        try {
            $arguments = [];
            $schema = self::schema($tool);
            foreach ($schema['properties'] ?? [] as $argument => $type) {
                // A name that is not UTF-8 cannot be encoded, nor written in a setting.
                if (mb_check_encoding((string) $argument, 'UTF-8')) {
                    $arguments[] = self::field((string) $argument, $type, $schema['required'] ?? []);
                }
            }
        } catch (Throwable) {
            $arguments = null;
        }

        return $this->read[$name] = ['description' => $description, 'arguments' => $arguments];
    }
}
