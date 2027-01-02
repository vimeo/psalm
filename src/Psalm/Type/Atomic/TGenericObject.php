<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\PurityArguments;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function array_any;
use function array_values;
use function count;
use function implode;
use function in_array;
use function sort;

/**
 * Denotes an object type that has generic parameters e.g. `ArrayObject<string, Foo\Bar>`
 *
 * The arguments of the purity templates of the class, if any, are the last type parameters, like
 * the templates in the class storage; they are written in brackets before the others:
 * `Traversable[pure]<int, string>` has the type parameters `int`, `string` and `pure`.
 *
 * @psalm-immutable
 * @api
 */
final class TGenericObject extends TNamedObject
{
    /**
     * @use GenericTrait<non-empty-list<Union>>
     */
    use GenericTrait;

    /**
     * @var non-empty-list<Union>
     */
    public array $type_params;

    /**
     * What each type argument stands for besides its type, by offset: the type of a `*` or a left out argument is
     * the bound of its template, with the other arguments applied
     *
     * @var array<int, TypeArgumentProjection>
     */
    private array $projections = [];

    /**
     * @param string                $value the name of the object
     * @param non-empty-list<Union> $type_params
     * @param array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $extra_types
     */
    public function __construct(
        string $value,
        array $type_params,
        /** @var bool if the parameters have been remapped to another class */
        public bool $remapped_params = false,
        bool $is_static = false,
        array $extra_types = [],
        bool $from_docblock = false,
    ) {
        $this->type_params = $type_params;
        parent::__construct(
            $value,
            $is_static,
            false,
            $extra_types,
            $from_docblock,
        );
    }

    /**
     * @return array{list<Union>, list<Union>}
     */
    public function getTypeParamsAndPurityArgs(): array
    {
        return PurityArguments::split($this->type_params);
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return $this->value . $this->getTypeParamsId($exact) . ($this->is_static ? '&static' : '')
            . $this->getIntersectionTypesId($exact);
    }

    /**
     * @param  array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        return $this->getNamespacedClassName($namespace, $aliased_classes, $this_class)
            . ($use_phpdoc_format ? '' : $this->getNamespacedTypeParams($namespace, $aliased_classes, $this_class))
            . $this->getNamespacedIntersectionTypes($namespace, $aliased_classes, $this_class, $use_phpdoc_format);
    }

    /**
     * @internal
     * @psalm-mutation-free
     */
    public function getProjection(int $offset): ?TypeArgumentProjection
    {
        return $this->projections[$offset] ?? null;
    }

    /**
     * @internal
     * @return array<int, TypeArgumentProjection>
     * @psalm-mutation-free
     */
    public function getProjections(): array
    {
        return $this->projections;
    }

    /**
     * @internal
     * @psalm-mutation-free
     */
    public function hasStarProjection(): bool
    {
        return in_array(TypeArgumentProjection::Star, $this->projections, true);
    }

    /**
     * Whether an argument is a `*`, a `covariant` or a `contravariant` one: one unknown type
     *
     * @internal
     * @psalm-mutation-free
     */
    public function hasUnknownArgument(): bool
    {
        return array_any(
            $this->projections,
            static fn(TypeArgumentProjection $projection): bool => $projection->isUnknown(),
        );
    }

    /**
     * @internal
     * @param array<int, TypeArgumentProjection> $projections
     */
    public function setProjections(array $projections): self
    {
        if ($this->projections === $projections) {
            return $this;
        }

        $cloned = clone $this;
        $cloned->projections = $projections;

        return $cloned;
    }

    /**
     * The object with other type arguments. An argument that is replaced by a different type is no `*` or left out
     * argument any more: a plugin that rebuilds an argument (`Relation<User, *>` with a pivot class) means that type,
     * while one that rebuilds an equal type keeps the marker. A `covariant` or `contravariant` argument keeps its
     * variance, which is written next to the type it holds.
     *
     * @param non-empty-list<Union> $type_params
     */
    public function setTypeParams(array $type_params): static
    {
        if ($this->type_params === $type_params) {
            return $this;
        }

        $cloned = clone $this;
        $cloned->type_params = $type_params;

        foreach ($cloned->projections as $offset => $projection) {
            if (isset($type_params[$offset])
                && ($projection === TypeArgumentProjection::Covariant
                    || $projection === TypeArgumentProjection::Contravariant)
            ) {
                continue;
            }

            if (!isset($type_params[$offset], $this->type_params[$offset])
                || !$type_params[$offset]->equals($this->type_params[$offset])
            ) {
                unset($cloned->projections[$offset]);
            }
        }

        return $cloned;
    }

    /**
     * The object with the same projections holding other types, for what only refines the type a `*` holds
     *
     * @internal
     * @param non-empty-list<Union> $type_params
     */
    public function setHeldTypes(array $type_params): static
    {
        if ($this->type_params === $type_params) {
            return $this;
        }

        $cloned = clone $this;
        $cloned->type_params = $type_params;

        return $cloned;
    }

