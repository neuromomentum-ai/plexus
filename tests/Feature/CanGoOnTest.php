<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\CannotGoOn;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\LoopingFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Whether a failed run can go on, and why not, as HaltedRuns says it of a page of runs. */
class CanGoOnTest extends TestCase
{
    use EndedRuns;
    use LoopingFlow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.queue.connection' => 'database']);
    }

    /** What is said of the run, or null where it has nothing to offer. */
    private function verdict(Run $run): ?array
    {
        return $this->app->make(HaltedRuns::class)->verdicts(collect([$run]))[$run->getKey()] ?? null;
    }

    private function sentence(Run $run): ?string
    {
        return $this->verdict($run)['why']?->getMessage();
    }

    // Fails without: a clause on the Runs page for each reason a run itself has not to go on, or a clause for no reason.
    public function test_the_runs_page_counts_every_reason_of_a_run_that_cannot_go_on()
    {
        $page = file_get_contents(__DIR__.'/../../resources/dashboard/src/runs/goingOn.ts');
        preg_match('/^const CLAUSES.*?^]$/ms', $page, $clauses);
        preg_match_all("/^  \\['([a-z_]+)',/m", $clauses[0], $counted);

        // The rest is of the host, of a press, or of a run with no row to choose.
        $elsewhere = [CannotGoOn::QUEUE, CannotGoOn::NOT_MIGRATED, CannotGoOn::ALREADY, CannotGoOn::NOT_FAILED, CannotGoOn::GONE];
        $this->assertEqualsCanonicalizing(array_diff((new \ReflectionClass(CannotGoOn::class))->getConstants(), $elsewhere), $counted[1]);
    }

    // Fails without: the question each case is named for
    #[DataProvider('endings')]
    public function test_every_way_a_run_fails_says_whether_it_can_go_on(string $ending, ?string $place, ?string $node, ?string $sentence)
    {
        $run = $this->{$ending}();

        $verdict = $this->verdict($run);

        $this->assertNotNull($verdict);
        $this->assertSame(
            [$place, $node, str_replace('{origin}', (string) $run->origin_run_id, (string) $sentence)],
            [$verdict['place'], $verdict['node'], (string) $verdict['why']?->getMessage()],
        );
        $this->assertSame($run->fresh()->failure === 'stopped', $verdict['stopped']);
    }

    // Fails without: the runs that are not failed, and not queued past their minutes, left out
    public function test_a_run_with_nothing_to_offer_is_not_answered()
    {
        $waiting = $this->aWaitingRun();
        $done = $this->play($this->flow(['send' => null]));
        $refused = Run::create(Run::refusedNow($done->version->flow, $done->version, StartedBy::MANUAL, null, null, [], new Refusal('budget', ''), null));
        $running = $this->app->make(Interpreter::class)->begin($done->version, ['text' => 'hi']);
        $queued = $this->aQueuedRun($done->version);

        $this->assertSame([], $this->app->make(HaltedRuns::class)->verdicts(collect([$waiting, $done, $refused, $running, $queued])));
    }

    // Fails without: the comparison of the steps played with the setting as it is now
    public function test_the_limit_is_read_as_it_is_now()
    {
        config(['plexus.max_steps' => 50]);
        $limited = $this->atTheLimitOfSteps(50);
        $failed = $this->aStepFailsAtThe(50);

        $this->assertSame('limit', $this->verdict($limited)['why']->reason);
        $this->assertSame('limit', $this->verdict($failed)['why']->reason);
        $this->assertSame([], $this->verdict($limited)['not_again']);

        config(['plexus.max_steps' => 60]);
        $this->assertNull($this->verdict($limited)['why']);
    }

    // Fails without: the steps of a loop left out of the count, or the states of a page's runs held in memory together
    public function test_runs_that_failed_after_a_long_loop_can_go_on(): void
    {
        $version = $this->looping(
            array_fill_keys(self::fillers(4), null),
            after: ['tidy' => null, 'check' => null, 'send' => self::fails()],
        );
        $runs = collect([$this->over(11, $version), $this->over(11, $version)]);
        $this->assertSame([60, 60], $runs->map(fn (Run $run) => $run->steps()->count())->all());

        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements) {
            $statements[] = $query->sql;
        });
        $verdicts = $this->app->make(HaltedRuns::class)->verdicts($runs);

        $this->assertSame([null, null], array_column($verdicts, 'why'));
        $this->assertCount(2, array_filter($statements, fn (string $sql) => str_contains($sql, 'context')));
    }

    // Fails without: the steps around a loop counted
    public function test_a_run_with_a_loop_that_reached_the_limit_cannot_go_on(): void
    {
        $run = $this->over(11, $this->looping(['write' => null], after: array_fill_keys(self::fillers(49), null)));

        $this->assertSame('This run reached the limit of 50 steps. Raise the limit in Settings and it can go on.', $this->sentence($run));
    }

    // Fails without: a step of a loop that goes on when the count is at the limit
    public function test_a_run_that_failed_in_a_loop_begun_at_the_limit_can_go_on(): void
    {
        config(['plexus.max_steps' => 2]);

        $this->assertNull($this->verdict($this->over(3, $this->looping(['write' => self::fails()])))['why']);
    }

    // Fails without: the look at the caller's kept state
    public function test_a_called_run_can_go_on_only_while_its_caller_is_stopped()
    {
        $caller = $this->aStoppedCaller();
        $called = $this->calledBy($caller);
        $this->assertNull($this->verdict($called)['why']);

        // As the caller's going on marks its state.
        Halt::latestOf($caller)->update(['taken_at' => now()]);
        $this->assertSame('taken', $this->verdict($called)['why']->reason);

        Halt::latestOf($caller)->update(['taken_at' => null]);
        // As on a host without foreign keys, where the caller's kept state stays behind it.
        $this->withoutForeignKeys(fn () => $caller->delete());
        $this->assertSame(str_replace('{origin}', (string) $caller->getKey(), self::TAKEN), $this->sentence($called));
    }

    public static function afterTheTurn(): array
    {
        return [
            'a done run' => ['aDoneTurn', false],
            'a run that plays now' => ['aTurnAtWork', false],
            'a failed run' => ['aFailedTurn', false],
            'a refused run' => ['aRefusedTurn', true],
            'an entry' => ['anEntry', true],
            'an earlier run that ended later' => ['anEarlierTurnEndedLater', true],
            'nothing' => ['nothing', true],
            'the thread deleted' => ['theThreadDeleted', true],
        ];
    }

    // Fails without: the later runs of the thread and their status asked
    #[DataProvider('afterTheTurn')]
    public function test_a_chat_run_can_go_on_only_while_its_conversation_has_no_later_turn(string $after, bool $goesOn)
    {
        $flow = $this->chatFlow();
        $thread = $this->plexus()->thread('chat', 'room');
        $earlier = $this->app->make(Interpreter::class)->begin($flow, ['text' => 'first'], $thread, StartedBy::CHAT);
        $turn = $this->say($thread, 'boom');

        $this->{$after}($thread, $flow, $earlier);

        $this->assertSame($goesOn ? null : self::CONVERSATION, $this->sentence($turn));
    }

    // Fails without: each failed turn asked for a later one of its own
    public function test_of_two_failed_turns_the_later_can_go_on()
    {
        $this->chatFlow();
        $thread = $this->plexus()->thread('chat', 'room');
        [$first, $second] = [$this->say($thread, 'boom'), $this->say($thread, 'boom')];

        $verdicts = $this->app->make(HaltedRuns::class)->verdicts(collect([$first, $second]));

        $this->assertSame(['conversation', null], [$verdicts[$first->getKey()]['why']?->reason, $verdicts[$second->getKey()]['why']]);
    }

    // Fails without: not_again, each step once and without the step that ended the run
    public function test_the_steps_after_the_failed_one_are_named()
    {
        $registry = $this->app->make(Registry::class);
        $rounds = 0;
        $version = $this->branchingBack(function () use (&$rounds) {
            return new Outcome(++$rounds === 1 ? 'again' : 'done', []);
        });
        $registry->node(new ClosureNode('does-summarize', self::fails()));
        $registry->node(new ClosureNode('does-tidy', fn () => new Outcome('out', [])));

        $run = $this->play($version);

        $this->assertSame(['summarize', ['tidy', 'check']], [$this->verdict($run)['node'], $this->verdict($run)['not_again']]);
    }

    // Fails without: the queue asked, of a run that would go on by a job and of one that would go back to wait
    public function test_a_sync_queue_stands_in_the_way()
    {
        $failed = $this->aStepFails();
        $stopped = $this->stopped();
        config(['plexus.queue.connection' => 'sync']);
        $sentence = "Nothing can be run from here: this host's queue would play the run inside the request.";

        $this->assertSame([$sentence, $sentence], [$this->sentence($failed), $this->sentence($stopped)]);
    }

    // Fails without: the queue asked, of the job the run's place goes on by
    public function test_a_queue_that_would_play_inside_the_request_stands_in_the_way()
    {
        if (! method_exists(QueueManager::class, 'route')) {
            $this->markTestSkipped('Queue routes are Laravel 13\'s.');
        }
        $failed = $this->aStepFails();
        $stopped = $this->stopped();
        config(['plexus.queue.connection' => null, 'queue.default' => 'database']);
        Queue::route(ResumeRun::class, connection: 'sync');

        $this->assertSame([null, 'queue'], [$this->verdict($failed)['why']?->reason, $this->verdict($stopped)['why']?->reason]);
    }

    // Fails without: the states, the steps, the callers and the threads each read for the page in one go
    public function test_a_page_of_runs_is_asked_in_a_fixed_number_of_queries()
    {
        $this->asks();
        $this->thanks();
        $this->chatFlow();
        $pairs = fn (int $pairs) => collect(range(1, $pairs))->flatMap(function (int $n) {
            $caller = $this->thank();
            $this->plexus()->stop($caller, 'bob');

            return [$this->calledBy($caller), $this->say($this->plexus()->thread('chat', "room-{$n}-".uniqid()), 'boom')];
        });
        [$two, $twenty] = [$pairs(1), $pairs(10)];
        $halted = $this->app->make(HaltedRuns::class);
        $halted->verdicts($two);

        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements) {
            $statements[] = $query->sql;
        });
        $this->assertCount(2, $halted->verdicts($two));
        $forTwo = count($statements);
        $this->assertCount(20, $halted->verdicts($twenty));

        $this->assertSame($forTwo, count($statements) - $forTwo);
        foreach ($statements as $sql) {
            $this->assertStringNotContainsString('context', $sql);
            $this->assertDoesNotMatchRegularExpression('/select \* from \W*plexus_(halts|waits)/', $sql);
        }
    }
}
