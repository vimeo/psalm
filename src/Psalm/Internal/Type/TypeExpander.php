<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Override;
use Psalm\Codebase;
use Psalm\Exception\CircularReferenceException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Exception\UnresolvableConstantException;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\TypeVisitor\ContainsStaticVisitor;
use Psalm\Internal\TypeVisitor\FromDocblockSetter;
use Psalm\Internal\TypeVisitor\TemplateBoundNarrower;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TGlobalConstant;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntMask;
use Psalm\Type\Atomic\TIntMaskOf;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TPropertiesOf;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Atomic\TUnknownClassString;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;
use ReflectionProperty;

use function array_all;
use function array_any;
use function array_fill;
use function array_filter;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pop;
use function array_search;
use function array_shift;
use function array_values;
use function count;
use function end;
use function is_string;
use function reset;
use function str_contains;
use function strtolower;

use const ARRAY_FILTER_USE_BOTH;

/**
 * @internal
 */
final class TypeExpander
{
    /**
     * Exact classes of the atomics no expansion changes. Subclasses that do expand (TClassString, TKeyOf, TIntMask,
     * TCallableObject...) are matched by exact class, so they are not in it.
     */
    private const NEVER_EXPANDED = [
        TString::class => true,
        TNonEmptyString::class => true,
        TNonFalsyString::class => true,
        TLowercaseString::class => true,
        TNonEmptyLowercaseString::class => true,
        TNumericString::class => true,
        TLiteralString::class => true,
        TNonspecificLiteralString::class => true,
        TInt::class => true,
        TLiteralInt::class => true,
        TIntRange::class => true,
        TNonspecificLiteralInt::class => true,
        TFloat::class => true,
        TLiteralFloat::class => true,
        TBool::class => true,
        TTrue::class => true,
        TFalse::class => true,
        TNull::class => true,
        TMixed::class => true,
        TNonEmptyMixed::class => true,
        TVoid::class => true,
        TNever::class => true,
        TArrayKey::class => true,
        TNumeric::class => true,
        TScalar::class => true,
        TResource::class => true,
        TClosedResource::class => true,
        TObject::class => true,
    ];

    /**
     * @param bool $final whether `static` is the class of $static_class_type, not late static: the class is final, or
     *                    the object a method is called on isn't late static itself
     * @psalm-suppress InaccessibleProperty We just created the type
     */
    public static function expandUnion(
        Codebase $codebase,
        Union $return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants = true,
        bool $evaluate_conditional_types = false,
        bool $final = false,
        bool $expand_generic = false,
        bool $expand_templates = false,
        bool $throw_on_unresolvable_constant = false,
    ): Union {
        $new_return_type_parts = [];
        $int_mask_bits = $return_type->int_mask_bits;
        $changed = $int_mask_bits !== null;

        foreach ($return_type->getAtomicTypes() as $return_type_part) {
            if (isset(self::NEVER_EXPANDED[$return_type_part::class])) {
                $new_return_type_parts[] = $return_type_part;

                continue;
            }

            $is_int_mask = $return_type_part instanceof TIntMask
                || $return_type_part instanceof TIntMaskOf
                || ($return_type_part instanceof TTypeAlias
                    && self::isIntMaskAlias($codebase, $return_type_part, $self_class));
            $original_part = $return_type_part;

            $parts = self::expandAtomic(
                $codebase,
                $return_type_part,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );

            $part_int_mask_bits = $is_int_mask ? IntMask::getExpandedBits($parts) : null;

            if ($part_int_mask_bits !== null) {
                $int_mask_bits = ($int_mask_bits ?? 0) | $part_int_mask_bits;
            }

            if ($is_int_mask || count($parts) !== 1 || $parts[0] !== $original_part) {
                $changed = true;
            }

            foreach ($parts as $part) {
                $new_return_type_parts[] = $part;
            }
        }

        $fleshed_out_type = null;

        // combining can still simplify the parts, e.g. drop a subclass of another class of the union
        if (!$changed && count($new_return_type_parts) > 1) {
            $fleshed_out_type = TypeCombiner::combineKeepingNeverBoundVariables($new_return_type_parts, $codebase);
            $changed = $fleshed_out_type->getAtomicTypes() !== $return_type->getAtomicTypes();
        }

        // keeps the type, its cached ids and the types that hold it, with what a rebuilt type would reset
        if (!$changed) {
            // the usual case, where the type already has the values set below, without the dynamic reads of
            // setProperties(): keep both lists in sync
            if (!$return_type->from_calculation
                && $return_type->initialized_class === null
                && !$return_type->failed_reconciliation
                && !$return_type->ignore_isset
                && !$return_type->from_template_default
                && !$return_type->reference_free
                && !$return_type->closure_state
                && $return_type->allow_mutations
                && $return_type->has_mutations
                && !$return_type->propagate_parent_nodes
                && !$return_type->different
            ) {
                return $return_type;
            }

            return $return_type->setProperties([
                'from_calculation' => false,
                'initialized_class' => null,
                'failed_reconciliation' => false,
                'ignore_isset' => false,
                'from_template_default' => false,
                'reference_free' => false,
                'closure_state' => false,
                'allow_mutations' => true,
                'has_mutations' => true,
                'propagate_parent_nodes' => false,
                'different' => false,
            ]);
        }

        $fleshed_out_type ??= TypeCombiner::combineKeepingNeverBoundVariables(
            $new_return_type_parts,
            $codebase,
        );

        $fleshed_out_type->from_docblock = $return_type->from_docblock;
        $fleshed_out_type->ignore_nullable_issues = $return_type->ignore_nullable_issues;
        $fleshed_out_type->ignore_falsable_issues = $return_type->ignore_falsable_issues;
        $fleshed_out_type->possibly_undefined = $return_type->possibly_undefined;
        $fleshed_out_type->possibly_undefined_from_try = $return_type->possibly_undefined_from_try;
        $fleshed_out_type->by_ref = $return_type->by_ref;
        $fleshed_out_type->initialized = $return_type->initialized;
        $fleshed_out_type->from_property = $return_type->from_property;
        $fleshed_out_type->from_static_property = $return_type->from_static_property;
        $fleshed_out_type->from_global_state = $return_type->from_global_state;
        $fleshed_out_type->explicit_never = $return_type->explicit_never;
        $fleshed_out_type->had_template = $return_type->had_template;
        $fleshed_out_type->parent_nodes = $return_type->parent_nodes;
        $fleshed_out_type->int_mask_bits = $int_mask_bits !== null && IntMask::fits($fleshed_out_type, $int_mask_bits)
            ? $int_mask_bits
            : null;

        return $fleshed_out_type;
    }

    /**
     * The type with key-of<T> and value-of<T> replaced by their bound, the keys or values of T's `as`, also in the
     * `as` of a template param, for the operations that read a template param through its `as`
     */
    public static function expandTemplateKeyOfAndValueOf(Codebase $codebase, Union $type): Union
    {
        $builder = null;

        foreach ($type->getAtomicTypes() as $atomic_key => $atomic) {
            if ($atomic instanceof TTemplateParam) {
                $as = self::expandTemplateKeyOfAndValueOf($codebase, $atomic->as);

                if ($as !== $atomic->as) {
                    $builder ??= $type->getBuilder();
                    $builder->removeType($atomic_key);
                    $builder->addType($atomic->replaceAs($as));
                }

                continue;
            }

            if (!$atomic instanceof TTemplateKeyOf && !$atomic instanceof TTemplateValueOf) {
                continue;
            }

            $bound = $atomic instanceof TTemplateKeyOf
                ? TKeyOf::getArrayKeyType($atomic->as)
                : TValueOf::getValueType($atomic->as, $codebase);

            if ($bound === null) {
                continue;
            }

            $builder ??= $type->getBuilder();
            $builder->removeType($atomic_key);

            foreach (self::expandTemplateKeyOfAndValueOf($codebase, $bound)->getAtomicTypes() as $bound_atomic) {
                $builder->addType($bound_atomic);
            }
        }

        return $builder ? $builder->freeze() : $type;
    }

