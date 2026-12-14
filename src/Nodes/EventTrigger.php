<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Triggers\Conditions;
use NeuroMomentum\Plexus\Triggers\Trigger;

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
        $problems = $event !== '' && $this->registry->hasEvent($event) ? [] : ['no event is registered as "'.$event.'"'];

        if (array_key_exists('when', $config)) {
            array_push($problems, ...Conditions::problems($config['when'], null, null));
        }

        if (array_key_exists('coalesce_seconds', $config) && Trigger::window($config['coalesce_seconds']) === null) {
            $problems[] = Trigger::BAD_WINDOW;
        }

        return $problems;
    }

    /** @return list<array{key: string, label: string, kind: string, help: string, options?: string}> */
    public function form(): array
    {
        return [
            ['key' => 'event', 'label' => 'Event', 'kind' => 'choice', 'help' => 'One of the events your application registered in its code.', 'options' => 'events'],
            ['key' => 'when', 'label' => 'Conditions', 'kind' => 'json', 'help' => 'A list of at most ten, all of which must hold, as [{"field": "total", "equals": 100}]. Each names a field your application\'s code answers and one of equals, not_equals and in. Left empty, every event counts.'],
            ['key' => 'coalesce_seconds', 'label' => 'One run for the events of', 'kind' => 'number', 'help' => 'Seconds, from 1 to 3600. Events with one subject within them make one run, with the fields of the latest. It gathers only when your application\'s code gives the event a subject. Left empty, each event makes a run.'],
        ];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return new Outcome('out', $context->get('input', []));
    }
}
