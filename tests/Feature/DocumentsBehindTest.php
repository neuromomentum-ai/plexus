<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Exceptions\SourceUnreadable;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Sources;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A version's documents against what their source gives now, and the draft made with what it gives. */
class DocumentsBehindTest extends TestCase
{
    use RefreshDatabase;

    private Registry $registry;

    /** What the `site` source gives, and how often it was asked. */
    private mixed $given = [['name' => 'a.md', 'text' => 'one'], ['name' => 'b.md', 'text' => 'two']];

    private int $asked = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
        $this->registry->source('site', function () {
            $this->asked++;

            return $this->given;
        });
    }

    private function graph(string $text = 'hi', ?array $positions = null): Graph
    {
        $nodes = [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => $text]],
        ];
        if ($positions !== null) {
            foreach ($nodes as $i => $node) {
                $nodes[$i]['position'] = $positions[$node['id']];
            }
        }

        return Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']]], $this->registry);
    }

    /** @param  array<string, array>  $bases */
    private function version(array $bases, string $text = 'hi', ?array $positions = null, ?Flow $flow = null): Version
    {
        return Version::draft($flow ?? Flow::create(['slug' => 'support', 'name' => 'Support']), $this->graph($text, $positions), $bases);
    }

    private function base(array $documents, ?string $source = 'site', array $more = []): array
    {
        return ['driver' => 'in_context', 'source' => $source, 'documents' => $documents] + $more;
    }

    private function stored(): array
    {
        return [['name' => 'a.md', 'text' => 'one'], ['name' => 'b.md', 'text' => 'two']];
    }

    private function against(Version $version): array
    {
        return $version->documentsAgainst(new Sources($this->registry));
    }

    public function test_the_same_documents_are_neither_behind_nor_unreadable()
    {
        $this->assertSame(['behind' => [], 'unreadable' => []], $this->against($this->version(['docs' => $this->base($this->stored())])));
    }

    public function test_another_text_is_behind()
    {
        $version = $this->version(['docs' => $this->base($this->stored())]);
        $this->given = [['name' => 'a.md', 'text' => 'one'], ['name' => 'b.md', 'text' => 'TWO']];

        $this->assertSame(['behind' => ['docs'], 'unreadable' => []], $this->against($version));
    }

    public function test_a_document_added_is_behind()
    {
        $version = $this->version(['docs' => $this->base($this->stored())]);
        $this->given = [...$this->stored(), ['name' => 'c.md', 'text' => 'three']];

        $this->assertSame(['behind' => ['docs'], 'unreadable' => []], $this->against($version));
    }

    public function test_a_document_removed_is_behind()
    {
        $version = $this->version(['docs' => $this->base($this->stored())]);
        $this->given = [['name' => 'a.md', 'text' => 'one']];

        $this->assertSame(['behind' => ['docs'], 'unreadable' => []], $this->against($version));
    }

    public function test_the_same_documents_in_another_order_are_behind()
    {
        $version = $this->version(['docs' => $this->base($this->stored())]);
        $this->given = array_reverse($this->stored());

        $this->assertSame(['behind' => ['docs'], 'unreadable' => []], $this->against($version));
    }

    public function test_extra_keys_on_the_stored_side_change_nothing()
    {
        $version = $this->version(['docs' => $this->base([
            ['name' => 'a.md', 'text' => 'one', 'updated' => '2026-01-01'],
            ['name' => 'b.md', 'text' => 'two', 'path' => '/b'],
        ])]);

        $this->assertSame(['behind' => [], 'unreadable' => []], $this->against($version));
    }

    public function test_extra_keys_on_the_sources_side_change_nothing()
    {
        $version = $this->version(['docs' => $this->base($this->stored())]);
        $this->given = [['name' => 'a.md', 'text' => 'one', 'updated' => '2026-12-02'], ['path' => '/b', 'name' => 'b.md', 'text' => 'two']];

        $this->assertSame(['behind' => [], 'unreadable' => []], $this->against($version));
    }

    public function test_a_version_reads_as_behind_its_source_as_the_source_was_within_the_time()
    {
        // Fails without: the cache in Sources::read()
        config(['plexus.source_cache_seconds' => 60, 'cache.default' => 'array']);
        $version = $this->version(['docs' => $this->base($this->stored())]);
        $this->against($version);
        $this->given = [['name' => 'a.md', 'text' => 'changed']];

        $this->assertSame(['behind' => [], 'unreadable' => []], $this->against($version));
        $this->assertSame(1, $this->asked);
    }

    public function test_after_the_time_the_change_is_seen()
    {
        // A pin: the time ends. Tried by hand with forever in Sources::read(): red.
        config(['plexus.source_cache_seconds' => 60, 'cache.default' => 'array']);
        $version = $this->version(['docs' => $this->base($this->stored())]);
        $this->against($version);
        $this->given = [['name' => 'a.md', 'text' => 'changed']];
        $this->travel(61)->seconds();

        $this->assertSame(['behind' => ['docs'], 'unreadable' => []], $this->against($version));
    }

    public function test_a_source_not_registered_is_unreadable()
    {
        $version = $this->version(['docs' => $this->base($this->stored(), 'gone')]);

        $this->assertSame(['behind' => [], 'unreadable' => ['docs']], $this->against($version));
    }

    public function test_a_source_that_throws_is_unreadable()
    {
        $version = $this->version(['docs' => $this->base($this->stored())]);
        $this->registry->source('site', fn () => throw new \RuntimeException('disk gone'));

        $this->assertSame(['behind' => [], 'unreadable' => ['docs']], $this->against($version));
    }

    public function test_a_source_that_gives_something_that_is_not_documents_is_unreadable()
    {
        $version = $this->version(['docs' => $this->base($this->stored())]);
        $this->given = ['x'];

        $this->assertSame(['behind' => [], 'unreadable' => ['docs']], $this->against($version));
    }

    public function test_a_base_with_no_source_is_in_neither()
    {
        $version = $this->version([
            'kept' => $this->base([['name' => 'z.md', 'text' => 'old']], null),
            'plain' => ['driver' => 'in_context', 'documents' => [['name' => 'y.md', 'text' => 'old']]],
        ]);

        $this->assertSame(['behind' => [], 'unreadable' => []], $this->against($version));
        $this->assertSame(0, $this->asked);
    }

    /** The knowledge column written as it is, past the model, as another application or a hand may leave it. */
    private function storedAs(mixed $knowledge): Version
    {
        $version = $this->version(['docs' => $this->base($this->stored())]);
        Version::query()->whereKey($version->getKey())->toBase()->update(['knowledge' => json_encode($knowledge)]);

        return $version->fresh();
    }

    public function test_knowledge_stored_as_a_scalar_is_in_neither()
    {
        $this->assertSame(['behind' => [], 'unreadable' => []], $this->against($this->storedAs('docs')));
    }

    public function test_knowledge_stored_as_a_number_is_in_neither()
    {
        $this->assertSame(['behind' => [], 'unreadable' => []], $this->against($this->storedAs(5)));
    }

    public function test_a_base_stored_as_a_string_names_no_source_and_is_in_neither()
    {
        $this->assertSame(['behind' => [], 'unreadable' => []], $this->against($this->storedAs(['docs' => 'site'])));
        $this->assertSame(0, $this->asked);
    }

    public function test_documents_stored_as_a_string_are_not_what_the_source_gives_and_are_behind()
    {
        $version = $this->storedAs(['docs' => ['driver' => 'in_context', 'source' => 'site', 'documents' => 'one, two']]);

        $this->assertSame(['behind' => ['docs'], 'unreadable' => []], $this->against($version));
    }

    public function test_a_stored_document_whose_name_is_an_integer_is_not_a_document_and_is_behind()
    {
        $this->given = [['name' => '5', 'text' => 'one']];
        $version = $this->storedAs(['docs' => ['driver' => 'in_context', 'source' => 'site', 'documents' => [['name' => 5, 'text' => 'one']]]]);

        $this->assertSame(['behind' => ['docs'], 'unreadable' => []], $this->against($version));
    }

    public function test_a_source_stored_as_an_array_names_no_source_and_is_in_neither()
    {
        $version = $this->storedAs(['docs' => ['driver' => 'in_context', 'source' => ['site'], 'documents' => $this->stored()]]);

        $this->assertSame(['behind' => [], 'unreadable' => []], $this->against($version));
        $this->assertSame(0, $this->asked);
    }

    public function test_a_base_named_by_digits_is_named_as_a_string()
    {
        $version = $this->version([
            '12' => $this->base([['name' => 'a.md', 'text' => 'old']]),
            '0' => $this->base($this->stored(), 'nowhere'),
            'docs' => $this->base([['name' => 'a.md', 'text' => 'old']]),
        ]);

        $this->assertSame(['behind' => ['12', 'docs'], 'unreadable' => ['0']], $this->against($version->fresh()));
    }

    public function test_two_bases_on_one_source_ask_it_once()
    {
        $version = $this->version([
            'first' => $this->base($this->stored()),
            'second' => $this->base([['name' => 'a.md', 'text' => 'old']]),
        ]);
        $sources = new Sources($this->registry);

        $this->assertSame(['behind' => ['second'], 'unreadable' => []], $version->documentsAgainst($sources));
        $version->documentsAgainst($sources);
        $this->assertSame(1, $this->asked);
    }

    public function test_the_draft_holds_the_sources_documents_and_keeps_every_other_key_of_the_base()
    {
        $version = $this->version(['docs' => $this->base($this->stored(), 'site', ['label' => 'FAQ'])]);
        $this->given = [['name' => 'a.md', 'text' => 'one, again']];

        $draft = $version->draftWithCurrentDocuments(new Sources($this->registry));

        $this->assertSameStored([
            'docs' => ['documents' => [['name' => 'a.md', 'text' => 'one, again']], 'driver' => 'in_context', 'label' => 'FAQ', 'source' => 'site'],
        ], $draft->fresh()->knowledge);
    }

    public function test_the_draft_is_a_new_draft_with_its_note_and_author()
    {
        $version = $this->version(['docs' => $this->base($this->stored())]);
        $this->given = [['name' => 'a.md', 'text' => 'changed']];

        $draft = $version->draftWithCurrentDocuments(new Sources($this->registry), 'ada@example.com');

        $this->assertTrue($draft->wasRecentlyCreated);
        $this->assertNotSame($version->hash, $draft->hash);
        $this->assertSame(2, $draft->number);
        $this->assertSame('draft', $draft->fresh()->state);
        $this->assertSame('Version 1 with the documents of "docs" as their source gives them now.', $draft->note);
        $this->assertSame('ada@example.com', $draft->author);
        $this->assertSame(['behind' => [], 'unreadable' => []], $this->against($draft->fresh()));
    }

    public function test_the_draft_of_an_earlier_version_keeps_its_own_graph_and_positions()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        $first = $this->version(['docs' => $this->base($this->stored())], 'first', ['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]], $flow);
        $this->version(['docs' => $this->base($this->stored())], 'second', ['start' => ['x' => 50, 'y' => 60], 'end' => ['x' => 70, 'y' => 80]], $flow);
        $this->given = [['name' => 'a.md', 'text' => 'changed']];

        $draft = $first->fresh()->draftWithCurrentDocuments(new Sources($this->registry));

        $this->assertSame(3, $draft->number);
        $this->assertSameStored($first->graph, $draft->fresh()->graph);
        $this->assertSame(['end' => ['x' => 3, 'y' => 4], 'start' => ['x' => 1, 'y' => 2]], $draft->fresh()->positions());
    }

    public function test_nothing_new_returns_the_same_version_and_makes_no_row()
    {
        $version = $this->version(['docs' => $this->base($this->stored())]);

        $same = $version->fresh()->draftWithCurrentDocuments(new Sources($this->registry));

        $this->assertTrue($same->is($version));
        $this->assertFalse($same->wasRecentlyCreated);
        $this->assertSame(1, Version::count());
    }

    public function test_a_failure_writing_the_positions_leaves_no_draft()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        $version = $this->version(['docs' => $this->base($this->stored())], 'first', ['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]], $flow);
        $this->version(['docs' => $this->base($this->stored())], 'second', ['start' => ['x' => 50, 'y' => 60], 'end' => ['x' => 70, 'y' => 80]], $flow);
        $this->given = [['name' => 'a.md', 'text' => 'changed']];
        // The draft's row is made with the latest version's positions, then the pressed version's are written: that write fails.
        Version::updating(function (Version $made) {
            if ($made->isDirty('layout')) {
                throw new \RuntimeException('The disk is full.');
            }
        });

        try {
            $version->fresh()->draftWithCurrentDocuments(new Sources($this->registry));
            $this->fail('The draft was made.');
        } catch (\RuntimeException $failed) {
            $this->assertSame('The disk is full.', $failed->getMessage());
        }
        $this->assertSame(2, Version::count());
    }

    public function test_nothing_behind_makes_no_row_even_when_the_hosts_components_changed_since()
    {
        $this->registry->version('engine', '1');
        $version = $this->version(['docs' => $this->base($this->stored())]);
        $this->registry->version('engine', '2');

        $same = $version->fresh()->draftWithCurrentDocuments(new Sources($this->registry));

        $this->assertTrue($same->is($version));
        $this->assertFalse($same->wasRecentlyCreated);
        $this->assertSame(1, Version::count());
    }

    public function test_an_unreadable_source_refuses_the_draft_and_makes_no_row()
    {
        $version = $this->version([
            'docs' => $this->base($this->stored()),
            'gone' => $this->base($this->stored(), 'nowhere'),
            'lost' => $this->base($this->stored(), 'elsewhere'),
        ]);
        $this->given = [['name' => 'a.md', 'text' => 'changed']];

        try {
            $version->draftWithCurrentDocuments(new Sources($this->registry));
            $this->fail('The draft was made.');
        } catch (SourceUnreadable $refused) {
            $this->assertSame('The sources of "gone" and "lost" cannot be read here, so no draft was made.', $refused->getMessage());
        }
        $this->assertSame(1, Version::count());
    }

    public function test_a_source_document_that_is_not_utf8_is_refused_as_unreadable()
    {
        // Fails without: the Latin-1 text is taken as documents and the draft crashes writing it, instead of the refusal.
        $version = $this->version(['docs' => $this->base($this->stored())]);
        $this->given = [['name' => 'a.md', 'text' => "caf\xE9"]];

        $this->assertSame(['behind' => [], 'unreadable' => ['docs']], $this->against($version));
        $this->expectException(SourceUnreadable::class);
        $this->expectExceptionMessage('The source of "docs" cannot be read here, so no draft was made.');
        $version->draftWithCurrentDocuments(new Sources($this->registry));
    }

    public function test_one_unreadable_source_is_named_in_the_singular()
    {
        $version = $this->version(['documents' => $this->base($this->stored(), 'nowhere')]);

        $this->expectException(SourceUnreadable::class);
        $this->expectExceptionMessage('The source of "documents" cannot be read here, so no draft was made.');
        $version->draftWithCurrentDocuments(new Sources($this->registry));
    }

    public function test_a_version_this_application_cannot_run_is_not_drafted()
    {
        $version = $this->version(['docs' => $this->base($this->stored())]);
        Version::query()->whereKey($version->getKey())->toBase()->update(['graph' => json_encode(['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'gone.type']], 'edges' => []])]);
        $this->given = [['name' => 'a.md', 'text' => 'changed']];

        $this->expectException(InvalidGraph::class);
        $version->fresh()->draftWithCurrentDocuments(new Sources($this->registry));
    }

    // The library's copies.

    private function inLibrary(string $name, array $documents): void
    {
        $base = KnowledgeBase::create(['name' => $name]);
        foreach ($documents as $position => [$title, $text]) {
            KnowledgeDocument::create(['base_id' => $base->getKey(), 'position' => $position, 'name' => $title, 'text' => $text, 'bytes' => strlen($text)]);
        }
    }

    private function copied(array $documents): array
    {
        // In the order a stored base reads back: the keys are sorted when a version is made.
        return ['documents' => $documents, 'driver' => 'in_context', 'library' => true];
    }

    public function test_a_library_base_behind_is_drafted_with_the_librarys_documents_and_keeps_its_key()
    {
        $version = $this->version(['faq' => $this->copied([['name' => 'a.md', 'text' => 'old']])]);
        $this->inLibrary('faq', [['a.md', 'new'], ['b.md', 'more']]);

        $draft = $version->draftWithCurrentDocuments(new Sources($this->registry), 'ada@example.com', new KnowledgeLibrary);

        $this->assertTrue($draft->wasRecentlyCreated);
        $this->assertSameStored(['faq' => $this->copied([['name' => 'a.md', 'text' => 'new'], ['name' => 'b.md', 'text' => 'more']])], $draft->fresh()->knowledge);
        $this->assertSame('Version 1 with the documents of "faq" as the library holds them now.', $draft->note);
        $this->assertSame('ada@example.com', $draft->author);
    }

    public function test_a_library_base_stored_with_other_keys_keeps_them_in_the_draft()
    {
        $version = $this->version(['faq' => $this->copied([['name' => 'a.md', 'text' => 'old']]) + ['label' => 'FAQ']]);
        $this->inLibrary('faq', [['a.md', 'new']]);

        $draft = $version->draftWithCurrentDocuments(new Sources($this->registry), null, new KnowledgeLibrary);

        $this->assertSame('FAQ', $draft->fresh()->knowledge['faq']['label']);
        $this->assertSame([['name' => 'a.md', 'text' => 'new']], $draft->fresh()->knowledge['faq']['documents']);
    }

    public function test_a_source_behind_and_a_library_base_behind_are_both_replaced_and_both_named()
    {
        $version = $this->version([
            'site' => $this->base($this->stored()),
            'faq' => $this->copied([['name' => 'a.md', 'text' => 'old']]),
        ]);
        $this->given = [['name' => 'a.md', 'text' => 'changed']];
        $this->inLibrary('faq', [['a.md', 'new']]);

        $draft = $version->draftWithCurrentDocuments(new Sources($this->registry), null, new KnowledgeLibrary);

        $this->assertSame([['name' => 'a.md', 'text' => 'changed']], $draft->fresh()->knowledge['site']['documents']);
        $this->assertSame([['name' => 'a.md', 'text' => 'new']], $draft->fresh()->knowledge['faq']['documents']);
        $this->assertSame('Version 1 with the documents of "faq" and "site" as their source gives and the library holds them now.', $draft->note);
    }

    public function test_a_library_base_gone_and_nothing_else_behind_makes_nothing()
    {
        $version = $this->version(['faq' => $this->copied([['name' => 'a.md', 'text' => 'old']])]);

        $same = $version->fresh()->draftWithCurrentDocuments(new Sources($this->registry), null, new KnowledgeLibrary);

        $this->assertTrue($same->is($version));
        $this->assertSame(1, Version::count());
    }

    public function test_a_library_base_gone_beside_one_behind_is_left_as_it_is()
    {
        $gone = ['label' => 'Gone'] + $this->copied([['name' => 'z.md', 'text' => 'kept']]);
        ksort($gone);
        $version = $this->version(['gone' => $gone, 'faq' => $this->copied([['name' => 'a.md', 'text' => 'old']])]);
        $this->inLibrary('faq', [['a.md', 'new']]);

        $draft = $version->draftWithCurrentDocuments(new Sources($this->registry), null, new KnowledgeLibrary);

        $this->assertSameStored($gone, $draft->fresh()->knowledge['gone']);
        $this->assertSame('Version 1 with the documents of "faq" as the library holds them now.', $draft->note);
    }

    public function test_an_unreadable_source_beside_a_library_base_behind_refuses_the_draft_and_makes_no_row()
    {
        $version = $this->version([
            'lost' => $this->base($this->stored(), 'nowhere'),
            'faq' => $this->copied([['name' => 'a.md', 'text' => 'old']]),
        ]);
        $this->inLibrary('faq', [['a.md', 'new']]);

        try {
            $version->draftWithCurrentDocuments(new Sources($this->registry), null, new KnowledgeLibrary);
            $this->fail('The draft was made.');
        } catch (SourceUnreadable $refused) {
            $this->assertSame('The source of "lost" cannot be read here, so no draft was made.', $refused->getMessage());
        }
        $this->assertSame(1, Version::count());
    }

    public function test_the_librarys_documents_that_another_version_holds_give_that_version_and_leave_its_layout()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        $first = $this->version(['faq' => $this->copied([['name' => 'a.md', 'text' => 'old']])], 'hi', ['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]], $flow);
        $other = $this->version(['faq' => $this->copied([['name' => 'a.md', 'text' => 'new']])], 'hi', ['start' => ['x' => 9, 'y' => 9], 'end' => ['x' => 8, 'y' => 8]], $flow);
        $this->inLibrary('faq', [['a.md', 'new']]);

        $draft = $first->fresh()->draftWithCurrentDocuments(new Sources($this->registry), null, new KnowledgeLibrary);

        $this->assertTrue($draft->is($other));
        $this->assertFalse($draft->wasRecentlyCreated);
        $this->assertSame(['end' => ['x' => 8, 'y' => 8], 'start' => ['x' => 9, 'y' => 9]], $draft->fresh()->positions());
        $this->assertSame(2, Version::count());
    }

    public function test_the_draft_keeps_the_pressed_versions_graph_and_positions()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        $first = $this->version(['faq' => $this->copied([['name' => 'a.md', 'text' => 'old']])], 'first', ['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]], $flow);
        $this->version([], 'second', ['start' => ['x' => 50, 'y' => 60], 'end' => ['x' => 70, 'y' => 80]], $flow);
        $this->inLibrary('faq', [['a.md', 'new']]);

        $draft = $first->fresh()->draftWithCurrentDocuments(new Sources($this->registry), null, new KnowledgeLibrary);

        $this->assertSame(3, $draft->number);
        $this->assertSameStored($first->graph, $draft->fresh()->graph);
        $this->assertSame($first->skills, $draft->fresh()->skills);
        $this->assertSame(['end' => ['x' => 3, 'y' => 4], 'start' => ['x' => 1, 'y' => 2]], $draft->fresh()->positions());
    }

    public function test_the_press_on_a_version_behind_the_library_keeps_the_skill_copy_it_holds()
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'Help.', 'max_steps' => 3, 'skills' => ['draft-message'], 'knowledge' => ['faq']]],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']]], $this->registry);
        $skills = ['draft-message' => ['description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => []]];
        $version = Version::draft($flow, $graph, ['faq' => $this->copied([['name' => 'a.md', 'text' => 'old']])], null, null, $skills);
        $this->assertNotNull($version->fresh()->skills);
        $this->inLibrary('faq', [['a.md', 'new']]);

        $draft = $version->fresh()->draftWithCurrentDocuments(new Sources($this->registry), null, new KnowledgeLibrary);

        $this->assertTrue($draft->wasRecentlyCreated);
        $this->assertSame([['name' => 'a.md', 'text' => 'new']], $draft->fresh()->knowledge['faq']['documents']);
        $this->assertSame($version->fresh()->skills, $draft->fresh()->skills);
        $this->assertSame(['draft-message'], array_keys($draft->fresh()->skills));
    }

    public function test_the_press_with_two_library_bases_behind_replaces_both_and_names_both()
    {
        $version = $this->version([
            'faq' => $this->copied([['name' => 'a.md', 'text' => 'old']]),
            'prices' => $this->copied([['name' => 'p.md', 'text' => 'old']]),
        ]);
        $this->inLibrary('faq', [['a.md', 'new']]);
        $this->inLibrary('prices', [['p.md', 'newer']]);

        $draft = $version->draftWithCurrentDocuments(new Sources($this->registry), null, new KnowledgeLibrary);

        $this->assertSame([['name' => 'a.md', 'text' => 'new']], $draft->fresh()->knowledge['faq']['documents']);
        $this->assertSame([['name' => 'p.md', 'text' => 'newer']], $draft->fresh()->knowledge['prices']['documents']);
        $this->assertSame('Version 1 with the documents of "faq" and "prices" as the library holds them now.', $draft->note);
    }

    public function test_a_library_left_out_is_made()
    {
        $version = $this->version(['faq' => $this->copied([['name' => 'a.md', 'text' => 'old']])]);
        $this->inLibrary('faq', [['a.md', 'new']]);

        $draft = $version->draftWithCurrentDocuments(new Sources($this->registry));

        $this->assertSame([['name' => 'a.md', 'text' => 'new']], $draft->fresh()->knowledge['faq']['documents']);
    }
}
