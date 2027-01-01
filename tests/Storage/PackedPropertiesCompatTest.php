<?php

declare(strict_types=1);

namespace Psalm\Tests\Storage;

use Error;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\MethodStorage;
use Psalm\Type;

use function array_keys;

final class PackedPropertiesCompatTest extends TestCase
{
    public function testFormerNamesOfFlags(): void
    {
        $storage = new ClassLikeStorage('A');
        self::assertFalse($storage->final);

        $storage->final = true;

        self::assertTrue($storage->final);
        self::assertSame(ClassLikeStorage::FINAL, $storage->flags);
    }

    public function testFormerNamesOfGroupedProperties(): void
    {
        $storage = new ClassLikeStorage('A');
        $storage->enum_type = 'int';
        $storage->pseudo_methods['foo'] = new MethodStorage();
        $storage->suppressed_issues[] = 'UnusedClass';

        self::assertSame('int', $storage->details?->enum_type);
        self::assertSame(['foo'], array_keys($storage->magic?->pseudo_methods ?? []));
        self::assertSame(['UnusedClass'], $storage->details?->suppressed_issues);
        self::assertSame(['UnusedClass'], $storage->suppressed_issues);
    }

    public function testFormerNamesOfMethodsAndParameters(): void
    {
        $method = new MethodStorage();
        $method->throws['Exception'] = true;
        $param = new FunctionLikeParameter('a', true);

        self::assertSame(['Exception' => true], $method->thrown?->throws);
        self::assertTrue($param->by_ref);
        self::assertSame([], $param->attributes);
    }

    public function testIsset(): void
    {
        $storage = new ClassLikeStorage('A');

        self::assertFalse(isset($storage->enum_type));
        self::assertTrue(isset($storage->final));
        self::assertFalse(isset($storage->pseudo_methods['foo']));
        self::assertNull($storage->details);
    }

    public function testWriteToACloneLeavesTheOriginal(): void
    {
        $storage = new ClassLikeStorage('A');
        $storage->suppressed_issues[] = 'UnusedClass';
        $clone = clone $storage;
        $clone->suppressed_issues[] = 'UnusedMethod';

        self::assertSame(['UnusedClass'], $storage->suppressed_issues);
    }

    public function testConstantsStayReadonly(): void
    {
        $type = Type::getInt();
        $storage = new ClassConstantStorage($type, $type, ClassLikeAnalyzer::VISIBILITY_PUBLIC, null, final: true);

        self::assertTrue($storage->final);
        self::assertSame([], $storage->attributes);

        $this->expectException(Error::class);
        $storage->suppressed_issues = ['UnusedConstant'];
    }
}
