<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use ReflectionFunction;

use function array_filter;
use function array_map;
use function explode;
use function function_exists;
use function implode;
use function str_replace;

use const DIRECTORY_SEPARATOR;

/**
 * Native symbols stubbed with an `@since x.y` tag are reported as undefined when analysing an
 * older PHP version without a polyfill, while analysis still uses their stubbed shape.
 */
final class NativeSymbolAvailabilityTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * Unused-result reporting needs find_unused_variables, which the data-provider harness leaves off.
     */
    public function testDiscardedDurationResultIsReported(): void
    {
        $this->project_analyzer->setPhpVersion('8.6', 'tests');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->find_unused_variables = true;
        $codebase->config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(Time\Duration $d): void {
                    $d->add(Time\Duration::fromSeconds(1));
                    $d->negate();
                    $d->seconds;
                }
            ',
        );

        $this->analyzeFile('somefile.php', new Context());

        $unused_calls = array_filter(
            IssueBuffer::getIssuesData()['somefile.php'] ?? [],
            static fn($issue): bool => $issue->type === 'UnusedMethodCall',
        );

        $this->assertCount(2, $unused_calls);
    }

    /**
     * A polyfill of a native function Psalm has no signature of (the runtime doesn't have it natively, and no stub
     * declares it) stays known with allFunctionsGlobal: imageavif() of ext-gd, and clamp() of PHP 8.6, which Psalm's
     * own symfony/polyfill-php86 defines in this process.
     */
    #[DataProvider('providerPolyfilledFunctions')]
    public function testPolyfillOfFunctionWithoutNativeSignatureIsGlobal(string $function): void
    {
        if (function_exists($function) && (new ReflectionFunction($function))->isInternal()) {
            $this->markTestSkipped($function . '() is native in this process');
        }

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->all_functions_global = true;

        $this->addFile(
            'polyfill.php',
            '<?php
                if (!function_exists("' . $function . '")) {
                    function ' . $function . '(int $i): int {
                        return $i;
                    }
                }
            ',
        );
        $this->addFile(
            'somefile.php',
            '<?php
                function f(): int {
                    return ' . $function . '(1);
                }
            ',
        );
        $codebase->addFilesToAnalyze(['polyfill.php' => 'polyfill.php']);

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string}>
     */
    public static function providerPolyfilledFunctions(): iterable
    {
        yield 'imageavif' => ['imageavif'];
        yield 'clamp' => ['clamp'];
    }

    /**
     * opcache, which the callmaps only list from PHP 7.2 on, is still dated for the functions later versions add.
     * Psalm knows such a function only through a runtime that has it.
     */
    public function testOpcacheFunctionBelowItsVersion(): void
    {
        if (!function_exists('opcache_jit_blacklist')) {
            $this->markTestSkipped('opcache_jit_blacklist() needs opcache on PHP 8.4 or later');
        }

        $this->project_analyzer->setPhpVersion('8.3', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                opcache_jit_blacklist(function (): void {});
            ',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            'Function opcache_jit_blacklist is not defined for the analysed PHP version 8.3 (it was introduced in PHP 8.4',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerFunctionsReturningNativeClasses')]
    public function testClassReturnedByNativeFunctionIsKnown(
        string $function,
        string $php_version,
        string $code,
        string $expected_type,
        array $expected_issues,
    ): void {
        if (!function_exists($function)) {
            $this->markTestSkipped($function . '() is not available');
        }

        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        $this->project_analyzer->getCodebase()->config->throw_exception = false;

        $this->addFile('somefile.php', '<?php ' . $code);

        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        self::assertSame($expected_type, $context->vars_in_scope['$object']->getId());
        self::assertSame(
            $expected_issues,
            array_map(
                static fn($issue): string => $issue->type,
                IssueBuffer::getIssuesData()['somefile.php'] ?? [],
            ),
        );
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string, string, string, list<string>}>
     */
    public static function providerFunctionsReturningNativeClasses(): iterable
    {
        $bmp = '$object = new DateTimeImmutable(); if (rand(0, 1)) { $object = imagecreatefrombmp("a.bmp"); }';

        yield 'functionAndClassAboveTheAnalysedVersion' => [
            'imagecreatefrombmp',
            '7.1',
            $bmp,
            'DateTimeImmutable|GdImage|false',
            ['UndefinedFunction'],
        ];

        yield 'classAboveTheAnalysedVersion' => [
            'imagecreatefrombmp',
            '7.4',
            $bmp,
            'DateTimeImmutable|false|resource',
            [],
        ];

        yield 'functionAndClassOfTheAnalysedVersion' => [
            'imagecreatefrombmp',
            '8.0',
            $bmp,
            'DateTimeImmutable|GdImage|false',
            [],
        ];

        yield 'polyfilledFunction' => [
            'imagecreatefrombmp',
            '7.1',
            'if (!function_exists("imagecreatefrombmp")) {
                function imagecreatefrombmp(string $file): SplFileInfo { return new SplFileInfo($file); }
            }
            ' . $bmp,
            'DateTimeImmutable|SplFileInfo',
            [],
        ];

        yield 'functionImportedUnderAnotherName' => [
            'imagecreatefrombmp',
            '8.0',
            'use function imagecreatefrombmp as load;
            $object = new DateTimeImmutable(); if (rand(0, 1)) { $object = load("a.bmp"); }',
            'DateTimeImmutable|GdImage|false',
            [],
        ];

        yield 'namespacedFunctionAboveTheAnalysedVersion' => [
            'Dom\import_simplexml',
            '8.3',
            '$object = new DateTimeImmutable();
            if (rand(0, 1)) { $object = Dom\import_simplexml(new SimpleXMLElement("<a/>")); }',
            'DateTimeImmutable|Dom\Attr|Dom\Element',
            ['UndefinedFunction'],
        ];
    }

    public function testParameterClassOfFunctionAboveTheAnalysedVersionIsKnown(): void
    {
        if (!function_exists('openssl_x509_verify')) {
            $this->markTestSkipped('openssl_x509_verify() needs openssl');
        }

        $this->project_analyzer->setPhpVersion('7.3', 'tests');

        $this->addFile('somefile.php', '<?php openssl_x509_verify("certificate", "key");');
        $this->project_analyzer->getCodebase()->scanFiles();

        self::assertTrue(
            $this->project_analyzer->getCodebase()->classlike_storage_provider->has('OpenSSLCertificate'),
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        yield 'classAvailableFromItsVersion' => [
            'code' => '<?php
                $m = new WeakMap();
                $c = $m->count();
            ',
            'assertions' => [
                '$c===' => 'int<0, max>',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'classPolyfilledBelowItsVersion' => [
            'code' => '<?php
                final class WeakMap implements Countable {
                    public function count(): int { return 0; }
                }

                $m = new WeakMap();
                $c = $m->count();
            ',
            'assertions' => [
                '$c===' => 'int',
            ],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'classPolyfilledByProjectBelowItsVersion' => [
            'code' => '<?php
                interface Stringable {
                    public function __toString(): string;
                }

                final class A implements Stringable {
                    public function __toString(): string { return ""; }
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'stubShapeKeptBelowItsVersion' => [
            'code' => '<?php
                /** @psalm-suppress UndefinedClass, UndefinedPropertyFetch */
                function f(UnitEnum $e): string {
                    return $e->name;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'guardedByPhpVersionId' => [
            'code' => '<?php
                function a(): ?object {
                    if (PHP_VERSION_ID >= 80000) {
                        return new WeakMap();
                    }

                    return null;
                }

                function b(): ?object {
                    return \\PHP_VERSION_ID >= 80000 ? new WeakMap() : null;
                }

                function c(): object {
                    if (PHP_VERSION_ID < 80000) {
                        throw new RuntimeException();
                    }

                    return new WeakMap();
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'constructorAvailableFromItsVersion' => [
            'code' => '<?php
                function f(string $s): GMP {
                    return new GMP($s, 16);
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.2',
        ];

        yield 'constructorGuardedBelowItsVersion' => [
            'code' => '<?php
                function f(string $s): ?GMP {
                    if (PHP_VERSION_ID >= 80200) {
                        return new GMP($s);
                    }

                    return null;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];

        yield 'methodUnderAVersionCompareGuard' => [
            'code' => '<?php
                /** @param ReflectionClass<object> $c */
                function a(ReflectionClass $c): bool {
                    return version_compare(PHP_VERSION, "8.2.0", ">=") && $c->isReadOnly();
                }

                /** @param ReflectionClass<object> $c */
                function b(ReflectionClass $c): bool {
                    if (version_compare(phpversion(), "8.2", "lt")) {
                        return false;
                    }

                    return $c->isReadOnly();
                }

                /** @param ReflectionClass<object> $c */
                function c(ReflectionClass $c): bool {
                    if (version_compare(\PHP_VERSION, "8.2", "<=")) {
                        return false;
                    }

                    return $c->isReadOnly();
                }

                /** @param ReflectionClass<object> $c */
                function d(ReflectionClass $c): bool {
                    $is_new = version_compare(PHP_VERSION, "8.2.0-dev", ">");

                    return $is_new ? $c->isReadOnly() : false;
                }

                function e(): void {
                    if (version_compare(PHP_VERSION, "7.4", "<")) {
                        echo "old";
                    }
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['PossiblyFalseArgument'],
            'php_version' => '8.0',
        ];

        yield 'versionCompareNarrowsPhpVersionId' => [
            'code' => '<?php
                namespace Foo;

                const PHP_VERSION = __DIR__;

                function versions(): void {
                    $above_patch = version_compare(\PHP_VERSION, "8.2.0", ">") ? PHP_VERSION_ID : 80201;
                    $above_minor = version_compare(\PHP_VERSION, "8.2", ">") ? PHP_VERSION_ID : 80200;
                    $up_to_patch = version_compare(\PHP_VERSION, "8.2.0", "<=") ? PHP_VERSION_ID : 1;
                    $up_to_minor = version_compare(\PHP_VERSION, "8.2", "le") ? PHP_VERSION_ID : 1;
                    $named = version_compare(operator: "ge", version2: "8.2.0", version1: \PHP_VERSION)
                        ? PHP_VERSION_ID
                        : 80200;
                    /** @psalm-check-type-exact $above_patch = int<80201, max> */
                    /** @psalm-check-type-exact $above_minor = int<80200, max> */
                    /** @psalm-check-type-exact $up_to_patch = int<1, 80200> */
                    /** @psalm-check-type-exact $up_to_minor = int<1, 80199> */
                    /** @psalm-check-type-exact $named = int<80200, max> */

                    $extension = version_compare((string) phpversion("json"), "8.2.0", ">=") ? PHP_VERSION_ID : 1;
                    $other_constant = version_compare(PHP_VERSION, "8.2.0", ">=") ? PHP_VERSION_ID : 1;
                    $release_candidate = version_compare(\PHP_VERSION, "8.2.0RC1", ">=") ? PHP_VERSION_ID : 1;
                    /** @psalm-check-type-exact $extension = int<1, max> */
                    /** @psalm-check-type-exact $other_constant = int<1, max> */
                    /** @psalm-check-type-exact $release_candidate = int<1, max> */
                }

                namespace Bar;

                use const Foo\PHP_VERSION as FOO_VERSION;

                function fallback(): void {
                    $global = version_compare(PHP_VERSION, "8.2.0", ">=") ? PHP_VERSION_ID : 80200;
                    $aliased = version_compare(FOO_VERSION, "8.2.0", ">=") ? PHP_VERSION_ID : 1;
                    /** @psalm-check-type-exact $global = int<80200, max> */
                    /** @psalm-check-type-exact $aliased = int<1, max> */
                }

                namespace Baz;

                use const Foo\PHP_VERSION;

                function imported(): void {
                    $imported = version_compare(PHP_VERSION, "8.2.0", ">=") ? PHP_VERSION_ID : 1;
                    /** @psalm-check-type-exact $imported = int<1, max> */
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'closureCreatedUnderAPhpVersionIdGuard' => [
            'code' => '<?php
                function a(): ?Closure {
                    if (PHP_VERSION_ID >= 80000) {
                        return function (): object {
                            return new WeakMap();
                        };
                    }

                    return null;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'typesOfAClosureUnderAPhpVersionIdGuard' => [
            'code' => '<?php
                function a(): ?Closure {
                    if (PHP_VERSION_ID >= 80000) {
                        return function (WeakMap $m): WeakMap {
                            return $m;
                        };
                    }

                    return null;
                }

                function b(): ?Closure {
                    return class_exists(WeakMap::class) ? fn(WeakMap $m): WeakMap => $m : null;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'varDocblockUnderAPhpVersionIdGuard' => [
            'code' => '<?php
                function a(object $o): void {
                    if (PHP_VERSION_ID >= 80000) {
                        /** @var WeakMap<object, int> $m */
                        $m = $o;
                        echo count($m);
                    }
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'varDocblockOfAGlobalUnderAPhpVersionIdGuard' => [
            'code' => '<?php
                function a(): void {
                    if (PHP_VERSION_ID >= 80000) {
                        /** @var WeakMap<object, int> $m */
                        global $m;
                        echo count($m);
                    }
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'foreachUnderAPhpVersionIdGuard' => [
            'code' => '<?php
                function a(object $o): void {
                    if (PHP_VERSION_ID >= 80000 && $o instanceof WeakMap) {
                        foreach ($o as $_) {
                            echo "a";
                        }
                    }
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['MixedAssignment'],
            'php_version' => '7.4',
        ];

        yield 'comparedClassOfAnObjectUnderAPhpVersionIdGuard' => [
            'code' => '<?php
                function a(object $o): int {
                    if (PHP_VERSION_ID >= 80000 && get_class($o) === WeakMap::class) {
                        return count($o);
                    }

                    return 0;
                }

                function b(object $o): int {
                    if (PHP_VERSION_ID >= 80000) {
                        switch (get_class($o)) {
                            case WeakMap::class:
                                return count($o);
                        }
                    }

                    return 0;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'returnedClassNameUnderAPhpVersionIdGuard' => [
            'code' => '<?php
                /** @return class-string|null */
                function a(): ?string {
                    if (PHP_VERSION_ID >= 80000) {
                        return "WeakMap";
                    }

                    return null;
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['LessSpecificReturnStatement', 'MoreSpecificReturnType'],
            'php_version' => '7.4',
        ];

        yield 'guardedByClassExists' => [
            'code' => '<?php
                function a(): ?object {
                    if (class_exists(WeakMap::class)) {
                        return new WeakMap();
                    }

                    return null;
                }

                function b(): object {
                    if (!class_exists("WeakMap")) {
                        throw new RuntimeException();
                    }

                    return new WeakMap();
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'objectCreatedUnderClassExistsAndUsedAfterIt' => [
            'code' => '<?php
                final class Connection {
                    private PDO $pdo;

                    public function __construct(string $dsn) {
                        if (class_exists("Pdo\\\\Sqlite")) {
                            $this->pdo = new \Pdo\Sqlite($dsn);
                        } else {
                            $this->pdo = new PDO($dsn);
                        }

                        $this->pdo->exec("PRAGMA foreign_keys = ON");
                    }
                }

                function connect(string $dsn): PDO {
                    $pdo = class_exists(\Pdo\Sqlite::class) ? new \Pdo\Sqlite($dsn) : new PDO($dsn);
                    $pdo->exec("PRAGMA foreign_keys = ON");
                    $copy = clone $pdo;
                    $copy::getAvailableDrivers();
                    array_map([$pdo, "quote"], ["a"]);

                    return $copy;
                }

                function iterate(): void {
                    $list = class_exists(\Dom\HTMLDocument::class)
                        ? \Dom\HTMLDocument::createFromString("<p>")->childNodes
                        : [];

                    foreach ($list as $_node) {
                        echo "node";
                    }
                }',
            'assertions' => [],
            'ignored_issues' => ['MissingExtensionRequirement'],
            'php_version' => '8.1',
        ];

        yield 'callMapFunctionAvailableFromItsVersion' => [
            'code' => '<?php
                $x = fdiv(1.0, 2.0);
            ',
            'assertions' => [
                '$x===' => 'float',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'callMapFunctionPolyfilledBelowItsVersion' => [
            'code' => '<?php
                if (!function_exists("fdiv")) {
                    function fdiv(float $num1, float $num2): float {
                        return $num1 / $num2;
                    }
                }

                $x = fdiv(1.0, 2.0);
            ',
            'assertions' => [
                '$x===' => 'float',
            ],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'constantAvailableFromItsVersion' => [
            'code' => '<?php
                $type = IMAGETYPE_AVIF;
            ',
            'assertions' => [
                '$type===' => '19',
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];

        // on a runtime older than PHP 8.5, which doesn't define it
        yield 'constantNewerThanTheRuntime' => [
            'code' => '<?php
                echo PHP_BUILD_DATE;
            ',
            'assertions' => [],
            'ignored_issues' => ['MixedArgument'],
            'php_version' => '8.5',
        ];

        yield 'constantGuardedBelowItsVersion' => [
            'code' => '<?php
                function image_type(): int {
                    return PHP_VERSION_ID >= 80100 ? IMAGETYPE_AVIF : IMAGETYPE_UNKNOWN;
                }

                function flags(): int {
                    if (defined("FILTER_FLAG_GLOBAL_RANGE")) {
                        return FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE;
                    }

                    return FILTER_FLAG_NO_RES_RANGE;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'constantPolyfilledInTheFunctionUsingItBelowItsVersion' => [
            'code' => '<?php
                namespace Images;

                function or_define(): int {
                    defined("IMAGETYPE_AVIF") or define("IMAGETYPE_AVIF", 19);

                    return IMAGETYPE_AVIF;
                }

                function define_in_if(): int {
                    if (!defined("IMAGETYPE_AVIF")) {
                        define("IMAGETYPE_AVIF", 19);
                    }

                    return \IMAGETYPE_AVIF;
                }

                function in_try(callable $check): int {
                    try {
                        $check();
                        define("IMAGETYPE_AVIF", 19);
                    } catch (\Exception) {
                        return 1;
                    }

                    return IMAGETYPE_AVIF;
                }

                // a constant PHP 8.5 does not know
                function unknown_to_php(): mixed {
                    if (!defined("OPENSSL_RSA_PSS_SALTLEN_AUTO")) {
                        define("OPENSSL_RSA_PSS_SALTLEN_AUTO", -2);
                    }

                    return OPENSSL_RSA_PSS_SALTLEN_AUTO;
                }

                /** @return \Closure(): int */
                function in_closure(): \Closure {
                    define("IMAGETYPE_AVIF", 19);

                    return static fn(): int => IMAGETYPE_AVIF;
                }

                final class Image {
                    public function type(): int {
                        define("IMAGETYPE_AVIF", 19);

                        return IMAGETYPE_AVIF;
                    }
                }',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'constantPolyfilledBelowItsVersion' => [
            'code' => '<?php
                if (!defined("IMAGETYPE_SVG")) {
                    define("IMAGETYPE_SVG", 21);
                }

                $type = IMAGETYPE_SVG;
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];

        yield 'callMapSymbolsGuarded' => [
            'code' => '<?php
                function a(float $f): float {
                    return PHP_VERSION_ID >= 80000 ? fdiv($f, 2.0) : $f / 2.0;
                }

                function b(ReflectionClass $r): bool {
                    if (PHP_VERSION_ID >= 80100 && $r->isEnum()) {
                        return true;
                    }

                    return false;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'methodExistsOfMethodBelowItsVersion' => [
            'code' => '<?php
                function a(ReflectionClass $r): bool {
                    if (method_exists($r, "isEnum") && $r->isEnum()) {
                        return true;
                    }

                    return false;
                }

                function b(ReflectionClass $r): bool {
                    if (!method_exists($r, "isEnum")) {
                        return false;
                    }

                    return $r->isEnum() === true;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'methodExistsOfInheritedMethodBelowItsVersion' => [
            'code' => '<?php
                /** @extends ReflectionClass<object> */
                final class R extends ReflectionClass {}

                function a(R $r): bool {
                    return method_exists($r, "isEnum") && $r->isEnum();
                }

                function b(ReflectionObject $r): bool {
                    return method_exists($r, "isEnum") && $r->isEnum();
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'foreachOverNativeTraversableBelowItsIteratorMethodsVersion' => [
            'code' => '<?php
                function f(DOMNodeList $l, DOMNamedNodeMap $m, SimpleXMLElement $x): void {
                    foreach ($l as $_node) {}
                    foreach ($m as $_attr) {}
                    foreach ($x as $_child) {}
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'oldStyleConstructorOfNativeClassBelowPhp80' => [
            'code' => '<?php
                final class H extends SoapHeader {
                    public function __construct() {
                        parent::__construct("ns", "n");
                    }
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'subclassRetypesMethodOfLaterVersion' => [
            'code' => '<?php
                final class M extends mysqli {
                    public function quote_string(int $i): int {
                        return $i;
                    }
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.2',
        ];

        yield 'subclassDeclaresMethodOfLaterVersion' => [
            'code' => '<?php
                final class M extends mysqli {
                    /**
                     * @param string $string
                     * @return string
                     */
                    public function quote_string($string) {
                        return "\'" . $this->real_escape_string($string) . "\'";
                    }
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.2',
        ];

        yield 'methodExistsOfStubbedMethodBelowItsVersion' => [
            'code' => '<?php
                function f(mysqli $m): string {
                    if (method_exists($m, "quote_string")) {
                        return $m->quote_string("a");
                    }

                    return "";
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.2',
        ];

        // PhpVersionedClasses.phpstub is parsed with the target version's grammar, so it must stay free of
        // syntax (enums) that older targets cannot parse, or all its stubs would be lost.
        yield 'versionedClassStubsLoadOnPhp74' => [
            'code' => '<?php
                function f(): ?int {
                    if (class_exists(SensitiveParameterValue::class)) {
                        return (new SensitiveParameterValue(123))->getValue();
                    }

                    return null;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '7.4',
        ];

        yield 'php86DurationAvailable' => [
            'code' => '<?php
                function f(Time\Duration $a): int {
                    $b = Time\Duration::fromSeconds(1, 500)
                        ->add(Time\Duration::fromMinutes(2))
                        ->sub(Time\Duration::fromMilliseconds(3))
                        ->negate()
                        ->absolute()
                        ->multiplyBy(2)
                        ->divideBy(2);
                    $c = Time\Duration::fromIso8601DurationString("PT1S");
                    $total = $a->seconds + $b->nanoseconds + $c->seconds;
                    if ($b->negative) {
                        return -$total;
                    }

                    return $total + Time\Duration::compare($a, $b);
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];

        yield 'php86DurationPureFactories' => [
            'code' => '<?php
                /** @psalm-pure */
                function f(int $seconds): Time\Duration {
                    return Time\Duration::fromSeconds($seconds);
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];

        yield 'php86SortDirectionAvailable' => [
            'code' => '<?php
                function f(SortDirection $d): string {
                    return match ($d) {
                        SortDirection::Ascending => "asc",
                        SortDirection::Descending => "desc",
                    };
                }

                $cases = SortDirection::cases();
            ',
            'assertions' => [
                '$cases===' => 'list{enum(SortDirection::Ascending), enum(SortDirection::Descending)}',
            ],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];

        yield 'php86PollApiAvailable' => [
            'code' => '<?php
                /** @param resource $stream */
                function f($stream): void {
                    $context = new Io\Poll\Context(Io\Poll\Backend::Auto);
                    $watcher = $context->add(
                        new StreamPollHandle($stream),
                        [Io\Poll\Event::Read, Io\Poll\Event::Write],
                        "data",
                    );
                    $watcher->modify([Io\Poll\Event::Read]);
                    $watcher->modifyEvents([Io\Poll\Event::Read]);
                    $watcher->modifyData(1);

                    foreach ($context->wait(Time\Duration::fromMilliseconds(10), 5) as $triggered) {
                        foreach ($triggered->getTriggeredEvents() as $event) {
                            if ($event === Io\Poll\Event::Read && $triggered->hasTriggered($event)) {
                                $handle = $triggered->getHandle();
                            }
                        }
                    }

                    $watcher->remove();
                    $backends = Io\Poll\Backend::getAvailableBackends();
                    $supports = $context->getBackend()->supportsEdgeTriggering();
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];

        yield 'php86PollExceptionHierarchy' => [
            'code' => '<?php
                function f(Io\Poll\Context $context): void {
                    try {
                        $context->wait();
                    } catch (Io\Poll\FailedPollWaitException $e) {
                        echo $e->getCode() === Io\Poll\FailedPollOperationException::ERROR_TIMEOUT;
                    } catch (Io\Poll\FailedPollOperationException | Io\Poll\InactiveWatcherException $e) {
                        throw $e;
                    } catch (Io\Poll\PollException $e) {
                        throw new Io\IoException("", 0, $e);
                    } catch (Time\TimeException $e) {
                        echo $e->getMessage();
                    }
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];

        $streamErrorCodeArms = implode(
            "\n                        ",
            array_map(
                static fn(string $case): string => 'StreamErrorCode::' . $case . ' => "' . $case . '",',
                explode(
                    ' ',
                    'None Generic ReadFailed WriteFailed SeekFailed SeekNotSupported FlushFailed TruncateFailed '
                    . 'ConnectFailed BindFailed ListenFailed AcceptFailed NotWritable NotReadable Disabled NotFound '
                    . 'PermissionDenied AlreadyExists InvalidPath PathTooLong OpenFailed CreateFailed DupFailed '
                    . 'UnlinkFailed RenameFailed MkdirFailed RmdirFailed StatFailed MetaFailed ChmodFailed '
                    . 'ChownFailed CopyFailed TouchFailed InvalidMode InvalidMeta ModeNotSupported Readonly '
                    . 'RecursionDetected NotImplemented NoOpener PersistentNotSupported WrapperNotFound '
                    . 'WrapperDisabled ProtocolUnsupported WrapperRegistrationFailed WrapperUnregistrationFailed '
                    . 'WrapperRestorationFailed FilterNotFound FilterFailed CastFailed CastNotSupported '
                    . 'MakeSeekableFailed BufferedDataLost NetworkSendFailed NetworkRecvFailed SslNotSupported '
                    . 'ResumptionFailed SocketPathTooLong OobNotSupported ProtocolError InvalidUrl InvalidResponse '
                    . 'InvalidHeader InvalidParam RedirectLimit AuthFailed TimeOut ArchivingFailed EncodingFailed '
                    . 'DecodingFailed InvalidFormat AllocationFailed TemporaryFileFailed LockFailed '
                    . 'LockNotSupported UserspaceNotImplemented UserspaceInvalidReturn UserspaceCallFailed',
                ),
            ),
        );

        yield 'php86StreamErrorsAvailable' => [
            'code' => '<?php
                function code(StreamErrorCode $code): string {
                    return match ($code) {
                        ' . $streamErrorCodeArms . '
                    };
                }

                function mode(StreamErrorMode $mode): int {
                    return match ($mode) {
                        StreamErrorMode::Error => 1,
                        StreamErrorMode::Exception => 2,
                        StreamErrorMode::Silent => 3,
                    };
                }

                function store(StreamErrorStore $store): int {
                    return match ($store) {
                        StreamErrorStore::Auto => 1,
                        StreamErrorStore::None => 2,
                        StreamErrorStore::NonTerminating => 3,
                        StreamErrorStore::Terminating => 4,
                        StreamErrorStore::All => 5,
                    };
                }

                function f(StreamException $e): void {
                    foreach ($e->getErrors() as $error) {
                        echo code($error->code), $error->message, $error->wrapperName, $error->severity;
                        if ($error->terminating) {
                            throw new StreamException($e->getMessage(), $e->getCode(), $e);
                        }
                    }
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];

        yield 'php86UriBuildersAvailable' => [
            'code' => '<?php
                function h(Uri\Rfc3986\UriBuilder $b, StreamError $e, Openssl\Session $s): void {}

                function rfc3986(Uri\Rfc3986\UriBuilder $builder): void {
                    $builder->reset()
                        ->setScheme("https")
                        ->setUserInfo("user:secret")
                        ->setHost("example.com")
                        ->setPort(8443)
                        ->setPath("/a")
                        ->setQuery(null)
                        ->setFragment("top")
                        ->build(null);
                }

                function whatwg(Uri\WhatWg\UrlBuilder $builder): void {
                    $builder->reset()
                        ->setScheme("https")
                        ->setUsername("user")
                        ->setPassword("secret")
                        ->setHost("example.com")
                        ->setPort(null)
                        ->setPath("/a")
                        ->setQuery("q=1")
                        ->setFragment(null)
                        ->build(null, $softErrors);
                    echo count($softErrors);
                }

                function rfc3986HostType(Uri\Rfc3986\UriHostType $type): string {
                    return match ($type) {
                        Uri\Rfc3986\UriHostType::IpV4 => "ipv4",
                        Uri\Rfc3986\UriHostType::IpV6 => "ipv6",
                        Uri\Rfc3986\UriHostType::IpVFuture => "ipvfuture",
                        Uri\Rfc3986\UriHostType::RegisteredName => "name",
                    };
                }

                function rfc3986Type(Uri\Rfc3986\UriType $type): string {
                    return match ($type) {
                        Uri\Rfc3986\UriType::AbsolutePathReference => "absolute-path",
                        Uri\Rfc3986\UriType::RelativePathReference => "relative-path",
                        Uri\Rfc3986\UriType::NetworkPathReference => "network-path",
                        Uri\Rfc3986\UriType::Uri => "uri",
                    };
                }

                function whatwgHostType(Uri\WhatWg\UrlHostType $type): string {
                    return match ($type) {
                        Uri\WhatWg\UrlHostType::IpV4 => "ipv4",
                        Uri\WhatWg\UrlHostType::IpV6 => "ipv6",
                        Uri\WhatWg\UrlHostType::Domain => "domain",
                        Uri\WhatWg\UrlHostType::Opaque => "opaque",
                        Uri\WhatWg\UrlHostType::Empty => "empty",
                    };
                }

                function whatwgEncodingMode(Uri\WhatWg\UrlPercentEncodingMode $mode): string {
                    return match ($mode) {
                        Uri\WhatWg\UrlPercentEncodingMode::Username => "username",
                        Uri\WhatWg\UrlPercentEncodingMode::Password => "password",
                        Uri\WhatWg\UrlPercentEncodingMode::OpaqueHost => "opaque-host",
                        Uri\WhatWg\UrlPercentEncodingMode::Path => "path",
                        Uri\WhatWg\UrlPercentEncodingMode::OpaquePath => "opaque-path",
                        Uri\WhatWg\UrlPercentEncodingMode::PathSegment => "path-segment",
                        Uri\WhatWg\UrlPercentEncodingMode::Query => "query",
                        Uri\WhatWg\UrlPercentEncodingMode::SpecialQuery => "special-query",
                        Uri\WhatWg\UrlPercentEncodingMode::FormQuery => "form-query",
                        Uri\WhatWg\UrlPercentEncodingMode::Fragment => "fragment",
                    };
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];

        yield 'php86OpensslAvailable' => [
            'code' => '<?php
                function f(string $pem): int {
                    try {
                        $session = Openssl\Session::import($pem, OPENSSL_ENCODING_PEM);
                        $exported = $session->export();
                        $psk = new Openssl\Psk("key", "identity");
                        $len = strlen($psk->psk) + strlen($psk->identity ?? "") + strlen($session->id);
                        $max = Openssl\Psk::MAX_PSK_LEN + Openssl\Psk::MAX_IDENTITY_LEN;
                        if ($session->isResumable() && $session->hasTicket()) {
                            $len += $session->getTimeout() + $session->getCreatedAt();
                            $len += $session->getTicketLifetimeHint() ?? 0;
                            $len += strlen($session->getProtocol() ?? "") + strlen($session->getCipher() ?? "");
                        }

                        $session->__unserialize($session->__serialize());
                        return $len + $max + strlen($exported);
                    } catch (Openssl\OpensslException $e) {
                        throw new Openssl\OpensslException($e->getMessage(), $e->getCode(), $e);
                    }
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];

        yield 'php86IntlNumberRangeFormatterAvailable' => [
            'code' => '<?php
                function f(float $start, int $end): string {
                    $formatter = IntlNumberRangeFormatter::createFromSkeleton(
                        "currency/EUR",
                        "en",
                        IntlNumberRangeFormatter::COLLAPSE_AUTO,
                        IntlNumberRangeFormatter::IDENTITY_FALLBACK_RANGE,
                    );
                    $text = $formatter->format($start, $end);
                    if ($formatter->getErrorCode() !== 0) {
                        return $formatter->getErrorMessage();
                    }

                    return $text . IntlNumberRangeFormatter::COLLAPSE_NONE
                        . IntlNumberRangeFormatter::COLLAPSE_UNIT
                        . IntlNumberRangeFormatter::COLLAPSE_ALL
                        . IntlNumberRangeFormatter::IDENTITY_FALLBACK_SINGLE_VALUE
                        . IntlNumberRangeFormatter::IDENTITY_FALLBACK_APPROXIMATELY
                        . IntlNumberRangeFormatter::IDENTITY_FALLBACK_APPROXIMATELY_OR_SINGLE_VALUE;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];

        yield 'php86SnmpEnumsAvailable' => [
            'code' => '<?php
                function mib(Snmp\Mib $option): int {
                    return match ($option) {
                        Snmp\Mib::AllowUnderscores => 1,
                        Snmp\Mib::CommentTerm => 2,
                        Snmp\Mib::Replace => 3,
                    };
                }

                function oidOutput(Snmp\OidOutput $format): int {
                    return match ($format) {
                        Snmp\OidOutput::Suffix => 1,
                        Snmp\OidOutput::Module => 2,
                        Snmp\OidOutput::Full => 3,
                        Snmp\OidOutput::Numeric => 4,
                        Snmp\OidOutput::Ucd => 5,
                        Snmp\OidOutput::None => 6,
                    };
                }

                function output(Snmp\Output $option): int {
                    return match ($option) {
                        Snmp\Output::NumericIndex => 1,
                        Snmp\Output::EnumPrint => 2,
                        Snmp\Output::EscapeQuotes => 3,
                        Snmp\Output::QuickPrint => 4,
                        Snmp\Output::NumericTimeticks => 5,
                        Snmp\Output::HexText => 6,
                        Snmp\Output::DontPrintUnits => 7,
                        Snmp\Output::ExtendedIndex => 8,
                    };
                }

                function stringOutput(Snmp\StringOutput $format): int {
                    return match ($format) {
                        Snmp\StringOutput::Guess => 1,
                        Snmp\StringOutput::Ascii => 2,
                        Snmp\StringOutput::Hex => 3,
                    };
                }

                $cases = Snmp\Mib::cases();
            ',
            'assertions' => [
                '$cases===' => 'list{enum(Snmp\Mib::AllowUnderscores), enum(Snmp\Mib::CommentTerm), '
                    . 'enum(Snmp\Mib::Replace)}',
            ],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];

        yield 'php86SodiumXofStatesAvailable' => [
            'code' => '<?php
                function shake128(string $m): string {
                    $s = sodium_crypto_xof_shake128_init();
                    sodium_crypto_xof_shake128_update($s, $m);
                    return sodium_crypto_xof_shake128_squeeze(clone $s, 32);
                }

                function shake256(string $m): string {
                    $s = sodium_crypto_xof_shake256_init();
                    sodium_crypto_xof_shake256_update($s, $m);
                    return sodium_crypto_xof_shake256_squeeze($s, 32);
                }

                function turboshake128(string $m): string {
                    $s = sodium_crypto_xof_turboshake128_init(1);
                    sodium_crypto_xof_turboshake128_update($s, $m);
                    return sodium_crypto_xof_turboshake128_squeeze($s, 32);
                }

                function turboshake256(string $m): string {
                    $s = sodium_crypto_xof_turboshake256_init(null);
                    sodium_crypto_xof_turboshake256_update($s, $m);
                    return sodium_crypto_xof_turboshake256_squeeze($s, 32);
                }

                $state = sodium_crypto_xof_shake128_init();
            ',
            'assertions' => [
                '$state===' => 'SodiumCryptoXofShake128State',
            ],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];

        yield 'php86GlobalConstantsAreDefined' => [
            'code' => '<?php
                $blockBytes = SODIUM_CRYPTO_XOF_SHAKE128_BLOCKBYTES;
                $filterMode = ARRAY_FILTER_USE_VALUE;
                $addrinfoError = EAI_AGAIN;
            ',
            'assertions' => [
                '$blockBytes===' => '168',
                '$filterMode===' => '0',
                '$addrinfoError===' => 'int',
            ],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];

        yield 'php85GlobalConstantsAreDefined' => [
            'code' => '<?php
                $follow = CURLFOLLOW_ALL;
                $buildDate = PHP_BUILD_DATE;
                $ethernetProtocol = ETH_P_ALL;
            ',
            'assertions' => [
                '$follow===' => '1',
                '$buildDate===' => 'string',
                '$ethernetProtocol===' => 'int',
            ],
            'ignored_issues' => [],
            'php_version' => '8.5',
        ];

        // on a runtime older than PHP 8.4, which doesn't define them
        yield 'php84DomConstantsAreDefined' => [
            'code' => '<?php
                $ns = Dom\HTML_NO_DEFAULT_NS;
                $err = \Dom\INDEX_SIZE_ERR;
            ',
            'assertions' => [
                '$ns===' => '2147483648',
                '$err===' => '1',
            ],
            'ignored_issues' => [],
            'php_version' => '8.4',
        ];

        yield 'stubConstantWithAVarDocblockHasTheDocblockType' => [
            'code' => '<?php
                $icuVersion = INTL_ICU_VERSION;
            ',
            'assertions' => [
                '$icuVersion===' => 'string',
            ],
            'ignored_issues' => [],
            'php_version' => '8.5',
        ];

        yield 'php83DateExceptionsAvailable' => [
            'code' => '<?php
                function f(string $s): ?DateTimeImmutable {
                    try {
                        return new DateTimeImmutable($s);
                    } catch (DateMalformedStringException $e) {
                        $exception = $e;
                        return null;
                    }
                }

                function g(DateError $e, DateRangeError $r, DateObjectError $o, DateInvalidTimeZoneException $z): void {}

                function h(
                    DateInvalidOperationException $o,
                    DateMalformedIntervalStringException $i,
                    DateMalformedPeriodStringException $p
                ): void {}
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.3',
        ];

        yield 'php84NewClassesAvailable' => [
            'code' => '<?php
                /** @psalm-pure */
                function money(BcMath\Number $a): string {
                    [$quotient, $remainder] = $a->add("1.5")->mul(2, 2)->divmod(3);

                    return $quotient->round(1, RoundingMode::HalfEven)->value . $remainder->scale;
                }

                /** @psalm-pure */
                function constant_value(ReflectionConstant $c): string {
                    return $c->getName() . $c->getShortName() . ($c->isDeprecated() ? "!" : "");
                }

                function bucket(StreamBucket $b): string {
                    return $b->data . $b->datalen;
                }

                function interval(): Random\IntervalBoundary {
                    return Random\IntervalBoundary::ClosedOpen;
                }

                function f(RequestParseBodyException $e, Dba\Connection $d, Odbc\Connection $c, Odbc\Result $r): void {}

                function hook(): string {
                    return PropertyHookType::Get->value;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.4',
        ];

        yield 'php84PdoDriverSubclassesAvailable' => [
            'code' => '<?php
                /** @psalm-pure */
                function sqlite_flags(): int {
                    return Pdo\Sqlite::OPEN_READONLY | Pdo\Sqlite::OPEN_CREATE;
                }

                /** @psalm-pure */
                function escape(Pdo\Pgsql $db, string $name): string {
                    return $db->escapeIdentifier($name);
                }

                function mysql(Pdo\Mysql $db): int {
                    return $db->getWarningCount() + Pdo\Mysql::ATTR_USE_BUFFERED_QUERY;
                }

                function others(Pdo\Odbc $o, Pdo\Dblib $d, Pdo\Firebird $f): int {
                    return Pdo\Odbc::ATTR_ASSUME_UTF8 + Pdo\Dblib::ATTR_QUERY_TIMEOUT + Pdo\Firebird::getApiVersion();
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.4',
        ];

        yield 'php84DomClassesAvailable' => [
            'code' => '<?php
                /** @psalm-capabilities read-props */
                function text(Dom\Text $t, Dom\DocumentType $type): string {
                    $entity = $type->entities->item(0);

                    return $t->substringData(0, 3) . $t->wholeText . $type->name
                        . ($entity instanceof Dom\Entity ? (string) $entity->notationName : "");
                }

                /** @psalm-pure */
                function implementation(Dom\Implementation $i): Dom\HTMLDocument {
                    return $i->createHTMLDocument("title");
                }

                function nodes(
                    Dom\CDATASection $c,
                    Dom\ProcessingInstruction $p,
                    Dom\Comment $comment,
                    Dom\EntityReference $r,
                    Dom\Notation $n,
                    Dom\NamespaceInfo $info
                ): string {
                    return $p->target . $n->systemId . (string) $info->prefix . Dom\AdjacentPosition::AfterEnd->value;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.4',
        ];

        yield 'php85UriAvailable' => [
            'code' => '<?php
                /** @psalm-pure */
                function rfc3986(string $s): ?string {
                    $uri = Uri\Rfc3986\Uri::parse($s);
                    if ($uri === null) {
                        return null;
                    }

                    $other = $uri->withPath("/a")->withQuery("b=c");

                    return $other->equals($uri, Uri\UriComparisonMode::IncludeFragment) ? $uri->getHost() : $other->toString();
                }

                /** @psalm-pure */
                function whatwg(string $s): string {
                    $url = new Uri\WhatWg\Url($s, null, $softErrors);
                    foreach ($softErrors as $error) {
                        if ($error->type === Uri\WhatWg\UrlValidationErrorType::PortInvalid) {
                            return $error->context;
                        }
                    }

                    return $url->toAsciiString();
                }

                function invalid(Uri\WhatWg\InvalidUrlException $e, Uri\UriError $error, Uri\UriException $base): array {
                    return $e->errors;
                }

                function filter(Filter\FilterFailedException $e): Filter\FilterException {
                    return $e;
                }

                function format(IntlListFormatter $formatter): string|false {
                    return $formatter->format(["a", "b"]);
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.5',
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        yield 'classBelowItsVersion' => [
            'code' => '<?php
                $m = new WeakMap();
            ',
            'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:26 - WeakMap is not'
                . ' defined for the analysed PHP version 7.4 (it was introduced in PHP 8.0);'
                . ' define a polyfill (symfony/polyfill-php80 ships some of the symbols of that version), or raise'
                . ' the analysed PHP version',
            'error_levels' => [],
            'php_version' => '7.4',
        ];

        yield 'methodUnderAVersionCompareGuardOfAnOlderVersion' => [
            'code' => '<?php
                /** @param ReflectionClass<object> $c */
                function a(ReflectionClass $c): bool {
                    return version_compare(PHP_VERSION, "8.2.0", ">=") && $c->isReadOnly();
                }

                /** @param ReflectionClass<object> $c */
                function b(ReflectionClass $c): bool {
                    return version_compare(PHP_VERSION, "8.1", ">=") && $c->isReadOnly();
                }
            ',
            'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:77',
            'error_levels' => [],
            'php_version' => '8.0',
        ];

        yield 'constructorBelowItsVersion' => [
            'code' => '<?php
                $n = new GMP("5");
            ',
            'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:22 - Method'
                . ' GMP::__construct is not defined for the analysed PHP version 8.1 (it was introduced in PHP 8.2',
            'error_levels' => [],
            'php_version' => '8.1',
        ];

        yield 'constructorSignatureCheckedFromItsVersion' => [
            'code' => '<?php
                $n = new GMP("5", 10, 1);
            ',
            'error_message' => 'TooManyArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:22 - Too many'
                . ' arguments for GMP::__construct - expecting 2 but saw 3',
            'error_levels' => [],
            'php_version' => '8.2',
        ];

        yield 'constantBelowItsVersion' => [
            'code' => '<?php
                $date = PHP_BUILD_DATE;
            ',
            'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:25 - Constant'
                . ' PHP_BUILD_DATE is not defined for the analysed PHP version 8.1 (it was introduced in PHP 8.5);'
                . ' define a polyfill (symfony/polyfill-php85 ships some of the symbols of that version), or raise'
                . ' the analysed PHP version',
            'error_levels' => [],
            'php_version' => '8.1',
        ];

        yield 'constantReadBelowItsVersionBeforeTheFunctionDefinesIt' => [
            'code' => '<?php
                function type(): int {
                    $type = IMAGETYPE_SVG;
                    define("IMAGETYPE_SVG", 21);

                    return $type;
                }',
            'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:29 - Constant'
                . ' IMAGETYPE_SVG is not defined for the analysed PHP version 8.3',
            'error_levels' => [],
            'php_version' => '8.3',
        ];

        yield 'constantBelowItsVersionDefinedInOneBranch' => [
            'code' => '<?php
                function type(bool $define): int {
                    if ($define) {
                        define("IMAGETYPE_AVIF", 19);
                    }

                    return IMAGETYPE_AVIF;
                }',
            'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:28 - Constant'
                . ' IMAGETYPE_AVIF is not defined for the analysed PHP version 8.0',
            'error_levels' => [],
            'php_version' => '8.0',
        ];

        yield 'constantReadBelowItsVersionInALoopBeforeItsDefine' => [
            'code' => '<?php
                function f(): void {
                    while (rand(0, 1)) {
                        echo IMAGETYPE_AVIF;
                        define("IMAGETYPE_AVIF", 19);
                    }
                }',
            'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:30 - Constant'
                . ' IMAGETYPE_AVIF is not defined for the analysed PHP version 8.0',
            'error_levels' => [],
            'php_version' => '8.0',
        ];

        yield 'constantReadBelowItsVersionInTheCatchOfItsDefine' => [
            'code' => '<?php
                function f(callable $g): int {
                    try {
                        $g();
                        define("IMAGETYPE_AVIF", 19);
                    } catch (Exception) {
                        return IMAGETYPE_AVIF;
                    }

                    return 1;
                }',
            'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Constant'
                . ' IMAGETYPE_AVIF is not defined for the analysed PHP version 8.0',
            'error_levels' => [],
            'php_version' => '8.0',
        ];

        yield 'constantReadBelowItsVersionWhereItIsNotDefined' => [
            'code' => '<?php
                function auto(): mixed {
                    if (!defined("OPENSSL_RSA_PSS_SALTLEN_AUTO")) {
                        return OPENSSL_RSA_PSS_SALTLEN_AUTO;
                    }

                    return null;
                }',
            'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Constant'
                . ' OPENSSL_RSA_PSS_SALTLEN_AUTO is not defined for the analysed PHP version 8.5',
            'error_levels' => [],
            'php_version' => '8.5',
        ];

        yield 'windowsOnlyConstantBelowItsVersion' => [
            'code' => '<?php
                $event = PHP_WINDOWS_EVENT_CTRL_C;
            ',
            'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:26 - Constant'
                . ' PHP_WINDOWS_EVENT_CTRL_C is not defined for the analysed PHP version 7.3 (it was introduced in PHP'
                . ' 7.4',
            'error_levels' => [],
            'php_version' => '7.3',
        ];

        yield 'namespacedConstantBelowItsVersion' => [
            'code' => '<?php
                $ns = Dom\HTML_NO_DEFAULT_NS;
            ',
            'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:23 - Constant'
                . ' Dom\HTML_NO_DEFAULT_NS is not defined for the analysed PHP version 8.3 (it was introduced in PHP'
                . ' 8.4',
            'error_levels' => [],
            'php_version' => '8.3',
        ];

        yield 'callableOfAClassBelowItsVersion' => [
            'code' => '<?php
                array_map([\Pdo\Sqlite::class, "quote"], ["a"]);
            ',
            'error_message' => 'UndefinedClass',
            'error_levels' => ['InvalidStaticInvocation', 'MissingExtensionRequirement'],
            'php_version' => '8.1',
        ];

        yield 'callableOfAClassNamedByAStringBelowItsVersion' => [
            'code' => '<?php
                function take(callable $c): void {}
                take(["Pdo\\\\Sqlite", "getAvailableDrivers"]);
            ',
            'error_message' => 'UndefinedClass',
            'error_levels' => ['MissingExtensionRequirement'],
            'php_version' => '8.1',
        ];

        yield 'docblockClassBelowItsVersion' => [
            'code' => '<?php
                /** @param WeakMap<object, int> $m */
                function f($m): void {}
            ',
            'error_message' => 'UndefinedDocblockClass',
            'error_levels' => [],
            'php_version' => '7.4',
        ];

        yield 'closureTypeUnderAGuardForAnOlderVersion' => [
            'code' => '<?php
                function a(): ?Closure {
                    if (PHP_VERSION_ID >= 70400) {
                        return function (WeakMap $m): void {};
                    }

                    return null;
                }
            ',
            'error_message' => 'UndefinedClass',
            'error_levels' => [],
            'php_version' => '7.4',
        ];

        yield 'interfaceBelowItsVersion' => [
            'code' => '<?php
                final class A implements Stringable {
                    public function __toString(): string { return ""; }
                }
            ',
            'error_message' => 'UndefinedClass',
            'error_levels' => [],
            'php_version' => '7.4',
        ];

        yield 'propertyInheritsItsClassVersion' => [
            'code' => '<?php
                /** @psalm-suppress UndefinedClass */
                function f(UnitEnum $e): string {
                    return $e->name;
                }
            ',
            'error_message' => 'UndefinedPropertyFetch',
            'error_levels' => [],
            'php_version' => '8.0',
        ];

        yield 'attributeBelowItsVersion' => [
            'code' => '<?php
                // No polyfill and analysing below 8.5, so #[\NoDiscard] is not available: Psalm
                // reports it as an undefined attribute class (enforcement is orthogonal).
                #[\NoDiscard]
                function f(): int { return 1; }

                $x = f();
                echo $x;
            ',
            'error_message' => 'UndefinedAttributeClass',
            'error_levels' => [],
            'php_version' => '8.0',
        ];

        yield 'guardedForAnOlderVersion' => [
            'code' => '<?php
                function a(): ?object {
                    if (PHP_VERSION_ID < 80000) {
                        return new WeakMap();
                    }

                    return null;
                }
            ',
            'error_message' => 'UndefinedClass',
            'error_levels' => [],
            'php_version' => '7.4',
        ];

        yield 'callMapFunctionBelowItsVersion' => [
            'code' => '<?php
                $x = fdiv(1.0, 2.0);
            ',
            'error_message' => 'Function fdiv is not defined for the analysed PHP version 7.4'
                . ' (it was introduced in PHP 8.0',
            'error_levels' => [],
            'php_version' => '7.4',
        ];

        yield 'callMapMethodBelowItsVersion' => [
            'code' => '<?php
                function f(ReflectionClass $r): bool {
                    return $r->isEnum();
                }
            ',
            'error_message' => 'Method ReflectionClass::isEnum is not defined for the analysed PHP version 8.0'
                . ' (it was introduced in PHP 8.1',
            'error_levels' => [],
            'php_version' => '8.0',
        ];

        yield 'inheritedMethodBelowItsVersion' => [
            'code' => '<?php
                function f(ReflectionObject $r): bool {
                    return $r->isEnum();
                }
            ',
            'error_message' => 'Method ReflectionObject::isEnum is not defined for the analysed PHP version 8.0'
                . ' (it was introduced in PHP 8.1',
            'error_levels' => [],
            'php_version' => '8.0',
        ];

        yield 'domMethodBelowItsVersion' => [
            'code' => '<?php
                function f(DOMElement $e): void {
                    $e->remove();
                }
            ',
            'error_message' => 'Method DOMElement::remove is not defined for the analysed PHP version 7.4'
                . ' (it was introduced in PHP 8.0',
            'error_levels' => [],
            'php_version' => '7.4',
        ];

        yield 'explicitIteratorMethodBelowItsVersion' => [
            'code' => '<?php
                function f(DOMNodeList $l): Iterator {
                    return $l->getIterator();
                }
            ',
            'error_message' => 'Method DOMNodeList::getIterator is not defined for the analysed PHP version 7.4'
                . ' (it was introduced in PHP 8.0',
            'error_levels' => [],
            'php_version' => '7.4',
        ];

        yield 'subclassDeclaresMethodInItsVersion' => [
            'code' => '<?php
                final class M extends mysqli {
                    /** @return string */
                    public function quote_string($string) {
                        return "\'" . $this->real_escape_string($string) . "\'";
                    }
                }
            ',
            'error_message' => 'ImmutableDependency',
            'error_levels' => [],
            'php_version' => '8.6',
        ];

        yield 'stubbedMethodBelowItsVersion' => [
            'code' => '<?php
                function f(mysqli $m): string {
                    return $m->quote_string("a");
                }
            ',
            'error_message' => 'Method mysqli::quote_string is not defined for the analysed PHP version 8.2'
                . ' (it was introduced in PHP 8.6',
            'error_levels' => [],
            'php_version' => '8.2',
        ];

        yield 'methodExistsOfStubbedMethodInItsVersion' => [
            'code' => '<?php
                function f(mysqli $m): string {
                    if (method_exists($m, "quote_string")) {
                        return $m->quote_string("a");
                    }

                    return "";
                }
            ',
            'error_message' => 'RedundantCondition',
            'error_levels' => [],
            'php_version' => '8.6',
        ];

        yield 'php86DurationBelowItsVersion' => [
            'code' => '<?php
                function f(Time\Duration $d): void {}
            ',
            'error_message' => 'UndefinedClass',
            'error_levels' => [],
            'php_version' => '8.5',
        ];

        yield 'php86PollApiBelowItsVersion' => [
            'code' => '<?php
                $context = new Io\Poll\Context();
            ',
            'error_message' => 'UndefinedClass',
            'error_levels' => [],
            'php_version' => '8.5',
        ];

        yield 'php86DurationPropertyIsReadonly' => [
            'code' => '<?php
                function f(Time\Duration $d): void {
                    $d->seconds = 1;
                }
            ',
            'error_message' => 'InaccessibleProperty',
            'error_levels' => [],
            'php_version' => '8.6',
        ];

        yield 'php86DurationNotInstantiable' => [
            'code' => '<?php
                $d = new Time\Duration();
            ',
            'error_message' => 'InaccessibleMethod',
            'error_levels' => [],
            'php_version' => '8.6',
        ];

        yield 'php86SortDirectionNonExhaustiveMatch' => [
            'code' => '<?php
                function f(SortDirection $d): string {
                    return match ($d) {
                        SortDirection::Ascending => "asc",
                    };
                }
            ',
            'error_message' => 'UnhandledMatchCondition',
            'error_levels' => [],
            'php_version' => '8.6',
        ];

        $classesNewIn86 = [
            'StreamError' => 'StreamError',
            'StreamException' => 'StreamException',
            'UriBuilder' => 'Uri\Rfc3986\UriBuilder',
            'UrlBuilder' => 'Uri\WhatWg\UrlBuilder',
            'OpensslSession' => 'Openssl\Session',
            'OpensslPsk' => 'Openssl\Psk',
            'OpensslException' => 'Openssl\OpensslException',
            'IntlNumberRangeFormatter' => 'IntlNumberRangeFormatter',
            'SodiumCryptoXofShake128State' => 'SodiumCryptoXofShake128State',
            'SodiumCryptoXofShake256State' => 'SodiumCryptoXofShake256State',
            'SodiumCryptoXofTurboshake128State' => 'SodiumCryptoXofTurboshake128State',
            'SodiumCryptoXofTurboshake256State' => 'SodiumCryptoXofTurboshake256State',
            'SortDirection' => 'SortDirection',
            'IoPollBackend' => 'Io\Poll\Backend',
            'IoPollEvent' => 'Io\Poll\Event',
            'StreamErrorCode' => 'StreamErrorCode',
            'StreamErrorMode' => 'StreamErrorMode',
            'StreamErrorStore' => 'StreamErrorStore',
            'UriHostType' => 'Uri\Rfc3986\UriHostType',
            'UriType' => 'Uri\Rfc3986\UriType',
            'UrlHostType' => 'Uri\WhatWg\UrlHostType',
            'UrlPercentEncodingMode' => 'Uri\WhatWg\UrlPercentEncodingMode',
            'SnmpMib' => 'Snmp\Mib',
            'SnmpOidOutput' => 'Snmp\OidOutput',
            'SnmpOutput' => 'Snmp\Output',
            'SnmpStringOutput' => 'Snmp\StringOutput',
        ];

        foreach ($classesNewIn86 as $case => $class) {
            yield 'php86' . $case . 'BelowItsVersion' => [
                'code' => '<?php
                    function f(' . $class . ' $c): void {}
                ',
                'error_message' => $class . ' is not defined for the analysed PHP version 8.5'
                    . ' (it was introduced in PHP 8.6',
                'error_levels' => [],
                'php_version' => '8.5',
            ];
        }

        $classesNewBefore86 = [
            '8.3' => [
                'DateError', 'DateObjectError', 'DateRangeError', 'DateException', 'DateInvalidOperationException',
                'DateInvalidTimeZoneException', 'DateMalformedIntervalStringException',
                'DateMalformedPeriodStringException', 'DateMalformedStringException', 'Random\IntervalBoundary',
            ],
            '8.4' => [
                'RequestParseBodyException', 'BcMath\Number', 'Dba\Connection', 'Dom\Implementation',
                'Dom\DtdNamedNodeMap', 'Dom\AdjacentPosition', 'Dom\CharacterData', 'Dom\Text', 'Dom\CDATASection',
                'Dom\ProcessingInstruction', 'Dom\Comment', 'Dom\DocumentType', 'Dom\Entity', 'Dom\EntityReference',
                'Dom\Notation', 'Dom\NamespaceInfo', 'Odbc\Connection', 'Odbc\Result', 'Pcntl\QosClass', 'Pdo\Dblib',
                'Pdo\Firebird', 'Pdo\Mysql', 'Pdo\Odbc', 'Pdo\Pgsql', 'Pdo\Sqlite', 'ReflectionConstant', 'Soap\Url',
                'Soap\Sdl', 'RoundingMode', 'StreamBucket', 'PropertyHookType',
            ],
            '8.5' => [
                'Uri\UriException', 'Uri\UriError', 'Uri\InvalidUriException', 'Uri\UriComparisonMode',
                'Uri\Rfc3986\Uri', 'Uri\WhatWg\InvalidUrlException', 'Uri\WhatWg\UrlValidationErrorType',
                'Uri\WhatWg\UrlValidationError', 'Uri\WhatWg\Url', 'Filter\FilterException',
                'Filter\FilterFailedException', 'IntlListFormatter',
            ],
        ];

        $previous_versions = ['8.3' => '8.2', '8.4' => '8.3', '8.5' => '8.4'];
        foreach ($classesNewBefore86 as $version => $classes) {
            foreach ($classes as $class) {
                yield 'php' . str_replace('.', '', $version) . str_replace('\\', '', $class) . 'BelowItsVersion' => [
                    'code' => '<?php
                        function f(' . $class . ' $c): void {}
                    ',
                    'error_message' => $class . ' is not defined for the analysed PHP version '
                        . $previous_versions[$version] . ' (it was introduced in PHP ' . $version,
                    'error_levels' => [],
                    'php_version' => $previous_versions[$version],
                ];
            }
        }

        yield 'php85IntlListFormatterFormatRecordsTheError' => [
            'code' => '<?php
                /** @psalm-pure */
                function format(IntlListFormatter $formatter): string|false {
                    return $formatter->format(["a", "b"]);
                }
            ',
            'error_message' => 'ImpureMethodCall',
            'error_levels' => [],
            'php_version' => '8.5',
        ];

        yield 'php84DomNodeRemovalWritesTheParent' => [
            'code' => '<?php
                /** @psalm-pure */
                function remove(Dom\Text $t): Dom\Text {
                    $t->remove();

                    return $t;
                }
            ',
            'error_message' => 'ImpureMethodCall',
            'error_levels' => [],
            'php_version' => '8.4',
        ];

        yield 'php84PgsqlCopyIsIo' => [
            'code' => '<?php
                /** @psalm-pure */
                function rows(Pdo\Pgsql $db): array|false {
                    return $db->copyToArray("t");
                }
            ',
            'error_message' => 'ImpureMethodCall',
            'error_levels' => [],
            'php_version' => '8.4',
        ];

        yield 'php86OpensslSessionIdIsReadonly' => [
            'code' => '<?php
                function f(Openssl\Session $s): void {
                    $s->id = "other";
                }
            ',
            'error_message' => 'InaccessibleProperty',
            'error_levels' => [],
            'php_version' => '8.6',
        ];

        yield 'php86StreamErrorIsImmutable' => [
            'code' => '<?php
                function f(StreamError $e): void {
                    $e->severity = 1;
                }
            ',
            'error_message' => 'InaccessibleProperty',
            'error_levels' => [],
            'php_version' => '8.6',
        ];

        yield 'php86IntlNumberRangeFormatterNotInstantiable' => [
            'code' => '<?php
                $f = new IntlNumberRangeFormatter();
            ',
            'error_message' => 'InaccessibleMethod',
            'error_levels' => [],
            'php_version' => '8.6',
        ];

        yield 'php86SodiumXofStateNotInstantiable' => [
            'code' => '<?php
                $s = new SodiumCryptoXofShake128State();
            ',
            'error_message' => 'InaccessibleMethod',
            'error_levels' => [],
            'php_version' => '8.6',
        ];

        yield 'php86SodiumXofStatesAreDistinct' => [
            'code' => '<?php
                function f(SodiumCryptoXofShake256State $s): string {
                    return sodium_crypto_xof_shake128_squeeze($s, 32);
                }
            ',
            'error_message' => 'InvalidArgument',
            'error_levels' => [],
            'php_version' => '8.6',
        ];

        yield 'dateExceptionBelowItsVersion' => [
            'code' => '<?php
                function f(string $s): ?DateInterval {
                    try {
                        return DateInterval::createFromDateString($s) ?: null;
                    } catch (DateMalformedIntervalStringException $e) {
                        return null;
                    }
                }
            ',
            'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:30 -'
                . ' DateMalformedIntervalStringException is not defined for the analysed PHP version 8.2'
                . ' (it was introduced in PHP 8.3',
            'error_levels' => [],
            'php_version' => '8.2',
        ];
    }
}
