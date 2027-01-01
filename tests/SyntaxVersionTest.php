<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function sort;

final class SyntaxVersionTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;

    /**
     * @param list<string> $expected_errors
     */
    #[DataProvider('providerSyntaxAddedByAVersion')]
    public function testSyntaxIsReportedBeforeTheVersionThatAddedIt(
        string $code,
        string $version_before,
        string $_version,
        array $expected_errors,
    ): void {
        self::assertSame($expected_errors, $this->getParseErrors($code, $version_before));
    }

    /**
     * @param list<string> $_errors_before
     */
    #[DataProvider('providerSyntaxAddedByAVersion')]
    public function testSyntaxIsNotReportedInTheVersionThatAddedIt(
        string $code,
        string $_version_before,
        string $version,
        array $_errors_before,
    ): void {
        self::assertSame([], $this->getParseErrors($code, $version));
    }

    /**
     * @return iterable<string, array{string, string, string, list<string>}> the code, the version before the one that
     *     added the syntax, that one, and the errors in the former
     * @psalm-pure
     */
    public static function providerSyntaxAddedByAVersion(): iterable
    {
        $typed_constant = 'Typed class constant syntax is only available in PHP 8.3 and later, but ';

        yield 'typedClassConstants' => [
            '<?php
                class A {
                    const UNTYPED = 1;
                    const int X = 1;
                }
                interface I {
                    const string Y = "", Z = "";
                }',
            '8.2',
            '8.3',
            [
                '4:31 ' . $typed_constant . 'A::X uses it',
                '7:34 ' . $typed_constant . 'I::Y uses it',
                '7:42 ' . $typed_constant . 'I::Z uses it',
            ],
        ];

        $property_hooks = 'Property hook syntax is only available in PHP 8.4 and later, but ';

        yield 'propertyHooks' => [
            '<?php
                class A {
                    public int $plain = 1;
                    public int $a { get => 1; set {} }

                    public function __construct(
                        public int $b { set => $value; },
                    ) {}
                }
                trait T {
                    public int $c { get => 1; }
                }
                class UsesT { use T; }
                class AlsoUsesT { use T; }',
            '8.3',
            '8.4',
            [
                '11:21 ' . $property_hooks . 'T::$c uses it',
                '4:21 ' . $property_hooks . 'A::$a uses it',
                '7:25 ' . $property_hooks . 'A::$b uses it',
            ],
        ];

        $first_class_callable = 'First-class callable syntax is only available in PHP 8.1 and later';

        yield 'firstClassCallables' => [
            '<?php
                class A {
                    public function m(): void {}
                    public static function s(): void {}
                }
                $a = strlen(...);
                $b = (new A())->m(...);
                $c = A::s(...);',
            '8.0',
            '8.1',
            [
                '6:22 ' . $first_class_callable,
                '7:22 ' . $first_class_callable,
                '8:22 ' . $first_class_callable,
            ],
        ];

        $new_in_initializer = 'new in initializers is only available in PHP 8.1 and later';

        yield 'newInInitializers' => [
            '<?php
                function f(array $a = [1, [new stdClass()]]): void {
                    static $b = new stdClass();
                }
                const C = new stdClass();

                #[Attribute]
                class A {
                    public function __construct(public object $a) {}
                }

                #[A(new stdClass())]
                class B {
                    #[A(new stdClass())]
                    const D = 1;
                }',
            '8.0',
            '8.1',
            [
                '12:21 ' . $new_in_initializer,
                '14:25 ' . $new_in_initializer,
                '2:44 ' . $new_in_initializer,
                '3:33 ' . $new_in_initializer,
                '5:27 ' . $new_in_initializer,
            ],
        ];

        $new_without_parentheses = 'Accessing a new object without parentheses around it is only available in PHP 8.4'
            . ' and later';

        yield 'newWithoutParentheses' => [
            '<?php
                class A extends ArrayObject {
                    const C = 1;
                    public int $p = 1;
                    public static int $s = 1;
                    public function m(): void {}
                    public static function s(): void {}
                    public function __invoke(): void {}
                }
                echo new A()->p;
                echo new A()?->p;
                new A()->m();
                new A()?->m();
                echo new A()::$s;
                echo new A()::C;
                new A()::s();
                new A()();
                echo new A()[0];
                new class { public function m(): void {} }->m();
                new A()::$s = 2;',
            '8.3',
            '8.4',
            [
                '10:22 ' . $new_without_parentheses,
                '11:22 ' . $new_without_parentheses,
                '12:17 ' . $new_without_parentheses,
                '13:17 ' . $new_without_parentheses,
                '14:22 ' . $new_without_parentheses,
                '15:22 ' . $new_without_parentheses,
                '16:17 ' . $new_without_parentheses,
                '17:17 ' . $new_without_parentheses,
                '18:22 ' . $new_without_parentheses,
                '19:17 ' . $new_without_parentheses,
                '20:17 ' . $new_without_parentheses,
            ],
        ];
    }

    public function testPartialApplicationIsNotReportedAsAFirstClassCallable(): void
    {
        self::assertSame(
            ['2:22 Partial function application requires PHP 8.6'],
            $this->getParseErrors(
                '<?php
                $a = strlen(?);',
                '8.0',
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
            'parenthesesAroundNew' => [
                'code' => '<?php
                    final class A {
                        public int $p = 1;
                        public static function s(): void {}
                        public function __invoke(): void {}
                    }
                    echo (new A())->p;
                    echo (new A)->p;
                    echo ((new A()))->p;
                    echo ( /* comment */ new A() )->p;
                    (new A())::s();
                    (new A())();',
            ],
            'newOutsideOfAnInitializer' => [
                'code' => '<?php
                    function f(int $a = 1): stdClass {
                        static $b = 1;
                        return new stdClass();
                    }',
            ],
            'newInTheBodyOfAClosureInAnInitializer' => [
                'code' => '<?php
                    function f(Closure $a = static function (): object { return new stdClass(); }): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'php7ReadsAnAttributeAsAComment' => [
                'code' => '<?php
                    #[Attribute]
                    final class A {
                        public function __construct(?object $_a) {}
                    }
                    #[A(new stdClass())]
                    function f(): void {}
                    #[A(strlen(...))]
                    function g(): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'suppressedUnsupportedSyntax' => [
                'code' => '<?php
                    /** @psalm-suppress ParseError */
                    final class A {
                        const int X = 1;
                        public int $a { get => 1; }
                    }
                    /** @psalm-suppress ParseError */
                    function f(stdClass $a = new stdClass()): void {}
                    /** @psalm-suppress ParseError */
                    $_a = strlen(...);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private function getParseErrors(string $code, string $php_version): array
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        $this->analyzeFile($file_path, new Context());

        $errors = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'ParseError') {
                $errors[] = $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message;
            }
        }

        sort($errors);

        return $errors;
    }
}
