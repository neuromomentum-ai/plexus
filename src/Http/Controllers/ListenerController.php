<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\Resources\ListenerResource;
use NeuroMomentum\Plexus\Dashboard\TriggerModeWriting;
use NeuroMomentum\Plexus\Http\AddressId;
use NeuroMomentum\Plexus\Models\Flow;

/**
 * The trigger of a flow that starts at a record, an event, the end of a flow's run or a mail: the firings it recorded,
 * and the save of its mode.
 */
class ListenerController
{
    /** Twenty of the kept firings, the newest first: those older than the id `before`, or the newest with none. */
    public function firings(Request $request, string $slug, ListenerResource $resource): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return $this->missing();
        }

        $before = $request->query('before');
        if ($before !== null && $before !== '' && (! is_string($before) || ! AddressId::strict($before))) {
            return response()->json(['message' => 'before must be the id of a kept firing.'], 422);
        }

        return response()->json($resource->firings($flow, $before === null || $before === '' ? null : (int) $before));
    }

    /** Sets the mode from the stamp the page read. The `plexus.credits` middleware, not this method, credits it. */
    public function save(Request $request, string $slug, TriggerModeWriting $writing): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return $this->missing();
        }

        $body = JsonBody::object($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        [$status, $answer] = $writing->save($flow, $body['mode'] ?? null, $body['stamp'] ?? null);

        return response()->json($answer, $status);
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
