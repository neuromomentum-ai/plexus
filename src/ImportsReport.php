<?php

namespace NeuroMomentum\Plexus;

use NeuroMomentum\Plexus\Models\Version;

/** The report of an import, taken from what importWith() of the class that uses it answers. */
trait ImportsReport
{
    /**
     * Like import(), and the one line saying why the file's evaluation did not count (null: none carried, or it
     * counted). Then a note for each setting reading a node the graph lacks, and for an existing flow one that the
     * file's settings, and one that the file's cases, differ and were not taken.
     *
     * @return array{0: Version, 1: ?string, 2: list<string>}
     */
    public function importReport(array $file): array
    {
        [$version, $line, $notes] = $this->importWith($file);

        return [$version, $line, $notes];
    }
}
