<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\WithoutQueuedMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutThreadEntriesMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A flow's stored case set read without a throw: the set, nothing, or what is wrong with it. */
class FlowCaseSetOrProblemsTest extends TestCase
{
    use RefreshDatabase;
    use WithoutQueuedMigration;
    use WithoutThreadEntriesMigration;

    private const SENTENCE = "The check ends_at could not be asked: it failed on the application's side.";

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    private function flow(bool $withCases = true): Flow
    {
        $plexus = $this->app->make(Plexus::class);
        $plexus->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        if ($withCases) {
            $plexus->cases('decide', ['runs' => 1] + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true));
        }

        return Flow::where('slug', 'decide')->sole();
    }

    public function test_a_set_that_reads_comes_back_with_no_problems_and_its_checks_are_asked_as_often_as_case_set_asks_them(): void
    {
        $flow = $this->flow();
        $asked = 0;
        $this->registry()->check('ends_at', function (array $output, array $case, array $config) use (&$asked) {
            $asked++;

            return ($output['ended_at'] ?? null) === $config['node'] ? null : 'The run did not end there.';
        }, ['node']);
        Exceptions::fake();

        $flow->caseSet($this->registry());
        $byCaseSet = $asked;
        $asked = 0;
        [$set, $problems] = $flow->caseSetOrProblems($this->registry());

        $this->assertInstanceOf(CaseSet::class, $set);
        $this->assertNull($problems);
        $this->assertSame($flow->cases_hash, $set->hash());
        $this->assertGreaterThan(0, $byCaseSet);
        $this->assertSame($byCaseSet, $asked);
        Exceptions::assertNothingReported();
    }

    public function test_a_flow_with_no_cases_answers_neither_and_reports_nothing(): void
    {
        $flow = $this->flow(withCases: false);
        Exceptions::fake();

        $this->assertSame([null, null], $flow->caseSetOrProblems($this->registry()));
        Exceptions::assertNothingReported();
    }

    public function test_a_set_that_no_longer_validates_answers_its_problems(): void
    {
        $flow = $this->flow();
        $this->registry()->check('ends_at', fn () => true, ['node']);
        Exceptions::fake();

        [$set, $problems] = $flow->caseSetOrProblems($this->registry());

        $this->assertNull($set);
        try {
            $flow->caseSet($this->registry());
            $this->fail('The set was read.');
        } catch (InvalidCases $error) {
            $this->assertNotEmpty($error->problems());
            $this->assertSame($error->problems(), $problems);
        }
        Exceptions::assertNothingReported();
    }

    // Fails without: the CheckThrew caught in Flow::caseSetOrProblems()
    public function test_a_check_that_throws_answers_its_sentence_and_the_exception_is_reported_once(): void
    {
        $flow = $this->flow();
        $this->registry()->check('ends_at', fn () => throw new \RuntimeException('The host broke.'), ['node']);
        Exceptions::fake();

        $this->assertSame([null, [self::SENTENCE]], $flow->caseSetOrProblems($this->registry()));
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
    }

    // Fails without: the CheckThrew caught in Flow::caseSetOrProblems()
    public function test_a_validator_that_throws_answers_the_same(): void
    {
        $flow = $this->flow();
        $this->registry()->check('picky', fn () => null, ['node'], fn () => throw new \RuntimeException('The host broke.'));
        $set = $flow->cases;
        $set['cases'][0]['checks'][] = ['use' => 'picky', 'node' => 'declined'];
        // Written around the model: cases_hash no longer matches the stored set, which is harmless here as only the read is exercised.
        DB::table('plexus_flows')->where('id', $flow->getKey())->update(['cases' => json_encode($set)]);
        Exceptions::fake();

        $this->assertSame([null, ["The check picky could not be asked: it failed on the application's side."]], $flow->fresh()->caseSetOrProblems($this->registry()));
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
    }

    // Fails without: casesUnreadable() asking caseSetOrProblems()
    public function test_cases_unreadable_is_true_when_a_check_throws_and_does_not_throw(): void
    {
        $flow = $this->flow();
        $this->assertFalse($flow->casesUnreadable($this->registry()));
        $this->registry()->check('ends_at', fn () => throw new \RuntimeException('The host broke.'), ['node']);
        Exceptions::fake();

        $this->assertTrue($flow->casesUnreadable($this->registry()));
        Exceptions::assertReportedCount(1);
    }
}
