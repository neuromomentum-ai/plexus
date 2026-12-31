# How Plexus sits beside `laravel/ai`

Where Plexus ends and the `laravel/ai` SDK begins. Read it when you replace how a model is called or look for what Plexus relies on in the SDK.

## How it sits beside `laravel/ai`

Plexus does not replace the SDK and does not patch it. Providers, models and keys are configured in `config/ai.php`; a tool is a `laravel/ai` tool; a model call is an agent of the SDK built for the call. In the engine only `src/Agents/LaravelAiCaller.php`, `src/Agents/FlowAgent.php`, `src/Nodes/ToolNode.php` and `src/ToolDescriptions.php` import from `Laravel\Ai\`, and the rest of it talks to a small `Caller` interface that tests replace with a fake, so no test calls a model. The default `Caller` is `LaravelAiCaller`, bound with `bindIf`, so a binding of your own made in a service provider's `register()` (`$this->app->bind(Caller::class, MyCaller::class)`) is the one used.

The address of outside agents is served by `laravel/mcp`, a package of its own. Only `src/Offers/` and the service provider import from `Laravel\Mcp\` (see [Outside agents](../guides/outside-agents.md)).

`docs/laravel-ai-notes.md` records what was read in the SDK (version 1.4.2) and what Plexus relies on: how a tool call is reported, what happens to a JSON Schema on the way to a provider, what the SDK counts as input tokens, and what a failure looks like.
