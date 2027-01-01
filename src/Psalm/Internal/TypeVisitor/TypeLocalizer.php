<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateKeyOrValueOf;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TIndexedAccess;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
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
use function array_values;
use function count;

/**
 * @internal
 */
final class TypeLocalizer extends MutableTypeVisitor
{
    private ?TemplateResult $template_result = null;

    /**
     * @param array<string, array<string, Union>> $extends
     * @param ?Codebase $codebase null while the classes are populated: the types computed from templates that take one
     *     are then left as they are
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly array $extends,
        private readonly string $base_fq_class_name,
        private readonly ?Codebase $codebase = null,
    ) {
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (!$type instanceof Union) {
            return null;
        }

        $atomic_types = [];
        $replaced = false;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $localized_types = $this->localizeAtomic($atomic_type);
            $replaced = $replaced || $localized_types !== [$atomic_type];
            $atomic_types = [...$atomic_types, ...$localized_types];
        }

        if ($replaced) {
            // what replaces a template may have the key of another member (`T|array<string, int>`)
            $type = $type->setTypes(TypeCombiner::combine($atomic_types)->getAtomicTypes());
        }

        return null;
    }

    /**
     * @return non-empty-list<Atomic>
     */
    private function localizeAtomic(Atomic $atomic_type): array
    {
        $expression = $this->localizeTemplateExpression($atomic_type);

        if ($expression !== null) {
            return array_values($expression->getAtomicTypes());
        }

        $intersection = $atomic_type instanceof TClassString && !$atomic_type instanceof TTemplateParamClass
            ? $atomic_type->as_type
            : $atomic_type;

        if ($intersection !== null && $this->intersectsTemplate($intersection)) {
            return array_values(TemplateInferredTypeReplacer::replace(
                new Union([$atomic_type]),
                $this->getTemplateResult(),
                null,
            )->getAtomicTypes());
        }

        if ($atomic_type instanceof TTemplateParam && $this->isExtended($atomic_type)) {
            return Methods::getExtendedTemplatedTypes($atomic_type, $this->extends);
        }

        if (!$atomic_type instanceof TTemplateParamClass) {
            return [$atomic_type];
        }

        if (isset($this->extends[$atomic_type->defining_class][$atomic_type->param_name])) {
            $class_strings = self::getClassStringsOf(
                Methods::getExtendedTemplatedTypes(
                    new TTemplateParam($atomic_type->param_name, Type::getMixed(), $atomic_type->defining_class),
                    $this->extends,
                ),
                $atomic_type,
            );

            return $class_strings ?: [$atomic_type];
        }

        $template_bound = $atomic_type->template_bound;

        if ($template_bound === null || !$this->isExtended($template_bound)) {
            return [$atomic_type];
        }

        // `@template C of U`, with U of the class: a template can't be bounded by several classes, so the class-string
        // is then one of those of U
        $extended_bound = Methods::getExtendedTemplatedTypes($template_bound, $this->extends);

        return count($extended_bound) === 1
            ? [$atomic_type->replaceTemplateBound(new Union($extended_bound))]
            : (self::getClassStringsOf($extended_bound, $atomic_type) ?: [$atomic_type]);
    }

    /**
     * @psalm-mutation-free
     */
    private function isExtended(TTemplateParam $template): bool
    {
        return $template->defining_class === $this->base_fq_class_name
            || isset($this->extends[$template->defining_class]);
    }

