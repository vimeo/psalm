<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic;

use function array_key_last;
use function implode;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * Denotes an object type where the type of the object is known e.g. `Exception`, `Throwable`, `Foo\Bar`
 *
 * @psalm-immutable
 * @api
 */
class TNamedObject extends Atomic
{
    use HasIntersectionTrait;

    public string $value;

    /**
     * Whether a late static type is bound already, so that the object a method is called on doesn't bind it
     * again: `X&static` of a signature is unbound until a call binds it, the one constructed for the analysed code
     * (`$this`, `static::class`, `new static`) is bound from the start
     */
    public bool $is_static_resolved = false;

    /**
     * The constant a name written in a docblock is if no class has it, when the file imports it with `use const`
     */
    public ?string $imported_constant = null;

    /**
     * The type (`bool`, `int`, `float`, `int|float` or `callable`) a name like `Boolean`, `number` or `callback`
     * written in a docblock is if no class has it, unless the file imports the name
     */
    public ?string $scalar = null;

    /**
     * Whether the object comes from narrowing a value of any type (`isset($mixed['a']['b'])`, `$mixed instanceof I`):
     * it may be of any class, unlike an object whose type is declared
     */
    public bool $from_mixed = false;

    /**
     * Whether the object is only what a value of any type may be, next to an array, once one of its offsets is checked
     * (`isset($mixed['a'])`): unlike `$mixed instanceof ArrayAccess`, no check says that it is an object
     */
    public bool $from_checked_offset = false;

    /**
     * @return static
     */
    public function setFromMixed(bool $from_mixed): self
    {
        if ($this->from_mixed === $from_mixed) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->from_mixed = $from_mixed;
        return $cloned;
    }

    /**
     * @return static
     */
    public function setFromCheckedOffset(bool $from_checked_offset): self
    {
        if ($this->from_checked_offset === $from_checked_offset) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->from_checked_offset = $from_checked_offset;
        return $cloned;
    }

    /**
     * The member and method that handle an offset read, for the DOM collections and ResourceBundle: PHP reads their
     * offsets, but they don't implement ArrayAccess.
     *
     * @return array{type: TNamedObject, method: 'item'|'getNamedItem'|'namedItem'|'get'}|null
     * @internal
     * @psalm-mutation-free
     */
    final public function getNativeOffsetAccessor(bool $by_name = false): ?array
    {
        $method = match (strtolower($this->value)) {
            'domnodelist', 'dom\\nodelist' => 'item',
            'domnamednodemap', 'dom\\namednodemap', 'dom\\dtdnamednodemap' => $by_name ? 'getNamedItem' : 'item',
            'dom\\htmlcollection' => $by_name ? 'namedItem' : 'item',
            'resourcebundle' => 'get',
            default => null,
        };

        if ($method !== null) {
            return ['type' => $this, 'method' => $method];
        }

        foreach ($this->extra_types as $extra_type) {
            if ($extra_type instanceof self
                && ($accessor = $extra_type->getNativeOffsetAccessor($by_name)) !== null
            ) {
                return $accessor;
            }
        }

        return null;
    }

    /**
     * @param string $value the name of the object
     * @param bool $is_static a late static type of the analysed code, bound from the start: build the one of a
     *                        signature with setIsStatic(true, false)
     * @param array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $extra_types
     */
    public function __construct(
        string $value,
        public bool $is_static = false,
        /**
         * Whether or not this type can represent a child of the class named in $value
         */
        public bool $definite_class = false,
        array $extra_types = [],
        bool $from_docblock = false,
    ) {
        if (str_starts_with($value, '\\')) {
            $value = substr($value, 1);
        }

        $this->value = $value;
        $this->is_static_resolved = $is_static;
        $this->extra_types = $extra_types;
        parent::__construct($from_docblock);
    }

    /**
     * @return static
     */
    public function setIsStatic(bool $is_static, ?bool $is_static_resolved = null): self
    {
        $is_static_resolved ??= $this->is_static_resolved;
        if ($this->is_static === $is_static && $this->is_static_resolved === $is_static_resolved) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->is_static = $is_static;
        $cloned->is_static_resolved = $is_static_resolved;
        return $cloned;
    }

    /**
     * @return static
     */
    public function setValue(string $value): self
    {
        if (str_starts_with($value, '\\')) {
            $value = substr($value, 1);
        }
        if ($value === $this->value) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->value = $value;
        return $cloned;
    }
    /**
     * @return static
     */
    public function setValueIsStatic(string $value, bool $is_static, ?bool $is_static_resolved = null): self
    {
        $is_static_resolved ??= $this->is_static_resolved;
        if (str_starts_with($value, '\\')) {
            $value = substr($value, 1);
        }
        if ($value === $this->value
            && $this->is_static === $is_static
            && $this->is_static_resolved === $is_static_resolved
        ) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->value = $value;
        $cloned->is_static = $is_static;
        $cloned->is_static_resolved = $is_static_resolved;
        return $cloned;
    }

