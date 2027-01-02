<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Greater;
use PhpParser\Node\Expr\BinaryOp\GreaterOrEqual;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\NotEqual;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BinaryOp\Smaller;
use PhpParser\Node\Expr\BinaryOp\SmallerOrEqual;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Scalar\Int_;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\FileSource;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ConditionIssueFactory;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Codebase\CanonicalPaths;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\StringContext;
use Psalm\Internal\Codebase\TaintValidations;
use Psalm\Internal\Codebase\UrlHosts;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\AssertionReconciler;
use Psalm\Internal\Type\AtomicKind;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\PatternCharacters;
use Psalm\Internal\Type\PatternGroups;
use Psalm\Internal\Type\SimpleAssertionReconciler;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\RedundantIdentityWithTrue;
use Psalm\Issue\TypeDoesNotContainNull;
use Psalm\Issue\TypeDoesNotContainType;
use Psalm\Issue\UnevaluatedCode;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualIdentical;
use Psalm\Node\Expr\BinaryOp\VirtualNotIdentical;
use Psalm\Node\Expr\VirtualArrayDimFetch;
use Psalm\Node\Expr\VirtualPropertyFetch;
use Psalm\Node\VirtualNode;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\Any;
use Psalm\Storage\Assertion\ArrayKeyExists;
use Psalm\Storage\Assertion\Empty_;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\HasArrayValue;
use Psalm\Storage\Assertion\HasAtLeastCount;
use Psalm\Storage\Assertion\HasExactCount;
use Psalm\Storage\Assertion\HasMethod;
use Psalm\Storage\Assertion\InArray;
use Psalm\Storage\Assertion\IsAClass;
use Psalm\Storage\Assertion\IsClassEqual;
use Psalm\Storage\Assertion\IsCountable;
use Psalm\Storage\Assertion\IsEqualIsset;
use Psalm\Storage\Assertion\IsGreaterThan;
use Psalm\Storage\Assertion\IsGreaterThanOrEqualTo;
use Psalm\Storage\Assertion\IsIdentical;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Storage\Assertion\IsLessThan;
use Psalm\Storage\Assertion\IsLessThanOrEqualTo;
use Psalm\Storage\Assertion\IsLooselyEqual;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotIsset;
use Psalm\Storage\Assertion\IsNotLooselyEqual;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\MatchesPattern;
use Psalm\Storage\Assertion\NestedAssertions;
use Psalm\Storage\Assertion\NonEmpty;
use Psalm\Storage\Assertion\NonEmptyCountable;
use Psalm\Storage\Assertion\NotNonEmptyCountable;
use Psalm\Storage\Assertion\PassesCtype;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Storage\Possibilities;
use Psalm\Storage\PropertyStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\DependentType;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TDecimalIntString;
use Psalm\Type\Atomic\TDependentGetDebugType;
use Psalm\Type\Atomic\TDependentGetType;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTraitString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_filter;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function array_merge_recursive;
use function array_push;
use function array_unshift;
use function array_values;
use function count;
use function count_chars;
use function explode;
use function in_array;
use function is_int;
use function is_nan;
use function is_numeric;
use function ltrim;
use function max;
use function min;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strstr;
use function strtolower;
use function substr;

use const ARRAY_FILTER_USE_KEY;
use const COUNT_NORMAL;
use const FILTER_FORCE_ARRAY;
use const FILTER_NULL_ON_FAILURE;
use const FILTER_REQUIRE_ARRAY;
use const FILTER_VALIDATE_BOOLEAN;
use const FILTER_VALIDATE_FLOAT;
use const FILTER_VALIDATE_INT;
use const FILTER_VALIDATE_IP;
use const FILTER_VALIDATE_MAC;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * @internal
 * This class transform conditions in code into "assertions" that will be reconciled with the type already known of a
 * given variable to narrow the type or find paradox.
 * For example if $a is an int, if($a > 0) will be turned into an assertion to make psalm understand that in the
 * if block, $a is a positive-int
 */
final class AssertionFinder
{
    /**
     * The pattern of the strings that pass each check. In a locale with letters of its own, they are bytes above 127,
     * that no taint needs.
     */
    private const CTYPE_PATTERNS = [
        'ctype_alnum' => '/^[a-zA-Z0-9]+$/D',
        'ctype_alpha' => '/^[a-zA-Z]+$/D',
        'ctype_digit' => '/^[0-9]+$/D',
        'ctype_graph' => '/^[!-~]+$/D',
        'ctype_lower' => '/^[a-z]+$/D',
        'ctype_print' => '/^[ -~]+$/D',
        'ctype_upper' => '/^[A-Z]+$/D',
        'ctype_xdigit' => '/^[0-9a-fA-F]+$/D',
    ];

    public const ASSIGNMENT_TO_RIGHT = 1;
    public const ASSIGNMENT_TO_LEFT = -1;

    private const COUNT_FUNCTIONS = ['count', 'sizeof'];
    private const STRING_LENGTH_FUNCTIONS = ['strlen', 'mb_strlen'];

    /** The functions whose result tells whether an extension, a native symbol or a PHP version is available */
    private const GUARD_FUNCTIONS = [
        'function_exists',
        'class_exists',
        'interface_exists',
        'enum_exists',
        'method_exists',
        'defined',
        'extension_loaded',
        'version_compare',
    ];

    /**
     * Gets all the type assertions in a conditional
     *
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    public static function scrapeAssertions(
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase = null,
        bool $inside_negation = false,
        bool $cache = true,
        bool $inside_conditional = true,
    ): array {
        // what the result of a validation tells of the value it validated, which the negation of the condition must
        // tell alone: it would be one of several possibilities next to what the condition says of the result
        if ($source instanceof StatementsAnalyzer
            && ($validation = TaintValidations::getAssertions($source, $conditional)) !== []
        ) {
            return $validation;
        }

        return self::scrapeAssertionsOfConditional(
            $conditional,
            $this_class_name,
            $source,
            $codebase,
            $inside_negation,
            $cache,
            $inside_conditional,
        );
    }

    /**
     * What an assignment being truthy says of the variable assigned, and of the variables a destructuring assigns
     *
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getAssignmentAssertions(
        PhpParser\Node\Expr\Assign|PhpParser\Node\Expr\AssignRef $conditional,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase,
        bool $inside_negation,
        bool $cache,
        bool $inside_conditional,
    ): array {
        $if_types = [];

        $var_name = ExpressionIdentifier::getExtendedVarId(
            $conditional->var,
            $this_class_name,
            $source,
        );

        $is_call = ($conditional->expr instanceof PhpParser\Node\Expr\FuncCall
                || $conditional->expr instanceof PhpParser\Node\Expr\MethodCall
                || $conditional->expr instanceof PhpParser\Node\Expr\StaticCall)
            && !$conditional->expr->isFirstClassCallable();

        $call_assertions = $inside_conditional && $is_call
            ? self::getConditionalCallAssertions($conditional->expr, $this_class_name, $source)
            : null;

        // where nothing is asserted if true, scraping the call gives the negation of an `@psalm-assert-if-false` tag
        // where there is one
        if ($call_assertions !== null
            && ($call_assertions[0] !== [] || !$call_assertions[3] || count($call_assertions[1]) !== 1)
        ) {
            $candidate_if_types = $call_assertions[0];
        } else {
            $candidate_if_types = $inside_conditional
                ? self::scrapeAssertions(
                    $conditional->expr,
                    $this_class_name,
                    $source,
                    $codebase,
                    $inside_negation,
                    $cache,
                    $inside_conditional,
                )
                : [];
        }

        if ($var_name) {
            if ($candidate_if_types) {
                // all of a call's hold; of another expression only the first is taken, so what a comparison says as a
                // whole where it holds has to come as one
                $nested_types = $is_call ? array_merge_recursive(...$candidate_if_types) : $candidate_if_types[0];

                $if_types[$var_name] = [[new NestedAssertions(
                    self::withoutAssertionsOnOverwritten($nested_types, $var_name),
                )]];
            } else {
                $if_types[$var_name] = [[new Truthy()]];
            }
        } elseif (($conditional->var instanceof PhpParser\Node\Expr\List_
                || $conditional->var instanceof PhpParser\Node\Expr\Array_)
            && $source instanceof StatementsAnalyzer
            && ($value_type = $source->node_data->getType($conditional->expr))
        ) {
            $if_types = self::getDestructuringAssertions(
                $conditional->var,
                $value_type,
                $this_class_name,
                $source,
            );
        }

        return $if_types !== [] ? [$if_types] : [];
    }

    /**
     * Leaves out what was asserted of the previous value of the assigned variable, also in a chained assignment
     *
     * @template TAndedTypes of list<list<Assertion>>
     * @param array<string, TAndedTypes> $types
     * @return array<string, TAndedTypes|non-empty-list<non-empty-list<Assertion>>>
     * @psalm-pure
     */
    private static function withoutAssertionsOnOverwritten(array $types, string $assigned_var_id): array
    {
        $kept = $types;

        foreach ($types as $var_id => $anded_types) {
            $changed = FormulaGenerator::isChangedByAnyAssigned($var_id, [$assigned_var_id => true]);
            $nested = $anded_types[0][0] ?? null;

            // what a repeated assignment to the same variable nests is about other variables
            if ($nested instanceof NestedAssertions && (!$changed || $var_id === $assigned_var_id)) {
                $kept[$var_id] = [[new NestedAssertions(
                    self::withoutAssertionsOnOverwritten($nested->assertions, $assigned_var_id),
                )]];
            } elseif ($changed) {
                unset($kept[$var_id]);
            }
        }

        // what is left must not be negated alone, as it doesn't tell what made the call return false
        if (count($kept) < count($types)) {
            $kept[$assigned_var_id] = [[new Any()]];
        }

        return $kept;
    }

    /**
     * Gets all the type assertions in a conditional
     *
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function scrapeAssertionsOfConditional(
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase = null,
        bool $inside_negation = false,
        bool $cache = true,
        bool $inside_conditional = true,
    ): array {
        $if_types = [];
        $conditional = self::withoutErrorSuppress($conditional);

        if ($conditional instanceof PhpParser\Node\Expr\Instanceof_) {
            return self::getAndCheckInstanceofAssertions(
                $conditional,
                $codebase,
                $source,
                $this_class_name,
                $inside_negation,
            );
        }

        if ($conditional instanceof PhpParser\Node\Expr\Assign
            || $conditional instanceof PhpParser\Node\Expr\AssignRef
        ) {
            return self::getAssignmentAssertions(
                $conditional,
                $this_class_name,
                $source,
                $codebase,
                $inside_negation,
                $cache,
                $inside_conditional,
            );
        }

        // `$a--` and `$a++` are the value `$a` had before, truthy where it wasn't 0: where `$a` isn't -1 or 1 now
        if (($conditional instanceof PhpParser\Node\Expr\PostDec
                || $conditional instanceof PhpParser\Node\Expr\PostInc)
            && $source instanceof StatementsAnalyzer
            && ($old_type = $source->node_data->getType($conditional))
            && $old_type->isInt()
            && ($incremented_var_name = ExpressionIdentifier::getExtendedVarId(
                $conditional->var,
                $this_class_name,
                $source,
            )) !== null
        ) {
            return [[$incremented_var_name => [[new IsNotIdentical(
                new TLiteralInt($conditional instanceof PhpParser\Node\Expr\PostInc ? 1 : -1),
            )]]]];
        }

        $var_name = ExpressionIdentifier::getExtendedVarId(
            $conditional,
            $this_class_name,
            $source,
        );

        if ($var_name) {
            $if_types[$var_name] = [[new Truthy()]];

            if (!$conditional instanceof PhpParser\Node\Expr\MethodCall
                && !$conditional instanceof PhpParser\Node\Expr\StaticCall
                && !$conditional instanceof PhpParser\Node\Expr\FuncCall
            ) {
                return [$if_types];
            }
        } elseif ($conditional instanceof PhpParser\Node\Expr\NullsafePropertyFetch) {
            $if_types = self::getNullsafeAssertions($conditional, new Truthy(), $this_class_name, $source);

            if ($if_types !== []) {
                return [$if_types];
            }
        }

        if ($conditional instanceof PhpParser\Node\Expr\BooleanNot) {
            return [];
        }

        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            && ($coalesce_assertions = self::getCoalesceAssertions(
                $conditional,
                $this_class_name,
                $source,
                $codebase,
            )) !== null
        ) {
            return $coalesce_assertions;
        }

        $string_length_assertions = self::getStringLengthAssertions($conditional, $this_class_name, $source);
        if ($string_length_assertions !== []) {
            return $string_length_assertions;
        }

        $count_assertions = self::getCountComparisonAssertions($conditional, $this_class_name, $source, $codebase);
        if ($count_assertions !== null) {
            return $count_assertions;
        }

        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
        ) {
            return [
                ...self::scrapeComparisonAssertions(
                    $conditional,
                    $this_class_name,
                    $source,
                    $codebase,
                    $cache,
                    $inside_conditional,
                    $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
                        || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotEqual,
                ),
                ...self::getNonEmptyCountAssertions($conditional, $this_class_name, $source),
            ];
        }

        //A nullsafe method call basically adds an assertion !null for the checked variable
        if ($conditional instanceof PhpParser\Node\Expr\NullsafeMethodCall) {
            $if_types = [];

            $var_name = ExpressionIdentifier::getExtendedVarId(
                $conditional->var,
                $this_class_name,
                $source,
            );

            if ($var_name) {
                $if_types[$var_name] = [[new IsNotType(new TNull())]];
            }

            //we may throw a RedundantNullsafeMethodCall here in the future if $var_name is never null

            return $if_types !== [] ? [$if_types] : [];
        }

        if ($conditional instanceof PhpParser\Node\Expr\BinaryOp\Greater
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\Smaller
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\SmallerOrEqual
        ) {
            $null_position = self::hasNullVariable($conditional, $source);

            if ($null_position !== null) {
                // null is compared as false, or as '' with a string: `$a > null` holds where `$a != null` does and
                // `$a <= null` where `$a == null` does, while `$a >= null` always holds and `$a < null` never does
                $operand_is_greater = ($null_position === self::ASSIGNMENT_TO_RIGHT)
                    === ($conditional instanceof Greater || $conditional instanceof GreaterOrEqual);
                $strict = $conditional instanceof Greater || $conditional instanceof Smaller;

                return $operand_is_greater === $strict
                    ? self::getNullComparisonAssertions(
                        $conditional,
                        $this_class_name,
                        $source,
                        $codebase,
                        $null_position,
                        $operand_is_greater,
                    )
                    : [];
            }

            return self::getOrderAssertions($conditional, $source, $this_class_name);
        }

        if ($conditional instanceof PhpParser\Node\Expr\FuncCall && !$conditional->isFirstClassCallable()) {
            // what the function asserts of its arguments (`@psalm-assert-if-true`) says more than a remembered call
            // being truthy, as for a method below
            $function_assertions = self::processFunctionCall(
                $conditional,
                $this_class_name,
                $source,
                $codebase,
                $inside_negation,
            );

            return $function_assertions || !$if_types ? $function_assertions : [$if_types];
        }

        if (($conditional instanceof PhpParser\Node\Expr\MethodCall
            || $conditional instanceof PhpParser\Node\Expr\StaticCall)
            && !$conditional->isFirstClassCallable()
        ) {
            $custom_assertions = self::processCustomAssertion($conditional, $this_class_name, $source);

            if ($custom_assertions !== []) {
                return $custom_assertions;
            }

            return $if_types !== [] ? [$if_types] : [];
        }

        if ($conditional instanceof PhpParser\Node\Expr\Empty_) {
            $var_name = ExpressionIdentifier::getExtendedVarId(
                $conditional->expr,
                $this_class_name,
                $source,
            );

            if ($var_name) {
                if ($conditional->expr instanceof PhpParser\Node\Expr\Variable
                    && $source instanceof StatementsAnalyzer
                    && ($var_type = $source->node_data->getType($conditional->expr))
                    && !$var_type->isMixed()
                    && !$var_type->possibly_undefined
                ) {
                    $if_types[$var_name] = [[new Falsy()]];
                } else {
                    $if_types[$var_name] = [[new Empty_()]];
                }
            }

            return $if_types !== [] ? [$if_types] : [];
        }

        if ($conditional instanceof PhpParser\Node\Expr\Isset_) {
            return self::getIssetAssertions($conditional, $this_class_name, $source);
        }

        return [];
    }

    /**
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getIssetAssertions(
        PhpParser\Node\Expr\Isset_ $conditional,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        $if_types = [];

        foreach ($conditional->vars as $isset_var) {
            // `isset($a[$k], $b[$k = 1])` says nothing of the last `$k`
            if ($if_types !== []) {
                foreach (FormulaGenerator::getAssignedVarIds(
                    $isset_var,
                    $this_class_name,
                    $source instanceof StatementsAnalyzer ? $source->node_data : null,
                ) as $assigned_var_id => $_) {
                    $if_types = self::withoutAssertionsOnOverwritten($if_types, $assigned_var_id);
                }
            }

            $var_name = ExpressionIdentifier::getExtendedVarId(
                $isset_var,
                $this_class_name,
                $source,
            );

            $var_name ??= self::getIdOfSetNullsafeChain($isset_var, $this_class_name, $source);
            $tracked_var_name = $var_name;

            if ($var_name) {
                if ($isset_var instanceof PhpParser\Node\Expr\Variable
                    && $source instanceof StatementsAnalyzer
                    && ($var_type = $source->node_data->getType($isset_var))
                    && !$var_type->isMixed()
                    && !$var_type->possibly_undefined
                    && !$var_type->possibly_undefined_from_try
                ) {
                    $if_types[$var_name] = [[new IsNotType(new TNull())]];
                } else {
                    $if_types[$var_name] = [[new IsIsset]];
                }
            } else {
                // look for any variables we *can* use for an isset assertion
                $array_root = $isset_var;

                while ($array_root instanceof PhpParser\Node\Expr\ArrayDimFetch && !$var_name) {
                    $array_root = $array_root->var;

                    $var_name = ExpressionIdentifier::getExtendedVarId(
                        $array_root,
                        $this_class_name,
                        $source,
                    );
                }

                if ($var_name) {
                    // an array that has an offset is not empty, whatever the offset is
                    $if_types[$var_name] = [[new IsEqualIsset], [new NonEmptyCountable(false)]];
                }
            }

            // A symbolic arithmetic offset was previously unidentified, so isset() asserted
            // the root instead. Keep that root fact for those newly identified offsets, but
            // not for literal-valued expressions that already had a precise offset id.
            $dim_fetch = $isset_var;
            $has_symbolic_arithmetic_offset = false;

            while ($dim_fetch instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                if (($dim_fetch->dim instanceof PhpParser\Node\Expr\BinaryOp
                        || $dim_fetch->dim instanceof PhpParser\Node\Expr\UnaryMinus
                        || $dim_fetch->dim instanceof PhpParser\Node\Expr\UnaryPlus
                        || $dim_fetch->dim instanceof PhpParser\Node\Expr\Cast)
                    && ExpressionIdentifier::getArithmeticOffsetKey($dim_fetch->dim, $source) !== null
                ) {
                    $dim_type = $source instanceof StatementsAnalyzer
                        ? $source->node_data->getType($dim_fetch->dim)
                        : null;
                    $has_symbolic_arithmetic_offset = !$dim_type
                        || (!$dim_type->isSingleStringLiteral() && !$dim_type->isSingleIntLiteral());

                    if ($has_symbolic_arithmetic_offset) {
                        break;
                    }
                }

                $dim_fetch = $dim_fetch->var;
            }

            if ($tracked_var_name !== null && $has_symbolic_arithmetic_offset) {
                $array_root = $isset_var;

                while ($array_root instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                    $array_root = $array_root->var;
                }

                $array_root_var_name = ExpressionIdentifier::getExtendedVarId(
                    $array_root,
                    $this_class_name,
                    $source,
                );

                if ($array_root_var_name !== null) {
                    $if_types[$array_root_var_name][] = [new IsEqualIsset];
                }
            }

            // each offset of the chain is a key of its array
            $dim_fetch = $isset_var;

            while ($dim_fetch instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                if ($dim_fetch->dim
                    && $source instanceof StatementsAnalyzer
                    && ($key_var_name = ExpressionIdentifier::getExtendedVarId(
                        $dim_fetch->dim,
                        $this_class_name,
                        $source,
                    )) !== null
                    && ($array_type = $source->node_data->getType($dim_fetch->var))
                    && ($key_type = $source->node_data->getType($dim_fetch->dim))
                    && ($key_assertion = self::getKeyOfTemplateAssertion(
                        $dim_fetch->var,
                        $array_type,
                        $key_type,
                        $this_class_name,
                        $source,
                    ) ?? self::getKeyOfWrittenArrayAssertion(
                        $dim_fetch,
                        $array_type,
                        $key_type,
                        $this_class_name,
                        $source,
                    ))
                ) {
                    $if_types[$key_var_name][] = [$key_assertion];
                }

                $dim_fetch = $dim_fetch->var;
            }

            $receiver_assertions = self::getNullsafeReceiverAssertions($isset_var, $this_class_name, $source);

            foreach ($receiver_assertions as $receiver_id => $receiver_assertion) {
                $if_types[$receiver_id][] = [$receiver_assertion];
            }
        }

        return $if_types !== [] ? [$if_types] : [];
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @param bool $negated whether the comparison is `!==` or `!=`
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function scrapeComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase,
        bool $cache,
        bool $inside_conditional,
        bool $negated,
    ): array {
        if ($source instanceof StatementsAnalyzer
            && ($pattern_assertions = self::getComparedPatternMatchAssertions(
                $conditional,
                $this_class_name,
                $source,
                $negated,
            )) !== null
        ) {
            return $pattern_assertions;
        }

        if ($source instanceof StatementsAnalyzer
            && ($prefix_assertions = self::getCanonicalPathPrefixAssertions($conditional, $source, $negated)) !== []
        ) {
            return $prefix_assertions;
        }

        if ($source instanceof StatementsAnalyzer
            && ($coalesce_assertions = self::getCoalescedLiteralComparisonAssertions(
                $conditional,
                $this_class_name,
                $source,
                $negated,
            )) !== []
        ) {
            return $coalesce_assertions;
        }

        $null_position = self::hasNullVariable($conditional, $source);

        if ($null_position !== null) {
            return self::getNullComparisonAssertions(
                $conditional,
                $this_class_name,
                $source,
                $codebase,
                $null_position,
                $negated,
            );
        }

        $node_data = $source instanceof StatementsAnalyzer ? $source->node_data : null;
        $false_position = self::hasFalseVariable($conditional, $node_data);

        if ($false_position) {
            return self::getBoolComparisonAssertions(
                $conditional,
                $this_class_name,
                $source,
                $codebase,
                $false_position,
                false,
                $negated,
                $cache,
                $inside_conditional,
            );
        }

        $true_position = self::hasTrueVariable($conditional, $node_data);

        if ($true_position) {
            return self::getBoolComparisonAssertions(
                $conditional,
                $this_class_name,
                $source,
                $codebase,
                $true_position,
                true,
                $negated,
                $cache,
                $inside_conditional,
            );
        }

        $empty_array_position = self::hasEmptyArrayVariable($conditional);

        if ($empty_array_position !== null) {
            return self::getEmptyArrayComparisonAssertions(
                $conditional,
                $this_class_name,
                $source,
                $codebase,
                $empty_array_position,
                $negated,
            );
        }

        $gettype_position = self::getPositionOfCallComparedWithName(
            $conditional,
            $source,
            'gettype',
            false,
        );

        if ($gettype_position) {
            return self::getGettypeComparisonAssertions(
                $conditional,
                $this_class_name,
                $source,
                $gettype_position,
                $negated,
            );
        }

        $get_debug_type_position = self::getPositionOfCallComparedWithName(
            $conditional,
            $source,
            'get_debug_type',
            true,
        );

        if ($get_debug_type_position) {
            return self::getGetdebugtypeComparisonAssertions(
                $conditional,
                $this_class_name,
                $source,
                $codebase,
                $get_debug_type_position,
                $negated,
            );
        }

        if (!$source instanceof StatementsAnalyzer) {
            return [];
        }

        $getclass_position = self::hasGetClassCheck($conditional, $source);

        if ($getclass_position) {
            return self::getGetclassComparisonAssertions(
                $conditional,
                $this_class_name,
                $source,
                $getclass_position,
                $negated,
            );
        }

        $typed_value_position = self::hasTypedValueComparison($conditional, $source);

        if ($typed_value_position) {
            $assertions = self::getTypedValueComparisonAssertions(
                $conditional,
                $this_class_name,
                $source,
                $codebase,
                $typed_value_position,
                $negated,
            );

            $step_assertions = self::getSteppedVariableComparisonAssertions(
                $conditional,
                $this_class_name,
                $source,
                $negated,
            );

            if ($step_assertions === []) {
                return $assertions;
            }

            return $assertions === [] ? $step_assertions : [$assertions[0] + $step_assertions[0]];
        }

        return self::getOperandTypeComparisonAssertions($conditional, $this_class_name, $source, $codebase);
    }

    /**
     * What `$a ?? D` being truthy says of `$a`
     *
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>|null
     */
    private static function getCoalesceAssertions(
        PhpParser\Node\Expr\BinaryOp\Coalesce $conditional,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase,
    ): ?array {
        // `($a['k'] ?? false)` is truthy when `$a['k']` is set and truthy, as for `!empty($a['k'])`; the other falsy
        // defaults (`?? 0`, `?? ''`, `?? []`) mean the same
        if (FormulaGenerator::isFalsyLiteral($conditional->right)) {
            $coalesced_var_name = ExpressionIdentifier::getExtendedVarId(
                $conditional->left,
                $this_class_name,
                $source,
            );

            // as `!empty($a['k'])`, which also holds for an item that may be missing
            return $coalesced_var_name !== null ? [[$coalesced_var_name => [[new NonEmpty()]]]] : null;
        }

        // a bool `$a['k'] ?? true` is truthy where it is true, so it says what `($a['k'] ?? true) === true` does
        if ($source instanceof StatementsAnalyzer
            && ($coalesce_type = $source->node_data->getType($conditional)) !== null
            && array_all($coalesce_type->getAtomicTypes(), static fn(Atomic $type): bool => $type instanceof TBool)
            && ($coalesced_with_default = self::getCoalescedWithDefaultAssertions(
                $conditional,
                [new IsType(new TTrue())],
                $this_class_name,
                $source,
                $codebase,
            )) !== null
        ) {
            return [[$coalesced_with_default[0] => $coalesced_with_default[1]]];
        }

        return null;
    }

    /**
     * `($a ?? D) === V` with literals `D` and `V`: where `V` is not `D` it holds only if `$a` is set and `V`, and
     * `($a ?? D) === D` holds if `$a` is not set or is `D`. A comparison that fails says the opposite.
     *
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getCoalescedLiteralComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        StatementsAnalyzer $source,
        bool $negated,
    ): array {
        if (!self::isStrictComparison($conditional)) {
            return [];
        }

        $coalesce = $conditional->left instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            ? $conditional->left
            : $conditional->right;
        $value_expr = $coalesce === $conditional->left ? $conditional->right : $conditional->left;

        if (!$coalesce instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            || ($var_id = ExpressionIdentifier::getExtendedVarId($coalesce->left, $this_class_name, $source)) === null
            || !($default_type = $source->node_data->getType($coalesce->right))
            || !($value_type = $source->node_data->getType($value_expr))
            || !self::isSingleScalarLiteral($default_type)
            || !self::isSingleScalarLiteral($value_type)
        ) {
            return [];
        }

        $default = $default_type->getSingleAtomic();
        $literal = $value_type->getSingleAtomic();
        $is_default = self::areSameLiteral($coalesce->right, $default, $value_expr, $literal, $source);

        if ($is_default === null) {
            return [];
        }

        $value = $literal instanceof Atomic\TTrue || $literal instanceof Atomic\TFalse
            ? new IsType($literal)
            : new IsIdentical($literal);
        $not_value = $value->getNegation();

        if ($is_default) {
            // after `$a ?? ($a = D)`, `$a` is set on both branches, and may be `D` whatever its type was
            if (FormulaGenerator::isChangedByAnyAssigned(
                $var_id,
                FormulaGenerator::getAssignedVarIds($coalesce->right, $this_class_name, $source->node_data),
            )) {
                return [[$var_id => $negated
                    ? [[new IsEqualIsset()], [$not_value]]
                    : [[new IsNotIsset(), $value]],
                ]];
            }

            $set_type = $source->node_data->getType($coalesce->left);

            // where no value of `$a` is `D`, the comparison only checks that `$a` is set
            if ($set_type !== null
                && !UnionTypeComparator::canExpressionTypesBeIdentical($source->getCodebase(), $set_type, $value_type)
            ) {
                return [[$var_id => [[$negated ? new IsIsset() : new IsNotIsset()]]]];
            }

            return [[$var_id => $negated ? [[new IsIsset()], [$not_value]] : [[new IsNotIsset(), $value]]]];
        }

        return [[$var_id => $negated ? [[new IsNotIsset(), $not_value]] : [[new IsEqualIsset()], [$value]]]];
    }

    /**
     * @psalm-pure
     */
    private static function isSingleScalarLiteral(Union $type): bool
    {
        if (!$type->isSingleAtomic()) {
            return false;
        }

        $atomic = $type->getSingleAtomic();

        return $atomic instanceof Atomic\TLiteralString
            || $atomic instanceof Atomic\TLiteralInt
            || $atomic instanceof Atomic\TTrue
            || $atomic instanceof Atomic\TFalse;
    }

