<?php

namespace NeuroMomentum\Plexus\Http;

use Illuminate\Http\Request;

/**
 * The `Idempotency-Key` header as the hook's address and "Run now" read it: none sent is no key; one sent once, of 1 to
 * 128 visible ASCII characters with no space, is the key; anything else is not one. No blank: MariaDB ignores one at a
 * key's end.
 */
final class IdempotencyKey
{
    public const MESSAGE = 'Idempotency-Key must be 1 to 128 visible ASCII characters with no space, sent once.';

    /** The key as sent, null when none was sent, false when what was sent is not a key. */
    public static function of(Request $request): string|false|null
    {
        $named = $request->headers->all('idempotency-key');
        if ($named === []) {
            return null;
        }
        if (count($named) !== 1 || ! is_string($named[0]) || preg_match('/\A[\x21-\x7E]{1,128}\z/', $named[0]) !== 1) {
            return false;
        }

        return $named[0];
    }
}
