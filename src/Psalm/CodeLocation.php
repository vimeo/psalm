<?php

declare(strict_types=1);

namespace Psalm;

use LogicException;
use PhpParser;
use PhpParser\Comment\Doc;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\CodeLocation\ParseErrorLocation;
use Psalm\CodeLocation\Raw;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\LocatedCode;
use Psalm\Storage\ImmutableNonCloneableTrait;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use ReflectionClass;
use UnexpectedValueException;

use function count;
use function max;
use function mb_strcut;
use function min;
use function ord;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function rtrim;
use function str_replace;
use function strlen;
use function strpos;
use function strrpos;
use function strspn;
use function substr;
use function substr_count;

use const PREG_OFFSET_CAPTURE;

/**
 * @psalm-immutable
 * @api
 */
class CodeLocation
{
    use ImmutableNonCloneableTrait;
    use UnserializeMemoryUsageSuppressionTrait;

    public string $file_path;

    public string $file_name;

    public int $raw_line_number;

    public int $raw_file_start;

    public int $raw_file_end;

    protected int $file_start;

    protected int $file_end;

    protected bool $single_line;

    protected int $preview_start;

    private ?string $text = null;

    public ?int $docblock_start = null;

    protected ?int $docblock_line_number = null;

    private ?int $regex_type = null;

    public ?CodeLocation $previous_location = null;

    /**
     * Null until something of it is asked for, which few locations are
     */
    private ?LocatedCode $located_code = null;

    public const VAR_TYPE = 0;
    public const FUNCTION_RETURN_TYPE = 1;
    public const FUNCTION_PARAM_TYPE = 2;
    public const FUNCTION_PHPDOC_RETURN_TYPE = 3;
    public const FUNCTION_PHPDOC_PARAM_TYPE = 4;
    public const FUNCTION_PARAM_VAR = 5;
    public const CATCH_VAR = 6;
    public const FUNCTION_PHPDOC_METHOD = 7;

    /**
     * The classes of the locations getCompactState() describes: those with no state of their own
     */
    private const COMPACT_CLASSES = [
        self::class => true,
        DocblockTypeLocation::class => true,
        ParseErrorLocation::class => true,
        Raw::class => true,
    ];

    public function __construct(
        FileSource $file_source,
        PhpParser\Node $stmt,
        ?CodeLocation $previous_location = null,
        bool $single_line = false,
        ?int $regex_type = null,
        ?string $selected_text = null,
        ?int $comment_line = null,
    ) {
        // read once: the node's getters each look the attributes up again, for every location made
        /** @psalm-suppress ImpureMethodCall Actually mutation-free just not marked */
        $attributes = $stmt->getAttributes();

        $this->file_start = $attributes['startFilePos'] ?? 0;
        $this->file_end = $attributes['endFilePos'] ?? 0;
        $this->raw_file_start = $this->file_start;
        $this->raw_file_end = $this->file_end;
        $this->file_path = $file_source->getFilePath();
        $this->file_name = $file_source->getFileName();
        $this->single_line = $single_line;
        $this->regex_type = $regex_type;
        $this->previous_location = $previous_location;
        $this->text = $selected_text;

        // the last doc comment, as PhpParser\Node::getDocComment() finds it
        $comments = $attributes['comments'] ?? [];
        for ($i = count($comments) - 1; $i >= 0; $i--) {
            if ($comments[$i] instanceof Doc) {
                $this->docblock_start = $comments[$i]->getStartFilePos();
                break;
            }
        }

        $this->preview_start = $this->docblock_start ?: $this->file_start;

        $this->raw_line_number = $attributes['startLine'] ?? -1;

        $this->docblock_line_number = $comment_line;
    }

