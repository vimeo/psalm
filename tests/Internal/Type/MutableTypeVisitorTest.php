<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Type;

use LogicException;
use Override;
use Psalm\Tests\TestCase;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

final class MutableTypeVisitorTest extends TestCase
{
    public function testDropsAnIntersectedTypeReplacedByObject(): void
    {
        $original = self::getIntersection();
        $type = $original;

        self::getTemplateReplacer(new TObject())->traverse($type);

        $this->assertSame('Foo&Bar', $type->getId());
        $this->assertSame('Foo&(T:fn-f as object)&Bar', $original->getId());
    }

    public function testReplacesAnIntersectedTypeByAnother(): void
    {
        $type = self::getIntersection();

        self::getTemplateReplacer(new TNamedObject('Baz'))->traverse($type);

        $this->assertSame('Foo&Baz&Bar', $type->getId());
    }

    public function testReplacesInTheIntersectionAndTheTypeParams(): void
    {
        $template = self::getTemplate();
        $original = new TGenericObject(
            'Foo',
            [new Union([$template])],
            false,
            false,
            [$template->getKey() => $template],
        );
        $original_id = $original->getId();
        $type = new Union([$original]);

        self::getTemplateReplacer(new TObject())->traverse($type);

        $this->assertSame('Foo<object>', $type->getId());
        $this->assertSame($original_id, $original->getId());
    }

    public function testRefusesATypeNoIntersectionCanHold(): void
    {
        $type = self::getIntersection();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('An intersection cannot hold int');

        self::getTemplateReplacer(new TInt())->traverse($type);
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getIntersection(): Union
    {
        $template = self::getTemplate();

        return new Union([
            new TNamedObject('Foo', false, false, [
                $template->getKey() => $template,
                'Bar' => new TNamedObject('Bar'),
            ]),
        ]);
    }

    /**
     * @psalm-pure
     */
    private static function getTemplate(): TTemplateParam
    {
        return new TTemplateParam('T', Type::getObject(), 'fn-f');
    }

    /**
     * @psalm-pure
     */
    private static function getTemplateReplacer(Atomic $replacement): MutableTypeVisitor
    {
        return new class ($replacement) extends MutableTypeVisitor {
            /**
             * @psalm-mutation-free
             */
            public function __construct(private readonly Atomic $replacement)
            {
            }

            /**
             * @psalm-capabilities read-props|write-this-props|write-refs
             */
            #[Override]
            protected function enterNode(TypeNode &$type): ?int
            {
                if ($type instanceof TTemplateParam) {
                    $type = $this->replacement;
                }

                return null;
            }
        };
    }
}
