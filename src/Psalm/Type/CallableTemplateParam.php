<?php

declare(strict_types=1);

namespace Psalm\Type;

use Override;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

/**
 * A template a callable type declares for itself, as `T of int = int` in `Closure<T of int = int>(T): T`. The
 * closure of a function-like whose template has a lower bound (`@template T super Cat`) keeps it.
 *
 * Its occurrences in the signature are template params of its name, as written, and of an owner no function has
 * (see {@see \Psalm\Internal\Type\CallableTemplates}).
 *
 * @api
 */
final class CallableTemplateParam implements TypeNode
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param Union $as the upper bound
     * @param ?Union $default the type the template stands for when a call doesn't infer it
     * @param ?Union $lower_bound the type a call joins with what it infers for the template
     */
    public function __construct(
        public string $name,
        public Union $as,
        public ?Union $default = null,
        public ?Union $lower_bound = null,
    ) {
    }

    /**
     * @return static
     * @psalm-capabilities read-props
     */
    public function replace(Union $as, ?Union $default, ?Union $lower_bound = null): self
    {
        if ($as === $this->as && $default === $this->default && $lower_bound === $this->lower_bound) {
            return $this;
        }

        return new self($this->name, $as, $default, $lower_bound);
    }

    #[Override]
    public function visit(TypeVisitor $visitor): bool
    {
        if (!$visitor->traverse($this->as)) {
            return false;
        }

        if ($this->default && !$visitor->traverse($this->default)) {
            return false;
        }

        return !$this->lower_bound || $visitor->traverse($this->lower_bound);
    }

    /**
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingAnyTypeHint
     */
    #[Override]
    public static function visitMutable(MutableTypeVisitor $visitor, &$node, bool $cloned): bool
    {
        $as = $node->as;
        $result = $visitor->traverse($as);
        $default = $node->default;

        if ($result && $default) {
            $result = $visitor->traverse($default);
        }

        $lower_bound = $node->lower_bound;

        if ($result && $lower_bound) {
            $result = $visitor->traverse($lower_bound);
        }

        $node = $node->replace($as, $default, $lower_bound);

        return $result;
    }
}
