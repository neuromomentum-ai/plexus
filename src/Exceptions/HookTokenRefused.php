<?php

namespace NeuroMomentum\Plexus\Exceptions;

/**
 * The making of a hook token that its rules refuse, with the sentence that says why as its message: its own type, so
 * that a caller prints or answers it and lets any other error out.
 */
class HookTokenRefused extends \RuntimeException
{
    /** @param  'unsound'|'taken'  $reason */
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message);
    }
}
