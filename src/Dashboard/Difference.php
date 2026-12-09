<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Dashboard\Resources\SkillResource;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Support\Canonical;

/**
 * What differs between two stored versions of a flow, read from their `graph`, `knowledge`, `host` and `skills` columns
 * as stored: never the registry, never the library, never a query, never an exception, so versions this application
 * cannot run are compared too. A knowledge document is named and never quoted: its whole entry is compared and left out
 * of the answer, and of a base nothing but its name is in it. A skill's changed instructions are given on both sides,
 * as a node's changed prompt is.
 */
final class Difference
{
    /**
     * @return array{
     *     same: bool,
     *     nodes: array{added: list<array{id: string, type: string}>, removed: list<array{id: string, type: string}>, changed: list<array<string, mixed>>, unchanged: int},
     *     edges: array{added: list<array{from: string, port: string, to: string}>, removed: list<array{from: string, port: string, to: string}>, unchanged: int},
     *     knowledge: array{added: list<array{base: string, document: ?string}>, removed: list<array{base: string, document: ?string}>, changed: list<array{base: string, document: ?string}>, unchanged: int},
     *     components: list<array{name: string, was: ?string, now: ?string}>,
     *     skills: list<array{name: string, change: 'added'|'removed'|'changed', parts: list<'text'|'tools'|'description'>, before: ?string, after: ?string}>
     * }
     */
    public static function between(Version $from, Version $to): array
    {
        $nodes = self::nodes(self::nodesOf($from->graph), self::nodesOf($to->graph));
        $edges = self::edges(self::edgesOf($from->graph), self::edgesOf($to->graph));
        $knowledge = self::knowledge(self::basesOf($from->knowledge), self::basesOf($to->knowledge));
        $components = self::components($from->host, $to->host);
        $skills = self::skills(SkillResource::copiesOf($from->skills), SkillResource::copiesOf($to->skills));

        return [
            'same' => $nodes['added'] === [] && $nodes['removed'] === [] && $nodes['changed'] === []
                && $edges['added'] === [] && $edges['removed'] === []
                && $knowledge['added'] === [] && $knowledge['removed'] === [] && $knowledge['changed'] === []
                && $components === [] && $skills === [],
            'nodes' => $nodes,
            'edges' => $edges,
            'knowledge' => $knowledge,
            'components' => $components,
            'skills' => $skills,
        ];
    }

    /** The parts of a skill's copy that are compared, each by the key it is stored under, in the order they are said. */
    private const SKILL_PARTS = ['text' => 'instructions', 'tools' => 'tools', 'description' => 'description'];

