<?php

namespace NeuroMomentum\Plexus\Graph;

use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\FailNode;
use NeuroMomentum\Plexus\Nodes\FlowTrigger;
use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Registry;

/** What a flow returns: the union, by path, of what each of a version's endings says it gives. */
final class Returns
{
    public function __construct(private readonly Registry $registry) {}

    /**
     * What a version of the flow returns, as `GET api/flows/{slug}/returns` answers it: the version's number, the active
     * version's number, and what of() says of its graph. With no version both lists are empty.
     *
     * @return array{version: ?int, active: ?int, endings: list<array<string, mixed>>, rows: list<array<string, mixed>>}
     */
    public function read(Flow $flow, ?Version $version): array
    {
        return [
            'version' => $version?->number,
            'active' => $flow->active_version_id === null ? null : $flow->activeVersion()->value('number'),
        ] + $this->of($version?->graph);
    }

    /**
     * The endings in the order of the nodes' ids, and each path they give: a group's fields directly under it, nothing
     * under a list. `ends` is null where every ending gives the path, and a list of groups keeps `fields` where each of
     * them says the same ones. Never throws on a graph or on a host's type.
     *
     * @return array{
     *     endings: list<array{node: string, type: string, says: bool}>,
     *     rows: list<array{path: string, type: string, list: bool, ends: ?list<string>, refused: ?string, fields?: list<array<string, mixed>>}>,
     * }
     */
    public function of(mixed $graph): array
    {
        $endings = [];
        $rows = [];
        foreach ($this->endings($graph) as $id => $node) {
            $given = Pieces::given($node['node'], $node['config']);
            $endings[] = ['node' => (string) $id, 'type' => is_string($node['type']) ? $node['type'] : '', 'says' => $given !== null];

            $own = self::own($given ?? [], $node['node']);
            $types = array_column($own, 'type', 'path');
            foreach ($own as $row) {
                $path = $row['path'];
                $list = isset($row['list']);
                $fields = $row['fields'] ?? null;
                // A path may be all digits, which a key would turn into a number: the row keeps the path itself.
                $held = $rows[$path] ?? ['path' => $path, 'type' => $row['type'], 'list' => $list, 'ends' => [], 'sound' => false, 'fields' => $fields];
                if (self::ordered($held['fields']) !== self::ordered($fields)) {
                    $held['fields'] = null;
                }
                if ($held['type'] !== $row['type'] || $held['list'] !== $list) {
                    $held = ['type' => 'any', 'list' => false] + $held;
                }
                $held['ends'][(string) $id] = true;
                $held['sound'] = $held['sound'] || self::sound($path, $types);
                $rows[$path] = $held;
            }
        }

        return ['endings' => $endings, 'rows' => self::answered(array_values($rows), count($endings))];
    }

    /**
     * The nodes that have no port, or a port no edge leaves, by id in the ids' order. A node whose ports cannot be asked
     * is one where no edge leaves it. A step of the type `fail` gives nothing back, so it is none of them.
     *
     * @return array<int|string, array{type: mixed, config: array<string, mixed>, node: ?Node}>
     */
    private function endings(mixed $graph): array
    {
        $left = [];
        foreach (Graph::storedEdges($graph) as $edge) {
            $left[$edge['from']][$edge['port']] = true;
        }

        $held = Graph::held($graph, $this->registry);
        uksort($held, fn (int|string $a, int|string $b) => strcmp((string) $a, (string) $b));

        return array_filter($held, function (array $node, int|string $id) use ($left) {
            if ($node['node'] instanceof FailNode) {
                return false;
            }
            $ports = Graph::portsRead($this->registry, $node);
            if ($ports === null) {
                return ! isset($left[$id]);
            }

            return $ports === [] || array_diff($ports, array_map(strval(...), array_keys($left[$id] ?? []))) !== [];
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * An ending's rows that are the flow's to return: none of the run's own keys, nothing a loop gives to its steps alone,
     * and nothing under a list.
     *
     * @param  list<array{path: string, type: string, list?: true, fields?: list<array<string, mixed>>}>  $given
     * @return list<array{path: string, type: string, list?: true, fields?: list<array<string, mixed>>}>
     */
    private static function own(array $given, ?Node $node): array
    {
        $kept = [...Interpreter::RUNS_OWN, ...Looped::isLoop($node) ? ForEachNode::INSIDE : []];
        $lists = [];
        foreach ($given as $row) {
            if (isset($row['list'])) {
                $lists[] = "{$row['path']}.";
            }
        }

        return array_values(array_filter($given, function (array $row) use ($lists, $kept) {
            if (in_array(explode('.', $row['path'], 2)[0], $kept, true)) {
                return false;
            }
            foreach ($lists as $list) {
                if (str_starts_with($row['path'], $list)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * The fields of an item by their paths, those of a list inside it too; null where none are said.
     *
     * @param  ?list<array<string, mixed>>  $fields
     * @return ?list<array<string, mixed>>
     */
    private static function ordered(?array $fields): ?array
    {
        if ($fields === null) {
            return null;
        }
        usort($fields, fn (array $a, array $b) => strcmp($a['path'], $b['path']));

        return array_map(
            fn (array $row) => isset($row['fields']) ? ['fields' => self::ordered($row['fields'])] + $row : $row,
            $fields,
        );
    }

    /**
     * Whether a run finds this path in an ending's output: the nearest path given above it, if there is one, is its
     * parent, a group or any, and found itself. A name with a dot inside a group reads as one level more.
     *
     * @param  array<int|string, string>  $types  the ending's types by path
     */
    private static function sound(string $path, array $types): bool
    {
        $names = explode('.', $path);
        for ($length = count($names) - 1; $length > 0; $length--) {
            $above = implode('.', array_slice($names, 0, $length));
            if (isset($types[$above])) {
                return $length === count($names) - 1
                    && in_array($types[$above], ['group', 'any'], true)
                    && self::sound($above, $types);
            }
        }

        return true;
    }

    /**
     * The rows as they are answered: in the order they were first given, each under the groups that hold it.
     *
     * @param  list<array{path: string, type: string, list: bool, ends: array<int|string, true>, sound: bool, fields: ?list<array<string, mixed>>}>  $rows
     * @return list<array{path: string, type: string, list: bool, ends: ?list<string>, refused: ?string, fields?: list<array<string, mixed>>}>
     */
    private static function answered(array $rows, int $endings): array
    {
        $first = [];
        foreach ($rows as $index => $row) {
            $first[$row['path']] = sprintf('%06d', $index);
        }

        $places = [];
        foreach ($rows as $index => $row) {
            $names = explode('.', $row['path']);
            $place = '';
            for ($length = 1; $length <= count($names); $length++) {
                $place .= $first[implode('.', array_slice($names, 0, $length))] ?? '';
            }
            $places[$index] = $place;
        }
        asort($places, SORT_STRING);

        return array_map(function (int $index) use ($rows, $endings) {
            $row = $rows[$index];

            return [
                'path' => $row['path'],
                'type' => $row['type'],
                'list' => $row['list'],
                'ends' => count($row['ends']) === $endings ? null : array_map(strval(...), array_keys($row['ends'])),
                'refused' => match (true) {
                    ! $row['sound'] || preg_match(FlowTrigger::PATH, $row['path']) !== 1 => 'name',
                    strlen($row['path']) > FlowTrigger::PATH_LENGTH => 'length',
                    default => null,
                },
            ] + ($row['fields'] === null ? [] : ['fields' => $row['fields']]);
        }, array_keys($places));
    }
}
