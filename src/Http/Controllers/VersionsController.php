<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\Difference;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\NotFound;
use NeuroMomentum\Plexus\Dashboard\Resources\CallersResource;
use NeuroMomentum\Plexus\Dashboard\Resources\VersionResource;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Exceptions\CannotActivate;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;

/** A version with its graph, for the dashboard, and where its nodes sit: the one thing here that writes. */
class VersionsController
{
    use FindsVersions;

    /** How far from the origin a position may be, after rounding. */
    private const BOUND = 1000000;

    public function show(Request $request, string $id, VersionResource $resource): JsonResponse
    {
        $version = $this->find($id);

        return $version === null
            ? NotFound::answer()
            : response()->json(['version' => $resource->detail($version, $request)]);
    }

    /** What a press of "Run version N" would meet and what that version takes, for one who may press it. */
    public function run(Request $request, string $id, RunNow $runNow): JsonResponse
    {
        $version = $this->find($id);
        $flow = $version?->flow;

        return $flow === null
            ? NotFound::answer()
            : response()->json($runNow->read($flow, Actor::shown($request), $version));
    }

    /**
     * What differs between version `{other}` (from) and version `{id}` (to) of one flow, as stored. Three queries
     * whatever the graphs' size: the two versions and the flow. Encoded here, not by response()->json(), because a
     * stored value may be nested as deep as stored JSON goes (512) and the envelope adds to that.
     */
    public function compare(string $id, string $other): Response|JsonResponse
    {
        $to = $this->find($id, with: false);
        $from = $this->find($other, with: false);
        if ($to === null || $from === null) {
            return NotFound::answer();
        }
        if ($to->flow_id !== $from->flow_id) {
            return $this->refuse('The two versions are of different flows.');
        }

        $flow = Flow::query()->find($to->flow_id);

        $comparison = [
            'from' => ['id' => $from->getKey(), 'number' => $from->number, 'hash' => $from->hash],
            'to' => ['id' => $to->getKey(), 'number' => $to->number, 'hash' => $to->hash],
            'flow' => ['slug' => $flow?->slug, 'name' => $flow?->name],
            // The net under the comparison: whatever it reads, two versions are one content only when their hashes are.
            'identical' => is_string($from->hash) && $from->hash === $to->hash,
        ] + Difference::between($from, $to);

        $json = json_encode(['comparison' => $comparison], JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR, 2048);

        return response($json, 200, ['Content-Type' => 'application/json']);
    }

    /**
     * The flow file of a version, as `plexus:export` writes it. Reading only: the export reads the version, its
     * flow's cases and the latest counting evaluation, and settles nothing.
     */
    public function export(string $id, Plexus $plexus): Response|JsonResponse
    {
        $version = $this->find($id);
        if ($version === null) {
            return NotFound::answer();
        }

        try {
            if ($version->flow === null) {
                return $this->cannotExport('its flow is gone');
            }
            $file = $plexus->export($version);
            $json = json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR, 2048);
        } catch (InvalidGraph|InvalidCases $error) {
            return $this->cannotExport($error->problems()[0] ?? $error->getMessage());
        } catch (\TypeError|\ErrorException|\ValueError|\JsonException $error) {
            // What a stored row of an odd shape raises on this path, answered and reported too: it may be a real fault
            // all the same. The engine's own refusals above are answers, not faults. A database fault or any other
            // error is not about the row, so it propagates to the host's handler.
            report($error);

            return $this->cannotExport('what is stored of it cannot be read as a flow');
        }
        // The engine limits a slug to lower-case letters, digits and hyphens; a stored row is not trusted to keep to it.
        $slug = preg_replace('/[^a-z0-9-]/', '', (string) $version->flow->slug);

