<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\WordPressPluginHint;
use Psalm\Report\ReportOptions;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Symfony\Component\Filesystem\Filesystem;

use function dirname;
use function file_put_contents;
use function is_dir;
use function json_encode;
use function mkdir;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;

final class WordPressPluginHintTest extends TestCase
{
    private string $dir = '';

    #[Override]
    public function setUp(): void
    {
        $this->dir = TemporaryDirectory::create('PsalmWordPressHint_');
        // keeps the project root from being looked up above the directory
        file_put_contents($this->dir . '/composer.json', '{}');

        parent::setUp();
    }

    #[After]
    public function removeDirectory(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    #[Override]
    protected function makeConfig(): Config
    {
        return Config::loadFromXML(
            $this->dir,
            '<?xml version="1.0"?><psalm><projectFiles><directory name="."/></projectFiles></psalm>',
        );
    }

    #[Override]
    protected function setUpProjectAnalyzer(): void
    {
        $this->testConfig = $this->makeConfig();
        $this->project_analyzer = new ProjectAnalyzer(
            $this->testConfig,
            new Providers($this->file_provider, new FakeParserCacheProvider()),
            new ReportOptions(),
        );
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('provideMarks')]
    public function testProjectMarks(array $files, ?string $mark): void
    {
        foreach ($files as $name => $contents) {
            $this->writeFile($name, $contents);
        }

        $hint = WordPressPluginHint::get($this->project_analyzer);

        if ($mark === null) {
            $this->assertNull($hint);
        } else {
            $this->assertStringContainsString('This looks like a WordPress project (' . $mark . ').', (string) $hint);
        }
    }

    /**
     * @return iterable<string, array{array<string, string>, ?string}>
     * @psalm-pure
     */
    public static function provideMarks(): iterable
    {
        yield 'plugin header with CR LF' => [
            ['my-plugin.php' => "<?php\r\n/**\r\n * Plugin Name: Mine\r\n */\r\n"],
            'my-plugin.php has a "Plugin Name:" header',
        ];
        yield 'plugin header with CR, after the opening tag' => [
            ['my-plugin.php' => "<?php // Plugin Name: Mine\r"],
            'my-plugin.php has a "Plugin Name:" header',
        ];
        yield 'theme' => [
            ['style.css' => "/*\nTheme Name: Mine\n*/\n"],
            'style.css has a "Theme Name:" header',
        ];
        yield 'WordPress itself' => [['wp-includes/version.php' => "<?php\n"], 'wp-includes directory'];
        yield 'plain project' => [['index.php' => "<?php\necho 1;\n", 'style.css' => "body {}\n"], null];
        yield 'header text in a string' => [['index.php' => "<?php\n\$a = 'Plugin Name: Mine';\n"], null];
        yield 'empty header' => [['index.php' => "<?php\n/* Plugin Name: */\n"], null];
        yield 'header of a file in a subdirectory' => [['src/a.php' => "<?php\n// Plugin Name: Mine\n"], null];
    }

    public function testStatesOfThePlugin(): void
    {
        $this->writeFile('mine.php', "<?php\n// Plugin Name: Mine\n");

        $this->assertStringContainsString(
            "  composer require --dev humanmade/psalm-plugin-wordpress\n"
            . "  vendor/bin/psalm-plugin enable humanmade/psalm-plugin-wordpress\n",
            (string) WordPressPluginHint::get($this->project_analyzer),
        );

        $this->writeFile('vendor/composer/installed.json', json_encode(['packages' => [[
            'name' => 'acme/wordpress-fork',
            'install-path' => '../acme/wordpress-fork',
            'extra' => ['psalm' => ['pluginClass' => 'PsalmWordPress\\Plugin']],
        ]]], JSON_THROW_ON_ERROR));

        $installed = (string) WordPressPluginHint::get($this->project_analyzer);
        $this->assertStringContainsString("  vendor/bin/psalm-plugin enable acme/wordpress-fork\n", $installed);
        $this->assertStringNotContainsString('composer require', $installed);

        $this->testConfig->addPluginClass('\\psalmwordpress\\plugin');

        $this->assertNull(WordPressPluginHint::get($this->project_analyzer));
    }

    public function testNoHintWhenAStubDeclaresTheFunctions(): void
    {
        $this->writeFile('mine.php', "<?php\n// Plugin Name: Mine\n");
        $this->addStubFile(
            $this->dir . DIRECTORY_SEPARATOR . 'stub.phpstub',
            "<?php\nfunction add_action(string \$hook, callable \$callback): void {}\n",
        );
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->visitStubFiles($codebase);

        $this->assertNull(WordPressPluginHint::get($this->project_analyzer));
    }

    public function testNoHintWhenTheProjectDeclaresTheFunctions(): void
    {
        $this->writeFile('wp-includes/version.php', "<?php\n");
        $file = $this->dir . DIRECTORY_SEPARATOR . 'plugin.php';
        $this->addFile($file, "<?php\nfunction add_action(string \$hook, callable \$callback): void {}\n");
        $this->project_analyzer->getCodebase()->scanFiles();

        $this->assertNull(WordPressPluginHint::get($this->project_analyzer));
    }

    private function writeFile(string $name, string $contents): void
    {
        $path = $this->dir . '/' . $name;

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $contents);
    }
}
