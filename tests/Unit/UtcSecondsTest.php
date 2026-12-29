<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Carbon\Carbon;
use NeuroMomentum\Plexus\Support\UtcSeconds;
use PHPUnit\Framework\TestCase;

class UtcSecondsTest extends TestCase
{
    // Fails without: UtcSeconds::of(), which formats a copy of the instant turned to UTC.
    public function test_an_instant_in_another_zone_is_said_in_utc_and_is_not_changed(): void
    {
        $at = Carbon::parse('2026-03-01 01:30:05.250', 'Europe/Vilnius');

        $this->assertSame('2026-02-28T23:30:05Z', UtcSeconds::of($at));
        $this->assertSame('2026-03-01 01:30:05 Europe/Vilnius', $at->format('Y-m-d H:i:s e'));
    }

    // Fails without: UtcSeconds::withOffset(), which spells a copy of the instant turned to UTC with its offset.
    public function test_an_instant_is_said_in_utc_with_its_offset_and_no_instant_is_none(): void
    {
        $at = Carbon::parse('2026-03-01 01:30:05.250', 'Europe/Vilnius');

        $this->assertSame('2026-02-28T23:30:05+00:00', UtcSeconds::withOffset($at));
        $this->assertSame('2026-03-01 01:30:05 Europe/Vilnius', $at->format('Y-m-d H:i:s e'));
        $this->assertNull(UtcSeconds::withOffset(null));
    }

    // Fails without: UtcSeconds::of() taking no instant, which the callers with a stored null rely on.
    public function test_no_instant_is_none_in_the_z_form_too(): void
    {
        $this->assertNull(UtcSeconds::of(null));
    }

    // Fails without: UtcSeconds::stored(), which spells a copy of the instant turned to UTC as a column keeps it.
    public function test_an_instant_is_spelled_for_a_column_without_its_zone_and_fraction(): void
    {
        $at = Carbon::parse('2026-03-01 01:30:05.400', 'Europe/Vilnius');

        $this->assertSame('2026-02-28 23:30:05', UtcSeconds::stored($at));
        $this->assertSame('Europe/Vilnius', $at->timezoneName);
    }
}
