<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Codebase\AssertionsFromInheritanceResolver;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\Type\TemplateKeyOrValueOf;
use Psalm\Internal\Type\TypeParser;
use Psalm\Storage\FunctionLikeParameter;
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
use function array_filter;
use function array_key_first;
use function array_values;

/**
 * Gives the overriding method the templates of an overridden method that the types it inherits name, as if it repeated
 * their `@template` tags: replaced in these types by the templates it declares with the same name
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
     * The assertions of the overriding method, with those of the overridden method on a parameter one of them names
     * its templates on, that it doesn't make on the same parameter
     *
     * @param array<int, Possibilities> $assertions
     * @param 'assertions'|'if_true_assertions'|'if_false_assertions' $kind
     * @return array<int, Possibilities>
     */
    public function addAssertions(array $assertions, string $kind): array
    {
        $overridden_assertions = match ($kind) {
            'assertions' => ($this->overridden_storage->details?->assertions ?? []),
            'if_true_assertions' => ($this->overridden_storage->details?->if_true_assertions ?? []),
            'if_false_assertions' => ($this->overridden_storage->details?->if_false_assertions ?? []),
        };

        $replaced_assertions = [];
        $templated_var_ids = [];

        foreach ($overridden_assertions as $possibilities) {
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

            $replaced_assertions[] = new Possibilities($possibilities->var_id, $rule);

            if ($names_template) {
                $templated_var_ids[$possibilities->var_id] = true;
            }
        }

        // the others on the same parameter too, as the override asserting on it leaves out all it inherits there
        $templated_assertions = array_values(array_filter(
            $replaced_assertions,
            static fn(Possibilities $possibilities): bool => isset($templated_var_ids[$possibilities->var_id]),
        ));

        return AssertionsFromInheritanceResolver::addInherited($assertions, $templated_assertions);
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

        // one the override doesn't declare stays the one of the overridden method, as in the return type it inherits
        $new_defining_class = $own_defining_class === null || $this->isDeclaredForAnotherParameter($name)
            ? $defining_class
            : $own_defining_class;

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

        if (isset($this->overridden_storage->details?->template_defaults[$name])
            && !isset($this->storage->details?->template_defaults[$name])
        ) {
            $this->storage->ownDetails()->template_defaults[$name]
                = $this->replace($this->localize(($this->overridden_storage->details?->template_defaults ?? [])[$name]));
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

            if ($array_bound !== null) {
                [$defining_class, $bound] = $this->addTemplate(
                    $type->array_param_name,
                    $type->defining_class,
                    $array_bound,
                );

                $type = new TTemplateIndexedAccess(
                    $type->array_param_name,
                    $type->offset,
                    $defining_class,
                    $type->from_docblock,
                    $bound,
                );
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
            $lower_bound = $this->overridden_storage->details?->type_template_lower_bounds[$name] ?? null;

            // `super E` of an interface is what the class gives `E`
            if ($type instanceof TTemplateParam && $lower_bound !== null) {
                $type = $type->replaceSuper($this->localize($lower_bound));
            }

            return null;
        }

        if ($type instanceof TTemplateParamClass) {
            $class_string = new TTemplateParamClass(
                $name,
                $type->as,
                $type->as_type,
                $defining_class,
                $type->from_docblock,
                $type->is_interface,
                $type->is_enum,
                $type->template_bound,
                $type->narrowed_bounds,
                $type->union_bound,
            );

            if (isset($this->own_signature->template_types[$name])) {
                try {
                    $class_string = TypeParser::getGenericParamClass(
                        $name,
                        $bound,
                        $defining_class,
                        $type->from_docblock,
                        $type->is_interface,
                        $type->is_enum,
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
            $type instanceof TTemplateKeyOf || $type instanceof TTemplateValueOf
                => TemplateKeyOrValueOf::withTemplate($type, $name, $defining_class, $bound),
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
                $type->is_condition_widened,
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
                && ($param->flags & FunctionLikeParameter::HAS_DOCBLOCK_TYPE) !== 0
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
