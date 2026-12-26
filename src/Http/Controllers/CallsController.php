<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Exceptions\CannotBeDrafted;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Version;

/** A version drafted again with the versions of other flows that its nodes would call now. */
class CallsController
{
    use DraftsStoredVersions;

    /** Drafts the version through {@see Version::draftAgain()}: refused with the problems of its graph in one message. */
    public function store(Request $request, string $id): JsonResponse
    {
        return $this->draftOf(
            $request,
            $id,
            fn (Version $version) => $version->draftAgain(Actor::of($request)),
            fn (InvalidGraph|CannotBeDrafted $refused) => implode('; ', $refused->problems()),
            fn (Version $draft) => "Version {$draft->number} already calls the versions active now: no version was made.",
        );
    }
}
