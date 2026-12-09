<?php

namespace NeuroMomentum\Plexus\Evaluation;

/** What a check returns to fail a play outright, with its reason: a string is only a miss and null a pass. */
final class Fatal
{
    public function __construct(public readonly string $why) {}
}
