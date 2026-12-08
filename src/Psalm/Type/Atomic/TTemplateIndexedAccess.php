<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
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
        return $this->array_param_name . '[' . $this->printOffset(true, $include_extra) . ']';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return $this->array_param_name . '[' . $this->printOffset(false, $exact) . ']';
    }

    /**
     * A template reads by its name, so that the type reads back as it was written
     */
    private function printOffset(bool $as_key, bool $flag): string
    {
        $parts = [];

        foreach ($this->offset->getAtomicTypes() as $atomic_type) {
            $parts[] = $atomic_type instanceof TTemplateParam
                ? $atomic_type->param_name
                : ($as_key ? $atomic_type->getKey($flag) : $atomic_type->getId($flag));
        }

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
