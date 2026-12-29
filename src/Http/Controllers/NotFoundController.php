<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use NeuroMomentum\Plexus\Dashboard\NotFound;

/** The answer to an API address the dashboard does not have; a class, so the routes can be cached. */
class NotFoundController
{
    public function __invoke(): JsonResponse
    {
        return NotFound::answer();
    }
}
