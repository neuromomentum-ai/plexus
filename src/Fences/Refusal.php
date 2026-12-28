<?php

namespace NeuroMomentum\Plexus\Fences;

use NeuroMomentum\Plexus\Models\Run;

/**
 * Why a fence stopped a run, and the words the flow's settings give the caller for it. The budget also says which of
 * its periods refused, `day` or `month`; every other refusal leaves the period null.
 */
final class Refusal
{
    public function __construct(
        public readonly string $reason,
        public readonly string $text,
        public readonly ?string $period = null,
    ) {}

    /**
     * The answer for a run a fence refused, from its failure and the text of its output.
     *
     * @return array{message: string, reason: string, status: int}
     */
    public static function answerFor(Run $run): array
    {
        $text = is_array($run->output) ? ($run->output['text'] ?? '') : '';

        return self::answer((string) $run->failure, is_string($text) ? $text : '');
    }

    /**
     * A refusal as its caller is answered: the flow's own words for the reason, else a fixed sentence; 429 for a limit, else 503.
     *
     * @return array{message: string, reason: string, status: int}
     */
    public static function answer(string $reason, string $text): array
    {
        return [
            'message' => $text !== '' ? $text : match ($reason) {
                'rate' => 'Too many runs of this flow were asked for. Try again later.',
                'budget' => "The flow's budget is spent.",
                'resting' => 'The flow is resting after repeated failures of its provider.',
                'unpriced' => 'The flow cannot be run: a model it calls has no price.',
                default => 'The flow refused the run.',
            },
            'reason' => $reason,
            'status' => $reason === 'rate' ? 429 : 503,
        ];
    }
}
