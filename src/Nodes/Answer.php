<?php

namespace NeuroMomentum\Plexus\Nodes;

use Carbon\CarbonImmutable;

/** What a waiting node is given when its run goes on: the answer its wait was closed with, and the wait's times. */
final class Answer
{
    /**
     * @param  string  $answer  one of WaitAnswer::GOES_ON
     * @param  ?string  $note  the note given with the answer; null when none was
     * @param  ?string  $by  who answered; null when no one did (the limit, the time)
     * @param  ?CarbonImmutable  $at  when the wait was answered
     * @param  int  $round  which wait of the node in this run, from 1
     * @param  CarbonImmutable  $due  the wait's limit, or the time waited for
     */
    public function __construct(
        public readonly string $answer,
        public readonly ?string $note,
        public readonly ?string $by,
        public readonly ?CarbonImmutable $at,
        public readonly int $round,
        public readonly CarbonImmutable $due,
    ) {}
}
