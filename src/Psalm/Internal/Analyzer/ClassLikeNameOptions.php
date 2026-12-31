<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Psalm\Context;

/**
 * @internal
 * @psalm-immutable
 */
final class ClassLikeNameOptions
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public bool $inferred = false,
        public bool $allow_trait = false,
        public bool $allow_interface = true,
        public bool $allow_enum = true,
        public bool $from_docblock = false,
        public bool $from_attribute = false,
        /**
         * The branch the reference is analysed in, whose guards (see
         * Codebase::getGuardedPhpVersionId()) can make a newer native class available, if it is not the context
         * given to checkFullyQualifiedClassLikeName().
         */
        public ?Context $context = null,
        /**
         * Whether running the code needs the class, as `new`, a static call or fetch, `extends` and `implements` do,
         * unlike `::class`, `instanceof`, `catch` and type declarations
         */
        public bool $required_at_runtime = false,
        /**
         * Whether it is the class of a value: the class exists where there is one
         */
        public bool $of_a_value = false,
    ) {
    }
}
