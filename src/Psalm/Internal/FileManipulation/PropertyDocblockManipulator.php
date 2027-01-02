<?php

declare(strict_types=1);

namespace Psalm\Internal\FileManipulation;

use PhpParser\Node\Stmt\Property;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\ProjectAnalyzer;

use function array_shift;
use function str_replace;
use function strlen;
use function strrpos;
use function substr;
use function substr_count;

/**
 * @internal
 */
final class PropertyDocblockManipulator extends DocblockManipulator
{
    /**
     * @var array<string, array<int, self>>
     */
    private static array $manipulators = [];

    private readonly int $typehint_area_start;

    private readonly int $name_end;

    private ?string $new_php_type = null;

    private bool $type_is_php_compatible = false;

    /** Whether the property needs the default value null that PHP only gives to those without a native type */
    private bool $starts_as_null = false;

    private ?string $new_phpdoc_type = null;

    private ?string $new_psalm_type = null;

    private bool $add_newline = false;

    private ?string $type_description = null;

    /** @var array{string, string} the types for Psalm and for phpDocumentor once the native type is dropped */
    private array $general_types = ['', ''];

    public static function getForProperty(
        ProjectAnalyzer $project_analyzer,
        string $file_path,
        string $class_name,
        Property $stmt,
    ): self {
        return self::$manipulators[$file_path][(int) $stmt->getAttribute('startFilePos')]
            ??= new self($project_analyzer, $stmt, $file_path, $class_name);
    }

    private function __construct(
        ProjectAnalyzer $project_analyzer,
        private readonly Property $stmt,
        private readonly string $file_path,
        private readonly string $class_name,
    ) {
        $file_contents = $project_analyzer->getCodebase()->getFileContents($file_path);

        parent::__construct($stmt, $file_contents);

        $prop = $stmt->props[0];

        $this->typehint_area_start = (int)$prop->getAttribute('startFilePos') - 1;
        $this->name_end = $prop->name->getEndFilePos() + 1;

        $stmt_start = (int)$stmt->getAttribute('startFilePos');
        $preceding_newline_pos = strrpos($file_contents, "\n", $stmt_start - strlen($file_contents));

        if ($preceding_newline_pos !== false
            && !$stmt->getDocComment()
            // the property is the first of its line
            && $preceding_newline_pos + 1 + strlen($this->indentation) === $stmt_start
        ) {
            $preceding_semicolon_pos = strrpos($file_contents, ";", $preceding_newline_pos - strlen($file_contents));

            if ($preceding_semicolon_pos) {
                $preceding_space = substr(
                    $file_contents,
                    $preceding_semicolon_pos + 1,
                    $preceding_newline_pos - $preceding_semicolon_pos - 1,
                );

                if (!substr_count($preceding_space, "\n")) {
                    $this->add_newline = true;
                }
            }
        }
    }

    /**
     * @param array{string, string} $general_types
     * @psalm-external-mutation-free
     */
    public function setType(
        ?string $php_type,
        string $new_type,
        string $phpdoc_type,
        bool $is_php_compatible,
        array $general_types,
        bool $starts_as_null,
        ?string $description = null,
    ): void {
        $new_type = str_replace(['<mixed, mixed>', '<array-key, mixed>', '<never, never>'], '', $new_type);

        // `static` cannot be a native property type (see containsStatic);
        // keep it in the docblock only
        $this->new_php_type = $php_type !== null && self::containsStatic($php_type) ? null : $php_type;
        $this->new_phpdoc_type = $phpdoc_type;
        $this->new_psalm_type = $new_type;
        $this->type_is_php_compatible = $is_php_compatible;
        $this->general_types = $general_types;
        $this->starts_as_null = $starts_as_null;
        $this->type_description = $description;
    }

