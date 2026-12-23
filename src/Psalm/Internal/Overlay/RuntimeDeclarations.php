<?php

declare(strict_types=1);

namespace Psalm\Internal\Overlay;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Const_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeDumper;
use PhpParser\NodeFinder;
use Psalm\Codebase;
use Psalm\Internal\Provider\StatementsProvider;

use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_keys;
use function array_values;
use function get_included_files;
use function getenv;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * What an overlaid file declares in this process already: Composer loaded the file as it is on disk (`autoload.files`)
 *
 * @psalm-type Removed = list<string> the lowercase ids of functions
 * @internal
 */
final class RuntimeDeclarations
{
    /** What a fresh process forgets: the functions the overlay pass found removed, as JSON */
    public const REMOVED_ENV = 'PSALM_OVERLAY_REMOVED';

    /**
     * What the scans of the files this process loaded declare. The functions the scan of an overlay no longer has must
     * not be taken from the process.
     *
     * @param list<string> $paths
     * @return array<string, true> by lowercase id
     */
    public static function getFunctions(Codebase $codebase, array $paths): array
    {
        $loaded = array_flip(get_included_files());
        $functions = [];

        foreach ($paths as $path) {
            if (isset($loaded[$path]) && $codebase->file_storage_provider->has($path)) {
                $functions += array_fill_keys(
                    array_keys($codebase->file_storage_provider->get($path)->functions),
                    true,
                );
            }
        }

        return $functions;
    }

    /**
     * @throws OverlayFailure if this process has a constant or a class alias of the file that the overlay changes: it
     *     cannot be undone, and only running the project tells what else is made of it
     */
    public static function requireSameDefinitions(Codebase $codebase, string $path, string $contents): void
    {
        if (in_array($path, get_included_files(), true)
            && self::dumpDefinitions($codebase, $codebase->file_provider->getContents($path, true))
                !== self::dumpDefinitions($codebase, $contents)
        ) {
            throw new OverlayFailure(
                OverlayFailure::UNSUPPORTED,
                'Psalm has loaded ' . $path . ': an overlay cannot change its constants and class aliases',
            );
        }
    }

    /**
     * The top-level statements that define a constant or a class alias, with the conditions around the definition, and
     * without comments and positions
     */
    private static function dumpDefinitions(Codebase $codebase, string $contents): string
    {
        $is_definition = static fn(Node $node): bool => $node instanceof Const_
            || ($node instanceof FuncCall
                && $node->name instanceof Name
                && in_array($node->name->toLowerString(), ['define', 'class_alias'], true));

        $definitions = [];
        foreach (StatementsProvider::parseStatements($contents, $codebase->analysis_php_version_id) as $stmt) {
            foreach ($stmt instanceof Namespace_ ? $stmt->stmts : [$stmt] as $statement) {
                if ((new NodeFinder())->findFirst($statement, $is_definition) !== null) {
                    $definitions[] = [$stmt instanceof Namespace_ ? $stmt->name : null, $statement];
                }
            }
        }

        return (new NodeDumper())->dump($definitions);
    }

    /**
     * @param Removed $removed
     * @psalm-pure
     */
    public static function encode(array $removed): string
    {
        return json_encode($removed, JSON_THROW_ON_ERROR);
    }

    /**
     * What the process that started this one passed on
     *
     * @return Removed
     */
    public static function fromEnvironment(): array
    {
        /** @var mixed $removed */
        $removed = json_decode((string) getenv(self::REMOVED_ENV), true);

        return is_array($removed) ? array_values(array_filter($removed, is_string(...))) : [];
    }
}
