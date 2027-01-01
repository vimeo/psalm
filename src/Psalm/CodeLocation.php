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
use Psalm\Internal\LocationDetails;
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

    public int $raw_file_start;

    public int $raw_file_end;

    public ?int $docblock_start = null;

    /**
     * The small values of the location, packed in one property as there are millions of locations: from the lowest
     * bit, SINGLE_LINE, END_EXCLUDED, the regex type + 1 (0: none), the line in the doc comment + 1 (0: none) and
     * the raw line number + 1
     */
    protected int $position = 0;

    /**
     * What few locations have
     */
    private ?LocationDetails $details = null;

    protected const SINGLE_LINE = 1;

    /** Whether the raw end is the offset after the last character, instead of the one of that character */
    protected const END_EXCLUDED = 2;

    private const REGEX_TYPE_SHIFT = 2;
    private const REGEX_TYPE_MASK = 0b1111;
    private const COMMENT_LINE_SHIFT = 6;
    private const COMMENT_LINE_MASK = 0x1FF_FFFF;
    protected const RAW_LINE_SHIFT = 31;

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
        $attributes = $stmt->getAttributes();

        $this->raw_file_start = $attributes['startFilePos'] ?? 0;
        $this->raw_file_end = $attributes['endFilePos'] ?? 0;
        $this->file_path = $file_source->getFilePath();
        $this->file_name = $file_source->getFileName();
        $this->position = (($attributes['startLine'] ?? -1) + 1) << self::RAW_LINE_SHIFT
            | ($comment_line === null ? 0 : ($comment_line + 1) << self::COMMENT_LINE_SHIFT)
            | ($regex_type === null ? 0 : ($regex_type + 1) << self::REGEX_TYPE_SHIFT)
            | ($single_line ? self::SINGLE_LINE : 0);

        if ($previous_location !== null || $selected_text !== null) {
            $this->details = new LocationDetails($selected_text, $previous_location);
        }

        // the last doc comment, as PhpParser\Node::getDocComment() finds it
        $comments = $attributes['comments'] ?? [];
        for ($i = count($comments) - 1; $i >= 0; $i--) {
            if ($comments[$i] instanceof Doc) {
                $this->docblock_start = $comments[$i]->getStartFilePos();
                break;
            }
        }
    }

    /**
     * @psalm-mutation-free
     */
    final public function getRawLineNumber(): int
    {
        return ($this->position >> self::RAW_LINE_SHIFT) - 1;
    }

    /**
     * @psalm-mutation-free
     */
    final public function getPreviousLocation(): ?self
    {
        return $this->details?->previous_location;
    }

    /**
     * @psalm-mutation-free
     */
    private function getRegexType(): ?int
    {
        $regex_type = $this->position >> self::REGEX_TYPE_SHIFT & self::REGEX_TYPE_MASK;

        return $regex_type === 0 ? null : $regex_type - 1;
    }

    /**
     * @psalm-mutation-free
     */
    private function getCommentLine(): ?int
    {
        $comment_line = $this->position >> self::COMMENT_LINE_SHIFT & self::COMMENT_LINE_MASK;

        return $comment_line === 0 ? null : $comment_line - 1;
    }

    /**
     * The offset of the last character
     *
     * @psalm-mutation-free
     */
    private function getFileEnd(): int
    {
        return ($this->position & self::END_EXCLUDED) !== 0 ? $this->raw_file_end - 1 : $this->raw_file_end;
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
        if ($this->details?->previous_location !== null || !isset(self::COMPACT_CLASSES[static::class])) {
            return null;
        }

        $state = static::class === self::class ? [] : ['class' => static::class];

        // Reading the properties one by one leaves this location no property table (php/php-src#10126)
        if (($this->position & self::END_EXCLUDED) !== 0) {
            $state['end_excluded'] = true;
        }
        if (($this->position & self::SINGLE_LINE) !== 0) {
            $state['single_line'] = true;
        }
        if (($text = $this->details?->text) !== null) {
            $state['text'] = $text;
        }
        if ($this->docblock_start !== null) {
            $state['docblock_start'] = $this->docblock_start;
        }
        if (($comment_line = $this->getCommentLine()) !== null) {
            $state['docblock_line_number'] = $comment_line;
        }
        if (($regex_type = $this->getRegexType()) !== null) {
            $state['regex_type'] = $regex_type;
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
         *     end_excluded?: bool,
         *     single_line?: bool,
         *     text?: string,
         *     docblock_start?: int,
         *     docblock_line_number?: int,
         *     regex_type?: int,
         * } $state
         */
        $class = $state['class'] ?? self::class;

        $location = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $location->file_path = $file_path;
        $location->file_name = $file_name;
        $location->raw_file_start = $raw_file_start;
        $location->raw_file_end = $raw_file_end;
        $location->docblock_start = $state['docblock_start'] ?? null;
        $location->position = ($raw_line_number + 1) << self::RAW_LINE_SHIFT
            | (isset($state['docblock_line_number'])
                ? ($state['docblock_line_number'] + 1) << self::COMMENT_LINE_SHIFT
                : 0)
            | (isset($state['regex_type']) ? ($state['regex_type'] + 1) << self::REGEX_TYPE_SHIFT : 0)
            | (isset($state['end_excluded']) ? self::END_EXCLUDED : 0)
            | (isset($state['single_line']) ? self::SINGLE_LINE : 0);

        if (isset($state['text'])) {
            $location->details = new LocationDetails($state['text']);
        }

        return $location;
    }

    /**
     * @return static
     */
    public function setCommentLine(?int $line): self
    {
        if ($line === $this->getCommentLine()) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->position = $this->position & ~(self::COMMENT_LINE_MASK << self::COMMENT_LINE_SHIFT)
            | ($line === null ? 0 : ($line + 1) << self::COMMENT_LINE_SHIFT);
        $cloned->details = $this->details === null
            || ($this->details->text === null && $this->details->previous_location === null)
            ? null
            : new LocationDetails($this->details->text, $this->details->previous_location);
        return $cloned;
    }

    /**
     * @psalm-mutation-free
     * @psalm-suppress InaccessibleProperty, ImpurePropertyAssignment Used for caching
     */
    private function getLocatedCode(): LocatedCode
    {
        $located_code = $this->details?->located_code;

        if ($located_code === null) {
            $located_code = $this->locateCode();
            $this->details ??= new LocationDetails();
            $this->details->located_code = $located_code;
        }

        return $located_code;
    }

    /**
     * @psalm-mutation-free
     * @psalm-suppress ImpureMethodCall The contents of the file are read once
     */
    private function locateCode(): LocatedCode
    {
        $file_contents = ProjectAnalyzer::getInstance()->getCodebase()->getFileContents($this->file_path);
        $file_length = strlen($file_contents);

        $selection_start = $this->raw_file_start;
        $selection_end = $this->getFileEnd() + 1;

        $search_start = ($this->position & self::SINGLE_LINE) !== 0 ? $selection_start : $selection_end;
        $newline_pos = $search_start <= $file_length ? strpos($file_contents, "\n", $search_start) : false;
        $snippet_end = $newline_pos === false ? $selection_end : $newline_pos;

        if ($comment_line = $this->getCommentLine()) {
            [$selection_start, $selection_end] = $this->selectCommentLine($file_contents, $comment_line);
        }

        $regex_type = $this->getRegexType();

        if ($regex_type !== null) {
            [$selection_start, $selection_end] = $this->selectMatch(
                $file_contents,
                $selection_start,
                $selection_end,
                $regex_type,
            );
        }

        $snippet_start = self::getLineStart($file_contents, min($this->docblock_start ?: $this->raw_file_start, $selection_start));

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
        $line_start = self::getLineStart($file_contents, $this->raw_file_start - 1);

        for ($line = $this->getRawLineNumber(); $line > $comment_line && $line_start > 0; --$line) {
            $line_start = self::getLineStart($file_contents, $line_start - 2);
        }

        $line_end = strpos($file_contents, "\n", $line_start);
        $key_line = substr(
            $file_contents,
            $line_start,
            min($line_end === false ? strlen($file_contents) : $line_end, $this->raw_file_start) - $line_start,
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
        $text = $this->details?->text;
        $regex = $text
            ? '/(' . str_replace(',', ',[ ]*', preg_quote($text, '/')) . ')/'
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
        return $this->getCommentLine() ?: $this->getRawLineNumber();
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
