<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Container\Container;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Nodes\AgentNode;
use NeuroMomentum\Plexus\Nodes\ApprovalNode;
use NeuroMomentum\Plexus\Nodes\ChatTrigger;
use NeuroMomentum\Plexus\Nodes\ClassifyNode;
use NeuroMomentum\Plexus\Nodes\DelayNode;
use NeuroMomentum\Plexus\Nodes\GuardNode;
use NeuroMomentum\Plexus\Nodes\ManualTrigger;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Nodes\OutputNode;
use NeuroMomentum\Plexus\Nodes\ScheduleTrigger;
use NeuroMomentum\Plexus\Nodes\ToolNode;
use NeuroMomentum\Plexus\Nodes\WebhookTrigger;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GraphTest extends TestCase
{
    public static function registry(): Registry
    {
        $registry = new Registry;
        $registry->node(new ManualTrigger);
        $registry->node(new ChatTrigger);
        $registry->node(new OutputNode);
        $registry->node(new class extends Node
        {
            public function type(): string
            {
                return 'loop';
            }

            public function ports(array $config): array
            {
                return ['again', 'out'];
            }

            public function bounds(): array
            {
                return ['again'];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });
        $registry->node(new class extends Node
        {
            public function type(): string
            {
                return 'plain';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });
        $registry->node(new class extends Node
        {
            public function type(): string
            {
                return 'picky';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function problems(array $config): array
            {
                return isset($config['name']) ? [] : ['needs a name'];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });

        return $registry;
    }

    private function graph(array $nodes, array $edges, int $schema = 1): Graph
    {
        return Graph::fromArray(['schema' => $schema, 'nodes' => $nodes, 'edges' => $edges], $this->registry());
    }

    public static function node(string $id, string $type, array $config = []): array
    {
        return ['id' => $id, 'type' => $type, 'config' => $config, 'position' => ['x' => 0, 'y' => 0]];
    }

    public static function edge(string $from, string $port, string $to): array
    {
        return ['from' => $from, 'port' => $port, 'to' => $to];
    }

    public function test_a_trigger_an_output_and_the_edge_between_them_is_a_graph()
    {
        $graph = $this->graph(
            [$this->node('start', 'trigger.manual'), $this->node('end', 'output')],
            [$this->edge('start', 'out', 'end')],
        );

        $this->assertSame('end', $graph->next('start', 'out'));
        $this->assertNull($graph->next('end', 'out'));
        $this->assertSame('start', $graph->trigger()['id']);
        $this->assertSame('output', $graph->node('end')['type']);
        $this->assertCount(2, $graph->nodes());
        $this->assertFalse($graph->callsModel());
    }

    public function test_every_problem_of_a_graph_is_named_at_once()
    {
        try {
            $this->graph(
                [
                    $this->node('start', 'trigger.manual'),
                    $this->node('end', 'output'),
                    $this->node('ghost', 'nope'),
                    $this->node('island', 'plain'),
                ],
                [
                    $this->edge('start', 'out', 'end'),
                    $this->edge('start', 'out', 'island'),
                    $this->edge('end', 'left', 'island'),
                ],
                2,
            );
            $this->fail('The graph should have been refused.');
        } catch (InvalidGraph $e) {
            $problems = $e->problems();
            $this->assertCount(5, $problems);
            $this->assertStringContainsString('schema', $problems[0]);
            $this->assertStringContainsString('ghost', $problems[1]);
            $this->assertStringContainsString('nope', $problems[1]);
            $this->assertStringContainsString('end', $problems[2]);
            $this->assertStringContainsString('left', $problems[2]);
            $this->assertStringContainsString('start', $problems[3]);
            $this->assertStringContainsString('ghost', $problems[4]);
        }
    }

    public function test_a_graph_needs_exactly_one_trigger()
    {
        try {
            $this->graph([$this->node('end', 'output')], []);
            $this->fail('A graph without a trigger should be refused.');
        } catch (InvalidGraph $e) {
            $this->assertStringContainsString('trigger', implode(' ', $e->problems()));
        }

        try {
            $this->graph(
                [$this->node('a', 'trigger.manual'), $this->node('b', 'trigger.chat')],
                [],
            );
            $this->fail('A graph with two triggers should be refused.');
        } catch (InvalidGraph $e) {
            $this->assertStringContainsString('trigger', implode(' ', $e->problems()));
        }
    }

    public function test_a_cycle_needs_a_node_that_bounds_it()
    {
        try {
            $this->graph(
                [$this->node('start', 'trigger.manual'), $this->node('a', 'plain'), $this->node('b', 'plain')],
                [$this->edge('start', 'out', 'a'), $this->edge('a', 'out', 'b'), $this->edge('b', 'out', 'a')],
            );
            $this->fail('An unbounded cycle should be refused.');
        } catch (InvalidGraph $e) {
            $this->assertStringContainsString('cycle', implode(' ', $e->problems()));
        }

        $graph = $this->graph(
            [
                $this->node('start', 'trigger.manual'),
                $this->node('l', 'loop'),
                $this->node('p', 'plain'),
                $this->node('end', 'output'),
            ],
            [
                $this->edge('start', 'out', 'l'),
                $this->edge('l', 'again', 'p'),
                $this->edge('p', 'out', 'l'),
                $this->edge('l', 'out', 'end'),
            ],
        );

        $this->assertSame('p', $graph->next('l', 'again'));
    }

    public function test_a_cycle_closed_through_a_port_that_does_not_bound_is_refused()
    {
        try {
            $this->graph(
                [$this->node('start', 'trigger.manual'), $this->node('l', 'loop'), $this->node('p', 'plain')],
                [$this->edge('start', 'out', 'l'), $this->edge('l', 'out', 'p'), $this->edge('p', 'out', 'l')],
            );
            $this->fail('A cycle that leaves the bounding node by an unbounded port should be refused.');
        } catch (InvalidGraph $e) {
            $this->assertSame(['a cycle passes through no port that bounds it'], $e->problems());
        }
    }

    public function test_a_node_that_does_not_bound_may_not_lead_to_itself()
    {
        try {
            $this->graph(
                [$this->node('start', 'trigger.manual'), $this->node('p', 'plain')],
                [$this->edge('start', 'out', 'p'), $this->edge('p', 'out', 'p')],
            );
            $this->fail('A self-loop of a node that does not bound should be refused.');
        } catch (InvalidGraph $e) {
            $this->assertSame(['a cycle passes through no port that bounds it'], $e->problems());
        }
    }

    public function test_a_node_types_own_problems_are_reported_under_its_id()
    {
        try {
            $this->graph(
                [$this->node('start', 'trigger.manual'), $this->node('fussy', 'picky')],
                [$this->edge('start', 'out', 'fussy')],
            );
            $this->fail('The config should have been refused.');
        } catch (InvalidGraph $e) {
            $this->assertSame(['fussy: needs a name'], $e->problems());
        }
    }

    public function test_a_node_without_an_id_and_a_duplicate_id_are_refused()
    {
        try {
            $this->graph(
                [
                    $this->node('start', 'trigger.manual'),
                    ['type' => 'plain', 'config' => []],
                    $this->node('start', 'plain'),
                ],
                [],
            );
            $this->fail('The graph should have been refused.');
        } catch (InvalidGraph $e) {
            $text = implode(' | ', $e->problems());
            $this->assertStringContainsString('id', $text);
            $this->assertStringContainsString('duplicate', $text);
        }
    }

    public function test_an_edge_to_a_node_that_is_not_there_is_refused()
    {
        try {
            $this->graph(
                [$this->node('start', 'trigger.manual')],
                [$this->edge('start', 'out', 'nowhere')],
            );
            $this->fail('The graph should have been refused.');
        } catch (InvalidGraph $e) {
            $this->assertStringContainsString('nowhere', implode(' ', $e->problems()));
        }
    }

    public function test_to_array_is_the_same_for_the_same_graph_whatever_the_key_order()
    {
        $one = $this->graph(
            [
                ['id' => 'start', 'type' => 'trigger.manual', 'config' => [], 'position' => ['x' => 1, 'y' => 2]],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'hi', 'data' => ['b' => '1', 'a' => '2']]],
            ],
            [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        );
        $two = $this->graph(
            [
                ['position' => ['y' => 2, 'x' => 1], 'config' => [], 'type' => 'trigger.manual', 'id' => 'start'],
                ['config' => ['data' => ['a' => '2', 'b' => '1'], 'text' => 'hi'], 'type' => 'output', 'id' => 'end'],
            ],
            [['to' => 'end', 'port' => 'out', 'from' => 'start']],
        );

        $this->assertSame(json_encode($one->toArray()), json_encode($two->toArray()));
        $this->assertArrayNotHasKey('end', $two->layout());
        $this->assertSame(['config', 'id', 'type'], array_keys($one->toArray()['nodes'][0]));
    }

    public function test_the_behaviour_form_sorts_nodes_and_edges_and_leaves_the_positions_to_the_layout()
    {
        $nodes = [
            ['id' => 'start', 'type' => 'trigger.manual', 'position' => ['x' => 10, 'y' => 20]],
            ['id' => 'pick', 'type' => 'loop'],
            ['id' => 'end', 'type' => 'output', 'position' => ['x' => 30, 'y' => 40]],
        ];
        $edges = [
            $this->edge('start', 'out', 'pick'),
            $this->edge('pick', 'out', 'end'),
            $this->edge('pick', 'again', 'pick'),
        ];

        $graph = $this->graph($nodes, $edges);
        $moved = $this->graph(array_reverse($nodes), array_reverse($edges));

        $this->assertSame(['end', 'pick', 'start'], array_column($graph->toArray()['nodes'], 'id'));
        $this->assertSame(
            [['pick', 'again'], ['pick', 'out'], ['start', 'out']],
            array_map(fn ($edge) => [$edge['from'], $edge['port']], $graph->toArray()['edges']),
        );
        $this->assertSame($graph->toArray(), $moved->toArray());
        $this->assertSame(['end' => ['x' => 30, 'y' => 40], 'start' => ['x' => 10, 'y' => 20]], $graph->layout());
        $this->assertStringNotContainsString('position', json_encode($graph->toArray()));
    }

    public function test_a_layout_holds_only_the_nodes_that_gave_a_position()
    {
        $graph = $this->graph([
            ['id' => 'start', 'type' => 'trigger.manual', 'position' => ['x' => 10, 'y' => 20]],
            ['id' => 'pick', 'type' => 'loop'],
            ['id' => 'end', 'type' => 'output', 'position' => ['x' => 0, 'y' => 0]],
        ], [$this->edge('start', 'out', 'pick'), $this->edge('pick', 'out', 'end'), $this->edge('pick', 'again', 'pick')]);

        $this->assertSame(['end' => ['x' => 0, 'y' => 0], 'start' => ['x' => 10, 'y' => 20]], $graph->layout());
        $this->assertTrue($graph->hasLayout());
    }

    public function test_a_graph_without_positions_has_no_layout()
    {
        $graph = $this->graph([
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'end', 'type' => 'output'],
        ], [$this->edge('start', 'out', 'end')]);

        $this->assertSame([], $graph->layout());
        $this->assertFalse($graph->hasLayout());
    }

    public function test_a_position_that_is_not_two_numbers_is_no_position()
    {
        $layout = fn (mixed $position) => $this->graph([
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'end', 'type' => 'output', 'position' => $position],
        ], [$this->edge('start', 'out', 'end')])->layout();

        foreach (['left', [], ['x' => 1], ['x' => 'a', 'y' => 2], ['x' => true, 'y' => 2], ['x' => '1e999', 'y' => 2], ['x' => [1], 'y' => 2], null] as $position) {
            $this->assertSame([], $layout($position), json_encode($position));
        }
        $this->assertSame(['end' => ['x' => 3, 'y' => 4.5]], $layout(['x' => '3', 'y' => 4.5]));
    }

    // Fails without: Graph::coordinate()
    public function test_a_coordinate_is_a_number_or_a_numeric_string_and_finite()
    {
        $this->assertSame(3, Graph::coordinate(3));
        $this->assertSame(2.5, Graph::coordinate(2.5));
        $this->assertSame(4, Graph::coordinate('4'));
        $this->assertSame(1.5, Graph::coordinate('1.5'));
        foreach ([INF, NAN, '1e999', 'x', null, true, []] as $value) {
            $this->assertNull(Graph::coordinate($value), var_export($value, true));
        }
    }

    public function test_a_graph_that_calls_a_model_says_so()
    {
        $registry = $this->registry();
        $registry->node(new class extends Node
        {
            public function type(): string
            {
                return 'thinker';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function callsModel(): bool
            {
                return true;
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });

        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [$this->node('start', 'trigger.manual'), $this->node('t', 'thinker')],
            'edges' => [$this->edge('start', 'out', 't')],
        ], $registry);

        $this->assertTrue($graph->callsModel());
    }

    public function test_an_edge_whose_values_are_not_strings_is_a_problem_not_a_php_error()
    {
        foreach ([
            ['from' => ['start'], 'port' => 'out', 'to' => 'end'],
            ['from' => 'start', 'port' => 1, 'to' => 'end'],
            ['from' => 'start', 'port' => 'out', 'to' => 1.5],
            ['from' => 'start', 'port' => 'out'],
        ] as $edge) {
            try {
                $this->graph([$this->node('start', 'trigger.manual'), $this->node('end', 'output')], [$edge]);
                $this->fail('The edge should have been refused.');
            } catch (InvalidGraph $e) {
                $this->assertStringContainsString('edge 0', $e->problems()[0]);
                $this->assertStringContainsString('must be a string', $e->problems()[0]);
            }
        }
    }

    public function test_a_config_that_is_not_an_object_is_a_problem()
    {
        $bad = $this->node('end', 'output');
        $bad['config'] = 'text';

        try {
            $this->graph([$this->node('start', 'trigger.manual'), $bad], [$this->edge('start', 'out', 'end')]);
            $this->fail('The config should have been refused.');
        } catch (InvalidGraph $e) {
            $this->assertSame(['end: config must be an object'], $e->problems());
        }
    }

    public function test_a_node_id_that_a_dot_path_cannot_address_is_a_problem()
    {
        try {
            $this->graph([$this->node('start', 'trigger.manual'), $this->node('a.b', 'output')], [$this->edge('start', 'out', 'a.b')]);
            $this->fail('The id should have been refused.');
        } catch (InvalidGraph $e) {
            $this->assertStringContainsString('a.b', $e->problems()[0]);
            $this->assertStringContainsString('id', $e->problems()[0]);
        }
    }

    /** The built-in node types that name other components, over a registry that has them registered. */
    private function namingRegistry(): Registry
    {
        $registry = $this->registry();
        $registry->node(new AgentNode($registry, fn () => throw new \LogicException('not called')));
        $registry->node(new ClassifyNode($registry, fn () => throw new \LogicException('not called')));
        $registry->node(new ToolNode($registry, new Container));
        $registry->node(new GuardNode($registry));
        $registry->tool('search', fn () => null);
        $registry->tool('mail', fn () => null);
        $registry->history('thread', fn () => []);
        $registry->guard('polite', fn (string $text) => $text);

        return $registry;
    }

    // Fails without: the port of a failure after a step's own ports
    public function test_a_step_that_leaves_by_its_failure_has_the_port_last(): void
    {
        $registry = $this->namingRegistry();
        $agent = fn (array $more) => $this->node('a', 'agent', ['instructions' => 'Answer.', 'stops' => ['refused']] + $more);
        $graph = fn (array $more) => [
            'schema' => 1,
            'nodes' => [$this->node('start', 'trigger.manual'), $agent($more), $this->node('end', 'output')],
            'edges' => [$this->edge('start', 'out', 'a'), $this->edge('a', 'out', 'end'), $this->edge('a', 'error', 'end')],
        ];

        $this->assertSame(['out', 'refused', 'error'], Graph::portsRead($registry, $agent(['on_failure' => 'error'])));
        $this->assertSame(['edge a.error -> end: node a has no port error'], Graph::check($graph([]), $registry)['graph']);
    }

    // Fails without: the port of a failure being none of the ports its type bounds
    public function test_a_cycle_that_only_a_failure_closes_is_refused(): void
    {
        $check = Graph::check([
            'schema' => 1,
            'nodes' => [
                $this->node('start', 'trigger.manual'),
                $this->node('p', 'plain'),
                $this->node('a', 'agent', ['instructions' => 'Answer.', 'on_failure' => 'error']),
                $this->node('end', 'output'),
            ],
            'edges' => [$this->edge('start', 'out', 'p'), $this->edge('p', 'out', 'a'), $this->edge('a', 'out', 'end'), $this->edge('a', 'error', 'p')],
        ], $this->namingRegistry());

        $this->assertSame(['a cycle passes through no port that bounds it'], $check['graph']);
    }

    public function test_uses_lists_node_types_and_what_each_config_names()
    {
        $registry = $this->namingRegistry();
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                $this->node('start', 'trigger.manual'),
                $this->node('ask', 'agent', ['instructions' => 'Answer.', 'tools' => ['search', 'mail', 'search']]),
                $this->node('act', 'tool', ['tool' => 'mail']),
                $this->node('check', 'guard', ['use' => 'polite']),
                $this->node('end', 'output'),
            ],
            'edges' => [
                $this->edge('start', 'out', 'ask'),
                $this->edge('ask', 'out', 'act'),
                $this->edge('act', 'out', 'check'),
                $this->edge('check', 'out', 'end'),
            ],
        ], $registry);

        $this->assertSame(
            ['guard:polite', 'history:thread', 'node:agent', 'node:guard', 'node:output', 'node:tool', 'node:trigger.manual', 'tool:mail', 'tool:search'],
            $graph->uses(),
        );

        $agent = $registry->nodeType('agent');
        $this->assertSame([], $agent->uses(['history' => 'none']));
        $this->assertSame(['history:thread'], $agent->uses([]));
        $classify = $registry->nodeType('classify');
        $this->assertSame([], $classify->uses([]));
        $this->assertSame(['history:thread'], $classify->uses(['history' => 'thread']));
        $this->assertSame([], $registry->nodeType('output')->uses(['text' => 'hi']));
    }

    public function test_a_malformed_tools_list_is_a_named_problem_not_a_crash()
    {
        $registry = $this->namingRegistry();
        foreach ([['tools' => 'search'], ['tools' => [['x']]], ['history' => 5]] as $config) {
            try {
                Graph::fromArray([
                    'schema' => 1,
                    'nodes' => [$this->node('start', 'trigger.manual'), $this->node('ask', 'agent', ['instructions' => 'Answer.'] + $config)],
                    'edges' => [$this->edge('start', 'out', 'ask')],
                ], $registry);
                $this->fail('The graph should have been refused: '.json_encode($config));
            } catch (InvalidGraph $e) {
                $this->assertCount(1, $e->problems(), implode(' | ', $e->problems()));
                $this->assertStringStartsWith('ask: ', $e->problems()[0]);
            }

            foreach (['agent', 'classify', 'tool', 'guard'] as $type) {
                $this->assertIsArray($registry->nodeType($type)->uses($config + ['tool' => ['x'], 'use' => 5]));
            }
        }
    }

    public function test_an_edge_may_leave_a_model_node_by_refused_or_cut_only_when_its_stops_list_it()
    {
        $registry = $this->namingRegistry();
        $classes = ['classes' => ['language' => ['labels' => ['en' => 'English.', 'lt' => 'Lithuanian.']]]];
        $graph = fn (string $type, array $config) => Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                $this->node('start', 'trigger.manual'),
                $this->node('ask', $type, $config),
                $this->node('refused', 'output'),
                $this->node('cut', 'output'),
            ],
            'edges' => [
                $this->edge('start', 'out', 'ask'),
                $this->edge('ask', 'refused', 'refused'),
                $this->edge('ask', 'cut', 'cut'),
            ],
        ], $registry);

        foreach (['agent' => ['instructions' => 'Answer.'], 'classify' => $classes] as $type => $config) {
            $this->assertInstanceOf(Graph::class, $graph($type, $config + ['stops' => ['refused', 'cut']]));

            try {
                $graph($type, $config + ['stops' => ['refused']]);
                $this->fail("A {$type} that does not list cut should have no port cut.");
            } catch (InvalidGraph $e) {
                $this->assertSame(['edge ask.cut -> cut: node ask has no port cut'], $e->problems());
            }

            try {
                $graph($type, $config);
                $this->fail("A {$type} with no stops should have neither port.");
            } catch (InvalidGraph $e) {
                $this->assertSame([
                    'edge ask.refused -> refused: node ask has no port refused',
                    'edge ask.cut -> cut: node ask has no port cut',
                ], $e->problems());
            }
        }
    }

    public function test_a_cycle_through_refused_or_cut_is_not_bounded_by_them()
    {
        $registry = $this->namingRegistry();

        foreach (['refused', 'cut'] as $port) {
            try {
                Graph::fromArray([
                    'schema' => 1,
                    'nodes' => [
                        $this->node('start', 'trigger.manual'),
                        $this->node('ask', 'agent', ['instructions' => 'Answer.', 'stops' => ['refused', 'cut']]),
                        $this->node('end', 'output'),
                    ],
                    'edges' => [
                        $this->edge('start', 'out', 'ask'),
                        $this->edge('ask', $port, 'ask'),
                        $this->edge('ask', 'out', 'end'),
                    ],
                ], $registry);
                $this->fail("A cycle through {$port} should have been refused.");
            } catch (InvalidGraph $e) {
                $this->assertSame(['a cycle passes through no port that bounds it'], $e->problems());
            }
        }
    }

    public function test_the_whole_list_of_a_broken_graph_is_pinned_in_its_order()
    {
        $badConfig = self::node('fb', 'plain');
        $badConfig['config'] = 'text';

        try {
            Graph::fromArray([
                'schema' => 2,
                'nodes' => [
                    self::node('start', 'trigger.manual'),
                    self::node('two', 'trigger.chat'),
                    self::node('has space', 'output'),
                    self::node('start', 'plain'),
                    self::node('ghost', 'nope'),
                    self::node('fussy', 'picky'),
                    $badConfig,
                    self::node('lost', 'plain', ['feedback_for' => 'ghost']),
                    ['type' => 'plain'],
                ],
                'edges' => [
                    self::edge('start', 'out', 'fussy'),
                    self::edge('start', 'out', 'nowhere'),
                    self::edge('fussy', 'left', 'start'),
                    ['from' => 'start'],
                ],
            ], self::registry());
            $this->fail('The graph should have been refused.');
        } catch (InvalidGraph $e) {
            $this->assertSame([
                'schema must be 1',
                'node id "has space" may hold only letters, digits, - and _',
                'start: duplicate id',
                'ghost: unknown type "nope"',
                'fussy: needs a name',
                'fb: config must be an object',
                'node 8 has no string id',
                'lost: feedback_for must be the id of an agent node',
                'a graph needs exactly one trigger, found 2',
                'edge 3: port must be a string',
                'edge 3: to must be a string',
                'edge start.out -> nowhere: no node nowhere',
                'edge fussy.left -> start: node fussy has no port left',
                'start.out: more than one edge leaves this port',
                'a cycle passes through no port that bounds it',
            ], $e->problems());
        }
    }

    /** @return array<string, array{array, list<string>}> a broken graph, and the problems fromArray names for it, in order */
    public static function brokenGraphs(): array
    {
        $start = self::node('start', 'trigger.manual');
        $end = self::node('end', 'output');
        $listConfig = self::node('end', 'output');
        $listConfig['config'] = ['a', 'b'];

        return [
            'a node with no id' => [
                ['schema' => 1, 'nodes' => [$start, ['type' => 'plain']], 'edges' => []],
                ['node 1 has no string id'],
            ],
            'an id with a space' => [
                ['schema' => 1, 'nodes' => [$start, self::node('a b', 'plain')], 'edges' => [self::edge('start', 'out', 'end')]],
                ['node id "a b" may hold only letters, digits, - and _', 'edge start.out -> end: no node end'],
            ],
            'a duplicate id' => [
                ['schema' => 1, 'nodes' => [$start, $end, self::node('end', 'plain')], 'edges' => [self::edge('start', 'out', 'end')]],
                ['end: duplicate id'],
            ],
            'a config that is a list' => [
                ['schema' => 1, 'nodes' => [$start, $listConfig], 'edges' => [self::edge('start', 'out', 'end')]],
                ['end: config must be an object'],
            ],
            'an unknown type' => [
                ['schema' => 1, 'nodes' => [$start, self::node('ghost', 'nope')], 'edges' => [self::edge('start', 'out', 'ghost')]],
                ['ghost: unknown type "nope"'],
            ],
            'a type that refuses its config' => [
                ['schema' => 1, 'nodes' => [$start, self::node('fussy', 'picky')], 'edges' => [self::edge('start', 'out', 'fussy')]],
                ['fussy: needs a name'],
            ],
            'an unreachable node' => [
                ['schema' => 1, 'nodes' => [$start, $end, self::node('island', 'plain')], 'edges' => [self::edge('start', 'out', 'end')]],
                ['island: no edge reaches this node from the trigger'],
            ],
            'no trigger' => [
                ['schema' => 1, 'nodes' => [$end], 'edges' => []],
                ['a graph needs exactly one trigger, found 0'],
            ],
            'two triggers' => [
                ['schema' => 1, 'nodes' => [$start, self::node('chat', 'trigger.chat')], 'edges' => []],
                ['a graph needs exactly one trigger, found 2'],
            ],
            'a wrong schema' => [
                ['schema' => 2, 'nodes' => [$start, $end], 'edges' => [self::edge('start', 'out', 'end')]],
                ['schema must be 1'],
            ],
            'an edge to no node' => [
                ['schema' => 1, 'nodes' => [$start], 'edges' => [self::edge('start', 'out', 'nowhere')]],
                ['edge start.out -> nowhere: no node nowhere'],
            ],
            'an edge from a port the node lacks' => [
                ['schema' => 1, 'nodes' => [$start, $end], 'edges' => [self::edge('start', 'out', 'end'), self::edge('end', 'left', 'end')]],
                ['edge end.left -> end: node end has no port left', 'a cycle passes through no port that bounds it'],
            ],
            'an edge that is not made of strings' => [
                ['schema' => 1, 'nodes' => [$start, $end], 'edges' => [self::edge('start', 'out', 'end'), ['from' => 'start', 'port' => 1, 'to' => 'end']]],
                ['edge 1: port must be a string'],
            ],
            'two edges leaving one port' => [
                ['schema' => 1, 'nodes' => [$start, $end, self::node('also', 'output')], 'edges' => [self::edge('start', 'out', 'end'), self::edge('start', 'out', 'also')]],
                ['start.out: more than one edge leaves this port'],
            ],
            'a cycle no port bounds' => [
                ['schema' => 1, 'nodes' => [$start, self::node('a', 'plain'), self::node('b', 'plain')], 'edges' => [self::edge('start', 'out', 'a'), self::edge('a', 'out', 'b'), self::edge('b', 'out', 'a')]],
                ['a cycle passes through no port that bounds it'],
            ],
            'feedback for no agent' => [
                ['schema' => 1, 'nodes' => [$start, self::node('p', 'plain', ['feedback_for' => 'start'])], 'edges' => [self::edge('start', 'out', 'p')]],
                ['p: feedback_for must be the id of an agent node'],
            ],
        ];
    }

    /** @param  list<string>  $expected */
    #[DataProvider('brokenGraphs')]
    public function test_each_broken_graph_is_refused_with_these_problems(array $graph, array $expected)
    {
        try {
            Graph::fromArray($graph, self::registry());
            $this->fail('The graph should have been refused.');
        } catch (InvalidGraph $e) {
            $this->assertSame($expected, $e->problems());
        }
    }

    public static function waiting(): array
    {
        return [
            'an approval' => ['approval', ['question' => 'Publish this?', 'show' => '{{ input.text }}']],
            'a delay' => ['delay', ['for' => '2 hours']],
            'a host\'s own type' => ['pause', []],
        ];
    }

    // Fails without: decision 1, extended to the delay.
    #[DataProvider('waiting')]
    public function test_a_node_that_waits_beside_a_chat_trigger_is_a_problem_of_that_node(string $type, array $config)
    {
        $registry = $this->registry();
        $registry->node(new ApprovalNode);
        $registry->node(new DelayNode);
        $registry->node(new WaitingNode);
        $registry->node(new ScheduleTrigger);
        $registry->node(new WebhookTrigger);
        $make = fn (string $trigger) => [
            'schema' => 1,
            'nodes' => [$this->node('start', $trigger), $this->node('review', $type, $config)],
            'edges' => [$this->edge('start', 'out', 'review')],
        ];

        try {
            Graph::fromArray($make('trigger.chat'), $registry);
            $this->fail('A chat flow held a node that waits.');
        } catch (InvalidGraph $e) {
            $this->assertSame(['review: a flow with a chat trigger may hold no node that waits'], $e->problems());
        }

        foreach (['trigger.manual', 'trigger.schedule', 'trigger.webhook'] as $trigger) {
            $this->assertSame('review', Graph::fromArray($make($trigger), $registry)->node('review')['id']);
        }
    }

    // Fails without: Graph::storedEdges, the edges of a stored graph that have a from, a port and a to
    public function test_the_stored_edges_of_a_graph_are_those_with_three_strings()
    {
        $edge = ['from' => 'a', 'port' => 'out', 'to' => 'b'];
        $bad = ['x', ['from' => 'a', 'port' => 'out'], ['from' => 'a', 'port' => 5, 'to' => 'b']];

        $this->assertSame([], Graph::storedEdges(null));
        $this->assertSame([$edge], Graph::storedEdges(['edges' => ['k' => $edge]]));
        $this->assertSame([], Graph::storedEdges(['edges' => ['k' => $edge]], listed: true));
        $this->assertSame([$edge, $edge], Graph::storedEdges(['edges' => [$edge, ...$bad, ['to' => 'b', 'port' => 'out', 'from' => 'a', 'extra' => 1]]]));
    }

    // Fails without: Graph::storedNodes, the nodes of a stored graph by id, the first of a repeated id winning
    public function test_the_stored_nodes_of_a_graph_are_by_id_with_what_does_not_read_left_empty()
    {
        $nodes = [
            ['id' => 'a', 'type' => 'reply', 'config' => ['text' => 'x'], 'extra' => 1],
            ['id' => 'a', 'type' => 'fail'],
            ['id' => 'b', 'type' => 5, 'config' => ['x']],
            ['id' => 5],
            'x',
        ];

        $this->assertSame([], Graph::storedNodes(null));
        $this->assertSame([], Graph::storedNodes(['nodes' => ['k' => $nodes[0]]]));
        $this->assertSame([
            'a' => ['type' => 'reply', 'config' => ['text' => 'x']],
            'b' => ['type' => '', 'config' => []],
        ], Graph::storedNodes(['nodes' => $nodes]));
    }
}
