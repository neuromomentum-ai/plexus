<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Evaluation\EvaluationStatus;
use NeuroMomentum\Plexus\Evaluation\PlayMark;
use NeuroMomentum\Plexus\Evaluation\PlayResult;
use NeuroMomentum\Plexus\Versions\VersionState;
use PHPUnit\Framework\TestCase;

// Fails without: each name equal to the word a row in production already holds; a host reads these columns as strings.
final class EvaluationNamesTest extends TestCase
{
    public function test_an_evaluations_status_is_the_word_its_row_holds(): void
    {
        $this->assertSame('running', EvaluationStatus::RUNNING);
        $this->assertSame('passed', EvaluationStatus::PASSED);
        $this->assertSame('failed', EvaluationStatus::FAILED);
        $this->assertSame('error', EvaluationStatus::ERROR);
        $this->assertSame(['passed', 'failed'], EvaluationStatus::JUDGED);
    }

    public function test_a_plays_result_is_the_word_its_row_holds(): void
    {
        $this->assertSame(['pass', 'warn', 'fail', 'error'], [PlayResult::PASS, PlayResult::WARN, PlayResult::FAIL, PlayResult::ERROR]);
        $this->assertSame(['pass', 'warn', 'fail', 'error'], PlayResult::ALL);
        $this->assertSame(['warn', 'fail'], PlayResult::MISSES);
    }

    public function test_a_plays_mark_is_the_word_the_api_sends(): void
    {
        $this->assertSame(['overruled', 'passed', 'error', 'judge', 'check'], [PlayMark::OVERRULED, PlayMark::PASSED, PlayMark::ERROR, PlayMark::JUDGE, PlayMark::CHECK]);
    }

    public function test_a_versions_state_is_the_word_its_row_holds(): void
    {
        $this->assertSame(['draft', 'passed', 'active', 'retired'], [VersionState::DRAFT, VersionState::PASSED, VersionState::ACTIVE, VersionState::RETIRED]);
    }
}
