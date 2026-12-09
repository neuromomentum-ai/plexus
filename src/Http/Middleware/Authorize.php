<?php

namespace NeuroMomentum\Plexus\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards a dashboard route with one of its abilities, as {@see Abilities} decides it.
 */
class Authorize
{
    public function handle(Request $request, Closure $next, string $ability): Response
    {
        abort_unless(Abilities::allows($request, $ability), 403);

        return $next($request);
    }
}
