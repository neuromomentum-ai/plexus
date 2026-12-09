<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\Feeds\BoundedBody;
use RuntimeException;

class BoundedBodyTest extends TestCase
{
    public function test_it_holds_up_to_its_bound_and_refuses_a_write_past_it_whole()
    {
        $body = new BoundedBody(10);

        $this->assertSame(5, $body->write('abcde'));
        $this->assertSame(5, $body->write('fghij'));
        $this->assertFalse($body->overflowed());

        try {
            $body->write('k');
            $this->fail('A write past the bound was taken.');
        } catch (RuntimeException) {
            $this->assertTrue($body->overflowed());
        }

        $body->rewind();
        $this->assertSame('abcdefghij', $body->getContents());
        $this->assertSame(10, $body->getSize());
    }

    public function test_a_single_write_past_the_bound_writes_nothing()
    {
        $body = new BoundedBody(2097152);

        try {
            $body->write(str_repeat('a', 2097153));
            $this->fail('A write past the bound was taken.');
        } catch (RuntimeException) {
            $this->assertTrue($body->overflowed());
        }

        $this->assertSame(0, $body->getSize());
    }

    public function test_a_reset_empties_it_and_starts_the_count_again()
    {
        $body = new BoundedBody(10);
        $body->write('<html>long');
        $body->rewind();

        $body->reset();

        $this->assertSame(0, $body->getSize());
        $this->assertSame(3, $body->write('xyz'));
        $this->assertSame(7, $body->write('1234567'));
        $body->rewind();
        $this->assertSame('xyz1234567', $body->getContents());
        $this->assertFalse($body->overflowed());
    }
}
