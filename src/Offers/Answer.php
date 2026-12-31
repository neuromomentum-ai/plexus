<?php

namespace NeuroMomentum\Plexus\Offers;

use Illuminate\Support\Sleep;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Nodes\OutputNode;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Support\BearerToken;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Support\ThreadRecord;

/** What an outside agent is told of a run, and the wait for the run to end. */
final class Answer
{
    /** The milliseconds between two reads of a run that is waited for. */
    private const PAUSE = 250;

    /**
     * What the run came to, once it has ended or the configured seconds have passed; the refusal of an unknown token
     * where this one was deleted meanwhile.
     */
    public static function after(Run $run, AgentToken $token): Response|ResponseFactory
    {
        $run = self::waitedFor($run);
        if (! app(Tokens::class)->stands($token)) {
            return Response::error(BearerToken::UNKNOWN);
        }

        return match ($run->status) {
            RunStatus::DONE => self::given($run),
            RunStatus::FAILED => Response::error(self::whyFailed($run->failure, $run->error)),
            RunStatus::REFUSED => Response::error(Refusal::answerFor($run)['message']),
            default => self::underWay($run),
        };
    }

    /** The text a run returned: its output's own, else the whole output as JSON. */
    public static function said(Run $run): string
    {
        return ThreadRecord::said($run->output) ?? self::json($run->output);
    }

    /**
     * The run once it has ended, else as it was, with the status last read; no more of it is asked for meanwhile. A
     * read that fails is reported and ends the wait. No transaction is open.
     */
    private static function waitedFor(Run $run): Run
    {
        $seconds = Config::wait();
        // The clock bounds the wait where the reads are slow, the count where a test's sleep takes no time.
        $until = microtime(true) + $seconds;
        $row = Run::query()->useWritePdo()->whereKey($run->getKey());
        try {
            for ($left = $seconds * 1000 / self::PAUSE; ; $left--) {
                $status = $row->clone()->value('status') ?? $run->status;
                if (! in_array($status, RunStatus::UNDER_WAY, true)) {
                    return $row->first() ?? $run;
                }
                $run->status = $status;
                if ($left <= 0 || microtime(true) >= $until) {
                    return $run;
                }
                Sleep::for(self::PAUSE)->milliseconds();
            }
        } catch (\Throwable $thrown) {
            report($thrown);

            return $run;
        }
    }

    /**
     * The text, and the output itself, less what the run wrote into it, where it holds more than a text; with no text,
     * that output as JSON. A list is its text alone: MCP's structured content is an object.
     */
    private static function given(Run $run): Response|ResponseFactory
    {
        // Decoded as objects, so that an empty one stays one.
        $stored = self::told(Json::stored($run, 'output'));
        $output = is_object($stored) ? get_object_vars($stored) : [];
        $text = Response::text(ThreadRecord::said($run->output) ?? self::json($output === [] ? new \stdClass : $output));

        return array_is_list($output) || array_diff_key($output, array_flip(OutputNode::OWN)) === []
            ? $text
            : Response::make($text)->withStructuredContent($output);
    }

    /**
     * An output less what a run wrote into it, with the error of each called run it holds told as a run's own would be:
     * a sub-flow's `failed` that leads nowhere ends the caller done, with that error in its output.
     */
    private static function told(mixed $held): mixed
    {
        if (is_array($held)) {
            return array_map(self::told(...), $held);
        }
        if (! is_object($held)) {
            return $held;
        }

        $kept = array_map(self::told(...), get_object_vars($held));
        $own = array_flip(Interpreter::RUNS_OWN);
        if (array_diff_key($own, $kept) === []) {
            $kept = array_diff_key($kept, $own);
        }
        $called = array_key_exists('run', $kept) && array_key_exists('failure', $kept) && is_string($kept['error'] ?? null);
        if ($called && ! in_array($kept['failure'], RunFailure::REFUSED, true)) {
            $kept['error'] = self::whyFailed($kept['failure'], $kept['error']);
        }

        return (object) $kept;
    }

    private static function json(mixed $output): string
    {
        return (string) json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** A run's error where it is a sentence of Plexus or the flow; another may be an exception's own message. */
    private static function whyFailed(mixed $failure, ?string $error): string
    {
        if ($failure === RunFailure::STOPPED) {
            return 'The run was stopped.';
        }
        if (in_array($failure, RunFailure::SAID, true) && ($error ?? '') !== '') {
            return $error;
        }
        $kind = is_string($failure) ? RunFailure::WORDS[$failure] ?? null : null;

        return $kind === null ? 'The run failed.' : "The run failed: {$kind}.";
    }

    /** The run's number and status, as last read, and how to ask for the rest. */
    public static function underWay(Run $run): ResponseFactory
    {
        $id = (int) $run->getKey();
        $text = "Run {$id} is {$run->status}. Ask ".Offer::RESERVED." with the number {$id} for what it gave.";

        return Response::make(Response::text($text))->withStructuredContent(['run' => $id, 'status' => $run->status]);
    }
}
