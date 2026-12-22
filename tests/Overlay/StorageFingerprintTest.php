<?php

declare(strict_types=1);

namespace Psalm\Tests\Overlay;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Internal\Overlay\CalledFunctions;
use Psalm\Internal\Overlay\Pass;
use Psalm\Internal\Overlay\StorageFingerprint;
use Psalm\Internal\Overlay\Strategy;
use Psalm\Internal\Scanner\UnresolvedConstant\ScalarValue;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Internal\Type\TypeAlias\LinkableTypeAlias;
use Psalm\Storage\AttributeArg;
use Psalm\Storage\AttributeStorage;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\EnumCaseStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\Possibilities;
use Psalm\Storage\PropertyHookStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Tests\TestCase;
use Psalm\Type;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\Union;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use UnitEnum;

use function array_map;
use function array_values;
use function basename;
use function class_exists;
use function dirname;
use function glob;
use function in_array;
use function is_a;
use function str_contains;
use function str_replace;
use function substr;

/**
 * What an overlay changes for other files, from the scan storages before and after it
 */
final class StorageFingerprintTest extends TestCase
{
    private const ORIGINAL = <<<'PHP'
        <?php
        namespace App;

        class B
        {
            public const Y = 1;
        }

        class A
        {
            public const X = 1;

            public function foo(int $i = B::Y): int
            {
                $f = fn(int $j): int => $j;

                return $f($i);
            }
        }
        PHP;

    /**
     * @param list<string> $members
     */
    #[DataProvider('provideOverlays')]
    public function testClassification(
        string $overlay,
        string $strategy,
        array $members = [],
        string $original = self::ORIGINAL,
    ): void {
        $file_path = self::$src_dir_path . 'A.php';
        $this->addFile($file_path, $original);

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToDeepScan($file_path);
        $codebase->scanFilesWithoutPopulating();

        $signatures = Pass::applyOverlays($this->project_analyzer, [$file_path => $overlay]);

        $this->assertSame([$strategy, $members], Pass::classify($signatures, []));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: list<string>, 3?: string}>
     * @psalm-pure
     */
    public static function provideOverlays(): iterable
    {
        yield 'positions only' => [
            "<?php\n// a comment that moves everything\n\n" . substr(self::ORIGINAL, 6),
            Strategy::BODY,
        ];

        $suppressing = str_replace(
            '    public function foo',
            "    /** @psalm-suppress InvalidReturnType */\n    public function foo",
            self::ORIGINAL,
        );
        yield 'positions only, with a suppressed issue' => [
            "<?php\n// a comment that moves everything\n\n" . substr($suppressing, 6),
            Strategy::BODY,
            [],
            $suppressing,
        ];

        yield 'a method body' => [
            str_replace('return $f($i);', 'return $f($i + 1);', self::ORIGINAL),
            Strategy::BODY,
        ];

        yield 'a closure moved inside a body' => [
            str_replace('$f = fn', "\n\n        \$f = fn", self::ORIGINAL),
            Strategy::BODY,
        ];

        yield 'the visibility of a method' => [
            str_replace('public function foo', 'protected function foo', self::ORIGINAL),
            Strategy::VISIBILITY,
            ['func app\a::foo', 'return app\a::foo'],
        ];

        yield 'a return type' => [
            str_replace('): int' . "\n", '): ?int' . "\n", self::ORIGINAL),
            Strategy::SIGNATURE,
        ];

        yield 'an int-mask in place of the ints it stands for' => [
            str_replace(
                '    public function foo',
                "    /** @param int-mask<1, 2> \$i */\n    public function foo",
                self::ORIGINAL,
            ),
            Strategy::SIGNATURE,
            [],
            str_replace('    public function foo', "    /** @param 0|1|2|3 \$i */\n    public function foo", self::ORIGINAL),
        ];

        yield 'an interface' => [
            str_replace("class B\n", "class B implements \\Countable\n", self::ORIGINAL),
            Strategy::DECLARATIONS,
        ];

        yield 'a parameter default naming a constant of another class' => [
            str_replace('int $i = B::Y', 'int $i = 2', self::ORIGINAL),
            Strategy::SIGNATURE,
        ];

        yield 'an added method' => [
            str_replace('public const X = 1;', "public const X = 1;\n    public function bar(): void {}", self::ORIGINAL),
            Strategy::DECLARATIONS,
        ];

        yield 'a removed class' => [
            str_replace("class B\n{\n    public const Y = 1;\n}\n", '', self::ORIGINAL),
            Strategy::FRESH,
        ];

        yield 'the value of a class constant' => [
            str_replace('public const X = 1;', 'public const X = 2;', self::ORIGINAL),
            Strategy::FRESH,
        ];
    }

