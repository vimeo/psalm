<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use LibXMLError;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallReturnTypeFetcher;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Union;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionProperty;
use ReflectionType;
use UnexpectedValueException;
use UnitEnum;

use function function_exists;
use function strtolower;

use const PHP_MAJOR_VERSION;
use const PHP_MINOR_VERSION;
use const PHP_VERSION_ID;

/**
 * @internal
 *
 * Handles information gleaned from class and function reflection
 */
final class Reflection
{
    /**
     * Builtin methods known to have no effect. Creating or rebinding a closure is not an effect:
     * what the closure does is carried by its type, which ClosureReturnTypeProvider keeps.
     */
    private const PURE_METHODS = [
        'closure::bind' => true,
        'closure::bindto' => true,
        'closure::fromcallable' => true,
    ];

    /**
     * @var array<string, FunctionStorage>
     */
    private static array $builtin_functions = [];

    /**
     * @psalm-capabilities write-globals
     */
    public function __construct(
        private readonly ClassLikeStorageProvider $storage_provider,
        private readonly Codebase $codebase,
    ) {
        self::$builtin_functions = [];
    }

    /** @param ReflectionClass<*> $reflected_class */
    public function registerClass(ReflectionClass $reflected_class): void
    {
        $class_name = $reflected_class->name;

        if ($class_name === LibXMLError::class) {
            $class_name = 'libXMLError';
        }

        if ($this->storage_provider->has($class_name)) {
            return;
        }

        $storage = $this->storage_provider->create($class_name);
        $storage->setFlag(ClassLikeStorage::ABSTRACT, $reflected_class->isAbstract());
        $storage->setFlag(ClassLikeStorage::FINAL, $reflected_class->isFinal());
        $storage->setFlag(ClassLikeStorage::IS_INTERFACE, $reflected_class->isInterface());

        $reflected_parent_class = $reflected_class->getParentClass();

        // reflection lists the inherited members with those of the class
        if ($reflected_parent_class) {
            $this->registerClass($reflected_parent_class);

            $parent_class_name = $reflected_parent_class->name;
            $storage->parent_classes = [
                strtolower($parent_class_name) => $parent_class_name,
                ...$this->storage_provider->get($parent_class_name)->parent_classes,
            ];
        }

        foreach ($reflected_class->getInterfaces() as $interface) {
            $this->registerClass($interface);

            if (($storage->flags & ClassLikeStorage::IS_INTERFACE) !== 0) {
                $storage->parent_interfaces[strtolower($interface->name)] = $interface->name;
            } else {
                $storage->class_implements[strtolower($interface->name)] = $interface->name;
            }
        }

        $this->registerProperties($storage, $reflected_class);

        /** @var array<string, int|string|float|bool|null|array|UnitEnum> */
        $class_constants = $reflected_class->getConstants();

        foreach ($class_constants as $name => $value) {
            $type = new Union([ConstantTypeResolver::getLiteralTypeFromScalarValue($value)]);
            $storage->constants[$name] = new ClassConstantStorage(
                $type,
                $type,
                ClassLikeAnalyzer::VISIBILITY_PUBLIC,
                null,
            );
        }

        if (($storage->flags & ClassLikeStorage::IS_INTERFACE) !== 0) {
            $this->codebase->classlikes->addFullyQualifiedInterfaceName($class_name);
        } elseif ($reflected_class->isTrait()) {
            $this->codebase->classlikes->addFullyQualifiedTraitName($class_name);
        } else {
            $this->codebase->classlikes->addFullyQualifiedClassName($class_name);
        }

        $this->registerMethods($storage, $reflected_class);
    }

