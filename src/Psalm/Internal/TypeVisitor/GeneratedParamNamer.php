<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Internal\Type\PurityWildcard;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function str_starts_with;
use function strlen;
use function substr;

/**
 * Writes the types of parameters as they are in a docblock, instead of the template generated for a parameter: a
 * conditional type on it is named after the parameter, the parameter's own type is the template's bound, and the purity
 * template of the parameter is `_`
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
                $type->is_condition_widened,
            );

            return null;
        }

        if ($type instanceof TTemplateParam && PurityWildcard::isTemplateName($type->param_name)) {
            $type = new TTemplateParam(PurityWildcard::NAME, $type->as, $type->defining_class);

            return self::DONT_TRAVERSE_CHILDREN;
        }

        if (!$type instanceof Union) {
            return null;
        }

        // the type of a parameter a conditional return type refers to is the template generated for it, bound by the
        // type written in the docblock
        $atomic_types = [];
        $replaced = false;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam
                && str_starts_with($atomic_type->param_name, self::TEMPLATE_PREFIX)
            ) {
                $replaced = true;

                foreach ($atomic_type->as->getAtomicTypes() as $as_atomic_type) {
                    $atomic_types[] = $as_atomic_type;
                }
            } else {
                $atomic_types[] = $atomic_type;
            }
        }

        if ($replaced) {
            $type = $type->setTypes($atomic_types);
        }

        return null;
    }
}