    /**
     * A property whose value the comparison drops, like a closure or a CodeLocation, has to say why
     */
    public function testEveryPropertyIsComparedOrOnTheListOfIgnoredOnes(): void
    {
        $classes = [
            FileStorage::class, ClassLikeStorage::class, FunctionStorage::class, MethodStorage::class,
            PropertyStorage::class, PropertyHookStorage::class, FunctionLikeParameter::class,
            ClassConstantStorage::class, EnumCaseStorage::class, AttributeStorage::class, AttributeArg::class,
            Possibilities::class, Aliases::class, LinkableTypeAlias::class, Union::class, RecursiveUnion::class,
        ];
        foreach ((array) glob(dirname(__DIR__, 2) . '/src/Psalm/Type/Atomic/*.php') as $file) {
            $class = 'Psalm\\Type\\Atomic\\' . basename((string) $file, '.php');
            if (class_exists($class) && !(new ReflectionClass($class))->isAbstract()) {
                $classes[] = $class;
            }
        }

        $wrong = [];
        foreach ($classes as $class) {
            foreach (self::getInstanceProperties($class) as $property) {
                $declaring_class = $property->getDeclaringClass()->getName();
                $signatures = [];
                foreach ([1, 2] as $variant) {
                    $object = (new ReflectionClass($class))->newInstanceWithoutConstructor();
                    $property->setValue($object, self::createValue($property, $variant));
                    $signatures[] = $this->getSignatureOf($object);
                }

                $is_ignored = isset(StorageFingerprint::IGNORED_PROPERTIES[$declaring_class][$property->getName()]);
                if (($signatures[0] === $signatures[1]) !== $is_ignored) {
                    $wrong[$declaring_class . '::$' . $property->getName()] = $is_ignored ? 'compared' : 'not compared';
                }
            }
        }

        $this->assertSame([], $wrong);
    }

    public function testTheIgnoredPropertiesExist(): void
    {
        $missing = [];
        foreach (StorageFingerprint::IGNORED_PROPERTIES as $class => $properties) {
            $declared = array_map(
                static fn(ReflectionProperty $property): string => $property->getDeclaringClass()->getName()
                    . '::' . $property->getName(),
                self::getInstanceProperties($class),
            );
            foreach ($properties as $name => $_) {
                if (!in_array($class . '::' . $name, $declared, true)) {
                    $missing[] = $class . '::$' . $name;
                }
            }
        }

        $this->assertSame([], $missing);
    }

    /**
     * Private properties of the parent classes included
     *
     * @param class-string $class
     * @return list<ReflectionProperty>
     * @psalm-pure
     */
    private static function getInstanceProperties(string $class): array
    {
        $properties = [];
        for ($reflection = new ReflectionClass($class); $reflection; $reflection = $reflection->getParentClass()) {
            foreach ($reflection->getProperties() as $property) {
                if (!$property->isStatic()) {
                    $property = $property->getDeclaringClass()->getProperty($property->getName());
                    $properties[$property->getDeclaringClass()->getName() . '::' . $property->getName()] = $property;
                }
            }
        }

        return array_values($properties);
    }

