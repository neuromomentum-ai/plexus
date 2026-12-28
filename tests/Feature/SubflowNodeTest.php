<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\OrderPaid;
use NeuroMomentum\Plexus\Tests\Support\ReadsStoredJson;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Versions\Pins;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** The node that calls another flow: its settings, the input it builds and the port it leaves by. */
class SubflowNodeTest extends TestCase
{
    use CallingFlow;
    use ListeningFlow;
    use ReadsStoredJson;
    use RefreshDatabase;
    use WithoutChainMigration;

    private const NAME = ['name' => 'name', 'type' => 'string'];

    private const ORDER = ['name' => 'order', 'type' => 'integer', 'required' => true];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private function node(): Node
    {
        return $this->app->make(Registry::class)->nodeType('subflow');
    }

    private function noteOf(Run $run): Step
    {
        return $run->steps()->where('node_id', 'note')->sole();
    }

    /** What the flow $calls is given by a node of this input, in a run given $given. */
    private function givenBy(array $input, array $given = [], string $calls = 'customer-note'): array
    {
        $this->thanks($input, $calls);

        return $this->calledBy($this->thank($given))->input;
    }

    /** The same names, each with a value of the same type, whatever order a database keeps them in. */
    private function assertHolds(array $expected, array $actual): void
    {
        $this->assertSame(Canonical::json($expected), Canonical::json($actual));
    }

    // Fails without: SubflowNode::uses() naming the flow and problems() passing a sound config
    public function test_a_graph_with_a_sub_flow_node_is_sound(): void
    {
        $this->customerNote();

        $caller = $this->thanks(['order' => ['path' => 'input.order']]);

        $this->assertContains('flow:customer-note', $caller->graph($this->app->make(Registry::class))->uses());
        $this->assertSame([], $this->node()->uses(['flow' => 7]));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function noFlows(): array
    {
        return [
            'absent' => [[]],
            'an empty string' => [['flow' => '']],
            'a number' => [['flow' => 7]],
            'a name with a space' => [['flow' => 'Customer Note']],
            '65 characters' => [['flow' => str_repeat('a', 65)]],
        ];
    }

    // Fails without: SubflowNode::problems() asking whether the flow is a slug
    #[DataProvider('noFlows')]
    public function test_a_flow_is_needed(array $config): void
    {
        $this->assertSame(['a sub-flow needs a flow'], $this->node()->problems($config));
    }

    // Fails without: SubflowNode::problems() telling a map from a list, with [] for an empty map
    public function test_input_is_a_map_of_names_to_values(): void
    {
        foreach (['order', ['{{ input.order }}']] as $input) {
            $this->assertSame(['input must be a map of names to values'], $this->node()->problems(['flow' => 'customer-note', 'input' => $input]));
        }
        $this->assertSame([], $this->node()->problems(['flow' => 'customer-note', 'input' => []]));
    }

    /** @return array<string, array{0: mixed, 1?: string}> an entry, and the path a problem names it by */
    public static function entriesOfNoForm(): array
    {
        return [
            'a number' => [12],
            'null' => [null],
            'an empty object' => [[]],
            'two keys' => [['path' => 'input.order', 'value' => 12]],
            'an unknown key' => [['from' => 'input.order']],
            'a path that is a number' => [['path' => 7]],
            'a path that is empty' => [['path' => '']],
            'a value of null' => [['value' => null]],
            'fields that are a list' => [['fields' => ['Hello.']]],
            'a fault inside a group' => [['fields' => ['lang' => 'en', 'title' => 12]], 'notice.title'],
        ];
    }

    // Fails without: SubflowNode::problems() naming each entry that is none of the four forms
    #[DataProvider('entriesOfNoForm')]
    public function test_an_entry_of_input_has_one_of_four_forms(mixed $entry, string $at = 'notice'): void
    {
        $sound = ['name' => 'Dear {{ input.name }}', 'order' => ['path' => 'input.order'], 'price' => ['value' => false], 'tone' => ['fields' => ['of' => ['value' => 'warm']]], 'none' => ['fields' => []]];

        $this->assertSame(
            ["input.{$at} must be a text, a path, a value or fields"],
            $this->node()->problems(['flow' => 'customer-note', 'input' => $sound + ['notice' => $entry]]),
        );
    }

    // Fails without: SubflowNode::reads() giving what stands inside a group, for the save to judge
    public function test_the_node_reads_its_texts_and_its_chosen_values_inside_a_group_too(): void
    {
        $input = ['name' => 'Dear {{ input.name }}', 'order' => ['path' => 'input.order'], 'notice' => ['fields' => ['title' => '{{ nodes.gone.title }}', 'lang' => ['path' => 'nodes.away.lang']]], 'price' => ['value' => '{{ input.price }}']];
        $this->assertSame(['input.name', 'input.order', 'nodes.gone.title', 'nodes.away.lang'], $this->node()->reads(['flow' => 'customer-note', 'input' => $input]));

        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $this->customerNote();
        $from = $this->thanks();
        $graph = $from->graph;
        $at = array_search('note', array_column($graph['nodes'], 'id'), true);
        $graph['nodes'][$at]['config']['input'] = $input;

        $this->postJson('/plexus/api/flows/paid-order-thanks/versions', ['graph' => $graph, 'from' => $from->getKey()])
            ->assertStatus(422)
            ->assertJsonPath('nodes', ['note' => ['reads nodes.gone.title, and the graph has no node gone', 'reads nodes.away.lang, and the graph has no node away']]);
    }

    /**
     * What a draft of the caller is refused for.
     *
     * @return list<string>
     */
    private function refusedFor(array $input = [], string $calls = 'customer-note'): array
    {
        try {
            $this->thanks($input, $calls);
        } catch (InvalidGraph $refused) {
            return $refused->problems();
        }

        $this->fail('The draft should have been refused.');
    }

    // Fails without: Pins::problems() naming each required field with no entry, one inside a group by its dot path, and an empty group whole
    public function test_a_draft_is_refused_for_each_required_field_with_no_entry(): void
    {
        $title = ['name' => 'title', 'type' => 'string', 'required' => true];
        $this->customerNote(['input' => [
            self::NAME, self::ORDER,
            ['name' => 'notice', 'type' => 'group', 'required' => true, 'fields' => [$title, ['name' => 'lang', 'type' => 'string']]],
            ['name' => 'aside', 'type' => 'group', 'fields' => [$title]],
        ]]);

        $this->assertSame(['note: the input of customer-note needs order', 'note: the input of customer-note needs notice'], $this->refusedFor());
        $this->assertSame(
            ['note: the input of customer-note needs order', 'note: the input of customer-note needs notice.title'],
            $this->refusedFor(['notice' => ['fields' => ['lang' => 'en']]]),
        );
        // A run leaves out a group with nothing in it, so it counts as no entry.
        $empty = ['fields' => ['title' => ['fields' => []]]];
        $this->assertSame(
            ['note: the input of customer-note needs order', 'note: the input of customer-note needs notice'],
            $this->refusedFor(['notice' => $empty, 'aside' => ['fields' => []]]),
        );
        $this->assertSame(1, $this->thanks(['order' => 'seven', 'notice' => ['path' => 'input.notice']])->number);
    }

    // Fails without: Pins::problems() saying that the slug is no flow's
    public function test_a_draft_is_refused_for_a_flow_that_is_not_here(): void
    {
        $this->assertSame(['note: no flow here is named customer-note'], $this->refusedFor());
    }

    // Fails without: a flow that was not found looked for again by the next draft, as an import after a refused one asks it
    public function test_a_called_flow_made_after_a_refused_draft_is_found(): void
    {
        $this->refusedFor();
        Flow::create(['slug' => 'customer-note', 'name' => 'Customer note']);

        $this->assertSame(['note: the flow customer-note has no active version to call'], $this->refusedFor());
    }

    // Fails without: Pins::problems() telling a flow with no active version from one that is not here
    public function test_a_draft_is_refused_for_a_flow_that_has_no_active_version(): void
    {
        Flow::create(['slug' => 'customer-note', 'name' => 'Customer note']);

        $this->assertSame(['note: the flow customer-note has no active version to call'], $this->refusedFor());
    }

    // Fails without: the flow the draft is of asked before what its active version needs
    public function test_a_draft_is_refused_for_a_flow_that_is_the_flow_itself(): void
    {
        $this->activated('paid-order-thanks', [['id' => 'start', 'type' => 'trigger.manual', 'config' => ['input' => [self::ORDER]]]], []);

        $this->assertSame(['note: a flow cannot call itself'], $this->refusedFor(calls: 'paid-order-thanks'));
    }

    // Fails without: the called version's graph read by the types and tools registered here
    public function test_a_draft_is_refused_for_a_flow_whose_active_version_cannot_be_run_here(): void
    {
        $this->app->make(Registry::class)->tool('lookup', LookupTool::class);
        $this->activated('customer-note', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'look', 'type' => 'tool', 'config' => ['tool' => 'lookup']],
        ], [['from' => 'start', 'port' => 'out', 'to' => 'look']]);

