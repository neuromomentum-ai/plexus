<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\OfferWriting;
use NeuroMomentum\Plexus\Models\Flow;

/** A flow's offer to outside agents, made, changed and ended by the dashboard. */
class OfferController
{
    use SavesFromStamp;

    public function save(Request $request, string $slug, OfferWriting $writing): JsonResponse
    {
        return $this->savedFromStamp(
            $request,
            $slug,
            'tool',
            OfferWriting::UNSAVED,
            OfferWriting::problems(...),
            // Only `tool: null` ends an offer: a body that names no tool is one with neither a name nor a text.
            fn (Flow $flow, mixed $tool, string $stamp) => $writing->save(
                $flow,
                $request->json()->has('tool') ? $tool : [],
                $stamp,
                Actor::of($request),
            ),
        );
    }
}
