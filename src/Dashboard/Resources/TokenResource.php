<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Models\HookToken;

/** A `plx_` token's row as the dashboard lists it, a webhook's or an outside agent's: never its hash. */
final class TokenResource
{
    /** @return array<string, mixed> */
    public static function row(HookToken|AgentToken $token): array
    {
        return [
            'id' => $token->getKey(),
            'name' => $token->name,
            'last_four' => $token->last_four,
            'author' => $token->author,
            'created_at' => EvaluationResource::date($token->created_at),
            'last_used_at' => EvaluationResource::date($token->last_used_at),
        ];
    }
}
