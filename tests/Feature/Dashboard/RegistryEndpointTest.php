<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Guards;
use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\GroupedNode;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\Support\QuietTool;
use NeuroMomentum\Plexus\Tests\Support\WithoutKnowledgeMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

class RegistryEndpointTest extends TestCase
{
    // The answer lists the library, whose skills saved in the dashboard are rows.
    use RefreshDatabase;
    use WithoutKnowledgeMigration;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private const Q = ['name' => 'q', 'description' => null, 'type' => 'string', 'required' => true];

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    // Fails without: the keys records and events of the answer.
    public function test_the_registry_lists_the_records_and_events_an_application_names_and_none_by_default(): void
    {
        $this->getJson('/plexus/api/registry')->assertOk()->assertJsonPath('records', [])->assertJsonPath('events', []);

        $registry = $this->app->make(Registry::class);
        $registry->record('orders', 'App\\Order', ['total', 'id']);
        $registry->record('accounts', 'App\\Account', ['email']);
        $registry->event('shipped', 'App\\Shipped', fn () => []);
        $registry->event('paid', 'App\\Paid', fn () => []);

        $answer = $this->getJson('/plexus/api/registry')->assertOk();
        $this->assertSame(['accounts', 'orders'], array_column($answer->json('records'), 'name'));
        $this->assertSame([['email'], ['id', 'total']], array_column($answer->json('records'), 'fields'));
        $this->assertSame(['paid', 'shipped'], $answer->json('events'));
        $this->assertSame([], $answer->json('sources'));
    }

    // Fails without: `typed` on each record and `event_details`, each field's type read by RecordSource::typed()
    public function test_the_registry_gives_each_field_of_a_record_and_of_an_event_its_type(): void
    {
        $this->getJson('/plexus/api/registry')->assertOk()->assertJsonPath('event_details', []);

        $registry = $this->app->make(Registry::class);
        $registry->record('orders', 'App\\Order', ['tags' => 'number[]', 'note', 'id' => 'integer']);
        $registry->event('shipped', 'App\\Shipped', fn () => []);
        $registry->event('paid', 'App\\Paid', fn () => [], holds: ['total' => 'number', 'email', 'lines' => 'string[]']);

        $answer = $this->getJson('/plexus/api/registry')->assertOk();
        $this->assertSame([[
            'name' => 'orders',
            'fields' => ['id', 'note', 'tags'],
            'typed' => [
                ['name' => 'id', 'type' => 'integer', 'list' => false],
                ['name' => 'note', 'type' => 'any', 'list' => false],
                ['name' => 'tags', 'type' => 'number', 'list' => true],
            ],
        ]], $answer->json('records'));
        $this->assertSame([
            ['name' => 'paid', 'holds' => [
                ['name' => 'email', 'type' => 'any', 'list' => false],
                ['name' => 'lines', 'type' => 'string', 'list' => true],
                ['name' => 'total', 'type' => 'number', 'list' => false],
            ]],
            ['name' => 'shipped', 'holds' => []],
        ], $answer->json('event_details'));
        $this->assertSame(['paid', 'shipped'], $answer->json('events'));
    }

    public function test_the_registry_lists_the_built_in_node_types_and_what_each_is(): void
    {
        $nodes = collect($this->getJson('/plexus/api/registry')->assertOk()->json('nodes'))->keyBy('type');

        $this->assertSame([true, false], [$nodes['trigger.chat']['trigger'], $nodes['trigger.chat']['calls_model']]);
        foreach (['trigger.schedule', 'trigger.webhook'] as $type) {
            $this->assertSame([true, false, ['input']], [$nodes[$type]['trigger'], $nodes[$type]['calls_model'], array_column($nodes[$type]['form'], 'key')], $type);
        }
        $this->assertSame([false, true], [$nodes['agent']['trigger'], $nodes['agent']['calls_model']]);
        $this->assertSame([false, false], [$nodes['output']['trigger'], $nodes['output']['calls_model']]);
        $this->assertSame('instructions', $nodes['agent']['form'][0]['key']);
        $this->assertSame(['input'], array_column($nodes['trigger.chat']['form'], 'key'));
        $this->assertSame([false, false, ['flow', 'input']], [$nodes['subflow']['trigger'], $nodes['subflow']['calls_model'], array_column($nodes['subflow']['form'], 'key')]);

        $types = $nodes->keys()->all();
        $sorted = $types;
        sort($sorted);
        $this->assertSame($sorted, $types);
    }

