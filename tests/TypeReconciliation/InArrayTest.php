<?php

declare(strict_types=1);

namespace Psalm\Tests\TypeReconciliation;

use Override;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class InArrayTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    public function testEqualConditionsAreStillAlreadyAsserted(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function test(?string $s): void {
                    if (!$s && !$s) {
                        echo 1;
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'RedundantCondition') {
                $messages[] = $issue->message;
            }
        }

        $this->assertContains('!$s has already been asserted', $messages);
    }

    public function testStrictInArrayOfNonEmptyArraysOfUnrelatedValuesIsNeverInArray(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class FA {}
                final class FB {}

                /**
                 * @param non-empty-array<FA> $fa
                 * @param list<non-empty-array<FB>> $fbs
                 */
                function f(array $fa, array $fbs): void {
                    if (in_array($fa, $fbs, true)) {
                        echo "never";
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'TypeDoesNotContainType') {
                $messages[] = $issue->message;
            }
        }

        $this->assertContains(
            'Type non-empty-array<array-key, FA> for $fa is never in-array-non-empty-array<array-key, FB>',
            $messages,
        );
    }

    public function testStrictInArrayOfShapesOfFloatsIsNeverInArrayForAShapeOfInts(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @param array{a: int} $shape
                 * @param list<array{a: float}> $shapes
                 */
                function f(array $shape, array $shapes): void {
                    if (in_array($shape, $shapes, true)) {
                        echo "never";
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'TypeDoesNotContainType') {
                $messages[] = $issue->message;
            }
        }

        $this->assertContains('Type array{a: int} for $shape is never in-array-array{a: float}', $messages);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'strictInArrayOfArraysThatCanBeEmptyMatchesOnlyTheEmptyArray' => [
                'code' => '<?php
                    final class FA {}
                    final class FB {}

                    /**
                     * @param array<int, string> $is
                     * @param array<string, int> $si
                     * @param array<FA> $fa
                     * @param list<array<FB>> $fbs
                     */
                    function f(array $is, array $si, array $fa, array $fbs): void {
                        if (in_array($is, [$si], true)) {
                            /** @psalm-check-type-exact $is = array<never, never> */;
                        }

                        if (in_array($fa, $fbs, true)) {
                            /** @psalm-check-type-exact $fa = array<never, never> */;
                        }
                    }',
            ],
            'strictInArrayOfListsOfFloatsMatchesOnlyTheEmptyListOfInts' => [
                'code' => '<?php
                    /**
                     * @param list<int> $ints
                     * @param list<list<float>> $floatLists
                     */
                    function f(array $ints, array $floatLists): void {
                        if (in_array($ints, $floatLists, true)) {
                            /** @psalm-check-type-exact $ints = array<never, never> */;
                        }
                    }',
            ],
            'strictInArrayOfArraysNarrowsTheirValuesAndKeys' => [
                'code' => '<?php
                    /**
                     * @param list<int|string> $l
                     * @param list<array<array-key, int>> $ints
                     * @param non-empty-array<int, string> $a
                     * @param list<list<string>> $lists
                     */
                    function f(array $l, array $ints, array $a, array $lists): void {
                        if (in_array($l, $ints, true)) {
                            /** @psalm-check-type-exact $l = list<int> */;
                        }

                        if (in_array($a, $lists, true)) {
                            /** @psalm-check-type-exact $a = non-empty-list<string> */;
                        }
                    }',
            ],
            'strictNotInArrayOfArraysThatCanBeEmptyIsNotRedundant' => [
                'code' => '<?php
                    final class FA {}
                    final class FB {}

                    /**
                     * @param array<FA> $x
                     * @param list<array<FB>> $h
                     */
                    function f(array $x, array $h): void {
                        if (!in_array($x, $h, true)) {
                            return;
                        }
                    }',
            ],
            'stringCastOfAScalarFoundInAListOfWords' => [
                'code' => '<?php
                    /** @return string|int|null */
                    function value() {
                        return null;
                    }

                    $value = value();
                    $found = in_array((string) $value, ["ls", "cat"], true) ? $value : "none";',
                'assertions' => [
                    '$found===' => "'cat'|'ls'|'none'",
                ],
            ],
            'stringCastOfAScalarFoundInAListWithANumber' => [
                'code' => '<?php
                    /** @return string|int|null */
                    function value() {
                        return null;
                    }

                    $value = value();
                    $found = in_array((string) $value, ["ls", "1"], true) ? $value : "none";',
                'assertions' => [
                    '$found===' => 'int|null|string',
                ],
            ],
            'notInTwoDifferentArraysOfTheSameType' => [
                'code' => '<?php
                    class User {}

                    /**
                     * @param User[] $a
                     * @param User[] $b
                     */
                    function test(User $user, array $a, array $b): void {
                        if (!in_array($user, $a, true) && !in_array($user, $b, true)) {
                            throw new Exception();
                        }
                    }',
            ],
            'negatedInArrayOfLiteralListOrCall' => [
                'code' => '<?php
                    final class A {
                        public const NAMES = [\'a\', \'b\', \'c\', \'d\', \'e\', \'f\', \'g\', \'h\', \'i\', \'j\', \'k\', \'l\'];
                    }

                    function known(string $s): bool {
                        return $s !== \'\';
                    }

                    function getName(): string {
                        return \'\';
                    }

                    $name = getName();

                    if (!in_array($name, A::NAMES, true) || !known($name)) {
                        exit;
                    }',
                'assertions' => [
                    '$name===' => '\'a\'|\'b\'|\'c\'|\'d\'|\'e\'|\'f\'|\'g\'|\'h\'|\'i\'|\'j\'|\'k\'|\'l\'',
                ],
            ],
            'notInOneOfTwoLiteralLists' => [
                'code' => '<?php
                    /**
                     * @param \'author\'|\'editor\'|\'title\' $field
                     */
                    function f(string $field, bool $isPage): void {
                        $supported = $isPage ? [\'title\', \'editor\'] : [\'title\', \'author\'];

                        if (!in_array($field, $supported, true)) {
                            /** @psalm-check-type-exact $field = \'author\'|\'editor\' */;
                        } else {
                            /** @psalm-check-type-exact $field = \'author\'|\'editor\'|\'title\' */;
                        }
                    }',
            ],
            'notInOneOfTwoLiteralListsWithoutACommonValue' => [
                'code' => '<?php
                    /**
                     * @param \'a\'|\'b\'|\'c\' $field
                     */
                    function f(string $field, bool $x): void {
                        if (!in_array($field, $x ? [\'a\'] : [\'b\'], true)) {
                            /** @psalm-check-type-exact $field = \'a\'|\'b\'|\'c\' */;
                        } else {
                            /** @psalm-check-type-exact $field = \'a\'|\'b\' */;
                        }
                    }',
            ],
            'notInOneOfTwoDistinctShapes' => [
                'code' => '<?php
                    /**
                     * @param \'a\'|\'b\'|\'c\' $field
                     * @param array{0: \'a\'}|array{0: \'b\', 1: \'a\'} $list
                     */
                    function f(string $field, array $list): void {
                        if (!in_array($field, $list, true)) {
                            /** @psalm-check-type-exact $field = \'b\'|\'c\' */;
                        } else {
                            /** @psalm-check-type-exact $field = \'a\'|\'b\' */;
                        }
                    }',
            ],
            'notInAShapeWithAnOptionalValue' => [
                'code' => '<?php
                    /**
                     * @param \'a\'|\'b\'|\'c\' $field
                     * @param array{0: \'a\', 1?: \'b\'} $list
                     */
                    function f(string $field, array $list): void {
                        if (!in_array($field, $list, true)) {
                            /** @psalm-check-type-exact $field = \'b\'|\'c\' */;
                        } else {
                            /** @psalm-check-type-exact $field = \'a\'|\'b\' */;
                        }
                    }',
            ],
            'notInAShapeWithANullableValue' => [
                'code' => '<?php
                    /**
                     * @param \'a\'|\'b\'|\'c\'|null $field
                     * @param array{\'a\', \'b\'|null} $list
                     */
                    function f(?string $field, array $list): void {
                        if (!in_array($field, $list, true)) {
                            /** @psalm-check-type-exact $field = \'b\'|\'c\'|null */;
                        } else {
                            /** @psalm-check-type-exact $field = \'a\'|\'b\'|null */;
                        }
                    }',
            ],
            'notInAShapeWithAValueOfAnUnrelatedType' => [
                'code' => '<?php
                    /**
                     * @param \'a\'|\'b\'|\'c\' $field
                     * @param array{\'a\', int} $list
                     */
                    function f(string $field, array $list): void {
                        if (!in_array($field, $list, true)) {
                            /** @psalm-check-type-exact $field = \'b\'|\'c\' */;
                        } else {
                            /** @psalm-check-type-exact $field = \'a\' */;
                        }
                    }',
            ],
            'notInAShapeHoldingTrue' => [
                'code' => '<?php
                    /** @param array{true, int} $list */
                    function f(bool $field, array $list): void {
                        if (!in_array($field, $list, true)) {
                            /** @psalm-check-type-exact $field = false */;
                        } else {
                            /** @psalm-check-type-exact $field = true */;
                        }
                    }',
            ],
            'templateNotInAShapeNarrowsItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of \'a\'|\'b\'|\'c\'|null
                     * @param T $field
                     * @param array{\'a\', null, int} $list
                     * @return \'a\'|\'b\'|\'c\'
                     */
                    function f(?string $field, array $list): string {
                        if (in_array($field, $list, true)) {
                            return \'a\';
                        }

                        return $field;
                    }',
            ],
            'notInAnOpenShapeWithALiteralValue' => [
                'code' => '<?php
                    /**
                     * @param \'a\'|\'b\'|\'c\' $field
                     * @param list{\'a\', ...<\'b\'>} $list
                     */
                    function f(string $field, array $list): void {
                        if (!in_array($field, $list, true)) {
                            /** @psalm-check-type-exact $field = \'b\'|\'c\' */;
                        } else {
                            /** @psalm-check-type-exact $field = \'a\'|\'b\' */;
                        }
                    }',
            ],
            'templateInOneOfTwoLiteralListsNarrowsItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of \'a\'|\'b\'|\'c\'
                     * @param T $field
                     * @return \'a\'|\'b\'|null
                     */
                    function f(string $field, bool $h): ?string {
                        return in_array($field, $h ? [\'a\', \'b\'] : [\'a\'], true) ? $field : null;
                    }',
            ],
            'templateInAShapeWithAnOptionalValueNarrowsItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of \'a\'|\'b\'|\'c\'
                     * @param T $field
                     * @param array{0: \'a\', 1?: \'b\'} $h
                     * @return \'a\'|\'b\'|null
                     */
                    function f(string $field, array $h): ?string {
                        return in_array($field, $h, true) ? $field : null;
                    }',
            ],
            'templateInAListOfLiteralsNarrowsItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of \'a\'|\'b\'|\'c\'
                     * @param T $field
                     * @param list<\'a\'|\'b\'> $h
                     * @return \'a\'|\'b\'|null
                     */
                    function f(string $field, array $h): ?string {
                        return in_array($field, $h, true) ? $field : null;
                    }',
            ],
            'strictInArrayKeepsStringTemplateInLiteralValueList' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T $a
                     * @param list<"asc"|"desc"> $allowed
                     * @return T
                     */
                    function f(string $a, array $allowed): string {
                        if (!in_array($a, $allowed, true)) {
                            throw new Exception();
                        }

                        return $a;
                    }',
            ],
            'strictInArrayKeepsStringTemplateInOptionalShape' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T $a
                     * @param list{0?: "asc", 1?: "desc"} $allowed
                     * @return T
                     */
                    function f(string $a, array $allowed): string {
                        if (!in_array($a, $allowed, true)) {
                            throw new Exception();
                        }

                        return $a;
                    }',
            ],
            'strictInArrayKeepsUnboundedTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $a
                     * @param list<"asc"|"desc"> $allowed
                     * @return T
                     */
                    function f($a, array $allowed) {
                        if (!in_array($a, $allowed, true)) {
                            throw new Exception();
                        }

                        return $a;
                    }',
            ],
            'strictInArrayKeepsNullableTemplateAndNull' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T|null $a
                     * @param T $fallback
                     * @param list<"asc"|null> $allowed
                     * @return T
                     */
                    function f(?string $a, string $fallback, array $allowed): string {
                        if (!in_array($a, $allowed, true)) {
                            throw new Exception();
                        }

                        return $a === null ? $fallback : $a;
                    }',
            ],
            'strictInArrayKeepsStringTemplateAndMatchingInt' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T|int $a
                     * @param T $fallback
                     * @param list<"asc"|1> $allowed
                     * @return T
                     */
                    function f($a, string $fallback, array $allowed): string {
                        if (!in_array($a, $allowed, true)) {
                            throw new Exception();
                        }

                        return $a === 1 ? $fallback : $a;
                    }',
            ],
            'strictInArrayKeepsTemplateInNonEmptyStringList' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T $a
                     * @param list<non-empty-string> $allowed
                     * @return T
                     */
                    function f(string $a, array $allowed): string {
                        if (!in_array($a, $allowed, true)) {
                            throw new Exception();
                        }

                        /** @psalm-check-type $a = non-empty-string */;
                        return $a;
                    }',
            ],
            'notInOneOfTwoLiteralListsWhoseCommonValueIsImpossible' => [
                'code' => '<?php
                    /**
                     * @param \'b\'|\'c\' $field
                     */
                    function f(string $field, bool $x): void {
                        if (!in_array($field, $x ? [\'a\', \'b\'] : [\'a\', \'c\'], true)) {
                            /** @psalm-check-type-exact $field = \'b\'|\'c\' */;
                        }
                    }',
            ],
            'notInALiteralListWithAnImpossibleValue' => [
                'code' => '<?php
                    /**
                     * @param \'b\'|\'c\' $field
                     */
                    function f(string $field): void {
                        if (!in_array($field, [\'a\', \'b\'], true)) {
                            /** @psalm-check-type-exact $field = \'c\' */;
                        } else {
                            /** @psalm-check-type-exact $field = \'b\' */;
                        }
                    }',
            ],
            'notInOneOfTwoListsOfEnumCases' => [
                'code' => '<?php
                    enum E
                    {
                        case A;
                        case B;
                        case C;
                    }

                    function f(E $field, bool $x): void {
                        if (!in_array($field, $x ? [E::A, E::B] : [E::A], true)) {
                            /** @psalm-check-type-exact $field = E::B|E::C */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateInAListOfObjectsNarrowsItsBound' => [
                'code' => '<?php
                    final class A {}
                    final class B {}
                    final class C {}

                    /**
                     * @template T of A|B|C
                     * @param T $o
                     * @param list<A|C> $h
                     * @return A|C|null
                     */
                    function f(object $o, array $h): ?object {
                        return in_array($o, $h, true) ? $o : null;
                    }',
            ],
            'strictInArrayKeepsEnumTemplateAndBothCases' => [
                'code' => '<?php
                    enum E
                    {
                        case A;
                        case B;
                        case C;
                    }

                    /**
                     * @template T of E
                     * @param T $a
                     * @param list<E::A|E::B> $allowed
                     * @return T
                     */
                    function f(E $a, array $allowed): E {
                        if (!in_array($a, $allowed, true)) {
                            throw new Exception();
                        }

                        /** @psalm-check-type $a = E::A|E::B */;
                        if ($a === E::A) {
                            echo "A";
                        }

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'floatIsNotInAListOfInts' => [
                'code' => '<?php
                    function f(?float $f, bool $x): void {
                        if (in_array($f, [$x ? 1 : null], true)) {
                            /** @psalm-check-type-exact $f = null */;
                        }
                    }

                    /** @param list<1|2.5> $l */
                    function g(float $f, array $l): void {
                        if (in_array($f, $l, true)) {
                            /** @psalm-check-type-exact $f = 2.5 */;
                        }
                    }',
            ],
            'inAnArrayOrTheValuesOfATemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array<string>
                     * @param \'a\'|\'b\'|\'c\' $field
                     * @param T|list{\'a\'} $list
                     */
                    function f(string $field, array $list): void {
                        if (!in_array($field, $list, true)) {
                            /** @psalm-check-type-exact $field = \'a\'|\'b\'|\'c\' */;
                        } else {
                            /** @psalm-check-type-exact $field = \'a\'|\'b\'|\'c\' */;
                        }
                    }',
            ],
            'inTwoDifferentArraysOfTheSameType' => [
                'code' => '<?php
                    class User {}

                    /**
                     * @param User[] $a
                     * @param User[] $b
                     */
                    function test(User $user, array $a, array $b): bool {
                        return in_array($user, $a, true) || in_array($user, $b, true);
                    }',
            ],
            'nullTypeRemovedAfterNegatedAssertionAgainstArrayOfInt' => [
                'code' => '<?php
                    /**
                     * @param int|null $x
                     * @return int
                     */
                    function assertInArray($x) {
                        if (!in_array($x, range(0, 5), true)) {
                            throw new \Exception();
                        }

                        return $x;
                    }',
            ],
            'nullTypeRemovedAfterAssertionAgainstArrayOfInt' => [
                'code' => '<?php
                    /**
                     * @param int|null $x
                     * @param non-empty-list<int> $y
                     * @return int
                     */
                    function assertInArray($x, $y) {
                        if (in_array($x, $y, true)) {
                            return $x;
                        }

                        throw new \Exception();
                    }
                ',
            ],
            'typeNotChangedAfterAssertionAgainstArrayOfMixed' => [
                'code' => '<?php
                    /**
                     * @param int|null $x
                     * @param list<mixed> $y
                     * @return int|null
                     */
                    function assertInArray($x, $y) {
                        if (!in_array($x, $y, true)) {
                            throw new \Exception();
                        }

                        return $x;
                    }',
            ],
            'unionTypeReconciledToUnionTypeOfHaystackValueTypes' => [
                'code' => '<?php
                    /**
                     * @param int|string|bool $x
                     * @param non-empty-list<int|string> $y
                     * @return int|string
                     */
                    function assertInArray($x, $y) {
                        if (in_array($x, $y, true)) {
                            return $x;
                        }
                        throw new \Exception();
                    }
                ',
            ],
            'unionTypesReducedToIntersectionWithinAssertion' => [
                'code' => '<?php
                    /**
                     * @param int|bool $x
                     * @param non-empty-list<int|string> $y
                     * @return int
                     */
                    function assertInArray($x, $y) {
                        if (in_array($x, $y, true)) {
                            return $x;
                        }

                        throw new Exception();
                    }',
            ],
            'unionTypesReducedToIntersectionOutsideOfNegatedAssertion' => [
                'code' => '<?php
                    /**
                     * @param int|bool $x
                     * @param non-empty-list<int|string> $y
                     * @return int
                     */
                    function assertInArray($x, $y) {
                        if (!in_array($x, $y, true)) {
                            throw new Exception();
                        }
                        return $x;
                    }',
            ],
            'assertInArrayOfNotIntersectingTypeReturnsOriginalTypeOutsideOfAssertion' => [
                'code' => '<?php
                    /**
                     * @param int $x
                     * @param list<string> $y
                     * @return int
                     */
                    function assertInArray($x, $y) {
                        if (in_array($x, $y, true)) {
                            throw new \Exception();
                        }

                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType', 'DocblockTypeContradiction'],
            ],
            'assertNegatedInArrayOfNotIntersectingTypeReturnsOriginalType' => [
                'code' => '<?php
                    /**
                     * @param int $x
                     * @param list<string> $y
                     * @return int
                     */
                    function assertInArray($x, $y) {
                        if (!in_array($x, $y, true)) {
                            return $x;
                        }

                        throw new \Exception();
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
            ],
            'assertAgainstListOfLiteralsAndScalarUnion' => [
                'code' => '<?php
                    /**
                     * @param string|bool $x
                     * @param non-empty-list<"a"|"b"|int> $y
                     * @return "a"|"b"
                     */
                    function assertInArray($x, $y) {
                        if (in_array($x, $y, true)) {
                            return $x;
                        }

                        throw new Exception();
                    }',
            ],
            'assertAgainstListOfLiteralsAndScalarUnionTypeHint' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<"a"|"b"|int> $y
                     * @return "a"|"b"
                     */
                    function assertInArray(string|bool $x, $y) {
                        if (in_array($x, $y, true)) {
                            return $x;
                        }

                        throw new Exception();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'in_arrayNullOrString' => [
                'code' => '<?php
                    function test(?string $x, string $y): void {
                        if (in_array($x, [null, $y], true)) {
                            if ($x === null) {
                                echo "Saw null\n";
                            }
                            echo "Saw $x\n";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'in_array-mixed-twice' => [
                'code' => '<?php
                    function contains(array $list1, array $list2, mixed $element): void
                    {
                        if (in_array($element, $list1, true)) {
                        } elseif (in_array($element, $list2, true)) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'in_array-string-twice' => [
                'code' => '<?php
                    /**
                     * @param string[] $list1
                     * @param string[] $list2
                     */
                    function contains(array $list1, array $list2, string $element): void
                    {
                        if (in_array($element, $list1, true)) {
                        } elseif (in_array($element, $list2, true)) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'in_array-keyed-array-string-twice' => [
                'code' => '<?php
                    function contains(string $a, string $b, mixed $element): void
                    {
                        if (in_array($element, [$a], true)) {
                        } elseif (in_array($element, [$b], true)) {
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inArrayNullNonStrictNarrowsArrayValueType' => [
                'code' => '<?php
                    /** @var array<string|null> $stringsAndNulls */
                    $stringsAndNulls = ["foo", "bar", null];

                    if (\in_array(null, $stringsAndNulls, false)) {
                        throw new \Exception("theres a null in the array");
                    }

                    foo($stringsAndNulls);

                    /** @param string[] $s */
                    function foo(array $s): void {
                        echo implode($s);
                    }',
                'assertions' => [
                    '$stringsAndNulls===' => 'array<array-key, non-empty-string>',
                ],
            ],
            'inArrayNullStrictNarrowsArrayValueType' => [
                'code' => '<?php
                    /**
                     * @param array<string|null> $arr
                     * @param list<string|null> $list
                     * @param non-empty-list<string|null> $nonEmptyList
                     * @param non-empty-array<int, string|null> $nonEmptyArr
                     */
                    function test(array $arr, array $list, array $nonEmptyList, array $nonEmptyArr): void {
                        if (in_array(null, $arr, true)) {
                            /** @psalm-check-type-exact $arr = non-empty-array<array-key, null|string> */
                            echo count($arr);
                            return;
                        }
                        /** @psalm-check-type-exact $arr = array<array-key, string> */

                        if (in_array(null, $list, true)) {
                            /** @psalm-check-type-exact $list = non-empty-list<null|string> */
                            echo count($list);
                            return;
                        }
                        /** @psalm-check-type-exact $list = list<string> */

                        if (!in_array(null, $nonEmptyList, true)) {
                            /** @psalm-check-type-exact $nonEmptyList = non-empty-list<string> */
                            echo count($nonEmptyList);
                        }

                        if (!in_array(null, $nonEmptyArr, true)) {
                            /** @psalm-check-type-exact $nonEmptyArr = non-empty-array<int, string> */
                            echo count($nonEmptyArr);
                        }
                    }',
            ],
            'inArrayBoolNeedlesNarrowArray' => [
                'code' => '<?php
                    /**
                     * @param array<string|false> $strictFalse
                     * @param array<string|false|null> $looseFalse
                     * @param list<bool> $strictTrue
                     * @param list<bool> $looseTrue
                     */
                    function test(array $strictFalse, array $looseFalse, array $strictTrue, array $looseTrue): void {
                        if (!in_array(false, $strictFalse, true)) {
                            /** @psalm-check-type-exact $strictFalse = array<array-key, string> */
                            echo count($strictFalse);
                        }

                        if (!in_array(false, $looseFalse, false)) {
                            /** @psalm-check-type-exact $looseFalse = array<array-key, non-falsy-string> */
                            echo count($looseFalse);
                        }

                        if (!in_array(true, $strictTrue, true)) {
                            /** @psalm-check-type-exact $strictTrue = list<false> */
                            echo count($strictTrue);
                        }

                        if (!in_array(true, $looseTrue, false)) {
                            /** @psalm-check-type-exact $looseTrue = list<false> */
                            echo count($looseTrue);
                        }
                    }',
            ],
            'notInAnArrayOfTrueAndFalseIsNotABool' => [
                'code' => '<?php
                    function test(string|bool $a, ?bool $b, ?bool $c): void {
                        if (!in_array($a, [true, false], true)) {
                            /** @psalm-check-type-exact $a = string */
                            echo $a;
                        }

                        if (!in_array($b, [false, true], true)) {
                            /** @psalm-check-type-exact $b = null */
                            echo $b;
                        }

                        if (!in_array($c, [null, true], true)) {
                            /** @psalm-check-type-exact $c = false */
                            echo $c;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inArrayTrueNonStrictKeepsEnumInArray' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                    }

                    /**
                     * @param list<Suit|bool> $items
                     * @param list<callable> $callbacks
                     * @param non-empty-list<callable|false> $nonEmptyCallbacks
                     * @param list<iterable> $iterables
                     */
                    function test(array $items, array $callbacks, array $nonEmptyCallbacks, array $iterables): void {
                        if (!in_array(true, $items, false)) {
                            /** @psalm-check-type-exact $items = list<false> */
                            echo count($items);
                        }

                        if (!in_array(true, $callbacks, false)) {
                            /** @psalm-check-type-exact $callbacks = array<never, never> */
                            echo count($callbacks);
                        }

                        if (!in_array(true, $nonEmptyCallbacks, false)) {
                            /** @psalm-check-type-exact $nonEmptyCallbacks = non-empty-list<false> */
                            echo count($nonEmptyCallbacks);
                        }

                        if (!in_array(true, $iterables, false)) {
                            /** @psalm-check-type-exact $iterables = list<iterable<mixed, mixed>> */
                            echo count($iterables);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inArrayNonStrictPositivePreservesLooseMatches' => [
                'code' => '<?php
                    /**
                     * @param list<0> $zeros
                     * @param list<1> $ones
                     * @param list<0.0> $zeroFloats
                     * @param list<SimpleXMLElement> $xmls
                     * @param list<object> $objects
                     * @param array{a: 0, b?: string} $shape
                     */
                    function test(
                        array $zeros,
                        array $ones,
                        array $zeroFloats,
                        array $xmls,
                        array $objects,
                        array $shape
                    ): void {
                        if (in_array("00", $zeros, false)) {
                            /** @psalm-check-type-exact $zeros = non-empty-list<0> */
                            echo count($zeros);
                        }

                        if (in_array("foo", $zeros, false)) {
                            /** @psalm-check-type-exact $zeros = non-empty-list<0> */
                            echo count($zeros);
                        }

                        if (in_array("1.0", $ones, false)) {
                            /** @psalm-check-type-exact $ones = non-empty-list<1> */
                            echo count($ones);
                        }

                        if (in_array("0.0", $zeroFloats, false)) {
                            /** @psalm-check-type-exact $zeroFloats = non-empty-list<0.0> */
                            echo count($zeroFloats);
                        }

                        if (in_array(0, $xmls, false)) {
                            /** @psalm-check-type-exact $xmls = non-empty-list<SimpleXMLElement> */
                            echo count($xmls);
                        }

                        if (in_array(0, $objects, false)) {
                            /** @psalm-check-type-exact $objects = non-empty-list<object> */
                            echo count($objects);
                        }

                        if (in_array("00", $shape, false)) {
                            /** @psalm-check-type-exact $shape = array{a: 0, b?: string} */
                            echo $shape["a"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'inArrayLiteralAndEnumCaseNarrowArray' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                    }

                    /**
                     * @param list<string> $strings
                     * @param list<"a"|"b"> $literals
                     * @param list<int<0, max>> $ints
                     * @param list<Suit> $suits
                     */
                    function test(array $strings, array $literals, array $ints, array $suits): void {
                        if (!in_array("", $strings, true)) {
                            /** @psalm-check-type-exact $strings = list<non-empty-string> */
                            echo count($strings);
                        }

                        if (!in_array("a", $literals, true)) {
                            /** @psalm-check-type-exact $literals = list<"b"> */
                            echo count($literals);
                        }

                        if (!in_array(0, $ints, true)) {
                            /** @psalm-check-type-exact $ints = list<int<1, max>> */
                            echo count($ints);
                        }

                        if (!in_array(Suit::Hearts, $suits, true)) {
                            /** @psalm-check-type-exact $suits = list<Suit::Spades> */
                            echo count($suits);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inArrayNarrowsArrayShapeAndEmptyResult' => [
                'code' => '<?php
                    /**
                     * @param array{a: string|null, b?: null} $shape
                     * @param array{a: string, b?: string|null} $shapePositive
                     * @param array<null> $onlyNulls
                     * @param list<null> $onlyNullList
                     * @param list<"0"|null> $zeroOrNull
                     */
                    function test(
                        array $shape,
                        array $shapePositive,
                        array $onlyNulls,
                        array $onlyNullList,
                        array $zeroOrNull,
                    ): void {
                        if (!in_array(null, $shape, true)) {
                            /** @psalm-check-type-exact $shape = array{a: string} */
                            echo $shape["a"];
                        }

                        if (in_array(null, $shapePositive, true)) {
                            /** @psalm-check-type-exact $shapePositive = array{a: string, b: null} */
                            echo $shapePositive["a"];
                        }

                        if (!in_array(null, $onlyNulls, true)) {
                            /** @psalm-check-type-exact $onlyNulls = array<never, never> */
                            echo count($onlyNulls);
                        }

                        if (!in_array(null, $onlyNullList, true)) {
                            /** @psalm-check-type-exact $onlyNullList = array<never, never> */
                            echo count($onlyNullList);
                        }

                        if (!in_array(null, $zeroOrNull, false)) {
                            /** @psalm-check-type-exact $zeroOrNull = list<"0"> */
                            echo count($zeroOrNull);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inArrayOfAShapeSaysThatItIsNotEmpty' => [
                'code' => '<?php
                    /**
                     * @param array{a?: int, b?: int} $sealed
                     * @param array{a?: int, b?: int} $loose
                     * @param array{a?: int, ...<string, int>} $open
                     * @param array{a?: int, ...<string, string>} $openWithOneMatch
                     */
                    function test(array $sealed, array $loose, array $open, array $openWithOneMatch): void {
                        if (in_array(1, $sealed, true)) {
                            /** @psalm-check-type-exact $sealed = array{a: int, b?: int}|array{a?: int, b: int} */
                            echo count($sealed);
                        }

                        if (in_array(1, $loose, false)) {
                            /** @psalm-check-type-exact $loose = array{a: int, b?: int}|array{a?: int, b: int} */
                            echo count($loose);
                        }

                        if (in_array(1, $open, true)) {
                            /** @psalm-check-type-exact $open = non-empty-array{a?: int, ...<string, int>} */
                            echo count($open);
                        }

                        if (in_array(1, $openWithOneMatch, true)) {
                            /** @psalm-check-type-exact $openWithOneMatch = array{a: 1, ...<string, string>} */
                            echo $openWithOneMatch["a"];
                        }
                    }

                    /**
                     * @template T of array{a?: int, b?: int}
                     * @param T $shape
                     * @return non-empty-array<string, int>
                     */
                    function template(array $shape): array {
                        return in_array(1, $shape, true) ? $shape : ["a" => 1];
                    }',
            ],
            'inArrayOfAListDefinesTheKeysUpToTheFirstThatMayHoldTheValue' => [
                'code' => '<?php
                    /**
                     * @param list{0?: "a", 1?: "b", 2?: "b"} $sealed
                     * @param list{0?: "a", 1?: "b", ...<"b">} $open
                     * @param list{0?: "a", 1?: "c", ...<"b">} $rest
                     * @param list{0?: "a", 1?: "b"} $loose
                     */
                    function test(array $sealed, array $open, array $rest, array $loose): void {
                        if (in_array("b", $sealed, true)) {
                            /** @psalm-check-type-exact $sealed = list{0: "a", 1: "b", 2?: "b"} */
                            echo $sealed[1];
                        }

                        if (in_array("b", $open, true)) {
                            /** @psalm-check-type-exact $open = list{"a", "b", ...<"b">} */
                            echo $open[1];
                        }

                        if (in_array("b", $rest, true)) {
                            /** @psalm-check-type-exact $rest = list{"a", "c", ...<"b">} */
                            echo $rest[1];
                        }

                        if (in_array("b", $loose, false)) {
                            /** @psalm-check-type-exact $loose = list{0: "a", 1?: "b"} */
                            echo $loose[0];
                        }
                    }',
            ],
            'notInArrayOfANonEmptyShapeKeepsItNonEmpty' => [
                'code' => '<?php
                    /**
                     * @param array{a?: 1|2, ...<string, 1|2>} $narrowed
                     * @param array{a?: 1, b?: 2, ...<string, 2>} $keyRemoved
                     * @param array{a?: 1, ...<string, 1|2>} $noKeyLeft
                     * @param array{a?: 1, ...<string, 1|2>} $maybeEmpty
                     * @param array{a?: 1, ...<string, 1>} $noValueLeft
                     */
                    function test(
                        array $narrowed,
                        array $keyRemoved,
                        array $noKeyLeft,
                        array $maybeEmpty,
                        array $noValueLeft
                    ): void {
                        if ($narrowed && !in_array(1, $narrowed, true)) {
                            /** @psalm-check-type-exact $narrowed = non-empty-array{a?: 2, ...<string, 2>} */
                            echo count($narrowed);
                        }

                        if ($keyRemoved && !in_array(1, $keyRemoved, true)) {
                            /** @psalm-check-type-exact $keyRemoved = non-empty-array{b?: 2, ...<string, 2>} */
                            echo count($keyRemoved);
                        }

                        if ($noKeyLeft && !in_array(1, $noKeyLeft, true)) {
                            /** @psalm-check-type-exact $noKeyLeft = non-empty-array<string, 2> */
                            echo count($noKeyLeft);
                        }

                        if (!in_array(1, $maybeEmpty, true)) {
                            /** @psalm-check-type-exact $maybeEmpty = array<string, 2> */
                            echo count($maybeEmpty);
                        }

                        if ($noValueLeft && !in_array(1, $noValueLeft, true)) {
                            /** @psalm-check-type-exact $noValueLeft = never */
                            echo 1;
                        }
                    }',
            ],
            'notInArrayOfAListKeepsTheKeyOfTheNextAppend' => [
                'code' => '<?php
                    $list = [rand(1, 2), rand(1, 2)];
                    unset($list[1]);
                    if (in_array(1, $list, true)) {
                        exit;
                    }
                    $list[] = 7;',
                'assertions' => [
                    '$list===' => 'array{0: int<2, 2>, 2: 7}',
                ],
            ],
            'inArrayOfATemplateBoundedByDisjointShapesPicksTheShape' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: "x", b: 1}|array{a: "y", c: 2}
                     * @param T $shape
                     */
                    function test(array $shape): int {
                        return in_array("x", $shape, true) ? $shape["b"] : $shape["c"];
                    }',
            ],
            'inArrayCompoundNamedArgsAndVariableNeedle' => [
                'code' => '<?php
                    /**
                     * @param list<string|false|null> $a
                     * @param list<string|null> $b
                     * @param list<string|null> $c
                     */
                    function test(array $a, array $b, array $c): void {
                        if (in_array(null, $a, true) || in_array(false, $a, true)) {
                            return;
                        }
                        /** @psalm-check-type-exact $a = list<string> */

                        if (!in_array(haystack: $b, needle: null, strict: true)) {
                            /** @psalm-check-type-exact $b = list<string> */
                            echo count($b);
                        }

                        $needle = null;
                        if (!in_array($needle, $c, true)) {
                            /** @psalm-check-type-exact $c = list<string> */
                            echo count($c);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayWithoutDuplicatesOfANonEmptyListIsNotEmpty' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<non-empty-string> $groups
                     * @return non-empty-list<non-empty-string>
                     */
                    function strict(array $groups): array {
                        $unique = [];
                        foreach ($groups as $group) {
                            if (in_array($group, $unique, true)) {
                                continue;
                            }
                            $unique[] = $group;
                        }
                        return $unique;
                    }

                    /**
                     * @param non-empty-list<non-empty-string> $groups
                     * @return non-empty-list<non-empty-string>
                     */
                    function loose(array $groups): array {
                        $unique = [];
                        foreach ($groups as $group) {
                            if (!in_array($group, $unique, false)) {
                                $unique[] = $group;
                            }
                        }
                        return $unique;
                    }',
            ],
            'eitherNeedleFoundInTheSameListMakesItNonEmpty' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<array{string, string}> $pairs
                     * @return non-empty-list<string>
                     */
                    function firsts(array $pairs): array {
                        $values = [];
                        foreach ($pairs as [$a, $b]) {
                            if (in_array($a, $values, true) || in_array($b, $values, true)) {
                                continue;
                            }
                            $values[] = $a;
                        }
                        return $values;
                    }',
            ],
            'inArrayAlternativesWithoutACommonListDoNotImplyNonEmpty' => [
                'code' => '<?php
                    /**
                     * @param list<string> $left
                     * @param list<string> $right
                     */
                    function test(array $left, array $right, string $a, string $b, bool $flag): void {
                        if (in_array($a, $left, true) || in_array($b, $right, true)) {
                            /** @psalm-check-type-exact $left = list<string> */
                            echo count($left);
                            /** @psalm-check-type-exact $right = list<string> */
                            echo count($right);
                        }
                        if (in_array($a, $left, true) || $flag) {
                            /** @psalm-check-type-exact $left = list<string> */
                            echo count($left);
                        }
                    }',
            ],
            'arrayHoldingAValueIsNotEmpty' => [
                'code' => '<?php
                    /**
                     * @param list<string> $strict
                     * @param list<string> $loose
                     * @param list<mixed> $mixed
                     * @param array{a?: string, b?: string} $shape
                     * @param array{items: list<string>} $holder
                     */
                    function test(
                        array $strict,
                        array $loose,
                        array $mixed,
                        array $shape,
                        array $holder,
                        string $needle
                    ): void {
                        if (in_array($needle, $strict, true)) {
                            /** @psalm-check-type-exact $strict = non-empty-list<string> */
                            echo count($strict);
                        }

                        if (in_array(strrev($needle), $loose, false)) {
                            /** @psalm-check-type-exact $loose = non-empty-list<string> */
                            echo count($loose);
                        }

                        if (in_array($needle, $mixed, true)) {
                            /** @psalm-check-type-exact $mixed = non-empty-list<mixed> */
                            echo count($mixed);
                        }

                        if (in_array($needle, $shape, true)) {
                            /** @psalm-check-type-exact $shape = array{a: string, b?: string}|array{a?: string, b: string} */
                            echo count($shape);
                        }

                        if (in_array($needle, $holder["items"], true)) {
                            $items = $holder["items"];
                            /** @psalm-check-type-exact $items = non-empty-list<string> */
                            echo count($items);
                        }
                    }',
            ],
            'arrayNotHoldingAValueMayBeEmpty' => [
                'code' => '<?php
                    /**
                     * @param list<string> $strict
                     * @param list<string> $loose
                     * @param "a"|"b"|"c" $needle
                     * @param list{"a", ...<"b">} $shape
                     */
                    function test(array $strict, array $loose, string $needle, array $shape, ?int $i): void {
                        if (!in_array($needle, $strict, true)) {
                            /** @psalm-check-type-exact $strict = list<string> */
                            echo count($strict);
                        }

                        if (in_array($needle, $loose, false) || $i === null) {
                            /** @psalm-check-type-exact $loose = list<string> */
                            echo count($loose);
                        } else {
                            /** @psalm-check-type-exact $loose = list<string> */
                            /** @psalm-check-type-exact $i = int */
                            echo $i;
                        }

                        if (!in_array($needle, $shape, true)) {
                            /** @psalm-check-type-exact $needle = "b"|"c" */
                            echo $needle;
                        }
                    }',
            ],
            'arrayChangedAfterHoldingAValueMayBeEmpty' => [
                'code' => '<?php
                    /**
                     * @param list<string> $popped
                     * @param list<string> $shifted
                     * @param list<string> $assigned
                     */
                    function test(array $popped, array $shifted, array $assigned, string $needle): void {
                        if (in_array($needle, $popped, true) && array_pop($popped) === $needle) {
                            /** @psalm-check-type-exact $popped = list<string> */
                            echo count($popped);
                        }

                        while (in_array($needle, $shifted, false)) {
                            array_shift($shifted);
                        }
                        /** @psalm-check-type-exact $shifted = list<string> */

                        $found = in_array($needle, $assigned, true);
                        $assigned = explode(",", $needle, -1);
                        if ($found) {
                            /** @psalm-check-type-exact $assigned = list<string> */
                            echo count($assigned);
                        }
                    }',
            ],
            'arrayChangedByTheConditionThatFoundAValueInItMayBeEmpty' => [
                'code' => '<?php
                    /**
                     * @param list<string> $excluded
                     * @param list<string> $values
                     */
                    function test(array $excluded, array $values, string $needle): void {
                        if (!in_array($needle, $excluded, true)
                            && in_array($needle, $values, true)
                            && array_pop($values) === $needle
                        ) {
                            /** @psalm-check-type-exact $values = list<string> */
                            echo count($values);
                        }
                    }',
            ],
            'arrayChangedByTheConditionThatDidNotMissAValueInItMayBeEmpty' => [
                'code' => '<?php
                    /**
                     * @param list<string> $excluded
                     * @param list<string> $values
                     */
                    function test(array $excluded, array $values, string $needle): void {
                        if (in_array($needle, $excluded, true)
                            || !in_array($needle, $values, true)
                            || array_pop($values) !== $needle
                        ) {
                            return;
                        }
                        /** @psalm-check-type-exact $values = list<string> */
                        echo count($values);
                    }',
            ],
            'valueFoundInAnArrayTheConditionChangesIsNarrowed' => [
                'code' => '<?php
                    /**
                     * @param "a"|"b"|"c" $needle
                     * @param list<"a"|"b"> $values
                     */
                    function test(array $values, string $needle): void {
                        if (in_array($needle, $values, true)
                            && array_pop($values) === "a"
                            && !in_array($needle, $values, true)
                        ) {
                            /** @psalm-check-type-exact $needle = "a"|"b" */
                            echo $needle;
                        }
                    }',
            ],
            'arrayOfAnotherKeyThanTheOneThatHeldTheValueMayBeEmpty' => [
                'code' => '<?php
                    /** @param array<int, list<string>> $lists */
                    function test(array $lists, int $key, string $needle): void {
                        $found = isset($lists[$key]) && in_array($needle, $lists[$key], true);
                        $key++;
                        if ($found && isset($lists[$key])) {
                            $list = $lists[$key];
                            /** @psalm-check-type-exact $list = list<string> */
                            echo count($list);
                        }
                    }',
            ],
            'valueIdenticalToAnItemStaysNarrowedOnceItsKeyChanges' => [
                'code' => '<?php
                    /** @param array<string, string> $map */
                    function test(array $map, ?string $value, string $key, string $other): int {
                        $same = $value === $map[$key];
                        $key = $other;
                        return $same ? strlen($value) + strlen($key) : 0;
                    }',
            ],
            'twoValuesInTheSameArrayAreNotRedundant' => [
                'code' => '<?php
                    /** @param list<string> $list */
                    function test(array $list, string $a, string $b): void {
                        if (in_array($a, $list, true) && in_array($b, $list, true)) {
                            echo 1;
                        }

                        if (in_array($a, $list, false)) {
                            if (in_array($b, $list, false)) {
                                echo 2;
                            }
                        } elseif (in_array($b, $list, false)) {
                            echo 3;
                        }

                        if ($list !== [] && in_array($a, $list, false)) {
                            echo 4;
                        }
                    }',
            ],
            'inArrayDoesNotOverNarrowWhenNeedleNotSingletonOrStrictUnknown' => [
                'code' => '<?php
                    /**
                     * @param list<string|null> $a
                     * @param list<string|null> $b
                     * @param list<float> $c
                     */
                    function test(array $a, array $b, array $c, bool $strict, ?string $needle): void {
                        if (!in_array(null, $a, $strict)) {
                            /** @psalm-check-type-exact $a = list<null|string> */
                            echo count($a);
                        }

                        if (!in_array($needle, $b, true)) {
                            /** @psalm-check-type-exact $b = list<null|string> */
                            echo count($b);
                        }

                        if (!in_array(NAN, $c, true)) {
                            /** @psalm-check-type-exact $c = list<float> */
                            echo count($c);
                        }
                    }',
            ],
            'inArrayMultiLiteralNeedleDoesNotNarrowHaystack' => [
                'code' => '<?php
                    /**
                     * @param \'a\'|\'b\' $x
                     * @param list<\'a\'|\'b\'> $arr
                     */
                    function f(string $x, array $arr): void {
                        if (!in_array($x, $arr, true)) {
                            /** @psalm-check-type-exact $arr = list<\'a\'|\'b\'> */
                            echo count($arr);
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
            'notInArrayOfADocblockListStillRefinesTheSignature' => [
                'code' => '<?php
                    /** @param list{0?: 1|2, 1?: 1|2} $list */
                    function test(array $list): void {
                        if (!in_array(1, $list, true) && array_is_list($list)) {
                            echo count($list);
                        }
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'strictInArrayOfNonEmptyArraysOfUnrelatedValuesIsImpossible' => [
                'code' => '<?php
                    final class FA {}
                    final class FB {}

                    /**
                     * @param non-empty-array<FA> $fa
                     * @param list<non-empty-array<FB>> $fbs
                     */
                    function f(array $fa, array $fbs): void {
                        if (in_array($fa, $fbs, true)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'typeNotChangedAfterNegatedAssertionAgainstUnsealedArrayOfMixed' => [
                'code' => '<?php
                    /**
                     * @param int|null $x
                     * @param non-empty-list<mixed> $y
                     * @return int
                     */
                    function assertInArray($x, $y) {
                        if (!in_array($x, $y, true)) {
                            return $x;
                        }
                        throw new \Exception();
                    }
                ',
                'error_message' => 'NullableReturnStatement',
            ],
            'typeNotChangedAfterNegatedAssertionAgainstUnsealedArrayOfUnionType' => [
                'code' => '<?php
                    /**
                     * @param int|null $x
                     * @param non-empty-list<int|null> $y
                     * @return int
                     */
                    function assertInArray($x, $y) {
                        if (!in_array($x, $y, true)) {
                            return $x;
                        }
                        throw new \Exception();
                    }
                ',
                'error_message' => 'NullableReturnStatement',
            ],
            'initialTypeRemainsOutsideOfAssertion' => [
                'code' => '<?php
                    /**
                     * @param int|bool $x
                     * @param non-empty-list<int|string> $y
                     * @return int
                     */
                    function assertInArray($x, $y) {
                        if (in_array($x, $y, true)) {
                            throw new Exception();
                        }
                        return $x;
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32 - The inferred type \'bool|int\' does not match the declared return type \'int\' for assertInArray',
            ],
            'initialTypeRemainsWithinTheNegatedAssertion' => [
                'code' => '<?php
                    /**
                     * @param int|bool $x
                     * @param non-empty-list<int|string> $y
                     * @return int
                     */
                    function assertInArray($x, $y) {
                        if (!in_array($x, $y, true)) {
                            return $x;
                        }
                        throw new Exception();
                    }',
                'error_message' => 'PossiblyInvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36 - The inferred type \'bool|int\' does not match the declared return type \'int\' for assertInArray',
            ],
            'assertInArrayOfNotIntersectingTypeTriggersTypeContradiction' => [
                'code' => '<?php
                    /**
                     * @param int $x
                     * @param list<string> $y
                     * @return int
                     */
                    function assertInArray($x, $y) {
                        if (in_array($x, $y, true)) {
                            throw new \Exception();
                        }

                        return $x;
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Operand of type false is always falsy',
            ],
            'assertNegatedInArrayOfNotIntersectingTypeTriggersRedundantCondition' => [
                'code' => '<?php
                    /**
                     * @param int $x
                     * @param list<string> $y
                     * @return int
                     */
                    function assertInArray($x, $y) {
                        if (!in_array($x, $y, true)) {
                            return $x;
                        }

                        throw new \Exception();
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Operand of type true is always truthy',
            ],
            'strictInArrayWithDisjointTemplateBoundIsImpossible' => [
                'code' => '<?php
                    /**
                     * @template T of "asc"
                     * @param T $a
                     * @param list<"zz"> $allowed
                     */
                    function f(string $a, array $allowed): void {
                        if (in_array($a, $allowed, true)) {
                            echo $a;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Operand of type false is always falsy',
            ],
            'assertInArrayOfNotIntersectingTypeTriggersDocblockTypeContradiction' => [
                'code' => '<?php
                    /**
                     * @param int $x
                     * @param list<string> $y
                     * @return string
                     */
                    function assertInArray($x, $y) {
                        if (in_array($x, $y, true)) {
                            return $x;
                        }

                        throw new \Exception();
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Operand of type false is always falsy',
            ],
            'assertInArrayOfNotIntersectingTypeReturnsTriggersDocblockTypeContradiction' => [
                'code' => '<?php
                    /**
                     * @param int $x
                     * @param list<string> $y
                     * @return string
                     */
                    function assertInArray($x, $y) {
                        if (in_array($x, $y, true)) {
                            return $x;
                        }

                        throw new \Exception();
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Operand of type false is always falsy',
            ],
            'boolIsAlwaysInAnArrayOfTrueAndFalse' => [
                'code' => '<?php
                    function test(bool $a): void {
                        if (in_array($a, [true, false], true)) {
                            echo "always";
                        }
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inArrayDetectType' => [
                'code' => '<?php
                    function x($foo, string $bar): void {
                        if (!in_array($foo, [$bar], true)) {
                            throw new Exception();
                        }

                        if (is_string($foo)) {}
                    }',
                // foo is always string
                'error_message' => 'RedundantCondition',
            ],
            'inArrayRemoveInvalid' => [
                'code' => '<?php
                    function x(?string $foo, int $bar): void {
                        if (!in_array($foo, [$bar], true)) {
                            throw new Exception();
                        }
                    }',
                // Type null|string is never int
                'error_message' => 'RedundantCondition',
            ],
            'inArrayNullStrictDoesNotExcludeEmptyString' => [
                'code' => '<?php
                    /** @param list<non-empty-string> $s */
                    function takesNonEmptyStrings(array $s): void {}

                    /** @param list<string|null> $arr */
                    function test(array $arr): void {
                        if (in_array(null, $arr, true)) {
                            throw new \Exception();
                        }

                        takesNonEmptyStrings($arr);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'arrayWithoutDuplicatesOfAListMayBeEmpty' => [
                'code' => '<?php
                    /**
                     * @param list<non-empty-string> $groups
                     * @return non-empty-list<non-empty-string>
                     */
                    function unique(array $groups): array {
                        $unique = [];
                        foreach ($groups as $group) {
                            if (in_array($group, $unique, true)) {
                                continue;
                            }
                            $unique[] = $group;
                        }
                        return $unique;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'arrayWithoutDuplicatesNorAnIgnoredValueMayBeEmpty' => [
                'code' => '<?php
                    /**
                     * @param non-empty-list<non-empty-string> $groups
                     * @return non-empty-list<non-empty-string>
                     */
                    function unique(array $groups): array {
                        $unique = [];
                        foreach ($groups as $group) {
                            if ($group === "x" || in_array($group, $unique, true)) {
                                continue;
                            }
                            $unique[] = $group;
                        }
                        return $unique;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'notInAListAlwaysHoldingTheValueIsImpossible' => [
                'code' => '<?php
                    /**
                     * @param \'a\'|\'b\' $field
                     * @param array{\'a\', \'b\', int} $list
                     */
                    function f(string $field, array $list): void {
                        if (!in_array($field, $list, true)) {
                            echo \'x\';
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'inArrayMultiLiteralIntNeedleChecksConstantList' => [
                'code' => '<?php
                    class LoadChecker {
                        private const AVAILABLE = [0, 1, 2];

                        /** @param 0|1|2 $load */
                        public function check(int $load): void {
                            if (!in_array($load, self::AVAILABLE, true)) {
                                throw new \InvalidArgumentException();
                            }
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
        ];
    }
}