    #[Override]
    public function equals(Atomic $other_type, bool $ensure_source_equality): bool
    {
        return $other_type::class === static::class
            && $this->value === $other_type->value
            && $this->is_static === $other_type->is_static
            && $this->intersectionTypesEqual($other_type->extra_types, $ensure_source_equality);
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        if ($include_extra && $this->extra_types) {
            return $this->value . '&' . $this->getIntersectionTypesKey();
        }

        return $this->value;
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return $this->value . ($this->is_static && $exact ? '&static' : '') . $this->getIntersectionTypesId($exact);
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
            . $this->getNamespacedIntersectionTypes($namespace, $aliased_classes, $this_class, $use_phpdoc_format);
    }

    /**
     * The name of the class without its type arguments and the types it is intersected with
     *
     * @param  array<lowercase-string, string> $aliased_classes
     */
    protected function getNamespacedClassName(?string $namespace, array $aliased_classes, ?string $this_class): string
    {
        return $this->value === 'static'
            ? 'static'
            : Type::getStringFromFQCLN(
                $this->value,
                $namespace,
                $aliased_classes,
                $this_class,
                true,
                $this->is_static,
            );
    }

    /**
     * @param  array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toPhpString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        int $analysis_php_version_id,
    ): ?string {
        if ($this->value === 'static') {
            return $analysis_php_version_id >= 8_00_00 ? 'static' : null;
        }

        if ($this->is_static && $this->value === $this_class) {
            return $analysis_php_version_id >= 8_00_00 ? 'static' : 'self';
        }

        return $this->addNativeIntersectionTypes(
            Type::getStringFromFQCLN($this->value, $namespace, $aliased_classes, $this_class, true),
            $namespace,
            $aliased_classes,
            $this_class,
            $analysis_php_version_id,
        );
    }

    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return (($this->value !== 'static' && $this->is_static === false) || $analysis_php_version_id >= 8_00_00)
            && $this->canExpressIntersectionTypesInPhp($analysis_php_version_id);
    }

    /**
     * Intersects $native, the native type of the class, with the classes of the intersection. A type of the
     * intersection that can't be part of a native intersection is left out, which leaves a wider type. Before
     * PHP 8.1, the last class of the intersection is declared alone.
     *
     * @param  array<lowercase-string, string> $aliased_classes
     */
    protected function addNativeIntersectionTypes(
        string $native,
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        int $analysis_php_version_id,
    ): string {
        if (!$this->extra_types) {
            return $native;
        }

        $natives = [strtolower($native) => $native];

        foreach ($this->extra_types as $extra_type) {
            if (!$extra_type instanceof TNamedObject) {
                continue;
            }

            $extra_native = $extra_type->toPhpString(
                $namespace,
                $aliased_classes,
                $this_class,
                $analysis_php_version_id,
            );

            if ($extra_native !== null && $extra_native !== 'static') {
                $natives[strtolower($extra_native)] ??= $extra_native;
            }
        }

        if ($analysis_php_version_id < 8_01_00) {
            return $natives[array_key_last($natives)];
        }

        return implode('&', $natives);
    }

    /**
     * Whether the native type expresses every type of the intersection: they're all classes from PHP 8.1
     */
    protected function canExpressIntersectionTypesInPhp(int $analysis_php_version_id): bool
    {
        if (!$this->extra_types) {
            return true;
        }

        if ($analysis_php_version_id < 8_01_00 || $this->value === 'static' || $this->is_static) {
            return false;
        }

        foreach ($this->extra_types as $extra_type) {
            if (!$extra_type instanceof TNamedObject
                || $extra_type->value === 'static'
                || $extra_type->is_static
                || !$extra_type->canBeFullyExpressedInPhp($analysis_php_version_id)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return static
     */
    #[Override]
    public function replaceTemplateTypesWithArgTypes(
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): self {
        $intersection = $this->replaceIntersectionTemplateTypesWithArgTypes($template_result, $codebase);
        if ($intersection === null) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->extra_types = $intersection;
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
        if ($intersection) {
            $cloned = clone $this;
            $cloned->extra_types = $intersection;
            return $cloned;
        }
        return $this;
    }
    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['extra_types'];
    }

    /**
     * @param array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties> $extra_types
     * @psalm-pure
     */
    public static function createFromName(
        string $value,
        bool $is_static = false,
        bool $definite_class = false,
        array $extra_types = [],
        bool $from_docblock = false,
    ): TNamedObject {
        if ($value === 'Closure') {
            return new TClosure(null, null, Capabilities::ALL, [], $extra_types, $from_docblock);
        }

        return new TNamedObject($value, $is_static, $definite_class, $extra_types, $from_docblock);
    }
}
