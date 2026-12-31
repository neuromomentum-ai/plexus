<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Offers\Calls;
use NeuroMomentum\Plexus\Offers\Config;
use NeuroMomentum\Plexus\Offers\Offer;
use NeuroMomentum\Plexus\Offers\Tokens;
use NeuroMomentum\Plexus\Support\PublicAddress;

/** The outside agents' part of the page Triggers: the address, the flows offered and the tokens. */
final class AgentsResource
{
    /** The name of the route outside agents call. */
    private const ROUTE = 'plexus-mcp';

    public function __construct(private readonly Tokens $tokens, private readonly Calls $calls) {}

    /** Why no address answers on this host; null where one does. */
    public static function off(): ?string
    {
        return Route::has(self::ROUTE)
            ? null
            : PublicAddress::whyOff(Config::fault(), Config::path(), 'outside agents');
    }

    /** @return array<string, mixed>|null null where the two tables are not migrated */
    public function of(): ?array
    {
        if (! Tokens::migrated()) {
            return null;
        }

        $flows = Offer::flows();
        $calls = $this->calls->inTheLastDay();
        $off = self::off();

        return [
            'address' => $off === null ? route(self::ROUTE) : null,
            'off' => $off,
            'offered' => $flows->map(fn (Flow $flow) => [
                'name' => Offer::of($flow)->name,
                'flow' => ['slug' => $flow->slug, 'name' => $flow->name],
                'calls' => $calls[$flow->getKey()] ?? 0,
                'shown' => Offer::shown($flow),
            ])->all(),
            'tokens' => $this->tokens->all()->map(fn (AgentToken $token) => self::row($token, $flows))->all(),
        ];
    }

    /**
     * A token's row with the names of the tools it may call: null for every offered flow, and none of a flow that is
     * no longer offered.
     *
     * @param  Collection<int, Flow>  $offered  as Offer::flows() gives them
     * @return array<string, mixed>
     */
    public static function row(AgentToken $token, Collection $offered): array
    {
        $names = $token->flows === null ? null : $offered
            ->filter(fn (Flow $flow) => $token->mayCall($flow))
            ->map(fn (Flow $flow) => Offer::of($flow)->name)
            ->values()
            ->all();

        return TokenResource::row($token) + ['flows' => $names];
    }
}
