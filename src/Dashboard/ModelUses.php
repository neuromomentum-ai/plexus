<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;

/**
 * What names a model: the nodes of every version of every flow (an older version can be activated again) whose
 * `config.model` is its id, and every flow whose case set's judge names it. Read in one pass over the versions, a
 * hundred graphs at a time, and one over the flows' case sets; nothing is written.
 */
final class ModelUses
{
    /** @return array{nodes: list<array{flow: string, version: int, node: string}>, judges: list<string>} */
    public static function of(string $model): array
    {
        return self::everyModel()[$model] ?? ['nodes' => [], 'judges' => []];
    }

    /** @return array<string, int> each model named, with how many nodes and judges name it */
    public static function counts(): array
    {
        return array_map(fn (array $uses) => count($uses['nodes']) + count($uses['judges']), self::everyModel());
    }

    /**
     * Every model named, by its id: the nodes by flow, version and node, and the flows whose judge names it, each sorted.
     *
     * @return array<string, array{nodes: list<array{flow: string, version: int, node: string}>, judges: list<string>}>
     */
    public static function everyModel(): array
    {
        $flows = Flow::query()->orderBy('id')->get(['id', 'slug', 'cases']);
        $slugs = $flows->pluck('slug', 'id')->all();

        $uses = [];
        $versions = (new Version)->newQuery()->toBase()->select(['id', 'flow_id', 'number', 'graph']);
        foreach ($versions->lazyById(100) as $version) {
            $graph = is_string($version->graph) ? json_decode($version->graph, true) : null;
            foreach (is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $node) {
                $model = is_array($node) ? ($node['config']['model'] ?? null) : null;
                if (! is_string($model) || $model === '' || ! isset($slugs[$version->flow_id])) {
                    continue;
                }
                $uses[$model] ??= ['nodes' => [], 'judges' => []];
                $uses[$model]['nodes'][] = ['flow' => (string) $slugs[$version->flow_id], 'version' => (int) $version->number, 'node' => (string) ($node['id'] ?? '')];
            }
        }

        foreach ($flows as $flow) {
            $model = is_array($flow->cases) ? ($flow->cases['judge']['model'] ?? null) : null;
            if (is_string($model) && $model !== '') {
                $uses[$model] ??= ['nodes' => [], 'judges' => []];
                $uses[$model]['judges'][] = (string) $flow->slug;
            }
        }

        foreach ($uses as &$use) {
            usort($use['nodes'], fn (array $a, array $b) => [$a['flow'], $a['version'], $a['node']] <=> [$b['flow'], $b['version'], $b['node']]);
            sort($use['judges'], SORT_STRING);
        }

        return $uses;
    }
}
