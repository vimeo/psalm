<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class AssignmentTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'variableOnlyABranchOfATernaryOrACoalesceAssignmentDefinesKeepsItsType' => [
                'code' => '<?php
                    function t(bool $c): void {
                        $c ? ($t = 1) : 2;

                        /** @psalm-check-type-exact $t? = 1 */;
                    }

                    function c(?string $q): void {
                        $q ??= ($u = "a");

                        /** @psalm-check-type-exact $u? = \'a\' */;
                    }

                    final class Cfg {}

                    final class L {
                        public function __construct(Cfg $_c) {}
                    }

                    final class P {
                        public function __construct(Cfg $_c) {}
                    }

                    final class A {
                        private ?L $l = null;
                        private ?P $p = null;

                        public function f(): void {
                            $this->l ??= new L($config = new Cfg());

                            /** @psalm-check-type-exact $config? = Cfg */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable', 'UnusedProperty'],
            ],
            'variableTheOtherBranchOfATernaryMayDefineIsNotNarrowedToOneBranch' => [
                'code' => '<?php
                    function orInElse(bool $c): void {
                        $c ? ($t = 1) : (rand(0, 1) || ($t = "s"));
                        if (isset($t) && $t === "s") {}
                    }

                    function condOr(): void {
                        (($x = rand(0, 1)) || ($y = rand(0, 1))) ? 1 : 2;
                        if (isset($y) && $y === 1) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
            ],
            'variablePossiblyDefinedBeforeATernaryKeepsItsType' => [
                'code' => '<?php
                    /** @var array<string, mixed> $controls */
                    $controls = $GLOBALS["c"];

                    if (isset($_GET["base"])) {
                        foreach ($controls as $control) {
                            if ($_GET["base"] === $control["id_base"]) {
                                break;
                            }
                        }
                    }

                    if (isset($controls["x"]) && !isset($control)) {
                        $control = $controls["x"];
                    }

                    echo isset($control["id_base"]) ? (string) $control["id_base"] : "";

                    if (isset($control) && is_string($control)) {}',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayAccess', 'MixedAssignment'],
            ],
            'nestedAssignment' => [
                'code' => '<?php
                    $a = $b = $c = 5;',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'assignmentInByRefParams' => [
                'code' => '<?php
                    function foo(?string $s, ?string $t): void {}
                    foo($s = null, $t = null);
                    echo $s;
                    echo $t;

                    $read = [fopen(\'php://stdin\', \'rb\')];
                    $return = stream_select($read, $w = null, $e = null, 0);
                    echo $w;
                    echo $e;',
            ],
            'bitwiseAssignment' => [
                'code' => '<?php
                    $x = 0;
                    $x |= (int) (rand(0, 2) !== 2);
                    $x |= 1;
                    /** @psalm-suppress RedundantCondition Psalm now knows this is always truthy */
                    if ($x) {
                        echo $x;
                    }',
            ],
            'ifAssignment' => [
                'code' => '<?php
                    if ($foo = rand(0, 1)) {
                        echo $foo;
                    }',
            ],
            'explicitlyTypedMixedAssignment' => [
                'code' => '<?php
                    /** @var mixed */
                    $a = 5;
                    /** @var mixed */
                    $b = $a;',
            ],
            'referenceAssignmentArray' => [
                'code' => '<?php
                    $matrix = [
                      [1, 0],
                      [0, 1],
                    ];
                    $row =& $matrix[0];
                    echo $row[0];',
            ],
            'referenceAssignmentLhs' => [
                'code' => '<?php
                    $a = 1;
                    $b =& $a;
                    echo $b;',
            ],
            'referenceAssignmentRhs' => [
                'code' => '<?php
                    $a = 1;
                    $b =& $a;
                    echo $a;',
            ],
            'chainedAssignmentUncomplicated' => [
                'code' => '<?php
                    $a = $b = $c = $d = $e = $f = $g = $h = $i = $j = $k = $l = $m
                       = $n = $o = $p = $q = $r = $s = $t = $u = $v = $w = $x = $y
                       = $z = $A = $B = 0;',
                'assertions' => [
                    '$a' => 'int',
                    '$B' => 'int',
                ],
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
            'mixedAssignment' => [
                'code' => '<?php
                    /** @var mixed */
                    $a = 5;
                    $b = $a;',
                'error_message' => 'MixedAssignment',
            ],
        ];
    }
}
