<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/**
 * The demo's library of knowledge and its flow `informed`, which the browser tests of a node's Knowledge field and of
 * the press on a copy of the library's stand on.
 */
class DemoKnowledgeTest extends TestCase
{
    use RefreshDatabase;

    private const LONG = 'harbour-regulations-for-visiting-yachts-and-fishing-boats-2026-7';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(DemoServiceProvider::class);
        $this->seed(DemoSeeder::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    private function bytes(array $documents): int
    {
        return array_sum(array_map(fn (array $document) => strlen($document['text']), $documents));
    }

    public function test_the_registry_lists_the_five_bases_of_the_library_that_hold_a_document_with_their_counts_and_never_a_text(): void
    {
        $bases = $this->getJson('/plexus/api/registry')->assertOk()->json('knowledge');

        $this->assertSame(['harbour-office', self::LONG, 'house-rules', 'opening-hours', 'prices'], array_column($bases, 'name'));
        $this->assertSame([3, 1, 1, 1, 2], array_column($bases, 'documents'));
        $this->assertSame([
            $this->bytes(DemoSeeder::HARBOUR_OFFICE_NOW),
            strlen(DemoSeeder::harbourRegulations()['documents'][0]['text']),
            $this->bytes(DemoSeeder::HOUSE_RULES),
            $this->bytes(DemoSeeder::OPENING_HOURS),
            $this->bytes(DemoSeeder::PRICES_NOW),
        ], array_column($bases, 'bytes'));
        $this->assertStringNotContainsString(DemoSeeder::HOUSE_RULES[0]['text'], json_encode($bases));
    }

    public function test_the_demo_has_six_bases_in_the_library_and_no_other(): void
    {
        $this->assertSame(
            ['harbour-office', self::LONG, 'house-rules', 'opening-hours', 'prices', 'returns'],
            array_map(fn ($base) => $base->name, (new KnowledgeLibrary)->bases()),
        );
    }

    public function test_the_library_answers_each_base_with_its_documents_and_who_holds_it(): void
    {
        $bases = collect($this->getJson('/plexus/api/knowledge')->assertOk()->json('bases'))->keyBy('name');
        $held = fn (int $versions, int $flows, ?string $flow, int $behind) => compact('versions', 'flows', 'flow', 'behind');

        $this->assertSame(3, $bases['harbour-office']['documents']);
        $this->assertSame($this->bytes(DemoSeeder::HARBOUR_OFFICE_NOW), $bases['harbour-office']['bytes']);
        $this->assertSame($held(3, 1, 'Harbour assistant', 2), $bases['harbour-office']['held']);
        $this->assertSame('What the Harbour Office does, when it is open and how to reach it.', $bases['harbour-office']['description']);
        $this->assertSame('ada@example.com', $bases['harbour-office']['author']);
        $this->assertStringStartsWith('2026-12-03T11:05:', $bases['harbour-office']['saved_at']);

        $this->assertSame([0, 0, null, $held(0, 0, null, 0), 'ada@example.com'], [$bases['returns']['documents'], $bases['returns']['bytes'], $bases['returns']['description'], $bases['returns']['held'], $bases['returns']['author']]);
        $this->assertStringStartsWith('2026-12-03T11:20:', $bases['returns']['saved_at']);

        $this->assertSame($held(1, 1, 'Informed', 1), $bases['prices']['held']);
        $this->assertSame($held(1, 1, 'Informed', 0), $bases['house-rules']['held']);
        $this->assertNull($bases['house-rules']['description']);
        $this->assertSame($held(0, 0, null, 0), $bases['opening-hours']['held']);
        $this->assertSame($held(0, 0, null, 0), $bases[self::LONG]['held']);
        $this->assertTrue($bases->every(fn ($base) => $base['openable']));
    }

    public function test_harbour_office_has_three_documents_of_three_sizes_and_the_two_that_the_page_must_show_as_text(): void
    {
        $base = $this->getJson('/plexus/api/knowledge/harbour-office')->assertOk()->json('base');

        $this->assertSame(['Opening hours.md', 'Services.md', 'Contact.txt'], array_column($base['contents'], 'name'));
        $this->assertSame(array_column(DemoSeeder::HARBOUR_OFFICE_NOW, 'text'), array_column($base['contents'], 'text'));
        $this->assertSame([1, 9, 2], array_map(fn ($document) => (int) ceil($document['bytes'] / 1024), $base['contents']));
        $this->assertSame('12 KiB', ceil($base['bytes'] / 1024).' KiB');
        $this->assertContains(DemoSeeder::ASKED, explode("\n", $base['contents'][1]['text']));
        $this->assertMatchesRegularExpression('/(^|\s)\S{300}(\s|$)/', $base['contents'][1]['text']);
        $this->assertGreaterThan(8 * 1024, $base['contents'][1]['bytes']);
        $this->assertGreaterThan(1024, $base['contents'][2]['bytes']);
    }

    public function test_harbour_office_is_held_by_three_versions_of_harbour_assistant_two_of_them_behind_and_one_of_those_active(): void
    {
        $base = $this->getJson('/plexus/api/knowledge/harbour-office')->assertOk()->json('base');

        $this->assertSame(
            [[3, 'draft', 'same'], [2, 'draft', 'behind'], [1, 'active', 'behind']],
            array_map(fn ($holder) => [$holder['number'], $holder['state'], $holder['library']], $base['versions']),
        );
        $this->assertSame(['harbour'], array_values(array_unique(array_column(array_column($base['versions'], 'flow'), 'slug'))));
        $this->assertSame('Harbour assistant', $base['versions'][0]['flow']['name']);
    }

    public function test_the_base_returns_holds_no_document_and_the_long_one_has_the_lengths_the_pages_are_looked_at_with(): void
    {
        $returns = $this->getJson('/plexus/api/knowledge/returns')->assertOk()->json('base');
        $this->assertSame([], $returns['contents']);
        $this->assertSame([], $returns['versions']);

        $long = $this->getJson('/plexus/api/knowledge/'.self::LONG)->assertOk()->json('base');
        $this->assertSame(64, strlen(self::LONG));
        $this->assertSame(255, mb_strlen($long['description']));
        $this->assertGreaterThanOrEqual(78, strlen($long['author']));
        $this->assertStringContainsString('@', $long['author']);
        $this->assertCount(1, $long['contents']);
        $this->assertSame(255, strlen($long['contents'][0]['name']));
        $this->assertStringNotContainsString(' ', $long['contents'][0]['name']);
        $this->assertSame([], $long['versions']);
    }

    public function test_the_flow_informed_holds_each_kind_of_base_a_version_may_hold(): void
    {
        $versions = collect($this->getJson('/plexus/api/flows/informed/versions')->assertOk()->json('versions'));
        $this->assertCount(1, $versions);

        $detail = $this->getJson('/plexus/api/versions/'.$versions[0]['id'])->assertOk()->json('version');

        $this->assertSame('draft', $detail['state']);
        $this->assertSame([
            ['name' => 'closed-days', 'documents' => 1, 'bytes' => $this->bytes(DemoSeeder::CLOSED_DAYS), 'library' => 'gone'],
            ['name' => 'house-rules', 'documents' => 1, 'bytes' => $this->bytes(DemoSeeder::HOUSE_RULES), 'library' => 'same'],
            ['name' => 'notes', 'documents' => 2, 'bytes' => $this->bytes(DemoSeeder::NOTES), 'library' => null],
            ['name' => 'prices', 'documents' => 1, 'bytes' => $this->bytes(DemoSeeder::PRICES_BEFORE), 'library' => 'behind'],
        ], $detail['held_knowledge']);
        $this->assertSame(['behind' => ['prices'], 'gone' => ['closed-days']], $detail['documents']['library']);
        $this->assertSame([], $detail['documents']['behind']);
        $this->assertSame([], $detail['documents']['unreadable']);
    }

    public function test_its_agent_names_all_four_bases(): void
    {
        $id = $this->getJson('/plexus/api/flows/informed/versions')->assertOk()->json('versions.0.id');
        $nodes = collect($this->getJson('/plexus/api/versions/'.$id)->assertOk()->json('version.graph.nodes'))->keyBy('id');

        $this->assertSame(['closed-days', 'house-rules', 'notes', 'prices'], collect($nodes['answer']['config']['knowledge'])->sort()->values()->all());
        $this->assertSame(['answer', 'reply', 'start'], $nodes->keys()->sort()->values()->all());
    }
}
