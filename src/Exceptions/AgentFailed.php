<?php

namespace NeuroMomentum\Plexus\Exceptions;

use NeuroMomentum\Plexus\Engine\Usage;

class AgentFailed extends \RuntimeException
{
    public const KINDS = ['provider', 'structure', 'size'];

    /**
     * $usage is what the failed call spent, so a failed step is still counted and priced.
     * $kind is `provider` (an error), `structure` (no valid structure or verdict from the model) or `size`
     * (nothing was sent: the prompt exceeded `plexus.max_prompt_bytes`).
     */
    public function __construct(string $message = '', public readonly ?Usage $usage = null, public readonly string $kind = 'provider', ?\Throwable $previous = null)
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException("An agent failure is of kind provider, structure or size, not \"{$kind}\".");
        }
        parent::__construct($message, 0, $previous);
    }
}
