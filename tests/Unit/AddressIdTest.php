<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Http\AddressId;
use PHPUnit\Framework\TestCase;

class AddressIdTest extends TestCase
{
    // Fails without: one rule for an id in an address, digits alone and at most 18 of them, a leading zero read.
    public function test_an_id_is_digits_alone_and_at_most_eighteen_of_them(): void
    {
        foreach (['1', '0', '007', str_repeat('9', 18)] as $id) {
            $this->assertTrue(AddressId::reads($id), $id);
        }

        foreach (['', '-1', '1.0', ' 1', 'abc', str_repeat('9', 19)] as $id) {
            $this->assertFalse(AddressId::reads($id), $id);
        }
    }
}
