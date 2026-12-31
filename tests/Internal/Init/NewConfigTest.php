<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Init;

use Closure;
use DOMCdataSection;
use DOMComment;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Config\Creator;
use Psalm\Config\IssueHandler;
use Psalm\Exception\ConfigCreationException;
use Psalm\Internal\Init\NewConfig;
use Psalm\Issue\SecurityIssue;
use Psalm\Tests\TemporaryDirectory;
use RuntimeException;
use SimpleXMLElement;
use Symfony\Component\Filesystem\Filesystem;

use function array_pop;
use function array_values;
use function dom_import_simplexml;
use function explode;
use function file_put_contents;
use function is_a;
use function json_encode;
use function mkdir;
use function str_replace;
use function substr_count;

use const PHP_EOL;

/**
 * How the plugins change the config in turn, and what they can't change. PsalmInitPluginsEndToEndTest has the rest.
 */
final class NewConfigTest extends TestCase
{
    private string $dir = '';

    #[Override]
    protected function setUp(): void
    {
        $this->dir = TemporaryDirectory::create('psalm_new_config_');
        foreach (['src/Billing', 'lib', 'tests', 'tést'] as $directory) {
            mkdir($this->dir . '/' . $directory, 0777, true);
            file_put_contents($this->dir . '/' . $directory . '/a.php', "<?php\n");
        }
        file_put_contents($this->dir . '/composer.json', '{}');
    }

