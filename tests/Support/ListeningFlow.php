<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\Trigger;

/** A flow whose active version listens to the host's record `orders`, its event `order-paid`, a flow's end or a mail. */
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
     * @param  list<array<string, mixed>>  $when  the trigger's conditions; [] writes none
     */
    private function listening(array $on = ['created', 'updated'], array $fields = ['id', 'status', 'total'], ?string $mode = 'on', string $slug = 'follow-up', array $when = [], ?int $coalesce = null): Flow
    {
        $this->makeOrdersTable();
        $this->app->make(Plexus::class)->record('orders', Order::class, $fields);

        return $this->flowAt(['type' => 'trigger.record', 'config' => ['record' => 'orders', 'on' => $on] + self::asked($when, $coalesce)], $mode, $slug);
    }

    /**
     * @param  bool  $subject  whether the event's subject is its order
     * @param  list<array<string, mixed>>  $when  the trigger's conditions; [] writes none
     */
    private function listeningToEvent(?string $mode = 'on', ?string $version = null, bool $subject = false, array $when = [], ?int $coalesce = null): Flow
    {
        $this->makeOrdersTable();
        $this->app->make(Plexus::class)->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => [
            'order' => $event->order->getKey(), 'total' => $event->total,
        ], $version, $subject ? fn (OrderPaid $event) => $event->order->id : null);

        return $this->flowAt(['type' => 'trigger.event', 'config' => ['event' => 'order-paid'] + self::asked($when, $coalesce)], $mode, 'paid');
    }

    /**
     * A flow that listens to the runs of the flow $flow, which it does not make.
     *
     * @param  list<string>  $on
     * @param  list<string>  $fields
     * @param  ?string  $mode  the mode given to the trigger; null for a trigger nobody set
     * @param  list<array<string, mixed>>  $when  the trigger's conditions; [] writes none
     */
    private function listeningToFlow(string $flow = 'first', array $on = ['done'], array $fields = [], ?string $mode = 'on', string $slug = 'after', array $when = []): Flow
    {
        $config = ['flow' => $flow, 'on' => $on] + ($fields === [] ? [] : ['fields' => $fields]) + self::asked($when, null);

        return $this->flowAt(['type' => 'trigger.flow', 'config' => $config], $mode, $slug);
    }

    /**
     * @param  ?string  $mode  the mode given to the trigger; null for a trigger nobody set
     * @param  list<array<string, mixed>>  $when  the trigger's conditions; [] writes none
     */
    private function listeningToMail(?string $mode = 'on', array $when = [], string $slug = 'mailed'): Flow
    {
        $this->app->make(Plexus::class)->mailbox('support');

        return $this->flowAt(['type' => 'trigger.mail', 'config' => ['mailbox' => 'support'] + self::asked($when, null)], $mode, $slug);
    }

    /**
     * Hands a mail over with Plexus::received().
     *
     * @return list<Run>
     */
    private function handOver(string $key = 'm-1', string $subject = 'Invoice 1042 is wrong', string $mailbox = 'support', string $text = 'Hello'): array
    {
        return $this->app->make(Plexus::class)->received($mailbox, from: 'ann@example.com', to: 'support@example.com', subject: $subject, text: $text, key: $key);
    }

    /** The answer holds neither the key a mail's firing is kept under nor anything of its form. */
    private function assertNoHashedKey(string $body): void
    {
        $key = (string) Firing::query()->sole()->subject;
        $this->assertMatchesRegularExpression('/^mail:[0-9a-f]{64}$/', $key);
        $this->assertStringNotContainsString(substr($key, 5), $body);
        $this->assertDoesNotMatchRegularExpression('/mail:[0-9a-f]{64}/', $body);
    }

    /** @return array<string, mixed> the two keys of a trigger's config, each where it is given */
    private static function asked(array $when, ?int $coalesce): array
    {
        return ($when === [] ? [] : ['when' => $when]) + ($coalesce === null ? [] : ['coalesce_seconds' => $coalesce]);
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

    /** The node after each flow's trigger does $does, in the place of keeping what it was given. */
    private function theNodeDoes(Closure $does): void
    {
        $this->app->make(Registry::class)->node(new ClosureNode('keeps', function () use ($does) {
            $does();

            return new Outcome('out', ['text' => 'Done.']);
        }));
    }

    /** One start an hour of each caller. */
    private function oneAnHour(Flow $flow): void
    {
        $flow->update(['settings' => $flow->settings + ['limits' => [['name' => 'each', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]]]);
    }

    /** Gives the mode to the version's trigger as a person would: the history tells of it and trial counts from now. */
    private function giveMode(Version $version, string $mode): void
    {
        Mode::set($version->flow()->first(), Trigger::of($version), $mode);
    }
}
