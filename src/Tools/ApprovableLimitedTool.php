<?php

namespace NeuroMomentum\Plexus\Tools;

use Laravel\Ai\Contracts\Approvable;

/** LimitedTool over a tool that may ask for approval, and asks the tool whether it does. */
final class ApprovableLimitedTool extends LimitedTool implements Approvable
{
    use AsksItsTool;
}
