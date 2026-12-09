<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Models\Flow;

/** The fences of a flow: the save of the five keys at once, from the stamp the page read. */
class FencesController
{
    private const STAMP = 'stamp must be the stamp the page read';

    /**
     * Saves the five fences from the stamp the page read; the times are not this write's. The fences are handed to the
     * check as they were sent: a body without `fences` hands null, which the check answers "fences must be an object",
     * and a fence key that `fences` leaves out is removed from the stored settings. The dashboard credits the change
     * (the `plexus.credits` middleware), not this method.
     */
    public function save(Request $request, string $slug, FenceWriting $writing): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $body = JsonBody::object($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $fences = $body['fences'] ?? null;
        $stamp = $body['stamp'] ?? null;
        if (! is_string($stamp) || preg_match('/\A[0-9a-f]{64}\z/', $stamp) !== 1) {
            // The fences' own faults beside the stamp's; nothing is asked of the row.
            return response()->json([
                'message' => FenceWriting::UNSOUND,
                'problems' => (object) (FenceWriting::problems($fences) + ['stamp' => [self::STAMP]]),
            ], 422);
        }

        [$status, $answer] = $writing->save($flow, $fences, $stamp);

        return response()->json($answer, $status);
    }
}
