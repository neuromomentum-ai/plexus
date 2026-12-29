<?php

namespace NeuroMomentum\Plexus\Exceptions;

use NeuroMomentum\Plexus\Dashboard\NotFound;

/**
 * A write of the library of knowledge that its rules refuse, with the sentence that says why as its message: its own
 * type, so that a caller prints or answers it and lets any other error out.
 */
class KnowledgeRefused extends \RuntimeException
{
    /** What a reader is told where the knowledge does not hold together; the problems say what. */
    public const string UNSOUND = 'The knowledge has problems.';

    /**
     * @param  'unsound'|'taken'|'stale'|'missing'|'unmigrated'  $reason
     * @param  array<int|string, mixed>  $problems  by field; of several documents, by their place in the list given and then by field
     */
    public function __construct(public readonly string $reason, public readonly array $problems = [], string $message = '')
    {
        parent::__construct($message);
    }

    /** @param  'base'|'document'  $gone  what is not there */
    public static function missing(string $gone): self
    {
        return new self('missing', ['gone' => $gone], NotFound::MESSAGE);
    }
}
