<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Perf\Collector;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function implode;
use function range;
use function str_repeat;

use const DIRECTORY_SEPARATOR;

final class EnumTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    private const BINARY_ENUM_CODE = '<?php
        enum Bom: string {
            case Utf16Le = "\xFF\xFE";
        }

        abstract class AbstractCsv {
            protected ?Bom $bom = null;

            public function getBom(): string {
                return $this->bom->value ?? "";
            }
        }

        final class Reader extends AbstractCsv {}

        function read(Reader $reader): string {
            return $reader->getBom();
        }';

    public function testInheritedMethodReturningBinaryEnumValueWithTaintAnalysis(): void
    {
        $this->project_analyzer->trackTaintedInputs();
        $this->testValidCode(self::BINARY_ENUM_CODE, [], [], '8.1');
    }

    public function testAMixedPartOfTheReceiverDoesNotMakeTheValueOfTheEnumPartMixed(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                enum Suit: string {
                    case Hearts = "h";
                    case Spades = "s";
                }

                function collect(array $items, mixed $first): array {
                    $keys = [];
                    $suit = $first;

                    foreach ($items as $_) {
                        $keys[$suit->value] = true;
                        $suit = Suit::Spades;
                    }

                    return $keys;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                [9, 'MixedAssignment'],
                [12, 'MixedPropertyFetch'],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testEnumCaseOfATernaryFetchingADeclaredConstantIsNotAnInvalidValueType(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                enum Level: int {
                    /** @var int */
                    public const BASE = PHP_VERSION_ID;

                    case A = PHP_VERSION_ID > 80000 ? self::BASE : 2;
                    case B = PHP_VERSION_ID > 80000 ? 1.5 : 2;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        // the value of the first case is not known to be anything but an int, that of the second is a float
        self::assertSame(
            [7],
            array_values(array_map(
                static fn(IssueData $issue): int => $issue->line_from,
                array_filter(
                    IssueBuffer::getIssuesDataForFile($file_path),
                    static fn(IssueData $issue): bool => $issue->message
                        === 'Case of a backed enum should have either string or int value',
                ),
            )),
        );
    }

    public function testEnumCaseValueOfANamespacedConstantBeatsTheGlobalOneOfAnotherFile(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $global_file = self::$src_dir_path . 'a_global.php';
        $namespaced_file = self::$src_dir_path . 'z_namespaced.php';

        $this->addFile($global_file, '<?php const OTHER = "global";');
        $this->addFile(
            $namespaced_file,
            '<?php
                namespace A;

                const OTHER = "namespaced";

                enum Letter: string {
                    case X = OTHER;
                }

                /** @psalm-check-type-exact $value = "namespaced" */
                $value = Letter::X->value;',
        );

        $this->project_analyzer->getCodebase()->scanFiles();
        $this->analyzeFile($namespaced_file, new Context());

        self::assertSame([], IssueBuffer::getIssuesDataForFile($namespaced_file));
    }

    public function testCasesPastMaxShapedArraySizeAreCounted(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $cases = static fn(int $count): string => implode(' ', array_map(
            static fn(int $i): string => 'case C' . $i . ';',
            range(1, $count),
        ));

        $this->addFile(
            'somefile.php',
            '<?php
                enum AtTheLimit { ' . $cases(100) . ' }
                enum PastTheLimit { ' . $cases(101) . ' }

                $at = AtTheLimit::cases();
                $past = PastTheLimit::cases();',
        );

        $context = new Context();
        Collector::start(null, []);

        try {
            $this->analyzeFile('somefile.php', $context);

            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $this->assertStringStartsWith('list{', $context->vars_in_scope['$at']->getId());
        $this->assertSame('non-empty-list<PastTheLimit>', $context->vars_in_scope['$past']->getId());
        $this->assertNotNull($result);
        $this->assertSame(['shaped_array.size' => 1], array_column($result['caps'], 'count', 'name'));
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        $hundred_cases = range(0, 99);

        return [
            'enumCaseValueOfAConstantWithANonLiteralType' => [
                'code' => <<<'PHP'
                    <?php
                    enum Version: int {
                        case Current = PHP_VERSION_ID;
                        case Size = PHP_INT_SIZE;
                        case Fixed = 1;
                    }

                    enum Os: string {
                        case Name = PHP_OS;
                    }

                    $v = Version::Current->value;
                    $n = Os::Name->value;
                    PHP,
                'assertions' => [
                    '$v' => 'int',
                    '$n' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'enumCaseValueOfALaterConstantWithANonLiteralType' => [
                'code' => <<<'PHP'
                    <?php
                    enum Version: int {
                        case Current = Later::VERSION;
                        case Next = Later::VERSION + 1;
                        case Branch = Later::EITHER;
                    }

                    enum Os: string {
                        case Name = Later::OS;
                    }

                    final class Later {
                        const VERSION = PHP_VERSION_ID;
                        const EITHER = PHP_OS_FAMILY === "Windows" ? 1 : 2;
                        const OS = PHP_OS;
                    }

                    $current = Version::Current->value;
                    $next = Version::Next->value;
                    $branch = Version::Branch->value;
                    $name = Os::Name->value;
                    PHP,
                'assertions' => [
                    '$current' => 'int',
                    '$next' => 'int',
                    '$branch' => 'int',
                    '$name' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'valuesOfCasesReadingLaterConstantsMayBeEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    enum Os: string {
                        case Maybe = Later::MAYBE_EMPTY;
                        case Dir = Later::DIR;
                    }

                    final class Later {
                        const MAYBE_EMPTY = PHP_OS_FAMILY === "Windows" ? "" : "x";
                        const DIR = __DIR__;
                    }

                    function ofCase(Os $os): bool {
                        return $os->value === "";
                    }

                    /** @param value-of<Os> $value */
                    function ofValueOf(string $value): bool {
                        return $value === "";
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'classConstantReadingAnEnumCaseValueOfANonLiteralType' => [
                'code' => <<<'PHP'
                    <?php
                    enum Version: int {
                        case Current = PHP_VERSION_ID;
                    }

                    final class A {
                        const CURRENT = Version::Current->value;
                    }

                    $current = A::CURRENT;
                    PHP,
                'assertions' => [
                    '$current===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'enumFromAndTryFromOfCasesWithAConstantOfANonLiteralType' => [
                'code' => <<<'PHP'
                    <?php
                    enum Version: int {
                        case Current = PHP_VERSION_ID;
                    }

                    enum Os: string {
                        case Name = PHP_OS;
                    }

                    function f(int $i, string $s): void {
                        $a = Version::from($i);
                        $b = Version::tryFrom($i);
                        $c = Os::from($s);
                        $d = Os::tryFrom($s);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'enumFromAndTryFromOfCasesWithAConstantOfANonLiteralTypeKeepTheCaseForANarrowerArgument' => [
                'code' => <<<'PHP'
                    <?php
                    enum Version: int {
                        case Current = PHP_VERSION_ID;
                    }

                    enum Os: string {
                        case Name = PHP_OS;
                    }

                    /** @var positive-int $positive */
                    $positive = 1;
                    /** @var non-empty-string $non_empty */
                    $non_empty = 'a';

                    $a = Version::from(80300);
                    $b = Version::from($positive);
                    $c = Version::tryFrom($positive);
                    $d = Os::from('Linux');
                    $e = Os::from($non_empty);
                    $f = Os::tryFrom($non_empty);
                    PHP,
                'assertions' => [
                    '$a===' => 'enum(Version::Current)',
                    '$b===' => 'enum(Version::Current)',
                    '$c===' => 'enum(Version::Current)|null',
                    '$d===' => 'enum(Os::Name)',
                    '$e===' => 'enum(Os::Name)',
                    '$f===' => 'enum(Os::Name)|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'enumFromOfTheValueOfALiteralCaseIsNotAlsoTheCaseWithAConstantOfANonLiteralType' => [
                'code' => <<<'PHP'
                    <?php
                    enum Size: int {
                        case Bytes = PHP_INT_SIZE;
                        case One = 1;
                    }

                    enum Separator: string {
                        case System = DIRECTORY_SEPARATOR;
                        case Slash = '/';
                    }

                    $a = Size::from(1);
                    $b = Size::from(8);
                    $c = Size::tryFrom(1);
                    $d = Separator::from('/');
                    $e = Separator::from('-');
                    $f = match (Size::from(1)) {
                        Size::One => 'one',
                    };
                    PHP,
                'assertions' => [
                    '$a===' => 'enum(Size::One)',
                    '$b===' => 'enum(Size::Bytes)',
                    '$c===' => 'enum(Size::One)|null',
                    '$d===' => 'enum(Separator::Slash)',
                    '$e===' => 'enum(Separator::System)',
                    '$f===' => '\'one\'',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'getObjectVarsOfACaseWithAConstantOfANonLiteralTypeHasItsValue' => [
                'code' => <<<'PHP'
                    <?php
                    enum Version: int {
                        case Current = PHP_VERSION_ID;
                    }

                    $vars = get_object_vars(Version::Current);
                    PHP,
                'assertions' => [
                    '$vars===' => 'array{name: \'Current\', value: int}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'casesOfAnEnumWithAsManyCasesAsAShapeHoldsAreAShape' => [
                'code' => '<?php
                    enum Icon {
                        ' . implode("\n", array_map(static fn(int $i): string => "case C$i;", $hundred_cases)) . '
                    }

                    $cases = Icon::cases();',
                'assertions' => [
                    '$cases===' => 'list{'
                        . implode(', ', array_map(static fn(int $i): string => "enum(Icon::C$i)", $hundred_cases))
                        . '}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'casesOfAnEnumWithMoreCasesThanAShapeHoldsAreAList' => [
                'code' => '<?php
                    enum Icon: string {
                        ' . implode("\n", array_map(static fn(int $i): string => "case C$i = \"v$i\";", range(0, 100))) . '
                    }

                    $cases = Icon::cases();
                    foreach (Icon::cases() as $case) {}',
                'assertions' => [
                    '$cases===' => 'non-empty-list<Icon>',
                    '$case===' => 'Icon',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classStringOfAnEnumCaseIsTheClassStringOfTheEnum' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                    }

                    /** @param class-string<Suit> $class */
                    function takes(string $class): void {}

                    $from_function = get_class(Suit::Hearts);
                    $case = Suit::Hearts;
                    $from_keyword = $case::class;
                    $either = rand(0, 1) ? Suit::Hearts : Suit::Spades;
                    $of_either = get_class($either);

                    takes($from_function);
                    takes($from_keyword);
                    takes($of_either);',
                'assertions' => [
                    '$from_function===' => 'class-string<Suit>',
                    '$from_keyword===' => 'class-string<Suit>',
                    '$of_either===' => 'class-string<Suit>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'getClassOfAnEnumCaseVariableBindsTheEnumToAClassStringTemplate' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                    }

                    enum Zone {
                        case One;
                    }

                    enum Area {
                        case One;
                    }

                    /**
                     * @template T of object
                     * @param class-string<T> $c
                     * @return T|null
                     */
                    function find(string $c): ?object {
                        return null;
                    }

                    $case = Suit::Hearts;
                    $from_variable = find(get_class($case));
                    $from_case = find(get_class(Suit::Hearts));
                    $zone_first = rand(0, 1) ? Zone::One : Area::One;
                    $of_zone_first = get_class($zone_first);
                    $area_first = rand(0, 1) ? Area::One : Zone::One;
                    $of_area_first = get_class($area_first);',
                'assertions' => [
                    '$from_variable===' => 'Suit|null',
                    '$from_case===' => 'Suit|null',
                    '$of_zone_first===' => 'class-string<Area|Zone>',
                    '$of_area_first===' => 'class-string<Area|Zone>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'instanceofAnEnumInterfaceExcludesClasses' => [
                'code' => '<?php
                    interface Labeled {}
                    interface Coded extends BackedEnum {}

                    function toString(BackedEnum|DateTime $x): string {
                        if ($x instanceof BackedEnum) {
                            /** @psalm-check-type-exact $x = BackedEnum */
                            return (string) $x->value;
                        }

                        return $x->format(DateTime::ATOM);
                    }

                    function unit(UnitEnum|ArrayObject $x): void {
                        if ($x instanceof UnitEnum) {
                            /** @psalm-check-type-exact $x = UnitEnum */
                        }
                    }

                    function custom(Coded|DateTime $x): void {
                        if ($x instanceof Coded) {
                            /** @psalm-check-type-exact $x = Coded */
                        }
                    }

                    function otherInterface(Labeled $x): void {
                        if ($x instanceof BackedEnum) {
                            /** @psalm-check-type-exact $x = Labeled&BackedEnum */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumInstantiationSuppressedInTheDocblock' => [
                'code' => '<?php
                    enum Status {}

                    /** @psalm-suppress UndefinedClass */
                    function f(): void {
                        new Status;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'matchOnTheValueOfAUnionOfEnums' => [
                'code' => '<?php
                    enum Foo1: string {
                        case one = "one";
                    }

                    enum Foo2: string {
                        case one = "one";
                        case two = "two";
                    }

                    function test1(Foo1|Foo2 $value): int {
                        return match ($value->value) {
                            "one" => 1,
                            "two" => 2,
                        };
                    }

                    function test2(Foo1|Foo2|null $value): int {
                        return match ($value?->value) {
                            "one" => 1,
                            "two" => 2,
                            null => 0,
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumCaseWithInvokeIsCallable' => [
                'code' => '<?php
                    /**
                     * @param callable(int): int $operation
                     */
                    function apply(callable $operation, int $value): int {
                        return $operation($value);
                    }

                    enum Operation {
                        case Increment;

                        public function __invoke(int $value): int {
                            return $value + 1;
                        }
                    }

                    $applied = apply(Operation::Increment, 1);
                    $called = (Operation::Increment)(1);',
                'assertions' => [
                    '$called===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumWithInvokeSurvivesIsCallable' => [
                'code' => '<?php
                    enum Operation {
                        case Increment;

                        public function __invoke(int $value): int {
                            return $value + 1;
                        }
                    }

                    function f(Operation|int $operation): int {
                        if (is_callable($operation)) {
                            return $operation(1);
                        }

                        return $operation;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumWithInvokeLaterInAnIntersectionIsCallable' => [
                'code' => '<?php
                    interface Named {}

                    enum Operation implements Named {
                        case Increment;

                        public function __invoke(int $value): int {
                            return $value + 1;
                        }
                    }

                    /** @param Named&Operation $operation */
                    function f($operation): int {
                        return $operation(1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'casesOfAnEnumString' => [
                'code' => '<?php
                    /** @param enum-string $string */
                    function listCases(string $string): void {
                        $cases = $string::cases();
                        /** @psalm-check-type-exact $cases = list<UnitEnum> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'casesOfTheEnumOfAnInstanceAreNotEmpty' => [
                'code' => '<?php
                    interface HasLabel extends UnitEnum {}

                    /**
                     * @template T of UnitEnum
                     * @param T $template
                     * @param class-string<UnitEnum> $class
                     */
                    function listCases(
                        UnitEnum $unit,
                        BackedEnum $backed,
                        HasLabel $labelled,
                        UnitEnum&Countable $countable,
                        ?UnitEnum $maybe,
                        $template,
                        string $class,
                    ): void {
                        $unitCases = $unit->cases();
                        /** @psalm-check-type-exact $unitCases = non-empty-list<UnitEnum> */
                        $backedCases = $backed->cases();
                        /** @psalm-check-type-exact $backedCases = non-empty-list<BackedEnum> */
                        $labelledCases = $labelled->cases();
                        /** @psalm-check-type-exact $labelledCases = non-empty-list<HasLabel> */
                        $countableCases = $countable->cases();
                        /** @psalm-check-type-exact $countableCases = non-empty-list<UnitEnum&Countable> */
                        $maybeCases = $maybe?->cases();
                        /** @psalm-check-type-exact $maybeCases = non-empty-list<UnitEnum>|null */
                        $templateCases = $template->cases();
                        /** @psalm-check-type-exact $templateCases = non-empty-list<T> */
                        $staticCases = $unit::cases();
                        /** @psalm-check-type-exact $staticCases = non-empty-list<UnitEnum> */
                        $templateStaticCases = $template::cases();
                        /** @psalm-check-type-exact $templateStaticCases = non-empty-list<T> */
                        $first = $labelled::cases()[0];
                        /** @psalm-check-type-exact $first = HasLabel */
                        $classCases = $class::cases();
                        /** @psalm-check-type-exact $classCases = list<UnitEnum> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inheritedMethodReturningBinaryEnumValue' => [
                'code' => self::BINARY_ENUM_CODE,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumDeclaredInAConditional' => [
                'code' => '<?php
                    if (PHP_VERSION_ID >= 80100) {
                        enum Suit {
                            case Hearts;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAConstantOfAnEnum' => [
                'code' => '<?php
                    enum Level: int {
                        case Low = 1;
                        case High = 2;

                        const NAMES = [1 => "low", 2 => "high"];

                        /** @return value-of<self::NAMES> */
                        public function getName(): string {
                            return match ($this) {
                                self::Low => "low",
                                self::High => "high",
                            };
                        }
                    }

                    /** @param value-of<Level::NAMES> $name */
                    function f(string $name): void {
                        $result = $name;
                    }

                    /** @param value-of<Level> $value */
                    function g(int $value): void {
                        $backing = $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumPropertiesOfUnionsOfSeveralEnums' => [
                'code' => <<<'PHP'
                    <?php
                    enum Letter: string {
                        case A = 'a';
                        case B = 'b';
                        case C = 'c';
                    }

                    enum Number: int {
                        case A = 10;
                        case X = 20;
                    }

                    /** @var Letter::B|Letter::C|Number::X $cases */
                    $cases = Number::X;
                    $caseValue = $cases->value;
                    $caseName = $cases->name;

                    /** @var Letter|Number::X $bare */
                    $bare = Number::X;
                    $bareValue = $bare->value;
                    $bareName = $bare->name;

                    /** @var Letter::A|Number::A $same */
                    $same = Number::A;
                    $sameName = $same->name;
                    $sameValue = $same->value;

                    /**
                     * @template T of Letter
                     * @param T $letter
                     */
                    function templated(Letter $letter): void {
                        $value = $letter->value;
                        $name = $letter->name;
                        echo $value, $name;
                    }
                    PHP,
                'assertions' => [
                    '$caseValue===' => "'b'|'c'|20",
                    '$caseName===' => "'B'|'C'|'X'",
                    '$bareValue===' => "'a'|'b'|'c'|20",
                    '$bareName===' => "'A'|'B'|'C'|'X'",
                    '$sameName===' => "'A'",
                    '$sameValue===' => "'a'|10",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumPropertiesOfNullableAndUnionedEnums' => [
                'code' => <<<'PHP'
                    <?php
                    enum Letter: string {
                        case A = 'a';
                        case B = 'b';
                    }

                    enum Digit: string {
                        case One = '1';
                    }

                    function nullable(?Letter $letter): void {
                        $value = $letter->value ?? 'none';
                        $name = $letter->name ?? 'none';
                        if (isset($letter->value)) {
                            echo $letter->value;
                        }
                        echo $value, $name;
                    }

                    function viaInterface(?BackedEnum $enum): void {
                        echo $enum->value ?? 'none';
                        echo $enum->name ?? 'none';
                    }

                    /** @var Letter|Digit $either */
                    $either = Digit::One;
                    $value = $either->value;
                    $name = $either->name;

                    /** @var Letter|Digit|null $maybe */
                    $maybe = null;
                    $maybeValue = $maybe->value ?? 'none';
                    PHP,
                'assertions' => [
                    '$value===' => "'1'|'a'|'b'",
                    '$name===' => "'A'|'B'|'One'",
                    '$maybeValue===' => "'1'|'a'|'b'|'none'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumValueReadBeforeItsCasesAreNarrowed' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function f(Algo $a): void {
                        $before = $a->value;
                        if ($a === Algo::Md5) {
                            return;
                        }
                        $after = $a->value;
                        /** @psalm-check-type-exact $before = "md5"|"sha256"|"sha512" */;
                        /** @psalm-check-type-exact $after = "sha256"|"sha512" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumNameReadBeforeItsCasesAreNarrowed' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                        case Clubs;
                    }

                    function f(Suit $s): void {
                        echo $s->name;
                        if ($s !== Suit::Hearts) {
                            $other = $s->name;
                            /** @psalm-check-type-exact $other = "Spades"|"Clubs" */;
                        } else {
                            $hearts = $s->name;
                            /** @psalm-check-type-exact $hearts = "Hearts" */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intEnumValueReadBeforeItsCasesAreNarrowed' => [
                'code' => '<?php
                    enum Level: int {
                        case Low = 1;
                        case Mid = 2;
                        case High = 3;
                    }

                    function f(Level $l): void {
                        echo $l->value;
                        if ($l !== Level::Low) {
                            $value = $l->value;
                            /** @psalm-check-type-exact $value = 2|3 */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumValueReadBeforeAMatchOnTheEnum' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    /** @param "sha256"|"sha512" $s */
                    function takesSha(string $s): string {
                        return $s;
                    }

                    function f(Algo $a): string {
                        echo $a->value;
                        return match ($a) {
                            Algo::Md5 => "",
                            default => takesSha($a->value),
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumValueReadBeforeASwitchOnTheEnum' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function f(Algo $a): void {
                        echo $a->value;
                        switch ($a) {
                            case Algo::Md5:
                                $md5 = $a->value;
                                /** @psalm-check-type-exact $md5 = "md5" */;
                                break;
                            default:
                                $sha = $a->value;
                                /** @psalm-check-type-exact $sha = "sha256"|"sha512" */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumValueReadBeforeInArrayOfItsCases' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function f(Algo $a): void {
                        echo $a->value;
                        if (in_array($a, [Algo::Sha256, Algo::Sha512], true)) {
                            $sha = $a->value;
                            /** @psalm-check-type-exact $sha = "sha256"|"sha512" */;
                        } else {
                            $md5 = $a->value;
                            /** @psalm-check-type-exact $md5 = "md5" */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnEnumPropertyReadBeforeItsCasesAreNarrowed' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    final class Hasher {
                        public function __construct(private Algo $algo) {}

                        public function set(Algo $algo): void {
                            $this->algo = $algo;
                        }

                        public function run(): void {
                            echo $this->algo->value;
                            if ($this->algo === Algo::Md5) {
                                return;
                            }
                            $value = $this->algo->value;
                            /** @psalm-check-type-exact $value = "sha256"|"sha512" */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'narrowedEnumValueStaysNarrowedWhenTheEnumIsNarrowed' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function f(Algo $a): void {
                        echo $a->value;
                        if ($a->value === "md5") {
                            $md5 = $a->value;
                            /** @psalm-check-type-exact $md5 = "md5" */;
                            return;
                        }
                        $sha = $a->value;
                        /** @psalm-check-type-exact $sha = "sha256"|"sha512" */;
                        if ($a !== Algo::Sha256) {
                            $sha512 = $a->value;
                            /** @psalm-check-type-exact $sha512 = "sha512" */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumValueReadInABranchDoesNotNarrowItAfterTheBranch' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function branches(Algo $a): void {
                        echo $a->value;
                        if ($a === Algo::Md5) {
                            echo $a->value;
                        }
                        $afterIf = $a->value;
                        /** @psalm-check-type-exact $afterIf = "md5"|"sha256"|"sha512" */;
                        echo $a === Algo::Md5 ? $a->value : "";
                        $afterTernary = $a->value;
                        /** @psalm-check-type-exact $afterTernary = "md5"|"sha256"|"sha512" */;
                    }

                    function loop(Algo $a): void {
                        while (rand(0, 1)) {
                            $inLoop = $a->value;
                            /** @psalm-check-type-exact $inLoop = "md5"|"sha256"|"sha512" */;
                            if ($a === Algo::Md5) {
                                continue;
                            }
                            echo $a->value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valuePropertyOfAnObjectThatIsNotAnEnumKeepsItsType' => [
                'code' => '<?php
                    class A {
                        public string $value = "";
                    }
                    final class B extends A {}

                    function f(A $a): void {
                        $a->value = "x";
                        if ($a instanceof B) {
                            $value = $a->value;
                            /** @psalm-check-type-exact $value = "x" */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumInterfaceMethodRetainsDocumentaryReturn' => [
                'code' => '<?php
                    enum Status: string implements JsonSerializable {
                        case Open = "o";
                        /** @return array{status: string} */
                        public function jsonSerialize(): array {
                            return ["status" => $this->value];
                        }
                    }
                    $serialized = Status::Open->jsonSerialize();',
                'assertions' => ['$serialized===' => 'array{status: string}'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'instanceEnumCallsRetainCaseTypes' => [
                'code' => '<?php
                    enum Status: string {
                        case Open = "o";
                        case Closed = "c";
                    }
                    enum Flag {
                        case On;
                        case Off;
                    }
                    enum IntStatus: int {
                        case Open = 1;
                        case Closed = 2;
                    }

                    $from = Status::Open->from("c");
                    $tryFrom = Status::Open->tryFrom("c");
                    $missing = Status::Open->tryFrom("missing");
                    $backedCases = Status::Open->cases();
                    $unitCases = Flag::On->cases();
                    $intFrom = IntStatus::Open->from(2);
                    $intTryFrom = IntStatus::Open->tryFrom(2);
                    /** @var Status */
                    $receiver = Status::Open;
                    $broadFrom = $receiver->from("c");
                    $broadCases = $receiver->cases();',
                'assertions' => [
                    '$from===' => 'enum(Status::Closed)',
                    '$tryFrom===' => 'enum(Status::Closed)|null',
                    '$missing===' => 'null',
                    '$backedCases===' => 'list{enum(Status::Open), enum(Status::Closed)}',
                    '$unitCases===' => 'list{enum(Flag::On), enum(Flag::Off)}',
                    '$intFrom===' => 'enum(IntStatus::Closed)',
                    '$intTryFrom===' => 'enum(IntStatus::Closed)|null',
                    '$broadFrom===' => 'enum(Status::Closed)',
                    '$broadCases===' => 'list{enum(Status::Open), enum(Status::Closed)}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'example' => [
                'code' => '<?php
                    interface Colourful {
                        public function color(): string;
                    }

                    enum Suit implements Colourful {
                        case Hearts;
                        case Diamonds;
                        case Clubs;
                        case Spades;

                        public function color(): string {
                            return match($this) {
                                Suit::Hearts, Suit::Diamonds => "Red",
                                Suit::Clubs, Suit::Spades => "Black",
                            };
                        }

                        public function shape(): string {
                            return "Rectangle";
                        }
                    }

                    function paint(Colourful $c): void {}
                    function deal(Suit $s): void {
                        if ($s === Suit::Clubs) {
                            echo $s->color();
                        }
                    }

                    paint(Suit::Clubs);
                    deal(Suit::Spades);

                    Suit::Diamonds->shape();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumValue' => [
                'code' => '<?php
                    enum Suit: string {
                        case Hearts = "h";
                        case Diamonds = "d";
                        case Clubs = "c";
                        case Spades = "s";
                    }

                    if (Suit::Hearts->value === "h") {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumCanHaveImpureMethods' => [
                'code' => '<?php
                    enum a {
                        public function test(): void {
                            echo "test";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumCases' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Diamonds;
                        case Clubs;
                        case Spades;
                    }

                    foreach (Suit::cases() as $case) {
                        echo match($case) {
                            Suit::Hearts, Suit::Diamonds => "Red",
                            Suit::Clubs, Suit::Spades => "Black",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'reflectionEnumBackingTypeIsANamedType' => [
                'code' => '<?php
                    enum Suit: string {
                        case Hearts = "H";
                    }

                    $type = (new ReflectionEnum(Suit::class))->getBackingType();
                    $name = $type?->getName();',
                'assertions' => [
                    '$type===' => 'ReflectionNamedType|null',
                    '$name===' => 'non-empty-string|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'literalExpressionAsCaseValue' => [
                'code' => '<?php
                    enum Mask: int {
                        case One = 1 << 0;
                        case Two = 1 << 1;
                    }
                    $z = Mask::Two->value;
                ',
                'assertions' => [
                    '$z===' => '2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'EnumCaseValue #8568' => [
                'code' => '<?php
                    enum Mask: int {
                        case One = 1 << 0;
                        case Two = 1 << 1;
                    }
                    /** @return Mask */
                    function a() {
                        return Mask::One;
                    }

                    $z = a()->value;
                ',
                'assertions' => [
                    '$z===' => '1|2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'EnumUnionAsCaseValue #8568' => [
                'code' => '<?php
                    enum Mask: int {
                        case One = 1 << 0;
                        case Two = 1 << 1;
                        case Four = 1 << 2;
                    }
                    /** @return Mask::One|Mask::Two */
                    function a() {
                        return Mask::One;
                    }

                    $z = a()->value;
                ',
                'assertions' => [
                    '$z===' => '1|2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'matchCaseOnEnumValue #8812' => [
                'code' => '<?php
                    enum SomeType: string
                    {
                        case FOO = "FOO";
                        case BAR = "BAR";
                    }

                    function getSomething(string $moduleString): int
                    {
                        return match ($moduleString) {
                            SomeType::FOO->value => 1,
                            SomeType::BAR->value => 2,
                        };
                    }
                ',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUnhandledMatchCondition'],
                'php_version' => '8.1',
            ],
            'namePropertyFromOutside' => [
                'code' => '<?php
                    enum Status
                    {
                        case DRAFT;
                        case PUBLISHED;
                        case ARCHIVED;
                    }
                    $a = Status::DRAFT->name;
                ',
                'assertions' => [
                    '$a===' => "'DRAFT'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'namePropertyFromInside' => [
                'code' => '<?php
                    enum Status
                    {
                        case DRAFT;
                        case PUBLISHED;
                        case ARCHIVED;

                        /**
                         * @return non-empty-string
                         */
                        public function get(): string
                        {
                            return $this->name;
                        }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valuePropertyFromInside' => [
                'code' => '<?php
                    enum Status: string
                    {
                        case DRAFT = "draft";
                        case PUBLISHED = "published";
                        case ARCHIVED = "archived";

                        public function get(): string
                        {
                            return $this->value;
                        }
                    }

                    echo Status::DRAFT->get();

                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'wildcardEnumAsParam' => [
                'code' => '<?php
                    enum A {
                        case C_1;
                        case C_2;
                        case C_3;

                        /**
                         * @param self::C_* $i
                         */
                        public static function foo(self $i) : void {}
                    }

                    A::foo(A::C_1);
                    A::foo(A::C_2);
                    A::foo(A::C_3);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'wildcardEnumAsReturn' => [
                'code' => '<?php
                    enum E {
                        const A = 1;
                        case B;
                    }

                    /** @return E::* */
                    function f(): mixed {
                        return E::B;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'wildcardConstantsOnEnum' => [
                'code' => '<?php
                    enum A {
                        const C_1 = 1;
                        const C_2 = 2;
                        const C_3 = 3;

                        /**
                         * @param self::C_* $i
                         */
                        public static function foo(int $i) : void {}
                    }

                    A::foo(A::C_1);
                    A::foo(A::C_2);
                    A::foo(A::C_3);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constantOfAVariableEnumClassString' => [
                'code' => '<?php
                    enum A { const C = 3; }
                    $e = A::class;
                    $_z = $e::C;
                ',
                'assertions' => [
                    '$_z===' => '3',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constantOfAVariableEnumInstance' => [
                'code' => '<?php
                    enum A {
                        const C = 3;
                        case AA;
                    }
                    $e = A::AA;
                    $_z = $e::C;
                ',
                'assertions' => [
                    '$_z===' => '3',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'EnumCaseInAttribute' => [
                'code' => '<?php
                    class CreateController {
                        #[Param(paramType: ParamType::FLAG)]
                        public function actionGet(): void {}
                    }

                    use Attribute;

                    #[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
                    class Param {
                        public function __construct(
                            public ParamType $paramType = ParamType::PARAM
                        ) {
                        }
                    }

                    enum ParamType {
                        case FLAG;
                        case PARAM;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'casesOnEnumWithNoCasesReturnEmptyArray' => [
                'code' => '<?php
                    enum Status: int {}
                    $_z = Status::cases();
                ',
                'assertions' => [
                    '$_z===' => 'array<never, never>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumFromReturnsInstanceOfThatEnum' => [
                'code' => '<?php
                    enum Status: int {
                        case Open = 1;
                        case Closed = 2;
                    }

                    function f(): Status {
                        return Status::from(1);
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumTryFromReturnsInstanceOfThatEnum' => [
                'code' => '<?php
                    enum Status: int {
                        case Open = 1;
                        case Closed = 2;
                    }

                    function f(): Status {
                        return Status::tryFrom(rand(1, 10)) ?? Status::Open;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumFromReturnsSpecificCase' => [
                'code' => '<?php
                    enum Status: int {
                        case Open = 1;
                        case Closed = 2;
                    }

                    $_z = Status::from(2);
                ',
                'assertions' => [
                    '$_z===' => 'enum(Status::Closed)',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumTryFromReturnsSpecificCase' => [
                'code' => '<?php
                    enum Status: int {
                        case Open = 1;
                        case Closed = 2;
                    }

                    $_z = Status::tryFrom(2);
                ',
                'assertions' => [
                    '$_z===' => 'enum(Status::Closed)|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumFromReturnsUnionOfCases' => [
                'code' => '<?php
                    enum Status: int {
                        case Open = 1;
                        case Closed = 2;
                        case Busted = 3;
                    }

                    $_z = Status::from(rand(1, 2));
                ',
                'assertions' => [
                    '$_z===' => 'enum(Status::Closed)|enum(Status::Open)',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumTryFromReturnsUnionOfCases' => [
                'code' => '<?php
                    enum Status: int {
                        case Open = 1;
                        case Closed = 2;
                        case Busted = 3;
                    }

                    $_z = Status::tryFrom(rand(1, 2));
                ',
                'assertions' => [
                    '$_z===' => 'enum(Status::Closed)|enum(Status::Open)|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumFromAndTryFromOfAValueOfEveryCaseReturnTheEnum' => [
                'code' => '<?php
                    enum Status: int {
                        case Open = 1;
                        case Closed = 2;
                    }

                    enum Empty_: int {}

                    $from = Status::from(rand(1, 10));
                    $tryFrom = Status::tryFrom(rand(1, 10));
                    $literals = Status::from(rand(0, 1) ? 1 : 2);
                    $empty = Empty_::tryFrom(rand(1, 10));
                ',
                'assertions' => [
                    '$from===' => 'Status',
                    '$tryFrom===' => 'Status|null',
                    '$literals===' => 'Status',
                    '$empty===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumFromAndTryFromConvertTheArgumentWithoutStrictTypes' => [
                'code' => '<?php
                    enum Level: int {
                        case Low = 1;
                        case High = 2;
                    }

                    enum Bit: int {
                        case Zero = 0;
                        case One = 1;
                    }

                    enum Code: string {
                        case One = "1";
                        case Two = "2";
                        case Other = "other";
                    }

                    final class Name {
                        public function __toString(): string {
                            return "other";
                        }
                    }

                    /** @var string $string */
                    $string = "1";
                    /** @var numeric-string $numeric */
                    $numeric = "1";
                    /** @var int $int */
                    $int = 1;

                    $level = Level::from($string);
                    $level_of_numeric = Level::tryFrom($numeric);
                    $level_of_literal = Level::from("2");
                    $level_of_float_string = Level::from("1.0");
                    $level_of_other_literals = Level::tryFrom(rand(0, 1) ? "3" : "x");
                    $level_of_bool = Level::from((bool) rand(0, 1));
                    $bit_of_null = Bit::from(null);
                    $code = Code::tryFrom($int);
                    $code_of_literal = Code::from(1);
                    $code_of_float = Code::tryFrom(1.0);
                    $code_of_object = Code::from(new Name());
                ',
                'assertions' => [
                    '$level===' => 'Level',
                    '$level_of_numeric===' => 'Level|null',
                    '$level_of_literal===' => 'enum(Level::High)',
                    '$level_of_float_string===' => 'Level',
                    '$level_of_other_literals===' => 'null',
                    '$level_of_bool===' => 'Level',
                    '$bit_of_null===' => 'enum(Bit::Zero)',
                    '$code===' => 'enum(Code::One)|enum(Code::Two)|null',
                    '$code_of_literal===' => 'enum(Code::One)',
                    '$code_of_float===' => 'Code|null',
                    '$code_of_object===' => 'Code',
                ],
                'ignored_issues' => ['InvalidScalarArgument', 'ImplicitToStringCast', 'NullArgument'],
                'php_version' => '8.1',
            ],
            'backedEnumFromAndTryFromDoNotConvertTheArgumentUnderStrictTypes' => [
                'code' => '<?php
                    declare(strict_types=1);

                    enum Level: int {
                        case Low = 1;
                        case High = 2;
                    }

                    enum Code: string {
                        case One = "1";
                        case Other = "other";
                    }

                    /** @var string $string */
                    $string = "1";

                    $level = Level::tryFrom($string);
                    $code = Code::tryFrom(1);
                ',
                'assertions' => [
                    '$level===' => 'null',
                    '$code===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumTryFromOfATemplateReadsItsBound' => [
                'code' => '<?php
                    declare(strict_types=1);

                    enum Status: string {
                        case Open = "open";
                        case Closed = "closed";
                    }

                    /**
                     * @template TBound of "open"|"other"
                     * @template T of TBound
                     * @param T $value
                     */
                    function f(string $value): Status {
                        $status = Status::tryFrom($value);

                        if ($status !== null) {
                            return $status;
                        }

                        return Status::Open;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumTryFromOfAKeyOfATemplateReadsItsBound' => [
                'code' => '<?php
                    declare(strict_types=1);

                    enum Status: string {
                        case Open = "open";
                        case Closed = "closed";
                    }

                    /**
                     * @template T of array{open: int, other: int}
                     * @param key-of<T> $key
                     */
                    function f(string $key): Status {
                        $status = Status::tryFrom($key);

                        if ($status !== null) {
                            return $status;
                        }

                        return Status::Open;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumTryFromOfAnOffsetOfATemplateReadsItsBound' => [
                'code' => '<?php
                    declare(strict_types=1);

                    enum Status: string {
                        case Open = "open";
                        case Closed = "closed";
                    }

                    /**
                     * @template T of array{a: "open", b: "other"}
                     * @template K of key-of<T>
                     * @param T[K] $value
                     */
                    function f(string $value): Status {
                        $status = Status::tryFrom($value);

                        if ($status !== null) {
                            return $status;
                        }

                        return Status::Open;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumFromAndTryFromOfAnUnpackedArgument' => [
                'code' => '<?php
                    enum Status: string {
                        case Open = "open";
                        case Closed = "closed";
                    }

                    /** @var array{string} $args */
                    $args = ["open"];

                    $from = Status::from(...$args);
                    $tryFrom = Status::tryFrom(...$args);
                ',
                'assertions' => [
                    '$from===' => 'Status',
                    '$tryFrom===' => 'Status|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumFromOfAValueOfEveryCaseKeepsMatchAndComparisonPrecision' => [
                'code' => '<?php
                    enum Status: int {
                        case Open = 1;
                        case Closed = 2;
                        case Busted = 3;
                    }

                    $status = Status::from(rand(1, 10));
                    $label = match ($status) {
                        Status::Open => "open",
                        Status::Closed => "closed",
                        Status::Busted => "busted",
                    };
                    $value = $status->value;
                    $other = $status === Status::Open ? null : $status;
                ',
                'assertions' => [
                    '$label===' => "'busted'|'closed'|'open'",
                    '$value===' => '1|2|3',
                    '$other===' => 'enum(Status::Busted)|enum(Status::Closed)|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'InterfacesWithProperties' => [
                'code' => '<?php

                    static fn (\UnitEnum $tag): string => $tag->name;

                    static fn (\BackedEnum $tag): string|int => $tag->value;

                    interface ExtendedUnitEnum extends \UnitEnum {}
                    static fn (ExtendedUnitEnum $tag): string => $tag->name;

                    interface ExtendedBackedEnum extends \BackedEnum {}
                    static fn (ExtendedBackedEnum $tag): string|int => $tag->value;
                    ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnEnumInterfaceIsKnownWhenAnyPartOfItsIntersectionIsBacked' => [
                'code' => '<?php
                    interface Label extends UnitEnum {}
                    interface Plain {}
                    interface Pure extends UnitEnum {}
                    interface Coded extends BackedEnum {}

                    function backedExtraType(Label&BackedEnum $l): void {
                        $value = $l->value;
                        /** @psalm-check-type-exact $value = int|string */
                    }

                    function backedLast(Plain&Pure&Coded $e): void {
                        $value = $e->value;
                        /** @psalm-check-type-exact $value = int|string */
                    }

                    function narrowedToBoth(Plain $p): void {
                        if ($p instanceof Pure && $p instanceof Coded) {
                            $value = $p->value;
                            /** @psalm-check-type-exact $value = int|string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'EnumCollapsing' => [
                'code' => '<?php
                    enum Code: int
                    {
                        case Ok = 0;
                        case Fatal = 1;
                    }

                    function foo(): int|Code|null
                    {
                        return null;
                    }

                    $code = foo();
                    if(!isset($code)){
                        $code = Code::Ok;
                    }',
                'assertions' => [
                    '$code' => 'Code|int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'EnumCaseReconciliation' => [
                'code' => '<?php
                    enum Code: int
                    {
                        case Ok = 0;
                        case Fatal = 1;
                    }

                    function foo(): Code|null
                    {
                        return null;
                    }

                    $code = foo();
                    $code1 = null;
                    $code2 = null;
                    if($code instanceof Code){
                        $code1 = $code;
                    }
                    if(!$code instanceof Code){
                        $code2 = $code;
                    }',
                'assertions' => [
                    '$code1' => 'Code|null',
                    '$code2' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constantAsACaseValueOfABackedEnum' => [
                'code' => '<?php
                    enum Test: string
                    {
                        public const ENUM_VALUE = "forty two";

                        case TheAnswer = self::ENUM_VALUE;
                    }
                    $a = Test::TheAnswer->value;
                ',
                'assertions' => [
                    '$a===' => "'forty two'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'methodInheritanceByInterfaces' => [
                'code' => '<?php
                    interface I extends BackedEnum {}
                    /** @var I $i */
                    $a = $i::cases();
                    $b = $i::from(1);
                    $c = $i::tryFrom(2);
                ',
                'assertions' => [
                    '$a===' => 'non-empty-list<I>',
                    '$b===' => 'I',
                    '$c===' => 'I|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'reconcileCaseWithInterface' => [
                'code' => <<<'PHP'
                    <?php
                    interface I {}
                    enum E implements I { case A; }
                    function f(I $i): void {
                        if ($i === E::A) {
                        } else {
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfBackedEnum' => [
                'code' => <<<'PHP'
                    <?php
                    enum StringEnum: string {
                        case FOO = 'foo';
                        case BAR = 'bar';
                    }

                    enum IntEnum: int {
                        case FOO = 1;
                        case BAR = 2;
                    }

                    /** @var value-of<StringEnum::FOO> $string */
                    $string = '';
                    /** @var value-of<StringEnum::*> $anyString */
                    $anyString = '';

                    /** @var value-of<IntEnum::FOO> $int */
                    $int = 0;
                    /** @var value-of<IntEnum::*> $anyInt */
                    $anyInt = 0;
                    PHP,
                'assertions' => [
                    '$string===' => '\'foo\'',
                    '$anyString===' => '\'bar\'|\'foo\'',
                    '$int===' => '1',
                    '$anyInt===' => '1|2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumAcceptedWhereEveryOneOfItsCasesIs' => [
                'code' => <<<'PHP'
                    <?php
                    enum Status {
                        case Open;
                        case Closed;
                    }

                    /** @param Status::Open|Status::Closed $status */
                    function allCases(Status $status): void {}

                    /** @param Status::Open $status */
                    function onlyOpen(Status $status): void {}

                    function f(Status $any): void {
                        allCases($any);
                        if ($any === Status::Open) {
                            onlyOpen($any);
                        }
                        if ($any !== Status::Closed) {
                            onlyOpen($any);
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumAcceptedWhereEveryOneOfItsCasesAndAStaticOrATemplateIs' => [
                'code' => <<<'PHP'
                    <?php
                    enum Status {
                        case Open;
                        case Closed;
                    }

                    class Repo {
                        /** @return Status::Open|Status::Closed|static */
                        public function pick(Status $s): Status|static {
                            return $s;
                        }
                    }

                    /**
                     * @template T
                     * @param T|Status::Open|Status::Closed $x
                     */
                    function viaTemplate(mixed $x): void {}

                    function f(Status $s): void {
                        viaTemplate($s);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'genericOfAnEnumCaseAcceptedWhereTheEnumIsTheInvariantArgument' => [
                'code' => <<<'PHP'
                    <?php
                    enum Id {
                        case ARRAY;
                        case ITERABLE;
                        case NULL;
                    }

                    /** @template T of Id */
                    final class Builtin {
                        /** @param T $id */
                        public function __construct(private Id $id) {}

                        /** @return T */
                        public function id(): Id {
                            return $this->id;
                        }
                    }

                    final class Generic {}

                    /** @param Builtin<Id> $type */
                    function takesAny(Builtin $type): void {}

                    /** @return Builtin<Id::NULL> */
                    function nullType(): Builtin {
                        return new Builtin(Id::NULL);
                    }

                    takesAny(nullType());

                    /** @template T of Builtin<Id::ARRAY>|Builtin<Id::ITERABLE>|Generic */
                    final class Collection {
                        /** @param T $type */
                        public function __construct(Builtin|Generic $type) {
                            if ($type instanceof Builtin && Id::ARRAY !== $type->id()) {
                                echo $type->id()->name;
                            }
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nameTypeOnKnownCases' => [
                'code' => <<<'PHP'
                    <?php
                    enum Transport: string {
                        case CAR = 'car';
                        case BIKE = 'bike';
                        case BOAT = 'boat';
                    }

                    $val = Transport::from(uniqid());
                    $_name = $val->name;
                    PHP,
                'assertions' => [
                    '$_name===' => "'BIKE'|'BOAT'|'CAR'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nameTypeOnUnknownCases' => [
                'code' => <<<'PHP'
                    <?php
                    enum Transport: string {
                        case CAR = 'car';
                        case BIKE = 'bike';
                        case BOAT = 'boat';
                    }

                    function f(Transport $e): void {
                        $_name = $e->name;
                        /** @psalm-check-type-exact $_name='BIKE'|'BOAT'|'CAR' */;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumValueAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function f(Algo $a): void {
                        if ($a->value === "md5") {
                            return;
                        }
                        $rest = $a->value;
                        /** @psalm-check-type-exact $rest = "sha256"|"sha512" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumNameAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function f(Algo $a): void {
                        if ($a->name === "Md5") {
                            return;
                        }
                        $rest = $a->name;
                        /** @psalm-check-type-exact $rest = "Sha256"|"Sha512" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumValueReadBeforeAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function f(Algo $a): void {
                        echo $a->value;
                        if ($a->value === "md5") {
                            return;
                        }
                        $rest = $a->value;
                        /** @psalm-check-type-exact $rest = "sha256"|"sha512" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intEnumValueAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum Level: int {
                        case Low = 1;
                        case High = 2;
                    }

                    function f(Level $l): void {
                        if ($l->value === 1) {
                            return;
                        }
                        $rest = $l->value;
                        /** @psalm-check-type-exact $rest = 2 */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nameOfAPureEnumAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                        case Clubs;
                    }

                    function f(Suit $s): void {
                        if ($s->name === "Hearts") {
                            return;
                        }
                        $rest = $s->name;
                        /** @psalm-check-type-exact $rest = "Spades"|"Clubs" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nameOfAnEnumWithoutCasesAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum None {}

                    function f(None $n): void {
                        if ($n->name === "A") {
                            return;
                        }
                        $rest = $n->name;
                        /** @psalm-check-type-exact $rest = non-empty-string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAUnionOfEnumsAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    enum Level: int {
                        case Low = 1;
                        case High = 2;
                    }

                    function f(Algo|Level $e): void {
                        if ($e->value === "md5") {
                            return;
                        }
                        $rest = $e->value;
                        /** @psalm-check-type-exact $rest = "sha256"|"sha512"|1|2 */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnEnumOrAnObjectAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    final class Box {
                        public int $value = 0;
                    }

                    function f(Algo|Box $e): void {
                        if ($e->value === "md5") {
                            return;
                        }
                        $rest = $e->value;
                        /** @psalm-check-type-exact $rest = "sha256"|"sha512"|int */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfANullableEnumAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function f(?Algo $a): void {
                        if ($a === null || $a->value === "md5") {
                            return;
                        }
                        $rest = $a->value;
                        /** @psalm-check-type-exact $rest = "sha256"|"sha512" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueAndNameOfSomeCasesAfterAnEarlyReturnOnThem' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function f(Algo $a): void {
                        if ($a === Algo::Sha512) {
                            return;
                        }
                        if ($a->value === "md5" || $a->name === "Md5") {
                            return;
                        }
                        $value = $a->value;
                        $name = $a->name;
                        /** @psalm-check-type-exact $value = "sha256" */;
                        /** @psalm-check-type-exact $name = "Sha256" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumValueAfterAnEarlyReturnUnlessItIsAnother' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function f(Algo $a): void {
                        if (!($a->value !== "md5")) {
                            return;
                        }
                        $rest = $a->value;
                        /** @psalm-check-type-exact $rest = "sha256"|"sha512" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumValueAfterAnEarlyReturnOnInArrayOfIt' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    function f(Algo $a): void {
                        if (in_array($a->value, ["md5", "sha256"], true)) {
                            return;
                        }
                        $rest = $a->value;
                        /** @psalm-check-type-exact $rest = "sha512" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumValueInTheDefaultArmOfAMatchOnIt' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    /** @param "sha256"|"sha512" $s */
                    function takesSha(string $s): string {
                        return $s;
                    }

                    function f(Algo $a): string {
                        return match ($a->value) {
                            "md5" => "",
                            default => takesSha($a->value),
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnEnumTemplateAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    /**
                     * @template T of Algo
                     * @param T $a
                     */
                    function f(Algo $a): void {
                        if ($a->value === "md5") {
                            return;
                        }
                        $rest = $a->value;
                        /** @psalm-check-type-exact $rest = "sha256"|"sha512" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnEnumPropertyAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum Algo: string {
                        case Md5 = "md5";
                        case Sha256 = "sha256";
                        case Sha512 = "sha512";
                    }

                    final class Hasher {
                        public function __construct(private Algo $algo) {}

                        public function set(Algo $algo): void {
                            $this->algo = $algo;
                        }

                        public function run(): void {
                            if ($this->algo->value === "md5") {
                                return;
                            }
                            $rest = $this->algo->value;
                            /** @psalm-check-type-exact $rest = "sha256"|"sha512" */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumPropertyOfAVariableNameAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum Level: int {
                        case Low = 1;
                        case High = 2;
                    }

                    /** @param "value"|"name" $property */
                    function f(Level $l, string $property): void {
                        if ($l->{$property} === 1) {
                            return;
                        }
                        $rest = $l->{$property};
                        /** @psalm-check-type-exact $rest = 2|"Low"|"High" */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'pureMethodOfAnEnumAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;

                        /** @psalm-pure */
                        public function label(): ?string {
                            return null;
                        }
                    }

                    function f(Suit $s): void {
                        if ($s->label() === null) {
                            return;
                        }
                        $rest = $s->label();
                        /** @psalm-check-type-exact $rest = string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valuePropertyOfAClassAfterAnEarlyReturnOnIt' => [
                'code' => '<?php
                    final class Box {
                        public string $value = "";
                    }

                    function f(Box $b): void {
                        if ($b->value === "md5") {
                            return;
                        }
                        $rest = $b->value;
                        /** @psalm-check-type-exact $rest = string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classStringAsBackedEnumValue' => [
                'code' => <<<'PHP'
                    <?php
                    class Foo {}

                    enum FooEnum: string {
                        case Foo = Foo::class;
                    }

                    /**
                     * @param class-string $s
                     */
                    function noop(string $s): string
                    {
                        return $s;
                    }

                    $foo = FooEnum::Foo->value;
                    noop($foo);
                    noop(FooEnum::Foo->value);
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumCaseValueFromClassConstant' => [
                'code' => <<<'PHP'
                    <?php
                    class FooBar {
                        public const FOO = 'foo';
                        public const BAR = 2;
                    }

                    enum FooEnum: string {
                        case FOO = FooBar::FOO;
                    }

                    enum BarEnum: int {
                        case BAR = FooBar::BAR;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'backedEnumCaseValueNestingTooDeep' => [
                'code' => '<?php
                    enum Flags: int {
                        case All = B::N' . str_repeat(' | B::N', 300) . ';
                    }
                    final class B {
                        const N = 1;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'stringBackedEnumCaseValueFromStringGlobalConstant' => [
                'code' => '<?php
                    enum Bar: string
                    {
                        case Foo = \DATE_ATOM;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intBackedEnumCaseValueFromIntGlobalConstant' => [
                'code' => '<?php
                    enum Bar: int
                    {
                        case Foo = \UPLOAD_ERR_OK;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertiesOfWhatAnEnumInterfaceIsIntersectedWith' => [
                'code' => '<?php
                    interface HasLabel extends UnitEnum {}

                    /**
                     * @property-read string $label
                     */
                    interface Magic {
                        public function __get(string $name): mixed;
                    }

                    /**
                     * @param HasLabel&object{foo: int} $l
                     */
                    function viaShape(object $l): int {
                        return $l->foo;
                    }

                    /**
                     * @param HasLabel&object{value: int} $l
                     */
                    function valueViaShape(object $l): int {
                        return $l->value;
                    }

                    function viaMagic(HasLabel&Magic $l): mixed {
                        return $l->label;
                    }

                    function viaMagicOnUnitEnum(Magic&UnitEnum $l): mixed {
                        return $l->label;
                    }

                    /**
                     * @template T of object
                     * @param HasLabel&T $l
                     */
                    function viaTemplate(object $l): mixed {
                        return $l->anything;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnInterfaceExtendingBackedEnumWrittenInAnotherCase' => [
                'code' => '<?php
                    interface Labelled extends backedenum {}

                    function f(Labelled $l): int|string {
                        return $l->value;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidClass'],
                'php_version' => '8.1',
            ],
            'allowPropertiesOnIntersectionsWithEnumInterfaces' => [
                'code' => <<<'PHP'
                    <?php
                    interface I {}

                    interface UE extends UnitEnum {}
                    interface BE extends BackedEnum {}

                    function f(I $i): void {
                        if ($i instanceof BackedEnum) {
                            echo $i->name;
                        }
                        if ($i instanceof UnitEnum) {
                            echo $i->name;
                        }
                        if ($i instanceof UE) {
                            echo $i->name;
                        }
                        if ($i instanceof BE) {
                            echo $i->name;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'allowPropertiesOnIntersectionsWithEnums' => [
                'code' => <<<'PHP'
                    <?php
                    interface I {}

                    enum Suit { case Hearts; }
                    enum Num: int { case One = 1; }

                    /** @param I&Suit $i */
                    function docblock($i): void {
                        $_name = $i->name;
                    }

                    function narrowed(I $i): void {
                        if ($i instanceof Suit) {
                            $_unit_name = $i->name;
                        }
                        if ($i instanceof Num) {
                            $_value = $i->value;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumWithCasesReferencingClassConstantsWhereClassIsDefinedAfterTheEnum' => [
                'code' => <<<'PHP'
                    <?php
                    enum Bar: string {
                        case FOO = Foo::FOO;
                    }
                    class Foo {
                        const FOO = "foo";
                    }
                    $a = Bar::FOO->value;
                PHP,
                'assertions' => [
                    '$a===' => "'foo'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumCaseValueFromDefinedConstant' => [
                'code' => <<<'PHP'
                    <?php
                    define('SOME', 1);
                    enum Foo: int {
                        case ONE = SOME;
                    }
                    $a = Foo::ONE->value;
                PHP,
                'assertions' => [
                    '$a===' => "1",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumCaseValueFromDeclaredConstant' => [
                'code' => <<<'PHP'
                    <?php
                    const SOME = 'some';
                    enum Foo: string {
                        case ONE = SOME;
                    }
                    $a = Foo::ONE->value;
                PHP,
                'assertions' => [
                    '$a===' => "'some'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumCaseValueFromConstantDeclaredAfterTheEnum' => [
                'code' => <<<'PHP'
                    <?php
                    enum Foo: int {
                        case ONE = \SOME;
                    }
                    const SOME = 2;
                    $a = Foo::ONE->value;
                PHP,
                'assertions' => [
                    '$a===' => "2",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumCaseValueFromConstantReferencingAnotherConstant' => [
                'code' => <<<'PHP'
                    <?php
                    const BASE = 3;
                    const SOME = BASE + 1;
                    enum Foo: int {
                        case ONE = SOME;
                    }
                    $a = Foo::ONE->value;
                PHP,
                'assertions' => [
                    '$a===' => "4",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumCaseValueFromNamespacedConstant' => [
                'code' => <<<'PHP'
                    <?php
                    namespace A;
                    const SOME = 5;
                    enum Foo: int {
                        case ONE = SOME;
                    }
                    $a = Foo::ONE->value;
                    PHP,
                'assertions' => [
                    '$a===' => '5',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumCaseValueFromGlobalConstantInNamespace' => [
                'code' => <<<'PHP'
                    <?php
                    namespace {
                        const SOME = 6;
                    }
                    namespace A {
                        enum Foo: int {
                            case ONE = SOME;
                        }
                        $a = Foo::ONE->value;
                    }
                    PHP,
                'assertions' => [
                    '$a===' => '6',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumWithCasesReferencingAnotherEnumCase' => [
                'code' => <<<'PHP'
                    <?php
                    enum Bar: string {
                        case BAR = Foo::FOO->value;
                    }
                    enum Foo: string {
                        case FOO = "foo";
                    }
                    $a = Bar::BAR->value;
                PHP,
                'assertions' => [
                    '$a===' => "'foo'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'debugInfoAllowedOnPhp86' => [
                'code' => '<?php
                    enum Foo {
                        case A;
                        public function __debugInfo(): array { return []; }
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'enumCaseValueFromAnnotatedIntConstant' => [
                'code' => '<?php
                    enum EnumValue: int
                    {
                        /** @var int */
                        public const V_1 = 1;
                        public const V_2 = 2;

                        case FIRST_VALUE = self::V_1;
                        case SECOND_VALUE = self::V_2;
                    }

                    $a = EnumValue::FIRST_VALUE->value;',
                'assertions' => [
                    '$a' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'enumCaseValueFromAnnotatedStringConstant' => [
                'code' => '<?php
                    enum EnumValue: string
                    {
                        /** @var string */
                        public const V_1 = "a";

                        case FIRST_VALUE = self::V_1;
                        case SECOND_VALUE = "b";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitWithTheMethodsOfAnEnum' => [
                'code' => '<?php
                    trait T {
                        /** @return list<never> */
                        public static function cases(): array { return []; }
                        public static function from(int|string $value): self { throw new Exception((string) $value); }
                        public static function tryFrom(int|string $value): ?self { return null; }
                    }

                    enum E: string {
                        use T { cases as traitCases; }

                        case A = "a";
                    }
                    $cases = E::cases();
                    $from = E::from("a");',
                'assertions' => [
                    '$cases===' => 'list{enum(E::A)}',
                    '$from===' => 'enum(E::A)',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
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
            'enumGivenWhereOneOfItsCasesIsExpected' => [
                'code' => '<?php
                    enum Status {
                        case Open;
                        case Closed;
                    }

                    /** @param Status::Open $status */
                    function onlyOpen(Status $status): void {}

                    function f(Status $any): void {
                        onlyOpen($any);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:34 - Argument 1 of onlyOpen expects enum(Status::Open), but parent type Status provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'interfaceGivenWhereAnEnumImplementingItIsExpected' => [
                'code' => '<?php
                    interface HasLabel {}

                    enum Suit implements HasLabel {
                        case Hearts;
                        case Spades;
                    }

                    /** @param Suit $suit */
                    function play(Suit $suit): void {}

                    function f(HasLabel $value): void {
                        play($value);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unitEnumGivenWhereAnEnumIsExpected' => [
                'code' => '<?php
                    interface HasLabel {}

                    enum Suit implements HasLabel {
                        case Hearts;
                        case Spades;
                    }

                    /** @param Suit $suit */
                    function play(Suit $suit): void {}

                    function f(UnitEnum $value): void {
                        play($value);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'interfaceGivenWhereACaseOfAnEnumImplementingItIsExpected' => [
                'code' => '<?php
                    interface HasLabel {}

                    enum Suit implements HasLabel {
                        case Hearts;
                        case Spades;
                    }

                    /** @param Suit::Hearts $suit */
                    function play(Suit $suit): void {}

                    function f(HasLabel $value): void {
                        play($value);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'genericOfOneCaseGivenWhereTheGenericOfTwoCasesIsExpected' => [
                'code' => '<?php
                    enum Id {
                        case Open;
                        case Closed;
                    }

                    /** @template T */
                    final class Cell {
                        /** @param T $v */
                        public function __construct(private mixed $v) {}

                        /** @param T $v */
                        public function set(mixed $v): void {
                            $this->v = $v;
                        }
                    }

                    /** @param Cell<Id::Open|Id::Closed> $c */
                    function wide(Cell $c): void {
                        $c->set(Id::Closed);
                    }

                    /** @param Cell<Id::Open> $c */
                    function narrow(Cell $c): void {
                        wide($c);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'conditionalReturnOnACaseOfAnEnumTheGuideTakes' => [
                'code' => '<?php
                    enum Status {
                        case Open;
                        case Closed;
                    }

                    interface HasCode {
                        /** @return int */
                        public function code(Status $s): array|int;
                    }

                    final class Impl implements HasCode {
                        /** @return ($s is Status::Open ? array : int) */
                        public function code(Status $s): array|int {
                            return $s === Status::Open ? [] : 1;
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
                'error_levels' => ['MissingOverrideAttribute'],
                'php_version' => '8.1',
            ],
            'conditionalReturnOnAClassTheGuideTakesAndTheInterfaceAllows' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    interface Speaks {
                        /** @return int */
                        public function code(Animal $a): array|int;
                    }

                    final class Impl implements Speaks {
                        /** @return ($a is Dog ? array : int) */
                        public function code(Animal $a): array|int {
                            return $a instanceof Dog ? [] : 1;
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch',
                'error_levels' => ['MissingOverrideAttribute'],
                'php_version' => '8.1',
            ],
            'enumAssignedToAPropertyOfOneOfItsCases' => [
                'code' => '<?php
                    enum Status {
                        case Open;
                        case Closed;
                    }

                    final class Ticket {
                        /** @var Status::Open */
                        public Status $status = Status::Open;

                        public function set(Status $any): void {
                            $this->status = $any;
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:45 - $this->status expects \'enum(Status::Open)\',  parent type \'Status\' provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumReturnedWhereOneOfItsCasesIsDeclared' => [
                'code' => '<?php
                    enum Suit: string {
                        case Hearts = "H";
                        case Spades = "S";
                    }

                    /** @return Suit::Hearts */
                    function hearts(Suit $s): Suit {
                        return $s;
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32 - The type \'Suit\' is more general than the declared return type \'enum(Suit::Hearts)\' for hearts',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumCaseWithInvokeOfAnotherSignatureIsNotThatCallable' => [
                'code' => '<?php
                    /**
                     * @param callable(): int $operation
                     */
                    function apply(callable $operation): int {
                        return $operation();
                    }

                    enum Operation {
                        case Name;

                        public function __invoke(): string {
                            return "x";
                        }
                    }

                    apply(Operation::Name);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:27 - Argument 1 of apply expects callable[impure]():int, but callable[impure]():string provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumCaseValueCircularWithAClassConstant' => [
                'code' => '<?php
                    enum Level: int {
                        case Low = Limits::MIN + 1;
                    }

                    final class Limits {
                        public const MIN = Level::Low->value;
                    }

                    function read(): int {
                        return Level::Low->value;
                    }',
                'error_message' => 'CircularReference - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:25 - Enum case Level::Low contains a circular reference',
                'error_levels' => ['MixedReturnStatement'],
                'php_version' => '8.2',
            ],
            'valueOfAnEnumWithACaseInACircularReferenceIsMixed' => [
                'code' => '<?php
                    enum Level: int {
                        case Low = Limits::MIN + 1;
                    }

                    final class Limits {
                        public const MIN = Level::Low->value;
                    }

                    /** @param value-of<Level> $v */
                    function takesValue(int $v): void {}',
                'error_message' => 'CircularReference - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:25 - Enum case Level::Low contains a circular reference',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'valueOfAnEnumWithACaseOfAnUndefinedConstantIsMixed' => [
                'code' => '<?php
                    enum E: int {
                        case A = NOPE + 1;
                    }

                    /** @param value-of<E> $v */
                    function takesValue(int $v): void {}

                    /** @param value-of<E::A> $v */
                    function takesCase(int $v): void {}',
                'error_message' => 'InvalidEnumCaseValue - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:25 - Case of a backed enum should have either string or int value',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'enumCaseValueOfALaterConstantInANonBackedEnumIsInvalid' => [
                'code' => <<<'PHP'
                    <?php
                    enum Version {
                        case Current = Later::VERSION;
                    }
                    final class Later {
                        const VERSION = PHP_VERSION_ID;
                    }
                    PHP,
                'error_message' => 'InvalidEnumCaseValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:5 - Case of a non-backed enum should not have a value',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'enumCaseValueOfAnIntTypeInANonBackedEnumIsInvalid' => [
                'code' => <<<'PHP'
                    <?php
                    enum Version {
                        case Current = PHP_VERSION_ID;
                    }
                    PHP,
                'error_message' => 'InvalidEnumCaseValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:5 - Case of a non-backed enum should not have a value',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'enumCaseValueOfAStringTypeInANonBackedEnumIsInvalid' => [
                'code' => <<<'PHP'
                    <?php
                    enum Os {
                        case Name = PHP_OS;
                    }
                    PHP,
                'error_message' => 'InvalidEnumCaseValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:5 - Case of a non-backed enum should not have a value',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'enumCaseValueOfALaterConstantWithANonLiteralTypeOtherThanTheBackingType' => [
                'code' => '<?php
                    enum Version: string {
                        case Current = Later::VERSION;
                    }
                    final class Later {
                        const VERSION = PHP_VERSION_ID;
                    }',
                'error_message' => 'Enum case value type should be string',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'enumCaseValueOfAStringTypeInAnIntEnumIsInvalid' => [
                'code' => <<<'PHP'
                    <?php
                    enum Os: int {
                        case Name = PHP_OS;
                    }
                    PHP,
                'error_message' => 'InvalidEnumCaseValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:5 - Enum case value type should be int',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'enumCaseValueOfAnIntTypeInAStringEnumIsInvalid' => [
                'code' => <<<'PHP'
                    <?php
                    enum Version: string {
                        case Current = PHP_VERSION_ID;
                    }
                    PHP,
                'error_message' => 'InvalidEnumCaseValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:5 - Enum case value type should be string',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'enumCaseValueFromABoolConstantIsInvalid' => [
                'code' => <<<'PHP'
                    <?php
                    const IS_ON = true;

                    enum Flag: string {
                        case On = IS_ON;
                    }
                    PHP,
                'error_message' => 'InvalidEnumCaseValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:5 - Case of a backed enum should have either string or int value',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumCaseValueFromAFloatConstantIsInvalid' => [
                'code' => <<<'PHP'
                    <?php
                    const RATIO = 1.5;

                    enum Flag: string {
                        case On = RATIO;
                    }
                    PHP,
                'error_message' => 'InvalidEnumCaseValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:5 - Case of a backed enum should have either string or int value',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumCaseValueFromAnUndefinedConstantIsInvalid' => [
                'code' => <<<'PHP'
                    <?php
                    

                    enum Flag: string {
                        case On = NOT_DEFINED;
                    }
                    PHP,
                'error_message' => 'InvalidEnumCaseValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:5 - Case of a backed enum should have either string or int value',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodOfABackedEnumIsUnknownOnAnEnumString' => [
                'code' => '<?php
                    /** @param enum-string $string */
                    function fromValue(string $string): void {
                        $string::from(1);
                    }',
                'error_message' => 'MixedMethodCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'tryFromWithValueOfTemplate' => [
                'code' => '<?php
                    enum Suit: string {
                        case Hearts = "h";
                        case Spades = "s";
                    }

                    /**
                     * @template T of Suit
                     */
                    final class Box {
                        /** @var value-of<T> */
                        public $value = "h";

                        public function get(): void {
                            /** @psalm-trace $suit */
                            $suit = Suit::tryFrom($this->value);
                        }
                    }
                ',
                'error_message' => 'Trace - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:29 - $suit: Suit|null',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'fromWithValueOfTemplate' => [
                'code' => '<?php
                    enum Suit: string {
                        case Hearts = "h";
                        case Spades = "s";
                    }

                    /**
                     * @template T of Suit
                     */
                    final class Box {
                        /** @var value-of<T> */
                        public $value = "h";

                        public function get(): void {
                            /** @psalm-trace $suit */
                            $suit = Suit::from($this->value);
                        }
                    }
                ',
                'error_message' => 'Trace - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:29 - $suit: Suit',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'valueOfAConstantOfAnEnumRejectsAnotherValue' => [
                'code' => '<?php
                    enum Level: int {
                        case Low = 1;

                        const NAMES = [1 => "low"];

                        /** @return value-of<self::NAMES> */
                        public function getName(): string {
                            return "high";
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumValueIsNot' => [
                'code' => '<?php
                    enum Suit: string {
                        case Hearts = "h";
                        case Diamonds = "d";
                        case Clubs = "c";
                        case Spades = "s";
                    }

                    if (Suit::Hearts->value === "a") {}',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnInterfaceExtendingOnlyUnitEnum' => [
                'code' => '<?php
                    interface HasLabel extends UnitEnum {}

                    enum Pure implements HasLabel {
                        case A;
                    }

                    function viaInterface(HasLabel $l): int|string {
                        return $l->value;
                    }',
                'error_message' => 'UndefinedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:32 - Instance property HasLabel::$value is not defined',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnEnumInterfaceIntersectedWithAnInterfaceWithoutIt' => [
                'code' => '<?php
                    interface HasLabel extends UnitEnum {}

                    interface Labelled {}

                    function viaIntersection(HasLabel&Labelled $l): int|string {
                        return $l->value;
                    }',
                'error_message' => 'UndefinedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Instance property HasLabel::$value is not defined',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'valueOfUnitEnum' => [
                'code' => '<?php
                    function f(UnitEnum $u): mixed {
                        return $u->value;
                    }',
                'error_message' => 'UndefinedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Instance property UnitEnum::$value is not defined',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'otherPropertyOfAnEnumInterface' => [
                'code' => '<?php
                    interface HasLabel extends UnitEnum {}

                    function f(HasLabel $l): mixed {
                        return $l->label;
                    }',
                'error_message' => 'UndefinedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32 - Instance property HasLabel::$label is not defined',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnEnumInterfaceIntersectedWithAnInterfaceWithoutItListedFirst' => [
                'code' => '<?php
                    interface HasLabel extends UnitEnum {}

                    interface Labelled {}

                    function viaIntersection(Labelled&HasLabel $l): int|string {
                        return $l->value;
                    }',
                'error_message' => 'UndefinedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Instance property HasLabel::$value is not defined',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'valueOfAnEnumInterfaceIntersectedWithACallable' => [
                'code' => '<?php
                    interface HasLabel extends UnitEnum {}

                    /**
                     * @param HasLabel&callable():void $l
                     */
                    function viaCallable(object $l): mixed {
                        return $l->value;
                    }',
                'error_message' => 'UndefinedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32 - Instance property HasLabel::$value is not defined',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumValueNotBacked' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Diamonds;
                        case Clubs;
                        case Spades;
                    }

                    echo Suit::Hearts->value;',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'valueOfAPureEnumInAnEarlyReturn' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                        case Clubs;
                    }

                    function f(Suit $s): void {
                        if ($s->value === "hearts") {
                            return;
                        }
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'undefinedPropertyOnIntersectionWithEnum' => [
                'code' => '<?php
                    interface I {}
                    enum Suit { case Hearts; }

                    function f(I $i): void {
                        if ($i instanceof Suit) {
                            $_value = $i->value;
                        }
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'badSuit' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Diamonds;
                        case Clubs;
                        case Spades;
                    }

                    function foo(Suit $s): void {
                        if ($s === Suit::Clu) {}
                    }',
                'error_message' => 'UndefinedConstant',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'cantCompareToSuitTwice' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Diamonds;
                        case Clubs;
                        case Spades;
                    }

                    function foo(Suit $s): void {
                        if ($s === Suit::Clubs)  {
                            if ($s === Suit::Clubs) {
                                echo "bad";
                            }
                        }
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'insufficientMatches' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Diamonds;
                        case Clubs;
                        case Spades;

                        public function color(): string {
                            return match($this) {
                                Suit::Hearts, Suit::Diamonds => "Red",
                                Suit::Clubs => "Black",
                            };
                        }
                    }',
                'error_message' => 'UnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'insufficientMatchesForBackedEnumFromOfAValueOfEveryCase' => [
                'code' => '<?php
                    enum Status: int {
                        case Open = 1;
                        case Closed = 2;
                        case Busted = 3;
                    }

                    echo match (Status::from(rand(1, 10))) {
                        Status::Open => "open",
                        Status::Closed => "closed",
                    };',
                'error_message' => 'UnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'backedEnumFromOfAValueOfEveryCaseIsCoercedToFewerCases' => [
                'code' => '<?php
                    enum Status: int {
                        case Open = 1;
                        case Closed = 2;
                        case Busted = 3;
                    }

                    /** @param Status::Open|Status::Closed $status */
                    function close(Status $status): void {}

                    close(Status::from(rand(1, 10)));',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'insufficientMatchesForCases' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Diamonds;
                        case Clubs;
                        case Spades;
                    }

                    foreach (Suit::cases() as $case) {
                        echo match($case) {
                            Suit::Hearts, Suit::Diamonds => "Red",
                            Suit::Clubs => "Black",
                        };
                    }',
                'error_message' => 'UnhandledMatchCondition',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invalidBackingType' => [
                'code' => '<?php
                    enum Status: array {}
                ',
                'error_message' => 'InvalidEnumBackingType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invalidCaseTypeForBackedEnum' => [
                'code' => '<?php
                    enum Status: int {
                        case Open = [];
                    }
                ',
                'error_message' => 'InvalidEnumCaseValue',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'duplicateValues' => [
                'code' => '<?php
                    enum Status: string
                    {
                        case Foo = "foo";
                        case Bar = "bar";
                        case Baz = "bar";
                    }
                ',
                'error_message' => 'DuplicateEnumCaseValue',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'duplicateCases' => [
                'code' => '<?php
                    enum Status
                    {
                        case Foo;
                        case Foo;
                    }
                ',
                'error_message' => 'DuplicateEnumCase',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'caseWithAValueOfANonBackedEnum' => [
                'code' => '<?php
                    enum Status
                    {
                        case Foo = 1;
                    }
                ',
                'error_message' => 'InvalidEnumCaseValue',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'caseWithoutAValueOfABackedEnum' => [
                'code' => '<?php
                    enum Status: int
                    {
                        case Foo;
                    }
                ',
                'error_message' => 'InvalidEnumCaseValue',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'caseTypeMismatch' => [
                'code' => '<?php
                    enum Status: int
                    {
                        case Foo = "one";
                    }
                ',
                'error_message' => 'InvalidEnumCaseValue',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'propsOnEnum' => [
                'code' => '<?php
                    enum Status {
                        public $prop;
                    }
                ',
                'error_message' => 'NoEnumProperties',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumInstantiation' => [
                'code' => '<?php
                    enum Status {}
                    new Status;
                ',
                'error_message' => 'UndefinedClass',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumsAsAttributes' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_CLASS)]
                    enum Status { }
                    ',
                'error_message' => 'InvalidAttribute',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'deprecatedAttribute' => [
                'code' => '<?php
                    enum Foo {
                        case A;

                        #[Psalm\Deprecated]
                        case B;
                    }

                    Foo::B;
                    ',
                'error_message' => 'DeprecatedConstant',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unknownPsalmTagOnCase' => [
                'code' => '<?php
                    enum Foo {
                        /** @psalm-supress DeprecatedConstant */
                        case A;
                    }
                    ',
                'error_message' => 'InvalidDocblock',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'forbiddenMethod' => [
                'code' => '<?php
                    enum Foo {
                        case A;
                        public function __get() {}
                    }
                ',
                'error_message' => 'InvalidEnumMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'debugInfoForbiddenOnPhp85' => [
                'code' => '<?php
                    enum Foo {
                        case A;
                        public function __debugInfo(): array { return []; }
                    }
                ',
                'error_message' => 'InvalidEnumMethod',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'forbiddenMethodOnPhp86' => [
                'code' => '<?php
                    enum Foo {
                        case A;
                        public function __get() {}
                    }
                ',
                'error_message' => 'InvalidEnumMethod',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'forbiddenUnitEnumImplementation' => [
                'code' => '<?php
                    class Foo implements UnitEnum {
                        /** @psalm-pure */
                        public static function cases(): array
                        {
                            return [];
                        }
                    }
                ',
                'error_message' => 'InvalidInterfaceImplementation',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'forbiddenBackedEnumImplementation' => [
                'code' => '<?php
                    class Foo implements BackedEnum {
                        /** @psalm-pure */
                        public static function cases(): array
                        {
                            return [];
                        }

                        /** @psalm-pure */
                        public static function from(int|string $value): static
                        {
                            throw new Exception;
                        }

                        /** @psalm-pure */
                        public static function tryFrom(int|string $value): ?static
                        {
                            return null;
                        }
                    }
                ',
                'error_message' => 'InvalidInterfaceImplementation',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'forbiddenUnitEnumCasesMethod' => [
                'code' => '<?php
                    enum Foo {
                        case A;
                        public static function cases(): array
                        {
                            return [];
                        }
                    }
                ',
                'error_message' => 'InvalidEnumMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'forbiddenBackedEnumCasesMethod' => [
                'code' => '<?php
                    enum Status: string {
                        case Open = "open";
                        public static function cases(): array
                        {
                            return [];
                        }
                    }
                ',
                'error_message' => 'InvalidEnumMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'forbiddenBackedEnumFromMethod' => [
                'code' => '<?php
                    enum Status: string {
                        case Open = "open";
                        public static function from(string $value): self
                        {
                            throw new Exception;
                        }
                    }
                ',
                'error_message' => 'InvalidEnumMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'forbiddenBackedEnumTryFromMethod' => [
                'code' => '<?php
                    enum Status: string {
                        case Open = "open";
                        public static function tryFrom(string $value): ?self
                        {
                            return null;
                        }
                    }
                ',
                'error_message' => 'InvalidEnumMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'functionCallWithInvalidCase' => [
                'code' => '<?php
                    enum Status {
                        case Open;
                        case Closed;
                    }

                    /** @param Status::Open $status */
                    function foo(Status $status): void {}

                    foo(Status::Closed);
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'issue-7814-1' => [
                'code' => '<?php
                    enum State
                    {
                        case A;
                        case B;
                        case C;
                    }

                    /**
                     * @param State::A|State::B $_
                     */
                    function test(State $_): void {}

                    test(State::C);
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'issue-7814-2' => [
                'code' => '<?php
                    enum State
                    {
                        case A;
                        case B;
                        case C;
                    }

                    /**
                     * @template T of State
                     */
                    final class WithState
                    {
                        /**
                         * @param T $s
                         */
                        public function __construct(
                            public readonly State $s,
                        ) {}
                    }

                    /**
                     * @param WithState<State::A> $_
                     */
                    function withA(WithState $_): void {}

                    // Should be issue here. But nothing
                    // Argument 1 of withA expects WithState<enum(State::A)>, WithState<enum(State::C)> provided
                    withA(new WithState(State::C));
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'backedEnumDoesNotPassNativeType' => [
                'code' => '<?php
                    enum State: string
                    {
                        case A = "A";
                        case B = "B";
                        case C = "C";
                    }
                    function f(string $state): void {}
                    f(State::A);
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'stringBackedEnumCaseValueFromClassConstant' => [
                'code' => '<?php
                    class Foo {
                        const FOO = 1;
                    }

                    enum Bar: string
                    {
                        case Foo = Foo::FOO;
                    }
                ',
                'error_message' => 'InvalidEnumCaseValue',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'intBackedEnumCaseValueFromClassConstant' => [
                'code' => '<?php
                    class Foo {
                        const FOO = "foo";
                    }

                    enum Bar: int
                    {
                        case Foo = Foo::FOO;
                    }
                ',
                'error_message' => 'InvalidEnumCaseValue',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invalidStringBackedEnumCaseValueFromStringGlobalConstant' => [
                'code' => '<?php
                    enum Bar: string
                    {
                        case Foo = \PHP_VERSION_ID;
                    }
                ',
                'error_message' => 'InvalidEnumCaseValue',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invalidIntBackedEnumCaseValueFromIntGlobalConstant' => [
                'code' => '<?php
                    enum Bar: int
                    {
                        case Foo = \PHP_BINARY;
                    }
                ',
                'error_message' => 'InvalidEnumCaseValue',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invalidStringBackedEnumCaseValueFromIntGlobalConstant' => [
                'code' => '<?php
                    enum Bar: string
                    {
                        case Foo = \PHP_VERSION_ID;
                    }
                ',
                'error_message' => 'InvalidEnumCaseValue',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invalidIntBackedEnumCaseValueFromStringGlobalConstant' => [
                'code' => '<?php
                    enum Bar: int
                    {
                        case Foo = \PHP_BINARY;
                    }
                ',
                'error_message' => 'InvalidEnumCaseValue',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumCaseValueFromAFloatConstantAnnotatedAsFloat' => [
                'code' => '<?php
                    enum EnumValue: int
                    {
                        /** @var float */
                        public const V_1 = 1.5;

                        case FIRST_VALUE = self::V_1;
                    }',
                'error_message' => 'InvalidEnumCaseValue',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumCaseValueFromAnAnnotatedConstantOfAnotherType' => [
                'code' => '<?php
                    enum EnumValue: int
                    {
                        /** @var string */
                        public const V_1 = "a";

                        case FIRST_VALUE = self::V_1;
                    }',
                'error_message' => 'InvalidEnumCaseValue - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:7:25 - Enum case value type should be int',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'enumDeclaredAfterAReturn' => [
                'code' => '<?php
                    if (rand(0, 1)) {
                        return;

                        enum E {
                            case A;

                            public function f(): int {
                                return "a";
                            }
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
        ];
    }
}
