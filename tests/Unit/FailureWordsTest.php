<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Tests\TestCase;

class FailureWordsTest extends TestCase
{
    // Fails without: a failure's code said in words on the server
    public function test_a_code_is_said_in_words(): void
    {
        $this->assertSame("the model's provider", RunFailure::words('provider'));
    }

    // Fails without: a code with no words given as stored
    public function test_a_code_with_no_words_is_given_as_stored(): void
    {
        $this->assertSame('something_else', RunFailure::words('something_else'));
    }

    // Fails without: nothing said of a run with no code
    public function test_no_code_says_nothing(): void
    {
        $this->assertSame(['', ''], [RunFailure::words(null), RunFailure::words('')]);
    }
}
