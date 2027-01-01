<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use InvalidArgumentException;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Codebase\Properties;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_any;
use function array_key_exists;
use function array_keys;
use function preg_match_all;
use function spl_object_id;
use function strtolower;
use function substr;

/**
 * The taints of an inherited method run on an object of a class inheriting it: its body is analyzed again for that
 * class, with nodes of its own, so that what the method sets on the properties of the object, and what it returns
 * of them, is that class's, rather than shared by every class inheriting it.
 *
 * Few bodies are on the way from a source to a sink. The others are left to the analysis of the class declaring them,
 * whose nodes they share (see TaintFlowGraph::addSharedBody()): once the graph has all the files, only those on the
 * way are analyzed again (see analyzeBodiesOnFlows()).
 *
 * @internal
 */
final class InheritedMethodTaints
{
    /** The class of the object a call of an inherited method (parent::, self::, A::) runs on, set on its arguments */
    public const BODY_CLASS_ATTRIBUTE = 'inheritedMethodBodyClass';

    /** Stands for all the classes only running from the command line, which share the nodes of the body of a trait */
    public const CLI_ONLY_CLASSES = '@psalm-cli-only';

    /** @var array<string, string|null> class (lowercase) and declaring method id => suffix of its nodes, if any */
    private static array $bodies = [];

    /** @var array<string, bool> same keys as $bodies => see tellsMoreOfMethod() */
    private static array $tells_more = [];

    /** @var array<string, list<string>> declaring method id => the members its body names on its object */
    private static array $named_members = [];

    /**
     * Once the files are analyzed (see analyzeBodiesOnFlows()), the methods a flow goes through the body of: lowercase
     * id => true
     *
     * @var array<string, true>|null
     */
    private static ?array $methods_on_flows = null;

    /**
     * Likewise, the properties and methods of each class a flow goes through: lowercase class => lowercase name, with
     * its $ for a property => true
     *
     * @var array<string, array<string, true>>
     */
    private static array $members_on_flows = [];

    /** @var array<string, bool> same keys as $bodies => see namesMemberOnFlows() */
    private static array $names_member_on_flows = [];

    /** The graph the bodies analyzed are in */
    private static ?int $graph_id = null;

    /**
     * The suffix of the nodes of the body of $declaring_method_id analyzed for objects of $class, if it is
     * (analyzing it now if needed, or leaving it to analyzeBodiesOnFlows()), or null: calls go to the method itself.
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
            self::clearCache();
            self::$graph_id = spl_object_id($codebase->taint_flow_graph);
        }

        $class_storage = $codebase->classlike_storage_provider->get($class);
        $method_id_lc = strtolower((string) $declaring_method_id);
        $key = strtolower($class_storage->name) . ' ' . $method_id_lc;

        if (array_key_exists($key, self::$bodies)) {
            return self::$bodies[$key];
        }

        self::$bodies[$key] = null;

        try {
            $method_storage = $codebase->methods->getStorage($declaring_method_id);
        } catch (InvalidArgumentException) {
            return null;
        }

        $declaring_class_storage = $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name);

        // the taints of an object of a class specialized per instance already travel with the object
        if ($method_storage->is_static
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
        ) {
            return null;
        }

        $suffix = ' for ' . $class_storage->name;
        self::$bodies[$key] = $suffix;

        if (!(self::$methods_on_flows !== null
                && (isset(self::$methods_on_flows[$method_id_lc])
                    || self::namesMemberOnFlows($codebase, $class_storage, $declaring_method_id)))
            && $codebase->analyzer->canReportIssues($method_storage->location->file_path)
            && !self::tellsMoreOfMethod($codebase, $class_storage, $declaring_method_id)
        ) {
            $codebase->taint_flow_graph->addSharedBody($method_id_lc, $class_storage->name);

            return $suffix;
        }

        self::analyzeBodyFor(
            $class_storage->name,
            $declaring_class_storage->name,
            $declaring_method_id,
            $suffix,
            $statements_analyzer->getRootFilePath(),
            $statements_analyzer->getRootFileName(),
        );

        return $suffix;
    }

    /**
     * Once the graph has the flows of all the files, analyzes the bodies left to the class declaring them that are on
     * the way from a source to a sink (see getBodySuffix()), and links the others to the nodes they share
     */
    public static function analyzeBodiesOnFlows(Codebase $codebase, TaintFlowGraph $graph): void
    {
        $shared_bodies = $graph->getSharedBodies();

        if ($shared_bodies === []) {
            return;
        }

        [
            self::$methods_on_flows,
            $classes_on_flows,
            self::$members_on_flows,
        ] = $graph->findSharedBodiesOnFlows($codebase);
        self::$bodies = [];
        self::$names_member_on_flows = [];
        self::$graph_id = spl_object_id($graph);
        $outer_paths = $graph->startOtherState();

        try {
            foreach ($shared_bodies as $method_id => $classes) {
                $declaring_method_id = MethodIdentifier::wrap($method_id);

                foreach ($classes as $class => $_) {
                    $key = strtolower($class) . ' ' . $method_id;

                    if (isset(self::$bodies[$key])
                        || (!isset($classes_on_flows[$method_id][$class])
                            && !self::namesMemberOnFlows(
                                $codebase,
                                $codebase->classlike_storage_provider->get($class),
                                $declaring_method_id,
                            ))
                    ) {
                        continue;
                    }

                    $suffix = ' for ' . $class;
                    self::$bodies[$key] = $suffix;
                    $file_path = $codebase->methods->getStorage($declaring_method_id)->location?->file_path ?? '';

                    self::analyzeBodyFor(
                        $class,
                        $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name)->name,
                        $declaring_method_id,
                        $suffix,
                        $file_path,
                        $codebase->config->shortenFileName($file_path),
                    );
                }
            }
        } finally {
            self::$methods_on_flows = null;
            $graph->endAnalysis($outer_paths);
        }

