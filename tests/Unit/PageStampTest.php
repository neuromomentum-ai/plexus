<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Dashboard\PageStamp;
use PHPUnit\Framework\TestCase;

class PageStampTest extends TestCase
{
    // Fails without: 64 lowercase hex characters read as a stamp, and anything else refused.
    public function test_a_stamp_is_64_lowercase_hex_characters()
    {
        $stamp = str_repeat('a0', 32);

        $this->assertTrue(PageStamp::reads($stamp));
        foreach ([substr($stamp, 1), strtoupper($stamp), 1, null] as $other) {
            $this->assertFalse(PageStamp::reads($other));
        }
    }
}
