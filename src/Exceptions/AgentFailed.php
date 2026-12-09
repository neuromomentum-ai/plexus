<?php

namespace NeuroMomentum\Plexus\Exceptions;

use NeuroMomentum\Plexus\Engine\Usage;

class AgentFailed extends \RuntimeException
{
    public const KINDS = ['provider', 'structure', 'size'];

    /**
     * $usage is what the failed call spent, so a failed step is still counted and priced.
     * $kind is `provider` when the call ended in an error, `structure` when the model did not give
     * the structure asked for, or a judge no verdict, and `size` when the call was not made because what
     * it would send was larger than `plexus.max_prompt_bytes`.
     */
    public function __construct(string $message = '', public readonly ?Usage $usage = null, public readonly string $kind = 'provider', ?\Throwable $previous = null)
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException("An agent failure is of kind provider, structure or size, not \"{$kind}\".");
        }
        parent::__construct($message, 0, $previous);
    }
}
