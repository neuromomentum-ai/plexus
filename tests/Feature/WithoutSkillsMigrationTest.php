<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The helpers that roll the skills migration back leave the schema and the rows as a test after them needs them. */
class WithoutSkillsMigrationTest extends TestCase
{
    use RefreshDatabase;
    use WithoutSkillsMigration;

    private function version(string $slug = 'support'): Version
    {
        return Version::draft(Flow::create(['slug' => $slug, 'name' => 'Support']), Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'hello']],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->app->make(Registry::class)));
    }

    private function assertPutBack(): void
    {
        $schema = Schema::connection(config('plexus.connection'));
        $this->assertTrue($schema->hasTable('plexus_skills'));
        $this->assertTrue($schema->hasColumn('plexus_versions', 'skills'));
        foreach (self::PLEXUS_TABLES as $table) {
            $this->assertSame(0, DB::connection(config('plexus.connection'))->table($table)->count(), $table);
        }
    }

    public function test_the_migration_rolled_back_is_put_back_and_the_packages_tables_are_left_empty()
    {
        $this->version();

        $this->withoutSkillsMigration(fn () => $this->version('inside'));

        $this->assertPutBack();
    }

    public function test_the_table_dropped_is_put_back_and_the_packages_tables_are_left_empty()
    {
        $this->version();

        $this->withoutSkillsTable(fn () => null);

        $this->assertPutBack();
    }

    public function test_a_test_that_fails_inside_still_puts_everything_back()
    {
        $this->version();

        try {
            $this->withoutSkillsMigration(fn () => throw new \RuntimeException('It failed inside.'));
        } catch (\RuntimeException) {
        }

        $this->assertPutBack();
    }
}
