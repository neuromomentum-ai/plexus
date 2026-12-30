<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Nodes\AgentNode;
use NeuroMomentum\Plexus\Nodes\DelayNode;
use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

class GraphCheckTest extends TestCase
{
    private function sound(): array
    {
        return [
            'schema' => 1,
            'nodes' => [GraphTest::node('start', 'trigger.manual'), GraphTest::node('end', 'output')],
            'edges' => [GraphTest::edge('start', 'out', 'end')],
        ];
    }

    public function test_a_sound_graph_has_no_problems()
    {
        $this->assertSame(['nodes' => [], 'graph' => []], Graph::check($this->sound(), GraphTest::registry()));
    }

    public function test_a_nodes_problems_are_under_its_id_without_the_prefix()
    {
        $graph = $this->sound();
        $graph['nodes'][] = GraphTest::node('fussy', 'picky');
        $graph['edges'][] = GraphTest::edge('end', 'out', 'fussy');
        $graph['nodes'][] = GraphTest::node('ghost', 'nope');

        $this->assertSame([
            'nodes' => [
                'fussy' => ['needs a name'],
                'ghost' => ['unknown type "nope"', 'no edge reaches this node from the trigger'],
            ],
            'graph' => [
                'edge end.out -> fussy: node end has no port out',
            ],
        ], Graph::check($graph, GraphTest::registry()));
    }

    public function test_the_graphs_own_problems_are_apart()
    {
        $graph = [
            'schema' => 1,
            'nodes' => [GraphTest::node('a', 'plain'), GraphTest::node('b', 'plain'), GraphTest::node('c', 'output')],
            'edges' => [
                GraphTest::edge('a', 'out', 'b'),
                GraphTest::edge('a', 'out', 'c'),
                GraphTest::edge('b', 'out', 'a'),
                GraphTest::edge('c', 'out', 'nowhere'),
            ],
        ];

        $this->assertSame([
            'nodes' => [],
            'graph' => [
                'a graph needs exactly one trigger, found 0',
                'edge c.out -> nowhere: no node nowhere',
                'edge c.out -> nowhere: node c has no port out',
                'a.out: more than one edge leaves this port',
                'a cycle passes through no port that bounds it',
            ],
        ], Graph::check($graph, GraphTest::registry()));
    }

    /** @param  list<string>  $expected  what fromArray names, which check must name again, grouped */
    #[DataProviderExternal(GraphTest::class, 'brokenGraphs')]
    public function test_it_agrees_with_from_array(array $graph, array $expected)
    {
        $registry = GraphTest::registry();
        $check = Graph::check($graph, $registry);

        $merged = $check['graph'];
        foreach ($check['nodes'] as $id => $problems) {
            $this->assertNotSame([], $problems);
            foreach ($problems as $problem) {
                $merged[] = "{$id}: {$problem}";
            }
        }

        $a = $expected;
        $b = $merged;
        sort($a);
        sort($b);
        $this->assertSame($a, $b);

        // Within the graph's list, and within each node's, the order is the one fromArray found them in.
        $this->assertSame($check['graph'], array_values(array_intersect($expected, $check['graph'])));
        foreach ($check['nodes'] as $id => $problems) {
            $prefixed = array_map(fn ($p) => "{$id}: {$p}", $problems);
            $this->assertSame($prefixed, array_values(array_intersect($expected, $prefixed)));
        }

        try {
            Graph::fromArray($graph, $registry);
            $this->fail('The graph should have been refused.');
        } catch (InvalidGraph $e) {
            $this->assertSame($expected, $e->problems());
        }
    }

    public function test_a_numeric_id_is_a_node_all_the_same()
    {
        $graph = $this->sound();
        $graph['nodes'][] = GraphTest::node('7', 'picky');
        $graph['edges'][] = GraphTest::edge('start', 'out', '7');

        $check = Graph::check($graph, GraphTest::registry());

        $this->assertSame(['needs a name'], $check['nodes'][7]);
    }

