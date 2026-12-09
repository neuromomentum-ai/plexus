<?php

namespace NeuroMomentum\Plexus\Agents;

/** The one seam between the engine and a model: nothing else in the engine talks to an AI SDK. */
interface Caller
{
    public function call(AgentSpec $spec): AgentResult;
}
