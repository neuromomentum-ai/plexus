<?php

namespace NeuroMomentum\Plexus\Dashboard;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The one rule for a dashboard ability. The host defines the gate; once it has, the gate decides for the request's
 * user, guest included, in every environment. Until it has, the ability is open only in `local`, so a site that
 * never set it up is not left open by accident.
 */
final class Abilities
{
    public static function allows(Request $request, string $ability): bool
    {
        return Gate::has($ability)
            ? Gate::forUser($request->user())->allows($ability)
            : app()->environment('local');
    }

    /** The ability that lets a run go on: a stopped one waits for an answer again, so it takes the ability to give one. */
    public static function toGoOn(bool $stopped): string
    {
        return $stopped ? 'approvePlexus' : 'runPlexus';
    }
}
