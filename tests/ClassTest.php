<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_any;
use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function getcwd;
use function implode;
use function str_contains;

use const DIRECTORY_SEPARATOR;

final class ClassTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testParamNamedAsInAProjectAncestorMismatchesAnAncestorOutsideTheProject(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->getConfig()->allow_named_arg_calls = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $outside_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'outside.php';

        $this->addFile($outside_path, '<?php
            interface B {
                public function foo(string $b): void;
            }');
        $this->addFile($file_path, '<?php
            abstract class A {
                public function foo(string $a): void {}
            }

            final class KeepsA extends A implements B {
                public function foo(string $a): void {}
            }');

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFilesToShallowScan([$outside_path => $outside_path]);

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            ['ParamNameMismatch'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testAClassADependencyDeclaresPerPhpVersionIsTheDeclarationOfTheAnalysedVersion(): void
    {
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $outside_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'outside.php';

        $this->addFile($outside_path, '<?php
            namespace Lib;

            if (\PHP_VERSION_ID >= 80000) {
                class TokenPolyfill extends \PhpToken {}
            } else {
                class TokenPolyfill {
                    public function is(int $kind): bool {
                        return $kind === 1;
                    }
                }
            }');
        $this->addFile($file_path, '<?php
            final class Token extends Lib\TokenPolyfill {}

            function f(Token $t): bool {
                return $t->is(1);
            }');

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFilesToShallowScan([$outside_path => $outside_path]);

        $this->analyzeFile($file_path, new Context());

        $this->assertSame([], array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'));
    }

    public function testTheCodeAfterADuplicateClassDeclaredAfterATopLevelReturnDoesNotRun(): void
    {
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $first_path = self::$src_dir_path . 'first.php';
        $second_path = self::$src_dir_path . 'second.php';

        $this->addFile($first_path, '<?php
            class Duplicate {}');
        $this->addFile($second_path, '<?php
            return;

            class Duplicate {}

            if (rand(0, 1)) {
                class Later {}
            }');
        $this->addFile($file_path, '<?php
            new Later();');

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFilesToDeepScan([$first_path => $first_path]);
        $codebase->scanFiles();
        $codebase->scanner->addFilesToDeepScan([$second_path => $second_path]);

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            ['UndefinedClass'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testAnUndefinedClassOfTheSameNativeAndDocblockTypeIsReportedOnce(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @param UndefinedClass $a
                 */
                function foo(UndefinedClass $a): void {
                    echo 1;
                }

                final class A {
                    /** @var UndefinedClass */
                    public UndefinedClass $a;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = array_values(array_filter(
            IssueBuffer::getIssuesDataForFile($file_path),
            static fn(IssueData $issue): bool => $issue->type === 'UndefinedClass',
        ));

        // once for the parameter, and once for the property: at its docblock or at its native type
        self::assertCount(2, $issues);
        self::assertSame(3, $issues[0]->line_from);
        self::assertContains($issues[1]->line_from, [10, 11]);
    }

    /**
     * @param list<string> $expected_issues line and type of each issue
     */
    #[DataProvider('providerClassLikesThatExtendEachOther')]
    public function testClassLikesThatExtendEachOtherAreReported(string $code, array $expected_issues): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());

        self::assertSame($expected_issues, array_map(
            static fn(IssueData $issue): string => $issue->line_from . ' ' . $issue->type,
            IssueBuffer::getIssuesDataForFile($file_path),
        ));
    }

    /**
     * @return iterable<string, array{code: string, expected_issues: list<string>}>
     * @psalm-pure
     */
    public static function providerClassLikesThatExtendEachOther(): iterable
    {
        return [
            'propertyOfATemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @extends B<T>
                     */
                    class A extends B {
                        /** @var T|null */
                        public $p = null;
                    }
                    /**
                     * @template T
                     * @extends A<T>
                     */
                    class B extends A {
                        /** @var T|null */
                        public $p = null;
                    }',
                'expected_issues' => ['6 CircularReference'],
            ],
            'propertyOfClassesWithoutTemplates' => [
                'code' => '<?php
                    class A extends B { public int $p = 1; }
                    class B extends C { public int $p = 1; }
                    class C extends A { public int $p = 1; }
                    final class Child extends B { public int $p = 1; }',
                'expected_issues' => ['2 CircularReference'],
            ],
            'propertyOfAClassThatExtendsItself' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @extends A<T>
                     */
                    class A extends A {
                        /** @var T|null */
                        public $p = null;
                    }
                    new A();',
                'expected_issues' => ['6 CircularReference'],
            ],
            'newObjectOfTemplatedClasses' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @extends B<T>
                     */
                    class A extends B {
                        /** @var T */
                        private $t;
                        /** @param T $t */
                        public function __construct($t) { $this->t = $t; }
                        /** @return T */
                        public function get() { return $this->t; }
                    }
                    /**
                     * @template T
                     * @extends A<T>
                     */
                    class B extends A {}
                    /** @extends B<int> */
                    final class Child extends B {}
                    function takesString(string $s): void {}
                    takesString((new A(1))->get());
                    takesString((new B(1))->get());
                    takesString((new Child(1))->get());',
                'expected_issues' => [
                    '6 CircularReference',
                    '22 InvalidScalarArgument',
                    '23 InvalidScalarArgument',
                    '24 InvalidScalarArgument',
                ],
            ],
            'iterationOfTemplatedInterfaces' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @extends B<T>
                     * @extends IteratorAggregate<int, T>
                     */
                    interface A extends B, IteratorAggregate {}
                    /**
                     * @template T
                     * @extends A<T>
                     */
                    interface B extends A {}
                    /** @param A<string> $a */
                    function f(A $a): void {
                        foreach ($a as $value) {
                            echo $value;
                        }
                    }',
                'expected_issues' => ['7 CircularReference'],
            ],
            'constantOfAClass' => [
                'code' => '<?php
                    class A extends B { const X = 1; }
                    class B extends A { const Y = self::X; }
                    echo A::X, B::X, B::Y;',
                'expected_issues' => ['2 CircularReference'],
            ],
            'constantOfAnInterface' => [
                'code' => '<?php
                    interface A extends B { const X = 1; }
                    interface B extends A { const Y = self::X; }
                    final class C implements A {}
                    echo A::X, B::X, B::Y, C::X;',
                'expected_issues' => ['2 CircularReference'],
            ],
        ];
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props
     */
    public function testExtendsMysqli(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                class db extends mysqli {
                    public function close()
                    {
                        return true;
                    }

                    public function prepare(string $sql)
                    {
                        return false;
                    }

                    public function commit(?int $flags = null, ?string $name = null)
                    {
                        return true;
                    }

                    public function real_escape_string(string $string)
                    {
                        return "escaped";
                    }
                }',
        );
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('provideReservedNamesByPhpVersion')]
    public function testClassLikesNamedAfterAReservedNameAreReported(
        string $kind,
        string $php_version,
        bool $namespaced,
        array $expected,
    ): void {
        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        $this->project_analyzer->getConfig()->throw_exception = false;

        $names = [
            'bool', 'false', 'float', 'int', 'null', 'string', 'true', 'iterable', 'void', 'object', 'mixed', 'never',
            'integer',
        ];

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            "<?php\n" . ($namespaced ? "namespace A;\n" : '') . implode('', array_map(
                static fn(string $name): string => $kind . ' ' . $name . " {}\n",
                $names,
            )),
        );
        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            array_map(static fn(string $name): string => 'ReservedWord: ' . $name . ' is a reserved word', $expected),
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @return iterable<string, array{string, string, bool, list<string>}>
     * @psalm-pure
     */
    public static function provideReservedNamesByPhpVersion(): iterable
    {
        $reserved_in_70 = ['bool', 'false', 'float', 'int', 'null', 'string', 'true'];
        $reserved = [
            '7.0' => $reserved_in_70,
            '7.1' => [...$reserved_in_70, 'iterable', 'void'],
            '7.2' => [...$reserved_in_70, 'iterable', 'void', 'object'],
            '7.4' => [...$reserved_in_70, 'iterable', 'void', 'object'],
            '8.0' => [...$reserved_in_70, 'iterable', 'void', 'object', 'mixed'],
            '8.1' => [...$reserved_in_70, 'iterable', 'void', 'object', 'mixed', 'never'],
        ];

        foreach ($reserved as $php_version => $names) {
            foreach (['final class', 'interface', 'trait', 'enum'] as $kind) {
                if ($kind === 'enum' && $php_version !== '8.1') {
                    continue;
                }

                yield $kind . ' in PHP ' . $php_version => [$kind, $php_version, false, $names];
                yield 'namespaced ' . $kind . ' in PHP ' . $php_version => [$kind, $php_version, true, $names];
            }
        }
    }

    public function testArrayOfClassStringChecksItsLiteralsAsClassNames(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array<class-string> $input */
                function f(array $input): void {}

                f(["string"]);',
        );
        $this->analyzeFile($file_path, new Context(), false);

        self::assertContains('ReservedWord', array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'));
    }

    public function testArrayOfClassStringWithMembersThatDoNotTakeTheLiteralStillChecksItsLiterals(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array<class-string|null> $input */
                function a(array $input): void {}

                /** @param array<int, class-string|int> $input */
                function b(array $input): void {}

                /** @param array<class-string<Countable>|Closure> $input */
                function c(array $input): void {}

                /** @param array<\'a\'|class-string> $input */
                function d(array $input): void {}

                /** @param array<numeric-string|class-string> $input */
                function e(array $input): void {}

                a(["NoSuchClassA"]);
                b(["NoSuchClassB"]);
                c(["NoSuchClassC"]);
                d(["NoSuchClassD"]);
                e(["NoSuchClassE"]);',
        );
        $this->analyzeFile($file_path, new Context(), false);

        $messages = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message');

        foreach (['NoSuchClassA', 'NoSuchClassB', 'NoSuchClassC', 'NoSuchClassD', 'NoSuchClassE'] as $class) {
            self::assertTrue(
                array_any($messages, static fn(string $message): bool => str_contains($message, $class)
                    && str_contains($message, 'does not exist')),
                $class,
            );
        }
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'parentConstructorOfAClassDeclaredInANestedBlockSetsItsProperties' => [
                'code' => '<?php
                    
                    if (function_exists("foo_x")) {
                        try {
                            abstract class InTry {
                                protected int $x;
                                public function __construct() { $this->x = 1; }
                            }
                        } finally {
                        }

                        if (function_exists("foo_y")) {
                            abstract class InNestedIf {
                                protected int $y;
                                public function __construct() { $this->y = 1; }
                            }
                        }
                    }

                    final class ChildOfInTry extends InTry {
                        public function __construct() { parent::__construct(); }
                    }

                    final class ChildOfInNestedIf extends InNestedIf {
                        public function __construct() { parent::__construct(); }
                    }',
            ],
            'parentConstructorOfAClassDeclaredInAnyBlockSetsItsProperties' => [
                'code' => '<?php
                    try {
                        echo 1;
                    } catch (Exception $e) {
                        abstract class InCatch {
                            protected int $x;
                            public function __construct() { $this->x = 1; }
                        }
                    }

                    final class ChildOfCatch extends InCatch {
                        public function __construct() { parent::__construct(); }
                    }

                    switch (rand(0, 1)) {
                        case 1:
                        abstract class InSwitch {
                            protected int $x;
                            public function __construct() { $this->x = 1; }
                        }
                            break;
                    }

                    final class ChildOfSwitch extends InSwitch {
                        public function __construct() { parent::__construct(); }
                    }

                    while (rand(0, 1)) {
                        abstract class InWhile {
                            protected int $x;
                            public function __construct() { $this->x = 1; }
                        }
                        break;
                    }

                    final class ChildOfWhile extends InWhile {
                        public function __construct() { parent::__construct(); }
                    }

                    do {
                        abstract class InDo {
                            protected int $x;
                            public function __construct() { $this->x = 1; }
                        }
                    } while (false);

                    final class ChildOfDo extends InDo {
                        public function __construct() { parent::__construct(); }
                    }

                    for ($i = 0; $i < 1; $i++) {
                        abstract class InFor {
                            protected int $x;
                            public function __construct() { $this->x = 1; }
                        }
                    }

                    final class ChildOfFor extends InFor {
                        public function __construct() { parent::__construct(); }
                    }

                    foreach ([1] as $_) {
                        abstract class InForeach {
                            protected int $x;
                            public function __construct() { $this->x = 1; }
                        }
                    }

                    final class ChildOfForeach extends InForeach {
                        public function __construct() { parent::__construct(); }
                    }

                    {
                        abstract class InBlock {
                            protected int $x;
                            public function __construct() { $this->x = 1; }
                        }
                    }

                    final class ChildOfBlock extends InBlock {
                        public function __construct() { parent::__construct(); }
                    }

                    declare(ticks=1) {
                        abstract class InDeclare {
                            protected int $x;
                            public function __construct() { $this->x = 1; }
                        }
                    }

                    final class ChildOfDeclare extends InDeclare {
                        public function __construct() { parent::__construct(); }
                    }',
            ],
            'parentConstructorOfAClassDeclaredInANestedBlockOfANamespaceSetsItsProperties' => [
                'code' => '<?php
                    namespace Foo;
                    if (function_exists("foo_x")) {
                        try {
                            abstract class InTry {
                                protected int $x;
                                public function __construct() { $this->x = 1; }
                            }
                        } finally {
                        }

                        if (function_exists("foo_y")) {
                            abstract class InNestedIf {
                                protected int $y;
                                public function __construct() { $this->y = 1; }
                            }
                        }
                    }

                    final class ChildOfInTry extends InTry {
                        public function __construct() { parent::__construct(); }
                    }

                    final class ChildOfInNestedIf extends InNestedIf {
                        public function __construct() { parent::__construct(); }
                    }',
            ],
            'parentConstructorOfAClassDeclaredInAnIfInANamespaceSetsTheProperty' => [
                'code' => '<?php
                    namespace Foo;

                    if (function_exists("foo_x")) {
                        abstract class P {
                            protected int $x;

                            public function __construct() {
                                $this->x = 1;
                            }
                        }
                    } else {
                        abstract class Q {
                            protected int $y;

                            public function __construct() {
                                $this->y = 1;
                            }
                        }
                    }

                    final class C extends P {
                        public function __construct() {
                            parent::__construct();
                        }
                    }

                    final class D extends Q {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
            ],
            'parentConstructorOfAClassDeclaredInBothBranchesOfAnIfInANamespaceIsTheScannedOne' => [
                'code' => '<?php
                    namespace Foo;

                    if (class_exists(\ArrayObject::class)) {
                        abstract class P {
                            protected int $x;

                            public function __construct() {
                                $this->x = 1;
                            }
                        }
                    } else {
                        abstract class P {
                            protected int $x;

                            public function __construct() {}
                        }
                    }

                    final class C extends P {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
            ],
            'parentConstructorOfAClassDeclaredAgainAfterTheIfInANamespaceIsTheOneOfTheIf' => [
                'code' => '<?php
                    namespace N {
                        if (PHP_VERSION_ID >= 70000) {
                            abstract class P {
                                protected int $x;

                                public function __construct() {
                                    $this->x = 1;
                                }
                            }

                            return;
                        }

                        abstract class P {
                            protected int $x;

                            public function __construct() {}
                        }
                    }

                    namespace {
                        final class C extends \N\P {
                            public function __construct() {
                                parent::__construct();
                                echo $this->x;
                            }
                        }
                    }',
            ],
            'classDeclaredInAnIfOfANamespaceThatIsNotTakenIsNotAnalysed' => [
                'code' => '<?php
                    namespace Foo;

                    if (class_exists(Missing::class)) {
                        final class A {
                            public function f(): int {
                                return "";
                            }
                        }
                    } else {
                        throw new \LogicException("no");
                    }',
            ],
            'classDeclaredInAnIfAfterAReturnIsNotAnalysed' => [
                'code' => '<?php
                    return;

                    if (function_exists("foo_x")) {
                        final class A {
                            public function f(): int {
                                return "";
                            }
                        }
                    }',
            ],
            'classDeclaredInAnIfOfANamespaceAfterAReturnIsNotAnalysed' => [
                'code' => '<?php
                    namespace Foo;

                    return;

                    if (function_exists("foo_x")) {
                        final class A {
                            public function f(): int {
                                return "";
                            }
                        }
                    }',
            ],
            'parentConstructorOfAClassDeclaredInAnIfOfTheGlobalNamespaceSetsTheProperty' => [
                'code' => '<?php
                    if (function_exists("foo_x")) {
                        abstract class P {
                            protected int $x;

                            public function __construct() {
                                $this->x = 1;
                            }
                        }
                    }

                    final class C extends P {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
            ],
            'classUnderAGuardThatIsFalseForWhatTheFileDeclaredIsNotAnalysed' => [ // #15198
                'code' => '<?php
                    namespace App;

                    final class Known {}
                    interface KnownInterface {}

                    if (!class_exists(Known::class)) {
                        final class NeverDeclared {
                            public function f(): string {
                                return 1;
                            }
                        }
                    }

                    if (class_exists(KnownInterface::class)) {
                        final class NotAClass {
                            public function f(): string {
                                return 2;
                            }
                        }
                    }

                    if (enum_exists(Known::class)) {
                        final class NotAnEnum {
                            public function f(): string {
                                return 3;
                            }
                        }
                    }

                    if (class_exists(Known::class)) {
                        final class Declared {}
                    } else {
                        final class Fallback {
                            public function f(): string {
                                return 4;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classDeclaredUnderADefinedCheckOfAClassConstantIsTheOneItSelects' => [
                'code' => '<?php
                    namespace App;

                    use ReflectionClass;

                    if (defined(ReflectionClass::class . "::IS_FINAL")) {
                        final class A {
                            public function v(): bool { return true; }
                        }
                    } else {
                        final class A {
                            public function v(): void {}
                        }
                    }

                    if (defined("ReflectionClass::NO_SUCH_CONSTANT")) {
                        final class B {
                            public function v(): bool { return true; }
                        }
                    } else {
                        final class B {
                            public function v(): int { return 1; }
                        }
                    }

                    $a = (new A())->v();
                    $b = (new B())->v();',
                'assertions' => [
                    '$a===' => 'bool',
                    '$b===' => 'int',
                ],
            ],
            'existenceChecksAreReadWhateverTheirCaseAndTheBackslashOfTheirArgument' => [
                'code' => '<?php
                    namespace App;

                    if (!Function_Exists("strtolower")) {
                        final class A {}
                    } else {
                        final class A {
                            public function v(): int { return 1; }
                        }
                    }

                    if (!Class_Exists("ArrayObject")) {
                        final class B {}
                    } else {
                        final class B {
                            public function v(): int { return 1; }
                        }
                    }

                    if (!DEFINED("PHP_EOL")) {
                        final class C {}
                    } else {
                        final class C {
                            public function v(): int { return 1; }
                        }
                    }

                    if (!defined("\\PHP_EOL")) {
                        final class D {}
                    } else {
                        final class D {
                            public function v(): int { return 1; }
                        }
                    }

                    $v = (new A())->v() + (new B())->v() + (new C())->v() + (new D())->v();',
            ],
            'classDeclaredUnderAComparisonWithThePhpVersionIsTheOneItSelects' => [
                'code' => '<?php
                    if (PHP_VERSION_ID >= 80100) {
                        final class A {
                            public function v(): int { return 1; }
                        }
                    } else {
                        final class A {}
                    }

                    if (80100 > \PHP_VERSION_ID) {
                        final class B {}
                    } else {
                        final class B {
                            public function v(): int { return 1; }
                        }
                    }

                    if (PHP_VERSION_ID > 80100) {
                        final class C {}
                    } else {
                        final class C {
                            public function v(): int { return 1; }
                        }
                    }

                    if (80100 <= PHP_VERSION_ID) {
                        final class D {
                            public function v(): int { return 1; }
                        }
                    } else {
                        final class D {}
                    }

                    $v = (new A())->v() + (new B())->v() + (new C())->v() + (new D())->v();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classDeclaredUnderVersionCompareWithPhpVersion' => [
                'code' => '<?php
                    use function version_compare as compare;

                    if (version_compare(PHP_VERSION, "8.0", ">=")
                        && compare(PHP_VERSION, "8.1", ">=")
                        && version_compare(PHP_VERSION, "8.2.0") >= 0
                        && 0 >= \VERSION_COMPARE("8.3.0", PHP_VERSION)
                    ) {
                        final class A {
                            public function value(): int { return 1; }
                        }
                    } else {
                        final class A {}
                    }

                    if (version_compare("8.4", \PHP_VERSION, "le")) {
                        final class B {}
                    } else {
                        final class B {
                            public function value(): int { return 1; }
                        }
                    }

                    echo (new A())->value() + (new B())->value();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'classDeclaredUnderVersionCompareWithPhpversionAtPatchBoundary' => [
                'code' => '<?php
                    if (\VERSION_COMPARE(phpversion(), "8.3", ">")) {
                        final class A {
                            public function value(): int { return 1; }
                        }
                    } else {
                        final class A {}
                    }

                    echo (new A())->value();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'paramNamedAsInOneOfTwoConflictingAncestors' => [
                'code' => '<?php
                    class A {
                        public function foo(string $a): void {}
                    }

                    interface B {
                        public function foo(string $b): void;
                    }

                    final class KeepsTheNameOfTheParent extends A implements B {
                        public function foo(string $a): void {}
                    }

                    final class KeepsTheNameOfTheInterface extends A implements B {
                        public function foo(string $b): void {}
                    }',
            ],
            'aLazyGhostInitializerPassedByNameOrToReflectionObject' => [
                'code' => '<?php
                    final class Example {
                        public function __construct(public int $prop) {}
                    }
                    $reset = new Example(1);
                    $reflector = new ReflectionClass(Example::class);
                    $reflector->resetAsLazyGhost(initializer: static function (Example $object): void {
                        $object->__construct(2);
                    }, object: $reset);
                    $ghost = (new ReflectionObject($reset))->newLazyGhost(static function (Example $object): void {
                        $object->__construct(3);
                    });',
                'assertions' => [],
                'ignored_issues' => ['ArgumentTypeCoercion'],
                'php_version' => '8.4',
            ],
            'aLazyGhostInitializerConstructsTheObject' => [
                'code' => '<?php
                    final class Example {
                        public function __construct(public int $prop) {}
                    }
                    $reflector = new ReflectionClass(Example::class);
                    $ghost = $reflector->newLazyGhost(function (Example $object): void {
                        $object->__construct(1);
                    });
                    $reset = new Example(2);
                    $reflector->resetAsLazyGhost($reset, static function (Example $object): void {
                        $object->__construct(3);
                    });',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'arrayOfLiteralStringOrClassStringIsNotCheckedAsClassName' => [
                'code' => '<?php
                    /** @param array<"string"|"int"|class-string> $input */
                    function f(array $input): void {}

                    f(["string", Countable::class]);',
            ],
            'classStringNewWithMatchingArguments' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        final public function __construct(public int $val = 0, public string $name = "") {}
                    }

                    /**
                     * @param class-string<A> $class
                     */
                    function f(string $class): A {
                        $a = new $class();
                        $b = new $class(1);
                        return new $class(val: 1, name: "a");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringNewOfAnIntersectionKeepsTheIntersection' => [
                'code' => '<?php
                    interface I {
                        public function i(): void;
                    }

                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        public function __construct(public int $v = 0) {}
                    }

                    /**
                     * @return class-string<A&I>
                     */
                    function getClass(): string {
                        throw new RuntimeException();
                    }

                    $c = getClass();
                    $x = new $c(1);
                    $x->i();',
                'assertions' => [
                    '$x===' => 'A&I',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringNewOfAnAbstractClassIsNotAnAbstractInstantiation' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class A {
                        public function __construct(public int $val = 0) {}
                    }

                    /**
                     * @param class-string<A> $class
                     */
                    function f(string $class): A {
                        return new $class(1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newOfTheClassOfAFinalObject' => [
                'code' => '<?php
                    abstract class Base {
                        public function __construct(public string $s) {}
                    }
                    final class A extends Base {}
                    final class B extends Base {}

                    function f(A $a): A {
                        return new ($a::class)("x");
                    }

                    function g(A|B $a): Base {
                        $class = $a::class;
                        return new $class("x");
                    }

                    /**
                     * @param class-string<A> $class
                     */
                    function h(string $class): A {
                        return new $class("x");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newOfAnUnknownClassRunsItsArgumentsOnce' => [
                'code' => '<?php
                    /** @param class-string $class */
                    function f(string $class): int {
                        $i = 0;
                        new $class($i++);
                        return $i;
                    }

                    /** @var class-string $class */
                    $class = stdClass::class;
                    $i = 0;
                    $list = [];
                    $object = new $class($i++, $list[] = "a");',
                'assertions' => [
                    '$i===' => '1',
                    '$list===' => "list{'a'}",
                ],
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'newParentInAClosureOfAClassExtendingAnAlias' => [
                'code' => '<?php
                    class A {
                        public function __construct(public int $i) {}
                    }
                    class_alias(A::class, "AliasOfA");

                    class B extends AliasOfA {
                        /** @return Closure(): A */
                        public function f(): Closure {
                            return fn(): A => new parent(1);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringNewOfGenericClassKeepsTheTemplateArguments' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     * @template T
                     */
                    class Box {
                        /** @param T $value */
                        public function __construct(public $value) {}
                    }

                    /**
                     * @param class-string<Box<int>> $class
                     * @return Box<int>
                     */
                    function f(string $class): Box {
                        return new $class(1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofIterableDoesNotNarrowTheVariable' => [
                'code' => <<<'PHP'
                    <?php
                    function f(ArrayObject $o, mixed $m): void {
                        if ($o instanceof iterable) {
                            /** @psalm-check-type-exact $o = ArrayObject<array-key, mixed> */
                        } else {
                            /** @psalm-check-type-exact $o = ArrayObject<array-key, mixed> */
                        }

                        if ($m instanceof iterable) {
                            /** @psalm-check-type-exact $m = mixed */
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['ReservedWord'],
                'php_version' => '8.1',
            ],
            'referenceToAClassWhoseNameALaterPhpVersionReserves' => [
                'code' => '<?php
                    namespace A;

                    final class mixed {
                        public function foo(): int {
                            return 1;
                        }
                    }

                    final class never {}

                    function f(mixed $a): int {
                        return $a->foo();
                    }

                    f(new mixed());
                    $n = new never();',
                'assertions' => [
                    '$n===' => 'A\never',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'referenceToAGlobalClassLikeWhoseNameALaterPhpVersionReserves' => [
                'code' => '<?php
                    interface Object {
                        public function foo(): int;
                    }

                    final class Mixed implements Object {
                        public function foo(): int {
                            return 1;
                        }
                    }

                    interface Iterable {}

                    final class Void implements Iterable {}

                    function f(Mixed $a, Object $b): int {
                        return $a->foo() + $b->foo();
                    }

                    function g(Iterable $a): Void {
                        return $a instanceof Void ? $a : new Void();
                    }

                    f(new Mixed(), new Mixed());
                    g(new Void());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.0',
            ],
            'interfaceAndTraitNamedResource' => [
                'code' => '<?php
                    namespace A {
                        interface resource {}
                    }

                    namespace {
                        trait resource {}
                    }',
            ],
            'suppressedReservedNames' => [
                'code' => '<?php
                    /** @psalm-suppress ReservedWord */
                    final class int {}

                    /** @psalm-suppress ReservedWord */
                    interface string {}

                    /** @psalm-suppress ReservedWord */
                    trait float {}',
            ],
            'newStaticOfAClassImplementingAnInterfaceWithAConstructor' => [
                'code' => '<?php
                    interface Buildable {
                        public function __construct();
                    }

                    interface Product extends Buildable {}

                    abstract class Base implements Buildable {
                        public function __construct() {}

                        public static function build(): static {
                            return new static();
                        }
                    }

                    class Item implements Product {
                        public function __construct() {}

                        public static function create(): static {
                            return new static();
                        }
                    }

                    /** @param class-string<Item> $class */
                    function instantiate(string $class): Item {
                        return new $class();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newStaticWithArgumentsTheConstructorOfTheInterfaceAccepts' => [
                'code' => '<?php
                    interface Buildable {
                        public function __construct(int $x, string ...$names);
                    }

                    abstract class Base implements Buildable {
                        public function __construct(int|string $x, string ...$names) {}

                        public static function build(): static {
                            return new static(5, "a", "b");
                        }
                    }

                    abstract class WithoutItsOwnConstructor implements Buildable {
                        public static function build(): static {
                            return new static(5);
                        }
                    }

                    /** @param class-string<Base> $class */
                    function instantiate(string $class): Base {
                        return new $class(5);
                    }

                    /** @param class-string<Base> $class */
                    function instantiateWith(string $class, int $x): Base {
                        return new $class($x, "a");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'consistentConstructorClassUsingATraitConstructorKeepsTheOneOfTheTrait' => [
                'code' => '<?php
                    trait HasName {
                        public function __construct(public string $name, public int $age) {}
                    }

                    class Base {
                        public function __construct(bool $flag) {}
                    }

                    /**
                     * @psalm-consistent-constructor
                     */
                    class Child extends Base {
                        use HasName;
                    }

                    $child = new Child("name", 5);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'consistentConstructorClassKeepsTheConstructorOfItsParent' => [
                'code' => '<?php
                    class Base {
                        public function __construct(string $name) {}
                    }

                    /**
                     * @psalm-consistent-constructor
                     */
                    class Child extends Base {
                        public static function create(): static {
                            return new static("hello");
                        }
                    }

                    $direct = new Child("direct");
                    $created = Child::create();

                    /**
                     * @psalm-consistent-constructor
                     */
                    class Failure extends ErrorException {}

                    $native = new ErrorException("message", 0, E_WARNING, "file.php", 1);
                    $failure = new Failure("message", 0, E_WARNING, "file.php", 1);',
            ],
            'childOfAConsistentConstructorClassMatchesTheConstructorItInherits' => [
                'code' => '<?php
                    class Base {
                        public function __construct(string $name) {}
                    }

                    /**
                     * @psalm-consistent-constructor
                     */
                    class Child extends Base {}

                    class GrandChild extends Child {
                        public function __construct(string $name, int $optional = 0) {}
                    }',
            ],
            'classesOfBothBranchesOfAnUnknownAnd' => [
                'code' => '<?php
                    if (rand(0, 1) && rand(0, 1)) {
                        class First {}
                    } else {
                        class Second {}
                    }

                    new First();
                    new Second();',
            ],
            'classesOfBothBranchesOfAnUnknownLogicalAnd' => [
                'code' => '<?php
                    if (rand(0, 1) and rand(0, 1)) {
                        class First {}
                    } else {
                        class Second {}
                    }

                    new First();
                    new Second();',
            ],
            'classesOfBothBranchesOfAnUnknownOr' => [
                'code' => '<?php
                    if (rand(0, 1) || rand(0, 1)) {
                        class First {}
                    } else {
                        class Second {}
                    }

                    new First();
                    new Second();',
            ],
            'classesOfBothBranchesOfAnUnknownLogicalOr' => [
                'code' => '<?php
                    if (rand(0, 1) or rand(0, 1)) {
                        class First {}
                    } else {
                        class Second {}
                    }

                    new First();
                    new Second();',
            ],
            'overrideProtectedAccessLevelToPublic' => [
                'code' => '<?php
                    class A {
                        protected function fooFoo(): void {}
                    }

                    class B extends A {
                        public function fooFoo(): void {}
                    }',
            ],
            'reflectedParents' => [
                'code' => '<?php
                    $e = rand(0, 10)
                      ? new RuntimeException("m")
                      : null;

                    if ($e instanceof Exception) {
                      echo "good";
                    }',
            ],
            'namespacedAliasedClassCall' => [
                'code' => '<?php
                    namespace Aye {
                        class Foo {}
                    }
                    namespace Bee {
                        use Aye as A;

                        new A\Foo();
                    }',
            ],
            'abstractExtendsAbstract' => [
                'code' => '<?php
                    abstract class A {
                        /** @return void */
                        abstract public function foo();
                    }

                    abstract class B extends A {
                        /** @return void */
                        public function bar() {
                            $this->foo();
                        }
                    }',
            ],
            'missingParentWithFunction' => [
                'code' => '<?php
                    class B extends C {
                        public function fooA() { }
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'UndefinedClass',
                    'MissingReturnType',
                    'UnanalyzedCode',
                ],
            ],
            'subclassWithSimplerArg' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    class E1 {
                        /**
                         * @param A|B|null $a
                         */
                        public function __construct($a) {
                        }
                    }

                    class E2 extends E1 {
                        /**
                         * @param A|null $a
                         */
                        public function __construct($a) {
                            parent::__construct($a);
                        }
                    }',
            ],
            'subclassOfInvalidArgumentExceptionWithSimplerArg' => [
                'code' => '<?php
                    class A extends InvalidArgumentException {
                        /**
                         * @param string $message
                         * @param int $code
                         * @param Throwable|null $previous_exception
                         */
                        public function __construct($message, $code, $previous_exception) {
                            parent::__construct($message, $code, $previous_exception);
                        }
                    }',
            ],
            'classStringInstantiation' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $class = mt_rand(0, 1) === 1 ? Foo::class : Bar::class;
                    $object = new $class();',
                'assertions' => [
                    '$object' => 'Bar|Foo',
                ],
            ],
            'instantiateClassAndIsA' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class Foo {
                        public function bar() : void{}
                    }

                    /**
                     * @return string|null
                     */
                    function getFooClass() {
                        return mt_rand(0, 1) === 1 ? Foo::class : null;
                    }

                    $foo_class = getFooClass();

                    if (is_string($foo_class) && is_a($foo_class, Foo::class, true)) {
                        $foo = new $foo_class();
                        $foo->bar();
                    }',
            ],
            'returnStringAfterIsACheckWithClassConst' => [
                'code' => '<?php
                    class Foo{}
                    function bar(string $maybeBaz) : string {
                      if (!is_a($maybeBaz, Foo::class, true)) {
                        throw new Exception("not Foo");
                      }
                      return $maybeBaz;
                    }',
            ],
            'returnStringAfterIsACheckWithString' => [
                'code' => '<?php
                    class Foo{}
                    /** @param class-string $maybeBaz */
                    function bar(string $maybeBaz) : string {
                      if (!is_a($maybeBaz, Foo::class, true)) {
                        throw new Exception("not Foo");
                      }
                      return $maybeBaz;
                    }',
            ],
            'assignAnonymousClassToArray' => [
                'code' => '<?php
                    /**
                     * @param array<string, object> $array
                     */
                    function foo(array $array, string $key) : void {
                        foreach ($array as $i => $item) {
                            $array[$key] = new class() {};

                            if ($array[$i] === $array[$key]) {}
                        }
                    }',
            ],
            'getClassSelfClass' => [
                'code' => '<?php
                    class C {
                        public function work(object $obj): string {
                            if (get_class($obj) === self::class) {
                                return $obj->baz();
                            }
                            return "";
                        }

                        public function baz(): string {
                            return "baz";
                        }
                    }',
            ],
            'staticClassComparison' => [
                'code' => '<?php
                    class C {
                        public function foo1(): string {
                            if (static::class === D::class) {
                                return $this->baz();
                            }
                            return "";
                        }

                        public static function foo2(): string {
                            if (static::class === D::class) {
                                return static::bat();
                            }
                            return "";
                        }
                    }

                    class D extends C {
                        public function baz(): string {
                            return "baz";
                        }

                        /** @psalm-mutation-free */
                        public static function bat(): string {
                            return "baz";
                        }
                    }',
            ],
            'isAStaticClass' => [
                'code' => '<?php
                    class C {
                        public function foo1(): string {
                            if (is_a(static::class, D::class, true)) {
                                return $this->baz();
                            }
                            return "";
                        }

                        public static function foo2(): string {
                            if (is_a(static::class, D::class, true)) {
                                return static::bat();
                            }
                            return "";
                        }
                    }

                    class D extends C {
                        public function baz(): string {
                            return "baz";
                        }

                        /** @psalm-mutation-free */
                        public static function bat(): string {
                            return "baz";
                        }
                    }',
            ],
            'typedMagicCall' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    class B {
                        public function __call(string $methodName, array $args) : string {
                            return __METHOD__;
                        }
                    }
                    /** @psalm-no-seal-methods */
                    class A {
                        public function __call(string $methodName, array $args) : B {
                            return new B;
                        }
                    }
                    $a = (new A)->zugzug();
                    $b = (new A)->bar()->baz();',
                'assertions' => [
                    '$a' => 'B',
                    '$b' => 'string',
                ],
            ],
            'abstractCallToInterfaceMethod' => [
                'code' => '<?php
                    interface I {
                        public function fooBar(): array;
                    }

                    abstract class A implements I
                    {
                        public function g(): array {
                            return $this->fooBar();
                        }
                    }',
            ],
            'noCrashWhenIgnoringUndefinedClass' => [
                'code' => '<?php
                    class A extends B {
                        public function foo() {
                            parent::bar();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'UndefinedClass',
                    'UnanalyzedCode',
                ],
            ],
            'noCrashWhenIgnoringUndefinedParam' => [
                'code' => '<?php
                    function bar(iterable $_i) : void {}
                    function foo(C $c) : void {
                        bar($c);
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'UndefinedClass',
                    'InvalidArgument',
                ],
            ],
            'noCrashWhenIgnoringUndefinedReturnIterableArg' => [
                'code' => '<?php
                    function bar(iterable $_i) : void {}
                    function foo() : D {
                        return new D();
                    }
                    bar(foo());',
                'assertions' => [],
                'ignored_issues' => [
                    'UndefinedClass',
                    'InvalidArgument',
                ],
            ],
            'noCrashWhenIgnoringUndefinedReturnClassArg' => [
                'code' => '<?php
                    class Exists {}
                    function bar(Exists $_i) : void {}
                    function foo() : D {
                        return new D();
                    }
                    bar(foo());',
                'assertions' => [],
                'ignored_issues' => [
                    'UndefinedClass',
                    'InvalidArgument',
                ],
            ],
            'allowAbstractInstantiationOnPossibleChild' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class A {}

                    function foo(string $a_class) : void {
                        if (is_a($a_class, A::class, true)) {
                            new $a_class();
                        }
                    }',
            ],
            'markInferredMutationFreeDuringPropertyTypeInferenceAsActuallyInferred' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class AbstractClass
                    {
                        protected $renderer;

                        public function __construct(A $r)
                        {
                            $this->renderer = $r;
                        }
                    }

                    class ConcreteClass extends AbstractClass
                    {
                        public function __construct(A $r)
                        {
                            parent::__construct($r);
                        }
                    }
                ',
            ],
            'interfaceExistsCreatesClassString' => [
                'code' => '<?php
                    function funB(string $className) : ?ReflectionClass {
                        if (class_exists($className)) {
                            return new ReflectionClass($className);
                        }

                        if (interface_exists($className)) {
                            return new ReflectionClass($className);
                        }

                        return null;
                    }',
            ],
            'allowClassExistsAndInterfaceExists' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        if (class_exists($s) || interface_exists($s)) {}
                    }',
            ],
            'classExistsWithFalseArgRefinedAsString' => [
                'code' => '<?php
                    /**
                     * @param class-string $class
                     * @return string
                     */
                    function autoload(string $class) : string {
                        if (class_exists($class, false)) {
                            return $class;
                        }

                        return $class;
                    }',
            ],
            'allowNegatingClassExistsWithoutAutloading' => [
                'code' => '<?php
                    function specifyString(string $className): void{
                        if (!class_exists($className, false)) {
                            return;
                        }
                        new ReflectionClass($className);
                    }',
            ],
            'classExistsWithFalseArgInside' => [
                'code' => '<?php
                    function foo(string $s) : void {
                        if (class_exists($s, false)) {
                            /** @psalm-suppress MixedMethodCall */
                            new $s();
                        }
                    }',
            ],
            'classAliasOnNonexistentClass' => [
                'code' => '<?php
                    if (!class_exists(\Exception::class)) {
                        /** @psalm-suppress UndefinedClass */
                        class_alias(\Legacy_Exception::class, \Exception::class);
                    }

                    class T extends \Exception {

                    }',
                'assertions' => [],
                'ignored_issues' => ['PropertyNotSetInConstructor'],
            ],
            'classAliasNoException' => [
                'code' => '<?php
                    namespace {
                        class_alias("Bar\F1", "Bar\F2");
                    }

                    namespace Bar {
                        class F1 {
                            public static function baz() : void {}
                        }
                    }

                    namespace {
                        Bar\F2::baz();
                    }',
            ],
            'classAliasEcho' => [
                'code' => '<?php
                    class A { }
                    class_alias("A", "A_A");

                    echo A_A::class;',
            ],
            'classAliasWithAFunctionNameInUppercase' => [
                'code' => '<?php
                    class A {}
                    CLASS_ALIAS("A", "B");

                    function b(): B { return new B(); }',
            ],
            'classAliasTrait' => [
                'code' => '<?php
                    trait FeatureV1 {}
                    class_alias(FeatureV1::class, Feature::class);
                    class App { use Feature; }
                ',
            ],
            'classAliasParent' => [
                'code' => '<?php
                    class NewA {}
                    class_alias(NewA::class, OldA::class);
                    function action(NewA $_m): void {}

                    class OldAChild extends OldA {}
                    action(new OldA());
                    action(new OldAChild());',
            ],
            'classAliasInIsAOnMixed' => [
                'code' => '<?php
                    class Category {
                        /** @var list<int> */
                        public array $children = [];
                        public function id(): int { return 1; }
                    }
                    class_alias(Category::class, "OldCategory");

                    function byString(mixed $c): int {
                        return is_a($c, "OldCategory") ? count($c->children) : 0;
                    }
                    function byConstant(mixed $c): int {
                        return is_a($c, OldCategory::class) ? $c->id() : 0;
                    }
                    function bySubclass(mixed $c): int {
                        return is_subclass_of($c, OldCategory::class, false) ? $c->id() : 0;
                    }
                    function write(mixed $c): void {
                        if (is_a($c, OldCategory::class)) {
                            $c->children = [1];
                        }
                    }
                    /** @return Category|class-string<Category>|null */
                    function orClassString(mixed $c): Category|string|null {
                        return is_a($c, OldCategory::class, true) ? $c : null;
                    }',
                'assertions' => [],
                'ignored_issues' => ['ArgumentTypeCoercion', 'MixedArgument'],
                'php_version' => '8.0',
            ],
            'classAliasComparedWithTheClassOfMixed' => [
                'code' => '<?php
                    class Category {
                        public function id(): int { return 1; }
                    }
                    class_alias(Category::class, "OldCategory");

                    function byGetClass(mixed $c): int {
                        return get_class($c) === OldCategory::class ? $c->id() : 0;
                    }
                    function byGetDebugType(mixed $c): int {
                        return get_debug_type($c) === OldCategory::class ? $c->id() : 0;
                    }
                    function bySwitch(mixed $c): int {
                        switch (get_class($c)) {
                            case OldCategory::class:
                                return $c->id();
                            default:
                                return 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'classAliasInIsAOnUndefinedProperty' => [
                'code' => '<?php
                    class Category {
                        public function id(): int { return 1; }
                    }
                    class_alias(Category::class, "OldCategory");
                    class Registry {}

                    function f(): int {
                        return is_a(Registry::$category, OldCategory::class) ? Registry::$category->id() : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedPropertyFetch'],
            ],
            'classAliasInNewOfAString' => [
                'code' => '<?php
                    class Category {
                        public function id(): int { return 1; }
                    }
                    class_alias(Category::class, "OldCategory");

                    function f(): int {
                        $name = "OldCategory";
                        $category = new $name;

                        return $category->id();
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidStringClass'],
            ],
            'classAliasOfAnInterfaceOnAnObject' => [
                'code' => '<?php
                    class Category {}
                    interface HasId { public function id(): int; }
                    class_alias(HasId::class, "OldHasId");

                    function byIsA(Category $c): int {
                        return is_a($c, OldHasId::class) ? $c->id() : 0;
                    }
                    function byInstanceofString(Category $c): int {
                        $name = OldHasId::class;

                        return $c instanceof $name ? $c->id() : 0;
                    }',
            ],
            'classAliasOfAnInterfaceOnAClassString' => [
                'code' => '<?php
                    interface HasId { public function id(): int; }
                    class_alias(HasId::class, "OldHasId");

                    /** @param class-string $s */
                    function f(string $s): int {
                        return is_subclass_of($s, OldHasId::class) ? (new $s)->id() : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsafeInstantiation'],
            ],
            'classAliasOnAClassStringOfATemplate' => [
                'code' => '<?php
                    class Category {}
                    class_alias(Category::class, "OldCategory");

                    /**
                     * @template T of object
                     * @param class-string<T> $s
                     */
                    function f(string $s): void {
                        if (is_a($s, OldCategory::class, true)) {
                            new $s();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsafeInstantiation'],
            ],
            'classAliasOfAnInterfaceOnThisInATrait' => [
                'code' => '<?php
                    interface HasId { public function id(): int; }
                    class_alias(HasId::class, "OldHasId");

                    trait Identified {
                        public function get(): int {
                            return is_a($this, OldHasId::class) ? $this->id() : 0;
                        }
                    }
                    final class WithoutId { use Identified; }',
            ],
            'classAliasStaticProperty' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public static $prop = 1;
                    }
                    class_alias(A::class, B::class);
                    B::$prop = 123;',
            ],
            'classAliasOverADeclarationThatNeverRuns' => [
                'code' => '<?php
                    namespace Lib;

                    if (false) {
                        class OldName {}
                        interface OldI {}
                        trait OldT {}
                        enum OldE {}
                    }

                    class NewName {
                        public const int C = 1;
                        public static int $s = 1;
                        public int $p = 1;
                        public function get(): string { return "new!"; }
                        public static function make(): int { return 1; }
                    }
                    interface NewI { public function i(): int; }
                    trait NewT { public function t(): int { return 1; } }
                    enum NewE { case A; }

                    class_alias(NewName::class, OldName::class);
                    class_alias(NewI::class, OldI::class);
                    class_alias(NewT::class, OldT::class);
                    class_alias(NewE::class, OldE::class);

                    class Child extends OldName {}
                    class Impl implements OldI {
                        use OldT;
                        #[\Override]
                        public function i(): int { return 1; }
                    }

                    function takesOld(OldName $o): OldName { return $o; }
                    function takesInterface(OldI $i): int { return $i->i(); }

                    $get = (new OldName())->get();
                    $const = OldName::C;
                    $static = OldName::$s;
                    $call = OldName::make();
                    $case = OldE::A->name;
                    $inherited = (new Child())->get();
                    $property = takesOld(new NewName())->p;
                    $interface = takesInterface(new Impl());
                    $trait = (new Impl())->t();',
                'assertions' => [
                    '$get' => 'string',
                    '$const' => 'int',
                    '$static' => 'int',
                    '$call' => 'int',
                    '$case' => 'string',
                    '$inherited' => 'string',
                    '$property' => 'int',
                    '$interface' => 'int',
                    '$trait' => 'int',
                ],
                'ignored_issues' => ['TypeDoesNotContainType'],
                'php_version' => '8.3',
            ],
            'membersOfADeclarationThatNeverRunsReplacedByAClassAlias' => [
                'code' => '<?php
                    if (false) {
                        class OldName {
                            private int $count = 1;
                            public function __construct(private string $name) {}
                            public function describe(int $times): string {
                                return $this->name . $this->count . $times . self::make()->describe(1);
                            }
                            public static function make(): self { return new self("a"); }
                        }
                        interface OldI { public function only(): int; }
                        trait OldT { private int $n = 1; public function only(): int { return $this->n; } }
                    }
                    class NewName {}
                    interface NewI {}
                    trait NewT {}
                    class_alias(NewName::class, OldName::class);
                    class_alias(NewI::class, OldI::class);
                    class_alias(NewT::class, OldT::class);

                    class A extends OldName implements OldI { use OldT; }
                    new OldName();
                    new A();',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'classAliasBeforeTheDeclarationThatNeverRuns' => [
                'code' => '<?php
                    class NewName {
                        public function get(): string { return "new!"; }
                    }
                    class_alias(NewName::class, OldName::class);

                    if (\FALSE) {
                        class OldName {}
                    }

                    echo (new OldName())->get();',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'declarationThatNeverRunsIsKeptWithoutAnAliasOfAKnownClass' => [
                'code' => '<?php
                    if (false) {
                        class Generated {
                            public function get(): string { return ""; }
                        }
                        class Optional {
                            public function get(): string { return ""; }
                        }
                    }
                    class_alias("Missing\Vendor", "Optional");

                    echo (new Generated())->get();
                    echo (new Optional())->get();',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'typeArgumentsOfAliasedParents' => [
                'code' => '<?php
                    /** @template T */
                    interface NewI { /** @return T */ public function i(): mixed; }
                    /** @template T */
                    interface NewParentI { /** @return T */ public function p(): mixed; }
                    /** @template T */
                    abstract class NewC { /** @return T */ abstract public function c(): mixed; }
                    /** @template T */
                    trait NewT { /** @return T */ abstract public function t(): mixed; }
                    class_alias(NewI::class, OldI::class);
                    class_alias(NewParentI::class, OldParentI::class);
                    class_alias(NewC::class, OldC::class);
                    class_alias(NewT::class, OldT::class);

                    /** @extends OldParentI<int> */
                    interface ChildI extends OldParentI {}

                    /**
                     * @extends OldC<int>
                     * @implements OldI<int>
                     */
                    abstract class A extends OldC implements OldI, ChildI {
                        /** @use OldT<int> */
                        use OldT;
                    }

                    /** @param OldI<int> $i */
                    function takesI(OldI $i): int { return $i->i(); }
                    /** @param OldC<int> $c */
                    function takesC(OldC $c): int { return $c->c(); }
                    function takesA(A $a): int {
                        return takesI($a) + takesC($a) + $a->t() + $a->p();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starTypeArgumentOfAnAliasedParent' => [
                'code' => '<?php
                    /** @template T of int */
                    abstract class NewC { /** @return T */ abstract public function c(): mixed; }
                    class_alias(NewC::class, OldC::class);
                    /** @extends OldC<*> */
                    abstract class A extends OldC {}
                    function takesA(A $a): int { return $a->c(); }',
                'assertions' => [],
                'ignored_issues' => ['InvalidDocblock'],
                'php_version' => '8.0',
            ],
            'typeArgumentsOfAliasedParentsDeclaredWhereTheyNeverRun' => [
                'code' => '<?php
                    if (false) {
                        /**
                         * @template T
                         * @extends NewI<T>
                         */
                        interface OldI extends NewI {}
                        /** @template T */
                        interface OldParentI {}
                        /**
                         * @template T
                         * @extends NewC<T>
                         */
                        abstract class OldC extends NewC {}
                        /** @template T */
                        trait OldT {}
                    }
                    /** @template T */
                    interface NewI { /** @return T */ public function i(): mixed; }
                    /** @template T */
                    interface NewParentI { /** @return T */ public function p(): mixed; }
                    /** @template T */
                    abstract class NewC { /** @return T */ abstract public function c(): mixed; }
                    /** @template T */
                    trait NewT { /** @return T */ abstract public function t(): mixed; }
                    class_alias(NewI::class, OldI::class);
                    class_alias(NewParentI::class, OldParentI::class);
                    class_alias(NewC::class, OldC::class);
                    class_alias(NewT::class, OldT::class);

                    /** @extends OldParentI<int> */
                    interface ChildI extends OldParentI {}

                    /**
                     * @extends OldC<int>
                     * @implements OldI<int>
                     */
                    abstract class A extends OldC implements OldI, ChildI {
                        /** @use OldT<int> */
                        use OldT;
                    }

                    /** @param OldI<int> $i */
                    function takesI(OldI $i): int { return $i->i(); }
                    /** @param OldC<int> $c */
                    function takesC(OldC $c): int { return $c->c(); }
                    function takesA(A $a): int {
                        return takesI($a) + takesC($a) + $a->t() + $a->p();
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
                'php_version' => '8.0',
            ],
            'deprecatedAliasNamedAsATypeInheritedFromAnotherNamespace' => [
                'code' => '<?php
                    namespace Lib {
                        class Foo {}
                        class Api {
                            /** @param Foo $p */
                            public function m($p): void {}
                        }
                    }
                    namespace App {
                        if (false) {
                            /** @deprecated */
                            class Foo {}
                        }
                        class Bar {}
                        class_alias("App\Bar", "App\Foo");
                        class Kid extends \Lib\Api {
                            public function m($p): void {}
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType', 'MissingParamType'],
            ],
            'childOfAnAliasWhoseDeclarationThatNeverRunsIsFinal' => [
                'code' => '<?php
                    if (false) {
                        final class OldName {}
                    }
                    class NewName {}
                    class_alias(NewName::class, OldName::class);
                    class Child extends OldName {}',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType'],
            ],
            'aliasedInterfaceATraitRequires' => [
                'code' => '<?php
                    interface NewI {}
                    class_alias(NewI::class, OldI::class);

                    /** @psalm-require-implements NewI */
                    trait T {}

                    class A implements OldI {
                        use T;
                    }

                    class B extends A {
                        use T;
                    }

                    function takesNew(NewI $_): void {}
                    takesNew(new A());
                    takesNew(new B());',
            ],
            'aliasOfTheInterfaceATraitRequires' => [
                'code' => '<?php
                    interface NewI {}
                    class_alias(NewI::class, OldI::class);

                    /** @psalm-require-implements OldI */
                    trait T {}

                    class A implements NewI {
                        use T;
                    }

                    class NewC {}
                    class_alias(NewC::class, OldC::class);

                    /** @psalm-require-extends OldC */
                    trait U {}

                    class B extends NewC {
                        use U;
                    }',
            ],
            'classAliasInterfaceMethodCall' => [
                'code' => '<?php
                    interface NewI {}
                    class_alias(NewI::class, OldI::class);

                    class A implements OldI {
                        public function foo(): void {}
                    }

                    function action(A $a): void {
                        $a->foo();
                    }',
            ],
            'classAliasEnumCase' => [
                'code' => '<?php
                    enum Suit { case Hearts; }
                    class_alias(Suit::class, "SuitAlias");

                    $case = SuitAlias::Hearts;',
                'assertions' => [
                    '$case===' => 'enum(Suit::Hearts)',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classAliasEnumCaseThroughClassString' => [
                'code' => '<?php
                    enum Suit { case Hearts; }
                    class_alias(Suit::class, "SuitAlias");

                    /** @param SuitAlias::class $enum */
                    function hearts(string $enum): Suit {
                        return $enum::Hearts;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classAliasClassLiteralKeepsAliasSpelling' => [
                'code' => '<?php
                    enum Suit {}
                    class_alias(Suit::class, "SuitAlias");
                    interface HasLabel {}
                    class_alias(HasLabel::class, "LabelAlias");

                    $enum = SuitAlias::class;
                    $interface = LabelAlias::class;',
                'assertions' => [
                    '$enum===' => 'SuitAlias::class',
                    '$interface===' => 'LabelAlias::class',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classAliasInterfaceConstant' => [
                'code' => '<?php
                    interface HasLabel {
                        /** @var string */
                        public const LABEL = "x";
                    }
                    class_alias(HasLabel::class, "LabelAlias");

                    function f(): string {
                        return LabelAlias::LABEL;
                    }',
            ],
            'classAliasAttribute' => [
                'code' => '<?php
                    #[Attribute]
                    final class Tag {}
                    class_alias(Tag::class, "TagAlias");

                    #[Tag, TagAlias]
                    final class Tagged {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classAliasTraitInitializedInConstructor' => [
                'code' => '<?php
                    trait Greets {
                        private string $greeting;
                        private function init(): void {
                            $this->greeting = "hi";
                        }
                    }
                    class_alias(Greets::class, "GreetsAlias");

                    final class Greeter {
                        use GreetsAlias;
                        public function __construct() {
                            $this->init();
                        }
                    }',
            ],
            'classAliasPropertiesOf' => [
                'code' => '<?php
                    final class Row {
                        public int $id = 1;
                    }
                    class_alias(Row::class, "RowAlias");

                    /** @param properties-of<RowAlias> $p */
                    function id(array $p): int {
                        return $p["id"];
                    }',
            ],
            'classAliasImportType' => [
                'code' => '<?php
                    /** @psalm-type Row = array{id: int} */
                    final class Rows {}
                    class_alias(Rows::class, "RowsAlias");

                    /** @psalm-import-type Row from RowsAlias */
                    final class UsesRow {
                        /** @param Row $r */
                        public function id(array $r): int {
                            return $r["id"];
                        }
                    }',
            ],
            'classAliasImportTypeInIntersection' => [
                'code' => '<?php
                    /** @psalm-type Row = array{id: int} */
                    final class Rows {}
                    class_alias(Rows::class, "RowsAlias");

                    /** @psalm-import-type Row from RowsAlias */
                    final class UsesRow {
                        /** @param Row&array{name: string} $r */
                        public function id(array $r): int {
                            return $r["id"];
                        }
                    }',
            ],
            'resourceAndNumericSoftlyReserved' => [
                'code' => '<?php
                    namespace {
                        class Numeric {}
                    }

                    namespace Foo {
                        class Resource {}
                        class Numeric {}
                    }

                    namespace Bar {
                        use \Foo\Resource;
                        use \Foo\Numeric;

                        new \Foo\Resource();
                        new \Foo\Numeric();

                        new Resource();
                        new Numeric();

                        /**
                         * @param  Resource $r
                         * @param  Numeric  $n
                         * @return void
                         */
                        function foo(Resource $r, Numeric $n) : void {}
                    }',
            ],
            'inheritInterfaceFromParent' => [
                'code' => '<?php
                    class A {}
                    class AChild extends A {}

                    interface IParent {
                        public function get(): A;
                    }

                    interface IChild extends IParent {
                        /**
                         * @psalm-return AChild
                         */
                        public function get(): A;
                    }

                    class Concrete implements IChild {
                        public function get(): A {
                            return new AChild;
                        }
                    }',
            ],
            'classOfANegatedClassExistsIsDefinedInTheElseOfATernary' => [
                'code' => '<?php
                    function build(): ?object {
                        return !class_exists("DynamicClass")
                            ? null
                            : new DynamicClass();
                    }

                    function buildMatch(): ?object {
                        return match (true) {
                            !class_exists("OtherDynamicClass") => null,
                            default => new OtherDynamicClass(),
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
                'php_version' => '8.0',
            ],
            'classOfANegatedClassExistsIsDefinedOnTheRightOfAnOr' => [
                'code' => '<?php
                    function check(): bool {
                        return !class_exists("DynamicClass") || (new DynamicClass())->ok();
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall', 'MixedReturnStatement'],
            ],
            'classDeclaredByTheFirstStatementOfANegatedClassExistsBlock' => [
                'code' => '<?php
                    class Real {
                        public static function run(): void {}
                    }

                    if (!class_exists("Polyfill")) {
                        class_alias(Real::class, "Polyfill");
                        Polyfill::run();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'interfaceDeclaredByAClassAliasInANegatedInterfaceExistsBlock' => [
                'code' => '<?php
                    interface Real {
                        public static function run(): void;
                    }

                    if (!interface_exists("Polyfill")) {
                        class_alias("Real", "Polyfill");
                        /** @param Polyfill $p */
                        function f($p): void {
                            $p::run();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'classExistsProvedInAnElseThatFallsThroughIsKeptAfterTheIf' => [
                'code' => '<?php
                    function elseProvesFalls(bool $f): void {
                        if ($f) {
                            return;
                        } else {
                            if (!class_exists(Missing\\B::class)) {
                                return;
                            }
                        }

                        Missing\\B::run();
                    }

                    function ifAndElseBothProve(bool $f): void {
                        if ($f) {
                            if (!class_exists(Missing\\C::class)) {
                                return;
                            }
                        } else {
                            if (!class_exists(Missing\\C::class)) {
                                return;
                            }
                        }

                        Missing\\C::run();
                    }

                    function negatedElseIfReturns(bool $f): void {
                        if ($f) {
                            return;
                        } elseif (!class_exists(Missing\\A::class)) {
                            return;
                        } else {
                            echo 1;
                        }

                        Missing\\A::run();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'symbolsCheckedByAnElseIfThatReturnsExistAfterIt' => [
                'code' => '<?php
                    function checkedClass(bool $f): void {
                        if ($f) {
                            return;
                        } elseif (!class_exists(Missing\\A::class)) {
                            return;
                        }

                        Missing\\A::run();
                    }

                    function checkedFunction(bool $f): void {
                        if ($f) {
                            return;
                        } elseif (!function_exists("missing_function")) {
                            return;
                        }

                        missing_function();
                    }

                    function checkedInTheElse(bool $f): void {
                        if ($f) {
                            echo 1;
                        } elseif (!function_exists("missing_function")) {
                            echo 2;
                        } else {
                            missing_function();
                        }
                    }

                    function checkedConstant(bool $f): void {
                        if ($f) {
                            echo 1;
                        } elseif (!defined("MISSING_CONSTANT")) {
                            echo 2;
                        } else {
                            print_r(MISSING_CONSTANT);
                        }
                    }

                    function checkedConstantAfterTheIf(bool $f): void {
                        if ($f) {
                            return;
                        } elseif (!defined("OTHER_CONSTANT")) {
                            return;
                        }

                        print_r(OTHER_CONSTANT);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'classNameOfAClassThatANegatedClassExistsFoundMissing' => [
                'code' => '<?php
                    function install(): void {
                        if (!class_exists(Missing::class)) {
                            throw new LogicException(sprintf("Run: composer require %s", Missing::class));
                        }

                        Missing::run();
                    }

                    function install2(): void {
                        if (!class_exists("Missing2")) {
                            return;
                        }

                        Missing2::run();
                    }

                    function install3(): void {
                        if (!class_exists(Missing3::class)) {
                            echo Missing3::class;
                        } else {
                            Missing3::run();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'classImplementingAMissingInterfaceUnderInterfaceExistsInANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    if (interface_exists(\Missing\RunnerInterface::class)) {
                        final class Runner implements \Missing\RunnerInterface {
                            public function run(): int {
                                return 0;
                            }
                        }
                    } else {
                        final class Runner {
                            public function run(): void {}
                        }
                    }',
            ],
            'methodCallOnAClassAFileLevelClassExistsNamesKeepsItsReturnType' => [
                'code' => '<?php
                    namespace App;

                    interface TranslatorInterface {
                        public function trans(string $id): string;
                    }

                    class_exists(TranslatorInterface::class);

                    final class Ext {
                        public function __construct(private TranslatorInterface $translator) {}

                        public function trans(string $m): string {
                            return $this->translator->trans($m);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodOfAClassAfterAReturnGuardUsesTheMissingClass' => [
                'code' => '<?php
                    if (!class_exists(\\Missing\\Dep::class)) {
                        return;
                    }

                    final class UsesDep {
                        public function make(): void {
                            \\Missing\\Dep::create();
                            new \\Missing\\Dep();
                        }
                    }',
            ],
            'classImplementingAMissingInterfaceAfterAReturnOfTheFileInANamespace' => [
                'code' => '<?php
                    namespace App;

                    if (!interface_exists(\\Missing\\RunnerInterface::class)) {
                        return;
                    }

                    final class Runner implements \\Missing\\RunnerInterface {}',
            ],
            'classExtendingAMissingClassAfterAReturnOfTheFile' => [
                'code' => '<?php
                    if (!class_exists(\\Missing\\Base::class)) {
                        return;
                    }

                    final class Child extends \\Missing\\Base {}',
            ],
            'classAfterAReturnOfTheFileDoesNotDependOnTheMissingInterface' => [
                'code' => '<?php
                    if (!interface_exists(\\Missing\\RunnerInterface::class)) {
                        return;
                    }

                    final class Plain implements \\Countable {
                        public function count(): int {
                            return 0;
                        }
                    }',
            ],
            'interfaceAndEnumExtendingAMissingInterfaceAfterAReturnOfTheFile' => [
                'code' => '<?php
                    if (!interface_exists(\\Missing\\J::class)) {
                        return;
                    }

                    interface I extends \\Missing\\J {}

                    enum E: int implements \\Missing\\J {
                        case A = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classImplementingAMissingInterfaceAfterAThrowOfTheFile' => [
                'code' => '<?php
                    if (!interface_exists(\\Missing\\RunnerInterface::class)) {
                        throw new \\LogicException("missing");
                    }

                    final class Runner implements \\Missing\\RunnerInterface {}',
            ],
            'functionAndClassWithoutParentAfterAReturnOfTheFileAreStillDeclared' => [
                'code' => '<?php
                    if (!interface_exists(\\Missing\\RunnerInterface::class)) {
                        return;
                    }

                    final class Runner implements \\Missing\\RunnerInterface {}

                    final class Plain {
                        public function run(): int {
                            return helper();
                        }
                    }

                    function helper(): int {
                        return 1;
                    }',
            ],
            'classImplementingAMissingInterfaceUnderInterfaceExists' => [
                'code' => '<?php
                    if (interface_exists(\Missing\CacheException::class)) {
                        final class CacheException extends \Exception implements \Missing\CacheException {}
                    } else {
                        final class CacheException extends \Exception {}
                    }',
            ],
            'interfaceExtendingAMissingInterfaceUnderInterfaceExistsInANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    if (interface_exists(\Missing\Base::class)) {
                        interface I extends \Missing\Base {}
                    } else {
                        interface I {}
                    }',
            ],
            'enumImplementingAMissingInterfaceUnderInterfaceExistsInANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    if (interface_exists(\Missing\Base::class)) {
                        enum E implements \Missing\Base {
                            case A;
                        }
                    } else {
                        enum E {
                            case A;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitWithAMissingAttributeUnderClassExistsInANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    if (class_exists(\Missing\Attr::class)) {
                        #[\Missing\Attr]
                        trait T {}
                    } else {
                        trait T {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructorOfTheElseParentOfAFalseInterfaceExistsInitializesTheProperty' => [
                'code' => '<?php
                    if (interface_exists(\Missing\I::class)) {
                        abstract class P implements \Missing\I {
                            protected int $x;
                            public function __construct() {}
                        }
                    } else {
                        abstract class P {
                            protected int $x;
                            public function __construct() {
                                $this->x = 1;
                            }
                        }
                    }

                    final class C extends P {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
            ],
            'classDeclaredPerPhpVersionIsTheDeclarationOfTheAnalysedVersion' => [
                'code' => '<?php
                    namespace App;

                    if (\PHP_VERSION_ID >= 80000) {
                        class TokenPolyfill extends \PhpToken {}
                        return;
                    }

                    class TokenPolyfill {
                        public function is(int $kind): bool {
                            return $kind === 1;
                        }
                    }

                    final class Token extends TokenPolyfill {}

                    function f(Token $t): bool {
                        return $t->is(1);
                    }',
            ],
            'classDeclaredPerPhpVersionBeforeAReturnIsTheDeclarationOfTheAnalysedVersion' => [
                'code' => '<?php
                    namespace App;

                    function f(TokenPolyfill $t): bool {
                        return $t->is(1);
                    }

                    if (\PHP_VERSION_ID >= 80000) {
                        class TokenPolyfill extends \PhpToken {}
                        return;
                    }

                    class TokenPolyfill {
                        public function is(int $kind): bool {
                            return $kind === 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classDeclaredPerPhpVersionInAnElseBeforeAReturnIsTheDeclarationOfTheAnalysedVersion' => [
                'code' => '<?php
                    namespace App;

                    function f(TokenPolyfill $t): bool {
                        return $t->is(1);
                    }

                    if (\PHP_VERSION_ID < 80000) {
                        echo "7.x";
                    } else {
                        class TokenPolyfill extends \PhpToken {}
                        return;
                    }

                    class TokenPolyfill {
                        public function is(int $kind): bool {
                            return $kind === 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'functionDeclaredAfterATopLevelReturnIsDeclared' => [
                'code' => '<?php
                    echo hoisted();

                    if (\PHP_VERSION_ID >= 70000) {
                        return;
                    }

                    function hoisted(): string {
                        return "declared when the file is compiled";
                    }',
            ],
            'functionDeclaredAfterATopLevelReturnAndAClosureIsDeclared' => [
                'code' => '<?php
                    echo hoisted();

                    return;

                    $f = static fn(): int => 1;

                    function hoisted(): string {
                        return "declared when the file is compiled";
                    }',
            ],
            'functionDeclaredPerPhpVersionAfterAClosureInASkippedBranch' => [
                'code' => '<?php
                    if (\PHP_VERSION_ID < 70000) {
                        $f = static function (): int { return 1; };
                        echo $f();
                    }

                    if (\PHP_VERSION_ID < 70000) {
                        function version(): string { return "5"; }
                    } else {
                        function version(): int { return 7; }
                    }

                    $v = version();',
                'assertions' => ['$v' => 'int'],
            ],
            'classDeclaredPerPhpVersionAfterAnArrowFunctionInASkippedClass' => [
                'code' => '<?php
                    if (\PHP_VERSION_ID < 70000) {
                        final class Old {
                            /** @return array<int> */
                            public function f(): array { return array_map(fn(int $a): int => $a, [1]); }
                        }
                    }

                    if (\PHP_VERSION_ID < 70000) {
                        final class Feature { public function before70(): void {} }
                    } else {
                        final class Feature { public function since70(): void {} }
                    }

                    (new Feature())->since70();',
            ],
            'classDeclaredPerPhpVersionAfterAPropertyHookInASkippedClass' => [
                'code' => '<?php
                    if (\PHP_VERSION_ID < 80000) {
                        final class Old {
                            public int $p { get => 1; }
                        }
                    }

                    if (\PHP_VERSION_ID < 80000) {
                        final class Feature { public function before80(): void {} }
                    } else {
                        final class Feature { public function since80(): void {} }
                    }

                    (new Feature())->since80();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'anonymousClassUsingATraitInASkippedBranch' => [
                'code' => '<?php
                    trait T {
                        public function f(): int { return 1; }
                    }

                    if (\PHP_VERSION_ID < 70000) {
                        $o = new class { use T; };
                        echo $o->f();
                    }',
            ],
            'anonymousClassWithAnArrowFunctionInASkippedBranch' => [
                'code' => '<?php
                    if (\PHP_VERSION_ID < 70000) {
                        $o = new class {
                            public int $p = 1;

                            /** @return array<int> */
                            public function f(): array { return array_map(fn(int $a): int => $a + $this->p, [1]); }
                        };

                        foreach ($o->f() as $i) {
                            echo $i;
                        }
                    }

                    if (\PHP_VERSION_ID < 70000) {
                        final class Feature { public function before70(): void {} }
                    } else {
                        final class Feature { public function since70(): void {} }
                    }

                    (new Feature())->since70();',
            ],
            'classDeclaredPerPhpVersionAfterAnAnonymousClassInASkippedFunction' => [
                'code' => '<?php
                    if (\PHP_VERSION_ID < 70000) {
                        function old(): object {
                            return new class {
                                public function f(): int {
                                    final class Nested { public function g(): int { return (fn(): int => 1)(); } }

                                    return 1;
                                }
                            };
                        }
                    }

                    if (\PHP_VERSION_ID < 70000) {
                        final class Feature { public function before70(): void {} }
                    } else {
                        final class Feature { public function since70(): void {} }
                    }

                    (new Feature())->since70();',
            ],
            'classDeclaredAfterATopLevelReturnIsDeclared' => [
                'code' => '<?php
                    echo (new AfterReturn())->f();

                    if (\PHP_VERSION_ID >= 70000) {
                        return;
                    }

                    final class AfterReturn {
                        public function f(): string {
                            return "declared when the file is compiled";
                        }
                    }',
            ],
            'symbolsDeclaredPerPhpVersionInTheIfOfAnElseifChain' => [
                'code' => '<?php
                    namespace App;

                    if (\PHP_VERSION_ID >= 80100) {
                        function version(): string { return "8.1"; }
                        final class Feature { public function since81(): void {} }
                    } elseif (\PHP_VERSION_ID >= 80000) {
                        function version(): int { return 80000; }
                        final class Feature { public function since80(): void {} }
                    } else {
                        function version(): float { return 7.4; }
                        final class Feature { public function before80(): void {} }
                    }

                    $v = version();
                    (new Feature())->since81();',
                'assertions' => ['$v' => 'string'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'symbolsDeclaredPerPhpVersionInTheElseifOfAnElseifChain' => [
                'code' => '<?php
                    namespace App;

                    if (\PHP_VERSION_ID >= 80100) {
                        function version(): string { return "8.1"; }
                        final class Feature { public function since81(): void {} }
                    } elseif (\PHP_VERSION_ID >= 80000) {
                        function version(): int { return 80000; }
                        final class Feature { public function since80(): void {} }
                    } else {
                        function version(): float { return 7.4; }
                        final class Feature { public function before80(): void {} }
                    }

                    $v = version();
                    (new Feature())->since80();',
                'assertions' => ['$v' => 'int'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'symbolsDeclaredPerPhpVersionInTheElseOfAnElseifChain' => [
                'code' => '<?php
                    namespace App;

                    if (\PHP_VERSION_ID >= 80100) {
                        function version(): string { return "8.1"; }
                        final class Feature { public function since81(): void {} }
                    } elseif (\PHP_VERSION_ID >= 80000) {
                        function version(): int { return 80000; }
                        final class Feature { public function since80(): void {} }
                    } else {
                        function version(): float { return 7.4; }
                        final class Feature { public function before80(): void {} }
                    }

                    $v = version();
                    (new Feature())->before80();',
                'assertions' => ['$v' => 'float'],
            ],
            'classDeclaredPerPhpVersionInANestedIf' => [
                'code' => '<?php
                    if (\PHP_VERSION_ID >= 70000) {
                        if (\PHP_VERSION_ID >= 80000) {
                            final class Feature { public function since80(): void {} }
                        } else {
                            final class Feature { public function before80(): void {} }
                        }
                    } else {
                        final class Feature { public function before70(): void {} }
                    }

                    (new Feature())->before80();',
            ],
            'returnInARunningBranchOfAnIfThatMayNotRunKeepsTheRestOfTheFile' => [
                'code' => '<?php
                    if (getenv("SKIP") !== false) {
                        if (\PHP_VERSION_ID >= 70000) {
                            return;
                        }
                    }

                    final class After {}

                    new After();',
            ],
            'returnInARunningElseifAfterAConditionThatMayBeTrueKeepsTheRestOfTheFile' => [
                'code' => '<?php
                    if (getenv("SKIP") !== false) {
                        echo "skipped";
                    } elseif (\PHP_VERSION_ID >= 70000) {
                        return;
                    }

                    final class After {}

                    new After();',
            ],
            'classOfANegatedClassExistsInAnElseifExistsInItsElse' => [
                'code' => '<?php
                    function f(bool $c): void {
                        if ($c) {
                            echo 1;
                        } elseif (!class_exists(Optional::class)) {
                            echo 2;
                        } else {
                            new Optional();
                        }
                    }',
            ],
            'classesOfANegatedClassExistsOfAConjunctionStayPhantomAfterTheIf' => [
                'code' => '<?php
                    if (!(class_exists("A") && class_exists("B"))) {
                        throw new LogicException();
                    }

                    A::f();
                    B::f();',
            ],
            'classOfANegatedClassExistsInAVariableStaysPhantomAfterTheIf' => [
                'code' => '<?php
                    $missing = !class_exists("X");

                    if ($missing) {
                        throw new LogicException();
                    }

                    X::f();',
            ],
            'classExistsInAnArgumentOfANegatedCall' => [
                'code' => '<?php
                    final class Validator {
                        /**
                         * @param mixed $validation
                         */
                        public function isValid(string $email, $validation): bool {
                            return $email !== "" && $validation !== null;
                        }
                    }

                    function checkMethod(Validator $validator, string $email, object $fallback): void {
                        if (!$validator->isValid($email, class_exists(MessageIDValidation::class) ? new MessageIDValidation() : $fallback)) {
                            throw new LogicException();
                        }
                    }

                    function checkFunction(): void {
                        if (!is_object(class_exists(OtherValidation::class) ? new OtherValidation() : null)) {
                            throw new LogicException();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'noErrorsAfterClassExists' => [
                'code' => '<?php
                    if (class_exists(A::class)) {
                        if (method_exists(A::class, "method")) {
                            /** @psalm-suppress MixedArgument */
                            echo A::method();
                        }

                        echo A::class;
                        /** @psalm-suppress MixedArgument */
                        echo A::SOME_CONST;
                    }',
            ],
            'noCrashOnClassExists' => [
                'code' => '<?php
                    if (!class_exists(ReflectionGenerator::class)) {
                        class ReflectionGenerator {
                            private $prop;
                        }
                    }',
            ],
            'instanceofWithPhantomClass' => [
                'code' => '<?php
                    if (class_exists(NS\UnknonwClass::class)) {
                        null instanceof NS\UnknonwClass;
                    }
                ',
            ],
            'negatedClassExistsWithReturnCoversTheCodeAfter' => [
                'code' => '<?php
                    function foo(): void {
                        if (!class_exists(Missing\Thing::class)) {
                            return;
                        }

                        echo Missing\Thing::class;
                        Missing\Thing::run();
                    }',
            ],
            'negatedClassExistsInAnOrWithReturnCoversTheCodeAfter' => [
                'code' => '<?php
                    function foo(bool $flag): void {
                        if (!class_exists(Missing\Thing::class) || $flag) {
                            return;
                        }

                        Missing\Thing::run();
                    }',
            ],
            'twoNegatedClassExistsInAnOrWithReturnCoverTheCodeAfter' => [
                'code' => '<?php
                    function foo(): void {
                        if (!class_exists(Missing\Thing::class) || !class_exists(Missing\Other::class)) {
                            return;
                        }

                        Missing\Thing::run();
                        Missing\Other::run();
                    }',
            ],
            'negatedInterfaceExistsWithThrowCoversTheCodeAfter' => [
                'code' => '<?php
                    function foo(): void {
                        if (!interface_exists(Missing\Thing::class)) {
                            throw new Exception();
                        }

                        Missing\Thing::run();
                    }',
            ],
            'classExistsCoversTheCodeAfterAnIfWhoseElseLeaves' => [
                'code' => '<?php
                    function foo(): void {
                        if (class_exists(Missing\A::class)) {
                            echo 1;
                        } else {
                            return;
                        }

                        Missing\A::run();
                    }

                    function bar(): void {
                        if (class_exists(Missing\B::class)) {
                            echo 1;
                        } else {
                            throw new Exception();
                        }

                        Missing\B::run();
                    }

                    function baz(bool $flag): void {
                        if (class_exists(Missing\C::class)) {
                            echo 1;
                        } elseif ($flag) {
                            return;
                        } else {
                            throw new Exception();
                        }

                        Missing\C::run();
                    }',
            ],
            'classExistsCoversTheCodeAfterAnIfChainOnlyReachedThroughTheBlocksWhereTheClassExists' => [
                'code' => '<?php
                    function elseIfFallsThrough(bool $f): void {
                        if ($f) {
                            return;
                        } elseif (class_exists(Missing\A::class)) {
                            echo 1;
                        } else {
                            return;
                        }

                        Missing\A::run();
                    }

                    function nestedEarlyReturn(): void {
                        if (class_exists(Missing\A::class)) {
                            if (!class_exists(Missing\B::class)) {
                                return;
                            }
                        } else {
                            return;
                        }

                        Missing\A::run();
                        Missing\B::run();
                    }

                    function bothBlocksFallThrough(bool $f): void {
                        if ($f && class_exists(Missing\A::class)) {
                            echo 1;
                        } elseif (class_exists(Missing\A::class)) {
                            echo 2;
                        } else {
                            return;
                        }

                        Missing\A::run();
                    }',
            ],
            'classExistsCoversTheIfAndElseIfBody' => [
                'code' => '<?php
                    function foo(): void {
                        if (class_exists(Missing\Thing::class)) {
                            Missing\Thing::run();
                        } elseif (class_exists(Missing\Other::class)) {
                            Missing\Other::run();
                        }
                    }',
            ],
            'extendException' => [
                'code' => '<?php
                    class ME extends Exception {
                        protected $message = "hello";
                    }',
            ],
            'allowFinalReturnerForStatic' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        /** @return static */
                        public static function getInstance() {
                            return new static();
                        }
                    }

                    final class AChild extends A {
                        public static function getInstance() {
                            return new AChild();
                        }
                    }',
            ],
            'intersectWithStatic' => [
                'code' => '<?php
                    interface M1 {
                        /** @return M2&static */
                        function mock();
                    }

                    interface M2 {}

                    class A {}

                    /** @return A&M1 */
                    function intersect(A $a) {
                        assert($a instanceof M1);

                        if (rand(0, 1)) {
                            return $a;
                        }

                        $b = $a->mock();

                        return $b;
                    }',
            ],
            'preventDoubleStaticResolution1' => [
                'code' => '<?php

                    /**
                     * @template TTKey of array-key
                     * @template TTValue
                     *
                     * @extends ArrayObject<TTKey, TTValue>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class iter extends ArrayObject {
                        /**
                         * @return self<TTKey, TTValue>
                         */
                        public function stabilize(): self {
                            return $this;
                        }
                    }

                    class a {
                        /**
                         * @return iter<int, static>
                         */
                        public function ret(): iter {
                            return new iter([$this]);
                        }
                    }
                    class b extends a {
                    }

                    $a = new b;
                    $a = $a->ret();
                    $a = $a->stabilize();',
                'assertions' => [
                    '$a===' => 'iter<int, b>',
                ],
            ],
            'preventDoubleStaticResolution2' => [
                'code' => '<?php
                    /**
                     * @template TTKey of array-key
                     * @template TTValue
                     *
                     * @extends ArrayObject<TTKey, TTValue>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class iter extends ArrayObject {
                        /**
                         * @return self<TTKey, TTValue>
                         */
                        public function stabilize(): self {
                            return $this;
                        }
                    }

                    interface a {
                        /**
                         * @return iter<int, static>
                         */
                        public function ret(): iter;
                    }
                    class b implements a {
                        public function ret(): iter {
                            return new iter([$this]);
                        }
                    }

                    /** @var a */
                    $a = new b;
                    $a = $a->ret();
                    $a = $a->stabilize();',
                'assertions' => [
                    '$a===' => 'iter<int, a>',
                ],
            ],
            'preventDoubleStaticResolution3' => [
                'code' => '<?php
                    /**
                     * @template TTKey of array-key
                     * @template TTValue
                     *
                     * @extends ArrayObject<TTKey, TTValue>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class iter extends ArrayObject {
                        /**
                         * @return self<TTKey, TTValue>
                         */
                        public function stabilize(): self {
                            return $this;
                        }
                    }

                    interface a {
                        /**
                         * @return iter<int, a&static>
                         */
                        public function ret(): iter;
                    }
                    class b implements a {
                        public function ret(): iter {
                            return new iter([$this]);
                        }
                    }

                    /** @var a */
                    $a = new b;
                    $a = $a->ret();
                    $a = $a->stabilize();',
                'assertions' => [
                    '$a===' => 'iter<int, a>',
                ],
            ],
            'preventDoubleStaticResolutionAfterUnionWithNull' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @return self<T> */
                        public function same(): self {
                            return $this;
                        }
                    }

                    /** @template T */
                    interface Bag {
                        /** @return static<int> */
                        public function map(): static;
                    }

                    /** @return Bag<string> */
                    function bag(): Bag {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return Box<T|null>
                     */
                    function box(mixed $value): Box {
                        return new Box();
                    }

                    $bag = bag();
                    $a = box($bag->map());
                    $b = $a->same();
                    $c = $b->same();',
                'assertions' => [
                    '$a===' => 'Box<Bag<int>|null>',
                    '$b===' => 'Box<Bag<int>|null>',
                    '$c===' => 'Box<Bag<int>|null>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'preventDoubleStaticResolutionAfterUnionOfStatics' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @return self<T> */
                        public function same(): self {
                            return $this;
                        }
                    }

                    /** @template T */
                    interface Bag {
                        /** @return static<int> */
                        public function toInt(): static;

                        /** @return static<float> */
                        public function toFloat(): static;
                    }

                    /** @return Bag<string> */
                    function bag(): Bag {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return Box<T>
                     */
                    function box(mixed $value): Box {
                        return new Box();
                    }

                    $bag = bag();
                    $a = box(rand(0, 1) ? $bag->toInt() : $bag->toFloat());
                    $b = $a->same();',
                'assertions' => [
                    '$b===' => 'Box<Bag<float>|Bag<int>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'preventDoubleStaticResolutionAfterClosureInference' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @return self<T> */
                        public function same(): self {
                            return $this;
                        }

                        /**
                         * @template U
                         * @param Closure(T): U $f
                         * @return Box<U>
                         */
                        public function apply(Closure $f): self {
                            throw new RuntimeException();
                        }
                    }

                    /** @template T */
                    interface Bag {
                        /** @return static<int> */
                        public function map(): static;
                    }

                    /** @return Bag<string> */
                    function bag(): Bag {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return Box<T>
                     */
                    function box(mixed $value): Box {
                        return new Box();
                    }

                    $a = box(bag()->map())->apply(fn($x) => $x);
                    $b = $a->same();',
                'assertions' => [
                    '$a===' => 'Box<`_1:Bag<int>>',
                    '$b===' => 'Box<`_1:Bag<int>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticNarrowedInAGenericClassIsNotBoundToLaterReceivers' => [
                'code' => '<?php
                    /** @template T */
                    interface Collection {}

                    /**
                     * @template T
                     * @implements Collection<T>
                     */
                    class ListCollection implements Collection {
                        /** @param Collection<int> $collection */
                        public function test(Collection $collection): void {
                            if ($collection instanceof static) {
                                $a = box($collection)->same()->same();
                                /** @psalm-check-type-exact $a = Box<ListCollection<int>&Collection<int>&static> */;
                            }
                        }
                    }

                    /** @template T of int */
                    class IntCollection {
                        public function test(object $object): void {
                            if ($object instanceof static) {
                                $b = box($object)->same()->same();
                                /** @psalm-check-type-exact $b = Box<IntCollection<int>&static> */;
                            }
                        }
                    }

                    /** @template T */
                    final class Box {
                        /** @return self<T> */
                        public function same(): self {
                            return $this;
                        }
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @return Box<T>
                     */
                    function box(mixed $value): Box {
                        return new Box();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticMethodUsingNewStaticCalledSoThatStaticIsAConcreteClass' => [
                'code' => '<?php
                    abstract class Foo {
                        final public function __construct() {}

                        public static function create(): static {
                            return new static();
                        }

                        public function copy(): static {
                            return new static();
                        }

                        public static function viaSelf(): static {
                            return self::create();
                        }

                        public static function viaStatic(): static {
                            return static::create();
                        }
                    }

                    final class Sub extends Foo {
                        public static function viaParent(): static {
                            return parent::create();
                        }

                        public function viaNameFromAnInstance(): Foo {
                            return Foo::copy();
                        }
                    }

                    Sub::create();
                    Sub::viaSelf();
                    Sub::viaStatic();
                    Sub::viaParent();
                    (new Sub())->viaNameFromAnInstance();
                    $f = Foo::create(...);

                    /** @param class-string<Sub> $c */
                    function make(string $c): Foo {
                        return $c::create();
                    }
                    make(Sub::class);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticOnlyUsesPrivateMembersWhereNoSubclassCanReplaceTheClass' => [
                'code' => '<?php
                    final class FinalClass {
                        private const X = 1;
                        private static int $n = 0;

                        public function f(): int {
                            static::$n = static::X;
                            return static::make(static::$n);
                        }

                        private static function make(int $i): int {
                            return $i;
                        }
                    }

                    /** @final */
                    class DocblockFinal {
                        /** @var int */
                        private const X = 1;

                        public function f(): int {
                            return static::X;
                        }
                    }

                    enum Suit {
                        case Hearts;

                        private const X = 1;

                        public function f(): int {
                            return static::X;
                        }
                    }

                    class Base {
                        private const X = 1;
                        /** @var int */
                        protected const Y = 2;
                        private static int $n = 0;

                        public function f(): int {
                            return self::X + static::Y + self::$n + self::make() + static::shared();
                        }

                        private static function make(): int {
                            return 1;
                        }

                        protected static function shared(): int {
                            return 1;
                        }
                    }

                    trait MakesOne {
                        private static function one(): int {
                            return 1;
                        }

                        public function f(): int {
                            return static::one();
                        }
                    }

                    final class UsesMakesOne {
                        use MakesOne;
                    }

                    $o = new class {
                        /** @var int */
                        private const X = 1;

                        public function f(): int {
                            return static::X;
                        }
                    };',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticMethodUsingNewStaticOnlyForSubclassesCalledOnTheAbstractClass' => [
                'code' => '<?php
                    abstract class Foo {
                        final public function __construct() {}

                        public static function create(): self {
                            if (static::class === self::class) {
                                return new DefaultFoo();
                            }

                            return new static();
                        }
                    }

                    final class DefaultFoo extends Foo {}

                    Foo::create();',
            ],
            'staticMethodUsingNewStaticInABranchOrAGeneratorCalledOnTheAbstractClass' => [
                'code' => '<?php
                    abstract class Foo {
                        final public function __construct() {}

                        public static function ternary(): self {
                            return self::class === static::class ? new DefaultFoo() : new static();
                        }

                        public static function param(string $type): self {
                            if ($type === "default") {
                                return new DefaultFoo();
                            }

                            return new static();
                        }

                        public static function reflection(): ?self {
                            if ((new ReflectionClass(static::class))->isAbstract()) {
                                return null;
                            }

                            return new static();
                        }

                        public static function coalesce(?self $s): self {
                            return $s ?? new static();
                        }

                        public static function nullsafe(?Foo $s): ?self {
                            return $s?->with(new static());
                        }

                        public function with(self $o): self {
                            return $o;
                        }

                        /** @return Generator<int, static> */
                        public static function generate(): Generator {
                            yield new static();
                        }
                    }

                    final class DefaultFoo extends Foo {}

                    Foo::ternary();
                    Foo::param("x");
                    Foo::reflection();
                    Foo::coalesce(null);
                    Foo::nullsafe(null);
                    Foo::generate();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateStaticMethodUsingNewStaticCalledOnAConcreteSubclassFromTheAbstractClass' => [
                'code' => '<?php
                    abstract class Foo {
                        final public function __construct() {}

                        private static function create(): static {
                            return new static();
                        }

                        public static function make(): Foo {
                            return Sub::create();
                        }
                    }

                    final class Sub extends Foo {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticMethodPassingNewStaticToAStaticCallOnANullsafeChainCalledOnTheAbstractClass' => [
                'code' => '<?php
                    abstract class Foo {
                        final public function __construct() {}

                        public ?Foo $next = null;

                        public static function nullsafe(?Foo $s): ?Foo {
                            return $s?->next::of(new static());
                        }

                        public static function of(Foo $o): Foo {
                            return $o;
                        }
                    }

                    Foo::nullsafe(null);',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
                'php_version' => '8.0',
            ],
            'staticOfAMethodOverriddenWithSelfIsBoundToTheCalledClass' => [
                'code' => '<?php
                    abstract class Factory {
                        /** @return static */
                        abstract public static function make(): self;

                        /** @return static|null */
                        abstract public static function makeOrNull(): ?self;
                    }

                    /** @psalm-consistent-constructor */
                    class Concrete extends Factory {
                        public static function make(): self {
                            return new static();
                        }

                        public static function makeOrNull(): ?self {
                            return new static();
                        }
                    }

                    class Child extends Concrete {
                        public function onlyOnChild(): void {}
                    }

                    $child = Child::make();
                    $child->onlyOnChild();
                    $child_or_null = Child::makeOrNull();
                    if ($child_or_null) {
                        $child_or_null->onlyOnChild();
                    }',
                'assertions' => [
                    '$child===' => 'Child',
                    '$child_or_null===' => 'Child|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'genericStaticOfAnInheritedStaticFactoryIsBoundToTheFinalCalledClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Collection {
                        /** @return static<T> */
                        abstract public static function empty(): static;
                    }

                    /**
                     * @template T
                     * @extends Collection<T>
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class ListCollection extends Collection {
                        public static function empty(): static {
                            return new static();
                        }
                    }

                    /**
                     * @template T
                     * @extends ListCollection<T>
                     */
                    final class Leaf extends ListCollection {
                        public function onlyOnLeaf(): void {}
                    }

                    $leaf = Leaf::empty();
                    $leaf->onlyOnLeaf();',
                'assertions' => [
                    '$leaf===' => 'Leaf<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'allowTraversableImplementationAlongWithIteratorAggregate' => [
                'code' => '<?php
                    /**
                     * @implements Traversable<int, 1>
                     * @implements IteratorAggregate<int, 1>
                     */
                    final class C implements Traversable, IteratorAggregate {
                        public function getIterator() {
                            yield 1;
                        }
                    }
                ',
            ],
            'allowTraversableImplementationAlongWithIterator' => [
                'code' => '<?php
                    /**
                     * @implements Traversable<1, 1>
                     * @implements Iterator<1, 1>
                     */
                    final class C implements Traversable, Iterator {
                        public function current() { return 1; }
                        public function key() { return 1; }
                        public function next() { }
                        public function rewind() { }
                        public function valid() { return false; }
                    }
                ',
            ],
            'allowTraversableImplementationOnAbstractClass' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     *
                     * @implements Traversable<TKey, TValue>
                     */
                    abstract class C implements Traversable {}
                ',
            ],
            'allowIndirectTraversableImplementationOnAbstractClass' => [
                'code' => '<?php
                    /**
                     * @extends Traversable<int, int>
                     */
                    interface I extends Traversable {}
                    abstract class C implements I {}
                ',
            ],
            'newOnNamedObject' => [
                'code' => '<?php
                    $o = new stdClass;
                    $o2 = new $o;
                ',
                'assertions' => [
                    '$o2===' => 'stdClass',
                ],
            ],
            'newOnClassIntersectedWithObjectShapeKeepsMethods' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class A {
                        public ?int $a = null;
                    }

                    /** @param A&object{a: int} $o */
                    function f(object $o): void {
                        if (method_exists($o, "extra")) {
                            $n = new $o();
                            $a = $n->a;
                            /** @psalm-check-type-exact $a = int|null */
                            $n->extra();
                        }
                    }',
            ],
            'newOnObjectShapeIntersectedWithTemplate' => [
                'code' => '<?php
                    final class A {}

                    /**
                     * @template T of A
                     * @param object{a: int}&T $o
                     */
                    function f(object $o): void {
                        $n = new $o();
                        /** @psalm-check-type-exact $n = T */;
                    }',
            ],
            'newOnObjectShapeIntersectedWithGenericClassAndInterface' => [
                'code' => '<?php
                    interface I {}

                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     */
                    class Box {}

                    /** @param object{a: int}&Box<int>&I $o */
                    function f(object $o): void {
                        $n = new $o();
                        /** @psalm-check-type-exact $n = Box<int>&I */;
                    }',
            ],
            'classOfAnObjectShapeIntersectedWithClassIsTheClass' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class A {
                        public static int $count = 0;

                        public static function bar(): int {
                            return 1;
                        }
                    }

                    /** @param object{a: int}&A $o */
                    function f(object $o): int {
                        $c = get_class($o);
                        /** @psalm-check-type-exact $c = class-string<A&object{a: int}> */;
                        new $c();
                        $d = $o::class;
                        /** @psalm-check-type-exact $d = class-string<A&object{a: int}> */;
                        new $d();
                        return $o::bar() + $o::$count + [$o, "bar"]();
                    }',
            ],
            'unionOfObjectShapesIntersectedWithClassesKeepsTheClasses' => [
                'code' => '<?php
                    final class A {
                        public function foo(): void {}
                    }
                    final class B {
                        public function foo(): void {}
                    }

                    /** @param (object{a: int}&A)|(object{b: int}&B) $o */
                    function f(object $o): void {
                        /** @psalm-check-type-exact $o = A&object{a: int}|B&object{b: int} */;
                        $o->foo();
                    }',
            ],
            'objectCastsOfTheSameClassAreCombinedAsOneShape' => [
                'code' => '<?php
                    function narrowed(bool $b): int {
                        $o = $b ? (object) ["a" => 1] : (object) ["a" => null];
                        if ($o->a === null) {
                            return 0;
                        }
                        return $o->a;
                    }

                    function assigned(bool $b): string {
                        $o = $b ? (object) ["r" => 1] : (object) ["r" => null];
                        $o->r = "x";
                        return $o->r;
                    }',
            ],
            'typeOfAnObjectShapeIntersectedWithATemplateOrAStringIsNarrowed' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @template T of A
                     * @param (object{a: int}&T)|string $o
                     */
                    function g(object|string $o): int {
                        $t = gettype($o);
                        if ($t === "string") {
                            return strlen($o);
                        }
                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyOfAnObjectShapeIntersectedWithATemplateIsTheOneOfItsBound' => [
                'code' => '<?php
                    class A {
                        public static int $count = 0;
                    }

                    /**
                     * @template T of A
                     * @param object{a: int}&T $o
                     */
                    function f(object $o): int {
                        return $o::$count;
                    }',
            ],
            'classOfAnObjectShapeIntersectedWithTemplateIsTheTemplate' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @template T of A
                     * @param object{a: int}&T $o
                     * @return class-string<T>
                     */
                    function f(object $o): string {
                        return get_class($o);
                    }

                    /**
                     * @template T of A
                     * @param object{a: int}&T $o
                     * @return class-string<T>
                     */
                    function g(object $o): string {
                        return $o::class;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classOfAnObjectCastOfAnArrayIsStdClass' => [
                'code' => '<?php
                    $c = get_class((object) ["a" => 1]);
                    $o = (object) ["a" => 1];
                    $d = $o::class;',
                'assertions' => [
                    '$c===' => 'class-string<stdClass&object{a:1}>',
                    '$d===' => 'class-string<stdClass&object{a:1}>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newOnObjectOfAnonymousClass' => [
                'code' => '<?php
                    function f(): object {
                        $o = new class {};
                        return new $o;
                    }
                ',
            ],
            'newOnObjectOfAnonymousExtendingNamed' => [
                'code' => '<?php
                    function f(): Exception {
                        $o = new class extends Exception {};
                        return new $o;
                    }
                ',
            ],
            'newOnObjectOfAnonymousClassImplementingNamed' => [
                'code' => '<?php
                    interface I {}
                    function f(): I {
                        $o = new class implements I {};
                        return new $o;
                    }
                ',
            ],
            'throwAnonymousObjects' => [
                'code' => '<?php
                    throw new class extends Exception {};
                ',
            ],
            'throwTheResultOfNewOnAnAnonymousClass' => [
                'code' => '<?php
                    declare(strict_types=1);

                    $test = new class extends \Exception { };
                    throw new $test();
                ',
            ],
            'privateFinalConstructorsAreAllowed' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {
                        private final function __construct() {}
                    }
                    PHP,
            ],
            'singleInheritorIsAllowed' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-inheritors FooClass
                     */
                    class BaseClass {}
                    class FooClass extends BaseClass {}
                    PHP,
            ],
            'inheritorsNamedByATypeAliasAreAllowed' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Allowed = FooClass|BarClass
                     * @psalm-inheritors Allowed
                     */
                    interface BaseInterface {}
                    class FooClass implements BaseInterface {}
                    class BarClass implements BaseInterface {}

                    /**
                     * @psalm-import-type Allowed from BaseInterface as Imported
                     * @psalm-inheritors Imported|ChildInterface
                     */
                    interface OtherInterface {}
                    class BazClass extends FooClass implements OtherInterface {}
                    interface ChildInterface extends OtherInterface {}
                    PHP,
            ],
            'unionInheritorIsAllowed' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-inheritors FooClass|BarClass
                     */
                    class BaseClass {}
                    class FooClass extends BaseClass {}
                    class BarClass extends FooClass {}
                    PHP,
            ],
            'multiInheritorIsAllowed' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-inheritors FooClass|arClass
                     */
                    class BaseClass {}
                    class FooClass extends BaseClass {}
                    class BarClass extends FooClass {}
                    PHP,
            ],
            'skippedInheritorIsAllowed' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-inheritors FooClass|BarClass
                     */
                    class BaseClass {}
                    class FooClass extends BaseClass {}
                    class BarClass extends FooClass {}
                    PHP,
            ],
            'CompositeInheritorIsAllowed' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-inheritors BarClass&FooInterface
                     */
                    class BaseClass {}
                    interface FooInterface {}
                    class BarClass extends BaseClass implements FooInterface {}
                    PHP,
            ],
            'InterfaceInheritorIsAllowed' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-inheritors FooClass|BarClass
                     */
                    interface BaseInterface {}
                    class FooClass implements BaseInterface {}
                    class BarClass implements BaseInterface {}
                    PHP,
            ],
            'MultiInterfaceInheritorIsAllowed' => [
                    'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-inheritors FooClass|BarClass
                     */
                    interface InterfaceA {}
                    /**
                     * @psalm-inheritors FooClass|BarClass
                     */
                    interface InterfaceB {}
                    class FooClass implements InterfaceA, InterfaceB {}
                    PHP,
                ],
            'InterfaceOfInterfaceInheritorIsAllowed' => [
                        'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-inheritors InterfaceB
                     */
                    interface InterfaceA {}
                    interface InterfaceB extends InterfaceA {}
                    PHP,
            ],
            'classAliasParentDeclaredLater' => [
                'code' => '<?php
                    class Original {
                        public const VERSION = 1;

                        /** @var string */
                        public $message = "";
                    }

                    final class Child extends Legacy {}

                    class_alias(Original::class, "Legacy");',
            ],
            'classAliasParentDeclaredLaterIsParent' => [
                'code' => '<?php
                    class Original {}

                    final class Child extends Legacy {}

                    class_alias(Original::class, "Legacy");

                    function action(Original $_o): void {}

                    action(new Child());',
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
            'classImplementingAnotherMissingInterfaceAfterAReturnOfTheFile' => [
                'code' => '<?php
                    if (!interface_exists(\\Missing\\RunnerInterface::class)) {
                        return;
                    }

                    final class Runner implements \\Other\\RunnerInterface {}',
                'error_message' => 'UndefinedClass',
            ],
            'classAfterAReturnOfAnotherNamespaceOfTheFileIsStillAnalysed' => [
                'code' => '<?php
                    namespace First {
                        if (!class_exists(\\Missing\\Dep::class)) {
                            return;
                        }
                    }

                    namespace Second {
                        final class InSecond implements \\Countable {
                            public function count(): int {
                                return "not an int";
                            }
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'classImplementingAMissingInterfaceAfterAReturnOfAFunction' => [
                'code' => '<?php
                    function f(): void {
                        if (!interface_exists(\\Missing\\RunnerInterface::class)) {
                            return;
                        }
                    }

                    final class Runner implements \\Missing\\RunnerInterface {}',
                'error_message' => 'UndefinedClass',
            ],
            'classImplementingAMissingInterfaceAfterAReturnOfTheFileInsideACondition' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        if (!interface_exists(\\Missing\\RunnerInterface::class)) {
                            return;
                        }
                    }

                    final class Runner implements \\Missing\\RunnerInterface {}',
                'error_message' => 'UndefinedClass',
            ],
            'classAfterAReturnGuardOfAnInterfaceDeclaredEarlierInTheFileIsDeclared' => [
                'code' => '<?php
                    namespace App;

                    interface Known {}

                    if (!interface_exists(Known::class)) {
                        return;
                    }

                    final class Runner implements Known {
                        public function f(): string {
                            return 1;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:36'
                    . ' - The inferred type \'1\' does not match the declared return type \'string\' for App\Runner::f',
            ],
            'parentConstructorOfAClassDeclaredInAnIfInANamespaceDoesNotSetThePropertyOfTheChild' => [
                'code' => '<?php
                    namespace Foo;

                    if (function_exists("foo_x")) {
                        abstract class P {
                            protected int $x;

                            public function __construct() {
                                $this->x = 1;
                            }
                        }
                    }

                    final class C extends P {
                        protected int $other;

                        public function __construct() {
                            parent::__construct();
                        }
                    }',
                'error_message' => 'Property Foo\\C::$other is not defined in constructor',
            ],
            'classUnderAGuardOfAClassDeclaredEarlierInTheFileIsAnalysed' => [ // #15198
                'code' => '<?php
                    namespace App;

                    final class Known {}

                    if (class_exists(Known::class)) {
                        final class C {
                            public function f(): string {
                                return 1;
                            }
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:40'
                    . ' - The inferred type \'1\' does not match the declared return type \'string\' for App\C::f',
            ],
            'functionUnderAGuardOfAnInterfaceDeclaredEarlierInTheFileIsAnalysed' => [ // #15198
                'code' => '<?php
                    namespace App;

                    interface Known {}

                    if (interface_exists(Known::class)) {
                        function guarded(): string {
                            return 1;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:36'
                    . ' - The inferred type \'1\' does not match the declared return type \'string\' for'
                    . ' App\guarded',
            ],
            'classUnderAGuardOfAnEnumDeclaredEarlierInTheFileIsAnalysed' => [ // #15198
                'code' => '<?php
                    namespace App;

                    enum Known {
                        case A;
                    }

                    if (class_exists(Known::class)) {
                        final class C {
                            public function f(): string {
                                return 1;
                            }
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:40'
                    . ' - The inferred type \'1\' does not match the declared return type \'string\' for App\C::f',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classExistsProvedOnlyInAnElseThatFallsThroughIsNotKeptAfterTheIf' => [
                'code' => '<?php
                    function f(bool $f): void {
                        if ($f) {
                            echo 1;
                        } else {
                            if (!class_exists(Missing\\D::class)) {
                                return;
                            }
                        }

                        Missing\\D::run();
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'paramNamedAsInNoneOfTwoConflictingAncestors' => [
                'code' => '<?php
                    class A {
                        public function foo(string $a): void {}
                    }

                    interface B {
                        public function foo(string $b): void;
                    }

                    final class M extends A implements B {
                        public function foo(string $c): void {}
                    }',
                'error_message' => 'ParamNameMismatch',
            ],
            'paramNamedAsInAnAncestorWithoutNamedArgumentsStillMismatchesTheOther' => [
                'code' => '<?php
                    class X {
                        /** @no-named-arguments */
                        public function foo(string $a): void {}
                    }

                    interface B {
                        public function foo(string $b): void;
                    }

                    final class KeepsX extends X implements B {
                        public function foo(string $a): void {}
                    }',
                'error_message' => 'expecting $b as defined by B::foo',
            ],
            'classExistsDoesNotCoverTheCodeAfterTheIf' => [
                'code' => '<?php
                    function foo(): void {
                        if (class_exists(Missing\Thing::class)) {
                            Missing\Thing::run();
                        }

                        Missing\Thing::run();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25',
            ],
            'classExistsAndAFlagDoesNotCoverTheCodeAfterTheIf' => [
                'code' => '<?php
                    function foo(bool $flag): void {
                        if (class_exists(Missing\Thing::class) && $flag) {
                            Missing\Thing::run();
                        }

                        Missing\Thing::run();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25',
            ],
            'negatedClassExistsAndAFlagWithReturnDoesNotCoverTheCodeAfter' => [
                'code' => '<?php
                    function foo(bool $flag): void {
                        if (!class_exists(Missing\Thing::class) && $flag) {
                            return;
                        }

                        Missing\Thing::run();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25',
            ],
            'classExistsComparedToTrueDoesNotCoverTheCodeAfterTheIf' => [
                'code' => '<?php
                    function foo(bool $flag): void {
                        if (class_exists(Missing\Thing::class) === true) {
                            Missing\Thing::run();
                        }

                        Missing\Thing::run();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25',
            ],
            'interfaceExistsDoesNotCoverTheCodeAfterTheIf' => [
                'code' => '<?php
                    function foo(bool $flag): void {
                        if (interface_exists(Missing\Thing::class)) {
                            Missing\Thing::run();
                        }

                        Missing\Thing::run();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25',
            ],
            'enumExistsDoesNotCoverTheCodeAfterTheIf' => [
                'code' => '<?php
                    function foo(bool $flag): void {
                        if (enum_exists(Missing\Thing::class)) {
                            Missing\Thing::run();
                        }

                        Missing\Thing::run();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classExistsDoesNotCoverTheCodeAfterAnIfWhoseElseDoesNotLeave' => [
                'code' => '<?php
                    function foo(bool $flag): void {
                        if (class_exists(Missing\Thing::class)) {
                            echo 1;
                        } elseif ($flag) {
                            return;
                        } else {
                            echo 2;
                        }

                        Missing\Thing::run();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:25',
            ],
            'classExistsInOnlyOneOfTheBlocksThatFallThroughDoesNotCoverTheCodeAfterTheIf' => [
                'code' => '<?php
                    function foo(bool $flag): void {
                        if (class_exists(Missing\Thing::class)) {
                            echo 1;
                        } elseif ($flag) {
                            echo 2;
                        } else {
                            return;
                        }

                        Missing\Thing::run();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:25',
            ],
            'classExistsDoesNotCoverItsElse' => [
                'code' => '<?php
                    function foo(bool $flag): void {
                        if (class_exists(Missing\Thing::class)) {
                            echo 1;
                        } elseif ($flag) {
                            echo 2;
                        } else {
                            Missing\Thing::run();
                        }
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
            ],
            'classExistsDoesNotCoverThePlainElse' => [
                'code' => '<?php
                    function foo(): void {
                        if (class_exists(Missing\Thing::class)) {
                            echo 1;
                        } else {
                            Missing\Thing::run();
                        }
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29',
            ],
            'classExistsOfAnElseIfDoesNotCoverTheBlocksAfterIt' => [
                'code' => '<?php
                    function twoElseIfs(bool $f, bool $g): void {
                        if ($f) {
                            return;
                        } elseif (class_exists(Missing\A::class)) {
                            echo 1;
                        } elseif ($g) {
                            echo 2;
                        } else {
                            return;
                        }

                        Missing\A::run();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25',
            ],
            'classExistsOfAnElseIfDoesNotCoverItsElse' => [
                'code' => '<?php
                    function elseIfThenElse(bool $f): void {
                        if ($f) {
                            echo 1;
                        } elseif (class_exists(Missing\G::class)) {
                            echo 2;
                        } else {
                            Missing\G::run();
                        }
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
            ],
            'classExistsDoesNotCoverTheCodeAfterTheIfInAMethod' => [
                'code' => '<?php
                    final class C {
                        public function __construct() {
                            if (class_exists(Missing\Thing::class)) {
                                Missing\Thing::run();
                            }

                            echo Missing\Thing::class;
                            Missing\Thing::run();
                        }
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8',
            ],
            'classStringNewChecksTheConstructorArguments' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        final public function __construct(public int $val) {}
                    }

                    /**
                     * @param class-string<A> $class
                     */
                    function f(string $class): A {
                        return new $class();
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classStringNewOfAClassWithoutConsistentConstructorOnlyReportsTheUnsafeInstantiation' => [
                'code' => '<?php
                    class A {
                        public function __construct(public int $val) {}
                    }

                    /**
                     * @param class-string<A> $class
                     */
                    function f(string $class): A {
                        return new $class("x");
                    }',
                'error_message' => 'UnsafeInstantiation',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'newOfTheClassOfAFinalObjectChecksTheConstructorArguments' => [
                'code' => '<?php
                    abstract class Base {
                        public function __construct(public string $val) {}
                    }
                    final class A extends Base {}

                    function f(A $a): A {
                        return new ($a::class)();
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classStringOfAFinalClassNewChecksTheConstructorArguments' => [
                'code' => '<?php
                    abstract class Base {
                        public function __construct(public string $val) {}
                    }
                    final class A extends Base {}

                    /**
                     * @param class-string<A> $class
                     */
                    function f(string $class): A {
                        return new $class(5);
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classStringNewWithTooManyArguments' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        final public function __construct(public int $val) {}
                    }

                    /**
                     * @param class-string<A> $class
                     */
                    function f(string $class): A {
                        return new $class(1, 2);
                    }',
                'error_message' => 'TooManyArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classStringNewWithWrongArgumentType' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        final public function __construct(public int $val) {}
                    }

                    /**
                     * @param class-string<A> $class
                     */
                    function f(string $class): A {
                        return new $class("x");
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'instanceofIterableIsReportedOnlyAsAReservedWord' => [
                'code' => '<?php
                    function f(ArrayObject $o): void {
                        if ($o instanceof iterable) {
                            echo "never";
                        }
                    }',
                'error_message' => 'ReservedWord',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'instanceofIterableInANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    /** @param mixed $a */
                    function f($a): bool {
                        return $a instanceof Iterable;
                    }',
                'error_message' => 'ReservedWord - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:46 - iterable is a reserved word',
            ],
            'instanceofIterable' => [
                'code' => '<?php
                    /** @param mixed $a */
                    function f($a): bool {
                        return $a instanceof iterable;
                    }',
                'error_message' => 'ReservedWord - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:46 - iterable is a reserved word',
            ],
            'classOfANegatedClassExistsInAnElseifIsUndefinedInItsBody' => [
                'code' => '<?php
                    function f(bool $c): void {
                        if ($c) {
                            echo 1;
                        } elseif (!class_exists(Optional::class)) {
                            new Optional();
                        }
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33 - Class, interface or enum named Optional does not exist',
            ],
            'classOfANegatedClassExistsIsUndefinedAfterAnUnrelatedNestedIf' => [
                'code' => '<?php
                    function f(bool $flag): void {
                        if (!class_exists("DynamicClass")) {
                            if ($flag) {
                                echo "unrelated";
                            }

                            new DynamicClass();
                        }
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'classOfANegatedClassExistsIsUndefinedInTheIfOfATernary' => [
                'code' => '<?php
                    function f(): ?object {
                        return !class_exists("DynamicClass") ? new DynamicClass() : null;
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'aliasOfAMissingClassIsUndefined' => [
                'code' => '<?php
                    class_alias("MissingSource", "Alias", false);
                    Alias::run();',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Class, interface or enum named Alias does not exist',
            ],
            'aliasOfAMissingClassInANegatedClassExistsBlockIsUndefined' => [
                'code' => '<?php
                    if (!class_exists("Polyfill")) {
                        class_alias("MissingSource", "Polyfill");
                        Polyfill::run();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25',
            ],
            'staticCallOnTheClassOfANegatedClassExistsAfterOtherStatements' => [
                'code' => '<?php
                    if (!class_exists("Polyfill")) {
                        $loaded = false;
                        Polyfill::run();
                    }',
                'error_message' => 'UndefinedClass',
                'error_levels' => ['UnusedVariable'],
            ],
            'staticCallOnTheClassOfANegatedClassExists' => [
                'code' => '<?php
                    if (!class_exists(Really::class)) {
                        Really::something();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
            ],
            'staticCallOnTheInterfaceOfANegatedInterfaceExists' => [
                'code' => '<?php
                    if (!interface_exists("Really")) {
                        Really::something();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25',
            ],
            'methodOfAClassDeclaredConditionallyInANamespaceIsAnalyzed' => [
                'code' => '<?php
                    namespace Foo;

                    if (!class_exists(C::class)) {
                        final class C {
                            public function m(): string {
                                return 1;
                            }
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:40',
            ],
            'methodOfAnInterfaceDeclaredConditionallyInANamespaceIsAnalyzed' => [
                'code' => '<?php
                    namespace Foo;

                    if (!interface_exists(I::class)) {
                        interface I {
                            /** @return Missing */
                            public function m(): string;
                        }
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:41',
            ],
            'methodOfAnEnumDeclaredConditionallyInANamespaceIsAnalyzed' => [
                'code' => '<?php
                    namespace Foo;

                    if (!enum_exists(E::class)) {
                        enum E: string {
                            case A = "a";

                            public function m(): string {
                                return 1;
                            }
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:40',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodOfAClassDeclaredInAFunctionOfANamespaceIsAnalyzed' => [
                'code' => '<?php
                    namespace Foo;

                    function f(): void {
                        final class C {
                            public function m(): string {
                                return 1;
                            }
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:40',
            ],
            'methodOfAClassDeclaredConditionallyInABracedNamespaceIsAnalyzed' => [
                'code' => '<?php
                    namespace Foo {
                        if (!class_exists(C::class)) {
                            final class C {
                                public function m(): string {
                                    return 1;
                                }
                            }
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:44',
            ],
            'methodOfTheElseClassOfAFalseInterfaceExistsInANamespaceIsAnalyzed' => [
                'code' => '<?php
                    namespace Foo;

                    if (interface_exists(\Missing\RunnerInterface::class)) {
                        final class Runner implements \Missing\RunnerInterface {}
                    } else {
                        final class Runner {
                            public function run(): string {
                                return 1;
                            }
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:40',
            ],
            'traitOfTheElseOfAFalseInterfaceExistsIsTheOneAClassUses' => [
                'code' => '<?php
                    namespace Foo;

                    if (interface_exists(\Missing\I::class)) {
                        trait T {
                            public function f(): int {
                                return \Missing\Util::x();
                            }
                        }
                    } else {
                        trait T {
                            public function f(): int {
                                return "s";
                            }
                        }
                    }

                    final class U {
                        use T;
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:50',
            ],
            'newStaticOfAClassImplementingAnInterfaceWithoutAConstructor' => [
                'code' => '<?php
                    interface Marker {}

                    class Item implements Marker {
                        public function __construct() {}

                        public static function create(): static {
                            return new static();
                        }
                    }',
                'error_message' => 'UnsafeInstantiation - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:36',
            ],
            'newStaticWithAnArgumentTheConstructorOfTheInterfaceDoesNotDeclare' => [
                'code' => '<?php
                    interface Buildable {
                        public function __construct();
                    }

                    abstract class Base implements Buildable {
                        public function __construct(int $x = 0) {}

                        public static function build(): static {
                            return new static(5);
                        }
                    }',
                'error_message' => 'UnsafeInstantiation - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'newStaticWithAnArgumentOfATypeTheConstructorOfTheInterfaceDoesNotAccept' => [
                'code' => '<?php
                    interface Buildable {
                        public function __construct(int $x);
                    }

                    abstract class Base implements Buildable {
                        public function __construct(int|string $x) {}

                        public static function build(): static {
                            return new static("a");
                        }
                    }',
                'error_message' => 'UnsafeInstantiation - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'newStaticWithFewerArgumentsThanTheConstructorOfTheInterfaceRequires' => [
                'code' => '<?php
                    interface Buildable {
                        public function __construct(int $x, int $y);
                    }

                    abstract class Base implements Buildable {
                        public function __construct(int $x, int $y = 0) {}

                        public static function build(): static {
                            return new static(5);
                        }
                    }',
                'error_message' => 'UnsafeInstantiation - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'newStaticWithANamedArgumentOfTheConstructorOfTheInterface' => [
                'code' => '<?php
                    interface Buildable {
                        public function __construct(int $x);
                    }

                    abstract class Base implements Buildable {
                        public function __construct(int $x) {}

                        public static function build(): static {
                            return new static(x: 5);
                        }
                    }',
                'error_message' => 'UnsafeInstantiation - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'newOfAClassStringWithAnArgumentTheConstructorOfTheInterfaceDoesNotDeclare' => [
                'code' => '<?php
                    interface Buildable {
                        public function __construct();
                    }

                    abstract class Base implements Buildable {
                        public function __construct(int $x = 0) {}
                    }

                    /** @param class-string<Base> $class */
                    function instantiate(string $class): Base {
                        return new $class(5);
                    }',
                'error_message' => 'UnsafeInstantiation - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'newOfTheGetClassOfAnObjectIsUnsafe' => [
                'code' => '<?php
                    class A {
                        public function __construct(int $i) {}
                    }

                    function f(A $a): A {
                        return new (get_class($a))(1);
                    }',
                'error_message' => 'UnsafeInstantiation - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'newOfAnObjectThatMayBeOfAChildClassIsUnsafe' => [
                'code' => '<?php
                    class A {
                        public function __construct(public int $i) {}
                    }

                    function f(A $given, bool $use_given): A {
                        $a = new A(1);
                        if ($use_given) {
                            $a = $given;
                        }
                        return new $a(2);
                    }',
                'error_message' => 'UnsafeInstantiation',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'privateConstantThroughStaticInAClassThatCanBeExtendedIsUnsafe' => [
                'code' => '<?php
                    class A {
                        private const X = 1;

                        public function f(): int {
                            return static::X;
                        }
                    }',
                'error_message' => 'Private constant A::X is used through static',
            ],
            'privatePropertyReadThroughStaticInAClassThatCanBeExtendedIsUnsafe' => [
                'code' => '<?php
                    class A {
                        private static int $count = 0;

                        public function f(): int {
                            return self::$count + static::$count;
                        }
                    }',
                'error_message' => 'Private property A::$count is used through static',
            ],
            'privatePropertyWrittenThroughStaticInAClassThatCanBeExtendedIsUnsafe' => [
                'code' => '<?php
                    class A {
                        private static int $count = 0;

                        public function f(): void {
                            static::$count = 1;
                        }
                    }',
                'error_message' => 'Private property A::$count is used through static',
            ],
            'privateMethodCalledThroughStaticInAClassThatCanBeExtendedIsUnsafe' => [
                'code' => '<?php
                    class A {
                        public function f(): int {
                            return static::make();
                        }

                        private static function make(): int {
                            return 1;
                        }
                    }',
                'error_message' => 'Private method A::make() is used through static',
            ],
            'privateInstanceMethodCalledThroughStaticInAClassThatCanBeExtendedIsUnsafe' => [
                'code' => '<?php
                    class A {
                        public function f(): int {
                            return static::make();
                        }

                        private function make(): int {
                            return 1;
                        }
                    }',
                'error_message' => 'Private method A::make() is used through static',
            ],
            'closureOfAPrivateMethodThroughStaticInAClassThatCanBeExtendedIsUnsafe' => [
                'code' => '<?php
                    class A {
                        public function f(): Closure {
                            return static::make(...);
                        }

                        private static function make(): int {
                            return 1;
                        }
                    }',
                'error_message' => 'Private method A::make() is used through static',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'privateMethodOfATraitThroughStaticInAClassThatCanBeExtendedIsUnsafe' => [
                'code' => '<?php
                    trait MakesOne {
                        private static function one(): int {
                            return 1;
                        }

                        public function f(): int {
                            return static::one();
                        }
                    }

                    class UsesMakesOne {
                        use MakesOne;
                    }',
                'error_message' => 'Private method UsesMakesOne::one() is used through static',
            ],
            'newParentInAClosureChecksTheConstructorArguments' => [
                'code' => '<?php
                    class A {
                        public function __construct(int $i) {}
                    }
                    class B extends A {
                        public function f(): void {
                            $new = fn(): A => new parent("a");
                            $new();
                        }
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'consistentConstructorClassUsingATraitConstructorDoesNotTakeTheOneOfTheParent' => [
                'code' => '<?php
                    trait HasName {
                        public function __construct(public string $name, public int $age) {}
                    }

                    class Base {
                        public function __construct(bool $flag) {}
                    }

                    /**
                     * @psalm-consistent-constructor
                     */
                    class Child extends Base {
                        use HasName;
                    }

                    $child = new Child(true);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'consistentConstructorClassWithoutAParentConstructorTakesNoArguments' => [
                'code' => '<?php
                    class Base {}

                    /**
                     * @psalm-consistent-constructor
                     */
                    class Child extends Base {
                        public static function create(): static {
                            return new static("hello");
                        }
                    }',
                'error_message' => 'TooManyArguments',
            ],
            'undefinedClassParamWithTemplateDocblock' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $a
                     */
                    function foo(UndefinedClass $a): void {
                        echo 1;
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'undefinedClassParamWithMixedDocblock' => [
                'code' => '<?php
                    /**
                     * @param mixed $a
                     */
                    function foo(UndefinedClass $a): void {
                        echo 1;
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'undefinedClassPropertyWithMixedDocblock' => [
                'code' => '<?php
                    final class A {
                        /** @var mixed */
                        public UndefinedClass $a;
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'undefinedClassPropertyWithTemplateDocblock' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class A {
                        /** @var T */
                        public UndefinedClass $a;
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'elseOfAKnownTrueAndIsNotDeclared' => [
                'code' => '<?php
                    if (function_exists("strlen") && function_exists("strpos")) {
                        class First {}
                    } else {
                        class Second {}
                    }

                    new Second();',
                'error_message' => 'UndefinedClass',
            ],
            'elseOfAKnownTrueLogicalAndIsNotDeclared' => [
                'code' => '<?php
                    if (function_exists("strlen") and function_exists("strpos")) {
                        class First {}
                    } else {
                        class Second {}
                    }

                    new Second();',
                'error_message' => 'UndefinedClass',
            ],
            'elseOfAKnownTrueOrIsNotDeclared' => [
                'code' => '<?php
                    if (function_exists("strlen") || rand(0, 1)) {
                        class First {}
                    } else {
                        class Second {}
                    }

                    new Second();',
                'error_message' => 'UndefinedClass',
            ],
            'elseOfAKnownTrueLogicalOrIsNotDeclared' => [
                'code' => '<?php
                    if (rand(0, 1) or function_exists("strlen")) {
                        class First {}
                    } else {
                        class Second {}
                    }

                    new Second();',
                'error_message' => 'UndefinedClass',
            ],
            'ifOfAKnownFalseAndIsNotDeclared' => [
                'code' => '<?php
                    if (!function_exists("strlen") && rand(0, 1)) {
                        class First {}
                    } else {
                        class Second {}
                    }

                    new First();',
                'error_message' => 'UndefinedClass',
            ],
            'ifOfAKnownFalseLogicalAndIsNotDeclared' => [
                'code' => '<?php
                    if (rand(0, 1) and !function_exists("strlen")) {
                        class First {}
                    } else {
                        class Second {}
                    }

                    new First();',
                'error_message' => 'UndefinedClass',
            ],
            'ifOfAKnownFalseOrIsNotDeclared' => [
                'code' => '<?php
                    if (!function_exists("strlen") || !function_exists("strpos")) {
                        class First {}
                    } else {
                        class Second {}
                    }

                    new First();',
                'error_message' => 'UndefinedClass',
            ],
            'ifOfAKnownFalseLogicalOrIsNotDeclared' => [
                'code' => '<?php
                    if (!function_exists("strlen") or !function_exists("strpos")) {
                        class First {}
                    } else {
                        class Second {}
                    }

                    new First();',
                'error_message' => 'UndefinedClass',
            ],
            'undefinedClass' => [
                'code' => '<?php
                    (new Foo());',
                'error_message' => 'UndefinedClass',
            ],
            'wrongCaseClass' => [
                'code' => '<?php
                    class Foo {}
                    (new foo());',
                'error_message' => 'InvalidClass',
            ],
            'wrongCaseClassWithCall' => [
                'code' => '<?php
                    class A {}
                    needsA(new A);
                    function needsA(a $x): void {}',
                'error_message' => 'InvalidClass',
            ],
            'invalidThisFetch' => [
                'code' => '<?php
                    echo $this;',
                'error_message' => 'InvalidScope',
            ],
            'invalidThisArgument' => [
                'code' => '<?php
                    $this = "hello";',
                'error_message' => 'InvalidScope',
            ],
            'undefinedConstant' => [
                'code' => '<?php
                    echo HELLO;',
                'error_message' => 'UndefinedConstant',
            ],
            'undefinedClassConstant' => [
                'code' => '<?php
                    class A {}
                    echo A::HELLO;',
                'error_message' => 'UndefinedConstant',
            ],
            'consistentNamesConstructor' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A
                    {
                        public function __construct(
                            string $name,
                            string $email,
                        ) {}
                    }

                    class B extends A
                    {
                        public function __construct(
                            string $names,
                            string $email,
                        ) {}
                    }
                    ',
                'error_message' => 'ParamNameMismatch',
            ],
            'overridePublicAccessLevelToPrivate' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(): void {}
                    }

                    class B extends A {
                        private function fooFoo(): void {}
                    }',
                'error_message' => 'OverriddenMethodAccess',
            ],
            'overridePublicAccessLevelToProtected' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(): void {}
                    }

                    class B extends A {
                        protected function fooFoo(): void {}
                    }',
                'error_message' => 'OverriddenMethodAccess',
            ],
            'overrideProtectedAccessLevelToPrivate' => [
                'code' => '<?php
                    class A {
                        protected function fooFoo(): void {}
                    }

                    class B extends A {
                        private function fooFoo(): void {}
                    }',
                'error_message' => 'OverriddenMethodAccess',
            ],
            'overridePublicPropertyAccessLevelToPrivate' => [
                'code' => '<?php
                    class A {
                        /** @var string|null */
                        public $foo;
                    }

                    class B extends A {
                        /** @var string|null */
                        private $foo;
                    }',
                'error_message' => 'OverriddenPropertyAccess - src'  . DIRECTORY_SEPARATOR . 'somefile.php:9:33 - Property B::$foo has different access level than A::$foo',
            ],
            'overridePublicPropertyAccessLevelToProtected' => [
                'code' => '<?php
                    class A {
                        /** @var string|null */
                        public $foo;
                    }

                    class B extends A {
                        /** @var string|null */
                        protected $foo;
                    }',
                'error_message' => 'OverriddenPropertyAccess',
            ],
            'overrideProtectedPropertyAccessLevelToPrivate' => [
                'code' => '<?php
                    class A {
                        /** @var string|null */
                        protected $foo;
                    }

                    class B extends A {
                        /** @var string|null */
                        private $foo;
                    }',
                'error_message' => 'OverriddenPropertyAccess',
            ],
            'classRedefinition' => [
                'code' => '<?php
                    class Foo {}
                    class Foo {}',
                'error_message' => 'DuplicateClass',
            ],
            'classRedefinitionInNamespace' => [
                'code' => '<?php
                    namespace Aye {
                        class Foo {}
                        class Foo {}
                    }',
                'error_message' => 'DuplicateClass',
            ],
            'classRedefinitionInSeparateNamespace' => [
                'code' => '<?php
                    namespace Aye {
                        class Foo {}
                    }
                    namespace Aye {
                        class Foo {}
                    }',
                'error_message' => 'DuplicateClass',
            ],
            'classRedefinitionUnderVersionCompareAtPatchBoundary' => [
                'code' => '<?php
                    if (version_compare(PHP_VERSION, "8.3.5", ">=")) {
                        final class A {
                            public function value(): int { return 1; }
                        }
                    } else {
                        final class A {}
                    }

                    echo (new A())->value();',
                'error_message' => 'DuplicateClass',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'classRedefinitionUnderFunctionImportedAsVersionCompare' => [
                'code' => '<?php
                    namespace Vendor {
                        function custom(string $left, string $right): int { return strcmp($right, $left); }
                    }

                    namespace {
                        use function Vendor\custom as version_compare;

                        if (version_compare(PHP_VERSION, "8.0") >= 0) {
                            final class A {}
                        } else {
                            final class A {}
                        }
                    }',
                'error_message' => 'DuplicateClass',
            ],
            'classRedefinitionUnderFunctionImportedAsPhpversion' => [
                'code' => '<?php
                    namespace Vendor {
                        function custom(): string { return "7.4"; }
                    }

                    namespace {
                        use function Vendor\custom as phpversion;

                        if (version_compare(phpversion(), "8.0") >= 0) {
                            final class A {}
                        } else {
                            final class A {}
                        }
                    }',
                'error_message' => 'DuplicateClass',
            ],
            'classRedefinitionUnderConstantImportedAsPhpVersion' => [
                'code' => '<?php
                    namespace Vendor {
                        const CUSTOM = "7.4";
                    }

                    namespace {
                        use const Vendor\CUSTOM as PHP_VERSION;

                        if (version_compare(PHP_VERSION, "8.0") >= 0) {
                            final class A {}
                        } else {
                            final class A {}
                        }
                    }',
                'error_message' => 'DuplicateClass',
            ],
            'abstractClassInstantiation' => [
                'code' => '<?php
                    abstract class A {}
                    new A();',
                'error_message' => 'AbstractInstantiation',
            ],
            'staticMethodUsingNewStaticCalledOnTheAbstractClass' => [
                'code' => '<?php
                    abstract class Foo {
                        final public function __construct() {}

                        public static function create(): static {
                            return new static();
                        }
                    }

                    Foo::create();',
                'error_message' => 'AbstractInstantiation - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:21 - Unable to instantiate an abstract class Foo: Foo::create() uses new static',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodPassingNewStaticToACallAfterOtherStatementsCalledOnTheAbstractClass' => [
                'code' => '<?php
                    abstract class Foo {
                        final public function __construct() {}

                        public static function name(): string {
                            $prefix = "a";
                            echo $prefix;

                            return get_class(new static());
                        }
                    }

                    Foo::name();',
                'error_message' => 'AbstractInstantiation - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21 - Unable to instantiate an abstract class Foo: Foo::name() uses new static',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodUsingNewStaticCalledOnAnAbstractSubclass' => [
                'code' => '<?php
                    abstract class Foo {
                        final public function __construct() {}

                        public static function create(): static {
                            return new static();
                        }
                    }

                    abstract class Bar extends Foo {}

                    Bar::create();',
                'error_message' => 'AbstractInstantiation - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:21 - Unable to instantiate an abstract class Bar: Bar::create() uses new static',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodUsingNewStaticCalledOnTheAbstractClassFromASubclass' => [
                'code' => '<?php
                    abstract class Foo {
                        final public function __construct() {}

                        public static function create(): static {
                            return new static();
                        }
                    }

                    final class Sub extends Foo {
                        public static function make(): Foo {
                            return Foo::create();
                        }
                    }',
                'error_message' => 'AbstractInstantiation - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:36 - Unable to instantiate an abstract class Foo',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'abstractClassMethod' => [
                'code' => '<?php
                    abstract class A {
                        abstract public function foo() : void;
                    }

                    class B extends A { }',
                'error_message' => 'UnimplementedAbstractMethod',
            ],
            'abstractReflectedClassMethod' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     * @extends FilterIterator<TKey, TValue, Iterator<TKey, TValue>>
                     */
                    class DedupeIterator extends FilterIterator {
                        /**
                         * @param Iterator<TKey, TValue> $i
                         */
                        public function __construct(Iterator $i) {
                            parent::__construct($i);
                        }
                    }',
                'error_message' => 'UnimplementedAbstractMethod',
            ],
            'missingParent' => [
                'code' => '<?php
                    class A extends B { }',
                'error_message' => 'UndefinedClass',
            ],
            'lessSpecificReturnStatement' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    function foo(A $a): B {
                        return $a;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'circularReference' => [
                'code' => '<?php
                    class A extends A {}',
                'error_message' => 'CircularReference',
            ],
            'preventAbstractInstantiationDefiniteClass' => [
                'code' => '<?php
                    abstract class A {}

                    function foo(string $a_class) : void {
                        if ($a_class === A::class) {
                            new $a_class();
                        }
                    }',
                'error_message' => 'AbstractInstantiation',
            ],
            'preventExtendingInterface' => [
                'code' => '<?php
                    interface Foo {}

                    class Bar extends Foo {}',
                'error_message' => 'UndefinedClass',
            ],
            'preventImplementingClass' => [
                'code' => '<?php
                    class Foo {}

                    class Bar implements Foo {}',
                'error_message' => 'UndefinedInterface',
            ],
            'classAliasAlreadyDefinedClass' => [
                'code' => '<?php
                    class A {}

                    class B {}

                    if (false) {
                        class_alias(A::class, B::class);
                    }

                    function foo(A $a, B $b) : void {
                        if ($a === $b) {}
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'aliasDeprecatedByTheDeclarationThatNeverRunsNew' => [
                'code' => '<?php
                    namespace Lib;
                    if (false) {
                        /** @deprecated */ class OldName {}
                    }
                    class NewName { public const C = 1; }
                    class_alias("Lib\NewName", "Lib\OldName");
                    new OldName();',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:21 - Class Lib\OldName is marked as deprecated',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'aliasDeprecatedByTheDeclarationThatNeverRunsClassConstant' => [
                'code' => '<?php
                    namespace Lib;
                    if (false) {
                        /** @deprecated */ class OldName {}
                    }
                    class NewName { public const C = 1; }
                    class_alias("Lib\NewName", "Lib\OldName");
                    echo OldName::C;',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:26 - Class Lib\OldName is marked as deprecated',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'aliasDeprecatedByTheDeclarationThatNeverRunsClassName' => [
                'code' => '<?php
                    namespace Lib;
                    if (false) {
                        /** @deprecated */ class OldName {}
                    }
                    class NewName {
                        public static int $s = 1;
                        public static function make(): int { return 1; }
                    }
                    class_alias("Lib\NewName", "Lib\OldName");
                    echo OldName::class;',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:26 - Class Lib\OldName is marked as deprecated',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'aliasDeprecatedByTheDeclarationThatNeverRunsStaticCall' => [
                'code' => '<?php
                    namespace Lib;
                    if (false) {
                        /** @deprecated */ class OldName {}
                    }
                    class NewName {
                        public static int $s = 1;
                        public static function make(): int { return 1; }
                    }
                    class_alias("Lib\NewName", "Lib\OldName");
                    function make(): int { return OldName::make(); }',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:51 - Class Lib\OldName is marked as deprecated',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'aliasDeprecatedByTheDeclarationThatNeverRunsStaticProperty' => [
                'code' => '<?php
                    namespace Lib;
                    if (false) {
                        /** @deprecated */ class OldName {}
                    }
                    class NewName {
                        public static int $s = 1;
                        public static function make(): int { return 1; }
                    }
                    class_alias("Lib\NewName", "Lib\OldName");
                    function s(): int { return OldName::$s; }',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:48 - Class Lib\OldName is marked as deprecated',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'aliasDeprecatedByTheDeclarationThatNeverRunsParamType' => [
                'code' => '<?php
                    namespace Lib;
                    if (false) {
                        /** @deprecated */ class OldName {}
                    }
                    class NewName { public const C = 1; }
                    class_alias("Lib\NewName", "Lib\OldName");
                    function f(OldName $_o): void {}',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32 - Class Lib\OldName is marked as deprecated',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'aliasDeprecatedByTheDeclarationThatNeverRunsFullyQualifiedParamType' => [
                'code' => '<?php
                    namespace Lib;
                    if (false) {
                        /** @deprecated */ class OldName {}
                    }
                    class NewName { public const C = 1; }
                    class_alias("Lib\NewName", "Lib\OldName");
                    function f(\Lib\OldName $_o): void {}',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32 - Class Lib\OldName is marked as deprecated',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'aliasDeprecatedByTheDeclarationThatNeverRunsParent' => [
                'code' => '<?php
                    namespace Lib;
                    if (false) {
                        /** @deprecated */ class OldName {}
                    }
                    class NewName { public const C = 1; }
                    class_alias("Lib\NewName", "Lib\OldName");
                    class Child extends OldName {}',
                'error_message' => 'DeprecatedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:41 - Class Lib\OldName is marked as deprecated',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'aliasDeprecatedByTheDeclarationThatNeverRunsGenericDocblockType' => [
                'code' => '<?php
                    namespace Lib;
                    if (false) {
                        /**
                         * @deprecated
                         * @template T
                         */
                        interface OldI {}
                    }
                    /** @template T */
                    interface NewI {}
                    class_alias("Lib\NewI", "Lib\OldI");
                    /** @param OldI<int> $_i */
                    function f($_i): void {}',
                'error_message' => 'DeprecatedInterface - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32 - Interface Lib\OldI is marked as deprecated',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'childOfAnAliasOfAFinalClass' => [
                'code' => '<?php
                    if (false) {
                        class OldName {}
                    }
                    final class NewName {}
                    class_alias(NewName::class, OldName::class);
                    class Child extends OldName {}',
                'error_message' => 'InvalidExtendClass',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'methodNotMatchingTheTypeArgumentOfAnAliasedParent' => [
                'code' => '<?php
                    /** @template T */
                    abstract class NewC { /** @return T */ abstract public function c(): mixed; }
                    class_alias(NewC::class, OldC::class);
                    /** @extends OldC<int> */
                    class Child extends OldC {
                        public function c(): string { return ""; }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'missingTypeArgumentOfAnAliasedParentInterface' => [
                'code' => '<?php
                    /** @template T */
                    interface NewI {}
                    class_alias(NewI::class, OldI::class);
                    interface Child extends OldI {}',
                'error_message' => 'MissingTemplateParam',
            ],
            'interfaceAliasDeprecatedByTheDeclarationThatNeverRuns' => [
                'code' => '<?php
                    if (false) {
                        /** @deprecated */ interface OldI {}
                    }
                    interface NewI {}
                    class_alias("NewI", "OldI");
                    class A implements OldI {}',
                'error_message' => 'DeprecatedInterface',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'interfaceAliasDeprecatedByTheDeclarationThatNeverRunsWithExtends' => [
                'code' => '<?php
                    if (false) {
                        /** @deprecated */ interface OldI {}
                    }
                    interface NewI {}
                    class_alias("NewI", "OldI");
                    interface Child extends OldI {}',
                'error_message' => 'DeprecatedInterface',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'methodOfAnAliasedInterfaceNotImplemented' => [
                'code' => '<?php
                    if (false) {
                        interface OldI {}
                    }
                    interface NewI { public function run(): int; }
                    class_alias(NewI::class, OldI::class);
                    class A implements OldI {}',
                'error_message' => 'UnimplementedInterfaceMethod',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'bodyOfAClassImplementingAnAliasedInterface' => [
                'code' => '<?php
                    interface NewI {}
                    class_alias(NewI::class, OldI::class);
                    class A implements OldI {
                        public function run(): int { return "a"; }
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['InvalidReturnType'],
            ],
            'traitAliasDeprecatedByTheDeclarationThatNeverRuns' => [
                'code' => '<?php
                    if (false) {
                        /** @deprecated */ trait OldT {}
                    }
                    trait NewT {}
                    class_alias("NewT", "OldT");
                    class A { use OldT; }',
                'error_message' => 'DeprecatedTrait',
                'error_levels' => ['TypeDoesNotContainType'],
            ],
            'cannotOverrideFinalType' => [
                'code' => '<?php
                    class P {
                        public final function f() : void {}
                    }

                    class C extends P {
                        public function f() : void {}
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'preventFinalOverriding' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    class A {
                        /** @return static */
                        public static function getInstance() {
                            return new static();
                        }
                    }

                    class AChild extends A {
                        public static function getInstance() {
                            return new AChild();
                        }
                    }

                    class AGrandChild extends AChild {
                        public function foo() : void {}
                    }

                    AGrandChild::getInstance()->foo();',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'preventTraversableImplementation' => [
                'code' => '<?php
                    /**
                     * @implements Traversable<int, int>
                     */
                    final class C implements Traversable {}
                ',
                'error_message' => 'InvalidTraversableImplementation',
            ],
            'preventIndirectTraversableImplementation' => [
                'code' => '<?php
                    /**
                     * @extends Traversable<int, int>
                     */
                    interface I extends Traversable {}
                    final class C implements I {}
                ',
                'error_message' => 'InvalidTraversableImplementation',
            ],
            'detectMissingTemplateExtends' => [
                'code' => '<?php
                    /** @template T */
                    abstract class A {}
                    final class B extends A {}
                ',
                'error_message' => 'MissingTemplateParam',
            ],
            'detectMissingTemplateImplements' => [
                'code' => '<?php
                    /** @template T */
                    interface A {}
                    final class B implements A {}
                ',
                'error_message' => 'MissingTemplateParam',
            ],
            'detectMissingTemplateUse' => [
                'code' => '<?php
                    /** @template T */
                    trait A {}
                    final class B {
                        use A;
                    }
                ',
                'error_message' => 'MissingTemplateParam',
            ],

            'detectMissingTemplateExtendsNative' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props */
                    final class C extends ArrayObject {}
                ',
                'error_message' => 'MissingTemplateParam',
            ],

            'detectMissingTemplateImplementsNative' => [
                'code' => '<?php
                    final class C implements Iterator {
                        public function current(): mixed {
                            return 0;
                        }
                        public function key(): mixed {
                            return 0;
                        }
                        public function next(): void {
                        }
                        public function rewind(): void {
                        }
                        public function valid(): bool {
                            return false;
                        }
                    }
                ',
                'error_message' => 'MissingTemplateParam',
            ],
            'cannotNameClassConstantClass' => [
                'code' => '<?php
                class Foo
                {
                    /** @var class-string<Bar> */
                    protected const CLASS = Bar::class;
                }

                class Bar {}
                ',
                'error_message' => 'ReservedWord',
            ],
            'bodyOfAGlobalClassWhoseNameALaterPhpVersionReservesIsAnalysed' => [
                'code' => '<?php
                    final class mixed {
                        public function foo(): int {
                            return "a";
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'classNamedResource' => [
                'code' => '<?php
                    final class resource {}',
                'error_message' => 'ReservedWord - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33 - resource is a reserved word',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'traitNamedSelf' => [
                'code' => '<?php
                    trait self {}',
                'error_message' => 'ReservedWord - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:27 - self is a reserved word',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'traitNamedParent' => [
                'code' => '<?php
                    trait parent {}',
                'error_message' => 'ReservedWord - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:27 - parent is a reserved word',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classNamedAfterAReservedNameInAnotherCase' => [
                'code' => '<?php
                    final class Never {}',
                'error_message' => 'ReservedWord - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33 - Never is a reserved word',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'conditionalClassNamedNever' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        final class never {}
                    }',
                'error_message' => 'ReservedWord - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:37 - never is a reserved word',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'conditionalInterfaceNamedNever' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        interface never {}
                    }',
                'error_message' => 'ReservedWord - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:35 - never is a reserved word',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'conditionalTraitNamedNever' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        trait never {}
                    }',
                'error_message' => 'ReservedWord - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:31 - never is a reserved word',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newOnObject' => [
                'code' => '<?php
                    function f(object $o): object
                    {
                        return new $o;
                    }
                ',
                'error_message' => 'MixedMethodCall',
            ],
            'newOnObjectShapeIntersectedWithClassIsUnsafe' => [
                'code' => '<?php
                    class A {
                        public function __construct(int $value) {}
                    }

                    /** @param object{a: int}&A $o */
                    function f(object $o): void {
                        new $o(1);
                    }',
                'error_message' => 'Cannot safely instantiate class A with "new $object" as',
            ],
            'newOnObjectShapeIntersectedWithClass' => [
                'code' => '<?php
                    final class A {
                        public ?int $a = null;
                    }

                    /** @param object{a: int}&A $o */
                    function f(object $o): int {
                        $n = new $o();
                        return $n->a;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'staticMethodOfAnObjectShapeIntersectedWithClassIsChecked' => [
                'code' => '<?php
                    final class A {
                        public static function bar(int $i): int {
                            return $i;
                        }
                    }

                    /** @param object{a: int}&A $o */
                    function f(object $o): int {
                        return $o::bar("x");
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'constantOfAnObjectShapeIntersectedWithClassIsChecked' => [
                'code' => '<?php
                    final class A {}

                    /** @param object{a: int}&A $o */
                    function f(object $o): int {
                        return $o::NOPE;
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'staticPropertyOfAnObjectShapeIntersectedWithClassIsChecked' => [
                'code' => '<?php
                    final class A {
                        public static int $count = 0;
                    }

                    /** @param object{a: int}&A $o */
                    function f(object $o): void {
                        $o::$count = "x";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'forbiddenThrowableImplementation' => [
                'code' => '<?php
                    class C implements Throwable {}
                ',
                'error_message' => 'InvalidInterfaceImplementation',
                'error_levels' => [],
                'php_version' => '7.0',
            ],
            'directConstructorCall' => [
                'code' => '<?php
                    class A {
                        public function __construct() {}
                    }
                    $a = new A;
                    $a->__construct();
                ',
                'error_message' => 'DirectConstructorCall',
            ],
            'directConstructorCallOfAnotherObjectInALazyGhostInitializer' => [
                'code' => '<?php
                    final class Example {
                        public function __construct(public int $prop) {}
                    }
                    $other = new Example(1);
                    $reflector = new ReflectionClass(Example::class);
                    $ghost = $reflector->newLazyGhost(function (Example $object) use ($other): void {
                        $other->__construct(2);
                    });',
                'error_message' => 'DirectConstructorCall',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'directConstructorCallInATraitWhereOneClassCreatesALazyGhost' => [
                'code' => '<?php
                    final class Example {
                        public function __construct(public int $prop) {}
                    }

                    final class Runner {
                        /** @param Closure(Example): void $initializer */
                        public function newLazyGhost(Closure $initializer): void {
                            $initializer(new Example(1));
                        }
                    }

                    trait T {
                        public function run(): void {
                            $this->maker()->newLazyGhost(function (Example $object): void {
                                $object->__construct(2);
                            });
                        }
                    }

                    final class A {
                        use T;

                        /** @return ReflectionClass<Example> */
                        private function maker(): ReflectionClass {
                            return new ReflectionClass(Example::class);
                        }
                    }

                    final class B {
                        use T;

                        private function maker(): Runner {
                            return new Runner();
                        }
                    }',
                'error_message' => 'DirectConstructorCall',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'directConstructorCallInAClosureGivenToALazyGhostOrToAnotherMethod' => [
                'code' => '<?php
                    final class Example {
                        public function __construct(public int $prop) {}
                    }

                    final class Runner {
                        /** @param Closure(Example): void $initializer */
                        public function newLazyGhost(Closure $initializer): void {
                            $initializer(new Example(1));
                        }
                    }

                    /** @param ReflectionClass<Example> $class */
                    function f(ReflectionClass $class, Runner $runner, bool $b): void {
                        ($b ? $class : $runner)->newLazyGhost(function (Example $object): void {
                            $object->__construct(2);
                        });
                    }',
                'error_message' => 'DirectConstructorCall',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'directConstructorCallOnAProperty' => [
                'code' => '<?php
                    class A {
                        public function __construct() {}
                    }
                    class B {
                        public function __construct(public A $a) {}
                    }
                    (new B(new A))->a->__construct();
                ',
                'error_message' => 'DirectConstructorCall',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'directConstructorCallByALiteralName' => [
                'code' => '<?php
                    class A {
                        public function __construct() {}
                    }
                    $name = "__construct";
                    (new A)->$name();
                ',
                'error_message' => 'DirectConstructorCall',
            ],
            'directConstructorCallOnThis' => [
                'code' => '<?php
                    class A {
                        public function __construct() {}
                        public function f(): void { $this->__construct(); }
                    }
                    $a = new A;
                    $a->f();
                ',
                'error_message' => 'DirectConstructorCall',
            ],
            'privateFinalMethodsAreForbidden' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {
                        final private function baz(): void {}
                    }
                    PHP,
                'error_message' => 'PrivateFinalMethod',
            ],
            'readonlyClass' => [
                'code' => <<<'PHP'
                    <?php
                    readonly class Foo {
                        public int $a = 22;
                    }
                    $foo = new Foo;
                    $foo->a = 33;
                    PHP,
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'readonlyClassRequiresTypedProperties' => [
                'code' => <<<'PHP'
                    <?php
                    readonly class Foo {
                        /** @var int */
                        public $a = 22;
                    }
                    PHP,
                'error_message' => 'MissingPropertyType',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'readonlyClassCannotHaveDynamicProperties' => [
                'code' => <<<'PHP'
                    <?php
                    #[AllowDynamicProperties]
                    readonly class Foo {}
                    PHP,
                'error_message' => 'InvalidAttribute',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'readonlyClassesCannotBeExtendedByNonReadonlyOnes' => [
                'code' => <<<'PHP'
                    <?php
                    readonly class Foo {}
                    class Bar extends Foo {}
                    PHP,
                'error_message' => 'InvalidExtendClass',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'classCannotExtendIfNotInInheritors' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-inheritors FooClass|BarClass
                     */
                    class BaseClass {}
                    class BazClass extends BaseClass {} // this is an error
                    PHP,
                'error_message' => 'InheritorViolation',
                'error_levels' => [],
            ],
            'classCannotExtendIfNotInInheritorsNamedByATypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Allowed = FooClass
                     * @psalm-inheritors Allowed
                     */
                    class BaseClass {}
                    class FooClass extends BaseClass {}
                    class BazClass extends BaseClass {}
                    PHP,
                'error_message' => 'InheritorViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:1',
            ],
            'classCannotExtendIfNotInInheritorsUsingPhpstanSealed' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @phpstan-sealed FooClass|BarClass
                     */
                    class BaseClass {}
                    class BazClass extends BaseClass {} // this is an error
                    PHP,
                'error_message' => 'InheritorViolation',
                'error_levels' => [],
            ],
            'classCannotExtendIfNotInInheritorsUsingUnprefixedInheritors' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @inheritors FooClass|BarClass
                     */
                    class BaseClass {}
                    class BazClass extends BaseClass {} // this is an error
                    PHP,
                'error_message' => 'InheritorViolation',
            ],
            'psalmInheritorsWinOverUnprefixedInheritors' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @inheritors FooClass|BazClass
                     * @psalm-inheritors FooClass
                     */
                    class BaseClass {}
                    class FooClass extends BaseClass {}
                    class BazClass extends BaseClass {}
                    PHP,
                'error_message' => 'InheritorViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:1',
            ],
            'phpstanSealedWinsOverUnprefixedInheritors' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @inheritors FooClass|BazClass
                     * @phpstan-sealed FooClass
                     */
                    class BaseClass {}
                    class FooClass extends BaseClass {}
                    class BazClass extends BaseClass {}
                    PHP,
                'error_message' => 'InheritorViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:1',
            ],
            'classCannotImplementIfNotInInheritors' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-inheritors FooClass|BarClass
                     */
                    interface BaseInterface {}
                    class BazClass implements BaseInterface {}
                    PHP,
                'error_message' => 'InheritorViolation',
                'error_levels' => [],
            ],
            'interfaceCannotImplementIfNotInInheritors' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-inheritors FooClass|BarClass
                     */
                    interface BaseInterface {}
                    interface BazInterface extends BaseInterface {}
                    PHP,
                'error_message' => 'InheritorViolation',
                'error_levels' => [],
            ],
            'UnfulfilledInterfaceInheritors' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-inheritors FooClass
                     */
                    interface InterfaceA {}
                    /**
                     * @psalm-inheritors BarClass
                     */
                    interface InterfaceB {}
                    class BazClass implements InterFaceA, InterFaceB {}
                    PHP,
                'error_message' => 'InheritorViolation',
                'error_levels' => [],
            ],
            'duplicateInstanceProperties' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {
                        public mixed $bar;
                        public int $bar;
                    }
                    PHP,
                'error_message' => 'DuplicateProperty',
                'error_levels' => [],
            ],
            'duplicateStaticProperties' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {
                        public static mixed $bar = null;
                        public static string $bar = 'bar';
                    }
                    PHP,
                'error_message' => 'DuplicateProperty',
                'error_levels' => [],
            ],
            'duplicateMixedProperties' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {
                        public bool $bar = true;
                        public static bool $bar = false;
                    }
                    PHP,
                'error_message' => 'DuplicateProperty',
                'error_levels' => [],
            ],
            'duplicatePropertiesDifferentVisibility' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {
                        public bool $bar;
                        private string $bar;
                    }
                    PHP,
                'error_message' => 'DuplicateProperty',
                'error_levels' => [],
            ],
            'classAliasRepeatedNonRepeatableAttribute' => [
                'code' => '<?php
                    #[Attribute]
                    final class Tag {}
                    class_alias(Tag::class, "TagAlias");

                    #[TagAlias, TagAlias]
                    final class Tagged {}',
                'error_message' => 'Attribute TagAlias is not repeatable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classAliasDocblockConstant' => [
                'code' => '<?php
                    final class Level {
                        public const A = "a";
                        public const B = "b";
                    }
                    class_alias(Level::class, "LevelAlias");

                    /** @param LevelAlias::A|LevelAlias::B $v */
                    function f(string $v): void {}
                    f("c");',
                'error_message' => 'expects \'a\'|\'b\', but \'c\' provided',
            ],
            'classAliasReflectionGetAttributes' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class Tag {}
                    class_alias(Tag::class, "TagAlias");

                    final class Tagged {}
                    (new ReflectionClass(Tagged::class))->getAttributes("TagAlias");',
                'error_message' => 'Attribute TagAlias cannot be used on a class',
                'error_levels' => ['ArgumentTypeCoercion'],
                'php_version' => '8.0',
            ],
            'classAliasCallableArray' => [
                'code' => '<?php
                    final class Num {
                        public static function twice(int $i): int {
                            return $i * 2;
                        }
                    }
                    class_alias(Num::class, "NumAlias");

                    /** @param callable(string):int $f */
                    function takeWrong(callable $f): void {}
                    takeWrong(["NumAlias", "twice"]);',
                'error_message' => 'InvalidScalarArgument',
            ],
        ];
    }
}