    /** @return array<string, array{mixed}> */
    public static function strange(): array
    {
        $node = fn (mixed $id, mixed $type, mixed $config) => ['id' => $id, 'type' => $type, 'config' => $config];

        return [
            'null' => [null],
            'a string' => ['graph'],
            'a number' => [7],
            'nothing' => [[]],
            'nodes a string' => [['nodes' => 'x']],
            'schema and nodes of strange types' => [['schema' => [1], 'nodes' => 5, 'edges' => 'y']],
            'a node that is a string' => [['schema' => 1, 'nodes' => ['start']]],
            'a node that is null' => [['schema' => 1, 'nodes' => [null, 3, [1, 2]]]],
            'an id that is a list' => [['schema' => 1, 'nodes' => [$node(['a'], 'output', [])]]],
            'an id that is a number' => [['schema' => 1, 'nodes' => [$node(7, 'output', [])]]],
            'a type that is a list' => [['schema' => 1, 'nodes' => [$node('a', ['output'], [])]]],
            'a config that is a list' => [['schema' => 1, 'nodes' => [$node('a', 'output', ['x', 'y'])]]],
            'a config that is a string' => [['schema' => 1, 'nodes' => [$node('a', 'plain', 'text')]]],
            'a config of strange values' => [['schema' => 1, 'nodes' => [
                $node('a', 'picky', ['name' => ['x'], 'stops' => 'x', 'tools' => 5, 'knowledge' => 'k', 'feedback_for' => ['a']]),
                $node('b', 'loop', ['cases' => 'x', 'labels' => 4, 'model' => []]),
            ], 'edges' => [['from' => 'a', 'port' => 'out', 'to' => 'b']]]],
            'an edge that is a number' => [['schema' => 1, 'nodes' => [], 'edges' => [3, null, 'x', ['from' => ['a']]]]],
            'a position that is a string' => [['schema' => 1, 'nodes' => [['id' => 'a', 'type' => 'output', 'position' => 'x']]]],
            'edges by string keys' => [['schema' => 1, 'nodes' => [], 'edges' => ['k' => ['from' => 'a']]]],
        ];
    }

    #[DataProvider('strange')]
    public function test_it_never_throws(mixed $graph)
    {
        $check = Graph::check($graph, GraphTest::registry());

        $this->assertSame(['nodes', 'graph'], array_keys($check));
        $this->assertNotSame(['nodes' => [], 'graph' => []], $check);
        foreach ($check['nodes'] as $problems) {
            $this->assertNotSame([], $problems);
            $this->assertContainsOnly('string', $problems);
        }
        $this->assertContainsOnly('string', $check['graph']);
    }

    /** @return array<string, array{string}> */
    public static function throwing(): array
    {
        return [
            'ports' => ['ports'],
            'problems' => ['problems'],
            'uses' => ['uses'],
            'trigger' => ['trigger'],
            'callsModel' => ['callsModel'],
            'bounds' => ['bounds'],
        ];
    }

