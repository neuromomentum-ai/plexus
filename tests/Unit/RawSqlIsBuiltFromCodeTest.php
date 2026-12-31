<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Raw SQL in src/ holds only what the code writes, or values bound with ?, outside the places reviewed. It reads each
 * call where it is made, by the names written there, so it cannot see:
 * - a connection held under another name ($database, $c) or reached through an alias;
 * - a callable held in a variable (call_user_func($f, …), [$q, $name], a callback);
 * - the facades' namespace imported under another name (use …\Facades as F; F\DB::select(…));
 * - a SQL string built in another method and handed to a sink as what looks like a constant;
 * - a sink a host's own code reaches with what Plexus gives it.
 */
class RawSqlIsBuiltFromCodeTest extends TestCase
{
    /**
     * The places whose raw SQL holds more than the code writes, each read and found safe, with how many of its calls
     * do: `file::method` => count.
     */
    private const REVIEWED = [
        // lastTurnSql(): a CASE the code writes over two column names the grammar wraps; the day it is compared with is bound.
        'Dashboard/Resources/ThreadResource.php::bound' => 1,
        // lastTurnSql(), as in bound(); nothing else is put in it.
        'Dashboard/Resources/ThreadResource.php::counted' => 1,
        // $column() and $order: the evaluations' column names the grammar wraps, with desc and asc the code writes.
        'Dashboard/Resources/VersionResource.php::firstOf' => 1,
        // Trigger::words(), the words the code writes for its kinds; MySQL reads each group's last entry alone only with them in the statement.
        'Dashboard/Resources/TriggersResource.php::last' => 1,
        // A cache store's lock (a LockProvider), not SQL.
        'Fences/Breaker.php::count' => 1,
        // The lock clauses its three callers write: a yes or no for MySQL, and for PostgreSQL a literal of the call or none.
        'Support/RowLock.php::of' => 2,
        // $bytes and $id: the copies' name column, cast to binary on MariaDB and MySQL, and their id, both wrapped by the grammar; the names are bound by whereIn.
        'VersionCopies.php::counted' => 3,
    ];

    /** The query builder's and the connection's methods that send their first argument as SQL, unbound. */
    private const RAW = [
        'selectRaw', 'whereRaw', 'orWhereRaw', 'havingRaw', 'orHavingRaw', 'orderByRaw', 'groupByRaw', 'fromRaw', 'raw',
        'statement', 'unprepared', 'affectingStatement', 'selectOne', 'scalar', 'selectFromWriteConnection',
        'selectResultSets', 'cursor', 'fromQuery',
    ];

    /** The methods that send their first argument as SQL when called on a connection, or on the PDO beneath it. */
    private const ON_A_CONNECTION = ['select', 'insert', 'update', 'delete', 'statement', 'selectOne', 'cursor', 'exec', 'query', 'prepare'];

    /** The names a variable or a property that holds a connection, or its PDO, goes by. */
    private const CONNECTIONS = ['connection', 'db', 'conn', 'pdo'];

    /** The calls that answer a connection, or its PDO. */
    private const CONNECTION_CALLS = ['connection', 'db', 'getConnection', 'getPdo', 'getReadPdo'];

    /** The ways the DB facade is named. */
    private const FACADE = ['DB', 'Illuminate\Support\Facades\DB', 'Facades\DB'];

    /** The connection's methods that send SQL when their first argument is a statement; a builder's of the same name take columns. */
    private const STATEMENTS = ['select', 'insert', 'update', 'delete'];

    /** What a first argument that is a statement begins with. */
    private const STATEMENT = '/^\s*(select|insert|update|delete|with|call|set|lock|drop|create|alter)\b/i';

    /** The classes whose import, or whose new instance, puts SQL in a query unchecked. */
    private const EXPRESSIONS = ['Illuminate\Database\Query\Expression', 'Illuminate\Contracts\Database\Query\Expression'];

