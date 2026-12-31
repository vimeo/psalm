<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Init;

use Closure;
use Override;
use Psalm\Plugin\PluginInitInterface;
use SimpleXMLElement;

use function array_shift;

/**
 * Each call runs the next hook, as if each was a plugin of its own
 */
final class InitPlugin implements PluginInitInterface
{
    /** @var list<Closure(SimpleXMLElement, string): mixed> */
    public static array $hooks = [];

    #[Override]
    public function configureInit(SimpleXMLElement $psalmXml, string $projectDir): void
    {
        $hook = array_shift(self::$hooks);
        if ($hook !== null) {
            $hook($psalmXml, $projectDir);
        }
    }
}
