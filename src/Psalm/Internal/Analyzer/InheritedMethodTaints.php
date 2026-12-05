<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use InvalidArgumentException;
use PhpParser;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\RecordedOperation;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function implode;
use function is_array;
use function is_string;
use function spl_object_id;
use function strtolower;

/**
 * The taints of an inherited method run on an object of a class inheriting it: its body is analyzed again for that
 * class, with nodes of its own, so that what the method sets on the properties of the object, and what it returns
 * of them, is that class's, rather than shared by every class inheriting it.
 *
 * A body that only uses `$this` for members that each class takes from the class declaring the method is the same for
 * these classes but for their names: the body analyzed for a first class is recorded, and copied for the others once
 * the body analyzed for a second class turned out to be its copy (see copyBody()).
 *
 * @psalm-type UsedMembers = array{methods: list<lowercase-string>, properties: list<string>}
 * @psalm-type BodyTemplate = array{
 *     class: string,
 *     operations: list<RecordedOperation>,
 *     calls: list<array{MethodIdentifier, bool}>,
 *     members: UsedMembers,
 *     ancestry: string,
 *     verified: bool,
 * }
 * @internal
 */
final class InheritedMethodTaints
{
    /** The class of the object a call of an inherited method (parent::, self::, A::) runs on, set on its arguments */
    public const BODY_CLASS_ATTRIBUTE = 'inheritedMethodBodyClass';

    /** The magic methods a use of `$this` can go to */
    private const MAGIC_METHODS = ['__call', '__get', '__set', '__isset', '__unset'];

    /** @var array<string, string|null> class (lowercase) and declaring method id => suffix of its nodes, if any */
    private static array $bodies = [];

    /**
     * Declaring method id (lowercase) => the body recorded for a class to copy for the others, false if it can't be
     *
     * @var array<lowercase-string, BodyTemplate|false>
     */
    private static array $templates = [];

    /**
     * The class (lowercase) the body being recorded is analyzed for, and the bodies of inherited methods it uses for
     * that class, with whether it has them (see getBodySuffix())
     *
     * @var array{class: lowercase-string, calls: list<array{MethodIdentifier, bool}>}|null
     */
    private static ?array $recorded_calls = null;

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
        $suffix = self::findBodySuffix($statements_analyzer, $class, $declaring_method_id);

        if (self::$recorded_calls !== null && strtolower($class) === self::$recorded_calls['class']) {
            self::$recorded_calls['calls'][] = [$declaring_method_id, $suffix !== null];
        }

