<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Storage\Capabilities;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function count;

/**
 * denotes the `iterable` type(which can also result from an `is_iterable` check).
 *
 * Its purity is what iterating over it may do, given in brackets: `iterable[pure]<int, string>` is
 * satisfied by arrays and by Traversable[pure]<int, string>. It is impure unless given.
 *
 * @psalm-immutable
 * @api
 */
final class TIterable extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;
    use HasIntersectionTrait;
    /**
     * @use GenericTrait<array{Union, Union}>
     */
    use GenericTrait;

    /**
     * @var array{Union, Union}
     */
    public array $type_params;

    public string $value = 'iterable';

    public bool $has_docblock_params = false;

    /**
     * What iterating over the value may do: a capability set ({@see TCapabilities}) or a purity
     * template.
     */
    public Union $purity;

    /**
     * @param list{0?: Union, 1?: Union} $type_params
     * @param array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $extra_types
     */
    public function __construct(
        array $type_params = [],
        array $extra_types = [],
        bool $from_docblock = false,
        ?Union $purity = null,
    ) {
        if (isset($type_params[0], $type_params[1])) {
            $this->has_docblock_params = true;
            $this->type_params = $type_params;
        } else {
            $this->type_params = [Type::getMixed(), Type::getMixed()];
        }
        $this->extra_types = $extra_types;
        $this->purity = $purity ?? Type::getImpure($from_docblock);
        parent::__construct($from_docblock);
    }

    /**
     * An `iterable` written without its key and value types
     *
     * @internal
     * @psalm-pure
     */
    public static function withoutTypeParams(bool $from_docblock): self
    {
        $iterable = new self();
        $iterable->type_params = [Type::getMixed(), new Union([TMixed::omitted($from_docblock)])];

        return $iterable;
    }

    /**
     * @return static
     */
    public function setPurity(Union $purity): self
    {
        if ($this->purity === $purity) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->purity = $purity;
        return $cloned;
    }

    /**
     * @return array{list<Union>, list<Union>}
     */
    public function getTypeParamsAndPurityArgs(): array
    {
        return [$this->type_params, $this->hasDefaultPurity() ? [] : [$this->purity]];
    }

    /**
     * Whether the purity is the default one, impure, which is not written.
     *
     * @psalm-mutation-free
     */
    public function hasDefaultPurity(): bool
    {
        foreach ($this->purity->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TCapabilities || $atomic->capabilities !== Capabilities::ALL) {
                return false;
            }
        }

        return true;
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        if ($include_extra && $this->extra_types) {
            // do nothing
        }

        return 'iterable';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getAssertionString(): string
    {
        return 'iterable';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        [$type_params, $purity_args] = $this->getTypeParamsAndPurityArgs();

        $extra_types = $this->getIntersectionTypesId($exact);

        return $this->value
            . self::formatTypeParams(
                $type_params,
                $purity_args,
                static fn(Union $type_param): string => $type_param->getId($exact),
            )
            . $extra_types;
    }

    /**
     * @param array<lowercase-string, string> $aliased_classes
     * @psalm-pure
     */
    #[Override]
    public function toPhpString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        int $analysis_php_version_id,
    ): ?string {
        return $analysis_php_version_id >= 7_01_00 ? 'iterable' : null;
    }

    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return $analysis_php_version_id >= 7_01_00
            && !$this->extra_types
            && $this->type_params[0]->isMixed()
            && $this->type_params[1]->isMixed()
            && $this->hasDefaultPurity();
    }

    #[Override]
    public function equals(Atomic $other_type, bool $ensure_source_equality): bool
    {
        if (!$other_type instanceof self) {
            return false;
        }

        if (count($this->type_params) !== count($other_type->type_params)) {
            return false;
        }

        foreach ($this->type_params as $i => $type_param) {
            if (!$type_param->equals($other_type->type_params[$i], $ensure_source_equality, false)) {
                return false;
            }
        }

        return $this->purity->equals($other_type->purity, $ensure_source_equality, false)
            && $this->intersectionTypesEqual($other_type->extra_types, $ensure_source_equality);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['type_params', 'extra_types', 'purity'];
    }

    /**
     * @return static
     */
    #[Override]
    public function replaceTemplateTypesWithArgTypes(TemplateResult $template_result, ?Codebase $codebase): self
    {
        $type_params = $this->replaceTypeParamsTemplateTypesWithArgTypes(
            $template_result,
            $codebase,
        );
        $intersection = $this->replaceIntersectionTemplateTypesWithArgTypes(
            $template_result,
            $codebase,
        );
        $purity = TemplateInferredTypeReplacer::replace(
            $this->purity,
            $template_result,
            $codebase,
        );
        return new static(
            $type_params ?? $this->type_params,
            $intersection ?? $this->extra_types,
            false,
            $purity,
        );
    }

    /**
     * @return static
     */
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
    ): self {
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
        // what iterating over the passed iterable may do binds the purity template, if any
        $purity = TemplateStandinTypeReplacer::replace(
            $this->purity,
            $template_result,
            $codebase,
            $statements_analyzer,
            $input_type !== null && $input_type->isIterable($codebase)
                ? $input_type->getIterable($codebase)->purity
                : null,
            $input_arg_offset,
            $calling_class,
            $calling_function,
            $replace,
            $add_lower_bound,
        );
        if (!$types && !$intersection && $purity === $this->purity) {
            return $this;
        }
        return new static(
            $types ?? $this->type_params,
            $intersection ?? $this->extra_types,
            false,
            $purity,
        );
    }
}
