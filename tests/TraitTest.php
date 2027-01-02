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

use function array_filter;
use function array_map;
use function array_values;
use function str_contains;

use const DIRECTORY_SEPARATOR;

final class TraitTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testPropertyDeclaredDifferentlyByAClassAndItsTraitIsReported(): void
    {
        $this->project_analyzer->setPhpVersion('8.2', 'tests');
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            <<<'PHP'
                <?php
                interface Logger {}
                trait LoggerAware { protected readonly Logger $logger; }
                final class WithReadonly {
                    use LoggerAware;
                    public function __construct(protected Logger $logger) {}
                }
                trait WithInt { protected int $x = 1; }
                final class OtherType { use WithInt; protected string $x = 'a'; }
                trait NoDefault { protected ?int $y; }
                final class OtherDefault { use NoDefault; protected ?int $y = 2; }
                trait IsProtected { protected int $z = 1; }
                final class OtherVisibility { use IsProtected; public int $z = 1; }
                trait IsStatic { protected static int $s = 1; }
                final class NotStatic { use IsStatic; protected int $s = 1; }
                trait First { protected int $a = 1; }
                trait Second { protected string $a = 'x'; }
                final class TwoTraits { use First, Second; }
                trait Inner { protected int $n = 1; }
                trait Outer { use Inner; }
                final class ThroughATrait { use Outer; protected string $n = 'x'; }
                trait WithOne { protected int $d = 1; protected array $list = [1, 2]; protected $untyped; }
                final class OtherValue { use WithOne; protected int $d = 2; }
                final class OtherOrder { use WithOne; protected array $list = [2, 1]; }
                final class NotNull { use WithOne; protected $untyped = 1; }
                trait PrivateInt { private int $p = 1; }
                trait PrivateString { private string $p = 'x'; }
                final class TwoPrivate { use PrivateInt, PrivateString; }
                class NotATrait { public int $q = 1; }
                final class UsesAClass { use NotATrait; public int $q = 1; }
                trait PartA { protected int $pa = 1; }
                trait PartB { protected string $pa = 'x'; }
                trait PartAB { use PartA, PartB; }
                final class UsesPartAB { use PartAB; }
                trait Used { protected int $u = 1; }
                trait Redeclares { use Used; protected string $u = 'x'; }
                trait Numbers { public $int = 1; public $float = 1.0; public int|float $either = 1; }
                final class OtherNumbers { use Numbers; public $int = 1.0; public $float = 1; public int|float $either = 1.0; }
                trait Big { public int $big = 100000000000001; }
                final class OtherBig { use Big; public int $big = 100000000000002; }
                trait Untyped { protected $promoted = 1; }
                final class Promoted { use Untyped; public function __construct(protected $promoted = 1) {} }
                class Base { public int $b = 1; public int $st = 1; private int $hidden = 1; public ?self $s = null; }
                trait OfTheChild { public int $b = 2; public static int $st = 1; protected string $hidden = ''; public ?self $s = null; }
                final class Child extends Base { use OfTheChild; }
                class Grand { public int $g = 1; }
                class Middle extends Grand {}
                trait OfTheGrandChild { public string $g = ''; }
                final class GrandChild extends Middle { use OfTheGrandChild; }
                class BaseOfRedeclaring { public int $r = 1; }
                trait Redeclared { public int $r = 2; }
                final class Redeclaring extends BaseOfRedeclaring { use Redeclared; public int $r = 2; }
                class NamesItself { public ?self $n = null; }
                trait NamesTheParent { public ?NamesItself $n = null; }
                final class ChildOfNamesItself extends NamesItself { use NamesTheParent; }
                trait OfTheException { public int $line = 0; }
                final class VisibleLine extends Exception { use OfTheException; }
                trait IterableItems { protected iterable $it = []; }
                final class ArrayItems { use IterableItems; protected array $it = []; }
                PHP,
        );

        $this->analyzeFile($file_path, new Context(), false);

        // PHP: "WithReadonly and LoggerAware define the same property ($logger) in the composition of WithReadonly.
        // However, the definition differs and is considered incompatible."
        self::assertSame(
            [
                'PartA and PartB define the same property ($pa) in the composition of PartAB, with a different type',
                'Redeclares and Used define the same property ($u) in the composition of Redeclares, with a'
                    . ' different type',
                'WithReadonly and LoggerAware define the same property ($logger) in the composition of WithReadonly,'
                    . ' with a different readonly modifier',
                'OtherType and WithInt define the same property ($x) in the composition of OtherType, with a'
                    . ' different type',
                'OtherDefault and NoDefault define the same property ($y) in the composition of OtherDefault, with a'
                    . ' different default value',
                'OtherVisibility and IsProtected define the same property ($z) in the composition of'
                    . ' OtherVisibility, with a different visibility',
                'NotStatic and IsStatic define the same property ($s) in the composition of NotStatic, with a'
                    . ' different static modifier',
                'First and Second define the same property ($a) in the composition of TwoTraits, with a different'
                    . ' type',
                'ThroughATrait and Inner define the same property ($n) in the composition of ThroughATrait, with a'
                    . ' different type',
                'OtherValue and WithOne define the same property ($d) in the composition of OtherValue, with a'
                    . ' different default value',
                'OtherOrder and WithOne define the same property ($list) in the composition of OtherOrder, with a'
                    . ' different default value',
                'NotNull and WithOne define the same property ($untyped) in the composition of NotNull, with a'
                    . ' different default value',
                'PrivateInt and PrivateString define the same property ($p) in the composition of TwoPrivate, with'
                    . ' a different type',
                'OtherNumbers and Numbers define the same property ($int) in the composition of OtherNumbers, with a'
                    . ' different default value',
                'OtherNumbers and Numbers define the same property ($float) in the composition of OtherNumbers, with a'
                    . ' different default value',
                'OtherNumbers and Numbers define the same property ($either) in the composition of OtherNumbers, with'
                    . ' a different default value',
                'OtherBig and Big define the same property ($big) in the composition of OtherBig, with a different'
                    . ' default value',
                'Promoted and Untyped define the same property ($promoted) in the composition of Promoted, with a'
                    . ' different default value',
                'Base and OfTheChild define the same property ($b) in the composition of Child, with a different'
                    . ' default value',
                'Base and OfTheChild define the same property ($st) in the composition of Child, with a different'
                    . ' static modifier',
                'Grand and OfTheGrandChild define the same property ($g) in the composition of GrandChild, with a'
                    . ' different type',
                'Exception and OfTheException define the same property ($line) in the composition of VisibleLine,'
                    . ' with a different visibility',
                'ArrayItems and IterableItems define the same property ($it) in the composition of ArrayItems, with a'
                    . ' different type',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->message,
                array_values(array_filter(
                    IssueBuffer::getIssuesDataForFile($file_path),
                    static fn(IssueData $issue): bool => $issue->type === 'DuplicateProperty',
                )),
            ),
        );
    }

    public function testAnAliasOfATraitConstantIsReportedAndDefinesNothing(): void
    {
        $this->project_analyzer->setPhpVersion('8.2', 'tests');
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            <<<'PHP'
                <?php
                trait TraitA { private const PRIVATE_CONST = 'PRIVATE_CONST'; }
                class ClassB { use TraitA { PRIVATE_CONST as public PUBLIC_CONST; } }
                $c = ClassB::PUBLIC_CONST;
                PHP,
        );

        $this->analyzeFile($file_path, new Context(), false);

        $messages = array_map(
            static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
            IssueBuffer::getIssuesDataForFile($file_path),
        );

        $this->assertContains(
            'UndefinedConstant: Constant ClassB::PUBLIC_CONST is not defined',
            $messages,
        );
        $this->assertCount(
            1,
            array_filter(
                $messages,
                static fn(string $message): bool
                    => str_contains($message, 'An alias was defined for PRIVATE_CONST but this method does not exist'),
            ),
        );
    }

    public function testConstantOfTheFirstTraitWinsOverALaterOneLeftByAnEarlierPopulation(): void
    {
        $this->project_analyzer->setPhpVersion('8.5', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            trait HasLimit {
                public const int LIMIT = 10;
            }

            trait HasDeprecatedLimit {
                #[\\Deprecated]
                public const int LIMIT = 10;
            }

            final class Quota {
                use HasLimit, HasDeprecatedLimit;
            }');

        $this->analyzeFile($file_path, new Context());

        $codebase = $this->project_analyzer->getCodebase();
        $storage = $codebase->classlike_storage_provider->get('Quota');
        $storage->constants['LIMIT'] = $codebase->classlike_storage_provider->get('HasDeprecatedLimit')
            ->constants['LIMIT'];
        $storage->populated = false;
        $codebase->classlike_storage_provider->makeNew('quota');

        $codebase->populator->populateCodebase();

        self::assertFalse($storage->constants['LIMIT']->deprecated);
    }

    /**
     * @param list<array{int, string}> $expected_issues line and message of each UndefinedTrait
     */
    #[DataProvider('providerInvalidTraitUsedByAClassWhoseMethodIsFollowed')]
    public function testInvalidTraitIsReportedWhenMethodMutationsAreCollected(
        string $code,
        array $expected_issues,
    ): void {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());

        $issues = IssueBuffer::getIssuesDataForFile($file_path);

        $undefined_traits = array_map(
            static fn(IssueData $issue): array => [$issue->line_from, $issue->message],
            array_values(array_filter(
                $issues,
                static fn(IssueData $issue): bool => $issue->type === 'UndefinedTrait',
            )),
        );

        self::assertSame($expected_issues, $undefined_traits);

        self::assertSame([], array_values(array_filter(
            $issues,
            static fn(IssueData $issue): bool => $issue->type === 'PropertyNotSetInConstructor',
        )));
    }

    /**
     * @return iterable<string, array{code: string, expected_issues: list<array{int, string}>}>
     * @psalm-pure
     */
    public static function providerInvalidTraitUsedByAClassWhoseMethodIsFollowed(): iterable
    {
        return [
            'missingTrait' => [
                'code' => '<?php
                    class Base {
                        use MissingTrait;

                        protected string $name;

                        protected function init(): void {
                            $this->name = "x";
                        }
                    }

                    final class Child extends Base {
                        public function __construct() {
                            $this->init();
                        }
                    }',
                'expected_issues' => [[3, 'Trait MissingTrait does not exist']],
            ],
            'missingTraitUsedByATrait' => [
                'code' => '<?php
                    trait T1 {
                        use MissingTrait;
                    }

                    class Base {
                        use T1;

                        protected string $name;

                        protected function init(): void {
                            $this->name = "x";
                        }
                    }

                    final class Child extends Base {
                        public function __construct() {
                            $this->init();
                        }
                    }',
                'expected_issues' => [[3, 'Trait MissingTrait does not exist']],
            ],
            'classUsedAsTrait' => [
                'code' => '<?php
                    class NotATrait {}

                    class Base {
                        use NotATrait;

                        protected string $name;

                        protected function init(): void {
                            $this->name = "x";
                        }
                    }

                    final class Child extends Base {
                        public function __construct() {
                            $this->init();
                        }
                    }',
                'expected_issues' => [
                    [4, 'Class NotATrait is not a trait'],
                    [5, 'Trait NotATrait does not exist'],
                ],
            ],
            'interfaceUsedAsTrait' => [
                'code' => '<?php
                    interface NotATrait {}

                    class Base {
                        use NotATrait;

                        protected string $name;

                        protected function init(): void {
                            $this->name = "x";
                        }
                    }

                    final class Child extends Base {
                        public function __construct() {
                            $this->init();
                        }
                    }',
                'expected_issues' => [
                    [4, 'Interface NotATrait is not a trait'],
                    [5, 'Trait NotATrait does not exist'],
                ],
            ],
            'missingTraitNextToAnExistingTrait' => [
                'code' => '<?php
                    trait SetsName {
                        protected function init(): void {
                            $this->name = "x";
                        }
                    }

                    class Base {
                        use MissingTrait, SetsName;

                        protected string $name;
                    }

                    final class Child extends Base {
                        public function __construct() {
                            $this->init();
                        }
                    }',
                'expected_issues' => [[9, 'Trait MissingTrait does not exist']],
            ],
        ];
    }

    /**
     * An issue about a member of `self` in a trait names the trait, whichever class using it is analysed first
     *
     * @param list<string> $messages
     * @param list<string> $classes
     */
    #[DataProvider('providerChecksOfSelfInClassOrders')]
    public function testIssueAboutAMemberOfSelfInATraitNamesTheTrait(string $code, array $messages, array $classes): void
    {
        $this->project_analyzer->setPhpVersion('8.2', 'tests');
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $code = '<?php
            trait HasDefaults {
                private const MAP = ["a" => [1]];
                private static string $key = "a";
                private static array $defaults = [];
                private static array $lists = [];
                private static ArrayObject $object;
                public static function reset(): void {
                    ' . $code . '
                }
            }
            trait HasNestedDefaults { use HasDefaults; }';

        foreach ($classes as $class) {
            $code .= "\nfinal class $class { public static array \$list = []; use "
                . ($class === 'CurlClient' ? 'HasNestedDefaults' : 'HasDefaults') . '; }';
        }

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());

        self::assertSame($messages, array_map(
            static fn(IssueData $issue): string => $issue->message,
            IssueBuffer::getIssuesDataForFile($file_path),
        ));
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     * @psalm-pure
     */
    public static function providerChecksOfSelfInClassOrders(): iterable
    {
        $checks = [
            'is_array' => [
                'if (is_array(self::$defaults)) { self::$defaults = []; }',
                ['Type array<array-key, mixed> for HasDefaults::$defaults is always array<array-key, mixed>'],
            ],
            'negation' => [
                'if (!self::$object) { self::$defaults = []; }',
                ['Type ArrayObject for HasDefaults::$object is never falsy'],
            ],
            'isset' => [
                'self::$defaults = [1]; if (!isset(self::$defaults)) { self::$defaults = []; }',
                ['Cannot resolve types for HasDefaults::$defaults with type list{1} and !isset assertion'],
            ],
            'static property in an offset' => [
                '$lists = ["a" => [1]]; if (is_array($lists[self::$key])) { self::$defaults = []; }',
                ['Type list{1} for $lists[HasDefaults::$key] is always array<array-key, mixed>'],
            ],
            'constant' => [
                'if (is_array(self::MAP["a"])) { self::$defaults = []; }',
                ["Type list{1} for HasDefaults::MAP['a'] is always array<array-key, mixed>"],
            ],
            'class named in the trait' => [
                'if (is_array(AmpClient::$list)) { self::$defaults = []; }',
                ['Type array<array-key, mixed> for AmpClient::$list is always array<array-key, mixed>'],
            ],
            'class named in the trait, offset of self' => [
                'AmpClient::$list = ["a" => [1]]; if (is_array(AmpClient::$list[self::$key])) { self::$defaults = []; }',
                ['Type list{1} for AmpClient::$list[HasDefaults::$key] is always array<array-key, mixed>'],
            ],
            'ternary' => [
                'self::$defaults = is_array(self::$defaults) ? [1] : [2];',
                [
                    'Type array<array-key, mixed> for HasDefaults::$defaults is always array<array-key, mixed>',
                    'Type array<array-key, mixed> for HasDefaults::$defaults is always array<array-key, mixed>'
                        . ', so its negation can never be true',
                ],
            ],
            'match' => [
                'self::$defaults = match (true) { is_array(self::$defaults) => [1], default => [2] };',
                [
                    'Type array<array-key, mixed> for HasDefaults::$defaults is always array<array-key, mixed>'
                        . ', so its negation can never be true',
                ],
            ],
            'literal key that looks like a member' => [
                'self::$lists = [\'see AmpClient::$defaults\' => [1]];
                if (is_array(self::$lists[\'see AmpClient::$defaults\'])) { self::$defaults = []; }',
                ["Type list{1} for HasDefaults::\$lists['see AmpClient::\$defaults'] is always array<array-key, mixed>"],
            ],
        ];

        foreach ($checks as $name => $check) {
            yield $name . ', alphabetical order' => [...$check, ['AmpClient', 'CurlClient', 'NativeClient']];
            yield $name . ', reverse order' => [...$check, ['NativeClient', 'CurlClient', 'AmpClient']];
        }
    }

    /**
     * @param list<string> $expected_issues line and type of each issue
     */
    #[DataProvider('providerTraitsThatUseEachOther')]
    public function testTraitsThatUseEachOtherAreReported(string $code, array $expected_issues): void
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
    public static function providerTraitsThatUseEachOther(): iterable
    {
        return [
            'twoTraits' => [
                'code' => '<?php
                    trait CycA { use CycB; }
                    trait CycB { use CycA; }
                    final class UsesCycle { use CycA; }',
                'expected_issues' => ['2 CircularReference'],
            ],
            'traitListedAfterTheOneThatClosesTheCycle' => [
                'code' => '<?php
                    trait CycA { use CycB; }
                    trait CycB { use CycA, After; }
                    trait After {
                        public function after(): int { return "a"; }
                    }
                    final class UsesCycle { use CycA; }',
                'expected_issues' => ['2 CircularReference', '5 InvalidReturnType'],
            ],
            'checkOfAStaticPropertyInTheCycle' => [
                'code' => '<?php
                    trait CycA {
                        use CycB;
                        private static array $items = [];
                        public static function reset(): void {
                            if (is_array(self::$items)) { self::$items = []; }
                        }
                    }
                    trait CycB { use CycA; }
                    final class UsesCycle { use CycA; }',
                'expected_issues' => ['2 CircularReference', '6 RedundantCondition'],
            ],
            'traitThatUsesItself' => [
                'code' => '<?php
                    trait Cyc { use Cyc; }
                    final class UsesCycle { use Cyc; }',
                'expected_issues' => ['2 CircularReference'],
            ],
            'methodsOfThreeTraitsAreAnalyzed' => [
                'code' => '<?php
                    trait CycA { use CycB; }
                    trait CycB { use Other, CycC; }
                    trait CycC {
                        use CycA;
                        public function inCycle(): int { return "a"; }
                    }
                    trait Other {
                        public function outOfCycle(): int { return "a"; }
                    }
                    final class UsesCycle { use CycA; }',
                'expected_issues' => [
                    '2 CircularReference',
                    '9 InvalidReturnType',
                    '6 InvalidReturnType',
                ],
            ],
            'traitUsedTwiceWithoutCycle' => [
                'code' => '<?php
                    /** @deprecated */
                    trait Base {
                        public function base(): int { return "a"; }
                    }
                    trait Left { use Base; }
                    trait Right { use Base; }
                    final class UsesBoth { use Left, Right; }',
                'expected_issues' => ['6 DeprecatedTrait', '4 InvalidReturnType', '7 DeprecatedTrait'],
            ],
            'constructorCallsMethodThatSetsTheProperty' => [
                'code' => '<?php
                    trait CycA {
                        use CycB;
                        private function init(): void {
                            $this->x = 1;
                        }
                    }
                    trait CycB { use CycA; }
                    final class UsesCycle {
                        use CycA;
                        private int $x;
                        public function __construct() {
                            $this->init();
                        }
                    }',
                'expected_issues' => ['2 CircularReference'],
            ],
            'constructorCallsMethodOfATraitListedAfterTheOneThatClosesTheCycle' => [
                'code' => '<?php
                    trait CycA { use CycB; }
                    trait CycB { use CycA, After; }
                    trait After {
                        private function init(): void {
                            $this->x = 1;
                        }
                    }
                    final class UsesCycle {
                        use CycA;
                        private int $x;
                        public function __construct() {
                            $this->init();
                        }
                    }',
                'expected_issues' => ['2 CircularReference'],
            ],
            'constructorCallsMethodOfTheClass' => [
                'code' => '<?php
                    trait CycA { use CycB; }
                    trait CycB { use CycA; }
                    final class UsesCycle {
                        use CycA;
                        private int $x;
                        public function __construct() {
                            $this->init();
                        }
                        private function init(): void {
                            $this->x = 1;
                        }
                    }',
                'expected_issues' => ['2 CircularReference'],
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'propertyDeclaredTheSameWayByAClassAndItsTrait' => [ // #11506
                'code' => '<?php
                    trait T {
                        protected ?self $self = null;
                        protected int $promoted;
                        protected $untyped;
                        public private(set) int $set = 1;
                        /** @var int */
                        protected $documented = 1;
                        protected ?int $nullable = null;
                        protected int $same = 1;
                        protected array $list = [1, "k" => "v"];
                        protected int $constant = PHP_INT_SIZE;
                        protected int $computed = 1 + 1;
                        protected bool $bool = TRUE;
                        protected float $float = 1;
                    }

                    final class C {
                        use T;
                        protected ?self $self = null;
                        protected $untyped = null;
                        public int $set = 1;
                        /** @var int */
                        protected $documented = 1;
                        protected int|null $nullable = null;
                        protected int $same = 1;
                        protected array $list = [1, "k" => "v"];
                        protected int $constant = PHP_INT_SIZE;
                        protected int $computed = 2;
                        protected bool $bool = true;
                        protected float $float = 1.0;
                        public function __construct(protected int $promoted = 5) {}
                    }

                    trait OfTheParent { protected int $p = 1; }
                    class Par { use OfTheParent; }
                    final class Chi extends Par { protected int $p = 2; }

                    trait One { protected int $t = 1; }
                    trait Two { protected int $t = 1; }
                    final class Both { use One, Two; }

                    class Value {}
                    trait OfValue { public ?Value $v = null; protected ?Shape $s = null; protected int $zero = 0; }
                    final class Shape {
                        use OfValue;
                        public ?value $v = null;
                        protected ?self $s = null;
                        protected int $zero = -0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPropertyType', 'InvalidClass'],
                'php_version' => '8.4',
            ],
            'propertyOfABuiltinParentIsComparedWithoutTheTypeAndDefaultOfItsStub' => [ // #11506
                'code' => '<?php
                    trait T {
                        protected int $line = 0;
                        protected string $file = "";
                    }
                    final class MyException extends Exception { use T; }

                    trait C {
                        /** @var int|string */
                        protected $code = 0;
                    }
                    final class MyPdoException extends PDOException { use C; }',
                'assertions' => [],
                'ignored_issues' => ['NonInvariantPropertyType'],
                'php_version' => '8.4',
            ],
            'iterablePropertyOfATraitIsTheSameAsTraversableOrArray' => [ // #11506
                'code' => '<?php
                    trait I { protected iterable $items = []; }
                    final class Items {
                        use I;
                        protected \\Traversable|array $items = [];
                    }

                    trait NullableI { protected ?iterable $items = null; }
                    final class NullableItems {
                        use NullableI;
                        protected \\Traversable|array|null $items = null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'traitOverridesAnInheritedPropertyWithADefaultValueOfItsOwnFromPhp85' => [ // #11506
                'code' => '<?php
                    class Base { public int $b = 1; }
                    trait OfTheChild { public int $b = 2; }
                    final class Child extends Base { use OfTheChild; }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'ownMethodOfATraitIsUsedInsteadOfTheMethodItAdaptsFromAnotherTrait' => [
                'code' => '<?php
                    trait T {
                        public function foo(): string {
                            return "";
                        }
                    }

                    trait T2 {
                        use T {
                            foo as private;
                        }

                        public function foo(): string {
                            return "own";
                        }
                    }

                    final class C {
                        use T2;
                    }

                    $a = (new C)->foo();',
                'assertions' => [
                    '$a===' => 'string',
                ],
            ],
            'ownMethodOfAClassIsUsedInsteadOfTheTraitMethodAdaptedAsPrivate' => [
                'code' => '<?php
                    class P {
                        public function __call(string $name, array $arguments): int {
                            return 1;
                        }
                    }

                    trait T {
                        public function foo(): string {
                            return "";
                        }
                    }

                    final class C extends P {
                        use T {
                            foo as private;
                        }

                        public function foo(): string {
                            return "own";
                        }
                    }

                    $a = (new C)->foo();',
                'assertions' => [
                    '$a===' => 'string',
                ],
            ],
            'ownMethodOfAClassWithoutAMagicCallIsPublicWhenTheTraitMethodIsAdaptedAsPrivate' => [
                'code' => '<?php
                    trait T {
                        public function foo(): string {
                            return "";
                        }
                    }

                    final class C {
                        use T {
                            foo as private;
                        }

                        public function foo(): string {
                            return "own";
                        }
                    }

                    $a = (new C)->foo();',
                'assertions' => [
                    '$a===' => 'string',
                ],
            ],
            'parentClassConstantAndStaticPropertyInATraitAreTheOnesOfTheClassUsingIt' => [
                'code' => '<?php
                    class Box {
                        /** @var "box"|"crate" */
                        public const KIND = "box";
                        /** @var "box"|"other" */
                        public static string $count = "box";
                    }

                    trait Describes {
                        public function describe(): void {
                            $name = parent::class;
                            /** @psalm-check-type-exact $name = Box::class */;
                            $kind = parent::KIND;
                            /** @psalm-check-type-exact $kind = "box" */;
                            $count = parent::$count;
                            /** @psalm-check-type-exact $count = "box"|"other" */;
                        }
                    }

                    final class UsesTrait extends Box {
                        use Describes;

                        /** @var "crate" */
                        public const KIND = "crate";
                    }',
            ],
            'callableArrayOfTheParentInATraitIsAMethodOfTheParentOfTheUsingClass' => [
                'code' => '<?php
                    class Box {
                        public static function cmp(int $a, int $b): int {
                            return $a <=> $b;
                        }
                    }

                    trait Sorts {
                        /**
                         * @param list<int> $a
                         * @return list<int>
                         */
                        public function sort(array $a): array {
                            usort($a, [parent::class, "cmp"]);
                            return $a;
                        }
                    }

                    final class UsesTrait extends Box {
                        use Sorts;
                    }',
            ],
            'selfConstantInTheTypeOfATraitPropertyIsTheOneOfTheUsingClass' => [
                'code' => '<?php
                    trait HasKind {
                        /** @var self::KIND */
                        public int $kind = 5;
                    }
                    final class UsesTrait {
                        use HasKind;
                        /** @var 5 */
                        public const KIND = 5;
                    }
                    $kind = (new UsesTrait())->kind;
                    $vars = get_object_vars(new UsesTrait());',
                'assertions' => [
                    '$kind===' => '5',
                    '$vars===' => 'array{kind: 5}',
                ],
            ],
            'selfConstantInTheTypeOfAStaticTraitPropertyIsTheOneOfTheUsingClass' => [
                'code' => '<?php
                    trait HasKind {
                        /** @var self::KIND */
                        public static int $kind = 5;
                    }
                    class UsesTrait {
                        use HasKind;
                        /** @var 5 */
                        public const KIND = 5;
                    }
                    final class OtherUser {
                        use HasKind;
                        /** @var 6 */
                        public const KIND = 6;
                    }
                    final class Child extends UsesTrait {}
                    $kind = UsesTrait::$kind;
                    $other = OtherUser::$kind;
                    $inherited = Child::$kind;',
                'assertions' => [
                    '$kind===' => '5',
                    '$other===' => '6',
                    '$inherited===' => '5',
                ],
                'ignored_issues' => ['InvalidPropertyAssignmentValue'],
            ],
            'selfClassAndParentClassInTheTypesOfATraitAreThoseOfTheUsingClass' => [
                'code' => '<?php
                    trait HasName {
                        /** @var self::class */
                        public string $name = self::class;

                        /** @var array{self::class: parent::class} */
                        public array $parents = [self::class => parent::class];

                        /**
                         * @param self::class $name
                         * @return array{self::class: self::class}
                         */
                        public function rename(string $name): array {
                            $this->name = $name;
                            return [self::class => $name];
                        }
                    }

                    class Base {}
                    class Node extends Base { use HasName; }
                    final class ChildNode extends Node {}
                    final class Leaf extends Base { use HasName; }

                    $child = new ChildNode();
                    $name = $child->name;
                    $parents = $child->parents;
                    $renamed = $child->rename(Node::class);
                    $leaf = (new Leaf())->name;',
                'assertions' => [
                    '$name===' => 'Node::class',
                    '$parents===' => 'array{Node::class: Base::class}',
                    '$renamed===' => 'array{Node::class: Node::class}',
                    '$leaf===' => 'Leaf::class',
                ],
            ],
            'selfClassInATraitConstantIsTheUsingClass' => [
                'code' => '<?php
                    trait Listed {
                        public const string NAME = self::class;
                    }

                    final class UsesListed {
                        use Listed;
                    }

                    $name = UsesListed::NAME;

                    /** @param class-string<UsesListed> $class */
                    function takesUser(string $class): void {
                        echo $class;
                    }

                    takesUser(UsesListed::NAME);',
                'assertions' => [
                    '$name===' => 'UsesListed::class',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'selfClassInATraitConstantIsTheClassUsingTheTraitItself' => [
                'code' => '<?php
                    trait Listed {
                        public const string NAME = self::class;
                    }

                    trait Tagged {
                        use Listed;
                    }

                    class Page { use Listed; }
                    final class ChildPage extends Page {}
                    final class Post { use Listed; }
                    final class Tag { use Tagged; }
                    enum Status: string {
                        use Listed;
                        case Active = self::NAME;
                    }

                    $page = Page::NAME;
                    $child = ChildPage::NAME;
                    $post = Post::NAME;
                    $tag = Tag::NAME;
                    $status = Status::NAME;
                    $active = Status::Active->value;',
                'assertions' => [
                    '$page===' => 'Page::class',
                    '$child===' => 'Page::class',
                    '$post===' => 'Post::class',
                    '$tag===' => 'Tag::class',
                    '$status===' => 'Status::class',
                    '$active===' => 'Status::class',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'selfClassNestedInTheValueOfATraitConstant' => [
                'code' => '<?php
                    trait Listed {
                        public const array MAP = [self::class => ["name" => self::class]];
                        public const array SPREAD = [...[self::class], "end"];
                        public const string OFFSET = ["name" => self::class]["name"];
                        public const string LABEL = self::class . "::label";
                        public const string|false TERNARY = self::class ? self::class : false;
                        public const string SHORT_TERNARY = self::class ?: "none";
                        public const string COALESCE = self::class ?? "none";
                        public const string BEFORE = self::NAME;
                        public const string NAME = self::class;
                        public const string COPY = self::NAME;
                        public const string COPY_LABEL = "a " . self::COPY;
                    }

                    final class Page { use Listed; }
                    final class Post { use Listed; }

                    $map = Page::MAP;
                    $other_map = Post::MAP;
                    $spread = Page::SPREAD;
                    $offset = Page::OFFSET;
                    $label = Page::LABEL;
                    $other_label = Post::LABEL;
                    $ternary = Page::TERNARY;
                    $short_ternary = Page::SHORT_TERNARY;
                    $coalesce = Page::COALESCE;
                    $before = Page::BEFORE;
                    $copy = Page::COPY;
                    $copy_label = Page::COPY_LABEL;',
                'assertions' => [
                    '$map===' => 'array{Page::class: array{name: Page::class}}',
                    '$other_map===' => 'array{Post::class: array{name: Post::class}}',
                    '$spread===' => "list{Page::class, 'end'}",
                    '$offset===' => 'Page::class',
                    '$label===' => "'Page::label'",
                    '$other_label===' => "'Post::label'",
                    '$ternary===' => 'Page::class',
                    '$short_ternary===' => 'Page::class',
                    '$coalesce===' => 'Page::class',
                    '$before===' => 'Page::class',
                    '$copy===' => 'Page::class',
                    '$copy_label===' => "'a Page'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'traitConstantReadsAConstantOfTheUsingClass' => [
                'code' => '<?php
                    trait Listed {
                        public const string LABEL = "a " . self::KIND;
                        public const int MASK = ~self::BITS;
                    }

                    final class Page {
                        use Listed;
                        public const string KIND = "page";
                        public const int BITS = 1;
                    }

                    final class Post {
                        use Listed;
                        public const string KIND = "post";
                        public const int BITS = 2;
                    }

                    $page = Page::LABEL;
                    $post = Post::LABEL;
                    $page_mask = Page::MASK;
                    $post_mask = Post::MASK;',
                'assertions' => [
                    '$page===' => "'a page'",
                    '$post===' => "'a post'",
                    '$page_mask===' => '-2',
                    '$post_mask===' => '-3',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'traitConstantWithoutSelfClassKeepsItsType' => [
                'code' => '<?php
                    trait Listed {
                        public const string TRAIT_NAME = Listed::class;
                        public const string PLAIN = "x";
                        public const string COPY = self::PLAIN;
                        public const array ITEMS = ["a" => 1, "b" => [self::PLAIN]];
                        /** @var non-empty-string */
                        public const string DOCUMENTED = "x";
                    }

                    final class Page { use Listed; }

                    class Post {
                        public const string NAME = self::class;
                    }
                    final class ChildPost extends Post {}

                    $trait_name = Page::TRAIT_NAME;
                    $copy = Page::COPY;
                    $items = Page::ITEMS;
                    $documented = Page::DOCUMENTED;
                    $post = ChildPost::NAME;',
                'assertions' => [
                    '$trait_name===' => 'Listed::class',
                    '$copy===' => "'x'",
                    '$items===' => "array{a: 1, b: list{'x'}}",
                    '$documented===' => "'x'",
                    '$post===' => 'Post::class',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'selfClassInATraitConstantReadInTheTraitIsTheUsingClass' => [
                'code' => '<?php
                    trait Listed {
                        public const string NAME = self::class;

                        /** @return class-string<Page> */
                        public function getName(): string {
                            return self::NAME;
                        }
                    }

                    trait Tagged {
                        use Listed;
                    }

                    final class Page { use Tagged; }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'selfClassInATraitConstantIsExactlyTheUsingClass' => [
                'code' => '<?php
                    trait Listed {
                        public const string NAME = self::class;
                    }

                    /** @psalm-suppress MissingClassConstType */
                    class Page {
                        use Listed;
                        public const LIMIT = 10;
                    }

                    final class ChildPage extends Page {}

                    $name = Page::NAME;
                    $limit = $name::LIMIT;',
                'assertions' => [
                    '$limit===' => '10',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'selfClassInATraitConstantSatisfiesTheTypeOfTheOverriddenConstant' => [
                'code' => '<?php
                    class Base {
                        /** @var class-string<Page> */
                        public const NAME = Page::class;
                    }

                    trait Listed {
                        public const string NAME = self::class;
                    }

                    final class Page extends Base { use Listed; }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'selfOfATraitPropertyIsTheUsingClassInAWriteOnAChild' => [
                'code' => '<?php
                    trait Linked {
                        public ?self $next = null;
                        /** @var array<self> */
                        public array $all = [];
                        public ?parent $origin = null;
                    }
                    class Origin {}
                    class Node extends Origin { use Linked; }
                    class ChildNode extends Node {
                        public function add(): void {
                            $this->next = new Node();
                            $this->all[] = new Node();
                        }
                    }
                    function attachTo(ChildNode $child): void {
                        $child->next = new Node();
                        $child->all = [new Node()];
                        $child->origin = new Origin();
                    }',
            ],
            'selfOfAStaticTraitPropertyIsTheUsingClassInAWriteOnAChild' => [
                'code' => '<?php
                    trait HasInstance {
                        public static ?self $instance = null;
                    }
                    class Node { use HasInstance; }
                    class ChildNode extends Node {
                        public static function init(): void {
                            self::$instance = new Node();
                            static::$instance = new Node();
                        }
                    }
                    ChildNode::$instance = new Node();',
            ],
            'selfOfAHookedTraitPropertyIsTheUsingClassAfterAWriteOnAChild' => [
                'code' => '<?php
                    trait Linked {
                        public ?self $next = null {
                            get => $this->next;
                            set(?self $next) { $this->next = $next; }
                        }
                    }
                    class Node { use Linked; }
                    class ChildNode extends Node {}
                    $child = new ChildNode();
                    $child->next = new ChildNode();
                    $next = $child->next;',
                'assertions' => [
                    '$next===' => 'Node|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'selfOfATraitPropertyIsTheUsingClassInAReferenceToThePropertyOfAChild' => [
                'code' => '<?php
                    trait Linked {
                        public ?self $next = null;
                    }
                    class Node { use Linked; }
                    class ChildNode extends Node {}
                    $child = new ChildNode();
                    $next = &$child->next;
                    $next = new Node();',
            ],
            'selfOfATraitPropertyIsTheUsingClassInAReadInAChild' => [
                'code' => '<?php
                    trait Linked {
                        public ?self $next = null;
                        public ?parent $origin = null;
                    }
                    class Origin {}
                    class Node extends Origin { use Linked; }
                    class ChildNode extends Node {
                        public function isLinkedToAChild(): bool {
                            return $this->next instanceof ChildNode;
                        }
                        public function mayBeLinkedToAChild(): bool {
                            return $this->next === null || $this->next instanceof ChildNode;
                        }
                        public function mayComeFromANode(): bool {
                            return $this->origin === null || $this->origin instanceof Node;
                        }
                    }',
            ],
            'selfConstantInTheTypeOfAPropertyIsTheOneOfTheDeclaringClassInAWriteOnAChild' => [
                'code' => '<?php
                    class HasKind {
                        const KIND = 1;
                        /** @var self::KIND */
                        public int $kind = 1;
                        /** @var self::KIND */
                        public static int $defaultKind = 1;
                    }
                    class OtherKind extends HasKind {
                        const KIND = 2;
                    }
                    $other = new OtherKind();
                    $other->kind = 1;
                    OtherKind::$defaultKind = 1;',
                'assertions' => [],
                'ignored_issues' => ['InvalidClassConstantType'],
            ],
            'parentInTheTypeOfAPropertyIsTheOneOfTheDeclaringClassInAReferenceToThePropertyOfAChild' => [
                'code' => '<?php
                    class Origin {}
                    class Node extends Origin {
                        public ?parent $origin = null;
                    }
                    class ChildNode extends Node {}
                    $child = new ChildNode();
                    $origin = &$child->origin;
                    $origin = new Origin();',
            ],
            'docblockTypeWithSelfOfATraitPropertyFitsItsNativeTypeInAGenericChild' => [
                'code' => '<?php
                    /** @template T */
                    trait Linked {
                        /** @var ?self<T> */
                        public ?self $next = null;
                    }
                    /** @template T */
                    class Node {
                        /** @use Linked<T> */
                        use Linked;
                    }
                    /**
                     * @template U
                     * @extends Node<list<U>>
                     */
                    class ListNode extends Node {}',
            ],
            'docblockTypeWithParentFitsItsNativeTypeInAChild' => [
                'code' => '<?php
                    interface Named {}
                    class Origin {}
                    class Node extends Origin {
                        /** @var (parent&Named)|null */
                        public ?parent $origin = null;
                    }
                    final class ChildNode extends Node {}',
            ],
            'constantOfTheFirstTraitDeclaringItWins' => [
                'code' => '<?php
                    trait HasLimit {
                        public const int LIMIT = 10;
                    }

                    trait HasDeprecatedLimit {
                        #[\\Deprecated]
                        public const int LIMIT = 10;
                    }

                    final class Quota {
                        use HasLimit, HasDeprecatedLimit;
                    }

                    $limit = Quota::LIMIT;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'traitConstantIsNotChangedByTheAdaptationOfAMethodOfItsName' => [
                'code' => '<?php
                    trait Greets {
                        public const string hello = "hi";

                        public function hello(): string {
                            return self::hello;
                        }
                    }

                    final class Greeter {
                        use Greets {
                            hello as greet;
                        }
                    }

                    trait Counts {
                        public const int count = 1;

                        public function count(): int {
                            return self::count;
                        }
                    }

                    final class Counter {
                        use Counts {
                            count as protected;
                        }
                    }

                    $hello = Greeter::hello;
                    $count = Counter::count;',
                'assertions' => [
                    '$hello===' => "'hi'",
                    '$count===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'adaptationsOfMethodsTheTraitsHave' => [
                'code' => '<?php
                    trait Greets {
                        public function hello(): void {}
                    }

                    trait Waves {
                        public function hello(): void {}
                        public function wave(): void {}
                    }

                    trait GreetsToo {
                        use Greets;
                    }

                    final class Greeter {
                        use Greets, Waves {
                            Waves::hello insteadof Greets;
                            hello as protected helloAlias;
                            Waves::wave as waveAlias;
                        }
                    }

                    final class GreeterToo {
                        use GreetsToo {
                            hello as greet;
                        }
                    }',
            ],
            'staticReturnOfTraitMethodOverriddenByMethodOfLaterTrait' => [
                'code' => '<?php
                    trait A {
                        public function get(): static {
                            return $this;
                        }
                    }

                    trait B {
                        public function get(): static {
                            return $this;
                        }
                    }

                    class C {
                        use A;
                    }

                    class D extends C {
                        use B;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'parentReturnOfTraitMethodIsTheParentOfTheClassUsingTheTrait' => [
                'code' => <<<'PHP'
                    <?php
                    class A {}

                    class C extends A {}

                    trait B {
                        public function get(): parent {
                            return new C();
                        }
                    }

                    class D extends C {
                        use B;
                    }

                    class E extends D {
                        #[\Override]
                        public function get(): C {
                            return new C();
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'parentInTheSignatureOfAStaticTraitMethodIsTheParentOfTheClassUsingTheTrait' => [
                'code' => <<<'PHP'
                    <?php
                    class P {}

                    trait T {
                        public static function make(): parent {
                            return new parent();
                        }

                        public static function eat(parent $p): void {
                            echo $p::class;
                        }
                    }

                    class Q extends P {
                        use T;
                    }

                    class R extends Q {}

                    /** @param callable(P): void $c */
                    function feed(callable $c): void {
                        $c(new P());
                    }

                    $made = R::make();
                    $makeClosure = R::make(...);
                    $madeByClosure = $makeClosure();
                    feed(R::eat(...));
                    PHP,
                'assertions' => [
                    '$made===' => 'P',
                    '$madeByClosure===' => 'P',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'parentReturnOfAnInheritedMethodSatisfyingAnAbstractTraitMethodIsTheParentOfTheClassDeclaringIt' => [
                'code' => <<<'PHP'
                    <?php
                    class P {}

                    class Q extends P {
                        public function get(): parent {
                            return new parent();
                        }

                        public static function make(): parent {
                            return new parent();
                        }
                    }

                    trait T {
                        abstract public function get(): P;

                        abstract public static function make(): P;
                    }

                    class R extends Q {
                        use T;
                    }

                    class S extends R {}

                    $got = (new R())->get();
                    $gotFromChild = (new S())->get();
                    $made = R::make();
                    $madeByChild = S::make();
                    PHP,
                'assertions' => [
                    '$got===' => 'P',
                    '$gotFromChild===' => 'P',
                    '$made===' => 'P',
                    '$madeByChild===' => 'P',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'parentReturnOfTheCallStaticOfATraitIsTheParentOfTheClassUsingTheTrait' => [
                'code' => <<<'PHP'
                    <?php
                    class P {}

                    trait T {
                        public static function __callStatic(string $name, array $args): parent {
                            return new parent();
                        }
                    }

                    class Q extends P {
                        use T;

                        protected static function hidden(): int {
                            return 1;
                        }
                    }

                    class R extends Q {}

                    $made = R::hidden();
                    PHP,
                'assertions' => [
                    '$made===' => 'P',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nullableStaticReturnOfTraitMethodOverriddenByChild' => [
                'code' => <<<'PHP'
                    <?php
                    trait B {
                        public function get(): ?static {
                            return null;
                        }
                    }

                    class D {
                        use B;
                    }

                    class E extends D {
                        #[\Override]
                        public function get(): ?static {
                            return null;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'selfReturnOfTraitMethodIsTheClassUsingTheTrait' => [
                'code' => <<<'PHP'
                    <?php
                    interface SomeInterface
                    {
                        public function duplicate(): self;
                    }

                    trait SomeTrait
                    {
                        public function duplicate(): self
                        {
                            return new self();
                        }
                    }

                    class Concrete implements SomeInterface
                    {
                        use SomeTrait;
                    }

                    class ConcreteChild extends Concrete
                    {
                        public function duplicate(): self
                        {
                            return new self();
                        }
                    }

                    class Other implements SomeInterface
                    {
                        use SomeTrait;

                        public function duplicate(): self
                        {
                            return new self();
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constructorInitializesPropertyThroughMethodOfNestedTrait' => [
                'code' => '<?php
                    class MyClass {
                        use Outer;

                        public function __construct(string $text) {
                            $this->setContent($text);
                        }
                    }

                    trait Outer {
                        use Inner;
                    }

                    trait Inner {
                        protected string $content;

                        public function setContent(string $text): void {
                            $this->content = $text;
                        }
                    }',
            ],
            'constructorInitializesPropertyThroughMethodOfTwiceNestedTrait' => [
                'code' => '<?php
                    class MyClass {
                        use Outer;

                        public function __construct(string $text) {
                            $this->setContent($text);
                        }
                    }

                    trait Outer {
                        use Middle;
                    }

                    trait Middle {
                        use Inner;
                    }

                    trait Inner {
                        protected string $content;

                        public function setContent(string $text): void {
                            $this->content = $text;
                        }
                    }',
            ],
            'constructorOfTheTraitListedBeforeTheExcludedOne' => [
                'code' => '<?php
                    trait A {
                        public function __construct() {
                            $this->x = 1;
                        }
                    }

                    trait B {
                        public function __construct() {}
                    }

                    class C {
                        use A, B {
                            A::__construct insteadof B;
                        }

                        private int $x;

                        public function getX(): int {
                            return $this->x;
                        }
                    }',
            ],
            'constructorOfTheClassBeforeATraitWithAnAbstractOne' => [
                'code' => '<?php
                    trait T {
                        abstract public function __construct();
                    }

                    class C {
                        private int $x;

                        public function __construct() {
                            $this->x = 1;
                        }

                        use T;

                        public function getX(): int {
                            return $this->x;
                        }
                    }',
            ],
            'propertyHookOfAGenericTrait' => [
                'code' => '<?php
                    /** @template T */
                    trait Box {
                        /** @var T */
                        private mixed $value;

                        /** @var T */
                        public mixed $hooked {
                            get => $this->value;
                        }

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @template U */
                    trait Outer {
                        /** @use Box<U> */
                        use Box;
                    }

                    class_alias(Box::class, BoxAlias::class);

                    final class Direct {
                        /** @use Box<int> */
                        use Box;
                    }

                    final class Nested {
                        /** @use Outer<int> */
                        use Outer;
                    }

                    final class Aliased {
                        /** @use BoxAlias<int> */
                        use BoxAlias;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'methodOfTheClassIsNotMadePrivateByTheVisibilityOfANestedTrait' => [
                'code' => '<?php
                    trait Inner {
                        public function f(): void {}
                    }

                    trait Outer {
                        use Inner {
                            f as private;
                        }
                    }

                    class Consumer {
                        use Outer;

                        public function f(): void {}
                    }

                    (new Consumer)->f();',
            ],
            'methodExcludedByInsteadofIsNotMadePrivateByTheVisibilityOfANestedTrait' => [
                'code' => '<?php
                    trait Inner {
                        public function f(): void {}
                    }

                    trait Other {
                        public function f(): void {}
                    }

                    trait Outer {
                        use Inner {
                            f as private;
                        }
                    }

                    class Consumer {
                        use Outer, Other {
                            Other::f insteadof Outer;
                        }
                    }

                    (new Consumer)->f();',
            ],
            'visibilityChangedInANestedTraitReachesTheClass' => [
                'code' => '<?php
                    trait Inner {
                        protected function exposed(): void {}
                        protected function overridden(): void {}
                    }

                    trait Outer {
                        use Inner {
                            exposed as public;
                            overridden as public;
                        }
                    }

                    class Plain {
                        use Outer;
                    }

                    class Narrowing {
                        use Outer {
                            overridden as protected;
                        }
                    }

                    (new Plain)->exposed();
                    (new Plain)->overridden();
                    (new Narrowing)->exposed();',
            ],
            'docblockOfATraitMethodLeftOutByInsteadofIsNotReported' => [
                'code' => '<?php
                    trait A {
                        public function run(string $s): string {
                            return $s;
                        }
                    }

                    trait B {
                        /** @psalm-taint-sink html $nope */
                        public function run(string $s): string {
                            return $s;
                        }
                    }

                    final class U {
                        use A, B {
                            A::run insteadof B;
                        }
                    }',
            ],
            'insteadofPicksTheTraitListedSecond' => [
                'code' => <<<'PHP'
                    <?php
                    trait A { public function items(): int { return 1; } }
                    trait B { public function items(): string { return "b"; } }

                    final class Post {
                        use A, B {
                            B::items insteadof A;
                            A::items as oldItems;
                        }
                    }

                    $items = (new Post())->items();
                    $old = (new Post())->oldItems();

                    /** @psalm-check-type-exact $items = string */
                    /** @psalm-check-type-exact $old = int */
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'insteadofPicksTheTraitListedFirst' => [
                'code' => <<<'PHP'
                    <?php
                    trait A { public function items(): int { return 1; } }
                    trait B { public function items(): string { return "b"; } }

                    final class Post {
                        use A, B {
                            A::items insteadof B;
                            B::items as oldItems;
                        }
                    }

                    $items = (new Post())->items();
                    $old = (new Post())->oldItems();

                    /** @psalm-check-type-exact $items = int */
                    /** @psalm-check-type-exact $old = string */
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'insteadofAndAliasWithTheTraitsReversed' => [
                'code' => <<<'PHP'
                    <?php
                    trait A { public function items(): int { return 1; } }
                    trait B { public function items(): string { return "b"; } }

                    final class Post {
                        use B, A {
                            B::items insteadof A;
                            A::items as oldItems;
                        }
                    }

                    $items = (new Post())->items();
                    $old = (new Post())->oldItems();

                    /** @psalm-check-type-exact $items = string */
                    /** @psalm-check-type-exact $old = int */
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'insteadofPicksTheTraitListedFirstWithTheTraitsReversed' => [
                'code' => <<<'PHP'
                    <?php
                    trait A { public function items(): int { return 1; } }
                    trait B { public function items(): string { return "b"; } }

                    final class Post {
                        use B, A {
                            A::items insteadof B;
                            B::items as oldItems;
                        }
                    }

                    $items = (new Post())->items();
                    $old = (new Post())->oldItems();

                    /** @psalm-check-type-exact $items = int */
                    /** @psalm-check-type-exact $old = string */
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'insteadofExcludesEveryListedTraitOfAnImportedNamespace' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Lib {
                        trait A { public function items(): int { return 1; } }
                        trait B { public function items(): string { return "b"; } }
                        trait C { public function items(): float { return 1.5; } }
                    }

                    namespace App {
                        use Lib\A;
                        use Lib\B as Renamed;
                        use Lib\C;

                        final class Post {
                            use A, Renamed, C {
                                C::items insteadof A, Renamed;
                            }
                        }

                        $items = (new Post())->items();
                    }

                    /** @psalm-check-type-exact $items = float */
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constructorCallsATraitMethodThatChecksInstanceofThis' => [
                'code' => '<?php
                    interface MyInterface {}

                    trait MyTrait {
                        public function doSomething(): void {
                            if ($this instanceof MyInterface) {
                                return;
                            }
                        }
                    }

                    class MyClass implements MyInterface {
                        use MyTrait;

                        protected string $foo;
                        protected string $bar;

                        public function __construct() {
                            $this->foo = "cow";
                            $this->doSomething();
                            $this->bar = "cow";
                        }
                    }',
            ],
            'instanceofInterfaceInATraitUsedByAFinalClass' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    trait Runs {
                        public string $result = "none";

                        public function run(): void {
                            if ($this instanceof HasName) {
                                $this->result = $this->name() . $this->result;
                            }
                        }
                    }

                    final class Plain {
                        use Runs;
                    }',
            ],
            'instanceofTwoInterfacesInATraitUsedByAFinalClass' => [
                'code' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    interface HasAge {
                        public function age(): int;
                    }

                    trait Runs {
                        public string $result = "none";

                        public function run(): void {
                            if ($this instanceof HasName && $this instanceof HasAge) {
                                $this->result = $this->name() . $this->age() . $this->result;
                            }
                        }
                    }

                    final class Plain {
                        use Runs;
                    }',
            ],
            'instanceofAnUnrelatedClassInATraitUsedByAFinalClass' => [
                'code' => '<?php
                    class Model {
                        public function name(): string {
                            return "model";
                        }
                    }

                    trait Runs {
                        public string $result = "none";

                        public function run(): void {
                            if ($this instanceof Model) {
                                $this->result = $this->name() . $this->result;
                            }
                        }
                    }

                    final class Plain {
                        use Runs;
                    }',
            ],
            'instanceofAnotherClassUsingTheTraitIsCheckedForThatClass' => [
                'code' => '<?php
                    trait Lines {
                        public function add(int $quantity): string {
                            $suffix = "";
                            if ($this instanceof Invoice) {
                                $suffix = $this->addLine($quantity, "invoice");
                                $f = function () use ($quantity): string {
                                    return $this->addLine($quantity, "closure");
                                };
                                $suffix .= $f();
                            }

                            return $suffix;
                        }

                        public function child(int $quantity): string {
                            if ($this instanceof Bill) {
                                return $this->addLine($quantity, "bill");
                            }

                            return $this->name();
                        }
                    }

                    class Invoice {
                        use Lines;

                        public function addLine(int $quantity, string $kind): string {
                            return $quantity . $kind;
                        }

                        public function name(): string {
                            return "invoice";
                        }
                    }

                    class Bill {
                        public function addLine(int $quantity, string $kind): string {
                            return $quantity . $kind;
                        }
                    }

                    final class SpecialBill extends Bill {
                        use Lines;

                        public function name(): string {
                            return "bill";
                        }
                    }

                    class Order {
                        use Lines;

                        public function addLine(int $quantity): string {
                            return (string) $quantity;
                        }

                        public function name(): string {
                            return "order";
                        }
                    }',
            ],
            'everyFormOfAnInstanceofAnotherClassUsingTheTraitIsCheckedForThatClass' => [
                'code' => '<?php
                    trait Forms {
                        public function guard(int $quantity): string {
                            if (!$this instanceof FormInvoice) {
                                return "";
                            }

                            return $this->addLine($quantity, "guard");
                        }

                        public function ternary(int $quantity): string {
                            return $this instanceof FormInvoice ? $this->addLine($quantity, "ternary") : "";
                        }

                        public function both(int $quantity): bool {
                            return $this instanceof FormInvoice && $this->addLine($quantity, "and") !== "";
                        }

                        public function notOrder(): void {
                            if (!$this instanceof FormOrder) {
                                $this->invoiceOnly();
                            }
                        }
                    }

                    trait InvoiceForms {
                        use Forms;
                    }

                    class FormInvoice {
                        use InvoiceForms;

                        public function addLine(int $quantity, string $kind): string {
                            return $quantity . $kind;
                        }

                        public function invoiceOnly(): void {}
                    }

                    final class FormOrder {
                        use Forms;

                        public function addLine(int $quantity): string {
                            return (string) $quantity;
                        }
                    }',
            ],
            'traitPropertiesTypedSelf' => [
                'code' => '<?php
                    trait MyTrait {
                        private static self $instance;
                        public ?self $next = null;
                    }

                    class Implementor {
                        use MyTrait;
                    }

                    class Child extends Implementor {}',
            ],
            'constructorCallsAPrivateAliasOfATraitMethodThatSetsAProperty' => [
                'code' => '<?php
                    trait TraitA {
                        private string $foo;

                        public function init(string $foo): void {
                            $this->foo = $foo;
                        }
                    }

                    class A {
                        use TraitA {
                            TraitA::init as private initTraitA;
                        }

                        public function __construct(string $foo) {
                            $this->initTraitA($foo);
                        }
                    }',
            ],
            'accessiblePrivateMethodFromTrait' => [
                'code' => '<?php
                    trait T {
                        private function fooFoo(): void {
                        }
                    }

                    class B {
                        use T;

                        public function doFoo(): void {
                            $this->fooFoo();
                        }
                    }',
            ],
            'accessibleProtectedMethodFromTrait' => [
                'code' => '<?php
                    trait T {
                        protected function fooFoo(): void {
                        }
                    }

                    class B {
                        use T;

                        public function doFoo(): void {
                            $this->fooFoo();
                        }
                    }',
            ],
            'accessiblePublicMethodFromTrait' => [
                'code' => '<?php
                    trait T {
                        public function fooFoo(): void {
                        }
                    }

                    class B {
                        use T;

                        public function doFoo(): void {
                            $this->fooFoo();
                        }
                    }',
            ],
            'accessiblePrivatePropertyFromTrait' => [
                'code' => '<?php
                    trait T {
                        /** @var string */
                        private $fooFoo = "";
                    }

                    class B {
                        use T;

                        public function doFoo(): void {
                            echo $this->fooFoo;
                            $this->fooFoo = "hello";
                        }
                    }',
            ],
            'accessibleProtectedPropertyFromTrait' => [
                'code' => '<?php
                    trait T {
                        /** @var string */
                        protected $fooFoo = "";
                    }

                    class B {
                        use T;

                        public function doFoo(): void {
                            echo $this->fooFoo;
                            $this->fooFoo = "hello";
                        }
                    }',
            ],
            'accessiblePublicPropertyFromTrait' => [
                'code' => '<?php
                    trait T {
                        /** @var string */
                        public $fooFoo = "";
                    }

                    class B {
                        use T;

                        public function doFoo(): void {
                            echo $this->fooFoo;
                            $this->fooFoo = "hello";
                        }
                    }',
            ],
            'accessibleProtectedMethodFromInheritedTrait' => [
                'code' => '<?php
                    trait T {
                        protected function fooFoo(): void {
                        }
                    }

                    class B {
                        use T;
                    }

                    class C extends B {
                        public function doFoo(): void {
                            $this->fooFoo();
                        }
                    }',
            ],
            'accessiblePublicMethodFromInheritedTrait' => [
                'code' => '<?php
                    trait T {
                        public function fooFoo(): void {
                        }
                    }

                    class B {
                        use T;
                    }

                    class C extends B {
                        public function doFoo(): void {
                            $this->fooFoo();
                        }
                    }',
            ],
            'staticClassMethodFromWithinTrait' => [
                'code' => '<?php
                    trait T {
                        public function fooFoo(): void {
                            self::barBar();
                        }
                    }

                    class B {
                        use T;

                        public static function barBar(): void {

                        }
                    }',
            ],
            'redefinedTraitMethodWithoutAlias' => [
                'code' => '<?php
                    trait T {
                        public function fooFoo(): void {
                        }
                    }

                    class B {
                        use T;

                        public function fooFoo(string $a): void {
                        }
                    }

                    (new B)->fooFoo("hello");',
            ],
            'redefinedTraitMethodWithAlias' => [
                'code' => '<?php
                    trait T {
                        public function fooFoo(): void {
                        }
                    }

                    class B {
                        use T {
                            fooFoo as barBar;
                        }

                        public function fooFoo(): void {
                            $this->barBar();
                        }
                    }',
            ],
            'traitMethodKeptUnderAnAliasBesideARedeclaredMethodIsAnalysedWithItsOwnSignature' => [
                'code' => '<?php
                    trait Reads {
                        protected function read(string $v): string {
                            return $v;
                        }
                    }

                    final class C {
                        use Reads {
                            read as baseRead;
                        }

                        public function read(int $v): int {
                            return strlen($this->baseRead((string) $v)) + $v;
                        }
                    }

                    echo (new C())->read(1);',
            ],
            'traitMethodKeptUnderAnAliasBesideARedeclaredMethodDoesNotImplementItsInterfaceMethod' => [
                'code' => '<?php
                    interface I {
                        /** @return array[] */
                        public function sorted(?array $d = null);
                    }

                    trait T {
                        /** @return array */
                        abstract public function defs();

                        /** {@inheritdoc} */
                        public function sorted(?array $d = null) {
                            return $d ?? $this->defs();
                        }
                    }

                    final class Aliased implements I {
                        use T {
                            sorted as traitSorted;
                        }

                        public function defs() {
                            return [];
                        }

                        public function sorted(?array $d = null) {
                            return $this->traitSorted($d);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType', 'MixedReturnStatement'],
            ],
            'traitConstructorKeptUnderAnAliasBesideTheConstructorOfTheClass' => [
                'code' => '<?php
                    trait Init {
                        public string $name = "";

                        public function __construct(string $name) {
                            $this->name = $name;
                        }
                    }

                    final class E {
                        use Init {
                            __construct as init;
                        }

                        public int $n;

                        public function __construct(int $n) {
                            $this->n = $n;
                            $this->init("x");
                        }
                    }

                    echo (new E(1))->name;',
            ],
            'traitSelf' => [
                'code' => '<?php
                    trait T {
                        public function g(): self
                        {
                            return $this;
                        }
                    }

                    class A {
                        use T;
                    }

                    $a = (new A)->g();',
                'assertions' => [
                    '$a' => 'A',
                ],
            ],
            'parentTraitSelf' => [
                'code' => '<?php
                    trait T {
                        public function g(): self
                        {
                            return $this;
                        }
                    }

                    class A {
                        use T;
                    }

                    class B extends A {
                    }

                    class C {
                        use T;
                    }

                    $a = (new B)->g();',
                'assertions' => [
                    '$a' => 'A',
                ],
            ],
            'directStaticCall' => [
                'code' => '<?php
                    trait T {
                        /** @return void */
                        public static function foo() {}
                    }
                    class A {
                        use T;

                        /** @return void */
                        public function bar() {
                            T::foo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'abstractTraitMethod' => [
                'code' => '<?php
                    trait T {
                        /** @return void */
                        abstract public function foo();
                    }

                    abstract class A {
                        use T;

                        /** @return void */
                        public function bar() {
                            $this->foo();
                        }
                    }',
            ],
            'privateImplementationOfAnAbstractProtectedTraitMethod' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected static function schedule(int $id): void;
                        abstract protected function close(): void;

                        public function run(): void {
                            self::schedule(1);
                            $this->close();
                        }
                    }

                    final class Response {
                        use Loop;

                        private static function schedule(int $id): void {
                            echo $id;
                        }

                        private function close(): void {
                            echo "closed";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateImplementationOfAnAbstractProtectedTraitMethodBeforePhp8' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;

                        public function run(): void {
                            $this->close();
                        }
                    }

                    final class Response {
                        use Loop;

                        private function close(): void {}
                    }',
            ],
            'protectedImplementationOfAnAbstractPublicTraitMethod' => [
                'code' => '<?php
                    trait T {
                        abstract public function foo(): void;
                    }

                    class A {
                        use T;

                        protected function foo(): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateImplementationOfAnAbstractMethodOfANestedTrait' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;

                        public function run(): void {
                            $this->close();
                        }
                    }

                    trait Nested {
                        use Loop;
                    }

                    final class Response {
                        use Nested;

                        private function close(): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateImplementationOfAnAbstractTraitMethodInATraitUsingIt' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;

                        public function run(): void {
                            $this->close();
                        }
                    }

                    trait Closer {
                        use Loop;

                        private function close(): void {}
                    }

                    final class Response {
                        use Closer;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateImplementationOfAnAbstractTraitMethodInAnotherTrait' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;

                        public function run(): void {
                            $this->close();
                        }
                    }

                    trait Closer {
                        private function close(): void {}
                    }

                    final class Response {
                        use Closer, Loop;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'implementationOfAnAbstractTraitMethodImportedAsPrivate' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;

                        public function run(): void {
                            $this->close();
                        }
                    }

                    trait Closer {
                        public function close(): void {}
                    }

                    final class Response {
                        use Loop, Closer {
                            Closer::close as private;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'inheritedProtectedImplementationOfAnAbstractPublicTraitMethod' => [
                'code' => '<?php
                    trait T {
                        abstract public function foo(): void;
                    }

                    class A {
                        protected function foo(): void {}
                    }

                    class B extends A {
                        use T;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateMethodInAChildOfAClassWithAPrivateImplementationOfAnAbstractTraitMethod' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;

                        public function run(): void {
                            $this->close();
                        }
                    }

                    class A {
                        use Loop;

                        private function close(): void {}
                    }

                    class B extends A {
                        private function close(): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateImplementationOfAnAbstractTraitMethodInATraitListedBeforeInANestedTraitBeforePhp85' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;
                    }

                    trait Closer {
                        private function close(): void {}
                    }

                    trait Nested {
                        use Closer, Loop;
                    }

                    final class Response {
                        use Nested;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'privateImplementationOfAnAbstractTraitMethodExcludedWithInsteadofBeforePhp85' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;
                    }

                    trait Closer {
                        private function close(): void {}
                    }

                    final class Response {
                        use Loop, Closer {
                            Closer::close insteadof Loop;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'instanceOfTraitUser' => [
                'code' => '<?php
                    trait T {
                      public function f(): void {
                        if ($this instanceof A) { }
                      }
                    }

                    class A {
                      use T;
                    }

                    class B {
                      use T;
                    }',
            ],
            'getClassTraitUser' => [
                'code' => '<?php
                    trait T {
                        public function f(): void {
                            if (get_class($this) === B::class) {
                                $this->foo();
                            }
                        }
                    }

                    class A {
                        use T;
                    }

                    class B {
                        use T;

                        public function foo() : void {}
                    }',
            ],
            'staticClassTraitUser' => [
                'code' => '<?php
                    trait T {
                        public function f(): void {
                            if (static::class === B::class) {
                                $this->foo();
                            }
                        }
                    }

                    class A {
                        use T;
                    }

                    class B {
                        use T;

                        public function foo() : void {}
                    }',
            ],
            'isAClassTraitUserStringClass' => [
                'code' => '<?php
                    trait T {
                        public function f(): void {
                            if (is_a(static::class, B::class, true)) { }
                        }
                    }

                    class A {
                        use T;
                    }

                    class B {
                        use T;

                        public function foo() : void {}
                    }',
            ],
            'isAClassTraitUserClassConstant' => [
                'code' => '<?php
                    trait T {
                        public function f(): void {
                            if (is_a(static::class, B::class, true)) { }
                        }
                    }

                    class A {
                        use T;
                    }

                    class B {
                        use T;

                        public function foo() : void {}
                    }',
            ],
            'useTraitInClassWithAbstractMethod' => [
                'code' => '<?php
                    trait T {
                      abstract public function foo(): void;
                    }

                    class A {
                      public function foo(): void {}
                    }',
            ],
            'useTraitInSubclassWithAbstractMethod' => [
                'code' => '<?php
                    trait T {
                      abstract public function foo(): void;
                    }

                    abstract class A {
                      public function foo(): void {}
                    }

                    class B extends A {
                      use T;
                    }',
            ],
            'useTraitInSubclassWithAbstractMethodInParent' => [
                'code' => '<?php
                    trait T {
                      public function foo(): void {}
                    }

                    abstract class A {
                      abstract public function foo(): void {}
                    }

                    class B extends A {
                      use T;
                    }',
            ],
            'differentMethodReturnTypes' => [
                'code' => '<?php
                    trait T {
                        public static function getSelf(): self {
                            return new self();
                        }

                        public static function callGetSelf(): self {
                            return self::getSelf();
                        }
                    }

                    class A {
                        use T;
                    }

                    class B {
                        use T;
                    }',
            ],
            'parentRefInTraitShouldNotFail' => [
                'code' => '<?php
                    trait T {
                      public function foo(): void {
                        parent::foo();
                      }
                    }
                    class A {
                      public function foo(): void {}
                    }
                    class B extends A {
                      use T;
                    }',
            ],
            'namespacedTraitLookup' => [
                'code' => '<?php
                    namespace Classes {
                      use Traits\T;

                      class A {}

                      class B {
                        use T;
                      }
                    }

                    namespace Traits {
                      use Classes\A;

                      trait T {
                        public function getA() : A {
                          return new A;
                        }
                      }
                    }

                    namespace {
                        $a = (new Classes\B)->getA();
                    }',
            ],
            'useAndMap' => [
                'code' => '<?php
                    class C
                    {
                        use T2;

                        use T1 {
                            traitFunc as aliasedTraitFunc;
                        }

                        public static function func(): void
                        {
                            static::aliasedTraitFunc();
                        }
                    }
                    trait T1
                    {
                        public static function traitFunc(): void {}
                    }
                    trait T2 { }',
            ],
            'mapAndUse' => [
                'code' => '<?php
                    class C
                    {
                        use T1 {
                            traitFunc as _func;
                        }
                        use T2;

                        public static function func(): void
                        {
                            static::_func();
                        }
                    }
                    trait T1
                    {
                        public static function traitFunc(): void {}
                    }
                    trait T2 { }',
            ],
            'moreArgsInDefined' => [
                'code' => '<?php
                    trait T {
                        abstract public function foo() : void;

                        public function callFoo() : void {
                            $this->foo();
                        }
                    }

                    class A {
                        use T;

                        public function foo(string $s = null) : void {

                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'aliasedMethodInternalCallNoReplacement' => [
                'code' => '<?php
                    trait T {
                        public function foo() : int {
                            return $this->bar();
                        }

                        public function bar() : int {
                            return 3;
                        }
                    }

                    class A {
                        use T {
                            bar as bat;
                        }

                        public function baz() : int {
                            return $this->bar();
                        }
                    }',
            ],
            'aliasedMethodInternalCallWithLocalDefinition' => [
                'code' => '<?php
                    trait T {
                        public function bar() : int {
                            return 3;
                        }
                    }

                    class A {
                        use T {
                            bar as bat;
                        }

                        public function bar() : string {
                            return "hello";
                        }

                        public function baz() : string {
                            return $this->bar();
                        }
                    }',
            ],
            'allMethodsReplaced' => [
                'code' => '<?php
                    trait T {
                        protected function foo() : void {}

                        public function bat() : void {
                            $this->foo();
                        }
                    }

                    class C {
                        use T;

                        protected function foo(string $s) : void {}

                        public function bat() : void {
                            $this->foo("bat");
                        }
                    }',
            ],
            'aliasedPrivateMethodInternalCallWithLocalDefinition' => [
                'code' => '<?php
                    trait T1 {
                        use T2;

                        private function foo() : int {
                            return $this->bar();
                        }
                    }

                    trait T2 {
                        private function bar() : int {
                            return 3;
                        }
                    }

                    class A {
                        use T1;

                        private function baz() : int {
                            return $this->bar();
                        }
                    }',
            ],
            'traitClassConst' => [
                'code' => '<?php
                    trait A {
                        public function foo(): string {
                            return B::class;
                        }
                    }

                    trait B {}

                    class C {
                        use A;
                    }',
            ],
            'noRedundantConditionForTraitStatic' => [
                'code' => '<?php
                    trait Foo {
                        public function bar() : array {
                            $type = static::class;
                            $r = new \ReflectionClass($type);
                            $values = $r->getConstants();
                            $callback =
                                /** @param mixed $v */
                                function ($v) : bool {
                                    return \is_int($v) || \is_string($v);
                                };

                            if (is_a($type, \Bat::class, true)) {
                                $callback =
                                    /** @param mixed $v */
                                    function ($v) : bool {
                                        return \is_int($v) && 0 === ($v & $v - 1) && $v > 0;
                                    };
                            }

                            return array_filter($values, $callback);
                        }
                    }

                    class Bar {
                        use Foo;
                    }

                    class Bat {
                        use Foo;
                    }',
            ],
            'nonMemoizedAssertions' => [
                'code' => '<?php
                    trait T {
                        public function compare(O $other) : void {
                            if ($other instanceof self) {
                                if ($other->value === $this->value) {}
                            }
                        }
                    }

                    class O {}

                    class A extends O {
                        use T;

                        /** @var string */
                        private $value;

                        public function __construct(string $string) {
                           $this->value = $string;
                        }
                    }

                    class B extends O {
                        use T;

                        /** @var bool */
                        private $value;

                        public function __construct(bool $bool) {
                           $this->value = $bool;
                        }
                    }',
            ],
            'manyTraitAliases' => [
                'code' => '<?php
                    trait Foo {
                        public static function staticMethod():void {}
                        public function nonstatic():void {}
                    }

                    Class Bar {
                        use Foo {
                            Foo::staticMethod as foo;
                            Foo::staticMethod as foobar;
                            Foo::staticMethod as fine;
                            Foo::nonstatic as bad;
                            Foo::nonstatic as good;
                        }
                    }

                    $b = new Bar();

                    Bar::fine();
                    $b::fine();
                    $b->fine();

                    $b->good();

                    Bar::foo();
                    Bar::foobar();

                    $b::foo();
                    $b::foobar();

                    $b->foo();
                    $b->foobar();

                    $b->bad();',
            ],
            'inheritedProtectedTraitMethodAccess' => [
                'code' => '<?php
                    trait T {
                        private function bar() : void {}
                    }

                    class A {
                        use T {
                            bar as protected;
                        }
                    }

                    class AChild extends A {
                        public function foo() : void {
                            $this->bar();
                        }
                    }',
            ],
            'inheritedPublicTraitMethodAccess' => [
                'code' => '<?php
                    trait T {
                        private function bar() : void {}
                    }

                    class A {
                        use T {
                            bar as public;
                        }
                    }

                    (new A)->bar();',
            ],
            'allowImplementMethodMadePublicInClass' => [
                'code' => '<?php
                    interface I {
                        public function boo() : void;
                    }

                    trait T {
                        private function boo() : void {}
                    }

                    class A implements I {
                        use T { boo as public; }
                    }',
            ],
            'allowImplementMethodMadePublicInParent' => [
                'code' => '<?php
                    interface I {
                        public function boo() : void;
                    }

                    trait T {
                        private function boo() : void {}
                    }

                    class B {
                        use T { boo as public; }
                    }

                    class BChild extends B implements I {}',
            ],
            'overrideTraitMethodNarrowedInParent' => [
                'code' => '<?php
                    trait T {
                        public function foo(): void {}
                    }

                    class A {
                        use T {
                            foo as protected;
                        }
                    }

                    class B extends A {
                        protected function foo(): void {}
                    }',
            ],
            'overrideTraitMethodNarrowedInGrandparent' => [
                'code' => '<?php
                    trait T {
                        public function foo(): void {}
                    }

                    class A {
                        use T {
                            foo as protected;
                        }
                    }

                    class B extends A {}

                    class C extends B {
                        protected function foo(): void {}
                    }',
            ],
            'overrideAliasedTraitMethodNarrowedInParent' => [
                'code' => '<?php
                    trait T {
                        public function foo(): void {}
                    }

                    class A {
                        use T {
                            foo as protected bar;
                        }
                    }

                    class B extends A {
                        protected function bar(): void {}
                    }',
            ],
            'overridePrivateTraitMethodFromGrandparent' => [
                'code' => '<?php
                    trait T {
                        public function foo(): void {}
                    }

                    class A {
                        use T {
                            foo as private;
                        }
                    }

                    class B extends A {}

                    class C extends B {
                        private function foo(): void {}
                    }',
            ],
            'overrideNestedTraitMethodNarrowedInTrait' => [
                'code' => '<?php
                    trait T1 {
                        public function foo(): void {}
                    }

                    trait T2 {
                        use T1 {
                            foo as protected;
                        }
                    }

                    class A {
                        use T2;
                    }

                    class B extends A {
                        protected function foo(): void {}
                    }',
            ],
            'allowTraitParentDefinition' => [
                'code' => '<?php
                    class A {}

                    class C extends A
                    {
                        use T;
                    }

                    trait T
                    {
                        public function bar() : ?C
                        {
                            if ($this instanceof A) {
                                return $this;
                            }

                            return null;
                        }
                    }',
            ],
            'noCrashOnUndefinedIgnoredTrait' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedTrait */
                    class C {
                        use UnknownTrait;
                    }',
            ],
            'reconcileStaticTraitProperties' => [
                'code' => '<?php
                    trait T {
                        /**
                         * @var string|null
                         */
                        private static $b;

                        private static function booA(): string {
                            if (self::$b === null) {
                                return "hello";
                            }
                            return self::$b;
                        }
                    }

                    class C {
                        use T;
                    }',
            ],
            'covariantAbstractReturn' => [
                'code' => '<?php
                    trait T {
                        /** @return iterable */
                        abstract public function bar();
                    }

                    class C {
                        use T;

                        /** @return array */
                        public function bar() { return []; }
                    }',
            ],
            'traitSelfParam' => [
                'code' => '<?php
                    trait T {
                        public function bar(self $object): self {
                            return $this;
                        }
                    }

                    class Foo {
                        use T;
                    }

                    $f1 = new Foo();
                    $f2 = (new Foo())->bar($f1);',
            ],
            'traitSelfDocblockReturn' => [
                'code' => '<?php
                    trait T {
                        /** @return self */
                        public function getSelf() {
                            return $this;
                        }
                    }

                    class C {
                        use T;
                    }',
            ],
            'abstractThisMethod' => [
                'code' => '<?php
                    trait ATrait {
                        /** @return $this */
                        abstract public function bar();
                    }

                    class C {
                        use ATrait;

                        /** @return $this */
                        public function bar() {
                            return $this;
                        }
                    }',
            ],
            'classAliasedTrait' => [
                'code' => '<?php
                    trait FeatureV1 {}

                    class_alias(FeatureV1::class, Feature::class);

                    class Application {
                        use Feature;
                    }',
            ],
            'renameMethodNoCrash' => [
                'code' => '<?php

                    trait HelloTrait {
                        protected function sayHello() : string {
                            return "Hello";
                        }
                    }

                    class Person {
                        use HelloTrait {
                            sayHello as originalSayHello;
                        }

                        protected function sayHello() : string {
                            return $this->originalSayHello();
                        }
                    }

                    class BrokenPerson extends Person {
                        protected function originalSayHello() : string {
                            return "bad";
                        }
                    }',
            ],
            'instanceofStaticInsideTrait' => [
                'code' => '<?php
                    trait T {
                        /**
                         * @param mixed $instance
                         * @return ?static
                         */
                        public static function filterInstance($instance) {
                            return $instance instanceof static ? $instance : null;
                        }
                    }

                    class A {
                        use T;
                    }',
            ],
            'propertyNotDefinedInTrait' => [
                'code' => '<?php
                    class A1 {
                        use A2;

                        public static string $titlefield = "blah";
                    }

                    trait A2 {
                        public static function test() : string {
                            /**
                             * @var string
                             */
                            $sortfield = (isset(static::$sortfield)) ?
                                        static::$sortfield
                                        : static::$titlefield;
                            return $sortfield;
                        }
                    }',
            ],
            'staticNotBoundInFinal' => [
                'code' => '<?php
                    trait Foo {
                        /**
                         * @return static
                         */
                        final public function foo(): self
                        {
                            return $this;
                        }
                    }

                    class A {
                        use Foo;
                    }',
            ],
            'staticReturnWithFinal' => [
                'code' => '<?php
                    trait T {
                        /** @return static */
                        public function instance() {
                            return new static();
                        }
                    }

                    final class A {
                        use T;
                    }',
            ],
            'suppressIssueOnTrait' => [
                'code' => '<?php
                    /** @psalm-suppress InvalidAttribute */
                    #[Attribute]
                    trait Foo {}',
            ],
            'noCrashOnConditionalTrait' => [
                'code' => '<?php
                    namespace NS;
                    if (rand(0, 1)) {
                        trait T {}
                    }
                ',
            ],
            'constant in trait' => [
                'code' => <<<'PHP'
                    <?php
                    trait TraitA {
                        public const PUBLIC_CONST = 'PUBLIC_CONST';
                        protected const PROTECTED_CONST = 'PROTECTED_CONST';
                        private const PRIVATE_CONST = 'PRIVATE_CONST';
                    }
                    class ClassB {
                        use TraitA;
                        public static function getPublicConst(): string { return self::PUBLIC_CONST; }
                        public static function getProtectedConst(): string { return self::PROTECTED_CONST; }
                        public static function getPrivateConst(): string { return self::PRIVATE_CONST; }
                    }
                    class ClassC extends ClassB {
                        public static function getPublicConst(): string { return self::PUBLIC_CONST; }
                        public static function getProtectedConst(): string { return self::PROTECTED_CONST; }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'thisInGenericReturnTypeParam' => [
                'code' => '<?php
                    /**
                     * @template TModel of object
                     * @template TDeclaringModel of object
                     */
                    class GenericContainer {
                        /** @var TModel */
                        public object $model;
                        /** @var TDeclaringModel */
                        public object $declaringModel;
                    }

                    trait MyTrait {
                        /**
                         * @template T of object
                         * @param class-string<T> $related
                         * @return GenericContainer<T, $this>
                         */
                        public function withThis(string $related): GenericContainer {
                            /** @var GenericContainer<T, $this> */
                            return new GenericContainer();
                        }
                    }

                    final class Concrete {
                        use MyTrait;
                    }

                    $a = (new Concrete())->withThis(stdClass::class);',
                'assertions' => ['$a' => 'GenericContainer<stdClass, Concrete>'],
                'ignored_issues' => ['MissingConstructor', 'InvalidReturnType', 'InvalidReturnStatement'],
            ],
            'thisInGenericReturnTypeParamNonFinal' => [
                'code' => '<?php
                    /**
                     * @template TModel of object
                     * @template TDeclaringModel of object
                     */
                    class GenericContainer {
                        /** @var TModel */
                        public object $model;
                        /** @var TDeclaringModel */
                        public object $declaringModel;
                    }

                    trait MyTrait {
                        /**
                         * @template T of object
                         * @param class-string<T> $related
                         * @return GenericContainer<T, $this>
                         */
                        public function withThis(string $related): GenericContainer {
                            /** @var GenericContainer<T, $this> */
                            return new GenericContainer();
                        }
                    }

                    class NonFinal {
                        use MyTrait;
                    }

                    $a = (new NonFinal())->withThis(stdClass::class);',
                'assertions' => ['$a' => 'GenericContainer<stdClass, NonFinal>'],
                'ignored_issues' => ['MissingConstructor', 'InvalidReturnType', 'InvalidReturnStatement'],
            ],
            'traitMethodWithCollectionReturnThisSecondParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template V
                     */
                    class Collection {
                        /** @var list<V> */
                        public array $items = [];
                    }

                    trait HasItems {
                        /**
                         * @return Collection<int, $this>
                         */
                        public function toCollection(): Collection {
                            /** @var Collection<int, $this> */
                            return new Collection();
                        }
                    }

                    class User {
                        use HasItems;
                    }

                    $a = (new User())->toCollection();',
                'assertions' => ['$a' => 'Collection<int, User>'],
                'ignored_issues' => ['InvalidReturnType', 'InvalidReturnStatement'],
            ],
            'classMethodWithCollectionReturnThisSecondParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template V
                     */
                    class Collection {
                        /** @var list<V> */
                        public array $items = [];
                    }

                    class User {
                        /**
                         * @return Collection<int, $this>
                         */
                        public function toCollection(): Collection {
                            /** @var Collection<int, $this> */
                            return new Collection();
                        }
                    }

                    $a = (new User())->toCollection();',
                'assertions' => ['$a' => 'Collection<int, User>'],
                'ignored_issues' => ['InvalidReturnType', 'InvalidReturnStatement'],
            ],
            'thisInVarAnnotationInsideMethod' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template V
                     */
                    class Collection {
                        /** @var list<V> */
                        public array $items = [];
                    }

                    class User {
                        /**
                         * @return Collection<int, $this>
                         */
                        public function getCollection(): Collection {
                            /** @var Collection<int, $this> */
                            $c = new Collection();
                            return $c;
                        }
                    }

                    $a = (new User())->getCollection();',
                'assertions' => ['$a' => 'Collection<int, User>'],
                'ignored_issues' => ['InvalidReturnType', 'InvalidReturnStatement'],
            ],
            'normalParamAnnotationNotAffected' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @param string $bar
                         * @return string
                         */
                        public function test(string $bar): string {
                            return $bar;
                        }
                    }

                    $a = (new Foo())->test("hello");',
                'assertions' => ['$a' => 'string'],
            ],
            'variadicCallableParam' => [
                'code' => '<?php
                    /**
                     * @param Closure(string ...):void $fn
                     */
                    function test(Closure $fn): void {
                        $fn("a", "b");
                    }

                    test(function(string ...$args): void {});',
            ],
            'anonymousClassUsingTheTraitThatCreatesIt' => [
                'code' => '<?php
                    class Operator {}

                    interface SupportsOperator {
                        public function operator(): Operator;
                    }

                    trait NestsOperatorTrait {
                        public function operator(): Operator&SupportsOperator {
                            return new class extends Operator implements SupportsOperator {
                                use NestsOperatorTrait;
                            };
                        }
                    }

                    final class NestingBuilder implements SupportsOperator {
                        use NestsOperatorTrait;
                    }

                    echo get_class((new NestingBuilder())->operator());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitClassTemplateAndMethodTemplateAreKeptInAClosureOfTheTraitMethod' => [
                'code' => '<?php
                    interface Base {}

                    /** @template T of Base */
                    trait Tr {
                        /** @param class-string<T> $c */
                        public function useIt(string $c): string {
                            $f = function () use ($c): string {
                                return $c;
                            };

                            return $f();
                        }

                        /**
                         * @template U
                         * @param U $u
                         * @return U
                         */
                        public function other($u) {
                            $g = function (mixed $x): mixed {
                                return $x;
                            };

                            return $g($u);
                        }
                    }

                    final class Impl implements Base {
                        /** @use Tr<Impl> */
                        use Tr;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'traitMethodTemplatePassedThroughAClosureParam' => [
                'code' => '<?php
                    class Service
                    {
                        /**
                         * @template T
                         * @param class-string<T> $type
                         * @param Closure(T): void $callback
                         */
                        public function run(string $type, Closure $callback): void
                        {
                            echo $type;
                            echo $callback::class;
                        }
                    }

                    trait SomeTrait
                    {
                        /**
                         * @template T
                         * @param class-string<T> $type
                         * @param Closure(T): void $callback
                         */
                        protected function bar(string $type, Closure $callback): void
                        {
                            (new Service())->run($type, $callback);
                        }
                    }

                    class Bar
                    {
                        use SomeTrait;
                    }',
            ],
            'traitReadsAClassConstantWithTheLiteralTheUsingClassesGiveIt' => [
                'code' => '<?php
                    /** @param positive-int $i */
                    function takesPositive(int $i): void {}

                    trait TestTrait {
                        public function run(): void {
                            takesPositive(self::VALUE);
                            takesPositive(static::VALUE);
                        }
                    }

                    final class ClassOne {
                        use TestTrait;

                        public const VALUE = 1;
                    }

                    final class ClassTwo {
                        use TestTrait;

                        public const VALUE = 2;
                    }

                    (new ClassOne())->run();
                    (new ClassTwo())->run();',
            ],
            'traitReadsAClassConstantOnThisWithTheLiteralsTheUsingClassesGiveIt' => [
                'code' => '<?php
                    trait TestTrait {
                        public function testFunction(): void {
                            if ($this::VALUE) {
                                echo "True";
                            } else {
                                echo "False";
                            }
                        }
                    }

                    final class ClassOne {
                        use TestTrait;

                        public const VALUE = true;
                    }

                    final class ClassTwo {
                        use TestTrait;

                        public const VALUE = false;
                    }

                    (new ClassOne())->testFunction();
                    (new ClassTwo())->testFunction();',
            ],
            'traitReadsAClassConstantOnThisNarrowedToASubclass' => [
                'code' => '<?php
                    trait T {
                        public function f(): void {
                            if ($this instanceof B) {
                                if ($this::C === "b") {
                                    echo "b";
                                }
                            }
                        }
                    }

                    class A {
                        use T;

                        /** @var string */
                        const C = "a";
                    }

                    final class B extends A {
                        const C = "b";
                    }',
            ],
            'traitReadsAClassConstantEachUsingClassDefinesDifferently' => [
                'code' => '<?php
                    trait TestTrait {
                        public function testFunction(): void {
                            if (self::VALUE) {
                                echo "True";
                            } else {
                                echo "False";
                            }

                            if (static::VALUE) {
                                echo "True";
                            } else {
                                echo "False";
                            }
                        }
                    }

                    final class ClassOne {
                        use TestTrait;

                        public const VALUE = true;
                    }

                    final class ClassTwo {
                        use TestTrait;

                        public const VALUE = false;
                    }

                    (new ClassOne())->testFunction();
                    (new ClassTwo())->testFunction();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'privatelyAliasedTraitMethodResolvesThroughMagicCall' => [
                'code' => <<<'PHP'
                    <?php
                    /** @method int product() */
                    class ParentClass {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    trait RealTrait {
                        public function product(): string {
                            return "Screen";
                        }
                    }

                    final class Child extends ParentClass {
                        use RealTrait {
                            product as private;
                        }
                    }

                    $a = (new Child)->product();
                PHP,
                'assertions' => [
                    '$a===' => 'int',
                ],
            ],
            'privateTraitMethodMadeProtectedIsVisibleFromAChildClass' => [
                'code' => <<<'PHP'
                    <?php
                    class GrandParent {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    trait SecretTrait {
                        private function secret(): string {
                            return "x";
                        }
                    }

                    class Middle extends GrandParent {
                        use SecretTrait {
                            secret as protected;
                        }
                    }

                    final class Leaf extends Middle {
                        public function go(): string {
                            return $this->secret();
                        }
                    }

                    $a = (new Leaf)->go();
                PHP,
                'assertions' => [
                    '$a===' => 'string',
                ],
            ],
            'traitConstructorCallingParentConstructorInherited' => [
                'code' => <<<'PHP'
                    <?php
                    class Component {
                        public string $name;

                        public function __construct() {
                            $this->name = 'x';
                        }
                    }

                    trait Promotes {
                        public function __construct(public string $message) {
                            parent::__construct();
                        }
                    }

                    abstract class Base extends Component {
                        use Promotes;
                    }

                    final class Child extends Base {}
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitConstructorInitialisesPropertyInheritedByChild' => [
                'code' => <<<'PHP'
                    <?php
                    trait SetsLabel {
                        protected string $label;

                        public function __construct() {
                            $this->label = "";
                        }
                    }

                    abstract class B2 {
                        use SetsLabel;
                    }

                    final class C2 extends B2 {}
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'immutableTraitMethodOfAMutableClassForgottenAfterAMutation' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-immutable */
                    trait Reads {
                        public function get(): int {
                            return $this->value;
                        }
                    }

                    final class Counter {
                        use Reads;

                        private int $value = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function set(int $value): void {
                            $this->value = $value;
                        }
                    }

                    function f(Counter $c): void {
                        if ($c->get() === 0) {
                            $c->set(1);
                            if ($c->get() === 1) {}
                        }
                    }
                PHP,
            ],
            'immutableTraitMethodOfAMutableParentForgottenAfterAMutation' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-immutable */
                    trait Reads {
                        public function get(): int {
                            return $this->value;
                        }
                    }

                    class Counter {
                        use Reads;

                        private int $value = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function set(int $value): void {
                            $this->value = $value;
                        }
                    }

                    final class ChildCounter extends Counter {}

                    function f(ChildCounter $c): void {
                        if ($c->get() === 0) {
                            $c->set(1);
                            if ($c->get() === 1) {}
                        }
                    }
                PHP,
            ],
            'immutableTraitMethodOfAMutableClassForgottenThroughAnImmutableChild' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-immutable */
                    trait Reads {
                        public function get(): int {
                            return $this->value;
                        }
                    }

                    class Counter {
                        use Reads;

                        private int $value = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function set(int $value): void {
                            $this->value = $value;
                        }
                    }

                    /** @psalm-immutable */
                    final class ChildCounter extends Counter {}

                    function f(ChildCounter $c): void {
                        if ($c->get() === 0) {
                            $c->set(1);
                            if ($c->get() === 1) {}
                        }
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['MutableDependency'],
            ],
            'immutableTraitMethodOfAnImmutableParentForgottenThroughAMutableChild' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-immutable */
                    trait Reads {
                        public function get(): int {
                            return $this->value;
                        }
                    }

                    /** @psalm-immutable */
                    class Counter {
                        use Reads;

                        public function __construct(protected int $value) {}
                    }

                    final class ChildCounter extends Counter {
                        /** @psalm-capabilities read-props|write-this-props */
                        public function set(int $value): void {
                            $this->value = $value;
                        }
                    }

                    function f(ChildCounter $c): void {
                        if ($c->get() === 0) {
                            $c->set(1);
                            if ($c->get() === 1) {}
                        }
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['ImmutableDependency', 'InaccessibleProperty'],
                'php_version' => '8.0',
            ],
            'mutatingTraitMethodOfAnImmutableClassForgottenAfterAMutation' => [
                'code' => <<<'PHP'
                    <?php
                    trait Counts {
                        private int $value = 0;

                        /** @psalm-capabilities read-props */
                        public function get(): int {
                            return $this->value;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function set(int $value): void {
                            $this->value = $value;
                        }
                    }

                    /** @psalm-immutable */
                    final class Counter {
                        use Counts;
                    }

                    function f(Counter $c): void {
                        if ($c->get() === 0) {
                            $c->set(1);
                            if ($c->get() === 1) {}
                        }
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['MutableDependency'],
            ],
            'traitMethodReturningStaticKeepsItWhenTheInterfaceMethodOnlyDocumentsItsParams' => [
                'code' => '<?php
                    interface Console {
                        /** @param positive-int $n */
                        public function times(int $n): self;
                    }

                    trait HasTimes {
                        public function times(int $n): static {
                            return $this;
                        }

                        /** @param positive-int $n */
                        public function twice(int $n): static {
                            return $this->times($n)->times($n);
                        }
                    }

                    class GenericConsole implements Console {
                        use HasTimes;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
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
            'parentClassOfATraitUsedByAClassWithoutParent' => [
                'code' => '<?php
                    trait Describes {
                        public function name(): string {
                            return parent::class;
                        }
                    }

                    final class NoParent {
                        use Describes;
                    }',
                'error_message' => 'ParentNotFound - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36 - Cannot fetch a class'
                    . ' constant on parent as this class does not extend another',
            ],
            'methodOfTheUsingClassOnTheParentAStaticTraitMethodReturns' => [
                'code' => '<?php
                    class P {}

                    trait T {
                        public static function make(): parent {
                            return new parent();
                        }
                    }

                    class Q extends P {
                        use T;

                        public function onQ(): void {}
                    }

                    class R extends Q {}

                    R::make()->onQ();',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:32 - Method P::onQ'
                    . ' does not exist',
            ],
            'parentStaticPropertyOfATraitUsedByAClassWithoutParent' => [
                'code' => '<?php
                    trait Counts {
                        public function count(): int {
                            return parent::$count;
                        }
                    }

                    final class NoParent {
                        use Counts;
                    }',
                'error_message' => 'ParentNotFound',
            ],
            'constantOfTheFirstTraitDeclaringItIsDeprecated' => [
                'code' => '<?php
                    trait HasLimit {
                        public const int LIMIT = 10;
                    }

                    trait HasDeprecatedLimit {
                        #[\\Deprecated]
                        public const int LIMIT = 10;
                    }

                    final class Quota {
                        use HasDeprecatedLimit, HasLimit;
                    }

                    $limit = Quota::LIMIT;',
                'error_message' => 'DeprecatedConstant',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'traitConstantHasNoAlias' => [
                'code' => <<<'PHP'
                    <?php
                    trait TraitA { private const PRIVATE_CONST = 'PRIVATE_CONST'; }
                    class ClassB { use TraitA { PRIVATE_CONST as public PUBLIC_CONST; } }
                    $c = ClassB::PUBLIC_CONST;
                    PHP,
                'error_message' => 'UndefinedConstant',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'selfClassInATraitConstantIsNotTheTrait' => [
                'code' => '<?php
                    trait Listed {
                        public const string NAME = self::class;
                    }

                    final class Page { use Listed; }
                    final class Post { use Listed; }

                    /** @param class-string<Post> $class */
                    function takesPost(string $class): void {
                        echo $class;
                    }

                    takesPost(Page::NAME);',
                'error_message' => 'expects class-string<Post>, but Page::class provided',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'selfClassInATraitConstantIsCheckedAgainstTheTypeOfTheOverriddenConstant' => [
                'code' => '<?php
                    class Base {
                        /** @var int */
                        public const NAME = 1;
                    }

                    trait Listed {
                        public const string NAME = self::class;
                    }

                    final class Page extends Base { use Listed; }',
                'error_message' => 'The type "Page::class" for Page::NAME does not satisfy the type "int" inherited',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'traitMethodAliasIsNotAConstant' => [
                'code' => '<?php
                    trait Greets {
                        public const string hello = "hi";

                        public function hello(): string {
                            return self::hello;
                        }
                    }

                    final class Greeter {
                        use Greets {
                            hello as greet;
                        }
                    }

                    $greet = Greeter::greet;',
                'error_message' => 'UndefinedConstant - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:30 - Constant Greeter::greet is not defined',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'aliasWithATraitThatDoesNotExist' => [
                'code' => '<?php
                    trait Greets {
                        public function hello(): void {}
                    }

                    final class Greeter {
                        use Greets, Waves {
                            wave as greet;
                        }
                    }',
                'error_message' => 'UndefinedTrait',
            ],
            'aliasOfAMethodNoTraitHas' => [
                'code' => '<?php
                    trait Greets {
                        public function hello(): void {}
                    }

                    final class Greeter {
                        use Greets {
                            hi as greet;
                        }
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - An alias was defined for hi but this method does not exist',
            ],
            'bodyOfATraitMethodKeptUnderAnAliasBesideARedeclaredMethodIsAnalysed' => [
                'code' => '<?php
                    trait Shows {
                        protected function show(string $v): void {
                            $this->undefinedMethod($v);
                        }
                    }

                    final class A {
                        use Shows {
                            show as doShow;
                        }

                        public function show(string $v): void {
                            $this->doShow($v);
                        }
                    }

                    (new A())->show("a");',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36 - Method A::undefinedMethod does not exist',
            ],
            'bodyOfATraitMethodExcludedWithInsteadofAndKeptUnderAnAliasIsAnalysed' => [
                'code' => '<?php
                    trait First {
                        public function f(): int {
                            return 1;
                        }
                    }

                    trait Second {
                        public function f(): int {
                            return $this->undefinedMethod();
                        }
                    }

                    final class B {
                        use First, Second {
                            First::f insteadof Second;
                            Second::f as g;
                        }
                    }

                    echo (new B())->f() + (new B())->g();',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:43 - Method B::undefinedMethod does not exist',
            ],
            'visibilityChangeOfAMethodTheTraitDoesNotHave' => [
                'code' => '<?php
                    trait Greets {
                        public function hello(): void {}
                    }

                    final class Greeter {
                        use Greets {
                            Greets::hi as protected;
                        }
                    }',
                'error_message' => 'The modifiers of the trait method Greets::hi() are changed, but this method does not exist',
            ],
            'precedenceForAMethodTheTraitDoesNotHave' => [
                'code' => '<?php
                    trait Greets {
                        public function hello(): void {}
                    }

                    trait Waves {
                        public function hello(): void {}
                        public function wave(): void {}
                    }

                    final class Greeter {
                        use Greets, Waves {
                            Greets::hello insteadof Waves;
                            Greets::wave insteadof Waves;
                        }
                    }',
                'error_message' => 'A precedence rule was defined for Greets::wave but this method does not exist',
            ],
            'staticReturnOfTraitMethodOverriddenByUnrelatedReturnTypeOfLaterTrait' => [
                'code' => '<?php
                    class Foo {}

                    trait A {
                        public function get(): static {
                            return $this;
                        }
                    }

                    trait B {
                        public function get(): Foo {
                            return new Foo();
                        }
                    }

                    class C {
                        use A;
                    }

                    class D extends C {
                        use B;
                    }',
                'error_message' => "Method B::get with return type 'Foo' is different to return type",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'selfReturnOfTraitMethodRejectsTheParentOfTheClassUsingTheTrait' => [
                'code' => <<<'PHP'
                    <?php
                    trait SomeTrait
                    {
                        public function duplicate(): self
                        {
                            return new self();
                        }
                    }

                    class Concrete
                    {
                        use SomeTrait;
                    }

                    class ConcreteChild extends Concrete
                    {
                        public function duplicate(): self
                        {
                            return new self();
                        }
                    }

                    class GrandChild extends ConcreteChild
                    {
                        public function duplicate(): Concrete
                        {
                            return new Concrete();
                        }
                    }
                    PHP,
                'error_message' => 'Method GrandChild::duplicate with return type',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'constructorCallsMethodOfNestedTraitThatDoesNotInitializeProperty' => [
                'code' => '<?php
                    class MyClass {
                        use Outer;

                        public function __construct(string $text) {
                            $this->setContent($text);
                        }
                    }

                    trait Outer {
                        use Inner;
                    }

                    trait Inner {
                        protected string $content;

                        public function setContent(string $text): void {
                            echo $text;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'constructorOfTheTraitListedBeforeTheExcludedOneDoesNotInitializeProperty' => [
                'code' => '<?php
                    trait A {
                        public function __construct() {}
                    }

                    trait B {
                        public function __construct() {
                            $this->x = 1;
                        }
                    }

                    class C {
                        use A, B {
                            A::__construct insteadof B;
                        }

                        private int $x;

                        public function getX(): int {
                            return $this->x;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'constructorCallsAPublicAliasOfATraitMethodThatSetsAPrivateProperty' => [
                'code' => '<?php
                    trait TraitA {
                        private string $foo;

                        public function init(string $foo): void {
                            $this->foo = $foo;
                        }
                    }

                    class A {
                        use TraitA {
                            TraitA::init as public initTraitA;
                        }

                        public function __construct(string $foo) {
                            $this->initTraitA($foo);
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'constructorCallsMethodOfNestedTraitThatTheOuterTraitOverrides' => [
                'code' => '<?php
                    class MyClass {
                        use Outer;

                        public function __construct(string $text) {
                            $this->setContent($text);
                        }
                    }

                    trait Outer {
                        use Inner;

                        public function setContent(string $text): void {
                            echo $text;
                        }
                    }

                    trait Inner {
                        protected string $content;

                        public function setContent(string $text): void {
                            $this->content = $text;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'constructorCallsMethodOfATraitThatTheClassOverrides' => [
                'code' => '<?php
                    trait Inner {
                        protected string $content;

                        public function setContent(string $text): void {
                            $this->content = $text;
                        }
                    }

                    class MyClass {
                        use Inner;

                        public function __construct(string $text) {
                            $this->setContent($text);
                        }

                        public function setContent(string $text): void {
                            echo $text;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'visibilityNarrowedInANestedTraitReachesTheClass' => [
                'code' => '<?php
                    trait Inner {
                        public function hidden(): void {}
                    }

                    trait Outer {
                        use Inner {
                            hidden as private;
                        }
                    }

                    class Plain {
                        use Outer;
                    }

                    (new Plain)->hidden();',
                'error_message' => 'InaccessibleMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:34 - Cannot access private method Plain::hidden',
            ],
            'classChangesTheVisibilityOfANestedTraitMethodAgain' => [
                'code' => '<?php
                    trait Inner {
                        protected function f(): void {}
                    }

                    trait Outer {
                        use Inner {
                            f as public;
                        }
                    }

                    class Narrowing {
                        use Outer {
                            f as protected;
                        }
                    }

                    (new Narrowing)->f();',
                'error_message' => 'InaccessibleMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:38 - Cannot access protected method Narrowing::f',
            ],
            'overrideTraitMethodWidenedInParent' => [
                'code' => '<?php
                    trait T {
                        protected function foo(): void {}
                    }

                    class A {
                        use T {
                            foo as public;
                        }
                    }

                    class B extends A {
                        protected function foo(): void {}
                    }',
                'error_message' => 'OverriddenMethodAccess',
            ],
            'overrideTraitMethodWidenedInGrandparent' => [
                'code' => '<?php
                    trait T {
                        protected function foo(): void {}
                    }

                    class A {
                        use T {
                            foo as public;
                        }
                    }

                    class B extends A {}

                    class C extends B {
                        protected function foo(): void {}
                    }',
                'error_message' => 'OverriddenMethodAccess',
            ],
            'overrideAliasedTraitMethodWidenedInParent' => [
                'code' => '<?php
                    trait T {
                        protected function foo(): void {}
                    }

                    class A {
                        use T {
                            foo as public bar;
                        }
                    }

                    class B extends A {
                        protected function bar(): void {}
                    }',
                'error_message' => 'OverriddenMethodAccess',
            ],
            'overrideNestedTraitMethodWidenedInTrait' => [
                'code' => '<?php
                    trait T1 {
                        protected function foo(): void {}
                    }

                    trait T2 {
                        use T1 {
                            foo as public;
                        }
                    }

                    class A {
                        use T2;
                    }

                    class B extends A {
                        protected function foo(): void {}
                    }',
                'error_message' => 'OverriddenMethodAccess',
            ],
            'reuseTraitMethodWithNarrowerVisibilityThanParent' => [
                'code' => '<?php
                    trait T {
                        protected function foo(): void {}
                    }

                    class A {
                        use T {
                            foo as public;
                        }
                    }

                    class B extends A {
                        use T {
                            foo as protected;
                        }
                    }',
                'error_message' => 'OverriddenMethodAccess',
            ],
            'constructorCallsAnAliasOfATraitMethodThatTheClassOverrides' => [
                'code' => '<?php
                    trait Setup {
                        private int $value;

                        public function init(): void {
                            echo "trait";
                        }
                    }

                    final class MyClass {
                        use Setup {
                            Setup::init as private initTrait;
                        }

                        public function __construct() {
                            $this->initTrait();
                        }

                        public function init(): void {
                            $this->value = 1;
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'selfOfATraitPropertyIsNotAnyClassInAWriteOnAChild' => [
                'code' => '<?php
                    trait Linked {
                        public ?self $next = null;
                    }
                    class Origin {}
                    class Node extends Origin { use Linked; }
                    class ChildNode extends Node {}
                    function attachTo(ChildNode $child): void {
                        $child->next = new Origin();
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:40'
                    . ' - $child->next expects \'Node|null\',  parent type \'Origin\' provided',
            ],
            'selfClassInTheTypeOfATraitPropertyIsNotAnotherUsingClass' => [
                'code' => '<?php
                    trait HasName {
                        /** @var self::class */
                        public string $name = self::class;
                    }
                    final class Node { use HasName; }
                    final class Leaf { use HasName; }
                    $node = new Node();
                    $node->name = Leaf::class;',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:35'
                    . ' - $node->name with declared type \'Node::class\' cannot be assigned type',
            ],
            'selfOfATraitPropertyIsNotTheChildInAReadInTheChild' => [
                'code' => '<?php
                    trait Linked {
                        public ?self $next = null;
                    }
                    class Node { use Linked; }
                    class ChildNode extends Node {
                        public function next(): ?ChildNode {
                            return $this->next;
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:36',
            ],
            'selfOfAStaticTraitPropertyIsNotTheChildInAReadInTheChild' => [
                'code' => '<?php
                    trait HasInstance {
                        public static ?self $instance = null;
                    }
                    class Node { use HasInstance; }
                    class ChildNode extends Node {
                        public static function instance(): ?ChildNode {
                            return self::$instance;
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:36',
            ],
            'docblockTypeOfATraitPropertyDoesNotFitTheUsingClass' => [
                'code' => '<?php
                    class Other {}
                    trait Linked {
                        /** @var Other|null */
                        public ?self $next = null;
                    }
                    class Node { use Linked; }',
                'error_message' => 'MismatchingDocblockPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:34'
                    . ' - Property Linked::$next has wrong type \'Other|null\', should be \'Node|null',
            ],
            'docblockPropertyTypeNotContainedBySignatureTypeSelf' => [
                'code' => '<?php
                    class Child {}

                    class Wrong {
                        /** @var Child */
                        public ?self $x = null;
                    }',
                'error_message' => 'MismatchingDocblockPropertyType',
            ],
            'inaccessiblePrivateMethodFromInheritedTrait' => [
                'code' => '<?php
                    trait T {
                        private function fooFoo(): void {
                        }
                    }

                    class B {
                        use T;
                    }

                    class C extends B {
                        public function doFoo(): void {
                            $this->fooFoo();
                        }
                    }',
                'error_message' => 'InaccessibleMethod',
            ],
            'undefinedTrait' => [
                'code' => '<?php
                    class B {
                        use A;
                    }',
                'error_message' => 'UndefinedTrait',
            ],
            'isClassNoTrait' => [
                'code' => '<?php
                    class B {}

                    class A {
                        use B;
                    }',
                'error_message' => 'UndefinedTrait',
            ],
            'isInterfaceNoTrait' => [
                'code' => '<?php
                    Interface B {}

                    class A {
                        use B;
                    }',
                'error_message' => 'UndefinedTrait',
            ],
            'missingPropertyType' => [
                'code' => '<?php
                    trait T {
                        public $foo = null;
                    }
                    class A {
                        use T;

                        public function assignToFoo(): void {
                            $this->foo = 5;
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Property T::$foo does not have a ' .
                    'declared type - consider int|null',
            ],
            'missingPropertyTypeWithConstructorInit' => [
                'code' => '<?php
                    trait T {
                        public $foo;
                    }
                    class A {
                        use T;

                        public function __construct() {
                            $this->foo = 5;
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Property T::$foo does not have a ' .
                    'declared type - consider int',
            ],
            'missingPropertyTypeWithConstructorInitAndNull' => [
                'code' => '<?php
                    trait T {
                        public $foo;
                    }
                    class A {
                        use T;

                        public function __construct() {
                            $this->foo = 5;
                        }

                        public function makeNull(): void {
                            $this->foo = null;
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Property T::$foo does not have a ' .
                    'declared type - consider int|null',
            ],
            'missingPropertyTypeWithConstructorInitAndNullDefault' => [
                'code' => '<?php
                    trait T {
                        public $foo = null;
                    }
                    class A {
                        use T;

                        public function __construct() {
                            $this->foo = 5;
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Property T::$foo does not have a ' .
                    'declared type - consider int|null',
            ],
            'codeOfATraitForAnotherClassUsingItIsCheckedForThatClass' => [
                'code' => '<?php
                    trait Lines {
                        public function wrong(): string {
                            if ($this instanceof Invoice) {
                                return $this->addLine("x", "invoice");
                            }

                            return "";
                        }
                    }

                    class Invoice {
                        use Lines;

                        public function addLine(int $quantity, string $kind): string {
                            return $quantity . $kind;
                        }
                    }

                    class Order {
                        use Lines;

                        public function addLine(int $quantity): string {
                            return (string) $quantity;
                        }
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:55 - Argument 1 of Invoice::addLine expects int',
            ],
            'codeOfATraitForAClassNotUsingItIsCheckedForTheClassUsingIt' => [
                'code' => '<?php
                    trait Lines {
                        public function add(): string {
                            if ($this instanceof Unrelated) {
                                return $this->unrelatedOnly(1);
                            }

                            return "";
                        }
                    }

                    class Order {
                        use Lines;
                    }

                    class Unrelated {
                        public function unrelatedOnly(): string {
                            return "";
                        }
                    }',
                'error_message' => 'TooManyArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:47',
            ],
            'instanceofAClassWithAMissingParentInATraitIsReported' => [
                'code' => '<?php
                    trait Lines {
                        public function add(): string {
                            if ($this instanceof Invoice) {
                                return "invoice";
                            }

                            return "";
                        }
                    }

                    class Invoice extends MissingBase {}

                    final class Order {
                        use Lines;
                    }',
                'error_message' => 'UndefinedClass',
            ],
            'redefinedTraitMethodInSubclass' => [
                'code' => '<?php
                    trait T {
                        public function fooFoo(): void {
                        }
                    }

                    class B {
                        use T;
                    }

                    class C extends B {
                        public function fooFoo(string $a): void {
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch',
            ],
            'docblockOfAnAbstractTraitMethodIsChecked' => [
                'code' => '<?php
                    trait T {
                        /** @psalm-taint-sink html $nope */
                        abstract public function run(string $s): string;
                    }

                    final class U {
                        use T;

                        public function run(string $s): string {
                            return $s;
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - '
                    . '@psalm-taint-sink names $nope, which is not a parameter in docblock for T::run',
            ],
            'docblockOfATraitMethodTheUsingClassOverridesIsChecked' => [
                'code' => '<?php
                    trait T {
                        /** @psalm-taint-sink html $nope */
                        public function run(string $s): string {
                            return $s;
                        }
                    }

                    final class U {
                        use T;

                        public function run(string $s): string {
                            return strtoupper($s);
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - '
                    . '@psalm-taint-sink names $nope, which is not a parameter in docblock for T::run',
            ],
            'dontReportImplementerErrorOnAbstractTraitMethodTwice' => [
                'code' => '<?php
                    trait B {
                        abstract public function run();
                    }

                    final class A {
                        use B;

                        #[Override]
                        public function run(string $foo): string {
                            return $foo;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:',
            ],
            'privateOverrideOfAnAbstractTraitMethodOfTheParent' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;

                        public function run(): void {
                            $this->close();
                        }
                    }

                    abstract class A {
                        use Loop;
                    }

                    class B extends A {
                        private function close(): void {}
                    }',
                'error_message' => 'Method B::close has different access level than Loop::close',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'privateOverrideOfAnAbstractTraitMethodOfTheParentUsingTheTraitAgain' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;

                        public function run(): void {
                            $this->close();
                        }
                    }

                    abstract class A {
                        use Loop;
                    }

                    class B extends A {
                        use Loop;

                        private function close(): void {}
                    }',
                'error_message' => 'Method B::close has different access level than Loop::close',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'privateOverrideOfAnAbstractTraitMethodOfTheGrandparent' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;

                        public function run(): void {
                            $this->close();
                        }
                    }

                    abstract class A {
                        use Loop;
                    }

                    abstract class B extends A {}

                    class C extends B {
                        private function close(): void {}
                    }',
                'error_message' => 'Method C::close has different access level than Loop::close',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'privateOverrideOfATraitMethodOfTheParent' => [
                'code' => '<?php
                    trait T {
                        protected function foo(): void {}
                    }

                    class A {
                        use T;
                    }

                    class B extends A {
                        private function foo(): void {}
                    }',
                'error_message' => 'Method B::foo has different access level than T::foo',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'privateOverrideOfTheParentImplementationOfAnAbstractTraitMethod' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;

                        public function run(): void {
                            $this->close();
                        }
                    }

                    class A {
                        use Loop;

                        protected function close(): void {}
                    }

                    class B extends A {
                        private function close(): void {}
                    }',
                'error_message' => 'Method B::close has different access level than A::close',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'privateImplementationOfAnAbstractTraitMethodInATraitListedAfterBeforePhp85' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;
                    }

                    trait Closer {
                        private function close(): void {}
                    }

                    final class Response {
                        use Loop, Closer;
                    }',
                'error_message' => 'Method Response::close has different access level than Loop::close',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'implementationOfAnAbstractTraitMethodImportedAsPrivateBeforePhp85' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;
                    }

                    trait Closer {
                        public function close(): void {}
                    }

                    final class Response {
                        use Loop, Closer {
                            Closer::close as private;
                        }
                    }',
                'error_message' => 'Method Closer::close has different access level than Loop::close',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'privateOverrideOfAnAliasedTraitMethodOfTheParentOverridingTheOriginal' => [
                'code' => '<?php
                    trait T {
                        protected function foo(): void {}
                    }

                    class A {
                        use T {
                            foo as bar;
                        }

                        protected function foo(): void {}
                    }

                    class B extends A {
                        private function bar(): void {}
                    }',
                'error_message' => 'Method B::bar has different access level than T::foo',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'privateOverrideOfAnAliasedTraitMethodOfTheParentExcludingTheOriginal' => [
                'code' => '<?php
                    trait T {
                        protected function foo(): void {}
                    }

                    trait U {
                        protected function foo(): void {}
                    }

                    class A {
                        use T, U {
                            T::foo insteadof U;
                            U::foo as bar;
                        }
                    }

                    class B extends A {
                        private function bar(): void {}
                    }',
                'error_message' => 'Method B::bar has different access level than U::foo',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'privateImplementationOfAnAbstractTraitMethodInATraitListedAfterInANestedTraitBeforePhp85' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;
                    }

                    trait Closer {
                        private function close(): void {}
                    }

                    trait Nested {
                        use Loop, Closer;
                    }

                    final class Response {
                        use Nested;
                    }',
                'error_message' => 'Method Response::close has different access level than Loop::close',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'privateImplementationOfAnAbstractTraitMethodImportedAsAnAliasBeforePhp85' => [
                'code' => '<?php
                    trait Loop {
                        abstract protected function close(): void;
                    }

                    trait Closer {
                        private function shut(): void {}
                    }

                    final class Response {
                        use Loop, Closer {
                            Closer::shut as close;
                        }
                    }',
                'error_message' => 'Method Response::shut has different access level than Loop::close',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'missingTraitPropertyType' => [
                'code' => '<?php
                    trait T {
                        public $foo = 5;
                    }

                    class A {
                        use T;
                    }',
                'error_message' => 'MissingPropertyType',
            ],
            'missingPropertyTypeInANestedTrait' => [
                'code' => '<?php
                    trait Inner {
                        public $foo = 5;
                    }

                    trait Middle {
                        use Inner;
                    }

                    trait Outer {
                        use Middle;
                    }

                    class A {
                        use Outer;
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Property Inner::$foo',
            ],
            'missingPropertyTypeInATraitUsedThroughAClassAlias' => [
                'code' => '<?php
                    trait FeatureV1 {
                        public $foo = 5;
                    }

                    class_alias(FeatureV1::class, Feature::class);

                    class A {
                        use Feature;
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32',
            ],
            'propertyHookOfANestedTrait' => [
                'code' => '<?php
                    trait Inner {
                        public int $foo {
                            get => "five";
                        }
                    }

                    trait Outer {
                        use Inner;
                    }

                    class A {
                        use Outer;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookOfAGenericTraitReturnsAnotherType' => [
                'code' => '<?php
                    /** @template T */
                    trait Box {
                        /** @var T */
                        private mixed $value;

                        /** @var T */
                        public mixed $hooked {
                            get => "five";
                        }

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    final class A {
                        /** @use Box<int> */
                        use Box;
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'nestedTraitWithBadReturnType' => [
                'code' => '<?php
                    trait A {
                        public function foo() : string {
                            return 5;
                        }
                    }

                    trait B {
                        use A;
                    }

                    class C {
                        use B;
                    }',
                'error_message' => 'InvalidReturnType',
            ],
            'replaceTraitMethod' => [
                'code' => '<?php
                    trait T {
                        protected function foo() : void {}

                        public function bat() : void {
                            $this->foo();
                        }
                    }

                    class C {
                        use T;

                        protected function foo(string $s) : void {}
                    }',
                'error_message' => 'TooFewArguments',
            ],
            'traitMethodMadePrivate' => [
                'code' => '<?php
                    trait T {
                        public function foo() : void {
                            echo "here";
                        }
                    }

                    class C {
                        use T {
                            foo as private traitFoo;
                        }

                        public function bar() : void {
                            $this->traitFoo();
                        }
                    }

                    class D extends C {
                        public function bar() : void {
                            $this->traitFoo(); // should fail
                        }
                    }',
                'error_message' => 'InaccessibleMethod',
            ],
            'preventTraitPropertyType' => [
                'code' => '<?php
                    trait T {}

                    class X {
                      /** @var T|null */
                      public $hm;
                    }',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'constant declaration in trait, php <8.2.0' => [
                'code' => <<<'PHP'
                    <?php
                    trait A { const B = 0; }
                    PHP,
                'error_message' => 'ConstantDeclarationInTrait',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'duplicateTraitProperty' => [
                'code' => '<?php
                    trait T {
                        public mixed $foo = 5;
                        protected static mixed $foo;
                    }
                    ',
                'error_message' => 'DuplicateProperty',
            ],
            'classConstantOutsideATraitKeepsItsLiteralType' => [
                'code' => '<?php
                    final class ClassOne {
                        public const VALUE = true;

                        public function check(): void {
                            if (self::VALUE) {
                                echo "True";
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'privatelyAliasedTraitMethodGoesThroughMagicCallWithoutAMethodTag' => [
                'code' => <<<'PHP'
                    <?php
                    class ParentClass {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    trait RealTrait {
                        public function product(): string {
                            return "Screen";
                        }
                    }

                    final class Child extends ParentClass {
                        use RealTrait {
                            product as private;
                        }
                    }

                    (new Child)->product();
                PHP,
                'error_message' => 'UndefinedMagicMethod',
            ],
            'privatelyAliasedTraitMethodIsInaccessibleWithoutMagicCall' => [
                'code' => <<<'PHP'
                    <?php
                    trait RealTrait {
                        public function product(): string {
                            return "Screen";
                        }
                    }

                    final class Child {
                        use RealTrait {
                            product as private;
                        }
                    }

                    (new Child)->product();
                PHP,
                'error_message' => 'InaccessibleMethod',
            ],
            'immutableTraitMethodOfAnImmutableClassStaysMemoized' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-immutable */
                    trait Reads {
                        public function get(): int {
                            return $this->value;
                        }
                    }

                    /** @psalm-immutable */
                    final class Counter {
                        use Reads;

                        public function __construct(private int $value) {}
                    }

                    final class Other {
                        private int $value = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function set(int $value): void {
                            $this->value = $value;
                        }
                    }

                    function f(Counter $c, Other $o): void {
                        if ($c->get() === 0) {
                            $o->set(1);
                            if ($c->get() === 1) {}
                        }
                    }
                PHP,
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
        ];
    }
}
