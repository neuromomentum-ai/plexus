<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;

/** The flow `customer-note`, and the flow `paid-order-thanks`, whose node `note` calls it and leads by each port to an output. */
trait CallingFlow
{
    /**
     * A new version of `customer-note`, made active: `start` ($trigger with $config) and then `write`, which does $does
     * or answers `Dear Ann.`
     */
    private function customerNote(array $config = [], ?Closure $does = null, array $settings = [], string $trigger = 'trigger.manual'): Version
    {
        $this->app->make(Registry::class)->node(new ClosureNode('writes', $does ?? fn () => new Outcome('out', ['text' => 'Dear Ann.'])));

        return $this->activated('customer-note', [
            ['id' => 'start', 'type' => $trigger, 'config' => $config],
            ['id' => 'write', 'type' => 'writes'],
        ], [['from' => 'start', 'port' => 'out', 'to' => 'write']], $settings);
    }

    /**
     * The flow `customer-note`, active: `write` ($writes, or the text `Dear Ann.`), then `ask`, an approval whose yes
     * leads to `send` ($sends, or the text `Sent.`) and whose no leads back to `write`.
     */
    private function asks(?Closure $writes = null, ?Closure $sends = null): void
    {
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('writes', $writes ?? fn () => new Outcome('out', ['text' => 'Dear Ann.'])));
        $registry->node(new ClosureNode('sends', $sends ?? fn () => new Outcome('out', ['text' => 'Sent.'])));

        $this->activated('customer-note', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'write', 'type' => 'writes'],
            ['id' => 'ask', 'type' => 'approval', 'config' => ['question' => 'Send it?', 'show' => '{{ nodes.write.text }}']],
            ['id' => 'send', 'type' => 'sends'],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'write'],
            ['from' => 'write', 'port' => 'out', 'to' => 'ask'],
            ['from' => 'ask', 'port' => 'yes', 'to' => 'send'],
            ['from' => 'ask', 'port' => 'no', 'to' => 'write'],
        ]);
    }

    /**
     * A new version of `paid-order-thanks`, made active: `start` ($trigger), then `look` where $looks says what it does,
     * then `note`, which calls the flow $calls with $input.
     */
    private function thanks(array $input = [], string $calls = 'customer-note', string $trigger = 'trigger.manual', ?Closure $looks = null): Version
    {
        $nodes = [
            ['id' => 'start', 'type' => $trigger],
            ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => $calls] + ($input === [] ? [] : ['input' => $input])],
            ['id' => 'thanked', 'type' => 'output', 'config' => ['text' => '{{ nodes.note.output.text }}']],
            ['id' => 'broke', 'type' => 'output', 'config' => ['text' => 'It failed.']],
            ['id' => 'turned-down', 'type' => 'output', 'config' => ['text' => 'It was refused.']],
        ];
        $edges = [
            ['from' => 'start', 'port' => 'out', 'to' => $looks === null ? 'note' : 'look'],
            ['from' => 'note', 'port' => 'out', 'to' => 'thanked'],
            ['from' => 'note', 'port' => 'failed', 'to' => 'broke'],
            ['from' => 'note', 'port' => 'refused', 'to' => 'turned-down'],
        ];
        if ($looks !== null) {
            $this->app->make(Registry::class)->node(new ClosureNode('looks', $looks));
            $nodes[] = ['id' => 'look', 'type' => 'looks'];
            $edges[] = ['from' => 'look', 'port' => 'out', 'to' => 'note'];
        }

        return $this->activated('paid-order-thanks', $nodes, $edges);
    }

    /** A run of `paid-order-thanks`, whose active version is played with $given. */
    private function thank(array $given = []): Run
    {
        return $this->app->make(Plexus::class)->run('paid-order-thanks', $given);
    }

    /** The run that $run called, as it is stored. */
    private function calledBy(Run $run): Run
    {
        return Run::query()->where('origin_run_id', $run->getKey())->sole();
    }

    /** A new version of the flow $slug, which is made where there is none, active: one that calls a model counts as evaluated. */
    private function activated(string $slug, array $nodes, array $edges, array $settings = []): Version
    {
        $flow = Flow::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
        $flow->update(['settings' => $settings]);
        $version = Version::draft($flow, Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => $edges], $this->app->make(Registry::class)));
        $version->update(['state' => 'passed', 'passed_at' => now(), 'evaluation' => ['evaluation' => 0, 'hash' => $version->hash, 'passed' => true]]);
        $version->activate();

        return $version;
    }

    /** A node type of the host whose versions cannot be read while it $throws. */
    private function throwing(string $type, bool $throws): ClosureNode
    {
        return new class($type, fn () => null, $throws) extends ClosureNode
        {
            public function __construct(string $name, Closure $run, private readonly bool $throws)
            {
                parent::__construct($name, $run);
            }

            public function uses(array $config): array
            {
                return $this->throws ? throw new \RuntimeException('Faded.') : [];
            }
        };
    }
}
