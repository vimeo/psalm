<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BitwiseNotAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BooleanNotAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallableStringResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\ReturnsThisAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\MethodCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NamedFunctionCallHandler;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NewAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\PartialApplicationAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\StaticCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ClassConstAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CloneAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\EmptyAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\EncapsulatedStringAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\EvalAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExitAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\StaticPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\GlobalStateAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\IncDecExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\IncludeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\InstanceofAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\IssetAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\MagicConstAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\MatchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\PrintAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SyntaxVersionAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\TernaryAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ThrowAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\UnaryPlusMinusAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\YieldAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\YieldFromAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\NoValue;
use Psalm\Issue\NoValueGivenDocblockType;
use Psalm\Issue\RiskyTruthyFalsyComparison;
use Psalm\Issue\UnrecognizedExpression;
use Psalm\Issue\UnsupportedReferenceUsage;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\PartialApplication;
use Psalm\Node\Expr\VirtualFuncCall;
use Psalm\Node\Expr\VirtualPipeValue;
use Psalm\Node\Name\VirtualFullyQualified;
use Psalm\Node\Scalar\VirtualInterpolatedString;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualNode;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeExpressionAnalysisEvent;
use Psalm\Storage\Assertion;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_all;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function is_string;
use function preg_match;
use function spl_object_id;
use function str_contains;
use function strpos;
use function strtolower;

use const ARRAY_FILTER_USE_KEY;

/**
 * @internal
 */
final class ExpressionAnalyzer
{
    /**
     * The attribute that carries a docblock suppressing issues in front of an argument to the argument's expression
     */
    public const ARGUMENT_DOCBLOCK_ATTRIBUTE = 'psalm-argument-docblock';

    /**
     * The attribute of the condition of `$condition ?: []`
     */
    public const REPLACED_BY_EMPTY_ARRAY_ATTRIBUTE = 'psalm-replaced-by-empty-array';

    /**
     * Whether an expression was given the attribute in this process. It is never reset, as the attribute stays on the
     * expression, which may be analysed again.
     */
    public static bool $has_argument_docblocks = false;

