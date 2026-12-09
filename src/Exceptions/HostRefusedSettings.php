<?php

namespace NeuroMomentum\Plexus\Exceptions;

/** Settings the package's rules found sound and the host's own check refused, with the check's sentences: nothing is stored. */
class HostRefusedSettings extends InvalidSettings
{
    /** @param list<string> $problems the sentences of the host's checks, in the order the checks were registered */
    public function __construct(array $problems)
    {
        parent::__construct($problems);
        $this->message = 'The application refused these settings: '.implode('; ', $problems);
    }
}
