<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\Method;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\OutputStreamTaintAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_keys;
use function dirname;
use function in_array;
use function strstr;
use function strtolower;
use function substr;

/**
 * The builtin objects keep data given to their methods, and give it back through their methods: what flows into and
 * out of the object a method of a builtin class is called on is described by
 * dictionaries/InternalTaintObjectFlowMap.php, and follows the object as it would an array.
 *
 * @psalm-type ObjectFlow = array{
 *     in?: non-empty-array<int, non-empty-string>,
 *     out?: non-empty-string,
 *     key?: int,
 *     keeps?: true,
 * }
 * @internal
 */
final class NativeClassTaintAnalyzer
{
    /** @var ?array<lowercase-string, ObjectFlow> */
    private static ?array $object_flow_map = null;

    /** @var ?array<string, true> the names of the methods of the map */
    private static ?array $object_flow_methods = null;

    /**
     * @param list<PhpParser\Node\Arg> $args
     */
    public static function taint(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
        array $args,
        Union $return_type,
    ): Union {
        $graph = $statements_analyzer->getDataFlowGraphWithSuppressed();

        if (!$graph) {
            return $return_type;
        }

        OutputStreamTaintAnalyzer::taintMethodWrite($statements_analyzer, $stmt, (string) $method_id, $args);

        $flow = self::getObjectFlow($statements_analyzer->codebase, $method_id);

        if ($flow === null) {
            return $return_type;
        }

        $key_offset = $flow['key'] ?? null;

        // what a container gives back as it was put in is still after the start of a URL it was after
        $restored_taints = isset($flow['keeps']) ? 0 : TaintShadows::ALL;

        $arg_types = [];

        foreach ($args as $offset => $arg) {
            if ($arg_type = $statements_analyzer->node_data->getType($arg->value)) {
                $arg_types[$offset] = $arg_type;
            }
        }

        if (isset($flow['in'])) {
            self::taintObject(
                $statements_analyzer,
                $graph,
                $stmt,
                $context,
                $arg_types,
                $flow['in'],
                $key_offset,
                $restored_taints,
            );
        }

        $object_type = $statements_analyzer->node_data->getType($stmt->var);

        if (!isset($flow['out']) || !$object_type || !$object_type->parent_nodes) {
            return $return_type;
        }

        $output_node = DataFlowNode::getForAssignment(
            'call to ' . (string) $method_id,
            new CodeLocation($statements_analyzer, $stmt->name),
        );

        $graph->addNode($output_node);

        $output = self::addLiteralKey($flow['out'], $arg_types, $key_offset);

        foreach ($object_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $output_node, $output, 0, 0, 0, $restored_taints);
        }

