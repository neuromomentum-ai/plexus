<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Finite;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Hooks\Config;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Http\IdempotencyKey;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;

/**
 * The webhook's one address: a caller holding a token of the flow asks for a queued run of it. The answers come in the
 * design's order, every one a fixed sentence that holds no word the caller sent, and anything thrown on the way is
 * reported and answered as one 500, so that a host's debug page never renders the request's `Authorization` header.
 */
class HookController
{
    /** json_decode()'s depth: the top object is a level, and 33 reads 32 of them. */
    private const DEPTH = 33;

    public function __invoke(Request $request, string $slug): JsonResponse
    {
        try {
            // Who. The header is read as it is, not by bearerToken(), which takes whatever follows the last `Bearer `
            // anywhere in it. Nothing of the body, of Content-Length or of Content-Type is read before the caller is
            // known, and the slug is in no statement before it.
            $header = $request->headers->get('Authorization');
            if (! is_string($header) || preg_match('/\A(?i:Bearer) +(plx_[0-9A-Za-z]{40})\z/', $header, $found) !== 1) {
                return $this->unauthenticated();
            }

            $tokens = app(Tokens::class);
            $row = $tokens->find($found[1]);
            // The slug as stored is compared here, in PHP, so that a collation that ignores case lets nothing in.
            if ($row === null || ! hash_equals((string) $row->flow_slug, $slug)) {
                return $this->unauthenticated();
            }

            $flow = Flow::query()->find($row->flow_id);
            if ($flow === null) {
                return $this->unauthenticated();
            }

            $tokens->used($row);

            // How long. By the header first, with nothing read; then by reading one byte more than the limit, never the
            // whole. What was read is the body from here on: getContent(), json(), input() and all() are never called.
            $max = Config::maxBytes();
            $length = $request->headers->get('Content-Length');
            if (is_string($length) && preg_match('/\A[0-9]+\z/', $length) === 1) {
                $digits = ltrim($length, '0');
                if (strlen($digits) >= 13 || (int) $digits > $max) {
                    return $this->tooLong($max);
                }
            }
            $content = stream_get_contents($request->getContent(true), $max + 1);
            if (is_string($content) && strlen($content) > $max) {
                return $this->tooLong($max);
            }
            $content = is_string($content) ? $content : '';

            // Of what kind.
            if (! $request->isJson()) {
                return $this->answer(['message' => 'The body must be JSON.'], 415);
            }

            // Of what shape. Decoded once, to arrays; an object is told by the first byte that is no JSON blank being a
            // brace, since as arrays `{}` and `[]` read alike and an object's key may be what no property can be.
            $input = json_decode($content, true, self::DEPTH);
            if (json_last_error() === JSON_ERROR_DEPTH) {
                return $this->answer(['message' => 'The body may nest at most 32 levels deep.'], 422);
            }
            if (! is_array($input) || ! str_starts_with(ltrim($content, " \t\n\r"), '{')) {
                return $this->answer(['message' => 'The body must be a JSON object.'], 422);
            }
            if (! Finite::holds($input)) {
                return $this->answer(['message' => 'A number in the body is not finite.'], 422);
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
                return $this->answer(['message' => 'The flow has no active version.'], 409);
            }
            if ($version->startsAt(app(Registry::class)) !== 'trigger.webhook') {
                return $this->answer(['message' => "The flow's active version does not start at a webhook trigger."], 409);
            }

            // Inside the request.
            if (! Worker::works(RunQueued::class)) {
                return $this->answer(['message' => "Nothing was started: this host's queue would play the run inside the request."], 503);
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

            return $this->answer(['message' => 'The run could not be asked for.'], 500);
        }
    }

    /** A fence's refusal: its message is the flow's own words for the reason, or a fixed sentence; 429 for a limit, else 503. */
    private function refused(Run $run): JsonResponse
    {
        $reason = (string) $run->failure;
        $text = is_array($run->output) ? ($run->output['text'] ?? '') : '';
        $message = is_string($text) && $text !== '' ? $text : match ($reason) {
            'rate' => 'Too many runs of this flow were asked for. Try again later.',
            'budget' => "The flow's budget is spent.",
            'resting' => 'The flow is resting after repeated failures of its provider.',
            'unpriced' => 'The flow cannot be run: a model it calls has no price.',
            default => 'The flow refused the run.',
        };

        return $this->answer(['message' => $message, 'reason' => $reason], $reason === 'rate' ? 429 : 503);
    }

    private function tooLong(int $max): JsonResponse
    {
        return $this->answer(['message' => "The body is larger than {$max} bytes."], 413);
    }

    private function unauthenticated(): JsonResponse
    {
        return $this->answer(['message' => 'Unauthenticated.'], 401, ['WWW-Authenticate' => 'Bearer']);
    }

    private function answer(array|\stdClass $body, int $status = 200, array $headers = []): JsonResponse
    {
        return response()->json($body, $status, $headers + ['Cache-Control' => 'no-store']);
    }
}
