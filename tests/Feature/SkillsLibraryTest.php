<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Skills\LibrarySkill;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class SkillsLibraryTest extends TestCase
{
    use RefreshDatabase;
    use WithoutSkillsMigration;

    private string $base;

    /** @var list<string> what a test made unreadable, made readable again before the directory is deleted */
    private array $locked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().'/plexus-skills-'.bin2hex(random_bytes(4));
        config(['plexus.skills.paths' => [$this->base.'/one']]);
    }

    protected function tearDown(): void
    {
        foreach ($this->locked as $path) {
            chmod($path, 0755);
        }
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    private function file(string $path, string $directory, string $content): void
    {
        File::ensureDirectoryExists($this->base.'/'.$path.'/'.$directory);
        file_put_contents($this->base.'/'.$path.'/'.$directory.'/SKILL.md', $content);
    }

    private function row(string $name, array $values = []): Skill
    {
        return Skill::create([
            'name' => $name, 'description' => 'Saved in the dashboard.', 'instructions' => 'Do it as the dashboard says.',
            'tools' => [], ...$values,
        ]);
    }

    /** @return list<array{string, string, bool, ?string}> each skill of the list as name, origin, hidden and problem */
    private function listed(Library $library): array
    {
        return array_map(fn (LibrarySkill $skill) => [$skill->name, $skill->origin, $skill->hidden, $skill->problem], $library->all());
    }

    /**
     * What is said of a front matter whose \U escape writes a code point past Unicode's last, which is no UTF-8: the
     * library's own sentence, or the parser's where symfony/yaml refuses such an escape itself (7.4.28, 8.2.3).
     */
    private function saidOfEscape(string $front, string $own): string
    {
        try {
            Yaml::parse($front);
        } catch (ParseException $refused) {
            return 'the front matter is not YAML: '.$refused->getMessage();
        }

        return $own;
    }

    public function test_the_default_paths_are_the_sdks_own_place()
    {
        $config = require __DIR__.'/../../config/plexus.php';

        $this->assertSame(['paths' => [resource_path('skills')]], $config['skills']);
    }

    public function test_a_skill_of_the_database_is_answered_with_its_origin()
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->row('draft-message', ['tools' => ['send_message'], 'author' => 'ana@example.com']);

        $skill = (new Library)->find('draft-message');

        $this->assertSame('draft-message', $skill->name);
        $this->assertSame('Saved in the dashboard.', $skill->description);
        $this->assertSame('Do it as the dashboard says.', $skill->instructions);
        $this->assertSame(['send_message'], $skill->tools);
        $this->assertSame('database', $skill->origin);
        $this->assertNull($skill->problem);
        $this->assertFalse($skill->hidden);
        $this->assertSame('ana@example.com', $skill->author);
        $this->assertSame('2026-12-02T10:00:00+00:00', $skill->savedAt);
        $this->assertSame(
            ['description' => 'Saved in the dashboard.', 'instructions' => 'Do it as the dashboard says.', 'tools' => ['send_message']],
            $skill->copy(),
        );
    }

    public function test_a_directory_is_answered_with_the_name_and_tools_of_its_front_matter()
    {
        $this->file('one', 'drafting', "---\nname: draft-message\ndescription: Draft a message to a customer.\ntools:\n  - send_message\n  - look_up\n---\n\nWrite briefly.\n");

        $skill = (new Library)->find('draft-message');

        $this->assertSame('files', $skill->origin);
        $this->assertSame('Draft a message to a customer.', $skill->description);
        $this->assertSame('Write briefly.', $skill->instructions);
        $this->assertSame(['send_message', 'look_up'], $skill->tools);
        $this->assertNull($skill->problem);
        $this->assertFalse($skill->hidden);
        $this->assertNull($skill->author);
        $this->assertNull($skill->savedAt);
        $this->assertNull((new Library)->find('drafting'));
    }

    public function test_a_files_skill_carries_the_path_of_its_skill_md_under_the_directory_as_configured_and_a_rows_none()
    {
        $this->file('one', 'drafting', "---\nname: draft-message\ndescription: Draft a message.\n---\nWrite briefly.");
        $this->file('one', 'broken', "No front matter.\n");
        // Named through a link, with a trailing slash: the path is the directory as configured, not the one it resolves to.
        symlink($this->base.'/one', $this->base.'/link');
        config(['plexus.skills.paths' => [$this->base.'/link/']]);
        $this->row('plain-words');

        $paths = array_map(fn (LibrarySkill $skill) => [$skill->name, $skill->path], (new Library)->all());

        $this->assertSame([
            ['broken', $this->base.'/link/broken/SKILL.md'],
            ['draft-message', $this->base.'/link/drafting/SKILL.md'],
            ['plain-words', null],
        ], $paths);
    }

    public function test_a_directory_without_a_name_is_named_by_the_directory_and_without_tools_brings_none()
    {
        $this->file('one', 'draft-message', "---\ndescription: Draft a message.\n---\nWrite briefly.");

        $skill = (new Library)->find('draft-message');

        $this->assertSame('draft-message', $skill->name);
        $this->assertSame([], $skill->tools);
        $this->assertSame('Write briefly.', $skill->instructions);
    }

    public function test_tools_written_with_no_value_in_a_file_are_none()
    {
        // A front matter's `tools:` with nothing after it is YAML's null: the file leaves its tools out.
        $this->file('one', 'draft-message', "---\ndescription: Draft a message.\ntools:\n---\nWrite briefly.");

        $this->assertSame([], (new Library)->find('draft-message')->tools);
    }

    public function test_a_skill_md_with_windows_line_endings_is_read_as_one_with_unix_endings()
    {
        $unix = "---\nname: draft-message\ndescription: Draft a message.\ntools:\n  - send_message\n---\n\nLine one.\nLine two.\n";
        $this->file('one', 'unix', $unix);
        $expected = (new Library)->find('draft-message');
        File::deleteDirectory($this->base.'/one');
        // In the directory of the same name: the path read is part of what is answered.
        $this->file('one', 'unix', str_replace("\n", "\r\n", $unix));

        $this->assertEquals($expected, (new Library)->find('draft-message'));
    }

    public function test_a_skill_md_that_begins_with_a_byte_order_mark_is_read_as_one_without()
    {
        $plain = "---\nname: draft-message\ndescription: Draft a message.\ntools:\n  - send_message\n---\n\nWrite briefly.\n";
        $this->file('one', 'plain', $plain);
        $expected = (new Library)->find('draft-message');
        File::deleteDirectory($this->base.'/one');
        $this->file('one', 'plain', "\xEF\xBB\xBF".$plain);

        $this->assertNotNull($expected);
        $this->assertEquals($expected, (new Library)->find('draft-message'));
    }

    public function test_a_name_of_64_from_a_file_is_sound()
    {
        $this->file('one', 'long', "---\nname: ".str_repeat('a', 64)."\ndescription: A skill.\n---\nText.");

        $this->assertSame('files', (new Library)->find(str_repeat('a', 64))?->origin);
    }

    public function test_a_hidden_directory_is_not_read()
    {
        $this->file('one', '.draft-message', "---\nname: draft-message\ndescription: A skill.\n---\nText.");

        $this->assertSame([], (new Library)->all());
    }

    public function test_a_path_with_a_trailing_slash_is_read()
    {
        config(['plexus.skills.paths' => [$this->base.'/one/']]);
        $this->file('one', 'draft-message', "---\ndescription: A skill.\n---\nText.");

        $this->assertSame('Text.', (new Library)->find('draft-message')?->instructions);
    }

    public function test_a_path_that_does_not_exist_holds_nothing()
    {
        config(['plexus.skills.paths' => [$this->base.'/none']]);

        $this->assertSame([], (new Library)->all());
        $this->assertNull((new Library)->find('anything'));
    }

    private function lock(string $path): void
    {
        chmod($path, 0);
        $this->locked[] = $path;
        // The suite runs as an ordinary user in its container; root reads whatever the mode says.
        if (is_readable($path)) {
            $this->markTestSkipped('This user reads a path of mode 000, so nothing unreadable can be made.');
        }
    }

    public function test_a_path_that_cannot_be_listed_holds_nothing_and_throws_nothing()
    {
        config(['plexus.skills.paths' => [$this->base.'/one', $this->base.'/two']]);
        $this->file('one', 'first', "---\ndescription: The first.\n---\nOne.");
        $this->file('two', 'second', "---\ndescription: The second.\n---\nTwo.");
        $this->lock($this->base.'/one');

        $library = new Library;

        $this->assertSame([['second', 'files', false, null]], $this->listed($library));
        $this->assertNull($library->find('first'));
    }

    public function test_a_skill_md_that_cannot_be_read_is_listed_with_its_problem()
    {
        $this->file('one', 'draft-message', "---\ndescription: A skill.\n---\nText.");
        $this->lock($this->base.'/one/draft-message/SKILL.md');

        $library = new Library;

        $this->assertSame([['draft-message', 'files', false, 'SKILL.md cannot be read']], $this->listed($library));
        $this->assertNull($library->find('draft-message'));
    }

    public function test_every_path_is_read()
    {
        config(['plexus.skills.paths' => [$this->base.'/one', $this->base.'/two']]);
        $this->file('one', 'first', "---\ndescription: The first.\n---\nOne.");
        $this->file('two', 'second', "---\ndescription: The second.\n---\nTwo.");

        $library = new Library;

        $this->assertSame([['first', 'files', false, null], ['second', 'files', false, null]], $this->listed($library));
        $this->assertSame('Two.', $library->find('second')->instructions);
    }

    public function test_a_directory_named_twice_is_read_once()
    {
        $this->file('one', 'draft-message', "---\ndescription: A skill.\n---\nText.");
        symlink($this->base.'/one', $this->base.'/link');
        config(['plexus.skills.paths' => [$this->base.'/one', $this->base.'/one/', $this->base.'/link', $this->base.'/one']]);

        $library = new Library;

        $this->assertSame([['draft-message', 'files', false, null]], $this->listed($library));
        $this->assertSame('Text.', $library->find('draft-message')->instructions);
    }

    public function test_a_file_wins_the_name_of_a_database_skill_which_is_listed_hidden()
    {
        $this->row('draft-message');
        $this->file('one', 'draft-message', "---\ndescription: From the file.\n---\nThe file's text.");

        $library = new Library;

        $this->assertSame('files', $library->find('draft-message')->origin);
        $this->assertSame([['draft-message', 'files', false, null], ['draft-message', 'database', true, null]], $this->listed($library));
    }

    public function test_a_broken_file_still_wins_the_name_so_no_older_text_takes_its_place()
    {
        $this->row('draft-message');
        $this->file('one', 'draft-message', "---\nname: draft-message\n---\nNo description.");

        $library = new Library;

        $this->assertNull($library->find('draft-message'));
        $this->assertSame(
            [['draft-message', 'files', false, 'description must be a non-empty string'], ['draft-message', 'database', true, null]],
            $this->listed($library),
        );
    }

    public function test_of_two_files_of_one_name_the_earlier_path_wins()
    {
        config(['plexus.skills.paths' => [$this->base.'/one', $this->base.'/two']]);
        $this->file('one', 'a', "---\nname: draft-message\ndescription: First.\n---\nOne.");
        $this->file('two', 'b', "---\nname: draft-message\ndescription: Second.\n---\nTwo.");

        $library = new Library;

        $this->assertSame('One.', $library->find('draft-message')->instructions);
        $this->assertSame([
            ['draft-message', 'files', false, null],
            ['draft-message', 'files', false, 'name "draft-message" is taken by the SKILL.md in '.$this->base.'/one/a, which is read first'],
        ], $this->listed($library));
    }

    public function test_the_skill_md_a_name_is_taken_by_is_named_as_its_path_is_configured()
    {
        // The first path is named through a link and with a trailing slash: the sentence names the directory as the
        // file's own path is written, under the directory as configured, not as resolved.
        $this->file('one', 'a', "---\nname: draft-message\ndescription: First.\n---\nOne.");
        $this->file('two', 'b', "---\nname: draft-message\ndescription: Second.\n---\nTwo.");
        symlink($this->base.'/one', $this->base.'/link');
        config(['plexus.skills.paths' => [$this->base.'/link/', $this->base.'/two']]);

        $library = new Library;

        $this->assertSame($this->base.'/link/a/SKILL.md', $library->all()[0]->path);
        $this->assertSame(
            'name "draft-message" is taken by the SKILL.md in '.$this->base.'/link/a, which is read first',
            $library->all()[1]->problem,
        );
    }

    public function test_the_skill_md_a_name_is_taken_by_is_named_relative_to_the_application_when_under_it()
    {
        $directory = 'plexus-skills-taken-'.bin2hex(random_bytes(4));
        config(['plexus.skills.paths' => [base_path($directory), $this->base.'/two']]);
        $this->file('two', 'b', "---\nname: draft-message\ndescription: Second.\n---\nTwo.");
        mkdir(base_path($directory.'/a'), 0777, true);
        file_put_contents(base_path($directory.'/a/SKILL.md'), "---\nname: draft-message\ndescription: First.\n---\nOne.");

        try {
            $problem = (new Library)->all()[1]->problem;
        } finally {
            File::deleteDirectory(base_path($directory));
        }

        $this->assertSame("name \"draft-message\" is taken by the SKILL.md in {$directory}/a, which is read first", $problem);
    }

    public static function unusable(): array
    {
        return [
            'no front matter' => ['broken', "Just instructions, no front matter.\n", 'SKILL.md must begin with front matter between two lines of ---'],
            'front matter that is not YAML' => ['broken', "---\ndescription: [unclosed\n---\nText.", 'the front matter is not YAML'],
            'front matter that is not keys' => ['broken', "---\njust a line\n---\nText.", 'the front matter must be keys and values'],
            'no description' => ['broken', "---\nname: broken\n---\nText.", 'description must be a non-empty string'],
            'a name that breaks the rule' => ['Broken_Name', "---\nname: Broken_Name\ndescription: A skill.\n---\nText.", 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters'],
            'tools that is not a list' => ['broken', "---\ndescription: A skill.\ntools: send\n---\nText.", 'tools must be a list of tool names'],
            'tools that are not names' => ['broken', "---\ndescription: A skill.\ntools:\n  - 3\n---\nText.", 'tools must be a list of tool names'],
            'no instructions' => ['broken', "---\ndescription: A skill.\n---\n\n", 'instructions must be a non-empty string'],
            'front matter that is a list' => ['broken', "---\n- description\n- name\n---\nText.", 'the front matter must be keys and values'],
            'an empty file' => ['broken', '', 'SKILL.md must begin with front matter between two lines of ---'],
            'empty front matter alone' => ['broken', "---\n---\n", 'SKILL.md must begin with front matter between two lines of ---'],
            'front matter alone' => ['broken', "---\ndescription: A skill.\n---", 'instructions must be a non-empty string'],
            'front matter that is a number' => ['broken', "---\n42\n---\nText.", 'the front matter must be keys and values'],
            'a description that is a number' => ['broken', "---\ndescription: 42\n---\nText.", 'description must be a non-empty string'],
            'a description that is true or false' => ['broken', "---\ndescription: true\n---\nText.", 'description must be a non-empty string'],
            'a name of 65' => [str_repeat('a', 65), "---\nname: ".str_repeat('a', 65)."\ndescription: A skill.\n---\nText.", 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters'],
        ];
    }

    #[DataProvider('unusable')]
    public function test_a_skill_md_that_cannot_be_used_is_listed_with_its_problem_and_never_found(string $name, string $content, string $problem)
    {
        $this->file('one', 'broken', $content);

        $library = new Library;

        $this->assertNull($library->find($name));
        $this->assertCount(1, $library->all());
        $this->assertSame($name, $library->all()[0]->name);
        $this->assertStringStartsWith($problem, $library->all()[0]->problem);
    }

    public function test_whatever_the_yaml_parser_throws_is_the_files_problem()
    {
        // No front matter was found that makes Symfony's parser throw anything but its ParseException, so the parse
        // is replaced by one that does: an error of PHP itself, as a bug of the parser's would be.
        $this->file('one', 'draft-message', "---\ndescription: A skill.\n---\nText.");
        $library = new class extends Library
        {
            protected function frontMatter(string $yaml): mixed
            {
                throw new \Error('The parser broke.');
            }
        };

        $this->assertSame([['draft-message', 'files', false, 'the front matter is not YAML: The parser broke.']], $this->listed($library));
        $this->assertNull($library->find('draft-message'));
    }

    public function test_a_skill_md_larger_than_256_kib_is_listed_with_its_problem()
    {
        $head = "---\ndescription: A skill.\n---\n";
        $this->file('one', 'fits', $head.str_repeat('a', 256 * 1024 - strlen($head)));
        $this->file('one', 'too-large', $head.str_repeat('a', 256 * 1024 + 1 - strlen($head)));

        $library = new Library;

        $this->assertSame([['fits', 'files', false, null], ['too-large', 'files', false, 'SKILL.md is larger than 256 KiB']], $this->listed($library));
        $this->assertNull($library->find('too-large'));
    }

    public function test_a_directory_without_a_skill_md_is_not_a_skill()
    {
        File::ensureDirectoryExists($this->base.'/one/empty');
        file_put_contents($this->base.'/one/README.md', 'Not a skill.');

        $this->assertSame([], (new Library)->all());
    }

    public function test_a_row_that_breaks_the_rule_is_listed_with_its_problem_and_never_found()
    {
        $this->row('draft-message', ['description' => str_repeat('a', 1025)]);

        $library = new Library;

        $this->assertNull($library->find('draft-message'));
        $this->assertSame([['draft-message', 'database', false, 'description must be at most 1024 characters']], $this->listed($library));
    }

    /** A row may hold as long a text as its column takes; a skill's instructions are no longer than a file's may be. */
    public function test_a_row_stored_with_instructions_over_256_kib_is_listed_with_its_problem_and_never_found()
    {
        $this->row('draft-message', ['instructions' => str_repeat('a', 256 * 1024 + 1)]);

        $library = new Library;

        $this->assertNull($library->find('draft-message'));
        $this->assertSame([['draft-message', 'database', false, 'instructions must be at most 256 KiB']], $this->listed($library));
    }

    public function test_a_name_that_ends_in_a_newline_breaks_the_rule_in_a_file_and_in_a_row()
    {
        // A YAML block scalar keeps its last newline: the name would never be found by the name it shows.
        $this->file('one', 'drafting', "---\nname: |\n  draft-message\ndescription: A skill.\n---\nText.");
        $this->row("saved-message\n");

        $library = new Library;
        $problem = 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters';

        $this->assertSame([["draft-message\n", 'files', false, $problem], ["saved-message\n", 'database', false, $problem]], $this->listed($library));
        $this->assertNull($library->find("draft-message\n"));
        $this->assertNull($library->find("saved-message\n"));
    }

    public function test_text_of_a_file_that_is_not_utf_8_is_its_problem_and_the_list_can_still_be_encoded()
    {
        $described = 'description: "Bad \U0011FFFF."';
        $this->file('one', 'described', "---\n{$described}\n---\nText.");
        $this->file('one', 'instructed', "---\ndescription: A skill.\n---\nText \xff.");

        $library = new Library;

        $this->assertSame([
            ['described', 'files', false, $this->saidOfEscape($described, 'description must be valid UTF-8')],
            ['instructed', 'files', false, 'instructions must be valid UTF-8'],
        ], $this->listed($library));
        $this->assertNull($library->find('described'));
        $this->assertNull($library->find('instructed'));
        $this->assertIsString(json_encode($library->all(), JSON_THROW_ON_ERROR));
    }

    public function test_text_of_a_row_that_is_not_utf_8_is_its_problem()
    {
        if (config('database.connections.testing.driver') !== 'sqlite') {
            // MariaDB and MySQL in strict mode refuse to store such text, so no row can hold it there.
            $this->markTestSkipped('Only SQLite stores text that is not UTF-8.');
        }
        $this->row('described', ['description' => "Bad \xff."]);
        $this->row('instructed', ['instructions' => "Bad \xc3."]);

        $library = new Library;

        $this->assertSame([
            ['described', 'database', false, 'description must be valid UTF-8'],
            ['instructed', 'database', false, 'instructions must be valid UTF-8'],
        ], $this->listed($library));
        $this->assertNull($library->find('described'));
        $this->assertIsString(json_encode($library->all(), JSON_THROW_ON_ERROR));
    }

    public function test_a_tool_name_of_a_file_that_is_not_utf_8_is_its_problem()
    {
        $front = "description: A skill.\ntools:\n  - send_message\n  - \"Bad \\U0011FFFF\"";
        $this->file('one', 'draft-message', "---\n{$front}\n---\nText.");

        $library = new Library;

        $this->assertSame([['draft-message', 'files', false, $this->saidOfEscape($front, 'tools must be a list of tool names')]], $this->listed($library));
        $this->assertSame([], $library->all()[0]->tools);
        $this->assertNull($library->find('draft-message'));
        $this->assertIsString(json_encode($library->all(), JSON_THROW_ON_ERROR));
    }

    public function test_a_tool_name_of_a_row_that_is_not_utf_8_is_its_problem()
    {
        if (config('database.connections.testing.driver') !== 'sqlite') {
            // MariaDB and MySQL refuse to store such text in a JSON column, so no row can hold it there.
            $this->markTestSkipped('Only SQLite stores text that is not UTF-8.');
        }
        $this->row('draft-message');
        DB::connection(config('plexus.connection'))->table('plexus_skills')->where('name', 'draft-message')->update(['tools' => "[\"send\xff\"]"]);

        $library = new Library;

        $this->assertSame([['draft-message', 'database', false, 'tools must be a list of tool names']], $this->listed($library));
        $this->assertSame([], $library->all()[0]->tools);
        $this->assertNull($library->find('draft-message'));
    }

    public function test_a_name_of_digits_only_is_a_problem_of_a_file_and_of_a_row()
    {
        // PHP makes such a key an integer: a version's map of copies would be written as a JSON list.
        $this->file('one', '12', "---\ndescription: A skill.\n---\nText.");
        $this->row('0');

        $library = new Library;

        $this->assertSame([['0', 'database', false, 'name must not be digits only'], ['12', 'files', false, 'name must not be digits only']], $this->listed($library));
        $this->assertNull($library->find('12'));
        $this->assertNull($library->find('0'));
    }

    public function test_a_row_whose_time_cannot_be_read_is_listed_without_one()
    {
        if (config('database.connections.testing.driver') !== 'sqlite') {
            // MariaDB and MySQL refuse to store such a value in a timestamp column, so no row can hold it there.
            $this->markTestSkipped('Only SQLite stores a timestamp that is no time.');
        }
        $this->row('draft-message');
        DB::connection(config('plexus.connection'))->table('plexus_skills')->where('name', 'draft-message')->update(['updated_at' => 'not a time']);

        $library = new Library;

        $this->assertSame([['draft-message', 'database', false, null]], $this->listed($library));
        $this->assertNull($library->all()[0]->savedAt);
    }

    public static function storedTools(): array
    {
        return ['null' => ['null'], 'a string' => ['"send_message"'], 'a map' => ['{"a": "send_message"}'], 'not names' => ['[3]']];
    }

    #[DataProvider('storedTools')]
    public function test_a_row_whose_tools_are_not_a_list_of_names_is_listed_with_its_problem(string $json)
    {
        $this->row('draft-message');
        DB::connection(config('plexus.connection'))->table('plexus_skills')->where('name', 'draft-message')->update(['tools' => $json]);

        $library = new Library;

        $this->assertSame([['draft-message', 'database', false, 'tools must be a list of tool names']], $this->listed($library));
        $this->assertSame([], $library->all()[0]->tools);
        $this->assertNull($library->find('draft-message'));
    }

    public function test_every_skill_is_listed_sorted_by_name()
    {
        $this->row('middle');
        $this->row('alpha');
        $this->file('one', 'zulu', "---\ndescription: Last.\n---\nZ.");
        $this->file('one', 'bravo', "---\ndescription: Second.\n---\nB.");

        $this->assertSame(['alpha', 'bravo', 'middle', 'zulu'], array_map(fn (LibrarySkill $skill) => $skill->name, (new Library)->all()));
    }

    public function test_without_the_table_of_skills_the_library_holds_nothing_not_even_its_files()
    {
        // The same migration adds the column a version would hold a skill in: one offered could not be saved.
        $this->file('one', 'draft-message', "---\ndescription: From the file.\n---\nText.");

        [$listed, $found] = $this->withoutSkillsMigration(function () {
            $library = new Library;

            return [$library->all(), $library->find('draft-message')];
        });

        $this->assertSame([], $listed);
        $this->assertNull($found);
    }

    /** A library that notes each time it reads its rows. */
    private function watched(): Library
    {
        return new class extends Library
        {
            public int $reads = 0;

            protected function rows(): array
            {
                $this->reads++;

                return parent::rows();
            }
        };
    }

    public function test_inside_a_hosts_transaction_without_the_table_the_rows_are_never_read_and_the_transaction_goes_on()
    {
        // On PostgreSQL a failed read would abort the open transaction, and the question after it would fail too.
        $library = $this->watched();

        [$listed, $flows] = $this->withoutSkillsTable(fn () => DB::connection(config('plexus.connection'))->transaction(function () use ($library) {
            $listed = $library->all();
            Flow::create(['slug' => 'after', 'name' => 'After']);

            return [$listed, Flow::query()->pluck('slug')->all()];
        }));

        $this->assertSame([], $listed);
        $this->assertSame(0, $library->reads);
        $this->assertSame(['after'], $flows);
    }

    public function test_inside_a_hosts_transaction_with_the_table_the_rows_are_read()
    {
        $this->row('draft-message');
        $library = $this->watched();

        $listed = DB::connection(config('plexus.connection'))->transaction(fn () => $this->listed($library));

        $this->assertSame([['draft-message', 'database', false, null]], $listed);
        $this->assertSame(1, $library->reads);
    }

    public function test_a_query_of_the_rows_that_fails_while_the_table_is_there_is_thrown_on()
    {
        // No query of the table was found that fails on every database while the table is there, so the read is
        // replaced by one that fails as a locked database would.
        $library = new class extends Library
        {
            protected function rows(): array
            {
                throw new QueryException('testing', 'select * from "plexus_skills"', [], new \PDOException('database is locked'));
            }
        };

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('database is locked');
        $library->all();
    }

    public function test_a_library_keeps_what_it_read_and_a_new_one_reads_again()
    {
        $library = $this->app->make(Library::class);
        $this->assertNull($library->find('draft-message'));

        $this->row('draft-message');

        $this->assertNull($library->find('draft-message'));
        $this->assertNotSame($library, $this->app->make(Library::class));
        $this->assertSame('database', $this->app->make(Library::class)->find('draft-message')->origin);
    }

    public static function problems(): array
    {
        $sound = ['name' => 'draft-message', 'description' => 'Draft a message.', 'instructions' => 'Write briefly.', 'tools' => []];
        $name = 'name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters';

        return [
            'sound' => [$sound, []],
            'digits and words' => [['name' => 'a1-b2-3'] + $sound, []],
            'a name of 64' => [['name' => str_repeat('a', 64)] + $sound, []],
            'a name of 65' => [['name' => str_repeat('a', 65)] + $sound, [$name]],
            'an empty name' => [['name' => ''] + $sound, [$name]],
            'no name' => [array_diff_key($sound, ['name' => 0]), [$name]],
            'a name that is not a string' => [['name' => 7] + $sound, [$name]],
            'upper case' => [['name' => 'Draft'] + $sound, [$name]],
            'a double hyphen' => [['name' => 'draft--message'] + $sound, [$name]],
            'a leading hyphen' => [['name' => '-draft'] + $sound, [$name]],
            'a trailing hyphen' => [['name' => 'draft-'] + $sound, [$name]],
            'an underscore' => [['name' => 'draft_message'] + $sound, [$name]],
            'a trailing newline' => [['name' => "draft-message\n"] + $sound, [$name]],
            'a name of one digit' => [['name' => '0'] + $sound, ['name must not be digits only']],
            'a name of digits' => [['name' => '12'] + $sound, ['name must not be digits only']],
            'digits in words' => [['name' => '1-2'] + $sound, []],
            'a digit and a letter' => [['name' => '0a'] + $sound, []],
            'a description of 1024' => [['description' => str_repeat('ė', 1024)] + $sound, []],
            'a description of 1025' => [['description' => str_repeat('ė', 1025)] + $sound, ['description must be at most 1024 characters']],
            'a blank description' => [['description' => '  '] + $sound, ['description must be a non-empty string']],
            'no description' => [array_diff_key($sound, ['description' => 0]), ['description must be a non-empty string']],
            'blank instructions' => [['instructions' => "\n"] + $sound, ['instructions must be a non-empty string']],
            'no instructions' => [array_diff_key($sound, ['instructions' => 0]), ['instructions must be a non-empty string']],
            'a description not of UTF-8' => [['description' => "Draft \xff."] + $sound, ['description must be valid UTF-8']],
            'instructions not of UTF-8' => [['instructions' => "Write \xc3."] + $sound, ['instructions must be valid UTF-8']],
            'instructions of 256 KiB' => [['instructions' => str_repeat('a', 256 * 1024)] + $sound, []],
            'instructions of 256 KiB counted in bytes' => [['instructions' => str_repeat('ė', 128 * 1024)] + $sound, []],
            'instructions a byte over 256 KiB' => [['instructions' => str_repeat('a', 256 * 1024 + 1)] + $sound, ['instructions must be at most 256 KiB']],
            'instructions over 256 KiB in bytes, not in characters' => [['instructions' => str_repeat('ė', 128 * 1024).'a'] + $sound, ['instructions must be at most 256 KiB']],
            'no tools' => [array_diff_key($sound, ['tools' => 0]), []],
            'tools' => [['tools' => ['send_message', 'look_up']] + $sound, []],
            'tools null' => [['tools' => null] + $sound, ['tools must be a list of tool names']],
            'tools as a string' => [['tools' => 'send_message'] + $sound, ['tools must be a list of tool names']],
            'tools that are not strings' => [['tools' => ['send_message', 3]] + $sound, ['tools must be a list of tool names']],
            'tools that are not a list' => [['tools' => ['a' => 'send_message']] + $sound, ['tools must be a list of tool names']],
            'a tool name not of UTF-8' => [['tools' => ['send_message', "look \xff"]] + $sound, ['tools must be a list of tool names']],
            'everything wrong' => [[], [$name, 'description must be a non-empty string', 'instructions must be a non-empty string']],
        ];
    }

    #[DataProvider('problems')]
    public function test_the_problems_of_a_skill_are_those_of_the_rule(array $skill, array $problems)
    {
        $this->assertSame($problems, Library::problemsOf($skill));
    }
}
