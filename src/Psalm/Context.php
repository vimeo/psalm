<?php

declare(strict_types=1);

namespace Psalm;

use Closure;
use InvalidArgumentException;
use PhpParser;
use Psalm\Internal\Analyzer\AnalysedClosures;
use Psalm\Internal\Analyzer\ConstructorExits;
use Psalm\Internal\Analyzer\IncluderState;
use Psalm\Internal\Analyzer\ReadsOfUnsetProperties;
use Psalm\Internal\Analyzer\Statements\Block\BranchWrites;
use Psalm\Internal\Analyzer\Statements\Block\IfElseAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\UnionReceiverAssertions;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Perf;
use Psalm\Internal\ReferenceConstraint;
use Psalm\Internal\Scope\CaseScope;
use Psalm\Internal\Scope\FinallyScope;
use Psalm\Internal\Scope\LoopScope;
use Psalm\Internal\Scope\TryScope;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\KeyOfListFinder;
use Psalm\Internal\TypeVisitor\KeyOfListReleaser;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type\Atomic\DependentType;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Reconciler;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;
use ReflectionReference;
use RuntimeException;

use function array_all;
use function array_any;
use function array_diff_assoc;
use function array_diff_key;
use function array_filter;
use function array_intersect;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_search;
use function array_shift;
use function array_slice;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function max;
use function min;
use function preg_match;
use function serialize;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;

