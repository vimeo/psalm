<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Closure;
use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\StarProjection;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function array_map;
use function array_values;
use function count;
use function implode;
use function strpos;
use function substr;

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
        return $cloned instanceof TArray ? $cloned->setNextKey($cloned->next_key) : $cloned;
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
        $base_value = $this instanceof TNamedObject
            ? parent::toNamespacedString($namespace, $aliased_classes, $this_class, $use_phpdoc_format)
            : $this->value;

        if ($base_value === 'non-empty-array') {
            $base_value = 'array';
        }

        if ($use_phpdoc_format) {
            if ($this instanceof TNamedObject || $this instanceof TIterable) {
                return $base_value;
            }

            $value_type = $this->type_params[1];

            if ($value_type->isMixed() || $value_type->isNever()) {
                return $base_value;
            }

            $value_type_string = $value_type->toNamespacedString($namespace, $aliased_classes, $this_class, true);

            // `[]` binds tighter than `|` and `&`: `(A&B)[]`, not `A&B[]`
            if (TypeTokenizer::hasTopLevelOperator($value_type_string, '|&')) {
                return '(' . $value_type_string . ')[]';
            }

            return $value_type_string . '[]';
        }

        $intersection_pos = strpos($base_value, '&');
        if ($intersection_pos !== false) {
            $base_value = substr($base_value, 0, $intersection_pos);
        }
        [$type_params, $purity_args] = $this->getTypeParamsAndPurityArgs();

        //no need for special format if the key is not determined
        if ($this instanceof TArray &&
            count($type_params) === 2 &&
            $type_params[0]->isArrayKey()
        ) {
            //we remove the key for display
            unset($type_params[0]);
            $type_params = array_values($type_params);
        }

        if ($this instanceof TArray &&
            count($type_params) === 1 &&
            $type_params[0]->isMixed()
        ) {
            //when the value of an array is mixed, no need for namespaced phpdoc
            return 'array';
        }

        $extra_types = '';

        if ($this instanceof TNamedObject && $this->extra_types) {
            $extra_types = '&' . implode(
                '&',
                array_map(
                    static fn(Atomic $extra_type): string =>
                        $extra_type->toNamespacedString($namespace, $aliased_classes, $this_class, false),
                    $this->extra_types,
                ),
            );
        }

        return $base_value
            . self::formatTypeParams(
                $type_params,
                $purity_args,
                static fn(Union $type_param): string =>
                    $type_param->toNamespacedString($namespace, $aliased_classes, $this_class, false),
                $this instanceof TGenericObject ? $this : null,
            )
            . $extra_types;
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


        $input_object_type_params = [];
        $input_star_offsets = [];
        $input_offsets = [];

        $container_type_params_covariant = [];
        $container_type_params_contravariant = null;

        if ($input_type instanceof TGenericObject
            && ($this instanceof TGenericObject || $this instanceof TIterable)
        ) {
            $input_object_type_params = TemplateStandinTypeReplacer::getMappedGenericTypeParams(
                $codebase,
                $input_type,
                $this,
                $container_type_params_covariant,
                $input_star_offsets,
                $container_type_params_contravariant,
                input_offsets: $input_offsets,
            );
        }

        $type_params = $this->type_params;

        foreach ($type_params as $offset => $type_param) {
            $input_type_param = null;

            if (($input_type instanceof TIterable
                    || $input_type instanceof TArray)
                &&
                    isset($input_type->type_params[$offset])
            ) {
                $input_type_param = $input_type->type_params[$offset];
            } elseif ($input_type instanceof TKeyedArray) {
                if ($offset === 0) {
                    $input_type_param = $input_type->getGenericKeyType();
                } else {
                    $input_type_param = $input_type->getGenericValueType();
                }
            } elseif ($input_type instanceof TNamedObject
                && isset($input_object_type_params[$offset])
            ) {
                $input_type_param = $input_object_type_params[$offset];
            }

            if ($input_type_param && $offset === 0 && $this instanceof TArray) {
                $input_type_param = ArrayAnalyzer::getReadKeyType($input_type_param);
            }

            // a contravariant argument holds the types it fits: the input bounds the template from above, as a
            // callable's parameter does
            $contravariant = isset($container_type_params_contravariant[$offset]);

            // a `*` is no type of its own for an invariant (or contravariant) argument to bind a template to, only one
            // bounded by the bound it holds, which a covariant argument reads; a `*` of the container takes no binding.
            // A `covariant X` input is read as `X`, and a `contravariant X` one bounds a contravariant argument
            $input_projection = $input_star_offsets[$offset] ?? null;
            $invariant_star_input = $input_projection !== null
                && ($contravariant
                    ? $input_projection !== TypeArgumentProjection::Contravariant
                    : !($container_type_params_covariant[$offset] ?? true)
                        || $input_projection === TypeArgumentProjection::Contravariant);
            $star_container_param = $this instanceof TGenericObject
                && $this->getProjection($offset) === TypeArgumentProjection::Star;

            // a `covariant X` input for an invariant argument holds a type within `X`, which bounds the template from
            // above
            $covariant_input_bound = $invariant_star_input
                && !$star_container_param
                && !$contravariant
                && $input_projection === TypeArgumentProjection::Covariant;

            if (($invariant_star_input && !$covariant_input_bound) || $star_container_param) {
                $input_type_param = null;
            }

            // the object also is one of any wider argument, so what it holds binds the template as a value does
            $inferred_input = $input_type instanceof TGenericObject
                && isset($input_offsets[$offset])
                && $input_type->getProjection($input_offsets[$offset]) === TypeArgumentProjection::Inferred;

            $type_params[$offset] = TemplateStandinTypeReplacer::replace(
                $type_param,
                $template_result,
                $codebase,
                $statements_analyzer,
                $input_type_param,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                $covariant_input_bound || ($contravariant ? !$add_lower_bound : $add_lower_bound),
                !$contravariant
                    && !$covariant_input_bound
                    && !$inferred_input
                    && !($container_type_params_covariant[$offset] ?? true)
                    && $this instanceof TGenericObject
                    ? $this->value
                    : null,
                $depth + 1,
            );
        }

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
