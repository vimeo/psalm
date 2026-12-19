<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function array_values;
use function count;
use function preg_quote;
use function preg_replace;
use function str_contains;
use function stripos;
use function strtolower;

/**
 * Denotes the `class-string` type, used to describe a string representing a valid PHP class.
 * The parent type from which the classes descend may or may not be specified in the constructor.
 *
 * @psalm-immutable
 * @api
 */
class TClassString extends TString
{
    public function __construct(
        public string $as = 'object',
        public ?TNamedObject $as_type = null,
        public bool $is_loaded = false,
        public bool $is_interface = false,
        public bool $is_enum = false,
        bool $from_docblock = false,
    ) {
        parent::__construct($from_docblock);
        $this->as_type = self::withoutEnumCase($as_type);
    }

    /**
     * The class of an enum case is the enum, which is what a class-string of the case stands for
     *
     * @psalm-pure
     */
    private static function withoutEnumCase(?TNamedObject $as_type): ?TNamedObject
    {
        return $as_type instanceof TEnumCase ? new TNamedObject($as_type->value) : $as_type;
    }

    /**
     * @return static
     */
    public function setAs(string $as, ?TNamedObject $as_type): self
    {
        $as_type = self::withoutEnumCase($as_type);
        if ($this->as === $as && $this->as_type === $as_type) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->as = $as;
        $cloned->as_type = $as_type;
        return $cloned;
    }

    /**
     * @return static
     */
    public function setKind(bool $is_interface, bool $is_enum): self
    {
        if ($this->is_interface === $is_interface && $this->is_enum === $is_enum) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->is_interface = $is_interface;
        $cloned->is_enum = $is_enum;
        return $cloned;
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        if ($this->is_interface) {
            $key = 'interface-string';
        } elseif ($this->is_enum) {
            $key = 'enum-string';
        } else {
            $key = 'class-string';
        }

        return $key . ($this->as === 'object' ? '' : '<' . $this->as_type . '>');
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        if ($this->is_interface) {
            $key = 'interface-string';
        } elseif ($this->is_enum) {
            $key = 'enum-string';
        } else {
            $key = 'class-string';
        }

        return ($this->is_loaded ? 'loaded-' : '') . $key . ($this->as === 'object' ? '' : '<' . $this->as_type . '>');
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getAssertionString(): string
    {
        return 'class-string';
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
        return 'string';
    }

    /**
     * @param array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        if ($this->is_interface) {
            $key = 'interface-string';
        } elseif ($this->is_enum) {
            $key = 'enum-string';
        } else {
            $key = 'class-string';
        }

        if ($this->as === 'object') {
            return $key;
        }

        if ($this->as_type !== null) {
            return $key . '<' . $this->as_type->toNamespacedString(
                $namespace,
                $aliased_classes,
                $this_class,
                $use_phpdoc_format,
            ) . '>';
        }

        if ($namespace && stripos($this->as, $namespace . '\\') === 0) {
            return $key . '<' . preg_replace(
                '/^' . preg_quote($namespace . '\\') . '/i',
                '',
                $this->as,
            ) . '>';
        }

        if (!$namespace && !str_contains($this->as, '\\')) {
            return $key . '<' . $this->as . '>';
        }

        if (isset($aliased_classes[strtolower($this->as)])) {
            return $key . '<' . $aliased_classes[strtolower($this->as)] . '>';
        }

        return $key . '<\\' . $this->as . '>';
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
    protected function getChildNodeKeys(): array
    {
        return $this->as_type ? ['as_type'] : [];
    }

    /**
     * @return static
     */
    #[Override]
    public function replaceTemplateTypesWithArgTypes(
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): self {
        if (!$this->as_type) {
            return $this;
        }

        $as_type = $this->as_type->replaceTemplateTypesWithArgTypes($template_result, $codebase);

        if ($as_type === $this->as_type) {
            return $this;
        }

        $cloned = clone $this;
        $cloned->as_type = $as_type;
        return $cloned;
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
        if (!$this->as_type) {
            return $this;
        }

        if ($input_type instanceof TLiteralClassString) {
            $input_object_type = new TNamedObject($input_type->value);
        } elseif ($input_type instanceof TClassString && $input_type->as_type) {
            $input_object_type = $input_type->as_type;
        } else {
            $input_object_type = new TObject();
        }

        $as_type = TemplateStandinTypeReplacer::replace(
            new Union([$this->as_type]),
            $template_result,
            $codebase,
            $statements_analyzer,
            new Union([$input_object_type]),
            $input_arg_offset,
            $calling_class,
            $calling_function,
            $replace,
            $add_lower_bound,
            null,
            $depth,
        );

        $as_type_types = array_values($as_type->getAtomicTypes());

        $as_type = count($as_type_types) === 1
            && $as_type_types[0] instanceof TNamedObject
            ? $as_type_types[0]
            : null;

        if ($this->as_type === $as_type) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->as_type = $as_type;
        if (!$cloned->as_type) {
            $cloned->as = 'object';
        }
        return $cloned;
    }
}
