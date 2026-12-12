<?php

declare(strict_types=1);

namespace Psalm;

use Override;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;
use ReflectionClass;
use SimpleXMLElement;
use UnexpectedValueException;

use function class_exists;
use function file_get_contents;
use function realpath;

/** @internal */
final class FileBasedPluginAdapter implements PluginEntryPointInterface
{
    /**
     * @psalm-pure
     */
    public function __construct(
        private readonly string $path,
    ) {
        if (!$path) {
            throw new UnexpectedValueException('$path cannot be empty');
        }
    }

    #[Override]
    public function __invoke(RegistrationInterface $registration, ?SimpleXMLElement $config = null): void
    {
        $fq_class_name = self::loadClassInFile($this->path);

        if ($fq_class_name === null) {
            throw new UnexpectedValueException('The plugin ' . $this->path . ' must declare a class');
        }

        $registration->registerHooksFromClass($fq_class_name);
    }

    /**
     * Loads the file and returns the first class it declared: a condition may leave out those before it, such as the
     * polyfill of a class declared elsewhere. The file is only parsed: scanning it would also scan every class its code
     * names, such as those of Psalm and PHP-Parser, and the ones these name
     *
     * @return class-string|null
     */
    public static function loadClassInFile(string $path): ?string
    {
        $stmts = (new NodeTraverser(new NameResolver()))->traverse(
            (new ParserFactory())->createForHostVersion()->parse((string) file_get_contents($path)) ?? [],
        );

        /** @psalm-suppress UnresolvableInclude */
        require_once($path);

        $real_path = realpath($path);

        if ($real_path === false) {
            // realpath() doesn't know the files of a phar
            $real_path = $path;
        }

        foreach ((new NodeFinder())->findInstanceOf($stmts, ClassLike::class) as $classlike) {
            $fq_class_name = $classlike->namespacedName?->toString();

            if ($fq_class_name !== null
                && class_exists($fq_class_name, false)
                && (new ReflectionClass($fq_class_name))->getFileName() === $real_path
            ) {
                return $fq_class_name;
            }
        }

        return null;
    }
}