    // Fails without: every raw SQL fragment in src/ written in the code, or bound with ?, outside the places reviewed.
    public function test_raw_sql_holds_only_what_the_code_writes_outside_the_places_reviewed(): void
    {
        $outside = [];

        foreach ($this->scanned()['findings'] as $finding) {
            if (! isset(self::REVIEWED[$finding['key']])) {
                $outside[] = $finding['at'];
            }
        }

        $this->assertSame([], $outside, "Raw SQL holds a value the code does not write: bind it with ? or add a reviewed entry with its reason.\n".implode("\n", $outside));
    }

    // Fails without: a reviewed entry kept to the count of its calls, so an entry that is stale, or one that grew, fails.
    public function test_each_place_reviewed_holds_as_many_such_calls_as_reviewed(): void
    {
        $scanned = $this->scanned();
        $found = array_fill_keys(array_keys(self::REVIEWED), 0);

        foreach ($scanned['findings'] as $finding) {
            if (isset($found[$finding['key']])) {
                $found[$finding['key']]++;
            }
        }

        // The lock's five statements are seen, so the matcher is not passing for seeing nothing.
        $this->assertSame(5, $scanned['sinks']['Support/Lock.php'] ?? 0);
        $this->assertSame(self::REVIEWED, $found);
    }

    // Fails without: the matcher seeing each spelling of raw SQL built at run time, and none of what is not.
    public function test_the_matcher_finds_raw_sql_built_at_run_time_in_each_spelling_and_nothing_else(): void
    {
        $flagged = [
            '$q->whereRaw("a = {$x}");',
            '$q->whereRaw(\'a = \'.$x);',
            '$q->selectRaw(sprintf(\'%s\', $x));',
            '$q->orderByRaw($request->query(\'sort\'));',
            'DB::raw($x);',
            '\Illuminate\Support\Facades\DB::raw($x);',
            'DB::statement("drop table {$t}");',
            '$connection->select(\'select \'.$x);',
            '$c->selectOne("select {$x}");',
            "\$q\n    ->whereRaw(\n        'a = '\n        .\$x\n    );",
            "\$q->whereRaw(<<<SQL\n    a = {\$x}\n    SQL);",
            'use Illuminate\Database\Query\Expression;',
            'use Illuminate\Support\Facades\DB as D;',
            'new \Illuminate\Database\Query\Expression($x);',
            '$q?->whereRaw($x);',
            '$connection->select($sql);',
            'DB::connection()->select($x);',
            'DB::connection(\'other\')->select("{$x}");',
            '$db->insert($sql, [$id]);',
            '$conn->update($sql);',
            '$this->connection->delete($sql);',
            'PlexusConfig::db()->statement($sql);',
            '$q->{$m}($x);',
            '$q->$m($x);',
            '$q?->$m($x);',
            'call_user_func([$q, \'whereRaw\'], $x);',
            'call_user_func_array(\'DB::raw\', [$x]);',
            'Run::fromQuery($sql);',
            '$q->lock($mode);',
            '$pdo->exec($sql);',
            'DB::connection()->getPdo()->query($x);',
            '$connection->getPdo()->prepare($sql);',
            "use Illuminate\\Support\\Facades;\nFacades\\DB::select(\$x);",
            'class A { public function b(string $x): void { $this->whereRaw($x); } }',
            '$model->getConnection()->select($sql);',
            'class C extends Connection { public function select($query, $bindings = [], $useReadPdo = true) { return parent::select($query, $bindings, $useReadPdo); } }',
        ];

        foreach ($flagged as $code) {
            $this->assertCount(1, $this->scan("<?php\n{$code}\n", 'x.php')['findings'], $code);
        }

        $none = [
            '$q->whereRaw(\'1 = 0\');',
            '$q->whereRaw(\'a = ?\', [$x]);',
            '$q->selectRaw("x = \'".RunStatus::FAILED."\'");',
            '$q->select($cost);',
            '$q->select(\'id\');',
            '$q->cursor();',
            "// \$q->whereRaw(\$x);\n/** DB::raw(\$x) */",
            '$a = \'call whereRaw($x) instead\';',
            'new CronExpression($cron);',
            '$a = $response->raw;',
            'class A { private static function raw(string $x): string { return $x; } public function b(string $x): string { return self::raw($x); } }',
            '$query->select($columns);',
            '$q->lock();',
            '$q->lock(true);',
            '$connection->query();',
            '$model->getConnection()->table(\'plexus_runs\');',
            'class A { private function lock(string $a): string { return $a; } public function b(string $x): string { return $this->lock($x); } }',
        ];

        foreach ($none as $code) {
            $this->assertSame([], $this->scan("<?php\n{$code}\n", 'x.php')['findings'], $code);
        }
    }

