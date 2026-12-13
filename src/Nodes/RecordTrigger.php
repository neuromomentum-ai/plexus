<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Registry;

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

        return $problems;
    }

    /** @return list<array{key: string, label: string, kind: string, help: string, options: string|array<string, string>}> */
    public function form(): array
    {
        return [
            ['key' => 'record', 'label' => 'Record', 'kind' => 'choice', 'help' => 'One of the records your application registered in its code.', 'options' => 'records'],
            ['key' => 'on', 'label' => 'Events', 'kind' => 'names', 'help' => 'At least one.', 'options' => ['created' => 'Created', 'updated' => 'Updated', 'deleted' => 'Deleted']],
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
