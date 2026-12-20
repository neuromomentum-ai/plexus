<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use NeuroMomentum\Plexus\Dashboard\CaseWriting;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Dashboard\ScheduleWriting;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Models\CaseChange;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use RuntimeException;

/**
 * Writes that take the flow's row while another process holds it and commits a change. No RefreshDatabase: the rows are
 * committed. The mutations named here are caught on MariaDB 11.4 and MySQL 8.4. With `innodb_snapshot_isolation=ON`
 * (the default from MariaDB 11.6) Laravel retries the write and reads afresh, so the lost update would not show.
 */
class FlowRowSessionsTest extends TestCase
{
    use ListeningFlow;
    use ScheduledFlow;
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

    // Fails without the lock in ScheduleWriting::save (->lockForUpdate()): the read does not wait, sees the budget
    // the page's flow had, and the save writes it back over the one the other committed: 200, and the old budget.
    public function test_a_save_of_the_times_that_waited_for_the_flows_row_keeps_the_budget_the_other_committed_meanwhile(): void
    {
        $times = [$this->entry('monday-morning')];
        $budget = fn (int $day, int $month) => ['day' => $day, 'month' => $month, 'usd_rate' => 1, 'currency' => 'USD'];
        $flow = $this->scheduled($times, ['budget' => $budget(5, 50)]);
        $stamp = TriggerResource::stamp($flow);
        $list = [$this->entry('monday-morning', on: false)];
        [$process, $pipes, $first] = $this->startProcess(
            'another-write.php', '2',
            json_encode([['select id from plexus_flows where id = ? for update', [$flow->getKey()]]]),
            json_encode([['update plexus_flows set settings = ? where id = ?', [json_encode(['budget' => $budget(9, 90), 'schedules' => $times]), $flow->getKey()]]]),
        );
        try {
            $this->assertSame('held 1', $first, 'The other process: '.$this->processErrors($pipes));

            $started = microtime(true);
            [$status] = app(ScheduleWriting::class)->save($flow, $list, $stamp);
            $elapsed = microtime(true) - $started;
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The save did not wait for the flow\'s row.');
        $this->assertSame(200, $status);
        $this->assertSameStored(
            json_encode(['budget' => $budget(9, 90), 'schedules' => $list]),
            DB::table('plexus_flows')->where('id', $flow->getKey())->value('settings'),
            'The budget is the other\'s, committed while the save waited, and the times are the save\'s.',
        );
    }

    // The test of a save of the fences. Fails without the lock in FenceWriting::save (->lockForUpdate()): the read does
    // not wait, sees the times the page's flow had, and the save writes them back over the ones the other committed.
    public function test_a_save_of_the_fences_that_waited_for_the_flows_row_keeps_the_times_the_other_committed_meanwhile(): void
    {
        $times = [$this->entry('monday-morning')];
        $flow = $this->scheduled($times, ['time_limit' => 30]);
        $stamp = FenceWriting::stamp($flow);
        $others = [$this->entry('monday-morning', on: false)];
        [$process, $pipes, $first] = $this->startProcess(
            'another-write.php', '2',
            json_encode([['select id from plexus_flows where id = ? for update', [$flow->getKey()]]]),
            json_encode([['update plexus_flows set settings = ? where id = ?', [json_encode(['time_limit' => 30, 'schedules' => $others]), $flow->getKey()]]]),
        );
        try {
            $this->assertSame('held 1', $first, 'The other process: '.$this->processErrors($pipes));

            $started = microtime(true);
            [$status] = app(FenceWriting::class)->save($flow, ['time_limit' => 60], $stamp);
            $elapsed = microtime(true) - $started;
            $errors = $this->processErrors($pipes);
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The save did not wait for the flow\'s row: '.$errors);
        $this->assertSame(200, $status, $errors);
        $this->assertSameStored(
            json_encode(['time_limit' => 60, 'schedules' => $others]),
            DB::table('plexus_flows')->where('id', $flow->getKey())->value('settings'),
            'The fence is the save\'s, and the times are the other\'s, committed while the save waited.',
        );
    }

    // Fails without: the flow's row read ->lockForUpdate() in plexus:settings --trigger, before the settings are saved
    public function test_the_command_that_sets_the_mode_waits_for_the_flows_row_and_keeps_what_the_other_committed(): void
    {
        $flow = $this->listening(mode: 'off');
        $trigger = $flow->setting('trigger');
        [$process, $pipes, $first] = $this->startProcess(
            'another-write.php', '2',
            json_encode([['select id from plexus_flows where id = ? for update', [$flow->getKey()]]]),
            json_encode([['update plexus_flows set settings = ? where id = ?', [json_encode(['time_limit' => 60, 'trigger' => $trigger]), $flow->getKey()]]]),
        );
        try {
            $this->assertSame('held 1', $first, 'The other process: '.$this->processErrors($pipes));

            $started = microtime(true);
            $code = Artisan::call('plexus:settings', ['flow' => 'follow-up', '--trigger' => 'on']);
            $elapsed = microtime(true) - $started;
            $errors = $this->processErrors($pipes);
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The command did not wait for the flow\'s row: '.$errors);
        $this->assertSame(0, $code, $errors);
        $this->assertSameStored(
            json_encode(['time_limit' => 60, 'trigger' => ['listens' => $trigger['listens'], 'mode' => 'on']]),
            DB::table('plexus_flows')->where('id', $flow->getKey())->value('settings'),
        );
    }