    /**
     * `AliasOfA::class` has the type of `A::class`: which name of the class a variable or a constant holds is not known
     *
     * @return ?bool null when it depends on that name
     * @psalm-capabilities read-props
     */
    private static function areSameLiteral(
        PhpParser\Node\Expr $a_expr,
        Atomic $a,
        PhpParser\Node\Expr $b_expr,
        Atomic $b,
        StatementsAnalyzer $source,
    ): ?bool {
        if (!$a instanceof TLiteralString || !$b instanceof TLiteralString) {
            return $a->getId() === $b->getId();
        }

        $a_string = self::getRuntimeString($a_expr, $a, $source);
        $b_string = self::getRuntimeString($b_expr, $b, $source);

        if ($a_string !== null && $b_string !== null) {
            return $a_string === $b_string;
        }

        $a_string ??= $a->value;
        $b_string ??= $b->value;

        if ($a_string === $b_string && $a instanceof TLiteralClassString && $b instanceof TLiteralClassString) {
            return true;
        }

        $classlikes = $source->getCodebase()->classlikes;

        return $classlikes->getUnAliasedName($a_string) === $classlikes->getUnAliasedName($b_string) ? null : false;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getRuntimeString(
        PhpParser\Node\Expr $expr,
        TLiteralString $literal,
        StatementsAnalyzer $source,
    ): ?string {
        if (!$literal instanceof TLiteralClassString) {
            return $literal->value;
        }

        if (!$expr instanceof PhpParser\Node\Expr\ClassConstFetch
            || !$expr->class instanceof PhpParser\Node\Name
            || !$expr->name instanceof PhpParser\Node\Identifier
            || strtolower($expr->name->name) !== 'class'
        ) {
            return null;
        }

        return in_array(strtolower($expr->class->toString()), ['self', 'static', 'parent'], true)
            ? $literal->value
            : ClassLikeAnalyzer::getFQCLNFromNameObject($expr->class, $source->getAliases());
    }

    /**
     * `$a-- !== 0` compares the value `$a` had before: what `$a` holds afterwards is compared with the integer shifted
     * by one (see getComparedVarId())
     *
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getSteppedVariableComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        StatementsAnalyzer $source,
        bool $negated,
    ): array {
        if ($conditional->left instanceof PhpParser\Node\Expr\PostInc
            || $conditional->left instanceof PhpParser\Node\Expr\PostDec
        ) {
            [$step, $value, $later_operand] = [$conditional->left, $conditional->right, $conditional->right];
        } elseif ($conditional->right instanceof PhpParser\Node\Expr\PostInc
            || $conditional->right instanceof PhpParser\Node\Expr\PostDec
        ) {
            [$step, $value, $later_operand] = [$conditional->right, $conditional->left, null];
        } else {
            return [];
        }

        $value_type = $source->node_data->getType($value);

        if ($value_type === null || !$value_type->isSingleIntLiteral()) {
            return [];
        }

        $compared_value = $value_type->getSingleIntLiteral()->value;
        $var_id = self::getComparedVarId($step, $later_operand, $this_class_name, $source, $compared_value);

        if ($var_id === null) {
            return [];
        }

        return [[$var_id => [[self::withPolarity(new IsIdentical(new TLiteralInt($compared_value)), $negated)]]]];
    }

    /**
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getOperandTypeComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        StatementsAnalyzer $source,
        ?Codebase $codebase,
    ): array {
        if (!$codebase || !self::isStrictComparison($conditional)) {
            return [];
        }

        $left_type = $source->node_data->getType($conditional->left);
        $right_type = $source->node_data->getType($conditional->right);

        if (!$left_type || !$right_type) {
            return [];
        }

        [$left_type, $right_type] = [
            ArrayAnalyzer::addHiddenIntKeyComparedWith($left_type, $right_type),
            ArrayAnalyzer::addHiddenIntKeyComparedWith($right_type, $left_type),
        ];

        $is_identical = $conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical;

        if (!UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $left_type, $right_type)) {
            if ($is_identical) {
                IssueBuffer::maybeAdd(
                    new TypeDoesNotContainType(
                        $left_type->getId() . ' cannot be identical to ' . $right_type->getId(),
                        new CodeLocation($source, $conditional),
                        $left_type->getId() . ' ' . $right_type->getId(),
                    ),
                    $source->getSuppressedIssues(),
                );
            }

            return [];
        }

        $left_id = ExpressionIdentifier::getExtendedVarId($conditional->left, $this_class_name, $source);
        $right_id = ExpressionIdentifier::getExtendedVarId($conditional->right, $this_class_name, $source);

        if ($left_id === null && $right_id === null) {
            return [];
        }

        // where they are identical, both sides have the intersection of both
        $intersection_type = Type::intersectUnionTypes($left_type, $right_type, $codebase, false, false);

        if ($intersection_type === null) {
            return [];
        }

        $if_types = [];

        foreach ([
            [$left_id, $left_type, $right_id, $conditional->right, $right_type],
            [$right_id, $right_type, $left_id, $conditional->left, $left_type],
        ] as [$var_id, $type, $other_id, $other_expr, $other_type]) {
            if ($var_id === null || $type->getId() === $intersection_type->getId()) {
                continue;
            }

            $comparand = $other_id ?? ExpressionIdentifier::getPositionId($other_expr);

            if ($is_identical) {
                $if_types[$var_id] = [self::getIdenticalAssertions(
                    $intersection_type,
                    $comparand,
                    $other_id === null && !self::hasSingleValue($other_type),
                )];
            } else {
                $if_types[$var_id] = array_map(
                    static fn(Atomic $atomic): array => [new IsNotIdentical($atomic, $comparand, true)],
                    array_values($intersection_type->getAtomicTypes()),
                );
            }
        }

        return $if_types !== [] ? [$if_types] : [];
    }

    /**
     * @psalm-pure
     */
    private static function isStrictComparison(PhpParser\Node\Expr\BinaryOp $conditional): bool
    {
        return $conditional instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $conditional instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical;
    }

    /**
     * @psalm-pure
     */
    private static function isLiteralClassStringUnion(Union $type): bool
    {
        return !$type->isUnionEmpty() && array_all(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof TLiteralClassString,
        );
    }

    /**
     * @psalm-pure
     */
    private static function withPolarity(Assertion $assertion, bool $negated): Assertion
    {
        return $negated ? $assertion->getNegation() : $assertion;
    }

    /**
     * Whether `==` gives the result of `===` for any two values of the types: two ints, two floats, or a non-numeric
     * string literal and a string (two numeric strings are compared as numbers: `"1" == "01"`), null or, as of PHP 8,
     * an int (before, the string is cast to an int: `0 == "a"`)
     *
     * @psalm-pure
     */
    public static function isLooseComparisonStrict(Union $a, Union $b, int $analysis_php_version_id): bool
    {
        return ($a->isInt(true) && $b->isInt(true))
            || ($a->isFloat() && $b->isFloat())
            || self::isNeverJuggledToLiteral($a, $b, $analysis_php_version_id)
            || self::isNeverJuggledToLiteral($b, $a, $analysis_php_version_id);
    }

    /**
     * @psalm-pure
     */
    private static function isNeverJuggledToLiteral(Union $type, Union $literal, int $analysis_php_version_id): bool
    {
        if (!$literal->isSingleStringLiteral()) {
            return false;
        }

        $value = $literal->getSingleStringLiteral()->value;

        if (is_numeric($value)) {
            return false;
        }

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                if (!self::isNeverJuggledToLiteral($atomic_type->as, $literal, $analysis_php_version_id)) {
                    return false;
                }
            } elseif (!$atomic_type instanceof TString
                && !($atomic_type instanceof TNull && $value !== '')
                && !(($atomic_type instanceof TInt || $atomic_type instanceof TArrayKey)
                    && $analysis_php_version_id >= 8_00_00)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param self::ASSIGNMENT_TO_RIGHT|self::ASSIGNMENT_TO_LEFT|int $position
     * @return array{PhpParser\Node\Expr, PhpParser\Node\Expr} the operand on the other side of the one found at
     *     the position, then that one
     * @psalm-capabilities read-props
     */
    private static function getOperands(PhpParser\Node\Expr\BinaryOp $conditional, int $position): array
    {
        if ($position === self::ASSIGNMENT_TO_RIGHT) {
            return [$conditional->left, $conditional->right];
        }

        if ($position === self::ASSIGNMENT_TO_LEFT) {
            return [$conditional->right, $conditional->left];
        }

        throw new UnexpectedValueException('Bad operand position');
    }

    /**
     * Reports the comparison of an operand with a value it can never be: impossible for `===`, redundant for `!==`
     */
    private static function reportNeverIdenticalValue(
        StatementsAnalyzer $source,
        Codebase $codebase,
        PhpParser\Node\Expr\BinaryOp $conditional,
        Union $var_type,
        Union $value_type,
        string $value_name,
        bool $negated,
    ): void {
        if (UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $value_type, $var_type)) {
            return;
        }

        // a possibly undefined variable read in isset mode (`$a?->b ?? 1`) is null, as the reconciler takes it
        if ($var_type->possibly_undefined && !$var_type->possibly_undefined_from_try && $value_type->isNull()) {
            return;
        }

        $code_location = new CodeLocation($source, $conditional);
        // the key of the issue the reconciler reports for the same comparison, so that only one is shown
        $dupe_key = !$negated && !$var_type->from_docblock && $value_type->isNull()
            ? $var_type->getId()
            : $var_type->getId() . ' ' . $value_type->getId();

        if ($negated) {
            $from_docblock = $var_type->from_docblock;
            $message = ($from_docblock ? 'Docblock-defined type ' : '')
                . $var_type->getId() . ' can never be ' . $value_name;
        } else {
            $from_docblock = self::isComparisonGivenByDocblock($var_type, $value_type);
            $message = $var_type->getId() . ' does not contain ' . $value_name;
        }

        $issue = !$negated && !$from_docblock && $value_type->isNull()
            ? new TypeDoesNotContainNull($message, $code_location, $dupe_key)
            : ConditionIssueFactory::create($negated, $from_docblock, $message, $code_location, $dupe_key);

        IssueBuffer::maybeAdd($issue, $source->getSuppressedIssues());
    }

    /**
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    public static function processFunctionCall(
        PhpParser\Node\Expr\FuncCall $expr,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase = null,
        bool $negate = false,
    ): array {
        $function_id = self::getCalledFunctionId($expr, $source);

        // the arguments of a builtin by the offset of their parameter, for the checks below that read them by
        // position; the custom assertions of the call stay on $expr
        $args = $function_id !== null
            ? ArgumentsAnalyzer::getCallMapArgs($function_id, $expr->getArgs())
            : $expr->getArgs();

        $first_arg = $args[0] ?? null;

        // an unpacked argument is the array of the arguments, not the first of them
        if ($first_arg !== null && $first_arg->unpack) {
            $first_arg = null;
        }

        $first_var_name = $first_arg !== null
            ? ExpressionIdentifier::getExtendedVarId(
                self::withoutErrorSuppress($first_arg->value),
                $this_class_name,
                $source,
            )
            : null;

        $if_types = [];

        $first_var_type = $first_arg !== null
            && $source instanceof StatementsAnalyzer
            ? $source->node_data->getType($first_arg->value)
            : null;

        if ($tmp_if_types = self::handleIsTypeCheck(
            $codebase,
            $source,
            $function_id,
            $first_var_name,
            $first_var_type,
            $expr,
            $negate,
            $first_arg !== null
                ? self::getNullCoalescedOrNullsafeVarId($first_arg->value, $this_class_name, $source)
                : null,
            $first_arg?->value,
            $this_class_name,
        )) {
            $if_types = $tmp_if_types;
        } elseif (($function_id === 'is_a' || $function_id === 'is_subclass_of')
            && $source instanceof StatementsAnalyzer
        ) {
            return self::getIsaAssertions($args, $function_id, $source, $this_class_name, $first_var_name);
        } elseif ($function_id === 'is_callable') {
            if ($first_var_name) {
                $if_types[$first_var_name] = [[new IsType(new TCallable())]];
            } elseif ($first_arg !== null
                && $first_arg->value instanceof PhpParser\Node\Expr\Array_
                && isset($first_arg->value->items[0], $first_arg->value->items[1])
                && $first_arg->value->items[1]->value instanceof PhpParser\Node\Scalar\String_
            ) {
                $first_var_name_in_array_argument = ExpressionIdentifier::getExtendedVarId(
                    $first_arg->value->items[0]->value,
                    $this_class_name,
                    $source,
                );
                if ($first_var_name_in_array_argument) {
                    $if_types[$first_var_name_in_array_argument] = [
                        [new HasMethod($first_arg->value->items[1]->value->value, true)],
                    ];
                }
            }
        } elseif ($function_id === 'class_exists') {
            if ($first_var_name) {
                $class_string_type = new TClassString('object', null, self::isLoadedExistsCheck($args));
                $if_types[$first_var_name] = [[new IsType($class_string_type)]];
            }
        } elseif ($function_id === 'trait_exists') {
            if ($first_var_name) {
                $trait_string_type = new TTraitString(is_loaded: self::isLoadedExistsCheck($args));
                $if_types[$first_var_name] = [[new IsType($trait_string_type)]];
            }
        } elseif ($function_id === 'enum_exists') {
            if ($first_var_name) {
                $class_string = new TClassString('object', null, false, false, true);
                $if_types[$first_var_name] = [[new IsType($class_string)]];
            }
        } elseif ($function_id === 'interface_exists') {
            if ($first_var_name) {
                $class_string = new TClassString('object', null, false, true, false);
                $if_types[$first_var_name] = [[new IsType($class_string)]];
            }
        } elseif ($function_id === 'function_exists') {
            if ($first_var_name) {
                $if_types[$first_var_name] = [[new IsType(new TCallableString())]];
            }
        } elseif (in_array($function_id, ['extension_loaded', 'version_compare'], true)) {
            // see getGuardAssertions()
        } elseif ($function_id === 'method_exists'
            && isset($args[1])
            && $args[1]->value instanceof PhpParser\Node\Scalar\String_
        ) {
            if ($first_var_name) {
                $if_types[$first_var_name] = [[new HasMethod($args[1]->value->value)]];
            }
        } elseif ($function_id === 'property_exists'
            && isset($args[1])
            && $first_arg !== null
            && $first_var_type?->isObjectType()
            && $source instanceof StatementsAnalyzer
        ) {
            $property_var_id = self::getUndeclaredPropertyId(
                new VirtualPropertyFetch($first_arg->value, $args[1]->value),
                $this_class_name,
                $source,
            );

            // says nothing about the type of the property, only that the object has it
            if ($property_var_id !== null) {
                $if_types[ExpressionIdentifier::getFoundPropertyId($property_var_id)] = [[new Any()]];
            }
        } elseif ($function_id === 'in_array'
            && $source instanceof StatementsAnalyzer
        ) {
            return self::getInarrayAssertions(
                $expr,
                $source,
                $this_class_name,
            );
        } elseif ($function_id === 'array_key_exists' || $function_id === 'key_exists') {
            return self::getArrayKeyExistsAssertions(
                $expr,
                $args,
                $first_var_type,
                $first_var_name,
                $source,
                $this_class_name,
                $codebase && $codebase->literal_array_key_check,
            );
        } elseif ($function_id === 'count' || $function_id === 'sizeof') {
            if ($first_var_name) {
                $if_types[$first_var_name] = [[new NonEmptyCountable(true)]];
            }
        } elseif ($function_id === 'defined'
            && $first_arg !== null
            && $first_arg->value instanceof PhpParser\Node\Scalar\String_
        ) {
            // says nothing about the type of the constant, but puts it into the clause, so that
            // `!defined('X') || !is_string(X)` narrows X where it is false
            if (ConstFetchAnalyzer::isConstVarId($first_arg->value->value)) {
                $if_types[$first_arg->value->value] = [[new Any()]];
            }
        } elseif ($source instanceof StatementsAnalyzer
            && in_array($function_id, ['preg_match', 'filter_var', 'strpbrk'], true)
            && isset($expr->getArgs()[1])
        ) {
            return self::getCharacterCheckAssertions($expr, $function_id, $source, $this_class_name);
        } elseif ($source instanceof StatementsAnalyzer
            && $function_id === 'str_starts_with'
            && isset($expr->getArgs()[1])
        ) {
            return [
                ...self::processCustomAssertion($expr, $this_class_name, $source),
                ...self::getUrlStartAssertions($args, $source, $this_class_name),
                ...CanonicalPaths::getAssertions($source, $expr->getArgs(), false),
            ];
        } else {
            return self::processCustomAssertion($expr, $this_class_name, $source);
        }

        $if_types += self::getGuardAssertions($args, $function_id, $source, $codebase, $first_var_type);

        return $if_types !== [] ? [$if_types] : [];
    }

    /**
     * The id of a property that property_exists() checks, if a class the object can be of doesn't declare
     * it: a declared property needs no check to be there, and what is known about it is what its class says
     */
    private static function getUndeclaredPropertyId(
        PhpParser\Node\Expr\PropertyFetch $stmt,
        ?string $this_class_name,
        StatementsAnalyzer $source,
    ): ?string {
        $object_type = $source->node_data->getType($stmt->var);

        if ($object_type === null) {
            return null;
        }

        if ($stmt->name instanceof PhpParser\Node\Identifier) {
            $names = [$stmt->name->name];
        } else {
            $name_type = $source->node_data->getType($stmt->name);
            $names = $name_type !== null ? ExpressionIdentifier::getLiteralPropertyNames($name_type) : [];
        }

        if ($names === []) {
            return null;
        }

        $codebase = $source->getCodebase();
        $is_declared = true;

        foreach ($object_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject
                || $atomic_type->extra_types
                || !$codebase->classExists($atomic_type->value)
            ) {
                $is_declared = false;
                break;
            }

            $storage = $codebase->classlike_storage_provider->get($atomic_type->value);

            foreach ($names as $name) {
                $is_declared = $is_declared && isset($storage->declaring_property_ids[$name]);
            }
        }

        return $is_declared ? null : ExpressionIdentifier::getExtendedVarId($stmt, $this_class_name, $source);
    }

    /**
     * Whether the call is a `function_exists()`, `class_exists()`, `interface_exists()`, `enum_exists()` or
     * `method_exists()` check: where it holds the symbol's extension is loaded and its PHP version reached, but where
     * it fails the symbol may only be disabled, missing from that version of the extension or not polyfilled
     */
    public static function isSymbolExistsCheck(PhpParser\Node\Expr\FuncCall $expr, FileSource $source): bool
    {
        return in_array(
            self::getCalledFunctionId($expr, $source),
            ['function_exists', 'class_exists', 'interface_exists', 'enum_exists', 'method_exists'],
            true,
        );
    }

    /**
     * The assertions on the pseudo-variables of a check of a native symbol, an extension or a PHP version
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array<string, non-empty-list<non-empty-list<Assertion>>>
     */
    private static function getGuardAssertions(
        array $args,
        ?string $function_id,
        FileSource $source,
        ?Codebase $codebase,
        ?Union $first_var_type,
    ): array {
        if (!in_array($function_id, self::GUARD_FUNCTIONS, true)) {
            return [];
        }

        if ($function_id === 'version_compare') {
            return self::getPhpVersionAssertions($args, $source);
        }

        $if_types = [];

        $native_symbol_guard = self::getNativeSymbolGuardAssertion(
            $args,
            $function_id,
            $source,
            $codebase,
            $first_var_type,
        );
        if ($native_symbol_guard !== null) {
            $if_types[Context::PHP_SYMBOL_GUARD_VAR_ID] = [[$native_symbol_guard]];

            if ($function_id === 'defined'
                && isset($args[0])
                && $args[0]->value instanceof PhpParser\Node\Scalar\String_
            ) {
                $if_types[Context::PHP_CONSTANT_VAR_ID_PREFIX . ltrim($args[0]->value->value, '\\')]
                    = [[new IsType(new TTrue())]];
            }
        }

        $config = $codebase->config ?? Config::getInstance();
        $lowest_php_version_id = $config->getLowestComposerPhpVersionIdOf($source->getFilePath());
        $checked_extensions = self::getCheckedExtensions($args, $function_id, $lowest_php_version_id);
        foreach ($checked_extensions as $checked_extension) {
            $if_types[Context::getExtensionVarId($checked_extension)] = [[new IsType(new TTrue())]];
        }

        return $if_types;
    }

    /**
     * The extension an `extension_loaded()` call checks, or the extensions of the builtin function or class a
     * `function_exists()`, `class_exists()`, `interface_exists()` or `enum_exists()` call checks
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return list<string>
     */
    private static function getCheckedExtensions(
        array $args,
        ?string $function_id,
        ?int $lowest_php_version_id,
    ): array {
        $first_arg = $args[0] ?? null;
        if ($first_arg === null) {
            return [];
        }

        if ($function_id === 'extension_loaded') {
            return $first_arg->value instanceof PhpParser\Node\Scalar\String_ ? [$first_arg->value->value] : [];
        }

        if ($function_id === 'function_exists') {
            return $first_arg->value instanceof PhpParser\Node\Scalar\String_
                ? array_keys(InternalCallMapHandler::getExtensions(
                    $first_arg->value->value,
                    false,
                    $lowest_php_version_id,
                ))
                : [];
        }

        if (in_array($function_id, ['class_exists', 'interface_exists', 'enum_exists'], true)) {
            $class = self::getLiteralClassName($first_arg->value);

            return $class !== null
                ? array_keys(InternalCallMapHandler::getExtensions($class, true, $lowest_php_version_id))
                : [];
        }

        // `defined('Class::CONST')` holds only where the class and its constant exist
        if ($function_id === 'defined' && $first_arg->value instanceof PhpParser\Node\Scalar\String_) {
            $class = strstr($first_arg->value->value, '::', true);

            return $class !== false && $class !== ''
                ? array_keys(InternalCallMapHandler::getExtensions(
                    ltrim($class, '\\'),
                    true,
                    $lowest_php_version_id,
                ))
                : [];
        }

        return [];
    }

    /**
     * A `function_exists()`, `class_exists()`, `interface_exists()`, `enum_exists()` or
     * `method_exists()` or `defined()` check of a native symbol newer than the analysed PHP version: where it
     * holds, PHP_VERSION_ID is at least the version that introduced the symbol, so the symbol
     * can be used there (see Codebase::getGuardedPhpVersionId()).
     *
     * @param array<int, PhpParser\Node\Arg> $args
     */
    private static function getNativeSymbolGuardAssertion(
        array $args,
        ?string $function_id,
        FileSource $source,
        ?Codebase $codebase,
        ?Union $first_var_type,
    ): ?Assertion {
        if (!$codebase || !$source instanceof StatementsAnalyzer) {
            return null;
        }
        $since_php_version_id = null;

        if ($function_id === 'function_exists') {
            $guarded_function_name = isset($args[0]) && $args[0]->value instanceof PhpParser\Node\Scalar\String_
                ? ltrim($args[0]->value->value, '\\')
                : '';

            if ($guarded_function_name !== '') {
                $guarded_function_id = strtolower($guarded_function_name);

                if ($codebase->functions->functionExists($source, $guarded_function_id)) {
                    $guarded_function_storage = $codebase->functions->findStorage($source, $guarded_function_id);

                    if ($guarded_function_storage !== null) {
                        $since_php_version_id = $guarded_function_storage->since_php_version_id
                            ?? InternalCallMapHandler::getIntroducingPhpVersionId($guarded_function_id);
                    }
                }
            }
        } elseif (in_array($function_id, ['class_exists', 'interface_exists', 'enum_exists'], true)) {
            $guarded_class = isset($args[0]) ? self::getLiteralClassName($args[0]->value) : null;

            if ($guarded_class !== null && $codebase->classlike_storage_provider->has($guarded_class)) {
                $class_storage = $codebase->classlike_storage_provider->get($guarded_class);

                if (!$class_storage->user_defined && !$codebase->isClassLikePolyfilled($class_storage->name)) {
                    $since_php_version_id = $class_storage->since_php_version_id;
                }
            }
        } elseif ($function_id === 'defined'
            && isset($args[0])
            && $args[0]->value instanceof PhpParser\Node\Scalar\String_
        ) {
            $guarded_const_name = ltrim($args[0]->value->value, '\\');

            $since_php_version_id = ConstFetchAnalyzer::getIntroducingPhpVersionId($codebase, $guarded_const_name);

            // last: it goes through all the scanned files
            if ($since_php_version_id !== null
                && ConstFetchAnalyzer::isDeclaredInCode($codebase, $guarded_const_name)
            ) {
                $since_php_version_id = null;
            }
        } elseif ($function_id === 'method_exists'
            && isset($args[0], $args[1])
            && $args[1]->value instanceof PhpParser\Node\Scalar\String_
        ) {
            $guarded_classes = [];
            if (($guarded_class = self::getLiteralClassName($args[0]->value)) !== null) {
                $guarded_classes[] = $guarded_class;
            } elseif ($first_var_type !== null) {
                foreach ($first_var_type->getAtomicTypes() as $atomic) {
                    if ($atomic instanceof TNamedObject) {
                        $guarded_classes[] = $atomic->value;
                    }
                }
            }

            foreach ($guarded_classes as $guarded_class) {
                $method_id = new MethodIdentifier($guarded_class, strtolower($args[1]->value->value));

                if ($codebase->classlike_storage_provider->has($guarded_class)
                    && $codebase->methods->methodExists($codebase, $method_id)
                ) {
                    $since_php_version_id = MethodAnalyzer::getMethodSincePhpVersionId($codebase, $method_id);
                    break;
                }
            }
        }

        return $since_php_version_id !== null && $since_php_version_id > $codebase->analysis_php_version_id
            ? new IsGreaterThanOrEqualTo($since_php_version_id)
            : null;
    }

    /**
     * For a `bool` operand `=== true` and `!== false` are plain truthiness, which is what the clauses
     * of an assignment like `$c = $a && $b` are expressed in.
     *
     * @psalm-capabilities read-props
     */
    private static function isBoolVariable(PhpParser\Node\Expr $expr, FileSource $source): bool
    {
        if (!$source instanceof StatementsAnalyzer || !($type = $source->node_data->getType($expr))) {
            return false;
        }

        return $type->isBool() && !$type->isTrue() && !$type->isFalse() && !$type->possibly_undefined;
    }

    /**
     * The class named by a string literal or a `Foo::class` constant.
     *
     * @psalm-capabilities read-props
     */
    public static function getLiteralClassName(PhpParser\Node\Expr $expr): ?string
    {
        if ($expr instanceof PhpParser\Node\Scalar\String_) {
            $class = ltrim($expr->value, '\\');

            return $class !== '' ? $class : null;
        }

        if ($expr instanceof PhpParser\Node\Expr\ClassConstFetch
            && $expr->class instanceof PhpParser\Node\Name
            && $expr->name instanceof PhpParser\Node\Identifier
            && strtolower($expr->name->name) === 'class'
        ) {
            $class = (string) $expr->class->getAttribute('resolvedName');

            return $class !== '' ? $class : null;
        }

        return null;
    }

    /**
     * Reports a type check (`is_*()`, `instanceof`) of an expression without an id that always or never holds, as the
     * reconciler does for a variable
     */
    private static function processIrreconcilableTypeCheck(
        Union $first_var_type,
        IsType $assertion,
        PhpParser\Node\Expr $expr,
        StatementsAnalyzer $source,
        Codebase $codebase,
        bool $negate,
    ): void {
        // the value of a void call is null, and a never call has none
        if ($first_var_type->hasMixed() || $first_var_type->hasType('void') || $first_var_type->isNever()) {
            return;
        }

        $expected_type = new Union([$assertion->type]);

        // an int from a calculation may have overflowed to a float, as the reconciler takes it for a variable
        $compared_type = $first_var_type->from_calculation && $first_var_type->hasInt()
            ? $first_var_type->getBuilder()->addType(new Atomic\TFloat())->freeze()
            : $first_var_type;

        $compared_type = ArrayAnalyzer::addHiddenIntKey($compared_type);

        $comparison_result = new TypeComparisonResult();

        // an int is not a float for is_float(), and a Stringable object is not a string/scalar
        if (UnionTypeComparator::isContainedBy(
            $codebase,
            $compared_type,
            $expected_type,
            false,
            false,
            $comparison_result,
            false,
            false,
        ) && !$comparison_result->to_string_cast) {
            $always_holds = true;
        } elseif ((!$assertion->type instanceof TNamedObject
                || $codebase->classOrInterfaceOrEnumExists($assertion->type->value))
            // instanceof only checks the class, not the type arguments
            && !UnionTypeComparator::canExpressionTypesBeIdentical(
                $codebase,
                $expected_type,
                self::withoutTypeArguments($compared_type),
            )
        ) {
            $always_holds = false;
        } else {
            return;
        }

        $type_id = $first_var_type->getId();
        $expected_id = $expected_type->getId();
        $code_location = new CodeLocation($source, $expr);
        $dupe_key = $type_id . ' ' . $expected_id;

        $redundant = $always_holds !== $negate;
        $from_docblock = self::isComparisonGivenByDocblock($first_var_type, $expected_type);

        if ($redundant) {
            $message = $type_id . ($always_holds ? ' always contains ' : ' can never contain ') . $expected_id;
        } else {
            $message = ($always_holds ? '!' : '') . $type_id . ' does not contain ' . $expected_id;
        }

        IssueBuffer::maybeAdd(
            ConditionIssueFactory::create(
                $redundant,
                $from_docblock,
                ($from_docblock ? 'Docblock type ' : '') . $message,
                $code_location,
                $dupe_key,
            ),
            $source->getSuppressedIssues(),
        );
    }

    /**
     * Whether the expression is a call of a function-like with `@psalm-assert-if-true` or `@psalm-assert-if-false`
     *
     * @psalm-capabilities read-props
     */
    private static function hasConditionalAssertions(PhpParser\Node\Expr $expr, FileSource $source): bool
    {
        return ($expr instanceof PhpParser\Node\Expr\FuncCall
                || $expr instanceof PhpParser\Node\Expr\MethodCall
                || $expr instanceof PhpParser\Node\Expr\StaticCall)
            && !$expr->isFirstClassCallable()
            && $source instanceof StatementsAnalyzer
            && ($source->node_data->getIfTrueAssertions($expr) !== null
                || $source->node_data->getIfFalseAssertions($expr) !== null);
    }

