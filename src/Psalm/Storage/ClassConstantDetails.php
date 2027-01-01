<?php

declare(strict_types=1);

namespace Psalm\Storage;

use Psalm\Type\Union;

/**
 * The properties of a class constant that few of them fill
 *
 * @psalm-immutable
 * @api
 */
final class ClassConstantDetails
{
    use ImmutableNonCloneableTrait;
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param list<AttributeStorage> $attributes
     * @param array<int, string> $suppressed_issues
     * @psalm-mutation-free
     */
    public function __construct(
        public readonly array $attributes = [],
        public readonly array $suppressed_issues = [],
        /**
         * The `analysis_php_version_id` at which this constant became available (from its own
         * `@since` tag). Null unless explicitly versioned; the owning class's
         * {@see ClassLikeDetails::$since_php_version_id} applies otherwise.
         */
        public readonly ?int $since_php_version_id = null,
        /**
         * The type the constant declares natively (PHP 8.3)
         */
        public readonly ?Union $signature_type = null,
        /**
         * The taints of its value (`@psalm-taint-source`), such as a secret key hardcoded in the class
         */
        public readonly int $taint_source_types = 0,
        /**
         * The class constants its value is made of, as classes and names
         *
         * @var list<array{string, string}>
         */
        public readonly array $value_constants = [],
    ) {
    }
}