    #[Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        InitPlugin::$hooks = [];
    }

    /**
     * @param array<string, Closure(SimpleXMLElement, string): mixed> $plugins what each does, by package
     * @return array{string, string} the contents and the report
     */
    private function pipe(array $plugins, ?string $source_dir = null): array
    {
        InitPlugin::$hooks = array_values($plugins);
        $found = [];
        foreach ($plugins as $package => $_) {
            $found[$package] = ['class' => InitPlugin::class, 'is_enabled' => true, 'is_required' => false];
        }

        return $this->pipeFound($found, $source_dir);
    }

    /**
     * @param array<string, array{class: string, is_enabled: bool, is_required: bool}> $plugins
     * @return array{string, string}
     */
    private function pipeFound(array $plugins, ?string $source_dir = null): array
    {
        $contents = $this->getDefault($source_dir);
        [$changed, $report] = NewConfig::pipe(
            $contents,
            Config::loadFromXML($this->dir, $contents),
            $plugins,
            $source_dir,
        );

        return [$changed, str_replace(PHP_EOL, "\n", $report)];
    }

    /**
     * @return non-empty-string
     */
    private function getDefault(?string $source_dir = null): string
    {
        return Creator::getContents($this->dir, $source_dir, 1, 'vendor');
    }

    /**
     * Adds an element, and its parents if the config has none
     *
     * @param array<string, string> $attributes
     */
    private static function add(SimpleXMLElement $element, string $path, array $attributes = []): SimpleXMLElement
    {
        $names = explode('/', $path);
        $last = array_pop($names);
        foreach ($names as $name) {
            $element = self::find($element, $name) ?? $element->addChild($name);
            self::assertNotNull($element);
        }
        $element = $element->addChild($last);
        self::assertNotNull($element);
        foreach ($attributes as $name => $value) {
            $element->addAttribute($name, $value);
        }

        return $element;
    }

    private static function find(SimpleXMLElement $element, string $name): ?SimpleXMLElement
    {
        return $element->xpath('*[local-name()="' . $name . '"]')[0] ?? null;
    }

    /**
     * @return Closure(SimpleXMLElement): void
     * @psalm-pure
     */
    private static function ignore(string $name): Closure
    {
        return static function (SimpleXMLElement $psalmXml) use ($name): void {
            self::add($psalmXml, 'projectFiles/ignoreFiles/directory', ['name' => $name]);
            $files = self::find($psalmXml, 'projectFiles');
            self::assertNotNull($files);
            self::find($files, 'ignoreFiles')?->addAttribute('allowMissingFiles', 'true');
        };
    }

    private static function remove(SimpleXMLElement $element): void
    {
        $node = dom_import_simplexml($element);
        $node->parentNode?->removeChild($node);
    }

    public function testEachPluginSeesTheChangesOfTheOnesBefore(): void
    {
        [$contents, $report] = $this->pipe([
            'acme/a' => static function (SimpleXMLElement $psalmXml): void {
                dom_import_simplexml($psalmXml)->setAttribute('findUnusedCode', 'false');
                self::ignore('tests')($psalmXml);
                $plugin = self::add($psalmXml, 'plugins/pluginClass', ['class' => InitPlugin::class]);
                $plugin->addChild('path', 'R&amp;D "&lt;a/&gt;"');
                dom_import_simplexml($plugin)->appendChild(new DOMComment(" see <a/>\n  the docs "));
                $plugin->addChild('flag');
            },
            'acme/b' => static fn(): null => null,
            'acme/c' => static function (SimpleXMLElement $psalmXml, string $dir): void {
                self::assertSame('false', (string) $psalmXml['findUnusedCode']);
                self::add($psalmXml, 'projectFiles/directory', ['name' => 'tést']);
                self::assertFileExists($dir . '/lib/a.php');
            },
        ]);

        self::assertSame("Changed by acme/a\nChanged by acme/c\n", $report);
        self::assertSame(
            <<<'XML'
            <?xml version="1.0"?>
            <psalm
                xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
                xmlns="https://getpsalm.org/schema/config"
                errorLevel="1"
                resolveFromConfigFile="true"
                xsi:schemaLocation="https://getpsalm.org/schema/config vendor/vimeo/psalm/config.xsd"
                findUnusedBaselineEntry="true"
                findUnusedCode="false"
            >
                <projectFiles>
                    <directory name="src" />
                    <ignoreFiles allowMissingFiles="true">
                        <directory name="tests" />
                    </ignoreFiles>
                    <directory name="tést" />
                </projectFiles>
                <plugins>
                    <pluginClass class="Psalm\Tests\Internal\Init\InitPlugin">
                        <path>R&amp;D "&lt;a/&gt;"</path>
                        <!-- see <a/>
              the docs -->
                        <flag />
                    </pluginClass>
                </plugins>
            </psalm>

            XML,
            $contents,
        );
    }

    public function testKeepsTheValuesOfPluginOptions(): void
    {
        [$contents] = $this->pipe(['acme/a' => static function (SimpleXMLElement $psalmXml): void {
            $plugin = self::add($psalmXml, 'plugins/pluginClass', ['class' => InitPlugin::class]);
            $plugin->addChild('separator', ' ');
            $template = dom_import_simplexml(self::add($plugin, 'template'));
            $template->appendChild(new DOMCdataSection("<br/>\n  <hr/>"));
        }]);

        self::assertStringContainsString('<separator> </separator>', $contents);
        self::assertStringContainsString("<template><![CDATA[<br/>\n  <hr/>]]></template>", $contents);
    }

    public function testSaysWhyThePluginThatKnowsTheSourceFailed(): void
    {
        $files = new Filesystem();
        $files->remove([$this->dir . '/src', $this->dir . '/lib', $this->dir . '/tests', $this->dir . '/tést']);
        $files->dumpFile($this->dir . '/composer.json', '{"require-dev": {"acme/a": "*"}}');
        $files->dumpFile($this->dir . '/vendor/composer/installed.json', (string) json_encode(['packages' => [[
            'name' => 'acme/a',
            'install-path' => '../acme/a',
            'extra' => ['psalm' => ['pluginClass' => InitPlugin::class]],
        ]]]));
        InitPlugin::$hooks = [static fn(): never => throw new LogicException('no style.css')];

        $this->expectException(ConfigCreationException::class);
        $this->expectExceptionMessage('Not changed by acme/a: no style.css');
        NewConfig::create($this->dir, null, 3, 'vendor', []);
    }

    public function testNoChangeLeavesTheConfigAsItIs(): void
    {
        self::assertSame([$this->getDefault(), ''], $this->pipe(['acme/a' => static fn(): null => null]));
    }

    public function testAnExceptionDropsTheChangesOfThePlugin(): void
    {
        [$contents, $report] = $this->pipe([
            'acme/a' => static function (SimpleXMLElement $psalmXml): void {
                dom_import_simplexml($psalmXml)->setAttribute('findUnusedCode', 'false');

                throw new RuntimeException("no\ndatabase\e[31m");
            },
            'acme/b' => static function (SimpleXMLElement $psalmXml): void {
                dom_import_simplexml($psalmXml)->setAttribute('allConstantsGlobal', 'true');
            },
        ]);

        self::assertSame("Not changed by acme/a: no database [31m\nChanged by acme/b\n", $report);
        self::assertStringContainsString("\n    findUnusedCode=\"true\"\n    allConstantsGlobal=\"true\"\n>", $contents);
    }

    public function testListsThePluginsThatPsalmDoesNotEnable(): void
    {
        $plugin = static fn(string $class, bool $is_enabled, bool $is_required): array
            => ['class' => $class, 'is_enabled' => $is_enabled, 'is_required' => $is_required];

        self::assertSame($this->getDefault(), $this->pipeFound([
            'acme/enabled' => $plugin(InitPlugin::class, true, true),
            'acme/next-to-psalm' => $plugin(InitPlugin::class, false, false),
        ])[0]);

        [$contents, $report] = $this->pipeFound([
            'acme/broken' => $plugin('Acme\Missing', false, true),
            'acme/required' => $plugin(InitPlugin::class, false, true),
        ]);
        self::assertStringContainsString(
            "    <plugins>\n        <pluginClass class=\"" . InitPlugin::class . "\" />\n    </plugins>\n",
            $contents,
        );
        self::assertStringStartsWith('Could not load acme/broken: Acme\Missing is not a known class', $report);
    }

    public function testDoesNotListAPluginTwice(): void
    {
        InitPlugin::$hooks = [static function (SimpleXMLElement $psalmXml): void {
            self::add($psalmXml, 'plugins/pluginClass', ['class' => '\\' . InitPlugin::class]);
        }];

        [$contents] = $this->pipeFound([
            'acme/a' => ['class' => InitPlugin::class, 'is_enabled' => true, 'is_required' => false],
            'acme/b' => ['class' => InitPlugin::class, 'is_enabled' => false, 'is_required' => true],
        ]);

        self::assertSame(1, substr_count($contents, '<pluginClass '));
    }

    /**
     * @return iterable<string, array{0: Closure(SimpleXMLElement): mixed, 1: string, 2?: string}>
     */
    public static function provideRefusedChanges(): iterable
    {
        foreach ([
            'the source' => './src/',
            'a parent of the source' => '.',
            'a directory in the source' => 'src/Billing',
            'a wildcard that matches the source' => 's*',
            'a wildcard that may match in the source later' => '**/Generated',
            'a wildcard in the source' => 'src/Gen*/a',
        ] as $name => $path) {
            yield $name . ' is ignored' => [self::ignore($path), 'it cannot ignore '];
        }
        yield 'the directory given to --init is ignored' => [self::ignore('lib'), 'it cannot ignore ', 'lib'];
        yield 'all of the project is ignored' => [self::ignore('*'), 'it cannot ignore ', '.'];
        yield 'the source is removed' => [
            static function (SimpleXMLElement $psalmXml): void {
                self::add($psalmXml, 'projectFiles/directory', ['name' => 'lib']);
                $source = $psalmXml->xpath('//*[@name="src"]')[0] ?? self::fail();
                self::remove($source);
            },
            'it cannot remove ',
        ];

        $add =
            /** @param array<string, string> $attributes */
            static fn(string $path, array $attributes): Closure
                => static fn(SimpleXMLElement $psalmXml): SimpleXMLElement => self::add($psalmXml, $path, $attributes);
        yield 'taints of the source are ignored' => [
            $add('taintAnalysis/ignoreFiles/directory', ['name' => 'src']),
            'it cannot ignore ',
        ];
        yield 'a section is there twice' => [
            static function (SimpleXMLElement $psalmXml): void {
                self::add($psalmXml, 'forbiddenFunctions/function', ['name' => 'dd']);
                self::add($psalmXml, 'forbiddenFunctions')->addChild('function')?->addAttribute('name', 'dump');
            },
            'is there twice',
        ];
        yield 'an <ignoreFiles> is there twice' => [
            static function (SimpleXMLElement $psalmXml): void {
                self::add($psalmXml, 'projectFiles/ignoreFiles')->addChild('directory')?->addAttribute('name', 'tests');
            },
            'is there twice',
        ];
        yield 'a security issue is info' => [
            $add('issueHandlers/WeakHash', ['errorLevel' => 'info']),
            'it cannot lower the level of WeakHash',
        ];
        yield 'a security issue is suppressed somewhere' => [
            static function (SimpleXMLElement $psalmXml): void {
                $level = self::add($psalmXml, 'issueHandlers/TaintedHtml/errorLevel', ['type' => 'suppress']);
                self::add($level, 'directory', ['name' => 'tests']);
            },
            'it cannot lower the level of TaintedHtml',
        ];
        yield 'an issue that Psalm does not know' => [
            $add('issueHandlers/PluginIssue', ['name' => 'Mine', 'errorLevel' => 'info']),
            'it cannot lower the level of Mine',
        ];
        yield 'an unknown element' => [$add('issueHandlers/MissingFil', ['errorLevel' => 'info']), 'MissingFil'];
        yield 'a missing file' => [$add('stubs/file', ['name' => 'a.phpstub']), 'Cannot resolve stubfile path'];
    }

    /**
     * @param Closure(SimpleXMLElement): mixed $change
     */
    #[DataProvider('provideRefusedChanges')]
    public function testRefusesAChange(Closure $change, string $reason, ?string $source_dir = null): void
    {
        [$contents, $report] = $this->pipe(['acme/a' => $change], $source_dir);

        self::assertStringStartsWith('Not changed by acme/a: ', $report);
        self::assertStringContainsString($reason, $report);
        self::assertSame($this->getDefault($source_dir), $contents);
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function provideRefusedAttributes(): iterable
    {
        foreach ([
            'cacheDirectory' => 'src/Billing',
            'errorBaseline' => 'psalm-baseline.xml',
            'errorLevel' => '2',
            'findUnusedCod' => 'false',
            'loadLibraryPlugins' => 'false',
            'phpVersion' => '7',
            'runTaintAnalysis' => 'false',
        ] as $name => $value) {
            yield $name => [$name, $value];
        }
    }

    #[DataProvider('provideRefusedAttributes')]
    public function testRefusesAnAttribute(string $name, string $value): void
    {
        [$contents, $report] = $this->pipe(['acme/a' => static function (SimpleXMLElement $psalmXml) use ($name, $value): void {
            dom_import_simplexml($psalmXml)->setAttribute($name, $value);
        }]);

        self::assertStringStartsWith('Not changed by acme/a: ', $report);
        self::assertSame($this->getDefault(), $contents);
    }

    public function testAPluginCannotRemoveAnother(): void
    {
        [$contents, $report] = $this->pipe([
            'acme/a' => static fn(SimpleXMLElement $psalmXml): SimpleXMLElement
                => self::add($psalmXml, 'plugins/pluginClass', ['class' => InitPlugin::class]),
            'acme/b' => static fn(SimpleXMLElement $psalmXml) => self::remove(self::find($psalmXml, 'plugins') ?? self::fail()),
        ]);

        self::assertSame("Changed by acme/a\nNot changed by acme/b: it cannot remove another plugin\n", $report);
        self::assertStringContainsString('<pluginClass', $contents);
    }

    /**
     * @return iterable<string, array{0: Closure(SimpleXMLElement): mixed, 1?: string}>
     */
    public static function provideAcceptedChanges(): iterable
    {
        yield 'what is not the source is ignored' => [self::ignore('tests')];
        yield 'a directory that starts like the source is ignored' => [self::ignore('srcs')];
        yield 'a wildcard cannot match the source' => [self::ignore('tests*/a')];
        yield 'a directory in the project is ignored if it is the source' => [self::ignore('**/Billing'), '.'];
        yield 'a directory in the one given to --init' => [
            static fn(SimpleXMLElement $psalmXml): SimpleXMLElement
                => self::add($psalmXml, 'projectFiles/directory', ['name' => 'src/Billing']),
            'src',
        ];
        yield 'an option of a plugin that has the name of a setting' => [
            static function (SimpleXMLElement $psalmXml): void {
                $plugin = self::add($psalmXml, 'plugins/pluginClass', ['class' => InitPlugin::class]);
                self::add($plugin, 'ignoreFiles/directory', ['name' => 'src']);
            },
        ];
        yield 'an issue is info' => [
            static fn(SimpleXMLElement $psalmXml): SimpleXMLElement
                => self::add($psalmXml, 'issueHandlers/MixedAssignment', ['errorLevel' => 'info']),
        ];
        yield 'a security issue is an error at every level' => [
            static fn(SimpleXMLElement $psalmXml): SimpleXMLElement
                => self::add($psalmXml, 'issueHandlers/WeakHash', ['errorLevel' => 'error']),
        ];
    }

    /**
     * @param Closure(SimpleXMLElement): mixed $change
     */
    #[DataProvider('provideAcceptedChanges')]
    public function testAcceptsAChange(Closure $change, ?string $source_dir = null): void
    {
        self::assertSame("Changed by acme/a\n", $this->pipe(['acme/a' => $change], $source_dir)[1]);
    }

    public function testAPathOutsideTheDirectoryGivenToInitIsLeftOut(): void
    {
        $add_lib = static fn(SimpleXMLElement $psalmXml): SimpleXMLElement
            => self::add($psalmXml, 'projectFiles/directory', ['name' => 'lib']);
        self::assertSame([$this->getDefault('src'), ''], $this->pipe(['acme/a' => $add_lib], 'src'));

        [$contents, $report] = $this->pipe(['acme/a' => static function (SimpleXMLElement $psalmXml) use ($add_lib): void {
            $add_lib($psalmXml);
            dom_import_simplexml($psalmXml)->setAttribute('allConstantsGlobal', 'true');
        }], 'src');
        self::assertSame("Changed by acme/a\n", $report);
        self::assertStringContainsString('allConstantsGlobal="true"', $contents);
        self::assertStringNotContainsString('name="lib"', $contents);
    }

    /**
     * composer.json names no directory, so Psalm looks for the ones with PHP files
     */
    public function testGuessedDirectoriesCanBeIgnoredButNotAll(): void
    {
        (new Filesystem())->remove($this->dir . '/src');
        mkdir($this->dir . '/node_modules');
        file_put_contents($this->dir . '/node_modules/a.php', "<?php\n");
        self::assertStringContainsString('<directory name="node_modules" />', $this->getDefault());

        [, $report] = $this->pipe([
            'acme/a' => self::ignore('node_modules'),
            'acme/b' => static function (SimpleXMLElement $psalmXml): void {
                foreach ($psalmXml->xpath('/*/*/*[@name]') ?: [] as $directory) {
                    self::remove($directory);
                }
            },
        ]);

        self::assertSame("Changed by acme/a\nNot changed by acme/b: <projectFiles> has no path\n", $report);

        [$contents, $report] = $this->pipe(['acme/a' => static function (SimpleXMLElement $psalmXml): void {
            foreach (['lib', 'node_modules', 'tests', 'tést'] as $directory) {
                self::add($psalmXml, 'projectFiles/ignoreFiles/directory', ['name' => $directory]);
            }
        }]);
        self::assertSame("Not changed by acme/a: it cannot ignore all paths of <projectFiles>\n", $report);
        self::assertSame($this->getDefault(), $contents);
    }

    /**
     * ConfigGuard only looks at the issues that the config names
     */
    public function testAParentOfASecurityIssueIsOne(): void
    {
        foreach (IssueHandler::getAllIssueTypes() as $type) {
            $parent = Config::getParentIssueType($type);
            if ($parent !== null && is_a('Psalm\Issue\\' . $type, SecurityIssue::class, true)) {
                self::assertTrue(is_a('Psalm\Issue\\' . $parent, SecurityIssue::class, true), $type);
            }
        }
    }
}
