<?php

namespace NeuroMomentum\Plexus\Graph;

use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\Node;

/**
 * What a loop gives, typed by the rows its two paths read, and what those paths cannot read. `$at` is the closure
 * Shaped::of() asks. Never throws on a config.
 *
 * @phpstan-import-type Row from Pieces
 */
final class Looped
{
    /** Whether a node is Plexus's own loop. A type that extends it says itself what it gives. */
    public static function isLoop(?Node $node): bool
    {
        return $node !== null && $node::class === ForEachNode::class;
    }

    /**
     * What a loop gives to its own steps, each row marked `inside`: an item of its list with the item's fields, and the
     * item's number. An item that may hold a field no row names is loose.
     *
     * @param  array<string, mixed>  $config
     * @param  \Closure(string): list<Row>  $at
     * @return list<Row>
     */
    public static function inside(array $config, \Closure $at): array
    {
        $rows = [...self::item(self::read($config, 'list', $at)), ['path' => 'number', 'type' => 'integer']];

        return array_map(fn (array $row) => $row + ['inside' => true], $rows);
    }

    /**
     * What a loop gives once it has ended: the list of what each item gave, where a value is chosen, and how many items
     * were skipped.
     *
     * @param  array<string, mixed>  $config
     * @param  \Closure(string): list<Row>  $at
     * @return list<Row>
     */
    public static function after(array $config, \Closure $at): array
    {
        $skipped = ['path' => 'skipped', 'type' => 'integer'];
        if (ForEachNode::path($config, 'gives') === null) {
            return [$skipped];
        }

        $given = self::read($config, 'gives', $at);
        if ($given === [] || isset($given[0]['list'])) {
            $given = [['path' => '', 'type' => 'any']];
        }

        return [['path' => 'results'] + Shaped::listOf($given), $skipped];
    }

    /**
     * The sentences of what the two paths read in vain, without the loop's id. The caller leaves out of the config a
     * path that is gone.
     *
     * @param  array<string, mixed>  $config
     * @param  \Closure(string): list<Row>  $at
     * @param  list<string>  $steps  the ids of the loop's steps
     * @return list<string>
     */
    public static function problems(string $loop, array $config, \Closure $at, array $steps): array
    {
        $problems = [];

        $list = ForEachNode::path($config, 'list') ?? '';
        $source = self::read($config, 'list', $at)[0] ?? null;
        if (in_array((string) (Pieces::source($list, null)[0] ?? ''), [$loop, ...$steps], true)) {
            $problems[] = 'list '.self::readsInside($list, $loop);
        } elseif ($source !== null && ! isset($source['list']) && $source['type'] !== 'any') {
            $problems[] = "list reads {$list}, which is no list";
        }

        $gives = ForEachNode::path($config, 'gives') ?? '';
        if (self::isOutside($loop, $gives, $steps)) {
            $problems[] = "gives reads {$gives}, which no step of the loop {$loop} gives";
        }

        return array_values(array_filter($problems, fn (string $problem) => mb_check_encoding($problem, 'UTF-8')));
    }

    /** The sentence of a path that reads, from outside a loop, what only the loop's steps are given. */
    public static function readsInside(string $path, string $loop): string
    {
        return "reads {$path}, which only the steps of the loop {$loop} are given";
    }

    /**
     * Whether a path reads the run's input, a node outside the loop, or what the loop gives once it has ended.
     *
     * @param  list<string>  $steps
     */
    private static function isOutside(string $loop, string $path, array $steps): bool
    {
        $source = Pieces::source($path, null);
        if ($source === null) {
            return false;
        }
        [$id, $key] = $source;
        if ((string) $id !== $loop) {
            return ! in_array((string) $id, $steps, true);
        }

        return $key !== null && ! ForEachNode::isInside($key);
    }

    /**
     * The rows of one item of a list, as at() answers the list; of any type where it is not known to be one.
     *
     * @param  list<Row>  $list
     * @return non-empty-list<Row>
     */
    private static function item(array $list): array
    {
        if (! isset($list[0]['list'])) {
            return [['path' => 'item', 'type' => 'any']];
        }

        $type = $list[0]['type'];
        $fields = $list[0]['fields'] ?? [];
        $rows = Shaped::under('item', [['path' => '', 'type' => $type], ...$fields]);
        if ($type !== 'group' || ($fields !== [] && ! isset($list[0]['loose']))) {
            return $rows;
        }

        return array_map(fn (array $row) => $row['type'] === 'group' ? $row + ['loose' => true] : $row, $rows);
    }

    /**
     * What the path a setting holds reads; [] where it holds none.
     *
     * @param  array<string, mixed>  $config
     * @param  \Closure(string): list<Row>  $at
     * @return list<Row>
     */
    private static function read(array $config, string $key, \Closure $at): array
    {
        $path = ForEachNode::path($config, $key);

        return $path === null ? [] : $at($path);
    }
}
