<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * A host that has the code of the Settings page and has not run its migration: no tables plexus_options,
 * plexus_catalog_models and plexus_option_changes. As in WithoutSkillsMigration, the tables are put back and emptied.
 */
trait WithoutOptionsMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the options migration rolled back: none of its three tables. */
    private function withoutOptionsMigration(callable $test): mixed
    {
        try {
            $this->optionsMigration()->down();
            $this->forgetTheTablesSeen();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->putOptionsMigrationBack();
        }
    }

    private function optionsMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_07_000001_create_plexus_options.php';
    }

    /** The tables as the migration makes them, and the package's tables empty. Asserts nothing. */
    private function putOptionsMigrationBack(): void
    {
        $schema = Schema::connection(config('plexus.connection'));
        if (! $schema->hasTable('plexus_options') || ! $schema->hasTable('plexus_catalog_models') || ! $schema->hasTable('plexus_option_changes')) {
            $this->optionsMigration()->down();
            $this->optionsMigration()->up();
        }
        // The options migration makes plexus_catalog_models without the column a later migration adds to it.
        (require __DIR__.'/../../database/migrations/2026_12_20_000001_add_temperature_to_plexus_catalog_models.php')->up();

        $this->forgetTheTablesSeen();
        $this->putSkillsMigrationBack();
    }

    /** The cache's memory that the tables were seen (RememberedTables), which a dropped or a new table outdates. */
    private function forgetTheTablesSeen(): void
    {
        Cache::forget('plexus:options-table');
        Cache::forget('plexus:catalog-table');
        Cache::forget('plexus:catalog-temperature');
    }
}
