<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;
use function array_keys;
use function array_map;

use const DIRECTORY_SEPARATOR;

final class AnnotationTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->reportUnusedVariables();
    }

    #[DataProvider('providerVariableTagWithoutType')]
    public function testVariableTagWithoutTypeIsAMisplacedVariable(string $code): void
    {
        $this->addFile('somefile.php', $code);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('Misplaced variable');

        $this->withErrorsThrown(fn() => $this->analyzeFile('somefile.php', new Context()));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerVariableTagWithoutType(): iterable
    {
        yield 'property' => [
            '<?php
                /**
                 * @property
                 *        $p
                 */
                final class A {}',
        ];
        yield 'propertyRead' => [
            '<?php
                /**
                 * @property-read
                 *        $p
                 */
                final class A {}',
        ];
        yield 'global' => [
            '<?php
                /**
                 * @global
                 *        $g
                 */
                function f(): void {}',
        ];
        yield 'param' => [
            '<?php
                /**
                 * @param
                 *        $p
                 */
                function f(int $p): void {}',
        ];
        yield 'paramOut' => [
            '<?php
                /**
                 * @param-out
                 *        $p
                 */
                function f(?int &$p): void {}',
        ];
        yield 'paramClosureThis' => [
            '<?php
                /**
                 * @param-closure-this
                 *        $c
                 */
                function f(Closure $c): void {}',
        ];
    }

    public function testLessSpecificImplementedReturnTypeWithDocblockOnMultipleLines(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('LessSpecificImplementedReturnType - somefile.php:17:');

        $this->addFile(
            'somefile.php',
            '<?php

                class ParentClass
                {
                    /**
                     * @return $this
                     * @psalm-mutation-free
                     */
                    public function execute()
                    {
                        return $this;
                    }
                }

                /**
                 * @method int test()
                 * @method self execute()
                 */
                class BreakingThings extends ParentClass { }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testLessSpecificImplementedReturnTypeWithDocblockOnMultipleLinesWithMultipleClasses(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('LessSpecificImplementedReturnType - somefile.php:16:');

        $this->addFile(
            'somefile.php',
            '<?php

                class ParentClass
                {
                    /**
                     * @return $this
                     * @psalm-mutation-free
                     */
                    public function execute()
                    {
                        return $this;
                    }
                }

                /**
                 * @method self execute()
                 */
                class BreakingThings extends ParentClass
                {
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testLessSpecificImplementedReturnTypeWithDescription(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('LessSpecificImplementedReturnType - somefile.php:20:');

        $this->addFile(
            'somefile.php',
            '<?php

                class ParentClass
                {
                    /**
                     * @psalm-mutation-free
                     * @return $this
                     */
                    public function execute()
                    {
                        return $this;
                    }
                }

                /**
                 * test test test
                 * test rambling text
                 * test test text
                 *
                 * @method self execute()
                 */
                class BreakingThings extends ParentClass { }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testForeachVarCommentIsIgnoredWithDisableVarParsing(): void
    {
        $this->project_analyzer->getConfig()->disable_var_parsing = true;

        $this->addFile(
            'somefile.php',
            '<?php
                $a = 1;
                /** @var string $a */
                foreach ([1] as $_) {}
                echo $a;',
        );

        $context = new Context();
        $this->analyzeFile('somefile.php', $context);

        self::assertSame('1', $context->vars_in_scope['$a']->getId());
    }

    public function testReferenceAssignmentVarCommentIsIgnoredWithDisableVarParsing(): void
    {
        $this->project_analyzer->getConfig()->disable_var_parsing = true;

        $this->addFile(
            'somefile.php',
            '<?php
                $a = 1;
                /** @var int */
                $b = &$a;
                echo $b;',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testForeachVarWithoutTypeIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list<int> $ints */
                function f(array $ints): void {
                    /** @var $x */
                    foreach ($ints as $x) {
                        echo $x;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['MissingDocblockType'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerVarDocblockIssues')]
    public function testVarDocblockIssuesAreReportedOnce(string $code, array $expected): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php ' . $code);
        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            $expected,
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerVarDocblockIssues(): iterable
    {
        yield 'malformedTypeAboveStatic' => [
            'function f(): void {
                /** @var array<int]> $a */
                static $a = 1, $b = 2;
            }',
            ['InvalidDocblock: Invalid string array<int]> $a'],
        ];
        yield 'malformedTypeAboveGlobal' => [
            'function f(): void {
                /** @var array<int]> $argc */
                global $argc, $argv;
                echo $argc, count($argv);
            }',
            ['InvalidDocblock: Invalid string array<int]> $argc'],
        ];
        yield 'undefinedClassAboveStatic' => [
            'function f(): void {
                /** @var Undefined $a */
                static $a, $b;
            }',
            [
                'UndefinedDocblockClass: Docblock-defined class, interface or enum named Undefined does not exist',
            ],
        ];
        yield 'unknownTagAndTypeAboveAssignment' => [
            '/** @return mixed */
            function m() { return 1; }
            /**
             * @psalm-foo
             * @var int $a
             */
            $a = m();
            /** @psalm-trace $a */
            echo $a;',
            ['InvalidDocblock: Unrecognised annotation @psalm-foo', 'Trace: $a: int'],
        ];
        yield 'malformedTypeAndAnotherAboveAssignment' => [
            '/** @return array{mixed, mixed} */
            function m() { return [1, 2]; }
            /**
             * @var array<int]> $a
             * @var int $b
             */
            [$a, $b] = m();
            /** @psalm-trace $b */
            echo $b, gettype($a);',
            [
                'InvalidDocblock: Invalid string array<int]> $a',
                'MixedAssignment: Unable to determine the type that $a is being assigned to',
                'Trace: $b: int',
            ],
        ];
        yield 'malformedTypeOfAReadonlyProperty' => [
            'final class A {
                /**
                 * @readonly
                 * @var array<int]>
                 */
                public int $p = 1;
            }
            (new A())->p = 2;',
            ['InaccessibleProperty: A::$p is marked readonly', 'InvalidDocblock: Invalid string array<int]>'],
        ];
        yield 'malformedTypeOfAReadonlyPromotedProperty' => [
            'final class A {
                public function __construct(
                    /**
                     * @readonly
                     * @var array<int]>
                     */
                    public int $p,
                ) {}
            }
            (new A(1))->p = 2;',
            [
                'InaccessibleProperty: A::$p is marked readonly',
                'InvalidDocblock: Invalid string array<int]> in docblock for A::__construct',
            ],
        ];
        yield 'malformedTypeAndAnotherAboveForeach' => [
            '/** @param list<mixed> $values */
            function f(array $values): void {
                /**
                 * @var array<int]> $key
                 * @var int $value
                 */
                foreach ($values as $value) {
                    /** @psalm-trace $value */
                    echo $value;
                }
            }',
            ['InvalidDocblock: Invalid string array<int]> $key', 'Trace: $value: int'],
        ];
        yield 'unknownTagOfAClass' => [
            '/**
             * @psalm-foo
             * @psalm-type Row = array{id: int}
             * @property Row $row
             */
            final class A {
                public function __get(string $name): mixed { return $name; }
            }
            $row = (new A())->row;
            /** @psalm-trace $row */
            echo $row["id"];',
            ['Trace: $row: array{id: int}', 'InvalidDocblock: Unrecognised annotation @psalm-foo'],
        ];
        yield 'malformedMethodOfAClass' => [
            '/**
             * @method bad(int|array<int $x)
             * @method int good()
             */
            final class A {
                public function __call(string $name, array $args): mixed { return $name; }
            }
            $good = (new A())->good();
            /** @psalm-trace $good */
            echo $good;',
            [
                'Trace: $good: int',
                'InvalidDocblock: bad(int|array<int $x) is not a valid method: Unterminated bracket in docblock for A',
            ],
        ];
        yield 'malformedTagInADocblockWithAnImport' => [
            '/** @psalm-type Row = array{id: int} */
            final class Schema {}
            /**
             * @psalm-import-type Row from Schema
             * @property array<int]> $p
             */
            /** The class */
            final class A {
                /** @return Row */
                public function row(): array { return ["id" => 1]; }
            }
            $row = (new A())->row();
            /** @psalm-trace $row */
            echo $row["id"];',
            ['Trace: $row: array{id: int}'],
        ];
        yield 'unknownTagOfAConstant' => [
            'class A {
                /**
                 * @psalm-foo
                 * @var list<int>
                 */
                public const P = [];
            }
            /** @param class-string<A> $class */
            function f(string $class): void {
                $p = $class::P;
                /** @psalm-trace $p */
                echo count($p);
            }',
            ['InvalidDocblock: Unrecognised annotation @psalm-foo', 'Trace: $p: list<int>'],
        ];
        yield 'unknownTagOfADeprecatedEnumCase' => [
            'enum E {
                /**
                 * @psalm-foo
                 * @deprecated
                 */
                case A;
            }
            echo E::A->name;',
            [
                'InvalidDocblock: Unrecognised annotation @psalm-foo',
                'DeprecatedConstant: Enum Case E::A is marked as deprecated',
            ],
        ];
        yield 'unknownTagOfAProperty' => [
            'final class A {
                /**
                 * @psalm-foo
                 * @var list<int>
                 */
                public array $p = [];
            }
            $p = (new A())->p;
            /** @psalm-trace $p */
            echo count($p);',
            ['InvalidDocblock: Unrecognised annotation @psalm-foo', 'Trace: $p: list<int>'],
        ];
    }

    public function testMalformedMethodDoesNotSealTheMethods(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @method int good() */
                final class Sealed {}

                /**
                 * @method int good()
                 * @method bad(int|array<int $x)
                 */
                final class Unreadable {}',
        );

        $this->analyzeFile($file_path, new Context());

        $storage_provider = $this->project_analyzer->getCodebase()->classlike_storage_provider;

        self::assertTrue($storage_provider->get('Sealed')->sealed_methods);
        self::assertNull($storage_provider->get('Unreadable')->sealed_methods);
        self::assertSame(['good'], array_keys($storage_provider->get('Unreadable')->pseudo_methods));
    }

    public function testVariadicListAnnotationWithWrongValuesIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param list<int> $s */
                function strings(string ...$s): void {
                    echo implode(",", $s);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['Parameter $s has wrong type \'int\', should be \'string\''],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    #[DataProvider('providerClassTemplateWithInvalidBound')]
    public function testClassTemplateWithInvalidBoundStaysDeclared(string $template_tag): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * ' . $template_tag . '
                 * @template V
                 */
                interface Pair {
                    /** @return U */
                    public function first();

                    /** @return V */
                    public function second();
                }

                /** @implements Pair<int, string> */
                final class P implements Pair {
                    public function first(): int {
                        return 1;
                    }

                    public function second(): string {
                        return "a";
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['InvalidDocblock'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerClassTemplateWithInvalidBound(): iterable
    {
        yield 'missing' => ['@template-covariant U of'];
        yield 'invalid type' => ['@template U of array<'];
        yield 'unterminated bracket' => ['@template U of array<int'];
    }

    public function testClassPurityTemplateWithInvalidBoundStaysDeclared(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @psalm-purity-template P <= array<
                 * @template T
                 */
                interface Runner {
                    /**
                     * @param T $t
                     * @return T
                     * @psalm-purity-from-template P
                     */
                    public function run($t);
                }

                /** @implements Runner[pure]<int> */
                final class R implements Runner {
                    /** @psalm-pure */
                    public function run($t): int {
                        return $t;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['InvalidDocblock'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testBodyIsAnalyzedAfterMismatchingDocblockReturnType(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return iterable<string> */
                function foo(): array {
                    echo $undefined;
                    return [];
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['MismatchingDocblockReturnType', 'UndefinedVariable', 'MixedArgument'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testReturnOfAFunctionWithAMismatchingDocblockIsCheckedAgainstTheSignature(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return int */
                function matches(): string {
                    return "a";
                }

                /** @return int */
                function differs(): string {
                    return 5;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                ['MismatchingDocblockReturnType', 2],
                ['MismatchingDocblockReturnType', 7],
                ['InvalidReturnStatement', 9],
                ['InvalidReturnType', 7],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
        self::assertStringContainsString(
            "does not match the declared return type 'string'",
            IssueBuffer::getIssuesDataForFile($file_path)[2]->message,
        );
    }

    public function testReturnOfAMethodWithAMismatchingDocblockIsCheckedAgainstTheSignature(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class A {
                    /** @return int */
                    public function run(): string {
                        return "x";
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['MismatchingDocblockReturnType'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testReturnOfAClosureWithAMismatchingDocblockIsCheckedAgainstItsDocblock(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $c = /** @return int */ function (): string {
                    return "a";
                };

                $d = /** @return int */ fn(): string => "a";

                echo $c() . $d();',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                ['InvalidReturnStatement', 3],
                ['InvalidReturnType', 2],
                ['InvalidReturnStatement', 6],
                ['InvalidReturnType', 6],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testValidDocblockReturnTypeContainedBySignatureIsStillChecked(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return numeric */
                function f(mixed $v): int|float|string {
                    return "abc";
                }',
        );

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile($file_path, new Context());

        self::assertContains(
            'InvalidReturnStatement',
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testMethodBodyIsAnalyzedAfterMismatchingDocblockReturnType(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class A {
                    /** @return iterable<string> */
                    public function foo(): array {
                        echo $this->missing();
                        return [];
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['MismatchingDocblockReturnType', 'UndefinedMethod', 'MixedArgument'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testInvalidParamDefault(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidParamDefault');

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @param array $arr
                 * @return void
                 */
                function foo($arr = false) {}',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testInvalidParamDefaultButAllowedInConfig(): void
    {
        Config::getInstance()->add_param_default_to_docblock_type = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @psalm-mutation-free
                 * @param array $_arr
                 * @return void
                 */
                function foo($_arr = false) {}
                foo(false);
                foo(["hello"]);',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testParamDefaultAllowedInConfigLeavesTheTemplateOfAClassStringBound(): void
    {
        Config::getInstance()->add_param_default_to_docblock_type = true;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A {}

                /**
                 * @template T of object
                 * @param class-string<T>|scalar $_x
                 * @return T|null
                 */
                function make($_x = []) {
                    return null;
                }

                $_a = make(A::class);
                /** @psalm-check-type-exact $_a = A|null */;
                make([]);',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testInvalidTypehintParamDefaultButAllowedInConfig(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidParamDefault');

        Config::getInstance()->add_param_default_to_docblock_type = true;

        $this->addFile(
            'somefile.php',
            '<?php
                function foo(array $arr = false) : void {}',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'duplicatedParamTagLeavesTheOtherTagsOfTheDocblock' => [
                'code' => '<?php
                    /**
                     * @param string $string
                     * @param string $string
                     * @param array<int, string> $array
                     * @return list<int>
                     */
                    function dup(string $string, array $array): array {
                        /** @psalm-check-type-exact $array = array<int, string> */;
                        /** @psalm-check-type-exact $string = string */;
                        echo $string, count($array);

                        return [];
                    }

                    $returned = dup("a", []);
                    echo count($returned);',
                'assertions' => [
                    '$returned===' => 'list<int>',
                ],
                'ignored_issues' => ['InvalidDocblock'],
            ],
            'duplicatedParamTagsWithDifferentTypesLeaveTheTypeOfTheSignature' => [
                'code' => '<?php
                    /**
                     * @param int $s
                     * @param numeric-string $s
                     * @param non-empty-string $other
                     */
                    function conflicting(string $s, string $other): void {
                        /** @psalm-check-type-exact $s = string */;
                        /** @psalm-check-type-exact $other = non-empty-string */;
                        echo $s, $other;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidDocblock'],
            ],
            'duplicatedReturnTagLeavesTheOtherTagsOfTheDocblock' => [
                'code' => '<?php
                    /**
                     * @param array<int, string> $array
                     * @return list<int>
                     * @return list<string>
                     */
                    function dupReturn(array $array): array {
                        /** @psalm-check-type-exact $array = array<int, string> */;
                        echo count($array);

                        return [];
                    }

                    $returned = dupReturn([]);
                    echo count($returned);',
                'assertions' => [
                    '$returned===' => 'array<array-key, mixed>',
                ],
                'ignored_issues' => ['InvalidDocblock', 'MixedAssignment'],
            ],
            'malformedTagLeavesTheOtherTagsOfTheDocblock' => [
                'code' => '<?php
                    /**
                     * @param array<int, string> $names
                     * @param array<int]> $other
                     * @return list<string>
                     * @throws
                     */
                    function values(array $names, array $other): array {
                        return $other === [] ? array_values($names) : [];
                    }

                    $values = values(["a"], []);
                    echo count($values);',
                'assertions' => [
                    '$values===' => 'list<string>',
                ],
                'ignored_issues' => ['InvalidDocblock', 'MissingDocblockType'],
            ],
            'duplicatedParamTagOfAMethodLeavesTheOtherTagsOfTheDocblock' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @param string $string
                         * @param string $string
                         * @param array<int, string> $array
                         */
                        public function func(string $string, array $array): void;
                    }

                    final class C implements I {
                        public function func(string $string, array $array): void {
                            /** @psalm-check-type-exact $array = array<int, string> */;
                            echo $string, count($array);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidDocblock'],
            ],
            'nonEmptyMixedTakesTruthyValuesAndMixedReturnsAnything' => [
                'code' => '<?php
                    /** @param non-empty-mixed $x */
                    function nem($x): void {
                        echo json_encode($x);
                    }

                    /** @param mixed $m */
                    function anything($m): void {
                        echo json_encode($m);
                    }

                    /** @return non-empty-mixed */
                    function truthy() {
                        return 1;
                    }

                    /** @return mixed */
                    function whatever() {
                        return null;
                    }

                    nem(1);
                    nem("a");
                    nem([1]);
                    nem(truthy());
                    anything(null);
                    anything(false);',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'nonEmptyMixedValueIsAValidNonEmptyMixedReturn' => [
                'code' => '<?php
                    /**
                     * @param mixed $x
                     * @return non-empty-mixed
                     */
                    function f($x) {
                        if (!$x) {
                            throw new RuntimeException();
                        }

                        return $x;
                    }

                    /** @return non-empty-mixed */
                    function g() {
                        return f(1);
                    }

                    /**
                     * @param mixed $x
                     * @return non-empty-mixed
                     */
                    function h($x) {
                        return f($x);
                    }',
            ],
            'invalidInlineDocblockIsSuppressedByTheFunction' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidDocblock */
                    function assign(): int {
                        /** @var array< */
                        $a = 1;
                        return $a;
                    }

                    /**
                     * @param list<int> $list
                     * @psalm-suppress InvalidDocblock
                     */
                    function iterate(array $list): void {
                        /** @var array< $v */
                        foreach ($list as $v) {
                            echo $v;
                        }
                    }

                    /** @psalm-suppress InvalidDocblock */
                    function returned(): int {
                        $r = 1;
                        /** @var array< $r */
                        return $r;
                    }

                    /** @psalm-suppress InvalidDocblock */
                    function yielded(): Generator {
                        /** @var array< $r */
                        yield 1;
                    }

                    /** @psalm-suppress InvalidDocblock */
                    function reference(): int {
                        $b = 1;
                        /** @var int */
                        $a = &$b;
                        return $a;
                    }

                    /** @psalm-suppress InvalidDocblock */
                    function statement(): void {
                        /** @var array< $q */
                        echo 1;
                    }

                    /**
                     * @param list<int> $list
                     * @psalm-suppress MissingDocblockType
                     */
                    function misplacedVariable(array $list): int {
                        /** @var $a int */
                        $a = 1;
                        /** @var $v int */
                        foreach ($list as $v) {
                            echo $v;
                        }
                        /** @var $q int */
                        echo 1;
                        return $a;
                    }',
            ],
            'callableParamsWithTheSameInnerParameterNameAreNotDuplicated' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(int $value): list<T> $map
                     * @param callable(int $value): bool $filter
                     * @return list<T>
                     */
                    function collect(callable $map, callable $filter): array {
                        $result = [];
                        foreach ([1, 2, 3] as $value) {
                            if ($filter($value)) {
                                foreach ($map($value) as $item) {
                                    $result[] = $item;
                                }
                            }
                        }

                        return $result;
                    }

                    /** @return list<string> */
                    function labels(): array {
                        return collect(static fn(int $value) => [(string) $value], static fn(int $value) => $value > 1);
                    }',
            ],
            'suppressDocblockInFrontOfAnArgument' => [
                'code' => '<?php
                    /**
                     * @psalm-mutation-free
                     */
                    function describe(): void {
                        throw new RuntimeException(
                            /** @psalm-suppress ImpureFunctionCall the last error is part of the message */
                            sprintf("code: %d", preg_last_error()),
                        );
                    }',
            ],
            'suppressDocblockInFrontOfAnArgumentCoversTheCheckOfTheArgument' => [
                'code' => <<<'PHP'
                    <?php
                    function take(int $i, string $s): void {
                        echo $i, $s;
                    }

                    function f(mixed $m): void {
                        take(/** @psalm-suppress MixedArgument */ $m, 'a');
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'suppressDocblockInFrontOfAnArgumentInATraitUsedByTwoClasses' => [
                'code' => <<<'PHP'
                    <?php
                    function take(int $i): void {
                        echo $i;
                    }

                    trait T {
                        public function run(mixed $m): void {
                            take(/** @psalm-suppress MixedArgument */ $m);
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'suppressDocblockInFrontOfAnArgumentInAConstructor' => [
                'code' => <<<'PHP'
                    <?php
                    function take(int $i): void {
                        echo $i;
                    }

                    final class A {
                        private int $i;

                        public function __construct(mixed $m) {
                            take(/** @psalm-suppress MixedArgument */ $m);
                            $this->i = 1;
                        }

                        public function get(): int {
                            return $this->i;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'suppressDocblockInFrontOfAnArgumentInALoop' => [
                'code' => <<<'PHP'
                    <?php
                    function take(int $i): void {
                        echo $i;
                    }

                    function f(int $times): void {
                        $next = 1;
                        for ($i = 0; $i < $times; $i++) {
                            take(/** @psalm-suppress PossiblyNullArgument */ $next);
                            $next = null;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'scalarAndMixedKeywordTypesInNamespace' => [
                'code' => '<?php
                    namespace N;

                    /**
                     * @param non-empty-scalar $a
                     * @param empty-scalar $b
                     * @param non-empty-mixed $c
                     */
                    function f($a, $b, $c): void {
                        /** @psalm-check-type-exact $a = non-empty-scalar */
                        /** @psalm-check-type-exact $b = empty-scalar */
                        /** @psalm-check-type-exact $c = non-empty-mixed */
                        echo gettype($a), gettype($b), gettype($c);
                    }',
            ],
            'invariantTypeArgumentInNamespace' => [
                'code' => '<?php
                    namespace N;

                    /** @template T */
                    final class Box {}

                    /** @param Box<invariant int> $a */
                    function f(Box $a): void {
                        /** @psalm-check-type-exact $a = Box<int> */
                        echo get_class($a);
                    }',
            ],
            'largestIntConstantsAsIntRangeBoundsInNamespace' => [
                'code' => '<?php
                    namespace N;

                    /**
                     * @param int<\\PHP_INT_MIN, 5> $a
                     * @param int<5, PHP_INT_MAX> $b
                     */
                    function f(int $a, int $b): void {
                        /** @psalm-check-type-exact $a = int<min, 5> */
                        /** @psalm-check-type-exact $b = int<5, max> */
                        echo $a, $b;
                    }',
            ],
            'uppercaseStringKeywordTypesInNamespace' => [
                'code' => '<?php
                    namespace N;

                    /**
                     * @param uppercase-string $a
                     * @param non-empty-uppercase-string $b
                     */
                    function f($a, $b): void {
                        /** @psalm-check-type-exact $a = string */
                        /** @psalm-check-type-exact $b = non-empty-string */
                        echo $a, $b;
                    }',
            ],
            'scalarAndMixedKeywordTypesNestedInNamespace' => [
                'code' => '<?php
                    namespace N;

                    final class A {
                        /** @var array<string, non-empty-scalar> */
                        public array $values = [];

                        /** @return list<non-empty-mixed> */
                        public function all(): array {
                            return array_values($this->values);
                        }
                    }

                    $a = new A();
                    $values = $a->values;
                    $all = $a->all();
                    echo count($values), count($all);',
                'assertions' => [
                    '$values===' => 'array<string, non-empty-scalar>',
                    '$all===' => 'list<non-empty-mixed>',
                ],
            ],
            'capitalizedScalarNamesNoClassHasAreTheScalars' => [
                'code' => '<?php
                    namespace App;

                    /**
                     * @param Boolean $a
                     * @param Integer|null $b
                     * @param list<DOUBLE> $c
                     * @param array<Integer, Real> $d
                     */
                    function f($a, $b, $c, $d): void {
                        /** @psalm-check-type-exact $a = bool */
                        /** @psalm-check-type-exact $b = int|null */
                        /** @psalm-check-type-exact $c = list<float> */
                        /** @psalm-check-type-exact $d = array<int, float> */
                        echo $a ? "yes" : "no", (int) $b, count($c), count($d);
                    }

                    f(true, 1, [1.0], [1 => 2.0]);

                    final class P {
                        /** @var Integer */
                        public $x = 1;

                        /** @return Boolean */
                        public function get() {
                            return true;
                        }
                    }

                    /** @psalm-assert Integer $v */
                    function assertInt(mixed $v): void {
                        if (!is_int($v)) {
                            throw new \Exception();
                        }
                    }

                    function useIt(mixed $v): int {
                        assertInt($v);
                        return $v;
                    }

                    $p = new P();
                    $x = $p->x;
                    $got = $p->get();
                    echo $x, $got ? "yes" : "no";',
                'assertions' => [
                    '$x===' => 'int',
                    '$got===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'capitalizedScalarNameOfAClassIsTheClass' => [
                'code' => '<?php
                    namespace App;

                    final class Boolean {}

                    /** @param Boolean $b */
                    function f($b): void {
                        /** @psalm-check-type-exact $b = Boolean */
                        echo get_class($b);
                    }

                    f(new Boolean());',
            ],
            'capitalizedScalarNameAsATypeArgumentOfAnImplementedInterface' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Source {
                        /** @return T */
                        public function get();
                    }

                    /** @implements Source<Integer> */
                    final class IntSource implements Source {
                        /** @return int */
                        public function get() {
                            return 1;
                        }
                    }

                    /** @param Source<Integer> $s */
                    function takesInteger(Source $s): int {
                        return $s->get();
                    }

                    takesInteger(new IntSource());',
            ],
            'capitalizedScalarNameAsAParamOfAPseudoMethod' => [
                'code' => '<?php
                    namespace Lib {
                        final class Thing {}
                    }

                    namespace App {
                        use Lib\Thing;

                        /** @method void put(Integer $i, Thing $t) */
                        final class Puts {
                            /** @param list<mixed> $a */
                            public function __call(string $n, array $a): void {}
                        }

                        (new Puts())->put(1, new Thing());
                    }',
            ],
            'capitalizedScalarNameInTheConditionOfAConditionalReturnType' => [
                'code' => '<?php
                    /**
                     * @param Integer|string $x
                     * @return ($x is Integer ? Integer : string)
                     */
                    function cond($x) {
                        return $x;
                    }

                    $i = cond(1);
                    $s = cond("a");
                    echo $i, $s;',
                'assertions' => [
                    '$i===' => 'int',
                    '$s===' => 'string',
                ],
            ],
            'numberAndCallbackAreTypesWhenNoClassHasTheName' => [
                'code' => '<?php
                    namespace App;

                    /**
                     * @param number $a
                     * @param Number|null $b
                     * @param list<number> $c
                     * @param number[] $d
                     * @param array{number: number, callback?: Callback} $e
                     */
                    function numbers($a, $b, $c, $d, $e): void {
                        /** @psalm-check-type-exact $a = float|int */
                        /** @psalm-check-type-exact $b = float|int|null */
                        /** @psalm-check-type-exact $c = list<float|int> */
                        /** @psalm-check-type-exact $d = array<array-key, float|int> */
                        /** @psalm-check-type-exact $e = array{number: float|int, callback?: callable} */
                        echo $a + 1, (int) $b, count($c), count($d), count($e);
                    }

                    numbers(1, 1.5, [1, 2.5], ["a" => 1], ["number" => 1]);
                    numbers(1.5, null, [], [], ["number" => 1.5, "callback" => "strlen"]);

                    /**
                     * @param callback $a
                     * @param Callback|null $b
                     * @param array<string, callback> $c
                     * @param callback|string $d
                     */
                    function callbacks($a, $b, $c, $d): void {
                        /** @psalm-check-type-exact $a = callable */
                        /** @psalm-check-type-exact $b = callable|null */
                        /** @psalm-check-type-exact $c = array<string, callable> */
                        /** @psalm-check-type-exact $d = callable|string */
                        $a();
                        echo $b === null ? "no" : "yes", count($c), is_string($d) ? $d : "";
                    }

                    callbacks(function (): void {}, "strlen", ["a" => "trim"], "any");
                    callbacks("time", null, [], fn(): int => 1);',
                'assertions' => [],
                'ignored_issues' => ['MixedFunctionCall'],
            ],
            'numberAndCallbackInAUnionWithObject' => [
                'code' => '<?php
                    /**
                     * @param number|object $a
                     * @param object|callback|null $b
                     * @param Integer|object $c
                     */
                    function f($a, $b, $c): void {
                        /** @psalm-check-type-exact $a = float|int|object */
                        /** @psalm-check-type-exact $b = callable|null|object */
                        /** @psalm-check-type-exact $c = int|object */
                        echo gettype($a), gettype($b), gettype($c);
                    }

                    f(1.5, "strlen", 1);
                    f(new stdClass(), null, new stdClass());',
            ],
            'classNamedNumberInAUnionWithObject' => [
                'code' => '<?php
                    final class Number {}

                    /**
                     * @param Number|object $a
                     * @param list<Number|object> $b
                     */
                    function f($a, $b): void {
                        /** @psalm-check-type-exact $a = object */
                        /** @psalm-check-type-exact $b = list<object> */
                        echo get_class($a), count($b);
                    }

                    f(new Number(), []);
                    f(new stdClass(), [new Number()]);

                    abstract class Q {
                        /** @var object */
                        public $z;

                        public function __construct() {
                            $this->z = new stdClass();
                        }
                    }

                    final class R extends Q {
                        /** @var Number|object */
                        public $z;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute'],
            ],
            'numberAndCallbackNextToTheNativeTypes' => [
                'code' => '<?php
                    /**
                     * @param number $n
                     * @param callback $c
                     * @return number
                     */
                    function f(int|float $n, callable $c): int|float {
                        return is_callable($c) ? $n : 0;
                    }

                    final class P {
                        /** @var number */
                        public $n = 1;

                        /** @var ?callback */
                        public $c = "strlen";
                    }

                    $p = new P();
                    $n = $p->n;
                    $c = $p->c;
                    $r = f(1, "strlen");

                    /** @var number $v */
                    $v = json_decode("1");
                    echo count([$n, $c, $r, $v]);',
                'assertions' => [
                    '$n===' => 'float|int',
                    '$c===' => 'callable[impure]|null',
                    '$r===' => 'float|int',
                    '$v===' => 'float|int',
                ],
                'ignored_issues' => ['RedundantConditionGivenDocblockType', 'RedundantCondition'],
                'php_version' => '8.0',
            ],
            'assertionsOfNumberAndCallback' => [
                'code' => '<?php
                    /** @psalm-assert number $v */
                    function assertNumber(mixed $v): void {
                        if (!is_int($v) && !is_float($v)) {
                            throw new Exception();
                        }
                    }

                    /** @psalm-assert-if-true number $v */
                    function isNumber(mixed $v): bool {
                        return is_int($v) || is_float($v);
                    }

                    /** @psalm-assert !callback $v */
                    function assertNotCallback(mixed $v): void {
                        if (is_callable($v)) {
                            throw new Exception();
                        }
                    }

                    /** @psalm-assert callback $v */
                    function assertCallback(mixed $v): void {
                        if (!is_callable($v)) {
                            throw new Exception();
                        }
                    }

                    function asserted(mixed $v): int|float {
                        assertNumber($v);
                        return $v;
                    }

                    function checked(mixed $v): int|float {
                        return isNumber($v) ? $v : 0;
                    }

                    function notACallback(Closure|int $v): int {
                        assertNotCallback($v);
                        return $v;
                    }

                    function called(mixed $v): callable {
                        assertCallback($v);
                        return $v;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'numberAndCallbackOfClassesOfTheNamespaceAreTheClasses' => [
                'code' => '<?php
                    namespace App;

                    final class Number {}
                    interface Callback {}

                    /**
                     * @param number $n
                     * @param Callback $c
                     */
                    function f($n, $c): void {
                        /** @psalm-check-type-exact $n = Number */
                        /** @psalm-check-type-exact $c = Callback */
                        echo get_class($n), get_class($c);
                    }

                    f(new Number(), new class implements Callback {});',
                'assertions' => [],
                'ignored_issues' => ['InvalidClass'],
            ],
            'numberAndCallbackOfImportedClassesAreTheClasses' => [
                'code' => '<?php
                    namespace Lib {
                        enum Number { case One; }
                        final class Handler {}
                    }

                    namespace App {
                        use Lib\Handler as Callback;
                        use Lib\Number;

                        /**
                         * @param Number $n
                         * @param Callback $c
                         */
                        function f($n, $c): void {
                            /** @psalm-check-type-exact $n = \Lib\Number */
                            /** @psalm-check-type-exact $c = \Lib\Handler */
                            echo $n->name, get_class($c);
                        }

                        f(Number::One, new Callback());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'numberAndCallbackOfGlobalClassesAreTheClassesInTheGlobalNamespace' => [
                'code' => '<?php
                    namespace {
                        final class Number {}
                        final class Callback {}

                        /**
                         * @param Number $n
                         * @param Callback $c
                         */
                        function f($n, $c): void {
                            /** @psalm-check-type-exact $n = Number */
                            /** @psalm-check-type-exact $c = Callback */
                            echo get_class($n), get_class($c);
                        }

                        f(new Number(), new Callback());
                    }

                    namespace App {
                        /**
                         * @param number $n
                         * @param \Number $o
                         */
                        function g($n, $o): void {
                            /** @psalm-check-type-exact $n = float|int */
                            /** @psalm-check-type-exact $o = \Number */
                            echo $n, get_class($o);
                        }

                        g(1, new \Number());
                    }',
            ],
            'negatedAssertionOfAClassNamedNumber' => [
                'code' => '<?php
                    final class Number {}

                    /** @psalm-assert !Number $v */
                    function notNumber(mixed $v): void {
                        if ($v instanceof Number) {
                            throw new Exception();
                        }
                    }

                    function f(Number|string $v): string {
                        notNumber($v);
                        return $v;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'bcMathNumberIsTheClass' => [
                'code' => '<?php
                    namespace App;

                    use BcMath\Number;

                    /** @param Number $n */
                    function f($n): string {
                        return $n->value;
                    }

                    f(new Number("1"));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'numberAndCallbackOfTemplatesAndTypeAliases' => [
                'code' => '<?php
                    /**
                     * @template number
                     * @param number $n
                     * @return number
                     */
                    function id($n) {
                        return $n;
                    }

                    /**
                     * @psalm-type callback = array{name: string}
                     */
                    final class A {
                        /** @return callback */
                        public function get() {
                            return ["name" => "a"];
                        }
                    }

                    $id = id("a");
                    $alias = (new A())->get();
                    echo count([$id, $alias]);',
                'assertions' => [
                    '$id===' => "'a'",
                    '$alias===' => 'array{name: string}',
                ],
            ],
            'numberAndCallbackInTypeArguments' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Source {
                        /** @return T */
                        public function get();
                    }

                    /** @implements Source<number> */
                    final class NumberSource implements Source {
                        /** @return int|float */
                        public function get() {
                            return 1;
                        }
                    }

                    /** @implements Source<callback> */
                    final class CallbackSource implements Source {
                        /** @return callable */
                        public function get() {
                            return "strlen";
                        }
                    }

                    /**
                     * @template T of number
                     * @param T $n
                     * @return T
                     */
                    function same($n) {
                        return $n;
                    }

                    /**
                     * @param number|string $x
                     * @return ($x is number ? number : string)
                     */
                    function cond($x) {
                        return $x;
                    }

                    /** @method number add(number $n, callback $c) */
                    final class Magic {
                        /** @param list<mixed> $a */
                        public function __call(string $n, array $a): int {
                            return 1;
                        }
                    }

                    /** @psalm-type Amount = number */
                    final class Aliased {
                        /** @return Amount */
                        public function get() {
                            return 1.5;
                        }
                    }

                    $n = (new NumberSource())->get();
                    $c = (new CallbackSource())->get();
                    $same = same(5);
                    $i = cond(1);
                    $s = cond("a");
                    $m = (new Magic())->add(1.5, "strlen");
                    $a = (new Aliased())->get();
                    echo count([$n, $c, $same, $i, $s, $m, $a]);',
                'assertions' => [
                    '$n===' => 'float|int',
                    '$c===' => 'callable[impure]',
                    '$same===' => '5',
                    '$i===' => 'float|int',
                    '$s===' => 'string',
                    '$m===' => 'float|int',
                    '$a===' => 'float|int',
                ],
            ],
            'spacesInTypesThatAreNotNames' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @param array{a: int, b: string|int, \'c d\': ?Foo} $a
                     * @param callable(Foo $x, string ...$rest): void $b
                     * @param Closure(int): (int|string) $c
                     * @param array<int, string> $d
                     * @param array< int , string > $e
                     */
                    function f(array $a, callable $b, Closure $c, array $d, array $e): void {
                        echo count($a), count($d), count($e);
                        $b(new Foo());
                        $c(1);
                    }

                    /**
                     * @template T
                     * @param T $x
                     * @return (T is null ? int : string)
                     */
                    function g($x) {
                        return $x === null ? 1 : "a";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'spacesInTheTextOfAnInlineTagAfterAType' => [
                'code' => '<?php
                    /**
                     * @return non-empty-string {@see the list of names}
                     */
                    function f(): string {
                        return "a";
                    }

                    /** @return bool {@link https://example.com the docs} */
                    function g(): bool {
                        return true;
                    }

                    $a = f();
                    $b = g();
                    echo $a, (int) $b;',
                'assertions' => [
                    '$a===' => 'non-empty-string',
                    '$b===' => 'bool',
                ],
            ],
            'intMaskOfGlobalConstantsInNamespace' => [
                'code' => '<?php
                    namespace Abc;

                    use const E_ALL;

                    /** @param int-mask<E_ALL, \\E_WARNING> $flags */
                    function takesFlags(int $flags): void {
                        echo $flags;
                    }

                    takesFlags(E_ALL);
                ',
            ],
            'numberLiteralsInDocblocks' => [
                'code' => '<?php
                    namespace App;

                    /**
                     * @param +1 $plus
                     * @param 017 $octal
                     * @param 0x1F $hex
                     * @param -0x1F $negativeHex
                     * @param 0b101 $binary
                     * @param 0o17 $explicitOctal
                     * @param 1e3 $exponent
                     * @param 1_000.5 $separators
                     * @param .5 $noInteger
                     * @param 1. $noFraction
                     * @param int<0x10, 0xFF> $range
                     */
                    function numberLiterals(
                        int $plus,
                        int $octal,
                        int $hex,
                        int $negativeHex,
                        int $binary,
                        int $explicitOctal,
                        float $exponent,
                        float $separators,
                        float $noInteger,
                        float $noFraction,
                        int $range,
                    ): void {
                        /** @psalm-check-type-exact $plus = 1 */
                        /** @psalm-check-type-exact $octal = 15 */
                        /** @psalm-check-type-exact $hex = 31 */
                        /** @psalm-check-type-exact $negativeHex = -31 */
                        /** @psalm-check-type-exact $binary = 5 */
                        /** @psalm-check-type-exact $explicitOctal = 15 */
                        /** @psalm-check-type-exact $exponent = 1000.0 */
                        /** @psalm-check-type-exact $separators = 1000.5 */
                        /** @psalm-check-type-exact $noInteger = 0.5 */
                        /** @psalm-check-type-exact $noFraction = 1.0 */
                        /** @psalm-check-type-exact $range = int<16, 255> */
                        echo $plus, $octal, $hex, $negativeHex, $binary, $explicitOctal, $exponent, $separators,
                            $noInteger, $noFraction, $range;
                    }',
            ],
            'intMaskOfAConstantOfTheNamespaceTakesPrecedenceOverTheGlobalOne' => [
                'code' => '<?php
                    namespace Foo;

                    const E_ERROR = 4;

                    /**
                     * @param int-mask<E_ERROR> $y
                     */
                    function takesMask(int $y): void {
                        /** @psalm-check-type-exact $y = 0|4 */
                        echo $y;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intMaskOfConstantsImportedWithUseConst' => [
                'code' => '<?php
                    namespace Bar {
                        const E_ERROR = 4;
                        const FLAG_A = 8;
                    }

                    namespace Foo {
                        use const Bar\E_ERROR;
                        use const Bar\FLAG_A as AA;

                        /** @param int-mask<E_ERROR> $y */
                        function f(int $y): void {
                            echo $y;
                        }

                        /** @param int-mask<AA, E_ERROR> $y */
                        function g(int $y): void {
                            echo $y;
                        }

                        f(4);
                        g(12);
                    }',
            ],
            'intMaskOfAnImportedGlobalConstant' => [
                'code' => '<?php
                    namespace Foo;

                    use const PHP_INT_MAX;

                    /**
                     * @param int-mask<PHP_INT_MAX> $y
                     */
                    function takesMask(int $y): void {
                        echo $y;
                    }

                    takesMask(0);',
            ],
            'intMaskOfGlobalConstantsFromANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @param int-mask<E_ERROR, E_WARNING> $y
                     */
                    function takesMask(int $y): void {
                        echo $y;
                    }

                    takesMask(E_ERROR);',
            ],
            'definedConstantsInIntMasksOfTypesOutsideTheSignature' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @template T of int-mask<DEFINED_LATER, E_ERROR, Flag::A>
                     * @template U of int-mask-of<Flag::*>
                     */
                    final class Box {}

                    /** @template T of list<int-mask<DEFINED_LATER, \\E_WARNING>|string> */
                    function f(): void {}

                    /** @psalm-assert int-mask<DEFINED_LATER, E_WARNING, Flag::A> $x */
                    function check(int $x): void {
                        echo $x;
                    }

                    interface Filler {
                        /** @param-out int-mask<DEFINED_LATER, E_WARNING, Flag::A> $x */
                        public function fill(?int &$x): void;

                        /** @param-out int-mask-of<Flag::*> $x */
                        public function fillOf(?int &$x): void;
                    }

                    interface HasFlags {
                        /** @var int-mask<DEFINED_LATER, E_WARNING, Flag::A> */
                        public int $flags { get; }

                        /** @var int-mask-of<Flag::*> */
                        public int $of { get; }
                    }

                    final class Flag {
                        public const A = 1;
                        public const B = 4;
                    }

                    const DEFINED_LATER = 8;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'selfAndStaticOfAGlobalTagAreTheClassOfTheMethod' => [
                'code' => '<?php
                    final class K {
                        public function me(): int {
                            return 1;
                        }

                        /**
                         * @global static $k
                         * @global self $s
                         */
                        public function g(): int {
                            global $k, $s;

                            /** @psalm-check-type-exact $k = K&static */
                            /** @psalm-check-type-exact $s = K */

                            return $k->me() + $s->me();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticOfAGlobalTagIsTheClassOfTheMethodAfterACallThatMayWriteTheGlobal' => [
                'code' => '<?php
                    class Foo {
                        /** @return static */
                        public function me() {
                            return $this;
                        }

                        /** @global static $q */
                        public function c(): Foo {
                            global $q;

                            $q->c();
                            $x = $q->me();

                            /** @psalm-check-type-exact $x = Foo&static */

                            return $x;
                        }
                    }',
            ],
            'globalDocblockStaticTypeDoesNotCrashAMethodCall' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @global static $bar
                         * @return void
                         */
                        public function instance() {
                            global $bar;

                            $bar->instance();
                        }
                    }',
            ],
            'optionalShapeKeysNamedLikeScalarAliases' => [
                'code' => '<?php
                    /** @var array{double?: string, integer?: int, boolean?: bool, real?: float} $a */
                    $a = [];
                    $double = $a["double"] ?? null;
                    $integer = $a["integer"] ?? null;
                    $boolean = $a["boolean"] ?? null;
                    $real = $a["real"] ?? null;',
                'assertions' => [
                    '$double===' => 'null|string',
                    '$integer===' => 'int|null',
                    '$boolean===' => 'bool|null',
                    '$real===' => 'float|null',
                ],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'optionalShapeKeysNamedLikeSelfAndParent' => [
                'code' => '<?php
                    class P {}

                    class C extends P {
                        /** @param array{self?: int, parent?: string} $a */
                        public function f(array $a): void {
                            echo $a["self"] ?? 0;
                            echo $a["parent"] ?? "";
                        }
                    }',
            ],
            'shapeKeysFromClassConstants' => [
                'code' => '<?php
                    namespace App;

                    final class User {}

                    final class Field {
                        public const ID = "id";
                        public const NAME = "name";
                        public const NUM = 3;
                        public const NUMERIC = "5";
                    }

                    function make(): array {
                        return [];
                    }

                    /** @var array{Field::ID: int, Field::NAME: string} $array */
                    $array = make();
                    /** @var object{Field::ID: int} $object */
                    $object = new \stdClass();
                    /** @var array{Field::NUM: int, Field::NUMERIC: int} $ints */
                    $ints = make();
                    /** @var array{Field::ID?: int, name: string} $optional */
                    $optional = make();
                    /** @var array{Field::ID: int, ...} $open */
                    $open = make();
                    /** @var array{Field::ID: int, ...<string, string>} $unsealed */
                    $unsealed = make();
                    /** @var callable-array{Field::ID: int} $callable */
                    $callable = make();
                    /** @var non-empty-array{Field::ID?: int, Field::NAME?: string} $nonEmpty */
                    $nonEmpty = make();
                    /** @var array{User::class: User, Field::ID: int} $classString */
                    $classString = make();
                    /** @var array<string, int>&array{Field::ID: int} $intersection */
                    $intersection = make();
                    /** @var list<array{Field::ID: array{Field::ID: object{Field::ID: int}}}>|null $nested */
                    $nested = make();
                    /** @var key-of<array{Field::ID: int, Field::NAME: string}> $key */
                    $key = "id";
                    /** @var value-of<array{Field::ID: int, Field::NAME: string}> $value */
                    $value = 1;',
                'assertions' => [
                    '$array===' => 'array{id: int, name: string}',
                    '$object===' => 'object{id:int}',
                    '$ints===' => 'array{3: int, 5: int}',
                    '$optional===' => 'array{id?: int, name: string}',
                    '$open===' => 'array{id: int, ...<array-key, mixed>}',
                    '$unsealed===' => 'array{id: int, ...<string, string>}',
                    '$callable===' => 'callable-array{id: int}',
                    '$nonEmpty===' => 'non-empty-array{id?: int, name?: string}',
                    '$classString===' => 'array{\'App\\\\User\'::class: App\\User, id: int}',
                    '$intersection===' => 'array{id: int, ...<string, int>}',
                    '$nested===' => 'list<array{id: array{id: object{id:int}}}>|null',
                    '$key===' => '\'id\'|\'name\'',
                    '$value===' => 'int|string',
                ],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'shapeKeysOfAClassDeclaredAfterTheFunction' => [
                'code' => '<?php
                    namespace App;

                    /**
                     * @param array{Field::ID: int} $a
                     * @param object{Field::ID: int} $o
                     */
                    function read(array $a, object $o): int {
                        return $a["id"] + $o->id;
                    }

                    final class Field {
                        public const ID = "id";
                    }',
            ],
            'shapeKeysOfSelfAndStaticConstants' => [
                'code' => '<?php
                    namespace App;

                    class Base {
                        public const KEY = "base";

                        /** @var array{self::KEY: int} */
                        public array $prop = ["base" => 1];

                        /** @return array{static::KEY: int} */
                        public function make(): array {
                            throw new \LogicException();
                        }
                    }

                    final class Child extends Base {
                        public const KEY = "child";
                    }

                    $base = (new Base())->make();
                    $child = (new Child())->make();
                    $prop = (new Child())->prop;',
                'assertions' => [
                    '$base===' => 'array{base: int}',
                    '$child===' => 'array{child: int}',
                    '$prop===' => 'array{base: int}',
                ],
                'ignored_issues' => ['InvalidClassConstantType', 'UnusedVariable'],
            ],
            'shapeKeysOfSelfConstantInATrait' => [
                'code' => '<?php
                    namespace App;

                    trait HasKey {
                        /** @param array{self::KEY: int} $a */
                        public function read(array $a): int {
                            return $a[self::KEY];
                        }
                    }

                    final class UsesKey {
                        use HasKey;

                        public const KEY = "k";
                    }

                    echo (new UsesKey())->read(["k" => 1]);',
            ],
            'shapeKeysInATypeAlias' => [
                'code' => '<?php
                    namespace App;

                    final class Field {
                        public const ID = "id";
                    }

                    /** @psalm-type Row = array{Field::ID: int} */
                    final class Table {
                        /** @param Row $row */
                        public function read(array $row): int {
                            return $row["id"];
                        }
                    }',
            ],
            'shapeKeysWithATemplateValue' => [
                'code' => '<?php
                    namespace App;

                    final class Field {
                        public const ID = "id";
                    }

                    /**
                     * @template T
                     * @param array{Field::ID: T} $a
                     * @return T
                     */
                    function read(array $a) {
                        return $a["id"];
                    }

                    $x = read(["id" => 5]);',
                'assertions' => [
                    '$x===' => '5',
                ],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'parentConstantInReturnDocblockOfNamespacedClass' => [
                'code' => '<?php
                    namespace App;

                    class Base {
                        public const KIND = "base";
                    }

                    final class Child extends Base {
                        /** @return parent::KIND */
                        public function kind(): string {
                            return parent::KIND;
                        }
                    }

                    $k = (new Child())->kind();
                    echo $k;',
                'assertions' => [
                    '$k===' => "'base'",
                ],
            ],
            'parentConstantInParamDocblockOfNamespacedClass' => [
                'code' => '<?php
                    namespace App;

                    class Base {
                        public const KIND = "base";
                    }

                    final class Child extends Base {
                        /**
                         * @param parent::KIND $k
                         * @return parent::KIND
                         */
                        public function takes(string $k): string {
                            return $k;
                        }
                    }

                    $k = (new Child())->takes(Base::KIND);
                    echo $k;',
                'assertions' => [
                    '$k===' => "'base'",
                ],
            ],
            'parentConstantInInlineVarDocblockOfNamespacedClass' => [
                'code' => '<?php
                    namespace App;

                    class Base {
                        public const KIND = "base";
                    }

                    final class Child extends Base {
                        /** @return parent::KIND */
                        public function inlineVar(): string {
                            /** @var parent::KIND $v */
                            $v = parent::KIND;
                            return $v;
                        }
                    }

                    $v = (new Child())->inlineVar();
                    echo $v;',
                'assertions' => [
                    '$v===' => "'base'",
                ],
                'ignored_issues' => ['UnnecessaryVarAnnotation'],
            ],
            'parentConstantInReturnDocblockOfNamespacedTrait' => [
                'code' => '<?php
                    namespace App;

                    class Base {
                        public const KIND = "base";
                    }

                    trait T {
                        /** @return parent::KIND */
                        public function traitKind(): string {
                            return parent::KIND;
                        }
                    }

                    final class Child extends Base {
                        use T;
                    }

                    $k = (new Child())->traitKind();
                    echo $k;',
                'assertions' => [
                    '$k===' => "'base'",
                ],
            ],
            'parentConstantInReturnDocblockOfNamespacedTraitOnSubclass' => [
                'code' => '<?php
                    namespace App;

                    class Base {
                        public const KIND = "base";
                    }

                    trait T {
                        /** @return parent::KIND */
                        public function traitKind(): string {
                            return parent::KIND;
                        }
                    }

                    class Mid extends Base {
                        use T;
                    }

                    final class Child extends Mid {
                    }

                    $k = (new Child())->traitKind();
                    echo $k;',
                'assertions' => [
                    '$k===' => "'base'",
                ],
            ],
            'parentConstantInReturnDocblockOfStaticTraitMethodOnSubclass' => [
                'code' => '<?php
                    class Base {
                        public const KIND = "base";
                    }

                    trait T {
                        /** @return parent::KIND */
                        public static function traitKind(): string {
                            return parent::KIND;
                        }
                    }

                    class Mid extends Base {
                        use T;
                        public const KIND = "mid";
                    }

                    final class Child extends Mid {
                        public static function viaSelf(): string {
                            $k = self::traitKind();
                            /** @psalm-check-type-exact $k = "base" */
                            return $k;
                        }

                        public static function viaParent(): string {
                            $k = parent::traitKind();
                            /** @psalm-check-type-exact $k = "base" */
                            return $k;
                        }
                    }

                    $mid = Mid::traitKind();
                    $child = Child::traitKind();
                    $closure = Child::traitKind(...);
                    $called = $closure();
                    echo $mid, $child, $called;',
                'assertions' => [
                    '$mid===' => "'base'",
                    '$child===' => "'base'",
                    '$called===' => "'base'",
                ],
                'ignored_issues' => ['InvalidClassConstantType'],
                'php_version' => '8.1',
            ],
            'psalmVarOverridesPhpstanVarOnProperty' => [
                'code' => '<?php
                    class Foo {}

                    class Bar {
                        /**
                         * @phpstan-var Foo<string>|null
                         * @psalm-var Foo|null
                         */
                        private ?Foo $foo = null;

                        public function get(): ?Foo {
                            return $this->foo;
                        }
                    }',
            ],
            'psalmVarOverridesVarOnConstant' => [
                'code' => '<?php
                    class Foo {}

                    class Bar {
                        /**
                         * @var Foo<string>|null
                         * @psalm-var Foo|null
                         */
                        public const ?Foo FOO = null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'varCommentDropsKnownElementsOfPreviousType' => [
                'code' => '<?php
                    function getNullableInt(): ?int {
                        return random_int(0, 10) > 1 ? null : 1;
                    }

                    $a = [];
                    $a["i"] = getNullableInt();
                    echo json_encode($a);
                    /** @var array{i: int} $a */;
                    $v = $a["i"];
                    echo $v;',
                'assertions' => [
                    '$v' => 'int',
                ],
            ],
            'varCommentOfSameTypeKeepsKnownElements' => [
                'code' => '<?php
                    class P {
                        public ?int $n = null;
                    }

                    function f(P $p): int {
                        if ($p->n === null) {
                            return 0;
                        }

                        /** @var P $p */;
                        return $p->n;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnnecessaryVarAnnotation'],
            ],
            'foreachVarCommentDropsKnownElementsOfPreviousType' => [
                'code' => '<?php
                    $a = [];
                    $a["i"] = [1, 2];
                    /** @var array{i: list<string>} $a */
                    foreach ($a["i"] as $v) {
                        echo $v;
                    }',
                'assertions' => [
                    '$v===' => 'string',
                ],
            ],
            'foreachDestructuringVarCommentOfOtherVariableIsNotUnnecessary' => [
                'code' => '<?php
                    /** @param list<array{int}> $arr */
                    function f(array $arr): void {
                        $a = 1;
                        /** @var string $a */
                        foreach ($arr as [$x]) {
                            echo $x;
                        }
                        echo $a;
                    }',
            ],
            'destructuringVarCommentOfOtherVariableIsNotUnnecessary' => [
                'code' => '<?php
                    /** @param array{int} $arr */
                    function f(array $arr): void {
                        $a = 1;
                        /** @var string $a */
                        [$x] = $arr;
                        echo $x, $a;
                    }',
            ],
            'foreachVarCommentOfLoopVariableIsNotComparedWithItsPreviousType' => [
                'code' => '<?php
                    /** @param list<int> $ints */
                    function f(array $ints, string $v): void {
                        echo $v;
                        /** @var string $v */
                        foreach ($ints as $v) {
                            echo $v;
                        }
                    }',
            ],
            'varCommentOfOtherMixedTemplateVariableIsNotUnnecessary' => [
                'code' => '<?php
                    /** @template T */
                    final class Foo {
                        /** @param T $value */
                        public function f($value): void {
                            /** @var T $value */
                            $x = 1;
                            echo $x;
                            echo json_encode($value);
                        }
                    }',
            ],
            'propertyWithNonAsciiName' => [
                'code' => '<?php
                    /**
                     * @property list<string> $bär
                     */
                    final class A {
                        /**
                         * @return mixed
                         */
                        public function __get(string $name) {
                            return null;
                        }
                    }

                    /**
                     * @return list<string>
                     */
                    function f(A $a): array {
                        return $a->bär;
                    }',
            ],
            'globalWithNonAsciiName' => [
                'code' => '<?php
                    /**
                     * @global list<string> $bär
                     * @return list<string>
                     */
                    function f(): array {
                        global $bär;

                        return $bär;
                    }',
            ],
            'paramOutWithNonAsciiName' => [
                'code' => '<?php
                    /**
                     * @param-out list<int> $föö
                     */
                    function f(array &$föö): void {
                        $föö = [1];
                    }

                    $x = [];
                    f($x);',
                'assertions' => [
                    '$x' => 'list<int>',
                ],
            ],
            'paramWithNonAsciiName' => [
                'code' => '<?php
                    /**
                     * @param list<string> $bär
                     * @return list<string>
                     */
                    function f(array $bär): array {
                        return $bär;
                    }',
            ],
            'globalDocblockWithAFunctionTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @global T $obj
                     * @param T $x
                     */
                    function foo(object $x): void {
                        global $obj;
                        echo get_class($obj) . get_class($x);
                    }',
            ],
            'globalDocblockWithAClassTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     */
                    final class Box {
                        /**
                         * @global T $thing
                         */
                        public function m(): void {
                            global $thing;
                            echo get_class($thing);
                        }
                    }',
            ],
            'globalDocblockClassResolvedThroughUse' => [
                'code' => '<?php
                    namespace Foo;

                    use Exception as Err;

                    /**
                     * @global Err $bar
                     * @global \Throwable $baz
                     */
                    function foo(): void {
                        global $bar, $baz;
                        echo $bar->getMessage() . $baz->getMessage();
                    }',
            ],
            'invalidParamDefaultSuppressedOnFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidParamDefault
                     */
                    function foo(int $a = "x"): void {
                        echo $a;
                    }',
            ],
            'invalidCallableParamDefaultSuppressedOnFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidParamDefault
                     */
                    function foo(?callable $_a = "strlen"): void {}',
            ],
            'invalidParamDefaultSuppressedOnPromotedProperty' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface Container {}

                    /**
                     * @implements Container<int>
                     */
                    final class SomeContainer implements Container {}

                    final class Client
                    {
                        /**
                         * @psalm-suppress InvalidParamDefault
                         * @param Container<object> $container
                         */
                        public function __construct(
                            public Container $container = new SomeContainer(),
                        ) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'varDocblockBeforeAUseStatementDefinesTheVariable' => [
                'code' => '<?php
                    /**
                     * @var string $foo
                     */

                    use stdClass;

                    echo strlen($foo);',
            ],
            'varDocblockBeforeAUseStatementInANamespaceDefinesTheVariable' => [
                'code' => '<?php
                    namespace App;

                    /**
                     * @var string $foo
                     */
                    use stdClass;

                    echo strlen($foo);',
            ],
            'varWithoutNameDoesNotTakeNameOfPreviousVarLine' => [
                'code' => '<?php
                    /**
                     * @var int $n
                     * @var string missing_dollar_sign
                     */
                    echo $n + $n;',
            ],
            'namedVarLinesKeepTheirOwnNames' => [
                'code' => '<?php
                    /**
                     * @var int $n
                     * @var string $m
                     */
                    $x = $n;
                    $y = $m;
                    echo $x . $y;',
                'assertions' => [
                    '$x===' => 'int',
                    '$y===' => 'string',
                ],
            ],
            'nopType' => [
                'code' => '<?php
                    $_a = "hello";

                    /** @var int $_a */',
                'assertions' => [
                    '$_a' => 'int',
                ],
            ],
            'templateNamedLikeBoundKeyword' => [
                'code' => '<?php
                    /**
                     * @template of
                     * @param of $a
                     * @return of
                     */
                    function foo($a) {
                        return $a;
                    }

                    echo foo(1);',
            ],
            'validDocblockReturn' => [
                'code' => '<?php
                    /**
                     * @return string
                     */
                    function fooFoo(): string {
                        return "boop";
                    }

                    /**
                     * @return array<int, string>
                     */
                    function foo2(): array {
                        return ["hello"];
                    }

                    /**
                     * @return array<int, string>
                     */
                    function foo3(): array {
                        return ["hello"];
                    }',
            ],
            'reassertWithIs' => [
                'code' => '<?php
                    /** @param array $a */
                    function foo($a): void {
                        if (is_array($a)) {
                            // do something
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
            ],
            'checkArrayWithIs' => [
                'code' => '<?php
                    /** @param mixed $b */
                    function foo($b): void {
                        /**
                         * @psalm-suppress UnnecessaryVarAnnotation
                         * @var array
                         */
                        $a = (array)$b;
                        if (is_array($a)) {
                            // do something
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
            ],
            'goodDocblock' => [
                'code' => '<?php
                    class A {
                        /**
                         * @param A $a
                         * @param bool $b
                         */
                        public function g(A $a, $b): void {
                        }
                    }',
            ],
            'goodDocblockInNamespace' => [
                'code' => '<?php
                    namespace Foo;

                    class A {
                        /**
                         * @param \Foo\A $a
                         * @param bool $b
                         */
                        public function g(A $a, $b): void {
                        }
                    }',
            ],

            'ignoreNullableReturn' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        public $bar = 5;
                        public function foo(): void {}
                    }

                    /**
                     * @return ?A
                     * @psalm-ignore-nullable-return
                     */
                    function makeA() {
                        return rand(0, 1) ? new A() : null;
                    }

                    function takeA(A $_a): void { }

                    $a = makeA();
                    $a->foo();
                    $a->bar = 7;
                    takeA($a);',
            ],
            'invalidDocblockParamSuppress' => [
                'code' => '<?php
                    /**
                     * @param int $_bar
                     * @psalm-suppress MismatchingDocblockParamType
                     */
                    function fooFoo(array $_bar): void {
                    }',
            ],
            'differentDocblockParamClassSuppress' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /**
                     * @param B $_bar
                     * @psalm-suppress MismatchingDocblockParamType
                     */
                    function fooFoo(A $_bar): void {
                    }',
            ],
            'varDocblock' => [
                'code' => '<?php
                    /** @var array<Exception> */
                    $a = [];

                    echo $a[0]->getMessage();',
            ],
            'ignoreVarDocblock' => [
                'code' => '<?php
                    /**
                     * @var array<Exception>
                     * @ignore-var
                     */
                    $a = [];

                    $a[0]->getMessage();',
                'assertions' => [],
                'ignored_issues' => ['EmptyArrayAccess', 'MixedMethodCall'],
            ],
            'psalmIgnoreVarDocblock' => [
                'code' => '<?php
                    /**
                     * @var array<Exception>
                     * @psalm-ignore-var
                     */
                    $a = [];

                    $a[0]->getMessage();',
                'assertions' => [],
                'ignored_issues' => ['EmptyArrayAccess', 'MixedMethodCall'],
            ],
            'mixedDocblockParamTypeDefinedInParent' => [
                'code' => '<?php
                    class A {
                        /** @param mixed $a */
                        public function foo($a): void {}
                    }

                    class B extends A {
                        public function foo($a): void {}
                    }',
            ],
            'intDocblockParamTypeDefinedInParent' => [
                'code' => '<?php
                    class A {
                        /** @param int $a */
                        public function foo($a): void {}
                    }

                    class B extends A {
                        public function foo($a): void {}
                    }',
            ],
            'varSelf' => [
                'code' => '<?php
                    class A
                    {
                        public function foo(): void {}

                        public function getMeAgain(): void {
                            /** @var self */
                            $me = $this;
                            $me->foo();
                        }
                    }',
            ],
            'psalmVar' => [
                'code' => '<?php
                    class A
                    {
                        /** @psalm-var array<int, string> */
                        public $foo = [];

                        public function updateFoo(): void {
                            $this->foo[5] = "hello";
                        }
                    }',
            ],
            'psalmParam' => [
                'code' => '<?php
                    function takesInt(int $_a): void {}

                    /**
                     * @psalm-param  array<int, string> $a
                     * @param string[] $a
                     */
                    function foo(array $a): void {
                        foreach ($a as $key => $_value) {
                            takesInt($key);
                        }
                    }',
            ],
            'returnDocblock' => [
                'code' => '<?php
                    function foo(int $i): int {
                        /** @var int */
                        return $i;
                    }',
            ],
            'doubleVar' => [
                'code' => '<?php
                    function foo() : array {
                        return ["hello" => new stdClass, "goodbye" => new stdClass];
                    }

                    $_a = null;
                    $_b = null;

                    /**
                     * @var string $_key
                     * @var stdClass $_value
                     */
                    foreach (foo() as $_key => $_value) {
                        $_a = $_key;
                        $_b = $_value;
                    }',
                'assertions' => [
                    '$_a' => 'null|string',
                    '$_b' => 'null|stdClass',
                ],
            ],
            'allowOptionalParamsToBeEmptyArray' => [
                'code' => '<?php
                    /** @param array{b?: int, c?: string} $_a */
                    function foo(array $_a = []) : void {}',
            ],
            'allowEmptyVarAnnotation' => [
                'code' => '<?php
                    /**
                     * @param $_x
                     */
                    function example(array $_x) : void {}',
            ],
            'allowCapitalisedNamespacedString' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @param String $_x
                     */
                    function example(string $_x) : void {}',
            ],
            'megaClosureAnnotationWithoutSpacing' => [
                'code' => '<?php
                    /** @var array{a:Closure():(array<mixed, mixed>|null), b?:Closure():array<mixed, mixed>, c?:Closure():array<mixed, mixed>, d?:Closure():array<mixed, mixed>, e?:Closure():(array{f:null|string, g:null|string, h:null|string, i:string, j:mixed, k:mixed, l:mixed, m:mixed, n:bool, o?:array{0:string}}|null), p?:Closure():(array{f:null|string, g:null|string, h:null|string, q:string, i:string, j:mixed, k:mixed, l:mixed, m:mixed, n:bool, o?:array{0:string}}|null), r?:Closure():(array<mixed, mixed>|null), s:array<mixed, mixed>} */
                    $arr = [];

                    $arr["a"]();',
            ],
            'megaClosureAnnotationWithSpacing' => [
                'code' => '<?php
                    /**
                     * @var array{
                     * a: Closure() : (array<mixed, mixed>|null),
                     * b?: Closure() : array<mixed, mixed>,
                     * c?: Closure() : array<mixed, mixed>,
                     * d?: Closure() : array<mixed, mixed>,
                     * e?: Closure() : (array{
                     *   f: null|string,
                     *   g: null|string,
                     *   h: null|string,
                     *   i: string,
                     *   j: mixed,
                     *   k: mixed,
                     *   l: mixed,
                     *   m: mixed,
                     *   n: bool,
                     *   o?: array{0:string}
                     * }|null),
                     * p?: Closure() : (array{
                     *   f: null|string,
                     *   g: null|string,
                     *   h: null|string,
                     *   q: string,
                     *   i: string,
                     *   j: mixed,
                     *   k: mixed,
                     *   l: mixed,
                     *   m: mixed,
                     *   n: bool,
                     *   o?: array{0:string}
                     * }|null),
                     * r?: Closure() : (array<mixed, mixed>|null),
                     * s: array<mixed, mixed>
                     * }
                     *
                     * Some text
                     */
                    $arr = [];

                    $arr["a"]();',
            ],
            'multipleLineGenericArray' => [
                'code' => '<?php
                    /**
                     * @psalm-type MiddlewareArray = array<
                     *     class-string<\Exception>,
                     *     array<int, string>
                     * >
                     *
                     * @psalm-type RuleArray = array{
                     *     rule: string,
                     *     controller?: class-string<\Exception>,
                     *     redirect?: string,
                     *     code?: int,
                     *     type?: string,
                     *     middleware?: MiddlewareArray
                     * }
                     *
                     * Foo Bar
                     */
                    class A {}',
            ],
            'multipleLineGenericArray2' => [
                'code' => '<?php
                    /**
                     * @psalm-type TRelAlternate =
                     * list<
                     *      array{
                     *          href: string,
                     *          lang: string
                     *      }
                     * >
                     */
                    class A {
                        /** @return TRelAlternate */
                        public function ret(): array { return []; }
                    }

                    $_ = (new A)->ret();
                ',
                'assertions' => [
                    '$_===' => 'list<array{href: string, lang: string}>',
                ],
            ],
            'invalidPsalmForMethodShouldNotBreakDocblock' => [
                'code' => '<?php
                    class A {
                        /**
                         * @psalm-impure
                         * @param string $arg
                         * @return non-falsy-string
                         */
                        public function foo($arg) {
                            return $arg . "bar";
                        }
                    }

                    $a = new A();
                    $_ = $a->foo("hello");
                ',
                'assertions' => [
                    '$_===' => 'non-falsy-string',
                ],
                'ignored_issues' => ['InvalidDocblock'],
            ],
            'invalidPsalmForFunctionShouldNotBreakDocblock' => [
                'code' => '<?php
                    /**
                     * @psalm-impure
                     * @param string $arg
                     * @return non-falsy-string
                     */
                    function foo($arg) {
                        return $arg . "bar";
                    }

                    $_ = foo("hello");
                ',
                'assertions' => [
                    '$_===' => 'non-falsy-string',
                ],
                'ignored_issues' => ['InvalidDocblock'],
            ],
            'builtInClassInAShape' => [
                'code' => '<?php
                    /**
                     * @return array{d:Exception}
                     * @psalm-suppress InvalidReturnType
                     */
                    function f() {}',
            ],
            'slashAfter?' => [
                'code' => '<?php
                    namespace ns;

                    /** @param ?\stdClass $_s */
                    function foo($_s) : void {
                    }

                    foo(null);
                    foo(new \stdClass);',
            ],
            'returnTypeShouldBeNullable' => [
                'code' => '<?php
                    /**
                     * @return stdClass
                     */
                    function foo() : ?stdClass {
                        return rand(0, 1) ? new stdClass : null;
                    }

                    $f = foo();
                    if ($f) {}',
            ],
            'spreadOperatorAnnotation' => [
                'code' => '<?php
                    /** @param string[] $_s */
                    function foo(string ...$_s) : void {}
                    /** @param string ...$_s */
                    function bar(string ...$_s) : void {}
                    foo("hello", "goodbye");
                    bar("hello", "goodbye");
                    foo(...["hello", "goodbye"]);
                    bar(...["hello", "goodbye"]);',
            ],
            'variadicArrayAnnotationThatAcceptsStringKeys' => [
                'code' => '<?php
                    /** @param array<string> $s */
                    function values(string ...$s): void {
                        echo implode(",", $s);
                    }
                    /** @param array<int|string, string> $s */
                    function intOrStringKeys(string ...$s): void {
                        echo implode(",", $s);
                    }
                    /** @param array<string, string> $s */
                    function stringKeys(string ...$s): void {
                        echo implode(",", $s);
                    }
                    /** @param list<string> ...$s */
                    function listItems(array ...$s): void {
                        echo count($s);
                    }
                    /** @method void lists(list<string> ...$s) */
                    interface WithMagicMethod {}
                    /**
                     * @param list<string> $s
                     * @psalm-param array<string> $s
                     */
                    function replacedList(string ...$s): void {
                        echo implode(",", $s);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variadicListAnnotationWithoutNamedArguments' => [
                'code' => '<?php
                    /**
                     * @no-named-arguments
                     * @param list<string> $s
                     * @return list<string>
                     */
                    function strings(string ...$s): array {
                        return $s;
                    }

                    /** @no-named-arguments */
                    final class A {
                        /**
                         * @param array<int, string> $s
                         * @return list<string>
                         */
                        public function strings(string ...$s): array {
                            return $s;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variadicListAnnotationBeforeNamedArguments' => [
                'code' => '<?php
                    /** @param list<string> $s */
                    function strings(string ...$s): void {
                        echo implode(",", $s);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'variadicAnnotationWithAnArrayAndAnotherType' => [
                'code' => '<?php
                    final class Type {}

                    /** @param Type|Type[] $types */
                    function wrap(...$types): void {
                        foreach ($types as $type) {
                            /** @psalm-check-type-exact $type = Type|array<Type> */;
                            echo is_array($type) ? "a" : "b";
                        }
                    }

                    /** @param string|int[] $values */
                    function untyped(...$values): int {
                        return count($values);
                    }

                    /** @param string|int[] $values */
                    function typed(string|int ...$values): int {
                        return count($values);
                    }

                    /** @param Type|Type[] $types */
                    function native_array(Type|array ...$types): int {
                        /** @psalm-check-type-exact $types = array<array-key, Type|array<Type>> */;
                        return count($types);
                    }

                    /** @param Type|Type[] $types */
                    function native_iterable(Type|iterable ...$types): int {
                        /** @psalm-check-type-exact $types = array<array-key, Type|array<Type>> */;
                        return count($types);
                    }

                    /** @param Type|Type[] $types */
                    function native_mixed(mixed ...$types): int {
                        /** @psalm-check-type-exact $types = array<array-key, Type|array<Type>> */;
                        return count($types);
                    }


                    wrap(new Type, [new Type, new Type]);
                    echo untyped("a", [1]) + typed("a", 1);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variadicAnnotationWithAnArrayOrNull' => [
                'code' => '<?php
                    final class Type {}

                    /** @param Type[]|null $types */
                    function nullable(...$types): int {
                        /** @psalm-check-type-exact $types = array<array-key, array<Type>|null> */;
                        return count($types);
                    }

                    /** @param ?Type[] $types */
                    function short_nullable(...$types): int {
                        /** @psalm-check-type-exact $types = array<array-key, array<Type>|null> */;
                        return count($types);
                    }

                    /** @param Type[]|null $types */
                    function native_array(?array ...$types): int {
                        /** @psalm-check-type-exact $types = array<array-key, array<Type>|null> */;
                        return count($types);
                    }

                    /** @param Type[]|null $types */
                    function native_item(?Type ...$types): int {
                        /** @psalm-check-type-exact $types = array<array-key, Type|null> */;
                        return count($types);
                    }

                    /** @param Type[] $types */
                    function items(...$types): int {
                        /** @psalm-check-type-exact $types = array<array-key, Type> */;
                        return count($types);
                    }

                    echo nullable([new Type], null)
                        + short_nullable([new Type], null)
                        + native_array([new Type], null)
                        + native_item(new Type, null)
                        + items(new Type);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variadicAnnotationWithAnArrayOfClassStringsAndAnotherTypeBindsTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param array-key|class-string<T>[] $values
                     * @return T
                     */
                    function make(int|string ...$values): object {
                        throw new Exception((string) count($values));
                    }

                    $exception = make(Exception::class);
                    echo $exception->getMessage();',
                'assertions' => [
                    '$exception===' => 'Exception',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variadicListAnnotationSuppressed' => [
                'code' => '<?php
                    /**
                     * @param list<string> $s
                     * @psalm-suppress MismatchingDocblockParamType
                     */
                    function strings(string ...$s): void {
                        echo implode(",", $s);
                    }

                    interface I {
                        /**
                         * @param list<string> $s
                         * @psalm-suppress MismatchingDocblockParamType
                         */
                        public function strings(string ...$s): void;
                    }
                    final class InheritsTheDocblock implements I {
                        public function strings(string ...$s): void {
                            echo implode(",", $s);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'spreadOperatorByRefAnnotation' => [
                'code' => '<?php
                    /**
                     * @param string &...$s
                     * @psalm-suppress UnusedParam
                     */
                    function foo(&...$s) : void {}
                    /**
                     * @param string ...&$s
                     * @psalm-suppress UnusedParam
                     */
                    function bar(&...$s) : void {}
                    /**
                     * @param string[] &$s
                     * @psalm-suppress UnusedParam
                     */
                    function bat(&...$s) : void {}

                    $a = "hello";
                    $b = "goodbye";
                    $c = "hello again";
                    foo($a);
                    bar($b);
                    bat($c);',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'string',
                    '$c' => 'string',
                ],
            ],
            'valueReturnType' => [
                'code' => '<?php
                    /**
                     * @param "a"|"b" $_p
                     */
                    function acceptsLiteral($_p): void {}

                    /**
                     * @return "a"|"b"
                     */
                    function returnsLiteral(): string {
                        return rand(0,1) ? "a" : "b";
                    }

                    acceptsLiteral(returnsLiteral());',
            ],
            'quotedLiteralKeepsItsSpacesAndCommas' => [
                'code' => '<?php
                    /** @return \'a  b\' */
                    function a(): string {
                        return "a  b";
                    }

                    /** @return \'a, }\' */
                    function b(): string {
                        return "a, }";
                    }

                    /** @return "a  b" */
                    function c(): string {
                        return "a  b";
                    }

                    /**
                     * @return array{
                     *     \'x  y\': int,
                     *     "a, }": int,
                     * }
                     */
                    function d(): array {
                        return ["x  y" => 1, "a, }" => 2];
                    }

                    $a = a();
                    $b = b();
                    $c = c();
                    $d = d();
                    echo $a, $b, $c, count($d);',
                'assertions' => [
                    '$a===' => "'a  b'",
                    '$b===' => "'a, }'",
                    '$c===' => "'a  b'",
                    '$d===' => "array{'a, }': int, 'x  y': int}",
                ],
            ],
            'typeAliasBeforeClass' => [
                'code' => '<?php
                    /**
                     * @psalm-type CoolType = A|B|null
                     */

                    class A {}
                    class B {}

                    /** @return CoolType */
                    function foo() {
                        if (rand(0, 1)) {
                            return new A();
                        }

                        if (rand(0, 1)) {
                            return new B();
                        }

                        return null;
                    }

                    /** @param CoolType $_a **/
                    function bar ($_a) : void { }

                    bar(foo());',
            ],
            'typeAliasBeforeFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-type A_OR_B = A|B
                     * @psalm-type CoolType = A_OR_B|null
                     * @return CoolType
                     */
                    function foo() {
                        if (rand(0, 1)) {
                            return new A();
                        }

                        if (rand(0, 1)) {
                            return new B();
                        }

                        return null;
                    }

                    class A {}
                    class B {}

                    /** @param CoolType $_a **/
                    function bar ($_a) : void { }

                    bar(foo());',
            ],
            'typeAliasInSeparateBlockBeforeFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-type CoolType = A|B|null
                     */
                    /**
                     * @return CoolType
                     */
                    function foo() {
                        if (rand(0, 1)) {
                            return new A();
                        }

                        if (rand(0, 1)) {
                            return new B();
                        }

                        return null;
                    }

                    class A {}
                    class B {}

                    /** @param CoolType $_a **/
                    function bar ($_a) : void { }

                    bar(foo());',
            ],
            'almostFreeStandingTypeAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type CoolType = A|B|null
                     */

                    // this breaks up the line

                    class A {}
                    class B {}

                    /** @return CoolType */
                    function foo() {
                        if (rand(0, 1)) {
                            return new A();
                        }

                        if (rand(0, 1)) {
                            return new B();
                        }

                        return null;
                    }

                    /** @param CoolType $_a **/
                    function bar ($_a) : void { }

                    bar(foo());',
            ],
            'typeAliasUsedTwice' => [
                'code' => '<?php
                    /** @psalm-type TA = array<int, string> */

                    class Bar {
                        public function foo() : void {
                            $bar =
                                /** @return TA */
                                function() {
                                    return ["hello"];
                            };

                            /** @var array<int, TA> */
                            $bat = [$bar(), $bar()];

                            foreach ($bat as $b) {
                                echo $b[0];
                            }
                        }
                    }

                    /**
                     * @psalm-type _A=array{elt:int}
                     * @param _A $p
                     * @return _A
                     */
                    function f($p) {
                        /**
                         * @psalm-suppress UnnecessaryVarAnnotation
                         * @var _A
                         */
                        $r = $p;
                        return $r;
                    }',
            ],
            'listUnpackWithDocblock' => [
                'code' => '<?php
                    interface I {}

                    class A implements I {
                        public function bar() : void {}
                    }

                    /** @return I[] */
                    function foo() : array {
                        return [new A()];
                    }

                    /** @var A $a1 */
                    [$a1, $_a2] = foo();

                    $a1->bar();',
            ],
            'spaceInType' => [
                'code' => '<?php
                    /** @return string | null */
                    function foo(string $s = null) {
                        return $s;
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'missingReturnTypeWithBadDocblockIgnoreBoth' => [
                'code' => '<?php
                    /**
                     * @return [bad]
                     */
                    function fooBar() {
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidDocblock', 'MissingReturnType'],
            ],
            'objectWithPropertiesAnnotation' => [
                'code' => '<?php
                    /** @param object{foo:string} $o */
                    function foo(object $o) : string {
                        return $o->foo;
                    }

                    $s = new \stdClass();
                    $s->foo = "hello";
                    foo($s);

                    class A {
                        /** @var string */
                        public $foo = "hello";
                    }

                    foo(new A);',
            ],
            'propertyAssignedToACastObjectIsAddedToItsShape' => [
                'code' => '<?php
                    /** @param object{foo: string, bar?: int} $_o */
                    function takesObject(object $_o): void {}

                    $cast = (object) ["bar" => 1];
                    $cast->foo = "b";
                    takesObject($cast);',
                'assertions' => [
                    '$cast===' => "object{bar:1, foo:'b'}&stdClass",
                ],
            ],
            'refineTypeInNestedCall' => [
                'code' => '<?php
                    function foo(array $arr): \Generator {
                        /** @var array<string, mixed> $arr */
                        foreach (array_filter(array_keys($arr), function (string $key) : bool {
                            return strpos($key, "BAR") === 0;
                        }) as $envVar) {
                            yield $envVar => [getenv($envVar)];
                        }
                    }',
            ],
            'allowAnnotationOnServer' => [
                'code' => '<?php
                    function foo(): \Generator {
                        /** @var array<string, mixed> $_SERVER */
                        foreach (array_filter(array_keys($_SERVER), function (string $key) : bool {
                            return strpos($key, "BAR") === 0;
                        }) as $envVar) {
                            yield $envVar => [getenv($envVar)];
                        }
                    }',
            ],
            'annotationOnForeachItems' => [
                'code' => '<?php
                    function foo(array $arr) : void {
                        $item = null;

                        /** @var string $item */
                        foreach ($arr as $item) {}

                        if (is_null($item)) {}
                    }

                    function bar(array $arr) : void {
                        $item = null;

                        /** @var string $item */
                        foreach ($arr as $item => $_) {}

                        if (is_null($item)) {}
                    }

                    function bat(array $arr) : void {
                        $item = null;

                        /**
                         * @psalm-suppress MixedArrayAccess
                         * @var string $item
                         */
                        foreach ($arr as list($item)) {}

                        if (is_null($item)) {}
                    }

                    function baz(array $arr) : void {
                        $item = null;

                        /**
                         * @psalm-suppress MixedArrayAccess
                         * @var string $item
                         */
                        foreach ($arr as list($item => $_)) {}

                        if (is_null($item)) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedAssignment',
                ],
            ],
            'extraneousDocblockParamName' => [
                'code' => '<?php
                    /**
                     * @param string $_foo
                     * @param string[] $bar
                     * @param string[] $_barb
                     */
                    function f(string $_foo, array $_barb): void {}',
            ],
            'nonEmptyArray' => [
                'code' => '<?php
                    /** @param non-empty-array<string> $arr */
                    function foo(array $arr) : void {
                        foreach ($arr as $a) {}
                        echo $a;
                    }

                    foo(["a", "b", "c"]);

                    /** @param array<string> $arr */
                    function bar(array $arr) : void {
                        if (!$arr) {
                            return;
                        }

                        foo($arr);
                    }',
            ],
            'nonEmptyArrayInNamespace' => [
                'code' => '<?php
                    namespace ns;

                    /** @param non-empty-array<string> $arr */
                    function foo(array $arr) : void {
                        foreach ($arr as $a) {}
                        echo $a;
                    }

                    foo(["a", "b", "c"]);

                    /** @param array<string> $arr */
                    function bar(array $arr) : void {
                        if (!$arr) {
                            return;
                        }

                        foo($arr);
                    }',
            ],
            'noExceptionOnIntersection' => [
                'code' => '<?php
                    class Foo {
                        /** @var null|\DateTime&\DateTimeImmutable */
                        private $s = null;
                    }',
            ],
            'intersectionWithSpace' => [
                'code' => '<?php
                    interface A {
                        public function foo() : void;
                    }
                    interface B {
                        public function bar() : void;
                    }

                    /** @param A & B $a */
                    function f(A $a) : void {
                        $a->foo();
                        $a->bar();
                    }',
            ],
            'nestedIntersections' => [
                'code' => '<?php
                    interface A {}
                    interface B {}
                    interface C {}
                    interface D {}

                    /** @return (A&B)&C */
                    function left(): object {
                        throw new RuntimeException();
                    }

                    /** @return (A&B)&(C&D) */
                    function both(): object {
                        throw new RuntimeException();
                    }

                    /** @return ((A&B)&C)&D */
                    function deep(): object {
                        throw new RuntimeException();
                    }

                    /** @return (A&B)&C|D */
                    function withUnion(): object {
                        throw new RuntimeException();
                    }

                    /** @return list<(A&B)&C> */
                    function inGeneric(): array {
                        return [];
                    }

                    $a = left();
                    $b = both();
                    $c = deep();
                    $d = withUnion();
                    $e = inGeneric();',
                'assertions' => [
                    '$a===' => 'A&B&C',
                    '$b===' => 'A&B&C&D',
                    '$c===' => 'A&B&C&D',
                    '$d===' => 'A&B&C|D',
                    '$e===' => 'list<A&B&C>',
                ],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'allowClosingComma' => [
                'code' => '<?php
                    /**
                     * @psalm-type _Alias=array{
                     *    foo: string,
                     *    bar: string,
                     *    baz: array{
                     *       a: int,
                     *    },
                     * }
                     */
                    class Foo { }

                    /**
                     * @param array{
                     *    foo: string,
                     *    bar: string,
                     *    baz: array{
                     *       a: int,
                     *    },
                     * } $foo
                     */
                    function foo(array $foo) : int {
                        return count($foo);
                    }

                    /**
                     * @var array{
                     *    foo:string,
                     *    bar:string,
                     *    baz:string,
                     * } $_foo
                     */
                    $_foo = ["foo" => "", "bar" => "", "baz" => ""];',
            ],
            'returnNumber' => [
                'code' => '<?php
                    class C {
                        /**
                         * @return 1
                         */
                        public static function barBar() {
                            return 1;
                        }
                    }',
            ],
            'returnNumberForInterface' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @return 1
                         */
                        public static function barBar();
                    }',
            ],
            'psalmTypeAnnotationAboveReturn' => [
                'code' => '<?php
                    /**
                     * @psalm-type Person = array{name: string, age: int}
                     */

                    /**
                     * @psalm-return Person
                     */
                    function getPerson_error(): array {
                        $json = \'{"name": "John", "age": 44}\';
                        /** @psalm-var Person */
                        return json_decode($json, true);
                    }',
            ],
            'psalmTypeAnnotationForStaticVar' => [
                'code' => '<?php
                    /**
                     * @psalm-type _Type A::TYPE_*
                     */
                    class A{
                        const TYPE_A = 1;
                        const TYPE_B = 2;

                        public function f(): void {
                            /** @psalm-var _Type $var*/
                            static $var;
                        }
                    }',
            ],
            'allowDocblockDefinedTKeyedArrayIntoNonEmpty' => [
                'code' => '<?php
                    /** @param non-empty-array $_bar */
                    function foo(array $_bar) : void { }

                    /** @var array{0:list<string>, 1:list<int>} */
                    $bar = [[], []];

                    foo($bar);',
            ],
            'allowResourceInList' => [
                'code' => '<?php
                    /** @param list<scalar|array|object|resource|null> $_s */
                    function foo(array $_s) : void { }',
            ],
            'possiblyUndefinedObjectProperty' => [
                'code' => '<?php
                    function consume(string $value): void {
                        echo $value;
                    }

                    /** @var object{value?: string} $data */
                    $data = json_decode("{}", false);
                    consume($data->value ?? "");',
            ],
            'throwSelf' => [
                'code' => '<?php
                    namespace Foo;

                    class MyException extends \Exception {
                        /**
                         * @throws self
                         */
                        public static function create(): void {
                            throw new self();
                        }
                    }',
            ],
            'parseTrailingCommaInReturn' => [
                'code' => '<?php
                    /**
                     * @psalm-return array{
                     *     a: int,
                     *     b: string,
                     * }
                     */
                    function foo(): array {
                        return ["a" => 1, "b" => "two"];
                    }',
            ],
            'falsableFunctionAllowedWhenBooleanExpected' => [
                'code' => '<?php

                    /** @psalm-return bool */
                    function alwaysFalse1()
                    {
                        return false;
                    }

                    function alwaysFalse2(): bool
                    {
                        return false;
                    }',
            ],
            'dontInheritDocblockReturnWhenRedeclared' => [
                'code' => '<?php
                    interface Id {}

                    class UserId implements Id {}

                    interface Entity {
                        /** @psalm-return Id */
                        function id(): Id;
                    }

                    class User implements Entity {
                        public function id(): UserId {
                            return new UserId();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'arrayWithKeySlashesAndNewline' => [
                'code' => '<?php
                    $_arr = ["foo\\bar\nbaz" => "literal"];',
                'assertions' => [
                    '$_arr' => 'array{"foo\\\\bar\nbaz": string}',
                ],
            ],
            'doubleSpaceBeforeAt' => [
                'code' => '<?php
                    /**
                     *  @param string $_c
                     */
                    function foo($_c) : void {}',
            ],
            'throwsAnnotationWithBarAndSpace' => [
                'code' => '<?php
                    /**
                     * @throws \Exception| \InvalidArgumentException
                     */
                    function bar() : void {}',
            ],
            'varDocblockAboveCall' => [
                'code' => '<?php

                    function example(string $s): void {
                        if (preg_match(\'{foo-(\w+)}\', $s, $m)) {
                          /** @var array{string, string} $m */
                          takesString($m[1]);
                        }
                    }

                    function takesString(string $_s): void {}',
            ],
            'noCrashWithoutAssignment' => [
                'code' => '<?php
                    /** @var DateTime $obj */
                    echo $obj->format("Y");',
            ],
            'intMaskWithClassConstants' => [
                'code' => '<?php
                    class FileFlag {
                        public const OPEN = 1;
                        public const MODIFIED = 2;
                        public const NEW = 4;
                    }

                    /**
                     * @param int-mask<FileFlag::OPEN, FileFlag::MODIFIED, FileFlag::NEW> $flags
                     */
                    function takesFlags(int $flags) : void {
                        echo $flags;
                    }

                    takesFlags(FileFlag::MODIFIED | FileFlag::NEW);',
            ],
            'intMaskWithZero' => [
                'code' => '<?php
                    /** @param int-mask<1,2> $_flags */
                    function takesFlags(int $_flags): void {}

                    takesFlags(0);
                ',
            ],
            'intMaskOfWithClassWildcard' => [
                'code' => '<?php
                    class FileFlag {
                        public const OPEN = 1;
                        public const MODIFIED = 2;
                        public const NEW = 4;
                    }

                    /**
                     * @param int-mask-of<FileFlag::*> $flags
                     */
                    function takesFlags(int $flags) : void {
                        echo $flags;
                    }

                    takesFlags(FileFlag::MODIFIED | FileFlag::NEW);',
            ],
            'intMaskOfClassWildcardIgnoresConstantsThatAreNotIntegers' => [
                'code' => '<?php
                    final class FileFlag {
                        public const OPEN = 1;
                        public const MODIFIED = 2;
                        public const NEW = 4;
                        public const NAME = "flags";
                        public const RATIO = 1.5;
                        public const NOTHING = null;
                    }

                    /**
                     * @param int-mask-of<FileFlag::*> $flags
                     */
                    function takesFlags(int $flags) : void {
                        echo $flags;
                    }

                    takesFlags(FileFlag::MODIFIED | FileFlag::NEW);',
            ],
            'intMaskOfAUnionOfClassWildcards' => [
                'code' => '<?php
                    final class Output {
                        public const OUTPUT_NORMAL = 1;
                        public const OUTPUT_RAW = 2;
                        public const VERBOSITY_QUIET = 16;
                        public const VERBOSITY_DEBUG = 256;
                        public const NAME = "output";

                        /** @param int-mask-of<self::OUTPUT_*> $options */
                        public function oneFamily(int $options): void
                        {
                            /** @psalm-check-type-exact $options = 0|1|2|3 */
                            echo $options;
                        }

                        /** @param int-mask-of<self::OUTPUT_*|self::VERBOSITY_*> $options */
                        public function twoFamilies(int $options): void
                        {
                            /** @psalm-check-type-exact $options = 0|1|2|3|16|17|18|19|256|257|258|259|272|273|274|275 */
                            echo $options;
                        }

                        /** @param int-mask-of<self::OUTPUT_NORMAL|self::VERBOSITY_*> $options */
                        public function aConstantAndAFamily(int $options): void
                        {
                            /** @psalm-check-type-exact $options = 0|1|16|17|256|257|272|273 */
                            echo $options;
                        }
                    }

                    function takes(Output $output): void
                    {
                        $output->twoFamilies(Output::OUTPUT_RAW | Output::VERBOSITY_DEBUG);
                        $output->aConstantAndAFamily(Output::OUTPUT_NORMAL | Output::VERBOSITY_QUIET);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intMaskOfAUnionOfGlobalConstantWildcardAndAConstant' => [
                'code' => '<?php
                    /** @param int-mask-of<(FILTER_FLAG_*)|FILTER_NULL_ON_FAILURE> $options */
                    function takes(int $options): void
                    {
                        echo $options;
                    }

                    takes(FILTER_FLAG_ALLOW_OCTAL | FILTER_NULL_ON_FAILURE);

                    const PB_FLAG_A = 1;
                    const PB_FLAG_B = 2;
                    const PB_OTHER = 4;

                    /** @param int-mask-of<(PB_FLAG_*)|PB_OTHER> $flags */
                    function flags(int $flags): void
                    {
                        /** @psalm-check-type-exact $flags = 0|1|2|3|4|5|6|7 */
                        echo $flags;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intMaskOfWithZero' => [
                'code' => '<?php
                    class FileFlag {
                        public const OPEN = 1;
                        public const MODIFIED = 2;
                        public const NEW = 4;
                    }

                    /** @param int-mask-of<FileFlag::*> $_flags */
                    function takesFlags(int $_flags): void {}

                    takesFlags(0);
                ',
            ],
            'intMaskOfInUnionWithLiteralInt' => [
                'code' => '<?php
                    final class FileFlag {
                        public const OPEN = 1;
                        public const MODIFIED = 2;

                        /** @param int-mask-of<self::*>|-1 $flags */
                        public static function literalLast(int $flags): void {
                            echo $flags;
                        }

                        /** @param -1|int-mask-of<self::*> $flags */
                        public static function literalFirst(int $flags): void {
                            echo $flags;
                        }

                        /** @param int-mask<self::OPEN, self::MODIFIED>|8 $flags */
                        public static function maskLiteralLast(int $flags): void {
                            echo $flags;
                        }

                        /** @param 8|int-mask<self::OPEN, self::MODIFIED> $flags */
                        public static function maskLiteralFirst(int $flags): void {
                            echo $flags;
                        }
                    }

                    FileFlag::literalLast(-1);
                    FileFlag::literalLast(FileFlag::OPEN | FileFlag::MODIFIED);
                    FileFlag::literalFirst(-1);
                    FileFlag::literalFirst(0);
                    FileFlag::maskLiteralLast(8);
                    FileFlag::maskLiteralLast(3);
                    FileFlag::maskLiteralFirst(8);
                    FileFlag::maskLiteralFirst(1);
                ',
            ],
            'intMaskOfInUnionWithIntRangeOrString' => [
                'code' => '<?php
                    final class FileFlag {
                        public const OPEN = 1;
                        public const MODIFIED = 2;

                        /** @param int<10, 20>|int-mask-of<self::*> $flags */
                        public static function orRange(int $flags): void {
                            echo $flags;
                        }

                        /** @param \'all\'|int-mask-of<self::*>|-1 $flags */
                        public static function orLiterals($flags): void {
                            echo $flags;
                        }

                        /** @param int-mask-of<self::*>|int-mask<4, 8> $flags */
                        public static function twoMasks(int $flags): void {
                            echo $flags;
                        }
                    }

                    FileFlag::orRange(15);
                    FileFlag::orRange(3);
                    FileFlag::orLiterals("all");
                    FileFlag::orLiterals(-1);
                    FileFlag::orLiterals(3);
                    FileFlag::twoMasks(12);
                    FileFlag::twoMasks(3);
                ',
            ],
            'emptyStringFirst' => [
                'code' => '<?php
                    /**
                     * @param \'\'|\'a\'|\'b\' $v
                     */
                    function testBad(string $v): void {
                        echo $v;
                    }',
            ],
            'UnnecessaryVarAnnotationSuppress' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    final class Foo{}
                    /**
                     * @param class-string $class
                     */
                    function foo(string $class): Foo {
                        if (!is_subclass_of($class, Foo::class)) {
                            throw new \LogicException();
                        }

                        /**
                         * @psalm-suppress UnnecessaryVarAnnotation
                         * @var Foo $instance
                         */
                        $instance = new $class();

                        return $instance;
                    }',
            ],
            'suppressNonInvariantDocblockPropertyType' => [
                'code' => '<?php
                    class Vendor
                    {
                        /**
                         * @var array
                         */
                        public array $config = [];
                        public function getConfig(): array {return $this->config;}
                    }

                    class A extends Vendor
                    {
                        /**
                         * @var string[]
                         * @psalm-suppress NonInvariantDocblockPropertyType
                         */
                        public array $config = [];
                    }
                    $a = new Vendor();
                    $_b = new A();
                    echo (string)($a->getConfig()[0]??"");',
            ],
            'promotedPropertiesDocumentationEitherForParamOrForProperty' => [
                'code' => '<?php
                    final class UserRole
                    {
                        /** @psalm-param stdClass $id */
                        public function __construct(
                            protected $id,
                            /** @psalm-var stdClass */
                            protected $id2
                        ) {
                        }
                    }

                    new UserRole(new stdClass(), new stdClass());
                    ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertiesDocumentationForPropertyAndSignature' => [
                'code' => '<?php
                    final class A
                    {
                        public function __construct(
                            /**
                             * @var iterable<string>
                             */
                            private iterable $strings,
                        ) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyStaysNullableWhenItsDocblockLeavesNullOut' => [
                'code' => '<?php
                    final class A
                    {
                        public function __construct(
                            /** @var positive-int */
                            public ?int $a,
                            /** @var int */
                            public ?int $b = null,
                        ) {
                        }
                    }

                    $a = new A(null);
                    $_a = $a->a;
                    $_b = $a->b;

                    if ($a->b === null) {
                        echo "null";
                    }',
                'assertions' => [
                    '$_a===' => 'int<1, max>|null',
                    '$_b===' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'globalDocBlock' => [
                'code' => '<?php
                    function f(): string {
                        /** @var string $a */
                        global $a;
                        return $a;
                    }',
            ],
            'globalDocBlockInGlobalScope' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidGlobal
                     * @var string $a
                     */
                    global $a;
                    echo strlen($a);
                ',
            ],
            'multiLineArrayShapeWithComments' => [
                'code' =>
                    <<<EOT
                    <?php
                    /**
                     * @return array { // Array with comments
                     *     // Array with single quoted keys
                     *     'single quote keys': array {           // Single quoted key
                     *         'single_quote_key//1': int,        // Single quoted key with //
                     *         'single_quote_key\'//2': string,   // Single quoted key with ' and //
                     *         'single_quote_key\'//\'3': bool,   // Single quoted key with 2x ' and //
                     *         'single_quote_key"//"4': float,    // Single quoted key with 2x " and //
                     *         'single_quote_key"//\'5': array {  // Single quoted key with ', " and //
                     *             'single_quote_key//5//1': int, // Single quoted key with 2x //
                     *         },
                     *         // 'commented_out_array_element//1': int
                     *         'single_quote_key//no_whitespace':int,//Single quoted key without whitespace
                     *     },
                     *     // Array with double quoted keys
                     *     "double quote keys": array {           // Double quoted key
                     *         "double_quote_key//1": int,        // Double quoted key with //
                     *         "double_quote_key'//2": string,    // Double quoted key with ' and //
                     *         "double_quote_key\"//\"3": bool,   // Double quoted key with 2x ' and //
                     *         "double_quote_key'//'4": float,    // Double quoted key with 2x " and //
                     *         "double_quote_key\"//'5": array {  // Double quoted key with ', " and //
                     *             "double_quote_key//5//1": int, // Double quoted key with 2x //
                     *         },
                     *         // "commented_out_array_element//1": int
                     *         "double_quote_key//no_whitespace":int,//Double quoted key without whitespace
                     *     },
                     * }
                     */
                    function f(): array
                    {
                        return [
                            'single quote keys' => [
                                'single_quote_key//1' => 1,
                                'single_quote_key\'//2' => 'string',
                                'single_quote_key\'//\'3' => true,
                                'single_quote_key"//"4' => 0.1,
                                'single_quote_key"//\'5' => [
                                    'single_quote_key//5//1' => 1,
                                ],
                                'single_quote_key//no_whitespace' => 1
                            ],
                            "double quote keys" => [
                                "double_quote_key//1" => 1,
                                "double_quote_key'//2" => 'string',
                                "double_quote_key\"//\"3" => true,
                                "double_quote_key'//'4" => 0.1,
                                "double_quote_key\"//'5" => [
                                    "double_quote_key//5//1" => 1,
                                ],
                                "double_quote_key//no_whitespace" => 1
                            ],
                        ];
                    }
                    EOT,
            ],
            'validArrayKeyAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type ArrayKeyType array-key
                     */
                    class Bar {}

                    /**
                     * @psalm-import-type ArrayKeyType from Bar
                     * @psalm-type UsesArrayKeyType array<ArrayKeyType, bool>
                     */
                    class Foo {}',
                'assertions' => [],
            ],
            'sinceTagNonPhpVersion' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @since 8.9.9
                         */
                        public function bar() : void {
                        }
                    };',
            ],
            'typesWithSpacesAroundPipeAndAmpersand' => [
                'code' => '<?php
                    final class A {}
                    interface I1 {}
                    interface I2 {}

                    /** @return A |null */
                    function r1() { return null; }

                    /** @psalm-return A  |  null the result | or not */
                    function r2() { return null; }

                    /** @phpstan-return A| null */
                    function r3() { return null; }

                    /** @return I1 &I2 */
                    function r5() { throw new Exception(); }

                    /**
                     * @param A |null $x
                     * @return A|null
                     */
                    function p1($x) { return $x; }

                    /**
                     * @param A  |  null $x the x | or not
                     * @return A|null
                     */
                    function p2($x) { return $x; }

                    /**
                     * @param I1 & I2 $x
                     * @return I1&I2
                     */
                    function p3($x) { return $x; }

                    /**
                     * @param A & $x
                     * @param-out A |null $x
                     */
                    function p4(&$x): void { $x = null; }

                    /**
                     * @template T of A |null
                     * @param T $x
                     * @return T
                     */
                    function t($x) { return $x; }

                    /**
                     * @param mixed $x
                     * @psalm-assert A |null $x
                     */
                    function a($x): void { assert($x === null || $x instanceof A); }

                    $_r1 = r1();
                    $_r2 = r2();
                    $_r3 = r3();
                    $_r5 = r5();
                    $_p1 = p1(null);
                    $_p2 = p2(null);
                    /** @var A |null $_v */
                    $_v = json_decode(\'null\');
                    $_o = new A();
                    p4($_o);
                    $_t = t(null);
                    $_a = json_decode(\'null\');
                    a($_a);',
                'assertions' => [
                    '$_r1' => 'A|null',
                    '$_r2' => 'A|null',
                    '$_r3' => 'A|null',
                    '$_r5' => 'I1&I2',
                    '$_p1' => 'A|null',
                    '$_p2' => 'A|null',
                    '$_v' => 'A|null',
                    '$_o' => 'A|null',
                    '$_t' => 'null',
                    '$_a' => 'A|null',
                ],
            ],
            'spacesInsideATypeKeepItWhole' => [
                'code' => '<?php
                    /** @template T */
                    final class G {}

                    interface R {
                        /** @return G <int> */
                        public function r1();

                        /** @return int [] | null */
                        public function r2();
                    }

                    /**
                     * @param int [] $list the list
                     * @return int[]
                     */
                    function f($list) { return $list; }

                    /** @var R $r */
                    $r = json_decode(\'1\');
                    $_r1 = $r->r1();
                    $_r2 = $r->r2();
                    $_f = f([1]);',
                'assertions' => [
                    '$_r1' => 'G<int>',
                    '$_r2' => 'array<array-key, int>|null',
                    '$_f' => 'array<array-key, int>',
                ],
            ],
            'repeatedSpacedEmptyBracketsKeepEveryDimension' => [
                'code' => '<?php
                    /**
                     * @property int [] [] $p
                     * @method m(): int [ ] [ ]
                     */
                    abstract class R {
                        /** @return int [] [] */
                        abstract public function r();

                        /** @return $this [] [] */
                        abstract public function t();

                        /** @return mixed */
                        public function __get(string $name) {
                            throw new RuntimeException($name);
                        }

                        /** @return mixed */
                        public function __call(string $name, array $args) {
                            throw new RuntimeException($name);
                        }
                    }

                    /**
                     * @param int [] [] $list the list
                     * @return int[][]
                     */
                    function f($list) { return $list; }

                    /**
                     * @param mixed $x
                     * @psalm-assert int [] [] $x
                     */
                    function assertList($x): void {
                        if (!is_array($x)) {
                            throw new RuntimeException();
                        }
                    }

                    /** @var R $r */
                    $r = json_decode(\'1\');
                    $_r = $r->r();
                    $_t = $r->t();
                    $_p = $r->p;
                    $_m = $r->m();
                    $_f = f([[1]]);
                    /** @var string [] [] $_v */
                    $_v = json_decode(\'1\');
                    $_a = json_decode(\'1\');
                    assertList($_a);',
                'assertions' => [
                    '$_r' => 'array<array-key, array<array-key, int>>',
                    '$_t' => 'array<array-key, array<array-key, R>>',
                    '$_p' => 'array<array-key, array<array-key, int>>',
                    '$_m' => 'array<array-key, array<array-key, int>>',
                    '$_f' => 'array<array-key, array<array-key, int>>',
                    '$_v' => 'array<array-key, array<array-key, string>>',
                    '$_a' => 'array<array-key, array<array-key, int>>',
                ],
            ],
            'descriptionsStartingLikeTypeSyntaxStayDescriptions' => [
                'code' => '<?php
                    final class Foo {}

                    interface R {
                        /** @return string <code>$value</code> */
                        public function r1();

                        /** @return string <https://example.org> */
                        public function r2();

                        /** @return int [Optional] */
                        public function r3();

                        /** @return int [optional] the count */
                        public function r4();

                        /** @return Foo <int> the foo */
                        public function r5();

                        /** @return string  ::1 on IPv6 loopback */
                        public function r6();
                    }

                    /** @var string <code>$value</code> as text */
                    $_v = json_decode(\'1\');

                    /** @var callable (PHP 8 only): converts the response to a string */
                    $_c = json_decode(\'1\');

                    /** @var R $r */
                    $r = json_decode(\'1\');
                    $_r1 = $r->r1();
                    $_r2 = $r->r2();
                    $_r3 = $r->r3();
                    $_r4 = $r->r4();
                    $_r5 = $r->r5();
                    $_r6 = $r->r6();',
                'assertions' => [
                    '$_v' => 'string',
                    '$_c' => 'callable[impure]',
                    '$_r1' => 'string',
                    '$_r2' => 'string',
                    '$_r3' => 'int',
                    '$_r4' => 'int',
                    '$_r5' => 'Foo',
                    '$_r6' => 'string',
                ],
            ],
            'spacesAtTheTopLevelOfATypeKeepItWhole' => [
                'code' => '<?php
                    final class Foo {
                        public const BAR = 1;
                        public const BAZ = 2;
                    }

                    interface R {
                        /** @return ? int */
                        public function r1();

                        /** @return Foo :: BAR */
                        public function r2();

                        /** @return Foo:: * */
                        public function r3();

                        /** @return callable (int): void */
                        public function r4();

                        /** @return Closure ( int ) :  string the callback */
                        public function r5();

                        /** @return callable (see the docs) */
                        public function r6();
                    }

                    /**
                     * @param ? string $s
                     * @param callable (int $a, string ...$b): void $cb
                     * @return list{?string, callable(int, string...): void}
                     */
                    function f($s, $cb) { return [$s, $cb]; }

                    /** @var R $r */
                    $r = json_decode(\'1\');
                    $_r1 = $r->r1();
                    $_r2 = $r->r2();
                    $_r3 = $r->r3();
                    $_r4 = $r->r4();
                    $_r5 = $r->r5();
                    $_r6 = $r->r6();
                    $_f = f(null, function (int $a, string ...$b): void {
                        echo $a, implode(\'\', $b);
                    });',
                'assertions' => [
                    '$_r1' => 'int|null',
                    '$_r2' => 'int',
                    '$_r3' => 'int',
                    '$_r4' => 'callable[impure](int):void',
                    '$_r5' => 'Closure[impure](int):string',
                    '$_r6' => 'callable[impure]',
                    '$_f' => 'list{null|string, callable[impure](int, string...):void}',
                ],
            ],
            'htmlTagEndingTheLineOfATypeStartsTheDescription' => [
                'code' => '<?php
                    /** @template T */
                    final class G {}

                    final class Char {
                        /**
                         * @var int <p>
                         * The code point.
                         * </p>
                         */
                        public $code = 1;
                    }

                    interface R {
                        /**
                         * @return int <p>
                         * The code point.
                         * </p>
                         */
                        public function r1();

                        /**
                         * @return Char <p>
                         * A copy.
                         * </p>
                         */
                        public function r2();

                        /**
                         * @return bool <P>
                         * Whether it is a letter.</P>
                         */
                        public function r3();

                        /**
                         * @return int|null <p>
                         * The digit, <p>if any</p>.
                         * </p>
                         */
                        public function r4();

                        /**
                         * @return G <int>
                         * the <b>generic</b> type
                         */
                        public function r5();
                    }

                    /** @var R $r */
                    $r = json_decode(\'1\');
                    $_r1 = $r->r1();
                    $_r2 = $r->r2();
                    $_r3 = $r->r3();
                    $_r4 = $r->r4();
                    $_r5 = $r->r5();
                    $_code = $_r2->code;',
                'assertions' => [
                    '$_r1' => 'int',
                    '$_r2' => 'Char',
                    '$_r3' => 'bool',
                    '$_r4' => 'int|null',
                    '$_r5' => 'G<int>',
                    '$_code' => 'int',
                ],
            ],
            'thisUnionWithSpacesAroundPipe' => [
                'code' => '<?php
                    class T {
                        /** @return $this | null */
                        public function a() { return $this; }

                        /** @return $this |null */
                        public function b() { return null; }

                        /** @param $this | null $x */
                        public function c($x): ?self { return $x; }
                    }

                    $_a = (new T)->a();
                    $_b = (new T)->b();
                    $_c = (new T)->c(null);',
                'assertions' => [
                    '$_a' => 'T|null',
                    '$_b' => 'T|null',
                    '$_c' => 'T|null',
                ],
            ],
            'thisArrayIsAnArrayOfStatic' => [
                'code' => '<?php
                    /**
                     * @property $this[] $magic_items
                     * @method $this[] magicCopies()
                     */
                    class A {
                        /** @var $this[] */
                        public array $items = [];

                        public function __get(string $name): mixed { return null; }

                        public function __call(string $name, array $args): mixed { return null; }

                        /** @return $this[] */
                        public function copies(): array { return [clone $this]; }

                        /** @return $this [] | null */
                        public function maybeCopies(): ?array { return null; }

                        /** @return $this[][] */
                        public function nestedCopies(): array { return [[clone $this]]; }

                        /** @param $this[] $others */
                        public function first(array $others): ?A { return $others[0] ?? null; }
                    }

                    final class B extends A {}

                    $b = new B();
                    $_copies = $b->copies();
                    $_maybe_copies = $b->maybeCopies();
                    $_nested_copies = $b->nestedCopies();
                    $_items = $b->items;
                    $_magic_items = $b->magic_items;
                    $_magic_copies = $b->magicCopies();',
                'assertions' => [
                    '$_copies===' => 'array<array-key, B>',
                    '$_maybe_copies===' => 'array<array-key, B>|null',
                    '$_nested_copies===' => 'array<array-key, array<array-key, B>>',
                    '$_items===' => 'array<array-key, B>',
                    '$_magic_items===' => 'array<array-key, B&static>',
                    '$_magic_copies===' => 'array<array-key, B>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'typesContinuedOnTheNextLine' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /**
                     * @mixin A
                     *     |B
                     */
                    class T {
                        /**
                         * @return $this
                         *     |null
                         */
                        public function a() { return null; }
                    }

                    /**
                     * @return A
                     *     |null
                     */
                    function r() { return null; }

                    /**
                     * @param A|
                     *     null $x
                     * @return A|null
                     */
                    function p($x) { return $x; }

                    /**
                     * @global A
                     *     |null $_g
                     */
                    function g(): ?A { global $_g; return $_g; }

                    /**
                     * @global $this
                     *     |null $_h
                     */
                    function h(): void {}

                    /**
                     * @param A &
                     *     $x
                     */
                    function pr(&$x): A { return $x; }

                    /**
                     * @psalm-type Foo = A
                     *     |null
                     */
                    final class F {
                        /** @return Foo */
                        public static function f() { return null; }
                    }

                    $_a = (new T)->a();
                    $_r = r();
                    $_p = p(null);
                    $_f = F::f();',
                'assertions' => [
                    '$_a' => 'T|null',
                    '$_r' => 'A|null',
                    '$_p' => 'A|null',
                    '$_f' => 'A|null',
                ],
            ],
            'unquotedDollarShapeKeyIsAStringKey' => [
                'code' => '<?php
                    /** @return array<array{image: array{$type: string}}> */
                    function f() { return [["image" => ["\$type" => "x"]]]; }

                    /**
                     * @param int $a
                     * @return array{$a: int}
                     */
                    function g($a) { return ["\$a" => $a]; }

                    $_f = f();
                    $_g = g(1);',
                'assertions' => [
                    '$_f===' => 'array<array-key, array{image: array{\'$type\': string}}>',
                    '$_g===' => 'array{\'$a\': int}',
                ],
            ],
            'phpstanParamWithStarProjectionNextToPsalmParam' => [
                'code' => '<?php
                    /**
                     * @template TFirst
                     * @template TSecond
                     */
                    final class Context {}

                    /**
                     * @psalm-param Context<int, string> $parent
                     * @phpstan-param Context<*, *> $parent
                     */
                    function f(Context $parent): Context {
                        return $parent;
                    }',
            ],
            'paramNameWithTrailingSemicolon' => [
                'code' => '<?php
                    /**
                     * @param list<int> $list;
                     * @return list<int>
                     */
                    function foo(array $list): array {
                        return $list;
                    }',
            ],
            'paramOutNameWithTrailingSemicolon' => [
                'code' => '<?php
                    /**
                     * @param-out non-empty-string $s;
                     */
                    function foo(?string &$s): void {
                        $s = "a";
                    }

                    foo($a);',
                'assertions' => [
                    '$a===' => 'non-empty-string',
                ],
            ],
            'magicPropertyNameWithTrailingSemicolon' => [
                'code' => '<?php
                    /**
                     * @property string $name;
                     */
                    final class A {
                        public function __get(string $name) {
                            return null;
                        }
                    }

                    function foo(A $a): string {
                        return $a->name;
                    }',
            ],
            'globalNameWithTrailingSemicolon' => [
                'code' => '<?php
                    /**
                     * @global int $foo;
                     */
                    function bar(): int {
                        global $foo;

                        return $foo;
                    }',
            ],
            'typeAndVariableLinesOfEachTag' => [
                'code' => '<?php
                    /**
                     * @property int $a
                     * @property-read string &$b
                     */
                    final class A {
                        public function __get(string $name) {
                            return null;
                        }
                    }

                    /**
                     * @param int ...$xs
                     * @return list<int>
                     */
                    function variadic(...$xs): array {
                        return array_values($xs);
                    }

                    /**
                     * @param int &$x
                     * @param-out string $x
                     */
                    function byRef(&$x): int {
                        $old = $x;
                        $x = "a";
                        return $old;
                    }

                    /**
                     * @global float $g
                     */
                    function readGlobal(): float {
                        global $g;
                        return $g;
                    }

                    $o = new A();
                    $pa = $o->a;
                    $pb = $o->b;
                    $xs = variadic(1, 2);
                    $r = 1;
                    $old = byRef($r);',
                'assertions' => [
                    '$pa===' => 'int',
                    '$pb===' => 'string',
                    '$xs===' => 'list<int>',
                    '$r===' => 'string',
                    '$old===' => 'int',
                ],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'fileLevelVarDocblockBeforeAUseStatement' => [
                'code' => '<?php
                    /**
                     * @var string $foo
                     * @var int $count
                     */

                    use stdClass;
                    use Exception as E;

                    echo strlen($foo) + $count;
                    echo get_class(new stdClass());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'globalInAFileDocumentingItsThisIsAnIncludedTemplate' => [
                'code' => '<?php
                    /**
                     * @var stdClass $this
                     */

                    /** @var string $title */
                    global $title;

                    echo strlen($title);',
            ],
            'keyOfAndValueOfOfImportedTypeAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type ATTRIBUTES=array{a: int, b: string}
                     */
                    class Foo {}

                    /**
                     * @psalm-import-type ATTRIBUTES from Foo as ATTRS
                     */
                    class Bar {
                        /** @return key-of<ATTRS> */
                        public static function key() {
                            return "a";
                        }

                        /** @return value-of<ATTRS> */
                        public static function value() {
                            return 1;
                        }
                    }

                    $key = Bar::key();
                    $value = Bar::value();
                    echo $key, $value;',
                'assertions' => [
                    '$key===' => "'a'|'b'",
                    '$value===' => 'int|string',
                ],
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
            'nonEmptyMixedParamDoesNotTakeNull' => [
                'code' => '<?php
                    /** @param non-empty-mixed $x */
                    function nem($x): void {
                        echo json_encode($x);
                    }

                    nem(null);',
                'error_message' => 'NullArgument',
            ],
            'nonEmptyMixedParamDoesNotTakeFalse' => [
                'code' => '<?php
                    /** @param non-empty-mixed $x */
                    function nem($x): void {
                        echo json_encode($x);
                    }

                    nem(false);',
                'error_message' => 'InvalidArgument',
            ],
            'nonEmptyMixedParamMayNotTakeZeroOrAnEmptyArray' => [
                'code' => '<?php
                    /** @param non-empty-mixed $x */
                    function nem($x): void {
                        echo json_encode($x);
                    }

                    nem([]);',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'nonEmptyMixedReturnDoesNotTakeNull' => [
                'code' => '<?php
                    /** @return non-empty-mixed */
                    function r() {
                        return null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'invalidArrayKeyTypeIsShownWhole' => [
                'code' => '<?php
                    /**
                     * @param array<list<int>, string> $a
                     */
                    function foo(array $a): void {}',
                'error_message' => 'Invalid array key type list<int> in docblock for foo',
            ],
            'duplicatedCallableParamTagsAreStillReported' => [
                'code' => '<?php
                    /**
                     * @param callable(int $x): void $a
                     * @param callable(int $x): void $a
                     */
                    function dup(callable $a): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:6:21 - Found duplicated @param or prefixed @param tag in docblock for dup',
            ],
            'duplicatedParamTagsOfAVariadicParamAreReported' => [
                'code' => '<?php
                    /**
                     * @param int $a
                     * @param int ...$a
                     */
                    function dupVariadic(int ...$a): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:6:21 - Found duplicated @param or prefixed @param tag in docblock for dupVariadic',
            ],
            'methodParameterWithAnUnclosedGenericIsUnterminated' => [
                'code' => '<?php
                    /**
                     * @method void bad(int|array<int $x)
                     */
                    final class M {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:33 - bad(int|array<int $x) is not a valid method: Unterminated bracket',
            ],
            'methodParameterWithATrailingCommaInAnEncapsulatedGenericIsUnterminated' => [
                'code' => '<?php
                    /**
                     * @method void bad((int|array<int,) $x)
                     */
                    final class M {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:33 - bad((int|array<int,) $x) is not a valid method: Unterminated bracket',
            ],
            'methodParameterWithATrailingCommaInACallableGenericIsUnterminated' => [
                'code' => '<?php
                    /**
                     * @method void bad(callable(array<int,):void $cb)
                     */
                    final class M {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:33 - bad(callable(array<int,):void $cb) is not a valid method: Unterminated bracket',
            ],
            'unparsableMethodParamTypeIsReportedWithTheExceptionMessageOnly' => [
                'code' => '<?php
                    /** @method void edge1(int<5, 3> $x) */
                    final class E1 {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:33 - Badly-formatted @method string edge1(int<5,3> $x) - Min bound can\'t be greater than max bound, int<5, 3> given in docblock for E1',
            ],
            'returnTypeEndingInACommaInsideABracketIsUnterminated' => [
                'code' => '<?php
                    /** @return array<int, string, */
                    function unterminated(): array {
                        return [];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:21 - Unterminated bracket in docblock for unterminated',
            ],
            'returnTypeUnionWithAnUnterminatedBracketIsInvalid' => [
                'code' => '<?php
                    /** @return int|array<int */
                    function unterminated(): int|array {
                        return 1;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:21 - Unterminated bracket in docblock for unterminated',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'returnTypeNullableWithAnUnterminatedBracketIsInvalid' => [
                'code' => '<?php
                    /** @return ?array{a: int */
                    function unterminated(): ?array {
                        return null;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:21 - Unterminated bracket in docblock for unterminated',
            ],
            'extendsTypeEndingInACommaInsideABracketIsUnterminated' => [
                'code' => '<?php
                    /** @template T */
                    class Base {}
                    /** @extends Base<int, */
                    final class Child extends Base {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:21 - Unterminated bracket in docblock for Child',
            ],
            'useTypeEndingInACommaInsideABracketIsUnterminated' => [
                'code' => '<?php
                    /** @template T */
                    trait Tr {}
                    final class User {
                        /** @use Tr<int, */
                        use Tr;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:6:25 - Unterminated bracket in docblock for User',
            ],
            'varTypeEndingInACommaInsideABracketIsUnterminated' => [
                'code' => '<?php
                    class A {
                        /** @var array{a: int, */
                        public $v = [];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:25 - array{a: int, is not a valid type',
            ],
            'paramTypeEndingInACommaInsideABracketIsUnterminated' => [
                'code' => '<?php
                    /** @param array{a: int, $x */
                    function unterminated(array $x): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:21',
            ],
            'suppressDocblockInFrontOfAnArgumentDoesNotCoverTheNextArgumentCheck' => [
                'code' => <<<'PHP'
                    <?php
                    function take(int $i, int $j): void {
                        echo $i, $j;
                    }

                    function f(mixed $m, mixed $n): void {
                        take(/** @psalm-suppress MixedArgument */ $m, $n);
                    }
                    PHP,
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:51 - Argument 2 of take cannot be mixed',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'suppressDocblockInFrontOfAnArgumentOnlyCoversThatArgument' => [
                'code' => '<?php
                    /**
                     * @psalm-mutation-free
                     */
                    function describe(): void {
                        echo sprintf(
                            "%d %d",
                            /** @psalm-suppress ImpureFunctionCall */
                            preg_last_error(),
                            preg_last_error(),
                        );
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:29',
            ],
            'unusedSuppressDocblockInFrontOfAnArgument' => [
                'code' => '<?php
                    function describe(): void {
                        echo strlen(
                            /** @psalm-suppress ImpureFunctionCall */
                            "text",
                        );
                    }',
                'error_message' => 'UnusedPsalmSuppress',
            ],
            'scalarKeywordTypeWithGenericParamsInNamespace' => [
                'code' => '<?php
                    namespace N;

                    /** @param non-empty-scalar<int> $a */
                    function f($a): void {
                        echo gettype($a);
                    }',
                'error_message' => 'Cannot create generic object with reserved word',
            ],
            'hyphenatedNameWithGenericParamsInsideGenericType' => [
                'code' => '<?php
                    /** @return list<has-array-key<int>> */
                    function f(): array {
                        return [];
                    }',
                'error_message' => 'Unrecognized type has-array-key',
            ],
            'spaceInsideTypeName' => [
                'code' => '<?php
                    /**
                     * @return array<s t r i n g>
                     */
                    function f() {
                        return ["hello"];
                    }',
                'error_message' => 'Unexpected space after s, in a type name',
            ],
            'missingCommaBetweenGenericParams' => [
                'code' => '<?php
                    /**
                     * @return array<int string>
                     */
                    function f() {
                        return [];
                    }',
                'error_message' => 'Unexpected space after int, in a type name',
            ],
            'missingCommaInAShape' => [
                'code' => '<?php
                    /**
                     * @param array{a: int string} $a
                     */
                    function f(array $a): void {}',
                'error_message' => 'Unexpected space after int, in a type name',
            ],
            'missingCommaInACallableSignature' => [
                'code' => '<?php
                    /**
                     * @param callable(int string): void $a
                     */
                    function f(callable $a): void {}',
                'error_message' => 'Unexpected space after int, in a type name',
            ],
            'spaceInsideNamespacedTypeName' => [
                'code' => '<?php
                    /**
                     * @param array<Foo\\Bar Baz> $a
                     */
                    function f(array $a): void {}',
                'error_message' => 'Unexpected space after Foo\\Bar, in a type name',
            ],
            'missingCommaBeforeAnInlineTag' => [
                'code' => '<?php
                    /**
                     * @return array<int string> {@see g()}
                     */
                    function f() {
                        return [];
                    }',
                'error_message' => 'Unexpected space after int, in a type name',
            ],
            'intMaskOfAConstantImportedWithUseConstIsNotTheGlobalOne' => [
                'code' => '<?php
                    namespace Bar {
                        const E_ERROR = 4;
                    }

                    namespace Foo {
                        use const Bar\E_ERROR;

                        /** @param int-mask<E_ERROR> $y */
                        function f(int $y): void {
                            echo $y;
                        }

                        f(1);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:27 - '
                    . 'Argument 1 of Foo\f expects 0|4, but 1 provided',
            ],
            'intMaskOfClassWildcardMatchingAnEnumConstantStillChecksTheArgument' => [
                'code' => '<?php
                    enum E { case X; }

                    final class A {
                        public const F_ONE = 1;
                        public const F_TWO = 2;
                        public const F_ENUM = E::X;

                        /** @param int-mask-of<self::F_*> $a */
                        public static function a(int $a): void {
                            echo $a;
                        }
                    }

                    A::a(1234);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'intMaskOfClassWildcardMatchingAnArrayConstantStillChecksTheArgument' => [
                'code' => '<?php
                    final class A {
                        public const F_ONE = 1;
                        public const F_TWO = 2;
                        public const F_LIST = [];

                        /** @param int-mask-of<self::F_*> $a */
                        public static function a(int $a): void {
                            echo $a;
                        }
                    }

                    A::a(1234);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'intMaskOfInUnionWithLiteralIntStillChecksTheArgument' => [
                'code' => '<?php
                    final class FileFlag {
                        public const OPEN = 1;
                        public const MODIFIED = 2;

                        /** @param int-mask-of<self::*>|-1 $flags */
                        public static function a(int $flags): void {
                            echo $flags;
                        }
                    }

                    FileFlag::a(-2);',
                'error_message' => 'InvalidArgument',
            ],
            'intMaskOfAUnionOfClassWildcardsStillChecksTheArgument' => [
                'code' => '<?php
                    final class Output {
                        public const OUTPUT_NORMAL = 1;
                        public const VERBOSITY_QUIET = 16;
                    }

                    /** @param int-mask-of<Output::OUTPUT_*|Output::VERBOSITY_*> $options */
                    function takes(int $options): void {
                        echo $options;
                    }

                    takes(2);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:27 - '
                    . 'Argument 1 of takes expects 0|1|16|17, but 2 provided',
            ],
            'intMaskOfAUnionOfAWildcardAndANonConstantIsStillRejected' => [
                'code' => '<?php
                    final class Output {
                        public const OUTPUT_NORMAL = 1;
                    }

                    /** @param int-mask-of<Output::OUTPUT_*|string> $options */
                    function takes(int $options): void {
                        echo $options;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'intMaskOfAUnionOfAGlobalConstantWildcardThatMatchesNothingIsReported' => [
                'code' => '<?php
                    const PB_FOUR = 4;

                    /** @param int-mask-of<(NOPE_*)|PB_FOUR> $options */
                    function takes(int $options): void {
                        echo $options;
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
            ],
            'intMaskOfAUnionOfAGlobalConstantWildcardThatMatchesOnlyStringsIsReported' => [
                'code' => '<?php
                    const PB_STR_ONE = "a";
                    const PB_STR_TWO = "b";
                    const PB_FOUR = 4;

                    /** @param int-mask-of<(PB_STR_*)|PB_FOUR> $options */
                    function takes(int $options): void {
                        echo $options;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32',
            ],
            'intMaskOfClassWildcardMatchingAStringConstantStillChecksTheArgument' => [
                'code' => '<?php
                    final class FileFlag {
                        public const OPEN = 1;
                        public const MODIFIED = 2;
                        public const NEW = 4;
                        public const MISTAKE = "string";
                    }

                    /** @param int-mask-of<FileFlag::*> $flags */
                    function takesFlags(int $flags): void {
                        echo $flags;
                    }

                    takesFlags(1234);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:32 - '
                    . 'Argument 1 of takesFlags expects 0|1|2|3|4|5|6|7, but 1234 provided',
            ],
            'intMaskOfANonIntegerConstantOfTheNamespace' => [
                'code' => '<?php
                    namespace Foo;

                    const NAME = "x";

                    /** @param int-mask<NAME> $flags */
                    function takesFlags(int $flags): void {
                        echo $flags;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'intMaskOfNonIntegerGlobalConstantInNamespace' => [
                'code' => '<?php
                    namespace Abc;

                    /** @param int-mask<PHP_VERSION> $flags */
                    function takesFlags(int $flags): void {
                        echo $flags;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'shapeKeyOfANonLiteralConstant' => [
                'code' => '<?php
                    namespace App;

                    final class Field {
                        public const RATIO = 1.5;
                    }

                    /** @param array{Field::RATIO: int} $a */
                    function read(array $a): void {
                        echo $a[0];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32 - '
                    . 'Class constant App\\Field::RATIO must be a single int or string literal to be a shape key',
            ],
            'shapeKeyOfSelfConstantInATraitPropertyIsCheckedForEachClass' => [
                'code' => '<?php
                    namespace App;

                    trait HasRow {
                        /** @var array{self::KEY: int} */
                        public array $row = ["k" => 1];
                    }

                    final class Good {
                        use HasRow;

                        public const KEY = "k";
                    }

                    final class Bad {
                        use HasRow;

                        public const KEY = 1.5;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:34 - '
                    . 'Class constant App\\Bad::KEY must be a single int or string literal to be a shape key',
            ],
            'shapeKeysGivenTwiceBySelfConstantAndALiteral' => [
                'code' => '<?php
                    namespace App;

                    final class Field {
                        public const ID = "id";

                        /** @param array{self::ID: int, id: string} $a */
                        public function read(array $a): void {
                            echo $a["id"];
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36 - '
                    . 'Duplicate key id detected',
            ],
            'shapeKeyOfAClassConstantInAListShape' => [
                'code' => '<?php
                    namespace App;

                    final class Field {
                        public const FIRST = 0;
                    }

                    /** @param list{Field::FIRST: int} $a */
                    function read(array $a): void {
                        echo $a[0];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32 - '
                    . 'A list shape cannot describe a non-list',
            ],
            'shapeKeyOfAClassConstantWildcard' => [
                'code' => '<?php
                    namespace App;

                    final class Field {
                        public const ID = "id";
                    }

                    /** @param array{Field::*: int} $a */
                    function read(array $a): void {
                        echo $a["id"];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32 - '
                    . 'Invalid array shape key App\\Field::*, a class constant key must name a single constant',
            ],
            'shapeKeyConstantDoesNotMatchTheReturnedArray' => [
                'code' => '<?php
                    namespace App;

                    final class Field {
                        public const ID = "id";
                    }

                    /** @return array{Field::ID: int} */
                    function make(): array {
                        return ["id" => "x"];
                    }',
                'error_message' => 'declared return type \'array{id: int}\' for App\\make',
            ],
            'doubledSeparatorInANumberLiteral' => [
                'code' => '<?php
                    /** @return 1__000 */
                    function returnsNumber(): int {
                        return 1000;
                    }',
                'error_message' => "Invalid type '1__000' in docblock for returnsNumber",
            ],
            'hexadecimalLiteralOutOfTheIntRange' => [
                'code' => '<?php
                    /** @return 0x8000000000000000 */
                    function returnsNumber(): float {
                        return 1.0;
                    }',
                'error_message' => "Invalid type '0x8000000000000000' in docblock for returnsNumber",
            ],
            'unrecognisedPsalmAnnotationOnTraitUse' => [
                'code' => '<?php
                    trait T {}

                    class A {
                        /** @psalm-foo */
                        use T;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'unrecognisedPsalmAnnotationOnGlobalConst' => [
                'code' => '<?php
                    /** @psalm-foo */
                    const X = 1;',
                'error_message' => 'InvalidDocblock',
            ],
            'unrecognisedPsalmAnnotationOnDeprecatedNamespacedConst' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @deprecated
                     * @psalm-foo
                     */
                    const X = 1;',
                'error_message' => 'InvalidDocblock',
            ],
            'intMaskOfAPartiallyQualifiedConstantDoesNotFallBackToTheGlobalOne' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @param int-mask<Sub\\E_ERROR> $y
                     */
                    function takesMask(int $y): void {
                        echo $y;
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'intMaskOfAQualifiedConstantDoesNotFallBackToTheGlobalOne' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @param int-mask<\\Foo\\E_ERROR> $y
                     */
                    function takesMask(int $y): void {
                        echo $y;
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'intMaskOfAnUndefinedConstantFromANamespace' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @param int-mask<NOT_A_CONSTANT> $y
                     */
                    function takesMask(int $y): void {
                        echo $y;
                    }',
                'error_message' => 'UndefinedConstant',
            ],
            'undefinedConstantInIntMaskOfAClassTemplateBound' => [
                'code' => '<?php
                    namespace Foo;

                    /** @template T of int-mask<NOT_A_CONSTANT> */
                    final class Box {}',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:',
            ],
            'undefinedConstantInIntMaskOfAFunctionTemplateBound' => [
                'code' => '<?php
                    namespace Foo;

                    /** @template T of int-mask<NOT_A_CONSTANT> */
                    function f(): void {}',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:',
            ],
            'undefinedConstantInIntMaskOfAnAssertion' => [
                'code' => '<?php
                    namespace Foo;

                    /** @psalm-assert int-mask<NOT_A_CONSTANT> $x */
                    function check(int $x): void {
                        echo $x;
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:',
            ],
            'undefinedConstantInIntMaskOfAFunctionParamOut' => [
                'code' => '<?php
                    namespace Foo;

                    /** @param-out int-mask<NOT_A_CONSTANT> $x */
                    function fill(?int &$x): void {
                        $x = 0;
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:',
                'error_levels' => ['ReferenceConstraintViolation'],
            ],
            'undefinedConstantInIntMaskOfAMethodParamOut' => [
                'code' => '<?php
                    namespace Foo;

                    interface Filler {
                        /** @param-out int-mask<NOT_A_CONSTANT> $x */
                        public function fill(?int &$x): void;
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:',
            ],
            'undefinedConstantInIntMaskOfAnInterfaceProperty' => [
                'code' => '<?php
                    namespace Foo;

                    interface HasFlags {
                        /** @var int-mask<NOT_A_CONSTANT> */
                        public int $flags { get; }
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'undefinedConstantBesideDefinedOnesInIntMaskOfATemplateBound' => [
                'code' => '<?php
                    namespace Foo;

                    const FLAG = 1;

                    /** @template T of int-mask<FLAG, E_ERROR, NOT_A_CONSTANT> */
                    final class Box {}',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:',
            ],
            'undefinedConstantInNestedIntMaskOfAParamOut' => [
                'code' => '<?php
                    namespace Foo;

                    interface Filler {
                        /** @param-out list<string|int-mask<1, NOT_A_CONSTANT>>|null $x */
                        public function fill(?array &$x): void;
                    }',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:',
            ],
            'nonIntegerConstantInIntMaskOfATemplateBound' => [
                'code' => '<?php
                    namespace Foo;

                    const NAME = "a";

                    /** @template T of int-mask<NAME> */
                    final class Box {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:',
            ],
            'removedSelfAccessingCallableWithParamsIsInvalid' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param self-accessing-callable(): int $f */
                    function f(callable $f): void {}
                    PHP,
                'error_message' => 'InvalidDocblock',
            ],
            'removedSelfMutatingCallableWithParamsIsInvalid' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param self-mutating-callable(): int $f */
                    function f(callable $f): void {}
                    PHP,
                'error_message' => 'InvalidDocblock',
            ],
            'removedSelfAccessingClosureWithParamsIsInvalid' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param self-accessing-Closure(): int $f */
                    function f(callable $f): void {}
                    PHP,
                'error_message' => 'InvalidDocblock',
            ],
            'removedSelfMutatingClosureWithParamsIsInvalid' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param self-mutating-Closure(): int $f */
                    function f(callable $f): void {}
                    PHP,
                'error_message' => 'InvalidDocblock',
            ],
            'unrecognisedPsalmTagOnMethod' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        /** @psalm-foo */
                        public function m(): void {}
                    }
                    PHP,
                'error_message' => 'Unrecognised annotation @psalm-foo',
            ],
            'unrecognisedPsalmTagOnStatement' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-foo */
                    echo "a";
                    PHP,
                'error_message' => 'Unrecognised annotation @psalm-foo',
            ],
            'psalmVarWithTooManyTemplateParamsOnProperty' => [
                'code' => '<?php
                    class Foo {}

                    class Bar {
                        /**
                         * @var Foo|null
                         * @psalm-var Foo<string>|null
                         */
                        private ?Foo $foo = null;
                    }',
                'error_message' => 'TooManyTemplateParams',
            ],
            'varWithTooManyTemplateParamsOnConstant' => [
                'code' => '<?php
                    class Foo {}

                    class Bar {
                        /** @var Foo<string>|null */
                        public const ?Foo FOO = null;
                    }',
                'error_message' => 'TooManyTemplateParams',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'invalidParamDefaultStillReportedForAnotherFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidParamDefault
                     */
                    function foo(int $a = "x"): void {
                        echo $a;
                    }

                    function bar(int $b = "x"): void {
                        echo $b;
                    }',
                'error_message' => 'InvalidParamDefault - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34',
            ],
            'callableParamDefaultStillReportedForAnotherFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidParamDefault
                     */
                    function foo(?callable $_a = "strlen"): void {}

                    function bar(?callable $_b = "strlen"): void {}',
                'error_message' => 'InvalidParamDefault - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:34',
            ],
            'varDocblockClassWithWrongCasingIsReportedInTheDocblock' => [
                'code' => '<?php
                    class FooBar {}

                    /** @var Foobar $obj */

                    echo "x";',
                'error_message' => 'InvalidClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:30',
            ],
            'varDocblockUndefinedClassIsReportedInTheDocblock' => [
                'code' => '<?php
                    /** @var Foobar $obj */
                    $obj = getenv("x");',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:30',
            ],
            'globalDocblockClassWithWrongCasing' => [
                'code' => '<?php
                    /**
                     * @global throwable $bar
                     */
                    function foo(): void {
                        global $bar;
                    }',
                'error_message' => 'InvalidClass',
            ],
            'globalWithoutName' => [
                'code' => '<?php
                    /**
                     * @global int
                     */
                    function f(): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:21 - Badly-formatted @global in docblock for f',
            ],
            'argumentOfACapitalizedScalarNameIsChecked' => [
                'code' => '<?php
                    /** @param Integer $a */
                    function f($a): void {
                        echo $a;
                    }

                    f("x");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:23 - Argument 1 of f expects int, but \'x\' provided',
            ],
            'fullyQualifiedCapitalizedScalarNameIsAClass' => [
                'code' => '<?php
                    namespace App;

                    /** @param \Boolean $b */
                    function f($b): void {}',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Docblock-defined class, interface or enum named Boolean does not exist',
            ],
            'importedCapitalizedScalarNameIsAClass' => [
                'code' => '<?php
                    namespace App;

                    use Foo\Integer;

                    /** @param Integer $a */
                    function f($a): void {}',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32 - Docblock-defined class, interface or enum named Foo\Integer does not exist',
            ],
            'capitalizedScalarNameOfAnImportedConstantIsTheConstant' => [
                'code' => '<?php
                    namespace Foo {
                        const Integer = "x";
                    }

                    namespace App {
                        use const Foo\Integer;

                        /** @param Integer $a */
                        function f($a): int {
                            return $a;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:36',
            ],
            'capitalizedIntKeyNameOfAnImportedConstantIsTheConstant' => [
                'code' => '<?php
                    namespace Foo {
                        const Integer = "x";
                    }

                    namespace App {
                        use const Foo\Integer;

                        /** @param array<Integer, bool> $a */
                        function f(array $a): void {}
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36 - Invalid array key type App\Integer',
            ],
            'argumentOfNumberIsChecked' => [
                'code' => '<?php
                    /** @param number $a */
                    function f($a): void {
                        echo $a;
                    }

                    f(1);
                    f("x");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:23 - Argument 1 of f expects float|int, but \'x\' provided',
            ],
            'argumentOfCallbackIsChecked' => [
                'code' => '<?php
                    /** @param callback $a */
                    function f($a): void {
                        echo is_string($a) ? $a : "";
                    }

                    f("strlen");
                    f(1);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:23 - Argument 1 of f expects callable[impure], but 1 provided',
            ],
            'numberIsNotAnArrayKey' => [
                'code' => '<?php
                    /** @param array<number, string> $a */
                    function f(array $a): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - Invalid array key type number in docblock for f',
            ],
            'negatedAssertionOfNumber' => [
                'code' => '<?php
                    /** @psalm-assert !number $v */
                    function notNumber(mixed $v): void {
                        if (is_int($v) || is_float($v)) {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:30 - Docblock assertions cannot have a prefix before number, which is a union',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'negatedConditionalAssertionOfNumber' => [
                'code' => '<?php
                    namespace App;

                    /** @psalm-assert-if-true !Number $v */
                    function isNotNumber(mixed $v): bool {
                        return !is_int($v) && !is_float($v);
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:30 - Docblock assertions cannot have a prefix before Number, which is a union',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'fullyQualifiedNumberIsAClass' => [
                'code' => '<?php
                    namespace App;

                    /** @param \number $n */
                    function f($n): void {}',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - Docblock-defined class, interface or enum named number does not exist',
            ],
            'importedCallbackIsAClass' => [
                'code' => '<?php
                    namespace App;

                    use Foo\Callback;

                    /** @param Callback $c */
                    function f($c): void {}',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32 - Docblock-defined class, interface or enum named Foo\Callback does not exist',
            ],
            'nativeNumberIsAClass' => [
                'code' => '<?php
                    function f(number $n): void {}',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - Class, interface or enum named number does not exist',
            ],
            'nativeCallbackIsAClass' => [
                'code' => '<?php
                    function f(callback $c): void {}',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - Class, interface or enum named callback does not exist',
            ],
            'globalDocblockUndefinedClass' => [
                'code' => '<?php
                    /**
                     * @global thahjhbe $bar
                     */
                    function foo(): void {
                        global $bar;
                    }',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'globalDocblockUndefinedClassAfterAValidGlobal' => [
                'code' => '<?php
                    /**
                     * @global Exception $bar
                     * @global thahjhbe $baz
                     */
                    function foo(): void {
                        global $bar, $baz;
                    }',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'invalidTypeInPromotedPropertyDocblock' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(
                            /** @var array<int,, string> */
                            public array $bar,
                        ) {}
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'misplacedVariableInPromotedPropertyDocblock' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(
                            /** @var $bar string[] */
                            public array $bar,
                        ) {}
                    }',
                'error_message' => 'MissingDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29 - Misplaced variable in docblock for Foo::__construct',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invalidClassMethodReturn' => [
                'code' => '<?php
                    class C {
                        /**
                         * @return $thus
                         */
                        public function barBar() {
                            return $this;
                        }
                    }',
                'error_message' => 'MissingDocblockType',
            ],
            'variableArrayReturnIsAMisplacedVariable' => [
                'code' => '<?php
                    class C {
                        /** @return $thisItems[] */
                        public function items(): array {
                            return [];
                        }
                    }',
                'error_message' => 'MissingDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - Misplaced variable',
            ],
            'thisConstantReturnIsInvalid' => [
                'code' => '<?php
                    class C {
                        public const BAR = 1;

                        /** @return $this::BAR */
                        public function bar(): int {
                            return static::BAR;
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:25 - Use static::BAR instead of $this::BAR',
            ],
            'thisConstantInAListIsInvalid' => [
                'code' => '<?php
                    class C {
                        public const BAR = 1;

                        /** @return list<$this::BAR> */
                        public function bars(): array {
                            return [static::BAR];
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:25 - Use static::BAR instead of $this::BAR',
            ],
            'thisClassInAListIsInvalid' => [
                'code' => '<?php
                    class C {
                        /** @var list<$this::class> */
                        public array $classes = [];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - list<$this::class> is not a valid type (Use static::class instead of $this::class',
            ],
            'invalidArrayKeyType' => [
                'code' => '<?php
                    /**
                     * @param array<float, string> $arg
                     * @return void
                     */
                    function foo($arg) {}',
                'error_message' => 'InvalidDocblock',
            ],
            'invalidClassMethodReturnBrackets' => [
                'code' => '<?php
                    class C {
                        /**
                         * @return []
                         */
                        public static function barBar() {
                            return [];
                        }
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'invalidInterfaceMethodReturn' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @return $thus
                         */
                        public static function barBar();
                    }',
                'error_message' => 'MissingDocblockType',
            ],
            'invalidInterfaceMethodReturnBrackets' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @return []
                         */
                        public static function barBar();
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'invalidPropertyBrackets' => [
                'code' => '<?php
                    class A {
                        /**
                         * @var []
                         */
                        public $bar;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'unknownPsalmTagOnProperty' => [
                'code' => '<?php
                    class A {
                        /**
                         * @var string
                         * @psalm-supress PropertyNotSetInConstructor
                         */
                        public $bar = "";
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'unknownPsalmTagOnClassConstant' => [
                'code' => '<?php
                    class A {
                        /**
                         * @var int
                         * @psalm-supress PropertyNotSetInConstructor
                         */
                        public const BAR = 1;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'invalidReturnClassWithComma' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @return 1,
                         */
                        public static function barBar();
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'returnClassWithComma' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @return a,
                         */
                        public static function barBar();
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'missingParamType' => [
                'code' => '<?php
                    /**
                     * @param string $bar
                     */
                    function fooBar(): void {
                    }

                    fooBar("hello");',
                'error_message' => 'TooManyArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:21 - Too many arguments for fooBar '
                    . '- expecting 0 but saw 1',
            ],
            'missingParamVar' => [
                'code' => '<?php
                    /**
                     * @param string
                     */
                    function fooBar(): void {
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:21 - Badly-formatted @param',
            ],
            'returnInBraces' => [
                'code' => '<?php
                    /**
                     * @return {array}
                     */
                    function fooBar(): array {
                        return [];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:21 - Badly-formatted @return',
            ],
            'invalidSlashWithString' => [
                'code' => '<?php
                    /**
                     * @return \?string
                     */
                    function foo() {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'missingReturnTypeWithBadDocblock' => [
                'code' => '<?php
                    /**
                     * @return [bad]
                     */
                    function fooBar() {
                    }',
                'error_message' => 'MissingReturnType',
                'error_levels' => ['InvalidDocblock'],
            ],
            'invalidDocblockReturn' => [
                'code' => '<?php
                    /**
                     * @return string
                     */
                    function fooFoo(): int {
                        return 5;
                    }',
                'error_message' => 'MismatchingDocblockReturnType',
            ],
            'intParamTypeDefinedInParent' => [
                'code' => '<?php
                    class A {
                        public function foo(int $a): void {}
                    }

                    class B extends A {
                        public function foo($a): void {}
                    }',
                'error_message' => 'MissingParamType',
            ],
            'psalmInvalidVar' => [
                'code' => '<?php
                    class A
                    {
                        /** @psalm-var array<int, string> */
                        public $foo = [];

                        public function updateFoo(): void {
                            $this->foo["boof"] = "hello";
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'incorrectDocblockOrder' => [
                'code' => '<?php
                    class MyClass {
                        /**
                         * Comment
                         * @var $fooPropTypo string
                         */
                        public $fooProp = "/tmp/file.txt";
                    }',
                'error_message' => 'MissingDocblockType',
            ],
            'badlyFormattedVar' => [
                'code' => '<?php
                    /**
                     * @return string[]
                     */
                    function returns_strings() {
                        /** @var array(string) $result */
                        $result = ["example"];
                        return $result;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'badlyWrittenVar' => [
                'code' => '<?php
                    /** @param mixed $x */
                    function myvalue($x): void {
                        /** @var $myVar MyNS\OtherClass */
                        $myVar = $x->conn()->method();
                        $myVar->otherMethod();
                    }',
                'error_message' => 'MissingDocblockType',
            ],
            'foreachVarCommentOfOtherVariableIsUnnecessary' => [
                'code' => '<?php
                    function f(string $a): void {
                        /** @var string $a */
                        foreach ([1] as $_) {
                            echo $a;
                        }
                    }',
                'error_message' => 'UnnecessaryVarAnnotation',
            ],
            'foreachInvalidVarCommentIsReportedWhenTheLoopIsNotAnalyzed' => [
                'code' => '<?php
                    function f(): void {
                        $a = 1;
                        /**
                         * @var array< $a
                         * @psalm-suppress NullIterator
                         */
                        foreach (null as $_) {}
                        echo $a;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'foreachVarCommentOfOtherVariableIsADocblockType' => [
                'code' => '<?php
                    function f(): void {
                        $x = rand(0, 1) ? "a" : 1;
                        /** @var string $x */
                        foreach ($x === null ? [] : [1] as $_) {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'dontOverrideSameType' => [
                'code' => '<?php
                    class A {
                        /** @return ?int */
                        public function foo(): ?int {
                            if (rand(0, 1)) return 5;
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'alwaysCheckReturnType' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @return A
                     * @psalm-suppress MismatchingDocblockReturnType
                     */
                    function foo(): B {
                        return new A;
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'preventBadBoolean' => [
                'code' => '<?php
                    function foo(): boolean {
                        return true;
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'undefinedDocblockClassCall' => [
                'code' => '<?php
                    class B {
                        /**
                         * @return A
                         * @psalm-suppress UndefinedDocblockClass
                         * @psalm-suppress InvalidReturnStatement
                         * @psalm-suppress InvalidReturnType
                         */
                        public function foo() {
                            return new stdClass();
                        }

                        public function bar() {
                            $this->foo()->bar();
                        }
                    }
                    ',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'invalidTaintEscapeAnnotation' => [
                'code' => '<?php
                    /**
                     * @psalm-taint-escape
                     */
                    function takesInt(int $i): int {
                        return $i;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'noPhpStormAnnotationsThankYou' => [
                'code' => '<?php
                    /** @param ArrayIterator|string[] $i */
                    function takesArrayIteratorOfString(ArrayIterator $i): void {}',
                'error_message' => 'MismatchingDocblockParamType',
            ],
            'mismatchingDocblockParamTypeShowsExactType' => [
                'code' => '<?php
                    /** @param numeric-string $a */
                    function f(int $a): void {
                        echo $a;
                    }',
                'error_message' => 'MismatchingDocblockParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32'
                    . ' - Parameter $a has wrong type \'numeric-string\', should be \'int',
            ],
            'mismatchingDocblockParamTypeShowsTemplateBound' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T $s
                     */
                    function f(int $s): void {
                        echo $s;
                    }',
                'error_message' => 'MismatchingDocblockParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:31'
                    . ' - Parameter $s has wrong type \'T:fn-f as string\', should be \'int',
            ],
            'noPhpStormAnnotationsPossiblyInvalid' => [
                'code' => '<?php
                    /** @param ArrayIterator|string[] $i */
                    function takesArrayIteratorOfString($i): void {
                        $s = $i->offsetGet("a");
                    }',
                'error_message' => 'PossiblyInvalidMethodCall',
            ],
            'doubleBar' => [
                'code' => '<?php
                    /** @param PDO||Closure|numeric $a */
                    function foo($a) : void {}',
                'error_message' => 'InvalidDocblock',
            ],
            'badStringVar' => [
                'code' => '<?php
                    /** @var string; */
                    $a = "hello";',
                'error_message' => 'InvalidDocblock',
            ],
            'badCallableVar' => [
                'code' => '<?php
                    /** @return Closure(int): */
                    function foo() : callable {
                        return function () : void {};
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'hyphenInType' => [
                'code' => '<?php
                    /**
                     * @return - Description
                     */
                    function example() {
                        return "placeholder";
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'badAmpersand' => [
                'code' => '<?php
                    /** @return &array */
                    function foo() : array {
                        return [];
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'invalidTypeAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type CoolType = A|B>
                     */

                    class A {}',
                'error_message' => 'InvalidDocblock',
            ],
            'typeAliasInTKeyedArray' => [
                'code' => '<?php
                    /**
                     * @psalm-type aType null|"a"|"b"|"c"|"d"
                     */

                    /** @psalm-return array{0:bool,1:aType} */
                    function f(): array {
                        return [(bool)rand(0,1), rand(0,1) ? "z" : null];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'noCrashOnHalfDoneArrayPropertyType' => [
                'code' => '<?php
                    class A {
                        /** @var array< */
                        private $foo = [];
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'noCrashOnHalfDoneTKeyedArrayPropertyType' => [
                'code' => '<?php
                    class A {
                        /** @var array{ */
                        private $foo = [];
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'noCrashOnInvalidClassTemplateAsType' => [
                'code' => '<?php
                    /**
                     * @template T as ' . '
                     */
                    class A {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:27'
                    . ' - Template missing as type',
            ],
            'noCrashOnInvalidFunctionTemplateAsType' => [
                'code' => '<?php
                    /**
                     * @template T as ' . '
                     */
                    function foo() : void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:21'
                    . ' - Template T missing as type',
            ],
            'noCrashOnMismatchedBracketsInFunctionTemplateAsType' => [
                'code' => '<?php
                    /**
                     * @template T of array<int}
                     */
                    function foo() : void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:21'
                    . ' - Template T has invalid as type - Invalid string array<int',
            ],
            'returnTypeNewLineIsIgnored' => [
                'code' => '<?php
                    /**
                     * @return
                     *     Some text
                     */
                    function foo() {}',
                'error_message' => 'MissingReturnType',
            ],
            'objectWithPropertiesAnnotationNoMatchingProperty' => [
                'code' => '<?php
                    /**
                     * @param object{foo:string} $o
                     * @psalm-mutation-free
                      */
                    function foo(object $o) : string {
                        return $o->foo;
                    }

                    class A {}

                    foo(new A);',
                'error_message' => 'InvalidArgument',
            ],
            'badVar' => [
                'code' => '<?php
                    /** @var Foo */
                    $a = $_GET["foo"];',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'badPsalmType' => [
                'code' => '<?php
                    /**
                     * @psalm-type Foo = array{a:}
                     */',
                'error_message' => 'InvalidDocblock',
            ],
            'docblockUnionWithoutRightSide' => [
                'code' => '<?php
                    /** @return int| */
                    function f() {}',
                'error_message' => 'Missing type after | in docblock for f',
            ],
            'docblockTrailingNamespaceSeparator' => [
                'code' => '<?php
                    /** @return Foo\\ */
                    function f() {}',
                'error_message' => 'Invalid type \'Foo\\\' in docblock for f',
            ],
            'mismatchingDocblockParamName' => [
                'code' => '<?php
                    /** @param string[] $bar */
                    function f(array $barb): void {}',
                'error_message' => 'InvalidDocblockParamName - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:41',
            ],
            'nonEmptyArrayCalledWithEmpty' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<string> $arr
                     */
                    function foo(array $arr) : void {
                        foreach ($arr as $a) {}
                        echo $a;
                    }

                    foo([]);',
                'error_message' => 'InvalidArgument',
            ],
            'nonEmptyArrayCalledWithEmptyInNamespace' => [
                'code' => '<?php
                    namespace ns;

                    /**
                     * @param non-empty-array<string> $arr
                     */
                    function foo(array $arr) : void {
                        foreach ($arr as $a) {}
                        echo $a;
                    }

                    foo([]);',
                'error_message' => 'InvalidArgument',
            ],
            'nonEmptyArrayCalledWithArray' => [
                'code' => '<?php
                    /** @param non-empty-array<string> $arr */
                    function foo(array $arr) : void {
                        foreach ($arr as $a) {}
                        echo $a;
                    }

                    /** @param array<string> $arr */
                    function bar(array $arr) {
                        foo($arr);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'spreadOperatorArrayAnnotationBadArg' => [
                'code' => '<?php
                    /** @param string[] $_s */
                    function foo(string ...$_s) : void {}
                    foo(5);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'spreadOperatorArrayAnnotationBadSpreadArg' => [
                'code' => '<?php
                    /** @param string[] $_s */
                    function foo(string ...$_s) : void {}
                    foo(...[5]);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'variadicListAnnotationWithNamedArguments' => [
                'code' => '<?php
                    /** @param list<string> $s */
                    function strings(string ...$s): void {
                        echo implode(",", $s);
                    }',
                'error_message' => 'MismatchingDocblockParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32'
                    . ' - Parameter $s has wrong type \'list<string>\', should be \'array<array-key, string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variadicIntKeysAnnotationWithNamedArguments' => [
                'code' => '<?php
                    /** @param array<int, string> $s */
                    function strings(string ...$s): void {
                        echo implode(",", $s);
                    }',
                'error_message' => 'MismatchingDocblockParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32'
                    . ' - Parameter $s has wrong type \'array<int, string>\', should be \'array<array-key, string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variadicShapeAnnotationWithNamedArguments' => [
                'code' => '<?php
                    /** @param array{0: int, 1?: string} $s */
                    function strings(int|string ...$s): void {
                        echo implode(",", $s);
                    }',
                'error_message' => 'MismatchingDocblockParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32'
                    . ' - Parameter $s has wrong type \'array{0: int, 1?: string}\', should be \'array<array-key, int|string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variadicListAnnotationReplacingAnother' => [
                'code' => '<?php
                    /**
                     * @param array<string> $s
                     * @psalm-param list<string> $s
                     */
                    function strings(string ...$s): void {
                        echo implode(",", $s);
                    }',
                'error_message' => 'MismatchingDocblockParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:37',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'itemGivenToAVariadicAnnotatedWithAnArrayOrNull' => [
                'code' => '<?php
                    final class Type {}

                    /** @param Type[]|null $types */
                    function nullable(...$types): int {
                        return count($types);
                    }

                    echo nullable(new Type);',
                'error_message' => 'InvalidArgument',
            ],
            'variadicAnnotationWithAnArrayOrNullOfANativeTypeWithoutNull' => [
                'code' => '<?php
                    /** @param string[]|null $names */
                    function join_names(string ...$names): string {
                        return implode(",", $names);
                    }',
                'error_message' => 'MismatchingDocblockParamType',
            ],
            'variadicListAnnotationWithoutNativeType' => [
                'code' => '<?php
                    /** @param list<string> $s */
                    function strings(...$s): void {
                        echo implode(",", $s);
                    }',
                'error_message' => 'MismatchingDocblockParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32'
                    . ' - Parameter $s has wrong type \'list<string>\', should be \'array<array-key, string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variadicListAnnotationOfAnInterfaceMethod' => [
                'code' => '<?php
                    interface I {
                        /** @param list<string> $s */
                        public function strings(string ...$s): void;
                    }',
                'error_message' => 'MismatchingDocblockParamType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'spreadOperatorByRefAnnotationBadCall1' => [
                'code' => '<?php
                    /**
                     * @param string &...$s
                     * @psalm-suppress UnusedParam
                     */
                    function foo(&...$s) : void {}

                    $a = 1;
                    foo($a);',
                'error_message' => 'InvalidArgument',
            ],
            'spreadOperatorByRefAnnotationBadCall2' => [
                'code' => '<?php
                    /**
                     * @param string ...&$s
                     * @psalm-suppress UnusedParam
                     */
                    function foo(&...$s) : void {}

                    $b = 2;
                    foo($b);',
                'error_message' => 'InvalidArgument',
            ],
            'spreadOperatorByRefAnnotationBadCall3' => [
                'code' => '<?php
                    /**
                     * @param string[] &$s
                     * @psalm-suppress UnusedParam
                     */
                    function foo(&...$s) : void {}

                    $c = 3;
                    foo($c);',
                'error_message' => 'InvalidArgument',
            ],
            'identifyReturnType' => [
                'code' => '<?php
                    /** @return array{hello: string} */
                    function foo() {}',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33',
            ],
            'invalidParamDocblockAsterisk' => [
                'code' => '<?php
                    /**
                     * @param    *   $reference
                     */
                    function f($reference) {}',
                'error_message' => 'Invalid type \'*\' in docblock for f',
            ],
            'canNeverReturnDeclaredType' => [
                'code' => '<?php

                    /** @psalm-return false */
                    function alwaysFalse() : bool
                    {
                        return true;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32',
            ],
            'falsableWithExpectedTypeTrue' => [
                'code' => '<?php

                    /** @psalm-return true */
                    function alwaysFalse()
                    {
                        return false;
                    }',
                'error_message' => 'FalsableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:32',
            ],
            'DuplicatedParam' => [
                'code' => '<?php
                    /**
                     * @psalm-param array $arr
                     * @psalm-param array $arr
                     */
                    function bar(array $arr): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21 - Found duplicated @param or prefixed @param tag in docblock for bar',
            ],
            'DuplicatedReturn' => [
                'code' => '<?php
                    /**
                     * @return void
                     * @return void
                     */
                    function bar(array $arr): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21 - Found duplicated @return or prefixed @return tag in docblock for bar',
            ],
            'missingClassForTKeyedArray' => [
                'code' => '<?php
                    interface I {
                        /** @return object{id: int, a: int} */
                        public function run();
                    }

                    class C implements I {
                        /** @return X */
                        public function run() {}
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
            ],
            'unexpectedImportType' => [
                'code' => '<?php
                    /** @psalm-import-type asd */
                    function f(): void {}
                ',
                'error_message' => 'PossiblyInvalidDocblockTag',
            ],
            'unexpectedVarOnFunction' => [
                'code' => '<?php
                    /** @var int $p */
                    function f($p): void {}
                ',
                'error_message' => 'PossiblyInvalidDocblockTag',
            ],
            'unterminatedParentheses' => [
                'code' => '<?php
                    /** @return ( */
                    function f() {}
                ',
                'error_message' => 'InvalidDocblock',
            ],
            'emptyParentheses' => [
                'code' => '<?php
                    /** @return () */
                    function f() {}
                ',
                'error_message' => 'InvalidDocblock',
            ],
            'unbalancedParentheses' => [
                'code' => "<?php
                    /** @return ((string) */
                    function f(): string {
                        return '';
                    }
                ",
                'error_message' => 'InvalidDocblock',
            ],
            'promotedPropertiesDocumentationFailsWhenSendingBadTypeAgainstParam' => [
                'code' => '<?php
                    final class UserRole
                    {
                        /** @psalm-param stdClass $id */
                        public function __construct(
                            protected $id
                        ) {
                        }

                    }
                    new UserRole("a");
                    ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertiesDocumentationFailsWhenSendingBadTypeAgainstProperty' => [
                'code' => '<?php
                    final class UserRole
                    {
                        public function __construct(
                            /** @psalm-var stdClass */
                            protected $id2
                        ) {
                        }
                    }

                    new UserRole("a");
                    ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyDocblockTypeRepeatingItsNativeType' => [
                'code' => '<?php
                    final class A
                    {
                        public function __construct(
                            /** @var int */
                            public int $a,
                        ) {
                        }
                    }

                    function isInt(A $a): bool {
                        return is_int($a->a);
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'listOfAPromotedNativeArrayPropertyIsFromItsDocblock' => [
                'code' => '<?php
                    final class A
                    {
                        public function __construct(
                            /** @var list<int> */
                            public array $l,
                        ) {
                        }
                    }

                    function requireList(A $a): void {
                        if (!array_is_list($a->l)) {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'listOfADeclaredNativeArrayPropertyIsFromItsDocblock' => [
                'code' => '<?php
                    final class A
                    {
                        /** @var list<int> */
                        public array $l = [];
                    }

                    function requireList(A $a): void {
                        if (!array_is_list($a->l)) {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'listOfANativeArrayReturnIsFromItsDocblock' => [
                'code' => '<?php
                    /** @return list<int> */
                    function getList(): array {
                        return [1];
                    }

                    $list = getList();
                    if (!array_is_list($list)) {
                        throw new Exception();
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'promotedPropertyDuplicateDoc' => [
                'code' => '<?php
                    final class UserRole
                    {
                        /** @psalm-param string $id */
                        public function __construct(
                            /** @psalm-var stdClass */
                            protected $id
                        ) {
                        }
                    }
                    ',
                'error_message' => 'InvalidDocblock',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'promotedPropertyWithParamDocblockAndSignatureType' => [
                'code' => '<?php

                    class A
                    {
                        public function __construct(
                            /** @var "cti"|"basic"|"teams"|"" */
                            public string $licenseType = "",
                        ) {
                        }
                    }

                    $a = new A("ladida");
                    $a->licenseType = "dudidu";

                    echo $a->licenseType;',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'malformedConditionalReturnTypeDoesNotCrash' => [
                'code' => '<?php
                    /** @return ($n is int) ? int : float */
                    function double(int|float $n): int|float {
                        return $n * 2;
                    }',
                'error_message' => 'InvalidDocblock',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'fileLevelVarDocblockBeforeAUseStatementOnlyDeclaresItsOwnVariables' => [
                'code' => '<?php
                    /**
                     * @var string $foo
                     */

                    use stdClass;

                    echo strlen($other);',
                'error_message' => 'UndefinedGlobalVariable',
            ],
            'globalInAFileWithoutADocumentedThisIsInvalid' => [
                'code' => '<?php
                    /** @var string $title */
                    global $title;',
                'error_message' => 'InvalidGlobal',
            ],
            'assertionWithOnlyAStarInPlaceOfTheType' => [
                'code' => '<?php
                    /**
                     * @psalm-assert * $x
                     */
                    function f(int $x): void {
                        echo $x;
                    }',
                'error_message' => 'Invalid @psalm-assert union type: Invalid type',
            ],
            'assertionWithOnlyANegationInPlaceOfTheType' => [
                'code' => '<?php
                    /**
                     * @psalm-assert ! $x
                     */
                    function f(int $x): void {
                        echo $x;
                    }',
                'error_message' => 'Invalid @psalm-assert union type: Type is empty',
            ],
            'selfOutWithOnlyAStarInPlaceOfTheType' => [
                'code' => '<?php
                    class X {
                        /**
                         * @psalm-self-out *
                         */
                        public function a(): void {}
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'thisOutWithOnlyAStarInPlaceOfTheType' => [
                'code' => '<?php
                    class X {
                        /**
                         * @psalm-this-out *
                         */
                        public function a(): void {}
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'ifThisIsWithOnlyAStarInPlaceOfTheType' => [
                'code' => '<?php
                    class X {
                        /**
                         * @psalm-if-this-is *
                         */
                        public function a(): void {}
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'returnTypeWithOnlyAStarInPlaceOfTheType' => [
                'code' => '<?php
                    class X {
                        /**
                         * @psalm-return      * @return list<int>
                         */
                        public static function a(): array {
                            return [];
                        }
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'keyOfImportedTypeAliasOfANonArrayIsInvalid' => [
                'code' => '<?php
                    /**
                     * @psalm-type NUMBER=int
                     */
                    class Foo {}

                    /**
                     * @psalm-import-type NUMBER from Foo
                     */
                    class Bar {
                        /** @param key-of<NUMBER> $key */
                        public static function set($key): void {}
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:36 - Untemplated key-of param int should be an array',
            ],
            'keyOfImportedTypeAliasOfMixedIsInvalid' => [
                'code' => '<?php
                    /**
                     * @psalm-type ANY=mixed
                     */
                    class Foo {}

                    /**
                     * @psalm-import-type ANY from Foo
                     */
                    class Bar {
                        /** @param key-of<ANY> $key */
                        public static function set($key): void {}
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:36 - Untemplated key-of param mixed should be an array',
            ],
            'keyOfTypeAliasOfMixedImportedFromAClassThatImportsItIsInvalid' => [
                'code' => '<?php
                    /** @psalm-type ANY=mixed */
                    class Foo {}

                    /** @psalm-import-type ANY from Foo */
                    class Importing {}

                    /** @psalm-import-type ANY from Importing */
                    class Bar {
                        /** @param key-of<ANY> $key */
                        public static function set($key): void {}
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - Untemplated key-of param mixed should be an array',
            ],
            'valueOfImportedTypeAliasOfANonArrayIsInvalid' => [
                'code' => '<?php
                    /**
                     * @psalm-type NUMBER=int
                     */
                    class Foo {}

                    /**
                     * @psalm-import-type NUMBER from Foo
                     */
                    class Bar {
                        /** @param value-of<NUMBER> $value */
                        public static function set($value): void {}
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:36 - Untemplated value-of param int should be an array',
            ],
            'keyOfImportedTypeAliasRejectsUnknownKey' => [
                'code' => '<?php
                    /**
                     * @psalm-type ATTRIBUTES=array{a: int, b: string}
                     */
                    class Foo {}

                    /**
                     * @psalm-import-type ATTRIBUTES from Foo as ATTRS
                     */
                    class Bar {
                        /** @param key-of<ATTRS> $key */
                        public static function set($key): void {}
                    }

                    Bar::set("zzz");',
                'error_message' => 'InvalidArgument',
            ],
            'valueOfImportedTypeAliasRejectsWrongValue' => [
                'code' => '<?php
                    /**
                     * @psalm-type ATTRIBUTES=array{a: int, b: int}
                     */
                    class Foo {}

                    /**
                     * @psalm-import-type ATTRIBUTES from Foo as ATTRS
                     */
                    class Bar {
                        /** @param value-of<ATTRS> $value */
                        public static function set($value): void {}
                    }

                    Bar::set("str");',
                'error_message' => 'InvalidArgument',
            ],
        ];
    }
}
