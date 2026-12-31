<?php

namespace NeuroMomentum\Plexus\Hooks;

use Illuminate\Database\Eloquent\Collection;
use NeuroMomentum\Plexus\Exceptions\HookTokenRefused;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\HookToken;
use NeuroMomentum\Plexus\Support\BearerToken;
use NeuroMomentum\Plexus\Support\ExactMatch;

/**
 * The tokens of a flow's webhook. A token exists in clear only in the return of make(); what is stored is its SHA-256
 * and its last four characters. Every parameter that takes one is marked sensitive so a trace never prints it, and
 * none reaches a query, a log, report(), an exception or a response: a query is given its hash.
 */
class Tokens
{
    public const PREFIX = BearerToken::PREFIX;

    public const LENGTH = BearerToken::LENGTH;

    public const ALPHABET = BearerToken::ALPHABET;

    public const SHAPE = BearerToken::SHAPE;

    public const NAME = BearerToken::NAME;

    /** The caller of the runs a token starts. */
    public static function caller(string $name): string
    {
        return 'hook:'.$name;
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return BearerToken::hash($token);
    }

    /**
     * Makes a token of the flow and answers its row and the token in clear, the one time it exists outside its caller's
     * hand. A name is one in its flow whatever the case of its letters, decided under the flow's row read for update,
     * with the unique indexes behind it.
     *
     * @return array{0: HookToken, 1: string}
     *
     * @throws HookTokenRefused
     */
    public function make(Flow $flow, string $name, ?string $by = null): array
    {
        BearerToken::checkName($name);
        $token = BearerToken::fresh();

        $row = (new HookToken)->getConnection()->transaction(function () use ($flow, $name, $by, $token) {
            Flow::query()->whereKey($flow->getKey())->lockForUpdate()->first();
            $held = HookToken::query()->where('flow_id', $flow->getKey());

            return BearerToken::store($held, $name, $token, $by, ['flow_id' => $flow->getKey()]);
        });

        if ($row === null) {
            throw new HookTokenRefused('taken', "The flow {$flow->slug} already has a token named {$name}, whatever the case of its letters.");
        }

        return [$row, $token];
    }

    /** Deletes the flow's token of exactly this name, as stored ({@see ExactMatch}). */
    public function revoke(Flow $flow, string $name): bool
    {
        $row = ExactMatch::first(HookToken::query()->where('flow_id', $flow->getKey()), 'name', $name);

        if ($row === null) {
            return false;
        }

        return HookToken::query()->whereKey($row->getKey())->delete() > 0;
    }

    /**
     * The row of the token, with its flow's slug as `flow_slug`, in one statement; null with no statement for a string
     * that is not of a token's shape, and null for a token that was never made or has been revoked.
     */
    public function find(#[\SensitiveParameter] string $token): ?HookToken
    {
        $rows = HookToken::query()
            ->join('plexus_flows', 'plexus_flows.id', '=', 'plexus_hook_tokens.flow_id')
            ->select('plexus_hook_tokens.*', 'plexus_flows.slug as flow_slug');

        return BearerToken::row($rows, 'plexus_hook_tokens.token_hash', $token);
    }

    /** Writes when the token was last used, when the row in hand holds none or one a minute old or older. */
    public function used(HookToken $token): void
    {
        BearerToken::used($token);
    }

    /** @return Collection<int, HookToken> the flow's tokens, by id */
    public function of(Flow $flow): Collection
    {
        return HookToken::query()->where('flow_id', $flow->getKey())->orderBy('id')->get();
    }
}
