<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Arg;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\PatternCharacters;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_any;
use function count_chars;
use function is_string;
use function preg_match;
use function str_replace;
use function strlen;
use function strpbrk;

/**
 * The taints preg_replace() and str_replace() remove from a string by replacing the characters they need
 *
 * @internal
 * @psalm-immutable
 */
final class ReplacedCharacters
{
    /** `/[^a-z]/` */
    private const KEEPS_A_SIMPLE_CLASS =
        '~\A([^\w\s\\\\])\[\^(?:\\\\(?:[.()[\]sw]|\1)|[_|:#. -](?!-)|a-[zZ]|A-Z|0-9)*+\][^\w\s]\z~';

    private const SIMPLE_REPLACEMENT = '~\A[\w\s|:#.()[\]-]*+\z~';

    private const TAINTS_REMOVED_FROM_ANY_SUBJECT = TaintKind::INPUT_HTML
        | TaintKind::INPUT_HAS_QUOTES
        | TaintKind::INPUT_SQL
        | TaintKind::INPUT_SQL_UNQUOTED;

    /**
     * @param array<int, Arg> $args
     * @psalm-capabilities read-props
     */
    public static function getRemovedTaints(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        array $args,
    ): int {
        if (($function_id !== 'preg_replace' && $function_id !== 'str_replace')
            || array_any($args, static fn(Arg $arg): bool => $arg->unpack)
        ) {
            return 0;
        }

        $is_pattern = $function_id === 'preg_replace';
        $searched = self::getLiterals(
            $statements_analyzer,
            ArgumentsAnalyzer::getArgByPositionOrName($args, 0, $is_pattern ? 'pattern' : 'search'),
        );
        $replacements = self::getLiterals(
            $statements_analyzer,
            ArgumentsAnalyzer::getArgByPositionOrName($args, 1, $is_pattern ? 'replacement' : 'replace'),
        );

        $subject_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 2, 'subject');

        if ($searched === null || $replacements === null || $subject_arg === null) {
            return 0;
        }

        $may_keep_parts = self::mayKeepParts($statements_analyzer->node_data->getType($subject_arg->value));

        if (!$is_pattern) {
            return $may_keep_parts
                ? 0
                : PatternCharacters::getTaintsOfTextNotIn(self::replaceTexts($searched, $replacements));
        }

        $limit_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 3, 'limit');

        // with a limit, the last characters aren't replaced
        if (!is_string($searched)
            || !is_string($replacements)
            || ($limit_arg !== null
                && $statements_analyzer->node_data->getType($limit_arg->value)?->getId() !== '-1')
        ) {
            return 0;
        }

        $kept_characters = PatternCharacters::getCharactersOfTextWithout($searched);

        // `$0` or `\1` puts back what the pattern matches
        if ($kept_characters === null || strpbrk($replacements, '$\\') !== false) {
            return 0;
        }

        $removed_taints = PatternCharacters::getTaintsOfTextNotIn($kept_characters . $replacements);

        // the simplest replacements remove `html` whatever they keep, and are taken as a check that the subject is a
        // string
        if (preg_match(self::KEEPS_A_SIMPLE_CLASS, $searched) === 1
            && preg_match(self::SIMPLE_REPLACEMENT, $replacements) === 1
        ) {
            $removed_taints |= TaintKind::INPUT_HTML;

            return $may_keep_parts ? $removed_taints & self::TAINTS_REMOVED_FROM_ANY_SUBJECT : $removed_taints;
        }

        return $may_keep_parts ? 0 : $removed_taints;
    }

    /**
     * Whether the subject may be an array with keys Psalm doesn't know, or with arrays or objects in it: both functions
     * replace the characters of its strings, not those of its keys nor of these arrays, nor of the objects before PHP 8
     *
     * @psalm-pure
     */
    private static function mayKeepParts(?Union $type): bool
    {
        return $type === null || array_any(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => match (true) {
                $atomic instanceof TKeyedArray => ($atomic->fallback_params !== null
                        && !$atomic->fallback_params[0]->isInt())
                    || self::mayBeArray($atomic->getGenericValueType()),
                $atomic instanceof TArray => !$atomic->type_params[0]->isInt()
                    || self::mayBeArray($atomic->type_params[1]),
                default => !$atomic instanceof TNamedObject && self::mayBeArray(new Union([$atomic])),
            },
        );
    }

    /**
     * Whether a value of the type may be an array or an object
     *
     * @psalm-pure
     */
    private static function mayBeArray(?Union $type): bool
    {
        return $type === null || array_any(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof TTemplateParam
                ? self::mayBeArray($atomic->as)
                : !$atomic instanceof Scalar && !$atomic instanceof TNull,
        );
    }

    /**
     * The characters a string can hold after the replacements, made one after the other. A text of several characters
     * can come back: removing `../` from `....//` leaves `../`.
     *
     * @param string|list<string> $searched
     * @param string|list<string> $replacements
     * @psalm-pure
     */
    private static function replaceTexts(string|array $searched, string|array $replacements): string
    {
        $characters = count_chars('', 4);

        foreach (is_string($searched) ? [$searched] : $searched as $i => $text) {
            $characters = (strlen($text) === 1 ? str_replace($text, '', $characters) : $characters)
                . (is_string($replacements) ? $replacements : $replacements[$i] ?? '');
        }

        return $characters;
    }

    /**
     * The literal string, or list of literal strings, given to a parameter
     *
     * @return string|list<string>|null
     * @psalm-capabilities read-props
     */
    private static function getLiterals(StatementsAnalyzer $statements_analyzer, ?Arg $arg): string|array|null
    {
        $type = $arg !== null ? $statements_analyzer->node_data->getType($arg->value) : null;

        if ($type === null || !$type->isSingleAtomic()) {
            return null;
        }

        $atomic = $type->getSingleAtomic();

        if (!$atomic instanceof TKeyedArray) {
            return self::getLiteral($type);
        }

        if (!$atomic->is_list || $atomic->fallback_params !== null || $atomic->isFromTypeVariable()) {
            return null;
        }

        $literals = [];

        foreach ($atomic->properties as $property) {
            $literal = ($property->flags & Union::POSSIBLY_UNDEFINED) !== 0 ? null : self::getLiteral($property);

            if ($literal === null) {
                return null;
            }

            $literals[] = $literal;
        }

        return $literals;
    }

    /**
     * @psalm-pure
     */
    private static function getLiteral(Union $type): ?string
    {
        return $type->isSingleStringLiteral() && !$type->isFromTypeVariable()
            ? $type->getSingleStringLiteral()->value
            : null;
    }
}
