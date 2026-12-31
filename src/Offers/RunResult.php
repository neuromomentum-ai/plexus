<?php

namespace NeuroMomentum\Plexus\Offers;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Models\AgentToken;

/** The tool Plexus adds to the flows': what a run this token started gave, or its status while it is under way. */
class RunResult extends Tool
{
    private const TAKES = [['name' => 'run', 'type' => 'integer', 'required' => true]];

    protected string $name = Offer::RESERVED;

    protected string $title = Offer::RESERVED;

    protected string $description = 'Gives what a run started through this address returned, or its status while it is '
        ."still under way. Takes the run's number.";

    public function __construct(private readonly AgentToken $token) {}

    public function schema(JsonSchema $schema): array
    {
        return Schema::of($schema, self::TAKES);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $misfits = InputFields::misfits(self::TAKES, $request->all());
        if ($misfits !== []) {
            return Response::error(InputFields::sentences($misfits));
        }

        $given = $request->get('run');
        // A number past PHP's integers comes as a float: it is said in its digits, and no run has it.
        $number = is_float($given) ? number_format($given, 0, '', '') : (string) $given;
        $id = filter_var($number, FILTER_VALIDATE_INT);

        try {
            $run = $id === false ? null : app(Calls::class)->startedBy($this->token, $id);

            return $run === null
                ? Response::error("No run {$number} was started with this token.")
                : Answer::after($run, $this->token);
        } catch (\Throwable $thrown) {
            report($thrown);

            return Response::error(Server::FAULT);
        }
    }
}
