<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Dashboard\SettingsWriting;
use NeuroMomentum\Plexus\Models\OptionChange;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * A settings write against another process that holds a row of the catalog, commits a change of it and lets go while
 * the write waits. The process does not take the `settings` name, as a host's own code or a console would not. Without
 * RefreshDatabase, whose transaction nothing else could see into: the rows are committed, and the schema is migrated
 * afresh and emptied after.
 *
 * The mutation this test names is caught on a server where a read after the wait sees the latest committed row, as
 * MariaDB 11.4 and MySQL 8.4 do. On MariaDB with `innodb_snapshot_isolation=ON` (its default from 11.6) the unlocked
 * write fails with "Record has changed since last read", Laravel retries it, and the retry reads afresh: the stale
 * stamp would be seen there.
 */
class SettingsSessionsTest extends TestCase
{
    use TwoSessions;
    use WithoutSkillsMigration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->twoSessionsOnly();
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        DB::purge('plexus_other');
        $connection = DB::connection(config('plexus.connection'));
        // A test skipped on SQLite migrated nothing.
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->table('plexus_flows')->update(['active_version_id' => null]);
            foreach (self::PLEXUS_TABLES as $table) {
                $connection->table($table)->delete();
            }
        }

        TestCase::tearDown();
    }

    // Fails without the lock of Options::stamp (the lockForUpdate of its reads): the stamp is computed from rows that
    // are not waited for, matches the one the page read, and the change is made on the model the other changed: 200,
    // not 409.
    public function test_a_change_of_a_model_that_waited_for_the_catalogs_rows_is_refused_as_stale_when_another_changed_the_model_meanwhile(): void
    {
        $writing = app(SettingsWriting::class);
        $added = $writing->addModel(['model' => 'gpt-x', 'provider' => 'openai', 'prices' => ['input' => 1, 'output' => 2]], (new Options)->stamp());
        $this->assertSame(200, $added[0]);
        $stamp = (new Options)->stamp();
        $id = DB::table('plexus_catalog_models')->where('model', 'gpt-x')->value('id');
        $changes = OptionChange::count();
        [$process, $pipes, $first] = $this->startProcess(
            'another-write.php', '2',
            json_encode([['select id from plexus_catalog_models where id = ? for update', [$id]]]),
            json_encode([['update plexus_catalog_models set provider = ?, updated_at = ? where id = ?', ['azure', now()->addSeconds(5)->format('Y-m-d H:i:s'), $id]]]),
        );
        try {
            $this->assertSame('held 1', $first, 'The other process: '.$this->processErrors($pipes));

            $started = microtime(true);
            $answer = app(SettingsWriting::class)->changeModel('gpt-x', ['off' => true], $stamp);
            $elapsed = microtime(true) - $started;
            $errors = $this->processErrors($pipes);
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The change did not wait for the catalog\'s rows: '.$errors);
        $this->assertSame([409, ['message' => SettingsWriting::STALE]], $answer, $errors);
        $row = DB::table('plexus_catalog_models')->where('id', $id)->first();
        $this->assertSame('azure', $row->provider, 'The provider is the other\'s, committed while the change waited.');
        $this->assertEquals(0, $row->off, 'The refused change did not turn the model off.');
        $this->assertSame($changes, OptionChange::count(), 'The refused change recorded no change.');
    }
}