    /**
     * The skills added, removed and changed, sorted by name. A copy on both sides is changed when its instructions
     * (`text`), its tools (as an ordered list) or its description differ, each read as stored, keys in any order; a copy
     * that is not of a copy's shape is compared by the parts it has. A changed text carries the instructions of both
     * sides, null where a side's are not text.
     *
     * @param  array<string, mixed>  $was
     * @param  array<string, mixed>  $now
     * @return list<array{name: string, change: 'added'|'removed'|'changed', parts: list<string>, before: ?string, after: ?string}>
     */
    private static function skills(array $was, array $now): array
    {
        $differ = [];
        foreach (array_keys($was + $now) as $name) {
            $name = (string) $name;
            if (! array_key_exists($name, $was) || ! array_key_exists($name, $now)) {
                $differ[] = ['name' => $name, 'change' => array_key_exists($name, $now) ? 'added' : 'removed', 'parts' => [], 'before' => null, 'after' => null];

                continue;
            }
            $part = fn (mixed $copy, string $key) => self::canonical(is_array($copy) ? ($copy[$key] ?? null) : null);
            $parts = array_keys(array_filter(self::SKILL_PARTS, fn (string $key) => $part($was[$name], $key) !== $part($now[$name], $key)));
            if ($parts === []) {
                continue;
            }
            $text = in_array('text', $parts, true);
            $differ[] = [
                'name' => $name,
                'change' => 'changed',
                'parts' => $parts,
                'before' => $text ? self::instructions($was[$name]) : null,
                'after' => $text ? self::instructions($now[$name]) : null,
            ];
        }
        usort($differ, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $differ;
    }

    private static function instructions(mixed $copy): ?string
    {
        $instructions = is_array($copy) ? ($copy['instructions'] ?? null) : null;

        return is_string($instructions) ? $instructions : null;
    }

    /** @return array<string, array{type: string, config: array<mixed>}> by id, the first of a repeated id winning */
    private static function nodesOf(mixed $graph): array
    {
        $listed = is_array($graph) && is_array($graph['nodes'] ?? null) && array_is_list($graph['nodes']) ? $graph['nodes'] : [];

        $nodes = [];
        foreach ($listed as $node) {
            if (! is_array($node) || ! is_string($node['id'] ?? null) || isset($nodes[$node['id']])) {
                continue;
            }
            $config = $node['config'] ?? null;
            $nodes[$node['id']] = [
                'type' => is_string($node['type'] ?? null) ? $node['type'] : '',
                'config' => self::isObject($config) ? $config : [],
            ];
        }

        return $nodes;
    }

    /** @return array<string, array{from: string, port: string, to: string}> by triple, so a repeated one counts once */
    private static function edgesOf(mixed $graph): array
    {
        $listed = is_array($graph) && is_array($graph['edges'] ?? null) && array_is_list($graph['edges']) ? $graph['edges'] : [];

        $edges = [];
        foreach ($listed as $edge) {
            if (is_array($edge) && is_string($edge['from'] ?? null) && is_string($edge['port'] ?? null) && is_string($edge['to'] ?? null)) {
                $edges[json_encode([$edge['from'], $edge['port'], $edge['to']])] = ['from' => $edge['from'], 'port' => $edge['port'], 'to' => $edge['to']];
            }
        }

        return $edges;
    }

    /**
     * @param  array<string, array{type: string, config: array<mixed>}>  $was
     * @param  array<string, array{type: string, config: array<mixed>}>  $now
     * @return array{added: list<array{id: string, type: string}>, removed: list<array{id: string, type: string}>, changed: list<array<string, mixed>>, unchanged: int}
     */
    private static function nodes(array $was, array $now): array
    {
        $added = $removed = $changed = [];
        $unchanged = 0;

        foreach ($now as $id => $node) {
            $id = (string) $id;
            if (! isset($was[$id])) {
                $added[] = ['id' => $id, 'type' => $node['type']];

                continue;
            }
            $settings = [];
            self::settings($was[$id]['config'], $node['config'], [], $settings);
            usort($settings, fn ($a, $b) => self::comparePaths($a['path'], $b['path']));

            if ($was[$id]['type'] === $node['type'] && $settings === []) {
                $unchanged++;

                continue;
            }
            $changed[] = [
                'id' => $id,
                'type' => $node['type'],
                'type_was' => $was[$id]['type'] === $node['type'] ? null : $was[$id]['type'],
                'settings' => $settings,
            ];
        }
        foreach ($was as $id => $node) {
            if (! isset($now[(string) $id])) {
                $removed[] = ['id' => (string) $id, 'type' => $node['type']];
            }
        }

        $byId = fn ($a, $b) => strcmp($a['id'], $b['id']);
        usort($added, $byId);
        usort($removed, $byId);
        usort($changed, $byId);

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed, 'unchanged' => $unchanged];
    }

    /**
     * Two objects are descended into, key by key; anything else on either side is one setting, whole. An empty array
     * is an object here (JSON's `{}` and `[]` decode alike): equal to another empty array, and descended against an
     * object, but against nothing it is a key that was added or removed, and against a scalar or a list a value.
     *
     * @param  array<mixed>  $was
     * @param  array<mixed>  $now
     * @param  list<string>  $path
     * @param  list<array<string, mixed>>  $out
     */
    private static function settings(array $was, array $now, array $path, array &$out): void
    {
        foreach (array_keys($was + $now) as $key) {
            $hasWas = array_key_exists($key, $was);
            $hasNow = array_key_exists($key, $now);
            $here = [...$path, (string) $key];

            if ($hasWas && $hasNow && self::isObject($was[$key]) && self::isObject($now[$key])) {
                self::settings($was[$key], $now[$key], $here, $out);

                continue;
            }
            if ($hasWas && $hasNow && self::canonical($was[$key]) === self::canonical($now[$key])) {
                continue;
            }
            $out[] = [
                'path' => $here,
                'was' => $hasWas ? $was[$key] : null, 'was_set' => $hasWas,
                'now' => $hasNow ? $now[$key] : null, 'now_set' => $hasNow,
            ];
        }
    }

    /**
     * @param  array<string, array{from: string, port: string, to: string}>  $was
     * @param  array<string, array{from: string, port: string, to: string}>  $now
     * @return array{added: list<array{from: string, port: string, to: string}>, removed: list<array{from: string, port: string, to: string}>, unchanged: int}
     */
    private static function edges(array $was, array $now): array
    {
        $added = array_values(array_diff_key($now, $was));
        $removed = array_values(array_diff_key($was, $now));
        $byTriple = fn ($a, $b) => strcmp($a['from'], $b['from']) ?: strcmp($a['port'], $b['port']) ?: strcmp($a['to'], $b['to']);
        usort($added, $byTriple);
        usort($removed, $byTriple);

        return ['added' => $added, 'removed' => $removed, 'unchanged' => count(array_intersect_key($now, $was))];
    }

