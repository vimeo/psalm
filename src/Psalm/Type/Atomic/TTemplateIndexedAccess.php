<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function implode;
use function sort;
use function strlen;

/**
 * Represents `T[offset]`: what a template bound to an array gives at the offset
 *
 * @psalm-immutable
 * @api
 */
final class TTemplateIndexedAccess extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param ?Union $as the array template or its bound, as in `value-of<T>`, which holds every `T[offset]`
     */
    public function __construct(
        public string $array_param_name,
        public Union $offset,
        public string $defining_class,
        bool $from_docblock = false,
        public ?Union $as = null,
    ) {
        parent::__construct($from_docblock);
    }

    /**
     * `value-of<T>`, which holds what `T[offset]` is, when the bound of `T` is known
     */
    public function getValueOf(): ?TTemplateValueOf
    {
        return $this->as === null
            ? null
            : new TTemplateValueOf($this->array_param_name, $this->defining_class, $this->as, $this->from_docblock);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['offset'];
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        $offset_keys = [];

        // the exact id tells refinements and the scopes of templates apart, and only the key holds a long literal
        // whole; the length keeps a literal that looks like a list of them apart from it
        foreach ($this->offset->getAtomicTypes() as $atomic_type) {
            $offset_key = $atomic_type instanceof TLiteralString ? $atomic_type->getKey() : $atomic_type->getId();
            $offset_keys[] = strlen($offset_key) . ':' . $offset_key;
        }

        sort($offset_keys);

        // as for a template, the scope tells templates of the same name apart
        return $this->array_param_name . ':' . $this->defining_class . '[' . implode(',', $offset_keys) . ']';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return $this->array_param_name . '[' . $this->printOffset($exact) . ']';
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
        $offset = $this->printOffset(true, $namespace, $aliased_classes, $this_class);

        return $this->array_param_name . '[' . $offset . ']';
    }

    /**
     * The offset as a docblock type, which reads back as it was written: a template by its name and a literal string
     * whole (so that ids differing by a literal differ), one atomic type at a time as a union prints many literals
     * as their type
     *
     * @param array<lowercase-string, string>|null $aliased_classes
     */
    private function printOffset(
        bool $exact,
        ?string $namespace = null,
        ?array $aliased_classes = null,
        ?string $this_class = null,
    ): string {
        $parts = [];

        foreach ($this->offset->getAtomicTypes() as $atomic_type) {
            $template_collector = new TemplateTypeCollector(true);
            $template_collector->traverse($atomic_type);

            $parts[] = match (true) {
                $atomic_type instanceof TTemplateParam => $atomic_type->param_name,
                $template_collector->getTemplateTypes() !== [],
                $exact && ($aliased_classes !== null || $atomic_type instanceof TLiteralString)
                    => $atomic_type->toNamespacedString($namespace, $aliased_classes ?? [], $this_class, false),
                default => $atomic_type->getId($exact),
            };
        }

        sort($parts);

        return implode('|', $parts);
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
        return null;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return false;
    }
}
