<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Http\ListParameters;
use PHPUnit\Framework\TestCase;

class ListParametersTest extends TestCase
{
    // Fails without: ListParameters::pageOf(), 1 where `page` is absent or empty, else the rule of a whole number.
    public function test_a_page_is_read_from_a_request(): void
    {
        foreach (['' => 1, '?page=' => 1, '?page=2' => 2, '?page=02' => 2, '?page=0' => null, '?page=1234567890' => 999999999, '?page[]=1' => null] as $query => $page) {
            $this->assertSame($page, ListParameters::pageOf(Request::create('/list'.$query)), $query);
        }
    }

    // Fails without: ListParameters::oneOf(), the values in their order, parted by commas, the last by `or`.
    public function test_a_sentence_names_the_values_in_their_order(): void
    {
        $this->assertSame('kind must be run.', ListParameters::oneOf('kind', ['run']));
        $this->assertSame('kind must be time or run.', ListParameters::oneOf('kind', ['time', 'run']));
        $this->assertSame('kind must be person, time or run.', ListParameters::oneOf('kind', ['person', 'time', 'run']));
    }

    // Fails without: ListParameters::takePage(), which takes an allowed page and leaves the page as it was for any other.
    public function test_a_page_is_taken_only_from_an_allowed_number(): void
    {
        $page = 1;

        $this->assertTrue(ListParameters::takePage('03', $page));
        $this->assertSame(3, $page);
        $this->assertFalse(ListParameters::takePage('0', $page));
        $this->assertSame(3, $page);
    }

    // Fails without: ListParameters::id(), null for what is refused, 0 for what is no row's id, else the id.
    public function test_an_id_is_read_from_a_filter(): void
    {
        foreach (['7' => 7, '007' => 7, '999999999999999999' => 999999999999999999, '0999999999999999999' => 999999999999999999, '1000000000000000000' => 0, '-1' => null, '1.5' => null, 'x' => null] as $value => $id) {
            $this->assertSame($id, ListParameters::id((string) $value, false), (string) $value);
        }
        foreach (['0', '000'] as $value) {
            $this->assertSame([0, null], [ListParameters::id($value, true), ListParameters::id($value, false)], $value);
        }
    }
}
