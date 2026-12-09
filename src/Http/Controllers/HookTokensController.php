<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\Resources\EvaluationResource;
use NeuroMomentum\Plexus\Exceptions\HookTokenRefused;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\HookToken;

/**
 * The tokens of a flow's webhook, made and deleted by the dashboard as the console makes and deletes them, through
 * {@see Tokens} alone. The token is in clear in the answer of `store()` and in nothing else: the method never names it
 * but to hand it to the response. Neither route looks at whether hooks are on.
 */
class HookTokensController
{
    private const DEPTH = 33;

    /** Makes a token and answers its row and the token, once, with an answer no cache may keep. */
    public function store(Request $request, string $slug, Tokens $tokens): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return $this->missing();
        }
        if (! $request->isJson()) {
            return response()->json(['message' => 'The body must be JSON.'], 415);
        }

        // A body that is no object is one of no fields: its name is then the empty one, which the rule refuses.
        $body = json_decode($request->getContent(), true, self::DEPTH);
        $name = is_array($body) && is_string($body['name'] ?? null) ? $body['name'] : '';

        try {
            [$row, $token] = $tokens->make($flow, $name, Actor::of($request));
        } catch (HookTokenRefused $refusal) {
            return response()->json([
                'message' => $refusal->getMessage(),
                'problems' => ['name' => [$refusal->getMessage()]],
            ], 422);
        }

        return response()->json([
            'made' => [
                'id' => $row->getKey(), 'name' => $row->name, 'last_four' => $row->last_four, 'author' => $row->author,
                'created_at' => EvaluationResource::date($row->created_at),
                'last_used_at' => EvaluationResource::date($row->last_used_at),
            ],
            'token' => $token,
        ], 201, ['Cache-Control' => 'no-store']);
    }

    /** Deletes the flow's token of this id, by its stored name; another flow's token is not found, and is kept. */
    public function destroy(Request $request, string $slug, string $id, Tokens $tokens): JsonResponse
    {
        if ($request->getContent() !== '' && ! $request->isJson()) {
            return response()->json(['message' => 'The body must be JSON.'], 415);
        }
        if (preg_match('/\A[1-9]\d{0,17}\z/', $id) !== 1) {
            return $this->missing();
        }
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return $this->missing();
        }

        $row = HookToken::query()->where('flow_id', $flow->getKey())->whereKey((int) $id)->first();
        if ($row === null || ! $tokens->revoke($flow, (string) $row->name)) {
            return $this->missing();
        }

        return response()->json(['deleted' => true]);
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
