<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use Override;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\ConstructorExits;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\ReturnsThisAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\VariableOrigins;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\ReturnTypeMismatchReporter;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\PropertyWrites;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\HiddenGeneratorReturn;
use Psalm\Issue\InvalidReturnStatement;
use Psalm\Issue\MagicReturnTypeMismatch;
use Psalm\Issue\MixedReturnStatement;
use Psalm\Issue\NonVariableReferenceReturn;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_filter;
use function array_map;
use function array_pop;
use function array_values;
use function count;
use function is_string;
use function strtolower;

/**
 * @internal
 */
final class ReturnAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Return_ $stmt,
        Context $context,
    ): void {
        if ($context->inside_finally) {
            IssueBuffer::maybeAdd(
                new DeprecatedSyntax(
                    PhpDeprecations::getDeprecatedSinceMessage('A return in a finally block', 8_06_00, null)
                        . ': it discards the exception or the return value of the try block',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $method_name = MethodAnalyzer::getConstructorOrDestructorName($statements_analyzer);

        if ($stmt->expr !== null && $method_name !== null) {
            IssueBuffer::maybeAdd(
                new DeprecatedSyntax(
                    PhpDeprecations::getDeprecatedSinceMessage(
                        'Returning a value from ' . $method_name . '()',
                        8_06_00,
                        null,
                    ),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        self::analyzeReturn($statements_analyzer, $stmt, $context);

        $source = $statements_analyzer->getSource();

        if ($source instanceof MethodAnalyzer
            && strtolower((string) $source->getMethodName()) === '__debuginfo'
            && $stmt->expr !== null
            && $statements_analyzer->node_data->getType($stmt->expr)?->isNull() === true
        ) {
            IssueBuffer::maybeAdd(
                new DeprecatedSyntax(
                    PhpDeprecations::getDeprecatedSinceMessage('Returning null from __debugInfo()', 8_05_00, '[]'),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        // what a closure wrote to a variable it captures by reference stays written when it returns
        ClosureAnalyzer::addCapturedByRefTypesAtExit($statements_analyzer, $context);
    }

    private static function analyzeReturn(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Return_ $stmt,
        Context $context,
    ): void {
        $var_comment_type = AssignmentAnalyzer::applyVarComments($statements_analyzer, $stmt, $context, false);

        if ($stmt->expr) {
            // a `return` of a file included in the returned expression must not end that expression's use
            $was_inside_return = $context->inside_return;

            $analyzed = self::analyzeReturnedExpression($statements_analyzer, $stmt->expr, $context);
            $context->inside_return = $was_inside_return;

            if (!$analyzed) {
                $statements_analyzer->node_data->setType($stmt, Type::getMixed());

                return;
            }

            $stmt_type = self::getReturnedType($statements_analyzer, $stmt, $stmt->expr, $var_comment_type);
        } else {
            $stmt_type = Type::getVoid();
        }

        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        $context->try_scope?->addChanges($context->parent_remove_vars);

        $context->finally_scope?->addVarsAtExit($context->vars_in_scope, $statements_analyzer->codebase);

        self::recordReturn($statements_analyzer, $context);

        $source = $statements_analyzer->getSource();

        if (!$source instanceof FunctionLikeAnalyzer) {
            return;
        }

        if ($stmt->expr !== null && $source->getFunctionLikeNode()->returnsByRef()) {
            PropertyWrites::record($statements_analyzer, $context, $stmt->expr);
        }

        // a `finally` block may still write the properties
        if ($context->finally_scope === null) {
            $source->examineUnsetProperties($statements_analyzer, $context);
        }

        if ($source->getSource() instanceof TraitAnalyzer) {
            self::analyzeReturnInTraitMethod($statements_analyzer, $source, $stmt, $stmt_type, $context);
        } else {
            self::analyzeReturnInFunctionLike($statements_analyzer, $source, $stmt, $stmt_type, $context);
        }
    }

    /**
     * Records the state at a `return`, unless it isn't reached, e.g. after the call of a method that always throws
     */
    private static function recordReturn(StatementsAnalyzer $statements_analyzer, Context $context): void
    {
        if ($context->has_returned) {
            return;
        }

        $context->has_returned = true;

        ConstructorExits::record($statements_analyzer, $context);

        $source = $statements_analyzer->getSource();

        if ($source instanceof FunctionLikeAnalyzer) {
            $source->addReturnTypes($context);
        }
    }

    private static function getReturnedType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Return_ $stmt,
        PhpParser\Node\Expr $expr,
        ?Union $var_comment_type,
    ): Union {
        $expr_type = $statements_analyzer->node_data->getType($expr);

        if ($var_comment_type) {
            return $expr_type !== null && $expr_type->parent_nodes !== []
                ? $var_comment_type->setParentNodes($expr_type->parent_nodes)
                : $var_comment_type;
        }

        if (!$expr_type) {
            return Type::getMixed();
        }

        $type = self::getTypeWithSelfOut($statements_analyzer, $expr, $expr_type);

        if ($type->isNever()) {
            ExpressionAnalyzer::reportNoValue($statements_analyzer, $type, $stmt, 'return');

            return $type->isFromTypeVariable()
                ? Type::getNever()->setParentNodes($type->parent_nodes)->setFromTypeVariable(true)
                : CastAnalyzer::getNeverFrom($type);
        }

        return $type->isVoid() ? Type::getNull() : $type;
    }

    /**
     * @param FunctionLikeAnalyzer<*> $source
     */
    private static function analyzeReturnInFunctionLike(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeAnalyzer $source,
        PhpParser\Node\Stmt\Return_ $stmt,
        Union $stmt_type,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $source->examineParamTypes($statements_analyzer, $context, $codebase, $stmt);

        $storage = $source->getFunctionLikeStorage($statements_analyzer);

        if ($storage->signature_return_type?->by_ref && $stmt->expr !== null) {
            self::checkReferenceReturned($statements_analyzer, $stmt->expr);
        }

        $cased_method_id = $source->getCorrectlyCasedMethodId();

        FunctionLikeAnalyzer::taintByRefParamsOut($codebase, $context);

        if ($stmt->expr && $storage->location) {
            self::checkReturnedValue(
                $statements_analyzer,
                $source,
                $stmt->expr,
                $stmt_type,
                $storage,
                $cased_method_id,
                $context,
            );
        } elseif ($storage->signature_return_type
            && !$storage->signature_return_type->isVoid()
            && ($storage->flags & FunctionLikeStorage::HAS_YIELD) === 0
        ) {
            IssueBuffer::maybeAdd(
                new InvalidReturnStatement(
                    'Empty return statement is not expected in ' . $cased_method_id,
                    new CodeLocation($source, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * @param FunctionLikeAnalyzer<*> $source
     */
    private static function checkReturnedValue(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeAnalyzer $source,
        PhpParser\Node\Expr $expr,
        Union $stmt_type,
        FunctionLikeStorage $storage,
        string $cased_method_id,
        Context $context,
    ): void {
        $inferred_type = TypeExpander::expandUnion(
            $statements_analyzer->codebase,
            $stmt_type,
            $source->getFQCLN(),
            $source->getFQCLN(),
            $source->getParentFQCLN(),
        );

        self::handleTaints($statements_analyzer, $expr, $cased_method_id, $inferred_type, $storage, $context);

        if ($storage instanceof MethodStorage) {
            self::checkReturnsThis($statements_analyzer, $expr, $storage, $cased_method_id, $context);
        }

        self::checkReturnsFresh($statements_analyzer, $expr, $storage, $cased_method_id, $context);

        if ($storage instanceof MethodStorage) {
            self::checkMagicGetReturn(
                $statements_analyzer,
                $expr,
                $inferred_type,
                $storage,
                $cased_method_id,
                $context,
            );
        }

        if ($storage instanceof MethodStorage && $source->getMethodName() === '__construct') {
            self::reportNoReturnValueExpected($statements_analyzer, $expr, $cased_method_id);

            return;
        }

        $declared_return_type = self::getDeclaredReturnType(
            $statements_analyzer,
            $source,
            $storage,
            $cased_method_id,
            $context,
        );

        if (!$declared_return_type || $declared_return_type->hasUnconstrainedMixed()) {
            return;
        }

        $local_return_type = self::getLocalReturnType(
            $statements_analyzer->codebase,
            $source,
            $declared_return_type,
            $storage,
            $cased_method_id,
            $context,
        );

        if (($storage->flags & FunctionLikeStorage::HAS_YIELD) !== 0) {
            $local_return_type = self::getGeneratorReturnTypeToCheck(
                $statements_analyzer,
                $source,
                $expr,
                $stmt_type,
                $local_return_type,
                $cased_method_id,
            );

            if ($local_return_type === null) {
                return;
            }
        }

        if (!self::checkMixedReturn(
            $statements_analyzer,
            $expr,
            $stmt_type,
            $local_return_type,
            $cased_method_id,
            $context,
        )) {
            return;
        }

        if ($local_return_type->hasUnconstrainedMixed()) {
            // a conditional return type with a mixed branch
            if (!$storage->signature_return_type
                || $storage->signature_return_type->hasUnconstrainedMixed()
            ) {
                return;
            }

            $local_return_type = TypeExpander::expandUnion(
                $statements_analyzer->codebase,
                $storage->signature_return_type,
                $context->self ?? $source->getFQCLN(),
                $context->self ?? $source->getFQCLN(),
                $source->getParentFQCLN(),
                true,
                true,
                self::isStaticTheClass($statements_analyzer->codebase, $storage, $context),
            );
        }

        $statements_analyzer->countMixed($context, false);

        if ($local_return_type->isVoid()) {
            self::reportNoReturnValueExpected($statements_analyzer, $expr, $cased_method_id);

            return;
        }

        self::compareWithReturnType(
            $statements_analyzer,
            $expr,
            $inferred_type,
            $stmt_type,
            $local_return_type,
            $cased_method_id,
            $context,
        );
    }

    /**
     * Reports a value `__get()` returns for the name of a property declared with `@property`, where its first
     * parameter is that name, that is not of the type of the property
     */
    private static function checkMagicGetReturn(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Union $inferred_type,
        MethodStorage $storage,
        string $cased_method_id,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $source = $statements_analyzer->getSource();
        $name_param = $storage->params[0] ?? null;

        if ($context->self === null
            || $name_param === null
            || $inferred_type->hasMixed()
            || strtolower($storage->cased_name ?? '') !== '__get'
            // a name assigned to anywhere in the body may not be the one the property is fetched by
            || !$source instanceof FunctionLikeAnalyzer
            || $source->isParamReassigned($name_param->name)
            || !($name_type = $context->vars_in_scope['$' . $name_param->name] ?? null)?->isSingleStringLiteral()
        ) {
            return;
        }

        $property_name = $name_type->getSingleStringLiteral()->value;
        $property_type = $codebase->classlike_storage_provider->get($context->self)
            ->magic?->pseudo_property_get_types['$' . $property_name] ?? null;

        if ($property_type === null) {
            return;
        }

        $property_type = TypeExpander::expandUnion(
            $codebase,
            $property_type,
            $context->self,
            $context->self,
            $statements_analyzer->getParentFQCLN(),
        );

        $comparison_result = new TypeComparisonResult();

        if (!UnionTypeComparator::isContainedBy(
            $codebase,
            $inferred_type,
            $property_type,
            $inferred_type->ignore_nullable_issues,
            $inferred_type->ignore_falsable_issues,
            $comparison_result,
        )
            // like a return type, a value that only mismatches because of a nested `mixed` is not reported
            && !$comparison_result->type_coerced_from_mixed
        ) {
            IssueBuffer::maybeAdd(
                new MagicReturnTypeMismatch(
                    'The type \'' . $inferred_type->getId() . '\' returned by ' . $cased_method_id
                        . ' for $' . $property_name . ' does not match the type \'' . $property_type->getId()
                        . '\' its @property declares',
                    new CodeLocation($statements_analyzer->getSource(), $expr),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    private static function reportNoReturnValueExpected(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        string $cased_method_id,
    ): bool {
        return IssueBuffer::accepts(
            new InvalidReturnStatement(
                'No return values are expected for ' . $cased_method_id,
                new CodeLocation($statements_analyzer, $expr),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * @param FunctionLikeAnalyzer<*> $source
     */
    private static function getDeclaredReturnType(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeAnalyzer $source,
        FunctionLikeStorage $storage,
        string $cased_method_id,
        Context $context,
    ): ?Union {
        $codebase = $statements_analyzer->codebase;

        if ($storage instanceof MethodStorage && $context->self) {
            $self_class = $context->self;

            $declared_return_type = $codebase->methods->getMethodReturnType(
                $codebase,
                MethodIdentifier::wrap($cased_method_id),
                $self_class,
                $statements_analyzer,
                null,
            );
        } else {
            $declared_return_type = ClassAnalyzer::localizeClosureReturnType(
                $codebase,
                $storage->return_type,
                $context,
                $source,
            );
        }

        // a value the docblock accepts as mixed still has to be what PHP enforces, and a docblock type that
        // the signature rules out is reported where the function is checked: what the body returns is checked
        // against what PHP enforces
        return $storage->signature_return_type
            && ($declared_return_type?->hasUnconstrainedMixed()
                || $source->isDocblockReturnTypeRejected($storage, $context->self))
            ? $storage->signature_return_type
            : $declared_return_type;
    }

    /**
     * Whether `static` can only be the class the code is in
     *
     * @psalm-capabilities read-props
     */
    private static function isStaticTheClass(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        Context $context,
    ): bool {
        if ($storage instanceof MethodStorage) {
            return ($storage->flags & FunctionLikeStorage::FINAL) !== 0;
        }

        return $context->self !== null
            && $codebase->classlike_storage_provider->has($context->self)
            && ($codebase->classlike_storage_provider->get($context->self)->flags & ClassLikeStorage::FINAL) !== 0;
    }

    /**
     * The declared return type in the terms of the class the method is analysed in
     *
     * @param FunctionLikeAnalyzer<*> $source
     */
    private static function getLocalReturnType(
        Codebase $codebase,
        FunctionLikeAnalyzer $source,
        Union $declared_return_type,
        FunctionLikeStorage $storage,
        string $cased_method_id,
        Context $context,
    ): Union {
        $decided_return_type = self::withConditionalsOnNarrowedParamsDecided(
            $codebase,
            $source,
            $declared_return_type,
            $storage,
            $context,
        );

        $local_return_type = $decided_return_type === $declared_return_type
            ? $source->getLocalReturnType(
                $declared_return_type,
                self::isStaticTheClass($codebase, $storage, $context),
                $context->self,
            )
            : TypeExpander::expandUnion(
                $codebase,
                $decided_return_type,
                $context->self ?? $source->getFQCLN(),
                $context->self ?? $source->getFQCLN(),
                $source->getParentFQCLN(),
                true,
                true,
                self::isStaticTheClass($codebase, $storage, $context),
            );

        if (!$storage instanceof MethodStorage) {
            return $local_return_type;
        }

        $method_id = MethodIdentifier::wrap($cased_method_id);
        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);

        $found_generic_params = ClassTemplateParamCollector::collect(
            $codebase,
            $class_storage,
            $class_storage,
            $method_id->method_name,
            null,
            true,
        );

        if ($found_generic_params === null || $found_generic_params === []) {
            return $local_return_type;
        }

        // `key-of<T>`, `value-of<T>` and `properties-of<T>` can only be expanded once T is replaced
        return TypeExpander::expandUnion(
            $codebase,
            TemplateInferredTypeReplacer::replace(
                $local_return_type,
                new TemplateResult([], $found_generic_params),
                $codebase,
            ),
            null,
            null,
            null,
        );
    }

    /**
     * A conditional return type on a parameter is decided by the type the parameter is narrowed to where the value is
     * returned, as a call with an argument of that type decides it
     *
     * @param FunctionLikeAnalyzer<*> $source
     */
    private static function withConditionalsOnNarrowedParamsDecided(
        Codebase $codebase,
        FunctionLikeAnalyzer $source,
        Union $return_type,
        FunctionLikeStorage $storage,
        Context $context,
    ): Union {
        if (!$return_type->hasConditional()) {
            return $return_type;
        }

        $narrowed_params = [];

        foreach ($storage->params as $offset => $function_param) {
            $var_id = '$' . $function_param->name;

            // a parameter assigned to, anywhere in the body, may no longer hold the argument the conditional is on
            if (!isset($context->vars_in_scope[$var_id])
                || isset($context->possibly_assigned_var_ids[$var_id])
                || $source->isParamReassigned($function_param->name)
            ) {
                continue;
            }

            $param = null;
            $other_types = [];

            foreach ($context->vars_in_scope[$var_id]->getAtomicTypes() as $atomic) {
                if ($atomic instanceof TTemplateParam
                    && $atomic->param_name === 'TGeneratedFromParam' . $offset
                    && $atomic->extra_types === []
                    && $param === null
                ) {
                    $param = $atomic;
                } else {
                    $other_types[] = $atomic;
                }
            }

            // the parts a check split out of the template, like the null of `$p === null || $p instanceof A`
            if ($param !== null) {
                $narrowed_params[$param->param_name][$param->defining_class] = $other_types === []
                    ? $param->as
                    : TypeCombiner::combine(
                        [...array_values($param->as->getAtomicTypes()), ...$other_types],
                        $codebase,
                    );
            }
        }

        if ($narrowed_params === []) {
            return $return_type;
        }

        $template_result = new TemplateResult([], $narrowed_params);
        $types = [];
        $decided = false;

        $atomics = array_values($return_type->getAtomicTypes());

        // the branch taken may be a conditional on another parameter in turn
        while (($atomic = array_pop($atomics)) !== null) {
            $branch = $atomic instanceof TConditional && $atomic->subject_type === null
                ? TemplateInferredTypeReplacer::getDecidedBranch($atomic, $template_result, $codebase)
                : null;

            if ($branch === null) {
                $types[] = $atomic;
            } else {
                $atomics = [...$atomics, ...array_values($branch->getAtomicTypes())];
                $decided = true;
            }
        }

        return $decided && $types !== [] ? $return_type->setTypes($types) : $return_type;
    }

    /**
     * Reports a returned value that is mixed, or possibly so
     *
     * @return bool whether the value is still to be compared with the return type
     */
    private static function checkMixedReturn(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Union $stmt_type,
        Union $local_return_type,
        string $cased_method_id,
        Context $context,
    ): bool {
        if (!$stmt_type->hasMixed()) {
            return true;
        }

        // a non-empty-mixed value for a non-empty-mixed return type is not a mixed one
        if ($local_return_type->hasMixed()
            && !$stmt_type->hasUnconstrainedMixed()
            && !$local_return_type->hasUnconstrainedMixed()
            && UnionTypeComparator::isContainedBy($statements_analyzer->codebase, $stmt_type, $local_return_type)
        ) {
            return true;
        }

        if (($local_return_type->isVoid() || $local_return_type->isNever())
            && self::reportNoReturnValueExpected($statements_analyzer, $expr, $cased_method_id)
        ) {
            return false;
        }

        $statements_analyzer->countMixed($context, true);

        self::reportMixedReturnStatement($statements_analyzer, $stmt_type, $expr);

        return !$stmt_type->isMixed();
    }

    private static function compareWithReturnType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Union $inferred_type,
        Union $stmt_type,
        Union $local_return_type,
        string $cased_method_id,
        Context $context,
    ): void {
        $location = new CodeLocation($statements_analyzer, $expr);
        $union_comparison_results = new TypeComparisonResult();

        $is_contained_by = UnionTypeComparator::isContainedBy(
            $statements_analyzer->codebase,
            $inferred_type,
            $local_return_type,
            true,
            true,
            $union_comparison_results,
        );

        if ($is_contained_by
            && ($union_comparison_results->type_variable_lower_bounds
                || $union_comparison_results->type_variable_upper_bounds)
        ) {
            // transfer recorded type-variable bounds, upgrading
            // plain upper bounds to equality bounds: the declared
            // return type names the type parameter exactly, so a
            // conflicting use elsewhere must fail reconciliation.
            //
            // A bound merged from several arms of a union return
            // type (`Foo<int>|Foo<string>`) stays a plain upper
            // bound (`int|string`): the arms are alternatives the
            // value need only satisfy one of, as Hack localizes
            // that union to `Foo<(int | string)>`.
            foreach ($union_comparison_results->type_variable_upper_bounds as [$_, $upper_bound]) {
                if ($upper_bound->equality_bound_classlike === null
                    && !$upper_bound->from_union_alternatives
                ) {
                    $upper_bound->equality_bound_classlike = '';
                }

                // a value that only reaches this bound through mixed
                // is reported as MixedReturnTypeCoercion at reconciliation
                $upper_bound->from_return_requirement = true;
            }

            $statements_analyzer->type_variable_tracker->addBounds(
                $union_comparison_results->type_variable_lower_bounds,
                $union_comparison_results->type_variable_upper_bounds,
                $location,
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $mismatch_reporter = new ReturnTypeMismatchReporter(
            $statements_analyzer,
            $inferred_type,
            $local_return_type,
            $location,
            $stmt_type,
            $cased_method_id,
            $context,
        );

        $mismatch_reporter->reportComparison($is_contained_by, $union_comparison_results);

        if ($union_comparison_results->type_coerced
            && !self::checkClassStringsOfACoercedReturn(
                $statements_analyzer,
                $local_return_type,
                $expr,
                $context,
            )
        ) {
            return;
        }

        $mismatch_reporter->reportNullAndFalse();
    }

    /**
     * The returned type where `$this`, whose templates are still those of the class, has the type arguments that
     * `@psalm-self-out` gives it once the method has returned
     */
    private static function getTypeWithSelfOut(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Union $type,
    ): Union {
        $source = $statements_analyzer->getSource();
        $storage = $source instanceof FunctionLikeAnalyzer
            ? $source->getFunctionLikeStorage($statements_analyzer)
            : null;

        if (!$storage instanceof MethodStorage
            || $storage->method_details?->self_out_type === null
            || !self::isOnlyObjectThis($statements_analyzer, $expr)
        ) {
            return $type;
        }

        $self_out_type = TypeExpander::expandUnion(
            $statements_analyzer->codebase,
            $storage->method_details?->self_out_type,
            $source->getFQCLN(),
            $source->getFQCLN(),
            $source->getParentFQCLN(),
        );
        $self_out_object = $self_out_type->isSingleAtomic() ? $self_out_type->getSingleAtomic() : null;

        if (!$self_out_object instanceof TGenericObject) {
            return $type;
        }

        $class_storage = $statements_analyzer->codebase->classlike_storage_provider->get($self_out_object->value);

        return $type->setTypes(array_map(
            static fn(Atomic $atomic): Atomic => $atomic instanceof TGenericObject
                && $atomic->value === $self_out_object->value
                && ClassAnalyzer::hasOwnTemplates($class_storage, $atomic)
                ? $atomic->setTypeParams($self_out_object->type_params)
                : $atomic,
            $type->getAtomicTypes(),
        ));
    }

    /**
     * Whether `$this` is the only object the expression may give
     *
     * @psalm-capabilities read-props
     */
    private static function isOnlyObjectThis(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Expr $expr): bool
    {
        $branches = self::getBranches($expr);

        if ($branches !== null) {
            return array_all(
                $branches,
                static fn(PhpParser\Node\Expr $branch): bool => self::isOnlyObjectThis($statements_analyzer, $branch),
            );
        }

        return ReturnsThisAnalyzer::isReceiverThis($expr)
            || $expr instanceof PhpParser\Node\Expr\Throw_
            || $statements_analyzer->node_data->getType($expr)?->hasObjectType() === false;
    }

    /**
     * The expressions a ternary, `??` or `match` gives the value of
     *
     * @return array<PhpParser\Node\Expr>|null
     * @psalm-mutation-free
     */
    private static function getBranches(PhpParser\Node\Expr $expr): ?array
    {
        return match (true) {
            $expr instanceof PhpParser\Node\Expr\Ternary => [$expr->if ?? $expr->cond, $expr->else],
            $expr instanceof PhpParser\Node\Expr\BinaryOp\Coalesce => [$expr->left, $expr->right],
            $expr instanceof PhpParser\Node\Expr\Match_ => array_map(static fn($arm) => $arm->body, $expr->arms),
            default => null,
        };
    }

    /**
     * Reports a returned value that is mixed, or possibly so
     */
    private static function reportMixedReturnStatement(
        StatementsAnalyzer $statements_analyzer,
        Union $stmt_type,
        PhpParser\Node\Expr $expr,
    ): void {
        $location = new CodeLocation($statements_analyzer, $expr);

        if ($stmt_type->isMixed()) {
            IssueBuffer::maybeAdd(
                new MixedReturnStatement(
                    'Could not infer a return type',
                    $location,
                    $statements_analyzer->variable_use_graph?->getOriginLocation($stmt_type, $location),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return;
        }

        IssueBuffer::maybeAdd(
            new MixedReturnStatement('Possibly-mixed return value', $location),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Checks the class names a coerced return of class-strings gives, false if one is not usable
     */
    private static function checkClassStringsOfACoercedReturn(
        StatementsAnalyzer $statements_analyzer,
        Union $local_return_type,
        PhpParser\Node\Expr $expr,
        Context $context,
    ): bool {
        foreach ($local_return_type->getAtomicTypes() as $local_type_part) {
            if ($local_type_part instanceof TClassString
                && $expr instanceof PhpParser\Node\Scalar\String_
            ) {
                if (ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                    $statements_analyzer,
                    $expr->value,
                    new CodeLocation($statements_analyzer, $expr),
                    $context,
                    $statements_analyzer->getSuppressedIssues(),
                    new ClassLikeNameOptions(true),
                ) === false
                ) {
                    return false;
                }
            } elseif ($local_type_part instanceof TArray
                && $expr instanceof PhpParser\Node\Expr\Array_
            ) {
                $value_param = $local_type_part->type_params[1];

                foreach ($value_param->getAtomicTypes() as $local_array_type_part) {
                    if ($local_array_type_part instanceof TClassString) {
                        foreach ($expr->items as $item) {
                            if ($item->value instanceof PhpParser\Node\Scalar\String_) {
                                if (ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                                    $statements_analyzer,
                                    $item->value->value,
                                    new CodeLocation($statements_analyzer, $item->value),
                                    $context,
                                    $statements_analyzer->getSuppressedIssues(),
                                    new ClassLikeNameOptions(true),
                                ) === false
                                ) {
                                    return false;
                                }
                            }
                        }
                    }
                }
            }
        }

        return true;
    }

    /**
     * The callers of a function-like declaring `@psalm-return-fresh` may mutate what it returns: it must be a new
     * object nothing else holds, or a value holding no object
     */
    private static function checkReturnsFresh(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        FunctionLikeStorage $storage,
        string $cased_method_id,
        Context $context,
    ): void {
        if (($storage->flags & FunctionLikeStorage::RETURNS_FRESH) === 0
            // a generator function returns the generator, which is always new, not what its `return` gives
            || ($storage->flags & FunctionLikeStorage::HAS_YIELD) !== 0
            || $context->collect_initializations
        ) {
            return;
        }

        // the type of the expression, not that of a `@var` above the statement
        $type = $statements_analyzer->node_data->getType($expr);

        if ($type === null || $type->reference_free || $type->holdsNoObject()) {
            return;
        }

        IssueBuffer::maybeAdd(
            new InvalidReturnStatement(
                $cased_method_id . ' declares @psalm-return-fresh, but this may return an object that something else '
                    . 'holds',
                new CodeLocation($statements_analyzer, $expr),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * The body of a method of a trait is analyzed as one of each class using it: what it returns is returned by
     * the calls of the method on that class (see FunctionLikeAnalyzer::getBodyMethodId()). Its value is not
     * checked against the return type, except for a value returned by a generator through a declared type
     * without Generator.
     *
     * @param FunctionLikeAnalyzer<*> $source
     */
    private static function analyzeReturnInTraitMethod(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeAnalyzer $source,
        PhpParser\Node\Stmt\Return_ $stmt,
        Union $stmt_type,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;

        FunctionLikeAnalyzer::taintByRefParamsOut($codebase, $context);

        $storage = $source->getFunctionLikeStorage($statements_analyzer);
        $cased_method_id = $source->getCorrectlyCasedMethodId($context->self);

        if ($stmt->expr) {
            self::checkReturnsFresh($statements_analyzer, $stmt->expr, $storage, $cased_method_id, $context);
        }

        if ($stmt->expr && $storage->location && $statements_analyzer->taint_flow_graph) {
            self::handleTaints(
                $statements_analyzer,
                $stmt->expr,
                $cased_method_id,
                TypeExpander::expandUnion(
                    $codebase,
                    $stmt_type,
                    $context->self,
                    $context->self,
                    $context->parent,
                ),
                $storage,
                $context,
            );
        }

        if ($stmt->expr && ($storage->flags & FunctionLikeStorage::HAS_YIELD) !== 0 && $storage->return_type && !$storage->return_type->hasMixed()) {
            $declared_type = TypeExpander::expandUnion(
                $codebase,
                $storage->return_type,
                $context->self,
                $context->self,
                $context->parent,
            );

            $trait_name = $source->getFQCLN();

            if ($trait_name !== null && $context->self !== null) {
                // what the class using the trait gave to the templates of the trait
                $found_generic_params = ClassTemplateParamCollector::collect(
                    $codebase,
                    $codebase->classlike_storage_provider->get($trait_name),
                    $codebase->classlike_storage_provider->get($context->self),
                    $storage->cased_name === null ? null : strtolower($storage->cased_name),
                    null,
                    true,
                );

                if ($found_generic_params !== null) {
                    // `key-of<T>`, `value-of<T>` and `properties-of<T>` can only be expanded once T is replaced
                    $declared_type = TypeExpander::expandUnion(
                        $codebase,
                        TemplateInferredTypeReplacer::replace(
                            $declared_type,
                            new TemplateResult([], $found_generic_params),
                            $codebase,
                        ),
                        null,
                        null,
                        null,
                    );
                }
            }

            self::getGeneratorReturnTypeToCheck(
                $statements_analyzer,
                $source,
                $stmt->expr,
                $stmt_type,
                $declared_type,
                $cased_method_id,
            );
        }
    }

    /**
     * What the value returned by a function containing `yield` is checked against: the TReturn of the declared
     * Generator, or null when there is nothing to check
     *
     * @param FunctionLikeAnalyzer<*> $source
     */
    private static function getGeneratorReturnTypeToCheck(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeAnalyzer $source,
        PhpParser\Node\Expr $expr,
        Union $stmt_type,
        Union $declared_type,
        string $cased_method_id,
    ): ?Union {
        // an arrow function implicitly returns its expression, which says nothing about the generator's return value
        if ($source->isArrowFunction()) {
            return null;
        }

        $codebase = $statements_analyzer->codebase;
        $return_types = [];

        if (!self::collectGeneratorReturnTypes($codebase, $declared_type, $return_types) || !$return_types) {
            if (!$stmt_type->isNull()) {
                IssueBuffer::maybeAdd(
                    new HiddenGeneratorReturn(
                        'The value returned by the generator ' . $cased_method_id
                            . ' can\'t be read through its declared return type \''
                            . $declared_type->getId() . '\', which has no Generator',
                        new CodeLocation($statements_analyzer, $expr),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            return null;
        }

        $return_type = TypeCombiner::combine($return_types, $codebase);

        // a generator declared with TReturn void may return null
        return $return_type->hasMixed()
            || ($return_type->hasType('void') && $stmt_type->isNull())
            ? null
            : $return_type;
    }

    /**
     * Collects what a `return` of a function containing `yield` may return. Every alternative of the declared
     * type (with its intersected types and template bound) contributes the TReturn of its Generator, or mixed
     * if it has no Generator but could be one.
     *
     * @param list<Atomic> $return_types
     * @return bool whether the declared type has a Generator
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function collectGeneratorReturnTypes(
        Codebase $codebase,
        Union $declared_type,
        array &$return_types,
    ): bool {
        $has_generator = false;

        foreach ($declared_type->getAtomicTypes() as $atomic) {
            $parts = [$atomic];

            if ($atomic instanceof TNamedObject
                || $atomic instanceof TTemplateParam
                || $atomic instanceof TIterable
            ) {
                $parts = [...$parts, ...array_values($atomic->getIntersectionTypes())];
            }

            $generator_types = [];
            $other_types = [];

            foreach ($parts as $part) {
                if ($part instanceof TTemplateParam) {
                    $bound_types = [];

                    if (self::collectGeneratorReturnTypes($codebase, $part->as, $bound_types)) {
                        $generator_types = [...$generator_types, ...$bound_types];
                    } else {
                        $other_types = [...$other_types, ...$bound_types];
                    }
                } elseif ($part instanceof TNamedObject && strtolower($part->value) === 'generator') {
                    $generator_return_type = $part instanceof TGenericObject ? ($part->type_params[3] ?? null) : null;

                    foreach ($generator_return_type?->getAtomicTypes() ?? [new TMixed()] as $return_atomic) {
                        $generator_types[] = $return_atomic;
                    }
                } elseif ($part instanceof TMixed
                    || $part instanceof TIterable
                    || $part instanceof TArray
                    || $part instanceof TKeyedArray
                    || $part instanceof TObject
                    || ($part instanceof TNamedObject
                        && $codebase->classExtendsOrImplements('Generator', $part->value))
                ) {
                    $other_types[] = new TMixed();
                }
            }

            if ($generator_types !== []) {
                $has_generator = true;
                $return_types = [...$return_types, ...$generator_types];
            } else {
                $return_types = [...$return_types, ...$other_types];
            }
        }

        return $has_generator;
    }

    /**
     * Callers treat what a method returning `$this` gives back as their receiver, so the method,
     * and every override of it, must return nothing else.
     *
     * @psalm-mutation-free
     */
    public static function mustReturnThis(
        Codebase $codebase,
        MethodStorage $storage,
        MethodIdentifier $method_id,
    ): bool {
        if (($storage->flags & FunctionLikeStorage::RETURNS_THIS) !== 0) {
            return true;
        }

        foreach ($codebase->methods->getOverriddenMethodIds($method_id) as $overridden_method_id) {
            if (($codebase->methods->getStorage($overridden_method_id)->flags & FunctionLikeStorage::RETURNS_THIS) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the expression is a variable the method only assigns `$this` to, as in
     * `$result = parent::save(); return $result;`
     */
    private static function isVariableHoldingThis(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
    ): bool {
        $source = $statements_analyzer->getSource();

        if (!$expr instanceof PhpParser\Node\Expr\Variable
            || !is_string($expr->name)
            || !$source instanceof FunctionLikeAnalyzer
        ) {
            return false;
        }

        $values = VariableOrigins::getAssignedValues(
            $source->getFunctionLikeNode(),
            '$' . $expr->name,
            $statements_analyzer->node_data,
        );

        return $values !== null && array_all($values, ReturnsThisAnalyzer::isReceiverThis(...));
    }

    private static function checkReturnsThis(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        MethodStorage $storage,
        string $cased_method_id,
        Context $context,
    ): void {
        // the purity of the calls, telling which of them return `$this`, is only analyzed then
        if ($context->collect_initializations || ReturnsThisAnalyzer::isReceiverThis($expr)) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $method_id = MethodIdentifier::wrap($cased_method_id);
        $declared_type = self::mustReturnThis($codebase, $storage, $method_id)
            ? '$this'
            : self::returnsOtherThanThisMember($statements_analyzer, $expr, $storage, $method_id)
                ?? self::returnsOtherThanThisBranch($statements_analyzer, $expr, $storage, $method_id);

        if ($declared_type !== null && !self::isVariableHoldingThis($statements_analyzer, $expr)) {
            IssueBuffer::maybeAdd(
                new InvalidReturnStatement(
                    'The declared return type \'' . $declared_type . '\' for ' . $cased_method_id
                        . ' requires returning $this, but this may return another object',
                    new CodeLocation($statements_analyzer, $expr),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * The method, or the first overridden method, whose docblock return type has `$this` as one member of a union
     *
     * @psalm-mutation-free
     */
    public static function findThisMemberStorage(
        Codebase $codebase,
        MethodStorage $storage,
        MethodIdentifier $method_id,
    ): ?MethodStorage {
        foreach ($codebase->methods->getOverriddenMethodIds($method_id) as $overridden_method_id) {
            if ($storage->method_details?->this_member_return_type !== null) {
                break;
            }

            $storage = $codebase->methods->getStorage($overridden_method_id);
        }

        return $storage->method_details?->this_member_return_type !== null ? $storage : null;
    }

    /**
     * The declared docblock return type, if the return may give back an object that only its `$this` member
     * accepts. A ternary, `??` or `match` is read by branch.
     */
    private static function returnsOtherThanThisMember(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        MethodStorage $storage,
        MethodIdentifier $method_id,
    ): ?string {
        $codebase = $statements_analyzer->codebase;
        $declaring_storage = self::findThisMemberStorage($codebase, $storage, $method_id);

        if ($declaring_storage?->return_type === null) {
            return null;
        }

        $other_members = $declaring_storage->return_type->getBuilder();
        $other_members->removeType('static');
        $class = $method_id->fq_class_name;
        $other_members = TypeExpander::expandUnion(
            $codebase,
            $other_members->freeze(),
            $class,
            $class,
            $codebase->classlike_storage_provider->get($class)->parent_class,
            expand_templates: true,
        );

        return self::mayReturnObjectOutside($statements_analyzer, $expr, $other_members)
            ? $declaring_storage->method_details?->this_member_return_type
            : null;
    }

    /**
     * The declared conditional return type, if the return may give back an object that only its `$this` branch
     * accepts. Overrides keep the promise of every method they override.
     */
    private static function returnsOtherThanThisBranch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        MethodStorage $storage,
        MethodIdentifier $method_id,
    ): ?string {
        $codebase = $statements_analyzer->codebase;

        $storages = [
            $storage,
            ...array_map($codebase->methods->getStorage(...), $codebase->methods->getOverriddenMethodIds($method_id)),
        ];

        foreach ($storages as $declaring_storage) {
            if ($declaring_storage->method_details?->conditional_this_return_type !== null
                && self::mayReturnObjectOutside(
                    $statements_analyzer,
                    $expr,
                    self::getOtherThanThisBranches(
                        $codebase,
                        $declaring_storage->method_details?->conditional_this_return_type,
                        $method_id,
                    ),
                )
            ) {
                return $declaring_storage->method_details?->conditional_this_docblock_return_type;
            }
        }

        return null;
    }

    /**
     * The types the branches of a conditional return type other than `$this` accept, expanded in the class
     */
    public static function getOtherThanThisBranches(
        Codebase $codebase,
        Union $conditional_this_return_type,
        MethodIdentifier $method_id,
    ): Union {
        $class = $method_id->fq_class_name;
        $class_storage = $codebase->classlike_storage_provider->get($class);

        return TypeExpander::expandUnion(
            $codebase,
            new Union(self::getOtherThanThisBranchTypes($conditional_this_return_type) ?: [new TNever()]),
            $class,
            $class,
            $class_storage->parent_class,
            final: ($class_storage->flags & ClassLikeStorage::FINAL) !== 0,
            expand_templates: true,
        );
    }

    /** @psalm-pure */
    public static function hasThisBranch(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TConditional
                ? self::hasThisBranch($atomic->if_type) || self::hasThisBranch($atomic->else_type)
                : $atomic instanceof TTemplateParam
                    && $atomic->param_name === ReturnsThisAnalyzer::RECEIVER_TEMPLATE
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function getOtherThanThisBranchTypes(Union $type): array
    {
        $types = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TConditional) {
                $types = [
                    ...$types,
                    ...self::getOtherThanThisBranchTypes($atomic->if_type),
                    ...self::getOtherThanThisBranchTypes($atomic->else_type),
                ];
            } elseif (!$atomic instanceof TTemplateParam
                || $atomic->param_name !== ReturnsThisAnalyzer::RECEIVER_TEMPLATE
            ) {
                $types[] = $atomic;
            }
        }

        return $types;
    }

    private static function mayReturnObjectOutside(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Union $other_members,
    ): bool {
        if ($expr instanceof PhpParser\Node\Expr\Throw_ || ReturnsThisAnalyzer::isReceiverThis($expr)) {
            return false;
        }

        $branches = self::getBranches($expr);

        if ($branches !== null) {
            return array_any(
                $branches,
                static fn(PhpParser\Node\Expr $branch): bool
                    => self::mayReturnObjectOutside($statements_analyzer, $branch, $other_members),
            );
        }

        $type = $statements_analyzer->node_data->getType($expr);
        $class = $statements_analyzer->getFQCLN();
        $returns_this_member = $expr->getAttribute(ReturnsThisAnalyzer::RETURNS_THIS_MEMBER) === true;

        return $type !== null && array_any(
            TypeExpander::expandUnion(
                $statements_analyzer->codebase,
                $type,
                null,
                null,
                null,
                expand_templates: true,
            )->getAtomicTypes(),
            static fn(Atomic $atomic): bool => ($atomic instanceof TNamedObject || $atomic instanceof TObject)
                // what a call giving back its receiver returns of its class is the receiver
                && !($returns_this_member
                    && $atomic instanceof TNamedObject
                    && ($atomic->is_static || $atomic->value === $class))
                && !UnionTypeComparator::isContainedBy(
                    $statements_analyzer->codebase,
                    new Union([$atomic]),
                    $other_members,
                ),
        );
    }

    private static function handleTaints(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        string $cased_method_id,
        Union $inferred_type,
        FunctionLikeStorage $storage,
        Context $context,
    ): void {
        if (!$statements_analyzer->taint_flow_graph) {
            return;
        }

        $method_node = DataFlowNode::getForMethodReturn(
            $cased_method_id,
            $storage,
        );

        $statements_analyzer->taint_flow_graph->addNode($method_node);

        $codebase = $statements_analyzer->codebase;

        // what is removed from this returned expression only applies to this return, not to the function's other
        // returns or to its calls
        [$expr_added_taints, $expr_removed_taints] = $statements_analyzer->getHandlerTaints($expr, $context);

        // what is added to it makes the calls of the function a source (see taintUsingStorage())
        $expr_added_taints &= ~$expr_removed_taints;
        $storage->setTaint('returned_taints', ($storage->taints?->returned_taints ?? 0) | $expr_added_taints);
        $storage->setTaint('added_taints', ($storage->taints?->added_taints ?? 0) | $expr_added_taints);

        if ($inferred_type->parent_nodes) {
            // what the returned value cannot hold, given its type or the native return type PHP enforces
            $removed_taints = ($storage->taints?->removed_taints ?? 0)
                | $expr_removed_taints
                | $inferred_type->getTaintsToRemove($codebase->getInputTaints())
                | ($storage->signature_return_type?->getTaintsToRemove($codebase->getInputTaints()) ?? 0);

            // a generator holds what its body returns, whatever it is
            $may_return_object_or_other = ($storage->flags & FunctionLikeStorage::HAS_YIELD) === 0
                && ($storage->return_type === null || ArgumentAnalyzer::mayBeObjectOrOther($storage->return_type));

            foreach ($inferred_type->parent_nodes as $parent_node) {
                $statements_analyzer->taint_flow_graph->addPath(
                    $parent_node,
                    $method_node,
                    'return',
                    $storage->taints?->added_taints ?? 0,
                    $removed_taints,
                );

                if ($may_return_object_or_other) {
                    $statements_analyzer->taint_flow_graph->addReturnedValue(
                        $parent_node,
                        $method_node,
                        ArgumentAnalyzer::mayBeObject($inferred_type),
                    );
                }
            }
        }
    }

    /**
     * @return bool false when the expression isn't analysed: what the code returns isn't known
     */
    private static function analyzeReturnedExpression(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        Context $context,
    ): bool {
        $context->inside_return = true;

        if ($expr instanceof PhpParser\Node\Expr\Closure || $expr instanceof PhpParser\Node\Expr\ArrowFunction) {
            self::potentiallyInferTypesOnClosureFromParentReturnType($statements_analyzer, $expr, $context);
        }

        if (ExpressionAnalyzer::analyze($statements_analyzer, $expr, $context) === false) {
            $statements_analyzer->addUnanalyzedExit($expr, $context);
            self::recordReturn($statements_analyzer, $context);

            return false;
        }

        return true;
    }

    /**
     * If a function returns a closure, we try to infer the param/return types of
     * the inner closure.
     *
     * @see \Psalm\Tests\ReturnTypeTest:756
     * @param PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction $expr
     */
    private static function potentiallyInferTypesOnClosureFromParentReturnType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\FunctionLike $expr,
        Context $context,
    ): void {
        // if not returning from inside of a function, return
        if (!$context->calling_method_id && !$context->calling_function_id) {
            return;
        }

        // a closure returned from a closure takes its types from the closure it is returned from
        $source = $statements_analyzer->getSource();

        $parent_fn_storage = $source instanceof ClosureAnalyzer
            ? $source->getFunctionLikeStorage($statements_analyzer)
            : $statements_analyzer
                ->getCodebase()
                ->getFunctionLikeStorage(
                    $statements_analyzer,
                    $context->calling_function_id ?: $context->calling_method_id,
                );

        $expected_type = $parent_fn_storage->return_type;

        if ($expected_type === null || !$expected_type->hasCallableType()) {
            return;
        }

        ArgumentsAnalyzer::typeClosureParams(
            $statements_analyzer,
            [],
            null,
            $context,
            new TemplateResult([], []),
            0,
            $expr,
            false,
            $expected_type,
            $expected_type,
        );

        $callables = array_values(array_filter(
            $expected_type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof TCallable || $atomic instanceof TClosure,
        ));

        // the return type of a generic callable is in terms of its own templates
        if (count($callables) !== 1 || $callables[0]->templates !== null) {
            return;
        }

        $closure_storage = (new ClosureAnalyzer($expr, $statements_analyzer))
            ->getFunctionLikeStorage($statements_analyzer);

        $closure_storage->return_type = self::inferInnerClosureTypeFromParent(
            $statements_analyzer->codebase,
            $closure_storage->return_type,
            // what a callable declared to return void gives is ignored: it may be anything
            $callables[0]->return_type?->isVoid()
                && (($closure_storage->flags & FunctionLikeStorage::HAS_YIELD) !== 0 || self::returnsAValue($expr))
                ? Type::getMixed()->setFromDocblock(true)
                : $callables[0]->return_type,
        );
    }

    private static function returnsAValue(PhpParser\Node\FunctionLike $closure): bool
    {
        if ($closure instanceof PhpParser\Node\Expr\ArrowFunction) {
            return true;
        }

        $visitor = new class extends PhpParser\NodeVisitorAbstract {
            public bool $returns_a_value = false;

            /**
             * @psalm-external-mutation-free
             */
            #[Override]
            public function enterNode(PhpParser\Node $node): ?int
            {
                if ($node instanceof PhpParser\Node\FunctionLike || $node instanceof PhpParser\Node\Stmt\ClassLike) {
                    return self::DONT_TRAVERSE_CHILDREN;
                }

                if ($node instanceof PhpParser\Node\Stmt\Return_ && $node->expr !== null) {
                    $this->returns_a_value = true;

                    return self::STOP_TRAVERSAL;
                }

                return null;
            }
        };

        (new PhpParser\NodeTraverser($visitor))->traverse($closure->getStmts() ?? []);

        return $visitor->returns_a_value;
    }

    /**
     * - If non parent type, do nothing
     * - If no return type, infer from parent
     * - If parent return type is more specific, infer from parent
     * - else, do nothing
     */
    private static function inferInnerClosureTypeFromParent(
        Codebase $codebase,
        ?Union $return_type,
        ?Union $parent_return_type,
    ): ?Union {
        if (!$parent_return_type) {
            return $return_type;
        }
        if (!$return_type || UnionTypeComparator::isContainedBy($codebase, $parent_return_type, $return_type)) {
            return $parent_return_type;
        }
        return $return_type;
    }

    private static function checkReferenceReturned(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
    ): void {
        if (!self::isReferenceable($statements_analyzer, $expr)) {
            IssueBuffer::maybeAdd(
                new NonVariableReferenceReturn(
                    'Only variable references should be returned by reference',
                    new CodeLocation($statements_analyzer, $expr),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Whether a function that returns by reference returns a reference to what the expression gives
     */
    private static function isReferenceable(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Expr $expr): bool
    {
        if ($expr instanceof PhpParser\Node\Expr\Variable) {
            return true;
        }

        if (self::isNullsafeChain($expr)) {
            return false;
        }

        if ($expr instanceof PhpParser\Node\Expr\PropertyFetch
            || $expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            return true;
        }

        // the result of a call keeps being a reference if the function returns one
        if ($expr instanceof PhpParser\Node\Expr\FuncCall
            || $expr instanceof PhpParser\Node\Expr\MethodCall
            || $expr instanceof PhpParser\Node\Expr\StaticCall
        ) {
            return (bool) $statements_analyzer->node_data->getType($expr)?->by_ref;
        }

        if (!$expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            return false;
        }

        // the item of what a call returns is one too, while that of a constant or a literal array is a temporary
        if (!$expr->var instanceof PhpParser\Node\Expr\CallLike
            && !self::isReferenceable($statements_analyzer, $expr->var)
        ) {
            return false;
        }

        $codebase = $statements_analyzer->codebase;

        foreach ($statements_analyzer->node_data->getType($expr->var)?->getAtomicTypes() ?? [] as $atomic_type) {
            // no reference points to a character of a string
            if ($atomic_type instanceof TString) {
                return false;
            }

            // an object of a class of the code gives a reference to an item only through an offsetGet() that returns
            // one, while the native ArrayObject gives one itself
            if ($atomic_type instanceof TNamedObject
                && $codebase->classlikes->classImplements($atomic_type->value, 'ArrayAccess')
                && ($offset_get_id = $codebase->methods->getDeclaringMethodId(
                    new MethodIdentifier($atomic_type->value, 'offsetget'),
                ))
                && ($codebase->classlike_storage_provider->get($offset_get_id->fq_class_name)->flags & ClassLikeStorage::USER_DEFINED) !== 0
                && !$codebase->methods->getMethodReturnsByRef($offset_get_id)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an expression is a link of a chain with a nullsafe access, which PHP skips with the rest of the chain
     * when the object is null, and can't take a reference of
     *
     * @psalm-capabilities read-props
     */
    public static function isNullsafeChain(PhpParser\Node\Expr $expr): bool
    {
        while (true) {
            if ($expr instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                || $expr instanceof PhpParser\Node\Expr\NullsafeMethodCall
            ) {
                return true;
            }

            if ($expr instanceof PhpParser\Node\Expr\ArrayDimFetch
                || $expr instanceof PhpParser\Node\Expr\PropertyFetch
                || $expr instanceof PhpParser\Node\Expr\MethodCall
            ) {
                $expr = $expr->var;

                continue;
            }

            if ($expr instanceof PhpParser\Node\Expr\StaticCall && $expr->class instanceof PhpParser\Node\Expr) {
                $expr = $expr->class;

                continue;
            }

            return false;
        }
    }
}
