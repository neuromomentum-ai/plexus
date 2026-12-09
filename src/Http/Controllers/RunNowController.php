<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Finite;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Http\IdempotencyKey;
use NeuroMomentum\Plexus\Models\Flow;

/**
 * "Run now": the flow's active version run once, on the queue, with the input in the body. The body's bounds are the
 * hook's own words and its default size, fixed: a run's input from a person's typing is no larger than a service's.
 */
class RunNowController
{
    /** json_decode()'s depth: the top object is a level, and 33 reads 32 of them. */
    private const DEPTH = 33;

    private const MAX_BYTES = 65536;

    public function __invoke(Request $request, string $slug, RunNow $runNow): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        if (! $request->isJson()) {
            return response()->json(['message' => 'The body must be JSON.'], 415);
        }

        $content = $request->getContent();
        if (strlen($content) > self::MAX_BYTES) {
            return response()->json(['message' => 'The body is larger than '.self::MAX_BYTES.' bytes.'], 413);
        }

        // Decoded once to arrays; an object is told by the first byte that is no JSON blank being a brace, since as
        // arrays `{}` and `[]` read alike.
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

        // The input is an object too: read to objects, `{}` is one and `[]` is not, and an object whose keys read as a
        // list is one still.
        $objects = json_decode($content, false, self::DEPTH);
        if (! $objects instanceof \stdClass || ! ($objects->input ?? null) instanceof \stdClass) {
            return response()->json([
                'message' => 'input must be a JSON object.',
                'problems' => ['input' => ['input must be a JSON object.']],
            ], 422);
        }

        // Under what name: a press sent with a key is asked for once. None sent is asked for as it always was.
        $key = IdempotencyKey::of($request);
        if ($key === false) {
            return response()->json(['message' => IdempotencyKey::MESSAGE], 422);
        }

        [$status, $answer] = $runNow->ask($flow, $request, $body['input'], $key);

        return response()->json($answer, $status);
    }
}
