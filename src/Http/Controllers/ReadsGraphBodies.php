<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Finite;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\Resources\SkillResource;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\NodeProblems;
use NeuroMomentum\Plexus\Graph\Pieces;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Versions\Pins;

/** What the endpoints that take a graph in a JSON body have in common: reading the body and judging the graph in it. */
trait ReadsGraphBodies
{
    use FindsVersions;

    /** How deep the body may nest: the answer nests as deep as the body does, and wraps it in a few levels of its own. */
    private const DEPTH = 256;

    /**
     * The body as an object and its `graph` as an array, or the refusal to answer: 415 for a body not sent as JSON,
     * 422 for a `graph` that is not an object, or that holds a number that is not finite (`1e999` is read as INF, which
     * an answer could not be encoded with).
     *
     * @return JsonResponse|array{0: \stdClass, 1: array<string, mixed>}
     */
    private function readGraphBody(Request $request): JsonResponse|array
    {
        if (($notJson = $this->refuseUnlessJson($request)) !== null) {
            return $notJson;
        }

        $content = $request->getContent();
        // Decoded to objects to tell `{}` from `[]` at the top, then to arrays, which is what the engine is handed.
        $body = json_decode($content, false, self::DEPTH);
        if (! $body instanceof \stdClass || ! ($body->graph ?? null) instanceof \stdClass) {
            return $this->refuse('graph must be an object.');
        }
        $graph = json_decode($content, true, self::DEPTH)['graph'];
        if (! Finite::holds($graph)) {
            return $this->refuse('A number in the graph is not finite.');
        }

        return [$body, $graph];
    }

    /**
     * The body of an endpoint that takes no graph, as an object: the refusal to answer when it was not sent as JSON
     * (415), or is not a JSON object (422, with the sentence the endpoint gives).
     */
    private function readObjectBody(Request $request, string $sentence): JsonResponse|\stdClass
    {
        if (($notJson = $this->refuseUnlessJson($request)) !== null) {
            return $notJson;
        }

        $body = json_decode($request->getContent(), false, self::DEPTH);

        return $body instanceof \stdClass ? $body : $this->refuse($sentence);
    }

    /**
     * What a run does not ask of the graph: each node's gone pieces by its id, as Pieces words them, then a trigger's
     * `input` list's, and, with the version edited from, the graph's sentence for a case set whose judge is shown a
     * node not there. `cases` is that version's case set; null with no version or set, or where it cannot be read.
     *
     * @return array{
     *     nodes: array<int|string, list<string>>,
     *     graph: list<string>,
     *     pieces: array{gives: array, states: array, gone: array},
     *     cases: ?CaseSet,
     * }
     */
    private function unread(array $graph, Registry $registry, ?Version $from): array
    {
        $pieces = (new Pieces($registry, SkillResource::toolDescriptions($registry, app())->arguments(...), app(Pins::class)->returns(null)))->of($graph);
        $found = ['nodes' => NodeProblems::merged($pieces['gone'], Graph::inputProblems($graph)), 'graph' => [], 'pieces' => $pieces, 'cases' => null];

        [$set, $problems] = $from?->flow?->caseSetOrProblems($registry) ?? [null, null];
        if ($problems !== null) {
            return $found;
        }
        $found['cases'] = $set;
        $asked = $set?->judge()['asked'] ?? null;

        if (is_string($asked) && preg_match('/^nodes\.([^.]+)(\..*)?$/s', $asked, $path) === 1) {
            $held = [];
            foreach (is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $node) {
                if (is_array($node) && is_string($node['id'] ?? null)) {
                    $held[$node['id']] = true;
                }
            }
            if (! isset($held[$path[1]])) {
                $found['graph'][] = "The cases' judge is shown {$asked}, and the graph has no node {$path[1]}.";
            }
        }

        return $found;
    }

    /** The dashboard sends JSON; a body sent as anything else is not read as JSON whatever it holds. */
    private function refuseUnlessJson(Request $request): ?JsonResponse
    {
        return $request->isJson() ? null : JsonBody::notJson();
    }
}