    /**
     * @param bool $assigned_to_reference This is set to true when the expression being analyzed
     *                                    here is being assigned to another variable by reference.
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
        bool $array_assignment = false,
        ?PhpParser\Node\Stmt $from_stmt = null,
        ?TemplateResult $template_result = null,
        bool $assigned_to_reference = false,
    ): bool {
        if ($statements_analyzer->node_data->isEvaluated($stmt)) {
            return true;
        }

        if ($context->isUnreachableForThis()) {
            $statements_analyzer->node_data->setType($stmt, Type::getNever());

            return true;
        }

        if (Perf\Collector::$enabled) {
            Perf\Collector::work('expressions');
        }

        $codebase = $statements_analyzer->codebase;
        $event_dispatcher = $codebase->config->eventDispatcher;

        if ($event_dispatcher->before_expression_checks !== []
            && self::dispatchBeforeExpressionAnalysis($stmt, $context, $statements_analyzer, $codebase) === false
        ) {
            $statements_analyzer->exprs_stopped_by_plugin[] = $stmt;

            return false;
        }

        $suppressed_issues = self::$has_argument_docblocks && $from_stmt === null
            ? self::addDocblockSuppressions($statements_analyzer, $stmt)
            : [];

        $if_body_context = $context->if_body_context;

        if ($if_body_context && !self::passesIfBodyContext($stmt, $context->inside_negation)) {
            $context->if_body_context = null;
        }

        // isset(), empty() and `??` only tolerate what is missing in the fetches above a call: the call itself, its
        // receiver included, is evaluated as anywhere else
        $leaves_isset_mode = $context->inside_isset && self::isEvaluatedOutsideOfIssetMode($stmt);

        if ($leaves_isset_mode) {
            $context->inside_isset = false;
        }

        // whether this expression stops the analysis, even if another part of the statement did before
        $analysis_was_stopped = $statements_analyzer->analysis_stopped;
        $statements_analyzer->analysis_stopped = false;

        if ($stmt instanceof PhpParser\Node\Expr\CallLike) {
            GlobalStateAnalyzer::resetCall($stmt);
        }

        $handled = self::handleExpression(
            $statements_analyzer,
            $stmt,
            $context,
            $array_assignment,
            $from_stmt,
            $template_result,
            $assigned_to_reference,
        );

        if ($leaves_isset_mode) {
            $context->inside_isset = true;
        }

        if ($suppressed_issues !== []) {
            $statements_analyzer->removeSuppressedIssues($suppressed_issues);
        }

        $context->if_body_context = $if_body_context;

        if ($statements_analyzer->node_data->getType($stmt) === null) {
            $statements_analyzer->analyzed_exprs_without_type[spl_object_id($stmt)] = $stmt;
        }

        // a part of the expression may have stopped it, whether or not what analyses the expression looks at that
        if ($handled === false || $statements_analyzer->analysis_stopped) {
            $statements_analyzer->analysis_stopped = true;
            $statements_analyzer->addStoppingExpr($stmt);

            return false;
        }

        $statements_analyzer->analysis_stopped = $analysis_was_stopped;

        GlobalStateAnalyzer::propagate($statements_analyzer, $stmt, $context);

        if (($stmt instanceof PhpParser\Node\Expr\Array_
                || $stmt instanceof PhpParser\Node\Scalar\String_
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Concat)
            && ($codebase->code_use_graph->recordsEdges() || $codebase->infer_types_from_usage)
        ) {
            self::addCallableLiteralUse($statements_analyzer, $stmt, $context);
        }

        // the checks that are reported when they always or never hold
        if (!$context->inside_conditional
            && (AssertionFinder::isComparison($stmt)
                || $stmt instanceof PhpParser\Node\Expr\Instanceof_
                || $stmt instanceof PhpParser\Node\Expr\FuncCall
                || (($stmt instanceof PhpParser\Node\Expr\MethodCall
                        || $stmt instanceof PhpParser\Node\Expr\StaticCall)
                    && ($statements_analyzer->node_data->getIfTrueAssertions($stmt) !== null
                        || $statements_analyzer->node_data->getIfFalseAssertions($stmt) !== null)))
            && $statements_analyzer->node_data->getAssertions($stmt) === null
        ) {
            $anded_assertions = AssertionFinder::scrapeAssertions(
                $stmt,
                $context->self,
                $statements_analyzer,
                $codebase,
                $context->inside_negation,
                true,
                false,
            );

            self::reconcileCheckOutsideConditional($statements_analyzer, $stmt, $context, $anded_assertions);
        }

        if ($event_dispatcher->after_expression_checks !== []
            && self::dispatchAfterExpressionAnalysis($stmt, $context, $statements_analyzer, $codebase) === false
        ) {
            $statements_analyzer->exprs_stopped_by_plugin[] = $stmt;

            return false;
        }

        return true;
    }

    /**
     * Reports an `instanceof` or a call with assertions (`in_array()`, `$o->isFoo()`) that always or never holds where
     * it is not a condition (`return $a instanceof A;`), as in an `if`. A comparison is reported where its assertions
     * are found, and the `is_*()` calls NamedFunctionCallHandler reconciles where they are analysed.
     *
     * @param list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>> $anded_assertions
     */
    private static function reconcileCheckOutsideConditional(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
        array $anded_assertions,
    ): void {
        if ($anded_assertions === []
            || $context->inside_negation
            || $context->inside_assert
            || !($stmt instanceof PhpParser\Node\Expr\Instanceof_ || $stmt instanceof PhpParser\Node\Expr\CallLike)
            || $stmt->getAttribute(NamedFunctionCallHandler::RECONCILED_HERE) === true
            // what a call that gives a value, such as `strlen($s)`, asserts holds only when it is a condition
            || ($stmt instanceof PhpParser\Node\Expr\CallLike
                && !($statements_analyzer->node_data->getType($stmt)?->isBool() ?? false))
        ) {
            return;
        }

        // a call that asserts nothing about its arguments is asserted truthy itself, which is only a condition
        $call_id = $stmt instanceof PhpParser\Node\Expr\CallLike
            ? ExpressionIdentifier::getExtendedVarId($stmt, $context->self, $statements_analyzer)
            : null;

        if ($call_id !== null) {
            $anded_assertions = array_values(array_filter(array_map(
                static function (array $assertions) use ($call_id): array {
                    unset($assertions[$call_id]);

                    return $assertions;
                },
                $anded_assertions,
            )));
        }

        self::reportChecksThatAlwaysOrNeverHold($statements_analyzer, $stmt, $context, $anded_assertions);
    }

