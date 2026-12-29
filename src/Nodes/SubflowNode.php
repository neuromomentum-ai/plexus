<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Dashboard\NewFlow;
use NeuroMomentum\Plexus\Engine\Call;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Triggers\Trigger;
use NeuroMomentum\Plexus\Versions\Pins;

/**
 * Calls another flow: plays the version this one pins as a run of its own, and goes on by how that run ended. Where the
 * called run waits, this one waits for its end.
 */
class SubflowNode extends Node implements Waits
{
    public const string TYPE = 'subflow';

    public function __construct(private readonly Registry $registry) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function canFail(): bool
    {
        return false;
    }

    public function ports(array $config): array
    {
        return ['out', 'failed', 'refused'];
    }

    public function uses(array $config): array
    {
        return is_string($config['flow'] ?? null) ? [Pins::PREFIX.$config['flow']] : [];
    }

    /** From the config alone: what a draft asks of the called flow is not a problem of a stored graph. */
    public function problems(array $config): array
    {
        $problems = NewFlow::isSlug($config['flow'] ?? null) ? [] : ['a sub-flow needs a flow'];
        $input = $config['input'] ?? [];

        return [...$problems, ...(InputFields::isGroup($input) ? self::formless($input) : ['input must be a map of names to values'])];
    }

    /** @return list<array{key: string, label: string, kind: string, help?: string, options?: string}> */
    public function form(): array
    {
        return [
            ['key' => 'flow', 'label' => 'Flow', 'kind' => 'choice', 'help' => 'One of the flows here. Its run is played inside this run, and this node goes on when that run has ended.', 'options' => 'flows'],
            // Its help names the called version, so the dashboard writes it.
            ['key' => 'input', 'label' => 'Input', 'kind' => 'given'],
        ];
    }

    /** The placeholders of each text and the path of each chosen value, in a group too; a fixed value is not read. */
    public function reads(array $config): array
    {
        return self::readBy($config['input'] ?? null);
    }

    public function gives(array $config): ?array
    {
        return [
            ['path' => 'run', 'type' => 'integer'],
            ['path' => 'output', 'type' => 'any'],
            ['path' => 'failure', 'type' => 'string'],
            ['path' => 'error', 'type' => 'string'],
        ];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $said = $context->answers?->call($context->nodeId);
        if ($said !== null) {
            return new Outcome($said, ['run' => null, 'failure' => null, 'error' => CaseAnswers::SAID]);
        }

        // Resolved here: the registry keeps this node for the life of a worker, and Pins is one a request.
        $version = app(Pins::class)->called($context->version, $config['flow']);
        // The flow is read afresh, since its fences ask its settings.
        $flow = $version === null ? null : Flow::query()->useWritePdo()->find($version->flow_id);
        if ($flow === null) {
            throw new \RuntimeException("The version of {$config['flow']} this node calls is no longer stored.");
        }

        $input = $this->input($config['input'] ?? [], InputFields::taken($version, $this->registry), $context);
        $context->given(['input' => $input]);

        $run = app(Call::class)->play($flow, $version, $input, $context->version->flow()->value('slug'), $context->deadline, $context->answers);
        if ($run->status !== RunStatus::WAITING) {
            return self::endedBy($run);
        }
        $context->set("calls.{$context->nodeId}", $run->getKey());

        return new Outcome(wait: WaitFor::run($run->getKey()));
    }

    public function resume(array $config, RunContext $context, Answer $answer): Outcome
    {
        $id = $context->get("calls.{$context->nodeId}");
        $context->forget("calls.{$context->nodeId}");
        $run = Run::query()->useWritePdo()->find($id);

        return $run === null
            ? new Outcome('failed', ['run' => $id, 'failure' => null, 'error' => 'The called run is no longer stored.'])
            : self::endedBy($run);
    }

    /** The port and the output of the way the called run ended. */
    private static function endedBy(Run $run): Outcome
    {
        $ended = ['run' => $run->getKey()];

        return match ($run->status) {
            RunStatus::DONE => new Outcome('out', $ended + ['output' => $run->output ?? []]),
            RunStatus::FAILED => new Outcome('failed', $ended + ['failure' => $run->failure, 'error' => $run->error]),
            RunStatus::REFUSED => new Outcome('refused', $ended + ['failure' => $run->failure, 'error' => $run->output['text'] ?? null]),
            default => throw new \RuntimeException('The called run has not ended.'),
        };
    }

