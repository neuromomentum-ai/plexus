<?php

namespace NeuroMomentum\Plexus\Dashboard;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The guards of a request's body, in their order: not sent as JSON (415), over the bound (413), nested deeper than 32
 * levels, not a JSON object, or holding a number that is not finite (each a 422).
 */
final class JsonBody
{
    /** json_decode()'s depth: the top object is a level, and 33 reads 32 of them. */
    public const DEPTH = 33;

    /** Fifty times with inputs, or a flow's fences: a fixed bound, of a save and of the check of a typed time. */
    public const MAX_BYTES = 262144;

    /** The input of one run: the default of a webhook's body, and the fixed bound where no setting names another. */
    public const RUN_BYTES = 65536;

    public const NOT_JSON = 'The body must be JSON.';

    public const NOT_AN_OBJECT = 'The body must be a JSON object.';

    /** The sentence of a body over the bound. */
    public static function tooLong(int $maxBytes): string
    {
        return 'The body is larger than '.$maxBytes.' bytes.';
    }

    /** The answer to a body not sent as JSON. */
    public static function notJson(): JsonResponse
    {
        return response()->json(['message' => self::NOT_JSON], 415);
    }

    /** The answer to a body not sent as JSON; null for one that was and, with `$orEmpty`, for an empty one. */
    public static function unlessJson(Request $request, bool $orEmpty = false): ?JsonResponse
    {
        return $request->isJson() || ($orEmpty && $request->getContent() === '') ? null : self::notJson();
    }

    /** The answer to a body not sent as JSON or over the bound; null for one that may be read. */
    public static function refused(Request $request, int $maxBytes = self::MAX_BYTES): ?JsonResponse
    {
        if (($notJson = self::unlessJson($request)) !== null) {
            return $notJson;
        }

        return strlen($request->getContent()) > $maxBytes
            ? response()->json(['message' => self::tooLong($maxBytes)], 413)
            : null;
    }

    /**
     * The body decoded to arrays, or the answer that refuses it.
     *
     * @return array<array-key, mixed>|JsonResponse
     */
    public static function object(Request $request, int $maxBytes = self::MAX_BYTES): array|JsonResponse
    {
        if (($refused = self::refused($request, $maxBytes)) !== null) {
            return $refused;
        }

        $body = self::read($request->getContent());

        return is_string($body) ? response()->json(['message' => $body], 422) : $body;
    }

    /**
     * The body of a caller from outside, or the answer that refuses it, which no cache keeps: too long by the header,
     * with nothing read, or by one byte read past the bound, never the whole; then its kind and its shape.
     *
     * @return array<array-key, mixed>|JsonResponse
     */
    public static function fromOutside(Request $request, int $maxBytes): array|JsonResponse
    {
        $refused = fn (string $message, int $status) => response()
            ->json(['message' => $message], $status, ['Cache-Control' => 'no-store']);

        $length = $request->headers->get('Content-Length');
        if (is_string($length) && preg_match('/\A[0-9]+\z/', $length) === 1) {
            $digits = ltrim($length, '0');
            if (strlen($digits) >= 13 || (int) $digits > $maxBytes) {
                return $refused(self::tooLong($maxBytes), 413);
            }
        }
        $content = (string) stream_get_contents($request->getContent(true), $maxBytes + 1);
        if (strlen($content) > $maxBytes) {
            return $refused(self::tooLong($maxBytes), 413);
        }
        if (! $request->isJson()) {
            return $refused(self::NOT_JSON, 415);
        }
        $body = self::read($content);

        return is_string($body) ? $refused($body, 422) : $body;
    }

    /**
     * The fields of a body's text, or the sentence that refuses it. Decoded once, to arrays, as which `{}` and `[]` read
     * alike: an object is told by the first byte that is no JSON blank being a brace.
     *
     * @return array<array-key, mixed>|string
     */
    public static function read(string $content): array|string
    {
        $body = json_decode($content, true, self::DEPTH);
        if (json_last_error() === JSON_ERROR_DEPTH) {
            return 'The body may nest at most 32 levels deep.';
        }
        if (! is_array($body) || ! str_starts_with(ltrim($content, " \t\n\r"), '{')) {
            return self::NOT_AN_OBJECT;
        }
        if (! Finite::holds($body)) {
            return 'A number in the body is not finite.';
        }

        return $body;
    }
}