    /** @param ReflectionClass<*> $reflected_class */
    private function registerProperties(ClassLikeStorage $storage, ReflectionClass $reflected_class): void
    {
        foreach ($reflected_class->getProperties() as $reflected_property) {
            $property_name = $reflected_property->name;
            $property_type = self::getPsalmTypeFromReflectionType($reflected_property->getType());
            /** @psalm-suppress UnusedMethodCall */
            $property_type->queueClassLikesForScanning($this->codebase);

            $property = $storage->properties[$property_name] = new PropertyStorage();
            $property->type = $property_type;

            // the native type the running PHP declares holds for the PHP version analysed when it is not older
            if ($reflected_property->hasType()) {
                if ($this->codebase->analysis_php_version_id >= PHP_MAJOR_VERSION * 10_000 + PHP_MINOR_VERSION * 100) {
                    $property->signature_type = $property_type;
                } else {
                    $property->setFlag(PropertyStorage::HAS_UNRECORDED_SIGNATURE_TYPE, true);
                }
            }

            $property->setFlag(PropertyStorage::HAS_DEFAULT, $reflected_property->hasDefaultValue());
            $property->is_static = $reflected_property->isStatic();
            $property->setFlag(PropertyStorage::NATIVE_READONLY, $reflected_property->isReadOnly());
            $property->setFlag(PropertyStorage::READONLY, ($property->flags & PropertyStorage::NATIVE_READONLY) !== 0);
            $property->visibility = self::getVisibility($reflected_property);
            $property->set_visibility = $property->visibility;

            if (PHP_VERSION_ID >= 8_04_00) {
                if ($reflected_property->isPrivateSet()) {
                    $property->set_visibility = ClassLikeAnalyzer::VISIBILITY_PRIVATE;
                } elseif ($reflected_property->isProtectedSet() && ($property->flags & PropertyStorage::NATIVE_READONLY) === 0) {
                    // PHP says so of every public readonly property too
                    $property->set_visibility = ClassLikeAnalyzer::VISIBILITY_PROTECTED;
                }
            }

            $property_id = $reflected_property->class . '::$' . $property_name;

            $storage->declaring_property_ids[$property_name] = $reflected_property->class;
            $storage->appearing_property_ids[$property_name] = $property_id;

            if (!$reflected_property->isPrivate()) {
                $storage->inheritable_property_ids[$property_name] = $property_id;
            }
        }

        // have to do this separately as there can be new properties here
        foreach (PropertyMap::getPropertyMap()[strtolower($storage->name)] ?? [] as $property_name => $type_string) {
            if (!isset($storage->properties[$property_name])) {
                $property_id = $storage->name . '::$' . $property_name;

                $storage->properties[$property_name] = new PropertyStorage();
                $storage->properties[$property_name]->is_static = false;
                $storage->declaring_property_ids[$property_name] = $storage->name;
                $storage->appearing_property_ids[$property_name] = $property_id;
                $storage->inheritable_property_ids[$property_name] = $property_id;
            }

            $storage->properties[$property_name]->type = Type::parseString($type_string);
        }
    }

    /** @param ReflectionClass<*> $reflected_class */
    private function registerMethods(ClassLikeStorage $storage, ReflectionClass $reflected_class): void
    {
        $reflected_methods = $reflected_class->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED);

        // a private constructor (Closure, HashContext) makes `new` fail
        $reflected_constructor = $reflected_class->getConstructor();

        if ($reflected_constructor?->isPrivate()) {
            $reflected_methods[] = $reflected_constructor;
        }

