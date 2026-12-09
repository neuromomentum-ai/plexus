<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Tests\Support\WithoutOptionsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A host that pulled the code of the Settings page and has not run its migration gets the config's values. */
class WithoutOptionsMigrationTest extends TestCase
{
    use RefreshDatabase;
    use WithoutOptionsMigration;

    // Fails without: if (! $this->migrated()) { return $this->rows = [[], []]; } (Options::rows)
    public function test_a_host_that_has_not_run_the_migration_gets_the_configs_values_and_reads_no_row()
    {
        config(['plexus.max_steps' => 12, 'plexus.digest.to' => 'ops@example.com']);
        Exceptions::fake();
        $reads = 0;
        DB::listen(function (QueryExecuted $query) use (&$reads) {
            $reads += preg_match('/^select .* from [`"]plexus_(options|catalog_models)[`"]/', $query->sql);
        });

        $seen = $this->withoutOptionsMigration(function () {
            $options = $this->app->make(Options::class);

            return [
                Schema::hasTable('plexus_options'),
                $options->migrated(),
                $options->get('max_steps'),
                $options->get('digest.to'),
                $options->source('max_steps'),
            ];
        });

        $this->assertSame([false, false, 12, 'ops@example.com', ['from' => 'config', 'at' => null, 'actor' => null]], $seen);
        $this->assertSame(0, $reads);
        Exceptions::assertNothingReported();
        $this->assertTrue(Schema::hasTable('plexus_options'), 'The helper put the tables back.');
    }

    public function test_the_migration_rolled_back_is_put_back_and_the_packages_tables_are_left_empty_even_when_the_test_fails()
    {
        Flow::create(['slug' => 'support', 'name' => 'Support']);
        DB::table('plexus_options')->insert(['key' => 'max_steps', 'value' => '7', 'via' => 'code', 'updated_at' => '2026-12-07 10:00:00']);
        DB::table('plexus_catalog_models')->insert(['model' => 'claude-haiku-4-5', 'via' => 'code', 'updated_at' => '2026-12-07 10:00:00']);
        DB::table('plexus_option_changes')->insert(['subject' => 'max_steps', 'after' => '7', 'via' => 'code', 'created_at' => '2026-12-07 10:00:00']);

        try {
            $this->withoutOptionsMigration(fn () => throw new \RuntimeException('It failed inside.'));
        } catch (\RuntimeException) {
        }

        foreach (['plexus_options', 'plexus_catalog_models', 'plexus_option_changes'] as $table) {
            $this->assertTrue(Schema::connection(config('plexus.connection'))->hasTable($table), $table);
        }
        foreach (self::PLEXUS_TABLES as $table) {
            $this->assertSame(0, DB::connection(config('plexus.connection'))->table($table)->count(), $table);
        }
    }

    // Fails without: Cache::forget('plexus:options-table'); Cache::forget('plexus:catalog-table'); (WithoutOptionsMigration)
    public function test_the_helper_forgets_the_tables_seen_when_it_drops_them_and_when_it_puts_them_back()
    {
        Cache::forever('plexus:options-table', true);
        Cache::forever('plexus:catalog-table', true);

        $inside = $this->withoutOptionsMigration(function () {
            $seen = [Cache::has('plexus:options-table'), Cache::has('plexus:catalog-table')];
            // A check made while the tables were gone would remember nothing; a stale key is put back to be forgotten.
            Cache::forever('plexus:options-table', true);
            Cache::forever('plexus:catalog-table', true);

            return $seen;
        });

        $this->assertSame([false, false], $inside);
        $this->assertFalse(Cache::has('plexus:options-table'));
        $this->assertFalse(Cache::has('plexus:catalog-table'));
    }
}