    // Fails without the lock in CaseWriting::write (->lockForUpdate()): the read does not wait, sees the hash the
    // page read, the stamp passes, and the save writes a set built from the old one over the other's: 200, not 409.
    public function test_a_save_of_a_case_that_waited_for_the_flows_row_is_refused_as_stale_when_the_other_changed_the_cases_meanwhile(): void
    {
        $flow = $this->scheduled([]);
        $plexus = $this->app->make(Plexus::class);
        $plexus->cases('decide', ['runs' => 1] + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true));
        $flow = $flow->fresh();
        $stamp = $flow->cases_hash;
        $set = $flow->cases;
        $edited = $set['cases'][0];
        $edited['turns'] = ['What does a flow cost, then?'];
        $others = CaseSet::fromArray(['runs' => 2] + $set, $this->app->make(Registry::class));
        $this->assertNotSame($stamp, $others->hash());
        $before = CaseChange::count();
        [$process, $pipes, $first] = $this->startProcess(
            'another-write.php', '2',
            json_encode([['select id from plexus_flows where id = ? for update', [$flow->getKey()]]]),
            json_encode([['update plexus_flows set cases = ?, cases_hash = ? where id = ?', [json_encode($others->toArray()), $others->hash(), $flow->getKey()]]]),
        );
        try {
            $this->assertSame('held 1', $first, 'The other process: '.$this->processErrors($pipes));

            $started = microtime(true);
            $answer = app(CaseWriting::class)->save($flow, $edited['id'], $edited, $stamp);
            $elapsed = microtime(true) - $started;
            $errors = $this->processErrors($pipes);
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The save did not wait for the flow\'s row: '.$errors);
        $this->assertSame([409, ['message' => CaseWriting::STALE]], $answer, $errors);
        $this->assertSame($others->hash(), DB::table('plexus_flows')->where('id', $flow->getKey())->value('cases_hash'), 'The hash is the other\'s.');
        $this->assertSame($before, CaseChange::count(), 'The refused save recorded no case change.');
    }

    /** @return array{0: Flow, 1: array<string, mixed>, 2: CaseSet} the flow, its first case edited, another set */
    private function editedCase(): array
    {
        $flow = $this->scheduled([]);
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 1] + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true));
        $flow = $flow->fresh();
        $edited = ['turns' => ['What does a flow cost, then?']] + $flow->cases['cases'][0];

        return [$flow, $edited, CaseSet::fromArray(['runs' => 2] + $flow->cases, $this->app->make(Registry::class))];
    }

    // Fails without: the row read and its cases_hash compared with the stamp in every attempt of CaseWriting::write()
    public function test_a_save_of_a_case_tried_again_after_a_deadlock_is_refused_as_stale_when_the_cases_changed_between(): void
    {
        [$flow, $edited, $others] = $this->editedCase();
        $before = CaseChange::count();
        $attempts = 0;
        CaseChange::creating(function () use (&$attempts) {
            $attempts++;
            throw new RuntimeException('Deadlock found when trying to get lock');
        });
        Event::listen(function (TransactionRolledBack $rolledBack) use ($flow, $others) {
            if ($rolledBack->connection->transactionLevel() === 0) {
                DB::table('plexus_flows')->where('id', $flow->getKey())->update(['cases' => json_encode($others->toArray()), 'cases_hash' => $others->hash()]);
            }
        });

        $answer = app(CaseWriting::class)->save($flow, $edited['id'], $edited, $flow->cases_hash);

        $this->assertSame([409, ['message' => CaseWriting::STALE]], $answer);
        $this->assertSame(1, $attempts);
        $this->assertSame($others->hash(), DB::table('plexus_flows')->where('id', $flow->getKey())->value('cases_hash'), 'The hash is the other\'s.');
        $this->assertSame($before, CaseChange::count());
    }

    // Fails without: ->useWritePdo() on the first read of CaseWriting::write() (a replica behind has an older stamp), or
    // on the newest version's read InputFields::newest() gives the save
    public function test_a_save_of_a_case_reads_the_flow_where_it_is_written(): void
    {
        [$flow, $edited] = $this->editedCase();
        DB::connection()->setReadPdo(fn () => throw new RuntimeException('Read from the replica.'));

        try {
            [$status] = app(CaseWriting::class)->save($flow, $edited['id'], $edited, $flow->cases_hash);
        } finally {
            DB::connection()->setReadPdo(null);
        }

        $this->assertSame(200, $status);
    }
}
