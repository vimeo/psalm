<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\IncludedBodies;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CalledOverridesResolver;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\ReferenceConstraint;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\ImpureGlobalVariable;
use Psalm\Issue\InvalidGlobal;
use Psalm\Issue\InvalidScope;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Union;
use WeakMap;

use function array_intersect_key;
use function array_map;
use function array_pop;
use function explode;
use function in_array;
use function is_string;
use function substr;

/**
 * @internal
 */
final class GlobalAnalyzer
{
    /**
     * The builtin functions that run handlers registered by an earlier call, as those of xml_set_element_handler(),
     * which the call does not name: they may write any global
     */
    public const FUNCTIONS_RUNNING_HANDLERS = [
        'xml_parse' => true,
        'xml_parse_into_struct' => true,
    ];

    /**
     * Of the file being analyzed ($globals_written_by_file): a function called by name resolves to the declaration
     * that file sees
     *
     * @see getGlobalsWrittenBy()
     * @var ?WeakMap<FunctionLikeStorage, array<string, bool>>
     */
    private static ?WeakMap $globals_written_by = null;

    /**
     * The function-likes each function-like calls by name, transitively
     *
     * @see getFunctionLikesCalledBy()
     * @var ?WeakMap<FunctionLikeStorage, array<lowercase-string, FunctionLikeStorage>>
     */
    private static ?WeakMap $function_likes_called_by = null;

    /**
     * The root and checked file paths of the function-like caches
     */
    private static ?string $function_likes_file = null;

