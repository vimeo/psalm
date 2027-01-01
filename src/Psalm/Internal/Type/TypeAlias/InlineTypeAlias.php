<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\TypeAlias;

use Psalm\Internal\Type\TypeAlias;
use Psalm\Storage\ImmutableNonCloneableTrait;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

/**
 * @internal
 * @psalm-immutable
 */
final class InlineTypeAlias implements TypeAlias
{
    use ImmutableNonCloneableTrait;
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param list<array{0: string, 1: int, 2?: string, 3?: string, 4?: string}> $replacement_tokens
     * @param array<string, list<array{0: string, 1: int, 2?: string, 3?: string, 4?: string}>> $template_params the
     *     templates of `@psalm-type Name<T of bound> = ...`, with the tokens of their bounds (none for `mixed`)
     * @param bool $is_refused whether it was refused, or uses a refused alias: any other declaration replaces it
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly array $replacement_tokens,
        public readonly bool $is_recursive = false,
        public readonly array $template_params = [],
        public readonly bool $is_refused = false,
    ) {
    }
}
