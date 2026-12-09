<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\WatchesTheLibrary;
use NeuroMomentum\Plexus\Tests\Support\WithoutKnowledgeMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** What a version holds of the library: which bases are its, what a save takes and leaves out, and where a copy stands. */
class VersionKnowledgeTest extends TestCase
{
    use RefreshDatabase;
    use WatchesTheLibrary;
    use WithoutKnowledgeMigration;

    private const OLD = [['name' => 'a.md', 'text' => 'old']];

    private function library(string $name, array $documents = [['a.md', 'one'], ['b.md', 'two']]): KnowledgeBase
    {
        $base = KnowledgeBase::create(['name' => $name]);
        foreach ($documents as $position => [$title, $text]) {
            KnowledgeDocument::create(['base_id' => $base->getKey(), 'position' => $position, 'name' => $title, 'text' => $text, 'bytes' => strlen($text)]);
        }

        return $base;
    }

    /** A graph whose agent names the given bases. */
    private function graph(array $names = []): Graph
    {
        return Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.chat'], ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'x', 'knowledge' => $names]]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->app->make(Registry::class));
    }

    private function nodes(array ...$configs): array
    {
        $nodes = [];
        foreach ($configs as $i => [$type, $config]) {
            $nodes[] = ['id' => "n{$i}", 'type' => $type, 'config' => $config];
        }

        return $nodes;
    }

    /** A version holding the knowledge given as it is, the graph naming what is held. */
    private function version(array $knowledge): Version
    {
        $flow = Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']);

        return Version::draft($flow, $this->graph(array_map('strval', array_keys($knowledge))), $knowledge);
    }

    private function held(array $documents = self::OLD, array $more = []): array
    {
        return ['driver' => 'in_context', 'library' => true, 'documents' => $documents] + $more;
    }

    /** @return list<string> each query on the library's tables the callback makes, by SQL or by bindings */
    private function ofLibrary(callable $callback): array
    {
        return $this->queriesOnTheLibrary($callback);
    }

    public function test_the_watch_on_the_library_hears_a_table_named_in_the_text_of_a_query_and_one_named_in_its_bindings()
    {
        // On this Laravel a question of the schema names the table in the text; a query may name it in a binding alone.
        $inText = $this->ofLibrary(fn () => Schema::hasTable('plexus_knowledge_bases'));
        $inBinding = $this->ofLibrary(fn () => DB::select('select ?', ['plexus_knowledge_documents']));

        $this->assertNotSame([], $inText);
        $this->assertNotSame([], $inBinding);
        $this->assertSame([], $this->ofLibrary(fn () => DB::select('select ?', ['elsewhere'])));
    }

    // What is a library base.

    public static function bases(): array
    {
        return [
            'true' => [['library' => true, 'documents' => []], true],
            'one' => [['library' => 1], false],
            'text' => [['library' => 'true'], false],
            'false' => [['library' => false], false],
            'absent' => [['documents' => []], false],
            'a source beside it' => [['library' => true, 'source' => 'site'], false],
            'an empty source beside it' => [['library' => true, 'source' => ''], true],
            'a string' => ['text', false],
            'null' => [null, false],
            'a list' => [[true], false],
        ];
    }

    #[DataProvider('bases')]
    public function test_a_base_is_the_librarys_when_its_key_is_exactly_true_and_it_names_no_source(mixed $base, bool $expected)
    {
        $this->assertSame($expected, Version::fromLibrary($base));
    }

