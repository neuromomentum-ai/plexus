<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\Usage;

final class Outcome
{
    public function __construct(
        public readonly string $port = 'out',
        public readonly array $output = [],
        public readonly ?Usage $usage = null,
    ) {}
}
