<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Triggers\Conditions;
use NeuroMomentum\Plexus\Triggers\RecordSource;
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
        return is_string($config['event'] ?? null) ? [Trigger::prefix(StartedBy::EVENT).":{$config['event']}"] : [];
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
            ['key' => 'when', 'label' => 'Conditions', 'kind' => 'conditions', 'help' => 'At most ten, all of which must hold. With none, every event counts.'],
            ['key' => 'coalesce_seconds', 'label' => 'One run for the events of', 'kind' => 'number', 'help' => 'Seconds, from 1 to 3600. Events with one subject within them make one run, with the fields of the latest. It gathers only when your application\'s code gives the event a subject. Left empty, each event makes a run.'],
        ];
    }

    /**
     * The event and its fields, each name of its `holds` with its type; null where the event is not registered here.
     *
     * @return ?list<array{path: string, type: string, list?: true}>
     */
    public function gives(array $config): ?array
    {
        $event = $config['event'] ?? null;
        if (! is_string($event) || ! $this->registry->hasEvent($event)) {
            return null;
        }
        $holds = $this->registry->eventSource($event)->holds;

        return [
            ['path' => 'event', 'type' => 'string'],
            ['path' => 'fields', 'type' => 'any'],
            ...InputFields::rows(RecordSource::typedAll(array_keys($holds), $holds), 'fields.'),
        ];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return new Outcome('out', $context->get('input', []));
    }
}
