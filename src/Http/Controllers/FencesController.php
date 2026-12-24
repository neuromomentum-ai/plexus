<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Models\Flow;

/** The fences of a flow: the save of all their keys at once, from the stamp the page read. */
class FencesController
{
    private const STAMP = 'stamp must be the stamp the page read';

    /**
     * Saves the fences from the stamp the page read; the times are not this write's. The fences go to the check
     * as sent: a body without `fences` hands it null, and a fence key that `fences` leaves out is removed from the
     * stored settings, except `chain_budget`, which only a null takes away. `plexus.credits` credits the change.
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
