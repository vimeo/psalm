<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Type\Atomic;

use function implode;

/**
 * Denotes an object that is also `callable` (i.e. it has `__invoke` defined).
 *
 * @psalm-immutable
 * @api
 */
final class TCallableObject extends TObject
{
    use HasIntersectionTrait;

    /**
     * @return true
     * @psalm-pure
     */
    #[Override]
    public function isCallableType(): bool
    {
        return true;
    }

    public function __construct(bool $from_docblock = false, public ?TCallable $callable = null)
    {
        parent::__construct($from_docblock);
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        $key = $this->callable === null
            ? 'callable-object'
            : $this->callable->getSignatureKey(self::getKeyword($this->callable->purity->getId()));
        if ($include_extra && $this->extra_types) {
            // parenthesised so that the intersection doesn't read as part of the return type
            $key = '(' . $key . ')&' . implode('&', $this->extra_types);
        }
        return $key;
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        // parenthesised so that the intersection doesn't read as part of the return type
        return $this->hasSignature() && $this->extra_types
            ? '(' . $this->getCallableId($exact) . ')' . $this->getIntersectionTypesId($exact)
            : $this->getCallableId($exact) . $this->getIntersectionTypesId($exact);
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
        $intersection_types = $this->getNamespacedIntersectionTypes(
            $namespace,
            $aliased_classes,
            $this_class,
            $use_phpdoc_format,
        );

        // the PHPDoc format has no signatures
        if ($use_phpdoc_format || $this->callable === null) {
            return 'callable-object' . $intersection_types;
        }

        $type_string = self::getKeyword(
            $this->callable->purity->toNamespacedString($namespace, $aliased_classes, $this_class, false),
        ) . $this->callable->toNamespacedSignature($namespace, $aliased_classes, $this_class);

        return $this->hasSignature() && $intersection_types
            ? '(' . $type_string . ')' . $intersection_types
            : $type_string . $intersection_types;
    }

    /**
     * Whether it has parameters, which a return type can follow
     *
     * @psalm-mutation-free
     */
    public function hasSignature(): bool
    {
        return $this->callable !== null && $this->callable->params !== null;
    }

    private function getCallableId(bool $exact = true): string
    {
        if ($this->callable === null) {
            return 'callable-object';
        }

        return self::getKeyword($this->callable->purity->getId($exact)) . $this->callable->getTemplatesId($exact)
            . $this->callable->getParamString()
            . $this->callable->getReturnTypeString();
    }

    /**
     * `callable-object[pure]`; an impure one is written `callable-object`
     *
     * @psalm-pure
     */
    private static function getKeyword(string $purity): string
    {
        return 'callable-object' . ($purity === 'impure' ? '' : '[' . $purity . ']');
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['callable', 'extra_types'];
    }

    #[Override]
    public function replaceTemplateTypesWithArgTypes(
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): self {
        return $this->withReplacedParts(
            $this->callable?->replaceTemplateTypesWithArgTypes($template_result, $codebase),
            $this->replaceIntersectionTemplateTypesWithArgTypes($template_result, $codebase),
        );
    }

    /**
     * The templates of the signature are inferred from the signature of what is passed: a callable, or the
     * `__invoke` of an object (see TemplateStandinTypeReplacer)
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
        return $this->withReplacedParts(
            $this->callable?->replaceTemplateTypesWithStandins(
                $template_result,
                $codebase,
                $statements_analyzer,
                $input_type instanceof self ? $input_type->callable : $input_type,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                $add_lower_bound,
                $depth,
            ),
            $this->replaceIntersectionTemplateTypesWithStandins(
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
            ),
        );
    }

    /**
     * @param array<
     *     string,
     *     TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject,
     * >|null $extra_types
     */
    private function withReplacedParts(?TCallable $callable, ?array $extra_types): self
    {
        if ($callable === $this->callable && $extra_types === null) {
            return $this;
        }

        $cloned = clone $this;
        $cloned->callable = $callable;
        $cloned->extra_types = $extra_types ?? $this->extra_types;

        return $cloned;
    }

    #[Override]
    public function equals(Atomic $other_type, bool $ensure_source_equality): bool
    {
        if (!$other_type instanceof self
            || ($this->callable === null) !== ($other_type->callable === null)
            || !$this->intersectionTypesEqual($other_type->extra_types, $ensure_source_equality)
        ) {
            return false;
        }

        return $this->callable === null
            || $other_type->callable === null
            || $this->callable->equals($other_type->callable, $ensure_source_equality);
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
        return $analysis_php_version_id >= 7_02_00 ? 'object' : null;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return false;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getAssertionString(): string
    {
        return 'object';
    }
}