    /**
     * The assertions a call declares for where it returns true or false, as recorded on its node
     *
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    public static function getCustomAssertions(
        PhpParser\Node\Expr\NullsafeMethodCall $expr,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        return self::processCustomAssertion($expr, $this_class_name, $source);
    }

    /**
     * What a destructuring a condition assigns says of the variables when it is truthy. A null or false value, which
     * gives each variable null, is not truthy, so a variable whose item each array the value may be surely has, and
     * not as null, is then not null.
     *
     * @param PhpParser\Node\Expr\List_|PhpParser\Node\Expr\Array_ $target
     * @return array<string, non-empty-list<non-empty-list<Assertion>>>
     */
    private static function getDestructuringAssertions(
        PhpParser\Node\Expr $target,
        Union $value_type,
        ?string $this_class_name,
        StatementsAnalyzer $source,
    ): array {
        $array_types = [];
        $may_be_null = false;

        foreach ($value_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNull || $atomic_type instanceof TFalse) {
                $may_be_null = true;
            } elseif ($atomic_type instanceof TKeyedArray) {
                $array_types[] = $atomic_type;
            } else {
                return [];
            }
        }

        if (!$may_be_null || !$array_types) {
            return [];
        }

        $if_types = [];

        foreach ($target->items as $offset => $item) {
            if ($item === null
                || ($offset_value = AssignmentAnalyzer::getDestructuredOffsetValue($source, $item, $offset))
                    === null
                || ($var_id = ExpressionIdentifier::getExtendedVarId($item->value, $this_class_name, $source)) === null
            ) {
                continue;
            }

            foreach ($array_types as $array_type) {
                $item_type = $array_type->properties[$offset_value] ?? null;

                if ($item_type === null
                    || $item_type->possibly_undefined
                    || $item_type->isNullable()
                    || $item_type->hasMixed()
                ) {
                    continue 2;
                }
            }

            $if_types[$var_id] = [[new IsNotType(new TNull())]];
        }

