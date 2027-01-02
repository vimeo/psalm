<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\IncludedBodies;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\ImpureFunctionsList;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;
use WeakMap;

use function array_intersect_key;
use function array_pop;
use function count;
use function explode;
use function implode;
use function is_int;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * The properties of the objects its parameters hold that a function-like writes, itself or through the calls it
 * passes them to (see FunctionLikeStorage::$param_calls)
 *
 * @internal
 */
final class ParamPropertyMutationResolver
{
    /** Stands for what a builtin, or a function-like whose body is not known, writes of an object */
    public const UNKNOWN_PROPERTY = '{}';

    /** The most properties a path getHeldObjectMutations() gives has */
    private const MAX_HELD_OBJECT_PATH_DEPTH = 3;

    /**
     * Of the file being analyzed ($resolved_file): a function called by name resolves to the declaration that file
     * sees
     *
     * @var ?WeakMap<FunctionLikeStorage, array<string, array<string, bool>>>
     */
    private static ?WeakMap $resolved = null;

    private static ?string $resolved_file = null;

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$resolved = null;
        self::$resolved_file = null;
    }

    /**
     * By parameter name, the properties written: true when a property itself is assigned, false when only items or
     * properties of what it holds are
     *
     * @return array<string, array<string, bool>>
     */
    public static function getParamPropertyMutations(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
    ): array {
        if (!$storage->param_calls) {
            return self::getOwnParamPropertyMutations($statements_analyzer->codebase, $storage);
        }

        $file_key = IncludedBodies::getMemoKey($statements_analyzer);

        if (self::$resolved === null || self::$resolved_file !== $file_key) {
            /** @var WeakMap<FunctionLikeStorage, array<string, array<string, bool>>> */
            self::$resolved = new WeakMap();
            self::$resolved_file = $file_key;
        }

        return self::resolve($statements_analyzer, $storage, self::$resolved);
    }

    /**
     * The properties of `$this` a method writes, as MethodStorage::$this_property_mutations gives them, with those the
     * calls it passes `$this` to write; null when it records none
     *
     * @return ?array<string, bool>
     */
    public static function getThisPropertyMutations(
        StatementsAnalyzer $statements_analyzer,
        MethodStorage $storage,
    ): ?array {
        $passed_this = self::getThisPropertyMutationsOfCalls($statements_analyzer, $storage);

        return $passed_this === []
            ? $storage->this_property_mutations
            : self::mergeWrites($storage->this_property_mutations ?? [], $passed_this);
    }

    /**
     * Those of getThisPropertyMutations() that the calls the method passes `$this` or its properties to write
     *
     * @return array<string, bool>
     */
    public static function getThisPropertyMutationsOfCalls(
        StatementsAnalyzer $statements_analyzer,
        MethodStorage $storage,
    ): array {
        return self::getParamPropertyMutations($statements_analyzer, $storage)['this'] ?? [];
    }

    /**
     * The static properties a function-like writes, as its storage gives them, with those the calls it passes them
     * to write
     *
     * @return array<string, bool>
     */
    public static function getStaticPropertyMutations(
        StatementsAnalyzer $statements_analyzer,
        MethodStorage|FunctionStorage $storage,
    ): array {
        return self::mergeWrites(
            $storage->static_property_mutations ?? [],
            self::getParamPropertyMutations($statements_analyzer, $storage)['::'] ?? [],
        );
    }

    /**
     * The properties of the objects held by the variables a closure captures that its body writes, by variable name,
     * as getParamPropertyMutations() gives them. The class of a captured variable is only known where the closure is
     * called, so the methods called on one are those of what it holds there.
     *
     * @return array<string, array<string, bool>>
     */
    public static function getCapturedPropertyMutations(
        StatementsAnalyzer $statements_analyzer,
        FunctionStorage $storage,
        Context $context,
    ): array {
        $mutations = array_intersect_key(
            self::getParamPropertyMutations($statements_analyzer, $storage),
            $storage->captured_vars,
        );

        $codebase = $statements_analyzer->codebase;

        foreach ($storage->param_calls as [$var_name, $callee_id, $arg, $property]) {
            if (!isset($storage->captured_vars[$var_name]) || !str_starts_with($callee_id, '$')) {
                continue;
            }

            [$receiver_name, $method_name] = explode('::', substr($callee_id, 1), 2) + [1 => ''];

            foreach ($storage->captured_vars as $captured_name => $_) {
                if (strtolower($captured_name) !== $receiver_name) {
                    continue;
                }

                foreach (self::getMethodStorages(
                    $codebase,
                    $context->vars_in_scope['$' . $captured_name] ?? null,
                    $method_name,
                ) as $method_storage) {
                    /** @var WeakMap<FunctionLikeStorage, array<string, array<string, bool>>> */
                    $resolved = new WeakMap();
                    $param_name = self::getParamName($method_storage, $arg);

                    $written = match (true) {
                        $property !== null => self::getPassedPropertyMutations($method_storage, $arg, $property),
                        $arg === null => self::getReceiverPropertyMutations($statements_analyzer, $method_storage),
                        $param_name === null => [],
                        default => self::resolve($statements_analyzer, $method_storage, $resolved)[$param_name] ?? [],
                    };

                    foreach ($written as $name => $writes_property) {
                        $mutations[$var_name][$name] = $writes_property || ($mutations[$var_name][$name] ?? false);
                    }
                }
            }
        }

        return $mutations;
    }

    /**
     * The properties a method writes of the object it is called on, as getThisPropertyMutations() gives them: any of
     * them where its body is not known and it may write them
     *
     * @return array<string, bool>
     */
    public static function getReceiverPropertyMutations(
        StatementsAnalyzer $statements_analyzer,
        MethodStorage $storage,
    ): array {
        return self::writesUnknownProperty($statements_analyzer->codebase, $storage)
            ? [self::UNKNOWN_PROPERTY => true]
            : self::getThisPropertyMutations($statements_analyzer, $storage) ?? [];
    }

    /**
     * Whether the function is a builtin that changes the objects it is given, as `date_add()`. One that may do
     * anything, as `call_user_func()` through its callable, isn't known to change them.
     *
     * @psalm-capabilities read-globals|write-globals
     */
    public static function isBuiltinWritingItsArguments(string $function_id): bool
    {
        $capabilities = ImpureFunctionsList::getCapabilities($function_id);

        return $capabilities !== Capabilities::ALL && ($capabilities & Capabilities::WRITE_PROPS) !== 0;
    }

    private static function writesUnknownProperty(Codebase $codebase, MethodStorage $storage): bool
    {
        return ($storage->builtin || self::hasUnknownBody($codebase, $storage))
            && !$storage->is_static
            && ($storage->capabilities & Capabilities::WRITE_THIS_PROPS) !== 0;
    }

    /**
     * The properties of the objects its parameters hold that the body of a function-like writes itself, by parameter
     * name: any of them where its body is not known and it may write properties
     *
     * @return array<string, array<string, bool>>
     */
    private static function getOwnParamPropertyMutations(Codebase $codebase, FunctionLikeStorage $storage): array
    {
        if (($storage->capabilities & Capabilities::WRITE_PROPS) === 0 || !self::hasUnknownBody($codebase, $storage)) {
            return $storage->param_property_mutations;
        }

        $mutations = $storage->param_property_mutations;

        foreach ($storage->params as $param) {
            $mutations[$param->name][self::UNKNOWN_PROPERTY] = true;
        }

        return $mutations;
    }

    /**
     * Whether what the function-like writes is not recorded from its body: it has none, as a method of an interface, or
     * Psalm doesn't scan it, as the body of a method in a file it doesn't analyze, or of a stub, which is not what runs
     */
    private static function hasUnknownBody(Codebase $codebase, FunctionLikeStorage $storage): bool
    {
        if ($storage instanceof MethodStorage
            && ($storage->abstract
                || $storage->stubbed
                || ($storage->defining_fqcln !== null
                    && $codebase->classlike_storage_provider->has($storage->defining_fqcln)
                    && $codebase->classlike_storage_provider->get($storage->defining_fqcln)->is_interface))
        ) {
            return true;
        }

        $file_path = $storage->location?->file_path;

        return $file_path !== null
            && $codebase->file_storage_provider->has($file_path)
            && !$codebase->file_storage_provider->get($file_path)->deep_scan;
    }

    /**
     * @param WeakMap<FunctionLikeStorage, array<string, array<string, bool>>> $resolved
     * @return array<string, array<string, bool>>
     */
    private static function resolve(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        WeakMap $resolved,
    ): array {
        $memoized = $resolved[$storage] ?? null;

        if ($memoized !== null) {
            return $memoized;
        }

        if (!$storage->param_calls) {
            return self::getOwnParamPropertyMutations($statements_analyzer->codebase, $storage);
        }

        /** @var WeakMap<FunctionLikeStorage, array<string, array<string, bool>>> */
        $found = new WeakMap();

        // calls may go back into a function-like being resolved: every one reached is resolved again with what
        // was found for the others, until nothing is added
        do {
            $changed = false;
            /** @var WeakMap<FunctionLikeStorage, true> */
            $visited = new WeakMap();
            $mutations = self::resolveOnce($statements_analyzer, $storage, $resolved, $found, $visited, $changed);
        } while ($changed);

        foreach ($found as $found_storage => $found_mutations) {
            $resolved[$found_storage] = $found_mutations;
        }

        return $mutations;
    }

    /**
     * @param WeakMap<FunctionLikeStorage, array<string, array<string, bool>>> $resolved
     * @param WeakMap<FunctionLikeStorage, array<string, array<string, bool>>> $found what the passes found so far
     * @param WeakMap<FunctionLikeStorage, true> $visited in this pass
     * @return array<string, array<string, bool>>
     */
    private static function resolveOnce(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        WeakMap $resolved,
        WeakMap $found,
        WeakMap $visited,
        bool &$changed,
    ): array {
        $memoized = $resolved[$storage] ?? null;

        if ($memoized !== null) {
            return $memoized;
        }

        if (!$storage->param_calls) {
            return self::getOwnParamPropertyMutations($statements_analyzer->codebase, $storage);
        }

        $found_before = $found[$storage]
            ?? self::getOwnParamPropertyMutations($statements_analyzer->codebase, $storage);

        if (isset($visited[$storage])) {
            return $found_before;
        }

        $visited[$storage] = true;
        $mutations = $found_before;

        foreach ($storage->param_calls as [$param_name, $callee_id, $arg, $property]) {
            if ($arg !== null && $property === null && self::isBuiltinWritingItsArguments($callee_id)) {
                $mutations[$param_name][self::UNKNOWN_PROPERTY] = true;
                continue;
            }

            foreach (self::getCalleeStorages($statements_analyzer, $storage, $callee_id) as $callee_storage) {
                $callee_param_name = self::getParamName($callee_storage, $arg);

                $written = match (true) {
                    $arg === null && $property !== null => $callee_storage instanceof MethodStorage
                        ? self::getHeldObjectMutations(
                            $property[0],
                            self::writesUnknownProperty($statements_analyzer->codebase, $callee_storage)
                                ? [self::UNKNOWN_PROPERTY => true]
                                : self::mergeWrites(
                                    $callee_storage->this_property_mutations ?? [],
                                    self::resolveOnce(
                                        $statements_analyzer,
                                        $callee_storage,
                                        $resolved,
                                        $found,
                                        $visited,
                                        $changed,
                                    )['this'] ?? [],
                                ),
                            $callee_storage->this_property_item_mutations,
                        )
                        : [],
                    $property !== null => self::getPassedPropertyMutations($callee_storage, $arg, $property),
                    $arg === null => $callee_storage instanceof MethodStorage
                        ? self::mergeWrites(
                            self::writesUnknownProperty($statements_analyzer->codebase, $callee_storage)
                                ? [self::UNKNOWN_PROPERTY => true]
                                : $callee_storage->this_property_mutations ?? [],
                            self::resolveOnce(
                                $statements_analyzer,
                                $callee_storage,
                                $resolved,
                                $found,
                                $visited,
                                $changed,
                            )['this'] ?? [],
                        )
                        : [],
                    $callee_param_name === null => [],
                    default => self::resolveOnce(
                        $statements_analyzer,
                        $callee_storage,
                        $resolved,
                        $found,
                        $visited,
                        $changed,
                    )[$callee_param_name] ?? [],
                };

                foreach ($written as $name => $writes_property) {
                    $mutations[$param_name][$name] = $writes_property || ($mutations[$param_name][$name] ?? false);
                }
            }
        }

        /** @psalm-suppress LooseEqualityComparison the same writes, in any order */
        if ($mutations != $found_before) {
            $changed = true;
        }

        return $found[$storage] = $mutations;
    }

    /**
     * Whether a call writes the variable given as the argument at offset or name $arg: false when it only writes items
     * of the array the variable holds, null when it takes it by value
     *
     * @param array<int, FunctionLikeParameter> $params
     * @psalm-mutation-free
     */
    public static function writesArgumentByReference(array $params, int|string $arg): ?bool
    {
        foreach ($params as $offset => $param) {
            if ($arg === $offset || $arg === $param->name || $param->is_variadic) {
                return $param->by_ref
                    ? !$param->type?->isArray() || ($param->out_type !== null && !$param->out_type->isArray())
                    : null;
            }
        }

        return null;
    }

    /**
     * What a call writes of the property given to it as argument $arg (see FunctionLikeStorage::$param_calls)
     *
     * @param array{string, bool} $property
     * @return array<string, bool>
     * @psalm-mutation-free
     */
    private static function getPassedPropertyMutations(
        FunctionLikeStorage $callee_storage,
        int|string|null $arg,
        array $property,
    ): array {
        $writes_variable = $arg === null ? null : self::writesArgumentByReference($callee_storage->params, $arg);

        return $writes_variable === null ? [] : [$property[0] => $writes_variable && $property[1]];
    }

    /**
     * What a method called on the object the property $property holds writes, as paths under that property: the
     * properties of its `$this` it writes, and the items or properties of what those hold
     *
     * @param array<string, bool> $this_mutations
     * @param array<string, array<string, bool>> $item_mutations
     * @return array<string, bool>
     * @psalm-pure
     */
    private static function getHeldObjectMutations(
        string $property,
        array $this_mutations,
        array $item_mutations,
    ): array {
        if (isset($this_mutations[self::UNKNOWN_PROPERTY])) {
            return [$property => false];
        }

        $paths = [];

        foreach ($this_mutations as $name => $writes_property) {
            if ($writes_property || !isset($item_mutations[$name])) {
                $paths[] = [$property . '->' . $name, $writes_property];

                continue;
            }

            foreach ($item_mutations[$name] as $sub_path => $writes_last) {
                $paths[] = $sub_path === ''
                    ? [$property . '->' . $name, false]
                    : [$property . '->' . $name . '->' . $sub_path, $writes_last];
            }
        }

        $written = [];

        foreach ($paths as [$path, $writes_last]) {
            // a method of the held object may call one of an object it holds in turn, of the same class in a linked
            // list: a longer path is cut to the properties that hold what it leads to, so the resolution ends
            $segments = explode('->', $path, self::MAX_HELD_OBJECT_PATH_DEPTH + 1);

            if (count($segments) > self::MAX_HELD_OBJECT_PATH_DEPTH) {
                array_pop($segments);
                $path = implode('->', $segments);
                $writes_last = false;
            }

            $written[$path] = $writes_last || ($written[$path] ?? false);
        }

        return $written;
    }

    /**
     * The parameter that takes the argument at offset or name $arg, unless it is variadic
     *
     * @psalm-mutation-free
     */
    private static function getParamName(FunctionLikeStorage $callee_storage, int|string|null $arg): ?string
    {
        if ($arg === null) {
            return null;
        }

        foreach ($callee_storage->params as $offset => $callee_param) {
            if (is_int($arg) ? $offset === $arg : $callee_param->name === $arg) {
                return $callee_param->is_variadic ? null : $callee_param->name;
            }
        }

        return null;
    }

    /**
     * @param array<string, bool> $written
     * @param array<string, bool> $more
     * @return array<string, bool>
     * @psalm-pure
     */
    private static function mergeWrites(array $written, array $more): array
    {
        foreach ($more as $name => $writes_property) {
            $written[$name] = $writes_property || ($written[$name] ?? false);
        }

        return $written;
    }

    /**
     * @param lowercase-string $callee_id
     * @return list<FunctionLikeStorage>
     */
    private static function getCalleeStorages(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        string $callee_id,
    ): array {
        $codebase = $statements_analyzer->codebase;

        if (!str_starts_with($callee_id, '$')) {
            $callee_storage = GlobalAnalyzer::getCalleeStorage($codebase, $statements_analyzer, $callee_id);

            return $callee_storage === null ? [] : [$callee_storage];
        }

        // a method of a parameter or of a property of `$this`: the method of each class it may hold
        $parts = explode('::', substr($callee_id, 1), 2);

        if (!isset($parts[1])) {
            return [];
        }

        [$param_name, $method_name] = $parts;
        $param_type = null;

        if (str_starts_with($param_name, 'this->')) {
            return self::getMethodStorages(
                $codebase,
                $storage instanceof MethodStorage
                    ? self::getPropertyType($codebase, $storage, substr($param_name, 6))
                    : null,
                $method_name,
            );
        }

        foreach ($storage->params as $param) {
            if (strtolower($param->name) === $param_name) {
                $param_type = $param->type;
                break;
            }
        }

        return self::getMethodStorages($codebase, $param_type, $method_name);
    }

    /**
     * The declared type of a property of the class of a method, by its name in any case
     *
     * @psalm-capabilities read-props
     */
    private static function getPropertyType(Codebase $codebase, MethodStorage $storage, string $property_name): ?Union
    {
        if ($storage->defining_fqcln === null
            || !$codebase->classlike_storage_provider->has($storage->defining_fqcln)
        ) {
            return null;
        }

        $class_storage = $codebase->classlike_storage_provider->get($storage->defining_fqcln);

        foreach ($class_storage->declaring_property_ids as $name => $declaring_class) {
            if (strtolower($name) !== $property_name || !$codebase->classlike_storage_provider->has($declaring_class)) {
                continue;
            }

            return $codebase->classlike_storage_provider->get($declaring_class)->properties[$name]->type ?? null;
        }

        return null;
    }

    /**
     * The method of each class a variable of type $type may hold
     *
     * @return list<MethodStorage>
     * @psalm-capabilities read-props
     */
    private static function getMethodStorages(Codebase $codebase, ?Union $type, string $method_name): array
    {
        $method_storages = [];

        foreach ($type?->getAtomicTypes() ?? [] as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject
                || !$codebase->classlike_storage_provider->has($atomic_type->value)
            ) {
                continue;
            }

            $declaring_method_id = $codebase->methods->getDeclaringMethodId(
                new MethodIdentifier($atomic_type->value, strtolower($method_name)),
            );

            if ($declaring_method_id !== null) {
                $method_storages[] = $codebase->methods->getStorage($declaring_method_id);
            }
        }

        return $method_storages;
    }
}
