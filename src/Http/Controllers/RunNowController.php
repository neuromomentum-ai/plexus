<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Http\IdempotencyKey;
use NeuroMomentum\Plexus\Models\Flow;

/**
 * "Run now": the flow's active version run once, on the queue, with the input in the body. The body's bounds are the
 * hook's own words and its default size, fixed: a run's input from a person's typing is no larger than a service's.
 */
class RunNowController
{
    private const MAX_BYTES = 65536;

    public function __invoke(Request $request, string $slug, RunNow $runNow): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $body = JsonBody::object($request, self::MAX_BYTES);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        // The input is an object too: read to objects, `{}` is one and `[]` is not, and an object whose keys read as a
        // list is one still.
        $objects = json_decode($request->getContent(), false, JsonBody::DEPTH);
        if (! $objects instanceof \stdClass || ! ($objects->input ?? null) instanceof \stdClass) {
            return response()->json([
                'message' => 'input must be a JSON object.',
                'problems' => ['input' => ['input must be a JSON object.']],
            ], 422);
        }

        // Under what name: a press sent with a key is asked for once. None sent is asked for without one.
        $key = IdempotencyKey::of($request);
        if ($key === false) {
            return response()->json(['message' => IdempotencyKey::MESSAGE], 422);
        }

        [$status, $answer] = $runNow->ask($flow, $request, $body['input'], $key);

        return response()->json($answer, $status);
    }
}