    #[DataProvider('throwing')]
    public function test_a_type_that_throws_on_a_config_is_that_nodes_problem(string $method)
    {
        $registry = GraphTest::registry();
        $registry->node(new class($method) extends Node
        {
            public function __construct(private readonly string $method) {}

            public function type(): string
            {
                return 'brittle';
            }

            private function hurt(string $method): void
            {
                if ($this->method === $method) {
                    throw new \RuntimeException("{$method} broke");
                }
            }

            public function ports(array $config): array
            {
                $this->hurt('ports');

                return ['out'];
            }

            public function problems(array $config): array
            {
                $this->hurt('problems');

                return [];
            }

            public function uses(array $config): array
            {
                $this->hurt('uses');

                return [];
            }

            public function trigger(): bool
            {
                $this->hurt('trigger');

                return false;
            }

            public function callsModel(): bool
            {
                $this->hurt('callsModel');

                return false;
            }

            public function bounds(): array
            {
                $this->hurt('bounds');

                return [];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });

        $graph = $this->sound();
        $graph['nodes'][] = GraphTest::node('weak', 'brittle', ['odd' => true]);
        $graph['edges'][] = GraphTest::edge('start', 'out', 'weak');
        $graph['edges'][] = GraphTest::edge('weak', 'out', 'end');

        $check = Graph::check($graph, $registry);

        // Two edges leave start.out here, which is the graph's own problem and not the point.
        // The throwable's message (which may hold a file path) is not in the sentence: only its short class name.
        $this->assertSame(['the node type could not read this config (RuntimeException)'], $check['nodes']['weak']);

        // fromArray is not made gentler: a type that throws still throws out of it.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("{$method} broke");
        Graph::fromArray($graph, $registry);
    }

    /** The problems of a graph whose loop is followed by a step at each port, each of which leads as given. */
    private function looped(string $fromBody, string $fromAfter): array
    {
        $registry = GraphTest::registry();
        $registry->node(new ForEachNode);

        return Graph::check([
            'schema' => 1,
            'nodes' => [
                GraphTest::node('start', 'trigger.manual'),
                GraphTest::node('each_item', ForEachNode::TYPE, ['list' => 'input.rows']),
                GraphTest::node('body', 'plain'),
                GraphTest::node('after', 'plain'),
                GraphTest::node('end', 'output'),
            ],
            'edges' => [
                GraphTest::edge('start', 'out', 'each_item'),
                GraphTest::edge('each_item', ForEachNode::EACH, 'body'),
                GraphTest::edge('body', 'out', $fromBody),
                GraphTest::edge('each_item', ForEachNode::DONE, 'after'),
                GraphTest::edge('after', 'out', $fromAfter),
            ],
        ], $registry);
    }

    // Fails without: the port each of a loop bounding the cycle its steps make
    public function test_the_steps_of_a_loop_may_come_back_to_it(): void
    {
        $this->assertSame(['nodes' => [], 'graph' => []], $this->looped('each_item', 'end'));
    }

    // Fails without: `done` left out of the ports that bound a cycle, as a way back from it starts the loop anew
    public function test_a_way_back_from_done_is_a_cycle_without_a_bound(): void
    {
        $this->assertContains('a cycle passes through no port that bounds it', $this->looped('end', 'each_item')['graph']);
    }

    // Fails without: decision 1, named under the node and not under the graph.
    public function test_check_names_a_waiting_node_beside_a_chat_trigger_under_the_node()
    {
        $registry = GraphTest::registry();
        $registry->node(new DelayNode);
        $graph = [
            'schema' => 1,
            'nodes' => [GraphTest::node('start', 'trigger.chat'), GraphTest::node('review', 'delay', ['for' => '2 hours'])],
            'edges' => [GraphTest::edge('start', 'out', 'review')],
        ];

        $found = Graph::check($graph, $registry);

        $this->assertSame(['a flow with a chat trigger may hold no node that waits'], $found['nodes']['review']);
        $this->assertSame([], $found['graph']);
    }

    /** The built graph with an agent `a` between its trigger and its output, its failure's port wired where `$wired`. */
    private function failing(array $config, bool $wired = true): array
    {
        $graph = $this->sound();
        $graph['nodes'][] = GraphTest::node('a', 'agent', ['instructions' => 'Answer.'] + $config);
        $graph['edges'] = [GraphTest::edge('start', 'out', 'a'), GraphTest::edge('a', 'out', 'end')];
        if ($wired) {
            $graph['edges'][] = GraphTest::edge('a', 'error', 'end');
        }

        return $graph;
    }

    private function withAgent(): Registry
    {
        $registry = GraphTest::registry();
        $registry->node(new AgentNode($registry, fn () => throw new \LogicException('not called')));
        $registry->history('thread', fn () => []);

        return $registry;
    }

    // Fails without: FailureSettings::problems() naming a port that is on and unwired
    public function test_a_port_that_is_on_and_leads_nowhere_is_a_problem(): void
    {
        $registry = $this->withAgent();
        $unwired = $this->failing(['on_failure' => 'error'], false);

        $this->assertSame(['a' => ['the port error is on and leads nowhere']], Graph::check($unwired, $registry)['nodes']);
        $this->assertSame(['nodes' => [], 'graph' => []], Graph::check($this->failing(['on_failure' => 'error']), $registry));
        $this->expectExceptionObject(new InvalidGraph(['a: the port error is on and leads nowhere']));
        Graph::fromArray($unwired, $registry);
    }

    // Fails without: FailureSettings::problems() reading the values of the two keys
    public function test_values_of_the_two_keys_that_do_not_fit_are_problems(): void
    {
        $registry = $this->withAgent();
        $problems = fn (array $config) => Graph::check($this->failing($config, false), $registry)['nodes']['a'] ?? [];

        foreach ([0, 4, '2', true] as $tries) {
            $this->assertSame(['try_again must be 1, 2 or 3'], $problems(['try_again' => $tries]), var_export($tries, true));
        }
        foreach (['end', true] as $then) {
            $this->assertSame(['on_failure must be error'], $problems(['on_failure' => $then]), var_export($then, true));
        }
        // A type that does not show a key ignores it.
        $graph = $this->sound();
        $graph['nodes'][1]['config'] = ['try_again' => 9, 'on_failure' => 'end'];
        $this->assertSame(['nodes' => [], 'graph' => []], Graph::check($graph, $registry));
    }

    // Fails without: FailureSettings::problems() looking for a port error among the type's own
    public function test_a_type_that_has_a_port_error_cannot_have_the_failures_port(): void
    {
        $registry = $this->withAgent();
        $registry->node(new class extends Node
        {
            public function type(): string
            {
                return 'own';
            }

            public function ports(array $config): array
            {
                return ['out', 'error'];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });
        $graph = $this->failing([]);
        $graph['nodes'][2] = GraphTest::node('a', 'own', ['on_failure' => 'error']);

        $this->assertSame(['a' => ['this step already has a port error of its own, so a failure cannot leave by it']], Graph::check($graph, $registry)['nodes']);
        $this->assertSame(['out', 'error'], Graph::portsRead($registry, $graph['nodes'][2]));
    }
}
