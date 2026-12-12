<?php

namespace NeuroMomentum\Plexus\Tests\Live;

use NeuroMomentum\Plexus\Tests\Support\PlaysOnTheRealModel;
use NeuroMomentum\Plexus\Tests\Support\ThroughTheBoxOnGemini;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The six journeys of ThroughTheBox on the real Gemini, run only on the owner's word with --group live: 8 answers
 * expected, 11 at most. A busy provider's refusal that laravel/ai retries is not an answer. ThroughTheBoxTest plays the
 * same with Gemini's HTTP faked.
 */
#[Group('live')]
class ThroughTheBoxLiveTest extends TestCase
{
    use PlaysOnTheRealModel;
    use ThroughTheBoxOnGemini;

    private const KEY = 'GEMINI_API_KEY';
}
