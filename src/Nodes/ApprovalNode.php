<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Runs\WaitAnswer;

class ApprovalNode extends Node implements Waits
{
    public const LIMIT = '3 days';

    public const ROUNDS = 3;

    private const MINIMUM = 3600;

    private const MAXIMUM = 2592000;

    public function type(): string
    {
        return 'approval';
    }

    public function says(): ?string
    {
        return 'Stops the run and asks a person yes or no. '
            .'The run leaves by yes or by no, by none when nobody answered in time, '
            .'and by exhausted when no was said too many times.';
    }

    public function ports(array $config): array
    {
        return ['yes', 'no', 'none', 'exhausted'];
    }

    public function callsModel(): bool
    {
        return false;
    }

    public function bounds(): array
    {
        return ['no'];
    }

    public function problems(array $config): array
    {
        $problems = [];
        foreach (['question' => 'a non-empty string', 'show' => 'a non-empty template string'] as $key => $what) {
            if (! is_string($config[$key] ?? null) || trim($config[$key]) === '') {
                $problems[] = "{$key} must be {$what}";
            }
        }

        $seconds = self::limit($config);
        if ($seconds === null || $seconds < self::MINIMUM || $seconds > self::MAXIMUM) {
            $problems[] = 'limit must be a whole number of hours or days, from 1 hour to 30 days, as "3 days"';
        }

        $rounds = $config['rounds'] ?? null;
        if ($rounds !== null && (! is_int($rounds) || $rounds < 1 || $rounds > 10)) {
            $problems[] = 'rounds must be a whole number from 1 to 10';
        }

        return $problems;
    }

    /**
     * @return list<array{
     *     key: string, label: string, kind: string, help: string, template?: true, units?: list<string>,
     *     types?: list<string>, none?: string, when_empty?: string|int
     * }>
     */
    public function form(): array
    {
        return [
            ['key' => 'question', 'label' => 'Question', 'kind' => 'text',
                'help' => 'What the person is asked, as "Publish this?". '
                    .'It stands in the mail and on the run\'s page. Required.'],
            ['key' => 'show', 'label' => 'Show', 'kind' => 'long_text',
                'help' => 'What the person reads before answering, usually the text of an earlier step. '
                    .'Choose it with Insert a value. Required.',
                'template' => true],
            ['key' => 'limit', 'label' => 'Limit', 'kind' => 'duration',
                'help' => 'How long the run waits for an answer, from 1 hour to 30 days. '
                    .'After that it leaves by the port none. Left empty it is '.self::LIMIT.'.',
                'units' => ['hour', 'day'], 'when_empty' => self::LIMIT],
            ['key' => 'rounds', 'label' => 'Rounds', 'kind' => 'number',
                'help' => 'How many times a no may send the run back to be written again, from 1 to 10, '
                    .'before it leaves by exhausted. Left empty it is '.self::ROUNDS.'.',
                'when_empty' => self::ROUNDS],
            ['key' => 'feedback_for', 'label' => 'Feedback for', 'kind' => 'node',
                'help' => 'The agent that is told why the answer was no. '
                    .'On its next call it reads the text that was turned down and the note the person wrote.',
                'types' => ['agent'], 'none' => 'Nobody'],
        ];
    }

    /** Only what is shown is a template. */
    public function reads(array $config): array
    {
        return self::placeholders($config['show'] ?? null);
    }

    /** What the answer puts out when the run goes on; a note, a person and a time may be left null. */
    public function gives(array $config): ?array
    {
        return [
            ['path' => 'answer', 'type' => 'string'],
            ['path' => 'note', 'type' => 'string'],
            ['path' => 'by', 'type' => 'string'],
            ['path' => 'at', 'type' => 'string'],
            ['path' => 'round', 'type' => 'integer'],
        ];
    }

    /** How many times a no leads back: the config's `rounds`, or 3 when it is absent or null. */
    public static function rounds(array $config): int
    {
        return (int) ($config['rounds'] ?? self::ROUNDS);
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $text = Template::render($config['show'], $context);
        $context->given(['question' => $config['question'], 'shown' => $text]);

        return new Outcome(wait: WaitFor::person($text, now()->addSeconds((int) self::limit($config))));
    }

    public function resume(array $config, RunContext $context, Answer $answer): Outcome
    {
        $port = match ($answer->answer) {
            WaitAnswer::YES => 'yes',
            WaitAnswer::NONE => 'none',
            WaitAnswer::NO => $this->noLeadsBack($config, $context, $answer),
            default => throw new \UnexpectedValueException("An approval cannot go on with the answer {$answer->answer}."),
        };

        return new Outcome($port, [
            'answer' => $answer->answer,
            'note' => $answer->note,
            'by' => $answer->by,
            'at' => $answer->at?->utc()->toIso8601String(),
            'round' => $answer->round,
        ]);
    }

    /** Counts the no; it leads back while the count is within the rounds, and hands the agent its feedback. */
    private function noLeadsBack(array $config, RunContext $context, Answer $answer): string
    {
        $path = 'noes.'.$context->nodeId;
        $noes = (int) $context->get($path, 0) + 1;
        $context->set($path, $noes);
        if ($noes > self::rounds($config)) {
            return 'exhausted';
        }

        if (isset($config['feedback_for'])) {
            $context->set('feedback.'.$config['feedback_for'], ['reply' => Template::render($config['show'], $context), 'reason' => $answer->note]);
        }

        return 'no';
    }

    /** The limit in seconds, 3 days when absent, null or empty; null when it is not a time of hours or days. */
    private static function limit(array $config): ?int
    {
        $limit = $config['limit'] ?? null;

        return Duration::seconds($limit === null || $limit === '' ? self::LIMIT : $limit, ['hour', 'day']);
    }
}
