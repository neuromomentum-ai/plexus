<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Tick;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\WithoutAgentTokensMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutCopiesMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutHaltsMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutTicksMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutWaitsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\VersionCopies;

class SchemaTest extends TestCase
{
    use RefreshDatabase;
    use WithoutAgentTokensMigration;
    use WithoutChainMigration;
    use WithoutCopiesMigration;
    use WithoutHaltsMigration;
    use WithoutTicksMigration;
    use WithoutWaitsMigration;

    /** @return list<array{list<string>, bool}> each index of the table as its columns and whether it is unique */
    private function indexes(string $table): array
    {
        return array_map(fn (array $index) => [$index['columns'], $index['unique']], Schema::getIndexes($table));
    }

    public function test_the_tables_are_indexed_for_the_reads_the_engine_and_a_dashboard_make()
    {
        // A foreign key makes no index on PostgreSQL or SQLite, so every one that is read by is indexed here.
        $this->assertContains([['run_id', 'sequence'], true], $this->indexes('plexus_steps'));
        $this->assertContains([['thread_id', 'id'], false], $this->indexes('plexus_messages'));
        $this->assertContains([['run_id'], false], $this->indexes('plexus_messages'));
        $this->assertContains([['flow_id', 'started_at'], false], $this->indexes('plexus_runs'));
        $this->assertContains([['version_id'], false], $this->indexes('plexus_runs'));
        $this->assertContains([['thread_id'], false], $this->indexes('plexus_runs'));
        $this->assertContains([['flow_id', 'thread_key'], true], $this->indexes('plexus_threads'));
    }

    public function test_every_index_name_fits_every_database_with_room_for_a_prefix()
    {
        // MySQL and MariaDB refuse a name over 64 characters and PostgreSQL cuts one over 63; a connection's table
        // prefix is put before each name, so 48 leaves fifteen characters for it.
        $tables = ['flows', 'versions', 'threads', 'runs', 'messages', 'steps', 'evaluations', 'evaluation_results'];
        foreach ($tables as $table) {
            foreach (Schema::getIndexes('plexus_'.$table) as $index) {
                $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
            }
        }
        $this->assertContains([['evaluation_id', 'case_id', 'run_index'], true], $this->indexes('plexus_evaluation_results'));
    }

    public function test_reserved_words_are_not_column_names_and_steps_and_runs_are_timed()
    {
        $this->assertTrue(Schema::hasColumns('plexus_threads', ['thread_key']));
        $this->assertFalse(Schema::hasColumn('plexus_threads', 'key'));
        $this->assertTrue(Schema::hasColumns('plexus_runs', ['triggered_by', 'duration_ms']));
        $this->assertFalse(Schema::hasColumn('plexus_runs', 'trigger'));
        $this->assertTrue(Schema::hasColumn('plexus_steps', 'duration_ms'));
    }

    public function test_a_run_has_columns_for_when_it_was_asked_for_and_for_its_key()
    {
        $this->assertTrue(Schema::hasColumns('plexus_runs', ['queued_at', 'request_key']));
        // A reserved word is no column name: the run's key is request_key, as a thread's is thread_key.
        $this->assertFalse(Schema::hasColumn('plexus_runs', 'key'));
        $this->assertContains([['flow_id', 'request_key'], true], $this->indexes('plexus_runs'));
        $this->assertSame('plexus_runs_flow_request_key_unique', collect(Schema::getIndexes('plexus_runs'))->firstWhere('columns', ['flow_id', 'request_key'])['name']);
        foreach (Schema::getIndexes('plexus_runs') as $index) {
            $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
        }
    }

    public function test_the_queued_migration_runs_after_the_earlier_ones_on_a_database_that_holds_rows()
    {
        // As the skills migration's test: rolled back and run again over a flow, a version and a run that exist, the
        // schema put back and the flow deleted whatever the result, since MariaDB and MySQL commit a schema change at once.
        $migration = require __DIR__.'/../../database/migrations/2026_12_04_000001_add_queued_at_and_request_key_to_plexus_runs.php';
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $columns = ['id', 'flow_id', 'version_id', 'thread_id', 'triggered_by', 'caller', 'tag', 'status', 'input', 'output', 'error', 'failure', 'cost_usd', 'started_at', 'finished_at', 'duration_ms', 'digested_at'];

        try {
            $id = DB::table('plexus_runs')->insertGetId([
                'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual',
                'status' => 'done', 'input' => '{"text":"Hi"}', 'started_at' => now(),
            ]);
            $before = (array) DB::table('plexus_runs')->where('id', $id)->first($columns);
            $migration->down();

            $this->assertFalse(Schema::hasColumn('plexus_runs', 'queued_at'));
            $this->assertFalse(Schema::hasColumn('plexus_runs', 'request_key'));

            $migration->up();

            $after = DB::table('plexus_runs')->where('id', $id)->first([...$columns, 'queued_at', 'request_key']);
            $this->assertNull($after->queued_at);
            $this->assertNull($after->request_key);
            unset($after->queued_at, $after->request_key);
            $this->assertSame($before, (array) $after);
        } finally {
            if (! Schema::hasColumn('plexus_runs', 'queued_at')) {
                $migration->up();
            }
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }
    }

