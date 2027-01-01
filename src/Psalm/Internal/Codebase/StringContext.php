<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Expr;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ConcatAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Type\TaintKind;

use function ctype_alnum;
use function ctype_alpha;
use function ord;
use function preg_match;
use function preg_match_all;
use function preg_split;
use function str_contains;
use function strcspn;
use function strlen;
use function strpbrk;
use function strspn;
use function strtolower;
use function substr;
use function substr_compare;

use const PREG_OFFSET_CAPTURE;
use const PREG_SPLIT_DELIM_CAPTURE;

/**
 * Where the text known of a string ends, for the values embedded after it: inside or outside the quotes of SQL, where
 * in HTML markup, and whether after a literal `?` or `#`. An escaping function only makes a value safe for some
 * positions: what real_escape_string() returns is only safe in SQL quotes, what htmlspecialchars() returns can still
 * end an unquoted attribute value, or be a `javascript:` URL.
 *
 * A string whose start is literal text starts outside SQL quotes, in HTML text. A value embedded in it is taken to
 * change neither (an escaped value has no quote or `<`), except that it ends the scheme of a URL. Where the text is not
 * known, nothing is: a start tag in the text after it tells where in HTML markup the string is again.
 *
 * A `?` or `#` ends the host and the path of a URL whatever comes before it, so a value embedded after a literal one
 * can't choose where a redirect sends the client (`redirect` taint), or be a `..` segment of the path (`url_path`
 * taint). It may still choose the server a request is sent to (`ssrf` taint): the `/resource=` of a
 * `php://filter/read=...?` stream, or the next URL of the space-separated list ldap_connect() takes, can follow it.
 *
 * @internal
 * @psalm-immutable
 */
