<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function implode;

/**
 * Represents `T[offset]`: what a template bound to an array gives at the offset
 *
 * @psalm-immutable
 * @api
 */
final class TTemplateIndexedAccess extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;
    public function __construct(
        public string $array_param_name,
        public Union $offset,
        public string $defining_class,
        bool $from_docblock = false,
        /**
         * What the bound of the array template gives at the offset, when known: the type is contained by what
         * contains it
         */
        public ?Union $as = null,
    ) {
        parent::__construct($from_docblock);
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
        return $this->array_param_name . '[' . $this->printOffset(true) . ']';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return $this->array_param_name . '[' . $this->printOffset($exact) . ']';
    }

    /**
     * The offset as a docblock type, which reads back as it was written: a template by its name
     */
    private function printOffset(bool $exact): string
    {
        $parts = [];

        foreach ($this->offset->getAtomicTypes() as $atomic_type) {
            $template_collector = new TemplateTypeCollector(true);
            $template_collector->traverse($atomic_type);

            $parts[] = match (true) {
                $atomic_type instanceof TTemplateParam => $atomic_type->param_name,
                $template_collector->getTemplateTypes() !== []
                    => $atomic_type->toNamespacedString(null, [], null, false),
                default => $atomic_type->getId($exact),
            };
        }

        return implode('|', $parts);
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
        return $this->array_param_name . '['
            . $this->offset->toNamespacedString($namespace, $aliased_classes, $this_class, false) . ']';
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
