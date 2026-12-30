<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\Pieces;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Nodes\TransformNode;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tests\Unit\GraphTest;
use NeuroMomentum\Plexus\ToolDescriptions;
use PHPUnit\Framework\Attributes\DataProvider;

class PiecesTest extends TestCase
{
    private const AGENT = ['model' => 'm', 'instructions' => 'Sort it.'];

    /** A structured answer of a group `en`, which holds a group of its own, and a list of groups `links`. */
    private const GROUPED = ['type' => 'object', 'properties' => [
        'en' => ['type' => 'object', 'properties' => [
            'title' => ['type' => 'string'],
            'source' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]],
        ]],
        'links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['url' => ['type' => 'string']]]],
    ]];

    protected function setUp(): void
    {
        parent::setUp();
        // A host type that reads its config's `reads` list, as a trigger where `trigger` is set.
        $this->registry()->node(new class extends Node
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
                return $config['reads'] ?? [];
            }

            public function trigger(): bool
            {
                return false;
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });
        $this->registry()->node(new class extends Node
        {
            public function type(): string
            {
                return 'host.trigger';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function trigger(): bool
            {
                return true;
            }

            public function reads(array $config): array
            {
                return $config['reads'] ?? [];
            }

            public function gives(array $config): ?array
            {
                return [['path' => 'text', 'type' => 'string']];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });
    }

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    private function pieces(array $nodes, array $edges = [], ?\Closure $arguments = null): array
    {
        return (new Pieces($this->registry(), $arguments))->of(['schema' => 1, 'nodes' => $nodes, 'edges' => $edges]);
    }

    /** An output node `end` whose text reads each path. */
    private function reader(array $paths, string $id = 'end'): array
    {
        return GraphTest::node($id, 'output', ['text' => implode(' ', array_map(fn (string $path) => "{{ {$path} }}", $paths))]);
    }

    /**
     * The state of each path `end` reads in a graph of the trigger `start`, the nodes given and `end`.
     *
     * @return array<string, string>
     */
    private function states(array $trigger, array $paths, array ...$nodes): array
    {
        return $this->pieces([$trigger, ...$nodes, $this->reader($paths)])['states']['end'];
    }

    private function manual(array $config = []): array
    {
        return GraphTest::node('start', 'trigger.manual', $config);
    }

    private function agent(string $id, array $config = []): array
    {
        return GraphTest::node($id, 'agent', self::AGENT + $config);
    }

    /** @param  list<string>  $paths */
    private function each(array $paths, string $state): array
    {
        return array_fill_keys($paths, $state);
    }

    /**
     * The pieces of `start` to the step `from`, whose `out` leads to `after` and whose `error` leads to `caught`.
     *
     * @param  list<string>  $paths  what `after` and `caught` each read
     */
    private function around(array $from, array $paths): array
    {
        return $this->pieces(
            [$this->manual(), $from, $this->reader($paths, 'after'), $this->reader($paths, 'caught')],
            [GraphTest::edge('start', 'out', $from['id']), GraphTest::edge($from['id'], 'out', 'after'), GraphTest::edge($from['id'], 'error', 'caught')],
        );
    }

    // Fails without: the two rows of a failure among what a node gives while its port is on
    public function test_a_failure_can_be_read_where_its_port_is_on(): void
    {
        $paths = ['nodes.sort.error', 'nodes.sort.failure'];
        $on = $this->around($this->agent('sort', ['on_failure' => 'error']), $paths);
        $off = $this->around($this->agent('sort'), $paths);

        $this->assertSame($this->each($paths, Pieces::KNOWN), $on['states']['after']);
        $this->assertSame([...$this->registry()->nodeType('agent')->gives(self::AGENT), ['path' => 'failure', 'type' => 'string', 'added' => true], ['path' => 'error', 'type' => 'string', 'added' => true]], $on['gives']['sort']);
        $this->assertSame($this->each($paths, Pieces::GONE), $off['states']['after']);
    }

    // Fails without: the rows added for a failure told apart from a row of the same name that the type gives itself
    public function test_only_the_rows_added_for_a_failure_are_marked_as_added(): void
    {
        $this->registry()->node(new class extends Node
        {
            public function type(): string
            {
                return 'host.named';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function gives(array $config): ?array
            {
                return [['path' => 'error', 'type' => 'group']];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });

        $pieces = $this->around(GraphTest::node('h', 'host.named', ['on_failure' => 'error']), []);

        $this->assertSame([['path' => 'error', 'type' => 'group'], ['path' => 'failure', 'type' => 'string', 'added' => true]], $pieces['gives']['h']);
    }

    // Fails without: `last` looking at the port its edge leaves by
    public function test_last_after_the_port_error_is_the_failure(): void
    {
        $paths = ['last.failure', 'last.error', 'last.text'];
        $pieces = $this->around($this->agent('sort', ['on_failure' => 'error']), $paths);

        $this->assertSame(['last.failure' => Pieces::KNOWN, 'last.error' => Pieces::KNOWN, 'last.text' => Pieces::UNSAID], $pieces['states']['caught']);
        $this->assertSame(['last.failure' => Pieces::UNSAID, 'last.error' => Pieces::UNSAID, 'last.text' => Pieces::KNOWN], $pieces['states']['after']);
    }

    // Fails without: a step that both ports lead to being asked once for each of them
    public function test_a_step_reached_by_both_ports_knows_neither_side(): void
    {
        $paths = ['last.failure', 'last.text'];
        $pieces = $this->pieces(
            [$this->manual(), $this->agent('sort', ['on_failure' => 'error']), $this->reader($paths)],
            [GraphTest::edge('start', 'out', 'sort'), GraphTest::edge('sort', 'out', 'end'), GraphTest::edge('sort', 'error', 'end')],
        );

        $this->assertSame($this->each($paths, Pieces::UNSAID), $pieces['states']['end']);
    }

    // Fails without: the failure's two keys known for a node whose type says nothing of what it gives
    public function test_a_type_that_does_not_say_what_it_gives_still_gives_its_failure(): void
    {
        $paths = ['nodes.h.error', 'last.failure'];
        $pieces = $this->around(GraphTest::node('h', 'host', ['on_failure' => 'error']), $paths);

        $this->assertSame($this->each($paths, Pieces::KNOWN), $pieces['states']['caught']);
        $this->assertNull($pieces['gives']['h']);
    }

    // Fails without: a path of a node the graph does not hold being gone, in Graph::unread()'s own words and order.
    public function test_a_path_of_a_node_the_graph_does_not_hold_is_gone_as_unread_says()
    {
        $graph = ['schema' => 1, 'nodes' => [$this->manual(), $this->reader(['nodes.gone.text', 'nodes.gone']), $this->reader(['nodes.lost.x'], 'after')], 'edges' => []];

        $pieces = (new Pieces($this->registry()))->of($graph);

        $this->assertSame($this->each(['nodes.gone.text', 'nodes.gone'], Pieces::GONE), $pieces['states']['end']);
        $this->assertSame(['reads nodes.gone.text, and the graph has no node gone', 'reads nodes.gone, and the graph has no node gone'], $pieces['gone']['end']);
        $this->assertSame(Graph::unread($graph, $this->registry()), $pieces['gone']);
    }

    // Fails without: a node's own path known, and a key it gives known while one it does not give is gone.
    public function test_what_an_agent_gives_is_known_and_a_key_it_does_not_give_is_gone()
    {
        $pieces = $this->pieces([$this->manual(), $this->agent('sort'), $this->reader(['nodes.sort.text', 'nodes.sort', 'nodes.sort.txt'])]);

        $this->assertSame(['nodes.sort.text' => Pieces::KNOWN, 'nodes.sort' => Pieces::KNOWN, 'nodes.sort.txt' => Pieces::GONE], $pieces['states']['end']);
        $this->assertSame(['reads nodes.sort.txt, and sort gives no txt'], $pieces['gone']['end']);
        $this->assertSame($this->registry()->nodeType('agent')->gives(self::AGENT), $pieces['gives']['sort']);
    }

    // Fails without: a key that stops short of a path given known, one past a list or past any not said, one past a text gone.
    public function test_a_key_is_judged_by_the_longest_path_given_it_begins_with()
    {
        $output = ['type' => 'object', 'properties' => [
            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
            'meta' => ['type' => 'object'],
        ]];
        $paths = ['structured', 'structured.tags', 'structured.tags.0', 'structured.meta.x', 'structured.zzz', 'structured.tag', 'tool_calls.0.name', 'text.x'];

        $pieces = $this->pieces([$this->manual(), $this->agent('sort', ['output' => $output]), $this->reader(array_map(fn (string $path) => "nodes.sort.{$path}", $paths))]);

        $this->assertSame([
            'nodes.sort.structured' => Pieces::KNOWN,
            'nodes.sort.structured.tags' => Pieces::KNOWN,
            'nodes.sort.structured.tags.0' => Pieces::UNSAID,
            'nodes.sort.structured.meta.x' => Pieces::UNSAID,
            'nodes.sort.structured.zzz' => Pieces::GONE,
            'nodes.sort.structured.tag' => Pieces::GONE,
            'nodes.sort.tool_calls.0.name' => Pieces::UNSAID,
            'nodes.sort.text.x' => Pieces::GONE,
        ], $pieces['states']['end']);
        $this->assertSame([
            'reads nodes.sort.structured.zzz, and sort gives no structured.zzz',
            'reads nodes.sort.structured.tag, and sort gives no structured.tag',
            'reads nodes.sort.text.x, and sort gives no text.x',
        ], $pieces['gone']['end']);
    }

    /**
     * The states and the gone sentences of the paths `end` reads of the agent `pick`, which gives GROUPED.
     *
     * @param  list<string>  $paths
     * @return array{0: array<string, string>, 1: list<string>}
     */
    private function readOfPick(array $paths): array
    {
        $pieces = $this->pieces([$this->manual(), $this->agent('pick', ['output' => self::GROUPED]), $this->reader(array_map(fn (string $path) => "nodes.pick.{$path}", $paths))]);

        return [$pieces['states']['end'], $pieces['gone']['end'] ?? []];
    }

    // Fails without: AgentNode::gives() saying the fields of a group, and those of a group inside it.
    public function test_a_path_inside_a_group_of_an_answer_is_known()
    {
        [$states, $gone] = $this->readOfPick(['structured.en', 'structured.en.title', 'structured.en.source.name']);

        $this->assertSame($this->each(['nodes.pick.structured.en', 'nodes.pick.structured.en.title', 'nodes.pick.structured.en.source.name'], Pieces::KNOWN), $states);
        $this->assertSame([], $gone);
    }

    // Fails without: AgentNode::gives() saying a group as a group, so a name it does not hold is gone.
    public function test_a_name_a_group_does_not_hold_is_gone()
    {
        [$states, $gone] = $this->readOfPick(['structured.en.subtitle']);

        $this->assertSame(['nodes.pick.structured.en.subtitle' => Pieces::GONE], $states);
        $this->assertSame(['reads nodes.pick.structured.en.subtitle, and pick gives no structured.en.subtitle'], $gone);
    }

    // Fails without: AgentNode::gives() saying a list of groups as one row of a list, whose items it does not walk.
    public function test_a_path_past_a_list_of_groups_is_not_said()
    {
        [$states, $gone] = $this->readOfPick(['structured.links', 'structured.links.0.url', 'structured.links.url']);

        $this->assertSame([
            'nodes.pick.structured.links' => Pieces::KNOWN,
            'nodes.pick.structured.links.0.url' => Pieces::UNSAID,
            'nodes.pick.structured.links.url' => Pieces::UNSAID,
        ], $states);
        $this->assertSame([], $gone);
    }

    /** @return array<string, array{0: NodeType}> */
    public static function typesThatSayNothing(): array
    {
        $node = fn (\Closure $gives) => new class($gives) extends Node
        {
            public function __construct(private readonly \Closure $gives) {}

            public function type(): string
            {
                return 'quiet';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function gives(array $config): ?array
            {
                return ($this->gives)();
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        };

        return [
            'no Node' => [new class implements NodeType
            {
                public function type(): string
                {
                    return 'quiet';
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

                public function gives(array $config): ?array
                {
                    return [['path' => 'text', 'type' => 'string']];
                }

                public function run(array $config, RunContext $context): Outcome
                {
                    return new Outcome('out');
                }
            }],
            'gives() that throws' => [$node(fn () => throw new \RuntimeException('cannot say'))],
            'gives() that answers no rows' => [$node(fn () => ['x'])],
            'a row whose list is no bool' => [$node(fn () => [['path' => 'text', 'type' => 'string', 'list' => 'yes']])],
        ];
    }

    // Fails without: a host's type that is no Node, or whose gives() throws or answers what is no list of rows, read as saying nothing.
    #[DataProvider('typesThatSayNothing')]
    public function test_an_applications_type_that_cannot_say_what_it_gives_says_nothing(NodeType $type)
    {
        $this->registry()->node($type);

        $pieces = $this->pieces([$this->manual(), GraphTest::node('quiet', 'quiet'), $this->reader(['nodes.quiet.text', 'nodes.quiet.zzz'])]);

        $this->assertNull($pieces['gives']['quiet']);
        $this->assertSame($this->each(['nodes.quiet.text', 'nodes.quiet.zzz'], Pieces::UNSAID), $pieces['states']['end']);
        $this->assertArrayNotHasKey('end', $pieces['gone']);
    }

    /** What the check says a host's type gives, where its gives() answers these rows. */
    private function hosted(array $rows): ?array
    {
        $this->registry()->node(new class($rows) extends Node
        {
            public function __construct(private readonly array $rows) {}

            public function type(): string
            {
                return 'listing';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function gives(array $config): ?array
            {
                return $this->rows;
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });

        return $this->pieces([$this->manual(), GraphTest::node('listing', 'listing')])['gives']['listing'];
    }

    // Fails without: Pieces::given() keeping the fields of a list of groups, and those of a list inside an item.
    public function test_a_list_of_groups_keeps_the_fields_of_one_item(): void
    {
        $inner = [['path' => 'sum', 'type' => 'number']];
        $rows = [['path' => 'orders', 'type' => 'group', 'list' => true, 'fields' => [
            ['path' => 'lines', 'type' => 'group', 'list' => true, 'fields' => $inner],
        ]], ['path' => 'bare', 'type' => 'group', 'list' => true, 'fields' => []]];

        $this->assertSame($rows, $this->hosted($rows));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function rowsWithFieldsOfNoUse(): array
    {
        $list = ['path' => 'items', 'type' => 'group', 'list' => true];

        return [
            'fields that are a text' => [$list + ['fields' => 'title']],
            'fields that are a map' => [$list + ['fields' => ['title' => 'string']]],
            'fields with a row that is no row' => [$list + ['fields' => [['path' => 'title']]]],
            'fields of a text' => [['path' => 'items', 'type' => 'string', 'fields' => [['path' => 'title', 'type' => 'string']]]],
            'fields of a group that is no list' => [['path' => 'items', 'type' => 'group', 'fields' => [['path' => 'title', 'type' => 'string']]]],
        ];
    }

    // Fails without: fields that are no list of rows, or on a row that is no list of groups, dropped and the row kept.
    #[DataProvider('rowsWithFieldsOfNoUse')]
    public function test_fields_of_no_use_are_dropped_and_the_row_stays(array $row): void
    {
        $expected = $row;
        unset($expected['fields']);

        $this->assertSame([$expected], $this->hosted([$row]));
    }

    // Fails without: a row whose list is false read as a row without list, its type's rows kept.
    public function test_a_row_whose_list_is_false_is_kept_as_a_row_that_is_no_list()
    {
        $this->registry()->node(new class extends Node
        {
            public function type(): string
            {
                return 'quiet';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function gives(array $config): ?array
            {
                return [['path' => 'text', 'type' => 'string', 'list' => false]];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });

        $pieces = $this->pieces([$this->manual(), GraphTest::node('quiet', 'quiet'), $this->reader(['nodes.quiet.text', 'nodes.quiet.text.x'])]);

        $this->assertSame([['path' => 'text', 'type' => 'string']], $pieces['gives']['quiet']);
        $this->assertSame(['nodes.quiet.text' => Pieces::KNOWN, 'nodes.quiet.text.x' => Pieces::GONE], $pieces['states']['end']);
    }

    // Fails without: a node of a type not registered here having no reads and saying nothing, its readers not said.
    public function test_a_node_of_an_unknown_type_says_nothing_and_reads_nothing()
    {
        $pieces = $this->pieces([$this->manual(), GraphTest::node('odd', 'nope', ['text' => '{{ nodes.gone.x }}']), $this->reader(['nodes.odd.x'])]);

        $this->assertNull($pieces['gives']['odd']);
        $this->assertSame([], $pieces['states']['odd']);
        $this->assertSame(['nodes.odd.x' => Pieces::UNSAID], $pieces['states']['end']);
    }

    // Fails without: a path into an item of a list of groups not said, the list itself known.
    public function test_a_path_into_an_item_of_a_list_of_groups_is_not_said()
    {
        $input = [['name' => 'items', 'type' => 'group', 'list' => true, 'fields' => [['name' => 'title', 'type' => 'string']]]];

        $this->assertSame([
            'input.items.0.title' => Pieces::UNSAID,
            'input.items' => Pieces::KNOWN,
            'nodes.start.items.0.title' => Pieces::UNSAID,
        ], $this->states($this->manual(['input' => $input]), ['input.items.0.title', 'input.items', 'nodes.start.items.0.title']));
    }

    // Fails without: the input of the four triggers known by their list and a chat trigger's text, else not said and never gone.
    public function test_the_input_of_a_trigger_that_passes_it_on_is_known_by_its_list_and_never_gone()
    {
        $this->assertSame(['input' => Pieces::KNOWN, 'input.text' => Pieces::UNSAID], $this->states($this->manual(), ['input', 'input.text']));
        $this->assertSame(
            ['input.text' => Pieces::KNOWN, 'nodes.start.text' => Pieces::KNOWN, 'input.text.x' => Pieces::UNSAID, 'input.other' => Pieces::UNSAID],
            $this->states(GraphTest::node('start', 'trigger.chat'), ['input.text', 'nodes.start.text', 'input.text.x', 'input.other']),
        );

        $pieces = $this->pieces([
            $this->manual(['input' => [['name' => 'order', 'type' => 'integer']]]),
            $this->reader(['input.order', 'nodes.start.order', 'input.more', 'nodes.start.more', 'input.order.x', 'nodes.start']),
        ]);

        $this->assertSame([
            'input.order' => Pieces::KNOWN,
            'nodes.start.order' => Pieces::KNOWN,
            'input.more' => Pieces::UNSAID,
            'nodes.start.more' => Pieces::UNSAID,
            'input.order.x' => Pieces::UNSAID,
            'nodes.start' => Pieces::KNOWN,
        ], $pieces['states']['end']);
        $this->assertSame([], $pieces['gone']);
    }

    // Fails without: a record trigger's firing judged by what it gives, a field the record lacks gone in the record's words, other keys not said.
    public function test_a_record_triggers_input_is_judged_by_the_firing_and_the_registered_fields()
    {
        $this->registry()->record('order', 'App\\Order', ['id' => 'integer', 'status']);
        $paths = ['input.key', 'input.fields.id', 'input.fields.status.x', 'input.fields.zzz', 'nodes.start.fields.zzz', 'input.text', 'input.zzz', 'input.keys', 'input.key.x'];

        $pieces = $this->pieces([GraphTest::node('start', 'trigger.record', ['record' => 'order', 'on' => ['created']]), $this->reader($paths)]);

        $this->assertSame([
            'input.key' => Pieces::KNOWN,
            'input.fields.id' => Pieces::KNOWN,
            'input.fields.status.x' => Pieces::UNSAID,
            'input.fields.zzz' => Pieces::GONE,
            'nodes.start.fields.zzz' => Pieces::GONE,
            'input.text' => Pieces::UNSAID,
            'input.zzz' => Pieces::UNSAID,
            'input.keys' => Pieces::UNSAID,
            'input.key.x' => Pieces::GONE,
        ], $pieces['states']['end']);
        $this->assertSame([
            'reads input.fields.zzz, and the record order has no field zzz',
            'reads nodes.start.fields.zzz, and the record order has no field zzz',
            'reads input.key.x, and start gives no key.x',
        ], $pieces['gone']['end']);

        $unregistered = $this->states(GraphTest::node('start', 'trigger.record', ['record' => 'invoice']), ['input.fields.zzz', 'nodes.start.fields.zzz']);
        $this->assertSame($this->each(['input.fields.zzz', 'nodes.start.fields.zzz'], Pieces::UNSAID), $unregistered);
    }

    // Fails without: an event trigger judging only its event and fields, which are of any past what it holds.
    public function test_an_event_triggers_input_judges_only_its_event_and_fields()
    {
        $this->registry()->event('paid', 'App\\Paid', fn () => [], holds: ['total' => 'number']);
        $paths = ['input.event', 'input.fields.total', 'input.fields.other', 'input.zzz', 'input.key', 'input.record', 'input.event.x'];

        $pieces = $this->pieces([GraphTest::node('start', 'trigger.event', ['event' => 'paid']), $this->reader($paths)]);

        $this->assertSame([
            'input.event' => Pieces::KNOWN,
            'input.fields.total' => Pieces::KNOWN,
            'input.fields.other' => Pieces::UNSAID,
            'input.zzz' => Pieces::UNSAID,
            'input.key' => Pieces::UNSAID,
            'input.record' => Pieces::UNSAID,
            'input.event.x' => Pieces::GONE,
        ], $pieces['states']['end']);
        $this->assertSame(['reads input.event.x, and start gives no event.x'], $pieces['gone']['end']);
    }

    // Fails without: a mail trigger judging its mailbox and its fields, which hold the four texts alone.
    public function test_a_mail_triggers_pieces_start_at_mailbox_or_fields()
    {
        $this->registry()->mailbox('support');
        $paths = ['input.mailbox', 'input.fields.subject', 'input.fields.cc', 'input.text'];

        $pieces = $this->pieces([GraphTest::node('start', 'trigger.mail', ['mailbox' => 'support']), $this->reader($paths)]);

        $this->assertSame([
            'input.mailbox' => Pieces::KNOWN,
            'input.fields.subject' => Pieces::KNOWN,
            'input.fields.cc' => Pieces::GONE,
            'input.text' => Pieces::UNSAID,
        ], $pieces['states']['end']);
    }

    // Fails without: a flow trigger's input being judged by its keys and the paths that may go.
    public function test_a_flow_triggers_input_is_judged_by_its_keys_and_named_paths()
    {
        $paths = ['input.run', 'input.fields.order', 'input.fields.order.id.x', 'input.fields.total', 'input.text'];

        $pieces = $this->pieces([GraphTest::node('start', 'trigger.flow', ['flow' => 'orders', 'on' => ['done'], 'fields' => ['order.id']]), $this->reader($paths)]);

        $this->assertSame([
            'input.run' => Pieces::KNOWN,
            'input.fields.order' => Pieces::KNOWN,
            'input.fields.order.id.x' => Pieces::UNSAID,
            'input.fields.total' => Pieces::GONE,
            'input.text' => Pieces::UNSAID,
        ], $pieces['states']['end']);
        $this->assertSame(['reads input.fields.total, and start gives no fields.total'], $pieces['gone']['end']);
    }

    // Fails without: the input of a host's own trigger, or of a graph with no trigger, not said.
    public function test_the_input_of_an_applications_trigger_or_of_no_trigger_is_not_said()
    {
        $this->assertSame(['input.text' => Pieces::UNSAID, 'nodes.start.zzz' => Pieces::UNSAID], $this->states(GraphTest::node('start', 'host.trigger'), ['input.text', 'nodes.start.zzz']));
        $this->assertSame(['input.text' => Pieces::UNSAID], $this->pieces([$this->reader(['input.text'])])['states']['end']);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>, 2: string}> */
    public static function triggers(): array
    {
        return [
            'manual' => ['trigger.manual', [], Pieces::UNSAID],
            'webhook' => ['trigger.webhook', [], Pieces::UNSAID],
            'schedule' => ['trigger.schedule', [], Pieces::UNSAID],
            'record' => ['trigger.record', ['record' => 'order', 'on' => ['created']], Pieces::UNSAID],
            'event' => ['trigger.event', ['event' => 'paid'], Pieces::UNSAID],
            'chat' => ['trigger.chat', [], Pieces::KNOWN],
        ];
    }

    // Fails without: the default prompt of an agent and of a classify node not said under every trigger but chat, which knows it.
    #[DataProvider('triggers')]
    public function test_a_prompt_nobody_wrote_is_never_gone(string $trigger, array $config, string $state)
    {
        $this->registry()->record('order', 'App\\Order', ['id' => 'integer']);
        $this->registry()->event('paid', 'App\\Paid', fn () => [], holds: ['total' => 'number']);

        $pieces = $this->pieces([
            GraphTest::node('start', $trigger, $config),
            $this->agent('reply'),
            GraphTest::node('sort', 'classify', ['model' => 'm', 'classes' => ['a' => 'A', 'b' => 'B']]),
        ]);

        $this->assertSame(['input.text' => $state], $pieces['states']['reply']);
        $this->assertSame(['input.text' => $state], $pieces['states']['sort']);
        $this->assertSame([], $pieces['gone']);
    }

    // Fails without: last known by the step before, a node that gives nothing passed through to the nodes before it.
    public function test_last_is_known_where_the_step_before_gives_it()
    {
        $after = fn (array ...$between) => $this->pieces(
            [$this->manual(), $this->agent('sort'), ...$between, $this->reader(['last', 'last.text', 'last.zzz'])],
            [GraphTest::edge('start', 'out', 'sort'), ...($between === [] ? [GraphTest::edge('sort', 'out', 'end')] : [GraphTest::edge('sort', 'out', 'route'), GraphTest::edge('route', 'a', 'end')])],
        );
        $condition = GraphTest::node('route', 'condition', ['cases' => [['port' => 'a', 'path' => 'nodes.sort.text', 'equals' => 'x']]]);

        $expected = ['last' => Pieces::KNOWN, 'last.text' => Pieces::KNOWN, 'last.zzz' => Pieces::UNSAID];
        $this->assertSame($expected, $after()['states']['end']);
        $this->assertSame($expected, $after($condition)['states']['end']);
        $this->assertSame([], $after()['gone']);
    }

    // Fails without: last not said where one of the nodes before does not give the key, or the walk stops at none, or loops.
    public function test_last_is_not_said_where_a_node_before_does_not_give_it()
    {
        $this->registry()->tool('lookup', LookupTool::class);
        $condition = GraphTest::node('route', 'condition', ['cases' => [['port' => 'a', 'path' => 'nodes.one.text', 'equals' => 'x']]]);
        $joined = $this->pieces(
            [$this->manual(), $this->agent('one'), $this->agent('two'), GraphTest::node('look', 'tool', ['tool' => 'lookup']), $condition, $this->reader(['last.text', 'last.zzz'])],
            [GraphTest::edge('one', 'out', 'route'), GraphTest::edge('two', 'out', 'route'), GraphTest::edge('look', 'out', 'route'), GraphTest::edge('route', 'a', 'end')],
        );
        $this->assertSame($this->each(['last.text', 'last.zzz'], Pieces::UNSAID), $joined['states']['end']);

        $looped = $this->pieces(
            [$this->manual(), $this->agent('write', ['prompt' => '{{ last.verdict }}']), GraphTest::node('check', 'judge', ['model' => 'm', 'rubric' => 'Good.'])],
            [GraphTest::edge('start', 'out', 'write'), GraphTest::edge('write', 'out', 'check'), GraphTest::edge('check', 'fail', 'write')],
        );
        $this->assertSame(['last.verdict' => Pieces::UNSAID], $looped['states']['write']);

        $condition = fn (string $id) => GraphTest::node($id, 'condition', ['cases' => [['port' => 'a', 'path' => 'input', 'equals' => 'x']]]);
        $circled = $this->pieces(
            [$this->manual(), $condition('one'), $condition('two'), $this->reader(['last.text'])],
            [GraphTest::edge('one', 'a', 'two'), GraphTest::edge('two', 'a', 'one'), GraphTest::edge('one', 'else', 'end')],
        );
        $this->assertSame(['last.text' => Pieces::UNSAID], $circled['states']['end']);

        $first = $this->pieces([GraphTest::node('start', 'host.trigger', ['reads' => ['last.text']])]);
        $this->assertSame(['last.text' => Pieces::UNSAID], $first['states']['start']);
    }

    // Fails without: an edge that names no port left out of the walk back from a step, as Graph::storedEdges() does.
    public function test_an_edge_with_no_port_leads_nowhere(): void
    {
        $reading = fn (array ...$edges) => $this->pieces(
            [$this->manual(), $this->agent('sort'), $this->reader(['last.text'])],
            $edges,
        )['states'];

        $this->assertSame($reading(), $reading(['from' => 'sort', 'to' => 'end']));
    }

    // Fails without: the paths of a run's other parts, and of any other first part, not said.
    public function test_a_path_of_any_other_first_part_is_not_said()
    {
        $this->assertSame(
            $this->each(['visits.judge', 'feedback.write', 'anything.else', 'nodes', 'nodes..text'], Pieces::UNSAID),
            $this->states($this->manual(), ['visits.judge', 'feedback.write', 'anything.else', 'nodes', 'nodes..text']),
        );
    }

    // Fails without: a condition's case judged as every other reading.
    public function test_a_conditions_case_is_judged_among_its_sentences()
    {
        $pieces = $this->pieces([
            $this->manual(),
            $this->agent('sort'),
            GraphTest::node('route', 'condition', ['cases' => [['port' => 'a', 'path' => 'nodes.sort.zzz', 'equals' => 'x'], ['port' => 'b', 'path' => 'nodes.gone.x', 'equals' => 'y']]]),
        ]);

        $this->assertSame(['reads nodes.sort.zzz, and sort gives no zzz', 'reads nodes.gone.x, and the graph has no node gone'], $pieces['gone']['route']);
    }

    // Fails without: a tool node's argument the tool does not name, said after its readings, where the closure names the tool's.
    public function test_an_argument_the_tool_does_not_name_is_gone()
    {
        $this->registry()->tool('lookup', LookupTool::class);
        $descriptions = new ToolDescriptions($this->registry(), $this->app);
        $nodes = [$this->manual(), GraphTest::node('look', 'tool', ['tool' => 'lookup', 'arguments' => ['q' => '{{ nodes.gone.x }}', 'extra' => 'x']])];

        $this->assertSame(
            ['reads nodes.gone.x, and the graph has no node gone', 'lookup takes no argument named extra'],
            $this->pieces($nodes, [], $descriptions->arguments(...))['gone']['look'],
        );
        $this->assertSame(['reads nodes.gone.x, and the graph has no node gone'], $this->pieces($nodes, [], fn (string $tool) => null)['gone']['look']);
        $this->assertSame(['reads nodes.gone.x, and the graph has no node gone'], $this->pieces($nodes)['gone']['look']);
    }

    // Fails without: a path that is no UTF-8 neither judged nor said, so the answer can be sent as JSON.
    public function test_a_path_that_is_no_utf8_is_left_out()
    {
        $pieces = $this->pieces([$this->manual(), $this->agent('sort'), GraphTest::node('odd', 'host', ['reads' => ["nodes.sort.\xff", 'nodes.sort.text']])]);

        $this->assertSame(['nodes.sort.text' => Pieces::KNOWN], $pieces['states']['odd']);
        $this->assertIsString(json_encode($pieces, JSON_THROW_ON_ERROR));
    }

    /** @param  array<string, array{0: string, 1?: list<array<string, mixed>>}>  $values  by name, a path and its actions */
    private function transform(string $id, array $values, array $config = []): array
    {
        $rows = [];
        foreach ($values as $name => $value) {
            $rows[] = ['name' => $name, 'from' => ['path' => $value[0]], 'then' => $value[1] ?? []];
        }

        return GraphTest::node($id, 'transform', ['values' => $rows] + $config);
    }

    // Fails without: a Transform's rows typed by what it reads, for the steps after it too.
    public function test_the_values_of_a_transform_are_typed_by_what_they_read(): void
    {
        $paths = ['nodes.reshape.urls', 'nodes.reshape.en.title', 'nodes.reshape.nothing', 'last.en.source.name'];
        $pieces = $this->pieces([
            $this->manual(['input' => [['name' => 'day', 'type' => 'integer']]]),
            $this->agent('pick', ['output' => self::GROUPED]),
            $this->transform('reshape', [
                'urls' => ['nodes.pick.structured.links', [['take' => 'url']]],
                'en' => ['nodes.pick.structured.en'],
                'day' => ['input.day'],
            ]),
            $this->reader($paths),
        ], [GraphTest::edge('reshape', 'out', 'end')]);

        $this->assertSame([
            ['path' => 'urls', 'type' => 'string', 'list' => true],
            ['path' => 'en', 'type' => 'group'],
            ['path' => 'en.title', 'type' => 'string'],
            ['path' => 'en.source', 'type' => 'group'],
            ['path' => 'en.source.name', 'type' => 'string'],
            ['path' => 'day', 'type' => 'integer'],
        ], $pieces['gives']['reshape']);
        $this->assertSame(
            array_combine($paths, [Pieces::KNOWN, Pieces::KNOWN, Pieces::GONE, Pieces::KNOWN]),
            $pieces['states']['end'],
        );
        $this->assertSame(
            ['end' => ['reads nodes.reshape.nothing, and reshape gives no nothing']],
            $pieces['gone'],
        );
    }

    // Fails without: a Transform typed through the one it reads, wherever the two stand, and the graph's order kept.
    public function test_a_transform_that_reads_a_transform_is_typed_through_it(): void
    {
        $pieces = $this->pieces([
            $this->transform('last_of', ['urls' => ['nodes.few.links', [['take' => 'url']]]]),
            $this->transform('few', ['links' => ['nodes.pick.structured.links', [['first' => 3]]]]),
            $this->agent('pick', ['output' => self::GROUPED]),
            $this->manual(),
        ]);

        $this->assertSame([['path' => 'urls', 'type' => 'string', 'list' => true]], $pieces['gives']['last_of']);
        $this->assertSame(['last_of', 'few', 'pick', 'start'], array_keys($pieces['gives']));
    }

    // Fails without: a value asked for again while it is being typed answering nothing.
    public function test_values_that_read_each_other_or_themselves_end_with_any(): void
    {
        $gives = $this->pieces([
            $this->transform('a', ['x' => ['nodes.b.y']]),
            $this->transform('b', ['y' => ['nodes.a.x']]),
            $this->transform('self', ['z' => ['nodes.self.z']]),
        ])['gives'];

        $this->assertSame([
            'a' => [['path' => 'x', 'type' => 'any']],
            'b' => [['path' => 'y', 'type' => 'any']],
            'self' => [['path' => 'z', 'type' => 'any']],
        ], $gives);
    }

    // Fails without: a ring sought among the values, where two steps read each other and none of their values does.
    public function test_steps_that_read_each_other_in_values_that_make_no_ring_are_typed(): void
    {
        $gives = $this->pieces([
            $this->transform('a', ['y' => ['nodes.b.x'], 'z' => ['nodes.pick.text']]),
            $this->transform('b', ['x' => ['nodes.a.z']]),
            $this->agent('pick'),
        ])['gives'];

        $this->assertSame([['path' => 'y', 'type' => 'string'], ['path' => 'z', 'type' => 'string']], $gives['a']);
    }

    // Fails without: what was typed inside a ring asked for anew by the next question, so the nodes' order says nothing.
    public function test_a_ring_of_values_is_typed_the_same_in_every_order_of_the_nodes(): void
    {
        $nodes = [
            $this->transform('a', ['x' => ['nodes.b.y']]),
            $this->transform('c', ['w' => ['nodes.a.x', [['count' => true]]]]),
            $this->transform('b', ['y' => ['nodes.a.x', [['join' => ' ']]]]),
        ];

        $forth = $this->pieces($nodes);
        $back = $this->pieces(array_reverse($nodes));

        $this->assertSame([['path' => 'x', 'type' => 'string']], $forth['gives']['a']);
        $this->assertSame(['c' => ['values.w has actions, and nodes.a.x is no list']], $forth['gone']);
        $this->assertEquals($forth, $back);
    }

    // Fails without: a question that asks for one value alone; asked step by step, this graph has 12! ways through it.
    public function test_many_steps_that_each_read_all_the_others_are_typed(): void
    {
        $ids = array_map(fn (int $number) => "step{$number}", range(1, 12));
        $nodes = [$this->agent('pick')];
        foreach ($ids as $id) {
            $values = ['own' => ['nodes.pick.text']];
            foreach (array_diff($ids, [$id]) as $other) {
                $values["of_{$other}"] = ["nodes.{$other}.own"];
            }
            $nodes[] = $this->transform($id, $values);
        }

        $gives = $this->pieces($nodes)['gives'];
        unset($gives['pick']);

        $types = array_map(fn (array $rows) => array_column($rows, 'type'), $gives);
        $this->assertSame(array_fill_keys($ids, array_fill(0, 12, 'string')), $types);
    }

    /** @return array<string, array{0: string}> */
    public static function triggersThatPassTheirInputOn(): array
    {
        return array_combine(InputFields::TRIGGERS, array_map(fn (string $type) => [$type], InputFields::TRIGGERS));
    }

    // Fails without: a key the declared input lets through not said behind a Transform too, at every step it is handed on.
    #[DataProvider('triggersThatPassTheirInputOn')]
    public function test_a_key_the_declared_input_does_not_name_is_not_gone_behind_a_transform(string $trigger): void
    {
        $text = fn (string $name) => ['name' => $name, 'type' => 'string'];
        $paths = ['reshape.order.id', 'reshape.order.note', 'after.order.note', 'after.lines', 'reshape.many.x'];
        $pieces = $this->pieces([
            GraphTest::node('start', $trigger, ['input' => [
                ['name' => 'order', 'type' => 'group', 'fields' => [$text('id')]],
                ['name' => 'lines', 'type' => 'group', 'list' => true, 'fields' => [
                    $text('sku'),
                    $text('tags') + ['list' => true],
                ]],
            ]]),
            $this->transform('reshape', [
                'order' => ['input.order'],
                'lines' => ['nodes.start.lines', [['first' => 3]]],
                'many' => ['input.lines', [['count' => true]]],
            ]),
            $this->transform('after', [
                'order' => ['nodes.reshape.order'],
                'lines' => ['nodes.reshape.lines'],
                'skus' => ['nodes.reshape.lines', [['take' => 'sku']]],
                'notes' => ['nodes.reshape.lines', [['take' => 'note']]],
                'tags' => ['nodes.reshape.lines', [['take' => 'tags']]],
                'ids' => ['nodes.reshape.order', [['take' => 'id']]],
            ]),
            $this->reader(array_map(fn (string $path) => "nodes.{$path}", $paths)),
        ]);

        $this->assertSame(
            [Pieces::KNOWN, Pieces::UNSAID, Pieces::UNSAID, Pieces::KNOWN, Pieces::GONE],
            array_values($pieces['states']['end']),
        );
        $this->assertSame([
            'after' => [
                'values.tags takes the field tags, and the items of nodes.reshape.lines have no field tags',
                'values.ids has actions, and nodes.reshape.order is no list',
            ],
            'end' => ['reads nodes.reshape.many.x, and reshape gives no many.x'],
        ], $pieces['gone']);
        $this->assertSame([
            ['path' => 'order', 'type' => 'group'],
            ['path' => 'order.id', 'type' => 'string'],
            ['path' => 'lines', 'type' => 'group', 'list' => true, 'fields' => [
                ['path' => 'sku', 'type' => 'string'],
                ['path' => 'tags', 'type' => 'string', 'list' => true],
            ]],
            ['path' => 'skus', 'type' => 'string', 'list' => true],
            ['path' => 'notes', 'type' => 'any', 'list' => true],
            ['path' => 'tags', 'type' => 'any', 'list' => true],
            ['path' => 'ids', 'type' => 'any', 'list' => true],
        ], $pieces['gives']['after']);
    }

    // Fails without: a trigger of the application's own, of which any key may come, told from the ones Plexus fills.
    public function test_only_a_trigger_that_may_give_more_leaves_a_key_not_said_behind_a_transform(): void
    {
        $states = fn (array $trigger, string $from) => $this->states(
            $trigger,
            ['nodes.reshape.v.zzz'],
            $this->transform('reshape', ['v' => [$from]]),
            $this->agent('pick', ['output' => self::GROUPED]),
        )['nodes.reshape.v.zzz'];
        $flow = GraphTest::node('start', 'trigger.flow', ['fields' => ['order.id']]);

        $this->assertSame(Pieces::UNSAID, $states(GraphTest::node('start', 'host.trigger'), 'input.text'));
        $this->assertSame(Pieces::GONE, $states($flow, 'input.fields.order'));
        $this->assertSame(Pieces::GONE, $states($this->manual(), 'nodes.pick.structured.en'));
    }

    // Fails without: the two rows of a failure read where the port is on, also of a type that does not say what it gives.
    public function test_a_transform_reads_the_failure_of_a_step_whose_port_is_on(): void
    {
        $pieces = $this->pieces([
            $this->manual(),
            $this->agent('sort', ['on_failure' => 'error']),
            GraphTest::node('h', 'host', ['on_failure' => 'error']),
            $this->transform('told', [
                'why' => ['nodes.sort.error'],
                'what' => ['nodes.h.failure', [['count' => true]]],
            ]),
        ]);

        $this->assertSame(
            [['path' => 'why', 'type' => 'string'], ['path' => 'what', 'type' => 'integer']],
            $pieces['gives']['told'],
        );
        $this->assertSame(['told' => ['values.what has actions, and nodes.h.failure is no list']], $pieces['gone']);
    }

    /** @return array<string, array{0: string, 1: list<string>}> a path, and what is said of it */
    public static function sourcesNotTyped(): array
    {
        return [
            'of a type that does not say what it gives' => ['nodes.h.items', []],
            'past a list' => ['nodes.pick.structured.links.0', []],
            'of the step before' => ['last.structured.links', []],
            'a whole step' => ['nodes.pick', []],
            'the whole input' => ['input', []],
            'a key of no kind' => ['calls.x', []],
            'a key the step does not give' => [
                'nodes.pick.zzz',
                ['reads nodes.pick.zzz, and pick gives no zzz'],
            ],
            'a step the graph does not hold' => [
                'nodes.gone.x',
                ['reads nodes.gone.x, and the graph has no node gone'],
            ],
        ];
    }

    // Fails without: a source of which nothing is known typed any, and a gone one said once, by the built sentence alone.
    #[DataProvider('sourcesNotTyped')]
    public function test_a_source_of_which_nothing_is_known_is_any(string $path, array $gone): void
    {
        $pieces = $this->pieces([
            $this->manual(),
            GraphTest::node('h', 'host'),
            $this->agent('pick', ['output' => self::GROUPED]),
            $this->transform('reshape', ['whole' => [$path], 'some' => [$path, [['take' => 'heading']]]]),
        ], [GraphTest::edge('pick', 'out', 'reshape')]);

        $this->assertSame(
            [['path' => 'whole', 'type' => 'any'], ['path' => 'some', 'type' => 'any', 'list' => true]],
            $pieces['gives']['reshape'],
        );
        $this->assertSame($gone, $pieces['gone']['reshape'] ?? []);
    }

    // Fails without: a type of the application that extends the Transform answering its own gives().
    public function test_a_type_that_extends_the_transform_says_itself_what_it_gives(): void
    {
        $this->registry()->node(new class extends TransformNode
        {
            public function type(): string
            {
                return 'stamped';
            }

            public function gives(array $config): ?array
            {
                return [...parent::gives($config) ?? [], ['path' => 'made_at', 'type' => 'string']];
            }
        });
        $stamped = ['type' => 'stamped'] + $this->transform('s', ['v' => ['nodes.pick.text']]);

        $pieces = $this->pieces([$this->manual(), $this->agent('pick'), $stamped, $this->reader(['nodes.s.made_at'])]);

        $this->assertSame(
            [['path' => 'v', 'type' => 'any'], ['path' => 'made_at', 'type' => 'string']],
            $pieces['gives']['s'],
        );
        $this->assertSame(['nodes.s.made_at' => Pieces::KNOWN], $pieces['states']['end']);
    }

    // Fails without: the values of a doubled name read as the first of them, and a sentence said of both said once.
    public function test_a_name_two_values_have_is_read_as_the_first(): void
    {
        $twice = $this->transform('twice', ['v' => ['nodes.pick.text', [['count' => true]]]]);
        $twice['config']['values'][] = $twice['config']['values'][0];
        $twice['config']['values'][0]['then'] = [['join' => ' ']];

        $pieces = $this->pieces([$this->agent('pick'), $twice, $this->transform('after', ['w' => ['nodes.twice.v']])]);

        $this->assertSame([['path' => 'w', 'type' => 'string']], $pieces['gives']['after']);
        $this->assertSame(['twice' => ['values.v has actions, and nodes.pick.text is no list']], $pieces['gone']);
    }

    /** @param  list<string>  $paths */
    private function reading(array $paths): string
    {
        return implode(' ', array_map(fn (string $path) => "{{ {$path} }}", $paths));
    }

    /**
     * The pieces of a loop over an agent's stories, two agents in it and `publish` after it.
     *
     * @param  array<string, list<string>>  $reads  the paths `summarize`, `publish` and `caught` read
     * @param  array<string, mixed>  $loop  settings of the loop
     */
    private function news(array $reads = [], array $loop = []): array
    {
        $story = ['type' => 'object', 'properties' => ['title' => ['type' => 'string'], 'url' => ['type' => 'string']]];
        $list = ['type' => 'object', 'properties' => ['stories' => ['type' => 'array', 'items' => $story]]];

        return $this->pieces([
            $this->manual(),
            $this->agent('pick_news', ['output' => $list]),
            GraphTest::node('each_item', 'foreach', $loop + [
                'list' => 'nodes.pick_news.structured.stories', 'gives' => 'nodes.translate.text',
            ]),
            $this->agent('summarize', ['prompt' => $this->reading($reads['summarize'] ?? ['last'])]),
            $this->agent('translate'),
            $this->reader($reads['publish'] ?? [], 'publish'),
            $this->reader($reads['caught'] ?? [], 'caught'),
        ], [
            GraphTest::edge('start', 'out', 'pick_news'),
            GraphTest::edge('pick_news', 'out', 'each_item'),
            GraphTest::edge('each_item', 'each', 'summarize'),
            GraphTest::edge('summarize', 'out', 'translate'),
            GraphTest::edge('translate', 'out', 'each_item'),
            GraphTest::edge('each_item', 'done', 'publish'),
            GraphTest::edge('each_item', 'error', 'caught'),
        ]);
    }

    // Fails without: a loop's rows typed by the list it reads and by the value each item gives
    public function test_a_loop_gives_its_steps_an_item_and_the_steps_after_it_the_results(): void
    {
        $pieces = $this->news(['publish' => ['nodes.each_item.results']]);

        $this->assertSame([
            ['path' => 'item', 'type' => 'group', 'inside' => true],
            ['path' => 'item.title', 'type' => 'string', 'inside' => true],
            ['path' => 'item.url', 'type' => 'string', 'inside' => true],
            ['path' => 'number', 'type' => 'integer', 'inside' => true],
            ['path' => 'results', 'type' => 'string', 'list' => true],
            ['path' => 'skipped', 'type' => 'integer'],
        ], $pieces['gives']['each_item']);
        $this->assertSame(['nodes.each_item.results' => Pieces::KNOWN], $pieces['states']['publish']);
        $this->assertSame([], $pieces['gone']);
    }

    // Fails without: a value read on the wrong side of a loop said gone, a whole step's too
    public function test_a_value_read_on_the_wrong_side_of_a_loop_is_gone(): void
    {
        $outside = ['nodes.each_item.item.title', 'nodes.each_item.number', 'nodes.translate.text', 'nodes.translate'];
        $inside = ['nodes.each_item.results', 'nodes.each_item.skipped', 'nodes.each_item.error'];
        $pieces = $this->news(['publish' => $outside, 'summarize' => $inside], ['on_failure' => 'error']);

        $this->assertSame([
            'summarize' => array_map(fn (string $path) => "reads {$path}, which each_item gives when its loop has ended", $inside),
            'publish' => array_map(fn (string $path) => "reads {$path}, which only the steps of the loop each_item are given", $outside),
        ], $pieces['gone']);
        $this->assertSame($this->each($outside, Pieces::GONE), $pieces['states']['publish']);
    }

    // Fails without: the steps after a loop, which a wrong edge out of it leads to, told from the loop's own
    public function test_a_wrong_edge_out_of_a_loop_says_nothing_false_of_what_the_step_after_it_reads(): void
    {
        $pieces = $this->pieces([
            $this->manual(),
            GraphTest::node('each_item', 'foreach', ['list' => 'input.rows', 'gives' => 'nodes.translate.text']),
            $this->agent('translate'),
            $this->reader(['nodes.each_item.results'], 'reshape'),
        ], [
            GraphTest::edge('start', 'out', 'each_item'),
            GraphTest::edge('each_item', 'each', 'translate'),
            GraphTest::edge('translate', 'out', 'reshape'),
            GraphTest::edge('each_item', 'done', 'reshape'),
        ]);

        $this->assertArrayNotHasKey('reshape', $pieces['gone']);
    }

    // Fails without: a value no row names said by the built sentence, where the loop has not chosen what an item gives
    public function test_results_nobody_chose_are_gone_by_the_built_sentence(): void
    {
        $path = 'nodes.each_item.results';
        $pieces = $this->news(['publish' => [$path], 'summarize' => [$path]], ['gives' => null]);

        $gone = ["reads {$path}, and each_item gives no results"];
        $this->assertSame(['summarize' => $gone, 'publish' => $gone], $pieces['gone']);
    }

    // Fails without: last read by the port a step is reached by, and by a loop itself of the steps before it alone
    public function test_last_after_a_loop_is_what_it_gives_by_that_port(): void
    {
        $paths = ['last.item.title', 'last.results', 'last.error'];
        $pieces = $this->news(
            ['summarize' => $paths, 'publish' => $paths, 'caught' => $paths],
            ['list' => 'last.structured.stories', 'on_failure' => 'error'],
        );

        $this->assertSame(Pieces::KNOWN, $pieces['states']['each_item']['last.structured.stories']);
        $known = fn (string $id) => array_keys($pieces['states'][$id], Pieces::KNOWN, true);
        $this->assertSame(
            [[], ['last.results'], ['last.error']],
            [$known('summarize'), $known('publish'), $known('caught')],
        );
    }

    // Fails without: a loop's first step given the item as last
    public function test_last_in_the_first_step_of_a_loop_is_the_item(): void
    {
        $pieces = $this->news(['summarize' => ['last.item.title', 'last.skipped']]);

        $this->assertSame(
            ['last.item.title' => Pieces::KNOWN, 'last.skipped' => Pieces::UNSAID],
            $pieces['states']['summarize'],
        );
    }

    /** The pieces of a loop over `$list` whose one step reads the path given, its id and the loop's all digits. */
    private function overItems(array $trigger, string $list, string $path): array
    {
        return $this->pieces([
            $trigger,
            $this->agent('pick', ['output' => self::GROUPED]),
            GraphTest::node('7', 'foreach', ['list' => $list]),
            $this->agent('8', ['prompt' => "{{ {$path} }}"]),
            $this->reader(['nodes.7.item', 'nodes.8.text']),
        ], [GraphTest::edge('7', 'each', '8'), GraphTest::edge('8', 'out', '7'), GraphTest::edge('7', 'done', 'end')]);
    }

    // Fails without: a field of an item let through where the declared input may hold more, and refused elsewhere
    public function test_a_field_no_row_names_is_gone_but_of_an_input_that_may_hold_more(): void
    {
        $lines = $this->manual(['input' => [['name' => 'lines', 'type' => 'group', 'list' => true, 'fields' => [
            ['name' => 'sku', 'type' => 'string'],
        ]]]]);

        $declared = $this->overItems($lines, 'input.lines', 'nodes.7.item.qty');
        $answered = $this->overItems($lines, 'nodes.pick.structured.links', 'nodes.7.item.qty');

        $this->assertSame(Pieces::UNSAID, $declared['states'][8]['nodes.7.item.qty']);
        $this->assertSame(['reads nodes.7.item.qty, and 7 gives no item.qty'], $answered['gone'][8]);
    }

    // Fails without: ids of digits, which an array keeps as numbers, compared as texts
    public function test_a_loop_and_a_step_whose_ids_are_digits_are_judged_as_any_other(): void
    {
        $pieces = $this->overItems($this->manual(), 'nodes.8.tool_calls', 'nodes.7.skipped');

        $this->assertSame([
            7 => ['list reads nodes.8.tool_calls, which only the steps of the loop 7 are given'],
            8 => ['reads nodes.7.skipped, which 7 gives when its loop has ended'],
            'end' => [
                'reads nodes.7.item, which only the steps of the loop 7 are given',
                'reads nodes.8.text, which only the steps of the loop 7 are given',
            ],
        ], $pieces['gone']);
    }

    // Fails without: a loop's item and its results typed each on its own, a loop typed through a Transform and a loop
    public function test_loops_and_transforms_that_read_each_other_are_typed_whole_in_any_order(): void
    {
        $nodes = [
            GraphTest::node('second', 'foreach', ['list' => 'nodes.first.results', 'gives' => 'nodes.short.name']),
            $this->transform('short', ['name' => ['nodes.second.item.source.name']]),
            $this->transform('few', ['links' => ['nodes.pick.structured.links', [['first' => 3]]]]),
            GraphTest::node('first', 'foreach', ['list' => 'nodes.few.links', 'gives' => 'nodes.shape.made']),
            $this->transform('shape', ['made' => ['nodes.opened.en'], 'url' => ['nodes.first.item.url']]),
            $this->transform('opened', ['en' => ['nodes.pick.structured.en']]),
            $this->agent('pick', ['output' => self::GROUPED]),
        ];
        $edges = [
            GraphTest::edge('first', 'each', 'opened'), GraphTest::edge('opened', 'out', 'shape'),
            GraphTest::edge('shape', 'out', 'first'), GraphTest::edge('first', 'done', 'second'),
            GraphTest::edge('second', 'each', 'short'), GraphTest::edge('short', 'out', 'second'),
        ];

        $forth = $this->pieces($nodes, $edges);

        $rows = fn (string $id) => array_column($forth['gives'][$id], null, 'path');
        $this->assertSame([], $forth['gone']);
        $this->assertSame('string', $rows('shape')['url']['type']);
        $this->assertSame('group', $rows('first')['results']['type']);
        $this->assertSame(['title', 'source', 'source.name'], array_column($rows('first')['results']['fields'], 'path'));
        $this->assertSame(['path' => 'results', 'type' => 'string', 'list' => true], $rows('second')['results']);
        $this->assertEquals($forth, $this->pieces(array_reverse($nodes), $edges));
    }

    // Fails without: a loop whose list is made of its own item ended, and typed the same in every order of the nodes
    public function test_a_loop_whose_list_is_read_from_its_own_item_ends_with_any(): void
    {
        $nodes = [
            GraphTest::node('loop', 'foreach', ['list' => 'nodes.t.v', 'gives' => 'nodes.t.n']),
            $this->transform('t', ['v' => ['nodes.loop.item'], 'n' => ['nodes.loop.results', [['count' => true]]]]),
            $this->transform('after', ['w' => ['nodes.loop.item', [['join' => ' ']]]]),
        ];
        $edges = [GraphTest::edge('loop', 'each', 't'), GraphTest::edge('t', 'out', 'loop')];

        $forth = $this->pieces($nodes, $edges);

        $this->assertSame(['any', 'integer', 'integer', 'integer'], array_column($forth['gives']['loop'], 'type'));
        $this->assertEquals($forth, $this->pieces(array_reverse($nodes), $edges));
    }

    // Fails without: a path the built sentence refuses said by it alone
    public function test_a_loops_path_that_is_gone_is_said_once(): void
    {
        $pieces = $this->news([], ['list' => 'nodes.gone.rows', 'gives' => 'nodes.pick_news.zzz']);

        $this->assertSame([
            'reads nodes.gone.rows, and the graph has no node gone',
            'reads nodes.pick_news.zzz, and pick_news gives no zzz',
        ], $pieces['gone']['each_item']);
    }

    // Fails without: a loop written by hand, in any shape, typed by what is sound of it and never an exception
    public function test_a_loop_of_any_shape_gives_what_is_sound_of_it(): void
    {
        $pieces = $this->pieces([
            GraphTest::node('bare', 'foreach', ['list' => ['x'], 'gives' => false]),
            GraphTest::node('own', 'foreach', ['list' => 'nodes.own.item', 'gives' => 'nodes']),
        ], [GraphTest::edge('own', 'each', 'own'), GraphTest::edge('own', 'done', 'nowhere')]);

        $this->assertSame(['item', 'number', 'skipped'], array_column($pieces['gives']['bare'], 'path'));
        $this->assertSame(
            ['own' => ['list reads nodes.own.item, which only the steps of the loop own are given']],
            $pieces['gone'],
        );
    }

    // Fails without: a type of the application's own under the name of a loop judged by what it says itself
    public function test_an_applications_own_type_named_foreach_is_judged_as_any_other(): void
    {
        $this->registry()->node(new class extends Node
        {
            public function type(): string
            {
                return 'foreach';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function gives(array $config): ?array
            {
                return [['path' => 'item', 'type' => 'string']];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        });

        $states = $this->states($this->manual(), ['nodes.h.item'], GraphTest::node('h', 'foreach'));

        $this->assertSame(['nodes.h.item' => Pieces::KNOWN], $states);
    }

    // Fails without: of() answering three empty maps for what is no graph, and nothing for a node whose id cannot be held.
    public function test_what_is_no_graph_answers_nothing()
    {
        $empty = ['gives' => [], 'states' => [], 'gone' => []];
        $this->assertSame($empty, (new Pieces($this->registry()))->of('x'));
        $this->assertSame($empty, (new Pieces($this->registry()))->of(['nodes' => 'x']));
        $this->assertArrayNotHasKey('bad id', $this->pieces([$this->manual(), GraphTest::node('bad id', 'output')])['states']);
    }
}
