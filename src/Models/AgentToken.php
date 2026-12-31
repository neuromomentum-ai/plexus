<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Support\RememberedTables;

/**
 * A token of an outside agent: only the SHA-256 of it and its last four characters are kept, never the token.
 *
 * @property ?list<int> $flows the ids of the flows it may call, null for every offered flow
 */
class AgentToken extends Model
{
    use UsesPlexusConnection;

    /** The key in the container of what migrated() answers for the request or the queued job. */
    public const MIGRATED = 'plexus.agent-tokens-migrated';

    public $timestamps = false;

    protected $table = 'plexus_agent_tokens';

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    /** Whether the tables of the tokens and their calls are there, asked at most once a request. */
    public static function migrated(): bool
    {
        return app(self::MIGRATED);
    }

    /**
     * What migrated() holds for a request. The calls' table is asked for: its migration is the later of the two.
     *
     * @internal the service provider binds what migrated() reads to it.
     */
    public static function tableThere(): bool
    {
        return RememberedTables::tableThere('plexus:agent-calls-table', AgentCall::class);
    }

    /** Whether the token's list lets it call the flow. Whether the flow is offered is asked elsewhere. */
    public function mayCall(Flow $flow): bool
    {
        return $this->flows === null || in_array((int) $flow->getKey(), $this->flows, true);
    }

    protected function casts(): array
    {
        return ['flows' => 'array', 'created_at' => 'datetime', 'last_used_at' => 'datetime'];
    }
}
