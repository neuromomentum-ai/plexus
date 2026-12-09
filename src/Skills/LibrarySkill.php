<?php

namespace NeuroMomentum\Plexus\Skills;

/**
 * A skill as the library answers it: from the database or from a SKILL.md, with what keeps it from being used, if
 * anything, and whether a file of its name hides it.
 */
final class LibrarySkill
{
    /**
     * @param  list<string>  $tools  the names of the registered tools the skill brings
     * @param  'database'|'files'  $origin
     * @param  ?string  $problem  why the skill cannot be given to an agent; null when it can
     * @param  bool  $hidden  a database skill whose name a file has: it can only be deleted
     * @param  ?string  $author  whoever saved it last; null for a file
     * @param  ?string  $savedAt  when it was saved last, ISO 8601 in UTC; null for a file
     * @param  ?int  $id  the row's primary key; null for a file. With the time it tells a row from one made again under its name
     * @param  ?string  $path  the SKILL.md read, under the configured directory as written (not resolved); null for a database skill
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly string $instructions,
        public readonly array $tools,
        public readonly string $origin,
        public readonly ?string $problem = null,
        public readonly bool $hidden = false,
        public readonly ?string $author = null,
        public readonly ?string $savedAt = null,
        public readonly ?string $path = null,
        public readonly ?int $id = null,
    ) {}

    /** @return array{description: string, instructions: string, tools: list<string>} what a version holds of it */
    public function copy(): array
    {
        return ['description' => $this->description, 'instructions' => $this->instructions, 'tools' => $this->tools];
    }
}
