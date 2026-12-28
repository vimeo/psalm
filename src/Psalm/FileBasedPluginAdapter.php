<?php

declare(strict_types=1);

namespace Psalm;

use Override;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\ErrorHandler;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;
use SimpleXMLElement;
use UnexpectedValueException;

use function assert;
use function class_exists;
use function count;
use function reset;
use function str_replace;

use const DIRECTORY_SEPARATOR;

/** @internal */
final readonly class FileBasedPluginAdapter implements PluginEntryPointInterface
{
    private string $path;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        string $path,
        private Config $config,
        private Codebase $codebase,
    ) {
        if (!$path) {
            throw new UnexpectedValueException('$path cannot be empty');
        }

        $this->path = $path;
    }

    #[Override]
    public function __invoke(RegistrationInterface $registration, ?SimpleXMLElement $config = null): void
    {
        $fq_class_name = $this->getPluginClassForPath($this->path);

        ErrorHandler::runProjectCode(
            'loading the plugin file ' . $this->path,
            /** @psalm-suppress UnresolvableInclude */
            fn(): mixed => require_once($this->path),
        );

        assert(class_exists($fq_class_name));

        $registration->registerHooksFromClass($fq_class_name);
        $this->config->file_plugin_classes[$this->path] = $fq_class_name;
    }

    private function getPluginClassForPath(string $path): string
    {
        $codebase = $this->codebase;

        $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);

        $file_storage = $codebase->createFileStorageForPath($path);
        $file_to_scan = new FileScanner($path, $this->config->shortenFileName($path), true);
        $file_to_scan->scan(
            $codebase,
            $file_storage,
        );

        $declared_classes = ClassLikeAnalyzer::getClassesForFile($codebase, $path);

        assert(count($declared_classes) > 0, 'FileBasedPlugin contains a class');

        return reset($declared_classes);
    }
}
