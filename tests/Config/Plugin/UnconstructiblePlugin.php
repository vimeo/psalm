<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin;

use Psalm\Plugin\PluginInterface;

/**
 * Declares no inputs, and an abstract class cannot be constructed
 *
 * @psalm-pure
 */
abstract class UnconstructiblePlugin implements PluginInterface
{
}
