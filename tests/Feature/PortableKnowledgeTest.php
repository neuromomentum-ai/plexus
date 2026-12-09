<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\WatchesTheLibrary;
use NeuroMomentum\Plexus\Tests\Support\WithoutKnowledgeMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** What the flow file does with a knowledge base that is the library's: the key `library`, carried or asked for. */
class PortableKnowledgeTest extends TestCase
{
    use RefreshDatabase;
    use WatchesTheLibrary;
    use WithoutKnowledgeMigration;

    private function portable(): Portable
    {
        return $this->app->make(Portable::class);
    }

    private function documents(string $text = 'Open nine to five.'): array
    {
        return [['name' => 'Hours.txt', 'text' => $text]];
    }

    /** decide.json with the entries given added to its knowledge (its agent names "site", which it keeps). */
    private function file(array $entries = []): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['knowledge'] += $entries;
        unset($file['hash']);

        return $file;
    }

    private function problems(array $file): array
    {
        try {
            $this->portable()->import($file);
        } catch (InvalidGraph $error) {
            return $error->problems();
        }
        $this->fail('The import should have been refused.');
    }

    /** @return list<string> the SQL of every query run while the callback runs */
    private function inLibrary(string $name, array $documents): void
    {
        $library = new KnowledgeLibrary;
        $library->createBase($name, null, null);
        $library->addDocuments($name, $documents, null);
    }

    public function test_a_base_that_carries_its_documents_and_the_key_is_held_as_the_file_has_it_and_the_library_is_not_read()
    {
        $this->inLibrary('faq', $this->documents('The library says otherwise.'));
        $file = $this->file(['faq' => ['driver' => 'in_context', 'library' => true, 'documents' => $this->documents()]]);

        $version = null;
        $sql = $this->queriesOnTheLibrary(function () use (&$version, $file) {
            $version = $this->portable()->import($file);
        });

        $this->assertSame(['documents' => $this->documents(), 'driver' => 'in_context', 'library' => true], $version->knowledge['faq']);
        $this->assertSame([], $sql);
    }

    public function test_a_base_that_carries_its_documents_needs_no_tables_of_the_library()
    {
        $file = $this->file(['faq' => ['driver' => 'in_context', 'library' => true, 'documents' => $this->documents()]]);

        $version = $this->withoutKnowledgeMigration(fn () => $this->portable()->import($file));

        $this->assertSame($this->documents(), $version->knowledge['faq']['documents']);
    }

    public function test_an_entry_without_the_key_never_asks_the_library()
    {
        $file = $this->file(['plain' => ['driver' => 'in_context', 'source' => 'unused', 'documents' => $this->documents()]]);

        $sql = $this->queriesOnTheLibrary(fn () => $this->portable()->import($file));
        $this->assertSame([], $sql);

        $this->withoutKnowledgeMigration(function () use ($file) {
            $file['flow']['slug'] = 'elsewhere';
            $version = $this->portable()->import($file);
            $this->assertArrayNotHasKey('library', $version->knowledge['plain']);
        });
    }

    public function test_a_base_with_the_key_and_no_documents_takes_the_librarys_with_the_key()
    {
        $this->inLibrary('faq', $this->documents());

        $version = $this->portable()->import($this->file(['faq' => ['driver' => 'in_context', 'library' => true]]));

        $this->assertSame(['documents' => $this->documents(), 'driver' => 'in_context', 'library' => true], $version->knowledge['faq']);
    }

    public function test_a_base_the_library_does_not_hold_or_holds_empty_is_refused_and_nothing_is_stored()
    {
        $file = $this->file(['faq' => ['driver' => 'in_context', 'library' => true]]);
        $sentence = 'knowledge "faq": the library has no documents under that name';

        $this->assertContains($sentence, $this->problems($file));

        (new KnowledgeLibrary)->createBase('faq', null, null);
        $this->assertContains($sentence, $this->problems($file));

        $this->assertSame(0, Flow::count());
        $this->assertSame(0, Version::count());
    }

    public function test_a_library_that_is_not_true_is_refused()
    {
        foreach ([false, 1, 'yes', 'true', null, []] as $value) {
            $file = $this->file(['faq' => ['driver' => 'in_context', 'library' => $value, 'documents' => $this->documents()]]);

            $this->assertContains('knowledge "faq": library must be true', $this->problems($file), var_export($value, true));
        }
        $this->assertSame(0, Version::count());
    }

    public static function withAndWithoutDocuments(): array
    {
        return ['with documents' => [true], 'without documents' => [false]];
    }

    #[DataProvider('withAndWithoutDocuments')]
    public function test_a_library_beside_a_source_is_refused_and_the_source_is_never_asked(bool $carries)
    {
        $asked = [];
        $this->app->make(Registry::class)->source('news', function () use (&$asked) {
            $asked[] = 'news';

            return $this->documents();
        });
        $entry = ['driver' => 'in_context', 'library' => true, 'source' => 'news'] + ($carries ? ['documents' => $this->documents()] : []);

        $problems = $this->problems($this->file(['faq' => $entry]));

        $this->assertContains('knowledge "faq" names a source and the library: a base is one or the other', $problems);
        $this->assertSame([], $asked);
    }

    public function test_a_source_document_that_is_not_utf8_is_refused_as_unreadable()
    {
        // Fails without: a Latin-1 text passes areDocuments and the import goes on to a json_encode failure (a 500), not a refusal.
        $this->app->make(Registry::class)->source('latin', fn () => [['name' => 'Hours.txt', 'text' => "caf\xE9"]]);

        $problems = $this->problems($this->file(['faq' => ['driver' => 'in_context', 'source' => 'latin']]));

        $this->assertContains('knowledge "faq": documents must be a list of objects with a string name and text', $problems);
        $this->assertSame(0, Version::count());
    }

    public static function emptySources(): array
    {
        return ['a null source' => [null], 'an empty source' => ['']];
    }

    #[DataProvider('emptySources')]
    public function test_a_library_beside_a_source_that_is_null_or_empty_is_refused_as_beside_any_source(mixed $source)
    {
        // As built: the key's presence is what is refused, not a source that names something.
        $entry = ['driver' => 'in_context', 'library' => true, 'source' => $source, 'documents' => $this->documents()];

        $problems = $this->problems($this->file(['faq' => $entry]));

        $this->assertContains('knowledge "faq" names a source and the library: a base is one or the other', $problems);
        $this->assertSame(0, Version::count());
    }

    public function test_the_hash_of_a_file_over_a_carried_library_base_verifies_and_an_edited_text_does_not()
    {
        $file = $this->file(['faq' => ['driver' => 'in_context', 'library' => true, 'documents' => $this->documents()]]);
        $held = $this->portable()->import($file);
        $hashed = $this->portable()->export($held);
        $this->assertTrue($held->is($this->portable()->import($hashed)));

        $hashed['version']['knowledge']['faq']['documents'][0]['text'] = 'Open ten to four.';

        $this->assertSame(["The file's hash is not its content's."], $this->problems($hashed));
    }

    public function test_an_export_carries_the_key_and_the_documents_and_its_import_is_the_same_version()
    {
        $file = $this->file(['faq' => ['driver' => 'in_context', 'library' => true, 'documents' => $this->documents()]]);
        $version = $this->portable()->import($file);

        $exported = $this->portable()->export($version);

        $this->assertSame(['documents' => $this->documents(), 'driver' => 'in_context', 'library' => true], $exported['version']['knowledge']['faq']);
        $this->assertTrue($version->is($this->portable()->import(json_decode(json_encode($exported), true))));
    }

    public function test_an_export_of_a_version_without_a_library_base_has_no_key_library_anywhere()
    {
        $version = $this->portable()->import($this->file());

        $this->assertStringNotContainsString('"library"', json_encode($this->portable()->export($version)));
    }

    public function test_the_graph_in_a_test_is_the_one_the_registry_reads()
    {
        // A guard of the helper: the file used above is a file this package imports without the key.
        $file = $this->file();
        $this->assertInstanceOf(Graph::class, Graph::fromArray($file['version']['graph'], $this->app->make(Registry::class)));
    }
}
