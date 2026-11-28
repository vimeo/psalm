<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;

use function str_starts_with;
use function strlen;
use function substr;

/**
 * Names a conditional type on a parameter after the parameter, as it is written in a docblock, instead of the
 * template generated for it
 *
 * @internal
 */
final class GeneratedParamNamer extends MutableTypeVisitor
{
    private const TEMPLATE_PREFIX = 'TGeneratedFromParam';

    /**
     * @param array<int, FunctionLikeParameter> $params
     * @psalm-mutation-free
     */
    public function __construct(private readonly array $params)
    {
    }

    /**
     * @psalm-capabilities read-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TConditional
            && str_starts_with($type->param_name, self::TEMPLATE_PREFIX)
            && isset($this->params[$offset = (int) substr($type->param_name, strlen(self::TEMPLATE_PREFIX))])
        ) {
            $type = new TConditional(
                '$' . $this->params[$offset]->name,
                $type->defining_class,
                $type->as_type,
                $type->conditional_type,
                $type->if_type,
                $type->else_type,
                $type->from_docblock,
                $type->subject_type,
            );
        }

        return null;
    }
}
