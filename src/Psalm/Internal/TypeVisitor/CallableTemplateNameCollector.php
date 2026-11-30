<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

use function str_contains;
use function str_starts_with;

/**
 * The names a type uses for templates and for classes of the global namespace, which a name given to a template
 * of a callable in it must not hide: those of the templates the callables in it declare too, as they may refer to
 * the template named
 *
 * @internal
 */
final class CallableTemplateNameCollector extends TypeVisitor
{
    /** @var array<string, true> */
    private array $names = [];

    /**
     * @param ?string $binder_owner the owner of the templates being named, whose names as written don't count
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly ?string $binder_owner = null,
    ) {
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TTemplateParam
            || $type instanceof TTemplateParamClass
            || $type instanceof TTemplateKeyOf
            || $type instanceof TTemplateValueOf
            || $type instanceof TConditional
        ) {
            // the names written for the templates of callables being parsed are no names of the type
            if (!CallableTemplates::isSlotOwner($type->defining_class)
                && $type->defining_class !== $this->binder_owner
                && !str_starts_with($type->defining_class, CallableTemplates::PARSE_OWNER)
            ) {
                $this->names[$type->param_name] = true;
            }
        } elseif (($type instanceof TCallable || $type instanceof TClosure) && $type->templates !== null) {
            foreach ($type->templates as $template) {
                $this->names[$template->name] = true;
            }
        } elseif ($type instanceof TNamedObject && !str_contains($type->value, '\\')) {
            $this->names[$type->value] = true;
        }

        return null;
    }

    /**
     * @return array<string, true>
     * @psalm-mutation-free
     */
    public function getNames(): array
    {
        return $this->names;
    }
}