    public function test_the_queued_columns_are_added_as_nullable_and_the_key_is_unique_in_its_flow_on_mysql_and_mariadb()
    {
        $this->app['config']->set('database.connections.maria', [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'none', 'username' => 'none', 'password' => '',
        ]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('maria');

        try {
            $migration = require __DIR__.'/../../database/migrations/2026_12_04_000001_add_queued_at_and_request_key_to_plexus_runs.php';
            $queries = DB::connection('maria')->pretend(fn () => $migration->up());
        } finally {
            DB::setDefaultConnection($default);
        }

        $sql = implode("\n", array_column($queries, 'query'));
        $this->assertMatchesRegularExpression('/add `queued_at` timestamp null/', $sql);
        $this->assertMatchesRegularExpression('/add `request_key` varchar\(191\) null/', $sql);
        $this->assertStringContainsString('plexus_runs_flow_request_key_unique', $sql);
    }

    public function test_a_step_has_a_column_for_what_its_node_was_given()
    {
        $this->assertTrue(Schema::hasColumn('plexus_steps', 'input'));
    }

    public function test_an_evaluation_has_a_column_for_when_a_replay_resumed_it()
    {
        $this->assertTrue(Schema::hasColumns('plexus_evaluations', ['started_at', 'resumed_at', 'finished_at']));
    }

    public function test_an_evaluation_has_columns_for_its_limit_its_ending_and_its_turn()
    {
        $this->assertTrue(Schema::hasColumns('plexus_evaluations', ['limit_usd', 'ended_because', 'turn']));

        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $evaluation = Evaluation::create([
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'version_hash' => str_repeat('a', 64),
            'cases_hash' => str_repeat('b', 64), 'runs' => 1, 'started_at' => now(),
        ])->fresh();
        $this->assertNull($evaluation->limit_usd);
        $this->assertNull($evaluation->ended_because);
        $this->assertSame(0, $evaluation->turn);
    }

    public function test_rolling_the_last_migration_back_drops_the_three_columns_and_keeps_the_table()
    {
        // down() is run directly, not through migrate:rollback, and the columns are put back after: on MariaDB and
        // MySQL dropping a column commits at once, which the test's transaction cannot undo, and the schema is
        // migrated once per process, so every test after this one would find the columns gone.
        $migration = require __DIR__.'/../../database/migrations/2026_12_01_000001_add_limit_reason_and_turn_to_plexus_evaluations.php';

        try {
            $migration->down();

            $this->assertTrue(Schema::hasTable('plexus_evaluations'));
            $this->assertFalse(Schema::hasColumn('plexus_evaluations', 'limit_usd'));
            $this->assertFalse(Schema::hasColumn('plexus_evaluations', 'ended_because'));
            $this->assertFalse(Schema::hasColumn('plexus_evaluations', 'turn'));
            $this->assertTrue(Schema::hasColumn('plexus_evaluations', 'resumed_at'));
        } finally {
            if (! Schema::hasColumn('plexus_evaluations', 'limit_usd')) {
                $migration->up();
            }
        }
    }

    public function test_a_result_has_a_column_for_the_history_of_its_withdrawn_overrules()
    {
        $this->assertTrue(Schema::hasColumn('plexus_evaluation_results', 'overrule_history'));
    }

    public function test_rolling_the_overrule_history_back_drops_its_column_and_keeps_the_table()
    {
        // down() directly, and the column put back in a finally, as in the test of the rollback before this one:
        // MariaDB and MySQL commit a dropped column at once, and every test after this one reads the schema migrated
        // once.
        $migration = require __DIR__.'/../../database/migrations/2026_12_02_000001_add_overrule_history_to_plexus_evaluation_results.php';

        try {
            $migration->down();

            $this->assertTrue(Schema::hasTable('plexus_evaluation_results'));
            $this->assertFalse(Schema::hasColumn('plexus_evaluation_results', 'overrule_history'));
            $this->assertTrue(Schema::hasColumns('plexus_evaluation_results', ['overruled_at', 'overruled_by', 'overrule_note']));
        } finally {
            if (! Schema::hasColumn('plexus_evaluation_results', 'overrule_history')) {
                $migration->up();
            }
        }
    }

    public function test_the_library_has_a_table_of_skills_and_a_version_a_column_for_its_copies()
    {
        $this->assertTrue(Schema::hasColumns('plexus_skills', ['id', 'name', 'description', 'instructions', 'tools', 'author', 'created_at', 'updated_at']));
        $this->assertContains([['name'], true], $this->indexes('plexus_skills'));
        $this->assertTrue(Schema::hasColumn('plexus_versions', 'skills'));
        foreach (Schema::getIndexes('plexus_skills') as $index) {
            $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
        }
    }

    public function test_the_skills_migration_runs_after_the_earlier_ones_on_a_database_that_holds_rows()
    {
        // Rolled back and run again over a flow and a version that already exist, as a host upgrading would run it.
        // As for the migrations before it, MariaDB and MySQL commit each change of the schema at once, so the rows
        // made here are deleted in the finally and the schema is put back whatever the result.
        $migration = require __DIR__.'/../../database/migrations/2026_12_03_000001_create_plexus_skills_and_add_skills_to_plexus_versions.php';
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $columns = ['id', 'flow_id', 'number', 'graph', 'layout', 'knowledge', 'host', 'hash', 'state', 'note', 'author', 'evaluation'];

        try {
            $before = (array) DB::table('plexus_versions')->where('id', $version->getKey())->first($columns);
            $migration->down();

            $this->assertFalse(Schema::hasTable('plexus_skills'));
            $this->assertFalse(Schema::hasColumn('plexus_versions', 'skills'));

            $migration->up();

            $after = DB::table('plexus_versions')->where('id', $version->getKey())->first([...$columns, 'skills']);
            $this->assertNull($after->skills);
            unset($after->skills);
            $this->assertSame($before, (array) $after);
            $this->assertSame(0, DB::table('plexus_skills')->count());
        } finally {
            if (! Schema::hasTable('plexus_skills')) {
                $migration->up();
            }
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }
    }

    public function test_long_texts_fit_on_mysql_and_mariadb()
    {
        // The SQL a MySQL server would be sent (MariaDB takes the same column types), made without one:
        // pretend() never connects. The mariadb driver asks the server's version for a uuid column, so cannot.
        $this->app['config']->set('database.connections.maria', [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'none', 'username' => 'none', 'password' => '',
        ]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('maria');

        try {
            $migration = require __DIR__.'/../../database/migrations/2026_11_27_000001_create_plexus_tables.php';
            $queries = DB::connection('maria')->pretend(fn () => $migration->up());
        } finally {
            DB::setDefaultConnection($default);
        }

        $sql = implode("\n", array_column($queries, 'query'));
        $this->assertMatchesRegularExpression('/create table `plexus_messages` \(.*`text` longtext not null/', $sql);
        $this->assertMatchesRegularExpression('/create table `plexus_steps` \(.*`error` longtext null/', $sql);
        $this->assertMatchesRegularExpression('/create table `plexus_runs` \(.*`error` longtext null/', $sql);
    }

    public function test_the_library_has_tables_of_knowledge_bases_and_their_documents()
    {
        $this->assertTrue(Schema::hasColumns('plexus_knowledge_bases', ['id', 'name', 'description', 'author', 'created_at', 'updated_at']));
        $this->assertContains([['name'], true], $this->indexes('plexus_knowledge_bases'));
        $this->assertTrue(Schema::hasColumns('plexus_knowledge_documents', ['id', 'base_id', 'position', 'name', 'text', 'bytes', 'author', 'created_at', 'updated_at']));
        // Not unique, and none on the name: a collation that ignores case would refuse "A.txt" beside "a.txt".
        $this->assertContains([['base_id', 'position'], false], $this->indexes('plexus_knowledge_documents'));
        $this->assertSame('plexus_knowledge_documents_place_index', collect(Schema::getIndexes('plexus_knowledge_documents'))->firstWhere('columns', ['base_id', 'position'])['name']);
        $this->assertNotContains([['name'], true], $this->indexes('plexus_knowledge_documents'));
        foreach (['plexus_knowledge_bases', 'plexus_knowledge_documents'] as $table) {
            foreach (Schema::getIndexes($table) as $index) {
                $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
            }
        }
    }

    public function test_the_knowledge_migration_runs_after_the_earlier_ones_on_a_database_that_holds_rows()
    {
        // As the skills migration's test: rolled back and run again over a flow and a version that exist, the schema
        // put back and the flow deleted whatever the result, since MariaDB and MySQL commit a schema change at once.
        $migration = require __DIR__.'/../../database/migrations/2026_12_03_000002_create_plexus_knowledge_bases_and_documents.php';
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $columns = ['id', 'flow_id', 'number', 'graph', 'layout', 'knowledge', 'host', 'hash', 'state', 'note', 'author', 'evaluation', 'skills'];

        try {
            $before = (array) DB::table('plexus_versions')->where('id', $version->getKey())->first($columns);
            $migration->down();

            $this->assertFalse(Schema::hasTable('plexus_knowledge_bases'));
            $this->assertFalse(Schema::hasTable('plexus_knowledge_documents'));

            $migration->up();

            $this->assertSame($before, (array) DB::table('plexus_versions')->where('id', $version->getKey())->first($columns));
            $this->assertSame(0, DB::table('plexus_knowledge_bases')->count());
            $this->assertSame(0, DB::table('plexus_knowledge_documents')->count());
        } finally {
            if (! Schema::hasTable('plexus_knowledge_bases')) {
                $migration->up();
            }
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }
    }

    public function test_a_documents_text_is_a_long_text_on_mysql_and_mariadb()
    {
        $this->app['config']->set('database.connections.maria', [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'none', 'username' => 'none', 'password' => '',
        ]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('maria');

        try {
            $migration = require __DIR__.'/../../database/migrations/2026_12_03_000002_create_plexus_knowledge_bases_and_documents.php';
            $queries = DB::connection('maria')->pretend(fn () => $migration->up());
        } finally {
            DB::setDefaultConnection($default);
        }

        $sql = implode("\n", array_column($queries, 'query'));
        $this->assertMatchesRegularExpression('/create table `plexus_knowledge_documents` \(.*`text` longtext not null/', $sql);
    }

    public function test_the_hook_tokens_migration_adds_one_table_and_touches_nothing_that_was_there()
    {
        $migration = require __DIR__.'/../../database/migrations/2026_12_04_000002_create_plexus_hook_tokens.php';
        $source = file_get_contents(__DIR__.'/../../database/migrations/2026_12_04_000002_create_plexus_hook_tokens.php');
        $others = ['plexus_flows', 'plexus_versions', 'plexus_threads', 'plexus_runs', 'plexus_messages', 'plexus_steps', 'plexus_evaluations', 'plexus_evaluation_results', 'plexus_skills', 'plexus_knowledge_bases', 'plexus_knowledge_documents'];
        $shape = fn () => array_map(fn (string $table) => [Schema::getColumns($table), Schema::getIndexes($table)], $others);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        try {
            DB::table('plexus_runs')->insert(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'chat', 'status' => 'done', 'input' => '{"text":"Hi"}', 'started_at' => '2026-12-04 18:00:00']);
            $rows = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $others);
            [$shaped, $held] = [$shape(), $rows()];

            $migration->down();
            $this->assertFalse(Schema::hasTable('plexus_hook_tokens'));
            $this->assertSame([$shaped, $held], [$shape(), $rows()], 'Rolling it back touched another table.');

            $migration->up();
            $this->assertTrue(Schema::hasTable('plexus_hook_tokens'));
            $this->assertSame([$shaped, $held], [$shape(), $rows()], 'Running it touched another table.');
            $this->assertSame(0, DB::table('plexus_hook_tokens')->count());
        } finally {
            if (! Schema::hasTable('plexus_hook_tokens')) {
                $migration->up();
            }
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }

        // The schema builder alone, and one table.
        foreach (['Schema::table', 'DB::', 'statement(', '->change(', 'unprepared('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
        $this->assertSame(1, substr_count($source, 'Schema::create('));
    }

    public function test_the_hook_tokens_table_has_these_columns_and_these_indexes()
    {
        $columns = array_column(Schema::getColumns('plexus_hook_tokens'), 'name');
        sort($columns);
        $this->assertSame(['author', 'created_at', 'flow_id', 'id', 'last_four', 'last_used_at', 'name', 'token_hash'], $columns);
        // A reserved word, or a word a reader could take for the secret itself, is no column name.
        foreach (['key', 'token', 'hash', 'name_key', 'secret'] as $word) {
            $this->assertFalse(Schema::hasColumn('plexus_hook_tokens', $word), $word);
        }

        $this->assertContains([['token_hash'], true], $this->indexes('plexus_hook_tokens'));
        $this->assertContains([['flow_id', 'name'], true], $this->indexes('plexus_hook_tokens'));
        $names = [];
        foreach (Schema::getIndexes('plexus_hook_tokens') as $index) {
            $names[$index['name']] = $index['columns'];
            $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
        }
        $this->assertSame(['token_hash'], $names['plexus_hook_tokens_token_hash_unique'] ?? null);
        $this->assertSame(['flow_id', 'name'], $names['plexus_hook_tokens_flow_name_unique'] ?? null);
    }

    /** @return list<string> the statements a connection of this driver would be sent for the hook tokens' migration */
    private function hookTokensSql(string $driver): array
    {
        $this->app['config']->set('database.connections.pretended', $driver === 'pgsql'
            ? ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'none', 'username' => 'none', 'password' => '']
            : ['driver' => $driver, 'host' => '127.0.0.1', 'database' => 'none', 'username' => 'none', 'password' => '']);
        // Laravel keeps a connection under its name: one left by a pass of another driver would answer this one.
        DB::purge('pretended');
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pretended');

        try {
            $migration = require __DIR__.'/../../database/migrations/2026_12_04_000002_create_plexus_hook_tokens.php';

            return array_column(DB::connection('pretended')->pretend(fn () => $migration->up()), 'query');
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    public function test_the_hook_tokens_timestamps_are_nullable_and_have_no_server_default_on_mysql_and_mariadb()
    {
        // Before MariaDB 10.10 a first timestamp column that is not null is given ON UPDATE CURRENT_TIMESTAMP by the
        // server, and a write of last_used_at would then move created_at: this holds the SQL that is sent.
        foreach (['mysql', 'mariadb'] as $driver) {
            $sql = implode("\n", $this->hookTokensSql($driver));
            $this->assertSame($driver, DB::connection('pretended')->getDriverName(), 'The pass pretends on its own driver.');

            $this->assertStringContainsString('`created_at` timestamp null', $sql, $driver);
            $this->assertStringContainsString('`last_used_at` timestamp null', $sql, $driver);
            $this->assertStringContainsString('`token_hash` char(64) not null', $sql, $driver);
            $this->assertStringContainsString('on delete cascade', $sql, $driver);
            $this->assertStringNotContainsStringIgnoringCase('on update', $sql, $driver);
            $this->assertStringNotContainsStringIgnoringCase('default current_timestamp', $sql, $driver);
        }
    }

    public function test_the_hook_tokens_table_is_made_alone_with_its_keys_on_postgresql()
    {
        $statements = $this->hookTokensSql('pgsql');
        $sql = implode("\n", $statements);

        $this->assertSame(1, substr_count($sql, 'create table "plexus_hook_tokens"'));
        $this->assertStringContainsString('on delete cascade', $sql);
        $this->assertSame(2, substr_count($sql, ' unique ('));
        foreach ($statements as $statement) {
            $this->assertStringContainsString('"plexus_hook_tokens"', $statement);
        }
    }

    public function test_the_settings_changes_table_has_these_columns_and_its_index_by_flow()
    {
        $columns = array_column(Schema::getColumns('plexus_settings_changes'), 'name');
        sort($columns);
        $this->assertSame(['actor', 'after', 'before', 'created_at', 'flow_id', 'id', 'via'], $columns);

        $this->assertContains([['flow_id', 'id'], false], $this->indexes('plexus_settings_changes'));
        foreach (Schema::getIndexes('plexus_settings_changes') as $index) {
            $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
        }
    }

    public function test_the_settings_changes_migration_adds_one_table_and_touches_nothing_that_was_there()
    {
        $path = __DIR__.'/../../database/migrations/2026_12_05_000001_create_plexus_settings_changes.php';
        $migration = require $path;
        $source = file_get_contents($path);
        $others = ['plexus_flows', 'plexus_versions', 'plexus_threads', 'plexus_runs', 'plexus_messages', 'plexus_steps', 'plexus_evaluations', 'plexus_evaluation_results', 'plexus_skills', 'plexus_knowledge_bases', 'plexus_knowledge_documents', 'plexus_hook_tokens'];
        $shape = fn () => array_map(fn (string $table) => [Schema::getColumns($table), Schema::getIndexes($table)], $others);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        try {
            DB::table('plexus_runs')->insert(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'chat', 'status' => 'done', 'input' => '{"text":"Hi"}', 'started_at' => '2026-12-05 18:00:00']);
            $rows = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $others);
            [$shaped, $held] = [$shape(), $rows()];

            $migration->down();
            $this->assertFalse(Schema::hasTable('plexus_settings_changes'));
            $this->assertSame([$shaped, $held], [$shape(), $rows()], 'Rolling it back touched another table.');

            $migration->up();
            $this->assertTrue(Schema::hasTable('plexus_settings_changes'));
            $this->assertSame([$shaped, $held], [$shape(), $rows()], 'Running it touched another table.');
            $this->assertSame(0, DB::table('plexus_settings_changes')->count());
        } finally {
            if (! Schema::hasTable('plexus_settings_changes')) {
                $migration->up();
            }
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }

        // The schema builder alone, and one table.
        foreach (['Schema::table', 'DB::', 'statement(', '->change(', 'unprepared('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
        $this->assertSame(1, substr_count($source, 'Schema::create('));
    }

    public function test_the_case_changes_table_has_these_columns_and_its_index_by_flow()
    {
        $columns = Schema::getColumns('plexus_case_changes');
        $names = array_column($columns, 'name');
        sort($names);
        $this->assertSame(['actor', 'after', 'before', 'created_at', 'flow_id', 'hash_after', 'hash_before', 'id', 'via'], $names);

        // A set can be large: before and after are text of any length on every database, not json.
        foreach ($columns as $column) {
            if (in_array($column['name'], ['before', 'after'], true)) {
                $this->assertContains($column['type_name'], ['text', 'longtext'], $column['name']);
                $this->assertTrue($column['nullable'], $column['name']);
            }
            if (in_array($column['name'], ['hash_before', 'hash_after'], true)) {
                $this->assertTrue($column['nullable'], $column['name']);
            }
        }

        $this->assertContains([['flow_id', 'id'], false], $this->indexes('plexus_case_changes'));
        foreach (Schema::getIndexes('plexus_case_changes') as $index) {
            $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
        }
    }

    public function test_the_case_changes_migration_adds_one_table_and_touches_nothing_that_was_there()
    {
        $path = __DIR__.'/../../database/migrations/2026_12_06_000001_create_plexus_case_changes.php';
        $migration = require $path;
        $source = file_get_contents($path);
        $others = ['plexus_flows', 'plexus_versions', 'plexus_threads', 'plexus_runs', 'plexus_messages', 'plexus_steps', 'plexus_evaluations', 'plexus_evaluation_results', 'plexus_skills', 'plexus_knowledge_bases', 'plexus_knowledge_documents', 'plexus_hook_tokens', 'plexus_settings_changes'];
        $shape = fn () => array_map(fn (string $table) => [Schema::getColumns($table), Schema::getIndexes($table)], $others);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        try {
            DB::table('plexus_runs')->insert(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'chat', 'status' => 'done', 'input' => '{"text":"Hi"}', 'started_at' => '2026-12-06 18:00:00']);
            DB::table('plexus_settings_changes')->insert(['flow_id' => $version->flow_id, 'via' => 'code', 'after' => '{"time_limit":30}', 'created_at' => '2026-12-06 18:00:00']);
            $rows = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $others);
            [$shaped, $held] = [$shape(), $rows()];

            $migration->down();
            $this->assertFalse(Schema::hasTable('plexus_case_changes'));
            $this->assertSame([$shaped, $held], [$shape(), $rows()], 'Rolling it back touched another table.');

            $migration->up();
            $this->assertTrue(Schema::hasTable('plexus_case_changes'));
            $this->assertSame([$shaped, $held], [$shape(), $rows()], 'Running it touched another table.');
            $this->assertSame(0, DB::table('plexus_case_changes')->count());
        } finally {
            if (! Schema::hasTable('plexus_case_changes')) {
                $migration->up();
            }
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }

        // The schema builder alone, and one table.
        foreach (['Schema::table', 'DB::', 'statement(', '->change(', 'unprepared('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
        $this->assertSame(1, substr_count($source, 'Schema::create('));
    }

    public function test_the_thread_entries_table_has_these_columns_and_its_index_by_thread()
    {
        $columns = Schema::getColumns('plexus_thread_entries');
        $names = array_column($columns, 'name');
        sort($names);
        $this->assertSame(['after_run_id', 'answered', 'asked', 'created_at', 'data', 'id', 'kind', 'thread_id'], $names);

        foreach ($columns as $column) {
            // What was asked and answered can be long: text of any length on every database.
            if (in_array($column['name'], ['asked', 'answered'], true)) {
                $this->assertContains($column['type_name'], ['text', 'longtext'], $column['name']);
            }
            $nullable = in_array($column['name'], ['asked', 'answered', 'data', 'after_run_id', 'created_at'], true);
            $this->assertSame($nullable, $column['nullable'], $column['name']);
        }

        $this->assertContains([['thread_id', 'id'], false], $this->indexes('plexus_thread_entries'));
        foreach (Schema::getIndexes('plexus_thread_entries') as $index) {
            $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
        }

        // The thread is a foreign key that goes with its thread; the run the entry followed is none, so a pruned run
        // leaves it as it was.
        $keys = array_map(fn (array $key) => [$key['columns'], $key['foreign_table'], $key['on_delete']], Schema::getForeignKeys('plexus_thread_entries'));
        $this->assertCount(1, $keys);
        $this->assertSame(['thread_id'], $keys[0][0]);
        $this->assertStringEndsWith('plexus_threads', $keys[0][1]);
        $this->assertSame('cascade', strtolower($keys[0][2]));
    }

    public function test_the_thread_entries_migration_adds_one_table_and_touches_nothing_that_was_there()
    {
        $path = __DIR__.'/../../database/migrations/2026_12_06_000003_create_plexus_thread_entries.php';
        $migration = require $path;
        $source = file_get_contents($path);
        $others = ['plexus_flows', 'plexus_versions', 'plexus_threads', 'plexus_runs', 'plexus_messages', 'plexus_steps', 'plexus_evaluations', 'plexus_evaluation_results', 'plexus_skills', 'plexus_knowledge_bases', 'plexus_knowledge_documents', 'plexus_hook_tokens', 'plexus_settings_changes', 'plexus_case_changes', 'plexus_knowledge_changes'];
        $shape = fn () => array_map(fn (string $table) => [Schema::getColumns($table), Schema::getIndexes($table)], $others);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        try {
            $thread = '01890000-0000-7000-8000-000000000042';
            DB::table('plexus_threads')->insert(['id' => $thread, 'flow_id' => $version->flow_id, 'thread_key' => 'user-42', 'created_at' => '2026-12-06 18:00:00', 'updated_at' => '2026-12-06 18:00:00']);
            $run = DB::table('plexus_runs')->insertGetId(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'thread_id' => $thread, 'triggered_by' => 'chat', 'status' => 'done', 'input' => '{"text":"Hi"}', 'started_at' => '2026-12-06 18:00:00']);
            DB::table('plexus_messages')->insert(['thread_id' => $thread, 'run_id' => $run, 'role' => 'user', 'text' => 'Hi', 'created_at' => '2026-12-06 18:00:00', 'updated_at' => '2026-12-06 18:00:00']);
            DB::table('plexus_case_changes')->insert(['flow_id' => $version->flow_id, 'via' => 'code', 'after' => '{"schema":1,"cases":[]}', 'created_at' => '2026-12-06 18:00:00']);
            $rows = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $others);
            [$shaped, $held] = [$shape(), $rows()];

            $migration->down();
            $this->assertFalse(Schema::hasTable('plexus_thread_entries'));
            $this->assertSame([$shaped, $held], [$shape(), $rows()], 'Rolling it back touched another table.');

            $migration->up();
            $this->assertTrue(Schema::hasTable('plexus_thread_entries'));
            $this->assertSame([$shaped, $held], [$shape(), $rows()], 'Running it touched another table.');
            $this->assertSame(0, DB::table('plexus_thread_entries')->count());
        } finally {
            if (! Schema::hasTable('plexus_thread_entries')) {
                $migration->up();
            }
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }

        // The schema builder alone, and one table.
        foreach (['Schema::table', 'DB::', 'statement(', '->change(', 'unprepared('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
        $this->assertSame(1, substr_count($source, 'Schema::create('));
    }

    // Fails without: the migration 2026_12_06_000002_create_plexus_knowledge_changes
    public function test_the_knowledge_changes_table_has_these_columns_and_no_foreign_key()
    {
        $columns = Schema::getColumns('plexus_knowledge_changes');
        $names = array_column($columns, 'name');
        sort($names);
        $this->assertSame(['action', 'actor', 'base', 'created_at', 'document', 'id', 'via'], $names);

        $nullable = array_column($columns, 'nullable', 'name');
        $this->assertSame([false, true, false, true, false], [$nullable['base'], $nullable['document'], $nullable['action'], $nullable['actor'], $nullable['via']]);
        // What a row names is gone once it is written: the base or the document it records the delete of.
        $this->assertSame([], Schema::getForeignKeys('plexus_knowledge_changes'));
    }

    // Fails without: the migration 2026_12_06_000002_create_plexus_knowledge_changes
    public function test_the_knowledge_changes_migration_adds_one_table_and_touches_nothing_that_was_there()
    {
        $path = __DIR__.'/../../database/migrations/2026_12_06_000002_create_plexus_knowledge_changes.php';
        $migration = require $path;
        $source = file_get_contents($path);
        $others = ['plexus_flows', 'plexus_versions', 'plexus_threads', 'plexus_runs', 'plexus_messages', 'plexus_steps', 'plexus_evaluations', 'plexus_evaluation_results', 'plexus_skills', 'plexus_knowledge_bases', 'plexus_knowledge_documents', 'plexus_hook_tokens', 'plexus_settings_changes', 'plexus_case_changes', 'plexus_thread_entries'];
        $shape = fn () => array_map(fn (string $table) => [Schema::getColumns($table), Schema::getIndexes($table)], $others);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        try {
            DB::table('plexus_runs')->insert(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'chat', 'status' => 'done', 'input' => '{"text":"Hi"}', 'started_at' => '2026-12-06 18:00:00']);
            $base = DB::table('plexus_knowledge_bases')->insertGetId(['name' => 'faq', 'created_at' => '2026-12-06 18:00:00', 'updated_at' => '2026-12-06 18:00:00']);
            DB::table('plexus_knowledge_documents')->insert(['base_id' => $base, 'position' => 0, 'name' => 'a.txt', 'text' => 'x', 'bytes' => 1, 'created_at' => '2026-12-06 18:00:00', 'updated_at' => '2026-12-06 18:00:00']);
            $rows = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $others);
            [$shaped, $held] = [$shape(), $rows()];

            $migration->down();
            $this->assertFalse(Schema::hasTable('plexus_knowledge_changes'));
            $this->assertSame([$shaped, $held], [$shape(), $rows()], 'Rolling it back touched another table.');

            $migration->up();
            $this->assertTrue(Schema::hasTable('plexus_knowledge_changes'));
            $this->assertSame([$shaped, $held], [$shape(), $rows()], 'Running it touched another table.');
            $this->assertSame(0, DB::table('plexus_knowledge_changes')->count());
        } finally {
            if (! Schema::hasTable('plexus_knowledge_changes')) {
                $migration->up();
            }
            DB::table('plexus_knowledge_documents')->delete();
            DB::table('plexus_knowledge_bases')->delete();
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }

        // The schema builder alone, and one table.
        foreach (['Schema::table', 'DB::', 'statement(', '->change(', 'unprepared(', '->foreign', 'constrained('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
        $this->assertSame(1, substr_count($source, 'Schema::create('));
    }

    // Fails without: the migration 2026_12_07_000001_create_plexus_options
    public function test_the_options_tables_have_these_columns_and_no_foreign_key()
    {
        $tables = [
            'plexus_options' => ['actor' => true, 'id' => false, 'key' => false, 'updated_at' => true, 'value' => false, 'via' => false],
            'plexus_catalog_models' => ['actor' => true, 'added' => false, 'id' => false, 'is_default' => false, 'model' => false, 'off' => false, 'prices' => true, 'provider' => true, 'temperature' => true, 'updated_at' => true, 'via' => false],
            'plexus_option_changes' => ['actor' => true, 'after' => true, 'before' => true, 'created_at' => true, 'id' => false, 'subject' => false, 'via' => false],
        ];
        foreach ($tables as $table => $nullable) {
            $columns = array_column(Schema::getColumns($table), 'nullable', 'name');
            ksort($columns);
            $this->assertSame($nullable, $columns, $table);
            // What a row names is a key of the config or a model's id, never a row of another table.
            $this->assertSame([], Schema::getForeignKeys($table), $table);
            foreach (Schema::getIndexes($table) as $index) {
                $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
            }
        }

        // One row a key and one a model; the changes are read newest first, by the primary key.
        $this->assertContains([['key'], true], $this->indexes('plexus_options'));
        $this->assertContains([['model'], true], $this->indexes('plexus_catalog_models'));
        $this->assertContains([['id'], true], $this->indexes('plexus_option_changes'));
        // A model's three marks are off until one is set.
        DB::table('plexus_catalog_models')->insert(['model' => 'claude-haiku-4-5', 'via' => 'code']);
        $marks = (array) DB::table('plexus_catalog_models')->first(['added', 'off', 'is_default']);
        $this->assertSame(['added' => false, 'off' => false, 'is_default' => false], array_map(fn ($mark) => (bool) $mark, $marks));
    }

    // Fails without: the migration 2026_12_07_000001_create_plexus_options
    public function test_the_options_migration_adds_three_tables_and_touches_nothing_that_was_there()
    {
        $path = __DIR__.'/../../database/migrations/2026_12_07_000001_create_plexus_options.php';
        $migration = require $path;
        $source = file_get_contents($path);
        $mine = ['plexus_options', 'plexus_catalog_models', 'plexus_option_changes'];
        $others = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_') && ! in_array($name, $mine, true))->sort()->values()->all();
        $this->assertCount(25, $others);
        $shape = fn () => array_map(fn (string $table) => [Schema::getColumns($table), Schema::getIndexes($table)], $others);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        try {
            DB::table('plexus_runs')->insert(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'chat', 'status' => 'done', 'input' => '{"text":"Hi"}', 'started_at' => '2026-12-07 18:00:00']);
            DB::table('plexus_settings_changes')->insert(['flow_id' => $version->flow_id, 'via' => 'code', 'after' => '{"time_limit":30}', 'created_at' => '2026-12-07 18:00:00']);
            $rows = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $others);
            [$shaped, $held] = [$shape(), $rows()];

            $migration->down();
            foreach ($mine as $table) {
                $this->assertFalse(Schema::hasTable($table), $table);
            }
            $this->assertSame([$shaped, $held], [$shape(), $rows()], 'Rolling it back touched another table.');

            $migration->up();
            foreach ($mine as $table) {
                $this->assertTrue(Schema::hasTable($table), $table);
                $this->assertSame(0, DB::table($table)->count(), $table);
            }
            $this->assertSame([$shaped, $held], [$shape(), $rows()], 'Running it touched another table.');
        } finally {
            if (! Schema::hasTable('plexus_options')) {
                $migration->up();
            }
            // The options migration makes plexus_catalog_models without the column a later migration adds to it.
            (require __DIR__.'/../../database/migrations/2026_12_20_000001_add_temperature_to_plexus_catalog_models.php')->up();
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }

        // The schema builder alone, and three tables.
        foreach (['Schema::table', 'DB::', 'statement(', '->change(', 'unprepared(', '->foreign', 'constrained('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
        $this->assertSame(3, substr_count($source, 'Schema::create('));
    }

    // Fails without: the migration 2026_12_20_000001_add_temperature_to_plexus_catalog_models
    public function test_the_temperature_migration_adds_one_nullable_column_and_touches_nothing()
    {
        $path = __DIR__.'/../../database/migrations/2026_12_20_000001_add_temperature_to_plexus_catalog_models.php';
        $migration = require $path;
        $source = file_get_contents($path);
        $others = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_') && $name !== 'plexus_catalog_models')->sort()->values()->all();
        $shape = fn () => array_map(fn (string $table) => [Schema::getColumns($table), Schema::getIndexes($table)], $others);
        $models = fn () => DB::table('plexus_catalog_models')->orderBy('id')->get(['id', 'model', 'provider', 'prices', 'added', 'off', 'is_default', 'actor', 'via', 'updated_at'])->map(fn ($row) => (array) $row)->all();

        try {
            CatalogModel::create(['model' => 'gpt-5.2', 'provider' => 'openai', 'prices' => ['input' => 1], 'via' => 'code']);
            [$shaped, $held] = [$shape(), $models()];

            $migration->down();
            $this->assertFalse(Schema::hasColumn('plexus_catalog_models', 'temperature'));
            $this->assertSame([$shaped, $held], [$shape(), $models()], 'Rolling it back touched another table or a row.');

            $migration->up();
            $this->assertSame([$shaped, $held], [$shape(), $models()], 'Running it touched another table or a row.');
            $this->assertTrue(array_column(Schema::getColumns('plexus_catalog_models'), 'nullable', 'name')['temperature']);
            $this->assertNull(CatalogModel::query()->sole()->temperature);
            // Run again over the column, as after a start killed before its record: nothing is added twice.
            $migration->up();
            CatalogModel::query()->sole()->update(['temperature' => 1.25]);
            $this->assertSame(1.25, CatalogModel::query()->sole()->temperature);
        } finally {
            $migration->up();
            DB::table('plexus_catalog_models')->delete();
        }

        // The schema builder alone, and one column of one table.
        foreach (['Schema::create', 'DB::', 'statement(', '->change(', 'unprepared('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
        preg_match_all("/Schema::table\\('([^']+)'/", $source, $tables);
        $this->assertSame(['plexus_catalog_models'], array_values(array_unique($tables[1])));
        $this->assertSame(1, substr_count($source, '->decimal('));
    }

    // Fails without: the migration 2026_12_28_000001_add_failed_steps_to_plexus_runs
    public function test_the_failed_steps_migration_adds_one_column_with_a_default_and_touches_nothing()
    {
        $path = __DIR__.'/../../database/migrations/2026_12_28_000001_add_failed_steps_to_plexus_runs.php';
        $migration = require $path;
        $source = file_get_contents($path);
        $others = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_') && $name !== 'plexus_runs')->sort()->values()->all();
        $shape = fn () => array_map(fn (string $table) => [Schema::getColumns($table), Schema::getIndexes($table)], $others);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        try {
            $migration->down();
            $this->assertFalse(Schema::hasColumn('plexus_runs', 'failed_steps'));
            DB::table('plexus_runs')->insert(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'chat', 'status' => 'done', 'input' => '{"text":"Hi"}', 'started_at' => '2026-12-27 18:00:00']);
            $held = [$shape(), (array) DB::table('plexus_runs')->first()];

            $migration->up();
            $row = (array) DB::table('plexus_runs')->first();
            $this->assertSame(0, (int) $row['failed_steps'], 'A run stored before the migration reads 0.');
            unset($row['failed_steps']);
            $this->assertSame($held, [$shape(), $row], 'Running it touched another table or a stored value.');
            // Run again over the column, as after a start killed before its record: nothing is added twice.
            $migration->up();
        } finally {
            $migration->up();
            DB::table('plexus_runs')->delete();
            DB::table('plexus_flows')->update(['active_version_id' => null]);
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }

        // The schema builder alone, and one column of one table.
        foreach (['Schema::create', 'DB::', 'statement(', '->change(', 'unprepared('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
        preg_match_all("/Schema::table\('([^']+)'/", $source, $tables);
        $this->assertSame(['plexus_runs'], array_values(array_unique($tables[1])));
        $this->assertSame(1, substr_count($source, '->unsignedInteger('));
    }

    // Fails without: the migration 2026_12_29_000001_create_plexus_halts
    public function test_the_halts_migration_makes_one_table_and_touches_no_other()
    {
        $path = __DIR__.'/../../database/migrations/2026_12_29_000001_create_plexus_halts.php';
        $migration = require $path;
        $source = file_get_contents($path);
        $others = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_') && $name !== 'plexus_halts')->sort()->values()->all();
        $shape = fn () => array_map(fn (string $table) => [Schema::getColumns($table), Schema::getIndexes($table)], $others);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        try {
            DB::table('plexus_runs')->insert(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'chat', 'status' => 'done', 'input' => '{"text":"Hi"}', 'started_at' => '2026-12-28 18:00:00']);
            [$shaped, $held] = [$shape(), (array) DB::table('plexus_runs')->first()];

            $migration->down();
            $this->assertFalse(Schema::hasTable('plexus_halts'));
            $this->assertSame([$shaped, $held], [$shape(), (array) DB::table('plexus_runs')->first()], 'Rolling it back touched another table or a row.');

            $migration->up();
            $this->assertSame([$shaped, $held], [$shape(), (array) DB::table('plexus_runs')->first()], 'Running it touched another table or a row.');
            // Run again over the table, as after a start killed before its record: nothing is made twice.
            $migration->up();

            $columns = array_column(Schema::getColumns('plexus_halts'), 'nullable', 'name');
            ksort($columns);
            $this->assertSame([
                'after_step' => false, 'by' => true, 'context' => true, 'failure' => true, 'flow_id' => false, 'from_step' => true, 'halted_at' => true,
                'id' => false, 'limit_seconds' => true, 'node_id' => true, 'place' => false, 'run_id' => false, 'shown' => true, 'taken_at' => true,
                'turn' => false, 'wait_id' => true, 'went_on_at' => true,
            ], $columns);
            $this->assertContains([['run_id'], false], $this->indexes('plexus_halts'));
            $this->assertContains([['flow_id', 'taken_at'], false], $this->indexes('plexus_halts'));
            $keys = array_map(fn (array $key) => [$key['columns'], preg_replace('/^.*\./', '', $key['foreign_table']), strtolower($key['on_delete'])], Schema::getForeignKeys('plexus_halts'));
            sort($keys);
            $this->assertSame([[['flow_id'], 'plexus_flows', 'cascade'], [['run_id'], 'plexus_runs', 'cascade']], $keys);
        } finally {
            $migration->up();
            DB::table('plexus_runs')->delete();
            DB::table('plexus_flows')->update(['active_version_id' => null]);
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }

        // The schema builder alone, and one table.
        foreach (['DB::', 'statement(', '->change(', 'unprepared('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
        $this->assertSame(1, substr_count($source, 'Schema::create('));
        $this->assertSame(substr_count($source, 'Schema::table('), substr_count($source, "Schema::table('plexus_halts'"));
    }

    // Fails without: each foreign key and each index of plexus_halts asked for on its own
    public function test_the_halts_migration_run_again_after_a_kill_adds_the_keys_and_indexes_that_are_missing()
    {
        [$whole, $bare, $fromBare, $some, $fromSome, $again] = $this->withoutHaltsMigration(function () {
            $shape = fn () => [
                collect(Schema::getIndexes('plexus_halts'))->sortBy('name')->map(fn (array $index) => [$index['name'], $index['columns'], $index['unique']])->values()->all(),
                collect(Schema::getForeignKeys('plexus_halts'))->sortBy('columns')->map(fn (array $key) => [$key['name'], $key['columns'], $key['foreign_table'], $key['foreign_columns'], $key['on_delete']])->values()->all(),
                Schema::getColumns('plexus_halts'),
            ];
            $count = fn () => [count($shape()[0]), count($shape()[1])];
            $strip = function () {
                Schema::table('plexus_halts', function ($table) {
                    $table->dropForeign(['run_id']);
                    $table->dropForeign(['flow_id']);
                });
                Schema::table('plexus_halts', function ($table) {
                    $table->dropIndex(['run_id']);
                    $table->dropIndex(['flow_id', 'taken_at']);
                });
            };

            $this->haltsMigration()->up();
            $whole = $shape();

            // As a start killed right after CREATE TABLE leaves it.
            $strip();
            $bare = $count();
            $this->haltsMigration()->up();
            $fromBare = $shape();

            // As one killed between its foreign keys leaves it.
            $strip();
            Schema::table('plexus_halts', fn ($table) => $table->foreign('run_id')->references('id')->on('plexus_runs')->cascadeOnDelete());
            $some = $count();
            $this->haltsMigration()->up();
            $fromSome = $shape();

            $again = [];
            DB::listen(function (QueryExecuted $query) use (&$again) {
                if (preg_match('/^\s*(create|alter|drop|insert|update|delete)\b/i', $query->sql) === 1) {
                    $again[] = $query->sql;
                }
            });
            $this->haltsMigration()->up();

            return [$whole, $bare, $fromBare, $some, $fromSome, $again];
        });

        // The primary key alone; then also, on MariaDB and MySQL, the index a foreign key brings.
        $this->assertSame([1, 0], $bare);
        $this->assertSame([DB::connection() instanceof MySqlConnection ? 2 : 1, 1], $some);
        $this->assertSame($whole, $fromBare);
        $this->assertSame($whole, $fromSome);
        $this->assertSame([], $again);
    }

    // Fails without: Halt::latestOf() ordered by id, the last state first
    public function test_the_latest_state_of_a_run_is_the_one_written_last()
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $run = Run::create(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual', 'status' => 'failed', 'input' => [], 'started_at' => now()]);

        $this->assertNull(Halt::latestOf($run));

        $run->halts()->create(['flow_id' => $version->flow_id, 'place' => 'step']);
        $last = $run->halts()->create(['flow_id' => $version->flow_id, 'place' => 'none']);

        $this->assertSame($last->getKey(), Halt::latestOf($run)->getKey());
    }

    // Fails without: the migration 2026_12_09_000001_create_plexus_version_copies
    public function test_the_version_copies_table_has_these_columns_its_indexes_and_its_one_foreign_key()
    {
        $columns = array_column(Schema::getColumns('plexus_version_copies'), 'nullable', 'name');
        ksort($columns);
        $this->assertSame(['digest' => true, 'id' => false, 'kind' => false, 'name' => false, 'version_id' => false], $columns);

        // Which versions hold a name of a kind, and a version's rows.
        $indexes = $this->indexes('plexus_version_copies');
        $this->assertContains([['kind', 'name', 'version_id'], false], $indexes);
        $this->assertContains([['version_id'], false], $indexes);
        foreach (Schema::getIndexes('plexus_version_copies') as $index) {
            $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
        }
        $this->assertSame([[['id'], true]], array_values(array_filter($indexes, fn (array $index) => $index[1])), 'No unique index but the primary key.');

        $keys = array_map(fn (array $key) => [$key['columns'], $key['foreign_table'], strtolower($key['on_delete'])], Schema::getForeignKeys('plexus_version_copies'));
        $this->assertCount(1, $keys);
        $this->assertSame(['version_id'], $keys[0][0]);
        $this->assertStringEndsWith('plexus_versions', $keys[0][1]);
        $this->assertSame('cascade', $keys[0][2]);
    }

    // Fails without: the migration 2026_12_09_000001_create_plexus_version_copies
    public function test_the_version_copies_migration_adds_one_table_fills_it_and_touches_nothing_that_was_there()
    {
        $path = __DIR__.'/../../database/migrations/2026_12_09_000001_create_plexus_version_copies.php';
        $migration = require $path;
        $source = file_get_contents($path);
        $others = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_') && $name !== 'plexus_version_copies')->sort()->values()->all();
        $this->assertCount(27, $others);
        $shape = fn () => array_map(fn (string $table) => [Schema::getColumns($table), Schema::getIndexes($table)], $others);
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        try {
            $thread = '01890000-0000-7000-8000-000000000043';
            DB::table('plexus_threads')->insert(['id' => $thread, 'flow_id' => $version->flow_id, 'thread_key' => 'user-43', 'created_at' => '2026-12-09 18:00:00', 'updated_at' => '2026-12-09 18:00:00']);
            DB::table('plexus_runs')->insert(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'thread_id' => $thread, 'triggered_by' => 'chat', 'status' => 'done', 'input' => '{"text":"Hi"}', 'started_at' => '2026-12-09 18:00:00']);
            $base = DB::table('plexus_knowledge_bases')->insertGetId(['name' => 'faq', 'created_at' => '2026-12-09 18:00:00', 'updated_at' => '2026-12-09 18:00:00']);
            DB::table('plexus_knowledge_documents')->insert(['base_id' => $base, 'position' => 0, 'name' => 'a.txt', 'text' => 'one', 'bytes' => 3, 'created_at' => '2026-12-09 18:00:00', 'updated_at' => '2026-12-09 18:00:00']);
            $copy = ['description' => 'Drafts.', 'instructions' => 'Short.', 'tools' => []];
            $faq = ['faq' => ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.txt', 'text' => 'one']]]];
            $held = [];
            foreach ([2 => [['draft-message' => $copy], []], 3 => [null, $faq]] as $number => [$skills, $knowledge]) {
                $held[] = DB::table('plexus_versions')->insertGetId([
                    'flow_id' => $version->flow_id, 'number' => $number, 'graph' => '{"nodes":[],"edges":[]}', 'layout' => '{}',
                    'knowledge' => json_encode($knowledge), 'host' => '{}', 'hash' => str_repeat((string) $number, 64), 'state' => 'draft',
                    'skills' => $skills === null ? null : json_encode($skills), 'created_at' => '2026-12-09 18:00:00', 'updated_at' => '2026-12-09 18:00:00',
                ]);
            }
            $rows = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(), $others);
            [$shaped, $kept] = [$shape(), $rows()];

            $migration->down();
            $this->openATransactionAgain();
            $this->assertFalse(Schema::hasTable('plexus_version_copies'));
            $this->assertSame([$shaped, $kept], [$shape(), $rows()], 'Rolling it back touched another table.');

            $this->copiesUp();
            $this->assertTrue(Schema::hasTable('plexus_version_copies'));
            $this->assertSame([$shaped, $kept], [$shape(), $rows()], 'Running it touched another table.');
            $filled = DB::table('plexus_version_copies')->orderBy('version_id')->get(['version_id', 'kind', 'name', 'digest'])->map(fn ($row) => [(int) $row->version_id, $row->kind, $row->name, $row->digest])->all();
            $this->assertSame([
                [$held[0], 'skill', 'draft-message', VersionCopies::skillDigest($copy)],
                [$held[1], 'knowledge', 'faq', VersionCopies::documentsDigest($faq['faq']['documents'])],
            ], $filled);
        } finally {
            if (! Schema::hasTable('plexus_version_copies')) {
                $this->copiesUp();
            }
            DB::table('plexus_knowledge_documents')->delete();
            DB::table('plexus_knowledge_bases')->delete();
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }

        // Purely additive: one table made, nothing that exists altered.
        foreach (['Schema::table', '->change(', 'dropColumn', 'renameColumn', 'statement(', 'unprepared(', '->update('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
        $this->assertSame(1, substr_count($source, 'Schema::create('));
    }

    // Fails without: the migration 2026_12_10_000001_add_flow_trigger_status_index_to_plexus_runs
    public function test_the_runs_are_indexed_by_flow_trigger_and_status()
    {
        $this->assertContains([['flow_id', 'triggered_by', 'status'], false], $this->indexes('plexus_runs'));
        $this->assertTrue(Schema::hasIndex('plexus_runs', 'plexus_runs_flow_trigger_status_index'));
    }

    // Fails without: the migration's down() dropping its one index alone, its up() adding it over rows that exist, and its guard of a second up()
    public function test_the_runs_index_migration_adds_one_index_and_touches_no_row_no_column_and_no_other_index()
    {
        $migration = require __DIR__.'/../../database/migrations/2026_12_10_000001_add_flow_trigger_status_index_to_plexus_runs.php';
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $own = [['flow_id', 'triggered_by', 'status'], false];
        $sorted = function (array $indexes): array {
            sort($indexes);

            return $indexes;
        };

        try {
            $id = DB::table('plexus_runs')->insertGetId([
                'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual',
                'status' => 'done', 'input' => '{"text":"Hi"}', 'started_at' => now(),
            ]);
            $row = (array) DB::table('plexus_runs')->where('id', $id)->first();
            $columns = Schema::getColumnListing('plexus_runs');
            $with = $this->indexes('plexus_runs');
            $without = array_values(array_filter($with, fn (array $index) => $index !== $own));
            $this->assertCount(count($with) - 1, $without);

            $migration->down();

            $this->assertSame($sorted($without), $sorted($this->indexes('plexus_runs')));
            $this->assertSame($columns, Schema::getColumnListing('plexus_runs'));
            $this->assertSame($row, (array) DB::table('plexus_runs')->where('id', $id)->first());

            // A second down() finds nothing to drop and says nothing.
            $migration->down();

            $migration->up();
            // As a start killed after the index was made and before the migration was recorded leaves it: run again.
            $migration->up();

            $this->assertSame($sorted($with), $sorted($this->indexes('plexus_runs')));
            $this->assertSame($columns, Schema::getColumnListing('plexus_runs'));
            $this->assertSame($row, (array) DB::table('plexus_runs')->where('id', $id)->first());
        } finally {
            if (! Schema::hasIndex('plexus_runs', 'plexus_runs_flow_trigger_status_index')) {
                $migration->up();
            }
            DB::table('plexus_flows')->where('id', $version->flow_id)->delete();
        }
    }

    // Fails without: the migration 2026_12_11_000001_create_plexus_waits_and_add_resumed_at_to_plexus_runs, and its index (resumed_at, answer)
    public function test_a_wait_has_its_table_and_a_run_its_three_columns()
    {
        $this->assertTrue(Schema::hasColumns('plexus_waits', [
            'id', 'run_id', 'flow_id', 'node_id', 'step', 'kind', 'round', 'shown', 'due_at', 'context', 'answer', 'note',
            'answered_by', 'answered_at', 'dispatched_at', 'resumed_at',
        ]));
        $indexes = $this->indexes('plexus_waits');
        $this->assertContains([['run_id'], false], $indexes);
        $this->assertContains([['answer', 'due_at'], false], $indexes);
        $this->assertContains([['flow_id', 'answer'], false], $indexes);
        // The tick's answered half and the budget's waits taken on since a moment (measured on MariaDB 11.4).
        $this->assertContains([['resumed_at', 'answer'], false], $indexes);
        foreach (Schema::getIndexes('plexus_waits') as $index) {
            $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
        }

        // A wait goes with its run and with its flow.
        $keys = array_map(fn (array $key) => [$key['columns'], preg_replace('/^.*\./', '', $key['foreign_table']), strtolower($key['on_delete'])], Schema::getForeignKeys('plexus_waits'));
        sort($keys);
        $this->assertSame([[['flow_id'], 'plexus_flows', 'cascade'], [['run_id'], 'plexus_runs', 'cascade']], $keys);

        $this->assertTrue(Schema::hasColumns('plexus_runs', ['resumed_at', 'origin_run_id', 'origin_depth']));
    }

    // Fails without: the waits migration's up() adding its table and its three columns over a run that exists and only what a killed start left missing; its down() dropping them, and dropping only the columns that are there when run again or over one column left; and Wait::migrated() asking the schema once the helper forgot the table seen
    public function test_the_waits_migration_runs_over_a_database_that_holds_runs()
    {
        // Seen once, so remembered: inside the helper it is false only if the helper forgets it.
        $this->assertTrue(Wait::migrated());
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        [$gone, $inside, $before, $after, $left, $half] = $this->withoutWaitsMigration(function () use ($version) {
            $gone = [Schema::hasTable('plexus_waits'), Schema::hasColumn('plexus_runs', 'resumed_at'), Schema::hasColumn('plexus_runs', 'origin_run_id'), Schema::hasColumn('plexus_runs', 'origin_depth')];
            $inside = Wait::migrated();
            $id = DB::table('plexus_runs')->insertGetId([
                'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual',
                'status' => 'done', 'input' => '{"text":"Hi"}', 'started_at' => now(),
            ]);
            $columns = Schema::getColumnListing('plexus_runs');
            $before = (array) DB::table('plexus_runs')->where('id', $id)->first($columns);

            $this->waitsMigration()->up();
            // As a start killed after the first column leaves it: run again, and once more over the whole.
            Schema::drop('plexus_waits');
            Schema::table('plexus_runs', fn ($table) => $table->dropColumn(['origin_run_id', 'origin_depth']));
            $this->waitsMigration()->up();
            $this->waitsMigration()->up();

            $after = (array) DB::table('plexus_runs')->where('id', $id)->first([...$columns, 'resumed_at', 'origin_run_id', 'origin_depth']);

            // A rollback drops them all, and a second finds nothing to drop and says nothing.
            $this->waitsMigration()->down();
            $this->waitsMigration()->down();
            $left = [Schema::hasTable('plexus_waits'), Schema::hasColumn('plexus_runs', 'resumed_at'), Schema::hasColumn('plexus_runs', 'origin_run_id'), Schema::hasColumn('plexus_runs', 'origin_depth')];
            // Over one of the three columns left and the other two gone, it drops that one.
            Schema::table('plexus_runs', fn ($table) => $table->unsignedSmallInteger('origin_depth')->default(0));
            $this->waitsMigration()->down();
            $half = Schema::hasColumn('plexus_runs', 'origin_depth');

            return [$gone, $inside, $before, $after, $left, $half];
        });

        $this->assertSame([false, false, false, false], $gone);
        $this->assertFalse($inside);
        $this->assertNull($after['resumed_at']);
        $this->assertNull($after['origin_run_id']);
        $this->assertSame('0', (string) $after['origin_depth']);
        unset($after['resumed_at'], $after['origin_run_id'], $after['origin_depth']);
        $this->assertSame($before, $after);
        $this->assertSame([false, false, false, false], $left);
        $this->assertFalse($half);
        $this->assertTrue(Schema::hasTable('plexus_waits'));
        $this->assertTrue(Schema::hasColumns('plexus_runs', ['resumed_at', 'origin_run_id', 'origin_depth']));
        $this->assertTrue(Wait::migrated());
    }

    // Fails without: each foreign key and each index of plexus_waits asked for on its own, the index by its name (MariaDB and MySQL make one of their own for a key)
    public function test_the_waits_migration_run_again_after_a_kill_adds_the_keys_and_indexes_that_are_missing()
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        [$whole, $bare, $fromBare, $some, $fromSome, $kept, $row, $again] = $this->withoutWaitsMigration(function () use ($version) {
            $shape = fn () => [
                collect(Schema::getIndexes('plexus_waits'))->sortBy('name')->map(fn (array $index) => [$index['name'], $index['columns'], $index['unique']])->values()->all(),
                collect(Schema::getForeignKeys('plexus_waits'))->sortBy('columns')->map(fn (array $key) => [$key['name'], $key['columns'], $key['foreign_table'], $key['foreign_columns'], $key['on_delete']])->values()->all(),
                Schema::getColumns('plexus_waits'),
            ];
            $count = fn () => [count($shape()[0]), count($shape()[1])];
            $strip = function () {
                Schema::table('plexus_waits', function ($table) {
                    $table->dropForeign(['run_id']);
                    $table->dropForeign(['flow_id']);
                });
                Schema::table('plexus_waits', function ($table) {
                    foreach ([['run_id'], ['answer', 'due_at'], ['flow_id', 'answer'], ['resumed_at', 'answer']] as $columns) {
                        $table->dropIndex($columns);
                    }
                });
            };

            $this->waitsMigration()->up();
            $whole = $shape();
            $run = DB::table('plexus_runs')->insertGetId([
                'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual',
                'status' => 'waiting', 'input' => '{"text":"Hi"}', 'started_at' => now(),
            ]);
            DB::table('plexus_waits')->insert([
                'run_id' => $run, 'flow_id' => $version->flow_id, 'node_id' => 'pause', 'step' => 3, 'kind' => 'person',
                'round' => 1, 'shown' => 'Publish this?', 'due_at' => now(), 'context' => '{"sequence":3}',
            ]);
            $row = (array) DB::table('plexus_waits')->sole();

            // As a start killed right after CREATE TABLE leaves it.
            $strip();
            $bare = $count();
            $this->waitsMigration()->up();
            $fromBare = $shape();

            // As one killed between its foreign keys leaves it, with an index further on there too.
            $strip();
            Schema::table('plexus_waits', fn ($table) => $table->foreign('run_id')->references('id')->on('plexus_runs')->cascadeOnDelete());
            Schema::table('plexus_waits', fn ($table) => $table->index(['answer', 'due_at']));
            $some = $count();
            $this->waitsMigration()->up();
            $fromSome = $shape();

            $again = [];
            DB::listen(function (QueryExecuted $query) use (&$again) {
                if (preg_match('/^\s*(create|alter|drop|insert|update|delete)\b/i', $query->sql) === 1) {
                    $again[] = $query->sql;
                }
            });
            $this->waitsMigration()->up();

            return [$whole, $bare, $fromBare, $some, $fromSome, (array) DB::table('plexus_waits')->sole(), $row, $again];
        });

        // The primary key alone; then that, the two added and, on MariaDB and MySQL, the index a foreign key brings.
        $this->assertSame([1, 0], $bare);
        $this->assertSame([DB::connection() instanceof MySqlConnection ? 3 : 2, 1], $some);
        $this->assertSame($whole, $fromBare);
        $this->assertSame($whole, $fromSome);
        $this->assertSame($row, $kept);
        $this->assertSame([], $again);
    }

    // Fails without: catch (Throwable $e) { report($e); return false; } (Wait::migrated)
    public function test_a_check_of_the_waits_table_that_throws_is_reported_and_reads_as_not_migrated()
    {
        Cache::forget('plexus:waits-table');
        Exceptions::fake();
        DB::listen(function (QueryExecuted $query) {
            if (str_contains($query->sql, "'plexus_waits'") || in_array('plexus_waits', $query->bindings, true)) {
                throw new \RuntimeException('The schema cannot be read.');
            }
        });

        $this->assertFalse(Wait::migrated());
        $this->assertFalse(Cache::has('plexus:waits-table'));
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The schema cannot be read.');
        Exceptions::assertReportedCount(1);
    }

    // Fails without: the scoped memo of Wait::migrated(), which asks the cache once a request or queued job, a no included
    public function test_whether_the_waits_migration_ran_is_asked_once_a_request()
    {
        $reads = 0;
        Event::listen(RetrievingKey::class, function (RetrievingKey $event) use (&$reads) {
            $reads += $event->key === 'plexus:waits-table' ? 1 : 0;
        });

        $seen = [Wait::migrated(), Wait::migrated(), $reads];
        $this->app->forgetScopedInstances();
        Wait::migrated();
        $next = $reads;

        $unmigrated = $this->withoutWaitsMigration(function () use (&$reads) {
            $reads = 0;

            return [Wait::migrated(), Wait::migrated(), $reads];
        });

        $this->assertSame([true, true, 1], $seen);
        $this->assertSame(2, $next, 'The next request asks again.');
        $this->assertSame([false, false, 1], $unmigrated);
    }

    // Fails without: the three column definitions of plexus_runs with no ->after() or ->first(), nullable() on resumed_at and origin_run_id, and default(0) without nullable() on origin_depth; and a migration that changes nothing that exists
    public function test_the_waits_migration_sends_mysql_and_mariadb_the_three_run_columns_at_the_end()
    {
        foreach (['mysql', 'mariadb'] as $driver) {
            $this->app['config']->set('database.connections.pretended', [
                'driver' => $driver, 'host' => '127.0.0.1', 'database' => 'none', 'username' => 'none', 'password' => '',
            ]);
            // Laravel keeps a connection under its name: one left by a pass of another driver would answer this one.
            DB::purge('pretended');
            $default = DB::getDefaultConnection();
            DB::setDefaultConnection('pretended');
            try {
                // Pretended, every check of the schema answers no, so up() sends all it would send to an empty one.
                $queries = DB::connection('pretended')->pretend(fn () => $this->waitsMigration()->up());
            } finally {
                DB::setDefaultConnection($default);
            }
            $this->assertSame($driver, DB::connection('pretended')->getDriverName(), 'The pass pretends on its own driver.');

            $runs = array_values(array_filter(array_column($queries, 'query'), fn (string $query) => str_starts_with($query, 'alter table `plexus_runs`')));
            // One ALTER for each column, none of them placed before the end.
            $this->assertCount(3, $runs, $driver);
            $sql = implode("\n", $runs);
            $this->assertStringContainsString('add `resumed_at` timestamp null', $sql, $driver);
            $this->assertStringContainsString('add `origin_run_id` bigint unsigned null', $sql, $driver);
            $this->assertStringContainsString("add `origin_depth` smallint unsigned not null default '0'", $sql, $driver);
            $this->assertStringNotContainsString(' after ', $sql, $driver);
            $this->assertStringNotContainsString(' first', $sql, $driver);
        }

        // Nor does it change anything that exists: no column changed or renamed, no statement of its own, no row written.
        $source = file_get_contents(__DIR__.'/../../database/migrations/2026_12_11_000001_create_plexus_waits_and_add_resumed_at_to_plexus_runs.php');
        foreach (['->change(', 'renameColumn', 'statement(', 'unprepared(', '->update(', 'DB::'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
    }

    // Fails without: the chain migration's columns, each with its type and null rule, its keys and its indexes
    public function test_a_listener_and_a_firing_have_their_tables_and_a_run_its_chain_column()
    {
        // Each column as [name, kind of type, length or null, nullable]; the kinds are read across the five databases.
        $kinds = ['int' => '/int/i', 'string' => '/char|text/i', 'time' => '/date|time/i', 'json' => '/json|text/i'];
        $expected = [
            'plexus_listeners' => [
                ['id', 'int', null, false], ['flow_id', 'int', null, false], ['kind', 'string', 16, false], ['source', 'string', 64, false],
                ['watched', 'int', null, false], ['watched_since', 'time', null, true],
            ],
            'plexus_firings' => [
                ['id', 'int', null, false], ['flow_id', 'int', null, false], ['version_id', 'int', null, false], ['kind', 'string', 16, false],
                ['source', 'string', 64, false], ['event', 'string', 16, true], ['subject', 'string', 191, true], ['input', 'json', null, false],
                ['state', 'string', 16, false], ['due_at', 'time', null, true], ['pending_key', 'string', 191, true],
                ['origin_run_id', 'int', null, true], ['origin_depth', 'int', null, false], ['chain_run_id', 'int', null, true],
                ['created_at', 'time', null, true],
            ],
            'plexus_runs' => [['chain_run_id', 'int', null, true]],
        ];
        foreach ($expected as $table => $columns) {
            $present = collect(Schema::getColumns($table))->keyBy('name');
            foreach ($columns as [$name, $kind, $length, $nullable]) {
                $column = $present->get($name);
                $this->assertNotNull($column, "{$table}.{$name} is there.");
                $this->assertMatchesRegularExpression($kinds[$kind], $column['type_name'], "{$table}.{$name}");
                $this->assertSame($nullable, $column['nullable'], "{$table}.{$name} null rule");
                if ($length !== null && preg_match('/\((\d+)\)/', $column['type'], $found) === 1) {
                    $this->assertSame($length, (int) $found[1], "{$table}.{$name} length");
                }
            }
            if ($table !== 'plexus_runs') {
                $this->assertSame(array_column($columns, 0), array_column(Schema::getColumns($table), 'name'), "{$table} holds these columns and no more");
            }
        }

        // Written as 0, '0' or '0'::bigint, as the database reports a default.
        foreach ([['plexus_listeners', 'watched'], ['plexus_firings', 'origin_depth']] as [$table, $name]) {
            $this->assertMatchesRegularExpression("/^'?0'?(::[a-z ]+)?$/", (string) collect(Schema::getColumns($table))->firstWhere('name', $name)['default'], "{$table}.{$name} default");
        }

        $listeners = $this->indexes('plexus_listeners');
        $this->assertContains([['flow_id'], true], $listeners);
        $this->assertContains([['kind', 'source'], false], $listeners);
        $firings = $this->indexes('plexus_firings');
        $this->assertContains([['pending_key'], true], $firings);
        $this->assertContains([['flow_id', 'state', 'id'], false], $firings);
        $this->assertContains([['state', 'due_at'], false], $firings);
        $this->assertContains([['chain_run_id'], false], $this->indexes('plexus_runs'));
        $this->assertContains('plexus_runs_chain_run_id_index', array_column(Schema::getIndexes('plexus_runs'), 'name'));
        $this->assertNotContains([['origin_run_id'], false], $this->indexes('plexus_runs'));
        foreach (['plexus_listeners', 'plexus_firings'] as $table) {
            foreach (Schema::getIndexes($table) as $index) {
                $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
            }
        }

        $keys = fn (string $table) => collect(Schema::getForeignKeys($table))
            ->map(fn (array $key) => [$key['columns'], preg_replace('/^.*\./', '', $key['foreign_table']), strtolower($key['on_delete'])])->sort()->values()->all();
        $this->assertSame([[['flow_id'], 'plexus_flows', 'cascade']], $keys('plexus_listeners'));
        $this->assertSame([[['flow_id'], 'plexus_flows', 'cascade'], [['version_id'], 'plexus_versions', 'cascade']], $keys('plexus_firings'));
        $this->assertSame([], array_filter($keys('plexus_runs'), fn (array $key) => $key[0] === ['chain_run_id']));
        $this->assertTrue(Listener::migrated());
    }

    // Fails without: the chain migration's up() leaving stored rows as they were and its down() dropping what it made
    public function test_the_chain_migration_runs_over_a_database_that_holds_runs()
    {
        $this->assertTrue(Listener::migrated());
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        [$gone, $inside, $before, $after, $left] = $this->withoutChainMigration(function () use ($version) {
            $gone = [Schema::hasTable('plexus_listeners'), Schema::hasTable('plexus_firings'), Schema::hasColumn('plexus_runs', 'chain_run_id')];
            $inside = Listener::migrated();
            $ids = [];
            foreach (['done', 'failed'] as $status) {
                $ids[] = DB::table('plexus_runs')->insertGetId([
                    'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'manual',
                    'status' => $status, 'input' => '{"text":"Hi"}', 'started_at' => now(),
                ]);
            }
            $columns = Schema::getColumnListing('plexus_runs');
            $rows = fn () => DB::table('plexus_runs')->whereIn('id', $ids)->orderBy('id')->get($columns)->map(fn ($row) => (array) $row)->all();
            $before = $rows();

            $this->chainMigration()->up();
            $after = [$rows(), DB::table('plexus_runs')->whereIn('id', $ids)->pluck('chain_run_id')->all()];
            $this->chainMigration()->down();
            $this->chainMigration()->down();
            $left = [Schema::hasTable('plexus_listeners'), Schema::hasTable('plexus_firings'), Schema::hasColumn('plexus_runs', 'chain_run_id'), Schema::hasIndex('plexus_runs', 'plexus_runs_chain_run_id_index')];

            return [$gone, $inside, $before, $after, $left];
        });

        $this->assertSame([false, false, false], $gone);
        $this->assertFalse($inside);
        $this->assertSame($before, $after[0]);
        $this->assertSame([null, null], $after[1]);
        $this->assertSame([false, false, false, false], $left);
        $this->assertTrue(Schema::hasTable('plexus_listeners'));
        $this->assertTrue(Schema::hasTable('plexus_firings'));
        $this->assertTrue(Schema::hasColumn('plexus_runs', 'chain_run_id'));
        $this->assertTrue(Listener::migrated());
    }

    // Fails without: the chain migration asking for each table, column, index and foreign key before it makes it
    public function test_the_chain_migration_run_again_after_a_kill_adds_what_is_missing()
    {
        $shape = fn () => [
            collect(Schema::getIndexes('plexus_firings'))->sortBy('name')->map(fn (array $index) => [$index['name'], $index['columns'], $index['unique']])->values()->all(),
            collect(Schema::getForeignKeys('plexus_firings'))->sortBy('columns')->map(fn (array $key) => [$key['columns'], $key['foreign_table'], $key['on_delete']])->values()->all(),
            Schema::getColumns('plexus_firings'),
            collect(Schema::getIndexes('plexus_runs'))->sortBy('name')->map(fn (array $index) => [$index['name'], $index['columns'], $index['unique']])->values()->all(),
        ];
        $whole = $shape();

        [$withoutTable, $withoutIndex, $bare, $fromBare, $again] = $this->withoutChainMigration(function () use ($shape) {
            $this->chainMigration()->up();

            // A kill after the column and before the rest.
            Schema::drop('plexus_firings');
            Schema::drop('plexus_listeners');
            Schema::table('plexus_runs', fn ($table) => $table->dropIndex('plexus_runs_chain_run_id_index'));
            $this->chainMigration()->up();
            $withoutTable = $shape();
            $this->assertTrue(Schema::hasTable('plexus_listeners'));
            $this->assertTrue(Schema::hasIndex('plexus_runs', 'plexus_runs_chain_run_id_index'));

            // A kill after the index and before the table: the column alone.
            Schema::drop('plexus_firings');
            Schema::drop('plexus_listeners');
            Schema::table('plexus_runs', fn ($table) => $table->dropIndex('plexus_runs_chain_run_id_index'));
            Schema::table('plexus_runs', fn ($table) => $table->dropColumn('chain_run_id'));
            $this->chainMigration()->up();
            $withoutIndex = $shape();

            // A kill right after CREATE TABLE: the firings without their keys and indexes.
            Schema::table('plexus_firings', function ($table) {
                $table->dropForeign(['flow_id']);
                $table->dropForeign(['version_id']);
            });
            Schema::table('plexus_firings', function ($table) {
                $table->dropUnique(['pending_key']);
                $table->dropIndex(['flow_id', 'state', 'id']);
                $table->dropIndex(['state', 'due_at']);
            });
            $bare = [count(Schema::getForeignKeys('plexus_firings')), count(Schema::getIndexes('plexus_firings'))];
            $this->chainMigration()->up();
            $fromBare = $shape();

            $again = [];
            DB::listen(function (QueryExecuted $query) use (&$again) {
                if (preg_match('/^\s*(create|alter|drop|insert|update|delete)\b/i', $query->sql) === 1) {
                    $again[] = $query->sql;
                }
            });
            $this->chainMigration()->up();

            return [$withoutTable, $withoutIndex, $bare, $fromBare, $again];
        });

        $this->assertSame($whole, $withoutTable);
        $this->assertSame($whole, $withoutIndex);
        $this->assertSame($whole, $fromBare);
        // The primary key alone; on MariaDB and MySQL also the index a foreign key brought for version_id.
        $this->assertSame([0, DB::connection() instanceof MySqlConnection ? 2 : 1], $bare);
        $this->assertSame([], $again);
    }

    // Fails without: pending_key nullable under its unique index, so a firing not waiting for a time holds none
    public function test_two_firings_with_no_pending_key_are_both_stored()
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $row = ['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'kind' => 'record', 'source' => 'App\\Models\\Order', 'input' => '{}', 'state' => 'due', 'pending_key' => null];

        DB::table('plexus_firings')->insert([$row, $row]);

        $this->assertSame(2, DB::table('plexus_firings')->count());
        $this->assertSame(0, (int) DB::table('plexus_firings')->first()->origin_depth);
    }

    // Fails without: catch (Throwable $e) { report($e); return false; } (RememberedTables::inSchemaOf)
    public function test_a_check_of_the_listeners_table_that_throws_is_reported_and_reads_as_not_migrated()
    {
        Cache::forget('plexus:listeners-table');
        Exceptions::fake();
        DB::listen(function (QueryExecuted $query) {
            if (str_contains($query->sql, "'plexus_listeners'") || in_array('plexus_listeners', $query->bindings, true)) {
                throw new \RuntimeException('The schema cannot be read.');
            }
        });

        $this->assertFalse(Listener::migrated());
        $this->assertFalse(Cache::has('plexus:listeners-table'));
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The schema cannot be read.');
        Exceptions::assertReportedCount(1);
    }

    // Fails without: the scoped memo of Listener::migrated(), which asks the cache once a request or queued job, a no included
    public function test_whether_the_chain_migration_ran_is_asked_once_a_request()
    {
        $reads = 0;
        Event::listen(RetrievingKey::class, function (RetrievingKey $event) use (&$reads) {
            $reads += $event->key === 'plexus:listeners-table' ? 1 : 0;
        });

        $seen = [Listener::migrated(), Listener::migrated(), $reads];
        $this->app->forgetScopedInstances();
        Listener::migrated();
        $next = $reads;

        $unmigrated = $this->withoutChainMigration(function () use (&$reads) {
            $reads = 0;

            return [Listener::migrated(), Listener::migrated(), $reads];
        });

        $this->assertSame([true, true, 1], $seen);
        $this->assertSame(2, $next, 'The next request asks again.');
        $this->assertSame([false, false, 1], $unmigrated);
    }

    // Fails without: the cascading foreign keys of plexus_listeners and plexus_firings to plexus_flows
    public function test_a_flow_deleted_takes_its_listener_and_its_firings_with_it()
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $other = Flow::create(['slug' => 'other', 'name' => 'Other']);
        foreach ([$version->flow_id, $other->getKey()] as $flow) {
            Listener::create(['flow_id' => $flow, 'kind' => 'record', 'source' => 'App\\Models\\Order']);
        }
        Firing::create(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'kind' => 'record', 'source' => 'App\\Models\\Order', 'input' => ['id' => 1], 'state' => 'due']);

        $this->assertSame(0, Listener::first()->watched);
        Flow::find($version->flow_id)->delete();

        $this->assertSame([$other->getKey()], Listener::pluck('flow_id')->all());
        $this->assertSame(0, Firing::count());
    }

    // Fails without: the table and its unique name each asked for first in the ticks migration's up(), and the delete
    public function test_the_ticks_migration_run_again_after_a_kill_leaves_one_row_a_command()
    {
        [$whole, $half, $mended, $kept, $rows] = $this->withoutTicksMigration(function () {
            $shape = fn () => [$this->indexes('plexus_ticks'), Schema::getColumns('plexus_ticks')];
            $this->ticksMigration()->up();
            $whole = $shape();

            // As a start killed between the table and its unique name leaves it on MariaDB and MySQL, after two ticks.
            Schema::table('plexus_ticks', fn ($table) => $table->dropUnique(['name']));
            $half = $this->indexes('plexus_ticks');
            foreach (['2026-12-14 08:00:30', '2026-12-14 08:01:30'] as $at) {
                DB::table('plexus_ticks')->insert(['name' => Tick::SCHEDULE, 'ran_at' => $at]);
            }
            $this->ticksMigration()->up();
            $mended = [...$shape(), DB::table('plexus_ticks')->count()];

            // As one killed after it and before the migration was recorded leaves it, with a tick since.
            Tick::record(Tick::SCHEDULE, new \DateTimeImmutable('2026-12-14 08:02:30 UTC'));
            $this->ticksMigration()->up();
            $kept = Tick::lastRan(Tick::SCHEDULE)?->format('Y-m-d H:i:s');
            Tick::record(Tick::SCHEDULE, new \DateTimeImmutable('2026-12-14 08:03:30 UTC'));

            return [$whole, $half, $mended, $kept, DB::table('plexus_ticks')->count()];
        });

        $this->assertContains([['name'], true], $whole[0]);
        $this->assertNotContains([['name'], true], $half);
        $this->assertSame([...$whole, 0], $mended);
        $this->assertSame('2026-12-14 08:02:30', $kept);
        $this->assertSame(1, $rows);
    }

    /** @return list<string> the files of the outside agents' two tables, the tokens first */
    private function agentMigrations(): array
    {
        return array_map(fn (string $name) => __DIR__."/../../database/migrations/{$name}.php", [
            '2026_12_31_000001_create_plexus_agent_tokens', '2026_12_31_000002_create_plexus_agent_calls',
        ]);
    }

    // Fails without: the two tables with these columns, the unique names, hashes and runs, and the two foreign keys
    public function test_the_outside_agents_tables_have_these_columns_indexes_and_keys(): void
    {
        $columns = fn (string $table) => array_column(Schema::getColumns($table), 'name');
        $this->assertSame(
            ['id', 'name', 'token_hash', 'last_four', 'flows', 'author', 'created_at', 'last_used_at'],
            $columns('plexus_agent_tokens'),
        );
        $this->assertSame(['id', 'token_id', 'run_id', 'created_at'], $columns('plexus_agent_calls'));
        $this->assertContains([['name'], true], $this->indexes('plexus_agent_tokens'));
        $this->assertContains([['token_hash'], true], $this->indexes('plexus_agent_tokens'));
        $this->assertContains([['run_id'], true], $this->indexes('plexus_agent_calls'));
        $this->assertContains([['created_at'], false], $this->indexes('plexus_agent_calls'));
        foreach (['plexus_agent_tokens', 'plexus_agent_calls'] as $table) {
            foreach (Schema::getIndexes($table) as $index) {
                $this->assertLessThanOrEqual(48, strlen($index['name']), $index['name']);
            }
        }
        $this->assertSame($this->agentCallKeys(), $this->foreignKeys('plexus_agent_calls'));
    }

    /** @return list<array{list<string>, string, string}> the two keys of plexus_agent_calls as they are to be */
    private function agentCallKeys(): array
    {
        return [[['run_id'], 'plexus_runs', 'cascade'], [['token_id'], 'plexus_agent_tokens', 'set null']];
    }

    /** @return list<array{list<string>, string, string}> each foreign key's columns, table and action, sorted */
    private function foreignKeys(string $table): array
    {
        $read = fn (array $key) => [$key['columns'], $key['foreign_table'], $key['on_delete']];
        $keys = array_map($read, Schema::getForeignKeys($table));
        sort($keys);

        return $keys;
    }

    // Fails without: nullable timestamps, which no server gives a default or an ON UPDATE of its own
    public function test_the_outside_agents_timestamps_have_no_server_default_on_mysql_and_mariadb(): void
    {
        $default = DB::getDefaultConnection();
        foreach (['mysql', 'mariadb'] as $driver) {
            $this->app['config']->set('database.connections.pretended', ['driver' => $driver, 'host' => '127.0.0.1', 'database' => 'none', 'username' => 'none', 'password' => '']);
            DB::purge('pretended');
            DB::setDefaultConnection('pretended');
            try {
                // Each table whole, as create() sends it: a pretended connection answers no question of what is there.
                $sql = implode("\n", array_column(DB::connection('pretended')->pretend(function () {
                    foreach ($this->agentMigrations() as $path) {
                        (require $path)->up();
                    }
                }), 'query'));
            } finally {
                DB::setDefaultConnection($default);
            }

            $this->assertStringContainsString('`created_at` timestamp null', $sql, $driver);
            $this->assertStringContainsString('`last_used_at` timestamp null', $sql, $driver);
            $this->assertStringNotContainsStringIgnoringCase('on update', $sql, $driver);
            $this->assertStringNotContainsStringIgnoringCase('default current_timestamp', $sql, $driver);
        }
    }

    // Fails without: migrations that make their two tables alone and add what a start killed midway left out
    public function test_the_outside_agents_migrations_add_two_tables_and_run_again_after_a_kill(): void
    {
        $others = [
            'plexus_flows', 'plexus_versions', 'plexus_threads', 'plexus_runs', 'plexus_steps', 'plexus_hook_tokens',
            'plexus_settings_changes',
        ];
        $shape = fn () => array_map(fn (string $table) => [Schema::getColumns($table), Schema::getIndexes($table)], $others);

        [$before, $without, $after, $whole, $bare, $mended] = $this->withoutAgentTokensMigration(function () use ($shape) {
            [$tokens, $calls] = array_map(fn (string $path) => require $path, $this->agentMigrations());
            $made = fn () => array_map(function (string $table) {
                $indexes = $this->indexes($table);
                sort($indexes);

                return [$indexes, $this->foreignKeys($table)];
            }, ['plexus_agent_tokens', 'plexus_agent_calls']);
            $without = $shape();
            $tokens->up();
            $calls->up();
            $after = $shape();
            $whole = $made();

            Schema::table('plexus_agent_tokens', fn ($table) => $table->dropUnique(['name']));
            Schema::table('plexus_agent_calls', fn ($table) => $table->dropIndex(['created_at']));
            Schema::table('plexus_agent_calls', function ($table) {
                $table->dropForeign(['token_id']);
                $table->dropForeign(['run_id']);
            });
            $bare = $this->foreignKeys('plexus_agent_calls');
            $tokens->up();
            $calls->up();
            $mended = $made();

            $calls->down();
            $tokens->down();
            $before = $shape();
            $tokens->up();
            $calls->up();

            return [$before, $without, $after, $whole, $bare, $mended];
        });

        $this->assertSame([$without, $without], [$after, $before], 'Running or rolling back touched another table.');
        $this->assertSame([], $bare);
        $this->assertSame($whole, $mended);
    }
}
