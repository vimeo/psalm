<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Closure;
use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function count;
use function implode;

/**
 * Denotes an object with specified member variables e.g. `object{foo:int, bar:string}`.
 *
 * @psalm-immutable
 * @api
 */
final class TObjectWithProperties extends TObject
{
    use HasIntersectionTrait;

    public bool $is_stringable_object_only = false;

    /**
     * Constructs a new instance of a generic type
     *
     * @param array<string|int, Union> $properties
     * @param array<lowercase-string, string> $methods
     * @param array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $extra_types
     * @param array<string|int, Union> $narrowed_from the declared type of each property that a condition narrowed
     * @param bool $is_sealed whether an object of a class that takes any property holds only these: one that a cast
     *                        (`(object) [...]`) created does, until a write Psalm doesn't see
     */
    public function __construct(
        public array $properties,
        public array $methods = [],
        array $extra_types = [],
        bool $from_docblock = false,
        public array $narrowed_from = [],
        public bool $is_sealed = false,
    ) {
        $this->extra_types = $extra_types;

        $this->is_stringable_object_only = self::isStringableOnly($properties, $methods);

        parent::__construct($from_docblock);
    }

    /**
     * @param array<string|int, Union> $properties
     * @param array<lowercase-string, string> $methods
     * @psalm-pure
     */
    private static function isStringableOnly(array $properties, array $methods): bool
    {
        return $properties === [] && $methods === ['__tostring' => 'string'];
    }

    #[Override]
    public function isCallableType(): bool
    {
        return $this->getCallableMember() !== null;
    }

    /** @internal */
    public function getIntersectionWithClassFirst(bool $allow_template = false): TNamedObject|TTemplateParam|null
    {
        $extra_types = $this->extra_types;

        foreach ($extra_types as $key => $extra_type) {
            if ($extra_type instanceof TNamedObject || ($allow_template && $extra_type instanceof TTemplateParam)) {
                unset($extra_types[$key]);
                $shape = $this->setIntersectionTypes([]);

                return $extra_type->setIntersectionTypes([
                    ...$extra_type->getIntersectionTypes(),
                    $shape->getKey() => $shape,
                    ...$extra_types,
                ]);
            }
        }

        return null;
    }

    /**
     * @param array<string|int, Union> $properties
     */
    public function setProperties(array $properties): self
    {
        if ($properties === $this->properties) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->properties = $properties;

        $cloned->is_stringable_object_only = self::isStringableOnly($cloned->properties, $cloned->methods);

        return $cloned;
    }

    public function setSealed(bool $is_sealed): self
    {
        if ($is_sealed === $this->is_sealed) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->is_sealed = $is_sealed;

        return $cloned;
    }

    /**
     * @param array<string|int, Union> $narrowed_from
     */
    public function setNarrowedFrom(array $narrowed_from): self
    {
        if ($narrowed_from === $this->narrowed_from) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->narrowed_from = $narrowed_from;

        return $cloned;
    }

    /**
     * @param array<lowercase-string, string> $methods
     */
    public function setMethods(array $methods): self
    {
        if ($methods === $this->methods) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->methods = $methods;

        $cloned->is_stringable_object_only = self::isStringableOnly($cloned->properties, $cloned->methods);

        return $cloned;
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        $extra_types = $this->getIntersectionTypesId($exact);

        $members = $this->formatProperties(static fn(Union $type): string => $type->getId($exact), false);

        foreach ($this->methods as $name => $_) {
            $members[] = $name . '()';
        }

        return 'object{' . implode(', ', $members) . '}' . $extra_types;
    }

    /**
     * @param Closure[read-props](Union): string $to_string
     * @return list<string>
     */
    private function formatProperties(Closure $to_string, bool $quote_names): array
    {
        $properties = [];

        foreach ($this->properties as $name => $type) {
            $properties[] = ($quote_names ? TKeyedArray::escapeAndQuote($name) : $name)
                . ($type->possibly_undefined ? '?' : '') . ':' . $to_string($type);
        }

        return $properties;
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
        if ($use_phpdoc_format) {
            return 'object';
        }

        $properties = $this->formatProperties(
            static fn(Union $type): string => $type->toNamespacedString(
                $namespace,
                $aliased_classes,
                $this_class,
                false,
            ),
            true,
        );

        // a docblock has no syntax for the methods of an object shape, so they are left out
        return 'object{' . implode(', ', $properties) . '}'
            . $this->getNamespacedIntersectionTypes($namespace, $aliased_classes, $this_class, false);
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

        if (count($this->properties) !== count($other_type->properties)) {
            return false;
        }

        if ($this->methods !== $other_type->methods
            || $this->is_sealed !== $other_type->is_sealed
            || !$this->intersectionTypesEqual($other_type->extra_types, $ensure_source_equality)
        ) {
            return false;
        }

        foreach ($this->properties as $property_name => $property_type) {
            if (!isset($other_type->properties[$property_name])) {
                return false;
            }

            if (!$property_type->equals($other_type->properties[$property_name], $ensure_source_equality, false)) {
                return false;
            }
        }

        return true;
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
        $properties = [];
        $input_properties = $input_type instanceof self ? $input_type->properties : [];

        foreach ($this->properties as $offset => $property) {
            $input_type_param = $input_properties[$offset] ?? null;

            $properties[$offset] = TemplateStandinTypeReplacer::replace(
                $property,
                $template_result,
                $codebase,
                $statements_analyzer,
                $input_type_param,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                $add_lower_bound,
                null,
                $depth,
            );
        }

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
        if ($properties === $this->properties && !$intersection) {
            return $this;
        }
        // the types a condition narrowed may name templates that are not replaced here
        return $this->setProperties($properties)
            ->setNarrowedFrom([])
            ->setIntersectionTypes($intersection ?? $this->extra_types);
    }

    #[Override]
    public function replaceTemplateTypesWithArgTypes(
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): static {
        $properties = $this->properties;
        foreach ($properties as $offset => $property) {
            $properties[$offset] = TemplateInferredTypeReplacer::replace(
                $property,
                $template_result,
                $codebase,
            );
        }
        $intersection = $this->replaceIntersectionTemplateTypesWithArgTypes(
            $template_result,
            $codebase,
        );
        if ($properties === $this->properties && $intersection === null) {
            return $this;
        }
        // the types a condition narrowed may name templates that are not replaced here
        return $this->setProperties($properties)
            ->setNarrowedFrom([])
            ->setIntersectionTypes($intersection ?? $this->extra_types);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['properties', 'extra_types'];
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
