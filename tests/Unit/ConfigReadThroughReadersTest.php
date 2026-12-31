<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class ConfigReadThroughReadersTest extends TestCase
{
    /** The readers themselves: PlexusConfig, and the Config classes for the keys that are their own. */
    private const READERS = ['Support/PlexusConfig.php', 'Hooks/Config.php', 'Offers/Config.php', 'Queued/Config.php'];

    // Fails without: every read of config/plexus.php through its reader, so a default is written once and the next read is not written by hand.
    public function test_no_setting_is_read_outside_its_reader(): void
    {
        $src = dirname(__DIR__, 2).'/src';
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $relative = substr($file->getPathname(), strlen($src) + 1);

            if ($file->getExtension() !== 'php' || in_array($relative, self::READERS, true)) {
                continue;
            }

            foreach (explode("\n", $this->withoutComments((string) file_get_contents($file->getPathname()))) as $index => $line) {
                if (preg_match('/config\(\s*["\']plexus[."\']/', $line)) {
                    $found[] = $relative.':'.($index + 1);
                }
            }
        }

        sort($found);

        $this->assertSame([], $found, "Read through PlexusConfig instead:\n".implode("\n", $found));
    }

    // Fails without: the keys PublicAddress reads being a named reader's, as the guards cannot see a group given to it.
    public function test_only_the_two_readers_of_an_address_name_its_group(): void
    {
        $src = dirname(__DIR__, 2).'/src';
        $callers = [];

        $files = new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS);

        foreach (new RecursiveIteratorIterator($files) as $file) {
            $code = $this->withoutComments((string) file_get_contents($file->getPathname()));

            if (preg_match('/\bPublicAddress\s*::\s*of\s*\(/', $code)) {
                $callers[] = substr($file->getPathname(), strlen($src) + 1);
            }
        }

        sort($callers);

        $this->assertSame(['Hooks/Config.php', 'Offers/Config.php'], $callers);
    }

    /** What each reader may read: a Config class its own keys, PlexusConfig any. */
    private const OWN_KEYS = [
        'Support/PlexusConfig.php' => 'plexus',
        'Hooks/Config.php' => 'plexus.hooks.',
        'Offers/Config.php' => 'plexus.mcp.',
        'Queued/Config.php' => 'plexus.queued.',
    ];

    // Fails without: the guard seeing a read written across lines, through config()->get or the facade, or with a key built at run time.
    public function test_no_setting_is_read_in_any_spelling_outside_its_reader_nor_another_readers_key(): void
    {
        $src = dirname(__DIR__, 2).'/src';
        $found = [];
        $readersRead = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($src) + 1);
            $own = self::OWN_KEYS[$relative] ?? null;

            foreach ($this->reads((string) file_get_contents($file->getPathname())) as $read) {
                if ($own === null || ! str_starts_with($read['key'], $own)) {
                    $found[] = $relative.':'.$read['line'].' '.$read['key'];
                } else {
                    $readersRead[$relative] = true;
                }
            }
        }

        sort($found);
        ksort($readersRead);

        // The readers' own reads are seen, so the matcher is not passing for seeing nothing.
        $this->assertSame(['Hooks/Config.php', 'Offers/Config.php', 'Queued/Config.php', 'Support/PlexusConfig.php'], array_keys($readersRead));

        $this->assertSame([], $found, "Read through PlexusConfig, or the reader whose key it is, instead:\n".implode("\n", $found));
    }

    // Fails without: the guard seeing a read written across lines, through config()->get or the facade, or with a key built at run time.
    public function test_the_matcher_finds_a_read_in_each_spelling_and_nothing_that_is_not_a_read(): void
    {
        $reads = [
            "config('plexus.x')" => 'plexus.x',
            "\\config('plexus.x')" => 'plexus.x',
            "config(\n    'plexus.x'\n)" => 'plexus.x',
            "config('plexus')" => 'plexus',
            "config()->get('plexus.x')" => 'plexus.x',
            "config() -> has(\n'plexus.x')" => 'plexus.x',
            "config()->string('plexus.x')" => 'plexus.x',
            "config()->integer('plexus.x')" => 'plexus.x',
            "config()->boolean('plexus.x')" => 'plexus.x',
            "config()->array('plexus.x')" => 'plexus.x',
            "config()->float('plexus.x')" => 'plexus.x',
            "app('config')->get('plexus.x')" => 'plexus.x',
            "Config::get('plexus.x')" => 'plexus.x',
            "\\Config::get('plexus.x')" => 'plexus.x',
            "Illuminate\\Support\\Facades\\Config::get('plexus.x')" => 'plexus.x',
            '\\Illuminate\\Support\\Facades\\Config::get("plexus.x")' => 'plexus.x',
            'config("plexus.{$key}")' => 'plexus.{$key}',
            "config('plexus.'.\$key)" => 'plexus.',
            'config("plexus." . $key)' => 'plexus.',
        ];

        foreach ($reads as $code => $key) {
            $this->assertSame([['line' => 2, 'key' => $key]], $this->reads("<?php\n\$a = {$code};\n"), $code);
        }

        $none = [
            "/** Reads config('plexus.x') at the call. */\n\$a = 1;",
            "// config('plexus.x')\n\$a = 1;",
            "throw new \\InvalidArgumentException('plexus.hooks.path must be a string.');",
            "Gate::define('plexus.dashboard', fn () => true);",
            "\$a = config('app.name');",
            "\$a = config()->get('app.name');",
            "\$a = Config::get('app.name');",
            '$a = Config::path();',
            "\$a = PlexusConfig::configured('plexus.x');",
            "\$a = \$this->config('plexus.x');",
            "\$a = Foo::config('plexus.x');",
        ];

        foreach ($none as $code) {
            $this->assertSame([], $this->reads("<?php\n{$code}\n"), $code);
        }
    }

    /**
     * The reads of config/plexus.php a file's code makes, with the line each begins on and its key as written up to
     * its closing quote: config(…), config()->get(…) and its like, app('config')->get(…) and the Config facade, a call
     * across lines, a key built at run time. Comments are left out; a string that no call reads is not a read.
     *
     * @return list<array{line: int, key: string}>
     */
    private function reads(string $code): array
    {
        $code = $this->withoutComments($code);
        $key = '\s*(?<q>["\'])(?<key>plexus(?:\.(?:(?!\k<q>).)*)?)\k<q>';
        $method = '(?:get|has|string|integer|boolean|array|float)';
        $calls = [
            '(?<![\w$\\\\])(?<!->)(?<!::)\\\\?config\s*\(',
            '(?<![\w$\\\\])(?<!->)(?<!::)\\\\?config\s*\(\s*\)\s*->\s*'.$method.'\s*\(',
            '(?<![\w$\\\\])(?<!->)(?<!::)\\\\?app\s*\(\s*["\']config["\']\s*\)\s*->\s*'.$method.'\s*\(',
            '(?<![\w$])(?:\\\\?Illuminate\\\\Support\\\\Facades\\\\|\\\\)?(?<![\w$])Config\s*::\s*'.$method.'\s*\(',
        ];
        $reads = [];

        foreach ($calls as $call) {
            preg_match_all('/'.$call.$key.'/s', $code, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

            foreach ($matches as $match) {
                $reads[$match[0][1]] = ['line' => substr_count($code, "\n", 0, $match[0][1]) + 1, 'key' => $match['key'][0]];
            }
        }

        ksort($reads);

        return array_values($reads);
    }

    /** The code of a file with each comment put back as its own number of newlines, so the lines keep their numbers. */
    private function withoutComments(string $code): string
    {
        $kept = '';

        foreach (token_get_all($code) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $kept .= str_repeat("\n", substr_count($token[1], "\n"));
            } else {
                $kept .= is_array($token) ? $token[1] : $token;
            }
        }

        return $kept;
    }
}
