<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeReport;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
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
use function array_keys;
use function dirname;
use function explode;
use function is_string;
use function ksort;
use function preg_match;
use function rtrim;
use function str_ends_with;
use function str_ireplace;
use function str_starts_with;
use function strlen;
use function substr;
use function substr_compare;
use function substr_count;
use function uksort;

use const DIRECTORY_SEPARATOR;
use const SORT_STRING;

/**
 * Gives a type a text that depends neither on the directory of the project, nor on the offsets of the code, nor on the
 * order the type was built in
 *
 * @internal
 */
final class CanonicalNames extends MutableTypeVisitor
{
    /** The length Psalm cuts a literal string at too, without telling the strings with the same start apart */
    private const MAX_LITERAL_LENGTH = 80;

    /**
     * @var array<string, string> the root, and the directories above it but those of the top level, like `/tmp` and
     *     `C:/Users`
     */
    private readonly array $directories;

    /** @var array<string, string>|null */
    private ?array $anonymous_class_names = null;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
        private readonly string $separator = DIRECTORY_SEPARATOR,
    ) {
        $directory = rtrim(Text::withSlashes($codebase->config->base_dir, $separator), '/');
        $directories = [$directory => '{root}'];

        while (substr_count($parent = dirname($directory), '/') > 1) {
            $directories[$parent] = $directories[$directory] . '/..';
            $directory = $parent;
        }

        $this->directories = $directories;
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
            $type = $type->setValue($this->getLiteral($type->value));
        } elseif ($type instanceof TKeyedArray) {
            $type = $this->renameKeys($type);
        } elseif ($type instanceof TObjectWithProperties) {
            $properties = $type->properties;
            $methods = $type->methods;
            ksort($properties, SORT_STRING);
            ksort($methods, SORT_STRING);
            $type = $type->setProperties($properties)->setMethods($methods);
        } elseif ($type instanceof TClassConstant) {
            $type = new TClassConstant($this->getClassName($type->fq_classlike_name), $type->const_name);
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
     * The value of a string without the internal names of anonymous classes, as in `__METHOD__`, and the path of the
     * project, as in `__DIR__`
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getLiteral(string $value): string
    {
        if (preg_match('/_\d+_\d+/', $value) === 1) {
            $this->anonymous_class_names ??= $this->getAnonymousClassNames();
            $value = str_ireplace(
                array_keys($this->anonymous_class_names),
                $this->anonymous_class_names,
                $value,
            );
        }

        // the path of `file:///C:/a` starts after the third slash
        $has_scheme = $this->separator === '\\'
            ? preg_match('~^[a-z][a-z\d+.-]*://(?:/(?=[a-z]:))?~i', $value, $match) === 1
            : preg_match('~^[a-z][a-z\d+.-]*://~i', $value, $match) === 1;
        $start = $has_scheme ? strlen($match[0]) : 0;

        $path = Text::withSlashes($value, $this->separator);

        foreach ($this->directories as $directory => $label) {
            $end = $start + strlen($directory);

            if ($directory !== ''
                && substr_compare($path, $directory, $start, strlen($directory)) === 0
                && ($path[$end] ?? '/') === '/'
            ) {
                $value = substr($value, 0, $start) . $label . substr($path, $end);
                break;
            }
        }

        return Text::shorten($value, self::MAX_LITERAL_LENGTH);
    }

    /**
     * @return array<string, string> the names by the internal ones, the longest first: one can be the start of another
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getAnonymousClassNames(): array
    {
        $names = [];

        foreach (ClassLikeStorageProvider::getAll() as $storage) {
            if ($storage->anonymous) {
                $names[$storage->name] = $this->getClassName($storage->name);
            }
        }

        uksort($names, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return $names;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function renameKeys(TKeyedArray $type): Atomic
    {
        // it prints its shapes, which are traversed too
        if ($type->hasDisjointMembers()) {
            return $type;
        }

        $properties = [];
        $class_strings = [];

        foreach ($type->properties as $key => $property) {
            if (is_string($key)) {
                $is_class_string = isset($type->class_strings[$key]);
                $name = $is_class_string ? $this->getClassName($key) : $this->getLiteral($key);
                $key = $name;

                // different keys can get the same name
                for ($i = 2; isset($properties[$key]); $i++) {
                    $key = $name . '#' . (string) $i;
                }

                if ($is_class_string) {
                    $class_strings[$key] = true;
                }
            }

            $properties[$key] = $property;
        }

        return $type->withItems($properties, $type->fallback_params, $class_strings);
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

        if (!str_starts_with($id, 'fn-')) {
            return $this->getClassName($id);
        }

        [$class, $method] = explode('::', substr($id, strlen('fn-')), 2) + [1 => null];

        return $method !== null ? 'fn-' . $this->getClassName($class) . '::' . $method : $id;
    }
}
