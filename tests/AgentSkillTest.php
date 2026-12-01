<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psalm\Internal\Cli\Psalm;
use Psalm\Internal\Cli\Psalter;
use ReflectionClassConstant;

use function array_intersect_key;
use function array_map;
use function basename;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_exists;
use function file_get_contents;
use function getmypid;
use function glob;
use function implode;
use function json_decode;
use function json_encode;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_word_count;
use function sys_get_temp_dir;

use const JSON_UNESCAPED_SLASHES;
use const PHP_BINARY;
use const PHP_OS_FAMILY;

/**
 * Keeps the user-facing agent skill in skills/ in sync with the CLI and the docs it names.
 */
final class AgentSkillTest extends BaseTestCase
{
    private const SKILL_DIR = __DIR__ . '/../skills/psalm';

    private const ISSUE_PATTERN = '/`(?:@psalm-suppress )?((?:Possibly|Mixed|Missing|Invalid|Unused|Tainted|Undefined'
        . '|Less|More|Redundant|Internal|Check|Trace|Unnecessary|Impure|ClassMust)[A-Za-z]*\*?)/';

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerSkillFiles(): iterable
    {
        $files = [...self::glob(self::SKILL_DIR . '/*.md'), ...self::glob(self::SKILL_DIR . '/references/*.md')];
        foreach ($files as $file) {
            yield basename(dirname($file)) . '/' . basename($file) => [$file];
        }
    }

    #[DataProvider('providerSkillFiles')]
    public function testIssueTypesExist(string $file): void
    {
        $this->addToAssertionCount(1);
        $issues_dir = __DIR__ . '/../docs/running_psalm/issues/';
        preg_match_all(self::ISSUE_PATTERN, (string) file_get_contents($file), $matches);
        foreach ($matches[1] as $issue) {
            if (str_ends_with($issue, '*')) {
                $this->assertNotEmpty(self::glob($issues_dir . $issue . '.md'), "No issue type matches $issue");
                continue;
            }
            $this->assertFileExists($issues_dir . $issue . '.md', "Unknown issue type $issue");
        }
    }

    #[DataProvider('providerSkillFiles')]
    public function testCliOptionsExist(string $file): void
    {
        $this->addToAssertionCount(1);
        $options = [
            ...self::longOptions(Psalm::class),
            ...self::longOptions(Psalter::class),
            ...self::scriptOptions(),
        ];
        $contents = (string) preg_replace('/`(?:gh|git|composer) [^`]*`/', '', (string) file_get_contents($file));
        preg_match_all('/(?<![\w-])--([a-z][a-z-]+)/', $contents, $matches);
        foreach ($matches[1] as $option) {
            $this->assertContains($option, $options, "Unknown option --$option");
        }
    }

    #[DataProvider('providerSkillFiles')]
    public function testReferencedPathsExist(string $file): void
    {
        $this->addToAssertionCount(1);
        $contents = (string) file_get_contents($file);
        $repo = __DIR__ . '/..';

        preg_match_all('~`(?:vendor/vimeo/psalm/)?((?:docs|stubs)/[\w/.-]+|config\.xsd)`~', $contents, $matches);
        foreach ($matches[1] as $path) {
            $this->assertTrue(file_exists($repo . '/' . rtrim($path, '/')), "Missing $path");
        }

        preg_match_all('~\]\(((?:references/|scripts/)?[\w-]+\.(?:md|php))(?:#[\w-]+)?\)~', $contents, $matches);
        foreach ($matches[1] as $link) {
            $this->assertFileExists(dirname($file) . '/' . $link, "Broken link $link");
        }

        preg_match_all('~`php (scripts/[\w-]+\.php)~', $contents, $matches);
        foreach ($matches[1] as $script) {
            $this->assertFileExists(self::SKILL_DIR . '/' . $script, "Missing script $script");
        }
    }

    public function testSkillShipsWithThePackage(): void
    {
        $gitattributes = (string) file_get_contents(__DIR__ . '/../.gitattributes');
        $this->assertFalse(str_contains($gitattributes, '/skills '), 'skills/ must not be export-ignored');
        $composer = (string) file_get_contents(__DIR__ . '/../composer.json');
        $this->assertStringContainsString('"source": "skills"', $composer);
        $this->assertStringContainsString('"llm/skills": "', $composer);

        // without its manifest, Claude Code doesn't load the skill as a plugin
        $this->assertStringNotContainsString('.claude-plugin', $gitattributes);
        $this->assertFileExists(self::SKILL_DIR . '/.claude-plugin/plugin.json');
    }

