<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use Amp\Cancellation;

/**
 * The tools that need the project
 *
 * @internal
 * @psalm-mutable
 */
interface Tools
{
    /**
     * @param 'psalm_check'|'psalm_inspect'|'psalm_references' $name
     * @param array<array-key, mixed> $arguments
     * @throws ToolError
     */
    public function call(string $name, array $arguments, Cancellation $cancellation): string;

    public function close(): void;
}
