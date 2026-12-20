<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Dashboard\Resources\StartsResource;
use NeuroMomentum\Plexus\Models\Flow;

/** What a flow's trigger caught, from which an input is filled, and the fields of an event it caught. */
class StartsController
{
    public const REFUSED = "Reading what a flow's trigger caught needs a permission you do not have.";

    /** The newest starts with their inputs whole, for one whom runPlexus or casePlexus allows. */
    public function index(Request $request, string $slug, StartsResource $starts): JsonResponse
    {
        if (! Abilities::allows($request, 'runPlexus') && ! Abilities::allows($request, 'casePlexus')) {
            return response()->json(['message' => self::REFUSED], 403);
        }

        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return $this->missing();
        }

        return response()->json(['starts' => $starts->of($flow)]);
    }

    /** The names and types of the fields of the newest start of the event $name the flow kept; no value. */
    public function eventFields(string $slug, string $name, StartsResource $starts): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return $this->missing();
        }

        return response()->json(['fields' => $starts->eventFields($flow, $name)]);
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
