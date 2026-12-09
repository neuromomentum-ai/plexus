<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * The library read where no transaction is open, as a request of the dashboard reads it: the rows are read first, one
 * query, and the schema is asked only when that read fails. Without RefreshDatabase, whose transaction every other
 * test runs in; the schema is migrated afresh here, and nothing is left behind.
 */
class LibraryOutsideATransactionTest extends TestCase
{
    use WithoutSkillsMigration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh');
        config(['plexus.skills.paths' => []]);
    }

    /** A library that notes each time it reads its rows. */
    private function watched(): Library
    {
        return new class extends Library
        {
            public int $reads = 0;

            protected function rows(): array
            {
                $this->reads++;

                return parent::rows();
            }
        };
    }

    public function test_with_the_table_the_rows_are_read_in_one_query_and_the_schema_is_not_asked()
    {
        $connection = DB::connection(config('plexus.connection'));
        $this->assertSame(0, $connection->transactionLevel());
        $library = $this->watched();

        $connection->enableQueryLog();
        $library->all();
        $queries = array_column($connection->getQueryLog(), 'query');
        $connection->disableQueryLog();

        $this->assertSame(1, $library->reads);
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('plexus_skills', $queries[0]);
    }

    public function test_without_the_table_the_read_is_tried_first_and_the_library_holds_nothing()
    {
        $library = $this->watched();

        $listed = $this->withoutSkillsTable(fn () => $library->all());

        $this->assertSame([], $listed);
        $this->assertSame(1, $library->reads);
    }
}
