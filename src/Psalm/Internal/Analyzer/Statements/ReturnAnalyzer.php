<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\DocblockParseException;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\ConstructorExits;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\ReturnTypeMismatchReporter;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\HiddenGeneratorReturn;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\InvalidReturnStatement;
use Psalm\Issue\MixedReturnStatement;
use Psalm\Issue\NoValue;
use Psalm\Issue\NonVariableReferenceReturn;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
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
use function array_keys;
use function array_map;
use function array_values;
use function explode;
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

        ConstructorExits::record($statements_analyzer, $context);
    }

    private static function analyzeReturn(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Return_ $stmt,
        Context $context,
    ): void {
        $doc_comment = $stmt->getDocComment();

        $var_comment_type = null;

        $source = $statements_analyzer->getSource();

        $codebase = $statements_analyzer->codebase;

        if ($doc_comment && ($parsed_docblock = $statements_analyzer->getParsedDocblock())) {
            $file_storage_provider = $codebase->file_storage_provider;

            $file_storage = $file_storage_provider->get($statements_analyzer->getFilePath());

            $var_comments = [];

            try {
                $var_comments = $codebase->config->disable_var_parsing
                    ? []
                    : CommentAnalyzer::arrayToDocblocks(
                        $statements_analyzer->codebase,
                        $doc_comment,
                        $parsed_docblock,
                        $statements_analyzer->getSource(),
                        $statements_analyzer->getAliases(),
                        $statements_analyzer->getTemplateTypeMap(),
                        $file_storage->type_aliases,
                    );
            } catch (DocblockParseException $e) {
                IssueBuffer::maybeAdd(
                    new InvalidDocblock(
                        $e->getMessage(),
                        new CodeLocation($source, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            foreach ($var_comments as $var_comment) {
                if (!$var_comment->type) {
                    continue;
                }

                $comment_type = TypeExpander::expandUnion(
                    $codebase,
                    $var_comment->type,
                    $context->self,
                    $context->self,
                    $statements_analyzer->getParentFQCLN(),
                );
                $comment_type = TypeParser::narrowIntersectedTemplates($comment_type, $codebase);

                if ($codebase->alter_code
                    && $var_comment->type_start
                    && $var_comment->type_end
                    && $var_comment->line_number
                ) {
                    $type_location = new DocblockTypeLocation(
                        $statements_analyzer,
                        $var_comment->type_start,
                        $var_comment->type_end,
                        $var_comment->line_number,
                    );

                    $codebase->classlikes->handleDocblockTypeInMigration(
                        $codebase,
                        $statements_analyzer,
                        $comment_type,
                        $type_location,
                        $context->calling_method_id,
                    );
                }

                if (!$var_comment->var_id) {
                    $var_comment_type = $comment_type;
                    continue;
                }

                if (isset($context->vars_in_scope[$var_comment->var_id])) {
                    $comment_type = $comment_type->setParentNodes(
                        $context->vars_in_scope[$var_comment->var_id]->parent_nodes,
                    );
                }

                $context->vars_in_scope[$var_comment->var_id] = $comment_type;

                if ($var_comment->var_id === '$this') {
                    AssignmentAnalyzer::scopeToDocblockThis($statements_analyzer, $comment_type, $context);
                }
            }
        }

        if ($stmt->expr) {
            // a `return` of a file included in the returned expression must not end that expression's use
            $was_inside_return = $context->inside_return;

            $analyzed = self::analyzeReturnedExpression($statements_analyzer, $stmt->expr, $context);
            $context->inside_return = $was_inside_return;

            if (!$analyzed) {
                return;
            }

            $stmt_expr_type = $statements_analyzer->node_data->getType($stmt->expr);

            if ($var_comment_type) {
                $stmt_type = $var_comment_type;

                if ($stmt_expr_type && $stmt_expr_type->parent_nodes) {
                    $stmt_type = $stmt_type->setParentNodes($stmt_expr_type->parent_nodes);
                }
            } elseif ($stmt_expr_type) {
                $stmt_type = self::getTypeWithSelfOut($statements_analyzer, $stmt->expr, $stmt_expr_type);

                if ($stmt_type->isNever()) {
                    IssueBuffer::maybeAdd(
                        new NoValue(
                            'All possible types for this return were invalidated - This may be dead code',
                            new CodeLocation($source, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );

                    $stmt_type = $stmt_type->isFromTypeVariable()
                        ? Type::getNever()->setParentNodes($stmt_type->parent_nodes)->setFromTypeVariable(true)
                        : Type::getNever();
                }

                if ($stmt_type->isVoid()) {
                    $stmt_type = Type::getNull();
                }
            } else {
                $stmt_type = Type::getMixed();
            }
        } else {
            $stmt_type = Type::getVoid();
        }

        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        $context->try_scope?->addChanges($context->parent_remove_vars);

        $context->finally_scope?->addVarsAtExit($context->vars_in_scope, $statements_analyzer->codebase);

        $context->has_returned = true;

        // a `finally` block may still write the properties
        if ($source instanceof FunctionLikeAnalyzer && $context->finally_scope === null) {
            $source->examineUnsetProperties($statements_analyzer, $context);
        }

        if ($source instanceof FunctionLikeAnalyzer
            && $source->getSource() instanceof TraitAnalyzer
        ) {
            self::analyzeReturnInTraitMethod($statements_analyzer, $stmt, $stmt_type, $context);
        } elseif ($source instanceof FunctionLikeAnalyzer) {
            $source->addReturnTypes($context);

            $source->examineParamTypes($statements_analyzer, $context, $codebase, $stmt);

            $storage = $source->getFunctionLikeStorage($statements_analyzer);

            if ($storage->signature_return_type?->by_ref && $stmt->expr !== null) {
                self::checkReferenceReturned($statements_analyzer, $stmt->expr);
            }

            $cased_method_id = $source->getCorrectlyCasedMethodId();

            FunctionLikeAnalyzer::taintByRefParamsOut($codebase, $context);

            if ($stmt->expr && $storage->location) {
                $inferred_type = TypeExpander::expandUnion(
                    $codebase,
                    $stmt_type,
                    $source->getFQCLN(),
                    $source->getFQCLN(),
                    $source->getParentFQCLN(),
                );

                self::handleTaints(
                    $statements_analyzer,
                    $stmt,
                    $cased_method_id,
                    $inferred_type,
                    $storage,
                    $context,
                );

                if ($storage instanceof MethodStorage) {
                    self::checkReturnsThis($statements_analyzer, $stmt->expr, $storage, $cased_method_id, $context);
                }

                self::checkReturnsFresh($statements_analyzer, $stmt->expr, $storage, $cased_method_id, $context);

                if ($storage instanceof MethodStorage && $context->self) {
                    $self_class = $context->self;

                    $declared_return_type = $codebase->methods->getMethodReturnType(
                        $codebase,
                        MethodIdentifier::wrap($cased_method_id),
                        $self_class,
                        $statements_analyzer,
                        null,
                    );

                    [, $method_name] = explode('::', $cased_method_id);
                    if ($method_name === '__construct') {
                        IssueBuffer::maybeAdd(
                            new InvalidReturnStatement(
                                'No return values are expected for ' . $cased_method_id,
                                new CodeLocation($source, $stmt->expr),
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                        return;
                    }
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
                if ($storage->signature_return_type
                    && ($declared_return_type?->hasUnconstrainedMixed()
                        || $source->isDocblockReturnTypeRejected($storage, $context->self))
                ) {
                    $declared_return_type = $storage->signature_return_type;
                }

                if ($declared_return_type && !$declared_return_type->hasUnconstrainedMixed()) {
                    $local_return_type = $source->getLocalReturnType(
                        $declared_return_type,
                        $storage instanceof MethodStorage && $storage->final,
                        $context->self,
                    );

                    if ($storage instanceof MethodStorage) {
                        [$fq_class_name, $method_name] = explode('::', $cased_method_id);

                        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

                        $found_generic_params = ClassTemplateParamCollector::collect(
                            $codebase,
                            $class_storage,
                            $class_storage,
                            strtolower($method_name),
                            null,
                            true,
                        );

                        if ($found_generic_params) {
                            foreach ($found_generic_params as $template_name => $_) {
                                unset($found_generic_params[$template_name][$fq_class_name]);
                            }

                            $local_return_type = TemplateInferredTypeReplacer::replace(
                                $local_return_type,
                                new TemplateResult([], $found_generic_params),
                                $codebase,
                            );
                        }
                    }

                    if ($storage->has_yield) {
                        $local_return_type = self::getGeneratorReturnTypeToCheck(
                            $statements_analyzer,
                            $stmt,
                            $local_return_type,
                            $cased_method_id,
                        );

                        if ($local_return_type === null) {
                            return;
                        }
                    }

                    // a non-empty-mixed value for a non-empty-mixed return type is not a mixed one
                    $non_empty_mixed_fits = $stmt_type->hasMixed()
                        && $local_return_type->hasMixed()
                        && !$stmt_type->hasUnconstrainedMixed()
                        && !$local_return_type->hasUnconstrainedMixed()
                        && UnionTypeComparator::isContainedBy($codebase, $stmt_type, $local_return_type);

                    if ($stmt_type->hasMixed() && !$non_empty_mixed_fits) {
                        if ($local_return_type->isVoid() || $local_return_type->isNever()) {
                            if (IssueBuffer::accepts(
                                new InvalidReturnStatement(
                                    'No return values are expected for ' . $cased_method_id,
                                    new CodeLocation($source, $stmt->expr),
                                ),
                                $statements_analyzer->getSuppressedIssues(),
                            )) {
                                return;
                            }
                        }

                        $statements_analyzer->countMixed($context, true);

                        self::reportMixedReturnStatement($statements_analyzer, $stmt_type, $stmt->expr);

                        if ($stmt_type->isMixed()) {
                            return;
                        }
                    }

                    if ($local_return_type->hasUnconstrainedMixed()) {
                        // a conditional return type with a mixed branch
                        if (!$storage->signature_return_type
                            || $storage->signature_return_type->hasUnconstrainedMixed()
                        ) {
                            return;
                        }

                        $local_return_type = TypeExpander::expandUnion(
                            $codebase,
                            $storage->signature_return_type,
                            $context->self ?? $source->getFQCLN(),
                            $context->self ?? $source->getFQCLN(),
                            $source->getParentFQCLN(),
                            true,
                            true,
                            $storage instanceof MethodStorage && $storage->final,
                        );
                    }

                    $statements_analyzer->countMixed($context, false);

                    if ($local_return_type->isVoid()) {
                        IssueBuffer::maybeAdd(
                            new InvalidReturnStatement(
                                'No return values are expected for ' . $cased_method_id,
                                new CodeLocation($source, $stmt->expr),
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                        return;
                    }

                    $union_comparison_results = new TypeComparisonResult();

                    $is_contained_by = UnionTypeComparator::isContainedBy(
                        $codebase,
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
                            new CodeLocation($source, $stmt->expr),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }

                    $mismatch_reporter = new ReturnTypeMismatchReporter(
                        $statements_analyzer,
                        $inferred_type,
                        $local_return_type,
                        new CodeLocation($source, $stmt->expr),
                        $stmt_type,
                        $cased_method_id,
                        $context,
                    );

                    $mismatch_reporter->reportComparison($is_contained_by, $union_comparison_results);

                    if ($union_comparison_results->type_coerced
                        && !self::checkClassStringsOfACoercedReturn(
                            $statements_analyzer,
                            $local_return_type,
                            $stmt->expr,
                            $context,
                        )
                    ) {
                        return;
                    }

                    $mismatch_reporter->reportNullAndFalse();
                }
            } else {
                if ($storage->signature_return_type
                    && !$storage->signature_return_type->isVoid()
                    && !$storage->has_yield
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
        }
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
            || $storage->self_out_type === null
            || !self::isOnlyObjectThis($statements_analyzer, $expr)
        ) {
            return $type;
        }

        $self_out_type = TypeExpander::expandUnion(
            $statements_analyzer->codebase,
            $storage->self_out_type,
            $source->getFQCLN(),
            $source->getFQCLN(),
            $source->getParentFQCLN(),
        );
        $self_out_object = $self_out_type->isSingleAtomic() ? $self_out_type->getSingleAtomic() : null;

        if (!$self_out_object instanceof TGenericObject) {
            return $type;
        }

        $class_storage = $statements_analyzer->codebase->classlike_storage_provider->get($self_out_object->value);
        $template_names = array_keys($class_storage->template_types ?? []);

        return $type->setTypes(array_map(
            static fn(Atomic $atomic): Atomic => $atomic instanceof TGenericObject
                && $atomic->value === $self_out_object->value
                && array_all(
                    $atomic->type_params,
                    static fn(Union $param, int $offset): bool => $param->isSingleAtomic()
                        && $param->getSingleAtomic() instanceof TTemplateParam
                        && $param->getSingleAtomic()->defining_class === $atomic->value
                        && $param->getSingleAtomic()->param_name === ($template_names[$offset] ?? null),
                )
                ? $atomic->setTypeParams($self_out_object->type_params)
                : $atomic,
            $type->getAtomicTypes(),
        ));
    }

    /**
     * Whether `$this` is the only object the expression may give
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

        return MethodCallPurityAnalyzer::isReceiverThis($expr)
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
        if (!$storage->returns_fresh
            // a generator function returns the generator, which is always new, not what its `return` gives
            || $storage->has_yield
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
     */
    private static function analyzeReturnInTraitMethod(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Return_ $stmt,
        Union $stmt_type,
        Context $context,
    ): void {
        $source = $statements_analyzer->getSource();

        if (!$source instanceof FunctionLikeAnalyzer) {
            return;
        }

        $codebase = $statements_analyzer->codebase;

        FunctionLikeAnalyzer::taintByRefParamsOut($codebase, $context);

        $storage = $source->getFunctionLikeStorage($statements_analyzer);
        $cased_method_id = $source->getCorrectlyCasedMethodId($context->self);

        if ($stmt->expr) {
            self::checkReturnsFresh($statements_analyzer, $stmt->expr, $storage, $cased_method_id, $context);
        }

        if ($stmt->expr && $storage->location) {
            self::handleTaints(
                $statements_analyzer,
                $stmt,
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

        if ($storage->has_yield && $storage->return_type && !$storage->return_type->hasMixed()) {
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
                    $declared_type = TemplateInferredTypeReplacer::replace(
                        $declared_type,
                        new TemplateResult([], $found_generic_params),
                        $codebase,
                    );
                }
            }

            self::getGeneratorReturnTypeToCheck($statements_analyzer, $stmt, $declared_type, $cased_method_id);
        }
    }

    /**
     * What the value returned by a function containing `yield` is checked against: the TReturn of the declared
     * Generator, or null when there is nothing to check
     */
    private static function getGeneratorReturnTypeToCheck(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Return_ $stmt,
        Union $declared_type,
        string $cased_method_id,
    ): ?Union {
        $expr = $stmt->expr;
        $source = $statements_analyzer->getSource();

        // an arrow function implicitly returns its expression, which says nothing about the generator's return value
        if ($expr === null || ($source instanceof FunctionLikeAnalyzer && $source->isArrowFunction())) {
            return null;
        }

        $codebase = $statements_analyzer->codebase;
        $return_types = [];

        if (!self::collectGeneratorReturnTypes($codebase, $declared_type, $return_types) || !$return_types) {
            if (!$statements_analyzer->node_data->getType($stmt)?->isNull()) {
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
            || ($return_type->hasType('void') && $statements_analyzer->node_data->getType($stmt)?->isNull())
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

            if ($generator_types) {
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
        if ($storage->returns_this) {
            return true;
        }

        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);

        foreach ($class_storage->overridden_method_ids[$method_id->method_name] ?? [] as $overridden_method_id) {
            if ($codebase->methods->getStorage($overridden_method_id)->returns_this) {
                return true;
            }
        }

        return false;
    }

    private static function checkReturnsThis(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        MethodStorage $storage,
        string $cased_method_id,
        Context $context,
    ): void {
        // the purity of the calls, telling which of them return `$this`, is only analyzed then
        if ($context->collect_initializations || MethodCallPurityAnalyzer::isReceiverThis($expr)) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $method_id = MethodIdentifier::wrap($cased_method_id);
        $declared_type = self::mustReturnThis($codebase, $storage, $method_id)
            ? '$this'
            : self::returnsOtherThanThisMember($statements_analyzer, $expr, $storage, $method_id)
                ?? self::returnsOtherThanThisBranch($statements_analyzer, $expr, $storage, $method_id);

        if ($declared_type !== null) {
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
        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);

        foreach ($class_storage->overridden_method_ids[$method_id->method_name] ?? [] as $overridden_method_id) {
            if ($storage->this_member_return_type !== null) {
                break;
            }

            $storage = $codebase->methods->getStorage($overridden_method_id);
        }

        return $storage->this_member_return_type !== null ? $storage : null;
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
            ? $declaring_storage->this_member_return_type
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

        foreach (self::getConditionalThisStorages($codebase, $storage, $method_id) as $declaring_storage) {
            if ($declaring_storage->conditional_this_return_type !== null
                && self::mayReturnObjectOutside(
                    $statements_analyzer,
                    $expr,
                    self::getOtherThanThisBranches(
                        $codebase,
                        $declaring_storage->conditional_this_return_type,
                        $method_id,
                    ),
                )
            ) {
                return $declaring_storage->conditional_this_docblock_return_type;
            }
        }

        return null;
    }

    /**
     * The method and the methods it overrides whose conditional return type has a `$this` branch
     *
     * @return list<MethodStorage>
     * @psalm-mutation-free
     */
    private static function getConditionalThisStorages(
        Codebase $codebase,
        MethodStorage $storage,
        MethodIdentifier $method_id,
    ): array {
        $storages = $storage->conditional_this_return_type !== null ? [$storage] : [];

        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);

        foreach ($class_storage->overridden_method_ids[$method_id->method_name] ?? [] as $overridden_method_id) {
            $overridden_storage = $codebase->methods->getStorage($overridden_method_id);

            if ($overridden_storage->conditional_this_return_type !== null) {
                $storages[] = $overridden_storage;
            }
        }

        return $storages;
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
            final: $class_storage->final,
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
                    && $atomic->param_name === MethodCallPurityAnalyzer::RECEIVER_TEMPLATE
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
                || $atomic->param_name !== MethodCallPurityAnalyzer::RECEIVER_TEMPLATE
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
        if ($expr instanceof PhpParser\Node\Expr\Throw_ || MethodCallPurityAnalyzer::isReceiverThis($expr)) {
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
        $returns_this_member = $expr->getAttribute(MethodCallPurityAnalyzer::RETURNS_THIS_MEMBER) === true;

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
        PhpParser\Node\Stmt\Return_ $stmt,
        string $cased_method_id,
        Union $inferred_type,
        FunctionLikeStorage $storage,
        Context $context,
    ): void {
        if (!$statements_analyzer->taint_flow_graph
            || !$stmt->expr
            || !$storage->location
        ) {
            return;
        }

        $method_node = DataFlowNode::getForMethodReturn(
            $cased_method_id,
            $storage,
        );

        $statements_analyzer->taint_flow_graph->addNode($method_node);

        $codebase = $statements_analyzer->codebase;

        $event = new AddRemoveTaintsEvent($stmt->expr, $context, $statements_analyzer, $codebase);

        // what is removed from this returned expression only applies to this return, not to the function's other
        // returns or to its calls
        $expr_removed_taints = $codebase->config->eventDispatcher->dispatchRemoveTaints($event);

        // what is added to it makes the calls of the function a source (see taintUsingStorage())
        $expr_added_taints = $codebase->config->eventDispatcher->dispatchAddTaints($event) & ~$expr_removed_taints;
        $storage->returned_taints |= $expr_added_taints;
        $storage->added_taints |= $expr_added_taints;

        if ($inferred_type->parent_nodes) {
            // what the returned value cannot hold, given its type or the native return type PHP enforces
            $removed_taints = $storage->removed_taints
                | $expr_removed_taints
                | $inferred_type->getTaintsToRemove($codebase->getInputTaints())
                | ($storage->signature_return_type?->getTaintsToRemove($codebase->getInputTaints()) ?? 0);

            // a generator holds what its body returns, whatever it is
            $may_return_object_or_other = !$storage->has_yield
                && ($storage->return_type === null || ArgumentAnalyzer::mayBeObjectOrOther($storage->return_type));

            foreach ($inferred_type->parent_nodes as $parent_node) {
                $statements_analyzer->taint_flow_graph->addPath(
                    $parent_node,
                    $method_node,
                    'return',
                    $storage->added_taints,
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
            $context->has_returned = true;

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

        $closure_id = (new ClosureAnalyzer($expr, $statements_analyzer))->getClosureId();
        $closure_storage = $statements_analyzer
            ->getCodebase()
            ->getFunctionLikeStorage($statements_analyzer, $closure_id);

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

        if ($parent_fn_storage->return_type === null) {
            return;
        }

        // can't infer returned closure if the parent doesn't have a callable return type
        if (!$parent_fn_storage->return_type->hasCallableType()) {
            return;
        }

        // cannot infer if we have union/intersection types
        if (!$parent_fn_storage->return_type->isSingleAtomic()) {
            return;
        }

        /** @var TClosure|TCallable $parent_callable_return_type */
        $parent_callable_return_type = $parent_fn_storage->return_type->getSingleAtomic();

        // a generic callable takes any type its templates allow: it types no parameter of the closure
        if (($parent_callable_return_type->params === null && $parent_callable_return_type->return_type === null)
            || $parent_callable_return_type->templates !== null
        ) {
            return;
        }

        foreach ($closure_storage->params as $key => $param) {
            $parent_param = $parent_callable_return_type->params[$key] ?? null;
            $param->type = self::inferInnerClosureTypeFromParent(
                $statements_analyzer->codebase,
                $param->type,
                $parent_param->type ?? null,
            );
        }

        $closure_storage->return_type = self::inferInnerClosureTypeFromParent(
            $statements_analyzer->codebase,
            $closure_storage->return_type,
            $parent_callable_return_type->return_type,
        );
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
                && $codebase->classlike_storage_provider->get($offset_get_id->fq_class_name)->user_defined
                && !$codebase->methods->getMethodReturnsByRef($offset_get_id)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * PHP can't take a reference of a nullsafe chain
     *
     * @psalm-capabilities read-props
     */
    private static function isNullsafeChain(PhpParser\Node\Expr $expr): bool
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
