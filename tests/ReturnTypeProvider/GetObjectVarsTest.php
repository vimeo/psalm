<?php

declare(strict_types=1);

namespace Psalm\Tests\ReturnTypeProvider;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class GetObjectVarsTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        yield 'resolvesTheTemplateBoundLiteralsOfAGenericObject' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @var T|"d" */
                    public mixed $v = "d";
                    /** @param T $v */
                    public function __construct(mixed $v) {
                        $this->v = $v;
                    }
                }
                $box = new Box(42);
                $vars = get_object_vars($box);
                $column = array_column([$box], "v");
            ',
            'assertions' => [
                '$vars===' => 'array{v: \'d\'|42}',
                '$column===' => 'list{\'d\'|42}',
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'returnsPublicProperties' => [
            'code' => '<?php
                final class C {
                    /** @var string */
                    public $prop = "val";
                }
                $ret = get_object_vars(new C);
            ',
            'assertions' => ['$ret' => 'array{prop: string}'],
        ];

        yield 'retrurnsNotMixed' => [
            'code' => '<?php
                /**
                 * @param object{g: bool} $o
                 */
                function f(object $o, bool $b): bool {
                    if ($o->g && $b) {
                        return $o->g;
                    }
                    return true;
                }',
        ];

        yield 'returnsSealedArrayForFinalClass' => [
            'code' => '<?php
                final class C {
                    /** @var string */
                    public $prop = "val";
                }
                $ret = get_object_vars(new C);
            ',
            'assertions' => ['$ret' => 'array{prop: string}'],
        ];

        yield 'untypedPropertiesAreMixed' => [
            'code' => '<?php
                final class Point {
                    public $x = 0;
                    public $y = 0;
                    public string $label = "";
                }

                final class Legacy {
                    public $id = 1;
                    public $name = "x";
                }

                class Open {
                    public $id = 1;
                    public string $name = "x";
                }

                $point = get_object_vars(new Point);
                $legacy = get_object_vars(new Legacy);
                $open = get_object_vars(new Open);',
            'assertions' => [
                '$point===' => 'array{label: string, x: mixed, y: mixed}',
                '$legacy===' => 'array{id: mixed, name: mixed}',
                '$open===' => 'array{id: mixed, name: string, ...<string, mixed>}',
            ],
            'ignored_issues' => ['MissingPropertyType'],
        ];

        yield 'omitsPrivateAndProtectedPropertiesWhenCalledOutsideOfClassScope' => [
            'code' => '<?php
                final class C {
                    /** @var string */
                    private $priv = "val";

                    /** @var string */
                    protected $prot = "val";
                }
                $ret = get_object_vars(new C);
            ',
            'assertions' => ['$ret' => 'array<never, never>'],
        ];

        yield 'includesPrivateAndProtectedPropertiesWhenCalledInsideClassScope' => [
            'code' => '<?php
                final class C {
                    /** @var string */
                    private $priv = "val";

                    /** @var string */
                    protected $prot = "val";

                    /** @return array{priv: string, prot: string} */
                    public function method(): array {
                        return get_object_vars($this);
                    }
                }
            ',
            'assertions' => [],
        ];

        yield 'includesProtectedAndOmitsPrivateFromParentWhenCalledInDescendant' => [
            'code' => '<?php
                class C {
                    /** @var string */
                    private $priv = "val";

                    /** @var string */
                    protected $prot = "val";

                    /** @var string */
                    public $pub = "val";
                }

                final class D extends C {
                    /** @return array{prot: string, pub: string} */
                    public function method(): array {
                        return get_object_vars($this);
                    }
                }
            ',
            'assertions' => [],
        ];

        yield 'propertiesOfObjectWithKeys' => [
            'code' => '<?php
                /**
                 * @param object{a:int, b:string, c:bool} $p
                 * @return array{a:int, b:string, c:bool}
                 */
                function f(object $p): array {
                    return get_object_vars($p);
                }
            ',
            'assertions' => [],
        ];

        yield 'propertiesOfAnObjectOfNoKnownClassKeepStringKeys' => [
            'code' => '<?php
                function f(object $o): void {
                    $ret = get_object_vars($o);
                    /** @psalm-check-type-exact $ret = array<string, mixed> */
                }',
            'assertions' => [],
        ];

        yield 'propertiesOfAClassWithoutDeclaredPropertiesKeepStringKeys' => [
            'code' => '<?php
                class Plain {}

                function f(Plain $o): void {
                    $ret = get_object_vars($o);
                    /** @psalm-check-type-exact $ret = array<string, mixed> */
                }',
            'assertions' => [],
        ];

        yield 'propertiesOfStdClassMayHaveIntKeys' => [
            'code' => '<?php
                $ret = get_object_vars(new stdClass());',
            'assertions' => ['$ret===' => 'array<array-key, mixed>'],
        ];

        yield 'propertiesOfCastScalar' => [
            'code' => '<?php $ret = get_object_vars((object)true);',
            'assertions' => ['$ret' => 'array{scalar: true}'],
        ];

        yield 'propertiesOfPOPO' => [
            'code' => '<?php $ret = get_object_vars((object)["a" => 1]);',
            'assertions' => ['$ret' => 'array{a: int}'],
        ];

        yield 'templatedProperties' => [
            'code' => '<?php
                /** @template T */
                final class a {
                    /** @param T $t */
                    public function __construct(public mixed $t) {}
                }

                $a = get_object_vars(new a("test"));',
            'assertions' => [
                '$a===' => "array{t: 'test'}",
            ],
            'ignored_issues' => [],
            'php_version' => '8.0',
        ];

        yield 'propertiesOfAClassExtendingAGenericClassHaveItsTypeArguments' => [
            'code' => '<?php
                /** @template T */
                abstract class Base {
                    /** @var T */
                    public $item;

                    /** @param T $item */
                    public function __construct($item) {
                        $this->item = $item;
                    }
                }

                /** @extends Base<int> */
                final class IntBox extends Base {}

                /**
                 * @template U
                 * @extends Base<list<U>>
                 */
                final class ListBox extends Base {}

                /** @param ListBox<string> $list */
                function f(IntBox $int, ListBox $list): void {
                    $int_vars = get_object_vars($int);
                    /** @psalm-check-type-exact $int_vars = array{item: int} */
                    $list_vars = get_object_vars($list);
                    /** @psalm-check-type-exact $list_vars = array{item: list<string>} */
                }',
        ];

        yield 'propertiesOfAFinalClassAllowingDynamicPropertiesMayHaveOtherKeys' => [
            'code' => '<?php
                #[AllowDynamicProperties]
                final class Taxonomy {
                    public string $name = "";
                }

                $vars = get_object_vars(new Taxonomy);',
            'assertions' => [
                '$vars===' => 'array{name: string, ...<string, mixed>}',
            ],
            'ignored_issues' => [],
            'php_version' => '8.2',
        ];

        yield 'dynamicProperties' => [
            'code' => '<?php
                class a {
                    public function __construct(public string $t) {}
                }

                $a = new a("test");
                $a->b = "test";
                $test = get_object_vars($a);',
            'assertions' => [
                '$test===' => 'array{t: string, ...<string, mixed>}',
            ],
            'ignored_issues' => ['UndefinedPropertyAssignment'],
            'php_version' => '8.0',
        ];

        yield 'SKIPPED-dynamicProperties82' => [ // #8119
            'code' => '<?php
                #[AllowDynamicProperties]
                class a {
                    public function __construct(public string $t) {}
                }

                $a = new a("test");
                $a->b = "test";
                $test = get_object_vars($a);',
            'assertions' => [
                '$test===' => 'array{t: string, ...<string, mixed>}',
            ],
            'ignored_issues' => [],
            'php_version' => '8.2',
        ];

        yield 'noDynamicProperties82' => [
            'code' => '<?php
                class a {
                    public function __construct(public string $t) {}
                }

                $a = new a("test");
                $test = get_object_vars($a);',
            'assertions' => [
                '$test===' => 'array{t: string, ...<string, mixed>}',
            ],
            'ignored_issues' => [],
            'php_version' => '8.2',
        ];

        yield 'UnitEnum generic' => [
            'code' => <<<'PHP'
                <?php
                enum A { case One; case Two; }
                function getUnitEnum(): UnitEnum { return A::One; }
                $b = get_object_vars(getUnitEnum());
                PHP,
            'assertions' => [
                '$b===' => 'array{name: non-empty-string}',
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'UnitEnum specific' => [
            'code' => <<<'PHP'
                <?php
                enum A { case One; case Two; }
                function getUnitEnum(): A { return A::One; }
                $b = get_object_vars(getUnitEnum());
                PHP,
            'assertions' => [
                '$b===' => "array{name: 'One'|'Two'}",
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'UnitEnum literal' => [
            'code' => <<<'PHP'
                <?php
                enum A { case One; case Two; }
                $b = get_object_vars(A::One);
                PHP,
            'assertions' => [
                '$b===' => "array{name: 'One'}",
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'BackedEnum generic' => [
            'code' => <<<'PHP'
                <?php
                enum A: int { case One = 1; case Two = 2; }
                function getBackedEnum(): BackedEnum { return A::One; }
                $b = get_object_vars(getBackedEnum());
                PHP,
            'assertions' => [
                '$b===' => 'array{name: non-empty-string, value: int|string}',
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'Int BackedEnum specific' => [
            'code' => <<<'PHP'
                <?php
                enum A: int { case One = 1; case Two = 2; }
                function getBackedEnum(): A { return A::One; }
                $b = get_object_vars(getBackedEnum());
                PHP,
            'assertions' => [
                '$b===' => "array{name: 'One'|'Two', value: 1|2}",
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'String BackedEnum specific' => [
            'code' => <<<'PHP'
                <?php
                enum A: string { case One = "one"; case Two = "two"; }
                function getBackedEnum(): A { return A::One; }
                $b = get_object_vars(getBackedEnum());
                PHP,
            'assertions' => [
                '$b===' => "array{name: 'One'|'Two', value: 'one'|'two'}",
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'Int BackedEnum literal' => [
            'code' => <<<'PHP'
                <?php
                enum A: int { case One = 1; case Two = 2; }
                $b = get_object_vars(A::One);
                PHP,
            'assertions' => [
                '$b===' => "array{name: 'One', value: 1}",
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'String BackedEnum literal' => [
            'code' => <<<'PHP'
                <?php
                enum A: string { case One = "one"; case Two = "two"; }
                $b = get_object_vars(A::One);
                PHP,
            'assertions' => [
                '$b===' => "array{name: 'One', value: 'one'}",
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'Interface extending UnitEnum' => [
            'code' => <<<'PHP'
                <?php
                interface A extends UnitEnum {}
                enum B implements A { case One; }
                function getA(): A { return B::One; }
                $b = get_object_vars(getA());
                PHP,
            'assertions' => [
                '$b===' => 'array{name: non-empty-string}',
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
        yield 'Interface extending BackedEnum' => [
            'code' => <<<'PHP'
                <?php
                interface A extends BackedEnum {}
                enum B: int implements A { case One = 1; }
                function getA(): A { return B::One; }
                $b = get_object_vars(getA());
                PHP,
            'assertions' => [
                '$b===' => 'array{name: non-empty-string, value: int|string}',
            ],
            'ignored_issues' => [],
            'php_version' => '8.1',
        ];
    }
}