    /**
     * Every file of src/ scanned: its raw SQL calls whose first argument holds more than the code writes, and how many
     * raw SQL calls each file makes.
     *
     * @return array{findings: list<array{key: string, at: string}>, sinks: array<string, int>}
     */
    private function scanned(): array
    {
        $src = dirname(__DIR__, 2).'/src';
        $findings = [];
        $sinks = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($src) + 1));
            $scan = $this->scan((string) file_get_contents($file->getPathname()), $relative);
            array_push($findings, ...$scan['findings']);
            $sinks[$relative] = $scan['sinks'];
        }

        usort($findings, fn (array $a, array $b) => strnatcmp($a['at'], $b['at']));

        return ['findings' => $findings, 'sinks' => $sinks];
    }

    /**
     * One file's findings, keyed by the file and the last named function before each: a raw SQL call whose first
     * argument holds more than the code writes, a call of a method named at run time, an import of an expression; and
     * the count of raw SQL calls. A call to a method the file declares is none: that body is scanned itself.
     *
     * @return array{findings: list<array{key: string, at: string}>, sinks: int}
     */
    private function scan(string $code, string $relative): array
    {
        $tokens = $this->tokens($code);
        $own = [];
        foreach ($tokens as $i => $token) {
            if ($token[0] === T_FUNCTION && ($tokens[$i + 1][0] ?? null) === T_STRING) {
                $own[strtolower($tokens[$i + 1][1])] = true;
            }
        }

        $findings = [];
        $sinks = 0;
        $function = '';
        $found = function (int $line) use (&$findings, &$function, $relative) {
            $findings[] = ['key' => $relative.'::'.$function, 'at' => $relative.':'.$line];
        };
        $operators = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON];

        foreach ($tokens as $i => [$id, $text, $line]) {
            if ($id === T_FUNCTION && ($tokens[$i + 1][0] ?? null) === T_STRING) {
                $function = $tokens[$i + 1][1];

                continue;
            }

            if ($id === T_USE && $this->importsAnExpression($tokens, $i)) {
                $found($line);

                continue;
            }

            if ($id === T_NEW && in_array(ltrim($tokens[$i + 1][1] ?? '', '\\'), self::EXPRESSIONS, true)) {
                $found($line);

                continue;
            }

            if (in_array($id, $operators, true) && $this->namedAtRunTime($tokens, $i)) {
                $sinks++;
                $found($line);

                continue;
            }

            if (($tokens[$i + 1][0] ?? null) !== '(') {
                continue;
            }

            $before = $tokens[$i - 1][0] ?? null;

            // call_user_func() or call_user_func_array() of a callable that names a sink.
            if (in_array($id, [T_STRING, T_NAME_FULLY_QUALIFIED], true) && ! in_array($before, [...$operators, T_FUNCTION], true)
                && self::named(ltrim($text, '\\'), ['call_user_func', 'call_user_func_array'])) {
                if ($this->namesASink($this->firstArgument($tokens, $i + 1))) {
                    $sinks++;
                    $found($line);
                }

                continue;
            }

            if ($id !== T_STRING || ! in_array($before, $operators, true)) {
                continue;
            }

            $class = $before === T_DOUBLE_COLON ? ltrim($tokens[$i - 2][1] ?? '', '\\') : null;
            $self = in_array($class, ['self', 'static'], true) || ($before !== T_DOUBLE_COLON && ($tokens[$i - 2][1] ?? '') === '$this');
            if ($self && isset($own[strtolower($text)])) {
                continue;
            }

            // A call with no argument sends nothing.
            $argument = $this->firstArgument($tokens, $i + 1);
            if ($argument === []) {
                continue;
            }

            // The facade, and parent:: in a class that extends a connection, send whatever the call is given.
            $sink = self::named($text, self::RAW)
                || self::named($text, ['lock'])
                || (self::named($text, self::ON_A_CONNECTION) && $this->onAConnection($tokens, $i))
                || (self::named($text, self::STATEMENTS)
                    && (in_array($class, [...self::FACADE, 'parent'], true) || preg_match(self::STATEMENT, $this->stringsOf($argument))));
            if (! $sink) {
                continue;
            }

            $sinks++;
            if (! $this->writtenInCode($argument)) {
                $found($line);
            }
        }

        return ['findings' => $findings, 'sinks' => $sinks];
    }

    /** Whether a method's name is one of $names; PHP reads a method's name without regard to case. */
    private static function named(string $name, array $names): bool
    {
        return in_array(strtolower($name), array_map('strtolower', $names), true);
    }

    /**
     * Whether the operator at $at calls a method whose name is read at run time: ->$m(), ?->$m(), ::$m() or ->{…}().
     *
     * @param  list<array{0: int|string, 1: string, 2: int}>  $tokens
     */
    private function namedAtRunTime(array $tokens, int $at): bool
    {
        $next = $tokens[$at + 1][0] ?? null;
        if ($next === T_VARIABLE) {
            return ($tokens[$at + 2][0] ?? null) === '(';
        }
        if ($next !== '{' || $tokens[$at][0] === T_DOUBLE_COLON) {
            return false;
        }

        $depth = 0;
        for ($i = $at + 1; $i < count($tokens); $i++) {
            if (in_array($tokens[$i][0], ['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;
            } elseif ($tokens[$i][0] === '}' && --$depth === 0) {
                return ($tokens[$i + 1][0] ?? null) === '(';
            }
        }

        return false;
    }

    /**
     * Whether the method at $method is called on a connection or its PDO: a variable or a property named as one, or
     * what connection(), db(), getConnection(), getPdo() or getReadPdo() answers.
     *
     * @param  list<array{0: int|string, 1: string, 2: int}>  $tokens
     */
    private function onAConnection(array $tokens, int $method): bool
    {
        $objects = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];
        if (! in_array($tokens[$method - 1][0] ?? null, $objects, true)) {
            return false;
        }

        [$id, $text] = $tokens[$method - 2] ?? [null, ''];
        if ($id === T_VARIABLE) {
            return self::named(substr($text, 1), self::CONNECTIONS);
        }
        if ($id === T_STRING) {
            return in_array($tokens[$method - 3][0] ?? null, $objects, true) && self::named($text, self::CONNECTIONS);
        }
        if ($id !== ')') {
            return false;
        }

        $depth = 0;
        for ($i = $method - 2; $i > 0; $i--) {
            if ($tokens[$i][0] === ')') {
                $depth++;
            } elseif ($tokens[$i][0] === '(' && --$depth === 0) {
                return ($tokens[$i - 1][0] ?? null) === T_STRING && self::named($tokens[$i - 1][1], self::CONNECTION_CALLS)
                    && in_array($tokens[$i - 2][0] ?? null, [...$objects, T_DOUBLE_COLON], true);
            }
        }

        return false;
    }

    /**
     * Whether a callable, as call_user_func() is given it, names a sink: a string such as 'DB::raw', or the method's
     * name in [$object, 'whereRaw'].
     *
     * @param  list<array{0: int|string, 1: string, 2: int}>  $argument
     */
    private function namesASink(array $argument): bool
    {
        $sinks = [...self::RAW, ...self::ON_A_CONNECTION, ...self::STATEMENTS, 'lock'];

        foreach ($argument as [$id, $text]) {
            if ($id === T_CONSTANT_ENCAPSED_STRING) {
                $parts = explode('::', substr($text, 1, -1));
                if (self::named(end($parts), $sinks)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The code's tokens without whitespace and comments, each as [id, text, line]; a one-character token's id is its
     * text.
     *
     * @return list<array{0: int|string, 1: string, 2: int}>
     */
    private function tokens(string $code): array
    {
        $tokens = [];
        $line = 1;

        foreach (token_get_all($code) as $token) {
            [$id, $text] = is_array($token) ? [$token[0], $token[1]] : [$token, $token];
            if (! in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $tokens[] = [$id, $text, $line];
            }
            $line += substr_count($text, "\n");
        }

        return $tokens;
    }

    /**
     * The tokens of a call's first argument: from after the opening parenthesis at $open to the first comma or closing
     * parenthesis outside any bracket.
     *
     * @param  list<array{0: int|string, 1: string, 2: int}>  $tokens
     * @return list<array{0: int|string, 1: string, 2: int}>
     */
    private function firstArgument(array $tokens, int $open): array
    {
        $argument = [];
        $depth = 0;

        for ($i = $open + 1; $i < count($tokens); $i++) {
            $id = $tokens[$i][0];
            if ($depth === 0 && ($id === ',' || $id === ')')) {
                break;
            }
            if (in_array($id, ['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;
            } elseif (in_array($id, [')', ']', '}'], true)) {
                $depth--;
            }
            $argument[] = $tokens[$i];
        }

        return $argument;
    }

    /** The text of an argument's string parts, joined, without their quotes. */
    private function stringsOf(array $argument): string
    {
        $text = '';

        foreach ($argument as [$id, $part]) {
            if ($id === T_CONSTANT_ENCAPSED_STRING) {
                $text .= substr($part, 1, -1);
            } elseif ($id === T_ENCAPSED_AND_WHITESPACE) {
                $text .= $part;
            }
        }

        return $text;
    }

    /**
     * Whether an argument holds only what the code writes: strings, joined with dots and grouped with parentheses,
     * numbers, true and false, class constants, and heredocs and nowdocs that hold no variable.
     *
     * @param  list<array{0: int|string, 1: string, 2: int}>  $argument
     */
    private function writtenInCode(array $argument): bool
    {
        $classes = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STATIC];

        for ($i = 0; $i < count($argument); $i++) {
            $id = $argument[$i][0];

            if (in_array($id, [T_CONSTANT_ENCAPSED_STRING, '.', '(', ')', T_LNUMBER, T_DNUMBER], true)) {
                continue;
            }

            // A class constant: a class, then ::, then a name that is not called.
            if (in_array($id, $classes, true) && ($argument[$i + 1][0] ?? null) === T_DOUBLE_COLON
                && ($argument[$i + 2][0] ?? null) === T_STRING && ($argument[$i + 3][0] ?? null) !== '(') {
                $i += 2;

                continue;
            }

            // true or false, as lock() takes.
            if ($id === T_STRING && self::named($argument[$i][1], ['true', 'false']) && ($argument[$i + 1][0] ?? null) !== '(') {
                continue;
            }

            // A heredoc or a nowdoc of text alone.
            if ($id === T_START_HEREDOC) {
                for ($i++; ($argument[$i][0] ?? T_END_HEREDOC) !== T_END_HEREDOC; $i++) {
                    if ($argument[$i][0] !== T_ENCAPSED_AND_WHITESPACE) {
                        return false;
                    }
                }

                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Whether the `use` at $at imports an expression class, or the DB facade under another name. A closure's `use (…)`
     * imports nothing.
     *
     * @param  list<array{0: int|string, 1: string, 2: int}>  $tokens
     */
    private function importsAnExpression(array $tokens, int $at): bool
    {
        $text = '';
        for ($i = $at + 1; $i < count($tokens) && ! in_array($tokens[$i][0], [';', '('], true); $i++) {
            $text .= $tokens[$i][0] === T_AS ? ' as ' : $tokens[$i][1];
        }

        // A group import names each class after the prefix the group shares.
        $prefix = '';
        if (preg_match('/^(.*)\\\\\{(.*)\}$/s', $text, $group)) {
            [$prefix, $text] = [$group[1].'\\', $group[2]];
        }

        foreach (explode(',', $text) as $import) {
            [$name, $alias] = array_pad(explode(' as ', $import, 2), 2, null);
            $name = strtolower(ltrim($prefix.trim($name), '\\'));
            if (in_array($name, array_map('strtolower', self::EXPRESSIONS), true)) {
                return true;
            }
            if ($name === 'illuminate\\support\\facades\\db' && $alias !== null && trim($alias) !== 'DB') {
                return true;
            }
        }

        return false;
    }
}
