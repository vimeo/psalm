<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin;

use Override;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\PluginFileReads;
use Psalm\Plugin\PluginFileReadsInterface;
use Psalm\PluginRegistrationSocket;
use Psalm\Storage\ClassLikeStorage;
use SimpleXMLElement;

use function file_get_contents;
use function glob;
use function str_contains;

/**
 * Deprecates the classes that the files `facts/*.txt` of the project name, while Psalm scans them. The files it says it
 * reads are the `<input>` elements of its config.
 */
final class FactsPlugin implements PluginEntryPointInterface, PluginFileReadsInterface, AfterClassLikeVisitInterface
{
    public const DECLARATION = '<pluginClass class="' . self::class . '"><input>facts/*.txt</input></pluginClass>';

    #[Override]
    public function __invoke(PluginRegistrationSocket $registration, ?SimpleXMLElement $config = null): void
    {
        $registration->registerHooksFromClass(self::class);
    }

    #[Override]
    public function getFileReads(?SimpleXMLElement $config = null): PluginFileReads
    {
        $files = [];
        foreach ($config->input ?? [] as $input) {
            $files[] = (string) $input;
        }

        return PluginFileReads::only($files);
    }

    #[Override]
    public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
    {
        $storage = $event->getStorage();
        $files = glob('facts/*.txt');
        foreach ($files === false ? [] : $files as $file) {
            if (str_contains((string) file_get_contents($file), $storage->name)) {
                $storage->setFlag(ClassLikeStorage::DEPRECATED, true);
            }
        }
    }
}
