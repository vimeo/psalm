<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use InvalidArgumentException;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_slice;
use function array_values;
use function count;
use function explode;
use function implode;
use function ltrim;
use function preg_replace;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcmp;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function trim;
use function uasort;
use function usort;

/**
 * Answers about the classes and functions of the codebase from their declarations, without analysing a file
 *
 * @internal
 */
final class SymbolIndex
{
    private const MAX_RESULTS = 100;

    private readonly Config $config;

    /** @psalm-capabilities read-props */
    public function __construct(private readonly Codebase $codebase)
    {
        $this->config = $codebase->config;
    }

    /**
     * The classes and functions whose name has the query in it, and the members of the project's classes
     */
    public function search(string $query): string
    {
        $query = self::normalize($query);
        $parts = explode('::', strtolower($query), 2);
        $member_query = isset($parts[1]) ? ltrim($parts[1], '$') : null;
        $name_query = $member_query ?? ltrim($parts[0], '$');

        if ($name_query === '') {
            throw new ToolError('`query` is empty.');
        }

        /** @var array<string, array{int, string}> $found the rank and the description of each symbol */
        $found = [];

        foreach ($this->codebase->classlike_storage_provider->getAll() as $storage) {
            $location = $storage->stmt_location;
            $is_project = $location !== null && $this->config->isInProjectDirs($location->file_path);

            if ($member_query === null) {
                $this->add($found, $storage->name, $name_query, $is_project, self::getKind($storage), $location);
            } elseif (!str_contains(strtolower($storage->name), $parts[0])) {
                continue;
            }

            // those of the dependencies only when their class is named
            if ($is_project || $member_query !== null) {
                foreach ($storage->methods as $method_name => $method) {
                    $this->add(
                        $found,
                        $storage->name . '::' . ($method->cased_name ?? $method_name),
                        $name_query,
                        $is_project,
                        'method',
                        $method->location,
                    );
                }

                foreach ($storage->properties as $name => $property) {
                    $this->add(
                        $found,
                        $storage->name . '::$' . $name,
                        $name_query,
                        $is_project,
                        'property',
                        $property->location,
                    );
                }

                foreach ($storage->constants as $name => $constant) {
                    $this->add(
                        $found,
                        $storage->name . '::' . $name,
                        $name_query,
                        $is_project,
                        'constant',
                        $constant->location,
                    );
                }

                foreach ($storage->enum_cases as $name => $case) {
                    $this->add(
                        $found,
                        $storage->name . '::' . $name,
                        $name_query,
                        $is_project,
                        'case',
                        $case->stmt_location,
                    );
                }
            }
        }

        if ($member_query === null) {
            foreach ($this->codebase->file_storage_provider->getAll() as $file_storage) {
                foreach ($file_storage->functions as $function_id => $function) {
                    $cased_name = $function->cased_name ?? $function_id;
                    $this->add(
                        $found,
                        substr($function_id, 0, -strlen($cased_name)) . $cased_name,
                        $name_query,
                        $this->config->isInProjectDirs($file_storage->file_path),
                        'function',
                        $function->location,
                    );
                }
            }
        }

        if ($found === []) {
            return 'Nothing named like `' . $query . '` found, among the classes and functions that the project'
                . ' declares or uses.';
        }

        uasort($found, static fn(array $a, array $b): int => $a[0] <=> $b[0] ?: strcmp($a[1], $b[1]));

        $lines = [];
        foreach ($found as [, $line]) {
            $lines[] = $line;
        }

        return self::limit($lines);
    }