        return $suffix;
    }

    private static function findBodySuffix(
        StatementsAnalyzer $statements_analyzer,
        string $class,
        MethodIdentifier $declaring_method_id,
    ): ?string {
        $codebase = $statements_analyzer->getCodebase();

        if ($codebase->taint_flow_graph === null
            || strtolower($class) === $declaring_method_id->fq_class_name
            || !$codebase->classlike_storage_provider->has($class)
            || !$codebase->classlike_storage_provider->has($declaring_method_id->fq_class_name)
        ) {
            return null;
        }

        if (self::$graph_id !== spl_object_id($codebase->taint_flow_graph)) {
            self::$graph_id = spl_object_id($codebase->taint_flow_graph);
            self::$bodies = [];
            self::$templates = [];
        }

        $class_storage = $codebase->classlike_storage_provider->get($class);
        $key = strtolower($class_storage->name) . ' ' . (string) $declaring_method_id;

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

        $method_id_lc = strtolower((string) $declaring_method_id);
        // a plugin may handle what the analysis finds, or give the types it uses, differently for each class
        $template = $codebase->config->eventDispatcher->hasPluginHandlers()
            ? false
            : self::$templates[$method_id_lc] ?? null;

        if (is_array($template)
            && $template['verified']
            && self::copyBody(
                $statements_analyzer,
                $class_storage,
                $declaring_class_storage,
                $method_storage,
                $template,
            )
        ) {
            return $suffix;
        }

        $record = $template === null
            || (is_array($template)
                && !$template['verified']
                && $template['ancestry'] === self::getAncestry($class_storage)
                && self::usesMembersOf($codebase, $class_storage, $declaring_class_storage, $template['members']));

        $class = $class_storage->name;
        $declaring_class = $declaring_class_storage->name;
        $recording = null;

        ProjectAnalyzer::getInstance()->analyzeInFileOfClassLike(
            $declaring_class,
            $statements_analyzer->getRootFilePath(),
            $statements_analyzer->getRootFileName(),
            static function (FileAnalyzer $file_analyzer) use (
                $class,
                $declaring_class,
                $declaring_method_id,
                $suffix,
                $record,
                &$recording,
            ): void {
                $recording = self::analyzeBody(
                    $file_analyzer,
                    $class,
                    $declaring_class,
                    $declaring_method_id,
                    $suffix,
                    $record,
                );
            },
        );

        if ($recording !== null) {
            self::keepRecording($codebase, $method_id_lc, $class_storage, $declaring_class_storage, $recording);
        }

        return $suffix;
    }

    /**
     * Analyzes the body for $class, recording what it adds to the graph if $record
     *
     * @return array{
     *     operations: list<RecordedOperation>|null,
     *     calls: list<array{MethodIdentifier, bool}>,
     *     members: UsedMembers|null,
     * }|null
     */
    private static function analyzeBody(
        FileAnalyzer $file_analyzer,
        string $class,
        string $declaring_class,
        MethodIdentifier $declaring_method_id,
        string $suffix,
        bool $record,
    ): ?array {
        $class_analyzer = $file_analyzer->getClassAnalyzer(strtolower($declaring_class));
        $graph = $file_analyzer->getCodebase()->taint_flow_graph;

        if ($class_analyzer === null || $graph === null) {
            return null;
        }

        $members = null;

        if ($record) {
            $stmt = $class_analyzer->getMethodStmt($declaring_method_id->method_name);
            $members = $stmt !== null
                ? self::getUsedMembers($file_analyzer->getCodebase(), $declaring_class, $stmt)
                : null;
        }

        // the body of the declaring class, run on an object of $class
        $context = new Context($declaring_class);
        $context->vars_in_scope['$this'] = new Union([new TNamedObject($class)]);
        // not the scope of an analysis collecting initializations, which may be skipped (see FunctionLikeAnalyzer)
        $context->vars_in_scope['$__inherited_body_for'] = new Union([new TNamedObject($class)]);

        $old_body_suffix = DataFlowNode::$body_suffix;
        $method_id_lc = strtolower((string) $declaring_method_id);
        $old_method_suffix = DataFlowNode::$method_suffixes[$method_id_lc] ?? null;

        DataFlowNode::$body_suffix = $suffix;
        DataFlowNode::$method_suffixes[$method_id_lc] = $suffix;
        IssueBuffer::startRecording();

        // the body of another method analyzed meanwhile isn't part of the one recorded
        $interrupted_operations = $graph->startRecording($members !== null);
        $interrupted_calls = self::$recorded_calls;
        self::$recorded_calls = $members !== null ? ['class' => strtolower($class), 'calls' => []] : null;

        try {
            $class_analyzer->analyzeMethodForInheritingClass($declaring_method_id->method_name, $context);
        } finally {
            $operations = $graph->stopRecording($interrupted_operations);
            $calls = self::$recorded_calls['calls'] ?? [];
            self::$recorded_calls = $interrupted_calls;

            IssueBuffer::clearRecordingLevel();
            IssueBuffer::stopRecording();
            DataFlowNode::$body_suffix = $old_body_suffix;

            if ($old_method_suffix === null) {
                unset(DataFlowNode::$method_suffixes[$method_id_lc]);
            } else {
                DataFlowNode::$method_suffixes[$method_id_lc] = $old_method_suffix;
            }
        }

        return $record ? ['operations' => $operations, 'calls' => $calls, 'members' => $members] : null;
    }

    /**
     * Keeps the body recorded for a class as the one to copy for the others, or, if one is kept, whether it is the
     * copy of that one
     *
     * @param array{
     *     operations: list<RecordedOperation>|null,
     *     calls: list<array{MethodIdentifier, bool}>,
     *     members: UsedMembers|null,
     * } $recording
     * @param lowercase-string $method_id_lc
     */
    private static function keepRecording(
        Codebase $codebase,
        string $method_id_lc,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $declaring_class_storage,
        array $recording,
    ): void {
        $members = $recording['members'];
        $operations = $recording['operations'];

        if ($members === null || $operations === null) {
            self::$templates[$method_id_lc] = false;

            return;
        }

        $template = self::$templates[$method_id_lc] ?? null;

        if ($template === false) {
            return;
        }

        $class = $class_storage->name;
        $operations = self::getOperationsOf($operations, $class);

        if ($template === null) {
            // the ids of the nodes are lowercase or not: a class whose name is would rename them all in one case
            if (strtolower($class) !== $class
                && self::usesMembersOf($codebase, $class_storage, $declaring_class_storage, $members)
            ) {
                self::$templates[$method_id_lc] = [
                    'class' => $class,
                    'operations' => $operations,
                    'calls' => $recording['calls'],
                    'members' => $members,
                    'ancestry' => self::getAncestry($class_storage),
                    'verified' => false,
                ];
            }

            return;
        }

        $copy = self::renameOperations($template['operations'], $template['class'], $class);

        if ($template['ancestry'] === self::getAncestry($class_storage)
            && self::getFingerprints($copy) === self::getFingerprints($operations)
            && self::getCallIds($template['calls']) === self::getCallIds($recording['calls'])
        ) {
            $template['verified'] = true;
            self::$templates[$method_id_lc] = $template;
        } else {
            self::$templates[$method_id_lc] = false;
        }
    }

    /**
     * Copies for $class_storage the body recorded for another class, if $class_storage uses the same members
     *
     * @param BodyTemplate $template
     */
    private static function copyBody(
        StatementsAnalyzer $statements_analyzer,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $declaring_class_storage,
        MethodStorage $method_storage,
        array $template,
    ): bool {
        $codebase = $statements_analyzer->getCodebase();
        $graph = $codebase->taint_flow_graph;

        if ($graph === null
            || $template['ancestry'] !== self::getAncestry($class_storage)
            || !self::usesMembersOf($codebase, $class_storage, $declaring_class_storage, $template['members'])
        ) {
            return false;
        }

        // the bodies the copy goes to, which aren't part of a body recorded meanwhile
        $recorded_calls = self::$recorded_calls;
        self::$recorded_calls = null;

        try {
            foreach ($template['calls'] as [$method_id, $has_body]) {
                if ((self::getBodySuffix($statements_analyzer, $class_storage->name, $method_id) !== null)
                    !== $has_body
                ) {
                    return false;
                }
            }
        } finally {
            self::$recorded_calls = $recorded_calls;
        }

        $location = $method_storage->stmt_location;
        $perf_start = Perf\Collector::$enabled && $location !== null ? Perf\Collector::functionStart() : null;

        $graph->replay(self::renameOperations($template['operations'], $template['class'], $class_storage->name));

        if ($perf_start !== null && $location !== null) {
            Perf\Collector::functionCopyEnd(
                $location->file_path,
                $location->file_name,
                $location->raw_line_number,
                $declaring_class_storage->name . '::' . (string) $method_storage->cased_name,
                $perf_start,
            );
        }

        return true;
    }

    /**
     * The classes $class_storage extends, and whether it is final: what the body sets on a property of `$this` and
     * reads of it also goes through the classes between $class_storage and the class declaring the property
     *
     * @psalm-capabilities read-props
     */
    private static function getAncestry(ClassLikeStorage $class_storage): string
    {
        return ($class_storage->final ? 'final ' : '') . implode(' ', array_keys($class_storage->parent_classes));
    }

    /**
     * Whether `$this` in the body, an object of $class_storage, has the members the body uses of it from the class
     * declaring it, and no class extending it: then the body only differs by the name of the class
     *
     * @param UsedMembers $members
     */
    private static function usesMembersOf(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $declaring_class_storage,
        array $members,
    ): bool {
        if ($class_storage->dependent_classlikes !== []
            || ($class_storage->template_types ?? []) !== []
            || $class_storage->template_extended_params != $declaring_class_storage->template_extended_params
        ) {
            return false;
        }

        foreach ($members['methods'] as $method_name) {
            $method_id = new MethodIdentifier($class_storage->name, $method_name);
            $declared_method_id = new MethodIdentifier($declaring_class_storage->name, $method_name);

            if (isset($class_storage->pseudo_methods[$method_name])
                || isset($declaring_class_storage->pseudo_methods[$method_name])
                || (string) $codebase->methods->getDeclaringMethodId($method_id)
                    !== (string) $codebase->methods->getDeclaringMethodId($declared_method_id)
                || (string) $codebase->methods->getAppearingMethodId($method_id)
                    !== (string) $codebase->methods->getAppearingMethodId($declared_method_id)
            ) {
                return false;
            }
        }

        foreach ($members['properties'] as $property_name) {
            $property_id = $class_storage->name . '::$' . $property_name;
            $declared_property_id = $declaring_class_storage->name . '::$' . $property_name;

            if (isset($class_storage->pseudo_property_get_types['$' . $property_name])
                || isset($class_storage->pseudo_property_set_types['$' . $property_name])
                || isset($declaring_class_storage->pseudo_property_get_types['$' . $property_name])
                || isset($declaring_class_storage->pseudo_property_set_types['$' . $property_name])
            ) {
                return false;
            }

            foreach ([true, false] as $read_mode) {
                if (strtolower((string) $codebase->properties->getDeclaringClassForProperty($property_id, $read_mode))
                    !== strtolower(
                        (string) $codebase->properties->getDeclaringClassForProperty($declared_property_id, $read_mode),
                    )
                    || strtolower(
                        (string) $codebase->properties->getAppearingClassForProperty($property_id, $read_mode),
                    ) !== strtolower(
                        (string) $codebase->properties->getAppearingClassForProperty($declared_property_id, $read_mode),
                    )
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The methods and properties of `$this` the body of a method of $declaring_class may use, or null if the body may
     * depend on the class of `$this` otherwise: `static`, `$this` given or returned, an include, or a method or a
     * property of type `static`
     *
     * @return UsedMembers|null
     */
    private static function getUsedMembers(
        Codebase $codebase,
        string $declaring_class,
        PhpParser\Node\Stmt\ClassMethod $stmt,
    ): ?array {
        $methods = [];
        $properties = [];

        foreach ($stmt->stmts ?? [] as $body_stmt) {
            if (!self::collectUsedMembers($body_stmt, $methods, $properties)) {
                return null;
            }
        }

        foreach (self::MAGIC_METHODS as $method_name) {
            $methods[$method_name] = true;
        }

        foreach ($methods as $method_name => $_) {
            $declaring_method_id = $codebase->methods->getDeclaringMethodId(
                new MethodIdentifier($declaring_class, $method_name),
            );

            if ($declaring_method_id === null) {
                continue;
            }

            $method_storage = $codebase->methods->getStorage($declaring_method_id);

            if ($method_storage->return_type?->hasStaticObject()
                || $method_storage->signature_return_type?->hasStaticObject()
            ) {
                return null;
            }
        }

        foreach ($properties as $property_name => $_) {
            $property_id = $declaring_class . '::$' . $property_name;

            if (!$codebase->properties->hasStorage($property_id)) {
                continue;
            }

            $property_storage = $codebase->properties->getStorage($property_id);

            if ($property_storage->type?->hasStaticObject()
                || $property_storage->signature_type?->hasStaticObject()
            ) {
                return null;
            }
        }

        return ['methods' => array_keys($methods), 'properties' => array_map('strval', array_keys($properties))];
    }

    /**
     * @param array<lowercase-string, true> $methods
     * @param array<string, true> $properties
     */
    private static function collectUsedMembers(PhpParser\Node $node, array &$methods, array &$properties): bool
    {
        if ($node instanceof Variable) {
            return is_string($node->name) && $node->name !== 'this';
        }

        if ($node instanceof Name) {
            return $node->toLowerString() !== 'static';
        }

        // an included file may use $this too
        if ($node instanceof ClassLike || $node instanceof Include_) {
            return false;
        }

        if ($node instanceof FuncCall
            && $node->name instanceof Name
            && ($node->name->getLast() === 'get_called_class'
                || ($node->name->getLast() === 'get_class' && $node->args === []))
        ) {
            return false;
        }

        $skipped = null;

        if ($node instanceof MethodCall
            || $node instanceof NullsafeMethodCall
            || $node instanceof PropertyFetch
            || $node instanceof NullsafePropertyFetch
        ) {
            $name = $node->name;

            if (!$name instanceof Identifier) {
                return false;
            }

            if ($node instanceof MethodCall || $node instanceof NullsafeMethodCall) {
                $methods[$name->toLowerString()] = true;
            } else {
                $properties[$name->name] = true;
            }

            if ($node->var instanceof Variable && $node->var->name === 'this') {
                $skipped = 'var';
            }
        } elseif ($node instanceof StaticCall) {
            if (!$node->name instanceof Identifier) {
                return false;
            }

            $methods[strtolower($node->name->name)] = true;
        }

        foreach ($node->getSubNodeNames() as $name) {
            if ($name === $skipped) {
                continue;
            }

            /** @var array<PhpParser\Node|null>|PhpParser\Node|scalar|null $sub_nodes */
            $sub_nodes = $node->$name;

            foreach (is_array($sub_nodes) ? $sub_nodes : [$sub_nodes] as $child) {
                if ($child instanceof PhpParser\Node && !self::collectUsedMembers($child, $methods, $properties)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The operations of a body analyzed for $class that are that class's
     *
     * @param list<RecordedOperation> $operations
     * @return list<RecordedOperation>
     * @psalm-pure
     */
    private static function getOperationsOf(array $operations, string $class): array
    {
        return array_values(array_filter(
            $operations,
            static fn(RecordedOperation $operation): bool => $operation->mentionsClass($class),
        ));
    }

    /**
     * @param list<RecordedOperation> $operations
     * @return list<RecordedOperation>
     * @psalm-pure
     */
    private static function renameOperations(array $operations, string $from_class, string $to_class): array
    {
        return array_map(
            static fn(RecordedOperation $operation): RecordedOperation
                => $operation->withRenamedClass($from_class, $to_class),
            $operations,
        );
    }

    /**
     * @param list<RecordedOperation> $operations
     * @return list<string>
     * @psalm-pure
     */
    private static function getFingerprints(array $operations): array
    {
        return array_map(
            static fn(RecordedOperation $operation): string => $operation->getFingerprint(),
            $operations,
        );
    }

    /**
     * @param list<array{MethodIdentifier, bool}> $calls
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private static function getCallIds(array $calls): array
    {
        return array_map(
            static fn(array $call): string => (string) $call[0] . ($call[1] ? '' : ' without body'),
            $calls,
        );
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
            || !$stmt->name instanceof Identifier
            || !self::isPrivateIn($codebase, $context->self, $stmt->name->name)
        ) {
            return $property_id;
        }

        return $codebase->classlike_storage_provider->get($context->self)->name . '::$' . $stmt->name->name;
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
}