    /**
     * The type arguments must be the same objects: combining keeps those as they are, while it may drop flags of equal
     * ones
     *
     * @internal
     */
    #[Override]
    public function isSameAs(Atomic $other): bool
    {
        return $this === $other
            || ($other instanceof self
                && $this->value === $other->value
                && $this->type_params === $other->type_params
                && $this->projections === $other->projections
                && $this->extra_types === $other->extra_types
                && $this->is_static === $other->is_static
                && $this->is_static_resolved === $other->is_static_resolved
                && $this->from_docblock === $other->from_docblock
                && $this->from_type_variable === $other->from_type_variable
                && !$this->hasFlagsLostByCombining()
                && !$other->hasFlagsLostByCombining());
    }

    /**
     * @psalm-mutation-free
     */
    private function hasFlagsLostByCombining(): bool
    {
        return $this->remapped_params
            || $this->definite_class
            || $this->from_mixed
            || $this->imported_constant !== null;
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        [$type_params, $purity_args] = $this->getTypeParamsAndPurityArgs();

        // the types a `contravariant` argument fits are not those of the union of what the arguments hold, so only
        // equal ones are merged
        $to_string = in_array(TypeArgumentProjection::Contravariant, $this->projections, true)
            ? static fn(Union $type_param): string => $type_param->getId()
            : self::getTypeParamKey(...);

        return $this->value
            . self::formatTypeParams($type_params, $purity_args, $to_string, $this)
            . ($include_extra ? $this->getIntersectionTypesId(true) : '');
    }

    /**
     * TypeCombiner merges the generic objects of the same key: those whose type arguments only differ by their
     * literals or by what their atomic types' keys leave out (`Foo<5>` and `Foo<6>`, `Foo<array{a: int}>` and
     * `Foo<list<int>>`)
     *
     * @psalm-pure
     */
    public static function getTypeParamKey(Union $type_param): string
    {
        if ($type_param->getRecursiveParts() !== null) {
            return $type_param->getId();
        }

        $keys = [];

        foreach ($type_param->getAtomicTypes() as $atomic_type) {
            $key = match (true) {
                $atomic_type instanceof TLiteralInt => 'int',
                $atomic_type instanceof TLiteralFloat => 'float',
                $atomic_type instanceof TLiteralString => 'string',
                default => $atomic_type->getKey(),
            };
            $keys[$key] = $key;
        }

        sort($keys);

        return implode('|', $keys);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return false;
    }

    #[Override]
    public function equals(Atomic $other_type, bool $ensure_source_equality): bool
    {
        if (!$other_type instanceof self) {
            return false;
        }

        if ($this->value !== $other_type->value
            || $this->is_static !== $other_type->is_static
            || !$this->intersectionTypesEqual($other_type->extra_types, $ensure_source_equality)
        ) {
            return false;
        }

        if (count($this->type_params) !== count($other_type->type_params)) {
            return false;
        }

        foreach ($this->type_params as $i => $type_param) {
            $projection = $this->getProjection($i);
            $other_projection = $other_type->getProjection($i);

            // a left out argument is the type it holds; the type of a `*` is a function of the class and the other
            // arguments (a bound mixin's `*` may hold a refinement of it, see StarProjection, which this ignores)
            if (($projection ?? TypeArgumentProjection::Omitted)
                    !== ($other_projection ?? TypeArgumentProjection::Omitted)
                || ($projection !== TypeArgumentProjection::Star
                    && !$type_param->equals($other_type->type_params[$i], $ensure_source_equality, false))
            ) {
                return false;
            }
        }

        return true;
    }

    #[Override]
    public function getAssertionString(): string
    {
        return $this->value;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return [...parent::getChildNodeKeys(), 'type_params'];
    }

    #[Override]
    public function replaceTemplateTypesWithStandins(
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer = null,
        ?Atomic $input_type = null,
        ?int $input_arg_offset = null,
        ?string $calling_class = null,
        ?string $calling_function = null,
        bool $replace = true,
        bool $add_lower_bound = false,
        int $depth = 0,
    ): static {
        $types = $this->replaceTypeParamsTemplateTypesWithStandins(
            $template_result,
            $codebase,
            $statements_analyzer,
            $input_type,
            $input_arg_offset,
            $calling_class,
            $calling_function,
            $replace,
            $add_lower_bound,
            $depth,
        );
        $intersection = $this->replaceIntersectionTemplateTypesWithStandins(
            $template_result,
            $codebase,
            $statements_analyzer,
            $input_type,
            $input_arg_offset,
            $calling_class,
            $calling_function,
            $replace,
            $add_lower_bound,
            $depth,
        );
        if (!$types && !$intersection) {
            return $this;
        }
        return (new self(
            $this->value,
            $types ?? $this->type_params,
            $this->remapped_params,
            $this->is_static,
            $intersection ?? $this->extra_types,
        ))->setIsStatic($this->is_static, $this->is_static_resolved)->setProjections($this->projections);
    }

