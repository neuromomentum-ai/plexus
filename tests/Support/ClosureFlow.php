<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;

/** A flow whose one node after its trigger does what a test hands in, and the Plexus it is run by. */
trait ClosureFlow
{
    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    /** The flow $slug with its one version active: `start` ($trigger) and then a node that does $does. */
    private function flowThat(string $slug, ?Closure $does = null, array $settings = [], string $trigger = 'trigger.manual'): Flow
    {
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode("does-{$slug}", function () use ($does) {
            if ($does !== null) {
                $does();
            }

            return new Outcome('out', ['text' => 'Done.']);
        }));
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => $trigger],
            ['id' => 'does', 'type' => "does-{$slug}"],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'does']]], $registry);
        $version = Version::draft(Flow::create(['slug' => $slug, 'name' => ucfirst($slug)]), $graph);
        $version->flow->update(['settings' => $settings, 'active_version_id' => $version->getKey()]);

        return $version->flow->fresh();
    }
}