/**
 * @api
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class Context
{
    use IncluderState;

    private const OWN_STATE = ['unsealed' => true];

    /**
     * The pseudo-variable through which comparisons of the PHP_VERSION_ID constant narrow it, so a
     * branch knows the PHP version it runs on (e.g. `if (PHP_VERSION_ID >= 80100)`). Checks for
     * native symbols newer than the analysed version use it; it can't clash with a variable name.
     */
    public const PHP_VERSION_ID_VAR_ID = 'PHP_VERSION_ID';

    /**
     * The lowest PHP version a `function_exists()`, `class_exists()` or `method_exists()` check of a native symbol
     * implies. Not PHP_VERSION_ID: a polyfill makes the symbol exist on an older version too.
     */
    public const PHP_SYMBOL_GUARD_VAR_ID = 'PHP_SYMBOL_GUARD';

    /**
     * The prefix of the pseudo-variables that are true where an extension is known to be loaded: an
     * `extension_loaded()` check, or a `function_exists()` or `class_exists()` check of one of its symbols
     */
    public const PHP_EXTENSION_VAR_ID_PREFIX = 'PHP_EXTENSION ';

    /**
     * The prefix of the pseudo-variables that are true where a native constant newer than the analysed PHP version is
     * known to be defined: a `defined()` check or a `define()` of it
     */
    public const PHP_CONSTANT_VAR_ID_PREFIX = 'PHP_CONSTANT ';

    /**
     * The pseudo-variable through which comparisons of the PHP_SAPI constant and of php_sapi_name() narrow them, so
     * a branch knows the SAPI it runs in (e.g. `if (PHP_SAPI === 'cli')`); it can't clash with a variable name.
     */
    public const PHP_SAPI_VAR_ID = 'PHP_SAPI';

    /**
     * @var array<string, Union>
     */
    public array $vars_in_scope = [];

    /**
     * @var array<string, bool>
     */
    public array $vars_possibly_in_scope = [];

    /**
     * Keeps track of how many times a var_in_scope has been referenced. May not be set for all $vars_in_scope.
     *
     * @var array<string, int<0, max>>
     */
    public array $referenced_counts = [];

    /**
     * Maps references to referenced variables for the current scope.
     * With `$b = &$a`, this will contain `['$b' => '$a']`.
     *
     * All keys and values in this array are guaranteed to be set in $vars_in_scope.
     *
     * To check if a variable was passed or returned by reference, or
     * references an object property or array item, see Union::$by_ref.
     *
     * @var array<string, string>
     */
    public array $references_in_scope = [];

    /**
     * Set of references to variables in another scope. These references will be marked as used if they are assigned to.
     *
     * A reference to an item of an array is always one of them. The value is false when that array is local: writing
     * the reference is then a local write.
     *
     * @var array<string, bool>
     */
    public array $references_to_external_scope = [];

    /**
     * The by-reference parameters of the function-like analyzed that still reference the variables passed
     * to them, with the taint node of what the call leaves in those variables. unset(), =&, global and
     * static make a parameter stop referencing it. The variables `global` binds are here too, with the node
     * of their global (see GlobalAnalyzer).
     *
     * @internal
     * @var array<string, DataFlowNode>
     */
    public array $by_ref_param_out_nodes = [];

    /**
     * The variables bound to a global by `global`, with the type the scope declares for the global (see
     * GlobalAnalyzer::readGlobalsWrittenBy()). Dropped when the variable stops referencing the global.
     *
     * @internal
     * @var array<string, Union>
     */
    public array $bound_globals = [];

    /**
     * The elements of an array a foreach loop iterates over, that an assignment in its body may copy under their
     * own key (see ArrayAssignmentAnalyzer::getElementCopySource()): value variable id => [key variable id, ids of
     * its parent nodes, ids of the parent nodes of the value variable, parent nodes of the iterated array]. The
     * parent nodes are those the loop gave the variables: an assignment gives a variable other ones, a narrowing
     * keeps them.
     *
     * @internal
     * @var array<string, array{string, list<string>, list<string>, array<string, DataFlowNode>}>
     */
    public array $foreach_element_copies = [];

    /**
     * The foreach loops whose element values an assignment under the key of the element in their body may put
     * back under that key (see ArrayAssignmentAnalyzer::getForeachMarker()): key variable id => [ids of the
     * parent nodes the loop gave it, the marker of the loop (see ForeachAnalyzer::getForeachMarker())]
     *
     * @internal
     * @var array<string, array{list<string>, string}>
     */
    public array $foreach_keys = [];

    /**
     * A set of globals that are referenced somewhere.
     *
     * @var array<string, true>
     */
    public array $referenced_globals = [];

    /**
     * The variables the closure being analysed captured by reference (`use (&$x)`): state it
     * shares with the enclosing scope, read like a property of its own and written like one.
     * The value is what the enclosing scope itself needs to write the variable (nothing for a
     * local of its own, write-refs for a by-reference parameter, ...), which the closure needs too.
     *
     * @var array<string, CapabilitySet>
     */
    public array $captured_by_ref = [];

    /**
     * A set of references that might still be in scope from a scope likely to cause confusion. This applies
     * to references set inside a loop or if statement, since it's easy to forget about PHP's weird scope
     * rules, and assigning to a reference will change the referenced variable rather than shadowing it.
     *
     * @var array<string, CodeLocation>
     */
    public array $references_possibly_from_confusing_scope = [];

    /**
     * The array offsets read from a nullable array on a path of this context, whose remembered type holds the null of
     * that array: the read is not analysed again while the offset is in here, as the null was reported where it was
     * first read. It leaves with what Psalm knows of the offset (see remove(), forgetNullArrayOffsets()); like the
     * variables, it is copied into the branches and loops, and brought back to the context around them only from
     * the paths that reach it.
     *
     * @var array<string, true>
     */
    public array $null_array_offsets_read = [];

    /**
     * The variables a variable may still be bound to by reference: those it was bound to before a block that rebound
     * one of them, where the block did not run, and those a block that may not run bound it to. A write to the
     * variable is combined into their types.
     *
     * @var array<string, array<string, true>>
     */
    public array $references_possibly_bound_to = [];

    /**
     * The variables bound to each other before a block that rebound one of them, until they are bound to something
     * else or released
     *
     * @internal
     * @var array<string, true>
     */
    public array $references_detached_by_blocks = [];

    /**
     * The pairs of variables known to be no longer bound to each other by reference, since one of them was bound to
     * something else or released: like $null_array_offsets_read, past a block only those of every path that goes on
     *
     * @internal
     * @var array<string, array{string, string}>
     */
    public array $released_references = [];

    /**
     * Whether or not we're inside the conditional of an if/where etc.
     *
     * This changes whether or not the context is cloned
     */
    public bool $inside_conditional = false;

    /**
     * Whether or not we're inside the argument of assert(), whose own check reports what its condition asserts.
     * Not `inside_conditional`: that is also set for every `if`, where an is_*() call reports itself, and it is
     * not reset in the arguments of a call inside assert()
     */
    public bool $inside_assert = false;

    /**
     * Whether or not we're inside an isset call
     *
     * Inside issets Psalm is more lenient about certain things
     */
    public bool $inside_isset = false;

    /**
     * Whether this is the code of a class that only exists in command-line processes, or of a closure in it: an
     * anonymous class declared in code that only runs from the command line, or a class only loaded from it (see
     * CliOutput::isCliOnlyLoaded())
     *
     * @internal
     */
    public bool $in_cli_only_class = false;

    /**
     * The object id of the expression a plain `isset()` is checking (0 outside one): unlike
     * `??`, `isset($object[$key])` calls only `offsetExists`.
     */
    public int $isset_root_id = 0;

    /**
     * Whether or not we're inside an unset call, where
     * we don't care about possibly undefined variables
     */
    public bool $inside_unset = false;

    /**
     * Whether we're inside an array offset passed by reference, which PHP creates (as null) when it is missing
     */
    public bool $inside_by_ref_offset = false;

    /**
     * Whether or not we're inside a class_exists call, where
     * we don't care about possibly undefined classes
     */
    public bool $inside_class_exists = false;

    /**
     * Whether or not we're inside a function/method call
     */
    public bool $inside_call = false;

    /**
     * Whether or not we're inside any other situation that treats a variable as used
     */
    public bool $inside_general_use = false;

    /**
     * Whether or not we're inside a return expression
     */
    public bool $inside_return = false;

    /**
     * Whether or not we're inside a throw
     */
    public bool $inside_throw = false;

    /**
     * Whether or not we're inside an assignment
     */
    public bool $inside_assignment = false;

    /**
     * Whether or not we're inside a try block.
     */
    public bool $inside_try = false;

    public ?CodeLocation $include_location = null;

    public ?string $parent = null;

    public bool $check_classes = true;

    public bool $check_variables = true;

    public bool $check_methods = true;

    public bool $check_consts = true;

    public bool $check_functions = true;

    /**
     * A list of classes checked with class_exists
     *
     * @var array<lowercase-string,true>
     */
    public array $phantom_classes = [];

    /**
     * Whether this is the context of an operand of `&&`, which passes the classes it checked with class_exists
     * on to the operator it is part of
     */
    public bool $inside_logical_operand = false;

    /**
     * Whether this is the context of an operand of `&&` that is a `&&` itself: what it checks holds for the operands
     * after it, unlike what a `&&` further down in an operand checks (`!($a && $b)`, `f($a && $b)`)
     */
    public bool $is_and_operand_of_and = false;

    /**
     * Classes checked in a negated condition (`!class_exists($c)`): where that condition holds the class is missing,
     * so only the `::class` of it is valid
     *
     * @var array<lowercase-string,true>
     */
    public array $negated_phantom_classes = [];

    /**
     * The functions, and the methods whatever their class (`::method`, `::$` when their name isn't known), checked with
     * function_exists, method_exists and is_callable
     *
     * @var array<lowercase-string,true>
     */
    public array $phantom_functions = [];

    /**
     * A list of files checked with file_exists
     *
     * @var array<string,bool>
     */
    public array $phantom_files = [];

    /**
     * The files of phantom_files that were checked in a negated condition (`!file_exists($s)`): a check that holds
     * where the condition does not
     *
     * @var array<string,bool>
     */
    public array $negated_phantom_files = [];

    /**
     * The files the code before this point included in this scope and in the same block: the variables they set are
     * still there, while a branch, a loop or a try may forget them
     *
     * @internal
     * @var array<string, true>
     */
    public array $included_files = [];

    /**
     * A list of clauses in Conjunctive Normal Form
     *
     * @var list<Clause>
     */
    public array $clauses = [];

    /**
     * A list of hashed clauses that have already been factored in
     *
     * @var list<string|int>
     */
    public array $reconciled_expression_clauses = [];

    /**
     * @deprecated Has no effect; will be removed in a future version.
     */
    public bool $collect_mutations = false;

    /**
     * Whether or not to do a deep analysis and collect initializations from private or final methods
     */
    public bool $collect_initializations = false;

    /**
     * Whether or not to do a deep analysis and collect initializations from public non-final methods
     */
    public bool $collect_nonprivate_initializations = false;

    /**
     * @internal
     */
    public ?ConstructorExits $constructor_exits = null;

    /**
     * Set while Psalter checks which properties the constructor sets
     *
     * @internal
     */
    public ?ReadsOfUnsetProperties $reads_of_unset_properties = null;

    /**
     * @internal
     */
    public ?AnalysedClosures $analysed_closures = null;

    /**
     * The assertions of the call on one of several receiver types being analysed
     *
     * @internal
     */
    public ?UnionReceiverAssertions $union_receiver_assertions = null;

    /**
     * Stored to prevent re-analysing methods when checking for initialised properties
     *
     * @var array<string, bool>
     */
    public array $initialized_methods = [];

    /**
     * @var array<string, Union>
     */
    public array $constants = [];

    /**
     * Gives the type of a constant of the file scope that the body being analysed was not expected to read
     *
     * @internal
     * @var ?Closure(string): ?Union
     */
    public ?Closure $unexpected_constants = null;

    /**
     * Whether or not to track exceptions
     */
    public bool $collect_exceptions = false;

    /**
     * A list of variables that have been referenced in conditionals
     *
     * @var array<string, bool>
     */
    public array $cond_referenced_var_ids = [];

    /**
     * A list of variables that have been passed by reference (where we know their type)
     *
     * @var array<string, ReferenceConstraint>
     */
    public array $byref_constraints = [];

    /**
     * A list of vars that have been assigned to
     *
     * @var array<string, int>
     */
    public array $assigned_var_ids = [];

    /**
     * The assignments of a mixed variable that reach this point through the branches of an if, leaving it mixed,
     * while the variable is not assigned again: $assigned_var_ids still has the assignment it had after the if
     *
     * @internal
     * @var array<string, array{int, list<int>}>
     */
    public array $branch_assigned_var_offsets = [];

    /**
     * The variables the last `&&` analysed outside an if condition assigns, as its right operand leaves them: an
     * enclosing `&&` only gets what holds after the expression, which doesn't have them
     *
     * @internal
     * @var array<string, Union>
     */
    public array $vars_assigned_in_and = [];

    /**
     * The variables the last `&&` analysed outside an if condition assigns whenever it is evaluated, which is
     * what its left operand assigns
     *
     * @internal
     * @var array<string, Union>
     */
    public array $vars_assigned_always_in_and = [];

    /**
     * A list of vars that have been may have been assigned to
     *
     * @var array<string, bool>
     */
    public array $possibly_assigned_var_ids = [];

    /**
     * A list of classes or interfaces that may have been thrown
     *
     * @var array<string, array<array-key, CodeLocation>>
     */
    public array $possibly_thrown_exceptions = [];

    public bool $is_global = false;

    /**
     * @var array<string, bool|int>
     */
    public array $protected_var_ids = [];

    /**
     * If we've branched from the main scope, a byte offset for where that branch happened
     */
    public ?int $branch_point = null;

    /**
     * What does break mean in this context?
     *
     * 'loop' means we're breaking out of a loop,
     * 'switch' means we're breaking out of a switch
     *
     * @var list<'loop'|'switch'>
     */
    public array $break_types = [];

    public bool $inside_loop = false;

    public ?LoopScope $loop_scope = null;

    public ?CaseScope $case_scope = null;

    public ?FinallyScope $finally_scope = null;

    /**
     * The variables assigned so far in a try with a finally, with their type before the current branch narrows it
     *
     * @internal
     * @var array<string, Union>
     */
    public array $types_assigned_in_try = [];

    /** whether the statements are in a finally block of the function-like they are in, or of the file */
    public bool $inside_finally = false;

    public ?TryScope $try_scope = null;

    public ?Context $if_body_context = null;

    /**
     * The first operand of the `&&` analysed next, if it was already analysed from the same state, and the context
     * after it
     *
     * @var array{PhpParser\Node\Expr, Context}|null
     * @internal
     */
    public ?array $analysed_first_operand = null;

    public bool $strict_types = false;

    /**
     * @var lowercase-string|null
     */
    public ?string $calling_function_id = null;

    /**
     * @var lowercase-string&non-falsy-string|null
     */
    public ?string $calling_method_id = null;

    public bool $inside_negation = false;

    public bool $ignore_variable_property = false;

    public bool $ignore_variable_method = false;

    /**
     * The capabilities (side effects) the code being analysed may use,
     * a bitmask of {@see Capabilities} constants.
     *
     * @var CapabilitySet
     */
    public int $capabilities = Capabilities::ALL;

    /**
     * Whether a parameter default value is being analysed: $capabilities then holds what a default
     * value may use rather than what the function-like may.
     */
    public bool $inside_param_default = false;

    /**
     * Whether a virtual call is being analysed only for its return type, its effects being
     * accounted for elsewhere (the Iterator methods foreach calls, charged as a whole).
     */
    public bool $inside_type_only_call = false;

    public bool $error_suppressing = false;

    public bool $has_returned = false;

    public bool $inside_attribute = false;

    /**
     * The variables whose clauses were dropped, each with a stamp of the removal: a clone keeps the stamps, so an
     * enclosing scope tells what a nested scope analysed in a clone of it changed (see removeClausesOfVarsChangedIn())
     *
     * @var array<string, int>
     */
    public array $parent_remove_vars = [];

    /**
     * The lists a key type of a variable in scope is bound to (see TIntRange::$dependent_list_key)
     *
     * @var array<string, true>
     */
    public array $list_key_bound_lists = [];

    /**
     * The type an array had before the first write under a computed key, by the written item (`$a[$k]`), with the id
     * of the type the last such write gave the array, the variable id of the array, $parent_remove_vars then and
     * whether one of the writes added the key. A later write under the key combines with it while
     * isItemOfItsLastWrite() and the array keeps that type.
     *
     * @internal
     * @var array<string, array{Union, string, string, array<string, int>, bool}>
     */
    public array $arrays_before_item_writes = [];

    private static int $clause_removal_count = 0;

    /**
     * The variables whose type was read by gettype(), get_class() or get_debug_type(), which may still be kept in
     * another variable: a write to one is stamped with `#type <variable id>` in $parent_remove_vars
     *
     * @var array<string, true>
     */
    private static array $vars_with_type_read = [];

    /**
     * @internal
     * @psalm-mutation-free
     */
    public function __construct(
        /**
         * @var string|null
         * The name of the current class. Null if outside a class.
         */
        public ?string $self = null,
    ) {
    }

    /**
     * A copied array shares its PHP references with the original: give the clone its own slots, linked to each other
     * as they were in the original.
     */
    public function __clone()
    {
        Perf\Collector::work('context.clones');

        $this->included_files = [];

        if ($this->references_in_scope) {
            $this->vars_in_scope = self::copyVarsInScope($this->vars_in_scope);
        }
    }

    /**
     * A copy of the variables where those bound by reference to each other (references_in_scope, and the offsets of
     * such variables that Reconciler binds) are still bound to each other, but no longer to the given ones: a copy of
     * an array keeps the PHP references it holds
     *
     * @internal
     * @param array<string, Union> $vars_in_scope
     * @return array<string, Union>
     */
    public static function copyVarsInScope(array $vars_in_scope): array
    {
        $copy = [];
        $slots = [];

        foreach ($vars_in_scope as $var_id => $_) {
            $reference = ReflectionReference::fromArrayElement($vars_in_scope, $var_id);
            $slot_var_id = $reference === null ? $var_id : ($slots[$reference->getId()] ??= $var_id);

            if ($slot_var_id === $var_id) {
                $copy[$var_id] = $vars_in_scope[$var_id];
            } else {
                // copied when the first variable of the slot was
                assert(isset($copy[$slot_var_id]));
                $copy[$var_id] = &$copy[$slot_var_id];
            }
        }

        return $copy;
    }

    /**
     * A copy of the variables that writes through a reference don't change: a copied array shares its PHP references
     * with the original
     *
     * @internal
     * @param array<string, Union> $vars_in_scope
     * @return array<string, Union>
     * @psalm-pure
     */
    public static function copyVarsWithoutReferences(array $vars_in_scope): array
    {
        return array_map(static fn(Union $type): Union => $type, $vars_in_scope);
    }

    /**
     * @psalm-mutation-free
     */
    public function isMutationFree(): bool
    {
        return Capabilities::allowsAnyOf(Capabilities::MUTATION_FREE, $this->capabilities);
    }

    /**
     * @psalm-mutation-free
     */
    public function isExternalMutationFree(): bool
    {
        return Capabilities::allowsAnyOf(Capabilities::EXTERNAL_MUTATION_FREE, $this->capabilities);
    }

    /**
     * @psalm-mutation-free
     * @api
     */
    public function isPure(): bool
    {
        return Capabilities::allowsAnyOf(Capabilities::NONE, $this->capabilities);
    }

    /**
     * Updates the parent context, looking at the changes within a block and then applying those changes, where
     * necessary, to the parent context
     *
     * @param  bool        $has_leaving_statements   whether or not the parent scope is abandoned between
     *                                               $start_context and $end_context
     * @param  array<string>        $vars_to_update
     * @param  array<string, bool>  $updated_vars
     * @param  ?Codebase   $codebase                 without it, a part of a type the block narrowed is replaced by
     *                                               what the block left, even when some of its values skipped the
     *                                               block (`string` narrowed by a `$s !== ''` condition)
     */
    public function update(
        Context $start_context,
        Context $end_context,
        bool $has_leaving_statements,
        array $vars_to_update,
        array &$updated_vars,
        ?Codebase $codebase = null,
    ): void {
        foreach ($vars_to_update as $var_id) {
            $old_type = $start_context->vars_in_scope[$var_id] ?? null;

            // this is only true if there was some sort of type negation
            if ($old_type) {
                // a block that stays in the scope and forgot the variable (a call that may change what a
                // memoized call or a property holds, not an unset()): nothing is known of it after the block
                // but what it was before
                if (!$has_leaving_statements
                    && !$end_context->hasVariable($var_id)
                    && isset($end_context->vars_possibly_in_scope[$var_id])
                ) {
                    continue;
                }

                // if we're leaving, we're effectively deleting the possibility of the if types
                $new_type = !$has_leaving_statements && $end_context->hasVariable($var_id)
                    ? $end_context->vars_in_scope[$var_id]
                    : null;

                $existing_type = $this->vars_in_scope[$var_id] ?? null;

                if (!$existing_type) {
                    if ($new_type) {
                        $this->vars_in_scope[$var_id] = $new_type;
                        $updated_vars[$var_id] = true;
                    }

                    continue;
                }

                // if the type changed within the block of statements, process the replacement
                // also never allow ourselves to remove all types from a union
                if ((!$new_type || !$old_type->equals($new_type))
                    && ($new_type || count($existing_type->getAtomicTypes()) > 1)
                ) {
                    // the parts of the type are removed by the keys of their atomic types, which types of different
                    // values share (every string type is a `string`): the values of a wider part skipped the block
                    $existing_type = $new_type
                        && $codebase
                        && self::hasValuesBeyond($codebase, $existing_type, $old_type)
                        ? Type::combineUnionTypes($existing_type, $new_type, $codebase)->getBuilder()
                        : $existing_type
                            ->getBuilder()
                            ->substitute($old_type, $new_type);

                    if ($new_type && $new_type->from_docblock) {
                        $existing_type = $existing_type->setFromDocblock();
                    }

                    $this->vars_in_scope[$var_id] = $existing_type->freeze();
                    $updated_vars[$var_id] = true;
                }
            }
        }
    }

    private static function hasValuesBeyond(Codebase $codebase, Union $existing_type, Union $old_type): bool
    {
        $existing_atomic_types = $existing_type->getAtomicTypes();

        foreach ($old_type->getAtomicTypes() as $key => $old_atomic_type) {
            if (isset($existing_atomic_types[$key])
                && !AtomicTypeComparator::isContainedBy($codebase, $existing_atomic_types[$key], $old_atomic_type)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Updates the list of possible references from a confusing scope,
     * such as a reference created in an if that might later be reused.
     *
     * @psalm-external-mutation-free
     */
    public function updateReferencesPossiblyFromConfusingScope(
        Context $confusing_scope_context,
        StatementsAnalyzer $statements_analyzer,
    ): void {
        foreach ($this->references_to_external_scope as $reference_id => $_) {
            if ($confusing_scope_context->references_to_external_scope[$reference_id] ?? false) {
                $this->references_to_external_scope[$reference_id] = true;
            }
        }

        $references = $confusing_scope_context->references_in_scope
            + $confusing_scope_context->references_to_external_scope;
        foreach ($references as $reference_id => $_) {
            if (!isset($this->references_in_scope[$reference_id])
                && !isset($this->references_to_external_scope[$reference_id])
                // a reference before the block that the block rebound
                && !(isset($this->references_possibly_bound_to[$reference_id])
                    && isset($this->references_detached_by_blocks[$reference_id]))
                && $reference_location = $statements_analyzer->getFirstAppearance($reference_id)
            ) {
                $this->references_possibly_from_confusing_scope[$reference_id] = $reference_location;
            }
        }
        $this->references_possibly_from_confusing_scope +=
            $confusing_scope_context->references_possibly_from_confusing_scope;

        $this->keepReferencesPossiblyBoundIn($confusing_scope_context);
    }

    /**
     * The bindings of a block that may not run are possibly made after it: what is written to either side may be
     * written to the other
     *
     * @psalm-external-mutation-free
     */
    public function keepReferencesPossiblyBoundIn(Context $block_context): void
    {
        foreach ($block_context->references_in_scope as $reference_id => $referenced_id) {
            if (($this->references_in_scope[$reference_id] ?? null) === $referenced_id) {
                continue;
            }

            // and to the variables along the chain it is bound through
            $seen = [$reference_id => true];

            while (!isset($seen[$referenced_id])) {
                $seen[$referenced_id] = true;
                $this->references_possibly_bound_to[$reference_id][$referenced_id] = true;
                $this->references_possibly_bound_to[$referenced_id][$reference_id] = true;

                if (!isset($block_context->references_in_scope[$referenced_id])) {
                    break;
                }

                $referenced_id = $block_context->references_in_scope[$referenced_id];
            }
        }

        // those of the blocks nested in it
        foreach ($block_context->references_possibly_bound_to as $var_id => $target_ids) {
            $this->references_possibly_bound_to[$var_id] = ($this->references_possibly_bound_to[$var_id] ?? [])
                + $target_ids;
        }

        $this->references_detached_by_blocks += $block_context->references_detached_by_blocks;
    }

    /**
     * The variable is bound to something else or released: it is no longer bound to what it was (possibly) bound to
     *
     * @internal
     * @psalm-external-mutation-free
     */
    public function releaseReferencesOf(string $var_id): void
    {
        foreach ($this->getVarsPossiblyBoundWith($var_id) as $bound_var_id) {
            $this->released_references[self::getReferencePairKey($var_id, $bound_var_id)] = [$var_id, $bound_var_id];
        }
    }

    /**
     * The variable was bound to an unknown one: it may be bound back to what it was released from
     *
     * @internal
     * @psalm-external-mutation-free
     */
    public function forgetReleasedReferencesOf(string $var_id): void
    {
        $this->released_references = array_filter(
            $this->released_references,
            static fn(array $var_ids): bool => $var_ids[0] !== $var_id && $var_ids[1] !== $var_id,
        );
    }

    /**
     * The variable was just bound by reference to another one, and to what that one is bound to
     *
     * @internal
     * @psalm-external-mutation-free
     */
    public function forgetReferencesReleasedFromBoundOnes(string $var_id): void
    {
        if ($this->released_references) {
            foreach ($this->getVarsPossiblyBoundWith($var_id) as $bound_var_id) {
                unset($this->released_references[self::getReferencePairKey($var_id, $bound_var_id)]);
            }
        }
    }

    /**
     * Past a block, the variables every path through it released from each other are not even possibly bound
     *
     * @internal
     * @param array<string, array{string, string}> $released_references those of every path that goes on after the block
     * @psalm-external-mutation-free
     */
    public function keepReferencesReleasedOnEveryPath(array $released_references): void
    {
        $this->released_references = $released_references;

        if (!$this->references_possibly_bound_to) {
            return;
        }

        foreach ($released_references as [$var_id, $released_var_id]) {
            $this->forgetReferencePossiblyBound($var_id, $released_var_id);
            $this->forgetReferencePossiblyBound($released_var_id, $var_id);
        }
    }

    /**
     * @internal
     * @param array<string, array{string, string}> $released_references
     * @param array<PhpParser\Node> $nodes
     * @return array<string, array{string, string}>
     */
    public static function withoutReferencesReboundIn(array $released_references, array $nodes): array
    {
        return array_filter(
            $released_references,
            static fn(array $var_ids): bool => self::findReferenceRebinding($nodes, $var_ids[0]) === null
                && self::findReferenceRebinding($nodes, $var_ids[1]) === null,
        );
    }

    /**
     * @psalm-external-mutation-free
     */
    private function forgetReferencePossiblyBound(string $var_id, string $target_id): void
    {
        unset($this->references_possibly_bound_to[$var_id][$target_id]);

        if (($this->references_possibly_bound_to[$var_id] ?? null) === []) {
            unset($this->references_possibly_bound_to[$var_id]);
        }
    }

    /**
     * @psalm-pure
     */
    private static function getReferencePairKey(string $var_id, string $other_var_id): string
    {
        return $var_id < $other_var_id ? "$var_id&$other_var_id" : "$other_var_id&$var_id";
    }

    /**
     * The other variables bound to the variable, directly or through other references, or possibly bound to it
     *
     * @return list<string>
     * @psalm-mutation-free
     */
    private function getVarsPossiblyBoundWith(string $var_id): array
    {
        $bound_var_ids = [$var_id => true];

        do {
            $count = count($bound_var_ids);

            foreach ($this->references_in_scope as $reference_id => $referenced_id) {
                if (isset($bound_var_ids[$reference_id]) || isset($bound_var_ids[$referenced_id])) {
                    $bound_var_ids[$reference_id] = true;
                    $bound_var_ids[$referenced_id] = true;
                }
            }

            foreach (array_intersect_key($this->references_possibly_bound_to, $bound_var_ids) as $target_ids) {
                $bound_var_ids += $target_ids;
            }
        } while (count($bound_var_ids) > $count);

        unset($bound_var_ids[$var_id]);

        return array_keys($bound_var_ids);
    }

    /**
     * A variable a block that may not run binds by reference elsewhere (or releases) keeps a constraint only when it is
     * constrained both before and after the block, to what either allows
     *
     * @param array<PhpParser\Node> $block_nodes
     * @return array<string, true> the variables the block rebinds
     */
    public function mergeConstraintsOfReferencesReboundIn(
        Context $block_context,
        array $block_nodes,
        Codebase $codebase,
    ): array {
        $rebound_var_ids = [];

        foreach ($this->byref_constraints + $block_context->byref_constraints as $var_id => $_) {
            $constraint = $this->byref_constraints[$var_id] ?? null;
            $block_constraint = $block_context->byref_constraints[$var_id] ?? null;

            if ($constraint === $block_constraint || self::findReferenceRebinding($block_nodes, $var_id) === null) {
                continue;
            }

            $rebound_var_ids[$var_id] = true;

            if ($constraint?->type && $block_constraint?->type) {
                $this->byref_constraints[$var_id] = new ReferenceConstraint(
                    Type::combineUnionTypes($constraint->type, $block_constraint->type, $codebase),
                    false,
                    // a reference to a property, or to one of them, only if it is one on both paths
                    $constraint->referenced_properties && $block_constraint->referenced_properties
                        ? array_values(array_unique([
                            ...$constraint->referenced_properties,
                            ...$block_constraint->referenced_properties,
                        ]))
                        : [],
                    $constraint->declared_type || $block_constraint->declared_type
                        ? Type::combineUnionTypes(
                            $constraint->declared_type,
                            $block_constraint->declared_type,
                            $codebase,
                        )
                        : null,
                );
            } else {
                unset($this->byref_constraints[$var_id]);
            }
        }

        return $rebound_var_ids;
    }

    /**
     * A reference and the variable it is bound to are no longer known to be the same variable after a block which goes
     * on after it and bound either of them to another variable (or released it): what is written to one after the
     * block must not be written to the other, and writing to the rebound one is reported as the reuse of a reference
     * from a confusing scope.
     *
     * Only a binding the block's code makes counts: the reconciliation of an assertion on the referenced variable
     * also drops the reference from the block's context, but leaves the variable bound at runtime.
     *
     * @param array<PhpParser\Node> $block_nodes
     */
    public function detachReferencesReboundIn(
        Context $block_context,
        StatementsAnalyzer $statements_analyzer,
        array $block_nodes,
    ): void {
        $this->detachReferencesReboundWhere($block_context->references_in_scope, $statements_analyzer, $block_nodes);
    }

    /**
     * {@see self::detachReferencesReboundIn()} for a place the block goes on from (its end, or a `break` in it)
     *
     * @param array<string, string> $block_references_in_scope the references where the block goes on
     * @param array<PhpParser\Node> $block_nodes
     * @internal
     */
    public function detachReferencesReboundWhere(
        array $block_references_in_scope,
        StatementsAnalyzer $statements_analyzer,
        array $block_nodes,
    ): void {
        $rebindings = [];
        $was_reference = [];

        foreach ($this->references_in_scope as $reference_id => $referenced_id) {
            foreach ([$reference_id, $referenced_id] as $var_id) {
                if (!isset($rebindings[$var_id])
                    && ($block_references_in_scope[$var_id] ?? null)
                        !== ($this->references_in_scope[$var_id] ?? null)
                    && ($rebinding = self::findReferenceRebinding($block_nodes, $var_id)) !== null
                ) {
                    $rebindings[$var_id] = $rebinding;
                    $was_reference[$var_id] = isset($this->references_in_scope[$var_id])
                        || isset($this->references_to_external_scope[$var_id]);
                }
            }
        }

        foreach ($this->references_in_scope as $reference_id => $referenced_id) {
            if (!isset($rebindings[$reference_id]) && !isset($rebindings[$referenced_id])) {
                continue;
            }

            // references_to_external_scope is kept: where the block didn't run, the variable is still bound there
            $this->makeReferencePossiblyBound($reference_id, $referenced_id);
            $this->references_detached_by_blocks[$reference_id] = true;
            $this->references_detached_by_blocks[$referenced_id] = true;
        }

        foreach ($rebindings as $var_id => $rebinding) {
            // a variable that was a reference before the block is used as one after it
            if (!$was_reference[$var_id]) {
                $this->references_possibly_from_confusing_scope[$var_id] ??=
                    new CodeLocation($statements_analyzer, $rebinding);
            }
        }
    }

    /**
     * What is known of the variable is forgotten, but it is still bound where the code goes on: the references to or
     * from it become possibly bound
     *
     * @internal
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function forgetKeepingReferencesPossiblyBound(string $var_id): void
    {
        foreach ($this->references_in_scope as $reference_id => $referenced_id) {
            if ($reference_id !== $var_id && $referenced_id !== $var_id) {
                continue;
            }

            $this->makeReferencePossiblyBound($reference_id, $referenced_id);
        }

        unset($this->vars_in_scope[$var_id], $this->referenced_counts[$var_id]);
    }

    /**
     * The reference no longer shares its type with the variable it is bound to, but may still be bound to it
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function makeReferencePossiblyBound(string $reference_id, string $referenced_id): void
    {
        if (isset($this->referenced_counts[$referenced_id])) {
            $this->decrementReferenceCount($reference_id);
        }

        unset($this->references_in_scope[$reference_id]);
        $this->references_possibly_bound_to[$reference_id][$referenced_id] = true;
        $this->references_possibly_bound_to[$referenced_id][$reference_id] = true;

        if (isset($this->vars_in_scope[$reference_id])) {
            // the entry is a PHP reference to the one of the variable it was bound to
            $type = $this->vars_in_scope[$reference_id];
            unset($this->vars_in_scope[$reference_id]);
            $this->vars_in_scope[$reference_id] = $type;
        }
    }

    /**
     * What is written to the variable may be written to the variables it is possibly still bound to: their types get
     * it besides their own, and what was known of their offsets and properties is forgotten
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function writeToReferencesPossiblyBound(string $var_id, Union $type, Codebase $codebase): void
    {
        foreach ($this->references_possibly_bound_to[$var_id] ?? [] as $target_id => $_) {
            if (isset($this->vars_in_scope[$target_id])) {
                $this->vars_in_scope[$target_id] = Type::combineUnionTypes(
                    $this->vars_in_scope[$target_id],
                    $type,
                    $codebase,
                );

                $this->forgetDescendantsOf($target_id);
            }

            if (str_ends_with($target_id, ']')) {
                $this->writeToArrayPossiblyHoldingItem($target_id, $type, $codebase);
            }
        }
    }

    /**
     * Forgets what is known of the items and properties of the variable, except the ones bound by reference
     *
     * @internal
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function forgetDescendantsOf(string $var_id): void
    {
        foreach ($this->vars_in_scope as $descendant_id => $_type) {
            if (BranchWrites::isItemOf($descendant_id, $var_id)
                // the slot of an item bound by reference is what the references to it are tracked through
                && !isset($this->references_in_scope[$descendant_id])
                && !($this->referenced_counts[$descendant_id] ?? 0)
            ) {
                unset($this->vars_in_scope[$descendant_id]);
            }
        }
    }

    /**
     * The item may be under any key its offsets can be: the array holding it gets the type besides its own under
     * each of them. An array that can't hold the item anymore (one assigned since, empty) is left as it is.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function writeToArrayPossiblyHoldingItem(string $item_id, Union $type, Codebase $codebase): void
    {
        $parts = Reconciler::breakUpPathIntoParts($item_id);
        $first_bracket = array_search('[', $parts, true);

        if (!is_int($first_bracket) || $first_bracket === 0) {
            return;
        }

        $array_id = implode('', array_slice($parts, 0, $first_bracket));

        if (!isset($this->vars_in_scope[$array_id])) {
            return;
        }

        $keys = [];
        $changed_id = $item_id;

        for ($i = $first_bracket, $count = count($parts); $i < $count; $i += 3) {
            if ($parts[$i] !== '[' || !isset($parts[$i + 2]) || $parts[$i + 2] !== ']') {
                return;
            }

            $key = ArrayAssignmentAnalyzer::getLiteralKeyOfOffset($parts[$i + 1]);

            if ($key === null && $changed_id === $item_id) {
                // an item of unknown key may be any of the items cached there
                $changed_id = implode('', array_slice($parts, 0, $i));
            }

            $keys[] = $key;
        }

        if ($keys === []) {
            return;
        }

        $array_type = ArrayAssignmentAnalyzer::addToItemsUnderKeys(
            $this->vars_in_scope[$array_id],
            $keys,
            $type,
            $codebase,
        );

        if ($array_type === null) {
            return;
        }

        $this->vars_in_scope[$array_id] = $array_type;

        if ($changed_id !== $item_id) {
            $this->forgetDescendantsOf($changed_id);
        }
    }

    /**
     * The variable is bound to something else or released: what it was possibly still bound to is no longer
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function forgetReferencesPossiblyBound(string $var_id): void
    {
        foreach ($this->references_possibly_bound_to[$var_id] ?? [] as $target_id => $_) {
            $this->forgetReferencePossiblyBound($target_id, $var_id);
        }

        unset($this->references_possibly_bound_to[$var_id], $this->references_detached_by_blocks[$var_id]);
    }

    /**
     * The variable is assigned or released: the items and properties it held are gone, and with them what they were
     * possibly still bound to
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function forgetReferencesPossiblyBoundUnder(string $var_id): void
    {
        foreach ($this->references_possibly_bound_to as $descendant_id => $_) {
            if (BranchWrites::isItemOf($descendant_id, $var_id)) {
                $this->forgetReferencesPossiblyBound($descendant_id);
            }
        }
    }

    /**
     * The first node of the given code (closures, functions and classes excluded) that binds the variable to
     * something else or releases it: `$var = &...`, `[&$var] = ...`, `foreach (... as &$var)`, `unset($var)`,
     * `global $var`, `static $var`
     *
     * @param array<mixed> $nodes
     */
    private static function findReferenceRebinding(array $nodes, string $var_id): ?PhpParser\Node
    {
        $is_var = static fn(mixed $node): bool => $node instanceof PhpParser\Node\Expr\Variable
            && is_string($node->name)
            && '$' . $node->name === $var_id;

        foreach ($nodes as $node) {
            if (is_array($node)) {
                $rebinding = self::findReferenceRebinding($node, $var_id);

                if ($rebinding !== null) {
                    return $rebinding;
                }

                continue;
            }

            if (!$node instanceof PhpParser\Node
                || $node instanceof PhpParser\Node\Expr\Closure
                || $node instanceof PhpParser\Node\Expr\ArrowFunction
                || $node instanceof PhpParser\Node\Stmt\Function_
                || $node instanceof PhpParser\Node\Stmt\ClassLike
            ) {
                continue;
            }

            if (($node instanceof PhpParser\Node\Expr\AssignRef && $is_var($node->var))
                || ($node instanceof PhpParser\Node\ArrayItem && $node->byRef && $is_var($node->value))
                || ($node instanceof PhpParser\Node\Stmt\Foreach_ && $node->byRef && $is_var($node->valueVar))
                || ($node instanceof PhpParser\Node\Stmt\Unset_ && array_filter($node->vars, $is_var))
                || ($node instanceof PhpParser\Node\Stmt\Global_ && array_filter($node->vars, $is_var))
                || ($node instanceof PhpParser\Node\Stmt\Static_
                    && array_filter($node->vars, static fn(PhpParser\Node\StaticVar $v): bool => $is_var($v->var)))
            ) {
                return $node;
            }

            $rebinding = self::findReferenceRebinding(
                array_map(static fn(string $name): mixed => $node->{$name}, $node->getSubNodeNames()),
                $var_id,
            );

            if ($rebinding !== null) {
                return $rebinding;
            }
        }

        return null;
    }

    /**
     * @param array<string, Union> $new_vars_in_scope
     * @return array<string, Union>
     * @psalm-mutation-free
     */
    public function getRedefinedVars(array $new_vars_in_scope, bool $include_new_vars = false): array
    {
        $redefined_vars = [];

        foreach ($this->vars_in_scope as $var_id => $this_type) {
            if (!isset($new_vars_in_scope[$var_id])) {
                if ($include_new_vars) {
                    $redefined_vars[$var_id] = $this_type;
                }
                continue;
            }

            $new_type = $new_vars_in_scope[$var_id];

            if ($this_type !== $new_type && !$this_type->equals(
                $new_type,
                true,
                !($this_type->propagate_parent_nodes || $new_type->propagate_parent_nodes),
            )
            ) {
                $redefined_vars[$var_id] = $this_type;
            }
        }

        return $redefined_vars;
    }

    /**
     * @return list<string>
     * @psalm-mutation-free
     */
    public static function getNewOrUpdatedVarIds(Context $original_context, Context $new_context): array
    {
        $redefined_var_ids = [];

        foreach ($new_context->vars_in_scope as $var_id => $context_type) {
            if (!isset($original_context->vars_in_scope[$var_id])
                || ($original_context->assigned_var_ids[$var_id] ?? 0)
                    !== ($new_context->assigned_var_ids[$var_id] ?? 0)
                || !$original_context->vars_in_scope[$var_id]->equals($context_type)
            ) {
                $redefined_var_ids[] = $var_id;
            }
        }

        return $redefined_var_ids;
    }

    /**
     * `isset($foo->bar)` on an `object{bar?: string}` makes `$foo` an `object{bar: string}`. What is known of
     * `$foo->bar` is gone after an unset, an assignment or a call that makes the context forget properties,
     * and so is the narrowed property of the shape.
     *
     * @param bool $only_if_narrowed stop at the first shape that does not record the property as narrowed: it may be
     *     narrowed in a way the shape does not record, which matters only when something was known of the property
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function forgetNarrowedShapeProperty(string $property_var_id, bool $only_if_narrowed = false): void
    {
        $new_type = null;

        while (($divider = strrpos($property_var_id, '->')) !== false) {
            $var_id = substr($property_var_id, 0, $divider);
            $property_name = substr($property_var_id, $divider + 2);

            if (!isset($this->vars_in_scope[$var_id])) {
                return;
            }

            if ($this->widenNarrowedShapeProperty($var_id, $property_name, $new_type)) {
                // the shapes that hold the object still hold it: they get its new type, not the one they declare
                $new_type = $this->vars_in_scope[$var_id];
            } elseif ($only_if_narrowed) {
                return;
            } else {
                $new_type = null;
            }

            $property_var_id = $var_id;
        }
    }

    /**
     * @param ?Union $new_type null for the type the shape declares
     * @return bool whether a shape of the variable had the property narrowed
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function widenNarrowedShapeProperty(string $var_id, string $property_name, ?Union $new_type = null): bool
    {
        $type = $this->vars_in_scope[$var_id];
        $atomic_types = [];
        $changed = false;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TObjectWithProperties
                && isset($atomic_type->narrowed_from[$property_name])
            ) {
                $properties = $atomic_type->properties;
                $properties[$property_name] = $new_type ?? $atomic_type->narrowed_from[$property_name];
                $narrowed_from = $atomic_type->narrowed_from;

                if ($new_type === null) {
                    unset($narrowed_from[$property_name]);
                }

                $atomic_type = $atomic_type->setProperties($properties)->setNarrowedFrom($narrowed_from);
                $changed = true;
            }

            $atomic_types[] = $atomic_type;
        }

        if ($changed) {
            $this->vars_in_scope[$var_id] = $type->setTypes($atomic_types);
        }

        return $changed;
    }

    /**
     * The offsets of the array are read again: that they were read is not true of what it holds next
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function forgetNullArrayOffsets(string $array_var_id): void
    {
        foreach ($this->null_array_offsets_read as $offset_id => $_) {
            if (str_starts_with($offset_id, $array_var_id . '[')) {
                unset($this->null_array_offsets_read[$offset_id]);
            }
        }
    }

    /**
     * Past a branch that can fall through, only the offsets it still knows to have been read were read
     *
     * @psalm-capabilities read-props|write-this-props
     */
    public function intersectNullArrayOffsets(Context $branch): void
    {
        $this->null_array_offsets_read = array_intersect_key(
            $this->null_array_offsets_read,
            $branch->null_array_offsets_read,
        );
    }

    /**
     * Past a branch that can fall through, only the references it still knows to have been released were released
     *
     * @internal
     * @psalm-external-mutation-free
     */
    public function intersectReleasedReferences(Context $branch): void
    {
        $this->released_references = array_intersect_key($this->released_references, $branch->released_references);
    }

    public function remove(string $remove_var_id, bool $removeDescendents = true): void
    {
        $existing_type = null;

        if (isset($this->vars_in_scope[$remove_var_id])) {
            $this->forgetNarrowedShapeProperty($remove_var_id);
            $existing_type = $this->vars_in_scope[$remove_var_id];
            unset($this->vars_in_scope[$remove_var_id]);
        }

        // detached first: what the variable was bound to by reference keeps its value
        $this->removePossibleReference($remove_var_id);
        $this->forgetReferencesPossiblyBoundUnder($remove_var_id);

        if ($existing_type && $removeDescendents) {
            $this->removeDescendents($remove_var_id, $existing_type);
        }

        unset($this->vars_possibly_in_scope[$remove_var_id], $this->null_array_offsets_read[$remove_var_id]);
        $this->forgetNullArrayOffsets($remove_var_id);

        // `$o->{$p}` is also removed when `$p` changes, which changes no property
        if (!str_ends_with($remove_var_id, '}')) {
            $this->forgetPropertiesAliasedBy($remove_var_id);
        }
    }

    /**
     * The variable the reference chain from $var_id ends at
     *
     * @internal
     * @psalm-mutation-free
     */
    public function getReferencedVarId(string $var_id): string
    {
        $seen = [];

        while (isset($this->references_in_scope[$var_id]) && !isset($seen[$var_id])) {
            $seen[$var_id] = true;
            $var_id = $this->references_in_scope[$var_id];
        }

        return $var_id;
    }

    /**
     * Remove a variable from the context which might be a reference to another variable, or
     * referenced by another variable. Leaves the variable as possibly-in-scope, unlike remove().
     *
     * @psalm-external-mutation-free
     */
    public function removePossibleReference(string $remove_var_id): void
    {
        $had_references = $this->references_in_scope !== [];

        $this->detachReferencesTo($remove_var_id);
        if (isset($this->references_in_scope[$remove_var_id])) {
            $this->decrementReferenceCount($remove_var_id);
        }
        $this->forgetReferencesPossiblyBound($remove_var_id);
        unset(
            $this->vars_in_scope[$remove_var_id],
            $this->cond_referenced_var_ids[$remove_var_id],
            $this->referenced_counts[$remove_var_id],
            $this->references_in_scope[$remove_var_id],
            $this->references_to_external_scope[$remove_var_id],
        );

        // another context may hold the PHP references of the variables too, and __clone() only separates the variables
        // of a context with references
        if ($had_references && $this->references_in_scope === []) {
            $this->vars_in_scope = self::copyVarsWithoutReferences($this->vars_in_scope);
        }
    }

    /**
     * The variable goes out of scope or is bound to something else: the references to it are still bound to each other,
     * and to the variable it was a reference to.
     *
     * @internal
     * @psalm-external-mutation-free
     */
    public function detachReferencesTo(string $var_id): void
    {
        if (!($this->referenced_counts[$var_id] ?? 0)) {
            return;
        }

        $references = array_keys($this->references_in_scope, $var_id, true);
        unset($this->referenced_counts[$var_id]);

        if ($references === []) {
            return;
        }

        $referenced_id = $this->references_in_scope[$var_id] ?? null;

        if ($referenced_id === null) {
            // the first one becomes the variable the other ones reference
            $referenced_id = array_shift($references);
            unset($this->references_in_scope[$referenced_id]);
        }

        foreach ($references as $reference_id) {
            $this->references_in_scope[$reference_id] = $referenced_id;
            $this->referenced_counts[$referenced_id] = ($this->referenced_counts[$referenced_id] ?? 0) + 1;
        }
    }

    /**
     * Decrement the reference count of the variable that $ref_id is referring to. This needs to
     * be done before $ref_id is changed to no longer reference its currently referenced variable,
     * for example by unsetting, reassigning to another reference, or being shadowed by a global.
     *
     * @psalm-external-mutation-free
     */
    public function decrementReferenceCount(string $ref_id): void
    {
        if (!isset($this->referenced_counts[$this->references_in_scope[$ref_id]])) {
            throw new InvalidArgumentException("$ref_id is not a reference");
        }
        $reference_count = $this->referenced_counts[$this->references_in_scope[$ref_id]];
        if ($reference_count < 1) {
            throw new RuntimeException("Incorrect referenced count found");
        }
        --$reference_count;
        $this->referenced_counts[$this->references_in_scope[$ref_id]] = $reference_count;
    }

    /**
     * @param Clause[]             $clauses
     * @param array<string, mixed> $changed_var_ids
     * @return array{list<Clause>, list<Clause>}
     * @psalm-pure
     */
    public static function removeReconciledClauses(array $clauses, array $changed_var_ids): array
    {
        $included_clauses = [];
        $rejected_clauses = [];

        foreach ($clauses as $c) {
            if ($c->wedge) {
                $included_clauses[] = $c;
                continue;
            }

            foreach ($c->possibilities as $key => $_) {
                if (isset($changed_var_ids[$key])) {
                    $rejected_clauses[] = $c;
                    continue 2;
                }
            }

            $included_clauses[] = $c;
        }

        return [$included_clauses, $rejected_clauses];
    }

    /**
     * @param  Clause[]               $clauses
     * @param  bool                   $value_changed false when the variable is only narrowed: the comparisons with
     *                                               it still hold
     * @return list<Clause>
     */
    public static function filterClauses(
        string $remove_var_id,
        array $clauses,
        ?Union $new_type = null,
        ?StatementsAnalyzer $statements_analyzer = null,
        bool $value_changed = true,
    ): array {
        if ($clauses === []) {
            return [];
        }

        $new_type_string = null;
        $clauses_to_keep = [];

        foreach ($clauses as $clause) {
            foreach ($clause->possibilities as $var_id => $_) {
                if (ExpressionIdentifier::dependsOnVar($var_id, $remove_var_id)) {
                    continue 2;
                }
            }

            if ($value_changed && $clause->comparesWith($remove_var_id)) {
                continue;
            }

            if (!isset($clause->possibilities[$remove_var_id])) {
                $clauses_to_keep[] = $clause->calculateNegation();
                continue;
            }

            $new_type_string ??= $new_type ? $new_type->getId() : '';

            if (count($clause->possibilities[$remove_var_id]) === 1
                && isset($clause->possibilities[$remove_var_id][$new_type_string])
            ) {
                $clauses_to_keep[] = $clause->calculateNegation();
            } elseif ($statements_analyzer &&
                $new_type &&
                !$new_type->hasMixed()
                // the types don't say whether the variable is set
                && !$new_type->possibly_undefined
                && !$new_type->possibly_undefined_from_try
            ) {
                // if the clause contains any possibilities that would be altered
                // by the new type
                foreach ($clause->possibilities[$remove_var_id] as $assertion) {
                    $result_type = AssertionReconciler::reconcile(
                        $assertion,
                        $new_type,
                        null,
                        $statements_analyzer,
                        false,
                        [],
                        null,
                        [],
                        $failed_reconciliation,
                    );

                    if ($result_type->getId() !== $new_type_string) {
                        continue 2;
                    }

                    // the assertion not narrowing the new type doesn't mean it holds for every value of it
                    // (truthy on int): it does when its negation can't hold for any
                    $negated_result_type = AssertionReconciler::reconcile(
                        $assertion->getNegation(),
                        $new_type,
                        null,
                        $statements_analyzer,
                        false,
                        [],
                        null,
                        [],
                        $failed_reconciliation,
                    );

                    // an impossible assertion may be reconciled to the asserted type instead of never: no value of the
                    // new type is then left
                    if (!$negated_result_type->isNever()
                        && $failed_reconciliation !== Reconciler::RECONCILIATION_EMPTY
                        && UnionTypeComparator::isContainedBy(
                            $statements_analyzer->codebase,
                            $negated_result_type,
                            $new_type,
                        )
                    ) {
                        continue 2;
                    }
                }

                $clauses_to_keep[] = $clause->calculateNegation();
            }
        }

        return $clauses_to_keep;
    }

    /**
     * The clauses that still hold after a branch analysed in $branch_context assigned $assigned_var_ids
     *
     * @param  list<Clause>       $clauses
     * @param  array<string, int> $assigned_var_ids
     * @return list<Clause>
     */
    public static function filterClausesOfAssignedVars(
        array $clauses,
        array $assigned_var_ids,
        Context $branch_context,
        StatementsAnalyzer $statements_analyzer,
    ): array {
        foreach ($assigned_var_ids as $var_id => $_) {
            foreach ([$var_id, ...$branch_context->getVarsBoundTo($var_id)] as $changed_var_id) {
                $clauses = self::filterClauses(
                    $changed_var_id,
                    $clauses,
                    $branch_context->vars_in_scope[$var_id] ?? null,
                    $statements_analyzer,
                );
            }
        }

        return $clauses;
    }

    /**
     * The stamp of the latest change of a variable in any scope: what is recorded with it holds as long as
     * $parent_remove_vars has no later stamp for a variable it depends on
     *
     * @internal
     * @psalm-capabilities read-globals
     */
    public static function getLatestRemovalStamp(): int
    {
        return self::$clause_removal_count;
    }

    /**
     * Whether an isset() or a property_exists() that holds here found the undeclared property (see
     * ExpressionIdentifier::getFoundPropertyId()), and neither its object nor the variable that names it changed
     * since, nor was the property unset: here or, as $parent_remove_vars tells, in a scope nested in this one
     *
     * @internal
     * @psalm-mutation-free
     */
    public function hasFoundProperty(string $property_var_id): bool
    {
        $found_id = ExpressionIdentifier::getFoundPropertyId($property_var_id);
        $found_at = $this->getCheckStamp($found_id);

        if ($found_at === null) {
            return false;
        }

        // an unset() of the property, or of one of the same object when the name of either is in a variable
        // (`$o->{$p}`): it may have been this one
        $divider = (int) strrpos($property_var_id, '->');
        $unset_prefix = '#unset ' . substr($property_var_id, 0, $divider + 2);
        $name = substr($property_var_id, $divider + 2);

        foreach ($this->parent_remove_vars as $changed_var_id => $changed_at) {
            if ($changed_at <= $found_at) {
                continue;
            }

            if ($changed_var_id === '#unset *') {
                return false;
            }

            if (str_starts_with($changed_var_id, $unset_prefix)) {
                $unset_name = substr($changed_var_id, strlen($unset_prefix));

                if ($unset_name === $name || str_starts_with($unset_name, '{') || str_starts_with($name, '{')) {
                    return false;
                }
            } elseif (ExpressionIdentifier::dependsOnVar($found_id, $changed_var_id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a check showed that $haystack_id contains the needle of $comparand (see
     * ExpressionIdentifier::getContainedComparand()), and neither changed since
     *
     * @internal
     * @psalm-capabilities read-props
     */
    public function containsNeedle(string $haystack_id, string $comparand): bool
    {
        $contained_id = ExpressionIdentifier::getContainedId($haystack_id, $comparand);
        $found_at = $contained_id !== null ? $this->getCheckStamp($contained_id) : null;

        if ($contained_id === null || $found_at === null) {
            return false;
        }

        foreach ($this->parent_remove_vars as $changed_var_id => $changed_at) {
            if ($changed_at > $found_at && ExpressionIdentifier::dependsOnVar($contained_id, $changed_var_id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The stamp of the check recorded under $check_id, the oldest one when the branches that reach here each made
     * their own. Null when the check may not have been made.
     *
     * @psalm-mutation-free
     */
    private function getCheckStamp(string $check_id): ?int
    {
        $check = $this->vars_in_scope[$check_id] ?? null;

        if ($check === null || $check->possibly_undefined || $check->possibly_undefined_from_try) {
            return null;
        }

        $checked_at = null;

        foreach ($check->getAtomicTypes() as $stamp) {
            if (!$stamp instanceof TLiteralInt) {
                return null;
            }

            $checked_at = $checked_at === null ? $stamp->value : min($checked_at, $stamp->value);
        }

        return $checked_at;
    }

    /**
     * The property was unset: `#unset <property id>` is a stamp in $parent_remove_vars, which the scopes around
     * this one get as they get the stamps of the variables it changed, so that hasFoundProperty() no longer holds
     * in them either
     *
     * @internal
     */
    public function forgetFoundProperty(string $property_var_id): void
    {
        if (str_contains($property_var_id, '->')) {
            $this->parent_remove_vars['#unset ' . $property_var_id] = ++self::$clause_removal_count;
        }
    }

    /**
     * The variables bound to it by reference, which change with it
     *
     * @return list<string>
     * @psalm-mutation-free
     */
    public function getVarsBoundTo(string $var_id): array
    {
        if ($this->references_in_scope === []) {
            return [];
        }

        $referenced_var_id = $this->references_in_scope[$var_id] ?? $var_id;
        $bound_var_ids = $referenced_var_id !== $var_id ? [$referenced_var_id] : [];

        foreach ($this->references_in_scope as $reference_id => $target_id) {
            if ($target_id === $referenced_var_id
                && $reference_id !== $var_id
                && $reference_id !== $referenced_var_id
            ) {
                $bound_var_ids[] = $reference_id;
            }
        }

        return $bound_var_ids;
    }

    /**
     * Whether the item (`$a[$k]`) is still the one the last write recorded in $arrays_before_item_writes wrote to: it
     * is known since, or neither it nor its key was stamped in $parent_remove_vars. The write in progress stamps the
     * array too. Assigning the array or the key drops the record, see removeDescendents()
     *
     * @internal
     * @psalm-mutation-free
     */
    public function isItemOfItsLastWrite(string $item_var_id): bool
    {
        if (!isset($this->arrays_before_item_writes[$item_var_id])) {
            return false;
        }

        if (isset($this->vars_in_scope[$item_var_id]) && !$this->vars_in_scope[$item_var_id]->possibly_undefined) {
            return true;
        }

        $stamps = $this->arrays_before_item_writes[$item_var_id][3];

        foreach ($this->parent_remove_vars as $var_id => $stamp) {
            if (($stamps[$var_id] ?? null) !== $stamp
                && ($var_id === $item_var_id
                    || (!str_starts_with($item_var_id, $var_id)
                        && ExpressionIdentifier::dependsOnVar($item_var_id, $var_id)))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param bool $is_written whether the variable was written here, not only narrowed or changed in a nested scope,
     *                         which tells what it wrote with a stamp of its own
     */
    public function removeVarFromConflictingClauses(
        string $remove_var_id,
        ?Union $new_type = null,
        ?StatementsAnalyzer $statements_analyzer = null,
        bool $is_written = true,
    ): void {
        $this->markChanged($remove_var_id, ++self::$clause_removal_count);

        if (self::isChangeStampId($remove_var_id)) {
            return;
        }

        $this->clauses = self::filterClauses($remove_var_id, $this->clauses, $new_type, $statements_analyzer);

        if ($is_written) {
            $this->forgetTypeReadFrom($remove_var_id);
        }

        foreach ($this->getVarsBoundTo($remove_var_id) as $bound_var_id) {
            if ($is_written) {
                $this->forgetTypeReadFrom($bound_var_id);
            }

            $this->clauses = self::filterClauses($bound_var_id, $this->clauses, $new_type, $statements_analyzer);
            $this->parent_remove_vars[$bound_var_id] = ++self::$clause_removal_count;
        }
    }

    /**
     * Whether an id of $parent_remove_vars stamps an unset() (`#unset ...`), the release of the keys or the count of
     * a list (`#key ...`, `#keys ...`, `#keycount ...`) or a write that makes a kept type stale (`#type ...`): no
     * variable or clause has such an id
     *
     * @psalm-pure
     */
    private static function isChangeStampId(string $id): bool
    {
        return str_starts_with($id, '#unset ') || str_starts_with($id, '#key') || str_starts_with($id, '#type ');
    }

    /**
     * Whether the dynamic member access may name one of the properties being forgotten
     *
     * @param non-empty-list<string> $written_names
     * @psalm-capabilities read-props
     */
    private function dynamicPropertyMayBeOneOf(string $member, array $written_names): bool
    {
        if (!str_ends_with($member, '}')) {
            return true;
        }

        $selector = substr($member, 1, -1);

        if (isset($this->references_in_scope[$selector])
            || ($this->referenced_counts[$selector] ?? 0) > 0
            || isset($this->references_possibly_bound_to[$selector])
        ) {
            return true;
        }

        $name_type = $this->vars_in_scope[$selector] ?? null;

        if ($name_type === null) {
            return true;
        }

        $names = ExpressionIdentifier::getLiteralPropertyNames($name_type);

        // empty when the names are unknown
        return $names === [] || array_intersect($written_names, $names) !== [];
    }

    /**
     * `$o->{$p}` is one of the properties `$p` names: a change of one of those properties of `$o` changes it (of any
     * property when the names are unknown), and a change of it changes the properties `$p` names (any property of
     * `$o` when those are unknown)
     *
     * @param Union|null $assigned_type what `$o->{$p}` was set to, null when it was unset: each property `$p` names
     *     may now hold it
     */
    public function forgetPropertiesAliasedBy(string $property_var_id, ?Union $assigned_type = null): void
    {
        $divider = strrpos($property_var_id, '->');

        if ($divider === false || strcspn($property_var_id, '[]', $divider) !== strlen($property_var_id) - $divider) {
            return;
        }

        $prefix = substr($property_var_id, 0, $divider + 2);
        $property_name = substr($property_var_id, $divider + 2);
        $is_dynamic = str_starts_with($property_name, '{');

        $name_type = $is_dynamic ? $this->vars_in_scope[substr($property_name, 1, -1)] ?? null : null;
        $named = $name_type !== null ? ExpressionIdentifier::getLiteralPropertyNames($name_type) : [];

        foreach ($named as $name) {
            $this->forgetAliasedProperty($prefix . $name, $assigned_type);
        }

        // a property with a name only aliases the dynamic ones (`$o->{$p}`)
        if (!$is_dynamic && !$this->hasIdStartingWith($prefix . '{')) {
            return;
        }

        $aliased_ids = [];

        foreach ($this->getKnownVarIds() as $var_id) {
            if (!str_starts_with($var_id, $prefix)) {
                continue;
            }

            $rest = substr($var_id, strlen($prefix));
            $member = substr($rest, 0, strcspn($rest, '-['));

            if ($member !== ''
                && $member !== $property_name
                && !str_ends_with($member, ')')
                && (($is_dynamic && $named === [])
                    || (str_starts_with($member, '{')
                        && $this->dynamicPropertyMayBeOneOf($member, $is_dynamic ? $named : [$property_name])))
            ) {
                $aliased_ids[$prefix . $member] = true;
            }
        }

        foreach ($aliased_ids as $aliased_id => $_) {
            $this->forgetAliasedProperty($aliased_id);
        }
    }

    /**
     * @param Union|null $assigned_type what the property may now hold besides its type, null to forget its type
     */
    private function forgetAliasedProperty(string $property_var_id, ?Union $assigned_type = null): void
    {
        foreach ($this->vars_in_scope as $var_id => $type) {
            if ($var_id === $property_var_id && $assigned_type !== null) {
                $this->vars_in_scope[$var_id] = Type::combineUnionTypes($type, $assigned_type);
            } elseif ($var_id === $property_var_id || BranchWrites::isItemOf($var_id, $property_var_id)) {
                unset($this->vars_in_scope[$var_id]);
            }
        }

        $this->clauses = self::filterClauses($property_var_id, $this->clauses);
        $this->parent_remove_vars[$property_var_id] = ++self::$clause_removal_count;
    }

    /**
     * The ids of the variables in scope and of those the clauses assert on
     *
     * @internal
     * @return list<string>
     * @psalm-mutation-free
     */
    public function getKnownVarIds(): array
    {
        $var_ids = array_keys($this->vars_in_scope);

        foreach ($this->clauses as $clause) {
            foreach ($clause->possibilities as $var_id => $_) {
                $var_ids[] = $var_id;
            }
        }

        return $var_ids;
    }

    /**
     * Whether a variable in scope or one a clause asserts on has an id starting with $prefix
     *
     * @psalm-mutation-free
     */
    private function hasIdStartingWith(string $prefix): bool
    {
        foreach ($this->vars_in_scope as $var_id => $_) {
            if (str_starts_with($var_id, $prefix)) {
                return true;
            }
        }

        foreach ($this->clauses as $clause) {
            foreach ($clause->possibilities as $var_id => $_) {
                if (str_starts_with($var_id, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The properties and offsets known here that $branch_context, a way to the code after this one, forgot since the
     * stamps $parent_remove_vars were taken: it assigned their object or array. A property it only narrowed the object
     * of, which the narrowing dropped, is not forgotten.
     *
     * @internal
     * @param array<string, int> $parent_remove_vars the stamps before the branch
     * @return list<string>
     * @psalm-mutation-free
     */
    public function getItemsForgottenIn(Context $branch_context, array $parent_remove_vars): array
    {
        if ($branch_context->parent_remove_vars === $parent_remove_vars) {
            return [];
        }

        $forgotten = [];

        foreach ($this->vars_in_scope as $var_id => $_) {
            if (!isset($branch_context->vars_in_scope[$var_id])
                && (str_contains($var_id, '->') || str_contains($var_id, '['))
                && IfElseAnalyzer::isForgottenSince(
                    $branch_context->parent_remove_vars,
                    $parent_remove_vars,
                    $var_id,
                    isset($branch_context->vars_possibly_in_scope[$var_id]),
                )
            ) {
                $forgotten[] = $var_id;
            }
        }

        return $forgotten;
    }

    /**
     * A key of a list (the one of `array_key_last()`, of a foreach) is a key the list has only as long as the list
     * is the one it was taken from: the types of the variables bound to $list_var_id are free of the binding once
     * the list is assigned, passed by reference, unset from or forgotten. A write under one of its offsets keeps it.
     * The keys of `$a[$i]` are released with those of `$a`, and once `$i` changes. The count of a list (see
     * CountReturnTypeProvider) is its count only until an item may have been added: $count_only releases only that,
     * as its keys stay its keys.
     *
     * $parent_remove_vars tells the scopes around this one, with the stamp of `#keys <list id>` when the list changed,
     * of `#keycount <list id>` when it may have grown and of `#key <variable id> <list id>` when only that variable no
     * longer holds a key of it.
     */
    public function releaseKeysBoundToList(string $list_var_id, bool $count_only = false): void
    {
        if ($this->list_key_bound_lists === []) {
            return;
        }

        $changed_var_ids = [$list_var_id, ...$this->getVarsBoundTo($list_var_id)];

        foreach ($this->list_key_bound_lists as $bound_list_var_id => $_) {
            foreach ($changed_var_ids as $changed_var_id) {
                if ($bound_list_var_id === $changed_var_id
                    || ExpressionIdentifier::dependsOnVar($bound_list_var_id, $changed_var_id)
                ) {
                    foreach ($this->vars_in_scope as $var_id => $type) {
                        if (self::hasKeyOfList($type, $bound_list_var_id, $count_only)) {
                            $this->vars_in_scope[$var_id] = self::withoutKeyOfList(
                                $type,
                                $bound_list_var_id,
                                $count_only,
                            );
                        }
                    }

                    if ($count_only) {
                        $this->parent_remove_vars['#keycount ' . $bound_list_var_id] = ++self::$clause_removal_count;
                    } else {
                        $this->releaseKeysOfListInClauses($bound_list_var_id);
                        $this->parent_remove_vars['#keys ' . $bound_list_var_id] = ++self::$clause_removal_count;
                    }

                    break;
                }
            }
        }
    }

    /**
     * Releases the keys a scope analysed in a clone of this context released (see releaseKeysBoundToList())
     *
     * @internal
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function releaseKeysReleasedIn(Context $nested_context): void
    {
        $this->releaseKeysReleasedOn(
            $nested_context->list_key_bound_lists,
            [[$nested_context->parent_remove_vars, $nested_context->vars_in_scope]],
        );
    }

    /**
     * Releases the keys released on one of the paths that lead here, each with its $parent_remove_vars and
     * $vars_in_scope, but for those of the variables that hold a key of the list again where that path ends
     *
     * @internal
     * @param array<string, true> $list_var_ids the lists a key was taken from on the paths
     * @param list<array{array<string, int>, array<string, Union>}> $paths
     * @param array<string, int>|null $parent_remove_vars what this context had before the paths, if it changed since
     * @return bool whether a variable in scope had such a key
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function releaseKeysReleasedOn(array $list_var_ids, array $paths, ?array $parent_remove_vars = null): bool
    {
        if ($list_var_ids === []) {
            return false;
        }

        $parent_remove_vars ??= $this->parent_remove_vars;
        $this->list_key_bound_lists += $list_var_ids;
        $has_released = false;

        foreach ($paths as [$path_remove_vars, $path_vars_in_scope]) {
            $released_ids = [];

            foreach ($path_remove_vars as $id => $stamp) {
                if ($stamp > ($parent_remove_vars[$id] ?? 0) && str_starts_with($id, '#key')) {
                    $released_ids[$id] = true;
                    $this->parent_remove_vars[$id] = max($stamp, $this->parent_remove_vars[$id] ?? 0);
                }
            }

            if ($released_ids === []) {
                continue;
            }

            foreach ($list_var_ids as $list_var_id => $_) {
                if (isset($released_ids['#keys ' . $list_var_id])) {
                    $this->releaseKeysOfListInClauses($list_var_id);
                }
            }

            foreach ($this->vars_in_scope as $var_id => $type) {
                foreach ($list_var_ids as $list_var_id => $_) {
                    if ((isset($released_ids['#keys ' . $list_var_id])
                            || isset($released_ids['#key ' . $var_id . ' ' . $list_var_id]))
                        && self::hasKeyOfList($type, $list_var_id)
                        && (!isset($path_vars_in_scope[$var_id])
                            || !self::hasKeyOfList($path_vars_in_scope[$var_id], $list_var_id))
                    ) {
                        $type = self::withoutKeyOfList($type, $list_var_id);
                        $this->vars_in_scope[$var_id] = $type;
                        $has_released = true;
                    }

                    if (isset($released_ids['#keycount ' . $list_var_id])
                        && self::hasKeyOfList($type, $list_var_id, true)
                        && (!isset($path_vars_in_scope[$var_id])
                            || !self::hasKeyOfList($path_vars_in_scope[$var_id], $list_var_id, true))
                    ) {
                        $type = self::withoutKeyOfList($type, $list_var_id, true);
                        $this->vars_in_scope[$var_id] = $type;
                        $has_released = true;
                    }
                }
            }
        }

        return $has_released;
    }

    /**
     * A remembered comparison with a key of the list (`$same = $n === $i`) no longer says that the variable compared
     * holds a key of it
     *
     * @psalm-external-mutation-free
     */
    private function releaseKeysOfListInClauses(string $list_var_id): void
    {
        foreach ($this->clauses as $clause_key => $clause) {
            foreach ($clause->possibilities as $var_id => $assertions) {
                $released = false;

                foreach ($assertions as $assertion_key => $assertion) {
                    $atomic_type = $assertion->getAtomicType();

                    if ($atomic_type !== null && self::hasKeyOfList($atomic_type, $list_var_id)) {
                        $assertions[$assertion_key] = $assertion->setAtomicType(
                            self::withoutKeyOfList($atomic_type, $list_var_id),
                        );
                        $released = true;
                    }
                }

                if ($released) {
                    $clause = $clause->withVarPossibilities($var_id, $assertions);
                    assert($clause !== null);
                    $this->clauses[$clause_key] = $clause;
                }
            }
        }
    }

    /**
     * @psalm-pure
     */
    private static function hasKeyOfList(TypeNode $type, string $list_var_id, bool $count_only = false): bool
    {
        return (new KeyOfListFinder($list_var_id, $count_only))->isIn($type);
    }

    /**
     * @template T of TypeNode
     * @param T $type
     * @return T
     * @psalm-pure
     * @psalm-suppress ImpureMethodCall KeyOfListReleaser clones what it changes
     */
    private static function withoutKeyOfList(TypeNode $type, string $list_var_id, bool $count_only = false): TypeNode
    {
        (new KeyOfListReleaser($list_var_id, $count_only))->traverse($type);

        return $type;
    }

    /**
     * The type a variable holds once $type is assigned to it: the key of a list the variable itself gives the id of
     * (`$i = array_key_last($a[$i])`) is no key of the list that id stands for afterwards. The scopes around this one
     * are told that the variable no longer holds the key it had.
     *
     * @internal
     */
    public function assignKeyOfList(string $var_id, Union $type): Union
    {
        foreach ($this->list_key_bound_lists as $list_var_id => $_) {
            if (ExpressionIdentifier::dependsOnVar($list_var_id, $var_id) && self::hasKeyOfList($type, $list_var_id)) {
                $type = self::withoutKeyOfList($type, $list_var_id);
            }

            if (isset($this->vars_in_scope[$var_id])
                && self::hasKeyOfList($this->vars_in_scope[$var_id], $list_var_id)
                && !self::hasKeyOfList($type, $list_var_id)
            ) {
                $this->parent_remove_vars['#key ' . $var_id . ' ' . $list_var_id] = ++self::$clause_removal_count;
            }
        }

        return $type;
    }

    /**
     * Drops the clauses about the variables a nested scope, analysed in a clone of this context, changed. Inside a
     * condition, the clauses are only marked as changed: the condition is checked against them for paradoxes
     * first, and its analyser drops them afterwards (see removeClausesOfVarsChangedSince()).
     *
     * With $statements_analyzer, the nested scope must only lead here from its end (an if branch): the clauses that
     * still hold for the types it leaves are kept.
     */
    public function removeClausesOfVarsChangedIn(
        Context $nested_context,
        ?StatementsAnalyzer $statements_analyzer = null,
    ): void {
        $this->releaseKeysReleasedIn($nested_context);

        foreach ($nested_context->parent_remove_vars as $var_id => $stamp) {
            // an older stamp than this context's is one the nested scope was cloned with before a sibling scope
            // changed the variable (an else after its if), not a change of its own
            if ($stamp > ($this->parent_remove_vars[$var_id] ?? 0)) {
                // the nested scope may have written to other items of the array
                foreach ($this->arrays_before_item_writes as $item_var_id => [,, $array_var_id]) {
                    if ($array_var_id === $var_id) {
                        unset($this->arrays_before_item_writes[$item_var_id]);
                    }
                }

                if ($this->inside_conditional) {
                    $this->markChanged($var_id, $stamp);
                } elseif ($statements_analyzer) {
                    $this->removeVarFromConflictingClauses(
                        $var_id,
                        $nested_context->vars_in_scope[$var_id] ?? null,
                        $statements_analyzer,
                        false,
                    );
                } else {
                    $this->removeVarFromConflictingClauses($var_id, is_written: false);
                }
            }
        }
    }

    /**
     * Drops the clauses about the variables a nested scope changed with the stamps $parent_remove_vars, as
     * removeClausesOfVarsChangedIn() does with those it ends with
     *
     * @param array<string, int> $parent_remove_vars
     * @internal
     */
    public function removeClausesOfVarsChangedWith(array $parent_remove_vars): void
    {
        foreach ($parent_remove_vars as $var_id => $stamp) {
            if ($stamp > ($this->parent_remove_vars[$var_id] ?? 0)) {
                if ($this->inside_conditional) {
                    $this->markChanged($var_id, $stamp);
                } else {
                    $this->removeVarFromConflictingClauses($var_id, is_written: false);
                }
            }
        }
    }

    /**
     * Marks what a nested scope changed as changed here, without dropping the clauses about it
     *
     * @param array<string, int> $parent_remove_vars the stamps of the nested scope
     * @internal
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function markVarsChangedWith(array $parent_remove_vars): void
    {
        foreach ($parent_remove_vars as $var_id => $stamp) {
            if (($this->parent_remove_vars[$var_id] ?? null) !== $stamp) {
                $this->markChanged($var_id, $stamp);
            }
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function markChanged(string $var_id, int $stamp): void
    {
        $this->parent_remove_vars[$var_id] = $stamp;
        $this->forgetTypesMadeStale($var_id, $stamp);
    }

    /**
     * Drops the clauses about the variables changed since $parent_remove_vars was taken from this context
     *
     * @param array<string, int> $parent_remove_vars
     */
    public function removeClausesOfVarsChangedSince(array $parent_remove_vars): void
    {
        if ($this->inside_conditional) {
            return;
        }

        foreach ($this->parent_remove_vars as $var_id => $stamp) {
            // the keys of a list are released where the list changes
            if (($parent_remove_vars[$var_id] ?? null) !== $stamp && !str_starts_with($var_id, '#key')) {
                $this->removeVarFromConflictingClauses($var_id, is_written: false);
            }
        }
    }

    /**
     * Calculates the negations of the clauses, as filterClauses() does with those it keeps: the ones it keeps from now
     * on are the same objects, which getClausesForNextOperand() tells from the new ones
     *
     * @internal
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function calculateClauseNegations(): void
    {
        foreach ($this->clauses as $i => $clause) {
            $negated_clause = $clause->calculateNegation();

            // the clauses are shared with clones: writing the same clause back would copy them
            if ($negated_clause !== $clause) {
                $this->clauses[$i] = $negated_clause;
            }
        }
    }

    /**
     * The clauses of this context without those of $previous_clauses about a variable changed since
     * $previous_remove_vars: inside a condition they are only marked as changed (see removeClausesOfVarsChangedIn()),
     * but they don't hold for the operand evaluated next. calculateClauseNegations() is called before the clauses are
     * taken.
     *
     * @internal
     * @param list<Clause> $previous_clauses
     * @param array<string, int> $previous_remove_vars
     * @return list<Clause>
     */
    public function getClausesForNextOperand(array $previous_clauses, array $previous_remove_vars): array
    {
        $changed_vars = array_diff_assoc($this->parent_remove_vars, $previous_remove_vars);

        if ($changed_vars === []) {
            return $this->clauses;
        }

        $clauses = [];

        foreach ($this->clauses as $clause) {
            // an equal clause that isn't the same object was added by an assignment, about the new value
            if (in_array($clause, $previous_clauses, true)) {
                foreach ($changed_vars as $var_id => $_) {
                    if (self::filterClauses($var_id, [$clause]) === []) {
                        continue 2;
                    }
                }
            }

            $clauses[] = $clause;
        }

        return $clauses;
    }

    /**
     * Applies what a branch that may have been skipped, analysed in a clone of this context, changed since it had
     * the stamps $parent_remove_vars: the types it wrote are combined with the ones here, and what it forgot is
     * forgotten here too
     *
     * @param array<string, int> $parent_remove_vars
     * @internal
     */
    public function mergeChangesOfPossiblySkippedBranch(
        Context $branch,
        array $parent_remove_vars,
        Codebase $codebase,
    ): void {
        if ($branch->has_returned) {
            return;
        }

        foreach ($branch->parent_remove_vars as $changed_var_id => $stamp) {
            if (($parent_remove_vars[$changed_var_id] ?? null) === $stamp) {
                continue;
            }

            if (self::isChangeStampId($changed_var_id)) {
                $this->forgetTypesMadeStale($changed_var_id, $stamp);
                continue;
            }

            foreach ($this->vars_in_scope as $var_id => $type) {
                // a write to an item changes the array or object that holds it too
                if ($var_id !== $changed_var_id
                    && !BranchWrites::isItemOf($var_id, $changed_var_id)
                    && !BranchWrites::isItemOf($changed_var_id, $var_id)
                ) {
                    continue;
                }

                if (!isset($branch->vars_in_scope[$var_id])) {
                    $this->remove($var_id, false);
                    $this->vars_possibly_in_scope[$var_id] = true;
                } elseif ($branch->vars_in_scope[$var_id] === $type) {
                    continue;
                } elseif (UnionTypeComparator::isContainedBy($codebase, $branch->vars_in_scope[$var_id], $type)) {
                    // a narrower type (a mixed argument coerced to its parameter type) adds nothing but its data flow
                    $this->vars_in_scope[$var_id] = $type->addParentNodes(
                        $branch->vars_in_scope[$var_id]->parent_nodes,
                    );
                } else {
                    $this->vars_in_scope[$var_id] = Type::combineUnionTypes(
                        $type,
                        $branch->vars_in_scope[$var_id],
                        $codebase,
                    );
                }
            }
        }

        $this->releaseKeysReleasedIn($branch);

        // a variable the branch defined first is only possibly defined where the branch may have been skipped
        foreach ($branch->assigned_var_ids as $assigned_var_id => $_) {
            if (!isset($this->vars_in_scope[$assigned_var_id])
                && isset($branch->vars_in_scope[$assigned_var_id])
                && ExpressionIdentifier::isPlainVarId($assigned_var_id)
            ) {
                $this->vars_in_scope[$assigned_var_id] = $branch->vars_in_scope[$assigned_var_id]
                    ->setPossiblyUndefined(true);
                $this->vars_possibly_in_scope[$assigned_var_id] = true;
            }
        }
    }

    /**
     * This method is used after assignments to variables to remove any existing
     * items in $vars_in_scope that are now made redundant by an update to some data
     */
    public function removeDescendents(
        string $remove_var_id,
        Union $existing_type,
        ?Union $new_type = null,
        ?StatementsAnalyzer $statements_analyzer = null,
        bool $is_written = true,
    ): void {
        $this->removeVarFromConflictingClauses(
            $remove_var_id,
            $existing_type->hasMixed()
                || ($new_type && $existing_type->from_docblock !== $new_type->from_docblock)
                ? null
                : $new_type,
            $statements_analyzer,
            $is_written,
        );

        foreach ($this->arrays_before_item_writes as $item_var_id => [,, $array_var_id]) {
            if (ExpressionIdentifier::dependsOnVar($item_var_id, $remove_var_id)
                // another item of the array, which may be written through a reference
                || (str_starts_with($remove_var_id, $array_var_id . '[')
                    && !str_starts_with($remove_var_id, $item_var_id))
            ) {
                unset($this->arrays_before_item_writes[$item_var_id]);
            }
        }

        $removed_any = false;

        foreach ($this->vars_in_scope as $var_id => $_) {
            // remove() may unset other variables
            if ($removed_any && !isset($this->vars_in_scope[$var_id])) {
                continue;
            }

            if (ExpressionIdentifier::dependsOnVar($var_id, $remove_var_id)) {
                $this->remove($var_id, false);
                $removed_any = true;
            }
        }
    }

    /**
     * `gettype($a)`, `get_class($a)` or `get_debug_type($a)` is evaluated
     *
     * @internal
     */
    public static function addVarWithTypeRead(string $var_id): void
    {
        self::$vars_with_type_read[$var_id] = true;
    }

    private function forgetTypeReadFrom(string $written_var_id): void
    {
        if (isset(self::$vars_with_type_read[$written_var_id])) {
            $this->markChanged('#type ' . $written_var_id, ++self::$clause_removal_count);
        }
    }

    /**
     * With `$type = gettype($a)`, `$type` is no longer the type of `$a` once `$a` is written
     *
     * @param string $changed_id an id of $parent_remove_vars, with its stamp: only `#type ...` makes a type stale
     * @internal
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function forgetTypesMadeStale(string $changed_id, int $stamp): void
    {
        if (!str_starts_with($changed_id, '#type ')) {
            return;
        }

        $this->parent_remove_vars[$changed_id] = $stamp;
        $written_var_id = substr($changed_id, 6);

        foreach ($this->vars_in_scope as $var_id => $type) {
            $independent_type = self::getTypeIndependentOf($type, $written_var_id);

            if ($independent_type !== $type) {
                $this->vars_in_scope[$var_id] = $independent_type;
            }
        }
    }

    /**
     * The type of a value such as `gettype($a)` once `$a` is no longer the variable it was read from
     *
     * @param bool $keep_class whether the result of `get_class($a)` is still a `class-string<A>`
     * @internal
     * @psalm-pure
     */
    public static function getTypeIndependentOf(Union $type, string $var_id, bool $keep_class = false): Union
    {
        $builder = null;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof DependentType || $atomic_type->getVarId() !== $var_id) {
                continue;
            }

            $builder ??= $type->getBuilder();
            $builder->removeType($atomic_type->getKey());

            if (!$keep_class || !$atomic_type instanceof TDependentGetClass) {
                $builder->addType($atomic_type->getReplacement());
                continue;
            }

            foreach ($atomic_type->as_type->getAtomicTypes() as $object_type) {
                $builder->addType(
                    $object_type instanceof TNamedObject
                        // an instance created from the class has type parameters of its own
                        ? new TClassString($object_type->value, new TNamedObject($object_type->value))
                        : $atomic_type->getReplacement(),
                );
            }
        }

        return $builder?->freeze() ?? $type;
    }

    /**
     * Resets the static properties a callee assigns, directly or through the methods it calls, to their declared
     * types, and those it only writes items of to what they are declared to hold of the kinds they were known to hold
     *
     * @param array<string, bool> $mutations MethodStorage::$static_property_mutations
     * @param string $called_class the class the method is called on: what `static` stands for
     * @param string $appearing_class the class the method appears in, as its own or through a trait it uses: what
     *                                `self` stands for
     */
    public function resetMutatedStaticProperties(
        array $mutations,
        string $called_class,
        string $appearing_class,
        Codebase $codebase,
    ): void {
        // the classes a mutated property can belong to, by its name
        $mutated_classes = [];

        foreach ($mutations as $mutation => $writes_property) {
            $separator = strpos($mutation, '::$');

            if ($separator === false) {
                continue;
            }

            $mutation_class = substr($mutation, 0, $separator);
            $property_name = substr($mutation, $separator + 3);

            $class_name = match ($mutation_class) {
                'self' => $appearing_class,
                'static' => $called_class,
                // `parent::$p` is the property of the parent: what a class further up has of its own is another one
                'parent' => $codebase->classlike_storage_provider->has($appearing_class)
                    ? $codebase->classlike_storage_provider->get($appearing_class)->parent_class
                    : null,
                default => $mutation_class,
            };

            if ($class_name === null) {
                continue;
            }

            $class_name_lc = strtolower($class_name);
            $mutated_classes[$property_name][$class_name_lc] = $writes_property
                || ($mutated_classes[$property_name][$class_name_lc] ?? false);
        }

        if ($mutated_classes === []) {
            return;
        }

        foreach ($this->getKnownVarIds() as $var_id) {
            $root_id = substr($var_id, 0, strcspn($var_id, '[-'));
            $class_length = (int) strpos($root_id, '::');
            $property_name = substr($root_id, $class_length + 3);

            if (!isset($mutated_classes[$property_name])) {
                continue;
            }

            $class_name = self::resolveClassOfStaticPropertyId(
                $codebase,
                substr($root_id, 0, $class_length),
                $this->self,
            );

            $writes_property = self::getStaticPropertyMutation(
                $codebase,
                $class_name,
                $property_name,
                $mutated_classes[$property_name],
            );

            if ($writes_property === null) {
                continue;
            }

            $declared_type = null;

            if ($root_id === $var_id && $codebase->classlike_storage_provider->has($class_name)) {
                $declared_type = InstancePropertyAssignmentAnalyzer::getExpandedPropertyType(
                    $codebase,
                    $class_name,
                    $property_name,
                    $codebase->classlike_storage_provider->get($class_name),
                );

                if ($declared_type !== null) {
                    $declared_type = AtomicPropertyFetchAnalyzer::evaluateUndecidedConditionals(
                        $codebase,
                        $declared_type,
                    );
                }

                $existing_type = $this->vars_in_scope[$var_id] ?? null;

                if ($declared_type !== null && $existing_type !== null && !$writes_property) {
                    $declared_type = $existing_type->isObjectType()
                        ? $existing_type
                        : MethodCallPurityAnalyzer::getTypeAfterItemWrites($codebase, $existing_type, $declared_type);
                }
            }

            $this->forgetItemsOfVarsBoundTo($var_id);
            $this->forgetPropertyBoundByReference($var_id, true);
            $this->removeVarFromConflictingClauses($var_id);
            $this->possibly_assigned_var_ids[$var_id] = true;

            if ($declared_type !== null && isset($this->vars_in_scope[$var_id]) === false) {
                $this->vars_in_scope[$var_id] = $declared_type;
            }
        }
    }

    /**
     * @param array<string, bool> $mutated_class_names lowercased, whether the property itself is assigned
     * @return ?bool null when the property of the class is none of the mutated ones, whether it is itself assigned
     *               otherwise
     */
    private static function getStaticPropertyMutation(
        Codebase $codebase,
        string $class_name,
        string $property_name,
        array $mutated_class_names,
    ): ?bool {
        // a `self`, `static` or `parent` of a caller whose class isn't known can be the property of any of them
        if (in_array(strtolower($class_name), ['self', 'static', 'parent'], true)) {
            return true;
        }

        $declaring_class = self::getStaticPropertyDeclaringClass($codebase, $class_name, $property_name);
        $mutation = null;

        foreach ($mutated_class_names as $mutated_class_name => $writes_property) {
            // a class that redeclares the property has a property of its own
            if (self::getStaticPropertyDeclaringClass($codebase, $mutated_class_name, $property_name)
                === $declaring_class
            ) {
                if ($writes_property) {
                    return true;
                }

                $mutation = false;
            }
        }

        return $mutation;
    }

    /**
     * The class a `self::`, `static::` or `parent::` of the code the context is of stands for
     *
     * @psalm-capabilities read-props
     */
    private static function resolveClassOfStaticPropertyId(
        Codebase $codebase,
        string $class_name,
        ?string $context_self,
    ): string {
        $class_name_lc = strtolower($class_name);

        if ($context_self === null || !in_array($class_name_lc, ['self', 'static', 'parent'], true)) {
            return $class_name;
        }

        if ($class_name_lc !== 'parent') {
            return $context_self;
        }

        return $codebase->classlike_storage_provider->has($context_self)
            ? $codebase->classlike_storage_provider->get($context_self)->parent_class ?? $class_name
            : $class_name;
    }

    /**
     * @internal
     */
    public static function getStaticPropertyDeclaringClass(
        Codebase $codebase,
        string $class_name,
        string $property_name,
    ): string {
        $declaring_class = $codebase->classOrInterfaceExists($class_name)
            ? $codebase->properties->getDeclaringClassForProperty($class_name . '::$' . $property_name, true)
            : null;

        // every class using a trait has a property of its own, which its subclasses share
        if ($declaring_class !== null
            && $codebase->classlike_storage_provider->get($declaring_class)->is_trait
        ) {
            $class_storage = $codebase->classlike_storage_provider->get($class_name);

            foreach ([$class_name, ...array_values($class_storage->parent_classes)] as $candidate) {
                if ($codebase->classlike_storage_provider->has($candidate)
                    && isset($codebase->classlike_storage_provider->get($candidate)->used_traits[
                        strtolower($declaring_class)
                    ])
                ) {
                    return strtolower($candidate);
                }
            }
        }

        return strtolower($declaring_class ?? $class_name);
    }

    /**
     * Forgets what is known about property, static property and superglobal expressions after a call, since
     * the callee may have changed them: property expressions when the callee may write properties or caches, static
     * property and superglobal expressions when it may write globals. A callee that may do neither, e.g. a
     * pure or read-globals function, leaves every refinement in place.
     *
     * @param CapabilitySet $callee_capabilities
     * @param array<string, true> $preserved_methods Memoized results that cannot be affected by this call
     * @param ?string $object_var_id the object whose properties the callee may write, null for any
     */
    public function removeMutableObjectVars(
        bool $methods_only = false,
        int $callee_capabilities = Capabilities::ALL,
        array $preserved_methods = [],
        ?string $object_var_id = null,
    ): void {
        $forget_properties = Capabilities::mayWriteProperties($callee_capabilities);
        $forget_statics = ($callee_capabilities & Capabilities::WRITE_GLOBALS) !== 0;

        if (!$forget_properties && !$forget_statics) {
            return;
        }

        if ($forget_properties) {
            // what isset() or property_exists() found is the result of a call too: the callee may unset the property
            $this->parent_remove_vars['#unset ' . ($object_var_id === null ? '*' : $object_var_id . '->{}')]
                = ++self::$clause_removal_count;
        }

        $property_prefix = $object_var_id === null ? null : $object_var_id . '->';

        $may_change = static fn(string $id): bool => !isset($preserved_methods[$id])
            && (($forget_properties
                    && ($property_prefix === null
                        ? str_contains($id, '->')
                        : self::usesPropertyOf($id, $property_prefix)))
                || ($forget_statics && (str_contains($id, '::') || self::isInSuperGlobal($id))));

        $vars_to_remove = [];

        foreach ($this->vars_in_scope as $var_id => $type) {
            if ((!$methods_only || ExpressionIdentifier::hasMethodCallResult($var_id))
                && $type->has_mutations
                && $may_change($var_id)
            ) {
                $vars_to_remove[] = $var_id;
            }

            // a shape can still have a property narrowed when nothing else is known of that property
            $shape = $methods_only ? null : $type->getAtomicTypes()['object'] ?? null;

            if ($shape instanceof TObjectWithProperties) {
                foreach ($shape->narrowed_from as $property_name => $_) {
                    $property_id = $var_id . '->' . $property_name;

                    if (!isset($this->vars_in_scope[$property_id]) && $may_change($property_id)) {
                        $this->forgetNarrowedShapeProperty($property_id, true);
                    }
                }
            }
        }

        if ($vars_to_remove === []) {
            return;
        }

        foreach ($vars_to_remove as $var_id) {
            $this->forgetItemsOfVarsBoundTo($var_id);
            $this->releaseKeysBoundToList($var_id);
            $this->forgetWrittenVar($var_id);

            // the rest of the condition tests what the call left, not what it tested before
            if ($this->inside_conditional) {
                $this->assigned_var_ids[$var_id] ??= 0;
            }
        }

        $this->forgetClausesAbout(
            static fn(string $id): bool => (!$methods_only || ExpressionIdentifier::hasMethodCallResult($id))
                && $may_change($id),
        );
    }

    /**
     * Forgets the results of the methods of the objects holding a property (`$a->b->c` is held by `$a` and `$a->b`)
     * that are memoized, which can depend on what the property holds, once it is written
     */
    public function forgetMethodResultsDependingOn(string $var_id): void
    {
        if (str_ends_with($var_id, ')')) {
            return;
        }

        $offset = 0;
        while (($arrow = strpos($var_id, '->', $offset)) !== false) {
            $prefix = substr($var_id, 0, $arrow) . '->';
            $this->forgetMemoizedResults(
                static fn(string $id): bool => str_contains($id, '(')
                    && str_starts_with($id, $prefix)
                    && preg_match('/^\w+\(/', substr($id, strlen($prefix))) === 1,
            );
            $offset = $arrow + 2;
        }
    }

    /**
     * Forgets the remembered calls given a variable that `$var_id`, or what is bound to it by reference, is or is an
     * item or a property of
     */
    public function forgetFunctionCallsDependingOn(string $var_id): void
    {
        if (!$this->hasFunctionCallResults()) {
            return;
        }

        $written_var_ids = [
            $var_id,
            ...$this->getVarsBoundTo($var_id),
            ...array_keys($this->references_possibly_bound_to[$var_id] ?? []),
        ];

        foreach ($written_var_ids as $written_var_id) {
            $root_var_id = substr($written_var_id, 0, strcspn($written_var_id, '[-'));
            $this->forgetMemoizedResults(
                static fn(string $id): bool => str_contains($id, $root_var_id)
                    && self::isCallWithArgumentsId($id)
                    && ExpressionIdentifier::dependsOnVar($id, $root_var_id),
            );
        }
    }

    /**
     * Whether a call is remembered at all: most scopes have none, which spares looking for the ones to forget at
     * every write
     *
     * @psalm-capabilities read-props
     */
    private function hasFunctionCallResults(): bool
    {
        foreach ($this->vars_in_scope as $var_id => $_) {
            if (self::isCallWithArgumentsId($var_id)) {
                return true;
            }
        }

        foreach ($this->clauses as $clause) {
            foreach ($clause->possibilities as $key => $_) {
                if (self::isCallWithArgumentsId($key)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function isCallWithArgumentsId(string $key): bool
    {
        return str_contains($key, '(')
            && (ExpressionIdentifier::isFunctionCallId($key)
                || ExpressionIdentifier::hasMethodCallWithArgumentsResult($key));
    }

    /**
     * @param Closure(string): bool $is_result
     */
    private function forgetMemoizedResults(Closure $is_result): void
    {
        foreach ($this->vars_in_scope as $var_id => $_) {
            if ($is_result($var_id)) {
                $this->forgetWrittenVar($var_id, true);
            }
        }

        $this->forgetClausesAbout($is_result);
    }

    /**
     * @param Closure(string): bool $is_forgotten
     */
    private function forgetClausesAbout(Closure $is_forgotten): void
    {
        $clauses_to_keep = [];

        foreach ($this->clauses as $clause) {
            foreach ($clause->possibilities as $key => $_) {
                if ($is_forgotten($key)) {
                    $this->parent_remove_vars[$key] = ++self::$clause_removal_count;
                    continue 2;
                }
            }

            $clauses_to_keep[] = $clause;
        }

        $this->clauses = $clauses_to_keep;
    }

    /**
     * Forgets what is known of the items and properties of what a property holds, and of what depends on them, after
     * a call wrote some of them. Those bound to variables by reference stay bound to them
     */
    public function forgetPropertyDescendents(string $property_id): void
    {
        $this->forgetNullArrayOffsets($property_id);
        $this->releaseKeysBoundToList($property_id);
        $this->removeVarFromConflictingClauses($property_id);
        $this->forgetPropertiesAliasedBy($property_id);
        $this->forgetItemsOfVarsBoundTo($property_id);

        foreach ($this->vars_in_scope as $var_id => $_) {
            // `$a[$this->p]` too
            if (ExpressionIdentifier::dependsOnVar($var_id, $property_id)) {
                $this->forgetWrittenVar($var_id);
            }
        }
    }

    /**
     * Forgets what is known of the items and properties of the variables bound by reference to a property a call wrote,
     * except those bound to other variables themselves: forgetting them would break that binding, or make them mixed
     */
    private function forgetItemsOfVarsBoundTo(string $property_id): void
    {
        foreach ($this->getVarsBoundTo($property_id) as $bound_var_id) {
            $this->forgetNullArrayOffsets($bound_var_id);
            $this->releaseKeysBoundToList($bound_var_id);
            $this->removeVarFromConflictingClauses($bound_var_id);

            foreach ($this->vars_in_scope as $var_id => $_) {
                if (ExpressionIdentifier::dependsOnVar($var_id, $bound_var_id)
                    && !isset($this->references_in_scope[$var_id])
                    && !in_array($var_id, $this->references_in_scope, true)
                ) {
                    $this->forgetWrittenVar($var_id);
                }
            }
        }
    }

    /**
     * Forgets a var a call wrote as removeMutableObjectVars() does: forgotten, not unset (Context::update() tells the
     * two apart)
     */
    private function forgetWrittenVar(string $var_id, bool $remove_descendents = false): void
    {
        $this->forgetPropertyBoundByReference($var_id, $remove_descendents);
        $this->vars_possibly_in_scope[$var_id] = true;
        $this->parent_remove_vars[$var_id] = ++self::$clause_removal_count;
    }

    /**
     * Forgets what is known of a property (`$a->p`), and of what it holds, after a call assigned it
     */
    public function forgetAssignedProperty(string $property_id): void
    {
        $this->forgetPropertyDescendents($property_id);

        if (isset($this->vars_in_scope[$property_id])) {
            $this->forgetWrittenVar($property_id);
        } else {
            $this->forgetNarrowedShapeProperty($property_id, true);
        }
    }

    /**
     * Forgets what is known of a property (`$a->p`), and of what it holds, after a call may have written items or
     * properties of what it holds. One known to hold an object still holds it
     */
    public function forgetPropertyOfHeldObject(string $property_id): void
    {
        $this->forgetPropertyDescendents($property_id);

        if (isset($this->vars_in_scope[$property_id]) && !$this->vars_in_scope[$property_id]->isObjectType()) {
            $this->forgetWrittenVar($property_id);
        }
    }

    /**
     * Forgets a property (or an item of it) a call may have written. One bound to variables by reference stays bound
     * to them, and now holds whatever it is declared to hold
     */
    private function forgetPropertyBoundByReference(string $var_id, bool $remove_descendents): void
    {
        $reference_id = array_search($var_id, $this->references_in_scope, true);

        if ($reference_id === false || !isset($this->vars_in_scope[$var_id])) {
            $this->remove($var_id, $remove_descendents);

            return;
        }

        $existing_type = $this->vars_in_scope[$var_id];

        $this->forgetNarrowedShapeProperty($var_id);

        if ($remove_descendents) {
            $this->removeDescendents($var_id, $existing_type);
        }

        unset($this->null_array_offsets_read[$var_id]);
        $this->forgetNullArrayOffsets($var_id);

        // written through the binding: the variables bound to it get the type too
        $this->vars_in_scope[$var_id] = ($this->byref_constraints[$reference_id]->type ?? Type::getMixed())
            ->setParentNodes($existing_type->parent_nodes);
    }

    /**
     * Whether the id is a property of the object or uses one as an offset (`$a[$this->p]`), which changes with it,
     * unlike a quoted key that only names it (`$a['$this->p']`)
     *
     * @psalm-pure
     */
    private static function usesPropertyOf(string $var_id, string $property_prefix): bool
    {
        return str_starts_with($var_id, $property_prefix) || str_contains($var_id, '[' . $property_prefix);
    }

    /**
     * Whether the id is in a superglobal or uses one as an offset (`$a[$_GET['k']]`)
     *
     * @psalm-pure
     */
    private static function isInSuperGlobal(string $var_id): bool
    {
        if (strcspn($var_id, '[-') === strlen($var_id)) {
            return VariableFetchAnalyzer::isSuperGlobal($var_id);
        }

        foreach (explode('[$', substr($var_id, 1)) as $path) {
            if (VariableFetchAnalyzer::isSuperGlobal('$' . substr($path, 0, strcspn($path, '[-]')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function updateChecks(Context $op_context): void
    {
        $this->check_classes = $this->check_classes && $op_context->check_classes;
        $this->check_variables = $this->check_variables && $op_context->check_variables;
        $this->check_methods = $this->check_methods && $op_context->check_methods;
        $this->check_functions = $this->check_functions && $op_context->check_functions;
        $this->check_consts = $this->check_consts && $op_context->check_consts;

        // `!defined('A') || !defined('B')`: both are defined where the condition is false
        foreach ($op_context->constants as $const_name => $const_type) {
            if (!isset($this->constants[$const_name])) {
                $this->constants[$const_name] = $const_type;
                $this->vars_in_scope[$const_name] = $const_type;
            }
        }
    }

    /**
     * Where a negated `&&` holds, the classes, functions, constants and files its operands checked (`class_exists()`,
     * `is_callable()`, `defined()`...) may be missing: they are checked again as they were in the context before it
     *
     * @internal
     * @psalm-external-mutation-free
     */
    public function forgetSymbolAndFileChecksSince(Context $context_before): void
    {
        $this->check_classes = $context_before->check_classes;
        $this->check_methods = $context_before->check_methods;
        $this->check_functions = $context_before->check_functions;
        $this->check_consts = $context_before->check_consts;
        $this->phantom_classes = $context_before->phantom_classes;
        $this->negated_phantom_classes = $context_before->negated_phantom_classes;
        $this->phantom_functions = $context_before->phantom_functions;
        $this->phantom_files = $context_before->phantom_files;
        $this->negated_phantom_files = $context_before->negated_phantom_files;

        foreach (array_diff_key($this->constants, $context_before->constants) as $const_name => $_) {
            unset($this->constants[$const_name], $this->vars_in_scope[$const_name]);
        }
    }

    /**
     * The pseudo-variable that is true where the extension is loaded (see PHP_EXTENSION_VAR_ID_PREFIX)
     *
     * @psalm-pure
     */
    public static function getExtensionVarId(string $extension): string
    {
        return self::PHP_EXTENSION_VAR_ID_PREFIX . strtolower($extension);
    }

    /**
     * The pseudo-variables of symbol and extension checks don't say which symbol was checked:
     * `extension_loaded('x')` and `function_exists('x_f')`, or checks of two functions of one extension or
     * PHP version, assert the same thing. The one of a constant does, but comes with those of the same `defined()`.
     *
     * @psalm-pure
     */
    public static function isSymbolCheckVarId(string $var_id): bool
    {
        return $var_id === self::PHP_SYMBOL_GUARD_VAR_ID
            || str_starts_with($var_id, self::PHP_EXTENSION_VAR_ID_PREFIX)
            || str_starts_with($var_id, self::PHP_CONSTANT_VAR_ID_PREFIX);
    }

    /**
     * Whether the class whose initialised properties are collected never runs the code, e.g. after `is_callable($this)`
     * in the parent constructor of a final class without `__invoke()`
     *
     * @internal
     * @psalm-mutation-free
     */
    public function isUnreachableForThis(): bool
    {
        return $this->collect_initializations
            && isset($this->vars_in_scope['$this'])
            && $this->vars_in_scope['$this']->isNever();
    }

    /**
     * @psalm-mutation-free
     */
    public function isPhantomClass(string $class_name): bool
    {
        return isset($this->phantom_classes[strtolower($class_name)]);
    }

    /**
     * @param lowercase-string $class_name
     * @psalm-external-mutation-free
     */
    public function addPhantomClass(string $class_name): void
    {
        $this->phantom_classes[$class_name] = true;

        if ($this->inside_negation) {
            $this->negated_phantom_classes[$class_name] = true;
        }
    }

    /**
     * Where a negated condition about classes holds they are missing: the classes of what it checked, not of a
     * negated condition that encloses it, stop being phantom classes
     *
     * @param array<lowercase-string,true> $negated_before the negated classes before the condition
     * @psalm-external-mutation-free
     */
    public function demoteNegatedPhantomClasses(array $negated_before): void
    {
        $this->phantom_classes = array_diff_key(
            $this->phantom_classes,
            array_diff_key($this->negated_phantom_classes, $negated_before),
        );
    }

    /**
     * @psalm-external-mutation-free
     */
    public function hasVariable(string $var_name): bool
    {
        if (!$var_name) {
            return false;
        }

        if ($var_name !== '$this') {
            $this->cond_referenced_var_ids[$var_name] = true;
        }

        return isset($this->vars_in_scope[$var_name]);
    }

    /**
     * @psalm-mutation-free
     */
    public function getScopeSummary(): string
    {
        $summary = [];
        foreach ($this->vars_possibly_in_scope as $k => $_) {
            $summary[$k] = true;
        }
        foreach ($this->vars_in_scope as $k => $v) {
            $summary[$k] = $v->getId();
        }

        return serialize($summary);
    }

    public function defineGlobals(): void
    {
        $globals = [
            // not sure why this is declared here again, see VariableFetchAnalyzer
            '$argv' => new Union([
                Type::getNonEmptyListAtomic(Type::getString()),
                new TNull(),
            ], [
                'ignore_nullable_issues' => true,
            ]),
            '$argc' => new Union([
                new TIntRange(1, null),
                new TNull(),
            ], [
                'ignore_nullable_issues' => true,
            ]),
        ];

        $config = Config::getInstance();

        foreach ($config->globals as $global_id => $type_string) {
            $globals[$global_id] = Type::parseString($type_string);
        }

        foreach ($globals as $global_id => $type) {
            $this->vars_in_scope[$global_id] = $type;
            $this->vars_possibly_in_scope[$global_id] = true;
        }
    }

    /**
     * The constants the other context found defined (a `defined()` of its condition) and this one doesn't know
     *
     * @internal
     * @psalm-external-mutation-free
     */
    public function addConstantsOf(Context $other_context): void
    {
        foreach (array_diff_key($other_context->constants, $this->constants) as $const_name => $const_type) {
            $this->constants[$const_name] = $const_type;
            $this->vars_in_scope[$const_name] = $const_type;
        }
    }

    /**
     * A variable an `extract()` or an include of the branch may have defined can be read after it
     *
     * @psalm-external-mutation-free
     */
    public function mergeVariableChecks(Context $branch_context): void
    {
        $this->check_variables = $this->check_variables && $branch_context->check_variables;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function mergeExceptions(Context $other_context): void
    {
        foreach ($other_context->possibly_thrown_exceptions as $possibly_thrown_exception => $codelocations) {
            foreach ($codelocations as $hash => $codelocation) {
                $this->possibly_thrown_exceptions[$possibly_thrown_exception][$hash] = $codelocation;
            }
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function isSuppressingExceptions(StatementsAnalyzer $statements_analyzer): bool
    {
        if (!$this->collect_exceptions) {
            return true;
        }

        $issue_type = $this->is_global ? 'UncaughtThrowInGlobalScope' : 'MissingThrowsDocblock';
        $suppressed_issues = $statements_analyzer->getSuppressedIssues();
        $suppressed_issue_position = array_search($issue_type, $suppressed_issues, true);
        if ($suppressed_issue_position !== false) {
            if (is_int($suppressed_issue_position)) {
                $file = $statements_analyzer->getFileAnalyzer()->getFilePath();
                IssueBuffer::addUsedSuppressions([
                    $file => [$suppressed_issue_position => true],
                ]);
            }
            return true;
        }

        return false;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function mergeFunctionExceptions(
        FunctionLikeStorage $function_storage,
        CodeLocation $codelocation,
        ?Codebase $codebase = null,
    ): void {
        $hash = $codelocation->getHash();
        foreach ($function_storage->throws as $possibly_thrown_exception => $_) {
            // a thrown value of `A&Throwable` is caught or declared as the Throwable it is, not as `A`, and one of
            // `HttpError&RuntimeException` as the class, as a thrown value of that type is
            if ($codebase
                && isset($function_storage->throw_intersections[$possibly_thrown_exception])
                && !isset($function_storage->throws_alone[$possibly_thrown_exception])
                && (self::isThrowable($codebase, $possibly_thrown_exception)
                    ? !self::isThrowableClass($codebase, $possibly_thrown_exception)
                        && array_all(
                            $function_storage->throw_intersections[$possibly_thrown_exception],
                            static fn(array $group): bool => array_any(
                                $group,
                                static fn(string $member): bool => self::isThrowableClass($codebase, $member),
                            ),
                        )
                    : array_any(
                        $function_storage->throw_intersections[$possibly_thrown_exception],
                        static fn(array $group): bool => array_any(
                            $group,
                            static fn(string $member): bool => self::isThrowable($codebase, $member),
                        ),
                    ))
            ) {
                continue;
            }

            $thrown_class = $codebase?->classlikes->getUnAliasedName($possibly_thrown_exception)
                ?? $possibly_thrown_exception;
            $this->possibly_thrown_exceptions[$thrown_class][$hash] = $codelocation;
        }
    }

    /**
     * @internal
     * @psalm-mutation-free
     */
    public static function isThrowable(Codebase $codebase, string $fq_class_name): bool
    {
        $fq_class_name = $codebase->classlikes->getUnAliasedName($fq_class_name);

        return $codebase->classlike_storage_provider->has($fq_class_name)
            && (strtolower($fq_class_name) === 'throwable'
                || $codebase->classExtendsOrImplements($fq_class_name, 'Throwable')
                || $codebase->interfaceExtends($fq_class_name, 'Throwable'));
    }

    /**
     * Whether it is a class that is a Throwable, not an interface
     *
     * @internal
     * @psalm-mutation-free
     */
    public static function isThrowableClass(Codebase $codebase, string $fq_class_name): bool
    {
        return self::isThrowable($codebase, $fq_class_name)
            && !$codebase->classlike_storage_provider->get(
                $codebase->classlikes->getUnAliasedName($fq_class_name),
            )->is_interface;
    }

    /**
     * @param CapabilitySet $required_capabilities
     * @psalm-mutation-free
     */
    public function getImpureMessage(string $expression, int $required_capabilities): string
    {
        $missing = $required_capabilities & ~$this->capabilities;

        if ($missing === Capabilities::NONE) {
            throw new InvalidArgumentException('The context allows the required capabilities');
        }

        if ($this->inside_param_default) {
            return 'Parameter default values are ' . Capabilities::toString($this->capabilities) . ' but '
                . $expression . ' requires ' . Capabilities::toString($required_capabilities);
        }

        return 'The context is ' . Capabilities::toString($this->capabilities) . ' but '
            . $expression . ' requires ' . Capabilities::toString($required_capabilities);
    }

    /**
     * @psalm-mutation-free
     */
    public function insideUse(): bool
    {
        return $this->inside_assignment
            || $this->inside_return
            || $this->inside_call
            || $this->inside_general_use
            || $this->inside_conditional
            || $this->inside_throw
            || $this->inside_isset;
    }
}
