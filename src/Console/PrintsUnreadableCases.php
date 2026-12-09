<?php

namespace NeuroMomentum\Plexus\Console;

use NeuroMomentum\Plexus\Exceptions\InvalidCases;

/** What the commands say when a flow's stored cases no longer validate here, instead of ending in a trace. */
trait PrintsUnreadableCases
{
    /** The flow named, then each problem on a line of its own. */
    private function unreadableCases(string $slug, InvalidCases $error): int
    {
        $this->error(InvalidCases::unreadable($slug));
        foreach ($error->problems() as $problem) {
            $this->line($problem);
        }

        return self::FAILURE;
    }
}
