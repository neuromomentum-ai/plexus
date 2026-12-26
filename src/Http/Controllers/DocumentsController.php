<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Sources;

/** A version drafted again with the documents its sources give now: the one press of the dashboard that asks a source. */
class DocumentsController
{
    use DraftsStoredVersions;

    public const NOTHING_NEW = 'The sources give nothing new: no version was made.';

    public const NOTHING_NEW_LIBRARY = 'The library holds nothing new: no version was made.';

    public const NOTHING_NEW_BOTH = 'The sources and the library give nothing new: no version was made.';

    /**
     * Drafts the version through {@see Version::draftWithCurrentDocuments()}: refused when a source cannot be read or
     * the draft cannot be made, with the reason.
     */
    public function store(Request $request, Registry $registry, string $id): JsonResponse
    {
        $sources = new Sources($registry, fresh: true);
        $library = new KnowledgeLibrary;

        return $this->draftOf(
            $request,
            $id,
            fn (Version $version) => $version->draftWithCurrentDocuments($sources, Actor::of($request), $library),
            fn (\RuntimeException $refused, Version $version) => $refused instanceof InvalidGraph
                ? "This application cannot run version {$version->number}, so no draft can be made of it here."
                : $refused->getMessage(),
            fn (Version $draft, Version $version) => $draft->is($version)
                ? self::nothingNew($version)
                : "Version {$draft->number} already holds the documents ".Version::asNow(
                    count($version->documentsAgainst($sources)['behind']),
                    $version->againstLibrary($library)['behind'] !== [],
                ).': no version was made.',
        );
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
