<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\IncludedBodies;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\ImpureFunctionsList;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;
use WeakMap;

use function array_intersect_key;
use function explode;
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

    /**
     * Of the file being analyzed ($resolved_file): a function called by name resolves to the declaration that file
     * sees
     *
     * By the class of getReceiverKey()
     *
     * @var ?WeakMap<FunctionLikeStorage, array<string, array<string, array<string, bool>>>>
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
     * @param ?string $receiver_class the class a method is called on, whose overrides may be passed the parameters
     * @return array<string, array<string, bool>>
     */
    public static function getParamPropertyMutations(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        ?string $receiver_class = null,
    ): array {
        if (!$storage->param_calls) {
            return self::getOwnParamPropertyMutations($statements_analyzer->codebase, $storage);
        }

        $file_key = IncludedBodies::getMemoKey($statements_analyzer);

        if (self::$resolved === null || self::$resolved_file !== $file_key) {
            /** @var WeakMap<FunctionLikeStorage, array<string, array<string, array<string, bool>>>> */
            self::$resolved = new WeakMap();
            self::$resolved_file = $file_key;
        }

        return self::resolve(
            $statements_analyzer,
            $storage,
            self::getReceiverKey($statements_analyzer->codebase, $storage, $receiver_class),
            self::$resolved,
        );
    }

    /**
     * The properties of `$this` a method writes, as MethodStorage::$this_property_mutations gives them, with those the
     * calls it passes `$this` to write, and those the overrides of the class it is called on write; null when it
     * records none
     *
     * @return ?array<string, bool>
     */
    public static function getThisPropertyMutations(
        StatementsAnalyzer $statements_analyzer,
        MethodStorage $storage,
        ?ClassLikeStorage $receiver_storage = null,
    ): ?array {
        $mutations = $storage->this_property_mutations;
        $more = self::getParamPropertyMutations(
            $statements_analyzer,
            $storage,
            $receiver_storage?->name,
        )['this'] ?? [];

        if ($receiver_storage !== null) {
            $more = self::mergeWrites(
                $more,
                self::getThisPropertyMutationsOfOverrides($statements_analyzer, $storage, $receiver_storage),
            );
        }

        return $more === [] ? $mutations : self::mergeWrites($mutations ?? [], $more);
    }

    /**
     * Those of getThisPropertyMutations() that the overrides of the class the method is called on write (see
     * CalledOverridesResolver)
     *
     * @return array<string, bool>
     */
    public static function getThisPropertyMutationsOfOverrides(
        StatementsAnalyzer $statements_analyzer,
        MethodStorage $storage,
        ClassLikeStorage $receiver_storage,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $mutations = [];

        foreach (CalledOverridesResolver::getOverrides(
            $codebase,
            $storage,
            $receiver_storage->name,
        ) as $method_name => $override) {
            $mutations = self::mergeWrites($mutations, self::withoutPrivatePropertiesOfAncestor(
                $codebase,
                self::getThisPropertyMutations($statements_analyzer, $override) ?? [],
                $method_name,
                $receiver_storage,
            ));
        }

        return $mutations;
    }

    /**
     * Those of getThisPropertyMutations() that the calls the method passes `$this` or its properties to write
     *
     * @return array<string, bool>
     */
    public static function getThisPropertyMutationsOfCalls(
        StatementsAnalyzer $statements_analyzer,
        MethodStorage $storage,
        ClassLikeStorage $receiver_storage,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $mutations = self::getParamPropertyMutations(
            $statements_analyzer,
            $storage,
            $receiver_storage->name,
        )['this'] ?? [];

        foreach (CalledOverridesResolver::getOverrides(
            $codebase,
            $storage,
            $receiver_storage->name,
        ) as $method_name => $override) {
            $mutations = self::mergeWrites($mutations, self::withoutPrivatePropertiesOfAncestor(
                $codebase,
                self::getParamPropertyMutations($statements_analyzer, $override)['this'] ?? [],
                $method_name,
                $receiver_storage,
            ));
        }

        return $mutations;
    }

    /**
     * What a method writes of what the properties of `$this` hold, as MethodStorage::$this_property_item_mutations
     * gives it, with what the overrides of the class it is called on write
     *
     * @return array<string, array<string, bool>>
     */
    public static function getThisPropertyItemMutations(
        Codebase $codebase,
        MethodStorage $storage,
        ClassLikeStorage $receiver_storage,
    ): array {
        $mutations = $storage->this_property_item_mutations;

        foreach (CalledOverridesResolver::getOverrides(
            $codebase,
            $storage,
            $receiver_storage->name,
        ) as $method_name => $override) {
            foreach (self::withoutPrivatePropertiesOfAncestor(
                $codebase,
                $override->this_property_item_mutations,
                $method_name,
                $receiver_storage,
            ) as $name => $item_mutations) {
                $mutations[$name] = self::mergeWrites($mutations[$name] ?? [], $item_mutations);
            }
        }

        return $mutations;
    }

    /**
     * The writes of a method the receiver inherits, without those of private properties the receiver doesn't see: it
     * may have others of the same names
     *
     * @template T
     * @param array<string, T> $mutations by property, or path of properties
     * @param lowercase-string $method_name
     * @return array<string, T>
     * @psalm-capabilities read-props
     */
    private static function withoutPrivatePropertiesOfAncestor(
        Codebase $codebase,
        array $mutations,
        string $method_name,
        ClassLikeStorage $receiver_storage,
    ): array {
        $appearing_class = $receiver_storage->appearing_method_ids[$method_name]->fq_class_name
            ?? $receiver_storage->name;

        if ($appearing_class === $receiver_storage->name) {
            return $mutations;
        }

        $appearing_storage = $codebase->classlike_storage_provider->get($appearing_class);

        foreach ($mutations as $path => $_) {
            if (MethodCallPurityAnalyzer::isPrivateToAncestor(
                $codebase,
                $appearing_storage,
                $receiver_storage,
                explode('->', $path, 2)[0],
            )) {
                unset($mutations[$path]);
            }
        }

        return $mutations;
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
            if (!isset($storage->captured_vars[$var_name])) {
                continue;
            }

            if (!str_starts_with($callee_id, '$')) {
                // `parent::method()` runs on `$this`
                if ($var_name !== 'this' || $arg !== null || $context->self === null) {
                    continue;
                }

                $callee_storage = GlobalAnalyzer::getCalleeStorage($codebase, $statements_analyzer, $callee_id);

                if ($callee_storage instanceof MethodStorage) {
                    $mutations['this'] = self::mergeWrites(
                        $mutations['this'] ?? [],
                        self::getThisPropertyMutationsOfOverrides(
                            $statements_analyzer,
                            $callee_storage,
                            $codebase->classlike_storage_provider->get($context->self),
                        ),
                    );
                }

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
                    $arg === null,
                ) as [$method_storage, $receiver_class, $override_name]) {
                    /** @var WeakMap<FunctionLikeStorage, array<string, array<string, array<string, bool>>>> */
                    $resolved = new WeakMap();
                    $param_name = self::getParamName($method_storage, $arg);

                    $written = match (true) {
                        $property !== null => self::getPassedPropertyMutations($method_storage, $arg, $property),
                        $arg === null => self::getReceiverPropertyMutations($statements_analyzer, $method_storage),
                        $param_name === null => [],
                        default => self::resolve(
                            $statements_analyzer,
                            $method_storage,
                            self::getReceiverKey($codebase, $method_storage, $receiver_class),
                            $resolved,
                        )[$param_name] ?? [],
                    };

                    if ($override_name !== null) {
                        $written = self::withoutPrivatePropertiesOfAncestor(
                            $codebase,
                            $written,
                            $override_name,
                            $codebase->classlike_storage_provider->get($receiver_class),
                        );
                    }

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
        ?ClassLikeStorage $receiver_storage = null,
    ): array {
        return self::writesUnknownProperty($statements_analyzer->codebase, $storage)
            ? [self::UNKNOWN_PROPERTY => true]
            : self::getThisPropertyMutations($statements_analyzer, $storage, $receiver_storage) ?? [];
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
     * The class a method is called on if it has overrides of what the method calls, which changes what it writes. Empty
     * otherwise.
     */
    private static function getReceiverKey(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        ?string $receiver_class,
    ): string {
        return $receiver_class !== null
            && $receiver_class !== ''
            && $storage instanceof MethodStorage
            && CalledOverridesResolver::getOverrides($codebase, $storage, $receiver_class) !== []
                ? strtolower($receiver_class)
                : '';
    }

    /**
     * @param WeakMap<FunctionLikeStorage, array<string, array<string, array<string, bool>>>> $resolved
     * @return array<string, array<string, bool>>
     */
    private static function resolve(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        string $receiver_key,
        WeakMap $resolved,
    ): array {
        $memoized = $resolved[$storage][$receiver_key] ?? null;

        if ($memoized !== null) {
            return $memoized;
        }

        if (!$storage->param_calls) {
            return self::getOwnParamPropertyMutations($statements_analyzer->codebase, $storage);
        }

        /** @var WeakMap<FunctionLikeStorage, array<string, array<string, array<string, bool>>>> */
        $found = new WeakMap();

        // calls may go back into a function-like being resolved: every one reached is resolved again with what
        // was found for the others, until nothing is added
        do {
            $changed = false;
            /** @var WeakMap<FunctionLikeStorage, array<string, true>> */
            $visited = new WeakMap();
            $mutations = self::resolveOnce(
                $statements_analyzer,
                $storage,
                $receiver_key,
                $resolved,
                $found,
                $visited,
                $changed,
            );
        } while ($changed);

        foreach ($found as $found_storage => $found_mutations) {
            $resolved[$found_storage] = $found_mutations + ($resolved[$found_storage] ?? []);
        }

        return $mutations;
    }

    /**
     * @param WeakMap<FunctionLikeStorage, array<string, array<string, array<string, bool>>>> $resolved
     * @param WeakMap<FunctionLikeStorage, array<string, array<string, array<string, bool>>>> $found
     * @param WeakMap<FunctionLikeStorage, array<string, true>> $visited in this pass
     * @return array<string, array<string, bool>>
     */
    private static function resolveOnce(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        string $receiver_key,
        WeakMap $resolved,
        WeakMap $found,
        WeakMap $visited,
        bool &$changed,
    ): array {
        $memoized = $resolved[$storage][$receiver_key] ?? null;

        if ($memoized !== null) {
            return $memoized;
        }

        if (!$storage->param_calls) {
            return self::getOwnParamPropertyMutations($statements_analyzer->codebase, $storage);
        }

        $found_before = $found[$storage][$receiver_key]
            ?? self::getOwnParamPropertyMutations($statements_analyzer->codebase, $storage);

        if (isset($visited[$storage][$receiver_key])) {
            return $found_before;
        }

        $visited[$storage] = [$receiver_key => true] + ($visited[$storage] ?? []);
        $mutations = $found_before;

        foreach ($storage->param_calls as [$param_name, $callee_id, $arg, $property]) {
            if ($arg !== null && $property === null && self::isBuiltinWritingItsArguments($callee_id)) {
                $mutations[$param_name][self::UNKNOWN_PROPERTY] = true;
                continue;
            }

            foreach (self::getCalleeStorages(
                $statements_analyzer,
                $storage,
                $callee_id,
                $arg === null,
                $receiver_key,
            ) as [$callee_storage, $callee_receiver_class, $override_name]) {
                $callee_receiver_key = self::getReceiverKey(
                    $statements_analyzer->codebase,
                    $callee_storage,
                    $callee_receiver_class,
                );
                $callee_param_name = self::getParamName($callee_storage, $arg);

                $written = match (true) {
                    $property !== null => self::getPassedPropertyMutations($callee_storage, $arg, $property),
                    $arg === null => $callee_storage instanceof MethodStorage
                        ? self::mergeWrites(
                            self::writesUnknownProperty($statements_analyzer->codebase, $callee_storage)
                                ? [self::UNKNOWN_PROPERTY => true]
                                : $callee_storage->this_property_mutations ?? [],
                            self::resolveOnce(
                                $statements_analyzer,
                                $callee_storage,
                                $callee_receiver_key,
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
                        $callee_receiver_key,
                        $resolved,
                        $found,
                        $visited,
                        $changed,
                    )[$callee_param_name] ?? [],
                };

                // the properties of another argument are not those of the receiver
                if ($override_name !== null && ($arg === null || $param_name === 'this')) {
                    $written = self::withoutPrivatePropertiesOfAncestor(
                        $statements_analyzer->codebase,
                        $written,
                        $override_name,
                        $statements_analyzer->codebase->classlike_storage_provider->get($callee_receiver_class),
                    );
                }

                foreach ($written as $name => $writes_property) {
                    $mutations[$param_name][$name] = $writes_property || ($mutations[$param_name][$name] ?? false);
                }
            }
        }

        /** @psalm-suppress LooseEqualityComparison the same writes, in any order */
        if ($mutations != $found_before) {
            $changed = true;
        }

        $found[$storage] = [$receiver_key => $mutations] + ($found[$storage] ?? []);

        return $mutations;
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
     * The function-likes a call runs, as getMethodStorages() gives them
     *
     * @param lowercase-string $callee_id
     * @param bool $is_receiver whether the variable is the object the method is called on, not one of its arguments
     * @param string $receiver_key that of $storage
     * @return list<array{FunctionLikeStorage, string, ?lowercase-string}>
     */
    private static function getCalleeStorages(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        string $callee_id,
        bool $is_receiver,
        string $receiver_key,
    ): array {
        $codebase = $statements_analyzer->codebase;

        if (!str_starts_with($callee_id, '$')) {
            $callee_storage = GlobalAnalyzer::getCalleeStorage($codebase, $statements_analyzer, $callee_id);

            $run_storage = $receiver_key !== '' && $storage instanceof MethodStorage
                ? CalledOverridesResolver::getRunStorage($codebase, $storage, $callee_id, $receiver_key)
                : null;

            // a call of another object, or of a function
            if ($run_storage === null) {
                return $callee_storage === null ? [] : [[$callee_storage, '', null]];
            }

            $callee_storages = $callee_storage === null ? [] : [[$callee_storage, $receiver_key, null]];

            // what it writes of `$this` is in getThisPropertyMutationsOfOverrides()
            if (!$is_receiver && $run_storage !== $callee_storage) {
                $callee_storages[] = [$run_storage, $receiver_key, explode('::', $callee_id, 2)[1] ?? null];
            }

            return $callee_storages;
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
                $is_receiver,
            );
        }

        foreach ($storage->params as $param) {
            if (strtolower($param->name) === $param_name) {
                $param_type = $param->type;
                break;
            }
        }

        return self::getMethodStorages($codebase, $param_type, $method_name, $is_receiver);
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
     * The method of each class a variable of type $type may hold, with the class, and, for what is written of the
     * object itself, the overrides of the class that run instead of what the method calls, with their names
     *
     * @return list<array{MethodStorage, string, ?lowercase-string}>
     */
    private static function getMethodStorages(
        Codebase $codebase,
        ?Union $type,
        string $method_name,
        bool $is_receiver,
    ): array {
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
                $method_storage = $codebase->methods->getStorage($declaring_method_id);
                $method_storages[] = [$method_storage, $atomic_type->value, null];

                if ($is_receiver) {
                    foreach (CalledOverridesResolver::getOverrides(
                        $codebase,
                        $method_storage,
                        $atomic_type->value,
                    ) as $override_name => $override) {
                        $method_storages[] = [$override, $atomic_type->value, $override_name];
                    }
                }
            }
        }

        return $method_storages;
    }
}
