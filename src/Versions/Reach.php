<?php

namespace NeuroMomentum\Plexus\Versions;

use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;

/**
 * What a version does through the versions it calls, from their stored graphs as Pins reads them. A called version this
 * application cannot read is named, and what it calls is not followed. Bound scoped: a version's graph is read once.
 */
final class Reach
{
    /** @var array<int, ?array{models: list<array{node: string, model: ?string}>, approvals: list<string>, waits: bool}> by version id; null where it cannot be read */
    private array $held = [];

    public function __construct(private readonly Registry $registry, private readonly Pins $pins) {}

    /** What $version does through the versions it calls; its own nodes are not counted. Where it calls none, nothing is read. */
    public function of(Version $version): Reached
    {
        return $this->reached($this->called($version));
    }

    /**
     * What $version, of the flow $slug named $name, does itself and, where $follows, through the versions it calls, with
     * $version in the place of the one called directly.
     */
    public function whole(Version $version, string $slug, string $name, bool $follows = true): Reached
    {
        $itself = ['slug' => $slug, 'name' => $name, 'version' => $version, 'by' => $version];

        return $this->reached([[$itself], ...($follows && $this->held($version) !== null ? $this->called($version) : [])]);
    }

    /**
     * The nodes of a graph that call a model, each with the model it names.
     *
     * @return list<array{node: string, model: ?string}>
     */
    public static function models(Graph $graph, Registry $registry): array
    {
        $models = [];
        foreach ($graph->nodes() as $node) {
            if ($registry->nodeType($node['type'])->callsModel()) {
                $model = $node['config']['model'] ?? null;
                $models[] = ['node' => $node['id'], 'model' => is_string($model) ? $model : null];
            }
        }

        return $models;
    }

    /** @return \Generator<int, list<array{slug: string, name: string, version: Version, by: Version}>> */
    private function called(Version $version): \Generator
    {
        return $this->pins->levels([$version], fn (Version $called) => $this->held($called) !== null);
    }

    /** @param  iterable<list<array{slug: string, name: string, version: Version, by: Version}>>  $levels */
    private function reached(iterable $levels): Reached
    {
        // The version called directly that leads to each, by version id.
        $direct = [];
        $models = [];
        $approvals = [];
        $model = null;
        $wait = null;
        $unread = null;
        foreach ($levels as $level) {
            foreach ($level as $call) {
                ['slug' => $slug, 'version' => $version] = $call;
                $first = $direct[$version->getKey()] = $direct[$call['by']->getKey()] ?? $call;
                $held = $this->held($version);
                if ($held === null) {
                    $unread ??= ['slug' => $slug, 'name' => $call['name'], 'number' => $version->number];

                    continue;
                }

                foreach ($held['models'] as $node) {
                    $models[] = ['node' => $node['node'], 'flow' => $slug, 'model' => $node['model']];
                }
                foreach ($held['approvals'] as $node) {
                    $approvals[] = ['node' => $node, 'flow' => $slug];
                }
                $number = $first['version']->number;
                if ($held['models'] !== []) {
                    $model ??= ['slug' => $first['slug'], 'name' => $first['name'], 'number' => $number];
                }
                if ($held['waits']) {
                    $wait ??= ['slug' => $first['slug'], 'number' => $number, 'own' => $first['version'] === $version];
                }
            }
        }

        return new Reached($model !== null, $wait !== null, $models, $approvals, $model, $wait, $unread);
    }

    /**
     * What the version's own nodes do, or null where this application cannot read its graph: a host's node type that throws
     * as it is read keeps it from that too.
     *
     * @return ?array{models: list<array{node: string, model: ?string}>, approvals: list<string>, waits: bool}
     */
    private function held(Version $version): ?array
    {
        $id = (int) $version->getKey();
        if (! array_key_exists($id, $this->held)) {
            try {
                $graph = $version->graph($this->registry);
                $waiting = array_filter($graph->nodes(), fn (array $node) => $this->registry->waits($node['type']));
                $this->held[$id] = [
                    'models' => self::models($graph, $this->registry),
                    'approvals' => array_column(array_filter($waiting, fn (array $node) => $node['type'] === 'approval'), 'id'),
                    'waits' => $waiting !== [],
                ];
            } catch (\Throwable) {
                $this->held[$id] = null;
            }
        }

        return $this->held[$id];
    }
}
