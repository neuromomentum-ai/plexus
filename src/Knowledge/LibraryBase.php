<?php

namespace NeuroMomentum\Plexus\Knowledge;

/** A knowledge base of the library as a list shows it: counted and measured, with no text. */
final readonly class LibraryBase
{
    /**
     * @param  int  $documents  how many documents it holds
     * @param  int  $bytes  the length of their texts together, as stored
     * @param  ?string  $author  who made the save that $savedAt tells of: the author of the document saved last when that is later than the base's own stamp, else the base's; a tie goes to the base's
     * @param  ?string  $savedAt  ISO 8601 in UTC, the later of the base's stamp and its documents'; null when none can be read
     * @param  ?int  $id  the row's primary key: with the stamp it tells a base from one made again under its name
     * @param  ?int  $stamp  the base's own row's stamp, as {@see KnowledgeLibrary::stamp()} reads it: what a rename or a description asks
     * @param  ?int  $latest  the latest of the stamps of the base and its documents ({@see KnowledgeLibrary::latestStamp()}): what a delete asks
     */
    public function __construct(
        public string $name,
        public ?string $description,
        public int $documents,
        public int $bytes,
        public ?string $author,
        public ?string $savedAt,
        public ?int $id = null,
        public ?int $stamp = null,
        public ?int $latest = null,
    ) {}
}
