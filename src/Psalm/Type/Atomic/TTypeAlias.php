<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function array_map;
use function implode;

/**
 * @psalm-immutable
 * @api
 */
final class TTypeAlias extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param list<Union> $type_params the type arguments of an alias with templates, `Name<int>`
     */
    public function __construct(
        public string $declaring_fq_classlike_name,
        public string $alias_name,
        public array $type_params = [],
    ) {
        parent::__construct(true);
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return $this->getId();
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return 'type-alias(' . $this->declaring_fq_classlike_name . '::' . $this->alias_name
            . ($this->type_params === []
                ? ''
                : '<' . implode(
                    ', ',
                    array_map(static fn(Union $type): string => $type->getId($exact), $this->type_params),
                ) . '>')
            . ')';
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['type_params'];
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

    /**
     * @psalm-pure
     */
    #[Override]
    public function getAssertionString(): string
    {
        return 'mixed';
    }
}