    /**
     * Claude's plugin directory refuses a plugin whose README has less than 40 words outside of its code blocks
     */
    public function testThePluginHasAReadme(): void
    {
        $readme = (string) file_get_contents(self::SKILL_DIR . '/README.md');
        $this->assertGreaterThanOrEqual(40, str_word_count((string) preg_replace('/^```.*?^```$/ms', '', $readme)));
    }

    public function testThePluginsStartTheServersThroughTheLauncher(): void
    {
        $plugin = json_decode((string) file_get_contents(self::SKILL_DIR . '/.claude-plugin/plugin.json'), true);
        $this->assertIsArray($plugin);
        $this->assertSame(['psalm' => [
            'command' => 'php',
            'args' => ['${CLAUDE_PLUGIN_ROOT}/scripts/server.php', 'mcp', '${CLAUDE_PROJECT_DIR}'],
        ]], $plugin['mcpServers'] ?? null);
        $this->assertSame(['psalm' => [
            'command' => 'php',
            'args' => ['${CLAUDE_PLUGIN_ROOT}/scripts/server.php', 'lsp', '${CLAUDE_PROJECT_DIR}'],
            'extensionToLanguage' => ['.php' => 'php'],
            'startupTimeout' => 300_000,
        ]], $plugin['lspServers'] ?? null);

        $opencode = (string) file_get_contents(self::SKILL_DIR . '/opencode/index.js');
        $this->assertStringContainsString('join(skillDir, "scripts", "server.php")', $opencode);
        $this->assertFileExists(self::SKILL_DIR . '/scripts/server.php');
    }

