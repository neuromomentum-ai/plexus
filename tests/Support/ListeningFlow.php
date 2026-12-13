<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\Trigger;

/** A flow whose active version listens to the host's record `orders` or to its event `order-paid`. */
trait ListeningFlow
{
    use OrdersTable;
    use QueuedFlow;

    /** @var list<mixed> what the node after the trigger was given, in the order the runs reached it */
    private array $given = [];

    /**
     * @param  list<string>  $on
     * @param  list<string>  $fields
     * @param  ?string  $mode  the mode given to the trigger; null for a trigger nobody set
     */
    private function listening(array $on = ['created', 'updated'], array $fields = ['id', 'status', 'total'], ?string $mode = 'on', string $slug = 'follow-up'): Flow
    {
        $this->makeOrdersTable();
        $this->app->make(Plexus::class)->record('orders', Order::class, $fields);

        return $this->flowAt(['type' => 'trigger.record', 'config' => ['record' => 'orders', 'on' => $on]], $mode, $slug);
    }

    private function listeningToEvent(?string $mode = 'on', ?string $version = null): Flow
    {
        $this->makeOrdersTable();
        $this->app->make(Plexus::class)->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => [
            'order' => $event->order->getKey(), 'total' => $event->total,
        ], $version);

        return $this->flowAt(['type' => 'trigger.event', 'config' => ['event' => 'order-paid']], $mode, 'paid');
    }

    /** A new flow of $trigger and a node that keeps what it was given, its one version active. */
    private function flowAt(array $trigger, ?string $mode, string $slug): Flow
    {
        config(['plexus.queue.connection' => 'database']);
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('keeps', function (array $config, RunContext $context) {
            $this->given[] = $context->get('input');

            return new Outcome('out', ['text' => 'Kept.']);
        }));
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start'] + $trigger,
            ['id' => 'keep', 'type' => 'keeps'],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'keep']]], $registry);
        $this->version = Version::draft(Flow::create(['slug' => $slug, 'name' => ucfirst($slug)]), $graph);
        $this->version->activate();
        if ($mode !== null) {
            $this->giveMode($this->version, $mode);
        }

        return $this->flow = $this->version->flow()->first();
    }

    /** Gives the mode to the version's trigger as a person would: the history tells of it and trial counts from now. */
    private function giveMode(Version $version, string $mode): void
    {
        Mode::set($version->flow()->first(), Trigger::of($version), $mode);
    }
}
