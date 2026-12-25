<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Arg;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\PatternCharacters;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function array_any;
use function count_chars;
use function is_string;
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

        if ($searched === null
            || $replacements === null
            || $subject_arg === null
            || self::isArrayWithUnknownKeys($statements_analyzer->node_data->getType($subject_arg->value))
        ) {
            return 0;
        }

        if (!$is_pattern) {
            return PatternCharacters::getTaintsOfTextNotIn(self::replaceTexts($searched, $replacements));
        }

        // with a limit, the last characters aren't replaced
        if (!is_string($searched)
            || !is_string($replacements)
            || ArgumentsAnalyzer::getArgByPositionOrName($args, 3, 'limit') !== null
        ) {
            return 0;
        }

        $kept_characters = PatternCharacters::getCharactersOfTextWithout($searched);

        // `$0` or `\1` puts back what the pattern matches
        return $kept_characters === null || strpbrk($replacements, '$\\') !== false
            ? 0
            : PatternCharacters::getTaintsOfTextNotIn($kept_characters . $replacements);
    }

    /**
     * Whether the subject is an array with keys Psalm doesn't know: both functions replace the characters of its items,
     * not those of its keys
     *
     * @psalm-capabilities read-props
     */
    private static function isArrayWithUnknownKeys(?Union $type): bool
    {
        return $type !== null && $type->isArray() && array_any(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => match (true) {
                $atomic instanceof TKeyedArray => $atomic->fallback_params !== null
                    && !$atomic->fallback_params[0]->isInt(),
                $atomic instanceof TArray => !$atomic->type_params[0]->isInt(),
                default => true,
            },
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
            $literal = $property->possibly_undefined ? null : self::getLiteral($property);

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
