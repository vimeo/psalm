<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

use function array_keys;
use function assert;
use function count;
use function ctype_alnum;
use function ctype_space;
use function is_int;
use function max;
use function min;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function strlen;
use function strrpos;
use function strspn;
use function substr;

use const PREG_OFFSET_CAPTURE;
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

    private const GROUP_START = '~\G\((?:\?P?<\w+>|\?\'\w+\'|\?<?[!=]|\?>|\?[imsU-]*:|(?![?*]))~';

    /**
     * `U` swaps greedy and lazy quantifiers. A reference to a group that took no part in the match fails, so a match
     * can need a group to be skipped: `(a*)?(?!\1)b`.
     */
    private const UNGREEDY_OR_REFERENCE = '~\\\\[1-9gk]|\(\?[imsU-]*U~';

    private int $offset = 0;

    /**
     * Whether each group takes part in every match, and can't be empty where it does. The first one is the whole match.
     *
     * @var non-empty-array<int, array{bool, bool}>
     */
    private array $groups = [[true, false]];

    /**
     * @psalm-capabilities read-props
     */
    private function __construct(
        private readonly string $body,
        private readonly bool $extended,
        private readonly bool $unicode,
        private readonly bool $tries_optional_first,
    ) {
    }

    /**
     * What `$matches` holds once $pattern matches with $flags, a mask of `PREG_OFFSET_CAPTURE` and
     * `PREG_UNMATCHED_AS_NULL`: null if the analysis can't tell
     *
     * @psalm-external-mutation-free
     */
    public static function getMatches(string $pattern, int $flags = 0): TKeyedArray|TArray|null
    {
        // the keys are there even without a match
        if (($flags & ~(PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) !== 0
            || $pattern === ''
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
            !str_contains($modifiers, 'U') && preg_match(self::UNGREEDY_OR_REFERENCE, $pattern) !== 1,
        );
        $parsed = $parser->parseAlternatives();

        if ($parsed === null || $parser->offset !== strlen($parser->body)) {
            return null;
        }

        [$not_empty, $last_present_group] = $parsed;
        $parser->groups[0] = [true, $not_empty];

        return self::getShape(array_keys($matches), $parser->groups, $last_present_group, $flags);
    }

    /**
     * What `$matches` holds for a group: `PREG_UNMATCHED_AS_NULL` makes one that takes no part in the match null,
     * and `PREG_OFFSET_CAPTURE` pairs each with its offset, -1 for one that takes no part
     *
     * @param bool $can_be_unmatched whether `$matches` can hold the group while it takes no part in the match
     * @psalm-external-mutation-free
     */
    public static function getGroupType(Union $matched, bool $can_be_unmatched, int $flags): Union
    {
        $unmatched = ($flags & PREG_UNMATCHED_AS_NULL) !== 0 ? new TNull() : Type::getLiteral('');

        if (($flags & PREG_OFFSET_CAPTURE) === 0) {
            if (!$can_be_unmatched) {
                return $matched;
            }

            // the empty string of a group that takes no part is one more string
            return $unmatched instanceof TNull
                ? new Union([...$matched->getAtomicTypes(), $unmatched])
                : new Union([new TString()]);
        }

        $pairs = [TKeyedArray::make([$matched, Type::getIntRange(0, null)], null, null, true)];

        if ($can_be_unmatched) {
            $pairs[] = TKeyedArray::make(
                [new Union([$unmatched]), Type::getInt(false, -1)],
                null,
                null,
                true,
            );
        }

        return TypeCombiner::combine($pairs);
    }

    /**
     * @param list<array-key> $keys the number of each group, after its name if it has one
     * @param non-empty-array<int, array{bool, bool}> $groups
     * @param int $last_present_group the last group `$matches` holds whatever the pattern matched
     * @psalm-external-mutation-free
     */
    private static function getShape(
        array $keys,
        array $groups,
        int $last_present_group,
        int $flags,
    ): TKeyedArray|TArray|null {
        $unmatched_as_null = ($flags & PREG_UNMATCHED_AS_NULL) !== 0;
        $last_group = count($groups) - 1;
        $group_keys = [];
        $names = [];
        $group = 0;
        $has_names = false;

        foreach ($keys as $key) {
            if (!is_int($key)) {
                $names[] = $key;
                $has_names = true;
                continue;
            }

            if ($key !== $group || !isset($groups[$group])) {
                return null;
            }

            $group_keys[$group] = [...$names, $key];
            $names = [];
            $group++;
        }

        if ($group !== count($groups)) {
            return null;
        }

        // An optional group is missing at the end of $matches unless a later group took part: keep the possible
        // prefixes apart so that isset() of a later group keeps the groups before it.
        if (!$unmatched_as_null && $has_names && $last_present_group < $last_group) {
            $shapes = [];
            for ($last_present = $last_present_group; $last_present <= $last_group; $last_present++) {
                $properties = [];
                for ($group = 0; $group <= $last_present; $group++) {
                    [$is_certain, $not_empty] = $groups[$group];
                    $type = self::getGroupType(
                        $not_empty ? Type::getNonEmptyString() : new Union([new TString()]),
                        !$is_certain && $group < $last_present,
                        $flags,
                    );

                    foreach ($group_keys[$group] as $key) {
                        $properties[$key] = $type;
                    }
                }

                assert($properties !== []);
                $shapes[] = TKeyedArray::make($properties);
            }

            assert($shapes !== []);
            $combined = TypeCombiner::combine($shapes);
            if ($combined->isSingleAtomic()) {
                $shape = $combined->getSingleAtomic();
                if ($shape instanceof TKeyedArray || $shape instanceof TArray) {
                    return $shape;
                }
            }
        }

        $properties = [];
        for ($group = 0; $group < count($groups); $group++) {
            [$is_certain, $not_empty] = $groups[$group];

            // a group that takes no part in the match is unmatched, or without PREG_UNMATCHED_AS_NULL is missing if no
            // later one takes part
            $type = self::getGroupType(
                $not_empty ? Type::getNonEmptyString() : new Union([new TString()]),
                !$is_certain && ($unmatched_as_null || $group !== $last_group),
                $flags,
            );

            foreach ($group_keys[$group] as $key) {
                $properties[$key] = $type->setPossiblyUndefined(!$unmatched_as_null && $group > $last_present_group);
            }
        }

        return TKeyedArray::make($properties, null, null, count($properties) === $group);
    }

    /**
     * Alternatives separated by `|`, up to the end of the body or the `)` of a group
     *
     * @return ?array{bool, int, bool} whether none of them matches the empty string, the last group such that it, or a
     *                                 later one, takes part in every match (0 if none does), and whether the empty
     *                                 string is tried at every position; null if the analysis can't tell
     */
    private function parseAlternatives(): ?array
    {
        $first_group = count($this->groups);
        $parsed = $this->parseSequence();

        while ($parsed !== null && $this->read('~\G\|~') !== null) {
            $alternative = $this->parseSequence();

            if ($alternative === null) {
                return null;
            }

            $parsed = [
                $parsed[0] && $alternative[0],
                min($parsed[1], $alternative[1]),
                $parsed[2] || $alternative[2],
            ];
            $this->makeUncertain($first_group);
        }

        return $parsed;
    }

    /**
     * @return ?array{bool, int, bool} see parseAlternatives()
     */
    private function parseSequence(): ?array
    {
        $not_empty = false;
        $last_present_group = 0;
        $tries_empty = true;

        while ($this->skipIgnored() && $this->body[$this->offset] !== '|' && $this->body[$this->offset] !== ')') {
            $first_group = count($this->groups);
            $atom = $this->parseAtom();

            if ($atom === null) {
                return null;
            }

            while ($this->skipIgnored()
                && ($quantifier = $this->read('~\G(?:[*?+]|\{[0-9]+(?:,[0-9]*)?\})~')) !== null
            ) {
                // whitespace and comments can come before the suffix too
                $this->skipIgnored();
                $quantifier .= $this->read('~\G[+?]~') ?? '';
                $is_optional = preg_match('~^(?:[*?]|\{0+[,}])~', $quantifier) === 1;

                // a greedy quantifier only skips what fails to match, and `(a*)?` never does
                if ($is_optional
                    && !($atom[2]
                        && $this->tries_optional_first
                        && preg_match('~^(?:[*?]|\{0+,(?:0*[1-9][0-9]*)?\})\+?$~', $quantifier) === 1)
                ) {
                    $atom = [false, 0, true];
                    $this->makeUncertain($first_group);
                }

                // a possessive quantifier doesn't give back what it matched: `(a?+)?ab` skips the group
                if (preg_match('~.\+$~', $quantifier) === 1) {
                    $atom[2] = false;
                }
            }

            $not_empty = $not_empty || $atom[0];
            $last_present_group = max($last_present_group, $atom[1]);
            $tries_empty = $tries_empty && $atom[2];
        }

        return [$not_empty, $last_present_group, $tries_empty];
    }

    /**
     * @return ?array{bool, int, bool} see parseAlternatives()
     */
    private function parseAtom(): ?array
    {
        $char = $this->body[$this->offset];

        if ($char === '(') {
            return $this->parseGroup();
        }

        if ($char === '[') {
            return $this->read(self::CHARACTER_CLASS) !== null ? [true, 0, false] : null;
        }

        if ($char === '\\') {
            if ($this->read(self::CHARACTER_ESCAPE) !== null) {
                return [true, 0, false];
            }

            return $this->read(self::EMPTY_ESCAPE) !== null ? [false, 0, false] : null;
        }

        // `{,3}` and `{ 1, 3 }` are quantifiers or literals, depending on the version of PCRE
        if ($this->read('~\G\{[0-9, \t]*\}~') !== null) {
            return null;
        }

        if ($this->read('~\G[\^$]~') !== null) {
            return [false, 0, false];
        }

        // a quantifier applies to all the bytes of a UTF-8 character
        return $this->read($this->unicode ? '~\G.~su' : '~\G.~s') !== null ? [true, 0, false] : null;
    }

    /**
     * @return ?array{bool, int, bool} see parseAlternatives()
     */
    private function parseGroup(): ?array
    {
        // inline options
        if ($this->read('~\G\(\?[imsU-]+\)~') !== null) {
            return [false, 0, true];
        }

        $start = $this->read(self::GROUP_START);

        if ($start === null) {
            return null;
        }

        $group = count($this->groups);
        $is_capturing = $start === '(' || ($start !== '(?>' && preg_match('~[>\']$~', $start) === 1);

        if ($is_capturing) {
            $this->groups[$group] = [true, false];
        }

        $parsed = $this->parseAlternatives();

        if ($parsed === null || $this->read('~\G\)~') === null) {
            return null;
        }

        [$not_empty, $last_present_group, $tries_empty] = $parsed;

        if ($is_capturing) {
            $this->groups[$group] = [true, $not_empty];

            return [$not_empty, max($group, $last_present_group), $tries_empty];
        }

        // what a negative assertion looks for isn't there
        if ($start === '(?!' || $start === '(?<!') {
            $this->makeUncertain($group);

            return [false, 0, false];
        }

        // an assertion matches a position
        if ($start === '(?=' || $start === '(?<=') {
            return [false, $last_present_group, false];
        }

        // an atomic group doesn't give back what it matched
        return [$not_empty, $last_present_group, $tries_empty && $start !== '(?>'];
    }

    /**
     * The groups from $first_group on may take no part in a match
     */
    private function makeUncertain(int $first_group): void
    {
        foreach ($this->groups as $group => [, $not_empty]) {
            if ($group >= $first_group) {
                $this->groups[$group] = [false, $not_empty];
            }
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
     * What $pattern matches at the current offset, which moves after it
     *
     * @param non-empty-string $pattern
     */
    private function read(string $pattern): ?string
    {
        if (preg_match($pattern, $this->body, $matches, 0, $this->offset) !== 1) {
            return null;
        }

        $match = $matches[0] ?? '';
        $this->offset += strlen($match);

        return $match;
    }
}
