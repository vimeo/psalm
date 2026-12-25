<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;

/**
 * Names `$this` without the templates of its class: `Box<T>&static` becomes `Box&static`
 *
 * @internal
 */
final class OwnTemplatesRemover extends MutableTypeVisitor
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(private readonly Codebase $codebase)
    {
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TGenericObject
            && $this->codebase->classlike_storage_provider->has($type->value)
            && ClassAnalyzer::hasOwnTemplates(
                $this->codebase->classlike_storage_provider->get($type->value),
                $type,
            )
        ) {
            $type = new TNamedObject(
                $type->value,
                $type->is_static,
                $type->definite_class,
                $type->extra_types,
                $type->from_docblock,
            );
        }

        return null;
    }
}