        foreach ($reflected_methods as $reflected_method) {
            $this->extractReflectionMethodInfo($reflected_method);

            if ($reflected_method->class !== $reflected_class->name) {
                self::setMethodId($storage, $reflected_method);
            }
        }
    }

    private static function setMethodId(ClassLikeStorage $storage, ReflectionMethod $method): void
    {
        $method_name_lc = strtolower($method->name);
        $method_id = new MethodIdentifier($method->class, $method_name_lc);

        $storage->declaring_method_ids[$method_name_lc] = $method_id;
        $storage->appearing_method_ids[$method_name_lc] = $method_id;
        // so that classlikes extending this one inherit it too
        $storage->inheritable_method_ids[$method_name_lc] = $method_id;
    }

    /** @return ClassLikeAnalyzer::VISIBILITY_* */
    private static function getVisibility(ReflectionMethod|ReflectionProperty $member): int
    {
        return match (true) {
            $member->isPrivate() => ClassLikeAnalyzer::VISIBILITY_PRIVATE,
            $member->isProtected() => ClassLikeAnalyzer::VISIBILITY_PROTECTED,
            default => ClassLikeAnalyzer::VISIBILITY_PUBLIC,
        };
    }

    private function extractReflectionMethodInfo(ReflectionMethod $method): void
    {
        $method_name_lc = strtolower($method->name);
        $class_storage = $this->storage_provider->get($method->class);

        if (isset($class_storage->methods[$method_name_lc])) {
            return;
        }

        $method_id = $method->class . '::' . $method_name_lc;

        $storage = $class_storage->methods[$method_name_lc] = new MethodStorage();

        $storage->cased_name = $method->name;
        $storage->defining_fqcln = $method->class;
        $storage->setFlag(FunctionLikeStorage::BUILTIN, $method->isInternal());
        $storage->setFlag(FunctionLikeStorage::IS_STATIC, $method->isStatic());
        $storage->setFlag(FunctionLikeStorage::ABSTRACT, $method->isAbstract());
        $storage->setFlag(FunctionLikeStorage::FINAL, $method->isFinal() || $method->getDeclaringClass()->isFinal());
        $storage->visibility = self::getVisibility($method);
        $storage->capabilities = isset(self::PURE_METHODS[strtolower($method_id)])
            ? Capabilities::NONE
            : Capabilities::ALL;

        self::setMethodId($class_storage, $method);
        $class_storage->overridden_method_ids[$method_name_lc] = [];

        $this->setSignatureReturnType($storage, $method, $method_id);

        $callable = InternalCallMapHandler::getCallablesFromCallMap($method_id)[0] ?? null;

        if (self::applyCallMapSignature($storage, $callable, $method_id)) {
            foreach ($storage->params as $param) {
                /** @psalm-suppress UnusedMethodCall */
                $param->type?->queueClassLikesForScanning($this->codebase);
            }

            /** @psalm-suppress UnusedMethodCall */
            $storage->return_type?->queueClassLikesForScanning($this->codebase);
        } else {
            self::addReflectedParams($storage, $method);

            // a method a later bundled PHP version introduced is only callable in a branch guarded by that
            // version: the runtime's type serves its calls, but is no signature overrides must follow
            $reflected_return_type = $method->getReturnType() ?? $method->getTentativeReturnType();
            $storage->return_type = $storage->signature_return_type
                ?? ($reflected_return_type !== null
                    && InternalCallMapHandler::getIntroducingPhpVersionId($method_id) !== null
                    ? self::getPsalmTypeFromReflectionType($reflected_return_type)
                    : null);
        }

        self::setRequiredParamCount($storage);
    }

    /**
     * @return bool whether the callmap has a whole signature
     */
    private static function applyCallMapSignature(
        FunctionLikeStorage $storage,
        ?TCallable $callable,
        string $function_id,
    ): bool {
        if ($callable?->params === null || $callable->return_type === null) {
            return false;
        }

        $storage->setParams($callable->params);
        InternalCallMapHandler::addReturnTaintFlows($storage, $function_id);
        $storage->return_type = $callable->return_type;

        return true;
    }

    private static function addReflectedParams(
        FunctionLikeStorage $storage,
        ReflectionFunctionAbstract $reflection,
    ): void {
        foreach ($reflection->getParameters() as $param) {
            $param_type = self::getPsalmTypeFromReflectionType($param->getType());

            $storage->addParam(new FunctionLikeParameter(
                $param->name,
                $param->isPassedByReference(),
                $param_type,
                Type::getMixed(),
                is_optional: $param->isOptional(),
                is_nullable: $param_type->isNullable(),
                is_variadic: $param->isVariadic(),
            ));
        }
    }

    private static function setRequiredParamCount(FunctionLikeStorage $storage): void
    {
        $storage->required_param_count = 0;

        foreach ($storage->params as $i => $param) {
            if (($param->flags & FunctionLikeParameter::IS_OPTIONAL) === 0 && ($param->flags & FunctionLikeParameter::IS_VARIADIC) === 0) {
                $storage->required_param_count = $i + 1;
            }
        }
    }

    /**
     * @return false|null
     */
    public function registerFunction(string $function_id): ?bool
    {
        if (isset(self::$builtin_functions[$function_id])) {
            return null;
        }

        $storage = $this->createFunctionStorage($function_id);

        if ($storage === null) {
            return false;
        }

        self::$builtin_functions[$function_id] = $storage;

        return null;
    }

    /**
     * Creates storage for a builtin function from the callmap, falling back to reflection, without registering it.
     * Functions that are in the callmap, but not defined in this process (e.g. their extension isn't loaded) work too.
     */
    public function createFunctionStorage(string $function_id): ?FunctionStorage
    {
        $reflection_function = function_exists($function_id) ? new ReflectionFunction($function_id) : null;
        $callmap_callable = InternalCallMapHandler::inCallMap($function_id)
            ? InternalCallMapHandler::getCallableFromCallMapById($this->codebase, $function_id, [], null)
            : null;

        $storage = new FunctionStorage();
        $storage->setFlag(FunctionLikeStorage::BUILTIN, $reflection_function?->isInternal() ?? true);
        $storage->capabilities = Capabilities::NONE;
        $storage->cased_name = $reflection_function?->getName() ?? $function_id;
        $this->setSignatureReturnType($storage, $reflection_function, $function_id);

        if (!self::applyCallMapSignature($storage, $callmap_callable, $function_id)) {
            if ($reflection_function === null) {
                return null;
            }

            self::addReflectedParams($storage, $reflection_function);

            $return_type = $reflection_function->getReturnType() ?? $reflection_function->getTentativeReturnType();
            $storage->return_type = $return_type === null ? null : self::getPsalmTypeFromReflectionType($return_type);
        } elseif ($storage->return_type !== null) {
            $storage->return_type = FunctionCallReturnTypeFetcher::ignoreFalse(
                $this->codebase,
                $function_id,
                $storage->return_type,
            );
        }

        self::setRequiredParamCount($storage);

        return $storage;
    }

    private function setSignatureReturnType(
        FunctionLikeStorage $storage,
        ?ReflectionFunctionAbstract $reflection,
        string $id,
    ): void {
        $kind = InternalCallMapHandler::getReturnTypeKind($id);
        $storage->signature_return_type = InternalCallMapHandler::getSignatureReturnType($id);
        $storage->setFlag(FunctionLikeStorage::HAS_TENTATIVE_RETURN_TYPE, $kind === 'tentative');
        // An installed extension can provide APIs absent from the generator images. Its reflection
        // describes the running PHP version, so do not use it to infer contracts of another version.
        if ($kind !== null
            || $reflection === null
            || $this->codebase->getMajorAnalysisPhpVersion() !== PHP_MAJOR_VERSION
            || $this->codebase->getMinorAnalysisPhpVersion() !== PHP_MINOR_VERSION
        ) {
            return;
        }

        $return_type = $reflection->getReturnType();
        $tentative = $return_type === null ? $reflection->getTentativeReturnType() : null;
        $return_type ??= $tentative;
        $storage->signature_return_type = $return_type === null
            ? null
            : self::getPsalmTypeFromReflectionType($return_type);
        $storage->setFlag(FunctionLikeStorage::HAS_TENTATIVE_RETURN_TYPE, $tentative !== null);
    }

    public static function getPsalmTypeFromReflectionType(?ReflectionType $reflection_type = null): Union
    {
        if (!$reflection_type) {
            return Type::getMixed();
        }

        // as PHP writes it (?int, A|B, (A&B)|null), which Psalm parses
        return Type::parseString((string) $reflection_type);
    }

    /**
     * @psalm-capabilities read-globals
     */
    public function hasFunction(string $function_id): bool
    {
        return isset(self::$builtin_functions[$function_id]);
    }

    /**
     * @psalm-capabilities read-globals
     */
    public function getFunctionStorage(string $function_id): FunctionStorage
    {
        if (isset(self::$builtin_functions[$function_id])) {
            return self::$builtin_functions[$function_id];
        }

        throw new UnexpectedValueException('Expecting to have a function for ' . $function_id);
    }

    /**
     * @return array<string, FunctionStorage>
     * @psalm-capabilities read-globals
     */
    public function getFunctions(): array
    {
        return self::$builtin_functions;
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$builtin_functions = [];
    }
}