        $graph->linkSharedBodies();
    }

    /**
     * Whether the body of $method_id names on its object a property or an override of $class a flow goes through (see
     * $members_on_flows), or a method $class inherits too whose body does
     */
    private static function namesMemberOnFlows(
        Codebase $codebase,
        ClassLikeStorage $class,
        MethodIdentifier $method_id,
    ): bool {
        $class_name = strtolower($class->name);
        $members = self::$members_on_flows[$class_name] ?? [];

        if ($members === []) {
            return false;
        }

        $key = $class_name . ' ' . strtolower((string) $method_id);

        if (isset(self::$names_member_on_flows[$key])) {
            return self::$names_member_on_flows[$key];
        }

        self::$names_member_on_flows[$key] = false;

        foreach (self::getNamedMembers($codebase, $method_id) as $name) {
            $name = strtolower($name);
            $called_method_id = $class->declaring_method_ids[$name] ?? null;

            if (isset($members['$' . $name])
                || ($called_method_id !== null
                    && (strtolower($called_method_id->fq_class_name) === $class_name
                        ? isset($members[$name])
                        : self::namesMemberOnFlows($codebase, $class, $called_method_id)))
            ) {
                return self::$names_member_on_flows[$key] = true;
            }
        }

        return false;
    }

    /**
     * Analyzes the body of $declaring_method_id for objects of $class, which doesn't share the nodes of the class
     * declaring it anymore
     */
    private static function analyzeBodyFor(
        string $class,
        string $declaring_class,
        MethodIdentifier $declaring_method_id,
        string $suffix,
        string $root_file_path,
        string $root_file_name,
    ): void {
        $project_analyzer = ProjectAnalyzer::getInstance();
        $project_analyzer->getCodebase()->taint_flow_graph?->removeSharedBody(
            strtolower((string) $declaring_method_id),
            $class,
        );

        $project_analyzer->analyzeInFileOfClassLike(
            $declaring_class,
            $root_file_path,
            $root_file_name,
            static function (FileAnalyzer $file_analyzer) use (
                $class,
                $declaring_class,
                $declaring_method_id,
                $suffix,
            ): void {
                self::analyzeBody($file_analyzer, $class, $declaring_class, $declaring_method_id, $suffix);
            },
        );
    }

    /**
     * Whether analyzing the body of $method_id as one of $class may find flows that analyzing it in the class
     * declaring it doesn't: $class has a member that class doesn't have, gives a type to what it leaves unknown, the
     * strings a method returns included, or binds its templates.
     */
    private static function tellsMoreOfMethod(
        Codebase $codebase,
        ClassLikeStorage $class,
        MethodIdentifier $method_id,
    ): bool {
        $key = strtolower($class->name) . ' ' . (string) $method_id;

        if (isset(self::$tells_more[$key])) {
            return self::$tells_more[$key];
        }

        self::$tells_more[$key] = false;
        $declaring_class = $codebase->classlike_storage_provider->get($method_id->fq_class_name);

        return self::$tells_more[$key] = self::bindsTemplatesOf($class, $declaring_class)
            || array_any(
                self::getNamedMembers($codebase, $method_id),
                static fn(string $name): bool => self::tellsMoreOfProperty($codebase, $class, $declaring_class, $name)
                    || self::tellsMoreOfCall($codebase, $class, $declaring_class, strtolower($name)),
            );
    }

    /**
     * @psalm-mutation-free
     */
    private static function bindsTemplatesOf(ClassLikeStorage $class, ClassLikeStorage $declaring_class): bool
    {
        return $declaring_class->template_types !== null && array_any(
            $class->template_extended_params[$declaring_class->name] ?? [],
            static fn(Union $type): bool => !self::isUnknown($type) && !$type->hasTemplate(),
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function tellsMoreOfProperty(
        Codebase $codebase,
        ClassLikeStorage $class,
        ClassLikeStorage $declaring_class,
        string $name,
    ): bool {
        $property_class = $class->declaring_property_ids[$name] ?? null;
        $known_class = $declaring_class->declaring_property_ids[$name] ?? null;

        if ($property_class === null || $known_class === null) {
            return $known_class === null
                && !isset($declaring_class->pseudo_property_get_types['$' . $name])
                && ($property_class !== null || isset($class->pseudo_property_get_types['$' . $name]));
        }

        if ($property_class === $known_class) {
            return false;
        }

        $storages = $codebase->classlike_storage_provider;
        $type = $storages->get($property_class)->properties[$name]->type ?? null;
        $known_type = $storages->get($known_class)->properties[$name]->type ?? null;

        return isset($class->property_taint_sources[$name])
            || ($type !== null && $type->getId() !== $known_type?->getId());
    }

    /**
     * @param lowercase-string $name
     */
    private static function tellsMoreOfCall(
        Codebase $codebase,
        ClassLikeStorage $class,
        ClassLikeStorage $declaring_class,
        string $name,
    ): bool {
        $method_id = $class->declaring_method_ids[$name] ?? null;
        $known_method_id = $declaring_class->declaring_method_ids[$name] ?? null;

        if ($method_id === null) {
            return false;
        }

        if ($known_method_id === null) {
            return !isset($declaring_class->pseudo_methods[$name]);
        }

        if ((string) $method_id === (string) $known_method_id) {
            return $method_id->fq_class_name !== $class->name
                && self::tellsMoreOfMethod($codebase, $class, $method_id);
        }

        $type = $codebase->methods->getStorage($method_id)->return_type;
        $known_type = $codebase->methods->getStorage($known_method_id)->return_type;

        return (self::isUnknown($known_type) && !self::isUnknown($type))
            // the body may call the method it names: $this->{$this->getName()}()
            || ($type !== null && $type->allStringLiterals() && $known_type?->allStringLiterals() !== true);
    }

    /**
     * @psalm-pure
     */
    private static function isUnknown(?Union $type): bool
    {
        return $type === null || $type->isMixed() || $type->getId() === 'object';
    }

    /**
     * @return list<string>
     */
    private static function getNamedMembers(Codebase $codebase, MethodIdentifier $method_id): array
    {
        $id = (string) $method_id;

        if (isset(self::$named_members[$id])) {
            return self::$named_members[$id];
        }

        $location = $codebase->methods->getStorage($method_id)->stmt_location;

        if ($location === null) {
            return self::$named_members[$id] = [];
        }

        $code = substr(
            $codebase->file_provider->getContents($location->file_path),
            $location->raw_file_start,
            $location->raw_file_end - $location->raw_file_start + 1,
        );
        preg_match_all('/(?:\$this\s*\??->|\b(?:static|self)\s*::)\s*(\w+)|\$this\b(?!\s*\??->)/i', $code, $matches);
        $names = [];

        foreach ($matches[1] ?? [] as $name) {
            // the object itself may be called, or cast to a string
            foreach ($name === '' ? ['__toString', '__invoke'] : [$name, '__get', '__call'] as $member) {
                $names[$member] = true;
            }
        }

        return self::$named_members[$id] = array_keys($names);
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

        DataFlowNode::$body_suffix = $suffix;
        DataFlowNode::$location_suffix = $suffix;
        DataFlowNode::$method_suffixes[$method_id_lc] = $suffix;
        $edits_before = IssueBuffer::startDiscardedRecording();
        $code_use_graph = $file_analyzer->getCodebase()->code_use_graph;
        $code_use_graph->enterReplayedCode();

        try {
            $class_analyzer->analyzeMethodForInheritingClass($declaring_method_id->method_name, $context);
        } finally {
            $code_use_graph->leaveReplayedCode();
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
     * @param string $class a class name or CLI_ONLY_CLASSES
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
        self::$tells_more = [];
        self::$named_members = [];
        self::$members_on_flows = [];
        self::$names_member_on_flows = [];
        self::$graph_id = null;
    }
}
