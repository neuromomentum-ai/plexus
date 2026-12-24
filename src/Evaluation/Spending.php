<?php

namespace NeuroMomentum\Plexus\Evaluation;

use Illuminate\Database\Eloquent\Builder;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Support\Options;

/** What evaluations played here have cost this calendar month, and what the dashboard may still spend of its ceiling. */
class Spending
{
    /**
     * The month's cost, how many evaluations it counts, and whether one of them had a call with no price, so that the
     * cost is only the least spent.
     *
     * @return array{usd: string, evaluations: int, partial: bool}
     */
    public static function thisMonth(): array
    {
        return [
            'usd' => number_format(self::monthMicros() / 1_000_000, 2, '.', ''),
            'evaluations' => self::month()->count(),
            'partial' => self::month()->where('cost_partial', true)->exists(),
        ];
    }

    /**
     * What the evaluations being played under a limit may still spend: each one's limit less its cost, never below
     * nothing, summed and rounded up to the cent. One with no limit holds nothing back, since nothing bounds it; nor
     * does one that is abandoned, since it is not being played (a new result brings it back, and its holding).
     */
    public static function reserved(): string
    {
        return self::usd(intdiv(self::reservedMicros() + 9_999, 10_000));
    }

    /**
     * The most evaluations started from the dashboard may cost in a month, as two decimals rounded down to the cent;
     * null when there is no ceiling, and when the one configured cannot be read ({@see ceilingProblem()}). A ceiling
     * of 0.00 is one: nothing may be spent this month.
     */
    public static function ceiling(): ?string
    {
        $ceiling = self::configuredCeiling();

        return $ceiling === false ? null : $ceiling;
    }

    /**
     * Why no evaluation can be started from the dashboard for the ceiling configured, or null when it can be read or
     * there is none. A ceiling nobody can read fails closed: read as no ceiling, `0` or `10,00` would lift the fence.
     */
    public static function ceilingProblem(): ?string
    {
        return self::configuredCeiling() === false
            ? "The month's ceiling for evaluations (plexus.evaluations.monthly_limit_usd) is not a number of USD, so none can be started from the dashboard."
            : null;
    }

    /**
     * The ceiling as configured: null or an empty string (once trimmed) is none; an int, a finite float that is not
     * negative, or a string of digits with an optional point and digits is the ceiling, cut to the cent; anything
     * else is false, a ceiling nobody can read.
     */
    private static function configuredCeiling(): string|false|null
    {
        $given = app(Options::class)->get('evaluations.monthly_limit_usd');
        if (is_string($given)) {
            $given = trim($given);
        }
        if ($given === null || $given === '') {
            return null;
        }

        if (is_int($given)) {
            return $given < 0 ? false : "{$given}.00";
        }
        if (is_float($given)) {
            if (! is_finite($given) || $given < 0) {
                return false;
            }
            // Written out to the columns' six decimals first, so 0.29 is cut to 0.29 and not to a float's 0.28.
            $given = number_format(abs($given), 6, '.', '');
        }
        if (! is_string($given) || preg_match('/^(\d+)(?:\.(\d+))?$/D', $given, $parts) !== 1) {
            return false;
        }

        $whole = ltrim($parts[1], '0');

        return ($whole === '' ? '0' : $whole).'.'.substr(str_pad($parts[2] ?? '', 2, '0'), 0, 2);
    }

    /**
     * The ceiling less this month's spending and what the running evaluations hold back, from the unrounded sums,
     * rounded down to the cent and never below nothing; null without a ceiling.
     */
    public static function left(): ?string
    {
        $ceiling = self::ceiling();
        if ($ceiling === null) {
            return null;
        }

        $left = max(0, self::micros($ceiling) - self::monthMicros() - self::reservedMicros());

        return self::usd(intdiv($left, 10_000));
    }

    /**
     * This month's evaluations: played here only, since an imported one was paid for elsewhere, and of any status,
     * since a failed one cost money too. One that was replayed counts in the month it was resumed in, whole: what it
     * spent before may then count in two months, but what a replay spends is never left out of one.
     */
    private static function month(): Builder
    {
        $start = now()->startOfMonth();

        return Evaluation::where('imported', false)->where(fn (Builder $query) => $query
            ->where('resumed_at', '>=', $start)
            ->orWhere(fn (Builder $query) => $query->whereNull('resumed_at')->where('started_at', '>=', $start)));
    }

    private static function monthMicros(): int
    {
        return self::micros((string) self::month()->sum('cost_usd'));
    }

    /**
     * An evaluation that is abandoned holds nothing back: it is not being played, and a job that comes for it late
     * closes it instead of playing it (PlayEvaluation). Asked in the one query, by the model's own rule.
     */
    private static function reservedMicros(): int
    {
        $held = 0;
        $running = Evaluation::where('imported', false)->where('status', EvaluationStatus::RUNNING)->whereNotNull('limit_usd')
            ->whereNotIn('id', Evaluation::query()->abandoned()->select('id'))
            ->get(['limit_usd', 'cost_usd']);
        foreach ($running as $evaluation) {
            $held += max(0, self::micros((string) $evaluation->limit_usd) - self::micros((string) $evaluation->cost_usd));
        }

        return $held;
    }

    /** Whole millionths of a USD: the columns hold six decimals, so rounding there only clears a float's noise. */
    private static function micros(string $usd): int
    {
        return (int) Chain::millionths((float) $usd);
    }

    private static function usd(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
