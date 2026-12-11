<?php

namespace NeuroMomentum\Plexus\Versions;

/**
 * The words a version's `state` column holds. They are stored and read by hosts as strings, so they never change.
 */
final class VersionState
{
    public const string DRAFT = 'draft';

    public const string PASSED = 'passed';

    public const string ACTIVE = 'active';

    public const string RETIRED = 'retired';
}
