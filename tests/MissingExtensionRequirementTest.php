<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Scanner\ExtensionStubSymbols;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function dirname;
use function getcwd;
use function str_repeat;

use const DIRECTORY_SEPARATOR;

final class MissingExtensionRequirementTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    #[Override]
    protected function makeConfig(): Config
    {
        $config = parent::makeConfig();
        $config->declared_extensions = ['pdo' => true, 'sodium' => true];

        return $config;
    }

    public function testNothingIsReportedWithoutAComposerJson(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = null;

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function length(string $s): int {
                return mb_strlen($s);
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testNothingIsReportedInAnInstanceofCheckWithoutAComposerJson(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = null;

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(object $o): int {
                if (!$o instanceof ZipArchive) {
                    return 0;
                }
                return ZipArchive::CREATE;
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testExtensionTheComposerJsonOfThePackageDeclares(): void
    {
        // the project declares ext-pdo and ext-sodium, not ext-mbstring
        $file_path = (string) getcwd() . '/tests/fixtures/MonorepoPackages/declaring/src/somefile.php';
        $this->addFile($file_path, '<?php
            function length(string $s): int {
                return mb_strlen($s);
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testExtensionTheProjectDeclaresButNotThePackage(): void
    {
        $file_path = (string) getcwd() . '/tests/fixtures/MonorepoPackages/undeclaring/src/somefile.php';
        $this->addFile($file_path, '<?php
            function connect(): PDO {
                return new PDO("sqlite::memory:");
            }');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PDO is part of the ext-pdo extension');

        $this->analyzeFile($file_path, new Context());
    }

    public function testCoreExtensionOfAPhpNewerThanComposerAllows(): void
    {
        $this->project_analyzer->getConfig()->lowest_composer_php_version_id = 7_03_00;
        $this->project_analyzer->setPhpVersion('8.2', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function digest(string $s): string {
                return hash("sha256", $s);
            }');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('hash is part of the ext-hash extension');

        $this->analyzeFile($file_path, new Context());
    }

    public function testCoreExtensionsOfTheLowestPhpComposerAllows(): void
    {
        $this->project_analyzer->getConfig()->lowest_composer_php_version_id = 8_02_00;
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(string $s): string {
                return hash("sha256", $s) . json_encode($s) . random_int(1, 2);
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testOpaqueClassExtensionRespectsIntroductionVersion(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        self::assertSame([], InternalCallMapHandler::getExtensions('GdFont', true, 8_00_00));

        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        self::assertSame(['gd' => 8_01_00], InternalCallMapHandler::getExtensions('GdFont', true, 8_00_00));

        $this->project_analyzer->setPhpVersion('8.4', 'tests');
        self::assertSame([], InternalCallMapHandler::getExtensions('CurlSharePersistentHandle', true, 8_00_00));

        $this->project_analyzer->setPhpVersion('8.5', 'tests');
        self::assertSame(
            ['curl' => 8_05_00],
            InternalCallMapHandler::getExtensions('CurlSharePersistentHandle', true, 8_00_00),
        );
    }

    public function testOpaqueClassPolyfillInShallowScannedFile(): void
    {
        $this->project_analyzer->setPhpVersion('8.2', 'tests');

        $this->addFile((string) getcwd() . '/vendor/polyfill.php', '<?php
            function initializeFallback(): void {
                if (!class_exists("CurlHandle")) {
                    final class CurlHandle {}
                }
            }
            initializeFallback();');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): void {
                if (class_exists("CurlHandle")) {
                    curl_init();
                }
            }');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('curl_init is part of the ext-curl extension');

        $this->analyzeFile($file_path, new Context());
    }

    public function testFunctionMovedIntoACoreExtensionByANewerPhpThanComposerAllows(): void
    {
        $this->project_analyzer->getConfig()->lowest_composer_php_version_id = 8_01_00;
        $this->project_analyzer->setPhpVersion('8.3', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): int {
                return random_int(1, 2) + mt_rand();
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testFunctionOfAnExtensionInAnOlderPhpComposerAllows(): void
    {
        // utf8_encode() moved from ext-xml to the core in PHP 7.2, and is deprecated since 8.2
        $this->project_analyzer->getConfig()->setCustomErrorLevel('DeprecatedFunction', Config::REPORT_SUPPRESS);
        $this->project_analyzer->getConfig()->lowest_composer_php_version_id = 7_01_00;
        $this->project_analyzer->setPhpVersion('7.4', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(string $s): string {
                return utf8_encode($s);
            }');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('utf8_encode is part of the ext-xml extension');

        $this->analyzeFile($file_path, new Context());
    }

    public function testCheckOfAFunctionOfAnExtensionInAnOlderPhpComposerAllows(): void
    {
        // utf8_encode() moved from ext-xml to the core in PHP 7.2, and is deprecated since 8.2
        $this->project_analyzer->getConfig()->setCustomErrorLevel('DeprecatedFunction', Config::REPORT_SUPPRESS);
        $this->project_analyzer->getConfig()->lowest_composer_php_version_id = 7_01_00;
        $this->project_analyzer->setPhpVersion('7.4', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(string $s): string {
                return function_exists("utf8_encode") ? utf8_encode($s) : $s;
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testFunctionOfAnExtensionThatSwooleCanBundle(): void
    {
        $this->project_analyzer->setPhpVersion('8.2', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): void {
                $c = ssh2_connect("localhost", 22);
                if ($c) { ssh2_disconnect($c); }
            }');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('ssh2_connect is part of the ext-ssh2 extension');

        $this->analyzeFile($file_path, new Context());
    }

    public function testDeclaredExtensionThatSwooleCanBundle(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = ['ssh2' => true];
        $this->project_analyzer->setPhpVersion('8.2', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): void {
                $c = ssh2_connect("localhost", 22);
                if ($c) { ssh2_disconnect($c); }
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testDeclaredExtensionThatSwooleCanBundleOnPhp74(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = ['ssh2' => true];
        $this->project_analyzer->setPhpVersion('7.4', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): void {
                $c = ssh2_connect("localhost", 22);
                if ($c) { ssh2_disconnect($c); }
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testFunctionAddedAfterTheLowestPhpComposerAllows(): void
    {
        $this->project_analyzer->getConfig()->lowest_composer_php_version_id = 7_04_00;
        $this->project_analyzer->setPhpVersion('8.3', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(string $s): bool {
                return json_validate($s);
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testExtensionADeclaredExtensionRequires(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = ['dom' => true];

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): void {
                libxml_use_internal_errors(true);
                $d = new DOMDocument();
                $d->loadHTML("<p>x</p>");
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testPdoRequiredByADeclaredDriver(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = ['pdo_sqlite' => true];

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): PDO {
                return new PDO("sqlite::memory:");
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testExtensionACheckedExtensionRequires(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = [];

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): void {
                if (extension_loaded("SimpleXML")) {
                    libxml_use_internal_errors(true);
                }
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testExtensionThatRequiresADeclaredExtension(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = ['libxml' => true];

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): DOMDocument {
                return new DOMDocument();
            }');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('DOMDocument is part of the ext-dom extension');

        $this->analyzeFile($file_path, new Context());
    }

    public function testExtensionADeclaredExtensionRequiresFromTheLowestPhpComposerAllows(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = ['xmlwriter' => true];
        $this->project_analyzer->getConfig()->lowest_composer_php_version_id = 8_04_00;
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): void {
                libxml_use_internal_errors(true);
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testDomRequiredByXslFromTheLowestPhpComposerAllows(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = ['xsl' => true];
        $this->project_analyzer->getConfig()->lowest_composer_php_version_id = 8_04_00;
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): DOMDocument {
                return new DOMDocument();
            }');

        $this->analyzeFile($file_path, new Context());
    }

    public function testExtensionADeclaredExtensionRequiresFromANewerPhpThanComposerAllows(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = ['xmlwriter' => true];
        $this->project_analyzer->getConfig()->lowest_composer_php_version_id = 8_03_00;
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): void {
                libxml_use_internal_errors(true);
            }');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('libxml_use_internal_errors is part of the ext-libxml extension');

        $this->analyzeFile($file_path, new Context());
    }

    public function testDomRequiredByXslFromAPhpNewerThanComposerAllows(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = ['xsl' => true];
        $this->project_analyzer->getConfig()->lowest_composer_php_version_id = 8_02_00;
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): DOMDocument {
                return new DOMDocument();
            }');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('DOMDocument is part of the ext-dom extension');

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * Run bin/stubs/extension-symbols.php after changing a stub of stubs/extensions
     */
    public function testSymbolsOfTheExtensionStubs(): void
    {
        $symbols = ExtensionStubSymbols::readFromStubs(dirname(__DIR__) . '/stubs/extensions');

        $this->assertNotEmpty($symbols);
        $this->assertSame($symbols, require dirname(__DIR__) . '/dictionaries/ExtensionStubSymbols.php');
    }

    public function testExtensionsOfAString(): void
    {
        $this->assertSame(['pdo'], ExtensionStubSymbols::getExtensionsOfString('\\PDO'));
        $this->assertSame(['pdo'], ExtensionStubSymbols::getExtensionsOfString('PDO::query'));
        $this->assertSame(['pdo'], ExtensionStubSymbols::getExtensionsOfString('Pdo'));
        $this->assertSame(['pdo'], ExtensionStubSymbols::getExtensionsOfString('pdo'));
        $this->assertSame(['mysqli'], ExtensionStubSymbols::getExtensionsOfString('mysqli'));
        $this->assertSame([], ExtensionStubSymbols::getExtensionsOfString('a PDO query'));
        $this->assertSame([], ExtensionStubSymbols::getExtensionsOfString(''));
        $this->assertSame([], ExtensionStubSymbols::getExtensionsOfString(str_repeat('PDO', 100)));
    }

    /**
     * The stub of the extension refines the class of a library implementing it, which still doesn't make the extension
     * optional
     */
    public function testClassOfAStubALibraryDeclares(): void
    {
        $this->addLibraryOfProtobufStubClass();

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): Google\\Protobuf\\Internal\\Message {
                return new Google\\Protobuf\\Internal\\Message();
            }');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('Google\\Protobuf\\Internal\\Message is part of the ext-protobuf extension');

        $this->analyzeFile($file_path, new Context());
    }

    public function testClassOfAStubALibraryDeclaresWithItsExtension(): void
    {
        $this->project_analyzer->getConfig()->declared_extensions = ['protobuf' => true];
        $this->addLibraryOfProtobufStubClass();

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php
            function f(): int {
                $message = new Google\\Protobuf\\Internal\\Message();
                $message->clear();
                return $message->libraryOnly();
            }');

        $this->analyzeFile($file_path, new Context());
    }

    private function addLibraryOfProtobufStubClass(): void
    {
        // outside the project directories, as libraries are: a stub doesn't refine the classes of those
        $this->addFile((string) getcwd() . '/vendor/protobuf.php', '<?php
            namespace Google\\Protobuf\\Internal;

            class Message {
                public function clear(): void {}

                public function libraryOnly(): int {
                    return 1;
                }
            }');
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'coreExtensions' => [
                'code' => '<?php
                    function f(string $s): string {
                        $d = new DateTime();
                        $o = new ArrayObject([]);
                        return strlen($s) . preg_quote($s) . hash("sha256", $s) . json_encode($s)
                            . $d->format("Y") . count($o) . random_int(1, 2);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'extensionsAlwaysBuiltFromPhp85' => [
                'code' => '<?php
                    function f(string $url): bool {
                        return Uri\Rfc3986\Uri::parse($url) !== null && opcache_get_status() !== false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'functionOfACoreExtensionBeforeItMovedToAnother' => [
                'code' => '<?php
                    function f(): int {
                        return random_int(1, 2) + mt_rand();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'declaredExtensions' => [
                'code' => '<?php
                    function f(string $s): string {
                        $pdo = new PDO("sqlite::memory:");
                        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                        return sodium_bin2hex($s);
                    }',
            ],
            'referencesThatDontNeedTheClass' => [
                'code' => '<?php
                    /** @param SoapClient $docblock */
                    function f(Redis $r, mixed $x, $docblock): ?Redis {
                        $name = Redis::class;
                        return $x instanceof Redis ? $x : null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'extensionLoaded' => [
                'code' => '<?php
                    function f(string $s): int {
                        if (extension_loaded("mbstring")) {
                            return mb_strlen($s);
                        }
                        return strlen($s);
                    }',
            ],
            'extensionLoadedEarlyReturn' => [
                'code' => '<?php
                    function f(string $s): int {
                        if (!extension_loaded("mbstring")) {
                            return strlen($s);
                        }
                        return mb_strlen($s);
                    }',
            ],
            'extensionLoadedInTheCondition' => [
                'code' => '<?php
                    function f(string $s): bool {
                        return extension_loaded("ctype") && ctype_digit($s);
                    }',
            ],
            'functionOfTheExtensionExists' => [
                'code' => '<?php
                    function f(string $s): string {
                        if (function_exists("iconv")) {
                            return (string) iconv("UTF-8", "ASCII", $s) . iconv_strlen($s);
                        }
                        return $s;
                    }',
            ],
            'functionOfTheExtensionExistsEarlyReturn' => [
                'code' => '<?php
                    function f(string $s): int {
                        if (!function_exists("iconv_strlen")) {
                            return strlen($s);
                        }
                        return (int) iconv_strlen($s);
                    }',
            ],
            'classOfTheExtensionExists' => [
                'code' => '<?php
                    function f(): ?ZipArchive {
                        return class_exists(ZipArchive::class) ? new ZipArchive() : null;
                    }',
            ],
            'opaqueCurlHandleExists' => [
                'code' => '<?php
                    function f(): void {
                        if (class_exists("CurlHandle")) {
                            curl_init();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'namespacedCurlHandleDoesNotHideNativeClass' => [
                'code' => '<?php
                    namespace Example;

                    final class CurlHandle {}

                    function f(): void {
                        if (class_exists("CurlHandle")) {
                            curl_init();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'objectIsAnOpaqueCurlHandle' => [
                'code' => '<?php
                    function f(object $handle): void {
                        if ($handle instanceof CurlHandle) {
                            curl_init();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'opaqueGdImageExists' => [
                'code' => '<?php
                    function f(): void {
                        if (class_exists("GdImage")) {
                            imagecreatetruecolor(1, 1);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'extensionOfAStubLoaded' => [
                'code' => '<?php
                    function f(): ?Decimal\\Decimal {
                        return extension_loaded("decimal") ? new Decimal\\Decimal("1") : null;
                    }',
            ],
            'classOfAStubExists' => [
                'code' => '<?php
                    function f(): ?Decimal\\Decimal {
                        return class_exists(Decimal\\Decimal::class) ? new Decimal\\Decimal("1") : null;
                    }',
            ],
            'functionOfAStubExists' => [
                'code' => '<?php
                    function f(): array {
                        return function_exists("xdebug_get_code_coverage") ? xdebug_get_code_coverage() : [];
                    }',
            ],
            'classOfAStubTheProjectDeclares' => [
                'code' => '<?php
                    final class Redis {
                        public function get(string $key): string {
                            return $key;
                        }
                    }
                    echo (new Redis())->get("k");',
            ],
            'functionsOfAStubTheProjectDeclares' => [
                'code' => '<?php
                    if (!function_exists("zstd_compress")) {
                        function zstd_compress(string $data, int $level = 3): string {
                            return $data . $level;
                        }
                    }
                    function xdebug_get_code_coverage(): array {
                        return [];
                    }',
            ],
            'classConstantOfTheExtensionIsDefined' => [
                'code' => '<?php
                    function f(): int {
                        return defined("ZipArchive::CREATE") ? ZipArchive::CREATE : 0;
                    }

                    function g(): int {
                        if (!defined("\\ZipArchive::CREATE")) {
                            return 0;
                        }
                        return ZipArchive::CREATE;
                    }',
            ],
            'objectIsAnInstanceOfAClassOfTheExtension' => [
                'code' => '<?php
                    function inIf(object $o): int {
                        if ($o instanceof ZipArchive) {
                            return ZipArchive::CREATE;
                        }
                        return 0;
                    }

                    function afterEarlyReturn(object $o): int {
                        if (!$o instanceof ZipArchive) {
                            return 0;
                        }
                        return ZipArchive::CREATE;
                    }

                    function inTernary(object $o): int {
                        return $o instanceof ZipArchive ? ZipArchive::CREATE : 0;
                    }

                    function inTheCondition(object $o, int $i): bool {
                        return $o instanceof ZipArchive && $i === ZipArchive::CREATE;
                    }

                    function inMatch(object $o): int {
                        return match (true) {
                            $o instanceof ZipArchive => ZipArchive::CREATE,
                            default => 0,
                        };
                    }

                    function afterAssert(object $o): int {
                        assert($o instanceof ZipArchive);
                        return ZipArchive::CREATE;
                    }

                    function afterReassignment(object $o): int {
                        if (!$o instanceof ZipArchive) {
                            return 0;
                        }
                        $o = new stdClass();
                        return ZipArchive::CREATE;
                    }

                    /** @param list<object> $objects */
                    function inLoop(array $objects): int {
                        $sum = 0;
                        foreach ($objects as $o) {
                            if (!$o instanceof ZipArchive) {
                                continue;
                            }
                            $sum += ZipArchive::CREATE;
                        }
                        return $sum;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectIsAnInstanceOfOneOfTwoClassesOfTheExtension' => [
                'code' => '<?php
                    function f(object $o): ?DOMDocument {
                        if ($o instanceof DOMText || $o instanceof DOMElement) {
                            return new DOMDocument();
                        }
                        return null;
                    }',
            ],
            'classOfTheObjectIsAClassOfTheExtension' => [
                'code' => '<?php
                    function isA(object $o): int {
                        return is_a($o, ZipArchive::class) ? ZipArchive::CREATE : 0;
                    }

                    function getClass(object $o): int {
                        return get_class($o) === ZipArchive::class ? ZipArchive::CREATE : 0;
                    }

                    /** @param class-string<ZipArchive> $class */
                    function instanceOfAClassString(object $o, string $class): int {
                        return $o instanceof $class ? ZipArchive::CREATE : 0;
                    }',
            ],
            'objectIsNotAnInstanceOfAClassOfTheExtension' => [
                'code' => '<?php
                    /** @param ZipArchive|stdClass $o */
                    function f(object $o): stdClass {
                        if ($o instanceof ZipArchive) {
                            return new stdClass();
                        }
                        return $o;
                    }

                    function g(ZipArchive|stdClass $o): stdClass {
                        return !$o instanceof ZipArchive ? $o : new stdClass();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectIsAnInstanceOfAClassOfTheExtensionAfterATryWhoseCatchLeaves' => [
                'code' => '<?php
                    function f(object $o): int {
                        try {
                            if (!$o instanceof ZipArchive) {
                                throw new Exception("not an archive");
                            }
                        } catch (Exception $_) {
                            return 0;
                        }
                        return ZipArchive::CREATE;
                    }

                    /** @return never */
                    function fail(): void {
                        throw new LogicException("not an archive");
                    }

                    function g(object $o): int {
                        try {
                            if (!$o instanceof ZipArchive) {
                                throw new Exception("not an archive");
                            }
                        } catch (Exception $_) {
                            fail();
                        }
                        return ZipArchive::CREATE;
                    }

                    function h(object $o): int {
                        try {
                            if (!$o instanceof ZipArchive) {
                                throw new Exception("not an archive");
                            }
                        } catch (Exception $_) {
                            if (!extension_loaded("zip")) {
                                return 0;
                            }
                        }
                        return ZipArchive::CREATE;
                    }',
            ],
            'objectIsAnInstanceOfAClassOfTheExtensionInATry' => [
                'code' => '<?php
                    function f(object $o): int {
                        try {
                            if (!$o instanceof ZipArchive) {
                                return 0;
                            }
                            echo random_int(0, 1);
                        } catch (Exception $_) {
                            return ZipArchive::CREATE;
                        }
                        return ZipArchive::CREATE;
                    }

                    function g(object $o): int {
                        if (!$o instanceof ZipArchive) {
                            return 0;
                        }
                        try {
                            echo random_int(0, 1);
                        } catch (Exception $_) {
                            return ZipArchive::CREATE;
                        } finally {
                            echo ZipArchive::CREATE;
                        }
                        return 0;
                    }',
            ],
            'objectIsNotAnInstanceOfAClassOfACheckedExtension' => [
                'code' => '<?php
                    function f(object $o): int {
                        if (!extension_loaded("zip")) {
                            return 0;
                        }
                        if (!$o instanceof ZipArchive) {
                            return ZipArchive::CREATE;
                        }
                        return 0;
                    }',
            ],
            'extensionCheckedAgainAfterATry' => [
                'code' => '<?php
                    function f(object $o): int {
                        try {
                            if (!$o instanceof ZipArchive) {
                                throw new Exception("not an archive");
                            }
                        } catch (Exception $e) {
                            echo $e->getMessage();
                        }
                        return extension_loaded("zip") ? ZipArchive::CREATE : 0;
                    }

                    function g(object $o): int {
                        try {
                            if (!$o instanceof ZipArchive) {
                                throw new Exception("not an archive");
                            }
                        } catch (Exception $_) {
                            if (extension_loaded("zip")) {
                                return ZipArchive::CREATE;
                            }
                        }
                        return 0;
                    }',
            ],
            'closureOfAGuardedBranch' => [
                'code' => '<?php
                    function f(): ?Closure {
                        if (extension_loaded("posix")) {
                            return fn(): int => posix_getpid();
                        }
                        return null;
                    }',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'functionCall' => [
                'code' => '<?php
                    function f(string $s): int {
                        return mb_strlen($s);
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32'
                    . ' - mb_strlen is part of the ext-mbstring extension',
            ],
            'extensionCheckedInALoopLeftBeforeTheCheck' => [
                'code' => '<?php
                    /** @param list<string> $xs */
                    function f(array $xs, string $s): int {
                        foreach ($xs as $_) {
                            if (function_exists("mb_convert_encoding")) {
                                break;
                            }
                        }
                        return mb_strlen($s);
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32'
                    . ' - mb_strlen is part of the ext-mbstring extension',
            ],
            'opaqueCurlHandleDoesNotExist' => [
                'code' => '<?php
                    function f(): void {
                        if (class_exists(CurlHandle::class)) {
                            return;
                        }
                        curl_init();
                    }',
                'error_message' => 'curl_init is part of the ext-curl extension',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'opaqueCurlHandleIsPolyfilled' => [
                'code' => '<?php
                    if (!class_exists("CurlHandle")) {
                        final class CurlHandle {}
                    }

                    function f(): void {
                        if (class_exists("CurlHandle")) {
                            curl_init();
                        }
                    }',
                'error_message' => 'curl_init is part of the ext-curl extension',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'opaqueCurlHandleIsAliased' => [
                'code' => '<?php
                    final class CurlFallback {}

                    if (!class_exists("CurlHandle")) {
                        class_alias(CurlFallback::class, "CurlHandle");
                    }

                    function f(): void {
                        if (class_exists("CurlHandle")) {
                            curl_init();
                        }
                    }',
                'error_message' => 'curl_init is part of the ext-curl extension',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'opaqueCurlHandleIsDynamicallyAliased' => [
                'code' => '<?php
                    final class CurlFallback {}

                    if (!class_exists("CurlHandle")) {
                        $name = "CurlHandle";
                        class_alias(CurlFallback::class, $name);
                    }

                    function f(): void {
                        if (class_exists("CurlHandle")) {
                            curl_init();
                        }
                    }',
                'error_message' => 'curl_init is part of the ext-curl extension',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'classConstantOfTheExtensionIsUsedWhereItIsNotDefined' => [
                'code' => '<?php
                    function f(): int {
                        return defined("ZipArchive::CREATE") ? 0 : ZipArchive::CREATE;
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:68'
                    . ' - ZipArchive is part of the ext-zip extension',
            ],
            'classOfTheExtensionUsedWhereTheObjectIsNotAnInstanceOfIt' => [
                'code' => '<?php
                    function f(object $o): int {
                        return $o instanceof ZipArchive ? 0 : ZipArchive::CREATE;
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:63'
                    . ' - ZipArchive is part of the ext-zip extension',
            ],
            'objectIsAnInstanceOfAClassOfTheExtensionOrNot' => [
                'code' => '<?php
                    function f(object $o): int {
                        if ($o instanceof ZipArchive || $o instanceof stdClass) {
                            return ZipArchive::CREATE;
                        }
                        return 0;
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36'
                    . ' - ZipArchive is part of the ext-zip extension',
            ],
            'afterTheBranchWhereTheObjectIsAnInstanceOfAClassOfTheExtension' => [
                'code' => '<?php
                    function f(object $o): int {
                        if ($o instanceof ZipArchive) {
                            echo "reader";
                        }
                        return ZipArchive::CREATE;
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32'
                    . ' - ZipArchive is part of the ext-zip extension',
            ],
            'objectIsAnInstanceOfAClassOfTheExtensionInALoopLeftBeforeTheCheck' => [
                'code' => '<?php
                    /** @param list<object> $objects */
                    function f(array $objects): int {
                        foreach ($objects as $o) {
                            if ($o instanceof ZipArchive) {
                                break;
                            }
                        }
                        return ZipArchive::CREATE;
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32'
                    . ' - ZipArchive is part of the ext-zip extension',
            ],
            'objectIsNotAnInstanceOfAClassOfTheExtensionInTheCatch' => [
                'code' => '<?php
                    function f(object $o): int {
                        try {
                            if (!$o instanceof ZipArchive) {
                                throw new Exception("not an archive");
                            }
                        } catch (Exception $_) {
                            return ZipArchive::CREATE;
                        }
                        return 0;
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:36'
                    . ' - ZipArchive is part of the ext-zip extension',
            ],
            'objectMayNotBeAnInstanceOfAClassOfTheExtensionAfterTheTry' => [
                'code' => '<?php
                    function f(object $o): int {
                        try {
                            if (!$o instanceof ZipArchive) {
                                throw new Exception("not an archive");
                            }
                        } catch (Exception $e) {
                            echo $e->getMessage();
                        }
                        return ZipArchive::CREATE;
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32'
                    . ' - ZipArchive is part of the ext-zip extension',
            ],
            'extensionCheckedOnlyInAnIfAfterTheTry' => [
                'code' => '<?php
                    function f(object $o): int {
                        try {
                            if (!$o instanceof ZipArchive) {
                                throw new Exception("not an archive");
                            }
                        } catch (Exception $e) {
                            echo $e->getMessage();
                        }
                        if (extension_loaded("zip")) {
                            echo "zip";
                        }
                        return ZipArchive::CREATE;
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32'
                    . ' - ZipArchive is part of the ext-zip extension',
            ],
            'objectMayNotBeAnInstanceOfAClassOfTheExtensionInTheFinally' => [
                'code' => '<?php
                    function f(object $o): int {
                        try {
                            if (!$o instanceof ZipArchive) {
                                throw new Exception("not an archive");
                            }
                        } finally {
                            echo ZipArchive::CREATE;
                        }
                        return 0;
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:34'
                    . ' - ZipArchive is part of the ext-zip extension',
            ],
            'extensionCheckedOnlyInAnIf' => [
                'code' => '<?php
                    function f(string $s, bool $c): int {
                        if ($c) {
                            if (!function_exists("mb_convert_encoding")) {
                                return 0;
                            }
                        }
                        return mb_strlen($s);
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32'
                    . ' - mb_strlen is part of the ext-mbstring extension',
            ],
            'new' => [
                'code' => '<?php
                    function f(): ZipArchive {
                        return new ZipArchive();
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:36',
            ],
            'staticCall' => [
                'code' => '<?php
                    function f(): ?int {
                        return IntlChar::ord("a");
                    }',
                'error_message' => 'IntlChar is part of the ext-intl extension',
            ],
            'classConstant' => [
                'code' => '<?php
                    function f(): int {
                        return ZipArchive::CREATE;
                    }',
                'error_message' => 'ZipArchive is part of the ext-zip extension',
            ],
            'extends' => [
                'code' => '<?php
                    final class Client extends SoapClient {}',
                'error_message' => 'SoapClient is part of the ext-soap extension',
            ],
            'implementsAnInterfaceOfJsonBeforePhp8' => [
                'code' => '<?php
                    final class A implements JsonSerializable {
                        public function jsonSerialize(): array {
                            return [];
                        }
                    }',
                'error_message' => 'JsonSerializable is part of the ext-json extension',
            ],
            'guardOfAnotherExtension' => [
                'code' => '<?php
                    function f(string $s): int {
                        if (extension_loaded("intl")) {
                            return mb_strlen($s);
                        }
                        return 0;
                    }',
                'error_message' => 'mb_strlen is part of the ext-mbstring extension',
            ],
            'branchWhereTheExtensionIsMissing' => [
                'code' => '<?php
                    function f(string $s): int {
                        if (!extension_loaded("mbstring")) {
                            return mb_strlen($s);
                        }
                        return 0;
                    }',
                'error_message' => 'mb_strlen is part of the ext-mbstring extension',
            ],
            'branchWhereAFunctionOfTheExtensionIsMissing' => [
                'code' => '<?php
                    function f(string $s): int {
                        if (!function_exists("iconv")) {
                            return (int) iconv_strlen($s);
                        }
                        return 0;
                    }',
                'error_message' => 'iconv_strlen is part of the ext-iconv extension',
            ],
            'functionOfTheExtensionIdenticalToFalseSaysNothingOfAnotherOne' => [
                'code' => '<?php
                    function f(): void {
                        if (function_exists("iconv") && function_exists("iconv_strlen") === false) {
                            echo (string) iconv("a", "b", "c");
                        }
                        echo (int) iconv_strlen("a");
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36',
            ],
            'functionOfTheExtensionNotIdenticalToTrueSaysNothingOfAnotherOne' => [
                'code' => '<?php
                    function f(): void {
                        if (!function_exists("iconv")) {
                            return;
                        }
                        if (function_exists("iconv_strlen") !== true) {
                            echo (string) iconv("a", "b", "c");
                        }
                        echo mb_strlen("a");
                    }',
                'error_message' => 'mb_strlen is part of the ext-mbstring extension',
            ],
            'afterTheGuardedBranch' => [
                'code' => '<?php
                    function f(string $s): int {
                        if (extension_loaded("mbstring")) {
                            echo mb_strlen($s);
                        }
                        return mb_strlen($s);
                    }',
                'error_message' => 'MissingExtensionRequirement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32',
            ],
            'extensionTheStubImageOfTheVersionDoesntBuild' => [
                'code' => '<?php
                    function f(): Redis {
                        return new Redis();
                    }',
                'error_message' => 'Redis is part of the ext-redis extension',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'bundledExtension' => [
                'code' => '<?php
                    function f(): bool {
                        return socket_create(2, 1, 6) !== false;
                    }',
                'error_message' => 'socket_create is part of the ext-sockets extension',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classOfAnExtensionOnlyItsStubDeclares' => [
                'code' => '<?php
                    function f(): Decimal\\Decimal {
                        return new Decimal\\Decimal("1");
                    }',
                'error_message' => 'Decimal\\Decimal is part of the ext-decimal extension',
            ],
            'functionOfAnExtensionOnlyItsStubDeclares' => [
                'code' => '<?php
                    function f(): array {
                        return xdebug_get_code_coverage();
                    }',
                'error_message' => 'xdebug_get_code_coverage is part of the ext-xdebug extension',
            ],
            'composerNameOfOpcache' => [
                'code' => '<?php
                    function f(): bool {
                        return opcache_get_status() !== false;
                    }',
                'error_message' => 'opcache_get_status is part of the ext-zend-opcache extension',
            ],
            'polyfillDeclaredInTheCode' => [
                'code' => '<?php
                    if (!function_exists("bcadd")) {
                        function bcadd(string $a, string $b): string {
                            return (string) ((int) $a + (int) $b);
                        }
                    }
                    echo bcadd("1", "2");',
                'error_message' => 'bcadd is part of the ext-bcmath extension',
            ],
        ];
    }
}
