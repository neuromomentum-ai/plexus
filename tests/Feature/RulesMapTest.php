<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use FilesystemIterator;
use NeuroMomentum\Plexus\Tests\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** The map of the shared pieces in `.ai/rules` against the files it names. */
class RulesMapTest extends TestCase
{
    /** A line of the map: the piece's path, then a name that stands in that file as a word. */
    private const LINE = '/^- `([^`]+)` `([^`]+)`: \S/';

    /** The folders whose every file has a line. */
    private const COVERED = [
        'src/Support',
        'resources/dashboard/src',
        'resources/dashboard/src/components',
        'resources/dashboard/src/components/fields',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // The public repository and the copies the Makefile tests in hold no map.
        if (! is_dir($this->path('.ai/rules'))) {
            $this->markTestSkipped('There is no .ai/rules here.');
        }
    }

    // Fails without: paths: globs that still match a file after the code moves.
    public function test_every_rule_file_opens_with_globs_that_match_files(): void
    {
        foreach ($this->rules() as $name => $text) {
            $globs = $this->globs($text);
            $this->assertNotSame([], $globs, $name.' opens with no paths.');

            foreach ($globs as $glob) {
                $this->assertTrue($this->matchesAFile($glob), $name.': no file matches '.$glob);
            }
        }
    }

    // Fails without: a row in index.md for each rule file with its globs, which is how an agent finds it.
    public function test_the_index_has_a_row_for_every_rule_file_and_for_no_other(): void
    {
        preg_match_all('/^\|([^|]+)\|\s*`?(?:\.ai\/rules\/)?([^|`\s]+\.md)`?\s*\|$/m', $this->read('.ai/rules/index.md'), $rows);
        $listed = $rows[2];
        sort($listed);
        $rules = $this->rules();

        $this->assertSame(array_keys($rules), $listed);

        foreach (array_combine($rows[2], $rows[1]) as $name => $cell) {
            $this->assertSame(implode(', ', $this->globs($rules[$name])), str_replace('`', '', trim($cell)), $name.': index.md holds other globs.');
        }
    }

    // Fails without: lines that follow a file or a name when it is moved or renamed.
    public function test_every_line_names_a_file_that_is_there_and_a_name_that_stands_in_it(): void
    {
        foreach ($this->rules() as $name => $text) {
            foreach (preg_grep('/^- /', explode("\n", $text)) as $line) {
                $this->assertMatchesRegularExpression(self::LINE, $line, $name);
                preg_match(self::LINE, $line, $parts);
                [, $file, $piece] = $parts;

                $this->assertFileExists($this->path($file), $name);
                $word = '/(?<![\w-])'.preg_quote($piece, '/').'(?![\w-])/';
                $this->assertSame(1, preg_match($word, $this->read($file)), $name.': '.$piece.' is no word of '.$file);
            }
        }
    }

    // Fails without: a line for each new shared file, so that the next agent finds it.
    public function test_every_shared_file_has_a_line(): void
    {
        preg_match_all('/^- `([^`]+)`/m', implode("\n", $this->rules()), $lines);
        $shared = [];

        foreach (self::COVERED as $folder) {
            foreach (glob($this->path($folder.'/*')) as $file) {
                if (is_file($file) && ! str_ends_with($file, '.test.ts')) {
                    $shared[] = $folder.'/'.basename($file);
                }
            }
        }

        $this->assertNotSame([], $shared);
        $this->assertSame([], array_values(array_diff($shared, $lines[1])), 'These shared files have no line in .ai/rules.');
    }

    /** @return array<string, string> the text of each rule file, by its path under `.ai/rules`, in order */
    private function rules(): array
    {
        $rules = [];

        foreach ($this->files('.ai/rules') as $file) {
            $name = substr($file, strlen('.ai/rules/'));

            if (str_ends_with($name, '.md') && $name !== 'index.md') {
                $rules[$name] = $this->read($file);
            }
        }

        ksort($rules);

        return $rules;
    }

    /** @return list<string> the globs of the frontmatter's `paths:` */
    private function globs(string $rule): array
    {
        if (preg_match('/\A---\npaths:\n((?:  - .+\n)+)---\n/', $rule, $front) !== 1) {
            return [];
        }

        preg_match_all('/^  - [\'"]?(.+?)[\'"]?$/m', $front[1], $globs);

        return $globs[1];
    }

    /** Whether a file matches: `**` stands for any depth, `*` for characters within one segment. */
    private function matchesAFile(string $glob): bool
    {
        $pattern = '#\A'.strtr(preg_quote($glob, '#'), ['\*\*/' => '(?:.*/)?', '\*\*' => '.*', '\*' => '[^/]*']).'\z#';
        $folder = dirname(explode('*', $glob)[0].'x');

        return is_dir($this->path($folder)) && preg_grep($pattern, $this->files($folder)) !== [];
    }

    /** @return list<string> every file under a folder of the repository, by its path from the root */
    private function files(string $folder): array
    {
        $files = [];
        $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->path($folder), FilesystemIterator::SKIP_DOTS));

        foreach ($all as $file) {
            $files[] = substr($file->getPathname(), strlen($this->path('')));
        }

        return $files;
    }

    private function read(string $file): string
    {
        return (string) file_get_contents($this->path($file));
    }

    private function path(string $file): string
    {
        return dirname(__DIR__, 2).'/'.$file;
    }
}
