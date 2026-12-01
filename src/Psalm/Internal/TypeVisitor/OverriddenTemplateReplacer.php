<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\Type\TypeParser;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\Possibilities;
use Psalm\Type;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplatePropertiesOf;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_any;
use function array_key_first;
use function strtolower;

/**
 * Replaces the templates of an overridden method in the types that the overriding method inherits by templates of the
 * overriding method, as if it repeated their `@template` tags: those it declares with the same name, or else new ones
 *
 * @internal
 */
final class OverriddenTemplateReplacer extends MutableTypeVisitor
{
    /**
     * The function-like that declares the replacement and its bound, by the name of the template
     *
     * @var array<string, array{string, Union}>
     */
    private array $replacements = [];

    /**
     * @param MethodStorage $storage the overriding method, which takes the templates
     * @param MethodStorage $own_signature what the overriding method declares itself
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
        private readonly string $class_name,
        private readonly MethodStorage $storage,
        private readonly MethodStorage $own_signature,
        private readonly MethodStorage $overridden_storage,
        private readonly string $overridden_class_name,
    ) {
    }

    /**
     * A type of the overridden method, with the types of the class it is declared in already replaced by those of the
     * overriding class (see Methods::localizeType()), as it is in the overriding method
     */
    public function replace(Union $type): Union
    {
        $this->traverse($type);

        return $type;
    }

    /**
     * The assertions of the overriding method, with those of the overridden method naming its templates that it
     * doesn't make on the same parameter
     *
     * @param array<int, Possibilities> $assertions
     * @param 'assertions'|'if_true_assertions'|'if_false_assertions' $kind
     * @return array<int, Possibilities>
     */
    public function addAssertions(array $assertions, string $kind): array
    {
        $overridden_assertions = match ($kind) {
            'assertions' => $this->overridden_storage->assertions,
            'if_true_assertions' => $this->overridden_storage->if_true_assertions,
            'if_false_assertions' => $this->overridden_storage->if_false_assertions,
        };

        foreach ($overridden_assertions as $offset => $possibilities) {
            if (isset($assertions[$offset])) {
                continue;
            }

            $rule = [];
            $names_template = false;

            foreach ($possibilities->rule as $assertion) {
                $asserted_type = $assertion->getAtomicType();

                if ($asserted_type === null) {
                    $rule[] = $assertion;

                    continue;
                }

                $type = new Union([$asserted_type]);
                $names_template = $names_template || $this->namesTemplate($type, $this->overridden_storage);

                foreach ($this->replace($this->localize($type))->getAtomicTypes() as $atomic_type) {
                    $rule[] = $assertion->setAtomicType($atomic_type);
                }
            }

            if ($names_template) {
                $assertions[$offset] = new Possibilities($possibilities->var_id, $rule);
            }
        }

        return $assertions;
    }

    /**
     * Gives the overriding method a template of the overridden method
     *
     * @return array{string, Union} the function-like declaring it in the overriding method, and its bound there
     */
    private function addTemplate(string $name, string $defining_class, Union $overridden_bound): array
    {
        if (isset($this->replacements[$name])) {
            return $this->replacements[$name];
        }

        $own_defining_class = array_key_first($this->own_signature->template_types[$name] ?? []);

        if ($own_defining_class !== null) {
            $new_defining_class = $this->isDeclaredForAnotherParameter($name) ? $defining_class : $own_defining_class;
        } else {
            $new_defining_class = 'fn-' . strtolower(
                ($this->own_signature->defining_fqcln ?? $this->class_name) . '::'
                    . ($this->own_signature->cased_name ?? ''),
            );

            // the template of another overridden method
            if (isset($this->storage->template_types[$name][$new_defining_class])) {
                $new_defining_class = $defining_class;
            }
        }

        $bound = $this->storage->template_types[$name][$new_defining_class] ?? null;

        if ($bound !== null) {
            return $this->replacements[$name] = [$new_defining_class, $bound];
        }

        $bound = $this->localize($overridden_bound);
        // until its bound, which may name other templates, is replaced too
        $this->replacements[$name] = [$new_defining_class, $bound];
        $bound = $this->replace($bound);
        $template_types = $this->storage->template_types ?? [];
        $template_types[$name][$new_defining_class] = $bound;
        $this->storage->template_types = $template_types;

        if (isset($this->overridden_storage->template_defaults[$name])
            && !isset($this->storage->template_defaults[$name])
        ) {
            $this->storage->template_defaults[$name]
                = $this->replace($this->localize($this->overridden_storage->template_defaults[$name]));
        }

        return $this->replacements[$name] = [$new_defining_class, $bound];
    }

