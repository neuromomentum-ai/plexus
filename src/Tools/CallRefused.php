<?php

namespace NeuroMomentum\Plexus\Tools;

/** A tool step's call that is not made: its run has made the most the tool's limit allows, or its limits could not be read. */
final class CallRefused extends \UnexpectedValueException {}
