<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Internal\Codebase\StringContext;
use Psalm\Type\TaintKind;

use function array_map;
use function chr;
use function count;
use function count_chars;
use function ctype_alnum;
use function ctype_digit;
use function ctype_xdigit;
use function hexdec;
use function implode;
use function in_array;
use function ord;
use function preg_match;
use function range;
use function str_contains;
use function strcspn;
use function strlen;
use function strpbrk;
use function strpos;
use function strrpos;
use function strspn;
use function strtolower;
use function strtoupper;
use function substr;

/**
 * The characters a string can hold once it matches a regular expression anchored at both ends, such as
 * `/^[a-z0-9_-]+$/`, and the taints such a string can't carry. Only a simple subset of the PCRE syntax is understood:
 * literals, classes, `.`, the `\d`, `\w` and `\s` escapes, groups of alternatives and quantifiers. Any other pattern
 * says nothing.
 *
 * @internal
 * @psalm-capabilities read-props|write-this-props|write-refs
 */
final class PatternCharacters
{
    /**
     * The characters each taint needs: a string holding none of them can't carry it. A taint missing here isn't
     * removed by any pattern (the callable name `system` or the host `evil.example` need only letters and dots).
     */
    private const TAINT_CHARACTERS = [
        TaintKind::INPUT_HTML => '<>',
        TaintKind::INPUT_HAS_QUOTES => '\'"`',
        TaintKind::INPUT_LDAP => "*()\\,+\"<>;=\0",
        // whitespace makes an unquoted predicate `1 or 1`
        TaintKind::INPUT_XPATH => "'\"[]()=|*@/:<>!$, \t\n\r\x0B\x0C",
        TaintKind::INPUT_XPATH_LITERAL => '\'"',
        // `..` is the parent directory wherever the path puts it
        TaintKind::INPUT_FILE => "/\\.\0",
        // `data:,code` needs a colon only
        TaintKind::INPUT_INCLUDE => "/\\.\0:",
        TaintKind::INPUT_UNSERIALIZE => ':',
        TaintKind::INPUT_URL_COMPONENT => "/?&#%=;+\\ ",
        // a URL path resolves `%2e` as a dot, so `%2e%2e` is a `..` segment too
        TaintKind::INPUT_URL_PATH => '.%',
        TaintKind::INPUT_HEADER => "\r\n",
        TaintKind::INPUT_COOKIE => ";,= \r\n",
        TaintKind::INPUT_HTML_ATTRIBUTE => " \t\n\r\x0C>",
        TaintKind::INPUT_URL_SCHEME => ':',
    ];

    /**
     * The taints a newline can carry even as the last character, which `$` lets a string end with
     */
    private const TAINTS_OF_A_TRAILING_NEWLINE = TaintKind::INPUT_HEADER | TaintKind::INPUT_COOKIE;

    /**
     * The characters every URL parser keeps in a path segment as they are, apart from the dot: no whitespace or control
     * character a parser strips, no `;` some servers end a segment with (`..;x`), no `/`, `\`, `?`, `#` or `%`, and
     * no byte of a multibyte character
     */
    public const URL_SEGMENT_CHARACTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_~-';

    /**
     * The characters a value can hold and still be no SQL or shell syntax: a word, a number, a dotted name; for a
     * shell argument, a path too. A trailing newline ends a shell command.
     */
    private const SQL_SAFE_CHARACTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_.';
    private const SHELL_SAFE_CHARACTERS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_.,:/=+@%';

    /** the bytes the pattern matches so far, some of them several times */
    private string $chars = '';

    private int $offset = 0;

    /** whether every string the pattern matches holds a character of URL_SEGMENT_CHARACTERS */
    private bool $holds_segment_character = false;

    /**
     * @psalm-capabilities read-props
     */
    private function __construct(
        private readonly string $body,
        private readonly bool $case_insensitive,
        private readonly bool $dot_all,
        private readonly bool $unicode,
        private readonly bool $has_top_level_alternatives = false,
    ) {
    }

