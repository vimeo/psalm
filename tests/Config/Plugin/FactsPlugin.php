<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin;

use Override;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\PluginInputs;
use Psalm\Plugin\PluginInputsInterface;
use Psalm\PluginRegistrationSocket;
use SimpleXMLElement;

use function file_get_contents;
use function glob;
use function str_contains;

/**
 * Deprecates the classes that the files `facts/*.txt` of the project name, while Psalm scans them. The files it says it
 * reads are the `<input>` elements of its config. Its key is the contents of the file in the `<key>` element.
 */
final class FactsPlugin implements PluginEntryPointInterface, PluginInputsInterface, AfterClassLikeVisitInterface
{
    public const DECLARATION = '<pluginClass class="' . self::class . '"><input>facts/*.txt</input></pluginClass>';

    #[Override]
    public function __invoke(PluginRegistrationSocket $registration, ?SimpleXMLElement $config = null): void
    {
        $registration->registerHooksFromClass(self::class);
    }

    #[Override]
    public function getInputs(?SimpleXMLElement $config = null): PluginInputs
    {
        $files = [];
        foreach ($config->input ?? [] as $input) {
            $files[] = (string) $input;
        }

        $key = (string) ($config->key ?? '');

        return PluginInputs::only($files, $key === '' ? '' : (string) file_get_contents($key));
    }

    #[Override]
    public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
    {
        $storage = $event->getStorage();
        $files = glob('facts/*.txt');
        foreach ($files === false ? [] : $files as $file) {
            if (str_contains((string) file_get_contents($file), $storage->name)) {
                $storage->deprecated = true;
            }
        }
    }
}
