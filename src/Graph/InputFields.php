<?php

namespace NeuroMomentum\Plexus\Graph;

use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\ChatTrigger;
use NeuroMomentum\Plexus\Nodes\MailTrigger;
use NeuroMomentum\Plexus\Nodes\ManualTrigger;
use NeuroMomentum\Plexus\Nodes\ScheduleTrigger;
use NeuroMomentum\Plexus\Nodes\WebhookTrigger;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Triggers\NamedFlows;
use NeuroMomentum\Plexus\Triggers\RecordSource;
use NeuroMomentum\Plexus\Triggers\Trigger;

/**
 * The fields a flow's input holds, as its trigger's `input` setting names them. A run never asks for the list's
 * problems: a list that cannot be read is no list there, and the save, the live check and an import say why.
 */
final class InputFields
{
    public const TRIGGERS = [ManualTrigger::TYPE, ChatTrigger::TYPE, WebhookTrigger::TYPE, ScheduleTrigger::TYPE];

    public const TYPES = ['string', 'number', 'integer', 'boolean', 'group'];

    public const MOST = 50;

    private const TEXT = ['name' => 'text', 'type' => 'string', 'required' => true];

    private const SINGULARS = ['string' => 'a text', 'number' => 'a number', 'integer' => 'a whole number', 'boolean' => 'true or false'];

    private const PLURALS = ['string' => 'texts', 'number' => 'numbers', 'integer' => 'whole numbers', 'boolean' => 'true or false'];

    /**
     * The form of each of the four triggers, as `Node::form()` describes it: the list alone.
     *
     * @return list<array{key: string, label: string, kind: string, help: string}>
     */
    public static function form(): array
    {
        return [
            ['key' => 'input', 'label' => 'Input', 'kind' => 'fields', 'help' => 'What a run of this flow is given, as named fields. Every start is checked by them: a field of another type, or a required one left out, stops the run before it begins. With no field named, nothing is checked.'],
        ];
    }

    /**
     * The fields a stored graph says its input holds; null where its trigger names none or the list cannot be read.
     * A chat trigger's list begins with text, a required string. A group with `list` is a list of groups.
     *
     * @return ?list<array{name: string, type: string, list?: true, required?: true, one_of?: list<string>, fields?: list<array<string, mixed>>}>
     */
    public static function of(array $graph): ?array
    {
        foreach (is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $node) {
            $type = is_array($node) ? ($node['type'] ?? null) : null;
            if (in_array($type, self::TRIGGERS, true)) {
                $config = is_array($node['config'] ?? null) ? $node['config'] : [];

                return self::read($config['input'] ?? null, $type === ChatTrigger::TYPE);
            }
        }

        return null;
    }

    /**
     * The same, from a trigger's own `input` setting: null for none or one that cannot be read.
     *
     * @return ?list<array{name: string, type: string, list?: true, required?: true, one_of?: list<string>, fields?: list<array<string, mixed>>}>
     */
    public static function read(mixed $input, bool $chat): ?array
    {
        if ($input === null || $input === []) {
            return null;
        }
        [$fields, $problems] = self::level($input, 'input', $chat, null);
        if ($problems !== []) {
            return null;
        }

        return $chat ? [self::TEXT, ...$fields] : $fields;
    }

    /**
     * What each of the four triggers gives by its own `input` setting: the rows of read(), null where it reads no list.
     *
     * @return ?list<array{path: string, type: string, list?: true, fields?: list<array<string, mixed>>}>
     */
    public static function gives(mixed $input, bool $chat): ?array
    {
        $fields = self::read($input, $chat);

        return $fields === null ? null : self::rows($fields);
    }

    /**
     * Fields as rows of `Node::gives()`, each path under $at: a group and then each of its fields, a list of groups as
     * one row with the fields of one item. `list` is kept only where it is true.
     *
     * @param  list<array{name: string, type: string, list?: bool, fields?: list<array<string, mixed>>}>  $fields
     * @return list<array{path: string, type: string, list?: true, fields?: list<array<string, mixed>>}>
     */
    public static function rows(array $fields, string $at = ''): array
    {
        $rows = [];
        foreach ($fields as $field) {
            $list = ($field['list'] ?? false) === true;
            $row = ['path' => $at.$field['name'], 'type' => $field['type']] + ($list ? ['list' => true] : []);
            $rows[] = $list && $field['type'] === 'group' ? $row + ['fields' => self::rows($field['fields'] ?? [])] : $row;
            if ($field['type'] === 'group' && ! $list) {
                array_push($rows, ...self::rows($field['fields'] ?? [], "{$at}{$field['name']}."));
            }
        }

        return $rows;
    }

