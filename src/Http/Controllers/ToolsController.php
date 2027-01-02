<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\NotFound;
use NeuroMomentum\Plexus\Dashboard\ToolDetails;
use NeuroMomentum\Plexus\Dashboard\ToolLimitsWriting;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Tools\ToolLimits;

/** The page Tools: every registered tool with its limits, and the save of one tool's, behind configurePlexus. */
class ToolsController
{
    public function __construct(private readonly Registry $registry, private readonly Container $container) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'tools' => $this->tools(),
            'migrated' => ToolLimitsWriting::migrated(),
            'can' => ['configure' => Abilities::allows($request, 'configurePlexus')],
        ]);
    }

    /** Saves the four limits of a tool, from the stamp the page read of it. */
    public function update(Request $request, string $tool, ToolLimitsWriting $writing): JsonResponse
    {
        if (! $this->registry->hasTool($tool)) {
            return NotFound::answer();
        }
        $body = JsonBody::object($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        if (mb_strlen($tool) > Lengths::LINE) {
            return response()->json(['message' => ToolLimitsWriting::LONG_NAME], 422);
        }
        if (! ToolLimitsWriting::migrated()) {
            return response()->json(['message' => ToolLimitsWriting::UNMIGRATED], 503);
        }
        $problems = ToolLimitsWriting::problems($body);
        if ($problems !== []) {
            return response()->json(['message' => ToolLimitsWriting::UNSOUND, 'problems' => (object) $problems], 422);
        }

        [$status, $answer] = $writing->save($tool, $body);
        if ($status === 200) {
            $answer['tool'] = array_column($this->tools(), null, 'name')[$tool];
        }

        return response()->json($answer, $status);
    }

    /** @return list<array<string, mixed>> */
    private function tools(): array
    {
        $rows = app(ToolLimits::class)->all();

        return array_map(
            fn (array $tool) => $tool + ['stamp' => ToolLimitsWriting::stamp($tool['name'], $rows[$tool['name']] ?? null)],
            ToolDetails::all($this->registry, $this->container, new Library),
        );
    }
}
