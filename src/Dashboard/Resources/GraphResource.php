<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Registry;

/**
 * A stored graph as the canvas draws it, built from the JSON itself and never through `Graph::fromArray()`, so a
 * graph this application cannot run (a node type it does not register, a shape no import accepts) is still shown.
 * It never throws: what is not the shape of a graph is left out, and a node type that throws on a config it does
 * not expect counts as not known for that node.
 */
final class GraphResource
{
    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array{from: string, port: string, to: string}>}
     */
    public static function of(mixed $stored, Registry $registry): array
    {
        $nodes = is_array($stored) && is_array($stored['nodes'] ?? null) && array_is_list($stored['nodes']) ? $stored['nodes'] : [];
        $edges = self::edges($stored);

        $built = [];
        foreach ($nodes as $node) {
            if (! is_array($node) || ! is_string($node['id'] ?? null) || isset($built[$node['id']])) {
                continue;
            }
            $built[$node['id']] = self::node($node['id'], $node, $edges, $registry);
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
     * @return array<string, mixed>
     */
    private static function node(string $id, array $node, array $edges, Registry $registry): array
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        $config = $node['config'] ?? null;
        $config = is_array($config) && ($config === [] || ! array_is_list($config)) ? $config : [];

        $known = null;
        if ($type !== '' && $registry->has($type)) {
            try {
                $nodeType = $registry->nodeType($type);
                $known = [
                    'ports' => array_values(array_map('strval', $nodeType->ports($config))),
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
            'reads' => $type !== '' && $registry->has($type) ? self::reads($registry->nodeType($type), $config) : [],
            // An empty config is an object in JSON, not a list.
            'config' => $config === [] ? (object) [] : $config,
        ];
    }

    /**
     * The dot paths the node reads from the run with this config, each once, in the order its type says (`Node::reads()`):
     * none for a type that is not a `Node`, that throws, or for what it answers that is not a string of UTF-8. What a type reads
     * is not what makes it known: one that throws here keeps its ports.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private static function reads(NodeType $type, array $config): array
    {
        if (! $type instanceof Node) {
            return [];
        }

        try {
            $paths = $type->reads($config);
        } catch (\Throwable) {
            return [];
        }

        // A string that is not UTF-8 could not be sent in the answer at all.
        return array_values(array_unique(array_filter(
            is_array($paths) ? $paths : [],
            fn (mixed $path) => is_string($path) && mb_check_encoding($path, 'UTF-8'),
        )));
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
