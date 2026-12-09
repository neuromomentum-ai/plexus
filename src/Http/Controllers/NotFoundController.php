<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;

/** The answer to an API address the dashboard does not have; a class, so the routes can be cached. */
class NotFoundController
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
