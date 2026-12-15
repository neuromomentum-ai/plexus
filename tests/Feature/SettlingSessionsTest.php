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
use NeuroMomentum\Plexus\Exceptions\CannotActivate;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use RuntimeException;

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

    // Fails without: the locking read in reconcile() (the settle would run at once and read the later evaluation as
    // running), and without the read of the evaluations after the row is held (an earlier snapshot would too).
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

    // Fails without: ->useWritePdo() on the reads of reconcile() outside its transaction (a replica may be behind)
    public function test_a_settle_reads_the_flow_and_the_version_where_they_are_written(): void
    {
        $read = Version::find($this->passedThenFailed()->getKey());
        $unread = Version::find($read->getKey());
        DB::connection()->setReadPdo(fn () => throw new RuntimeException('Read from the replica.'));

        try {
            $line = $read->reconcile();
            $this->app->make(Plexus::class)->check('is_fixed', fn () => throw new RuntimeException('The host broke.'));
            $unreadable = $unread->reconcile();
        } finally {
            DB::connection()->setReadPdo(null);
        }

        $this->assertSame('The version was passed and is a draft again: its latest evaluation failed.', $line);
        $this->assertSame(Version::CASES_UNREADABLE, $unreadable);
        $this->assertNull($unread->passed_at);
    }

    // Fails without: the version's row taken before any other read in a caller's transaction (a plain read ahead of the
    // wait would fix the snapshot the evaluations are read from)
    public function test_a_settle_in_a_callers_transaction_that_waited_for_the_row_reads_the_change_committed_meanwhile(): void
    {
        $version = $this->passedThenFailed();
        $later = Evaluation::query()->where('status', 'failed')->sole();
        Evaluation::query()->whereKey($later->getKey())->update(['status' => 'running', 'finished_at' => null]);
        $model = Version::find($version->getKey());
        [$process, $pipes, $first] = $this->startProcess('another-settle.php', (string) $version->getKey(), (string) $later->getKey());
        try {
            $this->assertSame('locked', $first, 'The other process: '.$this->processErrors($pipes));

            $line = DB::transaction(fn () => $model->reconcile());
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertSame('The version was passed and is a draft again: its latest evaluation failed.', $line);
        $this->assertNull(Version::find($version->getKey())->passed_at);
    }

    // Fails without: the flow's row taken by a locking read ahead of the settle (a plain one would fix the snapshot the
    // evaluations are read from, and the version be activated on a pass that a failure has taken back)
    public function test_an_activation_in_a_callers_transaction_that_waited_sees_the_failure_committed_meanwhile(): void
    {
        $version = $this->passedThenFailed();
        $later = Evaluation::query()->where('status', 'failed')->sole();
        Evaluation::query()->whereKey($later->getKey())->update(['status' => 'running', 'finished_at' => null]);
        $model = Version::find($version->getKey());
        [$process, $pipes, $first] = $this->startProcess('another-settle.php', (string) $version->getKey(), (string) $later->getKey());
        $refusal = null;
        try {
            $this->assertSame('locked', $first, 'The other process: '.$this->processErrors($pipes));

            DB::transaction(fn () => $model->activate());
        } catch (CannotActivate $refused) {
            $refusal = $refused->getMessage();
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertSame('A version that calls a model needs a passed evaluation.', $refusal);
    }
}
