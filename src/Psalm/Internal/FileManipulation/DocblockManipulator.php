<?php

declare(strict_types=1);

namespace Psalm\Internal\FileManipulation;

use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Property;
use Psalm\Internal\Scanner\ParsedDocblock;

use function explode;
use function in_array;
use function ltrim;
use function str_replace;
use function strlen;
use function strpos;
use function strrpos;
use function strspn;
use function strtolower;
use function substr;
use function trim;

/**
 * Rewrites the docblock of a declaration, or adds one
 *
 * @internal
 */
abstract class DocblockManipulator
{
    private const PURITY_TAGS = [
        'psalm-pure',
        'psalm-immutable',
        'psalm-mutation-free',
        'psalm-external-mutation-free',
        'psalm-mutable',
        'psalm-impure',
        'psalm-capabilities',
    ];

    protected readonly int $docblock_start;

    /**
     * The end of the docblock and of the whitespace after it: comments may come before the declaration
     */
    protected readonly int $docblock_end;

    protected readonly string $indentation;

    private readonly bool $has_crlf;

    /**
     * @psalm-capabilities read-props
     */
    protected function __construct(
        ClassLike|Property|Closure|Function_|ClassMethod|ArrowFunction $stmt,
        string $file_contents,
    ) {
        $docblock = $stmt->getDocComment();
        $stmt_start = (int) $stmt->getAttribute('startFilePos');

        if ($docblock) {
            $this->docblock_start = $docblock->getStartFilePos();
            $docblock_end = $this->docblock_start + strlen($docblock->getText());
            $this->docblock_end = $docblock_end + strspn($file_contents, " \t\r\n", $docblock_end);
        } else {
            $this->docblock_start = $stmt_start;
            $this->docblock_end = $stmt_start;
        }

        $newline_pos = strrpos($file_contents, "\n", $stmt_start - strlen($file_contents));

        $this->has_crlf = $newline_pos !== false && $newline_pos > 0 && $file_contents[$newline_pos - 1] === "\r";

        $this->indentation = $newline_pos === false
            ? ''
            : substr($file_contents, $newline_pos + 1, strspn($file_contents, " \t", $newline_pos + 1));
    }

    /**
     * @psalm-capabilities read-props|write-props|read-globals
     */
    protected function renderDocblock(ParsedDocblock $parsed_docblock): string
    {
        $docblock = $parsed_docblock->render($this->indentation);

        return $this->has_crlf ? str_replace("\n", "\r\n", $docblock) : $docblock;
    }

    /**
     * @param string $annotation the tag to add, with its value if it has one
     * @psalm-capabilities read-props|write-props
     */
    protected static function replacePurityTags(ParsedDocblock $parsed_docblock, string $annotation): void
    {
        foreach (self::PURITY_TAGS as $purity_tag) {
            unset($parsed_docblock->tags[$purity_tag]);
        }

        $space = strpos($annotation, ' ');
        $tag = $space === false ? $annotation : substr($annotation, 0, $space);
        $parsed_docblock->tags[$tag] = [$space === false ? '' : substr($annotation, $space + 1)];
    }

    /**
     * Whether a native type contains `static`, which PHP only allows in
     * return types: writing it as a param or property type is a parse
     * error (`?static`, `static|int`) or, for a property, silently
     * declares the property static instead
     *
     * @psalm-pure
     */
    protected static function containsStatic(string $php_type): bool
    {
        foreach (explode('|', strtolower($php_type)) as $member) {
            if (in_array('static', explode('&', trim(ltrim($member, '?'), '()')), true)) {
                return true;
            }
        }

        return false;
    }
}
