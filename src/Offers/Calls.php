<?php

namespace NeuroMomentum\Plexus\Offers;

use NeuroMomentum\Plexus\Models\AgentCall;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Models\Run;

/** Which token started which run. A run is a token's by this record alone, never by the token's name. */
class Calls
{
    public function record(AgentToken $token, Run $run): void
    {
        AgentCall::create(['token_id' => $token->getKey(), 'run_id' => $run->getKey(), 'created_at' => now()]);
    }

    /**
     * The run, where this token started it; null for another's, a deleted token's and no run. Read on the write
     * connection, since an agent asks right after the call that started it.
     */
    public function startedBy(AgentToken $token, int $runId): ?Run
    {
        // As a number: a null key would ask for the calls of the deleted tokens.
        $calls = AgentCall::query()->useWritePdo()->where('token_id', (int) $token->getKey());

        return $calls->where('run_id', $runId)->exists() ? Run::query()->useWritePdo()->find($runId) : null;
    }

    /** @return array<int, int> how many calls started a run in the last twenty-four hours, by the run's flow */
    public function inTheLastDay(): array
    {
        return AgentCall::query()
            ->join('plexus_runs', 'plexus_runs.id', '=', 'plexus_agent_calls.run_id')
            ->where('plexus_agent_calls.created_at', '>=', now()->subDay())
            ->groupBy('plexus_runs.flow_id')
            ->orderBy('plexus_runs.flow_id')
            ->select('plexus_runs.flow_id')
            ->selectRaw('count(*) as calls')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->flow_id => (int) $row->calls])
            ->all();
    }
}
