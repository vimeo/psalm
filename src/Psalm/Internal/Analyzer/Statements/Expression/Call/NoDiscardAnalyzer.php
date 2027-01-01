<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use Psalm\Context;
use Psalm\Storage\FunctionLikeStorage;

/**
 * @internal
 * @psalm-immutable
 */
final class NoDiscardAnalyzer
{
    /**
     * Whether discarding this call's return value should be reported.
     *
     * PHP 8.5's `#[\NoDiscard]` requires callers to use the return value. Unlike Psalm's
     * pure-call check this is independent of purity and of `findUnusedVariables`, matching the
     * runtime behaviour. The check is not gated on the analysis PHP version: the attribute is a
     * static contract that is routinely polyfilled onto older codebases, so it is enforced on
     * any version. `@psalm-suppress` silences a report.
     *
     * PHP reads the attribute of the method that runs and does not inherit it. A call that resolves to an
     * interface or abstract method is reported from that declaration, the only one known here. A call that
     * resolves to an implementation without the attribute is not reported.
     *
     * `(void)` needs no special case here: it analyses its operand with `inside_general_use`,
     * so `$context->insideUse()` is already true by the time the call is reached.
     *
     * @psalm-mutation-free
     */
    public static function isDiscardReported(
        Context $context,
        FunctionLikeStorage $storage,
        bool $is_first_class_callable,
    ): bool {
        if (($storage->flags & FunctionLikeStorage::NO_DISCARD) === 0
            || $is_first_class_callable
            || $context->collect_initializations
            || $context->inside_unset
            || $context->insideUse()
        ) {
            return false;
        }

        // A void/never native return has nothing to discard. PHP rejects such a declaration
        // outright (reported as InvalidAttribute), so this is only a defensive guard.
        $return_type = $storage->signature_return_type;

        return $return_type === null || (!$return_type->isVoid() && !$return_type->isNever());
    }
}
