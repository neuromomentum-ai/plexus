<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use NeuroMomentum\Plexus\Dashboard\Resources\GraphResource;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\TestCase;

class GraphResourceTest extends TestCase
{
    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    private function of(mixed $stored, ?Registry $registry = null): array
    {
        return GraphResource::of($stored, $registry ?? $this->registry());
    }

    /** @return array<string, mixed> */
    private function node(array $graph, string $id): array
    {
        foreach ($graph['nodes'] as $node) {
            if ($node['id'] === $id) {
                return $node;
            }
        }
        $this->fail("No node {$id}.");
    }

    private function throwing(string $name, string $in): NodeType
    {
        return new class($name, $in) implements NodeType
        {
            public function __construct(private string $name, private string $in) {}

            public function type(): string
            {
                return $this->name;
            }

            public function ports(array $config): array
            {
                return $this->in === 'ports' ? throw new \RuntimeException('no') : ['out'];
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
                return $this->in === 'trigger' ? throw new \RuntimeException('no') : false;
            }

            public function callsModel(): bool
            {
                return $this->in === 'calls' ? throw new \RuntimeException('no') : false;
            }

            public function bounds(): array
            {
                return [];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                throw new \LogicException;
            }
        };
    }

    public function test_a_readable_graph_gives_each_node_its_types_ports_and_flags(): void
    {
        $config = ['route' => 'language', 'classes' => ['language' => ['labels' => ['en' => 'English.', 'lt' => 'Lithuanian.', 'other' => 'Else.']]]];
        $graph = $this->of([
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'classify', 'type' => 'classify', 'config' => $config],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'classify']],
        ]);

        $classify = $this->node($graph, 'classify');
        $type = $this->registry()->nodeType('classify');
        $this->assertTrue($classify['known']);
        $this->assertSame($type->ports($config), $classify['ports']);
        $this->assertContains('en', $classify['ports']);
        $this->assertSame($type->trigger(), $classify['trigger']);
        $this->assertSame($type->callsModel(), $classify['calls_model']);
        $this->assertSame($config, $classify['config']);

        $start = $this->node($graph, 'start');
        $this->assertTrue($start['trigger']);
        $this->assertFalse($start['calls_model']);
        $this->assertEquals((object) [], $start['config'], 'An empty config is an object in JSON.');
        $this->assertSame([['from' => 'start', 'port' => 'out', 'to' => 'classify']], $graph['edges']);
    }

    public function test_a_node_of_an_unregistered_type_has_the_ports_of_its_edges(): void
    {
        $graph = $this->of([
            'nodes' => [['id' => 'x', 'type' => 'host.gone', 'config' => ['a' => 1]], ['id' => 'y', 'type' => 'output']],
            'edges' => [
                ['from' => 'x', 'port' => 'zeta', 'to' => 'y'],
                ['from' => 'x', 'port' => 'alpha', 'to' => 'y'],
                ['from' => 'x', 'port' => 'zeta', 'to' => 'y'],
                ['from' => 'y', 'port' => 'other', 'to' => 'x'],
            ],
        ]);

        $x = $this->node($graph, 'x');
        $this->assertEquals((object) [], $x['states']);
        $this->assertSame(['id' => 'x', 'type' => 'host.gone', 'known' => false, 'trigger' => null, 'calls_model' => null, 'ports' => ['alpha', 'zeta'], 'reads' => [], 'gives' => null, 'config' => ['a' => 1]], array_diff_key($x, ['states' => true]));
        $this->assertSame(['id', 'type', 'known', 'trigger', 'calls_model', 'ports', 'reads', 'gives', 'states', 'config'], array_keys($x));
        $this->assertStringContainsString('"gives":null,"states":{}', json_encode($x), 'No state is an object in JSON.');
    }

    // Fails without: GraphResource::node() taking gives and states from one Pieces answer of the graph it is given
    public function test_a_node_holds_what_it_gives_and_the_state_of_each_path_it_reads(): void
    {
        $answerConfig = ['prompt' => '{{ nodes.gone.text }} {{ input.text }}'];
        $graph = $this->of([
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'answer', 'type' => 'agent', 'config' => $answerConfig],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'answer']],
        ]);

        $answer = $this->node($graph, 'answer');
        $this->assertSame($this->registry()->nodeType('agent')->gives($answerConfig), $answer['gives']);
        $this->assertNotNull($answer['gives']);
        $this->assertEquals((object) ['nodes.gone.text' => 'gone', 'input.text' => 'known'], $answer['states']);
    }

    // Fails without: a node whose id Graph::held() does not keep given gives null and states {} where Pieces answers nothing
    public function test_a_node_whose_id_pieces_does_not_hold_gives_nothing_and_has_no_state(): void
    {
        $node = $this->node($this->of(['nodes' => [['id' => 'a b', 'type' => 'agent']], 'edges' => []]), 'a b');

        $this->assertSame(['input.text'], $node['reads']);
        $this->assertSame([null, '{}'], [$node['gives'], json_encode($node['states'])]);
    }

    // Fails without: a step of a loop answered with its loop's id, a text also where it is all digits, and no other node
    public function test_a_step_of_a_loop_names_its_loop_and_no_other_node_has_the_key(): void
    {
        $edge = fn (string $from, string $port, string $to) => ['from' => $from, 'port' => $port, 'to' => $to];
        $graph = $this->of([
            'nodes' => [['id' => '7', 'type' => 'foreach'], ['id' => 'a', 'type' => 'agent'], ['id' => 'b', 'type' => 'output']],
            'edges' => [$edge('7', 'each', 'a'), $edge('a', 'out', '7'), $edge('7', 'done', 'b')],
        ]);

        $this->assertSame(['a' => '7'], array_column($graph['nodes'], 'loop', 'id'));
    }

    public function test_a_node_holds_what_its_type_reads_from_the_run_with_its_config(): void
    {
        $graph = $this->of([
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'answer', 'type' => 'agent', 'config' => ['prompt' => '{{ nodes.classify.language }}: {{ input.text }} ({{ nodes.classify.language }})']],
                ['id' => 'plain', 'type' => 'agent'],
                ['id' => 'route', 'type' => 'condition', 'config' => ['cases' => [
                    ['port' => 'a', 'path' => 'nodes.answer.text', 'equals' => 'x'],
                    ['port' => 'b', 'path' => 'nodes.gone.text', 'equals' => 'y'],
                ]]],
            ],
            'edges' => [],
        ]);

        $this->assertSame(['nodes.classify.language', 'input.text'], $this->node($graph, 'answer')['reads'], 'Each path once, in the order read.');
        $this->assertSame(['input.text'], $this->node($graph, 'plain')['reads'], 'The default a setting falls back to.');
        $this->assertSame(['nodes.answer.text', 'nodes.gone.text'], $this->node($graph, 'route')['reads'], 'A node the graph lacks is read all the same.');
        $this->assertSame([], $this->node($graph, 'start')['reads']);
    }

    public function test_what_a_hosts_type_reads_in_its_code_is_held_and_what_is_not_a_path_is_left_out(): void
    {
        $registry = new Registry;
        $registry->node(new class extends ClosureNode
        {
            public function __construct()
            {
                parent::__construct('host.ask', fn () => throw new \LogicException);
            }

            public function reads(array $config): array
            {
                return ['nodes.classify.language', 'nodes.state', 5, null, 'nodes.state', ['x'], "nodes.bad\xC3\x28.text"];
            }
        });

        $ask = $this->node($this->of(['nodes' => [['id' => 'ask', 'type' => 'host.ask']], 'edges' => []], $registry), 'ask');

        $this->assertSame(['nodes.classify.language', 'nodes.state'], $ask['reads']);
        $this->assertNotFalse(json_encode($ask), 'A path that is not UTF-8 would make the answer one that cannot be sent.');
        $this->assertEquals((object) [], $ask['config']);
    }

    public function test_a_type_that_throws_or_does_not_say_what_it_reads_has_none_and_is_still_known(): void
    {
        $registry = new Registry;
        $registry->node(new class extends ClosureNode
        {
            public function __construct()
            {
                parent::__construct('host.throws', fn () => throw new \LogicException);
            }

            public function reads(array $config): array
            {
                throw new \RuntimeException('no');
            }
        });
        $registry->node(new class extends ClosureNode
        {
            public function __construct()
            {
                parent::__construct('host.odd', fn () => throw new \LogicException);
            }

            public function reads(array $config): array
            {
                return ['a' => 'nodes.kept.text'];
            }
        });
        // Not a Node: the interface has no reads().
        $registry->node($this->throwing('host.bare', 'nothing'));

        $graph = $this->of(['nodes' => [
            ['id' => 'a', 'type' => 'host.throws'],
            ['id' => 'b', 'type' => 'host.bare'],
            ['id' => 'c', 'type' => 'host.odd'],
        ], 'edges' => []], $registry);

        $this->assertSame([], $this->node($graph, 'a')['reads']);
        $this->assertTrue($this->node($graph, 'a')['known'], 'What it reads is not what makes a type known.');
        $this->assertSame(['out'], $this->node($graph, 'a')['ports']);
        $this->assertSame([], $this->node($graph, 'b')['reads']);
        $this->assertTrue($this->node($graph, 'b')['known']);
        $this->assertSame(['nodes.kept.text'], $this->node($graph, 'c')['reads'], 'The answer is read as a list whatever its keys.');
    }

    public function test_a_type_that_throws_counts_as_not_known_for_that_node(): void
    {
        foreach (['ports', 'trigger', 'calls'] as $where) {
            $registry = new Registry;
            $registry->node($this->throwing('host.odd', $where));
            $graph = $this->of([
                'nodes' => [['id' => 'a', 'type' => 'host.odd'], ['id' => 'b', 'type' => 'host.odd']],
                'edges' => [['from' => 'a', 'port' => 'p', 'to' => 'b']],
            ], $registry);

            $a = $this->node($graph, 'a');
            $this->assertFalse($a['known'], $where);
            $this->assertNull($a['trigger'], $where);
            $this->assertNull($a['calls_model'], $where);
            $this->assertSame(['p'], $a['ports'], $where);
        }
    }

    public function test_nodes_are_sorted_by_id_with_strcmp_and_a_repeated_id_is_skipped(): void
    {
        $graph = $this->of(['nodes' => [
            ['id' => '10', 'type' => 'output'],
            ['id' => '9', 'type' => 'output'],
            ['id' => 'B', 'type' => 'output'],
            ['id' => 'a', 'type' => 'output', 'config' => ['first' => true]],
            ['id' => 'a', 'type' => 'trigger.chat'],
        ], 'edges' => []]);

        $this->assertSame(['10', '9', 'B', 'a'], array_column($graph['nodes'], 'id'));
        $this->assertSame('output', $this->node($graph, 'a')['type']);
    }

    public function test_a_stored_graph_of_an_odd_shape_answers_without_throwing(): void
    {
        $empty = ['nodes' => [], 'edges' => []];
        foreach ([null, 'text', 5, [], ['nodes' => 'x', 'edges' => 'y'], ['nodes' => ['a' => 1], 'edges' => ['b' => 2]], ['nodes' => [['id' => 'a']], 'edges' => null]] as $stored) {
            $graph = $this->of($stored);
            $this->assertTrue(array_is_list($graph['nodes']));
            $this->assertTrue(array_is_list($graph['edges']));
        }
        $this->assertSame($empty, $this->of(null));
        $this->assertSame($empty, $this->of('text'));
        $this->assertSame($empty, $this->of(['nodes' => 'x', 'edges' => 'y']));
        $this->assertSame($empty, $this->of(['nodes' => ['a' => 1], 'edges' => ['b' => 2]]));
    }

    // Fails without: GraphResource leaving a bad entry out of the edges and keeping a repeated one
    public function test_a_bad_edge_is_left_out_and_a_repeated_one_is_given_twice(): void
    {
        $edge = ['from' => 'a', 'port' => 'out', 'to' => 'b'];

        $graph = $this->of(['nodes' => [], 'edges' => [$edge, 'x', ['from' => 'a', 'port' => 'out'], $edge]]);

        $this->assertSame([$edge, $edge], $graph['edges']);
    }

    public function test_a_node_that_is_not_an_array_or_has_no_string_id_is_skipped(): void
    {
        $graph = $this->of(['nodes' => ['x', 5, null, ['type' => 'output'], ['id' => 7, 'type' => 'output'], ['id' => ['a'], 'type' => 'output'], ['id' => 'ok', 'type' => 'output']], 'edges' => []]);

        $this->assertSame(['ok'], array_column($graph['nodes'], 'id'));
    }

    public function test_a_type_that_is_not_a_string_is_empty_and_not_known(): void
    {
        $graph = $this->of(['nodes' => [['id' => 'a', 'type' => 5], ['id' => 'b'], ['id' => 'c', 'type' => ['x']]], 'edges' => []]);

        foreach (['a', 'b', 'c'] as $id) {
            $node = $this->node($graph, $id);
            $this->assertSame('', $node['type']);
            $this->assertFalse($node['known']);
            $this->assertNull($node['trigger']);
            $this->assertSame([], $node['ports']);
        }
    }

    public function test_a_config_that_is_not_an_object_is_empty(): void
    {
        $graph = $this->of(['nodes' => [
            ['id' => 'a', 'type' => 'output', 'config' => 'text'],
            ['id' => 'b', 'type' => 'output', 'config' => [1, 2]],
            ['id' => 'c', 'type' => 'output', 'config' => null],
            ['id' => 'd', 'type' => 'output', 'config' => []],
            ['id' => 'e', 'type' => 'output', 'config' => ['text' => 'hi']],
        ], 'edges' => []]);

        foreach (['a', 'b', 'c', 'd'] as $id) {
            $this->assertEquals((object) [], $this->node($graph, $id)['config'], $id);
        }
        $this->assertSame(['text' => 'hi'], $this->node($graph, 'e')['config']);
    }

    public function test_an_edge_without_three_strings_is_skipped_and_one_to_a_missing_node_is_kept(): void
    {
        $graph = $this->of(['nodes' => [['id' => 'a', 'type' => 'output']], 'edges' => [
            ['from' => 'a', 'port' => 'out', 'to' => 'gone'],
            ['from' => 'a', 'port' => 'out'],
            ['from' => 'a', 'port' => 3, 'to' => 'a'],
            'text',
            ['from' => ['a'], 'port' => 'out', 'to' => 'a'],
            ['from' => 'ghost', 'port' => 'p', 'to' => 'a', 'extra' => 1],
        ]]);

        $this->assertSame([
            ['from' => 'a', 'port' => 'out', 'to' => 'gone'],
            ['from' => 'ghost', 'port' => 'p', 'to' => 'a'],
        ], $graph['edges']);
    }
}
