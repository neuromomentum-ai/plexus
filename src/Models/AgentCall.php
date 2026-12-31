<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/** Which outside agent's token started which run; `token_id` is null once the token is deleted. */
class AgentCall extends Model
{
    use UsesPlexusConnection;

    public $timestamps = false;

    protected $table = 'plexus_agent_calls';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
