<?php

namespace NeuroMomentum\Plexus\Http;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Models\Flow;

/**
 * How the dashboard's lists check the parameters they share, so the runs list and the conversations list cannot
 * drift: which are given, the flow, the page, a day and the time a day bounds, and the sentences that refuse them.
 */
final class ListParameters
{
    public const NOT_A_SLUG = 'flow must be a slug.';

    /**
     * Applies each of the named parameters that is given, in order; the name of the first not allowed, or null.
     * An empty value is no filter, as an absent one; any other that is not a string is not allowed.
     *
     * @param  list<string>  $names
     * @param  callable(string, string): bool  $apply  narrows by one parameter; false when its value is not allowed
     */
    public static function walk(Request $request, array $names, callable $apply): ?string
    {
        foreach ($names as $name) {
            $given = $request->query($name);

            if ($given === null || $given === '') {
                continue;
            }

            if (! is_string($given) || ! $apply($name, $given)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Narrows a listing to the rows of the flow of that slug.
     *
     * @param  Builder<covariant Model>  $query
     */
    public static function ofFlow(Builder $query, string $slug): void
    {
        $query->whereIn('flow_id', Flow::query()->where('slug', $slug)->select('id'));
    }

    /** Takes the value as the page where it is one; false, and the page stays, where it is to be refused. */
    public static function takePage(string $value, int &$page): bool
    {
        $number = self::page($value);
        $page = $number ?? $page;

        return $number !== null;
    }

    /** A page number, or null when the value is not a whole number of 1 or more. */
    public static function page(string $value): ?int
    {
        return self::whole($value);
    }

    /** The page a request asks for: 1 where `page` is absent or empty, null where it is to be refused. */
    public static function pageOf(Request $request): ?int
    {
        $given = $request->query('page');

        return $given === null || $given === '' ? 1 : self::whole($given);
    }

    /**
     * Answers with the page a request asks for, or refuses it.
     *
     * @param  callable(int): array<string, mixed>  $read
     */
    public static function paged(Request $request, callable $read): JsonResponse
    {
        $page = self::pageOf($request);

        return $page === null ? response()->json(['message' => self::sentence('page')], 422) : response()->json($read($page));
    }

    /**
     * An id as a filter gives it. Null is to be refused: not digits, or zero where $zero is false. 0 is no row's id:
     * zero where $zero is true, or more than 18 digits after the leading zeros.
     */
    public static function id(string $value, bool $zero): ?int
    {
        if (! ctype_digit($value)) {
            return null;
        }

        $digits = ltrim($value, '0');
        if ($digits === '') {
            return $zero ? 0 : null;
        }

        return strlen($digits) > 18 ? 0 : (int) $digits;
    }

    /** A whole number of 1 or more as a query gives it, clamped; null for anything else. */
    public static function whole(mixed $value): ?int
    {
        if (! is_string($value)) {
            return null;
        }

        $digits = ltrim($value, '0');
        if (! ctype_digit($value) || $digits === '') {
            return null;
        }

        // Past any page that could hold a row, yet an offset that stays an integer.
        return strlen($digits) > 9 ? 999999999 : (int) $digits;
    }

    /** A day written YYYY-MM-DD, as a UTC time; null when it is not one. */
    public static function day(string $value): ?CarbonImmutable
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $part) !== 1 || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
            return null;
        }

        return CarbonImmutable::createFromFormat('!Y-m-d', $value, 'UTC') ?: null;
    }

    /** The first or last second of a UTC day, as the application's zone stores a time. */
    public static function edge(CarbonImmutable $day, bool $from): string
    {
        return ($from ? $day->startOfDay() : $day->endOfDay())->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    /**
     * The sentence that refuses a value outside the list, the values named in their order.
     *
     * @param  non-empty-list<string>  $values
     */
    public static function oneOf(string $name, array $values): string
    {
        $last = array_pop($values);

        return $name.' must be '.($values === [] ? '' : implode(', ', $values).' or ').$last.'.';
    }

    /** The sentence that refuses a parameter these share, or null for another. */
    public static function sentence(string $name): ?string
    {
        return match ($name) {
            'from', 'to' => $name.' must be a date as YYYY-MM-DD.',
            'page', 'change' => $name.' must be a whole number of 1 or more.',
            default => null,
        };
    }
}
