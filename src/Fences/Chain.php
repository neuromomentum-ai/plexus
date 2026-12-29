<?php

namespace NeuroMomentum\Plexus\Fences;

use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/** A bound on how deep a chain of runs may be and on what it may spend, never on how many runs it holds. */
final class Chain
{
    /**
     * The refusal of a start that would be deeper than the bound or whose chain has spent its budget; null with no
     * origin. Depth first.
     */
    public static function refusal(?Origin $origin): ?Refusal
    {
        if ($origin === null) {
            return null;
        }

        $max = PlexusConfig::chainMaxDepth();
        $depth = $origin->next();
        if ($depth > $max) {
            return new Refusal(RunFailure::CHAIN, "A chain of runs may be {$max} deep here, and this run would be at depth {$depth}. The bound is plexus.chain.max_depth.");
        }

        return self::spentOut($origin->chain);
    }

    /**
     * Asked when a worker takes a queued run: its chain's budget once more, not the depth. Null for a run nothing
     * started.
     */
    public static function again(Run $run): ?Refusal
    {
        // Read from the attributes: a host that has not run the migrations holds no such column.
        $first = $run->getAttributes()['chain_run_id'] ?? null;

        return $first === null ? null : self::spentOut((int) $first);
    }

    /** All that is asked again when a worker takes a queued run: again(), then the flow's fences, the first to refuse ending them. */
    public static function andFencesAgain(Run $run, Flow $flow, Version $version): ?Refusal
    {
        return self::again($run) ?? app(Fences::class)->again($flow, $version);
    }

    /**
     * What the chain that run $first began has spent, in US dollars: cost_usd of that run and of every run whose
     * chain_run_id it is.
     */
    public static function spent(int $first): float
    {
        return (float) Run::query()->useWritePdo()->ofChain($first)->sum('cost_usd');
    }

    /**
     * Whether what the chain has spent is more than spent() says: true when a step of one of its runs called a model with
     * no price. For a page and for the cost of an evaluation: the refusal does not ask it.
     */
    public static function partial(int $first): bool
    {
        return Spend::unpriced(Step::query())->whereIn('run_id', Run::query()->select('id')->ofChain($first))->exists();
    }

    /**
     * The budget that bounds the chain run $first began, or null for none: the one of that run's flow, else the
     * application's default, which alone bounds a chain whose first run is gone.
     *
     * @return array{usd: float, flow: ?Flow, default: bool}|null the flow with its id, slug, name and settings alone
     */
    public static function budget(int $first): ?array
    {
        $flow = Flow::query()->useWritePdo()->whereIn('id', Run::query()->select('flow_id')->whereKey($first))
            ->first(['id', 'slug', 'name', 'settings']);
        $own = $flow?->setting('chain_budget');
        if (Settings::aboveNothing($own)) {
            return ['usd' => (float) $own, 'flow' => $flow, 'default' => false];
        }
        $default = PlexusConfig::chainBudget();

        return $default === null ? null : ['usd' => $default, 'flow' => $flow, 'default' => true];
    }

    /**
     * Whether a sum is at its bound or over it: a chain's, or an evaluation's. In millionths of a dollar, as the columns
     * keep a cost, so that a float's noise (0.1 + 0.2) neither reaches a bound nor misses one.
     */
    public static function reached(float $spent, float $bound): bool
    {
        return self::millionths($spent) >= self::millionths($bound);
    }

    /** US dollars in whole millionths, a float's noise rounded off. A float still, since a bound of any size is compared in it. */
    public static function millionths(float $usd): float
    {
        return round($usd * 1_000_000);
    }

    /**
     * A sum as the refusal and the pages write it: at least two decimals, at most six, no trailing zero after the
     * second.
     */
    public static function usd(float $sum): string
    {
        return preg_replace('/(\.\d\d\d*?)0+\z/', '$1', number_format($sum, 6, '.', ''));
    }

    /** The refusal of a chain that has spent its budget; with no budget, nothing is summed. */
    private static function spentOut(int $first): ?Refusal
    {
        $budget = self::budget($first);
        if ($budget === null) {
            return null;
        }
        $spent = self::spent($first);
        if (! self::reached($spent, $budget['usd'])) {
            return null;
        }
        $bound = $budget['default'] ? 'plexus.chain.budget' : "the chain budget of the flow {$budget['flow']->slug}";

        return new Refusal(RunFailure::CHAIN_BUDGET, 'The chain this run would join may spend '.self::usd($budget['usd']).' USD and has spent '.self::usd($spent)." USD. The bound is {$bound}.");
    }
}
