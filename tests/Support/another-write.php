<?php

ini_set('display_errors', 'stderr');

/*
 * Another process, for the tests of a write that waits for a row while another session commits: in a transaction of
 * its own it runs its holds (statements that take rows, as `select … for update`), says how many rows each matched,
 * waits, runs its writes and commits, on MariaDB, MySQL or PostgreSQL. It speaks on its standard output: "held" and each hold's row count, as
 * "held 1 1", once it holds. A hold that matched no row shows there at once.
 *
 * php another-write.php <connection as JSON> <seconds to wait> <holds as JSON> <writes as JSON>
 *
 * Holds and writes are each a list of [sql, [bindings…]]. Every value goes in as a binding.
 */
[$_, $connection, $seconds, $holds, $writes] = $argv;
$connection = json_decode($connection, true);

$server = $connection['driver'] === 'pgsql' ? 'pgsql' : 'mysql';
$pdo = new PDO("{$server}:host={$connection['host']};port={$connection['port']};dbname={$connection['database']}", $connection['username'], $connection['password']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pdo->beginTransaction();
$counts = [];
foreach (json_decode($holds, true) as [$sql, $bindings]) {
    $statement = $pdo->prepare($sql);
    $statement->execute($bindings);
    $counts[] = $statement->rowCount();
}
fwrite(STDOUT, implode(' ', ['held', ...$counts])."\n");
fflush(STDOUT);

sleep((int) $seconds);
foreach (json_decode($writes, true) as [$sql, $bindings]) {
    $pdo->prepare($sql)->execute($bindings);
}
$pdo->commit();
