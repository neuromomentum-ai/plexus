<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Nodes\Outcome;

/**
 * A host's node type that works like the one it stands in for, and throws \RuntimeException('The host broke.') from
 * the asks of uses() after the first $after of them, as a host's code does when it fails during an outage. How often
 * a reading asks is $asked.
 */
class ThrowsOnALaterRead extends Node
{
    public int $asked = 0;

    public function __construct(private readonly NodeType $inner, private readonly ?int $after = null, private readonly ?int $until = null) {}

    public function type(): string
    {
        return $this->inner->type();
    }

    public function ports(array $config): array
    {
        return $this->inner->ports($config);
    }

    public function bounds(): array
    {
        return $this->inner->bounds();
    }

    public function uses(array $config): array
    {
        $this->asked++;
        if ($this->after !== null && $this->asked > $this->after && ($this->until === null || $this->asked <= $this->until)) {
            throw new \RuntimeException('The host broke.');
        }

        return $this->inner->uses($config);
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return $this->inner->run($config, $context);
    }
}