    public function testTheAgentPluginsRepositoryHasTheMarketplaceAndThePlugins(): void
    {
        $dir = sys_get_temp_dir() . '/psalm-agent-plugins-test-' . (int) getmypid();
        self::runPublishScript(['--build', '7.99.1', $dir]);

        try {
            $marketplace = self::readJson($dir . '/.claude-plugin/marketplace.json');
            $this->assertSame('psalm', $marketplace['name'] ?? null);
            $plugins = $marketplace['plugins'] ?? null;
            $this->assertIsArray($plugins);
            $this->assertSame(
                ['name' => 'psalm', 'source' => './', 'version' => '7.99.1'],
                array_intersect_key((array) ($plugins[0] ?? []), ['name' => true, 'source' => true, 'version' => true]),
            );

            $launcher = '/skills/psalm/scripts/server.php';
            $this->assertFileExists($dir . $launcher);

            $plugin = self::readJson($dir . '/.claude-plugin/plugin.json');
            $this->assertSame('7.99.1', $plugin['version'] ?? null);
            $this->assertSame(['psalm' => [
                'command' => 'php',
                'args' => ['${CLAUDE_PLUGIN_ROOT}' . $launcher, 'mcp', '${CLAUDE_PROJECT_DIR}'],
            ]], $plugin['mcpServers'] ?? null);
            $this->assertStringContainsString(
                '${CLAUDE_PLUGIN_ROOT}' . $launcher,
                (string) json_encode($plugin['lspServers'] ?? null, JSON_UNESCAPED_SLASHES),
            );

            $extension = self::readJson($dir . '/gemini-extension.json');
            $this->assertSame('7.99.1', $extension['version'] ?? null);
            $this->assertSame(['psalm' => [
                'command' => 'php',
                'args' => ['${extensionPath}' . $launcher, 'mcp', '${workspacePath}'],
            ]], $extension['mcpServers'] ?? null);

            $package = self::readJson($dir . '/package.json');
            $this->assertSame(['opencode-psalm', '7.99.1', 'skills/psalm/opencode/index.js'], [
                $package['name'] ?? null,
                $package['version'] ?? null,
                $package['main'] ?? null,
            ]);
            $this->assertArrayNotHasKey('private', $package);
            $this->assertFileExists($dir . '/skills/psalm/opencode/index.js');

            $this->assertFileExists($dir . '/skills/psalm/SKILL.md');
            $this->assertFileExists($dir . '/README.md');
            $this->assertFileExists($dir . '/LICENSE');
            // the skill is a plugin of its own only in the package of Psalm
            $this->assertDirectoryDoesNotExist($dir . '/skills/psalm/.claude-plugin');
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testEachVersionOfTheAgentPluginsIsPublishedOnce(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The plugins are published on Linux');
        }

        $repository = sys_get_temp_dir() . '/psalm-agent-plugins-remote-' . (int) getmypid();
        exec('git init --quiet --bare --initial-branch=main ' . escapeshellarg($repository), $_, $exit_code);
        $this->assertSame(0, $exit_code);
        $env = 'AGENT_PLUGINS_URL=' . escapeshellarg($repository) . ' ';

        try {
            $this->assertSame('Published Psalm 7.99.1', self::runPublishScript(['7.99.1'], $env));
            $this->assertSame('Published Psalm 7.99.2', self::runPublishScript(['7.99.2'], $env));
            $this->assertSame(
                'The repository has Psalm 7.99.2 already, skipping 7.99.1',
                self::runPublishScript(['7.99.1'], $env),
            );

            exec('git -C ' . escapeshellarg($repository) . ' log --format=%s main', $commits);
            $this->assertSame(['Psalm 7.99.2', 'Psalm 7.99.1'], $commits);
            exec('git -C ' . escapeshellarg($repository) . ' tag', $tags);
            $this->assertSame(['7.99.1', '7.99.2'], $tags);
            exec('git -C ' . escapeshellarg($repository) . ' show main:package.json', $package);
            $this->assertStringContainsString('"version": "7.99.2"', implode("\n", $package));
        } finally {
            exec('rm -rf ' . escapeshellarg($repository));
        }
    }

    /**
     * @param list<string> $arguments
     */
    private static function runPublishScript(array $arguments, string $env = ''): string
    {
        exec(
            $env . escapeshellarg(PHP_BINARY) . ' '
                . escapeshellarg(__DIR__ . '/../bin/ci/publish-agent-plugins.php') . ' '
                . implode(' ', array_map(escapeshellarg(...), $arguments)),
            $output,
            $exit_code,
        );
        self::assertSame(0, $exit_code, implode("\n", $output));

        return implode("\n", $output);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function readJson(string $file): array
    {
        /** @var mixed $data */
        $data = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * skills.sh installs every skill it finds in the repository, .agents/skills included, except internal ones.
     */
    public function testContributorSkillsAreInternal(): void
    {
        $files = self::glob(__DIR__ . '/../.agents/skills/*/SKILL.md');
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertTrue(self::isInternal($file), basename(dirname($file)) . ' must be internal');
        }
        $this->assertFalse(self::isInternal(self::SKILL_DIR . '/SKILL.md'), 'skills/psalm must not be internal');
    }

    private static function isInternal(string $skill_file): bool
    {
        if (preg_match('/\A---\R(.*?)\R---\R/s', (string) file_get_contents($skill_file), $matches) !== 1) {
            return false;
        }

        return preg_match('/^metadata:\R  internal: "true"$/m', $matches[1]) === 1;
    }

    /**
     * @psalm-pure
     * @param class-string $class
     * @return list<string>
     */
    private static function longOptions(string $class): array
    {
        /** @var list<string> $options */
        $options = (new ReflectionClassConstant($class, 'LONG_OPTIONS'))->getValue();

        return array_map(static fn(string $option): string => rtrim($option, ':'), $options);
    }

    /**
     * @return list<string>
     */
    private static function scriptOptions(): array
    {
        $options = [];
        foreach (self::glob(self::SKILL_DIR . '/scripts/*.php') as $script) {
            preg_match_all('/^\s+--([a-z][a-z-]+)/m', (string) file_get_contents($script), $matches);
            foreach ($matches[1] as $option) {
                $options[] = $option;
            }
        }

        return $options;
    }

    /**
     * @return list<string>
     */
    private static function glob(string $pattern): array
    {
        $files = glob($pattern);

        return $files === false ? [] : $files;
    }
}
