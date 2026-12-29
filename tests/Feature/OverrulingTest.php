<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Carbon\CarbonInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Evaluation\Overruling;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Exceptions\OverruleRefused;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class OverrulingTest extends TestCase
{
    use RefreshDatabase;

    private const JUDGE = ['provider' => 'anthropic', 'model' => 'judge-1', 'instructions' => 'Flag a reply that says what the documents do not.', 'max_tokens' => 900];

    private Version $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    private function cases(array $change = []): array
    {
        return $change + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
    }

    private function fixtureCase(int $index): array
    {
        return $this->cases()['cases'][$index];
    }

    private function store(array $set): void
    {
        $this->app->make(Plexus::class)->cases('decide', $set);
    }

    private function fake(AgentResult ...$results): void
    {
        $this->app->instance(Caller::class, new FakeCaller(...$results));
    }

    private function decide(string $kind, string $text = ''): AgentResult
    {
        return new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    private function judged(string $verdict): AgentResult
    {
        return new AgentResult('', ['verdict' => $verdict, 'quote' => 'for Laravel', 'why' => 'The documents never say that.'], [], 'stop', new Usage('anthropic', 'judge-1', 100, 20));
    }

    private function play(?int $runs = null): Evaluation
    {
        return $this->app->make(Evaluator::class)->play($this->version->fresh(), $runs);
    }

    private function set(): CaseSet
    {
        return $this->version->flow->fresh()->caseSet($this->app->make(Registry::class));
    }

    /** One quality case, one run, answered rightly and flagged by the judge alone: a miss with its checks passed. */
    private function flaggedByTheJudge(): Evaluation
    {
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2)]]));
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'));

        return $this->play();
    }

    /** One quality case, one run, answered rightly and passed by the judge. */
    private function passedCleanly(): Evaluation
    {
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2)]]));
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('clean'));

        return $this->play();
    }

    /** Three runs of one quality case needing a third: flagged, flagged, passed. It passes with no overrule. */
    private function passedWithTwoFlags(): Evaluation
    {
        $set = $this->cases(['runs' => 3, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2)]]);
        $set['groups']['answering']['threshold'] = 0.3;
        $this->store($set);
        $this->fake(
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'),
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'),
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('clean'),
        );

        return $this->play();
    }

    private function overruleOnTheConsole(Evaluation $evaluation, string $case = 'answering-1', int $run = 1): void
    {
        $this->artisan('plexus:overrule', ['evaluation' => $evaluation->getKey(), 'case' => $case, 'run' => $run, '--by' => 'gedas', '--note' => 'The documents do say it.'])
            ->assertExitCode(0);
    }

    private function overruling(): Overruling
    {
        return $this->app->make(Overruling::class);
    }

    private function resultOf(Evaluation $evaluation, string $case = 'answering-1', int $run = 1): EvaluationResult
    {
        return $evaluation->results()->where('case_id', $case)->where('run_index', $run)->sole();
    }

    /** What the evaluation and its version look like, to prove a refusal changed nothing. */
    private function snapshot(Evaluation $evaluation): array
    {
        return [$evaluation->fresh()->toArray(), $evaluation->results()->orderBy('id')->get()->toArray(), $this->version->fresh()->toArray()];
    }

    /**
     * Two quality cases: answering-1 right but flagged, then stopped before answering-2 was played: no gate is drawn.
     */
    private function stoppedBeforeItsGate(): Evaluation
    {
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2), $this->fixtureCase(3)]]));
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'));
        $evaluator = $this->app->make(Evaluator::class);
        $evaluation = $evaluator->open($this->version->fresh());
        $evaluator->playOne($evaluation);
        $this->assertTrue($evaluator->stop($evaluation, 'gedas'));

        return $evaluation->fresh();
    }

    public function test_an_overrule_leaves_what_the_command_leaves()
    {
        $evaluation = $this->flaggedByTheJudge();
        $result = $this->resultOf($evaluation);
        $this->assertNull($this->overruling()->whyNot($evaluation, $result));

        $outcome = $this->overruling()->overrule($evaluation, $result, 'gedas', 'The documents do say it.');

        $result->refresh();
        $this->assertNotNull($result->overruled_at);
        $this->assertSame('gedas', $result->overruled_by);
        $this->assertSame('The documents do say it.', $result->overrule_note);
        $this->assertSame('warn', $result->result, 'The result itself is kept as it was.');

        $evaluation->refresh();
        $this->assertSame('passed', $evaluation->status);
        $this->assertFalse($outcome['before']['passed']);
        $this->assertTrue($outcome['after']['passed']);
        // Equal, not identical: a rate of 1.0 is read back from JSON as 1.
        $this->assertEquals($evaluation->gate, $outcome['after']);
        $this->assertSame('passed', $outcome['status']);
        $this->assertTrue($outcome['changed']);
        $this->assertNull($outcome['settled'], 'A mark given says nothing, as the command prints it.');

        $version = $this->version->fresh();
        $this->assertSame('passed', $version->state);
        $this->assertSame($evaluation->getKey(), $version->evaluation['evaluation']);
        $this->assertTrue($version->evaluation['gate']['passed']);
    }

    public function test_an_evaluation_closed_before_its_gate_was_drawn_is_not_overruled()
    {
        $evaluation = $this->stoppedBeforeItsGate();
        $this->assertSame('error', $evaluation->status);
        $this->assertNull($evaluation->gate);
        $result = $this->resultOf($evaluation);
        $before = $this->snapshot($evaluation);

        $this->assertSame('The evaluation was closed before its gate was drawn; replay what is missing first.', $this->overruling()->whyNot($evaluation, $result));
        try {
            $this->overruling()->overrule($evaluation, $result, 'gedas', 'Fine.');
            $this->fail('The overrule was made.');
        } catch (OverruleRefused $refused) {
            $this->assertSame('The evaluation was closed before its gate was drawn; replay what is missing first.', $refused->getMessage());
        }
        $this->assertSame($before, $this->snapshot($evaluation));

        $this->artisan('plexus:overrule', ['evaluation' => $evaluation->getKey(), 'case' => 'answering-1', 'run' => 1, '--by' => 'gedas', '--note' => 'Fine.'])
            ->expectsOutputToContain('The evaluation was closed before its gate was drawn; replay what is missing first.')
            ->assertExitCode(1);
        $this->assertSame($before, $this->snapshot($evaluation));
    }

    public function test_an_evaluation_played_elsewhere_is_not_overruled_here()
    {
        $evaluation = $this->flaggedByTheJudge();
        Evaluation::whereKey($evaluation->getKey())->update(['imported' => true]);
        $evaluation->refresh();
        $result = $this->resultOf($evaluation);
        $before = $this->snapshot($evaluation);

        try {
            $this->overruling()->overrule($evaluation, $result, 'gedas', 'Fine.');
            $this->fail('The overrule was made.');
        } catch (OverruleRefused $refused) {
            $this->assertSame('This evaluation was played elsewhere: it is not overruled here.', $refused->getMessage());
        }
        $this->artisan('plexus:overrule', ['evaluation' => $evaluation->getKey(), 'case' => 'answering-1', 'run' => 1, '--by' => 'gedas', '--note' => 'Fine.'])
            ->expectsOutputToContain('This evaluation was played elsewhere: it is not overruled here.')
            ->assertExitCode(1);

        $this->assertSame($before, $this->snapshot($evaluation));
    }

    public function test_the_refusals_come_in_the_commands_order_and_then_the_case_sets()
    {
        $evaluation = $this->flaggedByTheJudge();
        $result = $this->resultOf($evaluation);

        // A running evaluation is refused first, before whatever else is wrong with the play.
        $evaluation->status = 'running';
        $evaluation->gate = null;
        $this->assertSame('The evaluation is still running; wait until it has finished.', $this->overruling()->whyNot($evaluation, $result));

        // Played elsewhere comes after the play's own refusals and before the missing gate.
        $evaluation->status = 'error';
        $evaluation->imported = true;
        $this->assertSame('This evaluation was played elsewhere: it is not overruled here.', $this->overruling()->whyNot($evaluation, $result));
        $result->result = 'pass';
        $this->assertSame('That result passed; there is nothing to overrule.', $this->overruling()->whyNot($evaluation, $result));
        $result->result = 'warn';
        $evaluation->imported = false;

        // With no gate, the case set is not asked: the gate is what is missing.
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2), $this->fixtureCase(3)]]));
        $this->assertSame('The evaluation was closed before its gate was drawn; replay what is missing first.', $this->overruling()->whyNot($evaluation, $result));

        $evaluation->refresh();
        $this->assertSame('This evaluation played a case set that has since been replaced.', $this->overruling()->whyNot($evaluation, $result));

        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2)]]));
        $this->assertNull($this->overruling()->whyNot($evaluation, $result));
        $this->app->make(Registry::class)->check('ends_at', fn () => 'never', ['node']);
        $this->assertSame(InvalidCases::unreadable('decide'), $this->overruling()->whyNot($evaluation, $result));
    }

    // Fails without: Overruling::caseSet() asks caseSetOrProblems(), so a throwing check is refused as cases that no longer validate
    public function test_an_overrule_a_withdrawal_and_a_foresight_are_refused_when_the_check_now_throws()
    {
        $this->freezeTime();
        $evaluation = $this->flaggedByTheJudge();
        $result = $this->resultOf($evaluation);
        $this->overruling()->overrule($evaluation, $result, 'gedas', 'The documents do say it.');
        $overruled = $this->resultOf($evaluation);
        $flagged = $this->flaggedByTheJudge();
        $open = $this->resultOf($flagged);
        $before = $this->snapshot($evaluation);
        $beforeOpen = $this->snapshot($flagged);
        // A redeploy broke the check.
        $this->app->make(Registry::class)->check('ends_at', fn () => throw new \RuntimeException('The host broke.'), ['node']);
        Exceptions::fake();

        $refused = function (callable $act): string {
            try {
                $act();
            } catch (OverruleRefused $refused) {
                return $refused->getMessage();
            }
            $this->fail('The write was made.');
        };

        $this->assertSame(InvalidCases::unreadable('decide'), $this->overruling()->whyNot($flagged, $open));
        $this->assertSame(InvalidCases::unreadable('decide'), $refused(fn () => $this->overruling()->overrule($flagged, $open, 'gedas', 'The documents do say it.')));
        $this->assertSame(InvalidCases::unreadable('decide'), $refused(fn () => $this->overruling()->withdraw($evaluation, $overruled, 'bo')));
        $this->assertSame(InvalidCases::unreadable('decide'), $refused(fn () => $this->overruling()->foresee($flagged, $open)));
        $this->assertSame(InvalidCases::unreadable('decide'), $refused(fn () => $this->overruling()->foresee($evaluation, $overruled)));

        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
        $this->assertSame($before, $this->snapshot($evaluation));
        $this->assertSame($beforeOpen, $this->snapshot($flagged));
        $this->assertNotNull($this->resultOf($evaluation)->overruled_at);
        $this->assertNull($this->resultOf($flagged)->overruled_at);
    }

    /** Two quality cases, each answered rightly and flagged by the judge: both overrules are needed to pass. */
    private function twoFlagged(): Evaluation
    {
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2), $this->fixtureCase(3)]]));
        $this->fake(
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'),
            $this->decide('answer', 'A flow of 3 steps is quick.'), $this->judged('flagged'),
        );
        $evaluation = $this->play();
        $this->assertSame('failed', $evaluation->status);

        return $evaluation;
    }

    /** The stored gate is the gate of the stored results, and the status is what that gate says. */
    private function assertGateOfTheStoredResults(Evaluation $evaluation, string $status): void
    {
        $stored = Evaluation::find($evaluation->getKey());
        $this->assertEquals($stored->regate($this->set()), $stored->gate);
        $this->assertSame($status, $stored->status);
        $this->assertSame($stored->gate['passed'], $status === 'passed');
    }

    public function test_an_overrule_with_stale_models_draws_the_gate_of_every_stored_overrule()
    {
        $evaluation = $this->twoFlagged();
        // Read before the first overrule, as another tab would hold them.
        $staleEvaluation = Evaluation::find($evaluation->getKey());
        $staleSecond = $this->resultOf($evaluation, 'answering-2');

        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.');
        $this->assertGateOfTheStoredResults($evaluation, 'failed');
        $this->overruling()->overrule($staleEvaluation, $staleSecond, 'bo', 'Fine too.');

        $this->assertGateOfTheStoredResults($evaluation, 'passed');
    }

    public function test_a_withdrawal_with_stale_models_draws_the_gate_of_every_stored_overrule()
    {
        $evaluation = $this->twoFlagged();
        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation, 'answering-2'), 'gedas', 'Fine.');
        $staleEvaluation = Evaluation::find($evaluation->getKey());
        $staleSecond = $this->resultOf($evaluation, 'answering-2');

        $this->overruling()->overrule(Evaluation::find($evaluation->getKey()), $this->resultOf($evaluation), 'bo', 'Fine too.');
        $this->assertGateOfTheStoredResults($evaluation, 'passed');
        $this->overruling()->withdraw($staleEvaluation, $staleSecond, 'cy');

        $this->assertGateOfTheStoredResults($evaluation, 'failed');
        $this->assertSame('failed', $staleEvaluation->status, 'The model given is the row as stored.');
    }

    public function test_a_write_locks_the_evaluations_row_before_the_results()
    {
        // Two writes on different plays of one evaluation are made one after the other only if both wait on the
        // evaluation's row; on SQLite, which locks the whole database, the order of the reads is what can be seen.
        $evaluation = $this->flaggedByTheJudge();
        $result = $this->resultOf($evaluation);
        $reads = [];
        DB::listen(function (QueryExecuted $query) use (&$reads) {
            if (preg_match('/^\s*select\b.*\bfrom\s+[`"]?(plexus_evaluations|plexus_evaluation_results)[`"]?\s+where\s+[`"]?(?:plexus_evaluations|plexus_evaluation_results)?[`"]?\.?[`"]?id[`"]?\s*=/i', $query->sql, $table)) {
                $reads[] = [$table[1], $query->sql];
            }
        });

        $this->overruling()->overrule($evaluation, $result, 'gedas', 'Fine.');

        $this->assertSame(['plexus_evaluations', 'plexus_evaluation_results'], array_column(array_slice($reads, 0, 2), 0));
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->assertStringContainsStringIgnoringCase('for update', $reads[0][1]);
            $this->assertStringContainsStringIgnoringCase('for update', $reads[1][1]);
        }
    }

    /**
     * From the second read of the flow inside the write's own transaction on, the flow read says its case set was
     * replaced, as a replacement committed between two reads would make it. The closure answers how many reads that
     * transaction made, without those of the settle after its commit, or with true every read of the call.
     */
    private function replacedAfterTheFirstReadInATransaction(): \Closure
    {
        $reads = 0;
        $all = 0;
        $closed = false;
        $level = DB::connection()->transactionLevel();
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$closed, $level) {
            if ($event->connection->transactionLevel() === $level) {
                $closed = true;
            }
        });
        Flow::retrieved(function (Flow $flow) use (&$reads, &$all, &$closed, $level) {
            $all++;
            if (! $closed && DB::connection()->transactionLevel() > $level && ++$reads >= 2) {
                $flow->cases_hash = str_repeat('f', 64);
            }
        });

        return function (bool $everyRead = false) use (&$reads, &$all) {
            return $everyRead ? $all : $reads;
        };
    }

    public function test_an_overrule_reads_the_case_set_once_and_draws_the_gate_with_the_set_it_asked()
    {
        $evaluation = $this->flaggedByTheJudge();
        $reads = $this->replacedAfterTheFirstReadInATransaction();

        $outcome = $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.');

        $this->assertSame('passed', $outcome['status']);
        $this->assertSame(1, $reads());
        // latestCounting() decides its candidates under the one read of the flow it makes, so no read is made per
        // candidate, and a settle asks latestCounting() twice.
        $this->assertSame(3, $reads(true));
    }

    public function test_a_withdrawal_reads_the_case_set_once_and_draws_the_gate_with_the_set_it_asked()
    {
        $evaluation = $this->flaggedByTheJudge();
        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.');
        $reads = $this->replacedAfterTheFirstReadInATransaction();

        $outcome = $this->overruling()->withdraw($evaluation, $this->resultOf($evaluation), 'bo');

        $this->assertSame('failed', $outcome['status']);
        $this->assertSame(1, $reads());
        // latestCounting() decides its candidates under the one read of the flow it makes, so no read is made per
        // candidate, and a settle asks latestCounting() twice.
        $this->assertSame(4, $reads(true));
    }

    /** The sentence the write is refused with; the test fails if it is made. */
    private function refusedWith(\Closure $write): string
    {
        try {
            $write();
        } catch (OverruleRefused $refused) {
            return $refused->getMessage();
        }
        $this->fail('The write was made.');
    }

    // Fails without: overrule() checks the note before the transaction, so a bad note on a play that may not be overruled says the note's sentence
    public function test_a_play_that_may_not_be_overruled_says_its_own_sentence_before_a_bad_notes()
    {
        $evaluation = $this->passedCleanly();
        $result = $this->resultOf($evaluation);
        $before = $this->snapshot($evaluation);
        $own = $this->overruling()->whyNot($evaluation, $result);
        $this->assertSame('That result passed; there is nothing to overrule.', $own);

        foreach (['', " \n\t ", str_repeat('é', 2001)] as $note) {
            $this->assertSame($own, $this->refusedWith(fn () => $this->overruling()->overrule($evaluation, $result, 'gedas', $note)));
        }
        $this->assertSame($before, $this->snapshot($evaluation));

        // Guard, passes at once: the name is still asked first of all.
        $this->assertSame('Your name could not be read, so the overrule cannot be recorded.', $this->refusedWith(fn () => $this->overruling()->overrule($evaluation, $result, ' ', '')));
    }

    // Guard, passes at once: a play that may be overruled still says the note's sentence, and nothing changes.
    public function test_a_bad_note_on_a_play_that_may_be_overruled_says_the_notes_sentence_and_changes_nothing()
    {
        $evaluation = $this->flaggedByTheJudge();
        $result = $this->resultOf($evaluation);
        $before = $this->snapshot($evaluation);

        $this->assertSame(Overruling::NO_NOTE, $this->refusedWith(fn () => $this->overruling()->overrule($evaluation, $result, 'gedas', ' ')));
        $this->assertSame('The note is too long: 2000 characters at most.', $this->refusedWith(fn () => $this->overruling()->overrule($evaluation, $result, 'gedas', str_repeat('é', 2001))));
        $this->assertSame($before, $this->snapshot($evaluation));
    }

    public function test_the_engine_decides_what_a_note_and_a_name_may_be()
    {
        $evaluation = $this->flaggedByTheJudge();
        $result = $this->resultOf($evaluation);
        $before = $this->snapshot($evaluation);

        $overrule = fn (string $by, string $note) => fn () => $this->overruling()->overrule($evaluation, $result, $by, $note);
        $this->assertSame("Say why the judge's flag is set aside.", $this->refusedWith($overrule('gedas', " \n\t ")));
        $this->assertSame('The note is too long: 2000 characters at most.', $this->refusedWith($overrule('gedas', str_repeat('é', 2001))));
        $this->assertSame('Your name could not be read, so the overrule cannot be recorded.', $this->refusedWith($overrule('   ', 'Fine.')));
        $this->assertSame($before, $this->snapshot($evaluation));

        $this->overruling()->overrule($evaluation, $result, ' '.str_repeat('é', 300), '  '.str_repeat('é', 2000).' ');
        $result = $this->resultOf($evaluation);
        $this->assertSame(str_repeat('é', 255), $result->overruled_by, 'Shaped as a name the dashboard reads is shaped.');
        $this->assertSame(str_repeat('é', 2000), $result->overrule_note, 'Kept trimmed.');

        $before = $this->snapshot($evaluation);
        $this->assertSame('Your name could not be read, so the withdrawal cannot be recorded.', $this->refusedWith(fn () => $this->overruling()->withdraw($evaluation, $result, ' ')));
        $this->assertSame($before, $this->snapshot($evaluation));
        $this->overruling()->withdraw($evaluation, $result, str_repeat('w', 300).' ');
        $this->assertSame(str_repeat('w', 255), $this->resultOf($evaluation)->overrule_history[0]['withdrawn_by']);
    }

    public function test_a_second_overrule_of_one_result_is_refused_and_the_gate_is_drawn_once()
    {
        $evaluation = $this->flaggedByTheJudge();
        // Both read before either writes, as two tabs would: the second learns of the first inside its transaction.
        $first = $this->resultOf($evaluation);
        $second = $this->resultOf($evaluation);
        $again = Evaluation::find($evaluation->getKey());

        $this->overruling()->overrule($evaluation, $first, 'gedas', 'The documents do say it.');
        $after = $this->snapshot($evaluation);

        try {
            $this->overruling()->overrule($again, $second, 'someone else', 'Again.');
            $this->fail('The second overrule was made.');
        } catch (OverruleRefused $refused) {
            $this->assertSame('That result is already overruled.', $refused->getMessage());
        }

        $this->assertSame($after, $this->snapshot($evaluation));
        $this->assertSame('gedas', $this->resultOf($evaluation)->overruled_by);
    }

    /** The sentence a withdrawal is refused with; the test fails if it is made. */
    private function refusedWithdrawal(Evaluation $evaluation, EvaluationResult $result): string
    {
        try {
            $this->overruling()->withdraw($evaluation, $result, 'bo');
        } catch (OverruleRefused $refused) {
            return $refused->getMessage();
        }
        $this->fail('The withdrawal was made.');
    }

    public function test_a_withdrawal_keeps_the_overrule_in_the_plays_history_and_a_second_comes_after_the_first()
    {
        $this->travelTo('2026-12-01 14:02:00');
        $evaluation = $this->flaggedByTheJudge();
        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'ada@example.com', "The reply is the fixed text,\nand the right one.");
        $this->travelTo('2026-12-03 09:15:00');
        $this->overruling()->withdraw($evaluation, $this->resultOf($evaluation), 'bo@example.com');

        $result = $this->resultOf($evaluation);
        $this->assertNull($result->overruled_at);
        $this->assertNull($result->overruled_by);
        $this->assertNull($result->overrule_note);
        $first = [
            'by' => 'ada@example.com', 'at' => '2026-12-01T14:02:00+00:00', 'note' => "The reply is the fixed text,\nand the right one.",
            'withdrawn_by' => 'bo@example.com', 'withdrawn_at' => '2026-12-03T09:15:00+00:00',
        ];
        $this->assertSameStored([$first], $result->overrule_history);

        $this->travelTo('2026-12-04 10:00:00');
        $this->overruling()->overrule($evaluation, $result, 'cy', 'Again.');
        $this->travelTo('2026-12-05 11:00:00');
        $this->overruling()->withdraw($evaluation, $result, 'dee');

        $this->assertSameStored([$first, [
            'by' => 'cy', 'at' => '2026-12-04T10:00:00+00:00', 'note' => 'Again.',
            'withdrawn_by' => 'dee', 'withdrawn_at' => '2026-12-05T11:00:00+00:00',
        ]], $this->resultOf($evaluation)->overrule_history);
    }

    public function test_withdrawing_the_overrule_that_passed_the_evaluation_fails_it_and_makes_the_version_a_draft_again()
    {
        $evaluation = $this->flaggedByTheJudge();
        $gate = $evaluation->gate;
        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'The documents do say it.');
        $this->assertSame('passed', $this->version->fresh()->state);

        $outcome = $this->overruling()->withdraw($evaluation, $this->resultOf($evaluation), 'bo');

        $evaluation->refresh();
        $this->assertSame('failed', $evaluation->status);
        $this->assertSame('failed', $outcome['status']);
        $this->assertTrue($outcome['changed']);
        $this->assertTrue($outcome['before']['passed']);
        $this->assertEquals($gate, $outcome['after'], 'The gate is drawn as it was before the overrule.');
        $this->assertEquals($gate, $evaluation->gate);
        $version = $this->version->fresh();
        $this->assertSame('draft', $version->state);
        $this->assertNull($version->passed_at);
        $this->assertNull($version->evaluation);
        $this->assertSame('The version was passed and is a draft again: its latest evaluation failed.', $outcome['settled']);
    }

    public function test_withdrawing_under_the_active_version_leaves_it_active()
    {
        $evaluation = $this->flaggedByTheJudge();
        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'The documents do say it.');
        $this->version->fresh()->activate();

        $outcome = $this->overruling()->withdraw($evaluation, $this->resultOf($evaluation), 'bo');

        $this->assertSame('failed', $evaluation->fresh()->status);
        $version = $this->version->fresh();
        $this->assertSame('active', $version->state);
        $this->assertSame($version->getKey(), $version->flow->fresh()->active_version_id);
        $this->assertNull($version->passed_at);
        $this->assertSame("The active version's latest evaluation failed; it stays active, and once retired it needs a new pass.", $outcome['settled']);
    }

    public function test_withdrawing_an_overrule_that_did_not_decide_the_gate_leaves_the_pass_and_the_mark()
    {
        $evaluation = $this->passedWithTwoFlags();
        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.');
        $mark = $this->version->fresh()->evaluation;

        $outcome = $this->overruling()->withdraw($evaluation, $this->resultOf($evaluation), 'bo');

        $this->assertSame('passed', $evaluation->fresh()->status);
        $this->assertSame('passed', $outcome['status']);
        $this->assertFalse($outcome['changed']);
        $this->assertTrue($outcome['after']['passed']);
        $this->assertNull($outcome['settled']);
        $version = $this->version->fresh();
        $this->assertSame('passed', $version->state);
        $this->assertSame($mark, $version->evaluation);
    }

    public function test_each_refusal_of_a_withdrawal_changes_nothing()
    {
        // The test's own updates of the evaluation stamp it again: with the clock held, a second that turns between
        // a snapshot and such an update cannot be taken for a change a refusal made.
        $this->freezeTime();
        $evaluation = $this->flaggedByTheJudge();
        $result = $this->resultOf($evaluation);
        $before = $this->snapshot($evaluation);
        $this->assertSame('That result is not overruled; there is nothing to withdraw.', $this->overruling()->whyNotWithdrawn($evaluation, $result));
        $this->assertSame('That result is not overruled; there is nothing to withdraw.', $this->refusedWithdrawal($evaluation, $result));
        $this->assertSame($before, $this->snapshot($evaluation));

        $this->overruling()->overrule($evaluation, $result, 'gedas', 'The documents do say it.');
        $this->assertNull($this->overruling()->whyNotWithdrawn($evaluation, $result));
        $before = $this->snapshot($evaluation);

        Evaluation::whereKey($evaluation->getKey())->update(['status' => 'running']);
        $this->assertSame('The evaluation is still running; wait until it has finished.', $this->refusedWithdrawal($evaluation, $result));
        Evaluation::whereKey($evaluation->getKey())->update(['status' => 'passed', 'imported' => true]);
        $this->assertSame('This evaluation was played elsewhere: its overrules came with it and are not withdrawn here.', $this->refusedWithdrawal($evaluation, $result));
        Evaluation::whereKey($evaluation->getKey())->update(['imported' => false]);
        $this->assertSame($before, $this->snapshot($evaluation));

        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2), $this->fixtureCase(3)]]));
        $this->assertSame('This evaluation played a case set that has since been replaced.', $this->refusedWithdrawal($evaluation, $result));
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2)]]));
        $this->app->make(Registry::class)->check('ends_at', fn () => 'never', ['node']);
        $this->assertSame(InvalidCases::unreadable('decide'), $this->refusedWithdrawal($evaluation, $result));
        $this->assertNotNull($this->resultOf($evaluation)->overruled_at);
        $this->assertSame('passed', $evaluation->fresh()->status);
    }

    public function test_a_withdrawal_on_the_console_with_nothing_settled_says_only_that_the_evaluation_no_longer_passes()
    {
        // One run of the three the set asks for: it counts for nothing, so settling the version says nothing.
        $this->store($this->cases(['runs' => 3, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2)]]));
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'));
        $evaluation = $this->play(1);
        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.');
        $this->assertSame('passed', $evaluation->fresh()->status);

        $this->artisan('plexus:overrule', ['evaluation' => $evaluation->getKey(), 'case' => 'answering-1', 'run' => 1, '--withdraw' => true, '--by' => 'bo'])
            ->expectsOutput('The evaluation no longer passes.')
            ->doesntExpectOutputToContain('version')
            ->assertExitCode(0);
        $this->assertSame('failed', $evaluation->fresh()->status);
    }

    public function test_the_console_lets_out_an_error_that_is_not_a_refusal()
    {
        // A write that fails for a reason of the database's, not of the rules: it is not a refusal to print.
        $evaluation = $this->flaggedByTheJudge();
        EvaluationResult::updating(fn () => throw new \RuntimeException('The disk is full.'));

        try {
            $this->artisan('plexus:overrule', ['evaluation' => $evaluation->getKey(), 'case' => 'answering-1', 'run' => 1, '--by' => 'gedas', '--note' => 'Fine.'])->run();
            $this->fail('The error was printed as a refusal.');
        } catch (\RuntimeException $error) {
            $this->assertNotInstanceOf(OverruleRefused::class, $error);
            $this->assertSame('The disk is full.', $error->getMessage());
        }
        $this->assertNull($this->resultOf($evaluation)->overruled_at);
    }

    public function test_an_outcome_says_the_status_did_not_change_for_an_error()
    {
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2), $this->fixtureCase(3)]]));
        $this->fake(
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'),
            new AgentResult('overloaded', null, [], 'error', new Usage('anthropic', 'm1', 3, 0)),
        );
        $evaluation = $this->play();

        $outcome = $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.');

        $this->assertSame('error', $outcome['status']);
        $this->assertFalse($outcome['changed']);
        $this->assertNull($outcome['settled']);
    }

    public function test_a_withdrawal_on_the_console()
    {
        $evaluation = $this->flaggedByTheJudge();
        $this->overruleOnTheConsole($evaluation);
        $withdraw = ['evaluation' => $evaluation->getKey(), 'case' => 'answering-1', 'run' => 1, '--withdraw' => true];

        $this->artisan('plexus:overrule', $withdraw + ['--note' => 'Ignored.'])
            ->expectsOutputToContain('A withdrawal needs --by (who withdraws).')
            ->assertExitCode(1);
        $this->assertNotNull($this->resultOf($evaluation)->overruled_at);

        $this->artisan('plexus:overrule', $withdraw + ['--by' => 'bo'])
            ->expectsOutput('Gate before:')
            ->expectsOutput('Gate after:')
            ->expectsOutput('The gate did not pass (0 errors, 0 failures).')
            ->expectsOutput('The evaluation no longer passes. The version was passed and is a draft again: its latest evaluation failed.')
            ->assertExitCode(0);

        $this->assertNull($this->resultOf($evaluation)->overruled_at);
        $this->assertSame('bo', $this->resultOf($evaluation)->overrule_history[0]['withdrawn_by']);
        $this->assertSame('failed', $evaluation->fresh()->status);

        $this->artisan('plexus:overrule', $withdraw + ['--by' => 'bo'])
            ->expectsOutputToContain('That result is not overruled; there is nothing to withdraw.')
            ->assertExitCode(1);
    }

    /** The foresight, with every statement it sent: none may be anything but a select. */
    private function foresee(Evaluation $evaluation, EvaluationResult $result): array
    {
        $written = [];
        $sent = 0;
        DB::listen(function (QueryExecuted $query) use (&$written, &$sent) {
            $sent++;
            if (! preg_match('/^\s*select\b/i', $query->sql)) {
                $written[] = $query->sql;
            }
        });
        $before = $this->snapshot($evaluation);
        $sent = 0;

        $foresight = $this->overruling()->foresee($evaluation, $result);
        $listened = $sent;

        $this->assertGreaterThan(0, $listened, 'The statements were heard.');
        $this->assertSame([], $written, 'The foresight sent only selects.');
        $this->assertSame($before, $this->snapshot($evaluation), 'The foresight changed nothing.');

        return $foresight;
    }

    /** What the foresight said of the gates is what the write then drew. */
    private function assertGatesForeseen(array $foresight, array $outcome): void
    {
        $this->assertEquals($outcome['before'], $foresight['before']);
        $this->assertEquals($outcome['after'], $foresight['after']);
    }

    public function test_the_foresight_of_an_overrule_that_marks_the_version_holds()
    {
        $evaluation = $this->flaggedByTheJudge();
        $result = $this->resultOf($evaluation);
        $number = $this->version->number;

        $foresight = $this->foresee($evaluation, $result);
        $this->assertSame('The evaluation would pass.', $foresight['evaluation']);
        $this->assertSame("Version {$number} would be marked passed.", $foresight['version']);
        $this->assertFalse($foresight['before']['passed']);
        $this->assertTrue($foresight['after']['passed']);

        $outcome = $this->overruling()->overrule($evaluation, $result, 'gedas', 'Fine.');
        $this->assertGatesForeseen($foresight, $outcome);
        $this->assertSame('passed', $evaluation->fresh()->status);
        $version = $this->version->fresh();
        $this->assertSame('passed', $version->state);
        $this->assertTrue($version->passedBy()->is($evaluation));
    }

    public function test_the_foresight_of_a_withdrawal_that_makes_the_version_a_draft_again_holds()
    {
        $evaluation = $this->flaggedByTheJudge();
        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.');
        $result = $this->resultOf($evaluation);

        $foresight = $this->foresee($evaluation, $result);
        $this->assertSame('The evaluation would no longer pass.', $foresight['evaluation']);
        $this->assertSame("Version {$this->version->number} would lose its pass and be a draft again.", $foresight['version']);

        $outcome = $this->overruling()->withdraw($evaluation, $result, 'bo');
        $this->assertGatesForeseen($foresight, $outcome);
        $this->assertSame('failed', $evaluation->fresh()->status);
        $version = $this->version->fresh();
        $this->assertSame('draft', $version->state);
        $this->assertNull($version->passedBy());
    }

    /** @return list<array{string}> the states a version keeps when an overrule gives it a mark */
    public static function statesThatKeepThemselves(): array
    {
        return [['active'], ['retired']];
    }

    #[DataProvider('statesThatKeepThemselves')]
    public function test_the_foresight_of_an_overrule_that_marks_a_version_keeping_its_state_holds(string $state)
    {
        $this->passedCleanly();
        if ($state === 'active') {
            $this->version->fresh()->activate();
        } else {
            Version::whereKey($this->version->getKey())->update(['state' => 'retired']);
        }
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'));
        $evaluation = $this->play();
        $this->assertSame('failed', $evaluation->status);
        $this->assertNull($this->version->fresh()->passedBy(), 'The failure took the mark.');
        $result = $this->resultOf($evaluation);

        $foresight = $this->foresee($evaluation, $result);
        $this->assertSame('The evaluation would pass.', $foresight['evaluation']);
        $this->assertSame("Version {$this->version->number} would hold a pass, and stays {$state}.", $foresight['version']);

        $outcome = $this->overruling()->overrule($evaluation, $result, 'gedas', 'Fine.');
        $this->assertGatesForeseen($foresight, $outcome);
        $version = $this->version->fresh();
        $this->assertSame($state, $version->state);
        $this->assertTrue($version->passedBy()->is($evaluation));
        $this->assertNotNull($version->passed_at);
    }

    public function test_the_foresight_of_a_withdrawal_under_a_retired_version_holds()
    {
        $evaluation = $this->flaggedByTheJudge();
        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.');
        // Retired with its mark, as activating another version leaves it.
        Version::whereKey($this->version->getKey())->update(['state' => 'retired']);
        $this->assertNotNull($this->version->fresh()->passedBy());
        $result = $this->resultOf($evaluation);

        $foresight = $this->foresee($evaluation, $result);
        $this->assertSame('The evaluation would no longer pass.', $foresight['evaluation']);
        $this->assertSame("Version {$this->version->number} would lose its pass.", $foresight['version']);

        $outcome = $this->overruling()->withdraw($evaluation, $result, 'bo');
        $this->assertGatesForeseen($foresight, $outcome);
        $this->assertSame('failed', $evaluation->fresh()->status);
        $version = $this->version->fresh();
        $this->assertSame('retired', $version->state);
        $this->assertNull($version->passed_at);
        $this->assertNull($version->evaluation);
    }

    public function test_the_foresight_of_a_withdrawal_under_the_active_version_holds()
    {
        $evaluation = $this->flaggedByTheJudge();
        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.');
        $this->version->fresh()->activate();
        $result = $this->resultOf($evaluation);

        $foresight = $this->foresee($evaluation, $result);
        $this->assertSame('The evaluation would no longer pass.', $foresight['evaluation']);
        $this->assertSame("Version {$this->version->number} is the active one: it would stay active, and once retired it would need a new pass.", $foresight['version']);

        $outcome = $this->overruling()->withdraw($evaluation, $result, 'bo');
        $this->assertGatesForeseen($foresight, $outcome);
        $this->assertSame('failed', $evaluation->fresh()->status);
        $version = $this->version->fresh();
        $this->assertSame('active', $version->state);
        $this->assertNull($version->passed_at);
    }

    public function test_the_foresight_of_an_overrule_whose_version_follows_a_later_evaluation_holds()
    {
        $this->travelTo('2026-11-27 10:00:00');
        $first = $this->flaggedByTheJudge();
        $this->travelTo('2026-11-27 11:00:00');
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'));
        $second = $this->play();
        $result = $this->resultOf($first);
        $before = $this->version->fresh()->only(['state', 'evaluation', 'passed_at']);

        $foresight = $this->foresee($first, $result);
        $this->assertSame('The evaluation would pass.', $foresight['evaluation']);
        $this->assertSame("Version {$this->version->number}'s mark follows evaluation {$second->getKey()}, so it would not change.", $foresight['version']);

        $outcome = $this->overruling()->overrule($first, $result, 'gedas', 'Fine.');
        $this->assertGatesForeseen($foresight, $outcome);
        $this->assertSame('passed', $first->fresh()->status);
        $this->assertEquals($before, $this->version->fresh()->only(['state', 'evaluation', 'passed_at']));
    }

    public function test_the_foresight_of_an_overrule_of_an_evaluation_that_does_not_count_holds()
    {
        // The set asks for three runs; one was played, so the evaluation says nothing of the version as released.
        $this->store($this->cases(['runs' => 3, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2)]]));
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'));
        $evaluation = $this->play(1);
        $this->assertSame('failed', $evaluation->status);
        $result = $this->resultOf($evaluation);
        $before = $this->version->fresh()->only(['state', 'evaluation', 'passed_at']);

        $foresight = $this->foresee($evaluation, $result);
        $this->assertSame('The evaluation would pass.', $foresight['evaluation']);
        $this->assertSame("This evaluation does not count for version {$this->version->number} now, so the version's mark would not change.", $foresight['version']);

        $outcome = $this->overruling()->overrule($evaluation, $result, 'gedas', 'Fine.');
        $this->assertGatesForeseen($foresight, $outcome);
        $this->assertSame('passed', $evaluation->fresh()->status);
        $this->assertEquals($before, $this->version->fresh()->only(['state', 'evaluation', 'passed_at']));
    }

    public function test_the_foresight_of_a_withdrawal_whose_version_follows_a_later_evaluation_holds()
    {
        $this->travelTo('2026-11-27 10:00:00');
        $first = $this->flaggedByTheJudge();
        $this->overruling()->overrule($first, $this->resultOf($first), 'gedas', 'Fine.');
        $this->travelTo('2026-11-27 11:00:00');
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'));
        $second = $this->play();
        $this->assertSame('failed', $second->status);
        $result = $this->resultOf($first);
        $before = $this->version->fresh()->only(['state', 'evaluation', 'passed_at']);

        $foresight = $this->foresee($first, $result);
        $this->assertSame('The evaluation would no longer pass.', $foresight['evaluation']);
        $this->assertSame("Version {$this->version->number}'s mark follows evaluation {$second->getKey()}, so it would not change.", $foresight['version']);

        $outcome = $this->overruling()->withdraw($first, $result, 'bo');
        $this->assertGatesForeseen($foresight, $outcome);
        $this->assertSame('failed', $first->fresh()->status);
        $this->assertEquals($before, $this->version->fresh()->only(['state', 'evaluation', 'passed_at']));
    }

    public function test_the_foresight_of_a_withdrawal_of_an_evaluation_that_does_not_count_holds()
    {
        // The set asks for three runs; one was played, so the evaluation says nothing of the version as released.
        $this->store($this->cases(['runs' => 3, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2)]]));
        $this->fake($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'));
        $evaluation = $this->play(1);
        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.');
        $this->assertSame('passed', $evaluation->fresh()->status);
        $result = $this->resultOf($evaluation);
        $before = $this->version->fresh()->only(['state', 'evaluation', 'passed_at']);

        $foresight = $this->foresee($evaluation, $result);
        $this->assertSame('The evaluation would no longer pass.', $foresight['evaluation']);
        $this->assertSame("This evaluation does not count for version {$this->version->number} now, so the version's mark would not change.", $foresight['version']);

        $outcome = $this->overruling()->withdraw($evaluation, $result, 'bo');
        $this->assertGatesForeseen($foresight, $outcome);
        $this->assertSame('failed', $evaluation->fresh()->status);
        $this->assertEquals($before, $this->version->fresh()->only(['state', 'evaluation', 'passed_at']));
    }

    public function test_a_foresight_whose_evaluation_would_keep_its_status_says_nothing_of_the_version()
    {
        // An overrule and a withdrawal that decide nothing: the evaluation passes either way.
        $passing = $this->passedWithTwoFlags();
        $result = $this->resultOf($passing);
        $foresight = $this->foresee($passing, $result);
        $this->assertSame('The evaluation would still pass.', $foresight['evaluation']);
        $this->assertNull($foresight['version']);
        $this->assertSame('passed', $this->overruling()->overrule($passing, $result, 'gedas', 'Fine.')['status']);

        $foresight = $this->foresee($passing, $this->resultOf($passing));
        $this->assertSame('The evaluation would still pass.', $foresight['evaluation']);
        $this->assertNull($foresight['version']);
        $this->assertSame('passed', $this->overruling()->withdraw($passing, $this->resultOf($passing), 'bo')['status']);
    }

    public function test_a_foresight_of_an_evaluation_that_fails_either_way_says_nothing_of_the_version()
    {
        // answering-1 right but flagged; answering-2 wrong by its own checks, which no overrule sets aside.
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2), $this->fixtureCase(3)]]));
        $this->fake(
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'),
            $this->decide('answer', 'It takes 14 days.'), $this->judged('clean'),
        );
        $evaluation = $this->play();
        $this->assertSame('failed', $evaluation->status);

        $foresight = $this->foresee($evaluation, $this->resultOf($evaluation));
        $this->assertSame('The evaluation would still not pass.', $foresight['evaluation']);
        $this->assertNull($foresight['version']);
        $this->assertSame('failed', $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.')['status']);

        $foresight = $this->foresee($evaluation, $this->resultOf($evaluation));
        $this->assertSame('The evaluation would still not pass.', $foresight['evaluation']);
        $this->assertNull($foresight['version']);
        $this->assertSame('failed', $this->overruling()->withdraw($evaluation, $this->resultOf($evaluation), 'bo')['status']);
    }

    public function test_a_foresight_of_an_evaluation_that_ended_in_an_error_says_it_stays_one()
    {
        $this->store($this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->fixtureCase(2), $this->fixtureCase(3)]]));
        $this->fake(
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'),
            new AgentResult('overloaded', null, [], 'error', new Usage('anthropic', 'm1', 3, 0)),
        );
        $evaluation = $this->play();
        $this->assertSame('error', $evaluation->status);
        $this->assertNotNull($evaluation->gate);

        $foresight = $this->foresee($evaluation, $this->resultOf($evaluation));
        $this->assertSame('The evaluation ended in an error and stays one.', $foresight['evaluation']);
        $this->assertNull($foresight['version']);
        $this->assertSame('error', $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.')['status']);

        $foresight = $this->foresee($evaluation, $this->resultOf($evaluation));
        $this->assertSame('The evaluation ended in an error and stays one.', $foresight['evaluation']);
        $this->assertSame('error', $this->overruling()->withdraw($evaluation, $this->resultOf($evaluation), 'bo')['status']);
    }

    public function test_a_foresight_of_a_withdrawal_on_an_evaluation_closed_before_its_gate_was_drawn_draws_no_gate()
    {
        $evaluation = $this->stoppedBeforeItsGate();
        // As an overrule made before the evaluation was reopened and stopped would have left it.
        $this->resultOf($evaluation)->update(['overruled_at' => now(), 'overruled_by' => 'gedas', 'overrule_note' => 'Fine.']);
        $result = $this->resultOf($evaluation);

        $foresight = $this->foresee($evaluation, $result);
        $this->assertNull($foresight['before']);
        $this->assertNull($foresight['after']);
        $this->assertSame('The evaluation ended in an error and stays one.', $foresight['evaluation']);
        $this->assertNull($foresight['version']);

        $this->overruling()->withdraw($evaluation, $result, 'bo');
        $this->assertNull($evaluation->fresh()->gate, 'The write keeps no gate either.');
    }

    public function test_a_foresight_of_what_may_not_be_done_is_refused_with_the_reason()
    {
        $passed = $this->passedCleanly();
        try {
            $this->overruling()->foresee($passed, $this->resultOf($passed));
            $this->fail('A foresight was given.');
        } catch (OverruleRefused $refused) {
            $this->assertSame('That result passed; there is nothing to overrule.', $refused->getMessage());
        }

        $flagged = $this->flaggedByTheJudge();
        $this->overruling()->overrule($flagged, $this->resultOf($flagged), 'gedas', 'Fine.');
        Evaluation::whereKey($flagged->getKey())->update(['imported' => true]);
        try {
            $this->overruling()->foresee($flagged->fresh(), $this->resultOf($flagged));
            $this->fail('A foresight was given.');
        } catch (OverruleRefused $refused) {
            $this->assertSame('This evaluation was played elsewhere: its overrules came with it and are not withdrawn here.', $refused->getMessage());
        }
    }

    public function test_a_version_names_the_evaluation_its_mark_rests_on()
    {
        $evaluation = $this->passedCleanly();

        $this->assertTrue($this->version->fresh()->passedBy()->is($evaluation));
    }

    public function test_a_version_not_marked_names_no_evaluation()
    {
        $this->flaggedByTheJudge();

        $this->assertNull($this->version->fresh()->passedBy());
    }

    public function test_a_version_whose_marked_evaluation_is_gone_names_none()
    {
        $evaluation = $this->passedCleanly();
        Evaluation::whereKey($evaluation->getKey())->delete();

        $version = $this->version->fresh();
        $this->assertSame($evaluation->getKey(), $version->evaluation['evaluation'], 'The mark still names it.');
        $this->assertNull($version->passedBy());
    }

    public function test_an_evaluation_with_no_overrule_says_so()
    {
        $evaluation = $this->passedCleanly();

        $this->assertSame(0, $evaluation->overruled());
        $this->assertSame([], $evaluation->overrules());
        $this->assertTrue($evaluation->passesWithoutOverrules($this->set()));
    }

    public function test_an_overrule_that_decided_the_gate_is_counted_listed_and_needed()
    {
        $this->travelTo('2026-12-01 14:02:00');
        $evaluation = $this->flaggedByTheJudge();
        $this->overruleOnTheConsole($evaluation);
        $evaluation->refresh();
        $this->assertSame('passed', $evaluation->status);

        $this->assertSame(1, $evaluation->overruled());
        $overrules = $evaluation->overrules();
        $this->assertCount(1, $overrules);
        $this->assertSame(['case_id' => 'answering-1', 'run_index' => 1, 'by' => 'gedas', 'note' => 'The documents do say it.'], array_diff_key($overrules[0], ['at' => true]));
        $this->assertInstanceOf(CarbonInterface::class, $overrules[0]['at']);
        $this->assertSame('2026-12-01 14:02:00', $overrules[0]['at']->format('Y-m-d H:i:s'));
        $this->assertFalse($evaluation->passesWithoutOverrules($this->set()));
    }

    public function test_the_activations_line_is_said_only_of_an_evaluation_that_passed()
    {
        $evaluation = $this->flaggedByTheJudge();
        $this->overruleOnTheConsole($evaluation);
        $this->assertSame('Its evaluation passed with 1 play overruled, by gedas.', $evaluation->fresh()->overruledLine());

        // A mark left naming it after it failed (its settling never came) must not say it passed.
        foreach (['failed', 'error', 'running'] as $status) {
            Evaluation::whereKey($evaluation->getKey())->update(['status' => $status]);
            $this->assertNull($evaluation->fresh()->overruledLine(), $status);
        }
    }

    // Fails without: the sentence said only where the version's evaluation played another set than the flow holds.
    public function test_a_version_says_when_its_pass_was_on_another_case_set(): void
    {
        $this->assertNull(Evaluation::replacedSetLine(new Version, 'this set'));

        $version = (new Version)->forceFill(['evaluation' => ['cases_hash' => 'this set']]);
        $this->assertNull(Evaluation::replacedSetLine($version, 'this set'));
        $this->assertSame(
            "The flow's case set has been replaced since the evaluation that passed this version.",
            Evaluation::replacedSetLine($version, 'another set'),
        );
    }

    // Fails without: overrules() loads every column of each overruled result (select *)
    public function test_overrules_asks_the_database_only_for_the_columns_it_gives()
    {
        $evaluation = $this->flaggedByTheJudge();
        $this->overruling()->overrule($evaluation, $this->resultOf($evaluation), 'gedas', 'Fine.');

        $selects = [];
        DB::listen(function (QueryExecuted $query) use (&$selects) {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'plexus_evaluation_results')) {
                $selects[] = $query->sql;
            }
        });
        $overrules = $evaluation->fresh()->overrules();

        $this->assertCount(1, $selects);
        $this->assertDoesNotMatchRegularExpression('/select\s+\*|\.\*/i', $selects[0]);
        foreach (['case_id', 'run_index', 'overruled_by', 'overruled_at', 'overrule_note'] as $column) {
            $this->assertStringContainsString($column, preg_split('/\sfrom\s/i', $selects[0])[0]);
        }
        $this->assertCount(1, $overrules);
        $this->assertSame(['at', 'by', 'case_id', 'note', 'run_index'], collect(array_keys($overrules[0]))->sort()->values()->all());
        $this->assertSame(['answering-1', 1, 'gedas', 'Fine.'], [$overrules[0]['case_id'], $overrules[0]['run_index'], $overrules[0]['by'], $overrules[0]['note']]);
        $this->assertInstanceOf(CarbonInterface::class, $overrules[0]['at']);
    }

    public function test_overrules_that_did_not_decide_the_gate_are_listed_by_case_and_run_and_not_needed()
    {
        $evaluation = $this->passedWithTwoFlags();
        $this->assertSame('passed', $evaluation->status);
        $this->overruleOnTheConsole($evaluation, run: 2);
        $this->overruleOnTheConsole($evaluation, run: 1);

        $evaluation->refresh();
        $this->assertSame(2, $evaluation->overruled());
        $this->assertSame([['answering-1', 1], ['answering-1', 2]], array_map(fn ($overrule) => [$overrule['case_id'], $overrule['run_index']], $evaluation->overrules()));
        $this->assertTrue($evaluation->passesWithoutOverrules($this->set()));
    }
}
