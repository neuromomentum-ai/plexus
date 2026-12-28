<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Exceptions\CannotBeDrafted;
use NeuroMomentum\Plexus\Exceptions\SourceUnreadable;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Version;

/** What the endpoints that draft a stored version again have in common: finding it, and answering as a canvas save does. */
trait DraftsStoredVersions
{
    use FindsVersions;

    /**
     * 201 with the version $drafts makes, 200 with the one the flow already holds and the note $held gives of it, 409
     * with the sentence $refuses gives when none can be made. The body must be JSON and is not read.
     *
     * @param  \Closure(Version): Version  $drafts
     * @param  \Closure(InvalidGraph|CannotBeDrafted|SourceUnreadable, Version): string  $refuses
     * @param  \Closure(Version, Version): string  $held  the version answered, and the one asked for
     */
    private function draftOf(Request $request, string $id, \Closure $drafts, \Closure $refuses, \Closure $held): JsonResponse
    {
        if (! $request->isJson()) {
            return JsonBody::notJson();
        }

        $version = $this->find($id, with: false);
        if ($version === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        try {
            $draft = $drafts($version);
        } catch (InvalidGraph|CannotBeDrafted|SourceUnreadable $refused) {
            return response()->json(['message' => $refuses($refused, $version)], 409);
        } catch (UniqueConstraintViolationException) {
            // Another save took the number (or the content) between this one's reading and its insert; the
            // transaction is rolled back, and pressing again finds what the other made.
            return response()->json(['message' => 'Another version was saved at the same moment: press again.'], 409);
        }

        $created = $draft->wasRecentlyCreated;
        $answer = [
            'version' => ['id' => $draft->getKey(), 'number' => $draft->number, 'hash' => $draft->hash, 'state' => $draft->state],
            'created' => $created,
        ];
        if (! $created) {
            $answer['notes'] = [$held($draft, $version)];
        }

        return response()->json($answer, $created ? 201 : 200);
    }
}
