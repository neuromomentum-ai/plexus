<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Tests\Support\WithoutKnowledgeMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The helper that rolls the knowledge migration back leaves the schema and the rows as a test after it needs them. */
class WithoutKnowledgeMigrationTest extends TestCase
{
    use RefreshDatabase;
    use WithoutKnowledgeMigration;

    private function assertPutBack(): void
    {
        $schema = Schema::connection(config('plexus.connection'));
        $this->assertTrue($schema->hasTable('plexus_knowledge_bases'));
        $this->assertTrue($schema->hasTable('plexus_knowledge_documents'));
        foreach (self::PLEXUS_TABLES as $table) {
            $this->assertSame(0, DB::connection(config('plexus.connection'))->table($table)->count(), $table);
        }
    }

    public function test_the_migration_rolled_back_is_put_back_and_the_packages_tables_are_left_empty()
    {
        Flow::create(['slug' => 'support', 'name' => 'Support']);
        KnowledgeBase::create(['name' => 'faq']);

        $this->withoutKnowledgeMigration(function () {
            $this->assertFalse(Schema::hasTable('plexus_knowledge_bases'));
            $this->assertFalse(Schema::hasTable('plexus_knowledge_documents'));
        });

        $this->assertPutBack();
    }

    public function test_a_test_that_fails_inside_still_puts_everything_back()
    {
        Flow::create(['slug' => 'support', 'name' => 'Support']);

        try {
            $this->withoutKnowledgeMigration(fn () => throw new \RuntimeException('It failed inside.'));
        } catch (\RuntimeException) {
        }

        $this->assertPutBack();
    }
}
