<?php

namespace NeuroMomentum\Plexus\Exceptions;

/**
 * The making of a token, a webhook's or an outside agent's, that its rules refuse, saying why in its message: its own
 * type, so that a caller prints or answers it and lets any other error out.
 */
class HookTokenRefused extends \RuntimeException
{
    /** @param  'unsound'|'taken'  $reason */
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message);
    }
}
