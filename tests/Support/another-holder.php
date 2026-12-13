<?php

ini_set('display_errors', 'stderr');

/*
 * Another process that holds a lock by name for some seconds and lets it go, on MariaDB, MySQL or PostgreSQL. It speaks
 * on its standard output: "locked 1" once it holds the name.
 *
 * php another-holder.php <connection as JSON> <driver> <name> <seconds>
 */
[$_, $connection, $driver, $name, $seconds] = $argv;
$connection = json_decode($connection, true);

$server = $driver === 'pgsql' ? 'pgsql' : 'mysql';
$pdo = new PDO("{$server}:host={$connection['host']};port={$connection['port']};dbname={$connection['database']}", $connection['username'], $connection['password']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$held = $pdo->prepare($server === 'pgsql' ? 'select 1 from (select pg_advisory_lock(hashtextextended(?, 0))) as held' : 'select GET_LOCK(?, 5)');
$held->execute([$name]);
fwrite(STDOUT, 'locked '.$held->fetchColumn()."\n");
fflush(STDOUT);

// The name goes with the session.
sleep((int) $seconds);
