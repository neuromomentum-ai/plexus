<?php

namespace NeuroMomentum\Plexus\Tools;

use Laravel\Ai\Attributes\Strict;

/** LimitedTool over a strict tool: the SDK reads the attribute of an object's own class. */
#[Strict]
final class StrictLimitedTool extends LimitedTool {}
