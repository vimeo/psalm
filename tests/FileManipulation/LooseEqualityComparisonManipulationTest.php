<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Config;
use Psalm\Tests\TestConfig;

use function array_replace;

final class LooseEqualityComparisonManipulationTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        $configure = static function (TestConfig $config): void {
            $config->setCustomErrorLevel('LooseEqualityComparison', Config::REPORT_ERROR);
        };
        $fix = [
            'issues_to_fix' => ['LooseEqualityComparison'],
            'safe_types' => true,
            'allow_backwards_incompatible_changes' => true,
            'other_files' => [],
            'configure' => $configure,
        ];
        $fix_trusting_docblocks = array_replace($fix, ['safe_types' => false]);

        return [
            'floatThatMayBeAnIntADocblockAccepts' => [
                'input' => '<?php
                    /** @param float $price */
                    function f($price, float $native): bool {
                        return $price == 1.0 || $price * 2 == 10.0 || $native == 1.5 || round($native) == 2.0;
                    }',
                'output' => '<?php
                    /** @param float $price */
                    function f($price, float $native): bool {
                        return $price == 1.0 || $price * 2 == 10.0 || $native == 1.5 || round($native) == 2.0;
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'sameScalarKinds' => [
                'input' => '<?php
                    function f(int $i, float $f, bool $b, string $s): void {
                        if ($i == 0) {}
                        if ($i != $i + 1) {}
                        if ($i <> 2) {}
                        if ($f == 1.5) {}
                        if ($b == true) {}
                        if ($s == "abc") {}
                        if ("" != $s) {}
                        if ($s == Foo::class) {}
                    }
                    final class Foo {}',
                'output' => '<?php
                    function f(int $i, float $f, bool $b, string $s): void {
                        if ($i === 0) {}
                        if ($i !== $i + 1) {}
                        if ($i !== 2) {}
                        if ($f == 1.5) {}
                        if ($b === true) {}
                        if ($s === "abc") {}
                        if ("" !== $s) {}
                        if ($s === Foo::class) {}
                    }
                    final class Foo {}',
                'php_version' => '8.0',
                ...$fix,
            ],
            'stringsBeforePhp8' => [
                'input' => '<?php
                    final class Foo {}
                    /** @param class-string $c */
                    function f(int $i, string $s, ?string $n, string $c): void {
                        if ($i == 0) {}
                        if ($s == "abc") {}
                        if ("" != $s) {}
                        if ($n == "abc") {}
                        if ($c == Foo::class) {}
                    }',
                'output' => '<?php
                    final class Foo {}
                    /** @param class-string $c */
                    function f(int $i, string $s, ?string $n, string $c): void {
                        if ($i === 0) {}
                        if ($s == "abc") {}
                        if ("" != $s) {}
                        if ($n == "abc") {}
                        if ($c == Foo::class) {}
                    }',
                'php_version' => '7.4',
                ...$fix,
            ],
            'onlyTheOperatorChanges' => [
                'input' => '<?php
                    function f(int $a, int $b, string $s): bool {
                        return $a==$b
                            || ($a + 1) == ($b)
                            || (($a)) != (($b))
                            || $a /* == */ == /* != */ $b
                            || $a // ==
                                <> # !=
                                $b
                            || ($a == $b) == ($s == "==")
                            || "a == b" == $s
                            || f($a == 1 ? 2 : 3, $b, $s) == false;
                    }',
                'output' => '<?php
                    function f(int $a, int $b, string $s): bool {
                        return $a===$b
                            || ($a + 1) === ($b)
                            || (($a)) !== (($b))
                            || $a /* == */ === /* != */ $b
                            || $a // ==
                                !== # !=
                                $b
                            || ($a === $b) === ($s === "==")
                            || "a == b" === $s
                            || f($a === 1 ? 2 : 3, $b, $s) === false;
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'crlfLineEndings' => [
                'input' => "<?php\r\n"
                    . "function f(int \$a, int \$b): bool {\r\n"
                    . "    return \$a // ==\r\n"
                    . "        <> \$b\r\n"
                    . "        || (\$a) == /* != */ (\$b);\r\n"
                    . "}\r\n",
                'output' => "<?php\r\n"
                    . "function f(int \$a, int \$b): bool {\r\n"
                    . "    return \$a // ==\r\n"
                    . "        !== \$b\r\n"
                    . "        || (\$a) === /* != */ (\$b);\r\n"
                    . "}\r\n",
                'php_version' => '8.0',
                ...$fix,
            ],
            'nullAndWordsAndObjects' => [
                'input' => '<?php
                    final class Foo {}
                    /** @param class-string $c */
                    function f(?string $s, ?Foo $o, ?DateTimeImmutable $d, Closure $fn, string $c, object $any): void {
                        if ($s == "abc") {}
                        if ($o == null) {}
                        if (null != $d) {}
                        if ($fn == null) {}
                        if ($c == get_class($any)) {}
                        if ($c == $s) {}
                    }',
                'output' => '<?php
                    final class Foo {}
                    /** @param class-string $c */
                    function f(?string $s, ?Foo $o, ?DateTimeImmutable $d, Closure $fn, string $c, object $any): void {
                        if ($s === "abc") {}
                        if ($o === null) {}
                        if (null !== $d) {}
                        if ($fn === null) {}
                        if ($c == get_class($any)) {}
                        if ($c == $s) {}
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'enums' => [
                'input' => '<?php
                    enum Suit { case Hearts; case Spades; }
                    interface HasName {}
                    enum Level: int implements HasName { case Low = 0; }
                    function f(Suit $a, ?Suit $b, Level $l, HasName $n): void {
                        if ($a == Suit::Hearts) {}
                        if ($a != $b) {}
                        if ($b == null) {}
                        if ($l == Level::Low) {}
                        if ($l == 0) {}
                        if ($n == Level::Low) {}
                    }',
                'output' => '<?php
                    enum Suit { case Hearts; case Spades; }
                    interface HasName {}
                    enum Level: int implements HasName { case Low = 0; }
                    function f(Suit $a, ?Suit $b, Level $l, HasName $n): void {
                        if ($a === Suit::Hearts) {}
                        if ($a !== $b) {}
                        if ($b === null) {}
                        if ($l === Level::Low) {}
                        if ($l == 0) {}
                        if ($n == Level::Low) {}
                    }',
                'php_version' => '8.1',
                ...$fix,
            ],
            'comparisonsWhoseResultCanChange' => [
                'input' => '<?php
                    final class Point { public int $x = 0; }
                    /**
                     * @param numeric-string $n
                     * @param float $docblock_float
                     * @param array<string, int> $map
                     * @param mixed $m
                     * @param array-key $k
                     * @param scalar $sc
                     */
                    function f(
                        int $i, float $f, bool $b, string $s, ?int $ni, ?string $ns, array $arr, $n, $docblock_float,
                        Point $p, array $map, $m, $k, $sc, int|string $u, object $o
                    ): void {
                        if ($i == $s) {}
                        if ($i == $f) {}
                        if ($i == $b) {}
                        if ($i == null) {}
                        if ($ni == $i) {}
                        if ($ni == null) {}
                        if ($s == $ns) {}
                        if ($s == "1") {}
                        if ($s == "1e1") {}
                        if ($s == " 1") {}
                        if ($s == "1 ") {}
                        if ($s == $s . "x") {}
                        if ($s == $n) {}
                        if ($ns == "") {}
                        if ($ns == null) {}
                        if ($arr == $map) {}
                        if ($arr == []) {}
                        if ($arr != null) {}
                        if ($docblock_float == 1.0) {}
                        if ($p == $p) {}
                        if ($p == $o) {}
                        if ($p == true) {}
                        if ($m == 1) {}
                        if ($k == 1) {}
                        if ($sc == "a") {}
                        if ($u == "a") {}
                        if ($b == null) {}
                        if ($f == null) {}
                    }',
                'output' => '<?php
                    final class Point { public int $x = 0; }
                    /**
                     * @param numeric-string $n
                     * @param float $docblock_float
                     * @param array<string, int> $map
                     * @param mixed $m
                     * @param array-key $k
                     * @param scalar $sc
                     */
                    function f(
                        int $i, float $f, bool $b, string $s, ?int $ni, ?string $ns, array $arr, $n, $docblock_float,
                        Point $p, array $map, $m, $k, $sc, int|string $u, object $o
                    ): void {
                        if ($i == $s) {}
                        if ($i == $f) {}
                        if ($i == $b) {}
                        if ($i == null) {}
                        if ($ni == $i) {}
                        if ($ni == null) {}
                        if ($s == $ns) {}
                        if ($s == "1") {}
                        if ($s == "1e1") {}
                        if ($s == " 1") {}
                        if ($s == "1 ") {}
                        if ($s == $s . "x") {}
                        if ($s == $n) {}
                        if ($ns == "") {}
                        if ($ns == null) {}
                        if ($arr == $map) {}
                        if ($arr == []) {}
                        if ($arr != null) {}
                        if ($docblock_float == 1.0) {}
                        if ($p == $p) {}
                        if ($p == $o) {}
                        if ($p == true) {}
                        if ($m == 1) {}
                        if ($k == 1) {}
                        if ($sc == "a") {}
                        if ($u == "a") {}
                        if ($b == null) {}
                        if ($f == null) {}
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'offsetThatMayBeMissing' => [
                'input' => '<?php
                    final class Row { public int $id = 0; }
                    /**
                     * @param array<string, int> $counts
                     * @param array<string, string> $row
                     * @param array{id: int, name?: string} $shape
                     * @param list<Row> $rows
                     * @param non-empty-list<int> $ints
                     */
                    function f(array $counts, array $row, array $shape, array $rows, array $ints, string $k): void {
                        if ($counts["a"] == 0) {}
                        if ($counts[$k] != 1) {}
                        if ($row["name"] == "") {}
                        if ($row["status"] == "active") {}
                        if (@$row["status"] == "active") {}
                        if (@$counts["a"] == 0) {}
                        if ($shape["id"] == 0) {}
                        if ($shape["name"] == "") {}
                        if ($rows[0]->id == 0) {}
                        if ($ints[0] == 0) {}
                        if ($ints[1] == 0) {}
                        if (isset($counts["b"]) && $counts["b"] == 0) {}
                        if (($counts["c"] ?? 0) == 0) {}
                        if ((int) $counts["d"] == 0) {}
                    }',
                'output' => '<?php
                    final class Row { public int $id = 0; }
                    /**
                     * @param array<string, int> $counts
                     * @param array<string, string> $row
                     * @param array{id: int, name?: string} $shape
                     * @param list<Row> $rows
                     * @param non-empty-list<int> $ints
                     */
                    function f(array $counts, array $row, array $shape, array $rows, array $ints, string $k): void {
                        if ($counts["a"] == 0) {}
                        if ($counts[$k] != 1) {}
                        if ($row["name"] == "") {}
                        if ($row["status"] === "active") {}
                        if (@$row["status"] === "active") {}
                        if (@$counts["a"] == 0) {}
                        if ($shape["id"] === 0) {}
                        if ($shape["name"] == "") {}
                        if ($rows[0]->id == 0) {}
                        if ($ints[0] === 0) {}
                        if ($ints[1] == 0) {}
                        if (isset($counts["b"]) && $counts["b"] === 0) {}
                        if (($counts["c"] ?? 0) === 0) {}
                        if ((int) $counts["d"] === 0) {}
                    }',
                'php_version' => '8.0',
                ...$fix_trusting_docblocks,
            ],
            'safeTypesKeepAPropertyTypedByADocblock' => [
                'input' => '<?php
                    final class User {
                        /** @var int */
                        public $verified = 0;
                        public function isVerified(): bool {
                            return $this->verified == 1;
                        }
                    }',
                'output' => '<?php
                    final class User {
                        /** @var int */
                        public $verified = 0;
                        public function isVerified(): bool {
                            return $this->verified == 1;
                        }
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'withoutSafeTypesReplaceAPropertyTypedByADocblock' => [
                'input' => '<?php
                    final class User {
                        /** @var int */
                        public $verified = 0;
                        public function isVerified(): bool {
                            return $this->verified == 1;
                        }
                    }',
                'output' => '<?php
                    final class User {
                        /** @var int */
                        public $verified = 0;
                        public function isVerified(): bool {
                            return $this->verified === 1;
                        }
                    }',
                'php_version' => '8.0',
                ...$fix_trusting_docblocks,
            ],
            'safeTypesKeepTypesFromDocblocks' => [
                'input' => '<?php
                    /**
                     * @property int $magic
                     * @method int magicMethod()
                     */
                    final class A {
                        /** @var int */
                        public $property = 0;
                        /** @var int */
                        public static $static = 0;
                        public function __get(string $name): mixed { return $name; }
                        public function __call(string $name, array $args): mixed { return $name; }
                        /** @return int */
                        public function method() { return $this->property; }
                    }
                    /**
                     * @param int $int
                     * @param int|string $union
                     * @param "a"|"b" $literal
                     * @param array{id: int} $row
                     * @param list<int> $ids
                     */
                    function f(A $a, $int, $union, string $literal, string $string, array $row, array $ids, int $native): void {
                        if ($a->property == 1) {}
                        if (A::$static == 1) {}
                        if ($a->magic == 1) {}
                        if ($a->magicMethod() == 1) {}
                        if ($a->method() == 1) {}
                        if ($int == 1) {}
                        if (1 != $int) {}
                        if ($native <> $int) {}
                        if ($literal == $string) {}
                        if ($row["id"] == 1) {}
                        foreach ($ids as $id) {
                            if ($id == 1) {}
                        }
                        $assigned = $int;
                        if ($assigned == 1) {}
                        if (max($int, 1) == 1) {}
                        if (!is_string($union) && $union == 1) {}
                        if ($int > 0 && $int == 1) {}
                        if ($int && $int == 1) {}
                        /** @var int $annotated */
                        $annotated = json_decode("1");
                        if ($annotated == 1) {}
                    }',
                'output' => '<?php
                    /**
                     * @property int $magic
                     * @method int magicMethod()
                     */
                    final class A {
                        /** @var int */
                        public $property = 0;
                        /** @var int */
                        public static $static = 0;
                        public function __get(string $name): mixed { return $name; }
                        public function __call(string $name, array $args): mixed { return $name; }
                        /** @return int */
                        public function method() { return $this->property; }
                    }
                    /**
                     * @param int $int
                     * @param int|string $union
                     * @param "a"|"b" $literal
                     * @param array{id: int} $row
                     * @param list<int> $ids
                     */
                    function f(A $a, $int, $union, string $literal, string $string, array $row, array $ids, int $native): void {
                        if ($a->property == 1) {}
                        if (A::$static == 1) {}
                        if ($a->magic == 1) {}
                        if ($a->magicMethod() == 1) {}
                        if ($a->method() == 1) {}
                        if ($int == 1) {}
                        if (1 != $int) {}
                        if ($native <> $int) {}
                        if ($literal == $string) {}
                        if ($row["id"] == 1) {}
                        foreach ($ids as $id) {
                            if ($id == 1) {}
                        }
                        $assigned = $int;
                        if ($assigned == 1) {}
                        if (max($int, 1) == 1) {}
                        if (!is_string($union) && $union == 1) {}
                        if ($int > 0 && $int == 1) {}
                        if ($int && $int == 1) {}
                        /** @var int $annotated */
                        $annotated = json_decode("1");
                        if ($annotated == 1) {}
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'safeTypesReplaceTypesPhpGuarantees' => [
                'input' => '<?php
                    /**
                     * @param int $int
                     * @param string $string
                     * @param "a"|"b" $literal
                     * @param array<string, int> $counts
                     */
                    function f($int, $string, $literal, array $counts, mixed $mixed, int $native, string $text): void {
                        if ($native == 1) {}
                        if (count($counts) == 1) {}
                        if (is_int($int) && $int == 1) {}
                        if (is_int($mixed) && $mixed == 1) {}
                        if ($mixed === 1 && $mixed == 1) {}
                        if ((int) $int == 1) {}
                        if ((int) $counts["a"] == 1) {}
                        if ((bool) $int == true) {}
                        if ((string) $string == "abc") {}
                        if ((string) $literal == $text) {}
                        if ($text . $string == "abc") {}
                        if ($int % 2 == 1) {}
                        $int = 5;
                        if ($int == 5) {}
                    }',
                'output' => '<?php
                    /**
                     * @param int $int
                     * @param string $string
                     * @param "a"|"b" $literal
                     * @param array<string, int> $counts
                     */
                    function f($int, $string, $literal, array $counts, mixed $mixed, int $native, string $text): void {
                        if ($native === 1) {}
                        if (count($counts) === 1) {}
                        if (is_int($int) && $int === 1) {}
                        if (is_int($mixed) && $mixed === 1) {}
                        if ($mixed === 1 && $mixed === 1) {}
                        if ((int) $int === 1) {}
                        if ((int) $counts["a"] === 1) {}
                        if ((bool) $int === true) {}
                        if ((string) $string === "abc") {}
                        if ((string) $literal == $text) {}
                        if ($text . $string === "abc") {}
                        if ($int % 2 === 1) {}
                        $int = 5;
                        if ($int === 5) {}
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'safeTypesKeepANativeTypeWiderThanTheDocblock' => [
                'input' => '<?php
                    final class A {
                        /** @var int */
                        public int|string $property = 0;
                        /** @var int */
                        public static int|string $static = 0;
                        /** @param int $param */
                        public function __construct(
                            public int|string $param,
                            /** @var int */
                            public int|string $promoted,
                            public int $native,
                        ) {}
                        /** @return int */
                        public function method(): int|string { return $this->property; }
                    }
                    /**
                     * @param int $wide
                     * @param int $nullable
                     * @param int|null $both
                     */
                    function f(A $a, int|string|bool $wide, ?int $nullable, int|string|null $both): void {
                        if ($a->property == 1) {}
                        if (A::$static == 1) {}
                        if ($a->param == 1) {}
                        if ($a->promoted == 1) {}
                        if ($a->native == 1) {}
                        if ($a->method() == 1) {}
                        if ($wide == 1) {}
                        if ($wide + 1 == 1) {}
                        if (-$wide == 1) {}
                        if (~$wide == 1) {}
                        if (max($wide, 1) == 1) {}
                        if ($wide == 1 && $wide == 1) {}
                        if ($both == 1 && $both == 1) {}
                        if (is_int($wide) && $wide == 1) {}
                        if ($nullable !== null && $nullable == 1) {}
                    }',
                'output' => '<?php
                    final class A {
                        /** @var int */
                        public int|string $property = 0;
                        /** @var int */
                        public static int|string $static = 0;
                        /** @param int $param */
                        public function __construct(
                            public int|string $param,
                            /** @var int */
                            public int|string $promoted,
                            public int $native,
                        ) {}
                        /** @return int */
                        public function method(): int|string { return $this->property; }
                    }
                    /**
                     * @param int $wide
                     * @param int $nullable
                     * @param int|null $both
                     */
                    function f(A $a, int|string|bool $wide, ?int $nullable, int|string|null $both): void {
                        if ($a->property == 1) {}
                        if (A::$static == 1) {}
                        if ($a->param == 1) {}
                        if ($a->promoted == 1) {}
                        if ($a->native === 1) {}
                        if ($a->method() == 1) {}
                        if ($wide == 1) {}
                        if ($wide + 1 == 1) {}
                        if (-$wide == 1) {}
                        if (~$wide == 1) {}
                        if (max($wide, 1) == 1) {}
                        if ($wide == 1 && $wide == 1) {}
                        if ($both == 1 && $both == 1) {}
                        if (is_int($wide) && $wide === 1) {}
                        if ($nullable !== null && $nullable === 1) {}
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'safeTypesKeepATypeAfterAGuardThatContinues' => [
                'input' => '<?php
                    /**
                     * @param int $doc
                     * @param int $wide
                     */
                    function f($doc, int|string $wide): bool {
                        if (!is_int($doc)) {
                            error_log("not an int");
                        }
                        if (!is_int($wide)) {
                            error_log("not an int");
                        }
                        return $doc == 1 || $wide == 1;
                    }
                    /** @param int $doc */
                    function afterSwitch($doc): bool {
                        switch (true) {
                            case is_int($doc):
                                break;
                            default:
                                error_log("not an int");
                        }
                        return $doc == 1;
                    }
                    /**
                     * @param int $doc
                     * @param int $wide
                     */
                    function g($doc, int|string $wide): bool {
                        if (!is_int($doc)) {
                            return false;
                        }
                        if (!is_int($wide)) {
                            throw new Exception("not an int");
                        }
                        return $doc == 1 || $wide == 1;
                    }',
                'output' => '<?php
                    /**
                     * @param int $doc
                     * @param int $wide
                     */
                    function f($doc, int|string $wide): bool {
                        if (!is_int($doc)) {
                            error_log("not an int");
                        }
                        if (!is_int($wide)) {
                            error_log("not an int");
                        }
                        return $doc == 1 || $wide == 1;
                    }
                    /** @param int $doc */
                    function afterSwitch($doc): bool {
                        switch (true) {
                            case is_int($doc):
                                break;
                            default:
                                error_log("not an int");
                        }
                        return $doc == 1;
                    }
                    /**
                     * @param int $doc
                     * @param int $wide
                     */
                    function g($doc, int|string $wide): bool {
                        if (!is_int($doc)) {
                            return false;
                        }
                        if (!is_int($wide)) {
                            throw new Exception("not an int");
                        }
                        return $doc === 1 || $wide === 1;
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'safeTypesKeepChecksWiderThanTheDocblock' => [
                'input' => '<?php
                    /**
                     * @param int $int
                     * @param array-key $key
                     * @param "a"|"b" $literal
                     * @param mixed $mixed
                     * @param Exception $object
                     */
                    function f($int, $key, $literal, $mixed, $object, string $string): void {
                        if (ctype_digit($int) && $int == 1) {}
                        if (is_scalar($int) && $int == 1) {}
                        if (is_numeric($key) && !is_string($key) && $key == 1) {}
                        if (is_string($literal) && $literal == $string) {}
                        if ((is_int($int) || is_bool($int)) && $int == 1) {}
                        if (is_scalar($int) && is_int($int) && $int == 1) {}
                        if (is_int($key) && $key == 1) {}
                        if (is_numeric($mixed) && !is_string($mixed) && !is_float($mixed) && $mixed == 1) {}
                        if ($object instanceof Exception && $object == null) {}
                    }',
                'output' => '<?php
                    /**
                     * @param int $int
                     * @param array-key $key
                     * @param "a"|"b" $literal
                     * @param mixed $mixed
                     * @param Exception $object
                     */
                    function f($int, $key, $literal, $mixed, $object, string $string): void {
                        if (ctype_digit($int) && $int == 1) {}
                        if (is_scalar($int) && $int == 1) {}
                        if (is_numeric($key) && !is_string($key) && $key == 1) {}
                        if (is_string($literal) && $literal == $string) {}
                        if ((is_int($int) || is_bool($int)) && $int == 1) {}
                        if (is_scalar($int) && is_int($int) && $int === 1) {}
                        if (is_int($key) && $key === 1) {}
                        if (is_numeric($mixed) && !is_string($mixed) && !is_float($mixed) && $mixed === 1) {}
                        if ($object instanceof Exception && $object === null) {}
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'safeTypesKeepKeysOfAnArrayADocblockTypes' => [
                'input' => '<?php
                    /**
                     * @param list<int> $list
                     * @param array{a: int} $shape
                     */
                    function f(array $list, array $shape, string $string): void {
                        foreach ($list as $key => $_) {
                            if ($key == 0) {}
                            if (is_int($key) && $key == 1) {}
                        }
                        foreach ($shape as $key => $_) {
                            if ($key == "a") {}
                            if (is_string($key) && $key == $string) {}
                        }
                        foreach ([1, 2] as $key => $_) {
                            if ($key == 0) {}
                        }
                    }',
                'output' => '<?php
                    /**
                     * @param list<int> $list
                     * @param array{a: int} $shape
                     */
                    function f(array $list, array $shape, string $string): void {
                        foreach ($list as $key => $_) {
                            if ($key == 0) {}
                            if (is_int($key) && $key === 1) {}
                        }
                        foreach ($shape as $key => $_) {
                            if ($key == "a") {}
                            if (is_string($key) && $key == $string) {}
                        }
                        foreach ([1, 2] as $key => $_) {
                            if ($key === 0) {}
                        }
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'safeTypesKeepWhatAFunctionDocblockSays' => [
                'input' => '<?php
                    /** @param-out int $x */
                    function set(mixed &$x): void { $x = json_decode("1"); }
                    /** @psalm-assert-if-true int $x */
                    function isInt(mixed $x): bool { return is_numeric($x); }
                    /** @psalm-assert-if-false int $x */
                    function isNoInt(mixed $x): bool { return !is_numeric($x); }
                    /** @psalm-assert-if-true !=null $x */
                    function isFilled(mixed $x): bool { return $x !== 0; }
                    /** @psalm-assert-if-true !~null $x */
                    function isLooselyFilled(mixed $x): bool { return $x !== 0; }
                    /** @psalm-assert-if-true ~1 $x */
                    function isOne(mixed $x): bool { return $x !== 0; }
                    /** @psalm-assert-if-true =int $x */
                    function isSmallInt(mixed $x): bool { return is_numeric($x) && $x < 9; }
                    /**
                     * @param int $wide
                     * @param list<int> $ids
                     */
                    function f(mixed $out, mixed $mixed, int|string $union, int $native, int|string $wide, array $ids, ?int $nullable): void {
                        set($out);
                        if ($out == 1) {}
                        if (isInt($mixed) && $mixed == 1) {}
                        if (!isInt($union) && $union == "abc") {}
                        if (!isNoInt($union) && $union == 1) {}
                        if (isSmallInt($union) && $union == 1) {}
                        if (isInt($wide) && $wide == 1) {}
                        if (isOne($union) && $union == 1) {}
                        if (isFilled($nullable) && $nullable == 0) {}
                        if (isLooselyFilled($nullable) && $nullable == 0) {}
                        if ($nullable !== null && $nullable == 0) {}
                        if ($union === $wide && $union == 1) {}
                        if (in_array($union, $ids, true) && $union == 1) {}
                        if (in_array($union, [1, 2], true) && $union == 1) {}
                        if ($union === $native && $union == 1) {}
                        if (isInt($native) && $native == 1) {}
                    }',
                'output' => '<?php
                    /** @param-out int $x */
                    function set(mixed &$x): void { $x = json_decode("1"); }
                    /** @psalm-assert-if-true int $x */
                    function isInt(mixed $x): bool { return is_numeric($x); }
                    /** @psalm-assert-if-false int $x */
                    function isNoInt(mixed $x): bool { return !is_numeric($x); }
                    /** @psalm-assert-if-true !=null $x */
                    function isFilled(mixed $x): bool { return $x !== 0; }
                    /** @psalm-assert-if-true !~null $x */
                    function isLooselyFilled(mixed $x): bool { return $x !== 0; }
                    /** @psalm-assert-if-true ~1 $x */
                    function isOne(mixed $x): bool { return $x !== 0; }
                    /** @psalm-assert-if-true =int $x */
                    function isSmallInt(mixed $x): bool { return is_numeric($x) && $x < 9; }
                    /**
                     * @param int $wide
                     * @param list<int> $ids
                     */
                    function f(mixed $out, mixed $mixed, int|string $union, int $native, int|string $wide, array $ids, ?int $nullable): void {
                        set($out);
                        if ($out == 1) {}
                        if (isInt($mixed) && $mixed == 1) {}
                        if (!isInt($union) && $union == "abc") {}
                        if (!isNoInt($union) && $union == 1) {}
                        if (isSmallInt($union) && $union == 1) {}
                        if (isInt($wide) && $wide == 1) {}
                        if (isOne($union) && $union == 1) {}
                        if (isFilled($nullable) && $nullable == 0) {}
                        if (isLooselyFilled($nullable) && $nullable == 0) {}
                        if ($nullable !== null && $nullable === 0) {}
                        if ($union === $wide && $union == 1) {}
                        if (in_array($union, $ids, true) && $union == 1) {}
                        if (in_array($union, [1, 2], true) && $union === 1) {}
                        if ($union === $native && $union === 1) {}
                        if (isInt($native) && $native === 1) {}
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'safeTypesKeepATypeABranchOrALoopAssigns' => [
                'input' => '<?php
                    /** @param int $wide */
                    function f(int $a, int $b, int $c, int $d, int $native, int|string $wide): void {
                        if ($native > 1) {
                            $a = $wide;
                        }
                        if ($a == 1) {}
                        echo $native > 1 ? ($d = $wide) : 0;
                        if ($d == 1) {}
                        while (rand(0, 1)) {
                            if ($b == 1) {}
                            $b = $wide;
                        }
                        if ($b == 1) {}
                        for ($i = 0; $i < 9; $i++) {
                            if ($c == 1) {}
                            $c = $native;
                        }
                        if ($c == 1) {}
                    }
                    /** @param int $wide */
                    function chain(int $a, int $b, int $c, int $d, int|string $wide): void {
                        while (rand(0, 1)) {
                            if ($a == 1) {}
                            $a = max($b, 1);
                            $b = max($c, 1);
                            $c = max($d, 1);
                            $d = max($wide, 1);
                        }
                    }
                    /** @param int $doc */
                    function g(int $a, $doc): void {
                        while (rand(0, 1)) {
                            $a = $doc;
                        }
                        if ($a == 1) {}
                    }',
                'output' => '<?php
                    /** @param int $wide */
                    function f(int $a, int $b, int $c, int $d, int $native, int|string $wide): void {
                        if ($native > 1) {
                            $a = $wide;
                        }
                        if ($a == 1) {}
                        echo $native > 1 ? ($d = $wide) : 0;
                        if ($d == 1) {}
                        while (rand(0, 1)) {
                            if ($b == 1) {}
                            $b = $wide;
                        }
                        if ($b == 1) {}
                        for ($i = 0; $i < 9; $i++) {
                            if ($c === 1) {}
                            $c = $native;
                        }
                        if ($c === 1) {}
                    }
                    /** @param int $wide */
                    function chain(int $a, int $b, int $c, int $d, int|string $wide): void {
                        while (rand(0, 1)) {
                            if ($a == 1) {}
                            $a = max($b, 1);
                            $b = max($c, 1);
                            $c = max($d, 1);
                            $d = max($wide, 1);
                        }
                    }
                    /** @param int $doc */
                    function g(int $a, $doc): void {
                        while (rand(0, 1)) {
                            $a = $doc;
                        }
                        if ($a == 1) {}
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'safeTypesKeepTypesALoopSwaps' => [
                'input' => '<?php
                    /** @param int $doc */
                    function swap(int $native, $doc): void {
                        $a = ~$native;
                        $b = ~$doc;
                        $t = ~$native;
                        while (rand(0, 1)) {
                            echo $a == 0;
                            echo $b == 0;
                            $t = $a;
                            $a = $b;
                            $b = $t;
                        }
                    }
                    /** @param int $wide */
                    function swapWhileOthersChange(int $native, int|string $wide): bool {
                        $a = $t = $last = $native;
                        $b = $wide;
                        $x = $y = 0;
                        while (rand(0, 1)) {
                            echo $x;
                            $x = $y;
                            $y = "a";
                            $last = $a;
                            $t = $a;
                            $a = $b;
                            $b = $t;
                        }
                        return $a == 0 || $b == 0 || $last == 0;
                    }
                    /** @param int $wide */
                    function swapWhileOneChanges(int $native, int|string $wide): bool {
                        $a = $t = $native;
                        $b = $wide;
                        $x = 0;
                        while (rand(0, 1)) {
                            echo $x;
                            $x = "a";
                            $t = $a;
                            $a = $b;
                            $b = $t;
                        }
                        return $a == 0 || $b == 0;
                    }',
                'output' => '<?php
                    /** @param int $doc */
                    function swap(int $native, $doc): void {
                        $a = ~$native;
                        $b = ~$doc;
                        $t = ~$native;
                        while (rand(0, 1)) {
                            echo $a == 0;
                            echo $b == 0;
                            $t = $a;
                            $a = $b;
                            $b = $t;
                        }
                    }
                    /** @param int $wide */
                    function swapWhileOthersChange(int $native, int|string $wide): bool {
                        $a = $t = $last = $native;
                        $b = $wide;
                        $x = $y = 0;
                        while (rand(0, 1)) {
                            echo $x;
                            $x = $y;
                            $y = "a";
                            $last = $a;
                            $t = $a;
                            $a = $b;
                            $b = $t;
                        }
                        return $a == 0 || $b == 0 || $last == 0;
                    }
                    /** @param int $wide */
                    function swapWhileOneChanges(int $native, int|string $wide): bool {
                        $a = $t = $native;
                        $b = $wide;
                        $x = 0;
                        while (rand(0, 1)) {
                            echo $x;
                            $x = "a";
                            $t = $a;
                            $a = $b;
                            $b = $t;
                        }
                        return $a == 0 || $b == 0;
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'keepWhatLooseEqualityNarrowedTo' => [
                'input' => '<?php
                    function f(int|string $x, int|string $y): bool {
                        if ($x == 5) {
                            return $x == 5;
                        }
                        if ($y != 5) {
                            return false;
                        }
                        return $y == 5;
                    }',
                'output' => '<?php
                    function f(int|string $x, int|string $y): bool {
                        if ($x == 5) {
                            return $x == 5;
                        }
                        if ($y != 5) {
                            return false;
                        }
                        return $y == 5;
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'typeWidenedByALaterPassOfTheLoop' => [
                'input' => '<?php
                    /** @param list<string> $names */
                    function f(array $names): int {
                        $last = 0;
                        $count = 0;
                        foreach ($names as $name) {
                            if ($last == 1) {
                                ++$count;
                            }
                            if ($count == 2) {
                                return $count;
                            }
                            $last = $name;
                        }
                        return $count;
                    }',
                'output' => '<?php
                    /** @param list<string> $names */
                    function f(array $names): int {
                        $last = 0;
                        $count = 0;
                        foreach ($names as $name) {
                            if ($last == 1) {
                                ++$count;
                            }
                            if ($count === 2) {
                                return $count;
                            }
                            $last = $name;
                        }
                        return $count;
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'traitMethodOfClassesWithDifferentTypes' => [
                'input' => '<?php
                    trait T {
                        public function isOne(): bool {
                            return $this->v == 1;
                        }
                        public function isNamed(): bool {
                            return $this->name == "one";
                        }
                    }
                    final class A {
                        use T;
                        public int $v = 0;
                        public string $name = "";
                    }
                    final class B {
                        use T;
                        public string $v = "";
                        public string $name = "";
                    }',
                'output' => '<?php
                    trait T {
                        public function isOne(): bool {
                            return $this->v == 1;
                        }
                        public function isNamed(): bool {
                            return $this->name === "one";
                        }
                    }
                    final class A {
                        use T;
                        public int $v = 0;
                        public string $name = "";
                    }
                    final class B {
                        use T;
                        public string $v = "";
                        public string $name = "";
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'traitMethodOfClassesWithDifferentTypesSafeOneLast' => [
                'input' => '<?php
                    trait T {
                        public function isOne(): bool {
                            return $this->v == 1;
                        }
                    }
                    final class B {
                        use T;
                        public string $v = "";
                    }
                    final class A {
                        use T;
                        public int $v = 0;
                    }',
                'output' => '<?php
                    trait T {
                        public function isOne(): bool {
                            return $this->v == 1;
                        }
                    }
                    final class B {
                        use T;
                        public string $v = "";
                    }
                    final class A {
                        use T;
                        public int $v = 0;
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'safeTypesKeepATraitPropertyADocblockTypesInTheLastClass' => [
                'input' => '<?php
                    trait T {
                        public function isOne(): bool {
                            return $this->v == 1;
                        }
                    }
                    final class A {
                        use T;
                        public int $v = 0;
                    }
                    final class B {
                        use T;
                        /** @var int */
                        public $v = 0;
                    }',
                'output' => '<?php
                    trait T {
                        public function isOne(): bool {
                            return $this->v == 1;
                        }
                    }
                    final class A {
                        use T;
                        public int $v = 0;
                    }
                    final class B {
                        use T;
                        /** @var int */
                        public $v = 0;
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'safeTypesKeepATraitPropertyADocblockTypesInTheFirstClass' => [
                'input' => '<?php
                    trait T {
                        public function isOne(): bool {
                            return $this->v == 1;
                        }
                    }
                    final class B {
                        use T;
                        /** @var int */
                        public $v = 0;
                    }
                    final class A {
                        use T;
                        public int $v = 0;
                    }',
                'output' => '<?php
                    trait T {
                        public function isOne(): bool {
                            return $this->v == 1;
                        }
                    }
                    final class B {
                        use T;
                        /** @var int */
                        public $v = 0;
                    }
                    final class A {
                        use T;
                        public int $v = 0;
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'traitComparingIntsForOneClassAndDatesForAnother' => [
                'input' => '<?php
                    trait T {
                        public function same(): bool {
                            return $this->left == $this->right;
                        }
                    }
                    final class A {
                        use T;
                        public int $left = 1;
                        public int $right = 1;
                    }
                    final class B {
                        use T;
                        public function __construct(
                            public DateTimeImmutable $left,
                            public DateTimeImmutable $right,
                        ) {}
                    }',
                'output' => '<?php
                    trait T {
                        public function same(): bool {
                            return $this->left == $this->right;
                        }
                    }
                    final class A {
                        use T;
                        public int $left = 1;
                        public int $right = 1;
                    }
                    final class B {
                        use T;
                        public function __construct(
                            public DateTimeImmutable $left,
                            public DateTimeImmutable $right,
                        ) {}
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'traitComparingDatesForOneClassAndIntsForAnother' => [
                'input' => '<?php
                    trait T {
                        public function same(): bool {
                            return $this->left == $this->right;
                        }
                    }
                    final class B {
                        use T;
                        public function __construct(
                            public DateTimeImmutable $left,
                            public DateTimeImmutable $right,
                        ) {}
                    }
                    final class A {
                        use T;
                        public int $left = 1;
                        public int $right = 1;
                    }',
                'output' => '<?php
                    trait T {
                        public function same(): bool {
                            return $this->left == $this->right;
                        }
                    }
                    final class B {
                        use T;
                        public function __construct(
                            public DateTimeImmutable $left,
                            public DateTimeImmutable $right,
                        ) {}
                    }
                    final class A {
                        use T;
                        public int $left = 1;
                        public int $right = 1;
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'methodAnalysedAgainForThePropertiesItInitializes' => [
                'input' => '<?php
                    final class A {
                        private int $a;
                        private string $s;
                        public function __construct(string $s) {
                            $this->s = $s;
                            $this->a = 0;
                            $this->init();
                        }
                        private function init(): void {
                            if ($this->a == 0) {
                                $this->a = 1;
                            }
                            if ($this->s == 0) {
                                $this->s = "";
                            }
                        }
                    }',
                'output' => '<?php
                    final class A {
                        private int $a;
                        private string $s;
                        public function __construct(string $s) {
                            $this->s = $s;
                            $this->a = 0;
                            $this->init();
                        }
                        private function init(): void {
                            if ($this->a === 0) {
                                $this->a = 1;
                            }
                            if ($this->s == 0) {
                                $this->s = "";
                            }
                        }
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'assignedInATry' => [
                'input' => '<?php
                    function g(): int {
                        return 1;
                    }
                    function f(): void {
                        try {
                            $x = g();
                        } catch (Exception $e) {
                        }
                        /** @psalm-suppress PossiblyUndefinedVariable */
                        if ($x == 0) {}
                    }',
                'output' => '<?php
                    function g(): int {
                        return 1;
                    }
                    function f(): void {
                        try {
                            $x = g();
                        } catch (Exception $e) {
                        }
                        /** @psalm-suppress PossiblyUndefinedVariable */
                        if ($x == 0) {}
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'possiblyUndefinedVariable' => [
                'input' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $x = 0;
                        }
                        /** @psalm-suppress PossiblyUndefinedVariable */
                        if ($x == 0) {}
                    }',
                'output' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $x = 0;
                        }
                        /** @psalm-suppress PossiblyUndefinedVariable */
                        if ($x == 0) {}
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'suppressedInTheDocblock' => [
                'input' => '<?php
                    function f(int $a): bool {
                        /** @psalm-suppress LooseEqualityComparison */
                        return $a == 1;
                    }
                    /** @psalm-suppress LooseEqualityComparison */
                    function g(int $a): bool {
                        return $a == 1;
                    }
                    function h(int $a): bool {
                        return $a == 1;
                    }',
                'output' => '<?php
                    function f(int $a): bool {
                        /** @psalm-suppress LooseEqualityComparison */
                        return $a == 1;
                    }
                    /** @psalm-suppress LooseEqualityComparison */
                    function g(int $a): bool {
                        return $a == 1;
                    }
                    function h(int $a): bool {
                        return $a === 1;
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'switchAndObjectsComparedByValue' => [
                'input' => '<?php
                    function f(int $a, DateTimeImmutable $d, DateTimeImmutable $e): int {
                        switch ($a) {
                            case 1:
                                return 1;
                        }
                        return $d == $e ? 2 : 3;
                    }',
                'output' => '<?php
                    function f(int $a, DateTimeImmutable $d, DateTimeImmutable $e): int {
                        switch ($a) {
                            case 1:
                                return 1;
                        }
                        return $d == $e ? 2 : 3;
                    }',
                'php_version' => '8.0',
                ...$fix,
            ],
            'suppressedByTheConfig' => [
                'input' => '<?php
                    function f(int $a): bool {
                        return $a == 1;
                    }',
                'output' => '<?php
                    function f(int $a): bool {
                        return $a == 1;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LooseEqualityComparison'],
                'safe_types' => true,
            ],
            'reportedAsInfo' => [
                'input' => '<?php
                    function f(int $a): bool {
                        return $a == 1;
                    }',
                'output' => '<?php
                    function f(int $a): bool {
                        return $a === 1;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LooseEqualityComparison'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setCustomErrorLevel('LooseEqualityComparison', Config::REPORT_INFO);
                },
            ],
            'notAskedFor' => [
                'input' => '<?php
                    function f(int $a): bool {
                        return $a == 1;
                    }',
                'output' => '<?php
                    function f(int $a): bool {
                        return $a == 1;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCast'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => $configure,
            ],
        ];
    }
}
