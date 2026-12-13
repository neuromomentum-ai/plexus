<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\Resources\SkillResource;
use NeuroMomentum\Plexus\Evaluation\Overruling;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Tests\TestCase;

class LengthsTest extends TestCase
{
    // Fails without: one number for each rule, and the public names that carry it unchanged.
    public function test_each_length_is_named_once_and_the_public_names_keep_their_values(): void
    {
        $this->assertSame(2000, Lengths::NOTE);
        $this->assertSame(255, Lengths::LINE);
        $this->assertSame(191, Lengths::KEY);
        $this->assertSame(255, SkillResource::LONGEST);
        $this->assertSame('The note is too long: 2000 characters at most.', Overruling::NOTE_TOO_LONG);
    }

    // Fails without: a name is cut to 255 characters, not bytes, and a note of 2000 characters is kept, one of 2001 refused.
    public function test_a_line_is_cut_by_characters_and_a_note_counted_by_characters(): void
    {
        $overruling = $this->app->make(Overruling::class);

        $this->assertSame(str_repeat('é', 255), Actor::named(str_repeat('é', 300)));
        $this->assertNull($overruling->whyNotNoted(str_repeat('é', 2000)));
        $this->assertSame(Overruling::NOTE_TOO_LONG, $overruling->whyNotNoted(str_repeat('é', 2001)));
    }
}
