<?php

namespace NeuroMomentum\Plexus\Dashboard;

use Illuminate\Http\JsonResponse;

/** The answer for what is not there. */
final class NotFound
{
    public const string MESSAGE = 'Not found.';

    /** @return array{message: string, gone?: string} */
    public static function body(?string $gone = null): array
    {
        return $gone === null ? ['message' => self::MESSAGE] : ['message' => self::MESSAGE, 'gone' => $gone];
    }

    /** @param  ?string  $gone  what the reader is told is gone; none says nothing of it */
    public static function answer(?string $gone = null): JsonResponse
    {
        return response()->json(self::body($gone), 404);
    }

    /** @return array{0: int, 1: array{message: string}} the status and the answer, as a writer hands them on */
    public static function pair(): array
    {
        return [404, self::body()];
    }
}
