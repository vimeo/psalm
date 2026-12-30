<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ParamsProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\PatternGroups;
use Psalm\Plugin\EventHandler\Event\FunctionParamsProviderEvent;
use Psalm\Plugin\EventHandler\FunctionParamsProviderInterface;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use const PREG_OFFSET_CAPTURE;
use const PREG_UNMATCHED_AS_NULL;

/**
 * The callback gets the groups of a match, which always hold the whole match: those a literal pattern has, as
 * `preg_match()` gives them. With PREG_UNMATCHED_AS_NULL the groups that didn't match are null, and with
 * PREG_OFFSET_CAPTURE each of them is a pair of the text and its offset
 *
 * @internal
 */
final class PregReplaceCallbackParamsProvider implements FunctionParamsProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return [
            'preg_replace_callback',
        ];
    }

    /**
     * @return ?list<FunctionLikeParameter>
     */
    #[Override]
    public static function getFunctionParams(FunctionParamsProviderEvent $event): ?array
    {
        $statements_source = $event->getStatementsSource();
        if (!$statements_source instanceof StatementsAnalyzer) {
            return null;
        }

        // the params of the stub apply, unless the arguments tell more
        $params = $statements_source->getCodebase()->functions->getStorage(
            $statements_source,
            'preg_replace_callback',
        )->params;

        $args = $event->getCallArgs();
        foreach ($args as $arg) {
            if ($arg->unpack) {
                return $params;
            }
        }

        $flags_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 5, 'flags');
        $flags_type = $flags_arg !== null
            ? SimpleTypeInferer::inferArgType($statements_source, $flags_arg->value, $event->getContext())
            : Type::getInt(false, 0);

        if ($flags_type === null || !$flags_type->isSingleIntLiteral()) {
            return $params;
        }

        $flags = $flags_type->getSingleIntLiteral()->value;

        if (($flags & ~(PREG_UNMATCHED_AS_NULL | PREG_OFFSET_CAPTURE)) !== 0) {
            return $params;
        }

        $pattern_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 0, 'pattern');
        $pattern_type = $pattern_arg !== null
            ? SimpleTypeInferer::inferArgType($statements_source, $pattern_arg->value, $event->getContext())
            : null;
        $pattern = $pattern_type !== null && $pattern_type->isSingleStringLiteral()
            ? $pattern_type->getSingleStringLiteral()->value
            : null;

        // the callback only gets matches, which hold the whole match at least
        $matches = new Union([
            ($pattern !== null ? PatternGroups::getMatches($pattern, $flags) : null)
                ?? TKeyedArray::make(
                    [PatternGroups::getGroupType(Type::getString(), false, $flags)],
                    null,
                    [Type::getArrayKey(), PatternGroups::getGroupType(Type::getString(), true, $flags)],
                ),
        ]);

        foreach ($params as $position => $param) {
            if ($param->name !== 'callback' || !$param->type) {
                continue;
            }

            $callback_types = [];
            foreach ($param->type->getAtomicTypes() as $atomic_type) {
                if ($atomic_type instanceof TCallable && isset($atomic_type->params[0])) {
                    $callback_params = $atomic_type->params;
                    $callback_params[0] = $callback_params[0]->setType($matches);
                    $atomic_type = $atomic_type->replace($callback_params, $atomic_type->return_type);
                }

                $callback_types[] = $atomic_type;
            }

            $params[$position] = $param->setType(new Union($callback_types));
        }

        return $params;
    }
}
