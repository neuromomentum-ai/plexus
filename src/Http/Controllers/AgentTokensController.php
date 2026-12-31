<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\NewFlow;
use NeuroMomentum\Plexus\Dashboard\NotFound;
use NeuroMomentum\Plexus\Dashboard\Resources\AgentsResource;
use NeuroMomentum\Plexus\Exceptions\HookTokenRefused;
use NeuroMomentum\Plexus\Http\AddressId;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Offers\Offer;
use NeuroMomentum\Plexus\Offers\Tokens;
use NeuroMomentum\Plexus\Support\BearerToken;

/**
 * The tokens of outside agents, made and deleted by the dashboard through {@see Tokens} alone. The token is in clear in
 * the answer of `store()` and in nothing else. Where the tables are not migrated both routes find nothing.
 */
class AgentTokensController
{
    use AnswersMadeTokens;

    private const NO_FLOW = 'Choose at least one flow.';

    public function store(Request $request, Tokens $tokens): JsonResponse
    {
        if (($refused = JsonBody::refused($request)) !== null) {
            return $refused;
        }
        if (! Tokens::migrated()) {
            return NotFound::answer();
        }

        $body = $this->tokenBody($request);
        $name = $this->tokenName($body);
        $offered = Offer::flows();
        // Only `flows: null` is every flow: a body that names none chooses none.
        [$ids, $faults] = self::chosen(array_key_exists('flows', $body) ? $body['flows'] : [], $offered);

        $problems = [];
        try {
            BearerToken::checkName($name);
        } catch (HookTokenRefused $refusal) {
            $problems['name'] = [$refusal->getMessage()];
        }
        if ($faults !== []) {
            $problems['flows'] = $faults;
        }
        if ($problems !== []) {
            return $this->refusedToken($problems);
        }

        return $this->answerOfMaking(
            fn () => $tokens->make($name, $ids, Actor::of($request)),
            fn (AgentToken $row) => AgentsResource::row($row, $offered),
        );
    }

    public function destroy(Request $request, string $id, Tokens $tokens): JsonResponse
    {
        if (($notJson = JsonBody::unlessJson($request, orEmpty: true)) !== null) {
            return $notJson;
        }
        if (! AddressId::strict($id) || ! Tokens::migrated() || ! $tokens->delete((int) $id)) {
            return NotFound::answer();
        }

        return response()->json(['deleted' => true]);
    }

    /**
     * @param  Collection<int, Flow>  $offered  as Offer::flows() gives them
     * @return array{0: ?list<int>, 1: list<string>} the flows' ids, null for every
     *                                               flow, and what is wrong with the list
     */
    private static function chosen(mixed $slugs, Collection $offered): array
    {
        if ($slugs === null) {
            return [null, []];
        }
        $bySlug = $offered->keyBy('slug');
        // What is no slug is not said back: a text is echoed only once it is one, or an offered flow's.
        $sound = fn (mixed $slug) => NewFlow::isSlug($slug) || (is_string($slug) && $bySlug->has($slug));
        if (! is_array($slugs) || ! array_is_list($slugs) || array_filter($slugs, $sound) === []) {
            return [[], [self::NO_FLOW]];
        }

        $ids = [];
        $faults = [];
        foreach ($slugs as $slug) {
            $flow = $sound($slug) ? $bySlug->get($slug) : null;
            if ($flow !== null) {
                $ids[] = (int) $flow->getKey();
            } else {
                $faults[] = $sound($slug) ? "{$slug} is not a flow that is offered." : self::NO_FLOW;
            }
        }

        return [$ids, array_values(array_unique($faults))];
    }
}
