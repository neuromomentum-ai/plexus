<?php

namespace NeuroMomentum\Plexus\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Exceptions\HookTokenRefused;
use NeuroMomentum\Plexus\Fences\Settings;

/**
 * A `plx_` token, whoever it is for: its shape, its making and storing, the hash it is stored as, the rule of its name,
 * its reading from a request, its row and the write of when it was used. Every parameter that takes one is marked
 * sensitive.
 */
final class BearerToken
{
    public const PREFIX = 'plx_';

    public const LENGTH = 40;

    public const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    public const SHAPE = '/\Aplx_[0-9A-Za-z]{40}\z/';

    public const NAME = Settings::SCHEDULE_NAME;

    /** What unknown() says. */
    public const UNKNOWN = 'Unauthenticated.';

    /** A new token in clear. */
    public static function fresh(): string
    {
        $token = self::PREFIX;
        for ($drawn = 0; $drawn < self::LENGTH; $drawn++) {
            // The system's randomness, and no source a host or a test can set: Str::random() can be given a fixed
            // sequence.
            $token .= self::ALPHABET[random_int(0, 61)];
        }

        return $token;
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The token of the request's `Authorization` header; null where it holds none of a token's shape. The header is
     * read as it is, not by bearerToken(), which takes whatever follows the last `Bearer ` anywhere in it.
     */
    public static function of(Request $request): ?string
    {
        $header = $request->headers->get('Authorization');
        if (! is_string($header) || preg_match('/\A(?i:Bearer) +([^ ]+)\z/', $header, $found) !== 1) {
            return null;
        }

        return preg_match(self::SHAPE, $found[1]) === 1 ? $found[1] : null;
    }

    /** The one answer to a call whose token is missing, misshapen, unknown or deleted. */
    public static function unknown(): JsonResponse
    {
        $headers = ['WWW-Authenticate' => 'Bearer', 'Cache-Control' => 'no-store'];

        return response()->json(['message' => self::UNKNOWN], 401, $headers);
    }

    /** @throws HookTokenRefused */
    public static function checkName(string $name): void
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new HookTokenRefused('unsound', "A token's name must be 1 to 64 letters, digits, - or _.");
        }
    }

    /**
     * Stores a token's row under the name, unless one of the query's rows has it whatever the case of its letters. Null
     * where the name or the hash is taken. Called inside a transaction in which other makers of the name wait.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $held  the rows the name is one among
     * @param  array<string, mixed>  $own  the columns of this kind of token
     * @return TModel|null
     */
    public static function store(
        Builder $held,
        string $name,
        #[\SensitiveParameter] string $token,
        ?string $by,
        array $own = [],
    ): ?Model {
        $lowered = strtolower($name);
        foreach ($held->clone()->pluck('name') as $other) {
            if (strtolower((string) $other) === $lowered) {
                return null;
            }
        }

        $rows = $held->getModel()->newQuery();
        try {
            // In a savepoint: on PostgreSQL a violation aborts the whole transaction, an outer one included.
            return $rows->withSavepointIfNeeded(fn () => $held->getModel()->newQuery()->create($own + [
                'name' => $name, 'token_hash' => self::hash($token), 'last_four' => substr($token, -4),
                'author' => Actor::named($by), 'created_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            // Another maker took the name, or the hash, between the read and the insert. The statement's message is not
            // let out: its bindings hold the hash.
            return null;
        }
    }

    /**
     * The query's row whose column holds the token's hash; null with no statement for a string that is not of a token's
     * shape. The query is given the hash, never the token.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @return TModel|null
     */
    public static function row(Builder $rows, string $column, #[\SensitiveParameter] string $token): ?Model
    {
        if (preg_match(self::SHAPE, $token) !== 1) {
            return null;
        }

        $hash = self::hash($token);
        $row = $rows->where($column, $hash)->first();

        return $row !== null && hash_equals((string) $row->getAttribute('token_hash'), $hash) ? $row : null;
    }

    /** Writes the row's `last_used_at`, when the row in hand holds none or one a minute old or older. */
    public static function used(Model $token): void
    {
        $last = $token->getAttribute('last_used_at');
        if ($last !== null && $last->gt(now()->subMinute())) {
            return;
        }

        $now = now();
        $token->newQuery()->whereKey($token->getKey())->update(['last_used_at' => $now]);
        $token->setAttribute('last_used_at', $now);
        $token->syncOriginalAttribute('last_used_at');
    }
}
