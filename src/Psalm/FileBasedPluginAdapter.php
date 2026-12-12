<?php

declare(strict_types=1);

namespace Psalm;

use Override;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;
use SimpleXMLElement;
use UnexpectedValueException;

use function class_exists;
use function file_get_contents;

/** @internal */
final class FileBasedPluginAdapter implements PluginEntryPointInterface
{
    /**
     * @psalm-mutation-free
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
        $fq_class_name = self::getClassInFile($this->path);

        /** @psalm-suppress UnresolvableInclude */
        require_once($this->path);

        if ($fq_class_name === null || !class_exists($fq_class_name)) {
            throw new UnexpectedValueException('The plugin ' . $this->path . ' must declare a class');
        }

        $registration->registerHooksFromClass($fq_class_name);
    }

    /**
     * The first class-like the file declares. The file is only parsed: scanning it would also scan every class its
     * code names, such as those of Psalm and PHP-Parser, and the ones these name
     */
    public static function getClassInFile(string $path): ?string
    {
        $stmts = (new NodeTraverser(new NameResolver()))->traverse(
            (new ParserFactory())->createForHostVersion()->parse((string) file_get_contents($path)) ?? [],
        );

        $classlike = (new NodeFinder())->findFirst(
            $stmts,
            static fn(Node $node): bool => $node instanceof ClassLike && $node->namespacedName !== null,
        );

        return $classlike instanceof ClassLike ? $classlike->namespacedName?->toString() : null;
    }
}
