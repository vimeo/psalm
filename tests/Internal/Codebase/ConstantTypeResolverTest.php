<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use Psalm\Internal\Codebase\ConstantTypeResolver;
use Psalm\Internal\Scanner\UnresolvedConstant\ClassConstant;
use Psalm\Internal\Scanner\UnresolvedConstant\ScalarValue;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedTernary;
use Psalm\Tests\TestCase;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;

final class ConstantTypeResolverTest extends TestCase
{
    /**
     * psalm/plugin-symfony reads the arguments of `#[AutowireCallable]` this way
     */
    public function testResolveToOneAtomicType(): void
    {
        $classlikes = $this->project_analyzer->getCodebase()->classlikes;

        $class = ConstantTypeResolver::resolve($classlikes, new ClassConstant('Foo', 'class'));
        self::assertInstanceOf(TLiteralClassString::class, $class);
        self::assertSame('Foo', $class->value);

        $string = ConstantTypeResolver::resolve($classlikes, new ScalarValue('format'));
        self::assertInstanceOf(TLiteralString::class, $string);
        self::assertSame('format', $string->value);

        $string_or_int = new UnresolvedTernary(
            new ClassConstant('Unknown', 'A'),
            new ScalarValue('format'),
            new ScalarValue(1),
        );
        self::assertInstanceOf(TMixed::class, ConstantTypeResolver::resolve($classlikes, $string_or_int));
    }
}
