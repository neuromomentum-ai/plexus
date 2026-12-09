<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Exceptions\CannotBeDrafted;
use NeuroMomentum\Plexus\Exceptions\SourceUnreadable;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Sources;

/** A version drafted again with the documents its sources give now: the one press of the dashboard that asks a source. */
class DocumentsController
{
    use FindsVersions;

    public const NOTHING_NEW = 'The sources give nothing new: no version was made.';

    public const NOTHING_NEW_LIBRARY = 'The library holds nothing new: no version was made.';

    public const NOTHING_NEW_BOTH = 'The sources and the library give nothing new: no version was made.';

    /**
     * Drafts the version through {@see Version::draftWithCurrentDocuments()}, answered as
     * a save from the canvas is: 201 with the version made, 200 with the version the flow already holds of that
     * content and why nothing was made, 409 when a source cannot be read, this application cannot run the version, or
     * the version can be run and the rules of a draft refuse what it holds ({@see CannotBeDrafted}, which says why).
     * The body is JSON, as every write of the dashboard, and is not read.
     */
    public function store(Request $request, Registry $registry, string $id): JsonResponse
    {
        if (! $request->isJson()) {
            return response()->json(['message' => 'The body must be JSON.'], 415);
        }

        $version = $this->find($id, with: false);
        if ($version === null) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        try {
            $sources = new Sources($registry, fresh: true);
            $library = new KnowledgeLibrary;
            $draft = $version->draftWithCurrentDocuments($sources, Actor::of($request), $library);
        } catch (InvalidGraph) {
            return response()->json(['message' => "This application cannot run version {$version->number}, so no draft can be made of it here."], 409);
        } catch (CannotBeDrafted|SourceUnreadable $refused) {
            return response()->json(['message' => $refused->getMessage()], 409);
        } catch (UniqueConstraintViolationException) {
            // Another save took the number (or the content) between this one's reading and its insert; the
            // transaction is rolled back, and pressing again finds what the other made.
            return response()->json(['message' => 'Another version was saved at the same moment: press again.'], 409);
        }

        $created = $draft->wasRecentlyCreated;
        $answer = [
            'version' => ['id' => $draft->getKey(), 'number' => $draft->number, 'hash' => $draft->hash, 'state' => $draft->state],
            'created' => $created,
        ];
        if (! $created) {
            $answer['notes'] = [$draft->is($version)
                ? self::nothingNew($version)
                : "Version {$draft->number} already holds the documents ".Version::asNow(
                    count($version->documentsAgainst($sources)['behind']),
                    $version->againstLibrary($library)['behind'] !== [],
                ).': no version was made.'];
        }

        return response()->json($answer, $created ? 201 : 200);
    }

    /** The sentence for a version that holds nothing to draft: it names the kinds of base the version holds. */
    private static function nothingNew(Version $version): string
    {
        $held = is_array($version->knowledge) ? $version->knowledge : [];
        $library = array_filter($held, Version::fromLibrary(...)) !== [];
        $sources = array_filter($held, fn ($base) => is_array($base) && is_string($base['source'] ?? null) && $base['source'] !== '') !== [];

        return match (true) {
            $library && $sources => self::NOTHING_NEW_BOTH,
            $library => self::NOTHING_NEW_LIBRARY,
            default => self::NOTHING_NEW,
        };
    }
}
