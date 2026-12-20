<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;

/** A flow's new version whose trigger names the fields its input holds. */
trait TakesInput
{
    /** A new version of $flow's active one, made active, whose trigger holds $fields as its input. */
    private function withInput(Flow $flow, array $fields): Version
    {
        $active = $flow->fresh()->activeVersion;
        $graph = self::triggerConfigured($active->graph, fn (array $config) => ['input' => $fields] + $config);
        $version = Version::draft($flow, Graph::fromArray($graph, $this->app->make(Registry::class)), $active->knowledge ?? [], skills: $active->skills ?? []);
        $flow->update(['active_version_id' => $version->getKey()]);

        return $version;
    }

    /** Writes $config as the stored config of the version's trigger, by query: no save would write it. */
    private function storeTriggerConfig(Version $version, array $config): void
    {
        $graph = self::triggerConfigured($version->graph, fn () => $config);
        Version::query()->whereKey($version->getKey())->update(['graph' => json_encode($graph)]);
    }

    /** The graph with its trigger's config made by $config from the one it holds. */
    private static function triggerConfigured(array $graph, \Closure $config): array
    {
        foreach ($graph['nodes'] as $index => $node) {
            if (str_starts_with($node['type'], 'trigger.')) {
                $graph['nodes'][$index]['config'] = $config($node['config'] ?? []);
            }
        }

        return $graph;
    }
}
