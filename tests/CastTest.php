<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_filter;
use function array_map;
use function array_values;
use function implode;
use function range;
use function sort;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;
use const SORT_STRING;

final class CastTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @param list<int> $values
     * @psalm-pure
     */
    private static function sortedLiteralUnion(array $values, string $prefix, string $suffix): string
    {
        $literals = array_map(static fn(int $value): string => $prefix . $value . $suffix, $values);
        sort($literals, SORT_STRING);

        return implode('|', $literals);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        yield 'templateBoundedByAClassAndIntersectedWithStringableCastsToString' => [
            'code' => '<?php
                interface Foo {}

                /**
                 * @template T as Foo
                 * @param T&Stringable $n
                 */
                function cast($n): string {
                    return (string) $n;
                }',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'templateBoundedByObjectAndIntersectedWithStringableCastsToString' => [
            'code' => '<?php
                /**
                 * @template T as object
                 * @param T&Stringable $n
                 */
                function cast($n): string {
                    return (string) $n;
                }',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'boolCastIsTheDoubleNegation' => [
            'code' => '<?php
                /** @return array<string, int> */
                function getInts(): array {
                    return [];
                }

                $truthy = new stdClass();
                $falsy = [];
                $either = getInts();

                $a = (bool) $truthy;
                $b = !!$truthy;
                $c = (bool) $falsy;
                $d = !!$falsy;
                $e = (bool) $either;
                $f = !!$either;',
            'assertions' => [
                '$a===' => 'true',
                '$b===' => 'true',
                '$c===' => 'false',
                '$d===' => 'false',
                '$e===' => 'bool',
                '$f===' => 'bool',
            ],
        ];

        yield 'boolCastOfAnObjectThatIsFalseWhenItIsZero' => [
            'code' => '<?php
                $number = new \BcMath\Number("0");

                $a = (bool) $number;
                $b = boolval($number);
                $c = !$number;
                $d = empty($number);',
            'assertions' => [
                '$a===' => 'bool',
                '$b===' => 'bool',
                '$c===' => 'bool',
                '$d===' => 'bool',
            ],
            'ignored_issues' => [],
            'php_version' => '8.4',
        ];

        yield 'intCastOfStringNotRepresentableAsInt' => [
            'code' => '<?php
                $a = (int) "1e999";
                $b = (int) "9223372036854775807";
                $c = (int) "1e3";
                $d = (float) "1e999";',
            'assertions' => [
                '$a===' => 'int',
                '$b===' => '9223372036854775807',
                '$c===' => '1000',
                '$d===' => 'float(INF)',
            ],
        ];

        yield 'curlHandleToInt' => [
            'code' => '<?php
                function id(CurlHandle $handle): int {
                    return (int) $handle;
                }',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'curlMultiHandleToInt' => [
            'code' => '<?php
                $id = (int) curl_multi_init();',
            'assertions' => [
                '$id===' => 'int',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'arithmeticOnDigitStringOutsideIntRangeIsFloat' => [
            'code' => '<?php
                $a = "99999999999999999999" + 1;
                $b = "9223372036854775807" - 1;',
            'assertions' => [
                '$a===' => 'float(1.0E+20)',
                '$b===' => '9223372036854775806',
            ],
        ];

        yield 'castOfAnIntersectionToStringIsWhatTheNarrowestToStringReturns' => [
            'code' => '<?php
                interface PlainString {
                    public function __toString(): string;
                }

                interface NumericString {
                    /** @return numeric-string */
                    public function __toString(): string;
                }

                /** @var PlainString&NumericString $a */
                $a = null;
                $fromPlainFirst = (string) $a;

                /** @var NumericString&PlainString $b */
                $b = null;
                $fromNumericFirst = (string) $b;',
            'assertions' => [
                '$fromPlainFirst===' => 'numeric-string',
                '$fromNumericFirst===' => 'numeric-string',
            ],
        ];

        yield 'castOfFloatLiteralsToIntOnlyFoldsThoseInTheRangeOfAnInt' => [
            'code' => '<?php
                $tooBig = (int) 1e30;
                $notANumber = (int) NAN;
                $infinite = (int) INF;
                $negativelyInfinite = (int) -INF;
                $fraction = (int) 3.7;
                $lowest = (int) -9.2233720368547758E+18;
                $past = (int) 9.2233720368547758E+18;',
            'assertions' => [
                '$tooBig===' => 'int',
                '$notANumber===' => 'int',
                '$infinite===' => 'int',
                '$negativelyInfinite===' => 'int',
                '$fraction===' => '3',
                '$lowest===' => '-9223372036854775808',
                '$past===' => 'int',
            ],
        ];

        yield 'castOfFloatConstantsToIntOnlyFoldsThoseInTheRangeOfAnInt' => [
            'code' => '<?php
                const GLOBAL_BIG = 1.0e30;
                const GLOBAL_NAN = NAN;

                class A {
                    public const BIG = 1.0e30;
                    public const NEGATIVELY_BIG = -1.0e30;
                    public const NOT_A_NUMBER = NAN;
                    public const INFINITE = INF;
                    public const NEGATIVELY_INFINITE = -INF;
                    public const FRACTION = 3.7;
                }

                $globalBig = (int) GLOBAL_BIG;
                $globalNotANumber = (int) GLOBAL_NAN;
                $big = (int) A::BIG;
                $negativelyBig = (int) A::NEGATIVELY_BIG;
                $notANumber = (int) A::NOT_A_NUMBER;
                $infinite = (int) A::INFINITE;
                $negativelyInfinite = (int) A::NEGATIVELY_INFINITE;
                $fraction = (int) A::FRACTION;
                $negativelyBigLiteral = (int) -1e30;',
            'assertions' => [
                '$globalBig===' => 'int',
                '$globalNotANumber===' => 'int',
                '$big===' => 'int',
                '$negativelyBig===' => 'int',
                '$notANumber===' => 'int',
                '$infinite===' => 'int',
                '$negativelyInfinite===' => 'int',
                '$fraction===' => '3',
                '$negativelyBigLiteral===' => 'int',
            ],
        ];

        yield 'notANumberIsCoercedToTheStringNAN' => [
            'code' => '<?php
                const GLOBAL_NAN = NAN;

                class A {
                    public const NOT_A_NUMBER = NAN;
                }

                $n = NAN;
                $interpolated = "$n";
                $interpolatedInBraces = "{$n}!";
                $cast = (string) NAN;
                $strval = strval(NAN);
                $globalCast = (string) GLOBAL_NAN;
                $constCast = (string) A::NOT_A_NUMBER;
                $constant = A::NOT_A_NUMBER;
                $constInterpolated = "$constant";',
            'assertions' => [
                '$interpolated===' => "'NAN'",
                '$interpolatedInBraces===' => "'NAN!'",
                '$cast===' => "'NAN'",
                '$strval===' => "'NAN'",
                '$globalCast===' => "'NAN'",
                '$constCast===' => "'NAN'",
                '$constInterpolated===' => "'NAN'",
            ],
        ];

        yield 'notANumberIsConcatenatedAsTheStringNAN' => [
            'code' => '<?php
                const GLOBAL_NAN = NAN;

                class A {
                    public const NOT_A_NUMBER = NAN;
                }

                class B {
                    public const SUFFIXED = A::NOT_A_NUMBER . "!";
                    public const PREFIXED = "n=" . A::NOT_A_NUMBER;
                }

                $left = NAN . "";
                $right = "n=" . NAN;
                $global = GLOBAL_NAN . "!";
                $const = "n=" . A::NOT_A_NUMBER;
                $suffixed = B::SUFFIXED;
                $prefixed = B::PREFIXED;',
            'assertions' => [
                '$left===' => "'NAN'",
                '$right===' => "'n=NAN'",
                '$global===' => "'NAN!'",
                '$const===' => "'n=NAN'",
                '$suffixed===' => "'NAN!'",
                '$prefixed===' => "'n=NAN'",
            ],
            'ignored_issues' => ['InvalidOperand'],
        ];

        yield 'infiniteAndHugeFloatsAreCoercedToStrings' => [
            'code' => '<?php
                const GLOBAL_BIG = 1.0e30;

                class A {
                    public const BIG = 1.0e30;
                    public const INFINITE = INF;
                }

                $n = -INF;
                $infinite = (string) INF;
                $negativelyInfinite = (string) -INF;
                $big = (string) 1e30;
                $negativelyBig = (string) -1e30;
                $interpolated = "$n";
                $globalBig = (string) GLOBAL_BIG;
                $constBig = (string) A::BIG;
                $constInfinite = (string) A::INFINITE;
                $strval = strval(1e30);',
            'assertions' => [
                '$infinite===' => "'INF'",
                '$negativelyInfinite===' => "'-INF'",
                '$big===' => "'1.0E+30'",
                '$negativelyBig===' => "'-1.0E+30'",
                '$interpolated===' => "'-INF'",
                '$globalBig===' => "'1.0E+30'",
                '$constBig===' => "'1.0E+30'",
                '$constInfinite===' => "'INF'",
                '$strval===' => "'1.0E+30'",
            ],
        ];

        yield 'strvalAndInterpolationConvertLikeAStringCast' => [
            'code' => '<?php
                /**
                 * @param int<0, 2> $range
                 * @param non-empty-lowercase-string $lower
                 */
                function f(int $int, ?int $nullable, bool $bool, int $range, string $lower): void {
                    $cast = (string) $int;
                    $strval = strval($int);
                    $interpolated = "$int";
                    /** @psalm-check-type-exact $cast = decimal-int-string */
                    /** @psalm-check-type-exact $strval = decimal-int-string */
                    /** @psalm-check-type-exact $interpolated = decimal-int-string */
                    $nullable_strval = strval($nullable);
                    $nullable_interpolated = "{$nullable}";
                    /** @psalm-check-type-exact $nullable_strval = \'\'|decimal-int-string */
                    /** @psalm-check-type-exact $nullable_interpolated = \'\'|decimal-int-string */
                    $bool_strval = strval($bool);
                    /** @psalm-check-type-exact $bool_strval = \'\'|\'1\' */
                    $range_strval = strval($range);
                    $range_interpolated = "$range";
                    /** @psalm-check-type-exact $range_strval = \'0\'|\'1\'|\'2\' */
                    /** @psalm-check-type-exact $range_interpolated = \'0\'|\'1\'|\'2\' */
                    $lower_strval = strval($lower);
                    $lower_interpolated = "$lower";
                    /** @psalm-check-type-exact $lower_strval = non-empty-lowercase-string */
                    /** @psalm-check-type-exact $lower_interpolated = non-empty-lowercase-string */
                    $five = strval(5);
                    /** @psalm-check-type-exact $five = \'5\' */
                    $concatenated = "id $int";
                    /** @psalm-check-type-exact $concatenated = lowercase-string&non-falsy-string */
                }
            ',
        ];
        yield 'settypeConvertsLikeTheCastOfTheSameName' => [
            'code' => '<?php
                function port(string $value): int {
                    settype($value, \'int\');

                    return $value;
                }

                /** @return array<array-key, mixed> */
                function rows(mixed $raw): array {
                    settype($raw, \'array\');

                    return $raw;
                }

                function scalars(string $int, string $integer, string $float, string $double, int $string): void {
                    settype($int, "int");
                    settype($integer, "integer");
                    settype($float, "float");
                    settype($double, "double");
                    settype($string, "string");
                    /** @psalm-check-type-exact $int = int */
                    /** @psalm-check-type-exact $integer = int */
                    /** @psalm-check-type-exact $float = float */
                    /** @psalm-check-type-exact $double = float */
                    /** @psalm-check-type-exact $string = decimal-int-string */
                }

                function others(string $bool, string $boolean, string $array, ?array $object, string $null): void {
                    settype($bool, "bool");
                    settype($boolean, "boolean");
                    settype($array, "array");
                    settype($object, "object");
                    settype($null, "null");
                    /** @psalm-check-type-exact $bool = bool */
                    /** @psalm-check-type-exact $boolean = bool */
                    /** @psalm-check-type-exact $array = list{string} */
                    /** @psalm-check-type-exact $object = stdClass */
                    /** @psalm-check-type-exact $null = null */
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'settypeTakesNamesInAnyCaseNamedArgumentsAndConstants' => [
            'code' => '<?php
                const TARGET = "int";

                function f(string $upper, string $function, string $named, string $constant): void {
                    settype($upper, "INT");
                    setType($function, "int");
                    settype(type: "int", var: $named);
                    settype($constant, TARGET);
                    /** @psalm-check-type-exact $upper = int */
                    /** @psalm-check-type-exact $function = int */
                    /** @psalm-check-type-exact $named = int */
                    /** @psalm-check-type-exact $constant = int */
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'settypeToATypeThatIsNotKnownIsMixed' => [
            'code' => '<?php
                /** @param "int"|"string" $either */
                function f(string $a, string $b, string $c, string $type, string $either): void {
                    settype($a, $type);
                    settype($b, $either);
                    settype($c, "resource");
                    /** @psalm-check-type-exact $a = mixed */
                    /** @psalm-check-type-exact $b = mixed */
                    /** @psalm-check-type-exact $c = mixed */
                }
            ',
        ];
        yield 'settypeConvertsItemsPropertiesReferencesAndPossiblyUndefinedVariables' => [
            'code' => '<?php
                final class Request {
                    /** @var int|string */
                    public $port = "80";
                }

                /** @param array{port: string, host: string} $row */
                function f(array $row, Request $request, string $value): int {
                    settype($row["port"], "int");
                    /** @psalm-check-type-exact $row = array{host: string, port: int} */

                    settype($request->port, "int");
                    /** @psalm-check-type-exact $request->port = int */

                    $reference = &$value;
                    settype($reference, "int");
                    /** @psalm-check-type-exact $value = int */

                    if (rand(0, 1)) {
                        $count = "5";
                    }
                    settype($count, "int");

                    return $count;
                }
            ',
        ];
        yield 'settypeInAConditionAndInALoop' => [
            'code' => '<?php
                /**
                 * @param list<string> $values
                 * @return list<int>
                 */
                function f(array $values, string $first): array {
                    $ints = [];
                    if (settype($first, "int")) {
                        $ints[] = $first;
                    }

                    foreach ($values as $value) {
                        settype($value, "int");
                        $ints[] = $value;
                    }

                    return $ints;
                }
            ',
        ];
        yield 'settypeConvertsWhatIsKnownAboutTheValue' => [
            'code' => '<?php
                function f(string $value): void {
                    if ($value === "5") {
                        settype($value, "int");
                        /** @psalm-check-type-exact $value = 5 */
                    }
                }
            ',
        ];
        yield 'settypeLeavesTheVariableUsed' => [
            'code' => '<?php
                function f(): int {
                    $value = file_get_contents("port");
                    settype($value, "int");

                    return $value;
                }
            ',
        ];
        yield 'closureCastToArrayIsAListOfTheClosure' => [
            'code' => '<?php
                /**
                 * @param Closure(string): void|non-empty-list<Closure(string): void> $writers
                 */
                function write_to(mixed $writers, string $message): void {
                    $writers = (array) $writers;
                    $writers[0]($message);
                }

                $closure = static fn(): int => 1;
                $cast = (array) $closure;
            ',
            'assertions' => [
                '$cast===' => 'list{Closure[pure]():1}',
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'floatIsCastToANonNumericStringWhenInfiniteOrNotANumber' => [
            'code' => '<?php
                /** @param numeric $numeric */
                function f(float $float, $numeric): void {
                    $cast = (string) $float;
                    $strval = strval($float);
                    $interpolated = "$float";
                    $numeric_strval = strval($numeric);
                    $literal = strval(1.5);
                    /** @psalm-check-type-exact $cast = non-empty-string */
                    /** @psalm-check-type-exact $strval = non-empty-string */
                    /** @psalm-check-type-exact $interpolated = non-empty-string */
                    /** @psalm-check-type-exact $numeric_strval = non-empty-string */
                    /** @psalm-check-type-exact $literal = \'1.5\' */
                }

                f(INF, NAN);
            ',
        ];
        yield 'strvalOfAnObjectIsWhatItsToStringReturns' => [
            'code' => '<?php
                final class Name {
                    /** @return lowercase-string */
                    public function __toString(): string {
                        return "name";
                    }
                }

                function f(Name $name): void {
                    $cast = (string) $name;
                    $strval = strval($name);
                    /** @psalm-check-type-exact $cast = lowercase-string */
                    /** @psalm-check-type-exact $strval = lowercase-string */
                }
            ',
        ];
        yield 'voidCastDiscardsValueWithoutError' => [
            'code' => '<?php
                $x = strlen("hello");
                (void) $x;
                (void) strlen("world");
                echo "reachable";
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.5',
        ];
        yield 'voidCastDiscardsValueWithoutErrorOnPhp86' => [
            'code' => '<?php
                $x = strlen("hello");
                (void) $x;
                (void) strlen("world");
                echo "reachable";
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.6',
        ];
        yield 'castFalseOrIntToInt' => [
            'code' => '<?php
                /** @var false|int<10, 20> */
                $intOrFalse = 10;
                $int = (int) $intOrFalse;
            ',
            'assertions' => [
                '$int===' => '0|int<10, 20>',
            ],
        ];
        yield 'castTrueOrIntToInt' => [
            'code' => '<?php
                /** @var true|int<10, 20> */
                $intOrTrue = 10;
                $int = (int) $intOrTrue;
            ',
            'assertions' => [
                '$int===' => '1|int<10, 20>',
            ],
        ];
        yield 'castBoolOrIntToInt' => [
            'code' => '<?php
                /** @var bool|int<10, 20> */
                $intOrBool = 10;
                $int = (int) $intOrBool;
            ',
            'assertions' => [
                '$int===' => 'int<0, 1>|int<10, 20>',
            ],
        ];
        yield 'castObjectWithPropertiesToArray' => [
            'code' => '<?php
                /** @var object{a:int,b:string} $o */
                $a = (array) $o;
            ',
            'assertions' => [
                '$a===' => 'array{a: int, b: string, ...<array-key, mixed>}',
            ],
        ];
        yield 'arrayCastOfAnObjectHasAKeyForEachOfItsProperties' => [
            'code' => <<<'PHP'
                <?php
                final class IssueData {
                    public static int $count = 0;
                    public int $a = 1;
                    protected ?string $b = "two";
                    private float $c = 3.0;
                }

                /**
                 * @return array{a: int, "\0*\0b": string|null, "\0IssueData\0c": float}
                 */
                function f(): array {
                    $a = (array) (new IssueData);
                    /** @psalm-check-type-exact $a = array{a: int, "\0*\0b": string|null, "\0IssueData\0c": float} */

                    return $a;
                }
                PHP,
        ];
        yield 'arrayCastOfAnObjectHasThePrivatePropertiesOfItsParentsAndTraits' => [
            'code' => <<<'PHP'
                <?php
                trait T {
                    private string $t = "";
                    public int $u = 0;
                }

                class P {
                    private int $x = 1;
                    protected string $y = "";
                }

                final class C extends P {
                    use T;

                    private float $x = 1.0;

                    public function __construct(public readonly bool $p) {}
                }

                function f(C $c, P $p): void {
                    $a = (array) $c;
                    /** @psalm-check-type-exact $a = array{"\0*\0y": string, "\0C\0t": string, "\0C\0x": float, "\0P\0x": int, p: bool, u: int} */
                    $b = (array) $p;
                    /** @psalm-check-type-exact $b = array{"\0*\0y": string, "\0P\0x": int, ...<array-key, mixed>} */
                }
                PHP,
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'arrayCastOfAnObjectOfAGenericClassEnumOrBuiltInClass' => [
            'code' => <<<'PHP'
                <?php
                /** @template T */
                abstract class Base {
                    /** @param T $item */
                    public function __construct(private $item) {}
                }

                /** @extends Base<int> */
                final class IntBox extends Base {}

                enum E: string {
                    case A = "a";
                }

                /** @param ArrayObject<int, string> $o */
                function f(IntBox $b, ArrayObject $o): void {
                    $box = (array) $b;
                    /** @psalm-check-type-exact $box = array{"\0Base\0item": int} */
                    $case = (array) E::A;
                    /** @psalm-check-type-exact $case = array{name: 'A', value: 'a'} */
                    $array_object = (array) $o;
                    /** @psalm-check-type-exact $array_object = array<array-key, mixed> */
                }
                PHP,
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'arrayCastOfAnExceptionHasThePropertiesOfTheBuiltInClassItExtends' => [
            'code' => <<<'PHP'
                <?php
                final class AppException extends RuntimeException {
                    private int $status = 500;
                }

                function f(AppException $e): void {
                    $a = (array) $e;
                    /** @psalm-check-type-exact $a = array{"\0*\0code": int, "\0*\0file": string, "\0*\0line": int, "\0*\0message": string, "\0AppException\0status": int, "\0Exception\0previous": Throwable|null, "\0Exception\0string": string, "\0Exception\0trace": array<array-key, mixed>, ...<array-key, mixed>} */
                }
                PHP,
        ];
        yield 'arrayCastOfAnObjectOfAClassAllowingDynamicPropertiesMayHaveOtherKeys' => [
            'code' => <<<'PHP'
                <?php
                #[AllowDynamicProperties]
                class Base {}

                final class Taxonomy extends Base {
                    public string $name = "";
                }

                function f(Taxonomy $t): void {
                    $a = (array) $t;
                    /** @psalm-check-type-exact $a = array{name: string, ...<array-key, mixed>} */
                }
                PHP,
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.2',
        ];
        yield 'arrayCastOfAnObjectHasNoKeyForItsVirtualProperties' => [
            'code' => <<<'PHP'
                <?php
                final class Person {
                    public string $first = "a";
                    public string $backed = "b" { get => $this->backed . "?"; }
                    public string $full { get => $this->first . "!"; }
                }

                interface HasName {
                    public string $name { get; }
                }

                function f(Person $p, HasName $h): void {
                    $a = (array) $p;
                    /** @psalm-check-type-exact $a = array{backed: string, first: string} */
                    $b = (array) $h;
                    /** @psalm-check-type-exact $b = array<array-key, mixed> */
                    $vars = get_object_vars($p);
                    /** @psalm-check-type-exact $vars = array{backed: string, first: string, full: string} */
                }
                PHP,
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.4',
        ];
        yield 'castIntRangeToString' => [
            'code' => '<?php
                /** @var int<-5, 3> */
                $int_range = 2;
                $string = (string) $int_range;
            ',
            'assertions' => [
                '$string===' => "'-1'|'-2'|'-3'|'-4'|'-5'|'0'|'1'|'2'|'3'",
            ],
        ];
        yield 'castIntRangeKeepsLiteralsUpToTheLiteralLimit' => [
            'code' => '<?php
                /**
                 * @var int<1, 128> $widest
                 * @var int<1, 129> $tooWide
                 */
                $string = (string) $widest;
                $wideString = (string) $tooWide;
                $float = (float) $widest;
                $wideFloat = (float) $tooWide;
            ',
            'assertions' => [
                '$string===' => self::sortedLiteralUnion(range(1, 128), "'", "'"),
                '$wideString===' => 'decimal-int-string',
                '$float===' => self::sortedLiteralUnion(range(1, 128), 'float(', ')'),
                '$wideFloat===' => 'float',
            ],
        ];
        yield 'castOfAnIntRangeComparedInALoop' => [
            'code' => '<?php
                /**
                 * @var int $code
                 * @var string $line
                 */
                while (true) {
                    if ($code < 100 || $code > 599 || $line !== (string) $code) {
                        continue;
                    }

                    $matched = $line;
                    break;
                }
            ',
            'assertions' => [
                '$matched===' => 'decimal-int-string',
            ],
        ];
        yield 'arrayCastToStringIsTheArrayLiteral' => [
            'code' => '<?php
                /**
                 * @param array<string> $arr
                 * @param list{1, 2} $tuple
                 * @param non-empty-array<int, string> $non_empty
                 * @param list<int> $list
                 */
                function f(array $arr, array $tuple, array $non_empty, array $list): void {
                    $cast = (string) $arr;
                    $interpolated = "$arr";
                    $prefixed = "A: $arr";
                    /** @psalm-check-type-exact $cast = \'Array\' */
                    /** @psalm-check-type-exact $interpolated = \'Array\' */
                    /** @psalm-check-type-exact $prefixed = \'A: Array\' */
                    $tuple_cast = (string) $tuple;
                    $tuple_interpolated = "$tuple";
                    /** @psalm-check-type-exact $tuple_cast = \'Array\' */
                    /** @psalm-check-type-exact $tuple_interpolated = \'Array\' */
                    $non_empty_cast = (string) $non_empty;
                    $list_interpolated = "$list";
                    /** @psalm-check-type-exact $non_empty_cast = \'Array\' */
                    /** @psalm-check-type-exact $list_interpolated = \'Array\' */
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['InvalidCast'],
        ];
        yield 'arrayAmongOtherTypesAddsTheArrayLiteralToTheCast' => [
            'code' => '<?php
                /**
                 * @param array<string>|false $array_or_false
                 * @param array<string>|int $array_or_int
                 */
                function f($array_or_false, $array_or_int): void {
                    $interpolated = "$array_or_false";
                    $cast = (string) $array_or_int;
                    /** @psalm-check-type-exact $interpolated = \'\'|\'Array\' */
                    /** @psalm-check-type-exact $cast = \'Array\'|decimal-int-string */
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['PossiblyInvalidCast'],
        ];
        yield 'arrayBoundOfTemplateIsCastToTheArrayLiteral' => [
            'code' => '<?php
                /**
                 * @template T of array<string>
                 * @param T $array
                 */
                function f(array $array): void {
                    $cast = (string) $array;
                    $interpolated = "x$array";
                    /** @psalm-check-type-exact $cast = \'Array\' */
                    /** @psalm-check-type-exact $interpolated = \'xArray\' */
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['InvalidCast'],
        ];
        yield 'interpolationOfEmptyStringsIsTheEmptyString' => [
            'code' => '<?php
                $empty1 = "";
                $empty2 = "";
                $both = "$empty1$empty2";
                $one = "{$empty1}";
            ',
            'assertions' => [
                '$both===' => "''",
                '$one===' => "''",
            ],
        ];
        yield 'interpolationWithANonEmptyPartIsNonEmpty' => [
            'code' => '<?php
                /**
                 * @param non-empty-string $non_empty
                 * @param int|null $nullable
                 */
                function f(string $non_empty, string $string, int $int, ?int $nullable): void {
                    $first = "$non_empty$string";
                    $last = "$string$non_empty";
                    $int_part = "$string$int";
                    $single = "$non_empty";
                    /** @psalm-check-type-exact $first = non-empty-string */
                    /** @psalm-check-type-exact $last = non-empty-string */
                    /** @psalm-check-type-exact $int_part = non-empty-string */
                    /** @psalm-check-type-exact $single = non-empty-string */
                    $maybe_empty = "$string$string";
                    $nullable_part = "$string$nullable";
                    /** @psalm-check-type-exact $maybe_empty = string */
                    /** @psalm-check-type-exact $nullable_part = string */
                }
            ',
        ];
        yield 'interpolationOfAToStringReturningATemplate' => [
            'code' => '<?php
                /** @template T of string */
                final class Wrapper {
                    /** @param T $value */
                    public function __construct(private string $value) {}

                    /** @return T */
                    public function __toString(): string {
                        return $this->value;
                    }
                }

                /** @param Wrapper<string> $wrapper */
                function f(Wrapper $wrapper): void {
                    $wrapped = "[{$wrapper}]";
                    $twice = "{$wrapper}{$wrapper}";
                    /** @psalm-check-type-exact $wrapped = non-falsy-string */
                    /** @psalm-check-type-exact $twice = string */
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'castOfAnObjectWhoseToStringReturnsATemplateOrAConstant' => [
            'code' => '<?php
                /** @template T of string */
                final class Box {
                    /** @param T $value */
                    public function __construct(private string $value) {}

                    /** @return T */
                    public function __toString(): string {
                        return $this->value;
                    }
                }

                class Level {
                    const LOW = "low";
                    const HIGH = "high";

                    /** @return self::LOW|self::HIGH */
                    public function __toString(): string {
                        return rand(0, 1) ? self::LOW : self::HIGH;
                    }
                }

                class SubLevel extends Level {
                    /** @return parent::LOW */
                    public function __toString(): string {
                        return parent::LOW;
                    }
                }

                /** @template T of array<string, mixed> */
                final class Keys {
                    /** @param key-of<T> $key */
                    public function __construct(private string $key) {}

                    /** @return key-of<T> */
                    public function __toString(): string {
                        return $this->key;
                    }
                }

                /** @param "a"|"low"|"high" $value */
                function take(string $value): void {
                    echo $value;
                }

                /**
                 * @param Box<"a"> $box
                 * @param Keys<array{k: int}> $keys
                 */
                function f(Box $box, Level $level, SubLevel $sub, Keys $keys): void {
                    $keys_cast = (string) $keys;
                    /** @psalm-check-type-exact $keys_cast = \'k\' */
                    $box_cast = (string) $box;
                    $box_strval = strval($box);
                    $level_cast = (string) $level;
                    $level_strval = strval($level);
                    $sub_cast = (string) $sub;
                    /** @psalm-check-type-exact $box_cast = \'a\' */
                    /** @psalm-check-type-exact $box_strval = \'a\' */
                    /** @psalm-check-type-exact $level_cast = \'low\'|\'high\' */
                    /** @psalm-check-type-exact $level_strval = \'low\'|\'high\' */
                    /** @psalm-check-type-exact $sub_cast = \'low\' */
                    take("$box");
                    take("$level");
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'intersectionWithATemplateBoundedByAStringableClassCastsToString' => [
            'code' => '<?php
                interface Named {
                    /** @return non-empty-string */
                    public function __toString(): string;
                }

                /**
                 * @template T of Named
                 * @param Countable&T $named
                 */
                function f($named): void {
                    $cast = (string) $named;
                    $strval = strval($named);
                    /** @psalm-check-type-exact $cast = non-empty-string */
                    /** @psalm-check-type-exact $strval = non-empty-string */
                    echo "$named";
                }
            ',
        ];
        yield 'castsReadTheBoundOfATemplate' => [
            'code' => '<?php
                /**
                 * @template TShape of array{a: int}
                 * @template TEither of string|list<string>
                 * @template TNull of null
                 * @template TMixed
                 * @param TShape $shape
                 * @param TEither $either
                 * @param TNull $null
                 * @param TMixed $mixed
                 * @param key-of<TShape> $key
                 */
                function f($shape, $either, $null, $mixed, $key): void {
                    $shape_item = ((array) $shape)["a"];
                    $shape_object = (object) $shape;
                    $either_array = (array) $either;
                    $null_array = (array) $null;
                    $mixed_array = (array) $mixed;
                    $mixed_object = (object) $mixed;
                    $key_strval = strval($key);
                    /** @psalm-check-type-exact $shape_item = int */
                    /** @psalm-check-type-exact $shape_object = object{a: int}&stdClass */
                    /** @psalm-check-type-exact $either_array = list<string> */
                    /** @psalm-check-type-exact $null_array = array<never, never> */
                    /** @psalm-check-type-exact $mixed_array = array<array-key, mixed> */
                    /** @psalm-check-type-exact $mixed_object = object */
                    /** @psalm-check-type-exact $key_strval = \'a\' */
                }
            ',
        ];
        yield 'arrayCastKeepsATemplateThatIsAlwaysAnArrayOrAScalar' => [
            'code' => '<?php
                /**
                 * @template T of array<string, int>
                 * @param T $value
                 * @return T
                 */
                function same($value) {
                    return (array) $value;
                }

                /**
                 * @template T of int|string
                 * @param T $value
                 * @return list<T>
                 */
                function wrap($value) {
                    return (array) $value;
                }

                /**
                 * @template T of int
                 * @template U of T
                 * @param U $value
                 * @return list<U>
                 */
                function wrapNested($value) {
                    return (array) $value;
                }
            ',
        ];
        yield 'classStringMapCastToAnObjectIsAnStdClass' => [
            'code' => '<?php
                /** @param class-string-map<T as Exception, T> $map */
                function f(array $map): stdClass {
                    return (object) $map;
                }
            ',
        ];
        yield 'templateIntersectedWithACastableClassCastsToANumber' => [
            'code' => '<?php
                /**
                 * @template T of object
                 * @param T&SimpleXMLElement $element
                 */
                function f($element): int {
                    return (int) $element + intval($element);
                }
            ',
        ];
        yield 'objectCastOfATemplateThatMayNotBeAnObjectIsNotRedundant' => [
            'code' => '<?php
                /**
                 * @template T of object|int
                 * @param T $value
                 */
                function f($value): object {
                    return (object) $value;
                }
            ',
        ];
        yield 'interpolationWithClassStringUnionStaysNonEmpty' => [
            'code' => '<?php
                /**
                 * @template T of object
                 * @param class-string<T>|\'foo\'|\'bar\' $class
                 */
                function f(string $class): void {
                    $prefixed = "x$class";
                    /** @psalm-check-type-exact $prefixed = non-falsy-string */
                }
            ',
        ];
        yield 'arrayOrObjectCastToStringStaysAString' => [
            'code' => '<?php
                /** @param array<array-key, mixed>|object $value */
                function f($value): void {
                    $cast = (string) $value;
                    $interpolated = "$value";
                    $prefixed = "x$value";
                    /** @psalm-check-type-exact $cast = string */
                    /** @psalm-check-type-exact $interpolated = string */
                    /** @psalm-check-type-exact $prefixed = non-falsy-string */
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['InvalidCast'],
        ];
        yield 'objectAmongOtherTypesIsCastToAString' => [
            'code' => '<?php
                /**
                 * @param object|int $object_or_int
                 * @param array<array-key, mixed>|object|int $anything
                 */
                function f($object_or_int, $anything, string $suffix): void {
                    $cast = (string) $object_or_int;
                    $anything_cast = (string) $anything;
                    $interpolated = "{$object_or_int}{$suffix}";
                    $anything_interpolated = "{$anything}{$suffix}";
                    $prefixed = "x{$object_or_int}";
                    /** @psalm-check-type-exact $cast = string */
                    /** @psalm-check-type-exact $anything_cast = string */
                    /** @psalm-check-type-exact $interpolated = string */
                    /** @psalm-check-type-exact $anything_interpolated = string */
                    /** @psalm-check-type-exact $prefixed = non-falsy-string */
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['InvalidCast', 'PossiblyInvalidCast'],
        ];
        yield 'interpolationWithANeverPartIsNever' => [
            'code' => '<?php
                final class NeverString {
                    /** @return never */
                    public function __toString(): string {
                        throw new Exception();
                    }
                }

                function single(NeverString $v): never {
                    return "$v";
                }

                function prefixed(NeverString $v): never {
                    return "x$v";
                }

                function suffixed(NeverString $v, string $s): never {
                    return "$s{$v}y";
                }
            ',
            'assertions' => [],
            'ignored_issues' => ['NoValue'],
            'php_version' => '8.1',
        ];
    }

    public function testACastOfAValueThatCantExistIsNever(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param positive-int $i */
                function f(int $i): void {
                    if ($i <= 0) {
                        echo (int) $i;
                        echo (float) $i;
                        echo (bool) $i;
                        echo (string) $i;
                        echo "a $i";
                        echo count((array) $i);
                        echo count(get_object_vars((object) $i));
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
            IssueBuffer::getIssuesDataForFile($file_path),
        );

        self::assertSame(
            [
                'DocblockTypeContradiction 4:25',
                'NoValueGivenDocblockType 5:30',
                'NoValueGivenDocblockType 6:30',
                'NoValueGivenDocblockType 7:30',
                'NoValueGivenDocblockType 8:30',
                'NoValueGivenDocblockType 9:30',
                'NoValueGivenDocblockType 10:36',
                'NoValueGivenDocblockType 11:52',
            ],
            $issues,
        );
    }

    public function testSettypeOfAValueThatCantExistLeavesNever(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param positive-int $i */
                function toInt(int $i): void {
                    if ($i <= 0) {
                        settype($i, "int");
                        /** @psalm-check-type-exact $i = never */;
                    }
                }
                /** @param positive-int $i */
                function toFloat(int $i): void {
                    if ($i <= 0) {
                        settype($i, "float");
                        /** @psalm-check-type-exact $i = never */;
                    }
                }
                /** @param positive-int $i */
                function toString(int $i): void {
                    if ($i <= 0) {
                        settype($i, "string");
                        /** @psalm-check-type-exact $i = never */;
                    }
                }
                /** @param positive-int $i */
                function toBool(int $i): void {
                    if ($i <= 0) {
                        settype($i, "bool");
                        /** @psalm-check-type-exact $i = never */;
                    }
                }
                /** @param positive-int $i */
                function toArray(int $i): void {
                    if ($i <= 0) {
                        settype($i, "array");
                        /** @psalm-check-type-exact $i = never */;
                    }
                }
                /** @param positive-int $i */
                function toObject(int $i): void {
                    if ($i <= 0) {
                        settype($i, "object");
                        /** @psalm-check-type-exact $i = never */;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = array_values(array_filter(array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
            IssueBuffer::getIssuesDataForFile($file_path),
        ), static fn(string $issue): bool => !str_starts_with($issue, 'DocblockTypeContradiction ')));

        self::assertSame([], $issues);
    }

    public function testACastOfAKeyOfAnEmptyShapeTemplateIsNeverLikeItsConversionByAFunction(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @template T of array{}
                 * @param T $arr
                 * @param key-of<T> $k
                 */
                function f($arr, $k): void {
                    /** @psalm-check-type-exact $a = never */
                    $a = (bool) $k;
                    /** @psalm-check-type-exact $b = never */
                    $b = boolval($k);
                    /** @psalm-check-type-exact $c = never */
                    $c = (int) $k;
                    /** @psalm-check-type-exact $d = never */
                    $d = (string) $k;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        // assigning a value that can't exist is a NoValue, as for the cast of a plain `never`
        $issues = array_values(array_filter(array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
            IssueBuffer::getIssuesDataForFile($file_path),
        ), static fn(string $issue): bool => !str_starts_with($issue, 'NoValue ')));

        self::assertSame([], $issues);
    }

    public function testAConversionOfAValueThatCantExistByAFunctionIsNoInvalidCast(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param positive-int $i */
                function a(int $i): void {
                    if ($i <= 0) {
                        echo intval($i);
                    }
                }
                /** @param positive-int $i */
                function b(int $i): void {
                    if ($i <= 0) {
                        echo floatval($i);
                    }
                }
                /** @param positive-int $i */
                function c(int $i): void {
                    if ($i <= 0) {
                        echo boolval($i);
                    }
                }
                /** @param positive-int $i */
                function d(int $i): void {
                    if ($i <= 0) {
                        echo strlen($i);
                        echo implode(",", [$i]);
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
            IssueBuffer::getIssuesDataForFile($file_path),
        );

        self::assertSame(
            [
                'DocblockTypeContradiction 4:25',
                'NoValueGivenDocblockType 5:30',
                'DocblockTypeContradiction 10:25',
                'NoValueGivenDocblockType 11:30',
                'DocblockTypeContradiction 16:25',
                'NoValueGivenDocblockType 17:30',
                'DocblockTypeContradiction 22:25',
                'NoValueGivenDocblockType 23:37',
            ],
            $issues,
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        yield 'redundantCastNamesTheCastOperator' => [
            'code' => '<?php
                function f(int $i): int {
                    return (int) $i;
                }',
            'error_message' => 'Redundant cast (int) applied to int',
        ];

        yield 'redundantCastShowsTheRefinedType' => [
            'code' => '<?php
                function f(string $s): string {
                    if ($s === "") {
                        return "";
                    }
                    return (string) $s;
                }',
            'error_message' => 'Redundant cast (string) applied to non-empty-string',
        ];

        yield 'redundantCastGivenDocblockTypeShowsTheRefinedType' => [
            'code' => '<?php
                /** @param non-empty-string $s */
                function f($s): string {
                    return (string) $s;
                }',
            'error_message' => 'Redundant cast (string) applied to non-empty-string given docblock-provided type',
        ];

        yield 'redundantBoolCastOnTrue' => [
            'code' => '<?php
                function f(bool $b): bool {
                    if ($b) {
                        return (bool) $b;
                    }
                    return false;
                }',
            'error_message' => 'Redundant cast (bool) applied to true',
        ];

        yield 'redundantBoolCastOnFalse' => [
            'code' => '<?php
                function f(bool $b): bool {
                    if (!$b) {
                        return (bool) $b;
                    }
                    return true;
                }',
            'error_message' => 'Redundant cast (bool) applied to false',
        ];

        yield 'redundantObjectCastOnATemplateOfObjects' => [
            'code' => '<?php
                /**
                 * @template T of Exception|stdClass
                 * @param T $value
                 */
                function f($value): object {
                    return (object) $value;
                }',
            'error_message' => 'Redundant cast (object) applied to T:fn-f as Exception|stdClass',
        ];

        yield 'redundantObjectCastOnATemplateIntersectedWithAClass' => [
            'code' => '<?php
                /**
                 * @template T
                 * @param T&Countable $value
                 */
                function f($value): object {
                    return (object) $value;
                }',
            'error_message' => 'RedundantCastGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:28',
        ];

        yield 'classStringMapCastToIntIsRisky' => [
            'code' => '<?php
                /** @param class-string-map<T as Exception, T> $map */
                function f(array $map): int {
                    return (int) $map;
                }',
            'error_message' => 'RiskyCast - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:34',
        ];
        yield 'unsetCastIsRemovedInPhpEight' => [
            'code' => '<?php
                $foo = 1;
                (unset) $foo;',
            'error_message' => 'UnrecognizedExpression - src' . DIRECTORY_SEPARATOR
                . 'somefile.php:3:17 - The (unset) cast was removed in PHP 8.0',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
        yield 'arrayCastToStringIsInvalid' => [
            'code' => '<?php
                /** @param array<string> $arr */
                function f(array $arr): string {
                    return (string) $arr;
                }',
            'error_message' => 'InvalidCast - src' . DIRECTORY_SEPARATOR
                . 'somefile.php:4:37 - array<array-key, string> cannot be cast to string',
        ];
        yield 'arrayOrIntCastToStringIsPossiblyInvalid' => [
            'code' => '<?php
                /** @param array<string>|int $arr */
                function f($arr): string {
                    return "$arr";
                }',
            'error_message' => 'PossiblyInvalidCast - src' . DIRECTORY_SEPARATOR
                . 'somefile.php:4:29 - array<array-key, string> cannot be cast to string',
        ];
        yield 'interpolationOfAValueThatCantExistIsNoValue' => [
            'code' => '<?php
                /** @param positive-int $i */
                function f(int $i): void {
                    if ($i <= 0) {
                        throw new \\Error("Invalid argument $i");
                    }
                }',
            'error_message' => 'NoValueGivenDocblockType - src' . DIRECTORY_SEPARATOR
                . 'somefile.php:5:42 - The docblock types leave no possible value for this argument',
            'error_levels' => ['DocblockTypeContradiction'],
        ];
        yield 'objectOrFalseCastToIntIsPossiblyInvalid' => [
            'code' => '<?php
                final class Failure {}

                function f(false|Failure $value): int {
                    return (int) $value;
                }',
            'error_message' => 'PossiblyInvalidCast - src' . DIRECTORY_SEPARATOR
                . 'somefile.php:5:34 - Failure cannot be cast to int',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
        yield 'objectOrIntCastToFloatIsPossiblyInvalid' => [
            'code' => '<?php
                final class Failure {}

                function f(int|Failure $value): float {
                    return (float) $value;
                }',
            'error_message' => 'PossiblyInvalidCast - src' . DIRECTORY_SEPARATOR
                . 'somefile.php:5:36 - Failure cannot be cast to float',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
        yield 'objectOrStringPassedToIntvalIsPossiblyInvalid' => [
            'code' => '<?php
                final class Failure {}

                function f(string|Failure $value): int {
                    return intval($value);
                }',
            'error_message' => 'PossiblyInvalidCast - src' . DIRECTORY_SEPARATOR
                . 'somefile.php:5:35 - Failure cannot be cast to int',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
        yield 'objectCastToIntIsInvalid' => [
            'code' => '<?php
                final class Failure {}

                function f(Failure $value): int {
                    return (int) $value;
                }',
            'error_message' => 'InvalidCast - src' . DIRECTORY_SEPARATOR
                . 'somefile.php:5:34 - Failure cannot be cast to int',
        ];
        yield 'settypeOfAnObjectToIntIsInvalid' => [
            'code' => '<?php
                final class Failure {}

                function f(Failure $value): int {
                    settype($value, "int");

                    return $value;
                }',
            'error_message' => 'InvalidCast - src' . DIRECTORY_SEPARATOR
                . 'somefile.php:5:29 - Failure cannot be cast to int',
        ];
        yield 'settypeOfAnArrayToStringIsInvalid' => [
            'code' => '<?php
                /** @param array<string> $value */
                function f(array $value): string {
                    settype($value, "string");

                    return $value;
                }',
            'error_message' => 'InvalidCast - src' . DIRECTORY_SEPARATOR
                . 'somefile.php:4:29 - array<array-key, string> cannot be cast to string',
        ];
        yield 'settypeToAnotherTypeThanTheReturnTypeIsInvalid' => [
            'code' => '<?php
                function f(string $value): int {
                    settype($value, "array");

                    return $value;
                }',
            'error_message' => 'InvalidReturnStatement',
        ];
        yield 'arrayInterpolatedWithAPrefixIsInvalid' => [
            'code' => '<?php
                /** @param list{1, 2} $tuple */
                function f(array $tuple): string {
                    return "A: $tuple";
                }',
            'error_message' => 'InvalidCast - src' . DIRECTORY_SEPARATOR
                . 'somefile.php:4:32 - list{1, 2} cannot be cast to string',
        ];
    }
}
