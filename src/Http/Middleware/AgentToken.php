<?php

namespace NeuroMomentum\Plexus\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Models\AgentToken as Token;
use NeuroMomentum\Plexus\Offers\Tokens;
use NeuroMomentum\Plexus\Support\BearerToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Knows the token of a call to the outside agents' address, puts its row on the request and holds the body to a
 * webhook's bounds. A failure on the way is reported and answered as the hooks' address answers one, so no debug page
 * renders the `Authorization` header.
 */
class AgentToken
{
    /** The request's attribute that holds the row. */
    private const KEY = 'plexus.agent-token';

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $token = BearerToken::of($request);
            $tokens = app(Tokens::class);
            $row = $token === null ? null : $tokens->find($token);
            if ($row === null) {
                return BearerToken::unknown();
            }
            // Without the calls' table a run would start that no token could ask for again.
            if (! Tokens::migrated()) {
                return self::notAsked();
            }
            $tokens->used($row);

            // laravel/mcp, which bounds nothing, reads the body again after this.
            $body = $request->isMethod('POST') ? JsonBody::fromOutside($request, JsonBody::RUN_BYTES) : null;
            if ($body instanceof JsonResponse) {
                return $body;
            }
        } catch (\Throwable $thrown) {
            report($thrown);

            return self::notAsked();
        }

        $request->attributes->set(self::KEY, $row);

        return $next($request);
    }

    /** The row handle() put on the request; null on one that did not come through here. */
    public static function on(Request $request): ?Token
    {
        return $request->attributes->get(self::KEY);
    }

    private static function notAsked(): Response
    {
        return response()->json(['message' => RunNow::NOT_ASKED], 500, ['Cache-Control' => 'no-store']);
    }
}
