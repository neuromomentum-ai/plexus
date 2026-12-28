<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;

/** The flow `waits`, whose run drafts, waits at `pause` and publishes on a yes or drafts again on a no, and its waits. */
trait WaitingFlow
{
    use QueuedFlow;

    /**
     * The flow `waits` with its one version active and these settings: `start` (trigger.manual) → `draft` → `pause`
     * (a WaitingNode with the config $pause); `pause.yes` → `publish`, `pause.no` → `draft`, and `pause.error` → `publish`
     * where $pause turns that port on. The queue is one that
     * plays later (Testbench's own is `sync`, where a run cannot wait): a test fakes it or works it.
     */
    private function waits(array $settings = [], array $pause = []): Version
    {
        config(['plexus.queue.connection' => 'database']);
        $registry = $this->app->make(Registry::class);
        $registry->node(new WaitingNode);
        $registry->node(new ClosureNode('draft', fn ($config, $context) => new Outcome('out', ['text' => 'Draft.', 'n' => $context->get('input.n')])));
        $registry->node(new ClosureNode('publish', fn ($config, $context) => new Outcome('out', ['text' => 'Published.', 'n' => $context->get('input.n')])));

        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'draft', 'type' => 'draft'],
            ['id' => 'pause', 'type' => 'pause', 'config' => $pause],
            ['id' => 'publish', 'type' => 'publish'],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'draft'],
            ['from' => 'draft', 'port' => 'out', 'to' => 'pause'],
            ['from' => 'pause', 'port' => 'yes', 'to' => 'publish'],
            ['from' => 'pause', 'port' => 'no', 'to' => 'draft'],
            ...(isset($pause['on_failure']) ? [['from' => 'pause', 'port' => 'error', 'to' => 'publish']] : []),
        ]], $registry);

        $this->version = Version::draft(Flow::create(['slug' => 'waits', 'name' => 'Waits']), $graph);
        $this->version->flow->update(['settings' => $settings, 'active_version_id' => $this->version->getKey()]);
        $this->flow = $this->version->flow->fresh();

        return $this->version;
    }

    /** The run's latest wait. */
    private function waitOf(Run $run): Wait
    {
        return Wait::query()->where('run_id', $run->getKey())->orderByDesc('id')->firstOrFail();
    }

    /** Answers the wait as `ada`, now: what an answer writes on the wait's row. */
    private function answeredByHand(Wait $wait, string $answer = 'yes', ?string $note = null): void
    {
        $wait->update(['answer' => $answer, 'note' => $note, 'answered_by' => 'ada', 'answered_at' => now()]);
    }

    /** Takes the wait's run on, now, as the resume job's claim does: the wait's `resumed_at`, the run `running`. */
    private function claimedByHand(Wait $wait): Run
    {
        $wait->update(['resumed_at' => now()]);
        $run = Run::findOrFail($wait->run_id);
        $run->update(['status' => 'running', 'resumed_at' => now()]);

        return $run;
    }
}
