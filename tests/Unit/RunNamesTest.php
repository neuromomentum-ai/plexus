<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Runs\HaltPlace;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Runs\WaitAnswer;
use NeuroMomentum\Plexus\Runs\WaitKind;
use PHPUnit\Framework\TestCase;

// Fails without: each name equal to the word a row in production already holds; a host reads these columns as strings.
final class RunNamesTest extends TestCase
{
    public function test_a_runs_status_is_the_word_its_row_holds(): void
    {
        $this->assertSame('queued', RunStatus::QUEUED);
        $this->assertSame('running', RunStatus::RUNNING);
        $this->assertSame('waiting', RunStatus::WAITING);
        $this->assertSame('done', RunStatus::DONE);
        $this->assertSame('failed', RunStatus::FAILED);
        $this->assertSame('refused', RunStatus::REFUSED);
        $this->assertSame(['queued', 'running', 'waiting', 'done', 'failed', 'refused'], RunStatus::ALL);
        $this->assertSame(['failed', 'refused'], RunStatus::UNWELL);
    }

    public function test_a_runs_failure_is_the_word_its_row_holds(): void
    {
        $this->assertSame('limit', RunFailure::LIMIT);
        $this->assertSame('expired', RunFailure::EXPIRED);
        $this->assertSame('node', RunFailure::NODE);
        $this->assertSame('queue', RunFailure::QUEUE);
        $this->assertSame('stopped', RunFailure::STOPPED);
        $this->assertSame('chain', RunFailure::CHAIN);
        $this->assertSame('chain_budget', RunFailure::CHAIN_BUDGET);
        $this->assertSame('input', RunFailure::INPUT);
        $this->assertSame('ended', RunFailure::ENDED);
    }

    public function test_a_runs_kind_of_start_is_the_word_its_row_holds(): void
    {
        $this->assertSame('manual', StartedBy::MANUAL);
        $this->assertSame('chat', StartedBy::CHAT);
        $this->assertSame('schedule', StartedBy::SCHEDULE);
        $this->assertSame('webhook', StartedBy::WEBHOOK);
        $this->assertSame('evaluation', StartedBy::EVALUATION);
        $this->assertSame('record', StartedBy::RECORD);
        $this->assertSame('event', StartedBy::EVENT);
        $this->assertSame('flow', StartedBy::FLOW);
        $this->assertSame('subflow', StartedBy::SUBFLOW);
        $this->assertSame('mail', StartedBy::MAIL);
        $this->assertSame('mcp', StartedBy::MCP);
        $this->assertSame(['manual', 'draft', 'chat', 'evaluation', 'schedule', 'webhook', 'record', 'event', 'flow', 'subflow', 'mail', 'mcp'], StartedBy::ALL);
        $this->assertSame(['manual', 'draft', 'schedule', 'webhook', 'record', 'event', 'flow', 'mail', 'mcp'], StartedBy::QUEUED);
        $this->assertSame(['schedule', 'webhook', 'record', 'event', 'flow', 'subflow', 'mail', 'mcp'], StartedBy::UNATTENDED);
    }

    // Fails without: the kind draft, in ALL and QUEUED and not in UNATTENDED.
    public function test_a_drafts_run_has_a_kind_of_its_own(): void
    {
        $this->assertSame('draft', StartedBy::DRAFT);
        $this->assertNotContains('draft', StartedBy::UNATTENDED);
    }

    // Fails without: every kind of StartedBy::ALL named on the dashboard, in the order its filter offers them.
    public function test_the_dashboard_names_every_kind_of_start(): void
    {
        $source = __DIR__.'/../../resources/dashboard/src/';
        preg_match('/export const STARTED_BY = \{([^}]*)\}/', file_get_contents($source.'runs/names.ts'), $found);
        preg_match_all("/(\w+): '(\w+)'/", $found[1] ?? '', $pairs);

        $this->assertSame(StartedBy::ALL, $pairs[2]);
        $this->assertSame($pairs[1], $pairs[2]);
        $this->assertStringContainsString('v-for="kind in Object.values(STARTED_BY)"', file_get_contents($source.'pages/Runs.vue'));
    }

    // Fails without: a wait's kind and answer equal to the words its row holds, and the answers after which the run goes on.
    public function test_a_waits_kind_and_answer_are_the_words_its_row_holds(): void
    {
        $this->assertSame('person', WaitKind::PERSON);
        $this->assertSame('time', WaitKind::TIME);
        $this->assertSame('run', WaitKind::RUN);
        $this->assertSame('yes', WaitAnswer::YES);
        $this->assertSame('no', WaitAnswer::NO);
        $this->assertSame('none', WaitAnswer::NONE);
        $this->assertSame('passed', WaitAnswer::PASSED);
        $this->assertSame('ended', WaitAnswer::ENDED);
        $this->assertSame('stopped', WaitAnswer::STOPPED);
        $this->assertSame(['yes', 'no', 'none', 'passed', 'ended'], WaitAnswer::GOES_ON);
    }

    // Fails without: the class HaltPlace
    public function test_the_place_a_run_goes_on_at_is_the_word_its_row_holds(): void
    {
        $this->assertSame('start', HaltPlace::START);
        $this->assertSame('step', HaltPlace::STEP);
        $this->assertSame('answer', HaltPlace::ANSWER);
        $this->assertSame('wait', HaltPlace::WAIT);
        $this->assertSame('none', HaltPlace::NONE);
    }
}
