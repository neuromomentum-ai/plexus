<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Closure;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\Returns;
use NeuroMomentum\Plexus\Nodes\ConditionNode;
use NeuroMomentum\Plexus\Nodes\FailNode;
use NeuroMomentum\Plexus\Nodes\FlowTrigger;
use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\JudgeNode;
use NeuroMomentum\Plexus\Nodes\ManualTrigger;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Nodes\OutputNode;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReturnsTest extends TestCase
{
    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = new Registry;
        $this->registry->node(new ManualTrigger);
        $this->registry->node(new FlowTrigger);
        $this->registry->node(new OutputNode);
        $this->registry->node(new FailNode);
        $this->registry->node(new ConditionNode);
        $this->registry->node(new ForEachNode);
        $this->registry->node(new JudgeNode(fn () => null));
        $this->registry->node(new ClosureNode('silent', fn () => new Outcome('out')));
        $this->registry->node(self::says('says', fn (array $config) => $config['gives']));
        $this->registry->node(self::says('throws', fn () => throw new \RuntimeException('No.')));
        $this->registry->node(self::says('portless', fn (array $config) => $config['gives'], fn () => throw new \RuntimeException('No.')));
    }

    /** A host's node that gives what the closure answers for its config. */
    private static function says(string $type, Closure $gives, ?Closure $ports = null): Node
    {
        return new class($type, $gives, $ports) extends Node
        {
            public function __construct(private readonly string $name, private readonly Closure $said, private readonly ?Closure $ports) {}

            public function type(): string
            {
                return $this->name;
            }

            public function ports(array $config): array
            {
                return $this->ports === null ? ['out'] : ($this->ports)($config);
            }

            public function gives(array $config): ?array
            {
                return ($this->said)($config);
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        };
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<array{0: string, 1: string, 2: string}>  $edges
     */
    private function returns(array $nodes, array $edges = []): array
    {
        return (new Returns($this->registry))->of([
            'nodes' => $nodes,
            'edges' => array_map(fn (array $edge) => ['from' => $edge[0], 'port' => $edge[1], 'to' => $edge[2]], $edges),
        ]);
    }

    /** A node of the type `says` that gives these rows, each `path => type` or `path => [type]` for a list. */
    private static function node(string $id, array $rows): array
    {
        $gives = [];
        foreach ($rows as $path => $type) {
            $gives[] = is_array($type) ? ['path' => (string) $path, 'type' => $type[0], 'list' => true] : ['path' => (string) $path, 'type' => $type];
        }

        return ['id' => $id, 'type' => 'says', 'config' => ['gives' => $gives]];
    }

    private static function row(string $path, string $type, bool $list = false, ?array $ends = null, ?string $refused = null): array
    {
        return ['path' => $path, 'type' => $type, 'list' => $list, 'ends' => $ends, 'refused' => $refused];
    }

    // Fails without: the type `fail` left out of the endings.
    public function test_a_step_that_ends_the_run_as_failed_gives_nothing_back(): void
    {
        $returns = $this->returns([
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'judge', 'type' => 'judge'],
            ['id' => 'end', 'type' => 'output'],
            ['id' => 'give_up', 'type' => 'fail'],
        ], [['start', 'out', 'judge'], ['judge', 'pass', 'end'], ['judge', 'fail', 'give_up'], ['judge', 'exhausted', 'give_up']]);

        $this->assertSame(['end'], array_column($returns['endings'], 'node'));
    }

    // Fails without: what a loop gives to its own steps alone left out of what its flow returns
    public function test_a_flow_that_ends_at_a_loops_done_returns_its_results_and_no_item(): void
    {
        $returns = $this->returns([
            ['id' => 'each_item', 'type' => 'foreach', 'config' => ['list' => 'input.rows', 'gives' => 'nodes.write.text']],
            ['id' => 'write', 'type' => 'silent'],
        ], [['each_item', 'each', 'write'], ['write', 'out', 'each_item']]);

        $this->assertSame([self::row('results', 'any', list: true), self::row('skipped', 'integer')], $returns['rows']);
    }

    // Fails without: an ending being a node with no port or with a port no edge leaves, in the order of the ids.
    public function test_an_output_node_and_a_node_with_a_port_no_edge_leaves_are_both_endings(): void
    {
        $returns = $this->returns([
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'judge', 'type' => 'judge'],
            ['id' => '7', 'type' => 'output'],
        ], [['start', 'out', 'judge'], ['judge', 'pass', '7'], ['judge', 'fail', '7']]);

        $this->assertSame([
            ['node' => '7', 'type' => 'output', 'says' => true],
            ['node' => 'judge', 'type' => 'judge', 'says' => true],
        ], $returns['endings']);
    }

    // Fails without: a node whose every port an edge leaves being passed by.
    public function test_a_node_whose_every_port_has_an_edge_is_no_ending(): void
    {
        $returns = $this->returns([
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'which', 'type' => 'condition', 'config' => ['cases' => [['port' => 'yes', 'path' => 'input.a', 'exists' => true]]]],
            ['id' => 'out', 'type' => 'output'],
        ], [['start', 'out', 'which'], ['which', 'yes', 'out'], ['which', 'else', 'out']]);

        $this->assertSame(['out'], array_column($returns['endings'], 'node'));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function unasked(): array
    {
        return [
            'a type not registered' => [['type' => 'gone']],
            'one whose ports() throws' => [['type' => 'portless', 'config' => ['gives' => []]]],
        ];
    }

    // Fails without: a node whose ports cannot be asked being passed by where an edge leaves it.
    #[DataProvider('unasked')]
    public function test_a_node_whose_ports_cannot_be_asked_is_no_ending_where_an_edge_leaves_it(array $node): void
    {
        $returns = $this->returns([['id' => 'a'] + $node, self::node('b', [])], [['a', 'out', 'b']]);

        $this->assertSame(['b'], array_column($returns['endings'], 'node'));
    }

    // Fails without: an answer of ports() with no string in it read as no ports, so that the node is an ending.
    public function test_a_node_whose_ports_hold_no_string_is_an_ending(): void
    {
        $this->registry->node(self::says('numbered', fn () => [], fn () => [1, null]));

        $returns = $this->returns([['id' => 'a', 'type' => 'numbered'], self::node('b', [])], [['a', 'out', 'b']]);

        $this->assertSame(['a', 'b'], array_column($returns['endings'], 'node'));
    }

    // Fails without: an edge that lacks a name of its from or to, or its port, leaving no port.
    public function test_a_malformed_edge_is_passed_by(): void
    {
        $returns = (new Returns($this->registry))->of([
            'nodes' => [self::node('a', []), self::node('b', [])],
            'edges' => ['a', ['from' => 'a', 'to' => 'b'], ['from' => 'a', 'port' => 'out'], ['from' => 'a', 'port' => 'out', 'to' => 7], ['from' => ['a'], 'port' => 'out', 'to' => 'b']],
        ]);

        $this->assertSame(['a', 'b'], array_column($returns['endings'], 'node'));
    }

    // Fails without: `ends` naming the endings of a row that only some of them give, and null for one they all give.
    public function test_a_row_every_ending_gives_names_none_and_one_only_some_give_names_them(): void
    {
        $returns = $this->returns([
            self::node('b', ['text' => 'string']),
            self::node('7', ['text' => 'string', '12' => 'integer']),
        ]);

        $this->assertSame([self::row('text', 'string'), self::row('12', 'integer', ends: ['7'])], $returns['rows']);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool}> */
    public static function silent(): array
    {
        $given = ['gives' => [['path' => 'text', 'type' => 'string']]];

        return [
            'a type with no gives()' => [['type' => 'silent'], false],
            'one that throws' => [['type' => 'throws'], false],
            'a type not registered' => [['type' => 'gone'], false],
            'one that answers no rows' => [['type' => 'says', 'config' => ['gives' => [['path' => 'x']]]], false],
            'one whose ports() throws' => [['type' => 'portless', 'config' => $given], true],
        ];
    }

    // Fails without: `says` false where nothing is known of an ending, with the other endings' rows kept and named.
    #[DataProvider('silent')]
    public function test_an_ending_that_does_not_say_is_told_and_the_others_rows_stand(array $node, bool $says): void
    {
        $returns = $this->returns([['id' => 'a'] + $node, self::node('b', ['text' => 'string', 'more' => 'string'])]);

        $this->assertSame(['a', 'b'], array_column($returns['endings'], 'node'));
        $this->assertSame([$says, true], array_column($returns['endings'], 'says'));
        $this->assertSame([
            self::row('text', 'string', ends: $says ? null : ['b']),
            self::row('more', 'string', ends: ['b']),
        ], $returns['rows']);
    }

    // Fails without: two types of one path, or a list and no list, making it `any` and no list.
    public function test_a_path_two_endings_give_with_different_types_is_any(): void
    {
        $returns = $this->returns([
            self::node('a', ['kind' => 'string', 'tags' => ['string']]),
            self::node('b', ['kind' => 'boolean', 'tags' => 'string']),
            self::node('c', ['kind' => 'string', 'tags' => ['string']]),
        ]);

        $this->assertSame([self::row('kind', 'any'), self::row('tags', 'any')], $returns['rows']);
    }

    /** A node of the type `says` whose `items` is a list of groups, with the fields given or none said. */
    private static function listing(string $id, ?array $fields): array
    {
        $row = ['path' => 'items', 'type' => 'group', 'list' => true] + ($fields === null ? [] : ['fields' => $fields]);

        return ['id' => $id, 'type' => 'says', 'config' => ['gives' => [$row]]];
    }

    /** @return array<string, array{0: ?list<array<string, mixed>>, 1: ?list<array<string, mixed>>, 2: bool}> */
    public static function fieldsOfTwoEndings(): array
    {
        $title = [['path' => 'title', 'type' => 'string']];
        $url = [['path' => 'url', 'type' => 'string']];
        $links = fn (array $fields) => [['path' => 'links', 'type' => 'group', 'list' => true, 'fields' => $fields]];

        return [
            'the same fields' => [$title, $title, true],
            'the same fields in another order' => [
                [...$title, ...$links([...$title, ...$url])],
                [...$links([...$url, ...$title]), ...$title],
                true,
            ],
            'a list inside an item whose fields differ' => [$links($title), $links($url), false],
            'fields that differ' => [$title, $url, false],
            'an ending that says none, after one that does' => [$title, null, false],
            'an ending that says none, before one that does' => [null, $title, false],
        ];
    }

    // Fails without: a list's fields kept where every ending that gives it says the same ones, and dropped otherwise.
    #[DataProvider('fieldsOfTwoEndings')]
    public function test_a_list_keeps_its_fields_where_every_ending_says_the_same(?array $first, ?array $second, bool $kept): void
    {
        $row = $this->returns([self::listing('a', $first), self::listing('b', $second)])['rows'][0];

        $this->assertSame($kept ? $first : null, $row['fields'] ?? null);
    }

    // Fails without: a group's fields standing directly under it, a later ending's among them, and none under a list.
    public function test_a_group_and_its_fields_are_rows_and_what_stands_under_a_list_is_not(): void
    {
        $returns = $this->returns([
            self::node('a', ['order' => 'group', 'order.id' => 'integer', 'items' => ['group'], 'items.name' => 'string', 'text' => 'string']),
            self::node('b', ['order' => 'group', 'order.total' => 'number', 'text' => 'string']),
        ]);

        $this->assertSame([
            self::row('order', 'group'),
            self::row('order.id', 'integer', ends: ['a']),
            self::row('order.total', 'number', ends: ['b']),
            self::row('items', 'group', true, ['a']),
            self::row('text', 'string'),
        ], $returns['rows']);
    }

    // Fails without: `refused` saying that a trigger's path grammar or its length would refuse a tick.
    public function test_a_path_the_trigger_cannot_name_says_why(): void
    {
        $long = str_repeat('a', 191);
        $most = str_repeat('a', 190);
        $returns = $this->returns([self::node('a', ['order total' => 'string', $long => 'string', $most => 'string'])]);

        $this->assertSame(['name', 'length', null], array_column($returns['rows'], 'refused'));
    }

    // Fails without: a dot in a name under a group being refused, where the run reads it as one level more.
    public function test_a_dotted_name_inside_a_group_is_refused_and_one_at_the_top_is_not(): void
    {
        $returns = $this->returns([self::node('a', [
            'structured' => 'group', 'structured.order.id' => 'group', 'structured.order.id.sku' => 'string',
            'order.id' => 'integer', 'note' => 'string', 'note.id' => 'string', 'any' => 'any', 'any.id' => 'string',
        ])]);

        $this->assertSame([
            'structured' => null, 'structured.order.id' => 'name', 'structured.order.id.sku' => 'name',
            'order.id' => null, 'note' => null, 'note.id' => 'name', 'any' => null, 'any.id' => null,
        ], array_column($returns['rows'], 'refused', 'path'));
    }

    // Fails without: a row one ending gives soundly staying open to a tick, whatever another ending says of it.
    public function test_a_row_one_ending_gives_soundly_is_not_refused(): void
    {
        $returns = $this->returns([
            self::node('a', ['order' => 'string', 'order.id' => 'string']),
            self::node('b', ['order' => 'group', 'order.id' => 'string']),
        ]);

        $this->assertSame([null, null], array_column($returns['rows'], 'refused'));
    }

    // Fails without: `ended_at` and `route` of a run, and what stands under them, being no rows.
    public function test_the_runs_own_keys_are_no_rows(): void
    {
        $returns = $this->returns([self::node('a', ['ended_at' => 'string', 'route' => 'group', 'route.node' => 'string', 'routed' => 'string'])]);

        $this->assertSame(['routed'], array_column($returns['rows'], 'path'));
    }

    // Fails without: a flow trigger that is an ending giving the groups between `fields` and a named path, each once
    public function test_a_path_under_a_flow_triggers_group_can_be_named_by_the_next_trigger(): void
    {
        $returns = $this->returns([['id' => 'start', 'type' => 'trigger.flow', 'config' => [
            'flow' => 'orders', 'on' => ['done'], 'fields' => ['order.id', 'order.buyer.name', 'note.text', 'note'],
        ]]]);

        $this->assertSame([
            self::row('fields.order', 'group'), self::row('fields.order.id', 'any'),
            self::row('fields.order.buyer', 'group'), self::row('fields.order.buyer.name', 'any'),
            self::row('fields.note', 'any'), self::row('fields.note.text', 'any'),
        ], array_slice($returns['rows'], 5));
    }
}
