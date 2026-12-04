<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\AddRemoveTaints;

use Override;
use PhpParser;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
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
     * What a call PHP code doesn't make (see Codebase::addTaintedCall()) of one of the functions removes, with the
     * number and the types of its arguments, as for a PHP call
     *
     * @param array<int, Union> $argument_types
     * @psalm-pure
     */
    public static function getWiredCallRemovedTaints(
        int $analysis_php_version_id,
        string $function_id,
        int $argument_count,
        array $argument_types,
    ): int {
        if ($function_id !== 'htmlentities' && $function_id !== 'htmlspecialchars') {
            return 0;
        }

        [$certain_bits] = ConstantFlags::getTypeBits($argument_types[1] ?? null);
        $escapes_quotes = $argument_count > 1
            ? ($certain_bits & ENT_QUOTES) === ENT_QUOTES
            : $analysis_php_version_id >= 8_01_00;

        return $escapes_quotes ? TaintKind::INPUT_HTML | TaintKind::INPUT_HAS_QUOTES : TaintKind::INPUT_HTML;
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