    /**
     * The type expanded with $static_class_type when it has `static`, as is otherwise
     */
    public static function expandStatic(
        Codebase $codebase,
        Union $type,
        string|TNamedObject $static_class_type,
        bool $final,
    ): Union {
        $static_visitor = new ContainsStaticVisitor();
        $static_visitor->traverse($type);

        return $static_visitor->matches()
            ? self::expandUnion($codebase, $type, null, $static_class_type, null, true, false, $final)
            : $type;
    }

    /**
     * Whether a type alias is an alias of an int-mask type, before it is expanded to the literals of its bits.
     *
     * @psalm-mutation-free
     */
    private static function isIntMaskAlias(Codebase $codebase, TTypeAlias $atomic, ?string $self_class): bool
    {
        $declaring_fq_classlike_name = $atomic->declaring_fq_classlike_name === 'self' && $self_class !== null
            ? $self_class
            : $atomic->declaring_fq_classlike_name;

        if (!$codebase->classlikes->doesClassLikeExist(strtolower($declaring_fq_classlike_name))) {
            return false;
        }

        // null for a class that exists but is not scanned yet
        $type_aliases = $codebase->classlikes->getStorageFor($declaring_fq_classlike_name)?->type_aliases;

        if (!isset($type_aliases[$atomic->alias_name])) {
            return false;
        }

        $replacement_atomic_types = $type_aliases[$atomic->alias_name]->replacement_atomic_types;

        return $replacement_atomic_types !== [] && array_all(
            $replacement_atomic_types,
            static fn(Atomic $replacement): bool => $replacement instanceof TIntMask
                || $replacement instanceof TIntMaskOf,
        );
    }

    /**
     * @param-out Atomic $return_type
     * @return non-empty-list<Atomic>
     */
    public static function expandAtomic(
        Codebase $codebase,
        Atomic &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants = true,
        bool $evaluate_conditional_types = false,
        bool $final = false,
        bool $expand_generic = false,
        bool $expand_templates = false,
        bool $throw_on_unresolvable_constant = false,
    ): array {
        $from_docblock = $return_type->from_docblock;

        $expanded = self::expandAtomicOfAnyOrigin(
            $codebase,
            $return_type,
            $self_class,
            $static_class_type,
            $parent_class,
            $evaluate_class_constants,
            $evaluate_conditional_types,
            $final,
            $expand_generic,
            $expand_templates,
            $throw_on_unresolvable_constant,
        );

        // what a docblock type expands to (constants, masks, key-of...) is declared by the docblock too
        if ($from_docblock) {
            foreach ($expanded as $part) {
                if (!$part->from_docblock) {
                    (new FromDocblockSetter(true))->traverseArray($expanded);

                    break;
                }
            }
        }

        return $expanded;
    }

