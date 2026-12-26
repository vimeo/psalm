<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeReport;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeTraverser;
use Psalm\Codebase;
use Psalm\Internal\Provider\NodeDataProvider;
use RuntimeException;

use function array_key_first;
use function array_keys;
use function array_walk_recursive;
use function count;
use function dirname;
use function explode;
use function fclose;
use function file_exists;
use function fopen;
use function fwrite;
use function getmypid;
use function is_dir;
use function is_file;
use function is_string;
use function is_writable;
use function json_encode;
use function ksort;
use function preg_match;
use function rename;
use function sort;
use function str_starts_with;
use function strlen;
use function trim;
use function unlink;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SORT_STRING;

/**
 * The types a run inferred, for `--type-report`
 *
 * The sites of a file come from its code alone. The types come from the node data an analysis ended with, by site and
 * by what the code was analysed for: the class using the trait it is in, say. One analysis reports a file or a class,
 * with the classes declared in functions, so joining the results of the workers gives the same whatever their order.
 *
 * @internal
 * @psalm-type Site = array{string, int, string, string, string} the id, the line, the symbol, the kind and the code
 * @psalm-type TypeReportData = array{
 *     array<string, list<Site>>,
 *     array<string, array<string, array<string, ?string>>>,
 * }
 */
final class TypeReport
{
    private const FORMAT = 'psalm-types';

    private const VERSION = 1;

    /** @var array<string, list<Site>> by file */
    private array $sites = [];

    /** @var array<string, array<string, array<string, ?string>>> by file, site and analysis */
    private array $types = [];

    /** @var array<string, array<int, string>> the names of the anonymous classes of a file by offset */
    private array $anonymous_classes = [];

    /**
     * @param array<Node> $stmts
     */
    public function addFile(string $file_path, array $stmts): void
    {
        $printer = new KeyPrinter();
        $sites = [];

        $visitor = new TypeSiteVisitor(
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
        );
        (new NodeTraverser($visitor))->traverse($stmts);

        $this->sites[$file_path] = $sites;
    }

    /**
     * @param string $analysis the class the code was analysed for, the one using it for a trait. For the members of a
     *     class declared in a function it is what the function was analysed for, then each class that has its member
     *     from a trait, separated by null bytes.
     * @param array<Node> $nodes the code whose types the node data has
     */
    public function addTypes(
        Codebase $codebase,
        string $file_path,
        string $analysis,
        NodeDataProvider $node_data,
        array $nodes,
    ): void {
        $names = new CanonicalNames($codebase);

        (new NodeTraverser(new TypeSiteVisitor(
            function (SiteKind $kind, Node $node) use ($names, $file_path, $analysis, $node_data): void {
                $type = $node_data->getReportedType($node);

                if ($type === null && $node instanceof Expr
                    && $kind !== SiteKind::Assign
                    && $kind !== SiteKind::Return
                ) {
                    $type = $node_data->getType($node);
                }

                $this->types[$file_path][self::getId($kind, $node)][$analysis]
                    = $type !== null ? $names->print($type) : null;
            },
            function (Node\Stmt\ClassLike $class_like) use ($codebase, $analysis, $node_data): void {
                foreach ($node_data->getClassMembers($class_like) as $member) {
                    $this->addTypes(
                        $codebase,
                        $member->file_path,
                        trim($analysis . "\0" . ($member->class_id ?? ''), "\0"),
                        $member->node_data,
                        [$member->node],
                    );
                }
            },
        )))->traverse($nodes);
    }

    /**
     * What tells an anonymous class apart from the others of a run
     *
     * @psalm-pure
     */
    public static function getAnonymousClassId(string $file_path, Node $class): string
    {
        return $file_path . ':' . (string) $class->getStartFilePos();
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

        $file_paths = [];

        foreach (array_keys($this->sites) as $file_path) {
            $file_paths[Text::withSlashes($codebase->config->shortenFileName($file_path))] = $file_path;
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
                    + $this->describe($codebase, $this->types[$file_path][$id] ?? []),
                );
            }
        }
    }

    /**
     * One type if the analyses of the code agree, else each type with the classes it is for
     *
     * @param array<string, ?string> $types_by_analysis
     * @return array{type: ?string}|array{types: list<array{type: ?string, classes: list<string>}>}
     */
    private function describe(Codebase $codebase, array $types_by_analysis): array
    {
        $analyses_by_type = [];
        $without_type = [];

        foreach ($types_by_analysis as $analysis => $type) {
            if ($type !== null) {
                $analyses_by_type[$type][] = $analysis;
            } else {
                $without_type[] = $analysis;
            }
        }

        if ($analyses_by_type === []) {
            return ['type' => null];
        }

        if ($without_type === [] && count($analyses_by_type) === 1) {
            // PHP makes an int of the key `1`
            return ['type' => (string) array_key_first($analyses_by_type)];
        }

        ksort($analyses_by_type, SORT_STRING);
        $types = [];

        foreach ($analyses_by_type as $type => $analyses) {
            $types[] = ['type' => (string) $type, 'classes' => $this->getClasses($codebase, $analyses)];
        }

        if ($without_type !== []) {
            $types[] = ['type' => null, 'classes' => $this->getClasses($codebase, $without_type)];
        }

        return ['types' => $types];
    }

    /**
     * @param list<string> $analyses
     * @return list<string>
     */
    private function getClasses(Codebase $codebase, array $analyses): array
    {
        $classes = [];

        foreach ($analyses as $analysis) {
            $name = '';

            foreach (explode("\0", $analysis) as $class) {
                $class = $this->getClass($codebase, $class);
                // the name of an anonymous class starts with that of the class it is in
                $name = $name === '' || str_starts_with($class, $name . '::') ? $class : $name . ' > ' . $class;
            }

            $classes[] = $name;
        }

        sort($classes, SORT_STRING);

        return $classes;
    }

    private function getClass(Codebase $codebase, string $class_id): string
    {
        if (preg_match('/^(.+):(\d+)$/sD', $class_id, $match) !== 1) {
            return $class_id;
        }

        [, $file_path, $offset] = $match;

        if (!isset($this->anonymous_classes[$file_path])) {
            $visitor = new TypeSiteVisitor(static function (): void {
            });
            (new NodeTraverser($visitor))->traverse($codebase->getStatementsForFile($file_path));
            $this->anonymous_classes[$file_path] = $visitor->anonymous_classes;
        }

        $name = $this->anonymous_classes[$file_path][(int) $offset] ?? 'class@anonymous';

        // nothing but the file tells a class outside any named class or function from those of other files
        return preg_match('~^[^/:]+@~', $name) === 1
            ? Text::withSlashes($codebase->config->shortenFileName($file_path)) . ':' . $name
            : $name;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function encode(array $entry): string
    {
        array_walk_recursive($entry, static function (mixed &$value): void {
            if (is_string($value)) {
                $value = Text::escape($value);
            }
        });

        return json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }
}
