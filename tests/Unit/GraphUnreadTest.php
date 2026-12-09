<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Nodes\ConditionNode;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class GraphUnreadTest extends TestCase
{
    private function registry(): Registry
    {
        $registry = GraphTest::registry();
        $registry->node(new ConditionNode);
        // A host type that says what it reads: its config's `reads` list, or a throw when asked to.
        $registry->node(new class extends Node
        {
            public function type(): string
            {
                return 'host';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function reads(array $config): array
            {
                if (isset($config['throw'])) {
                    throw new \RuntimeException('cannot read');
                }

                return $config['reads'] ?? [];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });
        // A host type that is no Node and so is not asked what it reads, though it has a method of that name.
        $registry->node(new class implements NodeType
        {
            public function type(): string
            {
                return 'bare';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function problems(array $config): array
            {
                return [];
            }

            public function uses(array $config): array
            {
                return [];
            }

            public function trigger(): bool
            {
                return false;
            }

            public function callsModel(): bool
            {
                return false;
            }

            public function bounds(): array
            {
                return [];
            }

            public function reads(array $config): array
            {
                return ['nodes.gone.text'];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });

        return $registry;
    }

    /** A graph of a trigger and the given nodes, as the graph's nodes (the edges do not matter to what is unread). */
    private function graph(array ...$nodes): array
    {
        return ['schema' => 1, 'nodes' => [GraphTest::node('start', 'trigger.manual'), ...$nodes], 'edges' => []];
    }

    private function host(string $id, array ...$reads): array
    {
        return GraphTest::node($id, 'host', ['reads' => $reads === [] ? [] : $reads[0]]);
    }

    public function test_a_reading_of_a_node_that_is_there_is_no_problem()
    {
        $graph = $this->graph($this->host('ask'), $this->host('say', ['nodes.ask.prompt', 'nodes.ask']));

        $this->assertSame([], Graph::unread($graph, $this->registry()));
    }

    public function test_a_reading_of_a_node_that_is_not_there_is_the_readers_problem()
    {
        $graph = $this->graph($this->host('say', ['nodes.ask.prompt.deep']));

        $this->assertSame(
            ['say' => ['reads nodes.ask.prompt.deep, and the graph has no node ask']],
            Graph::unread($graph, $this->registry()),
        );
    }

    public function test_a_path_of_just_the_node_is_read_without_a_rest()
    {
        $graph = $this->graph($this->host('say', ['nodes.ask']));

        $this->assertSame(['say' => ['reads nodes.ask, and the graph has no node ask']], Graph::unread($graph, $this->registry()));
    }

    public function test_each_distinct_path_is_said_once_in_the_order_read()
    {
        $graph = $this->graph($this->host('say', ['nodes.b.x', 'nodes.a.y', 'nodes.b.x', 'nodes.a.z']));

        $this->assertSame(
            ['say' => ['reads nodes.b.x, and the graph has no node b', 'reads nodes.a.y, and the graph has no node a', 'reads nodes.a.z, and the graph has no node a']],
            Graph::unread($graph, $this->registry()),
        );
    }

    public function test_an_input_or_a_last_path_is_never_a_problem()
    {
        $graph = $this->graph($this->host('say', ['input.text', 'last.text', 'input.nodes.gone', 'feedback.x']));

        $this->assertSame([], Graph::unread($graph, $this->registry()));
    }

    /** @return array<string, array{0: string}> */
    public static function notNodes(): array
    {
        return ['nodes alone' => ['nodes'], 'nodes and a dot' => ['nodes.'], 'an empty id' => ['nodes..text'], 'another name' => ['nodesx.a.b'], 'empty' => ['']];
    }

    #[DataProvider('notNodes')]
    public function test_a_path_with_no_node_id_is_not_a_reading_of_a_node(string $path)
    {
        $this->assertSame([], Graph::unread($this->graph($this->host('say', [$path])), $this->registry()));
    }

    public function test_the_node_held_may_be_of_any_type_even_an_unknown_one()
    {
        $graph = $this->graph(GraphTest::node('ask', 'nope'), $this->host('say', ['nodes.ask.text']));

        $this->assertSame([], Graph::unread($graph, $this->registry()));
    }

    public function test_a_node_of_a_digit_id_is_an_integer_key_as_check_answers()
    {
        $unread = Graph::unread($this->graph($this->host('7', ['nodes.2.text'])), $this->registry());

        $this->assertSame([7 => ['reads nodes.2.text, and the graph has no node 2']], $unread);
        $this->assertSame([], Graph::unread($this->graph($this->host('7', ['nodes.1.text', 'nodes.7']), $this->host('1')), $this->registry()));
    }

    public function test_a_condition_and_the_defaults_of_a_built_in_type_are_read()
    {
        $graph = $this->graph(
            GraphTest::node('route', 'condition', ['cases' => [['port' => 'a', 'path' => 'nodes.ask.structured.kind', 'equals' => 'x']]]),
            GraphTest::node('end', 'output', ['text' => 'Hello {{ nodes.writer.text }}']),
            GraphTest::node('plain-end', 'output'),
        );

        $this->assertSame([
            'route' => ['reads nodes.ask.structured.kind, and the graph has no node ask'],
            'end' => ['reads nodes.writer.text, and the graph has no node writer'],
        ], Graph::unread($graph, $this->registry()));
    }

    public function test_a_type_that_is_not_a_node_or_not_registered_is_not_asked()
    {
        $graph = $this->graph(GraphTest::node('a', 'bare'), GraphTest::node('b', 'nope', ['reads' => ['nodes.gone.x']]), GraphTest::node('c', 'trigger.manual'));

        $this->assertSame([], Graph::unread($graph, $this->registry()));
    }

    public function test_a_type_that_throws_when_asked_is_skipped_and_the_others_are_read()
    {
        $graph = $this->graph(GraphTest::node('t', 'host', ['throw' => true]), $this->host('say', ['nodes.gone.x']));

        $this->assertSame(['say' => ['reads nodes.gone.x, and the graph has no node gone']], Graph::unread($graph, $this->registry()));
    }

    public function test_what_a_type_answers_that_is_no_path_is_left_out()
    {
        $graph = $this->graph($this->host('say', ['nodes.gone.x', 5, ['nodes.deep.x'], null]));

        $this->assertSame(['say' => ['reads nodes.gone.x, and the graph has no node gone']], Graph::unread($graph, $this->registry()));
    }

    public function test_the_first_of_two_nodes_with_one_id_is_the_one_that_reads_and_a_node_with_a_bad_id_holds_nothing()
    {
        $graph = $this->graph($this->host('say', ['nodes.z.x']), $this->host('say', ['nodes.b.x']), $this->host('bad id', ['nodes.q.x']));

        $this->assertSame(['say' => ['reads nodes.z.x, and the graph has no node z']], Graph::unread($graph, $this->registry()));
    }

    /** @return array<string, array{0: mixed}> */
    public static function malformed(): array
    {
        return [
            'null' => [null],
            'a string' => ['graph'],
            'a number' => [7],
            'an empty array' => [[]],
            'nodes as a string' => [['nodes' => 'x']],
            'nodes as numbers' => [['nodes' => [1, 2, null, true]]],
            'a node with no id' => [['nodes' => [['type' => 'host', 'config' => ['reads' => ['nodes.a.b']]]]]],
            'an id that is a number' => [['nodes' => [['id' => 5, 'type' => 'host']]]],
            'a type that is an array' => [['nodes' => [['id' => 'a', 'type' => ['host']]]]],
            'a config that is a string' => [['nodes' => [['id' => 'a', 'type' => 'host', 'config' => 'x']]]],
            'a config that is a list' => [['nodes' => [['id' => 'a', 'type' => 'output', 'config' => ['text', 'data']]]]],
            'an output with a text that is an array' => [['nodes' => [['id' => 'a', 'type' => 'output', 'config' => ['text' => ['x'], 'data' => 3]]]]],
            'a condition with cases as a string' => [['nodes' => [['id' => 'a', 'type' => 'condition', 'config' => ['cases' => 'x']]]]],
        ];
    }

    #[DataProvider('malformed')]
    public function test_a_graph_of_any_shape_never_throws(mixed $graph)
    {
        $this->assertSame([], Graph::unread($graph, $this->registry()));
    }

    public function test_a_stale_reading_passes_from_array_and_has_no_problem_in_check()
    {
        $graph = $this->graph($this->host('say', ['nodes.gone.x']), GraphTest::node('end', 'output', ['text' => '{{ nodes.gone.text }}']));
        $graph['edges'] = [GraphTest::edge('start', 'out', 'say'), GraphTest::edge('say', 'out', 'end')];

        $this->assertSame(['nodes' => [], 'graph' => []], Graph::check($graph, $this->registry()));
        $this->assertCount(3, Graph::fromArray($graph, $this->registry())->nodes());
        $this->assertSame(['say', 'end'], array_keys(Graph::unread($graph, $this->registry())));
    }
}
