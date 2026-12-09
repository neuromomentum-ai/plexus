<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Schema;

/**
 * A host that has the code of the record of the library's deletes and has not run its migration: no table
 * plexus_knowledge_changes. As for the skills' helper, a dropped table commits at once on MariaDB and MySQL, so the table
 * is put back and the package's tables emptied whatever the result; the emptying is that helper's, which holds the list
 * of tables.
 */
trait WithoutKnowledgeChangesMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the knowledge changes migration rolled back: no table plexus_knowledge_changes. */
    private function withoutKnowledgeChangesMigration(callable $test): mixed
    {
        try {
            $this->knowledgeChangesMigration()->down();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->putKnowledgeChangesMigrationBack();
        }
    }

    private function knowledgeChangesMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_06_000002_create_plexus_knowledge_changes.php';
    }

    /** The table as the migration makes it, and the package's tables empty. Asserts nothing. */
    private function putKnowledgeChangesMigrationBack(): void
    {
        if (! Schema::connection(config('plexus.connection'))->hasTable('plexus_knowledge_changes')) {
            $this->knowledgeChangesMigration()->up();
        }

        $this->putSkillsMigrationBack();
    }
}