    public function test_the_knowledge_named_is_that_of_every_node_that_lists_it_each_once_sorted()
    {
        $nodes = $this->nodes(
            ['agent', ['knowledge' => ['b', 'a']]],
            ['classify', ['knowledge' => ['a', 'c']]],
            ['judge', ['knowledge' => ['d']]],
            ['tool', ['knowledge' => ['e']]],
        );

        // As unknownKnowledge() reads them: a host's node type whose form offers knowledge names a base too.
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], Version::knowledgeNamed($nodes));
    }

    public function test_the_knowledge_named_reads_what_is_stored_and_throws_nothing()
    {
        $nodes = [
            ['id' => 'a', 'type' => 'agent', 'config' => ['knowledge' => 'faq']],
            ['id' => 'b', 'type' => 'agent', 'config' => ['knowledge' => ['faq', 12, null, ['x'], 'prices']]],
            ['id' => 'c', 'type' => 'agent', 'config' => 'text'],
            'a node that is a string',
            ['id' => 'd', 'type' => ['agent'], 'config' => ['knowledge' => ['x']]],
            ['id' => 'e', 'config' => ['knowledge' => ['y']]],
            ['type' => 'agent', 'config' => ['knowledge' => ['no-id']]],
            ['id' => 7, 'type' => 'agent', 'config' => ['knowledge' => ['int-id']]],
        ];

        // A node's type is no matter, as for unknownKnowledge(); a node with no string id is passed over, as there.
        $this->assertSame(['faq', 'prices', 'x', 'y'], Version::knowledgeNamed($nodes));
        $this->assertSame([], Version::knowledgeNamed([]));
    }

    // What a save holds.

    public function test_a_name_neither_held_nor_in_the_library_is_not_taken_and_the_check_still_says_so()
    {
        $nodes = $this->nodes(['agent', ['knowledge' => ['faq', 'site']]]);
        $from = $this->version(['site' => ['driver' => 'in_context', 'documents' => self::OLD]]);

        $knowledge = Version::knowledgeFor($nodes, new KnowledgeLibrary, $from);

        $this->assertSame($from->knowledge, $knowledge);
        $this->assertSame(['n0' => ['knowledge "faq" is not in this version.']], Version::unknownKnowledge($nodes, array_keys($knowledge)));
    }

    public function test_a_base_of_the_library_is_taken_as_the_library_gives_it()
    {
        $this->library('faq');
        $library = new KnowledgeLibrary;

        $knowledge = Version::knowledgeFor($this->nodes(['agent', ['knowledge' => ['faq']]]), $library, null);

        $this->assertSame(['faq' => $library->copy('faq')], $knowledge);
        $this->assertSame([['name' => 'a.md', 'text' => 'one'], ['name' => 'b.md', 'text' => 'two']], $knowledge['faq']['documents']);
        $this->assertTrue($knowledge['faq']['library']);
    }

    public function test_a_base_of_the_library_with_no_document_is_not_taken()
    {
        $this->library('empty', []);

        $this->assertSame([], Version::knowledgeFor($this->nodes(['agent', ['knowledge' => ['empty']]]), new KnowledgeLibrary, null));
    }

    public function test_a_base_held_and_named_is_kept_as_held_and_the_library_is_not_asked()
    {
        $this->library('faq');
        $from = $this->version(['faq' => $this->held()]);

        $sql = $this->ofLibrary(function () use ($from, &$knowledge) {
            $knowledge = Version::knowledgeFor($this->nodes(['agent', ['knowledge' => ['faq']]]), new KnowledgeLibrary, $from);
        });

        $this->assertSame($from->knowledge, $knowledge);
        $this->assertSame([], $sql);
    }

    public function test_a_library_base_no_node_names_is_left_out_and_one_a_judge_names_is_kept()
    {
        $from = $this->version(['faq' => $this->held(), 'prices' => $this->held()]);

        $this->assertSame([], Version::knowledgeFor($this->nodes(['agent', ['knowledge' => []]]), new KnowledgeLibrary, $from));

        $kept = Version::knowledgeFor($this->nodes(['judge', ['knowledge' => ['faq']]]), new KnowledgeLibrary, $from);
        $this->assertSame(['faq' => $from->knowledge['faq']], $kept);
    }

    public function test_a_base_that_names_a_source_is_not_the_librarys_though_the_library_holds_its_name()
    {
        $this->library('site');
        $site = ['driver' => 'in_context', 'source' => 'site', 'documents' => self::OLD];
        $from = $this->version(['site' => $site]);

        $sql = $this->ofLibrary(function () use ($from, &$named, &$unnamed) {
            $named = Version::knowledgeFor($this->nodes(['agent', ['knowledge' => ['site']]]), new KnowledgeLibrary, $from);
            $unnamed = Version::knowledgeFor($this->nodes(['agent', ['knowledge' => []]]), new KnowledgeLibrary, $from);
        });

        $this->assertSame($from->knowledge, $named);
        $this->assertSame($from->knowledge, $unnamed);
        $this->assertSame([], $sql);
    }

    public function test_a_base_with_a_source_and_the_key_or_with_a_key_that_is_not_true_is_never_left_out()
    {
        $both = $this->held(self::OLD, ['source' => 'site']);
        $one = ['driver' => 'in_context', 'library' => 1, 'documents' => self::OLD];
        $from = $this->version(['both' => $both, 'one' => $one]);

        $this->assertSame($from->knowledge, Version::knowledgeFor($this->nodes(['agent', ['knowledge' => []]]), new KnowledgeLibrary, $from));
    }

    public function test_a_version_with_no_library_base_is_saved_as_it_was_and_asks_nothing_even_without_the_tables()
    {
        $from = $this->version(['site' => ['driver' => 'in_context', 'documents' => self::OLD]]);
        $nodes = $this->nodes(['agent', ['knowledge' => ['site']]]);

        $sql = $this->ofLibrary(function () use ($from, $nodes, &$knowledge) {
            $knowledge = Version::knowledgeFor($nodes, new KnowledgeLibrary, $from);
        });
        $this->assertSame($from->knowledge, $knowledge);
        $this->assertSame([], $sql);
        $this->assertArrayNotHasKey('library', $knowledge['site']);

        $this->withoutKnowledgeMigration(function () use ($from, $nodes) {
            $this->assertSame($from->knowledge, Version::knowledgeFor($nodes, new KnowledgeLibrary, $from));
        });
    }

    public function test_without_a_version_to_save_from_only_the_library_gives()
    {
        $this->library('faq');
        $named = $this->nodes(['agent', ['knowledge' => ['faq', 'other']]]);

        $this->assertSame(['faq'], array_keys(Version::knowledgeFor($named, new KnowledgeLibrary, null)));
        $this->assertSame([], Version::knowledgeFor($this->nodes(['agent', ['knowledge' => []]]), new KnowledgeLibrary));
    }

    public function test_knowledge_stored_as_a_string_is_none_and_a_name_of_digits_is_compared_as_a_string()
    {
        $this->library('faq');
        $from = $this->version(['faq' => $this->held()]);
        Version::query()->whereKey($from->getKey())->toBase()->update(['knowledge' => json_encode('text')]);

        $this->assertSame(['faq'], array_keys(Version::knowledgeFor($this->nodes(['agent', ['knowledge' => ['faq']]]), new KnowledgeLibrary, $from->fresh())));

        $this->library('12');
        $digits = $this->version(['12' => $this->held()]);
        $sql = $this->ofLibrary(function () use ($digits, &$knowledge) {
            $knowledge = Version::knowledgeFor($this->nodes(['agent', ['knowledge' => ['12']]]), new KnowledgeLibrary, $digits);
        });
        $this->assertSame($digits->knowledge, $knowledge);
        $this->assertSame([], $sql);
    }

    public function test_the_names_a_save_would_hold_are_those_of_what_it_holds()
    {
        $this->library('faq');
        $this->library('empty', []);
        $this->library('12');
        $library = new KnowledgeLibrary;
        $site = ['driver' => 'in_context', 'documents' => self::OLD];
        $held = $this->version(['faq' => $this->held(), 'prices' => $this->held(), 'site' => $site, 'both' => $this->held(self::OLD, ['source' => 'site'])]);
        $cases = [
            'nothing named, nothing held' => [$this->nodes(['agent', ['knowledge' => []]]), null],
            'a library base taken' => [$this->nodes(['agent', ['knowledge' => ['faq', 'other']]]), null],
            'a base without a document' => [$this->nodes(['agent', ['knowledge' => ['empty']]]), null],
            'a name of digits' => [$this->nodes(['judge', ['knowledge' => ['12']]]), null],
            'held and named' => [$this->nodes(['agent', ['knowledge' => ['faq', 'site']]]), $held],
            'held and unnamed, the library\'s left out' => [$this->nodes(['agent', ['knowledge' => ['site']]]), $held],
            'a name taken beside what is held' => [$this->nodes(['agent', ['knowledge' => ['12', 'faq']]]), $held],
            'a node of another type' => [$this->nodes(['tool', ['knowledge' => ['faq']]]), $held],
        ];

        foreach ($cases as $case => [$nodes, $from]) {
            $names = array_map('strval', array_keys(Version::knowledgeFor($nodes, $library, $from)));
            $learned = Version::knowledgeNamesFor($nodes, $library, $from);

            sort($names, SORT_STRING);
            sort($learned, SORT_STRING);
            $this->assertSame($names, $learned, $case);
        }
    }

    public function test_the_names_are_learned_without_a_text()
    {
        $this->library('faq');

        $sql = $this->ofLibrary(fn () => Version::knowledgeNamesFor($this->nodes(['agent', ['knowledge' => ['faq']]]), new KnowledgeLibrary, null));

        $this->assertNotSame([], $sql);
        foreach ($sql as $query) {
            $this->assertDoesNotMatchRegularExpression('/\btext\b/', $query);
        }
    }

    public function test_a_library_base_under_a_name_of_digits_is_left_out_when_no_node_names_it_and_kept_when_one_does()
    {
        // PHP makes the key "2024" an integer: the name is compared as a string on both sides.
        $from = $this->version(['2024' => $this->held()]);

        $this->assertSame([], Version::knowledgeFor($this->nodes(['agent', ['knowledge' => []]]), new KnowledgeLibrary, $from));
        $this->assertSame([], Version::knowledgeNamesFor($this->nodes(['agent', ['knowledge' => ['faq']]]), new KnowledgeLibrary, $from));

        $kept = Version::knowledgeFor($this->nodes(['agent', ['knowledge' => ['2024']]]), new KnowledgeLibrary, $from);
        $this->assertSame($from->knowledge, $kept);
        $this->assertSame(['2024'], Version::knowledgeNamesFor($this->nodes(['agent', ['knowledge' => ['2024']]]), new KnowledgeLibrary, $from));
    }

    // Where a copy stands.

    public function test_the_same_documents_are_in_neither_behind_nor_gone()
    {
        $this->library('faq');
        $version = $this->version(['faq' => $this->held([['name' => 'a.md', 'text' => 'one'], ['name' => 'b.md', 'text' => 'two']])]);

        $this->assertSame(['behind' => [], 'gone' => []], $version->againstLibrary(new KnowledgeLibrary));
    }

    public static function moved(): array
    {
        return [
            'another text' => [[['name' => 'a.md', 'text' => 'one!'], ['name' => 'b.md', 'text' => 'two']]],
            'a document added' => [[['name' => 'a.md', 'text' => 'one'], ['name' => 'b.md', 'text' => 'two'], ['name' => 'c.md', 'text' => 'three']]],
            'a document removed' => [[['name' => 'a.md', 'text' => 'one']]],
            'another order' => [[['name' => 'b.md', 'text' => 'two'], ['name' => 'a.md', 'text' => 'one']]],
            'a string' => ['text'],
            'an integer name' => [[['name' => 1, 'text' => 'one'], ['name' => 'b.md', 'text' => 'two']]],
        ];
    }

    #[DataProvider('moved')]
    public function test_a_copy_that_differs_from_the_library_is_behind(mixed $held)
    {
        $this->library('faq');
        $version = $this->version(['faq' => ['driver' => 'in_context', 'library' => true, 'documents' => $held]]);

        $this->assertSame(['behind' => ['faq'], 'gone' => []], $version->againstLibrary(new KnowledgeLibrary));
    }

    public function test_a_base_deleted_or_emptied_is_gone()
    {
        $faq = $this->library('faq');
        $version = $this->version(['faq' => $this->held(), 'prices' => $this->held()]);
        $this->library('prices');
        $library = $this->app->make(KnowledgeLibrary::class);

        $library->deleteBase('faq');
        KnowledgeDocument::query()->delete();

        $this->assertSame(['behind' => [], 'gone' => ['faq', 'prices']], $version->againstLibrary(new KnowledgeLibrary));
        $this->assertNull($faq->fresh());
    }

    public function test_a_base_made_again_with_other_documents_is_behind()
    {
        $this->library('faq');
        $version = $this->version(['faq' => $this->held([['name' => 'a.md', 'text' => 'one'], ['name' => 'b.md', 'text' => 'two']])]);
        $library = new KnowledgeLibrary;
        $library->deleteBase('faq');
        $this->library('faq', [['a.md', 'one'], ['b.md', 'again']]);

        $this->assertSame(['behind' => ['faq'], 'gone' => []], $version->againstLibrary(new KnowledgeLibrary));
    }

    public function test_a_base_without_the_key_is_in_neither_though_the_library_holds_its_name()
    {
        $this->library('site');
        $version = $this->version(['site' => ['driver' => 'in_context', 'source' => 'site', 'documents' => self::OLD]]);

        $sql = $this->ofLibrary(function () use ($version, &$against) {
            $against = $version->againstLibrary(new KnowledgeLibrary);
        });

        $this->assertSame(['behind' => [], 'gone' => []], $against);
        $this->assertSame([], $sql);
    }

    public function test_bases_come_sorted_by_name()
    {
        $this->library('b');
        $this->library('a');
        $version = $this->version(['b' => $this->held(), 'a' => $this->held(), '10' => $this->held(), 'z' => $this->held()]);

        $this->assertSame(['behind' => ['a', 'b'], 'gone' => ['10', 'z']], $version->againstLibrary(new KnowledgeLibrary));
    }

    public function test_without_the_tables_every_library_base_is_gone_and_nothing_is_thrown()
    {
        $version = $this->version(['faq' => $this->held()]);

        $this->withoutKnowledgeMigration(function () use ($version) {
            $this->assertSame(['behind' => [], 'gone' => ['faq']], $version->againstLibrary(new KnowledgeLibrary));
        });
    }

    public function test_a_version_with_no_library_base_asks_nothing()
    {
        $version = $this->version(['site' => ['driver' => 'in_context', 'documents' => self::OLD]]);

        $sql = $this->ofLibrary(fn () => $version->againstLibrary(new KnowledgeLibrary));

        $this->assertSame([], $sql);
    }

    public function test_knowledge_stored_as_a_string_stands_nowhere()
    {
        $version = $this->version(['faq' => $this->held()]);
        Version::query()->whereKey($version->getKey())->toBase()->update(['knowledge' => json_encode('text')]);

        $this->assertSame(['behind' => [], 'gone' => []], $version->fresh()->againstLibrary(new KnowledgeLibrary));
    }

    public static function phrases(): array
    {
        return [
            'one source' => [1, false, 'as their source gives them now'],
            'sources' => [2, false, 'as their sources give them now'],
            'the library' => [0, true, 'as the library holds them now'],
            'one source and the library' => [1, true, 'as their source gives and the library holds them now'],
            'sources and the library' => [3, true, 'as their sources give and the library holds them now'],
        ];
    }

    #[DataProvider('phrases')]
    public function test_the_phrase_of_a_press_says_who_gives_the_documents(int $sources, bool $library, string $phrase)
    {
        $this->assertSame($phrase, Version::asNow($sources, $library));
    }
}
