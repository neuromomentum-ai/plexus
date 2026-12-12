<?php

namespace NeuroMomentum\Plexus\Nodes;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use NeuroMomentum\Plexus\Runs\WaitKind;

/**
 * What a node's outcome says when the run is to wait there: for a person's answer until a limit, or for a time. Named
 * so as not to meet the model Wait, the row the run's wait is kept in.
 */
final class WaitFor
{
    /**
     * @param  string  $kind  one of WaitKind
     * @param  CarbonImmutable  $until  the limit of a person's answer, or the time waited for, in the application's zone
     * @param  ?string  $shown  what the person is shown; null for a time
     */
    private function __construct(
        public readonly string $kind,
        public readonly CarbonImmutable $until,
        public readonly ?string $shown,
    ) {}

    /** Wait for a person's answer to what they are shown, until $until. */
    public static function person(string $shown, DateTimeInterface $until): self
    {
        return new self(WaitKind::PERSON, self::moment($until), $shown);
    }

    /** Wait until $until. */
    public static function time(DateTimeInterface $until): self
    {
        return new self(WaitKind::TIME, self::moment($until), null);
    }

    /** The same moment in the application's zone: a stored time keeps no zone and is read back in that one. */
    private static function moment(DateTimeInterface $until): CarbonImmutable
    {
        return CarbonImmutable::instance($until)->setTimezone(date_default_timezone_get());
    }
}
