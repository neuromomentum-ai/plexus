<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\InputFields;

class ScheduleTrigger extends Node
{
    public function type(): string
    {
        return 'trigger.schedule';
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function trigger(): bool
    {
        return true;
    }

    /** @return list<array{key: string, label: string, kind: string, help: string}> */
    public function form(): array
    {
        return InputFields::form();
    }

    /** @return ?list<array{path: string, type: string, list?: true}> */
    public function gives(array $config): ?array
    {
        return InputFields::gives($config['input'] ?? null, false);
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return new Outcome('out', $context->get('input', []));
    }
}
