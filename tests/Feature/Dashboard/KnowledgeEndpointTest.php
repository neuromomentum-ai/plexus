<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\WatchesTheLibrary;
use NeuroMomentum\Plexus\Tests\Support\WithoutCopiesMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\Support\WithoutKnowledgeMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\VersionCopies;

class KnowledgeEndpointTest extends TestCase
{
    use RefreshDatabase;
    use WatchesTheLibrary;
    use WithoutCopiesMigration;
    use WithoutForeignKeys;
    use WithoutKnowledgeMigration;

    private const NONE = ['versions' => 0, 'flows' => 0, 'flow' => null, 'behind' => 0];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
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

    /** @return array{driver: string, library: true, documents: list<array{name: string, text: string}>} */
    private function copy(array $documents): array
    {
        return ['driver' => 'in_context', 'library' => true, 'documents' => array_map(fn (array $d) => ['name' => $d[0], 'text' => $d[1]], $documents)];
    }

    /** The fixture imported as a flow of this slug and name, its version holding this stored knowledge as given. */
    private function version(mixed $knowledge, string $slug = 'decide', string $name = 'Decide, then act', ?string $state = null): Version
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
        $file['flow'] = ['slug' => $slug, 'name' => $name];
        // Other instructions make another content, so the import drafts the flow's next version.
        $file['version']['graph']['nodes'][1]['config']['instructions'] .= ' ('.(Version::query()->count() + 1).')';
        $version = $this->app->make(Plexus::class)->import($file);
        $values = ['knowledge' => $knowledge === null || is_string($knowledge) ? $knowledge : json_encode($knowledge)];
        if ($state !== null) {
            $values['state'] = $state;
        }
        DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $version->getKey())->update($values);
        // The write is by query, so the version's rows are written again.
        VersionCopies::rebuild();

        return $version->fresh();
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int} reads of the rows of the library's tables, of plexus_versions, of
     *                                               plexus_flows and of plexus_version_copies (a join is not a read `from` the table it joins)
     */
    private function counted(callable $request): array
    {
        $connection = DB::connection(config('plexus.connection'));
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $request();
        $queries = array_column($connection->getQueryLog(), 'query');
        $connection->disableQueryLog();
        $count = fn (string $table) => count(array_filter($queries, fn (string $sql) => preg_match('/\bfrom\s+[`"]?'.$table.'\b/i', $sql) === 1));

        return [$count('plexus_knowledge_bases') + $count('plexus_knowledge_documents'), $count('plexus_versions'), $count('plexus_flows'), $count('plexus_version_copies')];
    }

    /** @return list<string> every query that selects a document's text, with its bindings */
    private function textReads(callable $request): array
    {
        $reads = [];
        $watching = true;
        DB::listen(function ($query) use (&$reads, &$watching) {
            if ($watching && preg_match('/\bfrom\s+[`"]?plexus_knowledge_documents\b/i', $query->sql) === 1 && preg_match('/[`"]text[`"]/i', explode(' from ', $query->sql)[0]) === 1) {
                $reads[] = $query->sql.' '.json_encode($query->bindings);
            }
        });
        try {
            $request();
        } finally {
            $watching = false;
        }

        return $reads;
    }

    // The list.

    public function test_the_list_answers_every_base_by_name_with_its_keys_and_no_text(): void
    {
        Carbon::setTestNow('2026-12-03 11:05:00');
        $this->base('prices', [['b.txt', 'A secret price list.'], ['a.txt', 'Another secret.']], ['description' => 'What it costs.', 'author' => 'ada@example.com']);
        $this->base('faq', [['c.txt', 'Hours.']]);
        $this->base('empty');
        $id = KnowledgeBase::query()->pluck('id', 'name');
        // Every row was saved in the one second, so each base's own stamp is that and so is its latest.
        $stamp = KnowledgeBase::query()->get()->mapWithKeys(fn (KnowledgeBase $row) => [$row->name => $row->updated_at->getTimestamp()]);

        $response = $this->getJson('/plexus/api/knowledge')->assertOk();

        $this->assertSame(['bases', 'can', 'actor'], array_keys($response->json()));
        $this->assertSame([
            ['id' => $id['empty'], 'name' => 'empty', 'description' => null, 'documents' => 0, 'bytes' => 0, 'author' => null, 'saved_at' => '2026-12-03T11:05:00+00:00', 'openable' => true, 'held' => self::NONE, 'stamp' => $stamp['empty'], 'latest' => $stamp['empty']],
            ['id' => $id['faq'], 'name' => 'faq', 'description' => null, 'documents' => 1, 'bytes' => 6, 'author' => null, 'saved_at' => '2026-12-03T11:05:00+00:00', 'openable' => true, 'held' => self::NONE, 'stamp' => $stamp['faq'], 'latest' => $stamp['faq']],
            ['id' => $id['prices'], 'name' => 'prices', 'description' => 'What it costs.', 'documents' => 2, 'bytes' => 35, 'author' => 'ada@example.com', 'saved_at' => '2026-12-03T11:05:00+00:00', 'openable' => true, 'held' => self::NONE, 'stamp' => $stamp['prices'], 'latest' => $stamp['prices']],
        ], $response->json('bases'));
        foreach (['secret', 'Hours.', 'b.txt'] as $word) {
            $this->assertStringNotContainsString($word, $response->getContent());
        }
    }

    public function test_an_empty_library_is_no_base_and_reads_no_version(): void
    {
        $this->version(['faq' => $this->copy([['a.txt', 'x']])]);

        [$library, $versions, , $copies] = $this->counted(fn () => $this->getJson('/plexus/api/knowledge')->assertOk()->assertExactJson(['bases' => [], 'can' => ['edit' => false], 'actor' => null]));

        $this->assertSame([2, 0, 0], [$library, $versions, $copies]);
    }

    public function test_a_row_written_by_hand_under_a_name_that_breaks_the_rule_is_listed_and_not_openable(): void
    {
        $this->base('Not_A_Name', [['a.txt', 'x']]);
        $this->base('faq', [['a.txt', 'x']]);

        $this->getJson('/plexus/api/knowledge')->assertOk()
            ->assertJsonPath('bases.0.name', 'Not_A_Name')
            ->assertJsonPath('bases.0.openable', false)
            ->assertJsonPath('bases.1.name', 'faq')
            ->assertJsonPath('bases.1.openable', true);
        $this->getJson('/plexus/api/knowledge/Not_A_Name')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    // What a version holds.

    public function test_held_counts_the_versions_that_hold_a_copy_the_flows_they_are_of_and_those_behind_the_library(): void
    {
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $same = [['a.txt', 'one'], ['b.txt', 'two']];
        $this->version(['faq' => $this->copy($same)]);
        $this->version(['faq' => $this->copy([['a.txt', 'older'], ['b.txt', 'two']])]);

        // One flow: its name is said.
        $this->getJson('/plexus/api/knowledge')->assertOk()
            ->assertJsonPath('bases.0.held', ['versions' => 2, 'flows' => 1, 'flow' => 'Decide, then act', 'behind' => 1]);

        // Behind by another order, by a document more, and a version that is the same, of another flow.
        $this->version(['faq' => $this->copy([['b.txt', 'two'], ['a.txt', 'one']])], 'other', 'Another flow');
        $this->version(['faq' => $this->copy([...$same, ['c.txt', 'three']])], 'other', 'Another flow');
        $this->version(['faq' => $this->copy($same)], 'other', 'Another flow');

        $this->getJson('/plexus/api/knowledge')->assertOk()
            ->assertJsonPath('bases.0.held', ['versions' => 5, 'flows' => 2, 'flow' => null, 'behind' => 3]);
    }

    public function test_a_holder_of_a_base_that_has_no_document_now_is_counted_and_is_not_behind(): void
    {
        $this->base('faq');
        $this->version(['faq' => $this->copy([['a.txt', 'one']])]);

        $this->getJson('/plexus/api/knowledge')->assertOk()
            ->assertJsonPath('bases.0.held', ['versions' => 1, 'flows' => 1, 'flow' => 'Decide, then act', 'behind' => 0]);
    }

    public function test_what_is_stored_of_an_odd_shape_is_counted_as_the_version_reads_it_or_passed_over(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        $this->base('site', [['a.txt', 'Hours.']]);
        // Hand-written under a name of digits, which is an integer key in PHP.
        $this->base('12', [['a.txt', 'x']]);
        $good = $this->copy([['a.txt', 'one']]);

        // Knowledge that is not a map of bases.
        $this->version('"a string"', 'a', 'A');
        $this->version([['library' => true, 'documents' => []]], 'b', 'B');
        $this->version('[]', 'd', 'D');
        // A base that is not a copy of the library's.
        $this->version(['faq' => 'x'], 'e', 'E');
        $this->version(['faq' => [...$good, 'library' => 1]], 'f', 'F');
        $this->version(['faq' => [...$good, 'source' => 'demo_documents']], 'g', 'G');
        // A live host's shape: a source and no key, while the library holds a base of the name.
        $this->version(['site' => ['driver' => 'in_context', 'source' => 'site_source', 'documents' => [['name' => 'a.txt', 'text' => 'Old.']]]], 'h', 'H');
        // What does count: an empty source is none, and documents that are no list are a copy that is behind.
        $this->version(['faq' => [...$good, 'source' => '']], 'i', 'I');
        $this->version(['faq' => ['library' => true, 'documents' => 'a string']], 'j', 'J');
        $this->version(['12' => $this->copy([['a.txt', 'x']])], 'k', 'K');

        $held = collect($this->getJson('/plexus/api/knowledge')->assertOk()->json('bases'))->pluck('held', 'name')->all();

        $this->assertSame(['versions' => 2, 'flows' => 2, 'flow' => null, 'behind' => 1], $held['faq']);
        $this->assertSame(self::NONE, $held['site']);
        $this->assertSame(['versions' => 1, 'flows' => 1, 'flow' => 'K', 'behind' => 0], $held['12']);
    }

    public function test_names_that_differ_only_by_case_or_a_trailing_blank_are_held_apart(): void
    {
        // Fails without: cast(name as binary) in the grouped join (on MySQL and MariaDB, where the collation joins
        // `FAQ` and `faq ` to `faq`); the PHP re-filter then keeps the rows of exactly the name.
        // A pin, on SQLite and PostgreSQL: their comparison is by bytes, so grouping lower(name) is what would break it.
        $driver = DB::connection(config('plexus.connection'))->getDriverName();
        $this->base('faq', [['a.txt', 'one']]);
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            // utf8mb4_unicode_ci: the unique name refuses a name that equals another by case or by a trailing blank, so
            // the library lists `faq` alone; a version's JSON keys are compared by nobody's collation, so versions hold all three.
            foreach (['FAQ', 'faq '] as $name) {
                try {
                    $this->base($name, [['a.txt', 'one']]);
                    $this->fail("The row of {$name} was not refused: the collation is not what this test says.");
                } catch (QueryException) {
                    $this->addToAssertionCount(1);
                }
            }
            $listed = ['faq'];
        } else {
            $this->base('FAQ', [['a.txt', 'one']]);
            $this->base('faq ', [['a.txt', 'one']]);
            $listed = ['FAQ', 'faq', 'faq '];
        }
        // Each name is held by two versions: one with the library's text and one with another.
        $same = $this->copy([['a.txt', 'one']]);
        $older = $this->copy([['a.txt', 'older']]);
        $first = $this->version(['faq' => $same, 'FAQ' => $same, 'faq ' => $same]);
        $second = $this->version(['faq' => $older, 'FAQ' => $older, 'faq ' => $older]);

        $bases = $this->getJson('/plexus/api/knowledge')->assertOk()->json('bases');

        $this->assertEqualsCanonicalizing($listed, array_column($bases, 'name'));
        foreach ($bases as $base) {
            $this->assertSame(['versions' => 2, 'flows' => 1, 'flow' => 'Decide, then act', 'behind' => 1], $base['held'], $base['name']);
        }
        $this->getJson('/plexus/api/knowledge/faq')->assertOk()
            ->assertJsonPath('base.held', ['versions' => 2, 'flows' => 1, 'flow' => 'Decide, then act', 'behind' => 1])
            ->assertJsonPath('base.versions.0.id', $second->getKey())
            ->assertJsonPath('base.versions.1.id', $first->getKey())
            ->assertJsonCount(2, 'base.versions');
    }

    public function test_before_the_copies_migration_no_version_holds_and_the_page_answers(): void
    {
        // Fails without: the here() check before the join
        $this->base('faq', [['a.txt', 'one']]);
        $this->version(['faq' => $this->copy([['a.txt', 'older']])]);

        $this->withoutCopiesMigration(function () {
            $counted = $this->counted(function () use (&$list, &$one) {
                $list = $this->getJson('/plexus/api/knowledge');
                $one = $this->getJson('/plexus/api/knowledge/faq');
            });

            $list->assertOk()->assertJsonPath('bases.0.held', self::NONE);
            $one->assertOk()->assertJsonPath('base.versions', [])->assertJsonPath('base.held', self::NONE);
            // No read of the versions, the flows or the copies.
            $this->assertSame([0, 0, 0], array_slice($counted, 1));
        });
    }

    public function test_a_version_written_by_query_after_the_rows_is_counted_once_plexus_copies_has_run(): void
    {
        // A pin: the pages read the table, not the versions (tried on SQLite by weighing each copy by the version's stored JSON in KnowledgeResource::holders() in place of the table's digest: red at the first assertion, behind 1 where 0 is said).
        $this->base('faq', [['a.txt', 'one']]);
        $version = $this->version(['faq' => $this->copy([['a.txt', 'one']])]);
        DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $version->getKey())
            ->update(['knowledge' => json_encode(['faq' => $this->copy([['a.txt', 'older']])])]);

        $this->getJson('/plexus/api/knowledge')->assertOk()->assertJsonPath('bases.0.held.behind', 0);

        $this->artisan('plexus:copies')->assertExitCode(0);

        $this->getJson('/plexus/api/knowledge')->assertOk()->assertJsonPath('bases.0.held.behind', 1);
    }

    public function test_a_holder_whose_flow_is_not_found_is_passed_over(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        $kept = $this->version(['faq' => $this->copy([['a.txt', 'one']])]);
        $orphan = $this->version(['faq' => $this->copy([['a.txt', 'older']])], 'other', 'Another flow');
        // A flow's row gone from under its version: only a database not checking its foreign keys can hold such a row.
        $this->withoutForeignKeys(fn () => DB::connection(config('plexus.connection'))->table('plexus_versions')->where('id', $orphan->getKey())->update(['flow_id' => 999999]));

        $this->getJson('/plexus/api/knowledge')->assertOk()
            ->assertJsonPath('bases.0.held', ['versions' => 1, 'flows' => 1, 'flow' => 'Decide, then act', 'behind' => 0]);
        $this->getJson('/plexus/api/knowledge/faq')->assertOk()
            ->assertJsonPath('base.versions', [
                ['id' => $kept->getKey(), 'number' => 1, 'hash' => $kept->refresh()->hash, 'state' => 'draft', 'flow' => ['slug' => 'decide', 'name' => 'Decide, then act'], 'library' => 'same'],
            ]);
    }

    // What a reading costs.

    public function test_thirty_versions_of_three_flows_are_read_in_one_join_and_the_texts_of_a_held_base_once(): void
    {
        // Fails without: the join in KnowledgeResource::holders()
        $faq = $this->base('faq', [['a.txt', 'Secret one.']]);
        $this->base('unheld', [['a.txt', 'Never read.']]);
        foreach (range(1, 30) as $i) {
            $this->version(['faq' => $this->copy([['a.txt', $i % 3 === 0 ? 'Older.' : 'Secret one.']])], 'flow-'.($i % 3), 'Flow '.($i % 3));
        }

        $listed = null;
        $reads = $this->textReads(function () use (&$listed) {
            [$library, $versions, $flows, $copies] = $this->counted(function () use (&$listed) {
                $listed = $this->getJson('/plexus/api/knowledge')->assertOk()->json('bases');
            });
            // The copies once, joined to the versions and the flows; the library's rows: the bases, the totals, and the held base's rows.
            $this->assertSame([0, 0], [$versions, $flows]);
            $this->assertSame(1, $copies);
            $this->assertSame(4, $library);
        });

        $this->assertCount(1, $reads);
        $this->assertStringEndsWith('['.$faq->getKey().']', $reads[0]);
        $this->assertSame(['versions' => 30, 'flows' => 3, 'flow' => null, 'behind' => 10], $listed[0]['held']);
        $this->assertSame(self::NONE, $listed[1]['held']);
    }

    public function test_a_library_none_of_whose_bases_is_held_reads_no_text(): void
    {
        $this->base('faq', [['a.txt', 'Never read.']]);
        $this->version(['other' => $this->copy([['a.txt', 'x']])]);
        $this->version('{}', 'second', 'Second');

        $this->assertSame([], $this->textReads(fn () => $this->getJson('/plexus/api/knowledge')->assertOk()));
    }

    // One base.

    public function test_one_base_is_answered_with_its_documents_in_order_and_the_versions_that_hold_it(): void
    {
        Carbon::setTestNow('2026-12-03 11:05:00');
        $this->base('faq', [
            2 => ['third.md', '<b>markup</b>'],
            0 => ['first.md', "one\ntwo"],
            1 => ['second.md', 'Current text.'],
        ], ['description' => 'Questions.', 'author' => 'ada@example.com']);
        $current = [['first.md', "one\ntwo"], ['second.md', 'Current text.'], ['third.md', '<b>markup</b>']];
        $same = $this->version(['faq' => $this->copy($current)], 'harbour', 'Harbour assistant', 'active');
        $behind = $this->version(['faq' => $this->copy([['first.md', 'An older text.']])], 'harbour', 'Harbour assistant', 'retired');
        $other = $this->version(['faq' => $this->copy($current)], 'alpha', 'Alpha');

        $response = $this->getJson('/plexus/api/knowledge/faq')->assertOk();

        $this->assertSame(['base', 'can', 'actor'], array_keys($response->json()));
        $base = $response->json('base');
        $this->assertSame(['id', 'name', 'description', 'documents', 'bytes', 'author', 'saved_at', 'openable', 'held', 'stamp', 'latest', 'contents', 'versions'], array_keys($base));
        $this->assertSame(['faq', 'Questions.', 3, 33, 'ada@example.com', '2026-12-03T11:05:00+00:00', true], [$base['name'], $base['description'], $base['documents'], $base['bytes'], $base['author'], $base['saved_at'], $base['openable']]);
        $this->assertSame(['versions' => 3, 'flows' => 2, 'flow' => null, 'behind' => 1], $base['held']);
        $this->assertSame(['first.md', 'second.md', 'third.md'], array_column($base['contents'], 'name'));
        $this->assertSame(["one\ntwo", 'Current text.', '<b>markup</b>'], array_column($base['contents'], 'text'));
        $this->assertSame([7, 13, 13], array_column($base['contents'], 'bytes'));
        foreach ($base['contents'] as $document) {
            $this->assertSame(['id', 'name', 'bytes', 'text', 'stamp'], array_keys($document));
        }
        // By the flow's name, then the newest first.
        $this->assertSame([
            ['id' => $other->getKey(), 'number' => 1, 'hash' => $other->refresh()->hash, 'state' => 'draft', 'flow' => ['slug' => 'alpha', 'name' => 'Alpha'], 'library' => 'same'],
            ['id' => $behind->getKey(), 'number' => 2, 'hash' => $behind->refresh()->hash, 'state' => 'retired', 'flow' => ['slug' => 'harbour', 'name' => 'Harbour assistant'], 'library' => 'behind'],
            ['id' => $same->getKey(), 'number' => 1, 'hash' => $same->refresh()->hash, 'state' => 'active', 'flow' => ['slug' => 'harbour', 'name' => 'Harbour assistant'], 'library' => 'same'],
        ], $this->orderedLike($base['versions'], [$other, $behind, $same]));
        // A version's older text is nowhere in the answer.
        $this->assertStringNotContainsString('An older text.', $response->getContent());
    }

    /** The versions as answered, checked to be in the order given by their ids. */
    private function orderedLike(array $answered, array $expected): array
    {
        $this->assertSame(array_map(fn (Version $v) => $v->getKey(), $expected), array_column($answered, 'id'));

        return $answered;
    }

    public function test_a_base_no_version_holds_has_no_versions_and_an_empty_base_has_no_contents(): void
    {
        $this->base('faq', [['a.txt', 'x']]);
        $this->base('empty');

        $this->getJson('/plexus/api/knowledge/faq')->assertOk()->assertJsonPath('base.versions', [])->assertJsonPath('base.held', self::NONE);
        $this->getJson('/plexus/api/knowledge/empty')->assertOk()
            ->assertJsonPath('base.contents', [])->assertJsonPath('base.versions', [])
            ->assertJsonPath('base.documents', 0)->assertJsonPath('base.description', null);
    }

    public function test_a_holder_of_a_base_with_no_document_now_is_gone(): void
    {
        $this->base('empty');
        $held = $this->version(['empty' => $this->copy([['a.txt', 'x']])]);

        $this->getJson('/plexus/api/knowledge/empty')->assertOk()
            ->assertJsonPath('base.versions.0.id', $held->getKey())
            ->assertJsonPath('base.versions.0.library', 'gone')
            ->assertJsonPath('base.held.behind', 0);
    }

    public function test_the_texts_of_a_base_are_read_once_in_a_request_and_of_no_other_base(): void
    {
        $faq = $this->base('faq', [['a.txt', 'one']]);
        $this->base('other', [['a.txt', 'two']]);
        $this->version(['faq' => $this->copy([['a.txt', 'one']]), 'other' => $this->copy([['a.txt', 'older']])]);

        $reads = $this->textReads(fn () => $this->getJson('/plexus/api/knowledge/faq')->assertOk());

        $this->assertCount(1, $reads);
        $this->assertStringEndsWith('['.$faq->getKey().']', $reads[0]);
    }

    public function test_a_base_that_the_library_does_not_have_is_not_found_with_a_message(): void
    {
        $this->base('faq', [['a.txt', 'x']]);

        $this->getJson('/plexus/api/knowledge/nothing-here')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->getJson('/plexus/api/knowledge/FAQ')->assertNotFound();
    }

    public function test_a_name_that_breaks_the_rule_is_not_found_before_the_library_is_read(): void
    {
        $this->base('faq', [['a.txt', 'x']]);

        foreach (['Not_A_Name', '12', str_repeat('a', 65), 'a--b', '.', '-a'] as $name) {
            $queries = $this->queriesOnTheLibrary(fn () => $this->getJson('/plexus/api/knowledge/'.$name)->assertNotFound()->assertExactJson(['message' => 'Not found.']));
            $this->assertSame([], $queries, $name);
        }
    }

    public function test_a_path_of_more_than_a_name_is_the_apis_own_not_found(): void
    {
        $this->getJson('/plexus/api/knowledge/a/b')->assertNotFound();
        $this->assertSame('plexus.api.missing', Route::currentRouteName());
    }

    public function test_without_the_migration_the_library_is_empty_and_a_base_is_not_found(): void
    {
        [$list, $one] = $this->withoutKnowledgeMigration(fn () => [
            $this->getJson('/plexus/api/knowledge'),
            $this->getJson('/plexus/api/knowledge/faq'),
        ]);

        $list->assertOk()->assertExactJson(['bases' => [], 'can' => ['edit' => false], 'actor' => null]);
        $one->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    // What a page needs to write.

    public function test_both_reads_say_whether_the_reader_may_edit(): void
    {
        $this->base('faq', [['a.txt', 'x']]);

        $this->getJson('/plexus/api/knowledge')->assertOk()->assertJsonPath('can', ['edit' => false]);
        $this->getJson('/plexus/api/knowledge/faq')->assertOk()->assertJsonPath('can', ['edit' => false]);

        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $this->getJson('/plexus/api/knowledge')->assertOk()->assertJsonPath('can', ['edit' => true]);
        $this->getJson('/plexus/api/knowledge/faq')->assertOk()->assertJsonPath('can', ['edit' => true]);

        // A name not found is answered as before, with nothing besides.
        $this->getJson('/plexus/api/knowledge/nothing-here')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    public function test_both_reads_say_who_is_acting_as_a_save_would_credit_it(): void
    {
        $this->base('faq', [['a.txt', 'x']]);

        $this->getJson('/plexus/api/knowledge')->assertOk()->assertJsonPath('actor', null);
        $this->getJson('/plexus/api/knowledge/faq')->assertOk()->assertJsonPath('actor', null);

        $this->app->make(Plexus::class)->actor(fn () => '  ada@example.com ');
        $this->getJson('/plexus/api/knowledge')->assertOk()->assertJsonPath('actor', 'ada@example.com');
        $this->getJson('/plexus/api/knowledge/faq')->assertOk()->assertJsonPath('actor', 'ada@example.com');

        $this->app->make(Plexus::class)->actor(fn () => '   ');
        $this->getJson('/plexus/api/knowledge/faq')->assertOk()->assertJsonPath('actor', null);
    }

    public function test_a_resolver_that_throws_is_reported_and_both_reads_are_still_answered_with_no_actor(): void
    {
        $this->base('faq', [['a.txt', 'x']]);
        $thrown = new \RuntimeException('The directory of users is down.');
        $this->app->make(Plexus::class)->actor(fn () => throw $thrown);
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e;

            return false;
        });

        $this->getJson('/plexus/api/knowledge')->assertOk()->assertJsonPath('actor', null)->assertJsonPath('bases.0.name', 'faq');
        $this->getJson('/plexus/api/knowledge/faq')->assertOk()->assertJsonPath('actor', null)->assertJsonPath('base.name', 'faq');

        $this->assertSame([$thrown, $thrown], $reported);
    }

    public function test_the_stamps_of_a_base_and_its_documents_are_what_a_write_then_accepts(): void
    {
        Carbon::setTestNow('2026-12-03 11:05:00');
        $base = $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);

        $answered = $this->getJson('/plexus/api/knowledge/faq')->assertOk()->json('base');

        $this->assertSame(Carbon::now()->getTimestamp(), $answered['stamp']);
        $this->assertSame([Carbon::now()->getTimestamp(), Carbon::now()->getTimestamp()], array_column($answered['contents'], 'stamp'));
        $library = new KnowledgeLibrary;
        $library->describe('faq', 'Now described.', $answered['stamp'], null);
        $library->saveDocument($answered['contents'][0]['id'], 'a.txt', 'changed', $answered['contents'][0]['stamp'], null, 'faq');
        $this->assertSame('Now described.', $base->fresh()->description);
        $this->assertSame('changed', KnowledgeDocument::query()->where('name', 'a.txt')->value('text'));
    }

    // Gaps the first review found.

    public function test_the_joins_select_only_the_columns_the_answers_need(): void
    {
        // Fails without: the select lists of the two joins, KnowledgeResource::holders() (the list) and
        // KnowledgeResource::holdersOf() (one base): a column more, plexus_versions.* or a version's skills, knowledge
        // or graph, is read for nothing.
        $this->base('faq', [['a.txt', 'one']]);
        $this->version(['faq' => $this->copy([['a.txt', 'one']])]);

        $reads = [];
        $watching = true;
        DB::listen(function ($query) use (&$reads, &$watching) {
            // The schema's question whether the table is there is not a read of its rows: a read of them is a join.
            if ($watching && preg_match('/\bplexus_version_copies\b/i', $query->sql) === 1 && preg_match('/\bjoin\b/i', $query->sql) === 1) {
                $reads[] = $query->sql;
            }
        });
        try {
            $this->getJson('/plexus/api/knowledge')->assertOk();
            $this->getJson('/plexus/api/knowledge/faq')->assertOk();
        } finally {
            $watching = false;
        }

        // The list's read and the page's, each with its select list as it is, quotes taken away. On MySQL and MariaDB the
        // list selects the name as bytes, `cast(... as binary)`, which the other drivers select as it is.
        $selects = array_map(fn (string $sql) => preg_match('/^select (.+?) from /i', str_replace(['`', '"'], '', $sql), $found) === 1 ? $found[1] : $sql, $reads);
        $bytes = in_array(DB::connection(config('plexus.connection'))->getDriverName(), ['mysql', 'mariadb'], true);
        $this->assertSame([
            ($bytes ? 'cast(plexus_version_copies.name as binary)' : 'plexus_version_copies.name').' as copy_name, plexus_version_copies.digest as copy_digest, plexus_flows.id as flow_id, plexus_flows.name as flow_name, count(*) as copies',
            'plexus_versions.id, plexus_versions.number, plexus_versions.hash, plexus_versions.state, plexus_flows.id as flow_id, plexus_flows.slug as flow_slug, plexus_flows.name as flow_name, plexus_version_copies.name as copy_name, plexus_version_copies.digest as copy_digest',
        ], $selects);
    }

    public function test_the_holders_of_two_flows_of_one_name_come_by_the_flows_slug_and_the_newest_version_first(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        $held = $this->copy([['a.txt', 'one']]);
        // Made in an order that is neither the slug's nor the number's.
        $zeta = $this->version(['faq' => $held], 'zeta', 'Same name');
        $first = $this->version(['faq' => $held], 'alpha', 'Same name');
        $second = $this->version(['faq' => $held], 'alpha', 'Same name');

        $versions = $this->getJson('/plexus/api/knowledge/faq')->assertOk()->json('base.versions');

        $this->assertSame([$second->getKey(), $first->getKey(), $zeta->getKey()], array_column($versions, 'id'));
        $this->assertSame(['alpha', 'alpha', 'zeta'], array_map(fn (array $v) => $v['flow']['slug'], $versions));
        $this->assertSame([2, 1, 1], array_column($versions, 'number'));
    }

    public function test_no_text_of_a_document_is_in_the_list_when_the_base_is_held(): void
    {
        $this->base('faq', [['a.txt', 'The current secret text.']]);
        $this->version(['faq' => $this->copy([['a.txt', 'The older secret text.']])]);
        $this->version(['faq' => $this->copy([['a.txt', 'The current secret text.']])], 'other', 'Other');

        $response = $this->getJson('/plexus/api/knowledge')->assertOk();

        $this->assertSame(2, $response->json('bases.0.held.versions'));
        $this->assertStringNotContainsString('secret text', $response->getContent());
        $this->assertArrayNotHasKey('contents', $response->json('bases.0'));
    }

    public function test_one_version_that_holds_a_base_as_the_library_has_it_and_another_behind_it_is_said_so_by_each_base(): void
    {
        $this->base('current', [['a.txt', 'one']]);
        $this->base('moved', [['b.txt', 'two']]);
        $version = $this->version([
            'current' => $this->copy([['a.txt', 'one']]),
            'moved' => $this->copy([['b.txt', 'older']]),
        ]);

        $this->getJson('/plexus/api/knowledge/current')->assertOk()
            ->assertJsonPath('base.versions.0.id', $version->getKey())
            ->assertJsonPath('base.versions.0.library', 'same')
            ->assertJsonPath('base.held.behind', 0);
        $this->getJson('/plexus/api/knowledge/moved')->assertOk()
            ->assertJsonPath('base.versions.0.id', $version->getKey())
            ->assertJsonPath('base.versions.0.library', 'behind')
            ->assertJsonPath('base.held.behind', 1);

        $held = collect($this->getJson('/plexus/api/knowledge')->assertOk()->json('bases'))->pluck('held', 'name')->all();
        $this->assertSame(['versions' => 1, 'flows' => 1, 'flow' => 'Decide, then act', 'behind' => 0], $held['current']);
        $this->assertSame(['versions' => 1, 'flows' => 1, 'flow' => 'Decide, then act', 'behind' => 1], $held['moved']);
    }

    /**
     * A held copy is counted under a base when the library lists a base of its name and the copy is the library's
     * (Version::fromLibrary()): the name rule is not asked of a held copy's name, only of a name that is looked up by an
     * address, so a name of digits (an integer key in PHP) and a name that breaks the rule are counted like any other,
     * when a row of such a name is in the library, and passed over when none is.
     */
    public function test_a_held_copy_under_the_key_zero_or_a_name_that_breaks_the_rule_is_counted_when_the_library_lists_it_and_passed_over_when_it_does_not(): void
    {
        $this->base('faq', [['a.txt', 'one']]);
        $copy = $this->copy([['a.txt', 'one']]);
        $this->version(['0' => $copy, 'Not_A_Name' => $copy, 'faq' => $copy]);

        $held = collect($this->getJson('/plexus/api/knowledge')->assertOk()->json('bases'))->pluck('held', 'name')->all();
        $this->assertSame(['faq'], array_keys($held));
        $this->assertSame(1, $held['faq']['versions']);

        // Rows of those names written by hand: each is listed, and each counts the version.
        $this->base('0', [['a.txt', 'one']]);
        $this->base('Not_A_Name', [['a.txt', 'one']]);

        $held = collect($this->getJson('/plexus/api/knowledge')->assertOk()->json('bases'))->pluck('held', 'name')->all();
        $this->assertSame(['0', 'Not_A_Name', 'faq'], array_map('strval', array_keys($held)));
        foreach ($held as $name => $one) {
            $this->assertSame(['versions' => 1, 'flows' => 1, 'flow' => 'Decide, then act', 'behind' => 0], $one, (string) $name);
        }
    }
}
