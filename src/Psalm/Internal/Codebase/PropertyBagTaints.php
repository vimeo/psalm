<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function in_array;

/**
 * The properties of objects holding them in an array property under their names (models of ORMs, property bags):
 * with `@psalm-taint-property-bag $properties` on the class, `$this->properties['title']` in its methods and those of
 * its subclasses is `$this->title`, and `$this->properties['title'] = $value` sets `$this->title`, through the nodes
 * ReceiverPropertyTaints uses, so that they meet `$object->title`, `@property` tags and the receiver flows of
 * `@psalm-flow` (`$this->$name`, `$this->{key}`).
 *
 * Only an element under a literal key is a property there: what is fetched or assigned under another key, and the
 * whole array, stay the array property's. The flows of `@psalm-flow` naming the property bag
 * (`$this->properties[$name]`) are those of its properties too (see ReceiverPropertyTaints).
 *
 * @internal
 */
final class PropertyBagTaints
{
    /**
     * Makes $stmt_type, fetched from $var under $offset_type, get the property the key names, when $var is the property
     * bag of `$this`
     */
    public static function taintFetch(
        StatementsAnalyzer $statements_analyzer,
        Expr $var,
        Union $offset_type,
        Union &$stmt_type,
        ?Context $context,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        $name = $offset_type->isSingleStringLiteral() ? $offset_type->getSingleStringLiteral()->value : null;
        if ($graph === null
            || $context === null
            || $name === null
            || !self::isPropertyBagOfThis($statements_analyzer->getCodebase(), $var, $context)
        ) {
            return;
        }

        $fetch_node = DataFlowNode::getForAssignment(
            '$this->' . $name . ' in property bag',
            new CodeLocation($statements_analyzer->getSource(), $var),
        );

        ReceiverPropertyTaints::addReadOfThis(
            $statements_analyzer->getCodebase(),
            $graph,
            (string) $context->self,
            $name,
            $fetch_node,
            $context,
        );

        $stmt_type = $stmt_type->addParentNodes([$fetch_node->id => $fetch_node]);
    }

    /**
     * Sets the property the first key of $stmt names to $value_type, under the keys after it, when the array assigned
     * to is the property bag of `$this`
     */
    public static function taintAssignment(
        StatementsAnalyzer $statements_analyzer,
        ArrayDimFetch $stmt,
        Union $value_type,
        Context $context,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        if ($graph === null || $value_type->parent_nodes === []) {
            return;
        }

        // the keys under which the value goes into the property, the innermost first
        $inner_dims = [];
        $property_fetch = $stmt;
        while ($property_fetch->var instanceof ArrayDimFetch) {
            $inner_dims[] = $property_fetch->dim;
            $property_fetch = $property_fetch->var;
        }

        $name_type = $property_fetch->dim ? $statements_analyzer->node_data->getType($property_fetch->dim) : null;
        if (!$name_type
            || !$name_type->isSingleStringLiteral()
            || !self::isPropertyBagOfThis($statements_analyzer->getCodebase(), $property_fetch->var, $context)
        ) {
            return;
        }

        $location = new CodeLocation($statements_analyzer->getSource(), $stmt);
        $name = $name_type->getSingleStringLiteral()->value;

        $value_nodes = $value_type->parent_nodes;
        foreach ($inner_dims as $offset => $dim) {
            $dim_type = $dim !== null ? $statements_analyzer->node_data->getType($dim) : null;
            $key = null;
            if ($dim_type !== null && $dim_type->isSingleStringLiteral()) {
                $key = $dim_type->getSingleStringLiteral()->value;
            } elseif ($dim_type !== null && $dim_type->isSingleIntLiteral()) {
                $key = (string) $dim_type->getSingleIntLiteral()->value;
            }

            $element_node = DataFlowNode::getForAssignment(
                '$this->' . $name . ' in property bag element ' . $offset,
                $location,
            );
            $graph->addNode($element_node);

            foreach ($value_nodes as $value_node) {
                $graph->addPath(
                    $value_node,
                    $element_node,
                    'arrayvalue-assignment' . ($key === null ? '' : '-\'' . $key . '\''),
                );
            }

            $value_nodes = [$element_node->id => $element_node];
        }

        $write_node = DataFlowNode::getForAssignment('$this->' . $name . ' in property bag', $location);
        foreach ($value_nodes as $value_node) {
            $graph->addPath($value_node, $write_node, '=');
        }

        ReceiverPropertyTaints::addWriteOfThis(
            $statements_analyzer->getCodebase(),
            $graph,
            (string) $context->self,
            $name,
            $write_node,
            $context,
            $location,
        );
    }

    /**
     * Makes $type, fetched as `$this->properties` in a method of a class whose property bag that is, also get the
     * properties the bag holds, under their names: a write the method declares sets them there (see
     * withoutDeclaredWrite()), not the array property
     */
    public static function taintBagFetch(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Union &$type,
        ?Context $context,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        if ($graph === null
            || $context === null
            || !self::isPropertyBagOfThis($statements_analyzer->getCodebase(), $stmt, $context)
        ) {
            return;
        }

        $read_node = DataFlowNode::getForAssignment(
            '$this properties in property bag',
            new CodeLocation($statements_analyzer->getSource(), $stmt),
        );
        ReceiverPropertyTaints::addKeyedBagReadOfThis(
            $statements_analyzer->getCodebase(),
            $graph,
            (string) $context->self,
            $read_node,
            $context,
        );

        $type = $type->addParentNodes([$read_node->id => $read_node]);
    }

