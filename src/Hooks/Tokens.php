<?php

namespace NeuroMomentum\Plexus\Hooks;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Exceptions\HookTokenRefused;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\HookToken;

/**
 * The making, finding and revoking of the tokens of a flow's webhook. A token exists in clear in the return of make()
 * and nowhere else: what is stored is its SHA-256 and its last four characters. Every parameter that takes a token in
 * clear is marked sensitive, so that a trace never prints it, and none is passed to a query, a log call, report(), an
 * exception or a response: a query is given its hash.
 */
class Tokens
{
    public const PREFIX = 'plx_';

    public const LENGTH = 40;

    public const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public const SHAPE = '/\Aplx_[0-9A-Za-z]{40}\z/';

    public const NAME = Settings::SCHEDULE_NAME;

    /** The caller of the runs a token starts. */
    public static function caller(string $name): string
    {
        return 'hook:'.$name;
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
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
        if (preg_match(self::NAME, $name) !== 1) {
            throw new HookTokenRefused('unsound', "A token's name must be 1 to 64 letters, digits, - or _.");
        }

        $token = self::PREFIX;
        for ($drawn = 0; $drawn < self::LENGTH; $drawn++) {
            // The system's randomness, and no source a host or a test can set: Str::random() can be given a fixed sequence.
            $token .= self::ALPHABET[random_int(0, 61)];
        }

        $row = (new HookToken)->getConnection()->transaction(function () use ($flow, $name, $by, $token) {
            Flow::query()->whereKey($flow->getKey())->lockForUpdate()->first();

            $lowered = strtolower($name);
            foreach (HookToken::query()->where('flow_id', $flow->getKey())->pluck('name') as $held) {
                if (strtolower((string) $held) === $lowered) {
                    return null;
                }
            }

            try {
                // In a savepoint: on PostgreSQL a violation aborts the whole transaction, an outer one included.
                return HookToken::query()->withSavepointIfNeeded(fn () => HookToken::create([
                    'flow_id' => $flow->getKey(), 'name' => $name, 'token_hash' => self::hash($token),
                    'last_four' => substr($token, -4), 'author' => Actor::named($by), 'created_at' => now(),
                ]));
            } catch (UniqueConstraintViolationException) {
                // Another maker took the name, or the hash, between the read and the insert. Answered after the
                // transaction, so that nothing of the statement's message (its bindings hold the hash) is let out.
                return null;
            }
        });

        if ($row === null) {
            throw new HookTokenRefused('taken', "The flow {$flow->slug} already has a token named {$name}, whatever the case of its letters.");
        }

        return [$row, $token];
    }

    /** Deletes the flow's token of exactly this name, as stored: the database narrows, and the stored name decides. */
    public function revoke(Flow $flow, string $name): bool
    {
        $row = HookToken::query()->where('flow_id', $flow->getKey())->where('name', $name)->get()
            ->first(fn (HookToken $row) => $row->name === $name);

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
        if (preg_match(self::SHAPE, $token) !== 1) {
            return null;
        }

        $hash = self::hash($token);

        $row = HookToken::query()
            ->join('plexus_flows', 'plexus_flows.id', '=', 'plexus_hook_tokens.flow_id')
            ->where('plexus_hook_tokens.token_hash', $hash)
            ->select('plexus_hook_tokens.*', 'plexus_flows.slug as flow_slug')
            ->first();

        return $row !== null && hash_equals((string) $row->token_hash, $hash) ? $row : null;
    }

    /** Writes when the token was last used, when the row in hand holds none or one a minute old or older. */
    public function used(HookToken $token): void
    {
        $last = $token->last_used_at;
        if ($last !== null && $last->gt(now()->subMinute())) {
            return;
        }

        $now = now();
        HookToken::query()->whereKey($token->getKey())->update(['last_used_at' => $now]);
        $token->last_used_at = $now;
        $token->syncOriginalAttribute('last_used_at');
    }

    /** @return Collection<int, HookToken> the flow's tokens, by id */
    public function of(Flow $flow): Collection
    {
        return HookToken::query()->where('flow_id', $flow->getKey())->orderBy('id')->get();
    }
}
