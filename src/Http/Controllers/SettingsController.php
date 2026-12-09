<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\Resources\SettingsResource;
use NeuroMomentum\Plexus\Dashboard\SettingsWriting;
use NeuroMomentum\Plexus\Support\Options;

/**
 * The Settings page: what the application runs with, read by everyone who may view, and its saves, each from the stamp
 * the page read. The saves are behind configurePlexus on their routes, and the dashboard credits them (the
 * `plexus.credits` middleware).
 */
class SettingsController
{
    public function show(Request $request, SettingsResource $resource): JsonResponse
    {
        return response()->json($resource->show($request));
    }

    /** The changes of the settings, fifty to a page, newest first; every reader may read them. */
    public function changes(Request $request, SettingsResource $resource): JsonResponse
    {
        $given = $request->query('page');
        $page = 1;
        if ($given !== null && $given !== '') {
            $digits = is_string($given) ? ltrim($given, '0') : '';
            if (! is_string($given) || ! ctype_digit($given) || $digits === '') {
                return response()->json(['message' => 'page must be a whole number of 1 or more.'], 422);
            }
            // Past any page that could hold a row, yet an offset that stays an integer.
            $page = strlen($digits) > 9 ? 999999999 : (int) $digits;
        }

        return response()->json($resource->changes($page));
    }

    /**
     * Saves the values sent: a value is stored, null removes the one set here ("Back to config"), a key left out is left
     * as it is. Nothing is asked of the rows while the body has a fault.
     */
    public function saveValues(Request $request, SettingsWriting $writing): JsonResponse
    {
        $body = $this->body($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $values = $body['values'] ?? null;
        $problems = SettingsWriting::valueProblems($values) + self::stampProblems($body);
        // The body holds the stamp and the values, and nothing else, as the models' writes refuse what they do not take.
        foreach (array_diff(array_keys($body), ['stamp', 'values']) as $key) {
            $problems[(string) $key] = ["{$key} is not a known key."];
        }
        if ($problems !== []) {
            return response()->json(['message' => SettingsWriting::UNSOUND, 'problems' => (object) $problems], 422);
        }

        [$status, $answer] = $writing->saveValues($values, $body['stamp']);

        return response()->json($answer, $status);
    }

    /** Adds a model to the catalog, with its provider and prices, made the default or not. */
    public function addModel(Request $request, SettingsWriting $writing): JsonResponse
    {
        $body = $this->body($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $problems = SettingsWriting::modelProblems($body, adding: true) + self::stampProblems($body);
        if ($problems !== []) {
            return response()->json(['message' => SettingsWriting::MODEL_UNSOUND, 'problems' => (object) $problems], 422);
        }

        [$status, $answer] = $writing->addModel($body, $body['stamp']);

        return response()->json($answer, $status);
    }

    /** Changes a model's provider or prices, turns it off or on, makes it the default, or with `back` removes what is set here. */
    public function changeModel(Request $request, string $model, SettingsWriting $writing): JsonResponse
    {
        $body = $this->body($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $problems = SettingsWriting::modelProblems($body, adding: false) + self::stampProblems($body);
        if ($problems !== []) {
            return response()->json(['message' => SettingsWriting::MODEL_UNSOUND, 'problems' => (object) $problems], 422);
        }

        [$status, $answer] = $writing->changeModel($model, $body, $body['stamp']);

        return response()->json($answer, $status);
    }

    /** Removes a model added here, unless something names it. */
    public function removeModel(Request $request, string $model, SettingsWriting $writing): JsonResponse
    {
        $body = $this->body($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $problems = self::stampProblems($body);
        foreach (array_diff(array_keys($body), ['stamp']) as $key) {
            $problems[(string) $key] = ["{$key} is not a known key."];
        }
        if ($problems !== []) {
            return response()->json(['message' => SettingsWriting::MODEL_UNSOUND, 'problems' => (object) $problems], 422);
        }

        [$status, $answer] = $writing->removeModel($model, $body['stamp']);

        return response()->json($answer, $status);
    }

    /**
     * The body as an object, or the answer that refuses it: JsonBody's refusals, and 503 while the settings' tables are
     * missing.
     *
     * @return array<array-key, mixed>|JsonResponse
     */
    private function body(Request $request): array|JsonResponse
    {
        $body = JsonBody::object($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        // Asked afresh, not of the values the request already holds.
        if (! (new Options)->migrated()) {
            return response()->json(['message' => SettingsWriting::UNMIGRATED], 503);
        }

        return $body;
    }

    /** @return array<string, list<string>> the stamp's fault, under `stamp`, when it is no stamp */
    private static function stampProblems(array $body): array
    {
        $stamp = $body['stamp'] ?? null;

        return is_string($stamp) && preg_match('/\A[0-9a-f]{64}\z/', $stamp) === 1 ? [] : ['stamp' => [SettingsWriting::STAMP]];
    }
}
