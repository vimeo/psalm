<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;
use function array_map;
use function explode;
use function implode;

use const DIRECTORY_SEPARATOR;

final class ClassTemplateExtendsTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testParentNamedInAnotherCaseKeepsTheTemplateArgumentsOfItsTag(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template T */
                class Foo {}

                /** @extends Foo<int> */
                final class Bar extends foo {}

                /** @template T */
                interface I {}

                /** @extends I<int> */
                interface J extends i {}

                /** @implements I<int> */
                final class C implements i {}

                /** @template T */
                trait Tr {}

                final class D {
                    /** @use Tr<int> */
                    use tr;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['InvalidClass', 'InvalidClass', 'InvalidClass', 'UndefinedTrait'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testUnionInTemplateTagKeepsTheTemplateArgumentsOfItsMembers(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template T */
                interface I {}

                /** @template T */
                interface J {}

                /** @extends I<int>|J<int> */
                interface K extends I, J {}

                /** @implements I<int>|J<int> */
                final class C implements I, J {}

                /** @template T */
                trait Tr {}

                /** @template T */
                trait Tr2 {}

                final class D {
                    /** @use Tr<int>|Tr2<int> */
                    use Tr, Tr2;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                '@template-extends cannot be a union type',
                '@template-implements cannot be a union type',
                '@template-use cannot be a union type',
            ],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    public function testArgumentsForMutuallyBoundedTemplatesUnfoldingTheOtherBoundFurtherAreBothChecked(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template E */
                interface Node {}

                /** @template N */
                interface Edge {}

                /**
                 * @template N of Node<E>
                 * @template E of Edge<N>
                 */
                abstract class Graph {
                    /** @param Graph<Node<E>, Edge<Node<Edge<N>>>> $graph */
                    public function f(Graph $graph): void {}
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'InvalidTemplateParam:13: Extended template param N',
                'InvalidTemplateParam:13: Extended template param E',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from . ': '
                    . explode(' of ', $issue->message)[0],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testInheritedConstructorPassesAParamOfAClassConstantTemplateArgumentToATemplatedMethodOfThis(): void
    {
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Http {
                    public const int STATUS_OK = 200;
                    public const int STATUS_NOT_FOUND = 404;
                }

                /** @template S of int */
                abstract class Response {
                    /** @param S $status */
                    public function __construct(int $status) {
                        $this->setStatus($status);
                    }

                    /**
                     * @template NewS of int
                     * @param NewS $status
                     * @psalm-this-out static<NewS>
                     */
                    public function setStatus(int $status): void {}
                }

                /**
                 * @template T
                 * @extends Response<Http::STATUS_*>
                 */
                final class DataResponse extends Response {
                    private string $data;

                    /** @param Http::STATUS_* $status */
                    public function __construct(string $data, int $status) {
                        parent::__construct($status);
                        $this->data = $data;
                    }

                    public function getData(): string {
                        return $this->data;
                    }
                }',
        );

        // the analysis used to hit an "Undefined array key 0" warning, which PHPUnit does not report as a failure
        $this->withErrorsThrown(fn() => $this->analyzeFile($file_path, new Context()));

        self::assertSame([], IssueBuffer::getIssuesDataForFile($file_path));
    }

    public function testTemplateOfAFunctionInfersTheClassConstantTemplateArgumentOfAMappedSubclass(): void
    {
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Http {
                    public const int STATUS_OK = 200;
                    public const int STATUS_NOT_FOUND = 404;
                }

                /** @template S of int */
                abstract class Response {
                    /** @param S $status */
                    public function __construct(protected int $status) {}

                    /** @return S */
                    public function getStatus(): int {
                        return $this->status;
                    }
                }

                /**
                 * @template T
                 * @extends Response<Http::STATUS_*>
                 */
                final class DataResponse extends Response {}

                /**
                 * @template U of int
                 * @param Response<U> $r
                 * @return U
                 */
                function statusOf(Response $r): int {
                    return $r->getStatus();
                }

                /** @var DataResponse<string> $dr */
                $dr = new DataResponse(200);
                $s = statusOf($dr);',
        );

        $context = new Context();
        $this->withErrorsThrown(fn() => $this->analyzeFile($file_path, $context));

        self::assertSame([], IssueBuffer::getIssuesDataForFile($file_path));
        self::assertSame('200|404', $context->vars_in_scope['$s']->getId());
    }

    public function testTemplateOfAFunctionInfersTheImportedTypeAliasTemplateArgumentOfAMappedSubclass(): void
    {
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Http {
                    public const int STATUS_OK = 200;
                    public const int STATUS_NOT_FOUND = 404;
                }

                /** @psalm-type Status = Http::STATUS_* */
                final class Holder {}

                /** @template S of int */
                abstract class Response {
                    /** @param S $status */
                    public function __construct(protected int $status) {}

                    /** @return S */
                    public function getStatus(): int {
                        return $this->status;
                    }
                }

                /**
                 * @template T
                 * @psalm-import-type Status from Holder
                 * @extends Response<Status>
                 */
                final class DataResponse extends Response {}

                /**
                 * @template U of int
                 * @param Response<U> $r
                 * @return U
                 */
                function statusOf(Response $r): int {
                    return $r->getStatus();
                }

                /** @var DataResponse<string> $dr */
                $dr = new DataResponse(200);
                $s = statusOf($dr);',
        );

        $context = new Context();
        $this->withErrorsThrown(fn() => $this->analyzeFile($file_path, $context));

        self::assertSame([], IssueBuffer::getIssuesDataForFile($file_path));
        self::assertSame('200|404', $context->vars_in_scope['$s']->getId());
    }

    public function testTemplateOfAFunctionKeepsAStringOfAnImportedAliasOfANonEmptyStringInTheTemplateArgumentOfAMappedSubclass(): void
    {
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @psalm-type NotBlank = non-empty-string */
                final class Holder {}

                /** @template S of string */
                abstract class Response {
                    /** @param S $status */
                    public function __construct(protected string $status) {}

                    /** @return S */
                    public function getStatus(): string {
                        return $this->status;
                    }
                }

                /**
                 * @template T of string
                 * @psalm-import-type NotBlank from Holder
                 * @extends Response<T|NotBlank>
                 */
                final class DataResponse extends Response {}

                /**
                 * @template U of string
                 * @param Response<U> $r
                 * @return U
                 */
                function statusOf(Response $r): string {
                    return $r->getStatus();
                }

                /** @var DataResponse<string> $dr */
                $dr = new DataResponse("a");
                $s = statusOf($dr);

                /** @var DataResponse<"a"> $literal_dr */
                $literal_dr = new DataResponse("a");
                $t = statusOf($literal_dr);',
        );

        $context = new Context();
        $this->withErrorsThrown(fn() => $this->analyzeFile($file_path, $context));

        self::assertSame([], IssueBuffer::getIssuesDataForFile($file_path));
        self::assertSame('string', $context->vars_in_scope['$s']->getId());
        self::assertSame('non-empty-string', $context->vars_in_scope['$t']->getId());
    }

    public function testTemplateOfAFunctionInfersAConstantOfAStubWhoseDocblockNamesAnotherConstantsWildcard(): void
    {
        $this->assertStubConstantChainInfersTheStatuses(
            '/** @var Http::STATUS_* */
                    public const DEFAULT_STATUS = 200;',
            'DEFAULT_STATUS',
            // no false InvalidArgument, https://github.com/vimeo/psalm/issues/17447
            [],
        );
    }

    public function testTemplateOfAFunctionInfersAConstantOfAStubWhoseDocblocksNameEachOtherForManyHops(): void
    {
        $constants = [];

        for ($hop = 0; $hop < 9; $hop++) {
            $constants[] = '/** @var Http::' . ($hop === 8 ? 'STATUS_*' : 'K' . ($hop + 1)) . ' */
                    public const K' . $hop . ' = 200;';
        }

        // no false InvalidArgument, https://github.com/vimeo/psalm/issues/17447
        $this->assertStubConstantChainInfersTheStatuses(implode("\n\n                    ", $constants), 'K0', []);
    }

    public function testTemplateOfAFunctionResolvesImportedConstantsOfStubsThatShareALocalName(): void
    {
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        $this->testConfig->throw_exception = false;
        $this->addStubFile(
            'start.phpstub',
            '<?php
                namespace Lib;

                use const Lib\CHAIN as NEXT;

                /** @var NEXT */
                const START = 1;',
        );
        $this->addStubFile(
            'chain.phpstub',
            '<?php
                namespace Lib;

                use const Lib\VALUE as NEXT;

                /** @var NEXT */
                const CHAIN = 1;

                /** @var 200|404 */
                const VALUE = 200;',
        );
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template S of int */
                abstract class Response {
                    /** @param S $status */
                    public function __construct(protected int $status) {}

                    /** @return S */
                    public function getStatus(): int {
                        return $this->status;
                    }
                }

                /**
                 * @template T
                 * @extends Response<\Lib\START>
                 */
                final class DataResponse extends Response {}

                /**
                 * @template U of int
                 * @param Response<U> $r
                 * @return U
                 */
                function statusOf(Response $r): int {
                    return $r->getStatus();
                }

                /** @var DataResponse<string> $dr */
                $dr = new DataResponse(200);
                $s = statusOf($dr);',
        );

        $context = new Context();
        // the analysis used to hit an "Undefined array key 0" error: the two imports are both `NEXT`
        $this->withErrorsThrown(fn() => $this->analyzeFile($file_path, $context));

        self::assertArrayHasKey('$s', $context->vars_in_scope);
    }

    public function testTemplateOfAFunctionKeepsTheRangesOfTheTemplateArgumentOfAMappedSubclassApart(): void
    {
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Http {
                    public const int ZERO = 0;
                }

                /** @template S of int */
                abstract class Response {
                    /** @param S $status */
                    public function __construct(protected int $status) {}

                    /** @return S */
                    public function getStatus(): int {
                        return $this->status;
                    }
                }

                /**
                 * @template T
                 * @extends Response<int<1, 10>|Http::ZERO>
                 */
                final class DataResponse extends Response {}

                /**
                 * @template U of positive-int
                 * @param Response<U|0> $r
                 * @return U
                 */
                function statusOf(Response $r): int {
                    throw new LogicException();
                }

                /** @var DataResponse<string> $dr */
                $dr = new DataResponse(1);
                $s = statusOf($dr);',
        );

        $context = new Context();
        $this->withErrorsThrown(fn() => $this->analyzeFile($file_path, $context));

        self::assertSame([], IssueBuffer::getIssuesDataForFile($file_path));
        self::assertSame('int<1, 10>', $context->vars_in_scope['$s']->getId());
    }

    public function testTemplateOfAFunctionInfersTheClassConstantTemplateArgumentOfAContravariantInterface(): void
    {
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Http {
                    public const int STATUS_OK = 200;
                    public const int STATUS_NOT_FOUND = 404;
                }

                /** @template-contravariant T */
                interface Sink {
                    /** @param T $value */
                    public function put(mixed $value): void;
                }

                /** @implements Sink<Http::STATUS_*> */
                final class StatusSink implements Sink {
                    public function put(mixed $value): void {
                        echo $value;
                    }
                }

                /**
                 * @template U of int
                 * @param Sink<U> $sink
                 * @return U
                 */
                function statusOf(Sink $sink): int {
                    throw new LogicException();
                }

                $s = statusOf(new StatusSink());',
        );

        $context = new Context();
        $this->withErrorsThrown(fn() => $this->analyzeFile($file_path, $context));

        self::assertSame([], IssueBuffer::getIssuesDataForFile($file_path));
        self::assertSame('200|404', $context->vars_in_scope['$s']->getId());
    }

    /**
     * @param list<string>|null $expected_issues null where the stub chain is also reported by other, unrelated gaps
     */
    private function assertStubConstantChainInfersTheStatuses(
        string $constants,
        string $constant,
        ?array $expected_issues = null,
    ): void {
        $this->project_analyzer->setPhpVersion('8.3', 'tests');
        $this->testConfig->throw_exception = false;
        $this->addStubFile(
            'http.phpstub',
            '<?php
                final class Http {
                    public const int STATUS_OK = 200;
                    public const int STATUS_NOT_FOUND = 404;

                    ' . $constants . '
                }',
        );
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template S of int */
                abstract class Response {
                    /** @param S $status */
                    public function __construct(protected int $status) {}

                    /** @return S */
                    public function getStatus(): int {
                        return $this->status;
                    }
                }

                /**
                 * @template T
                 * @extends Response<Http::' . $constant . '>
                 */
                final class DataResponse extends Response {}

                /**
                 * @template U of int
                 * @param Response<U> $r
                 * @return U
                 */
                function statusOf(Response $r): int {
                    return $r->getStatus();
                }

                /** @var DataResponse<string> $dr */
                $dr = new DataResponse(200);
                $s = statusOf($dr);',
        );

        $context = new Context();
        $this->withErrorsThrown(fn() => $this->analyzeFile($file_path, $context));

        if ($expected_issues !== null) {
            self::assertSame($expected_issues, $this->getIssueLines($file_path));
        }

        self::assertSame('200|404', $context->vars_in_scope['$s']->getId());
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     * @return list<string>
     */
    private function getIssueLines(string $file_path): array
    {
        return array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from,
            IssueBuffer::getIssuesDataForFile($file_path),
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'newThroughAnInheritedConstructorTakesTheDeepestBoundsLikeThroughItsOwn' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @param array<T>|T $x */
                        public function __construct(public mixed $x) {}
                    }

                    /**
                     * @template U
                     * @extends Box<U>
                     */
                    final class Sub extends Box {}

                    $own = new Box([1]);
                    $inherited = new Sub([1]);',
                'assertions' => [
                    '$own===' => 'Box<`_0:1>',
                    '$inherited===' => 'Sub<`_1:1>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newThroughAnInheritedConstructorKeepsAnIntRangeKeyOpen' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template T
                     */
                    class ArrayCollection {
                        /** @param array<TKey, T> $elements */
                        public function __construct(private array $elements) {}
                    }

                    /**
                     * @template TKey of array-key
                     * @template T
                     * @extends ArrayCollection<TKey, T>
                     */
                    final class MyArrayCollection extends ArrayCollection {}

                    final class Bar {}

                    final class Baz {
                        /** @var MyArrayCollection<int, Bar> */
                        private MyArrayCollection $bars;

                        /** @param list<Bar> $bars */
                        public function __construct(array $bars) {
                            $this->bars = new MyArrayCollection($bars);
                        }
                    }

                    /** @return list<Bar> */
                    function bars(): array {
                        return [];
                    }

                    $c = new MyArrayCollection(bars());',
                'assertions' => [
                    '$c===' => 'MyArrayCollection<int<0, max>, Bar>',
                ],
                'ignored_issues' => ['UnusedProperty'],
                'php_version' => '8.0',
            ],
            'newThroughAnInheritedConstructorTakesAWiderArgumentLikeThroughItsOwn' => [
                'code' => '<?php
                    /** @template T of object */
                    class Ref {
                        /** @param T $value */
                        public function __construct(public object $value) {}
                    }

                    /**
                     * @template U of object
                     * @extends Ref<U>
                     */
                    final class ChildRef extends Ref {}

                    class Foo {}
                    final class Sub extends Foo {}

                    /** @param Ref<Foo> $ref */
                    function takesFoo(Ref $ref): void {}

                    $own = new Ref(new Sub());
                    takesFoo($own);

                    $inherited = new ChildRef(new Sub());
                    takesFoo($inherited);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newThroughAnInheritedConstructorBindsATemplateGivenToSeveralParentTemplates' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     */
                    abstract class Pair {
                        /** @param B $b */
                        final public function __construct(public mixed $b) {}
                    }

                    /**
                     * @template T
                     * @extends Pair<T, T>
                     */
                    final class Twin extends Pair {}

                    $value = (new Twin(1))->b;',
                'assertions' => [
                    '$value===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newThroughAnInheritedConstructorIgnoresTheParentTemplatesTheArgumentsSayNothingAbout' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     */
                    abstract class Pair {
                        /**
                         * @param A $a
                         * @param list<B> $list
                         */
                        final public function __construct(public mixed $a, public array $list) {}
                    }

                    /**
                     * @template T
                     * @extends Pair<T, T>
                     */
                    final class Twin extends Pair {}

                    /**
                     * @template T of int
                     * @extends Pair<T, T>
                     */
                    final class IntTwin extends Pair {}

                    /**
                     * @template A
                     * @template B
                     */
                    abstract class NullablePair {
                        /**
                         * @param A $a
                         * @param B|null $b
                         * @param list<B> $list
                         */
                        final public function __construct(
                            public mixed $a,
                            public mixed $b = null,
                            public array $list = [],
                        ) {}
                    }

                    /**
                     * @template T
                     * @extends NullablePair<T, T>
                     */
                    final class NullableTwin extends NullablePair {}

                    $twin = (new Twin(1, []))->a;
                    $two_values_twin = (new Twin(1, [2]))->a;
                    $omitted_twin = (new NullableTwin(1))->a;
                    $null_twin = (new NullableTwin(1, null))->a;
                    $null_and_values_twin = (new NullableTwin(1, null, [2]))->a;
                    $null_value_twin = (new NullableTwin(1, null, [null]))->a;
                    $int_twin = (new IntTwin(1, []))->a;',
                'assertions' => [
                    '$twin===' => '1',
                    '$two_values_twin===' => '1|2',
                    '$omitted_twin===' => '1',
                    '$null_twin===' => '1',
                    '$null_and_values_twin===' => '1|2',
                    '$null_value_twin===' => '1|null',
                    '$int_twin===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classImplementingADiamondOfInterfacesFitsTheirCommonParent' => [
                'code' => '<?php
                    /** @template A */
                    interface Brand {}

                    /** @implements Brand<Maybe> */
                    final class MaybeBrand implements Brand {}

                    /**
                     * @template F of Brand
                     * @template-covariant A
                     */
                    interface HK1 {}

                    /**
                     * @template F of Brand
                     * @template-covariant A
                     * @extends HK1<F, A>
                     */
                    interface DefaultFunctor extends HK1 {}

                    /**
                     * @template T of Brand
                     * @template-covariant A
                     * @extends HK1<T, A>
                     */
                    interface DefaultFoldable extends HK1 {}

                    /**
                     * @template T of Brand
                     * @template-covariant A
                     * @extends DefaultFunctor<T, A>
                     * @extends DefaultFoldable<T, A>
                     */
                    interface DefaultTraversable extends DefaultFunctor, DefaultFoldable {}

                    /**
                     * @template A
                     * @implements DefaultTraversable<MaybeBrand, A>
                     */
                    final class Maybe implements DefaultTraversable {}

                    /** @param HK1<MaybeBrand, string> $_ */
                    function foo(HK1 $_): void {}

                    /** @var Maybe<string> $maybe */
                    $maybe = new Maybe();

                    foo($maybe);',
            ],
            'methodOfAClassImplementingADiamondOfInterfacesFitsTheCommonParentMethod' => [
                'code' => '<?php
                    interface Brand {}

                    /**
                     * @template F
                     * @template A
                     */
                    interface HK1 {}

                    /**
                     * @template F of Brand
                     * @template A
                     * @extends HK1<F, A>
                     */
                    interface DefaultFunctor extends HK1 {
                        /**
                         * @template B
                         * @param callable(A): B $f
                         * @return HK1<F, B>
                         */
                        public function map(callable $f): HK1;
                    }

                    /**
                     * @template T of Brand
                     * @template A
                     * @extends HK1<T, A>
                     */
                    interface DefaultFoldable extends HK1 {}

                    /**
                     * @template T of Brand
                     * @template A
                     * @extends DefaultFunctor<T, A>
                     * @extends DefaultFoldable<T, A>
                     */
                    interface DefaultTraversable extends DefaultFunctor, DefaultFoldable {}

                    final class EitherBrand implements Brand {}

                    /**
                     * @template A
                     * @implements DefaultFunctor<EitherBrand, A>
                     * @implements DefaultTraversable<EitherBrand, A>
                     */
                    final class Either implements DefaultFunctor, DefaultTraversable {
                        /**
                         * @template B
                         * @param callable(A): B $f
                         * @return Either<B>
                         */
                        public function map(callable $f): Either {
                            return new self();
                        }
                    }',
            ],
            'inheritedConstructorBindsATemplateGivenInsideAnExtendedType' => [
                'code' => '<?php
                    /** @template A */
                    class Holder {
                        /** @param A $value */
                        public function __construct(public mixed $value) {}

                        /** @return A */
                        public function get(): mixed { return $this->value; }

                        /** @param A $value */
                        public function set(mixed $value): void { $this->value = $value; }
                    }

                    /**
                     * @template T
                     * @extends Holder<list<T>>
                     */
                    final class ListHolder extends Holder {}

                    /** @param list<int> $ints */
                    function f(array $ints): void {
                        $list = (new ListHolder($ints))->get();
                        /** @psalm-check-type-exact $list = list<int> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedConstructorBindsATemplateGivenInsideAnExtendedTypeByName' => [
                'code' => '<?php
                    /** @template A */
                    class Holder {
                        /** @param A $value */
                        public function __construct(public mixed $value) {}

                        /** @return A */
                        public function get(): mixed { return $this->value; }

                        /** @param A $value */
                        public function set(mixed $value): void { $this->value = $value; }
                    }

                    /**
                     * @template T
                     * @extends Holder<list<T>>
                     */
                    final class ListHolder extends Holder {}

                    /** @param list<int> $ints */
                    function f(array $ints): void {
                        $named = (new ListHolder(value: $ints))->get();
                        /** @psalm-check-type-exact $named = list<int> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedConstructorBindsATemplateGivenInsideAnExtendedTypeByEachVariadicArgument' => [
                'code' => '<?php
                    /** @template A */
                    class Holder {
                        /**
                         * @param A ...$values
                         * @no-named-arguments
                         */
                        public function __construct(mixed ...$values) {}
                    }

                    /**
                     * @template T
                     * @extends Holder<list<T>>
                     */
                    final class ListHolder extends Holder {}

                    /** @template A */
                    class NamedHolder {
                        /** @param A ...$values */
                        public function __construct(mixed ...$values) {}
                    }

                    /**
                     * @template T
                     * @extends NamedHolder<list<T>>
                     */
                    final class NamedListHolder extends NamedHolder {}

                    $positional = new ListHolder([1], ["a"]);
                    $named = new NamedListHolder(ints: [1], strings: ["a"]);',
                'assertions' => [
                    '$positional' => 'ListHolder<int|string>',
                    '$named' => 'NamedListHolder<int|string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedConstructorBindsATemplateGivenInsideAnExtendedTypeByAnUnpackedArgument' => [
                'code' => '<?php
                    /** @template A */
                    class Holder {
                        /**
                         * @param A $first
                         * @param A ...$rest
                         */
                        public function __construct(public mixed $first, mixed ...$rest) {}
                    }

                    /**
                     * @template T
                     * @extends Holder<list<T>>
                     */
                    final class ListHolder extends Holder {}

                    /** @var list<list<int>> $lists */
                    $lists = [];
                    $beside_another = new ListHolder(["a"], ...$lists);
                    $alone = new ListHolder(...[["a"], [1]]);',
                'assertions' => [
                    '$beside_another' => 'ListHolder<int|string>',
                    '$alone' => 'ListHolder<int|string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedConstructorBindsTheTemplatesOfAMapGivenInsideAnExtendedType' => [
                'code' => '<?php
                    /** @template A */
                    class Holder {
                        /** @param A $value */
                        public function __construct(public mixed $value) {}

                        /** @return A */
                        public function get(): mixed { return $this->value; }

                        /** @param A $value */
                        public function set(mixed $value): void { $this->value = $value; }
                    }

                    /**
                     * @template K of array-key
                     * @template V
                     * @extends Holder<array<K, V>>
                     */
                    final class MapHolder extends Holder {}

                    /** @param array<string, float> $map */
                    function f(array $map): void {
                        $result = (new MapHolder($map))->get();
                        /** @psalm-check-type-exact $result = array<string, float> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedConstructorAcceptsAnArgumentOfATemplateGivenInsideAnExtendedTypeOfACallback' => [
                'code' => '<?php
                    /** @template A */
                    class Handler {
                        /** @param Closure(A): void $callback */
                        public function __construct(private Closure $callback) {}

                        /** @param A $x */
                        public function handle(mixed $x): void { ($this->callback)($x); }
                    }

                    /**
                     * @template T
                     * @extends Handler<list<T>>
                     */
                    final class ListHandler extends Handler {}

                    /** @param Closure(list<int>): void $callback */
                    function f(Closure $callback): void {
                        (new ListHandler($callback))->handle([1]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateGivenToAParentBothInsideAnotherTypeAndBare' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     */
                    class Pair {
                        /**
                         * @param A $a
                         * @param B $b
                         */
                        public function __construct(public mixed $a, public mixed $b) {}

                        /** @return B */
                        public function second(): mixed { return $this->b; }
                    }

                    /**
                     * @template T
                     * @extends Pair<list<T>, T>
                     */
                    final class Inherited extends Pair {}

                    /**
                     * @template T
                     * @extends Pair<list<T>, T>
                     */
                    final class Declared extends Pair {
                        /**
                         * @param list<T> $a
                         * @param T $b
                         */
                        public function __construct(mixed $a, mixed $b) { parent::__construct($a, $b); }
                    }

                    /** @param list<int> $ints */
                    function f(array $ints): void {
                        $inherited = (new Inherited($ints, "x"))->second();
                        /** @psalm-check-type-exact $inherited = \'x\'|int */;
                        $declared = (new Declared($ints, "x"))->second();
                        /** @psalm-check-type-exact $declared = \'x\'|int */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'receiverBoundInsideAnExtendedTypeGivesTheTemplateToAMethodOfTheParent' => [
                'code' => '<?php
                    /** @template A */
                    class Holder {
                        /** @param A $value */
                        public function __construct(public mixed $value) {}

                        /** @return A */
                        public function get(): mixed { return $this->value; }

                        /** @param A $value */
                        public function set(mixed $value): void { $this->value = $value; }
                    }

                    /**
                     * @template T
                     * @extends Holder<list<T>>
                     */
                    final class ListHolder extends Holder {}

                    /** @param ListHolder<int> $h */
                    function f(ListHolder $h): void {
                        $h->set([1]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'extendsFillingATemplateBoundByStaticWithTheFinalClassItself' => [
                'code' => '<?php
                    /** @template T of static */
                    abstract class SB {
                        /** @return T */
                        abstract public function get();
                    }

                    /** @extends SB<Child> */
                    final class Child extends SB {
                        public function get() { return $this; }
                    }

                    $child = (new Child())->get();',
                'assertions' => ['$child===' => 'Child'],
                'ignored_issues' => ['MissingOverrideAttribute'],
            ],
            'templateBoundedByItselfIsFilledInExtendsAndParams' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    class Version implements Comparable {}

                    /** @template T of Comparable<T> */
                    abstract class Repository {}

                    /** @extends Repository<Version> */
                    final class VersionRepository extends Repository {}

                    /** @param Repository<Version> $repository */
                    function f(Repository $repository): void {}',
            ],
            'templateBoundedByItselfMayBeLeftOutInTypes' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @template T of Comparable<T> */
                    abstract class Repository {}

                    /**
                     * @param Repository $b
                     * @param list<Repository> $list
                     * @param class-string<Repository> $class
                     */
                    function f(Repository $a, object $b, array $list, string $class): void {}',
            ],
            'templateArgumentWrittenLikeTheBoundIsUsedInLaterBounds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U of T
                     * @template V of list<U>
                     */
                    abstract class Foo {
                        /** @param Foo<T, T, list<T>> $foo */
                        public function take(Foo $foo): void {}
                    }

                    /**
                     * @template T
                     * @extends Foo<T, T, list<T>>
                     */
                    abstract class Child extends Foo {}',
            ],
            'templateArgumentWrittenLikeTheBoundIsUsedInEarlierBounds' => [
                'code' => '<?php
                    /**
                     * @template V of list<U>
                     * @template U of T
                     * @template T
                     */
                    abstract class Foo {
                        /** @param Foo<list<T>, T, T> $foo */
                        public function take(Foo $foo): void {}
                    }',
            ],
            'templateBoundedByItselfLeftOutInExtendsIsOnlyMissing' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @template T of Comparable<T> */
                    abstract class Repository {}

                    final class ChildRepository extends Repository {}',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
            ],
            'templateBoundedByAnIndexedAccessOfAnotherIsFilledInExtends' => [
                'code' => '<?php
                    /**
                     * @template TArr of array<string, int>
                     * @template TVal of TArr["x"]
                     */
                    abstract class Base {}

                    /** @extends Base<array{x: int}, int> */
                    final class Child extends Base {}',
            ],
            'templatesBoundedByEachOtherAreFilledInExtendsAndParams' => [
                'code' => '<?php
                    /** @template E */
                    interface Node {}

                    /** @template N */
                    interface Edge {}

                    /** @implements Node<Road> */
                    final class City implements Node {}

                    /** @implements Edge<City> */
                    final class Road implements Edge {}

                    /**
                     * @template N of Node<E>
                     * @template E of Edge<N>
                     */
                    abstract class Graph {}

                    /** @extends Graph<City, Road> */
                    final class Map extends Graph {}

                    /** @param Graph<City, Road> $graph */
                    function f(Graph $graph): void {}',
            ],
            'templatesBoundedByEachOtherAreFilledInAClassNameWithoutTypeArguments' => [
                'code' => '<?php
                    /** @template E */
                    interface Node {}

                    /** @template N */
                    interface Edge {}

                    /**
                     * @template N of Node<E>
                     * @template E of Edge<N>
                     */
                    abstract class Graph {}

                    function f(Graph $graph): void {}

                    function g(): ?Graph {
                        return null;
                    }',
            ],
            'subclassAssertedOfAGenericParentTakesTheTypeArgumentsOfTheParent' => [
                'code' => '<?php
                    /**
                     * @template TSuccess
                     * @template TError
                     */
                    abstract class Result {
                        /** @return TSuccess|TError */
                        abstract public function get(): mixed;
                    }

                    /**
                     * @template TSuccess
                     * @extends Result<TSuccess, never>
                     */
                    final class Success extends Result {
                        /** @param TSuccess $value */
                        public function __construct(private mixed $value) {}

                        /** @return TSuccess */
                        public function get(): mixed {
                            return $this->value;
                        }
                    }

                    /**
                     * @template TSuccess
                     * @template TError
                     * @param Result<TSuccess, TError> $result
                     * @return TSuccess
                     */
                    function expectSuccess(Result $result): mixed {
                        assert($result instanceof Success);

                        return $result->get();
                    }

                    /** @var Result<int, string> $r */
                    $r = new Success(1);
                    $value = expectSuccess($r);',
                'assertions' => [
                    '$value===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classAssertedOfAGenericGrandparentInterfaceTakesItsTypeArgumentsThroughTheChain' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @extends Arrayable<TKey, TValue>
                     */
                    interface Enumerable extends Arrayable {}

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @implements Enumerable<TKey, TValue>
                     */
                    final class Collection implements Enumerable {
                        /** @return TValue */
                        public function first(): mixed {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param Arrayable<TKey, TValue> $items
                     * @return TValue
                     */
                    function first(Arrayable $items): mixed {
                        assert($items instanceof Collection);

                        return $items->first();
                    }

                    /** @return Arrayable<int, string> */
                    function arrayable(): Arrayable {
                        throw new RuntimeException();
                    }

                    $a = arrayable();
                    $value = first($a);
                    assert($a instanceof Collection);',
                'assertions' => [
                    '$value===' => 'string',
                    '$a===' => 'Collection<int, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classAssertedOfAGenericGrandparentClassTakesItsTypeArgumentsThroughTheChain' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    abstract class AbstractCollection {}

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @extends AbstractCollection<TKey, TValue>
                     */
                    abstract class MiddleCollection extends AbstractCollection {}

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @extends MiddleCollection<TKey, TValue>
                     */
                    final class Collection extends MiddleCollection {
                        /** @return TValue */
                        public function first(): mixed {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param AbstractCollection<TKey, TValue> $items
                     * @return TValue
                     */
                    function first(AbstractCollection $items): mixed {
                        assert($items instanceof Collection);

                        return $items->first();
                    }

                    /** @return AbstractCollection<int, string> */
                    function collection(): AbstractCollection {
                        throw new RuntimeException();
                    }

                    $a = collection();
                    $value = first($a);
                    assert($a instanceof Collection);',
                'assertions' => [
                    '$value===' => 'string',
                    '$a===' => 'Collection<int, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classAssertedOfAGrandparentWithReorderedTypeArgumentsMapsThemThroughTheChain' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template A
                     * @template B of array-key
                     * @extends Arrayable<B, A>
                     */
                    interface Swapped extends Arrayable {}

                    /**
                     * @template V
                     * @implements Swapped<V, int>
                     */
                    final class SwappedImpl implements Swapped {}

                    /** @return Arrayable<int, string> */
                    function intKeys(): Arrayable {
                        throw new RuntimeException();
                    }

                    /** @return Arrayable<string, string> */
                    function stringKeys(): Arrayable {
                        throw new RuntimeException();
                    }

                    $a = intKeys();
                    assert($a instanceof SwappedImpl);
                    $b = stringKeys();
                    assert($b instanceof SwappedImpl);',
                'assertions' => [
                    '$a===' => 'SwappedImpl<string>',
                    // a SwappedImpl only has int keys
                    '$b===' => 'Arrayable<string, string>&SwappedImpl<string>',
                ],
            ],
            'classAssertedOfAGenericParentKeepsItsTemplateBound' => [
                'code' => '<?php
                    /** @template T */
                    interface Base {}

                    /**
                     * @template V of int
                     * @implements Base<V>
                     */
                    final class IntBase implements Base {}

                    /** @return Base<string> */
                    function strings(): Base {
                        throw new RuntimeException();
                    }

                    /** @return Base<int> */
                    function ints(): Base {
                        throw new RuntimeException();
                    }

                    $a = strings();
                    assert($a instanceof IntBase);
                    $b = ints();
                    assert($b instanceof IntBase);',
                'assertions' => [
                    '$a===' => 'Base<string>&IntBase<int>',
                    '$b===' => 'IntBase<int>',
                ],
            ],
            'classAssertedInAGenericClassTakesItsTemplatesAsTypeArguments' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @implements Arrayable<TKey, TValue>
                     */
                    abstract class Middle implements Arrayable {
                        /**
                         * @param Arrayable<TKey, TValue> $other
                         * @return TValue
                         */
                        public function firstOf(Arrayable $other): mixed {
                            assert($other instanceof Leaf);

                            return $other->first();
                        }

                        /** @return TValue */
                        public function ownFirst(): mixed {
                            assert($this instanceof Leaf);

                            return $this->first();
                        }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @extends Middle<TKey, TValue>
                     */
                    final class Leaf extends Middle {
                        /** @return TValue */
                        public function first(): mixed {
                            throw new RuntimeException();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classAssertedOfAUnionOfGenericTypesKeepsTheirTypeArguments' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @extends Arrayable<TKey, TValue>
                     * @extends IteratorAggregate<TKey, TValue>
                     */
                    interface Enumerable extends Arrayable, IteratorAggregate {}

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @implements Enumerable<TKey, TValue>
                     */
                    final class Collection implements Enumerable {
                        /** @return TValue */
                        public function first(): mixed {
                            throw new RuntimeException();
                        }

                        public function getIterator(): Iterator {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param Collection<TKey, TValue>|null $items
                     * @return TValue
                     */
                    function fromCollection(?Collection $items): mixed {
                        assert($items instanceof Collection);

                        return $items->first();
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param iterable<TKey, TValue> $items
                     * @return TValue
                     */
                    function fromIterable(iterable $items): mixed {
                        assert($items instanceof Collection);

                        return $items->first();
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param Collection<TKey, TValue>|Arrayable<TKey, TValue>|iterable<TKey, TValue>|null $items
                     * @return Collection<TKey, TValue>
                     */
                    function fromAny($items): Collection {
                        assert($items instanceof Collection);

                        return $items;
                    }

                    /** @var Collection<int, string>|null $c */
                    $c = null;
                    $value_from_collection = fromCollection($c);
                    /** @var iterable<int, string> $i */
                    $i = [];
                    $value_from_iterable = fromIterable($i);
                    /** @var Arrayable<int, string> $a */
                    $a = new Collection();
                    $collection = fromAny($a);',
                'assertions' => [
                    '$value_from_collection===' => 'string',
                    '$value_from_iterable===' => 'string',
                    '$collection===' => 'Collection<int, string>',
                ],
                'ignored_issues' => ['MissingOverrideAttribute'],
                'php_version' => '8.0',
            ],
            'classAssertedOfItselfKeepsItsTypeArgumentsWithStaticAndShapes' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box {
                        /** @return T */
                        abstract public function get(): mixed;

                        /** @param Box<mixed> $b */
                        public function fromStatic(Box $b): void {
                            if ($b instanceof static) {
                                $this->takesStatic($b);
                            }
                        }

                        /** @param static $_s */
                        private function takesStatic(Box $_s): void {}
                    }

                    /** @psalm-assert Box&object{b: string} $x */
                    function assertBoxWithB(mixed $x): void {}

                    /** @return Box<mixed>&object{a: int} */
                    function boxWithA(): Box {
                        throw new RuntimeException();
                    }

                    $x = boxWithA();
                    assertBoxWithB($x);',
                'assertions' => [
                    '$x===' => 'Box<mixed>&object{a:int, b:string}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceofStaticOfAChildForwardingItsTemplateToAGenericParentCanBeTrueOrFalse' => [
                'code' => '<?php
                    /** @template T of "a"|"b" */
                    class Par {
                        public function w(): int { return 1; }
                    }

                    /**
                     * @template U of "a"|"b"
                     * @extends Par<U>
                     */
                    class Kid extends Par {
                        /** @param list<Par<"b">|Closure> $items */
                        public function g(array $items): void {
                            foreach ($items as $item) {
                                $_r = $item instanceof static ? $item->w() : $item;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
                'php_version' => '8.0',
            ],
            'inheritedConstructorPassesItsTemplatedParamToAMethodOfThis' => [
                'code' => '<?php
                    /** @template TOptions as array<string, mixed> */
                    abstract class Provider {
                        protected stdClass $client;

                        /** @param TOptions $options */
                        public function __construct(array $options, stdClass $client) {
                            $this->client = $client;
                            $this->setOptions($options);
                        }

                        /** @param TOptions $options */
                        public function setOptions(array $options): void {}
                    }

                    /** @extends Provider<array{timeout?: int}> */
                    final class HttpProvider extends Provider {
                        private int $retries = 1;

                        public function getRetries(): int {
                            return $this->retries;
                        }
                    }',
            ],
            'constructorOfAMiddleClassPassesItsTemplatedParamToTheParentForTheInitializationsOfASubclass' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    final class C extends B {}

                    /** @template-covariant T of A */
                    abstract class Base {
                        /** @param T $value */
                        public function __construct(protected A $value) {}
                    }

                    /**
                     * @template-covariant T of B
                     * @extends Base<T>
                     */
                    abstract class Middle extends Base {
                        /** @param T $value */
                        public function __construct(B $value) {
                            parent::__construct($value);
                        }
                    }

                    /** @extends Middle<C> */
                    final class Leaf extends Middle {
                        public function __construct(C $value) {
                            parent::__construct($value);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
                'php_version' => '8.0',
            ],
            'nonTemplatedParentMethodsImplementAnInterfaceOfTheChild' => [
                'code' => '<?php
                    interface Entity {}

                    /**
                     * @template T of Entity
                     */
                    interface EntityDao {
                        /**
                         * @return T|null
                         */
                        public function selectById(int $yId);

                        /**
                         * @param T $yObj
                         * @return T
                         */
                        public function insert($yObj);
                    }

                    final class Car implements Entity {}

                    class GeneratedCarDao {
                        /**
                         * @return Car
                         */
                        public function selectById(int $yId) {
                            return new Car();
                        }

                        /**
                         * @param Car $yObj
                         * @return Car
                         */
                        public function insert($yObj) {
                            return $yObj;
                        }
                    }

                    /**
                     * @implements EntityDao<Car>
                     */
                    final class CarDao extends GeneratedCarDao implements EntityDao {
                    }',
            ],
            'traitMethodImplementingATemplatedInterfaceMethodTakesTheBoundType' => [
                'code' => '<?php
                    /** @template T */
                    interface Setter {
                        /** @param T $value */
                        public function set(mixed $value): void;
                    }

                    trait SetsInt {
                        /** @param int $value */
                        public function set(mixed $value): void {}
                    }

                    /** @implements Setter<int> */
                    final class Node implements Setter {
                        use SetsInt;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'traitMethodImplementingATemplatedInterfaceMethodTakesTheBoundsOfItsTemplates' => [
                'code' => '<?php
                    /** @template TArray of array */
                    interface Store {
                        /**
                         * @template K of key-of<TArray>
                         * @param K $offset
                         * @param TArray[K] $value
                         */
                        public function set($offset, $value): void;
                    }

                    trait SetsAny {
                        /**
                         * @param "id"|"n" $offset
                         * @param string|int $value
                         */
                        public function set($offset, $value): void {}
                    }

                    /** @implements Store<array{id: string, n: int}> */
                    final class Node implements Store {
                        use SetsAny;
                    }',
            ],
            'traitMethodImplementingATemplatedInterfaceMethodTakesTheValueAtAnOffsetOfItsTemplate' => [
                'code' => '<?php
                    /** @template T */
                    interface Setter {
                        /**
                         * @template A of array{id: int}
                         * @template V of A["id"]
                         * @param V $value
                         */
                        public function set($value): void;
                    }

                    trait SetsInt {
                        /** @param int $value */
                        public function set($value): void {}
                    }

                    /** @implements Setter<bool> */
                    final class Node implements Setter {
                        use SetsInt;
                    }',
            ],
            'traitMethodImplementingATemplatedInterfaceMethodTakesStatic' => [
                'code' => '<?php
                    /** @template T */
                    interface Setter {
                        /** @param T $value */
                        public function set(mixed $value): void;
                    }

                    trait SetsSelf {
                        /** @param static $value */
                        public function set(mixed $value): void {}
                    }

                    /** @implements Setter<static> */
                    class Node implements Setter {
                        use SetsSelf;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'traitMethodImplementingATemplatedAbstractParentMethodTakesTheBoundType' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        abstract public function set(mixed $value): void;
                    }

                    trait SetsInt {
                        /** @param int $value */
                        public function set(mixed $value): void {}
                    }

                    /** @extends Base<int> */
                    final class Node extends Base {
                        use SetsInt;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticOfAnImplementedTemplateIsTheObjectItIsInferredFrom' => [
                'code' => '<?php
                    /** @template T */
                    interface Wrapper {}

                    /** @implements Wrapper<static> */
                    class Node implements Wrapper {}

                    /** @template T */
                    final class Box {
                        /** @return self<T> */
                        public function same(): self {
                            return $this;
                        }
                    }

                    /**
                     * @template T
                     * @param Wrapper<T> $value
                     * @return Box<T>
                     */
                    function unwrap(Wrapper $value): Box {
                        return new Box();
                    }

                    $a = unwrap(new Node());',
                'assertions' => [
                    '$a===' => 'Box<Node>',
                ],
            ],
            'staticInsideTypesOfAnImplementedTemplateIsTheObjectItIsInferredFrom' => [
                'code' => '<?php
                    /** @template T */
                    interface Wrapper {}

                    /** @implements Wrapper<Closure(): static> */
                    final class Factory implements Wrapper {}

                    /** @implements Wrapper<object{p: static}> */
                    final class Shaped implements Wrapper {}

                    /** @implements Wrapper<class-string<static>> */
                    class Named implements Wrapper {}

                    final class SubNamed extends Named {}

                    /** @template T */
                    final class Box {}

                    /**
                     * @template T
                     * @param Wrapper<T> $value
                     * @return Box<T>
                     */
                    function unwrap(Wrapper $value): Box {
                        return new Box();
                    }

                    $closure = unwrap(new Factory());
                    $shape = unwrap(new Shaped());
                    $class = unwrap(new SubNamed());',
                'assertions' => [
                    '$closure===' => 'Box<Closure[impure]():Factory>',
                    '$shape===' => 'Box<object{p:Shaped}>',
                    '$class===' => 'Box<class-string<SubNamed>>',
                ],
            ],
            'staticNestedInAnImplementedTemplateIsTheObjectItIsInferredFrom' => [
                'code' => '<?php
                    /** @template T */
                    interface Wrapper {}

                    /** @implements Wrapper<list<static>> */
                    class Node implements Wrapper {}

                    /** @template T */
                    final class Box {}

                    /**
                     * @template T
                     * @param Wrapper<T> $value
                     * @return Box<T>
                     */
                    function unwrap(Wrapper $value): Box {
                        return new Box();
                    }

                    $a = unwrap(new Node());',
                'assertions' => [
                    '$a===' => 'Box<list<Node>>',
                ],
            ],
            'chainedCallOnATemplateInferredFromAnImplementedStatic' => [
                'code' => '<?php
                    /** @implements IteratorAggregate<int, static> */
                    final class Node implements IteratorAggregate {
                        #[Override]
                        public function getIterator(): Iterator {
                            return new ArrayIterator([$this]);
                        }

                        /** @return list<static> */
                        public function all(): array {
                            return wrap($this)->same()->items();
                        }
                    }

                    /** @template T */
                    final class Box {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @return self<T> */
                        public function same(): self {
                            return $this;
                        }

                        /** @return list<T> */
                        public function items(): array {
                            return $this->items;
                        }
                    }

                    /**
                     * @template T
                     * @param iterable<T> $value
                     * @return Box<T>
                     */
                    function wrap(iterable $value): Box {
                        return new Box([]);
                    }

                    $n = wrap(new Node())->same();',
                'assertions' => [
                    '$n===' => 'Box<`_0:Node>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'templateTagNamesParentInAnotherCase' => [
                'code' => '<?php
                    /** @template T */
                    class Foo {
                        /** @var T|null */
                        public $t = null;
                    }

                    /** @extends foo<int> */
                    final class Bar extends Foo {}

                    /** @template T */
                    interface I {
                        /** @return T */
                        public function get();
                    }

                    /** @implements i<int> */
                    final class C implements I {
                        public function get() {
                            return 1;
                        }
                    }

                    /** @template T */
                    trait Tr {
                        /** @var T|null */
                        public $u = null;
                    }

                    final class D {
                        /** @use tr<int> */
                        use Tr;
                    }

                    $a = (new Bar)->t;
                    $b = (new C)->get();
                    $c = (new D)->u;',
                'assertions' => [
                    '$a===' => 'int|null',
                    '$b===' => 'int',
                    '$c===' => 'int|null',
                ],
            ],
            'templatedMethodOfAMiddleParentImplementsAnInterfaceOfTheChild' => [
                'code' => '<?php
                    /** @template T of object */
                    interface DomainRepository
                    {
                        /** @return T */
                        public function oneOfId(string $id): object;
                    }

                    class Foo {}
                    class Bar {}

                    /** @template-extends DomainRepository<Foo> */
                    interface FooRepositoryInterface extends DomainRepository {}

                    /** @template B of object */
                    abstract class BaseRepository
                    {
                        /** @return B */
                        public function oneOfId(string $id): object
                        {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template C of object
                     * @template-extends BaseRepository<C>
                     */
                    abstract class MidRepository extends BaseRepository {}

                    /** @template-extends MidRepository<Foo> */
                    class FooRepository extends MidRepository implements FooRepositoryInterface {}',
            ],
            'templatedParentMethodWithAParamImplementsAnInterfaceOfTheChild' => [
                'code' => '<?php
                    /** @template T of object */
                    interface DomainRepository
                    {
                        /** @param T $entity */
                        public function add(object $entity): void;
                    }

                    class Foo {}

                    /** @template-extends DomainRepository<Foo> */
                    interface FooRepositoryInterface extends DomainRepository {}

                    /** @template B of object */
                    abstract class BaseRepository
                    {
                        /** @param B $entity */
                        public function add(object $entity): void {}
                    }

                    /** @template-extends BaseRepository<Foo> */
                    final class FooRepository extends BaseRepository implements FooRepositoryInterface {}',
            ],
            'templatedParentMethodImplementsAnInterfaceOfTheChild' => [
                'code' => '<?php
                    /** @template T of object */
                    interface DomainRepository
                    {
                        /** @return T */
                        public function oneOfId(string $id): object;
                    }

                    class Foo {}
                    class Bar {}

                    /** @template-extends DomainRepository<Foo> */
                    interface FooRepositoryInterface extends DomainRepository {}

                    /** @template-extends DomainRepository<Bar> */
                    interface BarRepositoryInterface extends DomainRepository {}

                    /** @template B of object */
                    abstract class BaseRepository
                    {
                        /** @return B */
                        public function oneOfId(string $id): object
                        {
                            throw new Exception();
                        }
                    }

                    /** @template-extends BaseRepository<Foo> */
                    class FooRepository extends BaseRepository implements FooRepositoryInterface {}

                    /** @template-extends BaseRepository<Bar> */
                    class BarRepository extends BaseRepository implements BarRepositoryInterface {}',
            ],
            'methodTemplateBoundToAnIntermediateClassTemplateOfAnObjectWithoutTypeParams' => [
                'code' => <<<'PHP'
                    <?php
                    class Model {}
                    final class Customer extends Model {}
                    final class Mechanic extends Model {}

                    /** @template TModel of Model */
                    abstract class BaseFactory
                    {
                        final public function __construct() {}

                        public static function new(): static
                        {
                            return new static();
                        }

                        /**
                         * @template TRelated of Model
                         * @param BaseFactory<TRelated> $factory
                         */
                        public function for(BaseFactory $factory): void {}
                    }

                    /**
                     * @template TModel of Model
                     * @extends BaseFactory<TModel>
                     */
                    abstract class Factory extends BaseFactory
                    {
                        /**
                         * @template TRelated of Model
                         * @param BaseFactory<TRelated> $factory
                         */
                        #[\Override]
                        public function for(BaseFactory $factory): void {}
                    }

                    /** @extends Factory<Customer> */
                    final class CustomerFactory extends Factory {}

                    /**
                     * @template TMechanic of Mechanic
                     * @extends Factory<TMechanic>
                     */
                    final class MechanicFactory extends Factory {}

                    function test(CustomerFactory $customers): void
                    {
                        $customers->for(MechanicFactory::new());
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['UnsafeGenericInstantiation'],
                'php_version' => '8.3',
            ],
            'methodTemplateBoundToAnIntermediateClassParamOfAnObjectWithoutTypeParams' => [
                'code' => <<<'PHP'
                    <?php
                    class Model {}
                    final class Customer extends Model {}
                    final class Mechanic extends Model {}

                    /** @template TModel of Model */
                    abstract class BaseFactory
                    {
                        final public function __construct() {}

                        public static function new(): static
                        {
                            return new static();
                        }

                        /**
                         * @template TRelated of Model
                         * @param BaseFactory<TRelated> $factory
                         */
                        public function for(BaseFactory $factory): void {}
                    }

                    /**
                     * @template TModel of Model
                     * @extends BaseFactory<TModel>
                     */
                    abstract class Factory extends BaseFactory
                    {
                        /**
                         * @template TRelated of Model
                         * @param BaseFactory<TRelated> $factory
                         */
                        #[\Override]
                        public function for(BaseFactory $factory): void {}
                    }

                    /** @extends Factory<Customer> */
                    final class CustomerFactory extends Factory {}

                    /**
                     * @template TMechanic of Mechanic
                     * @extends Factory<TMechanic>
                     */
                    final class MechanicFactory extends Factory {}

                    function test(CustomerFactory $customers): void
                    {
                        $customers->for(CustomerFactory::new());
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['UnsafeGenericInstantiation'],
                'php_version' => '8.3',
            ],
            'implementedTemplateWithUnionOfOwnTemplateIsResolvedAtTheCall' => [
                'code' => '<?php
                    /** @template T1 */
                    interface InputType {
                        /** @return T1 */
                        public function castValue(mixed $value);
                    }

                    /**
                     * @template T2
                     * @implements InputType<T2|null>
                     */
                    final class NullableType implements InputType {
                        /** @param T2 $innerType */
                        public function __construct(private $innerType) {}

                        public function castValue(mixed $value) {
                            throw new \Exception("irrelevant");
                        }
                    }

                    /** @var NullableType<string> $n */
                    $n = new NullableType("a");
                    $result = $n->castValue(1);',
                'assertions' => [
                    '$result===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'implementedTemplateWithOwnTemplateIsResolvedAtTheCall' => [
                'code' => '<?php
                    /** @template T1 */
                    interface Box {
                        /** @return T1 */
                        public function get();
                    }

                    /**
                     * @template T2
                     * @implements Box<list<T2>>
                     */
                    final class ListBox implements Box {
                        /** @param list<T2> $items */
                        public function __construct(private array $items) {}

                        public function get() {
                            return $this->items;
                        }
                    }

                    /** @var ListBox<int> $box */
                    $box = new ListBox([1]);
                    $items = $box->get();',
                'assertions' => [
                    '$items===' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedDocblockReturnTypeResolvesThroughSubclassTemplates' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     */
                    interface ReadableList {
                        /** @return list<T> */
                        public function toArray(): array;
                    }

                    /**
                     * @template T
                     * @implements ReadableList<T>
                     */
                    class Collection implements ReadableList {
                        /** @param list<T> $values */
                        public function __construct(protected array $values = []) {}

                        public function toArray(): array {
                            return $this->values;
                        }
                    }

                    /**
                     * @template T of scalar
                     * @extends Collection<T>
                     */
                    class ScalarList extends Collection {}

                    /** @var ScalarList<string> $strings */
                    $strings = new ScalarList();
                    $list = $strings->toArray();
                ',
                'assertions' => [
                    '$list===' => 'list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedUnionKeepsTheMemberWithTheKeyOfTheTemplateArgument' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @var T|array<string, int> */
                        public $property = [];

                        /** @param T|array<string, int> $x */
                        abstract public function take($x): void;
                    }

                    /** @extends Base<array<string, string>> */
                    class Child extends Base {
                        public function take($x): void {
                            /** @psalm-check-type-exact $x = array<string, int|string> */
                            echo count($x);
                        }
                    }

                    function test(Child $child): void {
                        $child->take(["a" => 1]);
                        $child->take(["a" => "b"]);
                        $child->property = ["a" => 1];
                        $child->property = ["a" => "b"];
                    }',
            ],
            'inheritedIntersectionWithATemplateKeepsItsMembers' => [
                'code' => '<?php
                    interface Animal {
                        public function name(): string;
                    }

                    /** @template T of object */
                    abstract class Base {
                        /** @param T&Countable $x */
                        abstract public function first($x): int;

                        /** @param Countable&T $x */
                        abstract public function second($x): int;

                        /** @param list<T&Countable> $xs */
                        abstract public function nested($xs): int;
                    }

                    /**
                     * @template U of Animal
                     * @extends Base<U>
                     */
                    abstract class Middle extends Base {}

                    /** @extends Middle<Animal> */
                    class Child extends Middle {
                        public function first($x): int {
                            return count($x) + strlen($x->name());
                        }

                        public function second($x): int {
                            return count($x) + strlen($x->name());
                        }

                        public function nested($xs): int {
                            return count($xs[0]) + strlen($xs[0]->name());
                        }
                    }',
            ],
            'inheritedIntersectionWithATemplateGivenAUnionIsAUnionOfIntersections' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /** @template T of object */
                    abstract class Base {
                        /** @param T&Countable $x */
                        abstract public function take($x): int;
                    }

                    /** @extends Base<A|B> */
                    class Child extends Base {
                        public function take($x): int {
                            /** @psalm-check-type-exact $x = (A&Countable)|(B&Countable) */
                            return count($x);
                        }
                    }',
            ],
            'inheritedIntersectionWithATemplatePassedThroughClassesInBetween' => [
                'code' => '<?php
                    /** @template T of object */
                    abstract class Base {
                        /** @var (Countable&T)|null */
                        public $property = null;

                        /** @var (Countable&T)|null */
                        public $redeclared = null;

                        /** @param Countable&T $x */
                        abstract public function take($x): int;
                    }

                    /**
                     * @template U of object
                     * @extends Base<U>
                     */
                    abstract class Middle extends Base {}

                    /**
                     * @template V of object
                     * @extends Middle<V>
                     */
                    class Child extends Middle {
                        public $redeclared = null;

                        public function take($x): int {
                            return count($x);
                        }
                    }

                    /**
                     * @param Child<ArrayObject<int, int>> $child
                     * @param ArrayObject<int, int> $object
                     */
                    function test(Child $child, ArrayObject $object): int {
                        $child->property = $object;
                        $child->redeclared = $object;

                        return $child->take($object);
                    }',
            ],
            'extendedIntersectionWithATemplateKeepsItsMembers' => [
                'code' => '<?php
                    interface Marked {
                        public function mark(): int;
                    }

                    interface Named {
                        public function name(): string;
                    }

                    class A {}

                    /** @template T of object */
                    abstract class Base {
                        /** @var (Countable&T)|null */
                        public $property = null;

                        /** @param T $x */
                        abstract public function take($x): int;
                    }

                    /**
                     * @template U of object
                     * @template W of object
                     * @extends Base<U&Marked&W>
                     */
                    abstract class Middle extends Base {}

                    /**
                     * @template V of object
                     * @extends Middle<V, Named>
                     */
                    class Child extends Middle {
                        public $property = null;

                        public function take($x): int {
                            return $x->mark() + strlen($x->name()) + ($this->property ? $this->property->mark() : 0);
                        }
                    }

                    /** @extends Middle<A, Named> */
                    class ConcreteChild extends Middle {
                        public function take($x): int {
                            /** @psalm-check-type-exact $x = A&Marked&Named */
                            return $x->mark() + strlen($x->name());
                        }
                    }

                    /** @param Child<A> $child */
                    function test(Child $child): int {
                        $property = $child->property;

                        return $property ? $property->mark() + strlen($property->name()) : 0;
                    }',
            ],
            'extendedIntersectionWithATemplateIsReadFromAReceiver' => [
                'code' => '<?php
                    interface Marked {}

                    class A {}

                    /** @template T */
                    abstract class Base {
                        /** @return T */
                        abstract public function get();

                        /** @param T $value */
                        abstract public function set($value): void;
                    }

                    /**
                     * @template T of object
                     * @extends Base<T&Marked>
                     */
                    abstract class Middle extends Base {}

                    /**
                     * @template U of object
                     * @extends Middle<U>
                     */
                    abstract class Child extends Middle {}

                    /**
                     * @param Middle<A> $middle
                     * @param Child<A> $child
                     */
                    function test(Middle $middle, Child $child, A&Marked $marked): void {
                        $from_middle = $middle->get();
                        /** @psalm-check-type-exact $from_middle = A&Marked */
                        $from_child = $child->get();
                        /** @psalm-check-type-exact $from_child = A&Marked */
                        $middle->set($marked);
                        $child->set($marked);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'extendedConstantKeepsTheArrayShapesNextToIt' => [
                'code' => '<?php
                    class A {
                        const DEFAULTS = ["id" => 1];
                    }

                    /** @template T */
                    abstract class Base {
                        /** @return T */
                        abstract public function get();

                        /** @param T $value */
                        abstract public function set($value): void;
                    }

                    /** @extends Base<A::DEFAULTS|array{name: string}> */
                    abstract class Concrete extends Base {}

                    /**
                     * @template T
                     * @extends Base<T|array{name: string}>
                     */
                    abstract class Generic extends Base {}

                    /** @param Generic<array{id: int}> $generic */
                    function test(Concrete $concrete, Generic $generic): void {
                        $from_concrete = $concrete->get();
                        /** @psalm-check-type-exact $from_concrete = array{id: 1}|array{name: string} */
                        $from_generic = $generic->get();
                        /** @psalm-check-type-exact $from_generic = array{id: int}|array{name: string} */
                    }',
            ],
            'arrayGivenToATemplateExtendingAUnionWithAnotherArrayKeepsBoth' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @return T */
                        abstract public function get();
                    }

                    /**
                     * @template T
                     * @extends Base<T|array{error: string}>
                     */
                    abstract class Result extends Base {}

                    /** @extends Result<array{id: int}> */
                    abstract class UserResult extends Result {}

                    abstract class AdminResult extends UserResult {}

                    /**
                     * @template U
                     * @extends Result<U|array{page: int}>
                     */
                    abstract class PageResult extends Result {}

                    /**
                     * @template T
                     * @extends Base<T|list<int>>
                     */
                    abstract class IntsOr extends Base {}

                    /** @extends IntsOr<list<string>> */
                    abstract class IntsOrStrings extends IntsOr {}

                    /** @param PageResult<array{id: int}> $page */
                    function test(UserResult $user, AdminResult $admin, PageResult $page, IntsOrStrings $list): void {
                        $from_user = $user->get();
                        /** @psalm-check-type-exact $from_user = array{error: string}|array{id: int} */
                        $from_admin = $admin->get();
                        /** @psalm-check-type-exact $from_admin = array{error: string}|array{id: int} */
                        $from_page = $page->get();
                        /** @psalm-check-type-exact $from_page = array{error: string}|array{id: int}|array{page: int} */
                        $from_list = $list->get();
                        /** @psalm-check-type-exact $from_list = list<int|string> */
                    }',
            ],
            'arrayGivenToATemplateExtendingAUnionWithAnotherArrayIsAcceptedByTheParams' => [
                'code' => '<?php
                    /** @template T */
                    interface Store {
                        /** @param T $value */
                        public function set($value): void;
                    }

                    /**
                     * @template T
                     * @extends Store<T|array{error: string}>
                     */
                    interface ResultStore extends Store {}

                    /** @extends ResultStore<array{id: int}> */
                    interface UserStore extends ResultStore {}

                    function test(UserStore $store): void {
                        $store->set(["error" => "x"]);
                        $store->set(["id" => 1]);
                    }',
            ],
            'arrayOfATemplateDefaultExtendingAUnionWithAnotherArrayKeepsBoth' => [
                'code' => '<?php
                    /** @template T of array */
                    abstract class Base {
                        /** @var T|null */
                        public $value = null;

                        /** @param key-of<T> $key */
                        abstract public function setKey($key): void;
                    }

                    /**
                     * @template T of array{id: int} = array{id: int}
                     * @extends Base<T|array{error: string}>
                     */
                    abstract class Result extends Base {}

                    abstract class DefaultResult extends Result {
                        public $value = ["error" => "x"];

                        public function setKey($key): void {
                            if ($key === "error") {
                                echo "error";
                            }
                        }
                    }

                    function test(DefaultResult $result): void {
                        $result->setKey("error");
                        $result->setKey("id");
                    }',
            ],
            'assertionOfAnOverriddenMethodWithoutReturnTypeHasTheTypeArgumentsOfTheReceiver' => [
                'code' => '<?php
                    /** @template T */
                    interface Checker {
                        /** @psalm-assert T $value */
                        public function check(mixed $value);
                    }

                    /** @implements Checker<int> */
                    class IntChecker implements Checker {
                        public function check(mixed $value) {}
                    }

                    /**
                     * @template V
                     * @implements Checker<V>
                     */
                    class GenericChecker implements Checker {
                        public function check(mixed $value) {}
                    }

                    /** @param GenericChecker<string> $generic */
                    function test(IntChecker $ints, GenericChecker $generic, mixed $a, mixed $b): void {
                        $ints->check($a);
                        /** @psalm-check-type-exact $a = int */
                        $generic->check($b);
                        /** @psalm-check-type-exact $b = string */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType'],
                'php_version' => '8.0',
            ],
            'assertionOfAnOverriddenMethodWithoutReturnTypeInsideTheClass' => [
                'code' => '<?php
                    /** @template T */
                    interface Checker {
                        /** @psalm-assert T $value */
                        public function check(mixed $value);
                    }

                    /**
                     * @template V
                     * @implements Checker<V>
                     */
                    class GenericChecker implements Checker {
                        public function check(mixed $value) {}

                        /** @return V */
                        public function checked(mixed $value): mixed {
                            $this->check($value);

                            return $value;
                        }
                    }

                    /** @extends GenericChecker<string> */
                    class StringChecker extends GenericChecker {
                        public function check(mixed $value) {}

                        public function childChecked(mixed $value): void {
                            $this->check($value);
                            /** @psalm-check-type-exact $value = string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType'],
                'php_version' => '8.0',
            ],
            'missingTypeArgumentIsMixedInTheUnionOfAnExtendedClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @return T */
                        abstract public function get();
                    }

                    /**
                     * @template A
                     * @template B
                     * @extends Base<B|null>
                     */
                    abstract class Pair extends Base {}

                    /** @param Pair<int> $pair */
                    function test(Pair $pair): void {
                        $value = $pair->get();
                        /** @psalm-check-type-exact $value = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam', 'MissingTypeArguments', 'MixedAssignment'],
            ],
            'extendedIntersectionWithATemplateOfTwoParentsOfAnInterface' => [
                'code' => '<?php
                    interface Marked {
                        public function mark(): int;
                    }

                    interface Named {
                        public function name(): string;
                    }

                    class A {}

                    class Good extends A implements Marked, Named {
                        public function mark(): int {
                            return 1;
                        }

                        public function name(): string {
                            return "";
                        }
                    }

                    /** @template T of object */
                    interface Root {
                        /** @param T $x */
                        public function take($x): int;
                    }

                    /**
                     * @template U of object
                     * @template W of object
                     * @extends Root<U&Marked&W>
                     */
                    interface First extends Root {}

                    /**
                     * @template U of object
                     * @template W of object
                     * @extends Root<U&Marked&W>
                     */
                    interface Second extends Root {}

                    /**
                     * @template X of object
                     * @template Y of object
                     * @extends First<X, Y>
                     * @extends Second<X, Y>
                     */
                    interface Both extends First, Second {}

                    /** @implements Both<A, Named> */
                    abstract class Child implements Both {
                        public function take($x): int {
                            return $x->mark() + strlen($x->name());
                        }
                    }

                    function test(Child $child): int {
                        return $child->take(new Good);
                    }',
            ],
            'extendedIntersectionWithATemplateHoldingTheTemplate' => [
                'code' => '<?php
                    class A {}

                    /** @template TValue */
                    interface Box {}

                    /** @template T of object */
                    abstract class Base {
                        /** @param T $x */
                        abstract public function take($x): void;
                    }

                    /**
                     * @template U of object
                     * @extends Base<U&Box<U>>
                     */
                    abstract class Middle extends Base {}

                    /** @extends Middle<A> */
                    class Child extends Middle {
                        public function take($x): void {}
                    }

                    /** @param A&Box<A> $x */
                    function test(Child $child, A $x): void {
                        $child->take($x);
                    }',
            ],
            'inheritedTypeComputedFromATemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, scalar>
                     * @template K of string
                     */
                    abstract class Base {
                        /** @var list<value-of<T>> */
                        public array $values = [];

                        /** @param value-of<T> $v */
                        abstract public function value($v): int;

                        /** @param list<key-of<T>> $v */
                        abstract public function keys($v): string;

                        /** @param T[K] $v */
                        abstract public function item($v): int;

                        /** @param (T is array{a: int} ? value-of<T> : string) $v */
                        abstract public function conditional($v): int;
                    }

                    /** @extends Base<array{a: int}, "a"> */
                    class C extends Base {
                        public function value($v): int {
                            /** @psalm-check-type-exact $v = int */
                            return $v;
                        }

                        public function keys($v): string {
                            /** @psalm-check-type-exact $v = list<"a"> */
                            return $v[0] ?? "";
                        }

                        public function item($v): int {
                            /** @psalm-check-type-exact $v = int */
                            return $v;
                        }

                        public function conditional($v): int {
                            /** @psalm-check-type-exact $v = int */
                            return $v;
                        }

                        public function first(): int {
                            return $this->values[0] ?? 0;
                        }
                    }',
            ],
            'inheritedPropertiesOfATemplate' => [
                'code' => '<?php
                    /** @template T of object */
                    abstract class Base {
                        /** @param properties-of<T> $v */
                        abstract public function set($v): int;
                    }

                    final class Row {
                        public int $id = 0;
                    }

                    /** @extends Base<Row> */
                    class C extends Base {
                        public function set($v): int {
                            /** @psalm-check-type-exact $v = array{id: int} */
                            return $v["id"];
                        }
                    }',
            ],
            'inheritedConditionalTypeOnATemplateGivenAUnionIsOfBothBranches' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param (T is int ? 1 : "a") $v */
                        abstract public function set($v): void;
                    }

                    /** @extends Base<int|string> */
                    class Both extends Base {
                        public function set($v): void {
                            /** @psalm-check-type-exact $v = 1|"a" */;
                        }
                    }

                    /** @extends Base<float> */
                    class Neither extends Base {
                        public function set($v): void {
                            /** @psalm-check-type-exact $v = "a" */;
                        }
                    }',
            ],
            'inheritedTypeComputedFromATemplatePassedThroughAClassInBetween' => [
                'code' => '<?php
                    /** @template T of array<string, scalar> */
                    abstract class Base {
                        /** @param value-of<T> $v */
                        abstract public function value($v): int;

                        /** @param (T is array{a: int} ? int : string) $v */
                        abstract public function conditional($v): void;
                    }

                    /**
                     * @template U of array<string, scalar>
                     * @extends Base<U>
                     */
                    abstract class Middle extends Base {
                        public function conditional($v): void {}
                    }

                    /** @extends Middle<array{a: int}> */
                    class C extends Middle {
                        public function value($v): int {
                            return $v;
                        }

                        public function conditional($v): void {
                            /** @psalm-check-type-exact $v = int */;
                        }
                    }

                    /** @param Middle<array{a: int}> $middle */
                    function f(Middle $middle): int {
                        $middle->conditional(1);
                        return $middle->value(1);
                    }',
            ],
            'inheritedOffsetOfATemplateOfTheMethodKeepsIt' => [
                'code' => '<?php
                    /** @template T of array<string, scalar> */
                    abstract class Base {
                        /**
                         * @template K of key-of<T>
                         * @param K $k
                         * @param T[K] $v
                         */
                        abstract public function set($k, $v): void;
                    }

                    /** @extends Base<array{a: int, b: string}> */
                    class C extends Base {
                        public function set($k, $v): void {}
                    }

                    (new C)->set("a", 1);
                    (new C)->set("b", "x");',
            ],
            'overrideTakesTheValuesAtAnOffsetOfATemplateOfTheMethod' => [
                'code' => '<?php
                    /** @template TArray of array */
                    interface Store {
                        /**
                         * @template K of key-of<TArray>
                         * @param K $offset
                         * @param TArray[K] $value
                         */
                        public function set($offset, $value): void;
                    }

                    /** @implements Store<array{id: string, n: int}> */
                    final class Widens implements Store {
                        /**
                         * @param "id"|"n" $offset
                         * @param string|int $value
                         */
                        public function set($offset, $value): void {}
                    }',
            ],
            'overrideTakesAnArrayOfTheValuesAtAnOffsetOfATemplateOfTheMethod' => [
                'code' => '<?php
                    /** @template TArray of array */
                    interface Store {
                        /**
                         * @template K of key-of<TArray>
                         * @param array<int, TArray[K]> $values
                         */
                        public function set($values): void;
                    }

                    /** @implements Store<array{id: string, n: int}> */
                    final class Widens implements Store {
                        /** @param array<int, string|int> $values */
                        public function set($values): void {}
                    }',
            ],
            'overrideTakesTheValueOfATemplateOfTheMethodAtAnOffsetOfTheClass' => [
                'code' => '<?php
                    /** @template TKey of string */
                    interface Setter {
                        /**
                         * @template A of array{id: int, n: string}
                         * @template K of TKey
                         * @param A $array
                         * @param A[K] $value
                         */
                        public function set($array, $value): void;
                    }

                    /** @implements Setter<"id"> */
                    final class Node implements Setter {
                        /**
                         * @param array{id: int, n: string} $array
                         * @param int $value
                         */
                        public function set($array, $value): void {}
                    }',
            ],
            'inheritedClassStringOfAnIntersectionWithATemplateKeepsItsMembers' => [
                'code' => '<?php
                    class A {}

                    /** @template T of object */
                    abstract class Base {
                        /** @param class-string<Countable&T> $x */
                        abstract public function set($x): void;
                    }

                    /** @extends Base<A> */
                    class C extends Base {
                        public function set($x): void {
                            /** @psalm-check-type-exact $x = class-string<Countable&A> */;
                        }
                    }',
            ],
            'inheritedIntersectionWithATemplateGivenATemplate' => [
                'code' => '<?php
                    /** @template T of object */
                    abstract class Base {
                        /** @param T&Countable $x */
                        abstract public function take($x): int;
                    }

                    /**
                     * @template U of object
                     * @extends Base<U>
                     */
                    class Child extends Base {
                        public function take($x): int {
                            return count($x);
                        }
                    }

                    /** @param Child<ArrayObject<int, int>> $child */
                    function test(Child $child): int {
                        return $child->take(new ArrayObject([1]));
                    }',
            ],
            'inheritedDocblockReturnTypeResolvesSwappedTemplates' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     */
                    interface Pair {
                        /** @return array{A, B} */
                        public function toArray(): array;
                    }

                    /**
                     * @template K
                     * @template V
                     * @implements Pair<V, K>
                     */
                    class Impl implements Pair {
                        /** @param array{V, K} $pair */
                        public function __construct(private array $pair) {}

                        public function toArray(): array {
                            return $this->pair;
                        }
                    }

                    /**
                     * @template X
                     * @template Y
                     * @extends Impl<Y, X>
                     */
                    class Swapped extends Impl {}

                    /** @var Swapped<int, string> $swapped */
                    $swapped = new Swapped([1, "a"]);
                    $pair = $swapped->toArray();
                ',
                'assertions' => [
                    '$pair===' => 'list{int, string}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newResolvesATemplateNotGivenToTheParentToItsBound' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Collection {
                        /** @param list<T> $values */
                        public function __construct(public array $values) {}
                    }

                    /**
                     * @template TValue
                     * @template TContext as array
                     * @extends Collection<TValue>
                     */
                    final class Table extends Collection {}

                    /** @return Table<int, array> */
                    function make(): Table {
                        return new Table([1]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'interface' => [
                'code' => '<?php
                    /**
                     * Singleton interface
                     *
                     * @template T
                     */
                    interface ISingleton {

                        /**
                         * getInstance interface
                         *
                         * @return T
                         */
                        public static function getInstance();
                    }

                    /**
                     * @psalm-consistent-constructor
                     *
                     * @implements ISingleton<Singleton&static>
                     */
                    abstract class Singleton implements ISingleton {

                        /**
                         * By default, disallow construction of child classes.
                         */
                        protected function __construct() {
                        }

                        /**
                         * Instance array
                         *
                         * @var array<class-string<static>, static>
                         */
                        private static array $instances = [];

                        /**
                         * Clear all instances
                         */
                        public static function clear(): void {
                            self::$instances = [];
                        }

                        /**
                         * Get instance
                         */
                        public static function getInstance(): static {
                            $class = static::class;
                            return self::$instances[$class] ??= new static();
                        }
                    }

                    class a extends Singleton {

                    }

                    $a = a::getInstance();
                ',
                'assertions' => [
                    '$a===' => 'a',
                ],
            ],
            'phanTuple' => [
                'code' => '<?php
                    namespace Phan\Library;

                    /**
                     * An abstract tuple.
                     */
                    abstract class Tuple
                    {
                        /** @var int */
                        const ARITY = 0;

                        /**
                         * @return int
                         * The arity of this tuple
                         */
                        public function arity(): int
                        {
                            return static::ARITY;
                        }

                        /**
                         * @return array
                         * An array of all elements in this tuple.
                         */
                        abstract public function toArray(): array;
                    }

                    /**
                     * A tuple of 1 element.
                     *
                     * @template T0
                     * The type of element zero
                     */
                    class Tuple1 extends Tuple
                    {
                        /** @var int */
                        const ARITY = 1;

                        /** @var T0 */
                        public $_0;

                        /**
                         * @param T0 $_0
                         * The 0th element
                         */
                        public function __construct($_0) {
                            $this->_0 = $_0;
                        }

                        /**
                         * @return int
                         * The arity of this tuple
                         */
                        public function arity(): int
                        {
                            return static::ARITY;
                        }

                        /**
                         * @return array
                         * An array of all elements in this tuple.
                         */
                        public function toArray(): array
                        {
                            return [
                                $this->_0,
                            ];
                        }
                    }

                    /**
                     * A tuple of 2 elements.
                     *
                     * @template T0
                     * The type of element zero
                     *
                     * @template T1
                     * The type of element one
                     *
                     * @extends Tuple1<T0>
                     */
                    class Tuple2 extends Tuple1
                    {
                        /** @var int */
                        const ARITY = 2;

                        /** @var T1 */
                        public $_1;

                        /**
                         * @param T0 $_0
                         * The 0th element
                         *
                         * @param T1 $_1
                         * The 1st element
                         */
                        public function __construct($_0, $_1) {
                            parent::__construct($_0);
                            $this->_1 = $_1;
                        }

                        /**
                         * @return array
                         * An array of all elements in this tuple.
                         */
                        public function toArray(): array
                        {
                            return [
                                $this->_0,
                                $this->_1,
                            ];
                        }
                    }

                    $a = new Tuple2("cool", 5);

                    /** @return void */
                    function takes_int(int $i) {}

                    /** @return void */
                    function takes_string(string $s) {}

                    takes_string($a->_0);
                    takes_int($a->_1);',
            ],
            'templateExtendsSameName' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     */
                    class ValueContainer
                    {
                        /**
                         * @var TValue
                         */
                        private $v;
                        /**
                         * @param TValue $v
                         */
                        public function __construct($v)
                        {
                            $this->v = $v;
                        }
                        /**
                         * @return TValue
                         */
                        public function getValue()
                        {
                            return $this->v;
                        }
                    }

                    /**
                     * @template TKey
                     * @template TValue
                     * @template-extends ValueContainer<TValue>
                     */
                    class KeyValueContainer extends ValueContainer
                    {
                        /**
                         * @var TKey
                         */
                        private $k;
                        /**
                         * @param TKey $k
                         * @param TValue $v
                         */
                        public function __construct($k, $v)
                        {
                            $this->k = $k;
                            parent::__construct($v);
                        }
                        /**
                         * @return TKey
                         */
                        public function getKey()
                        {
                            return $this->k;
                        }
                    }
                    $a = new KeyValueContainer("hello", 15);
                    $b = $a->getValue();',
                'assertions' => [
                    '$a' => 'KeyValueContainer<string, int>',
                    '$b' => 'int',
                ],
            ],
            'templateExtendsDifferentName' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     */
                    class ValueContainer
                    {
                        /**
                         * @var TValue
                         */
                        private $v;
                        /**
                         * @param TValue $v
                         */
                        public function __construct($v)
                        {
                            $this->v = $v;
                        }
                        /**
                         * @return TValue
                         */
                        public function getValue()
                        {
                            return $this->v;
                        }
                    }

                    /**
                     * @template TKey
                     * @template Tv
                     * @template-extends ValueContainer<Tv>
                     */
                    class KeyValueContainer extends ValueContainer
                    {
                        /**
                         * @var TKey
                         */
                        private $k;
                        /**
                         * @param TKey $k
                         * @param Tv $v
                         */
                        public function __construct($k, $v)
                        {
                            $this->k = $k;
                            parent::__construct($v);
                        }
                        /**
                         * @return TKey
                         */
                        public function getKey()
                        {
                            return $this->k;
                        }
                    }
                    $a = new KeyValueContainer("hello", 15);
                    $b = $a->getValue();',
                'assertions' => [
                    '$a' => 'KeyValueContainer<string, int>',
                    '$b' => 'int',
                ],
            ],
            'extendsWithNonTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    abstract class Container
                    {
                        /**
                         * @return T
                         */
                        public abstract function getItem();
                    }

                    class Foo
                    {
                    }

                    /**
                     * @template-extends Container<Foo>
                     */
                    class FooContainer extends Container
                    {
                        /**
                         * @return Foo
                         */
                        public function getItem()
                        {
                            return new Foo();
                        }
                    }

                    /**
                     * @template TItem
                     * @param Container<TItem> $c
                     * @return TItem
                     */
                    function getItemFromContainer(Container $c) {
                        return $c->getItem();
                    }

                    $fc = new FooContainer();

                    $f1 = $fc->getItem();
                    $f2 = getItemFromContainer($fc);',
                'assertions' => [
                    '$fc' => 'FooContainer',
                    '$f1' => 'Foo',
                    '$f2' => 'Foo',
                ],
            ],
            'supportBareExtends' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    abstract class Container
                    {
                        /**
                         * @return T
                         */
                        public abstract function getItem();
                    }

                    class Foo
                    {
                    }

                    /**
                     * @extends Container<Foo>
                     */
                    class FooContainer extends Container
                    {
                        /**
                         * @return Foo
                         */
                        public function getItem()
                        {
                            return new Foo();
                        }
                    }

                    /**
                     * @template TItem
                     * @param Container<TItem> $c
                     * @return TItem
                     */
                    function getItemFromContainer(Container $c) {
                        return $c->getItem();
                    }

                    $fc = new FooContainer();

                    $f1 = $fc->getItem();
                    $f2 = getItemFromContainer($fc);',
                'assertions' => [
                    '$fc' => 'FooContainer',
                    '$f1' => 'Foo',
                    '$f2' => 'Foo',
                ],
            ],
            'allowExtendingParameterisedTypeParam' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     */
                    abstract class Container
                    {
                        /**
                         * @param T $obj
                         */
                        abstract public function uri($obj) : string;
                    }

                    class Foo {}

                    /**
                     * @template-extends Container<Foo>
                     */
                    class FooContainer extends Container {
                        /** @param Foo $obj */
                        public function uri($obj) : string {
                            return "hello";
                        }
                    }',
            ],
            'extendsWithNonTemplateWithoutImplementing' => [
                'code' => '<?php
                    /**
                     * @template T as array-key
                     */
                    abstract class User
                    {
                        /**
                         * @var T
                         */
                        private $id;
                        /**
                         * @param T $id
                         */
                        public function __construct($id)
                        {
                            $this->id = $id;
                        }
                        /**
                         * @return T
                         */
                        public function getID()
                        {
                            return $this->id;
                        }
                    }

                    /**
                     * @template-extends User<int>
                     */
                    class AppUser extends User {}

                    $au = new AppUser(-1);
                    $id = $au->getId();',
                'assertions' => [
                    '$au' => 'AppUser',
                    '$id' => 'int',
                ],
            ],
            'extendsTwiceSameNameCorrect' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Container
                    {
                        /**
                         * @var T
                         */
                        private $v;
                        /**
                         * @param T $v
                         */
                        public function __construct($v)
                        {
                            $this->v = $v;
                        }
                        /**
                         * @return T
                         */
                        public function getValue()
                        {
                            return $this->v;
                        }
                    }

                    /**
                     * @template T
                     * @template-extends Container<T>
                     */
                    class ChildContainer extends Container {}

                    /**
                     * @template T
                     * @template-extends ChildContainer<T>
                     */
                    class GrandChildContainer extends ChildContainer {}

                    $fc = new GrandChildContainer(5);
                    $a = $fc->getValue();',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'extendsTwiceDifferentNameUnbrokenChain' => [
                'code' => '<?php
                    /**
                     * @psalm-template T1
                     */
                    class Container
                    {
                        /**
                         * @var T1
                         */
                        private $v;

                        /**
                         * @param T1 $v
                         */
                        public function __construct($v)
                        {
                            $this->v = $v;
                        }

                        /**
                         * @return T1
                         */
                        public function getValue()
                        {
                            return $this->v;
                        }
                    }

                    /**
                     * @psalm-template T2
                     * @extends Container<T2>
                     */
                    class ChildContainer extends Container {}

                    /**
                     * @psalm-template T3
                     * @extends ChildContainer<T3>
                     */
                    class GrandChildContainer extends ChildContainer {}

                    $fc = new GrandChildContainer(5);
                    $a = $fc->getValue();',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'templateExtendsOnceAndBound' => [
                'code' => '<?php
                    /** @template T1 */
                    class Repo {
                        /** @return ?T1 */
                        public function findOne() {
                            return null;
                        }
                    }

                    class SpecificEntity {}

                    /** @template-extends Repo<SpecificEntity> */
                    class AnotherRepo extends Repo {}

                    $a = new AnotherRepo();
                    $b = $a->findOne();',
                'assertions' => [
                    '$a' => 'AnotherRepo',
                    '$b' => 'SpecificEntity|null',
                ],
            ],
            'templateExtendsTwiceAndBound' => [
                'code' => '<?php
                    /** @template T1 */
                    class Repo {
                        /** @return ?T1 */
                        public function findOne() {
                            return null;
                        }
                    }

                    /**
                     * @template T2
                     * @template-extends Repo<T2>
                     */
                    class CommonAppRepo extends Repo {}

                    class SpecificEntity {}

                    /** @template-extends CommonAppRepo<SpecificEntity> */
                    class SpecificRepo extends CommonAppRepo {}

                    $a = new SpecificRepo();
                    $b = $a->findOne();',
                'assertions' => [
                    '$a' => 'SpecificRepo',
                    '$b' => 'SpecificEntity|null',
                ],
            ],
            'multipleArgConstraints' => [
                'code' => '<?php
                    class A {}
                    class AChild extends A {}

                    /**
                     * @template T
                     * @param callable(T):void $c1
                     * @param callable(T):void $c2
                     * @param T $a
                     */
                    function foo(callable $c1, callable $c2, $a): void {
                        $c1($a);
                        $c2($a);
                    }

                    foo(
                        function(A $_a) : void {},
                        function(A $_a) : void {},
                        new A()
                    );

                    foo(
                        function(A $_a) : void {},
                        function(A $_a) : void {},
                        new AChild()
                    );',
            ],
            'templatedInterfaceExtendedMethodInheritReturnType' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @template-implements IteratorAggregate<int, Foo>
                     */
                    class SomeIterator implements IteratorAggregate
                    {
                        public function getIterator() {
                            yield new Foo;
                        }
                    }

                    $i = (new SomeIterator())->getIterator();',
                'assertions' => [
                    '$i' => 'Traversable[impure]<int, Foo>',
                ],
            ],
            'templateCountOnExtendedAndImplemented' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Selectable {}

                    /**
                     * @template T
                     * @template-implements Selectable<int,T>
                     */
                    class Repository implements Selectable {}

                    interface SomeEntity {}

                    /**
                     * @template-extends Repository<SomeEntity>
                     */
                    class SomeRepository extends Repository {}',
            ],
            'iterateOverExtendedArrayObjectWithParam' => [
                'code' => '<?php
                    class O {}
                    class Foo extends O {
                        public function bar() : void {}
                    }

                    /**
                     * @template T as O
                     * @template-extends ArrayObject<int, T>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Collection extends ArrayObject
                    {
                        /** @var class-string<T> */
                        public $class;

                        /** @param class-string<T> $class */
                        public function __construct(string $class) {
                            $this->class = $class;
                        }
                    }

                    /** @return Collection<Foo> */
                    function getFooCollection() : Collection {
                        return new Collection(Foo::class);
                    }

                    foreach (getFooCollection() as $i => $foo) {
                        $foo->bar();
                    }',
            ],
            'constructExtendedArrayIteratorWithTemplateExtends' => [
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue
                     * @template-extends ArrayIterator<TKey, TValue>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Collection1 extends ArrayIterator{}

                    /**
                     * @psalm-suppress MissingTemplateParam
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Collection2 extends Collection1{}

                    /** @psalm-capabilities read-props|write-this-props */
                    class Collection3 extends Collection2{}

                    foreach ((new Collection1(["a" => "b"])) as $a) {}

                    /** @psalm-suppress MixedAssignment */
                    foreach ((new Collection2(["a" => "b"])) as $a) {}

                    /** @psalm-suppress MixedAssignment */
                    foreach ((new Collection3(["a" => "b"])) as $a) {}

                    foreach ((new Collection1([])) as $i) {}

                    /** @psalm-suppress MixedAssignment */
                    foreach ((new Collection2([])) as $i) {}

                    /** @psalm-suppress MixedAssignment */
                    foreach ((new Collection3([])) as $i) {}',
            ],
            'parentConstructorInheritedFromAGenericClassOfPhpTakesTheExtendedTypes' => [
                'code' => '<?php
                    /**
                     * @extends ArrayIterator<int, string>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Names extends ArrayIterator {}

                    /** @psalm-capabilities read-props|write-this-props */
                    final class SortedNames extends Names {
                        /** @param list<string> $names */
                        public function __construct(array $names) {
                            parent::__construct($names);
                        }
                    }

                    /**
                     * @extends ArrayObject<int, string>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Words extends ArrayObject {}

                    /** @psalm-capabilities read-props|write-this-props */
                    final class SortedWords extends Words {
                        /** @param list<string> $words */
                        public function __construct(array $words) {
                            parent::__construct($words);
                        }
                    }',
            ],
            'iterateOverExtendedArrayObjectWithoutParam' => [
                'code' => '<?php
                    class O {}
                    class Foo extends O {
                        public function bar() : void {}
                    }

                    /**
                     * @template T as O
                     * @template-extends ArrayObject<int, T>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Collection extends ArrayObject
                    {
                        /** @var class-string<T> */
                        public $class;

                        /** @param class-string<T> $class */
                        public function __construct(string $class) {
                                $this->class = $class;
                        }
                    }

                    function getFooCollection() : Collection {
                        return new Collection(Foo::class);
                    }

                    foreach (getFooCollection() as $i => $foo) {}',
            ],
            'iterateOverExtendedArrayObjectFromClassCall' => [
                'code' => '<?php
                    class O {}
                    class Foo extends O {
                        public function bar() : void {}

                        /** @return Collection<self> */
                        public static function getSelfCollection() : Collection {
                            return new Collection(self::class);
                        }
                    }

                    /**
                     * @template T as O
                     * @template-extends ArrayObject<int, T>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Collection extends ArrayObject
                    {
                        /** @var class-string<T> */
                        public $class;

                        /** @param class-string<T> $class */
                        public function __construct(string $class) {
                            $this->class = $class;
                        }
                    }

                    foreach (Foo::getSelfCollection() as $i => $foo) {
                        $foo->bar();
                    }',
            ],
            'iterateOverExtendedArrayObjectInsideClass' => [
                'code' => '<?php
                    class O {}
                    class Foo extends O {
                        public function bar() : void {}

                        /**
                         * @param Collection<self> $c
                         */
                        public static function takesSelfCollection(Collection $c) : void {
                            foreach ($c as $i => $foo) {
                                $foo->bar();
                            }
                        }
                    }

                    /**
                     * @template T as O
                     * @template-extends ArrayObject<int, T>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Collection extends ArrayObject
                    {
                        /** @var class-string<T> */
                        public $class;

                        /** @param class-string<T> $class */
                        public function __construct(string $class) {
                            $this->class = $class;
                        }
                    }',
            ],
            'iterateOverExtendedArrayObjectThisClassIteration' => [
                'code' => '<?php
                    class O {}

                    /**
                     * @template T as O
                     * @template-extends ArrayObject<int, T>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Collection extends ArrayObject
                    {
                        /** @var class-string<T> */
                        public $class;

                        /** @param class-string<T> $class */
                        public function __construct(string $class) {
                            $this->class = $class;
                        }

                        private function iterate() : void {
                            foreach ($this as $o) {}
                        }
                    }',
            ],
            'extendWithExplicitOverriddenTemplatedSignature' => [
                'code' => '<?php
                    class Obj {}

                    /**
                     * @template T1
                     */
                    class BaseContainer {
                        /** @var T1 */
                        private $t1;

                        /** @param T1 $t1 */
                        public function __construct($t1) {
                            $this->t1 = $t1;
                        }

                        /**
                         * @return T1
                         */
                        public function getValue()
                        {
                            return $this->t1;
                        }
                    }

                    /**
                     * @template T2 as Obj
                     * @template-extends BaseContainer<T2>
                     */
                    class Container extends BaseContainer {
                        /** @param T2 $t2 */
                        public function __construct($t2) {
                            parent::__construct($t2);
                        }

                        /**
                         * @return T2
                         */
                        public function getValue()
                        {
                            return parent::getValue();
                        }
                    }',
            ],
            'iterateOverExtendedArrayObjectThisClassIterationWithExplicitGetIterator' => [
                'code' => '<?php
                    class O {}
                    class Foo extends O {
                        /** @return Collection<self> */
                        public static function getSelfCollection() : Collection {
                            return new Collection(self::class);
                        }

                        public function bar() : void {}
                    }

                    /**
                     * @template T as O
                     * @template-extends ArrayObject<int, T>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Collection extends ArrayObject
                    {
                        /** @var class-string<T> */
                        public $class;

                        /** @param class-string<T> $class */
                        public function __construct(string $class) {
                            $this->class = $class;
                        }

                        /**
                         * @return \ArrayIterator<int, T>
                         * @psalm-mutation-free
                         */
                        public function getIterator() {
                            return parent::getIterator();
                        }
                    }

                    /** @return Collection<Foo> */
                    function getFooCollection() : Collection {
                        return new Collection(Foo::class);
                    }

                    foreach (getFooCollection() as $i => $foo) {
                        $foo->bar();
                    }

                    foreach (Foo::getSelfCollection() as $i => $foo) {
                        $foo->bar();
                    }',
            ],
            'iterateOverSelfImplementedIterator' => [
                'code' => '<?php
                    class O {}
                    class Foo extends O {}

                    /**
                     * @template-implements Iterator<int, Foo>
                     */
                    class FooCollection implements Iterator {
                        private function iterate() : void {
                            foreach ($this as $foo) {}
                        }
                        public function current() { return new Foo(); }
                        public function key(): int { return 0; }
                        public function next(): void {}
                        public function rewind(): void {}
                        public function valid(): bool { return false; }
                    }',
            ],

            'extendClassThatParameterizesTemplatedParent' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    abstract class Collection
                    {
                        /**
                         * @return array<T>
                         */
                        abstract function elements() : array;

                        /**
                         * @return T|null
                         */
                        public function first()
                        {
                            return $this->elements()[0] ?? null;
                        }
                    }

                    /**
                     * @template-extends Collection<int>
                     */
                    abstract class Bridge extends Collection {}


                    class Service extends Bridge
                    {
                        /**
                         * @return array<int>
                         */
                        public function elements(): array
                        {
                            return [1, 2, 3];
                        }
                    }

                    $a = (new Service)->first();',
                'assertions' => [
                    '$a' => 'int|null',
                ],
            ],
            'splObjectStorage' => [
                'code' => '<?php
                    class SomeService
                    {
                        /**
                         * @var \SplObjectStorage<\stdClass, mixed>
                         */
                        public $handlers;

                        /**
                         * @param SplObjectStorage<\stdClass, mixed> $handlers
                         */
                        public function __construct(SplObjectStorage $handlers)
                        {
                            $this->handlers = $handlers;
                        }
                    }

                    /** @var SplObjectStorage<\stdClass, mixed> */
                    $storage = new SplObjectStorage();
                    new SomeService($storage);

                    $c = new \stdClass();
                    $storage[$c] = "hello";
                    /** @psalm-suppress MixedAssignment */
                    $b = $storage->offsetGet($c);',
                'assertions' => [
                    '$b' => 'mixed',
                ],
            ],
            'extendsArrayIterator' => [
                'code' => '<?php
                    class User {}

                    /**
                     * @template-extends ArrayIterator<array-key, User>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Users extends ArrayIterator
                    {
                        public function __construct(User ...$users) {
                            parent::__construct($users);
                        }
                    }',
            ],
            'genericStaticAndSelf' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface Functor
                    {
                        /**
                         * @template U
                         *
                         * @param Closure(T):U $c
                         *
                         * @return static<U>
                         */
                        public function map(Closure $c);
                    }
                    /**
                     * @template T
                     * @implements Functor<T>
                     */
                    final class Box implements Functor
                    {
                        /**
                         * @var T
                         */
                        public $value;
                        /**
                         * @param T $x
                         */
                        public function __construct($x)
                        {
                            $this->value = $x;
                        }
                        /**
                         * @template U
                         *
                         * @param Closure(T):U $c
                         *
                         * @return self<U>
                         */
                        public function map(Closure $c)
                        {
                            return new Box($c($this->value));
                        }
                    }',
            ],
            'propertyOfAParentGivenATypeNamingAnImportedAliasIsExpanded' => [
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

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B
                     * @extends A<list<Foo>>
                     */
                    class C extends A {}

                    $instance = new C(["hello"]);
                    $output = $instance->value;',
                'assertions' => [
                    '$output===' => 'list<string>',
                ],
            ],
            'propertyOfAParentGivenATypeMentioningTheTemplatesOfTheChildIsLocalized' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @var T */
                        public mixed $value;
                    }

                    /**
                     * @template U
                     * @extends Base<list<U>>
                     */
                    abstract class Mid extends Base {}

                    /**
                     * @template K
                     * @template V
                     * @extends Base<array<K, V>>
                     */
                    abstract class Two extends Base {}

                    /**
                     * @template W
                     * @extends Two<string, W>
                     */
                    abstract class Grand extends Two {}

                    /**
                     * @param Mid<DateTime> $mid
                     * @param Two<int, string> $two
                     * @param Grand<bool> $grand
                     */
                    function read(Mid $mid, Two $two, Grand $grand): void {
                        $m = $mid->value;
                        /** @psalm-check-type-exact $m = list<DateTime> */;

                        $t = $two->value;
                        /** @psalm-check-type-exact $t = array<int, string> */;

                        $g = $grand->value;
                        /** @psalm-check-type-exact $g = array<string, bool> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAParentReadOrWrittenOnAChildWithoutTypeArgumentsTakesTheTemplatesOfTheChild' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    abstract class Items {
                        /** @var array<TKey, TValue> */
                        public array $data = [];
                    }

                    /**
                     * @template TItem
                     * @extends Items<string, TItem>
                     */
                    abstract class Collection extends Items {}

                    /** @extends Items<string, DateTime> */
                    abstract class Dates extends Items {}

                    function readAndWrite(Collection $collection, Dates $dates): void {
                        $data = $collection->data;
                        /** @psalm-check-type-exact $data = array<string, mixed> */;

                        $collection->data = ["a" => new DateTime()];

                        $dateData = $dates->data;
                        /** @psalm-check-type-exact $dateData = array<string, DateTime> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyTheClassDeclaresWrittenOnAnObjectWithoutTypeArgumentsTakesTheBound' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        public array $items = [];
                    }

                    function write(Box $box): void {
                        $box->items = [1, "a"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTypeArguments'],
                'php_version' => '8.0',
            ],
            'propertyReadBackAfterAWriteThroughASetHookOnAnObjectWithoutTypeArgumentsTakesTheBound' => [
                'code' => '<?php
                    /** @template T */
                    final class Hooked {
                        /** @var list<T> */
                        public array $data = [] {
                            set(array $value) {
                                /** @var list<T> $value */
                                $this->data = $value;
                            }
                        }
                    }

                    function make(): Hooked {
                        return new Hooked();
                    }

                    $p = make();
                    $p->data = [1];
                    $y = $p->data;',
                'assertions' => [
                    '$y===' => 'list<mixed>',
                ],
                'ignored_issues' => ['MissingTypeArguments'],
                'php_version' => '8.4',
            ],
            'composedParentArgumentBindsInheritedProperty' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template TModel of object
                     * @extends Base<Box<TModel>>
                     */
                    final class Composed extends Base {}

                    /**
                     * @template TModel of object
                     * @param Composed<TModel> $composed
                     * @return Box<TModel>
                     */
                    function generic(Composed $composed): Box {
                        return $composed->value;
                    }

                    /** @return Composed<stdClass> */
                    function make(): Composed {
                        throw new RuntimeException();
                    }

                    $value = make()->value;',
                'assertions' => [
                    '$value===' => 'Box<stdClass>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'composedParentArgumentBindsInheritedPropertyOfAList' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @var T */
                        public mixed $value;
                    }

                    /**
                     * @template U
                     * @extends Base<list<U>>
                     */
                    abstract class Mid extends Base {}

                    /** @return Mid<DateTime> */
                    function make(): Mid {
                        throw new RuntimeException();
                    }

                    $value = make()->value;',
                'assertions' => [
                    '$value===' => 'list<DateTime>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'composedParentArgumentBindsInheritedInvokable' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function __invoke(mixed $value): void {}

                        /** @param T $value */
                        public function set(mixed $value): void {}
                    }

                    /**
                     * @template TModel of object
                     * @extends Base<Box<TModel>>
                     */
                    final class Composed extends Base {}

                    /** @param callable(Box<stdClass>): void $callback */
                    function takesCallback(callable $callback): void {}

                    /** @param Composed<stdClass> $composed */
                    function f(Composed $composed): void {
                        takesCallback($composed);
                        takesCallback($composed(...));
                        takesCallback(Closure::fromCallable($composed));
                        takesCallback([$composed, "set"]);
                        takesCallback($composed->set(...));
                        takesCallback(Closure::fromCallable([$composed, "__invoke"]));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nonGenericChildBindsTheTemplatesOfItsGenericParentOnItsCallables' => [
                'code' => '<?php
                    final class User {}

                    /** @template T */
                    abstract class Base {
                        /**
                         * @param T $value
                         * @return T
                         */
                        public function __invoke(mixed $value): mixed {
                            return $value;
                        }

                        /** @param T $value */
                        public function set(mixed $value): void {}

                        /** @param T $value */
                        public function validate(mixed $value): bool {
                            return true;
                        }
                    }

                    /** @extends Base<User> */
                    final class Child extends Base {}

                    /** @param callable(User): void $callback */
                    function takesCallback(callable $callback): void {}

                    /** @param list<User> $users */
                    function f(Child $child, array $users): void {
                        takesCallback($child);
                        takesCallback($child(...));
                        takesCallback(Closure::fromCallable($child));
                        takesCallback([$child, "set"]);

                        $filtered = array_filter($users, [$child, "validate"]);
                        /** @psalm-check-type-exact $filtered = array<int<0, max>, User> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nonGenericChildBindsTheTemplatesOfTheIntersectionMemberThatHasTheMethod' => [
                'code' => '<?php
                    interface Marker {}

                    /** @template T */
                    interface Sink {
                        /** @param T $value */
                        public function set(mixed $value): void;
                    }

                    /** @extends Sink<string> */
                    interface TextSink extends Sink {}

                    /** @param callable(string): void $callback */
                    function takesCallback(callable $callback): void {}

                    /** @param Marker&TextSink $m */
                    function f(Marker $m): void {
                        takesCallback([$m, "set"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intersectionOfSeveralMethodSuppliersAcceptsTheSignatureOfAnyMember' => [
                'code' => '<?php
                    /** @template T */
                    interface Tag {}

                    /** @template T */
                    interface Sink {
                        /** @param T $value */
                        public function set(mixed $value): void;
                    }

                    /** @extends Sink<string> */
                    interface TextSink extends Sink {}

                    interface IntSink {
                        public function set(int $value): void;
                    }

                    /** @param callable(int): void $callback */
                    function takesCallback(callable $callback): void {}

                    /** @param Tag<bool>&TextSink&IntSink $m */
                    function f(Tag $m): void {
                        takesCallback([$m, "set"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'extendingAGenericClassWithoutExtendsBindsItsTemplatesToMixedOnItsCallables' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function set(mixed $value): void {}
                    }

                    final class Raw extends Base {}

                    /** @param callable(int): void $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Raw $raw): void {
                        takesCallback([$raw, "set"]);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.0',
            ],
            'genericChildBindsTheArgumentsItGivesItsParentOnItsBareCallables' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function set(mixed $value): void {}

                        /** @param T $value */
                        public function __invoke(mixed $value): void {}
                    }

                    /**
                     * @template U
                     * @extends Base<string>
                     */
                    final class Own extends Base {}

                    /** @param callable(string): void $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Own $own): void {
                        takesCallback([$own, "set"]);
                        takesCallback($own);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nonGenericChildBindsTheTemplatesOfItsParentWithSelfAndStaticOnItsInvokableCallables' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function __invoke(mixed $value): void {}
                    }

                    /** @extends Base<static> */
                    final class Fluent extends Base {}

                    /** @extends Base<value-of<self::MAP>> */
                    final class Mapped extends Base {
                        public const MAP = ["a" => 1, "b" => 2];
                    }

                    /** @param callable(Fluent): void $callback */
                    function takesFluent(callable $callback): void {}

                    /** @param callable(1|2): void $callback */
                    function takesValue(callable $callback): void {}

                    function f(Fluent $fluent, Mapped $mapped): void {
                        takesFluent($fluent);
                        takesFluent($fluent(...));
                        takesValue($mapped);
                        takesValue($mapped(...));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateTypedReceiverBindsTheTemplatesOfItsBoundOnItsCallables' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function set(mixed $value): void {}
                    }

                    /** @extends Base<string> */
                    final class Child extends Base {}

                    /** @param callable(string): void $callback */
                    function takesCallback(callable $callback): void {}

                    /**
                     * @template X of Child
                     * @param X $x
                     */
                    function f(Child $x): void {
                        takesCallback([$x, "set"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'invokableObjectKeepsItsConditionalReturnTypeUnresolvedOnItsCallables' => [
                'code' => '<?php
                    final class Flag {
                        /** @return ($flag is true ? int : string) */
                        public function __invoke(bool $flag): int|string {
                            return $flag ? 1 : "s";
                        }
                    }

                    $flag = new Flag();
                    $r = array_map($flag(...), [true]);
                    $s = array_map(Closure::fromCallable($flag), [true]);

                    /** @return list<int> */
                    function f(Flag $flag): array {
                        return array_map($flag(...), [true]);
                    }',
                'assertions' => [
                    '$r===' => 'list{int}',
                    '$s===' => 'list{int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nonGenericChildBindsTheTemplatesOfItsGenericParentThroughTwoExtends' => [
                'code' => '<?php
                    /** @template T */
                    abstract class A {
                        /** @param T $value */
                        public function set(mixed $value): void {}
                    }

                    /**
                     * @template U
                     * @extends A<U>
                     */
                    abstract class B extends A {}

                    /** @extends B<string> */
                    final class C extends B {}

                    /** @param callable(string): void $callback */
                    function takesCallback(callable $callback): void {}

                    function f(C $c): void {
                        takesCallback([$c, "set"]);
                        takesCallback($c->set(...));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'composedParentArgumentNamingAnImportedAliasBindsInheritedInvokable' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function __invoke(mixed $value): void {}
                    }

                    /** @psalm-type Name=string */
                    final class Names {}

                    /**
                     * @psalm-import-type Name from Names
                     * @template TKey of array-key
                     * @extends Base<array<TKey, Name>>
                     */
                    final class Composed extends Base {}

                    /** @param callable(array<int, string>): void $callback */
                    function takesCallback(callable $callback): void {}

                    /** @param Composed<int> $composed */
                    function f(Composed $composed): void {
                        takesCallback($composed);
                        takesCallback($composed(...));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inheritedPropertyGivenATemplatePassedThroughClassesInBetween' => [
                'code' => '<?php
                    class Model {}
                    final class Post extends Model {}

                    /**
                     * @template TRelated of Model
                     * @template TResult
                     */
                    abstract class Relation {
                        /** @param TRelated $related */
                        public function __construct(public Model $related) {}
                    }

                    /**
                     * @template TRelated of Model
                     * @template TResult
                     * @extends Relation<TRelated, TResult>
                     */
                    abstract class HasOneOrMany extends Relation {}

                    /**
                     * @template TRelated of Model
                     * @extends HasOneOrMany<TRelated, list<TRelated>>
                     */
                    abstract class HasMany extends HasOneOrMany {}

                    /**
                     * @template TModel of Model
                     * @extends HasMany<TModel>
                     */
                    final class MorphMany extends HasMany {}

                    /**
                     * @param HasMany<Post> $has_many
                     * @param MorphMany<Post> $morph_many
                     */
                    function f(HasMany $has_many, MorphMany $morph_many): void {
                        $a = $has_many->related;
                        /** @psalm-check-type-exact $a = Post */;

                        $b = $morph_many->related;
                        /** @psalm-check-type-exact $b = Post */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'composedParentArgumentBindsInheritedMembersThroughTwoExtends' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}

                        /** @param T $value */
                        public function __invoke(mixed $value): void {}

                        /** @return T */
                        public function get(): mixed {
                            throw new RuntimeException();
                        }

                        /** @return T */
                        public static function make(): mixed {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template TItem of object
                     * @extends Base<list<Box<TItem>>>
                     */
                    abstract class Middle extends Base {}

                    /**
                     * @template TModel of object
                     * @extends Middle<TModel>
                     */
                    final class Leaf extends Middle {}

                    /** @param callable(list<Box<stdClass>>): void $callback */
                    function takesCallback(callable $callback): void {}

                    /** @param Leaf<stdClass> $leaf */
                    function f(Leaf $leaf): void {
                        takesCallback($leaf);
                    }

                    /** @return Leaf<stdClass> */
                    function make(): Leaf {
                        throw new RuntimeException();
                    }

                    $leaf = make();
                    $value = $leaf->value;
                    $get = $leaf->get();
                    $static = $leaf::make();',
                'assertions' => [
                    '$value===' => 'list<Box<stdClass>>',
                    '$get===' => 'list<Box<stdClass>>',
                    '$static===' => 'list<Box<stdClass>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'useGenericParentMethod' => [
                'code' => '<?php
                    /**
                     * @template-extends ArrayObject<string, string>
                     */
                    class Foo extends ArrayObject
                    {
                        public function bar() : void {
                            $c = $this->getArrayCopy();
                            foreach ($c as $d) {
                                echo $d;
                            }
                        }
                    }',
                // bar() echoes, which the read-props|write-this-props contract of ArrayObject doesn't allow
                'assertions' => [],
                'ignored_issues' => ['ImmutableDependency'],
            ],
            'parentMethodThroughAGenericClassInBetweenTakesTheTemplatesOfTheChild' => [
                'code' => '<?php
                    class Model {}

                    /** @template TModel of Model */
                    final class Builder {}

                    /**
                     * @template TRel of Model
                     * @template TDecl of Model
                     */
                    abstract class Relation {
                        /**
                         * @param Builder<TRel> $query
                         * @param Builder<TDecl> $parent
                         */
                        public function __construct(Builder $query, Builder $parent) {
                            $this->set($query, $parent);
                        }

                        /**
                         * @param Builder<TRel> $query
                         * @param Builder<TDecl> $parent
                         * @return Builder<TDecl>
                         */
                        public function set(Builder $query, Builder $parent): Builder {
                            echo $query::class;
                            return $parent;
                        }
                    }
                    /**
                     * @template TRel of Model
                     * @template TDecl of Model
                     * @extends Relation<TRel, TDecl>
                     */
                    class HasMany extends Relation {}

                    /**
                     * @template TRel of Model
                     * @template TDecl of Model
                     * @extends HasMany<TRel, TDecl>
                     */
                    final class SameNames extends HasMany {
                        /**
                         * @param Builder<TRel> $query
                         * @param Builder<TDecl> $parent
                         */
                        public function __construct(Builder $query, Builder $parent) {
                            parent::__construct($query, $parent);
                        }

                        #[Override]
                        public function set(Builder $query, Builder $parent): Builder {
                            return parent::set($query, $parent);
                        }
                    }

                    /**
                     * @template TDecl of Model
                     * @template TRel of Model
                     * @extends Relation<TRel, TDecl>
                     */
                    class Swapped extends Relation {}

                    /**
                     * @template TFirst of Model
                     * @template TSecond of Model
                     * @extends Swapped<TFirst, TSecond>
                     */
                    final class OtherNames extends Swapped {
                        /**
                         * @param Builder<TSecond> $query
                         * @param Builder<TFirst> $parent
                         * @return Builder<TFirst>
                         */
                        #[Override]
                        public function set(Builder $query, Builder $parent): Builder {
                            return parent::set($query, $parent);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'parentMethodThroughAGenericClassInBetweenTakesTheGenericIntersectionOfTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    final class Builder {}

                    /** @template T of object */
                    abstract class Base {
                        /** @param Builder<T> $builder */
                        final public function set(Builder $builder): void { echo $builder::class; }
                    }

                    /**
                     * @template U of object
                     * @extends Base<U&Box<U>>
                     */
                    class Middle extends Base {}

                    /**
                     * @template V of object
                     * @extends Middle<V>
                     */
                    final class Child extends Middle {
                        /** @param Builder<V&Box<V>> $builder */
                        public function call(Builder $builder): void {
                            parent::set($builder);
                        }
                    }',
            ],
            'parentMethodAndThisMethodAgreeOnTheGenericIntersectionOfTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    final class Builder {}

                    /** @template T of object */
                    abstract class Base {
                        /** @var Builder<T>|null */
                        public ?Builder $builder = null;

                        /** @param Builder<T> $builder */
                        final public function set(Builder $builder): void { echo $builder::class; }

                        /** @return Builder<T> */
                        final public function get(): Builder { /** @var Builder<T> */ return new Builder(); }
                    }

                    /**
                     * @template U of object
                     * @template W
                     * @extends Base<U&Box<U>&Countable>
                     */
                    abstract class Middle extends Base {}

                    /**
                     * @template V of object
                     * @extends Middle<V, int>
                     */
                    abstract class Child extends Middle {
                        public function call(): void {
                            $this->set(parent::get());
                            parent::set($this->get());
                            $this->builder = parent::get();
                        }

                        /** @param Builder<V&Box<V>&Countable> $builder */
                        public function exact(Builder $builder): void {
                            $this->set($builder);
                            parent::set($builder);
                        }
                    }',
            ],
            'genericIntersectionOfATemplateIsKeptThroughAGenericClassInBetween' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    final class Model {}

                    /** @template T */
                    final class Builder {}

                    /** @template T of object */
                    abstract class Base {
                        /** @var Builder<T>|null */
                        public ?Builder $builder = null;

                        /** @param Builder<T> $builder */
                        final public function set(Builder $builder): void { echo $builder::class; }

                        /** @return Builder<T> */
                        final public function get(): Builder { /** @var Builder<T> */ return new Builder(); }
                    }

                    /**
                     * @template U of object
                     * @template W
                     * @extends Base<U&Box<U>&Countable>
                     */
                    abstract class Middle extends Base {}

                    /**
                     * @template V of object
                     * @extends Middle<V, int>
                     */
                    abstract class Child extends Middle {
                    }

                    /** @extends Child<Model> */
                    abstract class Leaf extends Child {}

                    /** @param Child<Model> $child */
                    function f(Child $child, Leaf $leaf): void {
                        $fromChild = $child->get();
                        $fromLeaf = $leaf->get();
                        /** @psalm-check-type-exact $fromChild = Builder<Model&Box<Model>&Countable> */;
                        /** @psalm-check-type-exact $fromLeaf = Builder<Model&Box<Model>&Countable> */;
                    }',
            ],
            'genericIntersectionOfATemplateNamesEveryTypeOfAUnion' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    class A {}
                    class B {}

                    /** @template T of object */
                    abstract class Base {
                        /** @return T */
                        abstract public function get(): object;
                    }

                    /**
                     * @template U of object
                     * @extends Base<U&Box<U>>
                     */
                    abstract class Middle extends Base {}

                    /** @extends Middle<A|B> */
                    abstract class Child extends Middle {}

                    function f(Child $child): void {
                        $object = $child->get();
                        /** @psalm-check-type-exact $object = (A&Box<A|B>)|(B&Box<A|B>) */;
                    }',
            ],
            'parentMethodOfATraitTakesTheGenericIntersectionOfTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    final class Builder {}

                    /** @template T of object */
                    trait Holder {
                        /** @return Builder<T> */
                        final public function get(): Builder { /** @var Builder<T> */ return new Builder(); }

                        /** @param Builder<T> $builder */
                        final public function set(Builder $builder): void { echo $builder::class; }
                    }

                    /** @template U of object */
                    abstract class Middle {
                        /** @use Holder<U&Box<U>> */
                        use Holder;
                    }

                    /**
                     * @template V of object
                     * @extends Middle<V>
                     */
                    final class Child extends Middle {
                        public function call(): void {
                            $this->set(parent::get());
                            parent::set($this->get());
                            static::set(parent::get());
                            parent::set(self::get());
                        }
                    }',
            ],
            'parentMethodOfATraitTakesTheIntersectionOfTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    final class Builder {}

                    /** @template T of object */
                    trait Holder {
                        /** @return Builder<T> */
                        final public function get(): Builder { /** @var Builder<T> */ return new Builder(); }

                        /** @param Builder<T> $builder */
                        final public function set(Builder $builder): void { echo $builder::class; }
                    }

                    /** @template U of object */
                    abstract class Middle {
                        /** @use Holder<U&Countable> */
                        use Holder;
                    }

                    /**
                     * @template V of object
                     * @extends Middle<V>
                     */
                    final class Child extends Middle {
                        public function call(): void {
                            $this->set(parent::get());
                            parent::set($this->get());
                            static::set(parent::get());
                            parent::set(self::get());
                        }
                    }',
            ],
            'parentMethodOfATraitOfATraitTakesTheGenericIntersectionOfTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    final class Builder {}

                    /** @template T of object */
                    trait Holder {
                        /** @return Builder<T> */
                        final public function get(): Builder { /** @var Builder<T> */ return new Builder(); }

                        /** @param Builder<T> $builder */
                        final public function set(Builder $builder): void { echo $builder::class; }
                    }

                    /** @template W of object */
                    trait Nested {
                        /** @use Holder<W&Box<W>> */
                        use Holder;
                    }

                    /** @template U of object */
                    abstract class Middle {
                        /** @use Nested<U> */
                        use Nested;
                    }

                    /**
                     * @template V of object
                     * @extends Middle<V>
                     */
                    final class Child extends Middle {
                        public function call(): void {
                            $this->set(parent::get());
                            parent::set($this->get());
                            static::set(parent::get());
                            parent::set(self::get());
                        }
                    }',
            ],
            'staticMethodKeepsTheGenericIntersectionOfTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    final class Builder {}

                    /** @template T of object */
                    abstract class Base {
                        /** @return Builder<T> */
                        final public static function get(): Builder { /** @var Builder<T> */ return new Builder(); }

                        /** @param Builder<T> $builder */
                        final public function set(Builder $builder): void { echo $builder::class; }
                    }

                    /**
                     * @template U of object
                     * @extends Base<U&Box<U>>
                     */
                    abstract class Middle extends Base {}

                    /**
                     * @template V of object
                     * @extends Middle<V>
                     */
                    final class Child extends Middle {
                        public function call(): void {
                            $this->set(static::get());
                            $this->set(self::get());
                            parent::set(static::get());
                            parent::set(parent::get());
                        }
                    }',
            ],
            'templateExtendsOnceWithSpecificStaticCall' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class Container {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        private function __construct($t) {
                            $this->t = $t;
                        }

                        /**
                         * @template U
                         * @param U $t
                         * @return static<U>
                         */
                        public static function getContainer($t) {
                            return new static($t);
                        }

                        /**
                         * @return T
                         */
                        public function getValue()
                        {
                            return $this->t;
                        }
                    }

                    /**
                     * @template T1
                     * @template-extends Container<T1>
                     */
                    class AContainer extends Container {}

                    class A {
                        function foo() : void {}
                    }

                    $b = AContainer::getContainer(new A());',
                'assertions' => [
                    '$b' => 'AContainer<A>',
                ],
            ],
            'templateExtendsDifferentNameWithStaticCall' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class Container {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        private function __construct($t) {
                            $this->t = $t;
                        }

                        /**
                         * @template U
                         * @param U $t
                         * @return static<U>
                         */
                        public static function getContainer($t) {
                            return new static($t);
                        }

                        /**
                         * @return T
                         */
                        public function getValue()
                        {
                            return $this->t;
                        }
                    }

                    /**
                     * @template T1
                     * @template-extends Container<T1>
                     */
                    class ObjectContainer extends Container {}

                    /**
                     * @template T2
                     * @template-extends ObjectContainer<T2>
                     */
                    class AContainer extends ObjectContainer {}

                    class A {
                        function foo() : void {}
                    }

                    $b = AContainer::getContainer(new A());',
                'assertions' => [
                    '$b' => 'AContainer<A>',
                ],
            ],
            'newStaticWithStaticOnlyAsAShapeKeyOfTheReturnType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     */
                    class Container {
                        /** @param T $t */
                        public function __construct($t) {}

                        /**
                         * @param mixed $t
                         * @return array{static: int}
                         */
                        public static function count($t): array {
                            new static($t);
                            return ["static" => 1];
                        }
                    }',
            ],
            'templateExtendsSameNameWithStaticCall' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class Container {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        private function __construct($t) {
                            $this->t = $t;
                        }

                        /**
                         * @template U
                         * @param U $t
                         * @return static<U>
                         */
                        public static function getContainer($t) {
                            return new static($t);
                        }

                        /**
                         * @return T
                         */
                        public function getValue()
                        {
                            return $this->t;
                        }
                    }

                    /**
                     * @template T
                     * @template-extends Container<T>
                     */
                    class ObjectContainer extends Container {}

                    /**
                     * @template T
                     * @template-extends ObjectContainer<T>
                     */
                    class AContainer extends ObjectContainer {}

                    class A {
                        function foo() : void {}
                    }

                    $b = AContainer::getContainer(new A());',
                'assertions' => [
                    '$b' => 'AContainer<A>',
                ],
            ],
            'returnParentExtendedTemplateProperty' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Container {
                        /**
                         * @var T
                         */
                        public $t;

                        /**
                         * @param T $t
                         */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template-extends Container<int>
                     */
                    class IntContainer extends Container {
                        public function __construct(int $i) {
                            parent::__construct($i);
                        }

                        public function getValue() : int {
                            return $this->t;
                        }
                    }',
            ],
            'childSetInConstructor' => [
                'code' => '<?php
                    /**
                     * @template T0
                     */
                    class Container {
                        /**
                         * @var T0
                         */
                        public $t;

                        /**
                         * @param T0 $t
                         */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template T1 as object
                     * @template-extends Container<T1>
                     */
                    class ObjectContainer extends Container {}',
            ],
            'grandChildSetInConstructor' => [
                'code' => '<?php
                    /**
                     * @template T0
                     */
                    class Container {
                        /**
                         * @var T0
                         */
                        public $t;

                        /**
                         * @param T0 $t
                         */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template T1 as object
                     * @template-extends Container<T1>
                     */
                    class ObjectContainer extends Container {}

                    /**
                     * @template T2 as A
                     * @template-extends ObjectContainer<T2>
                     */
                    class AContainer extends ObjectContainer {}

                    class A {}',
            ],
            'extendArrayObjectWithTemplateParams' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @template-extends \ArrayObject<TKey,TValue>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class C extends \ArrayObject {
                        /**
                         * @param array<TKey,TValue> $kv
                         */
                        public function __construct(array $kv) {
                            parent::__construct($kv);
                        }
                    }

                    $c = new C(["a" => 1]);
                    $i = $c->getIterator();',
                'assertions' => [
                    '$c' => 'C<string, int>',
                    '$i' => 'ArrayIterator<string, int>',
                ],
            ],
            'extendsParamCountDifference' => [
                'code' => '<?php
                    /**
                     * @template E
                     * @implements \Iterator<int,E>
                     */
                    abstract class Collection implements \Iterator {}

                    /**
                     * @param Collection<string> $collection
                     * @return \Iterator<int,string>
                     */
                    function foo(Collection $collection) {
                        return $collection;
                    }',
            ],
            'dontInheritParamTemplatedTypeSameName' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface I {
                      /**
                       * @param T $t
                       */
                      public function add($t) : void;
                    }

                    /**
                     * @template T
                     *
                     * @psalm-suppress MissingTemplateParam
                     */
                    class C implements I {
                      /** @var array<T> */
                      private $t;

                      /**
                       * @param array<T> $t
                       */
                      public function __construct(array $t) {
                        $this->t = $t;
                      }

                      /**
                       * @inheritdoc
                       */
                      public function add($t) : void {
                        $this->t[] = $t;
                      }
                    }

                    /** @param C<string> $c */
                    function foo(C $c) : void {
                        $c->add(new stdClass);
                    }',
            ],
            'dontInheritParamTemplatedTypeDifferentTemplateNames' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    interface I {
                      /**
                       * @param T1 $t
                       */
                      public function add($t) : void;
                    }

                    /**
                     * @template T2
                     *
                     * @psalm-suppress MissingTemplateParam
                     */
                    class C implements I {
                      /** @var array<T2> */
                      private $t;

                      /**
                       * @param array<T2> $t
                       */
                      public function __construct(array $t) {
                        $this->t = $t;
                      }

                      /**
                       * @inheritdoc
                       */
                      public function add($t) : void {
                        $this->t[] = $t;
                      }
                    }

                    /** @param C<string> $c */
                    function foo(C $c) : void {
                        $c->add(new stdClass);
                    }',
            ],
            'templateExtendsUnionType' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class A {
                        /** @var T */
                        public $t;

                        /** @param T $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template TT
                     * @template-extends A<int|string>
                     */
                    class B extends A {}',
            ],
            'badTemplateImplementsUnionType' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface I {
                        /** @param T $t */
                        public function __construct($t);
                    }

                    /**
                     * @template TT
                     * @template-implements I<int|string>
                     */
                    class B implements I {
                        /** @var int|string */
                        public $t;

                        /** @param int|string $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }',
            ],
            'extendWithEnoughArgs' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template T
                     * @template-extends IteratorAggregate<TKey, T>
                     */
                    interface Collection extends IteratorAggregate
                    {
                    }

                    /**
                     * @template T
                     * @template TKey of array-key
                     * @template-implements Collection<TKey, T>
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class ArrayCollection implements Collection
                    {
                        /**
                         * @psalm-var array<TKey, T>
                         */
                        private $elements;

                        /**
                         * @psalm-param array<TKey, T> $elements
                         */
                        public function __construct(array $elements = [])
                        {
                            $this->elements = $elements;
                        }

                        public function getIterator()
                        {
                            return new ArrayIterator($this->elements);
                        }

                        /**
                         * @psalm-suppress MissingTemplateParam
                         *
                         * @psalm-param array<T> $elements
                         * @psalm-return ArrayCollection<T>
                         */
                        protected function createFrom(array $elements)
                        {
                            return new static($elements);
                        }
                    }',
            ],
            'extendWithTooFewArgs' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template T
                     * @template-extends IteratorAggregate<TKey, T>
                     */
                    interface Collection extends IteratorAggregate
                    {
                    }

                    /**
                     * @psalm-suppress MissingTemplateParam
                     * @template T
                     * @template TKey of array-key
                     * @template-implements Collection<TKey>
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class ArrayCollection implements Collection
                    {
                        /**
                         * @psalm-var array<TKey, T>
                         */
                        private $elements;

                        /**
                         * @psalm-param array<TKey, T> $elements
                         */
                        public function __construct(array $elements = [])
                        {
                            $this->elements = $elements;
                        }

                        public function getIterator()
                        {
                            return new ArrayIterator($this->elements);
                        }

                        /**
                         * @psalm-suppress MissingTemplateParam
                         *
                         * @psalm-param array<T> $elements
                         * @psalm-return ArrayCollection<T>
                         */
                        protected function createFrom(array $elements)
                        {
                            return new static($elements);
                        }
                    }',
            ],
            'abstractGetIterator' => [
                'code' => '<?php
                    /**
                     * @template E
                     * @template-extends \IteratorAggregate<int, E>
                     */
                    interface Collection extends \IteratorAggregate
                    {
                        /**
                         * @return \Iterator<int,E>
                         */
                        public function getIterator(): \Iterator;
                    }

                    /**
                     * @template-implements Collection<string>
                     */
                    abstract class Set implements Collection {
                        public function forEach(callable $action): void {
                            $i = $this->getIterator();
                            foreach ($this as $bar) {
                                $action($bar);
                            }
                        }
                    }',
            ],
            'concreteGetIterator' => [
                'code' => '<?php
                    /**
                     * @template E
                     * @template-extends \IteratorAggregate<int, E>
                     */
                    interface Collection extends \IteratorAggregate
                    {
                        /**
                         * @return \Iterator<int,E>
                         */
                        public function getIterator();
                    }

                    /**
                     * @template-implements Collection<string>
                     */
                    class Set implements Collection {
                        public function forEach(callable $action): void {
                            $i = $this->getIterator();
                            foreach ($this as $bar) {
                                $action($bar);
                            }
                        }

                        public function getIterator() {
                            return new ArrayIterator(["hello"]);
                        }
                    }',
            ],
            'paramInsideTemplatedFunctionShouldKnowRestriction' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface Hasher {
                        /**
                         * @param T $value
                         */
                        function hash($value): int;
                    }

                    /**
                     * @implements Hasher<int>
                     */
                    class IntHasher implements Hasher {
                        function hash($value): int {
                            return $value % 10;
                        }
                    }

                    /**
                     * @implements Hasher<string>
                     */
                    class StringHasher implements Hasher {
                        function hash($value): int {
                            return strlen($value);
                        }
                    }',
            ],
            'implementsAndExtendsWithTemplateReturningValid' => [
                'code' => '<?php
                    /**
                     * @template TReal
                     */
                    interface Collection
                    {
                        /**
                         * @return array<TReal>
                         */
                        function toArray();
                    }

                    /**
                     * @template TDummy
                     * @implements Collection<string>
                     */
                    class IntCollection implements Collection
                    {
                        /** @param TDummy $t */
                        public function __construct($t) {

                        }

                        public function toArray() {
                            return ["foo"];
                        }
                    }',
            ],
            'templateNotExtendedButSignatureInherited' => [
                'code' => '<?php
                    class Base {
                        /**
                         * @template T
                         * @param T $x
                         * @return T
                         */
                        function example($x) {
                            return $x;
                        }
                    }

                    class Child extends Base {
                        function example($x) {
                            return $x;
                        }
                    }

                    ord((new Child())->example("str"));',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedFunction'],
            ],
            'keyOfClassTemplateExtended' => [
                'code' => '<?php
                    /**
                     * @template TData as array
                     * @psalm-no-seal-properties
                     */
                    abstract class DataBag {
                        /**
                         * @var TData
                         */
                        protected $data;

                        /**
                         * @param TData $data
                         */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }

                        /**
                         * @template K as key-of<TData>
                         *
                         * @param K $property
                         *
                         * @return TData[K]
                         */
                        public function __get(string $property) {
                            return $this->data[$property];
                        }

                        /**
                         * @template K as key-of<TData>
                         *
                         * @param K $property
                         * @param TData[K] $value
                         */
                        public function __set(string $property, $value) {
                            $this->data[$property] = $value;
                        }
                    }

                    /** @extends DataBag<array{a: int, b: string}> */
                    class FooBag extends DataBag {}

                    $foo = new FooBag(["a" => 5, "b" => "hello"]);

                    $foo->a = 9;
                    $foo->b = "hello";

                    $a = $foo->a;
                    $b = $foo->b;',
                'assertions' => [
                    '$a' => 'int',
                    '$b' => 'string',
                ],
            ],
            'templateExtendsWithNewlineAfter' => [
                'code' => '<?php
                    namespace Ns;

                    /**
                     * @template DATA as array<string, scalar|array|object|null>
                     */
                    abstract class Foo {}

                    /**
                     * @template-extends Foo<array{id:int}>
                     *
                     * @internal
                     */
                    class Bar extends Foo {}',
            ],
            'implementsArrayReturnTypeWithTemplate' => [
                'code' => '<?php
                    /** @template T as mixed */
                    interface I {
                        /**
                         * @param  T $v
                         * @return array<string,T>
                         */
                        public function indexById($v): array;
                    }

                    /** @template-implements I<string> */
                    class C implements I {
                        public function indexById($v): array {
                          return [$v => $v];
                        }
                    }',
            ],
            'keyOfArrayInheritance' => [
                'code' => '<?php
                    /**
                     * @template DATA as array<string, int|string>
                     */
                    abstract class Foo {
                        /**
                         * @var DATA
                         */
                        protected $data;

                        /**
                         * @param DATA $data
                         */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }

                        /**
                         * @return key-of<DATA>
                         */
                        abstract public function getIdProperty() : string;
                    }

                    /**
                     * @template-extends Foo<array{id:int, name:string}>
                     */
                    class FooChild extends Foo {
                        public function getIdProperty() : string {
                            return "id";
                        }
                    }',
            ],
            'classStringPassedToAParentInterfaceUsesTheImplementingClassBinding' => [
                'code' => '<?php
                    /** @template T */
                    interface Reader {
                        /** @return T */
                        public function read();
                    }

                    /**
                     * @template K of object
                     * @extends Reader<class-string<K>>
                     */
                    interface ClassReader extends Reader {}

                    /** @implements ClassReader<Exception> */
                    abstract class ExceptionReader implements ClassReader {}

                    /** @psalm-type Failure = Error */
                    final class Aliases {}

                    /**
                     * @psalm-import-type Failure from Aliases
                     * @implements ClassReader<Exception|Failure>
                     */
                    abstract class ThrowableReader implements ClassReader {}

                    /**
                     * @template U of object
                     * @implements ClassReader<U>
                     */
                    abstract class GenericReader implements ClassReader {}

                    /** @extends GenericReader<RuntimeException> */
                    abstract class RuntimeExceptionReader extends GenericReader {}

                    /**
                     * @template U
                     * @implements ClassReader<Exception|(U is int ? Error : stdClass)>
                     */
                    abstract class ConditionalReader implements ClassReader {}

                    /** @extends ConditionalReader<int> */
                    abstract class IntReader extends ConditionalReader {}

                    function mayBeError(IntReader $reader): bool {
                        return $reader->read() === Error::class;
                    }

                    function read(ExceptionReader $one, ThrowableReader $either, RuntimeExceptionReader $child): void {
                        $name = $one->read();
                        /** @psalm-check-type-exact $name = class-string<Exception> */;
                        $other = $either->read();
                        /** @psalm-check-type-exact $other = class-string<Error>|class-string<Exception> */;
                        $inherited = $child->read();
                        /** @psalm-check-type-exact $inherited = class-string<RuntimeException> */;
                    }',
            ],
            'interfaceParentExtends' => [
                'code' => '<?php
                    /** @template T */
                    interface Foo {
                        /** @return T */
                        public function getValue();
                    }

                    /** @extends Foo<int> */
                    interface FooChild extends Foo {}

                    class F implements FooChild {
                        public function getValue() {
                            return 10;
                        }
                    }

                    echo (new F())->getValue();',
            ],
            'classParentExtends' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Foo {
                        /** @return T */
                        abstract public function getValue();
                    }

                    /** @extends Foo<int> */
                    abstract class FooChild extends Foo {}

                    class F extends FooChild {
                        public function getValue() {
                            return 10;
                        }
                    }

                    echo (new F())->getValue();',
            ],
            'lessSpecificNonGenericReturnType' => [
                'code' => '<?php
                    /**
                     * @template-implements IteratorAggregate<int, int>
                     */
                    class Bar implements IteratorAggregate {
                        public function getIterator() : Traversable {
                            yield from range(0, 100);
                        }
                    }

                    $bat = new Bar();

                    foreach ($bat as $num) {}',
            ],
            'implicitIteratorTemplating' => [
                'code' => '<?php
                    /**
                     * @template-implements IteratorAggregate<int, int>
                     */
                    class SomeIterator implements IteratorAggregate
                    {
                        function getIterator()
                        {
                            yield 1;
                        }
                    }

                    /** @param \IteratorAggregate<mixed, int> $i */
                    function takesIteratorOfInts(\IteratorAggregate $i) : void {
                        foreach ($i as $j) {
                            echo $j;
                        }
                    }

                    takesIteratorOfInts(new SomeIterator());',
            ],
            'genericInterface' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     * @param class-string<T> $t
                     * @return T
                     */
                    function generic(string $t) {
                        return f($t)->get();
                    }

                    /** @template T as object */
                    interface I {
                        /** @return T */
                        public function get() {}
                    }

                    /**
                     * @template T as object
                     * @template-implements I<T>
                     */
                    class C implements I {
                        /**
                         * @var T
                         */
                        public $t;

                        /**
                         * @param T $t
                         */
                        public function __construct(object $t) {
                            $this->t = $t;
                        }

                        /**
                         * @return T
                         */
                        public function get() {
                            return $this->t;
                        }
                    }

                    /**
                     * @template T as object
                     * @param class-string<T> $t
                     * @return I<T>
                     * @psalm-suppress MixedMethodCall
                     */
                    function f(string $t) {
                        return new C(new $t);
                    }',
            ],
            'extendWithExplicitOverriddenTemplatedSignatureHopped' => [
                'code' => '<?php
                    class Obj {}

                    /**
                     * @template T1
                     */
                    class Container1 {
                        /** @var T1 */
                        private $t1;

                        /** @param T1 $t1 */
                        public function __construct($t1) {
                            $this->t1 = $t1;
                        }

                        /**
                         * @return T1
                         */
                        public function getValue()
                        {
                            return $this->t1;
                        }
                    }

                    /**
                     * @template T2
                     * @template-extends Container1<T2>
                     */
                    class Container2 extends Container1 {}

                    /**
                     * @template T3 as Obj
                     * @template-extends Container2<T3>
                     */
                    class Container3 extends Container2 {
                        /** @param T3 $t3 */
                        public function __construct($t3) {
                            Container1::__construct($t3);
                        }

                        /**
                         * @return T3
                         */
                        public function getValue()
                        {
                            return parent::getValue();
                        }
                    }',
            ],
            'extendsArrayObjectGetIterator' => [
                'code' => '<?php
                    class Obj {}

                    /**
                     * @template T1
                     * @template-extends ArrayObject<int, T1>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Collection extends ArrayObject {}

                    /**
                     * @template T2 as Obj
                     * @template-extends Collection<T2>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Collection2 extends Collection {
                        /**
                         * called to get the collection ready when we go to loop through it
                         *
                         * @return \ArrayIterator<int, T2>
                         * @psalm-mutation-free
                         */
                        public function getIterator() {
                            return parent::getIterator();
                        }
                    }',
            ],
            'templatedInterfaceGetIteratorIteration' => [
                'code' => '<?php
                    namespace NS;

                    /**
                     * @template TKey
                     * @template TValue
                     * @template-extends \IteratorAggregate<TKey, TValue>
                     */
                    interface ICollection extends \IteratorAggregate {
                        /** @return \Traversable<TKey,TValue> */
                        public function getIterator();
                    }

                    /**
                     * @template TKey as array-key
                     * @template TValue
                     * @implements ICollection<TKey, TValue>
                     */
                    class Collection implements ICollection {
                        /** @var array<TKey, TValue> */
                        private $data;
                        /**
                         * @param array<TKey, TValue> $data
                         */
                        public function __construct(array $data) {
                            $this->data = $data;
                        }
                        public function getIterator(): \Traversable {
                            return new \ArrayIterator($this->data);
                        }
                    }

                    $c = new Collection(["a" => 1]);

                    foreach ($c->getIterator() as $k => $v) { atan($v); strlen($k); }',
            ],
            'extendedPropertyType' => [
                'code' => '<?php
                    interface I {}

                    /** @template T of I */
                    abstract class C {
                        /** @var ?T */
                        protected $m;
                    }

                    class Impl implements I {}

                    /** @template-extends C<Impl> */
                    class Test extends C {
                        protected function foo() : void {
                            $this->m = new Impl();
                        }
                    }',
            ],
            'constructorCheckInChildClassArrayType' => [
                'code' => '<?php
                    interface I {}

                    /** @template T of I */
                    abstract class C
                    {
                        /** @var array<string, T> */
                        protected $items = [];

                        // added to trigger constructor initialisation checks
                        // in descendant classes
                        public int $i;

                        /** @param array<string, T> $items */
                        public function __construct($items = []) {
                            $this->i = 5;

                            foreach ($items as $k => $v) {
                                $this->items[$k] = $v;
                            }
                        }
                    }

                    class Impl implements I {}

                    /**
                     * @template-extends C<Impl>
                     */
                    class Test extends C {}',
            ],
            'eitherType' => [
                'code' => '<?php
                    /**
                     * @template L
                     * @template R
                     */
                    interface Either{}

                    /**
                     * @template L
                     * @template-implements Either<L, mixed>
                     */
                    final class Left implements Either {
                        /**
                         * @param L $value
                         */
                        public function __construct($value) {}
                    }

                    /**
                     * @template R
                     * @template-implements Either<mixed,R>
                     */
                    final class Right implements Either {
                        /**
                         * @param R $value
                         */
                        public function __construct($value) {}
                    }

                    class A {}
                    class B {}

                    /**
                     * @return Either<A,B>
                     */
                    function result() {
                        if (rand(0, 1)) {
                            return new Left(new A());
                        }

                        return new Right(new B());
                    }',
            ],
            'refineGenericWithInstanceof' => [
                'code' => '<?php
                    /** @template T */
                    interface Maybe {}

                    /**
                     * @template T
                     * @implements Maybe<T>
                     */
                    class Some implements Maybe {
                        /** @var T */
                        private $value;

                        /** @psalm-param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }

                        /** @psalm-return T */
                        public function extract() { return $this->value; }
                    }

                    /**
                     * @psalm-return Maybe<int>
                     */
                    function repository(): Maybe {
                        return new Some(5);
                    }

                    $maybe = repository();

                    if ($maybe instanceof Some) {
                        $anInt = $maybe->extract();
                    }',
            ],
            'extendIterable' => [
                'code' => '<?php
                    class MyTestCase {
                        /** @return iterable<int,array<int,int>> */
                        public function provide() {
                            yield [1];
                        }
                    }',
            ],
            'extendsWithMoreTemplateParams' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Container {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }

                        /** @return static<T> */
                        public function getAnother() {
                            return clone $this;
                        }
                    }

                    /**
                     * @template TT
                     *
                     * @extends Container<TT>
                     */
                    class MyContainer extends Container {}

                    $a = (new MyContainer("hello"))->getAnother();',
            ],
            'staticClassCreationIndirect' => [
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class Collection
                    {
                        private $arr;

                        /**
                         * @param array<TKey, TValue> $arr
                         */
                        public function __construct(array $arr) {
                            $this->arr = $arr;
                        }

                        /**
                         * @template T1 as array-key
                         * @template T2
                         * @param array<T1, T2> $arr
                         * @return static<T1, T2>
                         */
                        public static function getInstance(array $arr) {
                            return new static($arr);
                        }

                        /**
                         * @param array<TKey, TValue> $arr
                         * @return static<TKey, TValue>
                         */
                        public function map(array $arr) {
                            return static::getInstance($arr);
                        }
                    }',
            ],
            'allowExtendingWithTemplatedClass' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    class Foo {
                        /** @var T1 */
                        public $t;

                        /** @param T1 $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template T2
                     */
                    class Bar {
                        /** @var T2 */
                        public $t;

                        /** @param T2 $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template T3
                     * @extends Bar<Foo<T3>>
                     */
                    class BarOfFoo extends Bar {
                        /** @param T3 $t */
                        public function __construct($t) {
                            parent::__construct(new Foo($t));
                        }
                    }

                    /**
                     * @template T4
                     * @param T4 $t
                     * @return Bar<Foo<T4>>
                     */
                    function baz($t) {
                        return new BarOfFoo($t);
                    }',
            ],
            'inheritTemplateParamViaConstructorSameName' => [
                'code' => '<?php
                    class Dog {}

                    /**
                     * @template T
                     */
                    class Collection {
                        /** @var array<T> */
                        protected $arr = [];

                        /**
                          * @param array<T> $arr
                          */
                        public function __construct(array $arr) {
                            $this->arr = $arr;
                        }
                    }

                    /**
                     * @template T
                     * @template V
                     * @extends Collection<V>
                     */
                    class CollectionChild extends Collection {
                    }

                    $dogs = new CollectionChild([new Dog(), new Dog()]);',
                'assertions' => [
                    '$dogs' => 'CollectionChild<mixed, Dog>',
                ],
            ],
            'inheritTemplateParamViaConstructorDifferentName' => [
                'code' => '<?php
                    class Dog {}

                    /**
                     * @template T
                     */
                    class Collection {
                        /** @var array<T> */
                        protected $arr = [];

                        /**
                          * @param array<T> $arr
                          */
                        public function __construct(array $arr) {
                            $this->arr = $arr;
                        }
                    }

                    /**
                     * @template U
                     * @template V
                     * @extends Collection<V>
                     */
                    class CollectionChild extends Collection {
                    }

                    $dogs = new CollectionChild([new Dog(), new Dog()]);',
                'assertions' => [
                    '$dogs' => 'CollectionChild<mixed, Dog>',
                ],
            ],
            'extendsClassWithClassStringProperty' => [
                'code' => '<?php
                    class Some {}

                    /** @template T of object */
                    abstract class Y {
                        /** @var class-string<T> */
                        protected $c;
                    }

                    /**
                     * @template T of Some
                     * @extends Y<Some>
                     */
                    class Z extends Y {
                        /** @param class-string<T> $c */
                        public function __construct(string $c) {
                            $this->c = $c;
                        }
                    }',
            ],
            'implementsParameterisedIterator' => [
                'code' => '<?php
                    /**
                     * @implements \IteratorAggregate<int,\stdClass>
                     */
                    class SelectEntries implements \IteratorAggregate
                    {
                        public function getIterator(): SelectIterator {
                            return new SelectIterator();
                        }
                    }

                    /**
                     * @implements \Iterator<int,\stdClass>
                     * @psalm-suppress UnimplementedInterfaceMethod
                     */
                    class SelectIterator implements \Iterator
                    {
                    }',
            ],
            'extendWithExtraParam' => [
                'code' => '<?php
                    /**
                     * @template Tk of array-key
                     * @template Tv
                     */
                    interface ICollection {
                        /**
                         * @psalm-return ICollection<Tk, Tv>
                         */
                        public function slice(int $start, int $length): ICollection;
                    }

                    /**
                     * @template T
                     *
                     * @extends ICollection<int, T>
                     */
                    interface IVector extends ICollection {
                        /**
                         * @psalm-return IVector<T>
                         */
                        public function slice(int $start, int $length): ICollection;
                    }',
            ],
            'concreteDefinesNoSignatureTypes' => [
                'code' => '<?php
                    interface IView {}

                    class ConcreteView implements IView {}

                    /**
                     * @template-covariant TView as IView
                     */
                    interface IViewCreator {
                        /** @return TView */
                        public function view();
                    }

                    /**
                     * @template-covariant TView as IView
                     * @implements IViewCreator<TView>
                     */
                    abstract class AbstractViewCreator implements IViewCreator {
                        public function view() {
                            return $this->doView();
                        }

                        /** @return TView */
                        abstract protected function doView();
                    }

                    /**
                     * @extends AbstractViewCreator<ConcreteView>
                     */
                    class ConcreteViewerCreator extends AbstractViewCreator {
                        protected function doView() {
                            return new ConcreteView;
                        }
                    }',
            ],
            'concreteDefinesSignatureTypes' => [
                'code' => '<?php
                    interface IView {}

                    class ConcreteView implements IView {}

                    /**
                     * @template-covariant TView as IView
                     */
                    interface IViewCreator {
                        /** @return TView */
                        public function view() : IView;
                    }

                    /**
                     * @template-covariant TView as IView
                     * @implements IViewCreator<TView>
                     */
                    abstract class AbstractViewCreator implements IViewCreator {
                        public function view() : IView {
                            return $this->doView();
                        }

                        /** @return TView */
                        abstract protected function doView();
                    }

                    /**
                     * @extends AbstractViewCreator<ConcreteView>
                     */
                    class ConcreteViewerCreator extends AbstractViewCreator {
                        protected function doView() {
                            return new ConcreteView;
                        }
                    }',
            ],
            'allowStaticMethodClassTemplates' => [
                'code' => '<?php
                    namespace A;

                    class DeliveryTimeAggregated {}

                    /**
                     * @template T of object
                     */
                    interface ReplayMessageInterface
                    {
                        /**
                         * @return class-string<T>
                         */
                        public static function messageName(): string;
                    }

                    /**
                     * @template-implements ReplayMessageInterface<DeliveryTimeAggregated>
                     */
                    class ReplayDeliveryTimeAggregated implements ReplayMessageInterface
                    {
                        /**
                         * @return class-string<DeliveryTimeAggregated>
                         */
                        public static function messageName(): string
                        {
                            return DeliveryTimeAggregated::class;
                        }
                    }',
            ],
            'allowExplicitMethodClassTemplateReturn' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     */
                    interface I
                    {
                        /**
                         * @return class-string<T>
                         */
                        public function m(): string;
                    }

                    /**
                     * @template T2 of object
                     * @template-implements I<T2>
                     */
                    class C implements I
                    {
                        /** @var T2 */
                        private object $o;

                        /** @param T2 $o */
                        public function __construct(object $o) {
                            $this->o = $o;
                        }

                        /**
                         * @return class-string<T2>
                         */
                        public function m(): string {
                            return get_class($this->o);
                        }
                    }',
            ],
            'templateInheritanceWithParentTemplateTypes' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    class A {
                        /**
                         * @template T2
                         * @param class-string<T2> $t
                         * @return ?T2
                         * @psalm-suppress MixedMethodCall
                         */
                        public function get($t) {
                            return new $t;
                        }
                    }

                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    class AChild extends A {
                        /**
                         * @template T3
                         * @param class-string<T3> $t
                         * @return ?T3
                         * @psalm-suppress MixedMethodCall
                         */
                        public function get($t) {
                            return new $t;
                        }
                    }',
            ],
            'extendsInheritingReturnType' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    class Container {
                        /**
                         * @return T1
                         * @psalm-suppress InvalidReturnStatement
                         * @psalm-suppress InvalidReturnType
                         */
                        public function get(int $key) { return new stdClass(); }
                    }

                    /**
                     * @template T2
                     * @inherits Container<T2>
                     */
                    class ContainerSubclass extends Container {
                        /**
                         * @psalm-suppress InvalidReturnType
                         */
                        public function get(int $key) {}
                    }

                    class MyTestContainerUsage {
                        /** @var ContainerSubclass<stdClass> */
                        private $container;

                        /** @param ContainerSubclass<stdClass> $container */
                        public function __construct(ContainerSubclass $container) {
                            $this->container = $container;
                        }

                        public function modify() : void {
                            $this->container->get(1)->foo = 2;
                        }
                    }',
            ],
            'templateYieldFrom' => [
                'code' => '<?php
                    /**
                     * @extends \IteratorAggregate<int, string>
                     */
                    interface IStringList extends \IteratorAggregate
                    {
                        /** @return \Iterator<int, string> */
                        public function getIterator(): \Iterator;
                    }

                    class StringListDecorator implements IStringList
                    {
                        private IStringList $decorated;

                        public function __construct(IStringList $decorated) {
                            $this->decorated = $decorated;
                        }

                        public function getIterator(): \Iterator
                        {
                            yield from $this->decorated;
                        }
                    }',
            ],
            'extendsTemplatedInterface' => [
                'code' => '<?php
                    class Animal {}

                    /**
                     * @template DC1 of Animal
                     */
                    interface IStroker {
                        /**
                         * @psalm-param DC1 $animal
                         */
                        public function stroke(Animal $animal): void;
                    }

                    /**
                     * @template DC2 of Animal
                     * @template-extends IStroker<DC2>
                     */
                    interface IStroker2 extends IStroker {}

                    class Dog extends Animal {}

                    /**
                     * @implements IStroker2<Dog>
                     */
                    class DogStroker implements IStroker2 {
                        public function stroke(Animal $animal): void {
                            $this->doDeletePerson($animal);
                        }

                        private function doDeletePerson(Dog $animal): void {}
                    }',
            ],
            'extendsTemplatedClass' => [
                'code' => '<?php
                    class Animal {}

                    /**
                     * @template DC1 of Animal
                     */
                    class IStroker {
                        /**
                         * @psalm-param DC1 $animal
                         */
                        public function stroke(Animal $animal): void {}
                    }

                    /**
                     * @template DC2 of Animal
                     * @template-extends IStroker<DC2>
                     */
                    class IStroker2 extends IStroker {}

                    class Dog extends Animal {}

                    /**
                     * @extends IStroker2<Dog>
                     */
                    class DogStroker extends IStroker2 {
                        public function stroke(Animal $animal): void {
                            $this->doDeletePerson($animal);
                        }

                        private function doDeletePerson(Dog $animal): void {}
                    }',
            ],
            'sameNameTemplateFromParent' => [
                'code' => '<?php
                    /**
                     * @psalm-template T
                     */
                    interface C {
                        /**
                         * @psalm-param T $p
                         * @psalm-return C<T>
                         */
                        public function filter($p) : self;
                    }

                    /**
                     * @psalm-template T
                     * @template-implements C<T>
                     */
                    abstract class AC implements C {
                        /**
                         * @psalm-var C<T>
                         */
                        protected $c;

                        public function filter($p) : C {
                            return $this->c->filter($p);
                        }
                    }',
            ],
            'implementsTemplatedTwice' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    interface A {
                        /** @return T1 */
                        public function get();
                    }

                    /**
                     * @template T2
                     * @extends A<T2>
                     */
                    interface B extends A {}

                    /**
                     * @template T3
                     * @implements B<T3>
                     */
                    class C implements B {
                        /** @var T3 */
                        private $val;

                        /**
                         * @psalm-param T3 $val
                         */
                        public function __construct($val) {
                            $this->val = $val;
                        }

                        public function get() {
                            return $this->val;
                        }
                    }

                    $foo = (new C("foo"))->get();',
                'assertions' => [
                    '$foo' => 'string',
                ],
            ],
            'extendsWithJustParentConstructor' => [
                'code' => '<?php
                    class Subject{}

                    /**
                     * @template U of Subject
                     * @template-extends EventAbstract<U>
                     */
                    class EventInstance extends EventAbstract
                    {
                        /**
                         * @template S of Subject
                         * @param S $subject
                         * @return self<S>
                         */
                        public static function createInstance(Subject $subject) : self
                        {
                            return new self($subject);
                        }
                    }

                    /**
                     * @template T of Subject
                     */
                    abstract class EventAbstract
                    {
                        /** @var T */
                        protected $subject;

                        /**
                         * @param T $subject
                         */
                        public function __construct(Subject $subject)
                        {
                            $this->subject = $subject;
                        }
                    }',
            ],
            'annotationDefinedInInheritedInterface' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    interface X {
                        /**
                         * @param T1 $x
                         * @return T1
                         */
                        public function boo($x);
                    }

                    /**
                     * @template T2
                     * @extends X<T2>
                     */
                    interface Y extends X {}

                    /**
                     * @template T3
                     * @implements Y<T3>
                     */
                    class A implements Y {
                        public function boo($x) {
                            return $x;
                        }
                    }

                    function foo(A $a) : void {
                        $a->boo("boo");
                    }',
            ],
            'allowPropertyCoercionExtendedParam' => [
                'code' => '<?php
                    class Test
                    {
                        /**
                         * @var ArrayCollection<int, DateTime>
                         */
                        private $c;

                        public function __construct()
                        {
                            $this->c = new ArrayCollection();
                            $this->c->filter(function (DateTime $dt): bool {
                                return $dt === $dt;
                            });
                        }
                    }

                    /**
                     * @psalm-template TKey of array-key
                     * @psalm-template T
                     */
                    interface Collection
                    {
                        /**
                         * @param Closure $p
                         *
                         * @return Collection A
                         *
                         * @psalm-param Closure(T=):bool $p
                         * @psalm-return Collection<TKey, T>
                         */
                        public function filter(Closure $p);
                    }

                    /**
                     * @psalm-template TKey of array-key
                     * @psalm-template T
                     * @template-implements Collection<TKey,T>
                     */
                    class ArrayCollection implements Collection
                    {
                        /**
                         * @psalm-var array<TKey,T>
                         * @var array
                         */
                        private $elements;

                        /**
                         * @param array $elements
                         *
                         * @psalm-param array<TKey,T> $elements
                         */
                        public function __construct(array $elements = [])
                        {
                            $this->elements = $elements;
                        }

                        /**
                         * {@inheritDoc}
                         *
                         * @return static
                         */
                        public function filter(Closure $p)
                        {
                            return $this;
                        }
                    }',
            ],
            'listTemplating' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface X {
                        /**
                         * @param list<T> $x
                         * @return T
                         */
                        public function boo($x);
                    }

                    /**
                     * @template T
                     * @implements X<T>
                     */
                    class A implements X {
                        public function boo($x) {
                            return $x[0];
                        }
                    }',
            ],
            'sameNamedTemplateDefinedInParentFunction' => [
                'code' => '<?php
                    /**
                     * @template T2
                     */
                    class Query {
                        /** @var T2 **/
                        private $value;

                        /**
                         * @param T2 $value
                         */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    interface Temporal {
                        /**
                         * @template T
                         * @param Query<T> $query
                         */
                        public function execute(Query $query) : void;
                    }

                    /**
                     * @template T
                     */
                    class Result implements Temporal {
                        /** @var T **/
                        private $value;

                        /**
                         * @param T $value
                         */
                        public function __construct($value) {
                            $this->value = $value;
                        }

                        public function execute(Query $query) : void {}
                    }

                    /**
                     * @param  Result<string> $result
                     * @param  Query<string> $query
                     */
                    function takesArgs(Result $result, Query $query) : void {
                        $result->execute($query);
                    }',
            ],
            'respectExtendsAnnotationWhenVerifyingFinalChildReturnType' => [
                'code' => '<?php
                    /**
                     * @template T of Enum
                     */
                    class EnumSet
                    {
                        /**
                         * @var class-string<T>
                         */
                        private $type;

                        /**
                         * @param class-string<T> $type
                         */
                        public function __construct(string $type)
                        {
                            $this->type = $type;
                        }
                    }

                    abstract class Enum {
                        /**
                         * @return EnumSet<static>
                         */
                        public static function all()
                        {
                            return new EnumSet(static::class);
                        }
                    }

                    /**
                     * @extends EnumSet<CustomEnum>
                     */
                    final class CustomEnumSet extends EnumSet {
                        public function __construct()
                        {
                            parent::__construct(CustomEnum::class);
                        }
                    }

                    final class CustomEnum extends Enum
                    {
                        /**
                         * @return CustomEnumSet
                         */
                        public static function all()
                        {
                            return new CustomEnumSet();
                        }
                    }',
            ],
            'allowValidChildReturnType' => [
                'code' => '<?php
                    /**
                     * @template T of Enum
                     */
                    class EnumSet
                    {
                        /**
                         * @var class-string<T>
                         */
                        private $type;

                        /**
                         * @param class-string<T> $type
                         */
                        public function __construct(string $type)
                        {
                            $this->type = $type;
                        }
                    }

                    abstract class Enum {
                        /**
                         * @return EnumSet<static>
                         */
                        public static function all()
                        {
                            return new EnumSet(static::class);
                        }
                    }

                    /**
                     * @extends EnumSet<CustomEnum>
                     */
                    final class CustomEnumSet extends EnumSet {
                        public function __construct()
                        {
                            parent::__construct(CustomEnum::class);
                        }
                    }

                    class CustomEnum extends Enum
                    {
                        public static function all()
                        {
                            return new EnumSet(static::class);
                        }
                    }',
            ],
            'extendsWithTemplatedProperty' => [
                'code' => '<?php
                    /**
                     * @template I as object
                     */
                    class Foo {
                        /** @var I */
                        protected $collection;

                        /** @param I $collection */
                        public function __construct($collection) {
                            $this->collection = $collection;
                        }
                    }

                    /**
                     * @template I2 as object
                     *
                     * @extends Foo<I2>
                     */
                    class FooChild extends Foo {
                        /** @return I2 */
                        public function getCollection() {
                            return $this->collection;
                        }
                    }',
            ],
            'setInheritedTemplatedPropertyOutsideClass' => [
                'code' => '<?php
                    /**
                     * @template TValue as scalar
                     */
                    class Watcher {
                        /**
                         * @psalm-var TValue
                         */
                        public $value;

                        /**
                         * @psalm-param TValue $value
                         */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @extends Watcher<int> */
                    class IntWatcher extends Watcher {}

                    $watcher = new IntWatcher(0);
                    $watcher->value = 10;',
            ],
            'setRetemplatedPropertyOutsideClass' => [
                'code' => '<?php
                    /**
                     * @template TValue as scalar
                     */
                    class Watcher {
                        /**
                         * @psalm-var TValue
                         */
                        public $value;

                        /**
                         * @psalm-param TValue $value
                         */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @template T as scalar
                     * @extends Watcher<T>
                     */
                    class Watcher2 extends Watcher {}

                    /** @psalm-var Watcher2<int> $watcher */
                    $watcher = new Watcher2(0);
                    $watcher->value = 10;',
            ],
            'argInSameLocationShouldHaveConvertedParams' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface I {
                        /**
                         * @param T $argument
                         */
                        public function i($argument): void;
                    }

                    /**
                     * @implements I<int>
                     */
                    class X implements I {
                        public function i($argument): void {
                            echo sprintf("%d", $argument);
                        }
                    }

                    /**
                     * @implements I<int>
                     */
                    class XWithChangedArgumentName implements I {
                        /** @psalm-suppress ParamNameMismatch */
                        public function i($changedArgumentName): void {
                            echo sprintf("%d", $changedArgumentName);
                        }
                    }',
            ],
            'acceptTemplatedObjectAsStaticParam' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    abstract class Id
                    {
                        protected string $id;

                        final protected function __construct(string $id)
                        {
                            $this->id = $id;
                        }

                        /**
                         * @param static $id
                         */
                        final public function equals(self $id): bool
                        {
                            return $this->id === $id->id;
                        }
                    }

                    /**
                     * @template T of Id
                     */
                    final class Ids
                    {
                        /**
                         * @psalm-var list<T>
                         */
                        private array $ids;

                        /**
                         * @psalm-param list<T> $ids
                         */
                        private function __construct(array $ids)
                        {
                            $this->ids = $ids;
                        }

                        /**
                         * @psalm-param T $id
                         */
                        public function contains(Id $id): bool
                        {
                            foreach ($this->ids as $oneId) {
                                if ($oneId->equals($id)) {
                                    return true;
                                }
                            }

                            return false;
                        }
                    }',
            ],
            'templateInheritedPropertyCorrectly' => [
                'code' => '<?php
                    /**
                     * @template TKey1
                     * @template TValue1
                     */
                    class Pair
                    {
                        /** @psalm-var TKey1 */
                        public $one;

                        /** @psalm-var TValue1 */
                        public $two;

                        /**
                         * @psalm-param TKey1 $key
                         * @psalm-param TValue1 $value
                         */
                        public function __construct($key, $value) {
                            $this->one = $key;
                            $this->two = $value;
                        }
                    }

                    /**
                     * @template TValue2
                     * @extends Pair<string, TValue2>
                     */
                    class StringKeyedPair extends Pair {
                        /**
                         * @param TValue2 $value
                         */
                        public function __construct(string $key, $value) {
                            parent::__construct($key, $value);
                        }
                    }

                    $pair = new StringKeyedPair("somekey", 250);
                    $a = $pair->two;
                    $b = $pair->one;',
                'assertions' => [
                    '$pair' => 'StringKeyedPair<int>',
                    '$a' => 'int',
                    '$b' => 'string',
                ],
            ],
            'templateInheritedPropertySameName' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    class Pair
                    {
                        /** @psalm-var TKey */
                        public $one;

                        /** @psalm-var TValue */
                        public $two;

                        /**
                         * @psalm-param TKey $key
                         * @psalm-param TValue $value
                         */
                        public function __construct($key, $value) {
                            $this->one = $key;
                            $this->two = $value;
                        }
                    }

                    /**
                     * @template TValue
                     * @extends Pair<string, TValue>
                     */
                    class StringKeyedPair extends Pair {
                        /**
                         * @param TValue $value
                         */
                        public function __construct(string $key, $value) {
                            parent::__construct($key, $value);
                        }
                    }

                    $pair = new StringKeyedPair("somekey", 250);
                    $a = $pair->two;
                    $b = $pair->one;',
                'assertions' => [
                    '$pair' => 'StringKeyedPair<int>',
                    '$a' => 'int',
                    '$b' => 'string',
                ],
            ],
            'templateInheritedPropertySameNameFlipped' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    class Pair
                    {
                        /** @psalm-var TKey */
                        public $one;

                        /** @psalm-var TValue */
                        public $two;

                        /**
                         * @psalm-param TKey $key
                         * @psalm-param TValue $value
                         */
                        public function __construct($key, $value) {
                            $this->one = $key;
                            $this->two = $value;
                        }
                    }

                    /**
                     * @template TValue
                     * @extends Pair<TValue, string>
                     */
                    class StringKeyedPair extends Pair {
                        /**
                         * @param TValue $value
                         */
                        public function __construct(string $key, $value) {
                            parent::__construct($value, $key);
                        }
                    }

                    $pair = new StringKeyedPair("somekey", 250);
                    $a = $pair->one;
                    $b = $pair->two;',
                'assertions' => [
                    '$pair' => 'StringKeyedPair<int>',
                    '$a' => 'int',
                    '$b' => 'string',
                ],
            ],
            'implementExtendedInterfaceWithMethodOwnTemplateParams' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    interface IFoo {
                        /**
                         * @template T2
                         * @psalm-param T2 $f
                         * @psalm-return self<T2>
                         */
                        public static function doFoo($f): self;
                    }

                    /**
                     * @template T3
                     * @extends IFoo<T3>
                     */
                    interface IFooChild extends IFoo {}

                    /**
                     * @template T5
                     * @implements IFooChild<T5>
                     */
                    class ConcreteFooChild implements IFooChild {
                        /** @var T5 */
                        private $baz;

                        /** @param T5 $baz */
                        public function __construct($baz) {
                            $this->baz = $baz;
                        }

                        /**
                         * @template T6
                         * @psalm-param T6 $f
                         * @psalm-return ConcreteFooChild<T6>
                         */
                        public static function doFoo($f): self {
                            $r = new self($f);
                            return $r;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'implementInterfaceWithMethodOwnTemplateParams' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    interface IFoo {
                        /**
                         * @template T2
                         * @psalm-param T2 $f
                         * @psalm-return self<T2>
                         */
                        public static function doFoo($f): self;
                    }


                    /**
                     * @template T5
                     * @implements IFoo<T5>
                     */
                    class ConcreteFooChild implements IFoo {
                        /** @var T5 */
                        private $baz;

                        /** @param T5 $baz */
                        public function __construct($baz) {
                            $this->baz = $baz;
                        }

                        /**
                         * @template T6
                         * @psalm-param T6 $f
                         * @psalm-return ConcreteFooChild<T6>
                         */
                        public static function doFoo($f): self
                        {
                            $r = new self($f);
                            return $r;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'staticShouldBeBoundInCall' => [
                'code' => '<?php
                    /**
                     * @template TVehicle of Vehicle
                     */
                    class VehicleCollection {
                        /**
                         * @param class-string<TVehicle> $item
                         */
                        public function __construct(string $item) {}
                    }

                    abstract class Vehicle {
                        /**
                         * @return VehicleCollection<static>
                         */
                        public static function all() {
                            return new VehicleCollection(static::class);
                        }
                    }

                    class Car extends Vehicle {}

                    class CarRepository {
                        /**
                        * @return VehicleCollection<Car>
                        */
                        public function getAllCars(): VehicleCollection {
                            return Car::all();
                        }
                    }',
            ],
            'templatedParameterIsNotMoreSpecific' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @param bool $b
                         */
                        public function foo($b): bool;
                    }

                    class T implements I
                    {
                        /**
                         * @template TBool as bool
                         * @param TBool $b
                         *
                         * @psalm-return TBool
                         */
                        public function foo($b): bool {
                            return $b;
                        }
                    }',
            ],
            'finalOverridesStatic' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Collection {
                        /**
                         * @param T $item
                         */
                        public function __construct($item) {}
                    }

                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class Food {
                        /**
                         * @return Collection<static>
                         */
                        public function getTypes() {
                            return new Collection(new static);
                        }
                    }

                    final class Cheese extends Food {}

                    /**
                     * @return Collection<Cheese>
                     */
                    function test(Cheese $cheese): Collection {
                        return $cheese->getTypes();
                    }',
            ],
            'unwrapExtendedTypeWhileInferring' => [
                'code' => '<?php
                    /** @template T1 */
                    interface I {}

                    /** @template T2 */
                    interface J {}

                    /**
                     * @template T3
                     * @template-implements I<J<T3>>
                     */
                    final class IC implements I {
                        /** @var T3 */
                        public $var;

                        /** @param T3 $var */
                        public function __construct($var) {
                            $this->var = $var;
                        }
                    }

                    /** @template T4 */
                    final class Container
                    {
                        /** @var I<T4> $var */
                        public I $var;

                        /** @param I<T4> $var */
                        public function __construct(I $var) {
                            $this->var = $var;
                        }
                    }

                    final class Obj {}

                    final class B {
                        /** @return Container<J<int>> */
                        public function foo(int $i): Container
                        {
                            $ic = new IC($i);

                            $container = new Container($ic);

                            return $container;
                        }
                    }',
            ],
            'extendIteratorIterator' => [
                'code' => '<?php
                    /**
                     * @template-covariant TKey
                     * @template-covariant TValue
                     *
                     * @template-extends IteratorIterator<TKey, TValue, Iterator<TKey, TValue>>
                     */
                    abstract class MyFilterIterator extends IteratorIterator {
                         /** @return bool */
                         public abstract function accept () {}
                    }',
            ],
            'extendedIntoIterable' => [
                'code' => '<?php
                    interface ISubject {}

                    /**
                     * @extends \IteratorAggregate<int, ISubject>
                     */
                    interface SubjectCollection extends \IteratorAggregate
                    {
                        /**
                         * @return \Iterator<int, ISubject>
                         */
                        public function getIterator(): \Iterator;
                    }

                    /** @param iterable<int, ISubject> $_ */
                    function takesSubjects(iterable $_): void {}

                    function givesSubjects(SubjectCollection $subjects): void {
                        takesSubjects($subjects);
                    }',
            ],
            'implementMixedReturnNull' => [
                'code' => '<?php
                    /** @template T */
                    interface Templated {
                        /** @return T */
                        public function foo();
                    }

                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    class Concrete implements Templated {
                        private array $t;

                        public function __construct(array $t) {
                            $this->t = $t;
                        }

                        public function foo() {
                            if (rand(0, 1)) {
                                return null;
                            }

                            return $this->t;
                        }
                    }',
            ],
            'classStringTemplatedExtends' => [
                'code' => '<?php
                    /** @template T */
                    interface CrudRequest {}

                    /** @implements CrudRequest<string> */
                    class StringRequest implements CrudRequest {}

                    /** @template T */
                    interface CrudNew {
                        /** @param class-string<CrudRequest<T>> $requestClass */
                        public function handle(string $requestClass): void;
                    }

                    class StringNew {
                        /** @param CrudNew<string> $crudNew */
                        public function foo($crudNew): void {
                            $crudNew->handle(StringRequest::class);
                        }
                    }',
            ],
            'extendTemplateTypeInParamAsType' => [
                'code' => '<?php
                    /**
                     * @template TKey as object
                     * @template-implements Operation<TKey>
                     */
                    final class Apply implements Operation
                    {
                        /**
                         * @return \Closure(array<TKey>): void
                         */
                        public function i(): Closure
                        {
                            return
                                /**
                                 * @psalm-param array<TKey> $collection
                                 */
                                static function (array $collection): void{};
                        }
                    }

                    /**
                     * @template TKey as object
                     */
                    interface Operation
                    {
                        /**
                         * @psalm-return \Closure(array<TKey>): void
                         */
                        public function i(): Closure;
                    }',
            ],
            'extendsWithArraySameObject' => [
                'code' => '<?php
                    /**
                     * @template Tv
                     */
                    interface C1 {
                        /**
                         * @return C1<array<int, Tv>>
                         */
                        public function zip(): C1;
                    }

                    /**
                     * @template Tv
                     * @extends C1<Tv>
                     */
                    interface C2 extends C1 {
                        /**
                         * @return C2<array<int, Tv>>
                         */
                        public function zip(): C2;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'extendsWithArrayDifferentObject' => [
                'code' => '<?php
                    /**
                     * @template Tv
                     */
                    interface C1 {
                        /**
                         * @return D1<array<int, Tv>>
                         */
                        public function zip(): D1;
                    }

                    /**
                     * @template Tv
                     * @extends C1<Tv>
                     */
                    interface C2 extends C1 {
                        /**
                         * @return D2<array<int, Tv>>
                         */
                        public function zip(): D2;
                    }

                    /**
                     * @template Tv
                     */
                    interface D1 {}

                    /**
                     * @template Tv
                     * @extends D1<Tv>
                     */
                    interface D2 extends D1 {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'allowNestedInterfaceDefinitions' => [
                'code' => '<?php
                    class A {}

                    /** @template T as object */
                    interface Container {
                        /** @return T */
                        public function get();
                    }

                    /** @extends Container<A> */
                    interface AContainer extends Container {
                        public function get(): A;
                    }

                    interface AContainer2 extends AContainer {}

                    class ConcreteAContainer implements AContainer2 {
                        public function get(): A {
                            return new A();
                        }
                    }',
            ],
            'paramTypeInheritedWithTemplate' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    interface Container {}

                    /**
                     * @template T2
                     */
                    abstract class SimpleClass {
                        /**
                         * @psalm-param T2 $param
                         */
                        abstract public function foo($param): void;
                    }

                    /**
                     * @template T3
                     *
                     * @extends SimpleClass<Container<T3>>
                     */
                    abstract class ContainerClass extends SimpleClass {
                        /**
                         * @psalm-param Container<T3> $param
                         */
                        abstract public function foo($param): void;
                    }

                    /**
                     * @extends ContainerClass<int>
                     */
                    abstract class Complex extends ContainerClass {
                        /**
                         * @psalm-param Container<int> $param
                         */
                        abstract public function foo($param): void;
                    }',
            ],
            'extendAndImplementedTemplatedProperty' => [
                'code' => '<?php
                    interface Mock {}
                    abstract class A {}
                    class B extends A {}
                    class BMock extends B {}

                    /** @template T of A */
                    abstract class ATestCase {
                        /** @var T */
                        protected $foo;

                        /** @param T $foo */
                        public function __construct(A $foo) {
                            $this->foo = $foo;
                        }
                    }

                    /** @extends ATestCase<B> */
                    class BTestCase extends ATestCase {
                        public function getFoo(): B {
                            return $this->foo;
                        }
                    }

                    new BTestCase(new BMock());',
            ],
            'extendAndImplementedTemplatedIntersectionProperty' => [
                'code' => '<?php
                    interface Mock {
                        function foo():void;
                    }
                    abstract class A {}
                    class B extends A {}

                    /** @template T of A */
                    abstract class ATestCase {
                        /** @var T&Mock */
                        protected Mock $obj;

                        /** @param T&Mock $obj */
                        public function __construct(Mock $obj) {
                            $this->obj = $obj;
                        }
                    }

                    /** @extends ATestCase<B> */
                    class BTestCase extends ATestCase {
                        public function getFoo(): void {
                            $this->obj->foo();
                        }
                    }',
            ],
            'extendAndImplementedTemplatedIntersectionReceives' => [
                'code' => '<?php
                    interface Mock {
                        function foo():void;
                    }
                    abstract class A {}
                    class B extends A {}
                    class BMock extends B implements Mock {
                        public function foo(): void {}
                    }

                    /** @template T of A */
                    abstract class ATestCase {
                        /** @var T&Mock */
                        protected Mock $obj;

                        /** @param T&Mock $obj */
                        public function __construct(Mock $obj) {
                            $this->obj = $obj;
                        }
                    }

                    /** @extends ATestCase<B> */
                    class BTestCase extends ATestCase {}

                    new BTestCase(new BMock());',
            ],
            'yieldTemplated' => [
                'code' => '<?php
                    /**
                     * @template-covariant TValue
                     * @psalm-yield TValue
                     */
                    interface Promise {}

                    /**
                     * @template-covariant TValue
                     * @template-implements Promise<TValue>
                     */
                    class Success implements Promise {
                        /**
                         * @psalm-param TValue $value
                         */
                        public function __construct($value) {}
                    }

                    /**
                     * @psalm-return Generator<mixed, mixed, mixed, int>
                     */
                    function a(): Generator {
                        return b(yield c());
                    }

                    function b(string $baz): int {
                        return intval($baz);
                    }

                    /**
                     * @psalm-return Promise<string>
                     */
                    function c(): Promise {
                        return new Success("a");
                    }',
            ],
            'yieldTemplatedComplex' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-yield T
                     */
                    class a {
                    }

                    /**
                     * @template TT1
                     * @template TT2
                     * @extends a<TT2>
                     */
                    class b extends a {}

                    /** @return Generator<int, b<"test1", "test2">, mixed, "test2"> */
                    function bb(): \Generator {
                        /** @var b<"test1", "test2"> */
                        $b = new b;
                        $result = yield $b;
                        return $result;
                    }',
            ],
            'yieldTemplatedComplexResolved' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-yield T
                     */
                    class a {
                    }

                    /**
                     * @extends a<"test">
                     */
                    class b extends a {}

                    /** @return Generator<int, b, mixed, "test"> */
                    function bb(): \Generator {
                        $b = new b;
                        $result = yield $b;
                        return $result;
                    }',
            ],
            'yieldTemplatedThroughAGrandparent' => [
                'code' => '<?php
                    /**
                     * @template-covariant TValue
                     * @psalm-yield TValue
                     */
                    interface Promise {}

                    /**
                     * @template A
                     * @template B
                     * @implements Promise<B>
                     */
                    abstract class Base implements Promise {}

                    /**
                     * @template A
                     * @template B
                     * @extends Base<B, A>
                     */
                    abstract class Swapped extends Base {}

                    /** @extends Base<string, float> */
                    abstract class Resolved extends Base {}

                    abstract class ResolvedChild extends Resolved {}

                    /** @param Swapped<int, string> $swapped */
                    function f(Swapped $swapped, Resolved $resolved, ResolvedChild $child): iterable {
                        $a = yield $swapped;
                        /** @psalm-check-type-exact $a = int */;
                        $b = yield $resolved;
                        /** @psalm-check-type-exact $b = float */;
                        $c = yield $child;
                        /** @psalm-check-type-exact $c = float */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTypeArguments'],
            ],
            'yieldOfAnObjectWithoutTypeArgumentsIsTheBoundOfTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-yield list<T>
                     */
                    interface AnyPromise {}

                    /**
                     * @template T of int
                     * @psalm-yield T
                     */
                    interface IntPromise {}

                    /**
                     * @template A of string
                     * @template B of int
                     * @extends IntPromise<B>
                     */
                    interface Child extends IntPromise {}

                    $any = function (AnyPromise $promise) { return yield $promise; };
                    $int = function (IntPromise $promise) { return yield $promise; };
                    $child = function (Child $promise) { return yield $promise; };',
                'assertions' => [
                    '$any===' => 'Closure[pure](AnyPromise):Generator[pure]<int, AnyPromise, mixed, list<mixed>>',
                    '$int===' => 'Closure[pure](IntPromise):Generator[pure]<int, IntPromise<int>, mixed, int>',
                    '$child===' => 'Closure[pure](Child):Generator[pure]<int, Child<string, int>, mixed, int>',
                ],
                'ignored_issues' => ['MissingTypeArguments', 'MissingClosureReturnType'],
            ],
            'yieldOfAUnionKeepsThePartsWithoutAYieldType' => [
                'code' => '<?php
                    /**
                     * @template-covariant TValue
                     * @psalm-yield TValue
                     */
                    interface Promise {}

                    /** @psalm-yield float */
                    interface Delay {}

                    /**
                     * @param Promise<int>|null $nullable
                     * @param Promise<int>|string $orString
                     * @param Promise<int>|int $orInt
                     * @param Promise<int>|Promise<string>|Delay $awaitables
                     */
                    function f($nullable, $orString, $orInt, $awaitables): iterable {
                        $a = yield $nullable;
                        /** @psalm-check-type-exact $a = int|null */;
                        $b = yield $orString;
                        /** @psalm-check-type-exact $b = int|string */;
                        $c = yield $orInt;
                        /** @psalm-check-type-exact $c = int */;
                        $d = yield $awaitables;
                        /** @psalm-check-type-exact $d = float|int|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTypeArguments'],
            ],
            'yieldOfAUnionInAGeneratorWithASendType' => [
                'code' => '<?php
                    /**
                     * @template-covariant TValue
                     * @psalm-yield TValue
                     */
                    interface Promise {}

                    /**
                     * @param Promise<int>|null $promise
                     * @return Generator<int, Promise<int>|null, int, void>
                     */
                    function sentInt($promise): Generator {
                        $a = yield $promise;
                        /** @psalm-check-type-exact $a = int */;
                    }

                    /**
                     * @param Promise<int>|string $promise
                     * @return Generator<int, Promise<int>|string, void, void>
                     */
                    function sentNothing($promise): Generator {
                        $a = yield $promise;
                        /** @psalm-check-type-exact $a = int|null */;
                    }

                    /**
                     * @param Promise<int>|null $promise
                     * @return Generator<int, Promise<int>|null, mixed, void>
                     */
                    function sentMixed($promise): Generator {
                        $a = yield $promise;
                        /** @psalm-check-type-exact $a = int|null */;
                    }',
            ],
            'yieldTernary' => [
                'code' => '<?php

                /** @psalm-yield int */
                class a {}

                /**
                 * @return Generator<int, a, mixed, int>
                 */
                function a(): Generator {
                    return random_int(0, 1) ? 123 : yield new a;
                }',
            ],
            'yieldWithADescription' => [
                'code' => '<?php
                    /** @psalm-yield int the number of bytes */
                    final class Read {}

                    /** @return Generator<int, Read, mixed, int> */
                    function read(): Generator {
                        $bytes = yield new Read();
                        return $bytes;
                    }',
            ],
            'useWithADescription' => [
                'code' => '<?php
                    /** @template T */
                    trait Holder {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    final class IntHolder {
                        /** @use Holder<int> the numbers */
                        use Holder;
                    }

                    $value = (new IntHolder(1))->value;',
                'assertions' => ['$value===' => 'int'],
            ],
            'multiLineTemplateExtends' => [
                'code' => '<?php
                    interface IdInterface {}

                    /**
                     * @template D of array<string, scalar|null>
                     */
                    interface WriteModelInterface
                    {
                        /**
                         * Returns the values to be stored when saving.
                         *
                         * @psalm-return D
                         */
                        public function valuesToSave(): array;
                    }

                    /**
                     * @psalm-immutable
                     * @template D of array<string, scalar|null>
                     * @implements WriteModelInterface<D>
                     */
                    abstract class WriteModel implements WriteModelInterface
                    {
                    }

                    /**
                     * @extends WriteModelInterface<
                     *     array{
                     *         ulid: string,
                     *         senderPersonId: int
                     *     }
                     * >
                     */
                    interface EmailWriteModelInterface extends WriteModelInterface
                    {
                    }

                    /**
                     * @psalm-immutable
                     * @extends WriteModel<array{
                     *    ulid: string,
                     *    senderPersonId: int
                     * }>
                     */
                    final class EmailWriteModel extends WriteModel implements EmailWriteModelInterface
                    {
                        public function valuesToSave(): array
                        {
                            return [
                                "ulid" => "a string",
                                "senderPersonId" => 1,
                            ];
                        }
                    }',
            ],
            'inheritCorrectParams' => [
                'code' => '<?php
                    interface ToBeIgnored
                    {
                        /**
                         * @param mixed $value
                         * @return mixed
                         */
                        public static function of($value);
                    }

                    interface ToBeUsed extends ToBeIgnored
                    {
                        /**
                         * @template U
                         * @param U $value
                         * @return U
                         */
                        public static function of($value);
                    }

                    interface ExtendsToBeUsed extends ToBeUsed {}

                    class Foo implements ExtendsToBeUsed {
                        /** @psalm-suppress InvalidReturnType */
                        public static function of($value) {}
                    }

                    function bar(Foo $f, string $s) : string {
                        return $f::of($s);
                    }',
            ],
            'functor' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface Functor
                    {
                        /**
                         * @template F
                         * @param callable(T): F $function
                         * @return Functor<F>
                         */
                        public function map(callable $function): Functor;
                    }

                    /**
                     * @template T
                     * @implements Functor<T>
                     */
                    class FakeFunctor implements Functor
                    {
                        /**
                         * @var T
                         */
                        private $value;

                        /**
                         * @psalm-param T $value
                         */
                        public function __construct($value)
                        {
                            $this->value = $value;
                        }

                        public function map(callable $function): Functor
                        {
                            return new FakeFunctor($function($this->value));
                        }
                    }

                    /** @return Functor<int<0, max>> */
                    function foo(string $s) : Functor {
                        $foo = new FakeFunctor($s);
                        $function = function (string $a): int {
                            return strlen($a);
                        };
                        return $foo->map($function);
                    }',
            ],
            'extendStubbedInterfaceTwice' => [
                'code' => '<?php
                    /**
                     * @template Tk of array-key
                     * @template Tv
                     */
                    interface AA {}
                    /**
                     * @template Tk of array-key
                     * @template Tv
                     * @extends ArrayAccess<Tk, Tv>
                     */
                    interface A extends ArrayAccess {
                        /**
                         * @psalm-param Tk $k
                         * @psalm-return Tv
                         */
                        public function at($k);
                    }

                    /**
                     * @template Tk of array-key
                     * @template Tv
                     *
                     * @extends A<Tk, Tv>
                     */
                    interface B extends A {}

                    /**
                     * @template Tk of array-key
                     * @template Tv
                     *
                     * @implements B<Tk, Tv>
                     */
                    abstract class C implements B
                    {
                        /**
                         * @psalm-param  Tk $k
                         * @psalm-return Tv
                         */
                        public function at($k) { /** @var Tv */ return 1;  }
                    }',
            ],
            'inheritSubstitutedParamFromInterface' => [
                'code' => '<?php
                    /** @psalm-template T */
                    interface BuilderInterface {
                        /** @psalm-param T $data */
                        public function create($data): Exception;
                    }

                    /** @implements BuilderInterface<string> */
                    class CovariantUserBuilder implements BuilderInterface {
                        public function create($data): RuntimeException {
                            return new RuntimeException($data);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'inheritInterfacesManyTimes' => [
                'code' => '<?php
                    /**
                     * @template Tv
                     *
                     * @extends IteratorAggregate<int, Tv>
                     */
                    interface C1 extends \IteratorAggregate
                    {
                    }

                    /**
                     * @template Tv
                     *
                     * @extends C1<Tv>
                     */
                    interface C2 extends C1
                    {
                    }

                    /**
                     * @template Tv
                     *
                     * @extends C2<Tv>
                     */
                    interface C3 extends C2
                    {
                    }

                    /**
                     * @template Tv
                     *
                     * @extends C3<Tv>
                     */
                    interface C4 extends C3
                    {
                        /**
                         * @psalm-return Traversable<int, Tv>
                         */
                        function getIterator(): Traversable;
                    }',
            ],
            'extendsWithAlias' => [
                'code' => '<?php
                    /**
                     * @template TAValue
                     */
                    abstract class A {
                        /**
                         * @template TAValueNew as TAValue
                         *
                         * @psalm-param TAValueNew $val
                         */
                        abstract public function foo($val): void;
                    }

                    /**
                     * @template TBValue
                     * @extends A<TBValue>
                     */
                    abstract class B extends A {
                        /**
                         * @template TBValueNew as TBValue
                         *
                         * @psalm-param TBValueNew $val
                         */
                        abstract public function foo($val): void;
                    }',
            ],
            'extendsWithTemplatedClosureProperty' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    class A
                    {
                        /**
                         * @var T1|null
                         */
                        protected $type;

                        /**
                         * @var (Closure(): T1)|null
                         */
                        protected $closure;
                    }

                    /**
                     * @template T2
                     * @extends A<T2>
                     */
                    class B extends A {
                        /**
                         * @return T2|null
                         */
                        public function getType() {
                            return $this->type;
                        }

                        /**
                         * @return (Closure(): T2)|null
                         */
                        public function getClosureReturningType() {
                            return $this->closure;
                        }
                    }',
            ],
            'inferPropertyTypeOnThisInstanceofExtended' => [
                'code' => '<?php

                    /** @template T as scalar */
                    class Collection {
                        /** @var T */
                        public $val;

                        /** @param T $val */
                        public function __construct($val) {
                            $this->val = $val;
                        }

                        public function foo() : string {
                            if ($this instanceof StringCollection) {
                                return $this->val;
                            }

                            return "hello";
                        }
                    }

                    /** @extends Collection<string> */
                    class StringCollection extends Collection {}',
            ],
            'noInfiniteLoop' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @template-extends SplObjectStorage<object, TValue>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class ObjectStorage extends SplObjectStorage {}

                    $foo = new ObjectStorage();',
            ],
            'liskovTerminatedByFinalClass' => [
                'code' => '<?php
                    final class CustomEnum extends Enum
                    {
                        public static function all() : CustomEnumSet
                        {
                            return new CustomEnumSet();
                        }
                    }

                    /**
                     * @template T of Enum
                     */
                    class EnumSet
                    {
                        private $type;

                        /**
                         * @param class-string<T> $type
                         */
                        public function __construct(string $type)
                        {
                            $this->type = $type;
                        }
                    }

                    abstract class Enum {
                        /**
                         * @return EnumSet<static>
                         */
                        public static function all() : EnumSet
                        {
                            return new EnumSet(static::class);
                        }
                    }

                    /**
                     * @extends EnumSet<CustomEnum>
                     */
                    final class CustomEnumSet extends EnumSet {

                        public function __construct()
                        {
                            parent::__construct(CustomEnum::class);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'extendTemplatedClassString' => [
                'code' => '<?php
                    /** @template T1 of object */
                    abstract class ParentClass {
                        /** @var class-string<T1> */
                        protected $c;

                        /** @param class-string<T1> $c */
                        public function __construct(string $c) {
                            $this->c = $c;
                        }

                        /** @return class-string<T1> */
                        abstract public function foo(): string;
                    }

                    /**
                     * @template T2 of object
                     * @extends ParentClass<T2>
                     */
                    class ChildClass extends ParentClass {
                        public function foo(): string {
                            return $this->c;
                        }
                    }',
            ],
            'templateExtendsFewerTemplateParameters' => [
                'code' => '<?php
                    class Real {}

                    class RealE extends Real {}

                    /**
                     * @template TKey as array-key
                     * @template TValue as object
                     */
                    class a {
                        /**
                         * @param TKey $key
                         * @param TValue $real
                         */
                        public function __construct(public int|string $key, public object $real) {}
                        /**
                         * @return TValue
                         */
                        public function ret(): object {
                            return $this->real;
                        }
                    }
                    /**
                     * @template TTKey as array-key
                     * @template TTValue as object
                     *
                     * @extends a<TTKey, TTValue>
                     */
                    class b extends a {
                    }

                    /**
                     * @template TObject as Real
                     *
                     * @extends b<string, TObject>
                     */
                    class c1 extends b {
                        /**
                         * @param TObject $real
                         */
                        public function __construct(object $real) {
                            parent::__construct("", $real);
                        }
                    }

                    /**
                     * @template TObject as Real
                     * @template TOther
                     *
                     * @extends b<string, TObject>
                     */
                    class c2 extends b {
                        /**
                         * @param TOther $other
                         * @param TObject $real
                         */
                        public function __construct($other, object $real) {
                            parent::__construct("", $real);
                        }
                    }

                    /**
                     * @template TOther as object
                     * @template TObject as Real
                     *
                     * @extends b<string, TObject|TOther>
                     */
                    class c3 extends b {
                        /**
                         * @param TOther $other
                         * @param TObject $real
                         */
                        public function __construct(object $other, object $real) {
                            parent::__construct("", $real);
                        }
                    }

                    $a = new a(123, new RealE);
                    $resultA = $a->ret();

                    $b = new b(123, new RealE);
                    $resultB = $b->ret();

                    $c1 = new c1(new RealE);
                    $resultC1 = $c1->ret();

                    $c2 = new c2(false, new RealE);
                    $resultC2 = $c2->ret();


                    class Secondary {}

                    $c3 = new c3(new Secondary, new RealE);
                    $resultC3 = $c3->ret();
                ',
                'assertions' => [
                    '$a' => 'a<int, RealE>',
                    '$resultA' => 'RealE',

                    '$b' => 'b<int, RealE>',
                    '$resultB' => 'RealE',

                    '$c1' => 'c1<RealE>',
                    '$resultC1' => 'RealE',

                    '$c2' => 'c2<RealE, false>',
                    '$resultC2' => 'RealE',

                    '$c3' => 'c3<Secondary, RealE>',
                    '$resultC3' => 'RealE|Secondary',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'selfAsTemplateArgInImplementsRespectsParentBound' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T of Base */
                    interface Holder {}

                    /** @implements Holder<self> */
                    final class ConcreteSelf extends Base implements Holder {}',
            ],
            'staticAsTemplateArgInImplementsRespectsParentBound' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T of Base */
                    interface Holder {}

                    /** @implements Holder<static> */
                    final class ConcreteStatic extends Base implements Holder {}',
            ],
            'selfAsTemplateArgInTemplateImplementsRespectsParentBound' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T of Base */
                    interface Holder {}

                    /** @template-implements Holder<self> */
                    final class ConcreteSelf extends Base implements Holder {}',
            ],
            'selfAsTemplateArgInExtendsRespectsParentBound' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T of Base */
                    abstract class ParentHolder extends Base {}

                    /** @extends ParentHolder<self> */
                    final class ConcreteSelf extends ParentHolder {}',
            ],
            'staticAsTemplateArgInExtendsRespectsParentBound' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T of Base */
                    abstract class ParentHolder extends Base {}

                    /** @extends ParentHolder<static> */
                    final class ConcreteStatic extends ParentHolder {}',
            ],
            'selfAsTemplateArgInTemplateExtendsRespectsParentBound' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T of Base */
                    abstract class ParentHolder extends Base {}

                    /** @template-extends ParentHolder<self> */
                    final class ConcreteSelf extends ParentHolder {}',
            ],
            'selfAsTemplateArgInTraitUseRespectsParentBound' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T of Base */
                    trait HolderTrait {}

                    final class ConcreteSelf extends Base {
                        /** @use HolderTrait<self> */
                        use HolderTrait;
                    }',
            ],
            'staticAsTemplateArgInTraitUseRespectsParentBound' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T of Base */
                    trait HolderTrait {}

                    final class ConcreteStatic extends Base {
                        /** @use HolderTrait<static> */
                        use HolderTrait;
                    }',
            ],
            'nestedStaticInGenericTemplateArgFinalClass' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T */
                    final class Box extends Base {}

                    /** @template T of Base */
                    interface Holder {}

                    /** @implements Holder<Box<static>> */
                    final class FinalNestedStatic extends Base implements Holder {}',
            ],
            'nestedStaticInGenericTemplateArgNonFinalClass' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T */
                    class Box extends Base {}

                    /** @template T of Base */
                    interface Holder {}

                    /** @implements Holder<Box<static>> */
                    class NonFinalNestedStatic extends Base implements Holder {}',
            ],
            'selfInExtendsIsTheExtendingClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @return T */
                        public function get(): mixed { throw new Exception(); }
                    }

                    /** @extends Base<self> */
                    class Child extends Base {}

                    final class GrandChild extends Child {}

                    $a = (new Child())->get();
                    $b = (new GrandChild())->get();',
                'assertions' => [
                    '$a===' => 'Child',
                    '$b===' => 'Child',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'selfInImplementsIsTheImplementingClass' => [
                'code' => '<?php
                    /** @template T */
                    interface Holder {
                        /** @return T */
                        public function get(): mixed;
                    }

                    /** @implements Holder<self> */
                    class Impl implements Holder {
                        public function get(): mixed { return $this; }
                    }

                    final class SubImpl extends Impl {}

                    $a = (new SubImpl())->get();',
                'assertions' => [
                    '$a===' => 'Impl',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nestedSelfInGenericTemplateArg' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T */
                    final class Box extends Base {}

                    /** @template T of Base */
                    interface Holder {}

                    /** @implements Holder<Box<self>> */
                    final class NestedSelf extends Base implements Holder {}',
            ],
            'staticAsTemplateArgInTemplateImplementsRespectsParentBound' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T of Base */
                    interface Holder {}

                    /** @template-implements Holder<static> */
                    final class TemplateImplementsStatic extends Base implements Holder {}',
            ],
            'staticAsTemplateArgInTemplateExtendsRespectsParentBound' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T of Base */
                    abstract class ParentHolder extends Base {}

                    /** @template-extends ParentHolder<static> */
                    final class TemplateExtendsStatic extends ParentHolder {}',
            ],
            'extendsLeavingOutTrailingTemplateWithDefault' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template TModel of object
                     * @template TCount of int|null = null
                     */
                    abstract class Factory {
                        public static function new(): static {
                            throw new Exception();
                        }

                        /** @return TCount */
                        public function count(): mixed {
                            throw new Exception();
                        }

                        /** @return (TCount is null|0|1 ? TModel : list<TModel>) */
                        public function create(): mixed {
                            throw new Exception();
                        }
                    }

                    /** @psalm-immutable */
                    final class User {}

                    /** @extends Factory<User> */
                    final class UserFactory extends Factory {}

                    $factory = new UserFactory();
                    $count = $factory->count();
                    $created = $factory->create();
                    $static_count = UserFactory::new()->count();',
                'assertions' => [
                    '$count===' => 'null',
                    '$created===' => 'User',
                    '$static_count===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatesWithDefaultsBoundWithoutExtendsOrPartially' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template TM of object = stdClass
                     */
                    abstract class Res {
                        /** @return TM */
                        public function m(): object {
                            throw new Exception();
                        }
                    }

                    final class MyRes extends Res {}

                    abstract class MidRes extends Res {}

                    final class LeafRes extends MidRes {}

                    /**
                     * @template TK of array-key
                     * @template TV = string
                     */
                    interface Repo {
                        /** @return TV */
                        public function find(): mixed;
                    }

                    /** @implements Repo<int> */
                    final class IntRepo implements Repo {
                        public function find(): mixed {
                            return "";
                        }
                    }

                    /**
                     * @template T
                     * @template U = list<T>
                     */
                    trait Wraps {
                        /** @return U */
                        public function wrapped(): mixed {
                            throw new Exception();
                        }
                    }

                    final class IntWraps {
                        /** @use Wraps<int> */
                        use Wraps;
                    }

                    $mine = (new MyRes())->m();
                    $leaf = (new LeafRes())->m();
                    $found = (new IntRepo())->find();
                    $wrapped = (new IntWraps())->wrapped();',
                'assertions' => [
                    '$mine===' => 'stdClass',
                    '$leaf===' => 'stdClass',
                    '$found===' => 'string',
                    '$wrapped===' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'implementingWithoutArgumentsKeepsWhatTheInterfaceBinds' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @template T = string
                     * @extends IteratorAggregate<int, Foo>
                     */
                    interface Coll extends IteratorAggregate {}

                    final class FooColl implements Coll {
                        public function getIterator(): ArrayIterator {
                            return new ArrayIterator([new Foo()]);
                        }
                    }

                    foreach (new FooColl() as $key => $foo) {
                        /** @psalm-check-type-exact $key = int */
                        /** @psalm-check-type-exact $foo = Foo */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'implementingWithoutArgumentsKeepsWhatAnInterfaceTwoLevelsUpBinds' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T */
                    interface Reader {
                        /** @return T */
                        public function read(): mixed;
                    }

                    /**
                     * @template T = string
                     * @extends Reader<Foo>
                     */
                    interface Pipe extends Reader {}

                    /** @template T = string */
                    interface LongPipe extends Pipe {}

                    function f(LongPipe $pipe): void {
                        $a = $pipe->read();
                        /** @psalm-check-type-exact $a = Foo */
                    }

                    abstract class C implements LongPipe {}

                    function g(C $c): void {
                        $a = $c->read();
                        /** @psalm-check-type-exact $a = Foo */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'implementingWithoutArgumentsBindsTheParentOfTheInterfaceToItsTemplateDefault' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T */
                    interface Reader {
                        /** @return T */
                        public function read(): mixed;
                    }

                    /**
                     * @template O = string
                     * @extends Reader<O>
                     */
                    interface Pipe extends Reader {}

                    /**
                     * @template O = string
                     * @extends Reader<list<O>>
                     */
                    interface ListPipe extends Reader {}

                    abstract class C implements Pipe {}

                    abstract class D implements ListPipe {}

                    /**
                     * @template O = string
                     * @implements Reader<list<O>>
                     */
                    abstract class ListReader implements Reader {}

                    abstract class E extends ListReader {}

                    function f(C $c, D $d, E $e): void {
                        $a = $c->read();
                        /** @psalm-check-type-exact $a = string */
                        $b = $d->read();
                        /** @psalm-check-type-exact $b = list<string> */
                        $c = $e->read();
                        /** @psalm-check-type-exact $c = list<string> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'implementingWithoutArgumentsInAnAbstractClassBindsItsChildren' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T */
                    interface Reader {
                        /** @return T */
                        public function read(): mixed;
                    }

                    /**
                     * @template T = string
                     * @extends Reader<Foo>
                     */
                    interface Pipe extends Reader {}

                    abstract class Base implements Pipe {}

                    final class Child extends Base {
                        public function read(): mixed {
                            return new Foo();
                        }
                    }

                    $a = (new Child())->read();
                    /** @psalm-check-type-exact $a = Foo */',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'implementingWithoutArgumentsKeepsWhatAnInterfaceWithoutTemplateDefaultBinds' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T */
                    interface Reader {
                        /** @return T */
                        public function read(): mixed;
                    }

                    /**
                     * @template T
                     * @extends Reader<Foo>
                     */
                    interface Pipe extends Reader {}

                    abstract class C implements Pipe {}

                    function f(C $c): void {
                        $a = $c->read();
                        /** @psalm-check-type-exact $a = Foo */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.0',
            ],
            'implementingWithoutArgumentsKeepsWhatTheParentClassBinds' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T */
                    interface Reader {
                        /** @return T */
                        public function read(): mixed;
                    }

                    final class SubFoo extends Foo {}

                    /**
                     * @template T = string
                     * @extends Reader<Foo>
                     */
                    interface Pipe extends Reader {}

                    /** @implements Reader<SubFoo> */
                    abstract class Base implements Reader {}

                    abstract class C extends Base implements Pipe {}

                    function f(C $c): void {
                        $a = $c->read();
                        /** @psalm-check-type-exact $a = SubFoo */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'reNamingParentInterfaceAfterChildOrParentClassKeepsTemplateBindings' => [
                'code' => '<?php
                    class Foo {}

                    /** @template O = string */
                    interface Pipe {
                        /** @return O */
                        public function out(): mixed;
                    }
                    /** @extends Pipe<Foo> */
                    interface FooPipe extends Pipe {}

                    /** @implements Pipe<Foo> */
                    abstract class Written implements Pipe {}

                    abstract class Alone implements FooPipe {}
                    abstract class ChildFirst implements FooPipe, Pipe {}
                    abstract class ParentFirst implements Pipe, FooPipe {}
                    abstract class Inherited extends Written implements Pipe {}
                    interface SubInterface extends FooPipe, Pipe {}

                    function f(
                        Alone $a,
                        ChildFirst $b,
                        ParentFirst $c,
                        Inherited $d,
                        SubInterface $e,
                    ): void {
                        $alone = $a->out();
                        /** @psalm-check-type-exact $alone = Foo */
                        $childFirst = $b->out();
                        /** @psalm-check-type-exact $childFirst = Foo */
                        $parentFirst = $c->out();
                        /** @psalm-check-type-exact $parentFirst = Foo */
                        $inherited = $d->out();
                        /** @psalm-check-type-exact $inherited = Foo */
                        $subInterface = $e->out();
                        /** @psalm-check-type-exact $subInterface = Foo */
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
                'php_version' => '8.0',
            ],
            'reNamingParentInterfaceWithoutDefaultAfterChildKeepsTemplateBindings' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T */
                    interface Reader {
                        /** @return T */
                        public function read(): mixed;
                    }
                    /** @extends Reader<Foo> */
                    interface FooReader extends Reader {}

                    abstract class A implements FooReader, Reader {}

                    function f(A $a): Foo {
                        return $a->read();
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.0',
            ],
            'interfaceBindingAParentImplementedWithoutArgumentsBeforeItWins' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T */
                    interface Reader {
                        /** @return T */
                        public function read(): mixed;
                    }

                    /**
                     * @template T = string
                     * @extends Reader<Foo>
                     */
                    interface Pipe extends Reader {}

                    abstract class C implements Reader, Pipe {}

                    function f(C $c): void {
                        $a = $c->read();
                        /** @psalm-check-type-exact $a = Foo */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.0',
            ],
            'interfaceBindingAParentWinsOverTheTemplateDefaultOfAnotherInterface' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T */
                    interface Reader {
                        /** @return T */
                        public function read(): mixed;
                    }

                    /**
                     * @template O = string
                     * @extends Reader<O>
                     */
                    interface Pipe extends Reader {
                        /** @return O */
                        public function out(): mixed;
                    }

                    /**
                     * @template K = string
                     * @extends Pipe<Foo>
                     */
                    interface FooPipe extends Pipe {}

                    abstract class Both implements Pipe, FooPipe {}

                    abstract class PlainPipe implements Pipe {}

                    abstract class Child extends PlainPipe implements FooPipe {}

                    interface BothPipes extends Pipe, FooPipe {}

                    function f(Both $both, Child $child, BothPipes $pipes): void {
                        $a = [$both->read(), $both->out()];
                        /** @psalm-check-type-exact $a = list{Foo, Foo} */
                        $b = [$child->read(), $child->out()];
                        /** @psalm-check-type-exact $b = list{Foo, Foo} */
                        $c = [$pipes->read(), $pipes->out()];
                        /** @psalm-check-type-exact $c = list{Foo, Foo} */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'interfaceBindingAParentWinsOverAnotherLeavingItsTemplateOut' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T */
                    interface Reader {
                        /** @return T */
                        public function read(): mixed;
                    }

                    /**
                     * @template K
                     * @extends Reader<K>
                     */
                    interface Unbound extends Reader {}

                    /**
                     * @template K = string
                     * @extends Reader<Foo>
                     */
                    interface FooReader extends Reader {}

                    /**
                     * @template K of array
                     * @extends Reader<key-of<K>>
                     */
                    interface KeyReader extends Reader {}

                    /**
                     * @template K of array = array{a: int}
                     * @extends Reader<key-of<K>>
                     */
                    interface DefaultKeyReader extends Reader {}

                    abstract class Both implements Unbound, FooReader {}

                    abstract class KeyBoth implements KeyReader, FooReader {}

                    abstract class DefaultKeyBoth implements DefaultKeyReader, FooReader {}

                    function f(Both $both, KeyBoth $key, DefaultKeyBoth $default_key): void {
                        $a = $both->read();
                        /** @psalm-check-type-exact $a = Foo */
                        $b = $key->read();
                        /** @psalm-check-type-exact $b = Foo */
                        $c = $default_key->read();
                        /** @psalm-check-type-exact $c = Foo */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.0',
            ],
            'extendingWithoutArgumentsInheritsMethodsReturningAGenericStatic' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @template-covariant V
                     */
                    interface Enumerable {
                        /** @return static<int, V> */
                        public function values(): static;
                    }

                    /**
                     * @template K of array-key
                     * @template-covariant V
                     * @implements Enumerable<K, V>
                     */
                    class Collection implements Enumerable {
                        /** @return static<int, V> */
                        public function values(): static {
                            throw new Exception();
                        }
                    }

                    final class Sorted extends Collection {}',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.0',
            ],
            'implementingIteratorAggregateWithoutArgumentsFitsATypedTraversable' => [
                'code' => '<?php
                    final class Agg implements IteratorAggregate {
                        /** @return ArrayIterator<int, string> */
                        public function getIterator(): ArrayIterator {
                            return new ArrayIterator(["a"]);
                        }
                    }

                    /** @param Traversable<int, string> $strings */
                    function takesStrings(Traversable $strings): void {}

                    takesStrings(new Agg());',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
                'php_version' => '8.0',
            ],
            'templateDefaultSyntaxForms' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @psalm-template TA of int = 5
                     * @phpstan-template TB = \'a=b\'
                     * @template-covariant TC of callable(int=): void = callable(int=): void
                     * @template TD of array{x?: int} = array{x?: int} description text after the default
                     */
                    abstract class Forms {
                        /** @return TA */
                        public function a(): int {
                            throw new Exception();
                        }

                        /** @return TB */
                        public function b(): mixed {
                            throw new Exception();
                        }

                        /** @return TC */
                        public function c(): callable {
                            throw new Exception();
                        }

                        /** @return TD */
                        public function d(): array {
                            throw new Exception();
                        }
                    }

                    final class F extends Forms {}

                    $f = new F();
                    $a = $f->a();
                    $b = $f->b();
                    $c = $f->c();
                    $d = $f->d();',
                'assertions' => [
                    '$a===' => '5',
                    '$b===' => '\'a=b\'',
                    '$c===' => 'callable[impure](int=):void',
                    '$d===' => 'array{x?: int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateDefaultWithinBoundNamingEarlierTemplate' => [
                'code' => '<?php
                    /**
                     * @psalm-mutable
                     * @template T of object
                     * @template U of T = T
                     * @template K of array-key = int
                     * @template V of array<K, mixed> = array<K, U>
                     */
                    abstract class Corr {
                        /** @return U */
                        public function u(): object {
                            throw new Exception();
                        }

                        /** @return V */
                        public function v(): array {
                            throw new Exception();
                        }
                    }

                    final class Item {}

                    /** @extends Corr<Item> */
                    final class C extends Corr {}

                    $u = (new C())->u();
                    $v = (new C())->v();',
                'assertions' => [
                    '$u===' => 'Item',
                    '$v===' => 'array<int, Item>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticReturnOnChildOfConstrainedTemplateParent' => [
                'code' => '<?php
                    /** @template T of \\DateTimeInterface */
                    abstract class AbstractSelector
                    {
                        public function limit(int $limit): static { return $this; }
                    }

                    /** @extends AbstractSelector<\\DateTime> */
                    final class Selector extends AbstractSelector {}

                    $s = (new Selector)->limit(10);',
                'assertions' => [
                    '$s===' => 'Selector',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nativeReturnTypeOverridingInheritedTemplateReturn' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Foo
                    {
                        /** @return T|null */
                        abstract public function bar();
                    }

                    /** @extends Foo<string> */
                    class Bar extends Foo
                    {
                        public function bar(): string|null
                        {
                            return null;
                        }
                    }

                    $v = (new Bar())->bar();',
                'assertions' => [
                    '$v===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'untypedOverrideBindsTheConditionalOfTheParentByTheDefaultOfAParamNotPassed' => [
                'code' => '<?php
                    interface AccessResult {}

                    interface Accessible {
                        /**
                         * @param string $operation
                         * @param bool $return_as_object
                         * @return ($return_as_object is true ? AccessResult : bool)
                         */
                        public function access($operation, $return_as_object = false);
                    }

                    abstract class EntityBase implements Accessible {
                        /**
                         * {@inheritdoc}
                         */
                        #[Override]
                        public function access($operation, $return_as_object = false) {
                            return $return_as_object ? new class implements AccessResult {} : true;
                        }
                    }

                    final class Menu extends EntityBase {}

                    function check(Menu $menu, bool $as_object): void {
                        $default = $menu->access("edit");
                        $object = $menu->access("edit", true);
                        $either = $menu->access("edit", $as_object);
                        /** @psalm-check-type-exact $default = bool */
                        /** @psalm-check-type-exact $object = AccessResult */
                        /** @psalm-check-type-exact $either = AccessResult|bool */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'untypedOverrideBindsTheTemplateDefaultOfItsDocumentingMethod' => [
                'code' => '<?php
                    class P {
                        /**
                         * @template T = string
                         * @param list<T> $a
                         * @return T
                         */
                        public function f(array $a = []) {
                            throw new Exception();
                        }
                    }

                    final class C extends P {
                        #[Override]
                        public function f(array $a = []) {
                            throw new Exception();
                        }
                    }

                    $x = (new C())->f();
                    /** @psalm-check-type-exact $x = string */
                    $y = (new C())->f([5]);
                    /** @psalm-check-type-exact $y = 5 */',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'untypedOverrideBindsTheTemplateOfAByReferenceParamOfTheParent' => [
                'code' => '<?php
                    interface Accessor {
                        /**
                         * @template T of object|mixed[]
                         * @param T $objectOrArray
                         */
                        public function setValue(object|array &$objectOrArray, string $path, mixed $value): void;
                    }

                    final class PropertyAccessor implements Accessor {
                        #[Override]
                        public function setValue(object|array &$objectOrArray, string $path, mixed $value): void {}
                    }

                    /** @param array<string, mixed> $data */
                    function write(array $data, PropertyAccessor $accessor): void {
                        $accessor->setValue($data, "x", 1);
                        /** @psalm-check-type-exact $data = array<string, mixed> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'untypedOverrideBindsTheMethodTemplateOfTheParentParamDocblock' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Query {}

                    class Base
                    {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @param Closure(T, Query<T>): void $callback
                         */
                        public function each(string $class, Closure $callback): void {}
                    }

                    final class Box extends Base
                    {
                        public function each($class, $callback): void {}
                    }

                    function takesStdClass(stdClass $_s): void {}

                    /** @param Query<stdClass> $_q */
                    function takesQuery(Query $_q): void {}

                    function f(Box $box): void
                    {
                        $box->each(stdClass::class, function ($item, $query): void {
                            takesStdClass($item);
                            takesQuery($query);
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'untypedStaticOverrideBindsTheMethodTemplateOfTheParentParamDocblock' => [
                'code' => '<?php
                    class Base
                    {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @param Closure(T): void $callback
                         */
                        public static function each(string $class, Closure $callback): void {}
                    }

                    final class Box extends Base
                    {
                        public static function each($class, $callback): void {}
                    }

                    function takesStdClass(stdClass $_s): void {}

                    Box::each(stdClass::class, function ($item): void {
                        takesStdClass($item);
                    });',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'untypedImplementationBindsTheMethodTemplateOfTheInterfaceParamDocblock' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Query {}

                    interface Collection
                    {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @param Closure(T, Query<T>): void $callback
                         */
                        public function each(string $class, Closure $callback): void;
                    }

                    final class Box implements Collection
                    {
                        public function each($class, $callback): void {}
                    }

                    /** @param Query<stdClass> $_q */
                    function takesQuery(Query $_q): void {}

                    function f(Box $box): void
                    {
                        $box->each(stdClass::class, function ($_item, $query): void {
                            takesQuery($query);
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'untypedOverrideBindsTheMethodTemplateBesideTheClassTemplate' => [
                'code' => '<?php
                    /** @template TKey */
                    class Base
                    {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @param Closure(T, TKey): void $callback
                         */
                        public function each(string $class, Closure $callback): void {}
                    }

                    /** @extends Base<int> */
                    final class Box extends Base
                    {
                        public function each($class, $callback): void {}
                    }

                    function takesStdClass(stdClass $_s): void {}

                    function takesInt(int $_i): void {}

                    function f(Box $box): void
                    {
                        $box->each(stdClass::class, function ($item, $key): void {
                            takesStdClass($item);
                            takesInt($key);
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedClassStringOfGenericReturnType' => [
                'code' => '<?php
                    /** @template T */
                    interface Coll {}

                    /** @implements Coll<bool> */
                    final class BoolColl implements Coll {}

                    /** @template T */
                    abstract class Base
                    {
                        /** @return class-string<Coll<T>> */
                        abstract protected function getType(): string;
                    }

                    /** @extends Base<bool> */
                    final class Child extends Base
                    {
                        protected function getType(): string
                        {
                            return BoolColl::class;
                        }
                    }',
            ],
            'implementedClassStringOfGenericReturnType' => [
                'code' => '<?php
                    /** @template T */
                    interface Coll {}

                    /** @implements Coll<bool> */
                    final class BoolColl implements Coll {}

                    /** @template T */
                    abstract class Base
                    {
                        /** @return class-string<Coll<list<T>>> */
                        abstract protected function getType(): string;
                    }

                    /** @extends Base<bool> */
                    final class Child extends Base
                    {
                        /** @return class-string<Coll<list<bool>>> */
                        protected function getType(): string
                        {
                            throw new RuntimeException();
                        }
                    }',
            ],
            'classStringOfGenericReplacedOnCallerSide' => [
                'code' => '<?php
                    /** @template T */
                    interface Coll {}

                    /** @template T */
                    abstract class Base
                    {
                        /** @var class-string<Coll<T>>|null */
                        public $prop = null;

                        /** @return class-string<Coll<T>> */
                        abstract public function getType(): string;

                        /** @return class-string<Coll<list<T>>> */
                        abstract public function nested(): string;
                    }

                    /**
                     * @template T
                     * @param T $_t
                     * @return class-string<Coll<T>>
                     */
                    function f($_t): string
                    {
                        throw new RuntimeException();
                    }

                    /** @return Base<int> */
                    function makeBase(): Base
                    {
                        throw new RuntimeException();
                    }

                    $b = makeBase();
                    $type = $b->getType();
                    $nested = $b->nested();
                    $prop = $b->prop;
                    $fromFunction = f(true);',
                'assertions' => [
                    '$type===' => 'class-string<Coll<int>>',
                    '$nested===' => 'class-string<Coll<list<int>>>',
                    '$prop===' => 'class-string<Coll<int>>|null',
                    '$fromFunction===' => 'class-string<Coll<true>>',
                ],
            ],
            'classStringOfGenericAsExtendsArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @template V */
                    class Base
                    {
                        /** @return V */
                        public function get(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template T of object
                     * @extends Base<class-string<Box<T>>>
                     */
                    final class Cls extends Base {}

                    /** @return Cls<DateTime> */
                    function makeCls(): Cls
                    {
                        throw new RuntimeException();
                    }

                    $l = makeCls()->get();',
                'assertions' => [
                    '$l===' => 'class-string<Box<DateTime>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringWrittenToAPropertyIsTheOneTheSubclassBinds' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T of object */
                    abstract class Base {
                        /** @var class-string<T>|null */
                        protected ?string $model = null;

                        /** @var list<class-string<T>> */
                        protected array $models = [];
                    }

                    /** @extends Base<Foo> */
                    final class Child extends Base {
                        /** @param class-string<Foo> $model */
                        public function set(string $model): void {
                            $this->model = $model;
                            $this->models = [$model];
                        }
                    }',
            ],
            'classStringAssignedToAPropertyInAConstructorTheSubclassInherits' => [
                'code' => '<?php
                    /** @template T of object */
                    abstract class Repository {
                        /** @var class-string<T> */
                        protected string $model;

                        /** @var class-string<T> */
                        protected string $given;

                        /** @param class-string<T> $given */
                        public function __construct(string $given) {
                            $this->given = $given;
                            $this->model = $this->getModel();
                        }

                        /** @return class-string<T> */
                        abstract protected function getModel(): string;
                    }

                    final class Foo {}

                    /** @extends Repository<Foo> */
                    final class FooRepository extends Repository {
                        protected function getModel(): string {
                            return Foo::class;
                        }
                    }',
            ],
            'classStringWrittenToAPropertyBoundToObjectOrAnIntersection' => [
                'code' => '<?php
                    class Foo {}
                    interface Marker {}

                    /** @template T of object */
                    abstract class Base {
                        /** @var class-string<T>|null */
                        protected ?string $model = null;
                    }

                    /** @extends Base<object> */
                    final class AnyChild extends Base {
                        /** @param class-string $model */
                        public function set(string $model): void {
                            $this->model = $model;
                        }
                    }

                    /** @extends Base<Foo&Marker> */
                    final class MarkedChild extends Base {
                        /** @param class-string<Foo&Marker> $model */
                        public function set(string $model): void {
                            $this->model = $model;
                        }
                    }',
            ],
            'classStringParamInheritedByASubclassPassingItsOwnTemplate' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T of object */
                    abstract class Base {
                        /** @var class-string<T>|null */
                        protected ?string $model = null;

                        /** @param class-string<T> $model */
                        public function set(string $model): void {}
                    }

                    /**
                     * @template U of Foo
                     * @extends Base<U>
                     */
                    final class Child extends Base {
                        public function set(string $model): void {
                            $this->model = $model;
                        }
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
            'bareTemplateWrittenForATemplateBoundedByAnotherTemplateIsStillChecked' => [
                'code' => '<?php
                    /** @template E */
                    interface Node {}

                    /** @template N */
                    interface Edge {}

                    /**
                     * @template N of Node<E>
                     * @template E of Edge<N>
                     */
                    abstract class Graph {
                        /** @param Graph<Node<N>, Edge<N>> $graph */
                        public function f(Graph $graph): void {}
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'propertyOfAParentWrittenOnAChildWithoutTypeArgumentsIsCheckedAgainstTheBound' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    abstract class Items {
                        /** @var array<TKey, TValue> */
                        public array $data = [];
                    }

                    /**
                     * @template TItem of DateTimeInterface
                     * @extends Items<string, TItem>
                     */
                    abstract class Collection extends Items {}

                    function write(Collection $collection): void {
                        $collection->data = ["a" => 1];
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:45',
                'error_levels' => [],
            ],
            'templateOfTheClassWrittenOnThisInAPropertyHookIsStillChecked' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var T */
                        public mixed $value {
                            set(mixed $value) {
                                $this->value = 1;
                            }
                        }

                        /** @param T $value */
                        public function __construct(mixed $value) {
                            $this->value = $value;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:48',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'templateOfTheClassWrittenInsideAnArgumentOfATemplateBoundedByAnotherTemplateIsStillChecked' => [
                'code' => '<?php
                    /** @template E */
                    interface Node {}

                    /** @template N */
                    interface Edge {}

                    /** @template T */
                    interface Foo {}

                    /**
                     * @template N of Node<E>
                     * @template E of Edge<N>
                     */
                    abstract class Graph {
                        /** @param Graph<Node<Foo<N>>, Edge<N>> $graph */
                        public function f(Graph $graph): void {}
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'templateOfTheClassWrittenInsideTheBoundOfTheOtherTemplateIsStillChecked' => [
                'code' => '<?php
                    /** @template E */
                    interface Node {}

                    /** @template N */
                    interface Edge {}

                    /** @template T */
                    interface Foo {}

                    /**
                     * @template N of Node<E>
                     * @template E of Edge<N>
                     */
                    abstract class Graph {
                        /** @param Graph<Node<Edge<Foo<E>>>, Edge<Foo<E>>> $graph */
                        public function f(Graph $graph): void {}
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:36 - Extended template param E of',
            ],
            'argumentForAMutuallyBoundedTemplateUnfoldingItsOwnBoundFurtherIsChecked' => [
                'code' => '<?php
                    /** @template E */
                    interface Node {}

                    /** @template N */
                    interface Edge {}

                    /**
                     * @template N of Node<E>
                     * @template E of Edge<N>
                     */
                    abstract class Graph {
                        /** @param Graph<Node<Edge<Node<E>>>, Edge<N>> $graph */
                        public function f(Graph $graph): void {}
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:36 - Extended template param N of',
            ],
            'writtenTypeArgumentsOfTemplatesBoundedByEachOtherAreStillChecked' => [
                'code' => '<?php
                    /** @template E */
                    interface Node {}

                    /** @template N */
                    interface Edge {}

                    /**
                     * @template N of Node<E>
                     * @template E of Edge<N>
                     */
                    abstract class Graph {}

                    /** @param Graph<Node<int>, Edge<string>> $graph */
                    function f(Graph $graph): void {}',
                'error_message' => 'InvalidTemplateParam',
            ],
            'argumentWrittenForAnUnboundedTemplateIsComparedWithTheBoundThatNamesIt' => [
                'code' => '<?php
                    /** @template T */
                    interface AType {}

                    /**
                     * @template T
                     * @template B of AType<T>
                     */
                    final class BType {}

                    /** @param BType<string, AType<int>> $_value */
                    function f(BType $_value): void {}',
                'error_message' => 'expects type AType<string>, type AType<int> given',
            ],
            'intersectionIsNoCoercionWhenOneOfItsPartsIsNone' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @param Countable&iterable[pure]&Box<Dog> $x */
                    function takesPure(object $x): void {}

                    /** @param Countable&iterable[impure]&Box<*> $x */
                    function f(object $x): void {
                        takesPure($x);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'inheritedIntersectionWithATemplateRefusesATypeWithoutItsMembers' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T of object */
                    abstract class Base {
                        /** @param T&Countable $x */
                        abstract public function take($x): void;
                    }

                    /** @extends Base<Foo> */
                    class Child extends Base {
                        public function take($x): void {}
                    }

                    (new Child)->take(new Foo);',
                'error_message' => 'InvalidArgument',
            ],
            'inheritedOffsetOfATemplateOfTheMethodRefusesTheTypeOfAnotherOffset' => [
                'code' => '<?php
                    /** @template T of array<string, scalar> */
                    abstract class Base {
                        /**
                         * @template K of key-of<T>
                         * @param K $k
                         * @param T[K] $v
                         */
                        abstract public function set($k, $v): void;
                    }

                    /** @extends Base<array{a: int, b: string}> */
                    class C extends Base {
                        public function set($k, $v): void {}
                    }

                    (new C)->set("b", 1);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:39',
            ],
            'inheritedConditionalTypeOnATemplatePassedThroughAClassInBetweenRefusesTheOtherBranch' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param (T is int ? int : string) $v */
                        abstract public function set($v): void;
                    }

                    /**
                     * @template U
                     * @extends Base<U>
                     */
                    abstract class Middle extends Base {
                        public function set($v): void {}
                    }

                    /** @extends Middle<int> */
                    class C extends Middle {
                        public function set($v): void {}
                    }

                    (new C)->set("x");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:34',
            ],
            'inheritedPropertyOfAnIntersectionWithATemplateRefusesATypeWithoutItsMembers' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T of object */
                    abstract class Base {
                        /** @var (T&Countable)|null */
                        public $property = null;
                    }

                    /** @extends Base<Foo> */
                    class Child extends Base {}

                    function test(Child $child): void {
                        $child->property = new Foo;
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'newThroughAnInheritedConstructorKeepsTheClassStringBoundOfARenamedTemplate' => [
                'code' => '<?php
                    /** @template T of object */
                    class Ref {
                        /** @param class-string<T> $class */
                        public function __construct(public string $class) {}
                        /** @param class-string<T> $class */
                        public function set(string $class): void {}
                        /** @param T $o */
                        public function put(object $o): void {}
                    }

                    /**
                     * @template U of object
                     * @extends Ref<U>
                     */
                    final class ChildRef extends Ref {}

                    class Foo {}
                    final class Sub extends Foo {}

                    $r = new ChildRef(Sub::class);
                    $r->put(new Foo());',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:29 - Type Foo should be a subtype of Sub',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'parentConstructorInheritedFromAGenericClassOfPhpChecksTheExtendedTypes' => [
                'code' => '<?php
                    /**
                     * @extends ArrayIterator<int, string>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Names extends ArrayIterator {}

                    /** @psalm-capabilities read-props|write-this-props */
                    final class SortedNames extends Names {
                        public function __construct() {
                            parent::__construct([1]);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:49 - Argument 1 of Names::__construct expects array<int, string>|object, but list{1} provided',
            ],
            'parentCallOfAMethodOfATraitChecksTheTypesTheChildGives' => [
                'code' => '<?php
                    final class Model {}

                    /**
                     * @template TValue
                     */
                    trait EnumeratesValues {
                        /** @param TValue|string $key */
                        public function partition($key): void {}
                    }

                    /**
                     * @template TValue
                     */
                    class Coll {
                        /** @use EnumeratesValues<TValue> */
                        use EnumeratesValues;
                    }

                    /**
                     * @template TModel of Model
                     * @extends Coll<TModel>
                     */
                    final class Child extends Coll {
                        #[\Override]
                        public function partition($key): void {
                            parent::partition(new \stdClass());
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:27:47 - Argument 1 of Coll::partition expects (TModel:Child as Model)|string, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'newThroughAnInheritedConstructorKeepsTheClassStringBoundOfARenamedTemplateForAClassString' => [
                'code' => '<?php
                    /** @template T of object */
                    class Ref {
                        /** @param class-string<T> $class */
                        public function __construct(public string $class) {}
                        /** @param class-string<T> $class */
                        public function set(string $class): void {}
                        /** @param T $o */
                        public function put(object $o): void {}
                    }

                    /**
                     * @template U of object
                     * @extends Ref<U>
                     */
                    final class ChildRef extends Ref {}

                    class Foo {}
                    final class Sub extends Foo {}

                    $r = new ChildRef(Sub::class);
                    $r->set(Foo::class);',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:29 - Argument 1 of ChildRef::set expects class-string<Sub>, but parent type Foo::class provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classImplementingADiamondOfInterfacesDoesNotFitTheirParentOfAnotherArgument' => [
                'code' => '<?php
                    /** @template A */
                    interface Brand {}

                    /** @implements Brand<Maybe> */
                    final class MaybeBrand implements Brand {}

                    /**
                     * @template F of Brand
                     * @template-covariant A
                     */
                    interface HK1 {}

                    /**
                     * @template F of Brand
                     * @template-covariant A
                     * @extends HK1<F, A>
                     */
                    interface DefaultFunctor extends HK1 {}

                    /**
                     * @template T of Brand
                     * @template-covariant A
                     * @extends HK1<T, A>
                     */
                    interface DefaultFoldable extends HK1 {}

                    /**
                     * @template T of Brand
                     * @template-covariant A
                     * @extends DefaultFunctor<T, A>
                     * @extends DefaultFoldable<T, A>
                     */
                    interface DefaultTraversable extends DefaultFunctor, DefaultFoldable {}

                    /**
                     * @template A
                     * @implements DefaultTraversable<MaybeBrand, A>
                     */
                    final class Maybe implements DefaultTraversable {}

                    /** @implements Brand<Maybe> */
                    final class OtherBrand implements Brand {}

                    /** @param HK1<OtherBrand, string> $_ */
                    function foo(HK1 $_): void {}

                    /** @var Maybe<string> $maybe */
                    $maybe = new Maybe();

                    foo($maybe);',
                'error_message' => 'InvalidArgument',
            ],
            'implementingWithoutArgumentsChecksWhatTheInterfaceBinds' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T */
                    interface Reader {
                        /** @return T */
                        public function read(): mixed;
                    }

                    /**
                     * @template T = string
                     * @extends Reader<Foo>
                     */
                    interface Pipe extends Reader {}

                    abstract class C implements Pipe {}

                    function f(C $c): int {
                        return abs($c->read());
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedConstructorBindsATemplateGivenInsideAnExtendedTypeOfACallback' => [
                'code' => '<?php
                    /** @template A */
                    class Handler {
                        /** @param Closure(A): void $callback */
                        public function __construct(private Closure $callback) {}

                        /** @param A $x */
                        public function handle(mixed $x): void { ($this->callback)($x); }
                    }

                    /**
                     * @template T
                     * @extends Handler<list<T>>
                     */
                    final class ListHandler extends Handler {}

                    /** @param Closure(list<int>): void $callback */
                    function f(Closure $callback): void {
                        (new ListHandler($callback))->handle(["not an int"]);
                    }',
                'error_message' => 'IncompatibleTypeParameters',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'receiverBoundInsideAnExtendedTypeRejectsAnArgumentOfAnotherTypeForAMethodOfTheParent' => [
                'code' => '<?php
                    /** @template A */
                    class Holder {
                        /** @param A $value */
                        public function __construct(public mixed $value) {}

                        /** @param A $value */
                        public function set(mixed $value): void { $this->value = $value; }
                    }

                    /**
                     * @template T
                     * @extends Holder<list<T>>
                     */
                    final class ListHolder extends Holder {}

                    /** @param ListHolder<int> $h */
                    function f(ListHolder $h): void {
                        $h->set(["a"]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:33',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedConstructorChecksTheConstraintOfATemplateGivenInsideAnExtendedType' => [
                'code' => '<?php
                    /** @template A */
                    class Holder {
                        /** @param A $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T of object
                     * @extends Holder<list<T>>
                     */
                    final class ObjectList extends Holder {}

                    /** @param list<int> $ints */
                    function f(array $ints): void {
                        new ObjectList($ints);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:40 - Argument 1 of'
                    . ' ObjectList::__construct expects list<object>, but list<int> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'traitMethodImplementingATemplatedInterfaceMethodWithAnotherType' => [
                'code' => '<?php
                    /** @template T */
                    interface Setter {
                        /** @param T $value */
                        public function set(mixed $value): void;
                    }

                    trait SetsString {
                        /** @param string $value */
                        public function set(mixed $value): void {}
                    }

                    /** @implements Setter<int> */
                    final class Node implements Setter {
                        use SetsString;
                    }',
                'error_message' => 'ImplementedParamTypeMismatch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'traitMethodImplementingATemplatedInterfaceMethodWithAnotherBound' => [
                'code' => '<?php
                    /** @template T */
                    interface Setter {
                        /**
                         * @template V of T
                         * @param V $value
                         */
                        public function set($value): void;
                    }

                    /** @template T */
                    trait Sets {
                        /**
                         * @template V of T
                         * @param V $value
                         */
                        public function set($value): void {}
                    }

                    /** @implements Setter<int> */
                    final class Node implements Setter {
                        /** @use Sets<string> */
                        use Sets;
                    }',
                'error_message' => 'ImplementedParamTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:45 - Argument 1 of Sets::set has wrong type \'string\', expecting \'int\' as defined by Setter::set',
            ],
            'templatedTraitMethodBoundedByTheValueAtAnOffsetOfItsTemplate' => [
                'code' => '<?php
                    interface StringSetter {
                        /** @param string $value */
                        public function set($value): void;
                    }

                    /** @template T */
                    trait Sets {
                        /**
                         * @template A of array{id: int}
                         * @template V of A["id"]
                         * @param V $value
                         */
                        public function set($value): void {}
                    }

                    final class Node implements StringSetter {
                        /** @use Sets<bool> */
                        use Sets;
                    }',
                'error_message' => 'ImplementedParamTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:45 - Argument 1 of Sets::set has wrong type \'int\', expecting \'string\' as defined by StringSetter::set',
            ],
            'overrideTakesOneOfTheValuesAtAnOffsetOfATemplateOfTheMethod' => [
                'code' => '<?php
                    /** @template TArray of array */
                    interface Store {
                        /**
                         * @template K of key-of<TArray>
                         * @param K $offset
                         * @param TArray[K] $value
                         */
                        public function set($offset, $value): void;
                    }

                    /** @implements Store<array{id: string, n: int}> */
                    final class Narrows implements Store {
                        /**
                         * @param "id"|"n" $offset
                         * @param string $value
                         */
                        public function set($offset, $value): void {}
                    }',
                'error_message' => 'MoreSpecificImplementedParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:54 - Argument 2 of Narrows::set has the more specific type \'string\', expecting \'int|string\' as defined by Store::set',
            ],
            'overrideTakesAnArrayButNotTheOneAtAnOffsetOfATemplateOfTheMethod' => [
                'code' => '<?php
                    interface Setter {
                        /**
                         * @template A of array{id: array<int, string>}
                         * @param A["id"]|array<string, int> $value
                         */
                        public function set($value): void;
                    }

                    final class Narrows implements Setter {
                        /** @param array<string, int> $value */
                        public function set($value): void {}
                    }',
                'error_message' => 'MoreSpecificImplementedParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:45 - Argument 1 of Narrows::set has the more specific type \'array<string, int>\', expecting \'array<int|string, int|string>\' as defined by Setter::set',
            ],
            'overrideTakesTheValueAtAnOffsetOfATemplateBoundedByOneOfTheClass' => [
                'code' => '<?php
                    interface IntSetter {
                        /** @param int $value */
                        public function set($value): void;
                    }

                    /** @template TArray of array{id: int} */
                    final class Node implements IntSetter {
                        /**
                         * @template A of TArray
                         * @param A["id"] $value
                         */
                        public function set($value): void {}
                    }',
                'error_message' => 'MoreSpecificImplementedParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:45 - Argument 1 of Node::set has the more specific type \'TArray[\'id\']\', expecting \'int\' as defined by IntSetter::set',
            ],
            'extendsTagWithoutClass' => [
                'code' => '<?php
                    /** @template T */
                    class A {}

                    /** @extends */
                    final class B extends A {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21 - Extended class cannot be empty in docblock for B',
            ],
            'implementsTagWithoutClass' => [
                'code' => '<?php
                    /** @template T */
                    interface I {}

                    /** @implements */
                    final class C implements I {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21 - Implemented class cannot be empty in docblock for C',
            ],
            'invalidYieldType' => [
                'code' => '<?php
                    /** @psalm-yield int| */
                    final class Read {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:33',
            ],
            'useTagWithoutClass' => [
                'code' => '<?php
                    /** @template T */
                    trait T1 {}

                    final class C {
                        /** @use */
                        use T1;
                    }',
                'error_message' => 'Used class cannot be empty in docblock for C',
            ],
            'extendsTagNamingAnotherClass' => [
                'code' => '<?php
                    /** @template T */
                    class A {}

                    /** @template T */
                    final class Other {}

                    /** @extends Other<int> */
                    final class B extends A {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:21 - @template-extends must include the name of an extended class, got Other',
            ],
            'implementsTagNamingAnotherInterface' => [
                'code' => '<?php
                    /** @template T */
                    interface I {}

                    /** @template T */
                    interface J {}

                    /** @implements J<int> */
                    final class C implements I {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:21 - @template-implements must include the name of an implemented interface, got J',
            ],
            'implementsTagNamingAnotherInterfaceWithoutTypeArguments' => [
                'code' => '<?php
                    interface I {}

                    interface J {}

                    /** @implements J */
                    final class C implements I {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:21 - @template-implements must include the name of an implemented interface, got J',
            ],
            'useTagNamingAnotherTrait' => [
                'code' => '<?php
                    /** @template T */
                    trait T1 {}

                    /** @template T */
                    trait T2 {}

                    final class C {
                        /** @use T2<int> */
                        use T1;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:25 - @template-use must include the name of a used trait, got T2',
            ],
            'useTagNamingAnotherTraitWithoutTypeArguments' => [
                'code' => '<?php
                    /** @template T */
                    trait T1 {}

                    trait T2 {}

                    final class C {
                        /** @use T2 */
                        use T1;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25 - @template-use must include the name of a used trait, got T2',
            ],
            'extendsTagNamingAnotherClassWithoutTypeArguments' => [
                'code' => '<?php
                    /** @template T */
                    class P {}

                    final class Q {}

                    /** @extends Q */
                    final class C extends P {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:21 - @template-extends must include the name of an extended class, got Q',
            ],
            'templatedMethodOfAMiddleParentDoesNotImplementTheInterfaceOfTheChildWithAnotherType' => [
                'code' => '<?php
                    /** @template T of object */
                    interface DomainRepository
                    {
                        /** @return T */
                        public function oneOfId(string $id): object;
                    }

                    class Foo {}
                    class Bar {}

                    /** @template-extends DomainRepository<Foo> */
                    interface FooRepositoryInterface extends DomainRepository {}

                    /** @template B of object */
                    abstract class BaseRepository
                    {
                        /** @return B */
                        public function oneOfId(string $id): object
                        {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template C of object
                     * @template-extends BaseRepository<C>
                     */
                    abstract class MidRepository extends BaseRepository {}

                    /** @template-extends MidRepository<Bar> */
                    class BarRepository extends MidRepository implements FooRepositoryInterface {}',
                'error_message' => 'ImplementedReturnTypeMismatch',
            ],
            'templatedParentMethodWithAParamDoesNotImplementTheInterfaceOfTheChildWithAnotherType' => [
                'code' => '<?php
                    /** @template T of object */
                    interface DomainRepository
                    {
                        /** @param T $entity */
                        public function add(object $entity): void;
                    }

                    class Foo {}
                    class Bar {}

                    /** @template-extends DomainRepository<Foo> */
                    interface FooRepositoryInterface extends DomainRepository {}

                    /** @template B of object */
                    abstract class BaseRepository
                    {
                        /** @param B $entity */
                        public function add(object $entity): void {}
                    }

                    /** @template-extends BaseRepository<Bar> */
                    final class BadRepository extends BaseRepository implements FooRepositoryInterface {}',
                'error_message' => 'ImplementedParamTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:52 - Argument 1 of BaseRepository::add has wrong type',
            ],
            'templatedParentMethodDoesNotImplementTheInterfaceOfTheChildWithAnotherType' => [
                'code' => '<?php
                    /** @template T of object */
                    interface DomainRepository
                    {
                        /** @return T */
                        public function oneOfId(string $id): object;
                    }

                    class Foo {}
                    class Bar {}

                    /** @template-extends DomainRepository<Foo> */
                    interface FooRepositoryInterface extends DomainRepository {}

                    /** @template-extends DomainRepository<Bar> */
                    interface BarRepositoryInterface extends DomainRepository {}

                    /** @template B of object */
                    abstract class BaseRepository
                    {
                        /** @return B */
                        public function oneOfId(string $id): object
                        {
                            throw new Exception();
                        }
                    }

                    /** @template-extends BaseRepository<Bar> */
                    class BarRepository extends BaseRepository implements FooRepositoryInterface {}',
                'error_message' => 'ImplementedReturnTypeMismatch',
            ],
            'parentMethodThroughAGenericClassInBetweenChecksTheTemplatesOfTheChild' => [
                'code' => '<?php
                    class Model {}

                    /** @template TModel of Model */
                    final class Builder {}

                    /**
                     * @template TRel of Model
                     * @template TDecl of Model
                     */
                    abstract class Relation {
                        /**
                         * @param Builder<TRel> $query
                         * @param Builder<TDecl> $parent
                         */
                        public function __construct(Builder $query, Builder $parent) {
                            $this->set($query, $parent);
                        }

                        /**
                         * @param Builder<TRel> $query
                         * @param Builder<TDecl> $parent
                         * @return Builder<TDecl>
                         */
                        public function set(Builder $query, Builder $parent): Builder {
                            echo $query::class;
                            return $parent;
                        }
                    }
                    /**
                     * @template TDecl of Model
                     * @template TRel of Model
                     * @extends Relation<TRel, TDecl>
                     */
                    class Swapped extends Relation {}

                    /**
                     * @template TFirst of Model
                     * @template TSecond of Model
                     * @extends Swapped<TFirst, TSecond>
                     */
                    final class OtherNames extends Swapped {
                        /**
                         * @param Builder<TFirst> $first
                         * @return Builder<TFirst>
                         */
                        public function wrong(Builder $first): Builder {
                            return parent::set($first, $first);
                        }
                    }',
                'error_message' => 'expects Builder<TSecond:OtherNames as Model>, but Builder<TFirst:OtherNames as Model> provided',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'parentMethodThroughAGenericClassInBetweenChecksTheGenericIntersectionOfTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    final class Builder {}

                    /** @template T of object */
                    abstract class Base {
                        /** @param Builder<T> $builder */
                        final public function set(Builder $builder): void { echo $builder::class; }
                    }

                    /**
                     * @template U of object
                     * @extends Base<U&Box<U>>
                     */
                    class Middle extends Base {}

                    /**
                     * @template V of object
                     * @extends Middle<V>
                     */
                    final class Child extends Middle {
                        /** @param Builder<V> $builder */
                        public function call(Builder $builder): void {
                            parent::set($builder);
                        }
                    }',
                'error_message' => 'expects Builder<(V:Child as object)&Box<V:Child as object>>, but parent type Builder<V:Child as object> provided',
            ],
            'thisMethodThroughAGenericClassInBetweenChecksTheGenericIntersectionOfTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    final class Builder {}

                    /** @template T of object */
                    abstract class Base {
                        /** @var Builder<T>|null */
                        public ?Builder $builder = null;

                        /** @param Builder<T> $builder */
                        final public function set(Builder $builder): void { echo $builder::class; }

                        /** @return Builder<T> */
                        final public function get(): Builder { /** @var Builder<T> */ return new Builder(); }
                    }

                    /**
                     * @template U of object
                     * @template W
                     * @extends Base<U&Box<U>&Countable>
                     */
                    abstract class Middle extends Base {}

                    /**
                     * @template V of object
                     * @extends Middle<V, int>
                     */
                    abstract class Child extends Middle {
                        /** @param Builder<V&Box<string>&Countable> $builder */
                        public function wrong(Builder $builder): void {
                            $this->set($builder);
                        }
                    }',
                'error_message' => 'expects Builder<(V:Child as object)&Box<V:Child as object>&Countable',
            ],
            'parentMethodOfATraitChecksTheGenericIntersectionOfTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @template T */
                    final class Builder {}

                    /** @template T of object */
                    trait Holder {
                        /** @return Builder<T> */
                        final public function get(): Builder { /** @var Builder<T> */ return new Builder(); }

                        /** @param Builder<T> $builder */
                        final public function set(Builder $builder): void { echo $builder::class; }
                    }

                    /** @template U of object */
                    abstract class Middle {
                        /** @use Holder<U&Box<U>> */
                        use Holder;
                    }

                    /**
                     * @template V of object
                     * @extends Middle<V>
                     */
                    final class Child extends Middle {
                        /** @param Builder<V> $builder */
                        public function call(Builder $builder): void {
                            parent::set($builder);
                        }
                    }',
                'error_message' => 'expects Builder<(V:Child as object)&Box<V:Child as object>>, but parent type Builder<V:Child as object> provided',
            ],
            'untypedOverrideChecksTheClosureAgainstTheBoundMethodTemplate' => [
                'code' => '<?php
                    class Base
                    {
                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @param Closure(T): void $callback
                         */
                        public function each(string $class, Closure $callback): void {}
                    }

                    final class Box extends Base
                    {
                        public function each($class, $callback): void {}
                    }

                    function f(Box $box): void
                    {
                        $box->each(stdClass::class, function (int $_i): void {});
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:53 - Argument 2 of Box::each expects Closure[impure](stdClass):void',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectWithoutTypeParamsOfAnotherModelIsNotABaseFactoryOfTheCustomer' => [
                'code' => <<<'PHP'
                    <?php
                    class Model {}
                    final class Customer extends Model {}
                    final class Mechanic extends Model {}

                    /** @template TModel of Model */
                    abstract class BaseFactory
                    {
                        final public function __construct() {}

                        public static function new(): static
                        {
                            return new static();
                        }

                        /**
                         * @template TRelated of Model
                         * @param BaseFactory<TRelated> $factory
                         */
                        public function for(BaseFactory $factory): void {}
                    }

                    /**
                     * @template TModel of Model
                     * @extends BaseFactory<TModel>
                     */
                    abstract class Factory extends BaseFactory
                    {
                        /**
                         * @template TRelated of Model
                         * @param BaseFactory<TRelated> $factory
                         */
                        #[\Override]
                        public function for(BaseFactory $factory): void {}
                    }

                    /** @extends Factory<Customer> */
                    final class CustomerFactory extends Factory {}

                    /**
                     * @template TMechanic of Mechanic
                     * @extends Factory<TMechanic>
                     */
                    final class MechanicFactory extends Factory {}

                    /** @param BaseFactory<Customer> $factory */
                    function takesCustomerFactory(BaseFactory $factory): void {}

                    function test(): void
                    {
                        takesCustomerFactory(MechanicFactory::new());
                    }
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => ['UnsafeGenericInstantiation'],
                'php_version' => '8.3',
            ],
            'classAssertedOfAGenericInterfaceOfFunctionTemplatesIsTheClassWithTheirTypeArguments' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @implements Arrayable<TKey, TValue>
                     */
                    final class Collection implements Arrayable {}

                    function takesInt(int $_i): void {}

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param Arrayable<TKey, TValue> $items
                     */
                    function g(Arrayable $items): void {
                        assert($items instanceof Collection);
                        takesInt($items);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:24:34 - Argument 1 of'
                    . ' takesInt expects int, but Collection<TKey:fn-g as array-key, TValue:fn-g as mixed> provided',
            ],
            'extendsFillsThePartialGenericInAGeneratedDefault' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template A
                     * @template B of string = "pivot"
                     */
                    final class Rel {}

                    /**
                     * @psalm-immutable
                     * @template X
                     * @template Y = Rel<int>
                     */
                    final class Outer {}

                    /**
                     * @psalm-mutable
                     * @template T
                     */
                    abstract class Base {
                        /** @return T */
                        abstract public function get(): mixed;
                    }

                    /** @extends Base<Outer<int>> */
                    final class Partial extends Base {
                        /** @return Outer<int, Rel<int, "other">> */
                        public function get(): mixed {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
                'php_version' => '8.0',
            ],
            'extendsFillsThePartialGenericInAGeneratedDefaultOfAProperty' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template A
                     * @template B of string = "w"
                     */
                    final class Wrap {}

                    /**
                     * @psalm-immutable
                     * @template TModel
                     * @template TNext = Wrap<TModel>
                     */
                    final class Rel {}

                    /**
                     * @psalm-mutable
                     * @template T
                     */
                    abstract class Base {
                        /** @var T|null */
                        public mixed $p = null;
                    }

                    /**
                     * @psalm-mutable
                     * @extends Base<Rel<int>>
                     */
                    final class Part extends Base {}

                    /** @param Rel<int, Wrap<int, "x">> $bad */
                    function f(Part $p, Rel $bad): void {
                        $p->p = $bad;
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'php_version' => '8.0',
            ],
            'implementsFillsThePartialGenericInAGeneratedDefault' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     * @template A
                     * @template B of string = "w"
                     */
                    final class Wrap {}

                    /**
                     * @psalm-immutable
                     * @template TModel
                     * @template TNext = Wrap<TModel>
                     */
                    final class Rel {}

                    /** @template T */
                    interface I {
                        /** @param T $t */
                        public function set(mixed $t): void;
                    }

                    /** @implements I<Rel<int>> */
                    final class Impl implements I {
                        /** @param Rel<int, Wrap<int, "x">> $t */
                        public function set(mixed $t): void {}
                    }',
                'error_message' => 'ImplementedParamTypeMismatch',
                'php_version' => '8.0',
            ],
            'extendsWithUnfulfilledNonTemplate' => [
                'code' => '<?php
                    namespace A;

                    /**
                     * @template T
                     */
                    abstract class Container
                    {
                        /**
                         * @return T
                         */
                        public abstract function getItem();
                    }

                    class Foo
                    {
                    }

                    class Bar
                    {
                    }

                    /**
                     * @template-extends Container<Bar>
                     */
                    class BarContainer extends Container
                    {
                        /**
                         * @return Foo
                         */
                        public function getItem()
                        {
                            return new Foo();
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:29:36 - The inherited return type \'A\Bar\' for',
            ],
            'extendTemplateAndDoesNotOverrideWithWrongArg' => [
                'code' => '<?php
                    /**
                     * @template T as array-key
                     */
                    abstract class User
                    {
                        /**
                         * @var T
                         */
                        private $id;
                        /**
                         * @param T $id
                         */
                        public function __construct($id)
                        {
                            $this->id = $id;
                        }
                        /**
                         * @return T
                         */
                        public function getID()
                        {
                            return $this->id;
                        }
                    }

                    /**
                     * @template-extends User<int>
                     */
                    class AppUser extends User {}

                    $au = new AppUser("string");',
                'error_message' => 'InvalidArgument',
            ],
            'extendsTwiceDifferentNameBrokenChain' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    class Container
                    {
                        /**
                         * @var T1
                         */
                        private $v;
                        /**
                         * @param T1 $v
                         */
                        public function __construct($v)
                        {
                            $this->v = $v;
                        }
                        /**
                         * @return T1
                         */
                        public function getValue()
                        {
                            return $this->v;
                        }
                    }

                    /**
                     * @template T2
                     */
                    class ChildContainer extends Container {}

                    /**
                     * @template T3
                     * @template-extends ChildContainer<T3>
                     */
                    class GrandChildContainer extends ChildContainer {}

                    $fc = new GrandChildContainer(5);
                    $a = $fc->getValue();',
                'error_message' => 'MixedAssignment',
            ],
            'extendsTwiceSameNameBrokenChain' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Container
                    {
                        /**
                         * @var T
                         */
                        private $v;
                        /**
                         * @param T $v
                         */
                        public function __construct($v)
                        {
                            $this->v = $v;
                        }
                        /**
                         * @return T
                         */
                        public function getValue()
                        {
                            return $this->v;
                        }
                    }

                    /**
                     * @template T
                     */
                    class ChildContainer extends Container {}

                    /**
                     * @template T
                     * @template-extends ChildContainer<T>
                     */
                    class GrandChildContainer extends ChildContainer {}

                    $fc = new GrandChildContainer(5);
                    $a = $fc->getValue();',
                'error_message' => 'MixedAssignment',
            ],
            'extendsTwiceSameNameLastDoesNotExtend' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    class Container
                    {
                        /**
                         * @var T1
                         */
                        private $v;

                        /**
                         * @param T1 $v
                         */
                        public function __construct($v)
                        {
                            $this->v = $v;
                        }

                        /**
                         * @return T1
                         */
                        public function getValue()
                        {
                            return $this->v;
                        }
                    }

                    /**
                     * @template T2
                     * @template-extends Container<T2>
                     */
                    class ChildContainer extends Container {}

                    class GrandChildContainer extends ChildContainer {}

                    $fc = new GrandChildContainer(5);
                    $a = $fc->getValue();',
                'error_message' => 'MixedAssignment',
            ],
            'mismatchingTypesAfterExtends' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}

                    /**
                     * @implements IteratorAggregate<int, Foo>
                     */
                    class SomeIterator implements IteratorAggregate
                    {
                        /**
                         * @return Traversable<int, Bar>
                         */
                        public function getIterator()
                        {
                            yield new Bar;
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
            ],
            'mismatchingTypesAfterExtendsInherit' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}

                    /**
                     * @implements IteratorAggregate<int, Foo>
                     */
                    class SomeIterator implements IteratorAggregate
                    {
                        public function getIterator()
                        {
                            yield new Bar;
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'mixedTypeArgumentOfAChildIsNoTypeArgumentOfTheParent' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /**
                     * @template T
                     * @extends Box<T>
                     */
                    interface ChildBox extends Box {}

                    /** @param Box<string> $box */
                    function takesBoxOfString(Box $box): void {}

                    /** @param ChildBox<mixed> $box */
                    function f(ChildBox $box): void {
                        takesBoxOfString($box);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:42 - '
                    . 'Argument 1 of takesBoxOfString expects Box<string>, but parent type ChildBox<mixed> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'badTemplateExtends' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class A {
                        /** @var T */
                        public $t;

                        /** @param T $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template TT
                     * @template-extends A<Z>
                     */
                    class B extends A {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'badTemplateExtendsInt' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class A {
                        /** @var T */
                        public $t;

                        /** @param T $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template TT
                     * @template-extends int
                     */
                    class B extends A {}',
                'error_message' => 'InvalidDocblock',
            ],
            'badTemplateExtendsBadFormat' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class A {
                        /** @var T */
                        public $t;

                        /** @param T $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template TT
                     * @template-extends A< >
                     */
                    class B extends A {}',
                'error_message' => 'InvalidDocblock',
            ],
            'badTemplateImplementsShouldBeExtends' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class A {
                        /** @var T */
                        public $t;

                        /** @param T $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template TT
                     * @template-implements A<int>
                     */
                    class B extends A {}',
                'error_message' => 'InvalidDocblock',
            ],
            'badTemplateImplements' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface I {
                        /** @param T $t */
                        public function __construct($t);
                    }

                    /**
                     * @template TT
                     * @template-implements I<Z>
                     */
                    class B implements I {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'badTemplateImplementsInt' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface I {
                        /** @param T $t */
                        public function __construct($t);
                    }

                    /**
                     * @template TT
                     * @template-implements int
                     */
                    class B implements I {}',
                'error_message' => 'InvalidDocblock',
            ],
            'badTemplateImplementsBadFormat' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface I {
                        /** @param T $t */
                        public function __construct($t);
                    }

                    /**
                     * @template TT
                     * @template-implements I< >
                     */
                    class B implements I {}',
                'error_message' => 'InvalidDocblock',
            ],
            'badTemplateExtendsShouldBeImplements' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface I {
                        /** @param T $t */
                        public function __construct($t);
                    }

                    /**
                     * @template TT
                     * @template-extends I<string>
                     */
                    class B implements I {}',
                'error_message' => 'InvalidDocblock',
            ],
            'templateExtendsWithoutAllParams' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template V
                     * @template U
                     */
                    class A {}

                    /**
                     * @extends A<int>
                     */
                    class CC extends A {}',
                'error_message' => 'MissingTemplateParam',
            ],
            'templateImplementsWithoutAllParams' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template V
                     * @template U
                     */
                    interface I {}

                    /**
                     * @implements I<int>
                     */
                    class CC implements I {}',
                'error_message' => 'MissingTemplateParam',
            ],
            'extendsFillingATemplateBoundByStaticWithANonFinalClassItself' => [
                'code' => '<?php
                    /** @template T of static */
                    abstract class SB {
                        /** @return T */
                        abstract public function get();
                    }

                    /** @extends SB<NonFinal> */
                    class NonFinal extends SB {
                        public function get() { return $this; }
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:27 - Extended template param T expects type NonFinal&static, type NonFinal given',
            ],
            'extendsFillingATemplateBoundByStaticWithAnotherClass' => [
                'code' => '<?php
                    /** @template T of static */
                    abstract class SB {
                        /** @return T */
                        abstract public function get();
                    }

                    /** @extends SB<Child> */
                    final class Child extends SB {
                        public function get() { return $this; }
                    }

                    /** @extends SB<Child> */
                    final class Sibling extends SB {
                        public function get() { return new Child(); }
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:33 - Extended template param T expects type Sibling, type Child given',
            ],
            'extendsTemplateButLikeBadly' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     */
                    class Base {
                        /** @param T $_o */
                        public function __construct($_o) {}
                        /**
                         * @return T
                         * @psalm-suppress InvalidReturnType
                         */
                        public function t() {}
                    }

                    /** @template-extends Base<int> */
                    class SpecializedByInheritance extends Base {}',
                'error_message' => 'InvalidTemplateParam',
            ],
            'templateBoundedByItselfIsEnforcedInExtends' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    class Version implements Comparable {}

                    /** @implements Comparable<Version> */
                    final class Other implements Comparable {}

                    /** @template T of Comparable<T> */
                    abstract class Repository {}

                    /** @extends Repository<Other> */
                    final class OtherRepository extends Repository {}',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:33 - Extended template param T expects type Comparable<Other>, type Other given',
            ],
            'templateBoundedByAnIndexedAccessOfAnotherIsEnforcedInExtends' => [
                'code' => '<?php
                    /**
                     * @template TArr of array<string, int>
                     * @template TVal of TArr["x"]
                     */
                    abstract class Base {}

                    /** @extends Base<array{x: int}, string> */
                    final class Child extends Base {}',
                'error_message' => 'Extended template param TVal expects type int, type string given',
            ],
            'templateBoundedByItselfIsEnforcedInParams' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    class Version implements Comparable {}

                    /** @implements Comparable<Version> */
                    final class Other implements Comparable {}

                    /** @template T of Comparable<T> */
                    abstract class Repository {}

                    /** @param Repository<Other> $repository */
                    function f(Repository $repository): void {}',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:32 - Extended template param T of Repository<Other> expects type Comparable<Other>, type Other given',
            ],
            'selfAsTemplateArgInImplementsStillEnforcesBoundWhenViolated' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T of Base */
                    interface Holder {}

                    /** @implements Holder<self> */
                    final class NotABase implements Holder {}',
                'error_message' => 'InvalidTemplateParam',
            ],
            'selfAsTemplateArgInTraitUseStillEnforcesBoundWhenViolated' => [
                'code' => '<?php
                    abstract class Base {}

                    /** @template T of Base */
                    trait HolderTrait {}

                    final class NotABase {
                        /** @use HolderTrait<self> */
                        use HolderTrait;
                    }',
                'error_message' => 'InvalidTemplateParam',
            ],
            'doInheritParamTemplatedTypeSameName' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface I {
                      /**
                       * @param T $t
                       */
                      public function add($t) : void;
                    }

                    /**
                     * @template T
                     * @template-implements I<T>
                     */
                    class C implements I {
                      /** @var array<T> */
                      private $t;

                      /**
                       * @param array<T> $t
                       */
                      public function __construct(array $t) {
                        $this->t = $t;
                      }

                      /**
                       * @inheritdoc
                       */
                      public function add($t) : void {
                        $this->t[] = $t;
                      }
                    }

                    /** @param C<string> $c */
                    function foo(C $c) : void {
                        $c->add(new stdClass);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'doInheritParamTemplatedTypeDifferentTemplateNames' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    interface I {
                      /**
                       * @param T1 $t
                       */
                      public function add($t) : void;
                    }

                    /**
                     * @template T2
                     * @template-implements I<T2>
                     */
                    class C implements I {
                      /** @var array<T2> */
                      private $t;

                      /**
                       * @param array<T2> $t
                       */
                      public function __construct(array $t) {
                        $this->t = $t;
                      }

                      /**
                       * @inheritdoc
                       */
                      public function add($t) : void {
                        $this->t[] = $t;
                      }
                    }

                    /** @param C<string> $c */
                    function foo(C $c) : void {
                        $c->add(new stdClass);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'invalidArgumentForInheritedImplementedInterfaceMethodParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface I1 {
                        /** @param T $t */
                        public function takeT($t) : void;
                    }

                    /**
                     * @template T as array-key
                     * @template-extends I1<T>
                     */
                    interface I2 extends I1 {}

                    /**
                     * @template T as array-key
                     * @template-implements I2<T>
                     */
                    class C implements I2 {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                        public function takeT($t) : void {}
                    }

                    /** @param C<string> $c */
                    function bar(C $c) : void {
                        $c->takeT(new stdClass);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'implementsAndExtendsWithoutTemplate' => [
                'code' => '<?php
                    /**
                     * @template E
                     */
                    interface Collection
                    {
                        /**
                         * @return array<E>
                         */
                        function toArray();
                    }

                    /**
                     * @implements Collection<int>
                     */
                    class IntCollection implements Collection
                    {
                        function toArray() {
                            return ["foo"];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'implementsAndExtendsWithTemplateReturningInvalid' => [
                'code' => '<?php
                    /**
                     * @template TReal
                     */
                    interface Collection
                    {
                        /**
                         * @return array<TReal>
                         */
                        function toArray();
                    }

                    /**
                     * @template TDummy
                     * @implements Collection<int>
                     */
                    class IntCollection implements Collection
                    {
                        /** @param TDummy $t */
                        public function __construct($t) {

                        }

                        public function toArray() {
                            return ["foo"];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'implementsChildClassWithNonExtendedTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Base {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }

                        /**
                         * @param T $x
                         * @return T
                         */
                        function example($x) {
                            return $x;
                        }
                    }

                    class Child extends Base {
                        function example($x) {
                            return $x;
                        }
                    }

                    /** @param Child $c */
                    function bar(Child $c) : void {
                        ord($c->example("boris"));
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:31:29 - Argument 1 of ord cannot be mixed, expecting string',
            ],
            'preventWiderParentType' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    abstract class Stringer {
                        /**
                         * @param T $t
                         */
                        public function getString($t, object $o = null) : string {
                            return "hello";
                        }
                    }

                    class A {}

                    /**
                     * @template-extends Stringer<A>
                     */
                    class AStringer extends Stringer {
                        public function getString($t, object $o = null) : string {
                            if ($o) {
                                return parent::getString($o);
                            }

                            return "a";
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'invalidExtendsAnnotation' => [
                'code' => '<?php
                    /**
                    * @template-extends
                    */
                    class Foo extends DateTimeImmutable {}',
                'error_message' => 'InvalidDocblock',
            ],
            'invalidReturnParamType' => [
                'code' => '<?php
                    /**
                     * @template L
                     * @template R
                     */
                    interface Either {}

                    /**
                     * @template L
                     * @template-implements Either<L,mixed>
                     */
                    class Left implements Either {
                        /** @param L $value */
                        public function __construct($value) { }
                    }

                    class A {}
                    class B {}

                    /** @return Either<A,B> */
                    function result(): Either {
                        return new Left(new B());
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'preventExtendingWithTemplatedClassWithExplicitTypeGiven' => [
                'code' => '<?php
                    /**
                     * @template T1
                     */
                    class Foo {
                        /** @var T1 */
                        public $t;

                        /** @param T1 $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template T2
                     */
                    class Bar {
                        /** @var T2 */
                        public $t;

                        /** @param T2 $t */
                        public function __construct($t) {
                            $this->t = $t;
                        }
                    }

                    /**
                     * @template T3
                     * @extends Bar<Foo<T3>>
                     */
                    class BarOfFoo extends Bar {
                        /** @param T3 $t */
                        public function __construct($t) {
                            parent::__construct(new Foo($t));
                        }
                    }

                    /**
                     * @template T4
                     * @param T4 $t
                     * @return Bar<Foo<T4>>
                     */
                    function baz($t) {
                        return new BarOfFoo("hello");
                    }',
                'error_message' => 'IncompatibleTypeParameters',
            ],
            'noCrashForTooManyTemplateParams' => [
                'code' => '<?php
                    interface InterfaceA {}

                    class ImplemX implements InterfaceA {}

                    interface DoStuff {
                        public function stuff(InterfaceA $object): void;
                    }

                    /**
                     * @implements DoStuff<ImplemX>
                     */
                    class DoStuffX implements DoStuff {
                        public function stuff(InterfaceA $object): void {}
                    }

                    final class Foo {
                        /**
                         * @template A of InterfaceA
                         * @psalm-param DoStuff<A> $stuff
                         */
                        public function __construct(DoStuff $stuff) {}
                    }

                    new Foo(new DoStuffX());',
                'error_message' => 'TooManyTemplateParams',
            ],
            'concreteDefinesSignatureTypesDifferent' => [
                'code' => '<?php
                    interface IView {}

                    class ConcreteView implements IView {}
                    class OtherConcreteView implements IView {}

                    /**
                     * @template-covariant TView as IView
                     */
                    interface IViewCreator {
                        /** @return TView */
                        public function view() : IView;
                    }

                    /**
                     * @template-covariant TView as IView
                     * @implements IViewCreator<TView>
                     */
                    abstract class AbstractViewCreator implements IViewCreator {
                        public function view() : IView {
                            return $this->doView();
                        }

                        /** @return TView */
                        abstract protected function doView();
                    }

                    /**
                     * @extends AbstractViewCreator<ConcreteView>
                     */
                    class ConcreteViewerCreator extends AbstractViewCreator {
                        protected function doView() {
                            return new OtherConcreteView;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'preventExplicitMethodClassTemplateReturn' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     */
                    interface I
                    {
                        /**
                         * @return class-string<T>
                         */
                        public function m(): string;
                    }

                    /**
                     * @template T2 of object
                     * @template-implements I<T2>
                     */
                    class C implements I
                    {
                        /** @var T2 */
                        private object $o;

                        /** @param T2 $o */
                        public function __construct(object $o) {
                            $this->o = $o;
                        }

                        /**
                         * @return class-string<T2>
                         */
                        public function m(): string {
                            return static::class;
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'preventImplicitMethodClassTemplateReturn' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     */
                    interface I
                    {
                        /**
                         * @return class-string<T>
                         */
                        public function m(): string;
                    }

                    /**
                     * @template T2 of object
                     * @template-implements I<T2>
                     */
                    class C implements I
                    {
                        /** @var T2 */
                        private object $o;

                        /** @param T2 $o */
                        public function __construct(object $o) {
                            $this->o = $o;
                        }

                        public function m(): string {
                            return static::class;
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'preventBadOverrideWhenVerifyingNonFinalChildReturnType' => [
                'code' => '<?php
                    /**
                     * @template T of Enum
                     */
                    class EnumSet
                    {
                        /**
                         * @var class-string<T>
                         */
                        private $type;

                        /**
                         * @param class-string<T> $type
                         */
                        public function __construct(string $type)
                        {
                            $this->type = $type;
                        }
                    }

                    abstract class Enum {
                        /**
                         * @return EnumSet<static>
                         */
                        public static function all()
                        {
                            return new EnumSet(static::class);
                        }
                    }

                    /**
                     * @extends EnumSet<CustomEnum>
                     */
                    final class CustomEnumSet extends EnumSet {
                        public function __construct()
                        {
                            parent::__construct(CustomEnum::class);
                        }
                    }

                    class CustomEnum extends Enum
                    {
                        /**
                         * @return CustomEnumSet
                         */
                        public static function all()
                        {
                            return new CustomEnumSet();
                        }
                    }',
                'error_message' => 'LessSpecificImplementedReturnType',
            ],
            'preventBadLocallyDefinedDocblockWhenVerifyingChildReturnType' => [
                'code' => '<?php
                    /**
                     * @template T of Enum
                     */
                    class EnumSet
                    {
                        /**
                         * @var class-string<T>
                         */
                        private $type;

                        /**
                         * @param class-string<T> $type
                         */
                        public function __construct(string $type)
                        {
                            $this->type = $type;
                        }
                    }

                    abstract class Enum {
                        /**
                         * @return EnumSet<static>
                         */
                        public static function all()
                        {
                            return new EnumSet(static::class);
                        }
                    }

                    /**
                     * @extends EnumSet<CustomEnum>
                     */
                    final class CustomEnumSet extends EnumSet {
                        public function __construct()
                        {
                            parent::__construct(CustomEnum::class);
                        }
                    }

                    class CustomEnum extends Enum
                    {
                        /**
                         * @return EnumSet<static>
                         */
                        public static function all()
                        {
                            return new CustomEnumSet();
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'detectIssueInDoublyInheritedMethod' => [
                'code' => '<?php
                    class Foo {}
                    class FooChild extends Foo {}

                    /**
                     * @template T0
                     */
                    interface A {
                        /**
                         * @template U
                         * @param callable(T0): U $func
                         * @return U
                         */
                        function test(callable $func);
                    }

                    /**
                     * @template T1
                     * @template-extends A<T1>
                     */
                    interface B extends A {}

                    /**
                     * @template T2
                     * @template-extends B<T2>
                     */
                    interface C extends B {}

                    /**
                     * @param C<Foo> $c
                     */
                    function second(C $c) : void {
                        $f = function (FooChild $foo) : FooChild { return $foo; };
                        $c->test($f);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'templateExtendsSameNameWithStaticCallUnsafeTemplatedExtended' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class Container {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        private function __construct($t) {
                            $this->t = $t;
                        }

                        /**
                         * @template U
                         * @param U $t
                         * @return static<U>
                         */
                        public static function getContainer($t) {
                            return new static($t);
                        }

                        /**
                         * @return T
                         */
                        public function getValue()
                        {
                            return $this->t;
                        }
                    }

                    /**
                     * @template T as object
                     * @template-extends Container<T>
                     */
                    class ObjectContainer extends Container {}',
                'error_message' => 'InvalidTemplateParam',
            ],
            'templateExtendsSameNameWithStaticCallUnsafeMissingExtendedParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class Container {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        private function __construct($t) {
                            $this->t = $t;
                        }

                        /**
                         * @template U
                         * @param U $t
                         * @return static<U>
                         */
                        public static function getContainer($t) {
                            return new static($t);
                        }

                        /**
                         * @return T
                         */
                        public function getValue()
                        {
                            return $this->t;
                        }
                    }

                    /**
                     * @template-extends Container<object>
                     */
                    class ObjectContainer extends Container {}',
                'error_message' => 'MissingTemplateParam',
            ],
            'templateExtendsSameNameWithStaticCallNoExtendsParams' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class Container {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        private function __construct($t) {
                            $this->t = $t;
                        }

                        /**
                         * @template U
                         * @param U $t
                         * @return static<U>
                         */
                        public static function getContainer($t) {
                            return new static($t);
                        }

                        /**
                         * @return T
                         */
                        public function getValue()
                        {
                            return $this->t;
                        }
                    }

                    class ObjectContainer extends Container {}',
                'error_message' => 'MissingTemplateParam',
            ],
            'templateExtendsSameNameWithStaticCallUnsafeTooManyTemplatedExtended' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class Container {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        private function __construct($t) {
                            $this->t = $t;
                        }

                        /**
                         * @template U
                         * @param U $t
                         * @return static<U>
                         */
                        public static function getContainer($t) {
                            return new static($t);
                        }

                        /**
                         * @return T
                         */
                        public function getValue()
                        {
                            return $this->t;
                        }
                    }

                    /**
                     * @template T1
                     * @template T2
                     * @template-extends Container<T1>
                     */
                    class ObjectContainer extends Container {}',
                'error_message' => 'TooManyTemplateParams',
            ],
            'templateExtendsSameNameWithStaticCallUnsafeInstantiationParameterised' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     */
                    class Container {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        private function __construct($t) {
                            $this->t = $t;
                        }

                        /**
                         * @template U
                         * @param U $t
                         * @return static<U>
                         */
                        public static function getContainer($t) {
                            return new static($t);
                        }

                        /**
                         * @return T
                         */
                        public function getValue()
                        {
                            return $this->t;
                        }
                    }',
                'error_message' => 'UnsafeGenericInstantiation',
            ],
            'newStaticWithStaticNestedInTheReturnType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     */
                    class Container {
                        /** @param T $t */
                        public function __construct($t) {}

                        /**
                         * @param mixed $t
                         * @return list<static>
                         */
                        public static function many($t): array {
                            return [new static($t)];
                        }
                    }',
                'error_message' => 'UnsafeGenericInstantiation',
            ],
            'newStaticWithStaticInTheBoundOfAValueOfReturnType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     */
                    class Container {
                        /** @param T $t */
                        public function __construct($t) {}

                        /**
                         * @template U of array<int, static>
                         * @param U $u
                         * @return value-of<U>
                         */
                        public static function first(array $u) {
                            new static(1);
                            return $u[0];
                        }
                    }',
                'error_message' => 'UnsafeGenericInstantiation',
            ],
            'templateExtendsSameNameWithStaticCallUnsafeInstantiationNoParameters' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-consistent-constructor
                     */
                    class Container {
                        /** @var T */
                        private $t;

                        /** @param T $t */
                        private function __construct($t) {
                            $this->t = $t;
                        }

                        /**
                         * @template U
                         * @param U $t
                         * @return static
                         */
                        public static function getContainer($t) {
                            return new static($t);
                        }

                        /**
                         * @return T
                         */
                        public function getValue()
                        {
                            return $this->t;
                        }
                    }',
                'error_message' => 'UnsafeGenericInstantiation',
            ],
            'extendsWithoutParamsLeavingOutTemplateWithoutDefault' => [
                'code' => '<?php
                    /**
                     * @template TA
                     * @template TB = int
                     */
                    abstract class Two {}

                    final class NoArgs extends Two {}',
                'error_message' => 'NoArgs has missing template params when extending Two, expecting at least 1',
            ],
            'extendsWithoutParamsLeavingOutTemplateBeforeAPurityTemplate' => [
                'code' => '<?php
                    /**
                     * @template TA
                     * @psalm-purity-template C(pure) <= io
                     */
                    abstract class Box {}

                    final class NoArgs extends Box {}',
                'error_message' => 'NoArgs has missing template params when extending Box, expecting 1',
            ],
            'extendsLeavingOutTemplateWithoutDefaultAfterOneWithDefault' => [
                'code' => '<?php
                    /**
                     * @template TA = int
                     * @template TB
                     */
                    abstract class Two {}

                    /** @extends Two<string> */
                    final class OneArg extends Two {}',
                'error_message' => 'OneArg has missing template params when extending Two, expecting 2',
            ],
            'inheritedClassStringOfGenericReturnTypeWithWrongClass' => [
                'code' => '<?php
                    /** @template T */
                    interface Coll {}

                    /** @implements Coll<int> */
                    final class IntColl implements Coll {}

                    /** @template T */
                    abstract class Base
                    {
                        /** @return class-string<Coll<T>> */
                        abstract protected function getType(): string;
                    }

                    /** @extends Base<bool> */
                    final class Child extends Base
                    {
                        protected function getType(): string
                        {
                            return IntColl::class;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:36'
                    . " - The inferred type 'IntColl::class' does not match the declared return type"
                    . " 'class-string<Coll<bool>>' for Child::getType",
            ],
            'anotherClassStringWrittenToAPropertyTheSubclassBinds' => [
                'code' => '<?php
                    final class Foo {}
                    final class Other {}

                    /** @template T of object */
                    abstract class Base {
                        /** @var class-string<T>|null */
                        protected ?string $model = null;
                    }

                    /** @extends Base<Foo> */
                    final class Child extends Base {
                        public function set(): void {
                            $this->model = Other::class;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:44'
                    . " - \$this->model with declared type 'class-string<Foo>|null' cannot be assigned",
            ],
            'implementedClassStringOfGenericReturnTypeMismatch' => [
                'code' => '<?php
                    /** @template T */
                    interface Coll {}

                    /** @template T */
                    abstract class Base
                    {
                        /** @return class-string<Coll<T>> */
                        abstract protected function getType(): string;
                    }

                    /** @extends Base<bool> */
                    final class Child extends Base
                    {
                        /** @return class-string<Coll<int>> */
                        protected function getType(): string
                        {
                            throw new RuntimeException();
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:37'
                    . " - The inherited return type 'class-string<Coll<bool>>' for Base::getType",
            ],
            'composedParentArgumentOfAPropertyIsInvariant' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template TModel of object
                     * @extends Base<Box<TModel>>
                     */
                    final class Composed extends Base {}

                    /** @param Box<object> $box */
                    function takesBox(Box $box): void {}

                    /** @param Composed<stdClass> $composed */
                    function f(Composed $composed): void {
                        takesBox($composed->value);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:34 - Argument 1 of takesBox expects Box<object>, but Box<stdClass> provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nonGenericChildBindsItsGenericParentToTheTypeItExtendsOnItsCallables' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function set(mixed $value): void {}
                    }

                    /** @extends Base<string> */
                    final class Child extends Base {}

                    /** @param callable(int): void $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Child $child): void {
                        takesCallback([$child, "set"]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:39 - Argument 1 of takesCallback expects callable[impure](int):void, but callable[impure](string):void provided',
            ],
            'bareGenericClassKeepsItsOwnTemplatesOnItsCallables' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function set(mixed $value): void {}

                        public function f(self $base): void {
                            takesCallback([$base, "set"]);
                        }
                    }

                    /** @param callable(int): void $callback */
                    function takesCallback(callable $callback): void {}',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:43 - Argument 1 of takesCallback expects callable[impure](int):void, but callable[impure](T:Base as mixed):void provided',
            ],
            'nonGenericChildBindsTheIntersectionMemberThatHasTheMethodToItsArguments' => [
                'code' => '<?php
                    interface Marker {}

                    /** @template T */
                    interface Sink {
                        /** @param T $value */
                        public function set(mixed $value): void;
                    }

                    /** @extends Sink<string> */
                    interface TextSink extends Sink {}

                    /** @param callable(int): void $callback */
                    function takesCallback(callable $callback): void {}

                    /** @param Marker&TextSink $m */
                    function f(Marker $m): void {
                        takesCallback([$m, "set"]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:39 - Argument 1 of takesCallback expects callable[impure](int):void, but callable[impure](string):void provided',
            ],
            'nonGenericChildBindsItsGenericParentToTheTypeItExtendsOnItsInvokableCallable' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base {
                        /** @param T $value */
                        public function __invoke(mixed $value): void {}
                    }

                    /** @extends Base<string> */
                    final class Child extends Base {}

                    /** @param callable(int): void $callback */
                    function takesCallback(callable $callback): void {}

                    function f(Child $child): void {
                        takesCallback($child);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:39 - Argument 1 of takesCallback expects callable[impure](int):void, but callable[impure](string):void provided',
            ],
            'intersectionOfAGenericMemberAndTheOneThatHasTheMethodBindsTheLatter' => [
                'code' => '<?php
                    /** @template M */
                    interface Tag {}

                    /** @template T */
                    interface Sink {
                        /** @param T $value */
                        public function set(mixed $value): void;
                    }

                    /** @extends Sink<string> */
                    interface TextSink extends Sink {}

                    /** @param callable(int): void $callback */
                    function takesCallback(callable $callback): void {}

                    /** @param Tag<bool>&TextSink $m */
                    function f(Tag $m): void {
                        takesCallback([$m, "set"]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:39 - Argument 1 of takesCallback expects callable[impure](int):void, but callable[impure](string):void provided',
            ],
        ];
    }
}
