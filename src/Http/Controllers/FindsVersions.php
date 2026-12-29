<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\NotFound;
use NeuroMomentum\Plexus\Http\AddressId;
use NeuroMomentum\Plexus\Models\Version;

/** What the controllers that name a version by its id, or refuse in one sentence, have in common. */
trait FindsVersions
{
    private function find(string $id, bool $with = true): ?Version
    {
        if (! AddressId::reads($id)) {
            return null;
        }

        return ($with ? Version::query()->with('flow') : Version::query())->find((int) $id);
    }

    /** The version a write with a JSON body is for, or what it is refused with: the body's type first, then a 404. */
    private function versionToWrite(Request $request, string $id): Version|JsonResponse
    {
        return JsonBody::unlessJson($request) ?? $this->find($id, with: false) ?? NotFound::answer();
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }
}
