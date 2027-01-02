<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Assignment;

use PhpParser;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\PropertyItem;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\NativeClassTaintAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\MethodCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\PropertyAccessAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\VariableOrigins;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\PropertyTypeMismatchReporter;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\Codebase\DynamicPropertyTaints;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\Codebase\Properties;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\PropertyWrites;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Issue\DynamicPropertyAssignment;
use Psalm\Issue\ImpurePropertyAssignment;
use Psalm\Issue\InaccessibleProperty;
use Psalm\Issue\InvalidPropertyAssignment;
use Psalm\Issue\LoopInvalidation;
use Psalm\Issue\MixedAssignment;
use Psalm\Issue\MixedPropertyAssignment;
use Psalm\Issue\NoInterfaceProperties;
use Psalm\Issue\NullPropertyAssignment;
use Psalm\Issue\PossiblyInvalidPropertyAssignment;
use Psalm\Issue\PossiblyNullPropertyAssignment;
use Psalm\Issue\PropertyTypeCoercion;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\Expr\VirtualPipeValue;
use Psalm\Node\Scalar\VirtualString;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualIdentifier;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_map;
use function array_merge;
use function array_pop;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function is_string;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class InstancePropertyAssignmentAnalyzer
{
    /**
     * @param   bool                        $direct_assignment whether the variable is assigned explicitly
     * @param   bool                        $modifies_value written through a reference, as an array element or
     *                                                      from its current value
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        string $prop_name,
        ?PhpParser\Node\Expr $assignment_value,
        Union $assignment_value_type,
        Context $context,
        bool $direct_assignment = true,
        bool $modifies_value = false,
        bool $object_analyzed = false,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $stmt->setAttribute(self::STORED_VALUE_TYPE, null);

        $assigned_properties = self::analyzeRegularAssignment(
            $statements_analyzer,
            $stmt,
            $assignment_value,
            $context,
            $direct_assignment,
            $codebase,
            $assignment_value_type,
            $prop_name,
            $var_id,
            $modifies_value || self::isOperationOnItsTarget($stmt, $assignment_value),
            object_analyzed: $object_analyzed,
        );

        $assigned_var_id = $stmt->getAttribute(self::CLONE_WITH) === true
            ? null
            : ExpressionIdentifier::getExtendedVarId($stmt, $context->self, $statements_analyzer);

        if ($assigned_var_id !== null) {
            $context->forgetNarrowedShapeProperty($assigned_var_id);
            $context->forgetPropertiesAliasedBy($assigned_var_id);

            // before the shape of the object changes: it tells which objects may be the same
            self::addAssignedTypeToPossibleAliases(
                $statements_analyzer,
                $context,
                $assigned_var_id,
                $assignment_value,
                $context->vars_in_scope[$assigned_var_id] ?? $assignment_value_type,
                $direct_assignment,
            );

            // an object shape of the object records the property as written
            $lhs_var_id = ExpressionIdentifier::getExtendedVarId($stmt->var, $context->self, $statements_analyzer);

            if ($lhs_var_id !== null && isset($context->vars_in_scope[$lhs_var_id])) {
                $assigned_type = $context->vars_in_scope[$assigned_var_id] ?? $assignment_value_type;
                $context->vars_in_scope[$lhs_var_id] = self::addPropertyToStdClassShape(
                    CallAnalyzer::replacePropertyInCreationShape(
                        $codebase,
                        $context->vars_in_scope[$lhs_var_id],
                        $prop_name,
                        $assigned_type,
                    ),
                    $prop_name,
                    $assigned_type,
                );
                CallAnalyzer::updateEnclosingCreationShapes($codebase, $context, $lhs_var_id);
            }
        }

        self::checkAssignmentToNamedProperty(
            $statements_analyzer,
            $stmt,
            $assignment_value,
            $assignment_value_type,
            $context,
            $assigned_properties,
            $var_id,
        );
    }

    /**
     * Whether `$a->p .= ...` or `$a->p++` assigns the value: they are analysed as an assignment of an operation on that
     * same fetch
     *
     * @psalm-capabilities read-props
     */
    private static function isOperationOnItsTarget(PropertyFetch $stmt, ?Expr $assignment_value): bool
    {
        return $assignment_value instanceof PhpParser\Node\Expr\BinaryOp
            && !$assignment_value instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            && $assignment_value->left === $stmt;
    }

    private static function analyzeDefault(
        StatementsAnalyzer $statements_analyzer,
        PropertyItem $stmt,
        Expr $default,
        Union $default_type,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $prop_name = $stmt->name->name;

        if (!$context->self) {
            return;
        }

        $property_id = $context->self . '::$' . $prop_name;

        $class_property_type = null;

        try {
            $class_property_type = $codebase->properties->getPropertyType(
                $property_id,
                true,
                $statements_analyzer,
                $context,
            );
        } catch (UnexpectedValueException) {
            // do nothing
        }

        // the default is a value of an untyped property, which the scanner could only infer without other classes
        $source = $statements_analyzer->getSource();
        if (!$class_property_type && $source instanceof ClassAnalyzer) {
            $source->inferred_property_types[$prop_name] = Type::combineUnionTypes(
                $default_type,
                $source->inferred_property_types[$prop_name] ?? null,
            );
        }

        if ($class_property_type) {
            $class_storage = $codebase->classlike_storage_provider->get($context->self);

            $class_property_type = self::getExpandedPropertyType(
                $codebase,
                $context->self,
                $prop_name,
                $class_storage,
            );
        }

        $var_id = '$this->' . $prop_name;

        // a subclass may give the template a subclass of the class whose name the default is, which the default
        // isn't the class-string of
        if ($class_property_type
            && array_any(
                $class_property_type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TTemplateParamClass,
            )
            && array_all(
                $class_property_type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TTemplateParamClass
                    || $atomic instanceof TNull,
            )
            && array_all(
                $default_type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TLiteralClassString
                    && self::isWithinATemplateBound($codebase, $atomic, $class_property_type),
            )
        ) {
            IssueBuffer::maybeAdd(
                new PropertyTypeCoercion(
                    $var_id . ' expects \'' . $class_property_type->getId() . '\','
                        . ' parent type \'' . $default_type->getId() . '\' provided',
                    new CodeLocation($statements_analyzer, $default),
                    $property_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return;
        }

        self::checkAssignmentToNamedProperty(
            $statements_analyzer,
            $stmt,
            $default,
            $default_type,
            $context,
            [new AssignedProperty($class_property_type ?? Type::getMixed(), $property_id, $default_type)],
            $var_id,
        );
    }

    /**
     * @param list<AssignedProperty> $assigned_properties
     * @param non-falsy-string|null $var_id
     */
    private static function checkAssignmentToNamedProperty(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch|PropertyItem $stmt,
        ?Expr $assignment_value,
        Union $assignment_value_type,
        Context $context,
        array $assigned_properties,
        ?string $var_id,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if (!$assigned_properties || $assignment_value_type->hasMixed()) {
            return;
        }

        if ($codebase->store_node_types
            && !$context->collect_initializations
            && count($assigned_properties) === 1
        ) {
            $codebase->analyzer->addNodeType(
                $statements_analyzer->getFilePath(),
                $stmt->name,
                $assigned_properties[0]->property_type->getId(),
            );
        }

        self::checkAssignedProperties(
            $statements_analyzer,
            $stmt,
            $assignment_value,
            $assignment_value_type,
            $context,
            $assigned_properties,
            $var_id,
        );
    }

    /**
     * Checks an assignment under a name that can be one of several (`$object->$name = ...`, with `$name` of a type
     * like `'a'|'b'` or `int`) against each property of those names. $stmt->var is already analysed. The flows are
     * those of a property of any name (DynamicPropertyTaints), and no property is narrowed to the value.
     *
     * The name and the value often come from the same item (`foreach ($values as $name => $value)`), which the types
     * don't tell: the value is checked against what any of those properties takes.
     *
     * @param non-empty-list<array{string, Union}> $prop_names the names, with the type `__set()` would get each as
     */
    public static function analyzeUnderPossibleNames(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        array $prop_names,
        ?PhpParser\Node\Expr $assignment_value,
        Union $assignment_value_type,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $modifies_value = self::isOperationOnItsTarget($stmt, $assignment_value);

        $assigned_properties = [];

        foreach ($prop_names as [$prop_name, $name_arg_type]) {
            $var_id = null;

            $assigned_properties = [
                ...$assigned_properties,
                ...self::analyzeRegularAssignment(
                    $statements_analyzer,
                    $stmt,
                    $assignment_value,
                    $context,
                    true,
                    $codebase,
                    $assignment_value_type,
                    $prop_name,
                    $var_id,
                    $modifies_value,
                    new VirtualPipeValue($name_arg_type, $stmt->name->getAttributes()),
                ),
            ];
        }

        if ($assigned_properties === []) {
            return;
        }

        $name_for_message = null;

        if (count($prop_names) > 1) {
            $name_for_message = NullsafeAnalyzer::getDisplayName(
                ExpressionIdentifier::getExtendedVarId($stmt, $context->self, $statements_analyzer),
                $statements_analyzer->getFilePath(),
            )
                ?? implode('|', array_unique(array_map(
                    static fn(AssignedProperty $property): string => $property->id,
                    $assigned_properties,
                )));

            $property_type = null;

            foreach ($assigned_properties as $assigned_property) {
                $property_type = Type::combineUnionTypes(
                    $property_type,
                    $assigned_property->property_type,
                    $codebase,
                );
            }

            $assigned_properties = [
                new AssignedProperty($property_type, $assigned_properties[0]->id, $assignment_value_type),
            ];
        }

        self::checkAssignedProperties(
            $statements_analyzer,
            $stmt,
            $assignment_value,
            $assignment_value_type,
            $context,
            $assigned_properties,
            null,
            $name_for_message,
        );
    }

    /**
     * The names a property fetch whose name isn't an identifier can have, with the type `__set()` gets each as: a
     * name of int type is that of no declared property, and is given as `{int}`. Empty if the name can be any string.
     *
     * @return list<array{string, Union}>
     */
    public static function getPossiblePropertyNames(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
    ): array {
        if ($stmt->name instanceof PhpParser\Node\Identifier
            || !($name_type = $statements_analyzer->node_data->getType($stmt->name))
        ) {
            return [];
        }

        $names = [];

        foreach ($name_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralString) {
                $name = $atomic_type->value;
                $names[$name] = [$name, Type::getString($name)];
            } elseif ($atomic_type instanceof TLiteralInt) {
                $name = (string)$atomic_type->value;
                $names[$name] = [$name, Type::getString($name)];
            } elseif ($atomic_type instanceof TInt) {
                $name = '{' . $atomic_type->getId() . '}';
                $names[$name] = [$name, Type::getNumericString()];
            } else {
                return [];
            }
        }

        return count($names) > self::MAX_POSSIBLE_PROPERTY_NAMES ? [] : array_values($names);
    }

    private const MAX_POSSIBLE_PROPERTY_NAMES = 8;

    /**
     * Records in the initialization pass of a constructor that a write to `$this->{$name}` may have initialized any of
     * the properties `$name` can name
     */
    public static function markPossiblyInitialized(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Context $context,
    ): void {
        if (!$context->collect_initializations
            || $stmt->name instanceof PhpParser\Node\Identifier
            || !$stmt->var instanceof PhpParser\Node\Expr\Variable
            || $stmt->var->name !== 'this'
        ) {
            return;
        }

        $name_type = $statements_analyzer->node_data->getType($stmt->name) ?? Type::getMixed();

        foreach ($name_type->getAtomicTypes() as $atomic_type) {
            // an int names no declared property
            if ($atomic_type instanceof TInt) {
                continue;
            }

            $name = $atomic_type instanceof TLiteralString ? $atomic_type->value : '';
            $context->vars_possibly_in_scope['$this->{' . $name . '}'] = true;
            $context->vars_possibly_in_scope['$this->{' . $name . '}@' . $context->self] = true;
        }
    }

    /**
     * @param bool $is_private a private property is only written by the code of its class, the one that reads it
     * @psalm-capabilities read-props
     */
    public static function isPossiblyInitialized(Context $context, string $prop_name, bool $is_private): bool
    {
        $writer = $is_private ? '@' . $context->self : '';

        return isset($context->vars_possibly_in_scope['$this->{}' . $writer])
            || isset($context->vars_possibly_in_scope['$this->{' . $prop_name . '}' . $writer]);
    }

    /**
     * Reports `$object->$name = ...` if `$name` can be any string: the value isn't checked against the type of the
     * property
     */
    public static function checkAssignmentUnderUnknownName(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
    ): void {
        if ($stmt->name instanceof PhpParser\Node\Identifier) {
            return;
        }

        $object_type = $statements_analyzer->node_data->getType($stmt->var);
        $name_type = $statements_analyzer->node_data->getType($stmt->name);

        if ($object_type === null
            || ($name_type !== null && array_all(
                $name_type->getAtomicTypes(),
                static fn(Atomic $type): bool => $type instanceof TLiteralString || $type instanceof TInt,
            ))
        ) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $object_atomic_types = $object_type->getAtomicTypes();

        while ($object_atomic_types) {
            $object_atomic_type = array_pop($object_atomic_types);

            if ($object_atomic_type instanceof TTemplateParam) {
                $object_atomic_types = [...$object_atomic_types, ...$object_atomic_type->as->getAtomicTypes()];
            } elseif ($object_atomic_type instanceof TNamedObject
                && !self::takesAnyPropertyName($codebase, $object_atomic_type->value)
            ) {
                // no class in the message: a trait is reported once, not for each class that uses it
                IssueBuffer::maybeAdd(
                    new DynamicPropertyAssignment(
                        'The name of the assigned property can be any string, so the value cannot be checked',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                return;
            }
        }
    }

    /**
     * Whether an object of the class is made to be written under any name, or the class is unknown
     */
    private static function takesAnyPropertyName(Codebase $codebase, string $class_name): bool
    {
        return !$codebase->classOrInterfaceOrEnumExists($class_name)
            || $codebase->classlikes->isUniversalObjectCrate($class_name)
            || ExpressionAnalyzer::isMock($class_name)
            || $codebase->methodExists(new MethodIdentifier($class_name, '__set'))
            || $codebase->classlike_storage_provider->get($class_name)
                ->hasAttributeIncludingParents('AllowDynamicProperties', $codebase);
    }

    /**
     * @param non-empty-list<AssignedProperty> $assigned_properties
     * @param non-falsy-string|null $var_id
     */
    public static function checkAssignedProperties(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch|PropertyItem|PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        ?PhpParser\Node\Expr $assignment_value,
        Union $assignment_value_type,
        Context $context,
        array $assigned_properties,
        ?string $var_id,
        ?string $name_for_message = null,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if ($assignment_value_type->hasMixed()) {
            return;
        }

        $mismatch_reporters = [];

        $has_valid_assignment_value_type = false;

        $assignment_location = new CodeLocation(
            $statements_analyzer,
            $assignment_value ?? $stmt,
            $context->include_location,
        );

        $matching_results = [];
        $replacement_type = null;
        $can_narrow_property = true;
        $stored_value_type = null;
        $is_converted = false;

        foreach ($assigned_properties as $assigned_property) {
            if ($assigned_property->through_set_hook || $assigned_property->read_through_get_hook) {
                $can_narrow_property = false;
            }

            // an assignment that a set hook or `__set()` receives evaluates to the value given
            $stored_type = $assigned_property->through_set_hook
                ? $assigned_property->assignment_type
                : self::getStoredType(
                    $codebase,
                    $assigned_property->assignment_type,
                    $assigned_property->native_type,
                );
            $is_converted = $is_converted || $stored_type !== $assigned_property->assignment_type;
            $stored_value_type = Type::combineUnionTypes($stored_value_type, $stored_type, $codebase);
        }

        if ($is_converted) {
            $stmt->setAttribute(self::STORED_VALUE_TYPE, $stored_value_type);
        }

        foreach ($assigned_properties as $assigned_property) {
            $class_property_type = $assigned_property->property_type;
            $assignment_type = $assigned_property->assignment_type;

            if ($class_property_type->hasMixed()) {
                $has_valid_assignment_value_type = true;

                continue;
            }

            $union_comparison_results = new TypeComparisonResult();

            $type_match_found = UnionTypeComparator::isContainedBy(
                $codebase,
                $assignment_type,
                $class_property_type,
                true,
                true,
                $union_comparison_results,
            );

            if ($type_match_found && $union_comparison_results->replacement_union_type) {
                if ($var_id && $can_narrow_property) {
                    $replacement_type = Type::combineUnionTypes(
                        $replacement_type,
                        self::getStoredType(
                            $codebase,
                            $union_comparison_results->replacement_union_type,
                            $assigned_property->native_type,
                        ),
                        $codebase,
                    );
                    $context->vars_in_scope[$var_id] = $replacement_type->setProperties([
                        'initialized_class' => ($context->vars_in_scope[$var_id] ?? null)?->initialized_class,
                    ]);
                }
            }

            if ($type_match_found) {
                $matching_results[] = $union_comparison_results;
            }

            if ($type_match_found
                && ($union_comparison_results->type_variable_lower_bounds
                    || $union_comparison_results->type_variable_upper_bounds)
            ) {
                $statements_analyzer->type_variable_tracker->addPropertyAssignmentBounds(
                    $union_comparison_results,
                    $assigned_property->id,
                    $assignment_location,
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            $not_callable_here = CallableTypeComparator::getNonStaticMethodsNotCallableInScope(
                $statements_analyzer,
                $assignment_type,
                $class_property_type,
                $context,
                $stmt instanceof PropertyItem,
            );

            if ($not_callable_here !== []) {
                $type_match_found = false;
            }

            $mismatch_reporter = new PropertyTypeMismatchReporter(
                $statements_analyzer,
                $assignment_type,
                $class_property_type,
                $assignment_location,
                $var_id ?? $name_for_message ?? $assigned_property->id,
                $assigned_property->id,
                // clone() writes the properties itself, and what is internal to PHP converts scalars in any file
                $context->strict_types && $stmt->getAttribute(self::CLONE_WITH) !== true,
                true,
                can_fit: count($not_callable_here) < count($assignment_type->getAtomicTypes()),
            );

            if (!$mismatch_reporter->reportComparison($type_match_found, $union_comparison_results)) {
                if ($mismatch_reporter->canFit()) {
                    $has_valid_assignment_value_type = true;
                }

                $mismatch_reporters[] = $mismatch_reporter;

                continue;
            }

            $has_valid_assignment_value_type = true;

            if ($type_match_found) {
                $mismatch_reporter->reportNullAndFalse();
            }
        }

        $common_result = new TypeComparisonResult();
        $common_result->addCommonEmptyConstructionTypes($matching_results);
        self::bindObjectsBuiltEmpty($codebase, $context, $common_result);

        // the value may fit the property of another of the classes the object can be of
        foreach ($mismatch_reporters as $mismatch_reporter) {
            $mismatch_reporter->reportMismatch($has_valid_assignment_value_type);
        }
    }

    /**
     * Once in a `Bag<string>` property, an object built empty (`new Bag()`) is a `Bag<string>` for every variable it
     * is in
     */
    private static function bindObjectsBuiltEmpty(
        Codebase $codebase,
        Context $context,
        TypeComparisonResult $comparison_result,
    ): void {
        if ($comparison_result->empty_construction_types === []) {
            return;
        }

        foreach ($context->vars_in_scope as $var_id => $type) {
            $atomic_types = [];
            $changed = false;

            foreach ($type->getAtomicTypes() as $atomic_type) {
                if ($atomic_type instanceof TGenericObject) {
                    $type_params = $atomic_type->type_params;

                    foreach ($type_params as $i => $type_param) {
                        $variable = $type_param->isSingleAtomic() ? $type_param->getSingleAtomic() : null;

                        if ($variable instanceof TTypeVariable) {
                            $type_params[$i] = $comparison_result->empty_construction_types[$variable->name]
                                ?? $type_param;
                        }
                    }

                    if ($type_params !== $atomic_type->type_params) {
                        $atomic_type = $atomic_type->setTypeParams($type_params);
                        $changed = true;
                    }
                }

                $atomic_types[] = $atomic_type;
            }

            if ($changed) {
                $context->vars_in_scope[$var_id] = $type->setTypes(
                    TypeCombiner::combine($atomic_types, $codebase)->getAtomicTypes(),
                );

                if ($context->inside_conditional && !isset($context->assigned_var_ids[$var_id])) {
                    $context->assigned_var_ids[$var_id] = 0;
                }
            }
        }
    }

    /**
     * Set on an assigned property fetch whose write trackPropertyImpurity() charged, so
     * AssignmentAnalyzer doesn't charge it again
     */
    public const WRITE_CHARGED = 'psalm-property-write-charged';

    /** The type of the value an assignment to a property evaluates to, where PHP converts what was assigned */
    public const STORED_VALUE_TYPE = 'psalm-property-stored-value-type';

    /**
     * Set on the property fetch that stands for an item of `clone($object, [...])`, which writes a property of a copy
     * no variable holds yet
     */
    public const CLONE_WITH = 'psalm-clone-with';

    /**
     * Whether the class a class-string names is within the bound of one of the templates whose class-strings the
     * type has: outside of them, it is no class-string of the template at all
     */
    private static function isWithinATemplateBound(
        Codebase $codebase,
        TLiteralClassString $class_string,
        Union $template_class_strings,
    ): bool {
        foreach ($template_class_strings->getAtomicTypes() as $template_class_string) {
            if (!$template_class_string instanceof TTemplateParamClass) {
                continue;
            }

            $bounds = $template_class_string->getBoundNamedObjects();

            if ($bounds === null) {
                return true;
            }

            foreach ($bounds as $bound) {
                if (strtolower($bound->value) === strtolower($class_string->value)) {
                    // a final bound (or an enum) has no subclass: the template can only be the bound itself
                    if ($codebase->classlike_storage_provider->has($bound->value)
                        && $codebase->classlike_storage_provider->get($bound->value)->final
                    ) {
                        continue;
                    }

                    return true;
                }

                if ($codebase->classOrInterfaceExists($class_string->value)
                    && $codebase->classExtendsOrImplements($class_string->value, $bound->value)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Another object may be the one whose property is assigned (`$other` may be `$this`): its property holds what it
     * held or the assigned value, and nothing is known any more of what is under it when the property itself is
     * assigned
     *
     * @param bool $assigns_property false when only an item of the property is written: ArrayAssignmentAnalyzer
     *                               forgets the items
     */
    public static function addAssignedTypeToPossibleAliases(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $assigned_var_id,
        ?PhpParser\Node\Expr $assignment_value,
        Union $assigned_type,
        bool $assigns_property,
    ): void {
        $alias_ids = self::getPossibleAliases($statements_analyzer, $context, $assigned_var_id);

        if ($alias_ids === []) {
            return;
        }

        $codebase = $statements_analyzer->codebase;

        // `$b->p = $a->p` leaves `$a->p` as it is, even when both are the same object
        $value_id = $assignment_value === null
            ? null
            : ExpressionIdentifier::getExtendedVarId($assignment_value, $context->self, $statements_analyzer);

        foreach ($alias_ids as $alias_id => $object_id) {
            if ($alias_id === $value_id) {
                continue;
            }

            $declared_type = self::getDeclaredTypeOfPossibleAlias(
                $codebase,
                $context->vars_in_scope[$object_id] ?? null,
                substr($alias_id, strlen($object_id) + 2),
            );
            $added_type = $declared_type === null || $assigned_type->hasMixed()
                ? $assigned_type
                : self::getTypesPossiblyIn($codebase, $assigned_type, $declared_type);

            // the assignment would have failed on that object: it is another one
            if ($added_type === null) {
                continue;
            }

            $existing_type = $context->vars_in_scope[$alias_id] ?? null;

            if ($assigns_property) {
                $context->removeDescendents(
                    $alias_id,
                    $existing_type ?? $added_type,
                    $added_type,
                    $statements_analyzer,
                );
            } else {
                $context->removeVarFromConflictingClauses($alias_id);
            }

            if ($existing_type !== null) {
                self::addTypeToPossibleAlias(
                    $codebase,
                    $context,
                    $alias_id,
                    $existing_type,
                    $added_type,
                    $declared_type,
                );

                // the object shape of the other object records what the property may now hold
                if (isset($context->vars_in_scope[$object_id])) {
                    $context->vars_in_scope[$object_id] = CallAnalyzer::replacePropertyInCreationShape(
                        $codebase,
                        $context->vars_in_scope[$object_id],
                        substr($alias_id, strlen($object_id) + 2),
                        $context->vars_in_scope[$alias_id] ?? null,
                    );
                    CallAnalyzer::updateEnclosingCreationShapes($codebase, $context, $object_id);
                }
            }
        }
    }

    /**
     * @param string $alias_id a property, or an item of one, that held $existing_type and may now hold $added_type
     */
    public static function addTypeToPossibleAlias(
        Codebase $codebase,
        Context $context,
        string $alias_id,
        Union $existing_type,
        Union $added_type,
        ?Union $declared_type,
    ): void {
        $new_type = Type::combineUnionTypes($existing_type, $added_type, $codebase);
        $context->possibly_assigned_var_ids[$alias_id] = true;

        if ($added_type->hasMixed() && !$existing_type->hasMixed()) {
            // a read gives the declared type
            $context->forgetAssignedProperty($alias_id);

            return;
        }

        // the next iterations may assign other values
        if ($context->inside_loop && $declared_type !== null && $new_type->getId() !== $existing_type->getId()) {
            $new_type = self::getTypesPossiblyIn($codebase, $declared_type, $new_type) ?? $declared_type;
        }

        $context->vars_in_scope[$alias_id] = $new_type->setParentNodes($existing_type->parent_nodes);
    }

    /**
     * The properties in scope or in a clause, or with something under them there, that may be the one written, of
     * another variable that may hold the same object
     *
     * @return array<string, string> the id of the object of each of them
     */
    public static function getPossibleAliases(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $written_var_id,
    ): array {
        [$written_object_id, $suffix] = self::splitPropertyVarId($written_var_id);

        if ($suffix === null) {
            return [];
        }

        $suffix_length = strlen($suffix);
        $alias_ids = [];

        foreach ($context->getKnownVarIds() as $var_id) {
            // `#found $this->p` tells what a check found, not what the property holds
            if (str_starts_with($var_id, '#')) {
                continue;
            }

            $position = strpos($var_id, $suffix);

            while ($position !== false) {
                $end = $position + $suffix_length;

                if ($end === strlen($var_id) || $var_id[$end] === '[' || $var_id[$end] === '-') {
                    $alias_ids[substr($var_id, 0, $end)] = substr($var_id, 0, $position);
                }

                $position = strpos($var_id, $suffix, $end);
            }
        }

        unset($alias_ids[$written_var_id]);

        foreach ($alias_ids as $alias_id => $object_id) {
            // an object is taken not to hold itself (`$a->next->next = null` leaves `$a->next` as it is)
            if (str_starts_with($written_object_id, $object_id . '->')
                || str_starts_with($object_id, $written_object_id . '->')
                || !self::mayBeTheSameObject($statements_analyzer, $context, $object_id, $written_object_id)
            ) {
                unset($alias_ids[$alias_id]);
            }
        }

        return $alias_ids;
    }

    /**
     * @return array{string, ?string} the id of the object, and what follows it (`->name`), null if the name of the
     *                                property can be one of several (`$o->{$name}`)
     * @psalm-pure
     */
    private static function splitPropertyVarId(string $property_var_id): array
    {
        $divider = (int) strrpos($property_var_id, '->');
        $suffix = substr($property_var_id, $divider);

        return [substr($property_var_id, 0, $divider), str_starts_with($suffix, '->{') ? null : $suffix];
    }

    /**
     * Whether two variables or properties may hold the same object, as far as their types and what the function-like
     * assigns to them tell
     */
    private static function mayBeTheSameObject(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $first_id,
        string $second_id,
    ): bool {
        $first_type = $context->vars_in_scope[$first_id] ?? null;
        $second_type = $context->vars_in_scope[$second_id] ?? null;

        if ($first_type !== null
            && $second_type !== null
            && !UnionTypeComparator::canExpressionTypesBeIdentical(
                $statements_analyzer->codebase,
                $first_type,
                $second_type,
            )
        ) {
            return false;
        }

        $source = $statements_analyzer->getSource();

        if ($first_id === $second_id || !$source instanceof FunctionLikeAnalyzer) {
            return true;
        }

        $function = $source->getFunctionLikeNode();
        $first_is_created = VariableOrigins::isCreated($function, $first_id, $statements_analyzer->node_data);
        $second_is_created = VariableOrigins::isCreated($function, $second_id, $statements_analyzer->node_data);

        // an object the function-like creates is neither one it is given nor the one another `new` creates
        return $first_is_created === null
            || $second_is_created === null
            || (!$first_is_created && !$second_is_created);
    }

    /**
     * What the property is declared to hold, null when that isn't known for every type of the object
     */
    private static function getDeclaredTypeOfPossibleAlias(
        Codebase $codebase,
        ?Union $object_type,
        string $property_name,
    ): ?Union {
        $declared_type = null;

        foreach ($object_type?->getAtomicTypes() ?? [] as $atomic) {
            if ($atomic instanceof TNull) {
                continue;
            }

            $type = $atomic instanceof TNamedObject && $codebase->classlike_storage_provider->has($atomic->value)
                ? self::getExpandedPropertyType(
                    $codebase,
                    $atomic->value,
                    $property_name,
                    $codebase->classlike_storage_provider->get($atomic->value),
                )
                : null;

            if ($type === null || $type->hasMixed() || $type->hasTemplate()) {
                return null;
            }

            $declared_type = Type::combineUnionTypes($type, $declared_type, $codebase);
        }

        return $declared_type;
    }

    /**
     * The types of a union that a value of another one may be of, null when there are none
     */
    public static function getTypesPossiblyIn(Codebase $codebase, Union $type, Union $other_type): ?Union
    {
        $kept_types = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if (UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $other_type, new Union([$atomic]))) {
                $kept_types[] = $atomic;
            }
        }

        return $kept_types === [] ? null : $type->setTypes($kept_types);
    }

    /**
     * Charges writing a property, and returns whether it did (it can't without a receiver variable)
     *
     * @param bool $modifies_value written through a reference, as an array element or from its current value
     */
    public static function trackPropertyImpurity(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        string $property_id,
        PropertyStorage $property_storage,
        ClassLikeStorage $declaring_class_storage,
        Context $context,
        ?string $lhs_var_id,
        bool $modifies_value,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        $var_type = $statements_analyzer->node_data->getType($stmt->var);

        $property_var_pure_compatible = $var_type
            && $var_type->reference_free
            && $var_type->allow_mutations;

        $can_set_readonly_property = self::checkReadonlyPropertyWrite(
            $statements_analyzer,
            $stmt,
            $property_id,
            $property_storage,
            $declaring_class_storage,
            $context,
            $property_var_pure_compatible,
            $modifies_value,
        );

        // writing the property of an object reached from global state writes global state
        $on_global_state = $var_type !== null && $var_type->from_global_state;

        if ($lhs_var_id !== null
            && isset($context->vars_in_scope[$lhs_var_id])
        ) {
            // Only whether a readonly property may be set depends on the class scope: nothing else
            // holds a fresh object, so writing it is free in a function as in a method, and for
            // the inferred level as for the reported one. `$this` is the caller's own instance,
            // never a fresh one, even where its type is reference-free, and an object a closure
            // captured from the scope that created it is the closure's own state.
            $writes_fresh_object = $property_var_pure_compatible && $lhs_var_id !== '$this';
            $real = match (true) {
                $writes_fresh_object => Capabilities::NONE,
                $lhs_var_id === '$this',
                $var_type !== null && $var_type->closure_state => Capabilities::WRITE_THIS_PROPS,
                default => Capabilities::WRITE_PROPS,
            };
            // PHP lets a class set the readonly properties of any of its instances, but only `$this`
            // belongs to the method: writing another, non-fresh instance mutates state held elsewhere.
            $mut = $lhs_var_id === '$this' && $can_set_readonly_property
                ? ($property_var_pure_compatible ? Capabilities::NONE : Capabilities::READ_PROPS)
                : $real;

            // a fresh object holding global state (see MethodCallPurityAnalyzer::getMethodCapabilities()) is
            // still fresh: nobody else sees its own properties change
            $on_global_state = $on_global_state && !$writes_fresh_object;

            if ($on_global_state) {
                $real |= Capabilities::WRITE_GLOBALS;
                $mut |= Capabilities::WRITE_GLOBALS;
            }

            $statements_analyzer->signalMutation(
                $mut,
                $context,
                'property assignment to ' . $property_id
                    . ($on_global_state ? ' on an object reached from global state' : ''),
                ImpurePropertyAssignment::class,
                $stmt,
                // We must not emit errors if the property is readonly
                // but we're in a constructor/unserialize, etc,
                // but we still must make sure the method mutatibility inference logic knows
                // that the property is being mutated.
                $real,
            );
            $codebase->analyzer->addMutableClass(
                $declaring_class_storage->name,
                // writing a fresh object is free for the writer, but the class still has a property written
                // where a readonly one couldn't be: it can't be immutable (as before the waiver)
                $writes_fresh_object && !$can_set_readonly_property ? $mut | Capabilities::WRITE_PROPS : $mut,
            );

            return true;
        }

        if ($on_global_state) {
            $statements_analyzer->signalMutation(
                Capabilities::WRITE_PROPS | Capabilities::WRITE_GLOBALS,
                $context,
                'property assignment to ' . $property_id . ' on an object reached from global state',
                ImpurePropertyAssignment::class,
                $stmt,
            );
        }

        // e.g. the property of an array element: the class is still being mutated from outside
        $codebase->analyzer->addMutableClass(
            $declaring_class_storage->name,
            Capabilities::ALL,
        );

        return $on_global_state;
    }

    /**
     * Reports writing a readonly property where PHP forbids it, and returns whether the write is the class
     * initialising its own property: a `public(set)` readonly one written elsewhere is allowed, but still a mutation
     *
     * @param bool $modifies_value written through a reference, as an array element or from its current value
     */
    public static function checkReadonlyPropertyWrite(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        string $property_id,
        PropertyStorage $property_storage,
        ClassLikeStorage $declaring_class_storage,
        Context $context,
        bool $property_var_pure_compatible,
        bool $modifies_value,
    ): bool {
        $codebase = $statements_analyzer->codebase;
        [$fq_class_name, $prop_name] = Properties::splitPropertyId($property_id);
        $class_storage = $codebase->classlikes->getStorageFor($fq_class_name) ?? $declaring_class_storage;

        if (self::isReadOnlyVirtualProperty($property_storage, $class_storage)
            && PropertyAccessAnalyzer::findInterfaceWithInheritedHook($codebase, $class_storage, $prop_name, true)
                === null
        ) {
            IssueBuffer::maybeAdd(
                new InaccessibleProperty(
                    'Cannot modify read-only virtual property ' . $property_id,
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $appearing_property_class = $codebase->properties->getAppearingClassForProperty($property_id);

        // PHP lets the readonly properties of a copy be set again, where they can be set at all
        if ($stmt->getAttribute(self::CLONE_WITH) === true) {
            if ($appearing_property_class !== null
                && $property_storage->native_readonly
                && !$property_storage->readonly_public_set
                && $property_storage->set_visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC
                && $appearing_property_class !== $context->self
                && ($context->self === null
                    || !ClassLikeAnalyzer::isProtectedPropertyVisible(
                        $codebase,
                        $appearing_property_class,
                        Properties::splitPropertyId($property_id)[1],
                        $context->self,
                    ))
            ) {
                IssueBuffer::maybeAdd(
                    new InaccessibleProperty(
                        'Cannot modify protected(set) readonly property ' . $property_id
                            . ($context->self !== null ? ' from context ' . $context->self : ''),
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            return true;
        }

        $can_set_readonly_property = true;
        if ($appearing_property_class) {
            $can_set_readonly_property = self::canWriteReadonlyProperties(
                $codebase,
                $context,
                $appearing_property_class,
                $property_storage->allow_private_mutation || $property_var_pure_compatible,
            );

            if (!$can_set_readonly_property
                && $property_storage->readonly
                // `public(set)` only lets any scope initialise it: a promoted one is already initialised, and
                // a modification needs it initialised
                && ($modifies_value || !$property_storage->readonly_public_set || $property_storage->is_promoted)
            ) {
                IssueBuffer::maybeAdd(
                    new InaccessibleProperty(
                        $property_id . ' is marked readonly',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } elseif ($property_storage->readonly_default
                && $codebase->analysis_php_version_id >= 8_06_00
                && !str_ends_with((string) $context->calling_method_id, '::unserialize')
                && !str_ends_with((string) $context->calling_method_id, '::__unserialize')
                && !str_ends_with((string) $context->calling_method_id, '::__wakeup')
                && !str_ends_with((string) $context->calling_method_id, '::__clone')
            ) {
                IssueBuffer::maybeAdd(
                    new InaccessibleProperty(
                        $property_id . ' is readonly and already initialised by its default',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } elseif ($can_set_readonly_property
                && $property_storage->native_readonly
                && self::isInitializedInConstructor($statements_analyzer, $stmt, $declaring_class_storage, $context)
            ) {
                IssueBuffer::maybeAdd(
                    new InaccessibleProperty(
                        $property_id . ' is readonly and already initialised',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        return $can_set_readonly_property;
    }

    /**
     * Reports writing or unsetting a property that `#[AllowDynamicProperties]` allows on an immutable object, where a
     * declared one would be reported (see checkReadonlyPropertyWrite())
     */
    public static function checkDynamicPropertyWrite(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        string $property_id,
        ClassLikeStorage $class_storage,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $var_type = $statements_analyzer->node_data->getType($stmt->var);

        if (!$class_storage->isMutationFree()
            || !PropertyAccessAnalyzer::allowsUndeclaredProperty($codebase, $property_id)
            || self::canWriteReadonlyProperties(
                $codebase,
                $context,
                $class_storage->name,
                $var_type !== null && $var_type->reference_free && $var_type->allow_mutations,
            )
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new InaccessibleProperty(
                $property_id . ' is a property of an immutable object',
                new CodeLocation($statements_analyzer, $stmt),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Whether the code is in the class or a child of it, in a method that builds its object unless any method may write
     *
     * @psalm-capabilities read-props
     */
    private static function canWriteReadonlyProperties(
        Codebase $codebase,
        Context $context,
        string $class_name,
        bool $allowed_in_any_method,
    ): bool {
        $method_id = $context->calling_method_id;

        return $context->self
            && $method_id
            && ($class_name === $context->self || $codebase->classExtends($context->self, $class_name))
            && ($allowed_in_any_method
                || str_ends_with($method_id, '::__construct')
                || str_ends_with($method_id, '::unserialize')
                || str_ends_with($method_id, '::__unserialize')
                || str_ends_with($method_id, '::__wakeup')
                || str_ends_with($method_id, '::__clone'));
    }

    /**
     * Whether the constructor has already initialised the property of `$this` that it writes, on every path to the
     * write: writing a readonly one again throws
     *
     * @psalm-capabilities read-props
     */
    private static function isInitializedInConstructor(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        ClassLikeStorage $declaring_class_storage,
        Context $context,
    ): bool {
        if (!str_ends_with((string) $context->calling_method_id, '::__construct')
            // the assignment of a promoted parameter is what initialises its property
            || $stmt->getAttribute('promoted_parameter') === true
            // the constructor of a stubbed class is only assumed to initialise its properties
            || $declaring_class_storage->stubbed
            || !$stmt->var instanceof PhpParser\Node\Expr\Variable
            || $stmt->var->name !== 'this'
            // a name that can be one of several may be that of a property not initialised yet
            || ($property_name = InstancePropertyFetchAnalyzer::getPropertyName($statements_analyzer, $stmt)) === null
        ) {
            return false;
        }

        $codebase = $statements_analyzer->codebase;

        // a mixed property isn't marked uninitialised when the constructor starts (ClassAnalyzer), so its first write
        // can't be told apart from a second one
        if ($declaring_class_storage->properties[$property_name]->type?->isMixed() ?? true) {
            return false;
        }

        $type = $context->vars_in_scope['$this->' . $property_name] ?? null;

        // a property with no value where the write happens (never) isn't initialised there, and `??=` writes one
        // that isn't null only if it is uninitialised
        if ($type === null
            || !$type->initialized
            || $type->isNever()
            || ($stmt->getAttribute('coalesceAssignmentTarget') === true && !$type->isNullable())
        ) {
            return false;
        }

        // the constructor of an ancestor initialised its own private property of that name, another one
        $initializing_class = $type->initialized_class;

        return $initializing_class === null
            || strtolower($initializing_class) === strtolower($declaring_class_storage->name)
            || !$codebase->classlike_storage_provider->has($initializing_class)
            || ($codebase->classlike_storage_provider->get($initializing_class)->properties[$property_name]->visibility
                ?? null) !== ClassLikeAnalyzer::VISIBILITY_PRIVATE;
    }

    public static function analyzeStatement(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Property $stmt,
        Context $context,
    ): void {
        foreach ($stmt->props as $prop) {
            if ($prop->default) {
                if ($stmt->isReadonly()
                    && ($stmt->isStatic() || $statements_analyzer->codebase->analysis_php_version_id < 8_06_00)
                ) {
                    IssueBuffer::maybeAdd(
                        new InvalidPropertyAssignment(
                            'Readonly property ' . $context->self . '::$' . $prop->name->name
                                . ' cannot have a default',
                            new CodeLocation($statements_analyzer, $prop->default),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                ExpressionAnalyzer::analyze($statements_analyzer, $prop->default, $context);

                if ($prop_default_type = $statements_analyzer->node_data->getType($prop->default)) {
                    self::taintPropertyDefault(
                        $statements_analyzer,
                        $context->self . '::$' . $prop->name->name,
                        $prop_default_type,
                        $stmt->isStatic(),
                    );

                    self::analyzeDefault(
                        $statements_analyzer,
                        $prop,
                        $prop->default,
                        $prop_default_type,
                        $context,
                    );
                }
            }
        }
    }

    /**
     * The default value of a property holds the taints of the constants it is made of
     */
    private static function taintPropertyDefault(
        StatementsAnalyzer $statements_analyzer,
        string $property_id,
        Union $default_type,
        bool $is_static,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph === null || $default_type->parent_nodes === []) {
            return;
        }

        $property_node = DataFlowNode::getForPropertyFetch($property_id);
        $graph->addNode($property_node);

        if ($is_static) {
            $graph->addSharedState($property_node);
        }

        foreach ($default_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $property_node, 'property-assignment');
        }
    }

    public static function taintProperty(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        string $property_id,
        string $prop_name,
        ClassLikeStorage $class_storage,
        Union $assignment_value_type,
        Context $context,
    ): void {
        $graph = $statements_analyzer->getDataFlowGraphWithSuppressed();

        if (!$graph) {
            return;
        }

        $var_property_id = $stmt->getAttribute(self::CLONE_WITH) === true
            ? $property_id
            : ExpressionIdentifier::getExtendedVarId($stmt, null, $statements_analyzer);

        if (!$class_storage->specialize_instance) {
            self::taintUnspecializedProperty(
                $statements_analyzer,
                $graph,
                $stmt,
                $property_id,
                $class_storage,
                $assignment_value_type,
                $context,
                $var_property_id,
            );
            NativeClassTaintAnalyzer::taintPropertyAssignment(
                $statements_analyzer,
                $stmt,
                $class_storage,
                $assignment_value_type,
                $context,
            );

            return;
        }

        $var_id = ExpressionIdentifier::getExtendedVarId($stmt->var, null, $statements_analyzer);

        if ($var_id === null) {
            return;
        }

        $var_node = DataFlowNode::getForAssignment(
            $var_id,
            new CodeLocation($statements_analyzer, $stmt->var),
        );

        $graph->addNode($var_node);

        $property_node = DataFlowNode::getForAssignment(
            $var_property_id ?: $var_id . '->$property',
            new CodeLocation($statements_analyzer, $stmt),
        );

        $graph->addNode($property_node);

        [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($stmt, $context);

        $taints = $added_taints & ~$removed_taints;
        if ($taints !== 0 && !$graph instanceof VariableUseGraph) {
            $graph->addSource($property_node->setTaints($taints));
        }

        $graph->addPath(
            $property_node,
            $var_node,
            'property-assignment-' . $prop_name,
            $added_taints,
            $removed_taints,
        );

        self::addAssignedValuePaths(
            $statements_analyzer->codebase,
            $graph,
            $assignment_value_type,
            $property_node,
            $added_taints,
            $removed_taints,
        );

        if (isset($context->vars_in_scope[$var_id])) {
            foreach ($context->vars_in_scope[$var_id]->parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $var_node, '=', $added_taints, $removed_taints);
            }

            $context->vars_in_scope[$var_id] = $context->vars_in_scope[$var_id]->setParentNodes(
                [$var_node->id => $var_node],
            );
        }
    }

    public static function taintUnspecializedProperty(
        StatementsAnalyzer $statements_analyzer,
        DataFlowGraph $graph,
        PhpParser\Node\Expr $stmt,
        string $property_id,
        ClassLikeStorage $class_storage,
        Union $assignment_value_type,
        Context $context,
        ?string $var_property_id,
    ): void {
        if ($statements_analyzer->taint_flow_graph
            && $stmt instanceof PropertyFetch
            && NativeClassTaintAnalyzer::hasProperties($class_storage)
        ) {
            if (!$statements_analyzer->variable_use_graph) {
                return;
            }

            $graph = $statements_analyzer->variable_use_graph;
        }

        $codebase = $statements_analyzer->codebase;

        $property_location = new CodeLocation($statements_analyzer, $stmt);

        $localized_property_node = DataFlowNode::getForAssignment(
            $var_property_id ?: $property_id,
            $property_location,
        );

        $graph->addNode($localized_property_node);

        $property_node = DataFlowNode::getForPropertyFetch($property_id);

        $graph->addNode($property_node);

        if ($stmt instanceof PhpParser\Node\Expr\StaticPropertyFetch && $statements_analyzer->taint_flow_graph) {
            $statements_analyzer->taint_flow_graph->addSharedState($property_node);
        }

        [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($stmt, $context);

        $taints = $added_taints & ~$removed_taints;
        if ($taints !== 0 && $statements_analyzer->taint_flow_graph) {
            $taint_source = $property_node->setTaints($taints);
            $statements_analyzer->taint_flow_graph->addSource($taint_source);
        }

        $graph->addPath(
            $localized_property_node,
            $property_node,
            'property-assignment',
            $added_taints,
            $removed_taints,
        );

        self::addAssignedValuePaths(
            $codebase,
            $graph,
            $assignment_value_type,
            $localized_property_node,
            $added_taints,
            $removed_taints,
        );

        if ($statements_analyzer->taint_flow_graph && $stmt instanceof PropertyFetch) {
            [$fq_class_name, $prop_name] = Properties::splitPropertyId($property_id);

            self::taintInheritedProperty(
                $codebase,
                $graph,
                $localized_property_node,
                $property_node,
                $fq_class_name,
                $prop_name,
                $added_taints,
                $removed_taints,
            );

            return;
        }

        if ($statements_analyzer->taint_flow_graph
            && $stmt instanceof PhpParser\Node\Expr\StaticPropertyFetch
            && ($shared_property_node = self::getInheritedStaticPropertyNode($codebase, $property_id)) !== null
        ) {
            $graph->addNode($shared_property_node);
            $statements_analyzer->taint_flow_graph->addSharedState($shared_property_node);

            $graph->addPath(
                $property_node,
                $shared_property_node,
                'property-assignment',
                $added_taints,
                $removed_taints,
            );
        }
    }

    /**
     * The node of the static property of a parent class that $property_id names: a class that doesn't declare the
     * property again shares it with the class it inherits it from
     */
    public static function getInheritedStaticPropertyNode(Codebase $codebase, string $property_id): ?DataFlowNode
    {
        [$fq_class_name, $prop_name] = Properties::splitPropertyId($property_id);
        $appearing_class = $codebase->properties->getAppearingClassForProperty($property_id);

        return $appearing_class === null || strtolower($appearing_class) === strtolower($fq_class_name)
            ? null
            : DataFlowNode::getForPropertyFetch($appearing_class . '::$' . $prop_name);
    }

    /**
     * Links the value assigned to a property to the node of the assignment, without the taints its type tells it
     * cannot hold, which the property's type may not tell
     */
    private static function addAssignedValuePaths(
        Codebase $codebase,
        DataFlowGraph $graph,
        Union $assignment_value_type,
        DataFlowNode $assignment_node,
        int $added_taints,
        int $removed_taints,
        string $path_type = '=',
    ): void {
        if (!$assignment_value_type->parent_nodes) {
            return;
        }

        if (!$graph instanceof VariableUseGraph) {
            $removed_taints |= $assignment_value_type->getTaintsToRemove($codebase->getInputTaints());
        }

        foreach ($assignment_value_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $assignment_node, $path_type, $added_taints, $removed_taints);
        }
    }

    /**
     * Links what is set to instance property $prop_name through class $fq_class_name, from the node of the
     * assignment to the node of the property of the class (see taintUnspecializedProperty()), to its parent classes
     * and subclasses: the property of the class is that of its parents too, what they read gets what is set through
     * it. And what is set through it may be set to an object of a subclass: what the subclasses read gets it too.
     */
    public static function taintInheritedProperty(
        Codebase $codebase,
        DataFlowGraph $graph,
        DataFlowNode $localized_property_node,
        DataFlowNode $property_node,
        string $fq_class_name,
        string $prop_name,
        int $added_taints = 0,
        int $removed_taints = 0,
    ): void {
        $class_property_node = $property_node;

        // what is set through a class declaring the property again stays its own: a parent class reading it would
        // read what every one of its subclasses sets
        foreach (self::getPropertyAncestors($codebase, $fq_class_name, $prop_name, false) as $ancestor) {
            $ancestor_property_node = DataFlowNode::getForPropertyFetch($ancestor . '::$' . $prop_name);

            $graph->addNode($ancestor_property_node);
            $graph->addPath(
                $class_property_node,
                $ancestor_property_node,
                'property-assignment',
                $added_taints,
                $removed_taints,
            );

            $class_property_node = $ancestor_property_node;
        }

        if ($codebase->classlike_storage_provider->has($fq_class_name)
            && !$codebase->classlike_storage_provider->get($fq_class_name)->final
        ) {
            $inherited_property_node = DataFlowNode::getForInheritedProperty(
                $codebase->classlike_storage_provider->get($fq_class_name)->name . '::$' . $prop_name,
            );

            $graph->addNode($inherited_property_node);
            $graph->addPath(
                $localized_property_node,
                $inherited_property_node,
                'property-assignment',
                $added_taints,
                $removed_taints,
            );
        }
    }

    /**
     * The parent classes of $fq_class_name sharing its instance property $prop_name, the nearest first: those having
     * it, unless it is private there or in a class below (a class declaring it again still shares it, unless
     * $through_redeclarations is false)
     *
     * @return list<string>
     * @psalm-capabilities read-props
     */
    public static function getPropertyAncestors(
        Codebase $codebase,
        string $fq_class_name,
        string $prop_name,
        bool $through_redeclarations = true,
    ): array {
        if (!$codebase->classlike_storage_provider->has($fq_class_name)) {
            return [];
        }

        $ancestors = [];
        $storage = $codebase->classlike_storage_provider->get($fq_class_name);
        $declaring_class = $storage->declaring_property_ids[$prop_name] ?? null;

        if ($declaring_class !== null && InheritedMethodTaints::isPrivateIn($codebase, $declaring_class, $prop_name)) {
            return [];
        }

        foreach ($storage->parent_classes as $parent_class) {
            if ((!$through_redeclarations && strtolower($declaring_class ?? '') === strtolower($storage->name))
                || !$codebase->classlike_storage_provider->has($parent_class)
            ) {
                break;
            }

            $storage = $codebase->classlike_storage_provider->get($parent_class);
            $declaring_class = $storage->declaring_property_ids[$prop_name] ?? null;

            if ($declaring_class === null
                || InheritedMethodTaints::isPrivateIn($codebase, $declaring_class, $prop_name)
            ) {
                break;
            }

            $ancestors[] = $storage->name;
        }

        return $ancestors;
    }

    private static function reportMixedObject(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PropertyFetch $stmt,
        Context $context,
        ?string $lhs_var_id,
    ): void {
        if ($stmt->name instanceof PhpParser\Node\Identifier) {
            $codebase->analyzer->addMixedMemberName(
                '$' . $stmt->name->name,
                $context->calling_method_id ?: $statements_analyzer->getFileName(),
            );
        }

        IssueBuffer::maybeAdd(
            new MixedPropertyAssignment(
                ExpressionIdentifier::getNameForMessage($lhs_var_id, $stmt->var)
                    . ' of type mixed cannot be assigned to',
                new CodeLocation($statements_analyzer, $stmt->var),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * @param non-falsy-string|null $var_id
     * @return list<AssignedProperty>
     */
    private static function analyzeRegularAssignment(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        ?PhpParser\Node\Expr $assignment_value,
        Context $context,
        bool $direct_assignment,
        Codebase $codebase,
        Union $assignment_value_type,
        string $prop_name,
        ?string &$var_id,
        bool $modifies_value,
        ?Expr $possible_name_arg = null,
        bool $object_analyzed = false,
    ): array {
        // the caller may have analysed the object already, along with a name that isn't an identifier: doing it again
        // would apply the side effects of the expression (`$objects[$i++]`) twice
        if (!$object_analyzed && $possible_name_arg === null) {
            $was_inside_general_use = $context->inside_general_use;
            $context->inside_general_use = true;

            ExpressionAnalyzer::analyze($statements_analyzer, $stmt->var, $context);

            $context->inside_general_use = $was_inside_general_use;
        }

        PropertyWrites::record($statements_analyzer, $context, $stmt, $assignment_value_type, $prop_name);

        $lhs_type = $statements_analyzer->node_data->getType($stmt->var);

        if ($lhs_type === null) {
            return [];
        }

        $lhs_type = TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $lhs_type);

        $lhs_var_id = ExpressionIdentifier::getVarId(
            $stmt->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        $var_id = $stmt->getAttribute(self::CLONE_WITH) === true
            ? null
            : ExpressionIdentifier::getVarId(
                $stmt,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

        // `$this->$name = ...` and `$this->{'name'} = ...` assign the property their literal name resolves to
        if ($var_id === null
            && $possible_name_arg === null
            && $lhs_var_id !== null
            && !$stmt->name instanceof PhpParser\Node\Identifier
            && ExpressionIdentifier::isLiteralPropertyNameOfVarId($prop_name)
        ) {
            $var_id = $lhs_var_id . '->' . $prop_name;
        }

        if ($var_id) {
            $context->assigned_var_ids[$var_id] = (int)$stmt->var->getAttribute('startFilePos');

            if ($direct_assignment && isset($context->protected_var_ids[$var_id])) {
                IssueBuffer::maybeAdd(
                    new LoopInvalidation(
                        'Variable ' . $var_id . ' has already been assigned in a for/foreach loop',
                        new CodeLocation($statements_analyzer, $stmt->var),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        if ($lhs_type->hasMixed()) {
            $statements_analyzer->countMixed($context, true);

            self::reportMixedObject($statements_analyzer, $codebase, $stmt, $context, $lhs_var_id);

            // what a condition said of the property no longer holds: a later read is a fetch on the mixed value again.
            // A write to an item of it leaves the updated array in the scope
            if ($direct_assignment && $var_id !== null) {
                unset($context->vars_in_scope[$var_id]);
            }

            return [];
        }

        $statements_analyzer->countMixed($context, false);

        if ($lhs_type->isNull()) {
            IssueBuffer::maybeAdd(
                new NullPropertyAssignment(
                    ExpressionIdentifier::getNameForMessage($lhs_var_id, $stmt->var)
                        . ' of type null cannot be assigned to',
                    new CodeLocation($statements_analyzer, $stmt->var),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return [];
        }

        if ($lhs_type->isNever()) {
            ExpressionAnalyzer::reportNoValue($statements_analyzer, $lhs_type, $stmt->var, 'property assignment');

            return [];
        }

        if ($lhs_type->isNullable() && !$lhs_type->ignore_nullable_issues) {
            IssueBuffer::maybeAdd(
                new PossiblyNullPropertyAssignment(
                    ExpressionIdentifier::getNameForMessage($lhs_var_id, $stmt->var)
                        . ' with possibly null type \'' . (string) $lhs_type . '\' cannot be assigned to',
                    new CodeLocation($statements_analyzer, $stmt->var),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $has_regular_setter = false;

        $invalid_assignment_type = null;

        $has_valid_assignment_type = false;

        $lhs_atomic_types = $lhs_type->getAtomicTypes();

        $assigned_properties = [];

        $context_type = null;
        $can_cache_read = true;

        while ($lhs_atomic_types) {
            $lhs_type_part = array_pop($lhs_atomic_types);

            if ($lhs_type_part instanceof TTemplateParam) {
                $lhs_atomic_types = array_merge(
                    $lhs_atomic_types,
                    $lhs_type_part->as->getAtomicTypes(),
                );

                continue;
            }

            // the bound of a template
            if ($lhs_type_part instanceof TMixed) {
                self::reportMixedObject($statements_analyzer, $codebase, $stmt, $context, $lhs_var_id);

                $has_valid_assignment_type = true;

                continue;
            }

            // only the object a callable may be has properties
            if ($lhs_type_part instanceof TCallable) {
                $lhs_atomic_types = array_merge($lhs_atomic_types, AtomicParts::splitCallable($lhs_type_part));

                continue;
            }

            if ($lhs_type_part instanceof TNull
                || ($lhs_type_part instanceof TFalse
                    && $lhs_type->ignore_falsable_issues
                    && count($lhs_type->getAtomicTypes()) > 1)
            ) {
                continue;
            }

            if (!$lhs_type_part instanceof TObject && !$lhs_type_part instanceof TNamedObject) {
                $invalid_assignment_type ??= (string)$lhs_type_part;

                continue;
            }

            $has_valid_assignment_type = true;

            $assigned_property = self::analyzeAtomicAssignment(
                $statements_analyzer,
                $codebase,
                $stmt,
                $assignment_value,
                $prop_name,
                $context,
                $lhs_type_part,
                $var_id,
                $assignment_value_type,
                $lhs_var_id,
                $has_regular_setter,
                $modifies_value,
                $possible_name_arg,
            );

            if ($assigned_property) {
                $assigned_properties[] = $assigned_property;

                $read_type = $assigned_property->through_set_hook || $assigned_property->read_through_get_hook
                    ? $assigned_property->read_type
                    : self::getStoredType(
                        $codebase,
                        $assigned_property->assignment_type,
                        $assigned_property->native_type,
                    );
                if ($read_type === null) {
                    $can_cache_read = false;
                } else {
                    $context_type = Type::combineUnionTypes($context_type, $read_type, $codebase);
                }
            } else {
                $context_type = Type::combineUnionTypes($context_type, $assignment_value_type, $codebase);
            }
        }

        if ($invalid_assignment_type !== null) {
            if (!$has_valid_assignment_type) {
                IssueBuffer::maybeAdd(
                    new InvalidPropertyAssignment(
                        ExpressionIdentifier::getNameForMessage($lhs_var_id, $stmt->var)
                        . ' with non-object type \'' . $invalid_assignment_type .
                        '\' cannot treated as an object',
                        new CodeLocation($statements_analyzer, $stmt->var),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } else {
                IssueBuffer::maybeAdd(
                    new PossiblyInvalidPropertyAssignment(
                        ExpressionIdentifier::getNameForMessage($lhs_var_id, $stmt->var)
                        . ' with possible non-object type \'' . $invalid_assignment_type .
                        '\' cannot treated as an object',
                        new CodeLocation($statements_analyzer, $stmt->var),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        if (!$has_regular_setter) {
            return [];
        }

        $context_type = $context_type ?: $assignment_value_type;

        if ($var_id) {
            if ($context->collect_initializations
                && $lhs_var_id === '$this'
            ) {
                $context_type = $context_type->setProperties(['initialized_class' => $context->self]);
            }

            // because we don't want to be assigning for property declarations
            if ($can_cache_read) {
                $context->vars_in_scope[$var_id] = $context_type;
            } else {
                unset($context->vars_in_scope[$var_id]);
            }
        }

        return $assigned_properties;
    }

    /**
     * @param non-falsy-string|null $var_id
     * @psalm-suppress ComplexMethod Unavoidably complex method
     */
    private static function analyzeAtomicAssignment(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PropertyFetch $stmt,
        ?PhpParser\Node\Expr $assignment_value,
        string $prop_name,
        Context $context,
        TObject|TNamedObject $lhs_type_part,
        ?string $var_id,
        Union $assignment_value_type,
        ?string $lhs_var_id,
        bool &$has_regular_setter,
        bool $modifies_value,
        ?Expr $possible_name_arg,
    ): ?AssignedProperty {
        // stdClass and SimpleXMLElement are special cases where we cannot infer the return types
        // but we don't want to throw an error
        // Hack has a similar issue: https://github.com/facebook/hhvm/issues/5164
        if ($lhs_type_part instanceof TObject
            || $codebase->classlikes->isUniversalObjectCrate($lhs_type_part->value, $prop_name)
        ) {
            self::analyzeUniversalObjectAssignment(
                $statements_analyzer,
                $stmt,
                $context,
                $lhs_type_part,
                $prop_name,
                $var_id,
                $assignment_value_type,
                $lhs_var_id,
            );

            return null;
        }

        if (ExpressionAnalyzer::isMock($lhs_type_part->value)) {
            if ($var_id) {
                $context->vars_in_scope[$var_id] = Type::getMixed();
            }

            return null;
        }

        $lhs_type_part = $codebase->classlikes->withRequiredParentClass($lhs_type_part);
        $intersection_types = $lhs_type_part->getIntersectionTypes() ?: [];

        $fq_class_name = $lhs_type_part->value;

        $override_property_visibility = false;

        $class_exists = false;
        $declaring_part = null;

        $is_recovered_by_self = static fn(string $class_name): bool => PropertyAccessAnalyzer::isPropertyOfSelfOnChild(
            $statements_analyzer,
            $stmt,
            $context,
            $class_name,
            $prop_name,
            true,
        );

        if ($codebase->classExists($lhs_type_part->value, null, $context)) {
            $class_exists = true;

            if ($intersection_types !== []
                && !$codebase->classlike_storage_provider->get($lhs_type_part->value)->final
                && ($codebase->propertyExists(
                    $lhs_type_part->value . '::$' . $prop_name,
                    false,
                    $statements_analyzer,
                    $context,
                )
                    ? PropertyAccessAnalyzer::isInheritedFromInterface(
                        $codebase,
                        $lhs_type_part->value,
                        $prop_name,
                    ) || PropertyAccessAnalyzer::callsMagicMethod(
                        $statements_analyzer,
                        $stmt,
                        $context,
                        $lhs_type_part->value,
                        $prop_name,
                        true,
                        $lhs_var_id,
                        new MethodIdentifier($lhs_type_part->value, '__set'),
                        true,
                    )
                    : !$is_recovered_by_self($lhs_type_part->value))
            ) {
                $declaring_part = PropertyAccessAnalyzer::findPartDeclaringProperty(
                    $codebase,
                    $intersection_types,
                    $prop_name,
                    $context->self,
                    true,
                );
            }
        } elseif ($codebase->interfaceExists($lhs_type_part->value, null, $context)) {
            $interface_storage = $codebase->classlike_storage_provider->get(
                strtolower($lhs_type_part->value),
            );

            $override_property_visibility = $interface_storage->override_property_visibility;

            $declaring_part = PropertyAccessAnalyzer::findPartDeclaringProperty(
                $codebase,
                [$lhs_type_part, ...$intersection_types],
                $prop_name,
                $context->self,
                true,
            );

            if ($declaring_part === null || !$codebase->classExists($declaring_part->value)) {
                foreach ($intersection_types as $intersection_type) {
                    if ($intersection_type instanceof TNamedObject
                        && $codebase->classExists($intersection_type->value, null, $context)
                        && ($declaring_part === null || $is_recovered_by_self($intersection_type->value))
                    ) {
                        $declaring_part = $intersection_type;
                        break;
                    }
                }
            }

            if ($declaring_part === null) {
                // a property an isset() found is there: it is the object that has it, not the interface
                if ($var_id !== null
                    && InstancePropertyFetchAnalyzer::isUndeclaredInterfacePropertyOf(
                        $codebase,
                        $lhs_type_part,
                        $prop_name,
                    )
                    && ((isset($context->vars_in_scope[$var_id])
                            && !$context->vars_in_scope[$var_id]->isNull()
                            && !$context->vars_in_scope[$var_id]->possibly_undefined)
                        || $context->hasFoundProperty($var_id))
                ) {
                    $context->vars_in_scope[$var_id] = $assignment_value_type;

                    return null;
                }

                if (PropertyAccessAnalyzer::intersectsWithPhantomClass($context, $intersection_types)) {
                    if ($var_id !== null) {
                        $context->vars_in_scope[$var_id] = $assignment_value_type;
                    }

                    return null;
                }

                if (IssueBuffer::accepts(
                    new NoInterfaceProperties(
                        'Interfaces cannot have properties',
                        new CodeLocation($statements_analyzer, $stmt),
                        $lhs_type_part->value,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                )) {
                    return null;
                }

                if (!$codebase->methodExists(
                    new MethodIdentifier(
                        $fq_class_name,
                        '__set',
                    ),
                )) {
                    return null;
                }
            }
        } else {
            if (!$context->isPhantomClass($lhs_type_part->value)) {
                PropertyAccessAnalyzer::reportUndefinedClass($statements_analyzer, $stmt, $lhs_type_part, true);

                return null;
            }

            $declaring_part = PropertyAccessAnalyzer::findClassWithProperty(
                $codebase,
                $intersection_types,
                $prop_name,
                $context->self,
            ) ?? AtomicPropertyFetchAnalyzer::findClassWithPseudoProperty(
                $codebase,
                $intersection_types,
                $prop_name,
                true,
            );

            // nothing is known of the properties of a class `class_exists()` found
            if ($declaring_part === null) {
                if ($var_id !== null) {
                    $context->vars_in_scope[$var_id] = $assignment_value_type;
                }

                return null;
            }
        }

        if ($declaring_part !== null) {
            $lhs_type_part = $declaring_part;
            $fq_class_name = $declaring_part->value;
            $class_exists = $codebase->classExists($fq_class_name);
        }

        $interface_setter = $declaring_part !== null && !$class_exists;

        $property_id = $fq_class_name . '::$' . $prop_name;
        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);
        $tracks_taints = !$context->collect_initializations && $possible_name_arg === null;

        $has_magic_setter = false;

        $set_method_id = new MethodIdentifier($fq_class_name, '__set');

        $property_exists = $codebase->propertyExists($property_id, false, $statements_analyzer, $context);

        // a property that exists but isn't visible has no `__set` to fall back to
        $has_pseudo_property_without_magic_setter = !$property_exists
            && $class_exists
            && self::hasPseudoPropertyWithoutMagicSetter($codebase, $class_storage, $prop_name);

        // the class `class_exists()` found may have the property
        if ($class_exists
            && !$property_exists
            && !$has_pseudo_property_without_magic_setter
            && PropertyAccessAnalyzer::intersectsWithPhantomClass($context, $intersection_types)
            && !$is_recovered_by_self($fq_class_name)
            && !(isset($class_storage->pseudo_property_set_types['$' . $prop_name])
                && $codebase->methodExists($set_method_id))
        ) {
            // a read of the property goes through the node of the known class
            if ($tracks_taints) {
                self::taintProperty(
                    $statements_analyzer,
                    $stmt,
                    $property_id,
                    $prop_name,
                    $class_storage,
                    $assignment_value_type,
                    $context,
                );
            }

            if ($var_id !== null) {
                $context->vars_in_scope[$var_id] = $assignment_value_type;
            }

            return null;
        }

        if ($has_pseudo_property_without_magic_setter
            || PropertyAccessAnalyzer::callsMagicMethod(
                $statements_analyzer,
                $stmt,
                $context,
                $fq_class_name,
                $prop_name,
                $property_exists,
                $lhs_var_id,
                $set_method_id,
                true,
            )
        ) {
            $has_magic_setter = true;
            $mixin = null;
            $object_storage = $class_storage;

            if (!isset($class_storage->pseudo_property_set_types['$' . $prop_name])) {
                if ($assignment_value) {
                    self::analyzeSetCall(
                        $var_id,
                        $context,
                        $statements_analyzer,
                        $stmt,
                        $lhs_type_part,
                        $possible_name_arg ?? new VirtualString($prop_name, $stmt->name->getAttributes()),
                        // a foreach assigns an item of the expression, not its value, and the value of a write under
                        // several names is analysed once; the value is already analysed, so only an expression safe
                        // to analyse again is passed through, so that `__set()` can narrow it without repeating effects
                        $possible_name_arg === null
                            && self::canReanalyzeAssignmentValue($assignment_value)
                            && $statements_analyzer->node_data->getType($assignment_value) === $assignment_value_type
                            ? $assignment_value
                            : new VirtualPipeValue($assignment_value_type, $assignment_value->getAttributes()),
                    );
                } elseif (isset($class_storage->declaring_method_ids['__set'])) {
                    DynamicPropertyTaints::taintMagicAssignment(
                        $statements_analyzer,
                        $stmt,
                        $lhs_type_part,
                        $prop_name,
                        $assignment_value_type,
                        $context,
                    );
                }

                // the `__set()` of the class writes the property its mixin documents, unless the class documents it as
                // one to read only
                $mixin = $class_exists && !isset($class_storage->pseudo_property_get_types['$' . $prop_name])
                    ? PropertyAccessAnalyzer::findMixinWithProperty($codebase, $lhs_type_part, $prop_name, true)
                    : null;

                if ($mixin !== null
                    && self::isWritableMixinProperty(
                        $statements_analyzer,
                        $stmt,
                        $context,
                        $mixin['storage'],
                        $prop_name,
                    )
                ) {
                    ['type' => $lhs_type_part, 'storage' => $class_storage] = $mixin;
                    $fq_class_name = $class_storage->name;
                    $property_id = $fq_class_name . '::$' . $prop_name;
                } else {
                    $mixin = null;
                }
            }

            if (isset($class_storage->pseudo_property_set_types['$' . $prop_name])) {
                $has_regular_setter = true;

                if ($tracks_taints) {
                    self::taintProperty(
                        $statements_analyzer,
                        $stmt,
                        $property_id,
                        $prop_name,
                        $class_storage,
                        $assignment_value_type,
                        $context,
                    );
                }

                return self::getAssignedPseudoProperty(
                    $statements_analyzer,
                    $context,
                    $fq_class_name,
                    $prop_name,
                    $class_storage,
                    $object_storage,
                    $class_storage->pseudo_property_set_types['$' . $prop_name],
                    $assignment_value_type,
                    $lhs_var_id,
                    $lhs_type_part,
                );
            }

            /*
             * If we have an explicit list of all allowed magic properties on the class, and we're
             * not in that list, fall through
             */
            if ($mixin === null && !$class_storage->hasSealedProperties($codebase->config)) {
                if ($tracks_taints) {
                    self::taintProperty(
                        $statements_analyzer,
                        $stmt,
                        $property_id,
                        $prop_name,
                        $class_storage,
                        $assignment_value_type,
                        $context,
                    );
                }

                return null;
            }

            if (!$class_exists) {
                PropertyAccessAnalyzer::reportUndefinedProperty(
                    $statements_analyzer,
                    $stmt,
                    $property_id,
                    true,
                    through_magic_method: true,
                );
            }
        }

        if (!$class_exists && !$interface_setter) {
            return null;
        }

        $has_regular_setter = true;

        // in the body of an inherited method analyzed for a class inheriting it, `$this` is an object of that class
        if ($stmt->var instanceof PhpParser\Node\Expr\Variable
            && $stmt->var->name === 'this'
            && $context->self
            && (DataFlowNode::$body_suffix === null
                || !$codebase->propertyExists($property_id, false, $statements_analyzer, $context)
                || InheritedMethodTaints::isPrivateIn($codebase, $context->self, $prop_name))
        ) {
            $self_property_id = $context->self . '::$' . $prop_name;

            if ($self_property_id !== $property_id
                && $codebase->propertyExists(
                    $self_property_id,
                    false,
                    $statements_analyzer,
                    $context,
                )
            ) {
                $property_id = $self_property_id;
            }
        }

        if ($context->self !== null
            && $fq_class_name !== $context->self
            && !$codebase->propertyExists($property_id, false, $statements_analyzer, $context)
            && $is_recovered_by_self($fq_class_name)
        ) {
            $property_id = $context->self . '::$' . $prop_name;
        }

        if ($tracks_taints) {
            self::taintProperty(
                $statements_analyzer,
                $stmt,
                $property_id,
                $prop_name,
                $class_storage,
                $assignment_value_type,
                $context,
            );
        }

        if (!$codebase->propertyExists(
            $property_id,
            false,
            $statements_analyzer,
            $context,
            new CodeLocation($statements_analyzer, $stmt),
        )
        // when property existence is asserted by a plugin it doesn't necessarily has storage
        || $codebase->properties->findStorage($property_id)?->is_static === true
        ) {
            // __set() is checked as a call
            if (!$has_magic_setter) {
                self::checkDynamicPropertyWrite($statements_analyzer, $stmt, $property_id, $class_storage, $context);
            }

            // a property that isset() or property_exists() found is there, declared or not
            $property_var_id = ExpressionIdentifier::getExtendedVarId($stmt, $context->self, $statements_analyzer);

            if ($property_var_id !== null && $context->hasFoundProperty($property_var_id)) {
                return null;
            }

            PropertyAccessAnalyzer::reportUndefinedProperty(
                $statements_analyzer,
                $stmt,
                $property_id,
                true,
                $stmt->var instanceof PhpParser\Node\Expr\Variable && $stmt->var->name === 'this',
                $has_magic_setter,
            );

            // under several possible names, the value is checked against the properties declared among them
            if (!$has_magic_setter || $var_id === null) {
                return null;
            }

            return new AssignedProperty(
                Type::getMixed(),
                $property_id,
                $assignment_value_type,
                true,
                self::getMagicReadType($codebase, $class_storage, $assignment_value_type) ?? $assignment_value_type,
            );
        }

        if ($codebase->store_node_types
            && !$context->collect_initializations
            && $possible_name_arg === null
        ) {
            $codebase->analyzer->addNodeReference(
                $statements_analyzer->getFilePath(),
                $stmt->name,
                $property_id,
            );
        }

        if (!$override_property_visibility) {
            if (ClassLikeAnalyzer::checkPropertyVisibility(
                $property_id,
                $context,
                $statements_analyzer,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
                true,
                true,
            ) === false) {
                return null;
            }
        }

        $declaring_property_class = (string)$codebase->properties->getDeclaringClassForProperty(
            $property_id,
            false,
        );

        if ($possible_name_arg === null) {
            PropertyAccessAnalyzer::handleRename($statements_analyzer, $stmt, $declaring_property_class, $prop_name);
        }

        $declaring_class_storage = $codebase->classlike_storage_provider->get($declaring_property_class);

        $property_storage = $declaring_class_storage->properties[$prop_name] ?? null;

        // a promoted property is initialized from its own parameter, which is not a use of it
        if ($property_storage !== null && $stmt->getAttribute('promoted_parameter') !== true) {
            PropertyAccessAnalyzer::checkDeprecation(
                $statements_analyzer,
                $stmt,
                $prop_name,
                $declaring_class_storage,
            );

            PropertyAccessAnalyzer::checkDeclaredProperty(
                $statements_analyzer,
                $stmt,
                $context,
                $prop_name,
                $property_id,
                $declaring_class_storage,
                true,
            );
        }

        if ($property_storage !== null) {
            if (self::trackPropertyImpurity(
                $statements_analyzer,
                $stmt,
                $property_id,
                $property_storage,
                $declaring_class_storage,
                $context,
                $lhs_var_id,
                $modifies_value,
            )) {
                $stmt->setAttribute(self::WRITE_CHARGED, true);
            }

            if ($property_storage->getter_method) {
                $getter_id = $lhs_var_id . '->' . $property_storage->getter_method . '()';

                unset($context->vars_in_scope[$getter_id]);
            }
        }

        // the set hook may be the one of another interface than the get hook
        $set_hook_interface = $property_storage !== null && $property_storage->hook_set === null
            ? PropertyAccessAnalyzer::findInterfaceWithInheritedHook($codebase, $class_storage, $prop_name, true)
            : null;

        $class_property_type = $codebase->properties->getPropertyType(
            $set_hook_interface !== null ? $set_hook_interface . '::$' . $prop_name : $property_id,
            true,
            $statements_analyzer,
            $context,
        );

        if (!$class_property_type || ($property_storage !== null && !$property_storage->type_location)) {
            $class_property_type ??= Type::getMixed();

            $source_analyzer = $statements_analyzer->getSource()->getSource();

            if ($lhs_var_id === '$this'
                && $source_analyzer instanceof ClassAnalyzer
            ) {
                $source_analyzer->inferred_property_types[$prop_name] = Type::combineUnionTypes(
                    $assignment_value_type,
                    $source_analyzer->inferred_property_types[$prop_name] ?? null,
                );
            }
        }

        if (!$class_property_type->isMixed()) {
            $class_property_type = AtomicPropertyFetchAnalyzer::expandSelfAndStatic(
                $codebase,
                $class_property_type,
                $declaring_class_storage,
                $property_id,
                $lhs_type_part,
                $class_storage->final,
            );

            $class_property_type = Methods::localizeType(
                $codebase,
                $class_property_type,
                $fq_class_name,
                $declaring_property_class,
            );

            $class_property_type = self::localizeWrittenType(
                $statements_analyzer,
                $context,
                $class_property_type,
                $lhs_var_id,
                $lhs_type_part,
                $fq_class_name,
                $class_storage,
                $declaring_class_storage,
            );

            $assignment_value_type = Methods::localizeType(
                $codebase,
                $assignment_value_type,
                $fq_class_name,
                $declaring_property_class,
            );

            if (!$class_property_type->hasMixed() && $assignment_value_type->hasMixed()) {
                $issue_location = new CodeLocation($statements_analyzer, $stmt);
                $origin_location = $statements_analyzer->variable_use_graph?->getOriginLocation(
                    $assignment_value_type,
                    $issue_location,
                );

                $message = $var_id
                    ? 'Unable to determine the type that ' . $var_id . ' is being assigned to'
                    : 'Unable to determine the type of this assignment';

                if ($origin_location && $origin_location->getLineNumber() === $stmt->getLine()) {
                    $origin_location = null;
                }

                IssueBuffer::maybeAdd(
                    new MixedAssignment(
                        $message,
                        $issue_location,
                        $origin_location,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        // outside the hooks of a property, a write goes through its set hook and a read through its get hook: the
        // property is not the value assigned
        $uses_hooks = $property_storage !== null
            && ($property_storage->hook_set !== null || $property_storage->hook_get !== null)
            && !Properties::isInHookOf($statements_analyzer, $declaring_property_class, $prop_name);
        $set_hook_write = $interface_setter
            || $set_hook_interface !== null
            || ($uses_hooks && $property_storage->hook_set !== null);
        $get_hook_read = $uses_hooks && $property_storage->hook_get !== null;

        $read_type = null;
        if (($set_hook_write || $get_hook_read)
            && $property_storage !== null
            && ($property_storage->hook_get !== null || !$interface_setter)
        ) {
            $read_type = $codebase->properties->getPropertyType($property_id, false, $statements_analyzer, $context)
                ?? Type::getMixed();
            $read_type = AtomicPropertyFetchAnalyzer::expandSelfAndStatic(
                $codebase,
                $read_type,
                $declaring_class_storage,
                $property_id,
                $lhs_type_part,
                $class_storage->final,
            );
            $read_type = Methods::localizeType($codebase, $read_type, $fq_class_name, $declaring_property_class);
            $read_type_part = self::withTypeArguments($lhs_type_part, $class_storage);
            if ($read_type_part !== null) {
                $read_type = AtomicPropertyFetchAnalyzer::localizePropertyType(
                    $codebase,
                    $read_type,
                    $read_type_part,
                    $class_storage,
                    $declaring_class_storage,
                    null,
                );
            }
        }

        return new AssignedProperty(
            $class_property_type,
            $property_id,
            $assignment_value_type,
            $set_hook_write,
            $read_type,
            $property_storage?->signature_type,
            $get_hook_read,
        );
    }

    /**
     * Whether the property is virtual with only a get hook: it has no value to write
     *
     * @psalm-capabilities read-props
     */
    private static function isReadOnlyVirtualProperty(
        PropertyStorage $property_storage,
        ClassLikeStorage $class_storage,
    ): bool {
        return $property_storage->is_virtual
            && $property_storage->hook_get !== null
            && $property_storage->hook_set === null
            && !$property_storage->is_abstract
            && !$class_storage->is_interface;
    }

    /**
     * Whether a write from here could reach the property of a mixin directly. The `__set()` of the class writes
     * something else than a property of the mixin that is static, readonly, virtual without a set hook or not visible.
     */
    private static function isWritableMixinProperty(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Context $context,
        ClassLikeStorage $mixin_storage,
        string $prop_name,
    ): bool {
        if (isset($mixin_storage->pseudo_property_set_types['$' . $prop_name])) {
            return true;
        }

        $codebase = $statements_analyzer->codebase;
        $property_id = $mixin_storage->name . '::$' . $prop_name;

        if (!$codebase->propertyExists($property_id, false, $statements_analyzer, $context)) {
            return false;
        }

        $property_storage = $codebase->properties->findStorage($property_id);

        return ($property_storage === null
                || (!$property_storage->is_static
                    && !$property_storage->readonly
                    && !self::isReadOnlyVirtualProperty($property_storage, $mixin_storage)))
            && ClassLikeAnalyzer::checkPropertyVisibility(
                $property_id,
                $context,
                $statements_analyzer,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
                false,
                true,
            ) === true;
    }

    /**
     * The type of a stdClass once a property is assigned: its object shape records the property, as `(object) [...]`
     * records the items it is cast from. A shape it starts isn't sealed: the object may hold other properties.
     *
     * @psalm-mutation-free
     */
    private static function addPropertyToStdClassShape(
        Union $object_type,
        string $prop_name,
        Union $assigned_type,
    ): Union {
        $atomic_types = [];
        $changed = false;

        foreach ($object_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TObjectWithProperties
                && !isset($atomic->properties[$prop_name])
                && self::isShapeOfAStdClass($atomic)
            ) {
                $properties = $atomic->properties;
                $properties[$prop_name] = $assigned_type;
                $atomic = $atomic->setProperties($properties);
                $changed = true;
            } elseif ($atomic::class === TNamedObject::class
                && strtolower($atomic->value) === 'stdclass'
                && !$atomic->extra_types
            ) {
                $atomic = new TObjectWithProperties(
                    [$prop_name => $assigned_type],
                    [],
                    ['stdclass' => new TNamedObject($atomic->value)],
                );
                $changed = true;
            }

            $atomic_types[] = $atomic;
        }

        return $changed ? $object_type->setTypes($atomic_types) : $object_type;
    }

    /**
     * @psalm-mutation-free
     */
    private static function isShapeOfAStdClass(TObjectWithProperties $shape): bool
    {
        return array_any(
            $shape->getIntersectionTypes(),
            static fn(Atomic $type): bool => $type instanceof TNamedObject && strtolower($type->value) === 'stdclass',
        );
    }

    /**
     * An object that takes any property (stdClass, SimpleXMLElement, `object`) isn't checked: it holds the value under
     * the name of the property
     *
     * @param non-falsy-string|null $var_id
     */
    private static function analyzeUniversalObjectAssignment(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Context $context,
        TObject|TNamedObject $lhs_type_part,
        string $prop_name,
        ?string $var_id,
        Union $assignment_value_type,
        ?string $lhs_var_id,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if ($var_id) {
            if (($lhs_type_part instanceof TNamedObject
                    && strtolower($lhs_type_part->value) === 'stdclass')
                || ($lhs_type_part instanceof TObjectWithProperties
                    && (isset($lhs_type_part->properties[$prop_name])
                        // a shape of `(object) [...]` describes a stdClass, which holds any property as assigned
                        || self::isShapeOfAStdClass($lhs_type_part)))
            ) {
                $context->vars_in_scope[$var_id] = $assignment_value_type;
            } else {
                $context->vars_in_scope[$var_id] = Type::getMixed();
            }
        }

        // the object holds the value under the name of the property, as an array does under a key
        $graph = $statements_analyzer->getDataFlowGraphWithSuppressed();
        if ($graph
            && $lhs_var_id !== null
            && $lhs_var_id !== '$this'
            && isset($context->vars_in_scope[$lhs_var_id])
            && $assignment_value_type->parent_nodes !== []
        ) {
            $object_type = $context->vars_in_scope[$lhs_var_id];
            $object_node = DataFlowNode::getForAssignment(
                $lhs_var_id,
                new CodeLocation($statements_analyzer, $stmt->var),
            );
            $graph->addNode($object_node);

            foreach ($object_type->parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $object_node, '=');
            }

            self::addAssignedValuePaths(
                $codebase,
                $graph,
                $assignment_value_type,
                $object_node,
                0,
                0,
                'arrayvalue-assignment-\'' . $prop_name . '\'',
            );

            $context->vars_in_scope[$lhs_var_id] = $object_type->setParentNodes(
                [$object_node->id => $object_node],
            );
        }
    }

    /**
     * @param ClassLikeStorage $class_storage the class that documents the property: the one of the object, or its mixin
     * @param ClassLikeStorage $object_storage the class of the object, whose `__get()` PHP calls
     * @param Union $set_type what `@property` or `@property-write` declares the property to take
     */
    private static function getAssignedPseudoProperty(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $fq_class_name,
        string $prop_name,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $object_storage,
        Union $set_type,
        Union $assignment_value_type,
        ?string $lhs_var_id,
        TNamedObject $lhs_type_part,
    ): AssignedProperty {
        $codebase = $statements_analyzer->codebase;

        $class_property_type = TypeExpander::expandUnion(
            $codebase,
            $set_type,
            $fq_class_name,
            $fq_class_name,
            $class_storage->parent_class,
        );

        $class_property_type = self::localizeWrittenType(
            $statements_analyzer,
            $context,
            $class_property_type,
            $lhs_var_id,
            $lhs_type_part,
            $fq_class_name,
            $class_storage,
            $class_storage,
        );

        // a value the property can't be read as isn't what a read gives: `__set()` stored something else
        $read_type = null;
        if (isset($class_storage->pseudo_property_get_types['$' . $prop_name])) {
            $declared_read_type = AtomicPropertyFetchAnalyzer::getPseudoPropertyReadType(
                $codebase,
                $class_storage,
                $prop_name,
                $lhs_type_part,
                null,
            );

            if (!UnionTypeComparator::isContainedBy(
                $codebase,
                $assignment_value_type,
                $declared_read_type,
            )) {
                $read_type = $declared_read_type;
            }
        } else {
            $read_type = self::getMagicReadType($codebase, $object_storage, $assignment_value_type);
        }

        return new AssignedProperty(
            $class_property_type,
            $fq_class_name . '::$' . $prop_name,
            $assignment_value_type,
            $read_type !== null,
            $read_type,
        );
    }

    /**
     * What `__get()` returns for a property that `__set()` was given $value_type for, null if it can return that value,
     * or a part of it: the docblock of `__get()` may only be incomplete then
     */
    private static function getMagicReadType(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        Union $value_type,
    ): ?Union {
        // PHP creates the property if there is no `__set()`, and `__set()` may do so: it is then read without `__get()`
        if (!isset($class_storage->declaring_method_ids['__get'], $class_storage->declaring_method_ids['__set'])
            || $class_storage->hasAttributeIncludingParents('AllowDynamicProperties', $codebase)
        ) {
            return null;
        }

        $get_method_id = new MethodIdentifier($class_storage->name, '__get');
        $self_class = $class_storage->name;
        $read_type = $codebase->methods->getMethodReturnType($codebase, $get_method_id, $self_class);

        if ($read_type === null || $read_type->isVoid() || $read_type->isNever()) {
            return null;
        }

        $template_collector = new TemplateTypeCollector(true);
        $template_collector->traverse($read_type);

        if ($template_collector->getTemplateTypes() !== []) {
            return null;
        }

        $read_type = TypeExpander::expandUnion(
            $codebase,
            $read_type,
            $self_class,
            $class_storage->name,
            $codebase->methods->getParentClassInSignature($get_method_id),
        );

        return UnionTypeComparator::isContainedBy($codebase, $value_type, $read_type)
            || UnionTypeComparator::canBeContainedBy(
                $codebase,
                $value_type,
                $read_type,
                ignore_null: true,
                coerced_parts_match: true,
            ) ? null : $read_type;
    }

    /**
     * What a property of a native type holds once $value_type is assigned to it: PHP converts an int to the float
     * the property is declared as, also with strict_types
     */
    public static function getStoredType(Codebase $codebase, Union $value_type, ?Union $native_type): Union
    {
        if ($native_type === null || !$native_type->hasFloat() || $native_type->hasInt()) {
            return $value_type;
        }

        [$other_types, $floats] = self::splitInts($codebase, $value_type);

        return $floats === []
            ? $value_type
            : $value_type->setTypes(TypeCombiner::combine([...$other_types, ...$floats], $codebase)->getAtomicTypes());
    }

    /**
     * @return array{list<Atomic>, list<Atomic>} the types that aren't ints, and the floats the ints are converted to
     */
    private static function splitInts(Codebase $codebase, Union $type): array
    {
        $other_types = [];
        $floats = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TInt) {
                $numbers = CastAnalyzer::castScalarToNumber($codebase, $atomic_type, false);

                if ($numbers === null || $numbers === []) {
                    $numbers = [new TFloat()];
                }

                foreach ($numbers as $number) {
                    $floats[] = $number->setFromDocblock($atomic_type->from_docblock);
                }
            } elseif ($atomic_type instanceof TTemplateParam) {
                [$other_bounds, $bound_floats] = self::splitInts($codebase, $atomic_type->as);

                if ($bound_floats === []) {
                    $other_types[] = $atomic_type;
                } else {
                    $floats = [...$floats, ...$bound_floats];
                    $kept_bounds = [];

                    foreach ($other_bounds as $other_bound) {
                        // a null check removes a plain null, but leaves a template of null
                        if ($other_bound instanceof TNull) {
                            $other_types[] = $other_bound;
                        } else {
                            $kept_bounds[] = $other_bound;
                        }
                    }

                    if ($kept_bounds !== []) {
                        $other_types[] = $atomic_type->replaceAs(new Union($kept_bounds));
                    }
                }
            } else {
                $other_types[] = $atomic_type;
            }
        }

        return [$other_types, $floats];
    }

    public static function getExpandedPropertyType(
        Codebase $codebase,
        string $fq_class_name,
        string $property_name,
        ClassLikeStorage $storage,
    ): ?Union {
        $property_class_name = $codebase->properties->getDeclaringClassForProperty(
            $fq_class_name . '::$' . $property_name,
            true,
        );

        if ($property_class_name === null) {
            return null;
        }

        $property_class_storage = $codebase->classlike_storage_provider->get($property_class_name);

        $property_storage = $property_class_storage->properties[$property_name];

        if (!$property_storage->type) {
            return null;
        }

        $property_type = $property_storage->type;

        $fleshed_out_type = !$property_type->isMixed()
            ? AtomicPropertyFetchAnalyzer::expandSelfAndStatic(
                $codebase,
                $property_type,
                $property_class_storage,
                $fq_class_name . '::$' . $property_name,
                $fq_class_name,
                $storage->final,
            )
            : $property_type;

        if (($property_class_storage->template_types ?? []) === []) {
            return $fleshed_out_type;
        }

        $class_template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $property_class_storage,
            $storage,
            null,
            new TNamedObject($fq_class_name),
            true,
        );

        if ($class_template_params !== null && $class_template_params !== []) {
            $fleshed_out_type = TemplateStandinTypeReplacer::replace(
                $fleshed_out_type,
                new TemplateResult($class_template_params, []),
                $codebase,
                null,
                null,
                null,
            );
        }

        return $fleshed_out_type;
    }

    /**
     * The type of a property of $fq_class_name for a value written to an object of type $lhs_type_part
     */
    private static function localizeWrittenType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Union $property_type,
        ?string $lhs_var_id,
        TNamedObject $lhs_type_part,
        string $fq_class_name,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $declaring_class_storage,
    ): Union {
        $localizing_type_part = self::getLocalizingTypePart(
            $statements_analyzer,
            $context,
            $lhs_var_id,
            $lhs_type_part,
            $fq_class_name,
            $class_storage,
        );

        return $localizing_type_part === null
            ? $property_type
            : AtomicPropertyFetchAnalyzer::localizePropertyType(
                $statements_analyzer->codebase,
                $property_type,
                $localizing_type_part,
                $class_storage,
                $declaring_class_storage,
                true,
            );
    }

    /**
     * The generic type whose template params the property type takes: the object's, or, for `$this` in a method with
     * `@psalm-self-out`, the self-out type's, as the object becomes that type when the method returns, so what the
     * method stores must fit the self-out type rather than the type `$this` had when the method was called
     */
    private static function getLocalizingTypePart(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ?string $lhs_var_id,
        TNamedObject $lhs_type_part,
        string $fq_class_name,
        ClassLikeStorage $class_storage,
    ): ?TGenericObject {
        $source = $statements_analyzer->getSource();

        if ($lhs_var_id === '$this' && $source instanceof MethodAnalyzer) {
            $method_storage = $source->getFunctionLikeStorage($statements_analyzer);

            if ($method_storage instanceof MethodStorage && $method_storage->self_out_type !== null) {
                $self_out_type = TypeExpander::expandUnion(
                    $statements_analyzer->codebase,
                    $method_storage->self_out_type,
                    $context->self,
                    $context->self,
                    $context->parent,
                );

                foreach ($self_out_type->getAtomicTypes() as $self_out_type_part) {
                    if ($self_out_type_part instanceof TGenericObject
                        && strtolower($self_out_type_part->value) === strtolower($fq_class_name)
                    ) {
                        return $self_out_type_part;
                    }
                }
            }
        }

        return self::withTypeArguments($lhs_type_part, $class_storage);
    }

    /**
     * The object with its type arguments: an object without them has the bounds of its own class's templates, in terms
     * of which it extends the class declaring the property
     *
     * @psalm-pure
     */
    private static function withTypeArguments(
        TNamedObject $lhs_type_part,
        ClassLikeStorage $class_storage,
    ): ?TGenericObject {
        if ($lhs_type_part instanceof TGenericObject) {
            return $lhs_type_part;
        }

        $template_types = $class_storage->getClassTemplateTypes();

        return $template_types !== [] ? new TGenericObject($lhs_type_part->value, $template_types) : null;
    }

    /**
     * Whether `@property` or `@property-write` declares the property and the class needs no `__set()` for it
     *
     * @psalm-capabilities read-props
     */
    private static function hasPseudoPropertyWithoutMagicSetter(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $prop_name,
    ): bool {
        return isset($class_storage->pseudo_property_set_types['$' . $prop_name])
            && PropertyAccessAnalyzer::hasPseudoPropertiesWithoutMagicMethod($codebase, $class_storage);
    }

    /** @psalm-capabilities read-props */
    private static function canReanalyzeAssignmentValue(Expr $expr): bool
    {
        if ($expr instanceof Expr\Closure) {
            foreach ($expr->uses as $use) {
                if ($use->byRef) {
                    return false;
                }
            }

            return true;
        }

        return $expr instanceof Expr\ArrowFunction
            || self::isSideEffectFreePath($expr)
            || self::isSideEffectFreeLiteral($expr);
    }

    /**
     * A variable, a static property with a plain class and property name, or a chain of properties with identifier
     * names and array items on it, whose keys are literals or such paths themselves
     *
     * @psalm-capabilities read-props
     */
    private static function isSideEffectFreePath(Expr $expr): bool
    {
        if ($expr instanceof Expr\Variable) {
            return is_string($expr->name);
        }

        if ($expr instanceof Expr\PropertyFetch) {
            return $expr->name instanceof PhpParser\Node\Identifier && self::isSideEffectFreePath($expr->var);
        }

        if ($expr instanceof Expr\ArrayDimFetch) {
            return ($expr->dim instanceof PhpParser\Node\Scalar\String_
                    || $expr->dim instanceof PhpParser\Node\Scalar\Int_
                    || ($expr->dim !== null && self::isSideEffectFreePath($expr->dim)))
                && self::isSideEffectFreePath($expr->var);
        }

        if ($expr instanceof Expr\StaticPropertyFetch) {
            return $expr->class instanceof PhpParser\Node\Name
                && $expr->name instanceof PhpParser\Node\VarLikeIdentifier;
        }

        return false;
    }

    /**
     * Whether analysing the expression again cannot change anything: a string, a number, a constant, or an array
     * or a concatenation made of those only. The values of an array may also be closures that do not capture by
     * reference, and arrow functions
     *
     * @psalm-capabilities read-props
     */
    private static function isSideEffectFreeLiteral(Expr $expr): bool
    {
        if ($expr instanceof Expr\BinaryOp\Concat) {
            return self::isSideEffectFreeLiteral($expr->left) && self::isSideEffectFreeLiteral($expr->right);
        }

        if ($expr instanceof Expr\Array_) {
            foreach ($expr->items as $item) {
                if ($item->unpack
                    || $item->byRef
                    || ($item->key !== null && !self::isSideEffectFreeLiteral($item->key))
                    || !self::canReanalyzeAssignmentValue($item->value)
                ) {
                    return false;
                }
            }

            return true;
        }

        return $expr instanceof PhpParser\Node\Scalar\String_
            || $expr instanceof PhpParser\Node\Scalar\Int_
            || $expr instanceof PhpParser\Node\Scalar\Float_
            || $expr instanceof Expr\ConstFetch;
    }

    /**
     * @param non-falsy-string|null $var_id
     */
    private static function analyzeSetCall(
        ?string $var_id,
        Context $context,
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        TNamedObject $lhs_type_part,
        Expr $name,
        Expr $assignment_value,
    ): void {
        if ($var_id) {
            $context->removeVarFromConflictingClauses(
                $var_id,
                Type::getMixed(),
                $statements_analyzer,
            );

            $context->removePossibleReference($var_id);
        }

        // `__set` is called on this part of the receiver's type only
        $receiver_type = $statements_analyzer->node_data->getType($stmt->var);
        $statements_analyzer->node_data->setType(
            $stmt->var,
            $receiver_type?->setTypes([$lhs_type_part]) ?? new Union([$lhs_type_part]),
        );

        $fake_method_call = new VirtualMethodCall(
            $stmt->var,
            new VirtualIdentifier('__set', $stmt->name->getAttributes()),
            [
                new VirtualArg($name),
                new VirtualArg(
                    $assignment_value,
                ),
            ],
        );

        $property_var_id = ExpressionIdentifier::getExtendedVarId($stmt, $context->self, $statements_analyzer);

        MethodCallAnalyzer::analyze(
            $statements_analyzer,
            $fake_method_call,
            // a property that isset() or property_exists() found is written directly: the call changes nothing
            $property_var_id !== null && $context->hasFoundProperty($property_var_id) ? clone $context : $context,
            false,
        );

        if ($receiver_type !== null) {
            $statements_analyzer->node_data->setType($stmt->var, $receiver_type);
        }
    }
}
