<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\CoalesceAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Issue\DocblockTypeContradiction;
use Psalm\Issue\RedundantPropertyInitializationCheck;
use Psalm\Issue\TypeDoesNotContainType;
use Psalm\IssueBuffer;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\ArrayKeyDoesNotExist;
use Psalm\Storage\Assertion\DoesNotHaveAtLeastCount;
use Psalm\Storage\Assertion\DoesNotHaveExactCount;
use Psalm\Storage\Assertion\DoesNotHaveMethod;
use Psalm\Storage\Assertion\Empty_;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\HasAtLeastCount;
use Psalm\Storage\Assertion\IsGreaterThanOrEqualTo;
use Psalm\Storage\Assertion\IsLessThanOrEqualTo;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotIsset;
use Psalm\Storage\Assertion\IsNotLooselyEqual;
use Psalm\Storage\Assertion\NotNonEmptyCountable;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TDecimalIntString;
use Psalm\Type\Atomic\TEmptyMixed;
use Psalm\Type\Atomic\TEmptyNumeric;
use Psalm\Type\Atomic\TEmptyScalar;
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
use Psalm\Type\Atomic\TNonDecimalIntString;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_filter;
use function array_map;
use function array_push;
use function array_slice;
use function count;
use function max;
use function str_contains;
use function str_starts_with;
use function strpbrk;
use function strtolower;

/**
 * @internal
 */
