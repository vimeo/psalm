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

/**
 * The names the signatures of callables use, which a name given to a template of one of them must not be: those of
 * the templates of the scope around them, of the templates that callables in them declare, and of the classes of
 * the global namespace
 *
 * @internal
 */
final class CallableTemplateNameCollector extends TypeVisitor
{
    /** @var array<string, true> */
    private array $names = [];

    /** @var array<string, true> */
    private array $callable_template_names = [];

    /** @var array<string, true> */
    private array $class_names = [];

    /**
     * @param non-empty-list<TCallable|TClosure> $callables
     * @return array{array<string, true>, array<string, true>, array<string, true>} the names the signatures use,
     *     the names of the templates of callable types used in them, which may be those the callables declare
     *     themselves, and the names of the classes of the global namespace they use
     * @psalm-capabilities read-props
     */
    public static function collect(array $callables): array
    {
        $collector = new self();

        foreach ($callables as $callable) {
            // not the names the callable declares itself
            $collector->traverse($callable->setTemplates(null));

            if ($callable->templates !== null) {
                $collector->traverseArray($callable->templates);
            }
        }

        return [$collector->names, $collector->callable_template_names, $collector->class_names];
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
            if ($type->defining_class === CallableTemplates::OWNER) {
                $this->callable_template_names[$type->param_name] = true;
            } else {
                $this->names[$type->param_name] = true;
            }
        } elseif (($type instanceof TCallable || $type instanceof TClosure) && $type->templates !== null) {
            foreach ($type->templates as $template) {
                $this->names[$template->name] = true;
            }
        } elseif ($type instanceof TNamedObject && !str_contains($type->value, '\\')) {
            $this->names[$type->value] = true;
            $this->class_names[$type->value] = true;
        }

        return null;
    }
}
