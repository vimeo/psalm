<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\MethodComparator;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\InvalidCodeAnalysisWithIssuesTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_count_values;
use function array_filter;
use function array_map;
use function array_values;
use function dirname;
use function getcwd;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_ends_with;

use const DIRECTORY_SEPARATOR;

final class MethodSignatureTest extends TestCase
{
    use InvalidCodeAnalysisWithIssuesTestTrait;
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    /**
     * A class a stub declares is not internal, and the check of a parameter against the builtin one doesn't run the
     * autoloader to find that out: both parents are loaded alike, whether or not the child overrides a method
     */
    public function testNativeParamTypeOfAStubbedClassDoesNotRunTheAutoloader(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.3', 'tests');

        $autoloaded = [];
        /** @psalm-capabilities read-props|write-this-props|write-refs */
        $autoloader = static function (string $class_name) use (&$autoloaded): void {
            $autoloaded[] = $class_name;
        };

        $this->addStubFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'stubs' . DIRECTORY_SEPARATOR . 'stubbed.phpstub',
            '<?php
                class StubbedParentOfAnOverride { public function m(object $o): void {} }
                class StubbedParentOfNoOverride { public function m(object $o): void {} }',
        );

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class ChildOverriding extends StubbedParentOfAnOverride {
                    public function m(object $o): void {}
                }

