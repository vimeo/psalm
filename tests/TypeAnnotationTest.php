<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\CodeLocation\Raw;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\ContainsParentNodesVisitor;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Union;

use function array_map;
use function array_values;
use function getcwd;

use const DIRECTORY_SEPARATOR;

final class TypeAnnotationTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testTypeAliasOfAParentConstructorAnalysedForAChildInAnotherFile(): void
    {
        $this->expectNotToPerformAssertions();

        $parent_path = self::$src_dir_path . 'Shape.php';
        $child_path = self::$src_dir_path . 'Square.php';

        $this->addFile(
            $parent_path,
            '<?php
                namespace Geometry;

                /**
                 * @psalm-type Size = array{width: int, height: int}
                 */
                class Shape {
                    protected int $sides;

                    public function __construct() {
                        $this->sides = 4;

                        /** @var Size $size */
                        $size = array_replace(["width" => 1], ["height" => 1]);
                        $this->draw($size);

                        /** @var list<Size> $sizes */
                        $sizes = [array_replace(["width" => 1], ["height" => 1])];

                        /** @var Size $s */
                        foreach ($sizes as $s) {
                            $this->draw($s);
                        }
                    }

                    /** @param Size $size */
                    public function draw(array $size): void {
                        echo $size["width"];
                    }
                }',
        );

        $this->addFile(
            $child_path,
            '<?php
                namespace Geometry;

                final class Square extends Shape {}',
        );

        $this->project_analyzer->getCodebase()->addFilesToAnalyze([$parent_path => $parent_path]);

        $this->analyzeFile($child_path, new Context());
    }

    public function testAliasInAClosureBoundToAClassOfAnotherFileIsTheOneOfTheClassItIsWrittenIn(): void
    {
        $this->expectNotToPerformAssertions();

        $target_path = self::$src_dir_path . 'Target.php';
        $writer_path = self::$src_dir_path . 'Writer.php';

        $this->addFile(
            $target_path,
            '<?php
                /** @psalm-type Row = array{target: int} */
                final class Target {}',
        );

        $this->addFile(
            $writer_path,
            '<?php
                final class Binder {
                    /**
                     * @param \Closure():void $c
                     * @param-closure-this Target $c
                     */
                    public static function bind(\Closure $c): void {}
                }

                /** @psalm-type Row = array{writer: int} */
                final class Writer {
                    /** @param Row $row */
                    public function write(array $row): void {
                        Binder::bind(function () use ($row): void {
                            /** @psalm-check-type-exact $row = Row */
                            echo 1;
                        });
                    }
                }

                /** @psalm-type Row = array{last: int} */
                final class Last {}',
        );

        $this->project_analyzer->getCodebase()->addFilesToAnalyze([$target_path => $target_path]);

        $this->analyzeFile($writer_path, new Context());
    }

    public function testNullableReturnOfATypeAliasOfAClassScannedLaterContainsNull(): void
    {
        // files are scanned in the order of their paths
        $stage_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'Stage.php';
        $builder_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'ZBuilder.php';

        $this->addFile(
            $stage_path,
            '<?php
                namespace Lib;

                /** @psalm-import-type StageExpression from Builder */
                abstract class Stage
                {
                    /** @return StageExpression */
                    abstract public function getExpression(): ?array;
                }

                /** @var Stage $stage */
                $x = $stage->getExpression();',
        );

        $this->addFile(
            $builder_path,
            '<?php
                namespace Lib;

                /** @psalm-type StageExpression = array<string, mixed> */
                final class Builder {}',
        );

        // known to exist, as through an autoloader, but scanned after the class that imports the alias
        $this->project_analyzer->getCodebase()->classlikes->addFullyQualifiedClassName('Lib\Builder', $builder_path);

        $context = new Context();

        $this->analyzeFile($stage_path, $context);

        $this->assertSame('array<string, mixed>|null', $context->vars_in_scope['$x']->getId());
    }

    public function testTypeAliasImportedFromReservedNamesIsReported(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $path = self::$src_dir_path . 'Product.php';

        $this->addFile(
            $path,
            '<?php
                namespace Shop;

                /** @psalm-import-type Price from string */
                final class Product {}

                /** @psalm-import-type Quantity from \int */
                final class Order {}',
        );

        $this->analyzeFile($path, new Context());

        $this->assertSame(
            ['ReservedWord: string is a reserved word', 'ReservedWord: int is a reserved word'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($path),
            ),
        );
    }

    public function testObjectNextToARecursiveTypeAliasIsFound(): void
    {
        $this->addFile('somefile.php', <<<'PHP'
            <?php
            /**
             * @psalm-type Chain = array{item: stdClass|null, next: Chain|null}
             * @psalm-type Box = array{chain: Chain|null, box: Box|null}
             * @psalm-type Names = array{name: string|null, next: Names|null}
             */
            final class Chains {
                /**
                 * @param Box $box
                 * @param Names $names
                 */
                public static function show(array $box, array $names): void {}
            }
            PHP);
        $this->analyzeFile('somefile.php', new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $holds_no_object = [];
        foreach ($codebase->classlike_storage_provider->get('Chains')->methods['show']->params as $param) {
            $this->assertNotNull($param->type);
            $type = TypeExpander::expandUnion($codebase, $param->type, 'Chains', 'Chains', null);
            $holds_no_object[$param->name] = $type->holdsNoObject();
        }

        $this->assertSame(['box' => false, 'names' => true], $holds_no_object);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function providerRefusedTypeAlias(): iterable
    {
        yield 'malformed type' => [
            'Refused = array{id: int name: string}',
            'Refused',
            'array{id: int name: string} is not a valid type: Unexpected space after int, in a type name',
        ];
        yield 'unfinished type' => ['Refused = list<int', 'Refused', 'Unterminated bracket'];
        yield 'mismatched brackets' => [
            'Refused = array{a: int)',
            'Refused',
            'array{a: int) is not a valid type: Invalid string array{a: int)',
        ];
        yield 'unfinished recursive type' => ['Refused = list<Refused', 'Refused', 'Unterminated bracket'];
        yield 'template of the class' => [
            'Refused = list<T>',
            'Refused',
            'Type alias Refused cannot use the template T of its class',
        ];
        yield 'malformed type with a template' => [
            'Refused<U> = array{id: U name: string}',
            'Refused<int>',
            'array{id: U name: string} is not a valid type: Unexpected space after U, in a type name',
        ];
        yield 'malformed bound' => [
            'Refused<U of array{id: int name: string}> = list<U>',
            'Refused<int>',
            'list<U> is not a valid type: Unexpected space after int, in a type name',
        ];
        yield 'recursive type with a template' => [
            'Refused<U> = array{value: U, children: list<Refused<U>>}',
            'Refused<int>',
            'Type alias Refused has templates, so it cannot refer to itself',
        ];
    }

    #[DataProvider('providerRefusedTypeAlias')]
    public function testRefusedTypeAliasIsMixedAndLeavesTheOthers(string $alias, string $use, string $message): void
    {
        $this->testConfig->throw_exception = false;

        $this->addFile(
            'somefile.php',
            "<?php
                /**
                 * @template T
                 * @psalm-type Before = array{a: int}
                 * @psalm-type $alias
                 * @psalm-type After = array{b: Before, c: $use}
                 */
                final class Source {
                    /**
                     * @param Before \$a
                     * @param $use \$b
                     * @param After \$c
                     */
                    public function f(\$a, \$b, \$c): void {
                        /** @psalm-check-type-exact \$a = array{a: int} */;
                        /** @psalm-check-type-exact \$b = mixed */;
                        /** @psalm-check-type-exact \$c = array{b: array{a: int}, c: mixed} */;
                    }
                }

                /** @psalm-import-type After from Source */
                final class Importer {
                    /** @param After \$a */
                    public function f(\$a): void {
                        /** @psalm-check-type-exact \$a = array{b: array{a: int}, c: mixed} */;
                    }
                }",
        );
        $this->analyzeFile('somefile.php', new Context());

        $this->assertRefusedTypeAliasIsTheOnlyIssue($message);
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerRefusedTypeAliasWithoutUse(): iterable
    {
        yield 'unclosed templates' => ['Refused<U = list<U', 'The templates of type alias Refused are not closed'];
        yield 'invalid template' => ['Refused<1U> = list<int>', 'Type alias Refused has an invalid template 1U'];
    }

    #[DataProvider('providerRefusedTypeAliasWithoutUse')]
    public function testTypeAliasWithRefusedTemplatesLeavesTheOthers(string $alias, string $message): void
    {
        $this->testConfig->throw_exception = false;

        $this->addFile(
            'somefile.php',
            "<?php
                /**
                 * @psalm-type Before = array{a: int}
                 * @psalm-type $alias
                 * @psalm-type After = array{b: Before}
                 */
                final class Source {
                    /** @param After \$a */
                    public function f(\$a): void {
                        /** @psalm-check-type-exact \$a = array{b: array{a: int}} */;
                    }
                }",
        );
        $this->analyzeFile('somefile.php', new Context());

        $this->assertRefusedTypeAliasIsTheOnlyIssue($message);
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerRefusedTypeAliasOfAFunction(): iterable
    {
        yield 'malformed type' => [
            'Refused = array{id: int name: string}',
            'array{id: int name: string} is not a valid type: Unexpected space after int, in a type name',
        ];
        yield 'template' => [
            'Refused<U> = list<U>',
            'Type alias Refused has templates, which only a type alias of a class can have',
        ];
    }

    #[DataProvider('providerRefusedTypeAliasOfAFunction')]
    public function testRefusedTypeAliasOfAFunctionLeavesTheOthers(string $alias, string $message): void
    {
        $this->testConfig->throw_exception = false;

        $this->addFile(
            'somefile.php',
            "<?php
                /**
                 * @psalm-type Before = array{a: int}
                 * @psalm-type $alias
                 * @psalm-type After = array{b: Before}
                 * @param After \$a
                 */
                function f(\$a): void {
                    /** @psalm-check-type-exact \$a = array{b: array{a: int}} */;
                }",
        );
        $this->analyzeFile('somefile.php', new Context());

        $this->assertRefusedTypeAliasIsTheOnlyIssue($message);
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerRefusedTypeAliasDeclaredAgain(): iterable
    {
        $refused = '@psalm-type Row = array{id: int name: string}';
        $valid = '@psalm-type Row = array{id: int}';
        $check = '/** @psalm-check-type-exact $a = array{id: int} */;';

        yield 'refused on a function, then valid on a function' => ["
            /** $refused */
            function f(): void {}

            /**
             * $valid
             * @param Row \$a
             */
            function g(\$a): void { $check }"];
        yield 'refused for its brackets on a function, then valid on a function' => ["
            /** @psalm-type Row = array{id: int) */
            function f(): void {}

            /**
             * $valid
             * @param Row \$a
             */
            function g(\$a): void { $check }"];
        yield 'refused on a class, then valid on a function' => ["
            /** $refused */
            final class A {}

            /**
             * $valid
             * @param Row \$a
             */
            function g(\$a): void { $check }"];
        yield 'refused with a template on a class, then valid on a function' => ["
            /** @psalm-type Row<T> = array{id: T name: string} */
            final class A {}

            /**
             * $valid
             * @param Row \$a
             */
            function g(\$a): void { $check }"];
        yield 'valid on a function, then refused on a class' => ["
            /** $valid */
            function f(): void {}

            /** $refused */
            final class A {
                /** @param Row \$a */
                public function g(\$a): void { /** @psalm-check-type-exact \$a = mixed */; }
            }

            /** @param Row \$a */
            function g(\$a): void { $check }"];
        yield 'refused on a class, after a class with a valid one' => ["
            /**
             * $valid
             * @psalm-type Rows = list<Row>
             */
            final class A {}

            /**
             * $refused
             * @psalm-type Rows = array{count: int, rows: list<Row>}
             */
            final class B {
                /** @param Rows \$a */
                public function g(\$a): void {
                    /** @psalm-check-type-exact \$a = array{count: int, rows: list<mixed>} */;
                }
            }"];
        yield 'refused, then valid in another docblock of the class' => ["
            /** $refused */
            /** $valid */
            final class A {
                /** @var Row */
                public \$row = ['id' => 1];

                /** @param Row \$a */
                public function g(\$a): void { $check }
            }

            /** @psalm-import-type Row from A */
            final class B {
                /** @param Row \$a */
                public function g(\$a): void { $check }
            }"];
        yield 'refused, then imported in another docblock of the class' => ["
            /** $valid */
            final class A {}

            /** $refused */
            /** @psalm-import-type Row from A */
            /** */
            final class B {
                /** @param Row \$a */
                public function g(\$a): void { $check }
            }"];
        foreach ([
            'refused, then imported in another docblock' => "/** $refused */ /** @psalm-import-type Row from A */",
            'imported, then refused in another docblock' => "/** @psalm-import-type Row from A */ /** $refused */",
            'refused, then imported in the same docblock' => "/**
                 * $refused
                 * @psalm-import-type Row from A
                 */",
            'imported, then refused in the same docblock' => "/**
                 * @psalm-import-type Row from A
                 * $refused
                 */",
        ] as $name => $docblocks) {
            yield "$name, then imported from there" => ["
                /** $valid */
                final class A {}

                $docblocks
                final class B {
                    /** @param Row \$a */
                    public function g(\$a): void { $check }
                }

                /** @psalm-import-type Row from B */
                final class C {
                    /** @param Row \$a */
                    public function g(\$a): void { $check }
                }"];
        }

        yield 'using a refused one and an alias declared again, then imported' => ["
            /** $valid */
            final class A {}

            /**
             * @psalm-type Refused = array{id: int name: string}
             * @psalm-type Row = array{o?: list<Other>, b: Refused}
             * @psalm-type Other = array{r?: list<Row>, i: int}
             */
            /**
             * @psalm-import-type Row from A
             * @psalm-type Other = array{i: int}
             */
            /** */
            final class B {
                /** @param Row \$a */
                public function g(\$a): void { $check }
            }"];
        yield 'refused, then imported directly and through another class' => ["
            /** $refused */
            final class A {}

            /** @psalm-import-type Row from A */
            final class B {
                /** @param Row \$a */
                public function g(\$a): void { /** @psalm-check-type-exact \$a = mixed */; }
            }

            /** @psalm-import-type Row from B */
            final class C {
                /** @param Row \$a */
                public function g(\$a): void { /** @psalm-check-type-exact \$a = mixed */; }
            }"];
        yield 'alias using the refused one, then both valid' => ["
            /**
             * $refused
             * @psalm-type Rows = list<Row>
             */
            function f(): void {}

            /**
             * @psalm-type Rows = list<Row>
             * $valid
             * @param Rows \$a
             */
            function g(\$a): void { /** @psalm-check-type-exact \$a = list<array{id: int}> */; }"];
        yield 'alias using the refused one, then another one using it' => ["
            /**
             * $refused
             * @psalm-type Rows = list<Row>
             */
            function f(): void {}

            /**
             * @psalm-type Rows = array{n: int, r: Row}
             * @param Rows \$a
             */
            function g(\$a): void { /** @psalm-check-type-exact \$a = array{n: int, r: mixed} */; }"];
        yield 'template bound using the refused one, then both valid' => ["
            /** $refused */
            /** @psalm-type Rows<T of Row> = list<T> */
            /**
             * $valid
             * @psalm-type Rows = list<Row>
             */
            final class A {
                /** @param Rows \$a */
                public function g(\$a): void { /** @psalm-check-type-exact \$a = list<array{id: int}> */; }
            }"];
        yield 'refused, then valid and referring to each other with another alias' => ["
            /** $refused */
            /**
             * @psalm-type Parent_ = array{rows?: list<Row>, i: int}
             * @psalm-type Row = array{parents?: list<Parent_>, s: string}
             */
            final class A {
                /**
                 * @param Parent_ \$a
                 * @param Row \$b
                 */
                public function g(\$a, \$b): void {
                    \$i = \$a['i'];
                    \$s = \$b['s'];
                    /** @psalm-check-type-exact \$i = int */;
                    /** @psalm-check-type-exact \$s = string */;
                }
            }"];
    }

    #[DataProvider('providerRefusedTypeAliasDeclaredAgain')]
    public function testRefusedTypeAliasDoesNotReplaceAValidOne(string $code): void
    {
        $this->testConfig->throw_exception = false;

        $this->addFile('somefile.php', '<?php' . $code);
        $this->analyzeFile('somefile.php', new Context());

        $this->assertSame(['InvalidDocblock'], array_map(
            static fn(IssueData $issue): string => $issue->type,
            IssueBuffer::getIssuesDataForFile('somefile.php'),
        ));
    }

    public function testRefusedTypeAliasOfAFunctionIsMixedInTheNextDocblocks(): void
    {
        $this->testConfig->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-type Row = array{id: int name: string} */
                function f(): void {}

                /**
                 * @psalm-type Rows = list<Row>
                 * @param Rows $a
                 */
                function g($a): void {
                    /** @psalm-check-type-exact $a = list<mixed> */;
                }',
        );
        $this->analyzeFile('somefile.php', new Context());

        $this->assertRefusedTypeAliasIsTheOnlyIssue(
            'array{id: int name: string} is not a valid type: Unexpected space after int, in a type name',
        );
    }

    public function testTypeAliasOfAFunctionNamedLikeAClassLeavesTheClass(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace {
                    final class Foo {}
                }
                namespace NS {
                    /**
                     * @psalm-type Foo = int
                     * @psalm-type Bar = \Foo
                     */
                    function f(): void {}
                }',
        );
        $this->analyzeFile('somefile.php', new Context());

        $this->assertSame([], IssueBuffer::getIssuesDataForFile('somefile.php'));
    }

    private function assertRefusedTypeAliasIsTheOnlyIssue(string $message): void
    {
        $this->assertSame([['InvalidDocblock', $message]], array_map(
            static fn(IssueData $issue): array => [$issue->type, $issue->message],
            IssueBuffer::getIssuesDataForFile('somefile.php'),
        ));
    }

    public function testTypeAliasOfItselfWithoutATypeAroundIsReportedOnce(): void
    {
        $this->project_analyzer->getCodebase()->config->throw_exception = false;

        $this->addFile('somefile.php', <<<'PHP'
            <?php
            /** @psalm-type Number = int|Number */
            final class Wrong {}
            PHP);
        $this->analyzeFile('somefile.php', new Context(), false);

        $issues = [];
        foreach (IssueBuffer::getIssuesData() as $file_issues) {
            foreach ($file_issues as $issue) {
                $issues[] = $issue->type . ':' . $issue->line_from;
            }
        }

        $this->assertSame(['InvalidDocblock:3'], $issues);
    }

    public function testDataFlowNextToARecursiveTypeAliasIsKept(): void
    {
        $this->addFile('somefile.php', <<<'PHP'
            <?php
            /** @psalm-type Input = array<string, int|Input> */
            final class Request {}
            PHP);
        $this->analyzeFile('somefile.php', new Context());

        $node = DataFlowNode::getForAssignment('input', new Raw("", "somefile.php", "somefile.php", 0, 0));
        $alias = new TTypeAlias('Request', 'Input');
        $clean = Union::makeRecursive([
            $alias,
            TKeyedArray::make(['name' => new Union([new TString()])]),
        ]);
        $tainted = Union::makeRecursive([
            $alias,
            TKeyedArray::make(['name' => new Union([new TString()], ['parent_nodes' => [$node->id => $node]])]),
        ]);

        $this->assertSame($clean->getId(), $tainted->getId());
        $this->assertFalse(ContainsParentNodesVisitor::anyMatches(array_values($clean->getAtomicTypes())));
        $this->assertTrue(ContainsParentNodesVisitor::anyMatches(array_values($tainted->getAtomicTypes())));
        $this->assertFalse(ContainsParentNodesVisitor::anyMatches(array_values($clean->getAtomicTypes())));
    }

    public function testDataFlowInARecursiveTypeAliasIsKeptWhenCombined(): void
    {
        $this->addFile('somefile.php', <<<'PHP'
            <?php
            /** @psalm-type Input = array<string, int|Input> */
            final class Request {}
            PHP);
        $this->analyzeFile('somefile.php', new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $node = DataFlowNode::getForAssignment('input', new Raw("", "somefile.php", "somefile.php", 0, 0));
        $alias = new TTypeAlias('Request', 'Input');
        $in_array = static fn(Union $name): Union => new Union([TKeyedArray::make([
            'value' => Union::makeRecursive([$alias, TKeyedArray::make(['name' => $name])]),
        ])]);
        $clean = $in_array(new Union([new TString()]));
        $tainted = $in_array(new Union([new TString()], ['parent_nodes' => [$node->id => $node]]));

        foreach ([[$clean, $tainted], [$tainted, $clean]] as [$first, $second]) {
            $combined = Type::combineUnionTypes($first, $second, $codebase);
            $this->assertTrue(ContainsParentNodesVisitor::anyMatches(array_values($combined->getAtomicTypes())));
        }
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'typeImportInADocblockSeparateFromTheClassDocblock' => [
                'code' => '<?php
                    /**
                     * @psalm-type X = array{a: int}
                     */
                    final class Other {}

                    /**
                     * @psalm-import-type X from Other
                     * @psalm-type Y = array{key: X}
                     */

                    /**
                     * Class doc
                     */
                    final class A {
                        /** @return Y */
                        public function y(): array {
                            return ["key" => ["a" => 1]];
                        }

                        /** @return X */
                        public function x(): array {
                            return ["a" => 1];
                        }
                    }

                    $y = (new A())->y();
                    $x = (new A())->x();',
                'assertions' => [
                    '$y===' => 'array{key: array{a: int}}',
                    '$x===' => 'array{a: int}',
                ],
            ],
            'phpstanTypeImportInADocblockSeparateFromTheClassDocblock' => [
                'code' => '<?php
                    /**
                     * @psalm-type Original = array{a: int}
                     */
                    final class Other {}

                    /**
                     * @phpstan-import-type Original from Other as X
                     */

                    /**
                     * Class doc
                     */
                    final class A {
                        /** @return X */
                        public function x(): array {
                            return ["a" => 1];
                        }
                    }

                    $x = (new A())->x();',
                'assertions' => [
                    '$x===' => 'array{a: int}',
                ],
            ],
            'importedTypeAliasIntersectedWithStaticIsNotStaticElsewhere' => [
                'code' => '<?php
                    class Foo {}

                    /** @psalm-type Alias = Foo */
                    class Types {}

                    /** @psalm-import-type Alias from Types */
                    class Bar extends Foo {
                        /**
                         * @param Alias&static $static
                         * @param Alias $foo
                         */
                        public function f($static, $foo): void {
                            /** @psalm-check-type-exact $static = Bar&static */;
                            /** @psalm-check-type-exact $foo = Foo */;
                        }
                    }',
            ],
            'typeImportOfAnAliasDeclaredInADocblockBeforeAnotherOne' => [
                'code' => '<?php
                    /**
                     * @psalm-type X = array{a: int}
                     */

                    /**
                     * @psalm-type Y = array{b: string}
                     */
                    final class Other {}

                    /**
                     * @psalm-import-type X from Other
                     * @psalm-import-type Y from Other
                     */
                    final class A {
                        /** @return X */
                        public function x(): array {
                            return ["a" => 1];
                        }

                        /** @return Y */
                        public function y(): array {
                            return ["b" => "1"];
                        }
                    }

                    $x = (new A())->x();
                    $y = (new A())->y();',
                'assertions' => [
                    '$x===' => 'array{a: int}',
                    '$y===' => 'array{b: string}',
                ],
            ],
            'importOfAnAliasDeclaredTwiceIsTheOneTheClassUses' => [
                'code' => '<?php
                    /**
                     * @psalm-type X = array{a: int}
                     */

                    /**
                     * @psalm-type X = array{b: string}
                     */
                    final class Other {
                        /** @return X */
                        public function x(): array {
                            return ["a" => 1];
                        }
                    }

                    /**
                     * @psalm-import-type X from Other
                     */
                    final class A {
                        /** @return X */
                        public function x(): array {
                            return (new Other())->x();
                        }
                    }

                    $x = (new A())->x();',
                'assertions' => [
                    '$x===' => 'array{a: int}',
                ],
            ],
            'aliasInADocblockOfAMethodBodyIsTheOneOfItsClass' => [
                'code' => '<?php
                    /** @psalm-type Row = array{id: int} */
                    final class First {
                        /** @param Row $row */
                        public function read(array $row, mixed $value): void {
                            /** @var Row */
                            $own = $value;
                            /** @psalm-check-type-exact $own = array{id: int} */
                            echo 1;
                            /** @psalm-check-type-exact $row = Row */
                            echo 1;
                            $f = function (mixed $value): void {
                                /** @var Row */
                                $in_closure = $value;
                                /** @psalm-check-type-exact $in_closure = array{id: int} */
                                echo 1;
                            };
                        }
                    }

                    /** @psalm-type Row = array{used: int} */
                    trait Reads {
                        public function readUsed(mixed $value): void {
                            /** @var Row */
                            $in_trait = $value;
                            /** @psalm-check-type-exact $in_trait = array{used: int} */
                            echo 1;
                        }
                    }

                    /** @psalm-import-type Row from First */
                    final class Imports {
                        use Reads;

                        public function read(mixed $value): void {
                            /** @var Row */
                            $imported = $value;
                            /** @psalm-check-type-exact $imported = array{id: int} */
                            echo 1;
                        }
                    }

                    /** @psalm-type Row = array{second: int} */
                    final class Second {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aliasInAClosureBoundToAnotherClassIsTheOneOfTheClassItIsWrittenIn' => [
                'code' => '<?php
                    /** @psalm-type Row = array{target: int} */
                    final class Target {}

                    final class Binder {
                        /**
                         * @param \Closure():void $c
                         * @param-closure-this Target $c
                         */
                        public static function bind(\Closure $c): void {}
                    }

                    /** @psalm-type Row = array{writer: int} */
                    final class Writer {
                        /** @param Row $row */
                        public function write(array $row): void {
                            Binder::bind(function () use ($row): void {
                                /** @psalm-check-type-exact $row = Row */
                                echo 1;
                            });
                        }
                    }',
            ],
            'importedTypeAliasInAnIntersectionOfAnotherAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type X = array{x: int}
                     */
                    class A {}

                    /**
                     * @psalm-import-type X from A
                     * @psalm-type Y = array{y: int}
                     * @psalm-type Q = X&Y
                     */
                    class B {
                        /** @return Q */
                        public function get(): array {
                            return ["x" => 1, "y" => 2];
                        }
                    }

                    $q = (new B())->get();',
                'assertions' => [
                    '$q===' => 'array{x: int, y: int}',
                ],
            ],
            'typeImportRenamedWithAs' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @psalm-type Phone = array{phone: string}
                         */
                        final class Phone {}
                    }

                    namespace B {
                        use A\Phone;

                        /**
                         * @psalm-import-type Phone from Phone as PhoneType
                         */
                        final class User {
                            /** @param PhoneType $arg */
                            public function foo(array $arg): string {
                                return $arg["phone"];
                            }
                        }
                    }',
            ],
            'typeAliasOfAClassWithATemplateNamedLikeAShapeKey' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-type Shape = array{T: int, U?: string}
                     */
                    final class Box {
                        /**
                         * @var Shape
                         */
                        public array $shape = ["T" => 1];
                    }',
            ],
            'typeAliasOfAClassWithATemplateThatDoesNotUseIt' => [
                'code' => '<?php
                    namespace Some\\Ns;

                    /**
                     * @template T of object
                     * @psalm-type Items=list<int>
                     */
                    final class Box {
                        /**
                         * @var Items
                         */
                        public array $items = [];

                        /**
                         * @return T|null
                         */
                        public function first(): ?object {
                            return null;
                        }
                    }',
            ],
            'templateBoundOfAnArrayOrAnImportedAliasOfAnotherArray' => [
                'code' => '<?php
                    /** @psalm-type Point = array{x: int} */
                    final class Types {}

                    /** @psalm-import-type Point from Types */
                    final class Reader {
                        /**
                         * @template T of array<string, bool>|Point
                         * @param T $value
                         * @return T
                         */
                        public static function one(array $value): array {
                            return $value;
                        }

                        /**
                         * @template T of Point|array<string, bool>
                         * @param T $value
                         * @return T
                         */
                        public static function two(array $value): array {
                            return $value;
                        }
                    }

                    /** @param array<string, bool> $flags */
                    function f(array $flags): void {
                        Reader::one($flags);
                        Reader::two($flags);
                        Reader::one(["x" => 1]);
                        Reader::two(["x" => 1]);
                    }',
            ],
            'typeAliasOfAClassWithATemplateNamedLikeTheOneOfAClassStringMap' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-type Maps = list<class-string-map<T as Exception, T>>
                     */
                    final class Registry {
                        /**
                         * @var Maps
                         */
                        public array $maps = [];
                    }

                    $maps = (new Registry())->maps;',
                'assertions' => [
                    '$maps===' => 'list<class-string-map<T as Exception, T:class-string-map as Exception>>',
                ],
            ],
            'atInArrayKey' => [
                'code' => '<?php

                /**
                 * @param list<array{"@a": "test"}> $v
                 */
                function a(array $v): void {}',
            ],
            'typeAliasBeforeClass' => [
                'code' => '<?php
                    namespace Barrr;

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

                    /** @param CoolType $a **/
                    function bar ($a) : void { }

                    bar(foo());',
            ],
            'typeAliasBeforeFunction' => [
                'code' => '<?php
                    namespace Barrr;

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

                    /** @param CoolType $a **/
                    function bar ($a) : void { }

                    bar(foo());',
            ],
            'typeAliasInSeparateBlockBeforeFunction' => [
                'code' => '<?php
                    namespace Barrr;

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

                    /** @param CoolType $a **/
                    function bar ($a) : void { }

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

                    /** @param CoolType $a **/
                    function bar ($a) : void { }

                    bar(foo());',
            ],
            'typeAliasInTheTypeArgumentsOfAPurity' => [
                'code' => '<?php
                    /** @psalm-type KeyAndValue = int */
                    final class AliasOwner {
                        /** @return iterable[impure]<KeyAndValue, KeyAndValue> */
                        public static function items(): iterable {
                            return [];
                        }
                    }

                    $items = AliasOwner::items();',
                'assertions' => [
                    '$items===' => 'iterable<int, int>',
                ],
            ],
            'typeAliasUsedTwice' => [
                'code' => '<?php
                    namespace Baz;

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
                        /** @var _A */
                        $r = $p;
                        return $r;
                    }',
            ],
            'classTypeAliasSimple' => [
                'code' => '<?php
                    namespace Bar;

                    /** @psalm-type PhoneType = array{phone: string} */
                    class Phone {
                        /** @psalm-return PhoneType */
                        public function toArray(): array {
                            return ["phone" => "Nokia"];
                        }
                    }

                    /** @psalm-type NameType = array{name: string} */
                    class Name {
                        /** @psalm-return NameType */
                        function toArray(): array {
                            return ["name" => "Matt"];
                        }
                    }

                    /**
                     * @psalm-import-type PhoneType from Phone as PhoneType2
                     * @psalm-import-type NameType from Name as NameType2
                     *
                     * @psalm-type UserType = PhoneType2&NameType2
                     */
                    class User {
                        /** @psalm-return UserType */
                        function toArray(): array {
                            return array_merge(
                                (new Name)->toArray(),
                                (new Phone)->toArray()
                            );
                        }
                    }',
            ],
            'classTypeAliasWithTemplates' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-type Pair<T> = array{T, T}
                     * @psalm-type Named<T> = array{name: T, T: int}
                     * @psalm-type Map<K of array-key, V> = array<K, V>
                     * @psalm-type PairOfPairs = Pair<Pair<int>>
                     */
                    final class Types {
                        /** @return Pair<int> */
                        public static function pair(): array {
                            return [1, 2];
                        }

                        /** @return Named<string> */
                        public static function named(): array {
                            return ["name" => "a", "T" => 1];
                        }

                        /** @return Map */
                        public static function map(): array {
                            return [];
                        }

                        /** @return Map<string, Pair<bool>|null> */
                        public static function mapOfPairs(): array {
                            return [];
                        }

                        /** @return PairOfPairs */
                        public static function pairOfPairs(): array {
                            return [[1, 2], [3, 4]];
                        }
                    }

                    /**
                     * @psalm-import-type Pair from Types
                     * @psalm-import-type Map from Types as Dictionary
                     */
                    final class Importer {
                        /** @return Pair<string> */
                        public static function pair(): array {
                            return ["a", "b"];
                        }

                        /** @return Dictionary<int, Pair<float>> */
                        public static function dictionary(): array {
                            return [];
                        }

                        /** @return Dictionary */
                        public static function anyDictionary(): array {
                            return [];
                        }
                    }

                    $pair = Types::pair();
                    $named = Types::named();
                    $map = Types::map();
                    $map_of_pairs = Types::mapOfPairs();
                    $pair_of_pairs = Types::pairOfPairs();
                    $imported_pair = Importer::pair();
                    $dictionary = Importer::dictionary();
                    $any_dictionary = Importer::anyDictionary();',
                'assertions' => [
                    '$pair===' => 'list{int, int}',
                    '$named===' => 'array{T: int, name: string}',
                    '$map===' => 'array<array-key, mixed>',
                    '$map_of_pairs===' => 'array<string, list{bool, bool}|null>',
                    '$pair_of_pairs===' => 'list{list{int, int}, list{int, int}}',
                    '$imported_pair===' => 'list{string, string}',
                    '$dictionary===' => 'array<int, list{float, float}>',
                    '$any_dictionary===' => 'array<array-key, mixed>',
                ],
            ],
            'classTypeAliasTemplateBoundUsingAnEarlierTemplate' => [
                'code' => '<?php
                    /** @psalm-type Entry<K of array-key, V of list<K>> = array{key: K, values: V} */
                    final class Types {
                        /** @return Entry<int> */
                        public static function entry(): array {
                            return ["key" => 1, "values" => [1]];
                        }
                    }

                    /** @psalm-import-type Entry from Types */
                    final class Importer {
                        /** @return Entry<string> */
                        public static function entry(): array {
                            return ["key" => "a", "values" => ["a"]];
                        }
                    }

                    $entry = Types::entry();
                    $imported_entry = Importer::entry();',
                'assertions' => [
                    '$entry===' => 'array{key: int, values: list<int>}',
                    '$imported_entry===' => 'array{key: string, values: list<string>}',
                ],
            ],
            'classTypeAliasTemplateBoundNamingAnAliasDeclaredAfterIt' => [
                'code' => '<?php
                    /**
                     * @psalm-type After<T of Id> = array{id: T}
                     * @psalm-type Id = int|string
                     */
                    final class Types {
                        /** @return After<int> */
                        public static function given(): array {
                            return ["id" => 1];
                        }

                        /** @return After */
                        public static function omitted(): array {
                            return ["id" => 1];
                        }
                    }

                    $given = Types::given();
                    $omitted = Types::omitted();',
                'assertions' => [
                    '$given===' => 'array{id: int}',
                    '$omitted===' => 'array{id: int|string}',
                ],
            ],
            'classTypeAliasTemplateBoundWithABracketOrACommaInAString' => [
                'code' => '<?php
                    /**
                     * @psalm-type Gt<T of \'a>b\'|\'c\'> = array{v: T}
                     * @psalm-type Comma<T of "a,b"|"c"> = array{v: T}
                     */
                    final class Types {
                        /** @return Gt<\'a>b\'> */
                        public static function gt(): array {
                            return ["v" => "a>b"];
                        }

                        /** @return Comma */
                        public static function comma(): array {
                            return ["v" => "c"];
                        }
                    }

                    $gt = Types::gt();
                    $comma = Types::comma();',
                'assertions' => [
                    '$gt===' => 'array{v: \'a>b\'}',
                    '$comma===' => 'array{v: \'a,b\'|\'c\'}',
                ],
            ],
            'typeAliasWithTemplatesGivesItsArgumentsToANestedAlias' => [
                'code' => '<?php
                    /** @psalm-type Pair<T> = array{T, T} */
                    final class Types {}

                    /**
                     * @psalm-import-type Pair from Types
                     * @psalm-type Pairs<U> = list<Pair<U>>
                     */
                    final class Middle {
                        /** @return Pairs<string> */
                        public static function local(): array {
                            return [["a", "b"]];
                        }
                    }

                    /** @psalm-import-type Pairs from Middle */
                    final class User {
                        /** @return Pairs<string> */
                        public static function imported(): array {
                            return [["a", "b"]];
                        }
                    }

                    $local = Middle::local();
                    $imported = User::imported();',
                'assertions' => [
                    '$local===' => 'list<list{string, string}>',
                    '$imported===' => 'list<list{string, string}>',
                ],
            ],
            'typeAliasWithTemplatesInAKeyOfAConditionalAndAnOffsetAccess' => [
                'code' => '<?php
                    /**
                     * @psalm-type Keys<T of array> = key-of<T>
                     * @psalm-type Cond<T> = (T is int ? string : bool)
                     * @psalm-type Item<T of array, K of array-key> = T[K]
                     */
                    final class Types {
                        /** @return Keys<array{a: 1, b: 2}> */
                        public static function keys(): string {
                            return "a";
                        }

                        /** @return Cond<int> */
                        public static function cond(): string {
                            return "a";
                        }

                        /** @return Cond<string> */
                        public static function otherCond(): bool {
                            return true;
                        }

                        /** @return Item<array{a: int, b: string}, "b"> */
                        public static function item(): string {
                            return "a";
                        }
                    }

                    /**
                     * @psalm-import-type Keys from Types
                     * @psalm-import-type Cond from Types
                     * @psalm-import-type Item from Types
                     */
                    final class User {
                        /** @return Keys<array{c: 1}> */
                        public static function keys(): string {
                            return "c";
                        }

                        /** @return Cond<int> */
                        public static function cond(): string {
                            return "a";
                        }

                        /** @return Item<array{a: int, b: string}, "a"> */
                        public static function item(): int {
                            return 1;
                        }
                    }

                    $keys = Types::keys();
                    $cond = Types::cond();
                    $other_cond = Types::otherCond();
                    $item = Types::item();
                    $imported_keys = User::keys();
                    $imported_cond = User::cond();
                    $imported_item = User::item();',
                'assertions' => [
                    '$keys===' => "'a'|'b'",
                    '$cond===' => 'string',
                    '$other_cond===' => 'bool',
                    '$item===' => 'string',
                    '$imported_keys===' => "'c'",
                    '$imported_cond===' => 'string',
                    '$imported_item===' => 'int',
                ],
            ],
            'classTypeAliasImportWithAlias' => [
                'code' => '<?php
                    namespace Bar;

                    /** @psalm-type PhoneType = array{phone: string} */
                    class Phone {
                        /** @psalm-return PhoneType */
                        public function toArray(): array {
                            return ["phone" => "Nokia"];
                        }
                    }

                    /**
                     * @psalm-import-type PhoneType from Phone as TPhone
                     */
                    class User {
                        /** @psalm-return TPhone */
                        function toArray(): array {
                            return array_merge([], (new Phone)->toArray());
                        }
                    }',
            ],
            'classTypeAliasDirectUsage' => [
                'code' => '<?php
                    namespace Bar;

                    /** @psalm-type PhoneType = array{phone: string} */
                    class Phone {
                        /** @psalm-return PhoneType */
                        public function toArray(): array {
                            return ["phone" => "Nokia"];
                        }
                    }

                    /**
                     * @psalm-import-type PhoneType from Phone
                     */
                    class User {
                        /** @psalm-return PhoneType */
                        function toArray(): array {
                            return array_merge([], (new Phone)->toArray());
                        }
                    }',
            ],
            'classTypeAliasFromExternalNamespace' => [
                'code' => '<?php
                namespace Foo {
                    /** @psalm-type PhoneType = array{phone: string} */
                    class Phone {
                        /** @psalm-return PhoneType */
                        public function toArray(): array {
                            return ["phone" => "Nokia"];
                        }
                    }
                }

                namespace Bar {
                    /**
                     * @psalm-import-type PhoneType from \Foo\Phone
                     */
                    class User {
                        /** @psalm-return PhoneType */
                        function toArray(): array {
                            return (new \Foo\Phone)->toArray();
                        }
                    }
                }',
            ],
            'importTypeForParam' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @psalm-type Type = self::NULL|self::BOOL|self::INT|self::STRING
                     */
                    interface I
                    {
                        public const NULL = 0;
                        public const BOOL = 1;
                        public const INT = 2;
                        public const STRING = 3;

                        /**
                         * @psalm-param Type $type
                         */
                        public function a(int $type): void;
                    }

                    /**
                     * @psalm-import-type Type from I as Type2
                     */
                    abstract class C implements I
                    {
                        public function a(int $type): void
                        {
                            $this->b($type);
                        }

                        /**
                         * @psalm-param Type2 $type
                         */
                        private function b(int $type): void
                        {
                        }
                    }',
            ],
            'usedInVarForForeach' => [
                'code' => '<?php
                /** @psalm-type _B=array{p1:string} */
                function e(array $a): void
                {
                    /** @var _B $elt */
                    foreach ($a as $elt) {
                        echo $elt["p1"];
                    }
                }',
            ],
            'objectWithPropertiesAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type FooStruct=string
                     */
                    class A {}

                    /**
                     * @psalm-import-type FooStruct from A as F2
                     */
                    class B {
                        /**
                         * @param object{foo: F2} $a
                         * @return object{foo: string}
                         */
                        public function bar($a) {
                            return $a;
                        }
                    }',
            ],
            'sameDocBlockTypeAliasAsTypeParameterForInterface' => [
                'code' => '<?php
                    /** @template T */
                    interface A {
                        /** @return T */
                        public function output();
                    }

                    /**
                     * @psalm-type Foo=string
                     * @implements A<Foo>
                     */
                    class C implements A {
                        public function output() {
                            return "hello";
                        }
                    }

                    $instance = new C();
                    $output = $instance->output();',
                'assertions' => [
                    '$output' => 'string',
                ],
            ],
            'sameDocBlockTypeAliasAsTypeParameterForExtendedRegularClass' => [
                'code' => '<?php
                    /** @template T */
                    class A {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @psalm-type Foo=string
                     * @extends A<Foo>
                     */
                    class C extends A {}

                    $instance = new C("hello");
                    $output = $instance->value;',
                'assertions' => [
                    '$output' => 'string',
                ],
            ],
            'sameDocBlockTypeAliasAsTypeParameterForExtendedAbstractClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class A {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @psalm-type Foo=string
                     * @extends A<Foo>
                     */
                    class C extends A {}

                    $instance = new C("hello");
                    $output = $instance->value;',
                'assertions' => [
                    '$output' => 'string',
                ],
            ],
            'importedTypeAliasAsTypeParameterForImplementation' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T */
                    interface A {}

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B
                     * @implements A<Foo>
                     */
                    class C implements A {}',
            ],
            'importedTypeAliasAsConstrainedTypeParameterForImplementation' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T of string */
                    interface A {}

                    /**
                     * @psalm-type Foo = "foo"
                     */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B
                     * @implements A<Foo>
                     */
                    class C implements A {}
                ',
            ],
            'classesImportingTypeAliasesFromEachOtherWithoutACycle' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type Leaf from B
                     * @psalm-type Root = array{first: Leaf, second: Leaf}
                     */
                    final class A {}

                    /**
                     * @psalm-import-type Root from A
                     * @psalm-type Leaf = array{id: int}
                     * @psalm-type Tree = array{root: Root, leaf: Leaf}
                     */
                    final class B {
                        /** @param Tree $tree */
                        public function getId(array $tree): int {
                            return $tree["root"]["first"]["id"] + $tree["root"]["second"]["id"];
                        }
                    }',
            ],
            'typeAliasesImportedInACycle' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type Child from Node
                     * @psalm-type Tree = array{child: Child}|null
                     */
                    final class Root {}

                    /**
                     * @psalm-import-type Tree from Root
                     * @psalm-type Child = array{tree: Tree}|null
                     */
                    final class Node {
                        /** @param Child $child */
                        public function show(?array $child): void {
                            $deep = $child["tree"]["child"]["tree"]["child"] ?? null;
                            /** @psalm-check-type-exact $deep = array{tree: array{child: Child}|null}|null */
                            echo $deep === null ? "a" : "b";
                        }
                    }',
            ],
            'typeAliasesImportedInACycleOfThreeClasses' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type TB from B
                     * @psalm-type TA = list<TB>
                     */
                    final class A {}

                    /**
                     * @psalm-import-type TC from C
                     * @psalm-type TB = array<string, TC>
                     */
                    final class B {}

                    /**
                     * @psalm-import-type TA from A as Other
                     * @psalm-type TC = array{a?: Other}
                     */
                    final class C {
                        /**
                         * @param TC $c
                         * @return TC
                         */
                        public function get(array $c): array {
                            return $c;
                        }
                    }',
            ],
            'typeAliasLeadingToACycleItIsNotPartOf' => [
                'code' => '<?php
                    /** @psalm-import-type Pair from Pairs */
                    final class User {
                        /** @param Pair $pair */
                        public function show(array $pair): void {}
                    }

                    /**
                     * @psalm-import-type Child from Node
                     * @psalm-type Pair = array{first: Child, second: Child}
                     */
                    final class Pairs {}

                    /**
                     * @psalm-import-type Child from Node
                     * @psalm-type Tree = array{child: Child}|null
                     */
                    final class Root {}

                    /**
                     * @psalm-import-type Tree from Root
                     * @psalm-type Child = array{tree: Tree}|null
                     */
                    final class Node {}',
            ],
            'typeAliasesImportedInACycleThroughAClassAlias' => [
                'code' => '<?php
                    class_alias(B::class, "AliasOfB");

                    /**
                     * @psalm-import-type TB from AliasOfB
                     * @psalm-type TA = array{b?: TB}
                     */
                    final class A {}

                    /**
                     * @psalm-import-type TA from A
                     * @psalm-type TB = array{a?: TA}
                     */
                    final class B {
                        /** @param TB $b */
                        public function show(array $b): void {}
                    }',
            ],
            'typeAliasImportedFromItsOwnClass' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type T from A as Same
                     * @psalm-type T = array{a?: Same}
                     */
                    final class A {
                        /** @param T $t */
                        public function show(array $t): void {}
                    }',
            ],
            'importedTypeAliasAsDefaultOfATemplateOfTheClassItNames' => [
                'code' => '<?php
                    /** @psalm-type IntNode = Node<int> */
                    final class Types {}

                    /**
                     * @psalm-import-type IntNode from Types
                     * @template T
                     * @template TNext of Node = IntNode
                     */
                    final class Node {
                        /** @var TNext|null */
                        public ?Node $next = null;

                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @psalm-import-type IntNode from Types */
                    final class Reader {
                        /** @return IntNode */
                        public function read(): Node {
                            return new Node(1);
                        }
                    }

                    $node = (new Reader())->read();',
                'assertions' => [
                    '$node===' => 'Node<int, Node<int>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'importedTypeAliasAsBoundOfAUsedOrExtendedTemplate' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type Conf from Mapper
                     * @template T of Conf
                     */
                    trait ConfTrait {
                        /** @param T $conf */
                        public function setConfig(array $conf): void {}
                    }

                    /**
                     * @psalm-type Conf = array<string, array{a: int, b: string}>
                     */
                    final class Mapper {
                        /** @use ConfTrait<Conf> */
                        use ConfTrait;
                    }

                    /**
                     * @psalm-import-type Conf from Mapper
                     * @template T of Conf
                     */
                    abstract class ConfHolder {}

                    /** @extends ConfHolder<array<string, array{a: int, b: string}>> */
                    final class MapperConfHolder extends ConfHolder {}',
            ],
            'importedTypeAliasAsTypeParameterForExtendedClass' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T */
                    class A {}

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B
                     * @extends A<Foo>
                     */
                    class C extends A {}',
            ],
            'importedTypeAliasAsTypeParameterForExtendedAbstractClass' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T */
                    abstract class A {}

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B
                     * @extends A<Foo>
                     */
                    class C extends A {}',
            ],
            'importedTypeAliasRenamedAsTypeParameterForImplementation' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T */
                    interface A {}

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B as NewName
                     * @implements A<NewName>
                     */
                    class C implements A {}',
            ],
            'importedTypeAliasRenamedAsTypeParameterForExtendedClass' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T */
                    class A {}

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B as NewName
                     * @extends A<NewName>
                     */
                    class C extends A {}',
            ],
            'importedTypeAliasRenamedAsTypeParameterForExtendedAbstractClass' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T */
                    abstract class A {}

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B as NewName
                     * @extends A<NewName>
                     */
                    class C extends A {}',
            ],
            'typeAliasImportedFromAClassThatImportsIt' => [
                'code' => '<?php
                    /** @psalm-type Row = array{id: int} */
                    final class Declaring {}

                    /**
                     * @psalm-import-type Row from Declaring
                     * @psalm-import-type Row from Declaring as Line
                     */
                    final class Importing {}

                    /**
                     * @psalm-import-type Row from Importing
                     * @psalm-import-type Line from Importing as Record
                     */
                    final class Reader {
                        /**
                         * @param Row $row
                         * @param Record $record
                         */
                        public function read(array $row, array $record): void {
                            /** @psalm-check-type-exact $row = array{id: int} */;
                            /** @psalm-check-type-exact $record = array{id: int} */;
                        }
                    }',
            ],
            'typeAliasOfTheClassWinsOverTheOneItImports' => [
                'code' => '<?php
                    /** @psalm-type Row = array{id: int} */
                    final class Declaring {}

                    /**
                     * @psalm-import-type Row from Declaring as DeclaredRow
                     * @psalm-type Row = DeclaredRow|null
                     */
                    final class Importing {}

                    /** @psalm-import-type Row from Importing */
                    final class Reader {
                        /** @param Row $row */
                        public function read(?array $row): void {
                            /** @psalm-check-type-exact $row = array{id: int}|null */;
                        }
                    }',
            ],
            'typeAliasWithTemplatesImportedFromAClassThatImportsIt' => [
                'code' => '<?php
                    /** @psalm-type Pair<T of int|string> = array{T, T} */
                    final class Declaring {}

                    /** @psalm-import-type Pair from Declaring as Couple */
                    final class Importing {}

                    /** @psalm-import-type Couple from Importing */
                    final class Reader {
                        /**
                         * @param Couple<int> $ints
                         * @param Couple $any
                         */
                        public function read(array $ints, array $any): void {
                            /** @psalm-check-type-exact $ints = list{int, int} */;
                            /** @psalm-check-type-exact $any = list{int|string, int|string} */;
                        }
                    }',
            ],
            'intMaskAliasImportedFromAClassThatImportsIt' => [
                'code' => '<?php
                    /** @psalm-type Flags = int-mask<1, 2, 4> */
                    final class Declaring {}

                    /** @psalm-import-type Flags from Declaring */
                    final class Importing {}

                    /** @psalm-import-type Flags from Importing */
                    final class Reader {
                        /**
                         * @param Flags $flags
                         * @return Flags
                         */
                        public function add(int $flags): int {
                            return $flags | 4;
                        }
                    }',
            ],
            'typeAliasImportedInTwoDocblocksIsTheSameForTheClassesThatImportIt' => [
                'code' => '<?php
                    /** @psalm-type Row = array{one: int} */
                    final class First {}

                    /** @psalm-type Row = array{two: int} */
                    final class Second {}

                    /** @psalm-import-type Row from First */
                    /** @psalm-import-type Row from Second */
                    final class Importing {
                        /** @param Row $row */
                        public static function read(array $row): void {
                            /** @psalm-check-type-exact $row = array{two: int} */;
                        }
                    }

                    /** @psalm-import-type Row from Importing */
                    final class Reader {
                        /** @param Row $row */
                        public function read(array $row): void {
                            /** @psalm-check-type-exact $row = array{two: int} */;
                        }
                    }',
            ],
            'typeAliasRenamedByTheClassThatDeclaresIt' => [
                'code' => '<?php
                    /**
                     * @psalm-type Row = array{id: int}
                     * @psalm-import-type Row from Declaring as Line
                     */
                    final class Declaring {}

                    /** @psalm-import-type Line from Declaring */
                    final class Reader {
                        /** @param Line $line */
                        public function read(array $line): void {
                            /** @psalm-check-type-exact $line = array{id: int} */;
                        }
                    }',
            ],
            'recursiveTypeAliasIsTheSameThroughAClassThatImportsIt' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type Tree from Importing as Branch
                     * @psalm-type Tree = array{left: Tree|null, right: Branch|null}
                     */
                    final class Declaring {}

                    /** @psalm-import-type Tree from Declaring */
                    final class Importing {}

                    /** @psalm-import-type Tree from Declaring */
                    final class Reader {
                        /** @return Tree */
                        public static function read(): array {
                            return ["left" => null, "right" => null];
                        }
                    }

                    $tree = Reader::read();
                    $child = rand(0, 1) ? $tree["left"] : $tree["right"];',
                'assertions' => [
                    '$child===' => 'Declaring::Tree|null',
                ],
            ],
            'recursiveTypeAliasThatNamesItselfThroughAClassThatImportsIt' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type Tree from Importing as Branch
                     * @psalm-type Tree = array{name: string, children: list<Branch>}
                     */
                    final class Declaring {}

                    /** @psalm-import-type Tree from Declaring */
                    final class Importing {}

                    /** @psalm-import-type Tree from Importing */
                    final class Reader {
                        /** @param Tree $tree */
                        public function read(array $tree): void {
                            foreach ($tree["children"] as $child) {
                                foreach ($child["children"] as $grandchild) {
                                    /** @psalm-check-type-exact $name = string */
                                    $name = $grandchild["name"];
                                }
                            }
                        }
                    }',
            ],
            'importedTypeInsideLocalTypeAliasUsedAsTypeParameter' => [
                'code' => '<?php
                    /** @template T */
                    abstract class A {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @psalm-type Foo=string
                     */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B
                     * @psalm-type Baz=Foo
                     *
                     * @extends A<Baz>
                     */
                    class C extends A {}

                    $instance = new C("hello");
                    $output = $instance->value;',
                'assertions' => [
                    '$output' => 'string',
                ],
            ],
            'importedTypeWithPhpstanAnnotation' => [
                'code' => '<?php
                    /** @template T */
                    abstract class A {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @phpstan-type Foo=string
                     */
                    class B {}

                    /**
                     * @phpstan-import-type Foo from B
                     * @phpstan-type Baz=Foo
                     *
                     * @extends A<Baz>
                     */
                    class C extends A {}

                    $instance = new C("hello");
                    $output = $instance->value;',
                'assertions' => [
                    '$output' => 'string',
                ],
            ],
            'importedTypeUsedInAssertion' => [
                'code' => '<?php
                    /** @psalm-type Foo = string */
                    class A {}

                    /**
                     * @psalm-immutable
                     * @psalm-import-type Foo from A as FooAlias
                     */
                    class B {
                        /**
                         * @param mixed $input
                         * @psalm-return FooAlias
                         */
                        public function convertToFoo($input) {
                            $this->assertFoo($input);
                            return $input;
                        }

                        /**
                         * @param mixed $value
                         * @psalm-assert FooAlias $value
                         */
                        private function assertFoo($value): void {
                            if(!is_string($value)) {
                                throw new \InvalidArgumentException();
                            }
                        }
                    }

                    $instance = new B();
                    $output = $instance->convertToFoo("hallo");
                ',
                'assertions' => [
                    '$output' => 'string',
                ],
            ],
            'importedTypeUsedInOtherType' => [
                'code' => '<?php
                    /** @psalm-type OpeningTypes=self::TYPE_A|self::TYPE_B */
                    class Foo {
                        public const TYPE_A = 1;
                        public const TYPE_B = 2;
                    }

                    /**
                     * @psalm-import-type OpeningTypes from Foo
                     * @psalm-type OpeningTypeAssignment=list<OpeningTypes>
                     */
                    class Main {
                        /** @return OpeningTypeAssignment */
                        public function doStuff(): array {
                            return [];
                        }
                    }

                    $instance = new Main();
                    $output = $instance->doStuff();
                ',
                'assertions' => [
                    '$output===' => 'list<1|2>',
                ],
            ],
            'offsetAccessOfATypeAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type Shape = array{a: string}
                     * @psalm-type ConstantArray = array{a: int, b: string}
                     */
                    final class Constants {
                        public const A = "a";
                        public const B = "b";

                        /**
                         * @param Shape["a"] $x
                         * @return Shape["a"]
                         */
                        public static function shape($x) {
                            return $x;
                        }

                        /**
                         * @template T of self::*
                         * @param T $name
                         * @return ConstantArray[T]
                         */
                        public static function get(string $name) {
                            return $name === "a" ? 1 : $name;
                        }
                    }

                    /** @psalm-import-type ConstantArray from Constants */
                    final class Importer {
                        /**
                         * @template T of Constants::*
                         * @param T $name
                         * @return ConstantArray[T]
                         */
                        public function get(string $name) {
                            return Constants::get($name);
                        }

                        /** @return ConstantArray["b"] */
                        public function b() {
                            return "b";
                        }
                    }

                    $s = Constants::shape("x");
                    $a = Constants::get(Constants::A);
                    $b = (new Importer())->get("b");
                    $c = (new Importer())->b();',
                'assertions' => [
                    '$s===' => 'string',
                    '$a===' => 'int',
                    '$b===' => 'string',
                    '$c===' => 'string',
                ],
            ],
            'offsetAccessOfATypeAliasInAPseudoMethod' => [
                'code' => '<?php
                    namespace App;

                    /** @psalm-type Index = 0 */
                    final class Schema {}

                    /**
                     * @template T
                     * @psalm-type Row = array{id: int, name: string}
                     * @psalm-import-type Index from Schema
                     * @method void set(Row["id"] $v)
                     * @method Row["name"] get()
                     * @method void put(Row $r)
                     * @method list<string>[Index] first()
                     */
                    final class Magic {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }

                        /**
                         * @psalm-overload (Row["id"] $v): Row["name"]
                         * @psalm-overload (string $v): int
                         */
                        public function pick(int|string $v): int|string {
                            return is_int($v) ? "n" : 1;
                        }
                    }

                    $m = new Magic();
                    $m->set(1);
                    $m->put(["id" => 1, "name" => "n"]);
                    $g = $m->get();
                    $f = $m->first();
                    $p = $m->pick(1);',
                'assertions' => [
                    '$g===' => 'string',
                    '$f===' => 'string',
                    '$p===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'typeAliasOfAnotherDocblockInAPseudoMethod' => [
                'code' => '<?php
                    namespace App;

                    /** @psalm-type Index = int */
                    final class Schema {}

                    /**
                     * @psalm-type Row = array{id: int}
                     * @psalm-import-type Index from Schema
                     */
                    /**
                     * @method void add(Row $row)
                     * @method void remove(Index $index)
                     * @method Row first()
                     */
                    final class Table {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    $table = new Table();
                    $table->add(["id" => 1]);
                    $table->remove(1);
                    $row = $table->first();',
                'assertions' => [
                    '$row===' => 'array{id: int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetAccessOfAnImportedTypeAliasAsTheSubjectOfAConditional' => [
                'code' => '<?php
                    /** @psalm-type Row = array{id: int, name: string} */
                    final class Schema {}

                    /** @psalm-import-type Row from Schema */
                    final class Repo {
                        /**
                         * @template K of "id"|"name"
                         * @param K $k
                         * @return (Row[K] is int ? "i" : "s")
                         */
                        public function kind(string $k): string {
                            return $k === "id" ? "i" : "s";
                        }
                    }

                    $i = (new Repo())->kind("id");',
                'assertions' => [
                    '$i===' => "'i'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableWithReturnTypeTypeAliasWithinBrackets' => [
                'code' => '<?php
                    /** @psalm-type TCallback (callable():int) */
                    class Foo {
                        /** @psalm-var TCallback */
                        public static callable $callback;
                    }
                    $output = Foo::$callback;
                ',
                'assertions' => [
                    '$output===' => 'callable[impure]():int',
                ],
            ],
            'callableWithReturnTypeTypeAlias' => [
                'code' => '<?php
                    /** @psalm-type TCallback callable():int */
                    class Foo {
                        /** @psalm-var TCallback */
                        public static callable $callback;
                    }
                    $output = Foo::$callback;
                ',
                'assertions' => [
                    '$output===' => 'callable[impure]():int',
                ],
            ],
            'callableFormats' => [
                'code' => '<?php
                    /**
                     * @psalm-type A callable(int, int): string
                     * @psalm-type B callable(int, int=): string
                     * @psalm-type C callable(int $a, string $b): void
                     * @psalm-type D callable(string $c): mixed
                     * @psalm-type E callable(string $c): mixed
                     * @psalm-type F callable(float...): (int|null)
                     * @psalm-type G callable(float ...$d): (int|null)
                     * @psalm-type H callable(array<int>): array<string>
                     * @psalm-type I callable(array<string, int> $e): array<int, string>
                     * @psalm-type J callable(array<int> ...): string
                     * @psalm-type K callable(array<int> ...$e): string
                     * @psalm-type L \Closure(int, int): string
                     *
                     * @method ma(): A
                     * @method mb(): B
                     * @method mc(): C
                     * @method md(): D
                     * @method me(): E
                     * @method mf(): F
                     * @method mg(): G
                     * @method mh(): H
                     * @method mi(): I
                     * @method mj(): J
                     * @method mk(): K
                     * @method ml(): L
                     */
                    class Foo {
                        public function __call(string $method, array $params) { return 1; }
                    }

                    $foo = new \Foo();
                    $output_ma = $foo->ma();
                    $output_mb = $foo->mb();
                    $output_mc = $foo->mc();
                    $output_md = $foo->md();
                    $output_me = $foo->me();
                    $output_mf = $foo->mf();
                    $output_mg = $foo->mg();
                    $output_mh = $foo->mh();
                    $output_mi = $foo->mi();
                    $output_mj = $foo->mj();
                    $output_mk = $foo->mk();
                    $output_ml = $foo->ml();
                ',
                'assertions' => [
                    '$output_ma===' => 'callable[impure](int, int):string',
                    '$output_mb===' => 'callable[impure](int, int=):string',
                    '$output_mc===' => 'callable[impure](int, string):void',
                    '$output_md===' => 'callable[impure](string):mixed',
                    '$output_me===' => 'callable[impure](string):mixed',
                    '$output_mf===' => 'callable[impure](float...):(int|null)',
                    '$output_mg===' => 'callable[impure](float...):(int|null)',
                    '$output_mh===' => 'callable[impure](array<array-key, int>):array<array-key, string>',
                    '$output_mi===' => 'callable[impure](array<string, int>):array<int, string>',
                    '$output_mj===' => 'callable[impure](array<array-key, int>...):string',
                    '$output_mk===' => 'callable[impure](array<array-key, int>...):string',
                    '$output_ml===' => 'Closure[impure](int, int):string',
                ],
            ],
            'unionOfStringsContainingBraceChar' => [
                'code' => '<?php
                    /** @psalm-type T \'{\'|\'}\' */
                    class Foo {
                        /** @psalm-var T */
                        public static string $t;
                    }
                    $t = Foo::$t;
                ',
                'assertions' => [
                    '$t===' => '\'{\'|\'}\'',
                ],
            ],
            'unionOfStringsContainingGTChar' => [
                'code' => '<?php
                    /** @psalm-type T \'<\'|\'>\' */
                    class Foo {
                        /** @psalm-var T */
                        public static string $t;
                    }
                    $t = Foo::$t;
                ',
                'assertions' => [
                    '$t===' => '\'<\'|\'>\'',
                ],
            ],
            'unionOfStringsContainingBracketChar' => [
                'code' => '<?php
                    /** @psalm-type T \'(\'|\')\' */
                    class Foo {
                        /** @psalm-var T */
                        public static string $t;
                    }
                    $t = Foo::$t;
                ',
                'assertions' => [
                    '$t===' => '\'(\'|\')\'',
                ],
            ],
            'bareWordsCommentAfterType' => [
                'code' => '<?php
                    /**
                     * @psalm-type T string
                     *
                     * Lorem ipsum
                     */
                    class Foo {
                        /** @psalm-var T */
                        public static string $t;
                    }
                    $t = Foo::$t;
                ',
                'assertions' => [
                    '$t===' => 'string',
                ],
            ],
            'handlesTypeWhichEndsWithRoundBracket' => [
                'code' => '<?php
                    /**
                     * @psalm-type Foo=(iterable<mixed>)
                     */
                    class A {}
                    ',
            ],
            'commentAfterType' => [
                'code' => '<?php
                    /**
                     * @psalm-type TTest string
                     *
                     * This is a test class.
                     */
                    class Test {}',
            ],
            'multilineTypeWithComment' => [
                'code' => '<?php
                    /**
                     * @psalm-type PhoneType = array{
                     *    phone: string
                     * }
                     *
                     * Bar
                     */
                    class Foo {
                        /** @var PhoneType */
                        public static $phone;
                    }
                    $output = Foo::$phone;
                    ',
                'assertions' => [
                    '$output===' => 'array{phone: string}',
                ],
            ],
            'multilineTypeWithExtraSpace' => [
                'code' => '<?php
                    /**
                     * @psalm-type PhoneType = array{
                     *    phone: string, ' . '
                     * }
                     */
                    class Foo {
                        /** @var PhoneType */
                        public static $phone;
                    }
                    $output = Foo::$phone;
                    ',
            ],
            'combineAliasOfArrayAndArrayCorrectly' => [
                'code' => '<?php

                    /**
                     * @psalm-type C = array{c: string}
                     */
                    class A {}

                    /**
                     * @template F
                     */
                    class D {
                        /**
                         * @param F $data
                         */
                        public function __construct(public $data) {}
                    }


                    /**
                     * @psalm-import-type C from A
                     */
                    class G {

                        /**
                         * @param D<array{b: bool}>|D<C> $_doesNotWork
                         */
                        public function doesNotWork($_doesNotWork): void {
                            /** @psalm-check-type-exact $_doesNotWork = D<array{b: bool}|array{c: string}> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'forwardReferencedTypeAliasInSameDocblock' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Src;
                    /**
                     * @phpstan-type ParentType = array{child: ChildType}
                     * @phpstan-type ChildType = array{foo: string}
                     */
                    class Types {}
                    /** @phpstan-import-type ParentType from Types */
                    class Bar {
                        public function __construct(
                            /** @var ParentType */
                            public array $foo = ['child' => ['foo' => 'bla']],
                        ) {}
                    }
                    $_z = (new Bar)->foo;
                    PHP,
                'assertions' => [
                    '$_z===' => 'array{child: array{foo: string}}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'recursiveTypeAliasIsReadAtAnyDepth' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Input = array<string, string|Input> */
                    final class Request {
                        /** @param Input $input */
                        public static function first(array $input): string {
                            foreach ($input as $value) {
                                return is_array($value) ? self::first($value) : $value;
                            }
                            return '';
                        }

                        /** @return Input */
                        public static function all(): array {
                            return ['a' => ['b' => ['c' => ['d' => 'e']]]];
                        }
                    }
                    $all = Request::all();
                    $deep = $all['a']['b']['c'] ?? null;
                    PHP,
                'assertions' => [
                    '$all===' => 'array<string, Request::Input|string>',
                    '$deep===' => 'array<string, Request::Input|string>|null|string',
                ],
            ],
            'phpstanRecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    /** @phpstan-type Tree array{value: int, children: list<Tree>} */
                    final class Forest {
                        /** @param Tree $tree */
                        public static function sum(array $tree): int {
                            $sum = $tree['value'];
                            foreach ($tree['children'] as $child) {
                                $sum += self::sum($child);
                            }
                            return $sum;
                        }
                    }
                    echo Forest::sum(['value' => 1, 'children' => [['value' => 2, 'children' => []]]]);
                    PHP,
            ],
            'recursiveTypeAliasesNamingEachOther' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type A = array{b: B|null}
                     * @psalm-type B = array{a: A|null}
                     */
                    final class Pair {
                        /** @return A */
                        public static function get(): array {
                            return ['b' => ['a' => ['b' => null]]];
                        }
                    }
                    $next = Pair::get()['b']['a']['b'] ?? null;
                    PHP,
                'assertions' => [
                    '$next===' => 'array{a: Pair::A|null}|null',
                ],
            ],
            'recursiveTypeAliasUnfoldedByHandIsTheSameType' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type T = int|list<T>
                     * @psalm-type U = int|list<int|list<U>>
                     */
                    final class Same {
                        /** @param T $value */
                        public static function t(int|array $value): void { self::u($value); }
                        /** @param U $value */
                        public static function u(int|array $value): void { if (is_int($value)) { self::t($value); } }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'combineRecursiveTypeAliasesWithClosuresInTheirShapes' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type T = array{a: int|null|Closure(T): T, b?: T}
                     * @psalm-type V = array{a: int|null|Closure(V): V, b?: array{a: int|null|Closure(V): V, b?: V}}
                     */
                    final class Shapes {
                        /**
                         * @param T $t
                         * @param V $v
                         * @return T|V
                         */
                        public static function pick(bool $first, array $t, array $v): array {
                            $picked = $first ? $t : $v;
                            return $picked['b'] ?? $picked;
                        }
                    }
                    PHP,
            ],
            'compareRecursiveTypeAliases' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type A = non-empty-array<string, int|A>
                     * @psalm-type B = non-empty-array<string, string|B>
                     */
                    final class Values {
                        /**
                         * @param A $a
                         * @param B $b
                         */
                        public static function same(array $a, array $b): bool {
                            return $a === $b || $a == $b || in_array($a, [$b], true);
                        }
                    }
                    PHP,
            ],
            'assertRecursiveTypeAliasOnAnother' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type A = array<string, int|string|A>
                     * @psalm-type B = array<string, int|null|B>
                     */
                    final class Values {
                        /** @psalm-assert B $value */
                        public static function assertB(mixed $value): void {
                            if (!is_array($value)) {
                                throw new Exception();
                            }
                        }

                        /** @param A $a */
                        public static function narrow(array $a): void {
                            self::assertB($a);
                            /** @psalm-check-type-exact $a = array<string, int|B> */
                            self::takeB($a);
                        }

                        /** @param B $b */
                        public static function takeB(array $b): void {
                            echo count($b);
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'compareRecursiveTypeAliasWithAnother' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type A = array<string, int|string|A>
                     * @psalm-type B = array<string, int|null|B>
                     */
                    final class Values {
                        /**
                         * @param A $a
                         * @param B $b
                         */
                        public static function compare(array $a, array $b): void {
                            if ($a === $b) {
                                self::takeA($a);
                            }
                        }

                        /** @param A $a */
                        public static function takeA(array $a): void {
                            echo count($a);
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'filterRecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Input = array<string, string|Input> */
                    final class Query {
                        /** @return Input */
                        public static function get(): array { return ['a' => ['b' => '1']]; }
                    }
                    $ints = filter_var(Query::get(), FILTER_VALIDATE_INT, FILTER_FORCE_ARRAY);
                    PHP,
                'assertions' => [
                    '$ints===' => 'array<string, array<string, array<string, mixed>|false|int>|false|int>',
                ],
            ],
            'freshObjectOrRecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    final class Counter { public int $n = 0; }
                    /** @psalm-type Input = array<string, string|Input> */
                    final class Query {
                        /**
                         * @param Input $input
                         * @psalm-pure
                         */
                        public static function count(bool $new, array $input): int {
                            $value = $new ? new Counter() : $input;
                            if ($value instanceof Counter) {
                                $value->n = 1;
                                return $value->n;
                            }
                            return 0;
                        }
                    }
                    PHP,
            ],
            'replaceATemplateNextToARecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Input = array<string, string|Input> */
                    final class Query {
                        /** @param Input $input */
                        public static function count(array $input, string $key): int {
                            /**
                             * @template T
                             * @param T $value
                             */
                            $with = static function (mixed $value) use ($input, $key) {
                                $input[$key] = $value;
                                return $input;
                            };
                            $with_int = $with(1);
                            /** @psalm-check-type-exact $with_int = non-empty-array<string, 1|string|Input> */
                            $with_mixed = $with(json_decode('1'));
                            /** @psalm-check-type-exact $with_mixed = non-empty-array<string, mixed> */
                            return count($with_int) + count($with_mixed);
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
                'php_version' => '8.0',
            ],
            'recursiveTypeAliasInArrayFunctions' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Input = array<string, string|Input> */
                    final class Request {
                        /** @return Input */
                        public static function all(): array { return []; }
                    }
                    $all = Request::all();
                    $merged = array_merge($all, Request::all());
                    $replaced = array_replace_recursive($all, Request::all());
                    $sizes = array_map(static fn($v): int => is_array($v) ? count($v) : strlen($v), $all);
                    array_walk_recursive($all, static function (string $value): void { echo $value; });
                    PHP,
                'assertions' => [
                    '$merged===' => 'array<string, array<string, Request::Input|string>|string>',
                    '$replaced===' => 'array<string, array<string, Request::Input|string>|string>',
                    '$sizes===' => 'array<string, int<0, max>>',
                ],
            ],
            'mergeRecursiveTypeAliasContainingItselfUnderARequiredKey' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Node = array{value: int, next: Node} */
                    abstract class Chain {
                        /** @return Node */
                        abstract public static function get(): array;
                    }
                    /** @param class-string<Chain> $chain */
                    function merge(string $chain): array {
                        $merged = array_merge_recursive($chain::get(), $chain::get());
                        /** @psalm-check-type $merged = array<'next'|'value', int|non-empty-array<array-key, mixed>> */
                        return $merged;
                    }
                    PHP,
            ],
            'combineARecursiveTypeAliasWithEmptyAndOtherArrays' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Input = array<string, string|Input>
                     * @psalm-type Numbers = array{value: int, next: Numbers|null}
                     */
                    final class Request {
                        /**
                         * @param Input $input
                         * @return Input
                         */
                        public static function reset(array $input): array {
                            foreach ($input as $key => $value) {
                                if (is_string($value)) {
                                    $input[$key] = [];
                                }
                            }
                            $deep = $input['a']['b'] ?? null;
                            /** @psalm-check-type-exact $deep = array<string, Input|string>|string|null */
                            echo is_string($deep) ? $deep : '';
                            return $input;
                        }

                        /**
                         * @param Input $input
                         * @param Numbers $numbers
                         */
                        public static function replace(array $input, array $numbers): void {
                            $replaced = array_replace_recursive($input, $numbers);
                            $next = $replaced['next'] ?? null;
                            echo is_array($next) ? count($next) : 'none';
                        }
                    }
                    PHP,
            ],
            'typesComputedFromARecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Node = array{id: int, children: list<Node>}
                     * @psalm-type Document = array{nodes: Node['children'], previous?: Document}
                     * @psalm-type Values = array<string, int|Values>
                     * @psalm-type Row = array{value: value-of<Values>, next?: Row}
                     * @psalm-type Named = Node&array{name: string, parent?: Named}
                     */
                    final class Types {
                        /** @return Document */
                        public static function document(): array { return ['nodes' => []]; }
                        /** @return Row */
                        public static function row(): array { return ['value' => 1]; }
                        /** @return Named */
                        public static function named(): array { return ['id' => 1, 'children' => [], 'name' => 'a']; }
                    }
                    $nodes = Types::document()['previous']['nodes'] ?? null;
                    $value = Types::row()['next']['value'] ?? null;
                    $name = Types::named()['parent']['name'] ?? null;
                    PHP,
                'assertions' => [
                    '$nodes===' => 'list<Types::Node>|null',
                    '$value===' => 'array<string, Types::Values|int>|int|null',
                    '$name===' => 'null|string',
                ],
            ],
            'templateDefaultInARecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @template D = T
                     */
                    interface Box {
                        /** @return D */
                        public function get(): mixed;
                    }
                    /**
                     * @psalm-type Leaf = array{value: int, leaf?: Leaf}
                     * @psalm-type Tree = Box<Tree|null>|array<string, Box<Leaf>>
                     */
                    final class Boxes {
                        /** @param Tree $tree */
                        public static function show(Box|array $tree): void {
                            if (is_array($tree)) {
                                foreach ($tree as $box) { echo $box->get()['value']; }
                            } else {
                                $inner = $tree->get();
                                if ($inner !== null) { self::show($inner); }
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalTemplateDefaultInARecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @template D = (T is array<string, mixed> ? 1 : 2)
                     */
                    interface Box {
                        /** @return D */
                        public function get(): mixed;
                    }
                    /** @psalm-type Rec = array{b: int, box: Box<array{x: int, r?: Rec}>} */
                    final class Boxes {
                        /** @param Rec $a */
                        public static function show(array $a): int {
                            $v = $a['box']->get();
                            /** @psalm-check-type-exact $v = 1|2 */
                            return $v;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['InvalidDocblock'],
                'php_version' => '8.0',
            ],
            'selfInARecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Link = array{item: self, next?: Link} */
                    class Item {
                        public string $name = 'a';

                        /** @param Link $link */
                        public function add(array $link): void {
                            $item = $link['next']['next']['item'] ?? null;
                            echo $item === null ? '' : $item->name;
                        }
                    }
                    final class Special extends Item {}
                    (new Item())->add(['item' => new Special(), 'next' => ['item' => new Item()]]);
                    PHP,
            ],
            'recursiveTypeAliasOfArraysOfMixedInALoop' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Tree = array{a: array<string, mixed>, b?: array<string, Tree>} */
                    final class Trees {
                        /** @return Tree */
                        public static function get(): array { return ['a' => []]; }
                    }
                    $values = null;
                    foreach (Trees::get() as $values) {
                        foreach ($values as $values) {}
                    }
                    PHP,
                'assertions' => ['$values===' => 'array<string, array<string, mixed>|mixed>|mixed'],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'recursiveTypeAliasOfAClassStringMapOfMixedInALoop' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Tree = array{a: class-string-map<T, mixed>, b?: array<string, Tree>} */
                    final class Trees {
                        /** @return Tree */
                        public static function get(): array { return ['a' => []]; }
                    }
                    $values = null;
                    foreach (Trees::get() as $values) {
                        foreach ($values as $values) {}
                    }
                    PHP,
                'assertions' => ['$values===' => 'array<string, array<string, mixed>|mixed>|mixed'],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'recursiveTypeAliasBeforeAClassStringMapOfMixedInALoop' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Tree = array{b?: array<string, Tree>, a: class-string-map<T, mixed>} */
                    final class Trees {
                        /** @return Tree */
                        public static function get(): array { return ['a' => []]; }
                    }
                    $values = null;
                    foreach (Trees::get() as $values) {
                        foreach ($values as $values) {}
                    }
                    PHP,
                'assertions' => ['$values===' => 'array<string, array<string, mixed>|mixed>|mixed'],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'recursiveTypeAliasNextToMixedAndAnArrayInAShape' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Tree = array{a?: Tree, b?: mixed, c?: array<string, list<int>>} */
                    final class Trees {
                        /** @return Tree */
                        public static function get(): array { return []; }
                    }
                    $value = null;
                    foreach (Trees::get() as $value) {}
                    PHP,
                'assertions' => [
                    '$value===' => 'array<string, array<int<0, max>|string, int|list<int>|mixed>|mixed>|mixed|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'recursiveTypeAliasBeforeMixedInAnUnsealedShape' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Tree = array{a?: Tree, b?: mixed, ...<string, array<string, int>>} */
                    final class Trees {
                        /** @return Tree */
                        public static function get(): array { return []; }
                    }
                    $value = null;
                    foreach (Trees::get() as $value) {}
                    PHP,
                'assertions' => [
                    '$value===' => 'array<string, array<string, int|mixed>|int|mixed>|mixed|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'recursiveTypeAliasAfterMixedInAnUnsealedShape' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Tree = array{b?: mixed, a?: Tree, ...<string, array<string, int>>} */
                    final class Trees {
                        /** @return Tree */
                        public static function get(): array { return []; }
                    }
                    $value = null;
                    foreach (Trees::get() as $value) {}
                    PHP,
                'assertions' => [
                    '$value===' => 'array<string, array<string, int|mixed>|int|mixed>|mixed|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'narrowedMixedNextToARecursiveTypeAliasInAColumn' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Tree = array{node?: Tree} */
                    final class Trees {
                        /** @return Tree */
                        public static function get(): array { return ['node' => []]; }
                    }
                    /** @var mixed $filled */
                    $filled = 1;
                    /** @var mixed $empty */
                    $empty = 0;
                    if (!$filled || $empty) { exit; }
                    $column = rand(0, 1) ? 'node' : 'x';
                    $filled_nodes = array_column([Trees::get() + ['x' => $filled]], $column);
                    $empty_nodes = array_column([Trees::get() + ['x' => $empty]], $column);
                    PHP,
                'assertions' => [
                    '$filled_nodes===' => 'list{0?: mixed}',
                    '$empty_nodes===' => 'list{0?: mixed}',
                ],
            ],
            'mixedNextToARecursiveTypeAliasInAnyOrder' => [
                'code' => <<<'PHP'
                    <?php
                    /** @var mixed $mixed */
                    $mixed = 1;
                    $first = $last = null;
                    foreach ([$_GET['a'], $mixed, 3] as $first) {}
                    foreach ([$_GET['a'], 3, $mixed] as $last) {}
                    PHP,
                'assertions' => [
                    '$first===' => '3|array<int|non-empty-string, Psalm\RecursiveTypes::RequestInput>|mixed|string',
                    '$last===' => '3|array<int|non-empty-string, Psalm\RecursiveTypes::RequestInput>|mixed|string',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'recursiveTypeAliasRefusedForStaticIsMixed' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Chain = array{item: static, next?: Chain} */
                    abstract class Link {
                        /** @param Chain $chain */
                        public function set(array $chain): void {}
                    }
                    final class Last extends Link {}
                    (new Last())->set(['item' => new Last()]);
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['InvalidDocblock'],
            ],
            'typeAliasRefusedForItselfWithoutATypeAroundIsMixed' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Loop = Loop|int
                     * @psalm-type Keys = array<key-of<Keys>, int>
                     * @psalm-import-type There from Second
                     * @psalm-type Here = There|int
                     */
                    final class First {
                        /** @return Loop */
                        public static function loop() { return 1; }
                        /** @return Keys */
                        public static function keys() { return []; }
                        /** @return There */
                        public static function there() { return 1; }
                        /** @return list<Loop> */
                        public static function loops(): array { return []; }
                    }
                    /**
                     * @psalm-import-type Here from First
                     * @psalm-type There = Here|string
                     */
                    final class Second {}
                    $loop = First::loop();
                    $keys = First::keys();
                    $there = First::there();
                    $loops = First::loops();
                    PHP,
                'assertions' => [
                    '$loop===' => 'mixed',
                    '$keys===' => 'mixed',
                    '$there===' => 'mixed',
                    '$loops===' => 'list<mixed>',
                ],
                'ignored_issues' => ['InvalidDocblock', 'InvalidTypeImport', 'MixedAssignment'],
            ],
            'invalidTypeImportsSuppressedByTheClass' => [
                'code' => '<?php
                    final class A {}

                    /**
                     * @psalm-import-type Missing from A
                     * @psalm-suppress InvalidTypeImport
                     */
                    final class NotDefined {}

                    /**
                     * @psalm-import-type Missing
                     * @psalm-suppress InvalidTypeImport
                     */
                    final class Malformed {}

                    /**
                     * @psalm-import-type T from Unknown
                     * @psalm-suppress UndefinedDocblockClass
                     */
                    interface FromUnknownClass {}

                    /**
                     * @psalm-import-type Missing from A
                     * @psalm-suppress InvalidTypeImport
                     */
                    trait InATrait {}',
            ],
            'typeImportedFromAClassTheFileChecks' => [
                'code' => '<?php
                    if (!class_exists("Unknown")) {
                        exit;
                    }

                    /** @psalm-import-type T from Unknown */
                    final class A {}',
            ],
            'recursiveTypeAliasInAnEarlierDocblock' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Tree = array{value: int, children: list<Tree>} */
                    /** @psalm-type Name = string */
                    final class Forest {
                        /**
                         * @param Tree $tree
                         * @param Name $name
                         */
                        public static function first(array $tree, string $name): int {
                            echo $name;
                            return $tree['children'][0]['children'][0]['value'] ?? 0;
                        }
                    }
                    $first = Forest::first(['value' => 1, 'children' => [['value' => 2, 'children' => []]]], 'a');
                    PHP,
                'assertions' => [
                    '$first===' => 'int',
                ],
            ],
            'parentInARecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    class Node {}
                    /** @psalm-type Chain = array{item: parent, next?: Chain} */
                    class Link extends Node {}
                    /** @psalm-import-type Chain from Link */
                    final class Reader extends Link {
                        /** @param Chain $chain */
                        public static function read(array $chain): void {
                            echo count($chain);
                        }

                        public static function run(): void {
                            self::read(['item' => new Node(), 'next' => ['item' => new Node()]]);
                        }
                    }
                    PHP,
            ],
            'staticNextToARecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Thunk = int|Closure(Thunk): Thunk */
                    final class Builder {
                        /** @param (Closure(static): void)|Thunk $column */
                        public function where(int|Closure $column): void {}

                        public function extra(): void {}

                        public function run(): void {
                            $this->where(function ($query): void {
                                if ($query instanceof self) {
                                    $query->extra();
                                }
                            });
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertTypeAliasNestedInAnotherRecursiveOne' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template-covariant T */
                    final class Box {}
                    /**
                     * @psalm-type T0 = string|array<string, int|string|T0|list<int>>|Closure(null|T2): (int|null|T1|array<string, int|null|T0>)
                     * @psalm-type T1 = int|string|Box<int|null|T1>|Box<T1|Closure(int): (T2)>
                     * @psalm-type T2 = array<string, T0>
                     * @psalm-type V0 = string|array<string, int|string|array<string, int|string|V0|array<array-key, int>>|Closure(null|V2): (int|null|V1|array<array-key, int|null|V0>|string)|list<int>>|Closure(null|array<string, V0>): (int|null|V1|array<array-key, int|null|V0>)
                     * @psalm-type V1 = int|string|Box<int|null|string|Box<int|null|V1>|Box<V1|Closure(int): (V2|string)|string>>|Box<int|string|Box<int|null|V1>|Box<V1|Closure(int): (V2)|string>|Closure(int): (array<string, V0|string>)>
                     * @psalm-type V2 = array<string, V0>
                     */
                    final class Values {
                        /** @psalm-assert T1 $value */
                        public static function assertT1(mixed $value): void {}

                        /** @param V1 $value */
                        public static function narrow($value): void {
                            self::assertT1($value);
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateIntersectedWithAShapeOfARecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Tree = array{value: int, name?: string, child?: Tree}
                     * @psalm-type Input = array<string, int|Input>
                     */
                    final class Values {
                        /**
                         * @template T of array
                         * @param T $data
                         */
                        public static function any(array $data): int {
                            /** @var T&array{id: Tree} $data */
                            return $data['id']['value'];
                        }

                        /**
                         * @template T of Input
                         * @param T $data
                         */
                        public static function input(array $data): int {
                            /** @var T&array{id: Tree} $data */
                            return $data['id']['value'];
                        }
                    }
                    PHP,
            ],
            'recursiveTypeAliasBoundingAStarProjectedTemplate' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Item = array{children: Items|null}
                     * @psalm-type Items = non-empty-array<int, Item|string>
                     */
                    final class Tree {}
                    /**
                     * @psalm-import-type Items from Tree
                     * @template TFirst of Items
                     * @template TSecond of Items
                     */
                    final class Pair {
                        /** @param TFirst $value */
                        public function setFirst(array $value): void {}
                    }
                    /** @param Pair<list{'a'}, *> $pair */
                    function fill(Pair $pair): void {
                        $pair->setFirst(['a']);
                    }
                    PHP,
            ],
            'replaceAnyArrayRecursivelyWithARecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Lists = list<Lists|string> */
                    final class Merge {
                        /** @param Lists $lists */
                        public static function into(array $any, array $lists): void {
                            $merged = array_replace_recursive($any, $lists);
                            echo count($merged);
                        }
                    }
                    PHP,
            ],
            'recursiveTypeAliasOfObjectsAndClosures' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }
                    /**
                     * @psalm-type Nested = null|Box<Nested>
                     * @psalm-type Thunk = int|Closure(): Thunk
                     */
                    final class Run {
                        /** @param Nested $box */
                        public static function open(?Box $box): void {
                            while ($box !== null) { $box = $box->value; }
                        }
                        /** @param Thunk $thunk */
                        public static function call(int|Closure $thunk): int {
                            while ($thunk instanceof Closure) { $thunk = $thunk(); }
                            return $thunk;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'recursiveTypeAliasGivenToATemplateInAListOrAnOptionalItem' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T */
                    interface Box {
                        /** @return list<T> */
                        public function all(): array;
                        /** @return array{a?: T} */
                        public function shape(): array;
                    }
                    /** @psalm-type Nested = null|Box<Nested> */
                    final class Run {
                        /** @param Nested $box */
                        public static function f(?Box $box): void {
                            if ($box === null) { return; }
                            if ($box->all() === []) { echo 'empty'; }
                            if (!array_key_exists('a', $box->shape())) { echo 'no a'; }
                        }
                    }
                    PHP,
            ],
            'typeAliasResolvesForwardReferenceWithinSameDocblock' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Barrr;

                    /**
                     * @psalm-type _C=array{c:_CC}
                     * @psalm-type _CC=float
                     */
                    class A {
                        /**
                         * @param _C $arr
                         */
                        public function foo(array $arr) : void {
                            /** @psalm-check-type-exact $arr = array{c: float} */;
                        }
                    }
                    PHP,
            ],
            'importShadowingNotTreatedAsLocalDependency' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Probe;
                    /** @psalm-type T = int */
                    class Source {}
                    /**
                     * @psalm-import-type T from Source
                     * @psalm-type Wrap = array{v:T}
                     * @psalm-type T = string
                     */
                    class Types {
                        /** @return T */
                        public function direct(int $x) {
                            return $x;
                        }
                        /** @return Wrap */
                        public function wrapped(int $x): array {
                            return ['v' => $x];
                        }
                    }
                    $_direct = (new Types)->direct(1);
                    $_wrapped = (new Types)->wrapped(1);
                    PHP,
                'assertions' => [
                    '$_direct===' => 'int',
                    '$_wrapped===' => 'array{v: int}',
                ],
            ],
            'callableParamDollarSuffixStrippedForDependencyDetection' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Probe2;
                    /**
                     * @psalm-type A = callable(B$x):void
                     * @psalm-type B = int
                     */
                    class C {
                        /** @param A $a */
                        public function foo($a): void {}
                    }
                    PHP,
            ],
            'closureCallableSyntaxNotTreatedAsAliasReference' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Probe3;
                    /**
                     * @psalm-type Closure = Handler
                     * @psalm-type Handler = Closure():void
                     */
                    class C {
                        /** @param Closure $c */
                        public function foo($c): void {}
                    }
                    PHP,
            ],
            'duplicateTypeAliasKeepsLastDeclarationAfterReordering' => [
                'code' => <<<'PHP'
                    <?php
                    namespace DupOrder;
                    /**
                     * @phpstan-type A = B
                     * @psalm-type A = int
                     * @psalm-type B = string
                     */
                    class C {
                        /**
                         * @param A $a
                         */
                        public function foo($a): void {
                            /** @psalm-check-type-exact $a = int */;
                        }
                    }
                    PHP,
            ],
            'typeAliasKeyNameNotTreatedAsDependency' => [
                'code' => <<<'PHP'
                    <?php
                    namespace KeyDep;
                    /**
                     * @psalm-type A = array{b: B}
                     * @psalm-type B = array{A?: string}
                     */
                    class C {
                        /**
                         * @param A $a
                         */
                        public function foo(array $a): void {
                            /** @psalm-check-type-exact $a = array{b: array{A?: string}} */;
                        }
                    }
                    PHP,
            ],
            'importFromEnum' => [
                'code' => <<<'PHP'
                <?php
                /** @psalm-type _Foo = array{foo: string} */
                enum E {}
                /**
                 * @psalm-import-type _Foo from E
                 */
                class C {
                    /** @param _Foo $foo */
                    public function f(array $foo): void {
                        echo $foo['foo'];
                    }
                }
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'importFromAnUndefinedClassWithTheIssueSuppressed' => [
                'code' => <<<'PHP'
                <?php
                /** @psalm-import-type Price from Prices */
                final class Product {
                    /** @param Price $price */
                    public function setPrice($price): void {}
                }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['UndefinedDocblockClass'],
            ],
            'typeOfAnImportThatFailsIsNotKnown' => [
                'code' => '<?php
                    final class Prices {}

                    /**
                     * @psalm-import-type Price from Prices
                     * @psalm-import-type Tax from Taxes
                     */
                    final class Product {
                        /** @var Price */
                        public array $price = [];

                        /**
                         * @param Price $price
                         * @param Tax $tax
                         * @param list<Tax> $taxes
                         * @return Price
                         */
                        public function f(array $price, array $tax, array $taxes): array {
                            echo count($tax), $price["amount"];

                            foreach ($taxes as $other_tax) {
                                echo $other_tax["rate"];
                            }

                            $this->price = ["amount" => 1];
                            $this->f([], ["rate" => 1], [[]]);

                            return [];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'InvalidTypeImport',
                    'UndefinedDocblockClass',
                    'MixedArgument',
                    'MixedArrayAccess',
                    'MixedAssignment',
                ],
            ],
            'keyOfAndValueOfAnImportThatFailsAreNotKnown' => [
                'code' => '<?php
                    final class Prices {}

                    /** @psalm-import-type Price from Prices */
                    final class Product {
                        /**
                         * @param key-of<Price> $key
                         * @param value-of<Price> $value
                         */
                        public function f(string $key, int $value): string {
                            echo $value;

                            return $key;
                        }
                    }

                    $key = (new Product)->f("amount", 1);',
                'assertions' => [],
                'ignored_issues' => [
                    'InvalidTypeImport',
                    'MixedArgument',
                    'MixedAssignment',
                    'MixedReturnStatement',
                ],
            ],
            'keysOfAnImportThatFailsInAnotherAlias' => [
                'code' => '<?php
                    final class Prices {}

                    /**
                     * @psalm-import-type Price from Prices
                     * @psalm-type Wrapped = Price
                     * @psalm-type Maybe = Price|array{amount: int}
                     * @psalm-type Same<T> = T
                     * @psalm-type Bound<T of Price> = T
                     */
                    final class Product {}

                    /** @template T */
                    interface Box {}

                    /**
                     * @psalm-import-type Price from Prices
                     * @implements Box<key-of<Price>>
                     */
                    final class PriceBox implements Box {}

                    /**
                     * @psalm-import-type Wrapped from Product
                     * @psalm-import-type Maybe from Product
                     * @implements Box<key-of<Wrapped>>
                     */
                    final class WrappedBox implements Box {
                        /** @return key-of<Maybe> */
                        public function key(): string {
                            return "amount";
                        }
                    }

                    /**
                     * @psalm-import-type Price from Prices
                     * @psalm-import-type Same from Product
                     * @implements Box<key-of<Same<Price>>>
                     */
                    final class SameBox implements Box {}

                    /**
                     * @psalm-import-type Bound from Product
                     * @implements Box<key-of<Bound>>
                     */
                    final class BoundBox implements Box {}',
                'assertions' => [],
                'ignored_issues' => ['InvalidTypeImport'],
            ],
            'typeOfAnImportThatFailsThroughOtherImportsIsNotKnown' => [
                'code' => '<?php
                    final class Prices {}

                    /** @psalm-import-type Price from Prices */
                    final class Importing {}

                    /** @psalm-import-type Price from Second */
                    final class First {}

                    /** @psalm-import-type Price from First */
                    final class Second {}

                    /**
                     * @psalm-type Price = array{amount: int}
                     * @psalm-import-type Price from self as Line
                     */
                    final class Itself {
                        /** @param Line $line */
                        public function f(array $line): void {
                            $this->f([]);
                        }
                    }

                    /** @template T */
                    interface Box {}

                    /**
                     * @psalm-import-type Price from Importing
                     * @implements Box<key-of<Price>>
                     */
                    final class PriceBox implements Box {
                        /**
                         * @param Price $price
                         * @param key-of<Price> $key
                         */
                        public function f(array $price, string $key): void {
                            $this->f([], "amount");
                        }
                    }

                    /**
                     * @psalm-import-type Price from First
                     * @implements Box<key-of<Price>>
                     */
                    final class CycleBox implements Box {
                        /**
                         * @param Price $price
                         * @param key-of<Price> $key
                         */
                        public function f(array $price, string $key): void {
                            $this->f([], "amount");
                        }

                        /** @psalm-assert !Price $value */
                        public function isNot(mixed $value): void {
                            if (is_array($value)) {
                                throw new Exception();
                            }
                        }

                        public function g(int|array $value): int {
                            $this->isNot($value);

                            return is_int($value) ? $value : 0;
                        }
                    }

                    /**
                     * @psalm-import-type Line from Itself
                     * @implements Box<key-of<Line>>
                     */
                    final class LineBox implements Box {}',
                'assertions' => [],
                'ignored_issues' => ['InvalidTypeImport', 'UndefinedDocblockClass'],
                'php_version' => '8.0',
            ],
            'assertionsOfAnImportThatFailsSayNothing' => [
                'code' => '<?php
                    final class Prices {}

                    /** @psalm-import-type Price from Prices */
                    final class Checks {
                        /** @psalm-assert !Price $value */
                        public function isNot(mixed $value): void {
                            if (is_array($value)) {
                                throw new Exception();
                            }
                        }

                        /** @psalm-assert !value-of<Price> $value */
                        public function isNoAmount(mixed $value): void {
                            if (is_array($value)) {
                                throw new Exception();
                            }
                        }

                        /**
                         * @template T of Price
                         * @param list<T> $prices
                         * @psalm-assert !T $value
                         */
                        public function isNoneOf(mixed $value, array $prices): void {
                            if (in_array($value, $prices, true)) {
                                throw new Exception();
                            }
                        }

                        /** @psalm-assert-if-true Price["amount"] $value */
                        public function isTheAmount(mixed $value): bool {
                            return is_array($value);
                        }

                        /** @psalm-assert-if-true Price $value */
                        public function is(mixed $value): bool {
                            return is_array($value);
                        }

                        /** @psalm-assert-if-true value-of<Price> $value */
                        public function isAmount(mixed $value): bool {
                            return is_array($value);
                        }

                        /** @psalm-assert-if-true Price|int $value */
                        public function isPriceOrInt(mixed $value): bool {
                            return is_array($value) || is_int($value);
                        }
                    }

                    function f(Checks $checks, int|array $value): int {
                        $checks->isNot($value);
                        $checks->isNoAmount($value);
                        $checks->isNoneOf($value, []);

                        return is_int($value) ? $value : 0;
                    }

                    function g(Checks $checks, int|string $value): string {
                        if (!$checks->is($value) || !$checks->isAmount($value)) {
                            return (string) $value;
                        }

                        return "price";
                    }

                    function i(Checks $checks, int|string $value): int {
                        return $checks->isTheAmount($value) ? 0 : strlen((string) $value);
                    }

                    function h(Checks $checks, int|string $value): int {
                        if ($checks->is($value)) {
                            return 0;
                        }

                        if ($checks->isPriceOrInt($value)) {
                            return is_string($value) ? 1 : $value;
                        }

                        return strlen($value);
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidTypeImport'],
                'php_version' => '8.0',
            ],
            'inheritorsOfAnImportThatFailsAreNotKnown' => [
                'code' => '<?php
                    final class Prices {}

                    /**
                     * @psalm-import-type Shapes from Prices
                     * @psalm-inheritors Shapes
                     */
                    interface Shape {}

                    final class Square implements Shape {}',
                'assertions' => [],
                'ignored_issues' => ['InvalidTypeImport'],
            ],
            'importFromAReservedNameWithTheIssueSuppressed' => [
                'code' => <<<'PHP'
                <?php
                /** @psalm-import-type Price from string */
                final class Product {
                    /** @param Price $price */
                    public function setPrice($price): void {}
                }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['ReservedWord'],
            ],
            'importFromTrait' => [
                'code' => <<<'PHP'
                <?php
                /** @psalm-type _Foo = array{foo: string} */
                trait T {}

                /** @psalm-import-type _Foo from T */
                class C {
                    /** @param _Foo $foo */
                    public function f(array $foo): void {
                        echo $foo['foo'];
                    }
                }
                PHP,
            ],
            'inlineComments' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Foo=array{
                     *   a: string, // comment
                     *   b: string, // comment
                     * }
                     */
                    class A {
                        /**
                         * @psalm-param Foo $foo
                         */
                        public function bar(array $foo): void {}
                    }
                PHP,
            ],
            'typeWithMultipleSpaces' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Foo      =     string
                     * @psalm-type Bar           int
                     */
                    class A {
                        /**
                         * @psalm-param Foo $foo
                         * @psalm-param Bar $bar
                         */
                        public function bar(string $foo, int $bar): void {}
                    }
                PHP,
            ],
            'checkTypeOverSeveralDocblockLines' => [
                'code' => '<?php
                    function f(): void {
                        $response = ["status" => 0, "message" => "success"];

                        /**
                         * @psalm-check-type $response = array{
                         *   status: int,
                         *   message: string
                         * }
                         */
                        echo json_encode($response);
                    }',
            ],
            'checkTypeExactOverSeveralDocblockLines' => [
                'code' => '<?php
                    function f(): void {
                        $response = ["status" => 0, "message" => "success"];

                        /**
                         * @psalm-check-type-exact $response = array{
                         *   message: "success",
                         *   status: 0
                         * }
                         */
                        echo json_encode($response);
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
            'importedTypeAliasOfAnArrayMixedWithAnObjectInAnIntersection' => [
                'code' => '<?php
                    /**
                     * @psalm-type X = array{x: int}
                     */
                    class A {}

                    /**
                     * @psalm-import-type X from A
                     * @psalm-type Q = X&Countable
                     */
                    class B {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:21 - Intersection types must be all objects or all keyed array',
            ],
            'typeImportNamedLikeAnExistingClass' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @psalm-type Phone = array{phone: string}
                         */
                        final class Phone {}
                    }

                    namespace B {
                        use A\Phone;

                        /**
                         * @psalm-import-type Phone from Phone
                         */
                        final class User {}
                    }',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:47 - Type alias Phone imported from A\Phone is named like the class A\Phone',
            ],
            'typeAliasUsingTheTemplateOfItsClassInANamespace' => [
                'code' => '<?php
                    namespace Some\\Ns;

                    interface DataInner {}

                    /**
                     * @template T of object
                     *
                     * @psalm-type DataType=array<class-string<T>, DataInner>
                     */
                    final class Data {
                        /**
                         * @var DataType
                         */
                        private array $inner = [];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:11:21 - Type alias DataType cannot use the template T of its class',
            ],
            'typeAliasUsingTheTemplateOfItsClassAsTheValueOfAShapeKeyOfTheSameName' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-type Shape = array{T: T}
                     */
                    final class Box {
                        /**
                         * @var Shape
                         */
                        public array $shape = [];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:6:21 - Type alias Shape cannot use the template T of its class',
            ],
            'templateBoundOfAnImportedAliasRefusesAnotherArray' => [
                'code' => '<?php
                    /** @psalm-type Point = array{x: int} */
                    final class Types {}

                    /** @psalm-import-type Point from Types */
                    final class Reader {
                        /**
                         * @template T of array<string, bool>|Point
                         * @param T $value
                         */
                        public static function one(array $value): void {}
                    }

                    Reader::one(["x" => "a"]);',
                'error_message' => 'expects array<string, bool|int>, but array{x: \'a\'} provided',
            ],
            'typeAliasUsingTheTemplateOfItsClassAfterAClassStringMapBindingTheSameName' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-type Shape = array{map: class-string-map<T as Exception, T>, other: T}
                     */
                    final class Box {
                        /**
                         * @var Shape
                         */
                        public array $shape;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:6:21 - Type alias Shape cannot use the template T of its class',
            ],
            'typeAliasUsingTheTemplateOfItsClassWithoutANamespace' => [
                'code' => '<?php
                    interface DataInner {}

                    /**
                     * @template T of object
                     *
                     * @psalm-type DataType=array<class-string<T>, DataInner>
                     */
                    final class Data {
                        /**
                         * @var DataType
                         */
                        private array $inner = [];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:9:21 - Type alias DataType cannot use the template T of its class',
            ],
            'invalidTypeAlias' => [
                'code' => '<?php
                    namespace Barrr;

                    /**
                     * @psalm-type CoolType = A|B>
                     */

                    class A {}',
                'error_message' => 'InvalidDocblock',
            ],
            'typeAliasInTKeyedArray' => [
                'code' => '<?php
                    namespace Barrr;

                    /**
                     * @psalm-type aType null|"a"|"b"|"c"|"d"
                     */

                    /** @psalm-return array{0:bool,1:aType} */
                    function f(): array {
                        return [(bool)rand(0,1), rand(0,1) ? "z" : null];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'classTypeAliasInvalidReturn' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-type PhoneType = array{phone: string} */
                    class Phone {
                        /** @psalm-return PhoneType */
                        public function toArray(): array {
                            return ["phone" => "Nokia"];
                        }
                    }

                    /** @psalm-type NameType = array{name: string} */
                    class Name {
                        /** @psalm-return NameType */
                        function toArray(): array {
                            return ["name" => "Matt"];
                        }
                    }

                    /**
                     * @psalm-import-type PhoneType from Phone as PhoneType2
                     * @psalm-import-type NameType from Name as NameType2
                     *
                     * @psalm-type UserType = PhoneType2&NameType2
                     */
                    class User {
                        /** @psalm-return UserType */
                        function toArray(): array {
                            return array_merge(
                                (new Name)->toArray(),
                                ["foo" => "bar"]
                            );
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'offsetAccessOfATypeAliasInAPseudoMethodParamIsChecked' => [
                'code' => '<?php
                    /**
                     * @psalm-type Row = array{id: int, name: string}
                     * @method void set(Row["id"] $v)
                     */
                    final class Magic {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    (new Magic())->set("x");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:40 - Argument 1 of set expects int, but \'x\' provided',
            ],
            'offsetAccessOfAnImportedTypeAliasWithoutTheOffset' => [
                'code' => '<?php
                    /** @psalm-type Row = array{id: int} */
                    final class Schema {}

                    /** @psalm-import-type Row from Schema */
                    final class Repo {
                        /** @return Row["name"] */
                        public function name() {
                            return 1;
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37 - array{id: int} has no offset \'name',
            ],
            'offsetAccessOfATypeAliasTakesOneOffset' => [
                'code' => '<?php
                    /** @psalm-type Row = array{id: int} */
                    final class Schema {}

                    /** @psalm-import-type Row from Schema */
                    final class Repo {
                        /** @return Row["id", "name"] */
                        public function name() {
                            return 1;
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25 - A type alias takes one offset in brackets, as Row[K] in docblock for Repo::name',
            ],
            'importedClassTypeAliasWithTemplatesChecksItsArguments' => [
                'code' => '<?php
                    /** @psalm-type Pair<T> = array{T, T} */
                    final class Types {}

                    /** @psalm-import-type Pair from Types */
                    final class Importer {
                        /** @param Pair<int> $pair */
                        public static function sum(array $pair): int {
                            return $pair[0] + $pair[1];
                        }
                    }

                    Importer::sum(["a", "b"]);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:35 - Argument 1 of Importer::sum expects list{int, int}, but list{\'a\', \'b\'} provided',
            ],
            'classTypeAliasWithTemplatesGivenTooManyArguments' => [
                'code' => '<?php
                    /** @psalm-type Pair<T> = array{T, T} */
                    final class Types {
                        /** @return Pair<int, string> */
                        public static function pair(): array {
                            return [1, 2];
                        }
                    }',
                'error_message' => 'TooManyTemplateParams - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:37 - Type alias Pair has too many template params, expecting 1',
            ],
            'importedClassTypeAliasWithTemplatesGivenTooManyArguments' => [
                'code' => '<?php
                    /** @psalm-type Pair<T> = array{T, T} */
                    final class Types {}

                    /** @psalm-import-type Pair from Types */
                    final class Importer {
                        /** @param Pair<int, string> $pair */
                        public static function sum(array $pair): int {
                            return $pair[0] + $pair[1];
                        }
                    }',
                'error_message' => 'TooManyTemplateParams - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36 - Type alias Pair has too many template params, expecting 1',
            ],
            'typeAliasWithTemplatesImportedFromAClassThatImportsItGivenTooManyArguments' => [
                'code' => '<?php
                    /** @psalm-type Pair<T> = array{T, T} */
                    final class Declaring {}

                    /** @psalm-import-type Pair from Declaring */
                    final class Importing {}

                    /** @psalm-import-type Pair from Importing */
                    final class Reader {
                        /** @param Pair<int, string> $pair */
                        public function read(array $pair): void {}
                    }',
                'error_message' => 'TooManyTemplateParams - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - Type alias Pair has too many template params, expecting 1',
            ],
            'typeAliasWithTemplatesGivenAnArgumentOutsideTheBound' => [
                'code' => '<?php
                    /** @psalm-type Num<T of int> = array{v: T} */
                    final class Types {
                        /** @return Num<string> */
                        public static function f(): array {
                            return ["v" => "a"];
                        }
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:37 - Template param T of type alias Num expects type int, type string given',
            ],
            'typeAliasWithTemplatesGivenAnArgumentOutsideABoundWithABracketInAString' => [
                'code' => '<?php
                    /** @psalm-type Gt<T of \'a>b\'|\'c\'> = array{v: T} */
                    final class Types {
                        /** @return Gt<\'d\'> */
                        public static function f(): array {
                            return ["v" => "d"];
                        }
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:37 - Template param T of type alias Gt expects type \'a>b\'|\'c\', type \'d\' given',
            ],
            'importedTypeAliasWithTemplatesGivenAnArgumentOutsideTheBound' => [
                'code' => '<?php
                    /** @psalm-type Num<T of int> = array{v: T} */
                    final class Types {}

                    /** @psalm-import-type Num from Types */
                    final class User {
                        /** @return Num<string> */
                        public static function f(): array {
                            return ["v" => "a"];
                        }
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37 - Template param T of type alias Num expects type int, type string given',
            ],
            'typeAliasWithTemplatesGivenAnUndefinedClassForATemplateItDoesNotUse' => [
                'code' => '<?php
                    /** @psalm-type Tagged<T, U> = array{v: T} */
                    final class Types {
                        /** @return Tagged<int, NotAClass> */
                        public static function f(): array {
                            return ["v" => 1];
                        }
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:37 - Docblock-defined class, interface or enum named NotAClass does not exist',
            ],
            'importedTypeAliasWithTemplatesGivenAnUndefinedClassForATemplateItDoesNotUse' => [
                'code' => '<?php
                    /** @psalm-type Tagged<T, U> = array{v: T} */
                    final class Types {}

                    /** @psalm-import-type Tagged from Types */
                    final class User {
                        /** @return Tagged<int, NotAClass> */
                        public static function f(): array {
                            return ["v" => 1];
                        }
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37 - Docblock-defined class, interface or enum named NotAClass does not exist',
            ],
            'typeAliasWithTemplatesOutsideAClass' => [
                'code' => '<?php
                    /** @psalm-type Pair<T> = array{T, T} */
                    $x = 1;',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Type alias Pair has templates, which only a type alias of a class can have',
            ],
            'classTypeAliasWithTemplatesReferringToItself' => [
                'code' => '<?php
                    /** @psalm-type Tree<T> = array{value: T, children: list<Tree<T>>} */
                    final class Types {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Type alias Tree has templates, so it cannot refer to itself',
            ],
            'classTypeAliasesWithTemplatesImportingEachOther' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type Branch from Branches
                     * @psalm-type Node<T> = array{value: T, branch: Branch<T>|null}
                     */
                    final class Nodes {
                        /** @param Node<int> $n */
                        public static function ints(array $n): void {}
                    }

                    /**
                     * @psalm-import-type Node from Nodes
                     * @psalm-type Branch<T> = array{nodes: list<Node<T>>}
                     */
                    final class Branches {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33 - Invalid type alias Node provided: it has templates, so it cannot refer to itself',
            ],
            'classTypeAliasWithAnInvalidTemplate' => [
                'code' => '<?php
                    /** @psalm-type Pair<T, 1U> = array{T, T} */
                    final class Types {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Type alias Pair has an invalid template 1U',
            ],
            'classTypeAliasWithTemplatesThatAreNotClosed' => [
                'code' => '<?php
                    /** @psalm-type Pair<T = array{T, T} */
                    final class Types {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - The templates of type alias Pair are not closed',
            ],
            'classTypeInvalidAliasImport' => [
                'code' => '<?php
                    namespace Barrr;

                    class Phone {
                        function toArray(): array {
                            return ["name" => "Matt"];
                        }
                    }

                    /**
                     * @psalm-import-type PhoneType from Phone
                     */
                    class User {}',
                'error_message' => 'InvalidTypeImport',
            ],
            'invalidTypeImportSuppressedByAnotherClass' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidTypeImport
                     */
                    final class A {}

                    /**
                     * @psalm-import-type Missing from A
                     */
                    final class B {}',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:43',
            ],
            'typeAliasesThatAreEachOther' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type TB from B
                     * @psalm-type TA = TB
                     */
                    final class A {}

                    /**
                     * @psalm-import-type TA from A
                     * @psalm-type TB = TA
                     */
                    final class B {
                        /** @param TB $b */
                        public function show($b): void {}
                    }',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:43 - Type alias TB imported from B is circular',
            ],
            'classTypeAliasFromInvalidClass' => [
                'code' => '<?php
                    namespace Barrr;

                    /**
                     * @psalm-import-type PhoneType from Phone
                     */
                    class User {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'typeAliasImportedFromSelfWithoutNamespace' => [
                'code' => '<?php
                    /** @psalm-import-type Price from self */
                    final class Product {
                        /** @param Price $price */
                        public function setPrice($price): void {}
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:44',
            ],
            'typeAliasThatNamesItselfThroughAnImportFromSelf' => [
                'code' => '<?php
                    /**
                     * @psalm-type Row = array{kids: list<Line>}
                     * @psalm-import-type Row from self as Line
                     */
                    final class Rows {
                        /** @param Row $row */
                        public function read(array $row): void {}
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:43 - Docblock-defined class, interface or enum named self does not exist',
            ],
            'typeAliasImportedFromCallableWithoutNamespace' => [
                'code' => '<?php
                    /** @psalm-import-type Price from callable */
                    final class Product {
                        /** @param Price $price */
                        public function setPrice($price): void {}
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:44',
            ],
            'malformedImportMissingFrom' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-import-type Thing */
                    class C {}
                ',
                'error_message' => 'InvalidTypeImport',
            ],
            'malformedImportMissingSourceClass' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-import-type Thing from */
                    class C {}
                ',
                'error_message' => 'InvalidTypeImport',
            ],
            'malformedImportSourceClassIsALoneBackslash' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-import-type Thing from \ */
                    class C {}
                ',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:44 - Invalid import in docblock for Barrr\C, expecting "<TypeName> from <ClassName>", got "Thing from \" instead',
            ],
            'malformedImportSourceClassIsTwoBackslashes' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-import-type Thing from \\\\ */
                    class C {}
                ',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:44 - Invalid import in docblock for Barrr\C, expecting "<TypeName> from <ClassName>", got "Thing from \\\\" instead',
            ],
            'malformedImportMisspelledFrom' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-import-type Thing morf */
                    class C {}
                ',
                'error_message' => 'InvalidTypeImport',
            ],
            'malformedImportMissingAlias' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-import-type Thing from Somewhere as */
                    class C {}
                ',
                'error_message' => 'InvalidTypeImport',
            ],
            'mergeImportedTypes' => [
                'code' => '<?php
                    namespace A\B;

                    /**
                     * @psalm-type _A=array{
                     *      id:int
                     * }
                     *
                     * @psalm-type _B=array{
                     *      id:int,
                     *      something:int
                     * }
                     */
                    class Types
                    {
                    }

                    namespace A;

                    /**
                     * @psalm-import-type _A from \A\B\Types as _AA
                     * @psalm-import-type _B from \A\B\Types as _BB
                     */
                    class Id
                    {
                        /**
                         * @psalm-param _AA|_BB $_item
                         */
                        public function ff(array $_item): int
                        {
                            return $_item["something"];
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'noCrashWithSelfReferencingType' => [
                'code' => '<?php
                    /**
                     * @psalm-type SomeType = array{
                     *     parent?: SomeType,
                     *     foo?: int,
                     * }
                     * @psalm-param SomeType $input
                     */
                    function test(array $input):void {}',
                'error_message' => 'InvalidDocblock',
            ],
            'noCrashWithATypeAliasReadingAnOffsetOfItself' => [
                'code' => '<?php
                    /** @psalm-type A = array{x: int, y: A["x"]} */
                    final class SelfReference {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Invalid type alias A provided',
            ],
            'noCrashWithMutuallyReferencingTypes' => [
                'code' => '<?php
                    /**
                     * @psalm-type A = array{b?: B}
                     * @psalm-type B = array{a?: A}
                     * @psalm-param A $input
                     */
                    function test(array $input):void {}',
                'error_message' => 'InvalidDocblock',
            ],
            'recursiveTypeAliasesThatAreNeverIdentical' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Ints = array{value: int, next: Ints|null}
                     * @psalm-type Strings = array{value: string, next: Strings|null}
                     */
                    final class Chains {
                        /**
                         * @param Ints $ints
                         * @param Strings $strings
                         */
                        public static function same(array $ints, array $strings): bool {
                            return $ints === $strings;
                        }
                    }
                    PHP,
                'error_message' => 'DocblockTypeContradiction',
            ],
            'recursiveTypeAliasUnfoldedWhileArraysOfItAreCombined' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type A = array{
                     *     a?: A|array{a?: A, b?: array<string, array{b?: mixed}>},
                     *     b?: A|array<string, array<string, A>>,
                     * }
                     */
                    final class Trees {
                        /**
                         * @param A $a
                         * @param array{b?: array<string, A>} $b
                         */
                        public function f(array $a, array $b, bool $flag): void {
                            $either = $flag ? $a : $b;
                            foreach ($either as $value) { strlen($value); }
                        }
                    }
                    PHP,
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:46 - Argument 1 of'
                    . ' strlen expects string, but Trees::A|array<string, Trees::A|array<string, Trees::A|array<string,'
                    . ' array<string, Trees::A|array<string, mixed>>|mixed>>> provided',
            ],
            'mixedNextToARecursiveTypeAliasAfterALoopThatStartsWithoutAType' => [
                'code' => <<<'PHP'
                    <?php
                    function f(mixed $mixed, bool $flag): void {
                        $input = $_GET['a'];
                        foreach ([1, 2] as $i) {
                            if (isset($last)) { $either = $flag ? $input : $last; }
                            $last = $i;
                        }
                        $value = $flag ? $input : $mixed;
                        strlen($value);
                    }
                    PHP,
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:',
                'error_levels' => ['MixedAssignment', 'PossiblyInvalidArgument', 'UnusedVariable'],
                'php_version' => '8.0',
            ],
            'recursiveTypeAliasDeepMismatch' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Input = array<string, string|Input> */
                    final class Request {
                        /** @param Input $input */
                        public static function send(array $input): void { echo count($input); }
                    }
                    Request::send(['a' => ['b' => ['c' => ['d' => 1.5]]]]);
                    PHP,
                'error_message' => 'Argument 1 of Request::send expects array<string, Request::Input|string>, but',
            ],
            'staticInARecursiveTypeAlias' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Link = array{item: static, next?: Link} */
                    abstract class Item {}
                    PHP,
                'error_message' => 'Invalid type alias Link provided: it refers to itself, so it can\'t use static',
            ],
            'staticInATypeAliasNamedByARecursiveOne' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type Same = class-string<static> */
                    abstract class Item {}

                    /**
                     * @psalm-import-type Same from Item
                     * @psalm-type Link = array{item: Same, next?: Link}
                     */
                    final class Links {}
                    PHP,
                'error_message' => 'Invalid type alias Link provided: it refers to itself, so it can\'t use static',
            ],
            'recursiveTypeAliasComputedFromItselfThroughAnother' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Outer = array{inner?: value-of<Inner>}
                     * @psalm-type Inner = array<string, Outer>
                     */
                    final class Types {}
                    PHP,
                'error_message' => 'Invalid type alias Outer provided: it is computed from itself',
            ],
            'typeAliasOfItselfWithoutATypeAround' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type A = int|A */
                    final class Circular {}
                    PHP,
                'error_message' => 'Invalid type alias A provided: it can only refer to itself inside another type',
            ],
            'typeAliasComputedFromItself' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-type A = array<key-of<A>, int> */
                    final class Circular {}
                    PHP,
                'error_message' => 'Invalid type alias A provided: it can only refer to itself inside another type',
            ],
            'invalidTypeAliasReportsOriginalParseError' => [
                'code' => '<?php
                    /**
                     * @psalm-type Bad = int.
                     */
                    class A {}',
                'error_message' => 'int. is not a valid type: Unexpected token',
            ],
            'invalidTypeWhenNotImported' => [
                'code' => '<?php

                    /** @psalm-type Foo = string */
                    class A {}

                    /** @template T */
                    interface B {}

                    /** @implements B<Foo> */
                    class C implements B {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'invalidTypeWhenNotImportedInsideAnotherTypeAlias' => [
                'code' => '<?php

                    /** @psalm-type Foo = string */
                    class A {}

                    /** @template T */
                    interface B {}

                    /**
                     * @psalm-type Baz=Foo
                     * @implements B<Baz>
                     */
                    class C implements B {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'importOfAClassThatDoesNotExistIsReportedWhenAnotherClassImportsTheSameAlias' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Shop;

                    /** @psalm-import-type Price from Prices */
                    final class Product {}

                    /** @psalm-type Price = int */
                    final class Amounts {}

                    /** @psalm-import-type Price from Amounts */
                    final class Order {}
                    PHP,
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:24 - Docblock-defined class, interface or enum named Shop\Prices does not exist',
            ],
            'typeAliasRenamedByTheClassThatImportsItIsNotImportedByItsFirstName' => [
                'code' => '<?php
                    /** @psalm-type Row = array{id: int} */
                    final class Declaring {}

                    /** @psalm-import-type Row from Declaring as Line */
                    final class Importing {}

                    /** @psalm-import-type Row from Importing */
                    final class Reader {}',
                'error_message' => 'Type alias Row imported from Importing is not defined on the source class',
            ],
            'typeAliasImportedInACycleIsReportedOnce' => [
                'code' => '<?php
                    /** @psalm-import-type Row from B */
                    final class A {}

                    /** @psalm-import-type Row from A */
                    final class B {}',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:2:44 - Type alias Row imported from B is circular',
            ],
            'typeAliasImportedFromAClassThatImportsOneThatDoesNotExist' => [
                'code' => '<?php
                    /** @psalm-import-type Gone from Importing */
                    final class Reader {}

                    /** @psalm-import-type Gone from Declaring */
                    final class Importing {}

                    final class Declaring {}',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:2:44 - Type alias Gone imported from Importing is not defined on the source class',
            ],
            'typeAliasImportedFromAClassThatImportsItFromSelf' => [
                'code' => '<?php
                    /** @psalm-import-type Line from Importing */
                    final class Reader {
                        /** @param Line $line */
                        public function read(mixed $line): void {}
                    }

                    /**
                     * @psalm-type Row = array{id: int}
                     * @psalm-import-type Row from self as Line
                     */
                    final class Importing {}',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:2:44 - Type alias Line imported from Importing is not defined on the source class',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'typeAliasImportedFromAClassThatImportsItFromAnImportCycle' => [
                'code' => '<?php
                    /** @psalm-import-type Row from Importing */
                    final class Reader {}

                    /** @psalm-import-type Row from First */
                    final class Importing {}

                    /** @psalm-import-type Row from Second */
                    final class First {}

                    /** @psalm-import-type Row from First */
                    final class Second {}',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:2:44 - Type alias Row imported from Importing is circular',
            ],
            'typeAliasesThatAClassImportsFromItselfInACycle' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type Row from Importing as Line
                     * @psalm-import-type Line from Importing as Row
                     */
                    final class Importing {
                        /** @param Row $row */
                        public function read(array $row): void {}
                    }',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:43 - Type alias Row imported from Importing is circular',
            ],
            'typeAliasImportedFromAClassOfAnImportCycle' => [
                'code' => '<?php
                    /** @psalm-import-type Row from Importing */
                    final class Reader {
                        /** @param Row<int> $row */
                        public function read(array $row): void {}
                    }

                    /** @psalm-import-type Row from Other */
                    final class Importing {}

                    /** @psalm-import-type Row from Importing */
                    final class Other {}',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:2:44 - Type alias Row imported from Importing is circular',
            ],
            'recursiveTypeAliasWithStaticIsReportedInTheClassThatDeclaresItOnly' => [
                'code' => '<?php
                    /** @psalm-import-type Tree from Declaring */
                    class Importing {}

                    /**
                     * @psalm-import-type Tree from Importing as Branch
                     * @psalm-type Tree = array{node: static, children: list<Branch>}
                     */
                    class Declaring {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:9:27 - Invalid type alias Tree provided: it refers to itself, so it can\'t use static',
            ],
            'importOfAnAliasTheSourceDoesNotDefineIsReportedWhenAnotherClassImportsTheSameAlias' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Shop;

                    final class Prices {}

                    /** @psalm-import-type Price from Prices */
                    final class Product {}

                    /** @psalm-type Price = int */
                    final class Amounts {}

                    /** @psalm-import-type Price from Amounts */
                    final class Order {}
                    PHP,
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:6:24 - Type alias Price imported from Shop\Prices is not defined on the source class',
            ],
            'duplicateKeyInArrayShapeOnInterfaceIsReported' => [
                'code' => <<<'PHP'
                    <?php

                    /**
                     * @psalm-type Attributes = array{
                     *   name: string,
                     *   email: string,
                     *   email: string,
                     * }
                     */
                    interface A {
                        /**
                         * @return Attributes
                         */
                        public function getAttributes(): array;
                    }
                    PHP,
                'error_message' => 'InvalidDocblock',
            ],
            'duplicateKeyInArrayShapeOnAClassIsReported' => [
                'code' => <<<'PHP'
                    <?php

                    /**
                     * @psalm-type Attributes = array{
                     *   name: string,
                     *   email: string,
                     *   email: string,
                     * }
                     */
                    class A {
                        /**
                         * @return Attributes
                         */
                        public function getAttributes(): array {
                            return [];
                        }
                    }
                    PHP,
                'error_message' => 'InvalidDocblock',
            ],
            'duplicateKeyInArrayShapeOnATraitIsReported' => [
                'code' => <<<'PHP'
                    <?php

                    /**
                     * @psalm-type Attributes = array{
                     *   name: string,
                     *   email: string,
                     *   email: string,
                     * }
                     */
                    trait A {
                        /**
                         * @return Attributes
                         */
                        public function getAttributes(): array {
                            return [];
                        }
                    }
                    PHP,
                'error_message' => 'InvalidDocblock',
            ],
            'duplicateKeyInArrayShapeOnAnEnumIsReported' => [
                'code' => <<<'PHP'
                    <?php

                    /**
                     * @psalm-type Attributes = array{
                     *   name: string,
                     *   email: string,
                     *   email: string,
                     * }
                     */
                    enum A {
                        case FOO;
                    }
                    PHP,
                'error_message' => 'InvalidDocblock',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'typeAliasImportedFromAnExistingClassWithoutTheAliasDoesNotCrash' => [
                'code' => '<?php
                    /** @psalm-import-type StageExpression from \\Directory */
                    abstract class Stage
                    {
                        /** @return StageExpression */
                        abstract public function getExpression(): ?array;
                    }',
                'error_message' => 'InvalidTypeImport',
            ],
        ];
    }
}
