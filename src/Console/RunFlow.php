<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Exceptions\NoActiveVersion;
use NeuroMomentum\Plexus\Exceptions\NotOfThisFlow;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Support\ThreadRecord;

class RunFlow extends Command
{
    public const string WAITING = 'Run {id} is waiting at the node {node}.';

    protected $signature = 'plexus:run {flow} {version? : A version number; the active one by default} {--input= : The input text} {--json : Print the whole run as JSON} {--queue : Ask for a run on the queue, and print its id}';

    protected $description = 'Run a flow once';

    public function handle(Plexus $plexus): int
    {
        try {
            $flow = $plexus->flow($this->argument('flow'));
            $version = null;
            $number = $this->argument('version');
            if ($number !== null) {
                $version = $flow->versions()->where('number', (int) $number)->first();
                if ($version === null) {
                    $this->error("The flow {$flow->slug} has no version {$number}.");

                    return self::FAILURE;
                }
            }

            if ($this->option('queue')) {
                if ($number !== null) {
                    $this->error('A queued run plays the active version: give no version with --queue.');

                    return self::FAILURE;
                }

                $run = $plexus->queue($flow->slug, ['text' => (string) $this->option('input')]);
                // A stored run is the queue's to play, whatever its status now; one the fences refused is not stored.
                if ($run->exists) {
                    $this->line($this->option('json')
                        ? json_encode(['id' => $run->getKey(), 'status' => $run->status], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)
                        : (string) $run->getKey());

                    return self::SUCCESS;
                }
            } else {
                $run = $plexus->run($flow->slug, ['text' => (string) $this->option('input')], version: $version);
            }
        } catch (UnknownFlow|NoActiveVersion|NotOfThisFlow|InputDoesNotFit $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($this->describe($run), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } elseif ($run->status === RunStatus::DONE) {
            $this->line(ThreadRecord::said($run->output) ?? json_encode($run->output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        if ($run->status === RunStatus::WAITING) {
            if (! $this->option('json')) {
                $this->line(strtr(self::WAITING, ['{id}' => (string) $run->getKey(), '{node}' => (string) $run->waits()->get()->last()?->node_id]));
            }

            return self::SUCCESS;
        }

        if ($run->status !== RunStatus::DONE) {
            if (! $this->option('json')) {
                // A refused run carries no error, only its reason and the words the settings give it.
                $text = ThreadRecord::said($run->output) ?? '';
                $this->error($run->status === RunStatus::REFUSED
                    ? "The run was refused ({$run->failure})".($text === '' ? '.' : ": {$text}")
                    : (string) $run->errorSaid());
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function describe(Run $run): array
    {
        return [
            'status' => $run->status,
            'output' => $run->output,
            'error' => $run->error,
            'cost_usd' => $run->cost_usd,
            'steps' => $run->steps->map(fn ($step) => [
                'node_id' => $step->node_id,
                'type' => $step->type,
                'port' => $step->port,
                'output' => $step->output,
                'error' => $step->error,
                'model' => $step->model,
                'input_tokens' => $step->input_tokens,
                'output_tokens' => $step->output_tokens,
                'cost_usd' => $step->cost_usd,
            ])->all(),
        ];
    }
}
