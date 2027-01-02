<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\FunctionLike;

use PhpParser;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\UnresolvableConstantException;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\InterfaceAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\MethodComparator;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\SourceAnalyzer;
use Psalm\Internal\Analyzer\Statements\DeclareAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\MismatchReasonPrinter;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\TypeMismatchReporter;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\FileManipulation\FunctionDocblockManipulator;
use Psalm\Internal\PhpVisitor\ReturnVisitor;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\IterationPurity;
use Psalm\Internal\Type\StringRefinement;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateKeyOrValueOf;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Internal\TypeVisitor\ConditionTypeCollector;
use Psalm\Internal\TypeVisitor\TypeChecker;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\ImplicitToStringCast;
use Psalm\Issue\InvalidFalsableReturnType;
use Psalm\Issue\InvalidNullableReturnType;
use Psalm\Issue\InvalidParent;
use Psalm\Issue\InvalidReturnType;
use Psalm\Issue\InvalidToString;
use Psalm\Issue\LessSpecificReturnType;
use Psalm\Issue\MismatchingDocblockReturnType;
use Psalm\Issue\MissingClosureReturnType;
use Psalm\Issue\MissingReturnType;
use Psalm\Issue\MixedReturnTypeCoercion;
use Psalm\Issue\MoreSpecificReturnType;
use Psalm\Issue\UnresolvableConstant;
use Psalm\IssueBuffer;
use Psalm\StatementsSource;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TEmptyScalar;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyScalar;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Union;

use function array_any;
use function array_diff;
use function array_diff_key;
use function array_filter;
use function array_values;
use function count;
use function filter_var;
use function in_array;
use function is_finite;
use function is_numeric;
use function str_starts_with;
use function strtolower;
use function trim;

use const FILTER_VALIDATE_INT;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * @internal
 */
final class ReturnTypeAnalyzer
{
    private const NATIVE_INT = 1;
    private const NATIVE_FLOAT = 2;
    private const NATIVE_STRING = 4;
    private const NATIVE_BOOL = 8;
    private const NATIVE_TRUE = 16;
    private const NATIVE_FALSE = 32;

    private const TYPE_UNCHANGED = 0;
    private const TYPE_COERCED = 1;
    private const TYPE_REJECTED = 2;

    /**
     * @param ?string $fq_class_name the class analyzed, not the parent or interface the return type comes from
     * @psalm-capabilities read-props
     */
    private static function isOverridable(
        Codebase $codebase,
        ?FunctionLikeStorage $storage,
        ?string $fq_class_name,
    ): bool {
        return $storage instanceof MethodStorage
            && $fq_class_name !== null
            && !$storage->final
            && $storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
            && (
                // a return type declared in a trait also applies to the other classes using it, final or not
                ($storage->return_type !== null
                    && $storage->defining_fqcln !== null
                    && $codebase->classlike_storage_provider->get($storage->defining_fqcln)->is_trait)
                || (!$codebase->classlike_storage_provider->get($fq_class_name)->final
                    && !$codebase->classlike_storage_provider->get($fq_class_name)->anonymous)
            );
    }

