<?php

namespace NeuroMomentum\Plexus\Tools;

use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Contracts\Approvable;

/** LimitedTool over a strict tool that may ask for approval. */
#[Strict]
final class StrictApprovableLimitedTool extends LimitedTool implements Approvable
{
    use AsksItsTool;
}
