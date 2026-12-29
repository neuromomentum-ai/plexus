<?php

namespace NeuroMomentum\Plexus\Console;

use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;

/** The flow a command's `flow` argument names. */
trait FindsFlow
{
    /** Null once the command has said why there is no such flow. */
    private function flow(Plexus $plexus): ?Flow
    {
        try {
            return $plexus->flow($this->argument('flow'));
        } catch (UnknownFlow $error) {
            $this->error($error->getMessage());

            return null;
        }
    }
}