    /**
     * The root and checked file paths of $globals_written_by
     */
    private static ?string $globals_written_by_file = null;

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$globals_written_by = null;
        self::$globals_written_by_file = null;
        self::$function_likes_called_by = null;
        self::$function_likes_file = null;
    }

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Global_ $stmt,
        Context $context,
        ?Context $global_context,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $source = $statements_analyzer->getSource();
        $function_storage = $source instanceof FunctionLikeAnalyzer
            ? $source->getFunctionLikeStorage($statements_analyzer)
            : null;

        // a file documenting its `$this` (`@var Foo $this`) is a template included from a method
        if ($function_storage === null
            && !$context->collect_initializations
            && !$global_context
            && !isset($context->vars_in_scope['$this'])
        ) {
            IssueBuffer::maybeAdd(
                new InvalidGlobal(
                    'Cannot use global scope here (unless this file is included from a non-global scope)',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $source->getSuppressedIssues(),
            );
        }

        // binding a global reads global state; writing through it is charged at the write
        $statements_analyzer->signalMutation(
            Capabilities::READ_GLOBALS,
            $context,
            'global variable',
            ImpureGlobalVariable::class,
            $stmt,
        );

        $var_types = AssignmentAnalyzer::getDeclaredVarTypes($statements_analyzer, $stmt, $context);

        foreach ($stmt->vars as $var) {
            if (!$var instanceof PhpParser\Node\Expr\Variable) {
                continue;
            }

            if (!is_string($var->name)) {
                // PHP reads the name to know which global to bind
                $was_inside_general_use = $context->inside_general_use;
                $context->inside_general_use = true;
                ExpressionAnalyzer::analyze($statements_analyzer, $var->name, $context);
                $context->inside_general_use = $was_inside_general_use;

                continue;
            }

            $var_name = $var->name;
            $var_id = '$' . $var_name;

            if ($var_id === '$this' && IssueBuffer::acceptsOrRecords(
                new InvalidScope(
                    'Cannot use ' . $var_id . ' as global variable',
                    new CodeLocation($statements_analyzer, $var),
                ),
                $statements_analyzer->getSuppressedIssues(),
            )) {
                continue;
            }

            if ($codebase->store_node_types) {
                $codebase->analyzer->addNodeReference(
                    $statements_analyzer->getFilePath(),
                    $var,
                    $var_id,
                );
            }

            $comment_type = $var_types[$var_id] ?? null;

            $declared_type = $comment_type
                ?? self::getDeclaredType($statements_analyzer, $context, $function_storage, $var_id);

            // at file scope, the variable already is the global
            $held_type = $declared_type ?? ($context->is_global
                ? self::getTypeHeldInFileScope($codebase, $context, $var_id)
                : IncludedBodies::ask(
                    'global ' . $var_id,
                    $global_context,
                    static fn(?Context $includer): Union => self::getTypeFoundByFunctions(
                        $codebase,
                        $includer,
                        $var_id,
                    ),
                ));

            if (!$context->is_global) {
                AssignmentAnalyzer::releaseVariable(
                    $statements_analyzer,
                    $context,
                    $var_id,
                    // it may already be the global, whose items and properties are still known
                    isset($context->bound_globals[$var_id]) ? null : $held_type,
                );
            }

            if ($comment_type) {
                $context->byref_constraints[$var_id] = new ReferenceConstraint(
                    $comment_type,
                    declared_type: $comment_type,
                );
            }

            $assignment_node = DataFlowNode::getForAssignment(
                $var_id,
                new CodeLocation($statements_analyzer, $var),
            );
            $context->vars_in_scope[$var_id] = $held_type->setProperties([
                'parent_nodes' => [$assignment_node->id => $assignment_node],
                'from_global_state' => true,
                'by_ref' => false,
            ]);
            $context->vars_possibly_in_scope[$var_id] = true;

            if ($taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()) {
                $taint_flow_graph->addNode($assignment_node);

                foreach (self::getGlobalReadNodes($taint_flow_graph, $var_name) as $global_node) {
                    $taint_flow_graph->addPath($global_node, $assignment_node, '=');
                }

                if ($var_id === '$argv') {
                    $taint_flow_graph->addPath(
                        VariableFetchAnalyzer::getArgvTaintSource($statements_analyzer, $taint_flow_graph, $var),
                        $assignment_node,
                        '=',
                    );
                }

                // what the variable holds when it stops referencing the global, as for a by-reference parameter
                $context->by_ref_param_out_nodes[$var_id] = self::getGlobalNode($taint_flow_graph, $var_name);
            }

            $context->bound_globals[$var_id] = $context->is_global && $declared_type === null
                ? VariableFetchAnalyzer::getGlobalType($var_id, $codebase->analysis_php_version_id)
                : $held_type;
            $context->references_to_external_scope[$var_id] = true;

            $statements_analyzer->registerVariable(
                $var_id,
                new CodeLocation($statements_analyzer, $var),
                $context->branch_point,
            );

            IncludedBodies::ask(
                'reference to global ' . $var_id,
                $global_context,
                static function (?Context $includer) use ($var_id): void {
                    if ($includer !== null && $includer->is_global && $includer->hasVariable($var_id)) {
                        $includer->referenced_globals[$var_id] = true;
                    }
                },
            );
        }
    }

    /**
     * The type declared for the global by a `@global` tag of the function, or for the whole program
     */
    private static function getDeclaredType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ?FunctionLikeStorage $function_storage,
        string $var_id,
    ): ?Union {
        $codebase = $statements_analyzer->codebase;

        if (isset($function_storage->global_types[$var_id])) {
            // `self` and `static` are the class the function is in
            return TypeExpander::expandUnion(
                $codebase,
                $function_storage->global_types[$var_id],
                $context->self,
                $context->self,
                $statements_analyzer->getParentFQCLN(),
            );
        }

        // what the file scope assigns may have changed before the call
        return !$context->is_global
            && (isset($codebase->config->globals[$var_id]) || $var_id === '$argv' || $var_id === '$argc')
            ? VariableFetchAnalyzer::getGlobalType($var_id, $codebase->analysis_php_version_id)
            : null;
    }

    /**
     * What the file scope holds in the global. `global` creates it as null when it is not set.
     */
    private static function getTypeHeldInFileScope(Codebase $codebase, ?Context $scope_context, string $var_id): Union
    {
        $type = $scope_context && $scope_context->hasVariable($var_id)
            ? $scope_context->vars_in_scope[$var_id]
            : VariableFetchAnalyzer::getGlobalType($var_id, $codebase->analysis_php_version_id);

        return $type->possibly_undefined || $type->possibly_undefined_from_try
            ? AssignmentAnalyzer::createAsNull($type, $var_id)
            : $type;
    }

    /**
     * What a function finds in a global without a declared type, in the scope around it: it may be called after another
     * value is assigned
     */
    private static function getTypeFoundByFunctions(Codebase $codebase, ?Context $scope_context, string $var_id): Union
    {
        // the scope around a closure may be that of a function, where only the variables bound by `global` are globals
        if ($scope_context !== null && !$scope_context->is_global) {
            $bound_type = $scope_context->bound_globals[$var_id] ?? null;

            if ($bound_type !== null) {
                return $bound_type->setProperties(['parent_nodes' => []]);
            }

            $scope_context = null;
        }

        // what is assigned to the global flows through its own node
        return self::getTypeWritableByCalls(
            $codebase,
            $var_id,
            self::getTypeHeldInFileScope($codebase, $scope_context, $var_id),
        )->setProperties(['parent_nodes' => []]);
    }

    /**
     * What a function may find in a global without a declared type, when it starts or after a call: a value of the
     * type the file scope holds, $held_type. null, false and an empty array only are what the global is initialized
     * to, as are null and an empty array for an item.
     */
    private static function getTypeWritableByCalls(
        Codebase $codebase,
        string $var_id,
        Union $held_type,
    ): Union {
        return $held_type->isNull() || $held_type->isFalse() || $held_type->isEmptyArray()
            ? VariableFetchAnalyzer::getGlobalType($var_id, $codebase->analysis_php_version_id)
            : self::forgetInitialItems(ClosureAnalyzer::widenLiterals($held_type));
    }

    /**
     * @psalm-pure
     */
    private static function forgetInitialItems(Union $type): Union
    {
        if ($type->getRecursiveParts() !== null) {
            return $type;
        }

        $atomics = $type->getAtomicTypes();

        foreach ($atomics as $key => $atomic) {
            if ($atomic instanceof TKeyedArray) {
                $properties = [];

                foreach ($atomic->properties as $property_key => $property) {
                    $properties[$property_key] = self::forgetInitialItem($property);
                }

                $fallback_params = $atomic->fallback_params;

                if ($fallback_params !== null) {
                    $fallback_params[1] = self::forgetInitialItem($fallback_params[1]);
                }

                $atomics[$key] = $atomic->withItems($properties, $fallback_params);
            } elseif ($atomic instanceof TArray) {
                $atomics[$key] = $atomic->setTypeParams([
                    $atomic->type_params[0],
                    self::forgetInitialItem($atomic->type_params[1]),
                ]);
            }
        }

        return $type->setTypes($atomics);
    }

    /**
     * @psalm-pure
     */
    private static function forgetInitialItem(Union $item): Union
    {
        return $item->isNull() || $item->isEmptyArray()
            ? $item->setTypes(['mixed' => new TMixed()])
            : self::forgetInitialItems($item);
    }

    /**
     * A variable bound to a global is the global: what it holds after each statement flows into it, as any
     * function-like called before the variable stops referencing it may read it (see
     * FunctionLikeAnalyzer::unbindByRefParam() for the last value). At file scope, every variable is a global.
     */
    public static function taintBoundGlobals(StatementsAnalyzer $statements_analyzer, Context $context): void
    {
        if ((!$context->by_ref_param_out_nodes && !$context->is_global)
            || !$taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()
        ) {
            return;
        }

        $var_ids = $context->is_global ? $context->vars_in_scope : $context->by_ref_param_out_nodes;

        foreach ($var_ids as $var_id => $_) {
            $parent_nodes = isset($context->vars_in_scope[$var_id])
                ? $context->vars_in_scope[$var_id]->parent_nodes
                : [];

            if ($parent_nodes === [] || !self::isBoundToGlobal($context, $var_id)) {
                continue;
            }

            $name = substr($var_id, 1);

            // most variables hold what they did after the previous statement
            if ($taint_flow_graph->hasPlainPaths($parent_nodes, DataFlowNode::getForGlobalVariable($name))) {
                continue;
            }

            $global_node = self::getGlobalNode($taint_flow_graph, $name);

            foreach ($parent_nodes as $parent_node) {
                $taint_flow_graph->addPath($parent_node, $global_node, '=');
            }
        }
    }

    /**
     * What the variable $var_id holds, of type $type, once the rest of the program may have written to it, if it
     * is a global: when it isn't assigned yet at file scope, or after a call of a function-like binding it.
     */
    public static function taintGlobalRead(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_id,
        Union $type,
    ): Union {
        if (!self::isBoundToGlobal($context, $var_id)
            || !$taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()
        ) {
            return $type;
        }

        return $type->addParentNodes(self::getGlobalReadNodes($taint_flow_graph, substr($var_id, 1)));
    }

    /**
     * What the globals bound in this scope hold after a call of the function-like of $storage, which may have
     * written to them, or the function-likes it calls may have (see getGlobalsWrittenBy()): what they held, or
     * the type this scope declares for the global (inline @var, @global, <globals> config), which is the contract
     * for what is written. Only the variables bound by `global`, or those of the file scope, are read: a
     * by-reference parameter or a local that shares the name of the global keeps its type.
     *
     * @param array<PhpParser\Node\Arg> $args
     * @param ?string $called_class the class a method is called on
     */
    public static function readGlobalsWrittenBy(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        FunctionLikeStorage $storage,
        array $args,
        ?string $called_class = null,
    ): void {
        if (!$context->is_global && !$context->bound_globals) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $analysis_php_version_id = $codebase->analysis_php_version_id;
        $global_variables = self::getGlobalsWrittenBy($statements_analyzer, $storage);

        if ($called_class !== null && $storage instanceof MethodStorage) {
            foreach (CalledOverridesResolver::getOverrides($codebase, $storage, $called_class) as $override) {
                $global_variables += self::getGlobalsWrittenBy($statements_analyzer, $override);
            }
        }

        if (array_intersect_key($global_variables, self::FUNCTIONS_RUNNING_HANDLERS) !== []) {
            self::forgetGlobals($statements_analyzer, $context, $args);
        }

        foreach ($global_variables as $var_id => $_) {
            if ((!$context->is_global && !isset($context->bound_globals[$var_id]))
                || !ExpressionIdentifier::isPlainVarId($var_id)
                || VariableFetchAnalyzer::isSuperGlobal($var_id)
            ) {
                continue;
            }

            $declared_type = $context->bound_globals[$var_id]
                ?? VariableFetchAnalyzer::getGlobalType($var_id, $analysis_php_version_id);

            self::forgetBoundGlobal($statements_analyzer, $context, $var_id, $declared_type);
            $context->vars_possibly_in_scope[$var_id] = true;
        }
    }

    /**
     * What the globals of this scope hold once code that is not known has run, as the rest of the program does
     * while a generator or a fiber is suspended: what they held or the type this scope declares for them. At file
     * scope, only the variables that something binds with `global` or names in `$GLOBALS` may have changed. The
     * variables given as $args, to read or to write them, are taken as not written by that code.
     *
     * @param array<PhpParser\Node\Arg> $args
     */
    public static function forgetGlobals(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $args = [],
    ): void {
        $given_var_ids = array_map(
            static fn(PhpParser\Node\Arg $arg): ?string => ExpressionIdentifier::getVarId($arg->value, null),
            $args,
        );

        $declared_types = $context->bound_globals;

        if ($context->is_global) {
            $global_names = [];

            foreach (FileStorageProvider::getAll() as $file_storage) {
                $global_names += $file_storage->global_variables;
            }

            foreach ($context->vars_in_scope as $var_id => $_) {
                if (isset($global_names[substr($var_id, 1)])
                    // constants are in scope too
                    && ExpressionIdentifier::isPlainVarId($var_id)
                    && !VariableFetchAnalyzer::isSuperGlobal($var_id)
                ) {
                    $declared_types[$var_id] ??= VariableFetchAnalyzer::getGlobalType(
                        $var_id,
                        $statements_analyzer->codebase->analysis_php_version_id,
                    );
                }
            }
        }

        foreach ($declared_types as $var_id => $declared_type) {
            if (isset($context->vars_in_scope[$var_id]) && !in_array($var_id, $given_var_ids, true)) {
                self::forgetBoundGlobal($statements_analyzer, $context, $var_id, $declared_type);
            }
        }
    }

    /**
     * What a global bound in this scope holds once something else may have written it: what it held or the type
     * this scope declares for it, still linked to the `global` statement and to the node of the global
     */
    private static function forgetBoundGlobal(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_id,
        Union $declared_type,
    ): void {
        $held_type = $context->vars_in_scope[$var_id] ?? null;

        // the variable may not reference the global on every path: keep what it held (vanilla mixed already
        // contains it)
        $type = $held_type !== null && !$declared_type->isVanillaMixed()
            ? Type::combineUnionTypes($held_type, $declared_type)
            : $declared_type;

        // the global may hold another object or array now: what is known of its properties and items is gone
        if ($held_type !== null) {
            $context->removeDescendents($var_id, $held_type, $type, $statements_analyzer);
            $type = $type->setProperties(['parent_nodes' => $held_type->parent_nodes]);
        } else {
            $context->removeVarFromConflictingClauses($var_id, $type, $statements_analyzer);
        }

        $context->vars_in_scope[$var_id] = self::taintGlobalRead($statements_analyzer, $context, $var_id, $type);
    }

    /**
     * The globals the body of the function-like of $storage, or of those it calls by name, binds or writes
     * through $GLOBALS (see FunctionLikeStorage::$global_variables), by variable id, and the functions of
     * FUNCTIONS_RUNNING_HANDLERS that they call, by name: these may write any global
     *
     * @return array<string, bool>
     */
    private static function getGlobalsWrittenBy(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
    ): array {
        if (!$storage->called_function_like_ids) {
            return $storage->global_variables;
        }

        $file_key = IncludedBodies::getMemoKey($statements_analyzer);

        if (self::$globals_written_by === null || self::$globals_written_by_file !== $file_key) {
            /** @var WeakMap<FunctionLikeStorage, array<string, bool>> */
            self::$globals_written_by = new WeakMap();
            self::$globals_written_by_file = $file_key;
        }

        $memoized = self::$globals_written_by[$storage] ?? null;

        if ($memoized !== null) {
            return $memoized;
        }

        $global_variables = [];

        foreach ([$storage, ...self::getFunctionLikesCalledBy($statements_analyzer, $storage)] as $writing_storage) {
            $global_variables += $writing_storage->global_variables
                + array_intersect_key(self::FUNCTIONS_RUNNING_HANDLERS, $writing_storage->called_function_like_ids);
        }

        self::$globals_written_by[$storage] = $global_variables;

        return $global_variables;
    }

    /**
     * The other function-likes that the function-like of $storage calls by name, and those that they do
     *
     * @return array<lowercase-string, FunctionLikeStorage> keyed by the id used at the call site
     */
    public static function getFunctionLikesCalledBy(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
    ): array {
        if (!$storage->called_function_like_ids) {
            return [];
        }

        $file_key = IncludedBodies::getMemoKey($statements_analyzer);

        if (self::$function_likes_called_by === null || self::$function_likes_file !== $file_key) {
            /** @var WeakMap<FunctionLikeStorage, array<lowercase-string, FunctionLikeStorage>> */
            self::$function_likes_called_by = new WeakMap();
            self::$function_likes_file = $file_key;
        }

        $memoized = self::$function_likes_called_by[$storage] ?? null;

        if ($memoized !== null) {
            return $memoized;
        }

        $codebase = $statements_analyzer->codebase;
        $callee_storages = [];
        $seen = new WeakMap();
        $seen[$storage] = true;
        $queue = [$storage];

        while ($queue) {
            foreach (array_pop($queue)->called_function_like_ids as $function_like_id => $_) {
                $callee_storage = self::getCalleeStorage($codebase, $statements_analyzer, $function_like_id);

                if ($callee_storage === null || $callee_storage === $storage) {
                    continue;
                }

                // Inherited methods share a body, but static:: can name a different class at each call.
                $callee_storages[$function_like_id] = $callee_storage;
                if (!isset($seen[$callee_storage])) {
                    $seen[$callee_storage] = true;
                    $queue[] = $callee_storage;
                }
            }
        }

        self::$function_likes_called_by[$storage] = $callee_storages;

        return $callee_storages;
    }

    /**
     * The function-like of an id of FunctionLikeStorage::$called_function_like_ids
     *
     * @param lowercase-string $function_like_id
     */
    public static function getCalleeStorage(
        Codebase $codebase,
        StatementsAnalyzer $statements_analyzer,
        string $function_like_id,
    ): ?FunctionLikeStorage {
        if ($function_like_id === '') {
            return null;
        }

        $parts = explode('::', $function_like_id, 2);

        if (!isset($parts[1])) {
            return $codebase->functions->findStorage($statements_analyzer, $function_like_id);
        }

        [$fq_class_name, $method_name] = $parts;

        // a callee named through a class_alias is a method of the aliased class
        $fq_class_name = $codebase->classlikes->getUnAliasedName($fq_class_name);

        if (!$codebase->classlike_storage_provider->has($fq_class_name)) {
            return null;
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId(
            new MethodIdentifier($fq_class_name, $method_name),
        );

        return $declaring_method_id ? $codebase->methods->getStorage($declaring_method_id) : null;
    }

    /**
     * Whether $var_id is a global: bound by `global`, or any variable at file scope (but not $a['k'], $a->p, ...,
     * which are part of $a, nor the superglobals).
     *
     * @psalm-capabilities read-props
     */
    private static function isBoundToGlobal(Context $context, string $var_id): bool
    {
        if (isset($context->by_ref_param_out_nodes[$var_id])) {
            return $context->by_ref_param_out_nodes[$var_id]->id
                === DataFlowNode::getForGlobalVariable(substr($var_id, 1))->id;
        }

        return $context->is_global
            && ExpressionIdentifier::isPlainVarId($var_id)
            && !VariableFetchAnalyzer::isSuperGlobal($var_id);
    }

    /**
     * The node of the global variable $name (null: of those written by a name not known statically), which
     * $GLOBALS holds under its name.
     */
    public static function getGlobalNode(TaintFlowGraph $graph, ?string $name): DataFlowNode
    {
        $global_node = DataFlowNode::getForGlobalVariable($name);
        $globals_node = DataFlowNode::getForGlobals();

        $graph->addNode($global_node);
        $graph->addNode($globals_node);
        $graph->addPath(
            $global_node,
            $globals_node,
            $name === null ? 'arrayvalue-assignment' : 'arrayvalue-assignment-\'' . $name . '\'',
        );

        return $global_node;
    }

    /**
     * The node of what the program stores in the session (see DataFlowNode::getForSession())
     */
    public static function getSessionNode(TaintFlowGraph $graph): DataFlowNode
    {
        $session_node = DataFlowNode::getForSession();
        $graph->addNode($session_node);

        return $session_node;
    }

    /**
     * What reading the global variable $name gets: what is written to it, by its name or by one not known
     * statically.
     *
     * @return array<string, DataFlowNode>
     */
    public static function getGlobalReadNodes(TaintFlowGraph $graph, string $name): array
    {
        $global_node = self::getGlobalNode($graph, $name);
        $unknown_global_node = self::getGlobalNode($graph, null);

        return [$global_node->id => $global_node, $unknown_global_node->id => $unknown_global_node];
    }
}
