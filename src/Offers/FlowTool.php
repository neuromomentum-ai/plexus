<?php

namespace NeuroMomentum\Plexus\Offers;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\StartForm;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;

/** An offered flow as a tool: a call asks for a queued run of it, behind the flow's fences, and waits for its end. */
class FlowTool extends Tool
{
    private const NOT_OFFERED = 'The flow is not offered now.';

    public function __construct(
        private readonly Flow $flow,
        private readonly Offer $offer,
        private readonly AgentToken $token,
    ) {}

    public function name(): string
    {
        return $this->offer->name;
    }

    /** The name again: laravel/mcp would show every flow under the name of this class. */
    public function title(): string
    {
        return $this->offer->name;
    }

    public function description(): string
    {
        return $this->offer->text;
    }

    public function schema(JsonSchema $schema): array
    {
        /** @var ?Version $version */
        $version = $this->flow->loadMissing('activeVersion')->activeVersion;

        return $version === null ? [] : Schema::of($schema, StartForm::rows(self::taken($version)));
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        // Nothing thrown is let out: laravel/mcp gives the agent its message on a host with app.debug on.
        try {
            $run = $this->asked($request->all());
        } catch (InputDoesNotFit $misfit) {
            return Response::error($misfit->getMessage());
        } catch (\Throwable $thrown) {
            report($thrown);

            return Response::error(RunNow::NOT_ASKED);
        }
        if (is_string($run)) {
            return Response::error($run);
        }

        // The run is started: whatever fails from here on, the agent is told of it and does not start another.
        try {
            app(Calls::class)->record($this->token, $run);
        } catch (\Throwable $thrown) {
            report($thrown);
        }

        try {
            return Answer::after($run, $this->token);
        } catch (\Throwable $thrown) {
            report($thrown);

            return Answer::underWay($run);
        }
    }

    /** The run the arguments started, or the sentence of why none was. */
    private function asked(array $arguments): Run|string
    {
        // Read again: the offer or the version may be gone since the list was made.
        $flow = Flow::query()->find($this->flow->getKey());
        /** @var ?Version $version */
        $version = $flow?->activeVersion;
        if ($version === null || Offer::of($flow) === null) {
            return self::NOT_OFFERED;
        }
        if (! Worker::works(RunQueued::class)) {
            return QueuedRuns::INSIDE;
        }

        $taken = self::taken($version);
        StartForm::check($taken, $arguments);
        $input = StartForm::input($taken, $arguments);
        $run = app(QueuedRuns::class)->ask($flow, $input, StartedBy::MCP, Tokens::caller($this->token->name));

        return $run->exists ? $run : Refusal::answerFor($run)['message'];
    }

    /** @return array<string, mixed> */
    private static function taken(Version $version): array
    {
        return InputFields::taken($version, app(Registry::class));
    }
}
