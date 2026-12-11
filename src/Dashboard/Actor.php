<?php

namespace NeuroMomentum\Plexus\Dashboard;

use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Lengths;

/**
 * Who is acting on a request of the dashboard, as a name to credit: the host's resolver ({@see Plexus::actor()})
 * when it gave one, else the request's user by its email, its name or its key. Null is nobody.
 */
final class Actor
{
    public static function of(Request $request): ?string
    {
        return self::named(self::raw($request));
    }

    /**
     * Who is acting, as a page that only reads is told it: as {@see of()}, but nobody when the host's resolver throws
     * (the exception is reported, not swallowed) or names one in text that is not UTF-8. A read of the library is never
     * refused for who reads it; a write still asks {@see of()}.
     */
    public static function shown(Request $request): ?string
    {
        try {
            $raw = self::raw($request);
        } catch (\Throwable $thrown) {
            report($thrown);

            return null;
        }

        return is_string($raw) && mb_check_encoding($raw, 'UTF-8') ? self::named($raw) : null;
    }

    /** What names the actor before it is shaped into a name: the resolver's answer, or the user's email, name or key. */
    private static function raw(Request $request): mixed
    {
        // The host decided: what it answers is the answer, and the user is not asked after it.
        $resolver = app(Registry::class)->actorResolver();
        if ($resolver !== null) {
            return $resolver($request);
        }

        $user = $request->user();
        if ($user === null) {
            return null;
        }

        foreach ([$user->email ?? null, $user->name ?? null, self::asText($user->getAuthIdentifier())] as $value) {
            if (self::named($value) !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * A name as one is credited: trimmed of the blanks around it and cut to the column (`plexus_versions.author` is a
     * varchar(255): a longer name is cut, not refused), so a name of blanks alone is nobody. The one shape of a name,
     * for the dashboard's reader and for a name given on the console.
     */
    public static function named(mixed $answer): ?string
    {
        $name = is_string($answer) ? trim($answer) : '';

        return $name !== '' ? mb_substr($name, 0, Lengths::LINE) : null;
    }

    /** A key is a number or a string; anything else is not a name. */
    private static function asText(mixed $key): ?string
    {
        return is_int($key) || is_string($key) ? (string) $key : null;
    }
}
