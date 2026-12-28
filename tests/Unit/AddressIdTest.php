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

    // Fails without: the rule of an id that was given out, which starts with no zero and ends where the text ends.
    public function test_the_strict_rule_refuses_a_leading_zero(): void
    {
        foreach (['1', '70', str_repeat('9', 18)] as $id) {
            $this->assertTrue(AddressId::strict($id), $id);
        }

        foreach (['', '0', '007', "7\n", '-1', str_repeat('9', 19)] as $id) {
            $this->assertFalse(AddressId::strict($id), $id);
        }
    }
}
