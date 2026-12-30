<?php

namespace NeuroMomentum\Plexus\Graph;

use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\TransformNode;

/**
 * The Transform steps and the loops of one graph, each value they give typed through the one it reads. A loop is typed
 * in two parts, each by a path of its own: what its steps are given, and what it gives once it has ended.
 *
 * @phpstan-import-type Row from Pieces
 *
 * @phpstan-type Said array{rows: list<Row>, problems: list<string>}
 */
final class ShapedSteps
{
    private const array NOTHING = ['rows' => [], 'problems' => []];

    /** The names a loop gives once it has ended, by the part that gives them; its steps are given the others. */
    private const array AFTER = ['results' => 'after', 'skipped' => 'after'];

    /** @var array<int|string, array<int|string, \Closure(\Closure): Said>> what types each part of a step, by its id */
    private array $parts = [];

    /** @var array<int|string, array<int|string, int|string>> the part that gives each name first, by the step's id */
    private array $places = [];

    /** @var array<string, true> the parts being typed, each read by the one before it */
    private array $open = [];

    /** @var array<string, Said> */
    private array $kept = [];

    /**
     * @param  array<int|string, array{type: mixed, config: array<string, mixed>, node: ?Node}>  $held  as Graph::held()
     * @param  array<int|string, ?list<Row>>  $own  what the other nodes give, by id
     * @param  array<int|string, true>  $leaving  the nodes whose failure's port is on
     * @param  array<int|string, list<string>>  $loops  the steps of each loop, by its id
     */
    public function __construct(
        private readonly array $held,
        private readonly array $own,
        private readonly array $leaving,
        private readonly int|string|null $trigger,
        private readonly array $loops,
    ) {
        foreach ($held as $id => ['config' => $config, 'node' => $node]) {
            // A type that extends it says itself what it gives.
            if ($node !== null && $node::class === TransformNode::class) {
                $values = TransformNode::rows($config) ?? [];
                $this->parts[$id] = array_map(
                    fn (array $value) => fn (\Closure $at) => Shaped::of(['values' => [$value]], $at),
                    $values,
                );
                $this->places[$id] = array_flip(array_reverse(array_column($values, 'name'), true));
            }
        }
        foreach (array_keys($loops) as $id) {
            $config = $held[$id]['config'];
            $this->parts[$id] = [
                'inside' => fn (\Closure $at) => ['rows' => Looped::inside($config, $at), 'problems' => []],
                'after' => fn (\Closure $at) => ['rows' => Looped::after($config, $at), 'problems' => []],
            ];
            $this->places[$id] = array_fill_keys(ForEachNode::INSIDE, 'inside') + self::AFTER;
        }
    }

    /**
     * What each of these steps gives, by its id.
     *
     * @return array<int|string, list<Row>>
     */
    public function rows(): array
    {
        $rows = [];
        foreach (array_keys($this->parts) as $id) {
            $rows[$id] = array_merge(...array_column($this->said($id), 'rows'));
        }

        return $rows;
    }

    /**
     * What is said of one node, nothing where it is neither: a sentence said of two values of a Transform once. Of a
     * loop's path that is gone nothing is said, as another sentence says it.
     *
     * @param  list<int|string>  $gone  the paths the node reads that are gone
     * @return list<string>
     */
    public function problems(int|string $id, array $gone): array
    {
        if (isset($this->loops[$id])) {
            $config = array_filter($this->held[$id]['config'], fn (mixed $value) => ! in_array($value, $gone, true));

            return Looped::problems((string) $id, $config, fn (string $path) => $this->at($path)[0], $this->loops[$id]);
        }

        return array_values(array_unique(array_merge(...array_column($this->said($id), 'problems'))));
    }

    /** @return list<Said> what is said of each part of one step */
    private function said(int|string $id): array
    {
        return array_map(fn (int|string $place) => $this->value($id, $place)[0], array_keys($this->parts[$id] ?? []));
    }

    /**
     * One part of a step, nothing where it is open, and the open one it came back to. What is typed in such a ring depends on
     * where the asking began, so it is not kept.
     *
     * @return array{Said, ?string}
     */
    private function value(int|string $id, int|string $place): array
    {
        $key = "{$id}.{$place}";
        if (isset($this->kept[$key])) {
            return [$this->kept[$key], null];
        }
        if (isset($this->open[$key])) {
            return [self::NOTHING, $key];
        }

        $this->open[$key] = true;
        $ring = null;
        $at = function (string $path) use (&$ring): array {
            [$rows, $ring] = $this->at($path);

            return $rows;
        };
        $shaped = ($this->parts[$id][$place])($at);
        unset($this->open[$key]);

        if ($ring === null) {
            $this->kept[$key] = $shaped;
        }

        // A part that reads a ring from outside it is none of the ring.
        return [$shaped, $ring === $key ? null : $ring];
    }

    /**
     * What a path of the trigger's input or of a node's output holds, as Shaped::of() asks for it, with the failure's
     * two rows where the node's port is on, and the open part it came back to. The mark `inside` stays with the loop.
     *
     * @return array{list<Row>, ?string}
     */
    private function at(string $path): array
    {
        [$id, $key] = Pieces::source($path, $this->trigger) ?? [null, null];
        if ($id === null || $key === null) {
            return [[], null];
        }

        $rows = $this->own[$id] ?? [];
        $ring = null;
        if (isset($this->parts[$id])) {
            $place = $this->places[$id][explode('.', $key, 2)[0]] ?? null;
            [$shaped, $ring] = $place === null ? [self::NOTHING, null] : $this->value($id, $place);
            $rows = array_map(fn (array $row) => array_diff_key($row, ['inside' => true]), $shaped['rows']);
        }

        return [Shaped::at(isset($this->leaving[$id]) ? [...$rows, ...Pieces::FAILURE] : $rows, $key), $ring];
    }
}
