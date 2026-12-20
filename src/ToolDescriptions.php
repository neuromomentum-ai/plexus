<?php

namespace NeuroMomentum\Plexus;

use Illuminate\Contracts\Container\Container;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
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
    /** @var array<string, array{description: ?string, arguments: ?list<array{name: string, description: ?string}>}> */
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
     * The arguments the tool names, in its order; null where the tool cannot be made here, its schema cannot be read or
     * names none.
     *
     * @return ?list<array{name: string, description: ?string}>
     */
    public function arguments(string $name): ?array
    {
        return $this->read($name)['arguments'];
    }

    /** @return array{description: ?string, arguments: ?list<array{name: string, description: ?string}>} */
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

        // An application's own Type throws in toArray(): the arguments are then not said.
        try {
            $arguments = [];
            foreach ($tool->schema(new JsonSchemaTypeFactory) as $argument => $type) {
                // A name that is not UTF-8 cannot be encoded, nor written in a setting.
                if (! mb_check_encoding((string) $argument, 'UTF-8')) {
                    continue;
                }
                $said = $type->toArray()['description'] ?? null;
                $arguments[] = ['name' => (string) $argument, 'description' => is_string($said) ? Library::text($said) : null];
            }
        } catch (Throwable) {
            $arguments = null;
        }

        // A run hands a tool every argument its node gives, so a schema that names none says nothing of them.
        if ($arguments === []) {
            $arguments = null;
        }

        return $this->read[$name] = ['description' => $description, 'arguments' => $arguments];
    }
}
