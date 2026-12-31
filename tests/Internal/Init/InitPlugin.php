<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Init;

use Closure;
use Override;
use Psalm\Plugin\InitConfig;
use Psalm\Plugin\PluginInitConfigInterface;
use SimpleXMLElement;

use function array_shift;

/**
 * Each call runs the next hook, as if each was a plugin of its own
 */
final class InitPlugin implements PluginInitConfigInterface
{
    /** @var list<Closure(SimpleXMLElement, string): mixed> */
    public static array $hooks = [];

    #[Override]
    public function configureInit(InitConfig $init): void
    {
        $hook = array_shift(self::$hooks);
        if ($hook !== null) {
            $hook($init->xml, $init->projectDir);
        }
    }
}