    /**
     * The taints a string matching $pattern can't carry: none if the analysis can't tell which characters it holds
     *
     * @psalm-pure
     */
    public static function getTaintsRemoved(string $pattern): int
    {
        $characters = self::getCharacters($pattern);

        if ($characters === null) {
            return 0;
        }

        [$chars, $trailing_newline] = $characters;

        $removed_taints = self::getTaintsNotIn($chars);

        if ($trailing_newline) {
            $removed_taints &= ~self::TAINTS_OF_A_TRAILING_NEWLINE;
        }

        if (self::holdsOnly($chars, self::SQL_SAFE_CHARACTERS)) {
            $removed_taints |= TaintKind::INPUT_SQL | TaintKind::INPUT_SQL_UNQUOTED;
        }

        if (!$trailing_newline && self::isShellArgument($chars)) {
            $removed_taints |= TaintKind::INPUT_SHELL;
        }

        return $removed_taints;
    }

    /**
     * The taints that need a character a string holding only $characters doesn't have
     *
     * @psalm-pure
     */
    public static function getTaintsNotIn(string $characters): int
    {
        $removed_taints = 0;

        foreach (self::TAINT_CHARACTERS as $taint => $needed) {
            if (strcspn($needed, $characters) === strlen($needed)) {
                $removed_taints |= $taint;
            }
        }

        return $removed_taints;
    }

    /**
     * Whether a string holding only $characters is no shell syntax
     *
     * @psalm-pure
     */
    public static function isShellArgument(string $characters): bool
    {
        return self::holdsOnly($characters, self::SHELL_SAFE_CHARACTERS);
    }

    /**
     * The same as getTaintsNotIn() for a text nobody checked, with `sql`. It keeps:
     * - `html` if it can be code or an attribute, for which a script or a tag needs no `<` or quote: `alert(1)`,
     *   `onclick=a`, `&#40;`;
     * - `url_scheme` if a browser can read other characters in it: `&colon;` in an attribute, `%28` in a
     *   `javascript:` URL;
     * - `header` if it can be a whole header (`Location: //evil.example`);
     * - `shell`, as it can be the program that is run: only a number can't.
     *
     * @psalm-pure
     */
    public static function getTaintsOfTextNotIn(string $characters): int
    {
        $kept_taints = (strpbrk($characters, '(=&') === false ? 0 : TaintKind::INPUT_HTML)
            | (strpbrk($characters, '&%') === false ? 0 : TaintKind::INPUT_URL_SCHEME)
            | (str_contains($characters, ':') ? TaintKind::INPUT_HEADER : 0);

        return (self::getTaintsNotIn($characters) & ~$kept_taints)
            | (strpbrk($characters, '\'"`\\') === false ? TaintKind::INPUT_SQL : 0)
            | (self::holdsOnly($characters, self::SQL_SAFE_CHARACTERS) ? TaintKind::INPUT_SQL_UNQUOTED : 0)
            | (self::holdsOnly($characters, '0123456789') ? TaintKind::INPUT_SHELL : 0);
    }

    /**
     * The taints what $pattern matches in a string, and so any group of it, can't carry: none if the analysis can't
     * tell which characters it holds
     *
     * @psalm-pure
     */
    public static function getTaintsNotInMatches(string $pattern): int
    {
        // an anchor matches no character, with m neither
        $split = self::splitDelimiters($pattern, 'iumsDUSA');

        if ($split === null) {
            return 0;
        }

        [$body, $modifiers] = $split;
        $start = ($body[0] ?? '') === '^' ? 1 : 0;
        $end = strlen($body);

        if (substr($body, -1) === '$' && !self::isEscaped($body, $end - 1)) {
            $end--;
        }

        $matcher = new self(
            substr($body, $start, $end - $start),
            str_contains($modifiers, 'i'),
            str_contains($modifiers, 's'),
            str_contains($modifiers, 'u'),
            true,
        );

        return $matcher->parseAlternatives(false) && $matcher->offset === strlen($matcher->body)
            ? self::getTaintsOfTextNotIn($matcher->chars)
            : 0;
    }

