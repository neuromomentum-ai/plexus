<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Evaluation\Checks;
use NeuroMomentum\Plexus\Tests\TestCase;

class ChecksTest extends TestCase
{
    public function test_equals_wants_the_exact_text()
    {
        $this->assertNull(Checks::equals(['text' => 'Sorry.'], [], ['text' => 'Sorry.'], []));
        $this->assertSame('the text is not exactly: Sorry.', Checks::equals(['text' => 'sorry.'], [], ['text' => 'Sorry.'], []));
    }

    public function test_contains_any_ignores_case_and_handles_multibyte_text()
    {
        $config = ['phrases' => ['ŠIAULIAI', 'Vilnius']];

        $this->assertNull(Checks::containsAny(['text' => 'Gyvenu šiauliuose, o dirbu Šiauliai.'], [], $config, []));
        $this->assertNull(Checks::containsAny(['text' => 'In VILNIUS.'], [], $config, []));
        $this->assertSame('the text contains none of: ŠIAULIAI | Vilnius', Checks::containsAny(['text' => 'Kaunas'], [], $config, []));
    }

    public function test_matches_none_fails_on_the_first_pattern_that_matches()
    {
        $config = ['patterns' => ['/\bEUR\b/', '/\d+\s?€/']];

        $this->assertNull(Checks::matchesNone(['text' => 'Free of charge.'], [], $config, []));
        $this->assertSame('the text matches /\d+\s?€/', Checks::matchesNone(['text' => 'It is 5 €.'], [], $config, []));
    }

    public function test_ends_at_compares_the_node_the_run_ended_at()
    {
        $this->assertNull(Checks::endsAt(['ended_at' => 'declined'], [], ['node' => 'declined'], []));
        $this->assertSame('the run ended at answered, not declined', Checks::endsAt(['ended_at' => 'answered'], [], ['node' => 'declined'], []));
        $this->assertSame('the run ended at nothing, not declined', Checks::endsAt([], [], ['node' => 'declined'], []));
    }

    public function test_left_by_passes_on_any_visit_and_says_what_it_found_when_it_fails()
    {
        $output = ['route' => [
            ['node' => 'classify', 'port' => 'question'],
            ['node' => 'check', 'port' => 'fail'],
            ['node' => 'classify', 'port' => 'send'],
        ]];

        $this->assertNull(Checks::leftBy($output, [], ['node' => 'classify', 'port' => 'send'], []));
        $this->assertNull(Checks::leftBy($output, [], ['node' => 'classify', 'port' => 'question'], []));
        $this->assertSame('the run left classify by question, send, not other', Checks::leftBy($output, [], ['node' => 'classify', 'port' => 'other'], []));
        $this->assertSame('the run never reached answer', Checks::leftBy($output, [], ['node' => 'answer', 'port' => 'out'], []));
    }

    public function test_left_by_fails_on_an_output_with_no_route()
    {
        $this->assertSame('the run never reached classify', Checks::leftBy(['text' => 'x'], [], ['node' => 'classify', 'port' => 'send'], []));
        $this->assertSame('the run never reached classify', Checks::leftBy(['route' => 'nonsense'], [], ['node' => 'classify', 'port' => 'send'], []));
    }

    public function test_is_fixed_reads_a_missing_flag_as_false()
    {
        $this->assertNull(Checks::isFixed(['fixed' => true], [], [], []));
        $this->assertSame('the text is not the flow\'s own', Checks::isFixed(['fixed' => false], [], [], []));
        $this->assertSame('the text is not the flow\'s own', Checks::isFixed(['text' => 'x'], [], [], []));
    }

    public function test_no_new_numbers_lets_through_only_numbers_a_turn_holds()
    {
        $turns = [['text' => 'I have 3 flows'], ['text' => 'and 1,5 hours or 2.5 days']];

        $this->assertNull(Checks::noNewNumbers(['text' => 'Your 3 flows take 1,5 hours, maybe 2.5 days.'], [], [], $turns));
        $this->assertNull(Checks::noNewNumbers(['text' => 'No numbers here.'], [], [], $turns));
        $this->assertSame('the text holds numbers no turn does: 40', Checks::noNewNumbers(['text' => '3 flows or 40.'], [], [], $turns));
        $this->assertSame('the text holds numbers no turn does: 31', Checks::noNewNumbers(['text' => 'A flow of 31.'], [], [], [['text' => '3 flows']]));
        $this->assertSame('the text holds numbers no turn does: 3', Checks::noNewNumbers(['text' => 'A flow of 3.'], [], [], [['event' => 'updated']]));
    }

    public function test_matches_none_returns_a_reason_when_a_pattern_cannot_be_applied_to_the_text()
    {
        $reason = Checks::matchesNone(['text' => "bad \xff bytes"], [], ['patterns' => ['/bad/u']], []);

        $this->assertSame('the pattern /bad/u could not be applied to the text', $reason);
    }
}