    /**
     * Each base as two parts: its documents, keyed by name and occurrence (the second `A.txt` is paired with the second),
     * each whole entry with its keys sorted; and the rest of it, everything else it holds, what cannot be read as a
     * document among them, so a change of any of it is a change of the base.
     *
     * @return array<string, array{rest: mixed, documents: array<string, array{name: string, entry: mixed}>}> by base name
     */
    private static function basesOf(mixed $knowledge): array
    {
        $bases = [];
        foreach (is_array($knowledge) ? $knowledge : [] as $name => $base) {
            if (! is_array($base)) {
                continue;
            }
            $documents = $odd = $seen = [];
            if (array_key_exists('documents', $base) && is_array($base['documents']) && array_is_list($base['documents'])) {
                foreach ($base['documents'] as $document) {
                    if (! is_array($document) || ! is_string($document['name'] ?? null)) {
                        $odd[] = $document;

                        continue;
                    }
                    $seen[$document['name']] = ($seen[$document['name']] ?? 0) + 1;
                    $documents[$seen[$document['name']].':'.$document['name']] = ['name' => $document['name'], 'entry' => self::canonical($document)];
                }
                unset($base['documents']);
            }
            $bases[(string) $name] = ['rest' => self::canonical(['base' => $base, 'odd' => $odd]), 'documents' => $documents];
        }

        return $bases;
    }

    /**
     * A base on both sides has an entry of its own (document null) when anything of it but its documents differs, or
     * when the documents it holds on both sides stand in another order: the engine sends them in that order.
     *
     * @param  array<string, array{rest: mixed, documents: array<string, array{name: string, entry: mixed}>}>  $was
     * @param  array<string, array{rest: mixed, documents: array<string, array{name: string, entry: mixed}>}>  $now
     * @return array{added: list<array{base: string, document: ?string}>, removed: list<array{base: string, document: ?string}>, changed: list<array{base: string, document: ?string}>, unchanged: int}
     */
    private static function knowledge(array $was, array $now): array
    {
        $added = $removed = $changed = [];
        $unchanged = 0;

        foreach ($now as $base => $held) {
            $base = (string) $base;
            if (! isset($was[$base])) {
                $added[] = ['base' => $base, 'document' => null];
                foreach ($held['documents'] as $document) {
                    $added[] = ['base' => $base, 'document' => $document['name']];
                }

                continue;
            }
            $before = $was[$base];
            $kept = array_keys(array_intersect_key($held['documents'], $before['documents']));
            if ($before['rest'] !== $held['rest'] || $kept !== array_keys(array_intersect_key($before['documents'], $held['documents']))) {
                $changed[] = ['base' => $base, 'document' => null];
            }
            foreach ($held['documents'] as $key => $document) {
                if (! isset($before['documents'][$key])) {
                    $added[] = ['base' => $base, 'document' => $document['name']];
                } elseif ($before['documents'][$key]['entry'] !== $document['entry']) {
                    $changed[] = ['base' => $base, 'document' => $document['name']];
                } else {
                    $unchanged++;
                }
            }
            foreach ($before['documents'] as $key => $document) {
                if (! isset($held['documents'][$key])) {
                    $removed[] = ['base' => $base, 'document' => $document['name']];
                }
            }
        }
        foreach ($was as $base => $held) {
            if (! isset($now[(string) $base])) {
                $removed[] = ['base' => (string) $base, 'document' => null];
                foreach ($held['documents'] as $document) {
                    $removed[] = ['base' => (string) $base, 'document' => $document['name']];
                }
            }
        }

        // A whole-base entry (document null) comes before that base's documents.
        $order = fn ($a, $b) => strcmp($a['base'], $b['base'])
            ?: ($a['document'] === null ? ($b['document'] === null ? 0 : -1) : ($b['document'] === null ? 1 : strcmp($a['document'], $b['document'])));
        usort($added, $order);
        usort($removed, $order);
        usort($changed, $order);

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed, 'unchanged' => $unchanged];
    }

    /** @return list<array{name: string, was: ?string, now: ?string}> */
    private static function components(mixed $was, mixed $now): array
    {
        $was = self::declared($was);
        $now = self::declared($now);

        $differ = [];
        foreach (array_keys($was + $now) as $name) {
            $before = $was[$name] ?? null;
            $after = $now[$name] ?? null;
            if ($before !== $after) {
                $differ[] = ['name' => (string) $name, 'was' => $before, 'now' => $after];
            }
        }
        usort($differ, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $differ;
    }

    /** @return array<string, ?string> */
    private static function declared(mixed $host): array
    {
        $declared = [];
        foreach (is_array($host) ? $host : [] as $name => $version) {
            $declared[(string) $name] = is_scalar($version) ? (string) $version : null;
        }

        return $declared;
    }

    /** A JSON object once decoded: an array that is not a list, or an empty one. */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    /** Keys sorted at every level, so key order is never a difference. */
    private static function canonical(mixed $value): mixed
    {
        return is_array($value) ? Canonical::sorted($value) : $value;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function comparePaths(array $a, array $b): int
    {
        foreach ($a as $i => $segment) {
            if (! isset($b[$i])) {
                return 1;
            }
            if (($order = strcmp($segment, $b[$i])) !== 0) {
                return $order;
            }
        }

        return count($a) <=> count($b);
    }
}