    /**
     * The bytes a string in which $pattern matches nothing can hold, for a pattern that only consists of a class: all
     * but those of the class, or those a negated class (`[^a-z]`, `\W`) lists. Null for any other pattern, among which
     * those PHP refuses, as `/[^a-z/]/`, whose delimiter ends it, or a null byte before PHP 8.2: they match nothing in
     * any string.
     *
     * @psalm-pure
     */
    public static function getCharactersOfTextWithout(string $pattern): ?string
    {
        $split = self::splitDelimiters($pattern, 'iumsDUS');

        if ($pattern === '' || $split === null || str_contains($pattern, "\0") || @preg_match($pattern, '') === false) {
            return null;
        }

        [$body, $modifiers] = $split;
        $start = substr($body, 0, 2);
        $is_negated = $start === '[^' || in_array($start, ['\\D', '\\W', '\\S'], true);

        if ($start === '[^') {
            // the class that isn't negated
            $body = (($body[2] ?? '') === '^' ? '[\\' : '[') . substr($body, 2);
        } elseif ($is_negated) {
            $body = strtolower($start) . substr($body, 2);
        } elseif (($body[0] ?? '') !== '[' || preg_match('/\\\\[DWS]/', $body) === 1) {
            // `[\W]` is read as if it held every character
            return null;
        }

        $is_unicode = str_contains($modifiers, 'u');
        $matcher = new self($body, str_contains($modifiers, 'i'), str_contains($modifiers, 's'), $is_unicode);

        // `[^a-z]{2,}` lets a single character pass
        if (!$matcher->parseAtom()
            || $matcher->parseQuantifier() !== 1
            || $matcher->offset !== strlen($matcher->body)
        ) {
            return null;
        }

        return $is_negated
            ? $matcher->chars
            : count_chars($matcher->chars, 4) . ($is_unicode ? self::getBytes(128, 255) : '');
    }

    /**
     * The taints a string matching $pattern can't carry as long as it stays whole. One of dots and
     * URL_SEGMENT_CHARACTERS only, holding one of these at least, is no `.` or `..` segment of a URL path, nor makes
     * one with what is put before or after it: the segment it is in holds that character, which no URL parser removes
     * (`url_path`). A part cut out of it (`substr()`, `rtrim()`) can be one, so these taints keep their shadows (see
     * TaintShadows): a builtin cutting the string gives them back.
     *
     * @psalm-pure
     */
    public static function getTaintsRemovedWhileWhole(string $pattern): int
    {
        $characters = self::getCharacters($pattern);

        if ($characters === null) {
            return 0;
        }

        [$chars, , $holds_segment_character] = $characters;

        return $holds_segment_character && self::holdsOnly($chars, self::URL_SEGMENT_CHARACTERS . '.')
            ? TaintKind::INPUT_URL_PATH
            : 0;
    }

    /**
     * The taints a string matching $pattern can't carry because of how the pattern makes it start: a pattern such as
     * `~^https?://~` or `~^/~` fixes the scheme of a URL. Only literals, `x?` and a first group of alternatives
     * (`^(?:https|mailto):`) are understood.
     *
     * @psalm-pure
     */
    public static function getTaintsRemovedByStart(string $pattern): int
    {
        $anchored = self::splitAnchoredAtStart($pattern);

        if ($anchored === null) {
            return 0;
        }

        [$body, , $offset] = $anchored;

        // `^a|b` is `(^a)|b`: only its first alternative is anchored
        if (self::hasTopLevelAlternative($body)) {
            return 0;
        }

        $starts = [''];

        if (($body[$offset] ?? '') === '(') {
            $offset += substr($body, $offset, 3) === '(?:' ? 3 : 1;
            $alternatives = [];

            do {
                $alternative = self::getLiteralStarts($body, $offset);

                if ($alternative === null) {
                    return 0;
                }

                [$alternative_starts, $offset] = $alternative;
                $alternatives = [...$alternatives, ...$alternative_starts];
                $separator = $body[$offset++] ?? '';
            } while ($separator === '|');

            // a group that can be left out, or repeated, starts with anything
            if ($separator !== ')' || in_array($body[$offset] ?? '', ['?', '*', '+', '{'], true)) {
                return 0;
            }

            $starts = $alternatives;
        }

        $rest = self::getLiteralStarts($body, $offset);

        if ($rest === null) {
            return 0;
        }

        foreach ($starts as $start) {
            foreach ($rest[0] as $end_of_start) {
                if (!StringContext::fixesUrlScheme($start . $end_of_start)) {
                    return 0;
                }
            }
        }

        return TaintKind::INPUT_URL_SCHEME;
    }

