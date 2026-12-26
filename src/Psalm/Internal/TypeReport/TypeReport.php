<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeReport;

use Closure;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeTraverser;
use Psalm\Codebase;
use Psalm\Internal\Provider\NodeDataProvider;
use RuntimeException;

use function array_key_first;
use function array_keys;
use function count;
use function dirname;
use function fclose;
use function file_exists;
use function fopen;
use function fwrite;
use function getmypid;
use function is_dir;
use function is_file;
use function is_writable;
use function json_encode;
use function ksort;
use function rename;
use function strlen;
use function unlink;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SORT_STRING;

/**
 * The types a run inferred, for `--type-report`
 *
 * The sites of a file come from its code alone. The types come from the node data an analysis ended with, by site and
 * by the class the code was analysed for. A file and a class each have one analysis that reports them, so joining the
 * results of the workers gives the same whatever their order.
 *
 * @internal
 * @psalm-import-type Assignment from KeyPrinter
 * @psalm-type Site = array{string, int, string, string, string} the id, the line, the symbol, the kind and the code
 * @psalm-type TypeReportData = array{
 *     array<string, list<Site>>,
 *     array<string, array<string, array<string, string>>>,
 * }
 */
final class TypeReport
{
    private const FORMAT = 'psalm-types';

    private const VERSION = 1;

    /** @var array<string, list<Site>> by file */
    private array $sites = [];

    /** @var array<string, array<string, array<string, string>>> by file, site and analysed class */
    private array $types = [];

    /**
     * @param array<Node> $stmts
     */
    public function addFile(string $file_path, array $stmts): void
    {
        $printer = new KeyPrinter();
        $sites = [];

        self::visit(
            $stmts,
            static function (
                SiteKind $kind,
                Node $node,
                string $symbol,
                ?Node $assignment,
            ) use (
                &$sites,
                $printer,
            ): void {
                $sites[] = [
                    self::getId($kind, $node),
                    $node->getStartLine(),
                    $symbol,
                    $kind->value,
                    match (true) {
                        !$node instanceof Expr => '',
                        $assignment !== null => $printer->printAssignment($assignment, $node),
                        default => $printer->print($node),
                    },
                ];
            },
            true,
        );

        $this->sites[$file_path] = $sites;
    }

    /**
     * @param string $class the class the code was analysed for, the one using it for a trait
     * @param array<Node> $nodes the code whose types the node data has
     */
    public function addTypes(
        Codebase $codebase,
        string $file_path,
        string $class,
        NodeDataProvider $node_data,
        array $nodes,
    ): void {
        $names = new CanonicalNames($codebase);
        $types = $this->types[$file_path] ?? [];

        self::visit(
            $nodes,
            static function (SiteKind $kind, Node $node) use (&$types, $names, $node_data, $class): void {
                $type = $node_data->getReportedType($node);

                if ($type === null && $node instanceof Expr
                    && $kind !== SiteKind::Assign
                    && $kind !== SiteKind::Return
                ) {
                    $type = $node_data->getType($node);
                }

                if ($type !== null) {
                    $types[self::getId($kind, $node)][$class] = $names->print($type);
                }
            },
            false,
        );

        $this->types[$file_path] = $types;
    }

    /**
     * @param array<Node> $nodes
     * @param Closure(SiteKind, Node, string, ?Assignment): void $on_site
     */
    private static function visit(array $nodes, Closure $on_site, bool $enters_members): void
    {
        (new NodeTraverser(new TypeSiteVisitor($on_site, $enters_members)))->traverse($nodes);
    }

    /**
     * @psalm-pure
     */
    private static function getId(SiteKind $kind, Node $node): string
    {
        return $node->getStartFilePos() . ':' . $node->getEndFilePos() . ':' . $kind->value;
    }

    /**
     * @return TypeReportData
     * @psalm-capabilities read-props
     */
    public function getData(): array
    {
        return [$this->sites, $this->types];
    }

