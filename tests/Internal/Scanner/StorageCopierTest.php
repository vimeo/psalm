<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Scanner;

use PHPUnit\Framework\TestCase;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;

use function serialize;

final class StorageCopierTest extends TestCase
{
    public function testAChangedCopyChangesNoOtherOne(): void
    {
        $method_storage = new MethodStorage();
        $method_storage->return_type = Type::getInt();
        $class_storage = new ClassLikeStorage('Foo');
        $class_storage->methods['bar'] = $method_storage;
        $storages = [new FileStorage('foo.phpstub'), ['foo' => $class_storage]];
        $serialized_storages = serialize($storages);

        $copier = new StorageCopier($storages);
        [$file_storage, $class_storages] = $copier->copy();
        self::assertSame($serialized_storages, serialize([$file_storage, $class_storages]));

        $file_storage->has_visitor_issues = true;
        $class_storages['foo']->populated = true;
        $class_storages['foo']->methods['bar']->return_type = Type::getString();
        $class_storages['foo']->methods['baz'] = new MethodStorage();

        self::assertSame($serialized_storages, serialize($copier->copy()));
    }

    public function testCopiesShareTypes(): void
    {
        $class_storage = new ClassLikeStorage('Foo');
        $method_storage = new MethodStorage();
        $method_storage->return_type = Type::getInt();
        $class_storage->methods['bar'] = $method_storage;

        $copier = new StorageCopier([new FileStorage('foo.phpstub'), ['foo' => $class_storage]]);
        $copied_method_storage = $copier->copy()[1]['foo']->methods['bar'];

        self::assertNotSame($method_storage, $copied_method_storage);
        self::assertSame($method_storage->return_type, $copied_method_storage->return_type);
    }

    public function testAnObjectHeldTwiceIsCopiedOnce(): void
    {
        $class_storage = new ClassLikeStorage('Foo');
        $class_storage->methods['bar'] = new MethodStorage();
        $class_storage->methods['baz'] = $class_storage->methods['bar'];

        $copier = new StorageCopier([new FileStorage('foo.phpstub'), ['foo' => $class_storage]]);
        $methods = $copier->copy()[1]['foo']->methods;

        self::assertSame($methods['bar'], $methods['baz']);
    }
}
