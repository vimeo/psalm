<?php

declare(strict_types=1);

namespace Psalm\Type;

use Override;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

/**
 * A template a callable type declares for itself, as `T of int = int` in `Closure<T of int = int>(T): T`.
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
     */
    public function __construct(
        public string $name,
        public Union $as,
        public ?Union $default = null,
    ) {
    }

    /**
     * @return static
     * @psalm-capabilities read-props
     */
    public function replace(Union $as, ?Union $default): self
    {
        if ($as === $this->as && $default === $this->default) {
            return $this;
        }

        return new self($this->name, $as, $default);
    }

    #[Override]
    public function visit(TypeVisitor $visitor): bool
    {
        if (!$visitor->traverse($this->as)) {
            return false;
        }

        return !$this->default || $visitor->traverse($this->default);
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

        $node = $node->replace($as, $default);

        return $result;
    }
}