    /**
     * What the called run is given. The name of the record, event, flow or mailbox it starts at stands first, over an
     * entry of that name.
     *
     * @param  array<string, mixed>  $taken  as InputFields::taken() answers it
     */
    private function input(array $entries, array $taken, RunContext $context): array
    {
        $row = Trigger::KINDS[$taken['trigger'] ?? ''] ?? null;
        $source = $row === null || $taken['source'] === null ? [] : [$row['key'] => $taken['source']];
        // A chat flow that names fields takes its own text though it is empty.
        $kept = $taken['trigger'] === ChatTrigger::TYPE && $taken['fields'] !== null ? 'text' : null;

        return $source + self::built($entries, '', $this->types($taken, $row['word'] ?? null, $source), $kept, $context);
    }

    /**
     * The type of each field the called version takes, by its dot path; `list` for a list of any type. A version that
     * names no field takes a text, `text`. What starts at a record, an event, a flow's end or a mail ($kind) says its
     * own keys.
     *
     * @param  array<string, string>  $source  its name, by the config's key
     * @return array<string, string>
     */
    private function types(array $taken, ?string $kind, array $source): array
    {
        $rows = $kind === null
            ? InputFields::rows($taken['fields'] ?? [['name' => 'text', 'type' => 'string']])
            : [
                ...$this->registry->nodeType($taken['trigger'])->gives($source) ?? [],
                // Only a flow trigger does not say the types of its fields itself.
                ...($kind === StartedBy::FLOW ? InputFields::rows($taken['named'], 'fields.') : []),
            ];

        $types = [];
        foreach ($rows as $row) {
            $types[$row['path']] = isset($row['list']) ? 'list' : $row['type'];
        }

        return $types;
    }

    /**
     * The values of the entries, those that give nothing left out.
     *
     * @param  array<string, string>  $types
     * @param  ?string  $kept  the path of the text that is given though it is empty
     */
    private static function built(array $entries, string $at, array $types, ?string $kept, RunContext $context): array
    {
        $values = [];
        foreach ($entries as $name => $entry) {
            $value = self::value($entry, $at.$name, $types, $kept, $context);
            if ($value !== null) {
                $values[$name] = $value;
            }
        }

        return $values;
    }

    /** One entry's value, null where it gives nothing: also an empty text, and a group with nothing in it. */
    private static function value(string|array $entry, string $path, array $types, ?string $kept, RunContext $context): mixed
    {
        if (is_array($entry) && isset($entry['value'])) {
            return $entry['value'];
        }
        if (is_array($entry) && isset($entry['fields'])) {
            return self::built($entry['fields'], "{$path}.", $types, $kept, $context) ?: null;
        }

        $value = is_string($entry) ? Template::render($entry, $context) : $context->get($entry['path']);
        if ($value === null || (is_array($entry) && ($types[$path] ?? null) !== 'string')) {
            return $value;
        }
        $text = Template::text($value);

        return $text === '' && $path !== $kept ? null : $text;
    }

    /** @return list<string> a problem for each entry that has none of the four forms, by its dot path */
    private static function formless(array $entries, string $at = 'input.'): array
    {
        $problems = [];
        foreach ($entries as $name => $entry) {
            $form = is_array($entry) && count($entry) === 1 ? array_key_first($entry) : null;
            $sound = is_string($entry) || match ($form) {
                'path' => is_string($entry['path']) && $entry['path'] !== '',
                'value' => $entry['value'] !== null,
                'fields' => InputFields::isGroup($entry['fields']),
                default => false,
            };

            if (! $sound) {
                $problems[] = "{$at}{$name} must be a text, a path, a value or fields";
            } elseif ($form === 'fields') {
                array_push($problems, ...self::formless($entry['fields'], "{$at}{$name}."));
            }
        }

        return $problems;
    }

    /** @return list<string> */
    private static function readBy(mixed $entries): array
    {
        $paths = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            array_push($paths, ...self::placeholders($entry));
            if (is_array($entry)) {
                array_push($paths, ...(is_string($entry['path'] ?? null) ? [$entry['path']] : []), ...self::readBy($entry['fields'] ?? null));
            }
        }

        return $paths;
    }
}
