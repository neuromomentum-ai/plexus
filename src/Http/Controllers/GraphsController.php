<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\NotFound;
use NeuroMomentum\Plexus\Dashboard\Resources\CallsResource;
use NeuroMomentum\Plexus\Dashboard\Resources\GraphResource;
use NeuroMomentum\Plexus\Graph\FieldChecks;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\NodeProblems;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;

/** A graph that is not stored, for the canvas: what it would be and what is wrong with it. It writes nothing. */
class GraphsController
{
    use ReadsGraphBodies;

    /**
     * Names a graph's problems, node by node, and answers the graph as the canvas draws it. With `from`, knowledge
     * names are the keys a save from that version would hold (no document is read). A skill an agent names is a
     * problem when neither the library nor `from` holds it, or its tool is not registered, as a save would refuse it.
     */
    public function check(Request $request, Registry $registry): JsonResponse
    {
        $read = $this->readGraphBody($request);
        if ($read instanceof JsonResponse) {
            return $read;
        }
        [$body, $graph] = $read;

        $from = null;
        if (property_exists($body, 'from')) {
            $id = is_int($body->from) ? (string) $body->from : $body->from;
            if (! is_string($id) || ! ctype_digit($id)) {
                return $this->refuse("from must be a version's id.");
            }
            $from = $this->find($id, with: false);
            if ($from === null) {
                return NotFound::answer();
            }
        }

        return response()->json($this->answer($graph, $registry, $from));
    }

    /** @return array{graph: array<string, mixed>, problems: list<string>, valid: bool, calls: list<array<string, mixed>>, cases_name: object, cases_judge: ?string} */
    private function answer(array $graph, Registry $registry, ?Version $from): array
    {
        $check = Graph::check($graph, $registry);
        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];

        $problems = NodeProblems::merged([], $check['nodes']);
        // Asked before the pieces are judged: it reads all the called flows together, and the pieces then find them known.
        $judged = Version::subflowsJudged($nodes, $from?->flow);
        $unread = $this->unread($graph, $registry, $from);
        $problems = NodeProblems::merged($problems, $unread['nodes']);
        // What a save asks of the nodes' fields, said while it is typed.
        $problems = NodeProblems::merged($problems, FieldChecks::problems($nodes, $registry));
        if ($from !== null) {
            // The names a save would hold: the version's own, and each library base the nodes name; no text is read for it.
            $held = Version::knowledgeNamesFor($nodes, new KnowledgeLibrary, $from);
            $problems = NodeProblems::merged($problems, Version::unknownKnowledge($nodes, $held));
        }
        $problems = NodeProblems::merged($problems, array_map(fn (array $call) => $call['problems'], $judged));
        // Whenever a node names a skill, with or without `from`: without it there is no copy to fall back on. A graph
        // that names none reads nothing of the library.
        $problems = NodeProblems::merged($problems, Version::copiesFor($nodes, new Library, $from)['problems']);

        $drawn = GraphResource::of($graph, $registry, $unread['pieces']);
        foreach ($drawn['nodes'] as &$node) {
            $node['problems'] = $problems[$node['id']] ?? [];
        }
        unset($node);

        // Valid counts every problem named, also one of a node the canvas does not draw (no usable id, a duplicate).
        $own = [...$check['graph'], ...$unread['graph']];
        $valid = $own === [] && array_filter($problems) === [];

        // The cases of the flow edited from, as unread() read them: none without `from` or where they cannot be read.
        $cases = $unread['cases'];
        $asked = $cases?->judge()['asked'] ?? null;

        return [
            'graph' => $drawn,
            'problems' => $own,
            'valid' => $valid,
            'calls' => app(CallsResource::class)->drafted($graph, $judged),
            // A map is an object in JSON, also when it is empty or its keys are digits.
            'cases_name' => (object) ($cases?->namedNodes() ?? []),
            'cases_judge' => is_string($asked) ? $asked : null,
        ];
    }
}
