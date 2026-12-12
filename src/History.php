<?php

namespace NeuroMomentum\Plexus;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Skills\Loads;
use NeuroMomentum\Plexus\Support\ThreadRecord;

final class History
{
    /**
     * Every message of the thread, in order. Asked for a node's turn (a context), an assistant message of a run in
     * which that node loaded skills also says which, as `loaded`, so the agent can be sent the load again.
     *
     * @return list<array{role: string, text: string, loaded?: list<string>}>
     */
    public static function thread(Thread $thread, ?RunContext $context = null): array
    {
        $loaded = $context === null ? [] : self::loaded($thread, $context);

        return $thread->messages()->get()
            ->map(function ($message) use ($loaded) {
                $entry = ['role' => $message->role, 'text' => (string) $message->text];
                if ($message->role === 'assistant' && $message->run_id !== null && isset($loaded[$message->run_id])) {
                    $entry['loaded'] = $loaded[$message->run_id];
                }

                return $entry;
            })
            ->all();
    }

    /**
     * The thread's whole record for a history builder: its runs in order, each entry right after the run it followed.
     * A turn is `{kind: 'run', run_id, status, asked, answered, at}`, or `{kind, asked, answered, data, at}` for an
     * entry; `at` is ISO 8601, a run's start (null before it starts) or an entry's creation. It reads and writes nothing else.
     *
     * @return list<array<string, mixed>>
     */
    public static function record(Thread $thread): array
    {
        return ThreadRecord::read($thread);
    }

    /**
     * The skills the asking node loaded in each run of the thread, by run id, each name once in the order first
     * loaded; a run that loaded none has no entry. Nothing is read when the version holds no skills.
     *
     * @return array<int, list<string>>
     */
    public static function loaded(Thread $thread, RunContext $context): array
    {
        $held = $context->version?->skills;
        if ($context->nodeId === null || ! is_array($held) || $held === []) {
            return [];
        }

        $steps = Step::query()
            ->whereIn('run_id', Run::query()->where('thread_id', $thread->getKey())->select('id'))
            ->where('node_id', $context->nodeId)
            ->where('type', 'agent')
            ->orderBy('run_id')
            ->orderBy('sequence')
            ->get(['run_id', 'output']);

        $loaded = [];
        foreach ($steps as $step) {
            $output = $step->output;
            $names = Loads::of(is_array($output) ? ($output['tool_calls'] ?? null) : null);
            if ($names !== []) {
                $loaded[$step->run_id] = array_values(array_unique([...($loaded[$step->run_id] ?? []), ...$names]));
            }
        }

        return $loaded;
    }
}
