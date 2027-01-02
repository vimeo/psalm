<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\ClassLikeStringComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\ConditionalSubjectReplacer;
use Psalm\Internal\TypeVisitor\ContainsConditionalVisitor;
use Psalm\Internal\TypeVisitor\ContainsStaticVisitor;
use Psalm\Internal\TypeVisitor\DecidedConditionalReplacer;
use Psalm\Internal\TypeVisitor\DerivedTemplateCollector;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeLocalizer;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TAnonymousClassInstance;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIndexedAccess;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonDecimalIntString;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TPropertiesOf;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplatePropertiesOf;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTraitString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\CallableTemplateParam;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_filter;
use function array_intersect;
use function array_keys;
use function array_map;
use function array_merge;
use function array_shift;
use function array_values;
use function count;
use function implode;
use function is_int;
use function sort;
use function str_starts_with;
use function strtolower;

use const ARRAY_FILTER_USE_BOTH;

/**
 * @internal
 */
final class TemplateInferredTypeReplacer
{
    /**
     * This replaces template types in unions with the inferred types they should be
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function replace(
        Union $union,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): Union {
        $recursive_parts = $union->getRecursiveParts();

        // a recursive alias can't hold a template: only the types next to it, and the arguments of other aliases, can
        if ($recursive_parts !== null) {
            $parts = [];

            foreach ($recursive_parts as $part) {
                if ($part instanceof TTypeAlias && $part->type_params === []) {
                    $parts[] = $part;
                    continue;
                }

                $replaced = self::replace(new Union([$part]), $template_result, $codebase);
                $parts = [...$parts, ...($replaced->getRecursiveParts() ?? array_values($replaced->getAtomicTypes()))];
            }

            return $parts === $recursive_parts ? $union : Union::makeRecursive($parts, [
                'from_docblock' => $union->from_docblock,
                'possibly_undefined' => $union->possibly_undefined,
                'parent_nodes' => $union->parent_nodes,
            ]);
        }

        if (LeafTypes::isLeafUnion($union)) {
            return $union;
        }

        $union = self::replaceTypes(
            self::distributeIntersectedTemplates($union, $template_result, $codebase),
            $template_result,
            $codebase,
        );

        if (!$codebase
            || $union->getRecursiveParts() !== null
            || !array_any(
                $union->getAtomicTypes(),
                static fn(Atomic $type): bool => $type instanceof TIntersection || $type instanceof TIndexedAccess,
            )
        ) {
            return $union;
        }

        // an intersection is intersected, and an offset read, once their templates are replaced
        $atomic_types = [];

        foreach ($union->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TIntersection && !$atomic_type instanceof TIndexedAccess) {
                $atomic_types[] = $atomic_type;
                continue;
            }

            // the templates an offset access still holds are read at their bounds, except in a pass that replaces
            // only the star marks, which leaves them to the pass binding them
            /** @psalm-suppress ImpureMethodCall reads codebase storage */
            $resolved_types = $atomic_type instanceof TIntersection
                ? TypeParser::resolveIntersection($atomic_type, $codebase)
                : TypeExpander::expandAtomic(
                    $codebase,
                    $atomic_type,
                    null,
                    null,
                    null,
                    true,
                    !$template_result->star_marks_only,
                );

