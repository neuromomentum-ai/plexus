<?php

namespace NeuroMomentum\Plexus\Tests\Support;

/** The journeys of ThroughTheBox on Gemini, for the faked twin and the live one. */
trait ThroughTheBoxOnGemini
{
    use ThroughTheBox;

    /** See https://ai.google.dev/gemini-api/docs/models/gemini-3.5-flash-lite. */
    private const MODEL = 'gemini-3.5-flash-lite';

    /**
     * The tokens each answer is capped at: a hard cutoff that includes thought tokens, and this model thinks at
     * `minimal` by default (https://ai.google.dev/gemini-api/docs/thinking), so no thinking level is sent.
     */
    private const MAX_TOKENS = 512;

    protected function answering(): array
    {
        return ['provider' => 'gemini', 'model' => self::MODEL, 'max_tokens' => self::MAX_TOKENS];
    }
}
