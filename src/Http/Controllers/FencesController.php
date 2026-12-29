<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;

/** The fences of a flow: the save of all their keys at once, from the stamp the page read. */
class FencesController
{
    use SavesFromStamp;

    /**
     * Saves the fences from the stamp the page read; the times are not this write's. The fences go to the check
     * as sent: a body without `fences` hands it null, and a fence key that `fences` leaves out is removed from the
     * stored settings, except `chain_budget`, which only a null takes away. `plexus.credits` credits the change.
     */
    public function save(Request $request, string $slug, FenceWriting $writing): JsonResponse
    {
        return $this->savedFromStamp($request, $slug, 'fences', FenceWriting::UNSOUND, FenceWriting::problems(...), $writing->save(...));
    }
}
