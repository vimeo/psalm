<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Closure;
use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\LeafTypes;
use Psalm\Internal\Type\StarProjection;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function implode;

/**
 * @template TTypeParams as array<Union>
 * @psalm-immutable
 * @api
 */
trait GenericTrait
{
    /**
     * @param TTypeParams $type_params
     * @return static
     */
    public function setTypeParams(array $type_params): self
    {
        if ($this->type_params === $type_params) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->type_params = $type_params;
        return $cloned;
    }

    /**
     * The type parameters written in angle brackets, and the purity arguments written in square
     * brackets before them (`Traversable[pure]<int, string>`): the trailing purity arguments of a
     * generic object, the purity of an iterable unless it is impure.
     *
     * @return array{list<Union>, list<Union>}
     */
    public function getTypeParamsAndPurityArgs(): array
    {
        return [$this->type_params, []];
    }

    /**
     * @param list<Union> $type_params
     * @param list<Union> $purity_args
     * @param Closure[read-props](Union): string $to_string
     */
    private static function formatTypeParams(
        array $type_params,
        array $purity_args,
        Closure $to_string,
        ?TGenericObject $generic_object = null,
    ): string {
        $s = '';

        if ($purity_args) {
            $args = [];

            foreach ($purity_args as $purity_arg) {
                $args[] = $to_string($purity_arg);
            }

            $s .= '[' . implode(', ', $args) . ']';
        }

        if ($type_params) {
            $params = [];

            foreach ($type_params as $i => $type_param) {
                $params[] = match ($generic_object?->getProjection($i)) {
                    TypeArgumentProjection::Star => StarProjection::NAME,
                    TypeArgumentProjection::Covariant => 'covariant ' . $to_string($type_param),
                    TypeArgumentProjection::Contravariant => 'contravariant ' . $to_string($type_param),
                    default => $to_string($type_param),
                };
            }

            $s .= '<' . implode(', ', $params) . '>';
        }

        return $s;
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return $this->value . $this->getTypeParamsId($exact);
    }

    private function getTypeParamsId(bool $exact): string
    {
        [$type_params, $purity_args] = $this->getTypeParamsAndPurityArgs();

        return self::formatTypeParams(
            $type_params,
            $purity_args,
            static fn(Union $type_param): string => $type_param->getId($exact),
            $this instanceof TGenericObject ? $this : null,
        );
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
        return $this->value
            . ($use_phpdoc_format ? '' : $this->getNamespacedTypeParams($namespace, $aliased_classes, $this_class))
            . $this->getNamespacedIntersectionTypes($namespace, $aliased_classes, $this_class, $use_phpdoc_format);
    }

    /**
     * @param  array<lowercase-string, string> $aliased_classes
     */
    private function getNamespacedTypeParams(?string $namespace, array $aliased_classes, ?string $this_class): string
    {
        [$type_params, $purity_args] = $this->getTypeParamsAndPurityArgs();

        return self::formatTypeParams(
            $type_params,
            $purity_args,
            static fn(Union $type_param): string =>
                $type_param->toNamespacedString($namespace, $aliased_classes, $this_class, false),
            $this instanceof TGenericObject ? $this : null,
        );
    }