    /**
     * @param array<string, array{int, string}> $found
     * @param-out array<string, array{int, string}> $found
     */
    private function add(
        array &$found,
        string $name,
        string $query,
        bool $is_project,
        string $kind,
        ?CodeLocation $location,
    ): void {
        $separator = strrpos($name, '::');
        $separator = $separator === false ? strrpos($name, '\\') : $separator + 1;
        $short_name = ltrim(strtolower($separator === false ? $name : substr($name, $separator + 1)), '$');

        if ($short_name === $query || strtolower($name) === $query) {
            $rank = 0;
        } elseif (str_starts_with($short_name, $query)) {
            $rank = 1;
        } elseif (str_contains($short_name, $query)) {
            $rank = 2;
        } elseif (($kind === 'function' || !str_contains($name, '::')) && str_contains(strtolower($name), $query)) {
            $rank = 3;
        } else {
            return;
        }

        $found[$name] = [
            $rank + ($is_project ? 0 : 10),
            $name . ' (' . $kind . $this->formatLocation($location, ', ') . ')',
        ];
    }

    /**
     * The methods, properties and constants of the objects of a type, also the inherited ones
     *
     * @param string $type a type, or its id, as psalm_inspect shows it
     */
    public function members(string $type, ?string $name): string
    {
        // in an id, a template is `T:App\Repository as App\Model` and an enum case is `enum(App\Suit::Hearts)`, which
        // can't be parsed: their members are those of the bound and of the enum
        $parseable_type = (string) preg_replace(
            ['/[^\s,<>(){}|&:]+:[^\s,<>(){}|&]+ as /', '/\benum\(([^():]+)::[^()]+\)/'],
            ['', '$1'],
            self::normalize($type),
        );

        try {
            $union = Type::parseString($parseable_type);
        } catch (TypeParseTreeException $e) {
            throw new ToolError('`' . $type . '` is not a type: ' . $e->getMessage(), 0, $e);
        }

        $output = [];

        foreach ($union->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject) {
                continue;
            }

            foreach ([$atomic_type, ...array_values($atomic_type->extra_types)] as $object_type) {
                if ($object_type instanceof TNamedObject) {
                    $output[] = $this->getMembersOf($object_type, $name === null ? '' : strtolower($name));
                }
            }
        }

        if ($output === []) {
            throw new ToolError('`' . $type . '` has no members: it is not the type of an object.');
        }

