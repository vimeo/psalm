<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\VarLikeIdentifier;
use PhpParser\NodeFinder;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_key_exists;
use function array_keys;
use function count;
use function get_object_vars;
use function implode;
use function is_string;
use function preg_match_all;
use function serialize;
use function sort;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;

/**
 * Shares what the constructor of a parent initialises between its subclasses that have no constructor
 *
 * Such a subclass checks its uninitialised properties by analysing the parent constructor with `$this` being the
 * subclass ({@see \Psalm\Internal\Analyzer\ClassAnalyzer::checkPropertyInitialization()}). That analysis only
 * depends on the subclass through the names the analysed code uses: a second subclass that resolves each of those
 * names to the same member, starts with the same properties and has the same ancestry reuses the result of the
 * first, and the references the analysis recorded are recorded again for it.
 *
 * @psalm-import-type CapturedReferences from CodeUseGraph
 * @internal
 */
final class InheritedConstructorInitializations
{
    private const MAGIC_METHODS = ['__get', '__set', '__isset', '__unset', '__call', '__callstatic'];

    /** Methods the code can call without naming them (casts, `clone`, `foreach`, array access, serialization) */
    private const IMPLICIT_METHODS = [
        '__toString', '__invoke', '__clone', '__serialize', '__unserialize', '__sleep', '__wakeup', '__destruct',
        '__debugInfo', 'getIterator', 'current', 'key', 'next', 'rewind', 'valid', 'offsetGet', 'offsetSet',
        'offsetExists', 'offsetUnset', 'count', 'jsonSerialize',
    ];

    /** Subclasses that resolve the names differently each add a result: past this, they are analysed */
    private const MAX_RESULTS_PER_INPUT = 32;

    /**
     * Input key => results computed for it
     *
     * @var array<string, list<array{
     *     names: list<string>,
     *     class_key: string,
     *     subject: lowercase-string,
     *     vars: array<string, Union>,
     *     possibly_vars: list<string>,
     *     references: CapturedReferences,
     *     mixed_member_names: list<array{string, string}>
     * }>>
     */
    private array $results = [];

    /**
     * The methods analysed while a result is computed, with the files declaring them
     *
     * @var list<array{string, ClassMethod}>|null
     */
    private ?array $analysed_methods = null;

    /**
     * Constructor => the names its own body uses, or null if it accesses a member by a dynamic name
     *
     * @var array<lowercase-string, list<string>|null>
     */
    private array $constructor_names = [];

    /**
     * The classlikes named in a declared type of the codebase
     *
     * @var array<lowercase-string, true>|null
     */
    private ?array $classlikes_in_declared_types = null;

    /** How many results were reused */
    private int $reuse_count = 0;

    /** @psalm-mutation-free */
    public function getReuseCount(): int
    {
        return $this->reuse_count;
    }

    /** @psalm-external-mutation-free */
    public function clear(): void
    {
        $this->results = [];
        $this->constructor_names = [];
        $this->classlikes_in_declared_types = null;
    }

    /**
     * @return list<array{string, ClassMethod}>
     * @psalm-external-mutation-free
     */
    private function stopRecordingAnalysedMethods(): array
    {
        $analysed_methods = $this->analysed_methods ?? [];
        $this->analysed_methods = null;

        return $analysed_methods;
    }

    /** @psalm-external-mutation-free */
    public function recordAnalysedMethod(string $file_path, ClassMethod $stmt): void
    {
        if ($this->analysed_methods !== null) {
            $this->analysed_methods[] = [$file_path, $stmt];
        }
    }

