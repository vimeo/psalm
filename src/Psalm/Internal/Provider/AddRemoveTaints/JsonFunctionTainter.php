<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\AddRemoveTaints;

use Override;
use PhpParser;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Plugin\EventHandler\RemoveTaintsInterface;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_any;

use const JSON_HEX_AMP;
use const JSON_HEX_TAG;
use const JSON_PRETTY_PRINT;

/**
 * The taints json_encode() removes with the flags it is called with: the html one for the HEX flags, the header one
 * unless it pretty prints.
 *
 * @internal
 */
final class JsonFunctionTainter implements RemoveTaintsInterface
{
    public const FUNCTION_IDS = ['json_encode'];

    /**
     * JSON_HEX_TAG and JSON_HEX_AMP escape every <, > and & as <, > and &: the JSON syntax has none
     * of them, so they could only come from a string. Without JSON_HEX_AMP, an attribute decoding its entities
     * would give back what the other flags escape (&lt; or &quot; as < or ").
     *
     * The quotes are kept: a JSON string is always delimited by ", which ends a double-quoted attribute and makes
     * what the string holds part of the markup, whatever the flags.
     */
    private const HTML_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP;

    #[Override]
    public static function removeTaints(AddRemoveTaintsEvent $event): int
    {
        $item = $event->getExpr();
        $statements_analyzer = $event->getStatementsSource();

        if (!$statements_analyzer instanceof StatementsAnalyzer
            || !$item instanceof PhpParser\Node\Expr\FuncCall
            || $item->isFirstClassCallable()
            || !$item->name instanceof PhpParser\Node\Name
            || $statements_analyzer->codebase->functions->getCalledFunctionAmong(
                $item->name,
                $statements_analyzer,
                self::FUNCTION_IDS,
            ) === null
            || array_any($item->getArgs(), static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack)
        ) {
            return 0;
        }

        $flags_arg = ArgumentsAnalyzer::getArgByPositionOrName($item->getArgs(), 1, 'flags');

        // without flags, it has none
        [$certain_bits, $possible_bits] = $flags_arg !== null
            ? ConstantFlags::getBits($statements_analyzer, $flags_arg->value)
            : [0, 0];

        return self::getRemovedTaints($certain_bits, $possible_bits);
    }

    /**
     * What a call PHP code doesn't make (see Codebase::addTaintedCall()) of json_encode() removes, with the number and
     * the types of its arguments, as for a PHP call
     *
     * @param array<int, Union> $argument_types
     * @psalm-pure
     */
    public static function getWiredCallRemovedTaints(int $argument_count, array $argument_types): int
    {
        [$certain_bits, $possible_bits] = $argument_count > 1
            ? ConstantFlags::getTypeBits($argument_types[1] ?? null)
            : [0, 0];

        return self::getRemovedTaints($certain_bits, $possible_bits);
    }

    /**
     * What a call of json_encode() removes with the bits its flags have for sure, and those they may have
     *
     * @psalm-pure
     */
    private static function getRemovedTaints(int $certain_bits, int $possible_bits): int
    {
        $removed_taints = 0;

        // every control character is escaped, so the output holds no CR, LF or NUL (the layout of
        // JSON_PRETTY_PRINT has LF)
        if (($possible_bits & JSON_PRETTY_PRINT) === 0) {
            $removed_taints |= TaintKind::INPUT_HEADER;
        }

        if (($certain_bits & self::HTML_FLAGS) === self::HTML_FLAGS) {
            $removed_taints |= TaintKind::INPUT_HTML;
        }

        return $removed_taints;
    }
}
