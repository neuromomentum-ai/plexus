<?php

namespace NeuroMomentum\Plexus\Exceptions;

final class InputDoesNotFit extends \RuntimeException
{
    public const SENTENCE = 'The input does not fit what the flow takes.';

    /** @param  array<string, list<string>>  $problems the sentences by the field's dot path */
    public function __construct(public readonly int $version, private readonly array $problems)
    {
        parent::__construct(self::SENTENCE.' '.$this->sentences());
    }

    /** @return array<string, list<string>> */
    public function problems(): array
    {
        return $this->problems;
    }

    /** Every sentence, joined with "; ". */
    public function sentences(): string
    {
        return implode('; ', array_merge(...array_values($this->problems)));
    }
}