    /**
     * Collects in $context what the parent constructor $method_id initialises for the subclass $subject_class,
     * which has no constructor of its own
     */
    public function collect(
        Codebase $codebase,
        FileAnalyzer $file_analyzer,
        MethodIdentifier $method_id,
        Context $context,
        string $subject_class,
    ): void {
        $subject_storage = $codebase->classlike_storage_provider->get($subject_class);
        $subject_lc = strtolower($subject_storage->name);
        $method_id_lc = strtolower((string) $method_id);

        // the names of the constructor are among those of every result: if they already rule the subclass out, no
        // result can be reused or stored
        $ruled_out = array_key_exists($method_id_lc, $this->constructor_names)
            && ($this->constructor_names[$method_id_lc] === null
                || $this->getClassKey(
                    $codebase,
                    $subject_storage,
                    $method_id,
                    $this->constructor_names[$method_id_lc],
                ) === null);

        $input_key = !$ruled_out
            && $this->analysed_methods === null
            && $codebase->taint_flow_graph === null
            && !$codebase->alter_code
            && !$codebase->store_node_types
            && !IssueBuffer::isRecording()
            && Config::getInstance()->getPluginClasses() === []
            && Config::getInstance()->plugin_paths === []
                ? self::getInputKey($method_id, $context, $subject_lc)
                : null;

        if ($input_key === null) {
            $file_analyzer->getMethodMutations($method_id, $context);

            return;
        }

        // the results of one input mostly cover the same methods, so the same names
        $class_keys = [];

        foreach ($this->results[$input_key] ?? [] as $result) {
            $names_key = implode(',', $result['names']);
            $class_keys[$names_key] ??= $this->getClassKey($codebase, $subject_storage, $method_id, $result['names']);

            if ($class_keys[$names_key] !== $result['class_key']) {
                continue;
            }

            foreach ($result['vars'] as $var_id => $type) {
                $context->vars_in_scope[$var_id] = $type;
            }

            foreach ($result['possibly_vars'] as $var_id) {
                $context->vars_possibly_in_scope[$var_id] = true;
            }

            $rename = static fn(string $id): string => self::renameClass($id, $result['subject'], $subject_lc);

            $codebase->code_use_graph->replay($result['references'], $rename);

            foreach ($result['mixed_member_names'] as [$member_id, $reference]) {
                $codebase->analyzer->addMixedMemberName($rename($member_id), $rename($reference));
            }

            ++$this->reuse_count;

            return;
        }

        if (count($this->results[$input_key] ?? []) >= self::MAX_RESULTS_PER_INPUT) {
            $file_analyzer->getMethodMutations($method_id, $context);

            return;
        }

        $vars_before = $context->vars_in_scope;
        $possibly_vars_before = $context->vars_possibly_in_scope;
        $issue_count = IssueBuffer::getUncoveredIssueCount();

        $this->analysed_methods = [];
        $codebase->code_use_graph->startCapture();
        $codebase->analyzer->startCapturingMixedMemberNames();

        try {
            $file_analyzer->getMethodMutations($method_id, $context);
        } finally {
            $analysed_methods = $this->stopRecordingAnalysedMethods();
            $references = $codebase->code_use_graph->stopCapture();
            $mixed_member_names = $codebase->analyzer->stopCapturingMixedMemberNames();
        }

        if (!array_key_exists($method_id_lc, $this->constructor_names)) {
            $this->constructor_names[$method_id_lc] = $analysed_methods
                ? self::collectNames($codebase, [$analysed_methods[0]])
                : null;
        }

        // an issue can name the subclass, and the config can report it for one subclass and not another; the
        // suppressions of the analysed code are the same for every subclass
        if (IssueBuffer::getUncoveredIssueCount() !== $issue_count) {
            return;
        }

        $names = self::collectNames($codebase, $analysed_methods);

        if ($names === null) {
            return;
        }

        $class_key = $this->getClassKey($codebase, $subject_storage, $method_id, $names);

        if ($class_key === null) {
            return;
        }

        $vars = [];

        // the variables of the constructor end up in the context too
        foreach ($context->vars_in_scope as $var_id => $type) {
            if (($vars_before[$var_id] ?? null) === $type) {
                continue;
            }

            if (str_contains(strtolower($type->getId()), $subject_lc)
                || ($type->initialized_class !== null && strtolower($type->initialized_class) === $subject_lc)
            ) {
                return;
            }

            $vars[$var_id] = $type;
        }

        $possibly_vars = [];

        foreach ($context->vars_possibly_in_scope as $var_id => $_) {
            if (!isset($possibly_vars_before[$var_id])) {
                $possibly_vars[] = $var_id;
            }
        }

        $renamed_pairs = [...$references['edges'], ...$references['locations'], ...$mixed_member_names];

        foreach ($references['files'] as [$node]) {
            $renamed_pairs[] = [$node, ''];
        }

        foreach ($renamed_pairs as [$first_id, $second_id]) {
            if (!self::canRename($first_id, $subject_lc) || !self::canRename($second_id, $subject_lc)) {
                return;
            }
        }

        $this->results[$input_key][] = [
            'names' => $names,
            'class_key' => $class_key,
            'subject' => $subject_lc,
            'vars' => $vars,
            'possibly_vars' => $possibly_vars,
            'references' => $references,
            'mixed_member_names' => $mixed_member_names,
        ];
    }

