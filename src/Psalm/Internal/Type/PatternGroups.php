<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;

use function array_keys;
use function count;
use function ctype_alnum;
use function ctype_space;
use function is_int;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function strlen;
use function strrpos;
use function strspn;
use function substr;

use const PREG_UNMATCHED_AS_NULL;

/**
 * The groups `preg_match()` gives once a regular expression matches: which ones are always there, and which ones can't
 * be empty. PCRE itself tells their names and how many there are. A pattern with a syntax that isn't understood
 * (conditions, subroutines, branch resets, verbs, `\K`, `\Q`, inline `x`, `n` or `J` options) says nothing.
 *
 * @internal
 * @psalm-capabilities read-props|write-this-props|write-refs
 */
final class PatternGroups
{
    private const DELIMITERS = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'];

    /** An escape sequence that matches one character, or one of a class */
    private const CHARACTER_ESCAPE = '~\G\\\\(?:0[0-7]{0,2}|x(?:\{[0-9a-fA-F]+\}|[0-9a-fA-F]{0,2})|o\{[0-7]+\}'
        . '|[pP](?:\{[^}]+\}|[a-zA-Z])|c[\x20-\x7E]|N\{U\+[0-9a-fA-F]+\}|[adDefhHnNrRsStvVwWX]'
        . '|(?![a-zA-Z0-9])[\x00-\x7F])~s';

    /** An escape sequence that can match the empty string: a position, or a reference to an earlier group */
    private const EMPTY_ESCAPE = '~\G\\\\(?:[bBAzZG]|[1-9][0-9]*|g(?:-?[0-9]+|\{[^}]+\})'
        . '|k(?:\{[^}]+\}|<[^>]+>|\'[^\']+\'))~';

    private const CHARACTER_CLASS = '~\G\[\^?\]?(?:\[[:.=]\^?[a-z]+[:.=]\]|\\\\c[\x20-\x7E]|\\\\[^QE]|[^\]\\\\])*+\]~s';

    /** The start of a group: captures something if it is a capturing one, a negative assertion or a positive one */
    private const GROUP_START = '~\G\((?:(\?P?<\w+>|\?\'\w+\'|(?![?*]))|(\?<?!)|(\?<?=)|\?(?:>|[imsU-]*:))~';

    private int $offset = 0;

    /** @var list<array{bool, bool}> whether each group takes part in every match, and can't be empty where it does */
    private array $groups = [[true, false]];

    /**
     * @psalm-capabilities read-props
     */
    private function __construct(
        private readonly string $body,
        private readonly bool $extended,
        private readonly bool $unicode,
    ) {
    }

    /**
     * What `$matches` holds once $pattern matches, without flags: null if the analysis can't tell
     */
    public static function getMatches(string $pattern): TKeyedArray|TArray|null
    {
        // the keys are there even without a match
        if ($pattern === ''
            || ctype_alnum($pattern[0])
            || ctype_space($pattern[0])
            || @preg_match_all($pattern, '', $matches) === false
        ) {
            return null;
        }

        $end = strrpos($pattern, self::DELIMITERS[$pattern[0]] ?? $pattern[0]);

        if ($end === false || $end === 0) {
            return null;
        }

        $modifiers = substr($pattern, $end + 1);

        // n makes groups not capturing, J lets several have the same name
        if (strspn($modifiers, 'imsxuADSUX') !== strlen($modifiers)) {
            return null;
        }

        $parser = new self(
            substr($pattern, 1, $end - 1),
            str_contains($modifiers, 'x'),
            str_contains($modifiers, 'u'),
        );
        $not_empty = $parser->parseAlternatives();

        if ($not_empty === null || $parser->offset !== strlen($parser->body)) {
            return null;
        }

        $parser->groups[0][1] = $not_empty;

        return self::getShape(array_keys($matches), $parser->groups);
    }

    /**
     * @param list<array-key> $keys the number of each group, after its name if it has one
     * @param non-empty-list<array{bool, bool}> $groups
     * @psalm-pure
     */
    private static function getShape(array $keys, array $groups): TKeyedArray|TArray|null
    {
        $last_group = count($groups) - 1;
        $last_certain_group = 0;

        foreach ($groups as $group => [$is_certain]) {
            if ($is_certain) {
                $last_certain_group = $group;
            }
        }

        $properties = [];
        $names = [];
        $group = 0;

        foreach ($keys as $key) {
            $names[] = $key;

            if (!is_int($key)) {
                continue;
            }

            if ($key !== $group || !isset($groups[$group])) {
                return null;
            }

            [$is_certain, $not_empty] = $groups[$group];

            // a group that takes no part in the match is an empty string, or is missing if no later one takes part
            $type = $not_empty && ($is_certain || $group === $last_group)
                ? Type::getNonEmptyString()
                : Type::getString();

            foreach ($names as $name) {
                $properties[$name] = $type->setPossiblyUndefined($group > $last_certain_group);
            }

            $names = [];
            $group++;
        }

        if ($properties === [] || $group !== count($groups)) {
            return null;
        }

        return TKeyedArray::make($properties, null, null, count($properties) === $group);
    }

