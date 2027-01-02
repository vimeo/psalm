<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\NodeFinder;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\MethodIdentifier;

use function count;
use function str_starts_with;

/**
 * The properties of `$this` that the constructor, or the code it runs, may read before they are set
 *
 * @internal
 */
final class ReadsOfUnsetProperties
{
    /** @var array<string, true> */
    public array $property_names = [];

    /** @var array<string, array<string, true>> the ids of the properties that were unset in a call of each method */
    private array $unset_in_calls = [];

    /**
     * Whether a property is unset in this call of the method, and was set in the earlier ones (in another branch)
     *
     * @psalm-external-mutation-free
     */
    public function mayGetNewOnesFrom(MethodIdentifier $method_id, Context $context): bool
    {
        $known = $this->unset_in_calls[(string) $method_id] ?? [];
        $unset = $known;

        foreach ($context->vars_in_scope as $var_id => $type) {
            if (!$type->initialized && str_starts_with($var_id, '$this->')) {
                $unset[$var_id] = true;
            }
        }

        $this->unset_in_calls[(string) $method_id] = $unset;

        return count($unset) > count($known);
    }

    /**
     * Records the properties that are not set yet when the constructor makes a closure that reads them, or that calls
     * a method reading them
     */
    public function addThoseOfClosure(
        StatementsAnalyzer $statements_analyzer,
        Node\FunctionLike $closure,
        Context $context,
    ): void {
        $source = $statements_analyzer->getSource();
        $fetches_and_calls = (new NodeFinder())->find(
            [$closure],
            static fn(Node $node): bool => ($node instanceof PropertyFetch || $node instanceof MethodCall)
                && $node->var instanceof Variable
                && $node->var->name === 'this',
        );

        foreach ($fetches_and_calls as $node) {
            $name = $node instanceof PropertyFetch || $node instanceof MethodCall ? $node->name : null;

            if (!$name instanceof Identifier) {
                continue;
            }

            if ($node instanceof MethodCall) {
                if ($source instanceof FunctionLikeAnalyzer) {
                    // the closure may not run, so what the method sets doesn't count
                    CallAnalyzer::collectSpecialInformation($source, $name->name, clone $context, true);
                }
            } elseif (($context->vars_in_scope['$this->' . $name->name] ?? null)?->initialized === false) {
                $this->property_names[$name->name] = true;
            }
        }
    }
}
