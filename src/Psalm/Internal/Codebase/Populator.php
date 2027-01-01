<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use BackedEnum;
use Closure;
use InvalidArgumentException;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Internal\PhpVisitor\Reflector\FunctionLikeDocblockScanner;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileReferenceProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Type\IterationPurity;
use Psalm\Internal\Type\PurityArguments;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeAlias\ClassTypeAlias;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\ContainsClassLikeVisitor;
use Psalm\Internal\TypeVisitor\ContainsTemplateExpressionVisitor;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeLocalizer;
use Psalm\Issue\CircularReference;
use Psalm\Issue\UndefinedTrait;
use Psalm\IssueBuffer;
use Psalm\Progress\Progress;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\NamedArguments;
use Psalm\Storage\PropertyStorage;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Union;
use UnitEnum;

use function array_any;
use function array_diff_assoc;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_key_last;
use function array_keys;
use function array_merge;
use function array_pop;
use function array_replace_recursive;
use function array_reverse;
use function array_search;
use function count;
use function explode;
use function implode;
use function in_array;
use function min;
use function reset;
use function serialize;
use function spl_object_id;
use function str_starts_with;
use function strpos;
use function strtolower;
use function substr;

use const ARRAY_FILTER_USE_BOTH;

/**
 * @internal
 *
 * Populates file and class information so that analysis can work properly
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class Populator
{
    /**
     * Whether populateCodebase() may share equal values. It only saves memory: most unit tests turn it off, as it takes
     * longer than the analysis of their snippet.
     */
    public bool $may_share_equal_values = true;

    /**
     * The classes whose Traversable purity template has been bound (see bindIterationPurity)
     *
     * @var array<string, true>
     */
    private array $iteration_purity_bound = [];

    /**
     * The class-likes populated without a parent class, an interface or a trait, or without what a class-like they
     * inherit from lacks, by the lowercase name of what they lack: populated again once it is scanned (see
     * repopulateStaleClassLikes())
     *
     * @var array<lowercase-string, array<lowercase-string, ClassLikeStorage>>
     */
    private array $stale_class_storages = [];

    /**
     * The class-likes populated by this call of populateCodebase()
     *
     * @var array<lowercase-string, ClassLikeStorage>
     */
    private array $populated_storages = [];

    /**
     * Whether a taint analysis may read the property_taint_sources of the classes populated
     */
    private bool $tracks_taint_sources = true;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly ClassLikeStorageProvider $classlike_storage_provider,
        private readonly FileStorageProvider $file_storage_provider,
        private readonly ClassLikes $classlikes,
        private readonly FileReferenceProvider $file_reference_provider,
        private readonly Progress $progress,
        private readonly TypeTemplateLowerBounds $type_template_lower_bounds,
    ) {
    }

    /**
     * @param bool $share_equal_values whether equal types and id tables share one instance. Before a fork, the memory
     *        it gives back leaves holes all over the main process, and each analysis worker copies the pages whose
     *        holes it fills: the scan workers share the types instead (see ShutdownScannerTask).
     */
    public function populateCodebase(bool $share_equal_values = true): void
    {
        $this->progress->debug('ClassLikeStorage is populating' . "\n");
        Perf\Collector::step('populate.classlikes');

        $this->tracks_taint_sources = ProjectAnalyzer::getInstance()->getCodebase()->mayRunTaintAnalysis();

        // which unions combining leaves as they are depends on the classes
        TypeExpander::clearCache();

        // before the members of the classes inherit their internal namespaces
        $this->classlikes->markUnshippedCodeInternal();

        foreach ($this->classlike_storage_provider->getNew() as $class_storage) {
            $this->populateClassLikeStorage($class_storage);
        }

        $this->repopulateStaleClassLikes();

        $this->registerMixinDependencies();

        // a class populated before its parents were scanned is populated again, and bound again
        $this->iteration_purity_bound = [];

        Perf\Collector::step('populate.methods');

        $this->addPropertyMutationsOfCalledMethods();
        $this->addStaticPropertyMutationsOfCalledMethods();

        // every method's capabilities are known now: bind what consuming the generators they
        // return, and iterating the iterators their classes are, may do
        foreach ($this->classlike_storage_provider->getNew() as $class_storage) {
            foreach ($class_storage->methods as $method_storage) {
                $this->populateGeneratorPurity($method_storage, $class_storage);
            }
        }

        foreach ($this->classlike_storage_provider->getNew() as $class_storage) {
            $this->bindIterationPurity($class_storage);
        }

        // the overridden methods are populated now, whatever the order the classes were populated in
        $codebase = ProjectAnalyzer::getInstance()->getCodebase();
        $signature_inheritor = new MethodSignatureInheritor($codebase);

        foreach ($this->populated_storages as $class_storage) {
            $signature_inheritor->inherit($class_storage);

            self::replaceInheritorAliases($codebase, $class_storage);
        }

        $populated_storages = $this->populated_storages;
        $this->populated_storages = [];

        $this->progress->debug('ClassLikeStorage is populated' . "\n");

        $this->progress->debug('FileStorage is populating' . "\n");

        Perf\Collector::step('populate.files');

        $all_file_storage = $this->file_storage_provider->getNew();

        // before populateFileStorage() adds the indirect includes to required_file_paths
        $this->completeDeclaringTables($all_file_storage);

        foreach ($all_file_storage as $file_storage) {
            $this->populateFileStorage($file_storage);
        }

        $this->type_template_lower_bounds->rebuild();

        Perf\Collector::step('populate.dependents');

        // only the taint analysis reads the descendants of a class from dependent_classlikes, which otherwise
        // lists the classes extending or implementing it directly
        if ($codebase->mayRunTaintAnalysis()) {
            foreach ($this->classlike_storage_provider->getNew() as $class_storage) {
                $dependents = $class_storage->dependent_classlikes;
                $level = $dependents;

                while ($level !== []) {
                    $next_level = [];

                    foreach ($level as $dependent_classlike_lc => $_) {
                        try {
                            $dependee_storage = $this->classlike_storage_provider->get($dependent_classlike_lc);
                        } catch (InvalidArgumentException) {
                            continue;
                        }

                        $next_level += $dependee_storage->dependent_classlikes;
                    }

                    $level = array_diff_key($next_level, $dependents);
                    $dependents += $level;
                }

                $class_storage->dependent_classlikes = $dependents;
            }

            // the parent classes populated earlier, which only their direct dependents were added to
            foreach ($populated_storages as $class_storage) {
                foreach ($class_storage->parent_classes as $parent_class_lc => $_) {
                    if ($this->classlike_storage_provider->has($parent_class_lc)) {
                        $parent_storage = $this->classlike_storage_provider->get($parent_class_lc);
                        $parent_storage->dependent_classlikes[strtolower($class_storage->name)] = true;
                    }
                }
            }
        }

        $this->progress->debug('FileStorage is populated' . "\n");

        Perf\Collector::step('populate.share_types');

        if ($share_equal_values && $this->may_share_equal_values) {
            self::shareEqualTypes(
                $this->classlike_storage_provider->getNew(),
                $this->file_storage_provider->getNew(),
            );
            $this->shareEqualIdTables();
        }

        ClassLikeStorageProvider::populated();
        FileStorageProvider::populated();
    }

    /**
     * Replaces the type aliases `@psalm-inheritors` names: one imported from another class is only known once every
     * class is scanned. The types are left as they are, as some of their classes may not be scanned.
     */
    private static function replaceInheritorAliases(Codebase $codebase, ClassLikeStorage $storage): void
    {
        if ($storage->details?->inheritors === null) {
            return;
        }

        $types = [];

        foreach ($storage->details?->inheritors->getAtomicTypes() as $type) {
            if ($type instanceof TTypeAlias) {
                $types = [
                    ...$types,
                    ...TypeExpander::expandAtomic($codebase, $type, $storage->name, $storage->name, null),
                ];
            } else {
                $types[] = $type;
            }
        }

        $storage->setDetail('inheritors', new Union($types, ['from_docblock' => true]));
    }

    /**
     * Types are immutable, and most declared ones repeat (`string`, `?array`, `list<int>`), so the scanned
     * methods, functions and properties share one instance per type instead of one per declaration
     *
     * @param array<string, ClassLikeStorage> $class_storages
     * @param array<string, FileStorage> $file_storages
     */
    public static function shareEqualTypes(array $class_storages, array $file_storages): void
    {
        $types = [];

        foreach ($class_storages as $class_storage) {
            foreach ($class_storage->methods as $method_storage) {
                self::shareFunctionLikeTypes($method_storage, $types);

                if ($method_storage->method_details?->own_signature !== null) {
                    self::shareFunctionLikeTypes($method_storage->method_details?->own_signature, $types);
                }
            }

            foreach ($class_storage->properties as $property_storage) {
                [$property_storage->type, $property_storage->signature_type] = self::shareTypes(
                    $property_storage->type,
                    $property_storage->signature_type,
                    $types,
                );
            }
        }

        foreach ($file_storages as $file_storage) {
            foreach ($file_storage->functions as $function_storage) {
                self::shareFunctionLikeTypes($function_storage, $types);
            }
        }
    }

    /**
     * @param array<string, Union> $types
     */
    private static function shareFunctionLikeTypes(FunctionLikeStorage $storage, array &$types): void
    {
        foreach ($storage->params as $param) {
            [$param->type, $param->signature_type] = self::shareTypes($param->type, $param->signature_type, $types);

            if ($param->default_type instanceof Union) {
                $param->default_type = self::shareType($param->default_type, $types);
            }
        }

        [$storage->return_type, $storage->signature_return_type] = self::shareTypes(
            $storage->return_type,
            $storage->signature_return_type,
            $types,
        );
    }

    /**
     * A declaration without a docblock type has the same instance as its type and signature type
     *
     * @param array<string, Union> $types
     * @return array{?Union, ?Union}
     */
    private static function shareTypes(?Union $type, ?Union $signature_type, array &$types): array
    {
        $shared_type = self::shareType($type, $types);

        return [$shared_type, $signature_type === $type ? $shared_type : self::shareType($signature_type, $types)];
    }

    /**
     * A method without its own `@throws`, or with `{@inheritDoc}`, throws what the method it overrides throws
     */
    private static function inheritThrows(MethodStorage $method_storage, MethodStorage $overridden_storage): void
    {
        if (($overridden_storage->thrown?->throws ?? []) && (!($method_storage->thrown?->throws ?? []) || ($method_storage->flags & FunctionLikeStorage::INHERITDOC) !== 0)) {
            $method_storage->setThrown('throws', ($method_storage->thrown?->throws ?? []) + ($overridden_storage->thrown?->throws ?? []));
            $method_storage->setThrown('throw_intersections', ($method_storage->thrown?->throw_intersections ?? []) + ($overridden_storage->thrown?->throw_intersections ?? []));
            $method_storage->setThrown('throws_alone', ($method_storage->thrown?->throws_alone ?? []) + ($overridden_storage->thrown?->throws_alone ?? []));
            $method_storage->setThrown('inherited_throw_templates', ($method_storage->thrown?->inherited_throw_templates ?? []) + ($overridden_storage->thrown?->throw_templates ?? [])
                + ($overridden_storage->thrown?->inherited_throw_templates ?? []));
        }
    }

    /**
     * @param array<string, Union> $types
     */
    private static function shareType(?Union $type, array &$types): ?Union
    {
        if ($type === null) {
            return null;
        }

        // TypeChecker remembers on the type that it checked it without an issue, while a class name is checked again
        // at each place: its casing next to the file's `use` imports, its deprecation, the uses it records
        if ((new ContainsClassLikeVisitor())->isInAny($type->getAtomicTypes())) {
            return $type;
        }

        return $types[serialize($type)] ??= $type;
    }

    /**
     * Classes implementing the same interfaces or extending the same classes repeat the tables of the methods and
     * properties they inherit (one table of overridden methods per method name), so the populated class-likes share
     * one array per table value
     */
    private function shareEqualIdTables(): void
    {
        $tables = [];
        $method_tables = [];
        $class_tables = [];
        // what the class before holds: mostly the same tables, and comparing two is faster than serializing one
        $last_method_tables = [];
        $last_property_tables = [];
        $last = [];

        foreach ($this->classlike_storage_provider->getNew() as $storage) {
            $overridden_method_ids = $storage->overridden_method_ids;
            $table_numbers = [];

            foreach ($overridden_method_ids as $method_name => $ids) {
                if (($last_method_tables[$method_name][0] ?? null) !== $ids) {
                    $last_method_tables[$method_name]
                        = $method_tables[serialize($ids)] ??= [$ids, count($method_tables)];
                }

                [$overridden_method_ids[$method_name], $table_numbers[]] = $last_method_tables[$method_name];
            }

            $class_key = implode(' ', array_keys($overridden_method_ids)) . ' ' . implode(' ', $table_numbers);
            $storage->overridden_method_ids = $class_tables[$class_key] ??= $overridden_method_ids;

            $overridden_property_ids = $storage->overridden_property_ids;

            foreach ($overridden_property_ids as $property_name => $ids) {
                $overridden_property_ids[$property_name]
                    = self::shareTable($ids, $tables, $last_property_tables[$property_name]);
            }

            $storage->overridden_property_ids
                = self::shareTable($overridden_property_ids, $tables, $last['overridden_property_ids']);
            $storage->documenting_method_ids
                = self::shareTable($storage->documenting_method_ids, $tables, $last['documenting_method_ids']);
            $storage->inherited_method_sources
                = self::shareTable($storage->inherited_method_sources, $tables, $last['inherited_method_sources']);
            $storage->class_implements
                = self::shareTable($storage->class_implements, $tables, $last['class_implements']);
            $storage->parent_classes
                = self::shareTable($storage->parent_classes, $tables, $last['parent_classes']);
            $storage->declaring_property_ids
                = self::shareTable($storage->declaring_property_ids, $tables, $last['declaring_property_ids']);
            $storage->appearing_property_ids
                = self::shareTable($storage->appearing_property_ids, $tables, $last['appearing_property_ids']);
            $storage->inheritable_property_ids
                = self::shareTable($storage->inheritable_property_ids, $tables, $last['inheritable_property_ids']);
        }
    }

    /**
     * @template T of array
     * @param T $table
     * @param array<string, array> $tables
     * @param ?array $last_table the table shared last in the same place
     * @return T
     */
    private static function shareTable(array $table, array &$tables, ?array &$last_table): array
    {
        if ($table === []) {
            return $table;
        }

        if ($table !== $last_table) {
            $last_table = $tables[serialize($table)] ??= $table;
        }

        /** @var T */
        return $last_table;
    }

    /**
     * Applies a `@psalm-capabilities` value naming imported type aliases, which the scanner
     * could not resolve because the declaring class may not have been scanned yet.
     */
    private function resolveDeferredCapabilities(ClassLikeStorage|FunctionLikeStorage $storage): void
    {
        if ($storage->details?->capabilities_type === null) {
            return;
        }

        $storage->capabilities = $this->resolveCapabilitiesType($storage->details->capabilities_type) & $storage->capabilities;
        $storage->details->capabilities_type = null;
    }

    /**
     * Replaces the imported type aliases (`@psalm-import-type`) in the bounds of the templates with their types, which
     * the scanner could not resolve: until then, a template bound by one may be a purity template too.
     */
    private function resolveTemplateBoundAliases(ClassLikeStorage|FunctionLikeStorage $storage): void
    {
        if ($storage->template_types === null) {
            return;
        }

        $template_types = $storage->template_types;

        foreach ($template_types as $template_name => $bounds) {
            foreach ($bounds as $defining_class => $bound) {
                if ($bound->hasTypeAlias()) {
                    $template_types[$template_name][$defining_class] = $this->resolveTypeAliases($bound) ?? $bound;
                }
            }
        }

        $storage->template_types = $template_types;
    }

    /**
     * The type with its imported type aliases replaced by their types, or null when one of them can't be resolved
     *
     * @psalm-external-mutation-free
     */
    private function resolveTypeAliases(Union $type, int $depth = 0): ?Union
    {
        $atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TTypeAlias) {
                $atomic_types[] = $atomic;

                continue;
            }

            if ($depth >= 10) {
                return null;
            }

            try {
                $alias_storage = $this->classlike_storage_provider->get($atomic->declaring_fq_classlike_name);
            } catch (InvalidArgumentException) {
                return null;
            }

            $alias = $alias_storage->details?->type_aliases[$atomic->alias_name] ?? null;

            // the types of an alias with templates depend on its arguments: TypeExpander puts them in
            if (!$alias instanceof ClassTypeAlias
                || $alias->replacement_atomic_types === []
                || $alias->template_params !== []
            ) {
                return null;
            }

            $resolved = $this->resolveTypeAliases(new Union($alias->replacement_atomic_types), $depth + 1);

            if ($resolved === null) {
                return null;
            }

            foreach ($resolved->getAtomicTypes() as $resolved_atomic) {
                $atomic_types[] = $resolved_atomic;
            }
        }

        // the alias may be of the same kind as another type of the union, e.g. a second array
        return $type->setTypes(TypeCombiner::combineDeclared($atomic_types)->getAtomicTypes());
    }

    /**
     * Binds the purity template of the Generator (or Iterator, Traversable) a generator function-like
     * returns to what running its body may do: its own capabilities, less reading properties, plus
     * the purity templates it inherits its purity from, which each call binds. A generator
     * function-like without a purity annotation keeps the default, impure.
     */
    private function populateGeneratorPurity(FunctionLikeStorage $storage, ?ClassLikeStorage $class_storage): void
    {
        if (($storage->flags & FunctionLikeStorage::HAS_YIELD) === 0
            || $storage->return_type === null
            || $storage->capabilities === Capabilities::ALL
        ) {
            return;
        }

        $purity_types = [new TCapabilities($storage->capabilities & ~Capabilities::READ_PROPS)];

        foreach ($storage->details?->purity_from_templates ?? [] as $template_name) {
            $bounds = $storage->template_types[$template_name]
                ?? $class_storage->template_types[$template_name]
                ?? [];

            foreach ($bounds as $defining_class => $bound) {
                $purity_types[] = new TTemplateParam($template_name, $bound, $defining_class);
            }
        }

        $storage->return_type = IterationPurity::bindGenerators($storage->return_type, new Union($purity_types));
    }

    /**
     * Binds the purity template of Traversable for a class implementing Iterator or IteratorAggregate
     * that does not bind it itself, to what iterating it may do: the capabilities of its Iterator
     * methods, or of getIterator() and of the iterator that returns. The subtyping
     * `MyIterator <: Iterator[pure]<K, V>` and the override check of the Iterator methods rely on it.
     */
    private function bindIterationPurity(ClassLikeStorage $storage, int $depth = 0): void
    {
        if (isset($this->iteration_purity_bound[$storage->name]) || $depth > 5) {
            return;
        }

        $this->iteration_purity_bound[$storage->name] = true;

        if (($storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
            || !isset($storage->template_extended_params['Traversable']['TPurity'])
            || $this->bindsIterationPurityItself($storage)
        ) {
            return;
        }

        if (isset($storage->template_extended_params['Iterator'])) {
            $purity = Capabilities::NONE;

            foreach (['rewind', 'valid', 'current', 'key', 'next'] as $method_name) {
                $purity |= $this->getIterationMethodCapabilities($storage, $method_name);
            }
        } elseif (isset($storage->template_extended_params['IteratorAggregate'])) {
            $purity = $this->getIterationMethodCapabilities($storage, 'getiterator');

            $iterator_type = $this->getDeclaringMethodStorage($storage, 'getiterator')?->return_type;

            if ($iterator_type === null) {
                $purity = Capabilities::ALL;
            } else {
                foreach ($iterator_type->getAtomicTypes() as $iterator_atomic_type) {
                    $purity |= $this->getIterationPurityOfType($iterator_atomic_type, $depth + 1);
                }
            }
        } else {
            // a Traversable the engine implements
            return;
        }

        // the iterator interfaces only: the purity template of an iterator class it extends
        // without binding (`IteratorIterator`) is what that class was constructed with, which
        // defaults to impure
        foreach ($storage->template_extended_params as $parent_name => $type_map) {
            if (isset($type_map['TPurity'])
                && $this->isTraversableLike($parent_name)
                && ($this->classlike_storage_provider->get($parent_name)->flags & ClassLikeStorage::IS_INTERFACE) !== 0
            ) {
                $storage->template_extended_params[$parent_name]['TPurity']
                    = new Union([new TCapabilities($purity)]);
            }
        }
    }

    /**
     * Whether the class binds the purity template of an iterator interface in its own
     * `@implements`/`@extends`.
     *
     * @psalm-mutation-free
     */
    private function bindsIterationPurityItself(ClassLikeStorage $storage): bool
    {
        foreach ($storage->details?->template_extended_offsets ?? [] as $parent_name => $type_params) {
            if (!$this->isTraversableLike($parent_name)) {
                continue;
            }

            $parent_storage = $this->classlike_storage_provider->get($parent_name);
            $template_name = self::getIterationPurityTemplateName($parent_storage);

            if ($template_name === null) {
                continue;
            }

            $index = array_search($template_name, array_keys($parent_storage->template_types ?? []), true);

            if ($index !== false && isset($type_params[$index])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The purity template that iterating an object of the class is bound to: `TPurity` of the
     * iterator interfaces, or the template of a class passing its own on to them
     * (`@implements Iterator[P]<K, V>`), which its subclasses then bind with `@extends Base[pure]`.
     *
     * @psalm-mutation-free
     */
    private static function getIterationPurityTemplateName(ClassLikeStorage $storage): ?string
    {
        if (isset($storage->template_types['TPurity'])) {
            return 'TPurity';
        }

        // the extended params chain the templates (Traversable's is Iterator's, which is the class's own)
        $purity = $storage->template_extended_params['Traversable']['TPurity'] ?? null;

        while ($purity !== null && $purity->isSingleAtomic()) {
            $purity_atomic = $purity->getSingleAtomic();

            if (!$purity_atomic instanceof TTemplateParam) {
                return null;
            }

            if ($purity_atomic->defining_class === $storage->name) {
                return $purity_atomic->param_name;
            }

            $purity = $storage->template_extended_params[$purity_atomic->defining_class][$purity_atomic->param_name]
                ?? null;
        }

        return null;
    }

    /**
     * @psalm-mutation-free
     */
    private function isTraversableLike(string $fq_class_name): bool
    {
        if (strtolower($fq_class_name) === 'traversable') {
            return true;
        }

        if (!$this->classlike_storage_provider->has($fq_class_name)) {
            return false;
        }

        $storage = $this->classlike_storage_provider->get($fq_class_name);

        return isset($storage->parent_interfaces['traversable']) || isset($storage->class_implements['traversable']);
    }

    /**
     * Adds the properties of `$this` that the methods a method calls on `$this` write, and the calls they pass `$this`
     * to, to those of the method, until nothing changes: the method called may call another one
     */
    private function addPropertyMutationsOfCalledMethods(): void
    {
        // by object id of the method called: the method, and the methods calling it
        $callees = [];
        $callers = [];

        foreach ($this->classlike_storage_provider->getNew() as $class_storage) {
            foreach ($class_storage->methods as $method_storage) {
                if (($method_storage->flags & FunctionLikeStorage::IS_STATIC) !== 0) {
                    continue;
                }

                foreach ($method_storage->called_function_like_ids as $function_like_id => $_) {
                    $callee_storage = $this->getCalledMethodStorage($class_storage, $function_like_id);

                    if ($callee_storage !== null
                        && $callee_storage !== $method_storage
                        && ($callee_storage->flags & FunctionLikeStorage::IS_STATIC) === 0
                    ) {
                        $callee_id = spl_object_id($callee_storage);
                        $callees[$callee_id] = $callee_storage;
                        $callers[$callee_id][] = $method_storage;
                    }
                }
            }
        }

        while ($callees !== []) {
            $changed_callees = [];

            foreach ($callees as $callee_id => $callee_storage) {
                foreach ($callers[$callee_id] as $method_storage) {
                    $changed = false;
                    $property_mutations = $callee_storage->this_property_mutations ?? [];

                    if ($property_mutations !== []) {
                        $method_storage->this_property_mutations = self::mergeMutations(
                            $method_storage->this_property_mutations ?? [],
                            $property_mutations,
                            $changed,
                        );
                    }

                    foreach ($callee_storage->method_details?->this_property_item_mutations ?? [] as $name => $item_mutations) {
                        $method_storage->ownMethodDetails()->this_property_item_mutations[$name] = self::mergeMutations(
                            $method_storage->method_details?->this_property_item_mutations[$name] ?? [],
                            $item_mutations,
                            $changed,
                        );
                    }

                    // what the callbacks it passes to a call write
                    if (isset($callee_storage->details?->param_property_mutations['this'])) {
                        $method_storage->ownDetails()->param_property_mutations['this'] = self::mergeMutations(
                            $method_storage->details?->param_property_mutations['this'] ?? [],
                            ($callee_storage->details?->param_property_mutations ?? [])['this'],
                            $changed,
                        );
                    }

                    // the calls it passes `$this` to, but for a method of a parameter: the caller has other parameters.
                    // A method of a property of `$this` is one of the caller's
                    foreach ($callee_storage->param_calls as $param_call) {
                        if ($param_call[0] === 'this'
                            && (!str_starts_with($param_call[1], '$') || str_starts_with($param_call[1], '$this->'))
                            && !in_array($param_call, $method_storage->param_calls, true)
                        ) {
                            $method_storage->param_calls[] = $param_call;
                            $changed = true;
                        }
                    }

                    $method_id = spl_object_id($method_storage);

                    if ($changed && isset($callers[$method_id])) {
                        $changed_callees[$method_id] = $method_storage;
                    }
                }
            }

            $callees = $changed_callees;
        }
    }

    /**
     * What either of two methods writes: true, for what is written whole, wins over false
     *
     * @template TKey of string
     * @param array<TKey, bool> $mutations
     * @param array<TKey, bool> $added
     * @param-out bool $changed set to true when $added adds something, left as it is otherwise
     * @return array<TKey, bool>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function mergeMutations(array $mutations, array $added, bool &$changed): array
    {
        foreach ($added as $name => $writes_whole) {
            $existing = $mutations[$name] ?? null;

            if ($existing === null || ($writes_whole && !$existing)) {
                $mutations[$name] = $writes_whole;
                $changed = true;
            }
        }

        return $mutations;
    }

    /**
     * The static properties a method writes include those the methods it calls write, as the name each of them has in
     * the callee's class (`self` there is the class of the callee), so a call of the method forgets what is known of
     * them like a call of the callee does
     */
    private function addStaticPropertyMutationsOfCalledMethods(): void
    {
        /** @var array<string, array{MethodStorage, ClassLikeStorage, string}|false> $callees by the id of the call */
        $callees = [];
        // the methods making a call, by its id: those of the class it names or of a child class, and the others
        $forwarding_callers = [];
        $other_callers = [];
        // by object id of the method called: its calls, with the class and the method each names, and what it writes
        // that its callers don't have yet
        $calls = [];
        $added_mutations = [];

        foreach ($this->classlike_storage_provider->getNew() as $class_storage) {
            $class_name_lc = strtolower($class_storage->name);

            foreach ($class_storage->methods as $method_storage) {
                foreach ($method_storage->called_function_like_ids as $call_id => $_) {
                    if (!isset($callees[$call_id])) {
                        $callee = $callees[$call_id] = $this->getCallee($call_id) ?? false;

                        if ($callee !== false) {
                            $callee_id = spl_object_id($callee[0]);
                            $calls[$callee_id][$call_id] = [$callee[1], $callee[2]];

                            if ($callee[0]->details?->static_property_mutations !== null) {
                                $added_mutations[$callee_id] = $callee[0]->details?->static_property_mutations;
                            }
                        }
                    }

                    if ($callees[$call_id] === false || $callees[$call_id][0] === $method_storage) {
                        continue;
                    }

                    $callee_class = strtolower($callees[$call_id][1]->name);

                    if ($callee_class === $class_name_lc || isset($class_storage->parent_classes[$callee_class])) {
                        $forwarding_callers[$call_id][] = $method_storage;
                    } else {
                        $other_callers[$call_id][] = $method_storage;
                    }
                }
            }
        }

        while ($added_mutations !== []) {
            $callee_mutations = $added_mutations;
            $added_mutations = [];

            foreach ($callee_mutations as $callee_id => $mutations) {
                foreach ($calls[$callee_id] as $call_id => [$callee_class_storage, $callee_method_name]) {
                    [$translated, $forwarded] = $this->translateStaticPropertyMutations(
                        $mutations,
                        $callee_class_storage,
                        $callee_method_name,
                    );

                    foreach ([
                        [$other_callers[$call_id] ?? [], $translated],
                        [$forwarding_callers[$call_id] ?? [], $translated + $forwarded],
                    ] as [$callers, $caller_mutations]) {
                        foreach ($callers as $caller_storage) {
                            $caller_id = spl_object_id($caller_storage);

                            foreach ($caller_mutations as $mutation => $writes_property) {
                                $existing = $caller_storage->details?->static_property_mutations[$mutation] ?? null;

                                if ($existing === null || ($writes_property && !$existing)) {
                                    $caller_storage->ownDetails()->static_property_mutations[$mutation] = $writes_property;

                                    if (isset($calls[$caller_id])) {
                                        $added_mutations[$caller_id][$mutation] = $writes_property;
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * The method a call of FunctionLikeStorage::$called_function_like_ids runs, and the class and method the call names
     *
     * @return ?array{MethodStorage, ClassLikeStorage, string}
     * @psalm-mutation-free
     */
    private function getCallee(string $call_id): ?array
    {
        $parts = explode('::', $call_id, 2);

        if (!isset($parts[1]) || !$this->classlike_storage_provider->has($parts[0])) {
            return null;
        }

        $class_storage = $this->classlike_storage_provider->get($parts[0]);
        $method_storage = $this->getDeclaringMethodStorage($class_storage, $parts[1]);

        return $method_storage === null ? null : [$method_storage, $class_storage, $parts[1]];
    }

    /**
     * The static properties a called method writes, as its callers name them
     *
     * @param array<string, bool> $mutations MethodStorage::$static_property_mutations
     * @return array{array<string, bool>, array<string, bool>} for every caller, then what only those forwarding the
     *                                                         class they are called on have in addition
     * @psalm-mutation-free
     */
    private function translateStaticPropertyMutations(
        array $mutations,
        ClassLikeStorage $callee_class_storage,
        string $callee_method_name,
    ): array {
        // `self` and `parent` of the callee are those of the class its method appears in
        $appearing_class_name = $callee_class_storage->appearing_method_ids[$callee_method_name]->fq_class_name
            ?? $callee_class_storage->name;
        $appearing_class_storage = $this->classlike_storage_provider->has($appearing_class_name)
            ? $this->classlike_storage_provider->get($appearing_class_name)
            : $callee_class_storage;

        $translated = [];
        $forwarded = [];

        foreach ($mutations as $mutation => $writes_property) {
            $separator = strpos($mutation, '::$');

            if ($separator === false) {
                continue;
            }

            $mutation_class = substr($mutation, 0, $separator);

            // `self` of a trait is the class using it, which the callee does not tell
            if (($callee_class_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0 && in_array($mutation_class, ['self', 'static'], true)) {
                continue;
            }

            if ($mutation_class === 'static') {
                $forwarded[$mutation] = $writes_property;
            }

            $class_name = match ($mutation_class) {
                'self' => $appearing_class_storage->name,
                'parent' => $appearing_class_storage->parent_class,
                // the class the method is called on: the callee's, or the caller's own when it forwards it
                'static' => $callee_class_storage->name,
                default => $mutation_class,
            };

            if ($class_name !== null) {
                $name = strtolower($class_name) . substr($mutation, $separator);
                $translated[$name] = $writes_property || ($translated[$name] ?? false);
            }
        }

        return [$translated, $forwarded];
    }

    /**
     * The method of `$this` a call of FunctionLikeStorage::$called_function_like_ids of a method of the class runs:
     * one of the class (`$this->m()`, `self::m()`, `static::m()`) or of a parent class (`parent::m()`)
     *
     * @param lowercase-string $function_like_id
     * @psalm-capabilities read-props
     */
    private function getCalledMethodStorage(ClassLikeStorage $storage, string $function_like_id): ?MethodStorage
    {
        $parts = explode('::', $function_like_id, 2);

        if (!isset($parts[1])) {
            return null;
        }

        [$fq_class_name, $method_name] = $parts;

        if ($fq_class_name !== strtolower($storage->name)) {
            if (!isset($storage->parent_classes[$fq_class_name])
                || !$this->classlike_storage_provider->has($fq_class_name)
            ) {
                return null;
            }

            $storage = $this->classlike_storage_provider->get($fq_class_name);
        }

        return $this->getDeclaringMethodStorage($storage, $method_name);
    }

    /**
     * @psalm-mutation-free
     */
    private function getDeclaringMethodStorage(ClassLikeStorage $storage, string $method_name): ?MethodStorage
    {
        $declaring_method_id = $storage->declaring_method_ids[$method_name] ?? null;

        if ($declaring_method_id === null
            || !$this->classlike_storage_provider->has($declaring_method_id->fq_class_name)
        ) {
            return null;
        }

        return $this->classlike_storage_provider->get($declaring_method_id->fq_class_name)
            ->methods[$declaring_method_id->method_name] ?? null;
    }

    /**
     * What calling one of the methods foreach calls implicitly may do beyond the iterator itself:
     * reading its properties is like reading an argument. A method that is missing, or whose
     * purity depends on templates, counts for the worst.
     *
     * @return CapabilitySet
     * @psalm-mutation-free
     */
    private function getIterationMethodCapabilities(ClassLikeStorage $storage, string $method_name): int
    {
        $declaring_method_id = $storage->declaring_method_ids[$method_name] ?? null;
        $method_storage = $this->getDeclaringMethodStorage($storage, $method_name);

        if ($declaring_method_id === null || $method_storage === null) {
            return Capabilities::ALL;
        }

        $declaring_class_storage = $this->classlike_storage_provider->get($declaring_method_id->fq_class_name);

        $capabilities = $method_storage->getWorstCaseCapabilities($declaring_class_storage->template_types ?? [])
            & ~Capabilities::READ_PROPS;

        // what iterating a value of the class may do to whoever iterates it, for whom the
        // iterator's `$this` is another object
        if (($capabilities & Capabilities::WRITE_THIS_PROPS) !== 0) {
            $capabilities |= Capabilities::WRITE_PROPS;
        }

        return $capabilities;
    }

    /**
     * What iterating over a value of a type getIterator() returns may do: the purity template of a
     * Generator/Iterator type, or the one bound for a class, or anything for the rest.
     *
     * @return CapabilitySet
     */
    private function getIterationPurityOfType(Atomic $iterator_atomic_type, int $depth): int
    {
        if (!$iterator_atomic_type instanceof TNamedObject
            || !$this->classlike_storage_provider->has($iterator_atomic_type->value)
        ) {
            return Capabilities::ALL;
        }

        $iterator_storage = $this->classlike_storage_provider->get($iterator_atomic_type->value);

        $this->bindIterationPurity($iterator_storage, $depth);

        if (isset($iterator_storage->template_types['TPurity'])) {
            $index = array_search('TPurity', array_keys($iterator_storage->template_types), true);

            if ($iterator_atomic_type instanceof TGenericObject && isset($iterator_atomic_type->type_params[$index])) {
                return Capabilities::fromType($iterator_atomic_type->type_params[$index]);
            }

            return Capabilities::ALL;
        }

        if (isset($iterator_storage->template_extended_params['Traversable']['TPurity'])) {
            return Capabilities::fromType($iterator_storage->template_extended_params['Traversable']['TPurity']);
        }

        return Capabilities::ALL;
    }

    /**
     * @return CapabilitySet
     * @psalm-mutation-free
     */
    private function resolveCapabilitiesType(Union $type, int $depth = 0): int
    {
        $capabilities = Capabilities::NONE;

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TCapabilities) {
                $capabilities |= $atomic->capabilities;
            } elseif ($atomic instanceof TTemplateParam) {
                $capabilities |= $this->resolveCapabilitiesType($atomic->as, $depth);
            } elseif ($atomic instanceof TTypeAlias && $depth < 10) {
                try {
                    $alias_storage = $this->classlike_storage_provider->get($atomic->declaring_fq_classlike_name);
                } catch (InvalidArgumentException) {
                    return Capabilities::ALL;
                }

                $alias = $alias_storage->details?->type_aliases[$atomic->alias_name] ?? null;

                if (!$alias instanceof ClassTypeAlias
                    || $alias->replacement_atomic_types === []
                    || $alias->template_params !== []
                ) {
                    return Capabilities::ALL;
                }

                $capabilities |= $this->resolveCapabilitiesType(
                    new Union($alias->replacement_atomic_types),
                    $depth + 1,
                );
            } else {
                // not a set of capabilities: the most conservative reading
                return Capabilities::ALL;
            }
        }

        return $capabilities;
    }

    private function populateClassLikeStorage(ClassLikeStorage $storage, array $dependent_classlikes = []): void
    {
        if (($storage->flags & ClassLikeStorage::POPULATED) !== 0) {
            return;
        }

        $fq_classlike_name_lc = strtolower($storage->name);

        if (isset($dependent_classlikes[$fq_classlike_name_lc])) {
            if ($storage->location) {
                IssueBuffer::maybeAdd(
                    new CircularReference(
                        'Circular reference discovered when loading ' . $storage->name,
                        $storage->location,
                    ),
                );
            }

            return;
        }

        $storage_provider = $this->classlike_storage_provider;

        $dependent_classlikes[$fq_classlike_name_lc] = true;

        // a storage populated again still holds the `@method`s, method ids and template bindings it inherited the
        // last time
        self::removeInheritedPseudoMethods($storage);
        self::removeInheritedMethodIds($storage);
        $storage->template_extended_params = null;
        MethodSignatureInheritor::reset($storage);
        self::removePseudoMethodsShadowedByStub($storage);
        $this->resolveAliasesOfTemplatedParents($storage);
        $this->populated_storages[$fq_classlike_name_lc] = $storage;

        // the sources the class declares first, which the inherited ones don't replace (inheritPropertiesFromParent())
        $storage->setDetail('property_taint_sources', []);

        if ($this->tracks_taint_sources) {
            foreach ($storage->properties as $property_name => $property_storage) {
                if ($property_storage->details?->taint_source_types !== null) {
                    $storage->ownDetails()->property_taint_sources[$property_name] = $property_storage->details?->taint_source_types;
                }
            }
        }

        $trait_storages = [];

        foreach ($storage->used_traits as $used_trait_lc => $_) {
            $trait_storage = $this->populateDataFromTrait(
                $storage,
                $storage_provider,
                $dependent_classlikes,
                $used_trait_lc,
            );

            if ($trait_storage !== null) {
                $trait_storages[] = $trait_storage;
            }
        }

        // an adaptation of the class does not apply to the method it declares itself, which PHP uses instead
        foreach ($storage->methods as $method_name_lc => $_) {
            unset($storage->ownDetails()->trait_visibility_map[$method_name_lc], $storage->ownDetails()->trait_final_map[$method_name_lc]);
        }

        // once every trait is in, so that a method of one trait wins over a `@method` of another
        foreach ($trait_storages as $trait_storage) {
            $this->inheritPseudoMethodsOfClassOrTrait($storage, $trait_storage);

            // a __toString() of a trait makes the class Stringable, as one it declares does
            if (isset($trait_storage->class_implements['stringable'])
                && isset($storage->declaring_method_ids['__tostring'])
            ) {
                $storage->class_implements['stringable'] = 'Stringable';
            }
        }

        if ($storage->parent_classes) {
            $this->populateDataFromParentClass(
                $storage,
                $storage_provider,
                $dependent_classlikes,
                reset($storage->parent_classes),
            );
        }

        if (!strpos($fq_classlike_name_lc, '\\')
            && !isset($storage->methods['__construct'])
            && isset($storage->methods[$fq_classlike_name_lc])
            && ($storage->flags & ClassLikeStorage::IS_INTERFACE) === 0
            && ($storage->flags & ClassLikeStorage::IS_TRAIT) === 0
        ) {
            $storage->methods['__construct'] = $storage->methods[$fq_classlike_name_lc];
        }

        $parent_interface_storages = [];

        foreach ($storage->details?->direct_interface_parents ?? [] as $parent_interface_lc => $_) {
            $parent_interface_storage = $this->populateInterfaceDataFromParentInterface(
                $storage,
                $storage_provider,
                $dependent_classlikes,
                $parent_interface_lc,
            );

            if ($parent_interface_storage !== null) {
                $parent_interface_storages[] = $parent_interface_storage;
            }
        }

        // once every parent is in: a method the interface declares wins over the `@method` of any of them, one it
        // inherits only over the `@method` of a parent that doesn't have that method
        foreach ($parent_interface_storages as $parent_interface_storage) {
            self::inheritPseudoMethods(
                $storage,
                $parent_interface_storage,
                static fn(string $method_name): bool => isset($storage->methods[$method_name])
                    || (isset($storage->declaring_method_ids[$method_name])
                        && !isset($parent_interface_storage->declaring_method_ids[$method_name])),
            );
        }

        foreach ($storage->direct_class_interfaces as $implemented_interface_lc => $_) {
            $this->populateDataFromImplementedInterface(
                $storage,
                $storage_provider,
                $dependent_classlikes,
                $implemented_interface_lc,
            );
        }

        // a classlike declaring __toString() implements Stringable without naming it: it gets the templates of
        // Stringable as if it did, unless it already has them through a parent
        if (!isset($storage->template_extended_params['Stringable'])) {
            if (isset($storage->class_implements['stringable'])
                && !isset($storage->direct_class_interfaces['stringable'])
            ) {
                $this->populateDataFromImplementedInterface(
                    $storage,
                    $storage_provider,
                    $dependent_classlikes,
                    'stringable',
                );
            } elseif (isset($storage->parent_interfaces['stringable'])
                && !isset($storage->details?->direct_interface_parents['stringable'])
            ) {
                $this->populateInterfaceDataFromParentInterface(
                    $storage,
                    $storage_provider,
                    $dependent_classlikes,
                    'stringable',
                );
            }
        }

        // an anonymous class has no name, thus no location
        $file_path = ($storage->location ?? $storage->stmt_location)?->file_path;

        if ($file_path !== null) {
            // a name may be a class_alias(): the file of the class-like it stands for is inherited from too
            foreach ([
                ...$storage->parent_interfaces,
                ...array_keys($storage->parent_classes),
                ...$storage->class_implements,
                ...array_keys($storage->used_traits),
            ] as $inherited_name) {
                $inherited_name_lc = strtolower($inherited_name);
                $this->file_reference_provider->addFileInheritanceToClass($file_path, $inherited_name_lc);

                $unaliased_name_lc = $this->classlikes->getUnAliasedNameLc($inherited_name_lc);

                if ($unaliased_name_lc !== $inherited_name_lc) {
                    $this->file_reference_provider->addFileInheritanceToClass($file_path, $unaliased_name_lc);
                }
            }
        }

        $this->resolveDeferredCapabilities($storage);
        $this->resolveTemplateBoundAliases($storage);

        if (($storage->flags & ClassLikeStorage::IS_INTERFACE) !== 0
            && ($storage->flags & ClassLikeStorage::HAS_MUTATIONS_ANNOTATION) === 0
            && $storage->declaring_method_ids === []
            && ($storage->magic?->pseudo_methods ?? []) === []
            && ($storage->magic?->pseudo_static_methods ?? []) === []
            && $storage->declaring_property_ids === []
            && ($storage->magic?->pseudo_property_get_types ?? []) === []
            && ($storage->magic?->pseudo_property_set_types ?? []) === []
        ) {
            // a marker interface does nothing: it is pure
            $storage->setFlag(ClassLikeStorage::IS_MARKER_INTERFACE, true);
            $storage->setFlag(ClassLikeStorage::HAS_MUTATIONS_ANNOTATION, true);
            $storage->capabilities = Capabilities::NONE;
        }

        foreach ($storage->methods as $method) {
            $this->resolveTemplateBoundAliases($method);

            if ($method->details?->capabilities_type !== null) {
                $this->resolveDeferredCapabilities($method);
                FunctionLikeDocblockScanner::applyPurityTemplateLowerBounds($storage, $method);
            }
        }

        if (($storage->flags & ClassLikeStorage::TAINT_SPECIALIZE) !== 0) {
            $storage->capabilities &= Capabilities::TAINT_SPECIALIZED;

            foreach ($storage->properties as $property) {
                if (!$property->is_static) {
                    $property->setFlag(PropertyStorage::READONLY, true);
                    $property->setFlag(PropertyStorage::READONLY_PUBLIC_SET, false);
                    $property->setFlag(PropertyStorage::ALLOW_PRIVATE_MUTATION, false);
                }
            }
        }

        if ($storage->capabilities !== Capabilities::ALL) {
            foreach ($storage->methods as $method) {
                if (($method->flags & FunctionLikeStorage::HAS_MUTATIONS_ANNOTATION) === 0) {
                    $method->capabilities = $storage->capabilities & $method->capabilities;
                }
                $method->setMethodDetail('containing_class_capabilities', $storage->capabilities);
            }

            if ($storage->isMutationFree()) {
                foreach ($storage->properties as $property) {
                    if (!$property->is_static) {
                        $property->setFlag(PropertyStorage::READONLY, true);
                        $property->setFlag(PropertyStorage::READONLY_PUBLIC_SET, false);
                    }
                }
            }
        }

        if (($storage->flags & ClassLikeStorage::SPECIALIZE_INSTANCE) !== 0) {
            foreach ($storage->methods as $method) {
                if (($method->flags & FunctionLikeStorage::IS_STATIC) === 0) {
                    $method->setFlag(FunctionLikeStorage::SPECIALIZE_CALL, true);
                }
            }
        }

        if (($storage->flags & ClassLikeStorage::IS_INTERFACE) === 0 && ($storage->flags & ClassLikeStorage::IS_TRAIT) === 0) {
            foreach ($storage->methods as $method) {
                $method->internal = [...$storage->internal, ...$method->internal];
            }

            foreach ($storage->properties as $property) {
                $property->internal = [...$storage->internal, ...$property->internal];
            }
        }

        $this->inheritPropertyTypes($storage);

        $this->populateOverriddenMethods($storage, $storage_provider);

        $this->shareMethodIdTables($storage);

        $this->progress->debug('Have populated ' . $storage->name . "\n");

        $storage->setFlag(ClassLikeStorage::POPULATED, true);

        foreach ($storage->details?->invalid_dependencies ?? [] as $invalid_dependency => $_) {
            $this->stale_class_storages[strtolower($invalid_dependency)][$fq_classlike_name_lc] = $storage;
        }
    }

    /**
     * @psalm-mutation-free
     */
    private static function returnTypeUsesAMethodTemplate(FunctionLikeStorage $method_storage): bool
    {
        if ($method_storage->return_type === null
            || $method_storage->template_types === null
            || $method_storage->template_types === []
        ) {
            return false;
        }

        return array_any(
            $method_storage->return_type->getTemplateTypes(),
            static fn(TTemplateParam $template): bool => isset($method_storage->template_types[$template->param_name]),
        );
    }

    /**
     * Whether two methods document the same return type and parameter types, so that either of them may document
     * a method implementing both
     */
    private static function documentSameSignature(
        MethodStorage $first,
        string $first_class,
        ?MethodStorage $second,
        string $second_class,
        ClassLikeStorage $implementing_class_storage,
    ): bool {
        if ($second === null) {
            return false;
        }

        $extends = $implementing_class_storage->template_extended_params;

        if (self::getLocalizedTypeId($first->return_type, $first_class, $extends)
                !== self::getLocalizedTypeId($second->return_type, $second_class, $extends)
            || count($first->params) !== count($second->params)
        ) {
            return false;
        }

        foreach ($first->params as $i => $param) {
            if (self::getLocalizedTypeId($param->type, $first_class, $extends)
                !== self::getLocalizedTypeId($second->params[$i]->type, $second_class, $extends)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * The id of a type of a method declared in $declaring_class, as seen from a class extending it
     *
     * @param array<string, array<string, Union>>|null $extends
     */
    private static function getLocalizedTypeId(?Union $type, string $declaring_class, ?array $extends): ?string
    {
        if ($type === null) {
            return null;
        }

        if ($extends !== null) {
            (new TypeLocalizer($extends, $declaring_class))->traverse($type);
        }

        return $type->getId();
    }

    /**
     * Populates again the class-likes populated before what they lack was scanned, as the class-likes implementing an
     * interface or using a trait of a stub (the stubs are scanned after the project): those populated again can make
     * others whole in turn
     */
    private function repopulateStaleClassLikes(): void
    {
        do {
            $repopulated_storages = [];

            // all of them first: those that extend each other would give what they lacked back to one another
            foreach ($this->stale_class_storages as $dependency => $storages) {
                // a class_alias() may only be known now
                if (!$this->classlike_storage_provider->has($this->classlikes->getUnAliasedNameLc($dependency))) {
                    continue;
                }

                unset($this->stale_class_storages[$dependency]);

                foreach ($storages as $fq_classlike_name_lc => $storage) {
                    unset($storage->ownDetails()->invalid_dependencies[$dependency]);
                    $storage->setFlag(ClassLikeStorage::POPULATED, false);
                    $repopulated_storages[$fq_classlike_name_lc] = $storage;
                }
            }

            foreach ($repopulated_storages as $storage) {
                $this->populateClassLikeStorage($storage);
            }
        } while ($repopulated_storages !== []);
    }

    /**
     * Makes $storage, populated from the class or trait $from_lc, populated again with it once what it lacks is
     * scanned (see repopulateStaleClassLikes())
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function inheritStaleness(ClassLikeStorage $storage, string $from_lc): void
    {
        foreach ($this->stale_class_storages as $dependency => $storages) {
            if (isset($storages[$from_lc])) {
                $this->stale_class_storages[$dependency][strtolower($storage->name)] = $storage;
            }
        }
    }

    /**
     * A class often holds method id tables equal to each other or to those of its parent: one array then serves them
     */
    private function shareMethodIdTables(ClassLikeStorage $storage): void
    {
        if ($storage->inheritable_method_ids === $storage->declaring_method_ids) {
            $storage->inheritable_method_ids = $storage->declaring_method_ids;
        }

        if ($storage->appearing_method_ids === $storage->declaring_method_ids) {
            $storage->appearing_method_ids = $storage->declaring_method_ids;
        }

        if ($storage->parent_class === null || !$this->classlike_storage_provider->has($storage->parent_class)) {
            return;
        }

        $parent_storage = $this->classlike_storage_provider->get($storage->parent_class);


        foreach ($storage->overridden_method_ids as $method_name => $overridden_method_ids) {
            if (isset($parent_storage->overridden_method_ids[$method_name])
                && $parent_storage->overridden_method_ids[$method_name] === $overridden_method_ids
            ) {
                $storage->overridden_method_ids[$method_name] = $parent_storage->overridden_method_ids[$method_name];
            }
        }
    }

    private function populateOverriddenMethods(
        ClassLikeStorage $storage,
        ClassLikeStorageProvider $storage_provider,
    ): void {
        $interface_method_implementers = [];
        foreach ($storage->class_implements as $interface) {
            try {
                $implemented_interface = $this->classlikes->getUnAliasedNameLc($interface);
                $implemented_interface_storage = $storage_provider->get($implemented_interface);
            } catch (InvalidArgumentException) {
                continue;
            }

            $implemented_interface_storage->dependent_classlikes[strtolower($storage->name)] = true;

            foreach ($implemented_interface_storage->methods as $method_name => $method) {
                if ($method->visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC) {
                    // the same object for every implementer, which shareMethodIdTables() can then compare
                    $interface_method_implementers[$method_name][]
                        = $implemented_interface_storage->declaring_method_ids[$method_name]
                            ?? new MethodIdentifier($implemented_interface_storage->name, $method_name);
                }
            }
        }

        foreach ($interface_method_implementers as $method_name => $interface_method_ids) {
            // a stub may leave out the methods of the interfaces its class implements: the class then has them as
            // the most derived of these interfaces declares them, unless the CallMap knows the method
            if (($storage->flags & ClassLikeStorage::STUBBED) !== 0
                && ($storage->flags & ClassLikeStorage::ABSTRACT) === 0
                && ($storage->flags & ClassLikeStorage::IS_INTERFACE) === 0
                && ($storage->flags & ClassLikeStorage::IS_TRAIT) === 0
                && !isset($storage->declaring_method_ids[$method_name])
                && (($storage->flags & ClassLikeStorage::USER_DEFINED) !== 0
                    || !InternalCallMapHandler::inCallMap($storage->name . '::' . $method_name))
            ) {
                $interface_method_id = $interface_method_ids[0];

                foreach ($interface_method_ids as $other_interface_method_id) {
                    if (isset($storage_provider->get($other_interface_method_id->fq_class_name)
                        ->parent_interfaces[strtolower($interface_method_id->fq_class_name)])
                    ) {
                        $interface_method_id = $other_interface_method_id;
                    }
                }

                $storage->declaring_method_ids[$method_name] = $interface_method_id;
                $storage->appearing_method_ids[$method_name] = $interface_method_id;
                $storage->inheritable_method_ids[$method_name] = $interface_method_id;
            }

            foreach ($interface_method_ids as $interface_method_id) {
                $storage->overridden_method_ids[$method_name][$interface_method_id->fq_class_name]
                    = $interface_method_id;
            }
        }

        $storage->documenting_method_ids = [];

        // the storage of a method a class takes from a trait is shared by every class using the trait, so what is
        // inherited by one class's method is recorded on the class only
        $method_storages = $storage->methods;

        foreach ($storage->declaring_method_ids as $method_name => $trait_method_id) {
            if (isset($storage->methods[$method_name]) || !isset($storage->overridden_method_ids[$method_name])) {
                continue;
            }

            $trait_storage = $storage_provider->get($trait_method_id->fq_class_name);

            if (($trait_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0 && isset($trait_storage->methods[$trait_method_id->method_name])) {
                $method_storages[$method_name] = $trait_storage->methods[$trait_method_id->method_name];
            }
        }

        foreach ($method_storages as $method_name => $method_storage) {
            $is_own_method = isset($storage->methods[$method_name]);

            if (isset($storage->overridden_method_ids[$method_name])) {
                // whether two overridden methods document it differently
                $has_conflict = false;

                foreach ($storage->overridden_method_ids[$method_name] as $declaring_method_id) {
                    $declaring_class = $declaring_method_id->fq_class_name;
                    $declaring_method_name = $declaring_method_id->method_name;
                    $declaring_class_storage = $this->classlike_storage_provider->get($declaring_class);

                    $declaring_method_storage = $declaring_class_storage->methods[$declaring_method_name]
                        ?? $declaring_class_storage->magic?->pseudo_methods[$declaring_method_name]
                        ?? $declaring_class_storage->magic?->pseudo_static_methods[$declaring_method_name];

                    // a method documenting its params takes the return type of the overridden one only when that
                    // documents it, with no template of its own: the params of the method don't bind it
                    if ((($declaring_method_storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_PARAM_TYPES) !== 0
                            || ($declaring_method_storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_RETURN_TYPE) !== 0)
                        && ($method_storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_RETURN_TYPE) === 0
                        && !$has_conflict
                        && (($method_storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_PARAM_TYPES) === 0
                            || (($declaring_method_storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_RETURN_TYPE) !== 0
                                && !self::returnTypeUsesAMethodTemplate($declaring_method_storage)))
                    ) {
                        $documenting_method_id = $storage->documenting_method_ids[$method_name] ?? null;

                        if ($documenting_method_id === null
                            || isset($declaring_class_storage->parent_interfaces[
                                strtolower($documenting_method_id->fq_class_name)
                            ])
                        ) {
                            $storage->documenting_method_ids[$method_name] = $declaring_method_id;
                        } else {
                            $documenting_class_storage = $this->classlike_storage_provider->get(
                                $documenting_method_id->fq_class_name,
                            );

                            if (($documenting_class_storage->flags & ClassLikeStorage::IS_INTERFACE) !== 0
                                && !isset($documenting_class_storage->parent_interfaces[strtolower($declaring_class)])
                                && !self::documentSameSignature(
                                    $declaring_method_storage,
                                    $declaring_class,
                                    $documenting_class_storage->methods[$documenting_method_id->method_name] ?? null,
                                    $documenting_class_storage->name,
                                    $storage,
                                )
                            ) {
                                unset($storage->documenting_method_ids[$method_name]);
                                $has_conflict = true;
                            }
                        }
                    }

                    // tell the declaring class it's overridden downstream, by a method of this class or of a trait
                    $declaring_method_storage->setFlag(FunctionLikeStorage::OVERRIDDEN_DOWNSTREAM, true);
                    $declaring_method_storage->setFlag(FunctionLikeStorage::OVERRIDDEN_SOMEWHERE, true);

                    if (($declaring_method_storage->flags & FunctionLikeStorage::MUTATION_FREE_ASSUMED) !== 0) {
                        $declaring_method_storage->capabilities = Capabilities::ALL;
                        $declaring_method_storage->setFlag(FunctionLikeStorage::MUTATION_FREE_ASSUMED, false);
                    }

                    if (!$is_own_method) {
                        continue;
                    }

                    self::inheritThrows($method_storage, $declaring_method_storage);

                    // a method without its own tag keeps the tag of the method it overrides, while a method that
                    // disallows named arguments is reported as MethodSignatureMismatch, as the parent allows them
                    if ($method_storage->details?->named_arguments === null
                        && $declaring_method_storage->details?->named_arguments !== null
                        && $declaring_method_storage->details?->named_arguments !== NamedArguments::NOT_ALLOWED
                        && ($method_name !== '__construct' || ($declaring_class_storage->flags & ClassLikeStorage::PRESERVE_CONSTRUCTOR_SIGNATURE) !== 0)
                    ) {
                        $method_storage->setDetail('named_arguments', $declaring_method_storage->details?->named_arguments);
                    }
                }

                if ($is_own_method) {
                    $method_storage->inherited_return_type = isset($storage->documenting_method_ids[$method_name]);
                }
            }
        }
    }

    private function populateDataFromTrait(
        ClassLikeStorage $storage,
        ClassLikeStorageProvider $storage_provider,
        array $dependent_classlikes,
        string $used_trait_lc,
    ): ?ClassLikeStorage {
        try {
            $used_trait_lc = $this->classlikes->getUnAliasedNameLc($used_trait_lc);
            $trait_storage = $storage_provider->get($used_trait_lc);
        } catch (InvalidArgumentException) {
            $this->progress->debug('Populator could not find dependency (' . __LINE__ . ")\n");

            $this->stale_class_storages[strtolower($used_trait_lc)][strtolower($storage->name)] = $storage;

            return null;
        }

        $this->populateClassLikeStorage($trait_storage, $dependent_classlikes);
        $this->inheritStaleness($storage, $used_trait_lc);

        // a constructor of a trait wins over the one of the parent, which the empty one would hide
        if (isset($trait_storage->methods['__construct'])) {
            self::removeEmptyConstructor($storage);
        }

        $this->inheritConstantsFromTrait($storage, $trait_storage);
        $this->inheritMethodsFromParent($storage, $trait_storage);
        $this->inheritPropertiesFromParent($storage, $trait_storage);

        $constructor_id = $storage->declaring_method_ids['__construct'] ?? null;

        // the class has the final constructor of the trait as if it declared it
        if ($constructor_id !== null
            && !isset($storage->methods['__construct'])
            && ($storage_provider->get($constructor_id->fq_class_name)
                ->methods[$constructor_id->method_name]->flags & FunctionLikeStorage::FINAL) !== 0
        ) {
            $storage->setFlag(ClassLikeStorage::PRESERVE_CONSTRUCTOR_SIGNATURE, true);
        }

        // the visibility a trait gives to the methods it uses from another one, unless the class changes it again,
        // declares the method itself or uses the one of another trait for it
        $trait_name_lc = strtolower($trait_storage->name);

        foreach ($trait_storage->details?->trait_visibility_map ?? [] as $method_name_lc => $visibility) {
            if (isset($storage->methods[$method_name_lc])
                || isset($storage->details?->trait_excluded_methods[$method_name_lc][$trait_name_lc])
            ) {
                continue;
            }

            $storage->ownDetails()->trait_visibility_map[$method_name_lc] ??= $visibility;
        }


        $this->extendTemplateParams($storage, $trait_storage, false);
        self::inheritMagicProperties($storage, $trait_storage);

        return $trait_storage;
    }

    /**
     * The empty constructor of a `@psalm-consistent-constructor` class that declares none stands for the lack of it
     */
    private static function removeEmptyConstructor(ClassLikeStorage $storage): void
    {
        if (($storage->flags & ClassLikeStorage::USER_DEFINED) === 0
            || !isset($storage->methods['__construct'])
            || $storage->methods['__construct']->location !== null
        ) {
            return;
        }

        unset(
            $storage->methods['__construct'],
            $storage->declaring_method_ids['__construct'],
            $storage->inheritable_method_ids['__construct'],
            $storage->appearing_method_ids['__construct'],
            $storage->overridden_method_ids['__construct'],
        );
    }

    /**
     * @param array<string, array<string, Union>> $parent_extended_params
     * @psalm-external-mutation-free
     */
    private function extendType(
        Union $type,
        ClassLikeStorage $storage,
        array $parent_extended_params = [],
    ): Union {
        $extended_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam || $atomic_type instanceof TTemplateParamClass) {
                $referenced_type
                    = $storage->template_extended_params[$atomic_type->defining_class][$atomic_type->param_name]
                        ?? null;

                // a template of another parent of the parent (`interface C extends A, B`, both extending the
                // same interface) whose argument isn't extended yet
                if ($referenced_type === null
                    && isset($parent_extended_params[$atomic_type->defining_class][$atomic_type->param_name])
                ) {
                    $referenced_type = $this->extendType(
                        $parent_extended_params[$atomic_type->defining_class][$atomic_type->param_name],
                        $storage,
                        $parent_extended_params,
                    );
                }

                if ($referenced_type === null) {
                    $extended_types[] = $atomic_type;
                } elseif ($atomic_type instanceof TTemplateParamClass) {
                    if ($referenced_type->hasTypeAlias()) {
                        $referenced_type = $this->resolveTypeAliases($referenced_type) ?? $referenced_type;
                    }

                    $types = $referenced_type->getAtomicTypes();
                    $class_strings = TypeLocalizer::getClassStringsOf($types, $atomic_type);

                    // A deferred type such as a conditional must not silently drop out of a union.
                    if (count($class_strings) === count($types)) {
                        $extended_types = [...$extended_types, ...$class_strings];
                    } else {
                        $extended_types[] = $atomic_type;
                    }
                } else {
                    // what the template is intersected with may name templates of another parent too
                    $extends = $atomic_type->extra_types === []
                        ? []
                        : array_replace_recursive($parent_extended_params, $storage->template_extended_params ?? []);

                    foreach ($referenced_type->getAtomicTypes() as $atomic_referenced_type) {
                        if (!$atomic_referenced_type instanceof TTemplateParam) {
                            $extended_types[] = Methods::intersectWithMembersOf(
                                $atomic_type,
                                $atomic_referenced_type,
                                $referenced_type,
                                $extends,
                            );
                        } else {
                            $extended_types[] = $atomic_type;
                        }
                    }
                }
            } else {
                // a template of a class in between nested in a composed argument (`@extends Base<Box<TModel>>`)
                $nested_arguments = [];

                foreach ((new Union([$atomic_type]))->getTemplateTypes() as $nested_template) {
                    $nested_argument = $storage
                        ->template_extended_params[$nested_template->defining_class][$nested_template->param_name]
                            ?? null;

                    if ($nested_argument) {
                        $nested_arguments[$nested_template->param_name][$nested_template->defining_class]
                            = $nested_argument;
                    }
                }

                if ($nested_arguments === []) {
                    $extended_types[] = $atomic_type;
                } else {
                    $extended_types[] = $atomic_type->replaceTemplateTypesWithArgTypes(
                        new TemplateResult([], $nested_arguments),
                        null,
                    );
                }
            }
        }

        // two array shapes have the same key (`@extends Base<T|array{k: 1}>`)
        return TypeCombiner::combine($extended_types);
    }

    private function populateDataFromParentClass(
        ClassLikeStorage $storage,
        ClassLikeStorageProvider $storage_provider,
        array $dependent_classlikes,
        string $parent_storage_class,
    ): void {
        $parent_storage_class = $this->classlikes->getUnAliasedNameLc($parent_storage_class);

        try {
            $parent_storage = $storage_provider->get($parent_storage_class);
        } catch (InvalidArgumentException) {
            $this->progress->debug('Populator could not find dependency (' . __LINE__ . ")\n");

            $storage->ownDetails()->invalid_dependencies[$parent_storage_class] = true;

            return;
        }

        $this->populateClassLikeStorage($parent_storage, $dependent_classlikes);
        $this->inheritStaleness($storage, $parent_storage_class);

        // The parent was named by a class_alias() that is only scanned after this class
        if ($storage->parent_class !== null && strtolower($storage->parent_class) !== $parent_storage_class) {
            unset($storage->parent_classes[strtolower($storage->parent_class)]);
            $storage->parent_class = $parent_storage->name;
            $storage->parent_classes = [$parent_storage_class => $parent_storage->name, ...$storage->parent_classes];
        }

        $storage->parent_classes = [...$storage->parent_classes, ...$parent_storage->parent_classes];

        $this->extendTemplateParams($storage, $parent_storage, true);

        // the empty constructor of a `@psalm-consistent-constructor` class without one stands for the lack of
        // it: where the parent has a constructor, that is the one the class has
        if (isset($parent_storage->declaring_method_ids['__construct'])) {
            self::removeEmptyConstructor($storage);
        }

        $this->inheritMethodsFromParent($storage, $parent_storage);
        $this->inheritPropertiesFromParent($storage, $parent_storage);

        $storage->class_implements = [...$storage->class_implements, ...$parent_storage->class_implements];
        $storage->setDetail('invalid_dependencies', [...($storage->details?->invalid_dependencies ?? []), ...($parent_storage->details?->invalid_dependencies ?? [])]);

        if (($parent_storage->flags & ClassLikeStorage::HAS_VISITOR_ISSUES) !== 0) {
            $storage->setFlag(ClassLikeStorage::HAS_VISITOR_ISSUES, true);
        }

        // the instances of a child class are instances of its parent class: their properties hold per-instance
        // taints in the methods of both, which may not change them once constructed (see ClassAnalyzer)
        $storage->ownDetails()->taint_property_bag ??= $parent_storage->details?->taint_property_bag;

        if (($parent_storage->flags & ClassLikeStorage::TAINT_SPECIALIZE) !== 0 && ($storage->flags & ClassLikeStorage::TAINT_SPECIALIZE) === 0) {
            $storage->setFlag(ClassLikeStorage::TAINT_SPECIALIZE, true);
            $storage->setFlag(ClassLikeStorage::INHERITS_TAINT_SPECIALIZE, ($storage->flags & ClassLikeStorage::SPECIALIZE_INSTANCE) === 0);
            $storage->setFlag(ClassLikeStorage::SPECIALIZE_INSTANCE, true);
        }

        self::inheritConstants($storage, array_filter(
            $parent_storage->constants,
            static fn(ClassConstantStorage $constant): bool
                => $constant->visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC
                    || $constant->visibility === ClassLikeAnalyzer::VISIBILITY_PROTECTED,
        ));

        if (($parent_storage->flags & ClassLikeStorage::PRESERVE_CONSTRUCTOR_SIGNATURE) !== 0) {
            $storage->setFlag(ClassLikeStorage::PRESERVE_CONSTRUCTOR_SIGNATURE, true);
        }

        self::inheritMagicProperties($storage, $parent_storage);

        $parent_storage->dependent_classlikes[strtolower($storage->name)] = true;

        $this->inheritPseudoMethodsOfClassOrTrait($storage, $parent_storage);

        $parent_storage->setFlag(ClassLikeStorage::HAS_CHILDREN, true);
    }

    /**
     * The `@property` types of the class win over those of its parent, trait or parent interface
     */
    private static function inheritMagicProperties(ClassLikeStorage $storage, ClassLikeStorage $parent_storage): void
    {
        $storage->ownMagic()->pseudo_property_get_types += self::localizeInheritedTypes(
            $storage,
            $parent_storage,
            $parent_storage->magic?->pseudo_property_get_types ?? [],
        );
        $storage->ownMagic()->pseudo_property_set_types += self::localizeInheritedTypes(
            $storage,
            $parent_storage,
            $parent_storage->magic?->pseudo_property_set_types ?? [],
        );
    }

    /**
     * The `@property` types of a generic parent or used trait, in terms of the template arguments the class gives it
     *
     * @param array<string, Union> $types
     * @return array<string, Union>
     */
    private static function localizeInheritedTypes(
        ClassLikeStorage $storage,
        ClassLikeStorage $parent_storage,
        array $types,
    ): array {
        if ($storage->template_extended_params === null || $storage->template_extended_params === []) {
            return $types;
        }

        $localizer = new TypeLocalizer($storage->template_extended_params, $parent_storage->name);

        foreach ($types as &$type) {
            $localizer->traverse($type);
        }

        return $types;
    }

    /**
     * A public method that appears in the class, being declared there or in a used trait, and a `@method` the class
     * already has, win over the `@method` of a used trait or parent class. A call of a method that isn't public goes
     * through `__call` or `__callStatic` from outside the class, so the `@method` still describes it.
     */
    private function inheritPseudoMethodsOfClassOrTrait(
        ClassLikeStorage $storage,
        ClassLikeStorage $parent_storage,
    ): void {
        $fq_class_name_lc = strtolower($storage->name);

        self::inheritPseudoMethods(
            $storage,
            $parent_storage,
            fn(string $method_name): bool
                => $this->hasPublicMethodAppearingInClass($storage, $fq_class_name_lc, $method_name),
        );
    }

    /**
     * @param Closure(lowercase-string): bool $is_hidden whether a method of $storage wins over the `@method`
     */
    private static function inheritPseudoMethods(
        ClassLikeStorage $storage,
        ClassLikeStorage $parent_storage,
        Closure $is_hidden,
    ): void {
        // a plugin can add a `@method` without its declaring id
        foreach ($parent_storage->magic?->pseudo_methods ?? [] as $method_name => $pseudo_method) {
            if (!isset($storage->magic?->pseudo_methods[$method_name]) && !$is_hidden($method_name)) {
                $storage->ownMagic()->pseudo_methods[$method_name] = $pseudo_method;
                $storage->ownMagic()->declaring_pseudo_method_ids[$method_name]
                    = $parent_storage->magic?->declaring_pseudo_method_ids[$method_name]
                        ?? new MethodIdentifier($parent_storage->name, $method_name);
            }
        }

        foreach ($parent_storage->magic?->pseudo_static_methods ?? [] as $method_name => $pseudo_method) {
            if (!isset($storage->magic?->pseudo_static_methods[$method_name]) && !$is_hidden($method_name)) {
                $storage->ownMagic()->pseudo_static_methods[$method_name] = $pseudo_method;
                $storage->ownMagic()->declaring_pseudo_static_method_ids[$method_name]
                    = $parent_storage->magic?->declaring_pseudo_static_method_ids[$method_name]
                        ?? new MethodIdentifier($parent_storage->name, $method_name);
            }
        }
    }

    /**
     * @param lowercase-string $fq_class_name_lc
     * @psalm-capabilities read-props
     */
    private function hasPublicMethodAppearingInClass(
        ClassLikeStorage $storage,
        string $fq_class_name_lc,
        string $method_name,
    ): bool {
        $appearing_method_id = $storage->appearing_method_ids[$method_name] ?? null;
        $declaring_method_id = $storage->declaring_method_ids[$method_name] ?? null;

        if ($appearing_method_id === null
            || $declaring_method_id === null
            || strtolower($appearing_method_id->fq_class_name) !== $fq_class_name_lc
        ) {
            return false;
        }

        // the visibility a `use` adaptation gives to a trait method, as in MethodVisibilityAnalyzer
        $visibility = $storage->details?->trait_visibility_map[$method_name]
            ?? ($this->classlike_storage_provider->get($declaring_method_id->fq_class_name)
                ->methods[$declaring_method_id->method_name] ?? null)?->visibility;

        return $visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC;
    }

    /**
     * A stub may since have declared the method in a nearer ancestor than the one it was inherited from
     */
    private static function removeInheritedMethodIds(ClassLikeStorage $storage): void
    {
        foreach ($storage->inherited_method_sources as $method_name => $_) {
            if (!isset($storage->methods[$method_name])) {
                unset(
                    $storage->declaring_method_ids[$method_name],
                    $storage->appearing_method_ids[$method_name],
                    $storage->inheritable_method_ids[$method_name],
                );
            }
        }

        $storage->inherited_method_sources = [];
    }

    private static function removeInheritedPseudoMethods(ClassLikeStorage $storage): void
    {
        $fq_class_name_lc = strtolower($storage->name);

        foreach ($storage->magic?->declaring_pseudo_method_ids ?? [] as $method_name => $method_id) {
            if (strtolower($method_id->fq_class_name) !== $fq_class_name_lc) {
                unset($storage->ownMagic()->pseudo_methods[$method_name], $storage->ownMagic()->declaring_pseudo_method_ids[$method_name]);
            }
        }

        foreach ($storage->magic?->declaring_pseudo_static_method_ids ?? [] as $method_name => $method_id) {
            if (strtolower($method_id->fq_class_name) !== $fq_class_name_lc) {
                unset(
                    $storage->ownMagic()->pseudo_static_methods[$method_name],
                    $storage->ownMagic()->declaring_pseudo_static_method_ids[$method_name],
                );
            }
        }
    }

    /**
     * A stub refines the class it declares: a public method the stub declares replaces the `@method` of the same name
     * that another declaration of the class has, like a method of the stub replaces the method of that declaration.
     * The `@method` of the stub itself keeps winning over the method it declares alongside, as in any other class.
     */
    private static function removePseudoMethodsShadowedByStub(ClassLikeStorage $storage): void
    {
        foreach ($storage->magic?->pseudo_methods ?? [] as $method_name => $pseudo_method) {
            if (self::isShadowedByStubMethod($storage, $method_name, $pseudo_method)) {
                unset($storage->ownMagic()->pseudo_methods[$method_name], $storage->ownMagic()->declaring_pseudo_method_ids[$method_name]);
            }
        }

        foreach ($storage->magic?->pseudo_static_methods ?? [] as $method_name => $pseudo_method) {
            if (self::isShadowedByStubMethod($storage, $method_name, $pseudo_method)) {
                unset(
                    $storage->ownMagic()->pseudo_static_methods[$method_name],
                    $storage->ownMagic()->declaring_pseudo_static_method_ids[$method_name],
                );
            }
        }
    }

    /**
     * Static and instance methods are not told apart: a public method of the class can't be reached through `__call`
     * or `__callStatic`, whichever of them the `@method` says.
     *
     * @psalm-capabilities read-props
     */
    private static function isShadowedByStubMethod(
        ClassLikeStorage $storage,
        string $method_name,
        MethodStorage $pseudo_method,
    ): bool {
        $method = $storage->methods[$method_name] ?? null;

        return $method !== null
            && ($method->flags & FunctionLikeStorage::STUBBED) !== 0
            && ($pseudo_method->flags & FunctionLikeStorage::STUBBED) === 0
            && $method->visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC;
    }

    /**
     * Second populate pass, once every class is populated: the file of a class inherits from each named mixin class
     * its `@mixin` lookup (see MixinLookup) can reach, so that a change there invalidates it. A `@mixin T` is skipped,
     * as the class it names depends on the receiver. They are not its dependent_classlikes, which would make it a
     * descendant of them.
     */
    private function registerMixinDependencies(): void
    {
        foreach ($this->classlike_storage_provider->getNew() as $storage) {
            $file_path = ($storage->location ?? $storage->stmt_location)?->file_path;

            if ($file_path === null) {
                continue;
            }

            $visited = [strtolower($storage->name) => true];
            $pending = [$storage];

            while ($pending) {
                $current_storage = array_pop($pending);

                foreach (MixinLookup::getScopes($this->classlikes, $current_storage) as $scope) {
                    foreach ($scope->getMixins() as $mixin) {
                        if (!$mixin instanceof TNamedObject) {
                            continue;
                        }

                        $mixin_name_lc = $this->classlikes->getUnAliasedNameLc($mixin->value);

                        if (isset($visited[$mixin_name_lc])) {
                            continue;
                        }

                        $visited[$mixin_name_lc] = true;

                        try {
                            $mixin_storage = $this->classlike_storage_provider->get($mixin_name_lc);
                        } catch (InvalidArgumentException) {
                            // A missing mixin target is reported as UndefinedDocblockClass where it is declared.
                            // Unlike a missing parent it is not recorded as an invalid dependency, which would turn
                            // every call on the class into MixedMethodCall.
                            continue;
                        }

                        $this->file_reference_provider->addFileInheritanceToClass($file_path, $mixin_name_lc);

                        $pending[] = $mixin_storage;
                    }
                }
            }
        }
    }

    private function populateInterfaceData(
        ClassLikeStorage $storage,
        ClassLikeStorage $interface_storage,
        ClassLikeStorageProvider $storage_provider,
        array $dependent_classlikes,
    ): void {
        $this->populateClassLikeStorage($interface_storage, $dependent_classlikes);

        // copy over any constants
        self::inheritConstants($storage, array_filter(
            $interface_storage->constants,
            static fn(ClassConstantStorage $constant): bool
                => $constant->visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC,
        ));

        $storage->setDetail('invalid_dependencies', [
            ...($storage->details?->invalid_dependencies ?? []),
            ...($interface_storage->details?->invalid_dependencies ?? []),
        ]);

        $this->extendTemplateParams($storage, $interface_storage, false);

        // the sources of the properties of the interfaces add up, whatever their order, unless the class chain declares
        // the property with `none` (an entry of 0), or the class or the trait declaring it declare its sources
        foreach ($interface_storage->details?->property_taint_sources ?? [] as $property_name => $taints) {
            $sources = $storage->details?->property_taint_sources[$property_name] ?? null;

            if ($taints !== 0 && $sources !== 0 && !$this->declaresTaintSource($storage, $property_name)) {
                $storage->ownDetails()->property_taint_sources[$property_name] = ($sources ?? 0) | $taints;
            }
        }

        $new_parents = array_keys($interface_storage->parent_interfaces);
        $new_parents[] = $interface_storage->name;
        foreach ($new_parents as $new_parent) {
            try {
                $new_parent = $this->classlikes->getUnAliasedNameLc($new_parent);
                $new_parent_interface_storage = $storage_provider->get($new_parent);
            } catch (InvalidArgumentException) {
                continue;
            }

            $new_parent_interface_storage->dependent_classlikes[strtolower($storage->name)] = true;
        }
    }

    /**
     * The arguments of `@extends Parent<*>` with each `*`, which the parser holds as `mixed`, standing for the bound of
     * its template with the other arguments applied, as anywhere else (see StarProjection)
     *
     * @param non-empty-array<int, Union> $type_params
     * @param list<int> $star_offsets
     * @return non-empty-array<int, Union>
     */
    private static function bindStarArguments(
        array $type_params,
        array $star_offsets,
        ClassLikeStorage $parent_storage,
    ): array {
        $template_types = $parent_storage->template_types ?? [];
        $template_names = array_keys($template_types);
        $bindings = [];

        foreach ($type_params as $offset => $type_param) {
            if (isset($template_names[$offset]) && !in_array($offset, $star_offsets, true)) {
                $bindings[$template_names[$offset]][$parent_storage->name] = $type_param;
            }
        }

        foreach ($star_offsets as $offset) {
            if (isset($template_names[$offset], $type_params[$offset])) {
                // a later `*` whose bound names this template sees what this one stands for
                $type_params[$offset] = $bindings[$template_names[$offset]][$parent_storage->name]
                    = TemplateInferredTypeReplacer::replace(
                        reset($template_types[$template_names[$offset]]),
                        new TemplateResult([], $bindings),
                        null,
                    )->setProperties(['from_docblock' => true]);
            }
        }

        return $type_params;
    }

    /**
     * The type arguments of `@extends`, `@implements` and `@use` are recorded under the name written there, which a
     * class_alias() scanned later may give to the parent
     *
     * @psalm-capabilities read-props|write-props
     */
    private function resolveAliasesOfTemplatedParents(ClassLikeStorage $storage): void
    {
        foreach ($storage->details?->template_extended_offsets ?? [] as $written_name_lc => $type_params) {
            $name_lc = $this->classlikes->getUnAliasedNameLc($written_name_lc);

            if ($name_lc === $written_name_lc) {
                continue;
            }

            unset($storage->ownDetails()->template_extended_offsets[$written_name_lc]);
            $storage->ownDetails()->template_extended_offsets[$name_lc] = $type_params;

            if (isset($storage->details?->template_extended_star_offsets[$written_name_lc])) {
                $storage->ownDetails()->template_extended_star_offsets[$name_lc]
                    = $storage->details?->template_extended_star_offsets[$written_name_lc];
                unset($storage->ownDetails()->template_extended_star_offsets[$written_name_lc]);
            }

            if (isset($storage->details?->template_type_extends_count[$written_name_lc])) {
                $storage->ownDetails()->template_type_extends_count[$name_lc]
                    = $storage->details?->template_type_extends_count[$written_name_lc];
            }

            if (isset($storage->details?->template_type_implements_count[$written_name_lc])) {
                $storage->ownDetails()->template_type_implements_count[$name_lc]
                    = $storage->details?->template_type_implements_count[$written_name_lc];
            }

            if (isset($storage->details?->template_type_uses_count[$written_name_lc])) {
                $storage->ownDetails()->template_type_uses_count[$name_lc] = $storage->details?->template_type_uses_count[$written_name_lc];
            }
        }
    }

    private function extendTemplateParams(
        ClassLikeStorage $storage,
        ClassLikeStorage $parent_storage,
        bool $from_direct_parent,
    ): void {
        if ($parent_storage->details?->yield && !$storage->details?->yield) {
            $storage->setDetail('yield', $parent_storage->details?->yield);
            $storage->setDetail('declaring_yield_fqcn', $parent_storage->details?->declaring_yield_fqcn ?? $parent_storage->name);
        }
        if ($parent_storage->template_types) {
            $parent_name_lc = strtolower($parent_storage->name);

            if (isset($storage->details?->template_extended_offsets[$parent_name_lc])) {
                $storage->template_extended_params[$parent_storage->name] = [];

                // the generic types written in the arguments get the defaults they leave out, as in any other use
                $written_params = [];

                foreach ($storage->details?->template_extended_offsets[$parent_name_lc] as $written_param) {
                    $written_params[] = TemplateDefaults::fillNested(
                        $written_param,
                        $this->classlike_storage_provider,
                        null,
                    );
                }

                // `@extends Foo<A>` leaving out trailing templates with a default, `@extends Foo[pure]` for a
                // class with type templates
                $storage->ownDetails()->template_extended_offsets[$parent_name_lc] = self::bindStarArguments(
                    PurityArguments::align(
                        TemplateDefaults::fillTypeArguments($written_params, $parent_storage, null, true),
                        $parent_storage,
                    ),
                    $storage->details?->template_extended_star_offsets[$parent_name_lc] ?? [],
                    $parent_storage,
                );

                foreach (PurityArguments::getTemplateNames(
                    $storage->details?->template_extended_offsets[$parent_name_lc],
                    $parent_storage,
                ) as $i => $mapped_name) {
                    $storage->template_extended_params[$parent_storage->name][$mapped_name]
                        = $storage->details?->template_extended_offsets[$parent_name_lc][$i];
                }

                // trailing templates left out are bound to their default
                foreach (TemplateDefaults::bindOmitted(
                    $parent_storage,
                    $storage->template_extended_params[$parent_storage->name],
                    false,
                ) as $template_name => $type) {
                    if (!isset($storage->template_extended_params[$parent_storage->name][$template_name])) {
                        $storage->template_extended_params[$parent_storage->name][$template_name]
                            = $type->setProperties(['from_docblock' => true]);
                    }
                }

                if ($parent_storage->template_extended_params) {
                    foreach ($parent_storage->template_extended_params as $t_storage_class => $type_map) {
                        foreach ($type_map as $i => $type) {
                            $storage->template_extended_params[$t_storage_class][$i] = $this->extendType(
                                $type,
                                $storage,
                                $parent_storage->template_extended_params,
                            );
                        }
                    }
                }
            } else {
                $storage->template_extended_params ??= [];

                // templates with a default are bound to it, others to their bound
                foreach (TemplateDefaults::bindOmitted($parent_storage, [], true) as $template_name => $type) {
                    $storage->template_extended_params[$parent_storage->name][$template_name]
                        ??= $type->setProperties(['from_docblock' => false]);
                }

                $parent_extended_params = $parent_storage->template_extended_params ?? [];

                foreach ($parent_extended_params as $t_storage_class => $type_map) {
                    $needs_omitted_argument = false;
                    $named_templates = [];

                    foreach ($type_map as $template_name => $type) {
                        $template_collector = new TemplateTypeCollector(with_derived: true);
                        $template_collector->traverse($type);
                        $named_templates[$template_name] = $template_collector->getTemplateTypes();

                        foreach ($named_templates[$template_name] as $template) {
                            if ($template->defining_class !== $parent_storage->name
                                || !isset($parent_storage->details?->template_defaults[$template->param_name])
                            ) {
                                $needs_omitted_argument = true;
                            }
                        }
                    }

                    // nothing is known of these templates, but the methods a class inherits name those of its parent
                    if ($needs_omitted_argument && !$from_direct_parent) {
                        continue;
                    }

                    foreach ($type_map as $template_name => $type) {
                        $bound_type = $storage->template_extended_params[$t_storage_class][$template_name] ?? null;

                        // what the class or another ancestor wrote wins
                        if ($bound_type !== null && $bound_type->from_docblock) {
                            continue;
                        }

                        $storage->template_extended_params[$t_storage_class][$template_name] = ($needs_omitted_argument
                            ? $type
                            : self::extendType($type, $storage, $parent_extended_params)
                        )->setProperties([
                            'from_docblock' => $type->from_docblock && $named_templates[$template_name] === [],
                        ]);
                    }
                }
            }
        } elseif ($parent_storage->template_extended_params) {
            $storage->template_extended_params = array_merge(
                $storage->template_extended_params ?: [],
                $parent_storage->template_extended_params,
            );
        }

        // classes that extend each other would bind the templates of the class to themselves
        unset($storage->template_extended_params[$storage->name]);
    }

    private function populateInterfaceDataFromParentInterface(
        ClassLikeStorage $storage,
        ClassLikeStorageProvider $storage_provider,
        array $dependent_classlikes,
        string $parent_interface_lc,
    ): ?ClassLikeStorage {
        $named_parent_interface_lc = $parent_interface_lc;

        try {
            $parent_interface_lc = $this->classlikes->getUnAliasedNameLc($parent_interface_lc);
            $parent_interface_storage = $storage_provider->get($parent_interface_lc);
        } catch (InvalidArgumentException) {
            $this->progress->debug('Populator could not find dependency (' . __LINE__ . ")\n");

            $storage->ownDetails()->invalid_dependencies[$parent_interface_lc] = true;
            return null;
        }

        // The parent was named by a class_alias() that is only scanned after this interface
        if ($named_parent_interface_lc !== $parent_interface_lc) {
            unset(
                $storage->parent_interfaces[$named_parent_interface_lc],
                $storage->ownDetails()->direct_interface_parents[$named_parent_interface_lc],
            );
            $storage->parent_interfaces[$parent_interface_lc] = $parent_interface_storage->name;
            $storage->ownDetails()->direct_interface_parents[$parent_interface_lc] = $parent_interface_storage->name;
        }

        $this->populateInterfaceData($storage, $parent_interface_storage, $storage_provider, $dependent_classlikes);

        $this->inheritMethodsFromParent($storage, $parent_interface_storage);
        $this->inheritPropertiesFromParent($storage, $parent_interface_storage);
        self::inheritMagicProperties($storage, $parent_interface_storage);

        $storage->parent_interfaces = [...$parent_interface_storage->parent_interfaces, ...$storage->parent_interfaces];

        if (isset($storage->parent_interfaces[strtolower(UnitEnum::class)])) {
            $storage->declaring_property_ids['name'] = $storage->name;
            $storage->appearing_property_ids['name'] = "{$storage->name}::\$name";
            $storage->properties['name'] = new PropertyStorage();
            $storage->properties['name']->type = new Union([new TNonEmptyString()]);
        }
        if (isset($storage->parent_interfaces[strtolower(BackedEnum::class)])) {
            $storage->declaring_property_ids['value'] = $storage->name;
            $storage->appearing_property_ids['value'] = "{$storage->name}::\$value";
            $storage->properties['value'] = new PropertyStorage();
            $storage->properties['value']->type = new Union([new TInt(), new TString()]);
        }

        return $parent_interface_storage;
    }

    private function populateDataFromImplementedInterface(
        ClassLikeStorage $storage,
        ClassLikeStorageProvider $storage_provider,
        array $dependent_classlikes,
        string $implemented_interface_lc,
    ): void {
        try {
            $implemented_interface_lc = $this->classlikes->getUnAliasedNameLc($implemented_interface_lc);
            $implemented_interface_storage = $storage_provider->get($implemented_interface_lc);
        } catch (InvalidArgumentException) {
            $this->progress->debug('Populator could not find dependency (' . __LINE__ . ")\n");

            $storage->ownDetails()->invalid_dependencies[$implemented_interface_lc] = true;
            return;
        }

        $this->populateInterfaceData(
            $storage,
            $implemented_interface_storage,
            $storage_provider,
            $dependent_classlikes,
        );

        if (($storage->flags & ClassLikeStorage::ABSTRACT) !== 0) {
            $this->inheritPropertiesFromInterface($storage, $implemented_interface_storage);
        }

        $storage->class_implements = [
            ...$storage->class_implements,
            ...$implemented_interface_storage->parent_interfaces,
        ];
    }

    /**
     * An abstract class has the properties of its interfaces that it doesn't declare or inherit. An interface wins
     * over those it extends, and otherwise the first one with a get hook does. They don't count as overridden:
     * ClassAnalyzer checks a property against the interfaces of the class.
     */
    private function inheritPropertiesFromInterface(
        ClassLikeStorage $storage,
        ClassLikeStorage $interface_storage,
    ): void {
        foreach ($interface_storage->declaring_property_ids as $property_name => $declaring_interface) {
            $known_declaring_class = $storage->declaring_property_ids[$property_name] ?? null;

            if ($known_declaring_class !== null
                && !isset($interface_storage->parent_interfaces[strtolower($known_declaring_class)])
                && !$this->addsGetHook($property_name, $declaring_interface, $known_declaring_class)
            ) {
                continue;
            }

            $storage->declaring_property_ids[$property_name] = $declaring_interface;
            $storage->appearing_property_ids[$property_name] = $declaring_interface . '::$' . $property_name;
        }
    }

    /**
     * Whether the interface has a get hook for the property, which the other interface doesn't have
     *
     * @psalm-capabilities read-props
     */
    private function addsGetHook(string $property_name, string $interface, string $other_class): bool
    {
        return $this->classlike_storage_provider->has($other_class)
            && ($this->classlike_storage_provider->get($other_class)->flags & ClassLikeStorage::IS_INTERFACE) !== 0
            && !$this->hasGetHook($property_name, $other_class)
            && $this->hasGetHook($property_name, $interface);
    }

    /**
     * Whether the interface declares a get hook for the property or inherits one
     *
     * @psalm-capabilities read-props
     */
    private function hasGetHook(string $property_name, string $interface): bool
    {
        foreach ([$interface, ...$this->classlike_storage_provider->get($interface)->parent_interfaces] as $name) {
            if (($this->classlikes->getStorageFor($name)->properties[$property_name] ?? null)?->details?->hook_get !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, bool> $dependent_file_paths
     */
    private function populateFileStorage(FileStorage $storage, array $dependent_file_paths = []): void
    {
        if (($storage->flags & FileStorage::POPULATED) !== 0) {
            return;
        }

        foreach ($storage->functions as $function_storage) {
            $this->resolveDeferredCapabilities($function_storage);
            $this->resolveTemplateBoundAliases($function_storage);
            $this->populateGeneratorPurity($function_storage, null);
        }

        $this->registerDeclarationDependencies($storage);

        $file_path_lc = strtolower($storage->file_path);

        if (isset($dependent_file_paths[$file_path_lc])) {
            return;
        }

        $dependent_file_paths[$file_path_lc] = true;

        $all_required_file_paths = $storage->details?->required_file_paths ?? [];

        foreach ($storage->details?->required_file_paths ?? [] as $included_file_path => $_) {
            try {
                $included_file_storage = $this->file_storage_provider->get($included_file_path);
            } catch (InvalidArgumentException) {
                continue;
            }

            $this->populateFileStorage($included_file_storage, $dependent_file_paths);

            $all_required_file_paths = $all_required_file_paths + ($included_file_storage->details?->required_file_paths ?? []);
        }

        $storage->setDetail('required_file_paths', $all_required_file_paths);

        foreach ($all_required_file_paths as $required_file_path) {
            try {
                $required_file_storage = $this->file_storage_provider->get($required_file_path);
            } catch (InvalidArgumentException) {
                continue;
            }

            $required_file_storage->required_by_file_paths += [$file_path_lc => $storage->file_path];
        }

        foreach ($storage->required_classes as $required_classlike) {
            try {
                $classlike_storage = $this->classlike_storage_provider->get($required_classlike);
            } catch (InvalidArgumentException) {
                continue;
            }

            $required_file_storage = $this->getFileStorageOf($classlike_storage);

            if ($required_file_storage !== null) {
                $required_file_storage->required_by_file_paths += [$file_path_lc => $storage->file_path];
            }
        }

        $storage->setFlag(FileStorage::POPULATED, true);
    }

    /**
     * Gives each file the functions and constants of every file it reaches through includes and through the
     * class-likes it references, whatever the order of the files.
     *
     * @param array<string, FileStorage> $file_storages
     */
    private function completeDeclaringTables(array $file_storages): void
    {
        $indexes = [];
        $open = [];
        $functions = [];
        $constants = [];

        foreach ($file_storages as $path => $storage) {
            if (!isset($indexes[$path])) {
                $this->completeDeclaringTablesFrom($path, $storage, $indexes, $open, $functions, $constants);
            }
        }

        // written last: until then, a storage has to tell what its own file declares
        foreach ($file_storages as $path => $storage) {
            $storage->declaring_function_ids = $functions[$path];
            $storage->declaring_constants = $constants[$path];
        }
    }

    /**
     * Tarjan's strongly connected components algorithm: the files that reach each other are completed together,
     * after all the other files they reach.
     *
     * @param array<string, int> $indexes the rank of each visited file
     * @param array<string, array{FileStorage, array<string, FileStorage>}> $open the visited files that are not
     *        completed yet, with the files they reach directly
     * @param array<string, array<string, string>> $functions the completed tables, by file
     * @param array<string, array<string, string>> $constants the completed tables, by file
     * @return int the lowest rank among the open files this one reaches
     */
    private function completeDeclaringTablesFrom(
        string $path,
        FileStorage $storage,
        array &$indexes,
        array &$open,
        array &$functions,
        array &$constants,
    ): int {
        $index = count($indexes);
        $lowest = $index;
        $indexes[$path] = $index;
        $reached = $this->getDirectlyReachedFiles($storage);
        $open[$path] = [$storage, $reached];

        foreach ($reached as $next_path => $next_storage) {
            if (!isset($indexes[$next_path])) {
                $lowest = min($lowest, $this->completeDeclaringTablesFrom(
                    $next_path,
                    $next_storage,
                    $indexes,
                    $open,
                    $functions,
                    $constants,
                ));
            } elseif (isset($open[$next_path])) {
                $lowest = min($lowest, $indexes[$next_path]);
            }
        }

        if ($lowest !== $index) {
            return $lowest;
        }

        $own_functions = [];
        $own_constants = [];
        $included_by = [];
        $reached_by = [];

        do {
            $member_path = (string) array_key_last($open);
            [$member_storage, $reached_by[$member_path]] = $open[$member_path];
            unset($open[$member_path]);
            $included_by[$member_path] = array_intersect_key(
                $reached_by[$member_path],
                $member_storage->details?->required_file_paths ?? [],
            );

            // a file populated earlier also has what the files it reached then declared, and may have lost since
            $own_functions[$member_path] = array_filter(
                $member_storage->declaring_function_ids,
                fn(string $declaring_path, string $function_id): bool
                    => isset($this->file_storage_provider->find($declaring_path)->functions[$function_id]),
                ARRAY_FILTER_USE_BOTH,
            );
            $own_constants[$member_path] = array_filter(
                $member_storage->declaring_constants,
                fn(string $declaring_path, string $const_name): bool
                    => isset($this->file_storage_provider->find($declaring_path)->details?->constants[$const_name]),
                ARRAY_FILTER_USE_BOTH,
            );
        } while ($member_path !== $path);

        $functions += self::mergeDeclaringTables($own_functions, $included_by, $reached_by, $functions);
        $constants += self::mergeDeclaringTables($own_constants, $included_by, $reached_by, $constants);

        return $lowest;
    }

    /**
     * Completes the tables of files that all reach each other. If several files declare the same name, each file
     * gets its own declaration, else the first one its includes reach, in their order, else the one of the class-likes
     * the fewest of these files away.
     *
     * @param array<string, array<string, string>> $tables what each of the files declares, and what one populated
     *        earlier knew then
     * @param array<string, array<string, FileStorage>> $included_by the files each of them includes
     * @param array<string, array<string, FileStorage>> $reached_by those and the other ones it reaches directly
     * @param array<string, array<string, string>> $completed the tables of the files completed earlier
     * @return array<string, array<string, string>>
     * @psalm-pure
     */
    private static function mergeDeclaringTables(
        array $tables,
        array $included_by,
        array $reached_by,
        array $completed,
    ): array {
        $sources = $tables;
        foreach ($reached_by as $reached) {
            foreach ($reached as $next_path => $_) {
                if (isset($completed[$next_path])) {
                    $sources[$next_path] = $completed[$next_path];
                }
            }
        }

        $all = [];
        $ambiguous = [];
        foreach ($sources as $source) {
            $ambiguous += array_diff_assoc(array_intersect_key($source, $all), $all);
            $all += $source;
        }

        if ($ambiguous === []) {
            return array_fill_keys(array_keys($tables), $all);
        }

        $own = [];
        foreach ($sources as $path => $source) {
            $sources[$path] = array_intersect_key($source, $ambiguous);
            $own[$path] = isset($tables[$path])
                ? array_filter(
                    $sources[$path],
                    static fn(string $declaring_path): bool => strtolower($declaring_path) === $path,
                )
                : $sources[$path];
        }

        $nearest = $sources;
        foreach ($tables as $path => $_) {
            $nearest[$path] = self::getFirstIncludedDeclarations($path, $own, $included_by) + $sources[$path];
        }

        // each round goes one step further
        do {
            $previous = $nearest;
            foreach ($reached_by as $path => $reached) {
                foreach ($reached as $next_path => $_) {
                    $nearest[$path] += $previous[$next_path];
                }
            }
        } while ($nearest !== $previous);

        foreach ($tables as $path => $_) {
            $tables[$path] = $nearest[$path] + $all;
        }

        return $tables;
    }

    /**
     * @param array<string, array<string, string>> $own what each file declares
     * @param array<string, array<string, FileStorage>> $included_by the files each of them includes, in their order
     * @return array<string, string>
     * @psalm-pure
     */
    private static function getFirstIncludedDeclarations(string $path, array $own, array $included_by): array
    {
        $declarations = [];
        $visited = [];
        $stack = [$path];

        while ($stack !== []) {
            $next_path = array_pop($stack);

            if (isset($visited[$next_path])) {
                continue;
            }

            $visited[$next_path] = true;
            $declarations += $own[$next_path];

            foreach (array_reverse(array_keys($included_by[$next_path] ?? [])) as $included_path) {
                $stack[] = $included_path;
            }
        }

        return $declarations;
    }

    /**
     * The files it includes, then those of the class-likes it references and of the traits these use. A file populated
     * earlier already has what its class-likes reach, except through the files scanned since.
     *
     * @return array<lowercase-string, FileStorage>
     */
    private function getDirectlyReachedFiles(FileStorage $storage): array
    {
        $reached = [];

        foreach ($storage->details?->required_file_paths ?? [] as $file_path_lc => $_) {
            $included_storage = $this->file_storage_provider->find($file_path_lc);

            if ($included_storage !== null) {
                $reached[$file_path_lc] = $included_storage;
            }
        }

        foreach ($storage->referenced_classlikes as $fq_class_name) {
            try {
                $classlike_storage = $this->classlike_storage_provider->get($fq_class_name);
            } catch (InvalidArgumentException) {
                continue;
            }

            $classlike_storages = [$classlike_storage];
            foreach ($classlike_storage->used_traits as $used_trait) {
                try {
                    $classlike_storages[] = $this->classlike_storage_provider->get($used_trait);
                } catch (InvalidArgumentException) {
                    continue;
                }
            }

            foreach ($classlike_storages as $reached_classlike_storage) {
                $file_storage = $this->getFileStorageOf($reached_classlike_storage);

                if ($file_storage !== null && !(($storage->flags & FileStorage::POPULATED) !== 0 && ($file_storage->flags & FileStorage::POPULATED) !== 0)) {
                    $reached[strtolower($file_storage->file_path)] = $file_storage;
                }
            }
        }

        return $reached;
    }

    /**
     * The file declaring a class-like, or null for an anonymous class and for a file that is not scanned
     *
     * @psalm-capabilities read-props|write-props
     */
    private function getFileStorageOf(ClassLikeStorage $storage): ?FileStorage
    {
        if ($storage->location === null) {
            return null;
        }

        try {
            return $this->file_storage_provider->get($storage->location->file_path);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @see FileDetails::$classlikes_used_in_declarations
     */
    private function registerDeclarationDependencies(FileStorage $storage): void
    {
        foreach ($storage->details?->classlikes_used_in_declarations ?? [] as $fq_class_name) {
            $this->file_reference_provider->addFileInheritanceToClass(
                $storage->file_path,
                $this->classlikes->getUnAliasedNameLc($fq_class_name),
            );
        }
    }

    /**
     * @param array<string, ClassConstantStorage> $constants
     * @psalm-capabilities read-props|write-props
     */
    private static function inheritConstants(ClassLikeStorage $storage, array $constants): void
    {
        // a constant overriding a source is one too, unless it has a source of its own
        foreach ($constants as $name => $constant) {
            $own_constant = $storage->constants[$name] ?? null;

            if ($own_constant !== null
                && ($constant->details?->taint_source_types ?? 0) !== 0
                && ($own_constant->details?->taint_source_types ?? 0) === 0
            ) {
                $storage->constants[$name] = $own_constant->withTaintSources($constant->details?->taint_source_types ?? 0);
            }
        }

        $storage->constants = [...$constants, ...$storage->constants];
    }

    private function inheritConstantsFromTrait(
        ClassLikeStorage $storage,
        ClassLikeStorage $trait_storage,
    ): void {
        if (($trait_storage->flags & ClassLikeStorage::IS_TRAIT) === 0) {
            $location = $storage->location ?? $storage->stmt_location;
            if (!$location) {
                return;
            }

            $trait_real_type = 'Class';
            if (($trait_storage->flags & ClassLikeStorage::IS_ENUM) !== 0) {
                $trait_real_type = 'Enum';
            } elseif (($trait_storage->flags & ClassLikeStorage::IS_INTERFACE) !== 0) {
                $trait_real_type = 'Interface';
            }

            IssueBuffer::maybeAdd(
                new UndefinedTrait(
                    $trait_real_type . ' ' . $trait_storage->name . ' is not a trait',
                    $location,
                ),
                $storage->details?->suppressed_issues ?? [],
            );

            return;
        }

        // the aliases and visibility changes of `use T { ... }` are of methods only
        foreach ($trait_storage->constants as $constant_name => $class_constant_storage) {
            // PHP keeps the constant of the first trait declaring it
            if ($this->isConstantOfAnotherUsedTrait($storage, $trait_storage, $constant_name)) {
                continue;
            }

            // The class's own declaration wins over the constant of the trait. A plain isset() can't tell it from
            // an inherited one: when a storage is populated again (the Populator resets `populated`), constants
            // already holds the copies of the parent and of the trait from the first run.
            $own_location = ($storage->constants[$constant_name] ?? null)?->location;
            if ($own_location !== null
                && $storage->stmt_location !== null
                && $own_location->file_path === $storage->stmt_location->file_path
                && $own_location->raw_file_start >= $storage->stmt_location->raw_file_start
                && $own_location->raw_file_end <= $storage->stmt_location->raw_file_end
            ) {
                continue;
            }

            // a copy of its own: ClassLikes writes the type of a constant it resolves in its storage
            $storage->constants[$constant_name]
                = $class_constant_storage->inClassUsingTrait($trait_storage->name, $storage->name);
        }
    }

    /**
     * A native method a later PHP version introduces is no method of the parent in the analysed version, so a method
     * of the same name doesn't override it
     */
    private static function isNativeMethodOfLaterVersion(
        ClassLikeStorage $declaring_class_storage,
        MethodIdentifier $method_id,
    ): bool {
        if (($declaring_class_storage->flags & ClassLikeStorage::USER_DEFINED) !== 0) {
            return false;
        }

        $codebase = ProjectAnalyzer::getInstance()->getCodebase();
        $since_php_version_id = MethodAnalyzer::getMethodSincePhpVersionId($codebase, $method_id);

        return $since_php_version_id !== null && $since_php_version_id > $codebase->analysis_php_version_id;
    }

    /**
     * Whether the constant the class holds under $constant_name is the one of a trait it uses before $trait_storage
     * (also when it was taken in an earlier run, which a later trait can't have left there for an earlier one)
     *
     * @psalm-capabilities read-props
     */
    private function isConstantOfAnotherUsedTrait(
        ClassLikeStorage $storage,
        ClassLikeStorage $trait_storage,
        string $constant_name,
    ): bool {
        $location = ($storage->constants[$constant_name] ?? null)?->location;

        if ($location === null) {
            return false;
        }

        $trait_name_lc = strtolower($trait_storage->name);

        foreach ($storage->used_traits as $used_trait_lc => $_) {
            try {
                $used_trait_storage = $this->classlike_storage_provider->get(
                    $this->classlikes->getUnAliasedName($used_trait_lc),
                );
            } catch (InvalidArgumentException) {
                continue;
            }

            if (strtolower($used_trait_storage->name) === $trait_name_lc) {
                return false;
            }

            $used_location = ($used_trait_storage->constants[$constant_name] ?? null)?->location;

            if ($used_location !== null
                && $used_location->file_path === $location->file_path
                && $used_location->raw_file_start === $location->raw_file_start
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The names a method of a trait is inherited under: its own, unless `insteadof` excludes it, and its aliases.
     *
     * @param lowercase-string $method_name_lc
     * @return list<lowercase-string>
     * @psalm-capabilities read-props
     */
    private static function getTraitMethodNames(
        ClassLikeStorage $storage,
        ClassLikeStorage $parent_storage,
        string $method_name_lc,
    ): array {
        $parent_name_lc = strtolower($parent_storage->name);
        $names = isset($storage->details?->trait_excluded_methods[$method_name_lc][$parent_name_lc])
            ? []
            : [$method_name_lc];

        foreach (array_keys($storage->details?->trait_alias_map ?? [], $method_name_lc, true) as $alias) {
            if (($storage->details?->trait_alias_trait_map[$alias] ?? $parent_name_lc) === $parent_name_lc) {
                $names[] = $alias;
            }
        }

        return $names;
    }

    private function inheritMethodsFromParent(
        ClassLikeStorage $storage,
        ClassLikeStorage $parent_storage,
    ): void {
        $fq_class_name = $storage->name;
        $parent_name_lc = strtolower($parent_storage->name);

        // Sealing from `@method` alone can be overridden by the parent.
        if ($parent_storage->magic?->sealed_methods !== null
            && ($storage->magic?->sealed_methods === null
                || ($storage->magic?->sealed_methods && ($storage->flags & ClassLikeStorage::EXPLICITLY_SEALED_METHODS) === 0))
        ) {
            $storage->setMagic('sealed_methods', $parent_storage->magic?->sealed_methods);
            $storage->setFlag(ClassLikeStorage::EXPLICITLY_SEALED_METHODS, false);
        }

        // register where they appear (can never be in a trait)
        foreach ($parent_storage->appearing_method_ids as $method_name_lc => $appearing_method_id) {
            $aliased_method_names = ($parent_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
                ? self::getTraitMethodNames($storage, $parent_storage, $method_name_lc)
                : [$method_name_lc];

            foreach ($aliased_method_names as $aliased_method_name) {
                if (isset($storage->appearing_method_ids[$aliased_method_name])) {
                    continue;
                }

                $storage->appearing_method_ids[$aliased_method_name] = ($parent_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
                    ? new MethodIdentifier($fq_class_name, $aliased_method_name)
                    : $appearing_method_id;

                $storage->inherited_method_sources[$aliased_method_name] = $aliased_method_name === $method_name_lc
                    ? $parent_name_lc
                    : $parent_name_lc . '::' . $method_name_lc;
            }
        }

        // most of the methods are of a few classes
        $storages = [];

        // register where they're declared
        foreach ($parent_storage->inheritable_method_ids as $method_name_lc => $declaring_method_id) {
            $declaring_class_storage = $storages[$declaring_method_id->fq_class_name]
                ??= $this->classlike_storage_provider->get($declaring_method_id->fq_class_name);
            // a trait has the method under its own name, not the alias a `use` adaptation gives it
            $declaring_method_storage = $declaring_class_storage->methods[$declaring_method_id->method_name] ?? null;

            if ($method_name_lc !== '__construct'
                || ($parent_storage->flags & ClassLikeStorage::PRESERVE_CONSTRUCTOR_SIGNATURE) !== 0
                || (($declaring_method_storage?->flags ?? 0) & FunctionLikeStorage::ABSTRACT) !== 0
            ) {
                if (($parent_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0) {
                    if ((($declaring_method_storage?->flags ?? 0) & FunctionLikeStorage::ABSTRACT) !== 0) {
                        $storage->overridden_method_ids[$method_name_lc][$declaring_method_id->fq_class_name]
                            = $declaring_method_id;
                    }
                } else {
                    // A method can end up in $parent_storage->inheritable_method_ids
                    // while being private -- this happens when it was originally declared in a trait, since
                    // traits copy even private methods into every using class (see
                    // FunctionLikeNodeScanner::$classlike_storage->is_trait carve-out). Such a private method
                    // is not part of the externally visible API and PHP does not consider it overridable
                    // across a real class boundary, so it must not be recorded as "overridden" here -- doing
                    // so produced a MissingOverrideAttribute false positive whenever a subclass re-declared
                    // (or re-imported via the same trait) a same-named private method.
                    //
                    // A `use T { f as public; }` adaptation does not rewrite the copied method's own
                    // visibility -- Psalm keeps it in trait_visibility_map on the using class, which can be
                    // an ancestor of the parent, and every consumer overlays it (see
                    // MethodVisibilityAnalyzer). Reading only $declaring_method_storage->visibility would
                    // therefore still see `private` for a method the parent exposes publicly, and would
                    // wrongly drop a real override.
                    $appearing_method_id = $parent_storage->appearing_method_ids[$method_name_lc] ?? null;
                    $appearing_class_storage = $appearing_method_id !== null
                        ? $storages[$appearing_method_id->fq_class_name]
                            ??= $this->classlike_storage_provider->get($appearing_method_id->fq_class_name)
                        : $parent_storage;
                    $declaring_visibility = $appearing_class_storage->details?->trait_visibility_map[$method_name_lc]
                        ?? $declaring_method_storage?->visibility;

                    if (($declaring_method_storage === null
                            || $declaring_visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
                            // a final constructor cannot be overridden even when it is private, unlike other methods
                            || ($method_name_lc === '__construct'
                                && ($declaring_method_storage->flags & FunctionLikeStorage::FINAL) !== 0
                                && ($declaring_method_storage->flags & FunctionLikeStorage::FINAL_FROM_DOCBLOCK) === 0))
                        && !(isset($storage->methods[$method_name_lc])
                            && self::isNativeMethodOfLaterVersion($declaring_class_storage, $declaring_method_id))
                    ) {
                        $storage->overridden_method_ids[$method_name_lc][$declaring_method_id->fq_class_name]
                            = $declaring_method_id;
                    }
                }

                if (isset($parent_storage->overridden_method_ids[$method_name_lc])
                    && isset($storage->overridden_method_ids[$method_name_lc])
                ) {
                    $storage->overridden_method_ids[$method_name_lc]
                        += $parent_storage->overridden_method_ids[$method_name_lc];
                }
            }

            $aliased_method_names = ($parent_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
                ? self::getTraitMethodNames($storage, $parent_storage, $method_name_lc)
                : [$method_name_lc];

            foreach ($aliased_method_names as $aliased_method_name) {
                if (isset($storage->declaring_method_ids[$aliased_method_name])) {
                    $implementing_method_id = $storage->declaring_method_ids[$aliased_method_name];

                    // PHP gives an enum these methods, whatever its traits declare
                    if (($storage->flags & ClassLikeStorage::IS_ENUM) !== 0
                        && in_array($implementing_method_id->fq_class_name, ['UnitEnum', 'BackedEnum'], true)
                    ) {
                        continue;
                    }

                    $implementing_class_storage = $this->classlike_storage_provider->get(
                        $implementing_method_id->fq_class_name,
                    );

                    $method = $implementing_class_storage->methods[$implementing_method_id->method_name]
                        ?? $implementing_class_storage->magic?->pseudo_methods[$implementing_method_id->method_name]
                        ?? $implementing_class_storage->magic?->pseudo_static_methods[$implementing_method_id->method_name];

                    if (($method->flags & FunctionLikeStorage::ABSTRACT) === 0
                        || (($storage->methods[$implementing_method_id->method_name]->flags ?? 0)
                            & FunctionLikeStorage::ABSTRACT) !== 0
                    ) {
                        continue;
                    }
                }

                $storage->declaring_method_ids[$aliased_method_name] = $declaring_method_id;
                $storage->inheritable_method_ids[$aliased_method_name] = $declaring_method_id;
            }
        }
    }

    /**
     * A property imported from a trait is declared by the trait, not by the class using it
     *
     * @psalm-capabilities read-props
     */
    private function isPrivateProperty(ClassLikeStorage $storage, string $property_name): bool
    {
        $declaring_class = $storage->declaring_property_ids[$property_name] ?? null;

        $declaring_storage = $declaring_class !== null
            && strtolower($declaring_class) !== strtolower($storage->name)
            && $this->classlike_storage_provider->has($declaring_class)
                ? $this->classlike_storage_provider->get($declaring_class)
                : $storage;

        return isset($declaring_storage->properties[$property_name])
            && $declaring_storage->properties[$property_name]->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE;
    }

    /**
     * Whether the class would only get the property of an interface from its abstract parent: a concrete class has to
     * declare it
     *
     * @psalm-capabilities read-props
     */
    private function isUnimplementedInterfaceProperty(
        ClassLikeStorage $storage,
        ClassLikeStorage $parent_storage,
        string $property_name,
    ): bool {
        if (($storage->flags & ClassLikeStorage::ABSTRACT) !== 0 || ($parent_storage->flags & ClassLikeStorage::ABSTRACT) === 0) {
            return false;
        }

        $declaring_class = $parent_storage->declaring_property_ids[$property_name] ?? null;

        return $declaring_class !== null
            && $this->classlike_storage_provider->has($declaring_class)
            && ($this->classlike_storage_provider->get($declaring_class)->flags & ClassLikeStorage::IS_INTERFACE) !== 0;
    }

    private function inheritPropertiesFromParent(
        ClassLikeStorage $storage,
        ClassLikeStorage $parent_storage,
    ): void {
        if ($parent_storage->magic?->sealed_properties !== null
            && ($storage->magic?->sealed_properties === null
                || ($storage->magic?->sealed_properties && ($storage->flags & ClassLikeStorage::EXPLICITLY_SEALED_PROPERTIES) === 0))
        ) {
            $storage->setMagic('sealed_properties', $parent_storage->magic?->sealed_properties);
            $storage->setFlag(ClassLikeStorage::EXPLICITLY_SEALED_PROPERTIES, false);
        }

        // register where they appear (can never be in a trait)
        foreach ($parent_storage->appearing_property_ids as $property_name => $appearing_property_id) {
            if (isset($storage->appearing_property_ids[$property_name])
                || $this->isUnimplementedInterfaceProperty($storage, $parent_storage, $property_name)
            ) {
                continue;
            }

            if (($parent_storage->flags & ClassLikeStorage::IS_TRAIT) === 0 && $this->isPrivateProperty($parent_storage, $property_name)) {
                continue;
            }

            $implemented_property_id = $storage->name . '::$' . $property_name;

            $storage->appearing_property_ids[$property_name] =
                ($parent_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0 ? $implemented_property_id : $appearing_property_id;
        }

        // register where they're declared
        foreach ($parent_storage->declaring_property_ids as $property_name => $declaring_property_class) {
            if (isset($storage->declaring_property_ids[$property_name])
                || $this->isUnimplementedInterfaceProperty($storage, $parent_storage, $property_name)
            ) {
                continue;
            }

            if (($parent_storage->flags & ClassLikeStorage::IS_TRAIT) === 0 && $this->isPrivateProperty($parent_storage, $property_name)) {
                continue;
            }

            $storage->declaring_property_ids[$property_name] = $declaring_property_class;
        }

        // register where they're declared
        foreach ($parent_storage->inheritable_property_ids as $property_name => $inheritable_property_id) {
            if (($parent_storage->flags & ClassLikeStorage::IS_TRAIT) === 0 && $this->isPrivateProperty($parent_storage, $property_name)) {
                continue;
            }

            if (($parent_storage->flags & ClassLikeStorage::IS_TRAIT) === 0) {
                $storage->overridden_property_ids[$property_name][] = $inheritable_property_id;
            }

            $storage->inheritable_property_ids[$property_name] = $inheritable_property_id;
        }

        // the class populates its traits before its parent: a source of the class wins over the one of the trait
        // declaring the property, which wins over the one of the parent (see populateInterfaceData() for interfaces)
        if (($parent_storage->flags & ClassLikeStorage::IS_INTERFACE) === 0) {
            foreach ($parent_storage->details?->property_taint_sources ?? [] as $property_name => $taints) {
                if (($parent_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
                    ? $this->getTraitDeclaringProperty($storage, $property_name)?->name === $parent_storage->name
                    : !$this->isPrivateProperty($parent_storage, $property_name)
                ) {
                    $storage->ownDetails()->property_taint_sources[$property_name] ??= $taints;
                }
            }
        }
    }

    /**
     * Whether the class or the trait declaring the property declares what a read of it is a source of
     *
     * @psalm-capabilities read-props
     */
    private function declaresTaintSource(ClassLikeStorage $storage, string $property_name): bool
    {
        if (($storage->properties[$property_name]->details?->taint_source_types ?? null) !== null) {
            return true;
        }

        $trait_storage = $this->getTraitDeclaringProperty($storage, $property_name);

        return isset($trait_storage->details?->property_taint_sources[$property_name]);
    }

    /**
     * The first of the traits of the class declaring the property, whose property PHP and Psalm take
     *
     * @psalm-capabilities read-props
     */
    private function getTraitDeclaringProperty(ClassLikeStorage $storage, string $property_name): ?ClassLikeStorage
    {
        foreach ($storage->used_traits as $trait_lc => $_) {
            $trait_storage = $this->classlikes->getStorageFor($trait_lc);

            if (isset($trait_storage->declaring_property_ids[$property_name])) {
                return $trait_storage;
            }
        }

        return null;
    }

    /**
     * A property redeclared without a docblock type has the docblock type of the property it overrides, where the
     * native types are the same
     */
    private function inheritPropertyTypes(ClassLikeStorage $storage): void
    {
        $promoted_params = [];

        foreach ($storage->methods['__construct']->params ?? [] as $param) {
            if (($param->flags & FunctionLikeParameter::PROMOTED_PROPERTY) !== 0) {
                $promoted_params[$param->name] = $param;
            }
        }

        $parent_storage = $storage->parent_class !== null
            && $this->classlike_storage_provider->has($storage->parent_class)
                ? $this->classlike_storage_provider->get($storage->parent_class)
                : null;
        $template_result = null;

        foreach ($storage->properties as $property_name => $property_storage) {
            if (($property_storage->flags & PropertyStorage::HAS_DOCBLOCK_TYPE) !== 0) {
                continue;
            }

            $promoted_param = $promoted_params[$property_name] ?? null;

            if (($property_storage->flags & PropertyStorage::INHERITED_TYPE) !== 0) {
                // populated again
                $property_storage->type = $property_storage->details?->own_type;
                $property_storage->setDetail('own_type', null);
                $property_storage->setFlag(PropertyStorage::INHERITED_TYPE, false);

                if ($promoted_param) {
                    $promoted_param->type = $property_storage->type;
                    $promoted_param->type_location = $property_storage->type_location;
                }
            }

            $documenting_class = $parent_storage->declaring_property_ids[$property_name] ?? null;

            if ($parent_storage === null
                || $documenting_class === null
                || !$this->classlike_storage_provider->has($documenting_class)
            ) {
                continue;
            }

            $documenting_property_storage = $this->classlike_storage_provider->get($documenting_class)
                ->properties[$property_name] ?? null;

            if ($documenting_property_storage === null
                || $documenting_property_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
                || $documenting_property_storage->type === null
                || !(($documenting_property_storage->flags & PropertyStorage::HAS_DOCBLOCK_TYPE) !== 0 || ($documenting_property_storage->flags & PropertyStorage::INHERITED_TYPE) !== 0)
                || $property_storage->is_static !== $documenting_property_storage->is_static
                || (($property_storage->flags & PropertyStorage::NATIVE_READONLY) !== 0) !== (($documenting_property_storage->flags & PropertyStorage::NATIVE_READONLY) !== 0)
                || !($property_storage->signature_type === null
                    ? $documenting_property_storage->signature_type === null
                    : $documenting_property_storage->signature_type !== null
                        && $property_storage->signature_type->equals($documenting_property_storage->signature_type))
            ) {
                continue;
            }

            // `self` and `parent` are those of the class the docblock is written for (a trait's user for a trait)
            $appearing_property_id = $parent_storage->appearing_property_ids[$property_name] ?? $documenting_class;
            [$self_class] = explode('::$', $appearing_property_id);
            $type = $documenting_property_storage->type->replaceClassLike('self', $self_class);

            $self_class_parent = $this->classlike_storage_provider->has($self_class)
                ? $this->classlike_storage_provider->get($self_class)->parent_class
                : null;

            if ($self_class_parent !== null) {
                $type = $type->replaceClassLike('parent', $self_class_parent);
            }

            if ($storage->template_extended_params !== null) {
                // localizing a type computed from templates takes a Codebase, which population has not
                if ((new ContainsTemplateExpressionVisitor())->isIn($type)) {
                    continue;
                }

                $template_result ??= TemplateResult::fromExtendedParams($storage->template_extended_params);

                $type = TemplateInferredTypeReplacer::replace($type, $template_result, null);

                // a template replaced by its bound, or by `mixed` when the bound is missing, is still a docblock type
                if ($documenting_property_storage->type->from_docblock) {
                    $type = $type->setFromDocblock();
                }
            }

            $property_storage->setDetail('own_type', $property_storage->type);
            $property_storage->type = $type;
            $property_storage->setFlag(PropertyStorage::INHERITED_TYPE, true);

            if ($promoted_param) {
                $promoted_param->type = $type;
                // the default is checked against the type
                $promoted_param->type_location ??= $promoted_param->location;
            }
        }
    }
}
