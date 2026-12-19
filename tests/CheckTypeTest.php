<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class CheckTypeTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        yield 'allowSubtype' => [
            'code' => '<?php
                /** @psalm-check-type $foo = int */
                $foo = 1;
            ',
        ];
        yield 'allowNamespace' => [
            'code' => '<?php

                namespace X;

                final class A {}

                $_a = new A();
                /** @psalm-check-type-exact $_a = A */',
        ];
        yield 'allowImport' => [
            'code' => '<?php

                namespace X;

                use \stdClass;

                $_a = new stdClass();
                /** @psalm-check-type-exact $_a = \stdClass */',
        ];
        yield 'allowFloatIntForAnInexactCheckOfFloat' => [
            'code' => '<?php
                /** @param int|float $x */
                function f($x): void {
                    /** @psalm-check-type $x = float */;
                }
            ',
        ];
        yield 'allowExactFloatInt' => [
            'code' => '<?php
                /** @param int|float $x */
                function f($x): void {
                    /** @psalm-check-type-exact $x = float|int */;
                }
            ',
        ];
        yield 'allowExactFloat' => [
            'code' => '<?php
                function f(float $x): void {
                    /** @psalm-check-type-exact $x = float */;
                }
            ',
        ];
        yield 'allowExactTypeOfValuesHoldingTypeVariables' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $value */
                    public function __construct(public mixed $value) {}
                }

                /** @template T */
                final class Coll {
                    /** @var list<T> */
                    public array $items = [];

                    /** @param T $item */
                    public function __construct(mixed $item) {
                        $this->items[] = $item;
                    }

                    /** @param T $item */
                    public function add(mixed $item): void {
                        $this->items[] = $item;
                    }
                }

                /**
                 * @template T
                 * @param Box<T> $box
                 * @return list<T>
                 */
                function wrap(Box $box): array {
                    return [$box->value];
                }

                function f(): void {
                    $x = wrap(new Box("a"));
                    /** @psalm-check-type-exact $x = list<\'a\'> */;
                    /** @psalm-check-type $x = list<string> */;

                    $b = new Box("a");
                    /** @psalm-check-type-exact $b = Box<\'a\'> */;

                    $c = new Coll(1);
                    $c->add("s");
                    /** @psalm-check-type-exact $c = Coll<1|\'s\'> */;
                }
            ',
            'assertions' => [],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'checkOfAValueHoldingATypeVariableLeavesItOpenToLaterBounds' => [
            'code' => '<?php
                /** @template T */
                final class Coll {
                    /** @var list<T> */
                    public array $items = [];

                    /** @param T $item */
                    public function __construct(mixed $item) {
                        $this->items[] = $item;
                    }

                    /** @param T $item */
                    public function add(mixed $item): void {
                        $this->items[] = $item;
                    }
                }

                $c = new Coll(1);
                /** @psalm-check-type-exact $c = Coll<1> */;
                $c->add("s");
                /** @psalm-check-type-exact $c = Coll<1|\'s\'> */;
                $items = $c->items;
            ',
            'assertions' => [
                '$items===' => "list<`_0:'s'|1>",
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];
        yield 'allowType' => [
            'code' => '<?php
                namespace X;

                /** @psalm-type A = int|string */

                $_a = 1;
                /** @psalm-check-type $_a = A */',
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        yield 'checkType' => [
            'code' => '<?php
                $foo = 1;
                /** @psalm-check-type $foo = 2 */;
            ',
            'error_message' => 'CheckType',
        ];
        yield 'checkTypeExact' => [
            'code' => '<?php
                /** @psalm-check-type-exact $foo = int */
                $foo = 1;
            ',
            'error_message' => 'CheckType',
        ];
        yield 'checkTypeExactFloatForFloatInt' => [
            'code' => '<?php
                /** @param int|float $x */
                function f($x): void {
                    /** @psalm-check-type-exact $x = float */;
                }
            ',
            'error_message' => 'Checked variable $x = float does not match $x = float|int',
        ];
        yield 'checkTypeExactFloatIntForFloat' => [
            'code' => '<?php
                function f(float $x): void {
                    /** @psalm-check-type-exact $x = float|int */;
                }
            ',
            'error_message' => 'Checked variable $x = float|int does not match $x = float',
        ];
        yield 'checkTypeExactIntForFloatInt' => [
            'code' => '<?php
                /** @param int|float $x */
                function f($x): void {
                    /** @psalm-check-type-exact $x = int */;
                }
            ',
            'error_message' => 'Checked variable $x = int does not match $x = float|int',
        ];
        yield 'checkTypeExactOfAListHoldingATypeVariable' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $value */
                    public function __construct(public mixed $value) {}
                }

                /** @template T */
                final class Coll {
                    /** @var list<T> */
                    public array $items = [];

                    /** @param T $item */
                    public function __construct(mixed $item) {
                        $this->items[] = $item;
                    }

                    /** @param T $item */
                    public function add(mixed $item): void {
                        $this->items[] = $item;
                    }
                }

                /**
                 * @template T
                 * @param Box<T> $box
                 * @return list<T>
                 */
                function wrap(Box $box): array {
                    return [$box->value];
                }

                function f(): void {
                    $x = wrap(new Box("a"));
                    /** @psalm-check-type-exact $x = list<int> */;
                }
            ',
            'error_message' => 'Checked variable $x = list<int> does not match $x = list<\'a',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
        yield 'checkTypeOfAListHoldingATypeVariable' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $value */
                    public function __construct(public mixed $value) {}
                }

                /** @template T */
                final class Coll {
                    /** @var list<T> */
                    public array $items = [];

                    /** @param T $item */
                    public function __construct(mixed $item) {
                        $this->items[] = $item;
                    }

                    /** @param T $item */
                    public function add(mixed $item): void {
                        $this->items[] = $item;
                    }
                }

                /**
                 * @template T
                 * @param Box<T> $box
                 * @return list<T>
                 */
                function wrap(Box $box): array {
                    return [$box->value];
                }

                function f(): void {
                    $x = wrap(new Box("a"));
                    /** @psalm-check-type $x = list<int> */;
                }
            ',
            'error_message' => 'Checked variable $x = list<int> does not match $x = list<\'a',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
        yield 'checkTypeExactOfAnObjectHoldingATypeVariable' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $value */
                    public function __construct(public mixed $value) {}
                }

                /** @template T */
                final class Coll {
                    /** @var list<T> */
                    public array $items = [];

                    /** @param T $item */
                    public function __construct(mixed $item) {
                        $this->items[] = $item;
                    }

                    /** @param T $item */
                    public function add(mixed $item): void {
                        $this->items[] = $item;
                    }
                }

                /**
                 * @template T
                 * @param Box<T> $box
                 * @return list<T>
                 */
                function wrap(Box $box): array {
                    return [$box->value];
                }

                function f(): void {
                    $b = new Box("a");
                    /** @psalm-check-type-exact $b = Box<int> */;
                }
            ',
            'error_message' => 'Checked variable $b = Box<int> does not match $b = Box<\'a',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
        yield 'checkTypeExactOfAnObjectWithATypeVariableBoundAfterItsConstruction' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $value */
                    public function __construct(public mixed $value) {}
                }

                /** @template T */
                final class Coll {
                    /** @var list<T> */
                    public array $items = [];

                    /** @param T $item */
                    public function __construct(mixed $item) {
                        $this->items[] = $item;
                    }

                    /** @param T $item */
                    public function add(mixed $item): void {
                        $this->items[] = $item;
                    }
                }

                /**
                 * @template T
                 * @param Box<T> $box
                 * @return list<T>
                 */
                function wrap(Box $box): array {
                    return [$box->value];
                }

                function f(): void {
                    $c = new Coll(1);
                    $c->add("s");
                    /** @psalm-check-type-exact $c = Coll<1> */;
                }
            ',
            'error_message' => 'Checked variable $c = Coll<1> does not match $c = Coll<\'s\'|1',
            'error_levels' => [],
            'php_version' => '8.0',
        ];
        yield 'checkMultipleTypesFirstCorrect' => [
            'code' => '<?php
                $foo = 1;
                $bar = 2;
                /**
                 * @psalm-check-type $foo = 1
                 * @psalm-check-type $bar = 3
                 */;
            ',
            'error_message' => 'CheckType',
        ];
        yield 'possiblyUnset' => [
            'code' => '<?php
                try {
                    $foo = 1;
                } catch (Exception $_) {
                }
                /** @psalm-check-type $foo = 1 */;
            ',
            'error_message' => 'Checked variable $foo = 1 does not match $foo? = 1',
        ];
        yield 'notPossiblyUnset' => [
            'code' => '<?php
                $foo = 1;
                /** @psalm-check-type $foo? = 1 */;
            ',
            'error_message' => 'Checked variable $foo? = 1 does not match $foo = 1',
        ];
        yield 'invalidIncompleteSyntax' => [
            'code' => '<?php
                /** @psalm-check-type */
            ',
            'error_message' => 'InvalidDocblock',
        ];
        yield 'invalidIncompleteSyntaxNoVar' => [
            'code' => '<?php
                /** @psalm-check-type = 1 */
            ',
            'error_message' => 'InvalidDocblock',
        ];
        yield 'invalidIncompleteSyntaxNoType' => [
            'code' => '<?php
                /** @psalm-check-type $var = */
            ',
            'error_message' => 'InvalidDocblock',
        ];
    }
}
