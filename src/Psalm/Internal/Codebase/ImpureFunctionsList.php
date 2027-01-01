<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Storage\Capabilities;

use function dirname;
use function strtolower;

/**
 * The capabilities of the builtin functions with side effects (dictionaries/ImpureFunctionsList.php).
 *
 * @internal
 * @psalm-capabilities read-globals|write-globals
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class ImpureFunctionsList
{
    /** @var null|array<string, CapabilitySet> */
    private static ?array $capabilities = null;

    /**
     * @psalm-assert !null self::$capabilities
     * @psalm-capabilities read-globals|write-globals
     */
    private static function load(): void
    {
        if (self::$capabilities !== null) {
            return;
        }

        /** @var array<string, CapabilitySet> */
        self::$capabilities = require(dirname(__DIR__, 4) . '/dictionaries/ImpureFunctionsList.php');
    }

    /**
     * The capabilities a builtin function requires: none for a function that is not listed.
     *
     * @return CapabilitySet
     * @psalm-capabilities read-globals|write-globals
     */
    public static function getCapabilities(string $function_id): int
    {
        self::load();

        return self::$capabilities[strtolower($function_id)] ?? Capabilities::NONE;
    }
}