    public function test_the_agents_structured_answer_is_a_schema_field(): void
    {
        $agent = collect($this->getJson('/plexus/api/registry')->assertOk()->json('nodes'))->firstWhere('type', 'agent');
        $output = collect($agent['form'])->firstWhere('key', 'output');

        $this->assertSame([
            'key' => 'output',
            'label' => 'Structured answer',
            'kind' => 'schema',
            'help' => 'Name fields here when later steps need parts of the answer, as a number of stars or a list of titles. The model must then answer in these fields, and a condition or a text after this step can read each one. Leave it empty for an answer in plain text.',
            'section' => 'answer',
        ], $output);
    }

    public function test_a_hosts_components_are_listed_beside_the_built_in_ones(): void
    {
        $registry = $this->app->make(Registry::class);
        $registry->tool('lookup', 'Some\\Tool');
        $registry->guard('max_length', fn () => '');
        $registry->history('last_four', fn () => []);
        $registry->source('handbook', fn () => []);

        $response = $this->getJson('/plexus/api/registry')->assertOk();

        $this->assertContains('lookup', $response->json('tools'));
        $this->assertContains('max_length', $response->json('guards'));
        $this->assertContains('not_empty', $response->json('guards'));
        $this->assertContains('last_four', $response->json('histories'));
        $this->assertContains('thread', $response->json('histories'));
        $this->assertSame(['handbook'], $response->json('sources'));
    }

    public function test_a_node_type_that_only_implements_the_interface_is_listed_with_an_empty_form(): void
    {
        $this->app->make(Registry::class)->node(new class implements NodeType
        {
            public function type(): string
            {
                return 'host.raw';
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
                return true;
            }

            public function bounds(): array
            {
                return [];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                throw new \LogicException('not run in this test');
            }
        });

        $raw = collect($this->getJson('/plexus/api/registry')->assertOk()->json('nodes'))->firstWhere('type', 'host.raw');

        $this->assertSame(['type' => 'host.raw', 'trigger' => false, 'calls_model' => true, 'form' => [], 'says' => null, 'sections' => []], array_diff_key($raw, ['failure' => true]));
        $this->assertSame(['try_again', 'on_failure'], array_column($raw['failure'], 'key'));
    }

    // Fails without: says and sections in the registry's answer, each with an answer of its own on Node.
    public function test_a_type_written_before_groups_answers_no_sentence_and_no_group(): void
    {
        $this->app->make(Registry::class)->node(new ClosureNode('host.plain', ClosureNode::spends()));

        $nodes = $this->getJson('/plexus/api/registry')->assertOk()->json('nodes');
        $plain = collect($nodes)->firstWhere('type', 'host.plain');

        $this->assertNull($plain['says']);
        $this->assertSame([], $plain['sections']);
    }

    // Fails without: the registry handing on what a host's type says of itself, as written.
    public function test_a_hosts_type_that_names_groups_is_answered_as_it_wrote_them(): void
    {
        $this->app->make(Registry::class)->node(new GroupedNode);

        $nodes = $this->getJson('/plexus/api/registry')->assertOk()->json('nodes');
        $grouped = collect($nodes)->firstWhere('type', 'host.grouped');

        $this->assertSame('Stamps a text with a mark of your own.', $grouped['says']);
        $mark = ['name' => 'mark', 'title' => 'The mark', 'says' => 'What is stamped and how often.', 'when_empty' => 'No mark'];
        $this->assertSame([$mark], $grouped['sections']);
        $sections = array_map(fn (array $field) => $field['section'] ?? null, $grouped['form']);
        $this->assertSame([null, 'mark', 'mark'], $sections);
        $this->assertSame(2, $grouped['form'][2]['when_empty']);
    }

