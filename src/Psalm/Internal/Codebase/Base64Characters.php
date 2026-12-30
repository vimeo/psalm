<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\PatternCharacters;
use Psalm\Type\TaintKind;

use function array_any;
use function count;
use function is_string;
use function min;
use function str_contains;
use function str_replace;
use function str_split;
use function strlen;
use function strspn;
use function strtolower;
use function substr;

/**
 * The characters of what base64_encode() returns once calls in which it is written replace some of them, or remove its
 * padding: `rtrim(strtr(base64_encode($data), '+/', '-_'), '=')` only holds letters, digits, `-` and `_`.
 *
 * @internal
 */
final class Base64Characters
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/=';

    /** What the stub of base64_encode() escapes */
    private const ESCAPED_TAINTS = TaintKind::INPUT_HTML
        | TaintKind::INPUT_HAS_QUOTES
        | TaintKind::INPUT_HTML_ATTRIBUTE
        | TaintKind::INPUT_URL_SCHEME
        | TaintKind::INPUT_URL_PATH
        | TaintKind::INPUT_HEADER
        | TaintKind::INPUT_SQL
        | TaintKind::INPUT_SHELL;

    /**
     * The taints a call of strtr(), str_replace(), rtrim() or trim() removes from the base64 it is given, keeping the
     * shadows that give them back once these characters are replaced or decoded (see TaintShadows), and those it gives
     * back to it, as it puts characters in it base64 doesn't have
     *
     * @param array<int, Arg> $args
     * @return array{int, int}
     */
    public static function getRemovedAndAddedTaints(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        array $args,
    ): array {
        $characters = self::getCharactersOfCall($statements_analyzer, strtolower($function_id), $args);

        if ($characters === null) {
            return [0, 0];
        }

        $taints = PatternCharacters::getTaintsOfTextNotIn($characters[0])
            | PatternCharacters::getTaintsNotIn($characters[0])
            | (PatternCharacters::isShellArgument($characters[0]) ? TaintKind::INPUT_SHELL : 0);

        return [
            (($taints & TaintKind::INPUT_FILE) !== 0 ? TaintKind::INPUT_FILE | TaintKind::SHADOW_FILE : 0)
                | ($taints & TaintKind::INPUT_URL_COMPONENT),
            self::ESCAPED_TAINTS & ~$taints,
        ];
    }

    /**
     * The characters the string a call returns can hold, and whether it only has `=` at its end, as padding; null if it
     * isn't base64, or the call changes it in a way that isn't known
     *
     * @param array<int, Arg> $args
     * @return array{string, bool}|null
     */
    private static function getCharactersOfCall(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        array $args,
    ): ?array {
        if (array_any($args, static fn(Arg $arg): bool => $arg->unpack)) {
            return null;
        }

        $count = count($args);
        $args = ArgumentsAnalyzer::getCallMapArgs($function_id, $args);
        $first = ($args[0] ?? null)?->value;
        $second = ($args[1] ?? null)?->value;
        $third = ($args[2] ?? null)?->value;

        if ($first === null || $second === null) {
            return null;
        }

        return match ($function_id) {
            'strtr' => $count <= 3
                ? self::translate(self::getCharacters($statements_analyzer, $first), $second, $third)
                : null,
            'str_replace' => $third !== null && $count === 3
                ? self::replace(
                    self::getCharacters($statements_analyzer, $third),
                    self::getStrings($first),
                    $second instanceof String_ ? $second->value : self::getStrings($second),
                )
                : null,
            'rtrim', 'trim' => $count === 2
                ? self::trim(self::getCharacters($statements_analyzer, $first), $second)
                : null,
            default => null,
        };
    }

    /**
     * @return array{string, bool}|null
     */
    private static function getCharacters(StatementsAnalyzer $statements_analyzer, Expr $expr): ?array
    {
        if (!$expr instanceof FuncCall || !$expr->name instanceof Name || $expr->isFirstClassCallable()) {
            return null;
        }

        $function_id = $statements_analyzer->codebase->functions->getCalledFunctionId(
            $expr->name,
            $statements_analyzer,
        );

        return $function_id === 'base64_encode'
            ? [self::ALPHABET, true]
            : self::getCharactersOfCall($statements_analyzer, $function_id, $expr->getArgs());
    }

    /**
     * strtr() with the characters replaced and their replacements, or an array of texts and their replacements
     *
     * @param array{string, bool}|null $characters
     * @return array{string, bool}|null
     * @psalm-mutation-free
     */
    private static function translate(?array $characters, Expr $from, ?Expr $to): ?array
    {
        $searched = [];
        $replacements = [];

        if ($from instanceof String_ && $to instanceof String_) {
            $length = min(strlen($from->value), strlen($to->value));

            if ($length === 0) {
                return $characters;
            }

            $searched = str_split(substr($from->value, 0, $length));
            $replacements = str_split(substr($to->value, 0, $length));
        } elseif ($from instanceof Array_ && $to === null) {
            foreach ($from->items as $item) {
                if ($item->unpack || !$item->key instanceof String_ || !$item->value instanceof String_) {
                    return null;
                }

                $searched[] = $item->key->value;
                $replacements[] = $item->value->value;
            }
        } else {
            return null;
        }

        if ($characters === null) {
            return null;
        }

        // what is put in the string isn't searched again
        [$held, $only_padding] = $characters;
        $added = '';

        foreach ($searched as $i => $text) {
            if ($text !== '' && self::holdsAll($characters[0], $text)) {
                $added .= $replacements[$i];
                $held = strlen($text) === 1 ? str_replace($text, '', $held) : $held;
            }
        }

        return [$held . $added, $only_padding && !str_contains($added, '=')];
    }

    /**
     * str_replace() with the texts replaced, one after the other, and the replacement of all of them or of each
     *
     * @param array{string, bool}|null $characters
     * @param list<string>|null $searched
     * @param string|list<string>|null $replacements
     * @return array{string, bool}|null
     * @psalm-pure
     */
    private static function replace(?array $characters, ?array $searched, string|array|null $replacements): ?array
    {
        if ($characters === null || $searched === null || $replacements === null) {
            return null;
        }

        [$held, $only_padding] = $characters;

        foreach ($searched as $i => $text) {
            if ($text !== '' && self::holdsAll($held, $text)) {
                $replacement = is_string($replacements) ? $replacements : $replacements[$i] ?? '';
                $held = (strlen($text) === 1 ? str_replace($text, '', $held) : $held) . $replacement;
                $only_padding = $only_padding && !str_contains($replacement, '=');
            }
        }

        return [$held, $only_padding];
    }

    /**
     * @param array{string, bool}|null $characters
     * @return array{string, bool}|null
     * @psalm-mutation-free
     */
    private static function trim(?array $characters, Expr $trimmed): ?array
    {
        if ($characters === null || !$trimmed instanceof String_) {
            return $characters;
        }

        [$held, $only_padding] = $characters;

        return [
            // `..` makes a range of characters
            $only_padding && str_contains($trimmed->value, '=') && !str_contains($trimmed->value, '..')
                ? str_replace('=', '', $held)
                : $held,
            $only_padding,
        ];
    }

    /**
     * @psalm-pure
     */
    private static function holdsAll(string $characters, string $text): bool
    {
        return strspn($text, $characters) === strlen($text);
    }

    /**
     * The strings of a literal, or of a literal list
     *
     * @return list<string>|null
     * @psalm-mutation-free
     */
    private static function getStrings(Expr $expr): ?array
    {
        if ($expr instanceof String_) {
            return [$expr->value];
        }

        if (!$expr instanceof Array_) {
            return null;
        }

        $strings = [];

        foreach ($expr->items as $item) {
            if ($item->unpack || $item->key !== null || !$item->value instanceof String_) {
                return null;
            }

            $strings[] = $item->value->value;
        }

        return $strings;
    }
}
