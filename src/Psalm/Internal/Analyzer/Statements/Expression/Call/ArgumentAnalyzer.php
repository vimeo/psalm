<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use Closure;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\ForeachAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\ArgumentTypeMismatchReporter;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CliOutput;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\Codebase\ShellCommandTaints;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\CallableByReferenceMismatch;
use Psalm\Issue\DeprecatedParameter;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\InvalidLiteralArgument;
use Psalm\Issue\MixedArgument;
use Psalm\Issue\MixedArgumentTypeCoercion;
use Psalm\Issue\NamedArgumentNotAllowed;
use Psalm\Issue\NoValue;
use Psalm\Issue\NoValueGivenDocblockType;
use Psalm\Issue\ParentNotFound;
use Psalm\Issue\PositionalArgumentNotAllowed;
use Psalm\Issue\PossiblyInvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualPipeValue;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualNode;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_filter;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_shift;
use function array_values;
use function count;
use function explode;
use function in_array;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function mb_ord;
use function preg_split;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function substr;
use function substr_count;

use const DIRECTORY_SEPARATOR;
use const PREG_SPLIT_NO_EMPTY;

/**
 * @psalm-import-type CallSpecializedOverride from TaintFlowGraph
 * @internal
 */
final class ArgumentAnalyzer
{
    /** Set on an argument PHP never passes, whose type isn't checked against its parameter */
    public const NOT_PASSED = 'not_passed';

    /**
     * Builtins converting objects that their parameter types don't say they convert, whose result holds what
     * __toString returns: true for those converting the values of their array arguments, or the offset of the
     * argument they convert
     */
    private const TO_STRING_RESULT_BUILTINS = [
        'strval' => 0,
        'implode' => true,
        'join' => true,
    ];

    /**
     * The builtins that convert what their callback returns to a string, with the offset of the callback and whether
     * it is passed in an array of callbacks
     */
    private const CALLBACK_RESULT_TO_STRING_BUILTINS = [
        'mb_ereg_replace_callback' => [1, false],
        'preg_replace_callback' => [1, false],
        'preg_replace_callback_array' => [0, true],
    ];

    /**
     * The functions that look the callback up when they call it, out of the scope of the code giving it
     */
    private const DEFERRED_CALLBACK_FUNCTIONS = [
        'header_register_callback',
        'ldap_set_rebind_proc',
        'pcntl_signal',
        'readline_callback_handler_install',
        'readline_completion_function',
        'session_set_save_handler',
        'set_error_handler',
        'set_exception_handler',
    ];

    /**
     * Set to true on the arguments of a call naming the class of its method (parent::, self::, A::), which runs that
     * method and no override of it: their taints don't go to the overrides. Set to false on those of a call of
     * static:: or of the class of a value, which runs the method of that class even if the method is private in the
     * class of the code.
     */
    public const NON_VIRTUAL_CALL_ATTRIBUTE = 'nonVirtualCallArgument';

    /**
     * Set to true on a virtual argument that stands for one the code gives (`$a |> f(...)`,
     * `call_user_func_array('f', $args)`), not for one of a call PHP makes itself
     */
    public const GIVEN_BY_CODE_ATTRIBUTE = 'argumentGivenByCode';

