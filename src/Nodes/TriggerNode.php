<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;

/** A node that starts a run: one port, out, which puts out what the run was started with. */
abstract class TriggerNode extends Node
{
    public function ports(array $config): array
    {
        return ['out'];
    }

    public function trigger(): bool
    {
        return true;
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return new Outcome('out', $context->get('input', []));
    }
}
