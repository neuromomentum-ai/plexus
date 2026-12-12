<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Evaluation\Overruling;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Tests\TestCase;

class WaitRefusalsTest extends TestCase
{
    // Fails without: one reader for the dashboard to ask before it writes an answer, with the sentences the code throws.
    public function test_an_answer_is_judged_by_its_note_and_its_answer(): void
    {
        $this->assertSame(Wait::NO_NOTE, Wait::whyNotAnswered(false, null));
        $this->assertSame(Wait::NO_NOTE, Wait::whyNotAnswered(false, " \n "));
        $this->assertNull(Wait::whyNotAnswered(true, null));
        $this->assertNull(Wait::whyNotAnswered(false, ' '.str_repeat('é', 2000).' '));
        $this->assertSame(Overruling::NOTE_TOO_LONG, Wait::whyNotAnswered(true, str_repeat('é', 2001)));
        $this->assertSame(Overruling::NOTE_TOO_LONG, Wait::whyNotAnswered(false, str_repeat('é', 2001)));
    }

    // Fails without: one reader for the dashboard to ask before it writes a stop; a null or blank note is no note.
    public function test_a_stops_note_is_judged_trimmed_and_by_characters(): void
    {
        $this->assertNull(Wait::whyNotKept(null));
        $this->assertNull(Wait::whyNotKept('   '));
        $this->assertNull(Wait::whyNotKept(' '.str_repeat('é', 2000).' '));
        $this->assertSame(Overruling::NOTE_TOO_LONG, Wait::whyNotKept(str_repeat('é', 2001)));
    }
}
