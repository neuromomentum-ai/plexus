<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Schema;

/**
 * A host that has the code of the library of knowledge and has not run its migration: neither of its tables. As for
 * the skills' helper, a dropped table commits at once on MariaDB and MySQL, so the schema is put back and the
 * package's tables emptied whatever the result; the emptying is that helper's, which holds the list of tables.
 */
trait WithoutKnowledgeMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the knowledge migration rolled back: no table of bases, none of documents. */
    private function withoutKnowledgeMigration(callable $test): mixed
    {
        try {
            $this->knowledgeMigration()->down();

            return $test();
        } finally {
            $this->putKnowledgeMigrationBack();
        }
    }

    private function knowledgeMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_03_000002_create_plexus_knowledge_bases_and_documents.php';
    }

    /** The tables as the migration makes them, and the package's tables empty. Asserts nothing. */
    private function putKnowledgeMigrationBack(): void
    {
        $schema = Schema::connection(config('plexus.connection'));
        if (! $schema->hasTable('plexus_knowledge_bases') || ! $schema->hasTable('plexus_knowledge_documents')) {
            $schema->dropIfExists('plexus_knowledge_documents');
            $schema->dropIfExists('plexus_knowledge_bases');
            $this->knowledgeMigration()->up();
        }

        $this->putSkillsMigrationBack();
    }
}
