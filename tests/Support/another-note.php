<?php

ini_set('display_errors', 'stderr');

/*
 * Another process that notes a failed run with the package's own FailureMail::note(), on MariaDB, MySQL or PostgreSQL.
 * It stops for two seconds before its first statement that matches the pattern, and speaks on its standard output: "at"
 * as it stops there, and what the note answered, as JSON, at its end.
 *
 * php another-note.php <connection as JSON> <pattern> <flow id> <run id> <the time in UTC>
 */
require __DIR__.'/../../vendor/autoload.php';

use Carbon\CarbonImmutable;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager;
use NeuroMomentum\Plexus\Models\FailureMail;

[$_, $connection, $pattern, $flow, $run, $time] = $argv;

$capsule = new Manager;
$capsule->getContainer()->instance('config', new Repository([
    'database' => ['connections' => []],
    'plexus' => ['connection' => null],
]));
$capsule->setAsGlobal();
$capsule->getContainer()->setInstance($capsule->getContainer());
$capsule->getDatabaseManager()->setDefaultConnection('default');
$capsule->addConnection(json_decode($connection, true));
$capsule->bootEloquent();

$stopped = false;
$capsule->getConnection()->beforeExecuting(function (string $sql) use ($pattern, &$stopped) {
    if (! $stopped && preg_match($pattern, $sql) === 1) {
        $stopped = true;
        fwrite(STDOUT, "at\n");
        fflush(STDOUT);
        sleep(2);
    }
});

$at = CarbonImmutable::parse($time, 'UTC');
fwrite(STDOUT, json_encode(FailureMail::note((int) $flow, (int) $run, $at, $at))."\n");
