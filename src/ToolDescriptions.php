<?php

namespace NeuroMomentum\Plexus;

use Illuminate\Contracts\Container\Container;
use NeuroMomentum\Plexus\Nodes\ToolNode;
use NeuroMomentum\Plexus\Skills\Library;
use Throwable;

/**
 * The description a registered tool gives the model, read by making the tool as a run makes it. A tool is made at most
 * once a request, however many skills name it: what was read, or that it could not be read, is kept by name. Scoped, not
 * static, so a long-lived worker (Octane, a queue) makes the tool again in the next request.
 */
final class ToolDescriptions
{
    /** @var array<string, ?string> */
    private array $read = [];

    public function __construct(private readonly Registry $registry, private readonly Container $container) {}

    /**
     * Making a tool runs the host's code, which may throw or fail to make a tool: then the description cannot be read
     * here, and that is null, which the page says in a sentence of its own. It is not reported: the registry is read on
     * every opening of a canvas, and a run that makes the tool fails and says so. Text that is not UTF-8 is cleaned as
     * the library's is.
     */
    public function of(string $name): ?string
    {
        if (array_key_exists($name, $this->read)) {
            return $this->read[$name];
        }

        try {
            return $this->read[$name] = Library::text((string) ToolNode::resolve($this->registry, $this->container, $name)->description());
        } catch (Throwable) {
            return $this->read[$name] = null;
        }
    }
}
