<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Registry;

/** Starts a run when a Laravel event an application registered is raised. */
class EventTrigger extends Node
{
    public function __construct(private readonly Registry $registry) {}

    public function type(): string
    {
        return 'trigger.event';
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function trigger(): bool
    {
        return true;
    }

    public function uses(array $config): array
    {
        return is_string($config['event'] ?? null) ? ["event:{$config['event']}"] : [];
    }

    public function problems(array $config): array
    {
        $event = is_string($config['event'] ?? null) ? $config['event'] : '';

        return $event !== '' && $this->registry->hasEvent($event) ? [] : ['no event is registered as "'.$event.'"'];
    }

    /** @return list<array{key: string, label: string, kind: string, help: string, options: string}> */
    public function form(): array
    {
        return [
            ['key' => 'event', 'label' => 'Event', 'kind' => 'choice', 'help' => 'One of the events your application registered in its code.', 'options' => 'events'],
        ];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return new Outcome('out', $context->get('input', []));
    }
}
