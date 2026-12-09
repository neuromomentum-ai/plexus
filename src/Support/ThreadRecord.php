<?php

namespace NeuroMomentum\Plexus\Support;

use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;

/**
 * A thread's whole record as `History::record()` reads it, and the form the dashboard reads: each turn with its key.
 *
 * @internal no part of the API a host builds with; a host reads the record through `History::record()`.
 */
final class ThreadRecord
{
    /**
     * The thread's runs by id, and each entry right after the run it followed, as `History::record()` says. With
     * `keyed`, each turn also says where it is kept, as `key`: `run:<id>` or `entry:<id>`, which a reader may point at.
     * Without `entries`, the runs alone: a database that has not run the entries' migration holds none.
     *
     * @return list<array<string, mixed>>
     */
    public static function read(Thread $thread, bool $keyed = false, bool $entries = true): array
    {
        $runs = Run::query()->where('thread_id', $thread->getKey())->orderBy('id')->get(['id', 'status', 'input', 'output', 'started_at']);
        $ids = $runs->map(fn (Run $run) => (int) $run->getKey())->all();

        // Each entry's place is the newest run that exists with an id up to the one it followed; 0 is before the first.
        $after = [];
        foreach ($entries ? ThreadEntry::query()->where('thread_id', $thread->getKey())->orderBy('id')->get() : [] as $entry) {
            $place = 0;
            if ($entry->after_run_id !== null) {
                foreach ($ids as $id) {
                    if ($id <= $entry->after_run_id) {
                        $place = $id;
                    }
                }
            }
            $after[$place][] = $entry;
        }

        $turn = fn (ThreadEntry $entry) => [
            'kind' => $entry->kind,
            'asked' => $entry->asked,
            'answered' => $entry->answered,
            'data' => $entry->data ?? [],
            'at' => $entry->created_at?->toIso8601String(),
        ] + ($keyed ? ['key' => 'entry:'.$entry->getKey()] : []);

        $record = array_map($turn, $after[0] ?? []);
        foreach ($runs as $run) {
            $record[] = [
                'kind' => 'run',
                'run_id' => (int) $run->getKey(),
                'status' => $run->status,
                'asked' => self::said($run->input),
                'answered' => self::said($run->output),
                'at' => $run->started_at?->toIso8601String(),
            ] + ($keyed ? ['key' => 'run:'.$run->getKey()] : []);
            array_push($record, ...array_map($turn, $after[(int) $run->getKey()] ?? []));
        }

        return $record;
    }

    /** The text of a run's stored input or output; null when it holds none. */
    public static function said(mixed $side): ?string
    {
        return is_array($side) && is_scalar($side['text'] ?? null) ? (string) $side['text'] : null;
    }
}
