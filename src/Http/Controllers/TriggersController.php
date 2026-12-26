<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggersResource;

/** The triggers of every flow that starts at a record, an event, the end of a flow's run or a mail, in one read. */
class TriggersController
{
    public function index(Request $request, TriggersResource $resource): JsonResponse
    {
        return response()->json($resource->of($request));
    }
}
