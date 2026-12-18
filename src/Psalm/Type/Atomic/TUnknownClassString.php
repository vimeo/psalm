<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;

/**
 * Denotes the `class-string` type, used to describe a string representing a valid PHP class.
 * The parent type from which the classes descend may or may not be specified in the constructor.
 *
 * @psalm-immutable
 * @api
 */
final class TUnknownClassString extends TClassString
{
    public function __construct(
        public ?TObject $as_unknown_type,
        bool $is_loaded = false,
        bool $from_docblock = false,
        bool $is_interface = false,
        bool $is_enum = false,
    ) {
        parent::__construct(
            'object',
            null,
            $is_loaded,
            $is_interface,
            $is_enum,
            $from_docblock,
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['as_unknown_type'];
    }
}