    /**
     * What a type computed from a template, as `value-of<T>`, is for the argument the class extended gives it: for a
     * template of the class, the same type of that template. It is null for any other type, and where the argument is a
     * union or an intersection with a template.
     */
    private function localizeTemplateExpression(Atomic $atomic_type): ?Union
    {
        if ($atomic_type instanceof TTemplateIndexedAccess) {
            $param_name = $atomic_type->array_param_name;
        } elseif ($atomic_type instanceof TConditional
            || $atomic_type instanceof TTemplateKeyOf
            || $atomic_type instanceof TTemplateValueOf
            || $atomic_type instanceof TTemplatePropertiesOf
        ) {
            $param_name = $atomic_type->param_name;
        } else {
            return null;
        }

        if ($this->codebase === null || !isset($this->extends[$atomic_type->defining_class][$param_name])) {
            return null;
        }

        $template_result = $this->getTemplateResult();
        $bounds = $template_result->lower_bounds[$param_name][$atomic_type->defining_class];

        if (array_any($bounds, static fn(TemplateBound $bound): bool => $bound->type->hasTemplate())) {
            $template = count($bounds) === 1 && $bounds[0]->type->isSingleAtomic()
                ? $bounds[0]->type->getSingleAtomic()
                : null;

            // a conditional is decided by what the template is given, whatever its name
            return $template instanceof TTemplateParam
                && $template->extra_types === []
                && !$atomic_type instanceof TConditional
                ? new Union([self::withTemplate($atomic_type, $template)])
                : null;
        }

        if ($atomic_type instanceof TConditional) {
            $branches = TemplateInferredTypeReplacer::getDecidedBranches(
                $atomic_type,
                $template_result,
                $this->codebase,
            );

            if ($branches !== null) {
                // the branches are those the conditional declares
                (new self($this->extends, $this->base_fq_class_name, $this->codebase))->traverse($branches);
            }

            return $branches;
        }

        if ($atomic_type instanceof TTemplateIndexedAccess) {
            return TemplateInferredTypeReplacer::resolveIndexedAccess($atomic_type, $template_result, $this->codebase)
                // an offset of a template of the method is known once it is called
                ?? new Union([new TIndexedAccess(
                    TemplateInferredTypeReplacer::replace(
                        new Union([new TTemplateParam(
                            $param_name,
                            $atomic_type->as ?? Type::getMixed(),
                            $atomic_type->defining_class,
                        )]),
                        $template_result,
                        $this->codebase,
                    ),
                    $atomic_type->offset,
                    $atomic_type->from_docblock,
                )]);
        }

        $type = TemplateInferredTypeReplacer::replace(new Union([$atomic_type]), $template_result, $this->codebase);

        return TypeExpander::expandUnion($this->codebase, $type, null, null, null);
    }

    /**
     * The same type, computed from $template instead of the template it names
     *
     * @psalm-pure
     */
    private static function withTemplate(
        TTemplateIndexedAccess|TTemplateKeyOf|TTemplateValueOf|TTemplatePropertiesOf $atomic_type,
        TTemplateParam $template,
    ): Atomic {
        return match (true) {
            $atomic_type instanceof TTemplateIndexedAccess => new TTemplateIndexedAccess(
                $template->param_name,
                $atomic_type->offset,
                $template->defining_class,
                $atomic_type->from_docblock,
                new Union([$template]),
            ),
            $atomic_type instanceof TTemplatePropertiesOf => new TTemplatePropertiesOf(
                $template->param_name,
                $template->defining_class,
                $template,
                $atomic_type->visibility_filter,
                $atomic_type->from_docblock,
            ),
            default => TemplateKeyOrValueOf::withTemplate(
                $atomic_type,
                $template->param_name,
                $template->defining_class,
                new Union([$template]),
            ),
        };
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getTemplateResult(): TemplateResult
    {
        return $this->template_result ??= TemplateResult::fromExtendedParams($this->extends);
    }

    /**
     * Whether the type is an intersection with a template to replace, as `T&Countable` or `Foo&T`
     *
     * @psalm-capabilities read-props
     */
    private function intersectsTemplate(Atomic $atomic_type): bool
    {
        if ((!$atomic_type instanceof TNamedObject
                && !$atomic_type instanceof TTemplateParam
                && !$atomic_type instanceof TIterable
                && !$atomic_type instanceof TObjectWithProperties
                && !$atomic_type instanceof TCallableObject)
            || $atomic_type->extra_types === []
            || !array_any(
                [$atomic_type, ...array_values($atomic_type->extra_types)],
                fn(Atomic $part): bool => $part instanceof TTemplateParam
                    && isset($this->extends[$part->defining_class][$part->param_name]),
            )
        ) {
            return false;
        }

        // replacing the templates of a type computed from them takes a Codebase
        return !(new ContainsTemplateExpressionVisitor())->isIn($atomic_type);
    }

    /**
     * The class-strings of the objects of $types, as $class_string: those of a template bounded by several classes, of
     * which a class-string can only have one
     *
     * @param array<Atomic> $types
     * @return list<TClassString>
     * @psalm-pure
     */
    public static function getClassStringsOf(array $types, TClassString $class_string): array
    {
        $class_strings = [];

        foreach ($types as $type) {
            if ($type instanceof TNamedObject) {
                $class_strings[] = new TClassString(
                    $type->value,
                    $type,
                    is_interface: $class_string->is_interface,
                    is_enum: $class_string->is_enum,
                    from_docblock: $class_string->from_docblock,
                );
            } elseif ($type instanceof TTemplateParam) {
                $class_strings[] = TTemplateParamClass::ofTemplate(
                    $type,
                    $class_string->from_docblock,
                    $class_string->is_interface,
                    $class_string->is_enum,
                );
            } elseif ($type instanceof TObject || $type instanceof TMixed) {
                $class_strings[] = new TClassString(
                    is_interface: $class_string->is_interface,
                    is_enum: $class_string->is_enum,
                    from_docblock: $class_string->from_docblock,
                );
            }
        }

        return $class_strings;
    }
}