    /**
     * @param-out Atomic $return_type
     * @return non-empty-list<Atomic>
     * @psalm-suppress ConflictingReferenceConstraint, ReferenceConstraintViolation The output type is always Atomic
     * @psalm-suppress ComplexMethod
     */
    private static function expandAtomicOfAnyOrigin(
        Codebase $codebase,
        Atomic &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants,
        bool $evaluate_conditional_types,
        bool $final,
        bool $expand_generic,
        bool $expand_templates,
        bool $throw_on_unresolvable_constant,
    ): array {
        if ($return_type instanceof TEnumCase) {
            return [$return_type];
        }

        // its id follows bounds that keep growing, so the types holding it are rebuilt to drop their cached ids
        if ($return_type instanceof TTypeVariable) {
            return [new TTypeVariable($return_type->name, $return_type->bounds, $return_type->from_docblock)];
        }

        if ($return_type instanceof TNamedObject
            || $return_type instanceof TTemplateParam
        ) {
            if ($return_type->extra_types) {
                $new_intersection_types = [];

                $extra_types = [];
                foreach ($return_type->extra_types as $extra_type) {
                    self::expandAtomic(
                        $codebase,
                        $extra_type,
                        $self_class,
                        $static_class_type,
                        $parent_class,
                        $evaluate_class_constants,
                        $evaluate_conditional_types,
                        $final,
                        $expand_generic,
                        $expand_templates,
                        $throw_on_unresolvable_constant,
                    );

                    if ($extra_type instanceof TNamedObject && $extra_type->extra_types) {
                        $new_intersection_types = [...$new_intersection_types, ...$extra_type->extra_types];
                        $extra_type = $extra_type->setIntersectionTypes([]);
                    }
                    $extra_types[$extra_type->getKey()] = $extra_type;
                }

                /** @psalm-suppress ArgumentTypeCoercion */
                $return_type = $return_type->setIntersectionTypes(array_merge($extra_types, $new_intersection_types));
            }

            if ($return_type instanceof TNamedObject) {
                $is_receiver = false;

                $return_type = self::expandNamedObject(
                    $codebase,
                    $return_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $final,
                    $expand_generic,
                    $is_receiver,
                );

                // the receiver is expanded already, and expanding its type arguments with itself again never ends
                // when one of them is bound by `static`
                if ($is_receiver) {
                    return [$return_type];
                }
            }
        }

        if ($return_type instanceof TClassString
            && $return_type->as_type
        ) {
            $new_as_type = $return_type->as_type;

            self::expandAtomic(
                $codebase,
                $new_as_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );

            if ($new_as_type instanceof TNamedObject && $new_as_type !== $return_type->as_type) {
                $return_type = $return_type->setAs(
                    $new_as_type->value,
                    $new_as_type,
                );
            } elseif ($new_as_type instanceof TTemplateParam
                && !$return_type instanceof TTemplateParamClass
                && $new_as_type->as->isSingleAtomic()
            ) {
                // `static` of a receiver typed by a template is the template: the class-string is of the template
                $bound = $new_as_type->as->getSingleAtomic();

                if ($bound instanceof TNamedObject) {
                    $return_type = new TTemplateParamClass(
                        $new_as_type->param_name,
                        $bound->value,
                        $bound,
                        $new_as_type->defining_class,
                        $return_type->from_docblock,
                    );
                }
            }
        } elseif ($return_type instanceof TUnknownClassString
            && $return_type->as_unknown_type
        ) {
            $new_as_type = $return_type->as_unknown_type;

            self::expandAtomic(
                $codebase,
                $new_as_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );

            if ($new_as_type instanceof TObject && $new_as_type !== $return_type->as_unknown_type) {
                $return_type = new TUnknownClassString(
                    $new_as_type,
                    $return_type->is_loaded,
                    $return_type->from_docblock,
                );
            }
        } elseif ($return_type instanceof TTemplateParam
            // a template a callable type declares is no type of its own until the callable is called
            && $return_type->defining_class !== CallableTemplates::OWNER
        ) {
            $new_as_type = self::expandUnion(
                $codebase,
                $return_type->as,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );

            if ($expand_templates) {
                return array_values($new_as_type->getAtomicTypes());
            }

            // `T as (T as X)`, from a `static` bound read on a receiver typed T, is `T as X`
            $bound = $new_as_type->getSingleAtomic();
            if ($new_as_type->isSingleAtomic()
                && $bound instanceof TTemplateParam
                && $bound->param_name === $return_type->param_name
                && $bound->defining_class === $return_type->defining_class
                && !$return_type->extra_types
            ) {
                return [$bound];
            }

            $return_type = $return_type->replaceAs($new_as_type);
        }

        if ($return_type instanceof TClassConstant) {
            if ($self_class) {
                $return_type = $return_type->replaceClassLike(
                    'self',
                    $self_class,
                );
            }
            if ($parent_class !== null) {
                $return_type = $return_type->replaceClassLike(
                    'parent',
                    $parent_class,
                );
            }
            $static_class = $static_class_type instanceof TNamedObject
                ? $static_class_type->value
                : $static_class_type;

            if (is_string($static_class) || $self_class) {
                $return_type = $return_type->replaceClassLike(
                    'static',
                    is_string($static_class) ? $static_class : $self_class,
                );
            }

            if ($evaluate_class_constants && $codebase->classOrInterfaceOrEnumExists($return_type->fq_classlike_name)) {
                if (strtolower($return_type->const_name) === 'class') {
                    return [new TLiteralClassString($return_type->fq_classlike_name)];
                }

                try {
                    $class_constant = $codebase->classlikes->getClassConstantType(
                        $return_type->fq_classlike_name,
                        $return_type->const_name,
                        ReflectionProperty::IS_PRIVATE,
                    );
                } catch (CircularReferenceException) {
                    $class_constant = null;
                }

                if ($class_constant) {
                    return array_values($class_constant->getAtomicTypes());
                }
            }

            return [$return_type];
        }

        if ($return_type instanceof TGlobalConstant) {
            if ($evaluate_class_constants) {
                $const_types = ConstFetchAnalyzer::getGlobalConstTypesByWildcard($codebase, $return_type->const_name);

                if ($const_types === [] && $return_type->fallback_const_name !== null) {
                    $const_types = ConstFetchAnalyzer::getGlobalConstTypesByWildcard(
                        $codebase,
                        $return_type->fallback_const_name,
                    );
                }

                $const_atomic_types = [];

                foreach ($const_types as $const_type) {
                    foreach ($const_type->getAtomicTypes() as $const_atomic_type) {
                        $const_atomic_types[] = $const_atomic_type;
                    }
                }

                if ($const_atomic_types !== []) {
                    return $const_atomic_types;
                }
            }

            return [$return_type];
        }

        if ($return_type instanceof TPropertiesOf) {
            return self::expandPropertiesOf(
                $codebase,
                $return_type,
                $self_class,
                $static_class_type,
            );
        }

        if ($return_type instanceof TTypeAlias) {
            $declaring_fq_classlike_name = $return_type->declaring_fq_classlike_name === 'self' && $self_class
                ? $self_class
                : $codebase->classlikes->getUnAliasedName($return_type->declaring_fq_classlike_name);

            if (!($evaluate_class_constants
                && $codebase->classlikes->doesClassLikeExist(strtolower($declaring_fq_classlike_name))
            )) {
                return [$return_type];
            }

            $class_storage = $codebase->classlikes->getStorageFor($declaring_fq_classlike_name);

            // a class that exists but is not scanned yet
            if ($class_storage === null) {
                return [$return_type];
            }

            $type_alias_name = $return_type->alias_name;

            if (!isset($class_storage->type_aliases[$type_alias_name])) {
                return [$return_type];
            }

            $resolved_type_alias = $class_storage->type_aliases[$type_alias_name];
            $replacement_atomic_types = $resolved_type_alias->replacement_atomic_types;

            if (!$replacement_atomic_types) {
                return [$return_type];
            }

            $recursively_fleshed_out_types = [];
            foreach ($replacement_atomic_types as $replacement_atomic_type) {
                $more_recursively_fleshed_out_types = self::expandAtomic(
                    $codebase,
                    $replacement_atomic_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );

                $recursively_fleshed_out_types = [
                    ...$more_recursively_fleshed_out_types,
                    ...$recursively_fleshed_out_types,
                ];
            }

            return $recursively_fleshed_out_types;
        }

        if ($return_type instanceof TKeyOf
            || $return_type instanceof TValueOf
        ) {
            return self::expandKeyOfValueOf(
                $codebase,
                $return_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );
        }

        if ($return_type instanceof TIntMask) {
            if (!$evaluate_class_constants) {
                return [new TInt()];
            }

            $potential_ints = [];

            foreach ($return_type->values as $value_type) {
                $new_value_type = self::expandAtomic(
                    $codebase,
                    $value_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );

                $new_value_type = reset($new_value_type);

                if (!$new_value_type instanceof TLiteralInt) {
                    // a global constant that is not defined or not an int stays in the type, for the checker to
                    // report it
                    return $value_type instanceof TGlobalConstant && !$new_value_type instanceof TInt
                        ? [$return_type]
                        : [new TInt()];
                }

                $potential_ints[] = $new_value_type->value;
            }

            return TypeParser::getComputedIntsFromMask($potential_ints, $return_type->from_docblock);
        }

        if ($return_type instanceof TIntMaskOf) {
            if (!$evaluate_class_constants) {
                return [new TInt()];
            }

            $value_type = $return_type->value;

            $new_value_types = self::expandAtomic(
                $codebase,
                $value_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );

            $potential_ints = [];

            foreach ($new_value_types as $new_value_type) {
                // a wildcard like `self::FLAG_*` may also match constants that are not flags
                if ($new_value_type instanceof TString
                    || $new_value_type instanceof TFloat
                    || $new_value_type instanceof TBool
                    || $new_value_type instanceof TNull
                    || $new_value_type instanceof TArray
                    || $new_value_type instanceof TKeyedArray
                    || $new_value_type instanceof TNamedObject
                    || $new_value_type instanceof TObject
                ) {
                    continue;
                }

                if (!$new_value_type instanceof TLiteralInt) {
                    return [new TInt()];
                }

                $potential_ints[] = $new_value_type->value;
            }

            if ($potential_ints === []) {
                return [new TInt()];
            }

            return TypeParser::getComputedIntsFromMask($potential_ints, $return_type->from_docblock);
        }

        if ($return_type instanceof TIntersection) {
            return self::expandIntersection(
                $codebase,
                $return_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );
        }

        if ($return_type instanceof TTemplateIndexedAccess) {
            return [new TTemplateIndexedAccess(
                $return_type->array_param_name,
                self::expandUnion(
                    $codebase,
                    $return_type->offset,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    false,
                    $throw_on_unresolvable_constant,
                ),
                $return_type->defining_class,
                $return_type->from_docblock,
            )];
        }

        if ($return_type instanceof TConditional) {
            return self::expandConditional(
                $codebase,
                $return_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );
        }


        if ($return_type instanceof TArray
            || $return_type instanceof TGenericObject
            || $return_type instanceof TIterable
        ) {
            $type_params = $return_type->type_params;
            foreach ($type_params as &$type_param) {
                $type_param = self::expandUnion(
                    $codebase,
                    $type_param,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    // a bare `Bar` in `Foo<Bar>` holds any `Bar`, unlike `Bar<bound>` of a template that is not
                    // covariant
                    $expand_generic
                        && !($return_type instanceof TGenericObject
                            && self::hasBareInvariantClass($codebase, $type_param)),
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );
            }
            unset($type_param);

            if ($return_type instanceof TArray) {
                $type_params[0] = ArrayAnalyzer::castArrayKeyType($type_params[0]);
            }

            // `Foo<A>` leaving out trailing templates with a default, `Foo[pure]` for a class with type templates,
            // `Foo<*>` knowing the template's bound
            if ($return_type instanceof TGenericObject
                && $codebase->classlike_storage_provider->has($return_type->value)
            ) {
                $class_storage = $codebase->classlike_storage_provider->get($return_type->value);

                // the variance of the template's declaration written again (`Source<covariant X>` for
                // `@template-covariant T`) is the same type as without it
                $return_type = $return_type->setProjections(array_filter(
                    $return_type->getProjections(),
                    static fn(TypeArgumentProjection $projection, int $offset): bool => match ($projection) {
                        TypeArgumentProjection::Covariant
                            => $class_storage->getTemplateVariance($offset) !== TemplateVariance::Covariant,
                        TypeArgumentProjection::Contravariant
                            => $class_storage->getTemplateVariance($offset) !== TemplateVariance::Contravariant,
                        default => true,
                    },
                    ARRAY_FILTER_USE_BOTH,
                ));

                $type_params = StarProjection::boundStars(
                    $return_type,
                    PurityArguments::align(
                        TemplateDefaults::fillAndExpandTypeArguments(
                            $type_params,
                            $class_storage,
                            $codebase,
                            $return_type->from_docblock,
                        ),
                        $class_storage,
                    ),
                    $class_storage,
                    $codebase,
                );
            }

            /**
             * @psalm-suppress InvalidArgument Psalm bug
             * @psalm-suppress ArgumentTypeCoercion Psalm bug
             */
            $return_type = $return_type instanceof TGenericObject
                ? $return_type->setHeldTypes($type_params)
                : $return_type->setTypeParams($type_params);

            // the purity of an iterable may name a type alias (`iterable[Storage]`)
            if ($return_type instanceof TIterable) {
                $return_type = $return_type->setPurity(self::expandUnion(
                    $codebase,
                    $return_type->purity,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                ));
            }
        } elseif ($return_type instanceof TKeyedArray && $return_type->hasDisjointMembers()) {
            $members = $return_type->getDisjointMembers();
            $shapes = [];
            foreach ($members as $shape) {
                $shapes = [...$shapes, ...self::expandAtomic(
                    $codebase,
                    $shape,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                )];
            }
            if ($shapes !== $members) {
                return array_values(TypeCombiner::combine($shapes, $codebase)->getAtomicTypes());
            }
        } elseif ($return_type instanceof TKeyedArray) {
            $properties = $return_type->properties;
            $changed = false;
            foreach ($properties as $k => $property_type) {
                $property_type = self::expandUnion(
                    $codebase,
                    $property_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );
                if ($property_type !== $properties[$k]) {
                    $changed = true;
                    $properties[$k] = $property_type;
                }
            }
            unset($property_type);
            $fallback_params = $return_type->fallback_params;
            if ($fallback_params) {
                foreach ($fallback_params as $k => $property_type) {
                    $property_type = self::expandUnion(
                        $codebase,
                        $property_type,
                        $self_class,
                        $static_class_type,
                        $parent_class,
                        $evaluate_class_constants,
                        $evaluate_conditional_types,
                        $final,
                        $expand_generic,
                        $expand_templates,
                        $throw_on_unresolvable_constant,
                    );
                    if ($k === 0) {
                        $property_type = ArrayAnalyzer::castArrayKeyType($property_type);
                    }
                    if ($property_type !== $fallback_params[$k]) {
                        $changed = true;
                        $fallback_params[$k] = $property_type;
                    }
                }
                unset($property_type);
            }
            if ($changed) {
                $expanded = TKeyedArray::make(
                    $properties,
                    $return_type->class_strings,
                    $fallback_params,
                    $return_type->is_list,
                    $return_type->from_docblock,
                );
                $return_type = $expanded instanceof TKeyedArray
                    ? $expanded->keepFlagsOf($return_type)
                    : $expanded;
            }
        }

        if ($return_type instanceof TObjectWithProperties) {
            $properties = $return_type->properties;
            foreach ($properties as &$property_type) {
                $property_type = self::expandUnion(
                    $codebase,
                    $property_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );
            }
            unset($property_type);
            $return_type = $return_type->setProperties($properties);
        }

        if ($return_type instanceof TCallableObject && $return_type->callable !== null) {
            $callable = $return_type->callable;
            self::expandAtomic(
                $codebase,
                $callable,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );
            if ($callable !== $return_type->callable) {
                /** @var TCallable $callable */
                $return_type = (new TCallableObject($return_type->from_docblock, $callable))
                    ->setIntersectionTypes($return_type->extra_types);
            }
        }

        if ($return_type instanceof TCallable
            || $return_type instanceof TClosure
        ) {
            $params = $return_type->params;
            if ($params) {
                foreach ($params as &$param) {
                    if ($param->type) {
                        $param = $param->setType(self::expandUnion(
                            $codebase,
                            $param->type,
                            $self_class,
                            $static_class_type,
                            $parent_class,
                            $evaluate_class_constants,
                            $evaluate_conditional_types,
                            $final,
                            $expand_generic,
                            $expand_templates,
                            $throw_on_unresolvable_constant,
                        ));
                    }

                    if ($param->out_type) {
                        $param = $param->setOutType(self::expandUnion(
                            $codebase,
                            $param->out_type,
                            $self_class,
                            $static_class_type,
                            $parent_class,
                            $evaluate_class_constants,
                            $evaluate_conditional_types,
                            $final,
                            $expand_generic,
                            $expand_templates,
                            $throw_on_unresolvable_constant,
                        ));
                    }
                }
                unset($param);
            }
            $sub_return_type = $return_type->return_type;
            if ($sub_return_type) {
                $sub_return_type = self::expandUnion(
                    $codebase,
                    $sub_return_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );
            }

            $return_type = $return_type->replace(
                $params,
                $sub_return_type,
            );

            // the purity may name a type alias (`Closure[Storage]`)
            if (!Capabilities::isPurityType($return_type->purity) || $return_type->purity->hasTypeAlias()) {
                $return_type = $return_type->setPurity(self::expandUnion(
                    $codebase,
                    $return_type->purity,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                ));
            }

            if ($return_type->templates !== null) {
                $templates = [];

                foreach ($return_type->templates as $template) {
                    $expanded = ['as' => $template->as, 'default' => $template->default];

                    foreach ($expanded as $key => $type) {
                        $expanded[$key] = $type === null ? null : self::expandUnion(
                            $codebase,
                            $type,
                            $self_class,
                            $static_class_type,
                            $parent_class,
                            $evaluate_class_constants,
                            $evaluate_conditional_types,
                            $final,
                            $expand_generic,
                            $expand_templates,
                            $throw_on_unresolvable_constant,
                        );
                    }

                    $templates[] = $template->replace($expanded['as'] ?? $template->as, $expanded['default']);
                }

                $return_type = $return_type->setTemplates($templates);
            }
        }

        return [$return_type];
    }