    /**
     * Whether $body has a `|` outside any group or class; `\Q...\E` isn't understood, so it counts as one
     *
     * @psalm-pure
     */
    private static function hasTopLevelAlternative(string $body): bool
    {
        $depth = 0;

        for ($offset = 0, $length = strlen($body); $offset < $length; $offset++) {
            $char = $body[$offset];

            if ($char === '\\') {
                if (($body[$offset + 1] ?? '') === 'Q') {
                    return true;
                }

                $offset++;
            } elseif ($char === '[') {
                // a `]` right after `[` or `[^` is a literal
                $offset += ($body[$offset + 1] ?? '') === '^' ? 2 : 1;
                $offset += ($body[$offset] ?? '') === ']' ? 1 : 0;

                while ($offset < $length && $body[$offset] !== ']') {
                    $offset += $body[$offset] === '\\' ? 2 : 1;
                }
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            } elseif ($char === '|' && $depth === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The literal strings the part of $body from $offset up to the first character that isn't a literal or `?` can
     * match, and the offset of that character; null for too many strings
     *
     * @return array{non-empty-list<string>, int}|null
     * @psalm-pure
     */
    private static function getLiteralStarts(string $body, int $offset): ?array
    {
        $starts = [''];

        for ($length = strlen($body); $offset < $length; $offset++) {
            $char = $body[$offset];

            if ($char === '\\') {
                $escaped = $body[$offset + 1] ?? '';

                // \d, \w, \s, ... are classes
                if ($escaped === '' || ctype_alnum($escaped)) {
                    break;
                }

                $char = $escaped;
                $offset++;
            } elseif (strpbrk($char, '.[]()|^$*+{}?') !== false) {
                break;
            }

            $quantifier = $body[$offset + 1] ?? '';

            // repeated any number of times, it may not be there
            if ($quantifier === '*' || $quantifier === '{') {
                break;
            }

            $optional = $quantifier === '?';
            $next_starts = [];

            foreach ($starts as $start) {
                $next_starts[] = $start . $char;

                if ($optional) {
                    $next_starts[] = $start;
                }
            }

            if (count($next_starts) > 16) {
                return null;
            }

            $starts = $next_starts;
            $offset += $optional ? 1 : 0;
        }

        return [$starts, $offset];
    }

    /**
     * The bytes a string matching $pattern can hold, whether it can end with a newline the pattern doesn't match (`$`
     * matches before one), and whether it always holds a character of URL_SEGMENT_CHARACTERS, or null if the analysis
     * can't tell
     *
     * @return array{string, bool, bool}|null
     * @psalm-pure
     */
    private static function getCharacters(string $pattern): ?array
    {
        $anchored = self::splitAnchoredAtStart($pattern);

        if ($anchored === null) {
            return null;
        }

        [$body, $modifiers, $start] = $anchored;

        // anchored at the end, with or without a trailing newline
        if (substr($body, -2) === '\\z' && !self::isEscaped($body, strlen($body) - 2)) {
            $body_end = strlen($body) - 2;
            $trailing_newline = false;
        } elseif (substr($body, -2) === '\\Z' && !self::isEscaped($body, strlen($body) - 2)) {
            $body_end = strlen($body) - 2;
            $trailing_newline = true;
        } elseif (substr($body, -1) === '$' && !self::isEscaped($body, strlen($body) - 1)) {
            $body_end = strlen($body) - 1;
            $trailing_newline = !str_contains($modifiers, 'D');
        } else {
            return null;
        }

        $matcher = new self(
            substr($body, $start, $body_end - $start),
            str_contains($modifiers, 'i'),
            str_contains($modifiers, 's'),
            str_contains($modifiers, 'u'),
        );

        if (!$matcher->parseAlternatives(false) || $matcher->offset !== strlen($matcher->body)) {
            return null;
        }

        return [$matcher->chars, $trailing_newline, $matcher->holds_segment_character];
    }

    /**
     * The body of $pattern and its modifiers, null if one isn't among $known_modifiers
     *
     * @return array{string, string}|null
     * @psalm-pure
     */
    private static function splitDelimiters(string $pattern, string $known_modifiers): ?array
    {
        if (strlen($pattern) < 3 || ctype_alnum($pattern[0]) || $pattern[0] === '\\' || $pattern[0] === ' ') {
            return null;
        }

        $closing_delimiter = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'][$pattern[0]] ?? $pattern[0];
        $end = strrpos($pattern, $closing_delimiter);

        if ($end === false || $end === 0) {
            return null;
        }

        $modifiers = substr($pattern, $end + 1);

        return self::holdsOnly($modifiers, $known_modifiers) ? [substr($pattern, 1, $end - 1), $modifiers] : null;
    }

    /**
     * The body of $pattern, its modifiers and the offset in the body of what comes after the start anchor; null if
     * the pattern isn't anchored at the start, or has a modifier that isn't understood
     *
     * @return array{string, string, int}|null
     * @psalm-pure
     */
    private static function splitAnchoredAtStart(string $pattern): ?array
    {
        // m anchors every line, x changes what whitespace means
        $split = self::splitDelimiters($pattern, 'iusDUSA');

        if ($split === null) {
            return null;
        }

        [$body, $modifiers] = $split;

        if (str_contains($modifiers, 'A')) {
            return [$body, $modifiers, 0];
        }

        if (($body[0] ?? '') === '^') {
            return [$body, $modifiers, 1];
        }

        return substr($body, 0, 2) === '\\A' ? [$body, $modifiers, 2] : null;
    }

    /**
     * @psalm-pure
     */
    private static function holdsOnly(string $chars, string $allowed): bool
    {
        return strspn($chars, $allowed) === strlen($chars);
    }

    /**
     * The bytes from $from to $to, both included
     *
     * @param int<0, 255> $from
     * @param int<0, 255> $to
     * @psalm-pure
     */
    private static function getBytes(int $from, int $to): string
    {
        return implode('', array_map(chr(...), range($from, $to)));
    }

    /**
     * @psalm-pure
     */
    private static function isEscaped(string $body, int $offset): bool
    {
        $backslashes = 0;

        while ($offset - $backslashes - 1 >= 0 && $body[$offset - $backslashes - 1] === '\\') {
            $backslashes++;
        }

        return $backslashes % 2 === 1;
    }

    /**
     * Alternatives separated by `|`, up to the end of the body or, in a group, its `)`; anchors inside are not
     * understood. At the top level `^a|b$` is `(^a)|(b$)`, which isn't anchored.
     *
     * @psalm-external-mutation-free
     */
    private function parseAlternatives(bool $in_group): bool
    {
        while ($this->offset < strlen($this->body)) {
            $char = $this->body[$this->offset];

            if ($char === ')') {
                return $in_group;
            }

            if ($char === '|') {
                if (!$in_group && !$this->has_top_level_alternatives) {
                    return false;
                }

                $this->offset++;
                continue;
            }

            // the characters of the atom alone
            $chars = $this->chars;
            $this->chars = '';

            if (!$this->parseAtom()) {
                return false;
            }

            $atom_chars = $this->chars;
            $this->chars .= $chars;

            $min_repeats = $this->parseQuantifier();

            if ($min_repeats === null) {
                return false;
            }

            // every match holds a character of a class, a literal or an escape outside a group that is there at
            // least once; a group may match nothing it holds (`(?:a|)`), an anchor (`\b`) holds no character, and a
            // quantifier after a multibyte character repeats all of its bytes, not the last one
            if (!$in_group
                && $char !== '('
                && $min_repeats > 0
                && $atom_chars !== ''
                && self::holdsOnly($atom_chars, self::URL_SEGMENT_CHARACTERS)
            ) {
                $this->holds_segment_character = true;
            }
        }

        return !$in_group;
    }

    /**
     * Called with no character in $this->chars, leaves those of the atom in it
     *
     * @psalm-external-mutation-free
     */
    private function parseAtom(): bool
    {
        $char = $this->body[$this->offset];

        if ($char === '(') {
            $this->offset++;

            if (($this->body[$this->offset] ?? '') === '?') {
                // only non-capturing and named groups: no lookaround, no inline modifier
                if (($this->body[$this->offset + 1] ?? '') === ':') {
                    $this->offset += 2;
                } elseif (substr($this->body, $this->offset, 2) === '?<'
                    || substr($this->body, $this->offset, 3) === '?P<'
                ) {
                    $name_end = strpos($this->body, '>', $this->offset);

                    if ($name_end === false || in_array($this->body[$this->offset + 2] ?? '', ['=', '!'], true)) {
                        return false;
                    }

                    $this->offset = $name_end + 1;
                } else {
                    return false;
                }
            }

            if (!$this->parseAlternatives(true)) {
                return false;
            }

            $this->offset++;

            return true;
        }

        if ($char === '[') {
            return $this->parseClass();
        }

        if ($char === '.') {
            $this->offset++;

            $this->chars = count_chars($this->dot_all ? '' : "\n", 4);

            return true;
        }

        if ($char === '\\') {
            return $this->parseEscape();
        }

        if (in_array($char, ['^', '$', '*', '+', '?', '{', '}', ']'], true)) {
            return false;
        }

        $this->offset++;
        $this->addChars($char);

        return true;
    }

    /**
     * `*`, `+`, `?`, `{n}`, `{n,}` or `{n,m}`, maybe lazy or possessive: they repeat what the atom matches, so the
     * characters stay the same. The fewest times the atom is there (1 without a quantifier), null if the analysis
     * can't tell.
     *
     * @psalm-external-mutation-free
     */
    private function parseQuantifier(): ?int
    {
        $char = $this->body[$this->offset] ?? '';

        if ($char === '*' || $char === '?') {
            $this->offset++;
            $min_repeats = 0;
        } elseif ($char === '+') {
            $this->offset++;
            $min_repeats = 1;
        } elseif ($char === '{') {
            // a brace that doesn't start a quantifier is a literal; `{,m}` is `{0,m}`
            if (preg_match('/\G\{(?:(\d+)(?:,\d*)?|,\d+)\}/', $this->body, $matches, 0, $this->offset) !== 1) {
                return null;
            }

            $this->offset += strlen($matches[0]);
            $min_repeats = (int) ($matches[1] ?? 0);
        } else {
            return 1;
        }

        $next = $this->body[$this->offset] ?? '';

        if ($next === '?' || $next === '+') {
            $this->offset++;
        }

        return $min_repeats;
    }

    /**
     * @psalm-external-mutation-free
     */
    private function parseClass(): bool
    {
        $this->offset++;

        $negated = ($this->body[$this->offset] ?? '') === '^';

        if ($negated) {
            $this->offset++;
        }

        $first = true;

        while (true) {
            if ($this->offset >= strlen($this->body)) {
                return false;
            }

            $char = $this->body[$this->offset];

            if ($char === ']' && !$first) {
                $this->offset++;
                break;
            }

            $first = false;

            if ($char === '[') {
                // POSIX classes ([:alpha:]) aren't understood
                return false;
            }

            if ($char === '\\') {
                $escape = $this->body[$this->offset + 1] ?? '';

                if (in_array($escape, ['d', 'w', 's', 'v', 'D', 'W', 'S'], true)) {
                    // the complement of almost every character isn't worked out
                    if ($negated && in_array($escape, ['D', 'W', 'S'], true)) {
                        return false;
                    }

                    if (!$this->parseEscape()) {
                        return false;
                    }

                    continue;
                }

                $from = $this->parseEscapedLiteral();
            } else {
                $this->offset++;
                $from = $char;
            }

            if ($from === null) {
                return false;
            }

            if (($this->body[$this->offset] ?? '') === '-' && ($this->body[$this->offset + 1] ?? ']') !== ']') {
                $this->offset++;
                $to_char = $this->body[$this->offset];

                if ($to_char === '\\') {
                    $to = $this->parseEscapedLiteral();
                } else {
                    $this->offset++;
                    $to = $to_char;
                }

                if ($to === null || ord($to) < ord($from)) {
                    return false;
                }

                $this->addChars(self::getBytes(ord($from), ord($to)));
            } else {
                $this->addChars($from);
            }
        }

        if ($negated) {
            $this->chars = count_chars($this->chars, 4);

            if ($this->unicode) {
                // a character that isn't one of those listed can be any multibyte one
                $this->chars .= self::getBytes(128, 255);
            }
        }

        return true;
    }

    /**
     * An escape: `\d`, `\w`, `\s` and their negations, `\b` and `\B`, or an escaped literal
     *
     * @psalm-external-mutation-free
     */
    private function parseEscape(): bool
    {
        $escape = $this->body[$this->offset + 1] ?? '';

        $set = match ($escape) {
            'd' => '0123456789',
            'w' => 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_',
            's' => " \t\n\r\x0B\x0C",
            // vertical whitespace, also the multibyte NEL and line and paragraph separators
            'v' => "\n\r\x0B\x0C\x85",
            // everything but a few characters
            'D', 'W', 'S' => self::getBytes(0, 255),
            // a position
            'b', 'B' => '',
            default => null,
        };

        if ($set !== null) {
            $this->offset += 2;

            $this->chars .= $set;

            if (($escape === 'w' || $escape === 'v') && $this->unicode) {
                // the letters of other scripts, the multibyte separators
                $this->chars .= self::getBytes(128, 255);
            }

            return true;
        }

        $literal = $this->parseEscapedLiteral();

        if ($literal === null) {
            return false;
        }

        $this->addChars($literal);

        return true;
    }

    /**
     * An escaped character: punctuation, `\n`, `\r`, `\t`, `\f`, `\v`, `\e`, `\0` or `\xHH`. Null for any other
     * escape, such as a back reference or a Unicode property.
     *
     * @psalm-external-mutation-free
     */
    private function parseEscapedLiteral(): ?string
    {
        $escape = $this->body[$this->offset + 1] ?? '';

        if ($escape === '') {
            return null;
        }

        if ($escape === 'x') {
            $hex = substr($this->body, $this->offset + 2, 2);

            // `\x3` followed by anything else is a character too
            if (strlen($hex) !== 2 || !ctype_xdigit($hex)) {
                return null;
            }

            $this->offset += 4;

            return chr((int) hexdec($hex));
        }

        // `\v` is a class, `\0` followed by digits an octal escape
        $special = ['n' => "\n", 'r' => "\r", 't' => "\t", 'f' => "\f", 'e' => "\e", '0' => "\0"];

        if ($escape === '0' && ctype_digit($this->body[$this->offset + 2] ?? '')) {
            return null;
        }

        if (isset($special[$escape])) {
            $this->offset += 2;

            return $special[$escape];
        }

        if (ctype_alnum($escape)) {
            return null;
        }

        $this->offset += 2;

        return $escape;
    }

    /**
     * @psalm-external-mutation-free
     */
    private function addChars(string $chars): void
    {
        $this->chars .= $this->case_insensitive ? $chars . strtolower($chars) . strtoupper($chars) : $chars;
    }
}
