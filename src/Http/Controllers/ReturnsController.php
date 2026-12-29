<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use NeuroMomentum\Plexus\Dashboard\NotFound;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\Returns;
use NeuroMomentum\Plexus\Models\Flow;

/** What a flow returns, as its newest version says: names and types, and no value of any run. */
class ReturnsController
{
    public function __invoke(string $slug, Returns $returns): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return NotFound::answer();
        }

        return response()->json($returns->read($flow, InputFields::newest($flow)));
    }
}
