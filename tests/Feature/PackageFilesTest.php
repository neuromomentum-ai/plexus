<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use NeuroMomentum\Plexus\Tests\TestCase;

class PackageFilesTest extends TestCase
{
    public const REPOSITORY = 'https://github.com/neuromomentum-ai/plexus';

    private function read(string $path): string
    {
        $content = file_get_contents(__DIR__.'/../../'.$path);

        $this->assertIsString($content, $path.' is missing.');

        return $content;
    }

    // Fails without: the word AI in composer.json's description, which Packagist shows, as the front page's first sentence has it.
    public function test_composer_json_describes_the_package_as_the_front_page_does(): void
    {
        $composer = json_decode($this->read('composer.json'), true);

        $this->assertSame('Plexus helps you add AI to the Laravel application you already have, without first building a stack around it.', $composer['description'] ?? null);
        $this->assertStringContainsString("\n\n".$composer['description'].' That could be an assistant', $this->read('README.md'));
    }

    // Fails without: the keywords, homepage, support links and author in composer.json.
    public function test_composer_json_describes_the_package_for_packagist(): void
    {
        $composer = json_decode($this->read('composer.json'), true);

        $this->assertSame(['laravel', 'laravel-package', 'ai', 'ai-agents', 'llm', 'agent', 'workflow', 'laravel-ai'], $composer['keywords'] ?? null);
        $this->assertSame(self::REPOSITORY, $composer['homepage'] ?? null);
        $this->assertSame([
            'issues' => self::REPOSITORY.'/issues',
            'source' => self::REPOSITORY,
            'docs' => self::REPOSITORY.'/tree/main/docs',
        ], $composer['support'] ?? null);
        $this->assertSame([['name' => 'Gediminas Palšys', 'email' => 'gediminas@neuromomentum.biz']], $composer['authors'] ?? null);
    }

    // Fails without: `/docs export-ignore` in .gitattributes, or it fails if examples is export-ignored, with or without the leading slash.
    public function test_the_archive_ships_the_example_and_leaves_the_docs_out(): void
    {
        $lines = array_map('trim', explode("\n", $this->read('.gitattributes')));

        $this->assertContains('/docs export-ignore', $lines);

        foreach ($lines as $line) {
            $this->assertDoesNotMatchRegularExpression('#^/?examples(/|\s|$)#', $line);
        }
    }

    // Fails without: SECURITY.md and .github/ISSUE_TEMPLATE/config.yml pointing at the private advisory form.
    public function test_the_security_policy_sends_a_report_to_the_private_form(): void
    {
        $form = self::REPOSITORY.'/security/advisories/new';

        $security = $this->read('SECURITY.md');
        $this->assertStringContainsString($form, $security);
        $this->assertStringContainsString('0.x', $security);

        $config = $this->read('.github/ISSUE_TEMPLATE/config.yml');
        $this->assertStringContainsString('blank_issues_enabled: false', $config);
        $this->assertStringContainsString($form, $config);
        $this->assertStringContainsString(self::REPOSITORY.'/tree/main/docs', $config);
    }

    // Fails without: CHANGELOG.md with its Unreleased part above 0.3.0 and the note on untagged versions.
    public function test_the_changelog_has_an_unreleased_part_and_0_3_0(): void
    {
        $changelog = $this->read('CHANGELOG.md');

        $unreleased = strpos($changelog, '## [Unreleased]');
        $release = strpos($changelog, '## [0.3.0]');

        $this->assertNotFalse($unreleased);
        $this->assertNotFalse($release);
        $this->assertLessThan($release, $unreleased);
        $this->assertStringContainsString('before 0.3.0 were not tagged', $changelog);
    }

    // Fails without: the PHP, Laravel, Plexus and database fields in bug_report.yml.
    public function test_the_bug_report_asks_for_the_versions(): void
    {
        $form = $this->read('.github/ISSUE_TEMPLATE/bug_report.yml');

        foreach (['id: php', 'id: laravel', 'id: plexus', 'id: database'] as $field) {
            $this->assertStringContainsString($field, $form);
        }
    }

    // Fails without: CODE_OF_CONDUCT.md with a contact in place of the template's placeholder.
    public function test_the_code_of_conduct_names_a_contact(): void
    {
        $conduct = $this->read('CODE_OF_CONDUCT.md');

        $this->assertStringContainsString('gediminas@neuromomentum.biz', $conduct);
        $this->assertStringNotContainsString('[INSERT', $conduct);
    }

    // Fails without: the link to the discussions in .github/ISSUE_TEMPLATE/config.yml.
    public function test_the_issue_chooser_sends_a_question_to_the_discussions(): void
    {
        $config = $this->read('.github/ISSUE_TEMPLATE/config.yml');

        $this->assertStringContainsString(self::REPOSITORY.'/discussions/categories/q-a', $config);
    }
}
