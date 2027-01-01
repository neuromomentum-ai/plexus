<?php

namespace NeuroMomentum\Plexus\Nodes;

use Illuminate\Support\Arr;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\Pieces;
use NeuroMomentum\Plexus\Graph\Shaped;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Triggers\RecordSource;

/**
 * Gives the next steps named values: a value of the run, as it is or shaped by list actions, a text, or a fixed
 * value.
 */
class TransformNode extends Node
{
    public const string TYPE = 'transform';

    public const string TAKE = 'take';

    public const string FIRST = 'first';

    public const string JOIN = 'join';

    public const string COUNT = 'count';

    /** The names of a run's own beside those of a failure. `text` is free: a flow that ends here answers with it. */
    private const array TAKEN = [OutputNode::FIXED, ...Interpreter::RUNS_OWN];

    /** A path whose value is not chosen yet. */
    private const array UNCHOSEN = [Entry::PATH => ''];

    public function type(): string
    {
        return self::TYPE;
    }

    public function says(): ?string
    {
        return 'Makes named values out of values the run already has, with no model. A later step reads them by name.';
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    /** @return list<array{key: string, label: string, kind: string, help: string}> */
    public function form(): array
    {
        return [['key' => 'values', 'label' => 'Values', 'kind' => 'shaped',
            'help' => 'Each row names a value and says what it is made of. The names are what later steps read.']];
    }

    public function problems(array $config): array
    {
        $rows = self::rows($config);
        if ($rows === null) {
            return ['values must be a list of named values'];
        }

        $problems = [];
        $named = [];
        foreach ($rows as $row) {
            $name = $row['name'];
            $named[$name] = ($named[$name] ?? 0) + 1;
            if (preg_match(RecordSource::FIELD, $name) !== 1) {
                $problems[] = "values.{$name} is not a name of a letter or _ and then letters, digits or _";
            }
            if ($named[$name] === 2) {
                $problems[] = InputFields::twice('values', $name);
            }
            if (in_array($name, [...array_column(Pieces::FAILURE, 'path'), ...self::TAKEN], true)) {
                $problems[] = "values.{$name} is a name the step writes itself";
            }
            array_push($problems, ...self::wrong("values.{$name}", $row['from'] ?? null, $row['then'] ?? []));
        }

        return array_values(array_unique($problems));
    }

    public function reads(array $config): array
    {
        $paths = [];
        foreach (is_array($config['values'] ?? null) ? $config['values'] : [] as $row) {
            array_push($paths, ...Entry::reads(is_array($row) ? ($row['from'] ?? null) : null));
        }

        return array_values(array_filter($paths, fn (string $path) => $path !== ''));
    }

    /** A row for each value whose name is a name, typed by the config alone. */
    public function gives(array $config): ?array
    {
        $given = [];
        foreach (self::rows($config) ?? [] as $row) {
            $given[] = self::given($row);
        }

        return array_values(array_filter($given));
    }

    /**
     * What one value gives, typed by the config alone; null where its name is no name.
     *
     * @param  array{name: string, from?: mixed, then?: mixed}  $row
     * @return ?array{path: string, type: string, list?: true}
     */
    public static function given(array $row): ?array
    {
        return preg_match(RecordSource::FIELD, $row['name']) === 1
            ? ['path' => $row['name']] + self::typed($row['from'] ?? null, $row['then'] ?? [])
            : null;
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $rows = self::rows($config) ?? [];
        $values = [];
        $read = [];
        foreach ($rows as ['name' => $name, 'from' => $from]) {
            $value = Entry::read($from, $context);
            // Only a path can read nothing.
            if ($value === null) {
                continue;
            }
            $values[$name] = $value;
            if (Entry::reads($from) !== []) {
                $read[$name] = $value;
            }
        }
        // Told before any action runs, so a step that fails in one keeps what it read.
        $context->given($read);

        foreach ($rows as $row) {
            if (($row['then'] ?? []) !== [] && isset($values[$row['name']])) {
                $values[$row['name']] = self::acted($row['name'], $values[$row['name']], $row['then']);
            }
        }

        return new Outcome('out', $values);
    }

    /** What a value's chain of actions makes of it. */
    private static function acted(string $name, #[\SensitiveParameter] mixed $value, array $then): mixed
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new \RuntimeException("the value {$name} is no list, so its actions cannot be done");
        }

        foreach ($then as $action) {
            $with = reset($action);
            $value = match (array_key_first($action)) {
                self::TAKE => self::taken($value, $with),
                self::FIRST => array_slice($value, 0, $with),
                self::JOIN => implode($with, array_map(Template::text(...), $value)),
                default => count($value),
            };
        }

        return $value;
    }

