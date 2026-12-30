<?php

namespace NeuroMomentum\Plexus\Graph;

use NeuroMomentum\Plexus\Nodes\Entry;
use NeuroMomentum\Plexus\Nodes\TransformNode;

/**
 * The values of a Transform step typed by the rows its paths read, and what their actions ask that is not there.
 *
 * @phpstan-import-type Row from Pieces
 */
final class Shaped
{
    /**
     * `$at` answers the row a path of the run holds, its own path empty, and the rows under it; [] where nothing is
     * said of it. Never throws on a config.
     *
     * @param  array<string, mixed>  $config
     * @param  \Closure(string): list<Row>  $at
     * @return array{rows: list<Row>, problems: list<string>}
     */
    public static function of(array $config, \Closure $at): array
    {
        $rows = [];
        $problems = [];
        foreach (TransformNode::rows($config) ?? [] as $row) {
            $from = $row['from'] ?? null;
            $source = Entry::form($from) === Entry::PATH ? $at($from[Entry::PATH]) : [];
            [$given, $problem] = self::value($row, $source);
            array_push($rows, ...$given);
            if ($problem !== null && mb_check_encoding($problem, 'UTF-8')) {
                $problems[] = $problem;
            }
        }

        return ['rows' => $rows, 'problems' => $problems];
    }

    /**
     * The row at a path, its own path empty, and those under it by their paths from it down; the first of two rows of
     * one path. [] where none has the path, and past a list.
     *
     * @param  list<Row>  $rows
     * @return list<Row>
     */
    public static function at(array $rows, string $path): array
    {
        $found = null;
        $under = [];
        foreach ($rows as $row) {
            if (self::isPast($row, $path)) {
                return [];
            }
            if ($row['path'] === $path) {
                $found ??= ['path' => ''] + $row;
            } elseif (str_starts_with($row['path'], "{$path}.")) {
                $under[] = ['path' => substr($row['path'], strlen($path) + 1)] + $row;
            }
        }

        return $found === null ? [] : [$found, ...$under];
    }

    /**
     * Whether a path goes on beyond a row that is a list.
     *
     * @param  Row  $row
     */
    private static function isPast(array $row, string $path): bool
    {
        return isset($row['list']) && str_starts_with($path, "{$row['path']}.");
    }

    /**
     * What one value gives, no row where its name is none, and the sentence of what its actions ask in vain.
     *
     * @param  array{name: string, from?: mixed, then?: mixed}  $row
     * @param  list<Row>  $source  as at() answers it
     * @return array{list<Row>, ?string}
     */
    private static function value(array $row, array $source): array
    {
        $given = TransformNode::given($row);
        $rows = $given === null ? [] : [$given];
        $then = $row['then'] ?? [];
        // What the config alone says is all there is to say of a source not known.
        if ($source === []) {
            return [$rows, null];
        }
        if ($then === []) {
            return [$given === null ? [] : self::under($given['path'], $source), null];
        }

        $at = "values.{$row['name']}";
        $path = $row['from'][Entry::PATH];
        $problem = isset($source[0]['list']) || $source[0]['type'] === 'any'
            ? null
            : "{$at} has actions, and {$path} is no list";
        if (TransformNode::fault($then) !== null) {
            return [$rows, $problem];
        }

        [$typed, $lacks] = self::acted($source[0], $then);
        if ($lacks !== null) {
            $problem = "{$at} takes the field {$lacks}, and the items of {$path} have no field {$lacks}";
        }

        return [$given === null ? [] : [['path' => $given['path']] + $typed], $problem];
    }

    /**
     * The rows at() answers put under a name: of a group those under it too.
     *
     * @param  list<Row>  $source
     * @return list<Row>
     */
    public static function under(string $name, array $source): array
    {
        $rows = [['path' => $name] + $source[0]];
        if ($source[0]['type'] === 'group' && ! isset($source[0]['list'])) {
            foreach (array_slice($source, 1) as $row) {
                $rows[] = ['path' => "{$name}.{$row['path']}"] + $row;
            }
        }

        return $rows;
    }

    /**
     * What a sound chain of actions makes of a row, and the field it takes that the items have not.
     *
     * @param  Row  $row
     * @param  list<array<string, mixed>>  $then
     * @return array{Row, ?string}
     */
    public static function acted(array $row, array $then): array
    {
        $anys = ['path' => '', 'type' => 'any', 'list' => true];
        $lacks = null;
        foreach ($then as $action) {
            $kind = array_key_first($action);
            if ($kind === TransformNode::TAKE) {
                $field = $action[$kind];
                $taken = self::taken($row, $field);
                $lacks = $taken === null && self::isLacked($row, $field) ? $field : null;
                $row = $taken ?? $anys;

                continue;
            }
            $row = match ($kind) {
                TransformNode::FIRST => isset($row['list']) ? $row : $anys,
                TransformNode::JOIN => ['path' => '', 'type' => 'string'],
                default => ['path' => '', 'type' => 'integer'],
            };
        }

        return [$row, $lacks];
    }

    /**
     * The list of one field of each item, loose where the items are; null where they are not known to have it, and where
     * it is a list itself.
     *
     * @param  Row  $list
     * @return ?Row
     */
    private static function taken(array $list, string $field): ?array
    {
        $found = self::at($list['fields'] ?? [], $field);
        if ($found === [] || isset($found[0]['list'])) {
            return null;
        }

        return self::listOf($found) + array_intersect_key($list, ['loose' => true]);
    }

    /**
     * The list whose items are each what at() answers: of a group its rows are the `fields`, and only the list itself
     * is marked loose.
     *
     * @param  non-empty-list<Row>  $source
     * @return Row
     */
    public static function listOf(array $source): array
    {
        $fields = array_map(fn (array $row) => array_diff_key($row, ['loose' => true]), array_slice($source, 1));

        return ['path' => '', 'type' => $source[0]['type'], 'list' => true]
            + ($source[0]['type'] === 'group' ? ['fields' => $fields] : [])
            + array_intersect_key($source[0], ['loose' => true]);
    }

    /**
     * Whether the items of a list surely have no such field to take. A text or a number has none; of a group it is a
     * list, or one under a list but not at an index of it, or, unless the list is loose, one any reader finds gone.
     *
     * @param  Row  $list
     */
    private static function isLacked(array $list, string $field): bool
    {
        if (! isset($list['list']) || ! in_array($list['type'], InputFields::TYPES, true)) {
            return false;
        }
        if ($list['type'] !== 'group') {
            return true;
        }
        $fields = $list['fields'] ?? [];
        foreach ($fields as $row) {
            if (isset($row['list']) && $row['path'] === $field) {
                return true;
            }
            // An index of a list is a key a run can read.
            if (self::isPast($row, $field) && preg_match('/^\d+(\.|$)/', substr($field, strlen($row['path']) + 1)) !== 1) {
                return true;
            }
        }

        return $fields !== [] && ! isset($list['loose'])
            && Pieces::against('', '', $field, $fields, null)[0] === Pieces::GONE;
    }
}
