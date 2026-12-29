<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\WatchesTheLibrary;
use NeuroMomentum\Plexus\Tests\Support\WithoutKnowledgeMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\VersionCopies;
use PHPUnit\Framework\Attributes\DataProvider;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/** The nine routes that write the library of knowledge: plexus_knowledge_bases and plexus_knowledge_documents, and the record of its deletes and renames, and nothing else. */
class KnowledgeWritingEndpointTest extends TestCase
{
    use RefreshDatabase;
    use WatchesTheLibrary;
    use WithoutKnowledgeMigration;

    private const NAME_RULE = 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters';

    private const ONE_LINE = 'description must be one line of at most 255 characters';

    private const NOT_FOUND = ['message' => 'Not found.'];

    private const BASE_GONE = ['message' => 'Not found.', 'gone' => 'base'];

    private const DOCUMENT_GONE = ['message' => 'Not found.', 'gone' => 'document'];

    private const NOT_JSON = ['message' => 'The body must be JSON.'];

    private const NOT_OBJECT = ['message' => 'The body must be a JSON object.'];

    private const STAMP = 'stamp must be the stamp the page read';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
    }

    private function send(string $method, string $uri, string $body, string $type = 'application/json')
    {
        return $this->call($method, $uri, [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    private function create(array $body)
    {
        return $this->send('POST', '/plexus/api/knowledge', json_encode($body));
    }

    private function describe(string $name, array $body)
    {
        return $this->send('PUT', '/plexus/api/knowledge/'.$name, json_encode($body));
    }

    private function remove(string $name)
    {
        return $this->call('DELETE', '/plexus/api/knowledge/'.$name, [], [], [], ['HTTP_ACCEPT' => 'application/json']);
    }

    private function rename(int|string $id, array $body)
    {
        return $this->send('PUT', '/plexus/api/knowledge-rows/'.$id.'/name', json_encode($body));
    }

    private function removeById(int|string $id, string $body = '')
    {
        return $this->send('DELETE', '/plexus/api/knowledge-rows/'.$id, $body);
    }

    /** @param  list<array{0: string, 1: string}>  $documents  name and text, in order */
    private function base(string $name, array $documents = [], array $values = []): KnowledgeBase
    {
        $base = KnowledgeBase::create(['name' => $name, ...$values]);
        foreach ($documents as $position => [$title, $text]) {
            KnowledgeDocument::create(['base_id' => $base->getKey(), 'position' => $position, 'name' => $title, 'text' => $text, 'bytes' => strlen($text)]);
        }

        return $base;
    }

    /** @return array{base: array, can: array, actor: ?string} what the base's own address answers now */
    private function read(string $name): array
    {
        return $this->getJson('/plexus/api/knowledge/'.$name)->assertOk()->json();
    }

    /** @return array{id: int, name: string, stamp: ?int, latest: ?int} the base as `written` must say it, read from its own address now */
    private function headOf(string $name): array
    {
        $base = $this->read($name)['base'];

        return ['id' => $base['id'], 'name' => $base['name'], 'stamp' => $base['stamp'], 'latest' => self::latestOf($base)];
    }

    /** @return list<array<string, mixed>> every row of the library's two tables */
    private function rows(): array
    {
        $connection = DB::connection(config('plexus.connection'));

        return [
            $connection->table('plexus_knowledge_bases')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            $connection->table('plexus_knowledge_documents')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table but the library's two and the record of its deletes */
    private function others(): array
    {
        $tables = collect(Schema::connection(config('plexus.connection'))->getTables())->pluck('name')
            ->filter(fn (string $name) => str_starts_with($name, 'plexus_') && ! in_array($name, ['plexus_knowledge_bases', 'plexus_knowledge_documents', 'plexus_knowledge_changes'], true))->sort()->values();
        $this->assertNotEmpty($tables);

        return $tables->mapWithKeys(fn (string $table) => [
            $table => DB::connection(config('plexus.connection'))->table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    /** @return list<array<string, mixed>> every row of plexus_knowledge_changes, oldest first, without its id */
    private function changes(): array
    {
        return DB::connection(config('plexus.connection'))->table('plexus_knowledge_changes')->orderBy('id')->get()
            ->map(fn ($row) => array_diff_key((array) $row, ['id' => true]))->all();
    }

    /** The fixture imported as a version holding this stored knowledge as given. */
    private function version(mixed $knowledge): Version
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config']['instructions'] .= ' ('.(Version::query()->count() + 1).')';
        $version = $this->app->make(Plexus::class)->import($file);
        DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $version->getKey())->update(['knowledge' => json_encode($knowledge)]);
        // The write is by query, so the version's rows are written again.
        VersionCopies::rebuild();

        return $version->fresh();
    }

    // A new base

    public function test_a_new_base_is_made_and_its_head_is_answered(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->app->make(Plexus::class)->actor(fn () => '  ada@example.com ');

        $response = $this->create(['name' => 'harbour-office', 'description' => 'Opening hours and prices.'])->assertCreated();

        $this->assertSame(['written'], array_keys($response->json()));
        $this->assertSame(['written' => $this->headOf('harbour-office')], $response->json());
        $read = $this->read('harbour-office');
        $this->assertSame(['harbour-office', 'Opening hours and prices.', 0, 'ada@example.com', '2026-12-03T09:15:42+00:00'], [
            $read['base']['name'], $read['base']['description'], $read['base']['documents'],
            $read['base']['author'], $read['base']['saved_at'],
        ]);
        $this->assertSame(['edit' => true], $read['can']);
        $this->assertSame('ada@example.com', $read['actor']);
        $row = KnowledgeBase::where('name', 'harbour-office')->sole();
        $this->assertSame(['Opening hours and prices.', 'ada@example.com'], [$row->description, $row->author]);
    }

    public function test_the_author_is_the_actor_or_the_user_never_the_body_and_none_when_nobody_is_named(): void
    {
        $this->create(['name' => 'nobody', 'author' => 'mallory@example.com'])->assertCreated();
        $this->assertNull($this->read('nobody')['base']['author']);

        $this->actingAs(new GenericUser(['id' => 7, 'email' => 'grace@example.com']));
        $this->create(['name' => 'the-user', 'author' => 'mallory@example.com'])->assertCreated();
        $this->assertSame('grace@example.com', $this->read('the-user')['base']['author']);

        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        $this->create(['name' => 'the-actor', 'author' => 'mallory@example.com'])->assertCreated();
        $this->assertSame('ada@example.com', $this->read('the-actor')['base']['author']);

        $this->assertSame([null, 'ada@example.com', 'grace@example.com'], KnowledgeBase::query()->orderBy('name')->pluck('author')->all());
    }

    /**
     * A write asks who acts before it writes: a resolver that throws is a 500 (a read says nobody and goes on, a write has no
     * name to credit and does not guess one), and nothing is written. A name that is not UTF-8 is cut to a sound one by the
     * same shaping a name always gets, and the write goes on; the column never holds bytes the answer cannot be made of.
     */
    public function test_a_base_is_not_written_when_the_resolver_throws_and_a_name_that_is_not_utf_8_is_credited_in_sound_text(): void
    {
        $this->base('faq', [['a.txt', 'x']]);
        $before = $this->rows();
        $this->app->make(Plexus::class)->actor(fn () => throw new \RuntimeException('The directory of users is down.'));
        $this->app->make(ExceptionHandler::class)->reportable(fn (\Throwable $e) => false);

        $this->create(['name' => 'new-base'])->assertStatus(500);
        $this->describe('faq', ['description' => 'Changed.', 'stamp' => $this->read('faq')['base']['stamp']])->assertStatus(500);
        $this->assertSame($before, $this->rows());

        $this->app->make(Plexus::class)->actor(fn () => "ad\xC3a@example.com");
        $this->create(['name' => 'new-base'])->assertCreated();
        $this->assertNull($this->read('new-base')['actor']);
        $author = KnowledgeBase::where('name', 'new-base')->value('author');
        $this->assertTrue(mb_check_encoding((string) $author, 'UTF-8'));
        $this->assertStringStartsWith('ad', $author);
        $this->assertStringEndsWith('a@example.com', $author);
        $this->describe('faq', ['description' => 'Changed.', 'stamp' => $this->read('faq')['base']['stamp']])->assertOk();
        $this->assertTrue(mb_check_encoding((string) KnowledgeBase::where('name', 'faq')->value('author'), 'UTF-8'));
    }

    public function test_a_description_blank_or_left_out_is_none_and_a_name_of_64_characters_is_made(): void
    {
        $this->create(['name' => 'left-out'])->assertCreated();
        $this->assertNull($this->read('left-out')['base']['description']);
        $this->create(['name' => 'blank', 'description' => '   '])->assertCreated();
        $this->assertNull($this->read('blank')['base']['description']);
        $this->create(['name' => 'null', 'description' => null])->assertCreated();
        $this->assertNull($this->read('null')['base']['description']);
        $this->create(['name' => str_repeat('a', 64), 'description' => str_repeat('é', 255)])->assertCreated();
        $this->assertSame(str_repeat('a', 64), $this->read(str_repeat('a', 64))['base']['name']);

        $this->assertSame(4, KnowledgeBase::query()->count());
        $this->assertSame([null, null, null, str_repeat('é', 255)], KnowledgeBase::query()->orderBy('id')->pluck('description')->all());
    }

    public static function names(): array
    {
        return [
            'over 64 characters' => [str_repeat('a', 65), self::NAME_RULE],
            'digits only' => ['123', 'name must not be digits only'],
            'ending in a newline' => ["faq\n", self::NAME_RULE],
            'with a slash' => ['faq/office', self::NAME_RULE],
            'with an upper-case letter' => ['Faq', self::NAME_RULE],
            'with two hyphens together' => ['faq--office', self::NAME_RULE],
            'with a space' => ['faq office', self::NAME_RULE],
            'beginning with a hyphen' => ['-faq', self::NAME_RULE],
            'empty' => ['', self::NAME_RULE],
        ];
    }

    #[DataProvider('names')]
    public function test_a_name_that_breaks_the_rule_is_refused_under_name_and_nothing_is_written(mixed $name, string $sentence): void
    {
        $before = $this->rows();

        $this->create(['name' => $name, 'description' => 'x'])->assertStatus(422)->assertExactJson([
            'message' => 'The knowledge has problems.',
            'problems' => ['name' => [$sentence]],
        ]);

        $this->assertSame($before, $this->rows());
    }

    public function test_a_name_taken_is_a_409_with_its_sentence_and_the_old_base_is_as_it_was(): void
    {
        $this->base('faq', [['a.txt', 'x']], ['description' => 'First.']);
        $before = $this->rows();

        $this->create(['name' => 'faq', 'description' => 'Another.'])->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::BASE_TAKEN]);

        $this->assertSame($before, $this->rows());
    }

    public function test_a_description_of_256_characters_and_one_of_two_lines_are_refused_under_description(): void
    {
        foreach ([str_repeat('é', 256), "two\nlines", "two\rlines"] as $description) {
            $this->create(['name' => 'faq', 'description' => $description])->assertStatus(422)->assertExactJson([
                'message' => 'The knowledge has problems.',
                'problems' => ['description' => [self::ONE_LINE]],
            ]);
        }
        $this->create(['name' => 'Bad Name', 'description' => "two\nlines"])->assertStatus(422)
            ->assertJsonPath('problems', ['name' => [self::NAME_RULE], 'description' => [self::ONE_LINE]]);

        $this->assertSame(0, KnowledgeBase::query()->count());
    }

    public function test_every_field_of_a_new_base_sent_as_another_type_is_a_422_or_read_by_the_rule_and_never_a_500(): void
    {
        $others = [12, ['faq'], ['a' => 1], true, null];

        foreach ($others as $name) {
            $this->create(['name' => $name])->assertStatus(422)->assertJsonPath('problems', ['name' => [self::NAME_RULE]]);
        }
        foreach ([12, ['a'], ['a' => 1], true, false] as $description) {
            $this->create(['name' => 'faq', 'description' => $description])->assertStatus(422)->assertExactJson([
                'message' => 'The knowledge has problems.',
                'problems' => ['description' => [self::ONE_LINE]],
            ]);
        }
        // null is none, as left out.
        $this->create(['name' => 'faq', 'description' => null])->assertCreated();
        // A body that is no object has no field to read.
        foreach (['[]', '"faq"', '12', 'null', 'true', '{', ''] as $body) {
            $this->send('POST', '/plexus/api/knowledge', $body)->assertStatus(422)->assertJsonPath('problems', ['name' => [self::NAME_RULE]]);
        }

        $this->assertSame(1, KnowledgeBase::query()->count());
    }

    // A description

    public function test_a_description_is_saved_credited_to_the_actor_and_its_head_is_answered(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'x']], ['description' => 'First.', 'author' => 'ada@example.com']);
        $stamp = $this->read('faq')['base']['stamp'];
        Carbon::setTestNow('2026-12-03 09:20:00');
        $this->app->make(Plexus::class)->actor(fn () => 'bob@example.com');

        $response = $this->describe('faq', ['description' => 'Second.', 'stamp' => $stamp, 'author' => 'mallory@example.com'])->assertOk();

        $this->assertSame(['written'], array_keys($response->json()));
        $this->assertSame(['written' => $this->headOf('faq')], $response->json());
        $read = $this->read('faq')['base'];
        $this->assertSame(['Second.', 'bob@example.com', '2026-12-03T09:20:00+00:00', 1], [
            $read['description'], $read['author'], $read['saved_at'], $read['documents'],
        ]);
        $this->assertSame('Second.', KnowledgeBase::where('name', 'faq')->sole()->description);
    }

    public function test_a_blank_description_or_one_left_out_clears_it(): void
    {
        $base = $this->base('faq', [], ['description' => 'First.']);

        $stamp = $this->read('faq')['base']['stamp'];
        $this->describe('faq', ['stamp' => $stamp])->assertOk();
        $this->assertNull($this->read('faq')['base']['description']);
        $this->assertNull($base->fresh()->description);
    }

    public function test_a_description_that_breaks_the_rule_is_refused_under_description_and_nothing_is_written(): void
    {
        $this->base('faq', [], ['description' => 'First.']);
        $stamp = $this->read('faq')['base']['stamp'];
        $before = $this->rows();

        foreach ([str_repeat('é', 256), "two\nlines", 12, ['a'], ['a' => 1], true] as $description) {
            $this->describe('faq', ['description' => $description, 'stamp' => $stamp])->assertStatus(422)->assertExactJson([
                'message' => 'The knowledge has problems.',
                'problems' => ['description' => [self::ONE_LINE]],
            ]);
        }

        $this->assertSame($before, $this->rows());
    }

    public function test_a_stamp_left_out_or_of_another_type_is_a_422_under_stamp_said_with_the_other_fields_problems(): void
    {
        $this->base('faq', [], ['description' => 'First.']);
        $before = $this->rows();

        // Raw: PHP would write a float with no fraction as an integer, and a float is no stamp, whole or not.
        foreach (['{"description":"Second."}', '{"description":"Second.","stamp":"1764753342"}', '{"description":"Second.","stamp":1764753342.5}',
            '{"description":"Second.","stamp":1764753342.0}', '{"description":"Second.","stamp":1.7647533420e9}', '{"description":"Second.","stamp":true}',
            '{"description":"Second.","stamp":[1]}', '{"description":"Second.","stamp":{"a":1}}', '{"description":"Second.","stamp":99999999999999999999}'] as $body) {
            $this->send('PUT', '/plexus/api/knowledge/faq', $body)->assertStatus(422)->assertExactJson([
                'message' => 'The knowledge has problems.',
                'problems' => ['stamp' => [self::STAMP]],
            ]);
        }
        $this->describe('faq', ['description' => "two\nlines", 'stamp' => 'x'])->assertStatus(422)
            ->assertJsonPath('problems', ['description' => [self::ONE_LINE], 'stamp' => [self::STAMP]]);

        $this->assertSame($before, $this->rows());
    }

    public function test_a_description_saved_from_an_older_reading_is_stale_and_two_saves_from_one_reading_in_the_stored_second_the_second_is(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [], ['description' => 'First.']);
        $stamp = $this->read('faq')['base']['stamp'];

        $this->describe('faq', ['description' => 'Second.', 'stamp' => $stamp])->assertOk();
        // The clock has not moved: the stored second is still the one the page read, and this save is the second from it.
        $this->describe('faq', ['description' => 'Third.', 'stamp' => $stamp])->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::STALE_BASE]);
        $this->describe('faq', ['description' => 'Third.', 'stamp' => $stamp - 1])->assertStatus(409);
        $this->describe('faq', ['description' => 'Third.', 'stamp' => null])->assertStatus(409);

        $this->assertSame('Second.', KnowledgeBase::where('name', 'faq')->sole()->description);
    }

    public function test_a_description_saved_after_another_added_a_document_is_stale(): void
    {
        $this->base('faq', [['a.txt', 'x']]);
        $stamp = $this->read('faq')['base']['stamp'];
        (new KnowledgeLibrary)->addDocuments('faq', [['name' => 'b.txt', 'text' => 'y']], 'Ada');

        $this->describe('faq', ['description' => 'Second.', 'stamp' => $stamp])->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::STALE_BASE]);
    }

    public function test_a_description_of_a_base_the_library_lacks_is_a_404_and_one_whose_name_breaks_the_rule_is_one_without_a_read_of_the_library(): void
    {
        $this->base('faq');

        $this->describe('nothing-here', ['description' => 'x', 'stamp' => 1])->assertNotFound()->assertExactJson(self::BASE_GONE);
        $this->describe('FAQ', ['description' => 'x', 'stamp' => 1])->assertNotFound()->assertExactJson(self::NOT_FOUND);

        foreach (['Not_A_Name', '12', str_repeat('a', 65), 'a--b', '-a'] as $name) {
            $queries = $this->queriesOnTheLibrary(fn () => $this->describe($name, ['description' => 'x', 'stamp' => 1])->assertNotFound()->assertExactJson(self::NOT_FOUND));
            $this->assertSame([], $queries, $name);
        }
    }

    // A base deleted

    public function test_a_base_is_deleted_with_its_documents_and_a_version_that_held_it_keeps_its_copy(): void
    {
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $this->base('prices', [['p.txt', 'three']]);
        $copy = ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.txt', 'text' => 'one'], ['name' => 'b.txt', 'text' => 'two']]];
        $version = $this->version(['faq' => $copy]);
        $stored = DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $version->getKey())->first();
        $this->assertSame('same', $this->getJson('/plexus/api/knowledge/faq')->json('base.versions.0.library'));
        $others = $this->others();

        $this->remove('faq')->assertOk()->assertExactJson(['deleted' => true]);

        $this->assertSame(['prices'], KnowledgeBase::query()->pluck('name')->all());
        $this->assertSame(['p.txt'], KnowledgeDocument::query()->pluck('name')->all());
        $this->getJson('/plexus/api/knowledge/faq')->assertNotFound();
        $this->assertEquals($stored, DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $version->getKey())->first());
        $this->assertSame($others, $this->others());
        $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()
            ->assertJsonPath('version.documents.library.gone', ['faq']);
    }

    public function test_a_base_that_is_not_there_is_a_404_and_a_name_that_breaks_the_rule_is_one_without_a_read_of_the_library(): void
    {
        $this->base('faq', [['a.txt', 'x']]);
        $before = $this->rows();

        $this->remove('nothing-here')->assertNotFound()->assertExactJson(self::BASE_GONE);
        $this->remove('FAQ')->assertNotFound()->assertExactJson(self::NOT_FOUND);
        foreach (['Not_A_Name', '12', str_repeat('a', 65), 'a--b'] as $name) {
            $queries = $this->queriesOnTheLibrary(fn () => $this->remove($name)->assertNotFound()->assertExactJson(self::NOT_FOUND));
            $this->assertSame([], $queries, $name);
        }

        $this->assertSame($before, $this->rows());
    }

    private function removeWith(string $name, string $body)
    {
        return $this->send('DELETE', '/plexus/api/knowledge/'.$name, $body);
    }

    /** The stamp a page sends with a base's delete: the latest of the base's own and its documents', as its answer gives them. */
    private static function latestOf(array $base): ?int
    {
        $stamps = array_filter([$base['stamp'], ...array_column($base['contents'], 'stamp')], 'is_int');

        return $stamps === [] ? null : max($stamps);
    }

    // Fails without: , $stamp in (new KnowledgeLibrary)->deleteBase($name, $stamp); (KnowledgeController::destroy)
    public function test_a_base_deleted_with_the_stamp_the_page_read_before_a_document_was_saved_is_a_409_and_with_the_new_one_is_deleted(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $read = $this->read('faq')['base'];
        Carbon::setTestNow('2026-12-03 09:20:00');
        $document = $read['contents'][1];
        $this->save('faq', $document['id'], ['name' => 'b.txt', 'text' => 'second', 'stamp' => $document['stamp']])->assertOk();
        $before = $this->rows();

        $this->removeWith('faq', json_encode(['stamp' => self::latestOf($read)]))->assertStatus(409)
            ->assertExactJson(['message' => KnowledgeLibrary::STALE_BASE_DELETE]);
        $this->removeWith('faq', '{"stamp":null}')->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::STALE_BASE_DELETE]);
        $this->assertSame($before, $this->rows());

        $this->removeWith('faq', json_encode(['stamp' => self::latestOf($this->read('faq')['base'])]))->assertOk()->assertExactJson(['deleted' => true]);
        $this->getJson('/plexus/api/knowledge/faq')->assertNotFound();
    }

    // Fails without: array_key_exists('stamp', $body) ? $this->stampOf($body) : [false, true] (KnowledgeController::deleteStampOf), for a base
    public function test_a_base_deleted_with_no_body_or_a_body_with_no_stamp_is_deleted_whatever_was_saved_since(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one']]);
        $this->base('prices', [['p.txt', 'one']]);
        Carbon::setTestNow('2026-12-03 09:20:00');
        foreach (['faq', 'prices'] as $name) {
            $document = $this->read($name)['base']['contents'][0];
            $this->save($name, $document['id'], ['name' => $document['name'], 'text' => 'second', 'stamp' => $document['stamp']])->assertOk();
        }

        $this->remove('faq')->assertOk()->assertExactJson(['deleted' => true]);
        $this->removeWith('prices', '{}')->assertOk()->assertExactJson(['deleted' => true]);

        $this->assertSame(0, KnowledgeBase::query()->count());
    }

    // Fails without: , $shaped in return $this->refused($refusal, $shaped); (KnowledgeController::destroy)
    public function test_a_base_deleted_with_a_stamp_of_another_type_is_a_422_under_stamp_and_one_not_there_is_a_404_first(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        $before = $this->rows();

        foreach (['{"stamp":"1764753342"}', '{"stamp":1764753342.5}', '{"stamp":1764753342.0}', '{"stamp":true}', '{"stamp":[1]}', '{"stamp":{}}'] as $body) {
            $this->removeWith('faq', $body)->assertStatus(422)->assertExactJson([
                'message' => 'The knowledge has problems.',
                'problems' => ['stamp' => [self::STAMP]],
            ]);
        }
        $this->removeWith('nothing-here', '{"stamp":"x"}')->assertNotFound()->assertExactJson(self::BASE_GONE);

        $this->assertSame($before, $this->rows());
    }

    // Fails without: if (($notObject = $this->deleteBodyRefused($request)) !== null) { return $notObject; } (KnowledgeController::destroy)
    public function test_a_base_deleted_with_a_json_body_that_is_not_an_object_is_a_422_and_nothing_is_deleted_or_recorded(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one']]);
        Carbon::setTestNow('2026-12-03 09:20:00');
        $document = $this->read('faq')['base']['contents'][0];
        $this->save('faq', $document['id'], ['name' => 'a.txt', 'text' => 'second', 'stamp' => $document['stamp']])->assertOk();
        $before = $this->rows();

        foreach (['[]', '[1]', '"x"', '1', 'null', '{"stamp":'] as $body) {
            $this->removeWith('faq', $body)->assertStatus(422)->assertExactJson(self::NOT_OBJECT);
        }

        $this->assertSame($before, $this->rows());
        $this->assertSame([], $this->changes());
    }

    public function test_a_body_that_is_not_json_is_a_415_on_the_three_routes_of_a_base_and_the_library_is_not_read(): void
    {
        $this->base('faq', [['a.txt', 'x']]);
        $before = $this->rows();

        $queries = $this->queriesOnTheLibrary(function () {
            $this->send('POST', '/plexus/api/knowledge', 'name=faq', 'application/x-www-form-urlencoded')->assertStatus(415)->assertExactJson(self::NOT_JSON);
            $this->send('POST', '/plexus/api/knowledge', '{"name":"other"}', 'text/plain')->assertStatus(415)->assertExactJson(self::NOT_JSON);
            $this->send('PUT', '/plexus/api/knowledge/faq', 'description=x', 'application/x-www-form-urlencoded')->assertStatus(415)->assertExactJson(self::NOT_JSON);
            // A delete needs no body; one that is sent must be JSON.
            $this->send('DELETE', '/plexus/api/knowledge/faq', 'whatever', 'text/plain')->assertStatus(415)->assertExactJson(self::NOT_JSON);
        });

        $this->assertSame([], $queries);
        $this->assertSame($before, $this->rows());
        $this->send('DELETE', '/plexus/api/knowledge/faq', '{}')->assertOk();
    }

    // Documents added

    private function add(string $base, array $body)
    {
        return $this->send('POST', '/plexus/api/knowledge/'.$base.'/documents', json_encode($body));
    }

    private function save(string $base, int|string $id, array $body)
    {
        return $this->send('PUT', '/plexus/api/knowledge/'.$base.'/documents/'.$id, json_encode($body));
    }

    private function take(string $base, int|string $id)
    {
        return $this->call('DELETE', '/plexus/api/knowledge/'.$base.'/documents/'.$id, [], [], [], ['HTTP_ACCEPT' => 'application/json']);
    }

    /** @return list<string> the names of a base's documents, in their order, as stored */
    private function held(string $base): array
    {
        return KnowledgeDocument::query()->where('base_id', KnowledgeBase::where('name', $base)->value('id'))->orderBy('position')->orderBy('id')->pluck('name')->all();
    }

    private function idOf(string $name, string $base = 'faq'): int
    {
        return (int) KnowledgeDocument::query()->where('base_id', KnowledgeBase::where('name', $base)->value('id'))->where('name', $name)->value('id');
    }

    public function test_each_write_that_leaves_the_base_answers_what_it_wrote_and_never_the_base(): void
    {
        // Fails without: KnowledgeController::written() in place of answer().
        $made = $this->create(['name' => 'faq', 'description' => 'x'])->assertCreated();
        $this->assertSame(['written' => $this->headOf('faq')], $made->json());

        $described = $this->describe('faq', ['description' => 'y', 'stamp' => $made->json('written.stamp')])->assertOk();
        $this->assertSame(['written' => $this->headOf('faq')], $described->json());

        $added = $this->add('faq', ['documents' => [['name' => 'a.txt', 'text' => 'one'], ['name' => 'b.txt', 'text' => 'two']]])->assertCreated();
        $contents = $this->read('faq')['base']['contents'];
        $slim = fn (array $d) => ['id' => $d['id'], 'name' => $d['name'], 'bytes' => $d['bytes'], 'stamp' => $d['stamp']];
        $this->assertSame(['written' => $this->headOf('faq'), 'documents' => array_map($slim, $contents)], $added->json());

        $saved = $this->save('faq', $contents[0]['id'], ['name' => ' c.txt ', 'text' => 'three', 'stamp' => $contents[0]['stamp']])->assertOk();
        $now = $this->read('faq')['base']['contents'];
        $this->assertSame(['written' => $this->headOf('faq'), 'document' => $slim($now[0])], $saved->json());
        $this->assertSame('c.txt', $saved->json('document.name'));

        $ordered = $this->reorder('faq', ['order' => array_reverse(array_column($now, 'id')), 'stamp' => $this->read('faq')['base']['stamp']])->assertOk();
        $this->assertSame(['written' => $this->headOf('faq')], $ordered->json());

        $taken = $this->take('faq', $now[0]['id'])->assertOk();
        $this->assertSame(['written' => $this->headOf('faq'), 'deleted' => true], $taken->json());

        // None carries `base`, `can` or `actor`: a page reads the base again; a base's delete answers `deleted` alone.
        foreach ([$made, $described, $added, $saved, $ordered, $taken] as $answer) {
            $this->assertSame([], array_intersect(['base', 'can', 'actor'], array_keys($answer->json())));
        }
        $this->remove('faq')->assertOk()->assertExactJson(['deleted' => true]);
    }

    public function test_a_404_of_a_write_says_what_is_gone_and_a_malformed_address_says_nothing_more(): void
    {
        // Fails without: `'gone' => $gone` in NotFound::body() and what is gone handed to it in KnowledgeController::refused().
        $this->base('faq', [['a.txt', 'one']]);
        $this->base('prices');
        $id = $this->idOf('a.txt');
        $base = ['message' => 'Not found.', 'gone' => 'base'];
        $document = ['message' => 'Not found.', 'gone' => 'document'];

        $this->save('none', $id, ['name' => 'a.txt', 'text' => 'x', 'stamp' => 1])->assertNotFound()->assertExactJson($base);
        $this->save('prices', $id, ['name' => 'a.txt', 'text' => 'x', 'stamp' => 1])->assertNotFound()->assertExactJson($document);
        $this->save('faq', 999999, ['name' => 'a.txt', 'text' => 'x', 'stamp' => 1])->assertNotFound()->assertExactJson($document);
        $this->take('none', $id)->assertNotFound()->assertExactJson($base);
        $this->take('prices', $id)->assertNotFound()->assertExactJson($document);
        $this->describe('none', ['description' => 'x', 'stamp' => 1])->assertNotFound()->assertExactJson($base);
        $this->reorder('none', ['order' => [1], 'stamp' => 1])->assertNotFound()->assertExactJson($base);
        $this->add('none', ['documents' => [['name' => 'a.txt', 'text' => 'x']]])->assertNotFound()->assertExactJson($base);
        $this->remove('none')->assertNotFound()->assertExactJson($base);

        $this->save('Not_A_Name', $id, ['name' => 'a.txt', 'text' => 'x', 'stamp' => 1])->assertNotFound()->assertExactJson(self::NOT_FOUND);
        $this->save('faq', 'abc', ['name' => 'a.txt', 'text' => 'x', 'stamp' => 1])->assertNotFound()->assertExactJson(self::NOT_FOUND);
    }

    public function test_a_document_saved_after_its_base_was_deleted_says_the_base_is_gone_and_after_it_was_made_again_the_document(): void
    {
        // Fails without: lockedBase($base) asked in KnowledgeLibrary::saveDocument() when the document is missing.
        $this->base('faq', [['a.txt', 'one']]);
        $id = $this->idOf('a.txt');
        $this->remove('faq')->assertOk();
        $this->save('faq', $id, ['name' => 'a.txt', 'text' => 'x', 'stamp' => 1])->assertNotFound()->assertJsonPath('gone', 'base');

        $this->create(['name' => 'faq'])->assertCreated();
        $this->save('faq', $id, ['name' => 'a.txt', 'text' => 'x', 'stamp' => 1])->assertNotFound()->assertJsonPath('gone', 'document');
        $this->getJson("/plexus/api/knowledge/faq/documents/{$id}")->assertNotFound()->assertExactJson(['message' => 'Not found.', 'gone' => 'document']);
    }

    public function test_one_document_is_read_with_its_base_head_and_whether_the_reader_may_write(): void
    {
        // Fails without: the route plexus.api.knowledge.documents.show and KnowledgeController::document().
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        $this->base('faq', [['a.txt', "one\ntwo"], ['b.txt', 'A secret.']]);
        $id = $this->idOf('a.txt');
        $read = $this->read('faq')['base'];

        $response = $this->getJson("/plexus/api/knowledge/faq/documents/{$id}")->assertOk();

        $this->assertSame([
            'document' => $read['contents'][0],
            'base' => ['id' => $read['id'], 'name' => 'faq', 'stamp' => $read['stamp']],
            'can' => ['edit' => true],
            'actor' => 'ada@example.com',
        ], $response->json());
        $this->assertStringNotContainsString('A secret.', $response->getContent());

        Gate::define('editPlexus', fn (?Authenticatable $user) => false);
        $this->getJson("/plexus/api/knowledge/faq/documents/{$id}")->assertOk()->assertJsonPath('can', ['edit' => false]);
    }

    public function test_the_read_of_one_document_is_a_404_with_gone_and_a_malformed_address_or_no_tables_say_their_own(): void
    {
        // Fails without: missing('base') and missing('document') in KnowledgeController::document().
        $this->base('faq', [['a.txt', 'one']]);
        $this->base('prices', [['p.txt', 'two']]);
        $this->getJson('/plexus/api/knowledge/none/documents/'.$this->idOf('a.txt'))->assertNotFound()->assertExactJson(['message' => 'Not found.', 'gone' => 'base']);
        $this->getJson('/plexus/api/knowledge/faq/documents/'.$this->idOf('p.txt', 'prices'))->assertNotFound()->assertExactJson(['message' => 'Not found.', 'gone' => 'document']);
        foreach (['Not_A_Name/documents/1', 'faq/documents/abc', 'faq/documents/0', 'faq/documents/01'] as $address) {
            $this->getJson('/plexus/api/knowledge/'.$address)->assertNotFound()->assertExactJson(self::NOT_FOUND);
        }
        $this->withoutKnowledgeMigration(function () {
            $this->getJson('/plexus/api/knowledge/faq/documents/1')->assertNotFound()->assertExactJson(['message' => 'Not found.', 'gone' => 'base']);
        });
    }

    public function test_documents_are_added_after_those_held_in_the_order_given_credited_to_the_actor_and_the_head_and_the_documents_are_answered(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one']]);
        Carbon::setTestNow('2026-12-03 09:20:00');
        $this->app->make(Plexus::class)->actor(fn () => 'bob@example.com');

        $response = $this->add('faq', ['documents' => [
            ['name' => '  Opening hours.md ', 'text' => "Nine to five.\r\nClosed on Sundays.", 'author' => 'mallory@example.com'],
            ['name' => 'Contact.txt', 'text' => 'Call us.'],
        ], 'author' => 'mallory@example.com'])->assertCreated();

        $read = $this->read('faq')['base'];
        $this->assertSame(['written', 'documents'], array_keys($response->json()));
        $this->assertSame(['written' => $this->headOf('faq'), 'documents' => array_map(fn (array $d) => ['id' => $d['id'], 'name' => $d['name'], 'bytes' => $d['bytes'], 'stamp' => $d['stamp']], array_slice($read['contents'], 1))], $response->json());
        $this->assertSame(['a.txt', 'Opening hours.md', 'Contact.txt'], array_column($read['contents'], 'name'));
        $this->assertSame(['one', "Nine to five.\nClosed on Sundays.", 'Call us.'], array_column($read['contents'], 'text'));
        $this->assertSame([3, 32, 8], array_column($read['contents'], 'bytes'));
        $this->assertSame(['bob@example.com', '2026-12-03T09:20:00+00:00', 3], [$read['author'], $read['saved_at'], $read['documents']]);
        $this->assertSame([null, 'bob@example.com', 'bob@example.com'], KnowledgeDocument::query()->orderBy('position')->pluck('author')->all());
        $this->assertSame('bob@example.com', KnowledgeBase::where('name', 'faq')->sole()->author);
    }

    public function test_a_document_is_not_written_when_the_resolver_throws_and_a_name_that_is_not_utf_8_is_credited_in_sound_text(): void
    {
        $this->base('faq', [['a.txt', 'x'], ['b.txt', 'y']]);
        $id = $this->idOf('a.txt');
        $stamp = $this->read('faq')['base']['contents'][0]['stamp'];
        $order = $this->read('faq')['base'];
        $before = $this->rows();
        $this->app->make(Plexus::class)->actor(fn () => throw new \RuntimeException('The directory of users is down.'));
        $this->app->make(ExceptionHandler::class)->reportable(fn (\Throwable $e) => false);

        $this->add('faq', ['documents' => [['name' => 'c.txt', 'text' => 'z']]])->assertStatus(500);
        $this->save('faq', $id, ['name' => 'a.txt', 'text' => 'Changed.', 'stamp' => $stamp])->assertStatus(500);
        $this->reorder('faq', ['order' => array_reverse(array_column($order['contents'], 'id')), 'stamp' => $order['stamp']])->assertStatus(500);
        $this->take('faq', $id)->assertStatus(500);
        $this->assertSame($before, $this->rows());

        $this->app->make(Plexus::class)->actor(fn () => "ad\xC3a@example.com");
        $this->add('faq', ['documents' => [['name' => 'c.txt', 'text' => 'z']]])->assertCreated()->assertJsonPath('actor', null);
        $this->save('faq', $id, ['name' => 'a.txt', 'text' => 'Changed.', 'stamp' => $stamp])->assertOk();
        foreach (KnowledgeDocument::query()->pluck('author') as $author) {
            $this->assertTrue($author === null || mb_check_encoding($author, 'UTF-8'));
        }
        $this->assertTrue(mb_check_encoding((string) KnowledgeDocument::where('name', 'c.txt')->value('author'), 'UTF-8'));
    }

    public function test_a_list_that_is_no_list_or_is_empty_is_a_422_under_documents(): void
    {
        $this->base('faq', [['a.txt', 'x']]);
        $before = $this->rows();
        $sentence = 'documents must be a list of at least one document';

        foreach ([[], ['documents' => []], ['documents' => 'a.txt'], ['documents' => 12], ['documents' => null], ['documents' => true],
            ['documents' => ['a' => ['name' => 'b.txt', 'text' => 'x']]], ['documents' => ['name' => 'b.txt', 'text' => 'x']]] as $body) {
            $this->add('faq', $body)->assertStatus(422)->assertExactJson([
                'message' => 'The knowledge has problems.',
                'problems' => ['documents' => [$sentence]],
            ]);
        }
        foreach (['[]', '"documents"', 'null', '{', ''] as $body) {
            $this->send('POST', '/plexus/api/knowledge/faq/documents', $body)->assertStatus(422)->assertJsonPath('problems', ['documents' => [$sentence]]);
        }

        $this->assertSame($before, $this->rows());
    }

    public static function names_of_documents(): array
    {
        $oneLine = 'name must be one line that is not blank';

        return [
            'blank' => ['   ', $oneLine],
            'empty' => ['', $oneLine],
            'two lines' => ["a\nb", $oneLine],
            'a carriage return' => ["a\rb", $oneLine],
            'a number' => [12, $oneLine],
            'a list' => [['a.txt'], $oneLine],
            'an object' => [['a' => 1], $oneLine],
            'true' => [true, $oneLine],
            'null' => [null, $oneLine],
            '256 bytes' => [str_repeat('a', 256), 'name must be at most 255 bytes'],
            '128 two-byte letters' => [str_repeat('é', 128), 'name must be at most 255 bytes'],
        ];
    }

    #[DataProvider('names_of_documents')]
    public function test_a_name_of_a_document_that_breaks_the_rule_is_refused_under_its_place_and_name_and_nothing_is_added(mixed $name, string $sentence): void
    {
        $this->base('faq', [['a.txt', 'x']]);
        $before = $this->rows();

        $this->add('faq', ['documents' => [['name' => $name, 'text' => 'Some text.']]])->assertStatus(422)->assertExactJson([
            'message' => 'The knowledge has problems.',
            'problems' => ['0' => ['name' => [$sentence]]],
        ]);

        $this->assertSame($before, $this->rows());
    }

    public function test_a_name_of_255_bytes_with_no_space_and_one_of_two_byte_letters_are_added_and_a_right_to_left_override_is_a_name(): void
    {
        $this->base('faq');

        $this->add('faq', ['documents' => [
            ['name' => str_repeat('a', 255), 'text' => 'x'],
            ['name' => str_repeat('é', 127), 'text' => 'y'],
            ['name' => "\u{202E}txt.exe", 'text' => 'z'],
            ['name' => '<img src=x onerror=alert(1)>', 'text' => 'w'],
            ['name' => '../../x', 'text' => 'v'],
            ['name' => 'a/b?c#d%2F', 'text' => 'u'],
        ]])->assertCreated();

        $this->assertSame([str_repeat('a', 255), str_repeat('é', 127), "\u{202E}txt.exe", '<img src=x onerror=alert(1)>', '../../x', 'a/b?c#d%2F'], $this->held('faq'));
    }

    public function test_a_text_that_is_blank_or_not_sent_or_not_a_string_is_refused_under_text(): void
    {
        $this->base('faq');
        $before = $this->rows();

        foreach (['', '   ', "\n\t\r\n", "\xEF\xBB\xBF", " \0\x0B", 12, ['x'], ['a' => 1], true, null, false] as $text) {
            $this->add('faq', ['documents' => [['name' => 'a.txt', 'text' => $text]]])->assertStatus(422)->assertExactJson([
                'message' => 'The knowledge has problems.',
                'problems' => ['0' => ['text' => ['text must not be blank']]],
            ]);
        }
        $this->add('faq', ['documents' => [['name' => 'a.txt']]])->assertStatus(422)
            ->assertJsonPath('problems', ['0' => ['text' => ['text must not be blank']]]);

        $this->assertSame($before, $this->rows());
    }

    public function test_a_text_of_256_kib_is_added_and_one_byte_more_is_refused(): void
    {
        $this->base('faq');

        $this->add('faq', ['documents' => [['name' => 'most.txt', 'text' => str_repeat('a', 256 * 1024)]]])->assertCreated();
        $before = $this->rows();
        $this->add('faq', ['documents' => [['name' => 'over.txt', 'text' => str_repeat('a', 256 * 1024 + 1)]]])->assertStatus(422)->assertExactJson([
            'message' => 'The knowledge has problems.',
            'problems' => ['0' => ['text' => ['text must be at most 256 KiB']]],
        ]);

        $this->assertSame($before, $this->rows());
        $this->assertSame(256 * 1024, (int) KnowledgeDocument::query()->value('bytes'));
    }

    /** What the page counts of a file, and what the server stores of it: the same, byte for byte. */
    public static function texts(): array
    {
        return [
            'a leading byte-order mark' => ["\xEF\xBB\xBFOpening hours.", 'Opening hours.'],
            'a byte-order mark that is not leading' => ["Hours.\xEF\xBB\xBF", "Hours.\xEF\xBB\xBF"],
            'Windows line endings' => ["one\r\ntwo\r\n", "one\ntwo\n"],
            'a lone carriage return' => ["one\rtwo", "one\ntwo"],
            'mixed line endings' => ["a\r\nb\rc\nd", "a\nb\nc\nd"],
            'non-breaking spaces alone' => ["\u{00A0}\u{00A0}", "\u{00A0}\u{00A0}"],
            'four-byte characters' => ["\u{1F600} done", "\u{1F600} done"],
            'one byte over 256 KiB as sent and under it as stored' => [str_repeat("a\r\n", 87381)."a\r\n", str_repeat("a\n", 87382)],
            'exactly 256 KiB in four-byte characters' => [str_repeat("\u{1F600}", 64 * 1024), str_repeat("\u{1F600}", 64 * 1024)],
            'a text with markup' => ['<script>alert(1)</script> & <b>bold</b>', '<script>alert(1)</script> & <b>bold</b>'],
        ];
    }

    #[DataProvider('texts')]
    public function test_a_text_is_stored_as_the_page_counted_it_byte_for_byte(string $sent, string $stored): void
    {
        $this->base('faq');

        $response = $this->add('faq', ['documents' => [['name' => 'a.txt', 'text' => $sent]]])->assertCreated();

        $row = KnowledgeDocument::query()->sole();
        $this->assertSame($stored, $row->text);
        $this->assertSame(strlen($stored), (int) $row->bytes);
        // The answer carries no text: it says how many bytes the document stored, and the text is read from the base.
        $this->assertSame(strlen($stored), $response->json('documents.0.bytes'));
        $this->assertArrayNotHasKey('text', $response->json('documents.0'));
        // And as it is read back, by the same text it was sent as.
        $this->assertSame($stored, $this->read('faq')['base']['contents'][0]['text']);
    }

    public function test_a_body_that_is_not_valid_json_is_read_as_one_with_no_fields_and_adds_nothing(): void
    {
        $this->base('faq');
        $before = $this->rows();

        // A text that is not UTF-8 cannot arrive through JSON: a body that holds such bytes is not JSON at all, and is read as one
        // with no fields, so the library is never asked. The page's own check of a file's bytes is therefore the only one a file
        // meets before a save. UTF-16 with its mark, and one invalid byte at the end of a megabyte of sound ones:
        $sentence = ['documents' => ['documents must be a list of at least one document']];
        $this->send('POST', '/plexus/api/knowledge/faq/documents', "{\"documents\":[{\"name\":\"a.txt\",\"text\":\"\xFF\xFEa\x00b\x00\"}]}")
            ->assertStatus(422)->assertExactJson(['message' => 'The knowledge has problems.', 'problems' => $sentence]);
        $this->send('POST', '/plexus/api/knowledge/faq/documents', '{"documents":[{"name":"a.txt","text":"'.str_repeat('a', 1024 * 1024)."\xB1\"}]}")
            ->assertStatus(422)->assertExactJson(['message' => 'The knowledge has problems.', 'problems' => $sentence]);

        $this->assertSame($before, $this->rows());
    }

    public function test_a_body_holding_half_of_a_character_is_a_422_of_its_own_on_each_write_that_carries_text_and_nothing_is_written(): void
    {
        // Fails without: the JSON_ERROR_UTF16 check in KnowledgeController::undecodable().
        $this->base('faq', [['a.txt', 'one']]);
        $id = $this->idOf('a.txt');
        $before = $this->rows();
        $half = ['message' => 'The body is not valid JSON: a text in it holds half of a character.'];

        foreach ([
            ['POST', '/plexus/api/knowledge', '{"name":"b\ud800","description":"x"}'],
            ['PUT', '/plexus/api/knowledge/faq', '{"description":"\ud800","stamp":1}'],
            ['POST', '/plexus/api/knowledge/faq/documents', '{"documents":[{"name":"b.txt","text":"\udc00"}]}'],
            ['PUT', '/plexus/api/knowledge/faq/order', '{"order":[1],"stamp":1,"x":"\ud800"}'],
            ['PUT', "/plexus/api/knowledge/faq/documents/{$id}", '{"name":"a.txt","text":"x\ud800","stamp":1}'],
        ] as [$method, $uri, $body]) {
            $this->send($method, $uri, $body)->assertStatus(422)->assertExactJson($half);
        }

        $this->assertSame($before, $this->rows());
    }

    public function test_half_of_a_character_is_said_after_the_415_and_the_addresss_404_and_a_whole_pair_or_other_broken_json_is_read_as_before(): void
    {
        // A pin: the 415 and a malformed address's 404 come first; tried by moving the check above them.
        $this->base('faq');
        $this->send('PUT', '/plexus/api/knowledge/faq', '{"description":"\ud800","stamp":1}', 'text/plain')->assertStatus(415)->assertExactJson(self::NOT_JSON);
        $this->send('PUT', '/plexus/api/knowledge/Not_A_Name', '{"description":"\ud800","stamp":1}')->assertNotFound()->assertExactJson(self::NOT_FOUND);
        $this->send('PUT', '/plexus/api/knowledge/faq/documents/abc', '{"name":"\ud800","text":"x","stamp":1}')->assertNotFound()->assertExactJson(self::NOT_FOUND);

        // A pair whole is a character; another body that is not JSON is read as one with no fields.
        $this->send('POST', '/plexus/api/knowledge', '{"name":"pair","description":"😀"}')->assertCreated();
        $this->send('POST', '/plexus/api/knowledge/faq/documents', '{"documents":')
            ->assertStatus(422)->assertExactJson(['message' => 'The knowledge has problems.', 'problems' => ['documents' => ['documents must be a list of at least one document']]]);
    }

    // Fails without: the 415 asked before the address on each write that names one
    public function test_a_body_that_is_not_json_to_a_malformed_address_is_a_415_and_not_a_404(): void
    {
        foreach ([
            ['PUT', '/plexus/api/knowledge/Not_A_Name'],
            ['DELETE', '/plexus/api/knowledge/Not_A_Name'],
            ['POST', '/plexus/api/knowledge/Not_A_Name/documents'],
            ['PUT', '/plexus/api/knowledge/Not_A_Name/order'],
            ['PUT', '/plexus/api/knowledge/faq/documents/abc'],
            ['DELETE', '/plexus/api/knowledge/faq/documents/abc'],
            ['PUT', '/plexus/api/knowledge-rows/abc/name'],
            ['DELETE', '/plexus/api/knowledge-rows/abc'],
        ] as [$method, $uri]) {
            $this->send($method, $uri, 'whatever', 'text/plain')->assertStatus(415)->assertExactJson(self::NOT_JSON);
        }
    }

    // Fails without: the address asked before the delete's body on each of the three deletes
    public function test_a_delete_of_a_malformed_address_with_a_body_that_is_no_object_is_a_404_and_not_a_422(): void
    {
        foreach (['/plexus/api/knowledge/Not_A_Name', '/plexus/api/knowledge/faq/documents/abc', '/plexus/api/knowledge-rows/abc'] as $uri) {
            $this->send('DELETE', $uri, '[1]')->assertNotFound()->assertExactJson(self::NOT_FOUND);
        }
    }

    // Fails without: the address asked before half of a character, on the order and the added documents
    public function test_half_of_a_character_to_a_malformed_address_of_the_order_or_the_documents_is_a_404(): void
    {
        $this->send('PUT', '/plexus/api/knowledge/Not_A_Name/order', '{"order":[],"name":"\ud800"}')->assertNotFound()->assertExactJson(self::NOT_FOUND);
        $this->send('POST', '/plexus/api/knowledge/Not_A_Name/documents', '{"documents":[{"name":"\ud800","text":"x"}]}')->assertNotFound()->assertExactJson(self::NOT_FOUND);
    }

    public static function longBodies(): array
    {
        return [
            'a knowledge base' => ['/plexus/api/knowledge', '{"name":"long"}'],
            'documents added to one' => ['/plexus/api/knowledge/faq/documents', '{"documents":[{"name":"a.txt","text":"one"}]}'],
        ];
    }

    // Fails without: a body read whole whatever its length, on each POST that makes something (KnowledgeController)
    #[DataProvider('longBodies')]
    public function test_a_body_has_no_bound(string $uri, string $body): void
    {
        $this->base('faq');

        $this->send('POST', $uri, str_repeat(' ', 262145).$body)->assertCreated();
    }

    public function test_one_who_may_not_edit_is_refused_with_the_403_before_half_of_a_character_in_the_body_is_said(): void
    {
        // A pin: the gate refuses before the body is read; tried by taking the gate off the PUT route (the 422 is heard).
        $this->base('faq');
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);
        $before = $this->rows();

        $this->send('PUT', '/plexus/api/knowledge/faq', '{"description":"\ud800","stamp":1}')->assertForbidden();

        $this->assertSame($before, $this->rows());
    }

    public function test_two_names_that_differ_only_in_case_are_two_documents(): void
    {
        // MariaDB's collation ignores case: the library compares bytes, and so do these routes.
        $this->base('faq');

        $this->add('faq', ['documents' => [['name' => 'A.txt', 'text' => 'upper']]])->assertCreated();
        $this->add('faq', ['documents' => [['name' => 'a.txt', 'text' => 'lower']]])->assertCreated();
        $this->add('faq', ['documents' => [['name' => 'B.txt', 'text' => 'upper'], ['name' => 'b.txt', 'text' => 'lower']]])->assertCreated();

        $this->assertSame(['A.txt', 'a.txt', 'B.txt', 'b.txt'], $this->held('faq'));
        // A name in two Unicode forms is two names.
        $this->add('faq', ['documents' => [['name' => "\u{00E9}.txt", 'text' => 'composed'], ['name' => "e\u{0301}.txt", 'text' => 'decomposed']]])->assertCreated();
        $this->assertCount(6, $this->held('faq'));
    }

    public function test_one_unsound_document_among_three_adds_none_names_its_place_and_leaves_the_stamp(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'x']]);
        $before = $this->rows();
        Carbon::setTestNow('2026-12-03 09:20:00');

        $this->add('faq', ['documents' => [
            ['name' => 'b.txt', 'text' => 'one'],
            ['name' => "two\nlines", 'text' => ''],
            ['name' => 'd.txt', 'text' => 'three'],
        ]])->assertStatus(422)->assertExactJson([
            'message' => 'The knowledge has problems.',
            'problems' => ['1' => ['name' => ['name must be one line that is not blank'], 'text' => ['text must not be blank']]],
        ]);
        // A document that is no object has no field to read.
        $this->add('faq', ['documents' => ['a.txt', 12, null, ['b.txt']]])->assertStatus(422)
            ->assertJsonPath('problems.0.name', ['name must be one line that is not blank'])
            ->assertJsonPath('problems.3.text', ['text must not be blank']);

        $this->assertSame($before, $this->rows());
    }

    public function test_problems_of_the_place_zero_alone_are_a_json_object_and_not_a_list(): void
    {
        $this->base('faq');

        $content = $this->add('faq', ['documents' => [['name' => '', 'text' => 'x']]])->assertStatus(422)->getContent();
        $this->assertStringContainsString('"problems":{"0":{"name":', $content);
        // A name that is taken: the same shape.
        $this->add('faq', ['documents' => [['name' => 'a.txt', 'text' => 'x']]])->assertCreated();
        $content = $this->add('faq', ['documents' => [['name' => 'a.txt', 'text' => 'y']]])->assertStatus(422)->getContent();
        $this->assertStringContainsString('"problems":{"0":{"name":["name is taken by another document of this knowledge base"]}}', $content);
    }

    public function test_a_name_the_base_holds_or_given_twice_is_a_422_under_its_place_and_name_and_none_is_added(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one']]);
        $before = $this->rows();
        $taken = 'name is taken by another document of this knowledge base';

        $this->add('faq', ['documents' => [['name' => 'b.txt', 'text' => 'x'], ['name' => ' a.txt', 'text' => 'two'], ['name' => 'c.txt', 'text' => 'y']]])->assertStatus(422)->assertExactJson([
            'message' => $taken,
            'problems' => ['1' => ['name' => [$taken]]],
        ]);
        $this->add('faq', ['documents' => [['name' => 'b.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']]])->assertStatus(422)->assertExactJson([
            'message' => $taken,
            'problems' => ['1' => ['name' => [$taken]]],
        ]);

        $this->assertSame($before, $this->rows());
    }

    public function test_documents_added_to_a_base_the_library_lacks_are_a_404_and_one_whose_name_breaks_the_rule_is_one_without_a_read_of_the_library(): void
    {
        $this->base('faq');
        $body = ['documents' => [['name' => 'a.txt', 'text' => 'x']]];

        $this->add('nothing-here', $body)->assertNotFound()->assertExactJson(self::BASE_GONE);
        $this->add('FAQ', $body)->assertNotFound()->assertExactJson(self::NOT_FOUND);
        foreach (['Not_A_Name', '12', str_repeat('a', 65), 'a--b'] as $name) {
            $queries = $this->queriesOnTheLibrary(fn () => $this->add($name, $body)->assertNotFound()->assertExactJson(self::NOT_FOUND));
            $this->assertSame([], $queries, $name);
        }

        $this->assertSame(0, KnowledgeDocument::query()->count());
    }

    // A document saved

    public function test_a_document_is_saved_under_its_own_stamp_credited_to_the_actor_and_the_head_and_the_document_are_answered(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $read = $this->read('faq')['base'];
        $id = $read['contents'][1]['id'];
        Carbon::setTestNow('2026-12-03 09:20:00');
        $this->app->make(Plexus::class)->actor(fn () => 'bob@example.com');

        $response = $this->save('faq', $id, ['name' => '  Renamed.md ', 'text' => "new\r\ntext", 'stamp' => $read['contents'][1]['stamp'], 'author' => 'mallory@example.com'])->assertOk();

        $now = $this->read('faq')['base'];
        $this->assertSame(['written', 'document'], array_keys($response->json()));
        $this->assertSame(['written' => $this->headOf('faq'), 'document' => ['id' => $id, 'name' => 'Renamed.md', 'bytes' => 8, 'stamp' => $now['contents'][1]['stamp']]], $response->json());
        $this->assertSame(['a.txt', 'Renamed.md'], array_column($now['contents'], 'name'));
        $this->assertSame(['one', "new\ntext"], array_column($now['contents'], 'text'));
        $this->assertSame(['bob@example.com', '2026-12-03T09:20:00+00:00'], [$now['author'], $now['saved_at']]);
        $this->assertSame('bob@example.com', KnowledgeDocument::find($id)->author);
        // The document's own stamp moved, the base's did not, and the order stayed.
        $this->assertSame($read['stamp'], $response->json('written.stamp'));
        $this->assertSame($read['contents'][0]['stamp'], $now['contents'][0]['stamp']);
        $this->assertNotSame($read['contents'][1]['stamp'], $response->json('document.stamp'));
    }

    public function test_a_save_that_is_stale_is_a_409_with_its_sentence_and_two_saves_from_one_reading_in_the_stored_second_the_second_is(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one']]);
        $document = $this->read('faq')['base']['contents'][0];

        $this->save('faq', $document['id'], ['name' => 'a.txt', 'text' => 'second', 'stamp' => $document['stamp']])->assertOk();
        // The clock has not moved: the stored second is still the one the page read, and this save is the second from it.
        $this->save('faq', $document['id'], ['name' => 'a.txt', 'text' => 'third', 'stamp' => $document['stamp']])->assertStatus(409)
            ->assertExactJson(['message' => KnowledgeLibrary::STALE_DOCUMENT]);
        $this->save('faq', $document['id'], ['name' => 'a.txt', 'text' => 'third', 'stamp' => null])->assertStatus(409);
        $this->save('faq', $document['id'], ['name' => 'a.txt', 'text' => 'third', 'stamp' => $document['stamp'] - 1])->assertStatus(409);

        $this->assertSame('second', KnowledgeDocument::find($document['id'])->text);
    }

    public function test_a_document_saved_after_it_was_deleted_meanwhile_is_a_404_and_nothing_is_written(): void
    {
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $document = $this->read('faq')['base']['contents'][0];
        $this->take('faq', $document['id'])->assertOk();
        $before = $this->rows();

        $this->save('faq', $document['id'], ['name' => 'a.txt', 'text' => 'Late.', 'stamp' => $document['stamp']])->assertNotFound()->assertExactJson(self::DOCUMENT_GONE);

        $this->assertSame($before, $this->rows());
        $this->assertSame(['b.txt'], $this->held('faq'));
    }

    public function test_a_document_whose_time_is_null_is_saved_with_a_null_stamp_and_an_integer_is_stale(): void
    {
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        DB::connection(config('plexus.connection'))->table('plexus_knowledge_documents')->update(['updated_at' => null]);
        [$a, $b] = $this->read('faq')['base']['contents'];
        $this->assertNull($a['stamp']);
        $this->assertNull($b['stamp']);

        // A stamp the page read as none is the stamp of a row that has none: it passes, and the row then has a time.
        $this->save('faq', $a['id'], ['name' => 'a.txt', 'text' => 'Saved.', 'stamp' => null])->assertOk();
        $this->assertSame('Saved.', KnowledgeDocument::find($a['id'])->text);
        $this->assertIsInt($this->read('faq')['base']['contents'][0]['stamp']);

        // An integer is not the stamp of a row that has none: stale, and nothing is written.
        $this->save('faq', $b['id'], ['name' => 'b.txt', 'text' => 'Late.', 'stamp' => 1])->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::STALE_DOCUMENT]);
        $this->assertSame('two', KnowledgeDocument::find($b['id'])->text);
    }

    public function test_the_refusals_come_in_their_order_a_document_unsound_and_taken_says_it_is_unsound_and_a_bad_stamp_is_said_after_a_missing_base_and_the_tables(): void
    {
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        [$a] = $this->read('faq')['base']['contents'];

        // Unsound and taken at once: the name another document bears, and a blank text. The unsound text is the one said, and the
        // name taken is not (it would be said only once the rest is sound).
        $this->save('faq', $a['id'], ['name' => 'b.txt', 'text' => '', 'stamp' => $a['stamp']])->assertStatus(422)
            ->assertExactJson(['message' => 'The knowledge has problems.', 'problems' => ['text' => ['text must not be blank']]]);
        $this->save('faq', $a['id'], ['name' => 'b.txt', 'text' => 'x', 'stamp' => $a['stamp']])->assertStatus(422)
            ->assertExactJson(['message' => 'name is taken by another document of this knowledge base', 'problems' => ['name' => ['name is taken by another document of this knowledge base']]]);

        // A stamp that is no stamp, on a base the library lacks: it is not found, and no problem of the stamp is said.
        $this->describe('nothing-here', ['description' => 'x', 'stamp' => 'bad'])->assertNotFound()->assertExactJson(self::BASE_GONE);
        $this->describe('faq', ['description' => 'x', 'stamp' => 'bad'])->assertStatus(422)
            ->assertExactJson(['message' => 'The knowledge has problems.', 'problems' => ['stamp' => [self::STAMP]]]);

        // And without the tables: that is what is said, whatever the stamp.
        $this->withoutKnowledgeMigration(function () {
            $this->describe('faq', ['description' => 'x', 'stamp' => 'bad'])->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::NO_TABLES]);
            $this->reorder('faq', ['order' => [1], 'stamp' => 'bad'])->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::NO_TABLES]);
        });
    }

    public function test_two_editors_of_two_documents_both_pass_and_a_save_after_a_document_was_added_still_passes(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        [$a, $b] = $this->read('faq')['base']['contents'];

        $this->save('faq', $a['id'], ['name' => 'a.txt', 'text' => 'first editor', 'stamp' => $a['stamp']])->assertOk();
        $this->save('faq', $b['id'], ['name' => 'b.txt', 'text' => 'second editor', 'stamp' => $b['stamp']])->assertOk();
        (new KnowledgeLibrary)->addDocuments('faq', [['name' => 'c.txt', 'text' => 'added']], 'Cy');
        $this->save('faq', $b['id'], ['name' => 'b.txt', 'text' => 'again', 'stamp' => $this->read('faq')['base']['contents'][1]['stamp']])->assertOk();

        $this->assertSame(['first editor', 'again', 'added'], KnowledgeDocument::query()->orderBy('position')->pluck('text')->all());
    }

    public function test_a_document_saved_under_a_name_another_document_holds_is_a_422_under_name_and_under_its_own_is_not(): void
    {
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        [$a, $b] = $this->read('faq')['base']['contents'];
        $before = $this->rows();
        $taken = 'name is taken by another document of this knowledge base';

        $this->save('faq', $b['id'], ['name' => ' a.txt ', 'text' => 'x', 'stamp' => $b['stamp']])->assertStatus(422)->assertExactJson([
            'message' => $taken,
            'problems' => ['name' => [$taken]],
        ]);
        $this->assertSame($before, $this->rows());

        $this->save('faq', $b['id'], ['name' => 'b.txt', 'text' => 'changed', 'stamp' => $b['stamp']])->assertOk();
        // A name that differs by case only is another name.
        $this->save('faq', $b['id'], ['name' => 'A.txt', 'text' => 'changed', 'stamp' => $this->read('faq')['base']['contents'][1]['stamp']])->assertOk();
    }

    public function test_a_document_saved_with_a_name_or_a_text_that_breaks_the_rule_is_refused_under_the_field_and_nothing_is_written(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        $document = $this->read('faq')['base']['contents'][0];
        $before = $this->rows();

        $oneLine = 'name must be one line that is not blank';
        foreach ([['', $oneLine], ['   ', $oneLine], ["a\nb", $oneLine], [str_repeat('a', 256), 'name must be at most 255 bytes'], [12, $oneLine], [null, $oneLine], [['a'], $oneLine], [true, $oneLine]] as [$name, $sentence]) {
            $this->save('faq', $document['id'], ['name' => $name, 'text' => 'x', 'stamp' => $document['stamp']])->assertStatus(422)
                ->assertExactJson(['message' => 'The knowledge has problems.', 'problems' => ['name' => [$sentence]]]);
        }
        $blank = 'text must not be blank';
        foreach ([['', $blank], ['   ', $blank], [12, $blank], [null, $blank], [['x'], $blank], [['a' => 1], $blank], [true, $blank], [str_repeat('a', 256 * 1024 + 1), 'text must be at most 256 KiB']] as [$text, $sentence]) {
            $this->save('faq', $document['id'], ['name' => 'a.txt', 'text' => $text, 'stamp' => $document['stamp']])->assertStatus(422)
                ->assertExactJson(['message' => 'The knowledge has problems.', 'problems' => ['text' => [$sentence]]]);
        }
        $this->save('faq', $document['id'], ['stamp' => $document['stamp']])->assertStatus(422)
            ->assertExactJson(['message' => 'The knowledge has problems.', 'problems' => [
                'name' => ['name must be one line that is not blank'], 'text' => ['text must not be blank'],
            ]]);

        $this->assertSame($before, $this->rows());
    }

    public function test_a_document_saved_with_a_stamp_left_out_or_of_another_type_is_a_422_under_stamp_with_the_other_problems(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        $id = $this->idOf('a.txt');
        $before = $this->rows();

        foreach (['{"name":"a.txt","text":"x"}', '{"name":"a.txt","text":"x","stamp":"1764753342"}', '{"name":"a.txt","text":"x","stamp":1764753342.5}',
            '{"name":"a.txt","text":"x","stamp":1764753342.0}', '{"name":"a.txt","text":"x","stamp":true}', '{"name":"a.txt","text":"x","stamp":[1]}',
            '{"name":"a.txt","text":"x","stamp":{}}'] as $body) {
            $this->send('PUT', '/plexus/api/knowledge/faq/documents/'.$id, $body)->assertStatus(422)->assertExactJson([
                'message' => 'The knowledge has problems.',
                'problems' => ['stamp' => [self::STAMP]],
            ]);
        }
        $this->send('PUT', '/plexus/api/knowledge/faq/documents/'.$id, '{"name":"","text":"x","stamp":"x"}')->assertStatus(422)
            ->assertJsonPath('problems', ['name' => ['name must be one line that is not blank'], 'stamp' => [self::STAMP]]);

        $this->assertSame($before, $this->rows());
    }

    public static function addresses(): array
    {
        return [
            'zero' => ['0'],
            'a leading zero' => ['01'],
            'an exponent' => ['1e3'],
            'nineteen digits' => ['1000000000000000000'],
            'a letter' => ['x'],
            'a sign' => ['-1'],
            'a plus' => ['+1'],
            'a fraction' => ['1.5'],
            'a hex number' => ['0x1'],
            'an id that is not there' => ['999999'],
            'encoded blanks' => ['%201'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_an_id_that_is_no_document_number_or_not_there_is_a_404_on_the_three_routes_and_no_row_changes(string $id): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        $before = $this->rows();

        // An id that is a number and is not there is a document gone; one that is no number is not looked for.
        $said = $id === '999999' ? self::DOCUMENT_GONE : self::NOT_FOUND;
        $this->save('faq', $id, ['name' => 'a.txt', 'text' => 'x', 'stamp' => 1])->assertNotFound()->assertExactJson($said);
        $this->take('faq', $id)->assertNotFound()->assertExactJson($said);

        $this->assertSame($before, $this->rows());
    }

    // Fails without: a row's id with a leading zero is no id, on the two routes of a base's row and the two of a document.
    public function test_an_existing_rows_id_with_a_leading_zero_is_a_404_and_no_row_changes(): void
    {
        $document = '00'.$this->base('faq', [['a.txt', 'one']])->documents()->sole()->getKey();
        $base = '00'.$this->base('Not_A_Name')->getKey();
        $before = $this->rows();

        $this->save('faq', $document, ['name' => 'a.txt', 'text' => 'x', 'stamp' => 1])->assertNotFound()->assertExactJson(self::NOT_FOUND);
        $this->take('faq', $document)->assertNotFound()->assertExactJson(self::NOT_FOUND);
        $this->rename($base, ['name' => 'sound', 'stamp' => 1])->assertNotFound()->assertExactJson(self::NOT_FOUND);
        $this->removeById($base)->assertNotFound()->assertExactJson(self::NOT_FOUND);

        $this->assertSame($before, $this->rows());
    }

    public function test_an_id_of_a_document_of_another_base_is_a_404_whoever_asks_and_that_document_is_as_it_was(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one']]);
        $this->base('prices', [['p.txt', 'two']]);
        $other = $this->read('prices')['base']['contents'][0];
        $before = $this->rows();

        $this->save('faq', $other['id'], ['name' => 'p.txt', 'text' => 'overwritten', 'stamp' => $other['stamp']])->assertNotFound()->assertExactJson(self::DOCUMENT_GONE);
        $this->take('faq', $other['id'])->assertNotFound()->assertExactJson(self::DOCUMENT_GONE);
        $this->save('faq', $other['id'], ['name' => '', 'text' => '', 'stamp' => 'x'])->assertNotFound();
        // A base the library lacks, and one whose name breaks the rule, without a read of the library.
        $this->save('nothing-here', $other['id'], ['name' => 'p.txt', 'text' => 'x', 'stamp' => 1])->assertNotFound();
        foreach (['Not_A_Name', '12', 'a--b'] as $name) {
            $queries = $this->queriesOnTheLibrary(function () use ($name, $other) {
                $this->save($name, $other['id'], ['name' => 'p.txt', 'text' => 'x', 'stamp' => 1])->assertNotFound()->assertExactJson(self::NOT_FOUND);
                $this->take($name, $other['id'])->assertNotFound()->assertExactJson(self::NOT_FOUND);
            });
            $this->assertSame([], $queries, $name);
        }

        $this->assertSame($before, $this->rows());
    }

    // The order

    /** @return array{array, array} a base deleted and made again under its name in one stored second: what the page read of the first, and the second */
    private function madeAgainInTheSameSecond(): array
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->create(['name' => 'faq'])->assertCreated();
        $this->add('faq', ['documents' => [['name' => 'a.txt', 'text' => 'one'], ['name' => 'b.txt', 'text' => 'two']]])->assertCreated();
        $first = $this->read('faq')['base'];
        $this->remove('faq')->assertOk();
        $this->create(['name' => 'faq'])->assertCreated();
        $this->add('faq', ['documents' => [['name' => 'a.txt', 'text' => 'one'], ['name' => 'b.txt', 'text' => 'two']]])->assertCreated();
        $second = $this->read('faq')['base'];

        $this->assertSame($first['stamp'], $second['stamp']);
        $this->assertNotSame($first['id'], $second['id']);

        return [$first, $second];
    }

    public function test_the_base_answer_and_the_list_carry_the_rows_id(): void
    {
        $row = $this->base('faq', [['a.txt', 'one']]);

        $this->assertSame($row->getKey(), $this->read('faq')['base']['id']);
        $this->assertSame([$row->getKey()], array_column($this->getJson('/plexus/api/knowledge')->json('bases'), 'id'));
    }

    public function test_a_description_with_the_id_of_a_base_made_again_in_the_same_second_is_stale_and_writes_nothing(): void
    {
        [$first, $second] = $this->madeAgainInTheSameSecond();
        $rows = $this->rows();
        $changes = $this->changes();

        $this->describe('faq', ['description' => 'Over it.', 'stamp' => $first['stamp'], 'id' => $first['id']])
            ->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::STALE_BASE]);

        $this->assertSame([$rows, $changes], [$this->rows(), $this->changes()]);
        $this->describe('faq', ['description' => 'Over it.', 'stamp' => $second['stamp'], 'id' => $second['id']])->assertOk();
    }

    public function test_an_order_with_the_id_of_a_base_made_again_in_the_same_second_is_stale_and_writes_nothing(): void
    {
        [$first, $second] = $this->madeAgainInTheSameSecond();
        $ids = array_reverse(array_column($second['contents'], 'id'));
        $rows = $this->rows();

        $this->reorder('faq', ['order' => $ids, 'stamp' => $first['stamp'], 'id' => $first['id']])
            ->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::STALE_BASE]);

        $this->assertSame($rows, $this->rows());
        $this->reorder('faq', ['order' => $ids, 'stamp' => $second['stamp'], 'id' => $second['id']])->assertOk();
    }

    public function test_a_delete_with_the_id_of_a_base_made_again_in_the_same_second_is_stale_and_deletes_nothing(): void
    {
        [$first, $second] = $this->madeAgainInTheSameSecond();
        $latest = max($second['stamp'], ...array_column($second['contents'], 'stamp'));
        $rows = $this->rows();
        $changes = $this->changes();

        $this->removeWith('faq', json_encode(['stamp' => $latest, 'id' => $first['id']]))
            ->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::STALE_BASE_DELETE]);
        $this->removeWith('faq', json_encode(['id' => $first['id']]))->assertStatus(409);

        $this->assertSame([$rows, $changes], [$this->rows(), $this->changes()]);
        $this->removeWith('faq', json_encode(['stamp' => $latest, 'id' => $second['id']]))->assertOk()->assertExactJson(['deleted' => true]);
        $this->assertSame([], $this->rows()[0]);
    }

    public function test_a_write_without_the_id_is_as_it_was_in_the_same_second(): void
    {
        [$first, $second] = $this->madeAgainInTheSameSecond();

        $this->describe('faq', ['description' => 'No id.', 'stamp' => $first['stamp']])->assertOk();
        $stamp = $this->read('faq')['base']['stamp'];
        $this->reorder('faq', ['order' => array_reverse(array_column($second['contents'], 'id')), 'stamp' => $stamp])->assertOk();
        $this->remove('faq')->assertOk();
        $this->assertSame([], $this->rows()[0]);
    }

    public function test_an_id_that_is_not_an_integer_is_stale_and_a_null_one_asks_nothing(): void
    {
        $this->madeAgainInTheSameSecond();
        $stamp = $this->read('faq')['base']['stamp'];

        $this->describe('faq', ['description' => 'x', 'stamp' => $stamp, 'id' => 'abc'])->assertStatus(409);
        $this->describe('faq', ['description' => 'x', 'stamp' => $stamp, 'id' => null])->assertOk();
    }

    public function test_an_id_sent_as_a_float_is_stale_though_it_equals_the_rows(): void
    {
        [, $second] = $this->madeAgainInTheSameSecond();
        $stamp = $this->read('faq')['base']['stamp'];

        $this->send('PUT', '/plexus/api/knowledge/faq', '{"description":"x","stamp":'.$stamp.',"id":'.$second['id'].'.0}')->assertStatus(409);
        $this->describe('faq', ['description' => 'x', 'stamp' => $stamp, 'id' => $second['id']])->assertOk();
    }

    private function reorder(string $base, array $body)
    {
        return $this->send('PUT', '/plexus/api/knowledge/'.$base.'/order', json_encode($body));
    }

    public function test_the_order_is_saved_the_base_stamp_moves_the_actor_is_credited_and_the_head_is_answered(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two'], ['c.txt', 'three']], ['author' => 'ada@example.com']);
        $read = $this->read('faq')['base'];
        [$a, $b, $c] = array_column($read['contents'], 'id');
        Carbon::setTestNow('2026-12-03 09:20:00');
        $this->app->make(Plexus::class)->actor(fn () => 'cy@example.com');

        $response = $this->reorder('faq', ['order' => [$c, $a, $b], 'stamp' => $read['stamp'], 'author' => 'mallory@example.com'])->assertOk();

        $now = $this->read('faq')['base'];
        $this->assertSame(['written'], array_keys($response->json()));
        $this->assertSame(['written' => $this->headOf('faq')], $response->json());
        $this->assertSame(['c.txt', 'a.txt', 'b.txt'], array_column($now['contents'], 'name'));
        $this->assertSame(['cy@example.com', '2026-12-03T09:20:00+00:00'], [$now['author'], $now['saved_at']]);
        $this->assertGreaterThan($read['stamp'], $response->json('written.stamp'));
        // No document's own stamp moved with its place.
        $this->assertEqualsCanonicalizing(array_column($read['contents'], 'stamp', 'id'), array_column($now['contents'], 'stamp', 'id'));
        $this->assertSame('cy@example.com', KnowledgeBase::where('name', 'faq')->sole()->author);
    }

    public function test_an_order_from_an_older_reading_is_stale_after_a_document_was_added_or_deleted_and_two_orders_from_one_reading_the_second_is(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $read = $this->read('faq')['base'];
        [$a, $b] = array_column($read['contents'], 'id');

        $this->reorder('faq', ['order' => [$b, $a], 'stamp' => $read['stamp']])->assertOk();
        // The clock has not moved: the stored second is still the one the page read.
        $this->reorder('faq', ['order' => [$a, $b], 'stamp' => $read['stamp']])->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::STALE_BASE]);
        $this->reorder('faq', ['order' => [$a, $b], 'stamp' => null])->assertStatus(409);

        $fresh = $this->read('faq')['base'];
        $c = (new KnowledgeLibrary)->addDocuments('faq', [['name' => 'c.txt', 'text' => 'three']], 'Di')[0]->getKey();
        $this->reorder('faq', ['order' => [$a, $b], 'stamp' => $fresh['stamp']])->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::STALE_BASE]);
        $fresh = $this->read('faq')['base'];
        (new KnowledgeLibrary)->deleteDocument($c, 'Di');
        $this->reorder('faq', ['order' => [$a, $b], 'stamp' => $fresh['stamp']])->assertStatus(409);

        $this->assertSame(['b.txt', 'a.txt'], $this->held('faq'));
    }

    public function test_an_order_that_is_not_each_document_of_the_base_once_is_a_422_under_order_and_nothing_moves(): void
    {
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $this->base('prices', [['p.txt', 'three']]);
        $read = $this->read('faq')['base'];
        [$a, $b] = array_column($read['contents'], 'id');
        $other = $this->idOf('p.txt', 'prices');
        $before = $this->rows();

        foreach ([[], [$a], [$a, $a], [$a, $b, $a], [$a, $b, $other], [$a, $other], [$a, $b, 999999], [$a, null], [$a, 1.5], [$a, true], [$a, [$b]], [$a, 'x'],
            [$a, '1e3'], [$a, -1], [$a, 0], [$a, ['id' => $b]]] as $order) {
            $this->reorder('faq', ['order' => $order, 'stamp' => $read['stamp']])->assertStatus(422)->assertExactJson([
                'message' => 'The knowledge has problems.',
                'problems' => ['order' => ['order must name each document of the base once']],
            ]);
        }

        $this->assertSame($before, $this->rows());
    }

    public function test_an_order_that_is_no_list_or_left_out_is_a_422_under_order(): void
    {
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $read = $this->read('faq')['base'];
        [$a, $b] = array_column($read['contents'], 'id');
        $before = $this->rows();

        foreach ([['stamp' => $read['stamp']], ['order' => null], ['order' => 12], ['order' => true], ['order' => "$a,$b"], ['order' => ['x' => $a, 'y' => $b]],
            ['order' => ['0' => $b, '5' => $a]]] as $body) {
            $this->reorder('faq', ['stamp' => $read['stamp'], ...$body])->assertStatus(422)->assertExactJson([
                'message' => 'The knowledge has problems.',
                'problems' => ['order' => ['order must name each document of the base once']],
            ]);
        }
        foreach (['[]', 'null', '{'] as $body) {
            $this->send('PUT', '/plexus/api/knowledge/faq/order', $body)->assertStatus(422)->assertJsonPath('problems.stamp', [self::STAMP]);
        }

        $this->assertSame($before, $this->rows());
    }

    public function test_an_order_with_a_stamp_left_out_or_of_another_type_is_a_422_under_stamp(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        $id = $this->idOf('a.txt');
        $before = $this->rows();

        foreach (['{"order":[%d]}', '{"order":[%d],"stamp":"1764753342"}', '{"order":[%d],"stamp":1764753342.5}', '{"order":[%d],"stamp":1764753342.0}', '{"order":[%d],"stamp":true}'] as $body) {
            $this->send('PUT', '/plexus/api/knowledge/faq/order', sprintf($body, $id))->assertStatus(422)->assertExactJson([
                'message' => 'The knowledge has problems.',
                'problems' => ['stamp' => [self::STAMP]],
            ]);
        }
        // The library asks the stamp of an order before it weighs the order itself: a stamp that is none is said alone.
        $this->send('PUT', '/plexus/api/knowledge/faq/order', '{"order":[1,1],"stamp":"x"}')->assertStatus(422)
            ->assertExactJson(['message' => 'The knowledge has problems.', 'problems' => ['stamp' => [self::STAMP]]]);

        $this->assertSame($before, $this->rows());
    }

    public function test_the_order_of_a_base_the_library_lacks_is_a_404_and_one_whose_name_breaks_the_rule_is_one_without_a_read_of_the_library(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        $body = ['order' => [1], 'stamp' => 1];

        $this->reorder('nothing-here', $body)->assertNotFound()->assertExactJson(self::BASE_GONE);
        $this->reorder('FAQ', $body)->assertNotFound();
        foreach (['Not_A_Name', '12', str_repeat('a', 65), 'a--b'] as $name) {
            $queries = $this->queriesOnTheLibrary(fn () => $this->reorder($name, $body)->assertNotFound()->assertExactJson(self::NOT_FOUND));
            $this->assertSame([], $queries, $name);
        }
        $queries = $this->queriesOnTheLibrary(fn () => $this->send('PUT', '/plexus/api/knowledge/faq/order', 'order=1', 'text/plain')->assertStatus(415)->assertExactJson(self::NOT_JSON));
        $this->assertSame([], $queries);
    }

    // A document deleted

    public function test_a_document_is_deleted_the_base_stamp_moves_it_is_credited_and_the_head_is_answered_and_the_base_is_read_without_it(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']], ['author' => 'ada@example.com']);
        $read = $this->read('faq')['base'];
        Carbon::setTestNow('2026-12-03 09:20:00');
        $this->app->make(Plexus::class)->actor(fn () => 'di@example.com');

        $response = $this->take('faq', $read['contents'][0]['id'])->assertOk();

        $now = $this->read('faq')['base'];
        $this->assertSame(['written', 'deleted'], array_keys($response->json()));
        $this->assertSame(['written' => $this->headOf('faq'), 'deleted' => true], $response->json());
        $this->assertSame(['b.txt'], array_column($now['contents'], 'name'));
        $this->assertSame(['di@example.com', '2026-12-03T09:20:00+00:00', 1, 3], [
            $now['author'], $now['saved_at'], $now['documents'], $now['bytes'],
        ]);
        $this->assertGreaterThan($read['stamp'], $response->json('written.stamp'));
        $this->assertSame('di@example.com', KnowledgeBase::where('name', 'faq')->sole()->author);
    }

    public function test_a_document_that_was_deleted_meanwhile_is_a_404_and_a_version_that_held_the_base_goes_behind(): void
    {
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $copy = ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.txt', 'text' => 'one'], ['name' => 'b.txt', 'text' => 'two']]];
        $version = $this->version(['faq' => $copy]);
        $stored = DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $version->getKey())->first();
        $others = $this->others();
        $id = $this->idOf('a.txt');

        $this->take('faq', $id)->assertOk();
        $this->take('faq', $id)->assertNotFound()->assertExactJson(self::DOCUMENT_GONE);

        $this->assertEquals($stored, DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $version->getKey())->first());
        $this->assertSame($others, $this->others());
        $this->getJson('/plexus/api/versions/'.$version->getKey())->assertOk()
            ->assertJsonPath('version.documents.library.behind', ['faq']);
    }

    private function takeWith(string $base, int|string $id, string $body)
    {
        return $this->send('DELETE', '/plexus/api/knowledge/'.$base.'/documents/'.$id, $body);
    }

    // Fails without: , $stamp in (new KnowledgeLibrary)->deleteDocument((int) $id, Actor::of($request), $name, $stamp); (KnowledgeController::deleteDocument)
    public function test_a_document_deleted_with_the_stamp_the_page_read_before_another_saved_it_is_a_409_and_with_the_new_one_is_deleted(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $document = $this->read('faq')['base']['contents'][0];
        $saved = $this->save('faq', $document['id'], ['name' => 'a.txt', 'text' => 'second', 'stamp' => $document['stamp']])->assertOk();
        $before = $this->rows();

        $this->takeWith('faq', $document['id'], json_encode(['stamp' => $document['stamp']]))->assertStatus(409)
            ->assertExactJson(['message' => KnowledgeLibrary::STALE_DOCUMENT_DELETE]);
        $this->takeWith('faq', $document['id'], '{"stamp":null}')->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::STALE_DOCUMENT_DELETE]);
        $this->assertSame($before, $this->rows());

        $this->takeWith('faq', $document['id'], json_encode(['stamp' => $saved->json('document.stamp')]))->assertOk();
        $this->assertSame('b.txt', $this->read('faq')['base']['contents'][0]['name']);
        $this->assertSame(['b.txt'], $this->held('faq'));
    }

    // Fails without: array_key_exists('stamp', $body) ? $this->stampOf($body) : [false, true] (KnowledgeController::deleteStampOf)
    public function test_a_document_deleted_with_no_body_or_a_body_with_no_stamp_is_deleted_whatever_was_saved_since(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two'], ['c.txt', 'three']]);
        [$a, $b] = $this->read('faq')['base']['contents'];
        $this->save('faq', $a['id'], ['name' => 'a.txt', 'text' => 'second', 'stamp' => $a['stamp']])->assertOk();
        $this->save('faq', $b['id'], ['name' => 'b.txt', 'text' => 'second', 'stamp' => $b['stamp']])->assertOk();

        $this->take('faq', $a['id'])->assertOk();
        $this->takeWith('faq', $b['id'], '{}')->assertOk();

        $this->assertSame(['c.txt'], $this->held('faq'));
    }

    // Fails without: , $shaped in return $this->refused($refusal, $shaped); (KnowledgeController::deleteDocument)
    public function test_a_document_deleted_with_a_stamp_of_another_type_is_a_422_under_stamp_and_one_not_there_is_a_404_first(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        $id = $this->idOf('a.txt');
        $before = $this->rows();

        foreach (['{"stamp":"1764753342"}', '{"stamp":1764753342.5}', '{"stamp":1764753342.0}', '{"stamp":true}', '{"stamp":[1]}', '{"stamp":{}}'] as $body) {
            $this->takeWith('faq', $id, $body)->assertStatus(422)->assertExactJson([
                'message' => 'The knowledge has problems.',
                'problems' => ['stamp' => [self::STAMP]],
            ]);
        }
        $this->takeWith('faq', 999999, '{"stamp":"x"}')->assertNotFound()->assertExactJson(self::DOCUMENT_GONE);

        $this->assertSame($before, $this->rows());
    }

    // Fails without: if (($notObject = $this->deleteBodyRefused($request)) !== null) { return $notObject; } (KnowledgeController::deleteDocument)
    public function test_a_document_deleted_with_a_json_body_that_is_not_an_object_is_a_422_and_nothing_is_deleted_or_recorded(): void
    {
        Carbon::setTestNow('2026-12-03 09:15:42');
        $this->base('faq', [['a.txt', 'one']]);
        Carbon::setTestNow('2026-12-03 09:20:00');
        $document = $this->read('faq')['base']['contents'][0];
        $this->save('faq', $document['id'], ['name' => 'a.txt', 'text' => 'second', 'stamp' => $document['stamp']])->assertOk();
        $before = $this->rows();

        foreach (['[]', '[1]', '"x"', '1', 'null', '{"stamp":'] as $body) {
            $this->takeWith('faq', $document['id'], $body)->assertStatus(422)->assertExactJson(self::NOT_OBJECT);
        }

        $this->assertSame($before, $this->rows());
        $this->assertSame([], $this->changes());
    }

    public function test_a_body_that_is_not_json_is_a_415_on_the_two_documents_routes_that_take_one_and_the_library_is_not_read(): void
    {
        $this->base('faq', [['a.txt', 'x']]);
        $id = $this->idOf('a.txt');
        $before = $this->rows();

        $queries = $this->queriesOnTheLibrary(function () use ($id) {
            $this->send('POST', '/plexus/api/knowledge/faq/documents', 'name=a', 'application/x-www-form-urlencoded')->assertStatus(415)->assertExactJson(self::NOT_JSON);
            $this->send('PUT', '/plexus/api/knowledge/faq/documents/'.$id, '{"name":"b.txt"}', 'text/plain')->assertStatus(415)->assertExactJson(self::NOT_JSON);
            $this->send('DELETE', '/plexus/api/knowledge/faq/documents/'.$id, 'whatever', 'text/plain')->assertStatus(415)->assertExactJson(self::NOT_JSON);
        });

        $this->assertSame([], $queries);
        $this->assertSame($before, $this->rows());
        $this->send('DELETE', '/plexus/api/knowledge/faq/documents/'.$id, '{}')->assertOk();
    }

    // The record of each delete

    // Fails without: SettingsAuthor::as('dashboard', $actor, ...) around each delete (KnowledgeController::destroy, deleteDocument)
    public function test_each_delete_from_the_dashboard_is_recorded_with_the_actor_and_the_dashboard(): void
    {
        Carbon::setTestNow('2026-12-06 09:15:42');
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $this->base('prices', [['p.txt', 'three']]);
        $this->app->make(Plexus::class)->actor(fn () => 'di@example.com');

        $this->take('faq', $this->idOf('a.txt'))->assertOk();
        $this->removeWith('prices', json_encode(['stamp' => self::latestOf($this->read('prices')['base'])]))->assertOk();
        $this->app->make(Plexus::class)->actor(fn () => null);
        $this->remove('faq')->assertOk();

        $this->assertSame([
            ['base' => 'faq', 'document' => 'a.txt', 'action' => 'delete_document', 'actor' => 'di@example.com', 'via' => 'dashboard', 'created_at' => '2026-12-06 09:15:42'],
            ['base' => 'prices', 'document' => null, 'action' => 'delete_base', 'actor' => 'di@example.com', 'via' => 'dashboard', 'created_at' => '2026-12-06 09:15:42'],
            ['base' => 'faq', 'document' => null, 'action' => 'delete_base', 'actor' => null, 'via' => 'dashboard', 'created_at' => '2026-12-06 09:15:42'],
        ], $this->changes());
    }

    // Fails without: $actor = Actor::of($request); asked before the base is deleted (KnowledgeController::destroy)
    public function test_a_base_is_not_deleted_when_the_resolver_throws_and_nothing_is_recorded(): void
    {
        $this->base('faq', [['a.txt', 'x']]);
        $before = $this->rows();
        $this->app->make(Plexus::class)->actor(fn () => throw new \RuntimeException('The directory of users is down.'));
        $this->app->make(ExceptionHandler::class)->reportable(fn (\Throwable $e) => false);

        $this->remove('faq')->assertStatus(500);
        $this->take('faq', $this->idOf('a.txt'))->assertStatus(500);

        $this->assertSame($before, $this->rows());
        $this->assertSame([], $this->changes());
    }

    // A base whose stored name breaks the rule

    // Fails without: the route plexus.api.knowledge-rows.name
    public function test_a_base_whose_name_breaks_the_rule_is_renamed_through_its_id_and_answers_what_it_wrote(): void
    {
        Carbon::setTestNow('2026-12-08 09:15:42');
        $row = $this->base('Pricing & FAQ', [['a.txt', 'one'], ['b.txt', 'two']]);
        $stamp = KnowledgeLibrary::stamp($row->fresh());
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        Carbon::setTestNow('2026-12-08 09:20:00');

        $response = $this->rename($row->getKey(), ['name' => 'pricing-faq', 'stamp' => $stamp])->assertOk();

        $this->assertSame(['written' => $this->headOf('pricing-faq')], $response->json());
        $this->assertSame((int) $row->getKey(), $response->json('written.id'));
        $read = $this->read('pricing-faq')['base'];
        $this->assertSame(['pricing-faq', 'ada@example.com', ['a.txt', 'b.txt']], [$read['name'], $read['author'], array_column($read['contents'], 'name')]);
        $this->assertSame([
            ['base' => 'Pricing & FAQ', 'document' => null, 'action' => 'rename_base', 'actor' => 'ada@example.com', 'via' => 'dashboard', 'created_at' => '2026-12-08 09:20:00'],
        ], $this->changes());
    }

    // Fails without: KnowledgeController::rename()
    public function test_a_rename_says_each_refusal_in_its_status_and_sentence(): void
    {
        $keeping = $this->base('prices', [['p.txt', 'x']]);
        $this->base('faq', [['f.txt', 'y']]);
        $row = $this->base('Pricing & FAQ', [['a.txt', 'one']]);
        $gone = $this->base('Gone & Away');
        $goneId = $gone->getKey();
        $gone->delete();
        $id = $row->getKey();
        $stamp = KnowledgeLibrary::stamp($row->fresh());
        $before = $this->rows();

        $this->rename($keeping->getKey(), ['name' => 'costs', 'stamp' => KnowledgeLibrary::stamp($keeping->fresh())])->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::NAME_FIXED]);
        $this->rename($id, ['name' => 'Bad Name', 'stamp' => $stamp])->assertStatus(422)->assertJsonPath('problems', ['name' => [self::NAME_RULE]])->assertJsonPath('message', 'The knowledge has problems.');
        $this->rename($id, ['name' => 'faq', 'stamp' => $stamp])->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::BASE_TAKEN]);
        $this->rename($id, ['name' => 'pricing-faq', 'stamp' => 1])->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::STALE_BASE]);
        $this->rename($id, ['name' => 'pricing-faq'])->assertStatus(422)->assertJsonPath('problems', ['stamp' => [self::STAMP]]);
        $this->rename($id, ['name' => 'pricing-faq', 'stamp' => 'x'])->assertStatus(422)->assertJsonPath('problems', ['stamp' => [self::STAMP]]);
        $this->rename($id, ['stamp' => $stamp])->assertStatus(422)->assertJsonPath('problems', ['name' => [self::NAME_RULE]]);
        $this->rename($goneId, ['name' => 'pricing-faq', 'stamp' => $stamp])->assertNotFound()->assertExactJson(self::BASE_GONE);
        foreach (['abc', '0', '01'] as $address) {
            $this->rename($address, ['name' => 'pricing-faq', 'stamp' => $stamp])->assertNotFound()->assertExactJson(self::NOT_FOUND);
        }
        $this->send('PUT', '/plexus/api/knowledge-rows/'.$id.'/name', '{"name":"pricing-faq","stamp":1}', 'text/plain')->assertStatus(415)->assertExactJson(self::NOT_JSON);
        $half = ['message' => 'The body is not valid JSON: a text in it holds half of a character.'];
        $this->send('PUT', '/plexus/api/knowledge-rows/'.$id.'/name', '{"name":"a\ud800","stamp":1}')->assertStatus(422)->assertExactJson($half);
        $this->send('PUT', '/plexus/api/knowledge-rows/abc/name', '{"name":"a\ud800","stamp":1}')->assertNotFound()->assertExactJson(self::NOT_FOUND);

        $this->assertSame($before, $this->rows());
        $this->assertSame([], $this->changes());
    }

    // Fails without: the route plexus.api.knowledge-rows.destroy
    public function test_a_base_whose_name_breaks_the_rule_is_deleted_through_its_id_with_no_body_or_its_latest_stamp(): void
    {
        Carbon::setTestNow('2026-12-08 09:15:42');
        $keeping = $this->base('faq', [['f.txt', 'y']]);
        $withStamp = $this->base('Pricing & FAQ', [['a.txt', 'one'], ['b.txt', 'two']]);
        $withNone = $this->base('Opening Hours', [['h.txt', 'nine']]);
        $stale = $this->base('UPPER', [['u.txt', 'z']]);
        $this->app->make(Plexus::class)->actor(fn () => 'di@example.com');
        $latest = fn (KnowledgeBase $row) => max(array_map(KnowledgeLibrary::stamp(...), [$row->fresh(), ...$row->documents()->get()->all()]));
        $read = $latest($withStamp);
        $before = $this->rows();

        // Fixed is said before stale.
        $this->removeById($keeping->getKey(), '{"stamp":'.($latest($keeping) - 1).'}')->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::NAME_FIXED]);
        $this->removeById($stale->getKey(), '{"stamp":'.($latest($stale) - 1).'}')->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::STALE_BASE_DELETE]);
        $this->removeById($withStamp->getKey(), '[]')->assertStatus(422)->assertExactJson(self::NOT_OBJECT);
        $this->removeById($withStamp->getKey(), '{"stamp":"x"}')->assertStatus(422)->assertJsonPath('problems', ['stamp' => [self::STAMP]]);
        $this->removeById('abc')->assertNotFound()->assertExactJson(self::NOT_FOUND);
        $this->removeById('01')->assertNotFound()->assertExactJson(self::NOT_FOUND);
        $this->removeById(999999)->assertNotFound()->assertExactJson(self::BASE_GONE);
        $this->send('DELETE', '/plexus/api/knowledge-rows/'.$withStamp->getKey(), '{"stamp":1}', 'text/plain')->assertStatus(415)->assertExactJson(self::NOT_JSON);
        $this->assertSame($before, $this->rows());
        $this->assertSame([], $this->changes());

        $this->removeById($withStamp->getKey(), '{"stamp":'.$read.'}')->assertOk()->assertExactJson(['deleted' => true]);
        $this->removeById($withNone->getKey())->assertOk()->assertExactJson(['deleted' => true]);

        $this->assertSame(['faq', 'UPPER'], KnowledgeBase::query()->orderBy('id')->pluck('name')->all());
        $this->assertSame(['f.txt', 'u.txt'], KnowledgeDocument::query()->orderBy('id')->pluck('name')->all());
        $this->assertSame([
            ['base' => 'Pricing & FAQ', 'document' => null, 'action' => 'delete_base', 'actor' => 'di@example.com', 'via' => 'dashboard', 'created_at' => '2026-12-08 09:15:42'],
            ['base' => 'Opening Hours', 'document' => null, 'action' => 'delete_base', 'actor' => 'di@example.com', 'via' => 'dashboard', 'created_at' => '2026-12-08 09:15:42'],
        ], $this->changes());
    }

    // The library and nothing else

    /** @return list<string> every statement that writes, and is not a read of a table, as the connection ran it */
    private function writesMade(callable $run): array
    {
        $seen = [];
        $watching = true;
        DB::listen(function ($query) use (&$seen, &$watching) {
            if ($watching && preg_match('/\A\s*(insert|update|delete|replace|drop|alter|create|truncate)\b/i', $query->sql) === 1) {
                $seen[] = $query->sql;
            }
        });
        try {
            $run();
        } finally {
            $watching = false;
        }

        return $seen;
    }

    public function test_each_of_the_nine_writes_and_each_refusal_changes_the_librarys_tables_and_no_other(): void
    {
        $this->app->register(DemoServiceProvider::class);
        $this->seed(DemoSeeder::class);
        $others = $this->others();
        $read = $this->read('harbour-office')['base'];
        $this->assertNotEmpty($read['versions'], 'the demo has versions that hold the base');

        $writes = $this->writesMade(function () use ($others) {
            // Each write that is made: the other tables are as they were after it.
            $this->create(['name' => 'e2e-made', 'description' => 'A base of this test.'])->assertCreated();
            $this->assertSame($others, $this->others());
            $stamp = $this->read('harbour-office')['base']['stamp'];
            $this->describe('harbour-office', ['description' => 'Changed.', 'stamp' => $stamp])->assertOk();
            $this->assertSame($others, $this->others());
            $added = $this->add('harbour-office', ['documents' => [['name' => 'Tides.md', 'text' => 'High at noon.']]])->assertCreated();
            $this->assertSame($others, $this->others());
            $contents = $this->read('harbour-office')['base']['contents'];
            $ids = array_column($contents, 'id');
            $last = end($ids);
            $this->assertSame($last, $added->json('documents.0.id'));
            $this->save('harbour-office', $last, ['name' => 'Tides.md', 'text' => 'High at one.', 'stamp' => $added->json('documents.0.stamp')])->assertOk();
            $this->assertSame($others, $this->others());
            $this->reorder('harbour-office', ['order' => array_reverse($ids), 'stamp' => $this->read('harbour-office')['base']['stamp']])->assertOk();
            $this->assertSame($others, $this->others());
            $this->take('harbour-office', $last)->assertOk();
            $this->assertSame($others, $this->others());
            $this->remove('e2e-made')->assertOk();
            $this->assertSame($others, $this->others());
            // Rows a host's code made under names the rule refuses: one is renamed through its id and then deleted by its new name,
            // another is deleted through its id.
            $broken = KnowledgeBase::create(['name' => 'Pricing & FAQ']);
            $stale = KnowledgeBase::create(['name' => 'Old & Gone']);
            $this->rename($broken->getKey(), ['name' => 'pricing-faq', 'stamp' => KnowledgeLibrary::stamp($broken->fresh())])->assertOk();
            $this->assertSame($others, $this->others());
            $this->remove('pricing-faq')->assertOk();
            $this->assertSame($others, $this->others());
            $this->removeById($stale->getKey())->assertOk();
            $this->assertSame($others, $this->others());
            // The deletes and the rename, and only they, are recorded.
            $this->assertSame([
                ['harbour-office', 'Tides.md', 'delete_document'], ['e2e-made', null, 'delete_base'],
                ['Pricing & FAQ', null, 'rename_base'], ['pricing-faq', null, 'delete_base'], ['Old & Gone', null, 'delete_base'],
            ], array_map(
                fn (array $change) => [$change['base'], $change['document'], $change['action']],
                $this->changes(),
            ));
            $changes = $this->changes();

            // Each refusal, one by one: the library's tables and the others are as they were after it, and the refusal that wrote
            // is named by its label. The id that is no document's is the greatest there is, and one more.
            $documents = $this->read('harbour-office')['base']['contents'];
            $first = $documents[0];
            $second = $documents[1];
            $elsewhere = collect($this->getJson('/plexus/api/knowledge')->json('bases'))->pluck('name')->first(fn (string $name) => $name !== 'harbour-office');
            $missing = (int) KnowledgeDocument::query()->max('id') + 1;
            $stamp = $this->read('harbour-office')['base']['stamp'];
            $kept = (int) KnowledgeBase::where('name', 'harbour-office')->value('id');
            $goneRow = (int) KnowledgeBase::query()->max('id') + 1000;
            $refusals = [
                'a name taken' => fn () => $this->create(['name' => 'harbour-office'])->assertStatus(409),
                'a name that breaks the rule' => fn () => $this->create(['name' => 'Bad Name'])->assertStatus(422),
                'a stale description' => fn () => $this->describe('harbour-office', ['description' => 'Late.', 'stamp' => 1])->assertStatus(409),
                'a description of a base that is not there' => fn () => $this->describe('nothing-here', ['description' => 'x', 'stamp' => 1])->assertNotFound(),
                'a name given twice in one list' => fn () => $this->add('harbour-office', ['documents' => [['name' => 'Tides.md', 'text' => 'a'], ['name' => 'Tides.md', 'text' => 'b']]])->assertStatus(422),
                'a list of no document' => fn () => $this->add('harbour-office', ['documents' => []])->assertStatus(422),
                'a save of a document that is not there' => fn () => $this->save('harbour-office', $missing, ['name' => 'x', 'text' => 'y', 'stamp' => 1])->assertNotFound(),
                'a stale save of a document' => fn () => $this->save('harbour-office', $first['id'], ['name' => $first['name'], 'text' => 'Late.', 'stamp' => 1])->assertStatus(409),
                'a document under another base\'s address' => fn () => $this->save($elsewhere, $first['id'], ['name' => $first['name'], 'text' => 'Late.', 'stamp' => $first['stamp']])->assertNotFound(),
                'a document both unsound and taken' => fn () => $this->save('harbour-office', $first['id'], ['name' => $second['name'], 'text' => '', 'stamp' => $first['stamp']])->assertStatus(422),
                'a stale order' => fn () => $this->reorder('harbour-office', ['order' => [1], 'stamp' => 1])->assertStatus(409),
                'a delete of a document that is not there' => fn () => $this->take('harbour-office', $missing)->assertNotFound(),
                'a delete of a base that is not there' => fn () => $this->remove('nothing-here')->assertNotFound(),
                'a stale delete of a document' => fn () => $this->takeWith('harbour-office', $first['id'], '{"stamp":1}')->assertStatus(409),
                'a stale delete of a base' => fn () => $this->removeWith('harbour-office', '{"stamp":1}')->assertStatus(409),
                'a body that is not JSON' => fn () => $this->send('POST', '/plexus/api/knowledge', 'x', 'text/plain')->assertStatus(415),
                'a rename of a base whose name keeps the rule' => fn () => $this->rename($kept, ['name' => 'costs', 'stamp' => 1])->assertStatus(409),
                'a delete by id of a base whose name keeps the rule' => fn () => $this->removeById($kept)->assertStatus(409),
                'a rename of a row that is not there' => fn () => $this->rename($goneRow, ['name' => 'costs', 'stamp' => 1])->assertNotFound(),
                'a delete by id of a row that is not there' => fn () => $this->removeById($goneRow)->assertNotFound(),
            ];
            foreach ($refusals as $label => $refusal) {
                $rows = $this->rows();
                $refusal();
                $this->assertSame($rows, $this->rows(), $label);
                $this->assertSame($others, $this->others(), $label);
                $this->assertSame($changes, $this->changes(), $label);
            }
            $this->assertSame($stamp, $this->read('harbour-office')['base']['stamp']);
        });

        $library = ['plexus_knowledge_bases', 'plexus_knowledge_documents', 'plexus_knowledge_changes'];
        $this->assertNotEmpty($writes);
        foreach ($writes as $sql) {
            preg_match_all('/plexus_\w+/', $sql, $named);
            $this->assertNotEmpty($named[0], $sql);
            $this->assertSame([], array_diff($named[0], $library), $sql);
        }
    }

    // Who may write

    /** @return list<array{0: string, 1: string, 2: string}> the nine writes, as a method, an address and a body, against a base that is there and ids that may not be */
    private function nineWrites(string $base = 'faq'): array
    {
        return [
            ['POST', '/plexus/api/knowledge', '{"name":"made","description":"x"}'],
            ['PUT', '/plexus/api/knowledge/'.$base, '{"description":"x","stamp":1}'],
            ['DELETE', '/plexus/api/knowledge/'.$base, ''],
            ['POST', '/plexus/api/knowledge/'.$base.'/documents', '{"documents":[{"name":"a.txt","text":"x"}]}'],
            ['PUT', '/plexus/api/knowledge/'.$base.'/documents/1', '{"name":"a.txt","text":"x","stamp":1}'],
            ['DELETE', '/plexus/api/knowledge/'.$base.'/documents/1', ''],
            ['PUT', '/plexus/api/knowledge/'.$base.'/order', '{"order":[1],"stamp":1}'],
            ['PUT', '/plexus/api/knowledge-rows/1/name', '{"name":"x","stamp":1}'],
            ['DELETE', '/plexus/api/knowledge-rows/1', ''],
        ];
    }

    public function test_one_who_may_only_view_is_refused_all_nine_for_a_name_that_exists_and_one_that_does_not_and_the_library_is_not_read(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);
        $before = $this->rows();

        foreach (['faq', 'nothing-here', 'Not_A_Name'] as $name) {
            foreach ($this->nineWrites($name) as [$method, $uri, $body]) {
                $queries = $this->queriesOnTheLibrary(fn () => $this->send($method, $uri, $body)->assertForbidden());
                $this->assertSame([], $queries, "{$method} {$uri}");
            }
        }

        $this->assertSame($before, $this->rows());
    }

    public function test_a_guest_under_a_gate_that_needs_a_user_is_refused_with_a_403_and_never_an_error(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (Authenticatable $user) => true);
        $before = $this->rows();

        foreach ($this->nineWrites() as [$method, $uri, $body]) {
            $this->send($method, $uri, $body)->assertForbidden();
        }

        $this->assertSame($before, $this->rows());
    }

    public function test_a_write_without_the_token_is_a_419_whoever_sends_it_and_nothing_is_written(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        // Laravel skips the CSRF check only in the testing environment.
        $this->app['env'] = 'production';
        $before = $this->rows();

        foreach ($this->nineWrites() as [$method, $uri, $body]) {
            $queries = $this->queriesOnTheLibrary(fn () => $this->send($method, $uri, $body)->assertStatus(419));
            $this->assertSame([], $queries, "{$method} {$uri}");
        }
        Gate::define('editPlexus', fn (?Authenticatable $user) => false);
        foreach ($this->nineWrites() as [$method, $uri, $body]) {
            $this->send($method, $uri, $body)->assertStatus(419);
        }

        $this->assertSame($before, $this->rows());
    }

    // Without the migration

    public function test_without_the_migration_each_of_the_nine_is_a_409_with_its_sentence_and_nothing_is_reported(): void
    {
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e;

            return false;
        });

        $this->withoutKnowledgeMigration(function () {
            foreach ($this->nineWrites() as [$method, $uri, $body]) {
                $this->send($method, $uri, $body)->assertStatus(409)->assertExactJson(['message' => KnowledgeLibrary::NO_TABLES]);
            }
            // The two reads still answer, with what a page needs to write.
            $this->getJson('/plexus/api/knowledge')->assertOk()->assertExactJson(['bases' => [], 'can' => ['edit' => true], 'actor' => null]);
            $this->getJson('/plexus/api/knowledge/faq')->assertNotFound()->assertExactJson(self::NOT_FOUND);
        });

        $this->assertSame([], $reported);
    }
}