final class SimpleNegatedAssertionReconciler extends Reconciler
{
    /**
     * @param  string[]   $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    public static function reconcile(
        Codebase $codebase,
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key = null,
        bool $negated = false,
        ?CodeLocation $code_location = null,
        array $suppressed_issues = [],
        int &$failed_reconciliation = Reconciler::RECONCILIATION_EMPTY,
        bool $is_equality = false,
        bool $inside_loop = false,
        ?string $file_path = null,
    ): ?Union {
        if ($assertion instanceof IsNotIsset) {
            return self::reconcileNotIsset($existing_var_type, $key, $code_location, $suppressed_issues);
        }

        if ($assertion instanceof ArrayKeyDoesNotExist) {
            return Type::getNever();
        }

        if ($assertion instanceof DoesNotHaveMethod) {
            return self::reconcileDoesNotHaveMethod(
                $assertion,
                $codebase,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
            );
        }

        if ($assertion instanceof Falsy || $assertion instanceof Empty_) {
            return self::reconcileFalsyOrEmpty(
                $assertion,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
            );
        }

        if ($assertion instanceof NotNonEmptyCountable) {
            return self::reconcileNotNonEmptyCountable(
                $assertion,
                $codebase,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                1,
            );
        }

        if ($assertion instanceof DoesNotHaveAtLeastCount) {
            return self::reconcileNotNonEmptyCountable(
                $assertion,
                $codebase,
                $existing_var_type,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
                $assertion->count,
            );
        }

        if ($assertion instanceof DoesNotHaveExactCount) {
            // a list has as many items as it has required ones or more: one more than that if it isn't that many
            if (array_all(
                $existing_var_type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TKeyedArray
                    && $atomic->is_list
                    && $atomic->getMinCount() === $assertion->count
                    && (count($atomic->properties) > $assertion->count || $atomic->fallback_params !== null),
            )) {
                return SimpleAssertionReconciler::reconcile(
                    new HasAtLeastCount($assertion->count + 1),
                    $codebase,
                    $existing_var_type,
                    $key,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                    $failed_reconciliation,
                    $inside_loop,
                    $file_path,
                );
            }

            // a list that can't have more items has fewer
            if (array_all(
                $existing_var_type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TKeyedArray
                    && $atomic->is_list
                    && $atomic->getMinCount() < $assertion->count
                    && $atomic->getMaxCount() === $assertion->count,
            )) {
                return self::reconcileNotNonEmptyCountable(
                    $assertion,
                    $codebase,
                    $existing_var_type,
                    $key,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                    $assertion->count,
                );
            }

            return $existing_var_type;
        }

        if ($assertion instanceof IsLessThanOrEqualTo || $assertion instanceof IsGreaterThanOrEqualTo) {
            return IntBoundReconciler::reconcile(
                $assertion,
                $existing_var_type,
                $inside_loop,
                $key,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        $assertion_type = $assertion->getAtomicType();

        if ($assertion_type === null) {
            return null;
        }

        if (!$existing_var_type->hasMixed()) {
            if (self::isKind($assertion_type)) {
                return self::reconcileKind(
                    $assertion_type,
                    $assertion,
                    $codebase,
                    $existing_var_type,
                    $key,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                    $failed_reconciliation,
                    $is_equality,
                );
            }

            if ($assertion_type instanceof TNull) {
                return self::reconcileNull(
                    $assertion,
                    $existing_var_type,
                    $key,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                    $failed_reconciliation,
                    $is_equality,
                );
            }

            if ($assertion_type instanceof TTrue || $assertion_type instanceof TFalse) {
                return self::reconcileBoolLiteral(
                    $assertion_type instanceof TTrue,
                    $assertion,
                    $codebase,
                    $existing_var_type,
                    $key,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                    $failed_reconciliation,
                    $is_equality,
                );
            }
        }

        if ($assertion_type instanceof TCallable && !self::isComparedWithOneValue($assertion)) {
            return self::reconcileCallable(
                $existing_var_type,
                $codebase,
                $assertion_type,
                $file_path ?? $code_location?->file_path,
            );
        }

        return null;
    }

    /**
     * @param string[] $suppressed_issues
     */
    private static function reconcileNotIsset(
        Union $existing_var_type,
        ?string $key,
        ?CodeLocation $code_location,
        array $suppressed_issues,
    ): Union {
        if ($existing_var_type->possibly_undefined) {
            // a variable that is not set reads as null (and may still be undefined), an offset or a property
            // that is not set has no value unless it can hold an explicit null
            return ($key !== null && str_starts_with($key, '$') && strpbrk($key, '[-:') === false)
                || self::mayHoldNull($existing_var_type)
                ? Type::getNull()->setPossiblyUndefined(true)
                : Type::getNever();
        }

        if (!$existing_var_type->isNullable()
            && $existing_var_type->initialized
            && !$existing_var_type->ignore_isset
            && $key
            && !str_contains($key, '[')
            && (!$existing_var_type->hasMixed() || $existing_var_type->isAlwaysTruthy())
        ) {
            if ($code_location) {
                if ($existing_var_type->from_static_property) {
                    IssueBuffer::maybeAdd(
                        new RedundantPropertyInitializationCheck(
                            'Static property ' . $key . ' with type '
                                . $existing_var_type
                                . ' has unexpected isset check — should it be nullable?',
                            $code_location,
                        ),
                        $suppressed_issues,
                    );
                } elseif ($existing_var_type->from_property) {
                    IssueBuffer::maybeAdd(
                        new RedundantPropertyInitializationCheck(
                            'Property ' . $key . ' with type '
                                . $existing_var_type . ' should already be set in the constructor',
                            $code_location,
                        ),
                        $suppressed_issues,
                    );
                } elseif ($existing_var_type->from_docblock) {
                    IssueBuffer::maybeAdd(
                        new DocblockTypeContradiction(
                            'Cannot resolve types for '
                                . CoalesceAnalyzer::getDisplayName($key, $code_location)
                                . ' with docblock-defined type '
                                . $existing_var_type . ' and !isset assertion',
                            $code_location,
                            'cannot resolve !isset ' . $existing_var_type . ' '
                                . CoalesceAnalyzer::getDisplayName($key, $code_location),
                        ),
                        $suppressed_issues,
                    );
                } else {
                    IssueBuffer::maybeAdd(
                        new TypeDoesNotContainType(
                            'Cannot resolve types for '
                                . CoalesceAnalyzer::getDisplayName($key, $code_location) . ' with type '
                                . $existing_var_type . ' and !isset assertion',
                            $code_location,
                            'cannot resolve !isset ' . $existing_var_type . ' '
                                . CoalesceAnalyzer::getDisplayName($key, $code_location),
                        ),
                        $suppressed_issues,
                    );
                }
            }

            return Type::getNever();
        }

        // a typed property that nothing initializes (see InstancePropertyFetchAnalyzer) has no value when it is
        // not set: reading it throws
        if ($existing_var_type->ignore_isset
            && !$existing_var_type->initialized
            && !$existing_var_type->isNullable()
        ) {
            return Type::getNever();
        }

        // a property that is not set stays uninitialized
        return Type::getNull()->setProperties(['initialized' => $existing_var_type->initialized]);
    }

