<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PositiveInt;

/**
 * What the nodes that ask a model share, and the evaluation's judge; the using class holds `$caller`, and
 * `$registry` when it reads a history.
 */
trait CallsTheModel
{
    /**
     * The keys both model nodes share, checked for type, so a wrong one is named at import and is not a
     * TypeError in the middle of a run.
     *
     * @return list<string>
     */
    private function modelProblems(array $config): array
    {
        return [...ModelFields::problems($config), ...$this->knowledgeProblems($config)];
    }

    /** @return list<string> */
    private function knowledgeProblems(array $config): array
    {
        if (array_key_exists('knowledge', $config)
            && (! is_array($config['knowledge']) || array_filter($config['knowledge'], fn ($name) => ! is_string($name)) !== [])) {
            return ['knowledge must be a list of names'];
        }

        return [];
    }

    /**
     * The stops a config lists, in the order refused, cut: each is a port of its own. Anything else in the list
     * is left out, since ports() runs on a config whose problems are still being named.
     *
     * @return list<string>
     */
    private function stops(array $config): array
    {
        $stops = $config['stops'] ?? [];

        return is_array($stops) ? array_values(array_filter(['refused', 'cut'], fn ($stop) => in_array($stop, $stops, true))) : [];
    }

    /** @return list<string> */
    private function stopsProblems(array $config): array
    {
        if (! array_key_exists('stops', $config)) {
            return [];
        }
        if (! is_array($config['stops']) || ! array_is_list($config['stops'])) {
            return ['stops must be a list of refused and cut'];
        }

        $problems = [];
        foreach ($config['stops'] as $stop) {
            if (! in_array($stop, ['refused', 'cut'], true)) {
                $problems[] = 'stops may hold only refused and cut, not '.json_encode($stop, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        return $problems;
    }

    /**
     * The way out for a reply the node's own port cannot carry, when the config lists it: a refusal, or a reply
     * cut short by the token limit before it gave what was asked. Its usage goes with it: the call was paid for.
     */
    private function stopped(array $config, AgentResult $result, bool $usable): ?Outcome
    {
        $port = match (true) {
            $result->finish === 'content_filter' => 'refused',
            $result->finish === 'length' && ! $usable => 'cut',
            default => null,
        };

        return $port !== null && in_array($port, $this->stops($config), true)
            ? new Outcome($port, ['text' => '', 'finish' => $result->finish], $result->usage)
            : null;
    }

    /** @return list<string> */
    private function historyProblems(array $config, string $default): array
    {
        $history = $config['history'] ?? $default;
        if ($history !== 'none' && (! is_string($history) || ! $this->registry->hasHistory($history))) {
            return ['history must be none or the name of a registered history builder'];
        }

        return [];
    }

    /** @return list<string> the history builder a node names, unless none; nothing when the name is not a string */
    private function historyUses(array $config, string $default): array
    {
        $history = $config['history'] ?? $default;

        return is_string($history) && $history !== 'none' ? ["history:{$history}"] : [];
    }

    /** The messages before the prompt: none without a thread, or when the node asks for none. */
    private function history(array $config, RunContext $context, string $default): array
    {
        $history = $config['history'] ?? $default;

        return $history === 'none' || $context->thread === null
            ? []
            : $this->registry->resolveHistory($history)($context->thread, $context);
    }

    /** Nothing of the run goes in here: the same version sends the same instructions every time, so a cache can hold them. */
    private function withKnowledge(string $instructions, array $config, RunContext $context): string
    {
        return self::withDocuments($instructions, $context->version?->knowledge ?? [], $config['knowledge'] ?? []);
    }

    /**
     * The instructions followed by every document of the named knowledge bases, in the order named.
     *
     * @param  array<string, array>  $knowledge  a version's knowledge
     * @param  list<string>  $names
     */
    private static function withDocuments(string $instructions, array $knowledge, array $names): string
    {
        foreach ($names as $name) {
            foreach ($knowledge[$name]['documents'] ?? [] as $document) {
                $instructions .= "\n\n=== {$document['name']} ===\n{$document['text']}";
            }
        }

        return $instructions;
    }

    /**
     * Seconds this call may take: the node's own timeout, or the whole seconds left of the run, whichever
     * is smaller, and never under one. Null when neither limits it, so the SDK's own applies.
     */
    private function timeout(array $config, RunContext $context): ?int
    {
        $own = isset($config['timeout']) ? (int) $config['timeout'] : null;
        if ($context->deadline === null) {
            return $own;
        }

        $left = max(1, (int) floor($context->deadline - microtime(true)));

        return $own === null ? $left : min($own, $left);
    }

    /** The temperature the call sends, or none; the catalog is asked only where a number is stored. */
    private function temperature(array $config): ?float
    {
        $stored = $config['temperature'] ?? null;
        if (! is_int($stored) && ! is_float($stored)) {
            return null;
        }

        return app(ModelCatalog::class)->sent($stored, is_string($config['model'] ?? null) ? $config['model'] : null, $config['options'] ?? null);
    }

    /** A call that is one step long and answers by a schema, with the knowledge the config names after the instructions. */
    private function answerSpec(array $config, RunContext $context, string $instructions, array $messages, string $prompt, array $schema): AgentSpec
    {
        return new AgentSpec(
            provider: $config['provider'] ?? null,
            model: $config['model'] ?? null,
            instructions: $this->withKnowledge($instructions, $config, $context),
            messages: $messages,
            prompt: $prompt,
            schema: $schema,
            maxTokens: isset($config['max_tokens']) ? (int) $config['max_tokens'] : null,
            maxSteps: 1,
            options: $config['options'] ?? [],
            timeout: $this->timeout($config, $context),
            temperature: $this->temperature($config),
        );
    }

    /** @throws AgentFailed when what the call would send is over the cap, or when the call ended in an error */
    private function callModel(AgentSpec $spec): AgentResult
    {
        $cap = self::promptCap();
        if ($cap !== null && ($bytes = self::promptBytes($spec)) > $cap) {
            // Refused before the caller is asked, so nothing was spent and there is no usage to count.
            throw new AgentFailed('What the model would be sent is '.$bytes.' bytes, more than plexus.max_prompt_bytes ('.$cap.') allows.', null, 'size');
        }

        $result = ($this->caller instanceof \Closure ? ($this->caller)() : $this->caller)->call($spec);

        if ($result->finish === 'error') {
            // The caller puts the provider's message in the text of an error, which is all there is to go on.
            throw new AgentFailed(
                $result->text === '' ? 'The model call ended in an error.' : "The model call ended in an error: {$result->text}",
                $result->usage,
            );
        }

        return $result;
    }

    /**
     * `plexus.max_prompt_bytes` read by {@see PositiveInt::of}, the rule every whole-number option shares: a whole
     * number above zero, a string of its digits (as an environment variable gives it), or a whole float. Anything
     * else is no cap, as null is, so a value set wrongly does not fail every call.
     */
    private static function promptCap(): ?int
    {
        return PositiveInt::of(app(Options::class)->get('max_prompt_bytes'));
    }

    /**
     * The bytes of text a call sends: instructions, every message's text, what is re-sent for each loaded skill (as
     * {@see FlowAgent::messages()} sends it) and the prompt; not tools, schema or the skill catalog. A message is read
     * by its keys, so an ArrayObject counts as an array; a missing or odd text counts as a string or nothing.
     */
    private static function promptBytes(AgentSpec $spec): int
    {
        $bytes = strlen($spec->instructions) + strlen($spec->prompt);
        foreach ($spec->messages as $message) {
            if (! is_array($message) && ! $message instanceof \ArrayAccess) {
                continue;
            }
            $text = $message['text'] ?? '';
            $bytes += is_scalar($text) ? strlen((string) $text) : 0;
            if (($message['role'] ?? null) === 'assistant') {
                foreach (FlowAgent::reloads($message, $spec->skills) as $load) {
                    $bytes += strlen($load['text']);
                }
            }
        }

        return $bytes;
    }
}
