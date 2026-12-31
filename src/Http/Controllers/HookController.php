<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Hooks\Config;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Http\IdempotencyKey;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Nodes\WebhookTrigger;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\BearerToken;

/**
 * The webhook's one address: a caller holding a token of the flow asks for a queued run of it. The answers come in the
 * design's order, every one a fixed sentence that holds no word the caller sent, and anything thrown on the way is
 * reported and answered as one 500, so that a host's debug page never renders the request's `Authorization` header.
 */
class HookController
{
    public function __invoke(Request $request, string $slug): JsonResponse
    {
        try {
            // Who. Nothing of the body, of Content-Length or of Content-Type is read before the caller is known, and
            // the slug is in no statement before it.
            $token = BearerToken::of($request);
            if ($token === null) {
                return BearerToken::unknown();
            }

            $tokens = app(Tokens::class);
            $row = $tokens->find($token);
            // The slug as stored is compared here, in PHP, so that a collation that ignores case lets nothing in.
            if ($row === null || ! hash_equals((string) $row->flow_slug, $slug)) {
                return BearerToken::unknown();
            }

            $flow = Flow::query()->find($row->flow_id);
            if ($flow === null) {
                return BearerToken::unknown();
            }

            $tokens->used($row);

            // What. What was read is the body from here on: getContent(), json(), input() and all() are never called.
            $input = JsonBody::fromOutside($request, Config::maxBytes());
            if ($input instanceof JsonResponse) {
                return $input;
            }

            // Under what name. None sent is no key; one sent once and in bounds is the run's key; anything else is refused,
            // since read as none it would make a second run of a request that named itself. No blank: MariaDB ignores one
            // at a key's end.
            $key = null;
            $named = IdempotencyKey::of($request);
            if ($named === false) {
                return $this->answer(['message' => IdempotencyKey::MESSAGE], 422);
            }
            if ($named !== null) {
                $key = 'hook:'.$row->getKey().':'.$named;

                // A request sent again is told of its run as it stands, before the flow's version or the queue is looked at.
                $held = app(QueuedRuns::class)->holder($flow, $key);
                if ($held !== null) {
                    return $this->answer(['run' => $held->getKey(), 'status' => $held->status], 200);
                }
            }

            // Asleep.
            $version = $flow->activeVersion;
            if ($version === null) {
                return $this->answer(['message' => RunNow::INACTIVE], 409);
            }
            if ($version->startsAt(app(Registry::class)) !== WebhookTrigger::TYPE) {
                return $this->answer(['message' => "The flow's active version does not start at a webhook trigger."], 409);
            }

            // Inside the request.
            if (! Worker::works(RunQueued::class)) {
                return $this->answer(['message' => QueuedRuns::INSIDE], 503);
            }

            // The asking, with the very flow whose active version was just looked at. A run that is not stored is a fence's
            // refusal; one this call made is the 202; any other is a holder that came between the look and the asking.
            $run = app(QueuedRuns::class)->ask($flow, $input, StartedBy::WEBHOOK, Tokens::caller($row->name), null, $key);
            if (! $run->exists) {
                return $this->refused($run);
            }

            return $this->answer(['run' => $run->getKey(), 'status' => $run->status], $run->wasRecentlyCreated ? 202 : 200);
        } catch (InputDoesNotFit $misfit) {
            return $this->answer(['message' => InputDoesNotFit::SENTENCE, 'problems' => $misfit->problems()], 422);
        } catch (\Throwable $thrown) {
            report($thrown);

            return $this->answer(['message' => RunNow::NOT_ASKED], 500);
        }
    }

    /** A fence's refusal of the run that was asked for, which is not stored. */
    private function refused(Run $run): JsonResponse
    {
        $refused = Refusal::answerFor($run);

        return $this->answer(['message' => $refused['message'], 'reason' => $refused['reason']], $refused['status']);
    }

    private function answer(array|\stdClass $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