        $this->app->forgetInstance(Registry::class);
        $this->app->forgetScopedInstances();

        $this->assertSame(['note: version 1 of customer-note cannot be run by this application'], $this->refusedFor());
    }

    // Fails without: whatever a host's node type throws taken for a version this application cannot run
    public function test_a_called_version_whose_node_type_throws_is_a_problem_at_the_check(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $this->customerNote();
        $from = $this->thanks();
        $this->app->make(Registry::class)->node($this->throwing('writes', true));
        // Read afresh, as the next request does.
        $this->app->forgetScopedInstances();

        $nodes = $this->postJson('/plexus/api/graphs/check', ['graph' => $from->graph, 'from' => $from->getKey()])->assertOk()->json('graph.nodes');

        $this->assertSame(['version 1 of customer-note cannot be run by this application'], array_column($nodes, 'problems', 'id')['note']);
    }

    // Fails without: Listener::migrated() asked before the called flow is looked for
    public function test_a_draft_is_refused_for_a_flow_where_the_migration_has_not_run(): void
    {
        $this->withoutChainMigration(fn () => $this->assertSame(['note: a sub-flow cannot be used here yet: run the migrations'], $this->refusedFor()));
    }

    // Fails without: Pins::problems() asked by the canvas's check and by the store, of raw nodes too
    public function test_the_canvas_check_and_the_store_say_the_same_problems(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $this->customerNote(['input' => [self::ORDER]]);
        $from = $this->thanks(['order' => 'seven']);
        $calls = fn (string $id, mixed $config) => ['id' => $id, 'type' => 'subflow', 'config' => $config];
        $graph = ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            $calls('7', ['flow' => 'customer-note']),
            $calls('itself', ['flow' => 'paid-order-thanks']),
            $calls('nobody', ['flow' => 'nobody']),
            $calls('nothing', ['flow' => 'Customer Note', 'input' => 'order']),
            $calls('listed', ['flow' => 'customer-note', 'input' => ['seven']]),
            $calls('unread', 'customer-note'),
        ], 'edges' => array_map(fn (string $to) => ['from' => 'start', 'port' => 'out', 'to' => $to], ['7', 'itself', 'nobody', 'nothing', 'listed', 'unread'])];
        $body = ['graph' => $graph, 'from' => $from->getKey()];

        $checked = $this->postJson('/plexus/api/graphs/check', $body)->assertOk()->assertJsonPath('valid', false)->json('graph.nodes');
        $stored = $this->postJson('/plexus/api/flows/paid-order-thanks/versions', $body)->assertStatus(422)->json('nodes');

        $this->assertEquals(array_filter(array_column($checked, 'problems', 'id')), $stored);
        $this->assertSame(
            [['the input of customer-note needs order'], ['a flow cannot call itself'], ['no flow here is named nobody']],
            [$stored['7'], $stored['itself'], $stored['nobody']],
        );
        $this->assertSame(['input must be a map of names to values'], $stored['listed']);
    }

    // Fails without: Pins::returns() asked by a version's page, the canvas's check, a save and an import
    public function test_what_the_node_gives_is_what_the_version_it_calls_returns(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        // A flow of a trigger alone returns the fields its trigger names.
        $returning = fn (array $fields) => $this->activated('customer-note', [['id' => 'start', 'type' => 'trigger.manual', 'config' => ['input' => $fields]]], []);
        $gives = fn (array $nodes) => array_column($nodes, 'gives', 'id')['note'];
        $rows = fn (array $output) => [['path' => 'run', 'type' => 'integer'], ...$output, ['path' => 'failure', 'type' => 'string'], ['path' => 'error', 'type' => 'string']];
        $own = [['path' => 'output.ended_at', 'type' => 'string'], ['path' => 'output.route', 'type' => 'group', 'list' => true]];

        $returning([['name' => 'tags', 'type' => 'string', 'list' => true], ['name' => 'notice', 'type' => 'group', 'fields' => [['name' => 'title', 'type' => 'string']]]]);
        $caller = $this->thanks();
        $body = ['graph' => $caller->graph, 'from' => $caller->getKey()];
        $pinned = $rows([
            ['path' => 'output', 'type' => 'group'],
            ['path' => 'output.tags', 'type' => 'string', 'list' => true],
            ['path' => 'output.notice', 'type' => 'group'],
            ['path' => 'output.notice.title', 'type' => 'string'],
            ...$own,
        ]);
        $gone = 'reads nodes.note.output.text, and note gives no output.text';

        $this->assertSame($pinned, $gives($this->getJson("/plexus/api/versions/{$caller->getKey()}")->assertOk()->json('version.graph.nodes')));
        $this->postJson('/plexus/api/flows/paid-order-thanks/versions', $body)->assertStatus(422)->assertJsonPath('nodes.thanked', [$gone]);
        $portable = $this->app->make(Portable::class);
        $this->assertSame(["thanked {$gone}."], $portable->importReport($portable->export($caller))[2]);

        $returning([['name' => 'text', 'type' => 'string']]);

        $checked = $this->postJson('/plexus/api/graphs/check', $body)->assertOk()->assertJsonPath('valid', true)->json('graph.nodes');
        $this->assertSame($rows([['path' => 'output', 'type' => 'group'], ['path' => 'output.text', 'type' => 'string'], ...$own]), $gives($checked));
        $this->assertSame($pinned, $gives($this->getJson("/plexus/api/versions/{$caller->getKey()}")->json('version.graph.nodes')));

        $this->customerNote();

        $checked = $this->postJson('/plexus/api/graphs/check', $body)->assertOk()->json('graph.nodes');
        $this->assertSame($rows([['path' => 'output', 'type' => 'any']]), $gives($checked));
        $this->postJson('/plexus/api/flows/paid-order-thanks/versions', $body)->assertStatus(201);
    }

    // Fails without: the called flows' versions read together, by the check and by a stored version's page, and so the flows whose ends start them
    #[TestWith([false])]
    #[TestWith([true])]
    public function test_the_check_and_a_versions_page_ask_no_more_for_eight_called_flows_than_for_one(bool $atAnEnd): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $asked = [];
        foreach ([1, 8] as $many) {
            $nodes = [['id' => 'start', 'type' => 'trigger.manual']];
            foreach (range(1, $many) as $n) {
                $slug = "called-{$many}-{$n}";
                $start = ['id' => 'start', 'type' => 'trigger.manual', 'config' => ['input' => [self::NAME]]];
                if ($atAnEnd) {
                    $this->activated("ending-{$slug}", [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'Done.']]], [['from' => 'start', 'port' => 'out', 'to' => 'end']]);
                    $start = ['id' => 'start', 'type' => 'trigger.flow', 'config' => ['flow' => "ending-{$slug}", 'on' => ['done'], 'fields' => ['text']]];
                }
                $this->activated($slug, [$start], []);
                $nodes[] = ['id' => "call-{$n}", 'type' => 'subflow', 'config' => ['flow' => $slug]];
            }
            $edges = array_map(fn (int $n) => ['from' => $nodes[$n - 1]['id'], 'port' => 'out', 'to' => $nodes[$n]['id']], range(1, $many));
            $caller = $this->activated("caller-{$many}", $nodes, $edges);

            foreach ([
                'check' => fn () => $this->postJson('/plexus/api/graphs/check', ['graph' => $caller->graph, 'from' => $caller->getKey()])->assertJsonPath('valid', true),
                'page' => fn () => $this->getJson("/plexus/api/versions/{$caller->getKey()}")->assertOk(),
            ] as $which => $ask) {
                // Read afresh, as the next request does.
                $this->app->forgetScopedInstances();
                $asked[$which][] = count($this->statementsOf($ask));
            }
        }

        $this->assertSame(array_map(fn (array $counts) => [$counts[0], $counts[0]], $asked), $asked);
    }

    // Fails without: SubflowNode::run() building each of the four forms, a chosen value with its own type
    public function test_the_input_is_given_typed(): void
    {
        $this->customerNote(['input' => [
            self::NAME, self::ORDER,
            ['name' => 'paid', 'type' => 'boolean'],
            ['name' => 'tags', 'type' => 'string', 'list' => true],
            ['name' => 'price', 'type' => 'number'],
            ['name' => 'notice', 'type' => 'group', 'fields' => [['name' => 'title', 'type' => 'string'], ['name' => 'number', 'type' => 'integer']]],
        ]]);

        $given = $this->givenBy([
            'name' => 'Dear {{ input.name }}, order {{ input.order }}',
            'order' => ['path' => 'input.order'],
            'paid' => ['path' => 'input.paid'],
            'tags' => ['path' => 'input.tags'],
            'price' => ['value' => 12.5],
            'notice' => ['fields' => ['title' => 'For {{ input.name }}', 'number' => ['path' => 'input.order']]],
        ], ['name' => 'Ann', 'order' => 7, 'paid' => false, 'tags' => ['new', 'big']]);

        $this->assertHolds([
            'name' => 'Dear Ann, order 7', 'order' => 7, 'paid' => false, 'tags' => ['new', 'big'], 'price' => 12.5,
            'notice' => ['title' => 'For Ann', 'number' => 7],
        ], $given);
    }

    // Fails without: Template::text() written for a value chosen for a text, at the top and inside a group
    public function test_a_text_field_takes_any_chosen_value_as_a_template_writes_it(): void
    {
        $this->customerNote(['input' => [self::NAME, ['name' => 'price', 'type' => 'string'], ['name' => 'notice', 'type' => 'group', 'fields' => [['name' => 'tags', 'type' => 'string']]]]]);

        $given = $this->givenBy(
            ['name' => ['path' => 'input.paid'], 'price' => ['path' => 'input.price'], 'notice' => ['fields' => ['tags' => ['path' => 'input.tags']]]],
            ['paid' => true, 'price' => 12.5, 'tags' => ['new', 'big']],
        );

        $this->assertHolds(['name' => 'true', 'price' => '12.5', 'notice' => ['tags' => '["new","big"]']], $given);
    }

    // Fails without: an entry that gives nothing left out, and a group none of whose fields gives anything
    public function test_a_chosen_value_that_is_nothing_is_left_out(): void
    {
        $this->customerNote();
        $nothing = ['path' => 'input.nothing'];

        $given = $this->givenBy(['order' => $nothing, 'notice' => ['fields' => ['title' => $nothing]], 'note' => ['fields' => ['title' => $nothing, 'lang' => 'en']]]);

        $this->assertHolds(['note' => ['lang' => 'en']], $given);
    }

    // Fails without: a value given as it is read where the called version names no field for it, but for a text of its own
    public function test_a_field_the_version_does_not_name_is_still_given(): void
    {
        $this->customerNote(['input' => [self::NAME]]);
        $entries = ['order' => ['path' => 'input.order'], 'text' => ['path' => 'input.order'], 'notice' => ['path' => 'input.notice']];
        $run = ['order' => 7, 'notice' => ['name' => 7]];
        $this->assertHolds(['order' => 7, 'text' => 7, 'notice' => ['name' => 7]], $this->givenBy($entries, $run));

        $this->customerNote();
        $this->assertHolds(['order' => 7, 'text' => '7', 'notice' => ['name' => 7]], $this->givenBy($entries, $run));
    }

    /** @return array<string, array{0: string|array{path: string}}> */
    public static function emptyTexts(): array
    {
        return ['a text that renders to nothing' => ['{{ input.nothing }}'], 'a chosen empty text' => [['path' => 'input.empty']]];
    }

    // Fails without: an empty text left out, which the check alone would let pass
    #[DataProvider('emptyTexts')]
    public function test_a_text_that_comes_out_empty_is_left_out(string|array $entry): void
    {
        $this->customerNote(['input' => [self::NAME]]);
        $this->assertSame([], $this->givenBy(['name' => $entry], ['empty' => '']));

        $this->customerNote(['input' => [self::NAME + ['required' => true]]]);
        $this->thanks(['name' => $entry]);
        $this->assertSame('name is required', $this->noteOf($this->thank(['empty' => '']))->output['error']);
    }

    // Fails without: a chat flow's own text kept where its trigger names fields, and a value chosen for it written as a text
    public function test_a_chat_flows_own_text_is_given_though_empty(): void
    {
        $this->customerNote(['input' => [self::NAME]], trigger: 'trigger.chat');

        $this->assertSame(['text' => ''], $this->givenBy(['text' => '{{ input.nothing }}', 'name' => '{{ input.nothing }}']));
        $this->assertSame(['text' => '7'], $this->givenBy(['text' => ['path' => 'input.order']], ['order' => 7]));
    }

    // Fails without: the port refused, with the check's sentences, for a call whose input does not fit
    public function test_the_caller_goes_on_by_refused_when_its_input_does_not_fit(): void
    {
        $this->customerNote(['input' => [self::ORDER]]);
        $this->thanks(['order' => ['path' => 'input.order']]);

        $run = $this->thank(['order' => 'seven']);

        $called = $this->calledBy($run);
        $step = $this->noteOf($run);
        $this->assertSame(['done', 'refused', 'refused'], [$run->status, $called->status, $step->port]);
        $this->assertHolds(['run' => $called->getKey(), 'failure' => 'input', 'error' => 'order must be a whole number'], $step->output);
    }

    /** @return array<string, array{0: Closure(self): string, 1: array<string, mixed>, 2: array<string, mixed>}> the flow called, the node's input, what the flow is given */
    public static function sources(): array
    {
        $order = ['path' => 'input.order'];

        return [
            'a record' => [
                fn (self $test) => $test->listening(fields: ['id' => 'integer', 'status' => 'string', 'total' => 'number'])->slug,
                ['record' => 'another', 'event' => 'created', 'key' => $order, 'fields' => ['fields' => ['id' => $order, 'status' => $order]], 'changed' => ['path' => 'input.changed']],
                ['record' => 'orders', 'event' => 'created', 'key' => '7', 'fields' => ['id' => 7, 'status' => '7'], 'changed' => ['status']],
            ],
            'an event' => [
                function (self $test): string {
                    $slug = $test->listeningToEvent()->slug;
                    $test->app->make(Registry::class)->event('order-paid', OrderPaid::class, fn () => [], holds: ['order' => 'string', 'total' => 'number']);

                    return $slug;
                },
                ['fields' => ['fields' => ['order' => $order, 'total' => $order]]],
                ['event' => 'order-paid', 'fields' => ['order' => '7', 'total' => 7]],
            ],
            "a flow's end" => [
                function (self $test): string {
                    $id = ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'count' => ['type' => 'integer']]];
                    $test->activated('orders', [
                        ['id' => 'start', 'type' => 'trigger.manual'],
                        ['id' => 'sort', 'type' => 'agent', 'config' => ['instructions' => 'Sort it.', 'output' => ['type' => 'object', 'properties' => ['order' => $id]]]],
                    ], [['from' => 'start', 'port' => 'out', 'to' => 'sort']]);

                    return $test->listeningToFlow('orders', fields: ['structured.order.id', 'structured.order.count'])->slug;
                },
                ['run' => $order, 'status' => 'done', 'failure' => $order, 'fields' => ['fields' => ['structured' => ['fields' => ['order' => ['fields' => ['id' => $order, 'count' => $order]]]]]]],
                ['flow' => 'orders', 'run' => 7, 'status' => 'done', 'failure' => '7', 'fields' => ['structured' => ['order' => ['id' => '7', 'count' => 7]]]],
            ],
            'a mail' => [
                fn (self $test) => $test->listeningToMail()->slug,
                ['mailbox' => 'another', 'fields' => ['fields' => ['from' => $order, 'subject' => '{{ input.nothing }}']]],
                ['mailbox' => 'support', 'fields' => ['from' => '7']],
            ],
        ];
    }

    // Fails without: the source's name put in by the node under the row's key, and the types of what it gives read from its trigger
    #[DataProvider('sources')]
    public function test_a_called_flow_that_starts_at_a_record_or_an_event_is_given_its_name(Closure $called, array $input, array $expected): void
    {
        $this->assertHolds($expected, $this->givenBy($input, ['order' => 7, 'changed' => ['status']], $called($this)));
    }

    // Fails without: a graph's problems asked of the node's settings alone, with nothing read of the called flow
    public function test_a_stored_version_is_read_and_run_whatever_becomes_of_the_called_flow(): void
    {
        $this->customerNote();
        $caller = $this->thanks();
        $this->customerNote(['input' => [self::ORDER]]);
        $this->assertSame('done', $this->thank()->status);

        DB::table('plexus_flows')->where('slug', 'customer-note')->delete();
        $this->app->forgetScopedInstances();

        $this->assertCount(5, $caller->fresh()->graph($this->app->make(Registry::class))->nodes());
        $run = $this->thank();
        $this->assertSame(['start', 'note'], $run->steps()->orderBy('sequence')->pluck('node_id')->all());
        $this->assertSame('RuntimeException: The version of customer-note this node calls is no longer stored.', $this->noteOf($run)->error);
    }

    // Fails without: the caller's slug read by a query, where its version was read together with others
    public function test_a_caller_read_together_with_others_still_calls(): void
    {
        $this->customerNote();
        $this->thanks();
        $outer = $this->activated('outer', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'paid-order-thanks']],
            ['id' => 'again', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']],
        ], [['from' => 'start', 'port' => 'out', 'to' => 'note'], ['from' => 'note', 'port' => 'out', 'to' => 'again']]);

        $this->app->forgetScopedInstances();
        Model::preventLazyLoading();
        try {
            $this->app->make(Pins::class)->know([$outer]);
            $run = $this->app->make(Plexus::class)->run('outer', []);
        } finally {
            Model::preventLazyLoading(false);
        }

        $this->assertSame(['out', 'Dear Ann.'], [$this->noteOf($run)->port, $this->noteOf($run)->output['output']['text']]);
    }

    // Fails without: SubflowNode::run() playing the pinned version and answering its run and output by out, with no cost of its own
    public function test_the_caller_goes_on_by_out_with_the_called_runs_output_and_id(): void
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $spends = fn (int $tokens) => fn () => new Outcome('out', ['text' => 'Dear Ann.'], new Usage('anthropic', 'm1', $tokens));
        $this->customerNote(does: $spends(100_000));
        $this->thanks(['order' => ['path' => 'input.order']], looks: $spends(200_000));

        $run = $this->thank(['order' => 7]);

        $called = $this->calledBy($run);
        $step = $this->noteOf($run);
        $this->assertSame(['subflow', 'out', ['input' => ['order' => 7]], null], [$step->type, $step->port, $step->input, $step->cost_usd]);
        $this->assertHolds(['run' => $called->getKey(), 'output' => $called->output], $step->output);
        $this->assertSame(['Dear Ann.', '0.200000', '0.100000'], [$run->output['text'], $run->fresh()->cost_usd, $called->cost_usd]);
        $this->assertSame([2, 'flow:paid-order-thanks'], [Run::query()->count(), $called->caller]);
    }

    // Fails without: the port failed, with the called run's failure and error
    public function test_the_caller_goes_on_by_failed_when_the_called_run_fails(): void
    {
        $this->customerNote(does: fn () => throw new \RuntimeException('No paper.'));
        $this->thanks();

        $run = $this->thank();

        $step = $this->noteOf($run);
        $this->assertSame(['failed', 'It failed.'], [$step->port, $run->output['text']]);
        $this->assertHolds(['run' => $this->calledBy($run)->getKey(), 'failure' => 'node', 'error' => 'RuntimeException: No paper.'], $step->output);
    }

    // Fails without: a run a step of the type `fail` ended read as one that failed, with its `ended` and its message
    public function test_the_caller_goes_on_by_failed_when_the_called_flow_ends_by_fail(): void
    {
        $this->activated('customer-note', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'stop', 'type' => 'fail', 'config' => ['message' => 'No paper.']],
        ], [['from' => 'start', 'port' => 'out', 'to' => 'stop']]);
        $this->thanks();

        $run = $this->thank();

        $step = $this->noteOf($run);
        $this->assertSame(['failed', 'It failed.'], [$step->port, $run->output['text']]);
        $this->assertHolds(['run' => $this->calledBy($run)->getKey(), 'failure' => 'ended', 'error' => 'No paper.'], $step->output);
    }

    // Fails without: the port refused, with the fence that refused and what its flow says of it
    public function test_the_caller_goes_on_by_refused_when_the_called_flows_fences_refuse(): void
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $this->customerNote(
            does: fn () => new Outcome('out', ['text' => 'Dear Ann.'], new Usage('anthropic', 'm1', 100_000)),
            settings: ['budget' => ['day' => 0.1, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0], 'refused' => ['budget' => 'Come back tomorrow.']],
        );
        $this->thanks();
        $this->assertSame('out', $this->noteOf($this->thank())->port);

        $run = $this->thank();

        $step = $this->noteOf($run);
        $this->assertSame(['refused', 'It was refused.'], [$step->port, $run->output['text']]);
        $this->assertHolds(['run' => $this->calledBy($run)->getKey(), 'failure' => 'budget', 'error' => 'Come back tomorrow.'], $step->output);
    }

    // Fails without: the version found by the caller's pin, not by what is active
    public function test_the_node_calls_the_version_it_pinned_after_another_is_activated(): void
    {
        $pinned = $this->customerNote();
        $this->thanks();
        $this->customerNote(['input' => [self::NAME]]);

        $this->assertSame($pinned->getKey(), $this->calledBy($this->thank())->version_id);
    }

    // Fails without: SubflowNode::run() saying which flow's version is gone
    public function test_a_pinned_version_that_is_gone_fails_the_step_naming_the_flow(): void
    {
        $pinned = $this->customerNote();
        $this->thanks();
        $this->customerNote(['input' => [self::NAME]]);
        // Past the model, which keeps a version that is called.
        Version::query()->whereKey($pinned->getKey())->delete();

        $run = $this->thank();

        $this->assertSame(['failed', 'node'], [$run->status, $run->failure]);
        $this->assertSame('RuntimeException: The version of customer-note this node calls is no longer stored.', $this->noteOf($run)->error);
    }

    // Fails without: a flow of a chat trigger let call another inside a turn
    public function test_a_turn_of_a_chat_flow_that_calls_a_flow_answers_from_the_called_runs_output(): void
    {
        $this->customerNote();
        $caller = $this->thanks(trigger: 'trigger.chat');
        $thread = Thread::query()->create(['flow_id' => $caller->flow_id]);

        $turn = $this->app->make(Plexus::class)->run('paid-order-thanks', ['text' => 'Hello.'], $thread);

        $this->assertSame(['Dear Ann.', $thread->getKey(), null], [$turn->output['text'], $turn->thread_id, $this->calledBy($turn)->thread_id]);
    }

    /** @return array<string, array{0: string, 1: array<string, mixed>}> each trigger type and a config of it */
    public static function triggers(): array
    {
        return [
            'trigger.chat' => ['trigger.chat', []],
            'trigger.event' => ['trigger.event', ['event' => 'order-paid']],
            'trigger.flow' => ['trigger.flow', ['flow' => 'orders', 'on' => ['done']]],
            'trigger.mail' => ['trigger.mail', ['mailbox' => 'support']],
            'trigger.manual' => ['trigger.manual', []],
            'trigger.record' => ['trigger.record', ['record' => 'orders', 'on' => ['created']]],
            'trigger.schedule' => ['trigger.schedule', []],
            'trigger.webhook' => ['trigger.webhook', []],
        ];
    }

    // Fails without: a called version played whatever type its trigger is, on no thread
    #[DataProvider('triggers')]
    public function test_any_flow_can_be_called_whatever_its_trigger(string $trigger, array $config): void
    {
        $registry = $this->app->make(Registry::class);
        $types = array_values(array_filter($registry->types(), fn (string $type) => $registry->nodeType($type)->trigger()));
        sort($types);
        $this->assertSame($types, array_keys(self::triggers()));
        $registry->record('orders', Order::class, ['id']);
        $registry->event('order-paid', OrderPaid::class, fn () => []);
        $registry->mailbox('support');
        $this->customerNote($config, trigger: $trigger);
        $this->thanks(['text' => 'Hello.']);

        $run = $this->thank();

        $this->assertSame(['Dear Ann.', null, 0], [$run->output['text'], $this->calledBy($run)->thread_id, Thread::query()->count()]);
    }

    /** A version of the flow $slug that calls the flow $calls: drafted, neither evaluated nor active. */
    private function calling(string $calls, string $slug = 'paid-order-thanks', string $trigger = 'trigger.manual'): Version
    {
        return Version::draft(Flow::query()->firstOrCreate(['slug' => $slug], ['name' => 'Paid order thanks']), Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => $trigger], ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => $calls]]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'note']],
        ], $this->app->make(Registry::class)));
    }

    /** The flow `customer-note` with an active version whose only node after its trigger is an agent. */
    private function writingNote(array $config = []): Version
    {
        return $this->activated('customer-note', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'write', 'type' => 'agent', 'config' => ['instructions' => 'Write.', 'prompt' => 'Go.'] + $config],
        ], [['from' => 'start', 'port' => 'out', 'to' => 'write']]);
    }

    // Fails without: the gate, the version's page and "Run now" asking Reach what the called version calls
    public function test_a_caller_of_a_flow_that_calls_a_model_needs_a_passed_evaluation(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->writingNote();
        $caller = $this->calling('customer-note');

        $this->assertSame('Version 1 of Customer-note, which it calls, calls a model, so this version needs a passed evaluation.', $caller->whyNotActivatableAsStored());
        $this->getJson("/plexus/api/versions/{$caller->getKey()}")->assertJsonPath('version.calls_model', true)->assertJsonPath('version.why_not_activatable', $caller->whyNotActivatableAsStored());

        $caller->update(['state' => 'passed', 'passed_at' => now()]);
        $caller->activate();
        $this->assertSame('active', $caller->state);
        $this->assertTrue($this->app->make(RunNow::class)->read($caller->flow->fresh(), null)['calls_model']);
    }

    // Fails without: the gate refusing where a called version cannot be read and no model is found, and calls_model left unknown
    public function test_a_caller_of_a_version_that_cannot_be_read_is_not_activated(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $fades = function (bool $throws): void {
            $this->app->make(Registry::class)->node($this->throwing('fades', $throws));
            // Read afresh, as the next request does.
            $this->app->forgetScopedInstances();
        };
        $fades(false);
        $start = ['id' => 'start', 'type' => 'trigger.manual'];
        $write = ['id' => 'write', 'type' => 'agent', 'config' => ['instructions' => 'Write.', 'prompt' => 'Go.']];
        $line = [['from' => 'start', 'port' => 'out', 'to' => 'write'], ['from' => 'write', 'port' => 'out', 'to' => 'next']];
        $this->activated('customer-note', [$start, $write, ['id' => 'next', 'type' => 'fades']], $line);
        $this->activated('letter', [$start, $write, ['id' => 'next', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']]], $line);
        $caller = $this->calling('customer-note');
        $page = fn () => $this->getJson("/plexus/api/versions/{$caller->getKey()}")->assertOk()->json('version');
        $model = fn (string $name) => "Version 1 of {$name}, which it calls, calls a model, so this version needs a passed evaluation.";

        $fades(true);
        $unread = $page();
        $this->assertSame([null, 'Version 1 of Customer-note cannot be run by this application.'], [$unread['calls_model'], $unread['why_not_activatable']]);
        // A model found by the way comes first.
        $this->assertSame($model('Letter'), $this->calling('letter', 'office')->whyNotActivatable());

        $fades(false);
        $this->assertSame($model('Customer-note'), $caller->whyNotActivatable());
    }

    // Fails without: the gate passing over a called version that calls no model
    public function test_a_caller_of_a_flow_that_calls_no_model_activates_without_one(): void
    {
        $this->customerNote();
        $caller = $this->calling('customer-note');

        $caller->activate();

        $this->assertSame('active', $caller->state);
        $this->assertFalse($this->app->make(RunNow::class)->read($caller->flow->fresh(), null)['calls_model']);
    }

    // Fails without: VersionResource::summaries() having Pins read what the whole list calls
    public function test_the_list_of_versions_asks_no_more_for_forty_that_call_than_for_ten(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $asked = [];
        foreach ([10, 40] as $many) {
            foreach (range(1, $many) as $n) {
                $this->activated("called-{$many}-{$n}", [['id' => 'start', 'type' => 'trigger.manual']], []);
                $this->calling("called-{$many}-{$n}", "caller-{$many}");
            }
            // Read afresh, as the next request does.
            $this->app->forgetScopedInstances();
            $asked[] = count($this->statementsOf(fn () => $this->getJson("/plexus/api/flows/caller-{$many}/versions")->assertOk()->assertJsonCount($many, 'versions')));
        }

        $this->assertSame($asked[0], $asked[1]);
    }

    // Fails without: Estimate::unpriced() asking Reach for the models of the versions called, a node with none named by its flow
    public function test_an_unpriced_model_of_a_called_version_stops_the_evaluation_before_it_starts(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        config(['plexus.prices' => []]);
        $this->writingNote(['model' => 'm1']);
        $caller = $this->calling('customer-note');
        $this->app->make(Plexus::class)->cases('paid-order-thanks', [
            'runs' => 1,
            'groups' => ['thanking' => ['kind' => 'quality']],
            'cases' => [['id' => 'one', 'group' => 'thanking', 'turns' => ['Thank Ann.'], 'checks' => [['use' => 'ends_at', 'node' => 'note']], 'good' => [['text' => 'Dear Ann.', 'ended_at' => 'note']], 'bad' => [['text' => '', 'ended_at' => 'start']]]],
        ]);
        $estimate = fn (Version $of) => $this->getJson("/plexus/api/versions/{$of->getKey()}/evaluation-estimate")->assertOk();

        $estimate($caller)->assertJsonPath('refusal', 'Give these models a price on the Settings page or in config/plexus.php first.')->assertJsonPath('unpriced', ['m1']);

        $this->writingNote();
        $estimate($this->calling('customer-note'))->assertJsonPath('unpriced', ['node write of customer-note, which names no model']);
    }

    // Fails without: Pins::problems() asking Reach, for a chat flow, whether the called version waits, itself or deeper
    public function test_a_chat_flow_may_not_call_a_version_that_waits(): void
    {
        $approval = ['id' => 'review', 'type' => 'approval', 'config' => ['question' => 'Send it?', 'show' => 'Dear Ann.', 'limit' => '1 day']];
        // A required field with no entry is not said beside it: only the first that holds is.
        $this->activated('customer-note', [['id' => 'start', 'type' => 'trigger.manual', 'config' => ['input' => [self::ORDER]]], $approval], [['from' => 'start', 'port' => 'out', 'to' => 'review']]);
        $this->activated('later', [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'wait', 'type' => 'delay', 'config' => ['for' => '2 hours']]], [['from' => 'start', 'port' => 'out', 'to' => 'wait']]);
        $this->calling('later', 'letter')->activate();
        $this->activated('plain', [['id' => 'start', 'type' => 'trigger.manual']], []);

        $this->assertSame(['note: a flow with a chat trigger may call no version that waits, and version 1 of customer-note holds a node that waits'], $this->chatRefusedFor('customer-note'));
        $this->assertSame(['note: a flow with a chat trigger may call no version that waits, and version 1 of letter calls a version that waits'], $this->chatRefusedFor('letter'));
        $this->assertSame([], $this->chatRefusedFor('plain'));
        $this->assertSame(1, $this->calling('letter', 'office')->number);
    }

    // Fails without: a chat draft refused for a version deeper than the one it calls that cannot be read, named by its own number, a wait said first
    public function test_a_chat_flow_may_not_call_a_version_that_calls_one_that_cannot_be_read(): void
    {
        $this->app->make(Registry::class)->node($this->throwing('fades', false));
        $start = ['id' => 'start', 'type' => 'trigger.manual'];
        $this->activated('customer-note', [$start], []);
        $this->activated('customer-note', [$start, ['id' => 'fade', 'type' => 'fades']], [['from' => 'start', 'port' => 'out', 'to' => 'fade']]);
        $this->calling('customer-note', 'letter')->activate();
        $this->activated('later', [$start, ['id' => 'wait', 'type' => 'delay', 'config' => ['for' => '2 hours']], ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']]], [['from' => 'start', 'port' => 'out', 'to' => 'wait'], ['from' => 'wait', 'port' => 'out', 'to' => 'note']]);
        $this->app->make(Registry::class)->node($this->throwing('fades', true));
        // Read afresh, as the next request does.
        $this->app->forgetScopedInstances();

        $this->assertSame(['note: version 2 of customer-note cannot be run by this application'], $this->chatRefusedFor('letter'));
        $this->assertSame(['note: a flow with a chat trigger may call no version that waits, and version 1 of later holds a node that waits'], $this->chatRefusedFor('later'));
        // A flow no chat starts is asked of the version it calls alone.
        $this->assertSame(1, $this->calling('letter', 'office')->number);
    }

    // Fails without: Reach::whole() following no call of a version that cannot be read, the one called directly too
    public function test_a_chat_flow_is_told_of_a_called_version_that_cannot_be_read_whatever_that_version_calls(): void
    {
        $this->app->make(Registry::class)->node($this->throwing('fades', false));
        $start = ['id' => 'start', 'type' => 'trigger.manual'];
        $this->activated('later', [$start, ['id' => 'wait', 'type' => 'delay', 'config' => ['for' => '2 hours']]], [['from' => 'start', 'port' => 'out', 'to' => 'wait']]);
        $this->activated('customer-note', [$start, ['id' => 'fade', 'type' => 'fades'], ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'later']]], [['from' => 'start', 'port' => 'out', 'to' => 'fade'], ['from' => 'fade', 'port' => 'out', 'to' => 'note']]);
        $this->app->make(Registry::class)->node($this->throwing('fades', true));
        // Read afresh, as the next request does.
        $this->app->forgetScopedInstances();

        $this->assertSame(['note: version 1 of customer-note cannot be run by this application'], $this->chatRefusedFor('customer-note'));
    }

    /**
     * What a draft of a flow that starts at a chat and calls $calls is refused for.
     *
     * @return list<string>
     */
    private function chatRefusedFor(string $calls): array
    {
        try {
            $this->calling($calls, 'support', 'trigger.chat');
        } catch (InvalidGraph $error) {
            return $error->problems();
        }

        return [];
    }
}