        return response($json, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="'.$slug.'-version-'.(int) $version->number.'.json"',
        ]);
    }

    /**
     * Replaces the version's layout with exactly the positions given, each rounded to a whole number. What is
     * checked against is the one stored graph already loaded, so a version this application cannot run is placed too.
     */
    public function layout(Request $request, string $id): JsonResponse
    {
        $version = $this->find($id, with: false);
        if ($version === null) {
            return NotFound::answer();
        }

        // The dashboard sends JSON; a body sent as anything else is not read as JSON whatever it holds.
        if (($notJson = JsonBody::unlessJson($request)) !== null) {
            return $notJson;
        }

        $given = $this->given($request->getContent());
        if ($given === null) {
            return $this->refuse('positions must be an object of node ids.');
        }

        $given = $this->sortedById($given);

        $nodes = is_array($version->graph) && is_array($version->graph['nodes'] ?? null) ? $version->graph['nodes'] : [];
        $ids = [];
        foreach ($nodes as $node) {
            if (is_array($node) && is_string($node['id'] ?? null)) {
                $ids[$node['id']] = true;
            }
        }

        foreach ($given as $key => $position) {
            if (! isset($ids[(string) $key])) {
                return $this->refuse("{$key} is not a node of this version.");
            }
        }

        $rounded = [];
        foreach ($given as $key => $position) {
            $coordinates = $this->coordinates($position);
            if ($coordinates === null) {
                return $this->refuse("The position of {$key} must be two numbers.");
            }
            $rounded[(string) $key] = $coordinates;
        }

        foreach ($rounded as $coordinates) {
            if (abs($coordinates[0]) > self::BOUND || abs($coordinates[1]) > self::BOUND) {
                return $this->refuse('A position must be within 1,000,000 of the origin.');
            }
        }

        $layout = [];
        foreach ($rounded as $key => [$x, $y]) {
            $layout[$key] = ['x' => (int) $x, 'y' => (int) $y];
        }

        // A layout is where nodes sit on the page, not a change of the version: its date stays.
        $version->timestamps = false;
        $version->update(['layout' => $layout]);

        return response()->json(['positions' => (object) $version->positions()]);
    }

    /**
     * Makes the version the one its flow runs, by the one rule `plexus:activate` asks, and answers in the order the
     * command says it. The body is JSON, as every write of the dashboard, and is not read.
     */
    public function activate(Request $request, string $id, VersionResource $resource, CallersResource $callers): JsonResponse
    {
        $version = $this->versionToWrite($request, $id);
        if ($version instanceof JsonResponse) {
            return $version;
        }

        $before = Flow::query()->whereKey($version->flow_id)->value('active_version_id');

        try {
            $version->activate();
        } catch (CannotActivate $error) {
            return response()->json(['message' => $error->getMessage(), 'notes' => $this->settled($version)], 409);
        } catch (InvalidGraph $error) {
            // The stored graph does not validate here: a node type, tool or guard it names is not registered.
            return response()->json([
                'message' => "This application cannot run version {$version->number}, so it cannot be activated here.",
                'problems' => $error->problems(),
                'notes' => $this->settled($version),
            ], 409);
        }

        $flow = Flow::query()->findOrFail($version->flow_id);
        $was = $before === null || (int) $before === (int) $version->getKey() ? null : Version::query()->find($before);

        $notes = $this->settled($version);
        $replaced = Evaluation::replacedSetLine($version, $flow->cases_hash);
        if ($replaced !== null) {
            $notes[] = $replaced;
        }
        $overruled = $version->passedBy()?->overruledLine();
        if ($overruled !== null) {
            $notes[] = $overruled;
        }

        return response()->json([
            'version' => ['id' => $version->getKey(), 'number' => $version->number, 'state' => $version->state, 'documents' => $resource->documents($version)],
            'flow' => [
                'slug' => $flow->slug,
                'name' => $flow->name,
                'active_version' => $resource->active($version),
            ],
            'retired' => $was === null ? null : ['id' => $was->getKey(), 'number' => $was->number],
            'callers' => $callers->besides($flow, $version),
            'notes' => $notes,
        ]);
    }

    /**
     * What asking the rule changed about the version's mark, as a list of one line or none: it is said whether the
     * request went on or was refused, since the rule settles the mark before it answers.
     *
     * @return list<string>
     */
    private function settled(Version $version): array
    {
        return $version->reconciled === null ? [] : [$version->reconciled];
    }

    /**
     * The `positions` of the body, as an array by node id; null unless the body is a JSON object whose `positions`
     * is one too. The body is decoded to objects, not arrays, because PHP reads an empty `{}` and an empty `[]` alike
     * as `[]`: only an object is accepted.
     *
     * @return array<int|string, mixed>|null
     */
    private function given(string $content): ?array
    {
        $body = json_decode($content);
        if (! $body instanceof \stdClass || ! ($body->positions ?? null) instanceof \stdClass) {
            return null;
        }

        return get_object_vars($body->positions);
    }

    /**
     * A position's two coordinates, rounded; null unless it is an object whose x and y are each a finite int or float
     * (a numeric string is not one here: what the dashboard writes is strict).
     *
     * @return array{0: float, 1: float}|null
     */
    private function coordinates(mixed $position): ?array
    {
        if (! $position instanceof \stdClass) {
            return null;
        }

        $out = [];
        foreach (['x', 'y'] as $axis) {
            $value = $position->{$axis} ?? null;
            if (! (is_int($value) || is_float($value)) || ! is_finite($value)) {
                return null;
            }
            $out[] = round($value);
        }

        return $out;
    }

    /** strcmp, not <=>: numeric ids would compare as numbers. */
    private function sortedById(array $positions): array
    {
        uksort($positions, fn ($a, $b) => strcmp((string) $a, (string) $b));

        return $positions;
    }

    private function cannotExport(string $problem): JsonResponse
    {
        return response()->json(['message' => "This application cannot export this version: {$problem}"], 422);
    }
}
