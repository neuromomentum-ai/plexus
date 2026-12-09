<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use NeuroMomentum\Plexus\Tests\Support\WithoutKnowledgeChangesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A delete of the library goes as it did on a host that pulled the code and has not run the migration of its record. */
class WithoutKnowledgeChangesMigrationTest extends TestCase
{
    use RefreshDatabase;
    use WithoutKnowledgeChangesMigration;

    // Fails without: if (! $connection->getSchemaBuilder()->hasTable($change->getTable())) { return; } (KnowledgeLibrary::recorded)
    public function test_a_host_that_has_not_run_the_migration_deletes_a_document_and_a_base_and_records_nothing()
    {
        $seen = $this->withoutKnowledgeChangesMigration(function () {
            $library = new KnowledgeLibrary;
            $library->createBase('faq', null, null);
            $library->createBase('prices', null, null);
            [$a] = $library->addDocuments('faq', [['name' => 'a.txt', 'text' => 'x'], ['name' => 'b.txt', 'text' => 'y']], null);

            $library->deleteDocument($a->getKey(), null, 'faq', KnowledgeLibrary::stamp($a->fresh()));
            SettingsAuthor::as('dashboard', 'ada@example.com', fn () => $library->deleteBase('prices'));

            return [
                Schema::hasTable('plexus_knowledge_changes'),
                KnowledgeBase::query()->pluck('name')->all(),
                KnowledgeDocument::query()->pluck('name')->all(),
            ];
        });

        $this->assertSame([false, ['faq'], ['b.txt']], $seen);
        $this->assertTrue(Schema::hasTable('plexus_knowledge_changes'), 'The helper put the table back.');
    }

    public function test_the_migration_rolled_back_is_put_back_and_the_packages_tables_are_left_empty_even_when_the_test_fails()
    {
        Flow::create(['slug' => 'support', 'name' => 'Support']);
        DB::table('plexus_knowledge_changes')->insert(['base' => 'faq', 'action' => 'delete_base', 'via' => 'code', 'created_at' => '2026-12-06 10:00:00']);

        try {
            $this->withoutKnowledgeChangesMigration(fn () => throw new \RuntimeException('It failed inside.'));
        } catch (\RuntimeException) {
        }

        $this->assertTrue(Schema::connection(config('plexus.connection'))->hasTable('plexus_knowledge_changes'));
        foreach (self::PLEXUS_TABLES as $table) {
            $this->assertSame(0, DB::connection(config('plexus.connection'))->table($table)->count(), $table);
        }
    }
}
