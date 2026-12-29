<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\FailureMail;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Tests\Support\WithoutFailureMailsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A flow's hour and the failed runs held in it. */
class FailureMailTest extends TestCase
{
    use RefreshDatabase;
    use WithoutFailureMailsMigration;

    private const FLOW = 7;

    private CarbonImmutable $start;

    protected function setUp(): void
    {
        parent::setUp();
        $this->start = CarbonImmutable::parse('2026-12-30 08:00:00', 'UTC');
    }

    /** Notes a run that failed so many minutes after the start. */
    private function note(int $run, int $minutes = 0, int $flow = self::FLOW): array
    {
        $at = $this->start->addMinutes($minutes);

        return FailureMail::note($flow, $run, $at, $at);
    }

    /** @return array{?int, ?list<int>} the run the flow's hour began with, and the runs it holds */
    private function hour(): array
    {
        $row = FailureMail::query()->where('flow_id', self::FLOW)->sole();

        return [$row->run_id, $row->held];
    }

    /** @return array{list<array{flow: int, run: int, held: list<int>}>, ?\Throwable} the hours given, and the fault */
    private function taken(int $minutes): array
    {
        $given = [];
        $fault = FailureMail::takeDue($this->start->addMinutes($minutes), function (array $hour) use (&$given) {
            $given[] = $hour;
        });

        return [$given, $fault];
    }

    // Fails without: an hour opened by a flow's first failure
    public function test_the_first_failure_of_a_flow_is_first(): void
    {
        $this->assertSame(['first' => true, 'due' => null], $this->note(1));
        $this->assertSame([1, null], $this->hour());
    }

    // Fails without: the later failures of the hour held, each run once
    public function test_the_other_failures_of_the_hour_are_held_once_each(): void
    {
        $this->note(1);

        $this->assertSame(['first' => false, 'due' => null], $this->note(2, 30));
        $this->note(3, 59);
        $this->note(2, 59);

        $this->assertSame([1, [2, 3]], $this->hour());
    }

    // Fails without: the first run's ending known again by its second in UTC, whatever zone and fraction it comes with
    public function test_the_hours_own_run_is_held_only_where_it_failed_again(): void
    {
        $failed = $this->start->setTimezone('Europe/Vilnius')->addMicroseconds(400_000);
        FailureMail::note(self::FLOW, 1, $failed, $this->start);
        // As the run's row gives it.
        FailureMail::note(self::FLOW, 1, $this->start, $this->start->addMinute());
        $this->assertSame([1, null], $this->hour());

        $this->note(1, 10);

        $this->assertSame([1, [1]], $this->hour());
    }

    // Fails without: the ended hour handed over by the failure that opens the next
    public function test_the_first_failure_after_the_hour_is_first_and_gives_what_the_hour_held(): void
    {
        $this->note(1);
        $this->note(2, 5);
        $this->note(3, 6);

        $due = ['flow' => self::FLOW, 'run' => 1, 'held' => [2, 3]];
        $this->assertSame(['first' => true, 'due' => $due], $this->note(4, 61));
        $this->assertSame([4, null], $this->hour());
    }

    // Fails without: the run noted left out of what its own `due` gives, for it has a mail of its own
    public function test_a_held_run_that_is_first_after_the_hour_is_not_among_what_the_hour_held(): void
    {
        $this->note(1);
        $this->note(2, 5);
        $this->note(3, 6);

        $this->assertSame([3], $this->note(2, 61)['due']['held']);

        $this->note(3, 70);
        $this->assertSame(['first' => true, 'due' => null], $this->note(3, 122));
    }

    // Fails without: the sweep of the hours that have ended, which leaves each row with none held
    public function test_the_held_runs_are_taken_once_when_the_hour_has_ended(): void
    {
        $this->note(1);
        $this->note(2, 5);
        // An hour that holds none, and one that has not ended.
        $this->note(10, flow: 8);
        $this->note(20, 30, flow: 9);
        $this->note(21, 31, flow: 9);

        $this->assertSame([[], null], $this->taken(59));
        $due = ['flow' => self::FLOW, 'run' => 1, 'held' => [2]];
        $this->assertSame([[$due], null], $this->taken(60));
        $this->assertSame([[], null], $this->taken(61));
    }

