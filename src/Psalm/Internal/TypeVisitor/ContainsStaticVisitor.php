<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplatePropertiesOf;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\TypeNode;

use function strtolower;

/**
 * @internal
 */
final class ContainsStaticVisitor extends TypeFinder
{
    private bool $in_offset = false;

    /**
     * @param bool $declared_only whether only `static` as declared counts, not a type it was resolved to
     * @param bool $with_class_constants whether a constant of `static` (`static::NAME`) counts outside of an offset
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly bool $declared_only = false,
        private readonly bool $with_class_constants = false,
    ) {
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TNamedObject
            && ($type->value === 'static' || (!$this->declared_only && $type->is_static))
        ) {
            return self::STOP_TRAVERSAL;
        }

        // `T[static::KEY]` reads the class the method is called on, wherever the offset names it
        if ($type instanceof TTemplateIndexedAccess) {
            $in_offset = $this->in_offset;
            $this->in_offset = true;
            $in_type_offset = $this->isIn($type->offset);
            $this->in_offset = $in_offset;

            return $in_type_offset ? self::STOP_TRAVERSAL : self::DONT_TRAVERSE_CHILDREN;
        }

        if (($this->in_offset || $this->with_class_constants)
            && $type instanceof TClassConstant
            && strtolower($type->fq_classlike_name) === 'static'
        ) {
            return self::STOP_TRAVERSAL;
        }

        // unlike that of a template parameter, their bound is not a child node
        if ($type instanceof TTemplateKeyOf
            || $type instanceof TTemplateValueOf
            || $type instanceof TTemplatePropertiesOf
        ) {
            return $this->isIn($type->as) ? self::STOP_TRAVERSAL : null;
        }

        return null;
    }
}
