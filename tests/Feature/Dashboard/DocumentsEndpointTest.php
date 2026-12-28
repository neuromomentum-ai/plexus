<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** POST api/versions/{id}/documents: a version drafted again with the documents its sources give now. */
class DocumentsEndpointTest extends TestCase
{
    use RefreshDatabase;

    /** What the `site` source gives, and how often it was asked. */
    private mixed $given = [['name' => 'a.md', 'text' => 'one']];

    private int $asked = 0;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(Registry::class)->source('site', function () {
            $this->asked++;

            return $this->given;
        });
    }

    private function open(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
    }

    private function version(string $text = 'hi', string $source = 'site', string $base = 'documents'): Version
    {
        $flow = Flow::query()->where('slug', 'support')->first() ?? Flow::create(['slug' => 'support', 'name' => 'Support']);

        return Version::draft($flow, Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => $text]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->app->make(Registry::class)), [
            $base => ['driver' => 'in_context', 'source' => $source, 'documents' => [['name' => 'a.md', 'text' => 'one']]],
        ]);
    }

    private function press(Version|string $version, string $body = '{}', string $type = 'application/json')
    {
        $id = $version instanceof Version ? (string) $version->getKey() : $version;

        return $this->call('POST', "/plexus/api/versions/{$id}/documents", [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    public function test_a_version_behind_its_source_is_drafted_with_the_current_documents_by_the_one_who_pressed(): void
    {
        $this->open();
        $version = $this->version();
        $this->given = [['name' => 'a.md', 'text' => 'one, changed']];
        $this->actingAs(new GenericUser(['id' => 1, 'email' => 'ann@example.test']));

        $response = $this->press($version)->assertCreated();

        $draft = Version::query()->findOrFail($response->json('version.id'));
        $response->assertExactJson([
            'version' => ['id' => $draft->getKey(), 'number' => 2, 'hash' => $draft->hash, 'state' => 'draft'],
            'created' => true,
        ]);
        $this->assertSame('ann@example.test', $draft->author);
        $this->assertSame('Version 1 with the documents of "documents" as their source gives them now.', $draft->note);
        $this->assertSame([['name' => 'a.md', 'text' => 'one, changed']], $draft->knowledge['documents']['documents']);
        $this->assertSame(1, $this->asked);
    }

    public function test_a_source_that_gives_nothing_new_makes_no_version_and_says_so(): void
    {
        $this->open();
        $version = $this->version();

        $this->press($version)->assertOk()->assertExactJson([
            'version' => ['id' => $version->getKey(), 'number' => 1, 'hash' => $version->hash, 'state' => 'draft'],
            'created' => false,
            'notes' => ['The sources give nothing new: no version was made.'],
        ]);
        $this->assertSame(1, Version::query()->count());
    }

    public function test_a_version_whose_components_changed_since_with_its_source_unchanged_gives_nothing_new(): void
    {
        $this->open();
        $registry = $this->app->make(Registry::class);
        $registry->version('engine', '1');
        $version = $this->version();
        $registry->version('engine', '2');

        $this->press($version)->assertOk()->assertExactJson([
            'version' => ['id' => $version->getKey(), 'number' => 1, 'hash' => $version->hash, 'state' => 'draft'],
            'created' => false,
            'notes' => ['The sources give nothing new: no version was made.'],
        ]);
        $this->assertSame(1, Version::query()->count());
    }

    public function test_documents_another_version_already_holds_name_that_version_and_make_none(): void
    {
        $this->open();
        $version = $this->version();
        $this->given = [['name' => 'a.md', 'text' => 'one, changed']];
        $second = Version::query()->findOrFail($this->press($version)->assertCreated()->json('version.id'));

        $this->press($version)->assertOk()->assertExactJson([
            'version' => ['id' => $second->getKey(), 'number' => 2, 'hash' => $second->hash, 'state' => 'draft'],
            'created' => false,
            'notes' => ['Version 2 already holds the documents as their source gives them now: no version was made.'],
        ]);
        $this->assertSame(2, Version::query()->count());
    }

    /** A base of the library with one document of the given text. */
    private function library(string $name, string $text = 'one'): void
    {
        $base = KnowledgeBase::create(['name' => $name]);
        KnowledgeDocument::create(['base_id' => $base->getKey(), 'position' => 0, 'name' => 'a.md', 'text' => $text, 'bytes' => strlen($text)]);
    }

    /** A version holding these bases as they are given, its graph naming none. */
    private function holding(array $knowledge, string $text = 'hi'): Version
    {
        $flow = Flow::query()->where('slug', 'support')->first() ?? Flow::create(['slug' => 'support', 'name' => 'Support']);

        return Version::draft($flow, Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => $text]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->app->make(Registry::class)), $knowledge);
    }

    private function copy(string $text = 'one'): array
    {
        return ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.md', 'text' => $text]]];
    }

    public function test_a_version_behind_the_library_is_drafted_with_its_documents_by_the_one_who_pressed(): void
    {
        $this->open();
        $this->library('faq', 'one, changed');
        $version = $this->holding(['faq' => $this->copy()]);
        $this->actingAs(new GenericUser(['id' => 1, 'email' => 'ann@example.test']));

        $response = $this->press($version)->assertCreated();

        $draft = Version::query()->findOrFail($response->json('version.id'));
        $this->assertSame('ann@example.test', $draft->author);
        $this->assertSame('Version 1 with the documents of "faq" as the library holds them now.', $draft->note);
        $this->assertEquals($this->copy('one, changed'), $draft->knowledge['faq']);
        $this->assertSame(0, $this->asked);
    }

    public function test_a_version_that_holds_a_library_base_and_nothing_else_says_the_library_holds_nothing_new(): void
    {
        $this->open();
        $this->library('faq');
        $version = $this->holding(['faq' => $this->copy()]);

        $this->press($version)->assertOk()->assertExactJson([
            'version' => ['id' => $version->getKey(), 'number' => 1, 'hash' => $version->hash, 'state' => 'draft'],
            'created' => false,
            'notes' => ['The library holds nothing new: no version was made.'],
        ]);
        $this->assertSame(1, Version::query()->count());
    }

    public function test_a_version_that_holds_both_kinds_says_the_sources_and_the_library_give_nothing_new(): void
    {
        $this->open();
        $this->library('faq');
        $version = $this->holding(['faq' => $this->copy(), 'site' => ['driver' => 'in_context', 'source' => 'site', 'documents' => [['name' => 'a.md', 'text' => 'one']]]]);

        $this->press($version)->assertOk()->assertJsonPath('notes', ['The sources and the library give nothing new: no version was made.']);
        $this->assertSame(1, Version::query()->count());
    }

    public function test_a_base_gone_from_the_library_alone_is_no_reason_for_a_version(): void
    {
        $this->open();
        $version = $this->holding(['faq' => $this->copy()]);

        $this->press($version)->assertOk()
            ->assertJsonPath('created', false)
            ->assertJsonPath('notes', ['The library holds nothing new: no version was made.']);
        $this->assertSame(1, Version::query()->count());
    }

    public function test_documents_another_version_already_holds_as_the_library_has_them_name_that_version(): void
    {
        $this->open();
        $this->library('faq', 'one, changed');
        $version = $this->holding(['faq' => $this->copy()]);
        $second = Version::query()->findOrFail($this->press($version)->assertCreated()->json('version.id'));

        $this->press($version)->assertOk()->assertExactJson([
            'version' => ['id' => $second->getKey(), 'number' => 2, 'hash' => $second->hash, 'state' => 'draft'],
            'created' => false,
            'notes' => ['Version 2 already holds the documents as the library holds them now: no version was made.'],
        ]);
    }

    public function test_one_behind_its_source_and_the_library_names_both_in_the_version_that_is_already_held(): void
    {
        $this->open();
        $this->library('faq', 'one, changed');
        $this->given = [['name' => 'a.md', 'text' => 'one, changed']];
        $version = $this->holding(['faq' => $this->copy(), 'site' => ['driver' => 'in_context', 'source' => 'site', 'documents' => [['name' => 'a.md', 'text' => 'one']]]]);
        $second = Version::query()->findOrFail($this->press($version)->assertCreated()->json('version.id'));

        $this->press($version)->assertOk()->assertJsonPath('notes', ["Version {$second->number} already holds the documents as their source gives and the library holds them now: no version was made."]);
    }

    public function test_a_source_that_cannot_be_read_beside_a_library_base_behind_refuses_the_press(): void
    {
        $this->open();
        $this->library('faq', 'one, changed');
        $version = $this->holding(['faq' => $this->copy(), 'site' => ['driver' => 'in_context', 'source' => 'nowhere', 'documents' => [['name' => 'a.md', 'text' => 'one']]]]);

        $this->press($version)->assertStatus(409)
            ->assertExactJson(['message' => 'The source of "site" cannot be read here, so no draft was made.']);
        $this->assertSame(1, Version::query()->count());
    }

    public function test_a_source_that_cannot_be_read_refuses_the_press_and_makes_nothing(): void
    {
        $this->open();
        $version = $this->version(source: 'nowhere');

        $this->press($version)->assertStatus(409)
            ->assertExactJson(['message' => 'The source of "documents" cannot be read here, so no draft was made.']);
        $this->assertSame(1, Version::query()->count());
    }

    public function test_a_source_that_throws_or_gives_no_documents_refuses_the_press(): void
    {
        $this->open();
        $version = $this->version();
        $this->given = ['x'];

        $this->press($version)->assertStatus(409)
            ->assertExactJson(['message' => 'The source of "documents" cannot be read here, so no draft was made.']);

        $this->app->make(Registry::class)->source('site', fn () => throw new \RuntimeException('disk gone'));
        $this->press($version)->assertStatus(409)
            ->assertExactJson(['message' => 'The source of "documents" cannot be read here, so no draft was made.']);
        $this->assertSame(1, Version::query()->count());
    }

    public function test_a_version_this_application_cannot_run_is_refused_before_its_source_is_asked(): void
    {
        $this->open();
        $version = $this->version();
        DB::table('plexus_versions')->where('id', $version->getKey())
            ->update(['graph' => json_encode(['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'gone.type']], 'edges' => []])]);

        $this->press($version)->assertStatus(409)
            ->assertExactJson(['message' => 'This application cannot run version 1, so no draft can be made of it here.']);
        $this->assertSame(0, $this->asked);
        $this->assertSame(1, Version::query()->count());
    }

    public function test_the_loser_of_two_drafts_at_the_same_moment_is_told_to_press_again(): void
    {
        $this->open();
        $version = $this->version();
        $this->given = [['name' => 'a.md', 'text' => 'one, changed']];
        $competing = (array) DB::table('plexus_versions')->where('id', $version->getKey())->first();
        unset($competing['id']);
        $done = false;
        Version::creating(function (Version $made) use (&$done, $competing) {
            if ($done) {
                return;
            }
            $done = true;
            DB::table('plexus_versions')->insert(['number' => $made->number, 'hash' => 'another-save'] + $competing);
        });

        $this->press($version)->assertStatus(409)
            ->assertExactJson(['message' => 'Another version was saved at the same moment: press again.']);
        // Rolled back whole: the press's draft is not left, nor the competing row it met within the same test transaction.
        $this->assertSame([$version->getKey()], Version::query()->pluck('id')->all());
    }

    public function test_a_source_that_throws_is_reported_and_read_as_one_that_cannot_be_read(): void
    {
        Exceptions::fake();
        $this->open();
        $version = $this->version();
        $this->app->make(Registry::class)->source('site', fn () => throw new \RuntimeException('disk gone'));

        $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()
            ->assertJsonPath('version.documents', ['behind' => [], 'unreadable' => ['documents'], 'library' => ['behind' => [], 'gone' => []]]);

        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'disk gone');
    }

    public function test_a_base_named_by_digits_is_a_string_in_the_answer(): void
    {
        $this->open();
        $version = $this->version(base: '12');
        $this->given = [['name' => 'a.md', 'text' => 'one, changed']];

        $body = $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()->getContent();

        $this->assertStringContainsString('"documents":{"behind":["12"],"unreadable":[],"library":{"behind":[],"gone":[]}}', $body);
    }

    public function test_a_version_that_is_not_there_is_not_found(): void
    {
        $this->open();

        $this->press('999')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->press('999', str_repeat(' ', 262145).'{}')->assertNotFound();
        $this->press('abc')->assertNotFound();
        $this->press('99999999999999999999')->assertNotFound();
    }

    public static function notJson(): array
    {
        return [
            'a form' => ['application/x-www-form-urlencoded', 'x=1'],
            'plain text holding JSON' => ['text/plain', '{}'],
            'no type' => ['', '{}'],
        ];
    }

    #[DataProvider('notJson')]
    public function test_a_body_that_is_not_sent_as_json_is_a_415_and_asks_no_source(string $type, string $body): void
    {
        $this->open();
        $version = $this->version();
        $this->given = [['name' => 'a.md', 'text' => 'one, changed']];

        $this->press($version, $body, $type)->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
        $this->assertSame(0, $this->asked);
    }

    public function test_one_who_may_view_and_not_edit_is_refused_before_the_source_is_asked(): void
    {
        $version = $this->version();
        $this->given = [['name' => 'a.md', 'text' => 'one, changed']];
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('changePlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);

        $this->press($version)->assertForbidden();

        $this->assertSame(0, $this->asked);
        $this->assertSame(1, Version::query()->count());
    }

    public function test_a_request_without_the_token_is_refused_419_before_the_source_is_asked(): void
    {
        $this->open();
        $version = $this->version();
        $this->given = [['name' => 'a.md', 'text' => 'one, changed']];
        // Laravel skips the CSRF check only in the testing environment.
        $this->app['env'] = 'production';

        $this->press($version)->assertStatus(419);

        $this->assertSame(0, $this->asked);
        $this->assertSame(1, Version::query()->count());
    }

    /** A version whose agent holds the skill `draft-message`, bringing the tool `lookup`, with a base that names `site`. */
    private function skilled(): Version
    {
        $registry = $this->app->make(Registry::class);
        $registry->tool('lookup', fn () => 'found');
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);

        return Version::draft($flow, Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'agent', 'type' => 'agent', 'config' => ['instructions' => 'Help.', 'max_steps' => 3, 'skills' => ['draft-message']]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'agent']],
        ], $registry), [
            'documents' => ['driver' => 'in_context', 'source' => 'site', 'documents' => [['name' => 'a.md', 'text' => 'one']]],
        ], null, null, ['draft-message' => ['description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => ['lookup']]]);
    }

    public function test_the_draft_of_a_version_with_skills_holds_its_own_copies_though_the_library_has_changed(): void
    {
        $this->open();
        $version = $this->skilled();
        Skill::query()->create(['name' => 'draft-message', 'description' => 'Drafts a message.', 'instructions' => 'Write it long.', 'tools' => []]);
        $this->given = [['name' => 'a.md', 'text' => 'one, changed']];

        $draft = Version::query()->findOrFail($this->press($version)->assertCreated()->json('version.id'));

        $this->assertSameStored($version->skills, $draft->skills);
        $this->assertSame([['name' => 'a.md', 'text' => 'one, changed']], $draft->knowledge['documents']['documents']);
    }

    public function test_a_version_whose_skill_brings_a_tool_not_registered_here_is_refused_before_its_source_is_asked(): void
    {
        $this->open();
        $version = $this->skilled();
        DB::table('plexus_versions')->where('id', $version->getKey())->update(['skills' => json_encode([
            'draft-message' => ['description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => ['gone']],
        ])]);
        $this->given = [['name' => 'a.md', 'text' => 'one, changed']];

        $this->press($version)->assertStatus(409)
            ->assertExactJson(['message' => 'This application cannot run version 1, so no draft can be made of it here.']);
        $this->assertSame(0, $this->asked);
        $this->assertSame(1, Version::query()->count());
    }

    public function test_a_version_that_can_be_run_and_cannot_be_drafted_again_says_why(): void
    {
        // Fails without: the catch around draft() in Version::draftWithCurrentDocuments().
        $this->open();
        $version = $this->skilled();
        DB::table('plexus_versions')->where('id', $version->getKey())->update(['skills' => json_encode([
            'draft-message' => ['description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => ['lookup']],
            'unnamed' => ['description' => 'Held, never named.', 'instructions' => 'Write it.', 'tools' => []],
        ])]);
        $this->given = [['name' => 'a.md', 'text' => 'one, changed']];

        $answer = $this->press($version);

        $answer->assertStatus(409);
        $this->assertStringStartsWith("No draft can be made of version {$version->number} as it is stored: ", $answer->json('message'));
        $this->assertStringContainsString('no agent names it', $answer->json('message'));
        $this->assertStringNotContainsString('cannot run', $answer->json('message'));
        // Nothing was made.
        $this->assertSame(1, Version::query()->where('flow_id', $version->flow_id)->count());
    }

    public function test_the_route_has_its_name_and_another_method_is_a_405(): void
    {
        $this->open();

        $this->assertSame('/plexus/api/versions/7/documents', route('plexus.api.versions.documents', ['id' => 7], false));
        $this->putJson('/plexus/api/versions/7/documents', [])->assertStatus(405);
        $this->deleteJson('/plexus/api/versions/7/documents')->assertStatus(405);
    }
}