    private static function reconcileCallable(
        Union $existing_var_type,
        Codebase $codebase,
        TCallable $assertion_type,
        ?string $file_path,
    ): Union {
        $existing_var_type = $existing_var_type->getBuilder();
        foreach ($existing_var_type->getAtomicTypes() as $atomic_key => $type) {
            if ($type instanceof TTemplateParam && !$type->as->isMixed()) {
                $as = self::reconcileCallable($type->as, $codebase, $assertion_type, $file_path);
                $existing_var_type->removeType($atomic_key);

                // a bound that holds nothing but callables drops the template
                if (!$as->isUnionEmpty()) {
                    $existing_var_type->addType($type->replaceAs($as));
                }

                continue;
            }

            if ($type instanceof TLiteralString
                && $codebase->functions->isNameOfAFunction($type->value, $file_path)
            ) {
                $existing_var_type->removeType($atomic_key);
                continue;
            }

            if ($type->isCallableType()) {
                $existing_var_type->removeType($atomic_key);
                continue;
            }

            $candidate_callable = CallableTypeComparator::getCallableFromAtomic(
                $codebase,
                $type,
                $assertion_type,
            );

            if ($candidate_callable) {
                $existing_var_type->removeType($atomic_key);
            }
        }

        return $existing_var_type->freeze();
    }

    /**
     * Whether the assertion is on one of the kinds of values that the `is_*()` functions check
     *
     * @psalm-pure
     */
    private static function isKind(Atomic $assertion_type): bool
    {
        return match ($assertion_type::class) {
            TObject::class,
            TScalar::class,
            TResource::class,
            TBool::class,
            TNumeric::class,
            TFloat::class,
            TInt::class,
            TString::class => true,
            TArray::class => $assertion_type->type_params[0]->isArrayKey()
                && $assertion_type->type_params[1]->isMixed(),
            default => false,
        };
    }

    /**
     * Whether all the values of a type are of the kind (see isKind())
     *
     * @psalm-pure
     */
    private static function isOfKind(Atomic $type, Atomic $kind): bool
    {
        return match ($kind::class) {
            TObject::class => $type->isObjectType(),
            TScalar::class => $type instanceof Scalar,
            TResource::class => $type instanceof TResource,
            TBool::class => $type instanceof TBool,
            TNumeric::class => $type->isNumericType(),
            TFloat::class => $type instanceof TFloat,
            TInt::class => $type instanceof TInt,
            TString::class => $type instanceof TString,
            TArray::class => $type instanceof TArray || $type instanceof TKeyedArray,
            default => false,
        };
    }

    /**
     * The disjoint types that a type is made of, those of a scalar as a runtime check proves them (not docblock-only)
     *
     * @return non-empty-list<Atomic>
     */
    private static function getParts(Atomic $type, Codebase $codebase): array
    {
        if ($type instanceof TIterable) {
            return AtomicParts::splitIterable($type, $codebase);
        }

        if ($type instanceof TCallable) {
            return AtomicParts::splitCallable($type);
        }

        $parts = AtomicParts::getKindParts($type);

        return $parts === null
            ? [$type]
            : array_map(static fn(Atomic $part): Atomic => $part->setFromDocblock(false), $parts);
    }

    /**
     * Whether a value of a type that is not of the kind may be equal to one of that kind, in a non-strict comparison
     */
    private static function canBeLooselyEqualToKind(Atomic $type, Atomic $kind, Codebase $codebase): bool
    {
        return match ($kind::class) {
            // `new Foo == true`, `null == 0`
            TScalar::class => true,
            // `1 == $object`, `true == $object`
            TObject::class => $type instanceof Scalar,
            // `5 == "5"`, `null == ""`, and an object with `__toString()` is compared as a string
            TString::class => $type instanceof Scalar
                || $type instanceof TNull
                || ($type->isObjectType() && SimpleAssertionReconciler::canBeStringableObject($codebase, $type)),
            // `false == []` and `null == []`
            TArray::class => $type instanceof TBool || $type instanceof TScalar || $type instanceof TNull,
            default => false,
        };
    }

