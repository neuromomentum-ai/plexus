<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use NeuroMomentum\Plexus\Models\Version;

/** What the controllers that name a version by its id, or refuse in one sentence, have in common. */
trait FindsVersions
{
    private function find(string $id, bool $with = true): ?Version
    {
        if (! ctype_digit($id) || strlen($id) > 18) {
            return null;
        }

        return ($with ? Version::query()->with('flow') : Version::query())->find((int) $id);
    }

    private function refuse(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }
}
