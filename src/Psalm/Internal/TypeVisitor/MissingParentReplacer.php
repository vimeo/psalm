<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_any;
use function strtolower;

/**
 * Replaces the `parent` of a class without a parent, which names no class: an object of it is mixed, and its
 * class-string may name any class
 *
 * @internal
 */
final class MissingParentReplacer extends MutableTypeVisitor
{
    public static function replace(Union $type): Union
    {
        (new self())->traverse($type);

        return $type;
    }

    /**
     * @psalm-capabilities write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof Union) {
            if (array_any($type->getAtomicTypes(), self::isParent(...))) {
                $type = $type->setTypes([new TMixed(false, $type->from_docblock)]);

                return self::DONT_TRAVERSE_CHILDREN;
            }
        } elseif ($type instanceof TClassString) {
            $type = self::replaceInClassString($type);
        }

        return null;
    }

    /**
     * @psalm-pure
     */
    public static function replaceInClassString(TClassString $type): TClassString
    {
        return strtolower($type->as) === 'parent' ? $type->setAs('object', null) : $type;
    }

    /**
     * Whether the type is an object of `parent`, or an intersection with it
     *
     * @psalm-pure
     */
    public static function isParent(Atomic $type): bool
    {
        return $type instanceof TNamedObject
            && (strtolower($type->value) === 'parent'
                || array_any($type->extra_types, self::isParent(...)));
    }
}