    /**
     * $value_type without its taints when `$this->properties[$name] = $value` sets what the method whose body is
     * analyzed declares it sets, `($value) -> $this->$name` or `($value) -> $this->properties[$name]`, with both parameters
     * unchanged: each call of the method sets the property the name it is given names, and here the name would be any.
     * A key or a value that isn't the parameter, or a write the method doesn't declare, keeps its flows.
     */
    public static function withoutDeclaredWrite(
        StatementsAnalyzer $statements_analyzer,
        ArrayDimFetch $stmt,
        ?Expr $assign_value,
        Union $value_type,
        Context $context,
    ): Union {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        if ($graph === null
            || $value_type->parent_nodes === []
            || $assign_value === null
            || $stmt->dim === null
            || !self::isPropertyBagOfThis($statements_analyzer->getCodebase(), $stmt->var, $context)
        ) {
            return $value_type;
        }

        $name = ReceiverPropertyTaints::getUnchangedParamOffset($statements_analyzer, $stmt->dim, $context);
        $value = ReceiverPropertyTaints::getUnchangedParamOffset($statements_analyzer, $assign_value, $context);
        $flows = ReceiverPropertyTaints::getEnclosingFlows($statements_analyzer, null);
        if ($name === null || $value === null || $flows === null) {
            return $value_type;
        }

        $bag = self::getBagName($stmt->var);
        $is_declared = false;
        foreach ($flows->taint_property_writes as $write) {
            $is_declared = $is_declared
                || ($write['name'] === $name
                    && $write['path_type'] === 'arg'
                    && in_array($value, $write['params'], true));
        }

        foreach ($flows->taint_named_property_writes as $write) {
            $is_declared = $is_declared
                || ($write['property'] === $bag
                    && $write['element'] === $name
                    && $write['path_type'] === 'arg'
                    && in_array($value, $write['params'], true));
        }

        return $is_declared
            ? self::withoutTaints($graph, $value_type, new CodeLocation($statements_analyzer->getSource(), $stmt))
            : $value_type;
    }

    /**
     * $stmt_type without its taints when `$this->properties[$name]` is what the method whose body is analyzed returns,
     * and it declares it returns that, `$this->$name -> return` or `$this->properties[$name] -> return`, with the
     * parameter unchanged (see withoutDeclaredWrite())
     */
    public static function withoutDeclaredRead(
        StatementsAnalyzer $statements_analyzer,
        ArrayDimFetch $stmt,
        Union $stmt_type,
        Context $context,
    ): Union {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        if ($graph === null
            || $stmt_type->parent_nodes === []
            || $context->returned_expr !== $stmt
            || $stmt->dim === null
            || !self::isPropertyBagOfThis($statements_analyzer->getCodebase(), $stmt->var, $context)
        ) {
            return $stmt_type;
        }

        $name = ReceiverPropertyTaints::getUnchangedParamOffset($statements_analyzer, $stmt->dim, $context);
        $flows = ReceiverPropertyTaints::getEnclosingFlows($statements_analyzer, null);
        if ($name === null || $flows === null) {
            return $stmt_type;
        }

        $bag = self::getBagName($stmt->var);
        $is_declared = false;
        foreach ($flows->taint_property_reads as $read) {
            $is_declared = $is_declared || ($read['name'] === $name && $read['path_type'] === 'arg');
        }

        foreach ($flows->taint_named_property_reads as $read) {
            $is_declared = $is_declared
                || ($read['property'] === $bag && $read['element'] === $name && $read['path_type'] === 'arg');
        }

        return $is_declared
            ? self::withoutTaints($graph, $stmt_type, new CodeLocation($statements_analyzer->getSource(), $stmt))
            : $stmt_type;
    }

    /**
     * $type, its nodes reaching it through a node removing every taint: still used, but tainting nothing
     *
     * @psalm-capabilities read-props|write-props
     */
    private static function withoutTaints(TaintFlowGraph $graph, Union $type, CodeLocation $location): Union
    {
        $node = DataFlowNode::getForAssignment('property set or got by the declared flow', $location);
        $graph->addNode($node);
        foreach ($type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $node, '=', 0, TaintKind::ALL);
        }

        return $type->setParentNodes([$node->id => $node]);
    }

    /**
     * @psalm-mutation-free
     */
    private static function getBagName(Expr $var): ?string
    {
        return $var instanceof PropertyFetch && $var->name instanceof Identifier ? $var->name->name : null;
    }

    /**
     * Whether $var is `$this->properties` in a method of a class whose property bag is `$properties`
     *
     * @psalm-capabilities read-props
     */
    private static function isPropertyBagOfThis(Codebase $codebase, Expr $var, Context $context): bool
    {
        if (!$var instanceof PropertyFetch
            || !$var->var instanceof Variable
            || $var->var->name !== 'this'
            || !$var->name instanceof Identifier
            || $context->self === null
            || !isset($context->vars_in_scope['$this'])
            || !$codebase->classlike_storage_provider->has($context->self)
        ) {
            return false;
        }

        return $codebase->classlike_storage_provider->get($context->self)->taint_property_bag === $var->name->name;
    }
}
