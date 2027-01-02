<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser\Node\Expr\Closure;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\InvalidCodeAnalysisWithIssuesTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;

use const DIRECTORY_SEPARATOR;

final class MagicPropertyTest extends TestCase
{
    use InvalidCodeAnalysisWithIssuesTestTrait;
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testMagicSetterAnalysesByReferenceClosuresOnce(): void
    {
        $hook = new class implements AfterExpressionAnalysisInterface {
            public static int $count = 0;

            #[Override]
            public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
            {
                if ($event->getExpr() instanceof Closure) {
                    ++self::$count;
                }

                return null;
            }
        };

        $hook::$count = 0;
        $this->project_analyzer->getCodebase()->config->eventDispatcher->after_expression_checks[] = $hook::class;
        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-no-seal-properties */
                final class S {
                    /** @param mixed $v */
                    public function __set(string $n, $v): void {}
                }

                function f(S $s): void {
                    $i = 0;
                    $s->h = function () use (&$i): int { return ++$i; };
                    $s->handlers = [function () use (&$i): int { return ++$i; }];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
        self::assertSame(2, $hook::$count);
    }

    public function testNotSetChildOfASimpleXmlElementWithoutItsStubIsStillReadThroughGet(): void
    {
        $config = Config::getInstance();
        self::assertInstanceOf(TestConfig::class, $config);
        $config->disableExtension('simplexml');

        $this->addFile(
            'somefile.php',
            '<?php
                function f(SimpleXMLElement $xml): string {
                    if (!isset($xml->title)) {
                        return $xml->title->getName();
                    }

                    return "";
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPhpDocPropertyWithoutGet(): void
    {
        Config::getInstance()->use_phpdoc_property_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @property string $hello
                 */
                class Child {}

                $child = new Child();

                $a = $child->hello;',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPhpDocPropertyWithoutMagicGetterIsExpanded(): void
    {
        Config::getInstance()->use_phpdoc_property_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                enum Foo: string {
                    case Bar = "bar";
                    case Lee = "lee";
                }

                /** @property value-of<Foo> $attr */
                class Holder {}

                $holder = new Holder();
                $attr = $holder->attr;
                /** @psalm-check-type-exact $attr = \'bar\'|\'lee\' */',
        );

        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerPseudoPropertyOnUnionWithNonObject')]
    public function testPseudoPropertyOnUnionWithNonObject(
        string $code,
        array $expected_issues,
        bool $use_phpdoc_property_without_magic_or_parent = false,
        string $php_version = '8.0',
    ): void {
        $this->testConfig->throw_exception = false;
        Config::getInstance()->use_phpdoc_property_without_magic_or_parent
            = $use_phpdoc_property_without_magic_or_parent;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->line_from . ':' . $issue->type;
        }

        $this->assertSame($expected_issues, $issues);
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2?: bool, 3?: string}>
     * @psalm-pure
     */
    public static function providerPseudoPropertyOnUnionWithNonObject(): iterable
    {
        yield 'magicGetterOfUnsealedProperties' => [
            '<?php
                /** @psalm-no-seal-properties */
                final class A {
                    public function __get(string $n): string { return ""; }
                }
                function f(A|int $a): string { return $a->foo; }',
            ['6:PossiblyInvalidPropertyFetch'],
        ];
        yield 'magicGetterOfSealedPropertiesStaysInvalid' => [
            '<?php
                final class A {
                    public function __get(string $n): string { return ""; }
                }
                function f(A|int $a): mixed { return $a->foo; }',
            ['5:UndefinedMagicPropertyFetch', '5:InvalidPropertyFetch'],
        ];
        yield 'phpDocProperty' => [
            '<?php
                /** @property string $foo */
                final class A {
                    public function __get(string $n): mixed { return ""; }
                }
                function f(A|int $a): string { return $a->foo; }',
            ['6:PossiblyInvalidPropertyFetch'],
        ];
        yield 'phpDocPropertyRead' => [
            '<?php
                /** @property-read string $foo */
                final class A {
                    public function __get(string $n): mixed { return ""; }
                }
                function f(A|int $a): string { return $a->foo; }',
            ['6:PossiblyInvalidPropertyFetch'],
        ];
        yield 'magicGetterOfAnInaccessibleProperty' => [
            '<?php
                /** @psalm-no-seal-properties */
                final class A {
                    private string $foo = "";
                    public function __get(string $n): string { return $this->foo; }
                }
                function f(A|int $a): string { return $a->foo; }',
            ['7:PossiblyInvalidPropertyFetch'],
        ];
        yield 'phpDocPropertyWithoutMagicGetter' => [
            '<?php
                /** @property string $foo */
                final class A {}
                function f(A|int $a): string { return $a->foo; }',
            ['4:PossiblyInvalidPropertyFetch'],
            true,
        ];
        yield 'undeclaredPropertyOfSealedPropertiesStaysInvalid' => [
            '<?php
                /**
                 * @property string $foo
                 * @psalm-seal-properties
                 */
                final class A {
                    public function __get(string $n): mixed { return ""; }
                }
                function f(A|int $a): mixed { return $a->bar; }',
            ['9:UndefinedMagicPropertyFetch', '9:InvalidPropertyFetch'],
        ];
        yield 'magicSetterOfUnsealedProperties' => [
            '<?php
                /** @psalm-no-seal-properties */
                final class A {
                    public function __set(string $n, mixed $v): void {}
                }
                function f(A|int $a): void { $a->foo = "x"; }',
            ['6:PossiblyInvalidPropertyAssignment'],
        ];
        yield 'phpDocPropertyReadOfFalsableReceiver' => [
            '<?php
                /** @property-read string $foo */
                final class A {
                    public function __get(string $n): mixed { return ""; }
                }
                function f(A|false $a): string { return $a->foo; }',
            ['6:PossiblyInvalidPropertyFetch'],
        ];
        yield 'magicGetterOfIntersectionMember' => [
            '<?php
                /** @psalm-no-seal-properties */
                class U {
                    public function __get(string $n): bool { return true; }
                }
                /** @property int $foo */
                class N {
                    public function __get(string $n): mixed { return 0; }
                }
                /** @param U&N $x */
                function f(object $x): int {
                    $y = $x->foo;
                    /** @psalm-check-type-exact $y = int */
                    return $y;
                }',
            [],
        ];
        yield 'pseudoPropertyOfClassIntersectedWithInterface' => [
            '<?php
                /** @property-read string $title */
                abstract class Model {
                    public function __get(string $n): mixed { return ""; }
                }
                interface Publishable {}
                /** @param Model&Publishable $m */
                function classFirst(object $m): string {
                    $t = $m->title;
                    /** @psalm-check-type-exact $t = string */
                    return $t;
                }
                /** @param Publishable&Model $m */
                function interfaceFirst(object $m): string {
                    return $m->title;
                }
                /** @param Model&Publishable $m */
                function undocumented(object $m): mixed {
                    return $m->other;
                }',
            ['19:UndefinedMagicPropertyFetch'],
        ];
        yield 'pseudoPropertyOfClassIntersectedWithMagicInterface' => [
            '<?php
                /** @property-read string $title */
                abstract class Model {
                    public function __get(string $n): mixed { return ""; }
                }
                interface HasMagic {
                    public function __get(string $n): mixed;
                }
                /** @param Model&HasMagic $m */
                function classFirst(object $m): string {
                    $t = $m->title;
                    /** @psalm-check-type-exact $t = string */
                    return $t;
                }
                /** @param HasMagic&Model $m */
                function interfaceFirst(object $m): string {
                    $t = $m->title;
                    /** @psalm-check-type-exact $t = string */
                    return $t;
                }',
            [],
        ];
        yield 'pseudoPropertyOfClassWinsOverMixinOfIntersectedInterface' => [
            '<?php
                /** @property-read string $title */
                abstract class Model {
                    public function __get(string $n): mixed { return ""; }
                }
                /** @property int $title */
                final class Documented {
                    public function __get(string $n): mixed { return 0; }
                }
                /** @mixin Documented */
                interface HasMixin {}
                /** @param Model&HasMixin $m */
                function classFirst(object $m): string {
                    $t = $m->title;
                    /** @psalm-check-type-exact $t = string */
                    return $t;
                }
                /** @param HasMixin&Model $m */
                function interfaceFirst(object $m): string {
                    $t = $m->title;
                    /** @psalm-check-type-exact $t = string */
                    return $t;
                }',
            [],
        ];
        yield 'undefinedPropertyOfClassIntersectedWithInterface' => [
            '<?php
                abstract class Plain {}
                interface Publishable {}
                /** @param Plain&Publishable $m */
                function classFirst(object $m): mixed {
                    return $m->title;
                }
                /** @param Publishable&Plain $m */
                function interfaceFirst(object $m): mixed {
                    return $m->title;
                }',
            ['6:UndefinedPropertyFetch', '10:UndefinedPropertyFetch'],
        ];
        yield 'pseudoPropertyOfMagicInterfaceIntersectedWithClass' => [
            '<?php
                abstract class Plain {}
                /** @property string $title */
                interface Magic {
                    public function __get(string $n): mixed;
                }
                /** @param Plain&Magic $m */
                function classFirst(object $m): mixed {
                    return $m->title;
                }
                /** @param Magic&Plain $m */
                function interfaceFirst(object $m): mixed {
                    return $m->title;
                }',
            ['9:UndefinedPropertyFetch', '13:UndefinedPropertyFetch'],
        ];
        yield 'propertyOfAMixinIsWrittenThroughTheSetterOfTheClass' => [
            '<?php
                class Data {
                    public int $n = 0;
                }
                /** @property int $m */
                class Documented {}
                /**
                 * @mixin Data
                 * @mixin Documented
                 */
                class Proxy {
                    public function __get(string $k): mixed { return null; }
                    public function __set(string $k, mixed $v): void {}
                }
                function f(Proxy $p): int {
                    $p->n = 1;
                    $p->m = 2;
                    return $p->n + $p->m;
                }
                function g(Proxy $p): void {
                    $p->n = "n";
                    $p->m = "m";
                    $p->other = 1;
                }',
            [
                '21:InvalidPropertyAssignmentValue',
                '22:InvalidPropertyAssignmentValue',
                '23:UndefinedMagicPropertyAssignment',
            ],
        ];
        yield 'propertyOfAGenericMixinIsWrittenWithTheTypeArgumentsOfTheObject' => [
            '<?php
                /** @template T */
                class Box {
                    /** @var T */
                    public $value;
                    /** @param T $value */
                    public function __construct($value) { $this->value = $value; }
                }
                /**
                 * @template T
                 * @mixin Box<T>
                 */
                class Proxy {
                    public function __set(string $k, mixed $v): void {}
                }
                /** @param Proxy<int> $p */
                function f(Proxy $p): void {
                    $p->value = 1;
                    $p->value = "a";
                }',
            ['19:InvalidPropertyAssignmentValue'],
        ];
        yield 'propertyOfAMixinIsNotWrittenWithoutSetter' => [
            '<?php
                class Data {
                    public int $n = 0;
                }
                /** @mixin Data */
                class Proxy {
                    public function __get(string $k): mixed { return null; }
                }
                function f(Proxy $p): void {
                    $p->n = 1;
                }',
            ['10:UndefinedPropertyAssignment'],
        ];
        yield 'propertyTheClassDocumentsAsReadOnlyIsNotWrittenThroughItsMixin' => [
            '<?php
                class Data {
                    public int $n = 0;
                }
                /**
                 * @property-read int $n
                 * @mixin Data
                 */
                class Proxy {
                    public function __get(string $k): mixed { return null; }
                    public function __set(string $k, mixed $v): void {}
                }
                function f(Proxy $p): void {
                    $p->n = 1;
                }',
            ['14:UndefinedMagicPropertyAssignment'],
        ];
        yield 'privatePropertyOfTheClassIsWrittenDirectlyOnAChildWithASetter' => [
            '<?php
                class Data {
                    public string $z = "";
                }
                class A {
                    private int $z = 0;
                    public static function f(B $b): int {
                        $b->z = 1;
                        $b->z = "a";
                        return $b->z;
                    }
                }
                /** @mixin Data */
                class B extends A {
                    public function __set(string $k, mixed $v): void {}
                }',
            ['9:InvalidPropertyAssignmentValue', '10:InvalidReturnStatement', '7:InvalidReturnType'],
        ];
        yield 'propertyOfAMixinThatIsNotWritableIsNotTheOneTheSetterWrites' => [
            '<?php
                class Builder {
                    protected string $from = "";
                    private int $limit = 0;
                    public static int $count = 0;
                    public int $half { get => 2; }
                    public readonly int $id;
                    public function __construct() { $this->id = 1; }
                }
                /**
                 * @mixin Builder
                 * @psalm-no-seal-properties
                 */
                class Open {
                    public function __set(string $k, mixed $v): void {}
                }
                /** @mixin Builder */
                class Sealed {
                    public function __set(string $k, mixed $v): void {}
                }
                function open(Open $o): void {
                    $o->from = 1;
                    $o->limit = 1;
                    $o->count = 1;
                    $o->id = 1;
                    $o->half = 1;
                }
                function sealed(Sealed $o): void {
                    $o->from = "";
                    $o->count = 1;
                }',
            ['29:UndefinedMagicPropertyAssignment', '30:UndefinedMagicPropertyAssignment'],
            false,
            '8.4',
        ];
        yield 'propertyTheFirstMixinDocumentsAsReadOnlyIsNotWrittenThroughTheNextMixin' => [
            '<?php
                /** @property-read int $x */
                class Documented {}
                class Real {
                    public string $x = "";
                }
                /**
                 * @mixin Documented
                 * @mixin Real
                 */
                class Proxy {
                    public function __get(string $k): mixed { return null; }
                    public function __set(string $k, mixed $v): void {}
                }
                function f(Proxy $p): void {
                    $p->x = "a";
                }',
            ['16:UndefinedMagicPropertyAssignment'],
        ];
        yield 'propertyAnotherIntersectionPartDeclaresWinsOverAPrivateOne' => [
            '<?php
                class Extras {
                    public string $id = "";
                }
                interface HasId {
                    public int $id { get; set; }
                }
                /** @mixin Extras */
                class Host {
                    private bool $id = true;
                    public function __get(string $n): mixed { return $this->id; }
                    public function __set(string $n, mixed $v): void {}
                }
                class Child extends Host implements HasId {
                    public int $id = 0;
                }
                /** @param Host&HasId $o */
                function hostFirst(object $o): void {
                    $id = $o->id;
                    /** @psalm-check-type-exact $id = int */
                    $o->id = 1;
                    $o->id = "a";
                }
                /** @param HasId&Host $o */
                function interfaceFirst(object $o): void {
                    $id = $o->id;
                    /** @psalm-check-type-exact $id = int */
                    $o->id = 1;
                    $o->id = "a";
                }
                /** @param Host&Child $o */
                function child(object $o): void {
                    $id = $o->id;
                    /** @psalm-check-type-exact $id = int */
                    $o->id = 1;
                    $o->id = "a";
                }',
            [
                '22:InvalidPropertyAssignmentValue',
                '29:InvalidPropertyAssignmentValue',
                '36:InvalidPropertyAssignmentValue',
            ],
            false,
            '8.4',
        ];
        yield 'propertyAnotherIntersectionPartDeclaresWinsOverAMixin' => [
            '<?php
                class Extras {
                    public string $id = "";
                }
                interface HasId {
                    public int $id { get; set; }
                }
                /** @mixin Extras */
                class Host {
                    public function __get(string $n): mixed { return null; }
                    public function __set(string $n, mixed $v): void {}
                }
                class HostWithId extends Host {
                    public int $id = 0;
                }
                /** @param Host&HasId $o */
                function hostFirst(object $o): void {
                    $id = $o->id;
                    /** @psalm-check-type-exact $id = int */
                    $o->id = "a";
                }
                /** @param HasId&Host $o */
                function interfaceFirst(object $o): void {
                    $id = $o->id;
                    /** @psalm-check-type-exact $id = int */
                    $o->id = "a";
                }
                /** @param Host&HostWithId $o */
                function child(object $o): void {
                    $id = $o->id;
                    /** @psalm-check-type-exact $id = int */
                    $o->id = "a";
                }',
            [
                '20:InvalidPropertyAssignmentValue',
                '26:InvalidPropertyAssignmentValue',
                '32:InvalidPropertyAssignmentValue',
            ],
            false,
            '8.4',
        ];
        yield 'deprecatedPropertyIsReportedAtEachRead' => [
            '<?php
                class Extras {
                    /** @deprecated */
                    public string $x = "";
                }
                /** @mixin Extras */
                class Host {
                    public function __get(string $n): mixed { return $n; }
                }
                interface HasP {
                    /** @deprecated */
                    public string $p { get; }
                }
                interface Other {}
                class WithP {
                    /** @deprecated */
                    public string $p = "";
                }
                class A {
                    /** @deprecated */
                    private string $z = "";
                    public static function parentPrivate(B $b): void {
                        echo $b->z;
                        echo $b->z;
                    }
                }
                class B extends A {}
                function mixin(Host $h): void {
                    echo $h->x;
                    echo $h->x;
                }
                function ofInterface(HasP $i): void {
                    echo $i->p;
                    echo $i->p;
                }
                /** @param Other&WithP $o */
                function intersection(object $o): void {
                    echo $o->p;
                    echo $o->p;
                }',
            [
                '29:DeprecatedProperty',
                '30:DeprecatedProperty',
                '33:DeprecatedProperty',
                '34:DeprecatedProperty',
                '38:DeprecatedProperty',
                '39:DeprecatedProperty',
                '23:DeprecatedProperty',
                '24:DeprecatedProperty',
            ],
            false,
            '8.4',
        ];
        yield 'magicSetterOnUnionWithRealProperty' => [
            '<?php
                /** @psalm-no-seal-properties */
                final class A {
                    public function __set(string $n, mixed $v): void {}
                }
                final class B {
                    public string $foo = "";
                }
                function f(A|B $a): void { $a->foo = "x"; }',
            [],
        ];
        yield 'magicSetterOfFalsableReceiver' => [
            '<?php
                /** @psalm-no-seal-properties */
                final class A {
                    public function __set(string $n, mixed $v): void {}
                }
                function f(A|false $a): void { $a->foo = "x"; }',
            ['6:PossiblyInvalidPropertyAssignment'],
        ];
        yield 'magicSetterOfFreshReceiverInPureFunction' => [
            '<?php
                /** @psalm-no-seal-properties */
                final class A {
                    public int $n = 0;
                    /** @psalm-external-mutation-free */
                    public function __set(string $k, mixed $v): void { $this->n = 1; }
                }
                /** @psalm-pure */
                function f(): int { $a = new A(); $a->foo = 1; return 1; }',
            [],
        ];
        yield 'magicGetterOfFreshReceiverInPureFunction' => [
            '<?php
                /** @psalm-no-seal-properties */
                final class A {
                    public int $n = 0;
                    /** @psalm-mutation-free */
                    public function __get(string $k): int { return $this->n; }
                }
                /** @psalm-pure */
                function f(): int { $a = new A(); return $a->foo; }',
            [],
        ];
        yield 'magicSetterOfNullableReceiver' => [
            '<?php
                /** @psalm-no-seal-properties */
                final class A {
                    public function __set(string $n, mixed $v): void {}
                }
                function f(?A $a): void { $a->foo = "x"; }',
            ['6:PossiblyNullPropertyAssignment'],
        ];
        yield 'phpDocPropertyAssignment' => [
            '<?php
                /** @property string $foo */
                final class A {
                    public function __set(string $n, mixed $v): void {}
                }
                function f(A|int $a): void { $a->foo = "x"; }',
            ['6:PossiblyInvalidPropertyAssignment'],
        ];
    }

    public function testWriteOnlyPropertyWithoutMagicSetterIsReadAsWritten(): void
    {
        Config::getInstance()->use_phpdoc_property_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Prop {}

                /** @property-write string $start */
                final class Event {
                    public function __get(string $name): ?Prop {
                        return $name === "" ? null : new Prop();
                    }
                }

                $event = new Event();
                $event->start = "a";
                $start = $event->start;
                /** @psalm-check-type-exact $start = \'a\' */',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPhpDocPropertyAssignmentWithoutSetInheritedFromParent(): void
    {
        Config::getInstance()->use_phpdoc_property_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @property string $b */
                abstract class A {
                    public string $a = "";
                }

                class B extends A {
                    public function init(): void {
                        $this->b = "init";
                    }
                }

                $b = new B();
                $b->a = "a";
                $b->b = "b";',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPhpDocPropertyAssignmentWithoutSetChecksTheType(): void
    {
        Config::getInstance()->use_phpdoc_property_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @property string $b */
                class A {}

                $a = new A();
                $a->b = 1;',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidPropertyAssignmentValue');
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPhpDocPropertyReadIsNotAssignableWithoutSet(): void
    {
        Config::getInstance()->use_phpdoc_property_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @property-read string $b */
                class A {}

                $a = new A();
                $a->b = "b";',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UndefinedPropertyAssignment');
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPhpDocPropertyAssignmentWithoutSetNeedsTheConfigOption(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @property string $b */
                class A {}

                $a = new A();
                $a->b = "b";',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UndefinedPropertyAssignment');
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPhpDocPropertyDoesNotMakeAnInaccessiblePropertyAssignable(): void
    {
        Config::getInstance()->use_phpdoc_property_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @property string $p */
                class Priv {
                    private string $p = "";
                }

                $x = new Priv();
                $x->p = "a";',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InaccessibleProperty - somefile.php:8:17 - Cannot access private property Priv::$p');
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPhpDocPropertyAssignmentOfAClassAllowingDynamicPropertiesChecksTheType(): void
    {
        $this->project_analyzer->setPhpVersion('8.2', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @property string $d */
                #[AllowDynamicProperties]
                class D {}

                $d = new D();
                $d->d = "a";
                $d->d = 1;',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage(
            'InvalidPropertyAssignmentValue - somefile.php:8:25 - $d->d with declared type \'string\' cannot be assigned type \'1\'',
        );
        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'magicSetterAnalysesTheAssignedValueOnce' => [
                'code' => '<?php
                    final class S {
                        public function __set(string $n, int $v): void {}
                    }

                    /** @psalm-suppress UndefinedMagicPropertyAssignment */
                    function plain(S $s): void {
                        $i = 0;
                        $s->a = ++$i;
                        /** @psalm-check-type-exact $i = 1 */
                    }

                    /** @psalm-suppress UndefinedMagicPropertyAssignment */
                    function byLiteralName(S $s): void {
                        $i = 0;
                        $s->{"a"} = ++$i;
                        /** @psalm-check-type-exact $i = 1 */
                    }',
            ],
            'magicSetterKeepsTheClosureAssignedToIt' => [
                'code' => '<?php
                    final class S {
                        public function __set(string $n, callable $v): void {}
                    }

                    /** @psalm-suppress UndefinedMagicPropertyAssignment */
                    function f(S $s): void {
                        $s->handler = static fn(int $x): int => $x + 1;
                    }',
            ],
            'magicSetterNarrowsAnAssignedVariable' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class T {
                        /** @psalm-assert int $v */
                        public function __set(string $n, mixed $v): void {}
                    }

                    function g(T $t, mixed $m): void {
                        $t->a = $m;
                        /** @psalm-check-type-exact $m = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicSetterInfersAnUntypedClosureParameter' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class S {
                        /** @param Closure(int): int $v */
                        public function __set(string $n, Closure $v): void {}
                    }

                    function f(S $s): void {
                        $s->h = function ($x) { return $x + 1; };
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType', 'MissingClosureParamType', 'MixedOperand'],
            ],
            'magicSetterInfersForInaccessibleAndLiteralNames' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class S {
                        private mixed $a = null;
                        /** @param Closure(int): int $v */
                        public function __set(string $n, Closure $v): void {}
                    }

                    function f(S $s): void {
                        $s->a = function ($x) { return $x + 1; };
                        $s->{"b"} = function ($x) { return $x + 1; };
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType', 'MissingClosureParamType', 'MixedOperand'],
            ],
            'magicSetterInfersAnUntypedArrowFunctionParameter' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class S {
                        /** @param Closure(int): int $v */
                        public function __set(string $n, Closure $v): void {}
                    }

                    function f(S $s): void {
                        $s->h = fn($x): int => $x + 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType', 'MixedOperand', 'MixedReturnStatement'],
            ],
            'magicSetterNarrowsAnAssignedPropertyFetch' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class T {
                        /** @psalm-assert int $v */
                        public function __set(string $n, mixed $v): void {}
                    }
                    final class Holder {
                        public mixed $p = null;
                    }

                    function a(T $t, Holder $o): void {
                        $t->a = $o->p;
                        /** @psalm-check-type-exact $o->p = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicSetterNarrowsAnAssignedArrayItem' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class T {
                        /** @psalm-assert int $v */
                        public function __set(string $n, mixed $v): void {}
                    }

                    /** @param array{k: mixed} $arr */
                    function a(T $t, array $arr): void {
                        $t->b = $arr["k"];
                        /** @psalm-check-type-exact $arr = array{k: int} */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicSetterNarrowsAnAssignedArrayItemWithAVariableKey' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class T {
                        /** @psalm-assert int $v */
                        public function __set(string $n, mixed $v): void {}
                    }

                    /** @param array<string, mixed> $arr */
                    function a(T $t, array $arr, string $key): void {
                        $t->a = $arr[$key];
                        $x = $arr[$key];
                        /** @psalm-check-type-exact $x = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicSetterNarrowsAnAssignedStaticProperty' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class T {
                        /** @psalm-assert int $v */
                        public function __set(string $n, mixed $v): void {}
                    }

                    final class Stat {
                        public static mixed $p = null;
                    }

                    function a(T $t): void {
                        $t->b = Stat::$p;
                        $y = Stat::$p;
                        /** @psalm-check-type-exact $y = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicSetterKeepsAClosureInAnArrayAssignedToIt' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class L {
                        /** @param array{cb: Closure(int): int} $v */
                        public function __set(string $n, array $v): void {}
                    }

                    function b(L $l): void {
                        $l->h = ["cb" => function ($x) { return $x + 1; }];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType', 'MissingClosureReturnType', 'MixedOperand', 'MixedAssignment', 'MixedReturnStatement'],
                'php_version' => '8.0',
            ],
            'magicSetterInfersAClosureAssignedToANestedReceiver' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class S {
                        /** @param Closure(int): int $v */
                        public function __set(string $n, Closure $v): void {}
                    }
                    final class Holder {
                        public function __construct(public S $s) {}
                    }

                    function b(Holder $h): void {
                        $h->s->h = function ($x) { return $x + 1; };
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType', 'MissingClosureParamType', 'MixedOperand'],
                'php_version' => '8.0',
            ],
            'magicPropertyOfACallResultIsAssignedAValueOfItsType' => [
                'code' => '<?php
                    /**
                     * @property string $name
                     * @psalm-seal-properties
                     */
                    final class Model {
                        /** @return mixed */
                        public function __get(string $n) { return null; }
                        /** @param mixed $v */
                        public function __set(string $n, $v): void {}
                    }

                    function model(): Model { return new Model(); }

                    /**
                     * @property-read int $id
                     * @psalm-no-seal-properties
                     */
                    final class Open {
                        /** @return mixed */
                        public function __get(string $n) { return null; }
                        /** @param mixed $v */
                        public function __set(string $n, $v): void {}
                    }

                    function open(): Open { return new Open(); }

                    model()->name = "a";
                    open()->anything = 1;',
            ],
            'unsetOfAPrivatePropertyReadThroughGet' => [
                'code' => '<?php
                    /** @property ?string $s */
                    final class M {
                        private ?string $s = null;

                        public function __get(string $n): ?string {
                            return $n === "s" ? $this->s : null;
                        }

                        public function __unset(string $n): void {
                            if ($n === "s") {
                                $this->s = null;
                            }
                        }
                    }

                    function f(M $m): void {
                        if ($m->s !== null) {
                            unset($m->s);
                        }
                    }',
            ],
            'issetOfAMagicPropertyThatNeverReturnsNullCanFail' => [
                'code' => '<?php
                    final class Bag {
                        public function __get(string $name): string {
                            return $name;
                        }

                        public function __isset(string $name): bool {
                            return $name === "known";
                        }
                    }

                    function read(Bag $bag): string {
                        if (!isset($bag->known)) {
                            return "unknown";
                        }

                        return $bag->known;
                    }',
            ],
            'issetOnThisOfAMagicPropertyNamedByOneOfSeveralLiteralsSurvivesAnUnrelatedWrite' => [
                'code' => '<?php
                    class Entity {
                        /** @var array<string, mixed> */
                        protected array $values = [];
                        /** @var array<string, mixed> */
                        protected array $entityKeys = [];

                        public function __get(string $name): mixed { return $this->values[$name] ?? null; }
                        public function __isset(string $name): bool { return isset($this->values[$name]); }

                        public function idOneHop(): mixed {
                            $this->entityKeys["id"] = 1;
                            return 1;
                        }
                    }

                    final class User extends Entity {
                        public function preSave(): void {
                            foreach (["user_cancel_method", "user_cancel_notify"] as $key) {
                                if (isset($this->{$key})) {
                                    echo (string) $this->idOneHop(), (string) $this->{$key};
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicPropertyThatIsNotSetIsStillReadThroughGet' => [
                'code' => '<?php
                    final class Node {
                        public function __get(string $name): Node {
                            return new Node();
                        }

                        public function __isset(string $name): bool {
                            return $name === "title";
                        }

                        public function getName(): string {
                            return "node";
                        }
                    }

                    function f(Node $node): string {
                        if (isset($node->title)) {
                            error_log("t");
                        }

                        return $node->title->getName();
                    }

                    $node = new Node();
                    if (!isset($node->title)) {
                        $not_set = $node->title;
                    }
                    $after = $node->title;',
                'assertions' => [
                    '$not_set===' => 'Node',
                    '$after===' => 'Node',
                ],
            ],
            'magicPropertyThatCanBeNullIsNullWhereItIsNotSet' => [
                'code' => '<?php
                    final class Node {
                        public function __get(string $name): ?Node {
                            return null;
                        }

                        public function __isset(string $name): bool {
                            return false;
                        }
                    }

                    $node = new Node();
                    if (!isset($node->title)) {
                        $not_set = $node->title;
                    }',
                'assertions' => [
                    '$not_set===' => 'null',
                ],
            ],
            'nestedIssetOfMagicPropertiesInAnAnd' => [
                'code' => '<?php
                    final class Node {
                        public function __get(string $name): Node {
                            return new Node();
                        }

                        public function __isset(string $name): bool {
                            return $name === "a";
                        }
                    }

                    function g(Node $node): void {
                        if (isset($node->a) && isset($node->a->b)) {
                            error_log("set");
                        }
                    }',
            ],
            'coalesceOfAMagicPropertyThatNeverReturnsNull' => [
                'code' => '<?php
                    final class Bag {
                        public function __get(string $name): string {
                            return $name;
                        }

                        public function __isset(string $name): bool {
                            return $name === "known";
                        }
                    }

                    $bag = new Bag();
                    $t = $bag->x ?? null;',
                'assertions' => [
                    '$t' => 'null|string',
                ],
            ],
            'issetOfAPseudoPropertyCanFail' => [
                'code' => '<?php
                    /**
                     * @property string $known
                     */
                    final class Bag {
                        public function __get(string $name): string {
                            return $name;
                        }

                        public function __isset(string $name): bool {
                            return $name === "known";
                        }
                    }

                    function read(Bag $bag): string {
                        if (!isset($bag->known)) {
                            return "unknown";
                        }

                        return $bag->known;
                    }',
            ],
            'propertyAnnotationWithATemplateOfAUsedTraitIsLocalizedInTheClass' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @property T|null $at
                     */
                    trait Tr {
                        public function __get(string $name): mixed {
                            return null;
                        }
                        public function __set(string $name, mixed $value): void {}
                    }

                    final class C {
                        /** @use Tr<int> */
                        use Tr;

                        public function fill(): void {
                            $this->at = 5;
                        }
                    }

                    $at = (new C())->at;',
                'assertions' => [
                    '$at===' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyAnnotationWithATemplateIsWrittenAndReadThroughAGenericObject' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @property T $item
                     * @property-write T $out
                     */
                    final class Box {
                        public function __get(string $name): mixed {
                            return null;
                        }
                        public function __set(string $name, mixed $value): void {}
                    }

                    /** @param Box<stdClass> $box */
                    function fill(Box $box): stdClass {
                        $box->item = new stdClass();
                        $box->out = new stdClass();
                        $box->__set("item", new stdClass());
                        return $box->item;
                    }

                    /** @var Box<stdClass> $box */
                    $box = new Box();
                    $read = $box->__get("item");',
                'assertions' => [
                    '$read===' => 'stdClass',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicGetterCalledDirectlyResolvesStaticAndTemplatesAsAFetchDoes' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @property static $me
                     * @property T $value
                     */
                    class Node {
                        public function __get(string $name): mixed {
                            return $name;
                        }
                    }

                    /** @extends Node<5> */
                    final class Leaf extends Node {
                        public int $size = 1;
                    }

                    function leafSize(Leaf $leaf): int {
                        return $leaf->__get("me")->size;
                    }

                    $leaf = new Leaf();
                    $me = $leaf->__get("me");
                    $value = $leaf->__get("value");',
                'assertions' => [
                    '$me===' => 'Leaf&static',
                    '$value===' => '5',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicSetterCalledWithNamedArgumentsInAnotherOrder' => [
                'code' => '<?php
                    /**
                     * @property string $foo
                     * @psalm-seal-properties
                     */
                    final class A {
                        public function __set(string $name, mixed $value): void {}
                    }

                    (new A())->__set(value: "bar", name: "foo");',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyAnnotationWithATemplateOfTheParentIsLocalizedInTheChild' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @property T|null $at
                     */
                    abstract class Base {
                        public function __get(string $name): mixed {
                            return null;
                        }
                        public function __set(string $name, mixed $value): void {}
                    }

                    /** @extends Base<int> */
                    class Child extends Base {
                        public function fill(): void {
                            $this->at = 5;
                        }
                    }

                    final class GrandChild extends Child {}

                    $at = (new Child())->at;
                    $grandChildAt = (new GrandChild())->at;',
                'assertions' => [
                    '$at===' => 'int|null',
                    '$grandChildAt===' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfTheChildHidesThePropertyAnnotationOfTheParent' => [
                'code' => '<?php
                    /**
                     * @property string|null $value
                     */
                    abstract class Base {
                        public function __get(string $name): mixed {
                            return null;
                        }
                        public function __set(string $name, mixed $value): void {}
                    }

                    class Child extends Base {
                        public int $value = 0;

                        public function fill(): void {
                            $this->value = 5;
                        }
                    }

                    final class GrandChild extends Child {}

                    $value = (new Child())->value;
                    $grandChildValue = (new GrandChild())->value;',
                'assertions' => [
                    '$value===' => 'int',
                    '$grandChildValue===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfATraitHidesThePropertyAnnotationOfTheParent' => [
                'code' => '<?php
                    /**
                     * @property string|null $value
                     */
                    abstract class Base {
                        public function __get(string $name): mixed {
                            return null;
                        }
                        public function __set(string $name, mixed $value): void {}
                    }

                    trait HasValue {
                        public int $value = 0;
                    }

                    final class Child extends Base {
                        use HasValue;

                        public function fill(): void {
                            $this->value = 5;
                        }
                    }

                    $value = (new Child())->value;',
                'assertions' => [
                    '$value===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedPropertyOfTheChildKeepsItsTypeInsideAndTheParentAnnotationOutside' => [
                'code' => '<?php
                    /**
                     * @property string|null $value
                     */
                    abstract class Base {
                        public function __get(string $name): mixed {
                            return null;
                        }
                        public function __set(string $name, mixed $value): void {}
                    }

                    final class Child extends Base {
                        protected int $value = 0;

                        public function fill(): void {
                            $this->value = 5;
                        }

                        public function get(): int {
                            return $this->value;
                        }
                    }

                    $child = new Child();
                    $value = $child->value;
                    $child->value = "a";',
                'assertions' => [
                    '$value===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privatePropertyOfTheChildKeepsItsTypeInsideAndTheParentWriteAnnotationOutside' => [
                'code' => '<?php
                    /**
                     * @property-write int $value
                     */
                    abstract class Base {
                        public function __set(string $name, mixed $value): void {}
                    }

                    final class Child extends Base {
                        private string $value = "";

                        public function fill(): void {
                            $this->value = "a";
                        }
                    }

                    (new Child())->value = 5;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedPropertyKeepsItsTypeInsideTheClassAndItsAnnotationOutside' => [
                'code' => '<?php
                    /**
                     * @property string|null $value
                     */
                    final class Single {
                        protected int $value = 0;

                        public function __get(string $name): mixed {
                            return null;
                        }

                        public function get(): int {
                            return $this->value;
                        }
                    }

                    $value = (new Single())->value;',
                'assertions' => [
                    '$value===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedPropertyKeepsItsTypeInsideTheClassAndTheAnnotationOfItsTraitOutside' => [
                'code' => '<?php
                    /**
                     * @property string|null $value
                     */
                    trait Magic {
                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    final class Single {
                        use Magic;

                        protected int $value = 0;

                        public function get(): int {
                            return $this->value;
                        }
                    }

                    $value = (new Single())->value;',
                'assertions' => [
                    '$value===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfTheChildHidesThePropertyAnnotationOfAGenericParent' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @property T|null $value
                     */
                    abstract class Base {
                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    /** @extends Base<string> */
                    final class Child extends Base {
                        public int $value = 0;

                        public function get(): int {
                            return $this->value;
                        }
                    }

                    $value = (new Child())->value;',
                'assertions' => [
                    '$value===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'publicPropertyOfTheClassHidesThePropertyAnnotationOfItsTrait' => [
                'code' => '<?php
                    /**
                     * @property string|null $value
                     */
                    trait Magic {
                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    final class Single {
                        use Magic;

                        public int $value = 0;

                        public function get(): int {
                            return $this->value;
                        }
                    }

                    $value = (new Single())->value;',
                'assertions' => [
                    '$value===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeAnnotationOfTheChildDoesNotNarrowTheReadsOfItsPublicProperty' => [
                'code' => '<?php
                    /**
                     * @property-read string|null $value
                     */
                    abstract class Base {
                        public function __get(string $name): mixed {
                            return null;
                        }
                        public function __set(string $name, mixed $value): void {}
                    }

                    /**
                     * @property-write int $value
                     */
                    final class Child extends Base {
                        public int $value = 0;

                        public function get(): int {
                            return $this->value;
                        }
                    }

                    $value = (new Child())->value;',
                'assertions' => [
                    '$value===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyAnnotationThatTheChildRepeatsNarrowsItsPublicProperty' => [
                'code' => '<?php
                    /**
                     * @property string $value
                     */
                    abstract class Base {
                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    /**
                     * @property string $value
                     */
                    final class Child extends Base {
                        public mixed $value = "";
                    }

                    $value = (new Child())->value;',
                'assertions' => [
                    '$value===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyAnnotationOfATraitWithoutMagicNarrowsTheProtectedPropertyOfTheClass' => [
                'code' => '<?php
                    interface Container {
                        public function get(string $id): object;
                    }

                    /**
                     * @property Container $container
                     */
                    trait UsesContainer {
                        public function service(): object {
                            return $this->container->get("a");
                        }
                    }

                    final class Service {
                        use UsesContainer;

                        /** @var mixed */
                        protected $container;

                        public function other(): object {
                            return $this->container->get("b");
                        }
                    }',
            ],
            'propertyAnnotationWithoutMagicNarrowsThePrivatePropertyOfTheClass' => [
                'code' => '<?php
                    class Container {}
                    final class GenericContainer extends Container {
                        public function singleton(): void {}
                    }

                    /**
                     * @property GenericContainer $container
                     */
                    final class Discovery {
                        public function __construct(private Container $container) {}

                        public function apply(): void {
                            $this->container->singleton();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PropertyTypeCoercion'],
                'php_version' => '8.0',
            ],
            'propertyAnnotationDescribesAProtectedPropertyNarrowedFromOutside' => [
                'code' => '<?php
                    /**
                     * @property int $size
                     */
                    final class Limit {
                        protected int|string|null $size = null;

                        public function __get(string $name): mixed {
                            return 0;
                        }
                    }

                    function f(Limit $limit): int {
                        if ($limit->size && $limit->size < 5) {
                            return $limit->size;
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfTheChildHidesTheAnnotationOfAParentWithOnlyAMagicGetter' => [
                'code' => '<?php
                    /**
                     * @property object|false|null $connection
                     */
                    abstract class FileTransfer {
                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    final class SSH extends FileTransfer {
                        /** @var resource|false */
                        protected $connection = false;

                        /** @param resource|false $connection */
                        public function connect($connection): void {
                            $this->connection = $connection;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedPropertyRedeclaredBySiblingIsReadDirectlyFromAnotherChild' => [
                'code' => '<?php
                    /**
                     * @property string $value
                     */
                    abstract class Base {
                        protected int|string $value = 0;

                        public function __get(string $name): mixed {
                            return "";
                        }
                    }

                    final class Other extends Base {
                        protected int|string $value = 1;
                    }

                    final class Reader extends Base {
                        public function read(Other $other): int {
                            if ($other->value && is_int($other->value)) {
                                return $other->value;
                            }

                            return 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedPropertyIsReadDirectlyFromATraitOfTheClass' => [
                'code' => '<?php
                    trait Reads {
                        public function read(self $other): int {
                            if ($other->value && is_int($other->value)) {
                                return $other->value;
                            }

                            return 0;
                        }
                    }

                    /**
                     * @property string $value
                     */
                    final class Holder {
                        use Reads;

                        protected int|string $value = 0;

                        public function __get(string $name): mixed {
                            return "";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyAnnotationDescribesAProtectedPropertyNarrowedInAnUnrelatedTrait' => [
                'code' => '<?php
                    /**
                     * @property int $size
                     */
                    final class Limit {
                        protected int|string|null $size = null;

                        public function __get(string $name): mixed {
                            return 0;
                        }
                    }

                    trait UsesLimit {
                        public function read(Limit $limit): int {
                            if ($limit->size && $limit->size < 5) {
                                return $limit->size;
                            }

                            return 0;
                        }
                    }

                    final class Reader {
                        use UsesLimit;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyAnnotationOfTheClassNarrowsItsPublicProperty' => [
                'code' => '<?php
                    /**
                     * @property list<int> $items
                     */
                    final class Bag {
                        public array $items = [];
                    }

                    $items = (new Bag())->items;',
                'assertions' => [
                    '$items===' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyAnnotationOfTheClassNarrowsThePublicPropertyOfItsTrait' => [
                'code' => '<?php
                    trait HasValue {
                        public string|int $value = 0;
                    }

                    /**
                     * @property int $value
                     */
                    final class Child {
                        use HasValue;
                    }

                    $value = (new Child())->value;',
                'assertions' => [
                    '$value===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyAnnotationOfTheChildNarrowsAPublicPropertyThatTheParentAnnotates' => [
                'code' => '<?php
                    /**
                     * @property string $value
                     */
                    abstract class Base {
                        public mixed $value = "";

                        public function __get(string $name): mixed {
                            return null;
                        }
                    }

                    /**
                     * @property int $value
                     */
                    final class Child extends Base {}

                    $value = (new Child())->value;',
                'assertions' => [
                    '$value===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyAnnotationOfTheChildNarrowsThePropertyOfTheParent' => [
                'code' => '<?php
                    abstract class Base {
                        /** @var mixed */
                        public $value;
                    }

                    /**
                     * @property int $value
                     */
                    final class Child extends Base {}

                    $value = (new Child())->value;',
                'assertions' => [
                    '$value===' => 'int',
                ],
            ],
            'propertyAnnotationOfTheParentDescribesItsInheritedProperty' => [
                'code' => '<?php
                    /**
                     * @property-read int $value
                     */
                    abstract class Base {
                        /** @var int|string */
                        protected $value = 0;

                        public function __get(string $name): mixed {
                            return $this->$name;
                        }
                    }

                    final class Child extends Base {}

                    $value = (new Child())->value;',
                'assertions' => [
                    '$value===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfPseudoPropertyIsNarrowedByAnEqualityCheck' => [
                'code' => '<?php
                    enum Foo: string {
                        case Bar = "bar";
                        case Lee = "lee";
                    }

                    /** @property value-of<Foo> $attr */
                    class Holder {
                        public function __set(string $name, mixed $value): void {}
                        public function __get(string $name): mixed {
                            return null;
                        }

                        public function check(): string {
                            if ($this->attr === Foo::Bar->value) {
                                return "bar";
                            }

                            if ($this->attr === Foo::Lee->value) {
                                return "lee";
                            }

                            return "";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType', 'UnevaluatedCode'],
                'php_version' => '8.1',
            ],
            'magicGetReturnsTheTypesItsPropertiesDeclareForTheirNames' => [
                'code' => '<?php
                    /**
                     * @property string $name
                     * @property-read int $count
                     * @property-write bool $flag
                     */
                    final class Magic {
                        /** @var array<string, mixed> */
                        private array $data = [];

                        /**
                         * @return mixed
                         */
                        public function __get(string $property) {
                            if ($property === "name") {
                                return "a";
                            }

                            if ($property === "count") {
                                return 1;
                            }

                            if ($property === "flag") {
                                return "written only";
                            }

                            if ($property === "undeclared") {
                                return [];
                            }

                            return $this->data[$property] ?? null;
                        }

                        /** @param mixed $value */
                        public function __set(string $property, $value): void {
                            $this->data[$property] = $value;
                        }
                    }',
            ],
            'magicGetReturnForAPropertyOfAGenericParentIsCheckedAgainstItsTypeArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @property T $value
                     */
                    abstract class Base {}

                    /** @extends Base<int> */
                    final class IntBox extends Base {
                        public function __get(string $name): mixed {
                            if ($name === "value") {
                                return 5;
                            }
                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicGetReturnForAPropertyNameAssignedToIsNotChecked' => [
                'code' => '<?php
                    /**
                     * @property int $id
                     */
                    final class Magic {
                        /**
                         * @return mixed
                         */
                        public function __get(string $property) {
                            if ($property === "id") {
                                $property = "other";

                                return $property;
                            }

                            return null;
                        }
                    }',
            ],
            'magicGetReturnOfAnIgnoredNullOrFalseIsNotReported' => [
                'code' => '<?php
                    final class Source {
                        /** @psalm-ignore-nullable-return */
                        public function get(): ?string {
                            return rand(0, 1) ? "a" : null;
                        }

                        /** @psalm-ignore-falsable-return */
                        public function getOrFalse(): string|false {
                            return rand(0, 1) ? "a" : false;
                        }
                    }

                    /**
                     * @property string $n
                     * @property string $m
                     */
                    final class Magic {
                        public function __construct(private Source $source) {}

                        public function __get(string $name): mixed {
                            if ($name === "n") {
                                return $this->source->get();
                            }

                            if ($name === "m") {
                                return $this->source->getOrFalse();
                            }

                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicGetReturnOfAValueOnlyItsMixedPartsMayNotMatchIsNotReported' => [
                'code' => '<?php
                    /**
                     * @property string[] $list
                     */
                    final class Magic {
                        /** @var array */
                        private array $raw = [];

                        public function __get(string $name): mixed {
                            if ($name === "list") {
                                return $this->raw;
                            }

                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicGetReturnForANameAssignedToInAnEnclosingBlockIsNotChecked' => [
                'code' => '<?php
                    /**
                     * @property string $alias
                     * @property int $id
                     */
                    final class Magic {
                        private bool $flag = false;

                        public function __get(string $name): mixed {
                            if ($name === "alias") {
                                $name = "id";

                                if ($this->flag) {
                                    return "text";
                                }

                                return "text";
                            }

                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicGetReturnForANameAssignedToBeforeAnIfOrASwitchIsNotChecked' => [
                'code' => '<?php
                    /**
                     * @property int $id
                     */
                    final class WithIf {
                        public function __get(string $name): mixed {
                            $name = strtolower($name);

                            if ($name === "id") {
                                return "text";
                            }

                            return null;
                        }
                    }

                    /**
                     * @property int $id
                     */
                    final class WithSwitch {
                        public function __get(string $name): mixed {
                            $name = strtolower($name);

                            switch ($name) {
                                case "id":
                                    return "text";
                            }

                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicGetReturnForANameWrittenIntoAnOffsetOrChangedByReferenceIsNotChecked' => [
                'code' => '<?php
                    /**
                     * @property string $alias
                     * @property int $id
                     */
                    final class Magic {
                        private function normalise(string &$name): void {
                            $name = $name === "alias" ? "id" : "alias";
                        }

                        public function __get(string $name): mixed {
                            $this->normalise($name);

                            if ($name === "id") {
                                return "text";
                            }

                            return null;
                        }
                    }

                    /**
                     * @property int $id
                     */
                    final class Offset {
                        public function __get(string $name): mixed {
                            $name[0] = "i";

                            if ($name === "id") {
                                return "text";
                            }

                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicGetNameKeepsItsClassStringType' => [
                'code' => '<?php
                    interface MakeMe {
                        public function __construct();
                    }

                    final class A implements MakeMe {
                        public function __construct() {}
                    }

                    final class IAmMagic {
                        /** @psalm-param class-string<MakeMe> $name */
                        public function __get(string $name): object {
                            return new $name();
                        }
                    }

                    $magic = new IAmMagic();
                    $made = $magic->{A::class};',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicPropertyFetch', 'MixedAssignment'],
            ],
            'magicGetNameOfAStringVariableKeepsItsType' => [
                'code' => '<?php
                    final class IAmMagic {
                        /** @psalm-param non-empty-string $name */
                        public function __get(string $name): int {
                            return strlen($name);
                        }
                    }

                    /** @var non-empty-string $key */
                    $key = "a";
                    $magic = new IAmMagic();
                    $value = $magic->$key;',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicPropertyFetch', 'MixedAssignment'],
            ],
            'propertyDocblock' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @property string $foo
                     */
                    class A {
                        /** @param string $name */
                        public function __get($name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /**
                         * @param string $name
                         * @param mixed $value
                         */
                        public function __set($name, $value): void {
                        }
                    }

                    $a = new A();
                    $a->foo = "hello";',
            ],
            'propertyOfTypeClassDocblock' => [
                'code' => '<?php
                    namespace Bar;

                    class PropertyType {}

                    /**
                     * @property PropertyType $foo
                     */
                    class A {
                        /** @param string $name */
                        public function __get($name): ?PropertyType {
                            if ($name === "foo") {
                                return new PropertyType();
                            }

                            return null;
                        }

                        /**
                         * @param string $name
                         * @param mixed $value
                         */
                        public function __set($name, $value): void {
                        }
                    }

                    $a = new A();
                    $a->foo = new PropertyType();',
            ],
            'propertySealedDocblockDefinedPropertyFetch' => [
                'code' => '<?php
                    namespace Bar;
                    /**
                     * @property string $foo
                     * @psalm-seal-properties
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }
                    }

                    $a = new A();
                    echo $a->foo;',
            ],
            'noSealPropertiesOfAClassWinsOverItsSealedParent' => [
                'code' => '<?php
                    /** @psalm-seal-properties */
                    class SealedParent {
                        public function __get(string $name): mixed { return $name; }
                    }
                    /** @psalm-no-seal-properties */
                    class OpenChild extends SealedParent {}

                    /** @psalm-suppress MixedAssignment */
                    $value = (new OpenChild())->anything;',
                'assertions' => [
                    '$value' => 'mixed',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyTagOfAChildOfAnUnsealedClassDoesNotSealIt' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    class OpenParent {
                        public function __get(string $name): string { return $name; }
                    }
                    /** @property int $known */
                    class Child extends OpenParent {}

                    echo (new Child())->anything;',
            ],
            /**
             * With a magic setter and no annotations specifying properties or types, we can
             * set anything we want on any variable name. The magic setter is trusted to figure
             * it out.
             */
            'magicSetterUndefinedPropertyNoAnnotation' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }

                        public function goodSet(): void {
                            $this->__set("foo", new stdClass());
                        }
                    }',
            ],
            'undeclaredPropertyWrittenThroughSetIsReadThroughGet' => [
                'code' => '<?php
                    final class Prop {
                        public function __construct(public string $value) {}
                    }

                    final class Event {
                        /** @var array<string, Prop> */
                        private array $props = [];

                        public function __get(string $name): ?Prop {
                            return $this->props[$name] ?? null;
                        }

                        public function __set(string $name, ?string $value): void {
                            $this->props[$name] = new Prop((string) $value);
                        }
                    }

                    final class Bag {
                        /** @var array<string, int|string> */
                        private array $items = [];

                        public function __get(string $name): int|string|null {
                            return $this->items[$name] ?? null;
                        }

                        public function __set(string $name, int|string $value): void {
                            $this->items[$name] = $value;
                        }
                    }

                    final class Transfer {
                        private ?Prop $connection = null;

                        /** @return string|bool */
                        public function __get(string $name) {
                            return $name;
                        }

                        public function __set(string $name, Prop|false $value): void {
                            $this->connection = $value ?: null;
                        }
                    }

                    class Node {}

                    class Element extends Node {
                        public function __get(string $name): parent {
                            echo $name;
                            return new Node();
                        }

                        public function __set(string $name, string $value): void {
                            echo $name, $value;
                        }
                    }

                    final class Link extends Element {}

                    $event = new Event();
                    $written = $event->start = "2020-01-01";
                    $read = $event->start;
                    $event->end = rand(0, 1) ? "2020-01-02" : null;
                    $end = $event->end;

                    $transfer = new Transfer();
                    $transfer->link = rand(0, 1) ? new Prop("a") : false;
                    $link = $transfer->link;

                    $link_element = new Link();
                    $link_element->owner = "a";
                    $owner = $link_element->owner;

                    $bag = new Bag();
                    $bag->item = "a";
                    $item = $bag->item;',
                'assertions' => [
                    '$written===' => "'2020-01-01'",
                    '$read===' => 'Prop|null',
                    '$end===' => 'Prop|null',
                    '$link' => 'Prop|false',
                    '$owner===' => 'Node',
                    '$item===' => "'a'",
                ],
                'ignored_issues' => ['UndefinedMagicPropertyAssignment', 'UndefinedMagicPropertyFetch'],
                'php_version' => '8.0',
            ],
            'writeOnlyPropertyWrittenThroughSetIsReadThroughGet' => [
                'code' => '<?php
                    final class Prop {}

                    /**
                     * @property-write string $start
                     * @property-write string|Prop $end
                     */
                    final class Event {
                        public function __get(string $name): ?Prop {
                            return $name === "" ? null : new Prop();
                        }

                        public function __set(string $name, string|Prop $value): void {
                            echo $name, is_string($value) ? $value : "";
                        }
                    }

                    $event = new Event();
                    $event->start = "a";
                    $start = $event->start;

                    $event->end = new Prop();
                    $end = $event->end;',
                'assertions' => [
                    '$start===' => 'Prop|null',
                    '$end===' => 'Prop',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeOnlyPropertyOfAMixinIsReadThroughTheGetOfTheClass' => [
                'code' => '<?php
                    final class Prop {}

                    /** @property-write string $start */
                    final class Doc {
                        public function __get(string $name): Prop {
                            echo $name;
                            return new Prop();
                        }

                        public function __set(string $name, string $value): void {
                            echo $name, $value;
                        }
                    }

                    /** @property-write string $start */
                    final class DocWithoutGet {}

                    /** @mixin Doc */
                    final class Wrapper {
                        public function __get(string $name): string {
                            return $name;
                        }

                        public function __set(string $name, string $value): void {
                            echo $name, $value;
                        }
                    }

                    /** @mixin DocWithoutGet */
                    final class PropWrapper {
                        public function __get(string $name): ?Prop {
                            return $name === "" ? null : new Prop();
                        }

                        public function __set(string $name, string $value): void {
                            echo $name, $value;
                        }
                    }

                    $wrapper = new Wrapper();
                    $wrapper->start = "a";
                    $start = $wrapper->start;

                    $prop_wrapper = new PropWrapper();
                    $prop_wrapper->start = "a";
                    $prop = $prop_wrapper->start;',
                'assertions' => [
                    '$start===' => "'a'",
                    '$prop===' => 'Prop|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentToAUnionGivesTheValueEachClassStores' => [
                'code' => '<?php
                    final class Prop {}

                    final class Event {
                        public function __get(string $name): ?Prop {
                            return $name === "" ? null : new Prop();
                        }

                        public function __set(string $name, int $value): void {
                            echo $name, $value;
                        }
                    }

                    final class Declared {
                        public float $start = 0.0;
                    }

                    final class Bag {
                        public function __get(string $name): int {
                            return strlen($name);
                        }

                        public function __set(string $name, int $value): void {
                            echo $name, $value;
                        }
                    }

                    $object = rand(0, 1) ? new Event() : new Declared();
                    $written = $object->start = 1;

                    $bag = rand(0, 1) ? new Bag() : new Declared();
                    $put = $bag->start = 1;
                    $taken = $bag->start;

                    $event = new Event();
                    $given = $event->start = 1;',
                'assertions' => [
                    '$written===' => '1|float(1)',
                    '$put===' => '1|float(1)',
                    '$taken===' => '1|float(1)',
                    '$given===' => '1',
                ],
                'ignored_issues' => ['UndefinedMagicPropertyAssignment'],
                'php_version' => '8.0',
            ],
            'undeclaredPropertyIsReadAsWrittenWhenTheReturnOfGetIsNotKnown' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box {
                        /** @return list<T> */
                        public function __get(string $name): array {
                            echo $name;
                            return [];
                        }

                        public function __set(string $name, string $value): void {
                            echo $name, $value;
                        }
                    }

                    /** @extends Box<int> */
                    final class IntBox extends Box {}

                    /** @template T of array<int, string> */
                    final class Row {
                        /**
                         * @param T $cells
                         * @param key-of<T> $first
                         */
                        public function __construct(public array $cells, private int $first) {}

                        /** @return key-of<T> */
                        public function __get(string $name): int {
                            echo $name;
                            return $this->first;
                        }

                        public function __set(string $name, string $value): void {
                            echo $name, $value;
                        }
                    }

                    final class Choice {
                        /** @return ($name is "count" ? int : bool) */
                        public function __get(string $name) {
                            return $name === "count" ? 1 : true;
                        }

                        public function __set(string $name, string $value): void {
                            echo $name, $value;
                        }
                    }

                    #[AllowDynamicProperties]
                    final class Dynamic {
                        public function __get(string $name): int {
                            return strlen($name);
                        }

                        public function __set(string $name, string $value): void {
                            $this->$name = $value;
                        }
                    }

                    $box = new IntBox();
                    $box->start = "a";
                    $boxed = $box->start;

                    $row = new Row([1 => "b"], 1);
                    $row->start = "a";
                    $key = $row->start;

                    $choice = new Choice();
                    $choice->count = "a";
                    $chosen = $choice->count;

                    $dynamic = new Dynamic();
                    $dynamic->start = "a";
                    $created = $dynamic->start;',
                'assertions' => [
                    '$boxed===' => "'a'",
                    '$key===' => "'a'",
                    '$chosen===' => "'a'",
                    '$created===' => "'a'",
                ],
                'ignored_issues' => ['UndefinedMagicPropertyAssignment', 'UndefinedMagicPropertyFetch'],
                'php_version' => '8.2',
            ],
            'undeclaredPropertyOfAUnionIsReadAsEachClassGivesIt' => [
                'code' => '<?php
                    final class Prop {}

                    final class Event {
                        public function __get(string $name): ?Prop {
                            return $name === "" ? null : new Prop();
                        }

                        public function __set(string $name, string $value): void {
                            echo $name, $value;
                        }
                    }

                    final class Bag {
                        public function __get(string $name): string {
                            return $name;
                        }

                        public function __set(string $name, string $value): void {
                            echo $name, $value;
                        }
                    }

                    function write(Event|Bag $object): void {
                        $object->start = "a";
                        $read = $object->start;
                        /** @psalm-check-type-exact $read = \'a\'|Prop|null */
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicPropertyAssignment', 'UndefinedMagicPropertyFetch', 'UnusedVariable'],
                'php_version' => '8.0',
            ],
            /**
             * With a magic getter and no annotations specifying properties or types, we can
             * get anything we want with any variable name. The magic getter is trusted to figure
             * it out.
             */
            'magicGetterUndefinedPropertyNoAnnotation' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }

                        public function goodGet(): void {
                            echo $this->__get("foo");
                        }
                    }',
            ],
            /**
             * The property $foo is defined as a string with the `@property` annotation. We
             * use the magic setter to set it to a string, so everything is cool.
             */
            'magicSetterValidAssignmentType' => [
                'code' => '<?php
                    /**
                     * @property string $foo
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }

                        public function goodSet(): void {
                            $this->__set("foo", "value");
                        }
                    }',
            ],
            'magicGetterOnArrayValue' => [
                'code' => '<?php
                    /**
                     * @property string $send_type
                     * @psalm-seal-properties
                     */
                    final class b {
                        public function __set(string $key, mixed $value) {}
                    }

                    /**
                     * @param array<string, b> $objs
                     */
                    function test(string $k, array $objs): void {
                        $objs[$k]->send_type = "test";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyDocblockAssignmentToMixed' => [
                'code' => '<?php
                    /**
                     * @property string $foo
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }
                    }

                    /** @param mixed $b */
                    function foo($b) : void {
                        $a = new A();
                        $a->__set("foo", $b);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedPropertyTypeCoercion'],
            ],
            'namedPropertyByVariable' => [
                'code' => '<?php
                    class A {
                        /** @var string|null */
                        public $foo;

                        public function __get(string $var_name) : ?string {
                            if ($var_name === "foo") {
                                return $this->$var_name;
                            }

                            return null;
                        }
                    }',
            ],
            'getPropertyExplicitCall' => [
                'code' => '<?php
                    class A {
                        public function __get(string $name) {}

                        /**
                         * @param mixed $value
                         */
                        public function __set(string $name, $value) {}
                    }

                    /**
                     * @property string $test
                     */
                    class B extends A {
                        public function test(): string {
                            return $this->__get("test");
                        }
                    }',
            ],
            'inheritedGetPropertyExplicitCall' => [
                'code' => '<?php
                    /**
                     * @property string $test
                     */
                    class A {
                        public function __get(string $name) {}

                        /**
                         * @param mixed $value
                         */
                        public function __set(string $name, $value) {}
                    }

                    class B extends A {
                        public function test(): string {
                            return $this->__get("test");
                        }
                    }',
            ],
            'undefinedThisPropertyFetchWithMagic' => [
                'code' => '<?php
                    /**
                     * @property-read string $name
                     * @property string $otherName
                     */
                    class A {
                        public function __get(string $name): void {
                        }

                        public function goodGet(): void {
                            echo $this->name;
                        }
                        public function goodGet2(): void {
                            echo $this->otherName;
                        }
                    }
                    $a = new A();
                    echo $a->name;
                    echo $a->otherName;',
            ],
            'psalmUndefinedThisPropertyFetchWithMagic' => [
                'code' => '<?php
                    /**
                     * @psalm-property-read string $name
                     * @property string $otherName
                     */
                    class A {
                        public function __get(string $name): void {
                        }

                        public function goodGet(): void {
                            echo $this->name;
                        }
                        public function goodGet2(): void {
                            echo $this->otherName;
                        }
                    }
                    $a = new A();
                    echo $a->name;
                    echo $a->otherName;',
            ],
            'directFetchForMagicProperty' => [
                'code' => '<?php
                    /**
                     * @property string $test
                     */
                    class C {
                        public function __get(string $name)
                        {
                        }

                        /**
                         * @param mixed $value
                         */
                        public function __set(string $name, $value)
                        {
                        }

                        public function test(): string
                        {
                            return $this->test;
                        }
                    }',
            ],
            'magicPropertyFetchOnProtected' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    class C {
                        /** @var string */
                        protected $foo = "foo";

                        public function __get(string $name) {}

                        /**
                         * @param mixed $value
                         */
                        public function __set(string $name, $value)
                        {
                        }
                    }

                    $c = new C();
                    $c->foo = "bar";
                    echo $c->foo;',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'dontAssumeNonNullAfterPossibleMagicFetch' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    class C {
                        public function __get(string $name) : string {
                            return "hello";
                        }
                    }

                    function foo(?C $c) : void {
                        echo $c->foo;

                        if ($c) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullPropertyFetch'],
            ],
            'accessInMagicGet' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    class X {
                        public function __get(string $name) : string {
                            switch ($name) {
                                case "a":
                                    return $this->other;
                                case "other":
                                    return "foo";
                            }
                            return "default";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
            ],
            'overrideInheritedProperty' => [
                'code' => '<?php
                    interface ServiceInterface {}

                    class ConcreteService implements ServiceInterface {
                        public function getById(int $i) : void {}
                    }

                    class Foo
                    {
                        /** @var ServiceInterface */
                        protected $service;

                        public function __construct(ServiceInterface $service)
                        {
                            $this->service = $service;
                        }
                    }

                    /** @property ConcreteService $service */
                    class FooBar extends Foo
                    {
                        public function __construct(ConcreteService $concreteService)
                        {
                            parent::__construct($concreteService);
                        }

                        public function doSomething(): void
                        {
                            $this->service->getById(123);
                        }
                    }',
            ],
            'magicInterfacePropertyRead' => [
                'code' => '<?php
                    /**
                     * @property-read string $foo
                     * @psalm-seal-properties
                     */
                    interface GetterSetter {
                        /** @return mixed */
                        public function __get(string $key);
                        /** @param mixed $value */
                        public function __set(string $key, $value) : void;
                    }

                    /** @psalm-suppress NoInterfaceProperties */
                    function getFoo(GetterSetter $o) : string {
                        return $o->foo;
                    }',
            ],
            'phanMagicInterfacePropertyRead' => [
                'code' => '<?php
                    /**
                     * @psalm-property-read string $foo
                     * @psalm-seal-properties
                     */
                    interface GetterSetter {
                        /** @return mixed */
                        public function __get(string $key);
                        /** @param mixed $value */
                        public function __set(string $key, $value) : void;
                    }

                    /** @psalm-suppress NoInterfaceProperties */
                    function getFoo(GetterSetter $o) : string {
                        return $o->foo;
                    }',
            ],
            'magicInterfacePropertyWrite' => [
                'code' => '<?php
                    /**
                     * @property-write string $foo
                     * @psalm-seal-properties
                     */
                    interface GetterSetter {
                        /** @return mixed */
                        public function __get(string $key);
                        /** @param mixed $value */
                        public function __set(string $key, $value) : void;
                    }

                    /** @psalm-suppress NoInterfaceProperties */
                    function getFoo(GetterSetter $o) : void {
                        $o->foo = "hello";
                    }',
            ],
            'psalmMagicInterfacePropertyWrite' => [
                'code' => '<?php
                    /**
                     * @psalm-property-write string $foo
                     * @psalm-seal-properties
                     */
                    interface GetterSetter {
                        /** @return mixed */
                        public function __get(string $key);
                        /** @param mixed $value */
                        public function __set(string $key, $value) : void;
                    }

                    /** @psalm-suppress NoInterfaceProperties */
                    function getFoo(GetterSetter $o) : void {
                        $o->foo = "hello";
                    }',
            ],
            'magicPropertyOfAParentInterface' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @property-read string $name
                     * @property T $value
                     * @property int $id
                     */
                    interface Fields {
                        public function __get(string $key): mixed;
                        public function __set(string $key, mixed $value): void;
                    }

                    /**
                     * @extends Fields<float>
                     * @property positive-int $id
                     */
                    interface FloatFields extends Fields {}

                    /** @psalm-suppress NoInterfaceProperties */
                    function read(FloatFields $fields): void {
                        $name = $fields->name;
                        /** @psalm-check-type-exact $name = string */;
                        $value = $fields->value;
                        /** @psalm-check-type-exact $value = float */;
                        $id = $fields->id;
                        /** @psalm-check-type-exact $id = int<1, max> */;
                        $fields->value = 1.5;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmPropertyDocblock' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @psalm-property string $foo
                     */
                    class A {
                        /** @param string $name */
                        public function __get($name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /**
                         * @param string $name
                         * @param mixed $value
                         */
                        public function __set($name, $value): void {
                        }
                    }

                    $a = new A();
                    $a->foo = "hello";',
            ],
            'overridePropertyAnnotations' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @property int $foo
                     * @psalm-property string $foo
                     */
                    class A {
                        /** @param string $name */
                        public function __get($name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /**
                         * @param string $name
                         * @param mixed $value
                         */
                        public function __set($name, $value): void {
                        }
                    }

                    $a = new A();
                    $a->foo = "hello";',
            ],
            'overrideWithReadWritePropertyAnnotations' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @psalm-property int $foo
                     * @property-read string $foo
                     * @property-write array $foo
                     */
                    class A {
                        /** @param string $name */
                        public function __get($name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /**
                         * @param string $name
                         * @param mixed $value
                         */
                        public function __set($name, $value): void {
                        }

                        public function takesString(string $s): void {}
                    }

                    $a = new A();
                    $a->foo = [];

                    $a = new A();
                    $a->takesString($a->foo);',
            ],
            'magicPropertyWrittenByCalleeKeepsItsDocblockType' => [
                'code' => '<?php
                    /**
                     * @property list<int> $items
                     */
                    final class A {
                        /** @var array<string, mixed> */
                        private array $data = [];

                        /** @return mixed */
                        public function __get(string $name) {
                            return $this->data[$name];
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                            $this->data[$name] = $value;
                        }

                        public function normalize(): void {
                            $this->items = array_values(array_unique($this->items));
                        }
                    }

                    function takesInt(int $_i): void {}

                    $a = new A();
                    $a->items = [1, 1, 2];
                    $a->normalize();
                    foreach ($a->items as $item) {
                        takesInt($item);
                    }',
            ],
            'magicPropertyKeepsItsDocblockTypeAfterAParentMethodWritesAPrivatePropertyOfTheSameName' => [
                'code' => '<?php
                    interface Template {}

                    final class DefaultTemplate implements Template {
                        public string $title = "";
                    }

                    /**
                     * @property-read DefaultTemplate $template
                     */
                    abstract class Control {
                        private Template $template;

                        public function __construct() {
                            $this->template = new DefaultTemplate();
                        }

                        public function __get(string $name): Template {
                            return $this->template;
                        }

                        public function flashMessage(): void {
                            $this->template = new DefaultTemplate();
                        }
                    }

                    final class Presenter extends Control {
                        public function render(): void {
                            $this->flashMessage();
                            $this->template->title = "Hello";
                        }
                    }

                    $presenter = new Presenter();
                    $presenter->flashMessage();
                    $template = $presenter->template;',
                'assertions' => [
                    '$template===' => 'DefaultTemplate',
                ],
            ],
            'magicPropertyKeepsItsDocblockTypeAfterAParentMethodWritesInWhatAPrivatePropertyOfTheSameNameHolds' => [
                'code' => '<?php
                    final class Bag {
                        /** @var array<mixed> */
                        public array $items = [];
                    }

                    final class Labels {
                        /** @var list<string> */
                        public array $items = [];
                    }

                    /**
                     * @property-read Labels $box
                     */
                    abstract class Base {
                        private Bag $box;

                        public function __construct() {
                            $this->box = new Bag();
                        }

                        public function __get(string $name): Labels {
                            return new Labels();
                        }

                        public function clear(): void {
                            $this->box->items = [];
                        }
                    }

                    /** @param list<string> $_labels */
                    function takesLabels(array $_labels): void {}

                    final class Child extends Base {
                        public function render(): void {
                            $this->clear();
                            takesLabels($this->box->items);
                        }
                    }',
            ],
            'magicPropertyOfAReceiverOfSeveralTypesKeepsItsDocblockTypeAfterAParentMethodWritesAPrivatePropertyOfTheSameName' => [
                'code' => '<?php
                    interface Template {}

                    final class DefaultTemplate implements Template {
                        public string $title = "";
                    }

                    /**
                     * @property-read DefaultTemplate $template
                     */
                    abstract class Control {
                        private Template $template;

                        public function __construct() {
                            $this->template = new DefaultTemplate();
                        }

                        public function __get(string $name): Template {
                            return $this->template;
                        }

                        public function flashMessage(): void {
                            $this->template = new DefaultTemplate();
                        }
                    }

                    final class Presenter extends Control {}

                    /**
                     * @property-read DefaultTemplate $template
                     */
                    final class Widget {
                        public function __get(string $name): DefaultTemplate {
                            return new DefaultTemplate();
                        }

                        public function flashMessage(): void {}
                    }

                    /** @param Presenter|Widget $component */
                    function render(object $component): void {
                        $component->flashMessage();
                        $component->template->title = "Hello";
                    }',
            ],
            'magicPropertyKeepsItsDocblockTypeAfterAMethodWritesAPrivatePropertyOfTheSameName' => [
                'code' => '<?php
                    interface Template {}

                    final class DefaultTemplate implements Template {
                        public string $title = "";
                    }

                    /**
                     * @property-read DefaultTemplate $template
                     */
                    final class Control {
                        private Template $template;

                        public function __construct() {
                            $this->template = new DefaultTemplate();
                        }

                        public function __get(string $name): Template {
                            return $this->template;
                        }

                        public function flashMessage(): void {
                            $this->template = new DefaultTemplate();
                        }
                    }

                    $control = new Control();
                    $control->flashMessage();
                    $control->template->title = "Hello";
                    $template = $control->template;',
                'assertions' => [
                    '$template===' => 'DefaultTemplate',
                ],
            ],
            'magicPropertyKeepsItsDocblockTypeAfterAMethodWritesAProtectedPropertyOfTheSameName' => [
                'code' => '<?php
                    interface Template {}

                    final class DefaultTemplate implements Template {
                        public string $title = "";
                    }

                    /**
                     * @property-read DefaultTemplate $template
                     */
                    abstract class Control {
                        protected Template $template;

                        public function __construct() {
                            $this->template = new DefaultTemplate();
                        }

                        public function __get(string $name): Template {
                            return $this->template;
                        }

                        public function flashMessage(): void {
                            $this->template = new DefaultTemplate();
                        }
                    }

                    final class Presenter extends Control {}

                    $presenter = new Presenter();
                    $presenter->flashMessage();
                    $presenter->template->title = "Hello";
                    $template = $presenter->template;',
                'assertions' => [
                    '$template===' => 'DefaultTemplate',
                ],
            ],
            'magicPropertyWithoutADocblockIsReadThroughTheGetterAfterAParentMethodWritesAPrivatePropertyOfTheSameName' => [
                'code' => '<?php
                    interface Template {}

                    final class DefaultTemplate implements Template {
                        public string $title = "";
                    }

                    /** @psalm-no-seal-properties */
                    abstract class Control {
                        private Template $template;

                        public function __construct() {
                            $this->template = new DefaultTemplate();
                        }

                        public function __get(string $name): DefaultTemplate {
                            return new DefaultTemplate();
                        }

                        public function flashMessage(): void {
                            $this->template = new DefaultTemplate();
                        }
                    }

                    final class Presenter extends Control {
                        public function render(): void {
                            $this->flashMessage();
                            $this->template->title = "Hello";
                        }
                    }

                    $presenter = new Presenter();
                    $presenter->flashMessage();
                    $template = $presenter->template;',
                'assertions' => [
                    '$template===' => 'DefaultTemplate',
                ],
            ],
            'magicPropertyOfAReceiverOfSeveralTypesIsReadThroughTheGetterAfterAnotherTypeWritesAPropertyOfTheSameName' => [
                'code' => '<?php
                    interface Template {}

                    final class DefaultTemplate implements Template {
                        public string $title = "";
                    }

                    /** @psalm-no-seal-properties */
                    abstract class Control {
                        private Template $template;

                        public function __construct() {
                            $this->template = new DefaultTemplate();
                        }

                        public function __get(string $name): DefaultTemplate {
                            return new DefaultTemplate();
                        }

                        public function flashMessage(): void {
                            $this->template = new DefaultTemplate();
                        }
                    }

                    final class Presenter extends Control {}

                    final class Page {
                        public DefaultTemplate $template;

                        public function __construct() {
                            $this->template = new DefaultTemplate();
                        }

                        public function flashMessage(): void {
                            $this->template = new DefaultTemplate();
                        }
                    }

                    /** @param Presenter|Page $component */
                    function render(object $component): void {
                        $component->flashMessage();
                        $component->template->title = "Hello";
                    }

                    /** @param Page|Presenter $component */
                    function renderPage(object $component): void {
                        $component->flashMessage();
                        $component->template->title = "Hello";
                    }',
            ],
            'narrowedMagicPropertyOfAReceiverOfSeveralTypesIsReadAgainAfterAMethodWritesAPrivatePropertyOfTheSameName' => [
                'code' => '<?php
                    interface Template {}

                    final class A implements Template {}

                    final class B implements Template {}

                    /** @psalm-no-seal-properties */
                    final class Control {
                        private Template $template;

                        public function __construct() {
                            $this->template = new A();
                        }

                        public function __get(string $name): Template {
                            return $this->template;
                        }

                        public function flashMessage(): void {
                            $this->template = new B();
                        }
                    }

                    final class Page {
                        public A $template;

                        public function __construct() {
                            $this->template = new A();
                        }

                        public function flashMessage(): void {
                            $this->template = new A();
                        }
                    }

                    /** @param Page|Control $component */
                    function render(object $component): void {
                        if (!$component->template instanceof A) {
                            return;
                        }

                        $component->flashMessage();

                        if ($component->template instanceof B) {
                            echo "b";
                        }
                    }

                    /** @param Control|Page $component */
                    function renderControl(object $component): void {
                        if ($component->template instanceof A) {
                            $component->flashMessage();

                            if ($component->template instanceof B) {
                                echo "b";
                            }
                        }
                    }',
            ],
            'magicPropertyOfAGenericReceiverKeepsItsDocblockTypeAfterAMethodWritesAPrivatePropertyOfTheSameName' => [
                'code' => '<?php
                    interface Template {}

                    final class DefaultTemplate implements Template {
                        public string $title = "";
                    }

                    /**
                     * @template T
                     * @property-read DefaultTemplate $template
                     */
                    final class Control {
                        private Template $template;

                        /** @param T $model */
                        public function __construct(public mixed $model) {
                            $this->template = new DefaultTemplate();
                        }

                        public function __get(string $name): Template {
                            return $this->template;
                        }

                        public function flashMessage(): void {
                            $this->template = new DefaultTemplate();
                        }
                    }

                    /** @param Control<int> $control */
                    function render(Control $control): void {
                        $control->flashMessage();
                        $control->template->title = "Hello";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'removeAssertionsAfterCall' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    class C {
                        /**
                         * @return mixed
                         */
                        public function __get(string $name) {
                            return rand();
                        }

                        /**
                         * @param mixed $value
                         * @return void
                         */
                        public function __set(string $name, $value) {}

                        public function main() : void {
                            if (!isset($this->a)) {
                                $this->a = ["something"];

                                /**
                                 * @psalm-suppress MixedArrayAccess
                                 * @psalm-suppress MixedArgument
                                 */
                                echo $this->a[0];
                            }
                        }
                    }',
            ],
            'magicPropertyDefinedOnTrait' => [
                'code' => '<?php
                    class UserRecord
                    {
                        use UserFields;

                        private array $props = [];

                        public function __get(string $field)
                        {
                            return $this->props[$field];
                        }

                        /**
                         * @param mixed $value
                         */
                        public function __set(string $field, $value) : void
                        {
                            $this->props[$field] = $value;
                        }
                    }

                    /**
                     * @property mixed $email
                     * @property mixed $password
                     * @property mixed $last_login_at
                     */
                    trait UserFields {}

                    $record = new UserRecord();
                    $record->email;
                    $record->password;
                    $record->last_login_at = new DateTimeImmutable("now");',
            ],
            'reconcileMagicProperties' => [
                'code' => '<?php
                    /**
                     * @property string|null $a A
                     * @property string|null $b B
                     */
                    class Foo
                    {
                        private array $props = [];

                        public function __construct() {
                            $this->props["a"] = "hello";
                            $this->props["b"] = "goodbye";
                        }

                        /**
                         * @psalm-mutation-free
                         */
                        public function __get(string $prop){
                            return $this->props[$prop] ?? null;
                        }

                        /** @param mixed $b */
                        public function __set(string $a, $b){
                            $this->props[$a] = $b;
                        }

                        public function bar(): string {
                            if (is_null($this->a) || is_null($this->b)) {

                            } else {
                                return $this->b;
                            }

                            return "hello";
                        }
                    }',
            ],
            'propertyReadIsExpanded' => [
                'code' => '<?php
                    /** @property self::TYPE_* $type */
                    class A {
                        public const TYPE_A = 1;
                        public const TYPE_B = 2;

                        public function __get(string $_prop) {}
                        /** @param mixed $_value */
                        public function __set(string $_prop, $_value) {}
                    }
                    $a = (new A)->type;
                ',
                'assertions' => [
                    '$a===' => '1|2',
                ],
            ],
            'propertyWriteIsExpanded' => [
                'code' => '<?php
                    /** @property self::TYPE_* $type */
                    class A {
                        public const TYPE_A = 1;
                        public const TYPE_B = 2;

                        public function __get(string $_prop) {}
                        /** @param mixed $_value */
                        public function __set(string $_prop, $_value) {}
                    }
                    $a = (new A);
                    $a->type = A::TYPE_B;
                ',
            ],
            'propertyWithSelfWildcardConstantComparison' => [
                'code' => '<?php
                    /** @property self::STATUS_* $status */
                    final class Thing {
                        public const STATUS_A = "a";
                        public const STATUS_B = "b";

                        public function __get(string $_prop): mixed { return null; }
                        /** @param mixed $_value */
                        public function __set(string $_prop, $_value): void {}
                    }

                    function handle(Thing $t): void {
                        if ($t->status === Thing::STATUS_B) {}
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyWithParentWildcardConstantComparison' => [
                'code' => '<?php
                    class Base {
                        public const FOO_A = "a";
                        public const FOO_B = "b";
                    }
                    /** @property parent::FOO_* $f */
                    final class C extends Base {
                        public function __get(string $_prop): mixed { return null; }
                        /** @param mixed $_value */
                        public function __set(string $_prop, $_value): void {}
                    }

                    function handle(C $c): void {
                        if ($c->f === Base::FOO_A) {}
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyWithSelfLiteralConstant' => [
                'code' => '<?php
                    /** @property self::FOO_A $f */
                    final class C {
                        public const FOO_A = "a";
                        public const FOO_B = "b";

                        public function __get(string $_prop): mixed { return null; }
                        /** @param mixed $_value */
                        public function __set(string $_prop, $_value): void {}
                    }
                    $c = new C();
                    $v = $c->f;
                ',
                'assertions' => [
                    '$v===' => '\'a\'',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyReadWithSelfWildcardConstant' => [
                'code' => '<?php
                    /** @property-read self::FOO_* $f */
                    final class C {
                        public const FOO_A = "a";
                        public const FOO_B = "b";

                        public function __get(string $_prop): mixed { return null; }
                    }

                    function handle(C $c): void {
                        if ($c->f === C::FOO_A) {}
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyWriteWithSelfWildcardConstant' => [
                'code' => '<?php
                    /** @property-write self::FOO_* $f */
                    final class C {
                        public const FOO_A = "a";
                        public const FOO_B = "b";

                        /** @param mixed $_value */
                        public function __set(string $_prop, $_value): void {}
                    }
                    $c = new C();
                    $c->f = C::FOO_A;
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyWithSelfWildcardConstantInheritedConstants' => [
                'code' => '<?php
                    class Base {
                        public const FOO_A = "a";
                        public const FOO_B = "b";
                    }
                    /** @property self::FOO_* $f */
                    final class C extends Base {
                        public function __get(string $_prop): mixed { return null; }
                        /** @param mixed $_value */
                        public function __set(string $_prop, $_value): void {}
                    }

                    function handle(C $c): void {
                        if ($c->f === C::FOO_A) {}
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'impureMethodTest' => [
                'code' => '<?php
                    /**
                     * @property array<string, string> $errors
                     *
                     * @psalm-seal-properties
                     */
                    final class OrganizationObject {

                        public function __get(string $key)
                        {
                            return [];
                        }

                        /**
                         * @param mixed $a
                         */
                        public function __set(string $key, $a): void
                        {
                        }

                        public function updateErrors(): void {
                            /** @var array<string, string> */
                            $errors = [];
                            $this->errors = $errors;
                        }
                        /** @return array<string, string> */
                        public function updateStatus(): array {
                            $_ = $this->errors;
                            $this->updateErrors();
                            $errors = $this->errors;
                            return $errors;
                        }
                    }',
            ],
            'propertyFetchWithNullCoalesce' => [
                'code' => '<?php
                    /**
                     * @property-read string|null $p
                     */
                    class A {
                        public function __get(string $name) {
                            return null;
                        }
                        public function f(): string {
                           return $this->p ?? \'\';
                        }
                    }',
            ],
            'pseudoPropertyFetchOnNullableReceiverInCoalesce' => [
                'code' => '<?php
                    /**
                     * @property string $value
                     */
                    class Foo {
                        public function __set(string $name, mixed $value): void {}
                        public function __get(string $name): mixed { return null; }
                    }

                    function coalesce(?Foo $foo): string {
                        return $foo->value ?? "default";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'pseudoPropertyReadFetchOnNullableReceiverInCoalesce' => [
                'code' => '<?php
                    /**
                     * @property-read string $value
                     */
                    class Foo {
                        public function __get(string $name): mixed { return null; }
                    }

                    function coalesce(?Foo $foo): string {
                        return $foo->value ?? "default";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyTagOfAnArrayObjectNeedsNoMagicMethod' => [
                'code' => '<?php
                    /**
                     * @property string $name
                     * @extends ArrayObject<string, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Annotation extends ArrayObject {
                        public function getName(): string {
                            return $this->name;
                        }
                    }

                    /** @psalm-capabilities read-props|write-this-props */
                    class Child extends Annotation {}

                    /**
                     * @property int $position
                     * @extends ArrayIterator<string, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Items extends ArrayIterator {}

                    $child = new Child(["name" => "a"], ArrayObject::ARRAY_AS_PROPS);
                    if (isset($child->name)) {
                        $child->name = $child->name . "b";
                    }

                    $items = new Items([], ArrayIterator::ARRAY_AS_PROPS);
                    $items->position = 1;
                    $position = $items->position;',
                'assertions' => [
                    '$position' => 'int',
                ],
            ],
            'propertyTagOfAnArrayObjectSatisfiesAnObjectShape' => [
                'code' => '<?php
                    /**
                     * @property string $name
                     * @extends ArrayObject<string, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Annotation extends ArrayObject {}

                    /** @param object{name: string, ...} $object */
                    function nameOf(object $object): string {
                        return $object->name;
                    }

                    nameOf(new Annotation(["name" => "a"], ArrayObject::ARRAY_AS_PROPS));',
            ],
            'issetOfAPropertyTagWithAllowDynamicPropertiesIsNotRedundant' => [
                'code' => '<?php
                    /** @property string $name */
                    #[AllowDynamicProperties]
                    final class Page {}

                    function name(Page $page): string {
                        return isset($page->name) ? $page->name : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'pseudoPropertyWithoutMagicGetOnNullableReceiverInCoalesce' => [
                'code' => '<?php
                    /**
                     * @property string $value
                     */
                    #[AllowDynamicProperties]
                    class Foo {}

                    function coalesce(?Foo $foo): string {
                        return $foo->value ?? "default";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'pseudoPropertyFetchKeepsDeclaredPropertyTypeOnUnionReceiver' => [
                'code' => '<?php
                    class Real {
                        public int $value = 0;
                    }

                    /**
                     * @property string $value
                     */
                    class Pseudo {
                        public function __set(string $name, mixed $value): void {}
                        public function __get(string $name): mixed { return null; }
                    }

                    /** @var Real|Pseudo $x */
                    $x = new Real();
                    $y = $x->value;',
                'assertions' => [
                    '$y' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyTypesWithSpacesAroundPipe' => [
                'code' => '<?php
                    final class B {}

                    /**
                     * @property B |null $a
                     * @property-read B | null $b
                     * @psalm-property B  |  null $c
                     * @property B
                     *     |null $d
                     */
                    class A {
                        public function __get(string $name) {
                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {}
                    }

                    $a = (new A)->a;
                    $b = (new A)->b;
                    $c = (new A)->c;
                    $d = (new A)->d;',
                'assertions' => [
                    '$a' => 'B|null',
                    '$b' => 'B|null',
                    '$c' => 'B|null',
                    '$d' => 'B|null',
                ],
            ],
            'magicPropertyReadAfterAWriteOfAValueItCannotBeReadAsIsTheReadType' => [
                'code' => '<?php
                    /**
                     * @property-write array|string $foo
                     * @property-read string $foo
                     * @property ?string $bar
                     */
                    final class M {
                        public function __get(string $n): mixed {
                            return "";
                        }

                        public function __set(string $n, mixed $v): void {}
                    }

                    $m = new M();
                    $m->foo = [];
                    $converted = $m->foo;
                    $m->foo = "x";
                    $kept = $m->foo;
                    $m->bar = "y";
                    $narrowed = $m->bar;',
                'assertions' => [
                    '$converted===' => 'string',
                    '$kept===' => "'x'",
                    '$narrowed===' => "'y'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicPropertyOfAGenericClassReadAfterAWriteOfAValueItCannotBeReadAsIsTheLocalizedReadType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @property-read T $foo
                     * @property-write T|int $foo
                     */
                    final class G {
                        /** @return mixed */
                        public function __get(string $n) {
                            return null;
                        }

                        /** @param mixed $v */
                        public function __set(string $n, $v): void {}
                    }

                    /** @param G<string> $g */
                    function f(G $g): string {
                        $g->foo = 1;
                        $a = $g->foo;

                        return $a;
                    }

                    /** @param G<string> $g */
                    function plain(G $g): string {
                        $b = $g->foo;

                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicPropertyIsForgottenAfterCallWritingBackingProperty' => [
                'code' => '<?php
                    final class C {}

                    /** @property ?C $p */
                    final class M {
                        public ?C $declared = null;

                        /** @var array<string, ?C> */
                        private array $data = [];

                        public function __get(string $name): ?C {
                            return $this->data[$name] ?? null;
                        }

                        public function __set(string $name, ?C $value): void {
                            $this->data[$name] = $value;
                        }

                        public function size(): int {
                            return count($this->data);
                        }

                        public function reset(): void {
                            $this->data = [];
                        }
                    }

                    /** @property ?C $p */
                    #[AllowDynamicProperties]
                    final class WithoutGetter {
                        public int $n = 0;

                        public function bump(): void {
                            $this->n++;
                        }
                    }

                    function t(M $m, WithoutGetter $w): void {
                        if (!$m->p instanceof C || !$m->declared instanceof C || !$w->p instanceof C) {
                            return;
                        }

                        echo $m->size();
                        $p = $m->p;
                        /** @psalm-check-type-exact $p = C */

                        $m->reset();
                        $w->bump();
                        $declared = $m->declared;
                        /** @psalm-check-type-exact $declared = C */
                        $w_p = $w->p;
                        /** @psalm-check-type-exact $w_p = C */

                        if ($m->p instanceof C) {
                            echo "still set";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'magicPropertyOfThisIsForgottenAfterCallWritingBackingProperty' => [
                'code' => '<?php
                    final class C {}

                    /** @property ?C $p */
                    final class M {
                        /** @var array<string, ?C> */
                        private array $data = [];

                        public function __get(string $name): ?C {
                            return $this->data[$name] ?? null;
                        }

                        public function reset(): void {
                            $this->data = [];
                        }

                        public function t(): void {
                            if (!$this->p instanceof C) {
                                return;
                            }

                            $this->reset();

                            if ($this->p instanceof C) {
                                echo "still set";
                            }
                        }
                    }',
            ],
            'readOnlyMagicPropertyIsForgottenAfterCallWritingBackingProperty' => [
                'code' => '<?php
                    final class C {}

                    /** @property-read ?C $p */
                    class M {
                        /** @var array<string, ?C> */
                        private array $data = [];

                        public function __get(string $name): ?C {
                            return $this->data[$name] ?? null;
                        }

                        public function reset(): void {
                            $this->data = [];
                        }
                    }

                    final class Child extends M {}

                    function t(M $m): void {
                        if (!$m->p instanceof C) {
                            return;
                        }

                        $m->reset();

                        if ($m->p instanceof C) {
                            echo "still set";
                        }
                    }

                    function inherited(Child $m): void {
                        if (!$m->p instanceof C) {
                            return;
                        }

                        $m->reset();

                        if ($m->p instanceof C) {
                            echo "still set";
                        }
                    }',
            ],
            'undeclaredMagicPropertyIsForgottenAfterCallWritingBackingProperty' => [
                'code' => '<?php
                    final class C {}

                    /** @psalm-no-seal-properties */
                    final class M {
                        public ?C $cache = null;

                        /** @var array<string, ?C> */
                        private array $data = [];

                        public function __get(string $name): ?C {
                            if (!array_key_exists($name, $this->data)) {
                                $this->data[$name] = rand(0, 1) ? new C() : null;
                            }

                            return $this->data[$name];
                        }

                        public function __set(string $name, ?C $value): void {
                            $this->data[$name] = $value;
                        }

                        public function reset(): void {
                            $this->data = [];
                        }
                    }

                    function t(M $m): void {
                        if (!$m->p instanceof C || !$m->{"cache-key"} instanceof C) {
                            return;
                        }

                        $q = $m->q;
                        $m->r = $q;
                        $p = $m->p;
                        /** @psalm-check-type-exact $p = C */

                        $m->reset();

                        if ($m->p instanceof C) {
                            echo "still set";
                        }

                        if ($m->{"cache-key"} instanceof C) {
                            echo "still set";
                        }
                    }',
            ],
            'magicPropertyIsForgottenAfterCallWritingItemOfBackingProperty' => [
                'code' => '<?php
                    final class C {}

                    /** @property ?C $p */
                    final class M {
                        /** @var array<string, ?C> */
                        private array $data = [];

                        public function __get(string $name): ?C {
                            return $this->data[$name] ?? null;
                        }

                        public function clearP(): void {
                            $this->data["p"] = null;
                        }
                    }

                    function t(M $m): void {
                        if (!$m->p instanceof C) {
                            return;
                        }

                        $m->clearP();

                        if ($m->p instanceof C) {
                            echo "still set";
                        }
                    }',
            ],
            'magicPropertyIsForgottenAfterCallOfReceiverOfSeveralTypes' => [
                'code' => '<?php
                    final class C {}

                    /** @property int|C|null $p */
                    final class Annotated {
                        /** @var array<string, int|C|null> */
                        private array $data = [];

                        /** @return int|C|null */
                        public function __get(string $name) {
                            return $this->data[$name] ?? null;
                        }

                        public function reset(): void {
                            $this->data = [];
                        }
                    }

                    /** @psalm-no-seal-properties */
                    final class Unannotated {
                        /** @var array<string, int|C|null> */
                        private array $data = [];

                        /** @return int|C|null */
                        public function __get(string $name) {
                            return $this->data[$name] ?? null;
                        }

                        public function reset(): void {
                            $this->data = [];
                        }
                    }

                    final class Declared {
                        public ?C $p = null;

                        public function reset(): void {
                            $this->p = null;
                        }
                    }

                    final class Other {
                        /** @var C|string|null */
                        public $p = null;

                        public int $q = 0;

                        public function reset(): void {
                            $this->q = 1;
                        }
                    }

                    /** @param Annotated|Declared $x */
                    function annotatedFirst($x): ?int {
                        if (!$x->p instanceof C) {
                            return null;
                        }

                        $x->reset();

                        return is_int($x->p) ? $x->p : null;
                    }

                    /** @param Declared|Annotated $x */
                    function annotatedLast($x): ?int {
                        if (!$x->p instanceof C) {
                            return null;
                        }

                        $x->reset();

                        return is_int($x->p) ? $x->p : null;
                    }

                    /** @param Unannotated|Declared $x */
                    function unannotatedFirst($x): ?int {
                        if (!$x->p instanceof C) {
                            return null;
                        }

                        $x->reset();

                        return is_int($x->p) ? $x->p : null;
                    }

                    /** @param Declared|Unannotated $x */
                    function unannotatedLast($x): ?int {
                        if (!$x->p instanceof C) {
                            return null;
                        }

                        $x->reset();

                        return is_int($x->p) ? $x->p : null;
                    }

                    /**
                     * @param Annotated|Other $x
                     * @return int|C|null
                     */
                    function keepsWhatTheOtherTypeHeld($x) {
                        if (!$x->p instanceof C) {
                            return null;
                        }

                        $x->reset();

                        return $x->p;
                    }

                    /** @param Annotated|Other $x */
                    function inSwitchCase($x, int $i): void {
                        if (!$x->p instanceof C) {
                            return;
                        }

                        switch ($i) {
                            case 1:
                                $x->reset();
                                break;

                            default:
                                break;
                        }

                        if ($x->p instanceof C) {
                            echo "still set";
                        }
                    }',
            ],
            'magicPropertyIsForgottenAfterCallInTheSameCondition' => [
                'code' => '<?php
                    final class C {}

                    /** @property ?C $p */
                    final class M {
                        /** @var array<string, ?C> */
                        private array $data = [];

                        public function __get(string $name): ?C {
                            return $this->data[$name] ?? null;
                        }

                        public function reset(): bool {
                            $this->data = [];

                            return true;
                        }
                    }

                    function t(M $m): void {
                        if ($m->p instanceof C && $m->reset() && $m->p instanceof C) {
                            echo "still set";
                        }
                    }',
            ],
            'magicPropertyIsForgottenAfterCallInSwitchCaseOrEarlierIteration' => [
                'code' => '<?php
                    final class C {}

                    /** @property ?C $p */
                    final class M {
                        /** @var array<string, ?C> */
                        private array $data = [];

                        public function __get(string $name): ?C {
                            return $this->data[$name] ?? null;
                        }

                        public function reset(): void {
                            $this->data = [];
                        }
                    }

                    function inSwitchCase(M $m, int $i): void {
                        if (!$m->p instanceof C) {
                            return;
                        }

                        switch ($i) {
                            case 1:
                                $m->reset();
                                break;

                            default:
                                break;
                        }

                        if ($m->p instanceof C) {
                            echo "still set";
                        }
                    }

                    function inEarlierIteration(M $m): void {
                        if (!$m->p instanceof C) {
                            return;
                        }

                        foreach ([1, 2] as $_) {
                            if ($m->p instanceof C) {
                                echo "still set";
                            }

                            $m->reset();
                        }
                    }',
            ],
            'magicPropertyOfGenericClassIsForgottenAfterCallWritingBackingProperty' => [
                'code' => '<?php
                    final class C {}

                    /**
                     * @template T
                     * @property T $p
                     */
                    final class M {
                        /** @var T */
                        private $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }

                        /** @return T */
                        public function __get(string $name) {
                            return $this->value;
                        }

                        /** @param T $value */
                        public function replace($value): void {
                            $this->value = $value;
                        }
                    }

                    /** @param M<?C> $m */
                    function t(M $m): void {
                        if (!$m->p instanceof C) {
                            return;
                        }

                        $m->replace(null);
                        $p = $m->p;
                        /** @psalm-check-type-exact $p = ?C */
                    }',
            ],
            'magicPropertyIsForgottenAfterABuiltinMethodWritingPropertiesOfASubclass' => [
                'code' => '<?php
                    /** @property ?SimpleXMLElement $p */
                    final class Document extends SimpleXMLElement {
                        public int $n = 0;
                    }

                    function t(Document $d): void {
                        if ($d->p === null) {
                            return;
                        }

                        $d->addChild("a");
                        $p = $d->p;
                        /** @psalm-check-type-exact $p = ?SimpleXMLElement */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'issetMagicPropertyOfSealedClassIsStillReadAfterCallWritingBackingProperty' => [
                'code' => '<?php
                    final class C {}

                    final class M {
                        /** @var array<string, ?C> */
                        private array $data = [];

                        public function __get(string $name): ?C {
                            return $this->data[$name] ?? null;
                        }

                        public function __isset(string $name): bool {
                            return isset($this->data[$name]);
                        }

                        public function reset(): void {
                            $this->data = [];
                        }
                    }

                    function t(M $m): void {
                        if (!isset($m->p)) {
                            return;
                        }

                        $m->reset();
                        $p = $m->p;
                        /** @psalm-check-type-exact $p = C|null */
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
            'magicSetterInfersAClosureAssignedToAUnionOfReceivers' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    final class S {
                        /** @param Closure(int): int $v */
                        public function __set(string $n, Closure $v): void {}
                    }
                    /** @psalm-no-seal-properties */
                    final class S2 {
                        /** @param Closure(int): int $v */
                        public function __set(string $n, Closure $v): void {}
                    }

                    function takesString(string $s): void {}

                    function b(S|S2 $u): void {
                        $u->h = function ($x) {
                            takesString($x);
                            return 1;
                        };
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => ['MissingClosureReturnType', 'MissingClosureParamType', 'MixedArgument'],
                'php_version' => '8.0',
            ],
            'magicSetterInfersAClosureParameterFromTheReceiverTemplate' => [
                'code' => '<?php
                    /**
                     * @template TV
                     * @psalm-no-seal-properties
                     */
                    final class G {
                        /** @param Closure(TV): void $v */
                        public function __set(string $n, Closure $v): void {}
                    }

                    function takesInt(int $i): void {}

                    /** @param G<string> $g */
                    function c(G $g): void {
                        $g->h = function ($x): void {
                            takesInt($x);
                        };
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => ['MissingClosureParamType', 'MixedArgument'],
            ],
            'magicSetterChecksTheCallableStringAssignedToIt' => [
                'code' => '<?php
                    final class S {
                        public function __set(string $n, callable $v): void {}
                    }

                    /** @psalm-suppress UndefinedMagicPropertyAssignment */
                    function f(S $s): void {
                        $s->handler = "trime";
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'magicSetterStillRejectsAWrongTypeAssignedOnce' => [
                'code' => '<?php
                    final class S {
                        public function __set(string $n, int $v): void {}
                    }

                    /** @psalm-suppress UndefinedMagicPropertyAssignment */
                    function f(S $s, string $text): void {
                        $s->a = $text;
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:33 - Argument 2 of S::__set expects int, but string provided',
                'error_levels' => [],
            ],
            'declaredPropertyAmongPossibleNamesWithMagicSet' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;

                        public function __get(string $name): int {
                            return strlen($name);
                        }

                        public function __set(string $name, string $value): void {
                            echo $name, $value;
                        }
                    }

                    /** @param "count"|"label" $name */
                    function write(Counter $counter, string $name): void {
                        $counter->$name = "a";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => ['UndefinedMagicPropertyAssignment'],
            ],
            'propertyAnnotationWithATemplateRejectsAnotherTypeThroughAGenericObject' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @property T $item
                     */
                    final class Box {
                        public function __get(string $name): mixed {
                            return null;
                        }
                        public function __set(string $name, mixed $value): void {}
                    }

                    /** @param Box<stdClass> $box */
                    function fill(Box $box): void {
                        $box->item = new ArrayObject();
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:38 - $box->item with declared type \'stdClass\' cannot be assigned type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'explicitSetCallWithATemplatePropertyRejectsAnotherTypeThroughAGenericObject' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @property T $item
                     */
                    final class Box {
                        public function __get(string $name): mixed {
                            return null;
                        }
                        public function __set(string $name, mixed $value): void {}
                    }

                    /** @param Box<stdClass> $box */
                    function fill(Box $box): void {
                        $box->__set("item", new ArrayObject());
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:25 - item with declared type \'stdClass\' cannot be assigned type',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyAnnotationWithATemplateOfTheParentRejectsAnotherTypeInTheChild' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @property T|null $at
                     */
                    abstract class Base {
                        public function __get(string $name): mixed {
                            return null;
                        }
                        public function __set(string $name, mixed $value): void {}
                    }

                    /** @extends Base<int> */
                    final class Child extends Base {
                        public function fill(): void {
                            $this->at = "x";
                        }
                    }',
                'error_message' => "declared type 'int|null' cannot be assigned type",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyAnnotationWithATemplateOfAUsedTraitRejectsAnotherTypeInTheClass' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @property T|null $at
                     */
                    trait Tr {
                        public function __get(string $name): mixed {
                            return null;
                        }
                        public function __set(string $name, mixed $value): void {}
                    }

                    final class C {
                        /** @use Tr<int> */
                        use Tr;

                        public function fill(): void {
                            $this->at = "x";
                        }
                    }',
                'error_message' => "declared type 'int|null' cannot be assigned type",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'explicitSetCallSharingOnlyNullWithThePropertyIsInvalid' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /** @property ?Bar $p */
                    final class A {
                        /** @param mixed $value */
                        public function __set(string $name, $value): void {}
                    }

                    function f(A $a, ?Foo $foo): void {
                        $a->__set("p", $foo);
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'explicitSetCallWithParentTypeAndInvalidTypeIsPossiblyInvalid' => [
                'code' => '<?php
                    final class Foo {}

                    /** @property Foo $p */
                    final class A {
                        /** @param mixed $value */
                        public function __set(string $name, $value): void {}
                    }

                    function f(A $a, object|int $o): void {
                        $a->__set("p", $o);
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'explicitSetCallSharingAnObjectWithThePropertyIsPossiblyInvalid' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /** @property ?Bar $p */
                    final class A {
                        /** @param mixed $value */
                        public function __set(string $name, $value): void {}
                    }

                    function f(A $a, Foo|Bar|null $foo): void {
                        $a->__set("p", $foo);
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'magicGetReturningAnotherTypeForAPropertyIsReported' => [
                'code' => '<?php
                    /**
                     * @property string $test
                     */
                    final class Test {
                        /**
                         * @return mixed
                         */
                        public function __get(string $name) {
                            if ($name === "test") {
                                return false;
                            }

                            return null;
                        }
                    }',
                'error_message' => 'MagicReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:40 - The type \'false\' returned by Test::__get for $test does not match the type \'string\' its @property declares',
            ],
            'magicGetReturningAnotherTypeForAPropertyOfAGenericParentIsReported' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @property T $value
                     */
                    abstract class Base {}

                    /** @extends Base<int> */
                    final class IntBox extends Base {
                        public function __get(string $name): mixed {
                            if ($name === "value") {
                                return "s";
                            }
                            return null;
                        }
                    }',
                'error_message' => 'The type \'\'s\'\' returned by IntBox::__get for $value does not match the type \'int\' its @property declares',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'magicGetReturningAnotherTypeForANameUsedAsAnOffsetIsReported' => [
                'code' => '<?php
                    /**
                     * @property int $id
                     */
                    final class Magic {
                        /** @var array<string, int> */
                        private array $reads = [];

                        public function __get(string $name): mixed {
                            $this->reads[$name] = 1;

                            if ($name === "id") {
                                return "text";
                            }

                            return null;
                        }
                    }',
                'error_message' => 'MagicReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:40',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'magicGetReturningAnotherTypeForAReadOnlyPropertyInASwitchIsReported' => [
                'code' => '<?php
                    /**
                     * @property-read int $count
                     */
                    final class Test {
                        /**
                         * @return mixed
                         */
                        public function __get(string $name) {
                            switch ($name) {
                                case "count":
                                    return "many";
                            }

                            return null;
                        }
                    }',
                'error_message' => 'MagicReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:44',
            ],
            'annotationWithoutGetter' => [
                'code' => '<?php
                    /**
                     * @property bool $is_protected
                     */
                    final class Page {
                        public function isProtected(): bool
                        {
                            return $this->is_protected;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch',
            ],
            'annotationWithoutGetterSaysHowToReadItThroughThis' => [
                'code' => '<?php
                    /**
                     * @property int $y
                     */
                    final class Page {
                        public function get(): int {
                            return $this->y;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36 - Instance property Page::$y is not defined, but a docblock of Page declares it: add __get() to Page, or set usePhpDocPropertiesWithoutMagicCall="true" in the config',
            ],
            'propertyOfAnArrayObjectWithoutATagIsUndefined' => [
                'code' => '<?php
                    /**
                     * @property string $name
                     * @extends ArrayObject<string, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class Annotation extends ArrayObject {}

                    $annotation = new Annotation([], ArrayObject::ARRAY_AS_PROPS);
                    $annotation->other = "a";',
                'error_message' => 'UndefinedPropertyAssignment',
            ],
            'propertyTagOfAnArrayObjectIntersectedWithAnUnknownClass' => [
                'code' => '<?php
                    /**
                     * @property string $name
                     * @extends ArrayObject<string, mixed>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class Annotation extends ArrayObject {}

                    function write(object $object): void {
                        if (class_exists(Missing::class) && $object instanceof Missing && $object instanceof Annotation) {
                            $object->name = 1;
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'annotationWithoutSetterSaysHowToWriteItThroughThis' => [
                'code' => '<?php
                    /**
                     * @property int $y
                     */
                    final class Page {
                        public function set(): void {
                            $this->y = 1;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - Instance property Page::$y is not defined, but a docblock of Page declares it: add __set() to Page, or set usePhpDocPropertiesWithoutMagicCall="true" in the config',
            ],
            'annotationWithoutGetterSaysHowToReadIt' => [
                'code' => '<?php
                    /**
                     * @property bool $is_protected
                     */
                    final class Page {}

                    function isProtected(Page $page): bool {
                        return $page->is_protected;
                    }',
                'error_message' => 'UndefinedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32 - Instance property Page::$is_protected is not defined, but a docblock of Page declares it: add __get() to Page, or set usePhpDocPropertiesWithoutMagicCall="true" in the config',
            ],
            'annotationWithoutSetterSaysHowToWriteIt' => [
                'code' => '<?php
                    /**
                     * @property-write bool $is_protected
                     */
                    final class Page {}

                    function protect(Page $page): void {
                        $page->is_protected = true;
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25 - Instance property Page::$is_protected is not defined, but a docblock of Page declares it: add __set() to Page, or set usePhpDocPropertiesWithoutMagicCall="true" in the config',
            ],
            'propertyWithSelfWildcardConstantNonMatchingString' => [
                'code' => '<?php
                    /** @property self::STATUS_* $status */
                    final class Thing {
                        public const STATUS_A = "a";
                        public const STATUS_B = "b";

                        public function __get(string $_prop): mixed { return null; }
                        /** @param mixed $_value */
                        public function __set(string $_prop, $_value): void {}
                    }

                    function handle(Thing $t): void {
                        if ($t->status === "not-a-status") {}
                    }
                ',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'propertyDocblockInvalidAssignment' => [
                'code' => '<?php
                    /**
                     * @property string $foo
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }
                    }

                    $a = new A();
                    $a->foo = 5;',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'propertyInvalidClassAssignment' => [
                'code' => '<?php
                    namespace Bar;

                    class PropertyType {}
                    class SomeOtherPropertyType {}

                    /**
                     * @property PropertyType $foo
                     */
                    class A {
                        /** @param string $name */
                        public function __get($name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /**
                         * @param string $name
                         * @param mixed $value
                         */
                        public function __set($name, $value): void {
                        }
                    }

                    $a = new A();
                    $a->foo = new SomeOtherPropertyType();',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:29:31 - $a->foo with declared type'
                    . ' \'Bar\PropertyType\' cannot',
            ],
            'propertyWriteDocblockInvalidAssignment' => [
                'code' => '<?php
                    /**
                     * @property-write string $foo
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }
                    }

                    $a = new A();
                    $a->foo = 5;',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'psalmPropertyWriteDocblockInvalidAssignment' => [
                'code' => '<?php
                    /**
                     * @psalm-property-write string $foo
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }
                    }

                    $a = new A();
                    $a->foo = 5;',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'magicPropertyOfACallResultIsAssignedAValueOfTheWrongType' => [
                'code' => '<?php
                    /**
                     * @property string $name
                     * @psalm-seal-properties
                     */
                    final class Model {
                        /** @return mixed */
                        public function __get(string $n) { return null; }
                        /** @param mixed $v */
                        public function __set(string $n, $v): void {}
                    }

                    function model(): Model { return new Model(); }

                    model()->name = 5;',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'undefinedMagicPropertyOfACallResultOfASealedClassIsAssigned' => [
                'code' => '<?php
                    /**
                     * @property string $name
                     * @psalm-seal-properties
                     */
                    final class Model {
                        /** @return mixed */
                        public function __get(string $n) { return null; }
                        /** @param mixed $v */
                        public function __set(string $n, $v): void {}
                    }

                    function model(): Model { return new Model(); }

                    model()->nope = 1;',
                'error_message' => 'UndefinedMagicPropertyAssignment',
            ],
            'magicPropertyOfAnArrayElementIsAssignedAValueOfTheWrongType' => [
                'code' => '<?php
                    /**
                     * @property string $name
                     * @psalm-seal-properties
                     */
                    final class Model {
                        /** @return mixed */
                        public function __get(string $n) { return null; }
                        /** @param mixed $v */
                        public function __set(string $n, $v): void {}
                    }

                    function model(): Model { return new Model(); }

                    /** @param list<Model> $models */
                    function f(array $models): void {
                        $models[0]->name = 5;
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'propertySealedDocblockUndefinedPropertyAssignment' => [
                'code' => '<?php
                    /**
                     * @property string $foo
                     * @psalm-seal-properties
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }
                    }

                    $a = new A();
                    $a->bar = 5;',
                'error_message' => 'UndefinedMagicPropertyAssignment',
            ],
            'propertySealedDocblockDefinedPropertyAssignment' => [
                'code' => '<?php
                    /**
                     * @property string $foo
                     * @psalm-seal-properties
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }
                    }

                    $a = new A();
                    $a->foo = 5;',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'propertyReadInvalidFetch' => [
                'code' => '<?php
                    /**
                     * @property-read string $foo
                     */
                    class A {
                        /** @return mixed */
                        public function __get(string $name) {
                            if ($name === "foo") {
                                return "hello";
                            }
                        }
                    }

                    $a = new A();
                    echo count($a->foo);',
                'error_message' => 'InvalidArgument',
            ],
            'psalmPropertyReadInvalidFetch' => [
                'code' => '<?php
                    /**
                     * @psalm-property-read string $foo
                     */
                    class A {
                        /** @return mixed */
                        public function __get(string $name) {
                            if ($name === "foo") {
                                return "hello";
                            }
                        }
                    }

                    $a = new A();
                    echo count($a->foo);',
                'error_message' => 'InvalidArgument',
            ],
            'propertySealedDocblockUndefinedPropertyFetch' => [
                'code' => '<?php
                    /**
                     * @property string $foo
                     * @psalm-seal-properties
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }
                    }

                    $a = new A();
                    echo $a->bar;',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            /**
             * The property $foo is not defined on the object, but accessed with the magic setter.
             * This is an error because `@psalm-seal-properties` is specified on the class block.
             */
            'magicSetterUndefinedProperty' => [
                'code' => '<?php
                    /**
                     * @psalm-seal-properties
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }

                        public function badSet(): void {
                            $this->__set("foo", "value");
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyAssignment',
            ],
            /**
             * The property $foo is not defined on the object, but accessed with the magic getter.
             * This is an error because `@psalm-seal-properties` is specified on the class block.
             */
            'magicGetterUndefinedProperty' => [
                'code' => '<?php
                    /**
                     * @psalm-seal-properties
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }

                        public function badGet(): void {
                            $this->__get("foo");
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch',
            ],
            /**
             * The property $foo is defined as a string with the `@property` annotation, but
             * the magic setter is used to set it to an object.
             */
            'magicSetterInvalidAssignmentType' => [
                'code' => '<?php
                    /**
                     * @property string $foo
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }

                        public function badSet(): void {
                            $this->__set("foo", new stdClass());
                        }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
            'magicSetterInvalidAssignmentTypeWithNamedArgumentsInAnotherOrder' => [
                'code' => '<?php
                    /**
                     * @property string $foo
                     * @psalm-seal-properties
                     */
                    final class A {
                        public function __set(string $name, mixed $value): void {}
                    }

                    (new A())->__set(value: 5, name: "foo");',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyDocblockAssignmentToMixed' => [
                'code' => '<?php
                    /**
                     * @property string $foo
                     */
                    class A {
                        public function __get(string $name): ?string {
                            if ($name === "foo") {
                                return "hello";
                            }

                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }
                    }

                    /** @param mixed $b */
                    function foo($b) : void {
                        $a = new A();
                        $a->__set("foo", $b);
                    }',
                'error_message' => 'MixedPropertyTypeCoercion',
            ],
            'magicSetterCalledWithAShapeThatDoesNotFitNamesItsKeys' => [
                'code' => '<?php
                    /** @property-write array{id: int, name: string} $shape */
                    final class Magic {
                        public function __set(string $name, mixed $value): void {}
                    }

                    function f(Magic $magic): void {
                        $magic->__set("shape", ["id" => "bad"]);
                    }',
                'error_message' => 'cannot be assigned type \'array{id: \'bad\'}\'' . "\n"
                    . '  key \'name\' is missing' . "\n"
                    . '  offset \'id\' expects int, \'bad\' provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'magicInterfacePropertyWrongProperty' => [
                'code' => '<?php
                    /**
                     * @property-read string $foo
                     * @psalm-seal-properties
                     */
                    interface GetterSetter {
                        /** @return mixed */
                        public function __get(string $key);
                        /** @param mixed $value */
                        public function __set(string $key, $value) : void;
                    }

                    /** @psalm-suppress NoInterfaceProperties */
                    function getBar(GetterSetter $o) : string {
                        return $o->bar;
                    }',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            'psalmMagicInterfacePropertyWrongProperty' => [
                'code' => '<?php
                    /**
                     * @psalm-property-read string $foo
                     * @psalm-seal-properties
                     */
                    interface GetterSetter {
                        /** @return mixed */
                        public function __get(string $key);
                        /** @param mixed $value */
                        public function __set(string $key, $value) : void;
                    }

                    /** @psalm-suppress NoInterfaceProperties */
                    function getBar(GetterSetter $o) : string {
                        return $o->bar;
                    }',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            'magicInterfaceWrongPropertyWrite' => [
                'code' => '<?php
                    /**
                     * @property-write string $foo
                     * @psalm-seal-properties
                     */
                    interface GetterSetter {
                        /** @return mixed */
                        public function __get(string $key);
                        /** @param mixed $value */
                        public function __set(string $key, $value) : void;
                    }

                    /** @psalm-suppress NoInterfaceProperties */
                    function getFoo(GetterSetter $o) : void {
                        $o->bar = "hello";
                    }',
                'error_message' => 'UndefinedMagicPropertyAssignment',
            ],
            'magicPropertyOfAParentInterfaceWrongTypeWrite' => [
                'code' => '<?php
                    /** @property int $id */
                    interface Fields {
                        public function __get(string $key): mixed;
                        public function __set(string $key, mixed $value): void;
                    }

                    interface ChildFields extends Fields {}

                    /** @psalm-suppress NoInterfaceProperties */
                    function write(ChildFields $fields): void {
                        $fields->id = "one";
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'psalmMagicInterfaceWrongPropertyWrite' => [
                'code' => '<?php
                    /**
                     * @psalm-property-write string $foo
                     * @psalm-seal-properties
                     */
                    interface GetterSetter {
                        /** @return mixed */
                        public function __get(string $key);
                        /** @param mixed $value */
                        public function __set(string $key, $value) : void;
                    }

                    /** @psalm-suppress NoInterfaceProperties */
                    function getFoo(GetterSetter $o) : void {
                        $o->bar = "hello";
                    }',
                'error_message' => 'UndefinedMagicPropertyAssignment',
            ],
            'propertyDocblockOnProperty' => [
                'code' => '<?php
                    class A {
                       /** @property string[] */
                      public array $arr;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'propertyTypeWithLoneBackslash' => [
                'code' => '<?php
                    /** @property \ $foo */
                    class A {}',
                'error_message' => 'InvalidDocblock',
            ],
            'sealedWithNoProperties' => [
                'code' => '<?php
                    /**
                     * @psalm-seal-properties
                     */
                    final class OrganizationObject {

                        public function __get(string $key)
                        {
                            return [];
                        }

                    }
                    echo (new OrganizationObject)->errors;',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            'sealedWithNoPropertiesNoPrefix' => [
                'code' => '<?php
                    /**
                     * @seal-properties
                     */
                    final class OrganizationObject {

                        public function __get(string $key)
                        {
                            return [];
                        }
                    }

                    echo (new OrganizationObject)->errors;',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            'sealPropertiesOfAClassWinsOverItsUnsealedParent' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    class Proxy {
                        public function __get(string $_name): string
                        {
                            return "";
                        }
                    }

                    /** @psalm-seal-properties */
                    final class Strict extends Proxy {}

                    echo (new Strict())->typo;',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            'invalidPropertyFetchWithNullCoalesce' => [
                'code' => '<?php
                    /**
                     * @property-read string|null $p
                     *
                     * @psalm-no-seal-properties // For the test
                     */
                    class A {
                        public function __get(string $name) {
                            return null;
                        }
                        public function f(): string {
                           return $this->q ?? \'\';
                        }
                    }',
                'error_message' => 'MixedReturnStatement',
            ],
            'propertyWriteTypeWithSpaceBeforePipe' => [
                'code' => '<?php
                    /**
                     * @property-write string |null $foo
                     */
                    class A {
                        public function __get(string $name): ?string {
                            return null;
                        }

                        /** @param mixed $value */
                        public function __set(string $name, $value): void {
                        }
                    }

                    $a = new A();
                    $a->foo = 5;',
                'error_message' => 'InvalidPropertyAssignmentValue',
            ],
        ];
    }

    public function testSealAllMethodsWithoutFoo(): void
    {
        Config::getInstance()->seal_all_properties = true;

        $this->addFile(
            'somefile.php',
            '<?php
              class A {
                public function __get(string $name) {}
              }

              class B extends A {}

              $b = new B();
              $result = $b->foo;
              ',
        );

        $error_message = 'UndefinedMagicPropertyFetch';
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage($error_message);
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNoSealAllProperties(): void
    {
        Config::getInstance()->seal_all_properties = true;
        Config::getInstance()->seal_all_methods = true;

        $this->addFile(
            'somefile.php',
            '<?php
              /** @psalm-no-seal-properties */
              class A {
                /** @psalm-mutation-free */
                public function __get(string $name) {}
              }

              class B extends A {}

              $b = new B();
              /** @var string $result */
              $result = $b->foo;
              ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAReadOnlyAnnotationIsNoHintForAWrite(): void
    {
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            /**
             * @property-read bool $is_protected
             */
            final class Page {}

            function protect(Page $page): void {
                $page->is_protected = true;
            }');

        $this->analyzeFile($file_path, new Context(), false);

        $this->assertSame(
            ['Instance property Page::$is_protected is not defined'],
            array_map(
                static fn(IssueData $issue): string => $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }
}
