<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser\Node;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\NodeFinder;
use Psalm\Context;

use function str_starts_with;
use function strlen;
use function substr;

/**
 * The properties of `$this` that the constructor, or the code it runs, may read before they are set
 *
 * @internal
 */
final class ReadsOfUnsetProperties
{
    /** @var array<string, true> */
    public array $property_names = [];

    /**
     * Records the properties that are not set yet when the constructor calls a method whose code isn't followed
     *
     * @psalm-external-mutation-free
     */
    public function addAll(Context $context): void
    {
        foreach ($context->vars_in_scope as $var_id => $type) {
            if (!$type->initialized && str_starts_with($var_id, '$this->')) {
                $this->property_names[substr($var_id, strlen('$this->'))] = true;
            }
        }
    }

    /**
     * Records the properties that are not set yet when the constructor makes a closure that reads them
     */
    public function addThoseOfClosure(Node\FunctionLike $closure, Context $context): void
    {
        foreach ((new NodeFinder())->findInstanceOf([$closure], PropertyFetch::class) as $fetch) {
            if ($fetch->var instanceof Variable
                && $fetch->var->name === 'this'
                && $fetch->name instanceof Identifier
                && ($context->vars_in_scope['$this->' . $fetch->name->name] ?? null)?->initialized === false
            ) {
                $this->property_names[$fetch->name->name] = true;
            }
        }
    }
}