    /**
     * Where an input does not fit the fields: the sentences by the field's dot path, [] where it fits. A key no field
     * names is let through, and so is a whole number given as 3.0.
     *
     * @param  list<array<string, mixed>>  $fields  as of() reads them
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    public static function misfits(array $fields, array $input): array
    {
        return self::misfitsAt($fields, $input, '');
    }

    /**
     * misfits() of a group's own fields, each path under `$at`.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    private static function misfitsAt(array $fields, array $input, string $at): array
    {
        $problems = [];
        foreach ($fields as $field) {
            $path = $at.$field['name'];
            $value = $input[$field['name']] ?? null;
            if ($value === null) {
                if (($field['required'] ?? false) === true) {
                    $problems[$path][] = "{$path} is required";
                }

                continue;
            }

            $list = ($field['list'] ?? false) === true;
            if ($field['type'] === 'group') {
                if ($list) {
                    self::listOfGroups($field, $value, $path, $problems);
                } elseif (self::isGroup($value)) {
                    $problems = array_merge($problems, self::misfitsAt($field['fields'], $value, "{$path}."));
                } else {
                    $problems[$path][] = "{$path} must be a group of fields";
                }

                continue;
            }

            if ($list) {
                if (! is_array($value) || ! array_is_list($value) || array_filter($value, fn (mixed $item) => ! self::fits($field['type'], $item)) !== []) {
                    $problems[$path][] = "{$path} must be a list of ".self::PLURALS[$field['type']];
                }
            } elseif (! self::fits($field['type'], $value)) {
                $problems[$path][] = "{$path} must be ".self::SINGULARS[$field['type']];
            } elseif (isset($field['one_of']) && ! in_array($value, $field['one_of'], true)) {
                $problems[$path][] = "{$path} must be one of ".implode(', ', $field['one_of']);
            }
        }

        return $problems;
    }

    /**
     * Every sentence of misfits(), joined with "; ".
     *
     * @param  array<string, list<string>>  $problems
     */
    public static function sentences(array $problems): string
    {
        return implode('; ', array_merge(...array_values($problems)));
    }

    /** The flow's newest version, with what of() and taken() read of it; on the write connection for a save. */
    public static function newest(Flow $flow, bool $forSave = false): ?Version
    {
        $versions = $flow->versions()->orderByDesc('number');

        return ($forSave ? $versions->useWritePdo() : $versions)->first(['id', 'number', 'graph', 'host']);
    }

    /**
     * What a form of this version's input draws: the four give the list; the others their source, what they listen to
     * of it and their typed fields, a mail's also where its mailbox is gone. At most two statements for a flow trigger
     * that names a path, once a request for each flow; none for another.
     *
     * @return array{version: int, trigger: ?string, source: ?string, on: list<string>, named: list<array{name: string, type: string, list: bool}>, fields: ?list<array<string, mixed>>}
     */
    public static function taken(Version $version, Registry $registry): array
    {
        $graph = is_array($version->graph) ? $version->graph : [];
        $trigger = $version->startsAt($registry);
        $row = Trigger::KINDS[$trigger ?? ''] ?? null;
        $kind = $row['word'] ?? null;
        $config = [];
        foreach ($kind === null || ! is_array($graph['nodes'] ?? null) ? [] : $graph['nodes'] as $node) {
            if (is_array($node) && ($node['type'] ?? null) === $trigger && is_array($node['config'] ?? null)) {
                $config = $node['config'];
            }
        }

        $source = $row !== null && is_string($config[$row['key']] ?? null) ? $config[$row['key']] : null;
        $on = $kind === StartedBy::RECORD ? $config['on'] ?? null : null;
        $named = [];
        if ($source !== null && $kind === StartedBy::RECORD && $registry->hasRecord($source)) {
            $record = $registry->recordSource($source);
            $named = RecordSource::typedAll($record->fields, $record->types);
        } elseif ($source !== null && $kind === StartedBy::EVENT && $registry->hasEvent($source)) {
            $holds = $registry->eventSource($source)->holds;
            $named = RecordSource::typedAll(array_keys($holds), $holds);
        } elseif ($source !== null && $kind === StartedBy::MAIL) {
            $named = MailTrigger::typed();
        } elseif ($kind === StartedBy::FLOW && ($starts = Trigger::of($version)) !== null) {
            $on = $starts->on;
            $named = $starts->paths === [] ? [] : self::ticked($starts->paths, app(NamedFlows::class)->returns($starts->source, $registry));
        }

        return [
            'version' => (int) $version->number,
            'trigger' => $trigger,
            'source' => $source,
            'on' => is_array($on) && array_is_list($on) ? array_values(array_filter($on, is_string(...))) : [],
            'named' => $named,
            'fields' => self::of($graph),
        ];
    }

