<?php

declare(strict_types=1);

namespace Psalm\Internal\Scope;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Type;
use Psalm\Type\Union;

use function strpbrk;

/**
 * @internal
 */
final class FinallyScope
{
    /**
     * The variables at the `return` statements that run this finally before they leave the function-like, to be
     * recorded once the finally has run
     *
     * @var list<array{FunctionLikeAnalyzer, array<string, Union>, array<string, bool>}>
     */
    public array $returns = [];

    /**
     * @param array<string, Union> $vars_in_scope
     * @param ?TryScope $outer_try_scope the try the one of this finally is in
     * @psalm-mutation-free
     */
    public function __construct(
        public array $vars_in_scope,
        public readonly ?TryScope $outer_try_scope = null,
    ) {
    }

    /**
     * What an item or a property held before the try is not known, so what a path to the finally block gives it is not
     * all it may hold: the type of what it belongs to tells.
     *
     * @psalm-pure
     */
    public static function isUnknownBeforeTry(string $var_id): bool
    {
        return strpbrk($var_id, '[>:') !== false;
    }

    /**
     * Adds a variable of a context that goes on to the finally block (return, throw, break, continue, catch)
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addVarAtExit(string $var_id, Union $type, Codebase $codebase): void
    {
        if (isset($this->vars_in_scope[$var_id])) {
            if ($this->vars_in_scope[$var_id] !== $type) {
                $this->vars_in_scope[$var_id] = Type::combineUnionTypes(
                    $this->vars_in_scope[$var_id],
                    $type,
                    $codebase,
                );
            }
        } elseif (!self::isUnknownBeforeTry($var_id)) {
            $this->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true, true);
        }
    }
}
