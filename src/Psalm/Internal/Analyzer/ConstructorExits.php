<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Psalm\Context;
use Psalm\Internal\Scope\PendingReturn;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type\Union;

use function str_starts_with;

/**
 * The `$this->` property state at every `return` of the constructor being checked for property initialisation
 *
 * @internal
 */
final class ConstructorExits
{
    /** @var list<array<string, Union>> */
    public array $states = [];

    /** Whether the analysis of the constructor, or of a method it calls, didn't see all that it assigns */
    public bool $analysis_stopped = false;

    public function __construct(public readonly FunctionLikeStorage $constructor)
    {
    }

    /**
     * Records the state at a `return` of the constructor: at once, or once the finally blocks it runs have run
     */
    public static function record(StatementsAnalyzer $statements_analyzer, Context $context): void
    {
        $source = $statements_analyzer->getSource();

        if ($context->constructor_exits === null
            || !$source instanceof FunctionLikeAnalyzer
            || $source->getFunctionLikeStorage($statements_analyzer) !== $context->constructor_exits->constructor
        ) {
            return;
        }

        if ($context->finally_scope !== null) {
            $context->finally_scope->returns[] = new PendingReturn(
                null,
                $context->constructor_exits,
                $context->vars_in_scope,
                [],
            );

            return;
        }

        $context->constructor_exits->add($context->vars_in_scope);
    }

    /**
     * @param array<string, Union> $vars_in_scope
     * @psalm-external-mutation-free
     */
    public function add(array $vars_in_scope): void
    {
        $state = [];

        foreach ($vars_in_scope as $var_id => $type) {
            if (str_starts_with($var_id, '$this->')) {
                $state[$var_id] = $type;
            }
        }

        $this->states[] = $state;
    }
}
