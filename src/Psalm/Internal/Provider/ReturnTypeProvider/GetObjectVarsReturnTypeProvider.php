<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\SourceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\StatementsSource;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Union;
use UnitEnum;
use stdClass;

use function reset;
use function strtolower;

/**
 * @internal
 */
final class GetObjectVarsReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['get_object_vars'];
    }

    private static ?TArray $fallback = null;

    /**
     * @return TArray|TKeyedArray
     */
    public static function getGetObjectVarsReturnType(
        Union $first_arg_type,
        SourceAnalyzer $statements_source,
        Context $context,
        CodeLocation $location,
    ): Atomic {
        self::$fallback ??= new TArray([Type::getString(), Type::getMixed()]);

        if ($first_arg_type->isSingleAtomic()) {
            $atomics = $first_arg_type->getAtomicTypes();
            $object_type = reset($atomics);

            if ($object_type instanceof TEnumCase) {
                return self::getEnumCaseVars($statements_source->getCodebase(), $object_type);
            }

            if ($object_type instanceof TObjectWithProperties) {
                if ([] === $object_type->properties) {
                    return self::$fallback;
                }

                // an object of a class that takes any property may hold others, unless a cast created it
                return TKeyedArray::make(
                    $object_type->properties,
                    null,
                    !$object_type->is_sealed
                        && CallAnalyzer::isCreationShape($statements_source->getCodebase(), $object_type, null)
                        ? [Type::getArrayKey(), Type::getMixed()]
                        : null,
                );
            }

            if ($object_type instanceof TNamedObject) {
                // the properties of a `stdClass` come from a cast or dynamic assignments and can have int keys
                // (`(object) [1 => 'a']`), unlike what no class is known to declare
                if (strtolower($object_type->value) === strtolower(stdClass::class)) {
                    return new TArray([Type::getArrayKey(), Type::getMixed()]);
                }
                $codebase = $statements_source->getCodebase();
                $class_storage = $codebase->classlikes->getStorageFor($object_type->value);

                if (null === $class_storage) {
                    return self::$fallback;
                }

                if ([] === $class_storage->appearing_property_ids) {
                    if (!self::mayHaveUndeclaredProperties($codebase, $class_storage)) {
                        return Type::getEmptyArrayAtomic();
                    }

                    return self::$fallback;
                }

                $properties = [];
                foreach ($class_storage->appearing_property_ids as $name => $property_id) {
                    // static properties belong to the class, not to the object
                    if ($codebase->properties->getStorage($property_id)->is_static) {
                        continue;
                    }

                    if (ClassAnalyzer::checkPropertyVisibility(
                        $property_id,
                        $context,
                        $statements_source,
                        $location,
                        $statements_source->getSuppressedIssues(),
                        false,
                    ) === true) {
                        $properties[$name] = self::getPropertyTypeOfObject(
                            $codebase,
                            $property_id,
                            $object_type,
                            $class_storage,
                            $statements_source,
                            $context,
                        );
                    }
                }

                if ([] === $properties) {
                    if (!self::mayHaveUndeclaredProperties($codebase, $class_storage)) {
                        return Type::getEmptyArrayAtomic();
                    }

                    return self::$fallback;
                }

                return TKeyedArray::make(
                    $properties,
                    null,
                    !self::mayHaveUndeclaredProperties($codebase, $class_storage)
                        || $class_storage->name === UnitEnum::class
                        || $codebase->interfaceExtends($class_storage->name, UnitEnum::class)
                            ? null
                            : [Type::getString(), Type::getMixed()],
                );
            }
        }
        return self::$fallback;
    }

    /**
     * Whether an object of the class may have properties its class doesn't declare: those of a subclass, or the
     * dynamic ones `#[AllowDynamicProperties]` allows
     *
     * @psalm-capabilities read-props
     */
    public static function mayHaveUndeclaredProperties(Codebase $codebase, ClassLikeStorage $class_storage): bool
    {
        return !$class_storage->final
            || $class_storage->hasAttributeIncludingParents('AllowDynamicProperties', $codebase);
    }

    /**
     * The properties of an enum case: its name, and the value of a backed one
     */
    public static function getEnumCaseVars(Codebase $codebase, TEnumCase $enum_case): TKeyedArray|TArray
    {
        $properties = ['name' => new Union([Type::getAtomicStringFromLiteral($enum_case->case_name)])];
        $enum_classlike_storage = $codebase->classlike_storage_provider->get($enum_case->value);

        if ($enum_classlike_storage->enum_type === null) {
            return TKeyedArray::make($properties);
        }

        $case_value = $enum_classlike_storage->enum_cases[$enum_case->case_name]->getValueType($codebase->classlikes);

        if (!$case_value instanceof TMixed) {
            $properties['value'] = new Union([$case_value]);
        }

        return TKeyedArray::make($properties);
    }

    /**
     * The type a read of the property gives on an object of $object_type, with the type arguments of the object for
     * the templates of its class and of the class declaring the property
     */
    public static function getPropertyTypeOfObject(
        Codebase $codebase,
        string $property_id,
        TNamedObject $object_type,
        ClassLikeStorage $class_storage,
        ?StatementsSource $statements_source,
        ?Context $context,
    ): Union {
        // like a read of an untyped property
        $property_type = $codebase->properties->getPropertyType($property_id, false, $statements_source, $context)
            ?? Type::getMixed();

        $declaring_class_name = $codebase->properties->getDeclaringClassForProperty($property_id, true);

        if ($declaring_class_name !== null) {
            $property_type = AtomicPropertyFetchAnalyzer::localizeReadType(
                $codebase,
                $property_type,
                $object_type,
                $class_storage,
                $codebase->classlike_storage_provider->get($declaring_class_name),
                $property_id,
            );
        }

        // as reading the property does
        return TypeVariableTracker::resolveTypeVariables($property_type, $codebase);
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        if (!$statements_source instanceof StatementsAnalyzer
            || !$call_args
        ) {
            return Type::getMixed();
        }

        if (($first_arg_type = $statements_source->node_data->getType($call_args[0]->value))
             && $first_arg_type->isObjectType()
        ) {
            return new Union([self::getGetObjectVarsReturnType(
                $first_arg_type,
                $statements_source,
                $event->getContext(),
                $event->getCodeLocation(),
            )]);
        }

        return null;
    }
}
