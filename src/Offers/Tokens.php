<?php

namespace NeuroMomentum\Plexus\Offers;

use Illuminate\Database\Eloquent\Collection;
use NeuroMomentum\Plexus\Exceptions\HookTokenRefused;
use NeuroMomentum\Plexus\Models\AgentCall;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Support\BearerToken;
use NeuroMomentum\Plexus\Support\Lock;

/**
 * The tokens of outside agents, which belong to no flow. As a webhook's, a token exists in clear only in the return of
 * make(), and every parameter that takes one is marked sensitive.
 */
class Tokens
{
    /** The caller of the runs a token starts. */
    public static function caller(string $name): string
    {
        return 'agent:'.$name;
    }

    public static function migrated(): bool
    {
        return AgentToken::migrated();
    }

    /**
     * Makes a token and answers its row and the token in clear. A name is one among all tokens whatever the case of its
     * letters; no row stands for a name, so its makers wait for each other by a lock on it.
     *
     * @param  ?list<int|string>  $flowIds  the flows it may call, null for every offered flow
     * @return array{0: AgentToken, 1: string}
     *
     * @throws HookTokenRefused
     */
    public function make(string $name, ?array $flowIds, ?string $by = null): array
    {
        BearerToken::checkName($name);
        $token = BearerToken::fresh();
        $flows = $flowIds === null ? null : array_values(array_unique(array_map(intval(...), $flowIds)));

        $store = fn () => BearerToken::store(AgentToken::query(), $name, $token, $by, ['flows' => $flows]);
        $row = app(Lock::class)->hold(
            'agent-token:'.strtolower($name),
            fn () => (new AgentToken)->getConnection()->transaction($store),
        );

        if ($row === null) {
            $taken = "An outside agent's token is already named {$name}, whatever the case of its letters.";

            throw new HookTokenRefused('taken', $taken);
        }

        return [$row, $token];
    }

    /** The token's row; null for a string that is not of a token's shape and for one never made or since deleted. */
    public function find(#[\SensitiveParameter] string $token): ?AgentToken
    {
        return BearerToken::row(AgentToken::query(), 'token_hash', $token);
    }

    /** Whether a token found before is there still, read on the write connection. */
    public function stands(AgentToken $token): bool
    {
        return AgentToken::query()->useWritePdo()->whereKey($token->getKey())->exists();
    }

    /** Writes when the token was last used, at most once a minute. */
    public function used(AgentToken $token): void
    {
        BearerToken::used($token);
    }

    /**
     * Deletes the token. Its calls stay, with no token, so no later token reaches their runs. Tried again after a
     * deadlock, as MySQL may give one with a call that is recorded meanwhile.
     */
    public function delete(int $id): bool
    {
        return (new AgentToken)->getConnection()->transaction(function () use ($id) {
            // Also where the database runs no foreign key's action.
            AgentCall::query()->where('token_id', $id)->update(['token_id' => null]);

            return AgentToken::query()->whereKey($id)->delete() > 0;
        }, 3);
    }

    /** @return Collection<int, AgentToken> every token, by id */
    public function all(): Collection
    {
        return AgentToken::query()->orderBy('id')->get();
    }
}