            foreach ($resolved_types as $resolved_type) {
                $atomic_types[] = $resolved_type;
            }
        }

        return self::combineReplacedTypes($union, $atomic_types, false, $codebase);
    }

    /**
     * Replaces the templates generated for the parameters that conditional types are about, and for the `_` purity of
     * parameters, with their bounds. Given the definers of the templates a docblock can name where the type is written
     * (the class, the function-like), the templates of other definers are replaced too (those of a constructor
     * a property got its type from).
     *
     * @param array<string, true>|null $definers_in_scope
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function replaceGeneratedTemplates(
        Union $type,
        Codebase $codebase,
        ?array $definers_in_scope = null,
    ): Union {
        $generated_templates = self::getUnnamableTemplateBounds($type, $codebase, $definers_in_scope);

        return $generated_templates === []
            ? $type
            : self::replace($type, new TemplateResult([], $generated_templates), $codebase);
    }

    /**
     * The bounds of the templates of $type that replaceGeneratedTemplates() replaces, by name and definer
     *
     * @param array<string, true>|null $definers_in_scope
     * @return array<string, array<string, Union>>
     * @psalm-external-mutation-free
     */
    public static function getUnnamableTemplateBounds(
        Union $type,
        Codebase $codebase,
        ?array $definers_in_scope = null,
    ): array {
        $bounds = [];

        $template_types = $type->getTemplateTypes();

        // `value-of<T>` names T, with T as its bound
        foreach (DerivedTemplateCollector::collect($type) as $derived_type) {
            $bound = null;

            foreach ($derived_type->as->getAtomicTypes() as $bound_part) {
                $bound = Type::combineUnionTypes(
                    $bound,
                    $bound_part instanceof TTemplateParam
                        && $bound_part->param_name === $derived_type->param_name
                        && $bound_part->defining_class === $derived_type->defining_class
                        ? $bound_part->as
                        : new Union([$bound_part]),
                    $codebase,
                );
            }

            $template_types[] = new TTemplateParam(
                $derived_type->param_name,
                $bound,
                $derived_type->defining_class,
            );
        }

        foreach ($template_types as $template_type) {
            $name = $template_type->param_name;

            if (str_starts_with($name, 'TGeneratedFromParam')
                || PurityWildcard::isTemplateName($name)
                || ($definers_in_scope !== null
                    && $template_type->defining_class !== CallableTemplates::OWNER
                    && !isset($definers_in_scope[$template_type->defining_class]))
            ) {
                // a parameter narrowed in between has the same template with another bound
                $bounds[$name][$template_type->defining_class] = Type::combineUnionTypes(
                    $bounds[$name][$template_type->defining_class] ?? null,
                    $template_type->as,
                    $codebase,
                );
            }
        }

        return $bounds;
    }

    /**
     * The type as a docblock can name it, or null if there is none to write: a mixed type, or one that promises more
     * than $type once its generated templates are replaced (`Closure(Closure[_]): int` doesn't accept the impure
     * closures `Closure(Closure[impure]): int` does)
     *
     * @param array<string, true>|null $definers_in_scope see replaceGeneratedTemplates()
     */
    public static function getWritableType(Union $type, Codebase $codebase, ?array $definers_in_scope = null): ?Union
    {
        // the bounds of a type variable may hold a generated template
        $resolved_type = $type;
        (new TypeVariableResolver($codebase, construction_site_only: false))->traverse($resolved_type);

        $writable_type = self::replaceGeneratedTemplates($resolved_type, $codebase, $definers_in_scope);

        if ($writable_type === $resolved_type) {
            $writable_type = $type;
        } elseif (!UnionTypeComparator::isContainedBy($codebase, $type, $writable_type)) {
            return null;
        }

        // a template generated for a mixed parameter is no mixed type before it is replaced
        return $writable_type->hasMixed() ? null : $writable_type;
    }

    /**
     * Whether a param of a callable of $type is a conditional type, or holds one
     *
     * @psalm-mutation-free
     */
    public static function hasConditionalInCallableParams(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!($atomic_type instanceof TCallable || $atomic_type instanceof TClosure)
                || $atomic_type->templates !== null
                || $atomic_type->params === null
            ) {
                continue;
            }

            foreach ($atomic_type->params as $param) {
                if (!$param->type) {
                    continue;
                }

                if ((new ContainsConditionalVisitor())->isIn($param->type)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * $type with each conditional in the params of its callables that $template_result decides replaced by the
     * branches it takes, as declared: the templates of the branches are then replaced as those of any param. A
     * closure given for $type takes these params, and a callable that takes a narrower param accepts more closures.
     *
     * @param bool $with_mixed whether a conditional whose branches hold `mixed` is decided too
     */
    public static function decideConditionalsInCallableParams(
        Union $type,
        TemplateResult $template_result,
        Codebase $codebase,
        bool $with_mixed = true,
    ): Union {
        $atomic_types = $type->getAtomicTypes();
        $changed = false;

        foreach ($atomic_types as $key => $atomic_type) {
            if (!($atomic_type instanceof TCallable || $atomic_type instanceof TClosure)
                || $atomic_type->templates !== null
                || $atomic_type->params === null
            ) {
                continue;
            }

            $params = $atomic_type->params;
            $decider = new DecidedConditionalReplacer($template_result, $codebase, $with_mixed);

            foreach ($params as $offset => $param) {
                if (!$param->type) {
                    continue;
                }

                $param_type = $param->type;
                $decider->traverse($param_type);

                if ($param_type !== $param->type) {
                    $params[$offset] = $param->setType($param_type);
                }
            }

            if ($params !== $atomic_type->params) {
                $atomic_types[$key] = $atomic_type->replace($params, $atomic_type->return_type);
                $changed = true;
            }
        }

        return $changed ? $type->setTypes($atomic_types) : $type;
    }

    /**
     * The branches of $conditional that the bound of its template takes, as declared, or null when the bound does not
     * decide it
     */
    public static function getDecidedBranches(
        TConditional $conditional,
        TemplateResult $template_result,
        Codebase $codebase,
    ): ?Union {
        $decision = self::decide($conditional, $template_result, $codebase);

        if ($decision === null) {
            return null;
        }

        [$conditional, $if_candidate_type, $else_candidate_type] = $decision;

        return Type::combineUnionTypes(
            $if_candidate_type
                ? self::refineBranch($conditional, $conditional->if_type, $if_candidate_type)
                : null,
            $else_candidate_type
                ? self::refineBranch($conditional, $conditional->else_type, $else_candidate_type)
                : null,
            $codebase,
        );
    }

    /**
     * The branch of $conditional that the bound of its template takes, as declared, or null when the bound does not
     * decide it or takes both
     */
    public static function getDecidedBranch(
        TConditional $conditional,
        TemplateResult $template_result,
        Codebase $codebase,
    ): ?Union {
        $decision = self::decide($conditional, $template_result, $codebase);

        if ($decision === null) {
            return null;
        }

        [$conditional, $if_candidate_type, $else_candidate_type] = $decision;

        if ($if_candidate_type && !$else_candidate_type) {
            return self::refineBranch($conditional, $conditional->if_type, $if_candidate_type);
        }

        if ($else_candidate_type && !$if_candidate_type) {
            return self::refineBranch($conditional, $conditional->else_type, $else_candidate_type);
        }

        return null;
    }

    /**
     * $conditional with what its condition names replaced by the bounds, and the values of the bound of its template
     * that take the if branch and the else branch, or null when the bound does not decide it
     *
     * @return array{TConditional, ?Union, ?Union}|null
     */
    private static function decide(
        TConditional $conditional,
        TemplateResult $template_result,
        Codebase $codebase,
    ): ?array {
        if (!isset($template_result->lower_bounds[$conditional->param_name][$conditional->defining_class])) {
            return null;
        }

        $conditional = self::expandStaticOfCall($codebase, $conditional, $template_result);

        // a `static` left in the condition may be a class that changes it
        if ((new ContainsStaticVisitor(false, true))->isIn($conditional->conditional_type)) {
            return null;
        }

        // the templates the condition names are compared by their bounds, as for a return type
        $conditional_type = self::replace($conditional->conditional_type, $template_result, $codebase);

        if ($conditional_type->getTemplateTypes() !== []) {
            return null;
        }

        $conditional = $conditional->setTypes(null, $conditional_type);

        [$if_candidate_type, $else_candidate_type, $from_type_variable] = self::getBranchCandidates(
            $template_result,
            $codebase,
            $conditional,
            $template_result->getLowerBounds(),
        );

        // the value of a type variable may be of the other branch
        if ($from_type_variable || (!$if_candidate_type && !$else_candidate_type)) {
            return null;
        }

        return [$conditional, $if_candidate_type, $else_candidate_type];
    }

    /**
     * $branch_type with the template of $conditional as what the candidates of the branch are, when they hold no
     * template nor `static`, which the bounds of the call would replace again: the other templates are left as
     * declared, for these bounds to replace
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function refineBranch(TConditional $conditional, Union $branch_type, Union $candidate_type): Union
    {
        if ($conditional->subject_type !== null
            || $candidate_type->getTemplateTypes() !== []
            || (new ContainsStaticVisitor())->isIn($candidate_type)
        ) {
            return $branch_type;
        }

        return self::replace(
            $branch_type,
            new TemplateResult([], [$conditional->param_name => [$conditional->defining_class => $candidate_type]]),
            null,
        );
    }

    /**
     * Splits a type intersected with a template inferred as a union into one type per member of the union: `Foo&T`
     * with `T` inferred as `A|B` is `(Foo&A)|(Foo&B)`, not `Foo&A&B`
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function distributeIntersectedTemplates(
        Union $union,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): Union {
        $types = [];
        $distributed = false;

        foreach ($union->getAtomicTypes() as $type) {
            // the key of an iterable or an object shape leaves out what it is intersected with, so a union can't hold
            // two of them
            if (($type instanceof TNamedObject
                    || $type instanceof TTemplateParam
                    || $type instanceof TCallableObject)
                && $type->extra_types
            ) {
                $parts = self::getIntersectionsOfInferredTemplates($type, $template_result, $codebase);
                $distributed = $distributed || $parts !== [$type];
            } elseif ($type instanceof TClassString && $type->as_type && $type->as_type->extra_types) {
                $parts = array_map(
                    static fn(TNamedObject $as_type): TClassString => $type->setAs($type->as, $as_type),
                    self::getIntersectionsOfInferredTemplates($type->as_type, $template_result, $codebase),
                );
                $distributed = $distributed || count($parts) > 1;
            } else {
                $types[] = $type;
                continue;
            }

            $types = [...$types, ...$parts];
        }

        return $distributed ? $union->setTypes($types) : $union;
    }

    /**
     * The intersections $type stands for, or $type alone where they can't be told apart in a union
     *
     * @template TType of TNamedObject|TTemplateParam|TCallableObject
     * @param TType $type
     * @return non-empty-list<TType>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function getIntersectionsOfInferredTemplates(
        Atomic $type,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): array {
        $parts = [$type];

        foreach ($type->extra_types as $key => $extra_type) {
            $lower_bounds = $extra_type instanceof TTemplateParam
                ? $template_result->lower_bounds[$extra_type->param_name][$extra_type->defining_class] ?? null
                : null;

            if ($lower_bounds === null) {
                continue;
            }

            // an intersection with anything else than an object is empty
            $members = array_filter(
                TemplateStandinTypeReplacer::getReadTypeFromBounds($lower_bounds, $codebase)->getAtomicTypes(),
                Type::isIntersectionType(...),
            );

            if (count($members) < 2) {
                continue;
            }

            $next_parts = [];

            foreach ($parts as $part) {
                foreach ($members as $member) {
                    $extra_types = $part->extra_types;
                    unset($extra_types[$key]);

                    $member_key = $member->getKey();

                    // another type with the key of this member (all object shapes have one) can't be told apart
                    if (isset($extra_types[$member_key]) && $extra_types[$member_key]->getId() !== $member->getId()) {
                        return [$type];
                    }

                    $extra_types[$member_key] = $member;
                    $next_parts[] = $part->setIntersectionTypes($extra_types);
                }
            }

            $parts = $next_parts;
        }

        if (count($parts) === 1) {
            return $parts;
        }

        // the same members in another order are the same intersection
        $unique_parts = [];
        $member_keys = [];

        foreach ($parts as $part) {
            $keys = [$part->getKey(false), ...array_keys($part->extra_types)];
            sort($keys);
            $id = implode('&', $keys);
            $unique_parts[$id] = $part;
            $member_keys[$id] = $keys;
        }

        // an intersection that has every member of another one is within it
        $outermost_parts = array_filter(
            $unique_parts,
            static fn(Atomic $part, string $id): bool => !array_any(
                $member_keys,
                static fn(array $other_keys, string $other_id): bool => $other_id !== $id
                    && $other_keys === array_intersect($other_keys, $member_keys[$id]),
            ),
            ARRAY_FILTER_USE_BOTH,
        );

        return array_values($outermost_parts) ?: [$type];
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function replaceTypes(
        Union $union,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): Union {
        $new_types = [];

        $is_mixed = false;
        $from_array_key = false;
        $has_never_from_docblock = false;
        $recursive_bounds = [];

        $inferred_lower_bounds = $template_result->getLowerBounds();

        $types = [];

        foreach (self::getAtomicTypesFitByAnInput($union, $template_result, $codebase) as $atomic_type) {
            $should_set = true;

            if ($atomic_type instanceof TConditional && $codebase) {
                $atomic_type = self::expandStaticOfCall($codebase, $atomic_type, $template_result);
            }

            $atomic_type = self::replaceInAtomic($atomic_type, $template_result, $codebase);

            if ($atomic_type instanceof TTemplateParam) {
                $template_type = self::replaceTemplateParam(
                    $codebase,
                    $atomic_type,
                    $inferred_lower_bounds,
                    $template_result,
                );

                // reading the types of a recursive bound unfolds it, and those of an alias being unfolded are not
                // known yet
                if ($template_type?->getRecursiveParts() !== null) {
                    $should_set = false;
                    $recursive_bounds[] = $template_type;
                } elseif ($template_type) {
                    $should_set = false;
                    $from_array_key = $from_array_key || $template_type->from_array_key;
                    $has_never_from_docblock = $has_never_from_docblock || self::isNeverFromDocblock($template_type);

                    foreach ($template_type->getAtomicTypes() as $template_type_part) {
                        if ($template_type_part::class === TMixed::class) {
                            $is_mixed = true;
                        }

                        $new_types[] = $template_type_part;
                    }
                } else {
                    $atomic_type = self::readBoundInPosition($atomic_type, $template_result, $codebase);
                }
            } elseif ($atomic_type instanceof TTemplateIndexedAccess) {
                /** @psalm-suppress ImpureMethodCall reads codebase storage */
                $template_type = self::resolveIndexedAccess($atomic_type, $template_result, $codebase);

                // like a template, it is left to the bindings applied after the star marks
                $should_set = $template_type === null && $template_result->star_marks_only;

                if ($template_type) {
                    foreach ($template_type->getAtomicTypes() as $template_type_part) {
                        if ($template_type_part::class === TMixed::class) {
                            $is_mixed = true;
                        }

                        $new_types[] = $template_type_part;
                    }
                } elseif (!$should_set) {
                    $new_types[] = new TMixed();
                }
            } elseif ($atomic_type instanceof TTemplateParamClass
                || $atomic_type instanceof TTemplateKeyOf
                || $atomic_type instanceof TTemplateValueOf
                || $atomic_type instanceof TTemplatePropertiesOf
            ) {
                $types_of_bound = $atomic_type instanceof TTemplateParamClass
                    ? self::replaceTemplateParamClass($codebase, $atomic_type, $inferred_lower_bounds)
                    : self::replaceTemplateOperator($codebase, $atomic_type, $inferred_lower_bounds);

                if ($types_of_bound !== []) {
                    $should_set = false;
                    // these are only never for a value only a docblock excludes
                    $has_never_from_docblock = $has_never_from_docblock || $types_of_bound[0] instanceof TNever;
                    $new_types = [...$new_types, ...$types_of_bound];
                }
            } elseif ($atomic_type instanceof TIntersection
                || $atomic_type instanceof TKeyOf
                || $atomic_type instanceof TValueOf
            ) {
                $atomic_type = self::replaceWrappedTypes($atomic_type, $template_result, $codebase);
            } elseif ($atomic_type instanceof TConditional
                && $codebase
            ) {
                /** @psalm-suppress ImpureMethodCall */
                $conditional_type = self::replaceConditional(
                    $template_result,
                    $codebase,
                    $atomic_type,
                    $inferred_lower_bounds,
                );

                $should_set = false;
                $from_array_key = $from_array_key || $conditional_type->from_array_key;
                $has_never_from_docblock = $has_never_from_docblock || self::isNeverFromDocblock($conditional_type);
                $new_types = [...$new_types, ...array_values($conditional_type->getAtomicTypes())];
            }

            if ($should_set) {
                $types[] = $atomic_type;
            }
        }

        $replaced_types = $is_mixed ? $new_types : [...$types, ...$new_types];

        return $recursive_bounds !== []
            ? self::combineWithRecursiveBounds($recursive_bounds, $replaced_types, $codebase)
                ->setPossiblyUndefined($union->possibly_undefined)
            : self::markNever(
                self::combineReplacedTypes($union, $replaced_types, $from_array_key, $codebase),
                $has_never_from_docblock,
            );
    }

    /**
     * Whether only a docblock says that no value is of the type
     *
     * @psalm-pure
     */
    private static function isNeverFromDocblock(Union $type): bool
    {
        return $type->isNever() && $type->kind_from_docblock;
    }

    /**
     * $type, which only a docblock says has no value if it is never and $from_docblock is true
     *
     * @psalm-pure
     */
    private static function markNever(Union $type, bool $from_docblock): Union
    {
        return $from_docblock && $type->isNever() ? $type->setProperties(['kind_from_docblock' => true]) : $type;
    }

    /**
     * @param non-empty-list<Union> $recursive_bounds
     * @param list<Atomic> $replaced_types
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function combineWithRecursiveBounds(
        array $recursive_bounds,
        array $replaced_types,
        ?Codebase $codebase,
    ): Union {
        if ($replaced_types !== []) {
            $recursive_bounds[] = new Union($replaced_types);
        }

        $combined = array_shift($recursive_bounds);

        foreach ($recursive_bounds as $type) {
            $combined = Type::combineUnionTypes($combined, $type, $codebase);
        }

        return $combined;
    }

    /**
     * @param list<Atomic> $atomic_types
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function combineReplacedTypes(
        Union $union,
        array $atomic_types,
        bool $from_array_key,
        ?Codebase $codebase,
    ): Union {
        // a union with no template is kept, so that the types it shares with others are not rebuilt for each of them
        if ($atomic_types === array_values($union->getAtomicTypes())) {
            return $union;
        }

        if ($atomic_types === []) {
            throw new UnexpectedValueException('This array should be full');
        }

        return IntMask::forgetUnfitBits($union->setTypes(
            count($atomic_types) === 1
                ? $atomic_types
                : TypeCombiner::combine($atomic_types, $codebase)->getAtomicTypes(),
        ))->setProperties([
            'from_array_key' => $from_array_key || $union->from_array_key,
        ]);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function replaceInAtomic(
        Atomic $atomic_type,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): Atomic {
        if ($atomic_type instanceof TIndexedAccess) {
            return $atomic_type->setTypes(
                self::replace($atomic_type->array_type, $template_result, $codebase),
                self::replace($atomic_type->offset, $template_result, $codebase),
            );
        }

        // the arguments of an alias may name the templates around it, as in `Pairs<U> = list<Pair<U>>`
        if ($atomic_type instanceof TTypeAlias && $atomic_type->type_params !== []) {
            return new TTypeAlias(
                $atomic_type->declaring_fq_classlike_name,
                $atomic_type->alias_name,
                array_map(
                    static fn(Union $type_param): Union => self::replace($type_param, $template_result, $codebase),
                    $atomic_type->type_params,
                ),
            );
        }

        if ((!$atomic_type instanceof TCallable && !$atomic_type instanceof TClosure)
            || $atomic_type->templates === null
        ) {
            $replaced_type = $atomic_type->replaceTemplateTypesWithArgTypes($template_result, $codebase);

            return $codebase
                && $atomic_type instanceof TGenericObject
                && $replaced_type instanceof TGenericObject
                ? StarProjection::readStars($atomic_type, $replaced_type, $template_result, $codebase)
                : $replaced_type;
        }

        // a template the callable declares hides one of the same name that a callable around it declares
        foreach ($atomic_type->templates as $template) {
            if (isset($template_result->lower_bounds[$template->name][CallableTemplates::OWNER])) {
                $template_result = clone $template_result;
                unset($template_result->lower_bounds[$template->name][CallableTemplates::OWNER]);
            }
        }

        // the bounds and defaults of the templates a callable declares may use templates of the scope
        $replaced_type = $atomic_type->replaceTemplateTypesWithArgTypes($template_result, $codebase)->setTemplates(
            self::replaceCallableTemplates($atomic_type->templates, $template_result, $codebase),
        );

        // a template the signature gets is none of those the callable declares, whatever its name
        return $replaced_type === $atomic_type
            ? $atomic_type
            : CallableTemplates::distinct($codebase, $replaced_type, $atomic_type);
    }

    /**
     * @param non-empty-list<CallableTemplateParam> $templates
     * @return non-empty-list<CallableTemplateParam>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function replaceCallableTemplates(
        array $templates,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): array {
        return array_map(
            static fn(CallableTemplateParam $template): CallableTemplateParam => $template->replace(
                self::replace($template->as, $template_result, $codebase),
                $template->default ? self::replace($template->default, $template_result, $codebase) : null,
            ),
            $templates,
        );
    }

    /**
     * What `T[offset]` is once the templates stand for their bounds: mixed if the array has nothing at the offset, or
     * null while one of them is unknown
     */
    public static function resolveIndexedAccess(
        TTemplateIndexedAccess $atomic_type,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): ?Union {
        // the template types of a receiver's class are what its templates stand for
        $array_type = $template_result->readonly
            ? $template_result->template_types[$atomic_type->array_param_name][$atomic_type->defining_class] ?? null
            : null;

        if ($array_type !== null) {
            $array_type = TypeVariableResolver::resolveTopLevel($array_type, $codebase);
        } else {
            $array_type = self::getReadBound(
                $template_result->getLowerBounds(),
                $atomic_type->array_param_name,
                $atomic_type->defining_class,
                $codebase,
            );

            if ($array_type === null) {
                return null;
            }
        }

        $offset = TypeVariableResolver::resolveTopLevel(
            self::replace(
                $atomic_type->offset,
                $template_result->readonly
                    ? new TemplateResult([], $template_result->template_types)
                    : $template_result,
                $codebase,
            ),
            $codebase,
        );

        if ($codebase) {
            $offset = TypeExpander::expandUnion($codebase, $offset, null, null, null);
        }

        $template_collector = new TemplateTypeCollector(true);
        $template_collector->traverse($offset);

        if ($template_collector->getTemplateTypes()) {
            return null;
        }

        $type = self::getIndexedAccessType($array_type, $offset, $codebase);

        // a `never` would end the code that reads the offset
        return $type === null || $type->isNever() ? Type::getMixed() : $type;
    }

    /**
     * The type that each array of `$array_type` gives at each key of `$offset_type`, or null if one of them has
     * nothing there; for a shape, the keys that fit a type that is not a literal are read together, and null, as PHP
     * reads it, gives null at any offset
     */
    public static function getIndexedAccessType(Union $array_type, Union $offset_type, ?Codebase $codebase): ?Union
    {
        $types = [];

        foreach ($array_type->getAtomicTypes() as $array_atomic) {
            if ($array_atomic instanceof TNull) {
                $types[] = Type::getNull(true);

                continue;
            }

            foreach ($offset_type->getAtomicTypes() as $offset_atomic) {
                foreach (self::getOffsetKeys($offset_atomic) as $key_atomic) {
                    if (!($array_atomic instanceof TKeyedArray
                        ? self::addShapeOffsetTypes($types, $array_atomic, $key_atomic, $codebase)
                        : $array_atomic instanceof TArray
                            && self::addArrayOffsetType($types, $array_atomic->type_params, $key_atomic, $codebase))
                    ) {
                        return null;
                    }
                }
            }
        }

        return $types === [] ? null : Type::combineUnionTypeArray($types, $codebase);
    }

    /**
     * The keys PHP reads an offset as: a bool as an int, null as '' and a string holding a decimal int as the int
     *
     * @return non-empty-list<Atomic>
     */
    private static function getOffsetKeys(Atomic $offset_atomic): array
    {
        if ($offset_atomic instanceof TNull) {
            return [Type::getAtomicStringFromLiteral('')];
        }

        if ($offset_atomic instanceof TBool) {
            return match (true) {
                $offset_atomic instanceof TTrue => [new TLiteralInt(1)],
                $offset_atomic instanceof TFalse => [new TLiteralInt(0)],
                default => [new TLiteralInt(0), new TLiteralInt(1)],
            };
        }

        if ($offset_atomic instanceof TLiteralString
            && !$offset_atomic instanceof TLiteralClassString
            && ($int = ArrayAnalyzer::getLiteralArrayKeyInt($offset_atomic->value)) !== false
        ) {
            return [new TLiteralInt($int)];
        }

        return [$offset_atomic];
    }

    /**
     * Adds the types the shape has at the keys of the offset, or returns false if it has nothing there
     *
     * @param list<Union> $types
     */
    private static function addShapeOffsetTypes(
        array &$types,
        TKeyedArray $shape,
        Atomic $offset_atomic,
        ?Codebase $codebase,
    ): bool {
        if ($offset_atomic instanceof TLiteralString || $offset_atomic instanceof TLiteralInt) {
            if (isset($shape->properties[$offset_atomic->value])) {
                $types[] = $shape->properties[$offset_atomic->value]->setPossiblyUndefined(false);

                return true;
            }

            return $shape->fallback_params !== null
                && self::addArrayOffsetType($types, $shape->fallback_params, $offset_atomic, $codebase);
        }

        $found = false;

        // a key is read by an offset type that holds it, and an int key also by a string type that holds the int
        if ($codebase) {
            foreach ($shape->properties as $key => $property) {
                if (AtomicTypeComparator::isContainedBy(
                    $codebase,
                    is_int($key) ? new TLiteralInt($key) : Type::getAtomicStringFromLiteral($key),
                    $offset_atomic,
                ) || (is_int($key) && AtomicTypeComparator::isContainedBy(
                    $codebase,
                    Type::getAtomicStringFromLiteral((string) $key),
                    $offset_atomic,
                ))) {
                    $types[] = $property->setPossiblyUndefined(false);
                    $found = true;
                }
            }
        }

        // the keys of the rest of a list come after those it lists
        if ($shape->fallback_params !== null
            && !($shape->is_list
                && $offset_atomic instanceof TIntRange
                && $offset_atomic->max_bound !== null
                && $offset_atomic->max_bound < count($shape->properties))
        ) {
            $found = self::addArrayOffsetType($types, $shape->fallback_params, $offset_atomic, $codebase) || $found;
        }

        return $found;
    }

    /**
     * Adds the value of an array with these key and value types if the offset may be one of its keys, or returns
     * false if it may not
     *
     * @param list<Union> $types
     * @param array{Union, Union} $type_params
     */
    private static function addArrayOffsetType(
        array &$types,
        array $type_params,
        Atomic $offset_atomic,
        ?Codebase $codebase,
    ): bool {
        // an empty array has nothing at any offset
        if (!$codebase
            || $type_params[1]->isNever()
            || !(UnionTypeComparator::canExpressionTypesBeIdentical(
                $codebase,
                new Union([$offset_atomic]),
                $type_params[0],
            ) || ($type_params[0]->hasInt() && self::mayReadAsAnIntKey($offset_atomic)))
        ) {
            return false;
        }

        $types[] = $type_params[1];

        return true;
    }

    /**
     * Whether PHP may read the offset as an int key: a string that holds an integer is one
     *
     * @psalm-pure
     */
    private static function mayReadAsAnIntKey(Atomic $offset_atomic): bool
    {
        return $offset_atomic instanceof TString
            && !$offset_atomic instanceof TLiteralString
            && !$offset_atomic instanceof TClassString
            && !$offset_atomic instanceof TNonDecimalIntString
            && !$offset_atomic instanceof TTraitString;
    }

    /**
     * @param array<string, array<string, non-empty-list<TemplateBound>>> $inferred_lower_bounds
     * @return list<Atomic>
     * @psalm-external-mutation-free
     */
    private static function replaceTemplateParamClass(
        ?Codebase $codebase,
        TTemplateParamClass $atomic_type,
        array $inferred_lower_bounds,
    ): array {
        $template_type = self::getReadBound(
            $inferred_lower_bounds,
            $atomic_type->param_name,
            $atomic_type->defining_class,
            $codebase,
        );

        if ($template_type) {
            return TypeLocalizer::getClassStringsOf(
                $template_type->getAtomicTypes(),
                $atomic_type->setFromDocblock(false),
            );
        }

        // the template is not known, but the template it is bounded by may be
        $template_bound = $atomic_type->template_bound;
        $bound_type = $template_bound
            ? self::getReadBound(
                $inferred_lower_bounds,
                $template_bound->param_name,
                $template_bound->defining_class,
                $codebase,
            )
            : null;

        return $bound_type ? [$atomic_type->replaceTemplateBound($bound_type)] : [];
    }

    /**
     * What a template was inferred as, with its type variables read, or null if nothing binds it
     *
     * @param array<string, array<string, non-empty-list<TemplateBound>>> $inferred_lower_bounds
     * @psalm-external-mutation-free
     */
    private static function getReadBound(
        array $inferred_lower_bounds,
        string $param_name,
        string $defining_class,
        ?Codebase $codebase,
    ): ?Union {
        $bounds = $inferred_lower_bounds[$param_name][$defining_class] ?? null;

        return $bounds === null
            ? null
            : TemplateStandinTypeReplacer::getReadTypeFromBounds($bounds, $codebase);
    }

    /**
     * The members of a union that a value may be of as an input, `never` when there is none
     *
     * @return array<string, Atomic>
     * @psalm-mutation-free
     */
    private static function getAtomicTypesFitByAnInput(
        Union $union,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): array {
        $atomic_types = $union->getAtomicTypes();

        if (!$template_result->star_input) {
            return $atomic_types;
        }

        $fit_types = array_filter(
            $atomic_types,
            static fn(Atomic $atomic_type): bool => !self::isNeverAsInput($atomic_type, $template_result, $codebase),
        );

        return $fit_types === [] ? ['never' => new TNever()] : $fit_types;
    }

    /**
     * Whether no value is of a type as an input, as it is of a template bound to a `*` where it is only known to be
     * that: `Box<T>` for the `*` of a `Box<*>` too, as the argument may be any of its `Box`es. An array that requires
     * an element of such a type (`array{v: T}`, `list{T}`, `non-empty-list<T>`) is of no value either, not the empty
     * array that `array{v: never}` stands for elsewhere.
     *
     * @psalm-mutation-free
     */
    private static function isNeverAsInput(
        Atomic $atomic_type,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): bool {
        return match (true) {
            self::isIntersectedWithNeverAsInput($atomic_type, $template_result, $codebase) => true,
            $atomic_type instanceof TGenericObject
                => $atomic_type->getStarBoundProjections($template_result, $codebase) !== [],
            $atomic_type instanceof TKeyedArray
                => array_any(
                    $atomic_type->properties,
                    static fn(Union $property): bool => !$property->possibly_undefined
                        && self::isNeverUnionAsInput($property, $template_result, $codebase),
                ),
            $atomic_type instanceof TNonEmptyArray
                => array_any(
                    $atomic_type->type_params,
                    static fn(Union $type_param): bool
                        => self::isNeverUnionAsInput($type_param, $template_result, $codebase),
                ),
            $atomic_type instanceof TTemplateParamClass,
            $atomic_type instanceof TTemplateKeyOf,
            $atomic_type instanceof TTemplateValueOf,
            $atomic_type instanceof TTemplateParam
                => self::isNeverTemplateAsInput(
                    $atomic_type->param_name,
                    $atomic_type->defining_class,
                    $template_result,
                ),
            $atomic_type instanceof TClassString
                => $atomic_type->as_type !== null
                    && self::isIntersectedWithNeverAsInput($atomic_type->as_type, $template_result, $codebase),
            $atomic_type instanceof TTemplateIndexedAccess
                => self::isNeverTemplateAsInput(
                    $atomic_type->array_param_name,
                    $atomic_type->defining_class,
                    $template_result,
                ) || self::isNeverOffsetAsInput($atomic_type->offset, $template_result),
            $atomic_type instanceof TIndexedAccess
                => self::isNeverOffsetAsInput($atomic_type->array_type, $template_result)
                    || self::isNeverOffsetAsInput($atomic_type->offset, $template_result),
            // unlike the types above, these do not grow with the template: what they give for the `X` of a
            // `contravariant X` may not be what they give for the unknown type around it
            $atomic_type instanceof TTemplatePropertiesOf,
            $atomic_type instanceof TConditional
                => $template_result->isStarInput($atomic_type->param_name, $atomic_type->defining_class),
            default => false,
        };
    }

    /**
     * @psalm-mutation-free
     */
    private static function isIntersectedWithNeverAsInput(
        Atomic $atomic_type,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): bool {
        return Type::isIntersectionType($atomic_type) && array_any(
            $atomic_type->extra_types,
            static fn(Atomic $extra_type): bool => self::isNeverAsInput($extra_type, $template_result, $codebase),
        );
    }

    /**
     * @psalm-pure
     */
    private static function isNeverOffsetAsInput(Union $offset, TemplateResult $template_result): bool
    {
        $template_collector = new TemplateTypeCollector();
        $template_collector->traverse($offset);

        return array_any(
            $template_collector->getTemplateTypes(),
            static fn(TTemplateParam $template): bool => self::isNeverTemplateAsInput(
                $template->param_name,
                $template->defining_class,
                $template_result,
            ),
        );
    }

    /**
     * Whether no value is of a template bound to a `*`, a `covariant` or a `contravariant` argument as an input: what
     * is written to a `contravariant X` is `X`
     *
     * @psalm-pure
     */
    private static function isNeverTemplateAsInput(
        string $template_name,
        string $defining_class,
        TemplateResult $template_result,
    ): bool {
        return $template_result->isStarInput($template_name, $defining_class)
            && $template_result->getStarInputBound($template_name, $defining_class)->isNever();
    }

    /**
     * @psalm-mutation-free
     */
    private static function isNeverUnionAsInput(
        Union $union,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): bool {
        // a recursive alias can't hold a template
        return $union->getRecursiveParts() === null && array_all(
            $union->getAtomicTypes(),
            static fn(Atomic $atomic_type): bool => self::isNeverAsInput($atomic_type, $template_result, $codebase),
        );
    }

    /**
     * A template left in a type, with the others replaced in its bounds
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function readBoundInPosition(
        TTemplateParam $template,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): TTemplateParam {
        // `super E` of a method is what the class gives `E`
        if ($template->super !== null) {
            $template = $template->replaceSuper(self::replace($template->super, $template_result, $codebase));
        }

        return $template_result->star_marks_only && $template_result->star_input
            ? $template->replaceAs(self::replace($template->as, $template_result, $codebase))
            : $template;
    }

    /**
     * @param array<string, array<string, non-empty-list<TemplateBound>>> $inferred_lower_bounds
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function replaceTemplateParam(
        ?Codebase $codebase,
        TTemplateParam $atomic_type,
        array $inferred_lower_bounds,
        TemplateResult $template_result,
    ): ?Union {
        $template_type = TemplateStandinTypeReplacer::getRootTemplateType(
            $inferred_lower_bounds,
            $atomic_type->param_name,
            $atomic_type->defining_class,
            [],
            $codebase,
        );

        if (!$template_type) {
            return null;
        }

        if ($template_type->isMixed() && !$atomic_type->as->isMixed()) {
            // a bound that names other templates is what they were inferred as
            $template_type = $atomic_type->as->getTemplateTypes()
                ? self::replaceTypes($atomic_type->as, $template_result, $codebase)
                : $atomic_type->as;
        }

        if ($atomic_type->extra_types) {
            // a type variable cannot carry intersection types: the intersection lands on the types behind it
            $template_type = TypeVariableResolver::resolveTopLevel($template_type, $codebase);

            $types = [];
            foreach ($template_type->getAtomicTypes() as $atomic_template_type) {
                if (Type::isIntersectionType($atomic_template_type)
                    && !$atomic_template_type instanceof TCallableObject
                ) {
                    $types[] = $atomic_template_type->setIntersectionTypes(array_merge(
                        $atomic_type->extra_types,
                        $atomic_template_type->extra_types,
                    ));
                } elseif ($atomic_template_type instanceof TObject
                    || TemplateStandinTypeReplacer::canOnlyBeIntersectedWithAnObject(
                        $atomic_template_type,
                        $atomic_type->extra_types,
                    )
                ) {
                    $extra_types = $atomic_type->extra_types;

                    // a callable-object comes last: only the types after another first one are compared one by one
                    if ($atomic_template_type instanceof TCallableObject) {
                        $extra_types[$atomic_template_type->getKey()] = $atomic_template_type;
                    }

                    $first_atomic_type = array_shift($extra_types);

                    if ($extra_types !== []) {
                        $first_atomic_type = $first_atomic_type->setIntersectionTypes($extra_types);
                    }

                    $types[] = $first_atomic_type;
                } else {
                    $types[] = $atomic_template_type;
                }
            }
            $template_type = $template_type->setTypes($types);
        }

        return $template_type;
    }

    /**
     * @param array<string, array<string, non-empty-list<TemplateBound>>> $inferred_lower_bounds
     * @return list<Atomic>
     * @psalm-external-mutation-free
     */
    private static function replaceTemplateOperator(
        ?Codebase $codebase,
        TTemplateKeyOf|TTemplateValueOf|TTemplatePropertiesOf $atomic_type,
        array $inferred_lower_bounds,
    ): array {
        $template_type = self::getReadBound(
            $inferred_lower_bounds,
            $atomic_type->param_name,
            $atomic_type->defining_class,
            $codebase,
        );

        if ($template_type === null) {
            return [];
        }

        if ($atomic_type instanceof TTemplatePropertiesOf) {
            // the template of the operator is already bounded by what it was inferred as, through other templates
            return self::getPropertiesOfTypes(
                $atomic_type,
                TypeVariableResolver::resolveTopLevel($atomic_type->as->as, $codebase),
            );
        }

        $operator_type = self::getKeyOrValueOfType($atomic_type, $template_type);

        return $operator_type ? [$operator_type] : [];
    }

    /**
     * An intersection with its parts replaced, or `key-of<properties-of<T>>` of what T is
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function replaceWrappedTypes(
        TIntersection|TKeyOf|TValueOf $atomic_type,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): TIntersection|TKeyOf|TValueOf {
        if ($atomic_type instanceof TIntersection) {
            return $atomic_type->setTypes(array_map(
                static fn(Union $type): Union => self::replace($type, $template_result, $codebase),
                $atomic_type->types,
            ));
        }

        return TemplateKeyOrValueOf::withType(
            $atomic_type,
            self::replace($atomic_type->type, $template_result, $codebase),
        );
    }

    /**
     * `key-of<T>` or `value-of<T>` where T is $template_type, or null if that is no array
     *
     * @psalm-pure
     */
    private static function getKeyOrValueOfType(
        TTemplateKeyOf|TTemplateValueOf $atomic_type,
        Union $template_type,
    ): ?Atomic {
        // a value only a docblock excludes has no key nor value
        if (self::isNeverFromDocblock($template_type)) {
            return new TNever(true);
        }

        // the template stands for a template of a callable type: `key-of<T>` with `T` of a callable type opened or
        // renamed, which is the template under its bound
        $template = $template_type->isSingleAtomic() ? $template_type->getSingleAtomic() : null;

        if ($template instanceof TTemplateParam && CallableTemplates::isOwner($template->defining_class)) {
            return TemplateKeyOrValueOf::withTemplate(
                $atomic_type,
                $template->param_name,
                $template->defining_class,
                $template->as,
            );
        }

        if ($atomic_type instanceof TTemplateKeyOf
            && TKeyOf::isViableTemplateType($template_type)
        ) {
            return new TKeyOf($template_type);
        }

        if ($atomic_type instanceof TTemplateValueOf
            && TValueOf::isViableTemplateType($template_type)
        ) {
            return new TValueOf($template_type);
        }

        return null;
    }

    /**
     * The `properties-of` each class or template of the type, or none if it is not only made of them. An object of no
     * known class may have any property.
     *
     * @return list<TPropertiesOf|TTemplatePropertiesOf|TArray>
     * @psalm-pure
     */
    public static function getPropertiesOfTypes(TTemplatePropertiesOf $properties_of, Union $type): array
    {
        $properties_of_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNamedObject) {
                $properties_of_types[] = new TPropertiesOf($atomic_type, $properties_of->visibility_filter);
            } elseif ($atomic_type instanceof TTemplateParam) {
                $properties_of_types[] = new TTemplatePropertiesOf(
                    $atomic_type->param_name,
                    $atomic_type->defining_class,
                    $atomic_type,
                    $properties_of->visibility_filter,
                );
            } elseif ($atomic_type instanceof TObject || $atomic_type instanceof TObjectWithProperties) {
                $properties_of_types[] = new TArray([new Union([new TString()]), new Union([new TMixed()])]);
            } else {
                return [];
            }
        }

        return $properties_of_types;
    }

    /**
     * @param array<string, array<string, non-empty-list<TemplateBound>>> $inferred_lower_bounds
     */
    private static function replaceConditional(
        TemplateResult $template_result,
        Codebase $codebase,
        TConditional $conditional,
        array $inferred_lower_bounds,
    ): Union {
        [$if_candidate_type, $else_candidate_type, $from_type_variable] = self::getBranchCandidates(
            $template_result,
            $codebase,
            $conditional,
            $inferred_lower_bounds,
        );

        $type = $if_candidate_type || $else_candidate_type
            ? Type::combineUnionTypes(
                $if_candidate_type
                    ? self::replaceConditionalBranch(
                        $codebase,
                        $conditional,
                        $template_result,
                        $conditional->if_type,
                        $if_candidate_type,
                    )
                    : null,
                $else_candidate_type
                    ? self::replaceConditionalBranch(
                        $codebase,
                        $conditional,
                        $template_result,
                        $conditional->else_type,
                        $else_candidate_type,
                    )
                    : null,
                $codebase,
            )
            : Type::combineUnionTypes(
                self::replace($conditional->if_type, $template_result, $codebase),
                self::replace($conditional->else_type, $template_result, $codebase),
                $codebase,
            );

        // the value may be of the other branch
        return $from_type_variable ? $type->setFromTypeVariable(true) : $type;
    }

    /**
     * The candidates of the template a conditional is on that take its `if` branch and those that take its `else`
     * one, both null when the bounds don't decide it
     *
     * @param array<string, array<string, non-empty-list<TemplateBound>>> $inferred_lower_bounds
     * @return array{?Union, ?Union, bool} the candidates, and whether a type variable gave the bound
     */
    private static function getBranchCandidates(
        TemplateResult $template_result,
        Codebase $codebase,
        TConditional $atomic_type,
        array $inferred_lower_bounds,
    ): array {
        $template_type = isset($inferred_lower_bounds[$atomic_type->param_name][$atomic_type->defining_class])
            ? TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds(
                $inferred_lower_bounds[$atomic_type->param_name][$atomic_type->defining_class],
                $codebase,
            )
            : null;

        $live_type = null;

        if ($template_type) {
            // the condition is on what the result of a call holds
            $template_type = TypeVariableResolver::resolveTopLevel($template_type, $codebase, from_call: true);

            // and on what a new object holds, or may hold when nothing bound its template
            $resolved_type = TypeVariableResolver::resolveTopLevel($template_type, $codebase);

            if ($resolved_type !== $template_type) {
                $live_type = $template_type;
                $template_type = $resolved_type;
            }

            // the condition is decided on the values the variables of an array hold so far, not on a variable that
            // accepts any type
            $template_type = TypeVariableResolver::resolveInArrays($template_type, $codebase);
        }

        $subject_type = $atomic_type->subject_type;
        $from_type_variable = $live_type !== null || $template_type?->containsFromTypeVariable() === true;

        if ($template_type && $subject_type !== null) {
            $template_type = TypeExpander::expandUnion(
                $codebase,
                self::replace($subject_type, $template_result, $codebase),
                null,
                null,
                null,
            );

            foreach ($template_type->getAtomicTypes() as $subject_atomic_type) {
                if ($subject_atomic_type instanceof TTemplateParam
                    || $subject_atomic_type instanceof TTemplateKeyOf
                    || $subject_atomic_type instanceof TTemplateValueOf
                    || $subject_atomic_type instanceof TTemplateIndexedAccess
                    || $subject_atomic_type instanceof TTemplatePropertiesOf
                ) {
                    // still unknown
                    $template_type = null;
                    break;
                }
            }
        }

        if (!$template_type) {
            return [null, null, $from_type_variable];
        }

        // a condition in `@extends` is not expanded yet
        $conditional_type = TypeExpander::expandUnion($codebase, $atomic_type->conditional_type, null, null, null);
        $as_type = self::replace(
            $atomic_type->as_type,
            $template_result,
            $codebase,
        );

        if ($as_type->isNullable() && $template_type->isVoid()) {
            $template_type = Type::getNull();
        }

        if ($subject_type === null
            && !UnionTypeComparator::isContainedBy($codebase, $template_type, $as_type)
            && ($bounded_template_type = Type::intersectUnionTypes($template_type, $as_type, $codebase))
        ) {
            // a value of the template is of its bound, e.g. a mixed argument for a `T of ?string` param is a
            // string or null
            $template_type = $bounded_template_type;
        }

        $matching_if_types = [];
        $matching_else_types = [];
        $is_never_from_docblock = self::isNeverFromDocblock($template_type);
        $has_overlapping_candidate = false;

        $l = $template_type->getAtomicTypes();
        $candidates = array_values(isset($l['mixed']) ? [$l['mixed']] : $l);

        while (($candidate_atomic_type = array_shift($candidates)) !== null) {
            $comparison_result = new TypeComparisonResult();
            if (UnionTypeComparator::isOfConditionalType(
                $codebase,
                $candidate_atomic_type,
                $conditional_type,
                $comparison_result,
            )) {
                $matching_if_types[] = $candidate_atomic_type;

                // a value only a docblock excludes may be of the condition or not
                if ($atomic_type->is_condition_widened
                    || ($is_never_from_docblock && !$conditional_type->isNever())
                ) {
                    $matching_else_types[] = $candidate_atomic_type;
                }

                continue;
            }

            // an iterable not of the condition as a whole is an array or a Traversable, each of which may be
            if ($candidate_atomic_type instanceof TIterable
                && !$candidate_atomic_type->extra_types
                && !$conditional_type->isNever()
            ) {
                $candidates = [...$candidates, ...AtomicParts::splitIterable($candidate_atomic_type, $codebase)];

                continue;
            }

            $matching_else_types[] = $candidate_atomic_type;

            // no value is of the type `never`
            if ($conditional_type->isNever()) {
                continue;
            }

            // the final Closure has no object in common with such a candidate (an interface it does not
            // implement): nothing of it is in the if branch, so it stays only in the else one, decidably
            if (array_all(
                $conditional_type->getAtomicTypes(),
                static fn(Atomic $conditional_atomic_type): bool
                    => self::isDisjointFromClosure($codebase, $candidate_atomic_type, $conditional_atomic_type),
            )) {
                continue;
            }

            // only a candidate that can't be of the condition is decidably in the else branch; one that only
            // fails it through mixed type params, e.g. a Traversable for an iterable<int, int>, can be of it
            if ((!$comparison_result->type_coerced_from_mixed || $candidate_atomic_type instanceof TMixed)
                && self::isDisjoint($codebase, $candidate_atomic_type, $conditional_type)
                && !self::mayShareAChild($codebase, $candidate_atomic_type, $conditional_type)
            ) {
                continue;
            }

            $if_part = Type::intersectUnionTypes(
                new Union([$candidate_atomic_type]),
                $conditional_type,
                $codebase,
                allow_float_int_equality: false,
            );

            // the intersection of some overlapping types is unknown
            if ($if_part === null
                || !UnionTypeComparator::isContainedBy(
                    $codebase,
                    $if_part,
                    $conditional_type,
                    allow_float_int_equality: false,
                )
            ) {
                return [null, null, $from_type_variable];
            }

            // the candidate may or may not be of the condition, e.g. a string being a non-empty-string
            $has_overlapping_candidate = true;
            $matching_if_types = [...$matching_if_types, ...array_values($if_part->getAtomicTypes())];
        }

        // combined: a candidate and a part of another one, as array and callable-array, can share a key
        $if_candidate_type = $matching_if_types !== []
            ? self::markNever(TypeCombiner::combine($matching_if_types, $codebase), $is_never_from_docblock)
            : null;
        $else_candidate_type = $matching_else_types !== []
            ? self::markNever(TypeCombiner::combine($matching_else_types, $codebase), $is_never_from_docblock)
            : null;

        $else_comparison_result = new TypeComparisonResult();

        if ($else_candidate_type
            && $subject_type === null
            && !UnionTypeComparator::isContainedBy(
                $codebase,
                $else_candidate_type,
                $as_type,
                union_comparison_result: $else_comparison_result,
                allow_float_int_equality: false,
            )
        ) {
            // Failure to refine an unresolved generic is not proof that its branch is impossible.
            if ($has_overlapping_candidate
                && ($else_candidate_type->hasTemplateOrStatic() || $else_comparison_result->type_coerced_from_mixed)
            ) {
                return [null, null, $from_type_variable];
            }

            $else_candidate_type = null;
        }

        // a branch all of the values may take keeps the variable of the new object, which later code may still widen
        if ($live_type !== null && $subject_type === null) {
            $resolved_id = $template_type->getId();

            if ($if_candidate_type?->getId() === $resolved_id) {
                $if_candidate_type = $live_type;
            }

            if ($else_candidate_type?->getId() === $resolved_id) {
                $else_candidate_type = $live_type;
            }
        }

        return [$if_candidate_type, $else_candidate_type, $from_type_variable];
    }

    /**
     * A branch of a conditional type, where the type the condition is on is the candidates of the branch
     */
    private static function replaceConditionalBranch(
        Codebase $codebase,
        TConditional $conditional,
        TemplateResult $template_result,
        Union $branch_type,
        Union $candidate_type,
    ): Union {
        $refined_template_result = clone $template_result;

        if ($conditional->subject_type === null) {
            $refined_template_result->lower_bounds[$conditional->param_name][$conditional->defining_class] = [
                self::getBranchBound(
                    $candidate_type,
                    $template_result->lower_bounds[$conditional->param_name][$conditional->defining_class] ?? [],
                ),
            ];

            // `T` in `($value is false ? never : T)`, with `@param T $value`
            $param_template = $template_result->templates_of_one_param
                [$conditional->param_name]
                [$conditional->defining_class] ?? null;

            if ($param_template !== null) {
                $refined_template_result->lower_bounds[$param_template][$conditional->defining_class] = [
                    self::getBranchBound(
                        $candidate_type,
                        $template_result->lower_bounds[$param_template][$conditional->defining_class] ?? [],
                    ),
                ];
            }
        } else {
            (new ConditionalSubjectReplacer($conditional->subject_type, $candidate_type, $codebase))
                ->traverse($branch_type);
        }

        if ($branch_type === $conditional->if_type) {
            self::bindTemplatesOnlyTheConditionNames(
                $codebase,
                $conditional,
                $refined_template_result,
                $candidate_type,
            );
        }

        return self::replace($branch_type, $refined_template_result, $codebase);
    }

    /**
     * In the branch where `$id is class-string<T>` holds, a `T` no argument binds is what the value matches it with:
     * `Mailer` for `Mailer::class`
     */
    private static function bindTemplatesOnlyTheConditionNames(
        Codebase $codebase,
        TConditional $conditional,
        TemplateResult $template_result,
        Union $candidate_type,
    ): void {
        $template_collector = new TemplateTypeCollector();
        $template_collector->traverse($conditional->conditional_type);

        $unbound_template_types = [];

        foreach ($template_collector->getTemplateTypes() as $template) {
            $bounds = $template_result->lower_bounds[$template->param_name][$template->defining_class] ?? [];

            // a template of the callee that no argument binds has the bound never; one without bounds isn't the
            // callee's, e.g. the template of the caller in a class-string<U> argument
            if ($bounds !== [] && array_all(
                $bounds,
                static fn(TemplateBound $bound): bool => $bound->type->isNever(),
            )) {
                $unbound_template_types[$template->param_name][$template->defining_class] = $template->as;
            }
        }

        if ($unbound_template_types === []) {
            return;
        }

        $condition_result = new TemplateResult($unbound_template_types, []);

        TemplateStandinTypeReplacer::replace(
            $conditional->conditional_type,
            $condition_result,
            $codebase,
            null,
            $candidate_type,
        );

        foreach ($unbound_template_types as $template_name => $templates_by_class) {
            foreach ($templates_by_class as $defining_class => $as) {
                $bounds = $condition_result->lower_bounds[$template_name][$defining_class] ?? [];

                if ($bounds === []) {
                    continue;
                }

                // a string that may be any class name matches the template with its own bound
                $template_result->lower_bounds[$template_name][$defining_class] = array_map(
                    static fn(TemplateBound $bound): TemplateBound
                        => self::namesATemplate($bound->type, $unbound_template_types)
                            ? new TemplateBound($as)
                            : $bound,
                    $bounds,
                );
            }
        }
    }

    /**
     * @param array<string, array<string, Union>> $template_types
     * @psalm-pure
     */
    private static function namesATemplate(Union $type, array $template_types): bool
    {
        $template_collector = new TemplateTypeCollector();
        $template_collector->traverse($type);

        return array_any(
            $template_collector->getTemplateTypes(),
            static fn(TTemplateParam $template): bool
                => isset($template_types[$template->param_name][$template->defining_class]),
        );
    }

    /**
     * The bound of a branch: given by an argument when every bound it narrows was, so that it stays in the terms of
     * the caller
     *
     * @param list<TemplateBound> $lower_bounds
     * @psalm-mutation-free
     */
    private static function getBranchBound(Union $candidate_type, array $lower_bounds): TemplateBound
    {
        $first_bound = $lower_bounds[0] ?? null;

        if ($first_bound === null
            || !array_all($lower_bounds, static fn(TemplateBound $bound): bool => $bound->arg_offset !== null)
        ) {
            return new TemplateBound($candidate_type);
        }

        return new TemplateBound(
            $candidate_type,
            0,
            $first_bound->arg_offset,
            $first_bound->equality_bound_classlike,
        );
    }

    /**
     * A param conditional with `static` of the call in its constraint and condition, before the bounds, which may hold
     * the `static` of the caller, are put in them: only when its template is bound by arguments alone (fallbacks and
     * defaults have no argument offset), as they were checked against the params with that `static`. A bound holding
     * the declared `static` (a closure param narrowed by an unexpanded hint) is compared with them as declared.
     *
     * @psalm-capabilities read-props
     */
    private static function expandStaticOfCall(
        Codebase $codebase,
        TConditional $conditional,
        TemplateResult $template_result,
    ): TConditional {
        $static_class_type = $template_result->static_class_type ?? $template_result->trait_user_static_type;
        $bounds = $template_result->lower_bounds[$conditional->param_name][$conditional->defining_class] ?? [];

        if ($static_class_type === null || $conditional->subject_type !== null || !$bounds) {
            return $conditional;
        }

        foreach ($bounds as $bound) {
            if ($bound->arg_offset === null || (new ContainsStaticVisitor(true))->isIn($bound->type)) {
                return $conditional;
            }
        }

        $final = $template_result->static_class_is_final;

        /** @psalm-suppress ImpureMethodCall reads codebase storage (constant types may be memoized) */
        return $conditional->setTypes(
            TypeExpander::expandStatic($codebase, $conditional->as_type, $static_class_type, $final),
            TypeExpander::expandStatic($codebase, $conditional->conditional_type, $static_class_type, $final),
        );
    }

    /**
     * Whether no value of $candidate is of $conditional_type
     */
    private static function isDisjoint(Codebase $codebase, Atomic $candidate, Union $conditional_type): bool
    {
        // a template is as disjoint as its bound: one bounded by `mixed` is never decidably disjoint
        if ($candidate instanceof TTemplateParam) {
            return array_all(
                $candidate->as->getAtomicTypes(),
                static fn(Atomic $bound): bool => self::isDisjoint($codebase, $bound, $conditional_type),
            );
        }

        // `Factory&Closure`, what `$factory instanceof Closure` leaves, is of what one of its parts is
        if ($candidate instanceof TIterable || $candidate instanceof TNamedObject) {
            foreach ($candidate->getIntersectionTypes() as $intersection_type) {
                if (!self::isDisjoint($codebase, $intersection_type, $conditional_type)) {
                    return false;
                }
            }
        }

        // the empty array is never a non-empty one, nor the reverse
        $overlapping_atomic_types = [];

        foreach ($conditional_type->getAtomicTypes() as $conditional_atomic_type) {
            if (!(self::isEmptyArray($candidate) && ArrayType::isNonEmpty($conditional_atomic_type))
                && !(ArrayType::isNonEmpty($candidate) && self::isEmptyArray($conditional_atomic_type))
            ) {
                $overlapping_atomic_types[] = $conditional_atomic_type;
            }
        }

        // between a shape with a fallback (a list, or an unsealed shape) and a generic array the branch is only
        // chosen when one contains the other: this keeps the conservative answer of the comparison, as the values of
        // both can still be the same (`[1]` is a `non-empty-list<int|string>` and an `array<int, int>`)
        foreach ($overlapping_atomic_types as $offset => $conditional_atomic_type) {
            if (self::isShapeWithFallback($candidate) && $conditional_atomic_type instanceof TArray
                || $candidate instanceof TArray && self::isShapeWithFallback($conditional_atomic_type)
            ) {
                $candidate_result = new TypeComparisonResult();
                $conditional_result = new TypeComparisonResult();

                if (AtomicTypeComparator::isContainedBy(
                    $codebase,
                    $candidate,
                    $conditional_atomic_type,
                    false,
                    false,
                    $candidate_result,
                )
                    || AtomicTypeComparator::isContainedBy(
                        $codebase,
                        $conditional_atomic_type,
                        $candidate,
                        false,
                        false,
                        $conditional_result,
                    )
                    || ($candidate_result->type_coerced && $conditional_result->type_coerced)
                ) {
                    return false;
                }

                unset($overlapping_atomic_types[$offset]);
            }
        }

        if ($overlapping_atomic_types === []) {
            return true;
        }

        return !UnionTypeComparator::canExpressionTypesBeIdentical(
            $codebase,
            new Union([$candidate]),
            new Union($overlapping_atomic_types),
            false,
        );
    }

    /**
     * Whether a child of the class of $candidate may be of $conditional_type, as one of a class that isn't final and
     * doesn't implement the interface of the condition
     */
    private static function mayShareAChild(Codebase $codebase, Atomic $candidate, Union $conditional_type): bool
    {
        if ($candidate instanceof TTemplateParam) {
            return array_any(
                $candidate->as->getAtomicTypes(),
                static fn(Atomic $bound): bool => self::mayShareAChild(
                    $codebase,
                    // the values of `T&Tag` are of the bound of `T` and of Tag
                    $bound instanceof TNamedObject
                        ? $bound->setIntersectionTypes([...$bound->extra_types, ...$candidate->extra_types])
                        : $bound,
                    $conditional_type,
                ),
            );
        }

        $object = $candidate instanceof TClassString ? $candidate->as_type : $candidate;

        // the class of `new A` is known exactly
        if (!$object instanceof TNamedObject
            || $object->definite_class
            || $object instanceof TAnonymousClassInstance
        ) {
            return false;
        }

        foreach ($conditional_type->getAtomicTypes() as $conditional_atomic_type) {
            if ($candidate instanceof TClassString) {
                $conditional_atomic_type = $conditional_atomic_type instanceof TClassString
                    && ClassLikeStringComparator::canBeOfTheSameKind($codebase, $candidate, $conditional_atomic_type)
                        ? $conditional_atomic_type->as_type
                        : null;
            }

            if ($conditional_atomic_type instanceof TNamedObject
                && AtomicTypeComparator::mayShareAChild($codebase, $object, $conditional_atomic_type)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function isShapeWithFallback(Atomic $type): bool
    {
        return $type instanceof TKeyedArray && $type->fallback_params !== null;
    }

    /**
     * Whether $candidate can't be a Closure: it is final and extends or implements nothing, so only the
     * class itself, `object`, `callable` and what they bound are possibly one
     */
    private static function isDisjointFromClosure(
        Codebase $codebase,
        Atomic $candidate,
        Atomic $conditional_atomic_type,
    ): bool {
        if (!$conditional_atomic_type instanceof TClosure) {
            return false;
        }

        if ($candidate instanceof TTemplateParam) {
            return array_all(
                $candidate->as->getAtomicTypes(),
                static fn(Atomic $bound): bool
                    => self::isDisjointFromClosure($codebase, $bound, $conditional_atomic_type)
                    || !UnionTypeComparator::canExpressionTypesBeIdentical(
                        $codebase,
                        new Union([$bound]),
                        new Union([$conditional_atomic_type]),
                        false,
                    ),
            );
        }

        // `Factory&Closure`, what `$factory instanceof Closure` leaves, is a Closure
        if ($candidate instanceof TIterable || $candidate instanceof TNamedObject) {
            foreach ($candidate->getIntersectionTypes() as $intersection_type) {
                if (!self::isDisjointFromClosure($codebase, $intersection_type, $conditional_atomic_type)) {
                    return false;
                }
            }
        }

        return $candidate instanceof TIterable
            || ($candidate instanceof TNamedObject && strtolower($candidate->value) !== 'closure');
    }

    /**
     * @psalm-pure
     */
    private static function isEmptyArray(Atomic $type): bool
    {
        return $type instanceof TArray && $type->isEmptyArray();
    }
}
