<?php

namespace NeuroMomentum\Plexus\Exceptions;

/**
 * The evaluator's own refusal of a replay: the evaluation did not end in an error, or the flow's cases are no longer
 * those it played. Its message is a sentence for the one who asked, so a page and a console say it as it is; any other
 * exception met while a replay is prepared is the host's or the database's, and is not worded for anyone.
 */
final class NotReplayable extends \RuntimeException {}