    /**
     * What the analysis reads of the context, except the class of `$this`
     *
     * @param lowercase-string $subject_lc
     * @psalm-mutation-free
     */
    private static function getInputKey(MethodIdentifier $method_id, Context $context, string $subject_lc): ?string
    {
        $this_type = $context->vars_in_scope['$this'] ?? null;

        if ($this_type === null || !$this_type->isSingleAtomic()) {
            return null;
        }

        $this_atomic = $this_type->getSingleAtomic();

        if (!$this_atomic instanceof TNamedObject
            || $this_atomic instanceof TGenericObject
            || $this_atomic->extra_types
            || strtolower($this_atomic->value) !== $subject_lc
        ) {
            return null;
        }

        $parts = [
            strtolower((string) $method_id),
            $context->collect_nonprivate_initializations ? '1' : '0',
            $context->strict_types ? '1' : '0',
            $this_atomic->is_static ? '1' : '0',
            implode(',', array_keys($context->initialized_methods)),
        ];

        // the properties of `$this` go into the analysis, and the parameters of the constructor get its variables
        // (static properties, keyed by the class name, don't)
        foreach ($context->vars_in_scope as $var_id => $type) {
            if ($var_id === '$this' || (!str_starts_with($var_id, '$this->') && str_contains($var_id, '::'))) {
                continue;
            }

            $type_key = self::getTypeKey($type);

            if ($type_key === null) {
                return null;
            }

            $parts[] = $var_id . '=' . $type_key;
        }

        foreach ($context->vars_possibly_in_scope as $var_id => $_) {
            if (str_starts_with($var_id, '$this->') || !str_contains($var_id, '::')) {
                $parts[] = $var_id;
            }
        }

        return implode("\n", $parts);
    }

    /** @psalm-pure */
    private static function getTypeKey(Union $type): ?string
    {
        $properties = get_object_vars($type);

        // data flow nodes belong to the analysis of one class
        if ($type->parent_nodes !== []) {
            return null;
        }

        unset($properties['parent_nodes']);

        return $type->getId() . serialize($properties);
    }

    /**
     * The identifiers the analysed methods contain (code, strings and docblocks), or null if one of them accesses a
     * member by a dynamic name, whose resolution can't be compared
     *
     * @param list<array{string, ClassMethod}> $analysed_methods
     * @return list<string>|null
     */
    private static function collectNames(Codebase $codebase, array $analysed_methods): ?array
    {
        $names = [];
        $node_finder = new NodeFinder();

        foreach ($analysed_methods as [$file_path, $stmt]) {
            $dynamic_node = $node_finder->findFirst(
                $stmt,
                static fn(Node $node): bool => self::isDynamicAccess($node),
            );

            if ($dynamic_node !== null) {
                return null;
            }

            $comments = $stmt->getComments();
            $start = isset($comments[0])
                ? $comments[0]->getStartFilePos()
                : (int) $stmt->getAttribute('startFilePos');
            $end = (int) $stmt->getAttribute('endFilePos');

            $contents = substr($codebase->file_provider->getContents($file_path), $start, $end - $start + 1);

            preg_match_all('/[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*/', $contents, $matches);

            $names_lc = [];

            foreach ($matches[0] ?? [] as $name) {
                $names[$name] = true;
                $names_lc[strtolower($name)] = true;
            }

            // an imported alias stands for the short name of the class it imports, in any namespace of the file
            $file_storage = $codebase->file_storage_provider->get($file_path);

            foreach ([$file_storage->aliases, ...$file_storage->namespace_aliases] as $aliases) {
                foreach ($aliases->uses ?? [] as $alias_lc => $imported) {
                    if (isset($names_lc[$alias_lc])) {
                        $names[substr($imported, (int) strrpos('\\' . $imported, '\\'))] = true;
                    }
                }
            }
        }

        foreach (self::IMPLICIT_METHODS as $name) {
            $names[$name] = true;
        }

        $names = array_keys($names);
        sort($names);

        return $names;
    }