    /**
     * Reconciles the assertions of a check that is not a condition (`return $a instanceof A;`, `is_int($i);`) to report
     * those that always or never hold, as in an `if`. A variable of type never is where the code can't run, as under
     * an impossible condition, and is left out
     *
     * @param list<array<string, non-empty-list<non-empty-list<Assertion>>>> $anded_assertions
     */
    public static function reportChecksThatAlwaysOrNeverHold(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
        array $anded_assertions,
    ): void {
        foreach ($anded_assertions as $assertions) {
            $assertions = array_filter(
                $assertions,
                static fn(string $var_id): bool => !($context->vars_in_scope[$var_id] ?? null)?->isNever(),
                ARRAY_FILTER_USE_KEY,
            );

            if ($assertions === []) {
                continue;
            }

            $changed_var_ids = [];

            Reconciler::reconcileKeyedTypes(
                $assertions,
                $assertions,
                $context->vars_in_scope,
                $context->references_in_scope,
                $changed_var_ids,
                array_map(static fn(array $_): bool => true, $assertions),
                $statements_analyzer,
                [],
                $context->inside_loop,
                new CodeLocation($statements_analyzer, $stmt),
            );
        }
    }

    /**
     * Records that the code uses the method a callable array or string names: wherever the value ends up, it may be
     * called and its return value used (see CodeUseGraph::EDGE_ESCAPE)
     */
    private static function addCallableLiteralUse(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
    ): void {
        $type = $statements_analyzer->node_data->getType($stmt);
        $atomic = $type !== null && $type->isSingleAtomic() ? $type->getSingleAtomic() : null;
        $codebase = $statements_analyzer->codebase;

        $method_id = null;
        if ($atomic instanceof TKeyedArray) {
            $method_id = CallableTypeComparator::getCallableMethodIdFromTKeyedArray($atomic, $codebase);
        } elseif ($atomic instanceof TLiteralString && strpos($atomic->value, '::') > 0) {
            $method_id = CallableStringResolver::getId($codebase, $atomic->value);
        } elseif ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Concat && $context->self !== null) {
            // a class name only known at runtime, as in static::class . '::method', may name the class the code is in
            $suffix = '';
            for ($part = $stmt; $part instanceof PhpParser\Node\Expr\BinaryOp\Concat; $part = $part->left) {
                $right_type = $statements_analyzer->node_data->getType($part->right);
                if ($right_type === null || !$right_type->isSingleStringLiteral()) {
                    break;
                }

                $suffix = $right_type->getSingleStringLiteral()->value . $suffix;

                // what comes before can only complete the name of the method, or the `::`
                if (preg_match('/^:?[a-zA-Z0-9_\x80-\xff]*$/D', $suffix) !== 1) {
                    break;
                }
            }

            if (preg_match('/::([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)$/D', $suffix, $matches) === 1) {
                $method_id = new MethodIdentifier($context->self, strtolower($matches[1]));
            }
        }

        if (!$method_id instanceof MethodIdentifier
            || !$codebase->classlike_storage_provider->has($method_id->fq_class_name)
            || $codebase->methods->getDeclaringMethodId($method_id) === null
        ) {
            return;
        }

