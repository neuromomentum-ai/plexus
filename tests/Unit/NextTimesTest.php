<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Queued\NextTimes;
use NeuroMomentum\Plexus\Queued\Schedules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NextTimesTest extends TestCase
{
    /** @return array<string, array{string, string, string, list<string>}> */
    public static function times(): array
    {
        return [
            'a Monday, after its minute' => ['0 8 * * 1', 'Europe/Vilnius', '2026-12-07 06:00:30', ['2026-12-14T08:00:00+02:00', '2026-12-21T08:00:00+02:00', '2026-12-28T08:00:00+02:00']],
            'a Monday, just before its minute' => ['0 8 * * 1', 'Europe/Vilnius', '2026-12-07 05:59:30', ['2026-12-07T08:00:00+02:00', '2026-12-14T08:00:00+02:00', '2026-12-21T08:00:00+02:00']],
            'the hour after the repeated one' => ['30 4 * * *', 'Europe/Vilnius', '2026-10-24 12:00:00', ['2026-10-25T04:30:00+02:00', '2026-10-26T04:30:00+02:00', '2026-10-27T04:30:00+02:00']],
            'the repeated hour, before it' => ['30 3 * * *', 'Europe/Vilnius', '2026-10-24 12:00:00', ['2026-10-25T03:30:00+03:00', '2026-10-26T03:30:00+02:00', '2026-10-27T03:30:00+02:00']],
            'the repeated hour, between its passes' => ['30 3 * * *', 'Europe/Vilnius', '2026-10-25 00:45:00', ['2026-10-26T03:30:00+02:00', '2026-10-27T03:30:00+02:00', '2026-10-28T03:30:00+02:00']],
            'the skipped hour' => ['30 3 * * *', 'Europe/Vilnius', '2026-03-28 12:00:00', ['2026-03-29T04:30:00+03:00', '2026-03-30T03:30:00+03:00', '2026-03-31T03:30:00+03:00']],
            'a wildcard hour through the repeated one' => ['*/30 * * * *', 'Europe/Vilnius', '2026-10-25 00:10:00', ['2026-10-25T03:30:00+03:00', '2026-10-25T03:00:00+02:00', '2026-10-25T03:30:00+02:00']],
            'a day of the month' => ['0 7 1 * *', 'Europe/Vilnius', '2026-12-05 10:00:00', ['2027-01-01T07:00:00+02:00', '2027-02-01T07:00:00+02:00', '2027-03-01T07:00:00+02:00']],
            'behind UTC' => ['0 9 * * *', 'America/New_York', '2026-12-05 10:00:00', ['2026-12-05T09:00:00-05:00', '2026-12-06T09:00:00-05:00', '2026-12-07T09:00:00-05:00']],
            'behind UTC, the repeated hour' => ['30 1 * * *', 'America/New_York', '2026-11-01 04:00:00', ['2026-11-01T01:30:00-04:00', '2026-11-02T01:30:00-05:00', '2026-11-03T01:30:00-05:00']],
            'a half-hour change' => ['0 0 * * *', 'Australia/Lord_Howe', '2026-10-03 12:00:00', ['2026-10-04T00:00:00+10:30', '2026-10-05T00:00:00+11:00', '2026-10-06T00:00:00+11:00']],
        ];
    }

    #[DataProvider('times')]
    public function test_the_next_times_are_those_a_tick_fires_in_the_entrys_own_zone(string $cron, string $zone, string $now, array $expected)
    {
        $entry = ['name' => 'monday-morning', 'cron' => $cron, 'timezone' => $zone, 'input' => [], 'on' => true];

        $found = NextTimes::after($entry, new \DateTimeImmutable($now, new \DateTimeZone('UTC')), 3);

        $this->assertSame($expected, array_map(fn (\DateTimeImmutable $at) => $at->format('Y-m-d\TH:i:sP'), $found));
    }

    /** @return array<string, array{string, string, string}> */
    public static function walks(): array
    {
        $rows = [];
        $days = [
            'Europe/Vilnius' => ['2026-03-28', '2026-10-24'],
            'America/New_York' => ['2026-03-07', '2026-10-31'],
        ];
        foreach (['30 3 * * *', '30 4 * * *', '0 8 * * 1', '*/30 * * * *', '0 */2 * * *'] as $cron) {
            foreach ($days as $zone => $starts) {
                foreach ($starts as $start) {
                    $rows["{$cron} {$zone} from {$start}"] = [$cron, $zone, $start];
                }
            }
        }

        return $rows;
    }

    #[DataProvider('walks')]
    public function test_every_next_time_is_one_the_tick_fires_and_starts_a_run_at(string $cron, string $zone, string $start)
    {
        // Four UTC days from the day before the change (a local day, the change day, the day after it), minute by minute.
        $entry = ['name' => 'x', 'cron' => $cron, 'timezone' => $zone, 'input' => [], 'on' => true];
        $utc = new \DateTimeZone('UTC');
        $from = new \DateTimeImmutable("{$start} 00:00:00", $utc);
        $end = $from->modify('+4 days')->getTimestamp();

        $fired = [];
        $keys = [];
        for ($at = $from->getTimestamp(); $at < $end; $at += 60) {
            $instant = (new \DateTimeImmutable('@'.$at))->setTimezone($utc);
            if (! Schedules::due($entry, $instant)) {
                continue;
            }
            $key = Schedules::key('x', $instant, $zone, $cron);
            if (isset($keys[$key])) {
                continue;
            }
            $keys[$key] = true;
            $fired[] = $at;
        }
        $this->assertNotSame([], $fired);

        // Chained from the minute before the walk, each call from the instant the last one answered.
        $chained = [];
        $now = $from->modify('-1 minute');
        while (($next = NextTimes::after($entry, $now, 1)) !== [] && $next[0]->getTimestamp() < $end) {
            $chained[] = $next[0]->getTimestamp();
            $now = $next[0];
        }

        $this->assertSame($fired, $chained);
    }

    public function test_an_entry_that_is_off_is_reckoned_all_the_same_and_the_count_is_kept()
    {
        $entry = ['name' => 'x', 'cron' => '0 8 * * 1', 'timezone' => 'Europe/Vilnius', 'input' => [], 'on' => false];
        $now = new \DateTimeImmutable('2026-12-07 06:00:30', new \DateTimeZone('UTC'));

        $this->assertSame(['2026-12-14T08:00:00+02:00'], array_map(fn ($at) => $at->format('Y-m-d\TH:i:sP'), NextTimes::after($entry, $now)));
        $this->assertCount(2, NextTimes::after($entry, $now, 2));
    }

    public function test_an_expression_that_never_comes_gives_no_time_and_does_not_throw()
    {
        $entry = ['name' => 'x', 'cron' => '0 0 30 2 *', 'timezone' => 'UTC', 'input' => [], 'on' => true];

        $this->assertSame([], NextTimes::after($entry, new \DateTimeImmutable('2026-12-07 06:00:30', new \DateTimeZone('UTC')), 3));
    }

    public function test_a_timezone_php_does_not_know_throws_its_exception()
    {
        $entry = ['name' => 'x', 'cron' => '0 8 * * 1', 'timezone' => 'Mars/Olympus', 'input' => [], 'on' => true];

        $this->expectException(\DateInvalidTimeZoneException::class);
        NextTimes::after($entry, new \DateTimeImmutable('2026-12-07 06:00:30', new \DateTimeZone('UTC')));
    }

    public function test_an_expression_the_library_refuses_throws_the_librarys_exception()
    {
        $entry = ['name' => 'x', 'cron' => '0 8 * *', 'timezone' => 'UTC', 'input' => [], 'on' => true];

        $this->expectException(\InvalidArgumentException::class);
        NextTimes::after($entry, new \DateTimeImmutable('2026-12-07 06:00:30', new \DateTimeZone('UTC')));
    }
}