    /**
     * What this location holds besides its file, raw offsets and raw line number: its class, if not this one, and
     * the values of its properties that differ from those of a location made of them alone (see
     * fromCompactState()), but not what it computed from the contents of its file, which it can compute again. Null
     * if it has a previous location, or is of a class that may hold more.
     *
     * @internal
     * @return array<string, scalar|null>|null
     * @psalm-mutation-free
     */
    public function getCompactState(): ?array
    {
        if ($this->previous_location !== null || !isset(self::COMPACT_CLASSES[static::class])) {
            return null;
        }

        $state = static::class === self::class ? [] : ['class' => static::class];

        // In the order of the declarations, leaving out the file, the raw offsets and line number, the previous
        // location and the located code. Reading the properties one by one leaves this location no property table
        // (php/php-src#10126).
        if ($this->file_start !== $this->raw_file_start) {
            $state['file_start'] = $this->file_start;
        }
        if ($this->file_end !== $this->raw_file_end) {
            $state['file_end'] = $this->file_end;
        }
        if ($this->single_line) {
            $state['single_line'] = true;
        }
        if ($this->preview_start !== $this->raw_file_start) {
            $state['preview_start'] = $this->preview_start;
        }
        if ($this->text !== null) {
            $state['text'] = $this->text;
        }
        if ($this->docblock_start !== null) {
            $state['docblock_start'] = $this->docblock_start;
        }
        if ($this->docblock_line_number !== null) {
            $state['docblock_line_number'] = $this->docblock_line_number;
        }
        if ($this->regex_type !== null) {
            $state['regex_type'] = $this->regex_type;
        }

        return $state;
    }

    /**
     * The location getCompactState() returned $state for
     *
     * @internal
     * @param array<string, scalar|null> $state
     * @psalm-pure
     * @psalm-suppress ImpureMethodCall newInstanceWithoutConstructor() only makes a new object
     * @psalm-suppress InaccessibleProperty, ImpurePropertyAssignment the properties of that new object, not yet
     * seen anywhere else
     */
    public static function fromCompactState(
        string $file_path,
        string $file_name,
        int $raw_line_number,
        int $raw_file_start,
        int $raw_file_end,
        array $state,
    ): self {
        /**
         * @var array{
         *     class?: class-string<CodeLocation>,
         *     file_start?: int,
         *     file_end?: int,
         *     single_line?: bool,
         *     preview_start?: int,
         *     text?: string,
         *     docblock_start?: int,
         *     docblock_line_number?: int,
         *     regex_type?: int,
         * } $state
         */
        $class = $state['class'] ?? self::class;
        unset($state['class']);

        $location = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $location->file_path = $file_path;
        $location->file_name = $file_name;
        $location->raw_line_number = $raw_line_number;
        $location->raw_file_start = $raw_file_start;
        $location->raw_file_end = $raw_file_end;
        $location->file_start = $raw_file_start;
        $location->file_end = $raw_file_end;
        $location->single_line = false;
        $location->preview_start = $raw_file_start;

        foreach ($state as $name => $value) {
            $location->$name = $value;
        }

        return $location;
    }

    /**
     * @return static
     */
    public function setCommentLine(?int $line): self
    {
        if ($line === $this->docblock_line_number) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->docblock_line_number = $line;
        $cloned->located_code = null;
        return $cloned;
    }

    /**
     * @psalm-mutation-free
     * @psalm-suppress InaccessibleProperty, ImpurePropertyAssignment Used for caching
     */
    private function getLocatedCode(): LocatedCode
    {
        return $this->located_code ??= $this->locateCode();
    }

    /**
     * @psalm-mutation-free
     * @psalm-suppress ImpureMethodCall The contents of the file are read once
     */
    private function locateCode(): LocatedCode
    {
        $file_contents = ProjectAnalyzer::getInstance()->getCodebase()->getFileContents($this->file_path);
        $file_length = strlen($file_contents);

        $selection_start = $this->file_start;
        $selection_end = $this->file_end + 1;

        $search_start = $this->single_line ? $selection_start : $selection_end;
        $newline_pos = $search_start <= $file_length ? strpos($file_contents, "\n", $search_start) : false;
        $snippet_end = $newline_pos === false ? $selection_end : $newline_pos;

        if ($this->docblock_line_number) {
            [$selection_start, $selection_end] = $this->selectCommentLine($file_contents, $this->docblock_line_number);
        }

        if ($this->regex_type !== null) {
            [$selection_start, $selection_end] = $this->selectMatch(
                $file_contents,
                $selection_start,
                $selection_end,
                $this->regex_type,
            );
        }

        $snippet_start = self::getLineStart($file_contents, min($this->preview_start, $selection_start));

        $selection_start = max($snippet_start, $selection_start);
        $selection_end = min($snippet_end, $selection_end);

        if ($snippet_end - $selection_end > 200) {
            $snippet_end = (int) strrpos($file_contents, "\n", $selection_end + 200 - $file_length);

            // if the line is over 200 characters long
            if ($snippet_end < $selection_end) {
                $snippet_end = $selection_end + 50;
            }
        }

        $snippet = self::cutAtCharBoundary($file_contents, $snippet_start, $snippet_end - $snippet_start);
        // text is within snippet. It's 50% faster to cut it from the snippet than from the full text
        $selected_text = mb_strcut(
            $snippet,
            $selection_start - $snippet_start,
            $selection_end - $selection_start,
        );

        $column_from = $selection_start - self::getLineStart($file_contents, $selection_start) + 1;
        $newlines = substr_count($selected_text, "\n");

        return new LocatedCode(
            $selection_start,
            $selection_end,
            $snippet_start,
            $snippet_end,
            $snippet,
            $selected_text,
            $column_from,
            $newlines > 0
                ? $selection_end - self::getLineStart($file_contents, $selection_end - 1) + 1
                : $column_from + strlen($selected_text),
            $this->getLineNumber() + $newlines,
        );
    }

