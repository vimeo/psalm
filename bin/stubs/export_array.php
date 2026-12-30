<?php

declare(strict_types=1);

namespace Psalm\Internal\Stubs;

use function is_array;
use function var_export;

// gen_base_callmap.php loads this file on every PHP version, from 7.0: keep PHP 7.0 syntax

/**
 * var_export() with the short array syntax
 *
 * @psalm-pure
 * @psalm-suppress MixedAssignment the values are of any type
 * @param array<array-key, mixed> $array
 */
function exportArray(array $array, string $indent = ''): string
{
    if ($array === []) {
        return '[]';
    }

    $result = "[\n";
    foreach ($array as $key => $value) {
        $result .= $indent . '  ' . var_export($key, true) . ' => '
            . (is_array($value) ? exportArray($value, $indent . '  ') : var_export($value, true)) . ",\n";
    }

    return $result . $indent . ']';
}
