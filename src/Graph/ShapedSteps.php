<?php

namespace NeuroMomentum\Plexus\Graph;

use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\TransformNode;

/**
 * The Transform steps of one graph, each of their values typed through the one it reads.
 *
 * @phpstan-import-type Row from Pieces
 */
final class ShapedSteps
{
    private const array NOTHING = ['rows' => [], 'problems' => []];

    /** @var array<int|string, list<array{name: string, from?: mixed, then?: mixed}>> by the step's id */
    private array $values = [];

    /** @var array<int|string, array<int|string, int>> the place of the first value of each name, by the step's id */
    private array $places = [];

    /** @var array<string, true> the values being typed, each read by the one before it */
    private array $open = [];

    /** @var array<string, array{rows: list<Row>, problems: list<string>}> */
    private array $kept = [];

    /**
     * @param  array<int|string, array{type: mixed, config: array<string, mixed>, node: ?Node}>  $held  as Graph::held()
     * @param  array<int|string, ?list<Row>>  $own  what the other nodes give, by id
     * @param  array<int|string, true>  $leaving  the nodes whose failure's port is on
     */
    public function __construct(
        array $held,
        private readonly array $own,
        private readonly array $leaving,
        private readonly int|string|null $trigger,
    ) {
        foreach ($held as $id => $node) {
            // A type that extends it says itself what it gives.
            if ($node['node'] !== null && $node['node']::class === TransformNode::class) {
                $this->values[$id] = TransformNode::rows($node['config']) ?? [];
                $this->places[$id] = array_flip(array_reverse(array_column($this->values[$id], 'name'), true));
            }
        }
    }

    /**
     * What Shaped::of() says of each Transform step, a sentence said of two of its values once.
     *
     * @return array<int|string, array{rows: list<Row>, problems: list<string>}>
     */
    public function all(): array
    {
        $all = [];
        foreach ($this->values as $id => $values) {
            $said = [];
            foreach (array_keys($values) as $place) {
                $said[] = $this->value($id, $place)[0];
            }
            $all[$id] = [
                'rows' => array_merge(...array_column($said, 'rows')),
                'problems' => array_values(array_unique(array_merge(...array_column($said, 'problems')))),
            ];
        }

        return $all;
    }

    /**
     * One value, nothing where it is open, and the open value it came back to. What is typed in such a ring depends on
     * where the asking began, so it is not kept.
     *
     * @return array{array{rows: list<Row>, problems: list<string>}, ?string}
     */
    private function value(int|string $id, int $place): array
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
        $shaped = Shaped::of(['values' => [$this->values[$id][$place]]], $at);
        unset($this->open[$key]);

        if ($ring === null) {
            $this->kept[$key] = $shaped;
        }

        // A value that reads a ring from outside it is none of the ring.
        return [$shaped, $ring === $key ? null : $ring];
    }

    /**
     * What a path of the trigger's input or of a node's output holds, as Shaped::of() asks for it, with the failure's
     * two rows where the node's port is on, and the open value it came back to.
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
        if (isset($this->values[$id])) {
            $place = $this->places[$id][explode('.', $key, 2)[0]] ?? null;
            [$shaped, $ring] = $place === null ? [self::NOTHING, null] : $this->value($id, $place);
            $rows = $shaped['rows'];
        }

        return [Shaped::at(isset($this->leaving[$id]) ? [...$rows, ...Pieces::FAILURE] : $rows, $key), $ring];
    }
}
