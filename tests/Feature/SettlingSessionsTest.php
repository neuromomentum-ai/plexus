<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * Two settles of one version at once, as two sessions. Without RefreshDatabase, whose transaction nothing else could
 * see into: the rows are committed, and the schema is migrated afresh and emptied after.
 */
class SettlingSessionsTest extends TestCase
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
        // Before the tables are emptied: the other session's transaction would hold rows. The trait's own hook purges
        // again, whatever a class does here.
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

    /** The decide flow played rightly, so the version is marked passed, and then a failure that counts stored after it. */
    private function passedThenFailed(): Version
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $set['runs'] = 1;
        $plexus->cases('decide', $set);
        $answer = fn (string $kind, string $text = '') => new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
        $this->app->instance(Caller::class, new FakeCaller(
            $answer('decline'), $answer('decline'), $answer('decline'),
            $answer('answer', 'We build agent flows for Laravel.'), $answer('answer', 'A flow of 3 steps is quick.'),
        ));
        $this->app->make(Evaluator::class)->play($version);
        $this->assertSame('passed', $version->fresh()->state);
        Evaluation::sole()->replicate()->fill(['status' => 'failed', 'finished_at' => now()->addHour()])->save();

        return $version->fresh();
    }

    // Fails without: the locking read at the head of reconcile() (the settle runs through at once and takes the mark).
    public function test_a_settle_waits_for_another_that_holds_the_versions_row_and_reads_nothing_meanwhile(): void
    {
        $version = $this->passedThenFailed();
        $other = $this->otherSession();
        $other->beginTransaction();
        $other->select('select id from plexus_versions where id = ? for update', [$version->getKey()]);
        DB::connection()->statement('set session innodb_lock_wait_timeout = 1');

        $sent = [];
        DB::listen(function (QueryExecuted $query) use (&$sent) {
            $sent[] = $query->sql;
        });
        $message = null;
        $line = null;
        try {
            $line = Version::find($version->getKey())->reconcile();
        } catch (QueryException $error) {
            $message = $error->getMessage();
        }

        $this->assertNotNull($message, 'The settle did not wait for the row.');
        $this->assertStringContainsString('Lock wait timeout', $message);
        $this->assertNull($line);
        $this->assertSame([], array_values(array_filter($sent, fn (string $sql) => preg_match('/plexus_evaluations|^\s*update/i', $sql) === 1)));
        $this->assertNotNull(Version::find($version->getKey())->passed_at, 'The row is still marked.');

        $other->rollBack();

        $line = Version::find($version->getKey())->reconcile();

        $this->assertSame('The version was passed and is a draft again: its latest evaluation failed.', $line);
        $this->assertNull(Version::find($version->getKey())->passed_at);
        $this->assertSame('draft', Version::find($version->getKey())->state);
    }

    // Fails at 36df86a, where reconcile() took no lock on the row (the settle ran at once, in milliseconds, read the
    // later evaluation as running, and left the mark): at the tip it fails without the locking read, and without the
    // read of the evaluations after the row is held (a snapshot taken before the wait would read it as running).
    public function test_a_settle_that_waited_for_the_row_reads_the_change_the_other_committed_meanwhile(): void
    {
        $version = $this->passedThenFailed();
        $later = Evaluation::query()->where('status', 'failed')->sole();
        Evaluation::query()->whereKey($later->getKey())->update(['status' => 'running', 'finished_at' => null]);
        [$process, $pipes, $first] = $this->startProcess('another-settle.php', (string) $version->getKey(), (string) $later->getKey());
        try {
            $this->assertSame('locked', $first, 'The other process: '.$this->processErrors($pipes));

            $started = microtime(true);
            $line = Version::find($version->getKey())->reconcile();
            $elapsed = microtime(true) - $started;
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The settle did not wait for the row.');
        $this->assertSame('The version was passed and is a draft again: its latest evaluation failed.', $line);
        $this->assertNull(Version::find($version->getKey())->passed_at);
    }
}