    // Fails without: the key `failure` of each type in the answer.
    public function test_each_type_says_which_settings_of_a_failure_it_shows(): void
    {
        $this->app->make(Registry::class)->node(new ClosureNode('host.plain', ClosureNode::spends()));

        $nodes = collect($this->getJson('/plexus/api/registry')->assertOk()->json('nodes'))->keyBy('type');
        $shown = fn (string $type): array => array_column($nodes[$type]['failure'], 'key');

        foreach (['agent', 'tool'] as $type) {
            $this->assertSame(['try_again', 'on_failure'], $shown($type), $type);
        }
        $this->assertSame('How many more times the step is tried when it fails. Each try counts in the run\'s budget. A tool that already did part of its work does it again.', $nodes['tool']['failure'][0]['help']);
        $this->assertNotSame($nodes['tool']['failure'][0]['help'], $nodes['agent']['failure'][0]['help']);
        $this->assertSame($nodes['judge']['failure'][0]['help'].' A tool the agent already called may be called again.', $nodes['agent']['failure'][0]['help']);
        foreach (['guard', 'approval', 'transform', 'foreach', 'host.plain'] as $type) {
            $this->assertSame(['on_failure'], $shown($type), $type);
        }
        $this->assertSame([], $nodes['host.plain']['form']);
        foreach (['condition', 'delay', 'subflow', 'output', 'trigger.manual'] as $type) {
            $this->assertSame([], $shown($type), $type);
        }
    }

    public function test_models_are_the_configs_and_the_catalogs_sorted(): void
    {
        config(['plexus.prices' => ['b-model' => [], 'a-model' => [], '4' => []]]);
        $catalog = array_column(require __DIR__.'/../../../resources/models/anthropic.php', 'model');
        sort($catalog, SORT_STRING);

        $this->getJson('/plexus/api/registry')->assertOk()->assertJsonPath('models', ['4', 'a-model', 'b-model', ...$catalog]);
    }

    // Fails without: the key flows, every flow by slug and name in the order of the slugs, read in one statement.
    public function test_the_registry_lists_the_flows_in_the_order_of_their_slugs(): void
    {
        foreach (['zeta' => 'Alpha', 'orders' => 'Orders', 'alpha' => 'Zeta'] as $slug => $name) {
            Flow::create(['slug' => $slug, 'name' => $name]);
        }

        $connection = DB::connection();
        $connection->enableQueryLog();
        $answer = $this->getJson('/plexus/api/registry')->assertOk();

        $this->assertSame([
            ['slug' => 'alpha', 'name' => 'Zeta'],
            ['slug' => 'orders', 'name' => 'Orders'],
            ['slug' => 'zeta', 'name' => 'Alpha'],
        ], $answer->json('flows'));
        $reads = array_filter(array_column($connection->getQueryLog(), 'query'), fn (string $sql) => preg_match('/\bfrom\s+[`"]?plexus_flows\b/i', $sql) === 1);
        $this->assertCount(1, $reads);
    }

    public function test_the_answer_holds_these_keys_and_no_other(): void
    {
        $response = $this->getJson('/plexus/api/registry')->assertOk();

        $this->assertSame(['nodes', 'tools', 'guards', 'histories', 'sources', 'models', 'default_model', 'model_efforts', 'skills', 'tool_details', 'knowledge', 'records', 'events', 'event_details', 'mailboxes', 'flows', 'guard_details', 'providers', 'model_details', 'model_settings', 'can'], array_keys($response->json()));
    }

