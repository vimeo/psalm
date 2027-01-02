<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block;

use PhpParser;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\PurityWildcardInference;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\ArrayAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\StaticPropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\ReturnsThisAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\MethodCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\GlobalStateAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\FunctionDocblockManipulator;
use Psalm\Internal\FileManipulation\PropertyWrites;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\AssignmentMapVisitor;
use Psalm\Internal\ReferenceConstraint;
use Psalm\Internal\Scanner\VarDocblockComment;
use Psalm\Internal\Scope\LoopScope;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\PurityWildcardPaths;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\TypeVisitor\ClassStringMapBoundReplacer;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Issue\InvalidArrayAccess;
use Psalm\Issue\InvalidArrayOffset;
use Psalm\Issue\InvalidCast;
use Psalm\Issue\InvalidClone;
use Psalm\Issue\InvalidFunctionCall;
use Psalm\Issue\InvalidIterator;
use Psalm\Issue\InvalidPropertyAssignment;
use Psalm\Issue\InvalidReturnType;
use Psalm\Issue\MissingClosureReturnType;
use Psalm\Issue\MixedArgument;
use Psalm\Issue\MixedAssignment;
use Psalm\Issue\MixedMethodCall;
use Psalm\Issue\MixedPropertyFetch;
use Psalm\Issue\NoValue;
use Psalm\Issue\NoValueGivenDocblockType;
use Psalm\Issue\NullIterator;
use Psalm\Issue\ParadoxicalCondition;
use Psalm\Issue\PossibleRawObjectIteration;
use Psalm\Issue\PossiblyFalseIterator;
use Psalm\Issue\PossiblyInvalidIterator;
use Psalm\Issue\PossiblyNullIterator;
use Psalm\Issue\RawObjectIteration;
use Psalm\Issue\RedundantCondition;
use Psalm\Issue\TypeDoesNotContainType;
use Psalm\Issue\UnanalyzedCode;
use Psalm\Issue\UndefinedClass;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\Expr\VirtualPropertyFetch;
use Psalm\Node\VirtualIdentifier;
use Psalm\Storage\Assertion;
use Psalm\Storage\Capabilities;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_any;
use function array_filter;
use function array_keys;
use function array_map;
use function array_pop;
use function array_search;
use function array_shift;
use function array_unshift;
use function array_values;
use function assert;
use function count;
use function implode;
use function in_array;
use function is_string;
use function preg_match;
use function reset;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

