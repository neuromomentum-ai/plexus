<?php

/*
 * The Anthropic models Plexus brings, with their prices in USD per million tokens: input, output, a cache read and a
 * cache write (the 5-minute one). Taken on 2026-12-06 from Anthropic's first-party API prices as the claude-api skill
 * of Claude Code gives them (its table of current models, cached 2026-11-03, and its notes on caching). A release of
 * Plexus updates this file and its date.
 *
 * Where a model's cache prices are not given by themselves, they follow the rule stated there: a cache read is 0.1 of
 * the input price (0.025 on Fable and Mythos 5.1 and 5.2, 0.05 on Opus 5.5 and Sonnet 5.5) and a 5-minute cache write
 * is 1.25 of it. Haiku 5.5 is priced as for a prompt of 100K tokens or fewer; above that Anthropic charges
 * 0.50 / 2.50.
 *
 * An entry's `efforts` are the values of `output_config.effort` the model takes, taken on 2026-12-08 from Anthropic's
 * API documentation of the effort parameter (https://platform.claude.com/docs/en/build-with-claude/effort); a model
 * without them takes none, or none Plexus knows. A host's `config('plexus.efforts')` entry for the same id wins over
 * them.
 *
 * A host's config('plexus.prices') entry for the same id wins over these, as does a price set in the dashboard.
 *
 * @return list<array{model: string, provider: 'anthropic', input: float, output: float, cache_read: float, cache_write: float, efforts?: list<string>}>
 */
return [
    ['model' => 'claude-fable-5-2', 'provider' => 'anthropic', 'input' => 8.0, 'output' => 40.0, 'cache_read' => 0.2, 'cache_write' => 10.0, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-mythos-5-2', 'provider' => 'anthropic', 'input' => 8.0, 'output' => 40.0, 'cache_read' => 0.2, 'cache_write' => 10.0, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-fable-5-1', 'provider' => 'anthropic', 'input' => 10.0, 'output' => 50.0, 'cache_read' => 0.25, 'cache_write' => 12.5, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-mythos-5-1', 'provider' => 'anthropic', 'input' => 10.0, 'output' => 50.0, 'cache_read' => 0.25, 'cache_write' => 12.5, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-fable-5', 'provider' => 'anthropic', 'input' => 10.0, 'output' => 50.0, 'cache_read' => 1.0, 'cache_write' => 12.5, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-mythos-5', 'provider' => 'anthropic', 'input' => 10.0, 'output' => 50.0, 'cache_read' => 1.0, 'cache_write' => 12.5, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-opus-5-5', 'provider' => 'anthropic', 'input' => 4.0, 'output' => 20.0, 'cache_read' => 0.2, 'cache_write' => 5.0, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-opus-5', 'provider' => 'anthropic', 'input' => 5.0, 'output' => 25.0, 'cache_read' => 0.5, 'cache_write' => 6.25, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-opus-4-8', 'provider' => 'anthropic', 'input' => 5.0, 'output' => 25.0, 'cache_read' => 0.5, 'cache_write' => 6.25, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-opus-4-7', 'provider' => 'anthropic', 'input' => 5.0, 'output' => 25.0, 'cache_read' => 0.5, 'cache_write' => 6.25, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-opus-4-6', 'provider' => 'anthropic', 'input' => 5.0, 'output' => 25.0, 'cache_read' => 0.5, 'cache_write' => 6.25, 'efforts' => ['low', 'medium', 'high', 'max']],
    ['model' => 'claude-sonnet-5-5', 'provider' => 'anthropic', 'input' => 2.0, 'output' => 10.0, 'cache_read' => 0.1, 'cache_write' => 2.5, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-sonnet-5', 'provider' => 'anthropic', 'input' => 2.0, 'output' => 10.0, 'cache_read' => 0.2, 'cache_write' => 2.5, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-sonnet-4-6', 'provider' => 'anthropic', 'input' => 3.0, 'output' => 15.0, 'cache_read' => 0.3, 'cache_write' => 3.75, 'efforts' => ['low', 'medium', 'high', 'max']],
    ['model' => 'claude-haiku-5-5', 'provider' => 'anthropic', 'input' => 0.1, 'output' => 0.5, 'cache_read' => 0.01, 'cache_write' => 0.125, 'efforts' => ['low', 'medium', 'high', 'xhigh', 'max']],
    ['model' => 'claude-haiku-4-5', 'provider' => 'anthropic', 'input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25],
];
