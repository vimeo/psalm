<?php

declare(strict_types=1);

namespace Psalm;

use InvalidArgumentException;
use Override;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\ErrorHandler;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;
use SimpleXMLElement;
use UnexpectedValueException;

use function assert;
use function class_exists;
use function rtrim;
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
        $fq_class_name = self::getDeclaredClass($this->codebase, $this->path);

        if ($fq_class_name === null) {
            throw new InvalidArgumentException(
                'Plugins must have at least one class in the file - ' . $this->path . ' has 0',
            );
        }

        ErrorHandler::runProjectCode(
            'loading the plugin file ' . $this->path,
            /** @psalm-suppress UnresolvableInclude */
            fn(): mixed => require_once($this->path),
        );

        assert(class_exists($fq_class_name));

        $registration->registerHooksFromClass($fq_class_name);
        $this->config->file_plugin_classes[$this->path] = $fq_class_name;
    }

    /**
     * The first class-like the file of a plugin declares, and the class it extends. The file is parsed, not scanned: a
     * plugin runs in Psalm, so neither it nor the classes it uses are code Psalm analyzes, and they mustn't change what
     * it knows of that code (a define() call in one makes every global constant unknown).
     *
     * @param-out ?string $parent
     */
    public static function getDeclaredClass(Codebase $codebase, string $path, ?string &$parent = null): ?string
    {
        $parent = null;
        $stmts = StatementsProvider::parseStatements(
            $codebase->file_provider->getContents(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path)),
            $codebase->analysis_php_version_id,
        );

        foreach (FileScanner::getTopLevelStatements($stmts) as $namespace => $stmt) {
            foreach ((new NodeFinder())->findInstanceOf([$stmt], ClassLike::class) as $class_like) {
                if ($class_like->name !== null) {
                    if ($class_like instanceof Class_ && $class_like->extends !== null) {
                        $parent = ClassLikeAnalyzer::getFQCLNFromNameObject(
                            $class_like->extends,
                            new Aliases($namespace !== '' ? rtrim($namespace, '\\') : null),
                        );
                    }

                    return $namespace . $class_like->name->name;
                }
            }
        }

        return null;
    }
}
