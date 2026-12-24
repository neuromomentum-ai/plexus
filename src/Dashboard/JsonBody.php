<?php

namespace NeuroMomentum\Plexus\Dashboard;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The guards of a write's body, alike for a flow's times, its fences, its cases and its trigger's mode, the settings'
 * page and a wait's answer: not sent as JSON (415), over the bound (413), nested deeper than 32 levels, not a JSON
 * object, or holding a number that is not finite (each a 422).
 */
final class JsonBody
{
    /** json_decode()'s depth: the top object is a level, and 33 reads 32 of them. */
    public const DEPTH = 33;

    /** Fifty times with inputs, or a flow's fences: a fixed bound, of a save and of the check of a typed time. */
    public const MAX_BYTES = 262144;

    /** The answer to a body not sent as JSON or over the bound; null for one that may be read. */
    public static function refused(Request $request): ?JsonResponse
    {
        if (! $request->isJson()) {
            return response()->json(['message' => 'The body must be JSON.'], 415);
        }

        return strlen($request->getContent()) > self::MAX_BYTES
            ? response()->json(['message' => 'The body is larger than '.self::MAX_BYTES.' bytes.'], 413)
            : null;
    }

    /**
     * The body decoded once to arrays, or the answer that refuses it. An object is told by the first byte that is no
     * JSON blank being a brace.
     *
     * @return array<array-key, mixed>|JsonResponse
     */
    public static function object(Request $request): array|JsonResponse
    {
        if (($refused = self::refused($request)) !== null) {
            return $refused;
        }

        $content = $request->getContent();
        $body = json_decode($content, true, self::DEPTH);
        if (json_last_error() === JSON_ERROR_DEPTH) {
            return response()->json(['message' => 'The body may nest at most 32 levels deep.'], 422);
        }
        if (! is_array($body) || ! str_starts_with(ltrim($content, " \t\n\r"), '{')) {
            return response()->json(['message' => 'The body must be a JSON object.'], 422);
        }
        if (! Finite::holds($body)) {
            return response()->json(['message' => 'A number in the body is not finite.'], 422);
        }

        return $body;
    }
}
