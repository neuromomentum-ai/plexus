<?php

namespace NeuroMomentum\Plexus\Console;

use RuntimeException;

/** Thrown out of the transaction of an example's import, which undoes it, where another process made the flow. */
final class FlowMadeMeanwhile extends RuntimeException {}