        $codebase->analyzer->addMethodCallable($codebase, $method_id);

        $codebase->code_use_graph->enterEscapingCode();
        try {
            $codebase->methodExists(
                $method_id,
                $context->calling_method_id,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer,
                $statements_analyzer->getFilePath(),
                true,
                true,
            );
        } finally {
            $codebase->code_use_graph->leaveEscapingCode();
        }
    }

    public static function checkRiskyTruthyFalsyComparison(
        Type\Union $type,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        ?Context $context,
    ): void {
        $operand = $stmt instanceof PhpParser\Node\Expr\BooleanNot || $stmt instanceof PhpParser\Node\Expr\Empty_
            ? $stmt->expr
            : $stmt;

        // the null of a reference bound to an offset of unknown key is there only for a check of whether the binding
        // created the item
        if ($type->ignore_nullable_issues
            && $type->isNullable()
            && !$type->isNull()
            && $operand instanceof PhpParser\Node\Expr\Variable
            && is_string($operand->name)
            && $context
            && str_contains($context->getReferencedVarId('$' . $operand->name), '[')
        ) {
            $type = $type->getBuilder();
            $type->removeType('null');
            $type = $type->freeze();
        }

        // mixed already contains the other types: like mixed alone, it says nothing of what is compared
        $atomic_types = $type->getAtomicTypes();

        // `$array_or_null ?: []` gives an empty array for each falsy value, the empty array included
        if ($stmt->hasAttribute(self::REPLACED_BY_EMPTY_ARRAY_ATTRIBUTE)
            && array_all(
                $atomic_types,
                static fn(Atomic $atomic): bool => $atomic instanceof TArray
                    || $atomic instanceof TKeyedArray
                    || $atomic instanceof TNull
                    || $atomic instanceof TBool
                    || $atomic->isTruthy(),
            )
        ) {
            return;
        }

        if (count($atomic_types) > 1
            && !(isset($atomic_types['mixed']) && $atomic_types['mixed']::class === TMixed::class)
        ) {
            // when one of the ints of a union may be 0 or not, all of them are: they are compared like one int type
            $ints = array_filter($atomic_types, static fn(Atomic $atomic): bool => $atomic instanceof TInt);
            $ints_are_exclusive = array_all(
                $ints,
                static fn(Atomic $int): bool => $int->isTruthy() || $int->isFalsy(),
            );

            $has_truthy_or_falsy_exclusive_type = false;
            $both_types = $type->getBuilder();
            foreach ($both_types->getAtomicTypes() as $key => $atomic_type) {
                if ($atomic_type instanceof TInt
                    ? $ints_are_exclusive
                    : $atomic_type->isTruthy() || $atomic_type->isFalsy() || $atomic_type instanceof TBool
                ) {
                    $both_types->removeType($key);
                    $has_truthy_or_falsy_exclusive_type = true;
                }
            }

            if (count($both_types->getAtomicTypes()) > 0 && $has_truthy_or_falsy_exclusive_type) {
                $both_types = $both_types->freeze();
                IssueBuffer::maybeAdd(
                    new RiskyTruthyFalsyComparison(
                        'Operand of type ' . $type->getId() . ' contains ' .
                        'type' . (count($both_types->getAtomicTypes()) > 1 ? 's' : '') . ' ' .
                        $both_types->getId() . ', which can be falsy and truthy. ' .
                        'This can cause possibly unexpected behavior. Use strict comparison instead.',
                        new CodeLocation($statements_analyzer, $stmt),
                        $type->getId(),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }
    }

    /**
     * Whether the operands of an expression of the condition all hold where it does, so that what they assign or
     * narrow reaches the if body: those of an `&&`, of an `||` under a `!`, of a comparison to `true`, not those of a
     * `xor`, of a negated `&&` or of a call argument
     *
     * @psalm-mutation-free
     */
    private static function passesIfBodyContext(PhpParser\Node\Expr $stmt, bool $inside_negation): bool
    {
        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
        ) {
            return !$inside_negation;
        }

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal
        ) {
            return AssertionFinder::isBoolLiteral($stmt->left, true)
                || AssertionFinder::isBoolLiteral($stmt->right, true);
        }

        return $stmt instanceof PhpParser\Node\Expr\BooleanNot
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr;
    }

    /**
     * Only the variable a nullsafe call is made on is still read in isset mode (`$a?->b()["k"] ?? 1` doesn't warn
     * when `$a` is undefined)
     *
     * @psalm-mutation-free
     */
    private static function isEvaluatedOutsideOfIssetMode(PhpParser\Node\Expr $stmt): bool
    {
        // a call the analysis made up (of a nullsafe call, of an offset read through offsetGet()) stands for code
        // whose mode was decided where it is written
        if ($stmt instanceof VirtualNode) {
            return false;
        }

        if ($stmt instanceof PhpParser\Node\Expr\NullsafeMethodCall) {
            return !$stmt->var instanceof PhpParser\Node\Expr\Variable;
        }

        return $stmt instanceof PhpParser\Node\Expr\MethodCall
            || $stmt instanceof PhpParser\Node\Expr\StaticCall
            || $stmt instanceof PhpParser\Node\Expr\FuncCall
            || $stmt instanceof PhpParser\Node\Expr\New_;
    }

    /**
     * @param bool $assigned_to_reference This is set to true when the expression being analyzed
     *                                    here is being assigned to another variable by reference.
     */
    private static function handleExpression(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
        bool $array_assignment,
        ?PhpParser\Node\Stmt $from_stmt,
        ?TemplateResult $template_result,
        bool $assigned_to_reference,
    ): bool {
        if ($stmt instanceof PhpParser\Node\Expr\Variable) {
            return VariableFetchAnalyzer::analyze(
                $statements_analyzer,
                $stmt,
                $context,
                $array_assignment,
                $assigned_to_reference,
            );
        }

        if ($stmt instanceof PhpParser\Node\Expr\Assign) {
            return self::analyzeAssignment($statements_analyzer, $stmt, $context, $from_stmt);
        }

        if ($stmt instanceof PhpParser\Node\Expr\AssignOp) {
            return AssignmentAnalyzer::analyzeAssignmentOperation($statements_analyzer, $stmt, $context);
        }

        SyntaxVersionAnalyzer::analyzeExpression($statements_analyzer, $stmt, $context);

        if (self::canUsePhp8Syntax($statements_analyzer)
            && ($short_circuited = NullsafeAnalyzer::analyzeShortCircuitedLink($statements_analyzer, $stmt, $context))
                !== null
        ) {
            return $short_circuited;
        }

        if ($stmt instanceof PhpParser\Node\Expr\MethodCall || $stmt instanceof PhpParser\Node\Expr\StaticCall) {
            ReturnsThisAnalyzer::resetReturnsThis($stmt);
        }

        if ((($stmt instanceof PhpParser\Node\Expr\MethodCall || $stmt instanceof PhpParser\Node\Expr\StaticCall)
                && $stmt->isFirstClassCallable())
            || $stmt instanceof PartialApplication
        ) {
            // the method runs when the closure made of it is called
            $code_use_graph = $statements_analyzer->codebase->code_use_graph;
            $code_use_graph->enterEscapingCode();
            try {
                return match (true) {
                    $stmt instanceof PhpParser\Node\Expr\MethodCall
                        => MethodCallAnalyzer::analyze($statements_analyzer, $stmt, $context, true, $template_result),
                    $stmt instanceof PhpParser\Node\Expr\StaticCall
                        => StaticCallAnalyzer::analyze($statements_analyzer, $stmt, $context, $template_result),
                    default => PartialApplicationAnalyzer::analyze($statements_analyzer, $stmt, $context),
                };
            } finally {
                $code_use_graph->leaveEscapingCode();
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\MethodCall) {
            return MethodCallAnalyzer::analyze($statements_analyzer, $stmt, $context, true, $template_result);
        }

        if ($stmt instanceof PhpParser\Node\Expr\StaticCall) {
            return StaticCallAnalyzer::analyze($statements_analyzer, $stmt, $context, $template_result);
        }

        if ($stmt instanceof PhpParser\Node\Expr\ConstFetch) {
            ConstFetchAnalyzer::analyze($statements_analyzer, $stmt, $context);

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Scalar\String_) {
            $statements_analyzer->node_data->setType($stmt, Type::getString($stmt->value));

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Scalar\MagicConst) {
            MagicConstAnalyzer::analyze($statements_analyzer, $stmt, $context);

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Scalar\Int_) {
            $statements_analyzer->node_data->setType($stmt, Type::getInt(false, $stmt->value));

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Scalar\Float_) {
            $statements_analyzer->node_data->setType($stmt, Type::getFloat($stmt->value));

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\UnaryMinus || $stmt instanceof PhpParser\Node\Expr\UnaryPlus) {
            return UnaryPlusMinusAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Isset_) {
            IssetAnalyzer::analyze($statements_analyzer, $stmt, $context);

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\ClassConstFetch) {
            return ClassConstAnalyzer::analyzeFetch($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\PropertyFetch) {
            return InstancePropertyFetchAnalyzer::analyze(
                $statements_analyzer,
                $stmt,
                $context,
                $array_assignment,
            );
        }

        if ($stmt instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
            return StaticPropertyFetchAnalyzer::analyze(
                $statements_analyzer,
                $stmt,
                $context,
            );
        }

        if ($stmt instanceof PhpParser\Node\Expr\BitwiseNot) {
            return BitwiseNotAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp) {
            return BinaryOpAnalyzer::analyze(
                $statements_analyzer,
                $stmt,
                $context,
                $from_stmt !== null,
            );
        }

        if ($stmt instanceof PhpParser\Node\Expr\PostInc
            || $stmt instanceof PhpParser\Node\Expr\PostDec
            || $stmt instanceof PhpParser\Node\Expr\PreInc
            || $stmt instanceof PhpParser\Node\Expr\PreDec
        ) {
            return IncDecExpressionAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\New_) {
            return NewAnalyzer::analyze($statements_analyzer, $stmt, $context, $template_result);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Array_) {
            return ArrayAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Scalar\InterpolatedString) {
            return EncapsulatedStringAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\FuncCall) {
            return FunctionCallAnalyzer::analyze(
                $statements_analyzer,
                $stmt,
                $context,
                $template_result,
            );
        }

        if ($stmt instanceof PhpParser\Node\Expr\Ternary) {
            return TernaryAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\BooleanNot) {
            return BooleanNotAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Empty_) {
            EmptyAnalyzer::analyze($statements_analyzer, $stmt, $context);

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\Closure
            || $stmt instanceof PhpParser\Node\Expr\ArrowFunction
        ) {
            return ClosureAnalyzer::analyzeExpression($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            return ArrayFetchAnalyzer::analyze(
                $statements_analyzer,
                $stmt,
                $context,
            );
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast) {
            return CastAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Clone_) {
            return CloneAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Instanceof_) {
            return InstanceofAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Exit_) {
            return ExitAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Include_) {
            return IncludeAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Eval_) {
            EvalAnalyzer::analyze($statements_analyzer, $stmt, $context);
            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\AssignRef) {
            if (!AssignmentAnalyzer::analyzeAssignmentRef($statements_analyzer, $stmt, $context, $from_stmt)) {
                IssueBuffer::maybeAdd(
                    new UnsupportedReferenceUsage(
                        "This reference cannot be analyzed by Psalm",
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                // Analyze as if it were a normal assignment and just pretend the reference doesn't exist, but for the
                // offset it binds, which PHP creates
                $was_inside_by_ref_offset = $context->inside_by_ref_offset;
                $context->inside_by_ref_offset = $stmt->expr instanceof PhpParser\Node\Expr\ArrayDimFetch;

                try {
                    return self::analyzeAssignment($statements_analyzer, $stmt, $context, $from_stmt);
                } finally {
                    $context->inside_by_ref_offset = $was_inside_by_ref_offset;
                }
            }

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\ErrorSuppress) {
            $was_error_suppressing = $context->error_suppressing;
            $context->error_suppressing = true;
            $analyzed = self::analyze($statements_analyzer, $stmt->expr, $context);
            // a nested @ must not end the suppression of an enclosing one
            $context->error_suppressing = $was_error_suppressing;
            if ($analyzed === false) {
                return false;
            }

            $expr_type = $statements_analyzer->node_data->getType($stmt->expr);

            if ($expr_type) {
                $statements_analyzer->node_data->setType($stmt, $expr_type);
            }

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\ShellExec) {
            IssueBuffer::maybeAdd(
                new DeprecatedSyntax(
                    PhpDeprecations::getDeprecatedSinceMessage('The backtick operator', 8_05_00, 'shell_exec()'),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            $concat = new VirtualInterpolatedString($stmt->parts, $stmt->getAttributes());
            $virtual_call = new VirtualFuncCall(new VirtualFullyQualified(['shell_exec']), [
                new VirtualArg($concat),
            ], $stmt->getAttributes());

            if (!FunctionCallAnalyzer::analyze($statements_analyzer, $virtual_call, $context)) {
                return false;
            }

            $call_type = $statements_analyzer->node_data->getType($virtual_call);

            if ($call_type) {
                $statements_analyzer->node_data->setType($stmt, $call_type);
            }

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\Print_) {
            $was_inside_call = $context->inside_call;
            $context->inside_call = true;
            $analyzed = PrintAnalyzer::analyze($statements_analyzer, $stmt, $context);
            $context->inside_call = $was_inside_call;

            return $analyzed;
        }

        if ($stmt instanceof PhpParser\Node\Expr\Yield_) {
            return YieldAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\YieldFrom) {
            return YieldFromAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        $codebase = $statements_analyzer->codebase;

        if ($stmt instanceof PhpParser\Node\Expr\Match_ && self::canUsePhp8Syntax($statements_analyzer)) {
            return MatchAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Throw_) {
            return ThrowAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if (($stmt instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                || $stmt instanceof PhpParser\Node\Expr\NullsafeMethodCall)
            && self::canUsePhp8Syntax($statements_analyzer)
        ) {
            return NullsafeAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if ($stmt instanceof VirtualPipeValue) {
            $statements_analyzer->node_data->setType($stmt, $stmt->value_type);

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\Error) {
            // do nothing
            return true;
        }

        IssueBuffer::maybeAdd(
            new UnrecognizedExpression(
                'Psalm does not understand ' . $stmt::class . ' for PHP ' .
                $codebase->getMajorAnalysisPhpVersion() . '.' . $codebase->getMinorAnalysisPhpVersion(),
                new CodeLocation($statements_analyzer, $stmt),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );

        return false;
    }

    /**
     * Reports the use of a value whose type is never: nothing is known to be wrong with what is done with it
     *
     * @param string $use what the value is given to
     */
    public static function reportNoValue(
        StatementsAnalyzer $statements_analyzer,
        Union $type,
        PhpParser\Node $stmt,
        string $use,
    ): void {
        $location = new CodeLocation($statements_analyzer, $stmt);

        IssueBuffer::maybeAdd(
            $type->kind_from_docblock
                ? new NoValueGivenDocblockType('The docblock types leave no possible value for this ' . $use, $location)
                : new NoValue(
                    'All possible types for this ' . $use . ' were invalidated - This may be dead code',
                    $location,
                ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * The issues the docblock in front of an argument suppresses while its expression is analysed,
     * as in `foo(/** @psalm-suppress X *\/ bar())`
     *
     * @return array<int, string>
     */
    public static function addDocblockSuppressions(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
    ): array {
        $docblock = $stmt->getAttribute(self::ARGUMENT_DOCBLOCK_ATTRIBUTE);

        if (!$docblock instanceof PhpParser\Comment\Doc) {
            return [];
        }

        try {
            $suppressed = DocComment::parsePreservingLength($docblock, true)->tags['psalm-suppress'] ?? [];
        } catch (DocblockParseException) {
            return [];
        }

        return self::addSuppressions($statements_analyzer, $suppressed, $stmt);
    }

    /**
     * Suppresses the issues of `@psalm-suppress` tags, and tracks them to report the ones that end up unused
     *
     * @param array<int, string> $suppressed the tags, by offset
     * @param PhpParser\Node $node the code they cover
     * @return array<int, string>
     */
    public static function addSuppressions(
        StatementsAnalyzer $statements_analyzer,
        array $suppressed,
        PhpParser\Node $node,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $new_issues = DocblockParser::getSuppressedIssues($suppressed);

        IssueBuffer::addUnusedDocblockSuppressions($codebase, $statements_analyzer->getFilePath(), $new_issues);

        $codebase->taint_flow_graph?->addSuppressions(
            $new_issues,
            $statements_analyzer->getFilePath(),
            (int) $node->getAttribute('startFilePos'),
            (int) $node->getAttribute('endFilePos'),
        );

        $statements_analyzer->addSuppressedIssues($new_issues);

        return $new_issues;
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function isMock(string $fq_class_name): bool
    {
        return in_array(strtolower($fq_class_name), Config::getInstance()->getMockClasses(), true);
    }

    /**
     * @param PhpParser\Node\Expr\Assign|PhpParser\Node\Expr\AssignRef $stmt
     */
    private static function analyzeAssignment(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
        ?PhpParser\Node\Stmt $from_stmt,
    ): bool {
        $assignment_type = AssignmentAnalyzer::analyze(
            $statements_analyzer,
            $stmt->var,
            $stmt->expr,
            null,
            $context,
            $stmt->getDocComment() ?? $from_stmt?->getDocComment(),
            null,
            !$from_stmt ? $stmt : null,
        );

        if ($assignment_type === null) {
            return false;
        }

        if (!$from_stmt) {
            $statements_analyzer->node_data->setType($stmt, $assignment_type);
        }

        return true;
    }

    private static function dispatchBeforeExpressionAnalysis(
        PhpParser\Node\Expr $expr,
        Context $context,
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
    ): ?false {
        $event = new BeforeExpressionAnalysisEvent(
            $expr,
            $context,
            $statements_analyzer,
            $codebase,
            [],
        );

        $result = $codebase->config->eventDispatcher->dispatchBeforeExpressionAnalysis($event);
        FileManipulationBuffer::add($statements_analyzer->getFilePath(), $event->getFileReplacements());

        return $result;
    }

    private static function dispatchAfterExpressionAnalysis(
        PhpParser\Node\Expr $expr,
        Context $context,
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
    ): ?false {
        $event = new AfterExpressionAnalysisEvent(
            $expr,
            $context,
            $statements_analyzer,
            $codebase,
            [],
        );

        $result = $codebase->config->eventDispatcher->dispatchAfterExpressionAnalysis($event);
        FileManipulationBuffer::add($statements_analyzer->getFilePath(), $event->getFileReplacements());

        return $result;
    }

    /**
     * The body of a trait of a library, analysed with the classes that use it, may need a newer version than the
     * analysed one
     */
    private static function canUsePhp8Syntax(StatementsAnalyzer $statements_analyzer): bool
    {
        $codebase = $statements_analyzer->codebase;

        return $codebase->analysis_php_version_id >= 8_00_00
            || StatementsProvider::getPhpVersionIdOfFile($codebase, $statements_analyzer->getFilePath()) >= 8_00_00;
    }
}
