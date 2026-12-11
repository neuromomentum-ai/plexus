<?php

namespace NeuroMomentum\Plexus\Queued;

use Cron\CronExpression;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Runs\StartedBy;

/**
 * The firing of one schedule entry of a flow: whether it is due, the key of its minute, and the asking. Not a
 * singleton: QueuedRuns is resolved at each call, as QueuedRuns resolves the fences.
 */
class Schedules
{
    public const TRIGGER = 'trigger.schedule';

    /** Who a schedule's runs are counted for, as the fences count a caller. */
    public static function caller(string $name): string
    {
        return "schedule:{$name}";
    }

    /**
     * The key of the entry's minute as the entry's own clock reads it: `schedule:{name}:{Y-m-d\TH:i}`, so the repeated
     * hour's one local minute is one key and a time of day runs once. When the expression's hours field (the second of
     * its five) is `*` or begins with `*` and a slash, the entry goes straight through the repeated hour, as cron does,
     * and the key carries the entry's offset at that instant after the minute: `schedule:{name}:{Y-m-d\TH:iP}`. A list
     * or a range of hours is a time of day, not a wildcard. A name of 64 makes a key of 96 characters at the most,
     * inside the 191 of a request key. Throws what PHP throws for a timezone it does not know.
     */
    public static function key(string $name, \DateTimeInterface $now, string $timezone, string $cron): string
    {
        $hours = preg_split('/\s+/', trim($cron))[1] ?? '';
        $format = $hours === '*' || str_starts_with($hours, '*/') ? 'Y-m-d\TH:iP' : 'Y-m-d\TH:i';

        return "schedule:{$name}:".\DateTimeImmutable::createFromInterface($now)->setTimezone(new \DateTimeZone($timezone))->format($format);
    }

    /**
     * Whether the entry is due in the minute of $now, by the clock of its own timezone. An entry that is not on is not
     * due, before anything else of it is read. After the library says yes the entry is due only when the expression
     * also holds read plainly on the entry's own clock, or when that clock has just gone forward (the skipped hour's
     * entry, an hour late): the library alone calls an entry of the hour after the repeated one due twice on the day
     * the clocks go back. Throws what the library throws for an expression it refuses and what PHP throws for a
     * timezone it does not know.
     */
    public static function due(array $entry, \DateTimeInterface $now): bool
    {
        if (($entry['on'] ?? null) !== true) {
            return false;
        }

        $expression = new CronExpression($entry['cron']);
        $instant = \DateTimeImmutable::createFromInterface($now);
        if (! $expression->isDue($instant, $entry['timezone'])) {
            return false;
        }

        // The library also calls an expression due in the hour after the repeated one when the entry's clock reads one
        // hour less, so `30 4 * * *` would be due at 03:30 and at 04:30 on the day the clocks go back: two local
        // minutes, two keys, two runs. A second opinion from the entry's own wall clock: due only when the expression
        // also holds read plainly on what the clock shows (its local minute taken as if it were UTC) ...
        $zone = new \DateTimeZone($entry['timezone']);
        $local = $instant->setTimezone($zone);
        if ($expression->isDue(new \DateTimeImmutable($local->format('Y-m-d H:i'), new \DateTimeZone('UTC')), 'UTC')) {
            return true;
        }

        // ... or when the clock has just gone forward, which is the skipped hour's entry an hour late.
        $before = (new \DateTimeImmutable('@'.($instant->getTimestamp() - 3600)))->setTimezone($zone);

        return $local->getOffset() > $before->getOffset();
    }

    /** Whether an earlier run of this entry, which a schedule asked for, is still at it. */
    public static function overlapping(Flow $flow, string $name): bool
    {
        return Run::query()
            ->where('flow_id', $flow->getKey())
            ->where('triggered_by', StartedBy::SCHEDULE)
            ->where('caller', self::caller($name))
            ->inFlight()
            ->exists();
    }

    /**
     * Asks for the run of an entry that is due, of a flow read whole whose active version starts at the trigger: the
     * run that holds the minute's key as it stands, else a new one, stored refused when the fences refuse. The run
     * says which: wasRecentlyCreated false is a holder, status refused a stored refusal, any other a run asked for.
     */
    public function fire(Flow $flow, array $entry, \DateTimeInterface $now): Run
    {
        $name = $entry['name'];
        $key = self::key($name, $now, $entry['timezone'], $entry['cron']);
        $runs = app(QueuedRuns::class);

        if (($held = $runs->held($flow, $key)) !== null) {
            return $held;
        }

        // The holder first, then the overlap, then the asking: a second tick of a minute is told of the first one's run
        // and never takes it for an earlier run of the entry. Overlap needs no fence, so no fence is asked for it.
        if (self::overlapping($flow, $name) && $flow->activeVersion !== null) {
            return $runs->refuse($flow, $flow->activeVersion, $entry['input'], StartedBy::SCHEDULE, self::caller($name), null, $key, new Refusal('overlap', ''));
        }

        return $runs->ask($flow, $entry['input'], StartedBy::SCHEDULE, self::caller($name), null, $key, true);
    }
}
