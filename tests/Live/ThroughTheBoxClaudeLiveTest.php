<?php

namespace NeuroMomentum\Plexus\Tests\Live;

use NeuroMomentum\Plexus\Tests\Support\PlaysOnTheRealModel;
use NeuroMomentum\Plexus\Tests\Support\ThroughTheBoxOnClaude;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The six journeys of ThroughTheBox on the real Claude, run only on the owner's word with --group live: 8 answers
 * expected, 11 at most. A busy provider's refusal that laravel/ai retries is not an answer. ThroughTheBoxClaudeTest
 * plays the same with Anthropic's HTTP faked.
 */
#[Group('live')]
class ThroughTheBoxClaudeLiveTest extends TestCase
{
    use PlaysOnTheRealModel;
    use ThroughTheBoxOnClaude;

    private const KEY = 'ANTHROPIC_API_KEY';
}
