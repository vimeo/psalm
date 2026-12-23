<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Closure;
use PhpParser\Node\Arg;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\RedundantFlag;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Union;

use function array_diff;
use function array_keys;
use function array_merge;
use function array_shift;
use function array_values;
use function filter_var;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_numeric;
use function preg_match;
use function str_contains;

use const FILTER_CALLBACK;
use const FILTER_DEFAULT;
use const FILTER_FLAG_ALLOW_FRACTION;
use const FILTER_FLAG_ALLOW_HEX;
use const FILTER_FLAG_ALLOW_OCTAL;
use const FILTER_FLAG_ALLOW_SCIENTIFIC;
use const FILTER_FLAG_ALLOW_THOUSAND;
use const FILTER_FLAG_EMAIL_UNICODE;
use const FILTER_FLAG_EMPTY_STRING_NULL;
use const FILTER_FLAG_ENCODE_AMP;
use const FILTER_FLAG_ENCODE_HIGH;
use const FILTER_FLAG_ENCODE_LOW;
use const FILTER_FLAG_GLOBAL_RANGE;
use const FILTER_FLAG_HOSTNAME;
use const FILTER_FLAG_IPV4;
use const FILTER_FLAG_IPV6;
use const FILTER_FLAG_NONE;
use const FILTER_FLAG_NO_ENCODE_QUOTES;
use const FILTER_FLAG_NO_PRIV_RANGE;
use const FILTER_FLAG_NO_RES_RANGE;
use const FILTER_FLAG_PATH_REQUIRED;
use const FILTER_FLAG_QUERY_REQUIRED;
use const FILTER_FLAG_STRIP_BACKTICK;
use const FILTER_FLAG_STRIP_HIGH;
use const FILTER_FLAG_STRIP_LOW;
use const FILTER_FORCE_ARRAY;
use const FILTER_NULL_ON_FAILURE;
use const FILTER_REQUIRE_ARRAY;
use const FILTER_REQUIRE_SCALAR;
use const FILTER_SANITIZE_ADD_SLASHES;
use const FILTER_SANITIZE_EMAIL;
use const FILTER_SANITIZE_ENCODED;
use const FILTER_SANITIZE_FULL_SPECIAL_CHARS;
use const FILTER_SANITIZE_NUMBER_FLOAT;
use const FILTER_SANITIZE_NUMBER_INT;
use const FILTER_SANITIZE_SPECIAL_CHARS;
use const FILTER_SANITIZE_URL;
use const FILTER_UNSAFE_RAW;
use const FILTER_VALIDATE_BOOLEAN;
use const FILTER_VALIDATE_DOMAIN;
use const FILTER_VALIDATE_EMAIL;
use const FILTER_VALIDATE_FLOAT;
use const FILTER_VALIDATE_INT;
use const FILTER_VALIDATE_IP;
use const FILTER_VALIDATE_MAC;
use const FILTER_VALIDATE_REGEXP;
use const FILTER_VALIDATE_URL;
use const INPUT_COOKIE;
use const INPUT_ENV;
use const INPUT_GET;
use const INPUT_POST;
use const INPUT_SERVER;

/**
 * @internal
 */
final class FilterUtils
{
    /**
     * FILTER_THROW_ON_FAILURE exists as of PHP 8.5: a failure throws a Filter\FilterFailedException instead of
     * returning false or null, and a default option only replaces the false of a boolean. Before PHP 8.5 its value is
     * that of FILTER_FLAG_GLOBAL_RANGE, so the flag only counts when analysing PHP 8.5 or later.
     */
    public const FILTER_THROW_ON_FAILURE = 0x10000000;

    /**
     * FILTER_FLAG_GLOBAL_RANGE moved to this value in PHP 8.5, which Php85.phpstub declares; the constant of the PHP
     * Psalm runs on may hold the value it had up to PHP 8.4.
     */
    public const FILTER_FLAG_GLOBAL_RANGE_SINCE_PHP_85 = 0x20000000;

    /** How many arrays of a recursive type are filtered, those they hold are mixed */
    private const MAX_RECURSIVE_DEPTH = 2;

    /** The superglobals filter_input() and filter_input_array() read, by their type argument */
    public const INPUT_GLOBALS = [
        INPUT_GET => '$_GET',
        INPUT_POST => '$_POST',
        INPUT_COOKIE => '$_COOKIE',
        INPUT_SERVER => '$_SERVER',
        INPUT_ENV => '$_ENV',
    ];

    /**
     * What a filter function returns when an argument is missing or has the wrong type
     *
     * @psalm-mutation-free
     */
    public static function getInvalidArgType(Codebase $codebase): Union
    {
        if ($codebase->analysis_php_version_id >= 8_00_00) {
            // throws
            return Type::getNever();
        }

        return Type::getNull();
    }

    /**
     * The arguments by the names of the parameters, null if which parameters they are given to isn't known
     *
     * @param array<int, Arg> $args
     * @param list<string> $param_names
     * @return array<string, Arg>|null
     * @psalm-capabilities read-props
     */
    public static function getArgsByName(array $args, array $param_names): ?array
    {
        $args_by_name = [];

        foreach ($args as $i => $arg) {
            $name = $arg->name->name ?? $param_names[$i] ?? null;

            if ($arg->unpack || !in_array($name, $param_names, true)) {
                return null;
            }

            $args_by_name[$name] = $arg;
        }

        return $args_by_name;
    }