    private function localize(Union $type): Union
    {
        return Methods::localizeType($this->codebase, $type, $this->class_name, $this->overridden_class_name);
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TTemplateIndexedAccess) {
            $array_bound
                = $this->overridden_storage->template_types[$type->array_param_name][$type->defining_class] ?? null;
            $offset_bound
                = $this->overridden_storage->template_types[$type->offset_param_name][$type->defining_class] ?? null;

            if ($array_bound !== null && $offset_bound !== null) {
                [$defining_class] = $this->addTemplate($type->array_param_name, $type->defining_class, $array_bound);
                [$offset_defining_class]
                    = $this->addTemplate($type->offset_param_name, $type->defining_class, $offset_bound);

                if ($offset_defining_class === $defining_class) {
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

        if (!$type instanceof TTemplateParam
            && !$type instanceof TTemplateParamClass
            && !$type instanceof TTemplateKeyOf
            && !$type instanceof TTemplateValueOf
            && !$type instanceof TTemplatePropertiesOf
            && !$type instanceof TConditional
        ) {
            return null;
        }

        $name = $type->param_name;
        $overridden_bound = $this->overridden_storage->template_types[$name][$type->defining_class] ?? null;

        if ($overridden_bound === null) {
            return null;
        }

        [$defining_class, $bound] = $this->addTemplate($name, $type->defining_class, $overridden_bound);

        if ($defining_class === $type->defining_class) {
            return null;
        }

        if ($type instanceof TTemplateParamClass) {
            $class_string = new TTemplateParamClass(
                $name,
                $type->as,
                $type->as_type,
                $defining_class,
                $type->from_docblock,
            );

            if (isset($this->own_signature->template_types[$name])) {
                try {
                    $class_string = TypeParser::getGenericParamClass(
                        $name,
                        $bound,
                        $defining_class,
                        $type->from_docblock,
                    );
                } catch (TypeParseTreeException) {
                    // the override declares it with a bound that no class has
                }
            }

            $type = $class_string;

            return null;
        }

        $type = match (true) {
            $type instanceof TTemplateParam => (new TTemplateParam(
                $name,
                $bound,
                $defining_class,
                [],
                $type->from_docblock,
            ))->setIntersectionTypes($type->extra_types),
            $type instanceof TTemplateKeyOf => new TTemplateKeyOf(
                $name,
                $defining_class,
                $bound,
                $type->from_docblock,
            ),
            $type instanceof TTemplateValueOf => new TTemplateValueOf(
                $name,
                $defining_class,
                $bound,
                $type->from_docblock,
            ),
            $type instanceof TTemplatePropertiesOf => new TTemplatePropertiesOf(
                $name,
                $defining_class,
                new TTemplateParam($name, $bound, $defining_class, [], $type->from_docblock),
                $type->visibility_filter,
                $type->from_docblock,
            ),
            $type instanceof TConditional => new TConditional(
                $name,
                $defining_class,
                $bound,
                $type->conditional_type,
                $type->if_type,
                $type->else_type,
                $type->from_docblock,
                $type->subject_type,
            ),
        };

        return null;
    }

    /**
     * Whether the override documents a parameter with the template it declares with the name of one of the overridden
     * method, and the overridden method doesn't document that parameter with its own: they are then two templates
     *
     * @psalm-capabilities read-props
     */
    private function isDeclaredForAnotherParameter(string $name): bool
    {
        foreach ($this->own_signature->params as $i => $param) {
            if ($param->type !== null
                && $param->has_docblock_type
                && $this->namesTemplate($param->type, $this->own_signature, $name)
                && !$this->namesTemplate(
                    $this->overridden_storage->params[$i]->type ?? Type::getMixed(),
                    $this->overridden_storage,
                    $name,
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a type names a template of a method, or the one of that name
     *
     * @psalm-capabilities read-props
     */
    private function namesTemplate(Union $type, MethodStorage $storage, ?string $name = null): bool
    {
        $collector = new TemplateTypeCollector(true);
        $collector->traverse($type);

        return array_any(
            $collector->getTemplateTypes(),
            static fn(TTemplateParam $template): bool => ($name === null || $template->param_name === $name)
                && isset($storage->template_types[$template->param_name][$template->defining_class]),
        );
    }
}
