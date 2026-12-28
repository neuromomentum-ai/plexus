<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Models\Run;
use PHPUnit\Framework\TestCase;

class RefusalTest extends TestCase
{
    // Fails without: one place that puts a fence's refusal in words, the flow's own text first, 429 for a limit alone.
    public function test_a_refusal_says_the_flows_own_words_or_a_sentence_for_the_reason(): void
    {
        $sentences = [
            'rate' => 'Too many runs of this flow were asked for. Try again later.',
            'budget' => "The flow's budget is spent.",
            'resting' => 'The flow is resting after repeated failures of its provider.',
            'unpriced' => 'The flow cannot be run: a model it calls has no price.',
            'closed' => 'The flow refused the run.',
        ];

        foreach ($sentences as $reason => $sentence) {
            $this->assertSame(['message' => $sentence, 'reason' => $reason, 'status' => $reason === 'rate' ? 429 : 503], Refusal::answer($reason, ''), $reason);
        }

        $this->assertSame(['message' => 'Slow down.', 'reason' => 'rate', 'status' => 429], Refusal::answer('rate', 'Slow down.'));
    }

    // Fails without: Refusal::answerFor(), the words of the run's output.text where it holds text, else the fixed ones.
    public function test_a_refused_run_is_answered_by_its_failure_and_its_text(): void
    {
        $fixed = ['message' => 'The flow refused the run.', 'reason' => 'closed', 'status' => 503];
        $answer = fn (mixed $output): array => Refusal::answerFor((new Run)->forceFill(['failure' => 'closed', 'output' => $output]));

        $this->assertSame(['message' => 'Closed.'] + $fixed, $answer(['text' => 'Closed.']));
        foreach ([['text' => ['Closed.']], ['text' => 7], [], null, 'Closed.'] as $output) {
            $this->assertSame($fixed, $answer($output), json_encode($output));
        }
    }
}