use const ARRAY_FILTER_USE_BOTH;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class ForeachAnalyzer
{
    /**
     * The issues the uses of an item that is never raise (a check of its type, a call or a clone of it, a class
     * named by it, a return of it, what is done with a value of it), as never is a type nothing is done with
     */
    private const ISSUES_OF_A_NEVER_ITEM = [
        InvalidArrayAccess::class => true,
        InvalidArrayOffset::class => true,
        InvalidCast::class => true,
        InvalidClone::class => true,
        InvalidFunctionCall::class => true,
        InvalidPropertyAssignment::class => true,
        InvalidReturnType::class => true,
        MissingClosureReturnType::class => true,
        MixedArgument::class => true,
        MixedAssignment::class => true,
        MixedMethodCall::class => true,
        MixedPropertyFetch::class => true,
        UnanalyzedCode::class => true,
        NoValue::class => true,
        NoValueGivenDocblockType::class => true,
        ParadoxicalCondition::class => true,
        RedundantCondition::class => true,
        TypeDoesNotContainType::class => true,
        UndefinedClass::class => true,
    ];

    /**
     * Gives the variables the foreach doesn't assign the types the @var of the foreach declares
     *
     * @param list<VarDocblockComment> $var_comments
     * @param array<string, true> $safe_var_ids
     */
    private static function applyVarCommentsOfOtherVars(
        StatementsAnalyzer $statements_analyzer,
        array $var_comments,
        array $safe_var_ids,
        Context $context,
    ): void {
        foreach ($var_comments as $var_comment) {
            if (!$var_comment->var_id || !$var_comment->type) {
                continue;
            }

            if (isset($safe_var_ids[$var_comment->var_id])) {
                continue;
            }

            [$comment_type, $type_location] = AssignmentAnalyzer::getVarDocblockType(
                $statements_analyzer,
                $var_comment,
                $var_comment->type,
                $context,
            );

            if (isset($context->vars_in_scope[$var_comment->var_id])
                || VariableFetchAnalyzer::isSuperGlobal($var_comment->var_id)
                // outside a class, it declares what the code is bound to
                || $var_comment->var_id === '$this'
            ) {
                AssignmentAnalyzer::setVarTypeFromDocblock(
                    $statements_analyzer,
                    $var_comment,
                    $var_comment->var_id,
                    $comment_type,
                    $type_location,
                    $context,
                    true,
                );
            }
        }
    }

    /**
     * @return  false|null
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        Context $context,
    ): ?bool {
        $var_comments = [];

        $doc_comment = $stmt->getDocComment();

        $codebase = $statements_analyzer->codebase;

        if ($doc_comment) {
            // reported where the assignment of the value reports it, so that it is reported once
            $var_comments = CommentAnalyzer::getVarComments($doc_comment, $statements_analyzer, $stmt->valueVar);
        }

        $safe_var_ids = self::getAssignedVarIds($statements_analyzer, $stmt);

        self::applyVarCommentsOfOtherVars($statements_analyzer, $var_comments, $safe_var_ids, $context);

        // read by ScopeAnalyzer::getControlActions()
        $stmt->setAttribute('alwaysEntered', false);

        $was_inside_general_use = $context->inside_general_use;
        $context->inside_general_use = true;
        if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context) === false) {
            $context->inside_general_use = $was_inside_general_use;

            return false;
        }
        $context->inside_general_use = $was_inside_general_use;

        $key_type = null;
        $value_type = null;
        $always_non_empty_array = true;

        $var_id = ExpressionIdentifier::getExtendedVarId(
            $stmt->expr,
            self::getClassNamingTheVar($statements_analyzer, $stmt->expr, $context),
            $statements_analyzer,
        );

        if ($stmt_expr_type = $statements_analyzer->node_data->getType($stmt->expr)) {
            $iterator_type = TypeExpander::expandTemplateKeyOfAndValueOf(
                $codebase,
                TypeVariableResolver::resolveTopLevel($stmt_expr_type, $codebase),
            );
        } elseif ($var_id && $context->hasVariable($var_id)) {
            $iterator_type = $context->vars_in_scope[$var_id];
        } else {
            $iterator_type = null;
        }

        $foreach_marker = $iterator_type ? self::getForeachMarker($statements_analyzer, $stmt, $iterator_type) : null;

        if ($iterator_type) {
            if (self::checkIteratorType(
                $statements_analyzer,
                $stmt->expr,
                $iterator_type,
                $codebase,
                $context,
                $key_type,
                $value_type,
                $always_non_empty_array,
                $foreach_marker,
            ) === false
            ) {
                return false;
            }

            [$key_type, $value_type] = self::taintObjectIteration(
                $statements_analyzer,
                $stmt->expr,
                $iterator_type,
                $key_type,
                $value_type,
            );

            [$key_type, $value_type] = self::taintAggregateIteration(
                $statements_analyzer,
                $stmt->expr,
                $iterator_type,
                $codebase,
                $context,
                $key_type,
                $value_type,
            );
        }

        if ($codebase->alter_code && $stmt->byRef) {
            PropertyWrites::record($statements_analyzer, $context, $stmt->valueVar);

            // the value is a reference to each property of an object, unless that gives values of its own
            if (array_any(
                $stmt_expr_type?->getAtomicTypes() ?? [],
                static fn(Atomic $type): bool => $type->isObjectType() && !$type->hasTraversableInterface($codebase),
            )) {
                $property = new VirtualPropertyFetch($stmt->expr, $stmt->valueVar);
                PropertyWrites::record($statements_analyzer, $context, $property, null, '');
            }
        }

        $entry_vars_in_scope = $context->vars_in_scope;

        $foreach_context = clone $context;
        $array_keys_source = self::getArrayKeysSourceId($statements_analyzer, $stmt->expr);
        if ($array_keys_source !== null) {
            $foreach_context->list_key_bound_lists[$array_keys_source] = true;
        }

        self::narrowIteratedVariable($statements_analyzer, $stmt->expr, $foreach_context);

        $foreach_context->inside_loop = true;
        $foreach_context->break_types[] = 'loop';

        if ($codebase->alter_code && $foreach_context->branch_point === null) {
            $foreach_context->branch_point = (int) $stmt->getAttribute('startFilePos');
        }

        if ($value_type !== null) {
            $value_type = $value_type->setProperties(['by_ref' => $stmt->byRef]);
        } else {
            $value_type = new Union([new TMixed()], ['by_ref' => $stmt->byRef]);
        }

        // nothing is iterated: the item is never, and what the body does with it is not reported
        $iterates_nothing = $value_type->isNever() || $key_type?->isNever() === true;

        $function_fixes_before = FunctionDocblockManipulator::getManipulators();

        if ($iterates_nothing) {
            IssueBuffer::startRecording();
        }

        self::assignIterationVariables(
            $statements_analyzer,
            $stmt,
            $value_type,
            $key_type,
            $var_id,
            $context,
            $foreach_context,
            $doc_comment,
            $var_comments,
            $iterator_type,
        );

        self::trackKeyAndValueNodes(
            $stmt,
            $iterator_type,
            $foreach_marker,
            $foreach_context,
        );

        $loop_scope = self::createLoopScope(
            $statements_analyzer,
            $stmt,
            $foreach_context,
            $context,
            $var_id,
            $iterator_type,
            $array_keys_source,
        );

        $stmt->setAttribute('alwaysEntered', $iterator_type !== null && $always_non_empty_array);

        $vars_possibly_in_scope_before_loop = $context->vars_possibly_in_scope;

        LoopAnalyzer::analyze(
            $statements_analyzer,
            $stmt->stmts,
            [],
            [],
            $loop_scope,
            $inner_loop_context,
            false,
            $always_non_empty_array,
        );

        if ($iterates_nothing) {
            self::reportWhatIsNotDueToANeverItem();
            // the types the closures of the body return are made of the item
            FunctionDocblockManipulator::setManipulators($function_fixes_before);
            // the body never runs
            $statements_analyzer->resumeAnalysis();
        }

        if (!$inner_loop_context) {
            throw new UnexpectedValueException('There should be an inner loop context');
        }

        self::writeItemsByRef(
            $statements_analyzer,
            $stmt,
            $var_id,
            $context,
            $inner_loop_context,
            $loop_scope,
        );

        self::addOffsetsOfEveryItem($statements_analyzer, $stmt, $inner_loop_context, $loop_scope);
        KeysWrittenByForeach::markAsSet($statements_analyzer, $stmt, $inner_loop_context, $loop_scope);

        LoopAnalyzer::leaveLoop(
            $statements_analyzer,
            $context,
            $inner_loop_context,
            $loop_scope,
            $stmt,
            $entry_vars_in_scope,
            $vars_possibly_in_scope_before_loop,
        );

        return null;
    }

    /**
     * @param list<VarDocblockComment> $var_comments
     */
    private static function assignIterationVariables(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        Union $value_type,
        ?Union $key_type,
        ?string $var_id,
        Context $context,
        Context $foreach_context,
        ?PhpParser\Comment\Doc $doc_comment,
        array $var_comments,
        ?Union $iterator_type,
    ): void {
        self::releaseValueVariable($statements_analyzer, $stmt, $value_type, $context, $foreach_context);

        self::markDestructuredKeysChangedByLoop($statements_analyzer, $stmt, $foreach_context);

        // PHP evaluates the iterated expression once, and it is analysed already
        $statements_analyzer->node_data->markEvaluated([$stmt->expr]);

        try {
            AssignmentAnalyzer::analyze(
                $statements_analyzer,
                $stmt->valueVar,
                $stmt->expr,
                $value_type,
                $foreach_context,
                $doc_comment,
                // the @var of another variable is checked before the iterated expression
                AssignmentAnalyzer::getTargetVarIds($statements_analyzer, $stmt->valueVar),
            );
        } finally {
            $statements_analyzer->node_data->unmarkEvaluated([$stmt->expr]);
        }

        self::bindToAnItem($statements_analyzer, $stmt, $var_id, $context, $foreach_context);

        // The key is written after the value, including when both use the same variable.
        if ($stmt->keyVar !== null) {
            AssignmentAnalyzer::analyze(
                $statements_analyzer,
                $stmt->keyVar,
                null,
                $key_type ?? Type::getMixed(),
                $foreach_context,
                $doc_comment,
                AssignmentAnalyzer::getTargetVarIds($statements_analyzer, $stmt->keyVar),
            );
        }

        self::applyVarCommentsOfAssignedVars($statements_analyzer, $var_comments, $foreach_context);

        self::rememberItemAtKey($statements_analyzer, $stmt, $var_id, $iterator_type, $value_type, $foreach_context);
    }

    /**
     * @param non-falsy-string|null $array_keys_source
     */
    private static function createLoopScope(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        Context $foreach_context,
        Context $context,
        ?string $var_id,
        ?Union $iterator_type,
        ?string $array_keys_source,
    ): LoopScope {
        $loop_scope = new LoopScope($foreach_context, $context);
        $loop_scope->body_start = ($stmt->keyVar ?? $stmt->valueVar)->getStartFilePos();
        $loop_scope->iteration_var_ids = AssignmentAnalyzer::getTargetVarIds($statements_analyzer, $stmt->valueVar)
            + ($stmt->keyVar ? AssignmentAnalyzer::getTargetVarIds($statements_analyzer, $stmt->keyVar) : []);

        $key_var_id = self::getPlainVarId($stmt->keyVar);
        $var_id ??= self::getIteratedArrayId($statements_analyzer, $stmt->expr);
        if ($array_keys_source !== null
            && ($foreach_context->parent_remove_vars['#keys ' . $array_keys_source] ?? null)
                === ($context->parent_remove_vars['#keys ' . $array_keys_source] ?? null)
        ) {
            $var_id = $array_keys_source;
            $key_var_id = self::getPlainVarId($stmt->valueVar);
            if ($key_var_id === self::getPlainVarId($stmt->keyVar)) {
                // The list index is assigned after the value when both use the same variable.
                $key_var_id = null;
            }
        }
        if ($var_id !== null
            && $key_var_id !== null
            && $iterator_type?->isArray()
            && isset($foreach_context->list_key_bound_lists[$var_id])
            && !isset($loop_scope->iteration_var_ids[$var_id])
        ) {
            $loop_scope->iterated_array_key = [
                $var_id,
                $key_var_id,
                $foreach_context->parent_remove_vars['#keys ' . $var_id] ?? null,
                $foreach_context->parent_remove_vars[$key_var_id] ?? null,
            ];
        }

        $loop_scope->protected_var_ids = $context->protected_var_ids;

        return $loop_scope;
    }

    /**
     * A foreach over an array or that array coalesced with [] takes its keys from the same array.
     *
     * @return non-falsy-string|null
     */
    private static function getIteratedArrayId(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
    ): ?string {
        return ExpressionIdentifier::getExtendedVarId(
            $expr instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
                && $expr->right instanceof PhpParser\Node\Expr\Array_
                && $expr->right->items === []
                ? $expr->left
                : $expr,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );
    }

    /**
     * The source array of an array_keys() snapshot, whose keys are valid until the source changes.
     *
     * @return non-falsy-string|null
     */
    private static function getArrayKeysSourceId(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
    ): ?string {
        if (!$expr instanceof PhpParser\Node\Expr\FuncCall
            || !$expr->name instanceof PhpParser\Node\Name
            || $expr->isPartialFunctionApplication()
            || $statements_analyzer->codebase->functions->getCalledFunctionAmong(
                $expr->name,
                $statements_analyzer,
                ['array_keys'],
            ) === null
        ) {
            return null;
        }

        $args = $expr->getArgs();
        if (count($args) !== 1 || $args[0]->unpack
            || !$statements_analyzer->node_data->getType($args[0]->value)?->isArray()
        ) {
            return null;
        }

        return self::getIteratedArrayId($statements_analyzer, $args[0]->value);
    }

    /**
     * The id of a variable written with its name, null for any other expression
     *
     * @psalm-mutation-free
     */
    private static function getPlainVarId(?PhpParser\Node\Expr $expr): ?string
    {
        return $expr instanceof PhpParser\Node\Expr\Variable && is_string($expr->name) ? '$' . $expr->name : null;
    }

    /**
     * The value variable of a foreach by reference
     *
     * TODO support references with destructuring
     *
     * @psalm-mutation-free
     */
    private static function getByRefVarId(PhpParser\Node\Stmt\Foreach_ $stmt): ?string
    {
        return $stmt->byRef ? self::getPlainVarId($stmt->valueVar) : null;
    }

    /**
     * The variables the loop assigns its key and value to, and those the keys of a destructured value read
     *
     * @return array<string, true>
     */
    private static function getAssignedVarIds(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
    ): array {
        $key_var_id = self::getPlainVarId($stmt->keyVar);
        $value_var_id = self::getPlainVarId($stmt->valueVar);
        $var_ids = [];

        if ($key_var_id !== null) {
            $var_ids[$key_var_id] = true;
        }

        if ($value_var_id !== null) {
            $statements_analyzer->foreach_var_positions[$value_var_id][$stmt->valueVar->getStartFilePos()] = true;
            $var_ids[$value_var_id] = true;
        } elseif ($stmt->valueVar instanceof PhpParser\Node\Expr\List_) {
            $var_ids += AssignmentAnalyzer::getDestructuredVarIds($stmt->valueVar);

            $items = (new NodeFinder())->findInstanceOf($stmt->valueVar, PhpParser\Node\ArrayItem::class);

            foreach ($items as $item) {
                $item_key_var_id = self::getPlainVarId($item->key);

                if ($item_key_var_id !== null) {
                    $var_ids[$item_key_var_id] = true;
                }
            }
        }

        return $var_ids;
    }

    /**
     * @param array<VarDocblockComment> $var_comments
     */
    private static function applyVarCommentsOfAssignedVars(
        StatementsAnalyzer $statements_analyzer,
        array $var_comments,
        Context $foreach_context,
    ): void {
        $codebase = $statements_analyzer->codebase;

        foreach ($var_comments as $var_comment) {
            if (!$var_comment->var_id || !$var_comment->type) {
                continue;
            }

            $comment_type = TypeExpander::expandUnion(
                $codebase,
                $var_comment->type,
                $foreach_context->self,
                $foreach_context->self,
                $statements_analyzer->getParentFQCLN(),
            );
            $comment_type = TypeParser::narrowIntersectedTemplates($comment_type, $codebase);

            if (isset($foreach_context->vars_in_scope[$var_comment->var_id])) {
                $existing_var_type = $foreach_context->vars_in_scope[$var_comment->var_id];
                $comment_type = $comment_type->setProperties([
                    'parent_nodes' => $existing_var_type->parent_nodes,
                    'by_ref' => $existing_var_type->by_ref,
                    'from_global_state' => $existing_var_type->from_global_state,
                ]);
            }

            $foreach_context->vars_in_scope[$var_comment->var_id] = $comment_type;

            if ($var_comment->var_id === '$this') {
                AssignmentAnalyzer::scopeToDocblockThis($statements_analyzer, $comment_type, $foreach_context);
            }
        }
    }

    /**
     * The class `self::$rows` is named after in the scope: in a trait, the one using it (see
     * StaticPropertyFetchAnalyzer)
     *
     * @psalm-capabilities read-props
     */
    private static function getClassNamingTheVar(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $context,
    ): ?string {
        return $expr instanceof PhpParser\Node\Expr\StaticPropertyFetch && $context->self !== null
            ? $context->self
            : $statements_analyzer->getFQCLN();
    }

    /**
     * If the body of the loop runs, the iterated variable or property is not empty
     */
    private static function narrowIteratedVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $foreach_context,
    ): void {
        $var_id = ExpressionIdentifier::getVarId(
            $expr,
            self::getClassNamingTheVar($statements_analyzer, $expr, $foreach_context),
            $statements_analyzer,
        );

        if ($var_id === null || !$foreach_context->hasVariable($var_id)) {
            return;
        }

        $foreach_context->vars_in_scope[$var_id] = AssertionReconciler::reconcile(
            new Assertion\NonEmpty(),
            $foreach_context->vars_in_scope[$var_id],
            null,
            $statements_analyzer,
            true, // inside loop ?
            $statements_analyzer->getTemplateTypeMap() ?? [],
        );
    }

    /**
     * Each iteration starts with an item in the array at its key, unless an earlier one may have removed it: reading it
     * is not reported, although the array may not have each of its keys
     */
    private static function rememberItemAtKey(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        ?string $array_var_id,
        ?Union $iterator_type,
        Union $value_type,
        Context $foreach_context,
    ): void {
        $key_var_id = self::getPlainVarId($stmt->keyVar);

        if ($key_var_id === null
            || $array_var_id === null
            || $iterator_type === null
            || $stmt->byRef
            || !self::mayMissAKey($statements_analyzer->codebase, $iterator_type)
        ) {
            return;
        }

        $item_var_id = $array_var_id . '[' . $key_var_id . ']';
        $target_var_ids = AssignmentAnalyzer::getTargetVarIds($statements_analyzer, $stmt->valueVar)
            + [$key_var_id => true];

        // `foreach ($a as $k => $a)`: the id names another array afterwards
        if (FormulaGenerator::isChangedByAnyAssigned($array_var_id, $target_var_ids)
            || array_any(
                $target_var_ids,
                static fn(bool $_, string $var_id): bool
                    => self::isSharedByReference($statements_analyzer, $foreach_context, $var_id),
            )
            || self::mayLoseAnItem($statements_analyzer, $stmt, $array_var_id, $key_var_id, $foreach_context)
        ) {
            return;
        }

        $foreach_context->vars_in_scope[$item_var_id] = $value_type->setProperties([
            'by_ref' => false,
            'parent_nodes' => [],
            'offset_asserted_set' => true,
            // so that checking it is not reported as redundant
            'possibly_missing_offset' => true,
        ]);
    }

    /**
     * The arguments of the calls that the called function may take by reference, as far as is known before the calls
     * are analysed
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @return list<PhpParser\Node\Expr>
     */
    private static function getArgumentsPossiblyWritten(StatementsAnalyzer $statements_analyzer, array $stmts): array
    {
        $functions = $statements_analyzer->codebase->functions;
        $written = [];

        foreach ((new NodeFinder())->findInstanceOf($stmts, PhpParser\Node\Expr\CallLike::class) as $call) {
            if ($call->isPartialFunctionApplication()) {
                continue;
            }

            $params = null;

            if ($call instanceof PhpParser\Node\Expr\FuncCall && $call->name instanceof PhpParser\Node\Name) {
                $function_id = strtolower($functions->getCalledFunctionName($call->name, $statements_analyzer));
                $params = $functions->findStorage($statements_analyzer, $function_id)->params
                    ?? InternalCallMapHandler::getCallablesFromCallMap($function_id)[0]->params
                    ?? null;
            }

            foreach ($call->getArgs() as $offset => $arg) {
                if ($params === null || ArgumentsAnalyzer::passesByReference($params, [$offset => $arg])) {
                    $written[] = $arg->value;
                }
            }
        }

        return $written;
    }

    /**
     * Whether an iteration may change the array otherwise than by writing or removing its own item, which leaves those
     * of the next iterations as they are
     */
    private static function mayLoseAnItem(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        string $array_var_id,
        string $key_var_id,
        Context $context,
    ): bool {
        $finder = new NodeFinder();
        $names = self::getNamesInPath($stmt->expr);

        if ($names === null
            || self::isSharedByReference($statements_analyzer, $context, $array_var_id)
            || self::isSharedByReference($statements_analyzer, $context, $names[0])
            || $finder->findFirst($stmt->stmts, ExpressionIdentifier::mayWriteAnyVariable(...)) !== null
        ) {
            return true;
        }

        if ($context->is_global) {
            $names[] = '$GLOBALS';
        }

        // other code can write a property or a global variable
        if (($context->is_global || count($names) > 1 || !str_starts_with($names[0], '$'))
            && $finder->findFirst(
                $stmt->stmts,
                static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\CallLike
                    || $node instanceof PhpParser\Node\Expr\Yield_
                    || $node instanceof PhpParser\Node\Expr\YieldFrom,
            ) !== null
        ) {
            return true;
        }

        $written_exprs = [
            ...FormulaGenerator::getWrittenExprs($stmt->stmts, false),
            ...self::getArgumentsPossiblyWritten($statements_analyzer, $stmt->stmts),
        ];
        $writes_key = isset(
            FormulaGenerator::getRootVarIds($written_exprs, $statements_analyzer->getFQCLN())[$key_var_id],
        );

        foreach ($written_exprs as $target) {
            while ($target instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                if (!$writes_key && ExpressionIdentifier::getExtendedVarId(
                    $target,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                ) === $array_var_id . '[' . $key_var_id . ']') {
                    continue 2;
                }

                $target = $target->var;
            }

            $written_name = is_string($target) ? $target : self::getWrittenName($target);

            if ($written_name === null || in_array($written_name, $names, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The names of the variable and of the properties an array is reached through, null when it is also reached through
     * something else: a call, an offset that is not a literal (`$a[$i]`)...
     *
     * @return non-empty-list<string>|null
     * @psalm-capabilities read-props
     */
    private static function getNamesInPath(PhpParser\Node\Expr $expr): ?array
    {
        $names = [];

        while (true) {
            if ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                if (!$expr->dim instanceof PhpParser\Node\Scalar) {
                    return null;
                }

                $expr = $expr->var;

                continue;
            }

            $name = self::getWrittenName($expr);

            if ($name === null || $name === '') {
                return null;
            }

            $names = [$name, ...$names];

            if (!$expr instanceof PhpParser\Node\Expr\PropertyFetch
                && !$expr instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            ) {
                return $names;
            }

            $expr = $expr->var;
        }
    }

    /**
     * The name of the variable or property, whatever object or class the property is one of. Null when it is not known,
     * and an empty string for anything else.
     *
     * @psalm-capabilities read-props
     */
    private static function getWrittenName(PhpParser\Node\Expr $expr): ?string
    {
        return match (true) {
            $expr instanceof PhpParser\Node\Expr\Variable => is_string($expr->name) ? '$' . $expr->name : null,
            $expr instanceof PhpParser\Node\Expr\PropertyFetch,
            $expr instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                => $expr->name instanceof PhpParser\Node\Identifier ? '->' . $expr->name->name : null,
            $expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
                => $expr->name instanceof PhpParser\Node\VarLikeIdentifier ? '::' . $expr->name->name : null,
            default => '',
        };
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function isSharedByReference(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_id,
    ): bool {
        return $statements_analyzer->isCapturedByReference($var_id)
            || isset($context->references_in_scope[$var_id])
            || isset($context->references_to_external_scope[$var_id])
            || ($context->referenced_counts[$var_id] ?? 0) > 0;
    }

    /**
     * Whether reading an item at a key the array can have may be reported, as the array may not have that key
     *
     * @psalm-mutation-free
     */
    private static function mayMissAKey(Codebase $codebase, Union $array_type): bool
    {
        $may_miss_a_key = false;

        foreach ($array_type->getAtomicTypes() as $type) {
            if ($type instanceof TKeyedArray) {
                $may_miss_a_key = $may_miss_a_key
                    || array_any($type->properties, static fn(Union $item): bool => $item->possibly_undefined);
                $unlisted_key_type = $type->fallback_params[0] ?? null;
            } elseif ($type instanceof TArray) {
                $unlisted_key_type = $type->type_params[0];
            } else {
                return false;
            }

            $may_miss_a_key = $may_miss_a_key
                || ($codebase->config->ensure_array_string_offsets_exist && $unlisted_key_type?->hasLiteralString())
                || ($codebase->config->ensure_array_int_offsets_exist && $unlisted_key_type?->hasLiteralInt());
        }

        return $may_miss_a_key;
    }

    /**
     * The value variable of a foreach by reference is no longer bound to what it references, nor what references it
     */
    private static function releaseValueVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        Union $value_type,
        Context $context,
        Context $foreach_context,
    ): void {
        $value_var_id = self::getByRefVarId($stmt);

        if ($value_var_id === null || !$stmt->valueVar instanceof PhpParser\Node\Expr\Variable) {
            return;
        }

        AssignmentAnalyzer::releaseBinding(
            $statements_analyzer,
            $foreach_context,
            $stmt->valueVar,
            $value_var_id,
            $value_type,
        );
        // before the loop is merged into it, which writes to what its references are bound to
        $context->detachReferencesReboundWhere(
            [$value_var_id => 'an item'] + $foreach_context->references_in_scope,
            $statements_analyzer,
            [$stmt],
        );
    }

    /**
     * What is written to the value variable of a foreach by reference is written to an item of the array
     */
    private static function bindToAnItem(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        ?string $array_var_id,
        Context $context,
        Context $foreach_context,
    ): void {
        $value_var_id = self::getByRefVarId($stmt);

        if ($value_var_id === null) {
            return;
        }

        $foreach_context->references_to_external_scope[$value_var_id]
            = AssignmentAnalyzer::isItemExternal($statements_analyzer, $stmt->expr, $context)
            // an item of the local array is bound to an external reference
            || ($array_var_id !== null && array_any(
                $context->references_to_external_scope,
                static fn(bool $is_external, string $reference_id): bool => $is_external
                    && str_starts_with($reference_id, $array_var_id . '['),
            ));
        $foreach_context->forgetReferencesPossiblyBound($value_var_id);

        if (isset($foreach_context->vars_in_scope[$value_var_id])) {
            $foreach_context->vars_in_scope[$value_var_id] = GlobalStateAnalyzer::propagateToItem(
                $foreach_context->vars_in_scope[$value_var_id],
                $statements_analyzer->node_data->getType($stmt->expr),
                true,
            );
        }

        // what is written to the value is written to an item of the property
        $item_type = $array_var_id !== null
            ? AssignmentAnalyzer::getReferencedPropertyItemType($statements_analyzer, $stmt->expr, $foreach_context)
            : null;

        if ($item_type !== null && !$item_type->hasMixed()) {
            $foreach_context->byref_constraints[$value_var_id] = new ReferenceConstraint(
                $item_type,
                false,
                ['an item of ' . $array_var_id],
                $item_type,
            );
        }
    }

    /**
     * Marks the keys of a destructured value the loop may change: those that read a variable the loop assigns (in the
     * body, the targets or the keys themselves) or that a reference shares, a property or what a call returns, and
     * every key that reads a variable when the body may set variables by name
     */
    private static function markDestructuredKeysChangedByLoop(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        Context $context,
    ): void {
        if (!$stmt->valueVar instanceof PhpParser\Node\Expr\List_
            && !$stmt->valueVar instanceof PhpParser\Node\Expr\Array_
        ) {
            return;
        }

        $finder = new NodeFinder();

        // the other keys are constant
        $computed_keys = array_filter(
            array_map(
                static fn(PhpParser\Node\ArrayItem $item): ?PhpParser\Node\Expr => $item->key,
                $finder->findInstanceOf($stmt->valueVar, PhpParser\Node\ArrayItem::class),
            ),
            static fn(?PhpParser\Node\Expr $key): bool => $key !== null
                && !$key instanceof PhpParser\Node\Scalar\String_
                && !$key instanceof PhpParser\Node\Scalar\Int_,
        );

        if ($computed_keys === []) {
            return;
        }

        $assigned_var_ids = AssignmentMapVisitor::collect(
            [$stmt->valueVar, ...$stmt->stmts],
            $statements_analyzer->getFQCLN(),
        )->getAssignedVarIds()
            + AssignmentAnalyzer::getDestructuredVarIds($stmt->valueVar)
            + ($stmt->keyVar ? AssignmentAnalyzer::getTargetVarIds($statements_analyzer, $stmt->keyVar) : []);

        $sets_variables_by_name = $finder->findFirst(
            $stmt->stmts,
            ExpressionIdentifier::mayWriteAnyVariable(...),
        ) !== null;

        $is_changeable = static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\Variable
            ? !is_string($node->name)
                || $sets_variables_by_name
                || isset($assigned_var_ids['$' . $node->name])
                || isset($context->references_in_scope['$' . $node->name])
                || isset($context->references_to_external_scope['$' . $node->name])
                || ($context->referenced_counts['$' . $node->name] ?? 0) > 0
            : $node instanceof PhpParser\Node\Expr\PropertyFetch
                || $node instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                || $node instanceof PhpParser\Node\Expr\StaticPropertyFetch
                || $node instanceof PhpParser\Node\Expr\CallLike;

        foreach ($computed_keys as $key) {
            $key->setAttribute(
                AssignmentAnalyzer::CHANGED_BY_LOOP_ATTRIBUTE,
                $finder->findFirst($key, $is_changeable) !== null,
            );
        }
    }

    /**
     * A loop over a literal array that is not left early runs its body with each of its keys and values: what every
     * iteration leaves in the offset of an array at the key or value variable, it leaves at each literal offset. After
     * `foreach (['a', 'b'] as $k)` whose iterations end with `$data[$k]` a string, `$data['a']` and `$data['b']` are.
     */
    private static function addOffsetsOfEveryItem(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        Context $inner_loop_context,
        LoopScope $loop_scope,
    ): void {
        $iterator_type = $statements_analyzer->node_data->getType($stmt->expr);

        if ($iterator_type === null
            || !$iterator_type->isSingleAtomic()
            || in_array(ScopeAnalyzer::ACTION_BREAK, $loop_scope->final_actions, true)
        ) {
            return;
        }

        $array = $iterator_type->getSingleAtomic();

        if (!$array instanceof TKeyedArray
            || $array->fallback_params !== null
            || array_any($array->properties, static fn(Union $property): bool => $property->possibly_undefined)
        ) {
            return;
        }

        /** @var array<string, list<int|string>> */
        $offsets_by_var_id = [];

        $key_var_id = self::getPlainVarId($stmt->keyVar);
        $value_var_id = self::getPlainVarId($stmt->valueVar);

        if ($key_var_id !== null) {
            $offsets_by_var_id[$key_var_id] = array_map(
                static fn(int|string $key): int|string => is_string($key)
                    ? ExpressionIdentifier::quoteOffset($key)
                    : $key,
                array_keys($array->properties),
            );
        }

        // the key is assigned after the value, so a value variable of the same name ends with the key
        if ($value_var_id !== null && $value_var_id !== $key_var_id) {
            $offsets = [];

            foreach ($array->properties as $property) {
                $value = $property->isSingleAtomic() ? $property->getSingleAtomic() : null;

                if ($value instanceof TLiteralInt) {
                    $offsets[] = $value->value;
                } elseif ($value instanceof TLiteralString) {
                    $offsets[] = ExpressionIdentifier::getLiteralOffsetId($value->value);
                } else {
                    $offsets = null;
                    break;
                }
            }

            if ($offsets !== null) {
                $offsets_by_var_id[$value_var_id] = $offsets;
            }
        }

        // the offsets of a plain variable at the key or value variable where an iteration ends
        $offset_types = [];

        foreach ($offsets_by_var_id as $offset_var_id => $_) {
            $suffix = '[' . $offset_var_id . ']';

            foreach ($inner_loop_context->vars_in_scope as $var_id => $type) {
                $array_var_id = substr($var_id, 0, -strlen($suffix));

                if (str_ends_with($var_id, $suffix)
                    && preg_match('/^\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $array_var_id) === 1
                ) {
                    $offset_types[$offset_var_id][$array_var_id] = $type;
                }
            }
        }

        // a goto may leave the loop early
        if ($offset_types === [] || KeysWrittenByForeach::mayJumpOrWriteAnyVariable($stmt->stmts)) {
            return;
        }

        $written_var_ids = FormulaGenerator::getRootVarIds(
            FormulaGenerator::getWrittenExprs($stmt->stmts, false, $statements_analyzer->node_data),
            $statements_analyzer->getFQCLN(),
        );

        // the targets of the loop change on every iteration
        $target_var_ids = AssignmentAnalyzer::getTargetVarIds($statements_analyzer, $stmt->valueVar)
            + ($stmt->keyVar ? AssignmentAnalyzer::getTargetVarIds($statements_analyzer, $stmt->keyVar) : []);

        $context = $loop_scope->loop_parent_context;

        // what the body writes or a reference shares
        $may_change = static fn(string $var_id): bool => isset($written_var_ids[$var_id])
            || self::isSharedByReference($statements_analyzer, $context, $var_id);

        $codebase = $statements_analyzer->codebase;

        foreach ($offset_types as $offset_var_id => $types) {
            if ($may_change($offset_var_id)) {
                continue;
            }

            foreach ($types as $array_var_id => $type) {
                if (isset($target_var_ids[$array_var_id]) || $may_change($array_var_id)) {
                    continue;
                }

                foreach ($offsets_by_var_id[$offset_var_id] as $offset) {
                    $item_var_id = $array_var_id . '[' . $offset . ']';
                    $known_type = $context->vars_in_scope[$item_var_id] ?? null;

                    if ($known_type === null || !UnionTypeComparator::isContainedBy($codebase, $known_type, $type)) {
                        $context->vars_in_scope[$item_var_id] = $type;
                    }
                }
            }
        }
    }

    /**
     * Stops the recording of the issues of a loop body analysed with an item that is never, and reports the ones
     * that are not due to the item
     */
    private static function reportWhatIsNotDueToANeverItem(): void
    {
        $recorded_issues = IssueBuffer::clearRecordingLevel();
        IssueBuffer::stopRecording();

        foreach ($recorded_issues as $recorded_issue) {
            if (!isset(self::ISSUES_OF_A_NEVER_ITEM[$recorded_issue::class])) {
                IssueBuffer::bubbleUp($recorded_issue);
            }
        }
    }

    /**
     * What the key and the value variables of a foreach take from the iterated value, for the data flow
     */
    private static function trackKeyAndValueNodes(
        PhpParser\Node\Stmt\Foreach_ $stmt,
        ?Union $iterator_type,
        ?string $foreach_marker,
        Context $foreach_context,
    ): void {
        $key_var_id = self::getPlainVarId($stmt->keyVar);
        // a reference to the item is no copy of it
        $copied_var_id = $stmt->byRef ? null : self::getPlainVarId($stmt->valueVar);

        if ($key_var_id === null || !isset($foreach_context->vars_in_scope[$key_var_id])) {
            return;
        }

        $key_node_ids = ArrayAssignmentAnalyzer::getValueNodeIds($foreach_context->vars_in_scope[$key_var_id]);

        if ($key_node_ids === []) {
            return;
        }

        if ($copied_var_id !== null
            && isset($foreach_context->vars_in_scope[$copied_var_id])
            && $iterator_type !== null
            && $iterator_type->parent_nodes
            && ArrayAssignmentAnalyzer::hasElementsOfItsOwn($iterator_type)
        ) {
            $value_node_ids = ArrayAssignmentAnalyzer::getValueNodeIds(
                $foreach_context->vars_in_scope[$copied_var_id],
            );

            if ($value_node_ids !== []) {
                $foreach_context->foreach_element_copies[$copied_var_id] = [
                    $key_var_id,
                    $key_node_ids,
                    $value_node_ids,
                    $iterator_type->parent_nodes,
                ];
            }
        }

        if ($foreach_marker !== null) {
            $foreach_context->foreach_keys[$key_var_id] = [$key_node_ids, $foreach_marker];
        }
    }

    /**
     * What a foreach by reference writes to the items of the array it iterates over
     */
    private static function writeItemsByRef(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        ?string $array_var_id,
        Context $context,
        Context $inner_loop_context,
        LoopScope $loop_scope,
    ): void {
        $value_var_id = self::getByRefVarId($stmt);

        if ($value_var_id === null) {
            return;
        }

        $is_in_scope = $array_var_id !== null && isset($context->vars_in_scope[$array_var_id]);

        if (!$is_in_scope && self::isItemOfAnObject($statements_analyzer, $stmt->expr)) {
            return;
        }

        $array_type = $is_in_scope
            ? $context->vars_in_scope[$array_var_id]
            : $statements_analyzer->node_data->getType($stmt->expr);

        if ($array_type !== null) {
            self::addItemsWrittenByRef(
                $statements_analyzer,
                $stmt,
                $is_in_scope ? $array_var_id : null,
                $array_type,
                $value_var_id,
                $context,
                $inner_loop_context,
                $loop_scope,
            );
        }

        self::taintItemsWrittenByRef(
            $statements_analyzer,
            $stmt,
            $array_var_id,
            $value_var_id,
            $context,
            $inner_loop_context,
        );
    }

    /**
     * The items of the array a foreach by reference iterates over may hold, after the loop, what the value variable
     * holds where an iteration ends or where the loop is left, under each of their keys. Not what it held before the
     * loop: the context after the loop has it where the loop was not entered, but then nothing was written.
     *
     * @param ?string $array_var_id null when the array is not in scope under an id (`$rows[f()]`)
     */
    private static function addItemsWrittenByRef(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        ?string $array_var_id,
        Union $array_type,
        string $value_var_id,
        Context $context,
        Context $inner_loop_context,
        LoopScope $loop_scope,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $written_type = null;

        // where an iteration ends, and where the loop is broken out of (see BreakAnalyzer), whether the variable
        // was defined before the loop or not
        foreach ([
            $inner_loop_context->vars_in_scope[$value_var_id] ?? null,
            $loop_scope->possibly_redefined_loop_parent_vars[$value_var_id] ?? null,
            $loop_scope->possibly_defined_loop_parent_vars[$value_var_id] ?? null,
            $loop_scope->vars_at_passing_jumps[$value_var_id] ?? null,
        ] as $item_type) {
            if ($item_type !== null) {
                $written_type = Type::combineUnionTypes($item_type, $written_type, $codebase);
            }
        }

        if ($written_type === null) {
            return;
        }

        $written_type = $written_type->setProperties(['by_ref' => false, 'parent_nodes' => []]);

        $iterated_exprs = [];
        $written_exprs = FormulaGenerator::getExprsWrittenAsAWhole(
            $stmt->stmts,
            false,
            $statements_analyzer->node_data,
            $iterated_exprs,
        );
        $value_var_name = substr($value_var_id, 1);
        // iterating an item by reference adds no key to it
        $written_keys = self::getKeysWrittenToTheItem($written_exprs, $value_var_name);
        $may_detach_value = self::mayDetachTheValueVariable($stmt->stmts, $value_var_name);

        // a loop that is not left early visits every item, and an iteration that leaves the variable as it was
        // keeps the item's type in what it ends with: when an item's type isn't in the written type, every
        // iteration wrote the variable
        $visits_every_item = $array_var_id !== null
            && !in_array(ScopeAnalyzer::ACTION_BREAK, $loop_scope->final_actions, true)
            && !$may_detach_value
            && !self::mayWriteTheArrayOtherwise(
                $statements_analyzer,
                $stmt,
                [...$written_exprs, ...$iterated_exprs],
                $array_var_id,
                $value_var_id,
                $context,
            );

        $item_after_loop = static function (Union $item) use (
            $codebase,
            $written_type,
            $written_keys,
            $visits_every_item,
        ): Union {
            $item_written_type = self::withoutKeysOfNarrowing($written_type, $item, $written_keys);

            return $visits_every_item && !UnionTypeComparator::isContainedBy($codebase, $item, $item_written_type)
                ? $item_written_type
                : Type::combineUnionTypes($item, $item_written_type, $codebase);
        };

        $atomic_types = [];

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                $properties = [];

                foreach ($atomic_type->properties as $key => $property) {
                    $properties[$key] = $item_after_loop($property)
                        ->setPossiblyUndefined($property->possibly_undefined);
                }

                $is_non_empty = $atomic_type->isNonEmpty();
                $atomic_type = $atomic_type->setIsCallable(false)->withItems(
                    $properties,
                    $atomic_type->fallback_params === null ? null : [
                        $atomic_type->fallback_params[0],
                        $item_after_loop($atomic_type->fallback_params[1]),
                    ],
                );

                // the merged keys of disjoint shapes don't say that each of them has an item
                if ($is_non_empty && $atomic_type instanceof TKeyedArray) {
                    $atomic_type = $atomic_type->setNonEmpty();
                }
            } elseif ($atomic_type instanceof TArray && !$atomic_type->isEmptyArray()) {
                $atomic_type = $atomic_type->setTypeParams([
                    $atomic_type->type_params[0],
                    $item_after_loop($atomic_type->type_params[1]),
                ]);
            }

            $atomic_types[] = $atomic_type;
        }

        $array_type_after_loop = $array_type->setTypes($atomic_types);

        if ($array_var_id !== null) {
            $context->vars_in_scope[$array_var_id] = $array_type_after_loop;
            $context->removeDescendents($array_var_id, $array_type, null, $statements_analyzer, false);
        }

        // the type of an item of several keys or shapes is not that of each of them
        if ($may_detach_value
            || $written_keys !== []
            || self::getKeysWrittenToTheItem($iterated_exprs, $value_var_name) !== []
        ) {
            ArrayAssignmentAnalyzer::updateArraysHoldingItemWrittenByRef(
                $statements_analyzer,
                $stmt->expr,
                $array_type_after_loop,
                $context,
            );
        }
    }

    /**
     * What an iteration may have written to an item is not the keys that a test of the variable added to its shape:
     * `isset($row['name'])` makes `name?: mixed` part of the type of `$row`, but nothing wrote it into the item. Such a
     * key is possibly undefined, of an unknown type, not one of the keys the items have, and not assigned in the loop.
     *
     * @param array<int|string, true>|null $written_keys the keys the loop assigns, null when it may assign any
     * @psalm-capabilities read-props
     */
    private static function withoutKeysOfNarrowing(Union $written_type, Union $item_type, ?array $written_keys): Union
    {
        if ($written_keys === null) {
            return $written_type;
        }

        $item_keys = [];

        foreach ($item_type->getAtomicTypes() as $item_atomic_type) {
            if ($item_atomic_type instanceof TNull) {
                continue;
            }

            if (!$item_atomic_type instanceof TKeyedArray) {
                return $written_type;
            }

            $item_keys += $item_atomic_type->properties;
        }

        $atomic_types = [];
        $changed = false;

        foreach ($written_type->getAtomicTypes() as $written_atomic_type) {
            if ($written_atomic_type instanceof TKeyedArray) {
                $properties = array_filter(
                    $written_atomic_type->properties,
                    static fn(Union $property, int|string $key): bool => isset($item_keys[$key])
                        || isset($written_keys[$key])
                        || !$property->possibly_undefined,
                    ARRAY_FILTER_USE_BOTH,
                );

                if ($properties !== [] && count($properties) !== count($written_atomic_type->properties)) {
                    $written_atomic_type = $written_atomic_type->setProperties($properties);
                    $changed = true;
                }
            }

            $atomic_types[] = $written_atomic_type;
        }

        return $changed ? $written_type->setTypes($atomic_types) : $written_type;
    }

    /**
     * The keys written in the array held by the variable (`$row['name'] = ...`, also as the start of a longer path),
     * null when one is not a literal (`$row[$k] = ...`, `$row[] = ...`)
     *
     * @param list<PhpParser\Node\Expr|string> $written_exprs what the body writes
     * @return array<int|string, true>|null
     * @psalm-capabilities read-props
     */
    private static function getKeysWrittenToTheItem(array $written_exprs, string $var_name): ?array
    {
        $keys = [];

        foreach ($written_exprs as $target) {
            $dim = is_string($target)
                ? ($target === '$' . $var_name ? null : false)
                : self::getKeyOfTheItem($target, $var_name);

            if ($dim === false) {
                continue;
            }

            if ($dim === null) {
                return null;
            }

            $keys[$dim] = true;
        }

        return $keys;
    }

    /**
     * Whether the body may end what the value variable is a reference to, so that an iteration does not write the
     * item: it unsets the variable, assigns it by reference or makes a reference to it, binds it another way, may
     * write any variable, or jumps with a `goto` over the statements that write it
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     */
    private static function mayDetachTheValueVariable(array $stmts, string $var_name): bool
    {
        $is_the_variable = static fn(?PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\Variable
            && $node->name === $var_name;

        return (new NodeFinder())->findFirst(
            $stmts,
            static function (PhpParser\Node $node) use ($is_the_variable, $var_name): bool {
                if ($node instanceof PhpParser\Node\Stmt\Goto_ || ExpressionIdentifier::mayWriteAnyVariable($node)) {
                    return true;
                }

                if ($node instanceof PhpParser\Node\Stmt\Unset_) {
                    return array_any($node->vars, $is_the_variable);
                }

                if ($node instanceof PhpParser\Node\Expr\AssignRef) {
                    return $is_the_variable($node->var) || $is_the_variable($node->expr);
                }

                // `[&$v] = $a`, `list('k' => &$v) = $a`
                if ($node instanceof PhpParser\Node\ArrayItem) {
                    return $node->byRef && $is_the_variable($node->value);
                }

                if ($node instanceof PhpParser\Node\Stmt\Foreach_) {
                    return $is_the_variable($node->valueVar) || $is_the_variable($node->keyVar);
                }

                if ($node instanceof PhpParser\Node\Stmt\Global_) {
                    return array_any($node->vars, $is_the_variable);
                }

                if ($node instanceof PhpParser\Node\Stmt\StaticVar) {
                    return $node->var->name === $var_name;
                }

                return false;
            },
        ) !== null;
    }

    /**
     * Whether the body may write to the iterated array other than through the value variable: a write to it or to one
     * of its offsets, or, when the array is a property or a reference, a call (or a write to another variable, which
     * may be bound to it)
     *
     * @param list<PhpParser\Node\Expr|string> $written_exprs what the body writes
     */
    private static function mayWriteTheArrayOtherwise(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        array $written_exprs,
        string $array_var_id,
        string $value_var_id,
        Context $context,
    ): bool {
        $array_root = self::getRootVariableName($stmt->expr);

        if ($array_root === null || $array_root === '') {
            return true;
        }

        $array_root_id = '$' . $array_root;

        $value_var_name = substr($value_var_id, 1);

        $is_reference = $statements_analyzer->isCapturedByReference($array_root_id)
            || isset($context->references_to_external_scope[$array_var_id])
            || isset($context->references_in_scope[$array_var_id])
            || array_any(
                $context->references_in_scope,
                static fn(string $referenced_id, string $reference_id): bool => $referenced_id === $array_var_id
                    && $reference_id !== $value_var_id,
            );
        $any_call_writes = $is_reference || str_contains($array_var_id, '->') || str_contains($array_var_id, '::');

        if ($any_call_writes
            && (new NodeFinder())->findFirstInstanceOf($stmt->stmts, PhpParser\Node\Expr\CallLike::class) !== null
        ) {
            return true;
        }

        return array_any(
            $written_exprs,
            static function (PhpParser\Node\Expr|string $target) use (
                $array_root,
                $value_var_name,
                $is_reference,
            ): bool {
                $root = is_string($target) ? substr($target, 1) : self::getRootVariableName($target);

                return $root === null
                    || $root === $array_root
                    || ($is_reference && $root !== '' && $root !== $value_var_name);
            },
        );
    }

    /**
     * The name of the variable an expression is a part of (`$a` of `$a['k']->p`), null when it is not one with a name,
     * and an empty string when it is part of no variable (`f()['k']`, `[1, 2]`)
     *
     * @psalm-capabilities read-props
     */
    private static function getRootVariableName(PhpParser\Node\Expr $expr): ?string
    {
        while ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch
            || $expr instanceof PhpParser\Node\Expr\PropertyFetch
            || $expr instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            if ($expr instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
                return $expr->class instanceof PhpParser\Node\Name ? '::' . strtolower($expr->class->toString()) : null;
            }

            $expr = $expr->var;
        }

        if (!$expr instanceof PhpParser\Node\Expr\Variable) {
            return '';
        }

        return is_string($expr->name) ? $expr->name : null;
    }

    /**
     * @return int|string|false|null the literal key an expression reaches in the array held by the variable (the
     *                                first one of a longer path), null when the key is not a literal or the expression
     *                                is the variable itself, false when the expression is not part of the variable
     * @psalm-capabilities read-props
     */
    private static function getKeyOfTheItem(PhpParser\Node\Expr $expr, string $var_name): int|string|false|null
    {
        $dim = null;
        $target = $expr;

        while ($target instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $dim = $target->dim;
            $target = $target->var;
        }

        if (!$target instanceof PhpParser\Node\Expr\Variable || $target->name !== $var_name) {
            return false;
        }

        if ($expr === $target
            || (!$dim instanceof PhpParser\Node\Scalar\String_ && !$dim instanceof PhpParser\Node\Scalar\Int_)
        ) {
            return null;
        }

        return $dim->value;
    }

    /**
     * Whether the expression is what the offsetGet() of an object gives, which is no part of what the object holds
     *
     * @psalm-capabilities read-props
     */
    private static function isItemOfAnObject(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Expr $expr): bool
    {
        while ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $expr = $expr->var;

            if ($statements_analyzer->node_data->getType($expr)?->hasObjectType() === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a foreach by reference writes through its value variable is in the array it iterates over
     * (see ArrayAssignmentAnalyzer): what the variable holds where an iteration ends, and where the loop
     * is left.
     */
    private static function taintItemsWrittenByRef(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        ?string $array_var_id,
        string $value_var_id,
        Context $context,
        Context $inner_loop_context,
    ): void {
        if (!($graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())) {
            return;
        }

        $item_parent_nodes = [];

        foreach ([$inner_loop_context, $context] as $item_context) {
            if (isset($item_context->vars_in_scope[$value_var_id])) {
                $item_parent_nodes += $item_context->vars_in_scope[$value_var_id]->parent_nodes;
            }
        }

        if (!$item_parent_nodes) {
            return;
        }

        $type_in_scope = $array_var_id === null ? null : $context->vars_in_scope[$array_var_id] ?? null;
        $array_type = $type_in_scope
            ?? $statements_analyzer->node_data->getType($stmt->expr)
            ?? Type::getMixed();

        $array_node = DataFlowNode::getForAssignment(
            $array_var_id ?? 'array',
            new CodeLocation($statements_analyzer, $stmt->expr),
        );

        $graph->addNode($array_node);

        foreach ($item_parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $array_node, 'arrayvalue-assignment');
        }

        foreach ($array_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $array_node, '=');
        }

        $array_type = $array_type->setParentNodes([$array_node->id => $array_node]);

        if ($array_var_id !== null && $type_in_scope !== null) {
            $context->vars_in_scope[$array_var_id] = $array_type;
        }

        $expr = $stmt->expr;

        // so do the arrays the array iterated over is an item of
        if ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            [$expr, $array_type] = ArrayAssignmentAnalyzer::taintArraysHoldingItem(
                $statements_analyzer,
                $expr,
                $array_type,
                $context,
            );
        }

        // the property iterated over holds them too (see InstancePropertyAssignmentAnalyzer)
        if ($expr instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
            StaticPropertyAssignmentAnalyzer::taintPropertyWrittenByRef(
                $statements_analyzer,
                $expr,
                $array_type,
                $context,
            );
        } elseif ($expr instanceof PhpParser\Node\Expr\PropertyFetch
            && ($prop_name = InstancePropertyFetchAnalyzer::getPropertyName($statements_analyzer, $expr)) !== null
            && ($object_type = $statements_analyzer->node_data->getType($expr->var))
            && $object_type->isSingleAtomic()
            && ($object_atomic_type = $object_type->getSingleAtomic()) instanceof TNamedObject
        ) {
            $codebase = $statements_analyzer->codebase;
            $property_id = $object_atomic_type->value . '::$' . $prop_name;
            $declaring_class = $codebase->properties->getDeclaringClassForProperty($property_id, true);

            if ($declaring_class !== null) {
                InstancePropertyAssignmentAnalyzer::taintProperty(
                    $statements_analyzer,
                    $expr,
                    $property_id,
                    $prop_name,
                    $codebase->classlike_storage_provider->get($declaring_class),
                    $array_type,
                    $context,
                );
            }
        }
    }

    /**
     * The keys and values an object iterated over gives come from what it holds: a generator, what it yields (see
     * YieldAnalyzer::taintGenerator()), another Traversable, what it was given. An array gives its keys and values
     * through their own types.
     *
     * @return array{?Union, ?Union}
     */
    private static function taintObjectIteration(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Union $iterator_type,
        ?Union $key_type,
        ?Union $value_type,
    ): array {
        // only taints: the variable use graph keeps the origins of mixed keys and values to report them
        $graph = $statements_analyzer->taint_flow_graph;

        if (!$graph || !$iterator_type->parent_nodes) {
            return [$key_type, $value_type];
        }

        $iterates_object = false;

        $atomic_types = $iterator_type->getAtomicTypes();

        while ($atomic_types) {
            $atomic_type = array_pop($atomic_types);

            // a template parameter iterates over what its bound does
            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = [...$atomic_types, ...CastAnalyzer::getTemplateBoundAtomics($atomic_type)];
                continue;
            }

            if ($atomic_type instanceof TNamedObject
                || $atomic_type instanceof TObject
                || $atomic_type instanceof TIterable
                || $atomic_type instanceof TMixed
            ) {
                $iterates_object = true;
            }
        }

        if (!$iterates_object) {
            return [$key_type, $value_type];
        }

        $location = new CodeLocation($statements_analyzer, $expr);

        $key_node = DataFlowNode::getForAssignment('foreach key', $location);
        $value_node = DataFlowNode::getForAssignment('foreach value', $location);

        $graph->addNode($key_node);
        $graph->addNode($value_node);

        foreach ($iterator_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $key_node, 'arraykey-fetch');
            $graph->addPath($parent_node, $value_node, 'arrayvalue-fetch');
        }

        return [
            ($key_type ?? Type::getMixed())->addParentNodes([$key_node->id => $key_node]),
            ($value_type ?? Type::getMixed())->addParentNodes([$value_node->id => $value_node]),
        ];
    }

    /**
     * The nodes of the values iterating over the objects of type $type gives
     *
     * @return array<string, DataFlowNode>
     */
    public static function getIterationValueNodes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Union $type,
        Context $context,
    ): array {
        $codebase = $statements_analyzer->codebase;

        [$key_type, $value_type] = self::taintObjectIteration($statements_analyzer, $expr, $type, null, null);

        [, $value_type] = self::taintAggregateIteration(
            $statements_analyzer,
            $expr,
            $type,
            $codebase,
            $context,
            $key_type,
            $value_type,
        );

        return $value_type->parent_nodes ?? [];
    }

    /**
     * The keys and values iterating over the IteratorAggregate objects of $aggregate_type gives come from the iterator
     * their getIterator() returns: what that iterator gives, and if it is an IteratorAggregate in turn, what its own
     * getIterator() returns.
     *
     * @return array{?Union, ?Union}
     */
    private static function taintAggregateIteration(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $aggregate_expr,
        Union $aggregate_type,
        Codebase $codebase,
        Context $context,
        ?Union $key_type,
        ?Union $value_type,
        int $depth = 0,
    ): array {
        if ($depth > 3 || !$statements_analyzer->taint_flow_graph) {
            return [$key_type, $value_type];
        }

        foreach ($aggregate_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject
                || !$codebase->classlikes->classOrInterfaceExists($atomic_type->value)
                || !self::classLikeIs($codebase, $context, $atomic_type->value, 'IteratorAggregate')
            ) {
                continue;
            }

            // a node holding the aggregate alone, which getIterator() is called on
            $aggregate = new VirtualMethodCall(
                $aggregate_expr,
                new VirtualIdentifier('getIterator', $aggregate_expr->getAttributes()),
                [],
                $aggregate_expr->getAttributes(),
            );

            $iterator_type = self::getFakeMethodCallType(
                $statements_analyzer,
                $aggregate,
                new Union([$atomic_type], ['parent_nodes' => $aggregate_type->parent_nodes]),
                $context,
                'getIterator',
            );

            if ($iterator_type === null) {
                continue;
            }

            [$key_type, $value_type] = self::taintObjectIteration(
                $statements_analyzer,
                $aggregate_expr,
                $iterator_type,
                $key_type,
                $value_type,
            );

            [$key_type, $value_type] = self::taintAggregateIteration(
                $statements_analyzer,
                $aggregate,
                $iterator_type,
                $codebase,
                $context,
                $key_type,
                $value_type,
                $depth + 1,
            );
        }

        return [$key_type, $value_type];
    }

    /**
     * The marker of foreach loop $stmt if an assignment in its body may put the values of the elements it
     * iterates over back under their key (see ArrayAssignmentAnalyzer::getForeachMarker()): where its function,
     * the loop and its body are, for the taint analysis to know where the value of an element is that of the
     * iteration it was fetched in (see TaintFlowResolution::scopeSlot()).
     */
    private static function getForeachMarker(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Foreach_ $stmt,
        Union $iterator_type,
    ): ?string {
        if ($statements_analyzer->getTaintFlowGraphWithSuppressed() === null
            || $stmt->byRef
            || !$stmt->keyVar instanceof PhpParser\Node\Expr\Variable
            || !is_string($stmt->keyVar->name)
            || $stmt->stmts === []
            || !$iterator_type->parent_nodes
            || !ArrayAssignmentAnalyzer::hasElementsOfItsOwn($iterator_type)
        ) {
            return null;
        }

        $key_name = $stmt->keyVar->name;

        $assignment = (new NodeFinder())->findFirst(
            $stmt->stmts,
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\Assign
                && $node->var instanceof PhpParser\Node\Expr\ArrayDimFetch
                && $node->var->dim instanceof PhpParser\Node\Expr\Variable
                && $node->var->dim->name === $key_name,
        );

        if ($assignment === null) {
            return null;
        }

        $source = $statements_analyzer->getSource();
        $function_location = $source instanceof FunctionLikeAnalyzer
            ? $source->getFunctionLikeStorage($statements_analyzer)->stmt_location
            : null;

        return implode(':', [
            $function_location->raw_file_start ?? $stmt->getStartFilePos(),
            $function_location->raw_file_end ?? $stmt->getEndFilePos(),
            $stmt->getStartFilePos(),
            $stmt->getEndFilePos(),
            $stmt->stmts[0]->getStartFilePos(),
            $statements_analyzer->getFilePath(),
        ]);
    }

    /**
     * @return false|null
     */
    public static function checkIteratorType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Union $iterator_type,
        Codebase $codebase,
        Context $context,
        ?Union &$key_type,
        ?Union &$value_type,
        bool &$always_non_empty_array,
        ?string $foreach_marker = null,
        bool $forwards_send = false,
    ): ?bool {
        if ($iterator_type->isNull()) {
            IssueBuffer::maybeAdd(
                new NullIterator(
                    'Cannot iterate over null',
                    new CodeLocation($statements_analyzer, $expr),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            // nothing is iterated
            $always_non_empty_array = false;
            $key_type = Type::getNever();
            $value_type = Type::getNever();

            return null;
        }

        if ($iterator_type->isNullable() && !$iterator_type->ignore_nullable_issues) {
            $always_non_empty_array = false;

            IssueBuffer::maybeAdd(
                new PossiblyNullIterator(
                    'Cannot iterate over nullable var ' . (string) $iterator_type,
                    new CodeLocation($statements_analyzer, $expr),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        } elseif ($iterator_type->isFalsable() && !$iterator_type->ignore_falsable_issues) {
            $always_non_empty_array = false;

            IssueBuffer::maybeAdd(
                new PossiblyFalseIterator(
                    'Cannot iterate over falsable var ' . (string) $iterator_type,
                    new CodeLocation($statements_analyzer, $expr),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        // the loop body only runs for the iterable part: null and false are skipped below

        $has_valid_iterator = false;
        $invalid_iterator_messages = [];
        $raw_object_types = [];

        // each type with the template parameter it is the bound of, if any
        $remaining_atomic_types = array_map(
            static fn(Atomic $atomic_type): array => [$atomic_type, null],
            array_values($iterator_type->getAtomicTypes()),
        );

        while ($remaining_atomic_types) {
            [$iterator_atomic_type, $bounded_template] = array_shift($remaining_atomic_types);

            // a template parameter iterates over every type of its bound
            if ($iterator_atomic_type instanceof TTemplateParam) {
                $bounded_template ??= $iterator_atomic_type;

                array_unshift($remaining_atomic_types, ...array_map(
                    static fn(Atomic $bound_type): array => [$bound_type, $bounded_template],
                    CastAnalyzer::getTemplateBoundAtomics($iterator_atomic_type),
                ));
                continue;
            }

            // and so does an object that is also one
            if ($iterator_atomic_type instanceof TNamedObject) {
                $objects = self::expandIntersectedTemplates($iterator_atomic_type);

                if ($objects !== [$iterator_atomic_type]) {
                    array_unshift($remaining_atomic_types, ...array_map(
                        static fn(TNamedObject $object): array => [$object, $bounded_template],
                        $objects,
                    ));
                    continue;
                }
            }

            // an empty array has no item to iterate over: what the loop body sees of one is never
            if ($iterator_atomic_type instanceof TArray && $iterator_atomic_type->isEmptyArray()) {
                $always_non_empty_array = false;
                $has_valid_iterator = true;
                $value_type = Type::combineUnionTypes($value_type, Type::getNever());
                $key_type = Type::combineUnionTypes($key_type, Type::getNever());

                // but for what its type doesn't tell
                if ($iterator_atomic_type->isFromTypeVariable()) {
                    $value_type = $value_type->setFromTypeVariable(true);
                    $key_type = $key_type->setFromTypeVariable(true);

                    ArrayFetchAnalyzer::taintArrayFetch(
                        $statements_analyzer,
                        $expr,
                        null,
                        $value_type,
                        $key_type,
                        foreach_marker: $foreach_marker,
                    );
                }

                continue;
            }

            if ($iterator_atomic_type instanceof TNull
                || $iterator_atomic_type instanceof TFalse
            ) {
                $always_non_empty_array = false;
                continue;
            }

            if ($iterator_atomic_type instanceof TArray
                || $iterator_atomic_type instanceof TKeyedArray
            ) {
                if ($iterator_atomic_type instanceof TKeyedArray) {
                    if (!$iterator_atomic_type->isNonEmpty()) {
                        $always_non_empty_array = false;
                    }

                    $iterated_var_id = self::getIteratedArrayId($statements_analyzer, $expr);

                    $iterator_atomic_type = $iterator_atomic_type->getGenericArrayType($iterated_var_id);

                    if ($iterated_var_id !== null) {
                        $context->list_key_bound_lists[$iterated_var_id] = true;
                    }
                } elseif (!$iterator_atomic_type instanceof TNonEmptyArray) {
                    $always_non_empty_array = false;
                }

                $value_type = Type::combineUnionTypes($value_type, $iterator_atomic_type->type_params[1]);

                $key_type_part = self::getKeyTypeOfAnArray($iterator_atomic_type->type_params[0]);

                $key_type = Type::combineUnionTypes($key_type, $key_type_part);

                ArrayFetchAnalyzer::taintArrayFetch(
                    $statements_analyzer,
                    $expr,
                    null,
                    $value_type,
                    $key_type,
                    foreach_marker: $foreach_marker,
                );

                $has_valid_iterator = true;
                continue;
            }

            $always_non_empty_array = false;

            if ($iterator_atomic_type instanceof TClassStringMap) {
                // the key is a class of the bound, and what is stored under it an object of that class
                $key_type = Type::combineUnionTypes(
                    $key_type,
                    ClassStringMapBoundReplacer::getKeyType($iterator_atomic_type),
                );

                $value_type = Type::combineUnionTypes(
                    $value_type,
                    ClassStringMapBoundReplacer::getValueType($iterator_atomic_type),
                );

                $has_valid_iterator = true;
            } elseif ($iterator_atomic_type instanceof Scalar || $iterator_atomic_type instanceof TVoid) {
                $invalid_iterator_messages[] = 'Cannot iterate over ' . $iterator_atomic_type->getId(false);

                // what the other types of the iterated value hold is still iterated
                $value_type = Type::getMixed()->setParentNodes($value_type->parent_nodes ?? []);
            } elseif ($iterator_atomic_type instanceof TObject ||
                $iterator_atomic_type instanceof TMixed ||
                $iterator_atomic_type instanceof TNever
            ) {
                $has_valid_iterator = true;
                $value_type = Type::getMixed();
                $key_type = Type::getMixed();

                ArrayFetchAnalyzer::taintArrayFetch(
                    $statements_analyzer,
                    $expr,
                    null,
                    $value_type,
                    $key_type,
                    foreach_marker: $foreach_marker,
                );

                $statements_analyzer->signalMutation(
                    Capabilities::ALL,
                    $context,
                    'iterating over an unknown object',
                    ImpureMethodCall::class,
                    $expr,
                );
            } elseif ($iterator_atomic_type instanceof TIterable) {
                [$intersection_key_type, $intersection_value_type] = $iterator_atomic_type->type_params;
                // each part of an intersection bounds what iterating over the value may do
                $iteration_capabilities = Capabilities::ALL;
                // without what the `_` of a parameter iterated here would charge to the callers
                $inferred_iteration_capabilities = Capabilities::ALL;
                $wildcard_path = PurityWildcardInference::getParamPath($statements_analyzer, $expr);

                foreach ([$iterator_atomic_type, ...array_values($iterator_atomic_type->extra_types)] as $part) {
                    if (!$part instanceof TIterable) {
                        continue;
                    }

                    $part_capabilities = CallPurityResolver::resolvePurity($part->purity, $statements_analyzer);
                    $iteration_capabilities &= $part_capabilities;

                    $inferred_iteration_capabilities &= $wildcard_path !== null
                        && PurityWildcardInference::isDefaultPurity($part->purity)
                        && PurityWildcardInference::record(
                            $wildcard_path[0],
                            $wildcard_path[1],
                            PurityWildcardPaths::purityArgument($wildcard_path[2], 'iterable', 0, ['impure']),
                        )
                            ? Capabilities::NONE
                            : $part_capabilities;

                    if ($part !== $iterator_atomic_type) {
                        $intersection_key_type = Type::intersectUnionTypes(
                            $intersection_key_type,
                            $part->type_params[0],
                            $codebase,
                        ) ?? Type::getMixed();
                        $intersection_value_type = Type::intersectUnionTypes(
                            $intersection_value_type,
                            $part->type_params[1],
                            $codebase,
                        ) ?? Type::getMixed();
                    }
                }

                $value_type = Type::combineUnionTypes($value_type, $intersection_value_type);
                // an iterable may be an array
                $key_type = Type::combineUnionTypes(
                    $key_type,
                    ArrayAnalyzer::getReadKeyType($intersection_key_type),
                );

                ArrayFetchAnalyzer::taintArrayFetch(
                    $statements_analyzer,
                    $expr,
                    null,
                    $value_type,
                    $key_type,
                    foreach_marker: $foreach_marker,
                );

                $has_valid_iterator = true;

                // what iterating over the iterable may do is its purity
                $statements_analyzer->signalMutation(
                    $iteration_capabilities,
                    $context,
                    'iterating over ' . $iterator_atomic_type->getId(),
                    ImpureMethodCall::class,
                    $expr,
                    $inferred_iteration_capabilities,
                );
            } elseif ($iterator_atomic_type instanceof TNamedObject) {
                if ($iterator_atomic_type->value !== 'Traversable' &&
                    $iterator_atomic_type->value !== $statements_analyzer->getClassName()
                ) {
                    if (ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                        $statements_analyzer,
                        $iterator_atomic_type->value,
                        new CodeLocation($statements_analyzer, $expr),
                        $context,
                        $statements_analyzer->getSuppressedIssues(),
                        new ClassLikeNameOptions(true, of_a_value: true),
                    ) === false) {
                        return false;
                    }
                }

                if (AtomicTypeComparator::isContainedBy(
                    $codebase,
                    $iterator_atomic_type,
                    new TIterable([Type::getMixed(), Type::getMixed()]),
                )) {
                    self::handleIterable(
                        $statements_analyzer,
                        $iterator_atomic_type,
                        $expr,
                        $codebase,
                        $context,
                        $key_type,
                        $value_type,
                        $has_valid_iterator,
                        $invalid_iterator_messages,
                        $forwards_send,
                        bounded_template: $bounded_template,
                    );
                } else {
                    $raw_object_types[] = $iterator_atomic_type->value;
                }

                // foreach calls the Iterator methods (or getIterator() and then those of the
                // iterator it returns) implicitly: what they may do is what the loop may do
                $statements_analyzer->signalMutation(
                    self::getObjectIterationCapabilities(
                        $statements_analyzer,
                        $iterator_atomic_type,
                        $expr,
                        $context,
                        false,
                    ),
                    $context,
                    'iterating over ' . $iterator_atomic_type->getId(),
                    ImpureMethodCall::class,
                    $expr,
                    // without what the `_` of a parameter iterated here would charge to the callers
                    PurityWildcardInference::getParamPath($statements_analyzer, $expr) === null
                        ? null
                        : self::getObjectIterationCapabilities(
                            $statements_analyzer,
                            $iterator_atomic_type,
                            $expr,
                            $context,
                            true,
                        ),
                );
            }
        }

        if ($raw_object_types !== []) {
            $message = 'Possibly undesired iteration over regular object ' . reset($raw_object_types);
            $location = new CodeLocation($statements_analyzer, $expr);

            IssueBuffer::maybeAdd(
                $has_valid_iterator
                    ? new PossibleRawObjectIteration($message, $location)
                    : new RawObjectIteration($message, $location),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if ($invalid_iterator_messages !== []) {
            $message = $invalid_iterator_messages[0];
            $location = new CodeLocation($statements_analyzer, $expr);

            IssueBuffer::maybeAdd(
                $has_valid_iterator
                    ? new PossiblyInvalidIterator($message, $location)
                    : new InvalidIterator($message, $location),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $key_type = $key_type
            ? GlobalStateAnalyzer::propagateToItem(
                TypeVariableResolver::resolveTopLevel($key_type, $codebase),
                $iterator_type,
            )
            : null;
        $value_type = $value_type
            ? GlobalStateAnalyzer::propagateToItem(
                TypeVariableResolver::resolveTopLevel($value_type, $codebase),
                $iterator_type,
            )
            : null;

        return null;
    }

    /**
     * @param list<string> $invalid_iterator_messages
     * @param ?TTemplateParam $bounded_template the template parameter $iterator_atomic_type is the bound of, which
     *      the iterator methods are called on
     */
    public static function handleIterable(
        StatementsAnalyzer $statements_analyzer,
        TNamedObject $iterator_atomic_type,
        PhpParser\Node\Expr $foreach_expr,
        Codebase $codebase,
        Context $context,
        ?Union &$key_type,
        ?Union &$value_type,
        bool &$has_valid_iterator,
        array &$invalid_iterator_messages = [],
        bool $forwards_send = false,
        int $depth = 0,
        ?TTemplateParam $bounded_template = null,
    ): void {
        foreach (self::getIntersectedObjects($iterator_atomic_type) as $iterator_atomic_type) {
            if ($iterator_atomic_type instanceof TIterable
                || self::classLikeIs($codebase, $context, $iterator_atomic_type->value, 'Traversable')
            ) {
                // what iterating this object alone gives: the iterator methods are called on it, not on the whole
                // iterated expression, whose type still says the rest about it (whether it is fresh, its taints)
                $iterated_key_type = null;
                $iterated_value_type = null;
                $receiver = $bounded_template?->replaceAs(new Union([$iterator_atomic_type])) ?? $iterator_atomic_type;
                $receiver_type = $statements_analyzer->node_data->getType($foreach_expr)?->setTypes([$receiver])
                    ?? new Union([$receiver]);

                if ($iterator_atomic_type instanceof TNamedObject
                    && self::classLikeIs($codebase, $context, $iterator_atomic_type->value, 'IteratorAggregate')
                ) {
                    $has_valid_iterator = true;

                    self::handleIteratorAggregate(
                        $statements_analyzer,
                        $iterator_atomic_type,
                        $foreach_expr,
                        $receiver_type,
                        $codebase,
                        $context,
                        $iterated_key_type,
                        $iterated_value_type,
                        $has_valid_iterator,
                        $invalid_iterator_messages,
                        $forwards_send,
                        $depth,
                    );
                } elseif ($iterator_atomic_type instanceof TGenericObject
                    && strtolower($iterator_atomic_type->value) === 'generator'
                ) {
                    $type_params = $iterator_atomic_type->type_params;
                    if (!$forwards_send
                        && isset($type_params[2])
                        && !$type_params[2]->isNullable()
                        && !$type_params[2]->isVoid()
                        && !$type_params[2]->isMixed()
                    ) {
                        $invalid_iterator_messages[] = 'Cannot iterate over generator with non-null send() type '
                            . $iterator_atomic_type->getId();
                    } else {
                        $has_valid_iterator = true;
                    }

                    $iterator_value_type = self::getFakeMethodCallType(
                        $statements_analyzer,
                        $foreach_expr,
                        $receiver_type,
                        $context,
                        'current',
                    );

                    $iterator_key_type = self::getFakeMethodCallType(
                        $statements_analyzer,
                        $foreach_expr,
                        $receiver_type,
                        $context,
                        'key',
                    );

                    if ($iterator_value_type && !$iterator_value_type->isMixed()) {
                        $iterated_value_type = self::removeNullOfTheEnd(
                            $iterator_value_type,
                            $type_params[1] ?? null,
                            $codebase,
                        );
                    }

                    if ($iterator_key_type && !$iterator_key_type->isMixed()) {
                        $iterated_key_type = self::removeNullOfTheEnd(
                            $iterator_key_type,
                            $type_params[0] ?? null,
                            $codebase,
                        );
                    }
                } elseif (self::classLikeIs($codebase, $context, $iterator_atomic_type->value, 'Iterator')) {
                    $has_valid_iterator = true;
                    $iterator_value_type = self::getFakeMethodCallType(
                        $statements_analyzer,
                        $foreach_expr,
                        $receiver_type,
                        $context,
                        'current',
                    );

                    $iterator_key_type = self::getFakeMethodCallType(
                        $statements_analyzer,
                        $foreach_expr,
                        $receiver_type,
                        $context,
                        'key',
                    );

                    [$template_key_type, $template_value_type] = self::getKeyValueParamsForTraversableObject(
                        $iterator_atomic_type,
                        $codebase,
                    );

                    if ($iterator_value_type && !$iterator_value_type->isMixed()) {
                        $iterated_value_type = self::removeNullOfTheEnd(
                            $iterator_value_type,
                            $template_value_type,
                            $codebase,
                        );
                    }

                    if ($iterator_key_type && !$iterator_key_type->isMixed()) {
                        $iterated_key_type = self::removeNullOfTheEnd(
                            $iterator_key_type,
                            $template_key_type,
                            $codebase,
                        );
                    }
                } else {
                    $has_valid_iterator = true;
                }

                if (!$iterated_key_type && !$iterated_value_type) {
                    [$iterated_key_type, $iterated_value_type] = self::getKeyValueParamsForTraversableObject(
                        $iterator_atomic_type,
                        $codebase,
                    );
                }

                if ($iterated_key_type) {
                    $key_type = Type::combineUnionTypes($key_type, $iterated_key_type);
                }

                if ($iterated_value_type) {
                    $value_type = Type::combineUnionTypes($value_type, $iterated_value_type);
                }

                return;
            }

            if (!$codebase->classlikes->classOrInterfaceExists($iterator_atomic_type->value, null, $context)) {
                return;
            }
        }
    }

    /**
     * current() and key() return null past the end of the iterator, which a foreach never reaches
     *
     * @param ?Union $template_type the type the iterator is declared with, null if there is none
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function removeNullOfTheEnd(Union $type, ?Union $template_type, Codebase $codebase): Union
    {
        if ($template_type !== null) {
            // the type variables of an object built in this function stand for what was put into it
            $template_type = TypeVariableResolver::resolveTopLevel($template_type, $codebase);
        }

        if ($template_type === null
            || $template_type->isMixed()
            || $template_type->isNullable()
            || $template_type->isVoid()
        ) {
            return $type;
        }

        if ($type->isNull()) {
            return Type::getNever();
        }

        $builder = $type->getBuilder();
        $builder->removeType('null');

        return $builder->freeze();
    }

    /**
     * The types of the iterator or the array getIterator() returns
     *
     * @param list<string> $invalid_iterator_messages
     */
    private static function handleIteratorAggregate(
        StatementsAnalyzer $statements_analyzer,
        TNamedObject $aggregate,
        PhpParser\Node\Expr $foreach_expr,
        Union $receiver_type,
        Codebase $codebase,
        Context $context,
        ?Union &$key_type,
        ?Union &$value_type,
        bool &$has_valid_iterator,
        array &$invalid_iterator_messages,
        bool $forwards_send,
        int $depth,
    ): void {
        $iterator_class_type = self::getFakeMethodCallType(
            $statements_analyzer,
            $foreach_expr,
            $receiver_type,
            $context,
            'getIterator',
        );

        if (!$iterator_class_type) {
            return;
        }

        $star_iterable = self::getStarIterable($codebase, $aggregate);

        foreach ($iterator_class_type->getAtomicTypes() as $array_atomic_type) {
            if ($array_atomic_type instanceof TArray
                || $array_atomic_type instanceof TKeyedArray
            ) {
                if ($array_atomic_type instanceof TKeyedArray) {
                    $array_atomic_type = $array_atomic_type->getGenericArrayType();
                }

                [$key_type_part, $value_type_part] = $array_atomic_type->type_params;
            } else {
                // a getIterator() may return its own class
                if ($depth < 3
                    && $array_atomic_type instanceof TNamedObject
                    && strtolower($array_atomic_type->value) !== 'traversable'
                    && self::classLikeIs(
                        $codebase,
                        $context,
                        $array_atomic_type->value,
                        'Traversable',
                    )
                ) {
                    $generic_storage = $codebase->classlike_storage_provider->get(
                        $array_atomic_type->value,
                    );

                    // The collection might be an iterator, in which case
                    // we want to call the iterator function
                    /** @psalm-suppress PossiblyUndefinedStringArrayOffset */
                    if (!isset($generic_storage->template_extended_params['Traversable'])
                        || ($generic_storage
                                ->template_extended_params['Traversable']['TKey']->isMixed()
                            && $generic_storage
                                ->template_extended_params['Traversable']['TValue']->isMixed())
                    ) {
                        $get_iterator_call = new VirtualMethodCall(
                            $foreach_expr,
                            new VirtualIdentifier('getIterator', $foreach_expr->getAttributes()),
                        );

                        $statements_analyzer->node_data->setType(
                            $get_iterator_call,
                            new Union([$array_atomic_type]),
                        );

                        $key_type_part = null;
                        $value_type_part = null;

                        self::handleIterable(
                            $statements_analyzer,
                            $array_atomic_type,
                            $get_iterator_call,
                            $codebase,
                            $context,
                            $key_type_part,
                            $value_type_part,
                            $has_valid_iterator,
                            $invalid_iterator_messages,
                            $forwards_send,
                            $depth + 1,
                        );

                        if ($key_type_part || $value_type_part) {
                            $key_type = Type::combineUnionTypes($key_type, $key_type_part ?? Type::getMixed());
                            $value_type = Type::combineUnionTypes($value_type, $value_type_part ?? Type::getMixed());
                        }

                        continue;
                    }
                }

                [$key_type_part, $value_type_part] = self::getKeyValueParamsForTraversableObject(
                    $array_atomic_type,
                    $codebase,
                );
            }

            if (!$key_type_part || !$value_type_part) {
                continue;
            }

            self::readStarIterable($codebase, $star_iterable, $key_type_part, $value_type_part);

            $key_type = Type::combineUnionTypes($key_type, $key_type_part);
            $value_type = Type::combineUnionTypes($value_type, $value_type_part);
        }
    }

    /**
     * What an object intersected with templates may be: it is one of the types of the bound of each of them
     *
     * @return non-empty-list<TNamedObject>
     * @psalm-pure
     */
    private static function expandIntersectedTemplates(TNamedObject $type): array
    {
        foreach ($type->extra_types as $key => $template) {
            if (!$template instanceof TTemplateParam) {
                continue;
            }

            $other_types = $type->extra_types;
            unset($other_types[$key]);
            $type_without_template = $type->setIntersectionTypes($other_types);
            $objects = [];

            foreach (CastAnalyzer::getTemplateBoundAtomics($template) as $bound_atomic) {
                if ($bound_atomic instanceof TNamedObject
                    || $bound_atomic instanceof TTemplateParam
                    || $bound_atomic instanceof TIterable
                ) {
                    $object = $type_without_template->addIntersectionType($bound_atomic->setIntersectionTypes([]));

                    foreach ($bound_atomic->extra_types as $bound_extra_type) {
                        $object = $object->addIntersectionType($bound_extra_type);
                    }
                } elseif ($bound_atomic instanceof TObject || $bound_atomic instanceof TMixed) {
                    $object = $type_without_template;
                } else {
                    // no object is one
                    continue;
                }

                $objects = [...$objects, ...self::expandIntersectedTemplates($object)];
            }

            return $objects ?: self::expandIntersectedTemplates($type_without_template);
        }

        return [$type];
    }

    /**
     * The types an object is each of, as it is of a type that intersects them: those of the bound of a template, and
     * not the shapes, which say nothing of what iterating over it gives
     *
     * @return list<TNamedObject|TIterable>
     * @psalm-pure
     */
    private static function getIntersectedObjects(TNamedObject $type): array
    {
        $objects = [];
        $remaining_types = [$type];

        while ($remaining_types) {
            $remaining_type = array_shift($remaining_types);

            if ($remaining_type instanceof TTemplateParam) {
                array_unshift($remaining_types, ...CastAnalyzer::getTemplateBoundAtomics($remaining_type));
            } elseif ($remaining_type instanceof TNamedObject || $remaining_type instanceof TIterable) {
                $objects[] = $remaining_type->setIntersectionTypes([]);
                array_unshift($remaining_types, ...array_values($remaining_type->extra_types));
            }
        }

        return $objects;
    }

    /**
     * A key read from an array is an array key, also where the array is keyed by a template that may be anything
     *
     * @psalm-mutation-free
     */
    private static function getKeyTypeOfAnArray(Union $key_type): Union
    {
        $atomic_types = [];
        $changed = false;

        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam && $atomic_type->as->hasMixed()) {
                $atomic_type = $atomic_type->replaceAs(Type::getArrayKey());
                $changed = true;
            }

            $atomic_types[] = $atomic_type;
        }

        return ArrayAnalyzer::getReadKeyType($changed ? $key_type->setTypes($atomic_types) : $key_type);
    }

    /**
     * The Traversable params of a `*` receiver, or null for any other receiver. They hold the bound of its `*`, which
     * is lost when getIterator() returns the `*` in an invariant argument (`ArrayIterator<int, *>` holds `mixed`).
     */
    private static function getStarIterable(Codebase $codebase, Atomic $receiver): ?TIterable
    {
        if (!$receiver instanceof TGenericObject
            || !$receiver->hasStarProjection()
            || !isset($codebase->classlike_storage_provider->get($receiver->value)
                ->template_extended_params['Traversable'])
        ) {
            return null;
        }

        return $receiver->getIterable($codebase);
    }

    private static function readStarIterable(
        Codebase $codebase,
        ?TIterable $star_iterable,
        Union &$key_type_part,
        Union &$value_type_part,
    ): void {
        if ($star_iterable === null) {
            return;
        }

        $key_type_part = self::readStarIterablePart($codebase, $key_type_part, $star_iterable->type_params[0]);
        $value_type_part = self::readStarIterablePart($codebase, $value_type_part, $star_iterable->type_params[1]);
    }

    /**
     * The declared type replaces the iterated part only when it narrows it. A declared type that the part accepts
     * only through a cast leaves the part as it is. A `*` is written only in docblocks, so the bound it reads is
     * docblock-defined.
     */
    private static function readStarIterablePart(Codebase $codebase, Union $part, Union $declared): Union
    {
        if ($declared->isMixed()) {
            return $part;
        }

        $comparison_result = new TypeComparisonResult();

        if (!UnionTypeComparator::isContainedBy(
            $codebase,
            $declared,
            $part,
            false,
            false,
            $comparison_result,
            false,
            false,
        )
            || $comparison_result->to_string_cast
            || $comparison_result->callable_by_reference_mismatch
        ) {
            return $part;
        }

        return $part->setTypes($declared->getAtomicTypes())->setFromDocblock();
    }

    /**
     * The keys and values an iterable or a Traversable gives by its type parameters, null for what they don't tell
     *
     * @return array{?Union, ?Union}
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getKeyValueParamsForTraversableObject(
        Atomic $iterator_atomic_type,
        Codebase $codebase,
    ): array {
        if ($iterator_atomic_type instanceof TIterable
            || ($iterator_atomic_type instanceof TGenericObject
                && strtolower($iterator_atomic_type->value) === 'traversable')
        ) {
            assert(isset($iterator_atomic_type->type_params[1]));

            return [$iterator_atomic_type->type_params[0], $iterator_atomic_type->type_params[1]];
        }

        if ($iterator_atomic_type instanceof TNamedObject && $iterator_atomic_type->extra_types) {
            return self::getKeyValueParamsForIntersection($iterator_atomic_type, $codebase);
        }

        if ($iterator_atomic_type instanceof TNamedObject
            && (
                $codebase->classImplements(
                    $iterator_atomic_type->value,
                    'Traversable',
                )
                || ($codebase->classlike_storage_provider->has($iterator_atomic_type->value)
                    && $codebase->interfaceExtends(
                        $iterator_atomic_type->value,
                        'Traversable',
                    ))
            )
        ) {
            $generic_storage = $codebase->classlike_storage_provider->get(
                $iterator_atomic_type->value,
            );

            if (!isset($generic_storage->template_extended_params['Traversable'])) {
                return [null, null];
            }

            if ($generic_storage->template_types !== null
                && $generic_storage->template_types !== []
                || $iterator_atomic_type instanceof TGenericObject
            ) {
                // if we're just being passed the non-generic class itself, assume
                // that it's inside the calling class
                $passed_type_params = $iterator_atomic_type instanceof TGenericObject
                    ? $iterator_atomic_type->type_params
                    : array_values(
                        array_map(
                            /** @param array<string, Union> $arr */
                            static fn(array $arr): Union => $arr[$iterator_atomic_type->value] ?? Type::getMixed(),
                            $generic_storage->template_types,
                        ),
                    );
            } else {
                $passed_type_params = null;
            }

            $key_type = self::getExtendedType(
                'TKey',
                'Traversable',
                $generic_storage->name,
                $generic_storage->template_extended_params,
                $generic_storage->template_types,
                $passed_type_params,
            );

            $value_type = self::getExtendedType(
                'TValue',
                'Traversable',
                $generic_storage->name,
                $generic_storage->template_extended_params,
                $generic_storage->template_types,
                $passed_type_params,
            );

            return [
                $key_type?->replaceClassLike('static', $iterator_atomic_type->value),
                $value_type?->replaceClassLike('static', $iterator_atomic_type->value),
            ];
        }

        return [null, null];
    }

    /**
     * What one of the intersected types doesn't tell, another may. An object that is a template bound to a union is
     * one of the types of the union.
     *
     * @return array{?Union, ?Union}
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getKeyValueParamsForIntersection(TNamedObject $type, Codebase $codebase): array
    {
        $key_types = [];
        $value_types = [];

        foreach (self::expandIntersectedTemplates($type) as $alternative) {
            $key_type = null;
            $value_type = null;

            foreach (self::getIntersectedObjects($alternative) as $object) {
                [$object_key_type, $object_value_type]
                    = self::getKeyValueParamsForTraversableObject($object, $codebase);

                if ($key_type === null || $key_type->isMixed()) {
                    $key_type = $object_key_type ?? $key_type;
                }

                if ($value_type === null || $value_type->isMixed()) {
                    $value_type = $object_value_type ?? $value_type;
                }
            }

            $key_types[] = $key_type;
            $value_types[] = $value_type;
        }

        return [self::combineKnownTypes($key_types), self::combineKnownTypes($value_types)];
    }

    /**
     * @param list<?Union> $types
     * @return ?Union null if one of them is not known
     * @psalm-external-mutation-free
     */
    private static function combineKnownTypes(array $types): ?Union
    {
        $combined_type = null;

        foreach ($types as $type) {
            if ($type === null) {
                return null;
            }

            $combined_type = Type::combineUnionTypes($combined_type, $type);
        }

        return $combined_type;
    }

    /**
     * What iterating over an object may do: each type it is bounds it (see getIterationCapabilities())
     *
     * @return CapabilitySet
     */
    private static function getObjectIterationCapabilities(
        StatementsAnalyzer $statements_analyzer,
        TNamedObject $iterator_atomic_type,
        PhpParser\Node\Expr $expr,
        Context $context,
        bool $without_purity_wildcards,
    ): int {
        $codebase = $statements_analyzer->codebase;
        $capabilities = Capabilities::ALL;

        foreach (self::getIntersectedObjects($iterator_atomic_type) as $object) {
            if ($object instanceof TIterable) {
                $capabilities &= CallPurityResolver::resolvePurity($object->purity, $statements_analyzer);
            } elseif (self::classLikeIs($codebase, $context, $object->value, 'Traversable')) {
                $capabilities &= self::getIterationCapabilities(
                    $statements_analyzer,
                    $codebase,
                    $object,
                    $expr,
                    $context,
                    // freshly created iterators are recognised by their type; `$this` is not
                    // fresh, moving it along needs write-this-props
                    false,
                    without_purity_wildcards: $without_purity_wildcards,
                );
            }
        }

        return $capabilities;
    }

    /**
     * The capabilities iterating over an object needs: those of the `Iterator` methods foreach
     * calls implicitly (rewind, valid, current, key, next), or of `getIterator()` and then of the
     * iterator it returns, which is taken to be freshly created. Reading and mutating the
     * iterator's own state is fine when it is `$this` or was just created (a generator function
     * always returns a new generator). Iterating an object whose methods are not known may do
     * anything.
     *
     * @return CapabilitySet
     */
    private static function getIterationCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Atomic $iterator_atomic_type,
        PhpParser\Node\Expr $expr,
        Context $context,
        bool $receiver_is_fresh,
        int $depth = 0,
        bool $without_purity_wildcards = false,
    ): int {
        if (!$iterator_atomic_type instanceof TNamedObject
            || $depth > 3
            || !$codebase->classlikes->classOrInterfaceExists($iterator_atomic_type->value)
        ) {
            return Capabilities::ALL;
        }

        $fq_class_name = $iterator_atomic_type->value;

        if (self::classLikeIs($codebase, $context, $fq_class_name, 'IteratorAggregate')) {
            $declaring_method_id = $codebase->methods->getDeclaringMethodId(
                new MethodIdentifier($fq_class_name, 'getiterator'),
            );

            if ($declaring_method_id === null) {
                return Capabilities::ALL;
            }

            $method_storage = $codebase->methods->getStorage($declaring_method_id);

            $class_template_params = self::collectClassTemplateParams(
                $statements_analyzer,
                $codebase,
                $iterator_atomic_type,
                $expr,
                $declaring_method_id,
                $without_purity_wildcards,
            );

            $capabilities = self::getImplicitMethodCapabilities(
                $statements_analyzer,
                $codebase,
                $expr,
                $method_storage,
                $receiver_is_fresh,
                $class_template_params,
            );

            $iterator_type = $method_storage->return_type ?? $method_storage->signature_return_type;

            if ($iterator_type === null) {
                return Capabilities::ALL;
            }

            // `Traversable[TPurity]<TKey, TValue>` as bound by the aggregate (with the aggregate's
            // `_` marked, when inferring without it)
            $iterator_type = TemplateInferredTypeReplacer::replace(
                $iterator_type,
                new TemplateResult([], $class_template_params),
                $codebase,
            );

            foreach ($iterator_type->getAtomicTypes() as $returned_iterator_type) {
                $capabilities |= self::getIterationCapabilities(
                    $statements_analyzer,
                    $codebase,
                    $returned_iterator_type,
                    $expr,
                    $context,
                    true,
                    $depth + 1,
                );
            }

            return $capabilities;
        }

        // Generator has the Iterator methods without declaring the interface
        if (strtolower($fq_class_name) === 'generator'
            || self::classLikeIs($codebase, $context, $fq_class_name, 'Iterator')
        ) {
            $capabilities = Capabilities::NONE;

            foreach (['rewind', 'valid', 'current', 'key', 'next'] as $method_name) {
                $declaring_method_id = $codebase->methods->getDeclaringMethodId(
                    new MethodIdentifier($fq_class_name, $method_name),
                );

                if ($declaring_method_id === null) {
                    return Capabilities::ALL;
                }

                $capabilities |= self::getImplicitMethodCapabilities(
                    $statements_analyzer,
                    $codebase,
                    $expr,
                    $codebase->methods->getStorage($declaring_method_id),
                    $receiver_is_fresh,
                    self::collectClassTemplateParams(
                        $statements_analyzer,
                        $codebase,
                        $iterator_atomic_type,
                        $expr,
                        $declaring_method_id,
                        $without_purity_wildcards,
                    ),
                );
            }

            return $capabilities;
        }

        if (strtolower($fq_class_name) === 'traversable') {
            // an iterator of unknown kind, whose purity template says all that iterating it may do
            $traversable_storage = $codebase->classlike_storage_provider->get($fq_class_name);
            $purity_index = array_search('TPurity', array_keys($traversable_storage->template_types ?? []), true);

            if ($purity_index === false) {
                return Capabilities::ALL;
            }

            // without a purity argument, the default one
            $purity = $iterator_atomic_type instanceof TGenericObject
                && isset($iterator_atomic_type->type_params[$purity_index])
                ? $iterator_atomic_type->type_params[$purity_index]
                : new Union([new TCapabilities(Capabilities::ALL)]);

            if ($without_purity_wildcards) {
                $purity = PurityWildcardInference::markReceiverTemplates(
                    $statements_analyzer,
                    $codebase,
                    $expr,
                    $traversable_storage->name,
                    ['TPurity' => [$traversable_storage->name => $purity]],
                )['TPurity'][$traversable_storage->name] ?? $purity;
            }

            if (!Capabilities::isPurityType($purity)) {
                return Capabilities::ALL;
            }

            return CallPurityResolver::resolvePurity($purity, $statements_analyzer);
        }

        // a Traversable implemented by the engine
        return Capabilities::ALL;
    }

    /**
     * What one of the methods foreach calls implicitly costs, given the iterator: its own
     * capabilities, less mutating the iterator itself when that is fresh, plus the iterator's
     * purity template (`Iterator[pure]<int, int>`, `Generator[io]<int, int, mixed, void>`) when
     * the method depends on it.
     *
     * @param array<string, array<string, Union>> $class_template_params
     * @return CapabilitySet
     */
    private static function getImplicitMethodCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr $expr,
        MethodStorage $method_storage,
        bool $receiver_is_fresh,
        array $class_template_params,
    ): int {
        // foreach passes no arguments, so writing by-reference parameters costs nothing
        $capabilities = MethodCallPurityAnalyzer::getMethodCapabilities(
            $statements_analyzer,
            $expr,
            $method_storage,
            $receiver_is_fresh,
        ) & ~Capabilities::WRITE_REFS;

        return CallPurityResolver::getCallCapabilities(
            $statements_analyzer,
            $codebase,
            $method_storage,
            $capabilities,
            null,
            $class_template_params,
            ReturnsThisAnalyzer::isReceiverThis($expr),
            MethodCallPurityAnalyzer::isFromGlobalState($statements_analyzer, $expr),
        );
    }

    /**
     * The templates of the iterated class as bound by its type (`Iterator[pure]<int, int>`).
     *
     * @return array<string, array<string, Union>>
     */
    private static function collectClassTemplateParams(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        TNamedObject $iterator_atomic_type,
        PhpParser\Node\Expr $expr,
        MethodIdentifier $declaring_method_id,
        bool $without_purity_wildcards,
    ): array {
        $class_template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $codebase->methods->getClassLikeStorageForMethod($declaring_method_id),
            $codebase->classlike_storage_provider->get($iterator_atomic_type->value),
            $declaring_method_id->method_name,
            $iterator_atomic_type,
            $expr instanceof PhpParser\Node\Expr\Variable && $expr->name === 'this',
        ) ?? [];

        // the iterator's purity arguments a parameter's `_` would take, when inferring without it
        if ($without_purity_wildcards) {
            return PurityWildcardInference::markReceiverTemplates(
                $statements_analyzer,
                $codebase,
                $expr,
                $iterator_atomic_type->value,
                $class_template_params,
            ) ?? $class_template_params;
        }

        return $class_template_params;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function classLikeIs(
        Codebase $codebase,
        Context $context,
        string $fq_class_name,
        string $parent,
    ): bool {
        return strtolower($fq_class_name) === strtolower($parent)
            || $codebase->classImplements($fq_class_name, $parent)
            || ($codebase->interfaceExists($fq_class_name, null, $context)
                && $codebase->interfaceExtends($fq_class_name, $parent));
    }

    /**
     * The type a call of $method_name on $receiver_expr returns when it is of $receiver_type, which may be a single
     * type of the expression
     */
    private static function getFakeMethodCallType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $receiver_expr,
        Union $receiver_type,
        Context $context,
        string $method_name,
    ): ?Union {
        // the call is made on $receiver_type, one type of the receiver's: its own type is restored after
        $receiver_expr_type = $statements_analyzer->node_data->getType($receiver_expr);
        $statements_analyzer->node_data->setType($receiver_expr, $receiver_type);

        $fake_method_call = new VirtualMethodCall(
            $receiver_expr,
            new VirtualIdentifier($method_name, $receiver_expr->getAttributes()),
        );

        // only the type is wanted here: the loop is charged for the call, and what the call would narrow or
        // memoize for the receiver holds only for $receiver_type
        $call_context = clone $context;
        $call_context->inside_call = true;
        $call_context->inside_type_only_call = true;

        // the iterated expression was analysed and counted by the loop, which also may have side effects
        // (`$a ??= new B()`)
        $analyzer = $statements_analyzer->codebase->analyzer;
        $file_path = $statements_analyzer->getFilePath();
        $original_mixed_counts = $analyzer->getMixedCountsForFile($file_path);

        MethodCallAnalyzer::analyze(
            $statements_analyzer,
            $fake_method_call,
            $call_context,
            real_method_call: false,
            receiver_analyzed: true,
        );

        $analyzer->setMixedCountsForFile($file_path, $original_mixed_counts);

        $iterator_class_type = $statements_analyzer->node_data->getType($fake_method_call);

        if ($receiver_expr_type !== null) {
            $statements_analyzer->node_data->setType($receiver_expr, $receiver_expr_type);
        }

        return $iterator_class_type;
    }

    /**
     * The type of the values an ArrayAccess object gives, from its ArrayAccess<TKey, TValue> parameters, or null if it
     * doesn't give them.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getArrayAccessValueType(Atomic $atomic_type, Codebase $codebase): ?Union
    {
        if (!$atomic_type instanceof TNamedObject
            || !$codebase->classlike_storage_provider->has($atomic_type->value)
        ) {
            return null;
        }

        $storage = $codebase->classlike_storage_provider->get($atomic_type->value);

        if ($storage->name !== 'ArrayAccess' && !isset($storage->template_extended_params['ArrayAccess'])) {
            return null;
        }

        $value_type = self::getExtendedType(
            'TValue',
            'ArrayAccess',
            $storage->name,
            $storage->template_extended_params ?? [],
            $storage->template_types,
            $atomic_type instanceof TGenericObject ? $atomic_type->type_params : null,
        );

        return $value_type?->replaceClassLike('static', $atomic_type->value);
    }

    /**
     * @param array<string, array<string, Union>>  $template_extended_params
     * @param array<string, array<string, Union>>  $class_template_types
     * @param array<int, Union> $calling_type_params
     * @psalm-external-mutation-free
     */
    private static function getExtendedType(
        string $template_name,
        string $template_class,
        string $calling_class,
        array $template_extended_params,
        ?array $class_template_types = null,
        ?array $calling_type_params = null,
    ): ?Union {
        if ($calling_class === $template_class) {
            if (isset($class_template_types[$template_name])
                && $calling_type_params !== null
                && $calling_type_params !== []
            ) {
                $offset = array_search($template_name, array_keys($class_template_types), true);

                if ($offset !== false && isset($calling_type_params[$offset])) {
                    return $calling_type_params[$offset];
                }
            }

            return null;
        }

        if (isset($template_extended_params[$template_class][$template_name])) {
            $extended_type = $template_extended_params[$template_class][$template_name];

            // the templates in it at any depth (`T|null`, `list<T>`) are those of the classes on the way to the
            // calling class
            $collector = new TemplateTypeCollector(with_bounds: false);
            $collector->traverseArray($extended_type->getAtomicTypes());
            $lower_bounds = [];

            foreach ($collector->getTemplateTypes() as $template) {
                $candidate_type = self::getExtendedType(
                    $template->param_name,
                    $template->defining_class,
                    $calling_class,
                    $template_extended_params,
                    $class_template_types,
                    $calling_type_params,
                );

                if ($candidate_type) {
                    $lower_bounds[$template->param_name][$template->defining_class] = $candidate_type;
                }
            }

            $template_result = new TemplateResult([], $lower_bounds);
            $return_type = null;

            foreach ($extended_type->getAtomicTypes() as $extended_atomic_type) {
                if ($extended_atomic_type instanceof TTemplateParam) {
                    $candidate_type = $lower_bounds[$extended_atomic_type->param_name]
                        [$extended_atomic_type->defining_class] ?? null;

                    // a template alone that the calling class doesn't pass anything for says nothing
                    if ($candidate_type === null && $extended_type->isSingleAtomic()) {
                        return null;
                    }
                } else {
                    $candidate_type = new Union([
                        $extended_atomic_type->replaceTemplateTypesWithArgTypes($template_result, null),
                    ]);
                }

                $return_type = Type::combineUnionTypes(
                    $return_type,
                    $candidate_type ?? new Union([$extended_atomic_type]),
                );
            }

            return $return_type;
        }

        return null;
    }
}
