<?php

namespace NeuroMomentum\Plexus\Exceptions;

use Carbon\CarbonImmutable;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Runs\WaitAnswer;

/**
 * An answer or a stop given to a wait already closed: what closed it (a WaitAnswer), who gave that answer (null when
 * the limit, the time or the end of a called run closed it) and when, with the sentence that says so as its message.
 */
final class WaitAnswered extends \RuntimeException
{
    public function __construct(string $message, public readonly string $answer, public readonly ?string $by, public readonly ?CarbonImmutable $at)
    {
        parent::__construct($message);
    }

    /** The answer the wait holds, as one who came after it is told: its time written as "11 Dec 09:12", in UTC. */
    public static function of(Wait $wait): self
    {
        $at = $wait->answered_at === null ? null : CarbonImmutable::instance($wait->answered_at);
        $when = $at?->utc()->format('j M H:i');
        $ended = $wait->answer === WaitAnswer::ENDED ? 'the called run ended' : $wait->answer;
        $message = $wait->answered_by === null
            ? "The wait has already ended: {$ended} at {$when}."
            : "The wait was already answered {$wait->answer} by {$wait->answered_by} at {$when}.";

        return new self($message, (string) $wait->answer, $wait->answered_by, $at);
    }
}
