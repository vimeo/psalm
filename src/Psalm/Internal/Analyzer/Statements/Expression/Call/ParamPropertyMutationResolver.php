<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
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
            return $storage->param_property_mutations;
        }

        $file_key = $statements_analyzer->getRootFilePath() . "\0" . $statements_analyzer->getFilePath();

        if (self::$resolved === null || self::$resolved_file !== $file_key) {
            /** @var WeakMap<FunctionLikeStorage, array<string, array<string, bool>>> */
            self::$resolved = new WeakMap();
            self::$resolved_file = $file_key;
        }

        /** @var WeakMap<FunctionLikeStorage, true> */
        $in_progress = new WeakMap();

        return self::resolve($statements_analyzer, $storage, self::$resolved, $in_progress);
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
        $passed_this = self::getParamPropertyMutations($statements_analyzer, $storage)['this'] ?? [];

        return $passed_this === []
            ? $storage->this_property_mutations
            : self::mergeWrites($storage->this_property_mutations ?? [], $passed_this);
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

        foreach ($storage->param_calls as [$var_name, $callee_id, $arg]) {
            if (!isset($storage->captured_vars[$var_name]) || !str_starts_with($callee_id, '$')) {
                continue;
            }

            [$receiver_name, $method_name] = explode('::', substr($callee_id, 1), 2) + [1 => ''];

            foreach ($storage->captured_vars as $captured_name => $_) {
                if (strtolower($captured_name) !== $receiver_name) {
                    continue;
                }

                foreach (self::getMethodStorages(
                    $statements_analyzer->getCodebase(),
                    $context->vars_in_scope['$' . $captured_name] ?? null,
                    $method_name,
                ) as $method_storage) {
                    /** @var WeakMap<FunctionLikeStorage, array<string, array<string, bool>>> */
                    $resolved = new WeakMap();
                    /** @var WeakMap<FunctionLikeStorage, true> */
                    $in_progress = new WeakMap();

                    $written = self::getWrittenByCall(
                        $statements_analyzer,
                        $method_storage,
                        $arg,
                        $resolved,
                        $in_progress,
                    );

                    foreach ($written as $name => $writes_property) {
                        $mutations[$var_name][$name] = $writes_property || ($mutations[$var_name][$name] ?? false);
                    }
                }
            }
        }

        return $mutations;
    }

    /**
     * @param WeakMap<FunctionLikeStorage, array<string, array<string, bool>>> $resolved
     * @param WeakMap<FunctionLikeStorage, true> $in_progress
     * @return array<string, array<string, bool>>
     */
    private static function resolve(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        WeakMap $resolved,
        WeakMap $in_progress,
    ): array {
        $memoized = $resolved[$storage] ?? null;

        if ($memoized !== null) {
            return $memoized;
        }

        // a call back into a function-like being resolved adds nothing it doesn't already write
        if (!$storage->param_calls || isset($in_progress[$storage])) {
            return $storage->param_property_mutations;
        }

        $in_progress[$storage] = true;
        $mutations = $storage->param_property_mutations;

        foreach ($storage->param_calls as [$param_name, $callee_id, $arg]) {
            foreach (self::getCalleeStorages($statements_analyzer, $storage, $callee_id) as $callee_storage) {
                $written = self::getWrittenByCall(
                    $statements_analyzer,
                    $callee_storage,
                    $arg,
                    $resolved,
                    $in_progress,
                );

                foreach ($written as $name => $writes_property) {
                    $mutations[$param_name][$name] = $writes_property || ($mutations[$param_name][$name] ?? false);
                }
            }
        }

        unset($in_progress[$storage]);

        return $resolved[$storage] = $mutations;
    }

    /**
     * What a call writes of the object passed as the argument at offset or name $arg, or of the object the method is
     * called on when $arg is null
     *
     * @param WeakMap<FunctionLikeStorage, array<string, array<string, bool>>> $resolved
     * @param WeakMap<FunctionLikeStorage, true> $in_progress
     * @return array<string, bool>
     */
    private static function getWrittenByCall(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $callee_storage,
        int|string|null $arg,
        WeakMap $resolved,
        WeakMap $in_progress,
    ): array {
        if ($arg === null) {
            if (!$callee_storage instanceof MethodStorage) {
                return [];
            }

            return self::mergeWrites(
                $callee_storage->this_property_mutations ?? [],
                self::resolve($statements_analyzer, $callee_storage, $resolved, $in_progress)['this'] ?? [],
            );
        }

        foreach ($callee_storage->params as $offset => $callee_param) {
            if (is_int($arg) ? $offset === $arg : $callee_param->name === $arg) {
                return $callee_param->is_variadic
                    ? []
                    : self::resolve(
                        $statements_analyzer,
                        $callee_storage,
                        $resolved,
                        $in_progress,
                    )[$callee_param->name] ?? [];
            }
        }

        return [];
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
        $codebase = $statements_analyzer->getCodebase();

        if (!str_starts_with($callee_id, '$')) {
            $callee_storage = GlobalAnalyzer::getCalleeStorage($codebase, $statements_analyzer, $callee_id);

            return $callee_storage === null ? [] : [$callee_storage];
        }

        // a method of a parameter: the method of each class the parameter may hold
        $parts = explode('::', substr($callee_id, 1), 2);

        if (!isset($parts[1])) {
            return [];
        }

        [$param_name, $method_name] = $parts;
        $param_type = null;

        foreach ($storage->params as $param) {
            if (strtolower($param->name) === $param_name) {
                $param_type = $param->type;
                break;
            }
        }

        return self::getMethodStorages($codebase, $param_type, $method_name);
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
