<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;

/** The flow `looping`, whose loop `each_item` goes over the run's stories, and the playing of its runs. */
trait LoopingFlow
{
    /**
     * `start`, then `each_item` through $steps and back, and after it $after. A step is what it does (null: it answers)
     * or `[what it does or its type, config, the port that leads on or null]`. The text of the last of $steps is
     * collected; $edges are more edges, each as `from.port to`.
     *
     * @param  array<string, Closure|array{0: Closure|string|null, 1?: array, 2?: ?string}|null>  $steps
     * @param  array<string, Closure|array{0: Closure|string|null, 1?: array, 2?: ?string}|null>  $after
     * @param  list<string>  $edges
     */
    private function looping(array $steps, array $loop = [], array $after = [], array $edges = []): Version
    {
        $registry = $this->app->make(Registry::class);
        $loop += ['list' => 'input.stories', 'gives' => 'nodes.'.array_key_last($steps).'.text'];
        $nodes = [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'each_item', 'type' => 'foreach', 'config' => $loop],
        ];
        $edges[] = 'start.out each_item';
        foreach (['each' => [...$steps, 'each_item' => 'back'], 'done' => $after] as $port => $way) {
            $from = "each_item.{$port}";
            foreach ($way as $id => $step) {
                if ($from !== null) {
                    $edges[] = "{$from} {$id}";
                }
                if ($step === 'back') {
                    continue;
                }
                [$does, $config, $on] = (is_array($step) ? $step : [$step]) + [null, [], 'out'];
                if (! is_string($does)) {
                    $registry->node(new ClosureNode("does-{$id}", $does ?? self::tells(...)));
                }
                $nodes[] = ['id' => $id, 'type' => is_string($does) ? $does : "does-{$id}", 'config' => $config];
                $from = $on === null ? null : "{$id}.{$on}";
            }
        }
        $read = array_map(function (string $edge): array {
            [$from, $port, $to] = explode(' ', str_replace('.', ' ', $edge));

            return ['from' => $from, 'port' => $port, 'to' => $to];
        }, $edges);

        return Version::draft(
            Flow::create(['slug' => 'looping', 'name' => 'Looping']),
            Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => $read], $registry),
        );
    }

    /** What a step does that gives the title of the item in hand. */
    private static function tells(array $config, RunContext $context): Outcome
    {
        return new Outcome('out', ['text' => $context->get('nodes.each_item.item.title')]);
    }

    /** What a step does that fails at the item number $item, $times times, and else gives the item's title. */
    private static function failsAt(int $item, int $times = PHP_INT_MAX): Closure
    {
        return function (array $config, RunContext $context) use ($item, &$times): Outcome {
            if ($context->get('nodes.each_item.number') === $item && $times-- > 0) {
                throw new \RuntimeException('no');
            }

            return self::tells($config, $context);
        };
    }

    /** @return list<string> the titles of the stories numbered from 1 to $count, without those numbered $without */
    private static function titles(int $count, int ...$without): array
    {
        return array_map(fn (int $n) => "Story {$n}", array_values(array_diff(range(1, $count), $without)));
    }

    /** @return list<array{title: string}> */
    private static function stories(int $count): array
    {
        return array_map(fn (string $title) => ['title' => $title], self::titles($count));
    }

    /** A run of the version over $stories stories, played as a queued run's job plays it. */
    private function over(int $stories, Version $version, bool $budgeted = false, ?float $deadline = null): Run
    {
        $interpreter = $this->app->make(Interpreter::class);
        $run = $interpreter->begin($version, ['stories' => self::stories($stories)]);
        $interpreter->play($run, $deadline, $budgeted);

        return $run->fresh();
    }

    /** What the loop put out at its last visit. */
    private function gave(Run $run): array
    {
        return $run->steps()->where('node_id', 'each_item')->get()->last()->output;
    }
}