                final class ChildNotOverriding extends StubbedParentOfNoOverride {}',
        );

        spl_autoload_register($autoloader);

        try {
            $this->analyzeFile($file_path, new Context());
        } finally {
            spl_autoload_unregister($autoloader);
        }

        $loaded = array_count_values($autoloaded);

        self::assertSame($loaded['StubbedParentOfNoOverride'] ?? 0, $loaded['StubbedParentOfAnOverride'] ?? 0);
    }

    public function testStubNativeReturnWithoutGeneratedMetadata(): void
    {
        $this->project_analyzer->setPhpVersion('8.5', 'tests');
        self::assertNull(InternalCallMapHandler::getSignatureReturnType('Ds\\Collection::isEmpty'));
        $this->addFile(
            'somefile.php',
            '<?php
                use Ds\\Collection;

                function size(Collection $c): int {
                    return $c->count();
                }

                final class Bag {
                    /** @psalm-mutation-free */
                    public function isEmpty(): int {
                        return 1;
                    }
                }',
        );
        $this->analyzeFile('somefile.php', new Context());
        $codebase = $this->project_analyzer->getCodebase();
        $implementer = $codebase->classlike_storage_provider->get('Bag');
        $guide = $codebase->classlike_storage_provider->get('Ds\\Collection');
        $method = $implementer->methods['isempty'];
        self::assertNotNull($method->location);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MethodSignatureMismatch');
        MethodComparator::compare(
            $codebase,
            null,
            $implementer,
            $guide,
            $method,
            $guide->methods['isempty'],
            'Bag',
            $method->visibility,
            $method->location,
            [],
        );
    }

    public function testLibraryDocblockVariadicParamDoesNotRequireAnOverrideParam(): void
    {
        $this->testConfig->throw_exception = false;
        $library_dir = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $library_dir . 'library-interface.php',
            '<?php
                interface Query
                {
                    /** @param string ...$tags */
                    public function hasAllTags(): bool;
                }',
        );

        $this->addFile(
            $library_dir . 'library-class.php',
            '<?php
                class BaseQuery implements Query
                {
                    public function hasAllTags(): bool
                    {
                        return func_get_args() !== [];
                    }
                }',
        );

        $this->addFile(
            $file_path,
            '<?php
                final class MyQuery extends BaseQuery
                {
                    public function useQuery(): bool
                    {
                        return $this->hasAllTags("a", "b");
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        $codebase = $this->project_analyzer->getCodebase();
        self::assertTrue($codebase->classExists('BaseQuery'));
        self::assertCount(
            1,
            $codebase->classlike_storage_provider->get('Query')->methods['hasalltags']->params,
        );

        self::assertSame(
            [],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testCallmapOnlyNativeReturnRequiresSignature(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        // Declare the API without its native type, as extension stubs need not duplicate callmap metadata.
        $this->addStubFile(
            'mysqli-result.phpstub',
            '<?php
                /** @template TValue */
                class mysqli_result {
                    /** @return false|float|int|null|string */
                    public function fetch_column(int $column = 0) {}
                }',
        );
        $this->addFile(
            'somefile.php',
            '<?php
                /** @extends mysqli_result<array<string, mixed>> */
                abstract class Result extends mysqli_result {
                    /** @return int */
                    public function fetch_column(int $column = 0) {
                        return 1;
                    }
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MethodSignatureMustProvideReturnType');
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMismatchingParamShowsExactCallMapGuideType(): void
    {
        // without the extension stub, the callmap type of the guide method is not overridden by a stub
        $config = TestConfig::loadFromXML(dirname(__DIR__), '<?xml version="1.0"?><psalm></psalm>');
        self::assertInstanceOf(TestConfig::class, $config);
        $config->disableExtension('dom');
        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );
        $this->project_analyzer->setPhpVersion('7.4', 'tests');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:49 - Argument 1 of D::loadXML'
            . ' has wrong type \'int\', expecting \'non-empty-string\' as defined by DOMDocument::loadXML',
        );

        $this->addFile(
            self::$src_dir_path . 'somefile.php',
            '<?php
                final class D extends DOMDocument {
                    public function loadXML(int $source, int $options = 0): bool { return true; }
                }',
        );
        $this->analyzeFile(self::$src_dir_path . 'somefile.php', new Context());
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerLegacyTentativeReturnVersions(): iterable
    {
        return ['php74' => ['7.4'], 'php80' => ['8.0']];
    }

    #[DataProvider('providerLegacyTentativeReturnVersions')]
    public function testLegacyVersionDoesNotRequireTentativeReturnSignature(string $php_version): void
    {
        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        // The regression introduced a level-8 native-signature error, independently of PHPDoc compatibility.
        $this->project_analyzer->getConfig()->level = 8;
        $this->addFile(
            'somefile.php',
            '<?php
                /** @extends LimitIterator<int, string, Iterator<int, string>> */
                final class Window extends LimitIterator {
                    /** @psalm-capabilities read-props */
                    public function getPosition() { return 0; }
                }',
        );
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testExtendSoapClientWithDocblockTypes(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                class A extends SoapClient
                {
                   /**
                     * @param string $function_name
                     * @param array<mixed> $arguments
                     * @param array<mixed> $options default null
                     * @param array|SoapHeader $input_headers default null
                     * @param array<mixed> $output_headers default null
                     * @return mixed
                     */
                    public function __soapCall(
                        $function_name,
                        $arguments,
                        $options = [],
                        $input_headers = [],
                        &$output_headers = []
                    ) {
                        return $_GET["foo"];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testExtendSoapClientWithNoDocblockTypes(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                class C extends SoapClient
                {
                    public function __soapCall(
                        string $function_name,
                        $arguments,
                        $options = [],
                        $input_headers = [],
                        &$output_headers = []
                    ) {
                        return $_GET["foo"];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testExtendSoapClientWithParamType(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                class C extends SoapClient
                {
                    public function __soapCall(
                        string $function_name,
                        $arguments,
                        $options = [],
                        $input_headers = [],
                        &$output_headers = []
                    ) {
                        return $_GET["foo"];
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMismatchingCovariantReturnIn73(): void
    {
        $this->expectExceptionMessage('MethodSignatureMismatch');
        $this->expectException(CodeException::class);

        $this->project_analyzer->setPhpVersion('7.3', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    function foo(): C {
                        return new C();
                    }
                }
                class B extends A {
                    function foo(): D {
                        return new D();
                    }
                }
                class C {}
                class D extends C {}',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMismatchingCovariantReturnIn74(): void
    {
        $this->project_analyzer->setPhpVersion('7.4', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    function foo(): C {
                        return new C();
                    }
                }
                class B extends A {
                    function foo(): D {
                        return new D();
                    }
                }
                class C {}
                class D extends C {}',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMismatchingCovariantReturnIn73WithSelf(): void
    {
        $this->expectExceptionMessage('MethodSignatureMismatch');
        $this->expectException(CodeException::class);

        $this->project_analyzer->setPhpVersion('7.3', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    function foo(): self {
                        return new A();
                    }
                }
                class B extends A {
                    function foo(): self {
                        return new B();
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMismatchingCovariantReturnIn74WithSelf(): void
    {
        $this->project_analyzer->setPhpVersion('7.4', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    function foo(): self {
                        return new A();
                    }
                }
                class B extends A {
                    function foo(): self {
                        return new B();
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMismatchingCovariantParamIn73(): void
    {
        $this->expectExceptionMessage('MethodSignatureMismatch');
        $this->expectException(CodeException::class);

        $this->project_analyzer->setPhpVersion('7.3', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    public function foo(D $d) : void {}
                }
                class B extends A {
                    public function foo(C $c): void {}
                }

                class C {}
                class D extends C {}',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMismatchingCovariantParamIn74(): void
    {
        $this->project_analyzer->setPhpVersion('7.4', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    public function foo(D $d) : void {}
                }
                class B extends A {
                    public function foo(C $c): void {}
                }

                class C {}
                class D extends C {}',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testExtendDocblockParamTypeWithWrongDocblockParam(): void
    {
        $this->expectExceptionMessage('ImplementedParamTypeMismatch');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                class A extends SoapClient
                {
                   /**
                     * @param string $function_name
                     * @param string $arguments
                     * @param array<mixed> $options default null
                     * @param array<mixed> $input_headers default null
                     * @param array<mixed> $output_headers default null
                     * @return mixed
                     */
                    public function __soapCall(
                        $function_name,
                        $arguments,
                        $options = [],
                        $input_headers = [],
                        &$output_headers = []
                    ) {

                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testExtendDocblockParamTypeWithWrongParam(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MethodSignatureMismatch');

        $this->addFile(
            'somefile.php',
            '<?php
                class A extends SoapClient
                {
                    public function __soapCall(
                        $function_name,
                        string $arguments,
                        $options = [],
                        $input_headers = [],
                        &$output_headers = []
                    ) {

                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testOverrideOfAMethodInheritingADocblockBroaderThanItsNativeParamIsComparedWithTheNativeOne(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                interface I {
                    /**
                     * @param object $record
                     */
                    public function preSaveRevision(stdClass $record): void;
                }

                class Base implements I {
                    /**
                     * {@inheritdoc}
                     */
                    public function preSaveRevision(stdClass $record): void {}
                }

                class Node extends Base {
                    public function preSaveRevision(stdClass $record): void {}
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        // Node matches the native param of Base, which is what it overrides: only the docblock of the interface
        // is broader than the native param, and it is reported where the interface is implemented
        self::assertSame(
            [
                "Parameter \$record has wrong type 'object', should be 'stdClass'",
                "Argument 1 of Base::preSaveRevision has the more specific type 'stdClass', expecting 'object' as"
                    . ' defined by I::preSaveRevision',
                "Argument 1 of Node::preSaveRevision has the more specific type 'stdClass', expecting 'object' as"
                    . ' defined by I::preSaveRevision',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testParamTypeAddedToAnUntypedParamOfTheOverriddenMethodIsReported(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                abstract class A {
                    /** @param mixed $arg */
                    abstract public function run($arg, string $b): void;
                    /** @param mixed $x */
                    public static function s($x): void {}
                    /** @param mixed ...$rest */
                    public function v(...$rest): void {}
                    /** @param string $d */
                    public function documented($d): void {}
                }

                final class B extends A {
                    public function run(array|false $arg, string $b): void {}
                    public static function s(int $x): void {}
                    public function v(int ...$rest): void {}
                    public function documented(string $d): void {}
                }

                interface I {
                    /** @param mixed $x */
                    public function i($x): void;
                }

                final class J implements I {
                    public function i(int $x): void {}
                }

                trait T {
                    /** @param mixed $x */
                    abstract public function t($x): void;
                }

                final class K {
                    use T;
                    public function t(int $x): void {}
                }

                abstract class Ctor {
                    /** @param mixed $x */
                    abstract public function __construct($x);
                }

                final class CtorImpl extends Ctor {
                    public function __construct(int $x) {}
                }

                abstract class C {
                    /** @param int $x */
                    abstract public function f($x): void;
                }

                final class D extends C {
                    public function f(string $x): void {}
                }

                final class E extends C {
                    /** @psalm-suppress ImplementedParamTypeMismatch */
                    public function f(string $x): void {}
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        // PHP: "Declaration of B::run(array|false $arg, string $b) must be compatible with A::run($arg, string $b)"
        self::assertSame(
            [
                "MethodSignatureMismatch: Argument 1 of B::run has wrong type 'array<array-key, mixed>|false',"
                    . " expecting 'mixed' as defined by A::run",
                "MethodSignatureMismatch: Argument 1 of B::s has wrong type 'int', expecting 'mixed' as defined by"
                    . ' A::s',
                "MethodSignatureMismatch: Argument 1 of B::v has wrong type 'int', expecting 'mixed' as defined by"
                    . ' A::v',
                "MethodSignatureMismatch: Argument 1 of B::documented has wrong type 'string', expecting 'mixed' as"
                    . ' defined by A::documented',
                "MethodSignatureMismatch: Argument 1 of J::i has wrong type 'int', expecting 'mixed' as defined by"
                    . ' I::i',
                "TraitMethodSignatureMismatch: Argument 1 of K::t has wrong type 'int', expecting 'mixed' as defined"
                    . ' by T::t',
                "ConstructorSignatureMismatch: Argument 1 of CtorImpl::__construct has wrong type 'int', expecting"
                    . " 'mixed' as defined by Ctor::__construct",
                "MethodSignatureMismatch: Argument 1 of D::f has wrong type 'string', expecting 'mixed' as defined by"
                    . ' C::f',
                "MethodSignatureMismatch: Argument 1 of E::f has wrong type 'string', expecting 'mixed' as defined by"
                    . ' C::f',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                array_values(array_filter(
                    IssueBuffer::getIssuesDataForFile($file_path),
                    static fn(IssueData $issue): bool => str_ends_with($issue->type, 'SignatureMismatch'),
                )),
            ),
        );
    }

    public function testOverrideOfAMethodDocumentedWithAToStringObjectIsComparedWithItsNativeStringParam(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class Foo {
                    public function __toString(): string { return "foo"; }
                }

                interface I {
                    /** @param Foo $x */
                    public function m($x): void;
                }

                class A implements I {
                    public function m(string $x): void {}
                }

                final class B extends A {
                    /** @param non-empty-string $x */
                    public function m($x): void {}
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        // the docblock of I does not document the native string param of A: an object is not a string
        self::assertSame(
            [
                "Argument 1 of A::m has wrong type 'string', expecting 'Foo' as defined by I::m",
                "Argument 1 of A::m has wrong type 'string', expecting 'mixed' as defined by I::m",
                "Argument 1 of B::m has wrong type 'non-empty-string', expecting 'Foo' as defined by I::m",
                "Argument 1 of B::m has the more specific type 'non-empty-string', expecting 'string' as defined by"
                    . ' A::m',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerInheritedPseudoMethodMismatch')]
    public function testInheritedPseudoMethodMismatchIsReportedOnlyWhereItIsIntroduced(
        string $code,
        array $expected_issues,
        ?string $parents_code = null,
    ): void {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        if ($parents_code !== null) {
            $this->addFile(self::$src_dir_path . 'parents.php', $parents_code);
        }

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            $expected_issues,
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2?: string}>
     * @psalm-pure
     */
    public static function providerInheritedPseudoMethodMismatch(): iterable
    {
        $makeable = '<?php
            trait Makeable {
                /**
                 * @param mixed ...$arguments
                 * @return static
                 */
                public static function make(...$arguments) {
                    throw new LogicException();
                }
            }
            abstract class Element { use Makeable; }
            /**
             * @method static static make(string $name, string|null $attribute = null)
             */
            abstract class Field extends Element {}
            /**
             * @method static static make(string $name, string|null $attribute = null)
             */
            class Heading extends Field {}';

        return [
            'chainOfClassesRedeclaringTheMethod' => [
                $makeable . '
                    final class DangerHeading extends Heading {}',
                [
                    'MoreSpecificImplementedParamType: Argument 1 of Field::make has the more specific type'
                        . " 'string', expecting 'mixed' as defined by Makeable::make",
                    'MethodSignatureMismatch: Method Field::make has more required parameters than parent method'
                        . ' Makeable::make',
                    'MoreSpecificImplementedParamType: Argument 1 of Heading::make has the more specific type'
                        . " 'string', expecting 'mixed' as defined by Makeable::make",
                    'MethodSignatureMismatch: Method Heading::make has more required parameters than parent method'
                        . ' Makeable::make',
                ],
            ],
            'parentsOutsideTheAnalyzedFile' => [
                '<?php
                    final class DangerHeading extends Heading {}',
                [],
                $makeable,
            ],
            'methodOfATraitMeetingAMethodOfTheParent' => [
                '<?php
                    /**
                     * @method static void create(string $a, string $b)
                     */
                    trait Creates {}
                    class Factory { public static function create(): void {} }
                    class UsesTrait extends Factory { use Creates; }
                    class InheritsTrait extends UsesTrait {}',
                [
                    'MethodSignatureMismatch: Method UsesTrait::create has more required parameters than parent'
                        . ' method Factory::create',
                ],
            ],
            'interfaceAddedBySubclass' => [
                '<?php
                    interface Contract { public function run(int $a): void; }
                    /**
                     * @method void run(string $a, string $b)
                     */
                    class Dispatcher { public function __call(string $n, array $a) { return null; } }
                    abstract class AddsContract extends Dispatcher implements Contract {}
                    abstract class InheritsContract extends AddsContract {}',
                [
                    "ImplementedParamTypeMismatch: Argument 1 of AddsContract::run has wrong type 'string',"
                        . " expecting 'int' as defined by Contract::run",
                    'MethodSignatureMismatch: Method AddsContract::run has more required parameters than parent'
                        . ' method Contract::run',
                ],
            ],
            'chainOfInterfaces' => [
                '<?php
                    interface Base { public function go(): void; }
                    /**
                     * @method void go(string $a, string $b)
                     */
                    interface Child extends Base {}
                    interface GrandChild extends Child {}',
                [
                    'MethodSignatureMismatch: Method Child::go has more required parameters than parent method'
                        . ' Base::go',
                ],
            ],
            'interfaceWithSeveralParents' => [
                '<?php
                    interface Base { public function go(): void; }
                    interface Other {}
                    /**
                     * @method void go(string $a, string $b)
                     */
                    interface Mid extends Base {}
                    interface Leaf extends Other, Mid {}',
                [
                    'MethodSignatureMismatch: Method Mid::go has more required parameters than parent method'
                        . ' Base::go',
                ],
            ],
            'parentWithARealMethodAndAPseudoOne' => [
                '<?php
                    /**
                     * @method void foo(string $a, string $b)
                     */
                    class A { public function foo(): void {} }
                    class B extends A {}
                    class C extends B {}',
                [
                    'MethodSignatureMismatch: Method A::foo has more required parameters than parent method A::foo',
                ],
            ],
            'parentWithAMethodOfATrait' => [
                '<?php
                    trait T { public function foo(int $x): void {} }
                    /**
                     * @method void foo(string $x)
                     */
                    abstract class P { use T; }
                    abstract class C extends P {}
                    abstract class D extends C {}',
                [
                    "ImplementedParamTypeMismatch: Argument 1 of P::foo has wrong type 'string', expecting 'int'"
                        . ' as defined by T::foo',
                ],
            ],
            'parentWithAStaticMethodOfATrait' => [
                '<?php
                    trait T { public static function foo(int $x): void {} }
                    /**
                     * @method static void foo(string $x)
                     */
                    abstract class P { use T; }
                    abstract class C extends P {}
                    abstract class D extends C {}',
                [
                    "ImplementedParamTypeMismatch: Argument 1 of P::foo has wrong type 'string', expecting 'int'"
                        . ' as defined by T::foo',
                ],
            ],
            'grandparentWithAMethodOfATrait' => [
                '<?php
                    trait T { public function foo(int $x): void {} }
                    abstract class G { use T; }
                    /**
                     * @method void foo(string $x)
                     */
                    abstract class P extends G {}
                    abstract class C extends P {}',
                [
                    "ImplementedParamTypeMismatch: Argument 1 of P::foo has wrong type 'string', expecting 'int'"
                        . ' as defined by T::foo',
                ],
            ],
            'parentWithAMethodOfATraitMadeProtected' => [
                '<?php
                    trait T { public function foo(int $x): void {} }
                    /**
                     * @method void foo(string $x)
                     */
                    abstract class P { use T { foo as protected; } }
                    abstract class C extends P {}',
                [],
            ],
            'staticMethodNextToAnInheritedInstanceOne' => [
                '<?php
                    class G { public function foo(): void {} }
                    /**
                     * @method void foo()
                     */
                    class P extends G {}
                    /**
                     * @method static void foo(string $a, string $b)
                     */
                    class C extends P {}',
                [
                    'MethodSignatureMismatch: Method C::foo has more required parameters than parent method'
                        . ' G::foo',
                ],
            ],
        ];
    }

    public function testPseudoMethodOfAnInterfaceWithAnUndefinedParentIsNotCompared(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @method void foo(string $a)
                 */
                interface J extends MissingInterface {}',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['UndefinedClass: Class, interface or enum named MissingInterface does not exist'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'builtinMethodParamKeptOrWidenedByAnOverride' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, string> */
                    final class A implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet($offset): mixed { return ""; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    /**
                     * @extends SplObjectStorage<object, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class H extends SplObjectStorage {
                        public function attach(object $object, mixed $info = null): void {}
                    }

                    /**
                     * @extends SplObjectStorage<object, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class W extends SplObjectStorage {
                        public function attach(mixed $object, mixed $info = null): void {}
                    }

                    /**
                     * @extends SplObjectStorage<object, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class V extends SplObjectStorage {
                        public function attach(mixed ...$objects): void {}
                    }

                    final class F extends SplFileObject {
                        /** @psalm-capabilities read-props|write-this-props|write-refs|io */
                        public function flock(int $operation, mixed &$wouldBlock = null): bool { return true; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'widenedParamOfAMethodOfABuiltinInterface' => [
                'code' => '<?php
                    final class Handler implements SessionHandlerInterface
                    {
                        public function close(): bool { return true; }
                        public function destroy(string|int $id): bool { return true; }
                        public function gc(int|float $max_lifetime): int|false { return 0; }
                        public function open(mixed $path, ?string $name): bool { return true; }
                        public function read(Stringable|string $id): string|false { return ""; }
                        public function write(string $id, array|string $data): bool { return true; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramTypeAddedWhereTheOverriddenMethodIsNotCompared' => [ // #11689
                'code' => '<?php
                    class A {
                        /** @param mixed $x */
                        public function __construct($x) {}
                        /** @param mixed $x */
                        private function p($x): void {}
                        /** @param mixed $x */
                        public function accepted($x): void {}
                        /** @param mixed $x */
                        public function same($x): void {}
                    }

                    final class B extends A {
                        public function __construct(int $x) {}
                        private function p(int $x): void {}
                        public function accepted(mixed $x): void {}
                        /** @param mixed $x */
                        public function same($x): void {}
                    }

                    trait T {
                        /** @param mixed $x */
                        public function u($x): void {}
                    }

                    final class K {
                        use T;
                        public function u(int $x): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedMethod', 'UnusedParam'],
                'php_version' => '8.0',
            ],
            'overrideWithAConditionalReturnOnAParameterKeepsItsTemplateBoundedByTheInheritedType' => [
                'code' => '<?php
                    interface LocatorInterface {
                        /**
                         * @param bool $first
                         * @return string|array
                         */
                        public function locate(string $name, $first = true);
                    }

                    final class Locator implements LocatorInterface {
                        /**
                         * @return ($first is true ? string : list<string>)
                         */
                        #[Override]
                        public function locate(string $name, $first = true): string|array {
                            return $first ? $name : [$name];
                        }
                    }

                    $many = (new Locator())->locate("a", false);',
                'assertions' => [
                    '$many===' => 'list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'overrideWithAConditionalReturnOnAParameterOfATemplateTypeOfTheOverriddenMethod' => [
                'code' => '<?php
                    interface LocatorInterface {
                        /**
                         * @template TFirst as bool
                         * @param TFirst $first
                         * @return (TFirst is true ? string : array)
                         */
                        public function locate(string $name, bool $first = true);
                    }

                    final class Locator implements LocatorInterface {
                        /**
                         * @return ($first is true ? string : list<string>)
                         */
                        #[Override]
                        public function locate(string $name, bool $first = true): string|array {
                            return $first ? $name : [$name];
                        }
                    }

                    function any(): bool {
                        return (bool) rand(0, 1);
                    }

                    $one = (new Locator())->locate("a");
                    $many = (new Locator())->locate("a", false);
                    $any = (new Locator())->locate("a", any());',
                'assertions' => [
                    '$one===' => 'string',
                    '$many===' => 'list<string>',
                    '$any===' => 'list<string>|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'overrideWithAConditionalReturnOnAParameterOfATemplateTypeOfTheOverriddenClass' => [
                'code' => '<?php
                    /** @template C */
                    interface P {
                        /** @param C $x */
                        public function f($x): mixed;
                    }

                    /** @implements P<int|string> */
                    final class Q implements P {
                        /** @return ($x is int ? list<int> : string) */
                        #[Override]
                        public function f($x): array|string {
                            return is_int($x) ? [$x] : $x;
                        }
                    }

                    $string = (new Q())->f("s");
                    $ints = (new Q())->f(1);',
                'assertions' => [
                    '$string===' => 'string',
                    '$ints===' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'overrideWithoutADocblockTakesTheTemplateOfTheOverriddenMethod' => [
                'code' => '<?php
                    interface LocatorInterface {
                        /**
                         * @template TFirst as bool
                         * @param TFirst $first
                         * @return (TFirst is true ? string : list<string>)
                         */
                        public function locate(string $name, bool $first = true);
                    }

                    final class Locator implements LocatorInterface {
                        #[Override]
                        public function locate(string $name, bool $first = true): string|array {
                            return $first ? $name : [$name];
                        }
                    }

                    $many = (new Locator())->locate("a", false);',
                'assertions' => [
                    '$many===' => 'list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'pureGeneratorImplementingAnIterableReturnType' => [
                'code' => '<?php
                    interface I {
                        /** @return iterable<string, int> */
                        public static function provide(): iterable;
                    }

                    final class C implements I {
                        /** @psalm-pure */
                        public static function provide(): iterable {
                            yield "a" => 1;
                        }
                    }',
            ],
            'methodAnnotationNarrowingTheReturnTypeOfANativeMethodNeedsNoSignature' => [
                'code' => '<?php
                    /**
                     * @method int getCode()
                     */
                    class A extends RuntimeException
                    {
                        public function __construct(string $message = \'\', int $code = 0, ?Throwable $previous = null, array $context = [])
                        {
                            parent::__construct($message, $code, $previous);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticTypeArgumentMatchesInheritedReturnType' => [
                'code' => '<?php
                    /** @template T */
                    interface Getter {
                        /** @return T */
                        public function get(): mixed;
                    }

                    /** @implements Getter<static> */
                    class Node implements Getter {
                        public function get(): static {
                            return $this;
                        }
                    }

                    final class Leaf extends Node {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticTypeArgumentMatchesDocumentedReturnType' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, static> */
                    abstract class Bag implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        /** @return static */
                        public function offsetGet(mixed $offset): static { return $this; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }

                    final class SubBag extends Bag {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticTypeArgumentMatchesDocumentedParamType' => [
                'code' => '<?php
                    /** @template T */
                    interface Setter {
                        /** @param T $value */
                        public function set(mixed $value): void;
                    }

                    /** @implements Setter<static> */
                    class Node implements Setter {
                        /** @param static $value */
                        public function set(mixed $value): void {}
                    }

                    final class Leaf extends Node {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'parametersDocumentedByDifferentAncestorsAreInheritedEach' => [
                'code' => '<?php
                    interface Source {
                        /**
                         * @param list<string> $names
                         */
                        public function merge(array $names, array $counts): int;
                    }

                    abstract class Middle implements Source {
                        /**
                         * @param array<string, int> $counts
                         */
                        #[Override]
                        public function merge(array $names, array $counts): int {
                            return 0;
                        }
                    }

                    final class Leaf extends Middle {
                        #[Override]
                        public function merge($names, $counts): int {
                            /** @psalm-check-type-exact $names = list<string> */
                            /** @psalm-check-type-exact $counts = array<string, int> */
                            return count($names) + count($counts);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MoreSpecificImplementedParamType'],
                'php_version' => '8.3',
            ],
            'overrideOfAMethodDocumentedByTheInterfaceItImplements' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @param Closure $c
                         * @psalm-param Closure():string $c
                         */
                        public function foo(Closure $c): void;
                    }

                    class A implements I {
                        public function foo(Closure $c): void {}
                    }

                    class B extends A {
                        /**
                         * @param Closure $c
                         * @psalm-param Closure():string $c
                         */
                        public function foo(Closure $c): void {}
                    }',
            ],
            'overrideOfAMethodDocumentedByTheInterfaceKeepsTheParamOfItsParent' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @no-named-arguments
                         * @param Closure $c
                         * @psalm-param Closure():string $c
                         */
                        public function foo(Closure $c, array &$a): void;
                    }

                    class A implements I {
                        public function foo(Closure $d, array &$a): void {}
                    }

                    class B extends A {
                        /**
                         * @param Closure $d
                         * @psalm-param Closure():string $d
                         */
                        public function foo(Closure $d, array &$a): void {}
                    }',
            ],
            'disableNamedArgumentsOnClassImplementingParameterlessMethods' => [
                'code' => '<?php
                    /**
                     * @no-named-arguments
                     * @implements IteratorAggregate<int, int>
                     */
                    final class C implements Countable, IteratorAggregate {
                        public function count(): int {
                            return 0;
                        }

                        public function getIterator(): Iterator {
                            return new ArrayIterator([]);
                        }

                        public function __toString(): string {
                            return "";
                        }
                    }',
            ],
            'disableNamedArgumentsInOverrideOfParameterlessMethod' => [
                'code' => '<?php
                    class A {
                        public function foo(): void {}
                        public function bar(): void {}
                    }

                    final class B extends A {
                        /** @no-named-arguments */
                        public function foo(): void {}

                        /** @no-named-arguments */
                        public function bar(int ...$_args): void {}
                    }',
            ],
            'overrideDocumentingSomeParamsKeepsItsOwnType' => [
                'code' => '<?php
                    class Repository {
                        /**
                         * @param string|null $key
                         * @param bool $strict
                         */
                        public function flag($key = null, $strict = false): bool {
                            return $strict || $key !== null;
                        }
                    }

                    final class CachedRepository extends Repository {
                        /**
                         * @param bool|int $strict
                         */
                        #[\Override]
                        public function flag($key = null, $strict = false): bool {
                            /** @psalm-check-type-exact $key = string|null */;
                            /** @psalm-check-type-exact $strict = bool|int */;

                            return false;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'overrideDocumentingSomeParamsInheritsTheOthersFromTheParent' => [
                'code' => '<?php
                    class Repository {
                        /**
                         * @param string|null $key
                         * @param bool $default
                         * @param bool $strict
                         */
                        public function flag($key = null, $default = false, $strict = false): bool {
                            return $default || $strict || $key !== null;
                        }
                    }

                    final class CachedRepository extends Repository {
                        /**
                         * @inheritDoc
                         * @param bool $strict
                         */
                        #[\Override]
                        public function flag($key = null, $default = false, $strict = false): bool {
                            /** @psalm-check-type-exact $key = string|null */;
                            /** @psalm-check-type-exact $default = bool */;
                            /** @psalm-check-type-exact $strict = bool */;

                            return false;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeKeepsWhatAPartiallyDocumentedOverrideWidensItsNativeTypeWith' => [
                'code' => '<?php
                    final class D {}

                    interface I {
                        /** @param D|null $d */
                        public function decide(?D $d = null): bool;
                    }

                    final class M implements I {
                        /** @param bool $x */
                        #[\Override]
                        public function decide(bool|D|null $d = null, bool $x = false): bool {
                            /** @psalm-check-type-exact $d = bool|D|null */;
                            if (\is_bool($d)) {
                                $x = $d;
                            }
                            return $x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeKeepsWhatAnUndocumentedOverrideWidensItsNativeTypeWith' => [
                'code' => '<?php
                    final class D {}

                    interface I {
                        /** @param D|null $d */
                        public function decide(?D $d = null): bool;
                    }

                    final class M implements I {
                        #[\Override]
                        public function decide(bool|D|null $d = null): bool {
                            /** @psalm-check-type-exact $d = bool|D|null */;
                            return \is_bool($d);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeRefinesOnlyThePartOfTheWidenedNativeTypeThatTheParentDocuments' => [
                'code' => '<?php
                    class P {
                        /** @param positive-int $x */
                        public function f(int $x): void {}
                    }

                    final class Q extends P {
                        #[\Override]
                        public function f(int|string $x): void {
                            /** @psalm-check-type-exact $x = positive-int|string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeStillRefinesAnOverrideWithTheSameNativeType' => [
                'code' => '<?php
                    class P {
                        /** @param positive-int $x */
                        public function f(int $x): void {}
                    }

                    final class Q extends P {
                        /** @return void */
                        #[\Override]
                        public function f(int $x): void {
                            /** @psalm-check-type-exact $x = positive-int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeOfAParameterWithoutNativeTypeRefinesTheOverride' => [
                'code' => '<?php
                    class P {
                        /** @param positive-int $x */
                        public function f($x): void {}
                    }

                    final class Q extends P {
                        /** @return void */
                        #[\Override]
                        public function f(int $x): void {
                            /** @psalm-check-type-exact $x = positive-int */;
                        }
                    }',
                'assertions' => [],
                // the override adds a native type, which is reported on its own
                'ignored_issues' => ['MethodSignatureMismatch'],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeOfAnOverrideWidenedToMixedIsMixed' => [
                'code' => '<?php
                    final class D {
                        public function foo(): void {}
                    }

                    interface I {
                        /** @param D|null $d */
                        public function decide(?D $d = null): void;
                    }

                    final class M implements I {
                        #[\Override]
                        public function decide(mixed $d = null): void {
                            /** @psalm-check-type-exact $d = mixed */;
                            $d->foo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall'],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeCombinesWithTheWidenedNativeType' => [
                'code' => '<?php
                    class P {
                        /** @param positive-int|false $x */
                        public function f(int|false $x): void {}
                    }

                    final class Q extends P {
                        #[\Override]
                        public function f(int|bool $x): void {
                            /** @psalm-check-type-exact $x = bool|positive-int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeKeepsWhatAnotherDocumentingParentNativelyAcceptsButDocumentsOut' => [
                'code' => '<?php
                    interface A {
                        /** @param positive-int $x */
                        public function f(int|string $x, int $y): void;
                    }

                    interface B {
                        /** @param positive-int $x */
                        public function f(int $x, int $y): void;
                    }

                    final class C implements A, B {
                        /** @param int $y */
                        #[\Override]
                        public function f(int|string $x, int $y): void {
                            /** @psalm-check-type-exact $x = positive-int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeOfAnUndocumentedOverrideKeepsWhatAnotherParentDocumentsOut' => [
                'code' => '<?php
                    final class D {}

                    interface I {
                        /** @param D|null $d */
                        public function decide(?D $d = null): void;
                    }

                    interface K {
                        /** @param D|null $d */
                        public function decide(bool|D|null $d = null): void;
                    }

                    final class M implements I, K {
                        #[\Override]
                        public function decide(bool|D|null $d = null): void {
                            /** @psalm-check-type-exact $d = D|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeOfAnUndocumentedOverrideKeepsWhatAnotherParentDocumentsOutInEitherOrder' => [
                'code' => '<?php
                    final class D {}

                    interface I {
                        /** @param D|null $d */
                        public function decide(?D $d = null): void;
                    }

                    interface K {
                        /** @param D|null $d */
                        public function decide(bool|D|null $d = null): void;
                    }

                    final class M implements K, I {
                        #[\Override]
                        public function decide(bool|D|null $d = null): void {
                            /** @psalm-check-type-exact $d = D|null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeOfAParentNativeTypeIsNotWidenedByTheSameClass' => [
                'code' => '<?php
                    class A {}
                    final class B extends A {}

                    class P extends A {
                        /** @param B $x */
                        public function f(parent $x): void {}
                    }

                    final class Q extends P {
                        #[\Override]
                        public function f(A $x): void {
                            /** @psalm-check-type-exact $x = B */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeOfASelfNativeTypeIsNotWidenedByTheSameClass' => [
                'code' => '<?php
                    class P {
                        /** @param static $x */
                        public function f(self $x): void {}
                    }

                    final class Q extends P {
                        #[\Override]
                        public function f(P $x): void {
                            /** @psalm-check-type-exact $x = Q */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeThatTheNativeTypeDoesNotContainIsNotApplied' => [
                'code' => '<?php
                    class P {
                        /** @param string $x */
                        public function g($x, int $y): void {}
                    }

                    final class Q extends P {
                        /** @param positive-int $y */
                        #[\Override]
                        public function g(int $x, int $y): void {
                            /** @psalm-check-type-exact $x = int */;
                            /** @psalm-check-type-exact $y = positive-int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ImplementedParamTypeMismatch', 'MoreSpecificImplementedParamType', 'MethodSignatureMismatch'],
                'php_version' => '8.3',
            ],
            'inheritedParamTypeThatTheNativeTypeDoesNotContainIsNotInTheFirstClassCallable' => [
                'code' => '<?php
                    class P {
                        /** @param string $x */
                        public function g($x, int $y): void {}
                    }

                    final class Q extends P {
                        /** @param positive-int $y */
                        #[\Override]
                        public function g(int $x, int $y): void {}
                    }

                    $c = (new Q)->g(...);
                    /** @psalm-check-type-exact $c = Closure(int, positive-int):void */;',
                'assertions' => [],
                'ignored_issues' => ['ImplementedParamTypeMismatch', 'MoreSpecificImplementedParamType', 'MethodSignatureMismatch'],
                'php_version' => '8.3',
            ],
            'unrelatedInterfacesDocumentingAParameterAlikeGiveTheOverrideTheirType' => [
                'code' => '<?php
                    interface A {
                        /** @param int $x */
                        public function f($x): void;
                    }

                    interface B {
                        /** @param int $x */
                        public function f($x): void;
                    }

                    final class C implements A, B {
                        /** @return void */
                        #[\Override]
                        public function f($x): void {
                            /** @psalm-check-type-exact $x = int */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'variadicParameterTakesTheOmittedParameters' => [
                'code' => '<?php
                    interface I {
                        public function a(int $x, int $y): void;
                        public function b(int $x = 1): void;
                    }

                    final class V implements I {
                        public function a(int ...$x): void {}
                        public function b(int ...$x): void {}
                    }

                    abstract class P {
                        abstract public function a(int $x, int $y): void;
                    }

                    final class Q extends P {
                        public function a(int ...$x): void {}
                    }',
            ],
            'variadicParameterReplacedByAnOptionalOneAndAVariadicOne' => [
                'code' => '<?php
                    class A { public function f(int ...$all): void {} }
                    class B extends A { public function f(int $first = 0, int|string ...$rest): void {} }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'parameterNamedAsInOneOfTheInterfacesOfTheClassUsingTheMethod' => [
                'code' => '<?php
                    interface I { public function f(int $a): void; }
                    interface J { public function f(int $b): void; }

                    trait T { public function f(int $b): void {} }
                    final class FromTrait implements I, J { use T; }

                    class P { public function f(int $b): void {} }
                    final class FromParent extends P implements I, J {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pseudoMethodHasNoNativeSignature' => [
                'code' => '<?php
                    /**
                     * @extends ArrayIterator<int, string>
                     * @method string current()
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Names extends ArrayIterator {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'pseudoMethodOfAMethodReturningByReference' => [
                'code' => '<?php
                    class ByRef {
                        /** @var array<int, string> */
                        private array $a = [];

                        /** @return array<int, string> */
                        public function &get(): array { return $this->a; }
                    }

                    /** @method array<int, string> get() */
                    class Child extends ByRef {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'abstractMethodOfATraitTheParentImplements' => [
                'code' => '<?php
                    abstract class A { public function f(): void {} }
                    trait T { abstract public function f(): void; }
                    abstract class B extends A { use T; }
                    class C extends B {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateStaticMethodIsNotOverridden' => [
                'code' => '<?php
                    trait T { private static function g(): void {} }
                    class A {
                        use T;

                        private static function f(): void {}
                        public static function callAll(): void { self::f(); self::g(); }
                    }
                    class B extends A {
                        public function f(): void {}
                        public function g(): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'abstractConstructorCompatibleChild' => [
                'code' => '<?php
                    abstract class A {
                        abstract public function __construct(int $a);
                    }
                    class B extends A {
                        public function __construct(int $a, int $b = 0) {}
                    }
                    new B(1);',
            ],
            'constructorFittingTheAbstractOneOfTheGrandparent' => [
                'code' => '<?php
                    abstract class A {
                        abstract public function __construct(int $a);
                    }

                    class B extends A {
                        public function __construct(int $a, int $b = 0) {}
                    }

                    class C extends B {
                        public function __construct(int|string $a) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructorTakingTheDocblockOfTheParentAndNotTheAbstractOne' => [
                'code' => '<?php
                    abstract class A {
                        /** @param non-empty-string $a */
                        abstract public function __construct(string $a);
                    }

                    class B extends A {
                        /** @param string $a */
                        public function __construct(string $a) { echo $a; }
                    }

                    class C extends B {
                        public function __construct(string $a, public int $n = 0) { parent::__construct($a); }
                    }

                    function create(string $s): C { return new C($s); }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructorFittingTheFirstAbstractOneOnly' => [
                'code' => '<?php
                    abstract class A { abstract public function __construct(int $a); }
                    abstract class B extends A { abstract public function __construct(int $a, string $b = ""); }
                    class C extends B { public function __construct(int $a, string $b = "") {} }
                    class D extends C { public function __construct(int $a) {} }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructorFittingTheOneOfTheInterfaceTheAbstractOneImplements' => [
                'code' => '<?php
                    interface I { public function __construct(int $a); }
                    abstract class A implements I { abstract public function __construct(int $a, string $b = ""); }
                    class B extends A { public function __construct(int $a, string $b = "") {} }
                    class C extends B { public function __construct(int $a) {} }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructorOfTheClassInPlaceOfTheOneOfATraitTheParentUses' => [
                'code' => '<?php
                    trait HasFinal { final public function __construct() {} }
                    class OwnConstructor {
                        use HasFinal;

                        public function __construct(int $a) {}
                    }

                    class A extends OwnConstructor {
                        public function __construct(string $a) {}
                    }

                    trait HasAbstract { abstract public function __construct(int $a); }
                    class B {
                        use HasAbstract;

                        public function __construct(int $a) {}
                    }

                    class C extends B {
                        public function __construct(string $a) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateConstructorThatIsNotFinalMayDiffer' => [
                'code' => '<?php
                    abstract class A {
                        private function __construct(int $a) {}
                    }

                    class B extends A {
                        private function __construct(string $a) {}
                    }

                    /** @final */
                    class C {
                        private function __construct(int $a) {}
                    }

                    /** @psalm-suppress InvalidExtendClass */
                    class D extends C {
                        public function __construct(string $a) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newStaticWithTheFinalConstructorOfATrait' => [
                'code' => '<?php
                    trait T { final public function __construct() {} }
                    class A {
                        use T;

                        public static function create(): static { return new static(); }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nonAbstractConstructorMayDiffer' => [
                'code' => '<?php
                    abstract class A {
                        public function __construct(int $a) {}
                    }
                    class B extends A {
                        public function __construct(string $a) {}
                    }
                    new B("a");',
            ],
            'staticReturnOfAnInheritedMethodSatisfiesAnInterface' => [
                'code' => '<?php
                    interface ModelInterface {
                        public function setId(?string $value): static;
                    }

                    abstract class BaseModel {
                        public function setId(?string $value): static {
                            return $this;
                        }
                    }

                    class ConcreteModel extends BaseModel implements ModelInterface {}

                    interface SelfInterface {
                        public function make(): self;
                    }

                    class Maker implements SelfInterface {
                        public function make(): static {
                            return $this;
                        }
                    }

                    class ConcreteMaker extends Maker implements SelfInterface {}',
            ],
            'overrideDateTimeDiffWithTheNativeParameterName' => [
                'code' => '<?php
                    class Date extends DateTime {
                        public function diff(
                            \\DateTimeInterface $targetObject,
                            bool $absolute = false,
                        ): \\DateInterval {
                            return parent::diff(targetObject: $targetObject, absolute: $absolute);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateArgs' => [
                'code' => '<?php
                    class A {
                        private function foo(): void {}
                    }
                    class B extends A {
                        private function foo(int $arg): void {}
                    }',
            ],
            'nullableSubclassParam' => [
                'code' => '<?php
                    class A {
                        public function foo(string $s): ?string {
                            return rand(0, 1) ? $s : null;
                        }
                    }

                    class B extends A {
                        public function foo(?string $s): string {
                            return $s !== null ? $s : "hello";
                        }
                    }

                    echo (new B)->foo(null);',
            ],
            'nullableSubclassParamWithDefault' => [
                'code' => '<?php
                    class A {
                        public function foo(string $s): string {
                            return $s;
                        }
                    }

                    class B extends A {
                        public function foo(string $s = null): string {
                            return $s !== null ? $s : "hello";
                        }
                    }

                    echo (new B)->foo();',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'allowSubclassesForNonInheritedMethodParams' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                      public function bar(): void {}
                    }
                    class C extends A {
                      public function bar(): void {}
                    }

                    /** @param B|C $a */
                    function foo(A $a): void {
                      $a->bar();
                    }',
            ],
            'allowNoReturnInSubclassWithNullableReturnType' => [
                'code' => '<?php
                    class A {
                        /** @return ?int */
                        public function foo() {
                            if (rand(0, 1)) return 5;
                        }
                    }

                    class B extends A {
                        public function foo() {}
                    }',
            ],
            'allowEmptyReturnInSubclassWithNullableReturnType' => [
                'code' => '<?php
                    class A {
                        /** @return ?int */
                        public function foo(bool $b) {
                            return $b ? 5 : null;
                        }
                    }

                    class B extends A {
                        public function foo(bool $b) {
                            if ($b) {
                                return;
                            }
                        }
                    }',
            ],
            'selfReturnShouldBeParent' => [
                'code' => '<?php
                    class A {
                        /** @return self */
                        public function foo() {
                            return new A();
                        }
                    }

                    class B extends A {
                        public function foo() {
                            return new A();
                        }
                    }',
            ],
            'staticReturnShouldBeStatic' => [
                'code' => '<?php
                    class A {
                        /** @return static */
                        public static function foo() {
                            return new static();
                        }

                        final public function __construct() {}
                    }

                    class B extends A {
                        public static function foo() {
                            return new static();
                        }
                    }

                    $b = B::foo();',
                'assertions' => [
                    '$b' => 'B',
                ],
            ],
            'returnIgnoresInlineComments' => [
                'code' => '<?php
                    class A {
                        /** @return bool {@see true}*/
                        public static function foo():bool {
                            return true;
                        }
                    }',
            ],
            'allowSomeCovariance' => [
                'code' => '<?php
                    interface I1 {
                        public function test(string $s) : ?string;
                        public function testIterable(array $a) : ?iterable;
                    }

                    class A1 implements I1 {
                        public function test(?string $s) : string {
                            return "value";
                        }
                        public function testIterable(?iterable $a) : array {
                            return [];
                        }
                    }',
            ],
            'overrideWithATypeWhoseParentIsUnknown' => [
                'code' => '<?php
                    class Response {}
                    final class Post extends Vendor\Model {}
                    final class Report implements Vendor\Sized {}

                    interface Exporter {
                        public function export(): Vendor\Response;
                        public function respond(): ?Response;
                        public function model(): Vendor\Model;
                        public function rows(): iterable;
                        public function size(): Countable;
                        public function save(Post $post): void;
                        /** @return Vendor\Model */
                        public function documented();
                        /** @param Post $post */
                        public function documentedParam($post): void;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Vendor\StreamedResponse {
                            throw new Exception();
                        }

                        public function respond(): ?Vendor\StreamedResponse {
                            return null;
                        }

                        public function model(): Post {
                            throw new Exception();
                        }

                        public function rows(): Vendor\Collection {
                            throw new Exception();
                        }

                        public function size(): Report {
                            throw new Exception();
                        }

                        public function save(Vendor\Model $post): void {}

                        /** @return Post */
                        public function documented() {
                            throw new Exception();
                        }

                        /** @param Vendor\Model $post */
                        public function documentedParam($post): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass', 'UndefinedDocblockClass', 'MissingDependency'],
            ],
            'allowVoidToNullConversion' => [
                'code' => '<?php
                    class A {
                        /** @return ?string */
                        public function foo() {
                            return rand(0, 1) ? "hello" : null;
                        }
                    }

                    class B extends A {
                        public function foo(): void {
                            return;
                        }
                    }

                    class C extends A {
                        /** @return void */
                        public function foo() {
                            return;
                        }
                    }

                    class D extends A {
                        /** @return null */
                        public function foo() {
                            return null;
                        }
                    }',
            ],
            'allowNoChildClassPropertyWhenMixed' => [
                'code' => '<?php
                    class A implements Serializable {
                        /** @var int */
                        private $id = 1;

                        /**
                         * @param string $data
                         */
                        public function unserialize($data) : void
                        {
                            [
                                $this->id,
                            ] = (array) \unserialize($data);
                        }

                        public function serialize() : string
                        {
                            return serialize([$this->id]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedInterface'],
            ],
            'clashWithCallMapClass' => [
                'code' => '<?php
                    class HaruDestination {}
                    class AClass
                    {
                        public function get(): HaruDestination
                        {
                            return new HaruDestination;
                        }
                    }',
            ],
            'classWithTraitExtendsNonAbstractWithMethod' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    trait T {
                        abstract public function foo() : void;
                    }

                    class B extends A {
                        use T;
                    }',
            ],
            'inheritsSplClasses' => [
                'code' => '<?php
                    namespace App;

                    use SplObserver;
                    use SplSubject;

                    class Observer implements \SplObserver
                    {
                        public function update(SplSubject $subject): void
                        {
                        }
                    }

                    class Subject implements \SplSubject
                    {
                        public function attach(SplObserver $observer): void
                        {
                        }

                        public function detach(SplObserver $observer): void
                        {
                        }

                        public function notify(): void
                        {
                        }
                    }',
            ],
            'noMixedIssueWhenInheritParamTypes' => [
                'code' => '<?php
                    class A {
                      /**
                       * @param string $bar
                       * @return void
                       */
                      public function foo($bar) {
                        echo $bar;
                      }
                    }

                    class B extends A {
                      public function foo($bar) {
                        echo "hello " . $bar;
                      }
                    }',
            ],
            'inheritDocumentedSelf' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @param self $f
                         */
                        public function foo(self $f) : self;
                    }

                    class C implements I {
                        public function foo(I $f) : I {
                            return new C();
                        }
                    }',
            ],
            'allowInterfaceImplementation' => [
                'code' => '<?php
                    abstract class A {
                        /** @return static */
                        public function foo() {
                            return $this;
                        }
                    }

                    interface I {
                        /** @return I */
                        public function foo();
                    }

                    class C extends A implements I {}',
            ],
            'enforceParameterInheritanceWithInheritDocAndParam' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    class X {
                        /**
                         * @param B $class
                         */
                        public function boo(A $class): void {}
                    }

                    class Y extends X {
                        /**
                         * @inheritdoc
                         * @param A $class
                         */
                        public function boo(A $class): void {}
                    }

                    class Z extends X {
                        /**
                         * @inheritDoc
                         * @param A $class
                         */
                        public function boo(A $class): void {}
                    }

                    (new Y())->boo(new A());
                    (new Z())->boo(new A());',
            ],
            'allowMixedExtensionOfIteratorAggregate' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    class C implements IteratorAggregate {
                        public function getIterator(): Iterator {
                            return new ArrayIterator([]);
                        }
                    }',
            ],
            'allowExtraVariadic' => [
                'code' => '<?php
                    interface I {
                        public function f(string $a, int $b): void;
                    }

                    class C implements I {
                        public function f(string $a = "a", int $b = 1, float ...$rest): void {}
                    }

                    (new C)->f();
                    (new C)->f("b");
                    (new C)->f("b", 3);
                    (new C)->f("b", 3, 0.5);
                    (new C)->f("b", 3, 0.5, 0.8);',
            ],
            'allowLessSpecificDocblockTypeOnParent' => [
                'code' => '<?php
                    abstract class Foo {
                        /**
                         * @return array|string
                         */
                        abstract public function getTargets();
                    }

                    class Bar extends Foo {
                        public function getTargets(): string {
                            return "baz";
                        }
                    }

                    $a = (new Bar)->getTargets();',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'parentIsKnown' => [
                'code' => '<?php
                    class A {
                        public function returnSelf() : self {
                            return $this;
                        }
                    }

                    class B extends A {
                        public function returnSelf() : parent {
                            return parent::returnSelf();
                        }

                    }',
            ],
            'returnStaticParent' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return static
                         */
                        public static function foo() {
                            return new static();
                        }

                        final public function __construct() {}
                    }

                    class B extends A {
                        /**
                         * @return static
                         */
                        public static function foo() {
                            return parent::foo();
                        }
                    }',
            ],
            'selfInTraitAbstractIsFine' => [
                'code' => '<?php
                    trait SomeTrait {
                        abstract public function a(self $b): self;
                    }

                    class SomeClass {
                        use SomeTrait;

                        public function a(self $b): self {
                            return $this;
                        }
                    }',
            ],
            'allowMatchIn74' => [
                'code' => '<?php
                    trait FooTrait {
                        /**
                         * @return static
                         */
                        public function bar(): self  {
                            return $this;
                        }
                    }

                    interface FooInterface {
                        /**
                         * @return static
                         */
                        public function bar(): self;
                    }

                    class FooClass implements FooInterface {
                        use FooTrait;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'allowOverridingThrowable' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    interface MyException extends \Throwable
                    {
                        /**
                         * Informative comment
                         */
                        public function getMessage(): string;
                        public function getCode();
                        public function getFile(): string;
                        public function getLine(): int;
                        public function getTrace(): array;
                        public function getPrevious(): ?\Throwable;
                        public function getTraceAsString(): string;
                    }',
            ],
            'implicitStringableWithoutReturnSignature' => [
                'code' => '<?php
                    final class Text {
                        public function __toString() {
                            return "text";
                        }
                    }
                    $text = (new Text())->__toString();',
                'assertions' => ['$text' => 'string'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'untypedAmqpValueDoesNotRequireNativeReturnType' => [
                'code' => '<?php
                    final class Value implements AMQPValue {
                        /** @return string */
                        public function toAmqpValue() {
                            return "value";
                        }
                    }
                    $value = (new Value())->toAmqpValue();',
                'assertions' => ['$value' => 'string'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'tentativeReturnTypeWillChangeRemainsSupported' => [
                'code' => '<?php
                    final class Value implements JsonSerializable {
                        /** @return int */
                        #[ReturnTypeWillChange]
                        public function jsonSerialize() {
                            return 1;
                        }
                    }
                    $value = (new Value())->jsonSerialize();',
                'assertions' => ['$value' => 'int'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'tentativeExplicitReturnTypeWillChangeIn81' => [
                'code' => '<?php
                    final class Date extends DateTimeImmutable {
                        /** @psalm-capabilities read-props */
                        #[ReturnTypeWillChange]
                        public function modify(string $modifier): int { return 1; }
                    }
                    $value = (new Date())->modify("+1 day");',
                'assertions' => ['$value' => 'int'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'tentativeExplicitReturnTypeWillChangeIn82' => [
                'code' => '<?php
                    final class Date extends DateTimeImmutable {
                        /** @psalm-capabilities read-props */
                        #[ReturnTypeWillChange]
                        public function modify(string $modifier): int { return 1; }
                    }
                    $value = (new Date())->modify("+1 day");',
                'assertions' => ['$value' => 'int'],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'untypedJsonSerializableBeforeTentativeReturns' => [
                'code' => '<?php
                    final class Value implements JsonSerializable {
                        /** @return int */
                        public function jsonSerialize() {
                            return 1;
                        }
                    }
                    $value = (new Value())->jsonSerialize();',
                'assertions' => ['$value' => 'int'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'explicitStringableWithoutReturnSignature' => [
                'code' => '<?php
                    final class Text implements Stringable {
                        public function __toString() {
                            return "text";
                        }
                    }
                    $text = (new Text())->__toString();',
                'assertions' => ['$text' => 'string'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nativeToStringWithoutReturnSignatureIn80' => [
                'code' => '<?php
                    final class E extends Exception {
                        public function __toString() { return "exception"; }
                    }
                    final class Failure extends Error {
                        public function __toString() { return "error"; }
                    }
                    /** @extends ReflectionClass<object> */
                    final class Reflection extends ReflectionClass {
                        public function __toString() { return "reflection"; }
                    }
                    final class ReflectionInterface implements Reflector {
                        public function __toString() { return "reflector"; }
                    }
                    $exception = (new E())->__toString();
                    $error = (new Failure())->__toString();
                    $reflection = (new Reflection(stdClass::class))->__toString();
                    $reflector = (new ReflectionInterface())->__toString();',
                'assertions' => [
                    '$exception' => 'string',
                    '$error' => 'string',
                    '$reflection' => 'string',
                    '$reflector' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nativeToStringWithoutReturnSignatureIn84' => [
                'code' => '<?php
                    final class E extends Exception {
                        public function __toString() { return "exception"; }
                    }
                    final class Failure extends Error {
                        public function __toString() { return "error"; }
                    }
                    /** @extends ReflectionClass<object> */
                    final class Reflection extends ReflectionClass {
                        public function __toString() { return "reflection"; }
                    }
                    final class ReflectionInterface implements Reflector {
                        public function __toString() { return "reflector"; }
                    }
                    $exception = (new E())->__toString();
                    $error = (new Failure())->__toString();
                    $reflection = (new Reflection(stdClass::class))->__toString();
                    $reflector = (new ReflectionInterface())->__toString();',
                'assertions' => [
                    '$exception' => 'string',
                    '$error' => 'string',
                    '$reflection' => 'string',
                    '$reflector' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'allowExceptionToStringWithNoType' => [
                'code' => '<?php
                    class E extends Exception {
                        public function __toString() {
                            return "hello";
                        }
                    }',
            ],
            'allowExceptionToStringIn71' => [
                'code' => '<?php
                    class E extends Exception {
                        public function __toString() : string {
                            return "hello";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.1',
            ],
            'nativeMethodOfALaterPhpVersionImposesNoSignatureOnAnOverride' => [
                'code' => '<?php
                    /** @extends ReflectionClass<object> */
                    final class Ref extends ReflectionClass {
                        public function isEnum(): int {
                            return 1;
                        }

                        private function isReadOnly(): bool {
                            return false;
                        }
                    }

                    /** @extends ReflectionClass<object> */
                    final class Untyped extends ReflectionClass {
                        public function isEnum() {
                            return 5;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType'],
                'php_version' => '8.0',
            ],
            'consistentConstructor' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        public function getInstance() : self {
                            return new static();
                        }
                    }

                    class AChild extends A {
                        public function __construct() {}
                    }',
            ],
            'selfAndParentInATraitAreThoseOfTheClassUsingIt' => [
                'code' => '<?php
                    class Q {}

                    interface I {
                        public function takesSelf(C $x): void;
                        public function takesParent(Q $x): void;
                        public function givesParent(): Q;

                        /** @param C $x */
                        public function documentsSelf($x): void;

                        /** @return list<Q> */
                        public function documentsParent(): array;
                    }

                    trait T {
                        public function takesSelf(self $x): void {}
                        public function takesParent(parent $x): void {}
                        public function givesParent(): parent { return new Q(); }

                        /** @param self $x */
                        public function documentsSelf($x): void {}

                        /** @return list<parent> */
                        public function documentsParent(): array { return []; }
                    }

                    class C extends Q implements I { use T; }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'selfInAMethodTheParentTakesFromATraitIsTheParent' => [
                'code' => '<?php
                    trait T { public function f(self $x): void {} }
                    class P { use T; }
                    class C extends P { public function f(P $x): void {} }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'traitMethodUnderAnAliasFittingTheParent' => [
                'code' => '<?php
                    class P {
                        public function wider(int $a): void {}
                        private function hidden(int $a): void {}
                        public function redeclared(int $a): void {}
                        public function __construct(int $a) {}
                    }

                    trait T {
                        public function f(int|string $a, int $b = 1): void {}
                        public function g(string $a): void {}
                        public function init(string $a, string $b): void {}
                    }

                    class C extends P {
                        use T { f as wider; g as hidden; g as redeclared; init as __construct; }

                        public function redeclared(int $a): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aliasTheParentGivesToAMethodOfATraitTheChildUsesToo' => [
                'code' => '<?php
                    trait T { public function f(self $x): void {} }
                    class P { use T { f as g; } }
                    class C extends P {
                        use T;

                        public function f(P $x): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'selfInATraitTheParentUsesToo' => [
                'code' => '<?php
                    trait T {
                        public function __construct(?self $x = null) {}
                        public function givesSelf(): self { return $this; }
                        public function redeclared(self $x): void {}
                        private function hidden(self $x): void {}
                    }

                    class P { use T; }

                    class C extends P {
                        use T;

                        public function redeclared(P $x): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'selfInAnOverrideReturningWhatTheTraitMethodOfTheParentDoes' => [
                'code' => '<?php
                    trait T {
                        public function f(): self { return $this; }

                        /** @return list<self> */
                        public function documented(): array { return []; }
                    }

                    class P { use T; }

                    class C extends P {
                        use T;

                        public function f(): P { return $this; }

                        /** @return list<P> */
                        public function documented(): array { return []; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodAnnotationOfATraitMethodTheParentUsesToo' => [
                'code' => '<?php
                    trait T {
                        /** @param static $x */
                        public function f(P $x): self { return $this; }
                    }

                    class P { use T; }

                    /** @method C f(P $x) */
                    class C extends P { use T; }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'selfAndParentInATraitAreThoseOfTheParentUsingIt' => [
                'code' => '<?php
                    class Q {}

                    interface I {
                        public function takesSelf(P $x): void;
                        public function takesParent(Q $x): void;
                        public function givesParent(): Q;

                        /** @param P $x */
                        public function documentsSelf($x): void;

                        /** @return list<Q> */
                        public function documentsParent(): array;
                    }

                    trait T {
                        public function takesSelf(self $x): void {}
                        public function takesParent(parent $x): void {}
                        public function givesParent(): parent { return new Q(); }

                        /** @param self $x */
                        public function documentsSelf($x): void {}

                        /** @return list<parent> */
                        public function documentsParent(): array { return []; }
                    }

                    class P extends Q { use T; }
                    class C extends P implements I {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'selfInATraitTheParentUsesThroughAnotherTrait' => [
                'code' => '<?php
                    interface I { public function f(P $x): void; }

                    trait T1 {
                        abstract public function givesSelf(): self;
                        public function f(self $x): void {}

                        /** @return list<self> */
                        public function documentsSelf(): array { return []; }
                    }

                    trait T2 { use T1; }
                    abstract class P { use T2; }

                    class C extends P implements I {
                        public function givesSelf(): P { return $this; }

                        /** @return list<P> */
                        public function documentsSelf(): array { return []; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'overrideOfATraitMethodOfTheParentWithTheTypesOfTheParent' => [
                'code' => '<?php
                    class Q {}

                    trait T {
                        abstract public function givesSelf(): self;

                        /** @return list<self> */
                        public function documentsSelf(): array { return []; }

                        /** @return list<parent> */
                        public function documentsParent(): array { return []; }
                    }

                    abstract class P extends Q { use T; }

                    class C extends P {
                        public function givesSelf(): P { return $this; }

                        /** @return list<P> */
                        public function documentsSelf(): array { return []; }

                        /** @return list<Q> */
                        public function documentsParent(): array { return []; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'allowStaticInheritance' => [
                'code' => '<?php
                    class A {
                        public function method(): static {
                            return $this;
                        }
                    }
                    class B extends A {
                        public function method(): static {
                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'suppressDocblockFinal' => [
                'code' => '<?php
                    /**
                     * @final
                     */
                    class A {
                       public function foo(): void {}
                    }

                    /**
                     * @psalm-suppress InvalidExtendClass
                     */
                    class B extends A {
                        /**
                         * @psalm-suppress MethodSignatureMismatch
                         */
                        public function foo(): void {}
                    }',
            ],
            'inheritParamTypeWhenSignatureReturnTypeChanged' => [
                'code' => '<?php
                    class A {
                        public function __construct(string $s) {}
                    }

                    class AChild extends A {}

                    interface B  {
                        /** @param string $data */
                        public function create($data): A;
                    }

                    class C implements B {
                        public function create($data): AChild {
                            return new AChild($data);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'extendStaticReturnTypeInFinal' => [
                'code' => '<?php
                    final class B extends A
                    {
                        public static function doCreate1(): self
                        {
                            return self::create1();
                        }

                        public static function doCreate2(): self
                        {
                            return self::create2();
                        }
                    }

                    abstract class A
                    {
                        final private function __construct() {}

                        final protected static function create1(): static
                        {
                            return new static();
                        }

                        /** @return static */
                        final protected static function create2()
                        {
                            return new static();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'notExtendedStaticReturntypeInFinal' => [
                'code' => '<?php
                    final class X
                    {
                        public static function create(): static
                        {
                            return new self();
                        }
                    }',
            ],
            'callParentMethodFromTrait' => [
                'code' => '<?php
                    class MyParentClass
                    {
                        /** @return static */
                        public function myMethod()
                        {
                            return $this;
                        }
                    }

                    trait MyTrait
                    {
                        final public function myMethod() : self
                        {
                            return parent::myMethod();
                        }
                    }

                    class MyChildClass extends MyParentClass
                    {
                        use MyTrait;
                    }',
            ],
            'docblockParamWidenedToMixedInDescendant' => [
                'code' => '<?php
                    class P {
                        /** @param int $x */
                        public function take($x): void {}
                    }
                    final class C extends P {
                        public function take(mixed $x): void {}
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'MixedParamInImplementation' => [
                'code' => '<?php
                    interface I
                    {
                        /**
                         * @param mixed $a
                         */
                        public function a($a): void;
                    }


                    final class B implements I
                    {
                        public function a(mixed $a): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'doesNotRequireInterfaceDestructorsToHaveReturnType' => [
                'code' => '<?php
                    interface I
                    {
                        public function __destruct();
                    }

                    class C implements I
                    {
                        public function __destruct() {}
                    }
                ',
            ],
            'cloneWithVoidReturnTypePhp80' => [
                'code' => '<?php
                    final class A {
                        public int $x = 1;
                        public function __clone(): void {
                            $this->x = 2;
                        }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'cloneWithVoidReturnTypeInInterfaceAndSubclassPhp80' => [
                'code' => '<?php
                    interface I {
                        public function __clone(): void;
                    }

                    class Base {
                        public function __clone() {}
                    }

                    class Child extends Base implements I {
                        public function __clone(): void {}
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'cloneWithNeverReturnTypePhp81' => [
                'code' => '<?php
                    final class A {
                        public function __clone(): never {
                            throw new RuntimeException();
                        }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'allowByRefReturn' => [
                'code' => '<?php
                    interface Foo {
                        public function &foo(): int;
                    }

                    class Bar implements Foo {
                        private int $x = 0;
                        public function &foo(): int {
                            return $this->x;
                        }
                    }
                ',
            ],
            'descendantAddsByRefReturn' => [
                'code' => '<?php
                    interface Foo {
                        public function foo(): int;
                    }

                    class Bar implements Foo {
                        private int $x = 0;
                        public function &foo(): int {
                            return $this->x;
                        }
                    }
                ',
            ],
            'callmapInheritedMethodParamsDoNotHavePrefixes' => [
                'code' => <<<'PHP'
                    <?php

                    class NoopFilter extends \php_user_filter
                    {
                        /**
                         * @param resource $in
                         * @param resource $out
                         * @param int $consumed   -- this is called &rw_consumed in the callmap
                         */
                        public function filter($in, $out, &$consumed, bool $closing): int
                        {
                            return PSFS_PASS_ON;
                        }
                    }
                PHP,
            ],
            'finalClassMayReplaceStaticReturnWithSelf' => [
                'code' => '<?php
                    class a {
                        public function ret(): static {
                            return $this;
                        }
                    }

                    final class b extends a {
                        public function ret(): self {
                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'finalClassMayReplaceStaticReturnWithOwnName' => [
                'code' => '<?php
                    class a {
                        public function ret(): static {
                            return $this;
                        }
                    }

                    final class b extends a {
                        public function ret(): b {
                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'finalClassMayKeepStaticReturn' => [
                'code' => '<?php
                    class a {
                        public function ret(): static {
                            return $this;
                        }
                    }

                    final class b extends a {
                        public function ret(): static {
                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'finalClassMayReplaceNullableStaticReturnWithSelf' => [
                'code' => '<?php
                    class a {
                        public function ret(): ?static {
                            return $this;
                        }
                    }

                    final class b extends a {
                        public function ret(): ?self {
                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'finalClassMayReplaceStaticReturnFromInterface' => [
                'code' => '<?php
                    interface a {
                        public function ret(): static;
                    }

                    final class b implements a {
                        public function ret(): self {
                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'finalClassMayReplaceStaticReturnFromAbstractTrait' => [
                'code' => '<?php
                    trait t {
                        abstract public function ret(): static;
                    }

                    final class b {
                        use t;

                        public function ret(): self {
                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'enumMayReplaceStaticReturnWithSelf' => [
                'code' => '<?php
                    interface a {
                        public function ret(): static;
                    }

                    enum b implements a {
                        case X;

                        public function ret(): self {
                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'widerParamOfAStubbedNativeMethodMissingFromTheCallmap' => [
                'code' => '<?php
                    final class Property extends ReflectionProperty {
                        /** @psalm-capabilities read-props */
                        public function isReadable(mixed $scope, ?object $object = null): bool {
                            return true;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'intOrFloatOverridingFloat' => [
                'code' => '<?php
                    class A {
                        public function f(float $x): void {}

                        public function g(): int|float {
                            return 1;
                        }
                    }

                    final class B extends A {
                        public function f(int|float $x): void {}

                        public function g(): int {
                            return 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nativeToStringFromTraits' => [
                'code' => '<?php
                    trait StringableTrait {
                        public function __TOSTRING() { return "exception"; }
                    }
                    trait Renderer {
                        public function render(): string { return "error"; }
                    }
                    final class E extends Exception {
                        use StringableTrait;
                    }
                    final class Failure extends Error {
                        use Renderer { render as __toString; }
                    }
                    $exception = (new E())->__toString();
                    $error = (new Failure())->__toString();',
                'assertions' => [
                    '$exception' => 'string',
                    '$error' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'docblockCallableForTheUnionOfItsForms' => [
                'code' => '<?php
                    class A {
                        /** @param callable $c */
                        public function foo($c): void {}

                        /** @return string|array|object */
                        public function bar() { return ""; }
                    }

                    class B extends A {
                        /** @param string|array|object $c */
                        public function foo($c): void {}

                        /** @return callable */
                        public function bar() { return "strlen"; }
                    }',
            ],
            'nativeCallableForMixedAndForAUnionWithCallable' => [
                'code' => '<?php
                    class A {
                        public function foo(callable $c): void {}
                        public function bar(callable $c): void {}
                        public function baz(): mixed { return ""; }
                    }

                    class B extends A {
                        public function foo(mixed $c): void {}
                        public function bar(callable|int $c): void {}
                        public function baz(): callable { return "strlen"; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'toStringObjectReturnForUnionWithItsClass' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    interface I {
                        /** @return string|Foo */
                        public function m();
                    }

                    final class C implements I {
                        /** @return Foo */
                        public function m() { return new Foo(); }
                    }',
            ],
            'toStringObjectParamForConditionalWithItsClass' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    class P {
                        /** @param Foo $x */
                        public function m($x): void {}
                    }

                    /** @template T of bool */
                    final class C extends P {
                        /** @param (T is true ? string|Foo : Foo) $x */
                        public function m($x): void {}
                    }',
            ],
            'toStringObjectReturnForStringable' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    interface I {
                        public function m(): Stringable;
                    }

                    final class C implements I {
                        /** @return Foo */
                        public function m(): Stringable { return new Foo(); }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'toStringObjectParamForStringParam' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    interface I {
                        /** @param string $x */
                        public function m($x): void;
                    }

                    final class C implements I {
                        /** @param string|Foo $x */
                        public function m($x): void {}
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
            'arrayAccessOffsetGetNarrowedFromMixed' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, string> */
                    final class A implements ArrayAccess {
                        public function offsetExists(mixed $offset): bool { return true; }
                        public function offsetGet(int $offset): mixed { return ""; }
                        public function offsetSet(mixed $offset, mixed $value): void {}
                        public function offsetUnset(mixed $offset): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:55 - Argument 1 of A::offsetGet has wrong type \'int\', expecting \'mixed\' as defined by ArrayAccess::offsetGet',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'splObjectStorageAttachNarrowedFromObject' => [
                'code' => '<?php
                    /**
                     * @extends SplObjectStorage<object, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class E extends SplObjectStorage {
                        public function attach(stdClass $object, mixed $info = null): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:57 - Argument 1 of E::attach has wrong type \'stdClass\', expecting \'object\' as defined by SplObjectStorage::attach',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'splObjectStorageAttachCoveredByAVariadicOfTheTypeOfItsFirstParam' => [
                'code' => '<?php
                    /**
                     * @extends SplObjectStorage<object, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class V extends SplObjectStorage {
                        public function attach(object ...$objects): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:58 - Argument 1 of V::attach has wrong type \'object\', expecting \'mixed\' as defined by SplObjectStorage::attach',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'untypedParamOfABuiltinMethodNarrowed' => [
                'code' => '<?php
                    final class F extends SplFileObject {
                        /** @psalm-capabilities read-props|write-this-props|write-refs|io */
                        public function flock(int $operation, ?bool &$wouldBlock = null): bool { return true; }
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:70 - Argument 2 of F::flock has wrong type \'bool|null\', expecting \'mixed\' as defined by SplFileObject::flock',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'coercibleIterablePartOfAParamDoesNotHideAPartTheImplementerLacks' => [
                'code' => '<?php
                    interface I {
                        /** @param string|iterable<int> $values */
                        public function combine($values): void;
                    }

                    final class C implements I {
                        /** @param list<int>|Traversable<int>|bool $values */
                        public function combine($values): void {}
                    }',
                'error_message' => 'ImplementedParamTypeMismatch',
            ],
            'floatParamForAnIntParamOfAMethodOfABuiltinInterface' => [
                'code' => '<?php
                    final class Handler implements SessionHandlerInterface
                    {
                        public function close(): bool { return true; }
                        public function destroy(string $id): bool { return true; }
                        public function gc(float $max_lifetime): int|false { return 0; }
                        public function open(string $path, string $name): bool { return true; }
                        public function read(string $id): string|false { return ""; }
                        public function write(string $id, string $data): bool { return true; }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'narrowedParamOfAMethodOfABuiltinInterface' => [
                'code' => '<?php
                    final class Other implements SessionHandlerInterface
                    {
                        public function close(): bool { return true; }
                        public function destroy(int $id): bool { return true; }
                        public function gc(int $max_lifetime): int|false { return 0; }
                        public function open(string $path, string $name): bool { return true; }
                        public function read(string $id): string|false { return ""; }
                        public function write(string $id, string $data): bool { return true; }
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:53'
                    . ' - Argument 1 of Other::destroy has wrong type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'narrowedSecondParamOfAMethodOfABuiltinInterface' => [
                'code' => '<?php
                    final class Handler implements SessionHandlerInterface
                    {
                        public function close(): bool { return true; }
                        public function destroy(string $id): bool { return true; }
                        public function gc(int $max_lifetime): int|false { return 0; }
                        public function open(string $path, string $name): bool { return true; }
                        public function read(string $id): string|false { return ""; }
                        public function write(string $id, array $data): bool { return true; }
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:65'
                    . ' - Argument 2 of Handler::write has wrong type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'widenedParamOfAMethodOfABuiltinClassBeforePhp74' => [
                'code' => '<?php
                    final class IterableReflectionClass extends ReflectionClass
                    {
                        /** @return object */
                        public function newInstanceArgs(iterable $args = []) { return new stdClass(); }
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:66'
                    . ' - Argument 1 of IterableReflectionClass::newInstanceArgs has wrong type',
                'error_levels' => ['MissingTemplateParam'],
                'php_version' => '7.3',
            ],
            'mismatchOfNativeParamTypesIsReportedWithTheTypesAsDeclared' => [
                'code' => '<?php
                    abstract class X {
                        public function run(array|string $a): void {}
                    }

                    final class Y extends X {
                        public function run(array $a): void {}
                    }',
                'error_message' => "Argument 1 of Y::run has wrong type 'array', expecting 'array|string' as defined by X::run",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mismatchOfNativeReturnTypesIsReportedWithTheTypesAsDeclared' => [
                'code' => '<?php
                    abstract class X {
                        public function run(): array { return []; }
                    }

                    final class Y extends X {
                        public function run(): iterable { return []; }
                    }',
                'error_message' => "Method Y::run with return type 'iterable' is different to return type 'array' of inherited method X::run",
            ],
            'mismatchOfNativeClassParamTypesIsReportedWithTheTypesAsDeclared' => [
                'code' => '<?php
                    namespace N;

                    final class Foo {}

                    abstract class X {
                        public function run(?Foo $a, iterable $b): void {}
                    }

                    final class Y extends X {
                        public function run(Foo $a, iterable $b): void {}
                    }',
                'error_message' => "Argument 1 of N\\Y::run has wrong type 'N\\Foo', expecting '?N\\Foo' as defined by N\\X::run",
            ],
            'mismatchOfAStaticReturnTypeIsReportedWithTheTypesAsDeclared' => [
                'code' => '<?php
                    namespace N;

                    abstract class A {
                        abstract public function make(): static;
                    }

                    class B extends A {
                        public function make(): self { return $this; }
                    }',
                'error_message' => "Method N\\B::make with return type 'N\\B' is different to return type 'static'"
                    . ' of inherited method N\\A::make',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mismatchOfReturnTypesNamingTheClassesIsReportedWithTheClassNames' => [
                'code' => '<?php
                    namespace M;

                    interface J {
                        public function j(): J;
                    }

                    class K implements J {
                        public function j(): K|string { return \'a\'; }
                    }',
                'error_message' => "Method M\\K::j with return type 'string|M\\K' is different to return type 'M\\J'"
                    . ' of inherited method M\\J::j',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mismatchOfParamTypesNamingTheClassesIsReportedWithTheClassNames' => [
                'code' => '<?php
                    namespace M;

                    abstract class P {
                        public function byName(P $p): void {}
                    }

                    final class Q extends P {
                        public function byName(Q $p): void {}
                    }',
                'error_message' => "Argument 1 of M\\Q::byName has wrong type 'M\\Q', expecting 'M\\P' as defined by M\\P::byName",
            ],
            'missingReturnTypeOfAStaticReturnTypeIsReportedWithTheTypeAsDeclared' => [
                'code' => '<?php
                    namespace N;

                    abstract class A {
                        abstract public function make(): static;
                    }

                    class B extends A {
                        public function make() { return $this; }
                    }',
                'error_message' => "Method N\\B::make has no return type, but inherited method N\\A::make declares 'static",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overrideWithAConditionalReturnOnAParameterTakesTheInheritedTypeOnly' => [
                'code' => '<?php
                    interface LocatorInterface {
                        /**
                         * @param bool $first
                         * @return string|array
                         */
                        public function locate(string $name, $first = true);
                    }

                    final class Locator implements LocatorInterface {
                        /**
                         * @return ($first is true ? string : list<string>)
                         */
                        #[Override]
                        public function locate(string $name, $first = true): string|array {
                            return $first ? $name : [$name];
                        }
                    }

                    (new Locator())->locate("a", "no");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:50 - Argument 2 of Locator::locate expects bool',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'undefinedClassInTheWidenedNativeTypeOfAnOverrideInheritingAParamTypeIsReportedOnTheOverride' => [
                'code' => '<?php
                    final class D {}

                    interface I {
                        /** @param D|null $d */
                        public function decide(?D $d = null): void;
                    }

                    final class M implements I {
                        #[\Override]
                        public function decide(Unknown|D|null $d = null): void {}
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:48',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'deprecatedClassInTheNativeTypeOfAnOverrideInheritingAParamTypeIsReportedOnTheOverride' => [
                'code' => '<?php
                    /** @deprecated */
                    final class Old {}

                    interface I {
                        /**
                         * @param Old|null $o
                         * @psalm-suppress DeprecatedClass
                         */
                        public function f(?Old $o): void;
                    }

                    final class M implements I {
                        #[\Override]
                        public function f(?Old $o): void {}
                    }',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:43',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'finalMethodOfAReflectedNativeClassCannotBeOverridden' => [
                'code' => '<?php
                    final class P extends Phar {
                        public static function apiVersion(): string {
                            return "1.1.1";
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'overrideNativeFinalMethodOfDocblockFinalClass' => [
                'code' => '<?php
                    /**
                     * @final
                     */
                    class A {
                       final public function foo(): void {}
                    }

                    /**
                     * @psalm-suppress InvalidExtendClass
                     */
                    class B extends A {
                        /**
                         * @psalm-suppress MethodSignatureMismatch
                         */
                        public function foo(): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'staticTypeArgumentStillChecksDocumentedReturnType' => [
                'code' => '<?php
                    /** @template T */
                    interface Getter {
                        /** @return T */
                        public function get(): mixed;
                    }

                    /** @implements Getter<static> */
                    class Node implements Getter {
                        /** @return int */
                        public function get(): mixed {
                            return 1;
                        }
                    }',
                'error_message' => "ImplementedReturnTypeMismatch - src" . DIRECTORY_SEPARATOR
                    . "somefile.php:10:37 - The inherited return type 'Node&static' for Getter::get",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unrelatedInterfacesDocumentingAParameterDifferentlyGiveAnUndocumentedOverrideNoType' => [
                'code' => '<?php
                    interface A {
                        /** @param int $x */
                        public function f($x): void;
                    }

                    interface B {
                        /** @param string $x */
                        public function f($x): void;
                    }

                    final class C implements A, B {
                        #[\Override]
                        public function f($x): void {}
                    }',
                'error_message' => 'MissingParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:43',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'unrelatedInterfacesDocumentingAParameterDifferentlyGiveAnOverrideDocumentingItsReturnNoType' => [
                'code' => '<?php
                    interface A {
                        /** @param int $x */
                        public function f($x): void;
                    }

                    interface B {
                        /** @param string $x */
                        public function f($x): void;
                    }

                    final class C implements A, B {
                        /** @return void */
                        #[\Override]
                        public function f($x): void {}
                    }',
                'error_message' => 'MissingParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:43',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'overrideOfAMethodDocumentedByTheInterfaceWithAMoreSpecificParam' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @param Closure $c
                         * @psalm-param Closure():string $c
                         */
                        public function foo(Closure $c): void;
                    }

                    class A implements I {
                        public function foo(Closure $c): void {}
                    }

                    class B extends A {
                        /**
                         * @param Closure $c
                         * @psalm-param Closure():non-empty-string $c
                         */
                        public function foo(Closure $c): void {}
                    }',
                'error_message' => 'MoreSpecificImplementedParamType',
            ],
            'variadicParameterOfAnotherTypeThanTheOmittedParameter' => [
                'code' => '<?php
                    interface I {
                        public function f(int $x, string $y): void;
                    }

                    final class C implements I {
                        public function f(int ...$x): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'variadicParameterReplacedByAnOptionalOne' => [
                'code' => '<?php
                    class A { public function f(int ...$a): void {} }
                    class B extends A { public function f(int $a = 0): void {} }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:41 - Method B::f must have a variadic',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variadicParameterWithAnotherTypeAfterAnOptionalOne' => [
                'code' => '<?php
                    class A { public function f(int ...$a): void {} }
                    class B extends A { public function f(int $a = 0, string ...$rest): void {} }',
                'error_message' => 'Argument 2 of B::f has wrong type \'string\', expecting \'int\' as defined by A::f',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variadicParameterPassedByValueAfterAnOptionalOne' => [
                'code' => '<?php
                    class A { public function f(int &...$a): void {} }
                    class B extends A { public function f(int &$a = 0, int ...$rest): void {} }',
                'error_message' => 'Argument 2 of B::f is not passed by reference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variadicParameterIsNotPassedByReferenceLikeTheOmittedParameter' => [
                'code' => '<?php
                    interface I {
                        public function f(int $x, int &$y): void;
                    }

                    final class C implements I {
                        public function f(int ...$x): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'variadicParameterPassedByReferenceWhereTheOmittedParameterIsNot' => [
                'code' => '<?php
                    interface I {
                        public function f(int $x, int $y): void;
                    }

                    final class C implements I {
                        public function f(int &...$x): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'fewerArgumentsThanTheOptionalOnesOfAnInterface' => [
                'code' => '<?php
                    interface I {
                        public function fooFoo(int $a, int $b = 1): void;
                    }

                    final class A implements I {
                        public function fooFoo(int $a): void {}
                    }',
                'error_message' => 'Method A::fooFoo has fewer parameters than parent method I::fooFoo',
            ],
            'fewerArgumentsThanTheOptionalOnesOfAnAbstractTraitMethod' => [
                'code' => '<?php
                    trait T {
                        abstract public function fooFoo(int $a, int $b = 1): void;
                    }

                    final class A {
                        use T;

                        public function fooFoo(int $a): void {}
                    }',
                'error_message' => 'Method A::fooFoo has fewer parameters than parent method T::fooFoo',
            ],
            'returnTypeMessageOfAMethodWithOneKeepsItsType' => [
                'code' => '<?php
                    abstract class A {
                        abstract public function run(): string;
                    }

                    class B extends A {
                        public function run(): int {
                            return 1;
                        }
                    }',
                'error_message' => "MethodSignatureMismatch - src" . DIRECTORY_SEPARATOR . "somefile.php:7:25 - Method B::run"
                    . " with return type 'int' is different to return type 'string' of inherited method A::run",
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'returnTypeMessageOfAMethodWithoutOne' => [
                'code' => '<?php
                    abstract class A {
                        abstract public function run(): array|false;
                    }

                    class B extends A {
                        public function run() {
                            return false;
                        }
                    }',
                'error_message' => "MethodSignatureMismatch - src" . DIRECTORY_SEPARATOR . "somefile.php:7:25 - Method B::run"
                    . " has no return type, but inherited method A::run declares",
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'staticReturnOfAnInheritedMethodDoesNotSatisfyAnUnrelatedInterface' => [
                'code' => '<?php
                    interface OtherInterface {
                        public function make(): Other;
                    }

                    class Other {}

                    class Maker {
                        public function make(): static {
                            return $this;
                        }
                    }

                    class ConcreteMaker extends Maker implements OtherInterface {}',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'returnTypeWillChangeDoesNotSuppressNativeContract' => [
                'code' => '<?php
                    final class Connection extends mysqli {
                        #[ReturnTypeWillChange]
                        public function execute_query(string $query, ?array $params = null): int {
                            return 1;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'returnTypeWillChangeDoesNotSuppressMissingNativeContract' => [
                'code' => '<?php
                    trait Renderer {
                        /** @return string */
                        #[ReturnTypeWillChange]
                        public function render() { return "exception"; }
                    }
                    final class E extends Exception {
                        use Renderer { render as __toString; }
                    }',
                'error_message' => 'MethodSignatureMustProvideReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'oneParam' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @param array $i
                         */
                        public function foo(array $i) : void;
                    }

                    class C implements I {
                        public function foo(array $c) : void {
                            return;
                        }
                    }',
                'error_message' => 'Argument 1 of C::foo has wrong name $c, expecting $i as defined by I::foo',
            ],
            'moreArguments' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(int $a, bool $b): void {

                        }
                    }

                    class B extends A {
                        public function fooFoo(int $a, bool $b, array $c): void {

                        }
                    }',
                'error_message' => 'Method B::fooFoo has more required parameters than parent method A::fooFoo',
            ],
            'fewerArguments' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(int $a, bool $b): void {

                        }
                    }

                    class B extends A {
                        public function fooFoo(int $a): void {

                        }
                    }',
                'error_message' => 'Method B::fooFoo has fewer parameters than parent method A::fooFoo',
            ],
            'differentArgumentTypes' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(int $a, bool $b): void {

                        }
                    }

                    class B extends A {
                        public function fooFoo(int $a, int $b): void {

                        }
                    }',
                'error_message' => 'Argument 2 of B::fooFoo has wrong type \'int\', expecting \'bool\' as defined ' .
                    'by A::fooFoo',
            ],
            'methodOfTheParentNamesAnArgumentDifferentlyThanTheInterface' => [
                'code' => '<?php
                    interface I { public function f(int $a): void; }
                    class P { public function f(int $b): void {} }
                    final class C extends P implements I {}',
                'error_message' => 'Argument 1 of P::f has wrong name $b, expecting $a as defined by I::f',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'traitMethodOfTheParentNamesAnArgumentDifferentlyThanTheInterface' => [
                'code' => '<?php
                    interface I { public function f(int $a): void; }
                    trait T { public function f(int $b): void {} }
                    class P { use T; }
                    final class C extends P implements I {}',
                'error_message' => 'Argument 1 of T::f has wrong name $b, expecting $a as defined by I::f',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'differentArgumentNames' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(int $a, bool $b): void {

                        }
                    }

                    class B extends A {
                        public function fooFoo(int $a, bool $c): void {

                        }
                    }',
                'error_message' => 'ParamNameMismatch',
            ],
            'differentArgumentName' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(int $a): void {

                        }
                    }

                    class B extends A {
                        public function fooFoo(int $b): void {

                        }
                    }',
                'error_message' => 'ParamNameMismatch',
            ],
            'nonNullableSubclassParam' => [
                'code' => '<?php
                    class A {
                        public function foo(?string $s): string {
                            return $s !== null ? $s : "hello";
                        }
                    }

                    class B extends A {
                        public function foo(string $s): string {
                            return $s;
                        }
                    }',
                'error_message' => 'Argument 1 of B::foo has wrong type \'string\', expecting \'?string\' as',
            ],
            'misplacedRequiredParam' => [
                'code' => '<?php
                    function foo(string $bar = null, int $bat): void {}
                    foo();',
                'error_message' => 'TooFewArguments',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'clasginByRef' => [
                'code' => '<?php
                    class A {
                      public function foo(string $a): void {
                        echo $a;
                      }
                    }
                    class B extends A {
                      public function foo(string &$a): void {
                        echo $a;
                      }
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'disallowSubclassesForNonInheritedMethodParams' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                      public function bar(): void {}
                    }
                    class C extends A {
                      public function bar(): void {}
                    }

                    class D {
                      public function foo(A $a): void {}
                    }

                    class E extends D {
                      /** @param B|C $a */
                      public function foo(A $a): void {
                        $a->bar();
                      }
                    }',
                'error_message' => 'MoreSpecificImplementedParamType',
            ],
            'preventVoidToNullConversionSignature' => [
                'code' => '<?php
                    class A {
                        public function foo(): ?string {
                            return rand(0, 1) ? "hello" : null;
                        }
                    }

                    class B extends A {
                        public function foo(): void {
                            return;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'abstractExtendsNonAbstractWithMethod' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    abstract class B extends A {
                        abstract public function foo() : void;
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'abstractMethodInPlaceOfAConcreteOneOfAnAbstractClass' => [
                'code' => '<?php
                    abstract class A { public function f(): void {} }
                    abstract class B extends A { abstract public function f(): void; }',
                'error_message' => 'Method B::f cannot be abstract when inherited method A::f is non-abstract',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodInPlaceOfAnInstanceOne' => [
                'code' => '<?php
                    class A { public function f(): void {} }
                    class B extends A { public static function f(): void {} }',
                'error_message' => 'Method B::f must not be static, as A::f is not',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'instanceMethodInPlaceOfAStaticOne' => [
                'code' => '<?php
                    class A { public static function f(): void {} }
                    class B extends A { public function f(): void {} }',
                'error_message' => 'Method B::f must be static, as A::f is',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodInPlaceOfAnInstanceOneOfAnInterface' => [
                'code' => '<?php
                    interface I { public function f(): void; }
                    class B implements I { public static function f(): void {} }',
                'error_message' => 'Method B::f must not be static, as I::f is not',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'voidInPlaceOfMixed' => [
                'code' => '<?php
                    class A { public function f(): mixed { return 1; } }
                    class B extends A { public function f(): void {} }',
                'error_message' => 'Method B::f with return type \'void\' is different to return type \'mixed\' of inherited',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'selfInATraitIsNotTheOtherImplementation' => [
                'code' => '<?php
                    interface I { public function f(D $x): void; }
                    trait T { public function f(self $x): void {} }
                    class C implements I { use T; }
                    class D {}',
                'error_message' => 'Argument 1 of T::f has wrong type \'C\', expecting \'D\' as defined by I::f',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'instanceMethodInPlaceOfAStaticAbstractOneOfATrait' => [
                'code' => '<?php
                    trait T { abstract public static function f(): void; }
                    class A { use T; public function f(): void {} }',
                'error_message' => 'Method A::f must be static, as T::f is',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'selfInATraitTheParentUsesIsNotTheChild' => [
                'code' => '<?php
                    interface I { public function f(): C; }
                    trait T { public function f(): self { return $this; } }
                    class P { use T; }
                    class C extends P implements I {}',
                'error_message' => 'Method T::f with return type \'self\' is different to return type \'C\' of inherited method I::f',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'selfInAnAbstractMethodOfATraitTheParentUsesIsNotTheChild' => [
                'code' => '<?php
                    trait T { abstract public function f(self $x): void; }
                    abstract class P { use T; }
                    class C extends P { public function f(C $x): void {} }',
                'error_message' => 'Argument 1 of C::f has wrong type \'C\', expecting \'P\' as defined by T::f',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'traitMethodUnderAnAliasWithADifferentParamType' => [
                'code' => '<?php
                    class P { public function g(int $a): void {} }
                    trait T { public function f(string $a): void {} }
                    class C extends P { use T { f as g; } }',
                'error_message' => 'Argument 1 of T::f has wrong type \'string\', expecting \'int\' as defined by P::g',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'traitMethodUnderTheSecondAliasOfANestedTraitWithADifferentReturnType' => [
                'code' => '<?php
                    class P { public function h(): int { return 1; } }
                    trait T { public function f(): string { return ""; } }
                    trait U { use T { f as g; f as h; } }
                    class C extends P { use U; }',
                'error_message' => 'Method T::f with return type \'string\' is different to return type \'int\' of inherited method P::h',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'traitMethodLessVisibleUnderAnAlias' => [
                'code' => '<?php
                    class P { public function g(int $a): void {} }
                    trait T { public function f(int $a): void {} }
                    class C extends P { use T { f as protected g; } }',
                'error_message' => 'OverriddenMethodAccess',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'traitMethodUnderAnAliasOfAFinalMethod' => [
                'code' => '<?php
                    class P { final public function g(): void {} }
                    trait T { public function f(): void {} }
                    class C extends P { use T { f as g; } }',
                'error_message' => 'Method P::g is declared final and cannot be overridden',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'traitConstructorUnderAnAliasWithMoreParams' => [
                'code' => '<?php
                    class P {
                        /** @return void */
                        public function g(int $a) {}
                    }

                    trait T { public function __construct(int $a, int $b) {} }

                    class C extends P { use T { __construct as g; } }',
                'error_message' => 'Method T::__construct has more required parameters than parent method P::g',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'selfInAMethodOfATraitTheParentUsesToo' => [
                'code' => '<?php
                    trait T { public function f(self $x): void {} }
                    class P { use T; }
                    class C extends P { use T; }',
                'error_message' => 'Argument 1 of T::f has wrong type \'C\', expecting \'P\' as defined by T::f',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'selfInAnOverrideOfAMethodOfATraitTheParentUsesToo' => [
                'code' => '<?php
                    trait T { public function f(self $x): void {} }
                    class P { use T; }
                    class C extends P {
                        use T;

                        public function f(self $x): void {}
                    }',
                'error_message' => 'Argument 1 of C::f has wrong type \'C\', expecting \'P\' as defined by T::f',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'documentedSelfInAnOverrideOfAMethodOfATraitTheParentUsesToo' => [
                'code' => '<?php
                    trait T {
                        /** @param list<self> $x */
                        public function f(array $x): void {}
                    }

                    class P { use T; }

                    class C extends P {
                        use T;

                        /** @param list<self> $x */
                        public function f(array $x): void {}
                    }',
                'error_message' => 'Argument 1 of C::f has the more specific type \'list<C>\', expecting \'list<P>\' as defined by T::f',
            ],
            'parentInAMethodOfATraitTheParentUsesToo' => [
                'code' => '<?php
                    class Q {}
                    trait T { public function f(parent $x): void {} }
                    class P extends Q { use T; }
                    class C extends P { use T; }',
                'error_message' => 'Argument 1 of T::f has wrong type \'P\', expecting \'Q\' as defined by T::f',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'instanceMethodInPlaceOfAStaticAbstractOneOfATraitBefore80' => [
                'code' => '<?php
                    trait T { abstract public static function f(): void; }
                    class A { use T; public function f(): void {} }',
                'error_message' => 'TraitMethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'optionalParameterInPlaceOfTheVariadicOneOfAnAbstractTraitMethodBefore80' => [
                'code' => '<?php
                    trait T { abstract public function f(int ...$a): void; }
                    class A { use T; public function f(int $a = 0): void {} }',
                'error_message' => 'TraitMethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'methodOfATraitOfATraitInAClassWithAMissingParent' => [
                'code' => '<?php
                    interface I { public function f(): void; }
                    trait T1 { public function f(): void {} }
                    trait T2 { use T1; }
                    class B extends Missing { public function g(): void {} }
                    final class D extends B implements I { use T2; }',
                'error_message' => 'UndefinedClass',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'traitReturnTypeMismatch' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    trait T {
                        abstract public function foo() : string;
                    }

                    class B extends A {
                        use T;
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'abstractTraitMethodWithDifferentReturnType' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    trait T {
                        abstract public function foo() : A;
                    }

                    class C {
                        use T;

                        public function foo() : B{
                            return new B();
                        }
                    }',
                'error_message' => 'TraitMethodSignatureMismatch',
            ],
            'traitMoreParams' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    trait T {
                        abstract public function foo(string $s) : string;
                    }

                    class B extends A {
                        use T;
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'abstractTraitMethodWithDifferentParamType' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    trait T {
                        abstract public function foo(A $a) : void;
                    }

                    class C {
                        use T;

                        public function foo(B $a) : void {}
                    }',
                'error_message' => 'TraitMethodSignatureMismatch',
            ],
            'abstractTraitMethodUnderAnAliasWithDifferentParamType' => [
                'code' => '<?php
                    trait T {
                        abstract public function foo(string $a) : void;
                    }

                    trait U {
                        use T { foo as bar; }
                    }

                    class C {
                        use U;

                        public function foo(string $a) : void {}
                        public function bar(int $a) : void {}
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:49 - Argument 1 of C::bar has wrong type \'int\', expecting \'string\' as defined by T::foo',
            ],
            'abstractTraitMethodAliasedToTheConstructorWithDifferentParamType' => [
                'code' => '<?php
                    trait T {
                        /** @return void */
                        abstract public function init(int $a);
                    }

                    abstract class A {
                        use T { init as __construct; }
                    }

                    class B extends A {
                        public function init(int $a) : void {}
                        public function __construct(string $a) {}
                    }',
                'error_message' => 'ConstructorSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:60 - Argument 1 of B::__construct has wrong type \'string\', expecting \'int\' as defined by T::init',
            ],
            'traitMethodMadePublicSeveralClassesAboveWithDifferentParamType' => [
                'code' => '<?php
                    trait T {
                        private function foo(int $a) : void {}
                    }

                    class A {
                        use T { foo as public bar; }
                    }

                    class B extends A {}
                    class C extends B {}

                    class D extends C {
                        public function bar(string $a) : void {}
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:52 - Argument 1 of D::bar has wrong type \'string\', expecting \'int\' as defined by T::foo',
            ],
            'mustOmitReturnType' => [
                'code' => '<?php
                    class A
                    {
                        public function __construct(): void
                        {
                        }
                    }',
                'error_message' => 'MethodSignatureMustOmitReturnType',
            ],
            'destructMustOmitReturnTypePhp80' => [
                'code' => '<?php
                    class A
                    {
                        public function __destruct(): void
                        {
                        }
                    }',
                'error_message' => 'MethodSignatureMustOmitReturnType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'cloneWithVoidReturnTypePhp74' => [
                'code' => '<?php
                    class A
                    {
                        public function __clone(): void
                        {
                        }
                    }',
                'error_message' => 'MethodSignatureMustOmitReturnType',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'cloneWithNonVoidReturnTypePhp80' => [
                'code' => '<?php
                    class A
                    {
                        public function __clone(): int
                        {
                            return 1;
                        }
                    }',
                'error_message' => 'MethodSignatureMustOmitReturnType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'cloneWithNeverReturnTypePhp80' => [
                'code' => '<?php
                    class A
                    {
                        public function __clone(): never
                        {
                            throw new RuntimeException();
                        }
                    }',
                'error_message' => 'MethodSignatureMustOmitReturnType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'requireParam' => [
                'code' => '<?php
                    interface I {
                        function foo(bool $b = false): void;
                    }

                    class C implements I {
                        public function foo(bool $b): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:27 - Method C::foo has more required',
            ],
            'inheritParamTypes' => [
                'code' => '<?php
                    class A {
                      /**
                       * @param string $bar
                       * @return void
                       */
                      public function foo($bar) {
                        echo $bar;
                      }
                    }

                    class B extends A {
                      public function foo($bar) {
                        echo "hello " . $bar;
                      }
                    }

                    (new B)->foo(new stdClass);',
                'error_message' => 'InvalidArgument',
            ],
            'interfaceHasFewerConstructorArgs' => [
                'code' => '<?php
                    interface Foo {
                        public function __construct();
                    }

                    class Bar implements Foo {
                        public function __construct(bool $foo) {}
                    }',
                'error_message' => 'ConstructorSignatureMismatch',
            ],
            'enforceParameterInheritanceWithInheritDoc' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    class X {
                        /**
                         * @param B $class
                         */
                        public function boo(A $class): void {}
                    }

                    class Y extends X {
                        /**
                         * @inheritdoc
                         */
                        public function boo(A $class): void {}
                    }

                    (new Y())->boo(new A());',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'enforceParameterInheritanceWithCapitalizedInheritDoc' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    class X {
                        /**
                         * @param B $class
                         */
                        public function boo(A $class): void {}
                    }

                    class Y extends X {
                        /**
                         * @inheritDoc
                         */
                        public function boo(A $class): void {}
                    }

                    (new Y())->boo(new A());',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'warnAboutMismatchingClassParamDoc' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    class X {
                        /**
                         * @param B $class
                         */
                        public function boo(A $class): void {}
                    }',
                'error_message' => 'MismatchingDocblockParamType',
            ],
            'warnAboutMismatchingInterfaceParamDoc' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    interface X {
                        /**
                         * @param B $class
                         */
                        public function boo(A $class): void {}
                    }',
                'error_message' => 'MismatchingDocblockParamType',
            ],
            'interfaceInsertDocblockTypes' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}

                    interface I {
                      /** @return array<int, Foo> */
                      public function getFoos() : array;
                    }

                    class A implements I {
                        public function getFoos() : array {
                            return [new Bar()];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'classInsertDocblockTypesFromParent' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}

                    class B {
                        /** @return array<int, Foo> */
                        public function getFoos() : array {
                            return [new Foo()];
                        }
                    }

                    class A extends B {
                        public function getFoos() : array {
                            return [new Bar()];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'preventInterfaceOverload' => [
                'code' => '<?php
                    interface I {
                        public function f(float ...$rest): void;
                    }

                    class C implements I {
                        /**
                         * @param array<int,float> $f
                         * @psalm-suppress ParamNameMismatch
                         */
                        public function f($f): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['MoreSpecificImplementedParamType'],
            ],
            'preventOneOfUnionMoreSpecific' => [
                'code' => '<?php
                    class A {
                        /** @param string|int $s */
                        public function foo($s) : void {}
                    }

                    class B extends A {
                        /** @param string $s */
                        public function foo($s) : void {}
                    }',
                'error_message' => 'MoreSpecificImplementedParamType',
            ],
            'nativeCallableParamIsNotWidenedToTheUnionOfItsForms' => [
                'code' => '<?php
                    class A {
                        public function foo(callable $c): void {}
                    }

                    class B extends A {
                        public function foo(string|array|object $c): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nativeCallableReturnDoesNotNarrowTheUnionOfItsForms' => [
                'code' => '<?php
                    class A {
                        public function foo(): string|array|object { return ""; }
                    }

                    class B extends A {
                        public function foo(): callable { return "strlen"; }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'preventImplementingSerializableWithWrongDocblockType' => [
                'code' => '<?php
                    class Foo implements \Serializable {
                        /** @param int $data */
                        public function unserialize($data) {}
                        public function serialize() {}
                    }',
                'error_message' => 'ImplementedParamTypeMismatch',
                'error_levels' => ['DeprecatedInterface'],
            ],
            'returnsParentWithNoParent' => [
                'code' => '<?php
                    class Foo {
                        public function f(): parent {}
                    }
                ',
                'error_message' => 'InvalidParent',
            ],
            'returnsListOfParentWithNoParent' => [
                'code' => '<?php
                    interface Foo {
                        /** @return list<parent> */
                        public function f(): array;
                    }',
                'error_message' => 'InvalidParent - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:37',
            ],
            'paramParentWithNoParent' => [
                'code' => '<?php
                    interface Foo {
                        /** @param parent $foo */
                        public function f($foo): void;
                    }',
                'error_message' => 'InvalidParent - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:36',
            ],
            'closureParamParentOfATraitUsedByAClassWithNoParent' => [
                'code' => '<?php
                    trait Checks {
                        /** @param callable(parent): void $callback */
                        public function withParent(callable $callback): void {}
                    }

                    final class NoParent {
                        use Checks;
                    }',
                'error_message' => 'InvalidParent - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:36',
            ],
            'returnsParentWithNoParentAndInvalidParentSuppressed' => [
                'code' => '<?php
                    class Foo {
                        public function f(): parent {
                        }
                    }
                ',
                'error_message' => 'InvalidReturnType',
                'error_levels' => ['InvalidParent'],
            ],
            'returnsParentWithNoParentAndInvalidParentSuppressedMismatchingReturn' => [
                'code' => '<?php
                    class Foo {
                        public function f(): parent {
                            return false;
                        }
                    }
                ',
                'error_message' => 'FalsableReturnStatement',
                'error_levels' => ['InvalidParent'],
            ],
            'regularMethodMismatchFromParentUse' => [
                'code' => '<?php
                    trait T2 {
                        abstract public function test(int $x) : void;
                    }

                    abstract class P2 {
                        use T2;
                    }

                    class C2 extends P2 {
                        public function test(string $x) : void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'regularMethodMismatchFromChildUse' => [
                'code' => '<?php
                    trait T3 {
                        abstract public function test(int $x) : void;
                    }

                    class P3 {
                        public function test(string $x) : void {}
                    }

                    class C3 extends P3 {
                        use T3;
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'traitMethodAccessLevel' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    trait T1 {
                        abstract protected static function test(A $x) : void;
                    }

                    class C1 {
                        use T1;

                        private static function test(B $x) : void {}
                    }',
                'error_message' => 'TraitMethodSignatureMismatch',
            ],
            'abstractClassReturnMismatch' => [
                'code' => '<?php
                    interface I {
                        function foo(): array;
                    }

                    abstract class C implements I {
                        public function foo(): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'abstractClassParamMismatch' => [
                'code' => '<?php
                    interface I {
                        function foo(int $s): void;
                    }

                    abstract class C implements I {
                        public function foo(string $s): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'preventTraitMatchIn73' => [
                'code' => '<?php
                    trait FooTrait {
                        /**
                         * @return static
                         */
                        public function bar(): self  {
                            return $this;
                        }
                    }

                    interface FooInterface {
                        /**
                         * @return static
                         */
                        public function bar(): self;
                    }

                    class FooClass implements FooInterface {
                        use FooTrait;
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '7.3',
            ],
            'inconsistentConstructorExplicitParentConstructorArgCount' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        public function getInstance() : self
                        {
                            return new static();
                        }

                        public function __construct() {}
                    }

                    class BadAChild extends A {
                        public function __construct(string $s) {}
                    }',
                'error_message' => 'ConstructorSignatureMismatch',
            ],
            'inconsistentConstructorExplicitParentConstructorType' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        public function getInstance() : self
                        {
                            return new static(5);
                        }

                        public function __construct(int $s) {}
                    }

                    class BadAChild extends A {
                        public function __construct(string $s) {}
                    }',
                'error_message' => 'ConstructorSignatureMismatch',
            ],
            'abstractConstructorParamTypeMismatch' => [
                'code' => '<?php
                    abstract class A {
                        abstract public function __construct(int $a);
                    }
                    class B extends A {
                        public function __construct(string $a) {}
                    }',
                'error_message' => 'ConstructorSignatureMismatch',
            ],
            'abstractConstructorMoreRequiredParams' => [
                'code' => '<?php
                    abstract class A {
                        abstract public function __construct(int $a);
                    }
                    class B extends A {
                        public function __construct(int $a, int $b) {}
                    }',
                'error_message' => 'ConstructorSignatureMismatch',
            ],
            'requiredParameterInPlaceOfTheVariadicOneOfAnAbstractConstructor' => [
                'code' => '<?php
                    abstract class A { abstract public function __construct(int ...$a); }
                    class B extends A { public function __construct(int $a) {} }',
                'error_message' => 'ConstructorSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'abstractConstructorInGrandparent' => [
                'code' => '<?php
                    abstract class A {
                        abstract public function __construct(int $a);
                    }
                    abstract class B extends A {}
                    class C extends B {
                        public function __construct(string $a) {}
                    }',
                'error_message' => 'ConstructorSignatureMismatch',
            ],
            'abstractConstructorTheParentImplements' => [
                'code' => '<?php
                    abstract class A { abstract public function __construct(int $a); }
                    class B extends A { public function __construct(int $a) {} }
                    class C extends B { public function __construct(string $a) {} }',
                'error_message' => 'Argument 1 of C::__construct has wrong type \'string\', expecting \'int\' as defined by A::__construct',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'abstractConstructorImplementedSeveralClassesAbove' => [
                'code' => '<?php
                    abstract class A { abstract public function __construct(int $a); }
                    class B extends A { public function __construct(int $a) {} }
                    class C extends B {}
                    class D extends C { public function __construct() {} }',
                'error_message' => 'Method D::__construct has fewer parameters than parent method A::__construct',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'abstractConstructorOfATraitTheGrandparentUses' => [
                'code' => '<?php
                    trait T { abstract public function __construct(int $a); }
                    abstract class A { use T; }
                    class B extends A { public function __construct(int $a) {} }
                    class C extends B { public function __construct(string $a) {} }',
                'error_message' => 'Argument 1 of C::__construct has wrong type \'string\', expecting \'int\' as defined by T::__construct',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'constructorDocumentedMoreNarrowlyThanTheAbstractOneOfTheGrandparent' => [
                'code' => '<?php
                    abstract class A { abstract public function __construct(string $a); }
                    class B extends A { public function __construct(string $a) {} }
                    class C extends B {
                        /** @param non-empty-string $a */
                        public function __construct(string $a) {}
                    }',
                'error_message' => 'MoreSpecificImplementedParamType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'constructorNotFittingTheOneOfAnInterface' => [
                'code' => '<?php
                    interface I { public function __construct(int $a); }
                    abstract class A implements I { abstract public function __construct(int $a); }
                    class B extends A { public function __construct(int $a) {} }
                    class C extends B { public function __construct(string $a) {} }',
                'error_message' => 'expecting \'int\' as defined by I::__construct',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'finalPrivateConstructor' => [
                'code' => '<?php
                    abstract class A { final private function __construct() {} }
                    class B extends A { private function __construct() {} }',
                'error_message' => 'Method A::__construct is declared final and cannot be overridden',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'finalPrivateConstructorOfTheGrandparent' => [
                'code' => '<?php
                    abstract class A { final private function __construct() {} }
                    class B extends A {}
                    class C extends B { public function __construct() {} }',
                'error_message' => 'Method A::__construct is declared final and cannot be overridden',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'finalConstructorOfATraitTheParentUses' => [
                'code' => '<?php
                    trait T { final public function __construct() {} }
                    class A { use T; }
                    class B extends A { public function __construct() {} }',
                'error_message' => 'Method T::__construct is declared final and cannot be overridden',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'finalConstructorThatIsTheAliasOfATraitMethod' => [
                'code' => '<?php
                    trait T { final public function init(): void {} }
                    class A { use T { init as __construct; } }
                    class B extends A { public function __construct() {} }',
                'error_message' => 'Method T::init is declared final and cannot be overridden',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inconsistentConstructorImplicitParentConstructor' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        public function getInstance() : self {
                            return new static();
                        }
                    }

                    class BadAChild extends A {
                        public function __construct(string $s) {}
                    }',
                'error_message' => 'ConstructorSignatureMismatch',
            ],
            'inheritDocblockReturnFromInterface' => [
                'code' => '<?php
                    interface A {
                        /** @return ?string */
                        function foo();
                    }

                    class C implements A {
                        public function foo() : ?string {}
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'disableNamedArgumentsInDescendant' => [
                'code' => '<?php
                    interface Foo {
                        public function bar(string ...$_args): void;
                    }
                    final class Baz implements Foo {
                        /** @no-named-arguments */
                        public function bar(string ...$_args): void {}
                    }
                ',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'disableNamedArgumentsOnClassWithParameterlessMethods' => [
                'code' => '<?php
                    interface Foo {
                        public function a(): void;
                        public function b(int $x): void;
                    }
                    /** @no-named-arguments */
                    final class Baz implements Foo {
                        public function a(): void {}
                        public function b(int $x): void {}
                    }
                ',
                'error_message' => 'Method Baz::b should accept named arguments as Foo::b does',
            ],
            'noMixedTypehintInDescendant' => [
                'code' => '<?php
                    class a {
                        public function test(): mixed {
                            return 0;
                        }
                    }
                    class b extends a {
                        public function test() {
                            return 0;
                        }
                    }
                ',
                'error_message' => "MethodSignatureMismatch - src" . DIRECTORY_SEPARATOR . "somefile.php:8:25 - Method b::test"
                    . " has no return type, but inherited method a::test declares 'mixed",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noMixedTypehintInInterfaceImplementation' => [
                'code' => '<?php
                    interface I {
                        public function get(): mixed;
                    }
                    final class ImplI implements I {
                        public function get() {
                            return 1;
                        }
                    }
                ',
                'error_message' => "MethodSignatureMismatch - src" . DIRECTORY_SEPARATOR . "somefile.php:5:33 - Method ImplI::get"
                    . " has no return type, but inherited method I::get declares 'mixed",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noMixedTypehintInAbstractTraitMethodImplementation' => [
                'code' => '<?php
                    trait T {
                        abstract public function get(): mixed;
                    }
                    final class UsesT {
                        use T;
                        public function get() {
                            return 1;
                        }
                    }
                ',
                'error_message' => "MethodSignatureMismatch - src" . DIRECTORY_SEPARATOR . "somefile.php:7:25 - Method UsesT::get"
                    . " has no return type, but inherited method T::get declares 'mixed",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noMixedTypehintInTraitMethodImplementingInterface' => [
                'code' => '<?php
                    interface I {
                        public function get(): mixed;
                    }
                    trait Provides {
                        public function get() {
                            return 1;
                        }
                    }
                    final class FromTrait implements I {
                        use Provides;
                    }
                ',
                'error_message' => "MethodSignatureMismatch - src" . DIRECTORY_SEPARATOR . "somefile.php:10:33 - Method Provides::get"
                    . " has no return type, but inherited method I::get declares 'mixed",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noMixedTypehintInInheritedInterfaceImplementation' => [
                'code' => '<?php
                    interface I {
                        public function get(): mixed;
                    }
                    class ParentNoType {
                        public function get() {
                            return 1;
                        }
                    }
                    final class ChildOfParent extends ParentNoType implements I {}
                ',
                'error_message' => "MethodSignatureMismatch - src" . DIRECTORY_SEPARATOR . "somefile.php:10:33 - Method ParentNoType::get"
                    . " has no return type, but inherited method I::get declares 'mixed",
                'error_levels' => ['MissingReturnType'],
                'php_version' => '8.0',
            ],
            'stringableChildInterfaceStillRequiresDeclaredReturnType' => [
                'code' => '<?php
                    interface TextInterface extends Stringable {
                        public function __toString(): string;
                    }
                    final class Text implements TextInterface {
                        public function __toString() {
                            return "text";
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'noTypehintInNativeDescendant' => [
                'code' => '<?php
                    class a implements JsonSerializable {
                        public function jsonSerialize() {
                            return 0;
                        }
                    }
                ',
                'error_message' => 'MethodSignatureMustProvideReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nativeToStringRejectsIncompatibleExplicitReturnType' => [
                'code' => '<?php
                    final class E extends Exception {
                        public function __toString(): int { return 1; }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nativeMysqliSignatureIn82' => [
                'code' => '<?php
                    final class Connection extends mysqli {
                        public function execute_query(string $query, ?array $params = null): int {
                            return 1;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'nativeMysqliSignatureIn85' => [
                'code' => '<?php
                    final class Connection extends mysqli {
                        public function execute_query(string $query, ?array $params = null): int {
                            return 1;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'narrowerParamOfAStubbedNativeMethodMissingFromTheCallmap' => [
                'code' => '<?php
                    final class Connection extends Pdo\Sqlite {
                        /** @psalm-capabilities read-props|io */
                        public function loadExtension(int $name): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'floatParamOverridingIntParam' => [
                'code' => '<?php
                    class A {
                        public function f(int $x): void {}
                    }

                    final class B extends A {
                        public function f(float $x): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'intReturnOverridingFloatReturn' => [
                'code' => '<?php
                    class A {
                        public function f(): float {
                            return 1.0;
                        }
                    }

                    final class B extends A {
                        public function f(): int {
                            return 1;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'overrideWithATypeWhoseParentIsUnknownForAScalar' => [
                'code' => '<?php
                    final class Post extends Vendor\Model {}

                    interface Exporter {
                        public function export(): string;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Post {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
            ],
            'overrideWithATypeWhoseParentIsUnknownOrAScalar' => [
                'code' => '<?php
                    final class Post extends Vendor\Model {}

                    interface Exporter {
                        public function export(): Vendor\Model;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Post|string {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
                'php_version' => '8.0',
            ],
            'overrideWithATypeWhoseParentIsUnknownBeforePhp74' => [
                'code' => '<?php
                    final class Post extends Vendor\Model {}

                    interface Exporter {
                        public function export(): Vendor\Model;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Post {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
                'php_version' => '7.3',
            ],
            'overrideWithATypeWhoseParentIsUnknownForAFinalClass' => [
                'code' => '<?php
                    final class Response {}

                    interface Exporter {
                        public function export(): Response;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Vendor\StreamedResponse {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
            ],
            'overrideWithATypeWhoseParentIsUnknownForAClassExtendingIt' => [
                'code' => '<?php
                    class Post extends Vendor\Model {}

                    interface Exporter {
                        public function export(): Post;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Vendor\Model {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
            ],
            'overrideWithATypeWhoseParentIsUnknownForAClassImplementingIt' => [
                'code' => '<?php
                    class Post implements Vendor\HasId {}

                    interface Exporter {
                        public function export(): Post;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Vendor\HasId {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
            ],
            'overrideWithATypeWhoseInterfaceIsUnknownForAClass' => [
                'code' => '<?php
                    class Response {}
                    final class Report implements Vendor\HasId {}

                    interface Exporter {
                        public function export(): Response;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Report {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
            ],
            'overrideWithATypeWhoseParentIsUnknownForASiblingClass' => [
                'code' => '<?php
                    class Model extends Vendor\Model {}
                    class User extends Model {}
                    class Post extends Model {}

                    interface Exporter {
                        public function export(): User;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Post {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'UndefinedDocblockClass', 'MissingDependency'],
            ],
            'overrideWithATypeWhoseInterfaceIsUnknownForAnotherInterfaceExtendingIt' => [
                'code' => '<?php
                    interface Named extends Vendor\HasId {}
                    class Report implements Vendor\HasId {}

                    interface Exporter {
                        public function export(): Named;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Report {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'UndefinedDocblockClass', 'MissingDependency'],
            ],
            'overrideWithATypeWhoseInterfaceIsUnknownForItsOwnChildInterface' => [
                'code' => '<?php
                    interface Broad extends Vendor\HasId {}
                    interface Narrow extends Broad {}

                    interface Exporter {
                        public function export(): Narrow;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Broad {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
            ],
            'overrideWithATypeWhoseParentIsUnknownForStatic' => [
                'code' => '<?php
                    interface Exporter {
                        public function export(): static;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Vendor\StreamedResponse {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'UndefinedDocblockClass', 'MissingDependency'],
                'php_version' => '8.0',
            ],
            'overrideWithATypeWhoseParentIsUnknownForAnIntersection' => [
                'code' => '<?php
                    interface Marker {}
                    class Response {}
                    final class Report implements Vendor\HasId {}

                    interface Exporter {
                        public function export(): Marker&Response;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Report {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'UndefinedDocblockClass', 'MissingDependency'],
                'php_version' => '8.1',
            ],
            'overrideWithATypeWhoseParentIsUnknownWithOtherTypeParams' => [
                'code' => '<?php
                    /** @template T */
                    class Box extends Vendor\Model {}

                    interface Exporter {
                        /** @return Box<string> */
                        public function export(): Box;
                    }

                    final class CsvExporter implements Exporter {
                        /** @return Box<int> */
                        public function export(): Box {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
                'error_levels' => ['UndefinedClass', 'UndefinedDocblockClass', 'MissingDependency'],
            ],
            'overrideWithAnUnknownTypeWithOtherTypeParams' => [
                'code' => '<?php
                    interface Exporter {
                        /** @return Vendor\Collection<string> */
                        public function export(): Vendor\Collection;
                    }

                    final class CsvExporter implements Exporter {
                        /** @return Vendor\Collection<int> */
                        public function export(): Vendor\Collection {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
                'error_levels' => ['UndefinedClass', 'UndefinedDocblockClass'],
            ],
            'overrideWithATypeWhoseParentIsUnknownWithOtherTypeParamsOfAKnownInterface' => [
                'code' => '<?php
                    /** @implements IteratorAggregate<int, int> */
                    abstract class Rows extends Vendor\Model implements IteratorAggregate {}

                    interface Exporter {
                        /** @return Traversable<int, string> */
                        public function export(): Traversable;
                    }

                    final class CsvExporter implements Exporter {
                        /** @return Rows */
                        public function export(): Rows {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
                'error_levels' => ['UndefinedClass', 'UndefinedDocblockClass', 'MissingDependency'],
            ],
            'overrideWithAParamTypeWhoseParentIsUnknownForASiblingClass' => [
                'code' => '<?php
                    class User extends Vendor\Model {}
                    class Post extends Vendor\Model {}

                    interface Exporter {
                        public function save(User $model): void;
                    }

                    final class CsvExporter implements Exporter {
                        public function save(Post $model): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'MissingDependency', 'ImplementedParamTypeMismatch'],
            ],
            'overrideWithATypeWhoseParentsAreKnownForAnUnknownClass' => [
                'code' => '<?php
                    final class Post {}

                    interface Exporter {
                        public function export(): Vendor\Model;
                    }

                    final class CsvExporter implements Exporter {
                        public function export(): Post {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
            ],
            'narrowerBoolParamOfANativeMethod' => [
                'code' => '<?php
                    class Date extends DateTime {
                        /** @param true $absolute */
                        public function diff(DateTimeInterface $targetObject, bool $absolute = true): DateInterval {
                            return parent::diff($targetObject, $absolute);
                        }
                    }',
                'error_message' => 'MoreSpecificImplementedParamType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowerIntRangeParamOfANativeMethod' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int<0, max>, bool> */
                    final class Flags implements ArrayAccess {
                        /** @param positive-int $offset */
                        public function offsetExists($offset): bool { return $offset > 1; }
                        public function offsetGet($offset): bool { return true; }
                        public function offsetSet($offset, $value): void {}
                        public function offsetUnset($offset): void {}
                    }',
                'error_message' => 'MoreSpecificImplementedParamType',
            ],
            'nativeMysqliRequiresReturnSignature' => [
                'code' => '<?php
                    final class Connection extends mysqli {
                        public function execute_query(string $query, ?array $params = null) {
                            return false;
                        }
                    }',
                'error_message' => 'MethodSignatureMustProvideReturnType',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'nativeCallmapSignatureRejectsIncompatibleReturnType' => [
                'code' => '<?php
                    final class Counter implements Countable {
                        public function count(): string {
                            return "one";
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'absentByRefReturnInDescendant' => [
                'code' => '<?php
                    interface Foo {
                        public function &foo(): int;
                    }

                    class Bar implements Foo {
                        public function foo(): int {
                            return 1;
                        }
                    }
                ',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'methodAnnotationReturnMismatch' => [
                'code' => '<?php
                /**
                * @method array bar()
                */
                interface Foo
                {
                    public function bar(): string;
                }',
                'error_message' => 'MismatchingDocblockReturnType',
            ],
            'methodAnnotationParamMismatch' => [
                'code' => '<?php
                /**
                * @method string bar(string $i)
                */
                interface Foo
                {
                    public function bar(int $i): string;
                }',
                'error_message' => 'MismatchingDocblockParamType',
            ],
            'finalClassSelfForStaticBefore85' => [
                'code' => '<?php
                    class a {
                        public function ret(): static {
                            return $this;
                        }
                    }

                    final class b extends a {
                        public function ret(): self {
                            return $this;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'finalClassOwnNameForStaticBefore85' => [
                'code' => '<?php
                    class a {
                        public function ret(): static {
                            return $this;
                        }
                    }

                    final class b extends a {
                        public function ret(): b {
                            return $this;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'finalClassParentNameForStatic' => [
                'code' => '<?php
                    class a {
                        public function ret(): static {
                            return $this;
                        }
                    }

                    final class b extends a {
                        public function ret(): a {
                            return $this;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'nonFinalClassSelfForStatic' => [
                'code' => '<?php
                    class a {
                        public function ret(): static {
                            return $this;
                        }
                    }

                    class b extends a {
                        public function ret(): self {
                            return $this;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'finalMethodSelfForStaticInNonFinalClass' => [
                'code' => '<?php
                    class a {
                        public function ret(): static {
                            return $this;
                        }
                    }

                    class b extends a {
                        final public function ret(): self {
                            return $this;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'finalClassNullableSelfForStaticBefore85' => [
                'code' => '<?php
                    class a {
                        public function ret(): ?static {
                            return $this;
                        }
                    }

                    final class b extends a {
                        public function ret(): ?self {
                            return $this;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'finalClassSelfForInterfaceStaticBefore85' => [
                'code' => '<?php
                    interface a {
                        public function ret(): static;
                    }

                    final class b implements a {
                        public function ret(): self {
                            return $this;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'finalClassSelfForAbstractTraitStaticBefore85' => [
                'code' => '<?php
                    trait t {
                        abstract public function ret(): static;
                    }

                    final class b {
                        use t;

                        public function ret(): self {
                            return $this;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'enumSelfForStaticBefore85' => [
                'code' => '<?php
                    interface a {
                        public function ret(): static;
                    }

                    enum b implements a {
                        case X;

                        public function ret(): self {
                            return $this;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'nativeToStringTraitAliasRequiresReturnSignature' => [
                'code' => '<?php
                    trait Renderer {
                        /** @return string */
                        public function render() { return "exception"; }
                    }
                    final class E extends Exception {
                        use Renderer { render as __toString; }
                    }',
                'error_message' => 'MethodSignatureMustProvideReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'conditionalReturnOnOneShapeOfAUnionWithAnotherTypeThanTheInheritedOne' => [
                'code' => '<?php
                    interface Guide {
                        /**
                         * @param array{a: int, b: int}|array{z: int} $p
                         * @return string
                         */
                        public function get(array $p): mixed;
                    }

                    abstract class Impl implements Guide {
                        /**
                         * @param array{a: int, b: int}|array{z: int} $p
                         * @return ($p is array{a: int, b: int} ? int : string)
                         */
                        #[Override]
                        abstract public function get(array $p): mixed;
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:36',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'toStringObjectDocblockReturnForStringDocblockReturn' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    interface I {
                        /** @return string */
                        public function m();
                    }

                    final class C implements I {
                        /** @return Foo */
                        public function m() { return new Foo(); }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
            ],
            'toStringObjectNativeReturnForStringDocblockReturn' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    interface I {
                        /** @return string */
                        public function m();
                    }

                    final class C implements I {
                        public function m(): Foo { return new Foo(); }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
            ],
            'toStringObjectOrStringReturnForStringReturn' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    interface I {
                        /** @return string */
                        public function m();
                    }

                    final class C implements I {
                        /** @return Foo|string */
                        public function m() { return new Foo(); }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
            ],
            'stringableReturnForStringReturn' => [
                'code' => '<?php
                    interface I {
                        /** @return string */
                        public function m();
                    }

                    final class C implements I {
                        public function m(): Stringable { return new Exception(); }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'toStringObjectSignatureReturnForStringSignatureReturn' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    interface I {
                        public function m(): string;
                    }

                    final class C implements I {
                        public function m(): Foo { return new Foo(); }
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'stringDocblockParamForToStringObjectDocblockParam' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    interface I {
                        /** @param Foo $x */
                        public function m($x): void;
                    }

                    final class C implements I {
                        /** @param string $x */
                        public function m($x): void {}
                    }',
                'error_message' => 'ImplementedParamTypeMismatch',
            ],
            'stringParamForStringOrStringableParam' => [
                'code' => '<?php
                    interface I {
                        /** @param string|Stringable $x */
                        public function m($x): void;
                    }

                    final class C implements I {
                        /** @param string $x */
                        public function m($x): void {}
                    }',
                'error_message' => 'MoreSpecificImplementedParamType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'toStringObjectReturnForNonEmptyStringReturn' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    interface I {
                        /** @return non-empty-string */
                        public function m();
                    }

                    final class C implements I {
                        /** @return Foo */
                        public function m() { return new Foo(); }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
            ],
            'nonEmptyStringParamForToStringObjectParam' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    interface I {
                        /** @param Foo $x */
                        public function m($x): void;
                    }

                    final class C implements I {
                        /** @param non-empty-string $x */
                        public function m($x): void {}
                    }',
                'error_message' => 'ImplementedParamTypeMismatch',
            ],
            'conditionalStringParamForToStringObjectParam' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    class P {
                        /** @param Foo $x */
                        public function m($x): void {}
                    }

                    /** @template T of bool */
                    final class C extends P {
                        /** @param (T is true ? string : non-empty-string) $x */
                        public function m($x): void {}
                    }',
                'error_message' => 'ImplementedParamTypeMismatch',
            ],
            'nonEmptyStringFirstConditionalParamForToStringObjectParam' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    class P {
                        /** @param Foo $x */
                        public function m($x): void {}
                    }

                    /** @template T of bool */
                    final class C extends P {
                        /** @param (T is true ? non-empty-string : int) $x */
                        public function m($x): void {}
                    }',
                'error_message' => 'ImplementedParamTypeMismatch',
            ],
            'stringSignatureParamForToStringObjectSignatureParam' => [
                'code' => '<?php
                    final class Foo {
                        public function __toString(): string { return "foo"; }
                    }

                    interface I {
                        public function m(Foo $x): void;
                    }

                    final class C implements I {
                        public function m(string $x): void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
        ];
    }
}
