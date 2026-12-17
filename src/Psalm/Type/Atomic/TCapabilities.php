<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Storage\Capabilities;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;

/**
 * A set of capabilities used as a type: the purity of a closure type (`Closure[pure](): void`),
 * the argument of a purity template (`Deferred[write-props]`) or the bound of one.
 *
 * `pure` (no capabilities) is a subtype of every other capability set, and `impure` is the top.
 *
 * @psalm-immutable
 * @api
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class TCapabilities extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param CapabilitySet $capabilities
     */
    public function __construct(
        public int $capabilities,
        bool $from_docblock = false,
        /**
         * Whether the set was written by the capabilities it excludes (`!write-globals`): a function-like declaring
         * it declares no capability, so it is no cache author ({@see Capabilities::forBody()})
         *
         * @internal
         */
        public bool $excluded = false,
    ) {
        parent::__construct($from_docblock);
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return Capabilities::toString($this->capabilities);
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return Capabilities::toString($this->capabilities);
    }

    /**
     * @param  array<lowercase-string, string> $aliased_classes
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

    /** @psalm-pure */
    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return false;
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
        return Capabilities::toString($this->capabilities);
    }
}
