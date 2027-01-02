<?php

namespace NeuroMomentum\Plexus\Support;

/**
 * The lengths the package limits text to in more than one place, each named once.
 */
final class Lengths
{
    /** The longest note a person writes (an overrule's, a version's, a wait's): 2000 characters. */
    public const int NOTE = 2000;

    /** The longest line a varchar(255) column keeps: 255, in bytes or characters as each place counts. */
    public const int LINE = 255;

    /** The longest key a varchar(191) column keeps (a request's, a record's): 191 characters. */
    public const int KEY = 191;

    /** The most characters of a text a mail holds where no setting says more: 2000. */
    public const int MAILED = 2000;

    /** The most characters of a tool's answer a call of an agent's keeps in its own row: 2000. */
    public const int TOOL_RESULT = 2000;
}
