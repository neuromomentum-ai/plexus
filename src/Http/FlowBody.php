<?php

namespace NeuroMomentum\Plexus\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\NotFound;
use NeuroMomentum\Plexus\Models\Flow;

/** The flow a write is for and the body it sends, or the answer that refuses one of them. */
final class FlowBody
{
    /**
     * A flow that is not there is a 404 whatever the body is.
     *
     * @return array{flow: Flow, body: array<array-key, mixed>}|JsonResponse
     */
    public static function read(Request $request, string $slug, int $maxBytes = JsonBody::MAX_BYTES): array|JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return NotFound::answer();
        }

        $body = JsonBody::object($request, $maxBytes);

        return $body instanceof JsonResponse ? $body : ['flow' => $flow, 'body' => $body];
    }
}