        return $if_types;
    }

    /**
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function processCustomAssertion(
        PhpParser\Node\Expr\CallLike $expr,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        if (!$source instanceof StatementsAnalyzer) {
            return [];
        }

        $if_true_assertions = $source->node_data->getIfTrueAssertions($expr);
        $if_false_assertions = $source->node_data->getIfFalseAssertions($expr);

        if ($if_true_assertions === null && $if_false_assertions === null) {
            return [];
        }

        return [
            ...self::getTypesOfRules($expr, $if_true_assertions ?? [], $this_class_name, $source),
            ...(self::isIfFalseNegatable($expr, $source)
                ? self::getTypesOfRules($expr, $if_false_assertions ?? [], $this_class_name, $source, true)
                : []),
        ];
    }

    /**
     * Whether a call not returning false says something of one variable: it says only that not all of its
     * `@psalm-assert-if-false` tags hold, on any receiver, so there has to be one tag, which every receiver makes
     *
     * @psalm-capabilities read-props
     */
    private static function isIfFalseNegatable(PhpParser\Node\Expr\CallLike $expr, StatementsAnalyzer $source): bool
    {
        return count($source->node_data->getIfFalseAssertions($expr) ?? []) === 1
            && $source->node_data->getAssertionsOfSomeTargets($expr)[1] === [];
    }

    /**
     * What a call with `@psalm-assert-if-false` assertions, or with targets that assert different things, says where
     * it returns true and where it returns false, each as its tags assert it; for each side whether it fails as a
     * whole where the call has the other result (see failsAsAWhole()); and for each side what only some targets
     * assert: null for another call
     *
     * @return array{
     *     list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>,
     *     list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>,
     *     bool,
     *     bool,
     *     list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>,
     *     list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     * }|null
     */
    public static function getConditionalCallAssertions(
        PhpParser\Node\Expr\CallLike $expr,
        ?string $this_class_name,
        FileSource $source,
    ): ?array {
        if (!$source instanceof StatementsAnalyzer) {
            return null;
        }

        $if_true_assertions = $source->node_data->getIfTrueAssertions($expr) ?? [];
        $if_false_assertions = $source->node_data->getIfFalseAssertions($expr) ?? [];
        [$some_if_true_assertions, $some_if_false_assertions] = $source->node_data->getAssertionsOfSomeTargets($expr);

        if ($if_false_assertions === []
            && $some_if_true_assertions === []
            && $some_if_false_assertions === []
            && !array_any(
                $if_true_assertions,
                static fn(Possibilities $possibilities): bool => self::isOfTaints($possibilities->rule),
            )
        ) {
            return null;
        }

        $if_true_types = self::getTypesOfRules($expr, $if_true_assertions, $this_class_name, $source);
        $if_false_types = self::getTypesOfRules($expr, $if_false_assertions, $this_class_name, $source);

        return [
            $if_true_types,
            $if_false_types,
            self::failsAsAWhole($expr, $if_true_assertions, $some_if_true_assertions, $this_class_name, $source),
            self::failsAsAWhole($expr, $if_false_assertions, $some_if_false_assertions, $this_class_name, $source),
            self::getTypesOfRules($expr, $some_if_true_assertions, $this_class_name, $source),
            self::getTypesOfRules($expr, $some_if_false_assertions, $this_class_name, $source),
        ];
    }

    /**
     * Whether the type assertions of a side of a call fail as a whole where the call has the other result: each of
     * them asserts something at the call, and all targets make it. Those of taints don't count, as their negation
     * says nothing.
     *
     * @param array<int, Possibilities> $assertions
     * @param list<Possibilities> $assertions_of_some_targets
     */
    private static function failsAsAWhole(
        PhpParser\Node\Expr\CallLike $expr,
        array $assertions,
        array $assertions_of_some_targets,
        ?string $this_class_name,
        StatementsAnalyzer $source,
    ): bool {
        $is_of_types = static fn(Possibilities $possibilities): bool => !self::isOfTaints($possibilities->rule);
        $type_assertions = array_filter($assertions, $is_of_types);

        return !array_any($assertions_of_some_targets, $is_of_types)
            && count(self::getTypesOfRules($expr, $type_assertions, $this_class_name, $source))
                === count($type_assertions);
    }

    /**
     * Whether the assertions only say which taints the value can't carry (see MatchesPattern), as those of
     * `@psalm-assert-untainted-if-true`
     *
     * @param array<array-key, Assertion> $assertions
     * @psalm-pure
     */
    public static function isOfTaints(array $assertions): bool
    {
        return array_all($assertions, static fn(Assertion $assertion): bool => $assertion instanceof MatchesPattern);
    }

    /**
     * What the `@psalm-assert-if-true` or `@psalm-assert-if-false` assertions of a call say, or with $negate their
     * negation
     *
     * @param array<int, Possibilities> $assertions
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getTypesOfRules(
        PhpParser\Node\Expr\CallLike $expr,
        array $assertions,
        ?string $this_class_name,
        StatementsAnalyzer $source,
        bool $negate = false,
    ): array {
        $anded_types = [];

        foreach ($assertions as $assertion) {
            $var_id = self::getAssertedVarId($expr, $assertion->var_id, $this_class_name, $source);

            if ($var_id === null) {
                continue;
            }

            $rules = self::expandTypesOfRules($assertion, $source->getCodebase())->rule;

            if ($rules === []) {
                continue;
            }

            if (!$negate && $expr instanceof PhpParser\Node\Expr\FuncCall && is_int($assertion->var_id)) {
                $rules = self::withContainedNeedle($rules, $expr, $this_class_name, $source);
            }

            // the variable satisfies at least one of the rules, or with $negate none of them
            $alternatives = $negate ? self::getNegatedRules($rules) : [$rules];

            if ($alternatives !== []) {
                $anded_types[] = [$var_id => $alternatives];
            }
        }

        return $anded_types;
    }

    /**
     * The negation of each of the rules that have one
     *
     * @param list<Assertion> $rules
     * @return list<non-empty-list<Assertion>>
     * @psalm-pure
     */
    private static function getNegatedRules(array $rules): array
    {
        $negated_rules = [];

        foreach ($rules as $rule) {
            $negation = $rule->getNegation();

            if (!$negation instanceof Any) {
                $negated_rules[] = [$negation];
            }
        }

        return $negated_rules;
    }

    /**
     * The id at the call of what an `@psalm-assert-if-*` is about, or null if it has none, after reporting it if the
     * docblock is at fault
     */
    private static function getAssertedVarId(
        PhpParser\Node\Expr\CallLike $expr,
        int|string $assertion_var_id,
        ?string $this_class_name,
        StatementsAnalyzer $source,
    ): ?string {
        $args = $expr->getArgs();

        if (is_int($assertion_var_id)) {
            return isset($args[$assertion_var_id])
                ? ExpressionIdentifier::getExtendedVarId($args[$assertion_var_id]->value, $this_class_name, $source)
                : null;
        }

        if ($assertion_var_id === '$this' && !$expr instanceof PhpParser\Node\Expr\FuncCall) {
            // a static call keeps its assertions on `$this` only when it is called on `$this`
            return $expr instanceof PhpParser\Node\Expr\MethodCall
                || $expr instanceof PhpParser\Node\Expr\NullsafeMethodCall
                ? ExpressionIdentifier::getExtendedVarId($expr->var, $this_class_name, $source)
                : '$this';
        }

        if ($assertion_var_id === Context::PHP_SAPI_VAR_ID) {
            return $assertion_var_id;
        }

        if (self::isArrayOffsetAssertionId($assertion_var_id)) {
            return self::getArrayOffsetVarId($assertion_var_id, $args, $this_class_name, $source);
        }

        $exploded_id = explode('->', $assertion_var_id);

        if (is_numeric($exploded_id[0]) && isset($exploded_id[1]) && !str_ends_with($assertion_var_id, '()')) {
            return self::getAssertedArgumentPropertyVarId(
                $expr,
                $args,
                $this_class_name,
                $source,
                $assertion_var_id,
            );
        }

        if (self::splitArgumentOffsetVarId($assertion_var_id) !== null) {
            return self::getArgumentOffsetVarId($assertion_var_id, $args, $this_class_name, $source);
        }

        if (!$expr instanceof PhpParser\Node\Expr\FuncCall) {
            return $assertion_var_id;
        }

        IssueBuffer::maybeAdd(
            new InvalidDocblock(
                $assertion_var_id === '$this'
                    ? 'Assertion of $this can be done only on method of a class'
                    : sprintf('Assertion of variable "%s" cannot be recognized', $assertion_var_id),
                new CodeLocation($source, $expr),
            ),
            $source->getSuppressedIssues(),
        );

        return null;
    }

    /**
     * What `str_contains($haystack, $needle)` or `strpos($haystack, $needle)` asserts of `$haystack`, with the needle
     * it contains
     *
     * @param non-empty-list<Assertion> $rules
     * @return non-empty-list<Assertion>
     */
    private static function withContainedNeedle(
        array $rules,
        PhpParser\Node\Expr\FuncCall $expr,
        ?string $this_class_name,
        StatementsAnalyzer $source,
    ): array {
        if (count($rules) !== 1 || !$rules[0] instanceof IsIdentical || $expr->isPartialFunctionApplication()) {
            return $rules;
        }

        $function_id = self::getCalledFunctionId($expr, $source);

        if ($function_id !== 'str_contains' && $function_id !== 'strpos') {
            return $rules;
        }

        $needle = ArgumentsAnalyzer::getCallMapArgs($function_id, $expr->getArgs())[1] ?? null;

        if ($needle === null || $needle->unpack) {
            return $rules;
        }

        $comparand = ExpressionIdentifier::getContainedComparand($needle->value, $this_class_name, $source);

        return $comparand !== null ? [new IsIdentical($rules[0]->type, $comparand)] : $rules;
    }

    /**
     * The id of the property of an argument that an `@psalm-assert-if-*` of `N->property` is about, or null, after
     * reporting why it can't be asserted if the docblock is at fault
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    public static function getAssertedArgumentPropertyVarId(
        PhpParser\NodeAbstract $expr,
        array $args,
        ?string $this_class_name,
        StatementsAnalyzer $source,
        string $assertion_id,
    ): ?string {
        $exploded_id = explode('->', $assertion_id);
        $var_id = $exploded_id[0];
        $property = $exploded_id[1] ?? null;

        if (!is_numeric($var_id) || $property === null) {
            IssueBuffer::maybeAdd(
                new InvalidDocblock(
                    'Variable '.$var_id.' is not an argument so cannot be asserted',
                    new CodeLocation($source, $expr),
                ),
                $source->getSuppressedIssues(),
            );

            return null;
        }

        // like an assertion on the argument itself, one on an argument that isn't passed or isn't a variable has
        // nothing to narrow
        if (!isset($args[(int) $var_id])) {
            return null;
        }

        $arg_value = $args[(int) $var_id]->value;

        $arg_var_id = ExpressionIdentifier::getExtendedVarId($arg_value, $this_class_name, $source);

        if (null === $arg_var_id) {
            return null;
        }

        if (count($exploded_id) === 2) {
            $failedMessage = self::isPropertyImmutableOnArgument(
                $property,
                $source->getNodeTypeProvider()->getType($arg_value),
                $source->getCodebase(),
                $arg_var_id,
                $this_class_name,
                $is_hidden,
            );

            // the docblock is right for the code that sees the property
            if ($is_hidden) {
                return null;
            }

            if (null !== $failedMessage) {
                IssueBuffer::maybeAdd(
                    new InvalidDocblock($failedMessage, new CodeLocation($source, $expr)),
                    $source->getSuppressedIssues(),
                );

                return null;
            }
        }

        return $arg_var_id . substr($assertion_id, strlen($var_id));
    }

    /**
     * The types of `@psalm-assert-if-true` and `-if-false` are expanded here, as those of `@psalm-assert` are (see
     * CallAnalyzer::applyAssertionsToContext()): a class constant, and the arguments of any type (a `*` holds the
     * bound of its template once expanded). A union they expand to is being of one of its types.
     */
    private static function expandTypesOfRules(Possibilities $assertion, Codebase $codebase): Possibilities
    {
        $rules = [];

        foreach ($assertion->rule as $rule) {
            $rule_type = $rule->getAtomicType();

            if ($rule_type === null) {
                $rules[] = $rule;
                continue;
            }

            $expanded = TypeExpander::expandAtomic($codebase, $rule_type, null, null, null);

            // see CallAnalyzer::getRulesAtCall()
            if (TypeExpander::isOfUnknownAlias($codebase, [$rule_type], new Union($expanded))) {
                $rules[] = new Any();
                continue;
            }

            if (count($expanded) === 1) {
                $rules[] = $rule->setAtomicType($expanded[0]);
            } elseif ($rule instanceof IsType) {
                foreach ($expanded as $expanded_atomic) {
                    $rules[] = $rule->setAtomicType($expanded_atomic);
                }
            } else {
                $rules[] = $rule;
            }
        }

        return new Possibilities($assertion->var_id, $rules);
    }

    /**
     * `0:context['key']` stands for `$context['key']` of the array passed as the parameter `$context` at position 0
     *
     * @return array{int, string, string}|null the parameter's position and name, and the rest of the id (`['key']`)
     * @psalm-pure
     */
    public static function splitArgumentOffsetVarId(string $var_id): ?array
    {
        if (preg_match('/^(\d+):(\w+)(\[.+)$/', $var_id, $matches) !== 1) {
            return null;
        }

        return [(int) $matches[1], $matches[2], $matches[3]];
    }

    /**
     * @param list<PhpParser\Node\Arg> $args
     */
    public static function getArgumentOffsetVarId(
        string $var_id,
        array $args,
        ?string $this_class_name,
        FileSource $source,
    ): ?string {
        $parts = self::splitArgumentOffsetVarId($var_id);

        if ($parts === null) {
            return null;
        }

        $arg = ArgumentsAnalyzer::getArgByPositionOrName($args, $parts[0], $parts[1]);

        if ($arg === null) {
            return null;
        }

        $arg_var_id = ExpressionIdentifier::getExtendedVarId($arg->value, $this_class_name, $source);

        return $arg_var_id === null ? null : $arg_var_id . $parts[2];
    }

    /**
     * @return list<Assertion>
     * @psalm-capabilities read-props
     */
    private static function getInstanceOfAssertions(
        PhpParser\Node\Expr\Instanceof_ $stmt,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        if ($stmt->class instanceof PhpParser\Node\Name) {
            // no object is an instance of `iterable` (a reserved word reported where it is analysed): the check
            // says nothing about the variable, instead of being resolved to the type iterable
            if (strtolower($stmt->class->toString()) === 'iterable') {
                return [];
            }

            if (!in_array(strtolower($stmt->class->toString()), ['self', 'static', 'parent'], true)) {
                $instanceof_class = ClassLikeAnalyzer::getFQCLNFromNameObject(
                    $stmt->class,
                    $source->getAliases(),
                );

                if ($source instanceof StatementsAnalyzer) {
                    $codebase = $source->getCodebase();
                    $instanceof_class = $codebase->classlikes->getUnAliasedName($instanceof_class);
                }

                return [new IsType(TNamedObject::createFromName($instanceof_class))];
            }

            if ($this_class_name !== null
                && (in_array(strtolower($stmt->class->toString()), ['self', 'static'], true))) {
                $is_static = $stmt->class->toString() === 'static';
                $named_object = new TNamedObject($this_class_name, $is_static);

                if ($is_static) {
                    return [new IsIdentical($named_object)];
                }

                return [new IsType($named_object)];
            }

            if (strtolower($stmt->class->toString()) === 'parent'
                && ($parent_class_name = self::getParentClassName($this_class_name, $source)) !== null
            ) {
                return [new IsType(new TNamedObject($parent_class_name))];
            }
        } elseif ($stmt->class instanceof PhpParser\Node\Expr\Variable && $stmt->class->name === 'this') {
            if ($this_class_name !== null) {
                $named_object = new TNamedObject($this_class_name, true);

                return [new IsIdentical($named_object)];
            }
        } elseif ($source instanceof StatementsAnalyzer) {
            $stmt_class_type = $source->node_data->getType($stmt->class);

            if ($stmt_class_type) {
                $literal_class_strings = [];
                $names_one_class = $stmt_class_type->isSingleAtomic();

                foreach ($stmt_class_type->getAtomicTypes() as $atomic_type) {
                    // instanceof throws for these
                    if ($atomic_type instanceof TNull || $atomic_type instanceof TFalse) {
                        continue;
                    }

                    // a class-string only bounds the class: the object may be of any subclass of it, so the
                    // check isn't redundant, and its negation tells nothing; the same for one class of several
                    if ($atomic_type instanceof TLiteralClassString) {
                        $named_object = new TNamedObject($atomic_type->value);
                        $literal_class_strings[] = $names_one_class
                            ? new IsType($named_object)
                            : new IsIdentical($named_object);
                    } elseif ($atomic_type instanceof TTemplateParamClass) {
                        $literal_class_strings[] = new IsIdentical(
                            $atomic_type->getTemplateParam(),
                        );
                    } elseif ($atomic_type instanceof TClassString && $atomic_type->as !== 'object') {
                        $literal_class_strings[] = new IsIdentical(
                            $atomic_type->as_type ?: new TNamedObject($atomic_type->as),
                        );
                    } elseif ($atomic_type instanceof TNamedObject) {
                        // the class of the object, or one of its subclasses
                        $literal_class_strings[] = new IsIdentical(new TNamedObject($atomic_type->value));
                    } else {
                        // any other class: an instance of it is an object
                        $literal_class_strings[] = new IsIdentical(new TObject());
                    }
                }

                return $literal_class_strings;
            }
        }

        return [];
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual|Greater|GreaterOrEqual|Smaller|SmallerOrEqual $conditional
     * @psalm-capabilities read-props
     */
    private static function hasNullVariable(
        PhpParser\Node\Expr\BinaryOp $conditional,
        FileSource $source,
    ): ?int {
        if ($conditional->right instanceof PhpParser\Node\Expr\ConstFetch
            && $conditional->right->name->toLowerString() === 'null'
        ) {
            return self::ASSIGNMENT_TO_RIGHT;
        }

        if ($conditional->left instanceof PhpParser\Node\Expr\ConstFetch
            && $conditional->left->name->toLowerString() === 'null'
        ) {
            return self::ASSIGNMENT_TO_LEFT;
        }

        if ($source instanceof StatementsAnalyzer
            && ($right_type = $source->node_data->getType($conditional->right))
            && $right_type->isNull()
        ) {
            return self::ASSIGNMENT_TO_RIGHT;
        }

        return null;
    }

    /**
     * Whether the expression is the literal `true` or `false` (either if `$value` is null)
     *
     * @psalm-mutation-free
     */
    public static function isBoolLiteral(PhpParser\Node\Expr $expr, ?bool $value = null): bool
    {
        if (!$expr instanceof PhpParser\Node\Expr\ConstFetch) {
            return false;
        }

        $name = $expr->name->toLowerString();

        return $value === null ? $name === 'true' || $name === 'false' : $name === ($value ? 'true' : 'false');
    }

    /**
     * Whether the expression is a constant whose value is known to be `true` (or `false`)
     *
     * @psalm-pure
     */
    private static function isBoolConstant(
        PhpParser\Node\Expr $expr,
        bool $value,
        NodeDataProvider $node_data,
    ): bool {
        if (!$expr instanceof PhpParser\Node\Expr\ConstFetch
            && !$expr instanceof PhpParser\Node\Expr\ClassConstFetch
        ) {
            return false;
        }

        $type = $node_data->getType($expr);

        return $type !== null && ($value ? $type->isTrue() : $type->isFalse());
    }

    /**
     * The name of a constant as written, for messages
     *
     * @psalm-mutation-free
     */
    private static function getConstantName(PhpParser\Node\Expr $expr, bool $value): string
    {
        if ($expr instanceof PhpParser\Node\Expr\ConstFetch) {
            return $expr->name->toString();
        }

        if ($expr instanceof PhpParser\Node\Expr\ClassConstFetch
            && $expr->class instanceof PhpParser\Node\Name
            && $expr->name instanceof PhpParser\Node\Identifier
        ) {
            return $expr->class->toString() . '::' . $expr->name->name;
        }

        return $value ? 'true' : 'false';
    }

    /**
     * The position of `true` (or `false`) in the comparison: a literal on either side first, then a constant whose
     * value is known to be it, unless the comparison has a literal bool on its other side
     *
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @return self::ASSIGNMENT_TO_RIGHT|self::ASSIGNMENT_TO_LEFT|null
     * @psalm-capabilities read-props
     */
    private static function getBoolPosition(
        PhpParser\Node\Expr\BinaryOp $conditional,
        bool $value,
        ?NodeDataProvider $node_data,
    ): ?int {
        if (self::isBoolLiteral($conditional->right, $value)) {
            return self::ASSIGNMENT_TO_RIGHT;
        }

        if (self::isBoolLiteral($conditional->left, $value)) {
            return self::ASSIGNMENT_TO_LEFT;
        }

        if (!$node_data) {
            return null;
        }

        if (!self::isBoolLiteral($conditional->left) && self::isBoolConstant($conditional->right, $value, $node_data)) {
            return self::ASSIGNMENT_TO_RIGHT;
        }

        if (!self::isBoolLiteral($conditional->right) && self::isBoolConstant($conditional->left, $value, $node_data)) {
            return self::ASSIGNMENT_TO_LEFT;
        }

        return null;
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @return self::ASSIGNMENT_TO_RIGHT|self::ASSIGNMENT_TO_LEFT|null
     * @psalm-capabilities read-props
     */
    public static function hasFalseVariable(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?NodeDataProvider $node_data = null,
    ): ?int {
        return self::getBoolPosition($conditional, false, $node_data);
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @return self::ASSIGNMENT_TO_RIGHT|self::ASSIGNMENT_TO_LEFT|null
     * @psalm-capabilities read-props
     */
    public static function hasTrueVariable(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?NodeDataProvider $node_data = null,
    ): ?int {
        return self::getBoolPosition($conditional, true, $node_data);
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @psalm-mutation-free
     */
    private static function hasEmptyArrayVariable(
        PhpParser\Node\Expr\BinaryOp $conditional,
    ): ?int {
        if ($conditional->right instanceof PhpParser\Node\Expr\Array_
            && !$conditional->right->items
        ) {
            return self::ASSIGNMENT_TO_RIGHT;
        }

        if ($conditional->left instanceof PhpParser\Node\Expr\Array_
            && !$conditional->left->items
        ) {
            return self::ASSIGNMENT_TO_LEFT;
        }

        return null;
    }

    /**
     * What a check of the running PHP version says of PHP_VERSION_ID: `version_compare(PHP_VERSION, '8.2.0', '>=')` is
     * `PHP_VERSION_ID >= 80200`
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array<string, non-empty-list<non-empty-list<Assertion>>>
     */
    private static function getPhpVersionAssertions(array $args, FileSource $source): array
    {
        $version = ($args[0] ?? null)?->value;
        $other_version = ($args[1] ?? null)?->value;
        $operator = ($args[2] ?? null)?->value;

        if (!$other_version instanceof PhpParser\Node\Scalar\String_
            || !$operator instanceof PhpParser\Node\Scalar\String_
            // a development version comes before the release, and has its PHP_VERSION_ID
            || !preg_match('/^(\d)(?:\.(\d{1,2}))?(?:\.(\d{1,2}))?(-dev)?$/D', $other_version->value, $matches)
        ) {
            return [];
        }

        $is_running_version = $version instanceof PhpParser\Node\Expr\ConstFetch
            ? self::isPhpVersionConstant($version, $source)
            : $version instanceof PhpParser\Node\Expr\FuncCall
                && $version->args === []
                && self::getCalledFunctionId($version, $source) === 'phpversion';

        if (!$is_running_version) {
            return [];
        }

        $version_id = (int) $matches[1] * 1_00_00 + (int) ($matches[2] ?? 0) * 1_00 + (int) ($matches[3] ?? 0);
        // `8.2.0` is greater than `8.2` and `8.2.0-dev`
        $is_below_release = ($matches[3] ?? '') === '' || isset($matches[4]);

        $assertion = match ($operator->value) {
            '>=', 'ge' => new IsGreaterThanOrEqualTo($version_id),
            '<', 'lt' => new IsLessThan($version_id),
            '>', 'gt' => $is_below_release
                ? new IsGreaterThanOrEqualTo($version_id)
                : new IsGreaterThan($version_id),
            '<=', 'le' => $is_below_release ? new IsLessThan($version_id) : new IsLessThanOrEqualTo($version_id),
            default => null,
        };

        return $assertion !== null ? [Context::PHP_VERSION_ID_VAR_ID => [[$assertion]]] : [];
    }

    /**
     * Whether the constant is PHP_VERSION of PHP, not one of that name the namespace declares or imports
     */
    private static function isPhpVersionConstant(PhpParser\Node\Expr\ConstFetch $expr, FileSource $source): bool
    {
        [$name, $global_name] = ConstFetchAnalyzer::resolveName($expr->name, $source->getAliases());

        return $name === 'PHP_VERSION'
            || ($global_name === 'PHP_VERSION'
                && $source instanceof StatementsAnalyzer
                && ConstFetchAnalyzer::getConstType($source, $name, null) === null);
    }

    /**
     * @return lowercase-string|null
     */
    private static function getCalledFunctionId(PhpParser\Node\Expr\FuncCall $expr, FileSource $source): ?string
    {
        if (!$expr->name instanceof PhpParser\Node\Name) {
            return null;
        }

        return $source instanceof StatementsAnalyzer
            ? $source->codebase->functions->getCalledFunctionId($expr->name, $source)
            : $expr->name->toLowerString();
    }

    /**
     * Whether the expression is a call to one of the global functions
     *
     * @param list<lowercase-string> $lowercase_names
     * @psalm-assert-if-true PhpParser\Node\Expr\FuncCall $expr
     */
    private static function isFunctionCallToOneOf(
        PhpParser\Node\Expr $expr,
        FileSource $source,
        array $lowercase_names,
        int $min_args = 0,
    ): bool {
        if (!$expr instanceof PhpParser\Node\Expr\FuncCall || !$expr->name instanceof PhpParser\Node\Name) {
            return false;
        }

        $is_one_of = $source instanceof StatementsAnalyzer
            ? $source->codebase->functions->getCalledFunctionAmong($expr->name, $source, $lowercase_names) !== null
            : in_array($expr->name->toLowerString(), $lowercase_names, true);

        return $is_one_of
            && !$expr->isPartialFunctionApplication()
            && count($expr->getArgs()) >= $min_args;
    }

    /**
     * Whether a count() call counts the items of an array, and not those of the arrays nested in it too
     * (`COUNT_RECURSIVE`): either says whether the array has items, only it says how many
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @psalm-capabilities read-props
     */
    private static function isTopLevelCount(array $args, FileSource $source): bool
    {
        return !isset($args[1]) || self::getIntLiteralValue($source, $args[1]->value) === COUNT_NORMAL;
    }

    /**
     * The position of a call to the function compared with a string literal, or with a class constant if allowed
     *
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @param lowercase-string $function_id
     * @return self::ASSIGNMENT_TO_RIGHT|self::ASSIGNMENT_TO_LEFT|null
     */
    private static function getPositionOfCallComparedWithName(
        PhpParser\Node\Expr\BinaryOp $conditional,
        FileSource $source,
        string $function_id,
        bool $allow_class_constant,
    ): ?int {
        foreach ([
            [self::ASSIGNMENT_TO_RIGHT, $conditional->right, $conditional->left],
            [self::ASSIGNMENT_TO_LEFT, $conditional->left, $conditional->right],
        ] as [$position, $call, $name]) {
            if (($name instanceof PhpParser\Node\Scalar\String_
                    || ($allow_class_constant && $name instanceof PhpParser\Node\Expr\ClassConstFetch))
                && self::getBuiltinCall($call, $source, [$function_id]) !== null
            ) {
                return $position;
            }
        }

        return null;
    }

    /**
     * Whether the expression is `X::class`, X being a name or an object
     *
     * @psalm-assert-if-true PhpParser\Node\Expr\ClassConstFetch $expr
     * @psalm-mutation-free
     */
    private static function isClassNameFetch(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof PhpParser\Node\Expr\ClassConstFetch
            && $expr->name instanceof PhpParser\Node\Identifier
            && strtolower($expr->name->name) === 'class';
    }

    /**
     * Whether the expression is the class of an object: `get_class($a)`, `$a::class` or `static::class`
     */
    private static function isClassOfObject(PhpParser\Node\Expr $expr, StatementsAnalyzer $source): bool
    {
        if (self::isClassNameFetch($expr)) {
            return !$expr->class instanceof PhpParser\Node\Name || $expr->class->getParts() === ['static'];
        }

        return self::isFunctionCallToOneOf($expr, $source, ['get_class']);
    }

    /**
     * Whether the expression names a class: `A::class`, or a class-string that isn't the class of an object
     *
     * @psalm-capabilities read-props
     */
    private static function isNameOfClass(PhpParser\Node\Expr $expr, StatementsAnalyzer $source): bool
    {
        if (self::isClassNameFetch($expr)) {
            return $expr->class instanceof PhpParser\Node\Name;
        }

        $type = $source->node_data->getType($expr);

        return $type !== null
            && ($type->isSingleAtomic() || self::isLiteralClassStringUnion($type))
            && array_any(
                $type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TClassString
                    || $atomic instanceof TLiteralClassString,
            );
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @return self::ASSIGNMENT_TO_RIGHT|self::ASSIGNMENT_TO_LEFT|null
     */
    private static function hasGetClassCheck(
        PhpParser\Node\Expr\BinaryOp $conditional,
        StatementsAnalyzer $source,
    ): ?int {
        if (self::isClassOfObject($conditional->right, $source) && self::isNameOfClass($conditional->left, $source)) {
            return self::ASSIGNMENT_TO_RIGHT;
        }

        if (self::isClassOfObject($conditional->left, $source) && self::isNameOfClass($conditional->right, $source)) {
            return self::ASSIGNMENT_TO_LEFT;
        }

        return null;
    }

    /**
     * @psalm-pure
     */
    public static function isComparison(PhpParser\Node\Expr $expr): bool
    {
        return $expr instanceof BinaryOp\Identical
            || $expr instanceof BinaryOp\NotIdentical
            || $expr instanceof BinaryOp\Equal
            || $expr instanceof BinaryOp\NotEqual
            || $expr instanceof Greater
            || $expr instanceof GreaterOrEqual
            || $expr instanceof Smaller
            || $expr instanceof SmallerOrEqual;
    }

    /**
     * The operands of a comparison, each on the left once, with the operator that holds in that order
     *
     * @return list<array{PhpParser\Node\Expr, '=='|'!='|'>'|'>='|'<'|'<=', PhpParser\Node\Expr}>
     * @psalm-mutation-free
     */
    private static function getComparedOperands(BinaryOp $conditional): array
    {
        $operators = match (true) {
            $conditional instanceof BinaryOp\Identical, $conditional instanceof BinaryOp\Equal => ['==', '=='],
            $conditional instanceof BinaryOp\NotIdentical, $conditional instanceof BinaryOp\NotEqual => ['!=', '!='],
            $conditional instanceof BinaryOp\Greater => ['>', '<'],
            $conditional instanceof BinaryOp\GreaterOrEqual => ['>=', '<='],
            $conditional instanceof BinaryOp\Smaller => ['<', '>'],
            $conditional instanceof BinaryOp\SmallerOrEqual => ['<=', '>='],
            default => null,
        };

        return $operators === null ? [] : [
            [$conditional->left, $operators[0], $conditional->right],
            [$conditional->right, $operators[1], $conditional->left],
        ];
    }

    /**
     * The arguments of a call to one of the functions by the offset of their parameter, null for another expression
     * or if the first one is unpacked (`count(...$args)` counts the first item of $args)
     *
     * @param list<lowercase-string> $function_ids
     * @return array{lowercase-string, array{0: PhpParser\Node\Arg, ...<int, PhpParser\Node\Arg>}}|null the function
     *         and the arguments
     */
    private static function getBuiltinCall(
        PhpParser\Node\Expr $expr,
        FileSource $source,
        array $function_ids,
    ): ?array {
        if (!self::isFunctionCallToOneOf($expr, $source, $function_ids, 1)
            || ($function_id = self::getCalledFunctionId($expr, $source)) === null
        ) {
            return null;
        }

        $args = ArgumentsAnalyzer::getCallMapArgs($function_id, $expr->getArgs());

        return isset($args[0]) && !$args[0]->unpack ? [$function_id, $args] : null;
    }

    /**
     * The comparison of a call to one of the functions, which return a length, with an int, as if the call were on the
     * left. `> 2` is given as `>= 3` and `<= 2` as `< 3`. A comparison any length satisfies, or none, is ignored.
     *
     * @param list<lowercase-string> $function_ids
     * @return array{
     *     lowercase-string,
     *     array{0: PhpParser\Node\Arg, ...<int, PhpParser\Node\Arg>},
     *     '=='|'!='|'>='|'<',
     *     int<0, max>
     * }|null the function called, its arguments, the operator and the int
     */
    private static function getLengthComparison(
        PhpParser\Node\Expr $conditional,
        FileSource $source,
        array $function_ids,
    ): ?array {
        if (!$conditional instanceof BinaryOp) {
            return null;
        }

        foreach (self::getComparedOperands($conditional) as [$call_expr, $operator, $compared_expr]) {
            if (!$call_expr instanceof PhpParser\Node\Expr\FuncCall
                || ($compared_length = self::getIntLiteralValue($source, $compared_expr)) === null
                || ($call = self::getBuiltinCall($call_expr, $source, $function_ids)) === null
            ) {
                continue;
            }

            if ($operator === '>' || $operator === '<=') {
                // no length is greater than the greatest int
                if ($compared_length === PHP_INT_MAX) {
                    continue;
                }

                $operator = $operator === '>' ? '>=' : '<';
                $compared_length++;
            }

            if ($compared_length < 0 || ($compared_length === 0 && ($operator === '>=' || $operator === '<'))) {
                continue;
            }

            return [$call[0], $call[1], $operator, $compared_length];
        }

        return null;
    }

    /**
     * What the comparison of a count() with an int says of the array, null if it says nothing
     *
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>|null
     */
    private static function getCountComparisonAssertions(
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase,
    ): ?array {
        $comparison = self::getLengthComparison($conditional, $source, self::COUNT_FUNCTIONS);

        if ($comparison === null) {
            return null;
        }

        [, $args, $operator, $count] = $comparison;

        if ($operator === '==' || $operator === '!=') {
            $assertion = $count > 0 ? new HasExactCount($count) : new NotNonEmptyCountable();
        } else {
            $assertion = $count > 1 ? new HasAtLeastCount($count) : new NonEmptyCountable(true);
        }

        // whether the array has items is known from a recursive count too, but not how many
        if (($assertion instanceof HasExactCount || $assertion instanceof HasAtLeastCount)
            && !self::isTopLevelCount($args, $source)
        ) {
            return null;
        }

        if ($codebase
            && $source instanceof StatementsAnalyzer
            && ($conditional instanceof BinaryOp\Identical || $conditional instanceof BinaryOp\NotIdentical)
            && ($left_type = $source->node_data->getType($conditional->left))
            && ($right_type = $source->node_data->getType($conditional->right))
        ) {
            self::handleParadoxicalAssertions(
                $source,
                $left_type,
                $this_class_name,
                $right_type,
                $codebase,
                $conditional,
            );
        }

        $var_name = ExpressionIdentifier::getExtendedVarId($args[0]->value, $this_class_name, $source);

        if ($var_name === null) {
            return [];
        }

        return [[$var_name => [[self::withPolarity($assertion, $operator === '!=' || $operator === '<')]]]];
    }

    /**
     * A count that equals or exceeds a value that is not a literal but is known to be positive is not zero. Nothing
     * follows from the comparison not holding.
     *
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getNonEmptyCountAssertions(
        BinaryOp $conditional,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        if (!$source instanceof StatementsAnalyzer) {
            return [];
        }

        foreach (self::getComparedOperands($conditional) as [$call_expr, $operator, $compared_expr]) {
            if (($operator !== '==' && $operator !== '>' && $operator !== '>=')
                || ($minimum = self::getIntBound($source, $compared_expr, true)) === null
                || $minimum < ($operator === '>' ? 0 : 1)
                // a literal gives the count itself
                || self::getIntLiteralValue($source, $compared_expr) !== null
                || ($call = self::getBuiltinCall($call_expr, $source, self::COUNT_FUNCTIONS)) === null
            ) {
                continue;
            }

            $var_name = ExpressionIdentifier::getExtendedVarId($call[1][0]->value, $this_class_name, $source);

            return $var_name !== null ? [[$var_name => [[new NonEmptyCountable(false)]]]] : [];
        }

        return [];
    }

    /**
     * @param Greater|GreaterOrEqual|Smaller|SmallerOrEqual $conditional
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function hasIntLiteralComparison(
        FileSource $source,
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?int &$literal_value_comparison,
    ): false|int {
        $value_right = self::getIntLiteralValue($source, $conditional->right)
            ?? self::getIntExtremeValue($source, $conditional->right);

        if ($value_right !== null) {
            $literal_value_comparison = $value_right;

            return self::ASSIGNMENT_TO_RIGHT;
        }

        $value_left = self::getIntLiteralValue($source, $conditional->left)
            ?? self::getIntExtremeValue($source, $conditional->left);

        if ($value_left !== null) {
            $literal_value_comparison = $value_left;

            return self::ASSIGNMENT_TO_LEFT;
        }

        return false;
    }

    /**
     * The parent of the class `parent` stands for: the class using a trait for the code of the trait too
     *
     * @psalm-capabilities read-props
     */
    private static function getParentClassName(?string $this_class_name, FileSource $source): ?string
    {
        if ($this_class_name === null || !$source instanceof StatementsAnalyzer) {
            return null;
        }

        return $source->getCodebase()->classlike_storage_provider->get($this_class_name)->parent_class;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getIntLiteralValue(FileSource $source, PhpParser\Node\Expr $expr): ?int
    {
        if ($source instanceof StatementsAnalyzer
            && ($type = $source->node_data->getType($expr))
            && $type->isSingleIntLiteral()
        ) {
            return $type->getSingleIntLiteral()->value;
        }

        if ($expr instanceof Int_) {
            return $expr->value;
        }

        if ($expr instanceof UnaryMinus && $expr->expr instanceof Int_) {
            return -$expr->expr->value;
        }

        if ($expr instanceof UnaryPlus && $expr->expr instanceof Int_) {
            return $expr->expr->value;
        }

        return null;
    }

    /**
     * The value of `PHP_INT_MAX` or `PHP_INT_MIN`, whose type only says it is positive or negative, as its value
     * depends on the platform: any integer is within them
     *
     * @psalm-capabilities read-props
     */
    private static function getIntExtremeValue(FileSource $source, PhpParser\Node\Expr $expr): ?int
    {
        if (!$source instanceof StatementsAnalyzer || !$expr instanceof PhpParser\Node\Expr\ConstFetch) {
            return null;
        }

        $type = $source->node_data->getType($expr);
        $range = $type !== null && $type->isSingleAtomic() ? $type->getSingleAtomic() : null;

        if (!$range instanceof TIntRange) {
            return null;
        }

        return match (true) {
            $expr->name->name === 'PHP_INT_MAX'
                && $range->max_bound === null
                && $range->min_bound !== null
                && $range->min_bound > 0 => PHP_INT_MAX,
            $expr->name->name === 'PHP_INT_MIN'
                && $range->min_bound === null
                && $range->max_bound !== null
                && $range->max_bound < 0 => PHP_INT_MIN,
            default => null,
        };
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @return self::ASSIGNMENT_TO_RIGHT|self::ASSIGNMENT_TO_LEFT|false
     * @psalm-capabilities read-props
     */
    private static function hasTypedValueComparison(
        PhpParser\Node\Expr\BinaryOp $conditional,
        FileSource $source,
    ): false|int {
        if (!$source instanceof StatementsAnalyzer) {
            return false;
        }

        if (($right_type = $source->node_data->getType($conditional->right))
            && ((!$conditional->right instanceof PhpParser\Node\Expr\Variable
                    && !$conditional->right instanceof PhpParser\Node\Expr\PropertyFetch
                    && !$conditional->right instanceof PhpParser\Node\Expr\StaticPropertyFetch)
                || $conditional->left instanceof PhpParser\Node\Expr\Variable
                || $conditional->left instanceof PhpParser\Node\Expr\PropertyFetch
                || $conditional->left instanceof PhpParser\Node\Expr\StaticPropertyFetch)
            && count($right_type->getAtomicTypes()) === 1
            && !$right_type->hasMixed()
        ) {
            return self::ASSIGNMENT_TO_RIGHT;
        }

        if (($left_type = $source->node_data->getType($conditional->left))
            && !$conditional->left instanceof PhpParser\Node\Expr\Variable
            && !$conditional->left instanceof PhpParser\Node\Expr\PropertyFetch
            && !$conditional->left instanceof PhpParser\Node\Expr\StaticPropertyFetch
            && count($left_type->getAtomicTypes()) === 1
            && !$left_type->hasMixed()
        ) {
            return self::ASSIGNMENT_TO_LEFT;
        }

        return false;
    }

    /**
     * The `$a` of `boolval($a)`, which is `(bool) $a`
     */
    public static function getBoolvalArgument(PhpParser\Node\Expr $expr, FileSource $source): ?PhpParser\Node\Expr
    {
        if (!self::isFunctionCallToOneOf($expr, $source, ['boolval'])) {
            return null;
        }

        $argument = $expr->getArgs()[0] ?? null;

        return $argument === null || $argument->unpack ? null : $argument->value;
    }

    /**
     * @psalm-pure
     */
    private static function getIsAssertion(string $function_name): ?Assertion
    {
        return match ($function_name) {
            'is_string' => new IsType(new Atomic\TString()),
            'is_int', 'is_integer', 'is_long' => new IsType(new Atomic\TInt()),
            'is_float', 'is_double', 'is_real' => new IsType(new Atomic\TFloat()),
            'is_scalar' => new IsType(new Atomic\TScalar()),
            'is_bool' => new IsType(new Atomic\TBool()),
            'is_resource' => new IsType(new Atomic\TResource()),
            'is_object' => new IsType(new Atomic\TObject()),
            'array_is_list' => new IsType(Type::getListAtomic(Type::getMixed())),
            'is_array' => new IsType(new Atomic\TArray([Type::getArrayKey(), Type::getMixed()])),
            'is_numeric' => new IsType(new Atomic\TNumeric()),
            'is_null' => new IsType(new Atomic\TNull()),
            'is_iterable' => new IsType(new Atomic\TIterable()),
            'is_countable' => new IsCountable(),
            'ctype_digit' => new PassesCtype(
                new Atomic\TNumericString,
                [new Atomic\TIntRange(48, 57), new Atomic\TIntRange(256, null)],
                PatternCharacters::getTaintsRemoved(self::CTYPE_PATTERNS['ctype_digit']),
            ),
            'ctype_lower' => new PassesCtype(
                new Atomic\TNonEmptyLowercaseString,
                [new Atomic\TIntRange(97, 122)],
                PatternCharacters::getTaintsRemoved(self::CTYPE_PATTERNS['ctype_lower']),
            ),
            default => null,
        };
    }

    /**
     * The nullsafe chain that isn't null where the type check of it is $holds: that of `is_string($a?->p)` where it
     * does, that of `is_null($a?->p)` where it doesn't
     */
    public static function getNullsafeChainCheckedNotToBeNull(
        PhpParser\Node\Expr $conditional,
        bool $holds,
        FileSource $source,
    ): ?PhpParser\Node\Expr {
        if (!$conditional instanceof PhpParser\Node\Expr\FuncCall
            || $conditional->isPartialFunctionApplication()
            || count($conditional->getArgs()) !== 1
            || $conditional->getArgs()[0]->unpack
        ) {
            return null;
        }

        $argument = $conditional->getArgs()[0]->value;

        if (self::getReceiversOfNullsafeLinks(FormulaGenerator::getChainWithItsValue($argument)) === []) {
            return null;
        }

        $function_id = self::getCalledFunctionId($conditional, $source);

        return $function_id !== null
            && self::getIsAssertion($function_id) !== null
            && $holds === ($function_id !== 'is_null')
                ? $argument
                : null;
    }

    /**
     * @psalm-pure
     */
    private static function getGettypeAtomic(string $gettype): ?Atomic
    {
        return match ($gettype) {
            'boolean' => new Atomic\TBool(),
            'integer' => new Atomic\TInt(),
            'double' => new Atomic\TFloat(),
            'string' => new Atomic\TString(),
            'array' => new Atomic\TArray([Type::getArrayKey(), Type::getMixed()]),
            'object' => new TObject(),
            'resource' => new TResource(),
            'resource (closed)' => new TClosedResource(),
            'NULL' => new Atomic\TNull(),
            // 'unknown type' is not returned by any supported PHP version
            default => null,
        };
    }

    /**
     * @param non-falsy-string|null $first_var_name
     * @return array<string, non-empty-list<non-empty-list<Assertion>>>
     */
    private static function handleIsTypeCheck(
        ?Codebase $codebase,
        FileSource $source,
        ?string $function_id,
        ?string $first_var_name,
        ?Union $first_var_type,
        PhpParser\Node\Expr\FuncCall $expr,
        bool $negate,
        ?string $coalesced_var_name,
        ?PhpParser\Node\Expr $first_arg_expr,
        ?string $this_class_name,
    ): array {
        $if_types = [];
        if ($function_id !== null
            && ($assertion_type = self::getIsAssertion($function_id))
            && $source instanceof StatementsAnalyzer
        ) {
            if ($first_var_name) {
                $if_types[$first_var_name] = [[$assertion_type]];
            } elseif ($coalesced_var_name !== null
                && ($coalesced_assertions = self::getNullCoalescedAssertions(
                    $first_var_type,
                    [$assertion_type],
                    $codebase,
                )) !== null
            ) {
                // `is_null($a ?? null)` is `!isset($a)`
                $if_types[$coalesced_var_name] = $function_id === 'is_null'
                    ? [[new IsNotIsset()]]
                    : $coalesced_assertions;

                // negated, the assertions are an `or` the reconciler doesn't find impossible
                if ($negate
                    && $function_id !== 'is_null'
                    && $first_var_type
                    && $codebase
                    && $assertion_type instanceof IsType
                ) {
                    self::processIrreconcilableTypeCheck(
                        $first_var_type,
                        $assertion_type,
                        $expr,
                        $source,
                        $codebase,
                        $negate,
                    );
                }
            } elseif ($first_arg_expr !== null
                && ($coalesced_with_default = self::getCoalescedWithDefaultAssertions(
                    $first_arg_expr,
                    [$assertion_type],
                    $this_class_name,
                    $source,
                    $codebase,
                )) !== null
            ) {
                $if_types[$coalesced_with_default[0]] = $coalesced_with_default[1];
            } elseif ($first_var_type
                && $codebase
                && $assertion_type instanceof IsType
            ) {
                self::processIrreconcilableTypeCheck(
                    $first_var_type,
                    $assertion_type,
                    $expr,
                    $source,
                    $codebase,
                    $negate,
                );
            }
        }

        if ($if_types === []
            && $first_arg_expr !== null
            && $source instanceof StatementsAnalyzer
            && $function_id !== null
            && isset(self::CTYPE_PATTERNS[$function_id])
        ) {
            return self::getCtypeAssertions(
                $first_arg_expr,
                self::CTYPE_PATTERNS[$function_id],
                $source,
                $this_class_name,
            );
        }

        return $if_types;
    }

    /**
     * The id of `$a` in `$a ?? null`, which is null exactly where `isset($a)` doesn't hold
     */
    private static function getNullCoalescedVarId(
        PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        FileSource $source,
    ): ?string {
        if (!$expr instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            || !$expr->right instanceof PhpParser\Node\Expr\ConstFetch
            || $expr->right->name->toLowerString() !== 'null'
        ) {
            return null;
        }

        return ExpressionIdentifier::getExtendedVarId($expr->left, $this_class_name, $source);
    }

    /**
     * The id of `$a` for `$a ?? null`, and of `$a->b` for `$a?->b`, which is null where `$a->b ?? null` is. Not when
     * the class an `instanceof` compares with is given by an expression, which may write the receiver after the fetch
     */
    private static function getNullCoalescedOrNullsafeVarId(
        PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        FileSource $source,
        PhpParser\Node\Expr|PhpParser\Node\Name|null $instanceof_class = null,
    ): ?string {
        if (!$expr instanceof PhpParser\Node\Expr\NullsafePropertyFetch) {
            return self::getNullCoalescedVarId($expr, $this_class_name, $source);
        }

        return $instanceof_class === null
            || $instanceof_class instanceof PhpParser\Node\Name
            || $instanceof_class instanceof PhpParser\Node\Expr\Variable
            ? self::getNullsafeChainVarId($expr, $this_class_name, $source)
            : null;
    }

    /**
     * What a check of `$a ?? null` that null fails (`is_string($a ?? null)`, `($a ?? null) instanceof A`) says of `$a`:
     * `isset($a)` and the check, or only `isset($a)` where every set value of `$a` passes it. Null where `$a ?? null`
     * is never null, as `$a` is then set and the check is the one of `$a ?? null`.
     *
     * @param non-empty-list<Assertion> $assertions
     * @return non-empty-list<non-empty-list<Assertion>>|null
     */
    private static function getNullCoalescedAssertions(
        ?Union $coalesce_type,
        array $assertions,
        ?Codebase $codebase,
    ): ?array {
        if ($coalesce_type !== null && !$coalesce_type->isNullable() && !$coalesce_type->hasMixed()) {
            return null;
        }

        if ($coalesce_type === null || $coalesce_type->isNull() || $codebase === null) {
            return [[new IsIsset()], $assertions];
        }

        $checked_type = self::getCheckedType($assertions);

        if ($checked_type === null) {
            return [[new IsIsset()], $assertions];
        }

        $set_type = $coalesce_type->getBuilder();
        $set_type->removeType('null');

        return self::alwaysPassesCheck($codebase, $set_type->freeze(), $checked_type)
            ? [[new IsIsset()]]
            : [[new IsIsset()], $assertions];
    }

    /**
     * What a check of `$a ?? $default` with a default other than null (`is_string($a ?? '')`) says of `$a`: where the
     * default always passes the check, `!isset($a)` or the check, and where it never does, `isset($a)` and the check.
     *
     * @param non-empty-list<Assertion> $assertions
     * @return array{string, non-empty-list<non-empty-list<Assertion>>}|null
     */
    private static function getCoalescedWithDefaultAssertions(
        PhpParser\Node\Expr $expr,
        array $assertions,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase,
    ): ?array {
        if (!$expr instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            || !$source instanceof StatementsAnalyzer
            || $codebase === null
            || ($checked_type = self::getCheckedType($assertions)) === null
            || ($default_type = $source->node_data->getType($expr->right)) === null
            || $default_type->hasMixed()
            || ($var_id = ExpressionIdentifier::getExtendedVarId($expr->left, $this_class_name, $source)) === null
            // the check is then of what the default left in $a, not of the value $a had
            || FormulaGenerator::isChangedByAnyAssigned(
                $var_id,
                FormulaGenerator::getAssignedVarIds($expr->right, $this_class_name, $source->node_data),
            )
        ) {
            return null;
        }

        // a call in the default may write the property, as `$this->p ?? $this->init()` does
        if ((str_contains($var_id, '->') || str_contains($var_id, '::'))
            && (new PhpParser\NodeFinder())->findFirst(
                $expr->right,
                static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\CallLike
                    || $node instanceof PhpParser\Node\Expr\Include_
                    || $node instanceof PhpParser\Node\Expr\Eval_,
            ) !== null
        ) {
            return null;
        }

        // the type of the left side where it is set, as the ternary `isset($a) ? $a : $default` narrowed it
        $set_type = $source->node_data->getType($expr->left);
        $set_type_passes = $set_type !== null
            && !$set_type->hasMixed()
            && self::alwaysPassesCheck($codebase, $set_type, $checked_type);

        if (self::alwaysPassesCheck($codebase, $default_type, $checked_type)) {
            if ($set_type_passes) {
                return null;
            }

            // no value that is set passes, so the check is true only where the default is taken
            if ($set_type !== null
                && !$set_type->hasMixed()
                && !UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $set_type, $checked_type)
            ) {
                return [$var_id, [[new IsNotIsset()]]];
            }

            return [$var_id, [[new IsNotIsset(), ...$assertions]]];
        }

        if (!UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $default_type, $checked_type)) {
            return [$var_id, $set_type_passes ? [[new IsIsset()]] : [[new IsIsset()], $assertions]];
        }

        return null;
    }

    /**
     * The type a list of alternative type checks accepts, or null when one of them is not a type check
     *
     * @param non-empty-list<Assertion> $assertions
     * @psalm-pure
     */
    private static function getCheckedType(array $assertions): ?Union
    {
        $checked_types = [];

        foreach ($assertions as $assertion) {
            if ($assertion instanceof IsType) {
                $checked_types[] = $assertion->type;
            } elseif ($assertion instanceof IsCountable) {
                $checked_types[] = new Atomic\TArray([Type::getArrayKey(), Type::getMixed()]);
                $checked_types[] = new TNamedObject('Countable');
            } else {
                return null;
            }
        }

        return new Union($checked_types);
    }

    /**
     * Whether every value of the type passes the check: an int is not a float for is_float(), nor a Stringable object
     * a string for is_string()
     */
    private static function alwaysPassesCheck(Codebase $codebase, Union $type, Union $checked_type): bool
    {
        $comparison_result = new TypeComparisonResult();

        return UnionTypeComparator::isContainedBy(
            $codebase,
            $type,
            $checked_type,
            false,
            false,
            $comparison_result,
            false,
            false,
        ) && $comparison_result->to_string_cast !== true;
    }

    /**
     * A `class_exists()` or `trait_exists()` that does not autoload: a class it accepts is already loaded.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @psalm-capabilities read-props
     */
    private static function isLoadedExistsCheck(array $args): bool
    {
        if (!isset($args[1])) {
            return false;
        }

        $second_arg = $args[1]->value;

        return !$second_arg instanceof PhpParser\Node\Expr\ConstFetch
            || $second_arg->name->toLowerString() !== 'true';
    }

    /**
     * A nullsafe chain that is null only by short-circuiting is null exactly when the receiver of its nullsafe link
     * is, which holds for a single link: with several, a null intermediate value says nothing. A nullsafe property
     * fetch compared to null is expanded by the FormulaGenerator.
     */
    private static function getReceiverOfAChainNullOnlyByShortCircuit(
        PhpParser\Node\Expr $chain,
        ?string $this_class_name,
        FileSource $source,
    ): ?string {
        if (NullsafeChainState::of($chain) !== NullsafeChainState::ShortCircuit
            || $chain instanceof PhpParser\Node\Expr\NullsafePropertyFetch
        ) {
            return null;
        }

        $nullsafe_receivers = [];
        $chain_link = $chain;

        while ($chain_link instanceof PhpParser\Node\Expr\PropertyFetch
            || $chain_link instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $chain_link instanceof PhpParser\Node\Expr\MethodCall
            || $chain_link instanceof PhpParser\Node\Expr\NullsafeMethodCall
        ) {
            if ($chain_link instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                || $chain_link instanceof PhpParser\Node\Expr\NullsafeMethodCall
            ) {
                $nullsafe_receivers[] = $chain_link->var;
            }

            $chain_link = $chain_link->var;
        }

        return count($nullsafe_receivers) === 1
            ? ExpressionIdentifier::getExtendedVarId($nullsafe_receivers[0], $this_class_name, $source)
            : null;
    }

    /**
     * The receivers of the nullsafe links of a chain of fetches and calls: `$a` and `$a?->b` for `$a?->b?->c['k']`
     *
     * @psalm-capabilities read-props
     * @return list<PhpParser\Node\Expr>
     */
    public static function getReceiversOfNullsafeLinks(PhpParser\Node\Expr $chain): array
    {
        $receivers = [];

        while ($chain instanceof PhpParser\Node\Expr\ArrayDimFetch
            || $chain instanceof PhpParser\Node\Expr\PropertyFetch
            || $chain instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            || $chain instanceof PhpParser\Node\Expr\MethodCall
            || $chain instanceof PhpParser\Node\Expr\NullsafeMethodCall
        ) {
            if ($chain instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                || $chain instanceof PhpParser\Node\Expr\NullsafeMethodCall
            ) {
                $receivers[] = $chain->var;
            }

            $chain = $chain->var;
        }

        return $receivers;
    }

    /**
     * What the receivers of the nullsafe links of a chain are where the chain is set: not null, or set when the
     * receiver is a variable that may be undefined or an item that the array may not have (as for `isset($a)`). A
     * receiver that cannot be null has none, nor has one that the chain reassigns once it read it
     * (`isset($a?->b($a = c())->d)`).
     *
     * @return array<string, Assertion>
     */
    private static function getNullsafeReceiverAssertions(
        PhpParser\Node\Expr $chain,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        $assertions = [];

        foreach (self::getReceiversOfNullsafeLinks($chain) as $receiver) {
            $state = self::getNullsafeReceiverState($receiver, $source);

            if ($state === NullsafeReceiverState::NotNull) {
                continue;
            }

            $receiver_id = self::getNullsafeChainVarId($receiver, $this_class_name, $source);

            if ($receiver_id !== null
                && !FormulaGenerator::mayReassign(
                    self::getOperandsEvaluatedAfter($receiver, $chain),
                    $receiver_id,
                    $this_class_name,
                    $source,
                    $source instanceof StatementsAnalyzer ? $source->node_data : null,
                )
            ) {
                $assertions[$receiver_id] = $state === NullsafeReceiverState::Undefined
                    ? new IsIsset
                    : new IsNotType(new TNull());
            }
        }

        return $assertions;
    }

    /**
     * The arguments, offsets and computed names that the chain evaluates once it read the receiver of one of its links
     *
     * @psalm-capabilities read-props
     * @return list<PhpParser\Node>
     */
    private static function getOperandsEvaluatedAfter(PhpParser\Node\Expr $receiver, PhpParser\Node\Expr $chain): array
    {
        $operands = [];

        while ($chain !== $receiver) {
            if ($chain instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                $operands[] = $chain->dim;
            } elseif ($chain instanceof PhpParser\Node\Expr\MethodCall
                || $chain instanceof PhpParser\Node\Expr\NullsafeMethodCall
            ) {
                $operands = [...$operands, $chain->name, ...$chain->args];
            } elseif ($chain instanceof PhpParser\Node\Expr\PropertyFetch
                || $chain instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            ) {
                $operands[] = $chain->name;
            } else {
                break;
            }

            $chain = $chain->var;
        }

        return array_values(array_filter($operands));
    }

    /**
     * Whether the receiver of a nullsafe link can be null, or is a variable that may be undefined or an item that the
     * array may not have
     *
     * @psalm-capabilities read-props
     */
    public static function getNullsafeReceiverState(
        PhpParser\Node\Expr $receiver,
        FileSource $source,
    ): NullsafeReceiverState {
        $type = $source instanceof StatementsAnalyzer ? $source->node_data->getType($receiver) : null;

        if ($type === null || $type->isMixed()) {
            return NullsafeReceiverState::Nullable;
        }

        if ($receiver instanceof PhpParser\Node\Expr\Variable
            && ($type->possibly_undefined || $type->possibly_undefined_from_try)
        ) {
            return NullsafeReceiverState::Undefined;
        }

        if (!$type->isNullable()) {
            return NullsafeReceiverState::NotNull;
        }

        // an item of an array that isset(), empty() and `??` read is null where the array doesn't have it (or where
        // the array, itself an item of another, is null)
        if ($receiver instanceof PhpParser\Node\Expr\ArrayDimFetch
            && $source instanceof StatementsAnalyzer
            && ($array_type = $source->node_data->getType($receiver->var))
            && array_all(
                $array_type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TArray
                    || $atomic instanceof TKeyedArray
                    || $atomic instanceof TNull,
            )
        ) {
            return NullsafeReceiverState::Undefined;
        }

        return NullsafeReceiverState::Nullable;
    }

    /**
     * The id of a chain with nullsafe links that is set, `isset($a?->b['k'])` setting `$a->b['k']`; null for a chain
     * that has none
     */
    private static function getIdOfSetNullsafeChain(
        PhpParser\Node\Expr $chain,
        ?string $this_class_name,
        FileSource $source,
    ): ?string {
        return self::getReceiversOfNullsafeLinks($chain) === []
            ? null
            : ExpressionIdentifier::getExtendedVarId(
                FormulaGenerator::withoutNullsafeFetches($chain),
                $this_class_name,
                $source,
            );
    }

    /**
     * What a non-null (or truthy) `$a?->b?->value` says: the fetch is that way, and so is every receiver of the chain
     * (`$a?->b` and `$a`). A null one says nothing about the receivers, so no assertion is made for it.
     *
     * @return array<string, non-empty-list<non-empty-list<Assertion>>>
     */
    private static function getNullsafeAssertions(
        PhpParser\Node\Expr\NullsafePropertyFetch $expr,
        Assertion $assertion,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        $if_types = [];

        $property_id = self::getNullsafeChainVarId($expr, $this_class_name, $source);

        // a property that can't be null (or falsy) says nothing: it is the receiver that was checked
        $property_type = self::getNullsafePropertyType($expr, $source);

        if ($property_id !== null
            && ($property_type === null
                || ($assertion instanceof Truthy ? !$property_type->isAlwaysTruthy() : $property_type->isNullable()))
        ) {
            $if_types[$property_id] = [[$assertion]];
        }

        $receiver = $expr;

        while ($receiver instanceof PhpParser\Node\Expr\NullsafePropertyFetch) {
            $receiver = $receiver->var;
            $receiver_id = self::getNullsafeChainVarId($receiver, $this_class_name, $source);

            if ($receiver_id !== null) {
                $if_types[$receiver_id] = [[new IsNotType(new TNull())]];
            }
        }

        return $if_types;
    }

    /**
     * The declared type of the property a nullsafe fetch reads, or null when it isn't known for every class the
     * receiver may be
     */
    public static function getNullsafePropertyType(
        PhpParser\Node\Expr\NullsafePropertyFetch $expr,
        FileSource $source,
    ): ?Union {
        if (!$source instanceof StatementsAnalyzer || !$expr->name instanceof PhpParser\Node\Identifier) {
            return null;
        }

        $receiver_type = $source->getNodeTypeProvider()->getType($expr->var);

        if ($receiver_type === null) {
            return null;
        }

        $codebase = $source->getCodebase();
        $property_types = [];

        $receiver_atomic_types = [];

        foreach ($receiver_type->getAtomicTypes() as $atomic_type) {
            // a template stands for the types it is bounded by
            $receiver_atomic_types = [
                ...$receiver_atomic_types,
                ...($atomic_type instanceof TTemplateParam ? $atomic_type->as->getAtomicTypes() : [$atomic_type]),
            ];
        }

        foreach ($receiver_atomic_types as $atomic_type) {
            if ($atomic_type instanceof TNull) {
                continue;
            }

            if (!$atomic_type instanceof TNamedObject || !$codebase->classExists($atomic_type->value)) {
                return null;
            }

            $storage = $codebase->classlike_storage_provider->get($atomic_type->value);
            $declaring_class = $storage->declaring_property_ids[$expr->name->name] ?? null;
            $property_type = $declaring_class === null
                ? null
                : $codebase->classlike_storage_provider->get($declaring_class)->properties[$expr->name->name]->type
                    ?? null;

            if ($property_type === null || $property_type->hasMixed() || $property_type->hasTemplate()) {
                return null;
            }

            $property_types[] = $property_type;
        }

        return $property_types === [] ? null : Type::combineUnionTypeArray($property_types, $codebase);
    }

    /**
     * The id of a chain of properties, `$a?->b` counting as `$a->b`
     */
    public static function getNullsafeChainVarId(
        PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        FileSource $source,
    ): ?string {
        if (!$expr instanceof PhpParser\Node\Expr\NullsafePropertyFetch) {
            return ExpressionIdentifier::getExtendedVarId($expr, $this_class_name, $source);
        }

        if (!$expr->name instanceof PhpParser\Node\Identifier) {
            return null;
        }

        $object_id = self::getNullsafeChainVarId($expr->var, $this_class_name, $source);

        return $object_id === null ? null : $object_id . '->' . $expr->name->name;
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual|Greater|GreaterOrEqual|Smaller|SmallerOrEqual $conditional
     * @param bool $negated whether the operand is compared like with `!==` or `!=`
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getNullComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase,
        int $null_position,
        bool $negated,
    ): array {
        $if_types = [];
        $strict = self::isStrictComparison($conditional);

        [$base_conditional, $null_operand] = self::getOperands($conditional, $null_position);

        $var_name = ExpressionIdentifier::getExtendedVarId(
            $base_conditional,
            $this_class_name,
            $source,
        );

        if ($var_name) {
            if ($base_conditional instanceof PhpParser\Node\Expr\Assign
                || $base_conditional instanceof PhpParser\Node\Expr\AssignRef
                || $base_conditional instanceof PhpParser\Node\Expr\AssignOp
            ) {
                $var_name = '=' . $var_name;
            }

            $null_type = (new TNull())->setFromTypeVariable(
                $source instanceof StatementsAnalyzer
                    && $source->node_data->getType($null_operand)?->isFromTypeVariable() === true,
            );

            $if_types[$var_name] = [[self::withPolarity(
                $strict ? new IsType($null_type) : new IsLooselyEqual($null_type),
                $negated,
            )]];
        } elseif ($strict
            && ($coalesced_var_name = self::getNullCoalescedVarId(
                $base_conditional,
                $this_class_name,
                $source,
            )) !== null
        ) {
            // `($a ?? null) === null` holds exactly where `isset($a)` doesn't
            $if_types[$coalesced_var_name] = [[$negated ? new IsIsset() : new IsNotIsset()]];
        } elseif ($negated && $base_conditional instanceof PhpParser\Node\Expr\NullsafePropertyFetch) {
            // a null `$a?->b` does not tell whether `$a` is null
            $if_types = self::getNullsafeAssertions(
                $base_conditional,
                $strict ? new IsNotType(new TNull()) : new Truthy(),
                $this_class_name,
                $source,
            );
        }

        // a loose comparison also matches a falsy receiver that is not null (`false == null`)
        $nullsafe_var_name = $strict
            ? self::getReceiverOfAChainNullOnlyByShortCircuit($base_conditional, $this_class_name, $source)
            : null;

        if ($nullsafe_var_name !== null) {
            $if_types[$nullsafe_var_name] = [[self::withPolarity(new IsType(new TNull()), $negated)]];
        }

        if ($strict
            && $codebase
            && $source instanceof StatementsAnalyzer
            && ($var_type = $source->node_data->getType($base_conditional))
        ) {
            self::reportNeverIdenticalValue(
                $source,
                $codebase,
                $conditional,
                $var_type,
                Type::getNull(),
                'null',
                $negated,
            );
        }

        return $if_types !== [] ? [$if_types] : [];
    }

    /**
     * @psalm-suppress MoreSpecificReturnType
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @param bool $value whether the operand is compared with true or with false
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getBoolComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase,
        int $bool_position,
        bool $value,
        bool $negated,
        bool $cache,
        bool $inside_conditional,
    ): array {
        $strict = self::isStrictComparison($conditional);
        // `=== true` and `!== false` hold when the operand holds, `=== false` and `!== true` when it doesn't
        $operand_holds = $value !== $negated;

        [$base_conditional, $bool_expr] = self::getOperands($conditional, $bool_position);
        $base_conditional = self::withoutErrorSuppress($base_conditional);

        $call_var_id = ExpressionIdentifier::getExtendedVarId(
            $base_conditional,
            $this_class_name,
            $source,
        );

        // a call Psalm remembers the result of has an id, but its `@psalm-assert-if-*` assertions say more: they are
        // given, and the call's own assertion is added to them
        $has_conditional_assertions = self::hasConditionalAssertions($base_conditional, $source)
            || self::isFunctionCallToOneOf($base_conditional, $source, ['strpbrk'], 2);
        $var_name = $has_conditional_assertions ? null : $call_var_id;

        if ($var_name) {
            if ($strict && !self::isBoolVariable($base_conditional, $source)) {
                $assertion = new IsType($value ? new TTrue() : new TFalse());
            } else {
                $assertion = $value ? new Truthy() : new Falsy();
            }

            $if_types = [[$var_name => [[self::withPolarity($assertion, $negated)]]]];
        } elseif ($strict
            && $base_conditional instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            && ($coalesced_with_default = self::getCoalescedWithDefaultAssertions(
                $base_conditional,
                [new IsType($value ? new TTrue() : new TFalse())],
                $this_class_name,
                $source,
                $codebase,
            )) !== null
        ) {
            $coalesced_types = [$coalesced_with_default[0] => $coalesced_with_default[1]];
            $if_types = $negated ? self::getNegatedAssertions([$coalesced_types]) : [$coalesced_types];
        } else {
            if (!$value && $strict && self::canBeFalsyButNotFalse($base_conditional, $source)) {
                // `preg_match() !== false` is also true when it found no match, and `=== false` false, so only the
                // assertions a function declares for when it doesn't return false (`strpos() !== false`) hold
                $base_assertions = self::getNotFalseAssertions($base_conditional, $this_class_name, $source);
            } elseif ($value
                && $strict
                && self::isFunctionCallToOneOf($base_conditional, $source, ['preg_match', 'strpbrk'], 2)
            ) {
                // they never return true: the comparison says nothing
                $base_assertions = [];
            } elseif ($base_conditional instanceof PhpParser\Node\Expr\FuncCall
                && !$base_conditional->isFirstClassCallable()
            ) {
                $base_assertions = self::processFunctionCall(
                    $base_conditional,
                    $this_class_name,
                    $source,
                    $codebase,
                    !$operand_holds,
                );
            } else {
                $base_assertions = null;

                if ($source instanceof StatementsAnalyzer && $cache) {
                    $base_assertions = $source->node_data->getAssertions($base_conditional);
                }

                if ($base_assertions === null) {
                    $base_assertions = self::scrapeAssertions(
                        $base_conditional,
                        $this_class_name,
                        $source,
                        $codebase,
                        false,
                        $cache,
                        $inside_conditional,
                    );

                    if ($source instanceof StatementsAnalyzer && $cache) {
                        $source->node_data->setAssertions($base_conditional, $base_assertions);
                    }
                }
            }

            // see isSymbolExistsCheck()
            if (!$operand_holds
                && $base_conditional instanceof PhpParser\Node\Expr\FuncCall
                && self::isSymbolExistsCheck($base_conditional, $source)
            ) {
                $base_assertions = array_values(array_filter(array_map(
                    static fn(array $assertions): array => array_filter(
                        $assertions,
                        static fn(string $var_id): bool => !Context::isSymbolCheckVarId($var_id),
                        ARRAY_FILTER_USE_KEY,
                    ),
                    $base_assertions,
                )));
            }

            $if_types = $operand_holds
                ? $base_assertions
                : self::getAssertionsOfFailedCondition(
                    $base_conditional,
                    $base_assertions,
                    // a bool call is left to the formula of the comparison
                    !$value && $strict && !self::isBoolVariable($base_conditional, $source),
                    $this_class_name,
                    $source,
                );
            $if_types = self::addCallAssertion(
                $if_types,
                $has_conditional_assertions ? $call_var_id : null,
                $strict && !self::isBoolVariable($base_conditional, $source)
                    ? new IsType($value ? new TTrue() : new TFalse())
                    : ($value ? new Truthy() : new Falsy()),
                $negated,
            );
        }

        if ($strict
            && $codebase
            && $source instanceof StatementsAnalyzer
            && ($var_type = $source->node_data->getType($base_conditional))
        ) {
            // a comparison with a named flag (`$b === YES`) is no literal `=== true`
            $is_literal = self::isBoolLiteral($bool_expr);

            if ($operand_holds
                && $is_literal
                && !$codebase->config->allow_bool_to_literal_bool_comparison
                && $var_type->isSingleAtomic()
                && $var_type->hasBool()
                && !$var_type->from_docblock
                && !$conditional instanceof VirtualIdentical
                && !$conditional instanceof VirtualNotIdentical
            ) {
                IssueBuffer::maybeAdd(
                    new RedundantIdentityWithTrue(
                        'The "' . ($negated ? '!== false' : '=== true') . '" part of this comparison is redundant',
                        new CodeLocation($source, $conditional),
                    ),
                    $source->getSuppressedIssues(),
                );
            }

            self::reportNeverIdenticalValue(
                $source,
                $codebase,
                $conditional,
                $var_type,
                $value ? Type::getTrue() : Type::getFalse(),
                $is_literal ? ($value ? 'true' : 'false') : self::getConstantName($bool_expr, $value),
                $negated,
            );
        }

        /** @psalm-suppress LessSpecificReturnStatement */
        return $if_types;
    }

    /**
     * The assertion on a remembered call's own id, as one more conjunct of the call's `@psalm-assert-if-*` assertions
     *
     * @param list<array<string, non-empty-list<non-empty-list<Assertion>>>> $if_types
     * @return list<array<string, non-empty-list<non-empty-list<Assertion>>>>
     * @psalm-pure
     */
    private static function addCallAssertion(
        array $if_types,
        ?string $call_var_id,
        Assertion $assertion,
        bool $negated,
    ): array {
        if ($call_var_id === null) {
            return $if_types;
        }

        $if_types[] = [$call_var_id => [[self::withPolarity($assertion, $negated)]]];

        return $if_types;
    }

    /**
     * The assertions of an operand compared with a bool not holding. Where a call returned false, every
     * `@psalm-assert-if-false` tag holds; otherwise the negation of those of it holding, unless that leaves out tags.
     *
     * @param list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>> $base_assertions
     * @return list<array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getAssertionsOfFailedCondition(
        PhpParser\Node\Expr $operand,
        array $base_assertions,
        bool $returned_false,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        if ($operand instanceof PhpParser\Node\Expr\CallLike
            && $source instanceof StatementsAnalyzer
            && ($source->node_data->getIfFalseAssertions($operand) ?? []) !== []
        ) {
            // not with `@psalm-assert-if-true` tags: an assignment of the comparison would then lose what their
            // negation says where the call didn't return false
            if ($returned_false
                && ($source->node_data->getIfTrueAssertions($operand) ?? []) === []
                && ($if_false_types = self::getConditionalCallAssertions($operand, $this_class_name, $source)[1] ?? [])
            ) {
                // as one, as an assignment of the comparison only takes the first
                $holding = [];

                foreach ($if_false_types as $types) {
                    foreach ($types as $var_id => $anded_types) {
                        $holding[$var_id] = [...($holding[$var_id] ?? []), ...$anded_types];
                    }
                }

                return [$holding];
            }

            if (!self::isIfFalseNegatable($operand, $source)) {
                return [];
            }
        }

        return self::getNegatedAssertions($base_assertions);
    }

    /**
     * The assertions of an expression being false, from those of it being true
     *
     * @param list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>> $notif_types
     * @return list<array<string, non-empty-list<non-empty-list<Assertion>>>>
     * @psalm-pure
     */
    private static function getNegatedAssertions(array $notif_types): array
    {
        if (count($notif_types) === 1) {
            $if_types = count($notif_types[0]) === 1 ? Algebra::negateTypes($notif_types[0]) : [];

            return $if_types !== [] ? [$if_types] : [];
        }

        if (count($notif_types) !== 2) {
            return [];
        }

        // @psalm-assert-if-true and @psalm-assert-if-false for same variable in same function, e.g. array/list cases
        // @todo optionally extend this to arbitrary number of assert-if cases of multiple variables in the function
        $if_types = [];
        $check_var_assertion = null;
        $check_var = null;

        foreach ($notif_types as $notif_type) {
            foreach ($notif_type as $var => $assertions) {
                if (count($assertions) !== 1 || count($assertions[0]) !== 1) {
                    return [];
                }

                $is_not_assertion = $assertions[0][0] instanceof IsNotType;

                if ($check_var === null) {
                    $check_var_assertion = $is_not_assertion;
                    $check_var = $var;
                    continue;
                }

                // only if we have 1 IsType and 1 IsNotType assertion for same variable
                if ($check_var !== $var || $check_var_assertion === $is_not_assertion) {
                    return [];
                }
            }

            $if_types[] = Algebra::negateTypes($notif_type);
        }

        return $if_types;
    }

    /**
     * The atoms of a type, with a template replaced by the atoms of its bound, at any depth
     *
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function getAtomicsOfTemplateBounds(?Union $type, int $depth = 0): array
    {
        $atomics = [];

        foreach ($type?->getAtomicTypes() ?? [] as $atomic) {
            if ($atomic instanceof TTemplateParam && $depth < 10) {
                $atomics = [...$atomics, ...self::getAtomicsOfTemplateBounds($atomic->as, $depth + 1)];
            } else {
                $atomics[] = $atomic;
            }
        }

        return $atomics;
    }

    /**
     * Whether nothing tells if the atom can be null, false or an array: `value-of<T>`, `T[K]`, a conditional type
     *
     * @psalm-pure
     */
    private static function isOfAnUnknownKind(Atomic $atomic): bool
    {
        return !($atomic instanceof Scalar
            || $atomic instanceof TNull
            || $atomic instanceof TMixed
            || $atomic instanceof TArray
            || $atomic instanceof TKeyedArray
            || $atomic instanceof TClassStringMap
            || $atomic instanceof TIterable
            || $atomic instanceof TObject
            || $atomic instanceof TNamedObject
            || $atomic instanceof TCallable
            || $atomic instanceof TResource
            || $atomic instanceof TClosedResource
            || $atomic instanceof TNever);
    }

    /**
     * Only null, false and `[]` are loosely equal to `[]` (not '', '0', 0 or 0.0). The alternatives the type cannot
     * hold are left out, as they would make the condition look redundant.
     *
     * @return array<string, non-empty-list<non-empty-list<Assertion>>>
     * @psalm-pure
     */
    private static function getLooseEmptyArrayComparisonAssertions(
        string $var_name,
        ?Union $var_type,
        bool $negated,
    ): array {
        $atomics = self::getAtomicsOfTemplateBounds($var_type);

        // non-empty-mixed can't be null, false or an empty array
        $may_be_any = !$var_type
            || array_any(
                $atomics,
                static fn(Atomic $atomic): bool => $atomic instanceof TMixed && !$atomic instanceof TNonEmptyMixed
                    || self::isOfAnUnknownKind($atomic),
            );
        $alternatives = [];

        if ($may_be_any || array_any($atomics, static fn(Atomic $atomic): bool => $atomic instanceof TNull)) {
            $alternatives[] = new TNull();
        }

        if ($may_be_any
            || array_any(
                $atomics,
                static fn(Atomic $atomic): bool => $atomic instanceof TFalse
                    || ($atomic instanceof TBool && !$atomic instanceof TTrue)
                    || $atomic instanceof TScalar,
            )
        ) {
            $alternatives[] = new TFalse();
        }

        $may_be_array = $may_be_any
            || array_any(
                $atomics,
                static fn(Atomic $atomic): bool => $atomic instanceof TArray
                    || $atomic instanceof TKeyedArray
                    || $atomic instanceof TClassStringMap
                    || $atomic instanceof TIterable,
            );

        if ($may_be_array) {
            $alternatives[] = new TArray([Type::getArrayKey(), Type::getMixed()]);
        }

        // a value that is always truthy is never loosely equal to []
        $always_truthy = $var_type !== null && $var_type->isAlwaysTruthy();

        if ($negated) {
            if ($alternatives === []) {
                return $always_truthy ? [$var_name => [[new Truthy()]]] : [];
            }

            // the clauses would be applied one by one to the bound a type of an unknown kind resolves to, and each one
            // that removes nothing would be reported as redundant
            if (array_any($atomics, self::isOfAnUnknownKind(...))) {
                return [];
            }

            // null and false are falsy, so only an array can be truthy instead
            $clauses = array_map(
                static fn(Atomic $alternative): array => $alternative instanceof TArray
                    ? [new IsNotType($alternative), new Truthy()]
                    : [new IsNotType($alternative)],
                $alternatives,
            );

            return [$var_name => $clauses];
        }

        if ($alternatives === []) {
            return [$var_name => [[$always_truthy
                ? new Falsy()
                : new IsType(new TArray([Type::getArrayKey(), Type::getMixed()]))]]];
        }

        $clauses = [];

        if ($may_be_any
            || array_any(
                $atomics,
                static fn(Atomic $atomic): bool => !($atomic instanceof TNull
                    || $atomic instanceof TFalse
                    || $atomic instanceof TArray
                    || $atomic instanceof TKeyedArray
                    || $atomic instanceof TClassStringMap),
            )
        ) {
            $clauses[] = array_map(static fn(Atomic $alternative): IsType => new IsType($alternative), $alternatives);
        }

        // the type clause applies first, so this is checked on an array, which is empty when it can't be non-empty.
        // A type of an unknown kind may be left with null or false only, which are falsy already.
        if (($may_be_any && !array_any($atomics, self::isOfAnUnknownKind(...)))
            || array_any(
                $atomics,
                static fn(Atomic $atomic): bool => $atomic instanceof TIterable
                    || ($atomic instanceof TArray
                        ? !$atomic->isEmptyArray()
                        : $atomic instanceof TKeyedArray || $atomic instanceof TClassStringMap),
            )
        ) {
            $clauses[] = [new Falsy()];
        }

        // a type that only holds null, false or [] always equals []
        return [$var_name => $clauses ?: [[new Falsy()]]];
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getEmptyArrayComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase,
        int $empty_array_position,
        bool $negated,
    ): array {
        $if_types = [];
        $strict = self::isStrictComparison($conditional);

        [$base_conditional] = self::getOperands($conditional, $empty_array_position);

        $var_name = ExpressionIdentifier::getExtendedVarId(
            $base_conditional,
            $this_class_name,
            $source,
        );

        $var_type = $source instanceof StatementsAnalyzer ? $source->node_data->getType($base_conditional) : null;

        if ($var_name) {
            if ($strict) {
                $if_types[$var_name] = [[self::withPolarity(new NotNonEmptyCountable(), $negated)]];

                // only an array is identical to `[]`. When no part of the type can be, the comparison is reported as
                // never identical and the type is left alone
                if ($codebase
                    && $var_type
                    && !SimpleAssertionReconciler::withTemplatesAsTheirBounds($var_type)->isArray()
                    && UnionTypeComparator::canExpressionTypesBeIdentical($codebase, Type::getEmptyArray(), $var_type)
                ) {
                    $is_array = new IsType(new Atomic\TArray([Type::getArrayKey(), Type::getMixed()]));

                    if ($negated) {
                        array_unshift($if_types[$var_name][0], $is_array->getNegation());
                    } else {
                        array_unshift($if_types[$var_name], [$is_array]);
                    }
                }
            } else {
                $if_types = self::getLooseEmptyArrayComparisonAssertions($var_name, $var_type, $negated);
            }
        }

        if ($strict
            && $codebase
            && $source instanceof StatementsAnalyzer
            && $var_type
        ) {
            self::reportNeverIdenticalValue(
                $source,
                $codebase,
                $conditional,
                $var_type,
                Type::getEmptyArray(),
                'an empty array',
                $negated,
            );
        }

        return $if_types ? [$if_types] : [];
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getGettypeComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        FileSource $source,
        int $gettype_position,
        bool $negated,
    ): array {
        [$string_expr, $gettype_expr] = self::getOperands($conditional, $gettype_position);

        /** @var PhpParser\Node\Expr\FuncCall $gettype_expr */
        $argument = $gettype_expr->getArgs()[0]->value;
        $var_name = ExpressionIdentifier::getExtendedVarId(
            $argument,
            $this_class_name,
            $source,
        );

        /** @var PhpParser\Node\Scalar\String_ $string_expr */
        $type_name = $string_expr->value;

        if (!isset(ClassLikeAnalyzer::GETTYPE_TYPES[$type_name])) {
            IssueBuffer::maybeAdd(
                new UnevaluatedCode(
                    'gettype cannot return this value',
                    new CodeLocation($source, $string_expr),
                ),
                $source instanceof StatementsAnalyzer ? $source->getSuppressedIssues() : [],
            );

            return [];
        }

        $atomic = self::getGettypeAtomic($type_name);

        if ($atomic === null) {
            return [];
        }

        if ($var_name === null) {
            if ($source instanceof StatementsAnalyzer
                && ($argument_type = $source->node_data->getType($argument))
            ) {
                self::processIrreconcilableTypeCheck(
                    $argument_type,
                    new IsType($atomic),
                    $gettype_expr,
                    $source,
                    $source->getCodebase(),
                    $negated,
                );
            }

            return [];
        }

        return [[$var_name => [[self::withPolarity(new IsType($atomic), $negated)]]]];
    }

    /**
     * Classifies a string get_debug_type() is compared with
     *
     * get_debug_type() returns one of a few scalar labels or a class name, never a pseudo-type such as
     * "object" or "iterable", and never a reserved word in another case.
     *
     * @return Atomic|null|false the atomic to assert, null if there is nothing to assert,
     *                           false if get_debug_type() never returns the value
     */
    private static function getGetdebugtypeAtomic(string $type_name, ?Codebase $codebase): Atomic|null|false
    {
        if (in_array($type_name, ['null', 'bool', 'int', 'float', 'string', 'array'], true)) {
            return Atomic::create($type_name);
        }

        // an anonymous class is "Foo@anonymous", whatever it extends or implements
        if (str_ends_with($type_name, '@anonymous')) {
            return null;
        }

        $name_part = '[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*';

        if (!preg_match('/^' . $name_part . '(\\\\' . $name_part . ')*$/', $type_name)
            || ClassLikeAnalyzer::isReservedClassName($type_name, $codebase)
        ) {
            return false;
        }

        return new TNamedObject($type_name);
    }

    /**
     * What get_debug_type() returning the string says of its argument
     *
     * @return Assertion|null|false null if it says nothing, false if get_debug_type() never returns the value
     */
    private static function getGetdebugtypeAssertion(string $type_name, ?Codebase $codebase): Assertion|null|false
    {
        if ($type_name === 'class@anonymous') {
            return new IsIdentical(new TObject());
        }

        if ($type_name === 'resource (closed)') {
            return new IsType(new TClosedResource());
        }

        if (str_starts_with($type_name, 'resource (')) {
            return new IsIdentical(new TResource());
        }

        $atomic = self::getGetdebugtypeAtomic($type_name, $codebase);

        // the class get_debug_type() returns is the exact one, not a parent of it, which a final class or an enum
        // has none of
        return match (true) {
            !$atomic => $atomic,
            $atomic instanceof TNamedObject && !self::isFinalClass($codebase, $atomic->value)
                => new IsClassEqual($atomic->value),
            default => new IsType($atomic),
        };
    }

    /**
     * What an assertion on the result of `get_class($a)`, `gettype($a)` or `get_debug_type($a)` says of `$a`
     */
    public static function getAssertionOnDependedVar(
        DependentType $type,
        Assertion $assertion,
        Codebase $codebase,
    ): ?Assertion {
        $negated = $assertion instanceof IsNotIdentical || $assertion instanceof IsNotLooselyEqual;

        if (!$negated && !$assertion instanceof IsIdentical && !$assertion instanceof IsLooselyEqual) {
            return null;
        }

        $value = $assertion->getAtomicType();

        // not being identical to a variable excludes none of the values the variable may have
        if (!$value instanceof TLiteralString || ($negated && $assertion->comparand !== null)) {
            return null;
        }

        if ($type instanceof TDependentGetType) {
            $atomic = self::getGettypeAtomic($value->value);
            $var_assertion = $atomic ? new IsType($atomic) : null;
        } elseif ($type instanceof TDependentGetDebugType) {
            $var_assertion = self::getGetdebugtypeAssertion($value->value, $codebase) ?: null;
        } else {
            $var_assertion = $codebase->classlike_storage_provider->has($value->value)
                ? new IsClassEqual($value->value)
                : null;
        }

        return $var_assertion ? self::withPolarity($var_assertion, $negated) : null;
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getGetdebugtypeComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        FileSource $source,
        ?Codebase $codebase,
        int $get_debug_type_position,
        bool $negated,
    ): array {
        [$whichclass_expr, $get_debug_type_expr] = self::getOperands($conditional, $get_debug_type_position);

        /** @var PhpParser\Node\Expr\FuncCall $get_debug_type_expr */
        $argument = $get_debug_type_expr->getArgs()[0]->value;
        $var_name = ExpressionIdentifier::getExtendedVarId(
            $argument,
            $this_class_name,
            $source,
        );

        if ($whichclass_expr instanceof PhpParser\Node\Scalar\String_) {
            $type_name = $whichclass_expr->value;
        } elseif ($whichclass_expr instanceof PhpParser\Node\Expr\ClassConstFetch
            && $whichclass_expr->class instanceof PhpParser\Node\Name
            && $whichclass_expr->name instanceof PhpParser\Node\Identifier
            && strtolower($whichclass_expr->name->name) === 'class'
        ) {
            $class_keyword = strtolower($whichclass_expr->class->toString());

            if ($class_keyword === 'static') {
                // the late static binding class is not known here, so there is nothing to assert
                return [];
            }

            if ($class_keyword === 'self' || $class_keyword === 'parent') {
                $type_name = $class_keyword === 'self'
                    ? $this_class_name
                    : self::getParentClassName($this_class_name, $source);

                if ($type_name === null) {
                    return [];
                }
            } else {
                $type_name = ClassLikeAnalyzer::getFQCLNFromNameObject(
                    $whichclass_expr->class,
                    $source->getAliases(),
                );
            }
        } else {
            // a constant other than ::class says nothing about the class
            return [];
        }

        $assertion = self::getGetdebugtypeAssertion($type_name, $codebase);

        if ($assertion === false) {
            IssueBuffer::maybeAdd(
                new UnevaluatedCode(
                    'get_debug_type cannot return this value',
                    new CodeLocation($source, $whichclass_expr),
                ),
                $source instanceof StatementsAnalyzer ? $source->getSuppressedIssues() : [],
            );

            return [];
        }

        if ($assertion === null) {
            return [];
        }

        if ($var_name === null) {
            if ($assertion instanceof IsType
                && $source instanceof StatementsAnalyzer
                && ($argument_type = $source->node_data->getType($argument))
            ) {
                self::processIrreconcilableTypeCheck(
                    $argument_type,
                    $assertion,
                    $get_debug_type_expr,
                    $source,
                    $source->getCodebase(),
                    $negated,
                );
            }

            return [];
        }

        return [[$var_name => [[self::withPolarity($assertion, $negated)]]]];
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isFinalClass(?Codebase $codebase, string $class_name): bool
    {
        return $codebase !== null
            && $codebase->classlike_storage_provider->has($class_name)
            && $codebase->classlike_storage_provider->get($class_name)->final;
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getGetclassComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        StatementsAnalyzer $source,
        int $getclass_position,
        bool $negated,
    ): array {
        $if_types = [];

        [$whichclass_expr, $getclass_expr] = self::getOperands($conditional, $getclass_position);

        if ($getclass_expr instanceof PhpParser\Node\Expr\FuncCall && isset($getclass_expr->getArgs()[0])) {
            // `get_class(...$args)` is the class of the first item of $args
            $var_name = $getclass_expr->getArgs()[0]->unpack ? null : ExpressionIdentifier::getExtendedVarId(
                $getclass_expr->getArgs()[0]->value,
                $this_class_name,
                $source,
            );
        } elseif ($getclass_expr instanceof PhpParser\Node\Expr\ClassConstFetch
            && $getclass_expr->class instanceof PhpParser\Node\Expr
            && $getclass_expr->name instanceof PhpParser\Node\Identifier
            && strtolower($getclass_expr->name->name) === 'class'
        ) {
            $var_name = ExpressionIdentifier::getExtendedVarId(
                $getclass_expr->class,
                $this_class_name,
                $source,
            );
        } else {
            $var_name = '$this';
        }

        if ($whichclass_expr instanceof PhpParser\Node\Expr\ClassConstFetch
            && $whichclass_expr->class instanceof PhpParser\Node\Name
            && $whichclass_expr->name instanceof PhpParser\Node\Identifier
            && strtolower($whichclass_expr->name->name) === 'class'
        ) {
            $var_type = ClassLikeAnalyzer::getFQCLNFromNameObject(
                $whichclass_expr->class,
                $source->getAliases(),
            );

            if ($var_type === 'self' || $var_type === 'static') {
                $var_type = $this_class_name;
            } elseif ($var_type === 'parent') {
                $var_type = self::getParentClassName($this_class_name, $source);
            }

            // a missing class is reported where the class constant is analyzed
            if ($var_type && $var_name) {
                $if_types[$var_name] = [[self::withPolarity(new IsClassEqual($var_type), $negated)]];
            }
        } else {
            $type = $source->node_data->getType($whichclass_expr);

            if ($type && $var_name !== null && !$type->isSingleAtomic() && self::isLiteralClassStringUnion($type)) {
                $class_assertions = [];

                foreach ($type->getLiteralStrings() as $class_string) {
                    $class_assertions[] = new IsClassEqual($class_string->value);
                }

                // the object is of one of the classes, but not being of the class the value holds tells nothing
                if (!$negated && $class_assertions !== []) {
                    $if_types[$var_name] = [$class_assertions];
                }
            } elseif ($type && $var_name) {
                foreach ($type->getAtomicTypes() as $type_part) {
                    if ($type_part instanceof TTemplateParamClass) {
                        // compared with the class the operand holds: `!==` being false makes the object of it
                        $if_types[$var_name] = [[self::withPolarity(
                            new IsIdentical(
                                $type_part->getTemplateParam(),
                                self::getOperandId($whichclass_expr, $this_class_name, $source),
                            ),
                            $negated,
                        )]];
                    } elseif ($type->isSingleAtomic() && $type_part instanceof TLiteralClassString) {
                        $if_types[$var_name] = [[self::withPolarity(new IsClassEqual($type_part->value), $negated)]];
                    } elseif (!$negated
                        && $type->isSingleAtomic()
                        && $type_part instanceof TClassString
                        && $type_part->as_type
                    ) {
                        // the class of the object is the class-string, so the object is one of its bound; as for
                        // `instanceof $cs`, the check isn't redundant and its negation tells nothing: the object
                        // may be of another subclass of the bound
                        $if_types[$var_name] = [[new IsIdentical($type_part->as_type)]];
                    }
                }
            }
        }

        return $if_types !== [] ? [$if_types] : [];
    }

    /**
     * @param Identical|Equal|NotIdentical|NotEqual $conditional
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getTypedValueComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        StatementsAnalyzer $source,
        ?Codebase $codebase,
        int $typed_value_position,
        bool $negated,
    ): array {
        $if_types = [];

        [$other_type_expr, $var_type_expr] = self::getOperands($conditional, $typed_value_position);

        $var_name = ExpressionIdentifier::getExtendedVarId(
            $other_type_expr,
            $this_class_name,
            $source,
        );

        $other_var_name = ExpressionIdentifier::getExtendedVarId(
            $var_type_expr,
            $this_class_name,
            $source,
        );

        $var_type = $source->node_data->getType($var_type_expr);
        $other_type = $source->node_data->getType($other_type_expr);

        $identical = self::isStrictComparison($conditional)
            || ($other_type
                && $var_type
                && self::isLooseComparisonStrict(
                    $var_type,
                    $other_type,
                    $source->getCodebase()->analysis_php_version_id,
                ));

        // hasTypedValueComparison() only finds a single atomic type, not mixed, on the side of the value
        if ($var_name && $var_type) {
            $orred_types = [];
            $var_type_operand_id = $other_var_name ?? ExpressionIdentifier::getPositionId($var_type_expr);
            $value_type = ArrayAnalyzer::addHiddenIntKeyComparedWith($var_type, $other_type);

            foreach ($value_type->getAtomicTypes() as $atomic_var_type) {
                $comparand = self::getComparand($atomic_var_type, $var_type_operand_id);

                $orred_types[] = self::withPolarity(
                    $identical
                        ? new IsIdentical($atomic_var_type, $comparand)
                        : new IsLooselyEqual($atomic_var_type, $comparand),
                    $negated,
                );
            }

            $if_types[$var_name] = [$orred_types];
        }

        if (!$negated
            && $other_var_name
            && $other_type
            && !$other_type->isMixed()
            && count($other_type->getAtomicTypes()) === 1
            && $other_var_name[0] === '$' //don't try to assert on constant or other, it's too perf consuming
        ) {
            $atomic_other_type = $other_type->getSingleAtomic();
            $comparand = self::getComparand(
                $atomic_other_type,
                $var_name ?? ExpressionIdentifier::getPositionId($other_type_expr),
            );

            $if_types[$other_var_name] = [[$identical
                ? new IsIdentical($atomic_other_type, $comparand)
                : new IsLooselyEqual($atomic_other_type, $comparand)]];
        }

        if ($codebase && $other_type && $var_type && $identical) {
            self::handleParadoxicalAssertions(
                $source,
                $var_type,
                $this_class_name,
                $other_type,
                $codebase,
                $conditional,
            );
        }

        return $if_types !== [] ? [$if_types] : [];
    }

    /**
     * @param array<int, PhpParser\Node\Arg> $args
     * @param 'is_a'|'is_subclass_of' $function_id
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getIsaAssertions(
        array $args,
        string $function_id,
        StatementsAnalyzer $source,
        ?string $this_class_name,
        ?string $first_var_name,
    ): array {
        if (!isset($args[0], $args[1])) {
            return [];
        }

        $strict_subclass = $function_id === 'is_subclass_of';
        $first_arg = $args[0]->value;
        $second_arg = $args[1]->value;
        $third_arg = ($args[2] ?? null)?->value;

        if (self::isClassNameFetch($first_arg)
            && $first_arg->class instanceof PhpParser\Node\Name
            && $first_arg->class->toLowerString() === 'static'
        ) {
            $first_var_name = '$this';
        }

        if ($first_var_name === null) {
            return [];
        }

        $allow_string_certain = true;

        if ($third_arg === null) {
            $allow_string = $strict_subclass;
        } elseif ($third_arg instanceof PhpParser\Node\Expr\ConstFetch) {
            if (!self::isBoolLiteral($third_arg)) {
                return [];
            }

            $allow_string = self::isBoolLiteral($third_arg, true);
        } else {
            $third_arg_type = $source->node_data->getType($third_arg);

            if ($third_arg_type !== null && $third_arg_type->isTrue()) {
                $allow_string = true;
            } elseif ($third_arg_type !== null && $third_arg_type->isFalse()) {
                $allow_string = false;
            } else {
                $allow_string = $strict_subclass;
                $allow_string_certain = false;
            }
        }

        // a trait compared with the name of one of the classes using it
        if (($first_arg_type = $source->node_data->getType($first_arg))
            && $first_arg_type->isSingleStringLiteral()
            && $source->getSource()->getSource() instanceof TraitAnalyzer
            && $first_arg_type->getSingleStringLiteral()->value === $this_class_name
        ) {
            return [];
        }

        $classes = [];

        if ($second_arg instanceof PhpParser\Node\Scalar\String_) {
            $class_name = ltrim($second_arg->value, '\\');

            if ($class_name !== '') {
                $classes[] = new TNamedObject($class_name);
            }
        } elseif (self::isClassNameFetch($second_arg) && $second_arg->class instanceof PhpParser\Node\Name) {
            $class_name = match ($second_arg->class->getParts()) {
                ['static'], ['self'] => $this_class_name,
                ['parent'] => self::getParentClassName($this_class_name, $source),
                default => ClassLikeAnalyzer::getFQCLNFromNameObject($second_arg->class, $source->getAliases()),
            };

            if ($class_name !== null) {
                $classes[] = new TNamedObject($class_name, $second_arg->class->getParts() === ['static']);
            }
        } else {
            foreach ($source->node_data->getType($second_arg)?->getAtomicTypes() ?? [] as $atomic_type) {
                if ($atomic_type instanceof TTemplateParamClass) {
                    $classes[] = $atomic_type;
                }
            }
        }

        return $classes === [] ? [] : [[$first_var_name => array_map(
            static fn(TNamedObject|TTemplateParamClass $class): array => [
                new IsAClass($class, $allow_string, $strict_subclass, $allow_string_certain),
            ],
            $classes,
        )]];
    }

    /**
     * What identifies the value of an operand: its id, or else where it is
     */
    private static function getOperandId(
        PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        StatementsAnalyzer $source,
    ): string {
        return ExpressionIdentifier::getExtendedVarId($expr, $this_class_name, $source)
            ?? ExpressionIdentifier::getPositionId($expr);
    }

    /**
     * The variable an operand compared with an integer is: `$a++` and `$a--` compare the value `$a` had before, so
     * when it is an integer, what `$a` holds afterwards is compared with the integer shifted by one. A variable the
     * operand evaluated after it writes (`$a < ($a = 10)`) no longer holds the compared value.
     */
    private static function getComparedVarId(
        PhpParser\Node\Expr $operand,
        ?PhpParser\Node\Expr $later_operand,
        ?string $this_class_name,
        FileSource $source,
        int &$compared_value,
    ): ?string {
        $shift = 0;

        if ($operand instanceof PhpParser\Node\Expr\PostInc || $operand instanceof PhpParser\Node\Expr\PostDec) {
            $shift = $operand instanceof PhpParser\Node\Expr\PostInc ? 1 : -1;

            if (!$source instanceof StatementsAnalyzer
                || !($old_type = $source->node_data->getType($operand))
                || !$old_type->isInt()
                || $compared_value === ($shift === 1 ? PHP_INT_MAX : PHP_INT_MIN)
            ) {
                return null;
            }

            $operand = $operand->var;
        }

        $var_id = ExpressionIdentifier::getExtendedVarId($operand, $this_class_name, $source);

        if ($var_id === null) {
            return null;
        }

        if ($later_operand !== null) {
            $written_var_ids = FormulaGenerator::getAssignedVarIds(
                $later_operand,
                $this_class_name,
                $source instanceof StatementsAnalyzer ? $source->node_data : null,
            );

            $root_var_id = ExpressionIdentifier::getRootVarId(
                ExpressionIdentifier::getVariableHoldingValue($operand),
                $this_class_name,
                $source,
            );

            if ($root_var_id === null ? $written_var_ids !== [] : isset($written_var_ids[$root_var_id])) {
                return null;
            }
        }

        $compared_value += $shift;

        return $var_id;
    }

    /**
     * The operand a value compared with an operand of this type is identical to, unless the type has a single value
     * and says it all: two comparisons with different values of the same type are not each other's negation
     *
     * @psalm-pure
     */
    public static function getComparand(Atomic $type, string $operand_id): ?string
    {
        return AtomicKind::isSingleValue($type) ? null : $operand_id;
    }

    /**
     * @psalm-pure
     */
    private static function hasSingleValue(Union $type): bool
    {
        return $type->isSingleAtomic() && AtomicKind::isSingleValue($type->getSingleAtomic());
    }

    /**
     * @param Union $type the intersection of the types of both operands
     * @param bool $may_be_outside whether the operand may have a value out of the intersection, with no assertion on
     *  the operand itself to say it does not
     * @return non-empty-list<IsIdentical>
     * @psalm-pure
     */
    private static function getIdenticalAssertions(Union $type, string $operand_id, bool $may_be_outside): array
    {
        $assertions = [];

        // of several values, the operand is only one: not being identical to it, the value may be any other one
        $has_several_values = $may_be_outside || count($type->getAtomicTypes()) > 1;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $assertions[] = new IsIdentical(
                $atomic_type,
                $has_several_values ? $operand_id : self::getComparand($atomic_type, $operand_id),
            );
        }

        return $assertions;
    }

    /**
     * @param 'preg_match'|'filter_var'|'strpbrk' $function_id
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getCharacterCheckAssertions(
        PhpParser\Node\Expr\FuncCall $expr,
        string $function_id,
        StatementsAnalyzer $source,
        ?string $this_class_name,
    ): array {
        return match ($function_id) {
            'preg_match' => self::getPatternMatchAssertions($expr, $source, $this_class_name),
            'filter_var' => self::getValidatedValueAssertions($expr->getArgs(), $source, $this_class_name, false),
            'strpbrk' => self::getStrpbrkAssertions($expr->getArgs(), $source, $this_class_name, false),
        };
    }

    /**
     * What a call that can return something falsy but false says where it doesn't return false
     *
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getNotFalseAssertions(
        PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        if ((!$expr instanceof PhpParser\Node\Expr\FuncCall
                && !$expr instanceof PhpParser\Node\Expr\MethodCall
                && !$expr instanceof PhpParser\Node\Expr\StaticCall)
            || $expr->isFirstClassCallable()
        ) {
            return [];
        }

        $function_id = $expr instanceof PhpParser\Node\Expr\FuncCall
            ? self::getCalledFunctionId($expr, $source)
            : null;

        if ($source instanceof StatementsAnalyzer && ($function_id === 'filter_var' || $function_id === 'strpbrk')) {
            return $function_id === 'strpbrk'
                ? self::getStrpbrkAssertions($expr->getArgs(), $source, $this_class_name, true)
                : self::getValidatedValueAssertions($expr->getArgs(), $source, $this_class_name, true);
        }

        return self::processCustomAssertion($expr, $this_class_name, $source);
    }

    /**
     * A string matching a pattern anchored at both ends holds only the characters it allows, so it can't carry some
     * taints (see PatternCharacters). Where it matched, `$matches` holds the groups of the pattern (see PatternGroups).
     *
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getPatternMatchAssertions(
        PhpParser\Node\Expr\FuncCall $expr,
        StatementsAnalyzer $source,
        ?string $this_class_name,
        bool $negated = false,
    ): array {
        $args = $expr->getArgs();
        $pattern_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 0, 'pattern', stop_at_unpack: false);
        $subject_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 1, 'subject', stop_at_unpack: false);

        if ($pattern_arg === null || $subject_arg === null) {
            return [];
        }

        $pattern_type = $source->node_data->getType($pattern_arg->value);

        if ($pattern_type === null || !$pattern_type->isSingleStringLiteral()) {
            return [];
        }

        $pattern = $pattern_type->getSingleStringLiteral()->value;
        $matches_assertions = self::getMatchedGroupsAssertions($expr, $pattern, $source, $this_class_name, $negated);

        // from an offset, the start of the subject isn't matched
        if (self::hasNonZeroOffsetArg($expr, $source)) {
            return $matches_assertions === [] ? [] : [$matches_assertions];
        }

        $removed_taints = PatternCharacters::getTaintsRemoved($pattern)
            | PatternCharacters::getTaintsRemovedByStart($pattern);
        $whole_removed_taints = PatternCharacters::getTaintsRemovedWhileWhole($pattern) & ~$removed_taints;
        $subject_var_id = self::getStringFormVarId($subject_arg->value, $this_class_name, $source);

        $assertions = [];
        if (($removed_taints !== 0 || $whole_removed_taints !== 0) && $subject_var_id !== null) {
            $assertions[$subject_var_id] = [[
                new MatchesPattern($removed_taints, $negated, null, $whole_removed_taints),
            ]];
        }

        if ($assertions === []) {
            $assertions = self::getNoMatchAssertions($expr, $source, $this_class_name, !$negated, false)[0] ?? [];
        }

        // the host of a URL matching a list of hosts
        $url_assertion = UrlHosts::getAssertion($source, $pattern, $subject_arg->value, $negated);
        if ($url_assertion !== null) {
            $assertions[$url_assertion[0]] = [[$url_assertion[1]]];
        }

        $assertions = [...$assertions, ...$matches_assertions];

        return $assertions === [] ? [] : [$assertions];
    }

    /**
     * A string in which preg_match() finds no character of a class (`/[^a-z0-9]/`, `/[<>"']/`) can't carry the taints
     * that need one
     *
     * @param bool $negated whether the assertion is of a match, which says nothing
     * @param bool $is_zero whether preg_match() is known not to return false, as it does for invalid UTF-8, and for an
     *                      array before PHP 8
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getNoMatchAssertions(
        PhpParser\Node\Expr\FuncCall $expr,
        StatementsAnalyzer $source,
        ?string $this_class_name,
        bool $negated,
        bool $is_zero,
    ): array {
        $args = $expr->getArgs();
        $pattern_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 0, 'pattern', stop_at_unpack: false);
        $subject_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 1, 'subject', stop_at_unpack: false);
        $pattern_type = $pattern_arg !== null ? $source->node_data->getType($pattern_arg->value) : null;

        if ($subject_arg === null
            || $pattern_type?->isSingleStringLiteral() !== true
            || $pattern_type->isFromTypeVariable()
            || self::hasNonZeroOffsetArg($expr, $source)
        ) {
            return [];
        }

        $pattern = $pattern_type->getSingleStringLiteral()->value;

        return self::getAssertionsOfHeldCharacters(
            $is_zero
                || preg_match('/u[a-zA-Z]*$/D', $pattern) !== 1
                ? PatternCharacters::getCharactersOfTextWithout($pattern)
                : null,
            $subject_arg->value,
            $source,
            $this_class_name,
            $negated,
        );
    }

    /**
     * strpbrk() returns false for a string that holds none of the characters
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param bool $not_false whether the result is known not to be false, rather than to be truthy
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getStrpbrkAssertions(
        array $args,
        StatementsAnalyzer $source,
        ?string $this_class_name,
        bool $not_false,
    ): array {
        $string_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 0, 'string');
        $characters_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 1, 'characters');
        $characters_type = $characters_arg !== null ? $source->node_data->getType($characters_arg->value) : null;

        if ($string_arg === null
            || $characters_type?->isSingleStringLiteral() !== true
            || $characters_type->isFromTypeVariable()
        ) {
            return [];
        }

        $characters = $characters_type->getSingleStringLiteral()->value;

        return self::getAssertionsOfHeldCharacters(
            // what is found can be the falsy '0'
            $not_false
                || !str_contains($characters, '0')
                ? count_chars($characters, 4)
                : null,
            $string_arg->value,
            $source,
            $this_class_name,
            true,
        );
    }

    /**
     * @param ?string $characters the only ones the value can hold, if known
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getAssertionsOfHeldCharacters(
        ?string $characters,
        PhpParser\Node\Expr $value,
        StatementsAnalyzer $source,
        ?string $this_class_name,
        bool $negated,
    ): array {
        // before PHP 8, preg_match() returns false and strpbrk() null for an array, instead of throwing
        if ($characters === null || $source->getCodebase()->analysis_php_version_id < 8_00_00) {
            return [];
        }

        $removed_taints = PatternCharacters::getTaintsOfTextNotIn($characters);
        $var_id = $removed_taints !== 0 ? self::getStringFormVarId($value, $this_class_name, $source) : null;

        return $var_id === null ? [] : [[$var_id => [[new MatchesPattern($removed_taints, $negated)]]]];
    }

    /**
     * A string filter_var() validates as an IP or MAC address, a number or a bool holds few characters. As it trims
     * numbers and bools, these can have a line break around them.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param bool $not_false whether the result is known not to be false, rather than to be truthy
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getValidatedValueAssertions(
        array $args,
        StatementsAnalyzer $source,
        ?string $this_class_name,
        bool $not_false,
    ): array {
        $value_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 0, 'value', stop_at_unpack: false);
        $filter_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 1, 'filter', stop_at_unpack: false);
        $options_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 2, 'options', stop_at_unpack: false);
        $filter_type = $filter_arg !== null ? $source->node_data->getType($filter_arg->value) : null;

        if ($value_arg === null
            || array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack)
            || $filter_type === null
            || !$filter_type->isSingleIntLiteral()
            || $filter_type->isFromTypeVariable()
            || ($options_arg !== null
                && !self::failsOnInvalidValues($source->node_data->getType($options_arg->value), $not_false))
        ) {
            return [];
        }

        $filter = $filter_type->getSingleIntLiteral()->value;

        // `1'000` is a float with FILTER_FLAG_ALLOW_THOUSAND
        if ($filter === FILTER_VALIDATE_FLOAT && $options_arg !== null) {
            return [];
        }

        $removed_taints = match ($filter) {
            FILTER_VALIDATE_IP, FILTER_VALIDATE_MAC => PatternCharacters::getTaintsRemoved('/^[0-9a-fA-F.:-]+$/D')
                | TaintKind::INPUT_SHELL,
            FILTER_VALIDATE_INT,
            FILTER_VALIDATE_FLOAT,
            FILTER_VALIDATE_BOOLEAN => (new Union([new Atomic\TNumericString()]))
                ->getTaintsToRemove($source->getCodebase()->getInputTaints()),
            default => 0,
        };
        $var_id = self::getStringFormVarId($value_arg->value, $this_class_name, $source);

        return $removed_taints === 0 || $var_id === null
            ? []
            : [[$var_id => [[new MatchesPattern($removed_taints)]]]];
    }

    /**
     * Whether filter_var() returns false for an invalid value with these options, or null where it only has to be
     * falsy: not a default value, nor an array of the results for each item of the value
     *
     * @psalm-pure
     */
    private static function failsOnInvalidValues(?Union $options_type, bool $not_false): bool
    {
        if ($options_type?->isSingleIntLiteral() === true) {
            return ($options_type->getSingleIntLiteral()->value
                & (FILTER_REQUIRE_ARRAY | FILTER_FORCE_ARRAY | ($not_false ? FILTER_NULL_ON_FAILURE : 0))) === 0;
        }

        $shape = $options_type?->isSingleAtomic() === true ? $options_type->getSingleAtomic() : null;

        if (!$shape instanceof TKeyedArray || $shape->fallback_params !== null) {
            return false;
        }

        $flags_type = $shape->properties['flags'] ?? null;
        $filter_options_type = $shape->properties['options'] ?? null;
        $filter_options = $filter_options_type?->isSingleAtomic() === true
            ? $filter_options_type->getSingleAtomic()
            : null;

        return ($flags_type === null
                || ($flags_type->isSingleIntLiteral() && self::failsOnInvalidValues($flags_type, $not_false)))
            && ($filter_options_type === null
                || ($filter_options instanceof TKeyedArray
                    && $filter_options->fallback_params === null
                    && !isset($filter_options->properties['default'])));
    }

    /**
     * @return array<string, non-empty-list<non-empty-list<Assertion>>>
     */
    private static function getCtypeAssertions(
        PhpParser\Node\Expr $argument,
        string $pattern,
        StatementsAnalyzer $source,
        ?string $this_class_name,
    ): array {
        $var_id = self::getStringFormVarId($argument, $this_class_name, $source);

        if ($var_id === null) {
            return [];
        }

        return [$var_id => [[new MatchesPattern(PatternCharacters::getTaintsRemoved($pattern))]]];
    }

    /**
     * @return array<string, non-empty-list<non-empty-list<Assertion>>>
     */
    private static function getMatchedGroupsAssertions(
        PhpParser\Node\Expr\FuncCall $expr,
        string $pattern,
        StatementsAnalyzer $source,
        ?string $this_class_name,
        bool $negated,
    ): array {
        $args = $expr->getArgs();
        $matches_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 2, 'matches');
        $flags_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 3, 'flags', stop_at_unpack: false);

        if ($matches_arg === null) {
            return [];
        }

        $flags = 0;
        if ($flags_arg !== null) {
            $flags_type = $source->node_data->getType($flags_arg->value);

            if ($flags_type === null || !$flags_type->isSingleIntLiteral()) {
                return [];
            }

            $flags = $flags_type->getSingleIntLiteral()->value;
        }

        $matches_var_id = ExpressionIdentifier::getExtendedVarId($matches_arg->value, $this_class_name, $source);

        if ($matches_var_id === null) {
            return [];
        }

        $matches = PatternGroups::getMatches($pattern, $flags);

        return $matches === null
            ? []
            : [$matches_var_id => [[self::withPolarity(new IsType($matches), $negated)]]];
    }

    /**
     * A URL starting with a literal such as `https://` or `/` has a scheme the rest of it can't choose
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getUrlStartAssertions(
        array $args,
        StatementsAnalyzer $source,
        ?string $this_class_name,
    ): array {
        $haystack_arg = $args[0] ?? null;
        $needle_arg = $args[1] ?? null;
        $needle_type = $needle_arg ? $source->node_data->getType($needle_arg->value) : null;

        if ($haystack_arg === null
            || $needle_arg === null
            || $needle_type === null
            || !$needle_type->allStringLiterals()
        ) {
            return [];
        }

        foreach ($needle_type->getLiteralStrings() as $needle) {
            if (!StringContext::fixesUrlScheme($needle->value)) {
                return [];
            }
        }

        $haystack_var_id = self::getStringFormVarId($haystack_arg->value, $this_class_name, $source);

        return $haystack_var_id === null
            ? []
            : [[$haystack_var_id => [[new MatchesPattern(TaintKind::INPUT_URL_SCHEME)]]]];
    }

    /**
     * The assertion that a canonical path starts with a directory (`strpos($path, '/var/app/') === 0`), or none
     *
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getCanonicalPathPrefixAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        StatementsAnalyzer $source,
        bool $negated,
    ): array {
        // `strpos() == 0` is also true when it didn't find the prefix (false)
        if (!self::isStrictComparison($conditional)) {
            return [];
        }

        foreach (self::getComparedOperands($conditional) as [$call, , $zero]) {
            $call = self::withoutErrorSuppress($call);

            if ($zero instanceof PhpParser\Node\Scalar\Int_
                && $zero->value === 0
                && self::isFunctionCallToOneOf($call, $source, ['strpos'])
            ) {
                return CanonicalPaths::getAssertions($source, $call->getArgs(), $negated);
            }
        }

        return [];
    }

    /**
     * Whether $expr can be falsy other than by being false, so that comparing it to false strictly doesn't tell
     * whether it is truthy
     *
     * @psalm-capabilities read-props
     */
    private static function canBeFalsyButNotFalse(PhpParser\Node\Expr $expr, FileSource $source): bool
    {
        $type = $source instanceof StatementsAnalyzer ? $source->node_data->getType($expr) : null;

        foreach ($type?->getAtomicTypes() ?? [] as $atomic) {
            if (!($atomic instanceof TBool && !$atomic instanceof TTrue) && !$atomic->isTruthy()) {
                return true;
            }
        }

        return false;
    }

    /**
     * What `preg_match(...) === 1` or `1 !== preg_match(...)` say, which tell whether it matched, or the same with 0,
     * which tell whether it didn't; null for another comparison, or one with 0 that says nothing
     *
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>|null
     */
    private static function getComparedPatternMatchAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        StatementsAnalyzer $source,
        bool $negated,
    ): ?array {
        foreach (self::getComparedOperands($conditional) as [$call, , $int]) {
            $call = self::withoutErrorSuppress($call);

            if (!$int instanceof PhpParser\Node\Scalar\Int_
                || !self::isFunctionCallToOneOf($call, $source, ['preg_match'], 2)
            ) {
                continue;
            }

            if ($int->value === 1) {
                return self::getPatternMatchAssertions($call, $source, $this_class_name, $negated);
            }

            if ($int->value === 0) {
                $is_strict = self::isStrictComparison($conditional);
                $assertions = self::getNoMatchAssertions($call, $source, $this_class_name, $negated, $is_strict);

                return $assertions !== [] ? $assertions : null;
            }
        }

        return null;
    }

    /**
     * Whether the comparison is `preg_match(...) !== 1` or `1 !== preg_match(...)`, which holds where it didn't match
     */
    public static function isPatternMismatchComparison(BinaryOp $conditional, FileSource $source): bool
    {
        if (!$conditional instanceof BinaryOp\NotIdentical) {
            return false;
        }

        foreach (self::getComparedOperands($conditional) as [$call, , $int]) {
            if ($int instanceof PhpParser\Node\Scalar\Int_
                && $int->value === 1
                && self::isFunctionCallToOneOf(self::withoutErrorSuppress($call), $source, ['preg_match'], 2)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether preg_match() is given an offset the analysis can't tell is 0
     *
     * @psalm-capabilities read-props
     */
    private static function hasNonZeroOffsetArg(PhpParser\Node\Expr\FuncCall $expr, StatementsAnalyzer $source): bool
    {
        foreach ($expr->getArgs() as $offset => $arg) {
            if ($arg->unpack) {
                return true;
            }

            if ($arg->name !== null ? $arg->name->name === 'offset' : $offset === 4) {
                $type = $source->node_data->getType($arg->value);

                return $type === null || !$type->isSingleIntLiteral() || $type->getSingleIntLiteral()->value !== 0;
            }
        }

        return false;
    }

    /**
     * The id of the variable $expr is, or casts to a string: a scalar or null, whose string form is its value
     * where it can carry taints
     */
    private static function getStringFormVarId(
        PhpParser\Node\Expr $expr,
        ?string $this_class_name,
        StatementsAnalyzer $source,
    ): ?string {
        $expr = self::withoutErrorSuppress($expr);

        if ($expr instanceof PhpParser\Node\Expr\Cast\String_) {
            $type = $source->node_data->getType($expr->expr);

            if ($type === null) {
                return null;
            }

            foreach ($type->getAtomicTypes() as $atomic) {
                if (!$atomic instanceof Scalar && !$atomic instanceof TNull) {
                    return null;
                }
            }

            $expr = self::withoutErrorSuppress($expr->expr);
        }

        return ExpressionIdentifier::getExtendedVarId($expr, $this_class_name, $source);
    }

    /**
     * The expression whose value `@$expr` is, but for one that reads an item or a property: the `@` says that it may be
     * missing, whatever its docblock says
     */
    private static function withoutErrorSuppress(PhpParser\Node\Expr $expr): PhpParser\Node\Expr
    {
        if (!$expr instanceof PhpParser\Node\Expr\ErrorSuppress) {
            return $expr;
        }

        $may_be_missing = (new PhpParser\NodeFinder())->findFirst(
            $expr->expr,
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\ArrayDimFetch
                || $node instanceof PhpParser\Node\Expr\PropertyFetch
                || $node instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                || $node instanceof PhpParser\Node\Expr\StaticPropertyFetch,
        ) !== null;

        return $may_be_missing ? $expr : self::withoutErrorSuppress($expr->expr);
    }

    /**
     * The variable cast to a string an in_array() check is given as its needle (`in_array((string) $x, ["ls"])`),
     * if only a string has the string form of each value it can find. Its value is then the one found.
     */
    private static function getStringCastNeedleVarId(
        PhpParser\Node\Expr\FuncCall $expr,
        StatementsAnalyzer $source,
        ?string $this_class_name,
    ): ?string {
        $args = $expr->getArgs();

        if (!isset($args[0], $args[1]) || !$args[0]->value instanceof PhpParser\Node\Expr\Cast\String_) {
            return null;
        }

        $needle = $args[0]->value->expr;
        $needle_type = $source->node_data->getType($needle);
        $haystack_type = $source->node_data->getType($args[1]->value);

        if ($needle_type === null || $haystack_type === null) {
            return null;
        }

        foreach ($haystack_type->getAtomicTypes() as $haystack) {
            if (!$haystack instanceof TKeyedArray || $haystack->fallback_params !== null) {
                return null;
            }

            foreach ($haystack->getGenericValueType()->getAtomicTypes() as $value) {
                if (!$value instanceof TLiteralString) {
                    return null;
                }

                foreach ($needle_type->getAtomicTypes() as $atomic) {
                    if (self::mayBeNonStringWithStringForm($atomic, $value->value) !== false) {
                        return null;
                    }
                }
            }
        }

        return ExpressionIdentifier::getExtendedVarId($needle, $this_class_name, $source);
    }

    /**
     * Whether a value of $atomic that isn't a string may have $string as its string form, null if its string form
     * isn't known
     *
     * @psalm-pure
     */
    private static function mayBeNonStringWithStringForm(Atomic $atomic, string $string): ?bool
    {
        $numeric = is_numeric($string) || in_array($string, ['INF', '-INF', 'NAN'], true);

        return match (true) {
            $atomic instanceof TString => false,
            $atomic instanceof TInt,
            $atomic instanceof TFloat,
            $atomic instanceof TNumeric,
            $atomic instanceof TArrayKey => $numeric,
            $atomic instanceof TBool => $string === '1' || $string === '',
            $atomic instanceof TNull => $string === '',
            $atomic instanceof TScalar => $numeric || $string === '1' || $string === '',
            $atomic instanceof TArray,
            $atomic instanceof TKeyedArray,
            $atomic instanceof TClassStringMap => $string === 'Array',
            default => null,
        };
    }

    /**
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getInarrayAssertions(
        PhpParser\Node\Expr\FuncCall $expr,
        StatementsAnalyzer $source,
        ?string $this_class_name,
    ): array {
        $args = $expr->getArgs();
        $has_unpack = array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack);

        $needle_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 0, 'needle');
        $haystack_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 1, 'haystack');

        if ($needle_arg === null || $haystack_arg === null) {
            return [];
        }

        $strict_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 2, 'strict');
        $strict = null;

        if ($strict_arg !== null) {
            $strict_type = $source->node_data->getType($strict_arg->value);

            if ($strict_type !== null) {
                if ($strict_type->isTrue()) {
                    $strict = true;
                } elseif ($strict_type->isFalse()) {
                    $strict = false;
                }
            } elseif ($strict_arg->value instanceof PhpParser\Node\Expr\ConstFetch) {
                $const_name = $strict_arg->value->name->toLowerString();
                if ($const_name === 'true') {
                    $strict = true;
                } elseif ($const_name === 'false') {
                    $strict = false;
                }
            }
        } elseif (!$has_unpack) {
            $strict = false;
        }

        if ($strict === null) {
            return [];
        }

        $first_arg = $needle_arg->value;
        $haystack_expr = $haystack_arg->value;

        $second_arg_type = $source->node_data->getType($haystack_expr);

        if ($second_arg_type === null) {
            return [];
        }

        $needle_type = $source->node_data->getType($first_arg);
        $strict = $strict
            || ($first_arg instanceof PhpParser\Node\Expr\Variable
                && self::isConstantHaystack($haystack_expr)
                && self::isLooseSearchStrict($needle_type, $second_arg_type));

        $first_var_name = ExpressionIdentifier::getExtendedVarId($first_arg, $this_class_name, $source)
            ?? ($strict ? self::getStringCastNeedleVarId($expr, $source, $this_class_name) : null);

        $haystack_var_name = ExpressionIdentifier::getExtendedVarId($haystack_expr, $this_class_name, $source);
        $needle_singleton = $needle_type !== null ? self::getInArraySingletonNeedle($needle_type) : null;
        $is_array_template = $second_arg_type->isSingleAtomic()
            && self::isArrayTemplate($second_arg_type->getSingleAtomic());

        // When the needle is a single known value, assert on the haystack alone so negating the call yields
        // a single-variable clause that narrows the haystack's element type.
        if ($needle_singleton !== null
            && $haystack_var_name !== null
            && $haystack_var_name !== $first_var_name
            && (!$strict
                || $first_var_name === null
                || $first_arg instanceof PhpParser\Node\Expr\ClassConstFetch
                || !$is_array_template)
        ) {
            return [[$haystack_var_name => [[new HasArrayValue($needle_singleton, $strict)]]]];
        }

        // the assertions on the needle already say it (see Algebra::getTruthsFromFormula())
        $non_empty_haystack = $haystack_var_name !== null
            && $second_arg_type->isArray()
            && !$second_arg_type->isEmptyArray()
            ? [[$haystack_var_name => [[new NonEmptyCountable(false)]]]]
            : [];

        if (!$strict) {
            return $non_empty_haystack;
        }

        // the labels of a group of `switch ($a ?? D)` that doesn't hold `D`, see SwitchCaseAnalyzer
        if ($first_arg instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            && $expr->getAttribute('switchCaseCondition')
        ) {
            $first_arg = $first_arg->left;
            $var_id = ExpressionIdentifier::getExtendedVarId($first_arg, $this_class_name, $source);
            $assertions = self::getInArrayNeedleAssertions(
                $source->node_data->getType($first_arg),
                $second_arg_type,
                null,
                $source->getCodebase(),
            );

            return $var_id !== null && $assertions !== []
                ? [[$var_id => [[new IsEqualIsset()], $assertions]]]
                : [];
        }

        $if_types = [];

        if ($first_var_name !== null
            && $first_var_name !== ''
            && !$first_arg instanceof PhpParser\Node\Expr\ClassConstFetch
        ) {
            $haystack = self::getOperandId($haystack_expr, $this_class_name, $source);

            $haystack_template = $is_array_template ? $second_arg_type->getSingleAtomic() : null;

            if ($haystack_template instanceof TTemplateParam) {
                $value_of_type = new Union([new TTemplateValueOf(
                    $haystack_template->param_name,
                    $haystack_template->defining_class,
                    new Union([$haystack_template]),
                )]);

                // the values of two templates can't be intersected
                if ($needle_type !== null
                    && Type::intersectUnionTypes($value_of_type, $needle_type, $source->getCodebase()) !== null
                ) {
                    $if_types[$first_var_name] = [[new InArray($value_of_type, $haystack)]];
                }
            } else {
                $assertions = self::getInArrayNeedleAssertions(
                    $needle_type,
                    $second_arg_type,
                    $haystack,
                    $source->getCodebase(),
                );

                if ($assertions !== []) {
                    $if_types[$first_var_name] = [$assertions];
                }
            }
        }

        return $if_types !== [] ? [$if_types] : $non_empty_haystack;
    }

    /**
     * Whether the code tells all that the haystack holds: a constant, or an array of literals and constants
     *
     * @psalm-mutation-free
     */
    private static function isConstantHaystack(PhpParser\Node\Expr $haystack): bool
    {
        return $haystack instanceof PhpParser\Node\Expr\ClassConstFetch
            || $haystack instanceof PhpParser\Node\Expr\ConstFetch
            || $haystack instanceof PhpParser\Node\Scalar\String_
            || $haystack instanceof PhpParser\Node\Scalar\Int_
            || ($haystack instanceof PhpParser\Node\Expr\Array_ && array_all(
                $haystack->items,
                static fn(PhpParser\Node\ArrayItem $item): bool => self::isConstantHaystack($item->value),
            ));
    }

    /**
     * Whether `==` finds in the haystack what `===` does: `==` compares two strings as numbers only if both are
     * numeric, and an array never equals a string
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function isLooseSearchStrict(?Union $needle_type, Union $haystack_type): bool
    {
        if ($needle_type === null || $needle_type->isFromTypeVariable() || $haystack_type->isFromTypeVariable()) {
            return false;
        }

        foreach ($needle_type->getAtomicTypes() as $needle_atomic) {
            if (!$needle_atomic instanceof TString
                && !$needle_atomic instanceof TArray
                && !$needle_atomic instanceof TKeyedArray
            ) {
                return false;
            }
        }

        foreach ($haystack_type->getAtomicTypes() as $haystack_atomic) {
            $value_type = match (true) {
                $haystack_atomic instanceof TKeyedArray => $haystack_atomic->getGenericValueType(),
                $haystack_atomic instanceof TArray => $haystack_atomic->type_params[1],
                default => null,
            };

            if ($value_type === null || !$value_type->allStringLiterals()) {
                return false;
            }

            foreach ($value_type->getLiteralStrings() as $literal) {
                if (is_numeric($literal->value)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * What a value strictly found in the haystack can be. The negation excludes the values that each of the arrays the
     * haystack can be always holds: any other value may be missing from it.
     *
     * @return list<Assertion>
     */
    private static function getInArrayNeedleAssertions(
        ?Union $needle_type,
        Union $haystack_type,
        ?string $haystack,
        Codebase $codebase,
    ): array {
        $value_type = null;
        $always_held_values = null;
        $has_only_shapes = true;

        foreach ($haystack_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                $array_value_type = $atomic_type->getGenericValueType();
                $has_only_shapes = $has_only_shapes && $atomic_type->fallback_params === null;

                foreach ($atomic_type->getDisjointShapes() as $shape) {
                    $held_values = [];

                    foreach ($shape->properties as $property) {
                        $held_value = $property->possibly_undefined ? null : self::getInArraySingletonNeedle($property);

                        if ($held_value !== null) {
                            $held_values[IsType::getTypeKey($held_value)] = true;
                        }
                    }

                    $always_held_values = $always_held_values === null
                        ? $held_values
                        : array_intersect_key($always_held_values, $held_values);
                }
            } elseif ($atomic_type instanceof TArray) {
                $array_value_type = $atomic_type->type_params[1];
                $has_only_shapes = false;
                $always_held_values = [];
            } elseif (AtomicKind::isNeverArray($atomic_type)) {
                continue;
            } else {
                return [];
            }

            $value_type = Type::combineUnionTypes($array_value_type, $value_type);
        }

        if ($value_type === null
            || $value_type->isUnionEmpty()
            || $value_type->isMixed()
            || (!$has_only_shapes && $value_type->hasTemplate())
        ) {
            return [];
        }

        // the type of the values has one `bool` for the two
        if (isset($always_held_values['true'], $always_held_values['false'])) {
            $always_held_values['bool'] = true;
        }

        $held_types = [];
        $assertions = [];
        $needle_can_be_any_value = true;

        foreach ($value_type->getAtomicTypes() as $atomic_value_type) {
            if (!isset($always_held_values[IsType::getTypeKey($atomic_value_type)])) {
                continue;
            }

            $held_types[] = $atomic_value_type;
            $assertions[] = $atomic_value_type instanceof TBool || $atomic_value_type instanceof TNull
                ? new IsType($atomic_value_type)
                : new IsIdentical($atomic_value_type);
            $needle_can_be_any_value = $needle_can_be_any_value
                && ($needle_type === null
                    || UnionTypeComparator::canExpressionTypesBeIdentical(
                        $codebase,
                        $needle_type,
                        new Union([$atomic_value_type]),
                    ));
        }

        // the negations of separate assertions are checked one by one: each has to be possible
        return $needle_can_be_any_value && count($assertions) === count($value_type->getAtomicTypes())
            ? $assertions
            : [new InArray($value_type, $haystack, $held_types !== [] ? new Union($held_types) : null)];
    }

    /**
     * A needle type that stands for a single runtime value (excluding NAN, which never equals itself).
     *
     * @psalm-pure
     */
    private static function getInArraySingletonNeedle(Union $needle_type): ?Atomic
    {
        if (count($needle_type->getAtomicTypes()) !== 1) {
            return null;
        }

        $atomic = $needle_type->getSingleAtomic();

        return AtomicKind::isSingleValue($atomic) && !($atomic instanceof TLiteralFloat && is_nan($atomic->value))
            ? $atomic
            : null;
    }

    /**
     * @psalm-assert-if-true TTemplateParam $atomic_type
     * @psalm-pure
     */
    private static function isArrayTemplate(?Atomic $atomic_type): bool
    {
        return $atomic_type instanceof TTemplateParam
            && array_all(
                $atomic_type->as->getAtomicTypes(),
                static fn(Atomic $as): bool => $as instanceof TArray || $as instanceof TKeyedArray,
            );
    }

    /**
     * What a key that exists in an array as an int is: the int, or the string that PHP casts to it, whichever the type
     * of the value looked up can be. Another value (`true`, `1.0`) matches it too, so any other type keeps the loose
     * comparison, but for null, which only finds the key ''
     *
     * @return list<Assertion>
     * @psalm-pure
     */
    private static function getIntKeyAssertions(TLiteralInt|TLiteralString $key, Union $looked_up_type): array
    {
        $int_key = (new TLiteralInt((int) $key->value))->setFromTypeVariable($key->from_type_variable);

        foreach ($looked_up_type->getAtomicTypes() as $atomic_type) {
            $atomic_types = $atomic_type instanceof TTemplateParam
                ? $atomic_type->as->getAtomicTypes()
                : [$atomic_type];

            foreach ($atomic_types as $bound_atomic_type) {
                if (!$bound_atomic_type instanceof TInt
                    && !$bound_atomic_type instanceof TString
                    && !$bound_atomic_type instanceof TNull
                ) {
                    return [new IsLooselyEqual($int_key)];
                }
            }
        }

        $assertions = [];

        if (!$looked_up_type->isString(true)) {
            $assertions[] = new IsIdentical($int_key);
        }

        if (!$looked_up_type->isInt(true)) {
            $assertions[] = new IsIdentical(
                TLiteralString::make((string) $key->value)->setFromTypeVariable($key->from_type_variable),
            );
        }

        return $assertions;
    }

    /**
     * The keys that the value looked up can be, or all of them when it can be none. The negations of the assertions
     * are checked one by one: each has to be possible. A class-string can be a name that no known class has, or has in
     * another case, so it can be any string key
     *
     * @param non-empty-list<Assertion> $key_assertions
     * @return non-empty-list<Assertion>
     */
    private static function getPossibleKeyAssertions(
        array $key_assertions,
        Union $looked_up_type,
        Codebase $codebase,
    ): array {
        $possible_assertions = [];
        $can_be_class_string = self::canBeClassString($looked_up_type);

        foreach ($key_assertions as $key_assertion) {
            if (!$key_assertion instanceof IsIdentical
                || ($can_be_class_string && $key_assertion->type instanceof TLiteralString)
                || UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    $looked_up_type,
                    new Union([$key_assertion->type]),
                )
            ) {
                $possible_assertions[] = $key_assertion;
            }
        }

        return $possible_assertions ?: $key_assertions;
    }

    /**
     * @psalm-pure
     */
    private static function canBeClassString(Union $type): bool
    {
        return array_any(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic_type): bool => $atomic_type instanceof TClassString
                || ($atomic_type instanceof TTemplateParam && self::canBeClassString($atomic_type->as)),
        );
    }

    /**
     * That a key of an array of a template type T is found: it is a key-of<T>
     */
    private static function getKeyOfTemplateAssertion(
        PhpParser\Node\Expr $array_expr,
        Union $array_type,
        Union $key_type,
        ?string $this_class_name,
        StatementsAnalyzer $source,
    ): ?InArray {
        $array_atomic = $array_type->isSingleAtomic() ? $array_type->getSingleAtomic() : null;

        if (!self::isArrayTemplate($array_atomic)) {
            return null;
        }

        $key_of_type = new Union([new TTemplateKeyOf(
            $array_atomic->param_name,
            $array_atomic->defining_class,
            new Union([$array_atomic]),
        )]);

        // only an int finds no other key than itself: '0' finds the key 0, null the key ''. A string that can be a
        // key of T is still narrowed, though '0' may have found the int key 0. A decimal-int-string (or a literal
        // like '5') is never a key of an array, which has the int instead
        if (Type::intersectUnionTypes($key_of_type, $key_type, $source->getCodebase()) === null
            || array_any(
                $key_type->getAtomicTypes(),
                static fn(Atomic $key_atomic): bool => $key_atomic instanceof TDecimalIntString
                    || ($key_atomic instanceof TLiteralString
                        && ArrayAnalyzer::getLiteralArrayKeyInt($key_atomic->value) !== false),
            )
            || !array_all(
                $key_type->getAtomicTypes(),
                static fn(Atomic $key_atomic): bool => $key_atomic instanceof TInt
                    || Type::intersectUnionTypes(
                        $key_of_type,
                        new Union([$key_atomic]),
                        $source->getCodebase(),
                    ) !== null,
            )
        ) {
            return null;
        }

        return new InArray($key_of_type, self::getOperandId($array_expr, $this_class_name, $source));
    }

    /**
     * That a variable is found among the keys of a global constant, or of an array written in the condition: it is one
     * of them, or a value that PHP casts to one of them. Code that Psalm doesn't follow may write any other array. The
     * taints of a key of a class constant are removed by Reconciler::narrowKeysOfConstants()
     */
    private static function getKeyOfWrittenArrayAssertion(
        PhpParser\Node\Expr\ArrayDimFetch $dim_fetch,
        Union $array_type,
        Union $key_type,
        ?string $this_class_name,
        StatementsAnalyzer $source,
    ): ?InArray {
        $root = $dim_fetch->var;

        while ($root instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $root = $root->var;
        }

        $root_type = $source->node_data->getType($root);

        if (!$dim_fetch->dim instanceof PhpParser\Node\Expr\Variable
            || (!$root instanceof PhpParser\Node\Expr\ConstFetch && !self::hasWrittenKeys($dim_fetch->var))
            || $root_type === null
            || $array_type->from_docblock
            || $root_type->isFromTypeVariable()
        ) {
            return null;
        }

        $known_keys = [];

        foreach ($array_type->getAtomicTypes() as $array_atomic) {
            if ($array_atomic instanceof TNull) {
                continue;
            }

            if (!$array_atomic instanceof TKeyedArray || $array_atomic->fallback_params !== null) {
                return null;
            }

            foreach ($array_atomic->getGenericKeyType()->getAtomicTypes() as $known_key) {
                $known_keys[] = $known_key;
            }

            foreach ($array_atomic->properties as $key => $_) {
                if (is_int($key)) {
                    $known_keys[] = TLiteralString::make((string) $key);
                } elseif ($key === '') {
                    $known_keys[] = new TNull();
                }
            }
        }

        if ($known_keys === [] || !self::findsOnlyKeysOfItsType($key_type, $known_keys)) {
            return null;
        }

        $known_keys_type = new Union($known_keys);

        // a key that is never found is reported where the offset is read
        return SimpleAssertionReconciler::getTypeInArray($source->getCodebase(), $key_type, $known_keys_type) !== null
            ? new InArray($known_keys_type, self::getOperandId($dim_fetch->var, $this_class_name, $source))
            : null;
    }

    /**
     * Whether the values of a type only find the keys they are identical to, once '1' is added to 1 and null to ''.
     * A bool, a float or a resource finds an int key, and the type of the key may already be that int. A class-string
     * can be a name that no known class has, and a template would be lost
     *
     * @param non-empty-list<Atomic> $known_keys
     * @psalm-pure
     */
    private static function findsOnlyKeysOfItsType(Union $type, array $known_keys): bool
    {
        $has_int_key = array_any($known_keys, static fn(Atomic $known_key): bool => $known_key instanceof TInt);

        return !self::canBeClassString($type)
            && !$type->hasTemplate()
            && (!$has_int_key || array_all(
                $type->getAtomicTypes(),
                static fn(Atomic $atomic_type): bool => $atomic_type instanceof TString
                    || $atomic_type instanceof TNull
                    || $atomic_type instanceof TArray
                    || $atomic_type instanceof TKeyedArray,
            ));
    }

    /**
     * Whether the expression is an array whose keys are all constants or literals
     *
     * @psalm-mutation-free
     */
    private static function hasWrittenKeys(PhpParser\Node\Expr $array): bool
    {
        return $array instanceof PhpParser\Node\Expr\Array_ && array_all(
            $array->items,
            static fn(PhpParser\Node\ArrayItem $item): bool => !$item->unpack
                && ($item->key === null || self::isConstantHaystack($item->key)),
        );
    }

    /**
     * @param array<int, PhpParser\Node\Arg> $args
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getArrayKeyExistsAssertions(
        PhpParser\Node\Expr\FuncCall $expr,
        array $args,
        ?Union $first_var_type,
        ?string $first_var_name,
        FileSource $source,
        ?string $this_class_name,
        bool $check_literal_keys,
    ): array {
        if (!isset($args[0], $args[1])) {
            return [];
        }

        if ($check_literal_keys
            && $first_var_type
            && $source instanceof StatementsAnalyzer
            && ($second_var_type = $source->node_data->getType($args[1]->value))
        ) {
            ArrayFetchAnalyzer::validateArrayOffset(
                $source,
                $expr,
                $second_var_type,
                $first_var_type,
            );
        }
        $if_types = [];

        $literal_assertions = [];

        $safe_to_track_literals = true;

        // a generic array may lack any of the keys its type lists, so a key it doesn't have may still be one of them
        $keys_may_be_missing = false;

        if ($first_var_type
            && $first_var_name !== null
            && !$args[0]->value instanceof PhpParser\Node\Expr\ClassConstFetch
            && $source instanceof StatementsAnalyzer
            && ($second_var_type = $source->node_data->getType($args[1]->value))
        ) {
            foreach ($second_var_type->getAtomicTypes() as $atomic_type) {
                if ($atomic_type instanceof TArray
                    || $atomic_type instanceof TKeyedArray
                ) {
                    if ($atomic_type instanceof TKeyedArray) {
                        $key_type = $atomic_type->getGenericKeyType(
                            !$atomic_type->allShapeKeysAlwaysDefined(),
                        );
                        $keys_may_be_missing = $keys_may_be_missing || $atomic_type->fallback_params !== null;
                    } else {
                        $key_type = $atomic_type->type_params[0];
                        $keys_may_be_missing = true;
                    }

                    if ($key_type->allStringLiterals() && !$key_type->possibly_undefined) {
                        foreach ($key_type->getLiteralStrings() as $array_literal_type) {
                            $string_to_int = ArrayAnalyzer::getLiteralArrayKeyInt($array_literal_type->value);
                            if ($string_to_int === false) {
                                $literal_assertions[] = new IsIdentical($array_literal_type);
                            } else {
                                array_push(
                                    $literal_assertions,
                                    ...self::getIntKeyAssertions($array_literal_type, $first_var_type),
                                );
                            }
                        }
                    } elseif ($key_type->allIntLiterals() && !$key_type->possibly_undefined) {
                        foreach ($key_type->getLiteralInts() as $array_literal_type) {
                            array_push(
                                $literal_assertions,
                                ...self::getIntKeyAssertions($array_literal_type, $first_var_type),
                            );
                        }
                    } else {
                        $safe_to_track_literals = false;
                    }
                }
            }

            $template_key_assertion = self::getKeyOfTemplateAssertion(
                $args[1]->value,
                $second_var_type,
                $first_var_type,
                $this_class_name,
                $source,
            );

            if ($template_key_assertion) {
                $template_key_var_name = $first_var_name;
            }
        }

        $narrows_key = $literal_assertions && $first_var_name !== null && $safe_to_track_literals;

        if ($narrows_key) {
            if (!$keys_may_be_missing) {
                $if_types[$first_var_name] = [$first_var_type && $source instanceof StatementsAnalyzer
                    ? self::getPossibleKeyAssertions($literal_assertions, $first_var_type, $source->getCodebase())
                    : $literal_assertions];
            } elseif ($source instanceof StatementsAnalyzer) {
                // like in_array(), finding the key narrows it, but not finding it says nothing of it
                $key_types = [];

                foreach ($literal_assertions as $literal_assertion) {
                    if (!$literal_assertion instanceof IsIdentical) {
                        $key_types = [];
                        break;
                    }

                    $key_types[] = $literal_assertion->type;
                }

                if ($key_types !== []) {
                    $array_arg = $args[1];
                    $if_types[$first_var_name] = [[new InArray(
                        new Union($key_types),
                        self::getOperandId($array_arg->value, $this_class_name, $source),
                    )]];
                }
            }
        }

        // the key of an array that may lack it is narrowed to the keys the array may have, which says nothing of the
        // offset: that the array has it is asserted on the offset itself
        if (!$narrows_key || $keys_may_be_missing) {
            $array_root = isset($args[1]->value)
                ? ExpressionIdentifier::getExtendedVarId(
                    $args[1]->value,
                    $this_class_name,
                    $source,
                )
                : null;

            if ($array_root) {
                if ($args[0]->value instanceof PhpParser\Node\Scalar\String_
                    || $args[0]->value instanceof PhpParser\Node\Scalar\Int_
                    || $args[0]->value instanceof PhpParser\Node\Expr\ConstFetch
                    || $args[0]->value instanceof PhpParser\Node\Expr\ClassConstFetch
                ) {
                    $first_var_name = ExpressionIdentifier::getOffsetId(
                        $args[0]->value,
                        $args[1]->value,
                        $this_class_name,
                        $source,
                    );
                } elseif (($args[0]->value instanceof PhpParser\Node\Expr\Variable
                        || $args[0]->value instanceof PhpParser\Node\Expr\PropertyFetch
                        || $args[0]->value instanceof PhpParser\Node\Expr\StaticPropertyFetch
                    )
                    && $source instanceof StatementsAnalyzer
                    && ($first_var_type = $source->node_data->getType($args[0]->value))
                ) {
                    // only one key is known to exist: it is not any of the keys of a union
                    if ($first_var_type->isSingleStringLiteral()) {
                        $literal_key = ExpressionIdentifier::getLiteralOffsetId(
                            $first_var_type->getSingleStringLiteral()->value,
                        );
                        $if_types[$array_root . "[" . $literal_key . "]"] = [[new ArrayKeyExists()]];
                    } elseif ($first_var_type->isSingleIntLiteral()) {
                        $array_literal_type = $first_var_type->getSingleIntLiteral();
                        $if_types[$array_root . "[" . $array_literal_type->value . "]"] = [[new ArrayKeyExists()]];
                    }
                }

                if ($first_var_name !== null
                    && (!str_contains($first_var_name, '->')
                        || $args[0]->value instanceof PhpParser\Node\Expr\PropertyFetch)
                    && !str_contains($first_var_name, '[')
                ) {
                    $if_types[$array_root . '[' . $first_var_name . ']'] = [[new ArrayKeyExists()]];
                } elseif (!isset($if_types[$array_root])) {
                    $if_types[$array_root] = [[new NonEmptyCountable(false)]];
                }
            }
        }

        if (isset($template_key_var_name, $template_key_assertion)) {
            $if_types[$template_key_var_name] = [[$template_key_assertion]];
        }

        return $if_types !== [] ? [$if_types] : [];
    }

    /**
     * The assertions of an order comparison, which is reported when its operands decide it and it asserts nothing
     *
     * @param Greater|GreaterOrEqual|Smaller|SmallerOrEqual $conditional
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getOrderAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        FileSource $source,
        ?string $this_class_name,
    ): array {
        $order_assertions = [
            ...self::getOrderComparisonAssertions($conditional, $source, $this_class_name),
            ...self::getNonEmptyCountAssertions($conditional, $this_class_name, $source),
        ];

        if ($order_assertions === [] && $source instanceof StatementsAnalyzer) {
            self::processIrreconcilableOrderComparison($conditional, $source, $this_class_name);
        }

        return $order_assertions;
    }

    /**
     * @param Greater|GreaterOrEqual|Smaller|SmallerOrEqual $conditional
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getOrderComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        FileSource $source,
        ?string $this_class_name,
    ): array {
        $if_types = [];

        $literal_value_comparison = null;
        $literal_value_position = self::hasIntLiteralComparison(
            $source,
            $conditional,
            $literal_value_comparison,
        );

        if ($literal_value_position !== false && $literal_value_comparison !== null) {
            $operand = $literal_value_position === self::ASSIGNMENT_TO_RIGHT ? $conditional->left : $conditional->right;

            if (self::isClassConstantWithOneIntValue($operand, $source)) {
                return [];
            }

            $var_name = self::getComparedVarId(
                $operand,
                $literal_value_position === self::ASSIGNMENT_TO_RIGHT ? $conditional->right : null,
                $this_class_name,
                $source,
                $literal_value_comparison,
            );

            if ($var_name !== null) {
                $or_equal = $conditional instanceof GreaterOrEqual || $conditional instanceof SmallerOrEqual;

                // the variable is on the greater side of the comparison
                if (($literal_value_position === self::ASSIGNMENT_TO_RIGHT)
                    === ($conditional instanceof Greater || $conditional instanceof GreaterOrEqual)
                ) {
                    $if_types[$var_name] = [[$or_equal
                        ? new IsGreaterThanOrEqualTo($literal_value_comparison)
                        : new IsGreaterThan($literal_value_comparison)]];
                } else {
                    $if_types[$var_name] = [[$or_equal
                        ? new IsLessThanOrEqualTo($literal_value_comparison)
                        : new IsLessThan($literal_value_comparison)]];
                }
            }

            return $if_types !== [] ? [$if_types] : [];
        }

        return self::getIntBoundComparisonAssertions($conditional, $source, $this_class_name);
    }

    /**
     * Whether a comparison has nothing to narrow in the operand, a class constant the reconciler does not look at. It
     * does look at the one of `static`, and a constant read in a trait may differ in another class using it.
     */
    private static function isClassConstantWithOneIntValue(PhpParser\Node\Expr $expr, FileSource $source): bool
    {
        return $expr instanceof PhpParser\Node\Expr\ClassConstFetch
            && $expr->class instanceof PhpParser\Node\Name
            && $expr->class->toLowerString() !== 'static'
            && $source instanceof StatementsAnalyzer
            && !$source->isInTrait()
            && $source->node_data->getType($expr)?->isSingleIntLiteral();
    }

    /**
     * Reports a comparison that the int types of its operands decide, where it says nothing of a variable for the
     * reconciler to report, as for `strlen($s) < 0`. Like an identity check, it is judged without the negations
     * around it, which may analyse the condition once each way.
     *
     * @param Greater|GreaterOrEqual|Smaller|SmallerOrEqual $conditional
     */
    private static function processIrreconcilableOrderComparison(
        PhpParser\Node\Expr\BinaryOp $conditional,
        StatementsAnalyzer $source,
        ?string $this_class_name,
    ): void {
        $left_type = $source->node_data->getType($conditional->left);
        $right_type = $source->node_data->getType($conditional->right);

        // the negation of a condition builds the opposite comparison, and an operand that writes a variable may change
        // what the other one is
        if ($left_type === null
            || $right_type === null
            || $conditional instanceof VirtualNode
            || FormulaGenerator::getAssignedVarIds($conditional, $this_class_name, $source->node_data) !== []
        ) {
            return;
        }

        if ($conditional instanceof Greater || $conditional instanceof GreaterOrEqual) {
            $greater_expr = $conditional->left;
            $lesser_expr = $conditional->right;
        } else {
            $greater_expr = $conditional->right;
            $lesser_expr = $conditional->left;
        }

        $strict = $conditional instanceof Greater || $conditional instanceof Smaller;
        $greater_min = self::getIntBound($source, $greater_expr, true);
        $greater_max = self::getIntBound($source, $greater_expr, false);
        $lesser_min = self::getIntBound($source, $lesser_expr, true);
        $lesser_max = self::getIntBound($source, $lesser_expr, false);

        if ($greater_min !== null
            && $lesser_max !== null
            && ($strict ? $greater_min > $lesser_max : $greater_min >= $lesser_max)
        ) {
            $always_holds = true;
        } elseif ($greater_max !== null
            && $lesser_min !== null
            && ($strict ? $greater_max <= $lesser_min : $greater_max < $lesser_min)
        ) {
            $always_holds = false;
        } else {
            return;
        }

        $operator = match (true) {
            $conditional instanceof Greater => '>',
            $conditional instanceof GreaterOrEqual => '>=',
            $conditional instanceof Smaller => '<',
            default => '<=',
        };

        // a literal is named after what it is compared with: `int<0, max> is never < 0`
        if (self::getIntLiteralValue($source, $conditional->left) !== null
            && self::getIntLiteralValue($source, $conditional->right) === null
        ) {
            [$left_type, $right_type] = [$right_type, $left_type];
            $operator = ['>' => '<', '>=' => '<=', '<' => '>', '<=' => '>='][$operator];
        }

        $message = $left_type->getId() . ($always_holds ? ' is always ' : ' is never ') . $operator . ' '
            . $right_type->getId();
        $from_docblock = self::isComparisonGivenByDocblock($left_type, $right_type)
            || self::isComparisonGivenByDocblock($right_type, $left_type);

        IssueBuffer::maybeAdd(
            ConditionIssueFactory::create(
                $always_holds,
                $from_docblock,
                ($from_docblock ? 'Docblock type ' : '') . $message,
                new CodeLocation($source, $conditional),
                $message,
            ),
            $source->getSuppressedIssues(),
        );
    }

    /**
     * Narrows the operands of a comparison using the bounds of the other operand's int type,
     * e.g. `$a >= $b` where `$b` is `int<5, max>` implies `$a >= 5`.
     *
     * These assertions are implied by the condition but not equivalent to it, so they are not negatable:
     * `$a < $b` does not imply `$a < 5`.
     *
     * @param Greater|GreaterOrEqual|Smaller|SmallerOrEqual $conditional
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getIntBoundComparisonAssertions(
        PhpParser\Node\Expr\BinaryOp $conditional,
        FileSource $source,
        ?string $this_class_name,
    ): array {
        if (!$source instanceof StatementsAnalyzer) {
            return [];
        }

        if ($conditional instanceof Greater || $conditional instanceof GreaterOrEqual) {
            $greater_expr = $conditional->left;
            $lesser_expr = $conditional->right;
        } else {
            $greater_expr = $conditional->right;
            $lesser_expr = $conditional->left;
        }

        $strict = $conditional instanceof Greater || $conditional instanceof Smaller;

        $if_types = [];

        $lesser_min = self::getIntBound($source, $lesser_expr, true);
        if ($lesser_min !== null
            && ($var_name = self::getBoundedVarId($greater_expr, $conditional, $this_class_name, $source)) !== null
        ) {
            $if_types[$var_name][] = [
                $strict ? new IsGreaterThan($lesser_min, false) : new IsGreaterThanOrEqualTo($lesser_min, false),
            ];
        }

        $greater_max = self::getIntBound($source, $greater_expr, false);
        if ($greater_max !== null
            && ($var_name = self::getBoundedVarId($lesser_expr, $conditional, $this_class_name, $source)) !== null
        ) {
            $if_types[$var_name][] = [
                $strict ? new IsLessThan($greater_max, false) : new IsLessThanOrEqualTo($greater_max, false),
            ];
        }

        return $if_types !== [] ? [$if_types] : [];
    }

    /**
     * The variable an operand of the comparison is, unless the other operand, evaluated after it, writes it: the
     * compared value is then no longer the variable's, e.g. `$a > ($a = $lo)`. Anything else than a plain variable
     * (an assignment, a call, a magic getter, ArrayAccess) may also change what it is compared with.
     *
     * @param Greater|GreaterOrEqual|Smaller|SmallerOrEqual $conditional
     */
    private static function getBoundedVarId(
        PhpParser\Node\Expr $operand,
        PhpParser\Node\Expr\BinaryOp $conditional,
        ?string $this_class_name,
        StatementsAnalyzer $source,
    ): ?string {
        if (!$operand instanceof PhpParser\Node\Expr\Variable
            || ($var_id = ExpressionIdentifier::getExtendedVarId($operand, $this_class_name, $source)) === null
        ) {
            return null;
        }

        if ($operand === $conditional->left
            && isset(FormulaGenerator::getAssignedVarIds(
                $conditional->right,
                $this_class_name,
                $source->node_data,
            )[$var_id])
        ) {
            return null;
        }

        return $var_id;
    }

    /**
     * Returns the lowest (or highest) value of an expression whose type only contains ints,
     * or null if the expression is not an int or is unbounded in that direction
     *
     * @psalm-capabilities read-props
     */
    private static function getIntBound(StatementsAnalyzer $source, PhpParser\Node\Expr $expr, bool $lowest): ?int
    {
        $type = $source->node_data->getType($expr);
        if ($type === null) {
            return null;
        }

        $bound = null;
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralInt) {
                $atomic_bound = $atomic_type->value;
            } elseif ($atomic_type instanceof TIntRange) {
                $atomic_bound = $lowest ? $atomic_type->min_bound : $atomic_type->max_bound;
            } else {
                return null;
            }

            if ($atomic_bound === null) {
                return null;
            }

            if ($bound === null) {
                $bound = $atomic_bound;
            } else {
                $bound = $lowest ? min($bound, $atomic_bound) : max($bound, $atomic_bound);
            }
        }

        return $bound;
    }

    /**
     * A strlen() as a condition, or compared with 0 or 1, that tells whether the string is empty
     *
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getStringLengthAssertions(
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
    ): array {
        $comparison = self::getStringLengthComparison($conditional, $this_class_name, $source);

        if ($comparison === null) {
            return [];
        }

        [$var_name, $operator, $compared_length, , $is_multibyte] = $comparison;

        // a multibyte length of 0 doesn't mean an empty string for every encoding (ISO-2022-JP escape sequences)
        if ($is_multibyte) {
            return [];
        }

        // only a condition that holds exactly when the string is (non-)empty, as its negation holds otherwise
        $is_non_empty = self::isNonEmptyStringLengthComparison($operator, $compared_length);

        if ($is_non_empty === null) {
            return [];
        }

        return [[$var_name => [[self::withPolarity(
            new IsIdentical(TLiteralString::make('')),
            $is_non_empty,
        )]]]];
    }

    /**
     * @psalm-pure
     * @param '=='|'!='|'>='|'<' $operator
     * @return bool|null whether the comparison holds exactly when the string isn't empty (true) or is (false)
     */
    private static function isNonEmptyStringLengthComparison(string $operator, int $compared_length): ?bool
    {
        return match ([$operator, $compared_length]) {
            ['!=', 0], ['>=', 1] => true,
            ['==', 0], ['<', 1] => false,
            default => null,
        };
    }

    /**
     * A comparison of strlen() that implies the string isn't empty in only one of its branches, like
     * `strlen($s) === 3` when true or `strlen($s) < 3` when false. A multibyte length of 0 doesn't imply an empty
     * string, so `mb_strlen($s) > 0` implies it only when true and `mb_strlen($s) === 0` only when false.
     *
     * @return array{string, bool}|null the string, and whether it's non-empty when the comparison is true
     */
    public static function getOneWayNonEmptyStringLengthComparison(
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
    ): ?array {
        $comparison = self::getStringLengthComparison($conditional, $this_class_name, $source);

        if ($comparison === null) {
            return null;
        }

        [$var_name, $operator, $compared_length, $argument_type, $is_multibyte] = $comparison;

        // the comparison would only be reported as redundant for a string that can't be empty anyway
        if ($argument_type->isNonEmptyString(true)) {
            return null;
        }

        $is_non_empty = $is_multibyte ? self::isNonEmptyStringLengthComparison($operator, $compared_length) : null;

        if ($is_non_empty !== null) {
            return [$var_name, $is_non_empty];
        }

        return match (true) {
            $operator === '==' && $compared_length > 0,
            $operator === '>=' && $compared_length > 1 => [$var_name, true],
            $operator === '!=' && $compared_length > 0,
            $operator === '<' && $compared_length > 1 => [$var_name, false],
            default => null,
        };
    }

    /**
     * A strlen() as a condition is compared with 0 as `!=`
     *
     * @return array{string, '=='|'!='|'>='|'<', int, Union, bool}|null the last is whether it's mb_strlen()
     */
    private static function getStringLengthComparison(
        PhpParser\Node\Expr $conditional,
        ?string $this_class_name,
        FileSource $source,
    ): ?array {
        if (!$source instanceof StatementsAnalyzer) {
            return null;
        }

        if ($conditional instanceof PhpParser\Node\Expr\FuncCall) {
            $call = self::getBuiltinCall($conditional, $source, self::STRING_LENGTH_FUNCTIONS);
            $comparison = $call !== null ? [$call[0], $call[1], '!=', 0] : null;
        } else {
            $comparison = self::getLengthComparison($conditional, $source, self::STRING_LENGTH_FUNCTIONS);
        }

        if ($comparison === null) {
            return null;
        }

        [$function_id, $args, $operator, $compared_length] = $comparison;

        $var_name = ExpressionIdentifier::getExtendedVarId($args[0]->value, $this_class_name, $source);

        if ($var_name === null) {
            return null;
        }

        // in the non-strict mode the length of null and false is 0 too: only a string is empty exactly when it is
        $argument_type = $source->node_data->getType($args[0]->value);

        if ($argument_type === null || !$argument_type->isString(true)) {
            return null;
        }

        return [$var_name, $operator, $compared_length, $argument_type, $function_id === 'mb_strlen'];
    }

    /**
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>
     */
    private static function getAndCheckInstanceofAssertions(
        PhpParser\Node\Expr\Instanceof_ $conditional,
        ?Codebase $codebase,
        FileSource $source,
        ?string $this_class_name,
        bool $inside_negation,
    ): array {
        $if_types = [];

        $instanceof_assertions = self::getInstanceOfAssertions($conditional, $this_class_name, $source);

        if ($instanceof_assertions !== []) {
            $var_name = ExpressionIdentifier::getExtendedVarId(
                $conditional->expr,
                $this_class_name,
                $source,
            );

            if ($var_name) {
                $if_types[$var_name] = [$instanceof_assertions];

                $var_type = $source instanceof StatementsAnalyzer
                    ? $source->node_data->getType($conditional->expr)
                    : null;

                if ($codebase
                    && $var_type
                    && $inside_negation
                    && $source instanceof StatementsAnalyzer
                ) {
                    // the check is only decided when none of the classes it may name is possible
                    $impossible_types = [];
                    $trait_analyzer = $source->getSource()->getSource();

                    foreach ($instanceof_assertions as $instanceof_assertion) {
                        $instanceof_type = $instanceof_assertion->getAtomicType();

                        // a class that is missing may be an interface
                        if (!$instanceof_type instanceof TNamedObject
                            || $codebase->interfaceExists($instanceof_type->value)
                            || !$codebase->classOrInterfaceOrEnumExists($instanceof_type->value)
                            // `!$this instanceof Invoice` in a trait used by `Order` and by `Invoice` is false for
                            // `Invoice`
                            || ($var_name === '$this'
                                && $trait_analyzer instanceof TraitAnalyzer
                                && $trait_analyzer->isUsedByAClassRelatedTo($codebase, $instanceof_type->value))
                            // instanceof only checks the class: compared with the type arguments, the bare
                            // class would not fit an `Iterator<K, V>` whose K is a template
                            || UnionTypeComparator::canExpressionTypesBeIdentical(
                                $codebase,
                                new Union([$instanceof_type]),
                                self::withoutTypeArguments($var_type),
                            )
                        ) {
                            $impossible_types = [];
                            break;
                        }

                        $impossible_types[] = $instanceof_type;
                    }

                    if ($impossible_types !== []) {
                        $instanceof_type = new Union($impossible_types);
                        $from_docblock = self::isComparisonGivenByDocblock($var_type, $instanceof_type);

                        IssueBuffer::maybeAdd(
                            ConditionIssueFactory::create(
                                true,
                                $from_docblock,
                                $var_type->getId()
                                    . ($from_docblock ? ' does not contain ' : ' cannot be identical to ')
                                    . $instanceof_type->getId(),
                                new CodeLocation($source, $conditional),
                                $var_type->getId() . ' ' . $instanceof_type->getId(),
                            ),
                            $source->getSuppressedIssues(),
                        );
                    }
                }
            } elseif (($coalesced_var_name = self::getNullCoalescedOrNullsafeVarId(
                $conditional->expr,
                $this_class_name,
                $source,
                $conditional->class,
            )) !== null
                && ($coalesced_assertions = self::getNullCoalescedAssertions(
                    $source instanceof StatementsAnalyzer ? $source->node_data->getType($conditional->expr) : null,
                    $instanceof_assertions,
                    $codebase,
                )) !== null
            ) {
                $if_types[$coalesced_var_name] = $coalesced_assertions;

                // negated, the assertions are an `or` the reconciler doesn't find impossible
                if ($inside_negation
                    && $codebase
                    && $source instanceof StatementsAnalyzer
                    && $conditional->class instanceof PhpParser\Node\Name
                    && !in_array(strtolower($conditional->class->toString()), ['self', 'static', 'parent'], true)
                    && $instanceof_assertions[0] instanceof IsType
                    && ($var_type = $source->node_data->getType($conditional->expr))
                ) {
                    self::processIrreconcilableTypeCheck(
                        $var_type,
                        $instanceof_assertions[0],
                        $conditional,
                        $source,
                        $codebase,
                        $inside_negation,
                    );
                }
            } elseif (count($instanceof_assertions) === 1
                && ($coalesced_with_default = self::getCoalescedWithDefaultAssertions(
                    $conditional->expr,
                    $instanceof_assertions,
                    $this_class_name,
                    $source,
                    $codebase,
                )) !== null
            ) {
                $if_types[$coalesced_with_default[0]] = $coalesced_with_default[1];
            } elseif ($codebase
                && $source instanceof StatementsAnalyzer
                && $conditional->class instanceof PhpParser\Node\Name
                && !in_array(strtolower($conditional->class->toString()), ['self', 'static', 'parent'], true)
                && $instanceof_assertions[0] instanceof IsType
                && ($var_type = $source->node_data->getType($conditional->expr))
            ) {
                self::processIrreconcilableTypeCheck(
                    $var_type,
                    $instanceof_assertions[0],
                    $conditional,
                    $source,
                    $codebase,
                    $inside_negation,
                );
            }
        }

        return $if_types !== [] ? [$if_types] : [];
    }

    /**
     * @psalm-pure
     */
    private static function withoutTypeArguments(Union $type): Union
    {
        $atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TGenericObject) {
                $atomic_type = new TNamedObject(
                    $atomic_type->value,
                    $atomic_type->is_static,
                    $atomic_type->definite_class,
                    $atomic_type->extra_types,
                    $atomic_type->from_docblock,
                );
            }

            $atomic_types[] = $atomic_type;
        }

        return $type->setTypes($atomic_types);
    }

    /**
     * @param NotIdentical|NotEqual|Identical|Equal $conditional
     */
    private static function handleParadoxicalAssertions(
        StatementsAnalyzer $source,
        Union $var_type,
        ?string $this_class_name,
        Union $other_type,
        Codebase $codebase,
        PhpParser\Node\Expr\BinaryOp $conditional,
    ): void {
        // a trait compared with the name of one of the classes using it
        if ($source->getSource()->getSource() instanceof TraitAnalyzer
            && (($var_type->isSingleStringLiteral()
                    && $var_type->getSingleStringLiteral()->value === $this_class_name)
                || ($other_type->isSingleStringLiteral()
                    && $other_type->getSingleStringLiteral()->value === $this_class_name))
        ) {
            return;
        }

        $template_type_map = $source->getTemplateTypeMap() ?? [];

        if (UnionTypeComparator::canExpressionTypesBeIdentical(
            $codebase,
            ArrayAnalyzer::addHiddenIntKey(
                AssertionReconciler::withEveryTemplateBoundClass($other_type, $template_type_map),
            ),
            ArrayAnalyzer::addHiddenIntKey(
                AssertionReconciler::withEveryTemplateBoundClass($var_type, $template_type_map),
            ),
        )) {
            return;
        }

        $var_type_id = $var_type->getId();
        $other_type_id = $other_type->getId();
        $code_location = new CodeLocation($source, $conditional);
        $dupe_key = $var_type_id . ' ' . $other_type_id;
        $from_docblock = self::isComparisonGivenByDocblock($var_type, $other_type)
            || self::isComparisonGivenByDocblock($other_type, $var_type);
        $redundant = $conditional instanceof NotEqual || $conditional instanceof NotIdentical;

        if ($redundant) {
            $message = ($from_docblock ? 'Docblock-defined type ' : '')
                . $var_type_id . ' can never contain ' . $other_type_id;
        } else {
            $message = $var_type_id
                . ($from_docblock ? ' does not contain ' : ' cannot be identical to ')
                . $other_type_id;
        }

        IssueBuffer::maybeAdd(
            ConditionIssueFactory::create($redundant, $from_docblock, $message, $code_location, $dupe_key),
            $source->getSuppressedIssues(),
        );
    }

    /**
     * Whether only the docblock of a type says that it always or never contains the other one
     *
     * @psalm-pure
     */
    private static function isComparisonGivenByDocblock(Union $type, Union $other_type): bool
    {
        // that a value is not empty is no news where a condition checked it, whatever its docblock says
        return $type->from_docblock || ($type->kind_from_docblock && !$other_type->isAlwaysFalsy());
    }

    /**
     * @psalm-pure
     */
    public static function isArrayOffsetAssertionId(string $var_id): bool
    {
        return preg_match('/^\d+:\w+\[\d+:\w+]$/', $var_id) === 1;
    }

    /**
     * The id of the offset of the argument that an assertion on `<array index>:<array name>[<key index>:<key name>]`
     * is about, such as `$c[0]` or `$c[$key]`: null if the arguments don't name one
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    public static function getArrayOffsetVarId(
        string $var_id,
        array $args,
        ?string $this_class_name,
        FileSource $source,
    ): ?string {
        if (preg_match('/^(\d+):(\w+)\[(\d+):(\w+)]$/', $var_id, $matches) !== 1) {
            return null;
        }

        $array_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, (int) $matches[1], $matches[2]);
        $key_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, (int) $matches[3], $matches[4]);

        if ($array_arg === null || $key_arg === null) {
            return null;
        }

        return ExpressionIdentifier::getExtendedVarId(
            new VirtualArrayDimFetch($array_arg->value, $key_arg->value),
            $this_class_name,
            $source,
        );
    }

    /**
     * @param ?string $calling_class the class of the code the assertion is applied in, null outside any class
     * @param-out bool $is_hidden whether the assertion can't be applied only because the property is declared but
     *     not visible from $calling_class, which reads it through a __get() that may return anything
     * @psalm-capabilities read-props|write-refs
     */
    public static function isPropertyImmutableOnArgument(
        string                       $property,
        ?Union                       $type,
        Codebase                     $codebase,
        string                       $arg_var_id,
        ?string                      $calling_class,
        ?bool                        &$is_hidden = null,
    ): ?string {
        $is_hidden = false;
        $name = ltrim($arg_var_id, '$');

        if (null === $type) {
            return 'Cannot resolve a type of variable ' . $name;
        }

        foreach ($type->getAtomicTypes() as $type) {
            if ($type instanceof TObjectWithProperties) {
                if (!isset($type->properties[$property])) {
                    return sprintf(
                        'Property %s is not defined on variable %s so the assertion cannot be applied',
                        $property,
                        $name,
                    );
                }

                continue;
            }

            if (!$type instanceof TNamedObject) {
                return 'Variable ' . $name . ' is not an object so the assertion cannot be applied';
            }

            $class_definition = $codebase->classlikes->getStorageFor($type->value);
            if ($class_definition === null) {
                return "Cannot resolve class {$type->value} so the assertion cannot be applied";
            }

            $property_definition = $class_definition->properties[$property] ?? null;

            // a property the caller can't see is read through __get(), as PHP does
            $read_through_getter = $property_definition instanceof PropertyStorage
                && !self::isPropertyVisibleFrom(
                    $codebase,
                    $class_definition->name,
                    $property,
                    $property_definition,
                    $calling_class,
                );

            if (!$property_definition instanceof PropertyStorage || $read_through_getter) {
                $magic_type = $class_definition->pseudo_property_get_types['$' . $property] ?? null;
                if ($magic_type === null && !$read_through_getter) {
                    return sprintf(
                        'Property %s is not defined on variable %s so the assertion cannot be applied',
                        $property,
                        $name,
                    );
                }

                // Another part can supply the getter when the main type has none.
                $has_magic_getter = false;
                foreach ([$type, ...array_values($type->extra_types)] as $part) {
                    if ($part instanceof TTemplateParam) {
                        return "Cannot resolve the getter for template {$part->param_name}"
                            . " so the assertion cannot be applied";
                    }

                    if (!$part instanceof TNamedObject) {
                        continue;
                    }

                    $part_class = $codebase->classlikes->getStorageFor($part->value);
                    if ($part_class === null) {
                        return "Cannot resolve class {$part->value} so the assertion cannot be applied";
                    }

                    $magic_getter_id = $codebase->methods->getDeclaringMethodId(
                        new MethodIdentifier($part_class->name, '__get'),
                    );
                    if ($magic_getter_id === null) {
                        continue;
                    }

                    if (!$codebase->methods->getStorage($magic_getter_id)->isMutationFree()) {
                        $is_hidden = $read_through_getter;

                        return "{$part_class->name}::__get needs more than read-props,"
                            . " so the assertion cannot be applied";
                    }

                    $has_magic_getter = true;
                    if ($part === $type) {
                        break;
                    }
                }

                if (!$has_magic_getter && $read_through_getter) {
                    $is_hidden = true;

                    return "Property {$class_definition->name}::\${$property} is not visible here and"
                        . " {$class_definition->name} has no __get(), so the assertion cannot be applied";
                }

                if (!$has_magic_getter
                    && !PropertyAccessAnalyzer::hasPseudoPropertiesWithoutMagicMethod($codebase, $class_definition)
                ) {
                    return "{$class_definition->name} has no __get(), and the @property is only readable"
                        . " with #[AllowDynamicProperties] or usePhpDocPropertiesWithoutMagicCall";
                }
            }
        }

        return null;
    }

    /**
     * Whether the code of $calling_class reads the property itself rather than through __get()
     *
     * @psalm-mutation-free
     */
    private static function isPropertyVisibleFrom(
        Codebase $codebase,
        string $class_name,
        string $property_name,
        PropertyStorage $property,
        ?string $calling_class,
    ): bool {
        if ($property->visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC) {
            return true;
        }

        if ($calling_class === null) {
            return false;
        }

        if (strtolower($calling_class) === strtolower($class_name)) {
            return true;
        }

        return $property->visibility === ClassLikeAnalyzer::VISIBILITY_PROTECTED
            && ClassLikeAnalyzer::isProtectedPropertyVisible($codebase, $class_name, $property_name, $calling_class);
    }
}