    public function test_the_skills_are_the_usable_ones_of_the_library_sorted_and_without_their_instructions(): void
    {
        $base = sys_get_temp_dir().'/plexus-registry-skills-'.bin2hex(random_bytes(4));
        config(['plexus.skills.paths' => [$base]]);
        mkdir($base.'/plain-words', 0777, true);
        file_put_contents($base.'/plain-words/SKILL.md', "---\nname: plain-words\ndescription: Says it plainly.\ntools:\n  - lookup\n---\nUse short words.\n");
        mkdir($base.'/broken');
        file_put_contents($base.'/broken/SKILL.md', "No front matter.\n");
        Skill::query()->create(['name' => 'draft-message', 'description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => []]);
        // Hidden by the file of its name: listed once, as the file.
        Skill::query()->create(['name' => 'plain-words', 'description' => 'The row of the name.', 'instructions' => 'Use long words.', 'tools' => []]);

        try {
            $response = $this->getJson('/plexus/api/registry')->assertOk();
        } finally {
            File::deleteDirectory($base);
        }

        $this->assertSame([
            ['name' => 'draft-message', 'description' => 'Drafts a message.', 'tools' => []],
            ['name' => 'plain-words', 'description' => 'Says it plainly.', 'tools' => ['lookup']],
        ], $response->json('skills'));
        $this->assertStringNotContainsString('Write it short.', $response->getContent());
        $this->assertStringNotContainsString('Use short words.', $response->getContent());
    }

    public function test_without_the_skills_migration_the_registry_answers_no_skill(): void
    {
        // A host that has updated and not yet migrated: the dashboard is built from this answer, so it must stand.
        $base = sys_get_temp_dir().'/plexus-registry-skills-'.bin2hex(random_bytes(4));
        config(['plexus.skills.paths' => [$base]]);
        mkdir($base.'/plain-words', 0777, true);
        file_put_contents($base.'/plain-words/SKILL.md', "---\ndescription: Says it plainly.\n---\nUse short words.\n");

        try {
            $response = $this->withoutSkillsMigration(fn () => $this->getJson('/plexus/api/registry'));
        } finally {
            File::deleteDirectory($base);
        }

        // Not even a file's: a version could not hold it before the migration has run.
        $response->assertOk()->assertJsonPath('skills', []);
    }

    public function test_a_row_with_a_problem_is_not_among_the_skills(): void
    {
        config(['plexus.skills.paths' => []]);
        Skill::query()->create(['name' => 'draft-message', 'description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => []]);
        Skill::query()->create(['name' => 'plain-words', 'description' => 'Says it plainly.', 'instructions' => 'Use short words.', 'tools' => []]);
        DB::connection(config('plexus.connection'))->table('plexus_skills')->where('name', 'draft-message')->update(['tools' => '"send_message"']);

        $this->getJson('/plexus/api/registry')->assertOk()
            ->assertJsonPath('skills', [['name' => 'plain-words', 'description' => 'Says it plainly.', 'tools' => []]]);
    }

    public function test_an_empty_library_is_no_skill(): void
    {
        config(['plexus.skills.paths' => []]);

        $this->getJson('/plexus/api/registry')->assertOk()->assertJsonPath('skills', []);
    }

    public function test_no_secret_of_the_ai_config_is_in_the_answer(): void
    {
        config(['ai.providers.anthropic.key' => 'sk-test-not-a-real-key']);

        $this->assertStringNotContainsString('sk-test-not-a-real-key', $this->getJson('/plexus/api/registry')->assertOk()->getContent());
    }

    public function test_the_registry_is_refused_to_one_who_may_not_view(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);

        $this->getJson('/plexus/api/registry')->assertForbidden();
    }

    public function test_each_registered_tool_is_detailed_with_its_description_and_the_usable_skills_that_bring_it(): void
    {
        config(['plexus.skills.paths' => []]);
        $registry = $this->app->make(Registry::class);
        $registry->tool('lookup', LookupTool::class);
        $registry->tool('send_message', fn () => new LookupTool);
        $registry->tool('broken', fn () => throw new \RuntimeException('cannot be made here'));
        $registry->tool('not_a_tool', fn () => 'a string');
        $registry->tool('missing', 'Some\\Missing\\Tool');
        Skill::query()->create(['name' => 'plain-words', 'description' => 'Says it plainly.', 'instructions' => 'Use short words.', 'tools' => ['lookup', 'send_message']]);
        Skill::query()->create(['name' => 'draft-message', 'description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => ['send_message']]);
        // A skill with a problem brings nothing.
        Skill::query()->create(['name' => 'broken-skill', 'description' => '', 'instructions' => 'Write it short.', 'tools' => ['lookup']]);

        $response = $this->getJson('/plexus/api/registry')->assertOk();

        $this->assertSame(['broken', 'lookup', 'missing', 'not_a_tool', 'send_message'], $response->json('tools'));
        $this->assertSame([
            ['name' => 'broken', 'description' => null, 'brought_by' => [], 'arguments' => null, 'limits' => null],
            ['name' => 'lookup', 'description' => 'Looks a word up.', 'brought_by' => ['plain-words'], 'arguments' => [self::Q], 'limits' => null],
            ['name' => 'missing', 'description' => null, 'brought_by' => [], 'arguments' => null, 'limits' => null],
            ['name' => 'not_a_tool', 'description' => null, 'brought_by' => [], 'arguments' => null, 'limits' => null],
            ['name' => 'send_message', 'description' => 'Looks a word up.', 'brought_by' => ['draft-message', 'plain-words'], 'arguments' => [self::Q], 'limits' => null],
        ], $response->json('tool_details'));
    }

    // Fails without: a schema that names no argument told from one that cannot be read.
    public function test_a_tool_whose_schema_names_no_argument_says_that_it_takes_none(): void
    {
        $this->app->make(Registry::class)->tool('quiet', QuietTool::class);

        $this->getJson('/plexus/api/registry')->assertOk()
            ->assertJsonPath('tool_details', [['name' => 'quiet', 'description' => 'Looks a word up.', 'brought_by' => [], 'arguments' => [], 'limits' => null]]);
    }

    public function test_a_tool_that_cannot_be_made_or_whose_description_throws_has_none_and_nothing_is_reported(): void
    {
        $registry = $this->app->make(Registry::class);
        $registry->tool('odd', fn () => new class extends LookupTool
        {
            public function description(): string
            {
                throw new \RuntimeException('no description here');
            }
        });
        $registry->tool('broken', fn () => throw new \RuntimeException('cannot be made here'));
        $registry->tool('missing', 'Some\\Missing\\Tool');
        // A read that meets the host's mistake says so on the page; it is not an error of the application's.
        Exceptions::fake();

        $this->getJson('/plexus/api/registry')->assertOk()
            ->assertJsonPath('tool_details', [
                ['name' => 'broken', 'description' => null, 'brought_by' => [], 'arguments' => null, 'limits' => null],
                ['name' => 'missing', 'description' => null, 'brought_by' => [], 'arguments' => null, 'limits' => null],
                ['name' => 'odd', 'description' => null, 'brought_by' => [], 'arguments' => [self::Q], 'limits' => null],
            ]);
        Exceptions::assertNothingReported();
    }

    public function test_a_description_that_is_not_utf_8_is_cleaned_as_the_librarys_text_is(): void
    {
        $this->app->make(Registry::class)->tool('latin', fn () => new class extends LookupTool
        {
            public function description(): string
            {
                return "Looks a caf\xE9 up.";
            }
        });

        $this->getJson('/plexus/api/registry')->assertOk()
            ->assertJsonPath('tool_details', [['name' => 'latin', 'description' => 'Looks a caf? up.', 'brought_by' => [], 'arguments' => [self::Q], 'limits' => null]]);
    }

    public function test_the_registry_makes_each_tool_once_a_request_and_again_in_the_next(): void
    {
        $made = 0;
        $this->app->make(Registry::class)->tool('counted', function () use (&$made) {
            $made++;

            return new LookupTool;
        });

        $this->getJson('/plexus/api/registry')->assertOk()
            ->assertJsonPath('tool_details.0.description', 'Looks a word up.');
        // A pin: the registry asks each tool once already; the memo must not make it more often.
        $this->assertSame(1, $made);

        $this->app->forgetScopedInstances();
        $this->getJson('/plexus/api/registry')->assertOk();
        // A pin: the binding is scoped, not a singleton; tried by binding it as a singleton: the second request then makes nothing and the count stays 1.
        $this->assertSame(2, $made);
    }

    public function test_the_registry_reads_the_library_once(): void
    {
        config(['plexus.skills.paths' => []]);
        $this->app->make(Registry::class)->tool('lookup', LookupTool::class);
        Skill::query()->create(['name' => 'plain-words', 'description' => 'Says it plainly.', 'instructions' => 'Use short words.', 'tools' => ['lookup']]);
        $connection = DB::connection(config('plexus.connection'));
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->getJson('/plexus/api/registry')->assertOk();

        $reads = array_filter(array_column($connection->getQueryLog(), 'query'), fn (string $sql) => preg_match('/\bfrom\s+[`"]?plexus_skills\b/i', $sql) === 1);
        $this->assertCount(1, $reads);
    }

    private function base(string $name, array $texts, ?string $description = null): void
    {
        $base = KnowledgeBase::create(['name' => $name, 'description' => $description]);
        foreach ($texts as $position => $text) {
            KnowledgeDocument::create(['base_id' => $base->getKey(), 'position' => $position, 'name' => "{$position}.md", 'text' => $text, 'bytes' => strlen($text)]);
        }
    }

    public function test_the_knowledge_is_the_bases_of_the_library_that_hold_a_document_sorted_and_without_their_texts(): void
    {
        $this->base('prices', ['Secret price list.', 'More secrets.'], 'What it costs.');
        $this->base('empty', []);
        $this->base('faq', ['Secret answers.']);

        $response = $this->getJson('/plexus/api/registry')->assertOk();

        $this->assertSame([
            ['name' => 'faq', 'description' => null, 'documents' => 1, 'bytes' => 15],
            ['name' => 'prices', 'description' => 'What it costs.', 'documents' => 2, 'bytes' => 31],
        ], $response->json('knowledge'));
        $this->assertStringNotContainsString('Secret', $response->getContent());
    }

    public function test_the_knowledge_is_none_in_a_library_that_holds_none_and_without_the_migration(): void
    {
        $this->getJson('/plexus/api/registry')->assertOk()->assertJsonPath('knowledge', []);
        $this->base('faq', ['x']);

        $response = $this->withoutKnowledgeMigration(fn () => $this->getJson('/plexus/api/registry'));

        $response->assertOk()->assertJsonPath('knowledge', []);
    }

    public function test_the_registry_reads_the_library_of_knowledge_once(): void
    {
        $this->base('faq', ['x']);
        $this->base('prices', ['y']);
        $connection = DB::connection(config('plexus.connection'));
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->getJson('/plexus/api/registry')->assertOk();

        $reads = array_filter(array_column($connection->getQueryLog(), 'query'), fn (string $sql) => preg_match('/\bfrom\s+[`"]?plexus_knowledge_bases\b/i', $sql) === 1);
        $this->assertCount(1, $reads);
    }

    public function test_model_efforts_lists_each_choosable_model_that_takes_one_with_its_provider_path_and_values(): void
    {
        // Fails without: 'model_efforts' => $catalog->efforts(), (RegistryController)
        config(['plexus.efforts' => ['claude-opus-5-5' => ['values' => ['low', 'high']]]]);

        $efforts = $this->getJson('/plexus/api/registry')->assertOk()->json('model_efforts');

        $this->assertContains(['model' => 'claude-opus-5-5', 'provider' => 'anthropic', 'path' => ['output_config', 'effort'], 'values' => ['low', 'high']], $efforts);
        $this->assertSame(array_keys($efforts), range(0, count($efforts) - 1));
        foreach ($efforts as $entry) {
            $this->assertSame(['model', 'provider', 'path', 'values'], array_keys($entry));
        }
    }

    public function test_model_efforts_is_a_list_even_when_no_model_takes_one(): void
    {
        // Fails without: 'model_efforts' => $catalog->efforts(), (RegistryController); an empty list is [] in the JSON, never {}.
        $file = require __DIR__.'/../../../resources/models/anthropic.php';
        config(['plexus.efforts' => array_fill_keys(array_column(array_filter($file, fn (array $entry) => isset($entry['efforts'])), 'model'), null)]);

        $response = $this->getJson('/plexus/api/registry')->assertOk();

        $this->assertSame([], $response->json('model_efforts'));
        $this->assertStringContainsString('"model_efforts":[]', $response->getContent());
    }

    // Fails without: 'guard_details' in RegistryController, each guard by name with its requires, its fields and whether it has a validator
    public function test_guard_details_carry_requires_fields_and_whether_it_validates(): void
    {
        $registry = $this->app->make(Registry::class);
        $registry->guard('bare', fn () => '');

        $details = $this->getJson('/plexus/api/registry')->assertOk()->json('guard_details');

        $this->assertSame($registry->guards(), array_column($details, 'name'));
        $byName = array_column($details, null, 'name');
        $this->assertSame(['name' => 'withhold', 'requires' => ['pattern', 'fallback'], 'fields' => Guards::WITHHOLD_FIELDS, 'validates' => true], $byName['withhold']);
        $this->assertSame(['name' => 'bare', 'requires' => [], 'fields' => [], 'validates' => false], $byName['bare']);
    }

    // Fails without: 'providers' in RegistryController, the providers of config/ai.php as Settings reads them
    public function test_providers_are_those_of_the_ai_config_in_its_order(): void
    {
        config(['ai.providers' => ['openai' => ['key' => ''], 'anthropic' => ['key' => '']]]);

        $this->getJson('/plexus/api/registry')->assertOk()->assertJsonPath('providers', ['openai', 'anthropic']);
    }

    // Fails without: 'model_details' in RegistryController, each model of the catalog, turned off ones too, with its provider, its highest temperature and whether the SDK decides it
    public function test_model_details_carry_the_provider_and_the_highest_temperature(): void
    {
        config(['plexus.prices' => ['a-model' => []], 'plexus.temperatures' => ['a-model' => 1.5]]);
        CatalogModel::create(['model' => 'gpt-5.2', 'provider' => 'openai', 'off' => true, 'via' => 'code']);

        $details = $this->getJson('/plexus/api/registry')->assertOk()->json('model_details');

        $this->assertSame(array_column($this->app->make(ModelCatalog::class)->all(), 'model'), array_column($details, 'model'));
        $byModel = array_column($details, null, 'model');
        $this->assertSame(['model' => 'a-model', 'provider' => null, 'temperature' => 1.5, 'by_sdk' => false, 'off' => false], $byModel['a-model']);
        $this->assertSame(['model' => 'claude-haiku-4-5', 'provider' => 'anthropic', 'temperature' => 1, 'by_sdk' => true, 'off' => false], $byModel['claude-haiku-4-5']);
        $this->assertSame(['model' => 'claude-opus-5-5', 'provider' => 'anthropic', 'temperature' => null, 'by_sdk' => true, 'off' => false], $byModel['claude-opus-5-5']);
        $this->assertTrue($byModel['gpt-5.2']['off']);
    }

    // Fails without: 'model_settings' => ModelSettings::listed() in RegistryController
    public function test_model_settings_are_those_the_config_names(): void
    {
        config(['plexus.model_settings' => ['concise' => ['label' => 'Concise', 'kind' => 'toggle', 'path' => ['concise'], 'models' => ['gpt-5.2']]]]);

        $this->getJson('/plexus/api/registry')->assertOk()
            ->assertJsonPath('model_settings', [['key' => 'concise', 'label' => 'Concise', 'kind' => 'toggle', 'path' => ['concise'], 'models' => ['gpt-5.2']]]);
    }

    // Fails without: 'can' => ['configure' => Abilities::allows($request, 'configurePlexus')] in RegistryController
    public function test_can_configure_follows_the_gate(): void
    {
        Gate::define('configurePlexus', fn (?Authenticatable $user) => true);
        $this->getJson('/plexus/api/registry')->assertOk()->assertJsonPath('can', ['configure' => true]);

        Gate::define('configurePlexus', fn (?Authenticatable $user) => false);
        $this->getJson('/plexus/api/registry')->assertOk()->assertJsonPath('can', ['configure' => false]);
    }

    // Fails without: `mailboxes` in the answer, each name with its four fields typed as text.
    public function test_the_registry_hands_the_mailboxes(): void
    {
        $registry = $this->app->make(Registry::class);
        $registry->mailbox('support');
        $registry->mailbox('sales');

        $fields = array_map(fn (string $name) => ['name' => $name, 'type' => 'string', 'list' => false], ['from', 'to', 'subject', 'text']);

        $this->assertSame(
            [['name' => 'sales', 'fields' => $fields], ['name' => 'support', 'fields' => $fields]],
            $this->getJson('/plexus/api/registry')->assertOk()->json('mailboxes'),
        );
    }
}
