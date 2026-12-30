<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\LoopSteps;
use NeuroMomentum\Plexus\Graph\Pieces;
use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Registry;

/**
 * A stored graph as the canvas draws it, built from the JSON and never through `Graph::fromArray()`, so a graph this
 * application cannot run is still shown. It never throws: what is not a graph's shape is left out, and a node type
 * that throws on its config counts as not known for that node.
 */
final class GraphResource
{
    /**
     * What each node gives and the state of each path it reads are Pieces' answer, made here unless one is given. A
     * node whose id Pieces does not hold, one outside [A-Za-z0-9_-]+, gives null and has no state. A step of a loop
     * names it in `loop`, and no other node has that key.
     *
     * @param  ?array{gives: array<int|string, ?list<array<string, mixed>>>, states: array<int|string, array<string, string>>, gone: array<int|string, list<string>>}  $pieces
     * @return array{nodes: list<array<string, mixed>>, edges: list<array{from: string, port: string, to: string}>}
     */
    public static function of(mixed $stored, Registry $registry, ?array $pieces = null): array
    {
        $edges = Graph::storedEdges($stored, listed: true);
        $pieces ??= (new Pieces($registry))->of($stored);
        $loopOf = LoopSteps::loopOf($stored);

        $built = [];
        foreach (Graph::storedNodes($stored) as $id => $node) {
            $built[$id] = self::node((string) $id, $node, $edges, $registry, $pieces)
                + (isset($loopOf[$id]) ? ['loop' => $loopOf[$id]] : []);
        }
        uksort($built, fn ($a, $b) => strcmp((string) $a, (string) $b));

        return ['nodes' => array_values($built), 'edges' => $edges];
    }

    /**
     * @param  array{type: string, config: array<string, mixed>}  $node
     * @param  list<array{from: string, port: string, to: string}>  $edges
     * @param  array{gives: array<int|string, ?list<array<string, mixed>>>, states: array<int|string, array<string, string>>}  $pieces
     * @return array<string, mixed>
     */
    private static function node(string $id, array $node, array $edges, Registry $registry, array $pieces): array
    {
        ['type' => $type, 'config' => $config] = $node;

        $known = null;
        if ($type !== '' && $registry->has($type)) {
            try {
                $nodeType = $registry->nodeType($type);
                $known = [
                    'ports' => array_values(array_map('strval', FailureSettings::ports($nodeType, $config))),
                    'trigger' => $nodeType->trigger(),
                    'calls_model' => $nodeType->callsModel(),
                ];
            } catch (\Throwable) {
                $known = null;
            }
        }

        return [
            'id' => $id,
            'type' => $type,
            'known' => $known !== null,
            'trigger' => $known['trigger'] ?? null,
            'calls_model' => $known['calls_model'] ?? null,
            'ports' => $known['ports'] ?? self::portsOfEdges($id, $edges),
            // What a type reads is not what makes it known: one that throws there keeps its ports.
            'reads' => $type !== '' && $registry->has($type) ? Graph::reads($registry->nodeType($type), $config) : [],
            'gives' => $pieces['gives'][$id] ?? null,
            // A map is an object in JSON, also when it is empty or its keys are digits.
            'states' => (object) ($pieces['states'][$id] ?? []),
            // An empty config is an object in JSON, not a list.
            'config' => $config === [] ? (object) [] : $config,
        ];
    }

    /**
     * @param  list<array{from: string, port: string, to: string}>  $edges
     * @return list<string>
     */
    private static function portsOfEdges(string $id, array $edges): array
    {
        $ports = [];
        foreach ($edges as $edge) {
            if ($edge['from'] === $id) {
                $ports[$edge['port']] = true;
            }
        }
        $ports = array_map('strval', array_keys($ports));
        usort($ports, 'strcmp');

        return $ports;
    }
}
