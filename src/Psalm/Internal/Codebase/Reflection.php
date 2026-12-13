<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Exception;
use LibXMLError;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Type;
use Psalm\Type\Union;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionType;
use SoapFault;
use UnexpectedValueException;

use function array_merge;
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
     * What the builtin methods that aren't impure may do. Creating or rebinding a closure is not an effect:
     * what the closure does is carried by its type, which ClosureReturnTypeProvider keeps.
     */
    private const METHOD_CAPABILITIES = [
        'closure::bind' => Capabilities::NONE,
        'closure::bindto' => Capabilities::NONE,
        'closure::fromcallable' => Capabilities::NONE,
        'datetimezone::__construct' => Capabilities::NONE,
        'intlcalendar::after' => Capabilities::READ_PROPS,
        'intlcalendar::before' => Capabilities::READ_PROPS,
        'intlcalendar::equals' => Capabilities::READ_PROPS,
        'intlcalendar::get' => Capabilities::READ_PROPS,
        'intlcalendar::getactualmaximum' => Capabilities::READ_PROPS,
        'intlcalendar::getactualminimum' => Capabilities::READ_PROPS,
        'intlcalendar::getavailablelocales' => Capabilities::NONE,
        'intlcalendar::getdayofweektype' => Capabilities::READ_PROPS,
        'intlcalendar::geterrorcode' => Capabilities::READ_PROPS,
        'intlcalendar::geterrormessage' => Capabilities::READ_PROPS,
        'intlcalendar::getfirstdayofweek' => Capabilities::READ_PROPS,
        'intlcalendar::getgreatestminimum' => Capabilities::READ_PROPS,
        'intlcalendar::getkeywordvaluesforlocale' => Capabilities::NONE,
        'intlcalendar::getleastmaximum' => Capabilities::READ_PROPS,
        'intlcalendar::getlocale' => Capabilities::READ_PROPS,
        'intlcalendar::getmaximum' => Capabilities::READ_PROPS,
        'intlcalendar::getminimaldaysinfirstweek' => Capabilities::READ_PROPS,
        'intlcalendar::getminimum' => Capabilities::READ_PROPS,
        'intlcalendar::getnow' => Capabilities::TIME,
        'intlcalendar::getrepeatedwalltimeoption' => Capabilities::READ_PROPS,
        'intlcalendar::getskippedwalltimeoption' => Capabilities::READ_PROPS,
        'intlcalendar::gettime' => Capabilities::READ_PROPS,
        'intlcalendar::gettimezone' => Capabilities::READ_PROPS,
        'intlcalendar::gettype' => Capabilities::READ_PROPS,
        'intlcalendar::getweekendtransition' => Capabilities::READ_PROPS,
        'intlcalendar::indaylighttime' => Capabilities::READ_PROPS,
        'intlcalendar::isequivalentto' => Capabilities::READ_PROPS,
        'intlcalendar::islenient' => Capabilities::READ_PROPS,
        'intlcalendar::isset' => Capabilities::READ_PROPS,
        'intlcalendar::isweekend' => Capabilities::READ_PROPS,
        'intlcalendar::todatetime' => Capabilities::READ_PROPS,
        'intlgregoriancalendar::getgregorianchange' => Capabilities::READ_PROPS,
        'intlgregoriancalendar::isleapyear' => Capabilities::READ_PROPS,
        'intltimezone::countequivalentids' => Capabilities::NONE,
        'intltimezone::createdefault' => Capabilities::READ_GLOBALS,
        'intltimezone::createenumeration' => Capabilities::NONE,
        'intltimezone::createtimezone' => Capabilities::NONE,
        'intltimezone::createtimezoneidenumeration' => Capabilities::NONE,
        'intltimezone::fromdatetimezone' => Capabilities::NONE,
        'intltimezone::getcanonicalid' => Capabilities::WRITE_REFS,
        'intltimezone::getdisplayname' => Capabilities::READ_PROPS | Capabilities::READ_GLOBALS,
        'intltimezone::getdstsavings' => Capabilities::READ_PROPS,
        'intltimezone::getequivalentid' => Capabilities::NONE,
        'intltimezone::geterrorcode' => Capabilities::READ_PROPS,
        'intltimezone::geterrormessage' => Capabilities::READ_PROPS,
        'intltimezone::getgmt' => Capabilities::NONE,
        'intltimezone::getianaid' => Capabilities::NONE,
        'intltimezone::getid' => Capabilities::READ_PROPS,
        'intltimezone::getidforwindowsid' => Capabilities::NONE,
        'intltimezone::getoffset' => Capabilities::READ_PROPS | Capabilities::WRITE_REFS,
        'intltimezone::getrawoffset' => Capabilities::READ_PROPS,
        'intltimezone::getregion' => Capabilities::NONE,
        'intltimezone::gettzdataversion' => Capabilities::NONE,
        'intltimezone::getunknown' => Capabilities::NONE,
        'intltimezone::getwindowsid' => Capabilities::NONE,
        'intltimezone::hassamerules' => Capabilities::READ_PROPS,
        'intltimezone::todatetimezone' => Capabilities::READ_PROPS,
        'intltimezone::usedaylighttime' => Capabilities::READ_PROPS,
        'messageformatter::geterrorcode' => Capabilities::READ_PROPS,
        'messageformatter::geterrormessage' => Capabilities::READ_PROPS,
        'messageformatter::getlocale' => Capabilities::READ_PROPS,
        'messageformatter::getpattern' => Capabilities::READ_PROPS,
        'normalizer::getrawdecomposition' => Capabilities::NONE,
        'normalizer::isnormalized' => Capabilities::NONE,
        'normalizer::normalize' => Capabilities::NONE,
    ];

    /**
     * @var array<string, FunctionStorage>
     */
    private static array $builtin_functions = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly ClassLikeStorageProvider $storage_provider,
        private readonly Codebase $codebase,
    ) {
        self::$builtin_functions = [];
    }

    public function registerClass(ReflectionClass $reflected_class): void
    {
        $class_name = $reflected_class->name;

        if ($class_name === LibXMLError::class) {
            $class_name = 'libXMLError';
        }

        $class_name_lower = strtolower($class_name);

        try {
            $this->storage_provider->get($class_name_lower);

            return;
        } catch (Exception) {
            // this is fine
        }

        $reflected_parent_class = $reflected_class->getParentClass();

        $storage = $this->storage_provider->create($class_name);
        $storage->abstract = $reflected_class->isAbstract();
        $storage->final = $reflected_class->isFinal();
        $storage->is_interface = $reflected_class->isInterface();

        if ($reflected_parent_class) {
            $parent_class_name = $reflected_parent_class->getName();
            $this->registerClass($reflected_parent_class);
            $parent_class_name_lc = strtolower($parent_class_name);

            $parent_storage = $this->storage_provider->get($parent_class_name_lc);

            $this->registerInheritedMethods($class_name_lower, $parent_class_name_lc);
            $this->registerInheritedProperties($class_name_lower, $parent_class_name_lc);

            $storage->class_implements = $parent_storage->class_implements;

            $storage->constants = $parent_storage->constants;

            $storage->parent_classes = array_merge(
                [$parent_class_name_lc => $parent_class_name],
                $parent_storage->parent_classes,
            );

            $storage->used_traits = $parent_storage->used_traits;
        }

        $class_properties = $reflected_class->getProperties();

        $public_mapped_properties = PropertyMap::inPropertyMap($class_name)
            ? PropertyMap::getPropertyMap()[strtolower($class_name)]
            : [];

        foreach ($class_properties as $class_property) {
            $property_name = $class_property->getName();
            $storage->properties[$property_name] = new PropertyStorage();

            $property_type = self::getPsalmTypeFromReflectionType($class_property->getType());
            /** @psalm-suppress UnusedMethodCall */
            $property_type->queueClassLikesForScanning($this->codebase);
            $storage->properties[$property_name]->type = $property_type;

            // the native type the running PHP declares holds for the PHP version analysed when it is not older
            if ($class_property->hasType()) {
                if ($this->codebase->analysis_php_version_id >= PHP_MAJOR_VERSION * 10_000 + PHP_MINOR_VERSION * 100) {
                    $storage->properties[$property_name]->signature_type = $property_type;
                } else {
                    $storage->properties[$property_name]->has_unrecorded_signature_type = true;
                }
            }

            $storage->properties[$property_name]->has_default = $class_property->hasDefaultValue();

            if ($class_property->isStatic()) {
                $storage->properties[$property_name]->is_static = true;
            }

            if ($class_property->isPublic()) {
                $storage->properties[$property_name]->visibility = ClassLikeAnalyzer::VISIBILITY_PUBLIC;
            } elseif ($class_property->isProtected()) {
                $storage->properties[$property_name]->visibility = ClassLikeAnalyzer::VISIBILITY_PROTECTED;
            } elseif ($class_property->isPrivate()) {
                $storage->properties[$property_name]->visibility = ClassLikeAnalyzer::VISIBILITY_PRIVATE;
            }

            $storage->properties[$property_name]->set_visibility = $storage->properties[$property_name]->visibility;
            if (PHP_VERSION_ID >= 8_04_00) {
                if ($class_property->isPrivateSet()) {
                    $storage->properties[$property_name]->set_visibility = ClassLikeAnalyzer::VISIBILITY_PRIVATE;
                } elseif ($class_property->isProtectedSet()) {
                    $storage->properties[$property_name]->set_visibility = ClassLikeAnalyzer::VISIBILITY_PROTECTED;
                }
            }

            $property_id = $class_property->class . '::$' . $property_name;

            $storage->declaring_property_ids[$property_name] = $class_property->class;
            $storage->appearing_property_ids[$property_name] = $property_id;

            if (!$class_property->isPrivate()) {
                $storage->inheritable_property_ids[$property_name] = $property_id;
            }
        }

        // have to do this separately as there can be new properties here
        foreach ($public_mapped_properties as $property_name => $type_string) {
            $property_id = $class_name . '::$' . $property_name;

            if (!isset($storage->properties[$property_name])) {
                $storage->properties[$property_name] = new PropertyStorage();
                $storage->properties[$property_name]->visibility = ClassLikeAnalyzer::VISIBILITY_PUBLIC;

                $storage->declaring_property_ids[$property_name] = $class_name;
                $storage->appearing_property_ids[$property_name] = $property_id;
                $storage->inheritable_property_ids[$property_name] = $property_id;
            }

            $type = Type::parseString($type_string);

            if ($property_id === 'DateInterval::$days') {
                /** @psalm-suppress InaccessibleProperty We just parsed this type */
                $type->ignore_falsable_issues = true;
            }

            $storage->properties[$property_name]->type = $type;
        }

        /** @var array<string, int|string|float|null|array> */
        $class_constants = $reflected_class->getConstants();

        foreach ($class_constants as $name => $value) {
            $storage->constants[$name] = new ClassConstantStorage(
                ClassLikeAnalyzer::getTypeFromValue($value),
                new Union([ConstantTypeResolver::getLiteralTypeFromScalarValue($value)]),
                ClassLikeAnalyzer::VISIBILITY_PUBLIC,
                null,
            );
        }

        if ($reflected_class->isInterface()) {
            $this->codebase->classlikes->addFullyQualifiedInterfaceName($class_name);
        } elseif ($reflected_class->isTrait()) {
            $this->codebase->classlikes->addFullyQualifiedTraitName($class_name);
        } else {
            $this->codebase->classlikes->addFullyQualifiedClassName($class_name);
        }

        $reflection_methods = $reflected_class->getMethods(
            (ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED),
        );

        // a private constructor (Closure, HashContext) makes `new` fail
        $reflection_constructor = $reflected_class->getConstructor();

        if ($reflection_constructor && $reflection_constructor->isPrivate()) {
            $reflection_methods[] = $reflection_constructor;
        }

        if ($class_name_lower === 'generator') {
            $storage->template_types = [
                'TKey' => ['Generator' => Type::getMixed()],
                'TValue' => ['Generator' => Type::getMixed()],
            ];
        }

        $interfaces = $reflected_class->getInterfaces();

        foreach ($interfaces as $interface) {
            $interface_name = $interface->getName();
            $this->registerClass($interface);

            if ($reflected_class->isInterface()) {
                $storage->parent_interfaces[strtolower($interface_name)] = $interface_name;
            } else {
                $storage->class_implements[strtolower($interface_name)] = $interface_name;
            }
        }

        foreach ($reflection_methods as $reflection_method) {
            $method_reflection_class = $reflection_method->getDeclaringClass();

            $this->registerClass($method_reflection_class);

            $this->extractReflectionMethodInfo($reflection_method);

            if ($reflection_method->class !== $class_name
                && ($class_name !== SoapFault::class || $reflection_method->name !== '__construct')
            ) {
                $reflection_method_name = strtolower($reflection_method->name);
                $reflection_method_class = $reflection_method->class;

                $this->codebase->methods->setDeclaringMethodId(
                    $class_name,
                    $reflection_method_name,
                    $reflection_method_class,
                    $reflection_method_name,
                );

                // so that classlikes extending this one inherit it too
                $storage->inheritable_method_ids[$reflection_method_name]
                    = $storage->declaring_method_ids[$reflection_method_name];

                $this->codebase->methods->setAppearingMethodId(
                    $class_name,
                    $reflection_method_name,
                    $reflection_method_class,
                    $reflection_method_name,
                );
            }
        }
    }

    public function extractReflectionMethodInfo(ReflectionMethod $method): void
    {
        $method_name_lc = strtolower($method->getName());

        $fq_class_name = $method->class;

        $fq_class_name_lc = strtolower($fq_class_name);

        $class_storage = $this->storage_provider->get($fq_class_name_lc);

        if (isset($class_storage->methods[$method_name_lc])) {
            return;
        }

        $method_id = $method->class . '::' . $method_name_lc;

        $storage = $class_storage->methods[$method_name_lc] = new MethodStorage();

        $storage->cased_name = $method->name;
        $storage->defining_fqcln = $method->class;
        $storage->builtin = $method->isInternal();

        if ($method_name_lc === $fq_class_name_lc) {
            $this->codebase->methods->setDeclaringMethodId(
                $fq_class_name,
                '__construct',
                $fq_class_name,
                $method_name_lc,
            );
            $this->codebase->methods->setAppearingMethodId(
                $fq_class_name,
                '__construct',
                $fq_class_name,
                $method_name_lc,
            );
        }

        $declaring_class = $method->getDeclaringClass();

        $storage->is_static = $method->isStatic();
        $storage->abstract = $method->isAbstract();
        $storage->final = $method->isFinal() || $declaring_class->isFinal();

        $storage->capabilities = self::METHOD_CAPABILITIES[$fq_class_name_lc . '::' . $method_name_lc]
            ?? Capabilities::ALL;

        $class_storage->declaring_method_ids[$method_name_lc] = new MethodIdentifier(
            $declaring_class->name,
            $method_name_lc,
        );

        $class_storage->inheritable_method_ids[$method_name_lc]
            = $class_storage->declaring_method_ids[$method_name_lc];
        $class_storage->appearing_method_ids[$method_name_lc]
            = $class_storage->declaring_method_ids[$method_name_lc];
        $class_storage->overridden_method_ids[$method_name_lc] = [];

        $storage->visibility = $method->isPrivate()
            ? ClassLikeAnalyzer::VISIBILITY_PRIVATE
            : ($method->isProtected() ? ClassLikeAnalyzer::VISIBILITY_PROTECTED : ClassLikeAnalyzer::VISIBILITY_PUBLIC);

        $callables = InternalCallMapHandler::getCallablesFromCallMap($method_id);
        $this->setSignatureReturnType($storage, $method, $method_id);

        if ($callables && $callables[0]->params !== null && $callables[0]->return_type !== null) {
            $storage->setParams([]);

            foreach ($callables[0]->params as $param) {
                if ($param->type) {
                    /** @psalm-suppress UnusedMethodCall */
                    $param->type->queueClassLikesForScanning($this->codebase);
                }
            }

            $storage->setParams($callables[0]->params);
            InternalCallMapHandler::addReturnTaintFlows($storage, $method_id);

            $storage->return_type = $callables[0]->return_type;
            /** @psalm-suppress UnusedMethodCall */
            $storage->return_type->queueClassLikesForScanning($this->codebase);
        } else {
            $params = $method->getParameters();

            $storage->setParams([]);

            foreach ($params as $param) {
                $param_array = $this->getReflectionParamData($param);
                $storage->addParam($param_array);
            }
            // a method a later bundled PHP version introduced is only callable in a branch guarded by that
            // version: the runtime's type serves its calls, but is no signature overrides must follow
            $reflected_return_type = $method->getReturnType() ?? $method->getTentativeReturnType();
            $storage->return_type = $storage->signature_return_type
                ?? ($reflected_return_type !== null
                    && InternalCallMapHandler::getIntroducingPhpVersionId($method_id) !== null
                    ? self::getPsalmTypeFromReflectionType($reflected_return_type)
                    : null);
        }

        $storage->required_param_count = 0;

        foreach ($storage->params as $i => $param) {
            if (!$param->is_optional && !$param->is_variadic) {
                $storage->required_param_count = $i + 1;
            }
        }
    }

    private function getReflectionParamData(ReflectionParameter $param): FunctionLikeParameter
    {
        $param_type = self::getPsalmTypeFromReflectionType($param->getType());
        $param_name = $param->getName();

        $is_optional = $param->isOptional();

        $parameter = new FunctionLikeParameter(
            $param_name,
            $param->isPassedByReference(),
            $param_type,
            $param_type,
            null,
            null,
            $is_optional,
            $param_type->isNullable(),
            $param->isVariadic(),
        );

        $parameter->signature_type = Type::getMixed();

        return $parameter;
    }

    /**
     * @param  callable-string $function_id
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
        $callmap_callable = null;

        if (InternalCallMapHandler::inCallMap($function_id)) {
            $callmap_callable = InternalCallMapHandler::getCallableFromCallMapById(
                $this->codebase,
                $function_id,
                [],
                null,
            );
        }

        $storage = new FunctionStorage();
        $storage->builtin = $reflection_function?->isInternal() ?? true;
        $this->setSignatureReturnType($storage, $reflection_function, $function_id);

        if ($callmap_callable !== null
            && $callmap_callable->params !== null
            && $callmap_callable->return_type !== null
        ) {
            $storage->setParams($callmap_callable->params);
            InternalCallMapHandler::addReturnTaintFlows($storage, $function_id);
            $storage->return_type = $callmap_callable->return_type;
        } elseif ($reflection_function !== null) {
            $reflection_params = $reflection_function->getParameters();

            foreach ($reflection_params as $param) {
                $param_obj = $this->getReflectionParamData($param);
                $storage->addParam($param_obj);
            }

            if ($reflection_return_type = $reflection_function->getTentativeReturnType()
                ?? $reflection_function->getReturnType()
            ) {
                $storage->return_type = self::getPsalmTypeFromReflectionType($reflection_return_type);
            }
        } else {
            return null;
        }

        $storage->capabilities = Capabilities::NONE;

        $storage->required_param_count = 0;

        foreach ($storage->params as $i => $param) {
            if (!$param->is_optional && !$param->is_variadic) {
                $storage->required_param_count = $i + 1;
            }
        }

        $storage->cased_name = $reflection_function?->getName() ?? $function_id;

        return $storage;
    }

    private function setSignatureReturnType(
        FunctionLikeStorage $storage,
        ?ReflectionFunctionAbstract $reflection,
        string $id,
    ): void {
        $kind = InternalCallMapHandler::getReturnTypeKind($id);
        $storage->signature_return_type = InternalCallMapHandler::getSignatureReturnType($id);
        $storage->has_tentative_return_type = $kind === 'tentative';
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
        $storage->has_tentative_return_type = $tentative !== null;
    }

    public static function getPsalmTypeFromReflectionType(?ReflectionType $reflection_type = null): Union
    {
        if (!$reflection_type) {
            return Type::getMixed();
        }

        // as PHP writes it (?int, A|B, (A&B)|null), which Psalm parses
        return Type::parseString((string) $reflection_type);
    }

    private function registerInheritedMethods(
        string $fq_class_name,
        string $parent_class,
    ): void {
        $parent_storage = $this->storage_provider->get($parent_class);
        $storage = $this->storage_provider->get($fq_class_name);

        // register where they appear (can never be in a trait)
        foreach ($parent_storage->appearing_method_ids as $method_name => $appearing_method_id) {
            $storage->appearing_method_ids[$method_name] = $appearing_method_id;
        }

        // register where they're declared
        foreach ($parent_storage->inheritable_method_ids as $method_name => $declaring_method_id) {
            $storage->declaring_method_ids[$method_name] = $declaring_method_id;
            $storage->inheritable_method_ids[$method_name] = $declaring_method_id;

            $storage->overridden_method_ids[$method_name][$declaring_method_id->fq_class_name]
                = $declaring_method_id;
        }
    }

    /**
     * @param lowercase-string $fq_class_name
     * @param lowercase-string $parent_class
     */
    private function registerInheritedProperties(
        string $fq_class_name,
        string $parent_class,
    ): void {
        $parent_storage = $this->storage_provider->get($parent_class);
        $storage = $this->storage_provider->get($fq_class_name);

        // register where they appear (can never be in a trait)
        foreach ($parent_storage->appearing_property_ids as $property_name => $appearing_property_id) {
            if (!$parent_storage->is_trait
                && isset($parent_storage->properties[$property_name])
                && $parent_storage->properties[$property_name]->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
            ) {
                continue;
            }

            $storage->appearing_property_ids[$property_name] = $appearing_property_id;
        }

        // register where they're declared
        foreach ($parent_storage->declaring_property_ids as $property_name => $declaring_property_class) {
            if (!$parent_storage->is_trait
                && isset($parent_storage->properties[$property_name])
                && $parent_storage->properties[$property_name]->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
            ) {
                continue;
            }

            $storage->declaring_property_ids[$property_name] = strtolower($declaring_property_class);
        }

        // register where they're declared
        foreach ($parent_storage->inheritable_property_ids as $property_name => $inheritable_property_id) {
            if (!$parent_storage->is_trait
                && isset($parent_storage->properties[$property_name])
                && $parent_storage->properties[$property_name]->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
            ) {
                continue;
            }

            $storage->inheritable_property_ids[$property_name] = $inheritable_property_id;
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function hasFunction(string $function_id): bool
    {
        return isset(self::$builtin_functions[$function_id]);
    }

    /**
     * @psalm-external-mutation-free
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
     * @psalm-external-mutation-free
     */
    public function getFunctions(): array
    {
        return self::$builtin_functions;
    }

    /**
     * @psalm-external-mutation-free
     */
    public static function clearCache(): void
    {
        self::$builtin_functions = [];
    }
}
