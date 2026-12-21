<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;

class JudgeNode extends Node
{
    use CallsTheModel;

    private const DEFAULT_SUBJECT = '{{ last.text }}';

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'verdict' => ['type' => 'string', 'enum' => ['pass', 'fail']],
            'reason' => ['type' => 'string'],
        ],
        'required' => ['verdict', 'reason'],
        'additionalProperties' => false,
    ];

    public function __construct(private readonly Caller|\Closure $caller) {}

    public function type(): string
    {
        return 'judge';
    }

    public function ports(array $config): array
    {
        return ['pass', 'fail', 'exhausted'];
    }

    public function callsModel(): bool
    {
        return true;
    }

    /** It counts its visits only when it fails: a cycle back through `pass` would never end. */
    public function bounds(): array
    {
        return ['fail'];
    }

    public function problems(array $config): array
    {
        $problems = [];

        if (! is_string($config['rubric'] ?? null) || trim($config['rubric']) === '') {
            $problems[] = 'rubric must be a non-empty string';
        }
        if (array_key_exists('subject', $config) && ! is_string($config['subject'])) {
            $problems[] = 'subject must be a template string';
        }
        if (array_key_exists('retries', $config) && (! is_int($config['retries']) || $config['retries'] < 0 || $config['retries'] > 5)) {
            $problems[] = 'retries must be a whole number from 0 to 5';
        }

        return [...$problems, ...$this->modelProblems($config)];
    }

    /** @return list<array{key: string, label: string, kind: string, help?: string, options?: string|array<int|string, string>, types?: list<string>, none?: string}> */
    public function form(): array
    {
        return [
            ['key' => 'rubric', 'label' => 'Rubric', 'kind' => 'long_text', 'help' => 'The judge\'s instructions, to which the documents of the knowledge are appended. Required.'],
            ['key' => 'subject', 'label' => 'Subject', 'kind' => 'long_text', 'help' => 'The reply to check, a template that is {{ last.text }} when left empty.', 'template' => true, 'default' => self::DEFAULT_SUBJECT],
            ['key' => 'retries', 'label' => 'Retries', 'kind' => 'number', 'help' => 'How many failures go to the fail port before exhausted, from 0 to 5; 1 when left empty.'],
            ['key' => 'feedback_for', 'label' => 'Feedback for the agent', 'kind' => 'node', 'types' => ['agent'], 'none' => 'Nobody', 'help' => 'The agent that gets the reason of a failure as feedback on its next call.'],
            ...ModelFields::form(),
            ['key' => 'knowledge', 'label' => 'Knowledge', 'kind' => 'names', 'help' => 'Knowledge bases whose documents go after the rubric, whole, on every call, in the order they were ticked. Listed here: the bases this version holds, then the library\'s others. A base of the library is copied into the version when it is saved, and left out again when no node names it.', 'options' => 'knowledge'],
        ];
    }

    /** Only the subject is a template (the rubric is sent as it is); it is {{ last.text }} when absent. */
    public function reads(array $config): array
    {
        return self::placeholders($config['subject'] ?? null, self::DEFAULT_SUBJECT);
    }

    public function gives(array $config): ?array
    {
        return [
            ['path' => 'verdict', 'type' => 'string'],
            ['path' => 'reason', 'type' => 'string'],
            ['path' => 'attempt', 'type' => 'integer'],
        ];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $subject = Template::render($config['subject'] ?? self::DEFAULT_SUBJECT, $context);

        $prompt = "The input's text:\n".Template::render('{{ input.text }}', $context)."\n\nThe reply to check:\n{$subject}";
        $context->given(['prompt' => $prompt]);

        $spec = new AgentSpec(
            provider: $config['provider'] ?? null,
            model: $config['model'] ?? null,
            instructions: $this->withKnowledge($config['rubric'], $config, $context),
            messages: [],
            prompt: $prompt,
            schema: self::SCHEMA,
            maxTokens: isset($config['max_tokens']) ? (int) $config['max_tokens'] : null,
            maxSteps: 1,
            options: $config['options'] ?? [],
            timeout: $this->timeout($config, $context),
            temperature: $this->temperature($config),
        );

        $result = $this->callModel($spec);
        $verdict = $result->structured['verdict'] ?? null;
        if ($verdict !== 'pass' && $verdict !== 'fail') {
            // An opinion not given is never a pass.
            throw new AgentFailed('The judge gave no verdict.', $result->usage, 'structure');
        }
        $reason = (string) ($result->structured['reason'] ?? '');

        $path = 'visits.'.$context->nodeId;
        $attempt = (int) $context->get($path, 0) + 1;
        if ($verdict === 'fail') {
            // Only a fail is counted as a visit: a pass is not an attempt that was used up.
            $context->set($path, $attempt);
        }

        if ($verdict === 'pass') {
            $port = 'pass';
        } elseif ($attempt <= (int) ($config['retries'] ?? 1)) {
            $port = 'fail';
            if (isset($config['feedback_for'])) {
                $context->set('feedback.'.$config['feedback_for'], ['reply' => $subject, 'reason' => $reason]);
            }
        } else {
            $port = 'exhausted';
        }

        return new Outcome($port, ['verdict' => $verdict, 'reason' => $reason, 'attempt' => $attempt], $result->usage);
    }
}
