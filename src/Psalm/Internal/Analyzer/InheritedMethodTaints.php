<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use InvalidArgumentException;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Codebase\Properties;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_key_exists;
use function in_array;
use function spl_object_id;
use function strtolower;

/**
 * The taints of an inherited method run on an object of a class inheriting it: its body is analyzed again for that
 * class, with nodes of its own, so that what the method sets on the properties of the object, and what it returns
 * of them, is that class's, rather than shared by every class inheriting it.
 *
 * @internal
 */
final class InheritedMethodTaints
{
    /** The class of the object a call of an inherited method (parent::, self::, A::) runs on, set on its arguments */
    public const BODY_CLASS_ATTRIBUTE = 'inheritedMethodBodyClass';

    /** @var array<string, string|null> class (lowercase) and declaring method id => suffix of its nodes, if any */
    private static array $bodies = [];

    /** The graph the bodies analyzed are in */
    private static ?int $graph_id = null;

    /**
     * The suffix of the nodes of the body of $declaring_method_id analyzed for objects of $class, if it is
     * (analyzing it now if needed), or null: calls go to the method itself.
     */
    public static function getBodySuffix(
        StatementsAnalyzer $statements_analyzer,
        string $class,
        MethodIdentifier $declaring_method_id,
    ): ?string {
        $codebase = $statements_analyzer->codebase;

        if ($codebase->taint_flow_graph === null
            // a call in a file the taint analysis ignores adds nothing to its graph (see StatementsAnalyzer)
            || !$codebase->config->trackTaintsInPath($statements_analyzer->getFilePath())
            || strtolower($class) === $declaring_method_id->fq_class_name
            || !$codebase->classlike_storage_provider->has($class)
            || !$codebase->classlike_storage_provider->has($declaring_method_id->fq_class_name)
        ) {
            return null;
        }

        if (self::$graph_id !== spl_object_id($codebase->taint_flow_graph)) {
            self::$graph_id = spl_object_id($codebase->taint_flow_graph);
            self::$bodies = [];
        }

        $class_storage = $codebase->classlike_storage_provider->get($class);
        $key = strtolower($class_storage->name) . ' ' . (string) $declaring_method_id;

        if (array_key_exists($key, self::$bodies)) {
            return self::$bodies[$key];
        }

        self::$bodies[$key] = null;

        if (!self::hasBodyFor($codebase, $class_storage, $declaring_method_id)) {
            return null;
        }

        $declaring_class_storage = $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name);

        $suffix = ' for ' . $class_storage->name;
        self::$bodies[$key] = $suffix;

        $class = $class_storage->name;
        $declaring_class = $declaring_class_storage->name;

        ProjectAnalyzer::getInstance()->analyzeInFileOfClassLike(
            $declaring_class,
            $statements_analyzer->getRootFilePath(),
            $statements_analyzer->getRootFileName(),
            static function (FileAnalyzer $file_analyzer) use (
                $class,
                $declaring_class,
                $declaring_method_id,
                $suffix,
            ): void {
                self::analyzeBody($file_analyzer, $class, $declaring_class, $declaring_method_id, $suffix);
            },
        );

