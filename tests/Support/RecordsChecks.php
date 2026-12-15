<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/** A check that notes the transaction level of Plexus's connection at each call, to tell what is called under a row. */
trait RecordsChecks
{
    /** @var list<int> the transaction level at each call, in order */
    private array $checkLevels = [];

    /** What the check does at its next call, once it has noted the level. */
    private ?Closure $atNextCheck = null;

    /**
     * The set with the check after the others of every case. It holds for any output, so it decides nothing. It is not
     * called where an earlier check answers with a Fatal: compare its calls with another reading's, not a number.
     */
    private function recording(array $set): array
    {
        $this->app->make(Plexus::class)->check('records', function () {
            $this->checkLevels[] = PlexusConfig::db()->transactionLevel();
            [$act, $this->atNextCheck] = [$this->atNextCheck, null];
            if ($act !== null) {
                $act();
            }

            return null;
        });
        foreach ($set['cases'] as $index => $case) {
            $set['cases'][$index]['checks'][] = ['use' => 'records'];
        }

        return $set;
    }

    /** @return list<int> the levels noted while $work is done */
    private function checkLevelsOf(Closure $work): array
    {
        $this->checkLevels = [];
        $work();

        return $this->checkLevels;
    }
}