    /**
     * Whether a class of the type is used without arguments for a bounded template that is not covariant
     */
    private static function hasBareInvariantClass(Codebase $codebase, Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject) {
                continue;
            }

            foreach ([$atomic_type, ...array_values($atomic_type->extra_types)] as $class_type) {
                if ($class_type::class !== TNamedObject::class
                    || !$codebase->classOrInterfaceExists($class_type->value)
                ) {
                    continue;
                }

                // null for a class that exists but is not scanned yet
                $storage = $codebase->classlikes->getStorageFor($class_type->value);

                if ($storage === null) {
                    continue;
                }

                foreach (array_values($storage->template_types ?? []) as $offset => $type_map) {
                    $bound = reset($type_map);

                    if (!$bound->hasMixed()
                        && !Capabilities::isPurityType($bound)
                        && $storage->getTemplateVariance($offset) !== TemplateVariance::Covariant
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param-out TNamedObject|TTemplateParam $return_type
     */
    private static function expandNamedObject(
        Codebase $codebase,
        TNamedObject &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $final = false,
        bool &$expand_generic = false,
        bool &$is_receiver = false,
    ): TNamedObject|TTemplateParam {
        // a static type is resolved to the called class below, with its own type arguments
        if ($expand_generic
            && $return_type::class === TNamedObject::class
            && !$return_type->extra_types
            && !($return_type->is_static && !$return_type->is_static_resolved)
            && $codebase->classOrInterfaceExists($return_type->value)
        ) {
            // null for a class that exists but is not scanned yet
            $container_class_storage = $codebase->classlikes->getStorageFor($return_type->value);

            if ($container_class_storage !== null
                && $container_class_storage->template_types !== null
                && $container_class_storage->template_types !== []
                && array_any(
                    $container_class_storage->template_types,
                    static fn($type_map): bool => !reset($type_map)->hasMixed(),
                )
            ) {
                $omitted_arguments = [];

                foreach ($container_class_storage->template_types as $template_name => $type_map) {
                    $omitted_arguments[$template_name][array_key_first($type_map)]
                        = PurityArguments::getOmittedArgument(reset($type_map));
                }

                $type_params = [];

                // a bound naming the other templates of the class (`TIterator as Iterator[TPurity]<TKey, TValue>`)
                // holds what they are left to
                foreach ($omitted_arguments as $template_name => $omitted_argument) {
                    $other_arguments = $omitted_arguments;
                    unset($other_arguments[$template_name]);

                    $type_params[] = TemplateDefaults::resolve(
                        reset($omitted_argument),
                        new TemplateResult([], $other_arguments),
                        null,
                    );
                }

                $return_type = (new TGenericObject(
                    $return_type->value,
                    $type_params,
                ))->setProjections(array_fill(
                    0,
                    PurityArguments::countTypeTemplates($container_class_storage),
                    TypeArgumentProjection::Omitted,
                ));

                // we don't want to expand generic types recursively
                $expand_generic = false;
            }
        }

        $return_type_lc = strtolower($return_type->value);

        if ($static_class_type && ($return_type_lc === 'static' || $return_type_lc === '$this')) {
            $is_static = $return_type->is_static;
            $is_static_resolved = null;
            if (!$final) {
                $is_static = true;
                $is_static_resolved = true;
            }
            $generic_receiver = $static_class_type instanceof TTemplateParam
                ? self::getGenericBound($static_class_type)
                : $static_class_type;

            // the arguments of `static<...>` are for the templates of the class it is written in. A class name is a
            // declaration of that class: a call naming one projects first, see projectStaticArgumentsByName()
            $projected_type = $return_type instanceof TGenericObject
                && $return_type->getStaticDeclaringClass() !== null
                && $generic_receiver !== null
                ? self::projectStaticArguments($codebase, $return_type, $generic_receiver)
                : null;
            $return_type = $projected_type ?? $return_type;

            if (is_string($static_class_type)) {
                $return_type = $return_type->setValueIsStatic(
                    $static_class_type,
                    $is_static,
                    $is_static_resolved,
                );
            } else {
                // a template receiver is its bound with the other type arguments: `C` only stands for itself
                if ($return_type instanceof TGenericObject
                    && $generic_receiver instanceof TGenericObject
                    && ($generic_receiver === $static_class_type
                        || !self::haveSameTypeParams($return_type, $generic_receiver))
                ) {
                    $receiver_storage = $codebase->classlike_storage_provider->has($generic_receiver->value)
                        ? $codebase->classlike_storage_provider->get($generic_receiver->value)
                        : null;

                    // a template bound by a final class can only be that class
                    if ($generic_receiver !== $static_class_type && $receiver_storage?->final) {
                        $is_static = $return_type->is_static;
                        $is_static_resolved = null;
                    }

                    $return_type = $return_type->setValueIsStatic(
                        $generic_receiver->value,
                        $is_static,
                        $is_static_resolved,
                    );

                    if ($receiver_storage !== null) {
                        $type_params = PurityArguments::trim(
                            $return_type->type_params,
                            $receiver_storage,
                        );

                        if ($type_params !== [] && count($type_params) !== count($return_type->type_params)) {
                            $return_type = $return_type->setTypeParams($type_params);
                        }
                    }

                    $return_type = $return_type->setIntersectionTypes(array_merge(
                        $return_type->extra_types,
                        $generic_receiver->extra_types,
                        $static_class_type->extra_types,
                    ));
                } elseif ($static_class_type instanceof TNamedObject) {
                    // on a receiver without type arguments, `static<...>` keeps its own
                    if ($projected_type instanceof TGenericObject) {
                        $return_type = $return_type
                            ->setValueIsStatic($static_class_type->value, $is_static, $is_static_resolved)
                            ->setIntersectionTypes(array_merge(
                                $return_type->extra_types,
                                $static_class_type->extra_types,
                            ));
                    } else {
                        $return_type = $static_class_type->setIsStatic(
                            $is_static,
                            $is_static_resolved,
                        );
                        $is_receiver = true;
                    }
                } else {
                    $return_type = $static_class_type;
                    $is_receiver = true;
                }
            }
        } elseif ($return_type->is_static
            && !$return_type->is_static_resolved
            && $return_type::class === TNamedObject::class
            && $static_class_type instanceof TNamedObject
            && (strtolower($static_class_type->value) === strtolower($return_type->value)
                || $codebase->classExtends($static_class_type->value, $return_type->value))
        ) {
            // The called class already includes the declaring class's constraints.
            $return_type = $static_class_type->setIntersectionTypes(
                array_merge($return_type->extra_types, $static_class_type->extra_types),
            )->setIsStatic(!$final, true);
            $is_receiver = true;
        } elseif ($return_type->is_static
            && !$return_type->is_static_resolved
            && $return_type::class === TNamedObject::class
            && $static_class_type instanceof TTemplateParam
            && self::templateExtends($codebase, $static_class_type, $return_type->value)
        ) {
            // the template is the called class, which already includes the declaring class's constraints
            $return_type = $static_class_type->setIntersectionTypes(
                array_merge($return_type->extra_types, $static_class_type->extra_types),
            );
            $is_receiver = true;
        } elseif ($return_type->is_static && !$return_type->is_static_resolved
            && ($static_class_type instanceof TNamedObject
                || $static_class_type instanceof TTemplateParam)
        ) {
            $return_type_types = $return_type->getIntersectionTypes();

            foreach ([$static_class_type->setIntersectionTypes([]), ...$static_class_type->extra_types] as $added) {
                if ($added->getKey(false) === $return_type->getKey(false)) {
                    continue;
                }

                // the called class's `static` is bound here, a later call on another receiver must not rebind it
                if ($added instanceof TNamedObject && $added->is_static) {
                    $added = $added->setIsStatic(true, true);
                }

                $return_type_types[$added->getKey()] = $added;
            }
            $return_type = $return_type->setIntersectionTypes($return_type_types)
                ->setIsStatic(!$final, true);
        } elseif ($return_type->is_static
            && !$return_type->is_static_resolved
            && $return_type::class === TNamedObject::class
            && is_string($static_class_type)
            && !$final
            && $codebase->classOrInterfaceExists($static_class_type)
            && (strtolower($static_class_type) === strtolower($return_type->value)
                || $codebase->classExtendsOrImplements($static_class_type, $return_type->value))
        ) {
            $return_type = $return_type->setValueIsStatic($static_class_type, true, true);
        } elseif ($return_type->is_static
            // a `static` resolved to another class, as the caller's, is not the called class's
            && (!$return_type->is_static_resolved
                || strtolower($return_type->value) === strtolower((string) $static_class_type))
            && is_string($static_class_type)
            && $final
            && (
                $return_type->value === $self_class
                || ($self_class !== null &&
                    ($codebase->classExtends($return_type->value, $self_class)
                        || $codebase->classExtends($self_class, $return_type->value)
                    )
                )
            )
        ) {
            $return_type = $return_type->setValueIsStatic(
                $static_class_type,
                false,
            );
        } elseif ($return_type->is_static
            && (!$return_type->is_static_resolved
                || strtolower($return_type->value) === strtolower((string) $static_class_type))
            && is_string($static_class_type)
            && $final
            && $self_class !== null
            && $codebase->classImplements($self_class, $return_type->value)
        ) {
            // the interface stays next to the class, it holds the type arguments of `I<int>&static`
            $return_type = $return_type
                ->setIsStatic(false)
                ->addIntersectionType(new TNamedObject($static_class_type));
        } elseif ($self_class && $return_type_lc === 'self') {
            $return_type = $return_type->setValue($self_class);
        } elseif ($parent_class && $return_type_lc === 'parent') {
            $return_type = $return_type->setValue($parent_class);
        } else {
            $new_value = $codebase->classlikes->getUnAliasedName($return_type->value);
            $return_type = $return_type->setValue($new_value);
        }

        return $return_type;
    }

    /**
     * Whether every class the template may be is $class_name or extends or implements it
     */
    private static function templateExtends(Codebase $codebase, TTemplateParam $template, string $class_name): bool
    {
        foreach ($template->as->getAtomicTypes() as $bound) {
            if (!$bound instanceof TNamedObject
                || ($bound::class !== TNamedObject::class && !$bound instanceof TGenericObject)
                || (strtolower($bound->value) !== strtolower($class_name)
                    && (!$codebase->classOrInterfaceExists($bound->value)
                        || !$codebase->classExtendsOrImplements($bound->value, $class_name)))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * $type with the arguments of its `static<...>` for the templates of the class $static_class_type names, for a call
     * that resolves `static` to a class by name (in expandNamedObject(), a class name is a declaration). The templates
     * `static<...>` gives no argument to take those of $receiver, the object of that class the call is on, else their
     * defaults or bounds.
     *
     * @template T of Union|Atomic
     * @param T $type
     * @return T
     */
    public static function projectStaticArgumentsByName(
        Codebase $codebase,
        Union|Atomic $type,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?Atomic $receiver = null,
    ): Union|Atomic {
        // `static<...>` written in a class that the named class extends
        if (!is_string($static_class_type)
            || !$codebase->classlike_storage_provider->has($static_class_type)
            || ($codebase->classlike_storage_provider->get($static_class_type)->template_extended_params ?? []) === []
        ) {
            return $type;
        }

        // the id of a closure leaves out the types its parameters are given back (`@param-out`)
        if ($type instanceof Union) {
            $id = $type->getId();

            if (!str_contains($id, 'static<') && !str_contains($id, 'static[')) {
                return $type;
            }
        }

        $receiver = $receiver instanceof TGenericObject
            && strtolower($receiver->value) === strtolower($static_class_type)
            ? $receiver
            : new TNamedObject($static_class_type);

        (new class ($codebase, $receiver) extends MutableTypeVisitor {
            public function __construct(private readonly Codebase $codebase, private readonly TNamedObject $receiver)
            {
            }

            /** @psalm-capabilities read-props|write-this-props|write-props|write-refs */
            #[Override]
            protected function enterNode(TypeNode &$type): ?int
            {
                if ($type instanceof TGenericObject && $type->getStaticDeclaringClass() !== null) {
                    $type = TypeExpander::projectStaticArguments($this->codebase, $type, $this->receiver) ?? $type;
                }

                return null;
            }
        })->traverse($type);

        return $type;
    }

    /**
     * `static<...>` with its type arguments in the order of the templates of the class `static` is resolved to. They
     * are written for the templates of the class the type is declared in: each goes to the template of the called
     * class that stands for exactly that template (`@extends Base<TY, TX>`) and for nothing else in the `@extends`
     * arguments. The other templates of the called class take the argument of the receiver, else their default or
     * bound. In a declaration of the called class ($receiver is its name) they stand for themselves. Null for a
     * receiver whose class does not extend that class (a `@mixin`).
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function projectStaticArguments(
        Codebase $codebase,
        TGenericObject $static,
        string|TNamedObject $receiver,
    ): ?TNamedObject {
        $declaring_class = $static->getStaticDeclaringClass();
        $called_class = is_string($receiver) ? $receiver : $receiver->value;
        $provider = $codebase->classlike_storage_provider;

        if ($declaring_class === null
            || strtolower($declaring_class) === strtolower($called_class)
            || !$provider->has($declaring_class)
            || !$provider->has($called_class)
        ) {
            return $static;
        }

        $declaring_storage = $provider->get($declaring_class);
        $called_storage = $provider->get($called_class);
        $extended_params = $called_storage->template_extended_params[$declaring_storage->name] ?? null;

        if ($declaring_storage === $called_storage) {
            return $static;
        }

        if ($extended_params === null) {
            return null;
        }

        [$static_type_args, $static_purity_args] = PurityArguments::split($static->type_params);
        /** @var array<int, array{Union, ?TypeArgumentProjection}> $sources what goes to a template of the called class */
        $sources = [];
        /** @var array<int, true> $unmapped templates of the called class that no single argument goes to */
        $unmapped = [];
        $type_offset = 0;
        $purity_offset = 0;

        foreach ($declaring_storage->template_types ?? [] as $template_name => $_) {
            if (isset($declaring_storage->purity_templates[$template_name])) {
                $argument = [$static_purity_args[$purity_offset++] ?? null, null];
            } else {
                $argument = [$static_type_args[$type_offset] ?? null, $static->getProjection($type_offset)];
                $type_offset++;
            }

            $called_offset = ClassTemplateParamCollector::getOwnTemplateOffset(
                $called_storage,
                $declaring_storage->name,
                $template_name,
            );

            if ($called_offset === null) {
                // `@extends Base<list<TX>, TX>`: `static<string, int>` is `L<TX>` for no TX, so TX takes no argument
                if (isset($extended_params[$template_name])) {
                    $unmapped += self::getTemplateOffsets($called_storage, $extended_params[$template_name]);
                }
            } elseif ($argument[0] === null || isset($sources[$called_offset])) {
                // no argument for the template, or `@extends Base<T, T>`
                $unmapped[$called_offset] = true;
            } else {
                $sources[$called_offset] = $argument;
            }
        }

        [$receiver_type_args, $receiver_purity_args] = $receiver instanceof TGenericObject
            ? PurityArguments::split($receiver->type_params)
            : [[], []];
        $projected_type_args = [];
        $projected_purity_args = [];
        /** @var list<bool> $omitted_purity whether each purity argument is one a use may leave out */
        $omitted_purity = [];
        $projections = [];
        /** @var array<string, array<string, Union>> $bound what the templates before the current one stand for */
        $bound = [];
        $called_offset = 0;

        foreach ($called_storage->template_types ?? [] as $template_name => $type_map) {
            $is_purity = isset($called_storage->purity_templates[$template_name]);
            $receiver_args = $is_purity ? $receiver_purity_args : $receiver_type_args;
            $offset = $is_purity ? count($projected_purity_args) : count($projected_type_args);
            $projection = null;
            $is_omitted = false;

            if (isset($sources[$called_offset]) && !isset($unmapped[$called_offset])) {
                [$argument, $projection] = $sources[$called_offset];
            } elseif (isset($receiver_args[$offset])) {
                $argument = $receiver_args[$offset];
                $projection = $receiver instanceof TGenericObject && !$is_purity
                    ? $receiver->getProjection($offset)
                    : null;
            } elseif (is_string($receiver)) {
                $argument = new Union([
                    new TTemplateParam($template_name, reset($type_map), array_key_first($type_map)),
                ]);
            } elseif (isset($called_storage->template_defaults[$template_name])) {
                $argument = TemplateDefaults::resolve(
                    $called_storage->template_defaults[$template_name],
                    new TemplateResult([], $bound),
                    null,
                );
                $is_omitted = true;
            } else {
                $argument = PurityArguments::getOmittedArgument(reset($type_map));
                $projection = $is_purity ? null : TypeArgumentProjection::Omitted;
                $is_omitted = true;
            }

            if ($is_purity) {
                $projected_purity_args[] = $argument;
                $omitted_purity[] = $is_omitted;
            } else {
                if ($projection !== null) {
                    $projections[$offset] = $projection;
                }

                $projected_type_args[] = $argument;
            }

            $bound[$template_name][array_key_first($type_map)] = $argument;
            $called_offset++;
        }

        // the trailing purity arguments that are their defaults are left out, as in any use of the class
        while (end($omitted_purity) === true) {
            array_pop($omitted_purity);
            array_pop($projected_purity_args);
        }

        $projected = [...$projected_type_args, ...$projected_purity_args];

        // the arguments have no template to go to in a class that has none
        if ($projected === []) {
            return new TNamedObject(
                $static->value,
                $static->is_static,
                false,
                $static->extra_types,
                $static->from_docblock,
            );
        }

        return $static
            ->setTypeParams($projected)
            ->setProjections($projections)
            ->setStaticDeclaringClass(null);
    }

    /**
     * The offsets of the templates of $called_storage that $type is written with, through the classes in between
     *
     * @param array<string, true> $seen
     * @return array<int, true>
     * @psalm-mutation-free
     */
    private static function getTemplateOffsets(ClassLikeStorage $called_storage, Union $type, array $seen = []): array
    {
        $offsets = [];

        foreach ($type->getTemplateTypes() as $template) {
            $key = $template->defining_class . '::' . $template->param_name;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;

            if ($template->defining_class === $called_storage->name) {
                $offset = array_search($template->param_name, array_keys($called_storage->template_types ?? []), true);

                if ($offset !== false) {
                    $offsets[$offset] = true;
                }

                continue;
            }

            $extended_param = $called_storage
                ->template_extended_params[$template->defining_class][$template->param_name] ?? null;

            if ($extended_param !== null) {
                $offsets += self::getTemplateOffsets($called_storage, $extended_param, $seen);
            }
        }

        return $offsets;
    }

    /**
     * @psalm-pure
     */
    private static function getGenericBound(TTemplateParam $template): ?TGenericObject
    {
        $bound_types = $template->as->getAtomicTypes();
        $bound = reset($bound_types);

        return count($bound_types) === 1 && $bound instanceof TGenericObject ? $bound : null;
    }

    /**
     * @psalm-pure
     */
    private static function haveSameTypeParams(TGenericObject $a, TGenericObject $b): bool
    {
        if (count($a->type_params) !== count($b->type_params)) {
            return false;
        }

        foreach ($a->type_params as $offset => $type_param) {
            if ($type_param->getId() !== $b->type_params[$offset]->getId()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Intersects the types of an intersection once the class constants and type aliases they refer to are known
     *
     * @return non-empty-list<Atomic>
     */
    private static function expandIntersection(
        Codebase $codebase,
        TIntersection $return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants,
        bool $evaluate_conditional_types,
        bool $final,
        bool $expand_generic,
        bool $expand_templates,
        bool $throw_on_unresolvable_constant,
    ): array {
        $types = [];

        foreach ($return_type->types as $type) {
            $types[] = self::expandUnion(
                $codebase,
                $type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );
        }

        try {
            $atomic_types = TypeParser::intersectTypes(
                array_map(static fn(Union $type): array => array_values($type->getAtomicTypes()), $types),
                $codebase,
                $return_type->from_docblock,
            );
        } catch (TypeParseTreeException) {
            if (!$evaluate_class_constants) {
                // intersected once the class constants and type aliases its types refer to are evaluated
                return [new TIntersection($types, $return_type->from_docblock)];
            }

            // Psalm has no type for the intersection: as a docblock type it can't parse, it's ignored (and reported
            // by TypeChecker)
            return [new TMixed(false, $return_type->from_docblock)];
        }

        // an intersection no value has all the types of, reported by TypeChecker when the declared type is one
        return $atomic_types === [] ? [new TNever($return_type->from_docblock)] : $atomic_types;
    }

    /**
     * @return non-empty-list<Atomic>
     */
    private static function expandConditional(
        Codebase $codebase,
        TConditional &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants = true,
        bool $evaluate_conditional_types = false,
        bool $final = false,
        bool $expand_generic = false,
        bool $expand_templates = false,
        bool $throw_on_unresolvable_constant = false,
    ): array {
        $new_as_type = self::expandUnion(
            $codebase,
            $return_type->as_type,
            $self_class,
            $static_class_type,
            $parent_class,
            $evaluate_class_constants,
            $evaluate_conditional_types,
            $final,
            $expand_generic,
            $expand_templates,
            $throw_on_unresolvable_constant,
        );

        if ($evaluate_conditional_types) {
            $assertion = null;

            if ($return_type->conditional_type->isSingleAtomic()) {
                foreach ($return_type->conditional_type->getAtomicTypes() as $condition_atomic_type) {
                    $candidate = self::expandAtomic(
                        $codebase,
                        $condition_atomic_type,
                        $self_class,
                        $static_class_type,
                        $parent_class,
                        $evaluate_class_constants,
                        $evaluate_conditional_types,
                        $final,
                        $expand_generic,
                        $expand_templates,
                        $throw_on_unresolvable_constant,
                    );

                    if (count($candidate) === 1) {
                        $assertion = new IsType($candidate[0]);
                    }
                }
            }

            $if_type = $return_type->if_type;

            // in the true branch the template is what the condition says
            if ($return_type->subject_type === null) {
                (new TemplateBoundNarrower(
                    $return_type->param_name,
                    $return_type->defining_class,
                    $return_type->conditional_type,
                    $codebase,
                ))->traverse($if_type);
            }

            $if_conditional_return_types = [];

            foreach ($if_type->getAtomicTypes() as $if_atomic_type) {
                $candidate_types = self::expandAtomic(
                    $codebase,
                    $if_atomic_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );

                $if_conditional_return_types = [...$if_conditional_return_types, ...$candidate_types];
            }

            $else_type = $return_type->else_type;

            if ($return_type->subject_type === null) {
                (new TemplateBoundNarrower(
                    $return_type->param_name,
                    $return_type->defining_class,
                    $return_type->conditional_type,
                    $codebase,
                    true,
                ))->traverse($else_type);
            }

            $else_conditional_return_types = [];

            foreach ($else_type->getAtomicTypes() as $else_atomic_type) {
                $candidate_types = self::expandAtomic(
                    $codebase,
                    $else_atomic_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );

                $else_conditional_return_types = [...$else_conditional_return_types, ...$candidate_types];
            }

            if ($assertion
                && $return_type->subject_type === null
                && self::isTheConditionalTemplate($return_type, $return_type->if_type)
            ) {
                $if_conditional_return_type = TypeCombiner::combine(
                    $if_conditional_return_types,
                    $codebase,
                );

                $if_conditional_return_type = SimpleAssertionReconciler::reconcile(
                    $assertion,
                    $codebase,
                    $if_conditional_return_type,
                );


                if ($if_conditional_return_type) {
                    $if_conditional_return_types = array_values($if_conditional_return_type->getAtomicTypes());
                }
            }

            if ($assertion
                && $return_type->subject_type === null
                && self::isTheConditionalTemplate($return_type, $return_type->else_type)
            ) {
                $else_conditional_return_type = TypeCombiner::combine(
                    $else_conditional_return_types,
                    $codebase,
                );

                $else_conditional_return_type = SimpleNegatedAssertionReconciler::reconcile(
                    $codebase,
                    $assertion,
                    $else_conditional_return_type,
                );

                if ($else_conditional_return_type) {
                    $else_conditional_return_types = array_values($else_conditional_return_type->getAtomicTypes());
                }
            }

            $all_conditional_return_types = [...$if_conditional_return_types, ...$else_conditional_return_types];

            $number_of_types = count($all_conditional_return_types);
            // we filter TNever that have no bearing on the return type
            if ($number_of_types > 1) {
                $all_conditional_return_types = array_filter(
                    $all_conditional_return_types,
                    static fn(Atomic $atomic_type): bool => !$atomic_type instanceof TNever,
                );
            }

            // if we still have more than one type, we remove TVoid and replace it by TNull
            $number_of_types = count($all_conditional_return_types);
            if ($number_of_types > 1) {
                $all_conditional_return_types = array_filter(
                    $all_conditional_return_types,
                    static fn(Atomic $atomic_type): bool => !$atomic_type instanceof TVoid,
                );

                if (count($all_conditional_return_types) !== $number_of_types) {
                    $all_conditional_return_types[] = new TNull(true);
                }
            }

            if ($all_conditional_return_types) {
                $combined = TypeCombiner::combine(
                    array_values($all_conditional_return_types),
                    $codebase,
                );

                $return_type = $return_type->setTypes($new_as_type);

                return array_values($combined->getAtomicTypes());
            }
        }

        $return_type = $return_type->setTypes(
            $new_as_type,
            self::expandUnion(
                $codebase,
                $return_type->conditional_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            ),
            self::expandUnion(
                $codebase,
                $return_type->if_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            ),
            self::expandUnion(
                $codebase,
                $return_type->else_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            ),
        );
        return [$return_type];
    }

    /**
     * Whether a branch of the conditional is its template itself, as `T` in `(T is list ? T : null)`
     *
     * @psalm-pure
     */
    private static function isTheConditionalTemplate(TConditional $conditional, Union $branch): bool
    {
        if (!$branch->isSingleAtomic()) {
            return false;
        }

        $atomic = $branch->getSingleAtomic();

        return $atomic instanceof TTemplateParam
            && $atomic->param_name === $conditional->param_name
            && $atomic->defining_class === $conditional->defining_class;
    }

    /**
     * @param array<lowercase-string, true> $expanding the classes whose properties are being listed around this one
     * @return non-empty-list<Atomic>
     */
    private static function expandPropertiesOf(
        Codebase $codebase,
        TPropertiesOf &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        array $expanding = [],
    ): array {
        if ($self_class) {
            $return_type = $return_type->replaceClassLike(
                'self',
                $self_class,
            );
            $return_type = $return_type->replaceClassLike(
                'static',
                is_string($static_class_type) ? $static_class_type : $self_class,
            );
        }

        $class_storage = null;
        if ($codebase->classExists($return_type->classlike_type->value)) {
            $class_storage = $codebase->classlikes->getStorageFor($return_type->classlike_type->value);
        } else {
            foreach ($return_type->classlike_type->extra_types as $type) {
                if ($type instanceof TNamedObject && $codebase->classExists($type->value)) {
                    $class_storage = $codebase->classlikes->getStorageFor($type->value);
                    break;
                }
            }
        }

        // a class that exists but is not scanned (or populated) yet
        if (!$class_storage?->populated || isset($expanding[strtolower($class_storage->name)])) {
            return [$return_type];
        }

        $expanding[strtolower($class_storage->name)] = true;

        $all_sealed = true;
        $properties = [];
        foreach ([$class_storage->name, ...array_values($class_storage->parent_classes)] as $class) {
            if (!$codebase->classExists($class)) {
                continue;
            }
            $storage = $codebase->classlike_storage_provider->get($class);
            if (!$storage->final) {
                $all_sealed = false;
            }

            // the properties a class declares come before those of the traits it uses
            $property_sources = [$storage];
            $traits_to_visit = array_keys($storage->used_traits);
            $visited_traits = [];
            while ($traits_to_visit) {
                $used_trait = array_shift($traits_to_visit);
                if (isset($visited_traits[$used_trait]) || !$codebase->classlike_storage_provider->has($used_trait)) {
                    continue;
                }

                $visited_traits[$used_trait] = true;
                $trait_storage = $codebase->classlike_storage_provider->get($used_trait);
                $property_sources[] = $trait_storage;
                $traits_to_visit = [...$traits_to_visit, ...array_keys($trait_storage->used_traits)];
            }

            $source_properties = [];
            foreach ($property_sources as $property_source) {
                $source_properties += $property_source->properties;
            }

            foreach ($source_properties as $key => $property) {
                if (isset($properties[$key])) {
                    continue;
                }
                if ($return_type->visibility_filter !== null
                    && $property->visibility !== $return_type->visibility_filter
                ) {
                    continue;
                }
                if ($property->is_static) {
                    continue;
                }
                // an untyped property exists and holds anything
                $property_type = $property->type ?? Type::getMixed();
                $type = $return_type->classlike_type instanceof TGenericObject
                    ? AtomicPropertyFetchAnalyzer::localizePropertyType(
                        $codebase,
                        $property_type,
                        $return_type->classlike_type,
                        $storage,
                        $storage,
                        false,
                    )
                    : $property_type
                ;

                // a property that is itself a `properties-of<...>` holds the shape of that class
                $type_parts = [];
                $has_properties_of = false;
                foreach ($type->getAtomicTypes() as $type_part) {
                    if ($type_part instanceof TPropertiesOf) {
                        $has_properties_of = true;
                        $type_parts = [
                            ...$type_parts,
                            ...self::expandPropertiesOf(
                                $codebase,
                                $type_part,
                                $storage->name,
                                $storage->name,
                                $expanding,
                            ),
                        ];
                    } else {
                        $type_parts[] = $type_part;
                    }
                }

                if ($has_properties_of) {
                    $type = TypeCombiner::combine($type_parts, $codebase);
                }

                $properties[$key] = $type;
            }
        }

        if ($properties === []) {
            // an empty `properties` is no shape: a sealed class without properties has none, another may have some
            return [
                $all_sealed
                    ? Type::getEmptyArrayAtomic()
                    : new TArray([Type::getString(), Type::getMixed()]),
            ];
        }
        return [TKeyedArray::make(
            $properties,
            null,
            $all_sealed ? null : [Type::getString(), Type::getMixed()],
        )];
    }

    /**
     * @param TKeyOf|TValueOf $return_type
     * @return non-empty-list<Atomic>
     */
    private static function expandKeyOfValueOf(
        Codebase $codebase,
        Atomic &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants = true,
        bool $evaluate_conditional_types = false,
        bool $final = false,
        bool $expand_generic = false,
        bool $expand_templates = false,
        bool $throw_on_unresolvable_constant = false,
    ): array {
        // Expand class constants to their atomics
        $type_atomics = [];
        foreach ($return_type->type->getAtomicTypes() as $type_param) {
            if (!$evaluate_class_constants || !$type_param instanceof TClassConstant) {
                $type_param_expanded = self::expandAtomic(
                    $codebase,
                    $type_param,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );
                $type_atomics = [...$type_atomics, ...$type_param_expanded];
                continue;
            }

            if ($self_class) {
                $type_param = $type_param->replaceClassLike('self', $self_class);
            }

            if ($parent_class !== null) {
                $type_param = $type_param->replaceClassLike('parent', $parent_class);
            }

            if ($throw_on_unresolvable_constant
                && !$codebase->classOrInterfaceOrEnumExists($type_param->fq_classlike_name)
            ) {
                throw new UnresolvableConstantException($type_param->fq_classlike_name, $type_param->const_name);
            }

            try {
                $constant_type = $codebase->classlikes->getClassConstantType(
                    $type_param->fq_classlike_name,
                    $type_param->const_name,
                    ReflectionProperty::IS_PRIVATE,
                    null,
                    [],
                    false,
                    $return_type instanceof TValueOf,
                );
            } catch (CircularReferenceException) {
                return [$return_type];
            }

            if (!$constant_type
                || (
                    $return_type instanceof TKeyOf
                    && !TKeyOf::isViableTemplateType($constant_type)
                )
                || (
                    $return_type instanceof TValueOf
                    && !TValueOf::isViableTemplateType($constant_type)
                )
            ) {
                if ($throw_on_unresolvable_constant) {
                    throw new UnresolvableConstantException($type_param->fq_classlike_name, $type_param->const_name);
                }

                return [$return_type];
            }

            $type_atomics = array_merge(
                $type_atomics,
                array_values($constant_type->getAtomicTypes()),
            );
        }
        if ($return_type instanceof TKeyOf) {
            $new_return_types = TKeyOf::getArrayKeyType(new Union($type_atomics));
        } else {
            $new_return_types = TValueOf::getValueType(new Union($type_atomics), $codebase);
        }

        if ($new_return_types === null) {
            return [$return_type];
        }

        return array_values($new_return_types->getAtomicTypes());
    }
}