    /**
     * The bounds of the content of a line of the comment above this location
     *
     * @return array{int, int}
     * @psalm-mutation-free
     */
    private function selectCommentLine(string $file_contents, int $comment_line): array
    {
        // Counted back from the node's line: the doc comment need not be the node's (a closure's is on its
        // statement, and a class location is its name)
        $line_start = self::getLineStart($file_contents, $this->file_start - 1);

        for ($line = $this->raw_line_number; $line > $comment_line && $line_start > 0; --$line) {
            $line_start = self::getLineStart($file_contents, $line_start - 2);
        }

        $line_end = strpos($file_contents, "\n", $line_start);
        $key_line = substr(
            $file_contents,
            $line_start,
            min($line_end === false ? strlen($file_contents) : $line_end, $this->file_start) - $line_start,
        );

        // On a line holding code too, the tag is in the last doc comment before the node, up to its end
        $comment_start = (int) strrpos($key_line, '/**');

        // The selection starts at the content, past the indentation and the comment's `/**` or `*`
        preg_match('@\G\s*(?:/\*\*|\*(?!/))?\s*@', $key_line, $matches, 0, $comment_start);
        $indentation = $comment_start + strlen($matches[0] ?? '');

        $comment_end = strpos($key_line, '*/', $indentation);
        $content = $comment_end === false
            ? rtrim(substr($key_line, $indentation))
            // Without the extra stars of a `**/` end, but keeping a `STATUS_*` wildcard
            : (string) preg_replace(
                '@\s+\*+$@',
                '',
                rtrim(substr($key_line, $indentation, $comment_end - $indentation)),
            );

        if ($content === '') {
            // A line without content (a `/**` or `*/` alone): select the line itself
            $indentation = strspn($key_line, " \t");
            $content = rtrim(substr($key_line, $indentation));
        }

        $selection_start = $line_start + $indentation;

        return [$selection_start, $selection_start + strlen($content)];
    }

    /**
     * The bounds, within the given ones, of the selected text this location was given, or else of what its regex
     * type looks for. The given bounds if it isn't there.
     *
     * @return array{int, int}
     * @psalm-mutation-free
     */
    private function selectMatch(string $file_contents, int $start, int $end, int $regex_type): array
    {
        $regex = $this->text
            ? '/(' . str_replace(',', ',[ ]*', preg_quote($this->text, '/')) . ')/'
            : match ($regex_type) {
                self::VAR_TYPE => '/@(?:psalm-)?var[ \t]+' . CommentAnalyzer::TYPE_REGEX . '/',
                self::FUNCTION_RETURN_TYPE => '/\\:\s+(\\??\s*[A-Za-z0-9_\\\\\[\]]+)/',
                self::FUNCTION_PARAM_TYPE => '/^(\\??\s*[A-Za-z0-9_\\\\\[\]]+)\s/',
                self::FUNCTION_PHPDOC_RETURN_TYPE => '/@(?:psalm-)?return[ \t]+' . CommentAnalyzer::TYPE_REGEX . '/',
                self::FUNCTION_PHPDOC_METHOD => '/@(?:psalm-)?method[ \t]+([^\r\n]*)/',
                self::FUNCTION_PHPDOC_PARAM_TYPE => '/@(?:psalm-)?param[ \t]+' . CommentAnalyzer::TYPE_REGEX . '/',
                self::FUNCTION_PARAM_VAR => '/(\$[^ ]*)/',
                self::CATCH_VAR => '/(\$[^ ^\)]*)/',
                default => throw new UnexpectedValueException('Unrecognised regex type ' . $regex_type),
            };

        if (!preg_match(
            $regex,
            self::cutAtCharBoundary($file_contents, $start, $end - $start),
            $matches,
            PREG_OFFSET_CAPTURE,
        )) {
            return [$start, $end];
        }

        if (!isset($matches[1]) || $matches[1][1] === -1) {
            throw new LogicException(
                "Failed to match anything to 1st capturing group, "
                . "or regex doesn't contain 1st capturing group, regex type " . $regex_type,
            );
        }

        $match_start = $start + $matches[1][1];

        return [$match_start, $match_start + strlen($matches[1][0])];
    }

