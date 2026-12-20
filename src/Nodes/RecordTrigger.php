<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Triggers\Conditions;
use NeuroMomentum\Plexus\Triggers\RecordSource;
use NeuroMomentum\Plexus\Triggers\Trigger;

/** Starts a run at an event of a record an application registered. */
class RecordTrigger extends Node
{
    /** The record events a trigger may listen to. */
    public const EVENTS = ['created', 'updated', 'deleted'];

    public function __construct(private readonly Registry $registry) {}

    public function type(): string
    {
        return 'trigger.record';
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
        return is_string($config['record'] ?? null) ? ["record:{$config['record']}"] : [];
    }

    public function problems(array $config): array
    {
        $problems = [];
        $record = is_string($config['record'] ?? null) ? $config['record'] : '';

        if ($record === '' || ! $this->registry->hasRecord($record)) {
            $problems[] = 'no record is registered as "'.$record.'"';
        }

        if (! $this->listsEvents($config['on'] ?? null)) {
            $problems[] = 'on must list one to three of created, updated and deleted, each once';
        }

        if (array_key_exists('when', $config)) {
            $fields = $this->registry->hasRecord($record) ? $this->registry->recordSource($record)->fields : null;
            $on = is_array($config['on'] ?? null) ? $config['on'] : null;
            array_push($problems, ...Conditions::problems($config['when'], $fields, $on));
        }

        if (array_key_exists('coalesce_seconds', $config) && Trigger::window($config['coalesce_seconds']) === null) {
            $problems[] = Trigger::BAD_WINDOW;
        }

        return $problems;
    }

    /** @return list<array{key: string, label: string, kind: string, help: string, options?: string|array<string, string>}> */
    public function form(): array
    {
        return [
            ['key' => 'record', 'label' => 'Record', 'kind' => 'choice', 'help' => 'One of the records your application registered in its code.', 'options' => 'records'],
            ['key' => 'on', 'label' => 'Events', 'kind' => 'names', 'help' => 'At least one.', 'options' => ['created' => 'Created', 'updated' => 'Updated', 'deleted' => 'Deleted']],
            ['key' => 'when', 'label' => 'Conditions', 'kind' => 'conditions', 'help' => 'At most ten, all of which must hold. With none, every event counts.'],
            ['key' => 'coalesce_seconds', 'label' => 'One run for the events of', 'kind' => 'number', 'help' => 'Seconds, from 1 to 3600. Events of one record within them make one run, with the fields of the latest. Left empty, each event makes a run.'],
        ];
    }

    /**
     * What a firing holds, the record's fields as the application registered them; null where the record is not
     * registered here.
     *
     * @return ?list<array{path: string, type: string, list?: true}>
     */
    public function gives(array $config): ?array
    {
        $record = $config['record'] ?? null;
        if (! is_string($record) || ! $this->registry->hasRecord($record)) {
            return null;
        }
        $source = $this->registry->recordSource($record);

        return [
            ['path' => 'record', 'type' => 'string'],
            ['path' => 'event', 'type' => 'string'],
            ['path' => 'key', 'type' => 'string'],
            ['path' => 'fields', 'type' => 'group'],
            ...InputFields::rows(RecordSource::typedAll($source->fields, $source->types), 'fields.'),
            ['path' => 'changed', 'type' => 'string', 'list' => true],
        ];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return new Outcome('out', $context->get('input', []));
    }

    private function listsEvents(mixed $on): bool
    {
        if (! is_array($on) || ! array_is_list($on) || $on === [] || count($on) > count(self::EVENTS)) {
            return false;
        }

        foreach ($on as $event) {
            if (! is_string($event) || ! in_array($event, self::EVENTS, true)) {
                return false;
            }
        }

        return count(array_unique($on)) === count($on);
    }
}
