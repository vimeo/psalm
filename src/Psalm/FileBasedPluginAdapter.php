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
     * The class-like the file of a plugin declares, and the class it extends: the first one declared at the top level,
     * else the first one in a condition or a function. The file is parsed, not scanned, so loading a plugin doesn't add
     * its file and the classes it uses to the codebase (a define() call in one would make every global constant
     * unknown).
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

        $nested_class_like = null;
        $nested_namespace = '';

        foreach (FileScanner::getTopLevelStatements($stmts) as $namespace => $stmt) {
            if ($stmt instanceof ClassLike && $stmt->name !== null) {
                return self::getClassAndParent($stmt, $stmt->name->name, $namespace, $parent);
            }

            if ($nested_class_like === null) {
                foreach ((new NodeFinder())->findInstanceOf([$stmt], ClassLike::class) as $class_like) {
                    if ($class_like->name !== null) {
                        $nested_class_like = $class_like;
                        $nested_namespace = $namespace;
                        break;
                    }
                }
            }
        }

        return $nested_class_like !== null && $nested_class_like->name !== null
            ? self::getClassAndParent($nested_class_like, $nested_class_like->name->name, $nested_namespace, $parent)
            : null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     * @param-out ?string $parent
     */
    private static function getClassAndParent(
        ClassLike $class_like,
        string $name,
        string $namespace,
        ?string &$parent,
    ): string {
        $parent = $class_like instanceof Class_ && $class_like->extends !== null
            ? ClassLikeAnalyzer::getFQCLNFromNameObject(
                $class_like->extends,
                new Aliases($namespace !== '' ? rtrim($namespace, '\\') : null),
            )
            : null;

        return $namespace . $name;
    }
}