    /**
     * @param  array<string, array<string, Union>> $class_generic_params
     * @param  array<int, FunctionLikeParameter> $function_params
     */
    public static function checkArgumentMatches(
        StatementsAnalyzer $statements_analyzer,
        ?string $cased_method_id,
        ?MethodIdentifier $method_id,
        ?string $self_fq_class_name,
        ?string $static_fq_class_name,
        CodeLocation $function_call_location,
        ?FunctionLikeStorage $function_storage,
        ?FunctionLikeParameter $function_param,
        int $argument_offset,
        int $unpacked_argument_offset,
        bool $allow_named_args,
        PhpParser\Node\Arg $arg,
        ?Union $arg_value_type,
        Context $context,
        array $class_generic_params,
        ?TemplateResult $template_result,
        bool $specialize_taint,
        bool $in_call_map,
        bool $static_is_called_class = false,
        bool $unpacked_position_known = true,
        array $function_params = [],
    ): void {
        if (!$function_param || $arg->getAttribute(self::NOT_PASSED) === true) {
            return;
        }

        $codebase = $statements_analyzer->codebase;

        // virtual arguments are those of calls PHP makes itself, such as offsetGet() or __get()
        if ($function_storage
            && !$arg instanceof VirtualArg
            && $codebase->analysis_php_version_id >= 8_00_00
            && $function_storage->requiresNamedArgument($function_param)
            && self::isPassedByPosition($codebase, $arg, $arg_value_type, $unpacked_argument_offset)
        ) {
            IssueBuffer::maybeAdd(
                new PositionalArgumentNotAllowed(
                    'Argument for ' . ($function_param->is_optional ? 'optional ' : '') . 'parameter $'
                        . $function_param->name . ' of ' . $cased_method_id . ' must be passed by name',
                    new CodeLocation($statements_analyzer, $arg->value),
                    $cased_method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if ($function_param->deprecated
            && (!$arg instanceof VirtualArg || $arg->getAttribute(self::GIVEN_BY_CODE_ATTRIBUTE) === true)
            && self::isAlwaysPassed(
                $codebase,
                $function_param,
                $arg,
                $arg_value_type,
                $unpacked_position_known ? $unpacked_argument_offset : null,
                $function_params,
            )
        ) {
            IssueBuffer::maybeAdd(
                new DeprecatedParameter(
                    'Parameter $' . $function_param->name
                        . ((string) $cased_method_id === '' ? '' : ' of ' . (string) $cased_method_id)
                        . ' has been marked as deprecated',
                    new CodeLocation($statements_analyzer, $arg->value),
                    $cased_method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if (!$arg_value_type) {
            if ($function_param->by_ref) {
                return;
            }

            $statements_analyzer->countMixed($context, true);

            // the type of a variadic parameter is that of each of its arguments
            $param_type = $function_param->type;

            if (!$param_type) {
                return;
            }

            // the class templates are bound by the receiver, the others as bindTemplatesForAnUntypedArgument() says
            [$expected_type] = self::bindClassTemplates(
                $statements_analyzer,
                $context,
                $param_type,
                Type::getMixed(),
                $argument_offset,
                $class_generic_params,
                $template_result,
            );

            if ($template_result) {
                $expected_type = TemplateInferredTypeReplacer::replace(
                    $expected_type,
                    self::bindTemplatesForAnUntypedArgument($codebase, $template_result, $param_type),
                    $codebase,
                );
            }

            $expected_type = self::atBounds($codebase, $expected_type);

            if (!$expected_type->hasMixed() && !self::isReportedClassName($arg->value)) {
                IssueBuffer::maybeAdd(
                    new MixedArgument(
                        'Argument ' . ($argument_offset + 1) . ' of ' . $cased_method_id
                            . ' cannot be mixed, expecting '
                            . TypeVariableResolver::resolveForMessage(
                                $expected_type,
                                $codebase,
                                from_call: null,
                            )->getId(),
                        new CodeLocation($statements_analyzer, $arg->value),
                        $cased_method_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            // what the param's templates stand for is not known either: they are bound to `mixed`, not left
            // unbound (which would make them `never`), wherever they appear in the param (`list<T>`)
            if ($template_result) {
                foreach ($param_type->getTemplateTypes() as $template_type) {
                    if (isset($template_result->template_types[$template_type->param_name]
                        [$template_type->defining_class])
                        && !isset($class_generic_params[$template_type->param_name]
                            [$template_type->defining_class])
                    ) {
                        $template_result->lower_bounds[$template_type->param_name][$template_type->defining_class][]
                            = new TemplateBound(Type::getMixed(), 1, $argument_offset);
                    }
                }
            }

            return;
        }

        if ($function_param->expect_variable
            && $arg_value_type->isSingleStringLiteral()
            && !$arg->value instanceof PhpParser\Node\Scalar\MagicConst
            && !$arg->value instanceof PhpParser\Node\Expr\ConstFetch
            && !$arg->value instanceof PhpParser\Node\Expr\ClassConstFetch
        ) {
            $values = preg_split('//u', $arg_value_type->getSingleStringLiteral()->value, -1, PREG_SPLIT_NO_EMPTY);

            if ($values !== false) {
                $prev_ord = 0;

                $gt_count = 0;

                foreach ($values as $value) {
                    $ord = (int) mb_ord($value, 'UTF-8');

                    if ($ord > $prev_ord) {
                        $gt_count++;
                    }

                    $prev_ord = $ord;
                }

                if (substr_count($arg_value_type->getSingleStringLiteral()->value, DIRECTORY_SEPARATOR) <= 2
                    && (count($values) < 12 || ($gt_count / count($values)) < 0.8)
                ) {
                    IssueBuffer::maybeAdd(
                        new InvalidLiteralArgument(
                            'Argument ' . ($argument_offset + 1) . ' of ' . $cased_method_id
                                . ' expects a non-literal value, but ' . $arg_value_type->getId() . ' provided',
                            new CodeLocation($statements_analyzer, $arg->value),
                            $cased_method_id,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            }
        }

        self::checkFunctionLikeTypeMatches(
            $statements_analyzer,
            $cased_method_id,
            $method_id,
            $self_fq_class_name,
            $static_fq_class_name,
            $function_call_location,
            $function_storage,
            $function_param,
            $allow_named_args,
            $arg_value_type,
            $argument_offset,
            $unpacked_argument_offset,
            $arg,
            $context,
            $class_generic_params,
            $template_result,
            $specialize_taint,
            $in_call_map,
            $static_is_called_class,
            $unpacked_position_known,
            $function_params,
        );
    }

    /**
     * Whether the argument gives the parameter its value by position. An unpacked array passes its integer keys by
     * position and its string keys by name; $unpacked_argument_offset is the position of the parameter among those
     * the unpacked array fills
     */
    private static function isPassedByPosition(
        Codebase $codebase,
        PhpParser\Node\Arg $arg,
        ?Union $arg_value_type,
        int $unpacked_argument_offset,
    ): bool {
        if (!$arg->unpack) {
            return $arg->name === null;
        }

        if (!$arg_value_type) {
            return false;
        }

        foreach (ArrayAnalyzer::getUnpackedType($codebase, $arg_value_type)->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray
                && ($atomic_type->is_list || !$atomic_type->fallback_params)
            ) {
                if (self::getKeyAtPosition($atomic_type, $unpacked_argument_offset) !== null) {
                    return true;
                }

                continue;
            }

            if ($atomic_type instanceof TKeyedArray) {
                $key_type = $atomic_type->getGenericKeyType();
            } elseif ($atomic_type instanceof TArray) {
                $key_type = $atomic_type->type_params[0];
            } elseif ($atomic_type->isIterable($codebase)) {
                $key_type = $codebase->getKeyValueParamsForTraversableObject($atomic_type)[0];
            } else {
                continue;
            }

            // the first value goes to the first parameter, the positions of the others are not known
            if ($unpacked_argument_offset === 0 && $key_type->isInt()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the argument gives the parameter a value: an unpacked array only does if its shape says so
     *
     * @param int|null $unpacked_argument_offset see isPassedByPosition(), null if it is not known
     * @param array<int, FunctionLikeParameter> $function_params
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function isAlwaysPassed(
        Codebase $codebase,
        FunctionLikeParameter $function_param,
        PhpParser\Node\Arg $arg,
        ?Union $arg_value_type,
        ?int $unpacked_argument_offset,
        array $function_params,
    ): bool {
        if (!$arg->unpack) {
            return true;
        }

        if (!$arg_value_type) {
            return false;
        }

        foreach (ArrayAnalyzer::getUnpackedType($codebase, $arg_value_type)->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TKeyedArray
                || !self::hasValueForParam($atomic_type, $function_param, $unpacked_argument_offset, $function_params)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an unpacked shape always gives the parameter a value, by position or by name
     *
     * @param array<int, FunctionLikeParameter> $function_params
     * @psalm-capabilities read-props
     */
    private static function hasValueForParam(
        TKeyedArray $array,
        FunctionLikeParameter $function_param,
        ?int $unpacked_argument_offset,
        array $function_params,
    ): bool {
        $key_at_position = $unpacked_argument_offset !== null
            ? self::getKeyAtPosition($array, $unpacked_argument_offset)
            : null;

        foreach ($array->properties as $key => $property) {
            if ($property->possibly_undefined) {
                continue;
            }

            if ($key === $key_at_position || $key === $function_param->name) {
                return true;
            }

            // a variadic parameter collects the names of no other parameter
            if ($function_param->is_variadic
                && is_string($key)
                && !array_any(
                    $function_params,
                    static fn(FunctionLikeParameter $param): bool => $param->name === $key,
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The integer key of the value an unpacked shape passes at a position, null if it passes none there or if the
     * position of its values is not known
     *
     * @psalm-pure
     */
    private static function getKeyAtPosition(TKeyedArray $array, int $searched_position): ?int
    {
        $position = 0;

        foreach ($array->properties as $key => $property) {
            if (is_string($key)) {
                return null;
            }

            if ($position === $searched_position) {
                return $key;
            }

            // the positions of the values after one that may be missing are not known
            if ($property->possibly_undefined) {
                return null;
            }

            $position++;
        }

        return null;
    }

    /**
     * @param  array<string, array<string, Union>> $class_generic_params
     * @param  array<int, FunctionLikeParameter> $function_params
     */
    private static function checkFunctionLikeTypeMatches(
        StatementsAnalyzer $statements_analyzer,
        ?string $cased_method_id,
        ?MethodIdentifier $method_id,
        ?string $self_fq_class_name,
        ?string $static_fq_class_name,
        CodeLocation $function_call_location,
        ?FunctionLikeStorage $function_storage,
        FunctionLikeParameter $function_param,
        bool $allow_named_args,
        Union $arg_value_type,
        int $argument_offset,
        int $unpacked_argument_offset,
        PhpParser\Node\Arg $arg,
        Context $context,
        array $class_generic_params,
        ?TemplateResult $template_result,
        bool $specialize_taint,
        bool $in_call_map,
        bool $static_is_called_class,
        bool $unpacked_position_known,
        array $function_params,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if (!$function_param->type) {
            if (!$codebase->infer_types_from_usage && !$statements_analyzer->data_flow_graph) {
                return;
            }

            $param_type = Type::getMixed();
        } else {
            $param_type = $function_param->type;
        }

        $parent_class = null;

        $classlike_storage = null;
        $static_classlike_storage = null;

        if ($self_fq_class_name) {
            $classlike_storage = $codebase->classlike_storage_provider->get($self_fq_class_name);
            $parent_class = $classlike_storage->parent_class;
            $static_classlike_storage = $classlike_storage;

            if ($static_fq_class_name && $static_fq_class_name !== $self_fq_class_name) {
                $static_classlike_storage = $codebase->classlike_storage_provider->get($static_fq_class_name);
            }
        }

        // `static` is the object the method is called on, with its template arguments, as for the params of closures
        $static_class_type = $template_result->static_class_type ?? $template_result?->trait_user_static_type;
        $param_type = TypeExpander::expandUnion(
            $codebase,
            $param_type,
            $classlike_storage->name ?? null,
            $static_class_type instanceof TNamedObject ? $static_class_type : ($static_classlike_storage->name ?? null),
            $parent_class,
            true,
            false,
            ($static_classlike_storage->final ?? false) || $static_is_called_class,
            true,
        );

        // what the argument says about each template is read from the declared type, before class templates are bound
        $declared_param_type = $param_type;

        [$param_type, $arg_value_type] = self::bindClassTemplates(
            $statements_analyzer,
            $context,
            $param_type,
            $arg_value_type,
            $argument_offset,
            $class_generic_params,
            $template_result,
        );

        if ($arg->unpack) {
            $arg_value_type = ArrayAnalyzer::getUnpackedType($codebase, $arg_value_type);
        }

        if ($template_result && $template_result->template_types) {
            $arg_type_param = $arg_value_type;

            if ($arg->unpack) {
                $arg_type_param = self::getUnpackedTemplateArgType(
                    $statements_analyzer,
                    $function_param,
                    $arg_value_type,
                    $unpacked_argument_offset,
                    $function_params,
                    $unpacked_position_known,
                );
            }

            $param_type = TemplateStandinTypeReplacer::replace(
                $param_type,
                $template_result,
                $codebase,
                $statements_analyzer,
                $arg_type_param,
                $argument_offset,
                !self::isInStaticScope($statements_analyzer)
                    && (!$method_id || $method_id->method_name !== '__construct')
                    ? $context->self
                    : null,
                $context->calling_method_id ?: $context->calling_function_id,
                by_ref: $function_param->by_ref,
            );

            self::addConstraintFallbacks(
                $codebase,
                $template_result,
                $function_param->type?->getTemplateTypes() ?? [],
                $declared_param_type,
                $arg_type_param,
            );

            $param_type = TypeExpander::expandUnion(
                $codebase,
                $param_type,
                $classlike_storage->name ?? null,
                $static_classlike_storage->name ?? null,
                $parent_class,
                true,
                false,
                ($static_classlike_storage->final ?? false) || $static_is_called_class,
                true,
            );
        }

        // expanded on demand, as few arguments need it
        $signature_type = $function_param->signature_type;
        $fleshed_out_signature_type = $signature_type
            ? static fn(): Union => TypeExpander::expandUnion(
                $codebase,
                $signature_type,
                $classlike_storage->name ?? null,
                $static_classlike_storage->name ?? null,
                $parent_class,
            )
            : null;

        $unpacked_array = null;

        if ($arg->unpack) {
            $unpacked_type = $arg_value_type;

            if ($unpacked_type->hasMixed()) {
                $statements_analyzer->countMixed($context, true);

                IssueBuffer::maybeAdd(
                    new MixedArgument(
                        'Argument ' . ($argument_offset + 1) . ' of ' . $cased_method_id
                            . ' cannot unpack ' . $unpacked_type->getId() . ', expecting iterable',
                        new CodeLocation($statements_analyzer, $arg->value),
                        $cased_method_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } elseif ($unpacked_type->hasArray()) {
                $arg_value_type = self::analyzeUnpackedArrayArgument(
                    $statements_analyzer,
                    $cased_method_id,
                    $function_param,
                    $unpacked_type,
                    $unpacked_argument_offset,
                    $function_params,
                    $unpacked_position_known,
                    $arg,
                    $allow_named_args,
                );

                if ($arg_value_type === null) {
                    return;
                }

                // the parameter takes all the values of the array
                if ($unpacked_argument_offset === 0 && $unpacked_type->isSingleAtomic()) {
                    $unpacked_array = $unpacked_type->getArray();
                }
            } else {
                self::reportInvalidUnpackedIterable(
                    $statements_analyzer,
                    $cased_method_id,
                    $unpacked_type,
                    $arg,
                    $allow_named_args,
                );

                $arg_value_type = self::getIterableValueType($codebase, $unpacked_type);
            }

            if (!self::hasValueToCheck($unpacked_type, $arg_value_type, $function_param)) {
                if ($cased_method_id) {
                    self::processTaintedness(
                        $statements_analyzer,
                        $cased_method_id,
                        $method_id,
                        $argument_offset,
                        new CodeLocation($statements_analyzer, $arg->value),
                        $function_call_location,
                        $function_storage,
                        $function_param,
                        $arg_value_type,
                        $arg->value,
                        $context,
                        $specialize_taint,
                        $in_call_map,
                        null,
                        $unpacked_argument_offset,
                    );
                }

                return;
            }
        } else {
            if (!$allow_named_args && $arg->name !== null) {
                IssueBuffer::maybeAdd(
                    new NamedArgumentNotAllowed(
                        'Method ' . $cased_method_id. ' called with named argument ' . $arg->name->name,
                        new CodeLocation($statements_analyzer, $arg->value),
                        $cased_method_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        // bypass verifying argument types when collecting initialisations,
        // because the locations of the arguments Psalm makes up are not reliable (file names normally differ)
        // See https://github.com/vimeo/psalm/issues/5662
        if ($arg->value instanceof VirtualNode
            && $context->collect_initializations
        ) {
            return;
        }

        self::verifyType(
            $statements_analyzer,
            $arg_value_type,
            $param_type,
            $fleshed_out_signature_type,
            $cased_method_id,
            $method_id,
            $argument_offset,
            new CodeLocation($statements_analyzer, $arg->value),
            $arg->value,
            $context,
            $function_storage,
            $function_param,
            $arg->unpack ? $unpacked_argument_offset : null,
            $unpacked_array,
            $specialize_taint,
            $in_call_map,
            $function_call_location,
            $arg->name?->name,
        );
    }

    /**
     * What an unpacked argument gives the parameter, for binding its templates
     *
     * @param array<int, FunctionLikeParameter> $function_params
     */
    public static function getUnpackedTemplateArgType(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeParameter $function_param,
        Union $arg_value_type,
        int $unpacked_argument_offset,
        array $function_params,
        bool $unpacked_position_known,
    ): Union {
        $codebase = $statements_analyzer->codebase;
        $arg_type_param = null;

        foreach ($arg_value_type->getAtomicTypes() as $arg_atomic_type) {
            if ($arg_atomic_type instanceof TKeyedArray) {
                $positional_shape = self::getPositionalShape($arg_atomic_type, $function_param);

                // the element the parameter takes, as when checking it, where its position is certain: after
                // an unpacked argument of unknown length, or in a shape without an order, any element can be it
                $element_type = ($positional_shape instanceof TKeyedArray
                    && ($function_param->is_variadic
                        || ($unpacked_position_known
                            && ($positional_shape->is_list
                                || ($positional_shape->fallback_params === null
                                    && isset($positional_shape->properties[$unpacked_argument_offset]))))
                        || ($codebase->analysis_php_version_id >= 8_00_00
                            && isset($positional_shape->properties[$function_param->name])))
                    ? self::getUnpackedElementType(
                        $statements_analyzer,
                        $positional_shape,
                        $function_param,
                        $unpacked_argument_offset,
                        $function_params,
                        $unpacked_position_known,
                    )?->setPossiblyUndefined(false)
                    : null) ?? $arg_atomic_type->getGenericValueType();
            } elseif ($arg_atomic_type instanceof TArray) {
                $element_type = $arg_atomic_type->type_params[1];
            } elseif ($arg_atomic_type instanceof TIterable || $arg_atomic_type instanceof TNamedObject) {
                $element_type = ForeachAnalyzer::getKeyValueParamsForTraversableObject($arg_atomic_type, $codebase)[1];
            } else {
                continue;
            }

            if ($element_type) {
                $arg_type_param = Type::combineUnionTypes($arg_type_param, $element_type, $codebase);
            }
        }

        return $arg_type_param ?? new Union([
            new TMixed(),
        ], ['parent_nodes' => $arg_value_type->parent_nodes]);
    }

    /**
     * Whether an expression without a type is the name of a class that is missing (`Missing::class`), which is reported
     *
     * @psalm-capabilities read-props
     */
    private static function isReportedClassName(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof PhpParser\Node\Expr\ClassConstFetch
            && $expr->class instanceof PhpParser\Node\Name
            && $expr->name instanceof PhpParser\Node\Identifier
            && strtolower($expr->name->name) === 'class';
    }

    /**
     * The type of the element of an unpacked array that a parameter takes, null if another unpacked argument can give
     * the parameter its value. For a variadic parameter, the type of the elements the parameters before it leave, never
     * if they leave none, or of all the elements where the position of the array is not known.
     *
     * @param array<int, FunctionLikeParameter> $function_params
     */
    private static function getUnpackedElementType(
        StatementsAnalyzer $statements_analyzer,
        TKeyedArray|TArray|TClassStringMap $array,
        FunctionLikeParameter $function_param,
        int $unpacked_argument_offset,
        array $function_params = [],
        bool $unpacked_position_known = false,
    ): ?Union {
        if ($array instanceof TArray) {
            return $array->type_params[1];
        }

        if ($array instanceof TClassStringMap) {
            return Type::getMixed();
        }

        $codebase = $statements_analyzer->codebase;

        if ($function_param->is_variadic) {
            if (!$unpacked_position_known) {
                return $array->getGenericValueType();
            }

            $element_type = null;

            foreach (self::getVariadicElements($array, $unpacked_argument_offset, $function_params) as $element) {
                $element_type = Type::combineUnionTypes($element_type, $element, $codebase);
            }

            return $element_type?->setPossiblyUndefined(false) ?? Type::getNever();
        }

        $property = $codebase->analysis_php_version_id >= 8_00_00 && isset($array->properties[$function_param->name])
            ? $array->properties[$function_param->name]
            : ($array->is_list || $array->fallback_params === null
                ? $array->properties[$unpacked_argument_offset] ?? null
                : null);

        if ($property !== null) {
            // an array that may hold more than its known keys is of any length, as array<int, T> is
            return $array->fallback_params !== null ? $property->setPossiblyUndefined(false) : $property;
        }

        if ($array->fallback_params) {
            return $array->fallback_params[1];
        }

        if ($function_param->is_optional && $function_param->default_type) {
            return $function_param->resolveDefaultType($codebase->classlikes, $statements_analyzer);
        }

        // the parameter has no key here: another unpacked argument can give it
        return $codebase->analysis_php_version_id >= 8_00_00 && $array->getGenericKeyType()->allStringLiterals()
            ? null
            : Type::getMixed();
    }

    /**
     * The elements of an unpacked shape that the parameters before the variadic one do not take, by position or by name
     *
     * @param array<int, FunctionLikeParameter> $function_params
     * @return list<Union>
     * @psalm-capabilities read-props
     */
    private static function getVariadicElements(
        TKeyedArray $array,
        int $unpacked_argument_offset,
        array $function_params,
    ): array {
        // the integer keys of other shapes are in no known order
        $has_positions = $array->is_list || $array->fallback_params === null;
        $position = 0;
        $elements = [];

        foreach ($array->properties as $key => $property) {
            $is_taken = is_int($key)
                ? $has_positions && $position++ < $unpacked_argument_offset
                : array_any(
                    $function_params,
                    static fn(FunctionLikeParameter $param): bool => !$param->is_variadic && $param->name === $key,
                );

            if (!$is_taken) {
                $elements[] = $property;
            }
        }

        if ($array->fallback_params !== null) {
            $elements[] = $array->fallback_params[1];
        }

        return $elements;
    }

    /**
     * The type of the element of an unpacked array that the parameter takes (see getUnpackedElementType())
     *
     * @param array<int, FunctionLikeParameter> $function_params
     */
    private static function analyzeUnpackedArrayArgument(
        StatementsAnalyzer $statements_analyzer,
        ?string $cased_method_id,
        FunctionLikeParameter $function_param,
        Union $arg_value_type,
        int $unpacked_argument_offset,
        array $function_params,
        bool $unpacked_position_known,
        PhpParser\Node\Arg $arg,
        bool $allow_named_args,
    ): ?Union {
        $codebase = $statements_analyzer->codebase;
        $unpacked_atomic_array = self::getPositionalShape($arg_value_type->getArray(), $function_param);

        foreach ($arg_value_type->getAtomicTypes() as $unpacked_atomic_type) {
            if (!$unpacked_atomic_type instanceof TClassStringMap
                && !$unpacked_atomic_type instanceof TMixed
                && !$unpacked_atomic_type->isIterable($codebase)
            ) {
                IssueBuffer::maybeAdd(
                    new PossiblyInvalidArgument(
                        'Tried to unpack non-iterable ' . $arg_value_type->getId(),
                        new CodeLocation($statements_analyzer, $arg->value),
                        $cased_method_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                break;
            }
        }

        $element_type = self::getUnpackedElementType(
            $statements_analyzer,
            $unpacked_atomic_array,
            $function_param,
            $unpacked_argument_offset,
            $function_params,
            $unpacked_position_known,
        );

        if ($element_type === null) {
            return null;
        }

        if (!$allow_named_args
            && !$unpacked_atomic_array instanceof TClassStringMap
            && !($unpacked_atomic_array instanceof TKeyedArray
                ? $unpacked_atomic_array->getGenericKeyType()
                : $unpacked_atomic_array->type_params[0])->isInt()
        ) {
            IssueBuffer::maybeAdd(
                new NamedArgumentNotAllowed(
                    'Method ' . $cased_method_id
                        . ' called with named unpacked array ' . $unpacked_atomic_array->getId()
                        . ' (array with string keys)',
                    new CodeLocation($statements_analyzer, $arg->value),
                    $cased_method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        // the iterators of the union pass their values too
        foreach ($arg_value_type->getAtomicTypes() as $unpacked_atomic_type) {
            if ($unpacked_atomic_type !== $arg_value_type->getArray()
                && $unpacked_atomic_type->isIterable($codebase)
            ) {
                $value_type = $codebase->getKeyValueParamsForTraversableObject($unpacked_atomic_type)[1];

                if (self::hasKnownValues($value_type)) {
                    $element_type = Type::combineUnionTypes($element_type, $value_type, $codebase);
                }
            }
        }

        return $element_type;
    }

    /**
     * Whether an unpacked argument gives the parameter a value to check: something is known of the values of an
     * iterator, and the parameters before a variadic one leave it some
     *
     * @psalm-capabilities read-props
     */
    private static function hasValueToCheck(
        Union $unpacked_type,
        Union $element_type,
        FunctionLikeParameter $function_param,
    ): bool {
        if ($unpacked_type->hasMixed()) {
            return false;
        }

        return $unpacked_type->hasArray()
            ? !$function_param->is_variadic || !$element_type->isNever()
            : self::hasKnownValues($element_type);
    }

    /**
     * Whether the values of an iterator are of a type to check: not of any type, and there may be some
     *
     * @psalm-pure
     */
    private static function hasKnownValues(Union $value_type): bool
    {
        return !$value_type->hasMixed() && !$value_type->isNever();
    }

    private static function reportInvalidUnpackedIterable(
        StatementsAnalyzer $statements_analyzer,
        ?string $cased_method_id,
        Union $arg_value_type,
        PhpParser\Node\Arg $arg,
        bool $allow_named_args,
    ): void {
        if ($arg_value_type->isNever()) {
            ExpressionAnalyzer::reportNoValue($statements_analyzer, $arg_value_type, $arg->value, 'argument');

            return;
        }

        $codebase = $statements_analyzer->codebase;

        $non_iterable = false;
        $invalid_key = false;
        $unknown_key = false;
        $invalid_string_key = false;
        $possibly_matches = false;
        foreach ($arg_value_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type->isIterable($codebase)) {
                $non_iterable = true;
            } else {
                $key_type = $codebase->getKeyValueParamsForTraversableObject($atomic_type)[0];
                $key_comparison_result = new TypeComparisonResult();
                if (!UnionTypeComparator::isContainedBy(
                    $codebase,
                    $key_type,
                    Type::getArrayKey(),
                    false,
                    false,
                    $key_comparison_result,
                )) {
                    if ($key_comparison_result->type_coerced_from_mixed) {
                        $possibly_matches = true;
                        $unknown_key = true;
                    } else {
                        $invalid_key = true;
                    }

                    continue;
                }
                if (($codebase->analysis_php_version_id < 8_00_00 || !$allow_named_args)
                    && !$key_type->isInt()
                ) {
                    $invalid_string_key = true;

                    continue;
                }
                $possibly_matches = true;
            }
        }

        $issue_type = $possibly_matches ? PossiblyInvalidArgument::class : InvalidArgument::class;
        if ($non_iterable) {
            IssueBuffer::maybeAdd(
                new $issue_type(
                    'Tried to unpack non-iterable ' . $arg_value_type->getId(),
                    new CodeLocation($statements_analyzer, $arg->value),
                    $cased_method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
        if ($invalid_key) {
            IssueBuffer::maybeAdd(
                new $issue_type(
                    'Method ' . $cased_method_id
                        . ' called with unpacked iterable ' . $arg_value_type->getId()
                        . ' with invalid key (must be '
                        . ($codebase->analysis_php_version_id < 8_00_00 ? 'int' : 'int|string') . ')',
                    new CodeLocation($statements_analyzer, $arg->value),
                    $cased_method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
        if ($unknown_key) {
            IssueBuffer::maybeAdd(
                new MixedArgumentTypeCoercion(
                    'Method ' . $cased_method_id
                        . ' called with unpacked iterable ' . $arg_value_type->getId()
                        . ' with keys of an unknown type (must be '
                        . ($codebase->analysis_php_version_id < 8_00_00 || !$allow_named_args ? 'int' : 'int|string')
                        . ')',
                    new CodeLocation($statements_analyzer, $arg->value),
                    $cased_method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
        if ($invalid_string_key) {
            if ($codebase->analysis_php_version_id < 8_00_00) {
                IssueBuffer::maybeAdd(
                    new $issue_type(
                        'String keys not supported in unpacked arguments',
                        new CodeLocation($statements_analyzer, $arg->value),
                        $cased_method_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } else {
                IssueBuffer::maybeAdd(
                    new NamedArgumentNotAllowed(
                        'Method ' . $cased_method_id
                            . ' called with named unpacked iterable ' . $arg_value_type->getId()
                            . ' (iterable with string keys)',
                        new CodeLocation($statements_analyzer, $arg->value),
                        $cased_method_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }
    }

    /**
     * Gives each template the argument did not bind its constraint (or the upper bound the argument gave it) as a
     * stand-in lower bound, and sets {@see TemplateBound::$from_template_free_argument} on its lower bounds, those of
     * earlier arguments included: a template takes its default only if no argument says anything about it.
     *
     * @param list<TTemplateParam> $bindable_template_params
     * @param bool $is_omitted whether the argument is the default of an omitted one, which only says nothing or binds
     */
    public static function addConstraintFallbacks(
        Codebase $codebase,
        TemplateResult $template_result,
        array $bindable_template_params,
        Union $declared_param_type,
        Union $arg_type,
        bool $is_omitted = false,
    ): void {
        $generated_template = ArgumentsAnalyzer::getGeneratedTemplate($declared_param_type);

        foreach ($bindable_template_params as $template_type) {
            // the template a conditional return type reads the parameter through hides what the others are in
            $declared_type = $generated_template !== null
                && $generated_template->param_name !== $template_type->param_name
                ? $generated_template->as
                : $declared_param_type;

            $lower_bounds = $template_result->lower_bounds[$template_type->param_name][$template_type->defining_class]
                ?? [];

            foreach ($lower_bounds as $lower_bound) {
                if ($lower_bound->from_template_free_argument) {
                    $lower_bound->from_template_free_argument
                        = self::saysNothingAbout($codebase, $template_type, $declared_type, $arg_type);
                    $lower_bound->is_missing = $lower_bound->is_missing && ($is_omitted || $arg_type->isNull());
                    $lower_bound->has_no_value = $lower_bound->has_no_value
                        && $arg_type->isNull()
                        && self::isOnlyProducedBy($codebase, $template_type, $declared_type);
                }
            }

            if ($lower_bounds !== []) {
                continue;
            }

            $says_nothing = self::saysNothingAbout($codebase, $template_type, $declared_type, $arg_type);

            if ($is_omitted && !$says_nothing) {
                continue;
            }

            // the template a conditional return type reads a parameter through stands for the argument itself:
            // an argument that does not fit the parameter is still what the condition is about
            $is_param_itself = $generated_template?->param_name === $template_type->param_name
                && !$arg_type->hasMixed();

            // an argument that never gets a value gives the templates of its parameter no value either
            $fallback_bound = new TemplateBound(
                $is_param_itself || $arg_type->isNever()
                    ? $arg_type
                    : $template_result->upper_bounds[$template_type->param_name][$template_type->defining_class]->type
                        ?? ($says_nothing ? self::getResolvedBound($codebase, $template_result, $template_type) : null)
                        ?? self::getBound($template_result, $template_type),
            );
            $fallback_bound->from_constraint_fallback = true;
            $fallback_bound->from_template_free_argument = $says_nothing;
            $fallback_bound->is_missing = $says_nothing
                && ($is_omitted || $arg_type->isNull())
                && !Capabilities::isPurityType($template_type->as);
            // the call may take values from any other argument (`iterable<T>|string`)
            $fallback_bound->has_no_value = $fallback_bound->is_missing
                && $arg_type->isNull()
                && self::isOnlyProducedBy($codebase, $template_type, $declared_type);

            $template_result->lower_bounds[$template_type->param_name][$template_type->defining_class] = [
                $fallback_bound,
            ];
        }
    }

    /**
     * The bound of a template naming others of the call (`U of T`, `K of key-of<T>`), at their bounds as they are left
     * to them too: {@see TemplateDefaults::bindUninferredToInferredBounds()} binds it if the call inferred them
     *
     * @param array<string, true> $resolving the templates whose bound this one is in
     */
    private static function getResolvedBound(
        Codebase $codebase,
        TemplateResult $template_result,
        TTemplateParam $template_type,
        array $resolving = [],
    ): ?Union {
        $types = [];
        $resolving[$template_type->getKey()] = true;

        foreach (TemplateDefaults::getUsedTemplates($template_type->as) as $used_template) {
            if (!str_starts_with($used_template->defining_class, 'fn-')) {
                return null;
            }

            // the template of a `key-of<T>` comes without its bound
            $used_template = $used_template->replaceAs(
                $template_result->template_types[$used_template->param_name][$used_template->defining_class]
                    ?? $used_template->as,
            );
            $types[$used_template->param_name][$used_template->defining_class]
                // atBounds() resolves `U of T`, not `V of value-of<T>`
                = ($used_template->as->getTemplateTypes() === [] && !isset($resolving[$used_template->getKey()])
                    ? self::getResolvedBound($codebase, $template_result, $used_template, $resolving)
                    : null)
                ?? self::atBounds($codebase, $used_template->as);
        }

        return $types === [] ? null : self::atBounds($codebase, TemplateInferredTypeReplacer::replace(
            $template_type->as,
            new TemplateResult([], $types),
            $codebase,
        ));
    }

    /**
     * The bound of a template, with every class of a bound a class-string<T> named
     *
     * @psalm-capabilities read-props
     */
    private static function getBound(TemplateResult $template_result, TTemplateParam $template_type): Union
    {
        $kept_class = $template_type->as->isSingleAtomic() ? $template_type->as->getSingleAtomic() : null;

        if (!$kept_class instanceof TNamedObject) {
            return $template_type->as;
        }

        return TemplateStandinTypeReplacer::getClassesOfBound(
            $template_result->template_types[$template_type->param_name][$template_type->defining_class] ?? null,
            $kept_class,
        ) ?? $template_type->as;
    }

    /**
     * Whether only what a callback returns or what an iterable holds is of the template (`(callable(): T)|null`,
     * `iterable<T>|null`)
     *
     * @psalm-capabilities read-props
     */
    private static function isOnlyProducedBy(
        Codebase $codebase,
        TTemplateParam $template_type,
        Union $type,
        bool $is_produced = false,
    ): bool {
        return array_all(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool
                => !ReturnTypeVariables::namesTemplate(new Union([$atomic]), $template_type)
                || match (true) {
                    $atomic instanceof TTemplateParam => $is_produced && $atomic->extra_types === [],
                    $atomic instanceof TCallable, $atomic instanceof TClosure => array_all(
                        $atomic->params ?? [],
                        static fn(FunctionLikeParameter $param): bool => $param->type === null
                            || !ReturnTypeVariables::namesTemplate($param->type, $template_type),
                    ) && ($atomic->return_type === null
                        || self::isOnlyProducedBy($codebase, $template_type, $atomic->return_type, true)),
                    $atomic instanceof TKeyedArray => array_all(
                        [...array_values($atomic->properties), ...($atomic->fallback_params ?? [])],
                        static fn(Union $item): bool => self::isOnlyProducedBy($codebase, $template_type, $item, true),
                    ),
                    $atomic instanceof TArray,
                    $atomic instanceof TIterable => array_all(
                        $atomic->type_params,
                        static fn(Union $param): bool
                            => self::isOnlyProducedBy($codebase, $template_type, $param, true),
                    ),
                    $atomic instanceof TGenericObject => ($is_produced || in_array(
                        strtolower($atomic->value),
                        ['traversable', 'iterator', 'iteratoraggregate', 'generator'],
                        true,
                    )) && self::isOnlyProducedByObject($codebase, $template_type, $atomic),
                    default => false,
                },
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isOnlyProducedByObject(
        Codebase $codebase,
        TTemplateParam $template_type,
        TGenericObject $object,
    ): bool {
        foreach ($object->type_params as $offset => $type_param) {
            if (ReturnTypeVariables::namesTemplate($type_param, $template_type)
                && ($object->isContravariantArgument($offset, $codebase)
                    || !self::isOnlyProducedBy($codebase, $template_type, $type_param, true))
            ) {
                return false;
            }
        }

        return array_all(
            $object->extra_types,
            static fn(Atomic $extra_type): bool
                => self::isOnlyProducedBy($codebase, $template_type, new Union([$extra_type]), true),
        );
    }

    /**
     * Whether the argument fits the parts of the declared type not naming the template, read at their bounds. As a
     * template there may take anything (`(callable(): T)|U`), no part of the argument may then fit or coerce to the
     * parts naming the template.
     */
    private static function saysNothingAbout(
        Codebase $codebase,
        TTemplateParam $template_type,
        Union $declared_param_type,
        Union $arg_type,
    ): bool {
        $naming_types = [];
        $other_types = [];

        foreach ($declared_param_type->getAtomicTypes() as $key => $atomic) {
            foreach ((new Union([$atomic]))->getTemplateTypes() as $named_template) {
                if ($named_template->param_name === $template_type->param_name
                    && $named_template->defining_class === $template_type->defining_class
                ) {
                    $naming_types[$key] = $atomic;

                    continue 2;
                }
            }

            $other_types[$key] = $atomic;
        }

        if ($other_types === []) {
            return false;
        }

        $other_type = new Union($other_types);

        if (!UnionTypeComparator::isContainedBy($codebase, $arg_type, self::atBounds($codebase, $other_type))) {
            return false;
        }

        if ($naming_types === [] || $other_type->getTemplateTypes() === []) {
            return true;
        }

        $naming_type = self::atBounds($codebase, new Union($naming_types));

        foreach ($arg_type->getAtomicTypes() as $arg_atomic) {
            $comparison_result = new TypeComparisonResult();

            if (UnionTypeComparator::isContainedBy(
                $codebase,
                new Union([$arg_atomic]),
                $naming_type,
                false,
                false,
                $comparison_result,
            ) || $comparison_result->type_coerced || $comparison_result->type_coerced_from_mixed) {
                return false;
            }
        }

        return true;
    }

    /**
     * What each template stands for in a parameter the argument says nothing about: what the previous arguments bound
     * it to, unless the argument would widen that (the template is the type of the parameter or in it), or else its
     * bound
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function bindTemplatesForAnUntypedArgument(
        Codebase $codebase,
        TemplateResult $template_result,
        Union $param_type,
    ): TemplateResult {
        $bindable_templates = [];

        foreach ($param_type->getTemplateTypes() as $template_type) {
            $bindable_templates[$template_type->param_name][$template_type->defining_class] = true;
        }

        $types = [];

        foreach ($template_result->getLowerBounds() as $template_name => $defining_classes) {
            foreach ($defining_classes as $defining_class => $bounds) {
                if (!isset($bindable_templates[$template_name][$defining_class])) {
                    $types[$template_name][$defining_class]
                        = TemplateStandinTypeReplacer::getReadTypeFromBounds($bounds, $codebase);
                }
            }
        }

        $unbound_templates = [];

        foreach ($template_result->template_types as $template_name => $defining_classes) {
            foreach ($defining_classes as $defining_class => $as_type) {
                if (!isset($types[$template_name][$defining_class])) {
                    $types[$template_name][$defining_class] = $as_type;
                    $unbound_templates[] = [$template_name, $defining_class];
                }
            }
        }

        // a bound may name another template, whatever the order they are declared in
        foreach ($unbound_templates as $_) {
            foreach ($unbound_templates as [$template_name, $defining_class]) {
                $types[$template_name][$defining_class] = TemplateInferredTypeReplacer::replace(
                    $types[$template_name][$defining_class],
                    new TemplateResult($template_result->template_types, $types),
                    $codebase,
                );
            }
        }

        return new TemplateResult($template_result->template_types, $types);
    }

    private static function atBounds(Codebase $codebase, Union $type): Union
    {
        return TypeExpander::expandUnion(
            $codebase,
            $type,
            null,
            null,
            null,
            expand_templates: true,
        );
    }

    /**
     * A sealed shape with integer keys that is not a list passes its values in the order of the shape, whatever the
     * keys are, as the list of them. Optional items after the required ones are taken to be left out from the end, as
     * those of a list are; one before a required item leaves its position to the items after it.
     * Each shape of a union gives its own positions, as `array{0: int, 1?: int}|array{0?: int, 1: int}` always has a
     * first value.
     * The string keys after the integer ones name their parameters, so they are kept as they are.
     *
     * @psalm-capabilities read-props|write-this-props
     */
    private static function getPositionalShape(
        TKeyedArray|TArray|TClassStringMap $array,
        FunctionLikeParameter $function_param,
    ): TKeyedArray|TArray|TClassStringMap {
        if (!$array instanceof TKeyedArray
            || $array->is_list
            || $array->fallback_params
            || !array_any(array_keys($array->properties), static fn(int|string $key): bool => is_int($key))
        ) {
            return $array;
        }

        if ($array->hasDisjointMembers()) {
            $positional_type = null;

            foreach ($array->getDisjointMembers() as $member) {
                $positional_type = Type::combineUnionTypes(
                    $positional_type,
                    new Union([self::getPositionalShape($member, $function_param)]),
                );
            }

            $positional_array = $positional_type->getArray();

            // a parameter that no shape of the union reaches has its default value, and a variadic one takes nothing
            if ($function_param->is_optional || $function_param->is_variadic) {
                return $positional_array;
            }

            $merged_array = self::getPositionalShape($array->setDisjointShapes([]), $function_param);

            // a required one is possibly undefined
            return $positional_array instanceof TKeyedArray && $merged_array instanceof TKeyedArray
                ? TKeyedArray::make($positional_array->properties + $merged_array->properties, null, null, true)
                : $positional_array;
        }

        $properties = [];
        $named_properties = [];

        foreach ($array->properties as $key => $property) {
            if (is_string($key)) {
                $named_properties[$key] = $property;
            } elseif ($named_properties === []) {
                $properties[] = $property;
            } else {
                // PHP throws for a positional argument after a named one
                return $array;
            }
        }

        if ($properties === []) {
            return $array;
        }

        $required_count = 0;
        $optional_before_required = false;

        foreach ($properties as $offset => $property) {
            if (!$property->possibly_undefined) {
                $optional_before_required = $optional_before_required || $offset > $required_count;
                $required_count++;
            }
        }

        if (!$optional_before_required) {
            return TKeyedArray::make([...$properties, ...$named_properties], null, null, $named_properties === []);
        }

        $positional_properties = $properties;

        foreach ($properties as $position => $positional_property) {
            $required_before = 0;

            // an item after the position is at it when enough of the optional items before the item are left out
            foreach ($properties as $offset => $property) {
                if ($offset > $position && $required_before <= $position) {
                    $positional_property = Type::combineUnionTypes($positional_property, $property);
                }

                if (!$property->possibly_undefined) {
                    $required_before++;
                }
            }

            $positional_properties[$position] = $positional_property->setPossiblyUndefined(
                $position >= $required_count,
            );
        }

        return TKeyedArray::make(
            [...$positional_properties, ...$named_properties],
            null,
            null,
            $named_properties === [],
        );
    }

    /**
     * The rest of a param that may be callable, which a value that isn't callable may fit
     *
     * @psalm-pure
     */
    private static function getParamTypeWithoutCallables(Union $param_type): ?Union
    {
        $param_types_without_callable = array_filter(
            $param_type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => !$atomic->isCallableType(),
        );

        return $param_types_without_callable === [] ? null : new Union($param_types_without_callable);
    }

    /**
     * `[$object, 'm']` with a method private to the class the code is in, as that class
     *
     * @psalm-capabilities read-props
     */
    private static function getCallablePairOfScope(Codebase $codebase, Union $type, ?string $scope_class): Union
    {
        if ($scope_class === null
            || !$type->isSingleAtomic()
            || !($pair = $type->getSingleAtomic()) instanceof TKeyedArray
            || count($pair->properties) !== 2
            || !isset($pair->properties[0], $pair->properties[1])
            || !$pair->properties[1]->isSingleStringLiteral()
            || !$pair->properties[0]->isSingleAtomic()
            || !($receiver = $pair->properties[0]->getSingleAtomic()) instanceof TNamedObject
            || !$codebase->methods->isPrivateMethodOfScope(
                $receiver->value,
                $pair->properties[1]->getSingleStringLiteral()->value,
                $scope_class,
            )
        ) {
            return $type;
        }

        return new Union([TKeyedArray::make(
            [0 => new Union([new TNamedObject($scope_class)]), 1 => $pair->properties[1]],
            null,
            null,
            true,
        )]);
    }

    /**
     * The arguments a variadic parameter takes after the first are numbered after it, but their types belong to it
     *
     * @psalm-capabilities read-props
     */
    private static function getVariadicParamOffset(
        Codebase $codebase,
        MethodIdentifier $declaring_method_id,
        int $argument_offset,
    ): int {
        if (!$codebase->methods->hasStorage($declaring_method_id)) {
            return $argument_offset;
        }

        $params = $codebase->methods->getStorage($declaring_method_id)->params;
        $last_offset = array_key_last($params);

        return $last_offset !== null && $params[$last_offset]->is_variadic ? $last_offset : $argument_offset;
    }

    /**
     * @param (Closure(): Union)|null $signature_param_type
     * @param ?int $unpacked_argument_offset the position of the parameter among those an unpacked argument fills
     * @param TKeyedArray|TArray|TClassStringMap|null $unpacked_array the unpacked array, if the parameter takes all
     *                                                               its values
     */
    public static function verifyType(
        StatementsAnalyzer $statements_analyzer,
        Union $input_type,
        Union $param_type,
        ?Closure $signature_param_type,
        ?string $cased_method_id,
        ?MethodIdentifier $method_id,
        int $argument_offset,
        CodeLocation $arg_location,
        PhpParser\Node\Expr $input_expr,
        Context $context,
        ?FunctionLikeStorage $function_storage,
        FunctionLikeParameter $function_param,
        ?int $unpacked_argument_offset,
        ?Atomic $unpacked_array,
        bool $specialize_taint,
        bool $in_call_map,
        CodeLocation $function_call_location,
        ?string $argument_name = null,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $unpack = $unpacked_argument_offset !== null;

        if ($param_type->hasUnconstrainedMixed()) {
            if ($codebase->infer_types_from_usage
                && !$param_type->from_docblock
                && !$param_type->had_template
                && $method_id
                && !str_starts_with($method_id->method_name, '__')
            ) {
                $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

                if ($declaring_method_id) {
                    $codebase->analyzer->addPossibleMethodParamType(
                        $codebase,
                        $declaring_method_id,
                        $function_param->is_variadic
                            ? self::getVariadicParamOffset($codebase, $declaring_method_id, $argument_offset)
                            : $argument_offset,
                        $input_type,
                    );
                }
            }

            if ($cased_method_id) {
                self::processTaintedness(
                    $statements_analyzer,
                    $cased_method_id,
                    $method_id,
                    $argument_offset,
                    $arg_location,
                    $function_call_location,
                    $function_storage,
                    $function_param,
                    $input_type,
                    $input_expr,
                    $context,
                    $specialize_taint,
                    $in_call_map,
                    $argument_name,
                    $unpacked_argument_offset,
                );
            }

            return;
        }

        $method_identifier = $cased_method_id ? ' of ' . $cased_method_id : '';

        $source = $statements_analyzer->getSource();
        $unbound_input_type = $input_type;

        if ($source instanceof FunctionLikeAnalyzer) {
            // the parameter type the called function inferred from an argument of a trait template type is in
            // the trait's terms as well
            $source_storage = $source->getFunctionLikeStorage($statements_analyzer);
            $input_type = FunctionLikeAnalyzer::bindTraitTemplatesToUse(
                $codebase,
                $source_storage,
                $context,
                $input_type,
            );
            $param_type = FunctionLikeAnalyzer::bindTraitTemplatesToUse(
                $codebase,
                $source_storage,
                $context,
                $param_type,
            );
        }

        $input_type_is_bound = $input_type !== $unbound_input_type;

        // what a variable given to the call holds is known to fit the parameter after it
        $narrows_variable = !$function_param->by_ref
            && $function_param->is_variadic === $unpack
            && $cased_method_id !== 'echo'
            && $cased_method_id !== 'print'
            && (!$in_call_map || $context->strict_types);

        // a non-empty-mixed argument for a non-empty-mixed parameter is not a mixed one
        $non_empty_mixed_fits = $input_type->hasMixed()
            && $param_type->hasMixed()
            && !$input_type->hasUnconstrainedMixed()
            && !$param_type->hasUnconstrainedMixed()
            && UnionTypeComparator::isContainedBy($codebase, $input_type, $param_type);

        if ($input_type->hasMixed() && !$non_empty_mixed_fits) {
            $statements_analyzer->countMixed($context, true);

            if (self::isReportedClassName($input_expr)) {
                return;
            }

            IssueBuffer::maybeAdd(
                new MixedArgument(
                    'Argument ' . ($argument_offset + 1) . $method_identifier
                        . ' cannot be ' . $input_type->getId() . ', expecting '
                        . TypeVariableResolver::resolveForMessage($param_type, $codebase, from_call: null)->getId(),
                    $arg_location,
                    $cased_method_id,
                    $statements_analyzer->variable_use_graph?->getOriginLocation($input_type, $arg_location),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            if ($input_type->isMixed() && $narrows_variable) {
                self::coerceValueAfterGatekeeperArgument(
                    $statements_analyzer,
                    $unbound_input_type,
                    false,
                    $input_expr,
                    $param_type,
                    $signature_param_type,
                    $context,
                    $unpack,
                    $unpacked_array,
                );
            }

            if ($cased_method_id) {
                self::processTaintedness(
                    $statements_analyzer,
                    $cased_method_id,
                    $method_id,
                    $argument_offset,
                    $arg_location,
                    $function_call_location,
                    $function_storage,
                    $function_param,
                    $input_type,
                    $input_expr,
                    $context,
                    $specialize_taint,
                    $in_call_map,
                    $argument_name,
                    $unpacked_argument_offset,
                );
            }

            if ($input_type->isMixed()) {
                return;
            }
        }

        if ($input_type->isNever()) {
            if (!IssueBuffer::accepts(
                $input_type->kind_from_docblock
                    ? new NoValueGivenDocblockType(
                        'The docblock types leave no possible value for this argument',
                        $arg_location,
                    )
                    : new NoValue(
                        'All possible types for this argument were invalidated - This may be dead code',
                        $arg_location,
                    ),
                $statements_analyzer->getSuppressedIssues(),
            )) {
                // if the error is suppressed, do not treat it as exited anymore
                $context->has_returned = false;
            }

            if ($cased_method_id !== null && $input_type->isFromTypeVariable()) {
                self::processTaintedness(
                    $statements_analyzer,
                    $cased_method_id,
                    $method_id,
                    $argument_offset,
                    $arg_location,
                    $function_call_location,
                    $function_storage,
                    $function_param,
                    $input_type,
                    $input_expr,
                    $context,
                    $specialize_taint,
                    $in_call_map,
                    $argument_name,
                    $unpacked_argument_offset,
                );
            }

            return;
        }

        $statements_analyzer->countMixed($context, false);

        if ($function_param->by_ref || $function_param->is_optional) {
            //if the param is optional or a ref, we'll allow the input to be possibly_undefined
            $param_type = $param_type->setPossiblyUndefined(true);
        }

        if ($param_type->hasCallableType()) {
            // callable signature validation needs concrete parameter shapes:
            // type variables nested in the expected callable resolve through
            // their accumulated bounds (`callable(`_0 >: Foo):void` checks as
            // `callable(Foo):void`)
            $param_type = self::resolveTypeVariablesInCallables($param_type, $input_type, $codebase);
        }

        foreach ($param_type->getAtomicTypes() as $param_atomic_type) {
            if ($param_atomic_type instanceof TCallable
                || $param_atomic_type instanceof TClosure
                || $param_atomic_type instanceof TCallableString
            ) {
                // a string passed as a callable, even where only a Closure is accepted, uses what it names, also when
                // it was given the type of its callable form already
                /** @var Union|null $original_input_type set by HighOrderFunctionArgHandler */
                $original_input_type = $unpack
                    ? null
                    : $input_expr->getAttribute(HighOrderFunctionArgHandler::ORIGINAL_ARG_TYPE_ATTRIBUTE);

                foreach (($original_input_type ?? $input_type)->getAtomicTypes() as $input_atomic_type) {
                    if ($input_atomic_type instanceof TLiteralString) {
                        CallableStringResolver::resolveUse(
                            $statements_analyzer,
                            $input_atomic_type->value,
                            $context,
                            $arg_location,
                        );
                    }
                }

                break;
            }
        }

        // the callable form of an argument is only used to check it: the variable keeps its own type
        $variable_input_type = $input_type;

        $param_callable_type = match (true) {
            $param_type->hasCallableType() && $param_type->isSingleAtomic() => $param_type->getSingleAtomic(),
            // its callback may also be null since PHP 8
            $cased_method_id !== null && strtolower($cased_method_id) === 'array_filter'
                => array_values($param_type->getCallableTypes())[0] ?? null,
            default => null,
        };

        if ($param_callable_type !== null) {
            // we do this replacement early because later we don't have access to the
            // $statements_analyzer, which is necessary to understand string function names
            $input_type = $input_type->getBuilder();
            foreach ($input_type->getAtomicTypes() as $key => $atomic_type) {
                $candidate_callable = CallableTypeComparator::getCallableFromAtomic(
                    $codebase,
                    $atomic_type,
                    $param_callable_type instanceof TCallable ? $param_callable_type : null,
                    $statements_analyzer,
                    $context,
                    true,
                );

                if ($candidate_callable && $candidate_callable !== $atomic_type) {
                    $potential_method_id = null;

                    if ($atomic_type instanceof TKeyedArray) {
                        $all_valid = true;

                        $pairs = CallableTypeComparator::expandUnionBoundClassStringPair($atomic_type)
                            ?? [$atomic_type];

                        foreach ($pairs as $pair) {
                            $pair_method_id = CallableTypeComparator::getCallableMethodIdFromTKeyedArray(
                                $pair,
                                $codebase,
                                $context->calling_method_id,
                                $statements_analyzer->getFilePath(),
                            );

                            // if we had an array callable, mark it as used now, since it's not possible later
                            if (!$pair_method_id instanceof MethodIdentifier) {
                                continue;
                            }

                            $codebase->methodExists(
                                $pair_method_id,
                                $context->calling_method_id,
                                $arg_location,
                                $statements_analyzer,
                                $statements_analyzer->getFilePath(),
                                true,
                                $context->insideUse(),
                            );

                            if (!self::verifyCallableInContext(
                                $pair_method_id,
                                $cased_method_id,
                                $method_id,
                                $pair,
                                $argument_offset,
                                $arg_location,
                                $context,
                                $statements_analyzer,
                            )) {
                                $all_valid = false;
                                break;
                            }
                        }

                        if (!$all_valid) {
                            continue;
                        }
                    } elseif ($atomic_type instanceof TLiteralString) {
                        $potential_method_id = CallableStringResolver::getId($codebase, $atomic_type->value);
                    }

                    if ($potential_method_id instanceof MethodIdentifier
                        && !self::verifyCallableInContext(
                            $potential_method_id,
                            $cased_method_id,
                            $method_id,
                            $atomic_type,
                            $argument_offset,
                            $arg_location,
                            $context,
                            $statements_analyzer,
                        )
                    ) {
                        continue;
                    }

                    // only a closure is a Closure: an invokable object, a function name or an array is not
                    $replaces = !$param_callable_type instanceof TClosure
                        || ($atomic_type instanceof TNamedObject && $atomic_type->value === 'Closure');

                    if ($replaces) {
                        $input_type->removeType($key);
                        $input_type->addType($candidate_callable);
                    }
                }
            }
            $input_type = $input_type->freeze();
        }

        $union_comparison_results = new TypeComparisonResult();

        $callable_input_type = $param_type->hasCallableType()
            ? self::getCallablePairOfScope($codebase, $input_type, $context->self)
            : $input_type;

        $type_match_found = UnionTypeComparator::isContainedBy(
            $codebase,
            $callable_input_type,
            $param_type,
            true,
            !isset($param_type->getAtomicTypes()['true']),
            $union_comparison_results,
        );

        $param_type_without_callable = $param_type->hasCallableType()
            ? self::getParamTypeWithoutCallables($param_type)
            : null;

        if ($param_type_without_callable !== null
            && (!$type_match_found || $union_comparison_results->type_coerced)
        ) {
            /** @var Union|null $original_input_type set by HighOrderFunctionArgHandler */
            $original_input_type = $input_expr->getAttribute(HighOrderFunctionArgHandler::ORIGINAL_ARG_TYPE_ATTRIBUTE);

            // the pair of a private method is callable in the scope of the class, but fits the rest of the param as
            // it is
            $fits_the_rest = $callable_input_type !== $input_type
                && UnionTypeComparator::isContainedBy($codebase, $input_type, $param_type_without_callable);

            // the callable form of a string naming a function doesn't fit, but the string may fit the rest of the param
            if (!$fits_the_rest
                && $original_input_type
                && UnionTypeComparator::isContainedBy($codebase, $original_input_type, $param_type_without_callable)
            ) {
                $input_type = $original_input_type;
                $variable_input_type = $original_input_type;
                $fits_the_rest = true;
            }

            if ($fits_the_rest) {
                $union_comparison_results = new TypeComparisonResult();
                $type_match_found = true;
            }
        }

        if ($union_comparison_results->type_variable_lower_bounds
            || $union_comparison_results->type_variable_upper_bounds
        ) {
            if ($cased_method_id === 'echo' || $cased_method_id === 'print') {
                // echo and print coerce scalars to string: a type variable
                // passed to them is constrained to array-key, not to the
                // pseudo-param's declared string type
                foreach ($union_comparison_results->type_variable_upper_bounds as [$_, $upper_bound]) {
                    $upper_bound->type = Type::getArrayKey();
                }
            }

            // these upper bounds are requirements imposed by this call site
            foreach ($union_comparison_results->type_variable_upper_bounds as [$_, $upper_bound]) {
                $upper_bound->from_argument_requirement = true;
            }

            foreach ($union_comparison_results->type_variable_lower_bounds as [$_, $lower_bound]) {
                $lower_bound->from_argument_value = true;
            }

            // transfer any type-variable bounds the containment comparison
            // recorded, stamped with the argument's position
            $statements_analyzer->type_variable_tracker->addBounds(
                $union_comparison_results->type_variable_lower_bounds,
                $union_comparison_results->type_variable_upper_bounds,
                $arg_location,
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $replace_input_type = false;

        if ($union_comparison_results->replacement_union_type) {
            $replace_input_type = true;
            $input_type = $union_comparison_results->replacement_union_type;
        }

        if ($cased_method_id) {
            self::processTaintedness(
                $statements_analyzer,
                $cased_method_id,
                $method_id,
                $argument_offset,
                $arg_location,
                $function_call_location,
                $function_storage,
                $function_param,
                $input_type,
                $input_expr,
                $context,
                $specialize_taint,
                $in_call_map,
                $argument_name,
                $unpacked_argument_offset,
                $param_type->isString()
                    || $union_comparison_results->to_string_cast === true
                    // a builtin taking a stringable-object (sprintf) converts it
                    || ($in_call_map && self::hasStringableObject($param_type)),
            );

            if ($function_param->assert_untainted) {
                $input_type = $input_type->setParentNodes([]);
                $replace_input_type = true;
            }
        }

        if ($type_match_found
            && $param_type->hasCallableType()
        ) {
            $potential_method_ids = [];

            // what the rest of the param accepts is not reported as a wrong callback
            $fits_the_rest = $param_type_without_callable !== null
                && UnionTypeComparator::isContainedBy($codebase, $input_type, $param_type_without_callable);

            $callable_input_type = self::getCallablePairOfScope($codebase, $input_type, $context->self);

            foreach ($callable_input_type->getAtomicTypes() as $input_type_part) {
                if ($input_type_part instanceof TKeyedArray) {
                    $pairs = CallableTypeComparator::expandUnionBoundClassStringPair($input_type_part)
                        ?? [$input_type_part];

                    foreach ($pairs as $pair) {
                        $potential_method_id = CallableTypeComparator::getCallableMethodIdFromTKeyedArray(
                            $pair,
                            $codebase,
                            $context->calling_method_id,
                            $statements_analyzer->getFilePath(),
                        );

                        if (!$fits_the_rest && self::isRelativeCallableArray($pair)) {
                            self::reportRelativeCallable($statements_analyzer, $arg_location);
                        }

                        if ($potential_method_id instanceof MethodIdentifier) {
                            if (!$fits_the_rest && !self::verifyCallableInContext(
                                $potential_method_id,
                                $cased_method_id,
                                $method_id,
                                $pair,
                                $argument_offset,
                                $arg_location,
                                $context,
                                $statements_analyzer,
                            )) {
                                break;
                            }

                            $potential_method_ids[] = $potential_method_id;
                        }
                    }

                    continue;
                }

                if ($input_type_part instanceof TLiteralString && !$fits_the_rest) {
                    $potential_method_id = CallableStringResolver::getId($codebase, $input_type_part->value);
                    $is_relative = $potential_method_id instanceof MethodIdentifier
                        && in_array(
                            strtolower($potential_method_id->fq_class_name),
                            ['self', 'parent', 'static'],
                            true,
                        );
                } else {
                    continue;
                }

                if ($is_relative) {
                    self::reportRelativeCallable($statements_analyzer, $arg_location);
                }

                if ($potential_method_id instanceof MethodIdentifier
                    && self::verifyCallableInContext(
                        $potential_method_id,
                        $cased_method_id,
                        $method_id,
                        $input_type_part,
                        $argument_offset,
                        $arg_location,
                        $context,
                        $statements_analyzer,
                    )
                ) {
                    $potential_method_ids[] = $potential_method_id;
                }
            }

            foreach ($potential_method_ids as $potential_method_id) {
                $codebase->methodExists(
                    $potential_method_id,
                    $context->calling_method_id,
                    $arg_location,
                    $statements_analyzer,
                    $statements_analyzer->getFilePath(),
                    true,
                    $context->insideUse(),
                );
            }
        }

        if ($union_comparison_results->callable_by_reference_mismatch) {
            IssueBuffer::maybeAdd(
                new CallableByReferenceMismatch(
                    'Argument ' . ($argument_offset + 1) . $method_identifier . ' expects ' . $param_type->getId()
                        . ', but ' . $input_type->getId() . ' takes a parameter by reference where it is called with'
                        . ' a value',
                    $arg_location,
                    $cased_method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if (!$type_match_found
            && !$context->strict_types
            && $signature_param_type !== null
            && self::castsToANumericString($input_type, $param_type, $signature_param_type())
        ) {
            $union_comparison_results->scalar_type_match_found = true;
        }

        $mismatch_reporter = new ArgumentTypeMismatchReporter(
            $statements_analyzer,
            $input_type,
            $param_type,
            $arg_location,
            $argument_offset,
            $cased_method_id,
            $context->strict_types,
        );

        if (!$mismatch_reporter->reportComparison($type_match_found, $union_comparison_results)) {
            return;
        }

        self::verifyNamesGiven(
            $statements_analyzer,
            $param_type,
            $arg_location,
            $input_expr,
            $variable_input_type,
            $context,
            $cased_method_id,
        );

        if ($input_expr instanceof PhpParser\Node\Scalar\String_
            || $input_expr instanceof PhpParser\Node\Expr\Array_
            || $input_expr instanceof PhpParser\Node\Expr\BinaryOp\Concat
        ) {
            return;
        }

        if ($mismatch_reporter->reportNullAndFalse()) {
            return;
        }

        if ($narrows_variable && ($type_match_found || $input_type->hasMixed())) {
            // the variable keeps its type in the trait's terms, only the check uses the bound one
            self::coerceValueAfterGatekeeperArgument(
                $statements_analyzer,
                $replace_input_type ? $input_type : ($input_type_is_bound ? $unbound_input_type : $variable_input_type),
                $replace_input_type,
                $input_expr,
                $param_type,
                $signature_param_type,
                $context,
                $unpack,
                $unpacked_array,
            );
        }
    }

    /**
     * Whether PHP casts the argument to a numeric string: an int or a float given to a native `string` parameter that
     * the docblock narrows to `numeric-string`. It is then a scalar mismatch, as it is for `non-empty-string`, which
     * TypeHintResolver::markNativeParts() marks as native
     *
     * @psalm-pure
     */
    private static function castsToANumericString(Union $input_type, Union $param_type, Union $signature_type): bool
    {
        if (!$signature_type->isSingleAndMaybeNullable() || !isset($signature_type->getAtomicTypes()['string'])) {
            return false;
        }

        foreach ($param_type->getAtomicTypes() as $param_atomic_type) {
            if (!$param_atomic_type instanceof TNumericString && !$param_atomic_type instanceof TNull) {
                return false;
            }
        }

        $has_number = false;

        foreach ($input_type->getAtomicTypes() as $input_atomic_type) {
            // a null or a false next to a number is reported on its own
            if ($input_atomic_type instanceof TNull || $input_atomic_type instanceof TFalse) {
                continue;
            }

            // a numeric string already fits, so a union with one only possibly mismatches
            if (!$input_atomic_type instanceof TInt && !$input_atomic_type instanceof TFloat) {
                return false;
            }

            $has_number = true;
        }

        return $has_number;
    }

    /**
     * Whether a native function or method calls the callback, which it does in the scope of its caller
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function isCalledByNativeCode(
        Codebase $codebase,
        ?string $cased_method_id,
        ?MethodIdentifier $method_id,
    ): bool {
        if ($method_id) {
            return Methods::isInCallMap(
                $codebase->classlike_storage_provider,
                $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id,
            );
        }

        return $cased_method_id === null || InternalCallMapHandler::inCallMap($cased_method_id);
    }

    /**
     * Whether the function that calls the callback does not run in the scope of the class of the method
     * (a function or method of another user class, or a user function), so only a public callback is reachable.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function isCalledOutsideOfTheClassScope(
        Codebase $codebase,
        MethodIdentifier $potential_method_id,
        ?string $cased_method_id,
        ?MethodIdentifier $method_id,
        Context $context,
    ): bool {
        return $potential_method_id->fq_class_name !== $context->self
            || ($method_id?->fq_class_name !== $context->self
                && !self::isCalledByNativeCode($codebase, $cased_method_id, $method_id));
    }

    /**
     * Whether the callable is valid where the function calling it checks it: a `callable` parameter in the function
     * it is declared by, a native function in the code calling it. A protected method is accessible from that scope
     * when its class and the scope's class are in one hierarchy. A native function calls a non-static one named by its
     * class (`[A::class, 'm']`) on `$this`, if it is an object of that class.
     */
    private static function verifyCallableInContext(
        MethodIdentifier $potential_method_id,
        ?string $cased_method_id,
        ?MethodIdentifier $method_id,
        Atomic $input_type_part,
        int $argument_offset,
        CodeLocation $arg_location,
        Context $context,
        StatementsAnalyzer $statements_analyzer,
    ): bool {
        if ($method_id
            && $potential_method_id->fq_class_name === $context->self
            && $method_id->fq_class_name === $context->self
        ) {
            return true;
        }

        $codebase = $statements_analyzer->codebase;

        $lhs = $input_type_part instanceof TKeyedArray
            ? $input_type_part->properties[0] ?? null
            : Type::getString($potential_method_id->fq_class_name);

        if (!$lhs?->isSingleAtomic()) {
            return true;
        }

        try {
            $method_storage = $codebase->methods->getStorage($potential_method_id);
            $is_public = $method_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC;
            $names_class = !$method_storage->is_static && !$lhs->hasNamedObjectType();

            if ($is_public && !$names_class) {
                return true;
            }

            $is_native_call = self::isCalledByNativeCode($codebase, $cased_method_id, $method_id);
            $scope_class = $is_native_call
                ? $context->self
                : ($method_id ? $codebase->methods->getDeclaringMethodId($method_id)?->fq_class_name : null);

            $declaring_class = $codebase->methods->getDeclaringMethodId($potential_method_id)?->fq_class_name;

            $is_reachable = $is_public
                || !self::isCalledOutsideOfTheClassScope(
                    $codebase,
                    $potential_method_id,
                    $cased_method_id,
                    $method_id,
                    $context,
                )
                || ($method_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PROTECTED
                    && $scope_class !== null
                    && $declaring_class !== null
                    && (self::isSameOrExtends($codebase, $declaring_class, $scope_class)
                        || self::isSameOrExtends($codebase, $scope_class, $declaring_class)));

            $is_callable = !$names_class
                || ($is_native_call
                    && !in_array(strtolower($cased_method_id ?? ''), self::DEFERRED_CALLBACK_FUNCTIONS, true)
                    && !$statements_analyzer->isStatic()
                    && isset($context->vars_in_scope['$this'])
                    && $scope_class !== null
                    && !$method_storage->abstract
                    && self::isSameOrExtends($codebase, $scope_class, $potential_method_id->fq_class_name));
        } catch (UnexpectedValueException) {
            return true;
        }

        if ($is_reachable && $is_callable) {
            return true;
        }

        $lhs_atomic = $lhs->getSingleAtomic();
        $method_identifier = $cased_method_id !== null ? ' of ' . $cased_method_id : '';

        // `$this`, as opposed to an instance from e.g. new Foo() or a static string like Foo::bar
        $is_this = $lhs->isStaticObject()
            || ($lhs_atomic instanceof TNamedObject
                && !$lhs_atomic->definite_class
                && $lhs_atomic->value === $context->self);

        IssueBuffer::maybeAdd(
            new InvalidArgument(
                'Argument ' . ($argument_offset + 1) . $method_identifier
                    . ($is_this
                        ? ' expects a public callable, but a non-public callable provided'
                        : ' expects a public static callable, but a '
                            . ($is_public ? '' : 'non-public ')
                            . ($method_storage->is_static ? '' : 'non-static ')
                            . 'callable provided'),
                $arg_location,
                $cased_method_id,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function isSameOrExtends(Codebase $codebase, string $class, string $parent_class): bool
    {
        return strtolower($class) === strtolower($parent_class) || $codebase->classExtends($class, $parent_class);
    }

    /**
     * Whether a member of the union other than a class-string takes the string literal for what it is: the same
     * literal, `numeric-string` for a numeric one, any other `string`, `array-key`, `scalar` or `mixed`
     *
     * @psalm-pure
     */
    private static function acceptsAStringThatIsNoClassString(Union $type, string $literal): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralString) {
                if ($atomic_type->value === $literal) {
                    return true;
                }
            } elseif ($atomic_type instanceof TNumericString) {
                if (is_numeric($literal)) {
                    return true;
                }
            } elseif (($atomic_type instanceof TString
                    && !$atomic_type instanceof TClassString
                    && !$atomic_type instanceof TCallableString)
                || $atomic_type instanceof TArrayKey
                || $atomic_type instanceof TScalar
                || $atomic_type instanceof TMixed
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks that the classes an argument written in the call names exist, and the functions and methods a callable
     * argument names, written there or held by a variable
     */
    private static function verifyNamesGiven(
        StatementsAnalyzer $statements_analyzer,
        Union $param_type,
        CodeLocation $arg_location,
        PhpParser\Node\Expr $input_expr,
        Union $input_type,
        Context $context,
        ?string $cased_method_id,
    ): void {
        $codebase = $statements_analyzer->codebase;

        foreach ($param_type->getAtomicTypes() as $param_type_part) {
            if ($param_type_part instanceof TClassString
                && $input_expr instanceof PhpParser\Node\Scalar\String_
                && $param_type->isSingleAtomic()
            ) {
                if (ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                    $statements_analyzer,
                    $input_expr->value,
                    $arg_location,
                    $context,
                    $statements_analyzer->getSuppressedIssues(),
                    new ClassLikeNameOptions(true),
                ) === false
                ) {
                    return;
                }
            } elseif ($param_type_part instanceof TArray
                && $input_expr instanceof PhpParser\Node\Expr\Array_
            ) {
                foreach ($param_type_part->type_params[1]->getAtomicTypes() as $param_array_type_part) {
                    if ($param_array_type_part instanceof TClassString) {
                        foreach ($input_expr->items as $item) {
                            if ($item->value instanceof PhpParser\Node\Scalar\String_
                                && !self::acceptsAStringThatIsNoClassString(
                                    $param_type_part->type_params[1],
                                    $item->value->value,
                                )
                            ) {
                                if (ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                                    $statements_analyzer,
                                    $item->value->value,
                                    $arg_location,
                                    $context,
                                    $statements_analyzer->getSuppressedIssues(),
                                    new ClassLikeNameOptions(true),
                                ) === false
                                ) {
                                    return;
                                }
                            }
                        }
                    }
                }
            } elseif ($param_type_part instanceof TCallable) {
                $can_be_callable_like_array = false;
                if ($param_type->hasArray()) {
                    $param_array_type = $param_type->getArray();

                    $row_type = null;
                    if ($param_array_type instanceof TArray) {
                        $row_type = $param_array_type->type_params[1];
                    } elseif ($param_array_type instanceof TKeyedArray) {
                        $row_type = $param_array_type->getGenericValueType();
                    }

                    if ($row_type &&
                        ($row_type->hasMixed() || $row_type->hasString())
                    ) {
                        $can_be_callable_like_array = true;
                    }
                }

                if (!$can_be_callable_like_array) {
                    $function_ids = CallAnalyzer::getFunctionIdsFromCallable(
                        $statements_analyzer,
                        $input_expr,
                        $input_type,
                    );

                    foreach ($function_ids as $function_id) {
                        if (str_contains($function_id, '::')) {
                            $is_instance = $function_id[0] === '$';

                            if ($is_instance) {
                                $function_id = substr($function_id, 1);
                            }

                            $function_id_parts = explode('&', $function_id);

                            $non_existent_method_ids = [];

                            foreach ($function_id_parts as $function_id_part) {
                                [$callable_fq_class_name, $method_name] = explode('::', $function_id_part);

                                $class_in_scope = CallableStringResolver::getClassInScope(
                                    $codebase,
                                    $callable_fq_class_name,
                                    $context->self,
                                );

                                if ($class_in_scope === null) {
                                    if (strtolower($callable_fq_class_name) === 'parent') {
                                        IssueBuffer::accepts(
                                            new ParentNotFound(
                                                'Cannot call method on parent'
                                                . ' as this class does not extend another',
                                                $arg_location,
                                            ),
                                            $statements_analyzer->getSuppressedIssues(),
                                        );
                                    }

                                    continue;
                                }

                                $callable_fq_class_name = $class_in_scope;

                                if (ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                                    $statements_analyzer,
                                    $callable_fq_class_name,
                                    $arg_location,
                                    $context,
                                    $statements_analyzer->getSuppressedIssues(),
                                    new ClassLikeNameOptions(true, of_a_value: $is_instance),
                                ) === false
                                ) {
                                    return;
                                }

                                $function_id_part = new MethodIdentifier(
                                    $callable_fq_class_name,
                                    strtolower($method_name),
                                );

                                $call_method_id = new MethodIdentifier(
                                    $callable_fq_class_name,
                                    '__call',
                                );

                                if (!$codebase->classOrInterfaceOrEnumExists(
                                    $callable_fq_class_name,
                                    null,
                                    $context,
                                )) {
                                    return;
                                }

                                if (!$codebase->methodExists($function_id_part, with_pseudo: true)
                                    && !$codebase->methodExists($call_method_id)
                                    && ($is_instance
                                        || !self::isMagicStaticMethod($codebase, $function_id_part))
                                    && !$codebase->methods->isPrivateMethodOfScope(
                                        $callable_fq_class_name,
                                        $method_name,
                                        $context->self,
                                    )
                                    && !isset($context->phantom_functions['::' . $function_id_part->method_name])
                                ) {
                                    $non_existent_method_ids[] = $function_id_part;
                                }
                            }

                            // of an intersection, one of the types having the method is enough
                            if ($non_existent_method_ids
                                && count($non_existent_method_ids) === count($function_id_parts)
                                && !$param_type->hasString()
                                && !$param_type->hasArray()
                                && $context->check_methods
                            ) {
                                if (MethodAnalyzer::checkMethodExists(
                                    $codebase,
                                    $non_existent_method_ids[0],
                                    $arg_location,
                                    $statements_analyzer->getSuppressedIssues(),
                                ) === false
                                ) {
                                    return;
                                }
                            }
                        } else {
                            if (!$param_type->hasString()
                                && !$param_type->hasArray()
                                && $context->check_functions
                                && !self::isXmlHandlerMethod(
                                    $statements_analyzer,
                                    $cased_method_id,
                                    $function_id,
                                    $arg_location,
                                    $context,
                                )
                                && CallAnalyzer::checkFunctionExists(
                                    $statements_analyzer,
                                    $function_id,
                                    $arg_location,
                                    false,
                                    $context,
                                ) === false
                            ) {
                                return;
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * Whether the name given as the handler of an XML parser is that of a method of the class of the code, which
     * `xml_set_object($parser, $this)` makes the parser call. The method is then used.
     * The object may be given to the parser in another method, so that call isn't looked for.
     */
    private static function isXmlHandlerMethod(
        StatementsAnalyzer $statements_analyzer,
        ?string $cased_method_id,
        string $name,
        CodeLocation $location,
        Context $context,
    ): bool {
        return $cased_method_id !== null
            && $context->self !== null
            && str_starts_with(strtolower($cased_method_id), 'xml_set_')
            && InternalCallMapHandler::inCallMap($cased_method_id)
            && $statements_analyzer->codebase->methodExists(
                new MethodIdentifier($context->self, strtolower($name)),
                $context->calling_method_id,
                $location,
                $statements_analyzer,
            );
    }

    /**
     * Whether the method is a `@method static` that __callStatic() runs
     */
    private static function isMagicStaticMethod(Codebase $codebase, MethodIdentifier $method_id): bool
    {
        $class_storage = $codebase->classlikes->getStorageFor($method_id->fq_class_name);

        return isset($class_storage?->pseudo_static_methods[$method_id->method_name])
            && $codebase->methodExists(new MethodIdentifier($method_id->fq_class_name, '__callstatic'));
    }

    /**
     * Whether the variable given to a param may still hold null after the call: a type variable takes null as one more
     * of its bounds, unless its constraint or the native type of the param rejects it
     *
     * @param (Closure[_](): Union)|null $signature_param_type
     * @psalm-pure
     */
    private static function takesNull(Union $param_type, ?Closure $signature_param_type): bool
    {
        if ($param_type->isNullable()) {
            return true;
        }

        return array_any(
            $param_type->getAtomicTypes(),
            static fn(Atomic $atomic_type): bool => $atomic_type instanceof TTypeVariable
                && self::acceptsNull($atomic_type->bounds->upper_bounds[0]->type ?? null),
        ) && self::acceptsNull($signature_param_type ? $signature_param_type() : null);
    }

    /**
     * Whether a type, or a missing one, lets a value be null
     *
     * @psalm-pure
     */
    private static function acceptsNull(?Union $type): bool
    {
        return $type === null || $type->isNullable() || $type->hasMixed();
    }

    /**
     * Whether PHP throws a TypeError for the null the argument may hold: the native type of the param is checked at
     * runtime, whatever its docblock says
     *
     * @param (Closure[_](): Union)|null $signature_param_type
     * @psalm-pure
     */
    private static function nativeTypeRejectsNull(Union $input_type, ?Closure $signature_param_type): bool
    {
        return $signature_param_type !== null
            && $input_type->isNullable()
            && !self::acceptsNull($signature_param_type());
    }

    /**
     * @param (Closure(): Union)|null $signature_param_type
     * @param TKeyedArray|TArray|TClassStringMap|null $unpacked_array see verifyType()
     */
    private static function coerceValueAfterGatekeeperArgument(
        StatementsAnalyzer $statements_analyzer,
        Union $input_type,
        bool $input_type_changed,
        PhpParser\Node\Expr $input_expr,
        Union $param_type,
        ?Closure $signature_param_type,
        Context $context,
        bool $unpack,
        ?Atomic $unpacked_array,
    ): void {
        if ($param_type->hasUnconstrainedMixed()
            || ($unpack && !$unpacked_array instanceof TArray && !$unpacked_array instanceof TKeyedArray)
        ) {
            return;
        }

        $var_id = ExpressionIdentifier::getVarId(
            $input_expr,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        // the call doesn't define an undefined variable
        if (!$var_id
            || ($input_expr instanceof PhpParser\Node\Expr\Variable && !isset($context->vars_in_scope[$var_id]))
        ) {
            return;
        }

        if (!$input_type_changed && $param_type->from_docblock && !$input_type->hasMixed()) {
            $types = $input_type->getAtomicTypes();
            foreach ($param_type->getAtomicTypes() as $param_atomic_type) {
                if ($param_atomic_type instanceof TGenericObject) {
                    foreach ($types as &$input_atomic_type) {
                        if ($input_atomic_type instanceof TGenericObject
                            && $input_atomic_type->value === $param_atomic_type->value
                        ) {
                            $new_type_params = [];
                            foreach ($input_atomic_type->type_params as $i => $type_param) {
                                // a `*` param says nothing about what the value holds
                                if ($type_param->isNever()
                                    && isset($param_atomic_type->type_params[$i])
                                    && $param_atomic_type->getProjection($i) !== TypeArgumentProjection::Star
                                ) {
                                    $input_type_changed = true;

                                    $new_type_params[$i] = $param_atomic_type->type_params[$i];
                                }
                            }
                            if ($new_type_params !== []) {
                                $input_atomic_type = (new TGenericObject(
                                    $input_atomic_type->value,
                                    [...$input_atomic_type->type_params, ...$new_type_params],
                                    $input_atomic_type->remapped_params,
                                    false,
                                    $input_atomic_type->extra_types,
                                ))->setProjections($input_atomic_type->getProjections());
                            }
                        }
                    }
                    unset($input_atomic_type);
                }
            }

            if ($input_type_changed) {
                $input_type = new Union($types);
            } elseif (!self::nativeTypeRejectsNull($input_type, $signature_param_type)) {
                return;
            }
        }


        $was_cloned = false;

        // a variable that is only null keeps it: no type would be left
        if ($input_type->isNullable()
            && !$input_type->isNull()
            && !self::takesNull($param_type, $signature_param_type)
        ) {
            $input_type = $input_type->getBuilder();
            $was_cloned = true;
            $input_type->removeType('null');
            $input_type = $input_type->freeze();
        }

        if ($input_type->getId() === $param_type->getId()) {
            // PHP doesn't check the type of a param that only a docblock gives, as `int<1, 10>`
            if ($input_type->from_docblock && !$param_type->from_docblock) {
                $input_type = $input_type->setFromDocblock(false);
            }
        } elseif ($input_type->hasMixed() && $signature_param_type) {
            $was_cloned = true;
            $parent_nodes = $input_type->parent_nodes;
            $by_ref = $input_type->by_ref;
            $signature_type = $signature_param_type();
            $input_type = $signature_type->setProperties([
                'ignore_nullable_issues' => $signature_type->isNullable(),
                'parent_nodes' => $parent_nodes,
                'by_ref' => $by_ref,
            ]);
        }

        if (!$was_cloned
            && !$input_type_changed
            && ($unpack || ($context->vars_in_scope[$var_id] ?? null) === $input_type)
        ) {
            if (!$unpack && $input_type->kind_from_docblock && !$param_type->from_docblock) {
                $context->vars_in_scope[$var_id] = $input_type->setProperties(['kind_from_docblock' => false]);
            }

            return;
        }

        if ($context->inside_conditional && !isset($context->assigned_var_ids[$var_id])) {
            $context->assigned_var_ids[$var_id] = 0;
        }

        if ($was_cloned) {
            $context->removeVarFromConflictingClauses($var_id, null, $statements_analyzer, false);
        }

        if ($unpacked_array instanceof TArray || $unpacked_array instanceof TKeyedArray) {
            // the elements flow from the whole array again
            $input_type = $input_type->setParentNodes([]);
            $parent_nodes = $statements_analyzer->node_data->getType($input_expr)->parent_nodes ?? [];

            if ($unpacked_array instanceof TKeyedArray && $unpacked_array->is_list) {
                $unpacked_array = $unpacked_array->isNonEmpty()
                    ? Type::getNonEmptyListAtomic($input_type)
                    : Type::getListAtomic($input_type);
            } else {
                if ($unpacked_array instanceof TKeyedArray) {
                    $unpacked_array = $unpacked_array->getGenericArrayType();
                }

                $unpacked_array = $unpacked_array->setTypeParams([$unpacked_array->type_params[0], $input_type]);
            }

            $context->vars_in_scope[$var_id] = (new Union([$unpacked_array]))->setParentNodes($parent_nodes);
        } else {
            $context->vars_in_scope[$var_id] = $input_type;
        }
    }

    /**
     * What is added to and removed from an argument: the HTML of what code running from the command line prints, and,
     * where taint analysis runs, what the handlers add and remove and what its type can't hold
     *
     * @return array{int, int}
     */
    private static function getArgumentTaints(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $expr,
        string $cased_method_id,
        int $argument_offset,
        Union $input_type,
        CodeLocation $arg_location,
        int $param_sinks,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $dispatcher = $codebase->config->eventDispatcher;

        [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($expr, $context);

        // printed by code only running from the command line: to a terminal
        if ($expr->getAttribute(CliOutput::PRINTED_ATTRIBUTE) === true) {
            $removed_taints |= CliOutput::HTML_TAINTS;
        }

        if (!$statements_analyzer->getTaintFlowGraphWithSuppressed()) {
            return [$added_taints, $removed_taints];
        }

        [$call_added_taints, $call_removed_taints] = $dispatcher->getCallTaints(
            $codebase,
            $cased_method_id,
            $argument_offset,
            $input_type,
            $arg_location,
        );

        // an int the code capped to a delay (min($seconds, 5)) can't make a parameter that sleeps wait for as long as
        // the client chooses. Any other one may scale it, and curl_setopt() takes speed limits too, which are the
        // slowest when they are the smallest
        if (($param_sinks & TaintKind::INPUT_SLEEP) !== 0 && self::isCappedDelay($input_type)) {
            $removed_taints |= TaintKind::INPUT_SLEEP;
        }

        return [
            $added_taints | $call_added_taints,
            $removed_taints | $call_removed_taints | $input_type->getTaintsToRemove($codebase->getInputTaints()),
        ];
    }

    /**
     * Whether an int is capped to a delay: a range with a bound above a minute, or one that arithmetic left
     * (`& 0xFFFF`), is not such a cap
     *
     * @psalm-pure
     */
    private static function isCappedDelay(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic->isFromTypeVariable()
                || !$atomic instanceof TIntRange
                || $atomic->max_bound === null
                || $atomic->max_bound > 60
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-pure
     */
    private static function hasStringableObject(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TObjectWithProperties && isset($atomic_type->methods['__tostring'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Signals the __toString calls of the objects that the callback passed to a builtin of
     * CALLBACK_RESULT_TO_STRING_BUILTINS returns: the builtin converts them to strings
     */
    private static function signalCallbackResultToStringCalls(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $builtin_id,
        int $argument_offset,
        Union $input_type,
        PhpParser\Node\Expr $expr,
    ): void {
        $callback = self::CALLBACK_RESULT_TO_STRING_BUILTINS[strtolower($builtin_id)] ?? null;

        if ($callback === null || $callback[0] !== $argument_offset) {
            return;
        }

        $callback_type = $callback[1] ? CastAnalyzer::getArrayValueType($input_type) : $input_type;

        foreach ($callback_type?->getAtomicTypes() ?? [] as $atomic_type) {
            $callable = CallableTypeComparator::getCallableFromAtomic(
                $statements_analyzer->codebase,
                $atomic_type,
                null,
                $statements_analyzer,
                $context,
            );

            if ($callable?->return_type === null) {
                continue;
            }

            $returned_types = array_values($callable->return_type->getAtomicTypes());

            // the receiver of __toString is what the callback returns, located at the callback
            $result = new VirtualPipeValue($callable->return_type, $expr->getAttributes());
            $statements_analyzer->node_data->setType($result, $callable->return_type);

            foreach (CastAnalyzer::getStringConvertedObjects($returned_types) as $object) {
                MethodCallPurityAnalyzer::signalImplicitToStringCall(
                    $statements_analyzer,
                    $context,
                    $result,
                    $object,
                    $expr,
                );
            }
        }
    }

    /**
     * The argument with the objects its parameter converts to strings converted: their __toString calls are signalled,
     * and what they return goes into the argument. A builtin (named by $builtin_id) without a string parameter that
     * takes an array of strings (vsprintf, str_replace) converts the objects among its values, and one in
     * TO_STRING_RESULT_BUILTINS, whose parameter types don't say so, converts them too.
     */
    private static function convertArgumentObjects(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ?string $builtin_id,
        int $argument_offset,
        Union $input_type,
        PhpParser\Node\Expr $expr,
        bool $string_param,
        bool $converts_to_string,
        bool $is_unpacked,
    ): Union {
        if (!$input_type->isString() && ($string_param || ($converts_to_string && $input_type->hasObjectType()))) {
            // the argument check reports a bad argument itself, but the implicit __toString call is signalled
            // whether or not a data-flow graph is built
            $string_type = CastAnalyzer::castStringAttempt(
                $statements_analyzer,
                $context,
                $input_type,
                $expr,
                false,
            );

            // a string parameter takes the whole value as a string; any other only converts its objects, and what
            // else the value may be keeps its own flow
            if ($string_param) {
                $input_type = $string_type;
            } else {
                $input_type = $input_type->setParentNodes($input_type->isObjectType()
                    ? $string_type->parent_nodes
                    : [...$input_type->parent_nodes, ...$string_type->parent_nodes]);
            }
        }

        if ($builtin_id === null || $string_param) {
            return $input_type;
        }

        if ($converts_to_string) {
            $value_type = CastAnalyzer::getArrayValueType($input_type);

            if ($value_type && $value_type->hasObjectType()) {
                $string_type = CastAnalyzer::castStringAttempt(
                    $statements_analyzer,
                    $context,
                    $value_type,
                    $expr,
                    false,
                );

                if (!$is_unpacked) {
                    $input_type = $input_type->setParentNodes([
                        ...$input_type->parent_nodes,
                        ...$string_type->parent_nodes,
                    ]);
                }
            }
        }

        $to_string_result = self::TO_STRING_RESULT_BUILTINS[strtolower($builtin_id)] ?? null;

        if ($to_string_result === null || $is_unpacked || !$statements_analyzer->data_flow_graph) {
            return $input_type;
        }

        $converted_type = $to_string_result === true
            ? CastAnalyzer::getArrayValueType($input_type)
            : ($to_string_result === $argument_offset ? $input_type : null);

        if (!$converted_type || !$converted_type->hasObjectType()) {
            return $input_type;
        }

        return $input_type->setParentNodes([
            ...$input_type->parent_nodes,
            ...CastAnalyzer::getStringConversionParentNodes($statements_analyzer, $context, $expr, $converted_type),
        ]);
    }

    private static function getIterableValueType(Codebase $codebase, Union $iterable_type): Union
    {
        $value_type = null;

        foreach ($iterable_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type->isIterable($codebase)) {
                $value_type = Type::combineUnionTypes(
                    $value_type,
                    $codebase->getKeyValueParamsForTraversableObject($atomic_type)[1],
                );
            }
        }

        return $value_type ?? Type::getMixed();
    }

    /**
     * The type and taint flow of the element of an unpacked argument that a parameter takes, null if another unpacked
     * argument can give the parameter its value
     */
    public static function getUnpackedArgumentElement(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $unpacked_expr,
        Union $unpacked_type,
        FunctionLikeParameter $function_param,
        int $unpacked_argument_offset,
        Context $context,
    ): ?Union {
        if ($unpacked_type->hasMixed()) {
            $element_type = $unpacked_type;
        } elseif ($unpacked_type->hasArray()) {
            $element_type = self::getUnpackedElementType(
                $statements_analyzer,
                self::getPositionalShape($unpacked_type->getArray(), $function_param),
                $function_param,
                $unpacked_argument_offset,
            );
            if ($element_type === null) {
                return null;
            }
        } else {
            $element_type = self::getIterableValueType($statements_analyzer->codebase, $unpacked_type);
        }

        return self::addUnpackedElementFlow(
            $statements_analyzer,
            $unpacked_expr,
            $element_type,
            $function_param,
            $unpacked_argument_offset,
            $context,
        );
    }

    /**
     * The type of the element of an unpacked argument a parameter takes, with a fetch of it from the argument unless it
     * has a flow of its own: an element of an array may be known only from what was given to the whole array, and one
     * of an object comes from iterating it
     */
    private static function addUnpackedElementFlow(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $unpacked_expr,
        Union $element_type,
        FunctionLikeParameter $function_param,
        int $unpacked_argument_offset,
        Context $context,
    ): Union {
        $unpacked_type = $statements_analyzer->node_data->getType($unpacked_expr);

        if (!$unpacked_type || !$unpacked_type->parent_nodes || !$statements_analyzer->data_flow_graph) {
            return $element_type;
        }

        $fetched_keys = [];
        $atomic_types = $unpacked_type->getAtomicTypes();

        while ($atomic_type = array_shift($atomic_types)) {
            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = [...$atomic_types, ...$atomic_type->as->getAtomicTypes()];
            } elseif ($atomic_type instanceof TKeyedArray) {
                // the parameters before a variadic one take all the elements
                if ($element_type->isNever()) {
                    continue;
                }

                $fetched_key = self::getFetchedUnpackedKey(
                    $statements_analyzer->codebase,
                    $atomic_type,
                    $function_param,
                    $unpacked_argument_offset,
                );

                if ($fetched_key) {
                    $fetched_keys[$fetched_key->getId()] = $fetched_key;
                }
            } elseif ($atomic_type instanceof TArray) {
                if (!$element_type->parent_nodes) {
                    $fetched_keys['array-key'] = Type::getArrayKey();
                }
            } elseif ($atomic_type instanceof TIterable) {
                $fetched_keys['array-key'] = Type::getArrayKey();
            }
        }

        foreach ($fetched_keys as $fetched_key) {
            $element_type = self::addUnpackedElementFetch(
                $statements_analyzer,
                $unpacked_expr,
                $unpacked_type,
                $element_type,
                $fetched_key,
                $unpacked_argument_offset,
            );
        }

        return $element_type->addParentNodes(
            ForeachAnalyzer::getIterationValueNodes($statements_analyzer, $unpacked_expr, $unpacked_type, $context),
        );
    }

    /**
     * The type of an element of an unpacked array, with a fetch of $key from the array
     */
    private static function addUnpackedElementFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $unpacked_expr,
        Union $unpacked_type,
        Union $element_type,
        Union $key,
        int $unpacked_argument_offset,
    ): Union {
        $is_any_key = !$key->isSingleLiteral();
        $fetched_type = Type::getMixed();
        $fetched_key = $key;

        ArrayFetchAnalyzer::taintArrayFetch(
            $statements_analyzer,
            $unpacked_expr,
            'unpacked #' . ($unpacked_argument_offset + 1) . ($is_any_key ? '' : '[' . $key->getId() . ']'),
            $fetched_type,
            $fetched_key,
            null,
            $unpacked_type,
        );

        return $element_type->addParentNodes($fetched_type->parent_nodes);
    }

    /**
     * The key of the element of an unpacked array that a parameter takes from the array itself: any key for a variadic
     * parameter, which takes many, and null if it takes none, or only elements having flows of their own
     */
    private static function getFetchedUnpackedKey(
        Codebase $codebase,
        TKeyedArray $array,
        FunctionLikeParameter $function_param,
        int $unpacked_argument_offset,
    ): ?Union {
        $has_flow = $array->fallback_params === null || $array->fallback_params[1]->parent_nodes !== [];

        if ($function_param->is_variadic) {
            foreach ($array->properties as $key => $property) {
                if (!is_int($key) || !$array->is_list || $key >= $unpacked_argument_offset) {
                    $has_flow = $has_flow && $property->parent_nodes !== [];
                }
            }

            return $has_flow ? null : Type::getArrayKey();
        }

        $key = null;

        if ($codebase->analysis_php_version_id >= 8_00_00 && isset($array->properties[$function_param->name])) {
            $key = $function_param->name;
        } elseif ($array->is_list && isset($array->properties[$unpacked_argument_offset])) {
            $key = $unpacked_argument_offset;
        } elseif (!$array->is_list && $array->fallback_params === null) {
            $key = self::getKeyAtPosition($array, $unpacked_argument_offset);
        }

        if ($key !== null) {
            if ($array->properties[$key]->parent_nodes !== []) {
                return null;
            }

            return is_int($key) ? Type::getInt(false, $key) : Type::getString($key);
        }

        return $has_flow ? null : Type::getArrayKey();
    }

    /**
     * Whether the method is private in the class it appears in, where a `use` may adapt the visibility a trait gives it
     *
     * @psalm-capabilities read-props
     */
    private static function isPrivateMethod(
        Codebase $codebase,
        MethodIdentifier $method_id,
        ?FunctionLikeStorage $method_storage,
    ): bool {
        if (!$method_storage instanceof MethodStorage) {
            return false;
        }

        $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);
        $adapted_visibility = $appearing_method_id
            ? $codebase->classlike_storage_provider->get($appearing_method_id->fq_class_name)
                ->trait_visibility_map[$appearing_method_id->method_name] ?? null
            : null;

        return ($adapted_visibility ?? $method_storage->visibility) === ClassLikeAnalyzer::VISIBILITY_PRIVATE;
    }

    /**
     * The method a call of parent::/self:: goes into the body of, analyzed for the class of `$this`, and the suffix of
     * the nodes of that body, null if there is no such body
     *
     * @return array{MethodIdentifier, string}|null
     */
    private static function getCalledBody(
        StatementsAnalyzer $statements_analyzer,
        ?MethodIdentifier $method_id,
        PhpParser\Node\Expr $expr,
    ): ?array {
        /** @var string|null $body_class set by StaticCallAnalyzer */
        $body_class = $expr->getAttribute(InheritedMethodTaints::BODY_CLASS_ATTRIBUTE);

        if ($body_class === null || !$method_id) {
            return null;
        }

        $declaring_method_id = $statements_analyzer->codebase->methods->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null) {
            return null;
        }

        $suffix = InheritedMethodTaints::getBodySuffix($statements_analyzer, $body_class, $declaring_method_id);

        return $suffix === null ? null : [$declaring_method_id, $suffix];
    }

    /**
     * The node of the parameter that the argument $expr at $offset of a call takes, null for a callable without
     * storage.
     *
     * The node id (`Class::method#offset`) is shared by every call of the method, so its location and sink taints
     * must be a function of that identity -- derived from the method's single (declaring) storage. The node is keyed
     * by the parameter's declared index (see getParameterOffset() / getForMethodArgumentById()), not by its position
     * in this call, so a named argument resolves to the same node as the equivalent positional one (and as the method
     * body's parameter node). When the caller has no storage it is resolved from the cased method id.
     */
    public static function getParameterNode(
        StatementsAnalyzer $statements_analyzer,
        string $cased_method_id,
        ?MethodIdentifier $method_id,
        ?FunctionLikeStorage $function_storage,
        FunctionLikeParameter $function_param,
        int $offset,
        PhpParser\Node\Expr $expr,
        bool $in_call_map,
        ?CodeLocation $specialization_location,
    ): ?DataFlowNode {
        $methods = $statements_analyzer->codebase->methods;
        $called_body = self::getCalledBody($statements_analyzer, $method_id, $expr);

        if ($called_body !== null) {
            [$declaring_method_id, $body_suffix] = $called_body;
            $declaring_storage = $methods->getStorage($declaring_method_id);

            return InheritedMethodTaints::withMethodSuffix(
                $declaring_method_id,
                $body_suffix,
                static fn(): DataFlowNode => DataFlowNode::getForMethodArgument(
                    $methods->getCasedMethodId($declaring_method_id),
                    DataFlowNode::getParameterOffset($declaring_storage, $function_param, $offset),
                    $declaring_storage,
                    $specialization_location,
                ),
            );
        }

        if ($function_storage) {
            return DataFlowNode::getForMethodArgument(
                $cased_method_id,
                DataFlowNode::getParameterOffset($function_storage, $function_param, $offset),
                $function_storage,
                $specialization_location,
            );
        }

        return $in_call_map
            ? null
            : DataFlowNode::getForMethodArgumentById(
                $methods,
                $cased_method_id,
                $offset,
                $specialization_location,
                $function_param,
            );
    }

    private static function processTaintedness(
        StatementsAnalyzer $statements_analyzer,
        string $cased_method_id,
        ?MethodIdentifier $method_id,
        int $argument_offset,
        CodeLocation $arg_location,
        CodeLocation $function_call_location,
        ?FunctionLikeStorage $function_storage,
        FunctionLikeParameter $function_param,
        Union $input_type,
        PhpParser\Node\Expr $expr,
        Context $context,
        bool $specialize_taint,
        bool $in_call_map,
        ?string $argument_name = null,
        ?int $unpacked_argument_offset = null,
        bool $converts_to_string = false,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if ($unpacked_argument_offset !== null) {
            $input_type = self::addUnpackedElementFlow(
                $statements_analyzer,
                $expr,
                $input_type,
                $function_param,
                $unpacked_argument_offset,
                $context,
            );
        }

        if ($in_call_map) {
            self::signalCallbackResultToStringCalls(
                $statements_analyzer,
                $context,
                $cased_method_id,
                $argument_offset,
                $input_type,
                $expr,
            );
        }

        $input_type = self::convertArgumentObjects(
            $statements_analyzer,
            $context,
            $in_call_map ? $cased_method_id : null,
            $argument_offset,
            $input_type,
            $expr,
            $function_param->type && $function_param->type->isString(),
            $converts_to_string,
            $unpacked_argument_offset !== null,
        );

        if (!$graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
            return;
        }

        $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        [$added_taints, $removed_taints] = self::getArgumentTaints(
            $statements_analyzer,
            $context,
            $expr,
            $cased_method_id,
            $argument_offset,
            $input_type,
            $arg_location,
            $function_param->sinks,
        );

        $callable_kind = $in_call_map ? 'builtin' : ($method_id ? 'magic-method' : 'callable-object');

        $specialization_location = $specialize_taint ? $function_call_location : null;

        // the node of the parameter that the argument at $offset of this call takes, if it has storage
        $get_method_node = static fn(int $offset): ?DataFlowNode => self::getParameterNode(
            $statements_analyzer,
            $cased_method_id,
            $method_id,
            $function_storage,
            $function_param,
            $offset,
            $expr,
            $in_call_map,
            $specialization_location,
        );

        $method_node = $get_method_node($argument_offset);
        if ($method_node && $taint_flow_graph && !$in_call_map) {
            self::addVariadicArgumentPath($taint_flow_graph, $function_param, $method_node, $get_method_node);
        }

        $method_node ??= DataFlowNode::getForCallableArg(
            $callable_kind,
            $cased_method_id,
            $argument_offset,
            $specialization_location,
        );

        // A virtual call of a method on a class may run an override of a class extending it: the call goes to
        // them, as well as to the parameter of its method. But that parameter is also where the calls on the
        // classes extending it go when they inherit the method, which can't run those overrides: what the call
        // dispatches to the overrides goes through a node of its own, not the parameter. That node is shared by
        // the virtual calls of the method on the class, so that their number doesn't multiply its paths.
        $dispatch_routes = $taint_flow_graph
            && $method_id
            && $method_id->method_name !== '__construct'
            // a call naming its class (parent::, self::, A::) runs that method only (see StaticCallAnalyzer)
            && $expr->getAttribute(self::NON_VIRTUAL_CALL_ATTRIBUTE) !== true
            // so does a call of a private method on an object
            && ($expr->getAttribute(self::NON_VIRTUAL_CALL_ATTRIBUTE) === false
                || !self::isPrivateMethod($codebase, $method_id, $function_storage))
                ? self::getDispatchRoutes(
                    $statements_analyzer,
                    $taint_flow_graph,
                    $method_id,
                    $function_storage,
                    $function_param,
                    $argument_offset,
                    $argument_name,
                    $unpacked_argument_offset,
                    $expr,
                    $function_call_location,
                )
                : [];

        $declaring_method_id = $method_id && $taint_flow_graph
            ? $codebase->methods->getDeclaringMethodId($method_id)
            : null;

        $declaring_storage = null;
        $cased_body_method_id = null;

        // a magic method has none
        if ($method_id && $taint_flow_graph && $declaring_method_id) {
            $declaring_storage = $codebase->methods->getStorage($declaring_method_id);
            // the parameters of the body of the method are keyed by the class it is analyzed as one of (see
            // FunctionLikeAnalyzer::getBodyMethodId())
            $cased_body_method_id = FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $method_id);

            if (self::getCalledBody($statements_analyzer, $method_id, $expr) === null
                && strtolower($cased_body_method_id) !== strtolower($cased_method_id)
            ) {
                // the body of the method analyzed for the class of the object, if it is (see InheritedMethodTaints)
                $body_suffix = InheritedMethodTaints::getBodySuffix(
                    $statements_analyzer,
                    $method_id->fq_class_name,
                    $declaring_method_id,
                );
                // Specialized like $method_node: that node has an outgoing edge, so it is
                // propagated from as-is rather than entered as a specialized call. An edge
                // into the unspecialized declaring parameter would take the flow into the body
                // with no call-site context, and out of it through every call's return.
                $get_body_node = static fn(int $offset): DataFlowNode => InheritedMethodTaints::withMethodSuffix(
                    $declaring_method_id,
                    $body_suffix,
                    static fn(): DataFlowNode => DataFlowNode::getForMethodArgument(
                        $cased_body_method_id,
                        DataFlowNode::getParameterOffset($declaring_storage, $function_param, $offset),
                        $declaring_storage,
                        $specialization_location,
                    ),
                );
                $new_sink = $get_body_node($argument_offset);

                $taint_flow_graph->addNode($new_sink);
                // what this call's argument adds and removes is on its own path into $method_node, which the
                // other calls may share: on this one, it would apply to theirs too, the last call deciding for all
                $taint_flow_graph->addPath($method_node, $new_sink, 'arg');
                self::addVariadicArgumentPath($taint_flow_graph, $function_param, $new_sink, $get_body_node);
            }
        }

        $graph->addNode($method_node);

        if ($taint_flow_graph && $function_storage) {
            // keyed as the body of the method keys its callable parameters
            $callable_param_method_id = $cased_body_method_id ?? $cased_method_id;
            $callable_param_storage = $declaring_storage ?? $function_storage;

            $callable_param_offset = DataFlowNode::getCallableParameterOffset(
                $callable_param_storage,
                $function_param,
                $argument_offset,
            );

            // a builtin calls its callables out of the analyzed code: they matter only to the flows of its stub
            if (!$in_call_map
                || isset($callable_param_storage->return_source_callable_params[$callable_param_offset])
                || isset($callable_param_storage->callable_param_argument_sources[$callable_param_offset])
                || isset($callable_param_storage->callable_param_argument_callable_sources[$callable_param_offset])
                || isset($callable_param_storage->callable_param_argument_this_sources[$callable_param_offset])
                || array_any(
                    $callable_param_storage->taint_store_reads,
                    static fn(array $read): bool => $read['callable_param'] === $callable_param_offset,
                )
            ) {
                FunctionCallReturnTypeFetcher::taintCallablePassedToParam(
                    $statements_analyzer,
                    $taint_flow_graph,
                    $callable_param_method_id,
                    $callable_param_offset,
                    $callable_param_storage,
                    $specialization_location,
                    $input_type,
                    $arg_location,
                );
            }

            if ($method_id && $dispatch_routes !== []) {
                self::taintCallablePassedToOverrides(
                    $statements_analyzer,
                    $taint_flow_graph,
                    $method_id,
                    $callable_param_offset,
                    $input_type,
                    $arg_location,
                    $function_call_location,
                );
            }
        }

        // each parameter an unpacked argument fills takes its own elements of it
        $argument_value_node = DataFlowNode::getForAssignment(
            'call to ' . $cased_method_id
                . ($unpacked_argument_offset !== null ? ' unpacked #' . ($unpacked_argument_offset + 1) : ''),
            $arg_location,
        );

        $graph->addNode($argument_value_node);

        $graph->addPath(
            $argument_value_node,
            $method_node,
            'arg',
            $added_taints,
            $removed_taints,
        );

        if ($taint_flow_graph && !$in_call_map && self::mayTakeObjectsAndOthers($function_param)) {
            $taint_flow_graph->addArgument(
                $argument_value_node,
                $method_node,
                $unpacked_argument_offset !== null || self::mayBeObject($input_type),
            );
        }

        if ($taint_flow_graph) {
            ShellCommandTaints::addArgumentSink(
                $taint_flow_graph,
                $cased_method_id,
                $function_param,
                $input_type,
                $argument_value_node,
                $arg_location,
                $unpacked_argument_offset !== null,
            );

            self::addArgumentArraySinks(
                $codebase,
                $taint_flow_graph,
                $method_id,
                $function_param,
                $argument_offset,
                $dispatch_routes !== [],
                $argument_value_node,
                $added_taints,
                $removed_taints,
            );
        }

        if ($taint_flow_graph && $method_id && $function_storage) {
            self::addInheritedParamSinks(
                $codebase,
                $taint_flow_graph,
                $method_id,
                $function_storage,
                $function_param,
                $argument_offset,
                $cased_method_id,
                $arg_location,
                $argument_value_node,
                $added_taints,
                $removed_taints,
            );
        }

        if ($taint_flow_graph) {
            foreach ($dispatch_routes as [$dispatch_node, $element_type]) {
                if ($element_type === null) {
                    $taint_flow_graph->addPath(
                        $argument_value_node,
                        $dispatch_node,
                        'arg',
                        $added_taints,
                        $removed_taints,
                    );
                    // the parameter of an override may take more types
                    $taint_flow_graph->addArgument(
                        $argument_value_node,
                        $dispatch_node,
                        $unpacked_argument_offset !== null || self::mayBeObject($input_type),
                    );

                    continue;
                }

                foreach ($element_type->parent_nodes as $parent_node) {
                    $taint_flow_graph->addPath($parent_node, $dispatch_node, 'arg', $added_taints, $removed_taints);
                }
            }
        }

        // an object, a closure of a method included, gives the class of what is called, not its name
        $argument_removed_taints = ($function_param->sinks & TaintKind::INPUT_CALLABLE) !== 0
            && FunctionCallAnalyzer::isOnlyObjects($input_type)
                ? $removed_taints | TaintKind::INPUT_CALLABLE
                : $removed_taints;

        /** @var mixed $printed_in_method */
        $printed_in_method = $expr->getAttribute(CliOutput::PRINTED_ATTRIBUTE);

        foreach ($input_type->parent_nodes as $parent_node) {
            $graph->addPath(
                $parent_node,
                $argument_value_node,
                'arg',
                $added_taints,
                $argument_removed_taints,
            );

            if ($taint_flow_graph && is_string($printed_in_method)) {
                $taint_flow_graph->addCliOutputPath($parent_node->id, $argument_value_node->id, $printed_in_method);
            }
        }

        $taints = $added_taints & ~$removed_taints;
        if ($taints !== 0 && $taint_flow_graph) {
            $taint_source = $argument_value_node->setTaints($taints);
            $taint_flow_graph->addSource($taint_source);
        }
    }

    /**
     * The sinks of the parameters of the methods $method_id implements or overrides, unless the parameter has sinks of
     * its own, those of the closest methods declaring them, on nodes of this call: the node of the parameter is also
     * where the calls of the methods it overrides go, which their own sinks report already
     */
    private static function addInheritedParamSinks(
        Codebase $codebase,
        TaintFlowGraph $taint_flow_graph,
        MethodIdentifier $method_id,
        FunctionLikeStorage $function_storage,
        FunctionLikeParameter $function_param,
        int $argument_offset,
        string $cased_method_id,
        CodeLocation $arg_location,
        DataFlowNode $argument_value_node,
        int $added_taints,
        int $removed_taints,
    ): void {
        if (self::declaresSinks($function_param)) {
            return;
        }

        $sinks = 0;
        $value_sinks = 0;
        $key_sinks = [];
        $declarations = self::getParamSinkDeclarations(
            $codebase,
            $method_id,
            DataFlowNode::getParameterOffset($function_storage, $function_param, $argument_offset),
            [],
        );

        foreach ($declarations as $class => $param) {
            foreach ($declarations as $other_class => $_) {
                $other_class_storage = $codebase->classlike_storage_provider->get($other_class);

                // a declaration of a class extending or implementing this one's replaces it
                if (isset($other_class_storage->parent_classes[$class])
                    || isset($other_class_storage->class_implements[$class])
                    || isset($other_class_storage->parent_interfaces[$class])
                ) {
                    continue 2;
                }
            }

            $sinks |= $param->sinks;
            $value_sinks |= $param->value_sinks;
            foreach ($param->key_sinks as $key => $taints) {
                $key_sinks[$key] = ($key_sinks[$key] ?? 0) | $taints;
            }
        }

        if ($sinks !== 0) {
            $inherited_sink = DataFlowNode::getForTaint(
                $cased_method_id . '#' . ($argument_offset + 1),
                $arg_location,
                $sinks,
            );
            $taint_flow_graph->addSink($inherited_sink);
            $taint_flow_graph->addPath($argument_value_node, $inherited_sink, 'arg', $added_taints, $removed_taints);
        }

        if ($value_sinks !== 0) {
            $taint_flow_graph->addArgumentValuesSink(
                $argument_value_node,
                $value_sinks,
                $added_taints,
                $removed_taints,
            );
        }

        $taint_flow_graph->addArgumentKeySinks($argument_value_node, $key_sinks, $added_taints, $removed_taints);
    }

    /**
     * The sinks of the values of the array the argument of this call gives a parameter (`$param[*]`, `$param['key']`),
     * on a node of this call: on the node of the parameter, which every call shares, the calls in the same state would
     * be reported as one. A virtual call may run an override of the method, so it takes the sinks of the parameters of
     * the overrides too.
     */
    private static function addArgumentArraySinks(
        Codebase $codebase,
        TaintFlowGraph $taint_flow_graph,
        ?MethodIdentifier $method_id,
        FunctionLikeParameter $function_param,
        int $argument_offset,
        bool $is_virtual,
        DataFlowNode $argument_value_node,
        int $added_taints,
        int $removed_taints,
    ): void {
        $value_sinks = $function_param->value_sinks;
        $key_sinks = $function_param->key_sinks;

        if ($is_virtual && $method_id !== null) {
            [$override_value_sinks, $override_key_sinks] = self::getOverrideArraySinks(
                $codebase,
                $taint_flow_graph,
                $method_id,
                $argument_offset,
            );
            $value_sinks |= $override_value_sinks;

            foreach ($override_key_sinks as $key => $taints) {
                $key_sinks[$key] = ($key_sinks[$key] ?? 0) | $taints;
            }
        }

        if ($value_sinks !== 0) {
            $taint_flow_graph->addArgumentValuesSink(
                $argument_value_node,
                $value_sinks,
                $added_taints,
                $removed_taints,
            );
        }

        $taint_flow_graph->addArgumentKeySinks($argument_value_node, $key_sinks, $added_taints, $removed_taints);
    }

    /**
     * The sinks on the values and on the keys of the array taken by the parameters at $offset (see
     * DataFlowNode::getParameterOffset()) of the methods of the classes extending or implementing the class of
     * $method_id that override it
     *
     * @return array{int, array<array-key, int>}
     */
    private static function getOverrideArraySinks(
        Codebase $codebase,
        TaintFlowGraph $taint_flow_graph,
        MethodIdentifier $method_id,
        int $offset,
    ): array {
        $sinks = $taint_flow_graph->getOverrideArraySinks((string) $method_id, $offset);

        if ($sinks !== null) {
            return $sinks;
        }

        $value_sinks = 0;
        $key_sinks = [];

        foreach (self::getOverrideParams($codebase, $method_id, $offset) as $param) {
            $value_sinks |= $param->value_sinks;

            foreach ($param->key_sinks as $key => $taints) {
                $key_sinks[$key] = ($key_sinks[$key] ?? 0) | $taints;
            }
        }

        $sinks = [$value_sinks, $key_sinks];
        $taint_flow_graph->addOverrideArraySinks((string) $method_id, $offset, $sinks);

        return $sinks;
    }

    /**
     * The parameters at $offset (see DataFlowNode::getParameterOffset()) of the methods of the classes extending or
     * implementing the class of $method_id that override it
     *
     * @return list<FunctionLikeParameter>
     * @psalm-capabilities read-props
     */
    private static function getOverrideParams(Codebase $codebase, MethodIdentifier $method_id, int $offset): array
    {
        return array_map(
            static fn(array $override): FunctionLikeParameter => $override[1]->params[$override[2]],
            self::getOverridesTakingArgument($codebase, $method_id, $offset),
        );
    }

    /**
     * The methods of the classes extending or implementing the class of $method_id that override it, with their storage
     * and the offset of the parameter that takes the argument at $offset
     *
     * @return list<array{MethodIdentifier, MethodStorage, int}>
     * @psalm-capabilities read-props
     */
    private static function getOverridesTakingArgument(
        Codebase $codebase,
        MethodIdentifier $method_id,
        int $offset,
    ): array {
        if (!$codebase->classlike_storage_provider->has($method_id->fq_class_name)) {
            return [];
        }

        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);
        $declaring_method_id = (string) $codebase->methods->getDeclaringMethodId($method_id);
        $overrides = [];

        foreach ($class_storage->dependent_classlikes as $dependent_classlike_lc => $_) {
            $dependent_method_id = new MethodIdentifier($dependent_classlike_lc, $method_id->method_name);
            $dependent_declaring_method_id = $codebase->methods->getDeclaringMethodId($dependent_method_id);

            if ($dependent_declaring_method_id === null
                || (string) $dependent_declaring_method_id === $declaring_method_id
                || !$codebase->methods->hasStorage($dependent_declaring_method_id)
            ) {
                continue;
            }

            $dependent_storage = $codebase->methods->getStorage($dependent_declaring_method_id);
            // an argument after the first its variadic parameter is given has the offset of its own position
            $dependent_offset = isset($dependent_storage->params[$offset])
                ? $offset
                : count($dependent_storage->params) - 1;

            if ($dependent_offset === $offset || ($dependent_offset >= 0
                && $dependent_storage->params[$dependent_offset]->is_variadic)
            ) {
                $overrides[] = [$dependent_method_id, $dependent_storage, $dependent_offset];
            }
        }

        return $overrides;
    }

    /**
     * Whether the parameter has sinks of its own: `@psalm-taint-sink` names it (`none` included), or the sink map of
     * the builtin functions gives it some
     *
     * @psalm-mutation-free
     */
    private static function declaresSinks(FunctionLikeParameter $param): bool
    {
        return $param->declares_sinks || ($param->sinks | $param->value_sinks) !== 0 || $param->key_sinks !== [];
    }

    /**
     * The parameters at $offset (see DataFlowNode::getParameterOffset()) of the methods $method_id implements or
     * overrides that have sinks of their own (see declaresSinks()), by the lowercase name of their class
     *
     * @param array<string, true> $visited
     * @return array<lowercase-string, FunctionLikeParameter>
     * @psalm-capabilities read-props
     */
    private static function getParamSinkDeclarations(
        Codebase $codebase,
        MethodIdentifier $method_id,
        int $offset,
        array $visited,
    ): array {
        if (!$codebase->classlike_storage_provider->has($method_id->fq_class_name)) {
            return [];
        }

        $overridden_method_ids = $codebase->classlike_storage_provider->get($method_id->fq_class_name)
            ->overridden_method_ids[$method_id->method_name] ?? [];

        if ($overridden_method_ids === []) {
            return [];
        }

        $visited[(string) $method_id] = true;
        $declarations = [];

        foreach ($overridden_method_ids as $overridden_method_id) {
            if (isset($visited[(string) $overridden_method_id])
                || !$codebase->methods->hasStorage($overridden_method_id)
            ) {
                continue;
            }

            $visited[(string) $overridden_method_id] = true;
            // an argument after the first its variadic parameter is given has the offset of its own position
            $overridden_param = CallableTemplates::getParamAt(
                $codebase->methods->getStorage($overridden_method_id)->params,
                $offset,
            );

            if ($overridden_param !== null && self::declaresSinks($overridden_param)) {
                $declarations[strtolower($overridden_method_id->fq_class_name)] = $overridden_param;
            }

            $declarations += self::getParamSinkDeclarations($codebase, $overridden_method_id, $offset, $visited);
        }

        return $declarations;
    }

    /**
     * The body of a function-like reads what its variadic parameter is given from the node of the parameter, but an
     * argument it is given after its first has the node of its own position (see DataFlowNode::getParameterOffset()),
     * which the sinks and flows of the parameter take: from there, the argument goes on into the body.
     *
     * @param Closure(int): ?DataFlowNode $get_node the node of the parameter that the argument at an offset takes
     */
    private static function addVariadicArgumentPath(
        TaintFlowGraph $taint_flow_graph,
        FunctionLikeParameter $param,
        DataFlowNode $argument_node,
        Closure $get_node,
    ): void {
        if (!$param->is_variadic) {
            return;
        }

        // the offset of the first argument there can be, which the parameter's own index keys instead
        $param_node = $get_node(0);

        if ($param_node === null || $param_node->id === $argument_node->id) {
            return;
        }

        $variadic_node = DataFlowNode::getForVariadicArguments($param_node);

        $taint_flow_graph->addNode($variadic_node);
        $taint_flow_graph->addPath($argument_node, $variadic_node, 'arg');
    }

    /**
     * Whether a parameter may be given both objects and other values that can be tainted
     *
     * @psalm-mutation-free
     */
    public static function mayTakeObjectsAndOthers(FunctionLikeParameter $param): bool
    {
        return $param->type === null || self::mayBeObjectOrOther($param->type);
    }

    /**
     * Whether a value of type $type may be an object, and may also be another value that can be tainted
     *
     * @psalm-pure
     */
    public static function mayBeObjectOrOther(Union $type): bool
    {
        return !$type->holdsNoObject() && array_any(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => !$atomic instanceof TNamedObject
                && !$atomic instanceof TObject
                && !$atomic instanceof TNull
                && !$atomic instanceof TBool,
        );
    }

    /**
     * Whether an argument of type $type may be an object: an array isn't, whatever it holds
     *
     * @psalm-pure
     */
    public static function mayBeObject(Union $type): bool
    {
        return $type->isFromTypeVariable() || array_any(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => !$atomic instanceof Scalar
                && !$atomic instanceof TNull
                && !$atomic instanceof TArray
                && !$atomic instanceof TKeyedArray,
        );
    }

    /**
     * The nodes that the argument of a virtual call goes through to the overrides of the method, each with the
     * type it takes: null for the argument itself, else an element of an unpacked array, which has the position
     * or the name of its own. An argument unpacked into a variadic parameter takes the elements it is known to
     * have by their position (from its own) or key; else it may be any of them, in any parameter from its offset.
     * The overrides specialized by call take it through the parameters of their specialization for the call at
     * $call_location (see MethodCallReturnTypeFetcher::getReturnDispatchNode()).
     *
     * @return list<array{DataFlowNode, Union|null}>
     */
    private static function getDispatchRoutes(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $taint_flow_graph,
        MethodIdentifier $method_id,
        ?FunctionLikeStorage $function_storage,
        FunctionLikeParameter $function_param,
        int $argument_offset,
        ?string $argument_name,
        ?int $unpacked_argument_offset,
        PhpParser\Node\Expr $expr,
        CodeLocation $call_location,
    ): array {
        $class_storage = $statements_analyzer->codebase->classlike_storage_provider->get(
            $method_id->fq_class_name,
        );

        if ($class_storage->dependent_classlikes === []) {
            return [];
        }

        $param_offset = $function_storage
            ? DataFlowNode::getParameterOffset($function_storage, $function_param, $argument_offset)
            : $argument_offset;

        // [offset, name, whether it may be any following parameter, element]
        $arguments = [[$param_offset, $argument_name, false, null]];

        if ($unpacked_argument_offset !== null && $function_param->is_variadic) {
            $unpacked_type = $statements_analyzer->node_data->getType($expr);
            $unpacked_array = $unpacked_type && $unpacked_type->isSingleAtomic()
                ? $unpacked_type->getSingleAtomic()
                : null;

            if (!$unpacked_array instanceof TKeyedArray || $unpacked_array->fallback_params !== null) {
                $arguments = [[$param_offset, null, true, null]];
            } else {
                $arguments = [];
                $element_index = 0;

                foreach ($unpacked_array->properties as $key => $element) {
                    if ($unpacked_type && $unpacked_type->parent_nodes && !$element->parent_nodes) {
                        $element = self::addUnpackedElementFetch(
                            $statements_analyzer,
                            $expr,
                            $unpacked_type,
                            $element,
                            is_int($key) ? Type::getInt(false, $key) : Type::getString($key),
                            $unpacked_argument_offset,
                        );
                    }

                    if (is_string($key)) {
                        // a fixed parameter of the declared signature takes it: its own argument is the one dispatched
                        foreach ($function_storage->params ?? [] as $declared_param) {
                            if (!$declared_param->is_variadic && $declared_param->name === $key) {
                                continue 2;
                            }
                        }

                        $arguments[] = [$param_offset, $key, false, $element];
                    } elseif ($element_index++ >= $unpacked_argument_offset) {
                        // the ones before are the arguments of the fixed parameters of the declared signature
                        $position = $argument_offset + $element_index - 1 - $unpacked_argument_offset;
                        $arguments[] = [$position, null, false, $element];
                    }
                }
            }
        }

        $routes = [];

        foreach ($arguments as [$offset, $name, $any_following, $element]) {
            $dispatch_nodes = self::getDispatchNodes(
                $statements_analyzer,
                $taint_flow_graph,
                $method_id,
                $function_param,
                $offset,
                $name,
                $any_following,
                $call_location,
            );

            foreach ($dispatch_nodes as $dispatch_node) {
                $routes[] = [$dispatch_node, $element];
            }
        }

        return $routes;
    }

    /**
     * The nodes that the call of the method at $call_location, giving the parameter at $param_offset (or the one of
     * the name $argument_name, if the argument has one), goes through to the overrides of the classes extending it
     * that may run: one shared by the calls for the overrides whose body is shared, and the parameters of this call's
     * specialization of the overrides specialized by call.
     *
     * @return list<DataFlowNode>
     */
    private static function getDispatchNodes(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $taint_flow_graph,
        MethodIdentifier $method_id,
        FunctionLikeParameter $function_param,
        int $param_offset,
        ?string $argument_name,
        bool $any_following,
        CodeLocation $call_location,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);
        // the overrides of the method of the class the call names, by the name it calls it by: a method of a trait
        // has another name in the classes aliasing it
        $cased_method_id = $class_storage->name . '::' . $codebase->methods->getCasedMethodName($method_id);

        $dispatch_node = DataFlowNode::getForDispatch(
            $cased_method_id,
            $param_offset,
            $argument_name,
            $any_following,
        );

        if ($taint_flow_graph->isEmptyDispatch($dispatch_node)) {
            return [];
        }

        $call_specialized_overrides = $taint_flow_graph->getCallSpecializedDispatch($dispatch_node)
            // all the virtual calls go through what the first one adds
            ?? InheritedMethodTaints::outsideOfBodies(static fn(): ?array => self::addDispatch(
                $codebase,
                $taint_flow_graph,
                $dispatch_node,
                $class_storage->dependent_classlikes,
                $method_id,
                $cased_method_id,
                $function_param,
                $param_offset,
                $argument_name,
                $any_following,
            ));

        if ($call_specialized_overrides === null) {
            return [];
        }

        $dispatch_nodes = $taint_flow_graph->hasNode($dispatch_node) ? [$dispatch_node] : [];

        foreach ($call_specialized_overrides as $override) {
            $get_param_node = static fn(int $offset): DataFlowNode => DataFlowNode::getForMethodArgument(
                $override['cased_body_method_id'],
                $offset,
                $override['storage'],
                $call_location,
            );

            foreach ($override['offsets'] as $offset) {
                $param_node = $get_param_node($offset);
                $taint_flow_graph->addNode($param_node);
                self::addOverrideParamSink($taint_flow_graph, $param_node);
                $dispatch_nodes[] = $param_node;

                // one of the arguments after the first of the variadic parameter of the override, see
                // addVariadicArgumentPath()
                if ($override['variadic_offset'] !== null && $offset > $override['variadic_offset']) {
                    $variadic_node = DataFlowNode::getForVariadicArguments(
                        $get_param_node($override['variadic_offset']),
                    );
                    $taint_flow_graph->addNode($variadic_node);
                    $taint_flow_graph->addPath($param_node, $variadic_node, 'arg');
                }
            }
        }

        return $dispatch_nodes;
    }

    /**
     * Links $dispatch_node to the parameters of the overrides whose body is shared by their calls, once, and returns
     * the overrides specialized by call, which each call enters with its own specialization (see getDispatchNodes()),
     * or null if no override may run.
     *
     * @param array<lowercase-string, bool> $dependent_classlikes
     * @return list<CallSpecializedOverride>|null
     */
    private static function addDispatch(
        Codebase $codebase,
        TaintFlowGraph $taint_flow_graph,
        DataFlowNode $dispatch_node,
        array $dependent_classlikes,
        MethodIdentifier $method_id,
        string $cased_method_id,
        FunctionLikeParameter $function_param,
        int $param_offset,
        ?string $argument_name,
        bool $any_following,
    ): ?array {
        $new_sinks = [];
        $variadic_paths = [];
        $call_specialized_overrides = [];

        $cased_method_name = explode('::', $cased_method_id)[1];
        $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

        foreach ($dependent_classlikes as $dependent_classlike_lc => $_) {
            $dependent_classlike_storage = $codebase->classlike_storage_provider->get($dependent_classlike_lc);

            $dependent_method_id = new MethodIdentifier($dependent_classlike_lc, $method_id->method_name);
            $dependent_appearing_method_id = $codebase->methods->getAppearingMethodId($dependent_method_id);
            $dependent_declaring_method_id = $codebase->methods->getDeclaringMethodId($dependent_method_id);
            $dependent_storage = $dependent_declaring_method_id
                && $codebase->methods->hasStorage($dependent_declaring_method_id)
                ? $codebase->methods->getStorage($dependent_declaring_method_id)
                : null;
            $is_override = $dependent_appearing_method_id !== null
                && (string) $dependent_appearing_method_id !== (string) $appearing_method_id;

            // An argument binds to the parameters of the override that take it: a named one the fixed parameter of
            // that name, else the variadic one; one that may be any following the position, each from it; any
            // other the one at its position. The variadic parameter is keyed by position, but never before its own
            // index (see DataFlowNode::getParameterOffset()).
            $dependent_offsets = [$param_offset];
            $dependent_variadic_offset = null;

            foreach ($dependent_storage->params ?? [] as $i => $dependent_param) {
                if ($dependent_param->is_variadic) {
                    $dependent_variadic_offset = $i;
                }
            }

            if (($function_param->is_variadic || $argument_name !== null) && $dependent_storage) {
                $dependent_offsets = $argument_name === null && !$any_following ? [$param_offset] : [];

                foreach ($dependent_storage->params as $i => $dependent_param) {
                    if ($dependent_param->is_variadic) {
                        if ($any_following || $dependent_offsets === []) {
                            $dependent_offsets[] = max($param_offset, $i);
                        }
                    } elseif ($any_following
                        ? $i >= $param_offset
                        : $dependent_param->name === $argument_name
                    ) {
                        $dependent_offsets[] = $i;
                    }
                }

                if ($dependent_offsets === [] && !$function_param->is_variadic) {
                    $dependent_offsets[] = $param_offset;
                }
            }

            // the call goes to the method itself through its own parameter, for the classes inheriting it too
            if (!$is_override) {
                continue;
            }

            // an override specialized by call, with a body, is entered by each call with its own specialization
            if ($dependent_storage
                && $dependent_storage->specialize_call
                && $dependent_storage->location
            ) {
                $cased_body_method_id = FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $dependent_method_id);

                $call_specialized_overrides[$cased_body_method_id] = [
                    'cased_body_method_id' => $cased_body_method_id,
                    'body_method_id' => (string) FunctionLikeAnalyzer::getBodyMethodId(
                        $codebase,
                        $dependent_method_id,
                    ),
                    'storage' => $dependent_storage,
                    'offsets' => $dependent_offsets,
                    'variadic_offset' => $dependent_variadic_offset,
                ];

                continue;
            }

            // The parameter of an override specialized speculatively, in the specialization keyed by the
            // location of the method, which the dispatch of its returns leaves (see
            // MethodCallReturnTypeFetcher::getReturnDispatchNode()): what its body returns of the
            // argument then reaches the call.
            $specialization_location = $dependent_storage
                && $dependent_storage->location
                && TaintFlowGraph::isCallSpecialized(
                    $taint_flow_graph,
                    $codebase,
                    $dependent_storage,
                    $dependent_storage->location,
                )
                    ? $dependent_storage->location
                    : null;

            // the parameters of the body, which the classes inheriting an override share
            $get_new_sink = static fn(int $offset): DataFlowNode => $dependent_storage
                ? DataFlowNode::getForMethodArgument(
                    FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $dependent_method_id),
                    $offset,
                    $dependent_storage,
                    $specialization_location,
                )
                : DataFlowNode::getForCallableArg(
                    'inherited-method',
                    $dependent_classlike_storage->name . '::' . $cased_method_name,
                    $offset,
                );

            foreach ($dependent_offsets as $dependent_offset) {
                $new_sink = $get_new_sink($dependent_offset);
                $new_sinks[$new_sink->id] = $new_sink;

                // one of the arguments after the first of the variadic parameter of the override, see
                // addVariadicArgumentPath()
                if ($dependent_variadic_offset !== null && $dependent_offset > $dependent_variadic_offset) {
                    $variadic_paths[] = [
                        $new_sink,
                        DataFlowNode::getForVariadicArguments($get_new_sink($dependent_variadic_offset)),
                    ];
                }
            }
        }

        $call_specialized_overrides = array_values($call_specialized_overrides);

        if ($new_sinks === [] && $call_specialized_overrides === []) {
            // no override may run: the classes extending this one inherit the method
            $taint_flow_graph->addEmptyDispatch($dispatch_node);

            return null;
        }

        $taint_flow_graph->addCallSpecializedDispatch($dispatch_node, $call_specialized_overrides);

        if ($new_sinks === []) {
            return $call_specialized_overrides;
        }

        $taint_flow_graph->addNode($dispatch_node);

        foreach ($new_sinks as $new_sink) {
            $taint_flow_graph->addNode($new_sink);
            $taint_flow_graph->addPath($dispatch_node, $new_sink, 'arg');
            self::addOverrideParamSink($taint_flow_graph, $new_sink);
        }

        foreach ($variadic_paths as [$from_node, $to_node]) {
            $taint_flow_graph->addNode($to_node);
            $taint_flow_graph->addPath($from_node, $to_node, 'arg');
        }

        return $call_specialized_overrides;
    }

    /**
     * Passes the callables of an argument of a virtual call to the parameter at $param_offset of each override the call
     * may run, as to that of the method it names
     */
    private static function taintCallablePassedToOverrides(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $taint_flow_graph,
        MethodIdentifier $method_id,
        int $param_offset,
        Union $input_type,
        CodeLocation $arg_location,
        CodeLocation $call_location,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $done = [];

        // a variadic parameter of the override takes the callables given at its position and after it, and its flows
        // and body call them all as the parameter
        foreach (self::getOverridesTakingArgument($codebase, $method_id, $param_offset) as [
            $dependent_method_id,
            $dependent_storage,
            $dependent_param_offset,
        ]) {
            $cased_body_method_id = FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $dependent_method_id);

            if (isset($done[$cased_body_method_id])) {
                continue;
            }

            $done[$cased_body_method_id] = true;

            // each call enters an override specialized by call with its own specialization (see getDispatchNodes()),
            // one specialized speculatively with the one keyed by the location of the method, as in addDispatch()
            $specialization_location = null;

            if ($dependent_storage->location) {
                if ($dependent_storage->specialize_call) {
                    $specialization_location = $call_location;
                } elseif (TaintFlowGraph::isCallSpecialized(
                    $taint_flow_graph,
                    $codebase,
                    $dependent_storage,
                    $dependent_storage->location,
                )) {
                    $specialization_location = $dependent_storage->location;
                }
            }

            FunctionCallReturnTypeFetcher::taintCallablePassedToParam(
                $statements_analyzer,
                $taint_flow_graph,
                $cased_body_method_id,
                $dependent_param_offset,
                $dependent_storage,
                $specialization_location,
                $input_type,
                $arg_location,
            );
        }
    }

    /**
     * The parameter of an override a call dispatches to is a sink of what its `@psalm-taint-sink` declares, as for a
     * call naming its class
     */
    private static function addOverrideParamSink(TaintFlowGraph $taint_flow_graph, DataFlowNode $param_node): void
    {
        if ($param_node->taints !== 0) {
            $taint_flow_graph->addSink($param_node);
        }
    }

    /**
     * Resolves type variables appearing inside callable/closure parameter and
     * return positions through their accumulated bounds, leaving everything
     * else untouched (callable signature validation compares shapes
     * structurally and cannot defer a variable to bound reconciliation).
     */
    private static function resolveTypeVariablesInCallables(
        Union $param_type,
        Union $input_type,
        Codebase $codebase,
    ): Union {
        $changed = false;
        $resolved_atomic_types = [];

        foreach ($param_type->getAtomicTypes() as $atomic_type) {
            if (($atomic_type instanceof TCallable || $atomic_type instanceof TClosure)
                && ($atomic_type->params !== null || $atomic_type->return_type !== null)
            ) {
                $new_params = $atomic_type->params;

                if ($new_params !== null) {
                    foreach ($new_params as $param_offset => $callable_param) {
                        if (!$callable_param->type) {
                            continue;
                        }

                        // A parameter position (contravariant) is resolved to a
                        // concrete shape so callable-signature validation can
                        // compare shapes and report a precise error. But when a
                        // type variable there resolves to `mixed`, the resolved
                        // `callable(mixed)` would be silently accepted (the
                        // hasMixed() gate), dropping the coercion; leave the
                        // variable in place so the comparison records a bound
                        // (`_0 <: Item`) that reconciles at the end of the
                        // function-like instead. The same holds when values
                        // flowed into the variable after its construction (e.g.
                        // `$c->add("x")`): the callable receives them too, and
                        // the construction-site shape alone would accept a
                        // callable they don't fit. That is left to bound
                        // reconciliation only for a callable that takes the
                        // construction-site values but none of the later ones:
                        // one that can take some of them is checked against
                        // all of them by the call's template check, and one
                        // that doesn't take the construction-site values is
                        // reported in full here.
                        $param_changed = false;
                        $resolved_param_type = self::resolveTypeVariablesInUnion(
                            $callable_param->type,
                            $codebase,
                            $param_changed,
                        );

                        if (!$param_changed
                            || $resolved_param_type->isMixed()
                            || $resolved_param_type === $callable_param->type
                        ) {
                            continue;
                        }

                        $all_values_type = self::resolveTypeVariablesInUnion(
                            $callable_param->type,
                            $codebase,
                            $param_changed,
                            false,
                        );

                        if ($resolved_param_type->getId() === $all_values_type->getId()
                            || !self::inputCallableParamTakes(
                                $input_type,
                                $param_offset,
                                $resolved_param_type,
                                $all_values_type,
                                $codebase,
                            )
                        ) {
                            $new_params[$param_offset] = $callable_param->setType($resolved_param_type);
                            $changed = true;
                        }
                    }
                }

                // the result of a call the callable returns can still be widened, with the result of this call
                $new_return_type = $atomic_type->return_type
                    ? self::resolveTypeVariablesInUnion(
                        $atomic_type->return_type,
                        $codebase,
                        $changed,
                        from_call: false,
                    )
                    : null;

                $resolved_atomic_types[] = $atomic_type->replace($new_params, $new_return_type);
            } else {
                $resolved_atomic_types[] = $atomic_type;
            }
        }

        if (!$changed) {
            return $param_type;
        }

        // keep the union's own properties (from_docblock, possibly_undefined, ...)
        return $param_type->setTypes($resolved_atomic_types);
    }

    /**
     * Whether a parameter of the callable passed as the argument takes every
     * construction-site value but none of the values the variable holds now.
     */
    private static function inputCallableParamTakes(
        Union $input_type,
        int $param_offset,
        Union $construction_site_type,
        Union $all_values_type,
        Codebase $codebase,
    ): bool {
        foreach ($input_type->getAtomicTypes() as $input_atomic) {
            if (($input_atomic instanceof TCallable || $input_atomic instanceof TClosure)
                && isset($input_atomic->params[$param_offset]->type)
            ) {
                $input_param_type = $input_atomic->params[$param_offset]->type;

                return UnionTypeComparator::isContainedBy($codebase, $construction_site_type, $input_param_type)
                    && !UnionTypeComparator::canBeContainedBy($codebase, $input_param_type, $all_values_type);
            }
        }

        return false;
    }

    /**
     * Resolves type variables in a union through the bounds inferred at their
     * construction site (bounds recorded by later uses already reconcile on
     * their own), or with $construction_site_only false through every value
     * that flowed into them.
     */
    private static function resolveTypeVariablesInUnion(
        Union $type,
        Codebase $codebase,
        bool &$changed,
        bool $construction_site_only = true,
        ?bool $from_call = null,
    ): Union {
        $resolver = new TypeVariableResolver(
            $codebase,
            construction_site_only: $construction_site_only,
            from_call: $from_call,
        );
        $resolver->traverse($type);

        if ($resolver->resolved_a_variable) {
            $changed = true;
        }

        return $type;
    }

    /**
     * Whether $array is a callable relative to the calling class, `["parent", "method"]` or
     * `[$object, "Parent::method"]`
     *
     * @psalm-pure
     */
    private static function isRelativeCallableArray(TKeyedArray $array): bool
    {
        $class = $array->properties[0] ?? null;
        $method = $array->properties[1] ?? null;

        if ($class === null || $method === null || count($array->properties) !== 2) {
            return false;
        }

        return ($class->isSingleStringLiteral()
                && in_array(strtolower($class->getSingleStringLiteral()->value), ['self', 'parent', 'static'], true))
            || ($method->isSingleStringLiteral() && str_contains($method->getSingleStringLiteral()->value, '::'));
    }

    /**
     * Reports a callable relative to the calling class, which PHP deprecates whatever PHP version is analysed
     */
    private static function reportRelativeCallable(
        StatementsAnalyzer $statements_analyzer,
        CodeLocation $location,
    ): void {
        IssueBuffer::maybeAdd(
            new DeprecatedSyntax(
                PhpDeprecations::getDeprecatedSinceMessage(
                    'A callable relative to the calling class',
                    8_02_00,
                    'self::method(...) or [self::class, "method"]',
                ),
                $location,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Whether the code runs without an object: a static closure runs in the scope of the code that defines it
     */
    private static function isInStaticScope(StatementsAnalyzer $statements_analyzer): bool
    {
        $source = $statements_analyzer->getSource();

        while ($source instanceof ClosureAnalyzer && $source->isStatic()) {
            $source = $source->getSource();

            if ($source instanceof StatementsAnalyzer) {
                $source = $source->getSource();
            }
        }

        return $source->isStatic();
    }

    /**
     * The type of the parameter, and of the argument, with the templates of the class the method is called on
     * replaced by what the object binds them to, and those bound to a `*` by `never`: the argument is written to it
     *
     * @param array<string, array<string, Union>> $class_generic_params
     * @return array{Union, Union}
     */
    private static function bindClassTemplates(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Union $param_type,
        Union $arg_value_type,
        int $argument_offset,
        array $class_generic_params,
        ?TemplateResult $template_result,
    ): array {
        $codebase = $statements_analyzer->codebase;

        if ($template_result && $template_result->star_bindings !== []) {
            $param_type = TemplateInferredTypeReplacer::replace(
                $param_type,
                $template_result->getStarInputs(),
                $codebase,
            );
        }

        if ($class_generic_params === []) {
            return [$param_type, $arg_value_type];
        }

        // here we're replacing the param types and arg types with the bound
        // class template params.
        //
        // For example, if we're operating on a class Foo with params TKey and TValue,
        // and we're calling a method "add(TKey $key, TValue $value)" on an instance
        // of that class where we know that TKey is int and TValue is string, then we
        // want to substitute the expected parameters so it's as if we were actually
        // calling "add(int $key, string $value)"
        // the bounds of the function's own templates come from the arguments: a template of that name in an argument is
        // the caller's (a recursive call) or a leaked one, which they don't bind
        $arg_generic_params = [];

        foreach ($class_generic_params as $template_name => $type_map) {
            foreach ($type_map as $defining_class => $bound_type) {
                if (!str_starts_with($defining_class, 'fn-')) {
                    $arg_generic_params[$template_name][$defining_class] = $bound_type;
                }
            }
        }

        $readonly_template_result = new TemplateResult($arg_generic_params, []);

        // This flag ensures that the template results will never be written to
        // It also supersedes the `$add_lower_bounds` flag so that closure params
        // don’t get overwritten
        $readonly_template_result->readonly = true;

        $receiver_template_result = new TemplateResult($class_generic_params, []);
        $receiver_template_result->readonly = true;
        $receiver_template_result->of_receiver = true;

        // the body of an ancestor collected for a subclass (a constructor it calls) has `$this` of the subclass, and
        // the templates of the subclass
        $this_type = $context->collect_initializations ? $context->vars_in_scope['$this'] ?? null : null;
        $this_object = $this_type?->isSingleAtomic() ? $this_type->getSingleAtomic() : null;

        $bound_param_type = TemplateStandinTypeReplacer::replace(
            $param_type,
            $receiver_template_result,
            $codebase,
            $statements_analyzer,
            $arg_value_type,
            $argument_offset,
            $this_object instanceof TNamedObject ? $this_object->value : $context->self,
            $context->calling_function_id ?: $context->calling_method_id,
        );

        $bound_arg_value_type = TemplateStandinTypeReplacer::replace(
            $arg_value_type,
            $readonly_template_result,
            $codebase,
            $statements_analyzer,
            $arg_value_type,
            $argument_offset,
            $context->self,
            $context->calling_function_id ?: $context->calling_method_id,
        );

        return [$bound_param_type, $bound_arg_value_type];
    }
}
