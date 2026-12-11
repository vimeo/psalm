<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\TypeMismatch;

/**
 * The lines that name the parts of a value that do not fit the expected type, to append to the message of an issue
 *
 * @internal
 * @psalm-immutable
 */
final class MismatchExplanation
{
    public function __construct(
        /** Each line after a line break and two spaces, or '' */
        public readonly string $lines = '',
        /**
         * The type of the value without its entries (`array{…}`), when the value is one array shape and the lines name
         * each key that does not fit it: the one-line form of the message can leave its entries out
         */
        public readonly ?string $value_type_outline = null,
    ) {
    }
}