        return implode("\n\n", $output);
    }

    private function getMembersOf(TNamedObject $type, string $filter): string
    {
        $class = $this->getClass($type->value);
        $description = $this->describeClass($class);
        $sections = ['Constants' => [], 'Properties' => [], 'Methods' => []];
        $matches = static fn(string $name): bool => $filter === '' || str_contains(strtolower($name), $filter);

        foreach ($class->enum_cases as $name => $_) {
            if ($matches($name)) {
                $sections['Constants'][] = 'case ' . $name;
            }
        }

        foreach ($class->constants as $name => $constant) {
            if (!$matches($name) || isset($class->enum_cases[$name])) {
                continue;
            }

            $constant_type = $constant->type ?? $constant->inferred_type;
            $sections['Constants'][] = self::getVisibility($constant->visibility) . ' const ' . $name
                . ($constant_type === null ? '' : ': ' . $constant_type->getId());
        }

        foreach ($class->declaring_property_ids as $name => $declaring_class) {
            $declaring_storage = $this->getClass($declaring_class);
            $property = $declaring_storage->properties[$name] ?? null;

            if ($property === null || !$matches($name) || self::isPrivateOfAnother(
                $property->visibility,
                $declaring_storage,
                $class,
            )) {
                continue;
            }

            $property_type = $property->type ?? $property->signature_type;
            $sections['Properties'][] = self::getVisibility($property->visibility)
                . ($property->is_static === true ? ' static' : '')
                . ($property->readonly ? ' readonly' : '')
                . ($property_type === null ? '' : ' ' . $this->resolve($property_type, $declaring_storage, $type, null))
                . ' $' . $name . $this->describeOrigin($declaring_storage, $class, $property->location);
        }

        foreach ($class->pseudo_property_get_types as $name => $property_type) {
            if ($matches($name)) {
                $sections['Properties'][] = (isset($class->pseudo_property_set_types[$name])
                    ? '@property '
                    : '@property-read ')
                    . $this->resolve($property_type, $class, $type, null) . ' ' . $name;
            }
        }

        foreach ($class->pseudo_property_set_types as $name => $property_type) {
            if ($matches($name) && !isset($class->pseudo_property_get_types[$name])) {
                $sections['Properties'][] = '@property-write ' . $this->resolve($property_type, $class, $type, null)
                    . ' ' . $name;
            }
        }

        foreach ($class->declaring_method_ids as $method_name => $declaring_id) {
            $declaring_storage = $this->getClass($declaring_id->fq_class_name);
            $method = $declaring_storage->methods[$declaring_id->method_name] ?? null;

            if ($method === null || !$matches($method_name) || self::isPrivateOfAnother(
                $method->visibility,
                $declaring_storage,
                $class,
            )) {
                continue;
            }

            $sections['Methods'][] = $this->formatMethod($method, $method_name, $declaring_storage, $type)
                . $this->describeOrigin($declaring_storage, $class, $method->location);
        }

        foreach ([...$class->pseudo_methods, ...$class->pseudo_static_methods] as $method_name => $method) {
            if ($matches($method_name)) {
                $declaring_storage = $class;

                // a class shares the pseudo methods of its parents
                foreach ($class->parent_classes as $parent_class) {
                    if (!$this->codebase->classlike_storage_provider->has($parent_class)) {
                        continue;
                    }

                    $parent_storage = $this->getClass($parent_class);

                    if (($parent_storage->pseudo_methods[$method_name] ?? null) === $method
                        || ($parent_storage->pseudo_static_methods[$method_name] ?? null) === $method
                    ) {
                        $declaring_storage = $parent_storage;
                    }
                }

                $sections['Methods'][] = '@method '
                    . $this->formatMethod($method, $method_name, $declaring_storage, $type);
            }
        }

        $output = $description;

        foreach ($sections as $title => $lines) {
            if ($lines !== []) {
                $output .= "\n\n" . $title . ":\n" . self::limit($lines);
            }
        }

        return $output;
    }

    /**
     * The classes that extend or implement a class, or use a trait, or the methods that override a method
     */
    public function implementations(string $symbol): string
    {
        $parts = explode('::', self::normalize($symbol), 2);
        $class = $this->getClass($parts[0]);

        return isset($parts[1])
            ? $this->getOverrides($class, strtolower($parts[1]))
            : $this->getDescendants($class);
    }

    private function getDescendants(ClassLikeStorage $class): string
    {
        $class_lc = strtolower($class->name);
        $lines = [];

        foreach ($this->codebase->classlike_storage_provider->getAll() as $storage) {
            $relation = match (true) {
                isset($storage->parent_classes[$class_lc]) => 'extends',
                isset($storage->parent_interfaces[$class_lc]) => 'extends',
                isset($storage->class_implements[$class_lc]) => 'implements',
                isset($storage->used_traits[$class_lc]) => 'uses',
                default => null,
            };

            if ($relation === null || $storage === $class) {
                continue;
            }

            $lines[] = $storage->name . ' (' . ($storage->abstract && !$storage->is_interface ? 'abstract ' : '')
                . self::getKind($storage) . ', ' . $relation . ' it'
                . $this->formatLocation($storage->stmt_location, ', ') . ')';
        }

        if ($lines === []) {
            return 'Nothing extends, implements or uses ' . $class->name . ', among the classes that the project'
                . ' declares or uses.';
        }

        usort($lines, strcmp(...));

        $count = count($lines);

        return $count . ($count === 1 ? ' class extends, implements or uses ' : ' classes extend, implement or use ')
            . $class->name . ":\n" . self::limit($lines);
    }

    /**
     * @param lowercase-string $method_name
     */
    private function getOverrides(ClassLikeStorage $class, string $method_name): string
    {
        $declaring_id = $class->declaring_method_ids[$method_name] ?? null;

        if ($declaring_id === null) {
            throw new ToolError($class->name . ' has no method `' . $method_name . '`.');
        }

        $class = $this->getClass($declaring_id->fq_class_name);
        $class_lc = strtolower($class->name);
        $methods = [];

        foreach ($this->codebase->classlike_storage_provider->getAll() as $storage) {
            $method_id = $storage->declaring_method_ids[$method_name] ?? null;

            if ($method_id === null) {
                continue;
            }

            foreach ($storage->overridden_method_ids[$method_name] ?? [] as $overridden_id) {
                // a class can inherit the method that implements that of its interface
                if (strtolower($overridden_id->fq_class_name) === $class_lc
                    && strtolower($method_id->fq_class_name) !== $class_lc
                ) {
                    $methods[strtolower((string) $method_id)] = $this->describeMethod($method_id);
                }
            }
        }

        $overridden = [];
        foreach ($class->overridden_method_ids[$method_name] ?? [] as $overridden_id) {
            if (strtolower($overridden_id->fq_class_name) !== $class_lc) {
                $overridden[] = $this->describeMethod($overridden_id);
            }
        }

        usort($methods, strcmp(...));
        $name = $this->describeMethod($declaring_id);
        $count = count($methods);

        return ($methods === []
            ? 'Nothing overrides or implements ' . $name . '.'
            : $count . ($count === 1 ? ' method overrides or implements ' : ' methods override or implement ')
                . $name . ":\n" . self::limit($methods))
            . ($overridden === [] ? '' : "\n\nIt overrides or implements:\n" . implode("\n", $overridden));
    }

    private function describeMethod(MethodIdentifier $method_id): string
    {
        $class = $this->getClass($method_id->fq_class_name);
        $method = $class->methods[$method_id->method_name] ?? null;

        return $class->name . '::' . ($method->cased_name ?? $method_id->method_name)
            . ($method !== null && $method->abstract ? ' (abstract' : ' (' . self::getKind($class))
            . $this->formatLocation($method?->location, ', ') . ')';
    }

    private function describeClass(ClassLikeStorage $class): string
    {
        $parent = $class->parent_class;

        if ($parent !== null && $this->codebase->classlike_storage_provider->has($parent)) {
            $parent = $this->getClass($parent)->name;
        }

        return $class->name . ' (' . ($class->abstract && !$class->is_interface ? 'abstract ' : '')
            . ($class->final && !$class->is_enum ? 'final ' : '') . self::getKind($class)
            . $this->formatLocation($class->stmt_location, ', ') . ')'
            . ($parent === null ? '' : ' extends ' . $parent)
            . ($class->class_implements === [] ? '' : ' implements ' . implode(', ', $class->class_implements));
    }

    private function formatMethod(
        MethodStorage $method,
        string $name,
        ClassLikeStorage $declaring_class,
        TNamedObject $type,
    ): string {
        $method_name = strtolower($name);
        $return_type = $method->return_type ?? $method->signature_return_type;

        return ($method->abstract ? 'abstract ' : '')
            . ($method->final ? 'final ' : '')
            . self::getVisibility($method->visibility)
            . ($method->is_static ? ' static' : '')
            . ' function ' . ($method->cased_name ?? $name)
            . '(' . implode(', ', $this->formatParams($method, $declaring_class, $type, $method_name)) . ')'
            . ($return_type === null ? '' : ': ' . $this->resolve($return_type, $declaring_class, $type, $method_name));
    }

    /**
     * @param lowercase-string $method_name
     * @return list<string>
     */
    private function formatParams(
        FunctionLikeStorage $storage,
        ClassLikeStorage $declaring_class,
        TNamedObject $type,
        string $method_name,
    ): array {
        $params = [];

        foreach ($storage->params as $param) {
            $param_type = $param->type ?? $param->signature_type;
            $params[] = ($param_type === null
                ? ''
                : $this->resolve($param_type, $declaring_class, $type, $method_name) . ' ')
                . ($param->by_ref ? '&' : '') . ($param->is_variadic ? '...' : '') . '$' . $param->name
                . self::formatDefault($param);
        }

        return $params;
    }

    /** @psalm-capabilities read-props */
    private static function formatDefault(FunctionLikeParameter $param): string
    {
        if (!$param->is_optional || $param->is_variadic) {
            return '';
        }

        return ' = ' . ($param->default_type instanceof Union ? $param->default_type->getId() : '…');
    }

    /**
     * The type of a member for the objects of $type: with its type arguments, and its class for `static` and `self`
     *
     * @param lowercase-string|null $method_name
     */
    private function resolve(
        Union $member_type,
        ClassLikeStorage $declaring_class,
        TNamedObject $type,
        ?string $method_name,
    ): string {
        $class = $this->getClass($type->value);

        $template_types = ClassTemplateParamCollector::collect(
            $this->codebase,
            $declaring_class,
            $class,
            $method_name,
            $type,
        );

        if ($template_types !== null) {
            $member_type = TemplateInferredTypeReplacer::replace(
                $member_type,
                new TemplateResult([], $template_types),
                $this->codebase,
            );
        }

        return TypeExpander::expandUnion(
            $this->codebase,
            $member_type,
            $declaring_class->is_trait ? $class->name : $declaring_class->name,
            $class->name,
            $class->parent_class,
        )->getId();
    }

    /** @psalm-capabilities read-props */
    private static function isPrivateOfAnother(
        int $visibility,
        ClassLikeStorage $declaring_class,
        ClassLikeStorage $class,
    ): bool {
        return $visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
            && $declaring_class !== $class
            && !$declaring_class->is_trait;
    }

    /** @psalm-capabilities read-props */
    private function describeOrigin(
        ClassLikeStorage $declaring_class,
        ClassLikeStorage $class,
        ?CodeLocation $location,
    ): string {
        if ($declaring_class !== $class) {
            return '  // ' . $declaring_class->name;
        }

        return $location === null ? '' : '  // line ' . $location->getLineNumber();
    }

    /** @psalm-capabilities read-props */
    private function getClass(string $name): ClassLikeStorage
    {
        try {
            return $this->codebase->classlike_storage_provider->get($name);
        } catch (InvalidArgumentException $e) {
            throw new ToolError(
                '`' . $name . '` is not a class that the project declares or uses. Give its fully'
                    . ' qualified name, such as `App\User`: psalm_symbols finds it by a part of it.',
                0,
                $e,
            );
        }
    }

    private function formatLocation(?CodeLocation $location, string $prefix): string
    {
        // PHP's own classes are declared in the stubs of Psalm
        return $location === null || str_ends_with($location->file_path, '.phpstub')
            ? ''
            : $prefix . $this->config->shortenFileName($location->file_path) . ':' . $location->getLineNumber();
    }

    /** @psalm-capabilities read-props */
    private static function getKind(ClassLikeStorage $class): string
    {
        return match (true) {
            $class->is_interface => 'interface',
            $class->is_trait => 'trait',
            $class->is_enum => 'enum',
            default => 'class',
        };
    }

    /** @psalm-pure */
    private static function getVisibility(int $visibility): string
    {
        return match ($visibility) {
            ClassLikeAnalyzer::VISIBILITY_PRIVATE => 'private',
            ClassLikeAnalyzer::VISIBILITY_PROTECTED => 'protected',
            default => 'public',
        };
    }

    /**
     * The name of a symbol without the `\` and the `()` it may be written with
     *
     * @psalm-pure
     */
    public static function normalize(string $symbol): string
    {
        return (string) preg_replace('/\(\)$/', '', ltrim(trim($symbol), '\\'));
    }

    /**
     * @param list<string> $lines
     * @psalm-pure
     */
    private static function limit(array $lines): string
    {
        $count = count($lines);

        return implode("\n", array_slice($lines, 0, self::MAX_RESULTS))
            . ($count > self::MAX_RESULTS
                ? "\n(" . ($count - self::MAX_RESULTS) . ' more not shown, give a longer name)'
                : '');
    }
}
