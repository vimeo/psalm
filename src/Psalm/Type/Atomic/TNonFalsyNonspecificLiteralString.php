<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;

/**
 * Denotes a non-falsy `literal-string`, written `literal-string&non-falsy-string`
 *
 * @psalm-immutable
 * @api
 */
final class TNonFalsyNonspecificLiteralString extends TNonEmptyNonspecificLiteralString
{
    /**
     * @psalm-pure
     */
    #[Override]
    public function getId(bool $exact = true): string
    {
        if (!$exact) {
            return 'string';
        }

        return 'literal-string&non-falsy-string';
    }
}
