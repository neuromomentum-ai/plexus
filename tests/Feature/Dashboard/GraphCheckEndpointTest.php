<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\LoopedGraph;
use NeuroMomentum\Plexus\Tests\Support\QuietTool;
use NeuroMomentum\Plexus\Tests\Support\WatchesTheLibrary;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class GraphCheckEndpointTest extends TestCase
{
    use CallingFlow;
    use LoopedGraph;
    use RefreshDatabase;
    use WatchesTheLibrary;
    use WithoutSkillsMigration;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private function open(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
    }

    private function fixture(string $name): array
    {
        return json_decode(file_get_contents(__DIR__."/../../fixtures/{$name}.json"), true);
    }

    private function version(string $name = 'decide'): Version
    {
        return $this->app->make(Plexus::class)->import($this->fixture($name));
    }

    private function check(string $body, string $type = 'application/json')
    {
        return $this->call('POST', '/plexus/api/graphs/check', [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    private function checkGraph(array $graph, array $more = [])
    {
        return $this->check(json_encode(['graph' => $graph] + $more));
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table */
    private function rows(): array
    {
        $tables = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_'))->sort()->values();

        return $tables->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    private function graphOf(string $name = 'decide'): array
    {
        return $this->fixture($name)['version']['graph'];
    }

    public function test_a_sound_graph_is_valid_and_each_node_has_its_ports(): void
    {
        $this->open();

        $response = $this->checkGraph($this->graphOf())->assertOk();

        $response->assertJsonPath('valid', true)->assertJsonPath('problems', []);
        $nodes = collect($response->json('graph.nodes'))->keyBy('id');
        $this->assertSame(['answered', 'decide', 'declined', 'route', 'start'], $nodes->keys()->sort()->values()->all());
        $this->assertSame(['declined', 'else'], $nodes['route']['ports']);
        $this->assertSame([], $nodes['route']['problems']);
        $this->assertSame('condition', $nodes['route']['type']);
        $this->assertTrue($nodes['route']['known']);
        $this->assertCount(4, $response->json('graph.edges'));
        foreach ($response->json('graph.nodes') as $node) {
            $this->assertSame(['id', 'type', 'known', 'trigger', 'calls_model', 'ports', 'reads', 'gives', 'states', 'config', 'problems'], array_keys($node));
        }
        $this->assertSame(['nodes.decide.structured.kind'], $nodes['route']['reads'], 'What the node reads from the run, as it is sent.');
        $this->assertSame(['nodes.decide.structured.kind' => 'known'], $nodes['route']['states']);
        $this->assertSame($this->app->make(Registry::class)->nodeType('output')->gives($nodes['answered']['config']), $nodes['answered']['gives']);
    }

    // Fails without: answer() giving the cases of the version edited from as cases_name and their judge's path as cases_judge
    public function test_the_answer_says_how_many_cases_name_each_node_and_the_path_their_judge_is_shown(): void
    {
        $this->open();
        $version = $this->version();
        $from = ['from' => $version->getKey()];

        $none = $this->checkGraph($this->graphOf(), $from)->assertOk();
        $this->storeCases(['asked' => 'nodes.decide.structured.text']);
        $named = $this->checkGraph($this->graphOf(), $from)->assertOk();
        $without = $this->checkGraph($this->graphOf())->assertOk();
        $this->storeCases([]);
        $unasked = $this->checkGraph($this->graphOf(), $from)->assertOk();

        $this->assertStringContainsString('"cases_name":{},"cases_judge":null', $none->getContent(), 'A flow with no cases names no node, in an object.');
        $this->assertSame(['answered' => 4, 'declined' => 3], $named->json('cases_name'));
        $this->assertSame('nodes.decide.structured.text', $named->json('cases_judge'));
        $this->assertStringContainsString('"cases_name":{},"cases_judge":null', $without->getContent(), 'Without from no cases are read.');
        $this->assertSame([['answered' => 4, 'declined' => 3], null], [$unasked->json('cases_name'), $unasked->json('cases_judge')]);
    }

    // Fails without: GraphResource::of() states sent as an object even where a node reads nothing
    public function test_a_node_that_reads_nothing_has_its_states_as_an_object(): void
    {
        $this->open();

        $response = $this->checkGraph($this->graphOf())->assertOk();

        $start = collect(json_decode($response->getContent())->graph->nodes)->firstWhere('id', 'start');
        $this->assertEquals(new \stdClass, $start->states);
    }

    private function guarded(array $guard): array
    {
        return [
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'g', 'type' => 'guard', 'config' => $guard],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => '{{ nodes.g.text }}']],
            ],
            'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'g'],
                ['from' => 'g', 'port' => 'out', 'to' => 'end'],
            ],
        ];
    }

    // Fails without: answer() merging FieldChecks::problems() into the nodes' problems
    public function test_the_live_check_says_what_a_save_would_refuse_of_a_guards_options(): void
    {
        $this->open();

        $response = $this->checkGraph($this->guarded(['use' => 'withhold', 'pattern' => '/(\d{4}/', 'fallback' => 'x']))->assertOk();

        $this->assertFalse($response->json('valid'));
        $this->assertSame(['the withhold pattern does not compile'], collect($response->json('graph.nodes'))->firstWhere('id', 'g')['problems']);
    }

    // Fails without: FieldChecks asking a guard's validator only where every option the guard requires is given
    public function test_a_guard_missing_an_option_is_told_so_once_and_its_validator_is_not_asked(): void
    {
        $this->open();

        $response = $this->checkGraph($this->guarded(['use' => 'withhold', 'pattern' => '/a/']))->assertOk();

        $this->assertSame(['the withhold guard needs the option fallback'], collect($response->json('graph.nodes'))->firstWhere('id', 'g')['problems']);
    }

    #[DataProvider('newTriggers')]
    public function test_a_graph_that_starts_at_a_schedule_or_a_webhook_trigger_names_no_problem(string $type): void
    {
        $this->open();
        $graph = $this->graphOf();
        $graph['nodes'][0]['type'] = $type;

        $response = $this->checkGraph($graph)->assertOk();

        $response->assertJsonPath('valid', true)->assertJsonPath('problems', []);
        $start = collect($response->json('graph.nodes'))->firstWhere('id', 'start');
        $this->assertSame([$type, true, ['out'], []], [$start['type'], $start['trigger'], $start['ports'], $start['problems']]);
    }

    /** @return array<string, array{0: string}> */
    public static function newTriggers(): array
    {
        return ['schedule' => ['trigger.schedule'], 'webhook' => ['trigger.webhook']];
    }

    // Fails without: GraphResource asking FailureSettings::ports() for a node's ports
    public function test_a_step_that_leaves_by_its_failure_is_answered_with_the_port_and_that_it_leads_nowhere(): void
    {
        $this->open();
        $graph = $this->graphOf();
        $graph['nodes'][1]['config']['on_failure'] = 'error';

        $decide = collect($this->checkGraph($graph)->assertOk()->json('graph.nodes'))->firstWhere('id', 'decide');

        $this->assertSame([['out', 'error'], ['the port error is on and leads nowhere']], [$decide['ports'], $decide['problems']]);
    }

    public function test_a_classifiers_new_label_has_its_port(): void
    {
        $this->open();
        $graph = $this->graphOf('classify');
        $graph['nodes'][1]['config']['classes']['language']['labels']['de'] = 'The message is written in German.';

        $response = $this->checkGraph($graph)->assertOk();

        $classify = collect($response->json('graph.nodes'))->firstWhere('id', 'classify');
        $this->assertContains('de', $classify['ports']);
        $this->assertContains('en', $classify['ports']);
    }

    public function test_a_nodes_problem_is_on_the_node_and_the_graphs_is_apart(): void
    {
        $this->open();
        $graph = $this->graphOf();
        $graph['nodes'][4]['config']['text'] = 5;
        $graph['edges'][] = ['from' => 'start', 'port' => 'out', 'to' => 'nowhere'];

        $response = $this->checkGraph($graph)->assertOk();

        $nodes = collect($response->json('graph.nodes'))->keyBy('id');
        $this->assertFalse($response->json('valid'));
        $this->assertNotSame([], $nodes['answered']['problems']);
        $this->assertSame([], $nodes['decide']['problems']);
        $this->assertNotSame([], $response->json('problems'));
        foreach (array_merge($response->json('problems'), $nodes['answered']['problems']) as $problem) {
            $this->assertIsString($problem);
            $this->assertStringNotContainsString('answered: ', $problem);
        }
    }

    public function test_only_the_graphs_own_problem_makes_it_invalid_too(): void
    {
        $this->open();
        $graph = $this->graphOf();
        $graph['edges'][] = ['from' => 'start', 'port' => 'out', 'to' => 'nowhere'];

        $response = $this->checkGraph($graph)->assertOk();

        $this->assertFalse($response->json('valid'));
        $this->assertNotSame([], $response->json('problems'));
        $this->assertSame([], collect($response->json('graph.nodes'))->pluck('problems')->flatten()->all());
    }

    public function test_a_knowledge_name_the_version_edited_from_does_not_hold_is_a_problem(): void
    {
        $this->open();
        $version = $this->version();
        $graph = $this->graphOf();
        $graph['nodes'][1]['config']['knowledge'] = ['site', 'faq'];

        $with = $this->checkGraph($graph, ['from' => $version->getKey()])->assertOk();
        $nodes = collect($with->json('graph.nodes'))->keyBy('id');
        $this->assertSame(['knowledge "faq" is not in this version.'], $nodes['decide']['problems']);
        $this->assertFalse($with->json('valid'));
        $this->assertSame([], $with->json('problems'));

        $without = $this->checkGraph($graph)->assertOk();
        $this->assertTrue($without->json('valid'));

        $asString = $this->checkGraph($graph, ['from' => (string) $version->getKey()])->assertOk();
        $this->assertFalse($asString->json('valid'));
    }

    private function library(string $name, array $documents = [['a.md', 'one']]): void
    {
        $base = KnowledgeBase::create(['name' => $name]);
        foreach ($documents as $position => [$title, $text]) {
            KnowledgeDocument::create(['base_id' => $base->getKey(), 'position' => $position, 'name' => $title, 'text' => $text, 'bytes' => strlen($text)]);
        }
    }

    public function test_a_library_base_the_version_does_not_hold_is_a_name_a_save_would_take(): void
    {
        $this->open();
        $version = $this->version();
        $this->library('faq');
        $this->library('empty', []);
        $graph = $this->graphOf();
        $graph['nodes'][1]['config']['knowledge'] = ['site', 'faq'];

        $taken = $this->checkGraph($graph, ['from' => $version->getKey()])->assertOk();
        $graph['nodes'][1]['config']['knowledge'] = ['site', 'empty'];
        $none = $this->checkGraph($graph, ['from' => $version->getKey()])->assertOk();

        $this->assertTrue($taken->json('valid'));
        $this->assertSame([], collect($taken->json('graph.nodes'))->pluck('problems')->flatten()->all());
        $this->assertFalse($none->json('valid'));
        $this->assertSame(['knowledge "empty" is not in this version.'], collect($none->json('graph.nodes'))->keyBy('id')['decide']['problems']);
    }

    public function test_a_check_without_from_reads_no_library_and_a_check_that_would_take_a_base_writes_nothing(): void
    {
        $this->open();
        $version = $this->version();
        $this->library('faq');
        $graph = $this->graphOf();
        $graph['nodes'][1]['config']['knowledge'] = ['site', 'faq'];
        $before = $this->rows();

        $this->assertNoQueryOnTheLibrary(fn () => $this->checkGraph($graph)->assertOk()->assertJsonPath('valid', true));

        $this->checkGraph($graph, ['from' => $version->getKey()])->assertOk()->assertJsonPath('valid', true);
        $this->assertSame($before, $this->rows());
    }

    public function test_a_check_learns_the_names_a_save_would_hold_without_reading_a_text(): void
    {
        $this->open();
        $version = $this->version();
        $this->library('faq');
        $graph = $this->graphOf();
        $graph['nodes'][1]['config']['knowledge'] = ['site', 'faq'];
        $queries = $this->queriesOnTheLibrary(fn () => $this->checkGraph($graph, ['from' => $version->getKey()])->assertOk()->assertJsonPath('valid', true));

        $this->assertNotSame([], $queries, 'The library is asked for its names.');
        $selects = array_values(array_filter($queries, fn (string $query) => preg_match('/\btext\b/', $query) === 1));
        $this->assertSame([], $selects);
    }

    public function test_the_knowledge_problem_comes_after_the_types_own_and_a_numeric_id_is_found(): void
    {
        $this->open();
        $version = $this->version();
        $graph = $this->graphOf();
        $graph['nodes'][] = ['id' => '7', 'type' => 'agent', 'config' => ['knowledge' => ['gone']]];
        $graph['edges'][] = ['from' => 'start', 'port' => 'out', 'to' => '7'];

        $response = $this->checkGraph($graph, ['from' => $version->getKey()])->assertOk();

        $problems = collect($response->json('graph.nodes'))->firstWhere('id', '7')['problems'];
        $this->assertGreaterThan(1, count($problems));
        $this->assertSame('knowledge "gone" is not in this version.', $problems[array_key_last($problems)]);
    }

    public function test_the_answer_never_carries_a_documents_text(): void
    {
        $this->open();
        $version = $this->version();

        $response = $this->checkGraph($this->graphOf(), ['from' => $version->getKey()])->assertOk();

        $this->assertStringNotContainsString('We build agent flows', $response->getContent());
    }

    /** The graph with the node `decide` renamed `ask`, its edges moved and nothing else: what a rename in the browser does. */
    private function renamed(array $graph): array
    {
        foreach ($graph['nodes'] as &$node) {
            $node['id'] = $node['id'] === 'decide' ? 'ask' : $node['id'];
        }
        unset($node);
        foreach ($graph['edges'] as &$edge) {
            $edge['from'] = $edge['from'] === 'decide' ? 'ask' : $edge['from'];
            $edge['to'] = $edge['to'] === 'decide' ? 'ask' : $edge['to'];
        }
        unset($edge);

        return $graph;
    }

    /** Stores the decide flow's cases, with this judge when one is given. */
    private function storeCases(?array $judge): void
    {
        $set = $this->fixture('decide.cases');
        if ($judge !== null) {
            $set['judge'] = $judge + ['model' => 'm', 'instructions' => 'Flag a reply that is wrong.'];
        }
        $this->app->make(Plexus::class)->cases('decide', $set);
    }

    public function test_a_reading_of_a_node_that_is_not_there_is_the_readers_problem(): void
    {
        $this->open();

        $response = $this->checkGraph($this->renamed($this->graphOf()))->assertOk();

        $nodes = collect($response->json('graph.nodes'))->keyBy('id');
        $this->assertFalse($response->json('valid'));
        $this->assertSame([], $response->json('problems'));
        $this->assertSame(['reads nodes.decide.structured.kind, and the graph has no node decide'], $nodes['route']['problems']);
        $this->assertSame(['reads nodes.decide.structured.text, and the graph has no node decide'], $nodes['answered']['problems']);
        $this->assertSame([], $nodes['ask']['problems']);
        $this->assertSame([], $nodes['declined']['problems']);
    }

    /** @return array<string, array{0: mixed, 1: string}> a trigger's input that cannot be read, and its sentence */
    public static function unreadableLists(): array
    {
        return [
            'a field of no type' => [[['name' => 'a', 'type' => 'x']], 'input.a has no type'],
            'a text' => ['x', 'input must be a list of fields'],
        ];
    }

    // Fails without: Graph::inputProblems() merged where ReadsGraphBodies::unread() gives the live check its sentences.
    #[DataProvider('unreadableLists')]
    public function test_a_draft_of_a_stored_version_whose_trigger_holds_a_list_that_cannot_be_read_is_not_valid(mixed $input, string $sentence): void
    {
        $this->open();
        $file = $this->fixture('decide');
        $file['version']['graph']['nodes'][0] = ['id' => 'start', 'type' => 'trigger.manual', 'config' => ['input' => $input]];
        $version = $this->app->make(Plexus::class)->import($file);

        $response = $this->checkGraph($file['version']['graph'], ['from' => $version->getKey()])->assertOk();

        $nodes = collect($response->json('graph.nodes'))->keyBy('id');
        $this->assertFalse($response->json('valid'));
        $this->assertSame([], $response->json('problems'));
        $this->assertSame([$sentence], $nodes['start']['problems']);
    }

    public function test_a_graph_whose_readings_all_resolve_is_as_before(): void
    {
        $this->open();
        $version = $this->version();

        $response = $this->checkGraph($this->graphOf(), ['from' => $version->getKey()])->assertOk();

        $this->assertTrue($response->json('valid'));
        $this->assertSame([], $response->json('problems'));
        $this->assertSame([], collect($response->json('graph.nodes'))->pluck('problems')->flatten()->all());
    }

    public function test_the_stale_readings_come_after_the_types_own_problems_and_before_the_knowledges(): void
    {
        $this->open();
        $version = $this->version();
        $graph = $this->graphOf();
        $graph['nodes'][] = ['id' => '7', 'type' => 'agent', 'config' => ['prompt' => '{{ nodes.gone.text }}', 'knowledge' => ['gone']]];
        $graph['edges'][] = ['from' => 'start', 'port' => 'out', 'to' => '7'];

        $response = $this->checkGraph($graph, ['from' => $version->getKey()])->assertOk();

        $problems = collect($response->json('graph.nodes'))->firstWhere('id', '7')['problems'];
        $this->assertCount(3, $problems);
        $this->assertStringContainsString('instructions', $problems[0]);
        $this->assertSame('reads nodes.gone.text, and the graph has no node gone', $problems[1]);
        $this->assertSame('knowledge "gone" is not in this version.', $problems[2]);
    }

    /** A manual trigger, an agent `sort`, and an agent `reply` whose prompt is the one given. */
    private function sorted(string $prompt): array
    {
        return ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'sort', 'type' => 'agent', 'config' => ['instructions' => 'Sort it.']],
            ['id' => 'reply', 'type' => 'agent', 'config' => ['instructions' => 'Reply.', 'prompt' => $prompt]],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'sort'],
            ['from' => 'sort', 'port' => 'out', 'to' => 'reply'],
        ]];
    }

    // Fails without: ReadsGraphBodies::unread() taking Pieces' gone sentences where it took Graph::unread()'s.
    public function test_a_key_the_node_does_not_give_is_the_readers_problem(): void
    {
        $this->open();

        $response = $this->checkGraph($this->sorted('{{ nodes.sort.txt }}'))->assertOk();

        $nodes = collect($response->json('graph.nodes'))->keyBy('id');
        $this->assertFalse($response->json('valid'));
        $this->assertSame([], $response->json('problems'));
        $this->assertSame(['reads nodes.sort.txt, and sort gives no txt'], $nodes['reply']['problems']);
        $this->assertSame([], $nodes['sort']['problems']);
    }

    // Fails without: AgentNode::gives() saying the fields of a group, which the check sends in the node's gives.
    public function test_the_fields_of_a_group_of_an_answer_are_in_the_nodes_gives_and_known_to_a_reader(): void
    {
        $this->open();
        $graph = $this->sorted('{{ nodes.sort.structured.en.title }}');
        $graph['nodes'][1]['config']['output'] = ['type' => 'object', 'properties' => ['en' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]]]];

        $response = $this->checkGraph($graph)->assertOk();

        $nodes = collect($response->json('graph.nodes'))->keyBy('id');
        $gives = collect($nodes['sort']['gives'])->keyBy('path');
        $this->assertSame('group', $gives['structured.en']['type']);
        $this->assertSame('string', $gives['structured.en.title']['type']);
        $this->assertSame(['nodes.sort.structured.en.title' => 'known'], $nodes['reply']['states']);
        $this->assertTrue($response->json('valid'));
    }

    // Fails without: the check's answer carrying the fields of a list of groups on the node's row.
    public function test_the_check_says_the_fields_of_a_list_of_groups(): void
    {
        $this->open();
        $graph = $this->sorted('{{ nodes.sort.structured.links }}');
        $items = ['type' => 'object', 'properties' => ['url' => ['type' => 'string']]];
        $graph['nodes'][1]['config']['output'] = ['type' => 'object', 'properties' => ['links' => ['type' => 'array', 'items' => $items]]];

        $nodes = collect($this->checkGraph($graph)->assertOk()->json('graph.nodes'))->keyBy('id');

        $links = collect($nodes['sort']['gives'])->firstWhere('path', 'structured.links');
        $this->assertSame([['path' => 'url', 'type' => 'string']], $links['fields']);
    }

    // Fails without: the check's answer carrying a Transform's typed rows and what its actions ask in vain.
    public function test_the_check_types_the_values_of_a_transform_and_says_a_field_the_items_have_not(): void
    {
        $this->open();
        $graph = $this->sorted('{{ nodes.reshape.titles }}');
        $items = ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]];
        $graph['nodes'][1]['config']['output'] = [
            'type' => 'object',
            'properties' => ['stories' => ['type' => 'array', 'items' => $items]],
        ];
        $from = ['path' => 'nodes.sort.structured.stories'];
        $graph['nodes'][] = ['id' => 'reshape', 'type' => 'transform', 'config' => ['values' => [
            ['name' => 'titles', 'from' => $from, 'then' => [['take' => 'title']]],
            ['name' => 'heads', 'from' => $from, 'then' => [['take' => 'heading']]],
        ]]];
        $graph['edges'][1]['to'] = 'reshape';
        $graph['edges'][] = ['from' => 'reshape', 'port' => 'out', 'to' => 'reply'];

        $nodes = collect($this->checkGraph($graph)->assertOk()->json('graph.nodes'))->keyBy('id');

        $this->assertSame([
            ['path' => 'titles', 'type' => 'string', 'list' => true],
            ['path' => 'heads', 'type' => 'any', 'list' => true],
        ], $nodes['reshape']['gives']);
        $this->assertSame([
            'values.heads takes the field heading, and the items of nodes.sort.structured.stories have no field heading',
        ], $nodes['reshape']['problems']);
    }

    // Fails without: the check's answer naming the loop of each step of one, and no key on the other nodes
    public function test_a_step_of_a_loop_is_answered_with_the_loops_id(): void
    {
        $this->open();

        $nodes = $this->checkGraph($this->withLoop($this->graphOf()))->assertOk()->json('graph.nodes');

        $this->assertSame(['first' => 'each_item'], array_column($nodes, 'loop', 'id'));
    }

    // Fails without: a field a start may give beyond the declared ones let through, and no mark of it in the answer.
    public function test_the_check_does_not_refuse_a_field_the_declared_input_may_hold(): void
    {
        $this->open();
        $graph = $this->sorted('{{ nodes.reshape.order.note }} {{ nodes.reshape.amounts }}');
        $fields = [['name' => 'id', 'type' => 'integer']];
        $graph['nodes'][0]['config'] = ['input' => [
            ['name' => 'order', 'type' => 'group', 'fields' => $fields],
            ['name' => 'lines', 'type' => 'group', 'list' => true, 'fields' => $fields],
        ]];
        $graph['nodes'][] = ['id' => 'reshape', 'type' => 'transform', 'config' => ['values' => [
            ['name' => 'order', 'from' => ['path' => 'input.order']],
            ['name' => 'lines', 'from' => ['path' => 'input.lines']],
            ['name' => 'amounts', 'from' => ['path' => 'input.lines'], 'then' => [['take' => 'amount']]],
        ]]];
        $graph['edges'][1]['to'] = 'reshape';
        $graph['edges'][] = ['from' => 'reshape', 'port' => 'out', 'to' => 'reply'];

        $response = $this->checkGraph($graph)->assertOk();

        $nodes = collect($response->json('graph.nodes'))->keyBy('id');
        $given = [
            ['path' => 'order', 'type' => 'group'],
            ['path' => 'order.id', 'type' => 'integer'],
            ['path' => 'lines', 'type' => 'group', 'list' => true, 'fields' => [['path' => 'id', 'type' => 'integer']]],
        ];
        $this->assertTrue($response->json('valid'));
        $this->assertSame('unsaid', $nodes['reply']['states']['nodes.reshape.order.note']);
        $this->assertSame($given, $nodes['start']['gives']);
        $this->assertSame(
            [...$given, ['path' => 'amounts', 'type' => 'any', 'list' => true]],
            $nodes['reshape']['gives'],
        );
    }

    // Fails without: the rows only a loop's steps are given marked, and neither mark left on the fields of its results
    public function test_the_check_marks_what_only_the_steps_of_a_loop_are_given(): void
    {
        $this->open();
        $graph = $this->withLoop($this->graphOf());
        $graph['nodes'][0] = ['id' => 'start', 'type' => 'trigger.manual', 'config' => ['input' => [
            ['name' => 'rows', 'type' => 'group', 'list' => true, 'fields' => [['name' => 'size', 'type' => 'integer']]],
        ]]];
        $graph['nodes'][5]['config'] = ['list' => 'input.rows', 'gives' => 'nodes.each_item.item'];

        $nodes = array_column($this->checkGraph($graph)->assertOk()->json('graph.nodes'), 'gives', 'id');

        $this->assertSame([
            ['path' => 'item', 'type' => 'group', 'inside' => true],
            ['path' => 'item.size', 'type' => 'integer', 'inside' => true],
            ['path' => 'number', 'type' => 'integer', 'inside' => true],
            ['path' => 'results', 'type' => 'group', 'list' => true, 'fields' => [
                ['path' => 'size', 'type' => 'integer'],
            ]],
            ['path' => 'skipped', 'type' => 'integer'],
        ], $nodes['each_item']);
    }

    // Fails without: a read of a field a group of the answer does not hold named gone by the live check.
    public function test_a_read_of_a_field_a_group_of_the_answer_does_not_hold_is_gone(): void
    {
        $this->open();
        $graph = $this->sorted('{{ nodes.sort.structured.en.subtitle }}');
        $graph['nodes'][1]['config']['output'] = ['type' => 'object', 'properties' => ['en' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]]]];

        $response = $this->checkGraph($graph)->assertOk();

        $nodes = collect($response->json('graph.nodes'))->keyBy('id');
        $this->assertSame(['nodes.sort.structured.en.subtitle' => 'gone'], $nodes['reply']['states']);
        $this->assertFalse($response->json('valid'));
    }

    // Fails without: ToolDescriptions::read() taking a schema that names no argument as not said, so no argument is judged.
    public function test_an_argument_of_a_tool_whose_schema_names_none_is_no_problem(): void
    {
        $this->open();
        $this->app->make(Registry::class)->tool('quiet', QuietTool::class);
        $graph = $this->graphOf();
        $graph['nodes'][] = ['id' => 'look', 'type' => 'tool', 'config' => ['tool' => 'quiet', 'arguments' => ['to' => 'x']]];
        $graph['edges'][0] = ['from' => 'start', 'port' => 'out', 'to' => 'look'];
        $graph['edges'][] = ['from' => 'look', 'port' => 'out', 'to' => 'decide'];

        $response = $this->checkGraph($graph)->assertOk();

        $this->assertSame([], collect($response->json('graph.nodes'))->keyBy('id')['look']['problems']);
        $this->assertTrue($response->json('valid'));
    }

    // Fails without: the input of a manual trigger with no list read as not said, never gone.
    public function test_a_prompt_that_reads_the_input_of_a_manual_trigger_with_no_list_is_valid(): void
    {
        $this->open();

        $response = $this->checkGraph($this->sorted('{{ input.text }}'))->assertOk();

        $this->assertTrue($response->json('valid'));
        $this->assertSame([], collect($response->json('graph.nodes'))->pluck('problems')->flatten()->all());
    }

    public function test_the_judges_path_to_a_node_that_is_not_there_is_the_graphs_own_problem(): void
    {
        $this->open();
        $version = $this->version();
        $this->storeCases(['asked' => 'nodes.decide.structured.text']);

        $response = $this->checkGraph($this->renamed($this->graphOf()), ['from' => $version->getKey()])->assertOk();

        $this->assertFalse($response->json('valid'));
        $this->assertSame(
            ["The cases' judge is shown nodes.decide.structured.text, and the graph has no node decide."],
            $response->json('problems'),
        );

        $with = $this->checkGraph($this->graphOf(), ['from' => $version->getKey()])->assertOk();
        $this->assertTrue($with->json('valid'));
        $this->assertSame([], $with->json('problems'));
    }

    public function test_the_judges_path_is_not_looked_at_without_from(): void
    {
        $this->open();
        $this->version();
        $this->storeCases(['asked' => 'nodes.decide.structured.text']);

        $response = $this->checkGraph($this->graphOf())->assertOk();

        $this->assertTrue($response->json('valid'));
        $this->assertSame([], $response->json('problems'));

        $stale = $this->checkGraph($this->renamed($this->graphOf()))->assertOk();
        $this->assertSame([], $stale->json('problems'));
    }

    public function test_no_cases_no_judge_no_path_or_cases_that_cannot_be_read_here_are_as_before(): void
    {
        $this->open();
        $version = $this->version();
        $stale = $this->renamed($this->graphOf());
        // The nodes' stale readings are named in any case; what is asked here is the graph's own problems.
        $answers = [];
        $answers['no cases'] = $this->checkGraph($stale, ['from' => $version->getKey()])->json('problems');

        $this->storeCases(null);
        $answers['cases and no judge'] = $this->checkGraph($stale, ['from' => $version->getKey()])->json('problems');

        $this->storeCases([]);
        $answers['a judge and no path'] = $this->checkGraph($stale, ['from' => $version->getKey()])->json('problems');

        $this->storeCases(['asked' => 'nodes.decide.structured.text']);
        // Written around the model, which refuses a set that does not read.
        Flow::query()->where('slug', 'decide')->firstOrFail()->forceFill(['cases' => ['runs' => 'many'] + $this->fixture('decide.cases') + ['judge' => ['asked' => 'nodes.decide.structured.text']]])->saveQuietly();
        $answers['cases that cannot be read'] = $this->checkGraph($stale, ['from' => $version->getKey()])->json('problems');

        foreach ($answers as $label => $problems) {
            $this->assertSame([], $problems, $label);
        }
    }

    // Fails without: ReadsGraphBodies::unread() asks caseSetOrProblems(), so a throwing check leaves the case set unlooked-at as a set that does not validate does
    public function test_a_check_that_now_throws_leaves_the_case_set_unlooked_at_as_cases_that_cannot_be_read_do(): void
    {
        $this->open();
        $version = $this->version();
        $this->storeCases(['asked' => 'nodes.decide.structured.text']);
        $stale = $this->renamed($this->graphOf());

        $answers = [];
        foreach (['no longer validates' => fn () => 'never', 'throws' => fn () => throw new \RuntimeException('The host broke.')] as $name => $check) {
            $this->app->make(Registry::class)->check('ends_at', $check, ['node']);
            Exceptions::fake();
            $response = $this->checkGraph($stale, ['from' => $version->getKey()])->assertOk();
            $answers[$name] = [$response->status(), $response->getContent()];
        }

        $this->assertSame($answers['no longer validates'], $answers['throws']);
        $this->assertSame([], json_decode($answers['throws'][1], true)['problems']);
        $this->assertStringNotContainsString('The host broke.', $answers['throws'][1]);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
    }

    public function test_it_stores_nothing(): void
    {
        $this->open();
        $version = $this->version();
        $graph = $this->graphOf();
        $graph['nodes'][3]['config']['text'] = 'A new sentence.';
        $before = $this->rows();
        $writing = [];
        DB::listen(function ($query) use (&$writing) {
            if (! preg_match('/^\s*select\b/i', $query->sql)) {
                $writing[] = $query->sql;
            }
        });

        $this->checkGraph($graph, ['from' => $version->getKey()])->assertOk();
        $this->checkGraph(['nodes' => 5])->assertOk();
        $this->check(str_repeat(' ', 262145).'{"graph": {"nodes": 5}}')->assertOk();

        $this->assertSame([], $writing);
        $this->assertSame($before, $this->rows());
    }

    public static function refusals(): array
    {
        $graph = '{"schema": 1, "nodes": [], "edges": []}';
        $object = 'graph must be an object.';
        $from = "from must be a version's id.";
        $finite = 'A number in the graph is not finite.';
        $node = fn (string $rest) => '{"graph": {"nodes": [{"id": "a", "type": "output"'.$rest.'}], "edges": []}}';

        return [
            'not json' => ['graph=1', $object],
            'empty body' => ['', $object],
            'a list at the top' => ['[]', $object],
            'a string at the top' => ['"x"', $object],
            'no graph' => ['{}', $object],
            'graph null' => ['{"graph": null}', $object],
            'graph a list' => ['{"graph": []}', $object],
            'graph a list of nodes' => ['{"graph": [1, 2]}', $object],
            'graph a string' => ['{"graph": "x"}', $object],
            'graph a number' => ['{"graph": 5}', $object],
            'from a float' => ['{"graph": '.$graph.', "from": 1.5}', $from],
            'from negative' => ['{"graph": '.$graph.', "from": -1}', $from],
            'from a bool' => ['{"graph": '.$graph.', "from": true}', $from],
            'from null' => ['{"graph": '.$graph.', "from": null}', $from],
            'from a list' => ['{"graph": '.$graph.', "from": [1]}', $from],
            'from an object' => ['{"graph": '.$graph.', "from": {}}', $from],
            'from not digits' => ['{"graph": '.$graph.', "from": "1x"}', $from],
            'from empty' => ['{"graph": '.$graph.', "from": ""}', $from],
            'from signed' => ['{"graph": '.$graph.', "from": "-1"}', $from],
            'from a decimal' => ['{"graph": '.$graph.', "from": "1.5"}', $from],
            'INF in a nodes config' => [$node(', "config": {"x": 1e999}'), $finite],
            '-INF in a nodes config' => [$node(', "config": {"x": -1e999}'), $finite],
            'INF deep in a config' => [$node(', "config": {"x": {"y": [1, {"z": [2, 1e999]}]}}'), $finite],
            'INF in a position' => [$node(', "position": {"x": 1e999, "y": 0}'), $finite],
            'INF in a graph of no node' => ['{"graph": {"schema": 1e999}}', $finite],
            'INF before from is judged' => ['{"graph": {"schema": 1e999}, "from": "x"}', $finite],
            'from zero' => ['{"graph": '.$graph.', "from": 0}', 'NOT FOUND'],
            'from a float of a whole number' => ['{"graph": '.$graph.', "from": 12.0}', $from],
            'from beyond the range of an integer' => ['{"graph": '.$graph.', "from": 99999999999999999999}', $from],
            'the graph before from' => ['{"graph": 5, "from": "x"}', $object],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_is_a_422_with_one_sentence(string $body, string $message): void
    {
        $this->open();
        $this->version();

        if ($message === 'NOT FOUND') {
            $this->check($body)->assertNotFound()->assertExactJson(['message' => 'Not found.']);

            return;
        }
        $this->check($body)->assertStatus(422)->assertExactJson(['message' => $message]);
    }

    public static function notJson(): array
    {
        return [
            'a form' => ['application/x-www-form-urlencoded', 'graph%5Bnodes%5D=1'],
            'plain text holding JSON' => ['text/plain', '{"graph": {"nodes": []}}'],
            'no type' => ['', '{"graph": {"nodes": []}}'],
        ];
    }

    #[DataProvider('notJson')]
    public function test_a_body_that_is_not_sent_as_json_is_a_415(string $type, string $body): void
    {
        $this->open();

        $this->check($body, $type)->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
    }

    public function test_a_version_that_does_not_exist_is_not_found(): void
    {
        $this->open();
        $version = $this->version();

        foreach ([9999, '9999', str_repeat('9', 40)] as $id) {
            $this->checkGraph($this->graphOf(), ['from' => $id])->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
        $this->checkGraph($this->graphOf(), ['from' => $version->getKey()])->assertOk();
    }

    public function test_a_version_of_another_flow_may_be_named_and_only_its_knowledge_names_are_read(): void
    {
        $this->open();
        $this->version();
        $other = $this->version('classify');
        $graph = $this->graphOf();
        $graph['nodes'][1]['config']['knowledge'] = ['site', 'faq'];

        $response = $this->checkGraph($graph, ['from' => $other->getKey()])->assertOk();

        $nodes = collect($response->json('graph.nodes'))->keyBy('id');
        $this->assertSame(['knowledge "faq" is not in this version.'], $nodes['decide']['problems']);
        $this->assertFalse($response->json('valid'));
        foreach (($this->fixture('classify')['version']['knowledge']) as $name => $knowledge) {
            foreach ($knowledge['documents'] ?? [] as $document) {
                $this->assertStringNotContainsString($document['text'], $response->getContent());
            }
        }
    }

    public function test_it_needs_the_ability_to_edit(): void
    {
        $this->version();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('changePlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => $user !== null && $user->getAuthIdentifier() === 1);
        $body = json_encode(['graph' => $this->graphOf()]);

        $this->check($body)->assertForbidden();
        $this->actingAs(new GenericUser(['id' => 2]));
        $this->check($body)->assertForbidden();
        $this->actingAs(new GenericUser(['id' => 1]));
        $this->check($body)->assertOk();
    }

    public function test_the_gates_are_asked_before_the_body_is_read(): void
    {
        $this->open();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        $this->check('', 'text/plain')->assertForbidden();

        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);
        $this->check('', 'text/plain')->assertForbidden();
    }

    public function test_a_get_is_the_apis_404_and_a_put_or_delete_is_a_405(): void
    {
        $this->open();

        // A GET is the API's own "not found", as for any address the API does not have.
        $this->getJson('/plexus/api/graphs/check')->assertNotFound();
        $this->putJson('/plexus/api/graphs/check', [])->assertStatus(405);
        $this->deleteJson('/plexus/api/graphs/check')->assertStatus(405);
    }

    public static function strange(): array
    {
        $node = fn (mixed $id, mixed $type, mixed $config) => ['id' => $id, 'type' => $type, 'config' => $config];
        $wrap = fn (array $nodes, mixed $edges = []) => ['schema' => 1, 'nodes' => $nodes, 'edges' => $edges];

        return [
            'nothing' => [new \stdClass],
            'nodes a string' => [['nodes' => 'x']],
            'nodes an object' => [['nodes' => ['a' => ['id' => 'a', 'type' => 'output']]]],
            'schema and nodes of strange types' => [['schema' => [1], 'nodes' => 5, 'edges' => 'y']],
            'nodes that are not nodes' => [$wrap(['start', null, 3, [1, 2]])],
            'an id that is a list' => [$wrap([$node(['a'], 'output', [])])],
            'an id that is a number' => [$wrap([$node(7, 'output', [])])],
            'a numeric id' => [$wrap([$node('7', 'output', ['text' => 5]), $node('0', 'trigger.chat', [])], [['from' => '0', 'port' => 'out', 'to' => '7']])],
            'a duplicate id' => [$wrap([$node('a', 'output', ['text' => 'x']), $node('a', 'output', ['text' => 'y'])])],
            'a type that is a list' => [$wrap([$node('a', ['output'], [])])],
            'a type nobody registered' => [$wrap([$node('a', 'host.gone', ['x' => 1])])],
            'a config that is a list' => [$wrap([$node('a', 'output', ['x', 'y'])])],
            'a config that is a string' => [$wrap([$node('a', 'output', 'text')])],
            'a classifier whose classes is a string' => [$wrap([$node('a', 'classify', ['classes' => 'x', 'route' => []])])],
            'a classifier whose labels are a string' => [$wrap([$node('a', 'classify', ['classes' => ['c' => ['labels' => 'x']], 'route' => 'c'])])],
            'a condition whose cases is a string' => [$wrap([$node('a', 'condition', ['cases' => 'x'])])],
            'an agent of strange values' => [$wrap([$node('a', 'agent', ['instructions' => ['x'], 'tools' => 5, 'knowledge' => 'k', 'output' => 'x'])])],
            'edges that are not edges' => [$wrap([], [3, null, 'x', ['from' => ['a']]])],
            'edges by string keys' => [$wrap([], ['k' => ['from' => 'a']])],
            'a position that is a string' => [['schema' => 1, 'nodes' => [['id' => 'a', 'type' => 'output', 'position' => 'x']]]],
        ];
    }

    #[DataProvider('strange')]
    public function test_a_malformed_graph_is_answered_never_a_500(mixed $graph): void
    {
        $this->open();
        $version = $this->version();

        foreach ([[], ['from' => $version->getKey()]] as $more) {
            $response = $this->check(json_encode(['graph' => $graph] + $more))->assertOk();

            $this->assertFalse($response->json('valid'));
            $this->assertIsArray($response->json('problems'));
            foreach ($response->json('graph.nodes') as $node) {
                $this->assertIsArray($node['problems']);
                $this->assertContainsOnly('string', $node['problems']);
            }
            $this->assertStringStartsWith('{"graph":{"nodes":[', $response->getContent());
        }
    }

    public function test_a_graph_nested_deeper_than_the_answer_can_carry_is_refused_not_a_500(): void
    {
        $this->open();
        $deep = '1';
        for ($i = 0; $i < 400; $i++) {
            $deep = '{"a":'.$deep.'}';
        }

        $this->check('{"graph": {"nodes": [{"id": "a", "type": "output", "config": '.$deep.'}], "edges": []}}')
            ->assertStatus(422)->assertExactJson(['message' => 'graph must be an object.']);
    }

    /** The decide graph, its agent naming these skills with the turns a load needs. */
    private function skilled(array $skills = ['draft-message']): array
    {
        $graph = $this->graphOf();
        $graph['nodes'][1]['config']['skills'] = $skills;
        $graph['nodes'][1]['config']['max_steps'] = 3;

        return $graph;
    }

    private function problemsOf($response, string $id): array
    {
        return collect($response->json('graph.nodes'))->firstWhere('id', $id)['problems'];
    }

    public function test_a_skill_the_library_does_not_have_is_a_problem_with_or_without_from(): void
    {
        $this->open();
        config(['plexus.skills.paths' => []]);
        $version = $this->version();

        foreach ([[], ['from' => $version->getKey()]] as $more) {
            $response = $this->checkGraph($this->skilled(), $more)->assertOk();

            $this->assertSame(['skill "draft-message" is not in the library.'], $this->problemsOf($response, 'decide'));
            $this->assertFalse($response->json('valid'));
            $this->assertSame([], $response->json('problems'));
        }
    }

    public function test_a_skill_of_the_library_is_no_problem_and_one_whose_tool_is_not_registered_is(): void
    {
        $this->open();
        config(['plexus.skills.paths' => []]);
        Skill::query()->create(['name' => 'draft-message', 'description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => []]);

        $this->assertTrue($this->checkGraph($this->skilled())->assertOk()->json('valid'));

        Skill::query()->where('name', 'draft-message')->update(['tools' => json_encode(['send_message'])]);
        $response = $this->checkGraph($this->skilled())->assertOk();
        $this->assertSame(['skill "draft-message" brings the tool "send_message", which is not registered.'], $this->problemsOf($response, 'decide'));
        $this->assertFalse($response->json('valid'));
    }

    public function test_a_preload_is_checked_under_its_node_and_an_odd_one_is_a_problem_not_a_500(): void
    {
        $this->open();
        config(['plexus.skills.paths' => []]);
        Skill::query()->create(['name' => 'draft-message', 'description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => []]);
        $given = function (mixed $preload) {
            $graph = $this->skilled();
            $graph['nodes'][1]['config']['preload'] = $preload;

            return $this->checkGraph($graph)->assertOk();
        };

        $sound = $given(['draft-message']);
        $this->assertSame([], $this->problemsOf($sound, 'decide'));
        $this->assertTrue($sound->json('valid'));

        $gone = $given(['gone']);
        $this->assertSame(['preload names "gone", which is not among the node\'s skills'], $this->problemsOf($gone, 'decide'));
        $this->assertFalse($gone->json('valid'));

        // Two lists inside it: array_unique warns only when it compares two arrays.
        foreach ([[['x']], [['x'], ['y']]] as $inside) {
            $odd = $given($inside);
            $this->assertSame(['preload must be a list of skill names'], $this->problemsOf($odd, 'decide'), json_encode($inside));
            $this->assertFalse($odd->json('valid'));
        }
    }

    public function test_a_skill_the_library_no_longer_has_is_taken_from_the_version_given_as_from(): void
    {
        $this->open();
        config(['plexus.skills.paths' => []]);
        $flow = $this->version()->flow;
        $graph = $this->skilled();
        $graph['nodes'][1]['config']['knowledge'] = [];
        $held = Version::draft($flow, Graph::fromArray($graph, $this->app->make(Registry::class)), [], null, null, [
            'draft-message' => ['description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => []],
        ]);

        $this->assertTrue($this->checkGraph($graph, ['from' => $held->getKey()])->assertOk()->json('valid'));
        $this->assertFalse($this->checkGraph($graph)->assertOk()->json('valid'));
    }

    public function test_the_skill_problems_come_after_the_knowledges(): void
    {
        $this->open();
        config(['plexus.skills.paths' => []]);
        $version = $this->version();
        $graph = $this->skilled();
        $graph['nodes'][1]['config']['knowledge'] = ['site', 'faq'];

        $response = $this->checkGraph($graph, ['from' => $version->getKey()])->assertOk();

        $this->assertSame(['knowledge "faq" is not in this version.', 'skill "draft-message" is not in the library.'], $this->problemsOf($response, 'decide'));
    }

    public function test_a_graph_that_names_no_skill_never_reads_the_library(): void
    {
        $this->open();
        $version = $this->version();
        // Only what the request asks of the table, not the helper's dropping and putting back.
        $listening = false;
        $queries = [];
        DB::listen(function ($query) use (&$queries, &$listening) {
            if ($listening && str_contains($query->sql, 'plexus_skills')) {
                $queries[] = $query->sql;
            }
        });

        $valid = $this->withoutSkillsTable(function () use ($version, &$listening) {
            $listening = true;
            $valid = [
                $this->checkGraph($this->graphOf(), ['from' => $version->getKey()])->assertOk()->json('valid'),
                $this->checkGraph($this->graphOf())->assertOk()->json('valid'),
            ];
            $listening = false;

            return $valid;
        });

        $this->assertSame([true, true], $valid);
        $this->assertSame([], $queries);
    }

    /** A graph whose node `note` calls the flow $calls, or none where it is null. */
    private function graphCalling(?string $calls, string $trigger = 'trigger.manual'): array
    {
        return [
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => $trigger], ['id' => 'note', 'type' => 'subflow', 'config' => $calls === null ? [] : ['flow' => $calls]]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'note']],
        ];
    }

    /** What the check says of the call of graphCalling(), and the problems of its node, read as the next request reads them. */
    private function checkCall(?string $calls, string $trigger = 'trigger.manual', array $more = []): array
    {
        $this->app->forgetScopedInstances();
        $checked = $this->checkGraph($this->graphCalling($calls, $trigger), $more)->assertOk();
        $this->assertCount(1, $checked->json('calls'));

        return [$checked->json('calls.0'), array_column($checked->json('graph.nodes'), 'problems', 'id')['note']];
    }

    // Fails without: Pins::returns() keeping the fields of a list the called flow ends with, under `output.`.
    public function test_a_sub_flows_output_carries_the_fields_of_the_called_flows_list(): void
    {
        $this->open();
        $stories = ['name' => 'stories', 'type' => 'group', 'list' => true, 'fields' => [['name' => 'title', 'type' => 'string']]];
        $trigger = ['id' => 'start', 'type' => 'trigger.manual', 'config' => ['input' => [$stories]]];
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [$trigger], 'edges' => []], $this->app->make(Registry::class));
        Version::draft(Flow::create(['slug' => 'digest', 'name' => 'Digest']), $graph)->activate();

        $nodes = collect($this->checkGraph($this->graphCalling('digest'))->assertOk()->json('graph.nodes'))->keyBy('id');

        $returned = collect($nodes['note']['gives'])->firstWhere('path', 'output.stories');
        $this->assertSame([['path' => 'title', 'type' => 'string']], $returned['fields']);
    }

    // Fails without: `calls` of the check, its version the one active now, whatever the version edited from pins
    public function test_the_check_says_the_version_a_save_would_call_and_what_it_takes(): void
    {
        $this->open();
        $this->customerNote();
        $from = $this->thanks();
        $name = ['name' => 'name', 'type' => 'string'];
        $active = $this->customerNote(['input' => [$name]]);
        $version = ['number' => 2, 'hash' => $active->hash];

        [$call, $problems] = $this->checkCall('customer-note', more: ['from' => $from->getKey()]);

        $this->assertSame([], $problems);
        $this->assertSame([
            'node' => 'note', 'flow' => ['slug' => 'customer-note', 'name' => 'Customer-note'], 'version' => $version, 'active' => $version, 'behind' => false,
            'takes' => ['version' => 2, 'trigger' => 'trigger.manual', 'source' => null, 'on' => [], 'named' => [], 'fields' => [$name]],
        ], $call);
        $this->checkGraph($this->graphOf())->assertJsonPath('calls', []);
    }

    // Fails without: the version named where the draft is refused by the chat rule or a required field, so its input can still be filled
    public function test_the_check_names_the_version_of_a_call_the_chat_rule_or_a_required_field_refuses(): void
    {
        $this->open();
        $this->customerNote(['input' => [['name' => 'name', 'type' => 'string', 'required' => true]]]);
        $this->activated('later', [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'wait', 'type' => 'delay', 'config' => ['for' => '2 hours']]], [['from' => 'start', 'port' => 'out', 'to' => 'wait']]);

        foreach ([
            ['customer-note', 'trigger.manual', 'the input of customer-note needs name'],
            ['later', 'trigger.chat', 'a flow with a chat trigger may call no version that waits, and version 1 of later holds a node that waits'],
        ] as [$slug, $trigger, $problem]) {
            [$call, $problems] = $this->checkCall($slug, $trigger);
            $this->assertSame([[$problem], 1, 1], [$problems, $call['version']['number'], $call['takes']['version']]);
        }
    }

    /** @return array<string, array{0: ?string, 1: ?string, 2: ?int}> what the node calls, the flow found and the version active there */
    public static function callsWithNoVersion(): array
    {
        return [
            'no flow chosen' => [null, null, null],
            'a text no slug can be' => ['Customer note', null, null],
            'a flow that is not here' => ['nowhere', null, null],
            'a flow with no active version' => ['drafted', 'drafted', null],
            'the flow itself' => ['paid-order-thanks', 'paid-order-thanks', 1],
            'a version that cannot be run here' => ['customer-note', 'customer-note', 1],
        ];
    }

    // Fails without: `version` and `takes` null where the draft is refused before a version of the flow can be called
    #[DataProvider('callsWithNoVersion')]
    public function test_the_check_names_no_version_where_none_can_be_called(?string $calls, ?string $flow, ?int $active): void
    {
        $this->open();
        $this->customerNote();
        $from = $this->thanks();
        Flow::create(['slug' => 'drafted', 'name' => 'Drafted']);
        $this->app->make(Registry::class)->node($this->throwing('writes', true));

        [$call, $problems] = $this->checkCall($calls, more: ['from' => $from->getKey()]);

        $this->assertNotSame([], $problems);
        $this->assertSame([$flow, null, $active, false, null], [$call['flow']['slug'] ?? null, $call['version'], $call['active']['number'] ?? null, $call['behind'], $call['takes']]);
    }
}
