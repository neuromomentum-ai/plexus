<?php

namespace NeuroMomentum\Plexus\Tools\Feeds;

use RuntimeException;

/** The bytes given are not an RSS 2.0 or Atom 1.0 feed: not XML at all, or XML of another kind. */
class NotAFeed extends RuntimeException {}
