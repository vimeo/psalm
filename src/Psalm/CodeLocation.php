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

    private int $end_line_number = -1;

    public int $raw_file_start;

    public int $raw_file_end;

    protected int $file_start;

    protected int $file_end;

    protected bool $single_line;

    protected int $preview_start;

    private int $preview_end = -1;

    /**
     * -1 until calculateRealLocation() is called
     */
    private int $selection_start = -1;

    private int $selection_end = -1;

    private int $column_from = -1;

    private int $column_to = -1;

    private string $snippet = '';

    private ?string $text = null;

    public ?int $docblock_start = null;

    protected ?int $docblock_line_number = null;

    private ?int $regex_type = null;

    public ?CodeLocation $previous_location = null;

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
     * fromCompactState()), whatever it computed already included. Null if it has a previous location, or is of a
     * class that may hold more.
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

        // In the order of the declarations, leaving out the file, the raw offsets and line number and the previous
        // location. Reading the properties one by one leaves this location no property table (php/php-src#10126).
        if ($this->end_line_number !== -1) {
            $state['end_line_number'] = $this->end_line_number;
        }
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
        if ($this->preview_end !== -1) {
            $state['preview_end'] = $this->preview_end;
        }
        if ($this->selection_start !== -1) {
            $state['selection_start'] = $this->selection_start;
        }
        if ($this->selection_end !== -1) {
            $state['selection_end'] = $this->selection_end;
        }
        if ($this->column_from !== -1) {
            $state['column_from'] = $this->column_from;
        }
        if ($this->column_to !== -1) {
            $state['column_to'] = $this->column_to;
        }
        if ($this->snippet !== '') {
            $state['snippet'] = $this->snippet;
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
         *     end_line_number?: int,
         *     file_start?: int,
         *     file_end?: int,
         *     single_line?: bool,
         *     preview_start?: int,
         *     preview_end?: int,
         *     selection_start?: int,
         *     selection_end?: int,
         *     column_from?: int,
         *     column_to?: int,
         *     snippet?: string,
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
        return $cloned;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     * @psalm-suppress InaccessibleProperty Mainly used for caching
     */
    private function calculateRealLocation(): void
    {
        // the text is read once for the location, which the storages share with every file reporting it
        if (\Psalm\Internal\ReadLog::$on) {
            \Psalm\Internal\ReadLog::$sources[$this->file_path] = true;
        }

        if ($this->selection_start !== -1) {
            return;
        }

        $this->selection_start = $this->file_start;
        $this->selection_end = $this->file_end + 1;

        $project_analyzer = ProjectAnalyzer::getInstance();

        $codebase = $project_analyzer->getCodebase();

        $file_contents = $codebase->getFileContents($this->file_path);

        $file_length = strlen($file_contents);

        $search_limit = $this->single_line ? $this->selection_start : $this->selection_end;

        if ($search_limit <= $file_length) {
            $preview_end = strpos(
                $file_contents,
                "\n",
                $search_limit,
            );
        } else {
            $preview_end = false;
        }

        // if the string didn't contain a newline
        if ($preview_end === false) {
            $preview_end = $this->selection_end;
        }

        $this->preview_end = $preview_end;

        if ($this->docblock_line_number) {
            // Counted back from the node's line: the doc comment need not be the node's (a closure's is on its
            // statement, and a class location is its name)
            $newline_pos = $this->file_start > 0
                ? strrpos($file_contents, "\n", $this->file_start - 1 - $file_length)
                : false;
            $line_start = $newline_pos === false ? 0 : $newline_pos + 1;

            for ($line = $this->raw_line_number; $line > $this->docblock_line_number && $line_start > 0; --$line) {
                $newline_pos = $line_start > 1
                    ? strrpos($file_contents, "\n", $line_start - 2 - $file_length)
                    : false;
                $line_start = $newline_pos === false ? 0 : $newline_pos + 1;
            }

            $line_end = strpos($file_contents, "\n", $line_start);
            $key_line = substr(
                $file_contents,
                $line_start,
                min($line_end === false ? $file_length : $line_end, $this->file_start) - $line_start,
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

            $this->selection_start = $line_start + $indentation;
            $this->selection_end = $this->selection_start + strlen($content);
        }

        if ($this->regex_type !== null) {
            $regex = match ($this->regex_type) {
                self::VAR_TYPE => '/@(?:psalm-)?var[ \t]+' . CommentAnalyzer::TYPE_REGEX . '/',
                self::FUNCTION_RETURN_TYPE => '/\\:\s+(\\??\s*[A-Za-z0-9_\\\\\[\]]+)/',
                self::FUNCTION_PARAM_TYPE => '/^(\\??\s*[A-Za-z0-9_\\\\\[\]]+)\s/',
                self::FUNCTION_PHPDOC_RETURN_TYPE => '/@(?:psalm-)?return[ \t]+' . CommentAnalyzer::TYPE_REGEX . '/',
                self::FUNCTION_PHPDOC_METHOD => '/@(?:psalm-)?method[ \t]+([^\r\n]*)/',
                self::FUNCTION_PHPDOC_PARAM_TYPE => '/@(?:psalm-)?param[ \t]+' . CommentAnalyzer::TYPE_REGEX . '/',
                self::FUNCTION_PARAM_VAR => '/(\$[^ ]*)/',
                self::CATCH_VAR => '/(\$[^ ^\)]*)/',
                default => throw new UnexpectedValueException('Unrecognised regex type ' . $this->regex_type),
            };

            $preview_snippet = self::cutAtCharBoundary(
                $file_contents,
                $this->selection_start,
                $this->selection_end - $this->selection_start,
            );

            if ($this->text) {
                $regex = '/(' . str_replace(',', ',[ ]*', preg_quote($this->text, '/')) . ')/';
            }

            if (preg_match($regex, $preview_snippet, $matches, PREG_OFFSET_CAPTURE)) {
                if (!isset($matches[1]) || $matches[1][1] === -1) {
                    throw new LogicException(
                        "Failed to match anything to 1st capturing group, "
                        . "or regex doesn't contain 1st capturing group, regex type " . $this->regex_type,
                    );
                }
                $this->selection_start = $this->selection_start + $matches[1][1];
                $this->selection_end = $this->selection_start + strlen($matches[1][0]);
            }
        }

        // reset preview start to beginning of line
        $preview_newline_pos = strrpos(
            $file_contents,
            "\n",
            min($this->preview_start, $this->selection_start) - strlen($file_contents),
        );
        $this->preview_start = $preview_newline_pos === false ? 0 : $preview_newline_pos + 1;

        $this->selection_start = max($this->preview_start, $this->selection_start);
        $this->selection_end = min($this->preview_end, $this->selection_end);

        if ($this->preview_end - $this->selection_end > 200) {
            $this->preview_end = (int)strrpos(
                $file_contents,
                "\n",
                $this->selection_end + 200 - strlen($file_contents),
            );

            // if the line is over 200 characters long
            if ($this->preview_end < $this->selection_end) {
                $this->preview_end = $this->selection_end + 50;
            }
        }

        $this->snippet = self::cutAtCharBoundary(
            $file_contents,
            $this->preview_start,
            $this->preview_end - $this->preview_start,
        );
        // text is within snippet. It's 50% faster to cut it from the snippet than from the full text
        $selection_length = $this->selection_end - $this->selection_start;
        $this->text = mb_strcut($this->snippet, $this->selection_start - $this->preview_start, $selection_length);

        // column is 1-based, relative to the start of the selection's line
        if ($file_contents !== '') {
            $selection_newline_pos = strrpos($file_contents, "\n", $this->selection_start - strlen($file_contents));
            $selection_line_start = $selection_newline_pos === false ? 0 : $selection_newline_pos + 1;
            $this->column_from = $this->selection_start - $selection_line_start + 1;
        } else {
            $this->column_from = $this->selection_start + 1;
        }

        $newlines = substr_count($this->text, "\n");

        if ($newlines) {
            $last_newline_pos = strrpos($file_contents, "\n", $this->selection_end - strlen($file_contents) - 1);
            $this->column_to = $this->selection_end - (int)$last_newline_pos;
        } else {
            $this->column_to = $this->column_from + strlen($this->text);
        }

        $this->end_line_number = $this->getLineNumber() + $newlines;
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
     * @psalm-suppress ImpureMethodCall lazily computes and caches the location
     */
    public function getEndLineNumber(): int
    {
        $this->calculateRealLocation();

        return $this->end_line_number;
    }

    /**
     * @psalm-mutation-free
     * @psalm-suppress ImpureMethodCall lazily computes and caches the location
     */
    public function getSnippet(): string
    {
        $this->calculateRealLocation();

        return $this->snippet;
    }

    /**
     * @psalm-mutation-free
     * @psalm-suppress ImpureMethodCall lazily computes and caches the location
     */
    public function getSelectedText(): string
    {
        $this->calculateRealLocation();

        return (string)$this->text;
    }

    /**
     * @psalm-mutation-free
     * @psalm-suppress ImpureMethodCall lazily computes and caches the location
     */
    public function getColumn(): int
    {
        $this->calculateRealLocation();

        return $this->column_from;
    }

    /**
     * @psalm-mutation-free
     * @psalm-suppress ImpureMethodCall lazily computes and caches the location
     */
    public function getEndColumn(): int
    {
        $this->calculateRealLocation();

        return $this->column_to;
    }

    /**
     * @return array{0: int, 1: int}
     * @psalm-mutation-free
     * @psalm-suppress ImpureMethodCall lazily computes and caches the location
     */
    public function getSelectionBounds(): array
    {
        $this->calculateRealLocation();

        return [$this->selection_start, $this->selection_end];
    }

    /**
     * @return array{0: int, 1: int}
     * @psalm-mutation-free
     * @psalm-suppress ImpureMethodCall lazily computes and caches the location
     */
    public function getSnippetBounds(): array
    {
        $this->calculateRealLocation();

        return [$this->preview_start, $this->preview_end];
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
