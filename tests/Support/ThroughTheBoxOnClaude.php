<?php

namespace NeuroMomentum\Plexus\Tests\Support;

/** The journeys of ThroughTheBox on Claude, for the faked twin and the live one. */
trait ThroughTheBoxOnClaude
{
    use ThroughTheBox;

    private const MODEL = 'claude-haiku-5-5';

    /**
     * The tokens each answer is capped at. This model thinks by default and its thinking counts against the cap, so a
     * cap sized for one sentence could end an answer before its first word.
     */
    private const MAX_TOKENS = 4096;

    /** The least thinking the model offers; it takes no budget of thinking tokens. */
    private const EFFORT = 'low';

    protected function answering(): array
    {
        return [
            'provider' => 'anthropic',
            'model' => self::MODEL,
            'max_tokens' => self::MAX_TOKENS,
            'options' => ['output_config' => ['effort' => self::EFFORT]],
        ];
    }
}
