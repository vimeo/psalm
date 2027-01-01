<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\IssueBuffer;

use function str_replace;

final class TypeIssueLocationTest extends TestCase
{
    /**
     * @param list<string> $expected_issues the line, the type and the selected text of each issue
     */
    #[DataProvider('provideSelectedTypes')]
    public function testSelectedText(string $code, array $expected_issues): void
    {
        $this->testConfig->throw_exception = false;
        $this->testConfig->setCustomErrorLevel('MissingTypeArguments', Config::REPORT_ERROR);
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->line_from . ' ' . $issue->type . ': ' . $issue->selected_text;
        }

        $this->assertEqualsCanonicalizing($expected_issues, $issues);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function provideSelectedTypes(): iterable
    {
        yield 'promoted parameter' => [
            '<?php
                final class A {
                    public function __construct(
                        private readonly \DatePeriod $period,
                        protected ?Missing $nullable,
                        public int|Missing $union,
                        public private(set) Missing $asymmetric,
                        public int $default = "a",
                    ) {}
                }',
            [
                '4 MissingTypeArguments: \DatePeriod',
                '5 UndefinedClass: ?Missing',
                '6 UndefinedClass: int|Missing',
                '7 UndefinedClass: Missing',
                '8 InvalidParamDefault: int',
            ],
        ];

        yield 'promoted parameter of a trait' => [
            '<?php
                trait T {
                    public function __construct(private readonly Missing $a) {}
                }
                final class A {
                    use T;
                }',
            ['3 UndefinedClass: Missing'],
        ];

        yield 'parameter with an attribute' => [
            '<?php
                function f(
                    #[SensitiveParameter] Missing $a,
                    #[SensitiveParameter] int $b = "b",
                ): void {}
                $_f = fn(#[SensitiveParameter] Missing $a): int => 1;
                final class A {
                    public function __construct(#[SensitiveParameter] private Missing $a) {}
                }',
            [
                '3 UndefinedClass: Missing',
                '4 InvalidParamDefault: int',
                '6 UndefinedClass: Missing',
                '6 UnanalyzedCode: 1',
                '8 UndefinedClass: Missing',
            ],
        ];

        yield 'parameter with a union type, by reference or variadic' => [
            '<?php
                function f(Missing|int $a, Missing &$b, Missing ...$c): void {}',
            [
                '2 UndefinedClass: Missing|int',
                '2 UndefinedClass: Missing',
                '2 UndefinedClass: Missing',
            ],
        ];

        yield '@var of a promoted parameter' => [
            '<?php
                final class A {
                    public function __construct(
                        /** @var list<Missing> */
                        private array $list,
                        /**
                         * @var string
                         */
                        private int $mismatch,
                        /** @var positive-int */
                        private int $default = -1,
                    ) {}
                }',
            [
                '4 UndefinedDocblockClass: list<Missing>',
                '7 MismatchingDocblockParamType: string',
                '10 InvalidParamDefault: positive-int',
                '7 MismatchingDocblockPropertyType: string',
            ],
        ];

        yield '@var of a promoted parameter without a native type' => [
            '<?php
                final class A {
                    public function __construct(
                        /** @var Missing */
                        private $a,
                        /** @var DateTime */
                        private $default = null,
                    ) {}
                }',
            [
                '4 UndefinedDocblockClass: Missing',
                '6 InvalidParamDefault: DateTime',
            ],
        ];

        yield 'unknown native type contradicted by the docblock' => [
            '<?php
                final class Known {}
                final class A {
                    public function __construct(
                        /** @var Known */
                        private Missing $a,
                    ) {}
                }
                /** @param Known $a */
                function f(Missing $a): void {}',
            [
                '5 MismatchingDocblockParamType: Known',
                '5 MismatchingDocblockPropertyType: Known',
                '6 UndefinedClass: Missing',
                '9 MismatchingDocblockParamType: Known',
                '10 UndefinedClass: Missing',
            ],
        ];

        yield 'unknown native type contradicted by the docblock of the overridden method' => [
            '<?php
                /** @implements ArrayAccess<int, int> */
                abstract class A implements ArrayAccess {
                    public function offsetSet(mixed $offset, Missing $value): void {}
                }',
            [
                '4 UndefinedClass: Missing',
                '4 MethodSignatureMismatch: $value',
            ],
        ];

        yield 'type of a promoted parameter with issues its docblock suppresses' => [
            '<?php
                final class A {
                    public function __construct(
                        /**
                         * @var Missing
                         * @psalm-suppress UndefinedDocblockClass
                         */
                        private $untyped,
                        /**
                         * @var list<Missing>
                         * @psalm-suppress UndefinedDocblockClass
                         */
                        private array $typed,
                        /** @psalm-suppress UndefinedClass */
                        private Missing $native,
                        /** @psalm-suppress MissingTypeArguments */
                        private \DatePeriod $period,
                        /**
                         * @var Missing|int
                         * @psalm-suppress UndefinedDocblockClass, UndefinedClass, MismatchingDocblockParamType, MismatchingDocblockPropertyType
                         */
                        private Missing $mismatch,
                        /**
                         * @var never
                         * @psalm-suppress ParadoxicalCondition
                         */
                        private $never,
                        /** @var Missing */
                        private $reported,
                        /** @psalm-suppress InvalidParamDefault */
                        private int $default = "a",
                    ) {}
                }',
            ['28 UndefinedDocblockClass: Missing'],
        ];

        yield '@param of a promoted parameter' => [
            '<?php
                final class A {
                    /** @param Missing<int> $a */
                    public function __construct(private object $a) {}
                }',
            ['3 UndefinedDocblockClass: Missing<int>'],
        ];

        yield 'bound of a function template, reported once' => [
            '<?php
                /**
                 * @template T of int-mask<MISSING>
                 * @param list<T> $a
                 */
                function inParam(array $a): void {}
                /**
                 * @template T of int-mask<MISSING>
                 * @return list<T>
                 */
                function inReturn(): array { return []; }
                /**
                 * @template T of int-mask<MISSING>
                 * @param-out T $a
                 */
                function inParamOut(int &$a): void {}
                /**
                 * @template T of int-mask<MISSING>
                 * @template U of list<T>
                 * @param U $a
                 */
                function inAnotherBound(array $a): void {}
                /** @template T of int-mask<MISSING> */
                function unused(): void {}',
            [
                '4 UndefinedConstant: list<T>',
                '9 UndefinedConstant: list<T>',
                '16 UndefinedConstant: int',
                '16 ReferenceConstraintViolation: $a',
                '20 UndefinedConstant: U',
                '24 UndefinedConstant: unused',
            ],
        ];

        $method_tags = '<?php
                class A {
                    public function first(int $a): int { return $a; }
                    public function second(int $a): int { return $a; }
                }
                /**
                 * @method int first(int $a)
                 * @method   string   second(string  $a)
                 */
                class B extends A {}';
        $method_issues = [
            '8 ImplementedReturnTypeMismatch: string',
            '8 ImplementedParamTypeMismatch: string   second(string  $a)',
        ];

        yield 'second @method' => [$method_tags, $method_issues];

        yield 'second @method, with CRLF line endings' => [str_replace("\n", "\r\n", $method_tags), $method_issues];
    }
}
