<?php

namespace NeuroMomentum\Plexus\Agents;

use Closure;

/** For tests, and the default binding until a real caller replaces it: it answers only what it was given. */
final class FakeCaller implements Caller
{
    /** @var list<AgentSpec> every spec it was called with, in order */
    public array $specs = [];

    /** @var list<AgentResult|Closure> */
    private array $results;

    public function __construct(AgentResult|Closure ...$results)
    {
        $this->results = array_values($results);
    }

    public function call(AgentSpec $spec): AgentResult
    {
        $this->specs[] = $spec;

        if ($this->results === []) {
            throw new \LogicException('The fake caller has no result left to answer with.');
        }

        $next = array_shift($this->results);

        return $next instanceof Closure ? $next($spec) : $next;
    }
}
