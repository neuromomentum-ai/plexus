<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;

/** A node type whose behaviour a test hands in as a closure. */
class ClosureNode extends Node
{
    /**
     * @param  list<string>  $ports
     * @param  list<string>  $bounds  the ports a cycle may leave this node by
     */
    public function __construct(
        private readonly string $name,
        private readonly Closure $run,
        private readonly array $ports = ['out'],
        private readonly array $bounds = [],
    ) {}

    public function type(): string
    {
        return $this->name;
    }

    public function ports(array $config): array
    {
        return $this->ports;
    }

    public function bounds(): array
    {
        return $this->bounds;
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return ($this->run)($config, $context);
    }
}
