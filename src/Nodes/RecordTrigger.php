<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Triggers\Conditions;
use NeuroMomentum\Plexus\Triggers\RecordSource;
use NeuroMomentum\Plexus\Triggers\Trigger;

/** Starts a run at an event of a record an application registered. */
class RecordTrigger extends TriggerNode
{
    public const string TYPE = 'trigger.record';

    /** The record events a trigger may listen to. */
    public const EVENTS = ['created', 'updated', 'deleted'];

    public function __construct(private readonly Registry $registry) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function says(): ?string
    {
        return 'Starts the flow when a record of your application is created, updated or deleted, as you tick here.';
    }

    public function uses(array $config): array
    {
        return is_string($config['record'] ?? null) ? [Trigger::prefix(StartedBy::RECORD).":{$config['record']}"] : [];
    }

    public function problems(array $config): array
    {
        $problems = [];
        $record = is_string($config['record'] ?? null) ? $config['record'] : '';

        if ($record === '' || ! $this->registry->hasRecord($record)) {
            $problems[] = 'no record is registered as "'.$record.'"';
        }

        if (! Trigger::listsSome($config['on'] ?? null, self::EVENTS)) {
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
            ['key' => 'record', 'label' => 'Record', 'kind' => 'choice',
                'help' => 'The record whose changes start the flow. '
                    .'The list holds the records your application registered in its code. Required.',
                'options' => 'records'],
            ['key' => 'on', 'label' => 'Events', 'kind' => 'names', 'help' => self::NAMES_HELP, 'options' => ['created' => 'Created', 'updated' => 'Updated', 'deleted' => 'Deleted']],
            self::conditionsField('event'),
            self::gathersField(),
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
}
