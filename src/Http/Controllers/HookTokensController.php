<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\NotFound;
use NeuroMomentum\Plexus\Dashboard\Resources\TokenResource;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Http\AddressId;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\HookToken;

/**
 * The tokens of a flow's webhook, made and deleted by the dashboard as the console makes and deletes them, through
 * {@see Tokens} alone. The token is in clear in the answer of `store()` and in nothing else: the method never names it
 * but to hand it to the response. Neither route looks at whether hooks are on.
 */
class HookTokensController
{
    use AnswersMadeTokens;

    /** Makes a token and answers its row and the token, once, with an answer no cache may keep. */
    public function store(Request $request, string $slug, Tokens $tokens): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return NotFound::answer();
        }
        if (($notJson = JsonBody::unlessJson($request)) !== null) {
            return $notJson;
        }

        $name = $this->tokenName($this->tokenBody($request));

        return $this->answerOfMaking(
            fn () => $tokens->make($flow, $name, Actor::of($request)),
            TokenResource::row(...),
        );
    }

    /** Deletes the flow's token of this id, by its stored name; another flow's token is not found, and is kept. */
    public function destroy(Request $request, string $slug, string $id, Tokens $tokens): JsonResponse
    {
        if (($notJson = JsonBody::unlessJson($request, orEmpty: true)) !== null) {
            return $notJson;
        }
        if (! AddressId::strict($id)) {
            return NotFound::answer();
        }
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return NotFound::answer();
        }

        $row = HookToken::query()->where('flow_id', $flow->getKey())->whereKey((int) $id)->first();
        if ($row === null || ! $tokens->revoke($flow, (string) $row->name)) {
            return NotFound::answer();
        }

        return response()->json(['deleted' => true]);
    }
}