    /**
     * Whether an argument of this type can be one of the int constants the filter functions take
     */
    public static function canBeInt(Union $type, Codebase $codebase): bool
    {
        return UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $type, Type::getInt());
    }

    /**
     * The filter, its flags and its options, or what the function returns whatever the value is (null if it isn't
     * known)
     *
     * @return array{int, int, TKeyedArray|null}|Union|null
     */
    public static function getFilterFlagsAndOptions(
        ?Arg $filter_arg,
        ?Arg $options_arg,
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        CodeLocation $code_location,
        string $function_id,
    ): array|Union|null {
        $codebase = $statements_analyzer->codebase;

        $filter_int_used = $filter_arg === null
            ? FILTER_DEFAULT
            : self::getFilterArgValueOrError($filter_arg, $statements_analyzer, $codebase);

        if (!is_int($filter_int_used)) {
            return $filter_int_used;
        }

        $flags_and_options = $options_arg === null
            ? ['flags_int_used' => FILTER_FLAG_NONE, 'options' => null]
            : self::getOptionsArgValueOrError(
                $options_arg,
                $statements_analyzer,
                $context,
                $codebase,
                $code_location,
                $function_id,
                $filter_int_used,
            );

        if (!is_array($flags_and_options)) {
            return $flags_and_options;
        }

        // if we reach this point with callback, the callback is missing
        if ($filter_int_used === FILTER_CALLBACK) {
            return self::missingFilterCallbackCallable(
                $function_id,
                $code_location,
                $statements_analyzer,
                $codebase,
            );
        }

        return [$filter_int_used, $flags_and_options['flags_int_used'], $flags_and_options['options']];
    }

    private static function getFilterArgValueOrError(
        Arg $filter_arg,
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
    ): int|Union|null {
        $filter_arg_type = $statements_analyzer->node_data->getType($filter_arg->value);
        if (!$filter_arg_type) {
            return null;
        }

        if (! $filter_arg_type->isInt()) {
            if (self::canBeInt($filter_arg_type, $codebase)) {
                // may be a valid filter
                return null;
            }

            // null independent of FILTER_NULL_ON_FAILURE or default option
            return self::getInvalidArgType($codebase);
        }

        if (! $filter_arg_type->isSingleIntLiteral()) {
            // too complex for now
            return null;
        }

        $all_filters = self::getFilters($codebase);
        $filter_int_used = $filter_arg_type->getSingleIntLiteral()->value;
        if (! isset($all_filters[ $filter_int_used ])) {
            // inconsistently, this will always return false, even when FILTER_NULL_ON_FAILURE
            // or a default option is set
            // and will also not use any default set
            return Type::getFalse();
        }

        return $filter_int_used;
    }

    /** @return array{flags_int_used: int, options: TKeyedArray|null}|Union|null */
    private static function getOptionsArgValueOrError(
        Arg $options_arg,
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Codebase $codebase,
        CodeLocation $code_location,
        string $function_id,
        int $filter_int_used,
    ): array|Union|null {
        $options_arg_type = $statements_analyzer->node_data->getType($options_arg->value);
        if (!$options_arg_type) {
            return null;
        }

        if ($options_arg_type->isArray()) {
            $atomic_type = $options_arg_type->getArray();
            if ($atomic_type instanceof TKeyedArray) {
                $redundant_keys = array_diff(array_keys($atomic_type->properties), array('flags', 'options'));
                if ($redundant_keys !== array()) {
                    // reported as it's usually an oversight/misunderstanding of how the function works
                    // it's silently ignored by the function though
                    IssueBuffer::maybeAdd(
                        new RedundantFlag(
                            'The options array contains unused keys '
                            . implode(', ', $redundant_keys),
                            $code_location,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                // a key that isn't known may be "flags" or "options"
                $return_null = $atomic_type->fallback_params !== null;
                $defaults = array(
                    'flags_int_used' => FILTER_FLAG_NONE,
                    'options' => null,
                );

                if (isset($atomic_type->properties['options'])) {
                    $options_type = $atomic_type->properties['options'];
                    if ($options_type->hasMixed()) {
                        // may be valid options
                        $return_null = true;
                    } elseif ($filter_int_used === FILTER_CALLBACK) {
                        $only_callables = true;
                        foreach ($options_type->getAtomicTypes() as $option_atomic) {
                            if ($option_atomic->isCallableType()) {
                                continue;
                            }

                            if (CallableTypeComparator::getCallableFromAtomic(
                                $codebase,
                                $option_atomic,
                                null,
                                $statements_analyzer,
                                $context,
                            )) {
                                continue;
                            }

                            $only_callables = false;
                        }
                        if ($options_type->possibly_undefined) {
                            $only_callables = false;
                        }

                        if (!$only_callables) {
                            return self::missingFilterCallbackCallable(
                                $function_id,
                                $code_location,
                                $statements_analyzer,
                                $codebase,
                            );
                        }

                        // eventually can improve it to return the type from the callback
                        // there are no flags or other options/flags, so it can be handled here directly
                        // @todo
                        $return_type = Type::getMixed();
                        return self::addReturnTaint(
                            $statements_analyzer,
                            $code_location,
                            $return_type,
                            $function_id,
                        );
                    } elseif ($options_type->possibly_undefined && $options_type->isArray()) {
                        // the key may be absent, cannot infer a 100% correct specific return type
                        $return_null = true;
                    } elseif (! $options_type->isArray()) {
                        // silently ignored by the function, but this usually indicates a bug
                        IssueBuffer::maybeAdd(
                            new InvalidArgument(
                                'The "options" key in ' . $function_id . ' must be an array',
                                $code_location,
                                $function_id,
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    } elseif (($options_array = $options_type->getArray()) instanceof TKeyedArray
                        && $options_array->fallback_params === null
                    ) {
                        $defaults['options'] = $options_array;
                    } else {
                        // cannot infer a 100% correct specific return type
                        $return_null = true;
                    }
                }

                if (isset($atomic_type->properties['flags'])) {
                    if ($atomic_type->properties['flags']->hasMixed()
                        || ($atomic_type->properties['flags']->possibly_undefined
                            && $atomic_type->properties['flags']->isInt())
                    ) {
                        // the key may be absent or valid, cannot infer a 100% correct specific return type
                        $return_null = true;
                    } elseif ($atomic_type->properties['flags']->isSingleIntLiteral()) {
                        $defaults['flags_int_used'] = $atomic_type->properties['flags']->getSingleIntLiteral()->value;
                    } elseif ($atomic_type->properties['flags']->isInt()) {
                        // cannot infer a 100% correct specific return type
                        $return_null = true;
                    } else {
                        // silently ignored by the function, but this usually indicates a bug
                        IssueBuffer::maybeAdd(
                            new InvalidArgument(
                                'The "flags" key in ' .
                                $function_id . ' must be a valid flag',
                                $code_location,
                                $function_id,
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }
                }

                return $return_null ? null : $defaults;
            }

            // cannot infer a 100% correct specific return type
            return null;
        }

        if ($filter_int_used === FILTER_CALLBACK) {
            return self::missingFilterCallbackCallable(
                $function_id,
                $code_location,
                $statements_analyzer,
                $codebase,
            );
        }

        if ($options_arg_type->isSingleIntLiteral()) {
            return array(
                'flags_int_used' => $options_arg_type->getSingleIntLiteral()->value,
                'options' => null,
            );
        }

        if ($options_arg_type->isInt()) {
            // in most cases we cannot infer a 100% correct specific return type though
            // unless all int are literal
            // @todo could handle all literal int cases
            return null;
        }

        foreach ($options_arg_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TArray
                || $atomic_type instanceof TKeyedArray
                || $atomic_type instanceof TMixed
            ) {
                continue;
            }

            if ($atomic_type instanceof TInt) {
                continue;
            }

            if ($atomic_type instanceof TFloat) {
                // ignored
                continue;
            }

            if ($atomic_type instanceof TBool) {
                // ignored
                continue;
            }

            if ($codebase->analysis_php_version_id >= 8_00_00) {
                // throws for the invalid type
                // for the other types it will still work correctly
                // however "never" is a bottom type
                // and will be lost, therefore it's better to return it here
                // to identify hard to find bugs in the code
                return Type::getNever();
            }
            // before PHP 8, it's ignored but gives a PHP notice
        }

        // array|int type which is too complex for now
        // or any other invalid type
        return null;
    }

    private static function missingFilterCallbackCallable(
        string $function_id,
        CodeLocation $code_location,
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
    ): Union {
        IssueBuffer::maybeAdd(
            new InvalidArgument(
                'The "options" key in ' . $function_id
                . ' must be a callable for FILTER_CALLBACK',
                $code_location,
                $function_id,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );

        // flags are ignored here
        return self::getInvalidArgType($codebase);
    }

    /**
     * @return array{Union, Union, Union}
     * @psalm-pure
     */
    public static function getFailsNotSetType(int $flags_int_used, bool $throws_on_failure = false): array
    {
        if ($throws_on_failure) {
            return array(Type::getNever(), Type::getNever(), Type::getNever());
        }

        $fails_type   = Type::getFalse();
        $not_set_type = Type::getNull();
        if (self::hasFlag($flags_int_used, FILTER_NULL_ON_FAILURE)) {
            $fails_type   = Type::getNull();
            $not_set_type = Type::getFalse();
        }

        $fails_or_not_set_type = new Union([new TNull(), new TFalse()]);
        return array(
            $fails_type,
            $not_set_type,
            $fails_or_not_set_type,
        );
    }

    /**
     * The types of getFailsNotSetType(), taking the "default" option into account
     *
     * @return array{Union, Union, Union}
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function getFailsNotSetTypeWithDefault(
        int $flags_int_used,
        bool $throws_on_failure,
        ?Union $default,
        bool $default_possibly_undefined,
    ): array {
        [$fails_type, $not_set_type, $fails_or_not_set_type] = self::getFailsNotSetType(
            $flags_int_used,
            $throws_on_failure,
        );

        if (!$default || $throws_on_failure) {
            return [$fails_type, $not_set_type, $fails_or_not_set_type];
        }

        if (!$default_possibly_undefined) {
            return [$default, $default, $default];
        }

        // when the key is absent, the value without a default is returned instead
        return [
            Type::combineUnionTypes($default, $fails_type),
            Type::combineUnionTypes($default, $not_set_type),
            Type::combineUnionTypes($default, $fails_or_not_set_type),
        ];
    }

    /**
     * Whether the flags make a failure throw
     *
     * @psalm-mutation-free
     */
    public static function throwsOnFailure(Codebase $codebase, int $flags): bool
    {
        return $codebase->analysis_php_version_id >= 8_05_00 && self::hasFlag($flags, self::FILTER_THROW_ON_FAILURE);
    }

    /**
     * @psalm-pure
     */
    public static function hasFlag(int $flags, int $flag): bool
    {
        if ($flags === 0) {
            return false;
        }

        if (($flags & $flag) === $flag) {
            return true;
        }

        return false;
    }

    /**
     * @return bool whether the flags want two shapes at once, which no value has
     */
    public static function checkRedundantFlags(
        int $filter_int_used,
        int $flags_int_used,
        StatementsAnalyzer $statements_analyzer,
        CodeLocation $code_location,
        Codebase $codebase,
    ): bool {
        if ($flags_int_used === 0) {
            return false;
        }

        $all_filters = self::getFilters($codebase);
        $flags_int_used_rest = $flags_int_used;
        foreach ($all_filters[ $filter_int_used ]['flags'] as $flag) {
            if ($flags_int_used_rest === 0) {
                break;
            }

            if (self::hasFlag($flags_int_used_rest, $flag)) {
                $flags_int_used_rest = $flags_int_used_rest ^ $flag;
            }
        }

        if ($flags_int_used_rest !== 0) {
            // invalid flags used
            // while they are silently ignored
            // usually it means there's a mistake and the filter doesn't actually do what one expects
            // as otherwise the flag wouldn't have been provided
            IssueBuffer::maybeAdd(
                new RedundantFlag(
                    'Not all flags used are supported by the filter used',
                    $code_location,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if (self::throwsOnFailure($codebase, $flags_int_used)
            && self::hasFlag($flags_int_used, FILTER_NULL_ON_FAILURE)) {
            IssueBuffer::maybeAdd(
                new InvalidArgument(
                    'FILTER_NULL_ON_FAILURE cannot be combined with FILTER_THROW_ON_FAILURE, it is a ValueError',
                    $code_location,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if (self::hasFlag($flags_int_used, FILTER_REQUIRE_ARRAY)
            && self::hasFlag($flags_int_used, FILTER_FORCE_ARRAY)) {
            IssueBuffer::maybeAdd(
                new RedundantFlag(
                    'Flag FILTER_FORCE_ARRAY is ignored when using FILTER_REQUIRE_ARRAY',
                    $code_location,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if (self::hasFlag($flags_int_used, FILTER_FLAG_STRIP_LOW)
            && self::hasFlag($flags_int_used, FILTER_FLAG_ENCODE_LOW)) {
            IssueBuffer::maybeAdd(
                new RedundantFlag(
                    'Using flag FILTER_FLAG_ENCODE_LOW is redundant when using FILTER_FLAG_STRIP_LOW',
                    $code_location,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if (self::hasFlag($flags_int_used, FILTER_FLAG_STRIP_HIGH)
            && self::hasFlag($flags_int_used, FILTER_FLAG_ENCODE_HIGH)) {
            IssueBuffer::maybeAdd(
                new RedundantFlag(
                    'Using flag FILTER_FLAG_ENCODE_HIGH is redundant when using FILTER_FLAG_STRIP_HIGH',
                    $code_location,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if (self::hasFlag($flags_int_used, FILTER_REQUIRE_ARRAY)
            && self::hasFlag($flags_int_used, FILTER_REQUIRE_SCALAR)) {
            IssueBuffer::maybeAdd(
                new RedundantFlag(
                    'You cannot use FILTER_REQUIRE_ARRAY together with FILTER_REQUIRE_SCALAR flag',
                    $code_location,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return true;
        }

        return false;
    }

    public static function getOptions(
        int $filter_int_used,
        ?TKeyedArray $options,
        StatementsAnalyzer $statements_analyzer,
        CodeLocation $code_location,
        Codebase $codebase,
        string $function_id,
    ): FilterOptions {
        if (!$options) {
            return new FilterOptions();
        }

        $default = null;
        $default_possibly_undefined = false;
        $min_range = null;
        $max_range = null;
        $has_unknown_bound = false;
        $ignores_bounds = false;
        $regexp = null;
        $decimal = null;

        $valid_options = self::getFilters($codebase)[$filter_int_used]['options'];
        foreach ($options->properties as $option => $option_value) {
            $option_possibly_undefined = $option_value->possibly_undefined;
            $option_value = $option_value->setPossiblyUndefined(false);

            if (!isset($valid_options[$option])) {
                IssueBuffer::maybeAdd(
                    new RedundantFlag(
                        'The option ' . $option . ' is not valid for the filter used',
                        $code_location,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                continue;
            }

            if (!UnionTypeComparator::canBeContainedBy(
                $codebase,
                $option_value,
                $valid_options[$option],
                coerced_parts_match: true,
            )) {
                // silently ignored by the function, but it's a bug in the code
                // since the filtering/option will not do what you expect
                IssueBuffer::maybeAdd(
                    new InvalidArgument(
                        'The option "' . $option . '" of ' . $function_id . ' expects '
                        . $valid_options[$option]->getId()
                        . ', but ' . $option_value->getId() . ' provided',
                        $code_location,
                        $function_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                continue;
            }

            switch ($option) {
                case 'default':
                    $default = $option_value;
                    $default_possibly_undefined = $option_possibly_undefined;
                    break;
                case 'min_range':
                case 'max_range':
                    if (!$option_value->isSingleLiteral()) {
                        // the other bound is still known
                        $has_unknown_bound = true;
                        $ignores_bounds = $ignores_bounds || $option_possibly_undefined;
                        break;
                    }

                    $bound = $option_value->getSingleLiteral()->value;
                    $bound = $filter_int_used === FILTER_VALIDATE_INT ? LiteralCast::toInt($bound) : (float) $bound;

                    // the bound may be absent, or is not an int's value (what PHP makes of it is undefined),
                    // so any value might be out of the range
                    $ignores_bounds = $ignores_bounds || $option_possibly_undefined || $bound === null;

                    if ($option === 'min_range') {
                        $min_range = $bound;
                    } else {
                        $max_range = $bound;
                    }
                    break;
                case 'decimal':
                    $decimal_value = !$option_possibly_undefined && $option_value->isSingleStringLiteral()
                        ? $option_value->getSingleStringLiteral()->value
                        : null;
                    $decimal = $decimal_value === '.' || $decimal_value === ',' ? $decimal_value : true;
                    break;
                case 'regexp':
                    /**
                     * if it's another type, we would have reported an error above already
                     * @var non-falsy-string|true $regexp
                     */
                    $regexp = $option_value->isSingleStringLiteral()
                        ? $option_value->getSingleStringLiteral()->value
                        : true;
                    break;
            }
        }

        $filter_options = new FilterOptions(
            $default,
            $default_possibly_undefined,
            $ignores_bounds ? null : $min_range,
            $ignores_bounds ? null : $max_range,
            $has_unknown_bound || $ignores_bounds,
            $regexp,
            $decimal,
        );

        if ($filter_options->isEmptyRange()) {
            IssueBuffer::maybeAdd(
                new InvalidArgument(
                    'min_range cannot be larger than max_range',
                    $code_location,
                    $function_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        return $filter_options;
    }

    /**
     * The string a filter gets for a value that is known, null for one that isn't
     *
     * @psalm-pure
     */
    private static function getFilteredString(Atomic $atomic_type): ?string
    {
        if ($atomic_type instanceof TLiteralInt
            || $atomic_type instanceof TLiteralFloat
            || $atomic_type instanceof TLiteralString
        ) {
            return LiteralCast::toString($atomic_type->value);
        }

        if ($atomic_type instanceof TTrue) {
            return '1';
        }

        return $atomic_type instanceof TFalse || $atomic_type instanceof TNull ? '' : null;
    }

    /**
     * @return list<Atomic>|null null if it's neither a boolean nor null
     */
    private static function getBoolOrNullAsStrings(Atomic $atomic_type): ?array
    {
        return $atomic_type instanceof TBool || $atomic_type instanceof TNull
            ? CastAnalyzer::castScalarToString($atomic_type)
            : null;
    }

    /**
     * The input as the scalars the filters know: an array-key is an int or a string, a template is what its bound
     * allows, and an object with __toString() is converted to a string, as an object that may have it may be
     */
    private static function getFilteredInputType(Union $input_type, Codebase $codebase): Union
    {
        $atomic_types = [];
        $changed = false;

        foreach ($input_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TArrayKey) {
                $atomic_types[] = new TInt($atomic_type->from_docblock);
                $atomic_types[] = new TString($atomic_type->from_docblock);
            } elseif ($atomic_type instanceof TTemplateParam) {
                foreach ($atomic_type->extra_types as $extra_type) {
                    if ($extra_type instanceof TNamedObject && self::isStringable($extra_type, $codebase) === true) {
                        $atomic_types[] = new TString($atomic_type->from_docblock);
                        $changed = true;
                        continue 2;
                    }
                }

                foreach (self::getFilteredInputType($atomic_type->as, $codebase)->getAtomicTypes() as $bound_type) {
                    $atomic_types[] = $bound_type;
                }
            } elseif ($atomic_type instanceof TNamedObject || $atomic_type instanceof TObject) {
                $stringable = self::isStringable($atomic_type, $codebase);

                if ($stringable === false) {
                    $atomic_types[] = $atomic_type;
                    continue;
                }

                $atomic_types[] = new TString($atomic_type->from_docblock);

                if ($stringable === null) {
                    $atomic_types[] = $atomic_type;
                }
            } else {
                $atomic_types[] = $atomic_type;
                continue;
            }

            $changed = true;
        }

        return $changed
            ? $input_type->setTypes(TypeCombiner::combine($atomic_types, $codebase)->getAtomicTypes())
            : $input_type;
    }

    /**
     * Whether the object has __toString(): true when it has, null when it may have (an object of another class, or a
     * subclass), false when it can't have
     */
    private static function isStringable(TNamedObject|TObject $atomic_type, Codebase $codebase): ?bool
    {
        if (!$atomic_type instanceof TNamedObject) {
            return $atomic_type instanceof TObjectWithProperties && isset($atomic_type->methods['__tostring'])
                ? true
                : null;
        }

        $may_be_stringable = false;

        foreach ([$atomic_type, ...$atomic_type->extra_types] as $type) {
            if (!$type instanceof TNamedObject) {
                $may_be_stringable = true;
                continue;
            }

            if (!$codebase->classOrInterfaceOrEnumExists($type->value)) {
                $may_be_stringable = true;
                continue;
            }

            if ($codebase->methodExists(new MethodIdentifier($type->value, '__tostring'))) {
                return true;
            }

            $may_be_stringable = $may_be_stringable || !$codebase->classlike_storage_provider->get($type->value)->final;
        }

        return $may_be_stringable ? null : false;
    }

    /**
     * What filter_var() returns for $input_type, null if that type isn't known
     */
    public static function getFilterVarReturnType(
        int $filter_int_used,
        int $flags_int_used,
        ?TKeyedArray $options,
        ?Union $input_type,
        StatementsAnalyzer $statements_analyzer,
        CodeLocation $code_location,
        Codebase $codebase,
        string $function_id,
    ): ?Union {
        $filter_options = self::getOptions(
            $filter_int_used,
            $options,
            $statements_analyzer,
            $code_location,
            $codebase,
            $function_id,
        );

        $throws_on_failure = self::throwsOnFailure($codebase, $flags_int_used);

        [$fails_type] = self::getFailsNotSetTypeWithDefault(
            $flags_int_used,
            $throws_on_failure,
            $filter_options->default,
            $filter_options->default_possibly_undefined,
        );

        if ($filter_int_used === FILTER_VALIDATE_REGEXP && $filter_options->regexp === null) {
            if ($codebase->analysis_php_version_id >= 8_00_00) {
                // throws
                return Type::getNever();
            }

            // any "array" flags are ignored by this filter!
            return $fails_type;
        }

        // only return now, as we still want to report errors above
        if (!$input_type) {
            return null;
        }

        self::reportRedundantNullOnFailure(
            $filter_int_used,
            $flags_int_used,
            $filter_options,
            $input_type,
            $statements_analyzer,
            $code_location,
        );

        if (self::checkRedundantFlags(
            $filter_int_used,
            $flags_int_used,
            $statements_analyzer,
            $code_location,
            $codebase,
        )) {
            // the "default" option isn't used for a value of the wrong shape
            return self::getFailsNotSetType($flags_int_used, $throws_on_failure)[0];
        }

        return self::getReturnType(
            $filter_int_used,
            $flags_int_used,
            $filter_options,
            $input_type,
            $fails_type,
            null,
            $statements_analyzer,
            $code_location,
            $function_id,
        );
    }

    /**
     * @param Union|null $not_set_type null if undefined filtered variable will return $fails_type
     */
    public static function getReturnType(
        int $filter_int_used,
        int $flags_int_used,
        FilterOptions $options,
        Union $input_type,
        Union $fails_type,
        ?Union $not_set_type,
        StatementsAnalyzer $statements_analyzer,
        CodeLocation $code_location,
        string $function_id,
        int $array_depth = 0,
    ): Union {
        $codebase = $statements_analyzer->codebase;
        $in_array_recursion = $array_depth > 0;

        // if we are inside a recursion of e.g. array<never, never>
        // it will never fail or change the type, so we can immediately return
        if ($in_array_recursion && $input_type->isNever()) {
            return $input_type;
        }

        // filtering what is below a recursive alias gives another recursive type, which no alias names
        if ($array_depth > self::MAX_RECURSIVE_DEPTH && $input_type->getRecursiveParts() !== null) {
            return Type::getMixed();
        }

        $input_type = self::getFilteredInputType($input_type, $codebase);
        $array_required = self::hasFlag($flags_int_used, FILTER_REQUIRE_ARRAY);
        $array_forced = !$array_required && self::hasFlag($flags_int_used, FILTER_FORCE_ARRAY);
        $filters_arrays = ($array_required || $array_forced)
            && !self::hasFlag($flags_int_used, FILTER_REQUIRE_SCALAR);

        $return_types = [];
        $not_arrays = [];
        foreach ($input_type->getAtomicTypes() as $atomic_type) {
            $is_array = $atomic_type instanceof TKeyedArray || $atomic_type instanceof TArray;

            if (!$is_array) {
                $not_arrays[] = $atomic_type;
            }

            // an array that isn't filtered fails by its shape
            if (!$filters_arrays) {
                continue;
            }

            if ($is_array) {
                $filtered_array = self::getFilteredArray(
                    $atomic_type,
                    static fn(Union $element_type): Union => self::getReturnType(
                        $filter_int_used,
                        $flags_int_used,
                        $options,
                        $element_type,
                        $fails_type,
                        // irrelevant in nested elements
                        null,
                        $statements_analyzer,
                        $code_location,
                        $function_id,
                        $array_depth + 1,
                    ),
                );

                if ($filtered_array) {
                    $return_types[] = new Union([$filtered_array]);
                }
            } elseif ($atomic_type instanceof TMixed) {
                // can be an array too
                $return_types[] = new Union([Type::getArrayAtomic()]);
            }
        }

        // a value of the first level that isn't an array fails by its shape if an array is required
        if ($not_arrays !== [] && ($in_array_recursion || !$array_required)) {
            [$filter_types, $can_fail] = self::getFilteredTypes(
                $filter_int_used,
                $flags_int_used,
                $options,
                $not_arrays,
            );

            $filtered_type = $filter_types === [] ? $fails_type : TypeCombiner::combine($filter_types, $codebase);
            if ($can_fail || (!$in_array_recursion && !$not_set_type && $input_type->possibly_undefined)) {
                $filtered_type = Type::combineUnionTypes($fails_type, $filtered_type, $codebase);
            }

            if ($in_array_recursion || !$array_forced || $filtered_type->isNever()) {
                $return_types[] = $filtered_type;
            } else {
                $return_types[] = new Union([TKeyedArray::make([$filtered_type], null, null, true)]);
            }
        }

        if (!$in_array_recursion) {
            $has_the_wrong_shape = self::hasTheWrongShape($flags_int_used, $input_type);

            if ($has_the_wrong_shape !== null) {
                // the "default" option isn't used for a value of the wrong shape
                $shape_fails_type = self::getFailsNotSetType(
                    $flags_int_used,
                    self::throwsOnFailure($codebase, $flags_int_used),
                )[0];
                $return_types = $has_the_wrong_shape ? [$shape_fails_type] : [...$return_types, $shape_fails_type];
            }
        }

        $return_type = array_shift($return_types) ?? Type::getNever();
        foreach ($return_types as $other_return_type) {
            $return_type = Type::combineUnionTypes($return_type, $other_return_type, $codebase);
        }

        if ($in_array_recursion && $input_type->possibly_undefined) {
            $return_type = $return_type->setPossiblyUndefined(true);
        } elseif (!$in_array_recursion && $not_set_type && $input_type->possibly_undefined) {
            // in case of PHP CLI it will always fail for all filter_input even when they're set
            // to fix this we would have to add support for environments in Context
            // e.g. if php_sapi_name() === 'cli'
            $return_type = Type::combineUnionTypes(
                $return_type,
                // the not set type is not coerced into an array when FILTER_FORCE_ARRAY is used
                $not_set_type,
                $codebase,
            );
        }

        if (!$in_array_recursion) {
            $return_type = self::addReturnTaint(
                $statements_analyzer,
                $code_location,
                $return_type,
                $function_id,
            );
        }

        return $return_type;
    }

    /**
     * The array with its elements filtered, null if filtering one of them always throws
     *
     * @param Closure[_](Union): Union $filter_element
     * @psalm-pure
     */
    private static function getFilteredArray(TKeyedArray|TArray $array, Closure $filter_element): ?Atomic
    {
        if ($array instanceof TArray) {
            [$keys_union, $values_union] = $array->type_params;
            $filtered_union = $filter_element($values_union);

            if (!$array instanceof TNonEmptyArray) {
                return new TArray([$keys_union, $filtered_union]);
            }

            return $filtered_union->isNever() && !$values_union->isNever()
                ? null
                : new TNonEmptyArray([$keys_union, $filtered_union]);
        }

        $properties = [];
        foreach ($array->properties as $key => $property) {
            $properties[$key] = $filter_element($property);

            if ($properties[$key]->isNever() && !$property->isNever() && !$property->possibly_undefined) {
                return null;
            }
        }

        $fallback_params = $array->fallback_params;
        if ($fallback_params) {
            $fallback_params[1] = $filter_element($fallback_params[1]);
        }

        $filtered = TKeyedArray::make($properties, $array->class_strings, $fallback_params, $array->is_list);

        return $filtered instanceof TKeyedArray && $array->isNonEmpty() ? $filtered->setNonEmpty() : $filtered;
    }

    /**
     * What the filter gives for the values that pass, and whether some may fail
     *
     * can't split this because the switch is complex since there are too many possibilities
     *
     * @psalm-suppress ComplexMethod
     * @param list<Atomic> $atomic_types
     * @return array{list<Atomic>, bool}
     */
    private static function getFilteredTypes(
        int $filter_int_used,
        int $flags_int_used,
        FilterOptions $options,
        array $atomic_types,
    ): array {
        $can_fail = false;
        $filter_types = array();
        switch ($filter_int_used) {
            case FILTER_VALIDATE_INT:
            case FILTER_VALIDATE_FLOAT:
                return self::getValidatedNumbers($filter_int_used, $flags_int_used, $options, $atomic_types);
            case FILTER_VALIDATE_BOOLEAN:
                return self::getValidatedBooleans($flags_int_used, $options, $atomic_types);
            case FILTER_VALIDATE_IP:
            case FILTER_VALIDATE_MAC:
            case FILTER_VALIDATE_URL:
            case FILTER_VALIDATE_EMAIL:
                foreach ($atomic_types as $atomic_type) {
                    if ($atomic_type instanceof TNumericString) {
                        $can_fail = true;
                        continue;
                    }

                    if ($atomic_type instanceof TNonFalsyString) {
                        $filter_types[] = $atomic_type;
                    } elseif ($atomic_type instanceof TString) {
                        $filter_types[] = new TNonFalsyString();
                    } elseif ($atomic_type instanceof TMixed || $atomic_type instanceof TScalar) {
                        $filter_types[] = new TNonFalsyString();
                    }

                    $can_fail = true;
                }
                break;
            case FILTER_VALIDATE_REGEXP:
                $regexp = $options->regexp;

                // invalid regex, the callers handle a missing one as PHP 8+ throws for it
                if ($regexp === null || ($regexp !== true && @preg_match($regexp, 'placeholder') === false)) {
                    $can_fail = true;
                    break;
                }

                foreach ($atomic_types as $atomic_type) {
                    if ($atomic_type instanceof TString
                        || $atomic_type instanceof TInt
                        || $atomic_type instanceof TFloat
                        || $atomic_type instanceof TNumeric
                        || $atomic_type instanceof TScalar
                        || $atomic_type instanceof TMixed) {
                        $filter_types[] = new TString();
                    } else {
                        $filter_types = [...$filter_types, ...(self::getBoolOrNullAsStrings($atomic_type) ?? [])];
                    }

                    $can_fail = true;
                }

                break;
            case FILTER_VALIDATE_DOMAIN:
                if (self::hasFlag($flags_int_used, FILTER_FLAG_HOSTNAME)) {
                    $string_type = new TNonEmptyString();
                } else {
                    $string_type = new TString();
                }

                foreach ($atomic_types as $atomic_type) {
                    if ($atomic_type instanceof TNonEmptyString
                        || $atomic_type instanceof TNonEmptyNonspecificLiteralString
                    ) {
                        $filter_types[] = $atomic_type;
                    } elseif ($atomic_type instanceof TString) {
                        if (self::hasFlag($flags_int_used, FILTER_FLAG_HOSTNAME)) {
                            $filter_types[] = $string_type;
                        } else {
                            $filter_types[] = $atomic_type;
                        }
                    } elseif ($atomic_type instanceof TMixed
                        || $atomic_type instanceof TInt
                        || $atomic_type instanceof TFloat
                        || $atomic_type instanceof TNumeric
                        || $atomic_type instanceof TScalar) {
                        $filter_types[] = $string_type;
                    } elseif (($atomic_type instanceof TNull || $atomic_type instanceof TFalse)
                        && !self::hasFlag($flags_int_used, FILTER_FLAG_HOSTNAME)
                    ) {
                        $filter_types[] = Type::getAtomicStringFromLiteral('');
                        continue;
                    } elseif ($atomic_type instanceof TTrue) {
                        // the boolean is a string first
                        $filter_types[] = Type::getAtomicStringFromLiteral('1');
                        continue;
                    } elseif ($atomic_type instanceof TBool && !$atomic_type instanceof TFalse) {
                        $filter_types[] = Type::getAtomicStringFromLiteral('1');

                        if (!self::hasFlag($flags_int_used, FILTER_FLAG_HOSTNAME)) {
                            $filter_types[] = Type::getAtomicStringFromLiteral('');
                            continue;
                        }
                    }

                    $can_fail = true;
                }
                break;
            case FILTER_SANITIZE_EMAIL:
            case FILTER_SANITIZE_URL:
                foreach ($atomic_types as $atomic_type) {
                    if ($atomic_type instanceof TNumericString) {
                        $filter_types[] = $atomic_type;
                        continue;
                    }

                    if ($atomic_type instanceof TLiteralString && $atomic_type->value === '') {
                        $filter_types[] = $atomic_type;
                        continue;
                    }

                    if ($atomic_type instanceof TString) {
                        $filter_types[] = new TString();
                        continue;
                    }

                    if ($atomic_type instanceof TInt
                        || ($atomic_type instanceof TLiteralFloat
                            && is_numeric(LiteralCast::toString($atomic_type->value)))
                    ) {
                        $filter_types[] = new TNumericString();
                        continue;
                    }

                    if ($atomic_type instanceof TFloat || $atomic_type instanceof TNumeric) {
                        $filter_types[] = new TNonEmptyString();
                        continue;
                    }

                    $bool_or_null_strings = self::getBoolOrNullAsStrings($atomic_type);
                    if ($bool_or_null_strings !== null) {
                        $filter_types = [...$filter_types, ...$bool_or_null_strings];
                        continue;
                    }

                    if ($atomic_type instanceof TMixed || $atomic_type instanceof TScalar) {
                        $filter_types[] = new TString();
                    }

                    $can_fail = true;
                }
                break;
            case FILTER_SANITIZE_ENCODED:
            case FILTER_SANITIZE_ADD_SLASHES:
            case 521: // 8.0.0 FILTER_SANITIZE_MAGIC_QUOTES has been removed.
            case FILTER_SANITIZE_SPECIAL_CHARS:
            case FILTER_SANITIZE_FULL_SPECIAL_CHARS:
            case FILTER_DEFAULT:
                // only an empty input (null is an empty string first) is null, what the strip flags empty out stays
                // an empty string
                $empty_string_is_null = $filter_int_used === FILTER_DEFAULT
                    && self::hasFlag($flags_int_used, FILTER_FLAG_EMPTY_STRING_NULL);
                $strips = self::hasFlag($flags_int_used, FILTER_FLAG_STRIP_LOW)
                    || self::hasFlag($flags_int_used, FILTER_FLAG_STRIP_HIGH)
                    || self::hasFlag($flags_int_used, FILTER_FLAG_STRIP_BACKTICK);
                $encodes = self::hasFlag($flags_int_used, FILTER_FLAG_ENCODE_LOW)
                    || self::hasFlag($flags_int_used, FILTER_FLAG_ENCODE_HIGH)
                    || self::hasFlag($flags_int_used, FILTER_FLAG_ENCODE_AMP);

                foreach ($atomic_types as $atomic_type) {
                    // nothing to sanitize, strip or encode in an empty string
                    if (!$empty_string_is_null
                        && $atomic_type instanceof TLiteralString
                        && $atomic_type->value === ''
                    ) {
                        $filter_types[] = $atomic_type;
                        continue;
                    }

                    if ($empty_string_is_null
                        && ($atomic_type instanceof TFalse
                            || $atomic_type instanceof TNull
                            || ($atomic_type instanceof TLiteralString && $atomic_type->value === ''))
                    ) {
                        $filter_types[] = new TNull();
                        continue;
                    }

                    if ($empty_string_is_null && $atomic_type instanceof TBool && !$atomic_type instanceof TTrue) {
                        $filter_types[] = Type::getAtomicStringFromLiteral('1');
                        $filter_types[] = new TNull();
                        continue;
                    }

                    if ($empty_string_is_null && $atomic_type instanceof TLiteralString) {
                        // the encode flags rewrite a literal without emptying it
                        $filter_types[] = $strips
                            ? new TString()
                            : ($encodes ? new TNonEmptyString() : $atomic_type);
                        continue;
                    }

                    if ($filter_int_used === FILTER_DEFAULT
                        && !$empty_string_is_null
                        && !$strips
                        && !$encodes
                        && $atomic_type instanceof TString
                    ) {
                        $filter_types[] = $atomic_type;
                        continue;
                    }

                    if ($atomic_type instanceof TNumericString) {
                        // the spaces around the number and its + may be encoded
                        $filter_types[] = $filter_int_used === FILTER_SANITIZE_ENCODED
                            || $filter_int_used === FILTER_SANITIZE_SPECIAL_CHARS
                            || self::hasFlag($flags_int_used, FILTER_FLAG_ENCODE_LOW)
                                ? new TNonEmptyString()
                                : $atomic_type;
                        continue;
                    }

                    if (in_array(
                        $filter_int_used,
                        [FILTER_SANITIZE_ENCODED, FILTER_SANITIZE_SPECIAL_CHARS, FILTER_DEFAULT],
                        true,
                    )
                        && (
                            $atomic_type instanceof TNonEmptyString
                            || $atomic_type instanceof TNonEmptyNonspecificLiteralString
                        )
                        && $strips
                    ) {
                        $filter_types[] = new TString();
                        continue;
                    }

                    // an invalid UTF-8 string becomes ''
                    if ($filter_int_used === FILTER_SANITIZE_FULL_SPECIAL_CHARS && $atomic_type instanceof TString) {
                        $filter_types[] = new TString();
                        continue;
                    }

                    if ($atomic_type instanceof TNonFalsyString) {
                        $filter_types[] = new TNonFalsyString();
                        continue;
                    }

                    if ($atomic_type instanceof TNonEmptyString
                        || $atomic_type instanceof TNonEmptyNonspecificLiteralString
                    ) {
                        $filter_types[] = new TNonEmptyString();
                        continue;
                    }

                    if ($atomic_type instanceof TString) {
                        if ($empty_string_is_null) {
                            $filter_types[] = $strips ? new TString() : new TNonEmptyString();
                            $filter_types[] = new TNull();
                            continue;
                        }

                        $filter_types[] = new TString();
                        continue;
                    }

                    // INF, -INF and NAN are not numeric strings, and the + of an exponent is encoded
                    if ($atomic_type instanceof TInt) {
                        $filter_types[] = new TNumericString();
                        continue;
                    }

                    if ($atomic_type instanceof TLiteralFloat) {
                        $float_string = LiteralCast::toString($atomic_type->value);
                        $filter_types[] = is_numeric($float_string)
                            && ($filter_int_used !== FILTER_SANITIZE_ENCODED || !str_contains($float_string, '+'))
                            ? new TNumericString()
                            : new TNonEmptyString();
                        continue;
                    }

                    if ($atomic_type instanceof TFloat || $atomic_type instanceof TNumeric) {
                        $filter_types[] = new TNonEmptyString();
                        continue;
                    }

                    $bool_or_null_strings = self::getBoolOrNullAsStrings($atomic_type);
                    if ($bool_or_null_strings !== null) {
                        $filter_types = [...$filter_types, ...$bool_or_null_strings];
                        continue;
                    }

                    if ($atomic_type instanceof TMixed || $atomic_type instanceof TScalar) {
                        $filter_types[] = $empty_string_is_null && !$strips ? new TNonEmptyString() : new TString();

                        if ($empty_string_is_null) {
                            $filter_types[] = new TNull();
                        }
                    }

                    $can_fail = true;
                }
                break;
            case 513: // 8.1.0 FILTER_SANITIZE_STRING and FILTER_SANITIZE_STRIPPED (alias) have been deprecated.
                $empty_string_is_null = self::hasFlag($flags_int_used, FILTER_FLAG_EMPTY_STRING_NULL);

                foreach ($atomic_types as $atomic_type) {
                    if ($empty_string_is_null
                        && ($atomic_type instanceof TFalse
                            || $atomic_type instanceof TNull
                            || ($atomic_type instanceof TLiteralString && $atomic_type->value === ''))
                    ) {
                        $filter_types[] = new TNull();
                        continue;
                    }

                    if ($atomic_type instanceof TBool
                        || $atomic_type instanceof TNull
                        || $atomic_type instanceof TString
                        || $atomic_type instanceof TInt
                        || $atomic_type instanceof TFloat
                        || $atomic_type instanceof TNumeric) {
                        // only basic checking since it's deprecated anyway and not worth the time
                        $filter_types[] = new TString();

                        // the tags of a string are stripped, which can leave it empty
                        if ($empty_string_is_null
                            && ($atomic_type instanceof TString || $atomic_type instanceof TBool)
                        ) {
                            $filter_types[] = new TNull();
                        }

                        continue;
                    }

                    if ($atomic_type instanceof TMixed || $atomic_type instanceof TScalar) {
                        $filter_types[] = new TString();

                        if ($empty_string_is_null) {
                            $filter_types[] = new TNull();
                        }
                    }

                    $can_fail = true;
                }
                break;
            case FILTER_SANITIZE_NUMBER_INT:
            case FILTER_SANITIZE_NUMBER_FLOAT:
                $sanitize_flags = $filter_int_used === FILTER_SANITIZE_NUMBER_FLOAT
                    ? FILTER_FLAG_ALLOW_FRACTION | FILTER_FLAG_ALLOW_THOUSAND | FILTER_FLAG_ALLOW_SCIENTIFIC
                    : FILTER_FLAG_NONE;
                // without the exponent marker, a sign stays inside the number: '1.5e-3' becomes '15-3'
                $keeps_numbers = $filter_int_used === FILTER_SANITIZE_NUMBER_FLOAT
                    && self::hasFlag($flags_int_used, FILTER_FLAG_ALLOW_SCIENTIFIC);

                foreach ($atomic_types as $atomic_type) {
                    if ($atomic_type instanceof TLiteralString
                        || $atomic_type instanceof TLiteralInt
                        || $atomic_type instanceof TLiteralFloat
                    ) {
                        /** @var string|false $literal */
                        $literal = filter_var(
                            LiteralCast::toString($atomic_type->value),
                            $filter_int_used,
                            $flags_int_used & $sanitize_flags,
                        );
                        if ($literal === false) {
                            $can_fail = true;
                        } else {
                            $filter_types[] = Type::getAtomicStringFromLiteral($literal);
                        }

                        continue;
                    }

                    if ($atomic_type instanceof TInt) {
                        $filter_types[] = new TNumericString();
                        continue;
                    }

                    if ($atomic_type instanceof TNumericString) {
                        $filter_types[] = $keeps_numbers ? new TNumericString() : new TNonEmptyString();
                        continue;
                    }

                    if ($atomic_type instanceof TFloat || $atomic_type instanceof TNumeric) {
                        // whatever the flags, INF becomes '' and -INF '-'
                        $filter_types[] = new TString();
                        continue;
                    }

                    if ($atomic_type instanceof TString) {
                        $filter_types[] = new TString();
                        continue;
                    }

                    $bool_or_null_strings = self::getBoolOrNullAsStrings($atomic_type);
                    if ($bool_or_null_strings !== null) {
                        $filter_types = [...$filter_types, ...$bool_or_null_strings];
                        continue;
                    }

                    if ($atomic_type instanceof TMixed || $atomic_type instanceof TScalar) {
                        $filter_types[] = new TString();
                    }

                    $can_fail = true;
                }
                break;
        }

        return [$filter_types, $can_fail];
    }

    /**
     * What FILTER_VALIDATE_INT and FILTER_VALIDATE_FLOAT give for the values that pass, and whether some may fail
     *
     * @param list<Atomic> $atomic_types
     * @return array{list<Atomic>, bool}
     * @psalm-capabilities read-props
     */
    private static function getValidatedNumbers(
        int $filter_int_used,
        int $flags_int_used,
        FilterOptions $options,
        array $atomic_types,
    ): array {
        if ($options->isEmptyRange()) {
            return [[], true];
        }

        $is_int = $filter_int_used === FILTER_VALIDATE_INT;
        $decimal = $options->decimal;
        $min_range = $is_int && $options->min_range !== null ? (int) $options->min_range : null;
        $max_range = $is_int && $options->max_range !== null ? (int) $options->max_range : null;

        // float ranges aren't supported yet
        $number_type = match (true) {
            !$is_int => new TFloat(),
            $min_range !== null || $max_range !== null => new TIntRange($min_range, $max_range),
            default => new TInt(),
        };

        $literal_options = [
            'flags' => $flags_int_used
                & ($is_int ? FILTER_FLAG_ALLOW_OCTAL | FILTER_FLAG_ALLOW_HEX : FILTER_FLAG_ALLOW_THOUSAND),
        ];
        if ($decimal === '.' || $decimal === ',') {
            $literal_options['options'] = ['decimal' => $decimal];
        }

        $can_fail = false;
        $filter_types = [];
        foreach ($atomic_types as $atomic_type) {
            // false always fails, so what passes of a bool is what true gives
            $is_bool = $atomic_type instanceof TBool && !$atomic_type instanceof TTrue
                && !$atomic_type instanceof TFalse;
            $string = $is_bool ? '1' : self::getFilteredString($atomic_type);

            if ($string !== null
                && ($decimal !== true || !($atomic_type instanceof TLiteralString || $atomic_type instanceof TFloat))
            ) {
                /** @var int|float|false $number */
                $number = filter_var($string, $filter_int_used, $literal_options);
                $in_range = $number === false ? false : $options->isInRange($number, $number);

                if ($number !== false && $in_range !== false) {
                    $filter_types[] = match (true) {
                        $in_range === null => $number_type,
                        is_int($number) => new TLiteralInt($number, $atomic_type->from_docblock),
                        default => new TLiteralFloat($number, $atomic_type->from_docblock),
                    };
                }

                $can_fail = $can_fail || $is_bool || $in_range !== true;
                continue;
            }

            if ($atomic_type instanceof TInt) {
                $range = TIntRange::convertToIntRange($atomic_type);
                $in_range = $options->isInRange($range->min_bound, $range->max_bound);

                if ($in_range === true) {
                    $filter_types[] = $is_int ? $atomic_type : $number_type;
                    continue;
                }

                if ($in_range === null) {
                    $filter_types[] = $number_type instanceof TIntRange
                        ? TIntRange::intersectIntRanges($range, $number_type) ?? $number_type
                        : ($is_int ? $atomic_type : $number_type);
                }
            } elseif ($atomic_type instanceof TFloat
                || $atomic_type instanceof TString
                || $atomic_type instanceof TNumeric
                || $atomic_type instanceof TScalar
                || $atomic_type instanceof TMixed
            ) {
                $filter_types[] = $number_type;

                // a float is cast to a string, which has "." as its decimal point
                if (!$is_int
                    && $atomic_type instanceof TFloat
                    && ($decimal === null || $decimal === '.')
                    && $options->isInRange(null, null) === true
                ) {
                    continue;
                }
            }

            $can_fail = true;
        }

        return [$filter_types, $can_fail];
    }

    /**
     * What FILTER_VALIDATE_BOOLEAN gives for the values that pass, and whether some may fail
     *
     * @param list<Atomic> $atomic_types
     * @return array{list<Atomic>, bool}
     * @psalm-pure
     */
    private static function getValidatedBooleans(
        int $flags_int_used,
        FilterOptions $options,
        array $atomic_types,
    ): array {
        // PHP takes the false of "off" for a failure, and gives the "default" option instead
        $false_types = null;
        if ($options->default && !self::hasFlag($flags_int_used, FILTER_NULL_ON_FAILURE)) {
            $false_types = array_values($options->default->getAtomicTypes());
            if ($options->default_possibly_undefined) {
                $false_types[] = new TFalse();
            }
        }

        $can_fail = false;
        $filter_types = [];
        foreach ($atomic_types as $atomic_type) {
            if ($atomic_type instanceof TBool && ($false_types === null || $atomic_type instanceof TTrue)) {
                $filter_types[] = $atomic_type;
                continue;
            }

            $string = self::getFilteredString($atomic_type);
            if ($string !== null) {
                $bool = filter_var($string, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                $can_be_true = $bool === true;
                $can_be_false = $bool === false;
            } else {
                $can_be_true = $can_be_false = $atomic_type instanceof Scalar || $atomic_type instanceof TMixed;
            }

            // whatever the value is, the filter gives a boolean
            $from_docblock = $string !== null && $atomic_type->from_docblock;

            if ($can_be_true) {
                $filter_types[] = new TTrue($from_docblock);
            }

            if ($can_be_false) {
                $filter_types = [...$filter_types, ...($false_types ?? [new TFalse($from_docblock)])];
            }

            $can_fail = $can_fail
                || ($string === null ? !$atomic_type instanceof TBool : !$can_be_true && !$can_be_false);
        }

        return [$filter_types, $can_fail];
    }

    /**
     * FILTER_NULL_ON_FAILURE gives null instead of false for a value of the wrong shape, which the "default" option
     * isn't used for, and tells the false of a boolean from a failure
     */
    public static function reportRedundantNullOnFailure(
        int $filter_int_used,
        int $flags_int_used,
        FilterOptions $options,
        Union $input_type,
        StatementsAnalyzer $statements_analyzer,
        CodeLocation $code_location,
    ): void {
        if ($filter_int_used !== FILTER_VALIDATE_BOOLEAN
            && $options->default !== null
            && !$options->default_possibly_undefined
            && self::hasFlag($flags_int_used, FILTER_NULL_ON_FAILURE)
            && self::hasTheWrongShape(
                $flags_int_used,
                self::getFilteredInputType($input_type, $statements_analyzer->codebase),
            ) === null
        ) {
            IssueBuffer::maybeAdd(
                new RedundantFlag(
                    'Redundant flag FILTER_NULL_ON_FAILURE when using the "default" option',
                    $code_location,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Whether the value is an array where the flags want a scalar, or a scalar where they want an array: true when
     * it always is, false when it can be, null when it never is
     *
     * @psalm-pure
     */
    private static function hasTheWrongShape(int $flags_int_used, Union $input_type): ?bool
    {
        $array_required = self::hasFlag($flags_int_used, FILTER_REQUIRE_ARRAY);

        if (!$array_required
            && self::hasFlag($flags_int_used, FILTER_FORCE_ARRAY)
            && !self::hasFlag($flags_int_used, FILTER_REQUIRE_SCALAR)
        ) {
            return null;
        }

        $can_be_wrong = false;
        $always_wrong = true;

        foreach ($input_type->getAtomicTypes() as $atomic_type) {
            $is_array = $atomic_type instanceof TArray || $atomic_type instanceof TKeyedArray;

            if ($atomic_type instanceof TMixed || $array_required !== $is_array) {
                $can_be_wrong = true;
            }

            if ($array_required ? !$atomic_type instanceof Scalar && !$atomic_type instanceof TNull : !$is_array) {
                $always_wrong = false;
            }
        }

        if (!$can_be_wrong) {
            return null;
        }

        return $always_wrong;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function addReturnTaint(
        StatementsAnalyzer $statements_analyzer,
        CodeLocation $code_location,
        Union $return_type,
        string $function_id,
    ): Union {
        if ($statements_analyzer->data_flow_graph) {
            $function_return_sink = DataFlowNode::getForCallableReturn(
                $function_id,
                $code_location,
            );

            $statements_analyzer->data_flow_graph->addNode($function_return_sink);

            $function_param_sink = DataFlowNode::getForCallableArg(
                'builtin',
                $function_id,
                0,
                $code_location,
            );

            $statements_analyzer->data_flow_graph->addNode($function_param_sink);

            $statements_analyzer->data_flow_graph->addPath(
                $function_param_sink,
                $function_return_sink,
                'arg',
            );

            $return_type = $return_type->setParentNodes([$function_return_sink->id => $function_return_sink]);
        }

        return $return_type;
    }

    /** @return array<int, array{flags: list<int>, options: array<string, Union>}> */
    public static function getFilters(Codebase $codebase): array
    {
        $general_filter_flags = array(
            FILTER_REQUIRE_SCALAR,
            FILTER_REQUIRE_ARRAY,
            FILTER_FORCE_ARRAY,
            FILTER_FLAG_NONE, // does nothing, default
        );

        if ($codebase->analysis_php_version_id >= 8_05_00) {
            $general_filter_flags[] = self::FILTER_THROW_ON_FAILURE;
        }

        // https://www.php.net/manual/en/filter.filters.sanitize.php
        $sanitize_filters = array(
            FILTER_SANITIZE_EMAIL => array(
                'flags' => array(),
                'options' => array(),
            ),
            FILTER_SANITIZE_ENCODED => array(
                'flags' => array(
                    FILTER_FLAG_STRIP_LOW,
                    FILTER_FLAG_STRIP_HIGH,
                    FILTER_FLAG_STRIP_BACKTICK,
                    FILTER_FLAG_ENCODE_LOW,
                    FILTER_FLAG_ENCODE_HIGH,
                ),
                'options' => array(),
            ),
            FILTER_SANITIZE_NUMBER_FLOAT => array(
                'flags' => array(
                    FILTER_FLAG_ALLOW_FRACTION,
                    FILTER_FLAG_ALLOW_THOUSAND,
                    FILTER_FLAG_ALLOW_SCIENTIFIC,
                ),
                'options' => array(),
            ),
            FILTER_SANITIZE_NUMBER_INT => array(
                'flags' => array(),
                'options' => array(),
            ),
            FILTER_SANITIZE_SPECIAL_CHARS => array(
                'flags' => array(
                    FILTER_FLAG_STRIP_LOW,
                    FILTER_FLAG_STRIP_HIGH,
                    FILTER_FLAG_STRIP_BACKTICK,
                    FILTER_FLAG_ENCODE_HIGH,
                ),
                'options' => array(),
            ),
            FILTER_SANITIZE_FULL_SPECIAL_CHARS => array(
                'flags' => array(
                    FILTER_FLAG_NO_ENCODE_QUOTES,
                ),
                'options' => array(),
            ),
            FILTER_SANITIZE_URL => array(
                'flags' => array(),
                'options' => array(),
            ),
            FILTER_UNSAFE_RAW => array(
                'flags' => array(
                    FILTER_FLAG_EMPTY_STRING_NULL,
                    FILTER_FLAG_STRIP_LOW,
                    FILTER_FLAG_STRIP_HIGH,
                    FILTER_FLAG_STRIP_BACKTICK,
                    FILTER_FLAG_ENCODE_LOW,
                    FILTER_FLAG_ENCODE_HIGH,
                    FILTER_FLAG_ENCODE_AMP,
                ),
                'options' => array(),
            ),

        );

        if ($codebase->analysis_php_version_id <= 7_03_00) {
            // FILTER_SANITIZE_MAGIC_QUOTES
            $sanitize_filters[521] = array(
                'flags' => array(),
                'options' => array(),
            );
        }

        // FILTER_SANITIZE_STRING, deprecated in PHP 8.1 but still there
        $sanitize_filters[513] = array(
            'flags' => array(
                FILTER_FLAG_EMPTY_STRING_NULL,
                FILTER_FLAG_NO_ENCODE_QUOTES,
                FILTER_FLAG_STRIP_LOW,
                FILTER_FLAG_STRIP_HIGH,
                FILTER_FLAG_STRIP_BACKTICK,
                FILTER_FLAG_ENCODE_LOW,
                FILTER_FLAG_ENCODE_HIGH,
                FILTER_FLAG_ENCODE_AMP,
            ),
            'options' => array(),
        );

        if ($codebase->analysis_php_version_id >= 7_03_00) {
            // was added as a replacement for FILTER_SANITIZE_MAGIC_QUOTES
            $sanitize_filters[FILTER_SANITIZE_ADD_SLASHES] = array(
                'flags' => array(),
                'options' => array(),
            );
        }

        foreach ($sanitize_filters as $filter_int => $filter_data) {
            $sanitize_filters[$filter_int]['flags'] = array_merge($filter_data['flags'], $general_filter_flags);
        }

        // https://www.php.net/manual/en/filter.filters.validate.php
        // validation filters all match bitmask 0x100
        // all support FILTER_NULL_ON_FAILURE flag https://www.php.net/manual/en/filter.filters.flags.php
        $general_filter_flags_validate = array_merge($general_filter_flags, array(FILTER_NULL_ON_FAILURE));

        $validate_filters = array(
            FILTER_VALIDATE_BOOLEAN => array(
                'flags' => array(),
                'options' => array(),
            ),
            FILTER_VALIDATE_EMAIL => array(
                'flags' => array(
                    FILTER_FLAG_EMAIL_UNICODE,
                ),
                'options' => array(),
            ),
            FILTER_VALIDATE_FLOAT => array(
                'flags' => array(
                    FILTER_FLAG_ALLOW_THOUSAND,
                ),
                'options' => array(
                    'decimal' => new Union([
                        Type::getAtomicStringFromLiteral('.'),
                        Type::getAtomicStringFromLiteral(','),
                    ]),
                ),
            ),
            FILTER_VALIDATE_INT => array(
                'flags' => array(
                    FILTER_FLAG_ALLOW_OCTAL,
                    FILTER_FLAG_ALLOW_HEX,
                ),
                'options' => array(
                    'min_range' => Type::getNumeric(),
                    'max_range' => Type::getNumeric(),
                ),
            ),
            FILTER_VALIDATE_IP => array(
                'flags' => array(
                    FILTER_FLAG_IPV4,
                    FILTER_FLAG_IPV6,
                    FILTER_FLAG_NO_PRIV_RANGE,
                    FILTER_FLAG_NO_RES_RANGE,

                ),
                'options' => array(),
            ),
            FILTER_VALIDATE_MAC => array(
                'flags' => array(),
                'options' => array(),
            ),
            FILTER_VALIDATE_REGEXP => array(
                'flags' => array(),
                'options' => array(
                    'regexp' => Type::getNonFalsyString(),
                ),
            ),
            FILTER_VALIDATE_URL => array(
                'flags' => array(
                    FILTER_FLAG_PATH_REQUIRED,
                    FILTER_FLAG_QUERY_REQUIRED,
                ),
                'options' => array(),
            ),

        );

        if ($codebase->analysis_php_version_id >= 7_04_00) {
            $validate_filters[FILTER_VALIDATE_FLOAT]['options']['min_range'] = Type::getNumeric();
            $validate_filters[FILTER_VALIDATE_FLOAT]['options']['max_range'] = Type::getNumeric();
        }

        if ($codebase->analysis_php_version_id < 8_00_00) {
            // phpcs:ignore SlevomatCodingStandard.Numbers.RequireNumericLiteralSeparator.RequiredNumericLiteralSeparator
            $validate_filters[FILTER_VALIDATE_URL]['flags'][] = 65536; // FILTER_FLAG_SCHEME_REQUIRED
            // phpcs:ignore SlevomatCodingStandard.Numbers.RequireNumericLiteralSeparator.RequiredNumericLiteralSeparator
            $validate_filters[FILTER_VALIDATE_URL]['flags'][] = 131072; // FILTER_FLAG_HOST_REQUIRED
        }

        if ($codebase->analysis_php_version_id >= 8_05_00) {
            $validate_filters[FILTER_VALIDATE_IP]['flags'][] = self::FILTER_FLAG_GLOBAL_RANGE_SINCE_PHP_85;
        } elseif ($codebase->analysis_php_version_id >= 8_02_00) {
            // its value depends on the PHP Psalm runs on
            $validate_filters[FILTER_VALIDATE_IP]['flags'][] = FILTER_FLAG_GLOBAL_RANGE;
        }

        if ($codebase->analysis_php_version_id >= 7_00_00) {
            $validate_filters[FILTER_VALIDATE_DOMAIN] = array(
                'flags' => array(
                    FILTER_FLAG_HOSTNAME,
                ),
                'options' => array(),
            );
        }

        foreach ($validate_filters as $filter_int => $filter_data) {
            $validate_filters[$filter_int]['flags'] = array_merge(
                $filter_data['flags'],
                $general_filter_flags_validate,
            );

            $default_options = array(
                'default' => Type::getMixed(),
            );
            $validate_filters[$filter_int]['options'] = array_merge($filter_data['options'], $default_options);
        }

        // https://www.php.net/manual/en/filter.filters.misc.php
        $other_filters = array(
            FILTER_CALLBACK => array(
                // the docs say that all flags are ignored
                // however this seems to be incorrect https://github.com/php/doc-en/issues/2708
                // however they can only be used in the options array, not as a param directly
                'flags' => $general_filter_flags_validate,
                // the options array is required for this filter
                // and must be a valid callback instead of an array like in other cases
                'options' => array(),
            ),
        );

        return $sanitize_filters + $validate_filters + $other_filters;
    }
}
