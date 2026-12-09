<?php

namespace NeuroMomentum\Plexus\Exceptions;

use NeuroMomentum\Plexus\Sources;

/** A source a version's knowledge names cannot be read here, so no draft is made with what it gives. */
class SourceUnreadable extends \RuntimeException
{
    /** @param  list<string>  $bases  the names of the knowledge bases whose source cannot be read */
    public function __construct(public readonly array $bases)
    {
        parent::__construct(count($bases) === 1
            ? 'The source of '.Sources::named($bases).' cannot be read here, so no draft was made.'
            : 'The sources of '.Sources::named($bases).' cannot be read here, so no draft was made.');
    }
}
