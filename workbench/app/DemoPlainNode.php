<?php

namespace Workbench\App;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;

/** For the demo only: a node type of an application with no form, whose whole config the panel draws as one JSON box. */
final class DemoPlainNode extends Node
{
    public function type(): string
    {
        return 'demo.plain';
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return new Outcome('out', []);
    }
}
