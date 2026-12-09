<?php

namespace NeuroMomentum\Plexus\Exceptions;

/**
 * An overrule, a withdrawal or a foresight of one that the rules refuse, with the sentence that says why as its message:
 * its own type, so that a caller prints this sentence and lets any other error out.
 */
class OverruleRefused extends \RuntimeException {}