    #[Override]
    public function replaceTemplateTypesWithArgTypes(TemplateResult $template_result, ?Codebase $codebase): static
    {
        // the projection of an argument of a receiver already keeps its methods from writing into what it mentions, so
        // inside it a covariant argument reads what the template is read as
        $args_template_result = $template_result;

        if ($template_result->star_receiver) {
            $args_template_result = clone $template_result;
            $args_template_result->star_receiver = false;
        }

        $type_params = $this->replaceTypeParamsTemplateTypesWithArgTypes(
            $args_template_result,
            $codebase,
        );
        $intersection = $this->replaceIntersectionTemplateTypesWithArgTypes(
            $template_result,
            $codebase,
        );
        $star_bound_projections = $this->getStarBoundProjections($template_result, $codebase);

        if (!$type_params && $intersection === null && $star_bound_projections === []) {
            return $this;
        }

        // an argument that mentions a template bound to an unknown type takes the marker of what is read from it
        $projections = $star_bound_projections + $this->projections;
        $type_params ??= $this->type_params;

        // a new `*` holds the bound of the template of this class, which resolve() computes from `mixed`; a new
        // `covariant X` holds the type the arguments were replaced with
        foreach ($star_bound_projections as $offset => $projection) {
            if ($projection === TypeArgumentProjection::Star) {
                $type_params[$offset] = Type::getMixed();
            }
        }

        return (new self(
            $this->value,
            array_values($type_params),
            true,
            $this->is_static,
            $intersection ?? $this->extra_types,
        ))
            ->setIsStatic($this->is_static, $this->is_static_resolved)
            ->setProjections($projections);
    }

    /**
     * Contravariant argument flips side, like callable params: `EventSource<covariant OrderEvent>` method's
     * `Listener<contravariant T>` must listen to every `OrderEvent`
     *
     * @internal
     */
    public function getTypeParamTemplateResult(
        int $offset,
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): TemplateResult {
        if ($template_result->star_bindings === [] || $codebase === null) {
            return $template_result;
        }

        return $this->isContravariantArgument($offset, $codebase)
            ? $template_result->flipStarPosition()
            : $template_result;
    }

    /**
     * Whether the object takes values of its type argument (`Consumer<T>`, `Box<contravariant T>`)
     *
     * @internal
     * @psalm-mutation-free
     */
    public function isContravariantArgument(int $offset, Codebase $codebase): bool
    {
        return $this->getArgumentVariance($offset, $this->getClassStorage($codebase))
            === TemplateVariance::Contravariant;
    }

    /**
     * @psalm-mutation-free
     */
    private function getClassStorage(Codebase $codebase): ?ClassLikeStorage
    {
        return $codebase->classlike_storage_provider->has($this->value)
            ? $codebase->classlike_storage_provider->get($this->value)
            : null;
    }

    /**
     * @psalm-mutation-free
     */
    private function getArgumentVariance(int $offset, ?ClassLikeStorage $class_storage): ?TemplateVariance
    {
        return $this->getProjection($offset) === TypeArgumentProjection::Contravariant
            ? TemplateVariance::Contravariant
            : $class_storage?->getTemplateVariance($offset);
    }

    /**
     * The arguments that mention a template the receiver bound to a `*`, `covariant` or `contravariant` argument
     * (`Box<T>`, `Box<Box<T>>` read from a `Box<*>`): what is read from the receiver is as unknown as the receiver, at
     * the outermost such argument. A covariant argument reads the bound and needs no marker, unless the types are
     * replaced for a receiver (see star_receiver): then it is a `*`. An invariant argument of a named class is
     * `covariant X` (`Box<covariant X>`), X being what is read from the receiver for the templates it mentions; a
     * contravariant one, or one of `static<T>`, is a `*`, which holds the bound of the template of the class (see
     * StarProjection::readStars()).
     *
     * @return array<int, TypeArgumentProjection>
     * @psalm-mutation-free
     */
    public function getStarBoundProjections(TemplateResult $template_result, ?Codebase $codebase): array
    {
        if ($codebase === null || $template_result->star_bindings === []) {
            return [];
        }

        // `static<T>` names no class here, so it is read as an invariant argument list
        $class_storage = $this->getClassStorage($codebase);
        $projections = [];

        foreach ($this->type_params as $offset => $type_param) {
            $variance = $this->getArgumentVariance($offset, $class_storage);

            // a covariant argument reads what the template is read as, and so does a contravariant argument of an input
            if (($variance === TemplateVariance::Covariant && !$template_result->star_receiver)
                || $this->getProjection($offset) === TypeArgumentProjection::Covariant
                || ($variance === TemplateVariance::Contravariant && $template_result->star_input)
            ) {
                continue;
            }

            $collector = new TemplateTypeCollector(true);
            $collector->traverseArray($type_param->getAtomicTypes());

            foreach ($collector->getTemplateTypes() as $template) {
                $binding = $template_result->star_bindings[$template->param_name][$template->defining_class] ?? null;

                if ($binding === null) {
                    continue;
                }

                if ($variance === TemplateVariance::Contravariant
                    || $variance === TemplateVariance::Covariant
                    || ($binding !== TypeArgumentProjection::Covariant && $class_storage === null)
                ) {
                    $projections[$offset] = TypeArgumentProjection::Star;

                    break;
                }

                $projections[$offset] = TypeArgumentProjection::Covariant;
            }
        }

        return $projections;
    }
}
