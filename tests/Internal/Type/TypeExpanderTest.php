<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Type;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableBounds;
use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
use Psalm\Tests\TestCase;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;

use function getcwd;
use function ob_end_clean;
use function ob_start;

use const DIRECTORY_SEPARATOR;

final class TypeExpanderTest extends TestCase
{
    private Codebase $codebase;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->codebase = $this->project_analyzer->getCodebase();
    }

    #[DataProvider('providerTypesWithNothingToExpand')]
    public function testKeepsTypeWithNothingToExpand(string $type_string): void
    {
        $type = Type::parseString($type_string);

        $this->assertSame($type, TypeExpander::expandUnion($this->codebase, $type, 'Exception', null, null));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerTypesWithNothingToExpand(): iterable
    {
        yield 'scalar' => ['int'];
        yield 'union' => ['int|null|string'];
        yield 'object' => ['Exception|null'];
        yield 'generic' => ['array<int, string>'];
        yield 'nested shape' => ['list<array{a: int, b?: Exception}>'];
        yield 'callable' => ['callable(int, string=): Exception'];
    }

    public function testRebuildsTypeWithSomethingToExpand(): void
    {
        $type = Type::parseString('array<int, self>|null');

        $expanded = TypeExpander::expandUnion($this->codebase, $type, 'Exception', null, null);

        $this->assertNotSame($type, $expanded);
        $this->assertSame('array<int, Exception>|null', $expanded->getId());
    }

    public function testCombinesUnionWithNothingToExpand(): void
    {
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, '<?php class A {} class B extends A {}');
        $this->analyzeFile($file_path, new Context());

        foreach (['A|B', 'B|A'] as $type_string) {
            $expanded = TypeExpander::expandUnion($this->codebase, Type::parseString($type_string), null, null, null);

            $this->assertSame('A', $expanded->getId());
        }
    }

    public function testCombinesUnionOfValueTypesAndClassesWithNothingToExpand(): void
    {
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, '<?php class A {} class B extends A {}');
        $this->analyzeFile($file_path, new Context());

        foreach (['B|null|A' => 'A|null', 'A|string|B' => 'A|string'] as $type_string => $expected) {
            $expanded = TypeExpander::expandUnion($this->codebase, Type::parseString($type_string), null, null, null);

            $this->assertSame($expected, $expanded->getId());
        }
    }

    public function testRebuildsTypeHoldingATypeVariableWithNewBounds(): void
    {
        $bounds = new TypeVariableBounds([new TemplateBound(Type::getInt())]);
        $type = new Union([
            new TArray([Type::getInt(), new Union([new TTypeVariable('$T', $bounds)])]),
        ]);
        $this->assertSame('array<int, $T:int>', $type->getId());

        $bounds->lower_bounds[] = new TemplateBound(Type::getString());

        $expanded = TypeExpander::expandUnion($this->codebase, $type, null, null, null);

        $this->assertSame('array<int, $T:int|string>', $expanded->getId());
    }

    public function testKeepsANeverBoundTypeVariableNextToAnUnchangedPart(): void
    {
        $variable = new TTypeVariable('$T', new TypeVariableBounds([new TemplateBound(Type::getNever())]));
        $type = new Union([$variable, new TNull()]);

        $expanded = TypeExpander::expandUnion($this->codebase, $type, null, null, null);

        $this->assertTrue($expanded->hasType($variable->getKey()));
        $this->assertTrue($expanded->isNullable());
    }

    public function testKeepsANeverBoundTypeVariableNextToAnExpandedPart(): void
    {
        $variable = new TTypeVariable('$T', new TypeVariableBounds([new TemplateBound(Type::getNever())]));
        $type = new Union([$variable, new TNamedObject('self')]);

        $expanded = TypeExpander::expandUnion($this->codebase, $type, 'Exception', null, null);

        $this->assertTrue($expanded->hasType($variable->getKey()));
        $this->assertTrue($expanded->hasType('Exception'));
    }

    public function testResetsFlagsOfKeptTypeLikeARebuiltType(): void
    {
        $type = Type::parseString('int')->setProperties([
            'from_docblock' => true,
            'possibly_undefined' => true,
            'from_calculation' => true,
            'failed_reconciliation' => true,
            'ignore_isset' => true,
            'different' => true,
        ]);

        $expanded = TypeExpander::expandUnion($this->codebase, $type, null, null, null);

        $this->assertTrue($expanded->from_docblock);
        $this->assertTrue($expanded->possibly_undefined);
        $this->assertFalse($expanded->from_calculation);
        $this->assertFalse($expanded->failed_reconciliation);
        $this->assertFalse($expanded->ignore_isset);
        $this->assertFalse($expanded->different);
    }

    #[DataProvider('providerTypesKeptWhereverTheyAreRead')]
    public function testExpandsATypeKeptWhereverItIsReadOnce(string $type_string): void
    {
        $this->scan('<?php');
        $type = Type::parseString($type_string);
        $this->assertFalse(TypeExpander::isKnownToBeKept($type));

        $this->assertSame($type, $this->expand($type));
        $this->assertTrue(TypeExpander::isKnownToBeKept($type));
        $this->assertSame($type, $this->expand($type, 'Exception'));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerTypesKeptWhereverTheyAreRead(): iterable
    {
        yield 'scalars' => ['int|null|string'];
        yield 'object' => ['Exception|null'];
        yield 'generic object' => ['ArrayObject<int, Exception>'];
        yield 'array' => ['array<int, string>'];
        yield 'non-empty array' => ['non-empty-array<string, Exception>'];
        yield 'nested shape' => ['list<array{a: int, b?: Exception}>'];
        yield 'unsealed shape' => ['array{a: int, ...<string, Exception>}'];
    }

    public function testExpandsAnEnumCaseOnce(): void
    {
        $this->scan('<?php');
        $type = new Union([new TEnumCase('Suit', 'Hearts')]);

        $this->assertSame($type, $this->expand($type));
        $this->assertTrue(TypeExpander::isKnownToBeKept($type));
    }

    #[DataProvider('providerTypesThatDependOnWhereTheyAreRead')]
    public function testExpandsATypeThatDependsOnWhereItIsReadAgain(string $type_string, string $expected): void
    {
        $this->scan('<?php
            interface Marker {}
            class A {}
            class B extends A implements Marker {}');
        $type = Type::parseString($type_string);

        $this->expand($type);

        $this->assertFalse(TypeExpander::isKnownToBeKept($type));
        $this->assertSame(
            $expected,
            TypeExpander::expandUnion($this->codebase, $type, 'B', 'B', 'A', final: true)->getId(),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerTypesThatDependOnWhereTheyAreRead(): iterable
    {
        yield 'self' => ['self', 'B'];
        yield 'SELF' => ['SELF', 'B'];
        yield 'static' => ['static', 'B'];
        yield 'parent' => ['parent', 'A'];
        yield 'nested self' => ['list<array<int, self>>', 'list<array<int, B>>'];
        yield 'self in a generic object' => ['ArrayObject<int, self>', 'ArrayObject<int, B>'];
        yield 'self in an unsealed shape' => ['array{a: int, ...<string, self>}', 'array{a: int, ...<string, B>}'];
        yield 'self::class key' => ['array{self::class: int}', 'array{B::class: int}'];
        yield 'parent::class key' => ['array{parent::class: int}', 'array{A::class: int}'];
        yield 'class-string of self' => ['class-string<self>', 'class-string<B>'];
        yield 'self in a callable' => ['callable(self): int', 'callable[impure](B):int'];
        yield 'self in an intersection' => ['Marker&self', 'Marker&B'];
    }

    public function testATypeHoldingATemplateIsNotKept(): void
    {
        $this->scan('<?php');
        $template = new TTemplateParam('T', Type::getMixed(), 'fn-foo');
        $type = new Union([new TArray([Type::getInt(), new Union([$template])])]);

        $this->expand($type);

        $this->assertFalse(TypeExpander::isKnownToBeKept($type));

        $result = new TemplateResult(['T' => ['fn-foo' => Type::getMixed()]], ['T' => ['fn-foo' => Type::getString()]]);

        $this->assertSame(
            'array<int, string>',
            TemplateInferredTypeReplacer::replace($type, $result, $this->codebase)->getId(),
        );
    }

    public function testReplacingTemplatesStillMakesAMixedKeyAnArrayKey(): void
    {
        $this->scan('<?php');
        $type = new Union([new TArray([Type::getMixed(), new Union([new TNamedObject('Exception')])])]);
        $this->assertSame($type, $this->expand($type));

        $replaced = TemplateInferredTypeReplacer::replace($type, new TemplateResult([], []), $this->codebase);

        $this->assertSame('array<array-key, Exception>', $replaced->getId());
    }

    public function testExpandsTheLeftOutArgumentsOfAKeptType(): void
    {
        $this->scan('<?php
            /** @template T of int */
            class Box {}');
        $type = Type::parseString('list<Box>');
        $this->assertSame($type, $this->expand($type));
        $this->assertTrue(TypeExpander::isKnownToBeKept($type));

        $expanded = TypeExpander::expandUnion($this->codebase, $type, null, null, null, expand_generic: true);

        $this->assertSame('list<Box<int>>', $expanded->getId());
    }

    public function testExpandsAgainOnceOtherClassesArePopulated(): void
    {
        $this->scan('<?php class A {} class C {}');
        $generic = Type::parseString('Box<int>');
        $union = Type::parseString('A|B');
        $alias = Type::parseString('D');

        $this->assertSame($generic, $this->expand($generic));
        $this->assertSame($alias, $this->expand($alias));
        $this->assertTrue($this->expand($union)->hasType('B'));

        $this->scan('<?php
            /**
             * @template T
             * @template U = string
             */
            class Box {}
            class B extends A {}
            class_alias(C::class, "D");', 'other.php');

        $this->assertSame('Box<int, string>', $this->expand($generic)->getId());
        $this->assertSame('A', $this->expand($union)->getId());
        $this->assertSame('C', $this->expand($alias)->getId());
    }

    public function testExpandsAgainOnceAPluginChangedTheClasses(): void
    {
        $this->scan('<?php
            /** @template T */
            class Box {}');

        $hook = new class implements AfterCodebasePopulatedInterface {
            public static ?Union $type = null;

            #[Override]
            public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
            {
                $codebase = $event->getCodebase();
                self::$type = TypeExpander::expandUnion($codebase, Type::parseString('Box<int>'), null, null, null);

                $storage = $codebase->classlike_storage_provider->get('Box');
                $storage->template_types['U'] = ['Box' => Type::getMixed()];
                $storage->template_defaults['U'] = Type::getString();
            }
        };
        $this->codebase->config->eventDispatcher->after_codebase_populated[] = $hook::class;
        ob_start();
        $this->project_analyzer->checkPaths([self::getPath('somefile.php')]);
        ob_end_clean();

        $this->assertSame('Box<int>', $hook::$type?->getId());
        $this->assertSame('Box<int, string>', $this->expand($hook::$type)->getId());
    }

    public function testExpandsANameLeftAsAClassWithoutTheConstantsAgain(): void
    {
        $this->scan('<?php const LIMIT = 5;');
        $type = Type::parseString('LIMIT');
        $this->assertSame(
            $type,
            TypeExpander::expandUnion($this->codebase, $type, null, null, null, evaluate_class_constants: false),
        );

        $this->assertSame('5', $this->expand($type)->getId());
    }

    public function testCopiesOfAKeptTypeAreKeptUnlessTheirTypesChange(): void
    {
        $this->scan('<?php');
        $type = Type::parseString('list<Exception>');
        $this->expand($type);
        $self = new TNamedObject('self');

        $this->assertTrue(TypeExpander::isKnownToBeKept($type->setPossiblyUndefined(true)));
        $this->assertTrue(TypeExpander::isKnownToBeKept($type->setByRef(true)));

        $changed = [
            'setTypes' => $type->setTypes([$self]),
            'builder' => $type->getBuilder()->addType($self)->freeze(),
            'substitute' => $type->getBuilder()->substitute($type, new Union([$self]))->freeze(),
            'setFromDocblock' => $type->setFromDocblock(!$type->from_docblock),
        ];

        foreach ($changed as $how => $changed_type) {
            $this->assertFalse(TypeExpander::isKnownToBeKept($changed_type), $how);
        }

        $this->assertSame('Exception', $this->expand($changed['setTypes'], 'Exception')->getId());
    }

    public function testResetsTheFlagsOfATypeKnownToBeKept(): void
    {
        $this->scan('<?php');
        $type = Type::parseString('list<Exception>');
        $this->expand($type);

        foreach ([
            'from_calculation' => true,
            'initialized_class' => 'Exception',
            'failed_reconciliation' => true,
            'ignore_isset' => true,
            'from_template_default' => true,
            'reference_free' => true,
            'closure_state' => true,
            'allow_mutations' => false,
            'has_mutations' => false,
            'propagate_parent_nodes' => true,
            'different' => true,
        ] as $flag => $value) {
            $flagged = $type->setProperties([$flag => $value]);
            $this->assertTrue(TypeExpander::isKnownToBeKept($flagged));

            $this->assertSame($type->{$flag}, $this->expand($flagged)->{$flag}, $flag);
        }
    }

    public function testForgetsTheBitsATypeKnownToBeKeptDoesNotFit(): void
    {
        $this->scan('<?php');
        $type = Type::parseString('int');
        $this->expand($type);

        $this->assertNull($this->expand($type->setProperties(['int_mask_bits' => 3]))->int_mask_bits);
    }

    private function expand(Union $type, ?string $self_class = null): Union
    {
        return TypeExpander::expandUnion($this->codebase, $type, $self_class, null, null);
    }

    private function scan(string $contents, string $file_name = 'somefile.php'): void
    {
        $this->addFile(self::getPath($file_name), $contents);
        $this->codebase->scanFiles();
    }

    /**
     * @psalm-capabilities read-globals
     */
    private static function getPath(string $file_name): string
    {
        return (string) getcwd() . DIRECTORY_SEPARATOR . $file_name;
    }

    public function testUnrepresentableDocblockIntersectionBecomesADocblockMixedNotSetByALoop(): void
    {
        $intersection = new TIntersection([Type::parseString('literal-string'), Type::parseString('lowercase-string')], true);

        $expanded = TypeExpander::expandUnion($this->codebase, new Union([$intersection]), null, null, null);

        $mixed = $expanded->getSingleAtomic();
        $this->assertInstanceOf(TMixed::class, $mixed);
        $this->assertFalse($mixed->from_loop_isset);
        $this->assertTrue($mixed->from_docblock);
    }
}