    // Fails without: takeDue() asking again under the row's lock whether the hour is still due
    public function test_a_sweep_leaves_an_hour_that_the_flows_next_failure_took_first(): void
    {
        $this->note(1);
        $this->note(2, 5);
        $taken = null;
        DB::listen(function (QueryExecuted $query) use (&$taken) {
            if ($taken === null && str_starts_with($query->sql, 'select')) {
                $taken = [];
                $taken = $this->note(3, 61)['due'];
                $this->note(4, 62);
            }
        });

        $this->assertSame([[], null], $this->taken(62));
        $this->assertSame([2], $taken['held']);
        $this->assertSame([3, [4]], $this->hour());
    }

    // Fails without: a row that cannot be taken costing its own hour alone, with its fault reported and handed over
    public function test_a_row_that_cannot_be_taken_does_not_lose_the_others(): void
    {
        Exceptions::fake();
        foreach ([8, self::FLOW] as $flow) {
            $this->note(1, flow: $flow);
            $this->note(2, 5, flow: $flow);
        }
        $broken = new \PDOException('Lock wait timeout exceeded');
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$broken) {
            if ($broken !== null && str_starts_with($sql, 'update') && in_array(8, $bindings, true)) {
                throw $broken;
            }
        });

        [$given, $fault] = $this->taken(60);

        $this->assertSame([[self::FLOW], $broken], [array_column($given, 'flow'), $fault]);
        $this->assertSame([$broken], Exceptions::reported());
        $broken = null;
        $this->assertSame([8], array_column($this->taken(61)[0], 'flow'));
    }

    // Fails without: a failure from before the hour began held as one after it is
    public function test_a_failure_told_after_a_later_one_is_held(): void
    {
        $this->note(2, 5);

        FailureMail::note(self::FLOW, 1, $this->start, $this->start->addMinutes(6));

        $this->assertSame([2, [1]], $this->hour());
    }

    // Fails without: the rows of flows that are gone removed
    public function test_the_row_of_a_flow_that_is_gone_is_forgotten(): void
    {
        $kept = Flow::create(['slug' => 'kept', 'name' => 'Kept']);
        $gone = Flow::create(['slug' => 'gone', 'name' => 'Gone']);
        $this->note(1, flow: $kept->getKey());
        $this->note(2, flow: $gone->getKey());
        $gone->delete();

        $this->assertSame(1, FailureMail::forget());
        $this->assertSame([$kept->getKey()], FailureMail::query()->pluck('flow_id')->all());
    }

    // Fails without: the table asked for by migrated(), and each part of it asked for first in the migration's up()
    public function test_the_migration_run_again_after_a_kill_leaves_the_table_whole(): void
    {
        [$migrated, $whole, $mended, $kept] = $this->withoutFailureMailsMigration(function () {
            $migrated = FailureMail::migrated();
            $shape = fn () => [Schema::getColumns('plexus_failure_mails'), Schema::getIndexes('plexus_failure_mails')];
            $this->failureMailsMigration()->up();
            $whole = $shape();

            // As a start killed between the table and its unique flow leaves it, with two rows of one flow since.
            Schema::table('plexus_failure_mails', fn ($table) => $table->dropUnique(['flow_id']));
            DB::table('plexus_failure_mails')->insert([['flow_id' => self::FLOW], ['flow_id' => self::FLOW]]);
            $this->failureMailsMigration()->up();
            $mended = $shape();

            $this->note(1);
            $this->failureMailsMigration()->up();

            return [$migrated, $whole, $mended, $this->hour()];
        });

        $this->assertSame([false, true], [$migrated, FailureMail::migrated()]);
        $unique = array_filter($whole[1], fn (array $index) => $index['unique']);
        $this->assertContains(['flow_id'], array_column($unique, 'columns'));
        $this->assertSame([$whole, [1, null]], [$mended, $kept]);
    }
}
