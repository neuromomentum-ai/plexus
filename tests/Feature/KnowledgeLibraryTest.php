<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Exceptions\KnowledgeRefused;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Knowledge\LibraryBase;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeChange;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use NeuroMomentum\Plexus\Tests\Support\WithoutKnowledgeMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class KnowledgeLibraryTest extends TestCase
{
    use RefreshDatabase;
    use WithoutKnowledgeMigration;

    private function base(string $name, array $documents = [], array $values = []): KnowledgeBase
    {
        $base = KnowledgeBase::create(['name' => $name, ...$values]);
        foreach ($documents as $position => $document) {
            [$title, $text] = $document;
            KnowledgeDocument::create([
                'base_id' => $base->getKey(), 'position' => $position, 'name' => $title, 'text' => $text, 'bytes' => strlen($text),
            ]);
        }

        return $base;
    }

    /** @return list<string> the SQL of every query run while the callback runs */
    private function queries(callable $callback): array
    {
        $sql = [];
        DB::listen(function ($query) use (&$sql) {
            $sql[] = $query->sql;
        });
        $callback();

        return $sql;
    }

    // The rules.

    public function test_a_base_name_is_held_to_the_rule_of_a_skills_name()
    {
        foreach (['faq', 'opening-hours', 'a1', str_repeat('a', 64), '1-2'] as $name) {
            $this->assertSame([], KnowledgeLibrary::problemsOfBase(['name' => $name]), $name);
        }

        $sentence = 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters';
        foreach ([str_repeat('a', 65), 'Faq', 'a--b', "faq\n", '', '-a', 'a-', 'a b'] as $name) {
            $this->assertSame([$sentence], KnowledgeLibrary::problemsOfBase(['name' => $name]), json_encode($name));
        }
        $this->assertSame([$sentence], KnowledgeLibrary::problemsOfBase([]));
        $this->assertSame([$sentence], KnowledgeLibrary::problemsOfBase(['name' => 5]));
        $this->assertSame(['name must not be digits only'], KnowledgeLibrary::problemsOfBase(['name' => '12']));
    }

    public function test_a_base_description_is_one_line_of_at_most_255_characters_and_blank_is_none()
    {
        // White space that holds a line break is blank, so none and stored as null: decided, not refused as two lines.
        foreach ([null, '', '   ', "  \n \r\n ", 'Opening hours.', str_repeat('é', 255)] as $description) {
            $this->assertSame([], KnowledgeLibrary::problemsOfBase(['name' => 'faq', 'description' => $description]));
        }
        $this->assertSame([], KnowledgeLibrary::problemsOfBase(['name' => 'faq']));

        $one = 'description must be one line of at most 255 characters';
        foreach ([str_repeat('é', 256), "two\nlines", "two\rlines", 5, ['a']] as $description) {
            $this->assertSame([$one], KnowledgeLibrary::problemsOfBase(['name' => 'faq', 'description' => $description]), json_encode($description));
        }
        $this->assertSame(['description must be valid UTF-8'], KnowledgeLibrary::problemsOfBase(['name' => 'faq', 'description' => "bad \xB1"]));
    }

    public function test_a_document_name_is_one_line_that_is_not_blank_of_at_most_255_bytes()
    {
        foreach (['a.txt', 'Opening hours.md', str_repeat('a', 255), str_repeat('é', 127), '  padded.txt  '] as $name) {
            $this->assertSame([], KnowledgeLibrary::problemsOfDocument(['name' => $name, 'text' => 'x']), $name);
        }

        foreach ([null, '', '   ', "a\nb", "a\rb", "a.txt\n", 5] as $name) {
            $this->assertSame(['name must be one line that is not blank'], KnowledgeLibrary::problemsOfDocument(['name' => $name, 'text' => 'x']), json_encode($name));
        }
        $this->assertSame(['name must be at most 255 bytes'], KnowledgeLibrary::problemsOfDocument(['name' => str_repeat('a', 256), 'text' => 'x']));
        $this->assertSame(['name must be at most 255 bytes'], KnowledgeLibrary::problemsOfDocument(['name' => str_repeat('é', 128), 'text' => 'x']));
        $this->assertSame(['name must be valid UTF-8'], KnowledgeLibrary::problemsOfDocument(['name' => "bad \xB1", 'text' => 'x']));
    }

    public function test_a_document_text_is_not_blank_valid_utf8_and_at_most_256_kib()
    {
        foreach (['x', "line\r\nline", str_repeat('a', 256 * 1024), str_repeat("a\r\n", 33333)] as $text) {
            $this->assertSame([], KnowledgeLibrary::problemsOfDocument(['name' => 'a.txt', 'text' => $text]));
        }

        foreach ([null, '', '   ', "\n\t\r\n", "\xEF\xBB\xBF", 5] as $text) {
            $this->assertSame(['text must not be blank'], KnowledgeLibrary::problemsOfDocument(['name' => 'a.txt', 'text' => $text]), json_encode($text));
        }
        $this->assertSame(['text must be valid UTF-8'], KnowledgeLibrary::problemsOfDocument(['name' => 'a.txt', 'text' => "bad \xB1"]));
        $this->assertSame(['text must be at most 256 KiB'], KnowledgeLibrary::problemsOfDocument(['name' => 'a.txt', 'text' => str_repeat('a', 256 * 1024 + 1)]));
    }

    public function test_a_text_over_the_most_only_until_its_line_endings_are_made_unix_ones_is_sound()
    {
        // 256 KiB of "\n" and a "\r\n" more per 2 lines: measured as stored, not as sent.
        $text = str_repeat("a\r\n", 87381)."a\r\n"; // 262,144 bytes + 1 line of 3 = over by bytes as sent
        $this->assertGreaterThan(256 * 1024, strlen($text));
        $this->assertLessThanOrEqual(256 * 1024, strlen(KnowledgeLibrary::text($text)));
        $this->assertSame([], KnowledgeLibrary::problemsOfDocument(['name' => 'a.txt', 'text' => $text]));
    }

    public function test_a_text_is_stored_with_unix_line_endings_and_without_a_leading_byte_order_mark()
    {
        $this->assertSame("a\nb\nc\n", KnowledgeLibrary::text("a\r\nb\rc\n"));
        $this->assertSame("a\n\nb", KnowledgeLibrary::text("a\r\n\r\nb"));
        $this->assertSame('text', KnowledgeLibrary::text("\xEF\xBB\xBFtext"));
        $this->assertSame("a\xEF\xBB\xBF", KnowledgeLibrary::text("a\xEF\xBB\xBF"));
        $this->assertSame("a\nb", KnowledgeLibrary::text("\xEF\xBB\xBFa\r\nb"));
    }

    // The reads.

    public function test_the_bases_are_listed_by_name_with_their_counts_and_bytes_and_no_text_is_read()
    {
        // Fixed: the documents are made after their base, and one made in a later second would be the save that is last.
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->base('prices', [['a.txt', 'abc'], ['b.txt', 'defgh']], ['description' => 'What it costs.', 'author' => 'Ada']);
        $this->base('faq', [['c.txt', 'xy']]);
        $this->base('empty');
        $library = new KnowledgeLibrary;

        $bases = [];
        $sql = $this->queries(function () use ($library, &$bases) {
            $bases = $library->bases();
        });

        $this->assertContainsOnlyInstancesOf(LibraryBase::class, $bases);
        $this->assertSame(['empty', 'faq', 'prices'], array_map(fn (LibraryBase $base) => $base->name, $bases));
        $this->assertSame([0, 1, 2], array_map(fn (LibraryBase $base) => $base->documents, $bases));
        $this->assertSame([0, 2, 8], array_map(fn (LibraryBase $base) => $base->bytes, $bases));
        $this->assertSame('What it costs.', $bases[2]->description);
        $this->assertSame('Ada', $bases[2]->author);
        $this->assertNull($bases[1]->description);
        $this->assertNotSame([], $sql);
        foreach ($sql as $query) {
            // The columns a read of the documents selects, not the word anywhere in the statement: no `*` and no `text`
            // among them. The bases table holds no text, so a read of it may select all.
            if (! str_contains($query, 'plexus_knowledge_documents')) {
                continue;
            }
            $this->assertSame(1, preg_match('/\Aselect (.*?) from /is', $query, $selected), $query);
            foreach (explode(',', $selected[1]) as $column) {
                $column = trim(str_replace(['`', '"'], '', $column));
                $this->assertDoesNotMatchRegularExpression('/(\A|\.)\*\z/', $column, $query);
                $this->assertDoesNotMatchRegularExpression('/(\A|\.)text\z/i', $column, $query);
            }
        }
    }

    public function test_a_base_is_saved_when_the_later_of_its_own_stamp_and_its_documents_says()
    {
        $base = $this->base('faq', [['a.txt', 'x']]);
        DB::table('plexus_knowledge_bases')->where('id', $base->getKey())->update(['updated_at' => '2026-01-01 10:00:00']);
        DB::table('plexus_knowledge_documents')->where('base_id', $base->getKey())->update(['updated_at' => '2026-01-02 11:00:00']);
        $this->base('own', [['a.txt', 'x']]);
        DB::table('plexus_knowledge_bases')->where('name', 'own')->update(['updated_at' => '2026-03-01 10:00:00']);
        DB::table('plexus_knowledge_documents')->update(['updated_at' => '2026-01-02 11:00:00']);
        DB::table('plexus_knowledge_bases')->where('name', 'faq')->update(['updated_at' => '2026-01-01 10:00:00']);
        $this->base('bare');
        DB::table('plexus_knowledge_bases')->where('name', 'bare')->update(['updated_at' => '2026-02-01 08:30:00']);

        $saved = [];
        foreach ((new KnowledgeLibrary)->bases() as $base) {
            $saved[$base->name] = $base->savedAt;
        }

        $this->assertSame([
            'bare' => '2026-02-01T08:30:00+00:00',
            'faq' => '2026-01-02T11:00:00+00:00',
            'own' => '2026-03-01T10:00:00+00:00',
        ], $saved);
    }

    // Fails without: the catch in SaveTime::spelled(), so a time that cannot be read is passed over in saved_at
    public function test_a_stored_time_that_cannot_be_read_is_passed_over_in_when_a_base_was_saved()
    {
        if (config('database.connections.testing.driver') !== 'sqlite') {
            // MariaDB and MySQL refuse to store such a value in a timestamp column, so no row can hold it there.
            $this->markTestSkipped('Only SQLite stores a timestamp that is no time.');
        }
        $base = $this->base('faq', [['a.txt', 'x']]);
        DB::table('plexus_knowledge_bases')->where('id', $base->getKey())->update(['updated_at' => 'not a time']);
        DB::table('plexus_knowledge_documents')->update(['updated_at' => '2026-01-02 11:00:00']);

        $this->assertSame('2026-01-02T11:00:00+00:00', (new KnowledgeLibrary)->bases()[0]->savedAt);

        DB::table('plexus_knowledge_documents')->update(['updated_at' => 'not a time']);

        $this->assertNull((new KnowledgeLibrary)->bases()[0]->savedAt);
    }

    public function test_a_base_is_authored_by_whoever_saved_it_last_a_documents_save_among_them()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, 'Ada');
        [$a, $b] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], 'Ada');
        $authors = fn () => [
            (new KnowledgeLibrary)->bases()[0]->author,
            (new KnowledgeLibrary)->base('faq')['base']->author,
        ];
        $this->assertSame(['Ada', 'Ada'], $authors());

        // A document saved after the base's own stamp: its author is the base's.
        Carbon::setTestNow('2026-12-03 10:10:00');
        $library->saveDocument($b->getKey(), 'b.txt', 'changed', $library->stamp($b->fresh()), 'Bob');
        $this->assertSame(['Bob', 'Bob'], $authors());

        Carbon::setTestNow('2026-12-03 10:20:00');
        $library->order('faq', [$b->getKey(), $a->getKey()], $library->stamp(KnowledgeBase::query()->first()), 'Cy');
        $this->assertSame(['Cy', 'Cy'], $authors());

        Carbon::setTestNow('2026-12-03 10:30:00');
        $library->deleteDocument($a->getKey(), 'Di');
        $this->assertSame(['Di', 'Di'], $authors());

        // A save of a document in the very second the base's stamp holds: the base's row wins the tie.
        $stored = DB::table('plexus_knowledge_bases')->value('updated_at');
        DB::table('plexus_knowledge_documents')->update(['updated_at' => $stored, 'author' => 'Eve']);
        $this->assertSame(['Di', 'Di'], $authors());
        // And one second later it does not.
        DB::table('plexus_knowledge_documents')->update(['updated_at' => Carbon::parse($stored)->addSecond()->toDateTimeString()]);
        $this->assertSame(['Eve', 'Eve'], $authors());
    }

    public function test_the_list_reads_the_documents_of_all_the_bases_once_and_no_text()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $this->base('prices', [['p.txt', 'three']]);
        $this->base('empty');

        $reads = array_filter($this->queries(fn () => (new KnowledgeLibrary)->bases()), fn (string $sql) => preg_match('/\bfrom [`"]?plexus_knowledge_documents/i', $sql) === 1);

        $this->assertCount(1, $reads);
        $this->assertSame(1, preg_match('/\Aselect (.*?) from /is', reset($reads), $selected));
        $columns = array_map(fn (string $column) => trim(str_replace(['`', '"'], '', $column)), explode(',', $selected[1]));
        $this->assertEqualsCanonicalizing(['base_id', 'bytes', 'author', 'updated_at'], $columns);
    }

    public function test_the_documents_of_a_base_are_given_in_order_with_a_name_and_a_text_alone()
    {
        $this->base('faq', [3 => ['third.txt', 'three'], 1 => ['first.txt', 'one'], 2 => ['second.txt', 'two']]);

        $this->assertSame([
            ['name' => 'first.txt', 'text' => 'one'],
            ['name' => 'second.txt', 'text' => 'two'],
            ['name' => 'third.txt', 'text' => 'three'],
        ], (new KnowledgeLibrary)->documents('faq'));
    }

    public function test_the_documents_of_a_base_that_is_not_there_or_holds_none_are_null()
    {
        $this->base('empty');
        $this->base('faq', [['a.txt', 'x']]);
        $library = new KnowledgeLibrary;

        $this->assertNull($library->documents('missing'));
        $this->assertNull($library->documents('empty'));
        // Compared in PHP: a collation that ignores case would find the base "faq" for "FAQ".
        $this->assertNull($library->documents('FAQ'));
        $this->assertNull($library->documents('faq '));
    }

    public function test_one_base_is_given_with_its_documents_in_order_and_the_entry_the_list_makes_of_it()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->base('faq', [3 => ['third.txt', "three\nlines"], 1 => ['first.txt', 'one'], 2 => ['second.txt', 'two']], ['description' => 'Questions.', 'author' => 'Ada']);
        $this->base('other', [['x.txt', 'x']]);
        $library = new KnowledgeLibrary;

        $found = $library->base('faq');

        $this->assertSame(['base', 'id', 'stamp', 'contents'], array_keys($found));
        $this->assertEquals($library->bases()[0], $found['base']);
        $this->assertSame(['first.txt', 'second.txt', 'third.txt'], array_column($found['contents'], 'name'));
        $this->assertSame(['one', 'two', "three\nlines"], array_column($found['contents'], 'text'));
        $this->assertSame([3, 3, 11], array_column($found['contents'], 'bytes'));
        foreach ($found['contents'] as $document) {
            $this->assertSame(['id', 'name', 'bytes', 'text', 'stamp'], array_keys($document));
            $this->assertIsInt($document['id']);
        }
        // This base's rows alone: the other base's document is in neither count.
        $this->assertSame(3, $found['base']->documents);
        $this->assertSame(17, $found['base']->bytes);
    }

    public function test_a_base_and_each_of_its_documents_are_given_with_the_stamp_a_write_asks()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', null, 'Ada');
        [$a, $b] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], 'Ada');
        Carbon::setTestNow('2026-12-03 10:05:00');
        $library->saveDocument($b->getKey(), 'b.txt', 'changed', $library->stamp($b->fresh()), 'Bob');

        $found = (new KnowledgeLibrary)->base('faq');

        $this->assertSame($library->stamp($base->fresh()), $found['stamp']);
        $this->assertSame([$library->stamp($a->fresh()), $library->stamp($b->fresh())], array_column($found['contents'], 'stamp'));
        $this->assertNotSame($found['stamp'], $found['contents'][1]['stamp']);
        // What a write accepts: the stamps as given.
        (new KnowledgeLibrary)->describe('faq', 'Now.', $found['stamp'], null);
        (new KnowledgeLibrary)->saveDocument($a->getKey(), 'a.txt', 'z', $found['contents'][0]['stamp'], null);
        $this->assertSame('Now.', $base->fresh()->description);
    }

    #[DataProvider('storedStamps')]
    public function test_a_time_that_cannot_be_read_is_a_null_stamp_of_the_base_and_of_a_document(?string $stored)
    {
        if ($stored !== null && config('database.connections.testing.driver') !== 'sqlite') {
            $this->markTestSkipped('Only SQLite stores a timestamp that is no time.');
        }
        $this->base('faq', [['a.txt', 'x']]);
        DB::table('plexus_knowledge_bases')->update(['updated_at' => $stored]);
        DB::table('plexus_knowledge_documents')->update(['updated_at' => $stored]);

        $found = (new KnowledgeLibrary)->base('faq');

        $this->assertNull($found['stamp']);
        $this->assertNull($found['contents'][0]['stamp']);
    }

    public function test_a_base_with_no_document_is_given_with_no_contents_and_a_base_not_there_is_null()
    {
        $this->base('empty', [], ['description' => 'Nothing yet.']);
        $this->base('faq', [['a.txt', 'x']]);
        $library = new KnowledgeLibrary;

        $found = $library->base('empty');
        $this->assertSame([], $found['contents']);
        $this->assertSame('empty', $found['base']->name);
        $this->assertSame(0, $found['base']->documents);
        $this->assertSame(0, $found['base']->bytes);
        $this->assertNull($library->base('missing'));
        // Compared in PHP, as documents() does: a collation that ignores case would find "faq" for "FAQ".
        $this->assertNull($library->base('FAQ'));
        $this->assertNull($library->base('faq '));
    }

    public function test_a_text_of_a_base_that_is_not_utf8_is_cleaned_and_nothing_throws()
    {
        if (config('database.connections.testing.driver') !== 'sqlite') {
            $this->markTestSkipped('Only SQLite stores text that is not UTF-8.');
        }
        $this->base('faq', [["bad \xB1.txt", "bad \xB1 text"]]);

        $found = (new KnowledgeLibrary)->base('faq');

        $this->assertSame('bad ?.txt', $found['contents'][0]['name']);
        $this->assertSame('bad ? text', $found['contents'][0]['text']);
        $this->assertNotFalse(json_encode($found));
    }

    public function test_a_base_asked_twice_is_read_once_and_leaves_its_documents_where_documents_finds_them()
    {
        $this->base('faq', [['a.txt', 'x']]);
        $this->base('empty');
        $library = new KnowledgeLibrary;

        $first = $this->queries(fn () => $library->base('faq'));
        $second = $this->queries(fn () => $library->base('faq'));
        $documents = $this->queries(fn () => $this->assertSame([['name' => 'a.txt', 'text' => 'x']], $library->documents('faq')));
        $this->assertNotSame([], $first);
        $this->assertSame([], $second);
        $this->assertSame([], $documents);

        $library->base('empty');
        $this->assertSame([], $this->queries(fn () => $this->assertNull($library->documents('empty'))));
        $this->assertSame([], $this->queries(fn () => $library->base('empty')));
    }

    public function test_a_write_makes_the_library_forget_what_base_read_as_it_forgets_the_rest()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $this->assertSame([], $library->base('faq')['contents']);
        $this->assertSame(0, $library->bases()[0]->documents);

        $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], null);

        // The same instance, asked again after the write: the base as it is now, and the documents asked of documents().
        $this->assertSame(['a.txt'], array_column($library->base('faq')['contents'], 'name'));
        $this->assertSame(1, $library->base('faq')['base']->documents);
        $this->assertSame([['name' => 'a.txt', 'text' => 'x']], $library->documents('faq'));

        $library->deleteBase('faq');
        $this->assertNull($library->base('faq'));
    }

    public function test_without_the_tables_a_base_is_null_and_nothing_is_thrown_and_inside_a_transaction_the_schema_is_asked_first()
    {
        $library = new class extends KnowledgeLibrary
        {
            public int $reads = 0;

            protected function readBase(string $name): ?array
            {
                $this->reads++;

                return parent::readBase($name);
            }
        };

        $this->assertGreaterThan(0, DB::connection(config('plexus.connection'))->transactionLevel());
        $this->withoutKnowledgeMigration(function () use ($library) {
            $this->assertNull($library->base('x'));
            $this->assertNull((new KnowledgeLibrary)->base('x'));
        });
        $this->assertSame(0, $library->reads);
    }

    public function test_a_base_asked_twice_is_read_once()
    {
        $this->base('faq', [['a.txt', 'x']]);
        $library = new KnowledgeLibrary;

        $first = $this->queries(fn () => $library->documents('faq'));
        $second = $this->queries(fn () => $library->documents('faq'));
        $listed = $this->queries(fn () => $library->bases());
        $listedAgain = $this->queries(fn () => $library->bases());

        $this->assertNotSame([], $first);
        $this->assertSame([], $second);
        $this->assertNotSame([], $listed);
        $this->assertSame([], $listedAgain);
    }

    public function test_making_a_library_queries_nothing()
    {
        $this->assertSame([], $this->queries(fn () => new KnowledgeLibrary));
    }

    public function test_what_a_version_holds_of_a_base_is_a_copy_marked_as_the_librarys()
    {
        $this->base('faq', [['a.txt', 'one'], ['b.txt', 'two']]);
        $this->base('empty');
        $library = new KnowledgeLibrary;

        $this->assertSame([
            'driver' => 'in_context',
            'library' => true,
            'documents' => [['name' => 'a.txt', 'text' => 'one'], ['name' => 'b.txt', 'text' => 'two']],
        ], $library->copy('faq'));
        $this->assertNull($library->copy('empty'));
        $this->assertNull($library->copy('missing'));
    }

    public function test_a_stored_text_that_is_not_utf8_is_given_as_text_that_can_be_encoded()
    {
        if (config('database.connections.testing.driver') !== 'sqlite') {
            // MariaDB and MySQL refuse to store text that is not UTF-8 in a utf8mb4 column, so no row can hold it there.
            $this->markTestSkipped('Only SQLite stores text that is not UTF-8.');
        }
        $this->base('faq', [["bad \xB1.txt", "bad \xB1 text"], ["bad \xB2.txt", 'second']]);

        $documents = (new KnowledgeLibrary)->documents('faq');

        // Each invalid byte reads as "?", as mb_scrub gives; two names that scrub to one string are still two documents.
        $this->assertSame([['name' => 'bad ?.txt', 'text' => 'bad ? text'], ['name' => 'bad ?.txt', 'text' => 'second']], $documents);
        $this->assertNotFalse(json_encode($documents));
    }

    // Without its tables.

    public function test_without_the_tables_the_library_holds_nothing_and_nothing_is_thrown()
    {
        $this->withoutKnowledgeMigration(function () {
            $library = new KnowledgeLibrary;

            $this->assertSame([], $library->bases());
            $this->assertNull($library->documents('x'));
            $this->assertNull($library->copy('x'));
        });
    }

    public function test_inside_a_transaction_the_schema_is_asked_before_any_read()
    {
        // On PostgreSQL a failed read aborts the transaction, so a library that reads first would break a host's own.
        $this->assertGreaterThan(0, DB::connection(config('plexus.connection'))->transactionLevel());

        // A failed statement is never logged, so the reads are counted by the library itself.
        $library = new class extends KnowledgeLibrary
        {
            public int $reads = 0;

            protected function readBases(): array
            {
                $this->reads++;

                return parent::readBases();
            }

            protected function readDocuments(string $name): ?array
            {
                $this->reads++;

                return parent::readDocuments($name);
            }
        };

        $this->withoutKnowledgeMigration(function () use ($library) {
            $this->assertSame([], $library->bases());
            $this->assertNull($library->documents('x'));
        });

        $this->assertSame(0, $library->reads);
    }

    // The writes.

    private function refusal(callable $write): KnowledgeRefused
    {
        try {
            $write();
        } catch (KnowledgeRefused $refusal) {
            return $refusal;
        }
        $this->fail('The write was not refused.');
    }

    /** @return list<string> the names of a base's documents, in their order */
    private function names(string $base): array
    {
        return array_column((new KnowledgeLibrary)->documents($base) ?? [], 'name');
    }

    // Fails without: KnowledgeLibrary::document()
    public function test_one_document_is_read_with_its_bases_id_name_and_stamp_and_no_other_text()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', null, null);
        [$a] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => "one\ntwo"], ['name' => 'b.txt', 'text' => 'secret']], null);

        $read = (new KnowledgeLibrary)->document('faq', (int) $a->getKey());

        $this->assertSame([
            'base' => ['id' => (int) $base->getKey(), 'name' => 'faq', 'stamp' => KnowledgeLibrary::stamp($base->fresh())],
            'document' => ['id' => (int) $a->getKey(), 'name' => 'a.txt', 'bytes' => 7, 'text' => "one\ntwo", 'stamp' => KnowledgeLibrary::stamp($a->fresh())],
        ], $read);
        $this->assertStringNotContainsString('secret', json_encode($read));
    }

    // Fails without: the `document` => null branch of KnowledgeLibrary::document()
    public function test_a_document_the_base_does_not_hold_is_null_under_a_base_that_stands_and_no_base_is_null_whole()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $library->createBase('prices', null, null);
        [$p] = $library->addDocuments('prices', [['name' => 'p.txt', 'text' => 'y']], null);

        $this->assertNull((new KnowledgeLibrary)->document('faq', (int) $p->getKey())['document']);
        $this->assertNull((new KnowledgeLibrary)->document('faq', 999999)['document']);
        $this->assertNull((new KnowledgeLibrary)->document('none', (int) $p->getKey()));
        $this->assertNull((new KnowledgeLibrary)->document('FAQ', (int) $p->getKey()));
    }

    // Fails without: KnowledgeLibrary::head()
    public function test_a_bases_head_is_its_id_name_own_stamp_and_latest_stamp()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', null, null);
        Carbon::setTestNow('2026-12-03 10:00:05');
        [$a] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], null);
        // A document's save moves its own stamp and not the base's: the latest is then the document's.
        Carbon::setTestNow('2026-12-03 10:00:09');
        $library->saveDocument((int) $a->getKey(), 'a.txt', 'y', KnowledgeLibrary::stamp($a->fresh()), null);
        $found = (new KnowledgeLibrary)->base('faq');

        $this->assertGreaterThan($found['stamp'], $found['contents'][0]['stamp']);
        $this->assertSame(['id' => (int) $base->getKey(), 'name' => 'faq', 'stamp' => $found['stamp'], 'latest' => max([$found['stamp'], ...array_column($found['contents'], 'stamp')])], (new KnowledgeLibrary)->head('faq'));
        $this->assertNull((new KnowledgeLibrary)->head('none'));
    }

    // Fails without: the exact-name filter after the lookup, on a database whose collation ignores case
    public function test_a_name_in_another_case_finds_no_bases_head()
    {
        $this->base('faq', [['One', 'Text.']]);

        $this->assertNull((new KnowledgeLibrary)->head('FAQ'));
    }

    // Fails without: the `gone` of the four throw sites `self::missing($base !== null && $this->lockedBase($base) === null ? 'base' : 'document')` and `self::missing($this->lockedBase($base) === null ? 'base' : 'document')` (KnowledgeLibrary::saveDocument and deleteDocument, two each)
    public function test_a_document_missing_says_whether_its_base_or_itself_is_gone()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        [$a] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], null);
        $id = (int) $a->getKey();

        $this->assertSame(['gone' => 'document'], $this->refusal(fn () => $library->saveDocument(999999, 'a.txt', 'x', null, null, 'faq'))->problems);
        $this->assertSame(['gone' => 'document'], $this->refusal(fn () => $library->saveDocument(999999, 'a.txt', 'x', null, null))->problems);
        $this->assertSame(['gone' => 'base'], $this->refusal(fn () => $library->saveDocument($id, 'a.txt', 'x', null, null, 'none'))->problems);
        $this->assertSame(['gone' => 'base'], $this->refusal(fn () => $library->deleteDocument($id, null, 'none'))->problems);
        // A document that is not there either, under a base that is not: the base is what is gone.
        $this->assertSame(['gone' => 'base'], $this->refusal(fn () => $library->saveDocument(999999, 'a.txt', 'x', null, null, 'none'))->problems);
        $this->assertSame(['gone' => 'base'], $this->refusal(fn () => $library->deleteDocument(999999, null, 'none'))->problems);
        $this->assertSame(['gone' => 'document'], $this->refusal(fn () => $library->deleteDocument(999999, null, 'faq'))->problems);
        $library->createBase('prices', null, null);
        $this->assertSame(['gone' => 'document'], $this->refusal(fn () => $library->deleteDocument($id, null, 'prices'))->problems);

        $library->deleteBase('faq');
        $this->assertSame(['gone' => 'base'], $this->refusal(fn () => $library->saveDocument($id, 'a.txt', 'x', null, null, 'faq'))->problems);
        // Made again under its name, the base stands: the document is what is gone.
        $library->createBase('faq', null, null);
        $this->assertSame(['gone' => 'document'], $this->refusal(fn () => $library->saveDocument($id, 'a.txt', 'x', null, null, 'faq'))->problems);
        $this->assertSame('missing', $this->refusal(fn () => $library->deleteDocument($id, null, 'faq'))->reason);
    }

    // Fails without: self::missing('base') in describe, deleteBase, addDocuments and order
    public function test_a_base_missing_says_the_base_is_gone()
    {
        $library = new KnowledgeLibrary;
        foreach ([
            fn () => $library->describe('none', null, null, null),
            fn () => $library->deleteBase('none'),
            fn () => $library->addDocuments('none', [['name' => 'a.txt', 'text' => 'x']], null),
            fn () => $library->order('none', [], null, null),
        ] as $write) {
            $refusal = $this->refusal($write);
            $this->assertSame(['missing', ['gone' => 'base'], 'Not found.'], [$refusal->reason, $refusal->problems, $refusal->getMessage()]);
        }
    }

    public function test_the_public_methods_the_site_calls_keep_their_signatures()
    {
        // A pin: the site calls these under SettingsAuthor::as('console'); tried by adding a parameter without a default to one.
        $signatures = [];
        foreach ((new \ReflectionClass(KnowledgeLibrary::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $signatures[$method->getName()] = array_map(fn (\ReflectionParameter $p) => ($p->getType() ?? 'mixed').' $'.$p->getName().($p->isOptional() ? ' = '.var_export($p->getDefaultValue(), true) : ''), $method->getParameters());
        }

        $this->assertSame([
            'bases' => [], 'documents' => ['string $name'], 'base' => ['string $name'], 'copy' => ['string $name'],
            'problemsOfBase' => ['array $base'], 'problemsOfDocument' => ['array $document'], 'text' => ['string $text'],
            'createBase' => ['string $name', '?string $description', '?string $author'],
            'describe' => ['string $name', '?string $description', '?int $stamp', '?string $author', '?int $id = NULL'],
            'deleteBase' => ['string $name', 'int|false|null $stamp = false', '?int $id = NULL'],
            'addDocuments' => ['string $base', 'array $documents', '?string $author'],
            'saveDocument' => ['int $id', 'string $name', 'string $text', '?int $stamp', '?string $author', '?string $base = NULL'],
            'deleteDocument' => ['int $id', '?string $author = NULL', '?string $base = NULL', 'int|false|null $stamp = false'],
            'order' => ['string $base', 'array $ids', '?int $stamp', '?string $author', '?int $baseId = NULL'],
            'stamp' => ['NeuroMomentum\Plexus\Models\KnowledgeBase|NeuroMomentum\Plexus\Models\KnowledgeDocument $row'],
            'latestStamp' => ['NeuroMomentum\Plexus\Models\KnowledgeBase $row', 'array $documents'],
        ], array_intersect_key($signatures, array_flip(['bases', 'documents', 'base', 'copy', 'problemsOfBase', 'problemsOfDocument', 'text', 'createBase', 'describe', 'deleteBase', 'addDocuments', 'saveDocument', 'deleteDocument', 'order', 'stamp', 'latestStamp'])));
    }

    public function test_documents_are_name_and_text_alone_and_a_base_keeps_its_stamp_and_contents()
    {
        // A pin: the site reads these shapes; tried by adding a key to what documents() returns.
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], null);

        $this->assertSame([['name' => 'a.txt', 'text' => 'x']], (new KnowledgeLibrary)->documents('faq'));
        $base = (new KnowledgeLibrary)->base('faq');
        $this->assertArrayHasKey('stamp', $base);
        $this->assertArrayHasKey('contents', $base);
        $this->assertCount(1, $base['contents']);
        foreach (['id', 'name', 'text', 'stamp'] as $key) {
            $this->assertArrayHasKey($key, $base['contents'][0]);
        }
    }

    public function test_a_base_is_made_and_credited()
    {
        $base = (new KnowledgeLibrary)->createBase('faq', 'Opening hours.', 'Ada');

        $this->assertInstanceOf(KnowledgeBase::class, $base);
        $this->assertSame(
            ['faq', 'Opening hours.', 'Ada'],
            [$base->fresh()->name, $base->fresh()->description, $base->fresh()->author],
        );
        $this->assertNotNull($base->fresh()->updated_at);
        $this->assertNull((new KnowledgeLibrary)->createBase('plain', '  ', null)->fresh()->description);
    }

    public function test_a_base_whose_name_is_taken_is_refused_and_none_is_made()
    {
        (new KnowledgeLibrary)->createBase('faq', null, null);

        $refusal = $this->refusal(fn () => (new KnowledgeLibrary)->createBase('faq', 'Another.', 'Ada'));

        $this->assertSame('taken', $refusal->reason);
        $this->assertSame(KnowledgeLibrary::BASE_TAKEN, $refusal->getMessage());
        $this->assertSame(1, KnowledgeBase::query()->count());
        $this->assertNull(KnowledgeBase::query()->first()->description);
    }

    public function test_an_unsound_base_is_refused_with_its_sentences_under_name_and_description()
    {
        $refusal = $this->refusal(fn () => (new KnowledgeLibrary)->createBase('Not Sound', "two\nlines", null));

        $this->assertSame('unsound', $refusal->reason);
        $this->assertSame(
            ['name' => KnowledgeLibrary::problemsOfBase(['name' => 'Not Sound']), 'description' => ['description must be one line of at most 255 characters']],
            $refusal->problems,
        );
        $this->assertSame(0, KnowledgeBase::query()->count());
    }

    public function test_without_the_tables_every_write_is_unmigrated()
    {
        $this->withoutKnowledgeMigration(function () {
            $library = new KnowledgeLibrary;
            $writes = [
                fn () => $library->createBase('faq', null, null),
                fn () => $library->describe('faq', null, null, null),
                fn () => $library->deleteBase('faq'),
                fn () => $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], null),
                fn () => $library->saveDocument(1, 'a.txt', 'x', null, null),
                fn () => $library->deleteDocument(1),
                fn () => $library->order('faq', [1], null, null),
            ];
            foreach ($writes as $write) {
                $this->assertSame('unmigrated', $this->refusal($write)->reason);
            }
            $this->assertSame(KnowledgeLibrary::NO_TABLES, $this->refusal($writes[0])->getMessage());
        });
    }

    public function test_documents_are_added_at_the_end_in_the_order_given_as_they_are_stored()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);

        $first = $library->addDocuments('faq', [
            ['name' => '  a.txt ', 'text' => "one\r\ntwo"],
            ['name' => 'b.txt', 'text' => 'é'],
        ], 'Ada');
        $library->addDocuments('faq', [['name' => 'c.txt', 'text' => 'last']], 'Bob');

        $this->assertContainsOnlyInstancesOf(KnowledgeDocument::class, $first);
        $this->assertSame(['a.txt', 'b.txt', 'c.txt'], $this->names('faq'));
        $stored = KnowledgeDocument::query()->orderBy('position')->get();
        $this->assertSame("one\ntwo", $stored[0]->text);
        $this->assertSame([7, 2, 4], $stored->pluck('bytes')->map(fn ($bytes) => (int) $bytes)->all());
        $this->assertSame(['Ada', 'Ada', 'Bob'], $stored->pluck('author')->all());
        $this->assertSame([], $library->addDocuments('faq', [], null));
    }

    public function test_one_unsound_document_among_three_adds_none_and_names_its_place_and_field()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);

        $refusal = $this->refusal(fn () => $library->addDocuments('faq', [
            ['name' => 'a.txt', 'text' => 'one'],
            ['name' => "two\nlines", 'text' => ''],
            ['name' => 'c.txt', 'text' => 'three'],
        ], null));

        $this->assertSame('unsound', $refusal->reason);
        $this->assertSame([1 => ['name' => ['name must be one line that is not blank'], 'text' => ['text must not be blank']]], $refusal->problems);
        $this->assertSame(0, KnowledgeDocument::query()->count());

        $refusal = $this->refusal(fn () => $library->addDocuments('faq', ['not a document'], null));
        $this->assertSame('unsound', $refusal->reason);
        $this->assertArrayHasKey(0, $refusal->problems);
    }

    public function test_a_name_the_base_holds_and_a_name_given_twice_are_taken_and_none_is_added()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'one']], null);
        $sentence = 'name is taken by another document of this knowledge base';

        $held = $this->refusal(fn () => $library->addDocuments('faq', [['name' => 'b.txt', 'text' => 'x'], ['name' => ' a.txt', 'text' => 'two']], null));
        $twice = $this->refusal(fn () => $library->addDocuments('faq', [['name' => 'b.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null));

        $this->assertSame('taken', $held->reason);
        $this->assertSame([1 => ['name' => [$sentence]]], $held->problems);
        $this->assertSame('taken', $twice->reason);
        $this->assertSame([1 => ['name' => [$sentence]]], $twice->problems);
        $this->assertSame(['a.txt'], $this->names('faq'));
    }

    public function test_two_names_that_differ_only_in_case_are_two_documents()
    {
        // MariaDB's collation ignores case: the library compares bytes and the table has no unique index on a name.
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);

        $library->addDocuments('faq', [['name' => 'A.txt', 'text' => 'upper']], null);
        $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'lower']], null);

        $this->assertSame(['A.txt', 'a.txt'], $this->names('faq'));
    }

    public function test_a_text_of_256_kib_of_four_byte_characters_is_read_back_byte_for_byte()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $text = str_repeat("\u{1F600}", 64 * 1024);
        $this->assertSame(256 * 1024, strlen($text));

        $library->addDocuments('faq', [['name' => 'big.txt', 'text' => $text]], null);

        $this->assertSame($text, (new KnowledgeLibrary)->documents('faq')[0]['text']);
        $this->assertSame(256 * 1024, (new KnowledgeLibrary)->bases()[0]->bytes);
    }

    public function test_adding_deleting_and_ordering_move_the_bases_stamp_and_not_a_documents()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', null, null);
        $documents = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null);
        $documentStamps = fn () => array_map(fn (KnowledgeDocument $row) => $library->stamp($row->fresh()), $documents);
        $created = Carbon::now()->getTimestamp();

        $this->assertSame($created + 1, $library->stamp($base->fresh()));
        $this->assertSame([$created, $created], $documentStamps());

        $library->addDocuments('faq', [['name' => 'c.txt', 'text' => 'z']], null);
        $this->assertSame($created + 2, $library->stamp($base->fresh()));

        $library->order('faq', [$documents[1]->getKey(), $documents[0]->getKey(), KnowledgeDocument::query()->where('name', 'c.txt')->value('id')], $created + 2, null);
        $this->assertSame($created + 3, $library->stamp($base->fresh()));

        $library->deleteDocument($documents[0]->getKey());
        $this->assertSame($created + 4, $library->stamp($base->fresh()));
        $this->assertSame($created, $library->stamp($documents[1]->fresh()));
    }

    public function test_saving_a_document_moves_its_own_stamp_and_not_the_bases_and_two_saves_in_a_second_each_move_it()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', null, null);
        $document = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], 'Ada')[0];
        $baseStamp = $library->stamp($base->fresh());
        $stamp = $library->stamp($document->fresh());

        $first = $library->stamp($library->saveDocument($document->getKey(), ' renamed.txt ', "new\r\ntext", $stamp, 'Bob')->fresh());
        $second = $library->stamp($library->saveDocument($document->getKey(), 'renamed.txt', 'newer', $first, 'Cy')->fresh());

        // Each a second after the latest stamp of the base: the base's own, which the add moved a second past the document's.
        $this->assertSame($stamp + 1, $baseStamp);
        $this->assertSame($baseStamp + 1, $first);
        $this->assertSame($baseStamp + 2, $second);
        $this->assertSame($baseStamp, $library->stamp($base->fresh()));
        $row = $document->fresh();
        $this->assertSame(['renamed.txt', 'newer', 'Cy', 5], [$row->name, $row->text, $row->author, (int) $row->bytes]);
        $this->assertSame(0, (int) $row->position);
    }

    public function test_a_save_from_an_older_reading_is_stale_and_writes_nothing()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', 'First.', null);
        $document = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], null)[0];
        $documentStamp = $library->stamp($document->fresh());
        $library->describe('faq', 'Second.', $library->stamp($base->fresh()), null);
        $library->saveDocument($document->getKey(), 'a.txt', 'y', $documentStamp, null);

        $describe = $this->refusal(fn () => $library->describe('faq', 'Third.', $library->stamp($base->fresh()) - 1, 'Bob'));
        $save = $this->refusal(fn () => $library->saveDocument($document->getKey(), 'a.txt', 'z', $documentStamp, 'Bob'));
        $order = $this->refusal(fn () => $library->order('faq', [$document->getKey()], $library->stamp($base->fresh()) - 1, 'Bob'));
        $nullStamp = $this->refusal(fn () => $library->describe('faq', 'Third.', null, 'Bob'));

        foreach ([$describe, $order, $nullStamp] as $refusal) {
            $this->assertSame('stale', $refusal->reason);
            $this->assertSame(KnowledgeLibrary::STALE_BASE, $refusal->getMessage());
        }
        $this->assertSame('stale', $save->reason);
        $this->assertSame(KnowledgeLibrary::STALE_DOCUMENT, $save->getMessage());
        $this->assertSame('Second.', $base->fresh()->description);
        $this->assertSame('y', $document->fresh()->text);
        $this->assertNotSame('Bob', $document->fresh()->author);
    }

    public function test_a_null_stamp_against_a_stored_one_is_stale_for_an_order_and_a_save_and_writes_nothing()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        [$a, $b] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null);

        $order = $this->refusal(fn () => $library->order('faq', [$b->getKey(), $a->getKey()], null, 'Bob'));
        $save = $this->refusal(fn () => $library->saveDocument($a->getKey(), 'a.txt', 'changed', null, 'Bob'));

        $this->assertSame(['stale', KnowledgeLibrary::STALE_BASE], [$order->reason, $order->getMessage()]);
        $this->assertSame(['stale', KnowledgeLibrary::STALE_DOCUMENT], [$save->reason, $save->getMessage()]);
        $this->assertSame(['a.txt', 'b.txt'], $this->names('faq'));
        $this->assertSame('x', $a->fresh()->text);
        $this->assertNull($a->fresh()->author);
    }

    public function test_an_unsound_describe_or_save_with_a_stale_stamp_is_unsound()
    {
        // Decided as the skills' edit decides it: the body's problems are said before the stamp is asked.
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', null, null);
        $document = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], null)[0];

        $describe = $this->refusal(fn () => $library->describe('faq', "two\nlines", 1, null));
        $save = $this->refusal(fn () => $library->saveDocument($document->getKey(), 'a.txt', ' ', 1, null));

        $this->assertSame('unsound', $describe->reason);
        $this->assertSame('unsound', $save->reason);
        $this->assertNull($base->fresh()->description);
    }

    private function idOf(string $name): int
    {
        return (int) KnowledgeDocument::query()->where('name', $name)->value('id');
    }

    public function test_every_read_a_write_decides_from_is_a_locking_one()
    {
        // The race is not reproduced here: it needs two connections on MariaDB. What is pinned is the cause: on MariaDB
        // and MySQL (REPEATABLE READ) only a locking read sees what is committed, so every SELECT on the library's
        // tables in a write must end in `for update`, the first included. SQLite's grammar adds nothing to a lock.
        if (! in_array(config('database.connections.testing.driver'), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Only the MySQL grammar writes the lock into the SQL.');
        }
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        [$a, $b] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null);
        $stamp = fn (string $name) => KnowledgeLibrary::stamp(KnowledgeBase::query()->where('name', $name)->first());
        $library->createBase('gone', null, null);
        $library->createBase('stamped', null, null);
        $library->addDocuments('stamped', [['name' => 'a.txt', 'text' => 'x']], null);

        // What a page would send is read before the write is watched: only the library's own reads are in question.
        $documentStamp = KnowledgeLibrary::stamp($a->fresh());
        $writes = [
            'saveDocument' => fn () => $library->saveDocument($a->getKey(), 'c.txt', 'z', $documentStamp, null),
            'addDocuments' => fn () => $library->addDocuments('faq', [['name' => 'd.txt', 'text' => 'z']], null),
            'order' => function () use ($library, $a, $b, $stamp) {
                $ids = [$b->getKey(), $a->getKey(), $this->idOf('d.txt')];
                $read = $stamp('faq');

                return $this->queries(fn () => $library->order('faq', $ids, $read, null));
            },
            'describe' => function () use ($library, $stamp) {
                $read = $stamp('faq');

                return $this->queries(fn () => $library->describe('faq', 'Now.', $read, null));
            },
            'deleteDocument' => fn () => $library->deleteDocument($b->getKey()),
            'deleteBase' => fn () => $library->deleteBase('gone'),
            'deleteBase with a stamp' => function () use ($library) {
                $read = $this->latest('stamped');

                return $this->queries(fn () => $library->deleteBase('stamped', $read));
            },
        ];
        foreach ($writes as $write => $run) {
            $queries = $run instanceof \Closure && in_array($write, ['order', 'describe', 'deleteBase with a stamp'], true) ? $run() : $this->queries($run);
            $selects = array_values(array_filter(
                $queries,
                fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'plexus_knowledge_') && ! str_contains($sql, 'information_schema'),
            ));
            // The one plain read is the document's id and base, to learn which base to lock first: it holds no text.
            $selects = array_values(array_filter($selects, fn (string $sql) => ! $this->isTheBaseLookup($sql)));
            $this->assertNotSame([], $selects, $write);
            foreach ($selects as $sql) {
                $this->assertStringEndsWith('for update', trim($sql), $write.': '.$sql);
            }
            if (in_array($write, ['saveDocument', 'deleteDocument'], true)) {
                // The base's row first, as every other write: two writes that lock in two orders can deadlock.
                $this->assertStringContainsString('plexus_knowledge_bases', $selects[0], $write.': '.$selects[0]);
            }
        }
    }

    private function isTheBaseLookup(string $sql): bool
    {
        return preg_match('/^select [`"]?id[`"]?, [`"]?base_id[`"]? from [`"]?plexus_knowledge_documents[`"]? where/i', $sql) === 1
            && ! str_contains($sql, 'text');
    }

    public function test_adding_documents_asks_no_aggregate_under_a_lock()
    {
        // PostgreSQL refuses FOR UPDATE with an aggregate: the greatest position is found in PHP.
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], null);

        $queries = $this->queries(fn () => $library->addDocuments('faq', [['name' => 'b.txt', 'text' => 'y']], null));

        $aggregates = array_values(array_filter($queries, fn (string $sql) => preg_match('/\b(max|min|count|sum|avg)\(/i', $sql) === 1 && str_contains($sql, 'plexus_knowledge_documents')));
        foreach ($aggregates as $sql) {
            $this->assertStringNotContainsStringIgnoringCase('for update', $sql);
        }
        if (! in_array(config('database.connections.testing.driver'), ['mysql', 'mariadb'], true)) {
            // SQLite writes no lock into the SQL: no aggregate on the documents in a write at all.
            $this->assertSame([], $aggregates);
        }
        $this->assertSame(['a.txt', 'b.txt'], $this->names('faq'));
        $this->assertSame([0, 1], KnowledgeDocument::query()->orderBy('position')->pluck('position')->map(fn ($p) => (int) $p)->all());
    }

    public function test_a_base_described_takes_the_stamp_and_the_author_and_a_blank_description_is_none()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', 'First.', 'Ada');

        $described = $library->describe('faq', '   ', $library->stamp($base->fresh()), 'Bob');

        $this->assertNull($described->fresh()->description);
        $this->assertSame('Bob', $described->fresh()->author);
        $this->assertSame(Carbon::now()->getTimestamp() + 1, $library->stamp($described->fresh()));
        $this->assertSame('unsound', $this->refusal(fn () => $library->describe('faq', "a\nb", $library->stamp($base->fresh()), null))->reason);
        $this->assertSame('missing', $this->refusal(fn () => $library->describe('none', null, null, null))->reason);
    }

    /** A base deleted and made again under its name in the stored second of the first: [the first as read, the second]. */
    private function madeAgainInTheSameSecond(KnowledgeLibrary $library): array
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library->createBase('faq', 'The first.', null);
        $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'one'], ['name' => 'b.txt', 'text' => 'two']], null);
        $first = (new KnowledgeLibrary)->base('faq');
        $library->deleteBase('faq');
        $library->createBase('faq', 'The second.', null);
        $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'one'], ['name' => 'b.txt', 'text' => 'two']], null);
        $second = (new KnowledgeLibrary)->base('faq');

        $this->assertNotSame($first['id'], $second['id']);

        return [$first, $second];
    }

    /** @return array<string, list<array<string, mixed>>> every row of the library's tables */
    private function stored(): array
    {
        return [
            'bases' => DB::table('plexus_knowledge_bases')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'documents' => DB::table('plexus_knowledge_documents')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'changes' => DB::table('plexus_knowledge_changes')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    public function test_the_base_answer_and_the_list_carry_the_rows_id()
    {
        $row = $this->base('faq', [['a.txt', 'one']]);

        $found = (new KnowledgeLibrary)->base('faq');

        $this->assertSame($row->getKey(), $found['id']);
        $this->assertSame($row->getKey(), $found['base']->id);
        $this->assertSame([$row->getKey()], array_map(fn (LibraryBase $base) => $base->id, (new KnowledgeLibrary)->bases()));
    }

    public function test_a_description_from_a_reading_of_a_base_made_again_in_the_same_second_is_stale_and_writes_nothing()
    {
        $library = new KnowledgeLibrary;
        [$first, $second] = $this->madeAgainInTheSameSecond($library);
        $this->assertSame($first['stamp'], $second['stamp']);
        $stored = $this->stored();

        $refusal = $this->refusal(fn () => $library->describe('faq', 'Over it.', $first['stamp'], null, $first['id']));

        $this->assertSame(['stale', KnowledgeLibrary::STALE_BASE], [$refusal->reason, $refusal->getMessage()]);
        $this->assertSame($stored, $this->stored());
        $library->describe('faq', 'Over it.', $second['stamp'], null, $second['id']);
        $this->assertSame('Over it.', KnowledgeBase::query()->sole()->description);
    }

    public function test_an_order_from_a_reading_of_a_base_made_again_in_the_same_second_is_stale_and_writes_nothing()
    {
        $library = new KnowledgeLibrary;
        [$first, $second] = $this->madeAgainInTheSameSecond($library);
        $ids = array_reverse(array_column($second['contents'], 'id'));
        $stored = $this->stored();

        $refusal = $this->refusal(fn () => $library->order('faq', $ids, $first['stamp'], null, $first['id']));

        $this->assertSame(['stale', KnowledgeLibrary::STALE_BASE], [$refusal->reason, $refusal->getMessage()]);
        $this->assertSame($stored, $this->stored());
        $library->order('faq', $ids, $second['stamp'], null, $second['id']);
        $this->assertSame(['b.txt', 'a.txt'], $this->names('faq'));
    }

    public function test_a_delete_from_a_reading_of_a_base_made_again_in_the_same_second_is_stale_and_deletes_nothing()
    {
        $library = new KnowledgeLibrary;
        [$first, $second] = $this->madeAgainInTheSameSecond($library);
        $latest = $this->latest('faq');
        $stored = $this->stored();

        $refusal = $this->refusal(fn () => $library->deleteBase('faq', $latest, $first['id']));
        $this->assertSame(['stale', KnowledgeLibrary::STALE_BASE_DELETE], [$refusal->reason, $refusal->getMessage()]);
        $refusal = $this->refusal(fn () => $library->deleteBase('faq', false, $first['id']));
        $this->assertSame('stale', $refusal->reason);

        $this->assertSame($stored, $this->stored());
        $library->deleteBase('faq', $latest, $second['id']);
        $this->assertSame(0, KnowledgeBase::query()->count());
    }

    public function test_a_call_without_the_id_is_as_it_was_in_the_same_second()
    {
        $library = new KnowledgeLibrary;
        [$first, $second] = $this->madeAgainInTheSameSecond($library);

        $library->describe('faq', 'No id.', $first['stamp'], null);
        $this->assertSame('No id.', KnowledgeBase::query()->sole()->description);
        $stamp = (new KnowledgeLibrary)->base('faq')['stamp'];
        $library->order('faq', array_reverse(array_column($second['contents'], 'id')), $stamp, null);
        $this->assertSame(['b.txt', 'a.txt'], $this->names('faq'));
        $library->deleteBase('faq', $this->latest('faq'));
        $this->assertSame(0, KnowledgeBase::query()->count());
    }

    public function test_the_ids_leave_the_sites_surface_as_it_was()
    {
        // The site reads a base's documents and copies them into a version: a name and a text, no id, and no stamp moves.
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'one']], null);
        $stamps = [(new KnowledgeLibrary)->base('faq')['stamp'], (new KnowledgeLibrary)->base('faq')['contents'][0]['stamp']];

        $this->assertSame([['name' => 'a.txt', 'text' => 'one']], $library->documents('faq'));
        $this->assertSame(['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.txt', 'text' => 'one']]], $library->copy('faq'));
        $flow = Flow::create(['slug' => 'f', 'name' => 'F']);
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.chat'], ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'x', 'knowledge' => ['faq']]]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->app->make(Registry::class));
        $draft = Version::draft($flow, $graph, ['faq' => $library->copy('faq')]);
        $this->assertEquals(['faq' => ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.txt', 'text' => 'one']]]], $draft->knowledge);

        // A call that carries the ids and is passed moves the stamps as a call without them does.
        $found = (new KnowledgeLibrary)->base('faq');
        $library->describe('faq', 'Same.', $found['stamp'], null, $found['id']);
        $this->assertSame($stamps[0] + 1, (new KnowledgeLibrary)->base('faq')['stamp']);
        $again = (new KnowledgeLibrary)->base('faq');
        $library->describe('faq', 'Same.', $again['stamp'], null);
        $this->assertSame($stamps[0] + 2, (new KnowledgeLibrary)->base('faq')['stamp']);
        $this->assertSame($stamps[1], (new KnowledgeLibrary)->base('faq')['contents'][0]['stamp']);
    }

    public function test_two_editors_saving_two_documents_of_one_base_both_pass()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        [$a, $b] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null);
        $aStamp = $library->stamp($a->fresh());
        $bStamp = $library->stamp($b->fresh());

        $library->saveDocument($a->getKey(), 'a.txt', 'one', $aStamp, null);
        $library->saveDocument($b->getKey(), 'b.txt', 'two', $bStamp, null);

        $this->assertSame(['one', 'two'], [$a->fresh()->text, $b->fresh()->text]);
    }

    public function test_a_document_saved_under_a_name_another_document_holds_is_taken_and_under_its_own_is_not()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        [$a, $b] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null);

        $taken = $this->refusal(fn () => $library->saveDocument($b->getKey(), 'a.txt', 'y', $library->stamp($b->fresh()), null));
        $own = $library->saveDocument($a->getKey(), 'a.txt', 'changed', $library->stamp($a->fresh()), null);
        $unsound = $this->refusal(fn () => $library->saveDocument($a->getKey(), '', ' ', $library->stamp($a->fresh()), null));

        $this->assertSame('taken', $taken->reason);
        $this->assertSame(['name' => ['name is taken by another document of this knowledge base']], $taken->problems);
        $this->assertSame('changed', $own->fresh()->text);
        $this->assertSame('unsound', $unsound->reason);
        $this->assertSame(['name', 'text'], array_keys($unsound->problems));
    }

    public function test_an_order_that_is_not_each_document_of_the_base_once_is_unsound()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        [$a, $b] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null);
        $library->createBase('other', null, null);
        $foreign = $library->addDocuments('other', [['name' => 'z.txt', 'text' => 'z']], null)[0];
        $stamp = $library->stamp((new KnowledgeBase)->newQuery()->where('name', 'faq')->first());
        $sentence = 'order must name each document of the base once';

        foreach ([[$a->getKey()], [$a->getKey(), $a->getKey()], [$a->getKey(), $foreign->getKey()], [$a->getKey(), $b->getKey(), $foreign->getKey()], [], [$a->getKey(), 'x']] as $ids) {
            $refusal = $this->refusal(fn () => $library->order('faq', $ids, $stamp, null));
            $this->assertSame('unsound', $refusal->reason, json_encode($ids));
            $this->assertSame(['order' => [$sentence]], $refusal->problems);
        }
        $this->assertSame(['a.txt', 'b.txt'], $this->names('faq'));

        $library->order('faq', [$b->getKey(), $a->getKey()], $stamp, 'Ada');
        $this->assertSame(['b.txt', 'a.txt'], $this->names('faq'));
        $this->assertSame('Ada', KnowledgeBase::query()->where('name', 'faq')->first()->author);
    }

    public function test_an_order_saved_after_a_document_was_added_is_stale()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', null, null);
        $a = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], null)[0];
        $read = $library->stamp($base->fresh());
        $library->addDocuments('faq', [['name' => 'b.txt', 'text' => 'y']], null);

        $refusal = $this->refusal(fn () => $library->order('faq', [$a->getKey()], $read, null));

        $this->assertSame('stale', $refusal->reason);
        $this->assertSame(['a.txt', 'b.txt'], $this->names('faq'));
    }

    public function test_a_base_deleted_takes_its_documents_and_no_other_table_changes()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $library->createBase('prices', null, null);
        $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null);
        $library->addDocuments('prices', [['name' => 'p.txt', 'text' => 'z']], null);
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);

        $library->deleteBase('faq');

        $this->assertSame(['prices'], KnowledgeBase::query()->pluck('name')->all());
        $this->assertSame(['p.txt'], KnowledgeDocument::query()->pluck('name')->all());
        $this->assertNotNull($flow->fresh());
        $this->assertSame('missing', $this->refusal(fn () => $library->deleteBase('faq'))->reason);
        $this->assertSame('missing', $this->refusal(fn () => $library->deleteBase('PRICES'))->reason);
    }

    /** The latest of the stamps of the base and its documents, as a page reads them from the base's answer. */
    private function latest(string $base): ?int
    {
        $found = (new KnowledgeLibrary)->base($base);
        $stamps = array_filter([$found['stamp'], ...array_column($found['contents'], 'stamp')], 'is_int');

        return $stamps === [] ? null : max($stamps);
    }

    // Fails without: if ($stamp !== self::latestStamp($base, $documents->all())) { (KnowledgeLibrary::deleteBase)
    public function test_a_base_deleted_with_the_latest_stamp_read_before_it_or_a_document_of_it_changed_is_stale_and_kept()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', null, null);
        [$a, $b] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null);
        $changes = [
            'a document added' => fn () => $library->addDocuments('faq', [['name' => 'c.txt', 'text' => 'z']], null),
            // The one change that moves no stamp of the base's own row.
            'a document saved' => fn () => $library->saveDocument($a->getKey(), 'a.txt', 'new', $library->stamp($a->fresh()), null),
            'a document deleted' => fn () => $library->deleteDocument($b->getKey()),
            'the description saved' => fn () => $library->describe('faq', 'Now.', $library->stamp($base->fresh()), null),
        ];

        foreach ($changes as $label => $change) {
            $read = $this->latest('faq');
            Carbon::setTestNow(Carbon::now()->addMinute());
            $change();

            $refusal = $this->refusal(fn () => $library->deleteBase('faq', $read));

            $this->assertSame(['stale', KnowledgeLibrary::STALE_BASE_DELETE], [$refusal->reason, $refusal->getMessage()], $label);
            $this->assertSame(['faq'], KnowledgeBase::query()->pluck('name')->all(), $label);
        }
        $this->assertSame('This knowledge base has been changed since you opened it: read it again before you delete it.', KnowledgeLibrary::STALE_BASE_DELETE);
        $this->assertSame(['a.txt', 'c.txt'], $this->names('faq'));

        $library->deleteBase('faq', $this->latest('faq'));
        $this->assertSame([], KnowledgeBase::query()->pluck('name')->all());
        $this->assertSame(0, KnowledgeDocument::query()->count());
    }

    // Fails without: if ($stamp !== false) { around the stamp asked (KnowledgeLibrary::deleteBase)
    public function test_a_base_deleted_with_no_stamp_is_deleted_whatever_was_saved_since()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        [$a] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], null);
        Carbon::setTestNow(Carbon::now()->addMinute());
        $library->saveDocument($a->getKey(), 'a.txt', 'new', $library->stamp($a->fresh()), null);

        $library->deleteBase('faq');

        $this->assertSame([], KnowledgeBase::query()->pluck('name')->all());
    }

    public static function writesInTheSecondRead(): array
    {
        return [
            'the description saved' => [fn (KnowledgeLibrary $library, array $ids, int $now) => $library->describe('faq', 'Now.', $now, null)],
            'the order saved' => [fn (KnowledgeLibrary $library, array $ids, int $now) => $library->order('faq', array_reverse($ids), $now, null)],
            'a document added' => [fn (KnowledgeLibrary $library, array $ids, int $now) => $library->addDocuments('faq', [['name' => 'c.txt', 'text' => 'z']], null)],
            'a document saved' => [fn (KnowledgeLibrary $library, array $ids, int $now) => $library->saveDocument($ids[1], 'b.txt', 'new', $now, null)],
            'a document deleted' => [fn (KnowledgeLibrary $library, array $ids, int $now) => $library->deleteDocument($ids[1])],
        ];
    }

    // Fails without: the base's latest stamp, not the written row's own, given to SaveTime::save() (KnowledgeLibrary)
    #[DataProvider('writesInTheSecondRead')]
    public function test_a_write_in_the_second_a_page_read_moves_the_latest_stamp_so_a_base_deleted_from_that_reading_is_stale(\Closure $write)
    {
        // The base and b.txt were saved at the clock's second, and a.txt five seconds after it, so a.txt holds the latest
        // stamp: a write that stored the clock's second, or its own row's stamp and one, would store less than it.
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $ids = array_map(fn (KnowledgeDocument $document) => $document->getKey(), $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null));
        $now = Carbon::now();
        DB::table('plexus_knowledge_bases')->update(['updated_at' => $now]);
        DB::table('plexus_knowledge_documents')->update(['updated_at' => $now]);
        DB::table('plexus_knowledge_documents')->where('id', $ids[0])->update(['updated_at' => $now->copy()->addSeconds(5)]);
        $read = $this->latest('faq');
        $this->assertSame($now->getTimestamp() + 5, $read);

        $write($library, $ids, $now->getTimestamp());

        $this->assertGreaterThan($read, $this->latest('faq'));
        $this->assertSame('stale', $this->refusal(fn () => $library->deleteBase('faq', $read))->reason);
    }

    /** @return list<array<string, mixed>> every row of plexus_knowledge_changes, oldest first, as it is read */
    private function changes(): array
    {
        return KnowledgeChange::query()->orderBy('id')->get()
            ->map(fn (KnowledgeChange $change) => [...$change->only(['base', 'document', 'action', 'actor', 'via']), 'at' => $change->created_at?->toIso8601String()])
            ->all();
    }

    // Fails without: $this->recorded(KnowledgeChange::DELETE_DOCUMENT, ...) and $this->recorded(KnowledgeChange::DELETE_BASE, ...) (KnowledgeLibrary)
    public function test_each_delete_is_recorded_with_the_base_the_document_who_and_how_from_code_the_console_or_the_dashboard()
    {
        Carbon::setTestNow('2026-12-06 10:00:00');
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $library->createBase('prices', null, null);
        [$a, $b] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null);
        [$p] = $library->addDocuments('prices', [['name' => 'p.txt', 'text' => 'z']], null);
        $this->assertSame([], $this->changes(), 'Adding records nothing.');

        $library->deleteDocument($a->getKey(), 'Ann');
        SettingsAuthor::as('dashboard', 'ada@example.com', fn () => $library->deleteDocument($p->getKey(), 'ada@example.com', 'prices'));
        Carbon::setTestNow('2026-12-06 10:05:00');
        SettingsAuthor::as('console', null, fn () => $library->deleteBase('faq'));
        SettingsAuthor::as('dashboard', 'ada@example.com', fn () => $library->deleteBase('prices', $this->latest('prices')));

        $this->assertSame([
            ['base' => 'faq', 'document' => 'a.txt', 'action' => 'delete_document', 'actor' => null, 'via' => 'code', 'at' => '2026-12-06T10:00:00+00:00'],
            ['base' => 'prices', 'document' => 'p.txt', 'action' => 'delete_document', 'actor' => 'ada@example.com', 'via' => 'dashboard', 'at' => '2026-12-06T10:00:00+00:00'],
            ['base' => 'faq', 'document' => null, 'action' => 'delete_base', 'actor' => null, 'via' => 'console', 'at' => '2026-12-06T10:05:00+00:00'],
            ['base' => 'prices', 'document' => null, 'action' => 'delete_base', 'actor' => 'ada@example.com', 'via' => 'dashboard', 'at' => '2026-12-06T10:05:00+00:00'],
        ], $this->changes());
        $this->assertSame(0, KnowledgeBase::query()->count());
        $this->assertNull(KnowledgeDocument::query()->find($b->getKey()), 'b.txt went with its base, and is not recorded on its own.');
    }

    /** @return list<list<array<string, mixed>>> every row of the library's two tables, as stored */
    private function libraryRows(): array
    {
        return [
            DB::table('plexus_knowledge_bases')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            DB::table('plexus_knowledge_documents')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    // Fails without: $this->recorded(KnowledgeChange::DELETE_BASE, (string) $base->name, null); inside $this->write(...), not after it (KnowledgeLibrary::deleteBase)
    public function test_a_base_whose_record_cannot_be_inserted_is_not_deleted_and_nothing_is_recorded()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null);
        $before = $this->libraryRows();
        KnowledgeChange::creating(fn () => throw new \RuntimeException('x'));

        try {
            $library->deleteBase('faq');
            $this->fail('The delete did not fail with its record.');
        } catch (\RuntimeException $e) {
            $this->assertSame('x', $e->getMessage());
        }

        $this->assertSame($before, $this->libraryRows());
        $this->assertSame([], $this->changes());
    }

    // Fails without: $this->recorded(KnowledgeChange::DELETE_DOCUMENT, (string) $row->name, (string) $document->name); inside $this->write(...), not after it (KnowledgeLibrary::deleteDocument)
    public function test_a_document_whose_record_cannot_be_inserted_is_not_deleted_the_base_is_as_it_was_and_nothing_is_recorded()
    {
        Carbon::setTestNow('2026-12-06 10:00:00');
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, 'Ann');
        [$a] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], 'Ann');
        $before = $this->libraryRows();
        Carbon::setTestNow('2026-12-06 10:05:00');
        KnowledgeChange::creating(fn () => throw new \RuntimeException('x'));

        try {
            $library->deleteDocument($a->getKey(), 'Bob');
            $this->fail('The delete did not fail with its record.');
        } catch (\RuntimeException $e) {
            $this->assertSame('x', $e->getMessage());
        }

        $this->assertSame($before, $this->libraryRows());
        $this->assertSame([], $this->changes());
    }

    public function test_a_document_or_a_base_that_is_not_there_is_missing()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);

        $this->assertSame('missing', $this->refusal(fn () => $library->deleteDocument(99))->reason);
        $this->assertSame('missing', $this->refusal(fn () => $library->saveDocument(99, 'a.txt', 'x', null, null))->reason);
        $this->assertSame('missing', $this->refusal(fn () => $library->addDocuments('none', [['name' => 'a.txt', 'text' => 'x']], null))->reason);
        $this->assertSame('missing', $this->refusal(fn () => $library->order('none', [], null, null))->reason);
    }

    public function test_a_document_asked_under_another_bases_name_is_missing_and_nothing_is_written()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $library->createBase('prices', null, null);
        $mine = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], 'Ada')[0];
        $library->addDocuments('prices', [['name' => 'p.txt', 'text' => 'y']], 'Ada');
        $stamp = $library->stamp($mine->fresh());
        $before = [DB::table('plexus_knowledge_bases')->orderBy('id')->get()->all(), DB::table('plexus_knowledge_documents')->orderBy('id')->get()->all()];

        foreach (['prices', 'FAQ', 'faq ', 'none', ''] as $other) {
            $this->assertSame('missing', $this->refusal(fn () => $library->saveDocument($mine->getKey(), 'a.txt', 'changed', $stamp, 'Bob', $other))->reason, $other);
            $this->assertSame('missing', $this->refusal(fn () => $library->deleteDocument($mine->getKey(), 'Bob', $other))->reason, $other);
        }

        $this->assertEquals($before, [DB::table('plexus_knowledge_bases')->orderBy('id')->get()->all(), DB::table('plexus_knowledge_documents')->orderBy('id')->get()->all()]);
    }

    public function test_a_document_asked_under_its_own_bases_name_or_none_is_saved_and_deleted_as_before()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        [$a, $b, $c] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y'], ['name' => 'c.txt', 'text' => 'z']], 'Ada');
        $stamp = $library->stamp($a->fresh());

        $own = $library->saveDocument($a->getKey(), 'a.txt', 'own', $stamp, 'Bob', 'faq');
        $none = $library->saveDocument($b->getKey(), 'b.txt', 'none', $library->stamp($b->fresh()), 'Bob');
        $library->deleteDocument($a->getKey(), null, 'faq');
        $library->deleteDocument($b->getKey());

        $this->assertSame('own', $own->text);
        $this->assertSame('none', $none->text);
        $this->assertSame(['c.txt'], $this->names('faq'));
        $this->assertSame('missing', $this->refusal(fn () => $library->deleteDocument($c->getKey(), null, 'prices'))->reason);
    }

    // Fails without: if ($stamp !== false && $stamp !== self::stamp($document)) { (KnowledgeLibrary::deleteDocument)
    public function test_a_document_deleted_with_the_stamp_read_before_it_was_saved_again_is_stale_and_kept()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', null, 'Ada');
        [$a] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], 'Ada');
        $read = $library->stamp($a->fresh());
        // Saved again in the second the page read: the stored second moves on, and the page's stamp is the older one.
        $library->saveDocument($a->getKey(), 'a.txt', 'changed', $read, 'Bob');
        $baseStamp = $library->stamp($base->fresh());

        $refusal = $this->refusal(fn () => $library->deleteDocument($a->getKey(), 'Cy', 'faq', $read));

        $this->assertSame(['stale', KnowledgeLibrary::STALE_DOCUMENT_DELETE], [$refusal->reason, $refusal->getMessage()]);
        $this->assertSame('This document has been saved since you opened it: read it again before you delete it.', KnowledgeLibrary::STALE_DOCUMENT_DELETE);
        $this->assertSame(['a.txt', 'b.txt'], $this->names('faq'));
        $this->assertSame([$baseStamp, 'Ada'], [$library->stamp($base->fresh()), $base->fresh()->author]);
        $this->assertSame('stale', $this->refusal(fn () => $library->deleteDocument($a->getKey(), 'Cy', 'faq', null))->reason);

        $library->deleteDocument($a->getKey(), 'Cy', 'faq', $library->stamp($a->fresh()));
        $this->assertSame(['b.txt'], $this->names('faq'));
    }

    // Fails without: $stamp !== false && in if ($stamp !== false && $stamp !== self::stamp($document)) { (KnowledgeLibrary::deleteDocument)
    public function test_a_document_deleted_with_no_stamp_is_deleted_whatever_was_saved_since()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        [$a] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null);
        $library->saveDocument($a->getKey(), 'a.txt', 'changed', $library->stamp($a->fresh()), 'Bob');

        $library->deleteDocument($a->getKey(), 'Cy', 'faq');

        $this->assertSame(['b.txt'], $this->names('faq'));
    }

    public function test_deleting_a_document_credits_the_base_to_the_one_who_deleted_it_as_it_moves_its_stamp()
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', null, 'Ada');
        $document = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], 'Ada')[0];
        $stamp = $library->stamp($base->fresh());

        $library->deleteDocument($document->getKey(), 'Di', 'faq');

        $this->assertSame('Di', $base->fresh()->author);
        $this->assertSame($stamp + 1, $library->stamp($base->fresh()));
    }

    public static function storedStamps(): array
    {
        return ['no time' => [null], 'a value that is no time' => ['not a time']];
    }

    #[DataProvider('storedStamps')]
    public function test_a_stamp_that_cannot_be_read_is_none_and_a_save_writes_over_it(?string $stored)
    {
        if ($stored !== null && config('database.connections.testing.driver') !== 'sqlite') {
            // MariaDB and MySQL refuse to store such a value in a timestamp column, so no row can hold it there.
            $this->markTestSkipped('Only SQLite stores a timestamp that is no time.');
        }
        Carbon::setTestNow('2026-12-03 10:00:00');
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', 'First.', null);
        DB::table('plexus_knowledge_bases')->where('id', $base->getKey())->update(['updated_at' => $stored]);

        $this->assertNull($library->stamp($base->fresh()));
        $library->describe('faq', 'Second.', null, 'Ada');

        $this->assertSame('Second.', $base->fresh()->description);
        $this->assertSame(Carbon::now()->getTimestamp(), $library->stamp($base->fresh()));
    }

    // A row whose stored name breaks the rule: renamed and deleted by its id

    /** A base whose stored name breaks the rule, as only a host's own code can make one, with two documents. */
    private function broken(string $name = 'Pricing & FAQ'): KnowledgeBase
    {
        return $this->base($name, [['a.txt', 'one'], ['b.txt', 'two']]);
    }

    // Fails without: KnowledgeLibrary::renameBase()
    public function test_a_base_whose_name_breaks_the_rule_is_renamed_by_its_id_credited_and_recorded_under_the_old_name()
    {
        Carbon::setTestNow('2026-12-08 10:00:00');
        $row = $this->broken();
        $read = KnowledgeLibrary::stamp($row->fresh());
        Carbon::setTestNow('2026-12-08 10:05:00');

        $renamed = (new KnowledgeLibrary)->renameBase((int) $row->getKey(), 'pricing-faq', $read, 'Ada');

        $this->assertInstanceOf(KnowledgeBase::class, $renamed);
        $this->assertSame(['pricing-faq', 'Ada'], [$renamed->name, $renamed->author]);
        $this->assertSame(['pricing-faq', 'Ada'], [$row->fresh()->name, $row->fresh()->author]);
        $this->assertSame(Carbon::now()->getTimestamp(), KnowledgeLibrary::stamp($row->fresh()));
        $this->assertGreaterThan($read, KnowledgeLibrary::stamp($row->fresh()));
        $this->assertSame(['a.txt', 'b.txt'], $this->names('pricing-faq'));
        $this->assertSame(2, KnowledgeDocument::query()->where('base_id', $row->getKey())->count());
        $this->assertNull((new KnowledgeLibrary)->base('Pricing & FAQ'));
        $this->assertSame([
            ['base' => 'Pricing & FAQ', 'document' => null, 'action' => 'rename_base', 'actor' => null, 'via' => 'code', 'at' => '2026-12-08T10:05:00+00:00'],
        ], $this->changes());
    }

    // Fails without: the 'fixed' refusal of renameBase()
    public function test_a_rename_by_id_of_a_row_that_keeps_the_rule_is_fixed_and_nothing_is_written()
    {
        $library = new KnowledgeLibrary;
        $row = $library->createBase('faq', null, null);
        $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x']], null);
        $before = $this->libraryRows();

        $refusal = $this->refusal(fn () => $library->renameBase((int) $row->getKey(), 'pricing', KnowledgeLibrary::stamp($row->fresh()), 'Ada'));

        $this->assertSame(['fixed', [], KnowledgeLibrary::NAME_FIXED], [$refusal->reason, $refusal->problems, $refusal->getMessage()]);
        $this->assertSame('A name that keeps the rule is fixed once the base is made: versions hold their copies under it.', KnowledgeLibrary::NAME_FIXED);
        $this->assertSame($before, $this->libraryRows());
        $this->assertSame([], $this->changes());
    }

    // Fails without: the order of the checks in renameBase()
    public function test_a_rename_refuses_in_its_order_missing_fixed_unsound_stale_taken()
    {
        $library = new KnowledgeLibrary;
        $library->createBase('faq', null, null);
        $keeping = $library->createBase('prices', null, null);
        $row = $this->broken();
        $id = (int) $row->getKey();
        $stamp = KnowledgeLibrary::stamp($row->fresh());
        $rule = KnowledgeLibrary::problemsOfBase(['name' => 'Bad Name']);
        $this->assertCount(1, $rule);
        $gone = $this->broken('Gone & Away');
        $goneId = (int) $gone->getKey();
        $gone->delete();
        $before = $this->libraryRows();

        $asked = fn (int $id, string $name, ?int $stamp) => $this->refusal(fn () => $library->renameBase($id, $name, $stamp, 'Ada'));
        $of = fn (KnowledgeRefused $refusal) => [$refusal->reason, $refusal->problems, $refusal->getMessage()];

        // Each case also carries what every refusal after it would say, so each swap of two checks is seen.
        $this->assertSame(['missing', ['gone' => 'base'], 'Not found.'], $of($asked($goneId, 'Bad Name', 1)));
        $this->assertSame(['fixed', [], KnowledgeLibrary::NAME_FIXED], $of($asked((int) $keeping->getKey(), 'Bad Name', 1)));
        $this->assertSame(['unsound', ['name' => $rule], 'The knowledge has problems.'], $of($asked($id, 'Bad Name', 1)));
        $this->assertSame(['unsound', ['name' => $rule], 'The knowledge has problems.'], $of($asked($id, 'Bad Name', $stamp)));
        $this->assertSame(['stale', [], KnowledgeLibrary::STALE_BASE], $of($asked($id, 'faq', 1)));
        $this->assertSame(['stale', [], KnowledgeLibrary::STALE_BASE], $of($asked($id, 'pricing-faq', null)));
        $this->assertSame(['taken', [], KnowledgeLibrary::BASE_TAKEN], $of($asked($id, 'faq', $stamp)));

        $this->assertSame($before, $this->libraryRows());
        $this->assertSame([], $this->changes());
    }

    // Fails without: KnowledgeLibrary::deleteBaseById()
    public function test_a_base_whose_name_breaks_the_rule_is_deleted_by_its_id_with_its_documents_and_recorded()
    {
        $library = new KnowledgeLibrary;
        $keeping = $library->createBase('faq', null, null);
        $library->addDocuments('faq', [['name' => 'k.txt', 'text' => 'kept']], null);
        $none = $this->broken('Pricing & FAQ');
        $latest = $this->broken('Opening Hours');
        $older = $this->broken('UPPER');
        $readLatest = $this->latest('Opening Hours');
        $readOlder = $this->latest('UPPER');
        $this->assertNotNull($readOlder);

        $stale = $this->refusal(fn () => $library->deleteBaseById((int) $older->getKey(), $readOlder - 1));
        $this->assertSame(['stale', KnowledgeLibrary::STALE_BASE_DELETE], [$stale->reason, $stale->getMessage()]);
        $this->assertNotNull($older->fresh());
        $this->assertSame(2, KnowledgeDocument::query()->where('base_id', $older->getKey())->count());
        $this->assertSame([], $this->changes());

        $library->deleteBaseById((int) $none->getKey(), false);
        $library->deleteBaseById((int) $latest->getKey(), $readLatest);
        $this->assertNull($none->fresh());
        $this->assertNull($latest->fresh());
        $this->assertSame(0, KnowledgeDocument::query()->whereIn('base_id', [$none->getKey(), $latest->getKey()])->count());
        $this->assertNotNull($older->fresh());
        $this->assertNotNull($keeping->fresh());
        $this->assertSame(['k.txt'], $this->names('faq'));
        $this->assertSame(2, KnowledgeDocument::query()->where('base_id', $older->getKey())->count());
        $this->assertSame([
            ['base' => 'Pricing & FAQ', 'document' => null, 'action' => 'delete_base', 'actor' => null, 'via' => 'code'],
            ['base' => 'Opening Hours', 'document' => null, 'action' => 'delete_base', 'actor' => null, 'via' => 'code'],
        ], array_map(fn (array $change) => array_diff_key($change, ['at' => true]), $this->changes()));
    }

    // Fails without: the catch of UniqueConstraintViolationException in renameBase()
    public function test_a_rename_to_a_name_the_index_holds_under_another_case_is_taken_and_records_nothing()
    {
        if (! in_array(config('database.connections.testing.driver'), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Only MariaDB and MySQL compare names without case (utf8mb4_unicode_ci), so only there does the unique index hold what a byte comparison does not find.');
        }
        $library = new KnowledgeLibrary;
        $row = $this->broken();
        $read = KnowledgeLibrary::stamp($row->fresh());
        // By query: a row stored as Faq, which lockedBase('faq') does not find by its bytes and the index refuses beside faq.
        DB::table('plexus_knowledge_bases')->insert(['name' => 'Faq', 'created_at' => now(), 'updated_at' => now()]);
        $before = $this->libraryRows();

        $refusal = $this->refusal(fn () => $library->renameBase((int) $row->getKey(), 'faq', $read, 'Ada'));

        $this->assertSame(['taken', [], KnowledgeLibrary::BASE_TAKEN], [$refusal->reason, $refusal->problems, $refusal->getMessage()]);
        $this->assertSame($before, $this->libraryRows());
        $this->assertSame([], $this->changes());
    }

    // Fails without: the 'fixed' refusal of deleteBaseById()
    public function test_a_delete_by_id_of_a_row_another_renamed_meanwhile_is_fixed_and_a_rename_of_a_row_another_deleted_is_missing()
    {
        $library = new KnowledgeLibrary;
        $row = $this->broken();
        $id = (int) $row->getKey();
        $stamp = KnowledgeLibrary::stamp($row->fresh());

        // The page read the base under its old name; another renamed it.
        $library->renameBase($id, 'pricing-faq', $stamp, 'Bob');
        $before = $this->libraryRows();
        $delete = $this->refusal(fn () => $library->deleteBaseById($id));
        $again = $this->refusal(fn () => $library->renameBase($id, 'faq-pricing', KnowledgeLibrary::stamp($row->fresh()), 'Ada'));

        $this->assertSame(['fixed', [], KnowledgeLibrary::NAME_FIXED], [$delete->reason, $delete->problems, $delete->getMessage()]);
        $this->assertSame('fixed', $again->reason);
        $this->assertSame('fixed', $this->refusal(fn () => $library->deleteBaseById($id, 1))->reason, 'Fixed is said before stale.');
        $this->assertSame($before, $this->libraryRows());
        $this->assertSame(['a.txt', 'b.txt'], $this->names('pricing-faq'));

        // The page read it too; another deleted it.
        $other = $this->broken('Pricing & Hours');
        $otherId = (int) $other->getKey();
        $read = KnowledgeLibrary::stamp($other->fresh());
        $library->deleteBaseById($otherId);
        $gone = $this->refusal(fn () => $library->renameBase($otherId, 'pricing-hours', $read, 'Ada'));
        $deleted = $this->refusal(fn () => $library->deleteBaseById($otherId));

        $this->assertSame(['missing', ['gone' => 'base']], [$gone->reason, $gone->problems]);
        $this->assertSame(['missing', ['gone' => 'base']], [$deleted->reason, $deleted->problems]);
        $this->assertSame(['rename_base', 'delete_base'], array_column($this->changes(), 'action'));
    }

    // A pin: a copy is held by name, and the rename changes no version; tried by renaming the version's key too.
    public function test_a_version_holding_a_copy_under_the_old_name_reads_it_as_no_longer_in_the_library()
    {
        $library = new KnowledgeLibrary;
        $row = $this->broken();
        $flow = Flow::create(['slug' => 'f', 'name' => 'F']);
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.chat'], ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'x', 'knowledge' => ['Pricing & FAQ']]]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->app->make(Registry::class));
        $version = Version::draft($flow, $graph, ['Pricing & FAQ' => $library->copy('Pricing & FAQ')]);
        $this->assertSame(['behind' => [], 'gone' => []], $version->againstLibrary(new KnowledgeLibrary));
        $held = $version->fresh()->knowledge;

        $library->renameBase((int) $row->getKey(), 'pricing-faq', KnowledgeLibrary::stamp($row->fresh()), null);

        $this->assertSame(['behind' => [], 'gone' => ['Pricing & FAQ']], $version->fresh()->againstLibrary(new KnowledgeLibrary));
        $this->assertSame($held, $version->fresh()->knowledge);
    }

    // Fails without: stamp: and latest: in readBases()
    public function test_the_list_carries_each_bases_own_stamp_and_latest_stamp()
    {
        Carbon::setTestNow('2026-12-08 10:00:00');
        $this->base('faq', [['a.txt', 'one']]);
        $this->base('empty');
        Carbon::setTestNow('2026-12-08 10:05:00');
        $this->base('prices', [['p.txt', 'two']]);
        Carbon::setTestNow('2026-12-08 10:09:00');
        $document = KnowledgeDocument::query()->where('name', 'a.txt')->sole();
        (new KnowledgeLibrary)->saveDocument((int) $document->getKey(), 'a.txt', 'new', KnowledgeLibrary::stamp($document), null);

        $bases = (new KnowledgeLibrary)->bases();

        $this->assertSame(['empty', 'faq', 'prices'], array_map(fn (LibraryBase $base) => $base->name, $bases));
        foreach ($bases as $base) {
            $found = (new KnowledgeLibrary)->base($base->name);
            $this->assertSame($found['stamp'], $base->stamp, $base->name);
            $this->assertSame($this->latest($base->name), $base->latest, $base->name);
            $this->assertSame($found['stamp'], $found['base']->stamp, $base->name);
            $this->assertSame($base->latest, $found['base']->latest, $base->name);
        }
        $this->assertGreaterThan($bases[1]->stamp, $bases[1]->latest, 'A document saved moves the latest and not the base\'s own.');
    }

    // A pin: only the two deletes and renameBase() record; tried by calling recorded() in saveDocument().
    public function test_the_writes_that_recorded_nothing_still_record_nothing_and_a_documents_delete_one_row()
    {
        $library = new KnowledgeLibrary;
        $base = $library->createBase('faq', null, null);
        $library->describe('faq', 'Opening hours.', KnowledgeLibrary::stamp($base->fresh()), 'Ada');
        [$a, $b] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], 'Ada');
        $library->saveDocument((int) $a->getKey(), 'a.txt', 'new', KnowledgeLibrary::stamp($a->fresh()), 'Ada');
        $library->order('faq', [(int) $b->getKey(), (int) $a->getKey()], KnowledgeLibrary::stamp($base->fresh()), 'Ada');

        $this->assertSame([], $this->changes());

        $library->deleteDocument((int) $a->getKey());

        $this->assertSame([['base' => 'faq', 'document' => 'a.txt', 'action' => 'delete_document', 'actor' => null, 'via' => 'code']], array_map(fn (array $change) => array_diff_key($change, ['at' => true]), $this->changes()));
    }
}