    /**
     * @param TypeReportData $data what a worker found
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addData(array $data): void
    {
        [$sites, $types] = $data;

        $this->sites = $sites + $this->sites;

        foreach ($types as $file_path => $types_by_site) {
            foreach ($types_by_site as $id => $types_by_class) {
                $this->types[$file_path][$id] = $types_by_class + ($this->types[$file_path][$id] ?? []);
            }
        }
    }

    /**
     * Why a report can't be written to the path, null if it can
     */
    public static function getPathError(string $path): ?string
    {
        return match (true) {
            !is_dir(dirname($path)) => 'the directory ' . dirname($path) . ' does not exist',
            file_exists($path) && !is_file($path) => $path . ' is not a file',
            !is_writable(dirname($path)) => 'the directory ' . dirname($path) . ' is not writable',
            default => null,
        };
    }

    /**
     * Replaces the file at once, so that a run that is stopped doesn't leave a part of a report
     */
    public function write(string $path, Codebase $codebase): void
    {
        $temp_path = $path . '.' . (string) getmypid() . '.tmp';
        $stream = fopen($temp_path, 'wb');

        if ($stream === false) {
            throw new RuntimeException('Could not write ' . $temp_path);
        }

        try {
            foreach ($this->getLines($codebase) as $line) {
                if (fwrite($stream, $line) !== strlen($line)) {
                    throw new RuntimeException('Could not write ' . $temp_path);
                }
            }

            if (!fclose($stream) || !rename($temp_path, $path)) {
                throw new RuntimeException('Could not write ' . $path);
            }
        } finally {
            if (is_file($temp_path)) {
                unlink($temp_path);
            }
        }
    }

    /**
     * @return iterable<string>
     */
    public function getLines(Codebase $codebase): iterable
    {
        yield self::encode(['format' => self::FORMAT, 'version' => self::VERSION]);

        $names = new CanonicalNames($codebase);
        $file_paths = [];

        foreach (array_keys($this->sites) as $file_path) {
            $file_paths[$codebase->config->shortenFileName($file_path)] = $file_path;
        }

        ksort($file_paths, SORT_STRING);

        foreach ($file_paths as $file_name => $file_path) {
            $counts = [];

            foreach ($this->sites[$file_path] as [$id, $line, $symbol, $kind, $code]) {
                $count = $counts[$symbol][$kind][$code] = ($counts[$symbol][$kind][$code] ?? 0) + 1;

                yield self::encode(
                    [
                        'file' => (string) $file_name,
                        'line' => $line,
                        'in' => $symbol,
                        'kind' => $kind,
                        'expr' => $code,
                    ]
                    + ($count > 1 ? ['n' => $count] : [])
                    + self::describe($this->types[$file_path][$id] ?? [], $names),
                );
            }
        }
    }

    /**
     * One type if the analyses of the code agree, else each type with the classes it is for
     *
     * @param array<string, string> $types_by_class
     * @return array{type: ?string}|array{types: list<array{type: string, classes: list<string>}>}
     * @psalm-pure
     */
    private static function describe(array $types_by_class, CanonicalNames $names): array
    {
        $classes_by_type = [];

        foreach ($types_by_class as $class => $type) {
            $classes_by_type[$type][$names->getClassName($class)] = true;
        }

        if (count($classes_by_type) < 2) {
            $type = array_key_first($classes_by_type);

            // PHP makes an int of the key `1`
            return ['type' => $type !== null ? (string) $type : null];
        }

        ksort($classes_by_type, SORT_STRING);
        $types = [];

        foreach ($classes_by_type as $type => $classes) {
            ksort($classes, SORT_STRING);
            $types[] = ['type' => (string) $type, 'classes' => array_keys($classes)];
        }

        return ['types' => $types];
    }

    /**
     * @psalm-pure
     */
    private static function encode(array $entry): string
    {
        return json_encode(
            $entry,
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n";
    }
}
