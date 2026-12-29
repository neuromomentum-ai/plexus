<?php

namespace NeuroMomentum\Plexus\Engine;

/** The one place that says whether a model has a price, so the fence before a run and the run itself agree. */
final class Prices
{
    /**
     * The price entry of the first id that has one, or null, looked for by source: set in the dashboard, then
     * config('plexus.prices'), then the catalog Plexus brings (see ModelCatalog). An entry of null is no price.
     *
     * @return array<string, int|float>|null
     */
    public static function find(?string ...$ids): ?array
    {
        return app(ModelCatalog::class)->priceOf(...$ids);
    }

    /**
     * US dollars a model call cost: priced by the model that answered, else by the one that was named, since a
     * provider may answer with a dated id. Null when neither has a price.
     */
    public static function cost(?Usage $usage): ?float
    {
        if ($usage === null) {
            return null;
        }
        $price = self::find($usage->model, $usage->requested);
        if ($price === null) {
            return null;
        }

        return ($usage->input * ($price['input'] ?? 0)
            + $usage->output * ($price['output'] ?? 0)
            + $usage->cacheRead * ($price['cache_read'] ?? 0)
            + $usage->cacheWrite * ($price['cache_write'] ?? 0)) / 1_000_000;
    }

    /**
     * The columns a step and a judge's record hold of one call: who answered, its tokens and its cost.
     *
     * @return array{provider: ?string, model: ?string, input_tokens: int, output_tokens: int, cache_read_tokens: int, cache_write_tokens: int, cost_usd: ?float}
     */
    public static function columns(?Usage $usage): array
    {
        return [
            'provider' => $usage?->provider,
            'model' => $usage?->model,
            'input_tokens' => $usage->input ?? 0,
            'output_tokens' => $usage->output ?? 0,
            'cache_read_tokens' => $usage->cacheRead ?? 0,
            'cache_write_tokens' => $usage->cacheWrite ?? 0,
            'cost_usd' => self::cost($usage),
        ];
    }
}
