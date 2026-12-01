<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\AddRemoveTaints;

use Override;
use PhpParser;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\IntMask;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Plugin\EventHandler\RemoveTaintsInterface;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_any;
use function count;
use function strtolower;

use const ENT_QUOTES;

/**
 * @internal
 */
final class HtmlFunctionTainter implements RemoveTaintsInterface
{
    /** What urldecode() and rawurldecode() give back: what urlencode() and rawurlencode() escape */
    private const URL_DECODED_TAINTS = TaintKind::INPUT_HTML
        | TaintKind::INPUT_HAS_QUOTES
        | TaintKind::INPUT_URL_COMPONENT
        | TaintKind::INPUT_HEADER
        | TaintKind::INPUT_HTML_ATTRIBUTE
        | TaintKind::INPUT_URL_SCHEME;

    /**
     * html_entity_decode() and htmlspecialchars_decode() give back the html taint, and the has_quotes one unless no
     * flags they may have decode a quote: ENT_COMPAT decodes &quot;, ENT_QUOTES &#039; too. urldecode() and
     * rawurldecode() give back what urlencode() and rawurlencode() escape.
     */
    public static function getGivenBackTaints(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $item,
    ): int {
        if ($item->isFirstClassCallable()
            || !$item->name instanceof PhpParser\Node\Name
            || count($item->name->getParts()) !== 1
            || count($item->getArgs()) === 0
        ) {
            return 0;
        }

        $function_id = strtolower($item->name->getFirst());

        $is_url_decoder = $function_id === 'urldecode' || $function_id === 'rawurldecode';

        if ((!$is_url_decoder && $function_id !== 'html_entity_decode' && $function_id !== 'htmlspecialchars_decode')
            || !ConstantFlags::isBuiltin($statements_analyzer, $item->name, $function_id)
        ) {
            return 0;
        }

        if ($is_url_decoder) {
            return self::URL_DECODED_TAINTS;
        }

        $flags_arg = self::getFlagsArg($item);

        // without flags, both quotes are decoded from PHP 8.1 on, and " before
        if ($flags_arg === null) {
            return TaintKind::INPUT_HTML | TaintKind::INPUT_HAS_QUOTES;
        }

        $flags = $statements_analyzer->node_data->getType($flags_arg);
        $possible_bits = $flags !== null ? IntMask::getPossibleBits($flags) : null;

        if ($possible_bits !== null && ($possible_bits & ENT_QUOTES) === 0) {
            return TaintKind::INPUT_HTML;
        }

        return TaintKind::INPUT_HTML | TaintKind::INPUT_HAS_QUOTES;
    }

    /**
     * htmlspecialchars() and htmlentities() escape <, > and & whatever the flags, and both quotes when the flags are
     * a constant expression with ENT_QUOTES (see ConstantFlags), or without flags from PHP 8.1 on.
     */
    #[Override]
    public static function removeTaints(AddRemoveTaintsEvent $event): int
    {
        $item = $event->getExpr();
        $statements_analyzer = $event->getStatementsSource();

        if (!$statements_analyzer instanceof StatementsAnalyzer
            || !$item instanceof PhpParser\Node\Expr\FuncCall
            || $item->isFirstClassCallable()
            || !$item->name instanceof PhpParser\Node\Name
            || count($item->name->getParts()) !== 1
            || count($item->getArgs()) === 0
        ) {
            return 0;
        }

        $function_id = strtolower($item->name->getFirst());

        if (($function_id !== 'htmlentities' && $function_id !== 'htmlspecialchars')
            || !ConstantFlags::isBuiltin($statements_analyzer, $item->name, $function_id)
        ) {
            return 0;
        }

        // an unpacked argument may hold any flags
        if (array_any($item->getArgs(), static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack)) {
            return TaintKind::INPUT_HTML;
        }

        $flags_arg = self::getFlagsArg($item);

        if ($flags_arg === null) {
            return $statements_analyzer->getCodebase()->analysis_php_version_id >= 8_01_00
                ? TaintKind::INPUT_HTML | TaintKind::INPUT_HAS_QUOTES
                : TaintKind::INPUT_HTML;
        }

        [$certain_bits] = ConstantFlags::getBits($statements_analyzer, $flags_arg);

        if (($certain_bits & ENT_QUOTES) === ENT_QUOTES) {
            return TaintKind::INPUT_HTML | TaintKind::INPUT_HAS_QUOTES;
        }

        return TaintKind::INPUT_HTML;
    }

    /**
     * What a call PHP code doesn't make (see Codebase::addTaintedCall()) of one of the functions gives back and
     * removes, with the number and the types of its arguments, as for a PHP call
     *
     * @param array<int, Union> $argument_types
     * @return array{int, int}
     * @psalm-pure
     */
    public static function getWiredCallTaints(
        int $analysis_php_version_id,
        string $function_id,
        int $argument_count,
        array $argument_types,
    ): array {
        $has_flags = $argument_count > 1;
        [$certain_bits, $possible_bits] = ConstantFlags::getTypeBits($argument_types[1] ?? null);

        if ($function_id === 'html_entity_decode' || $function_id === 'htmlspecialchars_decode') {
            return [
                $has_flags && ($possible_bits & ENT_QUOTES) === 0
                    ? TaintKind::INPUT_HTML
                    : TaintKind::INPUT_HTML | TaintKind::INPUT_HAS_QUOTES,
                0,
            ];
        }

        if ($function_id === 'urldecode' || $function_id === 'rawurldecode') {
            return [self::URL_DECODED_TAINTS, 0];
        }

        if ($function_id === 'htmlentities' || $function_id === 'htmlspecialchars') {
            $escapes_quotes = $has_flags
                ? ($certain_bits & ENT_QUOTES) === ENT_QUOTES
                : $analysis_php_version_id >= 8_01_00;

            return [0, $escapes_quotes ? TaintKind::INPUT_HTML | TaintKind::INPUT_HAS_QUOTES : TaintKind::INPUT_HTML];
        }

        return [0, 0];
    }

    /**
     * The `flags` argument, positional or named, of htmlspecialchars() and the like
     *
     * @psalm-mutation-free
     */
    private static function getFlagsArg(PhpParser\Node\Expr\FuncCall $item): ?PhpParser\Node\Expr
    {
        foreach ($item->getArgs() as $offset => $arg) {
            if ($arg->name !== null ? strtolower($arg->name->name) === 'flags' : $offset === 1) {
                return $arg->value;
            }
        }

        return null;
    }
}
