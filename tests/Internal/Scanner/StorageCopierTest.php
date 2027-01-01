<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Scanner;

use LogicException;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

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

        $file_storage->setFlag(FileStorage::HAS_VISITOR_ISSUES, true);
        $class_storages['foo']->setFlag(ClassLikeStorage::POPULATED, true);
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

    public function testAResolvedConstantChangesNoOtherCopy(): void
    {
        $class_storage = new ClassLikeStorage('Foo');
        $constant_storage = new ClassConstantStorage(null, null, ClassLikeAnalyzer::VISIBILITY_PUBLIC, null);
        $class_storage->constants['BAR'] = $constant_storage;

        $copier = new StorageCopier([new FileStorage('foo.phpstub'), ['foo' => $class_storage]]);
        $copied_constant_storage = $copier->copy()[1]['foo']->constants['BAR'];
        self::assertEquals($constant_storage, $copied_constant_storage);

        /** @psalm-suppress InaccessibleProperty as ClassLikes::getConstantType() does */
        $copied_constant_storage->type = Type::getInt();

        self::assertNull($copier->copy()[1]['foo']->constants['BAR']->type);
    }

    public function testTheCachesOfSharedTypesAreReset(): void
    {
        $method_storage = new MethodStorage();
        $method_storage->return_type = Type::getArray();
        $class_storage = new ClassLikeStorage('Foo');
        $class_storage->methods['bar'] = $method_storage;
        $storages = [new FileStorage('foo.phpstub'), ['foo' => $class_storage]];
        // an id the scan already asked for is kept
        $method_storage->signature_return_type = new Union([new TInt(), new TString()]);
        self::assertSame('int|string', $method_storage->signature_return_type->getId());
        $serialized_storages = serialize($storages);

        $copier = new StorageCopier($storages);
        $type = $copier->copy()[1]['foo']->methods['bar']->return_type;
        self::assertNotNull($type);
        self::assertSame('array<array-key, mixed>', $type->getId());
        self::assertSame('array<array-key, mixed>', $type->getId(false));
        /** @psalm-suppress InaccessibleProperty as TypeChecker::markChecked() does */
        $type->checked = true;
        foreach ($type->getAtomicTypes() as $atomic_type) {
            /** @psalm-suppress InaccessibleProperty */
            $atomic_type->checked = true;
        }
        self::assertNotSame($serialized_storages, serialize($storages));

        self::assertSame($serialized_storages, serialize($copier->copy()));
    }

    public function testAnUnknownObjectThatCannotBeClonedIsNotShared(): void
    {
        $class_storage = new ClassLikeStorage('Foo');
        /** @psalm-suppress PossiblyInvalidPropertyAssignmentValue */
        $class_storage->custom_metadata['clause'] = new Clause([], 1, 1);
        $copier = new StorageCopier([new FileStorage('foo.phpstub'), ['foo' => $class_storage]]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(Clause::class . " can't be cloned");
        $copier->copy();
    }
}
