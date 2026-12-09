<?php

ini_set('display_errors', 'stderr');

/*
 * Another process, for the test of two settles at once: in a transaction of its own it holds a version's row, ends a
 * running evaluation as failed two seconds later, and commits. It speaks on its standard output: "locked" once it
 * holds the row.
 *
 * php another-settle.php <connection as JSON> <version id> <evaluation id>
 */
[$_, $connection, $version, $evaluation] = $argv;
$connection = json_decode($connection, true);

$pdo = new PDO("mysql:host={$connection['host']};port={$connection['port']};dbname={$connection['database']}", $connection['username'], $connection['password']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pdo->beginTransaction();
$pdo->prepare('select id from plexus_versions where id = ? for update')->execute([$version]);
fwrite(STDOUT, "locked\n");
fflush(STDOUT);

sleep(2);
$pdo->prepare("update plexus_evaluations set status = 'failed', finished_at = date_add(utc_timestamp(), interval 1 hour) where id = ?")->execute([$evaluation]);
$pdo->commit();
