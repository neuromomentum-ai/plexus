<?php

namespace NeuroMomentum\Plexus\Fences;

/**
 * Why a fence stopped a run, and the words the flow's settings give the caller for it. The budget also says which of
 * its periods refused, `day` or `month`; every other refusal leaves the period null.
 */
final class Refusal
{
    public function __construct(
        public readonly string $reason,
        public readonly string $text,
        public readonly ?string $period = null,
    ) {}
}
