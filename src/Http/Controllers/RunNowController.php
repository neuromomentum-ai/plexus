<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Http\FlowBody;
use NeuroMomentum\Plexus\Http\IdempotencyKey;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;

/**
 * "Run now": one version run once on the queue, the flow's active one unless the body names another. The bounds are the
 * hook's own words and its default size, fixed: a run's input from a person's typing is no larger than a service's.
 */
class RunNowController
{
    /** What the integer column of a version's number holds at most. */
    private const int LARGEST = 2_147_483_647;

    private const string NO_VERSION = 'version must be the number of a version of this flow.';

    public function __invoke(Request $request, string $slug, RunNow $runNow): JsonResponse
    {
        $read = FlowBody::read($request, $slug, JsonBody::RUN_BYTES);
        if ($read instanceof JsonResponse) {
            return $read;
        }
        ['flow' => $flow, 'body' => $body] = $read;

        // The input is an object too: read to objects, `{}` is one and `[]` is not, and an object whose keys read as a
        // list is one still.
        $objects = json_decode($request->getContent(), false, JsonBody::DEPTH);
        if (! $objects instanceof \stdClass || ! ($objects->input ?? null) instanceof \stdClass) {
            return self::refused('input', 'input must be a JSON object.');
        }

        // Under what name: a press sent with a key is asked for once. None sent is asked for without one.
        $key = IdempotencyKey::of($request);
        if ($key === false) {
            return response()->json(['message' => IdempotencyKey::MESSAGE], 422);
        }

        $version = self::version($flow, $body);
        if ($version === false) {
            return self::refused('version', self::NO_VERSION);
        }

        [$status, $answer] = $runNow->ask($flow, $request, $body['input'], $key, $version);

        return response()->json($answer, $status);
    }

    /** A body's key that holds no value of its kind, answered beside the key. */
    private static function refused(string $key, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'problems' => [$key => [$message]]], 422);
    }

    /**
     * The version the body names by its number, null where it names none, false where what it names is not one.
     *
     * @param  array<array-key, mixed>  $body
     */
    private static function version(Flow $flow, array $body): Version|false|null
    {
        if (! array_key_exists('version', $body)) {
            return null;
        }

        $number = $body['version'];

        return is_int($number) && $number >= 1 && $number <= self::LARGEST ? $flow->versions()->where('number', $number)->first() ?? false : false;
    }
}