    /** The value at the dot path of each item that holds one. */
    private static function taken(#[\SensitiveParameter] array $items, string $field): array
    {
        $taken = array_map(fn (mixed $item) => is_array($item) ? Arr::get($item, $field) : null, $items);

        return array_values(array_filter($taken, fn (mixed $value) => $value !== null));
    }

    /** @return ?list<array{name: string, from?: mixed, then?: mixed}> null where the rows are no list of named ones */
    public static function rows(array $config): ?array
    {
        $rows = $config['values'] ?? [];
        if (! is_array($rows) || ! array_is_list($rows)) {
            return null;
        }
        foreach ($rows as $row) {
            if (! Json::isObject($row) || ! is_string($row['name'] ?? null)) {
                return null;
            }
        }

        return $rows;
    }

    /** @return list<string> what is wrong with one row's value and its actions */
    private static function wrong(string $at, mixed $from, mixed $then): array
    {
        if ($from === self::UNCHOSEN) {
            return [Entry::unchosen($at)];
        }
        $form = Entry::form($from);
        if ($form === null || $form === Entry::FIELDS) {
            return ["{$at} must be a text, a path or a value"];
        }

        $problems = [];
        if ($form === Entry::VALUE && ! is_scalar($from[Entry::VALUE])) {
            $problems[] = "{$at} is a fixed value that is no text, number or yes or no";
        }
        if ($then === []) {
            return $problems;
        }
        if ($form !== Entry::PATH) {
            $problems[] = "{$at} has actions, and only a value read from the run takes them";
        }
        $fault = self::fault($then);

        return $fault === null ? $problems : [...$problems, "{$at} {$fault}"];
    }

    /** What is wrong with a row's chain of actions; null where it is sound. */
    public static function fault(mixed $then): ?string
    {
        if (! is_array($then) || ! array_is_list($then) || array_filter($then, self::isAction(...)) !== $then) {
            return 'has an action that is none of take with a field, first with a whole number from 1, '
                .'join with a text and count';
        }

        $kinds = array_map(array_key_first(...), $then);
        $ending = array_keys(array_intersect($kinds, [self::JOIN, self::COUNT]));

        $ended = $ending === [] || $ending === [array_key_last($kinds)];

        return $ended && count(array_keys($kinds, self::TAKE, true)) < 2
            ? null
            : 'has an action out of place: a field is taken once, and nothing follows join or count';
    }

    private static function isAction(mixed $action): bool
    {
        if (! is_array($action) || count($action) !== 1) {
            return false;
        }
        $with = reset($action);

        return match (array_key_first($action)) {
            self::TAKE => is_string($with) && $with !== '',
            self::FIRST => is_int($with) && $with >= 1,
            self::JOIN => is_string($with),
            self::COUNT => $with === true,
            default => false,
        };
    }

    /** @return array{type: string, list?: true} */
    private static function typed(mixed $from, mixed $then): array
    {
        $form = Entry::form($from);
        if ($then !== []) {
            if ($form !== Entry::PATH || self::fault($then) !== null) {
                return ['type' => 'any'];
            }

            return Arr::except(Shaped::acted(['path' => '', 'type' => 'any'], $then)[0], 'path');
        }

        return ['type' => match (true) {
            $form === Entry::TEXT => 'string',
            $form !== Entry::VALUE => 'any',
            is_bool($from[Entry::VALUE]) => 'boolean',
            is_int($from[Entry::VALUE]), is_float($from[Entry::VALUE]) => 'number',
            is_string($from[Entry::VALUE]) => 'string',
            default => 'any',
        }];
    }
}
