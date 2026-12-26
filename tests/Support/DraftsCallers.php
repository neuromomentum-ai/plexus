<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;

/** Flows whose versions call other flows and no model, drafted and made active. */
trait DraftsCallers
{
    private function flow(string $slug): Flow
    {
        return Flow::create(['slug' => $slug, 'name' => ucfirst($slug)]);
    }

    /**
     * A version whose trigger leads to an output, by a node for each flow it calls.
     *
     * @param  list<string>  $calls  slugs
     * @param  string  $step  the output's id, which makes another graph of it
     */
    private function draft(Flow $flow, array $calls = [], string $step = 'end'): Version
    {
        $nodes = [['id' => 'start', 'type' => 'trigger.manual']];
        $edges = [];
        $from = 'start';
        foreach ($calls as $index => $slug) {
            $nodes[] = ['id' => "call-{$index}", 'type' => 'subflow', 'config' => ['flow' => $slug]];
            $edges[] = ['from' => $from, 'port' => 'out', 'to' => "call-{$index}"];
            $from = "call-{$index}";
        }
        $nodes[] = ['id' => $step, 'type' => 'output', 'config' => ['text' => 'Done.']];
        $edges[] = ['from' => $from, 'port' => 'out', 'to' => $step];

        return Version::draft($flow, Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => $edges], $this->app->make(Registry::class)));
    }

    /** @param  list<string>  $calls */
    private function active(Flow $flow, array $calls = [], string $step = 'end'): Version
    {
        $version = $this->draft($flow, $calls, $step);
        $version->activate();

        return $version;
    }

    /** The version as one that passed its evaluation and is not active. */
    private function passed(Version $version): Version
    {
        $version->update(['state' => 'passed']);

        return $version;
    }

    /** Three versions of two other flows that call the flow $slug: an active and a passed one of `welcome`, and an active one of `thanks`. */
    private function threeCallers(string $slug): void
    {
        $welcome = $this->flow('welcome');
        $this->active($welcome, [$slug]);
        $this->passed($this->draft($welcome, [$slug], 'other'));
        $this->active($this->flow('thanks'), [$slug]);
    }
}