    /**
     * The offset after the last newline at or before $offset
     *
     * @psalm-pure
     */
    private static function getLineStart(string $file_contents, int $offset): int
    {
        $newline_pos = $offset < 0 ? false : strrpos($file_contents, "\n", $offset - strlen($file_contents));

        return $newline_pos === false ? 0 : $newline_pos + 1;
    }

    /**
     * Cuts at most $length bytes from $start without ending inside a UTF-8 character: the
     * result mb_strcut($string, $start, $length) gives for a $start on a character boundary.
     *
     * Every offset is a byte position, and a $start passed here is always a character boundary
     * (a parser position, a line start or an ASCII match), so only the end needs moving: back
     * over the continuation bytes (0b10xxxxxx) of a character the cut would split. The preview
     * end can land inside a character, when a long line is cut at selection end + 50 bytes.
     *
     * mb_strcut() itself walks the string from its start, so its cost grows with $start, and
     * cutting each location out of the whole file made analysis quadratic in the file's length.
     * This costs O($length).
     *
     * @psalm-pure
     */
    private static function cutAtCharBoundary(string $string, int $start, int $length): string
    {
        $size = strlen($string);
        $end = min($size, $start + $length);

        while ($end < $size && (ord($string[$end]) & 0xC0) === 0x80) {
            --$end;
        }

        return substr($string, $start, $end - $start);
    }

    /**
     * @psalm-mutation-free
     */
    public function getLineNumber(): int
    {
        return $this->docblock_line_number ?: $this->raw_line_number;
    }

    /**
     * @psalm-mutation-free
     */
    public function getEndLineNumber(): int
    {
        return $this->getLocatedCode()->end_line_number;
    }

    /**
     * @psalm-mutation-free
     */
    public function getSnippet(): string
    {
        return $this->getLocatedCode()->snippet;
    }

    /**
     * @psalm-mutation-free
     */
    public function getSelectedText(): string
    {
        return $this->getLocatedCode()->selected_text;
    }

    /**
     * @psalm-mutation-free
     */
    public function getColumn(): int
    {
        return $this->getLocatedCode()->column_from;
    }

    /**
     * @psalm-mutation-free
     */
    public function getEndColumn(): int
    {
        return $this->getLocatedCode()->column_to;
    }

    /**
     * @return array{0: int, 1: int}
     * @psalm-mutation-free
     */
    public function getSelectionBounds(): array
    {
        $located_code = $this->getLocatedCode();

        return [$located_code->selection_start, $located_code->selection_end];
    }

    /**
     * @return array{0: int, 1: int}
     * @psalm-mutation-free
     */
    public function getSnippetBounds(): array
    {
        $located_code = $this->getLocatedCode();

        return [$located_code->snippet_start, $located_code->snippet_end];
    }

    /**
     * @psalm-mutation-free
     */
    public function getHash(): string
    {
        return $this->file_name . ' ' . $this->raw_file_start . $this->raw_file_end;
    }

    /**
     * @psalm-mutation-free
     */
    public function getShortSummary(): string
    {
        return $this->file_name . ':' . $this->getLineNumber() . ':' . $this->getColumn();
    }
}