final readonly class StringContext
{
    private const SQL_OUTSIDE = 0;
    private const SQL_SINGLE_QUOTED = 1;
    private const SQL_DOUBLE_QUOTED = 2;
    private const SQL_BACKTICKED = 3;

    private const HTML_TEXT = 0;
    private const HTML_COMMENT = 1;
    private const HTML_END_TAG = 2;
    private const HTML_TAG = 3;
    private const HTML_ATTRIBUTE_NAME = 4;
    private const HTML_AFTER_ATTRIBUTE_NAME = 5;
    private const HTML_BEFORE_VALUE = 6;
    private const HTML_UNQUOTED_VALUE = 7;
    private const HTML_SINGLE_QUOTED_VALUE = 8;
    private const HTML_DOUBLE_QUOTED_VALUE = 9;

    /** The states in a start tag, outside quotes, that a space makes ready for another attribute */
    private const HTML_BETWEEN_ATTRIBUTES = [
        self::HTML_TAG => true,
        self::HTML_ATTRIBUTE_NAME => true,
        self::HTML_AFTER_ATTRIBUTE_NAME => true,
        self::HTML_UNQUOTED_VALUE => true,
    ];

    /** The attribute after branches naming different ones, and the start of its name when more text can follow */
    private const UNKNOWN_ATTRIBUTE = '?';

    /**
     * the scheme of a URL value: decided (a path, a query, or a scheme of SAFE_SCHEMES), not started, started by the
     * characters known so far, in a character reference (`&#106;`), which an attribute value decodes to a character
     * that may be part of a scheme, decided to be a scheme that may run code (`javascript:`, `data:`), or open with
     * characters that aren't known (a value embedded before, or literals ending in different places)
     */
    private const SCHEME_DECIDED = 0;
    private const SCHEME_NOT_STARTED = 1;
    private const SCHEME_STARTED = 2;
    private const SCHEME_IN_REFERENCE = 3;
    private const SCHEME_RUNNING_CODE = 4;
    private const SCHEME_UNKNOWN = 5;

    /** The schemes a browser doesn't run code for */
    private const SAFE_SCHEMES = [
        'http' => true,
        'https' => true,
        'ftp' => true,
        'ftps' => true,
        'mailto' => true,
        'tel' => true,
        'sms' => true,
    ];

    private const HTML_WHITESPACE = " \t\n\r\x0C";

    /**
     * The attributes of each tag whose URL runs code with the `javascript:` scheme: when a link is followed or a form
     * is sent, or when a frame loads it. In an image, a script or a stylesheet, it doesn't.
     */
    private const SCRIPT_URL_ATTRIBUTES = [
        'a' => ['href' => true, 'xlink:href' => true],
        'area' => ['href' => true],
        'form' => ['action' => true],
        'button' => ['formaction' => true],
        'input' => ['formaction' => true],
        'iframe' => ['src' => true],
        'frame' => ['src' => true],
    ];

    /**
     * @psalm-mutation-free
     */
    private function __construct(
        private ?int $sql,
        private ?int $html,
        private string $tag = '',
        private string $attribute = '',
        private int $scheme = self::SCHEME_DECIDED,
        private bool $after_query = false,
        /** the characters of the scheme started so far, lowercase */
        private string $scheme_start = '',
        /** whether a URL-encoded value embedded here can't be a server (see isUrlQueryValue()) */
        private bool $is_query_value = false,
    ) {
    }

    /**
     * @psalm-pure
     */
    public static function getUnknown(): self
    {
        return new self(null, null);
    }

    /**
     * After each of the literal strings $values, which start a string
     *
     * @param list<string> $values
     * @psalm-pure
     */
    public static function getForLiterals(array $values): self
    {
        return (new self(self::SQL_OUTSIDE, self::HTML_TEXT))->afterLiterals($values);
    }

    /**
     * Where $expr, already analyzed, ends
     *
     * @psalm-mutation-free
     */
    public static function getForExpression(StatementsAnalyzer $statements_analyzer, Expr $expr): self
    {
        $type = $statements_analyzer->node_data->getType($expr);

        if ($type && $type->allStringLiterals()) {
            return self::getForLiterals(ConcatAnalyzer::getLiteralValues($type));
        }

        // the end of a concatenation or of an interpolated string, recorded when it was analyzed
        return $statements_analyzer->node_data->getStringContext($expr) ?? self::getUnknown();
    }

    /**
     * The places where a sprintf() format puts the values it formats as strings, by index of their argument (1 for
     * the first value), with any of $formats: a value formatted twice is in both. With $values_in_array (vsprintf()),
     * they are all in argument 1, whose only context is what these places have in common.
     *
     * @param list<string> $formats
     * @return array<int, non-empty-list<self>>
     * @psalm-pure
     */
    public static function getForFormatArguments(array $formats, bool $values_in_array): array
    {
        $contexts = [];

        foreach ($formats as $format) {
            $parts = preg_split(
                '~(%(?:\d+\$)?(?:[-+ 0]|\'.)*\d*(?:\.\d*)?[bcdeEfFgGhHosuxX%]?)~s',
                $format,
                -1,
                PREG_SPLIT_DELIM_CAPTURE,
            ) ?: [];

            $context = new self(self::SQL_OUTSIDE, self::HTML_TEXT);
            $next_arg = 1;

            foreach ($parts as $offset => $part) {
                if ($offset % 2 === 0 || $part === '%%') {
                    $context = $context->afterLiteral($offset % 2 === 0 ? $part : '%');

                    continue;
                }

                // `*` width or precision, taken from an argument, or an invalid conversion
                if (!preg_match('~^%(?:(\d+)\$)?.*([bcdeEfFgGhHosuxX])$~s', $part, $matches)) {
                    return [];
                }

                $arg = $matches[1] !== '' ? (int) $matches[1] : $next_arg++;

                // a number is safe anywhere
                if ($matches[2] === 's' || $matches[2] === 'c') {
                    if ($values_in_array) {
                        $contexts[1] = [isset($contexts[1]) ? $contexts[1][0]->merge($context) : $context];
                    } else {
                        $contexts[$arg][] = $context;
                    }
                }

                $context = $context->afterValue();
            }
        }

        return $contexts;
    }

    /**
     * Where the string ends once $expr, already analyzed, is embedded here
     *
     * @psalm-mutation-free
     */
    public function afterExpression(StatementsAnalyzer $statements_analyzer, Expr $expr): self
    {
        $type = $statements_analyzer->node_data->getType($expr);

        if ($type && $type->allStringLiterals()) {
            return $this->afterLiterals(ConcatAnalyzer::getLiteralValues($type));
        }

        return $this->afterValue();
    }

    /**
     * Where the string ends once any of $values is embedded here: where they all end, as far as they agree
     *
     * @param list<string> $values
     * @psalm-mutation-free
     */
    public function afterLiterals(array $values): self
    {
        $context = null;

        foreach ($values as $value) {
            $after = $this->afterLiteral($value);
            $context = $context === null ? $after : $context->merge($after);
        }

        return $context ?? $this;
    }

    /**
     * Where the string ends once a value that isn't literal is embedded here
     *
     * @psalm-mutation-free
     */
    public function afterValue(): self
    {
        // the scheme is only open before and in the value of an attribute
        if ($this->scheme === self::SCHEME_DECIDED || $this->scheme === self::SCHEME_RUNNING_CODE) {
            return $this->is_query_value
                ? new self(
                    $this->sql,
                    $this->html,
                    $this->tag,
                    $this->attribute,
                    $this->scheme,
                    $this->after_query,
                    $this->scheme_start,
                )
                : $this;
        }

        return new self(
            $this->sql,
            $this->html === self::HTML_BEFORE_VALUE ? self::HTML_UNQUOTED_VALUE : $this->html,
            $this->tag,
            $this->attribute,
            self::SCHEME_UNKNOWN,
            $this->after_query,
        );
    }

    /**
     * The taints a value embedded here loses: SQL syntax outside quotes, unless the value is known to be outside
     * SQL quotes. Where that isn't known, the escaping of the value is trusted.
     *
     * @psalm-mutation-free
     */
    public function getRemovedTaints(): int
    {
        return $this->sql === self::SQL_OUTSIDE || $this->sql === self::SQL_BACKTICKED
            ? 0
            : TaintKind::INPUT_SQL_UNQUOTED;
    }

    /**
     * The taints a value embedded here loses while it stays here (see TaintShadows): after a literal `?` or `#`, the
     * host and the path of a URL. Text put before the string doesn't move them, but a builtin cutting it can.
     *
     * @psalm-mutation-free
     */
    public function getPositionRemovedTaints(): int
    {
        return $this->after_query
            ? TaintKind::INPUT_REDIRECT | TaintKind::INPUT_URL_PATH | TaintKind::SHADOW_REDIRECT_HOST
            : 0;
    }

    /**
     * Whether a URL-encoded value embedded here can't choose the server a URL is sent to, whatever the start of the URL
     * is: a literal `?` or `#` is before it, and no other server can start since the last `=`, `&`, `?` or `#`. One can
     * after `?a=b/resource=http://`, which `php://filter` reads, in the list `ldap_connect()` takes
     * (`ldap://a/??sub ldap://`), or after text that isn't known.
     *
     * @psalm-mutation-free
     */
    public function isUrlQueryValue(): bool
    {
        return $this->is_query_value;
    }

    /**
     * The shadows a value embedded here gets back for its sinks (see TaintShadows): after a scheme running code, or
     * text that isn't known, a start of the value's own fixing its scheme no longer keeps it from being code
     *
     * @psalm-mutation-free
     */
    public function getPositionRestoredTaints(): int
    {
        return $this->scheme === self::SCHEME_RUNNING_CODE || $this->scheme === self::SCHEME_UNKNOWN
            ? TaintKind::SHADOW_URL_SCHEME
            : 0;
    }

    /**
     * The taints a value embedded here is a sink for: what ends an unquoted attribute value, and in a URL running
     * code, a scheme such as `javascript:`
     *
     * @psalm-mutation-free
     */
    public function getSinkTaints(): int
    {
        $taints = 0;

        if ($this->html === self::HTML_BEFORE_VALUE || $this->html === self::HTML_UNQUOTED_VALUE) {
            $taints |= TaintKind::INPUT_HTML_ATTRIBUTE;
        }

        if ($this->scheme !== self::SCHEME_DECIDED
            && isset(self::SCRIPT_URL_ATTRIBUTES[$this->tag][$this->attribute])
        ) {
            $taints |= TaintKind::INPUT_URL_SCHEME;
        }

        return $taints;
    }

    /**
     * The attribute whose value the string ends in, if any
     *
     * @psalm-mutation-free
     */
    public function getAttribute(): string
    {
        return $this->attribute;
    }

    /**
     * Where the string ends when it can end here or at $other. In the same start tag, the same place in two attributes
     * is kept, in an unknown attribute, and two different places outside quotes are both ready for the next attribute.
     *
     * @psalm-mutation-free
     */
    public function merge(self $other): self
    {
        $same_tag = $this->tag === $other->tag;
        $same_html = $same_tag && $this->html === $other->html;
        $between_attributes = $same_tag
            && !$same_html
            && $this->html !== null
            && $other->html !== null
            && isset(self::HTML_BETWEEN_ATTRIBUTES[$this->html], self::HTML_BETWEEN_ATTRIBUTES[$other->html]);
        $same_scheme = $this->scheme === $other->scheme && $this->scheme_start === $other->scheme_start;

        return new self(
            $this->sql === $other->sql ? $this->sql : null,
            match (true) {
                $same_html => $this->html,
                $between_attributes => self::HTML_AFTER_ATTRIBUTE_NAME,
                default => null,
            },
            $same_html || $between_attributes ? $this->tag : '',
            match (true) {
                !$same_html && !$between_attributes => '',
                $this->attribute === $other->attribute => $this->attribute,
                default => self::UNKNOWN_ATTRIBUTE,
            },
            match (true) {
                !$same_html => self::SCHEME_DECIDED,
                $same_scheme => $this->scheme,
                $this->scheme === self::SCHEME_RUNNING_CODE, $other->scheme === self::SCHEME_RUNNING_CODE
                    => self::SCHEME_RUNNING_CODE,
                default => self::SCHEME_UNKNOWN,
            },
            $this->after_query && $other->after_query,
            $same_html && $same_scheme ? $this->scheme_start : '',
            $this->is_query_value && $other->is_query_value,
        );
    }

    /**
     * @psalm-mutation-free
     */
    private function afterLiteral(string $text): self
    {
        $after_query = $this->after_query || strpbrk($text, '?#') !== false;
        $is_query_value = $this->is_query_value;

        if (preg_match('~[=&?#/\\\\@,\s](?=[^=&?#/\\\\@,\s]*+$)~D', $text, $matches) === 1) {
            $is_query_value = $after_query && str_contains('=&?#', $matches[0]);
        }

        return $this->afterHtml($text, $this->afterSql($text), $after_query, $is_query_value);
    }

    /**
     * @psalm-mutation-free
     */
    private function afterSql(string $text): ?int
    {
        $state = $this->sql;

        if ($state === null) {
            return null;
        }

        for ($i = 0, $length = strlen($text); $i < $length; $i++) {
            $char = $text[$i];

            if ($state === self::SQL_OUTSIDE) {
                $state = match ($char) {
                    "'" => self::SQL_SINGLE_QUOTED,
                    '"' => self::SQL_DOUBLE_QUOTED,
                    '`' => self::SQL_BACKTICKED,
                    default => self::SQL_OUTSIDE,
                };
            } elseif ($state === self::SQL_BACKTICKED) {
                if ($char === '`') {
                    $state = self::SQL_OUTSIDE;
                }
            } elseif ($char === '\\') {
                $i++;
            } elseif ($char === ($state === self::SQL_SINGLE_QUOTED ? "'" : '"')) {
                $state = self::SQL_OUTSIDE;
            }
        }

        return $state;
    }

    /**
     * @psalm-mutation-free
     */
    private function afterHtml(string $text, ?int $sql, bool $after_query, bool $is_query_value): self
    {
        $state = $this->html;
        $tag = $this->tag;
        $attribute = $this->attribute;
        $scheme = $this->scheme;
        $scheme_start = $this->scheme_start;
        $i = 0;

        // where the markup is isn't known: from the last start tag on, it is
        if ($state === null) {
            $count = (int) preg_match_all('/<[a-zA-Z]/', $text, $matches, PREG_OFFSET_CAPTURE);
            $last_tag_start = $matches[0][$count - 1][1] ?? null;

            if ($last_tag_start === null) {
                return new self($sql, null, '', '', self::SCHEME_DECIDED, $after_query, '', $is_query_value);
            }

            $state = self::HTML_TEXT;
            $i = $last_tag_start;
        }

        for ($length = strlen($text); $i < $length; $i++) {
            $char = $text[$i];
            $is_whitespace = strpbrk($char, self::HTML_WHITESPACE) !== false;

            switch ($state) {
                case self::HTML_TEXT:
                    $i += strcspn($text, '<', $i);

                    if ($i === $length) {
                        break;
                    }

                    if (substr_compare($text, '<!--', $i, 4) === 0) {
                        $state = self::HTML_COMMENT;
                        $i += 3;
                    } elseif (($text[$i + 1] ?? '') === '/') {
                        $state = self::HTML_END_TAG;
                    } elseif (ctype_alpha($text[$i + 1] ?? '')) {
                        $name_length = strspn(
                            $text,
                            'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789:-',
                            $i + 1,
                        );
                        $tag = strtolower(substr($text, $i + 1, $name_length));
                        $state = self::HTML_TAG;
                        $i += $name_length;
                    }

                    break;

                case self::HTML_COMMENT:
                    if (substr_compare($text, '-->', $i, 3) === 0) {
                        $state = self::HTML_TEXT;
                        $i += 2;
                    }

                    break;

                case self::HTML_END_TAG:
                    if ($char === '>') {
                        $state = self::HTML_TEXT;
                    }

                    break;

                case self::HTML_TAG:
                case self::HTML_ATTRIBUTE_NAME:
                case self::HTML_AFTER_ATTRIBUTE_NAME:
                    if ($char === '>') {
                        $state = self::HTML_TEXT;
                    } elseif ($char === '/') {
                        $state = self::HTML_TAG;
                    } elseif ($char === '=' && $state !== self::HTML_TAG) {
                        $state = self::HTML_BEFORE_VALUE;
                        $scheme = self::SCHEME_NOT_STARTED;
                        $scheme_start = '';
                    } elseif (!$is_whitespace) {
                        $attribute = ($state === self::HTML_ATTRIBUTE_NAME ? $attribute : '') . strtolower($char);
                        $state = self::HTML_ATTRIBUTE_NAME;
                    } elseif ($state === self::HTML_ATTRIBUTE_NAME) {
                        $state = self::HTML_AFTER_ATTRIBUTE_NAME;
                    }

                    break;

                case self::HTML_BEFORE_VALUE:
                    if ($char === '"' || $char === "'") {
                        $state = $char === '"' ? self::HTML_DOUBLE_QUOTED_VALUE : self::HTML_SINGLE_QUOTED_VALUE;
                    } elseif ($char === '>') {
                        $state = self::HTML_TEXT;
                    } elseif (!$is_whitespace) {
                        $state = self::HTML_UNQUOTED_VALUE;
                        [$scheme, $scheme_start] = self::afterSchemeCharacter($scheme, $scheme_start, $char);
                    }

                    break;

                case self::HTML_UNQUOTED_VALUE:
                    if ($is_whitespace) {
                        $state = self::HTML_TAG;
                    } elseif ($char === '>') {
                        $state = self::HTML_TEXT;
                    } else {
                        [$scheme, $scheme_start] = self::afterSchemeCharacter($scheme, $scheme_start, $char);
                    }

                    break;

                default:
                    if ($char === ($state === self::HTML_DOUBLE_QUOTED_VALUE ? '"' : "'")) {
                        $state = self::HTML_TAG;
                    } else {
                        [$scheme, $scheme_start] = self::afterSchemeCharacter($scheme, $scheme_start, $char);
                    }
            }
        }

        // the states from HTML_BEFORE_VALUE on are those of an attribute value
        if ($state < self::HTML_BEFORE_VALUE) {
            $scheme = self::SCHEME_DECIDED;
            $scheme_start = '';
        }

        return new self($sql, $state, $tag, $attribute, $scheme, $after_query, $scheme_start, $is_query_value);
    }

    /**
     * Whether a URL starting with $start has a scheme the value after it can't choose, and that doesn't run code:
     * `https://`, a path, a query... but not `javascript:`
     *
     * @psalm-pure
     */
    public static function fixesUrlScheme(string $start): bool
    {
        $scheme = self::SCHEME_NOT_STARTED;
        $scheme_start = '';

        for ($i = 0, $length = strlen($start); $i < $length; $i++) {
            if ($scheme === self::SCHEME_DECIDED || $scheme === self::SCHEME_RUNNING_CODE) {
                break;
            }

            [$scheme, $scheme_start] = self::afterSchemeCharacter($scheme, $scheme_start, $start[$i]);
        }

        return $scheme === self::SCHEME_DECIDED;
    }

    /**
     * Browsers drop the whitespace and control characters a URL starts with, and the tabs and line breaks in it: a
     * scheme is letters, then letters, digits, `+`, `-` or `.`, up to a `:`. Only SAFE_SCHEMES decide it: after any
     * other scheme, what follows may be code. In an attribute value, a character reference (`&#106;`, `&colon;`) is
     * decoded first, to any character: it leaves the scheme open, and the character ending it is read as if after a
     * letter. A character that isn't ASCII leaves it open too: a builtin may map it to a letter
     * (`mb_strtoupper('ſ')` is `S`) or drop it (`mb_trim()`), keeping what follows at the start.
     *
     * @return array{int, string} the scheme, and the characters of the scheme started so far
     * @psalm-pure
     */
    private static function afterSchemeCharacter(int $scheme, string $scheme_start, string $char): array
    {
        if ($scheme === self::SCHEME_DECIDED
            || $scheme === self::SCHEME_RUNNING_CODE
            || $char === "\t"
            || $char === "\n"
            || $char === "\r"
        ) {
            return [$scheme, $scheme_start];
        }

        if ($char === '&') {
            return [self::SCHEME_IN_REFERENCE, $scheme_start . $char];
        }

        if (ord($char) >= 0x80) {
            return [$scheme === self::SCHEME_UNKNOWN ? $scheme : self::SCHEME_STARTED, $scheme_start . $char];
        }

        if ($scheme === self::SCHEME_IN_REFERENCE) {
            if (ctype_alnum($char) || $char === '#') {
                return [$scheme, $scheme_start . $char];
            }

            if ($char === ';') {
                return [self::SCHEME_STARTED, $scheme_start . $char];
            }

            $scheme = self::SCHEME_STARTED;
        }

        $is_scheme_character = ctype_alnum($char) || $char === '+' || $char === '-' || $char === '.';

        if ($scheme === self::SCHEME_NOT_STARTED) {
            if (ord($char) <= 0x20) {
                return [$scheme, $scheme_start];
            }

            return ctype_alpha($char) ? [self::SCHEME_STARTED, strtolower($char)] : [self::SCHEME_DECIDED, ''];
        }

        // what is before may be nothing, or end with letters: only another character than these decides
        if ($scheme === self::SCHEME_UNKNOWN && (ord($char) <= 0x20 || $is_scheme_character)) {
            return [$scheme, $scheme_start];
        }

        if ($scheme === self::SCHEME_STARTED && $is_scheme_character) {
            return [self::SCHEME_STARTED, $scheme_start . strtolower($char)];
        }

        if ($char === ':') {
            return $scheme === self::SCHEME_STARTED && isset(self::SAFE_SCHEMES[$scheme_start])
                ? [self::SCHEME_DECIDED, '']
                : [self::SCHEME_RUNNING_CODE, ''];
        }

        return [self::SCHEME_DECIDED, ''];
    }
}
