<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Answer;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Registry;

/** The flows `kept` and `branching`, whose runs fail where a test says, and the playing of their runs. Needs WaitingFlow. */
trait FailedFlows
{
    /**
     * The flow $slug: `start` and then a node for each entry of $steps, in that order, joined by `out`. A closure
     * says what the node does, null a node that answers; an entry `[closure, config]` also sets the node's config.
     *
     * @param  array<string, Closure|array{?Closure, array}|null>  $steps
     */
    private function flow(array $steps, string $slug = 'kept'): Version
    {
        $registry = $this->app->make(Registry::class);
        $nodes = [['id' => 'start', 'type' => 'trigger.manual']];
        $edges = [];
        $from = 'start';
        foreach ($steps as $id => $step) {
            [$does, $config] = is_array($step) ? $step : [$step, []];
            $registry->node(new ClosureNode("does-{$id}", $does ?? fn () => new Outcome('out', ['text' => $id])));
            $nodes[] = ['id' => $id, 'type' => "does-{$id}", 'config' => $config];
            $edges[] = ['from' => $from, 'port' => 'out', 'to' => $id];
            $from = $id;
        }

        return Version::draft(Flow::create(['slug' => $slug, 'name' => ucfirst($slug)]), Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => $edges], $registry));
    }

    /** A stored run of the version, played as a queued run's job plays it. */
    private function play(Version $version, ?float $deadline = null, bool $budgeted = false): Run
    {
        $interpreter = $this->app->make(Interpreter::class);
        $run = $interpreter->begin($version, ['text' => 'hi']);
        $interpreter->play($run, $deadline, $budgeted);

        return $run;
    }

    private static function fails(string $message = 'no'): Closure
    {
        return fn () => throw new \RuntimeException($message);
    }

    /**
     * The flow `branching`: the nodes of $ids in turn after `start`. A node named in $fail fails and is left by
     * `error` to the next, as it is by `out`. `give_up` is of the type fail and `hold` waits; a hold that leaves by
     * `error` too takes its answer and then fails.
     *
     * @param  list<string>  $ids
     * @param  list<string>  $fail
     */
    private function branching(array $ids, array $fail = [], ?Closure $later = null): Version
    {
        config(['plexus.queue.connection' => 'database']);
        $registry = $this->app->make(Registry::class);
        $registry->node(new class extends WaitingNode
        {
            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                // The settings of a failure are not given to a type, so the question says to refuse.
                if (($config['shown'] ?? null) === 'refuse') {
                    throw new \RuntimeException('refused');
                }

                return parent::resume($config, $context, $answer);
            }
        });
        $nodes = [['id' => 'start', 'type' => 'trigger.manual']];
        $edges = [['from' => 'start', 'port' => 'out', 'to' => $ids[0]]];
        foreach ($ids as $i => $id) {
            $fails = in_array($id, $fail, true);
            $config = $fails ? ['on_failure' => 'error'] : [];
            if ($id === 'give_up') {
                $nodes[] = ['id' => $id, 'type' => 'fail'];

                continue;
            }
            if ($id === 'hold') {
                $nodes[] = ['id' => $id, 'type' => 'pause', 'config' => $config + ($fails ? ['shown' => 'refuse'] : [])];
                $out = ['yes'];
            } else {
                $registry->node(new ClosureNode("does-{$id}", match (true) {
                    $fails => self::fails(),
                    $id === 'notify' && $later !== null => $later,
                    default => fn () => new Outcome('out', ['text' => $id]),
                }));
                $nodes[] = ['id' => $id, 'type' => "does-{$id}", 'config' => $config];
                $out = ['out'];
            }
            foreach ([...$out, ...($fails ? ['error'] : [])] as $port) {
                if (isset($ids[$i + 1])) {
                    $edges[] = ['from' => $id, 'port' => $port, 'to' => $ids[$i + 1]];
                }
            }
        }

        return Version::draft(Flow::create(['slug' => 'branching', 'name' => 'Branching']), Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => $edges], $registry));
    }

    /** Answers the run's wait with a yes and plays it on. */
    private function goOnAnswered(Run $run): void
    {
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait);

        $this->app->make(Interpreter::class)->resume($this->claimedByHand($wait), $wait);
    }

    /** Makes the type `pause` one whose resume() throws after a call that was billed. */
    private function refusesItsAnswer(): void
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $this->app->make(Registry::class)->node(new class extends WaitingNode
        {
            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                throw new AgentFailed('no answer', new Usage('anthropic', 'm1', 100_000));
            }
        });
    }

    /** Answers the run's wait and plays it on as its job does. */
    private function takenOn(Run $run, string $answer = 'yes'): void
    {
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait, $answer);
        $this->app->make(WaitingRuns::class)->resume($wait->getKey(), 270);
    }
}