    /**
     * One of two different values of the type of the property
     *
     * @return scalar|object|array{key: int|object}
     */
    private static function createValue(
        ReflectionProperty $property,
        int $variant,
    ): string|int|float|bool|object|array {
        $type = $property->getType();
        if ($type instanceof ReflectionUnionType) {
            $type = $type->getTypes()[0];
        }
        self::assertInstanceOf(ReflectionNamedType::class, $type, (string) $property);

        if ($type->getName() === 'array') {
            // what the array holds is only in the docblock
            $is_of_locations = str_contains((string) $property->getDocComment(), 'CodeLocation');

            return ['key' => $is_of_locations ? self::createObject(CodeLocation::class, $variant) : $variant];
        }

        return match ($type->getName()) {
            'bool' => $variant === 1,
            'int' => $variant,
            'float' => (float) $variant,
            'string' => 'value' . $variant,
            default => self::createObject($type->getName(), $variant),
        };
    }

    private static function createObject(string $class, int $variant): object
    {
        if ($class === Union::class) {
            return new Union([new TLiteralInt($variant)]);
        }
        if ($class === UnresolvedConstantComponent::class) {
            return new ScalarValue($variant);
        }
        if ($class === Closure::class) {
            return static fn(): int => $variant;
        }
        if (is_a($class, UnitEnum::class, true)) {
            return (new ReflectionEnum($class))->getCases()[$variant - 1]->getValue();
        }

        self::assertTrue(class_exists($class), $class);
        $reflection = new ReflectionClass($class);
        $object = $reflection->newInstanceWithoutConstructor();
        foreach (self::getInstanceProperties($class) as $property) {
            $type = $property->getType();
            if ($type instanceof ReflectionNamedType
                && $type->isBuiltin()
                && !isset(StorageFingerprint::IGNORED_PROPERTIES[$property->getDeclaringClass()->getName()][$property->getName()])
            ) {
                $property->setValue($object, self::createValue($property, $variant));

                return $object;
            }
        }

        self::fail('No property tells two objects apart: ' . $class);
    }

    /** @return array{file: mixed, classlikes: mixed}|null */
    private function getSignatureOf(object $object): ?array
    {
        $codebase = $this->project_analyzer->getCodebase();
        $file_path = self::$src_dir_path . 'A.php';
        // any property would do
        (new ReflectionProperty(FileStorage::class, 'custom_metadata'))->setValue(
            $codebase->file_storage_provider->create($file_path),
            ['object' => $object],
        );

        return StorageFingerprint::getSignature($codebase, $file_path);
    }

    /**
     * A list has the type of its items in two properties: a walk of both at every level would not end
     */
    public function testATypeNestedInAnotherIsWalkedOnce(): void
    {
        $file_path = self::$src_dir_path . 'A.php';
        $this->addFile($file_path, '<?php class A { public function f(): array { return []; } }');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToDeepScan($file_path);
        $codebase->scanFilesWithoutPopulating();

        $getSignature = static function (Union $type) use ($codebase, $file_path): ?array {
            for ($level = 0; $level < 40; $level++) {
                $type = new Union([Type::getListAtomic($type)]);
            }
            $codebase->classlike_storage_provider->get('A')->methods['f']->return_type = $type;

            return StorageFingerprint::getSignature($codebase, $file_path);
        };

        $this->assertSame(
            [['/classlikes/a/methods/f/return_type', 'changed']],
            StorageFingerprint::getDifferences($getSignature(Type::getInt()), $getSignature(Type::getString())),
        );
    }

