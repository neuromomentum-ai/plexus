<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Support\SaveTime;
use NeuroMomentum\Plexus\Tests\TestCase;

class SaveTimeTest extends TestCase
{
    use RefreshDatabase;

    private function skill(string $name): Skill
    {
        return Skill::query()->create(['name' => $name, 'description' => 'First.', 'instructions' => 'Do it.', 'tools' => []]);
    }

    // Fails without: SaveTime::spelled(), its utc() under another time zone, and its null for no time or one that throws
    public function test_a_stored_time_is_spelled_in_utc_and_none_is_null(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Vilnius');
        try {
            $row = (new Skill)->setRawAttributes(['updated_at' => '2026-12-03 12:00:00']);
            $this->assertSame('2026-12-03T10:00:00+00:00', SaveTime::spelled($row));
        } finally {
            date_default_timezone_set($zone);
        }

        $this->assertNull(SaveTime::spelled(new Skill));
        $this->assertNull(SaveTime::spelled((new Skill)->setRawAttributes(['updated_at' => 'not a time'])));
    }

    // Fails without: $latest + 1 stored by SaveTime::save() when the clock has not passed $latest
    public function test_two_saves_in_one_second_store_two_times(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $row = $this->skill('faq');
        $now = Carbon::now()->getTimestamp();

        SaveTime::save($row, ['description' => 'Second.'], SaveTime::of($row));
        $this->assertSame($now + 1, SaveTime::of($row->fresh()));

        SaveTime::save($row, ['description' => 'Third.'], SaveTime::of($row));
        $this->assertSame($now + 2, SaveTime::of($row->fresh()));
        $this->assertSame('Third.', $row->fresh()->description);
    }

    // Fails without: the stored time forgotten by SaveTime::save() when the row's own cannot be read, whatever $latest is
    public function test_a_time_that_cannot_be_read_is_forgotten_before_the_save(): void
    {
        if (config('database.connections.testing.driver') !== 'sqlite') {
            // MariaDB, MySQL and PostgreSQL refuse to store such a value in a timestamp column, so no row can hold it there.
            $this->markTestSkipped('Only SQLite stores a timestamp that is no time.');
        }
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->skill('faq');
        DB::table('plexus_skills')->update(['updated_at' => 'not a time']);
        $row = Skill::query()->sole();
        $this->assertNull(SaveTime::of($row));

        SaveTime::save($row, ['description' => 'Second.'], Carbon::now()->getTimestamp() - 100);

        $this->assertSame(Carbon::now()->getTimestamp(), SaveTime::of($row->fresh()));
    }

    // Fails without: $latest, not the row's own time, asked by SaveTime::save() for the time to pass
    public function test_a_latest_time_of_another_row_is_passed(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        $row = $this->skill('faq');
        $latest = Carbon::now()->getTimestamp() + 5;

        SaveTime::save($row, ['description' => 'Second.'], $latest);

        $this->assertSame($latest + 1, SaveTime::of($row->fresh()));
    }
}