    /**
     * Alternatives separated by `|`, up to the end of the body or the `)` of a group
     *
     * @return ?bool whether none of them matches the empty string, or null if the analysis can't tell
     */
    private function parseAlternatives(): ?bool
    {
        $first_group = count($this->groups);
        $not_empty = $this->parseSequence();

        if ($not_empty === null) {
            return null;
        }

        while (($this->body[$this->offset] ?? '') === '|') {
            $this->offset++;
            $alternative = $this->parseSequence();

            if ($alternative === null) {
                return null;
            }

            $not_empty = $not_empty && $alternative;
            $this->makeUncertain($first_group);
        }

        return $not_empty;
    }

    private function parseSequence(): ?bool
    {
        $not_empty = false;

        while ($this->skipIgnored() && $this->body[$this->offset] !== '|' && $this->body[$this->offset] !== ')') {
            $first_group = count($this->groups);
            $atom = $this->parseAtom();

            if ($atom === null) {
                return null;
            }

            while ($this->skipIgnored()
                && ($quantifier = $this->read('~\G(?:[*?+]|\{([0-9]+)(?:,[0-9]*)?\})[+?]?~')) !== null
            ) {
                if ($quantifier[0][0] === '*' || $quantifier[0][0] === '?' || (int) ($quantifier[1] ?? 1) === 0) {
                    $atom = false;
                    $this->makeUncertain($first_group);
                }
            }

            $not_empty = $not_empty || $atom;
        }

        return $not_empty;
    }

    private function parseAtom(): ?bool
    {
        $char = $this->body[$this->offset];

        if ($char === '(') {
            return $this->parseGroup();
        }

        if ($char === '[') {
            return $this->read(self::CHARACTER_CLASS) !== null ? true : null;
        }

        if ($char === '\\') {
            if ($this->read(self::CHARACTER_ESCAPE) !== null) {
                return true;
            }

            return $this->read(self::EMPTY_ESCAPE) !== null ? false : null;
        }

        // `{,3}` and `{ 1, 3 }` are quantifiers or literals, depending on the version of PCRE
        if ($char === '{' && $this->read('~\G\{[0-9, \t]*\}~') !== null) {
            return null;
        }

        if ($char === '^' || $char === '$') {
            $this->offset++;

            return false;
        }

        // a quantifier applies to all the bytes of a UTF-8 character
        return $this->read($this->unicode ? '~\G.~su' : '~\G.~s') !== null ? true : null;
    }

    private function parseGroup(): ?bool
    {
        // inline options
        if ($this->read('~\G\(\?[imsU-]+\)~') !== null) {
            return false;
        }

        $start = $this->read(self::GROUP_START);

        if ($start === null) {
            return null;
        }

        $group = count($this->groups);
        $is_capturing = ($start[1] ?? null) !== null;

        if ($is_capturing) {
            $this->groups[] = [true, false];
        }

        $not_empty = $this->parseAlternatives();

        if ($not_empty === null || ($this->body[$this->offset] ?? '') !== ')') {
            return null;
        }

        $this->offset++;

        if ($is_capturing) {
            $this->groups[$group] = [true, $not_empty];
        }

        // what a negative assertion looks for isn't there
        if (($start[2] ?? null) !== null) {
            $this->makeUncertain($group);
        }

        // an assertion matches a position
        return $not_empty && ($start[2] ?? null) === null && ($start[3] ?? null) === null;
    }

    /**
     * The groups from $first_group on may take no part in a match
     */
    private function makeUncertain(int $first_group): void
    {
        for ($group = $first_group, $count = count($this->groups); $group < $count; $group++) {
            $this->groups[$group][0] = false;
        }
    }

    /**
     * Skips comments, and the whitespace the `x` modifier ignores
     *
     * @return bool whether something is left to parse
     */
    private function skipIgnored(): bool
    {
        $this->read($this->extended ? '~\G(?:\s|#[^\n]*+|\(\?#[^)]*\))*+~' : '~\G(?:\(\?#[^)]*\))*+~');

        return $this->offset < strlen($this->body);
    }

    /**
     * @param non-empty-string $pattern
     * @return ?array<array-key, ?string>
     */
    private function read(string $pattern): ?array
    {
        if (preg_match($pattern, $this->body, $matches, PREG_UNMATCHED_AS_NULL, $this->offset) !== 1) {
            return null;
        }

        $this->offset += strlen((string) $matches[0]);

        return $matches;
    }
}
