<?php

namespace NeuroMomentum\Plexus\Queued;

use Cron\CronExpression;

/**
 * The next times of a schedule entry as the tick would fire them: the library's next dates, kept only when
 * Schedules::due() would say yes to them and their key is not one an earlier pass of the same local minute has taken.
 * Pure; Schedules is called and never edited. It ignores `on`: the caller decides whether the entry would run.
 */
final class NextTimes
{
    /** How many of the library's candidates are looked at before it gives up. */
    public const MAX_LOOKS = 50;

    /**
     * The next $count instants after $now, each in the entry's timezone; fewer when MAX_LOOKS candidates gave fewer.
     * Throws what CronExpression throws for an expression it refuses and what PHP throws for an unknown timezone.
     *
     * @return list<\DateTimeImmutable>
     */
    public static function after(array $entry, \DateTimeInterface $now, int $count = 1): array
    {
        $zone = new \DateTimeZone($entry['timezone']);
        $expression = new CronExpression($entry['cron']);
        $entry = ['on' => true] + $entry;
        $from = \DateTimeImmutable::createFromInterface($now);
        $found = [];

        for ($look = 0; $look < self::MAX_LOOKS && count($found) < $count; $look++) {
            try {
                $candidate = \DateTimeImmutable::createFromInterface($expression->getNextRunDate($from, 0, false, $entry['timezone']))->setTimezone($zone);
            } catch (\RuntimeException) {
                // The library's own bound: an expression with no next date within its reach has no next time.
                break;
            }
            $from = $candidate;

            if (Schedules::due($entry, $candidate) && ! self::heldByEarlierPass($entry, $candidate, $zone)) {
                $found[] = $candidate;
            }
        }

        return $found;
    }

    /** Whether the same local minute was passed just before, by a clock that went back, under the same key. */
    private static function heldByEarlierPass(array $entry, \DateTimeImmutable $candidate, \DateTimeZone $zone): bool
    {
        // By the timestamp: modify() on a zoned time moves by the wall clock, which is what a change of clocks bends.
        $at = $candidate->getTimestamp();
        $back = $candidate->setTimestamp($at - 3 * 3600)->setTimezone($zone)->getOffset() - $candidate->setTimezone($zone)->getOffset();
        if ($back <= 0) {
            return false;
        }

        $earlier = $candidate->setTimestamp($at - $back);

        return Schedules::due($entry, $earlier)
            && Schedules::key('x', $earlier, $entry['timezone'], $entry['cron']) === Schedules::key('x', $candidate, $entry['timezone'], $entry['cron']);
    }
}
