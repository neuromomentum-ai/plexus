<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use NeuroMomentum\Plexus\Dashboard\NotFound;
use NeuroMomentum\Plexus\Dashboard\Resources\RunCaseResource;
use NeuroMomentum\Plexus\Http\AddressId;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;

/** What a case takes from a run of a flow. */
class RunCaseController
{
    public function __invoke(string $slug, string $id, RunCaseResource $runs): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        $run = $flow !== null && AddressId::reads($id)
            ? Run::query()->with('version')->where('flow_id', $flow->getKey())->find((int) $id)
            : null;

        return $run === null ? NotFound::answer() : response()->json($runs->of($run));
    }
}
