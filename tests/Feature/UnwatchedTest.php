<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Runs\Draft;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Runs\Unwatched;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\WithoutWaitsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Whether a person or the code that asked was there to see a run end. */
class UnwatchedTest extends TestCase
{
    use EndedRuns;
    use RefreshDatabase;
    use WithoutWaitsMigration;

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.queue.connection' => 'database']);
        Queue::fake();
    }

    /** A run of the version put on the queue by $by for $caller, and played by its job. */
    private function queued(Version $version, string $by, ?string $caller = null): Run
    {
        $version->activate();
        $runs = $this->app->make(QueuedRuns::class);
        $run = $runs->ask($version->flow->fresh(), ['text' => 'hi'], $by, $caller);
        $runs->play($run->getKey(), time(), 270);

        return $run->fresh();
    }

    /** The failed run a run of `paid-order-thanks` called, itself put on the queue by $by for $caller. */
    private function calledUnder(string $by, ?string $caller = null): Run
    {
        $this->customerNote(does: self::fails());

        return $this->calledBy($this->queued($this->thanks(), $by, $caller));
    }

    public static function kindsNobodyWatches(): array
    {
        return array_map(fn (string $kind) => [$kind], [
            StartedBy::SCHEDULE, StartedBy::WEBHOOK, StartedBy::RECORD,
            StartedBy::EVENT, StartedBy::FLOW, StartedBy::MAIL, StartedBy::MCP,
        ]);
    }

    // Fails without: the seven kinds of start that no one sees the end of
    #[DataProvider('kindsNobodyWatches')]
    public function test_a_run_no_person_started_is_unwatched(string $kind): void
    {
        $run = $this->queued($this->flow(['send' => self::fails()]), $kind);

        $this->assertSame([true, false], [Unwatched::is($run), Unwatched::ruledOut($run)]);
    }

    public static function manualRuns(): array
    {
        return [
            'by nobody named' => [null, true],
            'by a name of the application' => ['orders', true],
            "by a name that begins as the dashboard's" => ['dashboard-import', true],
            "by a name that begins as the editor's" => ['editor:12', true],
            'by a press' => [RunNow::caller(null), false],
            'by a press of a person' => [RunNow::caller('ada'), false],
        ];
    }

    // Fails without: a queued run told apart by whether "Run now" asked for it, which its row alone does not settle
    #[DataProvider('manualRuns')]
    public function test_a_queued_manual_run_is_unwatched_unless_run_now_asked(?string $caller, bool $unwatched): void
    {
        $run = $this->queued($this->flow(['send' => self::fails()]), StartedBy::MANUAL, $caller);

        $this->assertSame([$unwatched, false], [Unwatched::is($run), Unwatched::ruledOut($run)]);
    }

    // Fails without: a draft's run read as a person's run: watched while it only played, unwatched once it has waited.
    public function test_a_drafts_run_is_watched_until_it_has_waited(): void
    {
        $played = $this->queued($this->flow(['send' => self::fails()]), StartedBy::DRAFT, 'editor:Ona');

        $this->assertSame('failed', $played->status);
        $this->assertFalse(Unwatched::ruledOut($played));
        $this->assertFalse(Unwatched::is($played));

        $waits = $this->waits();
        $this->assertTrue(Unwatched::is($this->queued($waits, StartedBy::DRAFT, 'editor:Ona')));
        $this->assertTrue(Unwatched::is($this->queued($waits, StartedBy::MANUAL, 'dashboard:Ona')));
    }

    // Fails without: queued_at asked of a manual run
    public function test_a_run_played_where_it_was_asked_for_stays_watched_when_it_goes_on(): void
    {
        $this->flow(['send' => self::fails()])->activate();
        $run = $this->plexus()->run('kept', ['text' => 'hi']);
        $this->assertFalse(Unwatched::is($run));

        $this->work($this->sentOn($run));

        $run = $run->fresh();
        $this->assertSame(['failed', true, false], [$run->status, $run->resumed_at !== null, Unwatched::is($run)]);
    }

    // Fails without: a chat's and an evaluation's run taken as watched, also where the run reached a wait
    public function test_a_chat_and_an_evaluation_are_watched(): void
    {
        $waits = $this->waits();
        $chat = $this->plexus()->run('waits', ['text' => 'hi'], $this->plexus()->thread('waits'));
        $evaluated = $this->app->make(Interpreter::class)
            ->run($waits, ['text' => 'hi'], trigger: StartedBy::EVALUATION);
        $this->refusesItsAnswer();
        $this->takenOn($evaluated);

        foreach ([[$chat, 0], [$evaluated, 1]] as [$run, $waited]) {
            $run = $run->fresh();
            $this->assertSame(['failed', $waited], [$run->status, $run->waits()->count()], $run->triggered_by);
            $this->assertSame([false, true], [Unwatched::is($run), Unwatched::ruledOut($run)], $run->triggered_by);
        }
    }

    // Fails without: Wait::migrated() asked before the waits
    public function test_before_the_waits_migration_a_run_played_where_it_was_asked_for_is_watched(): void
    {
        $this->flow(['send' => self::fails()])->activate();

        $unwatched = $this->withoutWaitsMigration(
            fn (): bool => Unwatched::is($this->plexus()->run('kept', ['text' => 'hi'])),
        );

        $this->assertFalse($unwatched);
    }

    public static function callers(): array
    {
        return [
            'on a schedule' => [StartedBy::SCHEDULE, null, true],
            'queued by the code' => [StartedBy::MANUAL, null, true],
            'by Run now' => [StartedBy::MANUAL, RunNow::caller('ada'), false],
        ];
    }

    // Fails without: a called run judged by the run that called it
    #[DataProvider('callers')]
    public function test_a_called_run_is_judged_by_its_caller(string $by, ?string $caller, bool $unwatched): void
    {
        $run = $this->calledUnder($by, $caller);

        $this->assertSame([$unwatched, false], [Unwatched::is($run), Unwatched::ruledOut($run)]);
    }

    // Fails without: the calls followed up to a run that no flow called
    public function test_a_call_of_a_call_is_judged_by_the_top(): void
    {
        $this->customerNote(does: self::fails());
        $this->thanks();
        $top = $this->activated('top', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'thank', 'type' => 'subflow', 'config' => ['flow' => 'paid-order-thanks']],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'Over.']],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'thank'],
            ['from' => 'thank', 'port' => 'out', 'to' => 'end'],
            ['from' => 'thank', 'port' => 'failed', 'to' => 'end'],
            ['from' => 'thank', 'port' => 'refused', 'to' => 'end'],
        ]);
        $lowest = fn (Run $run): Run => $this->calledBy($this->calledBy($run));

        $this->assertTrue(Unwatched::is($lowest($this->queued($top, StartedBy::WEBHOOK))));
        $this->assertFalse(Unwatched::is($lowest($this->queued($top, StartedBy::MANUAL, RunNow::caller('ada')))));
    }

    // Fails without: a called run whose caller cannot be read taken as watched
    public function test_a_called_run_whose_caller_is_gone_is_watched(): void
    {
        $run = $this->calledUnder(StartedBy::SCHEDULE);
        Run::query()->whereKey($run->origin_run_id)->delete();

        $this->assertFalse(Unwatched::is($run->fresh()));
    }

    /** @return array<string, array{string, ?string, bool}> */
    public static function tops(): array
    {
        return [
            'a draft from the editor' => [StartedBy::DRAFT, 'editor:Ona', true],
            'Run now' => [StartedBy::MANUAL, 'dashboard:Ona', false],
            'a schedule' => [StartedBy::SCHEDULE, 'schedule:nightly', false],
        ];
    }

    // Fails without: Draft::is() walking up from a called run to the run that started the chain.
    #[DataProvider('tops')]
    public function test_a_called_run_is_a_drafts_where_the_run_that_started_its_chain_is(string $by, ?string $caller, bool $draft): void
    {
        $called = $this->calledUnder($by, $caller);

        $this->assertSame(StartedBy::SUBFLOW, $called->triggered_by);
        $this->assertSame($draft, Draft::is($called));
    }

    // Fails without: Draft::is() answering no where a caller's row is gone.
    public function test_a_called_run_whose_caller_is_gone_is_no_drafts(): void
    {
        $run = $this->calledUnder(StartedBy::DRAFT, 'editor:Ona');
        Run::query()->whereKey($run->origin_run_id)->delete();

        $this->assertFalse(Draft::is($run->fresh()));
    }
}
