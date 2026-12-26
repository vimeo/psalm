<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeReport;

use Override;
use Psalm\Codebase;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TAnonymousClassInstance;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplatePropertiesOf;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_key_first;
use function dirname;
use function is_string;
use function ksort;
use function rtrim;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function substr_count;

use const SORT_STRING;

/**
 * Gives a type a text that depends neither on the directory of the project, nor on the offsets of the code, nor on the
 * order the type was built in
 *
 * @internal
 */
final class CanonicalNames extends MutableTypeVisitor
{
    private const ROOT = '{root}';

    private readonly string $root;

    /** @var array<string, string> the directories above the root, but those of the top level, like `/tmp` */
    private readonly array $parents;

    /**
     * @psalm-mutation-free
     */
    public function __construct(private readonly Codebase $codebase)
    {
        $this->root = rtrim($codebase->config->base_dir, '/\\');

        $parents = [];
        $label = self::ROOT . '/..';

        for ($parent = dirname($this->root); substr_count(str_replace('\\', '/', $parent), '/') > 1;) {
            $parents[$parent] = $label;
            $label .= '/..';
            $parent = dirname($parent);
        }

        $this->parents = $parents;
    }

    public function print(Union $type): string
    {
        (new TypeVariableResolver($this->codebase, construction_site_only: false))->traverse($type);
        $this->traverse($type);

        return $type->getId();
    }

    /**
     * PHP names an anonymous class after its parent class or its first interface too
     *
     * @psalm-capabilities read-props
     */
    public function getClassName(string $name): string
    {
        $provider = $this->codebase->classlike_storage_provider;

        if (!$provider->has($name)) {
            return $name;
        }

        $storage = $provider->get($name);

        if (!$storage->anonymous) {
            return $name;
        }

        $parent = $storage->parent_class ?? array_key_first($storage->direct_class_interfaces) ?? 'class';

        return ($provider->has($parent) ? $provider->get($parent)->name : $parent) . '@anonymous';
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (($type instanceof TNamedObject
                || $type instanceof TTemplateParam
                || $type instanceof TIterable
                || $type instanceof TObjectWithProperties
                || $type instanceof TCallableObject)
            && $type->extra_types !== []
        ) {
            $type = $this->sortIntersection($type);

            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($type instanceof TAnonymousClassInstance) {
            $type = new TNamedObject($this->getClassName($type->value), $type->is_static);
        } elseif ($type instanceof TNamedObject) {
            $type = $type->setValue($this->getClassName($type->value));
        } elseif ($type instanceof TLiteralClassString) {
            $type = $type->setValue($this->getClassName($type->value));
        } elseif ($type instanceof TLiteralString) {
            $type = $type->setValue($this->withoutRoot($type->value));
        } elseif ($type instanceof TKeyedArray) {
            $type = $this->withoutRootInKeys($type);
        } elseif ($type instanceof TObjectWithProperties) {
            $properties = $type->properties;
            $methods = $type->methods;
            ksort($properties, SORT_STRING);
            ksort($methods, SORT_STRING);
            $type = $type->setProperties($properties)->setMethods($methods);
        } elseif ($type instanceof TClassConstant) {
            $type = new TClassConstant(
                $this->getClassName($type->fq_classlike_name),
                $type->const_name,
                from_static: $type->from_static,
            );
        } elseif ($type instanceof TDependentGetClass) {
            $as_type = $type->as_type;
            $this->traverse($as_type);
            $type = new TDependentGetClass($type->typeof, $as_type);
        } elseif ($type instanceof TTypeVariable) {
            // the resolver leaves those nothing is known of, and those that hold themselves
            $type = new TMixed();
        } elseif ($type instanceof TTemplateParam) {
            $type = new TTemplateParam($type->param_name, $type->as, $this->getOwner($type->defining_class));
        } elseif ($type instanceof TTemplateParamClass) {
            $type = $this->renameTemplateClass($type);
        } elseif ($type instanceof TTemplateKeyOf) {
            $as = $type->as;
            $this->traverse($as);
            $type = new TTemplateKeyOf($type->param_name, $type->defining_class, $as);
        } elseif ($type instanceof TTemplateValueOf) {
            $as = $type->as;
            $this->traverse($as);
            $type = new TTemplateValueOf($type->param_name, $type->defining_class, $as);
        } elseif ($type instanceof TTemplatePropertiesOf) {
            $type = new TTemplatePropertiesOf(
                $type->param_name,
                $type->defining_class,
                $this->renameTemplate($type->as),
                $type->visibility_filter,
            );
        }

        return null;
    }

    private function sortIntersection(
        TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject $type,
    ): Atomic {
        $members = [];
        $closures = [];

        foreach ([$type->setIntersectionTypes([]), ...$type->extra_types] as $member) {
            $this->traverse($member);

            // a closure at the head of an intersection doesn't print the others
            if ($member instanceof TClosure) {
                $closures[$member->getId()] = $member;
            } else {
                $members[$member->getId()] = $member;
            }
        }

        ksort($members, SORT_STRING);
        ksort($closures, SORT_STRING);
        $intersection = null;

        foreach ($members + $closures as $member) {
            $intersection = $intersection?->addIntersectionType($member) ?? $member;
        }

        return $intersection ?? $type;
    }

    /**
     * What `__DIR__` and `__FILE__` make of a literal string
     *
     * @psalm-mutation-free
     */
    private function withoutRoot(string $value): string
    {
        return $this->parents[$value] ?? str_replace($this->root, self::ROOT, $value);
    }

    /**
     * @psalm-capabilities read-props
     */
    private function withoutRootInKeys(TKeyedArray $type): Atomic
    {
        // it prints its shapes, which are traversed too
        if ($type->hasDisjointMembers()) {
            return $type;
        }

        $properties = [];

        foreach ($type->properties as $key => $property) {
            $properties[is_string($key) ? $this->withoutRoot($key) : $key] = $property;
        }

        return $type->setProperties($properties);
    }

    private function renameTemplate(TTemplateParam $type): TTemplateParam
    {
        $as = $type->as;
        $this->traverse($as);

        return (new TTemplateParam($type->param_name, $as, $this->getOwner($type->defining_class)))
            ->setIntersectionTypes($type->extra_types);
    }

    private function renameTemplateClass(TTemplateParamClass $type): TTemplateParamClass
    {
        return new TTemplateParamClass(
            $type->param_name,
            $type->as,
            $type->as_type,
            $this->getOwner($type->defining_class),
            is_interface: $type->is_interface,
            is_enum: $type->is_enum,
            template_bound: $type->template_bound !== null ? $this->renameTemplate($type->template_bound) : null,
            narrowed_bounds: $type->narrowed_bounds,
            union_bound: $type->union_bound,
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    private function getOwner(string $id): string
    {
        if (str_ends_with($id, ':-:closure')) {
            return 'fn-{closure}';
        }

        return str_starts_with($id, 'fn-') ? $id : $this->getClassName($id);
    }
}