    /**
     * Whether $type, written on the method, contains the return type each of its overrides declares
     */
    private static function containsOverrideReturnTypes(
        Codebase $codebase,
        ?FunctionLikeStorage $storage,
        Union $type,
    ): bool {
        if (!$storage instanceof MethodStorage
            || !$storage->overridden_somewhere
            || $storage->defining_fqcln === null
            || $storage->cased_name === null
        ) {
            return true;
        }

        $method_name = strtolower($storage->cased_name);
        $method_id = strtolower($storage->defining_fqcln) . '::' . $method_name;
        $expanded_type = TypeExpander::expandUnion(
            $codebase,
            $type,
            $storage->defining_fqcln,
            $storage->defining_fqcln,
            null,
        );

        foreach ($codebase->classlike_storage_provider->getAllWithMethod($method_name) as $class_storage) {
            // the override may come from a trait the class uses
            $declaring_method_id = $class_storage->declaring_method_ids[$method_name] ?? null;
            $override = $declaring_method_id !== null && strtolower((string) $declaring_method_id) !== $method_id
                ? $codebase->methods->getStorage($declaring_method_id)
                : null;

            if ($override?->return_type === null) {
                continue;
            }

            foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $overridden_method_id) {
                if (strtolower((string) $overridden_method_id) === $method_id
                    && !UnionTypeComparator::isContainedBy(
                        $codebase,
                        TypeExpander::expandUnion(
                            $codebase,
                            $override->return_type,
                            $class_storage->name,
                            $class_storage->name,
                            $class_storage->parent_class,
                        ),
                        $expanded_type,
                    )
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether PHP accepts $type (null for none) as the native return type of the method, given those of the methods
     * it overrides, in every class having it, and of its overrides
     */
    private static function canDeclareNativeType(Codebase $codebase, MethodStorage $storage, ?Union $type): bool
    {
        if ($storage->defining_fqcln === null || $storage->cased_name === null) {
            return true;
        }

        $method_name = strtolower($storage->cased_name);
        $method_id = strtolower($storage->defining_fqcln) . '::' . $method_name;
        $defining_class_storage = $codebase->classlike_storage_provider->get($storage->defining_fqcln);

        // the same run may give an override any type that the current one allows, `int` or `string` for `int|string`,
        // so $type has to allow them all
        $contains_current_type = $type === null
            || $storage->signature_return_type === null
            || MethodComparator::isSignatureReturnTypeContainedBy(
                $codebase,
                $defining_class_storage,
                $storage,
                $defining_class_storage,
                $defining_class_storage,
                $storage,
                $type,
                $storage->signature_return_type,
                $defining_class_storage->name,
            );

        foreach ($codebase->classlike_storage_provider->getAllWithMethod($method_name) as $class_storage) {
            $declaring_method_id = $class_storage->declaring_method_ids[$method_name] ?? null;

            if ($declaring_method_id === null) {
                continue;
            }

            $has_method = strtolower((string) $declaring_method_id) === $method_id;

            foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $overridden_method_id) {
                if ($has_method) {
                    if (!MethodComparator::canDeclareReturnType(
                        $codebase,
                        $class_storage,
                        $defining_class_storage,
                        $storage,
                        $type,
                        $overridden_method_id,
                    )) {
                        return false;
                    }
                } elseif ($type !== null && strtolower((string) $overridden_method_id) === $method_id) {
                    $override_storage = $codebase->methods->getStorage($declaring_method_id);

                    if (!$contains_current_type || !MethodComparator::isSignatureReturnTypeContainedBy(
                        $codebase,
                        $defining_class_storage,
                        $storage,
                        $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name),
                        $class_storage,
                        $override_storage,
                        $type,
                        $override_storage->signature_return_type,
                        $class_storage->name,
                    )) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * Adds the null returned when the end of the body is reachable and a value is returned elsewhere.
     *
     * @param list<Union> $return_type_parts
     * @return list<Union>
     * @psalm-pure
     */
    public static function addImplicitNullReturn(
        array $return_type_parts,
        bool $did_explicitly_return,
        bool $end_is_reached,
    ): array {
        if ($did_explicitly_return || !$end_is_reached) {
            return $return_type_parts;
        }

        foreach ($return_type_parts as $return_type_part) {
            if (!$return_type_part->isVoid() && !$return_type_part->isNever()) {
                $return_type_parts[] = new Union([new TNull(true)]);
                break;
            }
        }

        return $return_type_parts;
    }

    /**
     * Replaces the never found when the end of the body is reachable and every return type found is never
     * (a body whose only early exit is a throw) with the void returned by the end of the body.
     *
     * @param list<Union> $return_type_parts
     * @return list<Union>
     * @psalm-pure
     */
    public static function addImplicitVoidReturn(
        array $return_type_parts,
        bool $did_explicitly_return,
        bool $end_is_reached,
    ): array {
        if (!$return_type_parts || $did_explicitly_return || !$end_is_reached) {
            return $return_type_parts;
        }

        foreach ($return_type_parts as $return_type_part) {
            if (!$return_type_part->isNever()) {
                return $return_type_parts;
            }
        }

        return [Type::getVoid()];
    }

    /**
     * @param Closure|Function_|ClassMethod|ArrowFunction $function
     * @param PhpParser\Node\Stmt[] $function_stmts
     * @param FunctionLikeAnalyzer<*> $function_like_analyzer
     * @param string[]            $compatible_method_ids
     * @param ?Union             $localized_return_type $return_type in the terms of the analysed class only, when
     *                                                  $return_type also names the templates of a trait
     * @psalm-suppress ComplexMethod Unavoidably complex method
     */
    public static function verifyReturnType(
        FunctionLike $function,
        array $function_stmts,
        SourceAnalyzer $source,
        NodeDataProvider $type_provider,
        FunctionLikeAnalyzer $function_like_analyzer,
        ?Union $return_type = null,
        ?string $fq_class_name = null,
        ?string $static_fq_class_name = null,
        ?CodeLocation $return_type_location = null,
        array $compatible_method_ids = [],
        bool $did_explicitly_return = false,
        bool $closure_inside_call = false,
        ?Union $localized_return_type = null,
    ): void {
        $suppressed_issues = $function_like_analyzer->getSuppressedIssues();
        $codebase = $source->getCodebase();
        $project_analyzer = $source->getProjectAnalyzer();

        $function_like_storage = null;

        if ($source instanceof StatementsAnalyzer) {
            $function_like_storage = $function_like_analyzer->getFunctionLikeStorage($source);
        } elseif ($source instanceof ClassAnalyzer
            || $source instanceof TraitAnalyzer
        ) {
            $function_like_storage = $function_like_analyzer->getFunctionLikeStorage();
        }

        $cased_method_id = $function_like_analyzer->getCorrectlyCasedMethodId();

        // a return type written in a trait applies to every class using it, the inferred one only to this class
        $is_in_trait = CallAnalyzer::isInTrait($source);

        // a docblock type the signature rules out, or an error in it, is reported by checkReturnType(): the body is
        // checked against what PHP enforces
        if ($return_type
            && $function_like_storage
            && $function_like_storage->signature_return_type
            && $function_like_analyzer->isDocblockReturnTypeRejected(
                $function_like_storage,
                $fq_class_name ?? $source->getFQCLN(),
            )
        ) {
            $return_type = $function_like_storage->signature_return_type;
            $localized_return_type = null;
        }

        // a value the docblock accepts as mixed still has to be what PHP enforces
        if ($return_type
            && $return_type->hasUnconstrainedMixed()
            && $function_like_storage
            && $function_like_storage->signature_return_type
        ) {
            $return_type = $function_like_storage->signature_return_type;
            $localized_return_type = null;
        }

        if (!$function->getStmts() &&
            (
                $function instanceof ClassMethod &&
                ($source instanceof InterfaceAnalyzer || $function->isAbstract())
            )
        ) {
            if (!$return_type) {
                IssueBuffer::maybeAdd(
                    new MissingReturnType(
                        'Method ' . $cased_method_id . ' does not have a return type',
                        new CodeLocation($function_like_analyzer, $function->name, null, true),
                    ),
                    $suppressed_issues,
                );
            }

            return;
        }

        $is_to_string = $function instanceof ClassMethod && strtolower($function->name->name) === '__tostring';

        if ($function instanceof ClassMethod
            && str_starts_with($function->name->name, '__')
            && !$is_to_string
            && !$return_type
        ) {
            // do not check __construct, __set, __get, __call etc.
            return;
        }

        if (!$return_type_location) {
            $return_type_location = new CodeLocation(
                $function_like_analyzer,
                $function instanceof Closure || $function instanceof ArrowFunction ? $function : $function->name,
            );
        }

        // what the code that wasn't analysed returns or yields isn't known
        if ($return_type && $function_like_analyzer->analysis_stopped) {
            return;
        }

        $control_actions = ScopeAnalyzer::getControlActions(
            $function_stmts,
            $type_provider,
            [],
            false,
            true,
        );

        // return_is_exit only tells a return from an exit, not whether the end is reached
        $end_is_reached = in_array(ScopeAnalyzer::ACTION_NONE, $control_actions, true);

        $has_yield = $function_like_storage !== null && $function_like_storage->has_yield;

        $yield_types = [];

        $inferred_return_type_parts = ReturnTypeCollector::getReturnTypes(
            $codebase,
            $type_provider,
            $function_stmts,
            $yield_types,
            $has_yield,
            $function_like_analyzer->has_unanalyzed_code,
        );

        $generator_type = $has_yield
            ? ReturnTypeCollector::getGeneratorType(
                $codebase,
                $inferred_return_type_parts,
                $yield_types,
                $end_is_reached,
            )
            : null;

        if ($inferred_return_type_parts === []) {
            $did_explicitly_return = true;
        }

        if (!$has_yield && (!$return_type || $return_type->from_docblock)) {
            $inferred_return_type_parts = self::addImplicitNullReturn(
                $inferred_return_type_parts,
                $did_explicitly_return,
                $end_is_reached,
            );
        }

        $function_always_exits = $control_actions === [ScopeAnalyzer::ACTION_END];

        $function_returns_implicitly = (bool) array_diff(
            $control_actions,
            [ScopeAnalyzer::ACTION_END, ScopeAnalyzer::ACTION_RETURN],
        );

        $missing_return_message = $return_type
            ? self::getMissingReturnMessage(
                $return_type,
                $has_yield,
                $cased_method_id,
                $inferred_return_type_parts !== [],
                $function_returns_implicitly,
                $function_always_exits,
            )
            : null;

        if ($missing_return_message !== null) {
            IssueBuffer::maybeAdd(
                new InvalidReturnType($missing_return_message, $return_type_location),
                $suppressed_issues,
            );

            return;
        }

        // only now after non-implicit things are checked
        if ($function_returns_implicitly) {
            $inferred_return_type_parts[] = Type::getVoid();
        }

        // void + never = null, so we need to check this separately
        $may_not_return = $function_always_exits || array_any(
            $inferred_return_type_parts,
            static fn(Union $union_type): bool => $union_type->explicit_never,
        );

        // we filter TNever that have no bearing on the return type
        if (count($inferred_return_type_parts) > 1) {
            $inferred_return_type_parts = array_filter(
                $inferred_return_type_parts,
                static fn(Union $union_type): bool => !$union_type->isNever(),
            );
        }
        $inferred_return_type_parts = array_values($inferred_return_type_parts);

        $inferred_return_type = $inferred_return_type_parts !== []
            ? Type::combineUnionTypeArray($inferred_return_type_parts, $codebase)
            : Type::getVoid();

        if ($function_always_exits) {
            $inferred_return_type = Type::getNever();
        }

        if ($generator_type) {
            $inferred_return_type = $generator_type;
        }

        $unsafe_return_type = false;

        // prevent any return types that do not return a value from being used in PHP typehints
        if ($codebase->alter_code
            && $inferred_return_type->isNullable()
            && !$has_yield
        ) {
            foreach ($inferred_return_type_parts as $inferred_return_type_part) {
                if ($inferred_return_type_part->isVoid()) {
                    $unsafe_return_type = true;
                    break;
                }
            }
        }

        $inferred_return_type = TypeExpander::expandUnion(
            $codebase,
            $inferred_return_type,
            $source->getFQCLN(),
            $source->getFQCLN(),
            $source->getParentFQCLN(),
        );

        if ($is_to_string) {
            self::verifyToString(
                $source,
                $inferred_return_type,
                $cased_method_id,
                $return_type_location,
                $suppressed_issues,
            );

            return;
        }

        // Psalter can be given a path with ignored files, and a method may come from an ignored trait
        $write_return_type = static function (
            Union $type,
            bool $docblock_only = false,
        ) use (
            $codebase,
            $function,
            $function_like_storage,
            $function_stmts,
            $has_yield,
            $project_analyzer,
            $source,
            $unsafe_return_type,
        ): bool {
            if ($codebase->config->mustBeIgnored($source->getFilePath())) {
                return true;
            }

            // PHP checks the returns that are never reached too. One with a value often means that a wrong docblock
            // elsewhere makes it unreachable, so void and never are not written in the docblock either.
            if (!$has_yield) {
                $returns = ReturnVisitor::visit($function_stmts);

                if ($returns->returns_a_value
                    // PHP accepts never for an arrow function, whose body is a return here
                    && ($type->isVoid() || ($type->isNever() && !$function instanceof ArrowFunction))
                ) {
                    return false;
                }

                $docblock_only = $docblock_only || ($returns->returns_without_value && !$type->isVoid());
            }

            return self::addOrUpdateReturnType(
                $function,
                $project_analyzer,
                $type,
                $source,
                $docblock_only || self::isDocblockOnlyFix($project_analyzer, $unsafe_return_type, $type),
                $function_like_storage,
            );
        };

        if (!$return_type) {
            if ($function instanceof Closure || $function instanceof ArrowFunction) {
                if (!$closure_inside_call || $inferred_return_type->isMixed()) {
                    if (!$is_in_trait && $codebase->shouldFixIssueType(
                        'MissingClosureReturnType',
                        $source->getFilePath(),
                        $suppressed_issues,
                    )
                    ) {
                        if ($inferred_return_type->hasMixed() || $inferred_return_type->isNull()) {
                            return;
                        }

                        $write_return_type($inferred_return_type);

                        return;
                    }

                    IssueBuffer::maybeAdd(
                        new MissingClosureReturnType(
                            'Closure does not have a return type, expecting ' . $inferred_return_type->getId(),
                            new CodeLocation($function_like_analyzer, $function, null, true),
                        ),
                        $suppressed_issues,
                        !$inferred_return_type->hasMixed() && !$inferred_return_type->isNull(),
                    );
                }

                return;
            }

            if (!$is_in_trait
                && $codebase->shouldFixIssueType('MissingReturnType', $source->getFilePath(), $suppressed_issues)
                && self::containsOverrideReturnTypes($codebase, $function_like_storage, $inferred_return_type)
            ) {
                if ($inferred_return_type->hasMixed() || $inferred_return_type->isNull()) {
                    return;
                }

                if ($write_return_type(
                    $inferred_return_type,
                    $compatible_method_ids !== [] || !$did_explicitly_return,
                )) {
                    return;
                }
            }

            IssueBuffer::maybeAdd(
                new MissingReturnType(
                    'Method ' . $cased_method_id . ' does not have a return type' .
                      (!$inferred_return_type->hasMixed() ? ', expecting ' . $inferred_return_type->getId() : ''),
                    new CodeLocation($function_like_analyzer, $function->name, null, true),
                ),
                $suppressed_issues,
                !$inferred_return_type->hasMixed() && !$inferred_return_type->isNull(),
            );

            return;
        }

        $self_fq_class_name = $fq_class_name ?: $source->getFQCLN();

        $parent_class = null;

        $classlike_storage = null;

        if ($self_fq_class_name) {
            $classlike_storage = $codebase->classlike_storage_provider->get($self_fq_class_name);
            $parent_class = $classlike_storage->parent_class;
        }

        $final = ($function_like_storage instanceof MethodStorage && $function_like_storage->final)
            || ($classlike_storage && $classlike_storage->final);

        $expand_declared = static fn(Union $type): Union => TypeExpander::expandUnion(
            $codebase,
            $type,
            $self_fq_class_name,
            $static_fq_class_name,
            $parent_class,
            true,
            true,
            $final,
        );

        // passing it through fleshOutTypes eradicates errant $ vars
        $declared_return_type = $expand_declared($return_type);

        // a conditional return type with a mixed branch
        if ($declared_return_type->hasUnconstrainedMixed()
            && $function_like_storage
            && $function_like_storage->signature_return_type
            && !$function_like_storage->signature_return_type->hasUnconstrainedMixed()
        ) {
            $declared_return_type = $expand_declared($function_like_storage->signature_return_type);
            $localized_return_type = null;
        }

        if ((!$inferred_return_type_parts
                || ($inferred_return_type->isVoid()
                    && $function_returns_implicitly
                    && count($inferred_return_type_parts) === 1)
            )
            && !$inferred_return_type->isNever()
            && !$has_yield
        ) {
            if (($declared_return_type->isVoid() && !$declared_return_type->explicit_never)
                || $declared_return_type->isNever()
            ) {
                return;
            }

            if (ScopeAnalyzer::onlyThrowsOrExits($type_provider, $function_stmts)) {
                // if there's a single throw statement, it's presumably an exception saying this method is not to be
                // used
                return;
            }

            if ($codebase->shouldFixIssueType('InvalidReturnType', $source->getFilePath(), $suppressed_issues)
                && self::containsOverrideReturnTypes($codebase, $function_like_storage, Type::getVoid())
                && $write_return_type(Type::getVoid(), $compatible_method_ids !== [])
            ) {
                return;
            }

            // without a return the function gives null, which a docblock type that is nullable or mixed allows
            if (!$declared_return_type->isVoid()
                && (!$declared_return_type->from_docblock
                    || (!$declared_return_type->isNullable() && !$declared_return_type->isVanillaMixed()))
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidReturnType(
                        'No return statements were found for method ' . $cased_method_id .
                            ' but return type \'' . $declared_return_type->getId() . '\' was expected',
                        $return_type_location,
                    ),
                    $suppressed_issues,
                    true,
                );
            } elseif ($declared_return_type->explicit_never
                && !in_array(ScopeAnalyzer::ACTION_END, $control_actions, true)
            ) {
                IssueBuffer::maybeAdd(
                    new MoreSpecificReturnType(
                        'The declared return type \'' . $declared_return_type->getId() . '|never\' for '
                        . $cased_method_id . ' is more specific than the inferred return type '
                        . '\'' . $inferred_return_type->getId() . '\'',
                        $return_type_location,
                    ),
                    $suppressed_issues,
                );
            }

            return;
        }

        if (!$declared_return_type->hasMixed()) {
            if ($inferred_return_type->isVoid()
                && $declared_return_type->isVoid()
                && !$declared_return_type->explicit_never
            ) {
                return;
            }

            if ($inferred_return_type->hasMixed()) {
                return;
            }

            $union_comparison_results = new TypeComparisonResult();

            if ($declared_return_type->explicit_never && !$may_not_return) {
                if (IssueBuffer::accepts(
                    new MoreSpecificReturnType(
                        'The declared return type \'' . $declared_return_type->getId() . '|never\' for '
                        . $cased_method_id . ' is more specific than the inferred return type '
                        . '\'' . $inferred_return_type->getId() . '\'',
                        $return_type_location,
                    ),
                    $suppressed_issues,
                )) {
                    return;
                }
            }

            // never is a subtype of void: a void function that never ends (an infinite loop, an exit) is correct
            if (!$declared_return_type->isNever()
                && !$declared_return_type->isVoid()
                && $function_always_exits
                // a generator function returns its Generator even if its body never ends
                && !$has_yield
                // never return type only available from PHP 8.1 in non-docblock
                && ($declared_return_type->from_docblock || $codebase->analysis_php_version_id >= 8_01_00)
                // no error for single throw, as extending a class might not work without errors
                // https://3v4l.org/vCSF4#v8.1.12
                && !ScopeAnalyzer::onlyThrows($function_stmts)
                // a method a child class may override must not be given the type of its stub implementation
                && !self::isOverridable($codebase, $function_like_storage, $static_fq_class_name ?? $fq_class_name)
            ) {
                if ($codebase->shouldFixIssueType('InvalidReturnType', $source->getFilePath(), $suppressed_issues)
                    && $write_return_type(Type::getNever())
                ) {
                    return;
                }

                IssueBuffer::maybeAdd(
                    new InvalidReturnType(
                        'The declared return type \''
                        . $declared_return_type->getId()
                        . '\' for ' . $cased_method_id
                        . ' is incorrect, got \'never\'',
                        $return_type_location,
                    ),
                    $suppressed_issues,
                    true,
                );

                return;
            }

            // the purity of the generator a generator function-like returns is the declared one:
            // what its body does is checked on its own
            if ($has_yield) {
                $declared_purity = IterationPurity::getBoundPurity($declared_return_type);

                if ($declared_purity !== null) {
                    $inferred_return_type = IterationPurity::bindGenerators($inferred_return_type, $declared_purity);
                }
            }

            $type_match_found = UnionTypeComparator::isContainedBy(
                $codebase,
                $inferred_return_type,
                $declared_return_type,
                true,
                true,
                $union_comparison_results,
            );

            if ($union_comparison_results->to_string_cast
                && !$declared_return_type->from_docblock
                && DeclareAnalyzer::declaresStrictTypes($codebase, $source->getFilePath())
            ) {
                // under strict_types, an object fits a native type neither through __toString nor through a coercion
                // of the cast string
                $union_comparison_results->to_string_cast = false;
                $union_comparison_results->type_coerced = false;
                $type_match_found = false;
            }

            if (!$type_match_found) {
                $inferred_return_type_id = TypeVariableResolver::resolveForMessage($inferred_return_type, $codebase)
                    ->getId();

                // is the declared return type more specific than the inferred one?
                if ($union_comparison_results->type_coerced) {
                    if (!$union_comparison_results->type_coerced_from_mixed
                        || !$union_comparison_results->type_coerced_from_as_mixed
                    ) {
                        $before = 'The declared return type \'' . $declared_return_type->getId() . '\' for '
                            . $cased_method_id . ' is more specific than the inferred return type \'';
                        $explanation = MismatchReasonPrinter::explain(
                            $codebase,
                            $inferred_return_type,
                            $declared_return_type,
                        );
                        $message = $before . $inferred_return_type_id . '\'' . $explanation->lines;

                        if (IssueBuffer::accepts(
                            TypeMismatchReporter::explained(
                                $union_comparison_results->type_coerced_from_mixed
                                    ? new MixedReturnTypeCoercion($message, $return_type_location)
                                    : new MoreSpecificReturnType($message, $return_type_location),
                                $explanation,
                                $before,
                                '\'',
                            ),
                            $suppressed_issues,
                        )) {
                            return;
                        }
                    }
                } elseif (($declared_return_type->explicit_never === false || !$declared_return_type->isNull())
                    && (
                        !$declared_return_type->isNullable()
                        // a `return;` in a trait or a child class, whose nullable type may be inherited
                        || !$inferred_return_type->isVoid()
                        || ($parent_class === null && $self_fq_class_name === $source->getFQCLN())
                    )
                ) {
                    if (!$is_in_trait
                        && $codebase->shouldFixIssueType(
                            'InvalidReturnType',
                            $source->getFilePath(),
                            $suppressed_issues,
                        )
                        && self::containsOverrideReturnTypes($codebase, $function_like_storage, $inferred_return_type)
                        && !self::nativeReturnTypeCoercesInferredType(
                            $codebase,
                            $function_like_storage?->signature_return_type,
                            $inferred_return_type,
                            $source,
                        )
                        && $write_return_type($inferred_return_type)
                    ) {
                        return;
                    }

                    $before = 'The declared return type \'' . $declared_return_type->getId()
                        . '\' for ' . $cased_method_id . ' is incorrect, got \'';
                    $explanation = MismatchReasonPrinter::explain(
                        $codebase,
                        $inferred_return_type,
                        $declared_return_type,
                    );

                    if (IssueBuffer::accepts(
                        TypeMismatchReporter::explained(
                            new InvalidReturnType(
                                $before . $inferred_return_type_id . '\'' . $explanation->lines,
                                $return_type_location,
                            ),
                            $explanation,
                            $before,
                            '\'',
                        ),
                        $suppressed_issues,
                        true,
                    )) {
                        return;
                    }
                }
            } elseif ($codebase->alter_code) {
                if (self::canBeNarrowed($source, $function_like_storage)
                    && $codebase->shouldFixIssueType(
                        'LessSpecificReturnType',
                        $source->getFilePath(),
                        $suppressed_issues,
                    )
                    && self::isMoreSpecificThanDeclared($codebase, $inferred_return_type, $declared_return_type)
                ) {
                    $write_return_type($inferred_return_type, $compatible_method_ids !== []);
                }
            } elseif (self::checksForLessSpecificType(
                $codebase,
                $function,
                $source,
                $function_like_storage,
                $compatible_method_ids,
            )
                && (Config::getInstance()->restrict_return_types
                    || (!$inferred_return_type->isNullable() && $declared_return_type->isNullable())
                    || (!$inferred_return_type->isFalsable() && $declared_return_type->isFalsable()))
                && self::isMoreSpecificThanDeclared($codebase, $inferred_return_type, $declared_return_type)
            ) {
                if (IssueBuffer::accepts(
                    new LessSpecificReturnType(
                        'The inferred return type \''
                            . $inferred_return_type->getId()
                            . '\' for ' . $cased_method_id
                            . ' is more specific than the declared return type \''
                            . $declared_return_type->getId() . '\'',
                        $return_type_location,
                    ),
                    $suppressed_issues,
                    self::canBeNarrowed($source, $function_like_storage),
                )) {
                    return;
                }
            }

            if ($union_comparison_results->to_string_cast) {
                IssueBuffer::maybeAdd(
                    new ImplicitToStringCast(
                        'The declared return type for ' . $cased_method_id . ' expects \'' .
                        $declared_return_type->getId() . '\', ' . '\'' . $inferred_return_type->getId() .
                        '\' provided with a __toString method',
                        $return_type_location,
                    ),
                    $suppressed_issues,
                );
            }

            if (!$inferred_return_type->ignore_nullable_issues
                && $inferred_return_type->isNullable()
                // the body of a trait method may return the null its type names, whatever the class gives the templates
                && !isset($declared_return_type->getAtomicTypes()['null'])
                // a mixed template of the trait in the declared type would turn the nullable check off
                && ($nullable_declared_return_type = $localized_return_type === null
                    ? $declared_return_type
                    : $expand_declared($localized_return_type))
                && !$nullable_declared_return_type->isNullable()
                && !$nullable_declared_return_type->hasUnconstrainedMixedTemplate()
                && !$nullable_declared_return_type->isVoid()
            ) {
                if (!$is_in_trait
                    && $codebase->shouldFixIssueType(
                        'InvalidNullableReturnType',
                        $source->getFilePath(),
                        $suppressed_issues,
                    )
                    && self::containsOverrideReturnTypes($codebase, $function_like_storage, $inferred_return_type)
                    && !$inferred_return_type->isNull()
                    && $write_return_type($inferred_return_type)
                ) {
                    return;
                }

                if (IssueBuffer::accepts(
                    new InvalidNullableReturnType(
                        'The declared return type \'' . $nullable_declared_return_type->getId() . '\' for '
                            . $cased_method_id . ' is not nullable, but \''
                            . TypeVariableResolver::resolveForMessage($inferred_return_type, $codebase)->getId()
                            . '\' contains null',
                        $return_type_location,
                    ),
                    $suppressed_issues,
                    !$inferred_return_type->isNull(),
                )) {
                    return;
                }
            }

            if (!$inferred_return_type->ignore_falsable_issues
                && $inferred_return_type->isFalsable()
                && !$declared_return_type->isFalsable()
                // true does not accept false
                && !isset($declared_return_type->getAtomicTypes()['bool'])
                && !$declared_return_type->hasScalar()
            ) {
                if (!$is_in_trait
                    && $codebase->shouldFixIssueType(
                        'InvalidFalsableReturnType',
                        $source->getFilePath(),
                        $suppressed_issues,
                    )
                    && self::containsOverrideReturnTypes($codebase, $function_like_storage, $inferred_return_type)
                    && $write_return_type($inferred_return_type)
                ) {
                    return;
                }

                IssueBuffer::maybeAdd(
                    new InvalidFalsableReturnType(
                        'The declared return type \'' . $declared_return_type->getId() . '\' for ' . $cased_method_id .
                            ' does not allow false, but \''
                            . TypeVariableResolver::resolveForMessage($inferred_return_type, $codebase)->getId()
                            . '\' contains false',
                        $return_type_location,
                    ),
                    $suppressed_issues,
                    true,
                );
            }
        }
    }

    /**
     * What is wrong with the way the body ends for a function that declares $return_type, null if nothing is
     *
     * @psalm-pure
     */
    private static function getMissingReturnMessage(
        Union $return_type,
        bool $has_yield,
        string $cased_method_id,
        bool $returns_explicitly,
        bool $returns_implicitly,
        bool $always_exits,
    ): ?string {
        /** @psalm-suppress PossiblyUndefinedStringArrayOffset */
        if ($returns_implicitly
            && !$has_yield
            && !$return_type->isVoid()
            && !$return_type->isNever()
            && (!$return_type->from_docblock
                || ($return_type->isNullable()
                    && !$return_type->hasTemplate()
                    && !$return_type->getAtomicTypes()['null']->from_docblock
                )
            )
        ) {
            return 'Not all code paths of ' . $cased_method_id . ' end in a return statement, return type '
                . $return_type->getId() . ' expected';
        }

        if ($returns_implicitly
            && $returns_explicitly
            && $has_yield
            && ($generator_return_type = self::getGeneratorReturnType($return_type))
            && !$generator_return_type->isVoid()
            && !$generator_return_type->isNever()
            && !$generator_return_type->isNullable()
            && !$generator_return_type->hasMixed()
        ) {
            return 'Not all code paths of ' . $cased_method_id . ' end in a return statement, the generator '
                . 'return type ' . $generator_return_type->getId() . ' expected';
        }

        if (!$always_exits && !$has_yield && $return_type->isNever()) {
            return $cased_method_id . ' is not expected to return, but it does, either implicitly or explicitly';
        }

        return null;
    }

    /**
     * @param array<string> $suppressed_issues
     */
    private static function verifyToString(
        SourceAnalyzer $source,
        Union $inferred_return_type,
        string $cased_method_id,
        CodeLocation $return_type_location,
        array $suppressed_issues,
    ): void {
        $codebase = $source->getCodebase();
        $union_comparison_results = new TypeComparisonResult();
        if (!$inferred_return_type->hasMixed() &&
            !UnionTypeComparator::isContainedBy(
                $codebase,
                $inferred_return_type,
                Type::getString(),
                $inferred_return_type->ignore_nullable_issues,
                $inferred_return_type->ignore_falsable_issues,
                $union_comparison_results,
            )
        ) {
            if (IssueBuffer::accepts(
                new InvalidToString(
                    '__toString methods must return a string, ' . $inferred_return_type->getId() . ' returned',
                    $return_type_location,
                ),
                $suppressed_issues,
            )) {
                return;
            }
        }

        if ($union_comparison_results->to_string_cast) {
            IssueBuffer::maybeAdd(
                // under strict_types, the string return type of __toString does not cast an object to string
                DeclareAnalyzer::declaresStrictTypes($codebase, $source->getFilePath())
                    ? new InvalidToString(
                        '__toString methods must return a string, ' . $inferred_return_type->getId() . ' returned',
                        $return_type_location,
                    )
                    : new ImplicitToStringCast(
                        'The declared return type for ' . $cased_method_id . ' expects string, ' .
                        '\'' . $inferred_return_type->getId() . '\' provided with a __toString method',
                        $return_type_location,
                    ),
                $suppressed_issues,
            );
        }
    }

    /**
     * @param Closure|Function_|ClassMethod|ArrowFunction $function
     * @param FunctionLikeAnalyzer<*> $function_like_analyzer
     */
    public static function checkReturnType(
        FunctionLike $function,
        ProjectAnalyzer $project_analyzer,
        FunctionLikeAnalyzer $function_like_analyzer,
        FunctionLikeStorage $storage,
        Context $context,
    ): void {
        $codebase = $project_analyzer->getCodebase();

        if (!$storage->return_type || !$storage->return_type_location) {
            return;
        }

        TypeChecker::checkDeferredIntersections(
            $storage->return_type,
            $function_like_analyzer,
            $storage->return_type_location,
            $storage->suppressed_issues,
            $context,
        );

        $parent_class = null;

        $classlike_storage = null;

        if ($context->self) {
            $classlike_storage = $codebase->classlike_storage_provider->get($context->self);
            $parent_class = $classlike_storage->parent_class;
        }

        if (!$storage->signature_return_type || $storage->signature_return_type === $storage->return_type) {
            foreach ($storage->return_type->getAtomicTypes() as $type) {
                if ($type instanceof TNamedObject
                    && 'parent' === $type->value
                    && null === $parent_class
                ) {
                    IssueBuffer::maybeAdd(
                        new InvalidParent(
                            'Cannot use parent as a return type when class has no parent',
                            $storage->return_type_location,
                        ),
                        $storage->suppressed_issues,
                    );

                    return;
                }
            }

            $fleshed_out_return_type = TypeExpander::expandUnion(
                $codebase,
                $storage->return_type,
                $classlike_storage->name ?? null,
                $classlike_storage->name ?? null,
                $parent_class,
                true,
                true,
            );

            self::checkConditionTypes(
                $storage->return_type,
                $function_like_analyzer,
                $classlike_storage,
                $parent_class,
                $storage,
                $context,
            );

            /** @psalm-suppress UnusedMethodCall Actually generates issues */
            self::checkTypeAsReturned(
                $fleshed_out_return_type,
                $function_like_analyzer,
                $storage->return_type_location,
                $storage->suppressed_issues,
                false,
                $context,
            );

            return;
        }

        $fleshed_out_signature_type = self::expandSignatureType(
            $codebase,
            $storage->signature_return_type,
            $classlike_storage,
        );

        if ($fleshed_out_signature_type->check(
            $function_like_analyzer,
            $storage->signature_return_type_location ?: $storage->return_type_location,
            $storage->suppressed_issues,
            [],
            false,
        ) === false) {
            return;
        }

        if ($function instanceof Closure || $function instanceof ArrowFunction) {
            return;
        }

        try {
            $fleshed_out_return_type = self::expandDocblockType($codebase, $storage->return_type, $classlike_storage);
        } catch (UnresolvableConstantException $e) {
            IssueBuffer::maybeAdd(
                new UnresolvableConstant(
                    "Could not resolve constant {$e->class_name}::{$e->const_name}",
                    $storage->return_type_location,
                ),
                $storage->suppressed_issues,
            );
            $fleshed_out_return_type = $storage->return_type;
        }

        $conditions_valid = self::checkConditionTypes(
            $storage->return_type,
            $function_like_analyzer,
            $classlike_storage,
            $parent_class,
            $storage,
            null,
        );

        if (!self::checkTypeAsReturned(
            $fleshed_out_return_type,
            $function_like_analyzer,
            $storage->return_type_location,
            $storage->suppressed_issues,
            $storage instanceof MethodStorage && $storage->inherited_return_type,
            null,
        ) || !$conditions_valid) {
            return;
        }

        if ($classlike_storage) {
            $fleshed_out_return_type = self::replaceClassTemplates(
                $codebase,
                $classlike_storage,
                strtolower($function->name->name),
                $fleshed_out_return_type,
            );
        }

        if (!self::isContainedBySignatureType($codebase, $fleshed_out_return_type, $fleshed_out_signature_type)) {
            if ($codebase->shouldFixIssueType(
                'MismatchingDocblockReturnType',
                $function_like_analyzer->getFilePath(),
                $storage->suppressed_issues,
            )
            ) {
                self::addOrUpdateReturnType(
                    $function,
                    $project_analyzer,
                    $storage->signature_return_type,
                    $function_like_analyzer->getSource(),
                    signature_return_type: $storage->signature_return_type,
                );

                return;
            }

            IssueBuffer::maybeAdd(
                new MismatchingDocblockReturnType(
                    'Docblock has incorrect return type \'' . $storage->return_type->getId() .
                        '\', should be \'' . $storage->signature_return_type->getId() . '\'',
                    $storage->return_type_location,
                ),
                $storage->suppressed_issues,
                true,
            );
        }
    }

    /**
     * Whether the docblock return type of a function-like is ruled out by its signature type, which is reported as a
     * MismatchingDocblockReturnType, unless an error in the docblock type is reported instead (a missing class): the
     * docblock type is then rejected and the signature type is the declared one.
     * That is only where checkReturnType() reports it: not for a closure or an arrow function.
     */
    public static function isDocblockReturnTypeRejected(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        ?string $self_class,
        bool $is_closure,
    ): bool {
        if ($is_closure
            || !$storage->return_type
            || !$storage->return_type_location
            || !$storage->signature_return_type
            || $storage->signature_return_type === $storage->return_type
        ) {
            return false;
        }

        $classlike_storage = $self_class !== null ? $codebase->classlike_storage_provider->get($self_class) : null;
        $signature_type = self::expandSignatureType($codebase, $storage->signature_return_type, $classlike_storage);

        try {
            $return_type = self::expandDocblockType($codebase, $storage->return_type, $classlike_storage);
        } catch (UnresolvableConstantException) {
            return false;
        }

        if ($classlike_storage && $storage->cased_name !== null) {
            $return_type = self::replaceClassTemplates(
                $codebase,
                $classlike_storage,
                strtolower($storage->cased_name),
                $return_type,
            );
        }

        return !self::isContainedBySignatureType($codebase, $return_type, $signature_type);
    }

    private static function expandSignatureType(
        Codebase $codebase,
        Union $signature_type,
        ?ClassLikeStorage $class_storage,
    ): Union {
        return TypeExpander::expandUnion(
            $codebase,
            $signature_type,
            $class_storage?->name,
            $class_storage?->name,
            $class_storage?->parent_class,
            true,
            false,
            $class_storage->final ?? false,
        );
    }

    /**
     * @throws UnresolvableConstantException
     */
    private static function expandDocblockType(
        Codebase $codebase,
        Union $return_type,
        ?ClassLikeStorage $class_storage,
    ): Union {
        return TypeExpander::expandUnion(
            $codebase,
            $return_type,
            $class_storage?->name,
            $class_storage?->name,
            $class_storage?->parent_class,
            evaluate_conditional_types: true,
            throw_on_unresolvable_constant: true,
        );
    }

    /**
     * Replaces the templates of the classes $class_storage extends with the types it gives them
     *
     * @param lowercase-string $method_name_lc
     */
    private static function replaceClassTemplates(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $method_name_lc,
        Union $type,
    ): Union {
        $class_template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $class_storage,
            $class_storage,
            $method_name_lc,
            new TNamedObject($class_storage->name),
            true,
        );

        if ($class_template_params === null || $class_template_params === []) {
            return $type;
        }

        return TemplateStandinTypeReplacer::replace(
            $type,
            new TemplateResult($class_template_params, []),
            $codebase,
            null,
            null,
            null,
        );
    }

    private static function isContainedBySignatureType(
        Codebase $codebase,
        Union $return_type,
        Union $signature_type,
    ): bool {
        $union_comparison_result = new TypeComparisonResult();

        return UnionTypeComparator::isContainedBy(
            $codebase,
            $return_type,
            $signature_type,
            false,
            false,
            $union_comparison_result,
        ) || ($union_comparison_result->type_coerced_from_mixed
            // a function that may not return a value can't return a mixed one
            && !$signature_type->isVoid()
            && !$signature_type->isNever());
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isDocblockOnlyFix(
        ProjectAnalyzer $project_analyzer,
        bool $unsafe_return_type,
        Union $inferred_return_type,
    ): bool {
        return ($project_analyzer->only_replace_php_types_with_non_docblock_types || $unsafe_return_type)
            && $inferred_return_type->from_docblock;
    }

    /**
     * Whether the inferred return type is narrower than the declared one, which it is contained by
     */
    private static function isMoreSpecificThanDeclared(
        Codebase $codebase,
        Union $inferred_return_type,
        Union $declared_return_type,
    ): bool {
        return !UnionTypeComparator::isContainedBy(
            $codebase,
            $declared_return_type,
            // a docblock can't name a generated template, only its bound
            TemplateInferredTypeReplacer::replaceGeneratedTemplates($inferred_return_type, $codebase),
            false,
            false,
        );
    }

    /**
     * A return type written in a trait applies to every class using it, the inferred one only to this class
     */
    private static function canBeNarrowed(SourceAnalyzer $source, ?FunctionLikeStorage $function_like_storage): bool
    {
        return !CallAnalyzer::isInTrait($source)
            && !($function_like_storage instanceof MethodStorage
                && ($function_like_storage->inheritdoc
                    // an override may return any value of the declared type
                    || $function_like_storage->overridden_somewhere));
    }

    /**
     * Whether a declared return type wider than the inferred one is reported as LessSpecificReturnType
     *
     * @param Closure|Function_|ClassMethod|ArrowFunction $function
     * @param string[] $compatible_method_ids
     * @psalm-capabilities read-props
     */
    private static function checksForLessSpecificType(
        Codebase $codebase,
        FunctionLike $function,
        SourceAnalyzer $source,
        ?FunctionLikeStorage $function_like_storage,
        array $compatible_method_ids,
    ): bool {
        if ($function instanceof Closure
            && $function->getAttribute(ClassAnalyzer::PROPERTY_HOOK_ATTRIBUTE) !== null
        ) {
            // a property hook returns the type of its property, which other hooks and writes share
            return false;
        }

        if ($function instanceof Function_
            || $function instanceof Closure
            || $function instanceof ArrowFunction
            || $function->isPrivate()
        ) {
            return true;
        }

        if (!$function_like_storage instanceof MethodStorage) {
            return false;
        }

        return ($compatible_method_ids === []
                && self::cannotBeOverridden($codebase, $function, $function_like_storage))
            || ($source instanceof StatementsAnalyzer && !$function_like_storage->overridden_somewhere);
    }

    /**
     * @param Closure|Function_|ClassMethod|ArrowFunction $function
     * @return bool false if the type is not written: PHP would not load the class with it, or it names a class that
     *              does not exist and contradicts the native type
     */
    private static function addOrUpdateReturnType(
        FunctionLike $function,
        ProjectAnalyzer $project_analyzer,
        Union $inferred_return_type,
        StatementsSource $source,
        bool $docblock_only = false,
        ?FunctionLikeStorage $function_like_storage = null,
        ?Union $signature_return_type = null,
    ): bool {
        if ($function->getAttribute(ClassAnalyzer::PROPERTY_HOOK_ATTRIBUTE) !== null) {
            // a property hook cannot declare a return type
            return false;
        }

        $codebase = $project_analyzer->getCodebase();
        $inferred_return_type = TemplateInferredTypeReplacer::getWritableType($inferred_return_type, $codebase);

        if ($inferred_return_type === null) {
            return true;
        }

        $signature_return_type ??= $function_like_storage?->signature_return_type;

        $is_final = true;
        $fqcln = $source->getFQCLN();

        if ($fqcln !== null && $function instanceof ClassMethod) {
            $class_storage = $codebase->classlike_storage_provider->get($fqcln);
            $is_final = $function->isFinal() || $class_storage->final;
        }

        $allow_native_type = !$docblock_only
            && $codebase->analysis_php_version_id >= 7_00_00
            && ($codebase->allow_backwards_incompatible_changes || $is_final);

        $php_type = null;

        if ($allow_native_type) {
            $php_type = $inferred_return_type->toPhpString(
                $source->getNamespace(),
                $source->getAliasedClassesFlipped(),
                $fqcln,
                $codebase->analysis_php_version_id,
            );

            $names_missing_class = $php_type !== null && self::namesMissingClass(
                $codebase,
                self::getNativeType($codebase, $inferred_return_type, $fqcln),
                $signature_return_type,
            );

            if ($names_missing_class) {
                $php_type = null;
            }

            // an empty string removes the native type
            if ($php_type === null
                && !self::isAcceptedAsIs(
                    $codebase,
                    $inferred_return_type,
                    $signature_return_type,
                    $source,
                )
            ) {
                if ($names_missing_class && $signature_return_type !== null) {
                    return false;
                }

                $php_type = '';
            }

            [$php_type, $native_type] = self::checkMagicMethodReturnType(
                $function,
                $codebase,
                $source,
                $inferred_return_type,
                $php_type,
            );

            if ($function_like_storage instanceof MethodStorage
                && $php_type !== null
                && ($php_type !== '' || $signature_return_type !== null)
                && !self::canDeclareNativeType(
                    $codebase,
                    $function_like_storage,
                    $native_type,
                )
            ) {
                return false;
            }
        }

        $manipulator = FunctionDocblockManipulator::getForFunction(
            $project_analyzer,
            $source->getFilePath(),
            $function,
        );

        $manipulator->setReturnType(
            $php_type,
            $inferred_return_type->toNamespacedString(
                $source->getNamespace(),
                $source->getAliasedClassesFlipped(),
                $fqcln,
                false,
            ),
            $inferred_return_type->toNamespacedString(
                $source->getNamespace(),
                $source->getAliasedClassesFlipped(),
                $fqcln,
                true,
            ),
            $inferred_return_type->canBeFullyExpressedInPhp($codebase->analysis_php_version_id),
            $signature_return_type?->toPhpString(
                $source->getNamespace(),
                $source->getAliasedClassesFlipped(),
                $fqcln,
                $codebase->analysis_php_version_id,
            ),
        );

        return true;
    }

    /**
     * @return array{?string, ?Union} the declaration to write and the type to check against other methods
     */
    private static function checkMagicMethodReturnType(
        FunctionLike $function,
        Codebase $codebase,
        StatementsSource $source,
        Union $inferred_return_type,
        ?string $php_type,
    ): array {
        if (!$function instanceof ClassMethod || $php_type === null || $php_type === '') {
            return [$php_type, null];
        }

        $name = $function->name->toLowerString();
        $php_version = $codebase->analysis_php_version_id;
        if ($name === '__destruct' || ($name === '__clone' && $php_version < 8_00_00)) {
            return [null, null];
        }

        // PHP 8.0 added the checks of the other magic methods
        $required_type = $php_version < 8_00_00 ? null : match ($name) {
            '__isset' => Type::getBool(),
            '__unset', '__set', '__unserialize', '__wakeup', '__clone' => Type::getVoid(),
            '__tostring' => Type::getString(),
            '__serialize', '__sleep' => Type::getArray(),
            '__debuginfo' => new Union([Type::getArrayAtomic(), new TNull()]),
            '__set_state' => Type::getObject(),
            default => null,
        };

        $native_type = self::getNativeType($codebase, $inferred_return_type, $source->getFQCLN());
        if ($required_type === null || self::isAcceptedAsIs($codebase, $native_type, $required_type, $source)) {
            return [$php_type, $native_type];
        }

        if (self::isAcceptedAsIs($codebase, $inferred_return_type, $required_type, $source)) {
            return [$required_type->toPhpString(null, [], null, $php_version), $required_type];
        }

        return [null, null];
    }

    /**
     * The native type written for $type, which may be wider: `array` for a `list<int>`
     */
    public static function getNativeType(Codebase $codebase, Union $type, ?string $fqcln): Union
    {
        $php_type = (string) $type->toPhpString(null, [], $fqcln, $codebase->analysis_php_version_id);

        return TypeParser::parseTokens(
            TypeTokenizer::getFullyQualifiedTokens($php_type, new Aliases()),
            $codebase->analysis_php_version_id,
        );
    }

    /**
     * Whether the native type $type names a class that does not exist, as `number` in a docblock does, and that the
     * current native type $signature_type does not name
     */
    public static function namesMissingClass(Codebase $codebase, Union $type, ?Union $signature_type = null): bool
    {
        $classes = array_diff_key(
            self::getClassNames($type),
            ['self' => true, 'static' => true],
            $signature_type === null ? [] : self::getClassNames($signature_type),
        );

        return array_any(
            $classes,
            static fn(string $class): bool => !$codebase->classlikes->classOrInterfaceOrEnumExists($class),
        );
    }

    /**
     * @return array<lowercase-string, string>
     * @psalm-pure
     */
    private static function getClassNames(Union $native_type): array
    {
        $classes = [];

        foreach ($native_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject) {
                continue;
            }

            foreach ([$atomic_type, ...array_values($atomic_type->extra_types)] as $part) {
                if ($part instanceof TNamedObject) {
                    $classes[strtolower($part->value)] = $part->value;
                }
            }
        }

        return $classes;
    }

    /**
     * Whether a function with the native return type $signature_type returns a value of $type without converting it
     */
    private static function isAcceptedAsIs(
        Codebase $codebase,
        Union $type,
        ?Union $signature_type,
        StatementsSource $source,
    ): bool {
        if ($signature_type === null) {
            return false;
        }

        $fqcln = $source->getFQCLN();
        $comparison_result = new TypeComparisonResult();

        return UnionTypeComparator::isContainedBy(
            $codebase,
            $type,
            TypeExpander::expandUnion($codebase, $signature_type, $fqcln, $fqcln, $source->getParentFQCLN()),
            union_comparison_result: $comparison_result,
            allow_float_int_equality: false,
        ) && !$comparison_result->to_string_cast;
    }

    /**
     * Whether PHP without strict_types coerces at least one value of $inferred_return_type into
     * $native_return_type without rejecting it, so removing or narrowing the native type would change what the
     * function returns
     */
    private static function nativeReturnTypeCoercesInferredType(
        Codebase $codebase,
        ?Union $native_return_type,
        Union $inferred_return_type,
        SourceAnalyzer $source,
    ): bool {
        if ($native_return_type === null
            || $inferred_return_type->isNever()
            || DeclareAnalyzer::declaresStrictTypes($codebase, $source->getFilePath())
        ) {
            return false;
        }

        $fqcln = $source->getFQCLN();
        $native_return_type = TypeExpander::expandUnion(
            $codebase,
            $native_return_type,
            $fqcln,
            $fqcln,
            $source->getParentFQCLN(),
        );

        if ($native_return_type->isMixed()) {
            return false;
        }

        return self::unionCoercionResult($codebase, $inferred_return_type, $native_return_type)
            === self::TYPE_COERCED;
    }

    /**
     * @return self::TYPE_*
     */
    private static function unionCoercionResult(
        Codebase $codebase,
        Union $inferred_return_type,
        Union $native_return_type,
    ): int {
        $inferred_return_type = UnionTypeComparator::getComparedInputType($codebase, $inferred_return_type);
        $has_coerced = false;

        foreach ($inferred_return_type->getAtomicTypes() as $inferred_type) {
            $result = self::atomicCoercionResult($codebase, $inferred_type, $native_return_type);

            if ($result === self::TYPE_REJECTED) {
                return self::TYPE_REJECTED;
            }

            if ($result === self::TYPE_COERCED) {
                $has_coerced = true;
            }
        }

        return $has_coerced ? self::TYPE_COERCED : self::TYPE_UNCHANGED;
    }

    /**
     * @return self::TYPE_*
     */
    private static function atomicCoercionResult(
        Codebase $codebase,
        Atomic $inferred_type,
        Union $native_return_type,
    ): int {
        if ($inferred_type instanceof TTemplateParam) {
            $bounds = [$inferred_type->as];

            foreach ($inferred_type->extra_types as $extra_type) {
                $bounds[] = new Union([$extra_type]);
            }

            // A template value satisfies every intersected bound, so one bound PHP accepts as it is or coerces
            // decides the result
            $has_coerced = false;

            foreach ($bounds as $bound) {
                $result = self::unionCoercionResult($codebase, $bound, $native_return_type);

                if ($result === self::TYPE_UNCHANGED) {
                    return self::TYPE_UNCHANGED;
                }

                if ($result === self::TYPE_COERCED) {
                    $has_coerced = true;
                }
            }

            return $has_coerced ? self::TYPE_COERCED : self::TYPE_REJECTED;
        }

        if ($inferred_type instanceof TConditional) {
            return self::unionCoercionResult(
                $codebase,
                Type::combineUnionTypes($inferred_type->if_type, $inferred_type->else_type, $codebase),
                $native_return_type,
            );
        }

        if ($inferred_type instanceof TTemplateIndexedAccess) {
            $inferred_type = $inferred_type->getValueOf();

            if ($inferred_type === null) {
                return self::TYPE_REJECTED;
            }
        }

        if ($inferred_type instanceof TTemplateKeyOf || $inferred_type instanceof TTemplateValueOf) {
            $bound = TemplateKeyOrValueOf::getBound($inferred_type, $codebase);

            if ($bound === null) {
                return self::TYPE_REJECTED;
            }

            return self::unionCoercionResult(
                $codebase,
                $bound,
                $native_return_type,
            );
        }

        $native_targets = self::nativeTargetTypes($native_return_type);

        if ($inferred_type instanceof TArrayKey
            || $inferred_type instanceof TNumeric
            || $inferred_type instanceof TScalar
        ) {
            if (self::abstractScalarIsUnchangedByNativeReturnType($inferred_type, $native_targets)) {
                return self::TYPE_UNCHANGED;
            }

            return self::scalarTypeIsCoercedToNativeType($inferred_type, $native_targets)
                ? self::TYPE_COERCED
                : self::TYPE_REJECTED;
        }

        $comparison_result = new TypeComparisonResult();

        if (UnionTypeComparator::isContainedBy(
            $codebase,
            new Union([$inferred_type]),
            $native_return_type,
            false,
            false,
            $comparison_result,
            allow_float_int_equality: false,
        )) {
            return $comparison_result->to_string_cast ? self::TYPE_COERCED : self::TYPE_UNCHANGED;
        }

        if ($inferred_type instanceof TInt
            || $inferred_type instanceof TFloat
            || $inferred_type instanceof TBool
            || $inferred_type instanceof TString
        ) {
            return self::scalarTypeIsCoercedToNativeType($inferred_type, $native_targets)
                ? self::TYPE_COERCED
                : self::TYPE_REJECTED;
        }

        return self::TYPE_REJECTED;
    }

    /**
     * @psalm-pure
     */
    private static function nativeTargetTypes(Union $native_return_type): int
    {
        $native_targets = 0;

        foreach ($native_return_type->getAtomicTypes() as $native_type) {
            if ($native_type instanceof TInt) {
                $native_targets |= self::NATIVE_INT;
            } elseif ($native_type instanceof TFloat) {
                $native_targets |= self::NATIVE_FLOAT;
            } elseif ($native_type instanceof TString) {
                $native_targets |= self::NATIVE_STRING;
            } elseif ($native_type instanceof TTrue) {
                $native_targets |= self::NATIVE_TRUE;
            } elseif ($native_type instanceof TFalse) {
                $native_targets |= self::NATIVE_FALSE;
            } elseif ($native_type instanceof TBool) {
                $native_targets |= self::NATIVE_BOOL;
            }
        }

        return $native_targets;
    }

    /**
     * @psalm-pure
     */
    private static function abstractScalarIsUnchangedByNativeReturnType(
        Atomic $inferred_type,
        int $native_targets,
    ): bool {
        $ints_floats_strings = self::NATIVE_INT | self::NATIVE_FLOAT | self::NATIVE_STRING;

        if ($inferred_type instanceof TArrayKey) {
            return ($native_targets & (self::NATIVE_INT | self::NATIVE_STRING))
                === (self::NATIVE_INT | self::NATIVE_STRING);
        }

        if ($inferred_type instanceof TNumeric) {
            return ($native_targets & $ints_floats_strings) === $ints_floats_strings;
        }

        if ($inferred_type instanceof TEmptyScalar) {
            return ($native_targets & $ints_floats_strings) === $ints_floats_strings
                && ($native_targets & (self::NATIVE_BOOL | self::NATIVE_FALSE)) !== 0;
        }

        if ($inferred_type instanceof TNonEmptyScalar) {
            return ($native_targets & $ints_floats_strings) === $ints_floats_strings
                && ($native_targets & (self::NATIVE_BOOL | self::NATIVE_TRUE)) !== 0;
        }

        return ($native_targets & ($ints_floats_strings | self::NATIVE_BOOL))
            === ($ints_floats_strings | self::NATIVE_BOOL);
    }

    /**
     * @psalm-pure
     */
    private static function scalarTypeIsCoercedToNativeType(Atomic $inferred_type, int $native_targets): bool
    {
        $scalar_targets = $native_targets
            & (self::NATIVE_INT | self::NATIVE_FLOAT | self::NATIVE_STRING | self::NATIVE_BOOL);

        if ($inferred_type instanceof TInt) {
            return $scalar_targets !== 0;
        }

        if ($inferred_type instanceof TFloat) {
            if (($scalar_targets & (self::NATIVE_FLOAT | self::NATIVE_STRING | self::NATIVE_BOOL)) !== 0) {
                return true;
            }

            return ($scalar_targets & self::NATIVE_INT) !== 0
                && $inferred_type instanceof TLiteralFloat
                && is_finite($inferred_type->value)
                && $inferred_type->value >= PHP_INT_MIN
                && $inferred_type->value < PHP_INT_MAX;
        }

        if ($inferred_type instanceof TBool) {
            return $scalar_targets !== 0;
        }

        if ($inferred_type instanceof TString) {
            if (($scalar_targets & (self::NATIVE_STRING | self::NATIVE_BOOL)) !== 0) {
                return true;
            }

            if (($scalar_targets & self::NATIVE_FLOAT) !== 0
                && StringRefinement::isNumeric($inferred_type)
            ) {
                return true;
            }

            return ($scalar_targets & self::NATIVE_INT) !== 0
                && $inferred_type instanceof TLiteralString
                && self::literalStringCoercesToInt($inferred_type->value);
        }

        if ($inferred_type instanceof TArrayKey
            || $inferred_type instanceof TNumeric
            || $inferred_type instanceof TScalar
        ) {
            if (($scalar_targets & (self::NATIVE_STRING | self::NATIVE_BOOL)) !== 0) {
                return true;
            }

            return $inferred_type instanceof TNumeric
                && ($scalar_targets & self::NATIVE_FLOAT) !== 0;
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function literalStringCoercesToInt(string $value): bool
    {
        if (!is_numeric($value)) {
            return false;
        }

        $value = trim($value);

        if (filter_var($value, FILTER_VALIDATE_INT) !== false) {
            return true;
        }

        $number = (float) $value;

        return is_finite($number) && $number >= PHP_INT_MIN && $number < PHP_INT_MAX;
    }

    /**
     * The types a conditional return type tests its subject against are not part of the expanded type, which
     * only keeps the branch that applies
     *
     * @param FunctionLikeAnalyzer<*> $function_like_analyzer
     */
    private static function checkConditionTypes(
        Union $return_type,
        FunctionLikeAnalyzer $function_like_analyzer,
        ?ClassLikeStorage $classlike_storage,
        ?string $parent_class,
        FunctionLikeStorage $storage,
        ?Context $context,
    ): bool {
        if ($storage->return_type_location === null) {
            return true;
        }

        $collector = new ConditionTypeCollector();
        $collector->traverse($return_type);

        $valid = true;

        foreach ($collector->getConditions() as $condition) {
            if (!self::checkTypeAsReturned(
                TypeExpander::expandUnion(
                    $function_like_analyzer->getCodebase(),
                    $condition,
                    $classlike_storage->name ?? null,
                    $classlike_storage->name ?? null,
                    $parent_class,
                ),
                $function_like_analyzer,
                $storage->return_type_location,
                $storage->suppressed_issues,
                false,
                $context,
            )) {
                $valid = false;
            }
        }

        return $valid;
    }

    /**
     * Checks the return type $type of $function_like_analyzer like Union::check(), as an output position for a
     * method: a covariant template may be there, but not in the parameter types of a callable in it (see
     * TypeChecker)
     *
     * @param FunctionLikeAnalyzer<*> $function_like_analyzer
     * @param array<string> $suppressed_issues
     * @psalm-pure
     */
    private static function checkTypeAsReturned(
        Union $type,
        FunctionLikeAnalyzer $function_like_analyzer,
        CodeLocation $code_location,
        array $suppressed_issues,
        bool $inherited,
        ?Context $context,
    ): bool {
        if ($type->checked) {
            return true;
        }

        $checker = new TypeChecker(
            $function_like_analyzer,
            $code_location,
            $suppressed_issues,
            [],
            false,
            $inherited,
            $function_like_analyzer instanceof MethodAnalyzer ? TemplateVariance::Covariant : null,
            $context,
        );

        return $checker->check($type);
    }

    /**
     * The type `Generator<TKey, TValue, TSend, TReturn>` says the generator returns
     *
     * @psalm-pure
     */
    private static function getGeneratorReturnType(Union $return_type): ?Union
    {
        if (!$return_type->isSingleAtomic()) {
            return null;
        }

        $atomic = $return_type->getSingleAtomic();

        return $atomic instanceof TGenericObject && strtolower($atomic->value) === 'generator'
            ? $atomic->type_params[3] ?? null
            : null;
    }

    /**
     * A method no other can override, as private ones: final, or of a final class (enums included), and not declared
     * in a trait, whose methods each class using it may override. A class `@final` only in its docblock may still be
     * extended.
     *
     * @psalm-capabilities read-props
     */
    private static function cannotBeOverridden(
        Codebase $codebase,
        ClassMethod $function,
        MethodStorage $method_storage,
    ): bool {
        if ($method_storage->defining_fqcln === null) {
            return false;
        }

        $class_storage = $codebase->classlike_storage_provider->get($method_storage->defining_fqcln);

        return !$class_storage->is_trait
            && ($function->isFinal() || ($class_storage->final && !$class_storage->final_from_docblock));
    }
}
