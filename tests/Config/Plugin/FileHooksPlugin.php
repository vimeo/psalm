<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin;

use Override;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\PluginRegistrationSocket;
use RuntimeException;
use SimpleXMLElement;

use function class_exists;
use function file_exists;

/**
 * Registers the hooks of a class a test writes: `<pluginClass class="..."><hooks class="Hooks" file="/path"/></pluginClass>`.
 * `<plugin filename="...">` scans the 500 files its code leads to, which takes most of the time of a run on a few files.
 */
final class FileHooksPlugin implements PluginEntryPointInterface
{
    #[Override]
    public function __invoke(PluginRegistrationSocket $registration, ?SimpleXMLElement $config = null): void
    {
        $class = (string) ($config->hooks['class'] ?? '');
        $file = (string) ($config->hooks['file'] ?? '');

        if (!file_exists($file)) {
            throw new RuntimeException($file . ' does not exist');
        }

        require_once $file;

        if (!class_exists($class, false)) {
            throw new RuntimeException($class . ' is not in the file');
        }

        $registration->registerHooksFromClass($class);
    }

    /**
     * @psalm-pure
     */
    public static function getDeclaration(string $class, string $file): string
    {
        return '<pluginClass class="' . self::class . '"><hooks class="' . $class . '" file="' . $file . '"/></pluginClass>';
    }
}
