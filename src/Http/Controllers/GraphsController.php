<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Resources\GraphResource;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;

/** A graph that is not stored, for the canvas: what it would be and what is wrong with it. It writes nothing. */
class GraphsController
{
    use ReadsGraphBodies;

    /**
     * Names a graph's problems, node by node, and answers the graph as the canvas draws it. With `from`, the
     * knowledge names are the keys of the knowledge a save from that version would hold, a library base the nodes name
     * included (no document is read into the answer). A skill
     * an agent names is a problem when neither the library nor `from` holds it, or when its tool is not registered,
     * as a save would refuse it.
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
                return response()->json(['message' => 'Not found.'], 404);
            }
        }

        return response()->json($this->answer($graph, $registry, $from));
    }

    /** @return array{graph: array<string, mixed>, problems: list<string>, valid: bool} */
    private function answer(array $graph, Registry $registry, ?Version $from): array
    {
        $check = Graph::check($graph, $registry);

        $problems = [];
        foreach ($check['nodes'] as $id => $list) {
            $problems[(string) $id] = $list;
        }
        $unread = $this->unread($graph, $registry, $from);
        foreach ($unread['nodes'] as $id => $list) {
            $problems[(string) $id] = [...($problems[(string) $id] ?? []), ...$list];
        }
        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        if ($from !== null) {
            // The names a save would hold: the version's own, and each library base the nodes name; no text is read for it.
            $held = Version::knowledgeNamesFor($nodes, new KnowledgeLibrary, $from);
            foreach (Version::unknownKnowledge($nodes, $held) as $id => $list) {
                $problems[(string) $id] = [...($problems[(string) $id] ?? []), ...$list];
            }
        }
        // Whenever a node names a skill, with or without `from`: without it there is no copy to fall back on. A graph
        // that names none reads nothing of the library.
        foreach (Version::copiesFor($nodes, new Library, $from)['problems'] as $id => $list) {
            $problems[(string) $id] = [...($problems[(string) $id] ?? []), ...$list];
        }

        $drawn = GraphResource::of($graph, $registry);
        foreach ($drawn['nodes'] as &$node) {
            $node['problems'] = $problems[$node['id']] ?? [];
        }
        unset($node);

        // Valid counts every problem named, also one of a node the canvas does not draw (no usable id, a duplicate).
        $own = [...$check['graph'], ...$unread['graph']];
        $valid = $own === [] && array_filter($problems) === [];

        return ['graph' => $drawn, 'problems' => $own, 'valid' => $valid];
    }
}
