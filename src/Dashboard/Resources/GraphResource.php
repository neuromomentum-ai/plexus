<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use NeuroMomentum\Plexus\Graph\Graph;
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
     * node whose id Pieces does not hold, one outside [A-Za-z0-9_-]+, gives null and has no state.
     *
     * @param  ?array{gives: array<int|string, ?list<array<string, mixed>>>, states: array<int|string, array<string, string>>, gone: array<int|string, list<string>>}  $pieces
     * @return array{nodes: list<array<string, mixed>>, edges: list<array{from: string, port: string, to: string}>}
     */
    public static function of(mixed $stored, Registry $registry, ?array $pieces = null): array
    {
        $nodes = is_array($stored) && is_array($stored['nodes'] ?? null) && array_is_list($stored['nodes']) ? $stored['nodes'] : [];
        $edges = self::edges($stored);
        $pieces ??= (new Pieces($registry))->of($stored);

        $built = [];
        foreach ($nodes as $node) {
            if (! is_array($node) || ! is_string($node['id'] ?? null) || isset($built[$node['id']])) {
                continue;
            }
            $built[$node['id']] = self::node($node['id'], $node, $edges, $registry, $pieces);
        }
        uksort($built, fn ($a, $b) => strcmp((string) $a, (string) $b));

        return ['nodes' => array_values($built), 'edges' => $edges];
    }

    /** @return list<array{from: string, port: string, to: string}> */
    private static function edges(mixed $stored): array
    {
        $listed = is_array($stored) && is_array($stored['edges'] ?? null) && array_is_list($stored['edges']) ? $stored['edges'] : [];

        $edges = [];
        foreach ($listed as $edge) {
            if (is_array($edge) && is_string($edge['from'] ?? null) && is_string($edge['port'] ?? null) && is_string($edge['to'] ?? null)) {
                $edges[] = ['from' => $edge['from'], 'port' => $edge['port'], 'to' => $edge['to']];
            }
        }

        return $edges;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<array{from: string, port: string, to: string}>  $edges
     * @param  array{gives: array<int|string, ?list<array<string, mixed>>>, states: array<int|string, array<string, string>>}  $pieces
     * @return array<string, mixed>
     */
    private static function node(string $id, array $node, array $edges, Registry $registry, array $pieces): array
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        $config = $node['config'] ?? null;
        $config = is_array($config) && ($config === [] || ! array_is_list($config)) ? $config : [];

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