    /**
     * A form's fields for the ticked paths of a flow's output, each once, with its type. A group stands as the fields
     * under it; one that is empty, a list or holds a name no path can is `any`. So is a path no row has, left out where a
     * ticked one above or under it has a row.
     *
     * @param  list<string>  $paths
     * @param  list<array{path: string, type: string, list: bool, refused: ?string, ...}>  $rows  as Returns::of() gives them
     * @return list<array{name: string, type: string, list: bool}>
     */
    public static function ticked(array $paths, array $rows): array
    {
        $types = array_column($rows, 'type', 'path');
        $opened = [];
        $whole = [];
        foreach ($rows as $row) {
            $unnamed = $row['refused'] === 'name';
            for ($above = $row['path']; ($dot = strrpos($above, '.')) !== false;) {
                $above = substr($above, 0, $dot);
                $opened[$above] = true;
                if ($unnamed && ($types[$above] ?? null) === 'group') {
                    $whole[$above] = true;
                    $unnamed = false;
                }
            }
        }

        $named = [];
        foreach ($paths as $path) {
            if (! isset($types[$path])) {
                // Stale beside a ticked path the flow does return: a run is given that one, and nothing here.
                foreach ($paths as $other) {
                    if (isset($types[$other]) && (str_starts_with($path, "{$other}.") || str_starts_with($other, "{$path}."))) {
                        continue 2;
                    }
                }
                $named[$path] = ['name' => $path, 'type' => 'any', 'list' => false];

                continue;
            }
            // The rows under a group follow it, so what stands whole is passed before anything under it.
            $last = null;
            foreach ($rows as $row) {
                $at = $row['path'];
                $group = $row['type'] === 'group';
                if (($at !== $path && ! str_starts_with($at, "{$path}."))
                    || ($last !== null && str_starts_with($at, "{$last}."))
                    || ($group && ! $row['list'] && isset($opened[$at]) && ! isset($whole[$at]))) {
                    continue;
                }
                $last = $at;
                $named[$at] = ['name' => $at, 'type' => $group ? 'any' : $row['type'], 'list' => ! $group && $row['list']];
            }
        }

        // One name is no value and a group at once: `any` holds what is under it, and another type gives way to that,
        // as it does in a run's input.
        return array_values(array_filter($named, function (array $field) use ($named) {
            foreach ($named as $other) {
                if (($other['type'] === 'any' && str_starts_with($field['name'], "{$other['name']}."))
                    || ($field['type'] !== 'any' && str_starts_with($other['name'], "{$field['name']}."))) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** @throws InputDoesNotFit where the version names fields and the input does not fit them */
    public static function check(Version $version, array $input): void
    {
        $fields = self::of($version->graph);
        if ($fields === null) {
            return;
        }
        $problems = self::misfits($fields, $input);
        if ($problems !== []) {
            throw new InputDoesNotFit($version->number, $problems);
        }
    }

    /**
     * Where the turns of the set's cases do not fit the fields the version names: one line a turn, its sentences
     * joined with "; ". [] where every turn fits or the version names no field.
     *
     * @return list<string> each "{case}, turn {k}: {sentence}"
     */
    public static function turnsMisfit(Version $version, CaseSet $set): array
    {
        $fields = self::of($version->graph);
        if ($fields === null) {
            return [];
        }
        $misfits = [];
        foreach ($set->cases() as $case) {
            foreach ($case['turns'] as $index => $turn) {
                $problems = self::misfits($fields, $turn);
                if ($problems !== []) {
                    $misfits[] = "{$case['id']}, turn ".($index + 1).': '.self::sentences($problems);
                }
            }
        }

        return $misfits;
    }

    /** @param  array<string, list<string>>  $problems */
    private static function listOfGroups(array $field, mixed $value, string $path, array &$problems): void
    {
        if (! is_array($value) || ! array_is_list($value) || array_filter($value, fn (mixed $item) => ! self::isGroup($item)) !== []) {
            $problems[$path][] = "{$path} must be a list of groups";

            return;
        }
        foreach ($value as $place => $item) {
            $problems = array_merge($problems, self::misfitsAt($field['fields'], $item, "{$path}.{$place}."));
        }
    }

    /** A group's value is a JSON object ({@see Json::isObject()}). */
    public static function isGroup(mixed $value): bool
    {
        return Json::isObject($value);
    }

    private static function fits(string $type, mixed $value): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'number' => is_int($value) || is_float($value),
            'integer' => is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value),
            'boolean' => is_bool($value),
        };
    }

    /** @return list<string> the sentences of a trigger's `input` setting, [] for a sound one */
    public static function problems(mixed $input, bool $chat): array
    {
        return $input === null || $input === [] ? [] : self::level($input, 'input', $chat, null)[1];
    }

    /** The sentence of a name that stands twice. */
    public static function twice(string $at, string $name): string
    {
        return "{$at} names {$name} twice";
    }

    /**
     * One level of a list, named by $at: its fields as read and its sentences, each once. $group is the sentence of the
     * group or list of groups that holds the level, said where the level is no list of fields or holds either; null for
     * the top level.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private static function level(mixed $fields, string $at, bool $chat, ?string $group): array
    {
        $notFields = [[], [$group ?? "{$at} must be a list of fields"]];
        if (! is_array($fields) || $fields === [] || ! array_is_list($fields)) {
            return $notFields;
        }
        foreach ($fields as $field) {
            if (! Json::isObject($field)) {
                return $notFields;
            }
        }

        $kept = [];
        $problems = count($fields) > self::MOST ? ["{$at} names more than ".self::MOST.' fields'] : [];
        $named = [];
        foreach ($fields as $field) {
            $name = $field['name'] ?? null;
            if (! is_string($name) || preg_match(RecordSource::FIELD, $name) !== 1) {
                $problems[] = "{$at} has a field whose name is not a letter or _ and then letters, digits or _";

                continue;
            }
            if (isset($named[$name])) {
                $problems[] = self::twice($at, $name);
            }
            $named[$name] = true;
            if ($group === null && $chat && $name === 'text') {
                $problems[] = 'input names text, which a chat trigger always has';
            }

            $type = $field['type'] ?? null;
            if (! in_array($type, self::TYPES, true)) {
                $problems[] = "{$at}.{$name} has no type";

                continue;
            }
            if ($type === 'group' && $group !== null) {
                $problems[] = $group;

                continue;
            }

            $read = ['name' => $name, 'type' => $type];
            if (($field['list'] ?? null) === true) {
                $read['list'] = true;
            }
            if (($field['required'] ?? null) === true) {
                $read['required'] = true;
            }

            $values = $field['one_of'] ?? null;
            if (is_array($values) && $values !== [] && array_is_list($values) && count(array_filter($values, is_string(...))) === count($values)) {
                if ($type !== 'string' || isset($read['list'])) {
                    $problems[] = "{$at}.{$name} may be one of some values only where it is a text";
                } elseif (count($values) > self::MOST) {
                    $problems[] = "{$at}.{$name} may be one of ".self::MOST.' values at most';
                } else {
                    $read['one_of'] = $values;
                }
            }

            if ($type === 'group') {
                [$read['fields'], $own] = self::level($field['fields'] ?? null, "{$at}.{$name}", $chat, "{$at}.{$name} is a group and must hold fields that are no groups");
                array_push($problems, ...$own);
            }

            $kept[] = $read;
        }

        return [$kept, array_values(array_unique($problems))];
    }
}
