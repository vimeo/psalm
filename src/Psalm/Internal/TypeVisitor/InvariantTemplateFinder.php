<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Storage\TemplateVariance;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

use function in_array;

/**
 * Finds whether a type names one of the given templates in an invariant argument of a generic object (`Box<T>`)
 *
 * @internal
 */
final class InvariantTemplateFinder extends TypeVisitor
{
    private bool $found = false;

    /**
     * @param list<array{string, string}> $templates `[class, template]`
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
        private readonly array $templates,
    ) {
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if (!$type instanceof TGenericObject || !$this->codebase->classlike_storage_provider->has($type->value)) {
            return null;
        }

        $storage = $this->codebase->classlike_storage_provider->get($type->value);

        foreach ($type->type_params as $offset => $type_param) {
            if ($storage->getTemplateVariance($offset) !== TemplateVariance::Invariant
                || $type->getProjection($offset) === TypeArgumentProjection::Covariant
            ) {
                continue;
            }

            foreach ($type_param->getTemplateTypes() as $template) {
                if (in_array([$template->defining_class, $template->param_name], $this->templates, true)) {
                    $this->found = true;

                    return self::STOP_TRAVERSAL;
                }
            }
        }

        return null;
    }

    /**
     * @psalm-mutation-free
     */
    public function found(): bool
    {
        return $this->found;
    }
}
