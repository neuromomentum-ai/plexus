<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Tick;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutTicksMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

class ScheduleTickTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;
    use WithoutTicksMigration;

    // Fails without: Tick::record() called by the command, with the tick's own instant
    public function test_a_tick_records_the_instant_it_started()
    {
        $this->scheduled([]);

        $this->tick('2026-12-14 08:00:30 UTC');

        $row = DB::table('plexus_ticks')->sole();
        $this->assertSame('schedule', $row->name);
        $this->assertSame('2026-12-14 08:00:30', substr((string) $row->ran_at, 0, 19));
        $this->assertTrue(Tick::lastRan(Tick::SCHEDULE)->equalTo('2026-12-14 08:00:30 UTC'));
    }

    // Fails without: record() writing and lastRan() reading in UTC; a zone with summer time repeats an hour and has a missing one
    public function test_the_instant_is_stored_in_utc_whatever_the_application_zone_does_with_its_clock()
    {
        $previous = date_default_timezone_get();
        config(['app.timezone' => 'Europe/Vilnius']);
        date_default_timezone_set('Europe/Vilnius');

        try {
            foreach (['2026-10-25 00:30:00', '2026-12-14 08:00:30', '2026-03-29 01:30:00'] as $utc) {
                Tick::record(Tick::SCHEDULE, new \DateTimeImmutable($utc.' UTC'));

                $this->assertSame($utc, substr((string) DB::table('plexus_ticks')->value('ran_at'), 0, 19));
                $this->assertTrue(Tick::lastRan(Tick::SCHEDULE)->equalTo($utc.' UTC'), $utc);
            }
        } finally {
            date_default_timezone_set($previous);
        }
    }

    // Fails without: the upsert on name; an insert would add a second row or throw
    public function test_a_second_tick_moves_the_one_row()
    {
        $this->scheduled([]);

        $this->tick('2026-12-14 08:00:30 UTC');
        $this->tick('2026-12-14 08:01:30 UTC');

        $this->assertSame(1, DB::table('plexus_ticks')->count());
        $this->assertTrue(Tick::lastRan(Tick::SCHEDULE)->equalTo('2026-12-14 08:01:30 UTC'));
    }

    // Fails without: the upsert on name; a plain insert throws on the second record
    public function test_two_records_of_one_instant_leave_one_row_and_throw_nothing()
    {
        $at = new \DateTimeImmutable('2026-12-14 08:00:30 UTC');

        Tick::record(Tick::SCHEDULE, $at);
        Tick::record(Tick::SCHEDULE, $at);

        $this->assertSame(1, DB::table('plexus_ticks')->count());
        $this->assertTrue(Tick::lastRan(Tick::SCHEDULE)->equalTo($at));
    }

    // Fails without: the null kept for no row; parsed, it would be the present moment
    public function test_no_row_has_no_last_ran()
    {
        $this->assertNull(Tick::lastRan(Tick::SCHEDULE));
    }

    // Fails without: Tick::migrated() before the write
    public function test_a_tick_on_a_database_without_the_table_prints_and_exits_as_before()
    {
        Queue::fake();
        Exceptions::fake();
        $this->scheduled([$this->entry()]);

        $this->withoutTicksMigration(function () {
            $this->assertFalse(Tick::migrated());

            [$code, $lines] = $this->tick('2026-12-07 06:00:30');

            $this->assertSame(0, $code);
            $this->assertSame(['Asked for run '.Run::sole()->getKey().' of decide for the schedule monday-morning.'], $lines);
            Exceptions::assertNothingReported();
        });
        $this->assertSame(0, DB::table('plexus_ticks')->count());
    }

    // Fails without: the try around the record; the exception would end the tick
    public function test_a_record_that_throws_is_reported_and_changes_neither_the_lines_nor_the_exit_code()
    {
        Queue::fake();
        Exceptions::fake();
        $this->scheduled([$this->entry()]);
        $this->assertTrue(Tick::migrated());
        DB::connection(config('plexus.connection'))->beforeExecuting(function (string $query) {
            if (str_contains($query, 'plexus_ticks')) {
                throw new \RuntimeException('The ticks would not be written.');
            }
        });

        [$code, $lines] = $this->tick('2026-12-07 06:00:30');

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The ticks would not be written.');
        $this->assertSame([0, ['Asked for run '.Run::sole()->getKey().' of decide for the schedule monday-morning.']], [$code, $lines]);
    }

    // Fails without: the savepoint around the upsert; on PostgreSQL the failed write aborts the caller's transaction and the flows' read after it throws
    public function test_a_write_that_fails_on_the_server_inside_a_transaction_changes_neither_the_lines_nor_the_exit_code()
    {
        $connection = DB::connection(config('plexus.connection'));
        if ($connection->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Only PostgreSQL aborts the transaction at a failed statement.');
        }
        Queue::fake();
        Exceptions::fake();
        $this->scheduled([$this->entry()]);
        $this->assertTrue(Tick::migrated());
        // The upsert names the unique index; with it gone the server refuses the statement.
        $connection->unprepared('alter table plexus_ticks drop constraint plexus_ticks_name_unique');
        $this->assertGreaterThan(0, $connection->transactionLevel());

        [$code, $lines] = $this->tick('2026-12-07 06:00:30');

        Exceptions::assertReportedCount(1);
        $this->assertSame([0, ['Asked for run '.Run::sole()->getKey().' of decide for the schedule monday-morning.']], [$code, $lines]);
    }

    // Fails without: the record taken before the command reads the flows
    public function test_the_record_is_written_before_any_flow_is_read()
    {
        $this->scheduled([]);
        DB::connection(config('plexus.connection'))->beforeExecuting(function (string $query) {
            if (str_contains($query, 'plexus_flows')) {
                throw new \RuntimeException('The flows would not be read.');
            }
        });

        try {
            $this->tick('2026-12-14 08:00:30 UTC');
            $this->fail('The flows were read.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The flows would not be read.', $error->getMessage());
        }

        $this->assertTrue(Tick::lastRan(Tick::SCHEDULE)->equalTo('2026-12-14 08:00:30 UTC'));
    }
}