    /**
     * Removes the values of a kind (see isKind()) from a type: the atomic types of that kind, and the parts of that
     * kind of those that stand for several, such as the array an iterable may be
     *
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileKind(
        Atomic $kind,
        Assertion $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        $compared_with_one_value = self::isComparedWithOneValue($assertion);
        // an integer calculation may have overflowed to a float
        $may_have_overflowed = !$is_equality && $existing_var_type->from_calculation;
        $remaining_types = [];
        $redundant = !($may_have_overflowed && $kind instanceof TFloat && $existing_var_type->hasInt());

        foreach ($existing_var_type->getAtomicTypes() as $type) {
            if ($type instanceof TTemplateParam) {
                $type = self::reconcileTemplateBound(
                    $type,
                    $kind,
                    $assertion,
                    $codebase,
                    $suppressed_issues,
                    $is_equality,
                    $redundant,
                );

                if ($type !== null) {
                    $remaining_types[] = $type;
                }

                continue;
            }

            if (self::isOfKind($type, $kind)) {
                $redundant = false;

                // a value that is not equal to any of the kind is not of it where the type has only one value
                if ($compared_with_one_value
                    || ($is_equality
                        && !$kind instanceof TResource
                        && (!$kind instanceof TBool || $type::class === TBool::class))
                ) {
                    $remaining_types[] = $type;
                } elseif ($may_have_overflowed && $kind instanceof TInt) {
                    $remaining_types[] = new TFloat();
                }

                continue;
            }

            $parts = self::getParts($type, $codebase);
            $other_parts = array_filter($parts, static fn(Atomic $part): bool => !self::isOfKind($part, $kind));

            if (count($other_parts) < count($parts)) {
                $redundant = false;

                if ($compared_with_one_value) {
                    $remaining_types[] = $type;
                } else {
                    array_push($remaining_types, ...$other_parts);
                }

                continue;
            }

            // a string may be numeric
            if (($kind instanceof TNumeric && $type instanceof TString)
                || ($assertion instanceof IsNotLooselyEqual
                    && self::canBeLooselyEqualToKind($type, $kind, $codebase))
            ) {
                $redundant = false;
            }

            // an iterable intersected with a class is only a Traversable
            $remaining_types[] = count($parts) === 1 ? $parts[0] : $type;
        }

        return self::finishReconciliation(
            $remaining_types
                ? TypeCombiner::combine($remaining_types)->setProperties([
                    'ignore_falsable_issues' => $existing_var_type->ignore_falsable_issues,
                    'ignore_nullable_issues' => $existing_var_type->ignore_nullable_issues,
                    'from_docblock' => $existing_var_type->from_docblock,
                ])
                : null,
            $redundant,
            !$is_equality
                || $kind instanceof TScalar
                || $kind instanceof TObject
                || $kind instanceof TString
                || $kind instanceof TArray,
            $existing_var_type,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * Asserts that count($a) < $count
     *
     * @param positive-int $count
     * @param   string[]  $suppressed_issues
     */
    private static function reconcileNotNonEmptyCountable(
        Assertion $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int $count,
    ): Union {
        $types = $existing_var_type->getAtomicTypes();
        $array_type = $types['array'] ?? null;

        if (!$array_type instanceof TArray && !$array_type instanceof TKeyedArray) {
            return $existing_var_type;
        }

        [$min_count, $max_count] = self::getCountBounds($array_type);
        $redundant = false;
        $narrowed_type = $existing_var_type->getBuilder();

        if ($min_count >= $count) {
            $narrowed_type->removeType('array');
        } elseif ($max_count !== null && $max_count < $count) {
            // a Countable object next to the array may hold the items the array lacks
            $redundant = count($types) === 1;
        } elseif ($array_type instanceof TKeyedArray
            && $array_type->is_list
            // past the shape size limit, the list keeps its fallback instead of an optional key per item
            && $count - 1 <= max(count($array_type->properties), $codebase->config->max_shaped_array_size)
        ) {
            $properties = array_slice($array_type->properties, 0, $count - 1);

            if ($array_type->fallback_params) {
                for ($x = count($properties); $x < $count - 1; $x++) {
                    $properties[] = $array_type->fallback_params[1]->setPossiblyUndefined(true);
                }
            }

            $list = $properties
                ? TKeyedArray::make($properties, null, null, true, $array_type->from_docblock)
                : Type::getEmptyArrayAtomic();
            $narrowed_type->removeType('array');
            $narrowed_type->addType($list instanceof TKeyedArray ? $list->keepFlagsOf($array_type) : $list);
        } elseif ($count === 1) {
            $narrowed_type->removeType('array');
            $narrowed_type->addType(Type::getEmptyArrayAtomic());
        }

        if (($redundant || $narrowed_type->isUnionEmpty()) && $key && $code_location) {
            self::triggerIssueForImpossible(
                $existing_var_type,
                $existing_var_type->getId(),
                $key,
                $assertion,
                $redundant,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        return $narrowed_type->freeze();
    }

    /**
     * The least and the most items an array may have, null when it may have any number
     *
     * @return array{int, int|null}
     * @psalm-mutation-free
     */
    private static function getCountBounds(TArray|TKeyedArray $array): array
    {
        if ($array instanceof TKeyedArray) {
            return [$array->getMinCount(), $array->getMaxCount()];
        }

        if ($array instanceof TNonEmptyArray) {
            return [$array->count ?? $array->min_count ?? 1, $array->count];
        }

        return [0, $array->isEmptyArray() ? 0 : null];
    }

    /**
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileNull(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        $types = $existing_var_type->getAtomicTypes();
        $redundant = true;

        if (isset($types['null'])) {
            $redundant = false;
            unset($types['null']);
        }

        foreach ($types as $type_key => $type) {
            if ($type instanceof TTemplateParam) {
                // a bound that holds nothing but null drops the template
                $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;
                $as = self::reconcileNull(
                    $assertion,
                    $type->as,
                    null,
                    false,
                    null,
                    $suppressed_issues,
                    $bound_failed_reconciliation,
                    $is_equality,
                );

                if ($as->isNever()) {
                    unset($types[$type_key]);
                } else {
                    $types[$type_key] = $type->replaceAs($as);
                }

                // TODO: This is technically wrong, but for some reason we get a
                // duplicated assertion here when using template types.
                $redundant = false;
            }
        }

        return self::finishReconciliation(
            $types ? $existing_var_type->setTypes($types) : null,
            $redundant,
            !$is_equality,
            $existing_var_type,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * @param bool $value the value asserted to be excluded
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileBoolLiteral(
        bool $value,
        Assertion $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $is_equality,
    ): Union {
        $types = $existing_var_type->getAtomicTypes();
        $redundant = true;

        if (isset($types['scalar'])) {
            $redundant = false;
        }
        if (isset($types['bool'])) {
            $redundant = false;
            $types[] = $value ? new TFalse() : new TTrue();
            unset($types['bool']);
        }
        $literal_key = $value ? 'true' : 'false';
        if (isset($types[$literal_key])) {
            $redundant = false;
            unset($types[$literal_key]);
        }

        foreach ($types as $k => $type) {
            if ($type instanceof TTemplateParam) {
                $type = self::reconcileTemplateBound(
                    $type,
                    $value ? new TTrue() : new TFalse(),
                    $assertion,
                    $codebase,
                    $suppressed_issues,
                    $is_equality,
                    $redundant,
                );

                if ($type === null) {
                    unset($types[$k]);
                } else {
                    $types[$k] = $type;
                }
            }
        }

        return self::finishReconciliation(
            $types ? $existing_var_type->setTypes($types) : null,
            $redundant,
            !$is_equality,
            $existing_var_type,
            $key,
            $assertion,
            $negated,
            $code_location,
            $suppressed_issues,
            $failed_reconciliation,
        );
    }

    /**
     * The falsy values of a type, or the type itself when Psalm has no type for them
     *
     * @return non-empty-list<Atomic>
     */
    private static function getFalsyParts(Atomic $type): array
    {
        if ($type instanceof TInt) {
            return $type instanceof TIntRange && !$type->contains(0) ? [$type] : [new TLiteralInt(0)];
        }

        if ($type instanceof TFloat) {
            return [new TLiteralFloat(0.0)];
        }

        if ($type instanceof TArray || $type instanceof TKeyedArray) {
            return [Type::getEmptyArrayAtomic()];
        }

        if ($type instanceof TNumeric) {
            return [new TEmptyNumeric()];
        }

        if ($type instanceof TString && !$type instanceof TLiteralString) {
            // "0" is the only falsy decimal int string, "" the only other falsy string
            if ($type instanceof TDecimalIntString) {
                return [Type::getAtomicStringFromLiteral('0')];
            }

            if ($type instanceof TNonDecimalIntString) {
                return [Type::getAtomicStringFromLiteral('')];
            }

            $refinements = StringRefinement::get($type);

            if ($refinements === null || ($refinements & StringRefinement::NON_FALSY) !== 0) {
                return [$type];
            }

            return ($refinements & StringRefinement::NON_EMPTY) !== 0
                ? [Type::getAtomicStringFromLiteral('0')]
                : [Type::getAtomicStringFromLiteral(''), Type::getAtomicStringFromLiteral('0')];
        }

        return match ($type::class) {
            TBool::class => [new TFalse()],
            TMixed::class => [new TEmptyMixed()],
            TScalar::class => [new TEmptyScalar()],
            TArrayKey::class => [
                new TLiteralInt(0),
                Type::getAtomicStringFromLiteral(''),
                Type::getAtomicStringFromLiteral('0'),
            ],
            default => [$type],
        };
    }

    /**
     * @param   Falsy|Empty_ $assertion
     * @param   string[]  $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileFalsyOrEmpty(
        Assertion $assertion,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
        bool $report = true,
    ): Union {
        // a value that may be undefined is empty without being falsy
        $possibly_undefined = $existing_var_type->possibly_undefined || $existing_var_type->possibly_undefined_from_try;
        $redundant = !$possibly_undefined;
        $types = [];

        foreach ($existing_var_type->getAtomicTypes() as $type) {
            //if any atomic in the union is always truthy, we remove it. If not always falsy, we mark the check
            //as not redundant.
            if (!$possibly_undefined && $type->isTruthy()) {
                $redundant = false;

                continue;
            }

            if (!$type->isFalsy()) {
                $redundant = false;
            }

            $types[] = $type;
        }

        if ($redundant || !$types) {
            return self::finishReconciliation(
                $types ? $existing_var_type : null,
                $redundant,
                $report,
                $existing_var_type,
                $key,
                $assertion,
                $negated,
                $code_location,
                $suppressed_issues,
                $failed_reconciliation,
            );
        }

        $falsy_types = [];

        foreach ($types as $type) {
            if (!$type instanceof TTemplateParam) {
                array_push($falsy_types, ...self::getFalsyParts($type));

                continue;
            }

            // Narrowing the bound alone would discard objects made falsy by the intersection.
            if (!$type->as->isMixed()
                && !array_any(
                    $type->extra_types,
                    static fn(Atomic $extra): bool => $extra->isObjectThatMayBeFalsy(),
                )
            ) {
                $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;

                // where the value may be undefined, a bound that is never falsy is no issue
                $as = self::reconcileFalsyOrEmpty(
                    $assertion,
                    $type->as,
                    $key,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                    $bound_failed_reconciliation,
                    $report && !$possibly_undefined,
                );

                if ($bound_failed_reconciliation !== Reconciler::RECONCILIATION_EMPTY) {
                    $type = $type->replaceAs($as);
                }
            }

            $falsy_types[] = $type;
        }

        return $existing_var_type
            ->setTypes($falsy_types)
            ->setProperties(['from_docblock' => $existing_var_type->from_docblock]);
    }

    /**
     * Applies the assertion to the template's bound, or returns null when no type of the bound passes it
     *
     * @param string[] $suppressed_issues
     */
    private static function reconcileTemplateBound(
        TTemplateParam $type,
        Atomic $assertion_type,
        Assertion $assertion,
        Codebase $codebase,
        array $suppressed_issues,
        bool $is_equality,
        bool &$redundant,
    ): ?TTemplateParam {
        if ($is_equality || $type->as->isMixed()) {
            $redundant = false;

            return $type;
        }

        $bound_failed_reconciliation = Reconciler::RECONCILIATION_OK;

        $as = $assertion_type instanceof TTrue || $assertion_type instanceof TFalse
            ? self::reconcileBoolLiteral(
                $assertion_type instanceof TTrue,
                $assertion,
                $codebase,
                $type->as,
                null,
                false,
                null,
                $suppressed_issues,
                $bound_failed_reconciliation,
                false,
            )
            : self::reconcileKind(
                $assertion_type,
                $assertion,
                $codebase,
                $type->as,
                null,
                false,
                null,
                $suppressed_issues,
                $bound_failed_reconciliation,
                false,
            );

        $redundant = $redundant && $bound_failed_reconciliation === Reconciler::RECONCILIATION_REDUNDANT;

        return $bound_failed_reconciliation === Reconciler::RECONCILIATION_EMPTY ? null : $type->replaceAs($as);
    }

    /**
     * Only code that is analysed guarantees a method: the methods of builtin classes can depend on how the extension
     * was compiled, and a method existence provider can report methods that don't exist at runtime
     */
    private static function isMethodAlwaysDeclared(Codebase $codebase, string $fq_class_name, string $method_name): bool
    {
        $method_id = new MethodIdentifier($fq_class_name, strtolower($method_name));

        if (!$codebase->methodExists($method_id, null, null, null, null, false)) {
            return false;
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        return $declaring_method_id !== null
            && $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name)->user_defined;
    }

    /**
     * An object whose class has the method can't be one for which method_exists() is false
     *
     * @param string[] $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function reconcileDoesNotHaveMethod(
        DoesNotHaveMethod $assertion,
        Codebase $codebase,
        Union $existing_var_type,
        ?string $key,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
    ): ?Union {
        $remaining_types = [];
        $found_class_with_method = false;

        foreach ($existing_var_type->getAtomicTypes() as $type) {
            if ($type instanceof TNamedObject
                && $codebase->classOrInterfaceOrEnumExists($type->value)
                && self::isMethodAlwaysDeclared($codebase, $type->value, $assertion->method)
                && (!$assertion->callable
                    || SimpleAssertionReconciler::isMethodPublic($codebase, $type->value, $assertion->method))
            ) {
                $found_class_with_method = true;

                continue;
            }

            $remaining_types[] = $type;
        }

        if (!$found_class_with_method) {
            return null;
        }

        if ($remaining_types) {
            return new Union($remaining_types);
        }

        if ($key !== null && $code_location) {
            self::triggerIssueForImpossible(
                $existing_var_type,
                $existing_var_type->getId(),
                $key,
                $assertion,
                false,
                $negated,
                $code_location,
                $suppressed_issues,
            );
        }

        $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;

        return $existing_var_type;
    }

    /**
     * Reports a redundant assertion, or one that leaves no type, and returns $result, or never when there is none
     *
     * @param string[] $suppressed_issues
     * @param Reconciler::RECONCILIATION_* $failed_reconciliation
     */
    private static function finishReconciliation(
        ?Union $result,
        bool $redundant,
        bool $report,
        Union $existing_var_type,
        ?string $key,
        Assertion $assertion,
        bool $negated,
        ?CodeLocation $code_location,
        array $suppressed_issues,
        int &$failed_reconciliation,
    ): Union {
        if ($redundant || $result === null) {
            if ($report && $key && $code_location) {
                self::triggerIssueForImpossible(
                    $existing_var_type,
                    $existing_var_type->getId(),
                    $key,
                    $assertion,
                    $redundant,
                    $negated,
                    $code_location,
                    $suppressed_issues,
                );
            }

            if ($redundant) {
                $failed_reconciliation = Reconciler::RECONCILIATION_REDUNDANT;
            }
        }

        if ($result !== null) {
            return $result;
        }

        $failed_reconciliation = Reconciler::RECONCILIATION_EMPTY;

        return Type::getNever();
    }

    /**
     * Whether the value is compared with one value of a type that has more than one: not being equal to it, the
     * value can still be of that type
     *
     * @psalm-pure
     */
    private static function isComparedWithOneValue(Assertion $assertion): bool
    {
        return ($assertion instanceof IsNotIdentical || $assertion instanceof IsNotLooselyEqual)
            && $assertion->comparand !== null;
    }
}
