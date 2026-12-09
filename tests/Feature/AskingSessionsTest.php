<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Two askings of a flow with a limit at once, the other a process of its own. Without RefreshDatabase, whose
 * transaction nothing else could see into: the rows are committed, and the schema is migrated afresh and emptied after.
 */
class AskingSessionsTest extends TestCase
{
    use QueuedFlow;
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

    // Fails at 36df86a, where nothing was held and nothing waited: the chat and the queued asking passed at once, as
    // done and queued (the reviewer's probe gave 0.01 s and status done, 0.006 s and queued). At the tip it fails
    // without the hold in admit() (no wait). It cannot show the count's useWritePdo(): the testing connection has no
    // read/write split (AdmissionOutsideATransactionTest pins that line).
    #[DataProvider('ways')]
    public function test_an_asking_that_gets_the_flows_name_after_the_other_let_go_counts_the_run_the_other_committed(string $way): void
    {
        $this->decide(['limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]], 'refused' => ['rate' => 'Slow down.']]);
        $this->fake($this->answer('Hello.'));
        Queue::fake();
        $plexus = $this->app->make(Plexus::class);
        $thread = $plexus->thread('decide', 'v1');
        [$process, $pipes, $first] = $this->startProcess(
            'another-asking.php', Lock::name('flow.'.$this->flow->getKey()), (string) $this->flow->getKey(), (string) $this->version->getKey(),
        );
        try {
            $this->assertSame('locked 1', $first, 'The other process: '.$this->processErrors($pipes));

            $started = microtime(true);
            $run = $way === 'chat'
                ? $plexus->run('decide', ['text' => 'Hi'], $thread, null, 'ann')
                : $plexus->queue('decide', ['text' => 'Hi'], 'ann');
            $elapsed = microtime(true) - $started;
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertGreaterThanOrEqual(1.0, $elapsed, 'The asking did not wait for the name.');
        $this->assertSame('refused', $run->status);
        $this->assertSame('rate', $run->failure);
        $this->assertSame(1, DB::table('plexus_runs')->where('caller', 'ann')->count());
    }

    public static function ways(): array
    {
        return ['a chat' => ['chat'], 'a queued asking' => ['queued']];
    }
}