    /**
     * @return TTypeParams|null
     */
    protected function replaceTypeParamsTemplateTypesWithStandins(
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
    ): ?array {

        $mapped_type_params = null;
        $input_projections = [];
        $input_offsets = [];
        $covariant_offsets = [];
        $contravariant_offsets = null;

        $type_params = $this->type_params;
        $bounds_before = [];

        foreach ($type_params as $offset => $type_param) {
            // no template to look the input up for
            if ($type_param->getRecursiveParts() !== null || LeafTypes::isLeafUnion($type_param)) {
                continue;
            }

            if ($input_type instanceof TIterable || $input_type instanceof TArray) {
                $input_type_param = $input_type->type_params[$offset] ?? null;
            } elseif ($input_type instanceof TKeyedArray) {
                $input_type_param = $offset === 0
                    ? $input_type->getGenericKeyType()
                    : $input_type->getGenericValueType();
            } elseif ($input_type instanceof TGenericObject
                && ($this instanceof TGenericObject || $this instanceof TIterable)
            ) {
                $mapped_type_params ??= TemplateStandinTypeReplacer::getMappedGenericTypeParams(
                    $codebase,
                    $input_type,
                    $this,
                    $covariant_offsets,
                    $input_projections,
                    $contravariant_offsets,
                    input_offsets: $input_offsets,
                );
                $input_type_param = $mapped_type_params[$offset] ?? null;
            } else {
                $input_type_param = null;
            }

            // an iterable may be an array
            if ($input_type_param && $offset === 0 && !$input_type instanceof TGenericObject) {
                $input_type_param = ArrayAnalyzer::getReadKeyType($input_type_param);
            }

            $variance = match (true) {
                isset($contravariant_offsets[$offset]) => TemplateVariance::Contravariant,
                // an argument of no known variance, as those of an iterable, is read as a covariant one
                $covariant_offsets[$offset] ?? true => TemplateVariance::Covariant,
                default => TemplateVariance::Invariant,
            };
            $input_projection = $input_projections[$offset] ?? null;

            // a `*` of the container takes no binding. A `*` of the input is no type of its own to bind a template to,
            // only one within the bound it holds, which a covariant argument reads. A `covariant X` input is read as
            // `X`, and a `contravariant X` one bounds a contravariant argument
            $is_star = $this instanceof TGenericObject
                && $this->getProjection($offset) === TypeArgumentProjection::Star;
            $takes_input = !$is_star
                && match ($input_projection) {
                    null => true,
                    TypeArgumentProjection::Covariant => $variance !== TemplateVariance::Contravariant,
                    TypeArgumentProjection::Contravariant => $variance === TemplateVariance::Contravariant,
                    default => $variance === TemplateVariance::Covariant,
                };

            // a `covariant X` input for an invariant argument holds a type within `X`, which bounds the template from
            // above
            $bounded_by_covariant_input = $takes_input
                && $variance === TemplateVariance::Invariant
                && $input_projection === TypeArgumentProjection::Covariant;

            // the object also is one of any wider argument, so what it holds binds the template as a value does
            $inferred_input = $input_type instanceof TGenericObject
                && isset($input_offsets[$offset])
                && $input_type->getProjection($input_offsets[$offset]) === TypeArgumentProjection::Inferred;

            $bounds_before[] = $template_result->lower_bounds;

            $type_params[$offset] = TemplateStandinTypeReplacer::replace(
                $type_param,
                $template_result,
                $codebase,
                $statements_analyzer,
                $takes_input ? $input_type_param : null,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                // a contravariant argument holds the types it fits: the input bounds the template from above, as a
                // callable's parameter does
                $bounded_by_covariant_input || $add_lower_bound !== ($variance === TemplateVariance::Contravariant),
                $variance === TemplateVariance::Invariant
                    && !$bounded_by_covariant_input
                    && !$inferred_input
                    && $this instanceof TGenericObject
                    ? $this->value
                    : null,
                $depth + 1,
            );
        }

        TemplateStandinTypeReplacer::alignDepthsOfItems($template_result, $bounds_before);

        return $type_params === $this->type_params ? null : $type_params;
    }

    /**
     * @return TTypeParams|null
     */
    protected function replaceTypeParamsTemplateTypesWithArgTypes(
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): ?array {
        $type_params = $this->type_params;
        foreach ($type_params as $offset => $type_param) {
            $type_param = TemplateInferredTypeReplacer::replace(
                $type_param,
                $this instanceof TGenericObject
                    ? $this->getTypeParamTemplateResult($offset, $template_result, $codebase)
                    : $template_result,
                $codebase,
            );

            if ($this instanceof TArray && $offset === 0) {
                $type_param = $type_param->hasMixed()
                    ? Type::getArrayKey()
                    : ArrayAnalyzer::castArrayKeyType($type_param);
            }

            $type_params[$offset] = $type_param;
        }

        return $type_params === $this->type_params ? null : $type_params;
    }
}
