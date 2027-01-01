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

/**
 * The properties of `$this` that the constructor, or the code it runs, may read before they are set
 *
 * @internal
 */
final class ReadsOfUnsetProperties
{
    /** @var array<string, true> */
    public array $property_names = [];

    /** @var array<string, true> */
    private array $called_methods = [];

    /**
     * Later calls of a method find the same properties unset, or fewer
     *
     * @psalm-external-mutation-free
     */
    public function isFirstCall(MethodIdentifier $method_id): bool
    {
        if (isset($this->called_methods[(string) $method_id])) {
            return false;
        }

        return $this->called_methods[(string) $method_id] = true;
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
            if ((!$node instanceof PropertyFetch && !$node instanceof MethodCall)
                || !$node->name instanceof Identifier
            ) {
                continue;
            }

            if ($node instanceof MethodCall) {
                if ($source instanceof FunctionLikeAnalyzer) {
                    // the closure may not run, so what the method sets doesn't count
                    CallAnalyzer::collectSpecialInformation($source, $node->name->name, clone $context);
                }
            } elseif (($context->vars_in_scope['$this->' . $node->name->name] ?? null)?->initialized === false) {
                $this->property_names[$node->name->name] = true;
            }
        }
    }
}
