<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;
use Psalm\Type\Atomic\TLiteralString;

use function array_column;
use function array_map;
use function basename;
use function mb_internal_encoding;
use function sort;

use const DIRECTORY_SEPARATOR;

final class ReturnTypeTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testVoidParameterType(): void
    {
        // PHP-Parser rejects void parameters before Psalm analyzes the body.
        $this->testInvalidCode('<?php function f(void $p): void {}', 'ParseError');
    }

    public function testAVariableLeftWithoutValueByADeadAssignmentKeepsTheEndOfTheBodyReachable(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return never */
                function boom() {
                    throw new Exception();
                }

                function f(int $x): int {
                    if (is_string($x)) {
                        $y = $x;
                    }
                    if (rand(0, 1)) {
                        return 1;
                    }
                }

                function g(): int {
                    try {
                        $z = boom();
                    } catch (Exception $e) {}
                    if (rand(0, 1)) {
                        return 1;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $types = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type');
        sort($types);

        self::assertSame(
            ['InvalidReturnType', 'InvalidReturnType', 'NoValue', 'NoValue', 'TypeDoesNotContainType'],
            $types,
        );
    }

    public function testStringableReturnedForANativeStringUnderStrictTypes(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                declare(strict_types=1);

                final class S {
                    public function __toString(): string {
                        return "s";
                    }
                }

                function f(S $s): string {
                    return $s;
                }

                final class A {
                    public function __toString(): string {
                        return new S();
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $types = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type');
        sort($types);

        self::assertSame(
            ['InvalidReturnStatement', 'InvalidReturnStatement', 'InvalidReturnType', 'InvalidToString'],
            $types,
        );
    }

    public function testStringReturnTypesShowTheTypeArgumentsOfANewObject(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $code = '
            /** @template T */
            final class Box {
                /** @param T $item */
                public function __construct(public mixed $item) {}
            }

            /** @template T */
            final class Str {
                /** @param T $item */
                public function __construct(public mixed $item) {}
                public function __toString(): string { return "a"; }
            }

            function str(): string { return new Str(1); }

            final class ReturnsABox {
                public function __toString(): string { return new Box(1); }
            }

            final class ReturnsAStr {
                public function __toString(): string { return new Str(1); }
            }';
        $messages = [];

        foreach (['weak.php' => '<?php', 'strict.php' => '<?php declare(strict_types=1);'] as $file_name => $open_tag) {
            $file_path = self::$src_dir_path . $file_name;
            $this->addFile($file_path, $open_tag . ' namespace ' . basename($file_name, '.php') . ';' . $code);
            $this->analyzeFile($file_path, new Context());
            $messages[$file_name] = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message');
        }

        self::assertContains(
            'The declared return type for weak\str expects \'string\', \'weak\Str<1>\' provided with a __toString method',
            $messages['weak.php'],
        );
        self::assertContains(
            '__toString methods must return a string, weak\Box<1> returned',
            $messages['weak.php'],
        );
        self::assertContains(
            'The declared return type for weak\ReturnsAStr::__toString expects string, \'weak\Str<1>\' provided with'
                . ' a __toString method',
            $messages['weak.php'],
        );
        self::assertContains(
            '__toString methods must return a string, strict\Str<1> returned',
            $messages['strict.php'],
        );
    }

    public function testMixedValueNextToAMixedOneWithACheckedKeyIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array<mixed> $timers */
                function stop(array $timers): array {
                    if (isset($timers["a"]["start"])) {
                        $timers["a"]["time"] = 1;
                    }

                    return $timers["a"];
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'MixedReturnStatement') {
                $messages[] = $issue->message;
            }
        }

        self::assertSame(['Possibly-mixed return value'], $messages);
    }

    public function testPartlyMixedValueWithoutACheckedKeyIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param array<mixed> $a */
                function f(array $a): array {
                    return $a["x"] ?? [];
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'MixedReturnStatement') {
                $messages[] = $issue->message;
            }
        }

        self::assertSame(['Possibly-mixed return value'], $messages);
    }

    public function testParamOfAConditionalReturnTypeIsNotMoreSpecificThanTheDeclaredType(): void
    {
        $config = $this->project_analyzer->getConfig();
        $config->throw_exception = false;
        $config->restrict_return_types = true;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @param list<int> $values
                 * @return ($values is non-empty-list ? non-empty-list<int> : list<int>)
                 */
                function fill(array $values): array {
                    if (rand(0, 1)) {
                        return $values;
                    }

                    return [1, 2];
                }

                /**
                 * @param list<int> $values
                 * @return ($values is non-empty-list ? array<int> : array<string>)
                 */
                function wider(array $values): array {
                    return $values;
                }

                /**
                 * @param int|string $x
                 * @return ($x is int ? array{int|string, int} : array{int|string, int})
                 */
                function narrowed($x): array {
                    $original = $x;
                    if (is_int($x)) {
                        return [$original, $x];
                    }
                    exit;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [['LessSpecificReturnType', 16]],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testUnicodeEscapeOfADocblockStringLiteralIsNotTheInternalEncoding(): void
    {
        $encoding = mb_internal_encoding();
        mb_internal_encoding('ISO-8859-1');

        try {
            $type = Type::parseString('"\u{e9}\u{1F600}"');
        } finally {
            mb_internal_encoding($encoding);
        }

        $atomic = $type->getSingleAtomic();

        self::assertInstanceOf(TLiteralString::class, $atomic);
        self::assertSame("\u{e9}\u{1F600}", $atomic->value);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'methodOfAClassThatExtendsATemplateWithNeverMayReturn' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     */
                    abstract class Option
                    {
                        /**
                         * @template TElse
                         * @param callable(): TElse $else
                         * @return TElse|TValue
                         */
                        abstract public function getOr(callable $else);
                    }

                    /**
                     * @template-extends Option<never>
                     */
                    final class None extends Option
                    {
                        public function getOr(callable $else)
                        {
                            return $else();
                        }
                    }',
            ],
            'genericArrayAndAClassConstantShapeWithAClassStringKeyInAParamDocblock' => [
                'code' => '<?php
                    final class Foo {}

                    final class Shapes {
                        public const U = [Foo::class => 1];
                    }

                    /** @param array<class-string, int>&Shapes::U $a */
                    function f(array $a): void {
                        /** @psalm-check-type-exact $a = array{Foo::class: 1, ...<class-string, int>} */;
                    }

                    /** @param array<string, int>&Shapes::U $b */
                    function g(array $b): void {
                        /** @psalm-check-type-exact $b = array{Foo::class: 1, ...<string, int>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'genericArrayAndAShapeWithAClassConstantValueInAParamDocblock' => [
                'code' => '<?php
                    final class A {
                        public const K = 3;

                        /** @param array<string, int>&array{k: self::K} $a */
                        public function a(array $a): void {
                            echo $a["k"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'genericArrayAndAShapeWithAValueOfEnumInAParamDocblock' => [
                'code' => '<?php
                    enum Suit: string {
                        case H = "h";
                    }

                    /** @param array<string, string>&array{s: value-of<Suit>} $b */
                    function b(array $b): void {
                        echo $b["s"];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'genericArrayAndAShapeWithAClassStringKeyInAParamDocblock' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param array<class-string, int>&array{Foo::class: int} $c */
                    function c(array $c): void {
                        echo $c[Foo::class];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nonEmptyGenericArrayAndAShapeThatMayBeEmptyInAParamDocblock' => [
                'code' => '<?php
                    /** @param non-empty-array<string, int>&array{a?: int} $d */
                    function d(array $d): void {
                        echo count($d);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'genericArrayAndAShapeInAParamDocblockAreIntersectedByKeysAndValues' => [
                'code' => '<?php
                    /** @param array<string, int>&array{id: int} $a */
                    function f(array $a): void {
                        /** @psalm-check-type-exact $a = array{id: int, ...<string, int>} */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'selfDocblockForStaticSignatureOfAFinalClass' => [
                'code' => '<?php
                    abstract class AB {
                        abstract public function ret(): static;
                    }

                    final class Impl extends AB {
                        /** @return self */
                        public function ret(): static {
                            return $this;
                        }
                    }',
            ],
            'returnTypeIsInheritedWhenTheImplementationDocumentsOnlyItsParams' => [
                'code' => '<?php
                    interface Node {}
                    final class Leaf implements Node {}
                    final class Message {}

                    /** @template T of Node */
                    interface Handler {
                        /**
                         * @param T $node
                         * @return list<Message>
                         */
                        public function handle(Node $node): array;
                    }

                    /** @implements Handler<Leaf> */
                    final class LeafHandler implements Handler {
                        /** @param Leaf $node */
                        #[Override]
                        public function handle(Node $node): array {
                            return [new Message()];
                        }
                    }

                    $messages = (new LeafHandler())->handle(new Leaf());',
                'assertions' => [
                    '$messages===' => 'list<Message>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'returnTypeWithATemplateOfTheOverriddenMethodIsNotInheritedByAMethodDocumentingItsParams' => [
                'code' => '<?php
                    class P {
                        /**
                         * @template T
                         * @param T $x
                         * @return list<T>
                         */
                        public function f($x): array {
                            return [$x];
                        }
                    }

                    final class C extends P {
                        /** @param int $x */
                        #[Override]
                        public function f($x): array {
                            return [$x];
                        }
                    }

                    $d = (new C())->f(3);',
                'assertions' => [
                    '$d===' => 'array<array-key, mixed>',
                ],
                'ignored_issues' => ['LessSpecificImplementedReturnType', 'MoreSpecificImplementedParamType'],
                'php_version' => '8.3',
            ],
            'returnTypeWithATemplateOfTheOverriddenMethodMeetsTheTemplateOfTheOverridingMethod' => [
                'code' => '<?php
                    class P {
                        /**
                         * @template T
                         * @param T $x
                         * @return list<T>
                         */
                        public function f($x): array {
                            return [$x];
                        }
                    }

                    final class C extends P {
                        /**
                         * @template U of int
                         * @param U $x
                         */
                        #[Override]
                        public function f($x): array {
                            return [$x];
                        }
                    }

                    $d = (new C())->f(3);',
                'assertions' => [
                    '$d===' => 'array<array-key, mixed>',
                ],
                'ignored_issues' => ['LessSpecificImplementedReturnType', 'MoreSpecificImplementedParamType'],
                'php_version' => '8.3',
            ],
            'nativeReturnTypeOfTheMethodIsKeptWhenTheOverriddenOneDocumentsOnlyItsParams' => [
                'code' => '<?php
                    interface Console {
                        /** @param positive-int $n */
                        public function times(int $n): self;
                        /** @param positive-int $n */
                        public function twice(int $n): self;
                    }

                    trait HasTimes {
                        /** @param positive-int $n */
                        public function times(int $n): static {
                            return $this;
                        }

                        /** @param positive-int $n */
                        public function twice(int $n): static {
                            return $this->times($n);
                        }
                    }

                    final class GenericConsole implements Console {
                        use HasTimes;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute'],
                'php_version' => '8.3',
            ],
            'nativeReturnTypeOfTheMethodIsKeptWhenTheOverriddenClassMethodDocumentsOnlyItsParams' => [
                'code' => '<?php
                    class Console {
                        /** @param positive-int $n */
                        public function times(int $n): self {
                            return $this;
                        }

                        /** @param positive-int $n */
                        public function twice(int $n): self {
                            return $this;
                        }
                    }

                    trait HasTimes {
                        /** @param positive-int $n */
                        public function times(int $n): static {
                            return $this;
                        }

                        /** @param positive-int $n */
                        public function twice(int $n): static {
                            return $this->times($n);
                        }
                    }

                    final class GenericConsole extends Console {
                        use HasTimes;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute'],
                'php_version' => '8.3',
            ],
            'returnTypeIsInheritedFromTwoInterfacesThatDocumentTheSameOne' => [
                'code' => '<?php
                    interface InstanceHandler {
                        /** @return class-string */
                        public function getClass(): string;
                    }

                    interface StaticHandler {
                        /** @return class-string */
                        public function getClass(): string;
                    }

                    final class Handler implements InstanceHandler, StaticHandler {
                        #[Override]
                        public function getClass(): string {
                            return Handler::class;
                        }
                    }

                    $class = (new Handler())->getClass();',
                'assertions' => [
                    '$class===' => 'class-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'returnTypeIsInheritedFromTheMostDerivedInterfaceNamingItsParentInAnotherCase' => [
                'code' => '<?php
                    interface Base {
                        /** @return list<int> */
                        public function all(): array;
                    }
                    interface Narrow extends base {
                        /** @return non-empty-list<int> */
                        public function all(): array;
                    }
                    final class Both implements Base, Narrow {
                        public function all(): array { return [1]; }
                    }

                    $all = (new Both())->all();',
                'assertions' => [
                    '$all===' => 'non-empty-list<int>',
                ],
                'ignored_issues' => ['InvalidClass'],
            ],
            'returnTypeIsInheritedFromTwoGenericInterfacesResolvingToTheSameOne' => [
                'code' => '<?php
                    /** @template T */
                    interface First {
                        /** @return T */
                        public function get(): mixed;
                    }

                    /** @template T */
                    interface Second {
                        /** @return T */
                        public function get(): mixed;
                    }

                    /**
                     * @implements First<int>
                     * @implements Second<int>
                     */
                    final class IntHolder implements First, Second {
                        #[Override]
                        public function get(): mixed {
                            return 1;
                        }
                    }

                    /**
                     * @template U
                     * @implements First<U>
                     * @implements Second<U>
                     */
                    final class Holder implements First, Second {
                        /** @param U $value */
                        public function __construct(private mixed $value) {}

                        #[Override]
                        public function get(): mixed {
                            return $this->value;
                        }
                    }

                    $int = (new IntHolder())->get();
                    $string = (new Holder("a"))->get();',
                'assertions' => [
                    '$int===' => 'int',
                    '$string===' => '\'a\'',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'doWhileBodyAlwaysReturning' => [
                'code' => '<?php
                    function f(int $i): string {
                        do {
                            if ($i > 0) {
                                return "a";
                            }
                            return "b";
                        } while (false);
                    }',
            ],
            'doWhileBodyAlwaysThrowing' => [
                'code' => '<?php
                    function f(): string {
                        do {
                            throw new Exception();
                        } while (false);
                    }',
            ],
            'nestedDoWhileBodiesAlwaysReturning' => [
                'code' => '<?php
                    function f(): string {
                        do {
                            do {
                                return "a";
                            } while (false);
                        } while (false);
                    }',
            ],
            'foreachOverANonEmptyLiteralArrayAlwaysReturning' => [
                'code' => '<?php
                    function f(): string {
                        foreach ([1, 2] as $_x) {
                            return "a";
                        }
                    }',
            ],
            'foreachOverANonEmptyArrayAlwaysReturning' => [
                'code' => '<?php
                    /** @param non-empty-array<string, int> $a */
                    function f(array $a): int {
                        foreach ($a as $x) {
                            return $x;
                        }
                    }',
            ],
            'forThatIsAlwaysEnteredAlwaysReturning' => [
                'code' => '<?php
                    function f(): int {
                        for ($i = 0; $i < 3; $i++) {
                            return $i;
                        }
                    }',
            ],
            'whileThatIsAlwaysEnteredAlwaysReturning' => [
                'code' => '<?php
                    function f(): int {
                        $i = 0;
                        while ($i < 3) {
                            return $i;
                        }
                    }',
            ],
            'doWhileBodyAlwaysReturningAfterALoopThatContinues' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l): int {
                        do {
                            foreach ($l as $x) {
                                if ($x > 1) {
                                    continue;
                                }
                                echo $x;
                            }
                            return 1;
                        } while ($l);
                    }',
            ],
            'blockAlwaysReturning' => [
                'code' => '<?php
                    function f(?string $a): int {
                        if ($a === null) {
                            echo "none";
                            {
                                return 0;
                            }
                        }
                        {
                            return strlen($a);
                        }
                    }',
            ],
            'infiniteLoopReturningOrContinuing' => [
                'code' => '<?php
                    function f(bool $a): int {
                        while (true) {
                            if ($a) {
                                return 1;
                            } else {
                                continue;
                            }
                            break;
                        }
                    }',
            ],
            'finallyThatReturnsReplacesABreakOfTheTry' => [
                'code' => '<?php
                    function f(): int {
                        while (true) {
                            try {
                                echo "a";
                                break;
                            } finally {
                                return 1;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'infiniteLoopWhoseInnerLoopsAreLeftBeforeAReturn' => [
                'code' => '<?php
                    function f(bool $a, bool $b): int {
                        while (true) {
                            while ($a) {
                                while ($b) {
                                    break 2;
                                }
                            }
                            return 1;
                        }
                    }',
            ],
            'infiniteLoopWithAGotoToALabelInIt' => [
                'code' => '<?php
                    function f(): int {
                        while (true) {
                            again:
                            if (random_int(0, 1)) {
                                goto again;
                            }
                            return 1;
                        }
                    }',
            ],
            'infiniteLoopWithAGotoToALabelBeforeIt' => [
                'code' => '<?php
                    function f(): int {
                        retry:
                        while (true) {
                            if (random_int(0, 1)) {
                                goto retry;
                            }
                            return 1;
                        }
                    }',
            ],
            'gotoIntoAnotherBranch' => [
                'code' => '<?php
                    function f(int $i): int {
                        if ($i > 3) {
                            again:
                            $i = random_int(0, 9);
                        } elseif ($i > 1) {
                            goto again;
                        }
                        return $i;
                    }',
            ],
            'ifThatJumpsBackBeforeItOrThrows' => [
                'code' => '<?php
                    function f(): int {
                        start:
                        $x = rand(0, 1) ? 1 : null;
                        if ($x === null) {
                            if (rand(0, 1)) {
                                goto start;
                            }
                            throw new Exception();
                        }
                        return $x;
                    }

                    function assignedInTheCondition(?int $i): int {
                        start:
                        if (($x = rand(0, 1) ? $i : null) === null) {
                            goto start;
                        }
                        return $x;
                    }

                    function everyOtherBranch(): int {
                        start:
                        if (rand(0, 1)) {
                            $x = 1;
                        } elseif (rand(0, 1)) {
                            goto start;
                        } else {
                            goto start;
                        }
                        return $x;
                    }',
            ],
            'ifThatJumpsBackBeforeItKeepsWhatItAssigned' => [
                'code' => '<?php
                    function f(int $n): string {
                        if ($n !== 1 && $n !== 2) {
                            return "";
                        }
                        $a = ["k" => 1];
                        start:
                        if (rand(0, 1)) {
                            $n = 3;
                            $a["k"] = "s";
                            goto start;
                        }
                        /** @psalm-check-type-exact $a = array{k: "s"|1} */
                        return $n === 3 ? "three" : "other";
                    }

                    function loop(): void {
                        $n = "a";
                        start:
                        foreach ([1, 2] as $_i) {
                            if (rand(0, 1)) {
                                $n = 5;
                                goto start;
                            }
                        }
                        /** @psalm-check-type-exact $n = "a"|5 */
                        echo "done";
                    }',
            ],
            'gotoBackToALabelInALoop' => [
                'code' => '<?php
                    function f(): void {
                        foreach ([1, 2] as $_i) {
                            again:
                            $x = rand(0, 1) ? 1 : null;
                            if ($x === null) {
                                goto again;
                            }
                            echo $x + 1;
                        }
                    }',
            ],
            'gotoIntoAnotherBranchThatReturns' => [
                'code' => '<?php
                    function f(int $i): int {
                        if ($i > 3) {
                            again:
                            return random_int(0, 9);
                        } elseif ($i > 1) {
                            goto again;
                        } else {
                            return 1;
                        }
                    }',
            ],
            'gotoBackToALabelNothingElseReaches' => [
                'code' => '<?php
                    function f(): int {
                        goto b;
                        a:
                        return 1;
                        b:
                        goto a;
                    }',
            ],
            'infiniteLoopInATryWhoseFinallyReturns' => [
                'code' => '<?php
                    function f(): int {
                        try {
                            while (true) {
                                if (random_int(0, 1)) {
                                    throw new Exception();
                                }
                            }
                        } finally {
                            return 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'infiniteLoopWithAGotoInAClosure' => [
                'code' => '<?php
                    function f(): int {
                        while (true) {
                            $f = function (int $a): int {
                                again:
                                $a++;
                                if ($a < 3) {
                                    goto again;
                                }
                                return $a;
                            };
                            if ($f(1) > 2) {
                                return 1;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'exitDoesNotRunTheFinally' => [
                'code' => '<?php
                    /** @return never */
                    function stop(): void {
                        try {
                            exit;
                        } finally {
                            return;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'switchBreakWithFallthroughDefaultStillReturns' => [
                'code' => '<?php
                    function afterSwitch(int $value): int {
                        switch ($value) {
                            case 0:
                                break;
                            default:
                                ++$value;
                        }

                        return $value;
                    }',
            ],
            'docblockStringLiteralWithEscapedBackslashes' => [
                'code' => '<?php
                    /** @return "\\\\t" */
                    function backslashAndLetter(): string {
                        return "\\\\t";
                    }

                    /** @return "\\\\\\\\" */
                    function twoBackslashes(): string {
                        return "\\\\\\\\";
                    }

                    /** @return \'\\\\\\\\\' */
                    function twoBackslashesSingleQuoted(): string {
                        return \'\\\\\\\\\';
                    }',
            ],
            'thisOfAFinalClassIsAnInterfaceItImplementsIntersectedWithStatic' => [
                'code' => '<?php
                    interface I {}

                    final class A implements I {
                        /** @return I&static */
                        public function get(): I {
                            return $this;
                        }
                    }',
            ],
            'thisOfAFinalClassIsAGenericInterfaceItImplementsIntersectedWithStatic' => [
                'code' => '<?php
                    /** @template T */
                    interface I {}

                    /** @implements I<int> */
                    final class A implements I {
                        /** @return I<int>&static */
                        public function get(): I {
                            return $this;
                        }
                    }',
            ],
            'staticIntersectedWithAnInterfaceTheClassDoesNotImplementIsReturnedAsStatic' => [
                'code' => '<?php
                    interface Marker {}
                    interface Other {}

                    /** @psalm-consistent-constructor */
                    abstract class Base {
                        /** @var (Marker&static)|null */
                        private ?object $stored = null;

                        final public function __construct() {}

                        /** @param Marker&static $other */
                        public function store(object $other): void {
                            $this->stored = $other;
                        }

                        public function getStored(): static {
                            return $this->stored ?? $this;
                        }

                        public static function make(): static {
                            /** @var Marker&static $made */
                            $made = new static();
                            return $made;
                        }

                        /** @var array<string, Marker&static> */
                        private static array $all = [];

                        public static function getFromStaticProperty(): static {
                            return static::$all["a"] ?? new static();
                        }

                        /** @return Marker&static */
                        abstract public static function makeMarked(): object;

                        public static function getFromStaticCall(): static {
                            return static::makeMarked();
                        }

                        public static function makeStaticFirst(): static {
                            /** @var static&Marker $made */
                            $made = new static();
                            return $made;
                        }

                        public static function makeWithTwoInterfaces(): static {
                            /** @var Marker&Other&static $made */
                            $made = new static();
                            return $made;
                        }

                        public function getThis(): static {
                            /** @var Marker&static $self */
                            $self = $this;
                            return $self;
                        }

                        /** @param Marker&static $other */
                        public function getParam(object $other): static {
                            return $other;
                        }

                        public function getNarrowed(): static {
                            return $this instanceof Marker ? $this->getMarked() : $this;
                        }

                        /** @return Marker&static */
                        abstract public function getMarked(): static;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsafeStaticAccess'],
                'php_version' => '8.0',
            ],
            'docblockReturnTypeIntersectsNativeStaticWithAnInterface' => [
                'code' => '<?php
                    interface Marker {
                        public function mark(): int;
                    }

                    abstract class Base {
                        /** @return Marker&static */
                        public function marked(): static {
                            if (!$this instanceof Marker) {
                                throw new Exception();
                            }

                            return $this;
                        }

                        /** @return static&Marker */
                        abstract public function markedStaticFirst(): static;

                        public function own(): int {
                            return $this->marked()->own() + $this->marked()->mark();
                        }
                    }

                    abstract class Child extends Base {
                        abstract public function childOnly(): int;

                        /** @return Marker&static */
                        public function marked(): static {
                            return parent::marked();
                        }
                    }

                    function f(Child $child): int {
                        return $child->marked()->childOnly()
                            + $child->marked()->mark()
                            + $child->markedStaticFirst()->childOnly();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticIntersectedWithAnInterfaceInAnOverriddenReturnTypeIsBoundToTheReceiver' => [
                'code' => '<?php
                    interface Marker {
                        public function mark(): int;
                    }
                    interface Other {}

                    abstract class Base {
                        /** @return Marker&static */
                        abstract public function get(): object;
                    }

                    abstract class Child extends Base {
                        #[Override]
                        abstract public function get(): Other;
                    }

                    abstract class GrandChild extends Child {
                        abstract public function grandOnly(): int;
                    }

                    function f(GrandChild $grand): int {
                        return $grand->get()->grandOnly() + $grand->get()->mark();
                    }',
            ],
            'staticIntersectedWithAnInterfaceHasTheMembersOfTheClass' => [
                'code' => '<?php
                    interface Marker {
                        public function mark(): int;
                    }

                    class Base {
                        public int $count = 0;

                        public function own(): int { return 1; }

                        /** @param Marker&static $other */
                        public function sum(object $other): int {
                            $other->count = 2;
                            return $other->own() + $other->count + $other->mark();
                        }
                    }',
            ],
            'staticIntersectedWithAGenericInterfaceIsReturnedAsStatic' => [
                'code' => '<?php
                    /** @template T */
                    interface Holder {
                        /** @return T */
                        public function held();
                    }

                    /** @implements Holder<int> */
                    abstract class Implementing implements Holder {
                        /** @return Holder<int>&static */
                        public function getThis(): static {
                            return $this;
                        }

                        /** @param Holder<int>&static $other */
                        public function getParam(object $other): static {
                            return $other;
                        }
                    }

                    /** @template T */
                    abstract class Box {
                        /** @param Holder<string>&static $other */
                        public function getParam(object $other): static {
                            return $other;
                        }

                        /** @param Holder<string>&static $other */
                        public function getHeld(object $other): string {
                            return $other->held();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticIntersectedWithAnInterfaceInATraitAnInterfaceAndAFinalClass' => [
                'code' => '<?php
                    interface Marker {}

                    trait Marking {
                        /** @param Marker&static $other */
                        public function getParam(object $other): static {
                            return $other;
                        }
                    }

                    class UsesTrait {
                        use Marking;
                    }

                    final class FinalUsesTrait {
                        use Marking;
                    }

                    interface Markable {
                        /** @return Marker&static */
                        public function marked(): static;
                    }

                    abstract class Implementing implements Markable {
                        public function unmarked(): static {
                            return $this->marked();
                        }
                    }

                    enum Suit implements Marker {
                        case Hearts;

                        /** @return Marker&static */
                        public function get(): static {
                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'docblockStringLiteralWithAUnicodeEscapeWithLeadingZeros' => [
                'code' => '<?php
                    /** @return "\u{0000000000e9}" */
                    function leadingZeros(): string {
                        return "é";
                    }',
            ],
            'docblockStringLiteralWithNonAsciiUnicodeEscapes' => [
                'code' => '<?php
                    /** @return "\u{e9}\u{20AC}\u{1F600}" */
                    function nonAscii(): string {
                        return "é€😀";
                    }',
            ],
            'docblockStringLiteralWithEscapeSequences' => [
                'code' => '<?php
                    /** @return "\t" */
                    function tab(): string {
                        return "\t";
                    }

                    /** @return "a\nb" */
                    function newline(): string {
                        return "a\nb";
                    }

                    /** @return "\x41\101\u{42}" */
                    function numeric(): string {
                        return "AAB";
                    }

                    /** @return "\$x" */
                    function dollar(): string {
                        return \'$x\';
                    }

                    /** @return "say \"hi\"" */
                    function quotes(): string {
                        return \'say "hi"\';
                    }',
            ],
            'docblockStringLiteralKeepsWhatIsNotAnEscapeSequence' => [
                'code' => '<?php
                    /** @return "\d+" */
                    function regex(): string {
                        return "\\d+";
                    }

                    /** @return "\\d" */
                    function backslash(): string {
                        return "\\d";
                    }

                    /** @return \'a\\\\b\' */
                    function single(): string {
                        return \'a\\\\b\';
                    }

                    /** @return \'it\\\'s\' */
                    function apostrophe(): string {
                        return "it\'s";
                    }',
            ],
            'generatorReturnTypeAllowsAnImplicitReturnOfNull' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, string|null> */
                    function nullable(bool $r): Generator {
                        if ($r) {
                            return "string";
                        }

                        yield 1;
                    }

                    /** @return Generator<int, int, mixed, mixed> */
                    function untyped(bool $r): Generator {
                        if ($r) {
                            return "string";
                        }

                        yield 1;
                    }

                    /** @return Generator<int, int, mixed, string> */
                    function everyPathReturns(bool $r): Generator {
                        yield 1;

                        if ($r) {
                            return "a";
                        }

                        return "b";
                    }',
            ],
            'nullableReturnTypeOfATraitMethodAndOfAChildClass' => [
                'code' => '<?php
                    trait T {
                        public function count(bool $b): ?int {
                            return $b ? 1 : null;
                        }
                    }

                    class A {
                        use T;
                    }

                    class B extends A {
                        /** @return iterable<int, int>|null */
                        public function ids(): ?iterable {
                            yield 1;
                        }
                    }',
            ],
            'mismatchingDocblockReturnTypeIsNotCheckedForNullInATemplatedChildClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class A {}

                    /** @extends A<int> */
                    final class B extends A {
                        /** @return int */
                        public function name(bool $b): ?string {
                            return $b ? "a" : null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MismatchingDocblockReturnType'],
            ],
            'mixedDocblockReturnTypeOfAGenerator' => [
                'code' => '<?php
                    /**
                     * @return mixed
                     */
                    function gen(): Generator {
                        yield 1;
                        return 1;
                    }',
            ],
            'mixedValueThatMayBeTheDeclaredTypeIsOnlyAMixedReturn' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @return mixed|A|B */
                    function load() {
                        return new A();
                    }

                    function b(): B {
                        return load();
                    }

                    /** @return mixed|A|B|null */
                    function loadNullable() {
                        return null;
                    }

                    function nullable(): ?B {
                        return loadNullable();
                    }

                    $closure = function (): B {
                        return load();
                    };',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'generatorMethodThatThrowsInInfiniteLoop' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return Generator<int>
                         */
                        public function events(): Generator {
                            while (true) {
                                if (rand(0, 1)) {
                                    throw new Exception("failed");
                                }

                                foreach ([1, 2] as $event) {
                                    yield $event;
                                }
                            }
                        }
                    }',
            ],
            'generatorThatThrowsInInfiniteLoop' => [
                'code' => '<?php
                    /**
                     * @return Generator<int>
                     */
                    function events(): Generator {
                        while (true) {
                            if (rand(0, 1)) {
                                throw new Exception("failed");
                            }

                            yield 1;
                        }
                    }',
            ],
            'toStringOfAnInterfaceImplicitlyStringableInheritsTheStringableSignature' => [
                'code' => '<?php
                    interface Named {
                        public function __toString();
                    }

                    interface ExplicitlyNamed extends Stringable {
                        public function __toString();
                    }

                    function name(Named $n): string {
                        return $n->__toString();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'narrowerNativeReturnTypeWinsOverInheritedDocblockWithStringable' => [
                'code' => '<?php
                    abstract class A {
                        /**
                         * @return string|Stringable
                         */
                        abstract public function render(): string|Stringable;
                    }

                    final class B extends A {
                        public function render(): string {
                            return "x";
                        }
                    }

                    $s = (new B())->render();',
                'assertions' => ['$s===' => 'string'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedDocblockStillRefinesNativeReturnType' => [
                'code' => '<?php
                    abstract class A {
                        /**
                         * @return non-empty-string
                         */
                        abstract public function render(): string;
                    }

                    final class B extends A {
                        public function render(): string {
                            return "x";
                        }
                    }

                    $s = (new B())->render();',
                'assertions' => ['$s===' => 'non-empty-string'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'narrowerNativeReturnTypeWinsOverInheritedDocblockWithStringableOrInt' => [
                'code' => '<?php
                    abstract class C {
                        /** @return Stringable|int */
                        abstract public function render(): Stringable|int|string;
                    }

                    final class D extends C {
                        public function render(): string {
                            return "x";
                        }
                    }

                    $t = (new D())->render();',
                'assertions' => ['$t===' => 'string'],
                'ignored_issues' => ['ImplementedReturnTypeMismatch'],
                'php_version' => '8.1',
            ],
            'narrowerNativeReturnTypeWinsOverInheritedStringableDocblock' => [
                'code' => '<?php
                    abstract class E {
                        /** @return Stringable */
                        abstract public function render(): Stringable|string;
                    }

                    final class F extends E {
                        public function render(): string {
                            return "x";
                        }
                    }

                    $u = (new F())->render();',
                'assertions' => ['$u===' => 'string'],
                'ignored_issues' => ['ImplementedReturnTypeMismatch'],
                'php_version' => '8.1',
            ],
            'nativeStringableReturnTypeKeepsStringableOverInheritedStringOrStringable' => [
                'code' => '<?php
                    abstract class A {
                        /**
                         * @return string|Stringable
                         */
                        abstract public function render(): string|Stringable;
                    }

                    final class B extends A {
                        public function render(): Stringable {
                            return new class implements Stringable {
                                public function __toString(): string { return "x"; }
                            };
                        }
                    }

                    $s = (new B())->render();',
                'assertions' => ['$s===' => 'Stringable[impure]'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'overriddenInterfaceReturnTypesIgnoreAStringCastAsContainment' => [
                'code' => '<?php
                    interface I1 {
                        /** @return string */
                        public function render();
                    }
                    interface I2 {
                        /** @return Stringable */
                        public function render();
                    }
                    final class C implements I1, I2 {
                        public function render() {
                            return "x";
                        }
                    }

                    $x = (new C())->render();',
                'assertions' => ['$x===' => 'string'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'overriddenInterfaceReturnTypesIgnoreAStringCastAsContainmentInTheOtherOrder' => [
                'code' => '<?php
                    interface L1 {
                        /** @return Stringable */
                        public function render();
                    }
                    interface L2 {
                        /** @return string */
                        public function render();
                    }
                    final class M implements L1, L2 {
                        public function render() {
                            return "x";
                        }
                    }

                    $w = (new M())->render();',
                'assertions' => ['$w===' => 'string'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'overriddenInterfaceReturnTypesKeepContainmentWithoutAStringCast' => [
                'code' => '<?php
                    interface J1 {
                        /** @return non-empty-string */
                        public function render();
                    }
                    interface J2 {
                        /** @return string */
                        public function render();
                    }
                    final class K implements J1, J2 {
                        public function render() {
                            return "x";
                        }
                    }

                    $y = (new K())->render();',
                'assertions' => ['$y===' => 'non-empty-string'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'narrowerNativeReturnTypeWinsOverInheritedDocblockWithAClassHavingToString' => [
                'code' => '<?php
                    class S {
                        public function __toString() {
                            return "s";
                        }
                    }

                    abstract class A {
                        /** @return string|S */
                        abstract public function render();
                    }

                    final class B extends A {
                        public function render(): string {
                            return "x";
                        }
                    }

                    $z = (new B())->render();',
                'assertions' => ['$z===' => 'string'],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'voidNeverDeclaredWithAThrowingPathAndAnImplicitReturn' => [
                'code' => '<?php
                    /**
                     * @return void|never
                     */
                    function foo() {
                        if (rand(0, 10) > 5) {
                            throw new Exception();
                        }
                    }',
            ],
            'voidFunctionThatNeverEndsIsCorrect' => [
                'code' => '<?php
                    function work(): void {}

                    class Listener {
                        /** @return void */
                        public function listen() {
                            while (true) {
                                work();
                            }
                        }

                        /** @return void */
                        public function stop() {
                            work();
                            exit(1);
                        }
                    }',
            ],
            'voidNeverDeclaredWithANeverReturningCallPathAndAnImplicitReturn' => [
                'code' => '<?php
                    function stop(): never {
                        exit;
                    }

                    /**
                     * @return void|never
                     */
                    function foo() {
                        if (rand(0, 10) > 5) {
                            stop();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'returnAfterACallThatMayNotReturn' => [
                'code' => '<?php
                    /** @return int|never */
                    function check(bool $b) {
                        if ($b) {
                            exit(1);
                        }

                        return 1;
                    }

                    $c = function (bool $b) {
                        check($b);

                        return "x";
                    };

                    $s = $c(false);',
                'assertions' => [
                    '$s===' => "'x'",
                ],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'neverDeclaredWrappingACallThatMayNotReturn' => [
                'code' => '<?php
                    /** @return void|never */
                    function stop() {
                        if (rand(0, 10) > 5) {
                            exit;
                        }
                    }

                    /** @return int|never */
                    function foo() {
                        stop();

                        return 1;
                    }',
            ],
            'voidNeverDeclaredWithAnExitPathAndAnExplicitReturn' => [
                'code' => '<?php
                    /**
                     * @return void|never
                     */
                    function foo() {
                        if (rand(0, 10) > 5) {
                            exit;
                        }

                        return;
                    }',
            ],
            'voidNeverDeclaredOnAFunctionThatAlwaysExits' => [
                'code' => '<?php
                    /**
                     * @return void|never
                     */
                    function foo() {
                        echo "bye";
                        exit;
                    }',
            ],
            'nullableDocblockReturnWithoutReturnStatements' => [
                'code' => '<?php
                    /**
                     * @return int|null
                     */
                    function foo() {
                        if (rand(0, 10) > 5) {
                            echo "hello";
                        }
                    }',
            ],
            'mixedDocblockReturnWithoutReturnStatements' => [
                'code' => '<?php
                    /** @return mixed */
                    function logLine(string $line) {
                        echo $line;
                    }

                    abstract class Command {
                        /** @return mixed */
                        abstract public function handle();
                    }

                    final class Greet extends Command {
                        #[Override]
                        public function handle() {
                            echo "hello";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'nativeArrayReturnTypeTakesTheInheritedIterableDocblock' => [
                'code' => '<?php
                    abstract class Base {
                        /** @return iterable<int, stdClass> */
                        abstract public function items(): iterable;
                    }

                    final class Child extends Base {
                        public function items(): array {
                            return [new stdClass()];
                        }
                    }

                    $items = (new Child())->items();',
                'assertions' => ['$items===' => 'array<int, stdClass>'],
            ],
            'iterableDocblockReturnTypeOfNativeArrayOrObject' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     */
                    interface FooInterface {
                        /**
                         * @return T|iterable<T>|null
                         */
                        public function foo(): object|array|null;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'neverFunctionWithAnEmptyInfiniteLoop' => [
                'code' => '<?php
                    function whileLoop(): never {
                        while (true) {}
                    }

                    function forLoop(): never {
                        for (;;) {}
                    }

                    function doLoop(): never {
                        do {} while (true);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'neverFunctionWithAnInfiniteLoopThatMayThrow' => [
                'code' => '<?php
                    /** @throws Exception */
                    function boom(): void {
                        throw new Exception();
                    }

                    function run(): never {
                        while (true) {
                            if (random_int(0, 100000) === 0) {
                                boom();
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intFunctionWithAnEmptyInfiniteLoop' => [
                'code' => '<?php
                    function run(): int {
                        while (true) {}
                    }',
            ],
            'nativeNullReturnTypeOfAnInterfaceMethodWithADocblock' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @param string[] $params
                         */
                        public function method(array $params): null;
                    }

                    final class C implements I {
                        public function method(array $params): null {
                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'docblockNullReturnTypeOfAnInterfaceMethodIsVoid' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @return null
                         */
                        public function method();
                    }

                    final class C implements I {
                        public function method() {
                            return;
                        }
                    }',
            ],
            'wordPressHashNotationAfterReturnAndVarType' => [
                'code' => '<?php
                    /**
                     * @return array<string, mixed> {
                     *     Output of the process.
                     *
                     *     @type string $stdout    Output that was sent to STDOUT.
                     *     @type int    $exit_code Exit code of the process.
                     * }
                     */
                    function run(): array {
                        return ["stdout" => "", "exit_code" => 0];
                    }

                    final class Db {
                        /**
                         * @var array[] {
                         *     Array of queries that were executed.
                         *
                         *     @type array ...$0 {
                         *         @type string $0 The query.
                         *     }
                         * }
                         */
                        public array $queries = [];
                    }

                    $a = run();
                    $b = (new Db)->queries;',
                'assertions' => [
                    '$a' => 'array<string, mixed>',
                    '$b' => 'array<array-key, array<array-key, mixed>>',
                ],
            ],
            'spacedShapesThatAreNotWordPressHashNotation' => [
                'code' => '<?php
                    /**
                     * @return array { \'user@host\': int }
                     */
                    function host(): array {
                        return ["user@host" => 1];
                    }

                    /**
                     * @return array { cb: callable(int $x): void, n: ($flag is true ? int : string) }
                     */
                    function callbacks(bool $flag): array {
                        return ["cb" => static function (int $x): void {}, "n" => $flag ? 1 : "a"];
                    }

                    /**
                     * @param array { \'a$b\': int } $p
                     */
                    function takes(array $p): int {
                        return $p["a\$b"];
                    }

                    $a = host();
                    $b = callbacks(true);',
                'assertions' => [
                    '$a===' => 'array{\'user@host\': int}',
                    '$b===' => 'array{cb: callable[impure](int):void, n: int}',
                ],
            ],
            'arrayCombine' => [
                'code' => '<?php
                    class a {}

                    /**
                     * @return list{0, 0}|list<a>
                     */
                    function ret() {
                        return [new a, new a, new a];
                    }

                    $result = ret();
                ',
                'assertions' => [
                    '$result===' => 'list{0?: 0|a, 1?: 0|a, ...<a>}',
                ],
            ],
            'arrayCombineInv' => [
                'code' => '<?php
                    class a {}

                    /**
                     * @return list<a>|list{0, 0}
                     */
                    function ret() {
                        return [new a, new a, new a];
                    }

                    $result = ret();
                ',
                'assertions' => [
                    '$result===' => 'list{0?: 0|a, 1?: 0|a, ...<a>}',
                ],
            ],
            'arrayCombine2' => [
                'code' => '<?php
                    class a {}

                    /**
                     * @return array{test1: 0, test2: 0}|list<a>
                     */
                    function ret() {
                        return [new a, new a, new a];
                    }

                    $result = ret();
                ',
                'assertions' => [
                    '$result===' => 'array{0?: a, test1?: 0, test2?: 0, ...<int<0, max>, a>}',
                ],
            ],
            'returnTypeAfterUselessNullCheck' => [
                'code' => '<?php
                    class One {}

                    class B {
                        /**
                         * @return One|null
                         */
                        public function barBar() {
                            $baz = rand(0,100) > 50 ? new One() : null;

                            // should have no effect
                            if ($baz === null) {
                                $baz = null;
                            }

                            return $baz;
                        }
                    }',
            ],
            'returnTypeNotEmptyCheck' => [
                'code' => '<?php
                    class B {
                        /**
                         * @param string|null $str
                         * @return string
                         */
                        public function barBar($str) {
                            if (empty($str)) {
                                $str = "";
                            }
                            return $str;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'returnTypeNotEmptyCheckInElseIf' => [
                'code' => '<?php
                    class B {
                        /**
                         * @param string|null $str
                         * @return string
                         */
                        public function barBar($str) {
                            if ($str === "badger") {
                                // do nothing
                            }
                            elseif (empty($str)) {
                                $str = "";
                            }
                            return $str;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'returnTypeNotEmptyCheckInElse' => [
                'code' => '<?php
                    class B {
                        /**
                         * @param string|null $str
                         * @return string
                         */
                        public function barBar($str) {
                            if (!empty($str)) {
                                // do nothing
                            }
                            else {
                                $str = "";
                            }
                            return $str;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RiskyTruthyFalsyComparison'],
            ],
            'returnTypeAfterIf' => [
                'code' => '<?php
                    class B {
                        /**
                         * @return string|null
                         */
                        public function barBar() {
                            $str = null;
                            $bar1 = rand(0, 100) > 40;
                            if ($bar1) {
                                $str = "";
                            }
                            return $str;
                        }
                    }',
            ],
            'returnTypeAfterTwoIfsWithThrow' => [
                'code' => '<?php
                    class A1 {
                    }
                    class A2 {
                    }
                    class B {
                        /**
                         * @return A1
                         */
                        public function barBar(A1 $a1 = null, A2 $a2 = null) {
                            if (!$a1) {
                                throw new \Exception();
                            }
                            if (!$a2) {
                                throw new \Exception();
                            }
                            return $a1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'returnTypeAfterIfElseIfWithThrow' => [
                'code' => '<?php
                    class A1 {
                    }
                    class A2 {
                    }
                    class B {
                        /**
                         * @return A1
                         */
                        public function barBar(A1 $a1 = null, A2 $a2 = null) {
                            if (!$a1) {
                                throw new \Exception();
                            }
                            elseif (!$a2) {
                                throw new \Exception();
                            }
                            return $a1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'tryCatchReturnType' => [
                'code' => '<?php
                    class A {
                        /** @return bool */
                        public function fooFoo() {
                            try {
                                // do a thing
                                return true;
                            }
                            catch (\Exception $e) {
                                throw $e;
                            }
                        }
                    }',
            ],
            'switchReturnTypeWithFallthrough' => [
                'code' => '<?php
                    class A {
                        /** @return bool */
                        public function fooFoo() {
                            switch (rand(0,10)) {
                                case 1:
                                default:
                                    return true;
                            }
                        }
                    }',
            ],
            'switchReturnTypeWithFallthroughAndStatement' => [
                'code' => '<?php
                    class A {
                        /** @return bool */
                        public function fooFoo() {
                            switch (rand(0,10)) {
                                case 1:
                                    $a = 5;
                                default:
                                    return true;
                            }
                        }
                    }',
            ],
            'switchReturnTypeWithDefaultException' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return bool
                         */
                        public function fooFoo() {
                            switch (rand(0,10)) {
                                case 1:
                                case 2:
                                    return true;

                                default:
                                    throw new \Exception("badness");
                            }
                        }
                    }',
            ],
            'switchWhoseCasesFallThroughIntoADefaultThatEnds' => [
                'code' => '<?php
                    function toEnd(int $value): int {
                        switch ($value) {
                            case 0:
                                echo "zero";
                            default:
                                return 2;
                        }
                    }

                    function toThrow(int $value): int {
                        switch ($value) {
                            case 0:
                                return 1;
                            case 1:
                                echo "one";
                            default:
                                throw new Exception();
                        }
                    }',
            ],
            'switchWithADefaultInTheMiddleThatFallsThroughIntoAnEndingCase' => [
                'code' => '<?php
                    function defaultFirst(int $x): int {
                        switch ($x) {
                            default:
                                echo "x";
                            case 1:
                                return 1;
                        }
                    }

                    function defaultBetween(int $x): int {
                        switch ($x) {
                            case 0:
                                return 0;
                            default:
                                echo "x";
                            case 1:
                                throw new Exception();
                        }
                    }',
            ],
            'extendsStaticCallReturnType' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class A {
                        /** @return static */
                        public static function load() {
                            return new static();
                        }
                    }

                    class B extends A {
                    }

                    $b = B::load();',
                'assertions' => [
                    '$b' => 'B',
                ],
            ],
            'extendsStaticCallArrayReturnType' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class A {
                        /** @return array<int,static> */
                        public static function loadMultiple() {
                            return [new static()];
                        }
                    }

                    class B extends A {
                    }

                    $bees = B::loadMultiple();',
                'assertions' => [
                    '$bees' => 'array<int, B>',
                ],
            ],
            'extendsStaticConstReturnType' => [
                'code' => '<?php
                    class A {
                        /** @var int */
                        private const FOO = 1;

                        /** @return static::FOO */
                        public function getFoo() {
                            return self::FOO;
                        }
                    }

                    class B extends A {
                        /** @var int */
                        private const FOO = 2;

                        public function getFoo() {
                            return self::FOO;
                        }
                    }',
            ],
            'issetReturnType' => [
                'code' => '<?php
                    /**
                     * @param  mixed $foo
                     * @return bool
                     */
                    function a($foo = null) {
                        return isset($foo);
                    }',
            ],
            'thisReturnType' => [
                'code' => '<?php
                    class A {
                        /** @return $this */
                        public function getThis() {
                            return $this;
                        }
                    }',
            ],
            'overrideReturnType' => [
                'code' => '<?php
                    class A {
                        /** @return string|null */
                        public function blah() {
                            return rand(0, 10) === 4 ? "blah" : null;
                        }
                    }

                    class B extends A {
                        /** @return string */
                        public function blah() {
                            return "blah";
                        }
                    }

                    $blah = (new B())->blah();',
                'assertions' => [
                    '$blah' => 'string',
                ],
            ],
            'interfaceReturnType' => [
                'code' => '<?php
                    interface A {
                        /** @return string|null */
                        public function blah();
                    }

                    class B implements A {
                        /** @return string|null */
                        public function blah() {
                            return rand(0, 10) === 4 ? "blah" : null;
                        }
                    }

                    $blah = (new B())->blah();',
                'assertions' => [
                    '$blah' => 'null|string',
                ],
            ],
            'nullableReturnTypeOfAnEndlessLoopWithInvalidReturnTypeSuppressed' => [
                'code' => '<?php
                    function foo(): ?int {
                        while (true) {
                            echo "a";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidReturnType'],
                'php_version' => '8.1',
            ],
            'nullableReturnTypeOfAnEndlessLoopWithInvalidReturnTypeSuppressedInTheDocblock' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidReturnType */
                    function foo(): ?int {
                        while (true) {
                            echo "a";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'returnTypeOfAnEmptyBodyWithInvalidReturnTypeSuppressed' => [
                'code' => '<?php
                    function foo(): string {}

                    class A {
                        public function bar(): string {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidReturnType'],
            ],
            'overrideReturnTypeInGrandparent' => [
                'code' => '<?php
                    abstract class A {
                        /** @return string|null */
                        abstract public function blah();
                    }

                    abstract class B extends A {
                    }

                    class C extends B {
                        /** @return string|null */
                        public function blah() {
                            return rand(0, 10) === 4 ? "blahblah" : null;
                        }
                    }

                    $blah = (new C())->blah();',
                'assertions' => [
                    '$blah' => 'null|string',
                ],
            ],
            'backwardsReturnType' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    /** @return B|A */
                    function foo() {
                      return rand(0, 1) ? new A : new B;
                    }',
            ],
            'issetOnPropertyReturnType' => [
                'code' => '<?php
                    class Foo {
                        /** @var Foo|null */
                        protected $bar;

                        /**
                         * @return ?Foo
                         */
                        function getBarWithIsset() {
                            if (isset($this->bar)) return $this->bar;
                            return null;
                        }
                    }',
            ],
            'resourceReturnType' => [
                'code' => '<?php
                    /** @return resource */
                    function getOutput() {
                        $res = fopen("php://output", "w");

                        if ($res === false) {
                            throw new \Exception("Cannot write");
                        }

                        return $res;
                    }',
            ],
            'resourceReturnTypeWithOrDie' => [
                'code' => '<?php
                    /** @return resource */
                    function getOutput() {
                        $res = fopen("php://output", "w") or die();

                        return $res;
                    }',
            ],
            'resourceParamType' => [
                'code' => '<?php
                    /** @param resource $res */
                    function doSomething($res): void {
                    }',
            ],
            'returnArrayOfNullable' => [
                'code' => '<?php
                    /**
                     * @return array<?stdClass>
                     */
                    function getBarWithIsset() {
                        if (rand() % 2 > 0) return [new stdClass()];
                        return [null];
                    }',
            ],
            'selfReturnNoTypehints' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return static
                         */
                        public function getMe()
                        {
                            return $this;
                        }
                    }

                    class B extends A
                    {
                        /**
                         * @return static
                         */
                        public function getMeAgain() {
                            return $this->getMe();
                        }
                    }',
            ],
            'selfReturnTypehints' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return static
                         */
                        public function getMe(): self
                        {
                            return $this;
                        }
                    }

                    class B extends A
                    {
                        /**
                         * @return static
                         */
                        public function getMeAgain(): self {
                            return $this->getMe();
                        }
                    }',
            ],
            'returnTrueFromBool' => [
                'code' => '<?php
                    /** @return bool */
                    function foo(): bool {
                        return true;
                    }',
            ],
            'iteratorReturnTypeFromGenerator' => [
                'code' => '<?php
                    function foo1(): Generator {
                        foreach ([1, 2, 3] as $i) {
                            yield $i;
                        }
                    }

                    function foo2(): Iterator {
                        foreach ([1, 2, 3] as $i) {
                            yield $i;
                        }
                    }

                    function foo3(): Traversable {
                        foreach ([1, 2, 3] as $i) {
                            yield $i;
                        }
                    }

                    function foo4(): iterable {
                        foreach ([1, 2, 3] as $i) {
                            yield $i;
                        }
                    }

                    foreach (foo1() as $i) echo $i;
                    foreach (foo2() as $i) echo $i;
                    foreach (foo3() as $i) echo $i;
                    foreach (foo4() as $i) echo $i;',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
            ],
            'objectLikeArrayOptionalKeyReturn' => [
                'code' => '<?php
                    /** @return array{a: int, b?: int} */
                    function foo() : array {
                        return rand(0, 1) ? ["a" => 1, "b" => 2] : ["a" => 2];
                    }',
            ],
            'objectLikeArrayOptionalKeyReturnSeparateStatements' => [
                'code' => '<?php
                    /** @return array{a: int, b?: int} */
                    function foo() : array {
                        if (rand(0, 1)) {
                            return ["a" => 1, "b" => 2];
                        }

                        return ["a" => 2];
                    }',
            ],
            'arrayReturnTypeWithExplicitKeyType' => [
                'code' => '<?php
                    /** @return array<int|string, mixed> */
                    function returnsArray(array $arr) : array {
                        return $arr;
                    }',
            ],
            'namespacedScalarParamAndReturn' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @param scalar $scalar
                     *
                     * @return scalar
                     */
                    function foo($scalar) {
                        switch(random_int(0, 3)) {
                            case 0:
                                return true;
                            case 1:
                                return "string";
                            case 2:
                                return 2;
                            case 3:
                                return 3.0;
                        }

                        return 0;
                    }',
            ],
            'stopAfterFirstReturn' => [
                'code' => '<?php
                    function foo() : bool {
                        return true;

                        return false;
                    }',
            ],
            'neverReturnsSimple' => [
                'code' => '<?php
                    namespace Foo;
                    /**
                     * @return never-returns
                     */
                    function foo() : void {
                        exit();
                    }',
            ],
            'neverReturnsCovariance' => [
                'code' => '<?php
                    namespace Foo;
                    class A {
                        /**
                         * @return string
                         */
                        public function foo() {
                            return "hello";
                        }
                    }

                    class B extends A {
                        /**
                         * @return never-returns
                         */
                        public function foo() {
                            exit();
                        }
                    }',
            ],
            'noReturnCallReturns' => [
                'code' => '<?php
                    namespace Foo;
                    /**
                     * @return never-returns
                     */
                    function foo() : void {
                        exit();
                    }

                    /**
                     * @return never-returns
                     */
                    function bar() : void {
                        foo();
                    }',
            ],
            'noReturnCallReturnsNever' => [
                'code' => '<?php
                    namespace Foo;
                    /**
                     * @return never
                     */
                    function foo() : void {
                        exit();
                    }

                    /**
                     * @return never
                     */
                    function bar() : void {
                        foo();
                    }',
            ],
            'suppressInvalidReturnType' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidReturnType
                     */
                    function calculate(string $foo): int {
                        switch ($foo) {
                            case "a":
                                return 0;
                        }
                    }',
            ],
            'allowScalarReturningFalseAndTrue' => [
                'code' => '<?php
                    /** @return scalar */
                    function f() {
                        return false;
                    }
                    /** @return scalar */
                    function g() {
                        return true;
                    }',
            ],
            'allowThrowAndExitToOverrideReturnType' => [
                'code' => '<?php
                    interface Foo {
                        public function doFoo(): int;
                    }

                    class Bar implements Foo {
                        public function doFoo(): int {
                          print "Error\n";
                          exit(1);
                        }
                    }

                    class Baz implements Foo {
                        public function doFoo(): int {
                            throw new \Exception("bad");
                        }
                    }',
            ],
            'allowResourceInNamespace' => [
                'code' => '<?php

                    namespace Bar;

                    class Resource {
                        function get(string $key): ?string {
                            return "";
                        }
                    }

                    class Foo {
                        /** @var string[] */
                        private $references = [];

                        /** @var Resource */
                        private $resource;

                        public function __construct() {
                            $this->resource = new Resource();
                        }

                        public function foo(): array {
                            $types = [];

                            foreach ($this->references as $ref => $data) {
                                $types[$ref] = $this->resource->get($data);
                            }

                            return $types;
                        }
                    }',
            ],
            'allowIterableReturnTypeCrossover' => [
                'code' => '<?php
                    class Foo {
                        public const TYPE1 = "a";
                        public const TYPE2 = "b";

                        public const AVAILABLE_TYPES = [
                            self::TYPE1,
                            self::TYPE2,
                        ];

                        /**
                         * @return iterable<array-key, array{foo: value-of<self::AVAILABLE_TYPES>}>
                         */
                        public function foo() {
                            return [
                                ["foo" => self::TYPE1],
                                ["foo" => self::TYPE2]
                            ];
                        }
                    }',
            ],
            'suppressNeverReturnTypeInClass' => [
                'code' => '<?php
                    function may_exit() : void {
                        exit(0);
                    }

                    class InClass {
                        /**
                         * @psalm-suppress InvalidReturnType
                         * @psalm-return never-returns
                         */
                        function test() {
                            may_exit();
                        }
                    }',
            ],
            'infersClosureReturnTypes' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param callable(T): U $predicate
                     * @return Closure(iterable<int, T>): iterable<int, U>
                     */
                    function map(callable $predicate): callable {
                        return function($iter) use ($predicate) {
                            foreach ($iter as $key => $value) {
                                yield $key => $predicate($value);
                            }
                        };
                    }

                    $res = map(function(int $i): string { return (string) $i; })([1,2,3]);
                ',
                'assertions' => [
                    '$res===' => 'iterable<int, decimal-int-string>',
                ],
            ],
            'infersArrowClosureReturnTypes' => [
                'code' => '<?php
                    /**
                     * @param Closure(int, int): bool $op
                     * @return Closure(int): bool
                     */
                    function reflexive(Closure $op): Closure {
                        return fn ($x) => $op($x, $x);
                    }

                    $res = reflexive(fn(int $a, int $b): bool => $a === $b);
                ',
                'assertions' => [
                    '$res' => 'Closure[impure](int):bool',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'infersClosureReturnTypesWithPartialTypehinting' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param callable(T): U $predicate
                     * @return Closure(iterable<int, T>): iterable<int, U>
                     */
                    function map(callable $predicate): callable {
                        return function(iterable $iter) use ($predicate): iterable {
                            foreach ($iter as $key => $value) {
                                yield $key => $predicate($value);
                            }
                        };
                    }

                    $res = map(function(int $i): string { return (string) $i; })([1,2,3]);
                ',
                'assertions' => [
                    '$res===' => 'iterable<int, decimal-int-string>',
                ],
            ],
            'infersCallableReturnTypes' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param callable(T): U $predicate
                     * @return callable(iterable<int, T>): iterable<int, U>
                     */
                    function map(callable $predicate): callable {
                        return function($iter) use ($predicate) {
                            foreach ($iter as $key => $value) {
                                yield $key => $predicate($value);
                            }
                        };
                    }

                    $res = map(function(int $i): string { return (string) $i; })([1,2,3]);
                ',
                'assertions' => [
                    '$res===' => 'iterable<int, decimal-int-string>',
                ],
            ],
            'infersCallableReturnTypesWithPartialTypehinting' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param callable(T): U $predicate
                     * @return callable(iterable<int, T>): iterable<int, U>
                     */
                    function map(callable $predicate): callable {
                        return function(iterable $iter) use ($predicate): iterable {
                            foreach ($iter as $key => $value) {
                                yield $key => $predicate($value);
                            }
                        };
                    }

                    $res = map(function(int $i): string { return (string) $i; })([1,2,3]);
                ',
                'assertions' => [
                    '$res===' => 'iterable<int, decimal-int-string>',
                ],
            ],
            'closureReturnedAsAVoidOneMayReturnAValue' => [
                'code' => '<?php
                    final class Logger {
                        public function log(string $s): bool {
                            return $s !== "";
                        }

                        /** @return Closure(string): void */
                        public function arrow(): Closure {
                            return fn(string $s) => $this->log($s);
                        }

                        /** @return callable(string): void */
                        public function closure(): callable {
                            return function (string $s) {
                                return $this->log($s);
                            };
                        }

                        /** @return Closure(string): void */
                        public function mixedReturn(): Closure {
                            return fn(string $s): mixed => $this->log($s);
                        }

                        /** @return Closure(string): void */
                        public function noReturn(): Closure {
                            return function (string $s) {
                                if ($s === "") {
                                    return;
                                }

                                $this->log($s);
                            };
                        }

                        /** @return Closure(string): void */
                        public function noReturnStatement(): Closure {
                            return function (string $s) {
                                if ($s !== "") {
                                    $f = function (): int {
                                        return 1;
                                    };
                                    $this->log($s . $f());
                                }
                            };
                        }

                        /** @return Closure(): void */
                        public function generator(): Closure {
                            return function () {
                                yield 1;
                            };
                        }

                        /** @return callable(string): void */
                        public function emptyBody(): callable {
                            return function (string $_s) {
                            };
                        }

                        /** @return Closure(string): void */
                        public function valueOnSomePaths(): Closure {
                            return function (string $s) {
                                if ($s !== "") {
                                    return $this->log($s);
                                }
                            };
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnedClosureParamKeepsItsNullDefault' => [
                'code' => '<?php
                    /** @return Closure(string): bool */
                    function typed(): Closure {
                        return function (?string $a = null): bool {
                            return $a === null || $a === "a";
                        };
                    }

                    /** @return Closure(string): bool */
                    function untyped(): Closure {
                        return function ($a = null): bool {
                            return $a === null || $a === "a";
                        };
                    }',
            ],
            'returnedClosureParamDefaultIsCheckedAgainstItsDeclaredType' => [
                'code' => '<?php
                    /** @return Closure(int): bool */
                    function f(): Closure {
                        return function (int|string $a = "x"): bool {
                            return $a === 1;
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnedClosureKeepsItsDocblockParamType' => [
                'code' => '<?php
                    /** @return Closure(int): bool */
                    function f(): Closure {
                        return
                            /** @param int|string $a */
                            function ($a): bool {
                                return is_string($a);
                            };
                    }',
            ],
            'returnedVariadicClosureTakesEveryArgument' => [
                'code' => '<?php
                    /** @return Closure(int, string): bool */
                    function f(): Closure {
                        return function (...$a): bool {
                            return $a !== [];
                        };
                    }

                    /** @return Closure(int...): bool */
                    function g(): Closure {
                        return function ($a, $b): bool {
                            return $a > $b;
                        };
                    }',
            ],
            'infersClosureTypesFromANullableReturnType' => [
                'code' => '<?php
                    /** @return null|Closure(int): list<int> */
                    function f(bool $b): ?Closure {
                        if ($b) {
                            return null;
                        }

                        return fn($a) => [$a];
                    }',
            ],
            'returnedGenericClosureIsTypedByItsReturnType' => [
                'code' => '<?php
                    /** @return Closure<T>(T): list<T> */
                    function f(): Closure {
                        return fn($a) => [$a];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
            ],
            'returnedClosureInATraitIsTypedForEachClass' => [
                'code' => '<?php
                    trait T {
                        /** @return Closure(static): int */
                        public function getter(): Closure {
                            return fn($x) => $x->get();
                        }

                        public function get(): int {
                            return 1;
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
            ],
            'varAboveReturnForgetsTheElementsOfThePreviousType' => [
                'code' => '<?php
                    /** @param array{k: int|string} $x */
                    function f(array $x): int {
                        if (is_string($x["k"])) {
                            /** @var array{k: int} $x */
                            return $x["k"];
                        }

                        return 1;
                    }',
            ],
            'infersObjectShapeOfCastScalar' => [
                'code' => '<?php
                    function returnsInt(): int {
                        return 1;
                    }

                    $obj = (object)returnsInt();
                ',
                'assertions' => [
                    '$obj' => 'object{scalar:int}&stdClass',
                ],
            ],
            'infersObjectShapeOfCastArray' => [
                'code' => '<?php
                    /**
                     * @return array{a:1}
                     */
                    function returnsArray(): array {
                        return ["a" => 1];
                    }

                    $obj = (object)returnsArray();
                ',
                'assertions' => [
                    '$obj' => 'object{a:int}&stdClass',
                ],
            ],
            'mixedAssignmentWithUnderscore' => [
                'code' => '<?php
                    $gen = (function (): Generator {
                        yield 1 => \'a\';
                        yield 2 => \'b\';
                    })();

                    foreach ($gen as $k => $_) {
                        echo "$k\n";
                    }',
            ],
            'allowImplicitNever' => [
                'code' => '<?php
                    class TestCase
                    {
                        /** @psalm-return never-return */
                        public function markAsSkipped(): void
                        {
                            throw new \Exception();
                        }
                    }
                    class A extends TestCase
                    {
                        /**
                         * @return string[]
                         */
                        public function foo(): array
                        {
                            $this->markAsSkipped();
                        }
                    }

                    class B extends A
                    {
                        public function foo(): array
                        {
                            return ["foo"];
                        }
                    }',
            ],
            'compareTKeyedArrayToPotentiallyUnfilledArray' => [
                'code' => '<?php
                    /**
                     * @param array<"from"|"to", bool> $a
                     * @return array{from?: bool, to?: bool}
                     */
                    function foo(array $a) : array {
                        return $a;
                    }',
            ],
            'compareNonEmptyArrayOfOneLiteralKeyToAShapeWithThatKey' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<"from", bool> $a
                     * @return array{from: bool}
                     */
                    function foo(array $a) : array {
                        return $a;
                    }',
            ],
            'compareNonEmptyArrayOfLiteralKeysToANonEmptyShape' => [
                'code' => '<?php
                    /**
                     * @param non-empty-array<"from"|"to", bool> $a
                     * @return non-empty-array{from?: bool, to?: bool}
                     */
                    function foo(array $a) : array {
                        return $a;
                    }',
            ],
            'arrayOfLiteralKeysWithNeverValuesIsAnEmptyArray' => [
                'code' => '<?php
                    /**
                     * @param array<"from", never> $a
                     * @return array{from?: bool}
                     */
                    function toShape(array $a) : array {
                        return $a;
                    }

                    /**
                     * @param array<0, never> $a
                     * @return list<bool>
                     */
                    function toList(array $a) : array {
                        return $a;
                    }

                    /**
                     * @param array<0, never> $a
                     * @return array<string, bool>
                     */
                    function toArrayOfOtherKeys(array $a) : array {
                        return $a;
                    }',
            ],
            'returnStaticThis' => [
                'code' => '<?php
                    namespace Foo;

                    class A {
                        public function getThis() : static {
                            return $this;
                        }
                    }

                    class B extends A {
                        public function foo() : void {}
                    }

                    (new B)->getThis()->foo();',
            ],
            'returnMixed' => [
                'code' => '<?php
                    namespace Foo;

                    class A {
                        public function getThis() : mixed {
                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixedValueWithACheckedKeyMayBeTheDeclaredArray' => [
                'code' => '<?php
                    /** @param array<mixed> $blocks */
                    function find(array $blocks): ?array {
                        foreach ($blocks as $block) {
                            if (isset($block["name"]) && $block["name"] === "x") {
                                return $block;
                            }
                        }

                        return null;
                    }

                    /** @param mixed $value */
                    function guarded($value): array {
                        if (!is_array($value) || !array_key_exists("a", $value)) {
                            return [];
                        }

                        return $value;
                    }

                    function takesArray(array $x): void {}

                    /** @param mixed $value */
                    function pass($value): void {
                        if (isset($value["a"]) && $value["a"] === 1) {
                            takesArray($value);
                        }
                    }

                    /** @param mixed $value */
                    function iterate($value): iterable {
                        switch (true) {
                            case isset($value["a"]) && $value["a"] === 1:
                                return $value;
                        }

                        return [];
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedArgumentTypeCoercion',
                    'MixedArrayAccess',
                    'MixedAssignment',
                    'MixedReturnTypeCoercion',
                ],
            ],
            'returnsNullSometimes' => [
                'code' => '<?php
                    /** @return null */
                    function f() {
                        if (rand(0, 1)) {
                            return null;
                        }
                        throw new RuntimeException;
                    }
                ',
            ],
            'scalarLiteralsInferredAfterUndefinedClass' => [
                'code' => '<?php
                    /** @param object $arg */
                    function test($arg): ?string
                    {
                        /** @psalm-suppress UndefinedClass */
                        if ($arg instanceof SomeClassThatDoesNotExist) {
                            return null;
                        }

                        return "b";
                    }
                ',
            ],
            'valueOfAnUnknownClassMayBeReturnedForATypeThatHoldsAnObject' => [
                'code' => '<?php
                    interface Dir {}
                    final class Local implements Dir {}

                    final class A {
                        /** @param MissingDir|Local $dir */
                        public function __construct(private $dir) {}

                        public function getDir(): Dir {
                            return $this->dir;
                        }

                        /** @return MissingDir */
                        public function local() {
                            return new Local();
                        }

                        /** @return MissingDir|int */
                        public function localOrInt() {
                            return rand(0, 1) ? new Local() : 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedDocblockClass'],
                'php_version' => '8.0',
            ],
            'valueOfAnUnknownClassMayBeGivenForATypeThatHoldsAnObject' => [
                'code' => '<?php
                    interface Dir {}
                    final class Local implements Dir {}

                    final class A {
                        /** @param MissingDir|Local $dir */
                        public function __construct(private $dir) {}

                        public function useDir(): void {
                            takesDir($this->dir);
                            takesDirs($this->all());
                        }

                        /** @return array<int, MissingDir> */
                        public function all(): array {
                            return [];
                        }
                    }

                    function takesDir(Dir $dir): void {}

                    /** @param array<int, Dir> $dirs */
                    function takesDirs(array $dirs): void {}',
                'assertions' => [],
                'ignored_issues' => ['UndefinedDocblockClass'],
                'php_version' => '8.0',
            ],
            'valueOfAnUnknownClassMayBeAssignedToAPropertyOfATypeThatHoldsAnObject' => [
                'code' => '<?php
                    interface Dir {}
                    final class Local implements Dir {}

                    final class A {
                        public Dir $other;

                        /** @param MissingDir|Local $dir */
                        public function __construct(private $dir, Dir $other) {
                            $this->other = $other;
                        }

                        public function useDir(): void {
                            $this->other = $this->dir;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedDocblockClass'],
                'php_version' => '8.0',
            ],
            'valueOfAnUnknownClassMayBeGivenForACallable' => [
                'code' => '<?php
                    interface R {
                        /** @return MissingInvokable */
                        public function one();
                    }

                    function takesCallable(callable $c): void {}

                    /** @param callable(int): string $c */
                    function takesTypedCallable(callable $c): void {}

                    function f(R $r): void {
                        takesCallable($r->one());
                        takesTypedCallable($r->one());
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedDocblockClass'],
            ],
            'docblockNeverReturn' => [
                'code' => '<?php
                    /** @return never */
                    function returnsNever() {
                        exit();
                    }

                    /** @return false */
                    function foo() : bool {
                        if (rand(0, 1)) {
                            return false;
                        }

                        returnsNever();
                    }',
            ],
            'return0' => [
                'code' => '<?php
                    /**
                     * @return 0
                     */
                    function takesAnInt() {
                        return 0;
                    }',
            ],
            'neverReturnClosure' => [
                'code' => '<?php
                    set_error_handler(
                    function() {
                        print_r(func_get_args());
                        exit(1);
                    });',
            ],
            'ExitInBothBranches' => [
                'code' => '<?php
                    function never_returns(int $a) : bool
                    {
                        if ($a == 1) {
                            throw new \Exception("one");
                        } else {
                            exit(0);
                        }
                    }',
            ],
            'NeverAndVoid' => [
                'code' => '<?php
                    function foo(): void
                    {
                        foreach ([0, 1, 2] as $_i) {
                            return;
                        }

                        throw new \Exception();
                    }',
            ],
            'neverAndVoidOnConditional' => [
                'code' => '<?php
                    /**
                     * @template T as bool
                     * @param T $end
                     * @return (T is true ? never : void)
                     */
                    function a($end): void{
                        if($end){
                            die();
                        }
                    }',
            ],
            'returnTypeOfAbstractAndConcreteMethodFromTemplatedTraits' => [
                'code' => '<?php
                    /** @template T */
                    trait ImplementerTrait {
                        /** @var T */
                        private $value;

                        /** @psalm-return T */
                        public function getValue() {
                            return $this->value;
                        }
                    }

                    /** @template T */
                    trait GuideTrait {
                        /** @psalm-return T */
                        abstract public function getValue();
                    }

                    class Test {
                        /** @use ImplementerTrait<int> */
                        use ImplementerTrait;

                        /** @use GuideTrait<int> */
                        use GuideTrait;

                        public function __construct() {
                            $this->value = 123;
                        }
                    }',
            ],
            'returnTypeOfAbstractMethodFromTemplatedTraitAndImplementationFromNonTemplatedTrait' => [
                'code' => '<?php
                    trait ImplementerTrait {
                        /** @var int */
                        private $value;

                        public function getValue(): int {
                            return $this->value;
                        }
                    }

                    /** @psalm-template T */
                    trait GuideTrait {
                        /** @psalm-return T */
                        abstract public function getValue();
                    }

                    class Test {
                        use ImplementerTrait;

                        /** @template-use GuideTrait<int> */
                        use GuideTrait;

                        public function __construct() {
                            $this->value = 123;
                        }
                    }',
            ],
            'nestedArrayMapReturnTypeDoesntCrash' => [
                'code' => '<?php
                    function bar(array $a): array {
                        return $a;
                    }

                    /**
                     * @param array[] $x
                     *
                     * @return array[]
                     */
                    function foo(array $x): array {
                        return array_map(
                            "array_merge",
                            array_map(
                                "bar",
                                $x
                            ),
                            $x
                        );
                    }
                ',
            ],
            'returningExplicitStringableForStringableObjectReturnType' => [
                'code' => '<?php
                    class C implements Stringable { public function __toString(): string { return __CLASS__; } }

                    /** @return stringable-object */
                    function f(): object {
                        return new C;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returningImplicitStringableForStringableObjectReturnType' => [
                'code' => '<?php
                    class C { public function __toString(): string { return __CLASS__; } }

                    /** @return stringable-object */
                    function f(): object {
                        return new C;
                    }
                ',
            ],
            'returningStringableObjectForStringableReturnType' => [
                'code' => '<?php
                    class C implements Stringable { public function __toString(): string { return __CLASS__; } }

                    /** @param stringable-object $p */
                    function f(object $p): Stringable {
                        return $p;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newReturnTypesInPhp82' => [
                'code' => '<?php
                    function alwaysTrue(): true {
                        return true;
                    }

                    function alwaysFalse(): false {
                        return false;
                    }

                    function alwaysNull(): null {
                        return null;
                    }
                    $true = alwaysTrue();
                    $false = alwaysFalse();
                    $null = alwaysNull();
                ',
                'assertions' => [
                    '$true===' => 'true',
                    '$false===' => 'false',
                    '$null===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'returnListMixedVsListStringIsAMixedError' => [
                'code' => '<?php

                    /**
                     * @psalm-suppress MixedReturnTypeCoercion
                     * @return list<string>
                     */
                    function foo(){
                        /**
                         * @var list<mixed>
                         * @psalm-suppress MixedReturnTypeCoercion
                         */
                        return [];
                    }
                    ',
            ],
            'MixedErrorInArrayShouldBeReportedAsMixedError' => [
                'code' => '<?php
                    /**
                     * @param mixed $configuration
                     * @return array{a?: string, b?: int}
                     * @psalm-suppress MixedReturnTypeCoercion
                     */
                    function produceParameters(array $configuration): array
                    {
                        $parameters = [];

                        foreach (["a", "b"] as $parameter) {
                            /** @psalm-suppress MixedAssignment */
                            $parameters[$parameter] = $configuration;
                        }

                        /** @psalm-suppress MixedReturnTypeCoercion */
                        return $parameters;
                    }
                    ',
            ],
            'NewFromTemplateObject' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class AggregateResult {}

                    /**
                     * @template T as AggregateResult
                     * @param T $type
                     * @return T
                     */
                    function aggregate($type) {
                        $t = new $type;
                        return $t;
                    }',
            ],
            'returnByReferenceVariableInStaticMethod' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {
                        private static string $foo = "foo";

                        public static function &foo(): string {
                            return self::$foo;
                        }
                    }
                    PHP,
            ],
            'returnByReferenceVariableInInstanceMethod' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {
                        private float $foo = 3.3;

                        public function &foo(): float {
                            return $this->foo;
                        }
                    }
                    PHP,
            ],
            'returnByReferenceVariableInFunction' => [
                'code' => <<<'PHP'
                    <?php
                    function &foo(): array {
                        /** @var array $x */
                        static $x = [1, 2, 3];
                        return $x;
                    }
                    PHP,
            ],
            'returnByReferenceCallOnAUnionOfClassesThatBothReturnAReference' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        private int $v = 1;

                        public function &value(): int {
                            return $this->v;
                        }
                    }

                    final class B {
                        private int $w = 1;

                        public function &value(): int {
                            return $this->w;
                        }
                    }

                    function &f(A|B $x): int {
                        return $x->value();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnByReferenceCallOnAnIntersectionOneOfWhosePartsReturnsAReference' => [
                'code' => <<<'PHP'
                    <?php
                    interface I {
                        public function value(): int;
                    }

                    class A {
                        private int $v = 1;

                        public function &value(): int {
                            return $this->v;
                        }
                    }

                    function &f(A&I $x): int {
                        return $x->value();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'returnByReferenceCallOnAnIntersectionWhosePartReturningAReferenceIsLast' => [
                'code' => <<<'PHP'
                    <?php
                    interface I {
                        public function value(): int;
                    }

                    class A {
                        private int $v = 1;

                        public function &value(): int {
                            return $this->v;
                        }
                    }

                    function &f(I&A $x): int {
                        return $x->value();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'returnByReferenceCallThroughAMagicCallReturningByReference' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        private int $v = 1;

                        public function &value(): int {
                            return $this->v;
                        }
                    }

                    /** @method int value() */
                    final class B {
                        private int $w = 1;

                        /** @param list<mixed> $args */
                        public function &__call(string $name, array $args): int {
                            return $this->w;
                        }
                    }

                    function &f(B $x): int {
                        return $x->value();
                    }

                    function &g(A|B $x): int {
                        return $x->value();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnByReferenceItemOfAnArrayObjectOrOfWhatACallReturns' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param ArrayObject<string, int> $a */
                    function &item(ArrayObject $a): int {
                        return $a["k"];
                    }

                    /** @return list<int> */
                    function values(): array {
                        return [1];
                    }

                    function &first(): int {
                        return values()[0];
                    }
                    PHP,
            ],
            'returnByReferenceArrayItem' => [
                'code' => <<<'PHP'
                    <?php
                    final class Registry {
                        /** @var array<string, list<int>> */
                        private array $lists = ['a' => [1]];

                        /** @return list<int> */
                        public function &get(string $key): array {
                            return $this->lists[$key];
                        }
                    }
                    PHP,
            ],
            'returnByReferenceCallOfAFunctionThatReturnsAReference' => [
                'code' => <<<'PHP'
                    <?php
                    class Query {
                        /** @var array<string, int> */
                        private array $range = ['start' => 1];

                        /** @return array<string, int> */
                        public function &getRange(): array {
                            return $this->range;
                        }

                        public static function &shared(): array {
                            /** @var array $shared */
                            static $shared = [];
                            return $shared;
                        }
                    }

                    function &free(): array {
                        /** @var array $free */
                        static $free = [];
                        return $free;
                    }

                    final class PagedQuery extends Query {
                        /** @return array<string, int> */
                        #[\Override]
                        public function &getRange(): array {
                            return parent::getRange();
                        }

                        public function &viaStatic(): array {
                            return Query::shared();
                        }

                        public function &viaMethod(): array {
                            return $this->getRange();
                        }

                        public function &viaFunction(): array {
                            return free();
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'returnByReferenceOfAnItemOfAVariableRoot' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<string, int> $arr
                     */
                    function &item(array &$arr, string $k): int {
                        return $arr[$k];
                    }

                    /**
                     * @param array<string, array<string, int>> $arr
                     */
                    function &nestedItem(array &$arr, string $k): int {
                        return $arr[$k]['x'];
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'returnedReferenceAssignmentExpressionHasType' => [
                'code' => <<<'PHP'
                    <?php
                    final class ReferenceText {
                        public static string $value = 'hello';
                    }

                    function &textReference(): string {
                        return ReferenceText::$value;
                    }

                    function readAssignedReference(): string {
                        return ($value = &textReference());
                    }
                    PHP,
            ],
            'neverReturnType' => [
                'code' => '<?php
                    function exitProgram(bool $die): never
                    {
                        if ($die) {
                            die;
                        }

                        exit;
                    }

                    function throwError(): never
                    {
                        throw new Exception();
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'decimalIntStringTypes' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @param decimal-int-string $id
                     * @return array<non-decimal-int-string, int>
                     */
                    function ids(string $id): array {
                        throw new \\RuntimeException($id);
                    }

                    $a = ids("1");',
                'assertions' => [
                    '$a===' => 'array<non-decimal-int-string, int>',
                ],
            ],
            'nonEmptyStringLowercaseStringIntersection' => [
                'code' => '<?php
                    /**
                     * @return non-empty-string&lowercase-string
                     */
                    function lower(): string {
                        return "abc";
                    }

                    $a = lower();
                ',
                'assertions' => [
                    '$a===' => 'non-empty-lowercase-string',
                ],
            ],
            'nonEmptyStringLiteralStringIntersection' => [
                'code' => '<?php
                    /**
                     * @return non-empty-string&literal-string
                     */
                    function lit(): string {
                        return "abc";
                    }

                    $a = lit();
                ',
                'assertions' => [
                    '$a===' => 'non-empty-literal-string',
                ],
            ],
            'scalarAndConditionalIntersections' => [
                'code' => '<?php
                    /** @return lowercase-string&non-falsy-string */
                    function nonce(): string {
                        return "abc";
                    }

                    /** @return ($prefix is "" ? lowercase-string : string)&non-falsy-string */
                    function uniqueId(string $prefix = ""): string {
                        throw new RuntimeException();
                    }

                    /** @return int<0, max>&int<min, 10> */
                    function digit(): int {
                        return 5;
                    }

                    /** @return int-mask<1, 2>&int-mask<2, 4> */
                    function flags(): int {
                        return 2;
                    }

                    /**
                     * @param string&callable $callback
                     * @return callable-string
                     */
                    function callbackName($callback): string {
                        return $callback;
                    }

                    $a = nonce();
                    $b = uniqueId();
                    $c = uniqueId("ID-");
                    $d = digit();
                    $e = flags();',
                'assertions' => [
                    '$a===' => 'lowercase-string&non-falsy-string',
                    '$b===' => 'lowercase-string&non-falsy-string',
                    '$c===' => 'non-falsy-string',
                    '$d===' => 'int<0, 10>',
                    '$e===' => '0|2',
                ],
            ],
            'numericStringIntersections' => [
                'code' => '<?php
                    /**
                     * @return ($prefix is ""|numeric-string ? numeric-string : string)&non-falsy-string&($prefix is lowercase-string ? lowercase-string : string)
                     */
                    function uniqueId(string $prefix = ""): string {
                        throw new RuntimeException();
                    }

                    /**
                     * @return ($threshold is 0 ? lowercase-string&non-empty-string&numeric-string : lowercase-string&non-empty-string)
                     */
                    function sizeFormat(int $threshold = 0): string {
                        throw new RuntimeException();
                    }

                    $a = uniqueId();
                    $b = uniqueId("ID-");
                    $c = uniqueId("id-");
                    $d = sizeFormat();
                    $e = sizeFormat(1);',
                'assertions' => [
                    '$a===' => 'lowercase-string&non-falsy-string&numeric-string',
                    '$b===' => 'non-falsy-string',
                    '$c===' => 'lowercase-string&non-falsy-string',
                    '$d===' => 'lowercase-string&numeric-string',
                    '$e===' => 'non-empty-lowercase-string',
                ],
            ],
            'classConstantIntersections' => [
                'code' => '<?php
                    /** @return value-of<Flags::LIST>&int */
                    function a(): int {
                        return 1;
                    }

                    /** @return key-of<Flags::MAP>&string */
                    function b(): string {
                        return "a";
                    }

                    /** @return (Flags::A|Flags::B|Flags::C)&int<2, 5> */
                    function c(): int {
                        return 2;
                    }

                    /** @return int-mask-of<Flags::*>&int-mask<1, 2> */
                    function d(): int {
                        return 0;
                    }

                    final class Flags {
                        const A = 1;
                        const B = 2;
                        const C = 4;
                        const LIST = [1, 2, "x"];
                        const MAP = ["a" => 1, 5 => 2];
                    }

                    $a = a();
                    $b = b();
                    $c = c();
                    $d = d();',
                'assertions' => [
                    '$a===' => '1|2',
                    '$b===' => "'a'",
                    '$c===' => '2|4',
                    '$d===' => '0|1|2|3',
                ],
            ],
            'globalConstantWildcardIntersection' => [
                'code' => '<?php
                    /** @return PHP_URL_*&int<0, 2> */
                    function component(): int {
                        return PHP_URL_HOST;
                    }

                    $a = component();',
                'assertions' => [
                    '$a===' => '0|1|2',
                ],
            ],
            'templateInClassConstantIntersection' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $t
                     * @param-out value-of<Flags::LIST>&(T is int ? int : string) $out
                     */
                    function flag($t, mixed &$out): void {
                        $out = 1;
                    }

                    flag(5, $a);
                    flag("x", $b);

                    final class Flags {
                        const LIST = [1, 2, "x"];
                    }',
                'assertions' => [
                    '$a===' => '1|2',
                    '$b===' => "'x'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateInferredFromClassConstantIntersection' => [
                'code' => '<?php
                    interface Card {}

                    enum Suit implements Card {
                        case Hearts;
                        case Spades;
                    }

                    /**
                     * @template T of Card
                     * @param Suit::Hearts&T $card
                     * @return T
                     */
                    function card(Card $card): Card {
                        return $card;
                    }

                    $a = card(Suit::Hearts);',
                'assertions' => [
                    '$a===' => 'enum(Suit::Hearts)',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'mixedAndShapeIntersection' => [
                'code' => '<?php
                    /** @return mixed&array{a: int} */
                    function shape(): array {
                        throw new RuntimeException();
                    }

                    $a = shape();',
                'assertions' => [
                    '$a===' => 'array{a: int, ...<array-key, mixed>}',
                ],
            ],
            'genericArrayAndClassConstantShapeIntersection' => [
                'code' => '<?php
                    /** @return array<string, int>&Shapes::USER */
                    function user(): array {
                        throw new RuntimeException();
                    }

                    final class Shapes {
                        const USER = ["id" => 1];
                    }

                    $a = user();',
                'assertions' => [
                    '$a===' => 'array{id: 1, ...<string, int>}',
                ],
            ],
            'invalidClassConstantIntersectionIsIgnored' => [
                'code' => '<?php
                    /** @return Names::FOO&class-string */
                    function name(): string {
                        return "Foo";
                    }

                    final class Names {
                        const FOO = "Foo";
                    }

                    $a = name();
                    $b = is_string($a);',
                'assertions' => [
                    '$a===' => 'mixed',
                ],
                'ignored_issues' => ['InvalidDocblock', 'MixedAssignment'],
            ],
            'truthyAndFalsyNumericString' => [
                'code' => '<?php
                    /** @var numeric-string $s */
                    $s = "1";
                    /** @var lowercase-string&numeric-string $l */
                    $l = "1";
                    $t = null;
                    $f = null;
                    $u = null;
                    if ($s) {
                        $t = $s;
                    } else {
                        $f = $s;
                    }
                    if ($l) {
                        $u = $l;
                    }',
                'assertions' => [
                    '$t===' => 'non-falsy-string&numeric-string|null',
                    '$f===' => "'0'|null",
                    '$u===' => 'lowercase-string&non-falsy-string&numeric-string|null',
                ],
            ],
            'isNumericKeepsStringRefinements' => [
                'code' => '<?php
                    /** @var lowercase-string $s */
                    $s = "a";
                    /** @var lowercase-string&non-falsy-string $l */
                    $l = "a";
                    /** @var non-falsy-string $f */
                    $f = "a";
                    $a = null;
                    $b = null;
                    $c = null;
                    if (is_numeric($s)) {
                        $a = $s;
                    }
                    if (is_numeric($l)) {
                        $b = $l;
                    }
                    if (is_numeric($f)) {
                        $c = $f;
                    }',
                'assertions' => [
                    '$a===' => 'lowercase-string&numeric-string|null',
                    '$b===' => 'lowercase-string&non-falsy-string&numeric-string|null',
                    '$c===' => 'non-falsy-string&numeric-string|null',
                ],
            ],
            'truthyLowercaseStringIsNonFalsy' => [
                'code' => '<?php
                    /** @var lowercase-string $s */
                    $s = "a";
                    $t = null;
                    if ($s) {
                        $t = $s;
                    }',
                'assertions' => [
                    '$t===' => 'lowercase-string&non-falsy-string|null',
                ],
            ],
            'laravelStyleStrLowerConditionalReturnType' => [
                'code' => '<?php
                    /**
                     * @param string $value
                     * @return ($value is "" ? "" : non-empty-string&lowercase-string)
                     */
                    function lower(string $value): string {
                        return strtolower($value);
                    }

                    $a = lower("FOO");
                    /** @var "" $empty */
                    $empty = "";
                    $b = lower($empty);
                ',
                'assertions' => [
                    '$a===' => 'non-empty-lowercase-string',
                    '$b===' => "''",
                ],
            ],
            'objectShapePropertyNarrowedByIdenticalCheck' => [
                'code' => '<?php
                    /**
                     * @param object{n: string} $s
                     * @return non-empty-string
                     */
                    function f(object $s): string {
                        if ($s->n === "") {
                            throw new RuntimeException("empty-string");
                        }
                        return $s->n;
                    }',
                'assertions' => [],
            ],
            'objectCastOfAShapedArrayKeepsItsProperties' => [
                'code' => '<?php
                    /**
                     * @return object{a: int}
                     */
                    function test(): object {
                        return (object) ["a" => 1];
                    }',
            ],
            'objectCastOfAShapedArrayOrAScalarIsAStdClass' => [
                'code' => '<?php
                    /** @var array{a: int}|int $values */
                    $values = 1;
                    $object = (object) $values;',
                'assertions' => [
                    '$object' => 'stdClass',
                ],
            ],
            'objectCastOfAShapedArrayOrNullIsAStdClass' => [
                'code' => '<?php
                    /** @var array{a: int}|null $values */
                    $values = null;
                    $object = (object) $values;',
                'assertions' => [
                    '$object===' => 'stdClass',
                ],
            ],
            'objectCastOfAShapedArrayIsAnArgumentOfItsClassAndOfObject' => [
                'code' => '<?php
                    function takesStdClass(stdClass $o): void {}
                    function takesObject(object $o): void {}
                    /** @param object{a: int} $o */
                    function takesShape($o): void {}
                    /**
                     * @template T of object
                     * @param T $o
                     * @return T
                     */
                    function identity($o) {
                        return $o;
                    }

                    $o = (object) ["a" => 1];
                    takesStdClass($o);
                    takesObject($o);
                    takesShape($o);
                    $same = identity($o);',
                'assertions' => [
                    '$same===' => 'object{a:1}&stdClass',
                ],
            ],
            'objectCastOfAnUnshapedArrayIsAStdClass' => [
                'code' => '<?php
                    /** @param array<string, mixed> $values */
                    function f(array $values): stdClass {
                        return (object) $values;
                    }

                    function g(array $values): stdClass {
                        return (object) $values;
                    }

                    /** @param list<int> $values */
                    function h(array $values): stdClass {
                        return (object) $values;
                    }

                    function i(?array $values): stdClass {
                        return (object) $values;
                    }

                    function j(): stdClass {
                        return (object) [];
                    }

                    function k(): stdClass {
                        return (object) null;
                    }',
            ],
            'objectCastOfAnArrayOrAnObjectIsAnObject' => [
                'code' => '<?php
                    /** @param array<string, int>|object $value */
                    function f($value): void {
                        $object = (object) $value;
                    }

                    /** @var mixed $mixed */
                    $mixed = 1;
                    $object = (object) $mixed;',
                'assertions' => [
                    '$object===' => 'object',
                ],
            ],
            'objectCastOfAnInlineArrayInAnArrayFilterCallback' => [
                'code' => '<?php
                    $e = array_filter([(object) ["a" => 1], null], fn($i) => $i);',
                'assertions' => [
                    '$e===' => 'array<int<0, 1>, object{a:1}&stdClass>',
                ],
            ],
            'objectCastOfAScalarIsAStdClass' => [
                'code' => '<?php
                    function fromInt(): stdClass {
                        return (object) 1;
                    }',
            ],
            'objectCastOfAShapedArrayIsAStdClass' => [
                'code' => '<?php
                    function test(): stdClass {
                        return (object) ["string" => "string"];
                    }',
            ],
            'overridableMethodThatThrowsAfterAnotherStatementKeepsItsDeclaredReturnType' => [
                'code' => '<?php
                    class Logger {
                        public static function log(string $method): void {}
                    }

                    abstract class Base {
                        /** @return string */
                        public function doSomething() {
                            Logger::log(__METHOD__);

                            throw new Exception("Not supported.");
                        }
                    }',
            ],
            'overridableStaticMethodThatThrowsAfterAnotherStatementKeepsItsDeclaredReturnType' => [
                'code' => '<?php
                    class Logger {
                        public static function log(string $method): void {}
                    }

                    abstract class Base {
                        /** @return string */
                        public static function doSomething() {
                            Logger::log(__METHOD__);

                            throw new Exception("Not supported.");
                        }
                    }',
            ],
            'traitMethodOfAnOverridableClassThatThrowsAfterAnotherStatementKeepsTheReturnTypeOfTheInterface' => [
                'code' => '<?php
                    final class Logger {
                        public static function log(string $method): void {}
                    }

                    interface I {
                        /** @return string */
                        public function doSomething();
                    }

                    trait T {
                        public function doSomething() {
                            Logger::log(__METHOD__);

                            throw new Exception("Not supported.");
                        }
                    }

                    class C implements I {
                        use T;
                    }',
            ],
            'finalClassOverridesAGenericStaticReturnType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T of object */
                    final class Box
                    {
                        /** @param T $value */
                        public function __construct(public readonly object $value) {}
                    }

                    class Base
                    {
                        /** @return Box<static> */
                        public function box(): Box
                        {
                            return new Box($this);
                        }
                    }

                    final class Leaf extends Base
                    {
                        /** @return Box<static> */
                        #[\Override]
                        public function box(): Box
                        {
                            return parent::box();
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'finalClassOverridesAGenericThisReturnType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T of object */
                    final class Box
                    {
                        /** @param T $value */
                        public function __construct(public readonly object $value) {}
                    }

                    class Base
                    {
                        /** @return Box<static> */
                        public function box(): Box
                        {
                            return new Box($this);
                        }
                    }

                    final class Leaf extends Base
                    {
                        /** @return Box<$this> */
                        #[\Override]
                        public function box(): Box
                        {
                            return parent::box();
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'functionEndingAfterExhaustiveTypeChecksNeedsNoReturn' => [
                'code' => '<?php
                    function h(int|string $x): int {
                        if (is_int($x)) {
                            return 1;
                        }
                        if (is_string($x)) {
                            return 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
                'php_version' => '8.0',
            ],
            'methodEndingAfterExhaustiveTypeChecksNeedsNoReturn' => [
                'code' => '<?php
                    final class C {
                        public function get(int|string $x): int {
                            if (is_int($x)) {
                                return 1;
                            }
                            if (is_string($x)) {
                                return 2;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition'],
                'php_version' => '8.0',
            ],
            'unionOfThisAndStaticStaysStatic' => [
                'code' => '<?php
                    class A {
                        /** @return static */
                        public function me() {
                            return $this;
                        }

                        /** @return static */
                        public function pick(bool $f) {
                            return $f ? $this : $this->me();
                        }
                    }',
            ],
            'allowLessSpecificReturnTypeForAMethodThatCanBeOverridden' => [
                'code' => '<?php
                    class Repository {
                        public function find(): ?string {
                            return "a";
                        }
                    }

                    trait Finds {
                        final public function find(): ?string {
                            return "a";
                        }
                    }

                    final class UsesFinds {
                        use Finds;
                    }

                    /** @final */
                    class FinalInItsDocblock {
                        public function find(): ?string {
                            return "a";
                        }
                    }',
            ],
            'allowLessSpecificReturnTypeForAMethodOfAFinalClassOverridingOne' => [
                'code' => '<?php
                    interface Finder {
                        public function find(): ?string;
                    }

                    abstract class Repository {
                        abstract public function findAll(): ?array;
                    }

                    final class Users extends Repository implements Finder {
                        public function find(): ?string {
                            return "a";
                        }

                        public function findAll(): ?array {
                            return [];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingOverrideAttribute'],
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
            'inheritedNeverOfATemplatedParentRequiresAWayNotToReturn' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base
                    {
                        /** @return T|string|never */
                        abstract public function get();
                    }

                    /** @template-extends Base<int> */
                    final class Child extends Base
                    {
                        public function get()
                        {
                            return 1;
                        }
                    }',
                'error_message' => 'MoreSpecificReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:41',
            ],
            'inheritedNeverOfAParentExtendedWithNeverRequiresAWayNotToReturn' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base
                    {
                        /** @return T|string|never */
                        abstract public function get();
                    }

                    /** @template-extends Base<never> */
                    final class Child extends Base
                    {
                        public function get()
                        {
                            return "a";
                        }
                    }',
                'error_message' => 'MoreSpecificReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:41',
            ],
            'inheritedNeverBesideATemplateAloneRequiresAWayNotToReturn' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Base
                    {
                        /** @return T|never */
                        abstract public function get();
                    }

                    /** @template-extends Base<int> */
                    final class Child extends Base
                    {
                        public function get()
                        {
                            return 1;
                        }
                    }',
                'error_message' => 'MoreSpecificReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:41',
            ],
            'mixedDocblockOfAVoidFunctionDoesNotHideAReturnedValue' => [
                'code' => '<?php
                    /** @return mixed */
                    function m(int $a): void {
                        return $a;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
                'error_levels' => ['MismatchingDocblockReturnType', 'InvalidReturnType'],
            ],
            'misplacedVarAboveReturn' => [
                'code' => '<?php
                    function f(int $x): int {
                        /** @var $x int */
                        return $x;
                    }',
                'error_message' => 'MissingDocblockType',
            ],
            'mixedDocblockOfAVoidMethodIsMismatching' => [
                'code' => '<?php
                    final class A {
                        /** @return non-empty-mixed */
                        public function m(): void {}
                    }',
                'error_message' => 'MismatchingDocblockReturnType',
            ],
            'mixedValueWithACheckedKeyMayBeAnObject' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value): array {
                        /** @psalm-suppress MixedArrayAccess */
                        if (isset($value["name"]) && $value["name"] === "x") {
                            return $value;
                        }

                        return [];
                    }',
                'error_message' => 'MixedReturnTypeCoercion',
            ],
            'mixedValueCheckedToBeAnObjectIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value): array {
                        if ($value instanceof ArrayObject) {
                            return $value;
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedObjectWithACheckedKeyOrAnArrayIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value, bool $b): array {
                        if (isset($value["a"]) && is_object($value)) {
                            return $b ? $value : [];
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedValueWithACheckedKeyThatIsNoArrayOrAnArrayIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value, bool $b): array {
                        if (isset($value["a"]) && !is_array($value)) {
                            return $b ? $value : [];
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedCountableWithACheckedKeyOrAnArrayIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value, bool $b): array {
                        if (isset($value["a"]) && $value instanceof Countable) {
                            return $b ? $value : [];
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedValueWithACheckedKeyThatIsNotIterableOrAnArrayIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value, bool $b): array {
                        if (isset($value["a"]) && !is_iterable($value)) {
                            return $b ? $value : [];
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedCallableObjectWithACheckedKeyOrAnArrayIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value, bool $b): array {
                        if (isset($value["a"]) && !is_array($value) && is_callable($value)) {
                            return $b ? $value : [];
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedObjectWithACheckedKeyIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value): array {
                        if (isset($value["a"]) && is_object($value)) {
                            return $value;
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedValueCheckedToBeAnArrayOrAnObjectIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value): array {
                        if ((is_array($value) || $value instanceof ArrayAccess) && isset($value["a"])) {
                            return $value;
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedValueWithACheckedKeyOrAnArrayAccessIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value, ArrayAccess $object, bool $b): array {
                        /** @psalm-suppress MixedArrayAccess */
                        if (isset($value["a"]) && $value["a"] === "x") {
                            return $b ? $value : $object;
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MissingTypeArguments'],
            ],
            'mixedValueWithACheckedKeyMayBeReplacedByAnArrayAccess' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value, ?ArrayAccess $object): array {
                        /** @psalm-suppress MixedArrayAccess */
                        if (isset($value["a"]) && $value["a"] === "x") {
                            if ($object !== null) {
                                $value = $object;
                            }

                            return $value;
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MissingTypeArguments'],
            ],
            'mixedValueWithACheckedKeyOrAClassOfArrayAccessIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int> */
                    abstract class Bag implements ArrayAccess {}

                    /** @param mixed $value */
                    function f($value, Bag $object, bool $b): array {
                        /** @psalm-suppress MixedArrayAccess */
                        if (isset($value["a"]) && $value["a"] === "x") {
                            return $b ? $value : $object;
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'classOfArrayAccessOrMixedValueWithACheckedKeyIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int> */
                    abstract class Bag implements ArrayAccess {}

                    /** @param mixed $value */
                    function f($value, Bag $object, bool $b): array {
                        /** @psalm-suppress MixedArrayAccess */
                        if (isset($value["a"]) && $value["a"] === "x") {
                            return $b ? $object : $value;
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedValueWithACheckedKeyOrAnInterfaceOfArrayAccessIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @extends ArrayAccess<string, int> */
                    interface Bag extends ArrayAccess {}

                    /** @param mixed $value */
                    function f($value, Bag $object, bool $b): array {
                        /** @psalm-suppress MixedArrayAccess */
                        if (isset($value["a"]) && $value["a"] === "x") {
                            return $b ? $value : $object;
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'interfaceOfArrayAccessOrMixedValueWithACheckedKeyIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @extends ArrayAccess<string, int> */
                    interface Bag extends ArrayAccess {}

                    /** @param mixed $value */
                    function f($value, Bag $object, bool $b): array {
                        /** @psalm-suppress MixedArrayAccess */
                        if (isset($value["a"]) && $value["a"] === "x") {
                            return $b ? $object : $value;
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedValueWithACheckedKeyOrAnArrayIsNotTheDeclaredObject' => [
                'code' => '<?php
                    /** @param mixed $value */
                    function f($value, bool $b): ArrayObject {
                        /** @psalm-suppress MixedArrayAccess */
                        if (isset($value["a"]) && $value["a"] === "x") {
                            return $b ? $value : [1];
                        }

                        return new ArrayObject();
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MissingTypeArguments'],
            ],
            'mixedValueWithACheckedKeyFitsNeitherType' => [
                'code' => '<?php
                    /**
                     * @param mixed $value
                     * @return list<int>|DateTime
                     */
                    function f($value) {
                        /** @psalm-suppress MixedArrayAccess */
                        if (isset($value["a"]) && $value["a"] === "x") {
                            return $value;
                        }

                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'arrayAccessIsNotTheDeclaredArray' => [
                'code' => '<?php
                    /** @param ArrayAccess<string, mixed>|array{name: string} $value */
                    function f($value): array {
                        return $value;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedDocblockOfANeverFunctionIsMismatching' => [
                'code' => '<?php
                    /** @return mixed */
                    function fail(): never {
                        throw new Exception();
                    }',
                'error_message' => 'MismatchingDocblockReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'selfDocblockForStaticSignatureOfAFinalMethodOfAnExtensibleClass' => [
                'code' => '<?php
                    class Impl {
                        /** @return self */
                        final public function ret(): static {
                            return $this;
                        }
                    }',
                'error_message' => 'MismatchingDocblockReturnType',
            ],
            'narrowerSelfDocblockForStaticSignatureOfAFinalClassStillChecksTheBody' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @return self<int> */
                        public function f(): static {
                            return new self("a");
                        }
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36 - Type \'a\''
                    . ' should be a subtype of int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'emptyArrayReturnedForAListShapeWithRequiredElements' => [
                'code' => '<?php
                    /** @return list{int, int} */
                    function ret(): array {
                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'emptyArrayPassedForAListShapeWithRequiredElements' => [
                'code' => '<?php
                    /** @param array{int, int} $x */
                    function arg(array $x): void {}

                    arg([]);',
                'error_message' => 'InvalidArgument',
            ],
            'returnTypeDocumentedByTheImplementationIsStillCheckedAgainstTheParent' => [
                'code' => '<?php
                    final class Message {}

                    interface Handler {
                        /** @return list<Message> */
                        public function handle(string $node): array;
                    }

                    final class LeafHandler implements Handler {
                        /**
                         * @param string $node
                         * @return array<int, Message>
                         */
                        #[Override]
                        public function handle(string $node): array {
                            return [];
                        }
                    }',
                'error_message' => 'LessSpecificImplementedReturnType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'returnTypeOfTwoInterfacesThatDocumentDifferentOnesIsNotInherited' => [
                'code' => '<?php
                    interface First {
                        /** @return class-string<First> */
                        public function getClass(): string;
                    }

                    interface Second {
                        /** @return class-string */
                        public function getClass(): string;
                    }

                    final class Handler implements First, Second {
                        #[Override]
                        public function getClass(): string {
                            return First::class;
                        }
                    }',
                'error_message' => 'LessSpecificImplementedReturnType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'returnTypeOfTwoGenericInterfacesResolvingToDifferentOnesIsNotInherited' => [
                'code' => '<?php
                    /** @template T */
                    interface First {
                        /** @return T */
                        public function get(): mixed;
                    }

                    /** @template T */
                    interface Second {
                        /** @return T */
                        public function get(): mixed;
                    }

                    /**
                     * @implements First<int>
                     * @implements Second<string>
                     */
                    final class Holder implements First, Second {
                        #[Override]
                        public function get(): mixed {
                            return 1;
                        }
                    }',
                'error_message' => 'LessSpecificImplementedReturnType',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'doWhileBodyContinuingToAFalseCondition' => [
                'code' => '<?php
                    function f(int $i): string {
                        do {
                            if ($i > 0) {
                                continue;
                            }
                            return "a";
                        } while (false);
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'doWhileBodyBreaking' => [
                'code' => '<?php
                    function f(int $i): string {
                        do {
                            if ($i > 0) {
                                break;
                            }
                            return "a";
                        } while (false);
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'foreachOverAPossiblyEmptyListAlwaysReturning' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l): int {
                        foreach ($l as $x) {
                            return $x;
                        }
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'foreachOverAShapeWithOnlyOptionalKeysAlwaysReturning' => [
                'code' => '<?php
                    /** @param array{a?: int} $a */
                    function f(array $a): int {
                        foreach ($a as $x) {
                            return $x;
                        }
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'foreachOverAPossiblyEmptyIteratorAlwaysReturning' => [
                'code' => '<?php
                    /** @param non-empty-list<int>|ArrayIterator<int, int> $l */
                    function f($l): int {
                        foreach ($l as $x) {
                            return $x;
                        }
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'foreachOverANonEmptyArrayLeftByGoto' => [
                'code' => '<?php
                    function f(bool $b): int {
                        foreach ([1] as $_x) {
                            if ($b) {
                                goto end;
                            }
                            return 1;
                        }
                        end:
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'thisOfAFinalClassIsNotAnInterfaceItDoesNotImplementIntersectedWithStatic' => [
                'code' => '<?php
                    interface I {}

                    final class A {
                        /** @return I&static */
                        public function get(): object {
                            return $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'thisOfAFinalClassIsNotAGenericInterfaceWithOtherTypeArguments' => [
                'code' => '<?php
                    /** @template T */
                    interface I {}

                    /** @implements I<int> */
                    final class A implements I {
                        /** @return I<string>&static */
                        public function get(): I {
                            return $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'classIntersectedWithAnInterfaceIsNotReturnedAsStatic' => [
                'code' => '<?php
                    interface Marker {}

                    class Base {
                        /** @param Marker&Base $other */
                        public function get(object $other): static {
                            return $other;
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticOfAnotherClassIntersectedWithAnInterfaceIsNotReturnedAsStatic' => [
                'code' => '<?php
                    interface Marker {}

                    abstract class Other {
                        /** @return Marker&static */
                        abstract public function marked(): static;
                    }

                    class Base {
                        public function get(Other $other): static {
                            return $other->marked();
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'thisIsNotAnInterfaceItsClassDoesNotImplementIntersectedWithStatic' => [
                'code' => '<?php
                    interface Marker {}

                    class Base {
                        /** @return Marker&static */
                        public function get(): static {
                            return $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'doWhileLeftByGoto' => [
                'code' => '<?php
                    function f(bool $b): int {
                        do {
                            if ($b) {
                                goto end;
                            }
                            return 1;
                        } while ($b);
                        end:
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'foreachOverANonEmptyListBreakingOutOfTwoLoops' => [
                'code' => '<?php
                    /** @param non-empty-list<int> $l */
                    function f(array $l): int {
                        foreach ($l as $x) {
                            foreach ($l as $_y) {
                                break 2;
                            }
                            return $x;
                        }
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'infiniteLoopLeftByABreakOfAnInnerLoop' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function f(array $l): int {
                        while (true) {
                            foreach ($l as $x) {
                                if ($x > 3) {
                                    break 2;
                                }
                            }
                        }
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'infiniteLoopLeftByGoto' => [
                'code' => '<?php
                    function f(bool $b): int {
                        while (true) {
                            if ($b) {
                                goto end;
                            }
                        }
                        end:
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'infiniteForLeftByGoto' => [
                'code' => '<?php
                    function f(bool $b): int {
                        for (;;) {
                            if ($b) {
                                goto end;
                            }
                        }
                        end:
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'infiniteLoopLeftByTheFirstOfTwoCatches' => [
                'code' => '<?php
                    function g(): int {
                        return random_int(0, 1);
                    }

                    function f(): int {
                        while (true) {
                            try {
                                return g();
                            } catch (LogicException $_e) {
                                break;
                            } catch (RuntimeException $_e) {
                                echo "again";
                            }
                        }
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'infiniteLoopLeftByAFinally' => [
                'code' => '<?php
                    function f(): int {
                        while (true) {
                            try {
                                return random_int(0, 1);
                            } finally {
                                break;
                            }
                        }
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'infiniteLoopAFinallyMayLeave' => [
                'code' => '<?php
                    function f(bool $b): int {
                        while (true) {
                            try {
                                echo random_int(0, 1);
                            } finally {
                                if ($b) {
                                    break;
                                }
                            }
                        }
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'forThatMayNotBeEnteredAlwaysReturning' => [
                'code' => '<?php
                    function f(int $n): int {
                        for ($i = 0; $i < $n; $i++) {
                            return $i;
                        }
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'forThatIsAlwaysEnteredMayBreak' => [
                'code' => '<?php
                    function f(bool $b): int {
                        for ($i = 0; $i < 3; $i++) {
                            if ($b) {
                                break;
                            }
                            return $i;
                        }
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'forThatIsAlwaysEnteredMayContinue' => [
                'code' => '<?php
                    function f(bool $b): int {
                        for ($i = 0; $i < 3; $i++) {
                            if ($b) {
                                continue;
                            }
                            return $i;
                        }
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'blockThatMayNotReturn' => [
                'code' => '<?php
                    function f(bool $b): int {
                        {
                            if ($b) {
                                return 1;
                            }
                        }
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'switchOfATraitMethodMatchesEveryValueOfOnlyOneClass' => [
                'code' => '<?php
                    trait T {
                        public function f(): int {
                            switch ($this->x) {
                                case "a":
                                    return 1;
                            }
                        }
                    }

                    final class A {
                        use T;

                        /** @var "a" */
                        private string $x = "a";
                    }

                    final class B {
                        use T;

                        /** @var "a"|"b" */
                        private string $x = "a";
                    }',
                'error_message' => 'Not all code paths of T::f end in a return statement',
            ],
            'gotoAfterAReturn' => [
                'code' => '<?php
                    function f(bool $b): int {
                        if ($b) {
                            goto end;
                        }
                        return 1;
                        end:
                    }',
                'error_message' => 'Not all code paths of f end in a return statement',
            ],
            'variableUnsetBeforeJumpingBackIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): int {
                        $x = 1;
                        start:
                        if (rand(0, 1)) {
                            unset($x);
                            goto start;
                        }
                        return $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableOnlyDefinedBeforeJumpingBackIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(): int {
                        start:
                        if (rand(0, 1)) {
                            $x = 1;
                            goto start;
                        }
                        return $x;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'variableSkippedByAGotoToAClosureLabelWithTheNameOfAnOuterOneIsPossiblyUndefined' => [
                'code' => '<?php
                    function f(bool $b): Closure {
                        end:
                        return function () use ($b): int {
                            if ($b) {
                                goto end;
                            } else {
                                $x = 1;
                            }
                            end:
                            return $x;
                        };
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'codeAfterALabelIsAnalysedWhenEveryBranchBeforeItJumpsBackOrThrows' => [
                'code' => '<?php
                    function f(int $i): int {
                        start:
                        $x = "a";
                        if ($i === 1) {
                            goto end;
                        }
                        if ($i === 2) {
                            goto start;
                        } else {
                            throw new Exception();
                        }
                        end:
                        return $x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'codeAfterALabelIsAnalysedWhenTheTryBeforeItReturnsAndItsCatchJumpsBack' => [
                'code' => '<?php
                    /** @param Closure(): int $c */
                    function f(int $i, Closure $c): int {
                        start:
                        $x = "a";
                        if ($i === 1) {
                            goto end;
                        }
                        try {
                            return $c();
                        } catch (Exception $e) {
                            goto start;
                        }
                        end:
                        return $x;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'objectCastOfAnArrayIsNotAnotherClass' => [
                'code' => '<?php
                    function takesArrayObject(ArrayObject $o): void {}

                    takesArrayObject((object) ["a" => 1]);',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'methodOfAnAnonymousClassThatThrowsAfterAnotherStatementIsInvalid' => [
                'code' => '<?php
                    class Logger {
                        public static function log(string $method): void {}
                    }

                    $o = new class {
                        /** @return string */
                        public function f() {
                            Logger::log(__METHOD__);

                            throw new Exception("x");
                        }
                    };',
                'error_message' => 'InvalidReturnType',
            ],
            'switchWithADefaultInTheMiddleThatFallsThroughIntoACaseThatDoesNotEnd' => [
                'code' => '<?php
                    function classify(int $x): int {
                        switch ($x) {
                            default:
                                echo "x";
                            case 1:
                                echo "one";
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'switchWithADefaultInTheMiddleFollowedByABreak' => [
                'code' => '<?php
                    function classify(int $x): int {
                        switch ($x) {
                            default:
                                echo "x";
                            case 1:
                                return 1;
                            case 2:
                                break;
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'switchDefaultThatFallsThroughWithoutReturning' => [
                'code' => '<?php
                    function classify(int $value): int {
                        switch ($value) {
                            case 0:
                                return 1;
                            default:
                                echo "Other value";
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'switchCaseThatFallsThroughIntoADefaultWithoutReturning' => [
                'code' => '<?php
                    function classify(int $value): int {
                        switch ($value) {
                            case 0:
                                return 1;
                            case 1:
                                echo "one";
                            default:
                                echo "other";
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'switchDefaultThatBreaksWithoutReturning' => [
                'code' => '<?php
                    function classify(int $value): int {
                        switch ($value) {
                            case 0:
                                return 1;
                            default:
                                break;
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'finalMethodOfASubclassableClassKeepsItsStaticReturnType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T of object */
                    final class Box
                    {
                        /** @param T $value */
                        public function __construct(public readonly object $value) {}
                    }

                    class Base
                    {
                        /** @return Box<Mid> */
                        public function box(): Box
                        {
                            return new Box(new Mid());
                        }
                    }

                    class Mid extends Base
                    {
                        /** @return Box<static> */
                        #[\Override]
                        final public function box(): Box
                        {
                            return new Box($this);
                        }
                    }
                    PHP,
                'error_message' => 'ImplementedReturnTypeMismatch',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'docblockStringLiteralWithAUnicodeEscapeThatOverflowsAnInt' => [
                'code' => '<?php
                    /** @return "\u{FFFFFFFFFFFFFFFF}" */
                    function overflow(): string {
                        return "";
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'docblockStringLiteralWithATooLargeUnicodeEscape' => [
                'code' => '<?php
                    /** @return "\u{110000}" */
                    function tooLarge(): string {
                        return "";
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'docblockStringLiteralWithEscapeSequenceIsNotTheBackslashAndLetter' => [
                'code' => '<?php
                    /** @return "\t" */
                    function tab(): string {
                        return "\\\\t";
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'sealedShapeMissingARequiredKeyReturned' => [
                'code' => '<?php
                    class Base {}
                    final class Child extends Base {}

                    /**
                     * @param array{a: Base} $a
                     * @return array{a: Child, b: int}
                     */
                    function f(array $a): array {
                        return $a;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'arrayOfLiteralKeysWithNeverValuesIsNoNonEmptyShape' => [
                'code' => '<?php
                    /**
                     * @param array<"from", never> $a
                     * @return array{from: bool}
                     */
                    function f(array $a): array {
                        return $a;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'shapeReturnStatementNamesEachKeyThatDoesNotFit' => [
                'code' => '<?php
                    /** @return array{a: int, b: string} */
                    function f(): array {
                        return ["a" => "x"];
                    }',
                'error_message' => 'for f' . "\n"
                    . '  key \'b\' is missing' . "\n"
                    . '  offset \'a\' expects int, \'x\' provided',
            ],
            'shapeReturnTypeNamesEachKeyThatDoesNotFit' => [
                'code' => '<?php
                    /** @return array{a: int, b: string} */
                    function f(): array {
                        return ["a" => "x"];
                    }',
                'error_message' => 'got \'array{a: \'x\'}\'' . "\n"
                    . '  key \'b\' is missing' . "\n"
                    . '  offset \'a\' expects int, \'x\' provided',
                'error_levels' => ['InvalidReturnStatement'],
            ],
            'generatorReturnsImplicitlyOnAPath' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, string> */
                    function foo(bool $r): Generator {
                        if ($r) {
                            return "string";
                        }

                        yield 1;
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33 - Not all code paths of foo end in a return statement, the generator return type string expected',
            ],
            'pureGeneratorReturnsImplicitlyOnAPath' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @return Generator<int, int, mixed, string>
                     */
                    function foo(bool $r): Generator {
                        if ($r) {
                            return "string";
                        }

                        yield 1;
                    }',
                'error_message' => 'Not all code paths of foo end in a return statement, the generator return type string expected',
            ],
            'wrongReturnForTheNullableTypeOfATraitMethod' => [
                'code' => '<?php
                    trait T {
                        public function count(): ?int {
                            return [];
                        }
                    }

                    final class A {
                        use T;
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:50',
            ],
            'wrongYieldForTheNullableTypeOfAMethodOfAChildClass' => [
                'code' => '<?php
                    class A {}

                    final class B extends A {
                        /** @return iterable<int, int>|null */
                        public function ids(): ?iterable {
                            yield "a";
                        }
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:37',
            ],
            'wrongYieldForTheNullableTypeOfAnInterfaceMethod' => [
                'code' => '<?php
                    interface I {
                        /** @return iterable<int, int>|null */
                        public function ids();
                    }

                    final class A implements I {
                        public function ids() {
                            yield "a";
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'voidNeverDeclaredWithOnlyAnImplicitReturn' => [
                'code' => '<?php
                    /**
                     * @return void|never
                     */
                    function foo() {
                        if (rand(0, 10) > 5) {
                            echo "hello";
                        }
                    }',
                'error_message' => 'MoreSpecificReturnType',
            ],
            'missingReturnTypeAfterACallThatMayNotReturn' => [
                'code' => '<?php
                    /** @return int|never */
                    function check(bool $b) {
                        if ($b) {
                            exit(1);
                        }

                        return 1;
                    }

                    function foo(bool $b) {
                        check($b);

                        return "x";
                    }',
                'error_message' => 'MissingReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:30 - Method foo does not have a return type, expecting \'x',
            ],
            'missingReturnTypeShowsTheTypeArgumentsOfANewObject' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T ...$items */
                        public function __construct(mixed ...$items) { $this->items = array_values($items); }

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }

                    function box() {
                        return new Box(1);
                    }',
                'error_message' => 'Method box does not have a return type, expecting Box<1',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'missingReturnTypeShowsTheValuesAnObjectWasGivenLater' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T ...$items */
                        public function __construct(mixed ...$items) { $this->items = array_values($items); }

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }

                    function box() {
                        $box = new Box(1);
                        $box->add("a");
                        return $box;
                    }',
                'error_message' => 'Method box does not have a return type, expecting Box<\'a\'|1',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'missingReturnTypeShowsTheTypeArgumentsOfTheResultOfACall' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T ...$items */
                        public function __construct(mixed ...$items) { $this->items = array_values($items); }

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }

                    /**
                     * @template V
                     * @param V $item
                     * @return Box<V>
                     */
                    function make(mixed $item): Box { return new Box($item); }

                    function box() {
                        return make(1);
                    }',
                'error_message' => 'Method box does not have a return type, expecting Box<1',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'missingReturnTypeShowsTheTypeArgumentsOfAnObjectInAnArray' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T ...$items */
                        public function __construct(mixed ...$items) { $this->items = array_values($items); }

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }

                    function box() {
                        return ["box" => new Box(new Box(1))];
                    }',
                'error_message' => 'Method box does not have a return type, expecting array{box: Box<Box<1',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'lessSpecificReturnTypeShowsTheTypeArgumentsOfANewObject' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T ...$items */
                        public function __construct(mixed ...$items) { $this->items = array_values($items); }

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }

                    function box(): ?object {
                        return new Box(1);
                    }',
                'error_message' => 'The inferred return type \'Box<1>\' for box is more specific than the declared return type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'lessSpecificReturnTypeOfAnObjectHoldingItself' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T ...$items */
                        public function __construct(mixed ...$items) { $this->items = array_values($items); }

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }

                    function box(): ?object {
                        $box = new Box(1);
                        $box->add($box);
                        return $box;
                    }',
                'error_message' => 'The inferred return type \'Box<1|Box<mixed>>\' for box is more specific than the declared return type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'lessSpecificReturnTypeOfObjectsHoldingEachOther' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T ...$items */
                        public function __construct(mixed ...$items) { $this->items = array_values($items); }

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }

                    function box(): ?object {
                        $a = new Box(1);
                        $b = new Box(2);
                        $a->add($b);
                        $b->add($a);
                        return $a;
                    }',
                'error_message' => 'The inferred return type \'Box<1|Box<2|Box<mixed>>>\' for box is more specific than the declared return type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'moreSpecificNeverReturnTypeShowsTheTypeArgumentsOfANewObject' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T ...$items */
                        public function __construct(mixed ...$items) { $this->items = array_values($items); }

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }

                    /** @return Box<int>|never */
                    function box(): Box {
                        return new Box(1);
                    }',
                'error_message' => 'The declared return type \'Box<int>|never\' for box is more specific than the inferred return type \'Box<int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'missingReturnTypeOfAGeneratorYieldingAfterACallThatMayNotReturn' => [
                'code' => '<?php
                    /** @return void|never */
                    function stop() {
                        if (rand(0, 10) > 5) {
                            exit;
                        }
                    }

                    function gen() {
                        stop();
                        yield 1;
                    }',
                'error_message' => 'Method gen does not have a return type, expecting Generator<int, 1, mixed, null',
            ],
            'missingReturnTypeOfAGeneratorWhoseYieldIsUnreachable' => [
                'code' => '<?php
                    function gen() {
                        return;
                        yield 1;
                    }',
                'error_message' => 'Method gen does not have a return type, expecting Generator<never, never, mixed, null',
            ],
            'missingVoidReturnTypeAfterACallThatMayNotReturn' => [
                'code' => '<?php
                    /** @return void|never */
                    function stop() {
                        if (rand(0, 10) > 5) {
                            exit;
                        }
                    }

                    function foo() {
                        stop();

                        return;
                    }',
                'error_message' => 'Method foo does not have a return type, expecting void',
            ],
            'voidNeverDeclaredWithOnlyAnImplicitReturnInAMethod' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return void|never
                         */
                        public function foo() {
                            echo "hello";
                        }
                    }',
                'error_message' => 'MoreSpecificReturnType',
            ],
            'voidNeverDeclaredWithOnlyAnExplicitReturn' => [
                'code' => '<?php
                    /**
                     * @return void|never
                     */
                    function foo() {
                        if (rand(0, 10) > 5) {
                            return;
                        }
                    }',
                'error_message' => 'MoreSpecificReturnType',
            ],
            'nativeArrayReturnTypeMustRespectTheInheritedIterableDocblock' => [
                'code' => '<?php
                    abstract class Base {
                        /** @return iterable<int, stdClass> */
                        abstract public function items(): iterable;
                    }

                    final class Child extends Base {
                        public function items(): array {
                            return [3, 4];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'iterableDocblockReturnTypeOfNativeObjectRejectsANonIterableObject' => [
                'code' => '<?php
                    interface FooInterface {
                        /**
                         * @return iterable
                         */
                        public function foo(): object|array {
                            return new A();
                        }
                    }

                    final class A {}',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectIsNotAcceptedWhereAnIterableIsExpected' => [
                'code' => '<?php
                    function takesIterable(iterable $items): void {
                        foreach ($items as $_) {
                            echo 1;
                        }
                    }

                    function test(object $object): void {
                        takesIterable($object);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'neverFunctionWithALoopThatBreaks' => [
                'code' => '<?php
                    function run(): never {
                        while (true) {
                            if (random_int(0, 9) === 0) {
                                break;
                            }
                        }
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'neverFunctionWithAFiniteLoop' => [
                'code' => '<?php
                    function run(): never {
                        while (random_int(0, 9) > 0) {}
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unrepresentableScalarIntersection' => [
                'code' => '<?php
                    /** @return literal-string&lowercase-string */
                    function f(): string {
                        return "1";
                    }',
                'error_message' => 'Psalm has no type for the intersection of literal-string and lowercase-string',
            ],
            'nonFalsyNumericStringRejectsZero' => [
                'code' => '<?php
                    /** @param non-falsy-string&numeric-string $s */
                    function f(string $s): void {}
                    f("0");',
                'error_message' => 'InvalidArgument',
            ],
            'genericArrayAndAShapeWithAKeyItDoesNotAllowInAParamDocblock' => [
                'code' => '<?php
                    /** @param array<int, string>&array{user_id: int} $b */
                    function b($b): void {
                        echo "";
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32'
                    . ' - No value has all the types of the intersection',
            ],
            'genericListAndAShapeWithAStringKeyInAParamDocblock' => [
                'code' => '<?php
                    /** @param list<int>&array{user_id: int} $a */
                    function a($a): void {
                        echo "";
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32'
                    . ' - No value has all the types of the intersection',
            ],
            'emptyGenericArrayAndClassConstantShapeIntersection' => [
                'code' => '<?php
                    /** @return array<int, int>&Shapes::USER */
                    function user(): array {
                        throw new RuntimeException();
                    }

                    final class Shapes {
                        const USER = ["id" => 1];
                    }',
                'error_message' => 'No value has all the types of the intersection',
            ],
            'emptyClassConstantIntersection' => [
                'code' => '<?php
                    /** @return Flags::A&int<2, 5> */
                    function f(): int {
                        throw new RuntimeException();
                    }

                    final class Flags {
                        const A = 1;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33',
            ],
            'unrepresentableClassConstantIntersection' => [
                'code' => '<?php
                    /** @return Names::FOO&class-string */
                    function name(): string {
                        return "Foo";
                    }

                    final class Names {
                        const FOO = "Foo";
                    }',
                'error_message' => "Psalm has no type for the intersection of 'Foo' and class-string",
            ],
            'templateAndClassConstantIntersection' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $t
                     * @return value-of<Flags::LIST>&T
                     */
                    function flag(int $t) {
                        return $t;
                    }

                    final class Flags {
                        const LIST = [1, 2];
                    }',
                'error_message' => 'Psalm has no type for the intersection of',
            ],
            'emptyClassConstantIntersectionParam' => [
                'code' => '<?php
                    /** @param Flags::A&string $flag */
                    function f($flag): void {}

                    final class Flags {
                        const A = 1;
                    }',
                'error_message' => 'No value has all the types of the intersection',
            ],
            'emptyScalarIntersection' => [
                'code' => '<?php
                    /** @return int<0, 5>&int<6, 10> */
                    function f(): int {
                        return 1;
                    }',
                'error_message' => 'No value has all the types of the intersection',
            ],
            'wrongReturnType1' => [
                'code' => '<?php
                    function fooFoo(): string {
                        return 5;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'wrongReturnType2' => [
                'code' => '<?php
                    function fooFoo(): string {
                        return rand(0, 5) ? "hello" : null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'wrongReturnTypeInNamespace1' => [
                'code' => '<?php
                    namespace bar;

                    function fooFoo(): string {
                        return 5;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'wrongReturnTypeInNamespace2' => [
                'code' => '<?php
                    namespace bar;

                    function fooFoo(): string {
                        return rand(0, 5) ? "hello" : null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'missingReturnType' => [
                'code' => '<?php
                    function fooFoo() {
                        return rand(0, 5) ? "hello" : null;
                    }',
                'error_message' => 'MissingReturnType',
            ],
            'missingReturnTypeWithInvalidReturnTypeSuppressed' => [
                'code' => '<?php
                    function fooFoo() {
                        return rand(0, 5) ? "hello" : null;
                    }',
                'error_message' => 'MissingReturnType',
                'error_levels' => ['InvalidReturnType'],
            ],
            'missingReturnTypeOfAMethodWithInvalidReturnTypeSuppressed' => [
                'code' => '<?php
                    class A {
                        public function fooFoo() {
                            return rand(0, 5) ? "hello" : null;
                        }
                    }',
                'error_message' => 'MissingReturnType',
                'error_levels' => ['InvalidReturnType'],
            ],
            'invalidNullableReturnTypeWithInvalidReturnTypeSuppressed' => [
                'code' => '<?php
                    function fooFoo(): string {
                        return rand(0, 5) ? "hello" : null;
                    }',
                'error_message' => 'InvalidNullableReturnType',
                'error_levels' => ['InvalidReturnType', 'NullableReturnStatement'],
            ],
            'invalidNullableReturnTypeOfAMethodWithInvalidReturnTypeSuppressed' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(): string {
                            return rand(0, 5) ? "hello" : null;
                        }
                    }',
                'error_message' => 'InvalidNullableReturnType',
                'error_levels' => ['InvalidReturnType', 'NullableReturnStatement'],
            ],
            'mixedInferredReturnStatement' => [
                'code' => '<?php
                    function fooFoo(array $arr): string {
                        return array_pop($arr);
                    }',
                'error_message' => 'MixedReturnStatement',
            ],
            'mixedValueWhoseOtherPartsCannotBeTheDeclaredTypeIsInvalid' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @return mixed|A */
                    function load() {
                        return new A();
                    }

                    function b(): B {
                        return load();
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32',
                'error_levels' => ['MixedReturnStatement'],
            ],
            'mixedValueThatMayBeTheDeclaredTypeOrNullIsANullableReturn' => [
                'code' => '<?php
                    final class B {}

                    /** @return mixed|B|null */
                    function load() {
                        return null;
                    }

                    function b(): B {
                        return load();
                    }',
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
                'error_levels' => ['MixedReturnStatement'],
            ],
            'invalidClassOnCall' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress UndefinedClass
                     */
                    function fooFoo(): A {
                        return $GLOBALS["a"];
                    }

                    fooFoo()->bar();',
                'error_message' => 'UndefinedClass',
                'error_levels' => ['MixedReturnStatement'],
            ],
            'scalarReturnedForAnUnknownClassIsInvalid' => [
                'code' => '<?php
                    /** @return Missing */
                    function five() {
                        return 5;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
                'error_levels' => ['UndefinedDocblockClass'],
            ],
            'arrayReturnedForAnUnknownClassIsInvalid' => [
                'code' => '<?php
                    /** @return Missing */
                    function none() {
                        return [];
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33',
                'error_levels' => ['UndefinedDocblockClass', 'InvalidReturnStatement'],
            ],
            'valueOfAnUnknownClassReturnedForAnIntIsInvalid' => [
                'code' => '<?php
                    final class A {
                        /** @var MissingDir */
                        private $dir;

                        /** @param MissingDir $dir */
                        public function __construct($dir) {
                            $this->dir = $dir;
                        }

                        public function getInt(): int {
                            return $this->dir;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:36',
                'error_levels' => ['UndefinedDocblockClass', 'UnanalyzedCode'],
            ],
            'objectThatCannotBeTheKnownTypeOfAnIntersectionWithAnUnknownClassIsInvalid' => [
                'code' => '<?php
                    interface Dir {}
                    final class Plain {}

                    /** @return MissingDir&Dir */
                    function f() {
                        return new Plain();
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
                'error_levels' => ['UndefinedDocblockClass'],
            ],
            'objectCastToAStringBesideAnUnknownClassIsInvalidUnderStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    interface Dir {}

                    final class Text {
                        public function __toString(): string {
                            return "";
                        }
                    }

                    interface R {
                        /** @return MissingDir|Text */
                        public function get();
                    }

                    function f(R $r): string|Dir {
                        return $r->get();
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:32',
                'error_levels' => ['UndefinedDocblockClass'],
                'php_version' => '8.0',
            ],
            'nullBesideAnUnknownClassAssignedToAPropertyIsReported' => [
                'code' => '<?php
                    interface Dir {}

                    interface R {
                        /** @return MissingDir|null */
                        public function get();
                    }

                    final class A {
                        public Dir $d;

                        public function __construct(R $r) {
                            $this->d = $r->get();
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:40',
                'error_levels' => ['UndefinedDocblockClass'],
            ],
            'methodNotCallableHereBesideAnUnknownClassIsInvalid' => [
                'code' => '<?php
                    interface Dir {}

                    interface R {
                        /** @return MissingDir */
                        public function one();
                    }

                    final class Priv {
                        public function inst(): void {}
                    }

                    final class Other {
                        /** @return callable|Dir */
                        public static function get(R $r) {
                            return rand(0, 1) ? [Priv::class, "inst"] : $r->one();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:36',
                'error_levels' => ['UndefinedDocblockClass'],
            ],
            'scalarGivenForAnUnknownClassIsInvalid' => [
                'code' => '<?php
                    /** @param Missing|int $m */
                    function takes($m): void {}

                    takes("a");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:27',
                'error_levels' => ['UndefinedDocblockClass'],
            ],
            'valueOfAnUnknownClassReturnedForAFunctionTemplateIsInvalid' => [
                'code' => '<?php
                    interface R {
                        /** @return MissingDir */
                        public function one();
                    }

                    /**
                     * @template T of object
                     * @param T $t
                     * @return T
                     */
                    function f(object $t, R $r) {
                        return $r->one();
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32',
                'error_levels' => ['UndefinedDocblockClass'],
            ],
            'valueOfAnUnknownClassReturnedForAListOfATemplateIsInvalid' => [
                'code' => '<?php
                    interface R {
                        /** @return MissingDir */
                        public function one();
                    }

                    /**
                     * @template T of object
                     * @param T $t
                     * @return list<T>
                     */
                    function g(object $t, R $r): array {
                        return [$r->one()];
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32',
                'error_levels' => ['UndefinedDocblockClass'],
            ],
            'valueOfAnUnknownClassReturnedForAnIntersectionWithATemplateIsInvalid' => [
                'code' => '<?php
                    interface R {
                        /** @return MissingDir */
                        public function one();
                    }

                    interface Dir {}

                    /**
                     * @template T of object
                     * @param T $t
                     * @return T&Dir
                     */
                    function h(object $t, R $r) {
                        return $r->one();
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:32',
                'error_levels' => ['UndefinedDocblockClass'],
            ],
            'valueOfAnUnknownClassGivenForAClassTemplateIsInvalid' => [
                'code' => '<?php
                    interface R {
                        /** @return MissingDir */
                        public function one();
                    }

                    /** @template T of object */
                    final class Box {
                        /** @param T $t */
                        public function set($t): void {}

                        public function m(R $r): void {
                            $this->set($r->one());
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:40',
                'error_levels' => ['UndefinedDocblockClass'],
            ],
            'valueOfAnUnknownClassAssignedToAPropertyOfAClassTemplateIsInvalid' => [
                'code' => '<?php
                    interface R {
                        /** @return MissingDir */
                        public function one();
                    }

                    /** @template T of object */
                    final class Box {
                        /** @var T|null */
                        public $v;

                        public function m(R $r): void {
                            $this->v = $r->one();
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:40',
                'error_levels' => ['UndefinedDocblockClass'],
            ],
            'returnArrayOfNullableInvalid' => [
                'code' => '<?php
                    /**
                     * @return array<?stdClass>
                     */
                    function getBarWithIsset() {
                        if (rand() % 2 > 0) return [new stdClass()];
                        if (rand() % 2 > 0) return [null];
                        return [2];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'resourceReturnType' => [
                'code' => '<?php
                    function getOutput(): resource {
                        $res = fopen("php://output", "w");

                        if ($res === false) {
                            throw new \Exception("Cannot write");
                        }

                        return $res;
                    }',
                'error_message' => 'ReservedWord',
            ],
            'resourceParamType' => [
                'code' => '<?php
                    function doSomething(resource $res): void {
                    }',
                'error_message' => 'ReservedWord',
            ],
            'voidClass' => [
                'code' => '<?php
                    class void {}',
                'error_message' => 'ReservedWord',
            ],
            'disallowReturningExplicitVoid' => [
                'code' => '<?php
                    function returnsVoid(): void {}

                    function alsoReturnsVoid(): void {
                      return returnsVoid();
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'complainAboutTKeyedArrayWhenArrayIsFound' => [
                'code' => '<?php
                    /** @return array{a:string,b:string,c:string} */
                    function foo(): array {
                      $arr = [];
                      foreach (["a", "b"] as $key) {
                        $arr[$key] = "foo";
                      }
                      return $arr;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'invalidVoidStatementWhenMixedInferred' => [
                'code' => '<?php
                    /**
                     * @return mixed
                     */
                    function a()
                    {
                        return 1;
                    }

                    function b(): void
                    {
                        return a();
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedDocblockReturnTypeDoesNotTakeNullForANativeInt' => [
                'code' => '<?php
                    /**
                     * @return mixed
                     */
                    function a(): int {
                        return null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'mixedDocblockReturnTypeReportsAMixedValueForANativeInt' => [
                'code' => '<?php
                    /**
                     * @return mixed
                     */
                    function a(array $a): int {
                        return $a["x"];
                    }',
                'error_message' => 'MixedReturnStatement',
            ],
            'mixedDocblockReturnTypeReportsAMissingReturnForANativeInt' => [
                'code' => '<?php
                    /**
                     * @return mixed
                     */
                    function a(bool $b): int {
                        if ($b) {
                            return 1;
                        }
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Not all code paths',
            ],
            'lessSpecificReturnTypeOfAMethodOfAFinalClass' => [
                'code' => '<?php
                    final class Repository {
                        public function find(): ?string {
                            return "a";
                        }
                    }',
                'error_message' => 'LessSpecificReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:49 - The inferred return type',
            ],
            'lessSpecificReturnTypeWithInvalidReturnTypeSuppressed' => [
                'code' => '<?php
                    final class Repository {
                        public function find(): ?string {
                            return "a";
                        }
                    }',
                'error_message' => 'LessSpecificReturnType',
                'error_levels' => ['InvalidReturnType'],
            ],
            'lessSpecificReturnTypeOfAFinalMethod' => [
                'code' => '<?php
                    abstract class Repository {
                        final public static function find(): ?string {
                            return "a";
                        }
                    }',
                'error_message' => 'LessSpecificReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:62',
            ],
            'lessSpecificReturnTypeOfAnEnumMethod' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;

                        public function label(): ?string {
                            return "a";
                        }
                    }',
                'error_message' => 'LessSpecificReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:50',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'mixedDocblockReturnTypeIsLessSpecificThanTheInferredOne' => [
                'code' => '<?php
                    /**
                     * @return mixed
                     */
                    function a(): ?int {
                        return 1;
                    }',
                'error_message' => 'LessSpecificReturnType',
            ],
            'mixedDocblockReturnTypeOfAnIterableGeneratorHidesItsReturn' => [
                'code' => '<?php
                    /**
                     * @return mixed
                     */
                    function a(): iterable {
                        yield 1;
                        return 1;
                    }',
                'error_message' => 'HiddenGeneratorReturn',
            ],
            'mixedDocblockReturnTypeOfATraitMethodDoesNotTakeNullForANativeInt' => [
                'code' => '<?php
                    trait T {
                        /**
                         * @return mixed
                         */
                        public function a(): int {
                            return null;
                        }
                    }

                    final class A {
                        use T;
                    }',
                'error_message' => 'InvalidNullableReturnType',
            ],
            'mixedDocblockReturnTypeOfAnArrowFunctionDoesNotTakeNullForANativeInt' => [
                'code' => '<?php
                    $f = /** @return mixed */ fn(): int => null;',
                'error_message' => 'NullableReturnStatement',
            ],
            'mixedUnionDocblockReturnTypeDoesNotTakeAStringForANativeInt' => [
                'code' => '<?php
                    declare(strict_types=1);
                    /**
                     * @return int|mixed
                     */
                    function a(): int {
                        return "a";
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'moreSpecificReturnType' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}
                    interface I {
                        /** @return B[] */
                        public function foo();
                    }
                    class D implements I {
                        /** @return A[] */
                        public function foo() {
                            return [new A, new A];
                        }
                    }',
                'error_message' => 'LessSpecificImplementedReturnType',
            ],
            'moreSpecificReturnTypeWithInvalidReturnTypeSuppressed' => [
                'code' => '<?php
                    class A {}
                    class B extends A {}

                    function f(A $a): B {
                        return $a;
                    }',
                'error_message' => 'MoreSpecificReturnType',
                'error_levels' => ['InvalidReturnType', 'LessSpecificReturnStatement'],
            ],
            'returnTypehintRequiresExplicitReturn' => [
                'code' => '<?php
                    function foo(): ?string {
                      if (rand(0, 1)) return "hello";
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'returnTypehintWithVoidReturnType' => [
                'code' => '<?php
                    function foo(): ?string {
                      if (rand(0, 1)) {
                        return;
                      }

                      return "hello";
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'invalidReturnStatementMoreAccurateThanFalsable' => [
                'code' => '<?php
                    class A1{}
                    class B1{}

                    function testFalseable() : A1 {
                        return (rand() % 2 === 0) ? (new B1()) : false;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'invalidReturnTypeMoreAccurateThanFalsable' => [
                'code' => '<?php
                    class A1{}
                    class B1{}

                    function testFalseable() : A1 {
                        /**
                         * @psalm-suppress InvalidReturnStatement
                         * @psalm-suppress FalsableReturnStatement
                         */
                        return (rand() % 2 === 0) ? (new B1()) : false;
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'invalidGenericReturnType' => [
                'code' => '<?php
                    /** @return ArrayIterator<int, string> */
                    function foo(array $a) {
                        $obj = new ArrayObject([1, 2, 3, 4]);
                        return $obj->getIterator();
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:32 - Type 1|2|3|4 should be a subtype of string',
            ],
            'objectLikeArrayOptionalKeyWithNonOptionalReturn' => [
                'code' => '<?php
                    /** @return array{a: int, b: int} */
                    function foo() : array {
                        return rand(0, 1) ? ["a" => 1, "b" => 2] : ["a" => 2];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'mixedReturnTypeCoercion' => [
                'code' => '<?php
                    /** @return string[] */
                    function foo(array $a) : array {
                        return $a;
                    }',
                'error_message' => 'MixedReturnTypeCoercion',
            ],
            'mixedReturnTypeCoercionWithInvalidReturnTypeSuppressed' => [
                'code' => '<?php
                    /** @return string[] */
                    function foo(array $a) : array {
                        /** @psalm-suppress MixedReturnTypeCoercion */
                        return $a;
                    }',
                'error_message' => 'MixedReturnTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33',
                'error_levels' => ['InvalidReturnType'],
            ],
            'mixedReturnTypeCoercionOfAnItemBeforeTheLastOne' => [
                'code' => '<?php
                    /** @template TKey of array-key */
                    class Collection {}

                    /**
                     * @param Collection<array-key> $ids
                     * @return list{Collection<int>, int}
                     */
                    function withCount(Collection $ids): array {
                        return [$ids, 1];
                    }',
                'error_message' => 'MixedReturnTypeCoercion',
            ],
            'detectMagicMethodBadReturnType' => [
                'code' => '<?php
                    class C {
                        public function __invoke(): int {}
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'callNeverReturns' => [
                'code' => '<?php
                    namespace Foo;
                    /**
                     * @return never-returns
                     */
                    function foo() : void {
                        exit();
                    }

                    $a = foo();',
                'error_message' => 'NoValue',
            ],
            'returnNeverReturns' => [
                'code' => '<?php
                    namespace Foo;
                    /**
                     * @return never-returns
                     */
                    function foo() : void {
                        exit();
                    }

                    function bar() : void {
                        return foo();
                    }',
                'error_message' => 'NoValue',
            ],
            'useNeverReturnsAsArg' => [
                'code' => '<?php
                    namespace Foo;
                    /**
                     * @return never-returns
                     */
                    function foo() : void {
                        exit();
                    }

                    function bar(string $s) : void {}

                    bar(foo());',
                'error_message' => 'NoValue',
            ],
            'invalidNoReturnType' => [
                'code' => '<?php
                    namespace Foo;
                    /**
                     * @return never-returns
                     */
                    function foo() : void {
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'invalidNoReturnStatement' => [
                'code' => '<?php
                    namespace Foo;
                    /**
                     * @return never-returns
                     */
                    function foo() : void {
                        return 5;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'invalidReturnTypeCorrectLine' => [
                'code' => '<?php
                    function f1(
                        int $a
                    ): string {}',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:24',
            ],
            'cannotInferReturnClosureWithoutReturn' => [
                'code' => '<?php
                /**
                 * @template T
                 * @template U
                 * @param callable(T): U $predicate
                 * @return callable(iterable<int, T>): iterable<int, U>
                 */
                function map(callable $predicate): callable {
                    $a = function($iter) use ($predicate) {
                        foreach ($iter as $key => $value) {
                            yield $key => $predicate($value);
                        }
                    };
                    return $a;
                }

                $res = map(function(int $i): string { return (string) $i; })([1,2,3]);
                ',
                'error_message' => 'MixedAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:51 - Unable to determine the type that $value is being assigned to',
            ],
            'cannotInferReturnClosureWithMoreSpecificTypes' => [
                'code' => '<?php
                /**
                 * @template T
                 * @template U
                 * @param callable(T): U $predicate
                 * @return callable(iterable<int, T>): iterable<int, U>
                 */
                function map(callable $predicate): callable {
                    return
                    /** @param iterable<int, int> $iter */
                    function($iter) use ($predicate) {
                        foreach ($iter as $key => $value) {
                            yield $key => $predicate($value);
                        }
                    };
                }

                $res = map(function(int $i): string { return (string) $i; })([1,2,3]);
                ',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:54 - Argument 1 expects T:fn-map as mixed, but int provided',
            ],
            'cannotInferReturnClosureWithDifferentReturnTypes' => [
                'code' => '<?php
                /**
                 * @template T
                 * @template U
                 * @param callable(T): U $predicate
                 * @return callable(iterable<int, T>): iterable<int, U>
                 */
                function map(callable $predicate): callable {
                    return function($iter) use ($predicate): int {
                        return 1;
                    };
                }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:28 - The inferred type \'Closure[pure](iterable<int, T:fn-map as mixed>):1\' does not match the declared return type \'callable[impure](iterable<int, T:fn-map as mixed>):iterable<int, U:fn-map as mixed>\' for map',
            ],
            'cannotInferReturnClosureWithDifferentTypes' => [
                'code' => '<?php
                class A {}
                class B {}
                /**
                 * @return callable(A): void
                 */
                function map(): callable {
                    return function(B $v): void {};
                }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:28 - The inferred type \'Closure[pure](B):void\' does not match the declared return type \'callable[impure](A):void\' for map',
            ],
            'compareTKeyedArrayToAlwaysFilledArray' => [
                'code' => '<?php
                    /**
                     * @param array<"from"|"to", bool> $a
                     *
                     * This is unsealed because there is no way to mark a TArray as sealed.
                     *
                     * @return array{from: bool, to: bool}
                     */
                    function foo(array $a) : array {
                        return $a;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'docblockishTypeMustReturn' => [
                'code' => '<?php
                    /**
                     * @return "a"|"b"|null
                     */
                    function foo() : ?string {
                        if (rand(0, 1)) {
                            return "a";
                        }

                        if (rand(0, 1)) {
                            return "b";
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'objectWhereObjectWithPropertiesIsExpected' => [
                'code' => '<?php
                    function makeObj(): object {
                        return (object)["a" => 42];
                    }

                    /** @return object{hmm:float} */
                    function f(): object {
                        return makeObj();
                    }
                ',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'objectCastFromArrayWithMissingKey' => [
                'code' => '<?php
                    /** @return object{status: string} */
                    function foo(): object {
                        return (object) [
                            "notstatus" => "failed",
                        ];
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
            'lessSpecificImplementedReturnTypeFromTemplatedTraitMethod' => [
                'code' => '<?php
                    /** @template T */
                    trait ImplementerTrait {
                        /** @var T */
                        private $value;

                        /** @psalm-return T */
                        public function getValue() {
                            return $this->value;
                        }
                    }

                    /** @template T */
                    trait GuideTrait {
                        /** @psalm-return T */
                        abstract public function getValue();
                    }

                    /** @template T */
                    class Test {
                        /** @use ImplementerTrait<T> */
                        use ImplementerTrait;

                        /** @use GuideTrait<int> */
                        use GuideTrait;

                        public function __construct() {
                            $this->value = 123;
                        }
                    }',
                    'error_message' => 'LessSpecificImplementedReturnType',
            ],
            'badlyCasedReturnType' => [
                'code' => '<?php
                    namespace MyNS;

                    class Example {
                        /** @return array<int,example> */
                        public static function test() : array {
                            return [new Example()];
                        }

                        /** @return example */
                        public static function instance() {
                            return new Example();
                        }
                    }',
                'error_message' => 'InvalidClass',
            ],
            'listItems' => [
                'code' => <<<'PHP'
                    <?php

                    /** @return list<int> */
                    function f(): array
                    {
                        return[ 1, new stdClass, "zzz"];
                    }
                    PHP,
                'error_message' => 'InvalidReturnStatement',
            ],
            'invalidReturnStatementDetectedInOverriddenMethod' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T */
                    interface I
                    {
                        /** @return T */
                        public function process(): mixed;
                    }
                    /** @implements I<int> */
                    final class B implements I
                    {
                        public function process(): mixed
                        {
                            return '';
                        }
                    }
                    PHP,
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'returnByReferenceNonVariableInStaticMethod' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {
                        public static function &foo(string $x): string {
                            return $x . "bar";
                        }
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
            ],
            'returnByReferenceNonVariableInInstanceMethod' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {
                        public function &foo(): iterable {
                            return [] + [1, 2];
                        }
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
            ],
            'returnByReferenceCallOfAFunctionThatReturnsAValue' => [
                'code' => <<<'PHP'
                    <?php
                    class Query {
                        private array $range = ['start' => 1];

                        public function byValue(): array {
                            return $this->range;
                        }

                        public function &byReference(): array {
                            return $this->byValue();
                        }
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
            ],
            'returnByReferenceCallOnAUnionOfClassesOneOfWhichReturnsAValue' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        private int $v = 1;

                        public function &value(): int {
                            return $this->v;
                        }
                    }

                    final class B {
                        public function value(): int {
                            return 1;
                        }
                    }

                    function &f(A|B $x): int {
                        return $x->value();
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
                'error_levels' => ['MissingOverrideAttribute'],
                'php_version' => '8.0',
            ],
            'returnByReferenceCallOnAUnionOfAnIntersectionAndAClassThatReturnsAValue' => [
                'code' => <<<'PHP'
                    <?php
                    interface I {
                        public function value(): int;
                    }

                    class A {
                        private int $v = 1;

                        public function &value(): int {
                            return $this->v;
                        }
                    }

                    final class B {
                        public function value(): int {
                            return 1;
                        }
                    }

                    function &f((A&I)|B $x): int {
                        return $x->value();
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'returnByReferenceCallOnAnIntersectionNoPartOfWhichReturnsAReference' => [
                'code' => <<<'PHP'
                    <?php
                    interface I {
                        public function value(): int;
                    }

                    interface J {
                        public function value(): int;
                    }

                    function &f(I&J $x): int {
                        return $x->value();
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'returnByReferenceCallOnAUnionOfClassesOneOfWhichReturnsAValueThroughAMagicCall' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        private int $v = 1;

                        public function &value(): int {
                            return $this->v;
                        }
                    }

                    /** @method int value() */
                    final class B {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    function &f(A|B $x): int {
                        return $x->value();
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'returnByReferenceCallOnAUnionOfClassesTheFirstOfWhichReturnsAValue' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        private int $v = 1;

                        public function &value(): int {
                            return $this->v;
                        }
                    }

                    final class B {
                        public function value(): int {
                            return 1;
                        }
                    }

                    function &f(B|A $x): int {
                        return $x->value();
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
                'error_levels' => ['MissingOverrideAttribute'],
                'php_version' => '8.0',
            ],
            'returnByReferenceStaticCallOnAUnionOfClassesOneOfWhichReturnsAValue' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        private static int $v = 1;

                        public static function &value(): int {
                            return self::$v;
                        }
                    }

                    final class B {
                        public static function value(): int {
                            return 1;
                        }
                    }

                    /** @param class-string<A>|class-string<B> $c */
                    function &f(string $c): int {
                        return $c::value();
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
            ],
            'returnByReferenceItemOfAClassConstant' => [
                'code' => <<<'PHP'
                    <?php
                    final class M {
                        const MAP = ["a" => 1];

                        public function &get(string $k): int {
                            return self::MAP[$k];
                        }
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
            ],
            'returnByReferenceItemOfALiteralArray' => [
                'code' => <<<'PHP'
                    <?php
                    function &f(): int {
                        return [1][0];
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
            ],
            'returnByReferenceCharacterOfAString' => [
                'code' => <<<'PHP'
                    <?php
                    function &f(string &$s): string {
                        return $s[0];
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
            ],
            'returnByReferenceItemOfAnArrayAccessWhoseOffsetGetReturnsAValue' => [
                'code' => <<<'PHP'
                    <?php
                    /** @implements ArrayAccess<string, int> */
                    final class AA implements ArrayAccess {
                        public function offsetExists(mixed $o): bool { return true; }
                        public function offsetGet(mixed $o): int { return 1; }
                        public function offsetSet(mixed $o, mixed $v): void {}
                        public function offsetUnset(mixed $o): void {}
                    }

                    function &f(AA $a): int {
                        return $a["k"];
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
                'error_levels' => ['MissingOverrideAttribute'],
                'php_version' => '8.0',
            ],
            'returnByReferenceCallThroughANullsafeChain' => [
                'code' => <<<'PHP'
                    <?php
                    final class Query {
                        /** @var array<string, int> */
                        private array $range = ['start' => 1];

                        /** @return array<string, int> */
                        public function &getRange(): array {
                            return $this->range;
                        }
                    }

                    /** @return array<string, int>|null */
                    function &viaNullsafe(?Query $query): ?array {
                        return $query?->getRange();
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:12',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'returnByReferenceCallFurtherDownANullsafeChain' => [
                'code' => <<<'PHP'
                    <?php
                    final class Query {
                        /** @var array<string, int> */
                        public array $range = ['start' => 1];
                        public ?Query $inner = null;
                        /** @var array<string, int> */
                        public static array $shared = [];

                        public function self(): self {
                            return $this;
                        }

                        /** @return array<string, int> */
                        public function &getRange(): array {
                            return $this->range;
                        }

                        /** @return array<string, int> */
                        public static function &shared(): array {
                            return self::$shared;
                        }
                    }

                    /** @return array<string, int>|null */
                    function &f(?Query $q): ?array {
                        return $q?->self()->getRange();
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:26:12',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'returnByReferencePropertyFurtherDownANullsafeChain' => [
                'code' => <<<'PHP'
                    <?php
                    final class Query {
                        /** @var array<string, int> */
                        public array $range = ['start' => 1];
                        public ?Query $inner = null;
                        /** @var array<string, int> */
                        public static array $shared = [];

                        public function self(): self {
                            return $this;
                        }

                        /** @return array<string, int> */
                        public function &getRange(): array {
                            return $this->range;
                        }

                        /** @return array<string, int> */
                        public static function &shared(): array {
                            return self::$shared;
                        }
                    }

                    /** @return array<string, int>|null */
                    function &f(?Query $q): ?array {
                        return $q?->self()->range;
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:26:12',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'returnByReferenceStaticCallOfANullsafeChain' => [
                'code' => <<<'PHP'
                    <?php
                    final class Query {
                        /** @var array<string, int> */
                        public array $range = ['start' => 1];
                        public ?Query $inner = null;
                        /** @var array<string, int> */
                        public static array $shared = [];

                        public function self(): self {
                            return $this;
                        }

                        /** @return array<string, int> */
                        public function &getRange(): array {
                            return $this->range;
                        }

                        /** @return array<string, int> */
                        public static function &shared(): array {
                            return self::$shared;
                        }
                    }

                    /** @return array<string, int>|null */
                    function &f(?Query $q): ?array {
                        return $q?->self()::shared();
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:26:12',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'returnByReferenceItemThroughANullsafeChain' => [
                'code' => <<<'PHP'
                    <?php
                    final class Holder {
                        /** @var array<string, int> */
                        public array $items = [];

                        public function &viaNullsafe(?Holder $holder): ?int {
                            return $holder?->items['x'];
                        }
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:16',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'returnByReferenceNonVariableInFunction' => [
                'code' => <<<'PHP'
                    <?php
                    function &foo(): array {
                        return [1, 2, 3];
                    }
                    PHP,
                'error_message' => 'NonVariableReferenceReturn',
            ],
            'implicitReturnFromFunctionWithNeverReturnType' => [
                'code' => <<<'PHP'
                    <?php
                    function foo(): never
                    {
                        if (rand(0, 1)) {
                            exit();
                        }
                    }
                    PHP,
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'implicitReturnFromFunctionWithNeverReturnType2' => [
                'code' => <<<'PHP'
                    <?php
                    function foo(bool $x): never
                    {
                        while (true) {
                            if ($x) {
                                break;
                            }
                        }
                    }
                    PHP,
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'constructorsShouldReturnVoid' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        public function __construct() {
                            return 5;
                        }
                    }
                    PHP,
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'finalMethodThatAlwaysThrowsAfterAnotherStatementIsNever' => [
                'code' => '<?php
                    class Logger {
                        public static function log(string $method): void {}
                    }

                    class Base {
                        /** @return string */
                        final public function doSomething() {
                            Logger::log(__METHOD__);

                            throw new Exception("Not supported.");
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'finalStaticMethodThatAlwaysThrowsAfterAnotherStatementIsNever' => [
                'code' => '<?php
                    class Logger {
                        public static function log(string $method): void {}
                    }

                    class Base {
                        /** @return string */
                        final public static function doSomething() {
                            Logger::log(__METHOD__);

                            throw new Exception("Not supported.");
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'traitMethodOfAFinalClassThatAlwaysThrowsIsNeverForTheReturnTypeOfTheInterface' => [
                'code' => '<?php
                    final class Logger {
                        public static function log(string $method): void {}
                    }

                    interface I {
                        /** @return string */
                        public function doSomething();
                    }

                    trait T {
                        public function doSomething() {
                            Logger::log(__METHOD__);

                            throw new Exception("Not supported.");
                        }
                    }

                    final class C implements I {
                        use T;
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'traitMethodOfAFinalClassThatAlwaysThrowsIsNeverForTheReturnTypeOfTheParent' => [
                'code' => '<?php
                    final class Logger {
                        public static function log(string $method): void {}
                    }

                    class P {
                        /** @return string */
                        public function doSomething() {
                            return "a";
                        }
                    }

                    trait T {
                        public function doSomething() {
                            Logger::log(__METHOD__);

                            throw new Exception("Not supported.");
                        }
                    }

                    final class C extends P {
                        use T;
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'finalClassOverridesAGenericStaticReturnTypeWithAnotherType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T of object */
                    final class Box
                    {
                        /** @param T $value */
                        public function __construct(public readonly object $value) {}
                    }

                    class Base
                    {
                        /** @return Box<static> */
                        public function box(): Box
                        {
                            return new Box($this);
                        }
                    }

                    final class Other {}

                    final class Leaf extends Base
                    {
                        /** @return Box<Other> */
                        #[\Override]
                        public function box(): Box
                        {
                            return new Box(new Other());
                        }
                    }
                    PHP,
                'error_message' => 'ImplementedReturnTypeMismatch',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'notAllCodePathsReturnShowsExactDocblockType' => [
                'code' => '<?php
                    /** @return non-empty-string */
                    function r1(): string {}',
                'error_message' => 'Not all code paths of r1 end in a return statement, return type'
                    . ' non-empty-string expected',
            ],
            'noReturnStatementsShowsExactDocblockType' => [
                'code' => '<?php
                    abstract class T2 {
                        /** @return numeric-string */
                        public function m(): string {
                            /** nothing */
                        }
                    }',
                'error_message' => "No return statements were found for method T2::m but return type"
                    . " 'numeric-string' was expected",
            ],
            'nativeMixedReturnWithoutReturnStatements' => [
                'code' => '<?php
                    function logLine(string $line): mixed {
                        echo $line;
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nonEmptyMixedDocblockReturnWithoutReturnStatements' => [
                'code' => '<?php
                    /** @return non-empty-mixed */
                    function logLine(string $line) {
                        echo $line;
                    }',
                'error_message' => "No return statements were found for method logLine but return type 'non-empty-mixed' was expected",
            ],
            'templateDocblockReturnWithoutReturnStatements' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $t
                     * @return T
                     */
                    function f($t) {
                        echo "x";
                    }',
                'error_message' => "No return statements were found for method f but return type 'T:fn-f as mixed' was expected",
            ],
            'invalidNullableReturnTypeShowsExactDocblockType' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress NullableReturnStatement
                     * @return non-empty-string
                     */
                    function r4(): string {
                        return rand(0, 1) ? "1" : null;
                    }',
                'error_message' => "The declared return type 'non-empty-string' for r4 is not nullable,"
                    . " but ''1'|null' contains null",
            ],
            'invalidFalsableReturnTypeShowsExactDocblockType' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress FalsableReturnStatement
                     * @return numeric-string
                     */
                    function r3(): string {
                        return rand(0, 1) ? "1" : false;
                    }',
                'error_message' => "The declared return type 'numeric-string' for r3 does not allow false,"
                    . " but ''1'|false' contains false",
            ],
            'falsableReturnStatementShowsExactDocblockType' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidFalsableReturnType
                     * @return numeric-string
                     */
                    function r3(): string {
                        return rand(0, 1) ? "1" : false;
                    }',
                'error_message' => "The declared return type 'numeric-string' for r3 does not allow false,"
                    . " but the function returns ''1'|false",
            ],
            'invalidToStringShowsExactInferredType' => [
                'code' => '<?php
                    class S1 {
                        public function __toString() {
                            return 5;
                        }
                    }',
                'error_message' => '__toString methods must return a string, 5 returned',
            ],
            'functionEndingAfterALoopOfExhaustiveTypeChecksNeedsAReturn' => [
                'code' => '<?php
                    function f(int|string $x, array $a): int {
                        foreach ($a as $_) {
                            if (is_int($x)) {
                                return 1;
                            }
                            if (is_string($x)) {
                                return 2;
                            }
                        }
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => ['RedundantCondition', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'functionEndingAfterAnIssetOfAnOptionalPropertyNeedsAReturn' => [
                'code' => '<?php
                    /** @param object{bar?: string} $foo */
                    function f(object $foo): string {
                        if (isset($foo->bar)) {
                            return $foo->bar;
                        }
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'methodEndingAfterAnIssetOfAnUninitializedPropertyNeedsAReturn' => [
                'code' => '<?php
                    final class A {
                        public string $p;

                        public function get(): string {
                            if (isset($this->p)) {
                                return $this->p;
                            }
                        }
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => ['MissingConstructor', 'RedundantPropertyInitializationCheck'],
            ],
            'functionEndingAfterADestructuredEmptyArrayNeedsAReturn' => [
                'code' => '<?php
                    function f(): int {
                        [$a] = [];
                        if (rand(0, 1)) {
                            return 1;
                        }
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => ['UnusedVariable', 'InvalidArrayOffset'],
            ],
            'codeAfterExhaustiveTypeChecksIsAnalyzed' => [
                'code' => '<?php
                    function f(int|string $x): int {
                        if (is_int($x)) {
                            return 1;
                        }
                        if (is_string($x)) {
                            return 2;
                        }
                        return undefined_function();
                    }',
                'error_message' => 'UndefinedFunction',
                'error_levels' => ['RedundantCondition'],
                'php_version' => '8.0',
            ],
            'functionEndingAfterExhaustiveDocblockTypeChecksNeedsAReturn' => [
                'code' => '<?php
                    /** @param int|string $x */
                    function f($x): int {
                        if (is_int($x)) {
                            return 1;
                        }
                        if (is_string($x)) {
                            return 2;
                        }
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => ['RedundantConditionGivenDocblockType'],
            ],
            'unionOfThisAndOtherInstanceIsNotStatic' => [
                'code' => '<?php
                    class A {
                        /** @return static */
                        public function pick(A $other, bool $f) {
                            return $f ? $this : $other;
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'possiblyFalseReturnTypeForTrueOrInt' => [
                'code' => '<?php
                    /** @psalm-suppress FalsableReturnStatement */
                    function f(int|false $i): true|int {
                        return $i;
                    }',
                'error_message' => 'InvalidFalsableReturnType',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'boolReturnedForTrue' => [
                'code' => '<?php
                    /** @return true */
                    function f(bool $b): bool {
                        return $b;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'boolReturnedForStringOrFalse' => [
                'code' => '<?php
                    /** @return string|false */
                    function f(bool $b) {
                        return $b;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'invalidFalsableReturnTypeWithInvalidReturnTypeSuppressed' => [
                'code' => '<?php
                    function f(int|false $i): int {
                        return $i;
                    }',
                'error_message' => 'InvalidFalsableReturnType',
                'error_levels' => ['InvalidReturnType', 'FalsableReturnStatement'],
                'php_version' => '8.0',
            ],
            'possiblyFalseReturnedForTrueOrInt' => [
                'code' => '<?php
                    function f(int|false $i): true|int {
                        return $i;
                    }',
                'error_message' => 'FalsableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'stringableReturnTypeForANonEmptyStringUnderStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    /**
                     * @return non-empty-string
                     * @psalm-suppress InvalidReturnStatement
                     */
                    function f(S $s): string {
                        return $s;
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'stringableReturnedForANonEmptyStringUnderStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    /** @return non-empty-string */
                    function f(S $s): string {
                        return $s;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'falseReturnedThroughAnIgnoredFalsableReturnType' => [
                'code' => '<?php
                    /**
                     * @return false
                     * @psalm-ignore-falsable-return
                     */
                    function no(): bool {
                        return false;
                    }

                    function f(): int {
                        return no();
                    }',
                'error_message' => 'FalsableReturnStatement',
            ],
            'stringableReturnedForADocblockStringUnderStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    /** @return string */
                    function f(S $s) {
                        return $s;
                    }',
                'error_message' => 'ImplicitToStringCast',
            ],
            'implicitToStringCastWithInvalidReturnTypeSuppressed' => [
                'code' => '<?php
                    final class S {
                        public function __toString(): string {
                            return "s";
                        }
                    }

                    /** @return string */
                    function f(S $s) {
                        return $s;
                    }',
                'error_message' => 'ImplicitToStringCast - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:33',
                'error_levels' => ['InvalidReturnType'],
            ],
        ];
    }
}
