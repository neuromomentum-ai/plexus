<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\Resources\SchedulesResource;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Dashboard\ScheduleWriting;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Queued\CronWords;
use NeuroMomentum\Plexus\Queued\NextTimes;

/** The times of every flow in one read, the save of one flow's whole list, and the check of a time as it is typed. */
class SchedulesController
{
    private const STAMP = 'stamp must be the stamp the page read';

    public function index(Request $request, SchedulesResource $resource): JsonResponse
    {
        return response()->json($resource->of($request));
    }

    /**
     * Saves the whole list of times from the stamp the page read. A list is handed to the check as it was sent, a
     * missing one as null, which the check names. The dashboard credits the change (the `plexus.credits` middleware),
     * not this method.
     */
    public function save(Request $request, string $slug, ScheduleWriting $writing): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $body = JsonBody::object($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $schedules = $body['schedules'] ?? null;
        $stamp = $body['stamp'] ?? null;
        if (! is_string($stamp) || preg_match('/\A[0-9a-f]{64}\z/', $stamp) !== 1) {
            // The list's own faults beside the stamp's; nothing is asked of the row.
            return response()->json([
                'message' => ScheduleWriting::UNSOUND,
                'problems' => (object) (ScheduleWriting::problems($schedules) + ['stamp' => [self::STAMP]]),
            ], 422);
        }

        [$status, $answer] = $writing->save($flow, $schedules, $stamp);

        return response()->json($answer, $status);
    }

    /**
     * Says a typed time in words with its next three times, or what is wrong with it, and gives PHP's own list of
     * timezones, which a browser's `Intl` list is not (it names Europe/Kiev, PHP does not). It writes nothing and makes
     * no statement; a cron or a timezone that is no string is read as none.
     */
    public function check(Request $request): JsonResponse
    {
        if (($refused = JsonBody::refused($request)) !== null) {
            return $refused;
        }

        $body = json_decode($request->getContent(), true, JsonBody::DEPTH);
        $body = is_array($body) ? $body : [];
        $entry = [
            'name' => 'x',
            'cron' => is_string($body['cron'] ?? null) ? $body['cron'] : '',
            'timezone' => is_string($body['timezone'] ?? null) ? $body['timezone'] : '',
            'input' => [],
            'on' => true,
        ];

        // The sentences of the setting's own check, each under its field with the place taken off its front.
        $problems = [];
        foreach (Settings::problems(['schedules' => [$entry]]) as $sentence) {
            foreach (['cron', 'timezone'] as $field) {
                if (str_starts_with($sentence, "settings.schedules.0.{$field} ")) {
                    $problems[$field][] = substr($sentence, strlen('settings.schedules.0.'));
                }
            }
        }

        $words = null;
        $next = [];
        if ($problems === []) {
            try {
                $words = CronWords::of($entry['cron']);
                $next = array_map(
                    fn (\DateTimeImmutable $at) => $at->format(TriggerResource::FORMAT),
                    NextTimes::after($entry, now(), 3),
                );
            } catch (\Throwable) {
                $words = null;
                $next = [];
                $problems['cron'] = ['cron cannot be read on this host'];
            }
        }

        return response()->json([
            'words' => $words,
            'next' => $next,
            'problems' => (object) $problems,
            'timezones' => \DateTimeZone::listIdentifiers(),
        ]);
    }
}
