<?php

namespace NeuroMomentum\Plexus\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks a flow's settings change that a dashboard write makes as the dashboard's, with the name the host's resolver or
 * the user gives. The actor is read as the library's reads read it ({@see Actor::shown()}): a resolver that throws is
 * reported and credits nobody, and a save that never asked who acts is not refused for it.
 */
class CreditsSettings
{
    public function handle(Request $request, Closure $next): Response
    {
        return SettingsAuthor::as('dashboard', Actor::shown($request), fn () => $next($request));
    }
}
