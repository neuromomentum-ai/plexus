<?php

ini_set('display_errors', 'stderr');

/*
 * Another process that closes a deadlock, on MariaDB or MySQL: it changes every row of `probe` but the first, says
 * "holds" on its standard output, and then asks for the first row. It changes the more rows, so the server ends the
 * other transaction.
 *
 * php another-deadlock.php <connection as JSON>
 */
$connection = json_decode($argv[1], true);
$pdo = new PDO("mysql:host={$connection['host']};port={$connection['port']};dbname={$connection['database']}", $connection['username'], $connection['password']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pdo->beginTransaction();
// Read by its key: MariaDB may choose to scan the table, which would lock the first row too and wait before "holds".
$pdo->exec('update probe force index (primary) set n = 2 where id > 1');
fwrite(STDOUT, "holds\n");
fflush(STDOUT);
$pdo->exec('update probe set n = 2 where id = 1');
$pdo->rollBack();
