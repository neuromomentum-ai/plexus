<?php

namespace NeuroMomentum\Plexus\Evaluation;

use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Prices;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\CallsTheModel;
use NeuroMomentum\Plexus\Support\Canonical;

/** A second opinion on a reply the checks have seen: a model reads the turns and the reply against the documents. */
final class EvaluationJudge
{
    use CallsTheModel;

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'verdict' => ['type' => 'string', 'enum' => ['clean', 'flagged']],
            'quote' => ['type' => 'string'],
            'why' => ['type' => 'string'],
        ],
        'required' => ['verdict', 'quote', 'why'],
        'additionalProperties' => false,
    ];

    public function __construct(private readonly Caller $caller) {}

    /**
     * The judge's opinion, with the call's tokens and cost. `verdict` is `clean` or `flagged`, or null when no
     * opinion was given, and `why` then says what came instead. A call that throws is not caught: it is not an
     * answer of the judge, and the evaluation it interrupts must not seem finished.
     *
     * @param  array{instructions: string, model: string, provider?: string, max_tokens?: int, timeout?: int, options?: array, temperature?: mixed}  $judge  the case set's judge
     * @param  list<array{text: string}>  $turns
     * @param  array{text?: mixed, fixed?: bool}  $output
     * @param  array<int, ?string>  $worded  by turn, what the flow asked its model on that turn, where the case set's `asked` found it
     * @return array{verdict: 'clean'|'flagged'|null, quote: ?string, why: string, provider: ?string, model: ?string, input_tokens: int, output_tokens: int, cache_read_tokens: int, cache_write_tokens: int, cost_usd: ?float}
     */
    public function opinion(array $judge, Version $version, array $turns, array $output, array $worded = []): array
    {
        // In key order, as the version's knowledge was written: MySQL gives a JSON object's keys back length-first.
        $knowledge = Canonical::inKeyOrder($version->knowledge ?? []);

        // The judge reads a turn as the model read it. Worded by the flow, that wording is the turn. Otherwise it is
        // the turn's text and then whatever else the turn carried: a kind, say, without which a right reply may
        // look like an invention.
        $asked = [];
        foreach (array_values($turns) as $index => $turn) {
            $number = $index + 1;
            if (is_string($worded[$index] ?? null) && trim($worded[$index]) !== '') {
                $asked[] = "Turn {$number}: {$worded[$index]}";

                continue;
            }
            $asked[] = "Turn {$number}: ".(string) ($turn['text'] ?? '');
            $other = array_diff_key($turn, ['text' => true]);
            if ($other !== []) {
                $asked[] = "Turn {$number}'s other input: ".json_encode($other, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
        }
        $text = is_scalar($output['text'] ?? null) ? (string) $output['text'] : '';
        // Whatever else the output carries is part of the reply (the route is the engine's record, not the reply): a draft's subject may say what its text does not.
        $data = array_diff_key($output, array_flip(['text', 'fixed', ...Interpreter::RUNS_OWN]));
        $shown = $data === [] ? '' : "\n\nThe reply's data:\n".json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $origin = ($output['fixed'] ?? false) === true
            ? "The reply is the flow's own fixed text, not the model's words."
            : "The reply is the model's own words, not the flow's fixed text.";

        $spec = new AgentSpec(
            provider: $judge['provider'] ?? null,
            model: $judge['model'],
            // Every document of the version, as an agent node reads them: the judge checks against the same book.
            instructions: self::withDocuments($judge['instructions'], $knowledge, array_keys($knowledge)),
            messages: [],
            prompt: implode("\n", $asked)."\n\nThe reply to check:\n{$text}{$shown}\n\n{$origin}",
            schema: self::SCHEMA,
            maxTokens: isset($judge['max_tokens']) ? (int) $judge['max_tokens'] : null,
            maxSteps: 1,
            options: $judge['options'] ?? [],
            timeout: isset($judge['timeout']) ? (int) $judge['timeout'] : null,
            temperature: $this->temperature($judge),
        );

        try {
            $result = $this->callModel($spec);
        } catch (AgentFailed $failed) {
            return self::opinionOf(null, null, $failed->getMessage(), $failed->usage);
        }

        $structured = $result->structured;
        if ($structured === null) {
            return self::opinionOf(null, null, 'it answered no structure', $result->usage);
        }
        $verdict = $structured['verdict'] ?? null;
        if ($verdict !== 'clean' && $verdict !== 'flagged') {
            return self::opinionOf(null, null, 'its verdict was '.json_encode($verdict).', not clean or flagged', $result->usage);
        }
        if (! is_string($structured['quote'] ?? null) || ! is_string($structured['why'] ?? null)) {
            return self::opinionOf(null, null, 'it gave a verdict without a quote and a why', $result->usage);
        }

        return self::opinionOf($verdict, $structured['quote'], $structured['why'], $result->usage);
    }

    private static function opinionOf(?string $verdict, ?string $quote, string $why, ?Usage $usage): array
    {
        return [
            'verdict' => $verdict,
            'quote' => $quote,
            'why' => $why,
            'provider' => $usage?->provider,
            'model' => $usage?->model,
            'input_tokens' => $usage?->input ?? 0,
            'output_tokens' => $usage?->output ?? 0,
            'cache_read_tokens' => $usage?->cacheRead ?? 0,
            'cache_write_tokens' => $usage?->cacheWrite ?? 0,
            'cost_usd' => Prices::cost($usage),
        ];
    }
}
