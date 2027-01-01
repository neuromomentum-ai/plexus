<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;

class JudgeNode extends Node
{
    use CallsTheModel;

    /** The failures that go to `fail` when the node says no number. */
    public const int USUAL_RETRIES = 1;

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

    public function says(): ?string
    {
        return 'Asks a model whether a reply meets your rubric. '
            .'The run leaves by pass or by fail, and by exhausted when the reply failed too many times.';
    }

    public function sections(): array
    {
        return [
            ['name' => 'checks', 'title' => 'What it checks',
                'says' => 'The rubric a reply is checked by, and the reply itself.'],
            ['name' => 'reply', 'title' => 'When the reply fails',
                'says' => 'How many times a failed reply goes back, and who is told why.'],
            ModelFields::section('Which model judges, how long its answer may be and how long it may take.'),
            ModelFields::knowledgeSection('Documents the judge reads with its rubric.'),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function form(): array
    {
        return [...self::checks(), ...self::reply(), ...ModelFields::form(), ModelFields::knowledgeField('knowledge')];
    }

    /** @return list<array<string, mixed>> */
    private static function checks(): array
    {
        return [
            ['key' => 'rubric', 'label' => 'Rubric', 'kind' => 'long_text',
                'help' => 'What a good reply looks like. '
                    .'The judge reads the reply against this and answers pass or fail, with its reason. Required.',
                'section' => 'checks'],
            ['key' => 'subject', 'label' => 'Subject', 'kind' => 'long_text',
                'help' => 'The reply the judge reads. Leave it empty to check the text of the step before. '
                    .'Write a text of your own to check something else.',
                'template' => true, 'default' => self::DEFAULT_SUBJECT, 'section' => 'checks'],
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function reply(): array
    {
        return [
            ['key' => 'retries', 'label' => 'Retries', 'kind' => 'number',
                'help' => 'How many times a failed reply leaves by the port fail, to be written again, '
                    .'before the run leaves by exhausted. From 0 to 5. Left empty it is '.self::USUAL_RETRIES.'.',
                'section' => 'reply', 'when_empty' => self::USUAL_RETRIES],
            ['key' => 'feedback_for', 'label' => 'Feedback for the agent', 'kind' => 'node',
                'help' => 'The agent that is told why its reply failed. '
                    .'It reads the judge\'s reason on its next call and can mend the reply.',
                'types' => ['agent'], 'none' => 'Nobody', 'section' => 'reply'],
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

        $spec = $this->answerSpec($config, $context, $config['rubric'], [], $prompt, self::SCHEMA);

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
        } elseif ($attempt <= (int) ($config['retries'] ?? self::USUAL_RETRIES)) {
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
