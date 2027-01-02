<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CanonicalPaths;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\Codebase\ReceiverPropertyTaints;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\UrlHosts;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Internal\Provider\ReturnTypeProvider\GetObjectVarsReturnTypeProvider;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\InvalidCast;
use Psalm\Issue\PossiblyInvalidCast;
use Psalm\Issue\RedundantCast;
use Psalm\Issue\RedundantCastGivenDocblockType;
use Psalm\Issue\RiskyCast;
use Psalm\Issue\UnrecognizedExpression;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TDecimalIntString;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTraitString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_merge;
use function array_pop;
use function array_shift;
use function array_values;
use function count;
use function explode;
use function preg_match;
use function range;
use function strlen;
use function strtolower;

/**
 * @internal
 */
final class CastAnalyzer
{
    /** @var string[] */
    private const PSEUDO_CASTABLE_CLASSES = [
        'SimpleXMLElement',
        'DOMNode',
        'GMP',
        'Decimal\Decimal',
    ];

    /**
     * The widest bounded int range a cast turns into one literal per value
     */
    private const MAX_RANGE_LITERALS = 128;

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Cast $stmt,
        Context $context,
    ): bool {
        self::checkCastName($statements_analyzer, $stmt);

        if ($stmt instanceof PhpParser\Node\Expr\Cast\Int_ || $stmt instanceof PhpParser\Node\Expr\Cast\Double) {
            if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context) === false) {
                return false;
            }

            $is_int = $stmt instanceof PhpParser\Node\Expr\Cast\Int_;
            $maybe_type = $statements_analyzer->node_data->getType($stmt->expr);

            self::checkRedundancy(
                $statements_analyzer,
                $stmt,
                $maybe_type,
                $maybe_type !== null
                    && ($is_int ? $maybe_type->isInt() && !$maybe_type->from_calculation : $maybe_type->isFloat()),
            );

            if ($maybe_type) {
                $type = self::castNumericAttempt(
                    $statements_analyzer,
                    $maybe_type,
                    $stmt->expr,
                    $is_int ? 'int' : 'float',
                );
            } else {
                $type = $is_int ? Type::getInt() : Type::getFloat();
            }

            $statements_analyzer->node_data->setType($stmt, $type);

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast\Bool_) {
            if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context) === false) {
                return false;
            }

            $maybe_type = $statements_analyzer->node_data->getType($stmt->expr);

            self::checkRedundancy(
                $statements_analyzer,
                $stmt,
                $maybe_type,
                $maybe_type !== null && $maybe_type->isBool(),
            );

            $resolved_type = $maybe_type
                ? self::resolveOperandType($maybe_type, $statements_analyzer->codebase)
                : null;

            $statements_analyzer->node_data->setType($stmt, self::stripCastTaints(
                $statements_analyzer,
                self::cantExist($resolved_type)
                    ? self::getNeverFrom($resolved_type)
                    : self::getBoolCastType($resolved_type),
                $stmt,
                $maybe_type->parent_nodes ?? [],
                'bool',
                $maybe_type,
            ));

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast\String_) {
            if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context) === false) {
                return false;
            }

            $stmt_expr_type = $statements_analyzer->node_data->getType($stmt->expr);

            self::checkRedundancy(
                $statements_analyzer,
                $stmt,
                $stmt_expr_type,
                $stmt_expr_type !== null && $stmt_expr_type->isString() && !$stmt_expr_type->from_array_key,
            );

            if ($stmt_expr_type) {
                $stmt_type = self::castStringAttempt(
                    $statements_analyzer,
                    $context,
                    $stmt_expr_type,
                    $stmt->expr,
                );
            } else {
                $stmt_type = Type::getString();
            }

            $statements_analyzer->node_data->setType($stmt, $stmt_type);

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast\Object_) {
            if (!self::checkExprGeneralUse($statements_analyzer, $stmt, $context)) {
                return false;
            }

            $stmt_expr_type = $statements_analyzer->node_data->getType($stmt->expr);

            if ($stmt_expr_type) {
                $stmt_expr_type = self::resolveOperandType($stmt_expr_type, $statements_analyzer->codebase);
            }

            self::checkRedundancy(
                $statements_analyzer,
                $stmt,
                $stmt_expr_type,
                $stmt_expr_type !== null && array_all($stmt_expr_type->getAtomicTypes(), self::isObject(...)),
            );

            $type = match (true) {
                $stmt_expr_type === null => Type::getObject(),
                self::cantExist($stmt_expr_type) => self::getNeverFrom($stmt_expr_type),
                default => self::getObjectCastType($stmt_expr_type),
            };

            if ($statements_analyzer->data_flow_graph) {
                $type = $type->setParentNodes($stmt_expr_type->parent_nodes ?? []);
            }

            // a cast of what is no object makes a new stdClass, which nothing else holds
            if ($stmt_expr_type !== null
                && array_all(self::readTemplateBounds($stmt_expr_type->getAtomicTypes()), self::isNoObject(...))
            ) {
                $type = $type->setProperties(['reference_free' => true]);
            }

            $statements_analyzer->node_data->setType($stmt, $type);

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast\Array_) {
            if (!self::checkExprGeneralUse($statements_analyzer, $stmt, $context)) {
                return false;
            }

            $stmt_expr_type = $statements_analyzer->node_data->getType($stmt->expr);

            if ($stmt_expr_type) {
                $stmt_expr_type = self::resolveOperandType($stmt_expr_type, $statements_analyzer->codebase);
            }

            self::checkRedundancy(
                $statements_analyzer,
                $stmt,
                $stmt_expr_type,
                $stmt_expr_type !== null && $stmt_expr_type->isArray(),
            );

            $type = self::getArrayCastType($statements_analyzer, $stmt_expr_type, $stmt);

            if (self::cantExist($stmt_expr_type)) {
                $type = self::getNeverFrom($stmt_expr_type)->setParentNodes($type->parent_nodes);
            }

            $statements_analyzer->node_data->setType($stmt, $type);

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast\Unset_
            && $statements_analyzer->codebase->analysis_php_version_id <= 7_04_00
        ) {
            if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context) === false) {
                return false;
            }

            $statements_analyzer->node_data->setType($stmt, Type::getNull());

            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast\Void_) {
            // PHP 8.5's (void) cast evaluates its operand and explicitly discards the result.
            // It is only valid as a statement; consuming its result is a compile error in PHP
            // (the parser nikic/php-parser accepts more leniently), so reject it in any
            // value-consuming position. Otherwise it is the documented escape hatch for
            // #[\NoDiscard]: analysing the operand under inside_general_use marks it as used, so
            // no discarded-return-value issue is raised. The parser only produces this node when
            // targeting PHP 8.5+, so no version guard is needed here.
            if ($context->insideUse()) {
                IssueBuffer::maybeAdd(
                    new InvalidCast(
                        'The (void) cast can only be used as a statement, not as an expression',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            $expression_result = self::checkExprGeneralUse($statements_analyzer, $stmt, $context);

            $statements_analyzer->node_data->setType($stmt, Type::getVoid());

            return $expression_result;
        }

        IssueBuffer::maybeAdd(
            new UnrecognizedExpression(
                $stmt instanceof PhpParser\Node\Expr\Cast\Unset_
                    ? 'The (unset) cast was removed in PHP 8.0'
                    : 'Psalm does not understand the cast ' . $stmt::class,
                new CodeLocation($statements_analyzer, $stmt),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );

        return false;
    }

    /**
     * Whether the value can't exist, which a cast of it can't either: not a `never` from a type variable, which stands
     * for any value a function the object was passed to may have added (see Atomic::$from_type_variable)
     *
     * @psalm-assert-if-true =Union $type
     * @psalm-pure
     */
    public static function cantExist(?Union $type): bool
    {
        return $type !== null && $type->isNever() && !$type->isFromTypeVariable();
    }

    /**
     * The never of an expression whose operand can't exist, which only a docblock says where it does of the operand
     *
     * @psalm-pure
     */
    public static function getNeverFrom(Union $operand_type): Union
    {
        return $operand_type->kind_from_docblock
            ? Type::getNever()->setProperties(['kind_from_docblock' => true])
            : Type::getNever();
    }

    /**
     * The types a value of a template is, as it is one of its bound and every type it is intersected with
     * (`T&Stringable` of a `T as object` is a `Stringable`)
     *
     * @return non-empty-list<Atomic>
     * @psalm-pure
     */
    public static function getTemplateBoundAtomics(TTemplateParam $template): array
    {
        $bound_atomics = array_values($template->as->getAtomicTypes());

        if (!$template->extra_types) {
            return $bound_atomics;
        }

        $intersected_types = [];

        foreach ($bound_atomics as $bound_atomic) {
            if ($bound_atomic instanceof TNamedObject || $bound_atomic instanceof TTemplateParam) {
                $intersected_types[] = $bound_atomic->setIntersectionTypes(
                    [...$bound_atomic->extra_types, ...$template->extra_types],
                );
            } elseif ($bound_atomic instanceof TObject || $bound_atomic instanceof TMixed) {
                // an object or anything that is also each of the intersected types is the first of them and the others
                $extra_types = $template->extra_types;
                $first_type = array_shift($extra_types);
                $intersected_types[] = $first_type->setIntersectionTypes($extra_types);
            } else {
                $intersected_types[] = $bound_atomic;
            }
        }

        return $intersected_types;
    }

    /**
     * The objects whose `__toString()` converts a value of the types $atomic_types to a string: its objects and the
     * objects they are intersected with (`object{foo:int}&Name`), read through the bounds of templates
     *
     * @param list<Atomic> $atomic_types
     * @return list<TNamedObject>
     * @psalm-pure
     */
    public static function getStringConvertedObjects(array $atomic_types): array
    {
        $objects = [];

        foreach ($atomic_types as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                $objects = [
                    ...$objects,
                    ...self::getStringConvertedObjects(self::getTemplateBoundAtomics($atomic_type)),
                ];

                continue;
            }

            if ($atomic_type instanceof TNamedObject) {
                $objects[] = $atomic_type;
            } elseif (!$atomic_type instanceof TObjectWithProperties && !$atomic_type instanceof TCallableObject) {
                continue;
            }

            foreach ($atomic_type->extra_types as $extra_type) {
                if ($extra_type instanceof TNamedObject) {
                    $objects[] = $extra_type;
                } elseif ($extra_type instanceof TTemplateParam) {
                    $objects = [...$objects, ...self::getStringConvertedObjects([$extra_type])];
                }
            }
        }

        return $objects;
    }

    /**
     * $atomic_types with the templates replaced by the types of their bounds
     *
     * @param array<Atomic> $atomic_types
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function readTemplateBounds(array $atomic_types): array
    {
        $read_types = [];

        foreach ($atomic_types as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                $read_types = [
                    ...$read_types,
                    ...self::readTemplateBounds(self::getTemplateBoundAtomics($atomic_type)),
                ];
            } else {
                $read_types[] = $atomic_type;
            }
        }

        return $read_types;
    }

    /**
     * @psalm-pure
     */
    private static function isArray(Atomic $atomic_type): bool
    {
        return $atomic_type instanceof TArray
            || $atomic_type instanceof TKeyedArray
            || $atomic_type instanceof TClassStringMap;
    }

    /**
     * The types of an object intersected with a template (`Countable&T`), one for each type of the bound of the
     * template, or null if it is intersected with none
     *
     * @return list<Atomic>|null
     * @psalm-pure
     */
    public static function splitByIntersectedTemplate(Atomic $atomic_type): ?array
    {
        if (!$atomic_type instanceof TNamedObject
            && !$atomic_type instanceof TObjectWithProperties
            && !$atomic_type instanceof TCallableObject
        ) {
            return null;
        }

        foreach ($atomic_type->extra_types as $key => $extra_type) {
            if (!$extra_type instanceof TTemplateParam) {
                continue;
            }

            $other_types = $atomic_type->extra_types;
            unset($other_types[$key]);
            $split_types = [];

            foreach (self::getTemplateBoundAtomics($extra_type) as $bound_type) {
                $split_types[] = $atomic_type->setIntersectionTypes(
                    $bound_type instanceof TNamedObject
                        || $bound_type instanceof TObjectWithProperties
                        || $bound_type instanceof TCallableObject
                        || $bound_type instanceof TTemplateParam
                        ? [...$other_types, $bound_type->getKey() => $bound_type]
                        : $other_types,
                );
            }

            return $split_types;
        }

        return null;
    }

    /**
     * Whether no value of the type is an object
     *
     * @psalm-pure
     */
    private static function isNoObject(Atomic $atomic_type): bool
    {
        return $atomic_type instanceof TArray
            || $atomic_type instanceof TKeyedArray
            || $atomic_type instanceof TClassStringMap
            || $atomic_type instanceof Scalar
            || $atomic_type instanceof TNull;
    }

    /**
     * Whether every value of the type is an object: Atomic::isObjectType() also accepts a template that may be one
     *
     * @psalm-pure
     */
    private static function isObject(Atomic $atomic_type): bool
    {
        return $atomic_type instanceof TTemplateParam
            ? array_any($atomic_type->extra_types, self::isObject(...))
                || array_all($atomic_type->as->getAtomicTypes(), self::isObject(...))
            : $atomic_type->isObjectType();
    }

    /**
     * A bare class-template type variable stands for the shape inferred at its construction site, and key-of<T> and
     * value-of<T> for their bound: that is what is being cast
     */
    public static function resolveOperandType(Union $type, Codebase $codebase): Union
    {
        return TypeExpander::expandTemplateKeyOfAndValueOf(
            $codebase,
            TypeVariableResolver::resolveTopLevel($type, $codebase),
        );
    }

    /**
     * What `(bool) $x` is, or with $negated what `!$x` and `empty($x)` are
     *
     * @psalm-pure
     */
    public static function getBoolCastType(?Union $operand_type, bool $negated = false): Union
    {
        $value = match (true) {
            $operand_type === null => null,
            $operand_type->isAlwaysTruthy() => !$negated,
            $operand_type->isAlwaysFalsy() => $negated,
            default => null,
        };

        return new Union([match ($value) {
            true => new TTrue($operand_type->from_docblock ?? false),
            false => new TFalse($operand_type->from_docblock ?? false),
            null => new TBool(),
        }]);
    }

    /**
     * @param 'int'|'float' $target
     */
    public static function castNumericAttempt(
        StatementsAnalyzer $statements_analyzer,
        Union $stmt_type,
        PhpParser\Node\Expr $stmt,
        string $target,
    ): Union {
        $codebase = $statements_analyzer->codebase;

        $is_int = $target === 'int';
        $numeric_type = $is_int ? new TInt() : new TFloat();

        $risky_cast = [];
        $invalid_casts = [];
        $valid_numbers = [];
        $castable_types = [];

        $stmt_type = self::resolveOperandType($stmt_type, $codebase);

        if (self::cantExist($stmt_type)) {
            return self::getNeverFrom($stmt_type)->setParentNodes($stmt_type->parent_nodes);
        }

        $atomic_types = $stmt_type->getAtomicTypes();

        while ($atomic_types) {
            $atomic_type = array_pop($atomic_types);

            $numbers = self::castScalarToNumber($codebase, $atomic_type, $is_int);

            if ($numbers === []) {
                $castable_types[] = $numeric_type;

                continue;
            }

            if ($numbers !== null) {
                $valid_numbers = [...$valid_numbers, ...$numbers];

                continue;
            }

            if (self::isArray($atomic_type)) {
                $risky_cast[] = $atomic_type->getId();

                // an array is cast to 0 when it is empty, and to 1 otherwise
                if (!$atomic_type instanceof TNonEmptyArray
                    && !($atomic_type instanceof TKeyedArray && $atomic_type->isNonEmpty())
                ) {
                    $valid_numbers[] = self::getNumericLiteral(0, $is_int);
                }

                $valid_numbers[] = self::getNumericLiteral(1, $is_int);

                continue;
            }

            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = array_merge($atomic_types, self::getTemplateBoundAtomics($atomic_type));

                continue;
            }

            // always 1 for "error" cases
            $valid_numbers[] = self::getNumericLiteral(1, $is_int);

            $invalid_casts[] = $atomic_type->getId();
        }

        if ($invalid_casts !== []) {
            // each type that can't be cast makes one of the numbers
            $issue_class = $castable_types !== [] || count($valid_numbers) > count($invalid_casts)
                ? PossiblyInvalidCast::class
                : InvalidCast::class;

            IssueBuffer::maybeAdd(
                new $issue_class(
                    $invalid_casts[0] . ' cannot be cast to ' . $target,
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        } elseif ($risky_cast !== []) {
            IssueBuffer::maybeAdd(
                new RiskyCast(
                    'Casting ' . $risky_cast[0] . ' to ' . $target . ' has possibly unintended value of '
                        . ($is_int ? '0/1' : '0.0/1.0'),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        return self::stripCastTaints(
            $statements_analyzer,
            TypeCombiner::combine([...$valid_numbers, ...$castable_types] ?: [$numeric_type], $codebase),
            $stmt,
            $stmt_type->parent_nodes,
            $target,
            $stmt_type,
        );
    }

    /**
     * The numbers (int) or (float) makes of a number, a string, a bool, null, mixed, a resource or an object that
     * can be cast: [] stands for any number, and null for the other types
     *
     * @return list<Atomic>|null
     */
    public static function castScalarToNumber(Codebase $codebase, Atomic $atomic_type, bool $is_int): ?array
    {
        if ($is_int ? $atomic_type instanceof TInt : $atomic_type instanceof TFloat) {
            return [$atomic_type];
        }

        // from here on, a TFloat is cast to int and a TInt to float
        if ($atomic_type instanceof TFloat) {
            $int = $atomic_type instanceof TLiteralFloat ? LiteralCast::toInt($atomic_type->value) : null;

            return $int === null ? [] : [new TLiteralInt($int)];
        }

        if ($atomic_type instanceof TIntRange
            && $atomic_type->min_bound !== null
            && $atomic_type->max_bound !== null
        ) {
            if (($atomic_type->max_bound - $atomic_type->min_bound) < self::MAX_RANGE_LITERALS) {
                $floats = [];

                foreach (range($atomic_type->min_bound, $atomic_type->max_bound) as $literal_int_value) {
                    $floats[] = new TLiteralFloat((float) $literal_int_value);
                }

                return $floats;
            }

            Perf\Collector::cap('literals.cast_int_range');
        }

        if ($atomic_type instanceof TInt) {
            return $atomic_type instanceof TLiteralInt ? [new TLiteralFloat((float) $atomic_type->value)] : [];
        }

        if ($atomic_type instanceof TString) {
            // a numeric string can be any number, and any other string is technically 0,
            // however we cannot be certain that it's not inferred, therefore less strict
            if (!$atomic_type instanceof TLiteralString) {
                return [];
            }

            if (!$is_int) {
                return [new TLiteralFloat((float) $atomic_type->value)];
            }

            $int = LiteralCast::toInt($atomic_type->value);

            return $int === null ? [] : [new TLiteralInt($int)];
        }

        if ($atomic_type instanceof TNull || $atomic_type instanceof TFalse) {
            return [self::getNumericLiteral(0, $is_int)];
        }

        if ($atomic_type instanceof TTrue) {
            return [self::getNumericLiteral(1, $is_int)];
        }

        if ($atomic_type instanceof TBool) {
            // do NOT use TIntRange here, as it will cause invalid behavior, e.g. bitwiseAssignment
            return [self::getNumericLiteral(0, $is_int), self::getNumericLiteral(1, $is_int)];
        }

        // ext/curl exposes the handle ID for integer casts only.
        if ($is_int && $atomic_type instanceof TNamedObject && $codebase->analysis_php_version_id >= 8_00_00) {
            $class = strtolower($atomic_type->value);
            if ($class === 'curlhandle' || $class === 'curlmultihandle') {
                return [];
            }
        }

        // could be invalid, but allow it, as it is allowed for TString above too
        if ($atomic_type instanceof TMixed
            || $atomic_type instanceof TClosedResource
            || $atomic_type instanceof TResource
            || $atomic_type instanceof Scalar
            || ($atomic_type instanceof TNamedObject && self::isPseudoCastableObject($codebase, $atomic_type))
        ) {
            return [];
        }

        return null;
    }

    private static function isPseudoCastableObject(Codebase $codebase, TNamedObject $atomic_type): bool
    {
        foreach ([$atomic_type, ...$atomic_type->extra_types] as $intersection_type) {
            if (!$intersection_type instanceof TNamedObject) {
                continue;
            }

            // prevent "Could not get class storage for mixed"
            if (!$codebase->classExists($intersection_type->value)) {
                continue;
            }

            foreach (self::PSEUDO_CASTABLE_CLASSES as $pseudo_castable_class) {
                if (strtolower($intersection_type->value) === strtolower($pseudo_castable_class)
                    || $codebase->classExtends(
                        $intersection_type->value,
                        $pseudo_castable_class,
                    )
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function getNumericLiteral(int $value, bool $is_int): TLiteralInt|TLiteralFloat
    {
        return $is_int ? new TLiteralInt($value) : new TLiteralFloat((float) $value);
    }

    /**
     * The type of the values of what $type may be as an array, or null if it can't be one
     */
    public static function getArrayValueType(?Union $type): ?Union
    {
        if (!$type) {
            return null;
        }

        $value_types = [];
        $atomic_types = $type->getAtomicTypes();

        while ($atomic_types) {
            $atomic_type = array_pop($atomic_types);

            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = [...$atomic_types, ...array_values($atomic_type->as->getAtomicTypes())];

                continue;
            }

            if ($atomic_type instanceof TKeyedArray) {
                $atomic_type = $atomic_type->getGenericArrayType();
            }

            if ($atomic_type instanceof TArray) {
                $value_types[] = $atomic_type->type_params[1];
            }
        }

        return $value_types !== [] ? Type::combineUnionTypeArray($value_types, null) : null;
    }

    /**
     * Whether a value of $type may be a string, unless it is known to be something else
     *
     * @psalm-pure
     */
    public static function mayBeString(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                // a template intersected with an object type (`T&Countable`) is an object, whatever its bound
                foreach ($atomic_type->extra_types as $extra_type) {
                    if ($extra_type->isObjectType()) {
                        continue 2;
                    }
                }

                if (self::mayBeString($atomic_type->as)) {
                    return true;
                }

                continue;
            }

            if ($atomic_type instanceof TConditional) {
                if (self::mayBeString($atomic_type->if_type) || self::mayBeString($atomic_type->else_type)) {
                    return true;
                }

                continue;
            }

            if (!$atomic_type->isObjectType()
                && !$atomic_type instanceof TInt
                && !$atomic_type instanceof TFloat
                && !$atomic_type instanceof TBool
                && !$atomic_type instanceof TNull
                && !$atomic_type instanceof TArray
                && !$atomic_type instanceof TKeyedArray
                && !$atomic_type instanceof TClassStringMap
                && !$atomic_type instanceof TIterable
                && !$atomic_type instanceof TResource
                && !$atomic_type instanceof TClosedResource
                && !$atomic_type instanceof TNever
                && !$atomic_type instanceof TVoid
                && !($atomic_type instanceof TMixed && $atomic_type->is_number)
            ) {
                return true;
            }
        }

        return false;
    }

    public static function castStringAttempt(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Union $stmt_type,
        PhpParser\Node\Expr $stmt,
        bool $report_issues = true,
    ): Union {
        $codebase = $statements_analyzer->codebase;

        $invalid_casts = [];
        $valid_strings = [];
        $castable_types = [];
        // what an invalid cast of an array gives, which only matters for the result type
        $array_strings = [];

        $stmt_type = self::resolveOperandType($stmt_type, $codebase);

        if (self::cantExist($stmt_type)) {
            return self::getNeverFrom($stmt_type)->setParentNodes($stmt_type->parent_nodes);
        }

        $atomic_types = $stmt_type->getAtomicTypes();

        $parent_nodes = $statements_analyzer->data_flow_graph
            ? self::getStringConversionParentNodes($statements_analyzer, $context, $stmt, $stmt_type)
            : [];

        while ($atomic_types) {
            $atomic_type = array_pop($atomic_types);

            $scalar_strings = self::castScalarToString($atomic_type);

            if ($scalar_strings !== null) {
                $valid_strings = [...$valid_strings, ...$scalar_strings];

                continue;
            }

            if ($atomic_type instanceof TClosedResource
               || $atomic_type instanceof TResource
            ) {
                $castable_types[] = new TNonEmptyString();

                continue;
            }

            if ($atomic_type instanceof TMixed
                || $atomic_type instanceof Scalar
            ) {
                $castable_types[] = new TString();

                continue;
            }

            if ($atomic_type instanceof TNamedObject
                || $atomic_type instanceof TObjectWithProperties
                || $atomic_type instanceof TCallableObject
            ) {
                foreach (self::getStringConvertedObjects([$atomic_type]) as $object) {
                    MethodCallPurityAnalyzer::signalImplicitToStringCall(
                        $statements_analyzer,
                        $context,
                        $stmt,
                        $object,
                        $stmt,
                    );
                }

                $object_string = self::castObjectToString($codebase, $atomic_type);

                if ($object_string !== null) {
                    $castable_types = [...$castable_types, ...array_values($object_string->getAtomicTypes())];

                    continue;
                }
            }

            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = array_merge($atomic_types, self::getTemplateBoundAtomics($atomic_type));

                continue;
            }

            // a callable is cast as the string it may be, not as the array or the object
            if ($atomic_type instanceof TCallable) {
                $atomic_types = array_merge($atomic_types, AtomicParts::splitCallable($atomic_type));

                continue;
            }

            if ($atomic_type instanceof TTypeVariable) {
                // A class-template type variable is castable through the bound
                // its construction inferred — as the TTemplateParam branch reads
                // through `as`. Resolve it so `(string) $var` sees that bound
                // instead of rejecting the bare variable as uncastable.
                $resolved = TypeVariableTracker::resolveTypeVariables(new Union([$atomic_type]), $codebase);

                if ($resolved->getId() !== $atomic_type->getId()) {
                    $atomic_types = array_merge($atomic_types, $resolved->getAtomicTypes());

                    continue;
                }
            }

            $invalid_casts[] = $atomic_type->getId();

            if (self::isArray($atomic_type)) {
                $array_strings[] = Type::getAtomicStringFromLiteral('Array');
            }
        }

        if ($invalid_casts && $report_issues) {
            $issue_class = $valid_strings || $castable_types ? PossiblyInvalidCast::class : InvalidCast::class;

            IssueBuffer::maybeAdd(
                new $issue_class(
                    $invalid_casts[0] . ' cannot be cast to string',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $valid_types = [...$valid_strings, ...$castable_types, ...$array_strings];

        // what can't be cast, other than arrays, may still be any string (e.g. an object with a __toString)
        if (count($array_strings) < count($invalid_casts)) {
            $valid_types[] = new TString();
        }

        return self::stripCastTaints(
            $statements_analyzer,
            TypeCombiner::combine($valid_types ?: [new TString()], $codebase),
            $stmt,
            $parent_nodes,
            'string',
            $stmt_type,
        );
    }

    /**
     * The strings a scalar or null is cast to, e.g. `'5'` for `5` and `decimal-int-string` for `int`, or null if
     * $atomic_type is neither
     *
     * @return list<Atomic>|null
     */
    public static function castScalarToString(Atomic $atomic_type): ?array
    {
        if ($atomic_type instanceof TFloat
            || $atomic_type instanceof TInt
            || $atomic_type instanceof TNumeric
        ) {
            if ($atomic_type instanceof TLiteralInt || $atomic_type instanceof TLiteralFloat) {
                return [Type::getAtomicStringFromLiteral(LiteralCast::toString($atomic_type->value))];
            }

            if ($atomic_type instanceof TNonspecificLiteralInt) {
                return [new TNonspecificLiteralString()];
            }

            if ($atomic_type instanceof TIntRange
                && $atomic_type->min_bound !== null
                && $atomic_type->max_bound !== null
            ) {
                if (($atomic_type->max_bound - $atomic_type->min_bound) < self::MAX_RANGE_LITERALS) {
                    $strings = [];
                    foreach (range($atomic_type->min_bound, $atomic_type->max_bound) as $literal_int_value) {
                        $strings[] = Type::getAtomicStringFromLiteral((string) $literal_int_value);
                    }

                    return $strings;
                }

                Perf\Collector::cap('literals.cast_int_range');
            }

            // an int is cast to its canonical decimal form
            if ($atomic_type instanceof TInt) {
                return [new TDecimalIntString()];
            }

            // a float is numeric unless it is infinite or not a number
            return [
                new TNumericString(),
                Type::getAtomicStringFromLiteral('INF'),
                Type::getAtomicStringFromLiteral('-INF'),
                Type::getAtomicStringFromLiteral('NAN'),
            ];
        }

        if ($atomic_type instanceof TString) {
            return [$atomic_type];
        }

        if ($atomic_type instanceof TNull || $atomic_type instanceof TFalse) {
            return [Type::getAtomicStringFromLiteral('')];
        }

        if ($atomic_type instanceof TTrue) {
            return [Type::getAtomicStringFromLiteral('1')];
        }

        if ($atomic_type instanceof TBool) {
            return [Type::getAtomicStringFromLiteral('1'), Type::getAtomicStringFromLiteral('')];
        }

        return null;
    }

    /**
     * @psalm-pure
     */
    public static function isNeverCastToEmptyString(Union $type): bool
    {
        if ($type->isUnionEmpty()) {
            return false;
        }

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $is_non_empty = $atomic_type instanceof TLiteralString
                ? $atomic_type->value !== ''
                : $atomic_type instanceof TNonEmptyString
                    || $atomic_type instanceof TNonEmptyNonspecificLiteralString
                    || $atomic_type instanceof TClassString
                    || $atomic_type instanceof TTraitString
                    || $atomic_type instanceof TInt
                    || $atomic_type instanceof TFloat
                    || $atomic_type instanceof TNumeric
                    || $atomic_type instanceof TTrue;

            if (!$is_non_empty) {
                return false;
            }
        }

        return true;
    }

    /**
     * The type that is contained in all the others, or the first one if there is none
     *
     * @param non-empty-list<Union> $types
     */
    private static function getNarrowestType(Codebase $codebase, array $types): Union
    {
        foreach ($types as $candidate) {
            foreach ($types as $other) {
                if (!UnionTypeComparator::isContainedBy($codebase, $candidate, $other)) {
                    continue 2;
                }
            }

            return $candidate;
        }

        return $types[0];
    }

    /**
     * What an object is cast to: what its __toString returns, or null if it has none. The value is every one of the
     * intersected types, so it is the narrowest of what their __toString methods return.
     */
    public static function castObjectToString(
        Codebase $codebase,
        TNamedObject|TObjectWithProperties|TCallableObject $atomic_type,
    ): ?Union {
        $return_types = AtomicTypeComparator::getToStringReturnTypes($codebase, $atomic_type);

        return $return_types !== [] ? self::getNarrowestType($codebase, $return_types) : null;
    }

    /**
     * The parent nodes of the string $expr, a value of $type, converts to. An object of a class with __toString
     * converts to what its __toString returns: when the value can only be such objects, and what their __toString
     * returns carries all their taints (see returnsTheTaintsOfTheObject()), their own taints only reach the string
     * through __toString, so what it does to them (e.g. escaping them) applies.
     *
     * @return array<string, DataFlowNode>
     */
    public static function getStringConversionParentNodes(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $expr,
        Union $type,
    ): array {
        $codebase = $statements_analyzer->codebase;

        $to_string_parent_nodes = [];
        $has_to_string = false;
        // whether the taints of the value itself may all reach the string
        $keeps_value_taints = false;
        $escaped_taints = null;

        $atomic_types = $type->getAtomicTypes();

        while ($atomic_types) {
            $atomic_type = array_pop($atomic_types);

            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = [...$atomic_types, ...self::getTemplateBoundAtomics($atomic_type)];

                continue;
            }

            $split_types = self::splitByIntersectedTemplate($atomic_type);

            if ($split_types !== null) {
                $atomic_types = [...$atomic_types, ...$split_types];

                continue;
            }

            // null and false convert to '': nothing of the value can reach the string
            if ($atomic_type instanceof TNull || $atomic_type instanceof TFalse) {
                continue;
            }

            $to_string_id = self::getToStringMethodId($codebase, $atomic_type);

            if ($to_string_id === null) {
                $keeps_value_taints = true;

                continue;
            }

            $has_to_string = true;

            $declaring_method_id = $codebase->methods->getDeclaringMethodId($to_string_id);

            $to_string_parent_nodes = array_merge(
                $to_string_parent_nodes,
                self::taintToStringResult($statements_analyzer, $context, $expr, $to_string_id, $declaring_method_id),
            );

            $var_id = ExpressionIdentifier::getExtendedVarId(
                $expr,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if (self::returnsTheTaintsOfTheObject($codebase, $context, $declaring_method_id, $var_id)) {
                continue;
            }

            $removed_taints = self::getDeclaredEscapes($codebase, $declaring_method_id);

            if ($removed_taints === 0) {
                $keeps_value_taints = true;
            } else {
                $escaped_taints = $escaped_taints === null ? $removed_taints : $escaped_taints & $removed_taints;
            }
        }

        if (!$has_to_string) {
            return $type->parent_nodes;
        }

        if ($keeps_value_taints) {
            return array_merge($to_string_parent_nodes, $type->parent_nodes);
        }

        if ($escaped_taints !== null) {
            return array_merge(
                $to_string_parent_nodes,
                self::getEscapedObjectParentNodes($statements_analyzer, $expr, $type->parent_nodes, $escaped_taints),
            );
        }

        return self::getToStringConversionParentNodes(
            $statements_analyzer,
            $expr,
            $type->parent_nodes,
            $to_string_parent_nodes,
        );
    }

    /**
     * The __toString of an object type (of one of the types of an intersection), if it has one
     */
    private static function getToStringMethodId(Codebase $codebase, Atomic $atomic_type): ?MethodIdentifier
    {
        foreach (self::getStringConvertedObjects([$atomic_type]) as $object) {
            $method_id = new MethodIdentifier($object->value, '__tostring');

            if ($codebase->methods->methodExists($codebase, $method_id)) {
                return $method_id;
            }
        }

        return null;
    }

    /**
     * Whether what the __toString of an object returns carries all the taints of the object: its body must be analyzed
     * (what a method of a file that is only scanned, a dependency or a stub without flows, returns carries none), and
     * the object of a class tracked per instance (@psalm-taint-specialize) must be held in a variable, the receivers
     * whose taints a specialized call gets (see MethodCallReturnTypeFetcher::taintMethodCallResult())
     *
     * @psalm-mutation-free
     */
    private static function returnsTheTaintsOfTheObject(
        Codebase $codebase,
        Context $context,
        ?MethodIdentifier $to_string_id,
        ?string $var_id,
    ): bool {
        if ($to_string_id === null) {
            return false;
        }

        $to_string_storage = $codebase->methods->getStorage($to_string_id);

        if ($to_string_storage->location === null
            || !$codebase->config->isInProjectDirs($to_string_storage->location->file_path)
        ) {
            return false;
        }

        return !$to_string_storage->specialize_call
            || ($var_id !== null && isset($context->vars_in_scope[$var_id]));
    }

    /**
     * The parent nodes of the string conversion of objects whose __toString returns all their taints: in the taint
     * graph only what __toString returns, as the objects' own taints would bypass what __toString does to them; in
     * the variable use graph the objects too, as the conversion uses them
     *
     * @param array<string, DataFlowNode> $object_parent_nodes
     * @param array<string, DataFlowNode> $to_string_parent_nodes
     * @return array<string, DataFlowNode>
     */
    private static function getToStringConversionParentNodes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        array $object_parent_nodes,
        array $to_string_parent_nodes,
    ): array {
        $graph = $statements_analyzer->data_flow_graph;

        if ($graph instanceof TaintFlowGraph) {
            return $to_string_parent_nodes;
        }

        if (!$graph instanceof CombinedFlowGraph || $object_parent_nodes === []) {
            return array_merge($to_string_parent_nodes, $object_parent_nodes);
        }

        $conversion_node = DataFlowNode::getForAssignment(
            'string conversion',
            new CodeLocation($statements_analyzer, $expr),
        );

        $graph->addNode($conversion_node);

        foreach ($to_string_parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $conversion_node, '=');
        }

        foreach ($object_parent_nodes as $parent_node) {
            $graph->variable_use_graph->addPath($parent_node, $conversion_node, '=');
        }

        return [$conversion_node->id => $conversion_node];
    }

    /**
     * Route the parent nodes of a scalar cast through a pass-through node that strips the
     * taints which cannot survive the target scalar type (see Union::getTaintsToRemove()):
     * casting to int/float removes every non-numeric taint, casting to bool every
     * non-bool taint, and casting to string the array/object-only taints (e.g. nosql).
     *
     * The pass-through node is added to the active data-flow graph so variable-use tracking
     * stays intact in every mode; the removed_taints on the edge is ignored by the
     * variable-use graph and only takes effect for taint analysis.
     *
     * @param array<string, DataFlowNode> $parent_nodes
     */
    private static function stripCastTaints(
        StatementsAnalyzer $statements_analyzer,
        Union $result_type,
        PhpParser\Node\Expr $stmt,
        array $parent_nodes,
        string $cast_type,
        ?Union $cast_value_type,
    ): Union {
        if (!$graph = $statements_analyzer->data_flow_graph) {
            return $result_type;
        }

        $removed_taints = 0;

        if ($cast_type !== 'string') {
            $result_type = $result_type->setFromTypeVariable(false);
        } elseif ($cast_value_type?->isFromTypeVariable() === true) {
            $result_type = $result_type->setFromTypeVariable(true);
            $removed_taints = TaintKind::ARRAY_ONLY;
        }

        $removed_taints |= $result_type->getTaintsToRemove($statements_analyzer->codebase->getInputTaints());

        if ($removed_taints !== 0 && $parent_nodes) {
            $cast_node = DataFlowNode::getForAssignment(
                $cast_type . '-cast',
                new CodeLocation($statements_analyzer, $stmt),
            );
            $graph->addNode($cast_node);
            $path_type = $cast_type . '-cast' . self::getArrayConversionSuffix($cast_value_type);

            foreach ($parent_nodes as $parent_node) {
                $graph->addPath(
                    $parent_node,
                    $cast_node,
                    $path_type,
                    0,
                    $removed_taints,
                );
            }

            if ($statements_analyzer->taint_flow_graph && $cast_type === 'string') {
                UrlHosts::recordCast($statements_analyzer->taint_flow_graph, $parent_nodes, $cast_node);
                CanonicalPaths::recordFlow($statements_analyzer->taint_flow_graph, $parent_nodes, $cast_node);
            }

            $parent_nodes = [$cast_node->id => $cast_node];
        }

        return $result_type->setParentNodes($parent_nodes);
    }

    /**
     * What `(array) $x` is, for an $operand_type whose type variables are resolved
     */
    private static function getArrayCastType(
        StatementsAnalyzer $statements_analyzer,
        ?Union $operand_type,
        PhpParser\Node\Expr $stmt,
    ): Union {
        $permissible_atomic_types = [];

        foreach ($operand_type?->getAtomicTypes() ?? [] as $operand_atomic) {
            $bound_types = self::readTemplateBounds([$operand_atomic]);

            // the cast keeps a template that is always an array, and puts one that is always a scalar in a list
            $is_array = array_all($bound_types, self::isArray(...));
            $is_scalar = array_all($bound_types, static fn(Atomic $bound_type): bool => $bound_type instanceof Scalar);

            foreach ($is_array || $is_scalar ? [$operand_atomic] : $bound_types as $type) {
                if ($is_scalar
                    || $type instanceof Scalar
                    // a closure has no properties: it becomes the only element
                    || ($type instanceof TNamedObject && strtolower($type->value) === 'closure')
                ) {
                    $permissible_atomic_types[] = TKeyedArray::make([new Union([$type])], null, null, true);
                } elseif ($is_array || self::isArray($type)) {
                    $permissible_atomic_types[] = $type;
                } elseif ($type instanceof TNull) {
                    $permissible_atomic_types[] = new TArray([Type::getNever(), Type::getNever()]);
                } elseif ($type instanceof TObjectWithProperties) {
                    $permissible_atomic_types[] = $type->properties === []
                        ? Type::getArrayAtomic()
                        : TKeyedArray::make(
                            $type->properties,
                            null,
                            [Type::getArrayKey(), Type::getMixed()],
                        );
                } elseif ($type instanceof TNamedObject
                    && ($object_array_type = self::getArrayCastTypeOfObject($statements_analyzer->codebase, $type))
                ) {
                    $permissible_atomic_types[] = $object_array_type;
                } else {
                    $permissible_atomic_types = [];
                    break 2;
                }
            }
        }

        $array_type = $permissible_atomic_types !== []
            ? TypeCombiner::combine($permissible_atomic_types)
            : Type::getArray();

        if ($statements_analyzer->data_flow_graph) {
            $array_type = $array_type->setParentNodes($operand_type->parent_nodes ?? []);

            // an object gives its properties
            $properties_node = $operand_type === null
                ? null
                : ReceiverPropertyTaints::readAsArray(
                    $statements_analyzer,
                    $operand_type,
                    new CodeLocation($statements_analyzer, $stmt),
                    false,
                );

            if ($properties_node !== null) {
                $array_type = $array_type->addParentNodes([$properties_node->id => $properties_node]);
            }
        }

        return $array_type;
    }

    /**
     * What `(array)` gives for an object of a class declared in PHP code: an element for each property of the object,
     * the private ones of its parent classes included. The key of a protected property is its name prefixed with
     * "\0*\0", the key of a private one its name prefixed with "\0", the class and "\0". Null for a class built into
     * PHP other than an exception or error, or extending one.
     */
    private static function getArrayCastTypeOfObject(Codebase $codebase, TNamedObject $object_type): ?Atomic
    {
        if ($object_type instanceof TEnumCase) {
            return GetObjectVarsReturnTypeProvider::getEnumCaseVars($codebase, $object_type);
        }

        $class_storage = $codebase->classlikes->getStorageFor($object_type->value);

        if ($class_storage === null) {
            return null;
        }

        $class_storages = [$class_storage];

        foreach ($class_storage->parent_classes as $parent_class) {
            $class_storages[] = $codebase->classlikes->getStorageFor($parent_class);
        }

        $properties = [];
        $has_unknown_properties = false;

        foreach ($class_storages as $storage) {
            if ($storage === null) {
                return null;
            }

            if (!$storage->user_defined) {
                // other classes built into PHP may give what they hold instead (an ArrayObject its array)
                if (!self::isBuiltInThrowableClass($storage)) {
                    return null;
                }

                // its stub may leave properties out
                $has_unknown_properties = true;
            }

            foreach ($storage->appearing_property_ids as $name => $property_id) {
                $property_storage = $codebase->properties->getStorage($property_id);

                // a virtual property has no value to list, unlike to give to get_object_vars()
                if ($property_storage->is_static || $property_storage->is_virtual) {
                    continue;
                }

                if ($property_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
                    // a class lists the private properties of the class it extends with that class only
                    if (strtolower(explode('::$', $property_id)[0]) !== strtolower($storage->name)) {
                        continue;
                    }

                    $key = "\0" . $storage->name . "\0" . $name;
                } elseif ($storage !== $class_storage) {
                    // the class lists the public and protected properties of the classes it extends itself
                    continue;
                } else {
                    $key = $property_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PROTECTED
                        ? "\0*\0" . $name
                        : $name;
                }

                $properties[$key] = GetObjectVarsReturnTypeProvider::getPropertyTypeOfObject(
                    $codebase,
                    $property_id,
                    $object_type,
                    $class_storage,
                    null,
                    null,
                );
            }
        }

        $fallback_params = $has_unknown_properties
            || GetObjectVarsReturnTypeProvider::mayHaveUndeclaredProperties($codebase, $class_storage)
                ? [Type::getArrayKey(), Type::getMixed()]
                : null;

        if ($properties === []) {
            return $fallback_params === null ? Type::getEmptyArrayAtomic() : new TArray($fallback_params);
        }

        return TKeyedArray::make($properties, null, $fallback_params);
    }

    /**
     * Whether the class is Exception or Error, or a class built into PHP extending one: they have no other
     * array cast than the one of a class declared in PHP code
     *
     * @psalm-capabilities read-props
     */
    private static function isBuiltInThrowableClass(ClassLikeStorage $storage): bool
    {
        $name_lc = strtolower($storage->name);

        return $name_lc === 'exception'
            || $name_lc === 'error'
            || isset($storage->parent_classes['exception'])
            || isset($storage->parent_classes['error']);
    }

    /**
     * What `settype($x, $type_name)` leaves in $x: what the cast of the same name gives, or null if $type_name isn't
     * a type settype() converts to
     */
    public static function getSettypeOutType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Union $operand_type,
        PhpParser\Node\Expr $stmt,
        string $type_name,
    ): ?Union {
        $operand_type = self::resolveOperandType($operand_type, $statements_analyzer->codebase);

        $type = match (strtolower($type_name)) {
            'int', 'integer' => self::castNumericAttempt($statements_analyzer, $operand_type, $stmt, 'int'),
            'float', 'double' => self::castNumericAttempt($statements_analyzer, $operand_type, $stmt, 'float'),
            'string' => self::castStringAttempt($statements_analyzer, $context, $operand_type, $stmt),
            'bool', 'boolean' => self::stripCastTaints(
                $statements_analyzer,
                self::getBoolCastType($operand_type),
                $stmt,
                $operand_type->parent_nodes,
                'bool',
                $operand_type,
            ),
            'array' => self::getArrayCastType($statements_analyzer, $operand_type, $stmt),
            'object' => self::getObjectCastType($operand_type)->setParentNodes($operand_type->parent_nodes),
            'null' => Type::getNull(),
            default => null,
        };

        if ($type !== null && !$type->isNull() && self::cantExist($operand_type)) {
            $type = self::getNeverFrom($operand_type)->setParentNodes($type->parent_nodes);
        }

        if ($type === null || $type->parent_nodes === [] || !($graph = $statements_analyzer->data_flow_graph)) {
            return $type;
        }

        // like an assignment of the cast: the variable no longer holds the value it had
        $settype_node = DataFlowNode::getForAssignment(
            'settype',
            new CodeLocation($statements_analyzer, $stmt),
        );
        $graph->addNode($settype_node);

        foreach ($type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $settype_node, '=');
        }

        return $type->setParentNodes([$settype_node->id => $settype_node]);
    }

    /**
     * What `(object) $x` is: an array, a scalar or null always becomes an stdClass, which has the properties of a
     * single shaped array
     *
     * @psalm-pure
     */
    public static function getObjectCastType(Union $operand_type): Union
    {
        $std_class = ['stdclass' => new TNamedObject('stdClass')];
        $object_types = [];

        foreach (self::readTemplateBounds($operand_type->getAtomicTypes()) as $type) {
            if ($type instanceof Scalar) {
                $object_types[] = new TObjectWithProperties(['scalar' => new Union([$type])], [], $std_class);
            } elseif ($type instanceof TKeyedArray) {
                $object_types[] = new TObjectWithProperties($type->properties, [], $std_class);
            } elseif (self::isArray($type) || $type instanceof TNull) {
                $object_types[] = new TNamedObject('stdClass');
            } else {
                return Type::getObject();
            }
        }

        // the properties of one shape would be wrong for the other parts of a union
        return new Union(count($object_types) === 1 ? $object_types : [new TNamedObject('stdClass')]);
    }

    /**
     * The suffix of the type of an edge converting a value of type $type to a scalar when that value may be an
     * array: converted, an array becomes "Array" (or 0/1), so the conversion takes no taint the flow put in an
     * element of it, or in a key (see TaintFlowGraph::convertsTheArrayHoldingTheTaint()). Without its type, the value
     * may be an array.
     *
     * @psalm-pure
     */
    public static function getArrayConversionSuffix(?Union $type): string
    {
        if ($type === null) {
            return TaintFlowGraph::ARRAY_CONVERSION_SUFFIX;
        }

        foreach ($type->getAtomicTypes() as $atomic) {
            if (self::isArray($atomic)
                || $atomic instanceof TMixed
                || $atomic instanceof TIterable
                || ($atomic instanceof TTemplateParam && self::getArrayConversionSuffix($atomic->as) !== '')
            ) {
                return TaintFlowGraph::ARRAY_CONVERSION_SUFFIX;
            }
        }

        return '';
    }

    private static function checkExprGeneralUse(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Cast $stmt,
        Context $context,
    ): bool {
        $was_inside_general_use = $context->inside_general_use;
        $context->inside_general_use = true;
        $retVal = ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context);
        $context->inside_general_use = $was_inside_general_use;
        return $retVal;
    }

    private static function checkRedundancy(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Cast $stmt,
        ?Union $operand_type,
        bool $is_redundant,
    ): void {
        if ($operand_type !== null && $is_redundant) {
            self::handleRedundantCast($operand_type, $statements_analyzer, $stmt);
        } else {
            self::keepCast($statements_analyzer, $stmt);
        }
    }

    private static function handleRedundantCast(
        Union $maybe_type,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Cast $stmt,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $cast = match (true) {
            $stmt instanceof PhpParser\Node\Expr\Cast\Int_ => 'int',
            $stmt instanceof PhpParser\Node\Expr\Cast\Double => 'float',
            $stmt instanceof PhpParser\Node\Expr\Cast\Bool_ => 'bool',
            $stmt instanceof PhpParser\Node\Expr\Cast\String_ => 'string',
            $stmt instanceof PhpParser\Node\Expr\Cast\Object_ => 'object',
            $stmt instanceof PhpParser\Node\Expr\Cast\Array_ => 'array',
            default => throw new UnexpectedValueException('Unexpected redundant cast ' . $stmt::class),
        };
        $message = 'Redundant cast (' . $cast . ') applied to ' . $maybe_type->getId();

        if ($maybe_type->from_docblock || $maybe_type->kind_from_docblock) {
            $issue = new RedundantCastGivenDocblockType(
                $message . ' given docblock-provided type',
                new CodeLocation($statements_analyzer, $stmt),
            );
        } else {
            $issue = new RedundantCast(
                $message,
                new CodeLocation($statements_analyzer, $stmt),
            );
        }

        if ($codebase->shouldFixIssueType(
            $issue::getIssueType(),
            $statements_analyzer->getFilePath(),
            $statements_analyzer->getSuppressedIssues(),
        ) && $statements_analyzer->isEveryAnalysisOfItsCode()) {
            FileManipulationBuffer::add(
                $statements_analyzer->getFilePath(),
                [self::getCastRemoval($codebase, $statements_analyzer->getFilePath(), $stmt)],
            );
        }

        IssueBuffer::maybeAdd($issue, $statements_analyzer->getSuppressedIssues());
    }

    /**
     * Another analysis of the cast (a pass over a loop, a class using a trait) may find it redundant for its types
     */
    private static function keepCast(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Expr\Cast $stmt): void
    {
        $codebase = $statements_analyzer->codebase;

        if ($codebase->alter_code
            && (isset($codebase->issues_to_fix['RedundantCast'])
                || isset($codebase->issues_to_fix['RedundantCastGivenDocblockType']))
        ) {
            FileManipulationBuffer::veto(
                $statements_analyzer->getFilePath(),
                self::getCastRemoval($codebase, $statements_analyzer->getFilePath(), $stmt),
            );
        }
    }

    private static function getCastRemoval(
        Codebase $codebase,
        string $file_path,
        PhpParser\Node\Expr\Cast $stmt,
    ): FileManipulation {
        $cast_start = (int) $stmt->getAttribute('startFilePos');

        preg_match('/\G\(\s*\w+\s*\)\s*/', $codebase->getFileContents($file_path), $cast_token, 0, $cast_start);

        return new FileManipulation($cast_start, $cast_start + strlen($cast_token[0] ?? ''), '');
    }

    /**
     * The parent nodes of what the __toString $expr converts through returns
     *
     * @return array<string, DataFlowNode>
     */
    private static function taintToStringResult(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $expr,
        MethodIdentifier $to_string_id,
        ?MethodIdentifier $declaring_method_id,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $self_class = null;

        $return_type = $codebase->getMethodReturnType($to_string_id, $self_class) ?? Type::getString();

        MethodCallReturnTypeFetcher::taintMethodCallResult(
            $statements_analyzer,
            $return_type,
            $expr,
            $expr,
            [],
            $to_string_id,
            $declaring_method_id,
            $to_string_id->fq_class_name . '::__toString',
            $context,
        );

        return $return_type->parent_nodes;
    }

    /**
     * The taints a __toString that isn't analyzed declares it escapes (`@psalm-taint-escape`)
     *
     * @psalm-mutation-free
     */
    private static function getDeclaredEscapes(Codebase $codebase, ?MethodIdentifier $to_string_id): int
    {
        return $to_string_id === null ? 0 : $codebase->methods->getStorage($to_string_id)->removed_taints;
    }

    /**
     * The parent nodes of the string objects convert to through a __toString that isn't analyzed (a dependency, a
     * stub) but declares the taints it escapes: their own taints, less those (only when every such __toString escapes
     * them)
     *
     * @param array<string, DataFlowNode> $object_parent_nodes
     * @return array<string, DataFlowNode>
     */
    private static function getEscapedObjectParentNodes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        array $object_parent_nodes,
        int $escaped_taints,
    ): array {
        $graph = $statements_analyzer->data_flow_graph;

        if ($graph === null || $object_parent_nodes === []) {
            return $object_parent_nodes;
        }

        $conversion_node = DataFlowNode::getForAssignment(
            'escaping string conversion',
            new CodeLocation($statements_analyzer, $expr),
        );

        $graph->addNode($conversion_node);

        foreach ($object_parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $conversion_node, '=', 0, $escaped_taints);
        }

        return [$conversion_node->id => $conversion_node];
    }

    /**
     * Reports the cast names PHP deprecates, whatever PHP version is analysed
     */
    private static function checkCastName(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Expr\Cast $stmt): void
    {
        [$name, $canonical_name] = match (true) {
            $stmt instanceof PhpParser\Node\Expr\Cast\Int_
                && $stmt->getAttribute('kind') === PhpParser\Node\Expr\Cast\Int_::KIND_INTEGER
                => ['integer', 'int'],
            $stmt instanceof PhpParser\Node\Expr\Cast\Bool_
                && $stmt->getAttribute('kind') === PhpParser\Node\Expr\Cast\Bool_::KIND_BOOLEAN
                => ['boolean', 'bool'],
            $stmt instanceof PhpParser\Node\Expr\Cast\Double
                && $stmt->getAttribute('kind') === PhpParser\Node\Expr\Cast\Double::KIND_DOUBLE
                => ['double', 'float'],
            $stmt instanceof PhpParser\Node\Expr\Cast\String_
                && $stmt->getAttribute('kind') === PhpParser\Node\Expr\Cast\String_::KIND_BINARY
                => ['binary', 'string'],
            default => [null, null],
        };

        if ($name !== null) {
            IssueBuffer::maybeAdd(
                new DeprecatedSyntax(
                    PhpDeprecations::getDeprecatedSinceMessage(
                        'The (' . $name . ') cast',
                        8_05_00,
                        '(' . $canonical_name . ')',
                    ),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }
}