        return $suffix;
    }

    /**
     * Whether the body of $declaring_method_id is analyzed for the class of $class_storage
     */
    private static function hasBodyFor(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        MethodIdentifier $declaring_method_id,
    ): bool {
        try {
            $method_storage = $codebase->methods->getStorage($declaring_method_id);
        } catch (InvalidArgumentException) {
            return false;
        }

        $declaring_class_storage = $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name);

        return !($method_storage->is_static
            // the taints of an object of a class specialized per instance already travel with the object
            || $declaring_class_storage->specialize_instance
            || $class_storage->specialize_instance
            || $method_storage->abstract
            || $method_storage->location === null
            || !$declaring_class_storage->user_defined
            || $declaring_class_storage->is_trait
            || $declaring_class_storage->is_interface
            || $class_storage->is_trait
            || $class_storage->is_interface
            || !$codebase->config->isInProjectDirs($method_storage->location->file_path)
            // only a deep scan queues the classes a body names: a full run deep-scans every project file, and a
            // partial one the files declaring the methods the classes it names inherit (see
            // Scanner::queueFilesOfInheritedMethods()), but the body of a file only shallow-scanned (e.g. through a
            // class only a body analyzed again names) may name a class that wasn't scanned, e.g. narrowing `$this`
            || !($codebase->scanner->getScannedFiles()[$method_storage->location->file_path] ?? false)
            || !$codebase->classExtends($class_storage->name, $declaring_class_storage->name)
        );
    }

    /**
     * The classes inheriting property $prop_name of $class whose objects run the body being analyzed, the one of
     * $method_id, as it is, or null if all of them may. An object of a class overriding the method only runs it
     * through a call naming it (parent::, ...), which goes to the body analyzed for that class.
     *
     * @return list<string>|null
     */
    public static function getClassesRunningBody(
        Codebase $codebase,
        string $class,
        string $method_id,
        string $prop_name,
    ): ?array {
        if (DataFlowNode::$body_suffix !== null || !MethodIdentifier::isValidMethodIdReference($method_id)) {
            return null;
        }

        $method_id = MethodIdentifier::wrap($method_id);
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null || strtolower($declaring_method_id->fq_class_name) !== strtolower($class)) {
            return null;
        }

        $class_storage = $codebase->classlike_storage_provider->get($class);
        $classes = [];
        $is_overridden = false;

        foreach ($class_storage->dependent_classlikes as $dependent_class => $_) {
            $dependent_storage = $codebase->classlike_storage_provider->get($dependent_class);
            $dependent_method_id = $dependent_storage->declaring_method_ids[$method_id->method_name] ?? null;

            if ($dependent_method_id !== null
                && (string) $dependent_method_id !== (string) $declaring_method_id
                && self::hasBodyFor($codebase, $dependent_storage, $declaring_method_id)
            ) {
                $is_overridden = true;
            } elseif (in_array(
                $class_storage->name,
                InstancePropertyAssignmentAnalyzer::getPropertyAncestors($codebase, $dependent_class, $prop_name),
                true,
            )) {
                $classes[] = $dependent_storage->name;
            }
        }

        return $is_overridden ? $classes : null;
    }

    /**
     * Links the parameters of the method $stmt names (parent::, self::, A::) to those of its body analyzed for the
     * classes overriding it whose objects may run it there: the class of `$this` for a callable of the method, whose
     * calls go to the method itself, and the subclasses of the class of `$this` for a call in the class declaring it.
     */
    public static function addNamedMethod(
        StatementsAnalyzer $statements_analyzer,
        StaticCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $graph = $codebase->taint_flow_graph;
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($graph === null
            || $declaring_method_id === null
            || !isset($context->vars_in_scope['$this'])
            || !$stmt->class instanceof Name
            || $stmt->class->toLowerString() === 'static'
        ) {
            return;
        }

        $method_name = $declaring_method_id->method_name;
        $classes = [];

        foreach ($context->vars_in_scope['$this']->getAtomicTypes() as $this_atomic) {
            if (!$this_atomic instanceof TNamedObject
                || !$codebase->classlike_storage_provider->has($this_atomic->value)
            ) {
                continue;
            }

            if ($stmt->isFirstClassCallable()) {
                $classes[] = $this_atomic->value;
            }

            if (strtolower($this_atomic->value) !== strtolower($declaring_method_id->fq_class_name)) {
                continue;
            }

            $this_storage = $codebase->classlike_storage_provider->get($this_atomic->value);

            foreach ($this_storage->dependent_classlikes as $class => $_) {
                $overriding_method_id = $codebase->classlike_storage_provider->get($class)
                    ->declaring_method_ids[$method_name] ?? null;

                if ($overriding_method_id !== null
                    && (string) $overriding_method_id !== (string) $declaring_method_id
                ) {
                    $classes[] = $class;
                }
            }
        }

        foreach ($classes as $class) {
            $suffix = self::getBodySuffix($statements_analyzer, $class, $declaring_method_id);

            if ($suffix === null) {
                continue;
            }

            $method_storage = $codebase->methods->getStorage($declaring_method_id);
            $cased_method_id = $codebase->methods->getCasedMethodId($declaring_method_id);

            foreach ($method_storage->params as $offset => $_) {
                $create = static fn(): DataFlowNode => DataFlowNode::getForMethodArgument(
                    $cased_method_id,
                    $offset,
                    $method_storage,
                );
                $method_node = self::outsideOfBodies($create);
                $body_node = self::withMethodSuffix($declaring_method_id, $suffix, $create);

                $graph->addNode($method_node);
                $graph->addNode($body_node);
                $graph->addPath($method_node, $body_node, 'arg');
            }
        }
    }

    private static function analyzeBody(
        FileAnalyzer $file_analyzer,
        string $class,
        string $declaring_class,
        MethodIdentifier $declaring_method_id,
        string $suffix,
    ): void {
        $class_analyzer = $file_analyzer->getClassAnalyzer(strtolower($declaring_class));

        if ($class_analyzer === null) {
            return;
        }

        // the body of the declaring class, run on an object of $class
        $context = new Context($declaring_class);
        $context->vars_in_scope['$this'] = new Union([new TNamedObject($class)]);
        // not the scope of an analysis collecting initializations, which may be skipped (see FunctionLikeAnalyzer)
        $context->vars_in_scope['$__inherited_body_for'] = new Union([new TNamedObject($class)]);

        $old_body_suffix = DataFlowNode::$body_suffix;
        $old_location_suffix = DataFlowNode::$location_suffix;
        $method_id_lc = strtolower((string) $declaring_method_id);
        $old_method_suffix = DataFlowNode::$method_suffixes[$method_id_lc] ?? null;

        DataFlowNode::$body_suffix = DataFlowNode::$location_suffix = $suffix;
        DataFlowNode::$method_suffixes[$method_id_lc] = $suffix;
        $edits_before = IssueBuffer::startDiscardedRecording();

        try {
            $class_analyzer->analyzeMethodForInheritingClass($declaring_method_id->method_name, $context);
        } finally {
            IssueBuffer::stopDiscardedRecording($edits_before);
            DataFlowNode::$body_suffix = $old_body_suffix;
            DataFlowNode::$location_suffix = $old_location_suffix;

            if ($old_method_suffix === null) {
                unset(DataFlowNode::$method_suffixes[$method_id_lc]);
            } else {
                DataFlowNode::$method_suffixes[$method_id_lc] = $old_method_suffix;
            }
        }
    }

    /**
     * Runs the analysis of a body of a trait for $class, which uses it: its nodes are those of that class, as the
     * other classes using the trait may give its code other types
     *
     * @template T
     * @param callable(): T $analyze
     * @return T
     */
    public static function analyzeTraitBody(string $class, callable $analyze): mixed
    {
        $old_location_suffix = DataFlowNode::$location_suffix;
        // an anonymous class in the body of a trait or of an inherited method may use a trait
        DataFlowNode::$location_suffix .= DataFlowNode::getTraitUserSuffix($class);

        try {
            return $analyze();
        } finally {
            DataFlowNode::$location_suffix = $old_location_suffix;
        }
    }

    /**
     * The property `$this->$prop_name` of the body of an inherited method analyzed for a class inheriting it: the
     * private property of the class declaring the method is that class's, others are those of the object's class
     */
    public static function getPropertyIdInBody(
        Codebase $codebase,
        ?Context $context,
        PropertyFetch $stmt,
        string $property_id,
    ): string {
        if (DataFlowNode::$body_suffix === null
            || $context === null
            || $context->self === null
            || !$stmt->var instanceof Variable
            || $stmt->var->name !== 'this'
        ) {
            return $property_id;
        }

        $prop_name = Properties::splitPropertyId($property_id)[1];

        return self::isPrivateIn($codebase, $context->self, $prop_name)
            ? $codebase->classlike_storage_provider->get($context->self)->name . '::$' . $prop_name
            : $property_id;
    }

    /**
     * Whether $class declares property $prop_name private
     *
     * @psalm-capabilities read-props
     */
    public static function isPrivateIn(Codebase $codebase, string $class, string $prop_name): bool
    {
        if (!$codebase->classlike_storage_provider->has($class)) {
            return false;
        }

        $property = $codebase->classlike_storage_provider->get($class)->properties[$prop_name] ?? null;

        return $property !== null && $property->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE;
    }

    /**
     * Creates nodes of the parameters and return value of $method_id with $suffix, the nodes of its body analyzed for
     * a class inheriting it
     *
     * @template T
     * @param callable(): T $create
     * @return T
     */
    public static function withMethodSuffix(MethodIdentifier $method_id, ?string $suffix, callable $create): mixed
    {
        if ($suffix === null) {
            return $create();
        }

        $method_id_lc = strtolower((string) $method_id);
        $old = DataFlowNode::$method_suffixes[$method_id_lc] ?? null;
        DataFlowNode::$method_suffixes[$method_id_lc] = $suffix;

        try {
            return $create();
        } finally {
            if ($old === null) {
                unset(DataFlowNode::$method_suffixes[$method_id_lc]);
            } else {
                DataFlowNode::$method_suffixes[$method_id_lc] = $old;
            }
        }
    }

    /**
     * Creates nodes that don't belong to the body being analyzed, which may be one analyzed for a class inheriting it
     * or using its trait
     *
     * @template T
     * @param callable(): T $create
     * @return T
     */
    public static function outsideOfBodies(callable $create): mixed
    {
        $old_body_suffix = DataFlowNode::$body_suffix;
        $old_location_suffix = DataFlowNode::$location_suffix;
        $old_method_suffixes = DataFlowNode::$method_suffixes;
        DataFlowNode::$body_suffix = null;
        DataFlowNode::$location_suffix = '';
        DataFlowNode::$method_suffixes = [];

        try {
            return $create();
        } finally {
            DataFlowNode::$body_suffix = $old_body_suffix;
            DataFlowNode::$location_suffix = $old_location_suffix;
            DataFlowNode::$method_suffixes = $old_method_suffixes;
        }
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$bodies = [];
        self::$graph_id = null;
    }
}
