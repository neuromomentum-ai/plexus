<?php

namespace NeuroMomentum\Plexus\Support;

use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use Throwable;

/**
 * What of an exception may be stored where a reader of the dashboard will see it. A Plexus exception keeps its message
 * because Plexus wrote it, except those that carry outside text (AgentFailed holds the provider's own words). Any
 * other (a database's, a provider's, the host's) can hold a value, an address or a statement, so only its class is
 * named, and its full message is left to the application's log, where the exception that escaped is reported.
 */
final class Shown
{
    public static function reason(Throwable $e): string
    {
        if (str_starts_with($e::class, 'NeuroMomentum\\Plexus\\') && ! $e instanceof AgentFailed) {
            return $e->getMessage();
        }

        return 'The play stopped on an error ('.class_basename($e::class)."); the full message is in the application's log.";
    }
}
