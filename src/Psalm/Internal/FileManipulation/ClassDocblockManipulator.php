<?php

declare(strict_types=1);

namespace Psalm\Internal\FileManipulation;

use PhpParser\Node\Stmt\ClassLike;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Storage\Capabilities;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class ClassDocblockManipulator extends DocblockManipulator
{
    /**
     * @var array<string, array<int, self>>
     */
    private static array $manipulators = [];

    /**
     * A bitmask of {@see Capabilities} constants
     *
     * @var CapabilitySet|null
     */
    private ?int $capabilities = null;

    public static function getForClass(
        ProjectAnalyzer $project_analyzer,
        string $file_path,
        ClassLike $stmt,
    ): self {
        if (isset(self::$manipulators[$file_path][$stmt->getLine()])) {
            return self::$manipulators[$file_path][$stmt->getLine()];
        }

        $manipulator
            = self::$manipulators[$file_path][$stmt->getLine()]
            = new self($project_analyzer, $stmt, $file_path);

        return $manipulator;
    }

    private function __construct(
        ProjectAnalyzer $project_analyzer,
        private readonly ClassLike $stmt,
        private readonly string $file_path,
    ) {
        parent::__construct($stmt, $project_analyzer->getCodebase()->getFileContents($file_path));
    }

    /**
     * @param CapabilitySet $capabilities a bitmask of {@see Capabilities} constants
     * @psalm-external-mutation-free
     */
    public function setCapabilities(int $capabilities): void
    {
        $this->capabilities = $capabilities;
    }

    /**
     * @param CapabilitySet $capabilities a bitmask of {@see Capabilities} constants
     */
    private function getDocblock(int $capabilities): string
    {
        $docblock = DocblockFixes::apply($this->stmt->getDocComment(), $this->file_path);
        $parsed_docblock = DocblockFixes::parse($docblock);

        self::replacePurityTags($parsed_docblock, Capabilities::toClassAnnotation($capabilities));

        return $parsed_docblock->render($this->indentation);
    }

    /**
     * @return array<int, FileManipulation>
     */
    public static function getManipulationsForFile(string $file_path): array
    {
        if (!isset(self::$manipulators[$file_path])) {
            return [];
        }

        $file_manipulations = [];

        foreach (self::$manipulators[$file_path] as $manipulator) {
            if ($manipulator->capabilities !== null) {
                $file_manipulations[$manipulator->docblock_start] = new FileManipulation(
                    $manipulator->docblock_start,
                    $manipulator->docblock_end,
                    $manipulator->getDocblock($manipulator->capabilities),
                );
            }
        }

        return $file_manipulations;
    }

    /**
     * @psalm-external-mutation-free
     */
    public static function clearCache(): void
    {
        self::$manipulators = [];
    }
}
