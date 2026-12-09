<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Tests\Support\WithoutKnowledgeMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * The library of knowledge read where no transaction is open, as a request of the dashboard reads it: the read is
 * made first and the schema is asked only when it fails. Without RefreshDatabase, whose transaction every other test
 * runs in; the schema is migrated afresh here, and nothing is left behind.
 */
class KnowledgeLibraryOutsideATransactionTest extends TestCase
{
    use WithoutKnowledgeMigration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh');
    }

    public function test_with_the_tables_the_bases_are_read_without_the_schema_being_asked()
    {
        $connection = DB::connection(config('plexus.connection'));
        $this->assertSame(0, $connection->transactionLevel());

        $connection->enableQueryLog();
        (new KnowledgeLibrary)->bases();
        $queries = array_column($connection->getQueryLog(), 'query');
        $connection->disableQueryLog();

        $this->assertNotSame([], $queries);
        foreach ($queries as $query) {
            $this->assertStringContainsString('plexus_knowledge_', $query);
            $this->assertStringNotContainsString('sqlite_master', $query);
            $this->assertStringNotContainsString('information_schema', $query);
        }
    }

    public function test_without_the_tables_the_read_is_tried_first_and_the_library_holds_nothing()
    {
        $this->withoutKnowledgeMigration(function () {
            $this->assertSame([], (new KnowledgeLibrary)->bases());
            $this->assertNull((new KnowledgeLibrary)->documents('x'));
        });
    }

    /** Where no transaction is open the read fails and the schema is asked after it: that branch must report nothing either. */
    public function test_the_dashboards_two_reads_without_the_tables_answer_and_report_nothing()
    {
        $this->app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e;

            return false;
        });

        $this->withoutKnowledgeMigration(function () {
            $this->assertSame(0, DB::connection(config('plexus.connection'))->transactionLevel());
            $this->getJson('/plexus/api/knowledge')->assertOk()->assertExactJson(['bases' => [], 'can' => ['edit' => false], 'actor' => null]);
            $this->getJson('/plexus/api/knowledge/faq')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        });

        $this->assertSame([], $reported);
    }

    public function test_a_failure_of_another_cause_is_thrown_on()
    {
        $library = new class extends KnowledgeLibrary
        {
            protected function readBases(): array
            {
                throw new QueryException(config('plexus.connection') ?? 'testing', 'select 1', [], new \RuntimeException('Another cause.'));
            }
        };

        $this->expectException(QueryException::class);
        $library->bases();
    }
}
