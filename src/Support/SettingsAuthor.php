<?php

namespace NeuroMomentum\Plexus\Support;

/**
 * Who is saving a flow's settings, and how: the mark a change of a flow's settings or cases, and a delete of the library
 * of knowledge, is recorded with. Code is the default; the dashboard and Plexus's own commands set theirs around their
 * save with as(), which puts back whatever was there.
 * Held as one per container, so a worker or a test never sees a mark another left behind.
 */
final class SettingsAuthor
{
    public const VIAS = ['dashboard', 'console', 'code'];

    /** The longest actor a change keeps: the length of its column. */
    public const ACTOR_LENGTH = 191;

    private string $via = 'code';

    private ?string $actor = null;

    /** Runs $then under this mark, and puts the mark that was back after it, whether it returns or throws. */
    public static function as(string $via, ?string $actor, \Closure $then): mixed
    {
        if (! in_array($via, self::VIAS, true)) {
            throw new \InvalidArgumentException("A settings change is made by dashboard, console or code, not {$via}.");
        }

        $author = app(self::class);
        [$was, $wasActor] = [$author->via, $author->actor];
        $author->via = $via;
        $author->actor = $actor === null ? null : mb_substr($actor, 0, self::ACTOR_LENGTH);

        try {
            return $then();
        } finally {
            [$author->via, $author->actor] = [$was, $wasActor];
        }
    }

    /** @return array{via: string, actor: ?string} */
    public static function current(): array
    {
        $author = app(self::class);

        return ['via' => $author->via, 'actor' => $author->actor];
    }
}
