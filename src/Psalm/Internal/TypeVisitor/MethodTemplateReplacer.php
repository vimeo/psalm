<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Type\TypeParser;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * Replaces the templates of a method by those of the same name that a method overriding it declares
 *
 * @internal
 */
final class MethodTemplateReplacer extends MutableTypeVisitor
{
    /**
     * @param array<string, array<string, array{string, Union|null}>> $templates by name and the function-like
     *        declaring them: the one redeclaring them, and the bound they have in it when it is a narrower one
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly array $templates,
    ) {
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TTemplateParam) {
            [$defining_class, $bound] = $this->templates[$type->param_name][$type->defining_class] ?? [null, null];

            if ($defining_class !== null) {
                $type = (new TTemplateParam(
                    $type->param_name,
                    $bound ?? $type->as,
                    $defining_class,
                    [],
                    $type->from_docblock,
                ))->setIntersectionTypes($type->extra_types);
            }
        } elseif ($type instanceof TTemplateParamClass) {
            [$defining_class, $bound] = $this->templates[$type->param_name][$type->defining_class] ?? [null, null];

            if ($defining_class !== null) {
                $type = new TTemplateParamClass(
                    $type->param_name,
                    $type->as,
                    $type->as_type,
                    $defining_class,
                    $type->from_docblock,
                );

                if ($bound !== null) {
                    try {
                        $type = TypeParser::getGenericParamClass(
                            $type->param_name,
                            $bound,
                            $defining_class,
                            $type->from_docblock,
                        );
                    } catch (TypeParseTreeException) {
                        // not the bound of a class name, which the template isn't then either
                    }
                }
            }
        } elseif ($type instanceof TTemplateKeyOf) {
            [$defining_class, $bound] = $this->templates[$type->param_name][$type->defining_class] ?? [null, null];

            if ($defining_class !== null) {
                $type = new TTemplateKeyOf(
                    $type->param_name,
                    $defining_class,
                    $bound ?? $type->as,
                    $type->from_docblock,
                );
            }
        } elseif ($type instanceof TTemplateValueOf) {
            [$defining_class, $bound] = $this->templates[$type->param_name][$type->defining_class] ?? [null, null];

            if ($defining_class !== null) {
                $type = new TTemplateValueOf(
                    $type->param_name,
                    $defining_class,
                    $bound ?? $type->as,
                    $type->from_docblock,
                );
            }
        } elseif ($type instanceof TTemplateIndexedAccess) {
            [$defining_class] = $this->templates[$type->array_param_name][$type->defining_class] ?? [null];

            if ($defining_class !== null
                && isset($this->templates[$type->offset_param_name][$type->defining_class])
            ) {
                $type = new TTemplateIndexedAccess(
                    $type->array_param_name,
                    $type->offset_param_name,
                    $defining_class,
                    $type->from_docblock,
                );
            }
        }

        return null;
    }
}
