<?php

namespace NeuroMomentum\Plexus\Graph;

use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Nodes\ChatTrigger;
use NeuroMomentum\Plexus\Nodes\FlowTrigger;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Triggers\Trigger;

/**
 * What a run of a version is given, for every kind of start, from the answer of InputFields::taken(). The dashboard's
 * startFields.ts shapes the same for its forms, and startForms.fixture.json holds the two in step.
 */
final class StartForm
{
    private const MOST_PROBLEMS = 20;

    /**
     * The fields of the run's input. A key that is false or empty is left out, as in a trigger's `input` setting; a
     * type may also be `any`, and a group with no field takes any.
     *
     * @param  array<string, mixed>  $taken
     * @return list<array{
     *     name: string, type: string, list?: true, required?: true, one_of?: list<string>,
     *     fields?: list<array<string, mixed>>,
     * }>
     */
    public static function rows(array $taken): array
    {
        $on = $taken['on'];
        $named = $taken['named'];
        $fields = fn (array $typed) => array_map(
            fn (array $field) => self::row($field['name'], $field['type'], $field['list']),
            $typed,
        );

        return match (self::listening($taken)['word'] ?? null) {
            StartedBy::RECORD => [
                self::row('event', 'string', values: $on),
                self::row('key', 'string'),
                self::row('fields', 'group', fields: $fields($named)),
                self::row('changed', 'string', list: true, values: array_column($named, 'name')),
            ],
            StartedBy::EVENT, StartedBy::MAIL => [self::row('fields', 'group', fields: $fields($named))],
            StartedBy::FLOW => [
                self::row('run', FlowTrigger::GIVEN['run']),
                self::row('status', FlowTrigger::GIVEN['status'], values: $on),
                self::row('failure', FlowTrigger::GIVEN['failure']),
                self::row('fields', 'group', fields: self::nested($named)),
            ],
            default => $taken['fields'] ?? [
                $taken['trigger'] === ChatTrigger::TYPE ? InputFields::TEXT : self::row('text', 'string'),
            ],
        };
    }

    /**
     * The input a run is given for the arguments of a caller. The name of the source a trigger listens to is Plexus's
     * to write: what the arguments hold under its key is written over, or left out where no source is named.
     *
     * @param  array<string, mixed>  $taken
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function input(array $taken, array $arguments): array
    {
        $key = self::listening($taken)['key'] ?? null;
        if ($key === null) {
            return $arguments;
        }
        unset($arguments[$key]);

        return $taken['source'] === null ? $arguments : [$key => $taken['source']] + $arguments;
    }

    /**
     * Where a caller's arguments do not fit rows(), up to twenty problems. A run's own check asks for the fields a
     * trigger declares alone.
     *
     * @param  array<string, mixed>  $taken
     * @param  array<string, mixed>  $arguments
     *
     * @throws InputDoesNotFit
     */
    public static function check(array $taken, array $arguments): void
    {
        $problems = InputFields::misfits(self::checked(self::rows($taken)), $arguments, self::MOST_PROBLEMS);
        if ($problems !== []) {
            throw new InputDoesNotFit($taken['version'], $problems);
        }
    }

    /** The rows a value can fail to fit: one of any type is left out, and a group with no field takes any. */
    private static function checked(array $rows): array
    {
        $checked = [];
        foreach ($rows as $row) {
            if ($row['type'] === 'group') {
                $row['fields'] = self::checked($row['fields'] ?? []);
            }
            if ($row['type'] !== 'any') {
                $checked[] = $row;
            }
        }

        return $checked;
    }

    /** The row of Trigger::KINDS of a trigger that listens; null for any other. */
    private static function listening(array $taken): ?array
    {
        return Trigger::KINDS[$taken['trigger'] ?? ''] ?? null;
    }

    private static function row(
        string $name,
        string $type,
        bool $list = false,
        array $values = [],
        array $fields = [],
    ): array {
        return ['name' => $name, 'type' => $type]
            + ($list ? ['list' => true] : [])
            + ($values === [] ? [] : ['one_of' => $values])
            + ($fields === [] ? [] : ['fields' => $fields]);
    }

    /**
     * Fields named by their paths, as a run holds them: a path's names but the last are groups.
     *
     * @param  list<array{name: string, type: string, list: bool}>  $named
     */
    private static function nested(array $named): array
    {
        $rows = [];
        foreach ($named as $field) {
            $names = explode('.', $field['name']);
            $last = array_pop($names);
            $among = &$rows;
            foreach ($names as $name) {
                $at = array_search($name, array_column($among, 'name'), true);
                if ($at === false) {
                    $among[] = self::row($name, 'group');
                    $at = array_key_last($among);
                }
                $among[$at]['fields'] ??= [];
                $among = &$among[$at]['fields'];
            }
            $among[] = self::row($last, $field['type'], $field['list']);
            unset($among);
        }

        return $rows;
    }
}
