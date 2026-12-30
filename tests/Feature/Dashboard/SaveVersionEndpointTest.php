<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Facades\Plexus as Facade;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\Support\LoopedGraph;
use NeuroMomentum\Plexus\Tests\Support\QuietTool;
use NeuroMomentum\Plexus\Tests\Support\WatchesTheLibrary;
use NeuroMomentum\Plexus\Tests\Support\WithoutKnowledgeMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class SaveVersionEndpointTest extends TestCase
{
    use LoopedGraph;
    use RefreshDatabase;
    use WatchesTheLibrary;
    use WithoutKnowledgeMigration;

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

    private function graphOf(string $name = 'decide'): array
    {
        return $this->fixture($name)['version']['graph'];
    }

    private function submit(string $body, string $slug = 'decide', string $type = 'application/json')
    {
        return $this->call('POST', "/plexus/api/flows/{$slug}/versions", [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    private function save(array $graph, Version $from, array $more = [], string $slug = 'decide')
    {
        return $this->submit(json_encode(['graph' => $graph, 'from' => $from->getKey()] + $more), $slug);
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table */
    private function rows(): array
    {
        $tables = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_'))->sort()->values();

        return $tables->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    private function row(Version $version): array
    {
        return (array) DB::table('plexus_versions')->where('id', $version->getKey())->first();
    }

    private function changed(): array
    {
        $graph = $this->graphOf();
        $graph['nodes'][3]['config']['text'] = 'A new sentence.';

        return $graph;
    }

    public function test_a_changed_setting_is_saved_as_the_next_draft_with_its_author(): void
    {
        $this->open();
        $from = $this->version();
        $this->actingAs(new GenericUser(['id' => 1, 'email' => 'ann@example.test']));
        $before = $this->row($from);

        $response = $this->save($this->changed(), $from, ['note' => 'Softer decline.'])->assertCreated();

        $response->assertExactJson(['version' => [
            'id' => $response->json('version.id'),
            'number' => 2,
            'hash' => $response->json('version.hash'),
            'state' => 'draft',
        ], 'created' => true]);
        $saved = Version::query()->findOrFail($response->json('version.id'));
        $this->assertSame($from->flow_id, $saved->flow_id);
        $this->assertSame(2, $saved->number);
        $this->assertSame('ann@example.test', $saved->author);
        $this->assertSame('Softer decline.', $saved->note);
        $this->assertSame('A new sentence.', collect($saved->graph['nodes'])->firstWhere('id', 'declined')['config']['text']);
        $this->assertSame($saved->hash, $response->json('version.hash'));
        $this->assertSame($before, $this->row($from));
    }

    #[DataProvider('newTriggers')]
    public function test_a_graph_that_starts_at_a_schedule_or_a_webhook_trigger_is_saved_as_the_next_draft(string $type): void
    {
        $this->open();
        $from = $this->version();
        $graph = $this->graphOf();
        $graph['nodes'][0]['type'] = $type;

        $response = $this->save($graph, $from)->assertCreated();

        $saved = Version::query()->findOrFail($response->json('version.id'));
        $this->assertSame([2, 'draft'], [$saved->number, $response->json('version.state')]);
        $this->assertSame($type, $saved->startsAt($this->app->make(Registry::class)));
    }

    /** @return array<string, array{0: string}> */
    public static function newTriggers(): array
    {
        return ['schedule' => ['trigger.schedule'], 'webhook' => ['trigger.webhook']];
    }

    public function test_the_saved_version_holds_the_knowledge_of_the_version_it_was_edited_from(): void
    {
        $this->open();
        $from = $this->version();

        $response = $this->save($this->changed(), $from)->assertCreated();

        $saved = Version::query()->findOrFail($response->json('version.id'));
        $this->assertSame($from->fresh()->knowledge, $saved->knowledge);
        $this->assertSame('We build agent flows for Laravel.', $saved->knowledge['site']['documents'][0]['text']);
        $this->assertStringNotContainsString('agent flows for Laravel', $response->getContent());
        $this->assertStringNotContainsString('Write to the owner', $response->getContent());
        $this->assertSame(['version', 'created'], array_keys($response->json()));
        $this->assertSame(['id', 'number', 'hash', 'state'], array_keys($response->json('version')));
    }

    public function test_an_unchanged_graph_answers_the_version_it_came_from(): void
    {
        $this->open();
        $from = $this->version();
        $this->actingAs(new GenericUser(['id' => 9, 'email' => 'someone@example.test']));
        $before = $this->rows();

        $response = $this->save($this->graphOf(), $from, ['note' => 'A note that is not kept.'])->assertOk();

        $response->assertExactJson(['version' => [
            'id' => $from->getKey(),
            'number' => $from->number,
            'hash' => $from->hash,
            'state' => $from->state,
        ], 'created' => false]);
        $this->assertSame($before, $this->rows());
    }

    public function test_a_version_that_exists_keeps_its_note_author_and_layout_whatever_positions_are_given(): void
    {
        $this->open();
        $from = $this->version();
        $this->actingAs(new GenericUser(['id' => 9, 'email' => 'someone@example.test']));
        $first = $this->save($this->changed(), $from, ['note' => 'First.'])->assertCreated();
        $stored = Version::query()->findOrFail($first->json('version.id'));
        $before = $this->row($stored);
        $this->actingAs(new GenericUser(['id' => 10, 'email' => 'other@example.test']));
        $graph = $this->changed();
        $graph['nodes'][1]['position'] = ['x' => 40, 'y' => 50];

        $again = $this->save($graph, $from, ['note' => 'Second.'])->assertOk();

        $again->assertJsonPath('created', false)->assertJsonPath('version.id', $first->json('version.id'));
        $this->assertSame($before, $this->row($stored));
        $this->assertSame('First.', $stored->fresh()->note);
        $this->assertSame('someone@example.test', $stored->fresh()->author);
        $this->assertSame(2, Version::query()->where('flow_id', $from->flow_id)->count());
    }

    public function test_a_key_removed_gives_the_hash_of_a_file_without_it(): void
    {
        $this->open();
        $from = $this->version();
        $graph = $this->graphOf();
        unset($graph['nodes'][1]['config']['knowledge']);
        $file = $this->fixture('decide');
        $file['flow']['slug'] = 'decide-without';
        $file['version']['graph'] = $graph;
        $imported = $this->app->make(Plexus::class)->import($file);

        $response = $this->save($graph, $from)->assertCreated();

        $this->assertSame($imported->hash, $response->json('version.hash'));
    }

    /** The decide file whose agent names a model and holds an effort, as a host's stored nodes may. */
    private function withEffort(string $slug = 'decide'): array
    {
        $file = $this->fixture('decide');
        $file['flow']['slug'] = $slug;
        $file['version']['graph']['nodes'][1]['config'] += ['model' => 'claude-opus-5-5', 'provider' => 'anthropic', 'options' => ['output_config' => ['effort' => 'high']]];

        return $file;
    }

    public function test_a_stored_effort_saved_back_as_the_dashboard_reads_it_is_the_version_it_came_from(): void
    {
        // A pin: a host's stored graphs may hold options.output_config.effort; the graph as GET versions/{id} gives it, saved back with plexus.efforts set, makes no version and writes no row.
        $this->open();
        $from = $this->app->make(Plexus::class)->import($this->withEffort());
        config(['plexus.efforts' => ['claude-opus-5-5' => ['values' => ['low', 'medium', 'high']]]]);
        $before = $this->rows();

        $read = $this->getJson("/plexus/api/versions/{$from->getKey()}")->assertOk()->json('version.graph');
        $graph = ['schema' => 1, 'nodes' => array_map(fn (array $node) => ['id' => $node['id'], 'type' => $node['type'], 'config' => $node['config']], $read['nodes']), 'edges' => $read['edges']];

        $this->save($graph, $from)->assertOk()->assertJsonPath('created', false)->assertJsonPath('version.hash', $from->hash);
        $this->assertSame($before, $this->rows());
        $this->assertSame(['effort' => 'high'], collect($from->fresh()->graph['nodes'])->firstWhere('id', 'decide')['config']['options']['output_config']);
    }

    public function test_a_stored_effort_sent_back_with_its_keys_reordered_is_the_version_it_came_from(): void
    {
        // A pin: the page's own write-back may reorder a node's config keys; the hash is of the graph's content, so no version is made and no row written.
        $this->open();
        $from = $this->app->make(Plexus::class)->import($this->withEffort());
        config(['plexus.efforts' => ['claude-opus-5-5' => ['values' => ['low', 'medium', 'high']]]]);
        $before = $this->rows();

        $read = $this->getJson("/plexus/api/versions/{$from->getKey()}")->assertOk()->json('version.graph');
        $graph = ['schema' => 1, 'nodes' => array_map(fn (array $node) => ['id' => $node['id'], 'type' => $node['type'], 'config' => array_reverse($node['config'], true)], $read['nodes']), 'edges' => $read['edges']];

        $this->save($graph, $from)->assertOk()->assertJsonPath('created', false)->assertJsonPath('version.hash', $from->hash);
        $this->assertSame($before, $this->rows());
    }

    public function test_neither_the_efforts_config_nor_the_catalogs_efforts_enter_a_versions_hash(): void
    {
        // A pin: the hash covers the graph, its knowledge and the host's components (Version::draft); no stored version's hash may move with this part.
        $before = $this->app->make(Plexus::class)->import($this->withEffort())->hash;
        config(['plexus.efforts' => ['claude-opus-5-5' => ['values' => ['low'], 'provider' => 'openai']]]);

        $this->assertSame($before, $this->app->make(Plexus::class)->import($this->withEffort('decide-again'))->hash);

        config(['plexus.efforts' => ['claude-opus-5-5' => null]]);

        $this->assertSame($before, $this->app->make(Plexus::class)->import($this->withEffort('decide-third'))->hash);
    }

    public function test_positions_sent_are_the_new_versions_layout_and_the_rest_are_carried(): void
    {
        $this->open();
        $from = $this->version();
        $from->update(['layout' => ['route' => ['x' => 5, 'y' => 6], 'decide' => ['x' => 7, 'y' => 8]]]);
        $graph = $this->changed();
        $graph['nodes'][1]['position'] = ['x' => 100, 'y' => 200.5];

        $response = $this->save($graph, $from)->assertCreated();

        $saved = Version::query()->findOrFail($response->json('version.id'));
        $this->assertEquals(['decide' => ['x' => 100, 'y' => 200.5], 'route' => ['x' => 5, 'y' => 6]], $saved->layout);
        $this->assertEquals(['decide' => ['x' => 7, 'y' => 8], 'route' => ['x' => 5, 'y' => 6]], $from->fresh()->layout);
    }

    /** A base of the library with the given documents (none: an empty base). */
    private function library(string $name, array $documents = [['a.md', 'one'], ['b.md', 'two']]): void
    {
        $base = KnowledgeBase::create(['name' => $name]);
        foreach ($documents as $position => [$title, $text]) {
            KnowledgeDocument::create(['base_id' => $base->getKey(), 'position' => $position, 'name' => $title, 'text' => $text, 'bytes' => strlen($text)]);
        }
    }

    /** The queries on the library's tables a call makes, by their SQL or their bindings. */
    private function knowledgeQueries(callable $call): array
    {
        return $this->queriesOnTheLibrary($call);
    }

    private function naming(array $names): array
    {
        $graph = $this->changed();
        $graph['nodes'][1]['config']['knowledge'] = $names;

        return $graph;
    }

    public function test_a_node_naming_a_library_base_the_version_does_not_hold_takes_a_copy_of_it(): void
    {
        $this->open();
        $from = $this->version();
        $this->library('faq');

        $response = $this->save($this->naming(['site', 'faq']), $from)->assertCreated();

        $saved = Version::query()->findOrFail($response->json('version.id'));
        $this->assertSame($from->fresh()->knowledge['site'], $saved->knowledge['site']);
        $this->assertEquals(['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.md', 'text' => 'one'], ['name' => 'b.md', 'text' => 'two']]], $saved->knowledge['faq']);
    }

    public function test_saved_again_with_the_library_changed_and_the_node_still_naming_it_nothing_is_taken_again(): void
    {
        $this->open();
        $from = $this->version();
        $this->library('faq');
        $first = $this->save($this->naming(['site', 'faq']), $from)->assertCreated();
        KnowledgeDocument::query()->update(['text' => 'changed', 'bytes' => 7]);

        $again = $this->save($this->naming(['site', 'faq']), Version::findOrFail($first->json('version.id')))->assertOk();

        $this->assertSame($first->json('version.id'), $again->json('version.id'));
        $this->assertFalse($again->json('created'));
        $this->assertSame('one', Version::findOrFail($first->json('version.id'))->knowledge['faq']['documents'][0]['text']);
    }

    public function test_a_node_that_no_longer_names_a_library_base_leaves_it_out_and_a_base_without_the_key_stays(): void
    {
        $this->open();
        $from = $this->version();
        $this->library('faq');
        $first = Version::findOrFail($this->save($this->naming(['site', 'faq']), $from)->json('version.id'));

        $second = $this->save($this->naming(['site']), $first)->assertCreated();

        $saved = Version::findOrFail($second->json('version.id'));
        $this->assertSame(['site'], array_keys($saved->knowledge));
        $this->assertSame($from->fresh()->knowledge, $saved->knowledge);
    }

    public function test_a_name_neither_the_version_nor_the_library_holds_is_refused_as_it_was(): void
    {
        $this->open();
        $from = $this->version();
        $this->library('empty', []);
        $before = $this->rows();

        $nothing = $this->save($this->naming(['site', 'faq']), $from)->assertStatus(422);
        $empty = $this->save($this->naming(['site', 'empty']), $from)->assertStatus(422);

        $this->assertSame(['knowledge "faq" is not in this version.'], $nothing->json('nodes.decide'));
        $this->assertSame(['knowledge "empty" is not in this version.'], $empty->json('nodes.decide'));
        $this->assertSame($before, $this->rows());
    }

    public function test_a_save_from_a_version_whose_stored_knowledge_is_a_string_holds_none_and_is_refused_as_it_was(): void
    {
        // A base of the library a node names is taken, as from a version that holds none.
        $this->open();
        $from = $this->version();
        $this->library('faq');
        DB::table('plexus_versions')->where('id', $from->getKey())->update(['knowledge' => json_encode('text')]);
        $before = $this->rows();

        $refused = $this->save($this->changed(), $from->fresh())->assertStatus(422);
        $taken = $this->save($this->naming(['faq']), $from->fresh())->assertStatus(201);

        $this->assertSame(['knowledge "site" is not in this version.'], $refused->json('nodes.decide'));
        $this->assertSame(['faq'], array_keys(Version::findOrFail($taken->json('version.id'))->knowledge));
        $this->assertNotSame($before, $this->rows());
    }

    public function test_a_save_that_names_what_the_version_holds_asks_the_library_nothing_and_holds_the_same_knowledge(): void
    {
        $this->open();
        $from = $this->version();
        $this->library('site', [['other.md', 'other']]);
        $response = null;

        $queries = $this->knowledgeQueries(function () use ($from, &$response) {
            $response = $this->save($this->changed(), $from);
        });

        $response->assertCreated();
        $this->assertSame([], $queries);
        $saved = Version::findOrFail($response->json('version.id'));
        $this->assertSame($from->fresh()->knowledge, $saved->knowledge);
        $this->assertSame(json_encode($from->fresh()->knowledge), json_encode($saved->knowledge));
    }

    public function test_the_same_save_on_a_host_that_has_not_run_the_migration_is_a_201(): void
    {
        $this->open();
        $from = $this->version();

        $response = $this->withoutKnowledgeMigration(fn () => $this->save($this->changed(), $from));

        $response->assertCreated();
    }

    public function test_a_name_neither_holds_on_a_host_without_the_migration_is_the_refusal_it_was(): void
    {
        $this->open();
        $from = $this->version();

        $response = $this->withoutKnowledgeMigration(fn () => $this->save($this->naming(['site', 'faq']), $from));

        $response->assertStatus(422);
        $this->assertSame(['knowledge "faq" is not in this version.'], $response->json('nodes.decide'));
    }

    public function test_a_graph_with_problems_stores_nothing_and_names_them_by_node(): void
    {
        $this->open();
        $from = $this->version();
        $graph = $this->changed();
        $graph['nodes'][4]['config']['text'] = 5;
        $graph['nodes'][1]['config']['knowledge'] = ['site', 'faq'];
        $graph['edges'][] = ['from' => 'start', 'port' => 'out', 'to' => 'nowhere'];
        $before = $this->rows();

        $response = $this->save($graph, $from)->assertStatus(422);

        $this->assertSame(['message', 'problems', 'nodes'], array_keys($response->json()));
        $this->assertSame('The graph has problems.', $response->json('message'));
        $this->assertNotSame([], $response->json('problems'));
        $this->assertSame(['knowledge "faq" is not in this version.'], $response->json('nodes.decide'));
        $this->assertNotSame([], $response->json('nodes.answered'));
        $this->assertSame(['answered', 'decide'], collect(array_keys($response->json('nodes')))->sort()->values()->all());
        $this->assertSame($before, $this->rows());
    }

    // Fails without: a port of a loop's step that leads nowhere refused on save, under that step
    public function test_a_loop_whose_step_leads_nowhere_is_not_saved(): void
    {
        $this->open();
        $from = $this->version();

        $response = $this->save($this->withLoop($this->graphOf()), $from)->assertStatus(422);

        $this->assertSame(['first' => [
            'the port else leads nowhere. A step of the loop each_item leads on to a step or back to each_item.',
        ]], $response->json('nodes'));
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
        $from = $this->version();
        $before = $this->rows();

        $response = $this->save($this->renamed($this->graphOf()), $from)->assertStatus(422);

        $this->assertSame('The graph has problems.', $response->json('message'));
        $this->assertSame([], $response->json('problems'));
        $this->assertSame(['reads nodes.decide.structured.kind, and the graph has no node decide'], $response->json('nodes.route'));
        $this->assertSame(['reads nodes.decide.structured.text, and the graph has no node decide'], $response->json('nodes.answered'));
        $this->assertSame(['answered', 'route'], collect(array_keys($response->json('nodes')))->sort()->values()->all());
        $this->assertSame($before, $this->rows());
    }

    /** @return array<string, array{0: mixed, 1: string}> a trigger's input that cannot be read, and its sentence */
    public static function unreadableLists(): array
    {
        return [
            'a field of no type' => [[['name' => 'a', 'type' => 'x']], 'input.a has no type'],
            'a text' => ['x', 'input must be a list of fields'],
        ];
    }

    // Fails without: Graph::inputProblems() merged where ReadsGraphBodies::unread() gives the save its sentences.
    #[DataProvider('unreadableLists')]
    public function test_a_draft_of_a_stored_version_whose_trigger_holds_a_list_that_cannot_be_read_is_refused(mixed $input, string $sentence): void
    {
        $this->open();
        $file = $this->fixture('decide');
        $file['version']['graph']['nodes'][0] = ['id' => 'start', 'type' => 'trigger.manual', 'config' => ['input' => $input]];
        $from = $this->app->make(Plexus::class)->import($file);
        $graph = $file['version']['graph'];
        $graph['nodes'][4]['config']['text'] = 'Answered.';
        $before = $this->rows();

        $response = $this->save($graph, $from)->assertStatus(422);

        $this->assertSame('The graph has problems.', $response->json('message'));
        $this->assertSame([], $response->json('problems'));
        $this->assertSame(['start' => [$sentence]], $response->json('nodes'));
        $this->assertSame($before, $this->rows());
    }

    public function test_a_graph_whose_readings_all_resolve_is_as_before(): void
    {
        $this->open();
        $from = $this->version();

        $this->save($this->changed(), $from)->assertStatus(201);
        $this->assertSame(2, Version::query()->count());
    }

    public function test_the_stale_readings_come_after_the_types_own_problems_and_before_the_knowledges(): void
    {
        $this->open();
        $from = $this->version();
        $graph = $this->graphOf();
        $graph['nodes'][] = ['id' => '7', 'type' => 'agent', 'config' => ['prompt' => '{{ nodes.gone.text }}', 'knowledge' => ['gone']]];
        $graph['edges'][] = ['from' => 'start', 'port' => 'out', 'to' => '7'];

        $problems = $this->save($graph, $from)->assertStatus(422)->json('nodes.7');

        $this->assertCount(3, $problems);
        $this->assertStringContainsString('instructions', $problems[0]);
        $this->assertSame('reads nodes.gone.text, and the graph has no node gone', $problems[1]);
        $this->assertSame('knowledge "gone" is not in this version.', $problems[2]);
    }

    /** @return array<string, array{0: \Closure(array): array, 1: string, 2: string}> a change to the graph, the node it troubles, and its sentence */
    public static function gonePieces(): array
    {
        $answered = fn (string $text) => function (array $graph) use ($text): array {
            $graph['nodes'][4]['config']['text'] = $text;

            return $graph;
        };

        return [
            'a node the graph does not hold' => [$answered('{{ nodes.gone.text }}'), 'answered', 'reads nodes.gone.text, and the graph has no node gone'],
            'a key the node does not give' => [$answered('{{ nodes.decide.structured.txt }}'), 'answered', 'reads nodes.decide.structured.txt, and decide gives no structured.txt'],
            'a field a group of the answer does not hold' => [function (array $graph): array {
                $graph['nodes'][1]['config']['output'] = ['type' => 'object', 'properties' => ['kind' => ['type' => 'string'], 'en' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]]]];
                $graph['nodes'][4]['config']['text'] = '{{ nodes.decide.structured.en.subtitle }}';

                return $graph;
            }, 'answered', 'reads nodes.decide.structured.en.subtitle, and decide gives no structured.en.subtitle'],
            'a field the record does not have' => [function (array $graph): array {
                $graph['nodes'][0] = ['id' => 'start', 'type' => 'trigger.record', 'config' => ['record' => 'order', 'on' => ['created']]];
                $graph['nodes'][4]['config']['text'] = '{{ input.fields.zzz }}';

                return $graph;
            }, 'answered', 'reads input.fields.zzz, and the record order has no field zzz'],
            'an argument the tool does not name' => [function (array $graph): array {
                $graph['nodes'][] = ['id' => 'look', 'type' => 'tool', 'config' => ['tool' => 'lookup', 'arguments' => ['q' => 'x', 'extra' => 'y']]];
                $graph['edges'][0] = ['from' => 'start', 'port' => 'out', 'to' => 'look'];
                $graph['edges'][] = ['from' => 'look', 'port' => 'out', 'to' => 'decide'];

                return $graph;
            }, 'look', 'lookup takes no argument named extra'],
        ];
    }

    // Fails without: ReadsGraphBodies::unread() taking Pieces' gone sentences, with the tools' arguments, where it took Graph::unread()'s.
    #[DataProvider('gonePieces')]
    public function test_a_draft_that_holds_a_gone_piece_is_refused_with_its_sentence(\Closure $change, string $id, string $sentence): void
    {
        $this->open();
        $registry = $this->app->make(Registry::class);
        $registry->record('order', 'App\\Order', ['id' => 'integer', 'status']);
        $registry->tool('lookup', LookupTool::class);
        $from = $this->version();
        $before = $this->rows();

        $response = $this->save($change($this->graphOf()), $from)->assertStatus(422);

        $this->assertSame('The graph has problems.', $response->json('message'));
        $this->assertSame([], $response->json('problems'));
        $this->assertSame([$id => [$sentence]], $response->json('nodes'));
        $this->assertSame($before, $this->rows());
    }

    // Fails without: ToolDescriptions::read() taking a schema that names no argument as not said, so no argument is judged.
    public function test_a_draft_whose_tool_names_no_argument_in_its_schema_is_saved_with_the_arguments_its_node_gives(): void
    {
        $this->open();
        $this->app->make(Registry::class)->tool('quiet', QuietTool::class);
        $from = $this->version();
        $graph = $this->graphOf();
        $graph['nodes'][] = ['id' => 'look', 'type' => 'tool', 'config' => ['tool' => 'quiet', 'arguments' => ['to' => 'x']]];
        $graph['edges'][0] = ['from' => 'start', 'port' => 'out', 'to' => 'look'];
        $graph['edges'][] = ['from' => 'look', 'port' => 'out', 'to' => 'decide'];

        $this->save($graph, $from)->assertStatus(201);
    }

    // Fails without: the save asking Pieces of the graph sent, so a gone piece a stored version already holds refuses it until the piece changes.
    public function test_a_draft_of_a_stored_version_that_holds_a_gone_piece_is_refused_until_the_piece_is_changed(): void
    {
        $this->open();
        $file = $this->fixture('decide');
        $file['version']['graph']['nodes'][4]['config']['text'] = '{{ nodes.decide.structured.txt }}';
        $from = $this->app->make(Plexus::class)->import($file);
        $graph = $file['version']['graph'];
        $graph['nodes'][3]['config']['text'] = 'A new sentence.';

        $refused = $this->save($graph, $from)->assertStatus(422);
        $this->assertSame(['answered' => ['reads nodes.decide.structured.txt, and decide gives no structured.txt']], $refused->json('nodes'));
        $this->assertSame(1, Version::query()->count());

        $graph['nodes'][4]['config']['text'] = '{{ nodes.decide.structured.text }}';
        $this->save($graph, $from)->assertStatus(201);
        $this->assertSame(2, Version::query()->count());
    }

    public function test_the_judges_path_to_a_node_that_is_not_there_refuses_the_save_as_the_graphs_own_problem(): void
    {
        $this->open();
        $from = $this->version();
        $this->storeCases(['asked' => 'nodes.decide.structured.text']);
        $before = $this->rows();

        $response = $this->save($this->renamed($this->graphOf()), $from)->assertStatus(422);

        $this->assertSame(
            ["The cases' judge is shown nodes.decide.structured.text, and the graph has no node decide."],
            $response->json('problems'),
        );
        $this->assertSame($before, $this->rows());

        $this->save($this->changed(), $from)->assertStatus(201);
    }

    public function test_no_cases_no_judge_no_path_or_cases_that_cannot_be_read_here_are_as_before(): void
    {
        $this->open();
        $from = $this->version();
        $stale = $this->renamed($this->graphOf());

        $answers = ['no cases' => $this->save($stale, $from)->assertStatus(422)->json('problems')];

        $this->storeCases(null);
        $answers['cases and no judge'] = $this->save($stale, $from)->assertStatus(422)->json('problems');

        $this->storeCases([]);
        $answers['a judge and no path'] = $this->save($stale, $from)->assertStatus(422)->json('problems');

        $this->storeCases(['asked' => 'nodes.decide.structured.text']);
        // Written around the model, which refuses a set that does not read.
        Flow::query()->where('slug', 'decide')->firstOrFail()->forceFill(['cases' => ['runs' => 'many'] + $this->fixture('decide.cases') + ['judge' => ['asked' => 'nodes.decide.structured.text']]])->saveQuietly();
        $answers['cases that cannot be read'] = $this->save($stale, $from)->assertStatus(422)->json('problems');

        foreach ($answers as $label => $problems) {
            $this->assertSame([], $problems, $label);
        }
    }

    // Fails without: ReadsGraphBodies::unread() asks caseSetOrProblems(), so a throwing check leaves the case set unlooked-at as a set that does not validate does
    public function test_a_check_that_now_throws_saves_and_refuses_as_cases_that_cannot_be_read_do(): void
    {
        $this->open();
        $from = $this->version();
        $this->storeCases(['asked' => 'nodes.decide.structured.text']);
        $stale = $this->renamed($this->graphOf());

        $answers = [];
        foreach (['no longer validates' => fn () => 'never', 'throws' => fn () => throw new \RuntimeException('The host broke.')] as $name => $check) {
            $this->app->make(Registry::class)->check('ends_at', $check, ['node']);
            Exceptions::fake();
            $refused = $this->save($stale, $from);
            $changed = $this->changed();
            $changed['nodes'][3]['config']['text'] = "A sentence for {$name}.";
            $saved = $this->save($changed, $from);
            $answers[$name] = [$refused->status(), $refused->getContent(), $saved->status()];
        }

        $this->assertSame($answers['no longer validates'], $answers['throws']);
        $this->assertSame(422, $answers['throws'][0]);
        $this->assertSame([], json_decode($answers['throws'][1], true)['problems']);
        $this->assertSame(201, $answers['throws'][2]);
        $this->assertStringNotContainsString('The host broke.', $answers['throws'][1]);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
    }

    public function test_the_nodes_are_an_object_when_their_ids_are_digits(): void
    {
        $this->open();
        $from = $this->version();
        $graph = $this->graphOf();
        $graph['nodes'][] = ['id' => '0', 'type' => 'agent', 'config' => ['knowledge' => ['gone']]];
        $graph['nodes'][] = ['id' => '1', 'type' => 'agent', 'config' => ['knowledge' => ['gone']]];
        $graph['edges'][] = ['from' => 'start', 'port' => 'out', 'to' => '0'];
        $graph['edges'][] = ['from' => 'start', 'port' => 'out', 'to' => '1'];

        $response = $this->save($graph, $from)->assertStatus(422);

        $this->assertStringContainsString('"nodes":{"0":[', $response->getContent());
        $this->assertStringContainsString('"1":[', $response->getContent());
        $this->assertContains('knowledge "gone" is not in this version.', $response->json('nodes.0'));
    }

    public function test_the_nodes_are_an_empty_object_when_only_the_graph_has_problems(): void
    {
        $this->open();
        $from = $this->version();
        $graph = $this->graphOf();
        $graph['edges'][] = ['from' => 'start', 'port' => 'out', 'to' => 'nowhere'];

        $response = $this->save($graph, $from)->assertStatus(422);

        $this->assertStringContainsString('"nodes":{}', $response->getContent());
        $this->assertNotSame([], $response->json('problems'));
    }

    public function test_a_version_of_another_flow_cannot_be_edited_from(): void
    {
        $this->open();
        $this->version();
        $other = $this->version('classify');
        $before = $this->rows();

        $this->save($this->changed(), $other)->assertStatus(422)->assertExactJson(['message' => 'from must be a version of this flow.']);

        $this->assertSame($before, $this->rows());
    }

    public function test_one_with_no_name_saves_a_version_with_no_author(): void
    {
        $this->open();
        $from = $this->version();

        $response = $this->save($this->changed(), $from)->assertCreated();

        $this->assertNull(Version::query()->findOrFail($response->json('version.id'))->author);
    }

    public function test_the_author_is_what_the_hosts_resolver_says(): void
    {
        $this->open();
        $from = $this->version();
        Facade::actor(fn () => 'ops-team');

        $response = $this->save($this->changed(), $from)->assertCreated();

        $this->assertSame('ops-team', Version::query()->findOrFail($response->json('version.id'))->author);
    }

    public function test_a_blank_note_or_none_is_stored_as_none(): void
    {
        $this->open();
        $from = $this->version();

        foreach (['', '   ', null, "\u{00A0}", "\u{2003} \u{00A0}\u{3000}", "\t\n"] as $i => $note) {
            $graph = $this->graphOf();
            $graph['nodes'][3]['config']['text'] = "Sentence {$i}.";
            $response = $this->save($graph, $from, ['note' => $note])->assertCreated();
            $this->assertNull(Version::query()->findOrFail($response->json('version.id'))->note);
        }
        $graph = $this->graphOf();
        $graph['nodes'][3]['config']['text'] = 'No note at all.';
        $response = $this->save($graph, $from)->assertCreated();
        $this->assertNull(Version::query()->findOrFail($response->json('version.id'))->note);
    }

    public function test_a_note_of_two_thousand_characters_is_kept_whole_and_counted_as_characters(): void
    {
        $this->open();
        $from = $this->version();
        $note = str_repeat('ž', 2000);

        $response = $this->save($this->changed(), $from, ['note' => $note])->assertCreated();

        $this->assertSame($note, Version::query()->findOrFail($response->json('version.id'))->note);
    }

    /** A version whose agent holds whole-number floats, as a flow file may: 1.0, 0.0 and a nested 2.0 (a hash is taken of JSON, where 1.0 is written 1). */
    private function floaty(): Version
    {
        $file = $this->fixture('decide');
        $file['version']['graph']['nodes'][1]['config']['options'] = ['temperature' => 1.0, 'seed' => 0.0, 'nested' => ['top_p' => 2.0]];

        return $this->app->make(Plexus::class)->import($file);
    }

    /** The graph of {@see floaty()} as the browser sends it back: JSON has one kind of number, and 1.0 arrives as 1. */
    private function floatyAsSent(): array
    {
        $graph = $this->graphOf();
        $graph['nodes'][1]['config']['options'] = ['temperature' => 1, 'seed' => 0, 'nested' => ['top_p' => 2]];

        return $graph;
    }

    public function test_a_graph_sent_back_with_its_floats_as_integers_is_the_version_it_came_from(): void
    {
        $this->open();
        $from = $this->floaty();
        $before = $this->rows();

        $response = $this->save($this->floatyAsSent(), $from)->assertOk();

        $response->assertJsonPath('created', false)->assertJsonPath('version.id', $from->getKey());
        $this->assertSame($before, $this->rows());
    }

    public function test_one_key_really_changed_makes_a_version_that_keeps_the_nodes_it_did_not_change(): void
    {
        $this->open();
        $from = $this->floaty();
        $graph = $this->floatyAsSent();
        $graph['nodes'][3]['config']['text'] = 'A new sentence.';

        $response = $this->save($graph, $from)->assertCreated();

        $saved = Version::query()->findOrFail($response->json('version.id'));
        $decide = collect($saved->graph['nodes'])->firstWhere('id', 'decide');
        $this->assertEquals(['temperature' => 1, 'seed' => 0, 'nested' => ['top_p' => 2]], $decide['config']['options']);
        $this->assertSame('A new sentence.', collect($saved->graph['nodes'])->firstWhere('id', 'declined')['config']['text']);
    }

    public function test_a_float_changed_in_the_node_that_holds_it_is_saved_as_sent(): void
    {
        $this->open();
        $from = $this->floaty();
        $graph = $this->floatyAsSent();
        $graph['nodes'][1]['config']['options']['temperature'] = 0.5;

        $response = $this->save($graph, $from)->assertCreated();

        $saved = Version::query()->findOrFail($response->json('version.id'));
        $this->assertSame(0.5, collect($saved->graph['nodes'])->firstWhere('id', 'decide')['config']['options']['temperature']);
    }

    public function test_a_string_where_a_number_is_stored_is_a_change(): void
    {
        $this->open();
        $from = $this->floaty();
        $graph = $this->floatyAsSent();
        $graph['nodes'][1]['config']['options']['temperature'] = '1';

        $this->save($graph, $from)->assertCreated();
    }

    public function test_an_older_version_gives_its_own_knowledge_not_the_latests(): void
    {
        $this->open();
        $old = $this->version();
        $file = $this->fixture('decide');
        $file['version']['graph']['nodes'][3]['config']['text'] = 'The newer sentence.';
        $file['version']['knowledge']['site']['documents'][0]['text'] = 'A newer text of the services.';
        $latest = $this->app->make(Plexus::class)->import($file);
        $this->assertSame(2, $latest->number);

        $response = $this->save($file['version']['graph'], $old)->assertCreated();

        $response->assertJsonPath('version.number', 3);
        $this->assertStringNotContainsString('agent flows for Laravel', $response->getContent());
        $row = $this->row(Version::query()->findOrFail($response->json('version.id')));
        $this->assertStringContainsString('We build agent flows for Laravel.', $row['knowledge']);
        $this->assertStringNotContainsString('A newer text', $row['knowledge']);
    }

    public static function states(): array
    {
        return [['active'], ['passed'], ['draft']];
    }

    #[DataProvider('states')]
    public function test_a_version_in_any_state_is_edited_into_a_draft_and_left_whole(string $state): void
    {
        $this->open();
        $from = $this->version();
        DB::table('plexus_versions')->where('id', $from->getKey())->update(['state' => $state]);
        $before = $this->row($from);

        $response = $this->save($this->changed(), $from)->assertCreated();

        $response->assertJsonPath('version.state', 'draft');
        $this->assertSame($before, $this->row($from));
    }

    public function test_a_version_this_application_can_no_longer_read_is_edited_from(): void
    {
        $this->open();
        $from = $this->version();
        $stored = json_decode($this->row($from)['graph'], true);
        $stored['nodes'][] = ['id' => 'old', 'type' => 'host.gone', 'config' => ['x' => 1]];
        DB::table('plexus_versions')->where('id', $from->getKey())->update(['graph' => json_encode($stored)]);

        $response = $this->save($this->changed(), $from)->assertCreated();

        $this->assertStringNotContainsString('host.gone', $this->row(Version::query()->findOrFail($response->json('version.id')))['graph']);
    }

    public function test_an_unchanged_graph_with_a_position_on_every_node_leaves_that_versions_whole_row_alone(): void
    {
        $this->open();
        $from = $this->version();
        $from->update(['layout' => ['route' => ['x' => 5, 'y' => 6]]]);
        $this->travel(1)->hour();
        $before = $this->row($from);
        $graph = $this->graphOf();
        foreach ($graph['nodes'] as $i => $node) {
            $graph['nodes'][$i]['position'] = ['x' => 10 + $i, 'y' => 20 + $i];
        }

        $this->save($graph, $from)->assertOk()->assertJsonPath('created', false)->assertJsonPath('version.id', $from->getKey());

        $this->assertSame($before, $this->row($from));
    }

    public function test_an_equal_graph_saved_by_one_who_may_edit_and_not_change_changes_no_row(): void
    {
        $from = $this->version();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        Gate::define('changePlexus', fn (?Authenticatable $user) => false);
        $this->travel(1)->hour();
        $before = $this->rows();
        $graph = $this->graphOf();
        foreach ($graph['nodes'] as $i => $node) {
            $graph['nodes'][$i]['position'] = ['x' => 10 + $i, 'y' => 20 + $i];
        }

        $this->save($graph, $from)->assertOk()->assertJsonPath('created', false);

        $this->assertSame($before, $this->rows());
    }

    public function test_the_loser_of_two_saves_at_the_same_moment_is_told_to_save_again(): void
    {
        $this->open();
        $from = $this->version();
        $competing = $this->row($from);
        unset($competing['id']);
        $done = false;
        // Another save lands between this one's reading of the highest number and its insert.
        Version::creating(function (Version $version) use (&$done, $competing) {
            if ($done) {
                return;
            }
            $done = true;
            DB::table('plexus_versions')->insert(['number' => $version->number, 'hash' => 'another-save'] + $competing);
        });

        $this->save($this->changed(), $from)->assertStatus(409)
            ->assertExactJson(['message' => 'Another version was saved at the same moment: save again.']);

        // Saving again is what the sentence asks, and now it goes through.
        $this->save($this->changed(), $from)->assertCreated();
    }

    public static function refusals(): array
    {
        $graph = '{"schema": 1, "nodes": [], "edges": []}';
        $object = 'graph must be an object.';
        $from = 'from must be a version of this flow.';
        $note = 'note must be text of at most 2,000 characters.';
        $finite = 'A number in the graph is not finite.';
        $node = fn (string $rest) => '{"graph": {"nodes": [{"id": "a", "type": "output"'.$rest.'}], "edges": []}, "from": FROM}';

        return [
            'not json' => ['graph=1', $object],
            'empty body' => ['', $object],
            'a list at the top' => ['[]', $object],
            'no graph' => ['{"from": FROM}', $object],
            'graph null' => ['{"graph": null, "from": FROM}', $object],
            'graph a list' => ['{"graph": [], "from": FROM}', $object],
            'graph a string' => ['{"graph": "x", "from": FROM}', $object],
            'the graph before from' => ['{"graph": 5, "from": "x"}', $object],
            'INF in a config' => [$node(', "config": {"x": 1e999}'), $finite],
            '-INF in a position' => [$node(', "position": {"x": -1e999, "y": 0}'), $finite],
            'INF before from is judged' => ['{"graph": {"schema": 1e999}, "from": "x"}', $finite],
            'no from' => ['{"graph": '.$graph.'}', $from],
            'from null' => ['{"graph": '.$graph.', "from": null}', $from],
            'from a float' => ['{"graph": '.$graph.', "from": 1.5}', $from],
            'from a bool' => ['{"graph": '.$graph.', "from": true}', $from],
            'from a list' => ['{"graph": '.$graph.', "from": [1]}', $from],
            'from an object' => ['{"graph": '.$graph.', "from": {}}', $from],
            'from not digits' => ['{"graph": '.$graph.', "from": "1x"}', $from],
            'from empty' => ['{"graph": '.$graph.', "from": ""}', $from],
            'from negative' => ['{"graph": '.$graph.', "from": -1}', $from],
            'from zero' => ['{"graph": '.$graph.', "from": 0}', $from],
            'from naming no version' => ['{"graph": '.$graph.', "from": 99999}', $from],
            'from beyond the range of an integer' => ['{"graph": '.$graph.', "from": 99999999999999999999}', $from],
            'from a long string of digits' => ['{"graph": '.$graph.', "from": "'.str_repeat('9', 40).'"}', $from],
            'note a number' => ['{"graph": '.$graph.', "from": FROM, "note": 5}', $note],
            'note a list' => ['{"graph": '.$graph.', "from": FROM, "note": ["x"]}', $note],
            'note an object' => ['{"graph": '.$graph.', "from": FROM, "note": {}}', $note],
            'note a bool' => ['{"graph": '.$graph.', "from": FROM, "note": false}', $note],
            'note too long' => ['{"graph": '.$graph.', "from": FROM, "note": "'.str_repeat('ž', 2001).'"}', $note],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_is_a_422_with_one_sentence_and_stores_nothing(string $body, string $message): void
    {
        $this->open();
        $from = $this->version();
        $before = $this->rows();

        $this->submit(str_replace('FROM', (string) $from->getKey(), $body))->assertStatus(422)->assertExactJson(['message' => $message]);

        $this->assertSame($before, $this->rows());
    }

    public function test_a_driver_that_answers_keys_as_strings_does_not_refuse_the_save(): void
    {
        $this->open();
        $from = $this->version();
        // As a driver without native types answers: the key of a row read is a numeric string.
        Version::retrieved(function (Version $version) {
            $version->setRawAttributes(['flow_id' => (string) $version->getRawOriginal('flow_id')] + $version->getAttributes(), true);
        });

        $this->assertSame((string) $from->flow_id, Version::query()->find($from->getKey())->flow_id);
        $this->save($this->changed(), $from)->assertCreated();
    }

    public function test_a_flow_that_does_not_exist_is_not_found_before_the_body_is_read(): void
    {
        $this->open();
        $this->version();

        $this->submit('', 'nothing-here', 'text/plain')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->submit('{}', 'nothing-here')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->submit('{}', 'DECIDE')->assertNotFound();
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
        $this->version();

        $this->submit($body, 'decide', $type)->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
    }

    public function test_it_needs_the_ability_to_edit(): void
    {
        $from = $this->version();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('changePlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => $user !== null && $user->getAuthIdentifier() === 1);

        $this->save($this->changed(), $from)->assertForbidden();
        $this->actingAs(new GenericUser(['id' => 2]));
        $this->save($this->changed(), $from)->assertForbidden();
        $this->assertSame(1, Version::query()->count());
        $this->actingAs(new GenericUser(['id' => 1]));
        $this->save($this->changed(), $from)->assertCreated();
    }

    public function test_the_gates_are_asked_before_the_flow_or_the_body(): void
    {
        $this->open();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        $this->submit('', 'nothing-here', 'text/plain')->assertForbidden();

        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);
        $this->submit('', 'nothing-here', 'text/plain')->assertForbidden();
    }

    public function test_the_route_has_its_name_and_a_put_is_a_405(): void
    {
        $this->open();

        $this->assertSame('/plexus/api/flows/decide/versions', route('plexus.api.flows.versions.store', ['slug' => 'decide'], false));
        $this->putJson('/plexus/api/flows/decide/versions', [])->assertStatus(405);
        $this->deleteJson('/plexus/api/flows/decide/versions')->assertStatus(405);
    }

    /** A skill of the library, as the dashboard saves one. */
    private function skill(string $instructions = 'Write it short.', array $tools = [], string $name = 'draft-message'): Skill
    {
        return Skill::query()->updateOrCreate(['name' => $name], ['description' => 'Drafts a message.', 'instructions' => $instructions, 'tools' => $tools]);
    }

    /** The decide graph, its agent naming these skills with the turns a load needs, and its declined text changed. */
    private function skilled(array $skills = ['draft-message'], string $text = 'A new sentence.'): array
    {
        $graph = $this->graphOf();
        $graph['nodes'][1]['config']['skills'] = $skills;
        $graph['nodes'][1]['config']['max_steps'] = 3;
        $graph['nodes'][3]['config']['text'] = $text;

        return $graph;
    }

    /** @return list<string> every query the callback made that names the library's table */
    private function libraryQueries(callable $call): array
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'plexus_skills')) {
                $queries[] = $query->sql;
            }
        });
        $call();

        return $queries;
    }

    public function test_a_save_takes_the_librarys_current_text_though_the_version_saved_from_holds_an_older_one(): void
    {
        $this->open();
        config(['plexus.skills.paths' => []]);
        $this->skill('Write it short.');
        $first = Version::query()->findOrFail($this->save($this->skilled(), $this->version())->assertCreated()->json('version.id'));
        $this->assertSameStored(['draft-message' => ['description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => []]], $first->skills);

        $this->skill('Write it long.');
        $second = Version::query()->findOrFail($this->save($this->skilled(text: 'Another sentence.'), $first)->assertCreated()->json('version.id'));

        $this->assertSame('Write it long.', $second->skills['draft-message']['instructions']);
        $this->assertSame('Write it short.', $first->fresh()->skills['draft-message']['instructions']);
    }

    public function test_a_skill_the_library_no_longer_has_is_kept_from_the_version_saved_from(): void
    {
        $this->open();
        config(['plexus.skills.paths' => []]);
        $this->skill('Write it short.');
        $first = Version::query()->findOrFail($this->save($this->skilled(), $this->version())->assertCreated()->json('version.id'));
        Skill::query()->delete();

        $second = Version::query()->findOrFail($this->save($this->skilled(text: 'Another sentence.'), $first)->assertCreated()->json('version.id'));

        $this->assertNotSame($first->getKey(), $second->getKey());
        $this->assertSame($first->skills, $second->skills);
    }

    public function test_a_save_whose_agent_no_longer_names_the_skill_the_version_saved_from_holds_holds_none(): void
    {
        $this->open();
        config(['plexus.skills.paths' => []]);
        $this->skill('Write it short.');
        $first = Version::query()->findOrFail($this->save($this->skilled(), $this->version())->assertCreated()->json('version.id'));
        $this->assertNotNull($first->skills);

        $second = Version::query()->findOrFail($this->save($this->skilled([], 'Another sentence.'), $first)->assertCreated()->json('version.id'));

        $this->assertNotSame($first->getKey(), $second->getKey());
        $this->assertNull($second->skills);
        $this->assertNull(DB::table('plexus_versions')->where('id', $second->getKey())->value('skills'));
    }

    public function test_a_skill_neither_the_library_nor_the_version_saved_from_holds_is_a_problem_under_its_node(): void
    {
        $this->open();
        config(['plexus.skills.paths' => []]);
        $from = $this->version();
        $graph = $this->skilled();
        $graph['nodes'][1]['config']['knowledge'] = ['site', 'faq'];
        $before = $this->rows();

        $response = $this->save($graph, $from)->assertStatus(422);

        $this->assertSame('The graph has problems.', $response->json('message'));
        $this->assertSame([], $response->json('problems'));
        // After the knowledge's, as the check puts them.
        $this->assertSame(['knowledge "faq" is not in this version.', 'skill "draft-message" is not in the library.'], $response->json('nodes.decide'));
        $this->assertSame(['decide'], array_keys($response->json('nodes')));
        $this->assertSame($before, $this->rows());
    }

    public function test_without_the_skills_migration_a_files_skill_is_not_in_the_library_and_the_save_says_so(): void
    {
        $this->open();
        $base = sys_get_temp_dir().'/plexus-save-skills-'.bin2hex(random_bytes(4));
        config(['plexus.skills.paths' => [$base]]);
        File::ensureDirectoryExists($base.'/draft-message');
        file_put_contents($base.'/draft-message/SKILL.md', "---\ndescription: Drafts a message.\n---\nWrite it short.\n");
        $from = $this->version();

        try {
            $response = $this->withoutSkillsMigration(fn () => $this->save($this->skilled(), $from));
        } finally {
            File::deleteDirectory($base);
        }

        $response->assertStatus(422);
        $this->assertSame(['skill "draft-message" is not in the library.'], $response->json('nodes.decide'));
    }

    public function test_a_skill_whose_tool_is_not_registered_is_a_problem_under_its_node(): void
    {
        $this->open();
        config(['plexus.skills.paths' => []]);
        $this->skill('Write it short.', ['send_message']);
        $from = $this->version();
        $before = $this->rows();

        $response = $this->save($this->skilled(), $from)->assertStatus(422);

        $this->assertSame(['skill "draft-message" brings the tool "send_message", which is not registered.'], $response->json('nodes.decide'));
        $this->assertSame($before, $this->rows());
    }

    public function test_a_skill_that_brings_tools_with_two_turns_is_a_problem_under_its_node(): void
    {
        $this->open();
        config(['plexus.skills.paths' => []]);
        $this->app->make(Registry::class)->tool('send_message', fn () => null);
        $this->skill('Write it short.', ['send_message']);
        $from = $this->version();
        $graph = $this->skilled();
        $graph['nodes'][1]['config']['max_steps'] = 2;

        $response = $this->save($graph, $from)->assertStatus(422);

        $this->assertSame(
            ['skill "draft-message" brings tools, so the agent needs max_steps of at least 3: a turn to load it, a turn to call a tool and a turn to answer.'],
            $response->json('nodes.decide'),
        );
        $graph['nodes'][1]['config']['max_steps'] = 3;
        $this->save($graph, $from)->assertCreated();
    }

    public function test_the_library_is_read_once_for_a_save_whatever_its_agents_name(): void
    {
        $this->open();
        config(['plexus.skills.paths' => []]);
        $this->skill('Write it short.');
        $this->skill('Say it plainly.', name: 'plain-words');
        $from = $this->version();
        $graph = $this->skilled(['draft-message', 'plain-words']);
        $graph['nodes'][] = ['id' => 'second', 'type' => 'agent', 'config' => ['instructions' => 'Help.', 'max_steps' => 2, 'skills' => ['plain-words']]];
        // Between the trigger and decide: one edge may leave a port.
        foreach ($graph['edges'] as &$edge) {
            $edge['to'] = $edge['from'] === 'start' ? 'second' : $edge['to'];
        }
        unset($edge);
        $graph['edges'][] = ['from' => 'second', 'port' => 'out', 'to' => 'decide'];

        $queries = $this->libraryQueries(fn () => $this->save($graph, $from)->assertCreated());

        // One read of the rows. The test runs inside a transaction, as a host's call may, so the library asks the
        // schema first whether its table is there (LibraryOutsideATransactionTest shows the one query outside one).
        $this->assertCount(1, array_filter($queries, fn (string $sql) => str_starts_with($sql, 'select * from')));
    }

    public function test_a_graph_that_names_no_skill_never_reads_the_library_and_saves_without_its_table(): void
    {
        $this->open();
        $from = $this->version();

        [$queries, $saved] = $this->withoutSkillsTable(fn () => [
            $this->libraryQueries(fn () => $this->save($this->changed(), $from)->assertCreated()),
            Version::query()->orderByDesc('number')->first()->skills,
        ]);

        $this->assertSame([], $queries);
        $this->assertNull($saved);
    }
}