    /**
     * Gets a new docblock given the existing docblock, if one exists, and the updated return types
     * and/or parameters
     */
    private function getDocblock(): string
    {
        $docblock = DocblockFixes::apply($this->stmt->getDocComment(), $this->file_path);
        $parsed_docblock = DocblockFixes::parse($docblock);

        $modified_docblock = false;

        $old_phpdoc_type = null;
        if (isset($parsed_docblock->tags['var'])) {
            $old_phpdoc_type = array_shift($parsed_docblock->tags['var']);
        }

        if ($this->new_phpdoc_type
            && $this->new_phpdoc_type !== $old_phpdoc_type
        ) {
            $modified_docblock = true;
            $parsed_docblock->tags['var'] = [
                $this->new_phpdoc_type
                    . ($this->type_description ? (' ' . $this->type_description) : ''),
            ];
        }

        $old_psalm_type = null;
        if (isset($parsed_docblock->tags['psalm-var'])) {
            $old_psalm_type = array_shift($parsed_docblock->tags['psalm-var']);
        }

        if ($this->new_psalm_type
            && $this->new_phpdoc_type !== $this->new_psalm_type
            && $this->new_psalm_type !== $old_psalm_type
        ) {
            $modified_docblock = true;
            $parsed_docblock->tags['psalm-var'] = [$this->new_psalm_type];
        }

        if (!$parsed_docblock->tags && !$parsed_docblock->description) {
            return '';
        }

        if (!$modified_docblock) {
            return (string)$docblock . "\n" . $this->indentation;
        }

        return $this->renderDocblock($parsed_docblock);
    }

    /**
     * @return array<int, FileManipulation>
     */
    public static function getManipulationsForFile(string $file_path): array
    {
        if (!isset(self::$manipulators[$file_path])) {
            return [];
        }

        $codebase = ProjectAnalyzer::getInstance()->getCodebase();
        $file_manipulations = [];

        foreach (self::$manipulators[$file_path] as $manipulator) {
            if (($manipulator->new_php_type ?? '') !== ''
                && PropertyWrites::mayBeOf(
                    $codebase,
                    $manipulator->class_name,
                    $manipulator->stmt->props[0]->name->name,
                    $manipulator->stmt->isPrivate(),
                )
            ) {
                $manipulator->new_php_type = null;
                [$manipulator->new_psalm_type, $manipulator->new_phpdoc_type] = $manipulator->general_types;
            }

            if ($manipulator->new_php_type) {
                $file_manipulations[$manipulator->typehint_area_start] = new FileManipulation(
                    $manipulator->typehint_area_start,
                    $manipulator->typehint_area_start,
                    ' ' . $manipulator->new_php_type,
                );

                if ($manipulator->starts_as_null) {
                    $file_manipulations[$manipulator->name_end] = new FileManipulation(
                        $manipulator->name_end,
                        $manipulator->name_end,
                        ' = null',
                    );
                }
            }

            if (!$manipulator->new_php_type
                || !$manipulator->type_is_php_compatible
                || $manipulator->docblock_start !== $manipulator->docblock_end
            ) {
                $file_manipulations[$manipulator->docblock_start] = new FileManipulation(
                    $manipulator->docblock_start
                        - ($manipulator->add_newline ? strlen($manipulator->indentation) : 0),
                    $manipulator->docblock_end,
                    ($manipulator->add_newline ? "\n" . $manipulator->indentation : '')
                        . $manipulator->getDocblock(),
                );
            }
        }

        return $file_manipulations;
    }

    /**
     * The manipulators of a worker: those of a property are only made by the analysis of its own file
     *
     * @param array<string, array<int, self>> $manipulators
     * @psalm-capabilities read-globals|write-globals
     */
    public static function addManipulators(array $manipulators): void
    {
        self::$manipulators = [...$manipulators, ...self::$manipulators];
    }

    /**
     * @return array<string, array<int, self>>
     * @psalm-capabilities read-globals
     */
    public static function getManipulators(): array
    {
        return self::$manipulators;
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$manipulators = [];
    }
}
