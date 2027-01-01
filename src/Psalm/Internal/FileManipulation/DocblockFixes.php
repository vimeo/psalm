<?php

declare(strict_types=1);

namespace Psalm\Internal\FileManipulation;

use PhpParser\Comment\Doc;
use Psalm\DocComment;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Scanner\ParsedDocblock;
use Psalm\IssueBuffer;

use function strlen;

/**
 * Applies the fixes made inside a docblock, those of LegacySyntax and the removal of suppressions in vain, to a
 * docblock a manipulator rewrites whole, as its edit replaces theirs
 *
 * @internal
 */
final class DocblockFixes
{
    /**
     * The docblock a manipulator rewrites, parsed, or an empty one. The scanner reports the unknown annotations.
     */
    public static function parse(?Doc $docblock): ParsedDocblock
    {
        return $docblock
            ? DocComment::parsePreservingLength($docblock, true)
            : new ParsedDocblock('', []);
    }

    public static function apply(?Doc $docblock, string $file_path): ?Doc
    {
        if (!$docblock) {
            return null;
        }

        $project_analyzer = ProjectAnalyzer::getInstance();

        $text = $docblock->getText();
        $docblock_start = $docblock->getStartFilePos();
        $docblock_end = $docblock_start + strlen($text);
        $fixes = [];

        if (isset($project_analyzer->getIssuesToFix()['LegacySyntax'])) {
            $file_storage = $project_analyzer->getCodebase()->file_storage_provider->get($file_path);

            foreach ($file_storage->details?->legacy_syntax_issues ?? [] as [$legacy_syntax, $suppressed_issues]) {
                $location = $legacy_syntax->code_location;

                if ($location->raw_file_start >= $docblock_start
                    && $location->raw_file_end <= $docblock_end
                    && !IssueBuffer::isSuppressedInList($legacy_syntax, $suppressed_issues)
                ) {
                    $fixes[$location->raw_file_start - $docblock_start] = [
                        $location->raw_file_end - $docblock_start,
                        $legacy_syntax->replacement,
                    ];
                }
            }
        }

        $unused_offsets = [];

        foreach (IssueBuffer::getSuppressionsToRemove($file_path) as $offset => $_) {
            if ($offset >= $docblock_start && $offset < $docblock_end) {
                $unused_offsets[$offset - $docblock_start] = true;
            }
        }

        $text = UnusedSuppressionRemover::removeFromDocblock($text, $unused_offsets, $fixes);

        if ($text === null) {
            return $docblock;
        }

        return new Doc(
            $text,
            $docblock->getStartLine(),
            $docblock_start,
            $docblock->getStartTokenPos(),
            $docblock->getEndLine(),
            $docblock->getEndFilePos(),
            $docblock->getEndTokenPos(),
        );
    }
}
