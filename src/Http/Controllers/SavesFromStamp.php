<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\PageStamp;
use NeuroMomentum\Plexus\Http\FlowBody;
use NeuroMomentum\Plexus\Models\Flow;

/** The save of one value of a flow's settings from the stamp the page read. */
trait SavesFromStamp
{
    /**
     * Answers a 404 of the flow, the body's refusal, a bad stamp beside the value's faults, or the save of `$key` as sent.
     *
     * @param  \Closure(mixed): array<string, mixed>  $problems
     * @param  \Closure(Flow, mixed, string): array{0: int, 1: array<string, mixed>}  $save
     */
    private function savedFromStamp(Request $request, string $slug, string $key, string $unsound, \Closure $problems, \Closure $save): JsonResponse
    {
        $read = FlowBody::read($request, $slug);
        if ($read instanceof JsonResponse) {
            return $read;
        }
        ['flow' => $flow, 'body' => $body] = $read;

        $value = $body[$key] ?? null;
        $stamp = $body['stamp'] ?? null;
        if (! PageStamp::reads($stamp)) {
            // Nothing is asked of the row.
            return response()->json([
                'message' => $unsound,
                'problems' => (object) ($problems($value) + ['stamp' => [PageStamp::REFUSED]]),
            ], 422);
        }

        [$status, $answer] = $save($flow, $value, $stamp);

        return response()->json($answer, $status);
    }
}