    /** @psalm-mutation-free */
    private static function isDynamicAccess(Node $node): bool
    {
        if ($node instanceof Expr\MethodCall
            || $node instanceof Expr\NullsafeMethodCall
            || $node instanceof Expr\PropertyFetch
            || $node instanceof Expr\NullsafePropertyFetch
            || $node instanceof Expr\ClassConstFetch
        ) {
            return !$node->name instanceof Identifier;
        }

        if ($node instanceof Expr\StaticCall) {
            return !$node->name instanceof Identifier || !$node->class instanceof Name;
        }

        if ($node instanceof Expr\StaticPropertyFetch) {
            return !$node->name instanceof VarLikeIdentifier || !$node->class instanceof Name;
        }

        if ($node instanceof Expr\New_ || $node instanceof Expr\Instanceof_) {
            return $node->class instanceof Expr;
        }

        if ($node instanceof Expr\Variable) {
            return !is_string($node->name);
        }

        if ($node instanceof Expr\FuncCall) {
            return !$node->name instanceof Name;
        }

        return $node instanceof Expr\Eval_ || $node instanceof Expr\Include_;
    }

    /**
     * How the subclass resolves each of the names: two subclasses with the same key go through the same analysis
     *
     * The analysis can compare `$this` with a type declared outside of the analysed code (a parameter of a function it
     * calls): a subclass that such a type names, or that a class it names extends, isn't keyed.
     *
     * @param list<string> $names
     */
    private function getClassKey(
        Codebase $codebase,
        ClassLikeStorage $storage,
        MethodIdentifier $method_id,
        array $names,
    ): ?string {
        $provider = $codebase->classlike_storage_provider;
        $subject_lc = strtolower($storage->name);
        $constructor_class_lc = strtolower($method_id->fq_class_name);

        if (($storage->template_types ?? []) !== []
            || $storage->parent_class === null
            || $storage->is_enum
            || $storage->namedMixins !== []
            || $storage->templatedMixins !== []
        ) {
            return null;
        }

        $parent_storage = $provider->get($storage->parent_class);

        foreach (self::MAGIC_METHODS as $magic_method) {
            if (isset($storage->methods[$magic_method])) {
                return null;
            }
        }

        // pseudo members the subclass declares itself
        if (!self::isInherited($storage->pseudo_methods, $parent_storage->pseudo_methods)
            || !self::isInherited($storage->pseudo_static_methods, $parent_storage->pseudo_static_methods)
            || !self::isInherited($storage->pseudo_property_get_types, $parent_storage->pseudo_property_get_types)
            || !self::isInherited($storage->pseudo_property_set_types, $parent_storage->pseudo_property_set_types)
        ) {
            return null;
        }

        $constructor_storage = $provider->get($constructor_class_lc);

        // the classes between the subclass and the constructor's class, whose members are shared by the subclasses
        // that extend them
        $intermediate_classes = [];

        foreach ($storage->parent_classes as $parent_class_lc => $_) {
            if ($parent_class_lc !== $constructor_class_lc
                && !isset($constructor_storage->parent_classes[$parent_class_lc])
            ) {
                $intermediate_classes[] = $parent_class_lc;
            }
        }

        $class_implements = array_keys($storage->class_implements);
        sort($class_implements);
        $used_traits = array_keys($storage->used_traits);
        sort($used_traits);

        $template_extended_params = [];

        foreach ($storage->template_extended_params ?? [] as $class => $params) {
            foreach ($params as $param_name => $param_type) {
                $template_extended_params[] = $class . ':' . $param_name . '=' . $param_type->getId();
            }
        }

        $parts = [
            implode(',', $intermediate_classes),
            implode(',', $class_implements),
            implode(',', $used_traits),
            implode(',', $template_extended_params),
            serialize([
                $storage->final,
                $storage->abstract,
                $storage->readonly,
                $storage->deprecated,
                $storage->internal,
                $storage->capabilities,
                $storage->sealed_properties,
                $storage->sealed_methods,
            ]),
        ];

        $classlikes_in_declared_types = $this->getClasslikesInDeclaredTypes($codebase);
        $short_names_lc = [];

        foreach ([$subject_lc => true] + $storage->dependent_classlikes as $class_lc => $_) {
            if (isset($classlikes_in_declared_types[$class_lc])) {
                return null;
            }

            $short_names_lc[substr($class_lc, (int) strrpos('\\' . $class_lc, '\\'))] = true;
        }

        foreach ($names as $name) {
            $name_lc = strtolower($name);

            if (isset($short_names_lc[$name_lc])) {
                return null;
            }

            if (isset($storage->declaring_method_ids[$name_lc])) {
                $appearing_method_id = $storage->appearing_method_ids[$name_lc] ?? null;

                if ($appearing_method_id === null
                    || strtolower($appearing_method_id->fq_class_name) === $subject_lc
                ) {
                    return null;
                }

                $parts[] = 'm ' . $name_lc . '=' . strtolower((string) $storage->declaring_method_ids[$name_lc])
                    . '@' . strtolower((string) $appearing_method_id);
            }

            if (isset($storage->potential_declaring_method_ids[$name_lc])) {
                $potential_declaring_method_ids = [];

                // the subclass itself is among them
                foreach ($storage->potential_declaring_method_ids[$name_lc] as $potential_method_id => $_) {
                    $potential_declaring_method_ids[] = self::renameClass($potential_method_id, $subject_lc, '');
                }

                $parts[] = 'pm ' . $name_lc . '=' . implode(',', $potential_declaring_method_ids);
            }

            if (isset($storage->declaring_property_ids[$name])) {
                $property_key = self::getPropertyKey($codebase, $storage, $name);

                if ($property_key === null) {
                    return null;
                }

                $parts[] = 'p ' . $name . '=' . $property_key;
            }

            if (isset($storage->constants[$name])) {
                if (($parent_storage->constants[$name] ?? null) !== $storage->constants[$name]) {
                    return null;
                }

                $parts[] = 'c ' . $name;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * @return array<lowercase-string, true>
     */
    private function getClasslikesInDeclaredTypes(Codebase $codebase): array
    {
        if ($this->classlikes_in_declared_types === null) {
            $this->classlikes_in_declared_types = [];

            foreach ($codebase->file_storage_provider->getAll() as $file_storage) {
                $this->classlikes_in_declared_types += $file_storage->classlikes_in_declared_types;
            }
        }

        return $this->classlikes_in_declared_types;
    }

    /**
     * @param array<string, object> $members
     * @param array<string, object> $parent_members
     * @psalm-pure
     */
    private static function isInherited(array $members, array $parent_members): bool
    {
        foreach ($members as $name => $member) {
            if (($parent_members[$name] ?? null) !== $member) {
                return false;
            }
        }

        return true;
    }

    /** @psalm-capabilities read-props */
    private static function getPropertyKey(Codebase $codebase, ClassLikeStorage $storage, string $name): ?string
    {
        $declaring_class = $storage->declaring_property_ids[$name];
        $appearing_class = $storage->appearing_property_ids[$name] ?? $declaring_class;

        if ($declaring_class !== $storage->name && $appearing_class !== $storage->name) {
            $property = $codebase->classlike_storage_provider->get($declaring_class)->properties[$name] ?? null;

            // the body of a hook isn't among the analysed methods
            if ($property === null || $property->hook_get !== null || $property->hook_set !== null) {
                return null;
            }

            return strtolower($declaring_class) . '@' . strtolower($appearing_class);
        }

        // only redeclared by the subclass itself: compared by what it declares
        if ($declaring_class !== $storage->name || !isset($storage->properties[$name])) {
            return null;
        }

        $property = $storage->properties[$name];

        if ($property->hook_get !== null || $property->hook_set !== null) {
            return null;
        }

        return 'self ' . serialize([
            $property->type?->getId(),
            $property->signature_type?->getId(),
            $property->visibility,
            $property->set_visibility,
            $property->is_static,
            $property->is_final,
            $property->is_virtual,
            $property->has_default,
            $property->readonly,
            $property->native_readonly,
            $property->allow_private_mutation,
            $property->is_promoted,
            $property->deprecated,
            $property->internal,
        ]);
    }

    /**
     * @param lowercase-string $class_lc
     * @psalm-pure
     */
    private static function canRename(string $id, string $class_lc): bool
    {
        $renamed = self::renameClass($id, $class_lc, '');

        return !str_contains(strtolower($renamed), $class_lc);
    }

    /**
     * Replaces the class of a node id (`kind class::member` or `kind class`) or a member id (`class::member`)
     *
     * @psalm-pure
     */
    private static function renameClass(string $id, string $from_lc, string $to_lc): string
    {
        $space = strpos($id, ' ');
        $prefix = $space === false ? '' : substr($id, 0, $space + 1);
        $member = $space === false ? $id : substr($id, $space + 1);

        if ($member === $from_lc) {
            return $prefix . $to_lc;
        }

        if (str_starts_with($member, $from_lc . '::')) {
            return $prefix . $to_lc . substr($member, strlen($from_lc));
        }

        return $id;
    }
}
