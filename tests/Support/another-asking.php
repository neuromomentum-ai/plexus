<?php

ini_set('display_errors', 'stderr');

/*
 * Another process, for the tests of two askings at once: it takes a lock by name, stores a done run of the caller `ann`
 * on its own connection and commits it (no transaction), holds the name one second more, and lets go. It speaks on
 * its standard output: "locked 1" once it holds the name.
 *
 * php another-asking.php <connection as JSON> <name> <flow id> <version id>
 */
[$_, $connection, $name, $flow, $version] = $argv;
$connection = json_decode($connection, true);

$pdo = new PDO("mysql:host={$connection['host']};port={$connection['port']};dbname={$connection['database']}", $connection['username'], $connection['password']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$held = $pdo->prepare('select GET_LOCK(?, 5)');
$held->execute([$name]);
fwrite(STDOUT, 'locked '.$held->fetchColumn()."\n");
fflush(STDOUT);

usleep(500_000);
$pdo->prepare("insert into plexus_runs (flow_id, version_id, triggered_by, caller, status, input, started_at) values (?, ?, 'api', 'ann', 'done', '[]', utc_timestamp())")->execute([$flow, $version]);
sleep(1);

$pdo->prepare('select RELEASE_LOCK(?)')->execute([$name]);