        return $return_type->addParentNodes([$output_node->id => $output_node]);
    }

    /**
     * The builtin classes whose properties give back, and put, what their objects keep
     */
    private const CLASSES_WITH_PROPERTIES = [
        'dom\\htmlcollection',
        'dom\\namednodemap',
        'dom\\node',
        'dom\\nodelist',
        'dom\\tokenlist',
        'dom\\xpath',
        'domnamednodemap',
        'domnamespacenode',
        'domnode',
        'domnodelist',
        'domxpath',
        'xmlreader',
    ];

    /**
     * Gives what a property of a builtin object reads the taints of what the object keeps
     */
    public static function taintPropertyFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        ClassLikeStorage $class_storage,
        Union $type,
    ): Union {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        $object_nodes = $statements_analyzer->node_data->getType($stmt->var)->parent_nodes ?? [];

        if ($graph === null || $object_nodes === [] || !self::hasProperties($class_storage)) {
            return $type;
        }

        $fetch_node = DataFlowNode::getForAssignment(
            $class_storage->name . ' property',
            new CodeLocation($statements_analyzer, $stmt),
        );
        $graph->addNode($fetch_node);

        foreach ($object_nodes as $object_node) {
            $graph->addPath(
                $object_node,
                $fetch_node,
                '=',
                0,
                0,
                0,
                TaintShadows::ALL,
            );
        }

        return $type->addParentNodes([$fetch_node->id => $fetch_node]);
    }

    /**
     * Puts what a property of a builtin object is set to in the object
     */
    public static function taintPropertyAssignment(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        ClassLikeStorage $class_storage,
        Union $value_type,
        Context $context,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph === null || !self::hasProperties($class_storage)) {
            return;
        }

        self::taintObject(
            $statements_analyzer,
            $graph,
            $stmt,
            $context,
            [$value_type],
            ['='],
            null,
            TaintShadows::ALL,
        );
    }

    /**
     * Whether what the properties of the class' objects hold flows through each object (see taintPropertyFetch() and
     * taintPropertyAssignment()) instead of through one node shared by all the objects of the class
     *
     * @psalm-mutation-free
     */
    public static function hasProperties(ClassLikeStorage $class_storage): bool
    {
        return in_array(strtolower($class_storage->name), self::CLASSES_WITH_PROPERTIES, true)
            || array_any(
                self::CLASSES_WITH_PROPERTIES,
                static fn(string $class_name): bool => isset($class_storage->parent_classes[$class_name]),
            );
    }

    /**
     * The path along which what the object the method is called on keeps flows into what the method returns, from
     * the entry of dictionaries/InternalTaintObjectFlowMap.php for the method (see getObjectFlow()): null if the
     * method gives back none of it. When the method takes the key of the element it returns, a literal key among
     * the types of the arguments of the call restricts the path to that element.
     *
     * @param array<int, Union> $arg_types the types of the arguments of the call, by offset
     * @return ?non-empty-string
     */
    public static function getReturnPath(Codebase $codebase, MethodIdentifier $method_id, array $arg_types): ?string
    {
        $flow = self::getObjectFlow($codebase, $method_id);

        return isset($flow['out']) ? self::addLiteralKey($flow['out'], $arg_types, $flow['key'] ?? null) : null;
    }

    /**
     * Whether a class of dictionaries/InternalTaintObjectFlowMap.php has an entry for its method of this name
     *
     * @param lowercase-string $method_name
     */
    public static function isObjectFlowMethod(string $method_name): bool
    {
        if (self::$object_flow_methods === null) {
            self::$object_flow_methods = [];

            foreach (self::getObjectFlowMap() as $method_id => $_) {
                self::$object_flow_methods[substr((string) strstr($method_id, '::'), 2)] = true;
            }
        }

        return isset(self::$object_flow_methods[$method_name]);
    }

    /**
     * @return array<lowercase-string, ObjectFlow>
     */
    private static function getObjectFlowMap(): array
    {
        if (self::$object_flow_map === null) {
            /** @var array<lowercase-string, ObjectFlow> */
            self::$object_flow_map = require(dirname(__DIR__, 8) . '/dictionaries/InternalTaintObjectFlowMap.php');
        }

        return self::$object_flow_map;
    }

    /**
     * The entry of dictionaries/InternalTaintObjectFlowMap.php for the method, or for the method of the closest parent
     * class having one, unless the override called uses nothing of what that class keeps
     *
     * @return ?ObjectFlow
     */
    private static function getObjectFlow(Codebase $codebase, MethodIdentifier $method_id): ?array
    {
        $object_flow_map = self::getObjectFlowMap();

        $class_storage_provider = $codebase->classlike_storage_provider;

        $class_names = [strtolower($method_id->fq_class_name)];

        if ($class_storage_provider->has($method_id->fq_class_name)) {
            $class_names = [
                ...$class_names,
                ...array_keys($class_storage_provider->get($method_id->fq_class_name)->parent_classes),
            ];
        }

        foreach ($class_names as $class_name) {
            $flow = $object_flow_map[$class_name . '::' . $method_id->method_name] ?? null;

            if ($flow !== null) {
                return self::ignoresBuiltinParent($codebase, $method_id) ? null : $flow;
            }
        }

        return null;
    }

    /**
     * Whether the method is an override whose body, which is analyzed, never uses what the builtin class it extends
     * keeps: of the object, it only uses properties without hooks that user classes declare
     *
     * @psalm-capabilities read-props
     */
    private static function ignoresBuiltinParent(Codebase $codebase, MethodIdentifier $method_id): bool
    {
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null || !$codebase->methods->hasStorage($declaring_method_id)) {
            return false;
        }

        $method_storage = $codebase->methods->getStorage($declaring_method_id);

        // the object may be one of a subclass whose override uses it
        if ($method_storage->method_details?->only_this_properties_used === null
            || ($method_storage->flags & FunctionLikeStorage::OVERRIDDEN_DOWNSTREAM) !== 0
            || $method_storage->location === null
            || !$codebase->analyzer->canReportIssues($method_storage->location->file_path)
        ) {
            return false;
        }

        // a SimpleXMLElement reads its XML under the names of declared properties too
        if ($method_storage->method_details?->only_this_properties_used !== []
            && isset($codebase->classlike_storage_provider->get($method_id->fq_class_name)
                ->parent_classes['simplexmlelement'])
        ) {
            return false;
        }

        // the class whose private properties the body uses
        $body_class = ($codebase->methods->getAppearingMethodId($method_id) ?? $declaring_method_id)->fq_class_name;
        $class_storage = $codebase->classlike_storage_provider->get($body_class);

        return array_all(
            $method_storage->method_details?->only_this_properties_used,
            static function (string $property_name) use ($codebase, $class_storage): bool {
                $declaring_class = $class_storage->declaring_property_ids[$property_name] ?? null;

                if ($declaring_class === null) {
                    return false;
                }

                $declaring_storage = $codebase->classlike_storage_provider->get($declaring_class);
                $property_storage = $declaring_storage->properties[$property_name] ?? null;

                return ($declaring_storage->flags & ClassLikeStorage::USER_DEFINED) !== 0
                    && ($declaring_storage->flags & ClassLikeStorage::STUBBED) === 0
                    && $property_storage !== null
                    && $property_storage->details?->hook_get === null
                    && $property_storage->details?->hook_set === null;
            },
        );
    }

    /**
     * A value put at or taken from a literal offset (the argument at $key_offset) is only that offset's, as with an
     * array
     *
     * @param non-empty-string $path_type
     * @param array<int, Union> $arg_types
     * @return non-empty-string
     * @psalm-pure
     */
    private static function addLiteralKey(string $path_type, array $arg_types, ?int $key_offset): string
    {
        $key_type = $key_offset !== null ? $arg_types[$key_offset] ?? null : null;

        if ($key_type === null) {
            return $path_type;
        }

        if ($key_type->isSingleStringLiteral()) {
            return $path_type . '-\'' . $key_type->getSingleStringLiteral()->value . '\'';
        }

        if ($key_type->isSingleIntLiteral()) {
            return $path_type . '-\'' . $key_type->getSingleIntLiteral()->value . '\'';
        }

        return $path_type;
    }

    /**
     * What the arguments put into the object flows into the variable or the property holding it
     *
     * @param array<int, Union> $arg_types
     * @param array<int, string> $inputs
     */
    private static function taintObject(
        StatementsAnalyzer $statements_analyzer,
        DataFlowGraph $graph,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        array $arg_types,
        array $inputs,
        ?int $key_offset,
        int $restored_taints,
    ): void {
        $object_id = ExpressionIdentifier::getExtendedVarId($stmt->var, null, $statements_analyzer);

        $object_node = DataFlowNode::getForAssignment(
            $object_id ?? 'object',
            new CodeLocation($statements_analyzer, $stmt->var),
        );

        $has_input = false;

        foreach ($inputs as $offset => $path_type) {
            if ($path_type === 'arrayvalue-assignment') {
                $path_type = self::addLiteralKey($path_type, $arg_types, $key_offset);
            }

            foreach (($arg_types[$offset] ?? null)->parent_nodes ?? [] as $parent_node) {
                $graph->addPath($parent_node, $object_node, $path_type, 0, 0, 0, $restored_taints);
                $has_input = true;
            }
        }

        if (!$has_input) {
            return;
        }

        $graph->addNode($object_node);

        $object_type = $object_id !== null && isset($context->vars_in_scope[$object_id])
            ? $context->vars_in_scope[$object_id]
            : $statements_analyzer->node_data->getType($stmt->var);

        $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        // the object still writes where it did
        if ($object_type && $taint_flow_graph && $taint_flow_graph->isOutputStream($object_type)) {
            $taint_flow_graph->addOutputStream($object_node);
        }

        foreach ($object_type->parent_nodes ?? [] as $parent_node) {
            $graph->addPath($parent_node, $object_node, '=');
        }

        self::assignObject($statements_analyzer, $graph, $stmt->var, $object_id, $context, $object_node);
    }

    /**
     * Makes the variable or the property holding the object keep what flows into $object_node (a statement that
     * prepares another query). A variable forgets what the object kept, but the node of a property holds all that is
     * put in it.
     */
    public static function replaceObject(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $object_expr,
        Context $context,
        DataFlowNode $object_node,
    ): void {
        $graph = $statements_analyzer->getDataFlowGraphWithSuppressed();

        if (!$graph) {
            return;
        }

        // no taint goes through: it tells the variable use graph that the call uses the variable
        foreach ($statements_analyzer->node_data->getType($object_expr)->parent_nodes ?? [] as $parent_node) {
            $graph->addPath($parent_node, $object_node, '=', 0, TaintKind::ALL);
        }

        self::assignObject(
            $statements_analyzer,
            $graph,
            $object_expr,
            ExpressionIdentifier::getExtendedVarId($object_expr, null, $statements_analyzer),
            $context,
            $object_node,
        );
    }

    private static function assignObject(
        StatementsAnalyzer $statements_analyzer,
        DataFlowGraph $graph,
        PhpParser\Node\Expr $object_expr,
        ?string $object_id,
        Context $context,
        DataFlowNode $object_node,
    ): void {
        if ($object_id !== null && isset($context->vars_in_scope[$object_id])) {
            $context->vars_in_scope[$object_id] = $context->vars_in_scope[$object_id]->setParentNodes(
                [$object_node->id => $object_node],
            );
        }

        $property_ids = self::getPropertyIds($statements_analyzer, $object_expr, $context);

        foreach ($property_ids as $property_id => $class_storage) {
            InstancePropertyAssignmentAnalyzer::taintUnspecializedProperty(
                $statements_analyzer,
                $graph,
                $object_expr,
                $property_id,
                $class_storage,
                Type::getMixed()->setParentNodes([$object_node->id => $object_node]),
                $context,
                $object_id,
            );
        }
    }

    /**
     * The properties the object is held in, when it is a property: the property node takes what is put into it
     *
     * @return array<string, ClassLikeStorage>
     */
    private static function getPropertyIds(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $object_expr,
        Context $context,
    ): array {
        $codebase = $statements_analyzer->codebase;

        if (!$object_expr instanceof PhpParser\Node\Expr\PropertyFetch
            && !$object_expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            return [];
        }

        if (!$object_expr->name instanceof PhpParser\Node\Identifier) {
            return [];
        }

        $class_names = [];

        if ($object_expr instanceof PhpParser\Node\Expr\PropertyFetch) {
            $object_type = $statements_analyzer->node_data->getType($object_expr->var);

            foreach ($object_type ? $object_type->getAtomicTypes() : [] as $atomic_type) {
                if ($atomic_type instanceof TNamedObject) {
                    $class_names[] = $atomic_type->value;
                }
            }
        } elseif ($object_expr->class instanceof PhpParser\Node\Name) {
            $class_names[] = in_array($object_expr->class->toLowerString(), ['self', 'static'], true)
                ? $context->self
                : ClassLikeAnalyzer::getFQCLNFromNameObject($object_expr->class, $statements_analyzer->getAliases());
        }

        $property_ids = [];

        foreach ($class_names as $class_name) {
            if ($class_name === null || !$codebase->classOrInterfaceExists($class_name)) {
                continue;
            }

            $class_storage = $codebase->classlike_storage_provider->get($class_name);

            // the objects held by a specialized instance are tracked through the variables holding it
            if (($class_storage->flags & ClassLikeStorage::SPECIALIZE_INSTANCE) === 0) {
                $property_ids[$class_storage->name . '::$' . $object_expr->name->name] = $class_storage;
            }
        }

        return $property_ids;
    }
}
