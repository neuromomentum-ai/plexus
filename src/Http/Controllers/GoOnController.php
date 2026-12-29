<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\NotFound;
use NeuroMomentum\Plexus\Dashboard\Resources\RunResource;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Http\AddressId;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\CannotGoOn;
use NeuroMomentum\Plexus\Runs\RunFailure;

/**
 * "Go on": sends a run that failed, or was stopped, on. Which ability it takes depends on the run, so it is asked here
 * and not in front of the route. Every refusal but the 404 carries a `reason`.
 */
class GoOnController
{
    private const FORBIDDEN = 'You are not allowed to let this run go on.';

    public function __invoke(Request $request, string $id, HaltedRuns $halted, Registry $registry, RunResource $resource): JsonResponse
    {
        // One who has neither ability is refused before the run is looked for, as on the other routes that write.
        if (! Abilities::allows($request, 'runPlexus') && ! Abilities::allows($request, 'approvePlexus')) {
            return $this->refused(403, self::FORBIDDEN, 'ability');
        }

        $run = Halt::migrated() && AddressId::reads($id) ? Run::query()->useWritePdo()->find((int) $id) : null;
        if ($run === null) {
            return NotFound::answer();
        }

        // A run no longer failed is read by its last ending, so a second press is answered as the first was allowed.
        $stopped = ($run->failure ?? Halt::latestOf($run)?->failure) === RunFailure::STOPPED;
        if (! Abilities::allows($request, Abilities::toGoOn($stopped))) {
            return $this->refused(403, self::FORBIDDEN, 'ability');
        }

        // Asked first and not caught: a closure that throws is let out, as on a press of "Run now".
        $why = $registry->whyUnableToQueue();
        if ($why !== null) {
            return $this->refused(503, $why, RunNow::HOST);
        }
        $by = RunNow::caller(Actor::of($request));

        try {
            $sent = $halted->goOn($run, $by);
        } catch (CannotGoOn $cannot) {
            return $this->refused($cannot->reason === CannotGoOn::QUEUE ? 503 : 409, $cannot->getMessage(), $cannot->reason);
        } catch (\Throwable $thrown) {
            // The queue's own words may name a host, so the answer says less.
            report($thrown);

            return $this->refused(500, RunNow::NOT_ASKED, 'fault');
        }

        if ($sent instanceof Refusal) {
            $refused = Refusal::answer($sent->reason, $sent->text);

            return $this->refused($refused['status'], $refused['message'], $refused['reason']);
        }

        return response()->json($resource->answered($sent, $request));
    }

    private function refused(int $status, string $message, string $reason): JsonResponse
    {
        return response()->json(['message' => $message, 'reason' => $reason], $status);
    }
}
