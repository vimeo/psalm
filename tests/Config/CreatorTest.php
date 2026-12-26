<?php

declare(strict_types=1);

namespace Psalm\Tests\Config;

use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\CodeLocation\Raw;
use Psalm\Config;
use Psalm\Config\Creator;
use Psalm\Exception\ConfigCreationException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\InvalidArrayOffset;
use Psalm\Issue\MixedAssignment;
use Psalm\Issue\RedundantCast;
use Psalm\Plugin\PluginInitConfig;
use Psalm\Tests\Config\Plugin\TestPluginIssueWithItsOwnName;
use Psalm\Tests\TemporaryDirectory;

use function array_fill;
use function array_reverse;
use function dirname;
use function file_put_contents;
use function is_link;
use function mkdir;
use function rmdir;
use function str_replace;
use function symlink;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

final class CreatorTest extends TestCase
{
    public function testDiscoverLibDirectory(): void
    {
        $lib_contents = Creator::getContents(
            dirname(__DIR__, 1)
                . DIRECTORY_SEPARATOR . 'fixtures'
                . DIRECTORY_SEPARATOR . 'config_discovery'
                . DIRECTORY_SEPARATOR . 'files_in_lib',
            null,
            1,
            'vendor',
        );

        $this->assertSame('<?xml version="1.0"?>
<psalm
    errorLevel="1"
    resolveFromConfigFile="true"
    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xmlns="https://getpsalm.org/schema/config"
    xsi:schemaLocation="https://getpsalm.org/schema/config vendor/vimeo/psalm/config.xsd"
    findUnusedBaselineEntry="true"
    findUnusedCode="true"
>
    <projectFiles>
        <directory name="lib" />
        <ignoreFiles>
            <directory name="vendor" />
        </ignoreFiles>
    </projectFiles>
</psalm>
', $lib_contents);
    }

    public function testEscapesThePathsOfTheConfig(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm_creator_', true);
        mkdir($dir . DIRECTORY_SEPARATOR . 'R&D', 0777, true);
        mkdir($dir . DIRECTORY_SEPARATOR . "ven'dor");

        try {
            $contents = Creator::getContents($dir, 'R&D', 1, "ven'dor");
        } finally {
            rmdir($dir . DIRECTORY_SEPARATOR . 'R&D');
            rmdir($dir . DIRECTORY_SEPARATOR . "ven'dor");
            rmdir($dir);
        }

        $this->assertStringContainsString('<directory name="R&amp;D" />', $contents);
        $this->assertStringContainsString('<directory name="ven&apos;dor" />', $contents);
    }

    public function testAPluginDoesNotReplaceTheSourceDirectoryGiven(): void
    {
        // a real path: on Windows realpath() of a link keeps the short names (`RUNNER~1`) in its target
        $dir = TemporaryDirectory::create('psalm_creator_');
        mkdir($dir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache', 0777, true);
        mkdir($dir . DIRECTORY_SEPARATOR . 'app');
        $link = $dir . DIRECTORY_SEPARATOR . 'link';
        // where this fails, or STORAGE is not storage, the plugin ignores a path that doesn't exist
        @symlink($dir . DIRECTORY_SEPARATOR . 'storage', $link);

        try {
            $contents = Creator::getContents($dir, 'storage', 1, 'vendor', new PluginInitConfig(
                projectFiles: ['app'],
                ignoreFiles: ['storage', 'STORAGE', 'link', 'storage/cache'],
            ));
        } finally {
            if (is_link($link) && !@unlink($link)) {
                // Windows
                rmdir($link);
            }
            rmdir($dir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache');
            rmdir($dir . DIRECTORY_SEPARATOR . 'storage');
            rmdir($dir . DIRECTORY_SEPARATOR . 'app');
            rmdir($dir);
        }

        $this->assertStringEndsWith('
    <projectFiles>
        <directory name="storage" />
        <ignoreFiles allowMissingFiles="true">
            <directory name="storage/cache" />
        </ignoreFiles>
    </projectFiles>
</psalm>
', $contents);
    }

    public function testTheLevelOfAPluginIssueWithItsOwnTypeTakesEffect(): void
    {
        $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'fixtures'
            . DIRECTORY_SEPARATOR . 'config_discovery'
            . DIRECTORY_SEPARATOR . 'files_in_lib';
        $config = Config::loadFromXML($dir, Creator::getContents($dir, null, 1, 'vendor', new PluginInitConfig(
            issueLevels: [TestPluginIssueWithItsOwnName::class => 'info'],
        )));

        $issue = new TestPluginIssueWithItsOwnName('message', new Raw('<?php', 'a.php', 'a.php', 0, 5));

        $this->assertSame('info', $config->getReportingLevelForIssue($issue));
    }

    public function testTheSourceDirectoryGivenCanBeNamedZero(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm_creator_', true);
        mkdir($dir . DIRECTORY_SEPARATOR . '0', 0777, true);
        mkdir($dir . DIRECTORY_SEPARATOR . 'src');

        try {
            $paths = Creator::getPaths($dir, '0');
        } finally {
            rmdir($dir . DIRECTORY_SEPARATOR . '0');
            rmdir($dir . DIRECTORY_SEPARATOR . 'src');
            rmdir($dir);
        }

        $this->assertSame(['<directory name="0" />'], $paths);
    }

    public function testAPluginCanNameTheOnlySourceDirectories(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm_creator_', true);
        mkdir($dir . DIRECTORY_SEPARATOR . 'R&D', 0777, true);

        try {
            // without composer.json Psalm finds no source directory itself
            $contents = Creator::getContents($dir, null, 1, 'vendor', new PluginInitConfig(
                projectFiles: ['R&D', __DIR__],
            ));
        } finally {
            rmdir($dir . DIRECTORY_SEPARATOR . 'R&D');
            rmdir($dir);
        }

        $this->assertStringContainsString('<directory name="R&amp;D" />', $contents);
        // outside the project, on Windows possibly on another drive
        $this->assertStringContainsString(
            '<directory name="' . str_replace('\\', '/', __DIR__) . '" />',
            $contents,
        );
    }

    public function testSkipsMissingAutoloadDirectories(): void
    {
        $contents = Creator::getContents(
            dirname(__DIR__, 1)
                . DIRECTORY_SEPARATOR . 'fixtures'
                . DIRECTORY_SEPARATOR . 'config_discovery'
                . DIRECTORY_SEPARATOR . 'missing_autoload_dirs',
            null,
            1,
            'vendor',
        );

        $this->assertSame('<?xml version="1.0"?>
<psalm
    errorLevel="1"
    resolveFromConfigFile="true"
    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xmlns="https://getpsalm.org/schema/config"
    xsi:schemaLocation="https://getpsalm.org/schema/config vendor/vimeo/psalm/config.xsd"
    findUnusedBaselineEntry="true"
    findUnusedCode="true"
>
    <projectFiles>
        <directory name="lib" />
        <ignoreFiles>
            <directory name="vendor" />
        </ignoreFiles>
    </projectFiles>
</psalm>
', $contents);
    }

    #[DataProvider('provideAbsoluteVendorDirs')]
    public function testIgnoresAnAbsoluteVendorDirOfTheProject(string $vendor_dir, string $ignored): void
    {
        $fixtures = dirname(__DIR__, 1) . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'config_discovery';

        $this->assertStringContainsString(
            "<ignoreFiles>\n            $ignored\n        </ignoreFiles>",
            Creator::getContents(
                $fixtures . DIRECTORY_SEPARATOR . 'files_in_lib',
                null,
                1,
                $fixtures . DIRECTORY_SEPARATOR . $vendor_dir,
            ),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function provideAbsoluteVendorDirs(): iterable
    {
        yield 'in the project' => ['files_in_lib' . DIRECTORY_SEPARATOR . 'vendor', '<directory name="vendor" />'];
        yield 'outside the project' => ['missing_autoload_dirs' . DIRECTORY_SEPARATOR . 'vendor', ''];
    }

    public function testAnInvalidComposerJsonKeepsTheJsonError(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-creator-', true);
        mkdir($dir);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'composer.json', '{');

        try {
            Creator::getPaths($dir, null);
            $this->fail('Expected a ConfigCreationException');
        } catch (ConfigCreationException $e) {
            $this->assertInstanceOf(JsonException::class, $e->getPrevious());
        } finally {
            unlink($dir . DIRECTORY_SEPARATOR . 'composer.json');
            rmdir($dir);
        }
    }

    #[DataProvider('providerIssuePaths')]
    public function testLevelUsesProjectRelativeDirectoryNames(
        string $file_path,
        string $file_name,
        int $expected_level,
    ): void {
        $issue = new IssueData(
            IssueData::SEVERITY_ERROR,
            1,
            1,
            'MixedAssignment',
            'Unable to determine the type of $value',
            $file_name,
            $file_path,
            '',
            '',
            0,
            0,
            0,
            0,
            1,
            1,
            error_level: 1,
        );

        $this->assertSame($expected_level, Creator::getLevel([$issue], 1));
    }

    public function testLevelIsNeverAboveTheMostLenientOne(): void
    {
        $this->assertSame(8, Creator::getLevel([self::createIssue('CheckType', 8)], 1));
    }

    public function testLevelDoesNotDependOnTheOrderOfTheIssues(): void
    {
        $issues = [
            ...array_fill(0, 7, self::createIssue('MixedReturnStatement', 1)),
            ...array_fill(0, 3, self::createIssue('MixedAssignment', 1)),
            ...array_fill(0, 3, self::createIssue('MixedArgument', 1)),
        ];

        $this->assertSame(1, Creator::getLevel($issues, 2600));
        $this->assertSame(1, Creator::getLevel(array_reverse($issues), 2600));
    }

    public function testLevelIgnoresOnlyTheIssuesWhoseLevelTheConfigSets(): void
    {
        $issue_levels = [
            MixedAssignment::class => 'info',
            InvalidArrayOffset::class => 'info',
            InvalidArgument::class => 'error',
            RedundantCast::class => 'error',
        ];
        $info = IssueData::SEVERITY_INFO;

        $this->assertSame(1, Creator::getLevel([
            self::createIssue('MixedAssignment', 1, $info),
            // its parent type is InvalidArrayOffset
            self::createIssue('PossiblyInvalidArrayOffset', 3, $info),
            self::createIssue('RedundantCast', 3),
        ], 1, $issue_levels));
        // only its parent type is an error at every level
        $this->assertSame(4, Creator::getLevel([self::createIssue('PossiblyInvalidArgument', 3)], 1, $issue_levels));
        // info for another reason, which the new config doesn't say
        $this->assertSame(4, Creator::getLevel([self::createIssue('RedundantCast', 3, $info)], 1, $issue_levels));
    }

    /**
     * @param IssueData::SEVERITY_* $severity
     * @psalm-pure
     */
    private static function createIssue(
        string $type,
        int $error_level,
        string $severity = IssueData::SEVERITY_ERROR,
    ): IssueData {
        return new IssueData(
            $severity,
            1,
            1,
            $type,
            'message',
            'src/File.php',
            '/tmp/app/src/File.php',
            '',
            '',
            0,
            0,
            0,
            0,
            1,
            1,
            error_level: $error_level,
        );
    }

    /**
     * @return array<string, array{string, string, int}>
     * @psalm-pure
     */
    public static function providerIssuePaths(): array
    {
        return [
            'plain project' => ['/tmp/app/src/File.php', 'src/File.php', 2],
            'vendor in project name' => ['/tmp/vendor-app/src/File.php', 'src/File.php', 2],
            'stub in project name' => ['/tmp/stubhub-app/src/File.php', 'src/File.php', 2],
            'project under vendor directory' => ['/tmp/vendor/app/src/File.php', 'src/File.php', 2],
            'project under stubs directory' => ['/tmp/stubs/app/src/File.php', 'src/File.php', 2],
            'vendor in source directory name' => ['/tmp/app/src/vendor-tools/File.php', 'src/vendor-tools/File.php', 2],
            'vendor suffix in source directory' => ['/tmp/app/src/myvendor/File.php', 'src/myvendor/File.php', 2],
            'stub in source filename' => ['/tmp/app/src/stub.php', 'src/stub.php', 2],
            'vendor directory' => ['/tmp/app/vendor/lib/File.php', 'vendor/lib/File.php', 1],
            'nested vendor directory' => ['/tmp/app/lib/vendor/File.php', 'lib/vendor/File.php', 1],
            'stub directory' => ['/tmp/app/stub/File.php', 'stub/File.php', 1],
            'stubs directory' => ['/tmp/app/stubs/File.php', 'stubs/File.php', 1],
            'relative vendor path' => ['vendor/lib/File.php', 'vendor/lib/File.php', 1],
            'relative stub path' => ['stub/File.php', 'stub/File.php', 1],
            'Windows project name' => ['C:\\vendor-app\\src\\File.php', 'src\\File.php', 2],
            'Windows vendor directory' => ['C:\\app\\vendor\\lib\\File.php', 'vendor\\lib\\File.php', 1],
        ];
    }
}