    public function testFilesWhoseConstantsDependOnEachOtherAreComparedAsTheyWere(): void
    {
        $overlays = [];
        $files = [
            'B.php' => '<?php class B { public const X = 1; }',
            'A.php' => '<?php class A { public function f(int $i = B::X): int { return $i; } }',
        ];
        $codebase = $this->project_analyzer->getCodebase();
        // the default is resolved later: the scan does not know B yet
        foreach (['A.php', 'B.php'] as $name) {
            $this->addFile(self::$src_dir_path . $name, $files[$name]);
            $codebase->scanner->addFileToDeepScan(self::$src_dir_path . $name);
        }
        $codebase->scanFilesWithoutPopulating();
        foreach ($files as $name => $contents) {
            $overlays[self::$src_dir_path . $name] = str_replace('<?php', '<?php /* moved */', $contents);
        }

        $signatures = Pass::applyOverlays($this->project_analyzer, $overlays);

        $this->assertSame([Strategy::BODY, []], Pass::classify($signatures, []));
    }

    /**
     * @param array<string, string> $stubs
     */
    #[DataProvider('provideCalls')]
    public function testCallAddedToABody(
        string $call,
        string $strategy,
        string $other_file = '<?php',
        array $stubs = [],
    ): void {
        $file_path = self::$src_dir_path . 'A.php';
        $original = '<?php namespace App; class A {
            public function f(int $i, \DateTime $d, \DateInterval $v): int { return abs($i); }
        }';
        $this->addFile($file_path, $original);
        $this->addFile(self::$src_dir_path . 'functions.php', $other_file);
        foreach ($stubs as $stub => $contents) {
            $this->addStubFile(self::$src_dir_path . $stub, $contents);
        }

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToDeepScan($file_path);
        $codebase->scanFilesWithoutPopulating();

        $signatures = Pass::applyOverlays(
            $this->project_analyzer,
            [$file_path => str_replace('return abs', $call . '; return abs', $original)],
        );
        $codebase->config->visitStubFiles($codebase);
        $signatures = CalledFunctions::withoutUndeclared($signatures, CalledFunctions::getDeclared($codebase));

        $this->assertSame([$strategy, []], Pass::classify($signatures, []));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string, 3?: array<string, string>}>
     * @psalm-pure
     */
    public static function provideCalls(): iterable
    {
        $function = '<?php namespace App; function max(int $a, int $b): int { return $a + $b; }';

        yield 'a builtin called in a namespace' => ['max($i, 1)', Strategy::BODY];
        yield 'a function of the namespace named like a builtin' => ['max($i, 1)', Strategy::SIGNATURE, $function];
        yield 'a function a stub declares' => ['max($i, 1)', Strategy::SIGNATURE, '<?php', ['a.phpstub' => $function]];
        yield 'a function of this process' => ['\Amp\delay($i)', Strategy::SIGNATURE];
        yield 'a method called in a body' => ['$this->f($i, $d, $v)', Strategy::SIGNATURE];
        yield 'a builtin that writes its argument' => ['date_add($d, $v)', Strategy::SIGNATURE];
    }

    public function testFunctionOfAFileTheScanRegisteredGloballyNeedsAFreshProcess(): void
    {
        $file_path = self::$src_dir_path . 'functions.php';
        $this->addFile($file_path, '<?php function helper(int $i): int { return $i; }');

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToDeepScan($file_path);
        $codebase->scanFilesWithoutPopulating();

        $signatures = Pass::applyOverlays(
            $this->project_analyzer,
            [$file_path => '<?php function helper(int $i): string { return (string) $i; }'],
        );

        $this->assertSame([Strategy::SIGNATURE, []], Pass::classify($signatures, []));
        $this->assertSame([Strategy::FRESH, []], Pass::classify($signatures, [$file_path]));
    }

    public function testAClassNamedLikeAnAnonymousClassIsNotAPosition(): void
    {
        $file_path = self::$src_dir_path . 'A.php';
        $original = '<?php namespace App; class A { public function f(foo_php_1_2 $x): void {} }';
        $this->addFile($file_path, $original);

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToDeepScan($file_path);
        $codebase->scanFilesWithoutPopulating();

        $signatures = Pass::applyOverlays(
            $this->project_analyzer,
            [$file_path => str_replace('foo_php_1_2', 'foo_php_1_3', $original)],
        );

        $this->assertSame([Strategy::SIGNATURE, []], Pass::classify($signatures, []));
    }
}
