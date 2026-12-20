<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Fetch;

use PhpParser;
use PhpParser\Node\Expr\PropertyFetch;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\NativeClassTaintAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\MethodCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\PropertyAccessAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\UnsetAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\MixinLookup;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\StarProjection;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Issue\ImpurePropertyAssignment;
use Psalm\Issue\ImpurePropertyFetch;
use Psalm\Issue\InaccessibleProperty;
use Psalm\Issue\MissingPropertyType;
use Psalm\Issue\NoInterfaceProperties;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\Scalar\VirtualString;
use Psalm\Node\VirtualArg;
use Psalm\Node\VirtualIdentifier;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_flip;
use function array_intersect_key;
use function array_keys;
use function array_map;
use function count;
use function explode;
use function in_array;
use function strtolower;

/**
 * @internal
 */
final class AtomicPropertyFetchAnalyzer
{
    /**
     * @param array<string> $invalid_fetch_types $invalid_fetch_types
     * @psalm-suppress ComplexMethod Unavoidably complex method.
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        bool $in_assignment,
        ?string $var_id,
        ?string $stmt_var_id,
        Union $stmt_var_type,
        Atomic $lhs_type_part,
        string $prop_name,
        bool &$has_valid_fetch_type,
        array &$invalid_fetch_types,
        bool $is_static_access = false,
        bool &$missing_in_isset = false,
        bool $intersected_with_class = false,
        bool &$has_missing_class = false,
    ): void {
        if ($lhs_type_part instanceof TNull) {
            return;
        }

        if ($lhs_type_part instanceof TMixed) {
            $has_valid_fetch_type = true;

            $property_type = self::getDynamicPropertyType($statements_analyzer, $stmt, $stmt_var_type, $prop_name);

            // a property of a value a loop may not have set yet (isset() in its first pass) is such a value
            if ($lhs_type_part->from_loop_isset) {
                $property_type = Type::getMixed(true)->setParentNodes($property_type->parent_nodes);
            }

            $statements_analyzer->node_data->setType($stmt, $property_type);
            return;
        }

        if ($lhs_type_part instanceof TFalse && $stmt_var_type->ignore_falsable_issues) {
            return;
        }

        if (!$lhs_type_part instanceof TNamedObject && !$lhs_type_part instanceof TObject) {
            // isset(), empty() and ?? give no warning for the property of a value that is not an object, but null
            if ($context->inside_isset) {
                $missing_in_isset = true;
            } else {
                $invalid_fetch_types[] = (string)$lhs_type_part;
            }

            return;
        }

        if ($lhs_type_part instanceof TObjectWithProperties && isset($lhs_type_part->properties[$prop_name])) {
            $has_valid_fetch_type = true;

            $stmt_type = $statements_analyzer->node_data->getType($stmt);

            // an optional property reads as its type or null, the flag must not leak into the read value
            $shape_property_type = $lhs_type_part->properties[$prop_name];
            if ($shape_property_type->possibly_undefined) {
                $shape_property_type = $shape_property_type->getBuilder()
                    ->addType(new TNull())
                    ->freeze()
                    ->setPossiblyUndefined(false);
            }

            $statements_analyzer->node_data->setType(
                $stmt,
                Type::combineUnionTypes(
                    TypeExpander::expandUnion(
                        $statements_analyzer->codebase,
                        $shape_property_type,
                        null,
                        null,
                        null,
                        true,
                        true,
                        false,
                        true,
                        false,
                        true,
                    ),
                    $stmt_type,
                ),
            );

            return;
        }

        $intersection_types = [];
        if (!$lhs_type_part instanceof TObject) {
            $intersection_types = $lhs_type_part->getIntersectionTypes();
        }

        // stdClass and SimpleXMLElement are special cases where we cannot infer the return types
        // but we don't want to throw an error
        // Hack has a similar issue: https://github.com/facebook/hhvm/issues/5164
        if ($lhs_type_part instanceof TObject
            || (
                $statements_analyzer->codebase->classlikes->isUniversalObjectCrate(
                    $lhs_type_part->value,
                    $prop_name,
                )
                && $intersection_types === []
            )
        ) {
            $has_valid_fetch_type = true;

            $statements_analyzer->node_data->setType(
                $stmt,
                self::getDynamicPropertyType($statements_analyzer, $stmt, $stmt_var_type, $prop_name),
            );

            if (UnsetAnalyzer::writesFetchedProperty($context, $stmt, null)
                && (!MethodCallPurityAnalyzer::receiverAllowsInternalMutations($statements_analyzer, $stmt->var)
                    || MethodCallPurityAnalyzer::isFromGlobalState($statements_analyzer, $stmt->var))
            ) {
                $statements_analyzer->signalMutation(
                    $stmt_var_id === '$this'
                        ? Capabilities::WRITE_THIS_PROPS
                        : Capabilities::WRITE_PROPS,
                    $context,
                    'unsetting a property on a mutable object',
                    ImpurePropertyAssignment::class,
                    $stmt,
                );
            }

            return;
        }

        if (ExpressionAnalyzer::isMock($lhs_type_part->value)) {
            $has_valid_fetch_type = true;
            $statements_analyzer->node_data->setType($stmt, Type::getMixed());
            return;
        }

        $fq_class_name = $lhs_type_part->value;

        $override_property_visibility = false;

        $has_magic_getter = false;

        $class_exists = false;

        $codebase = $statements_analyzer->codebase;

        if (!$codebase->classExists($lhs_type_part->value, null, $context)
            && !$codebase->classlikes->enumExists($lhs_type_part->value, null, $context)
        ) {
            $interface_exists = false;
            $property_var_id = ExpressionIdentifier::getExtendedVarId($stmt, $context->self, $statements_analyzer);

            $has_missing_class = self::handleNonExistentClass(
                $statements_analyzer,
                $codebase,
                $stmt,
                $lhs_type_part,
                $prop_name,
                $intersection_types,
                $class_exists,
                $interface_exists,
                $fq_class_name,
                $override_property_visibility,
                $context,
                $intersected_with_class,
                $property_var_id !== null && $context->hasFoundProperty($property_var_id),
            );

            if (!$class_exists && !$interface_exists) {
                $has_valid_fetch_type = $has_valid_fetch_type
                    || $context->isPhantomClass($lhs_type_part->value)
                    || PropertyAccessAnalyzer::intersectsWithPhantomClass($context, $intersection_types);

                return;
            }
        } else {
            $class_exists = true;
        }

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

        $config = $statements_analyzer->getProjectAnalyzer()->getConfig();

        $property_id = $fq_class_name . '::$' . $prop_name;

        if ($class_storage->is_enum || in_array('UnitEnum', $codebase->getParentInterfaces($fq_class_name), true)) {
            // only BackedEnum declares value: a pure enum may implement an interface that extends only UnitEnum
            if ($prop_name === 'value'
                && !$class_storage->is_enum
                && self::isBackedEnumInterface($codebase, $lhs_type_part)
            ) {
                $has_valid_fetch_type = true;
                $statements_analyzer->node_data->setType(
                    $stmt,
                    self::combineWithTypeOfEarlierParts(
                        $statements_analyzer,
                        $stmt,
                        new Union([
                            new TString(),
                            new TInt(),
                        ]),
                    ),
                );
            } elseif ($prop_name === 'value' && $class_storage->enum_type !== null && $class_storage->enum_cases) {
                $has_valid_fetch_type = true;
                self::handleEnumValue($statements_analyzer, $stmt, $stmt_var_type, $class_storage, $lhs_type_part);
            } elseif ($prop_name === 'name') {
                $has_valid_fetch_type = true;
                self::handleEnumName($statements_analyzer, $stmt, $stmt_var_type, $class_storage, $lhs_type_part);
            } elseif (($shape = self::findShapeWithProperty($lhs_type_part, $prop_name)) !== null) {
                self::analyze(
                    $statements_analyzer,
                    $stmt,
                    $context,
                    $in_assignment,
                    $var_id,
                    $stmt_var_id,
                    $stmt_var_type,
                    $shape,
                    $prop_name,
                    $has_valid_fetch_type,
                    $invalid_fetch_types,
                    $is_static_access,
                );
            } else {
                self::handleNonExistentProperty(
                    $statements_analyzer,
                    $codebase,
                    $stmt,
                    $context,
                    $config,
                    $class_storage,
                    $prop_name,
                    $lhs_type_part,
                    $fq_class_name,
                    $property_id,
                    $in_assignment,
                    $stmt_var_id,
                    $has_magic_getter,
                    $var_id,
                    $has_valid_fetch_type,
                    $missing_in_isset,
                );
            }

            return;
        }

        $naive_property_exists = $codebase->propertyExists(
            $property_id,
            !$in_assignment,
            $statements_analyzer,
            $context,
            $codebase->collect_locations ? new CodeLocation($statements_analyzer, $stmt) : null,
        );

        // add method before changing fq_class_name
        $get_method_id = new MethodIdentifier($fq_class_name, '__get');

        // outside the class a property that isn't accessible is read through __get(), which the mixins of the class
        // document, as they do for a property the class doesn't have
        $inaccessible_property_read_by_getter = $naive_property_exists
            && isset($class_storage->declaring_method_ids['__get'])
            && PropertyAccessAnalyzer::isInaccessibleFromOutside(
                $statements_analyzer,
                $stmt,
                $context,
                $property_id,
                $fq_class_name,
                $stmt_var_id,
                false,
            );

        // a private property of the current class is the one read on its child, whatever the child is intersected with
        $is_property_of_self_on_child = !$naive_property_exists
            && PropertyAccessAnalyzer::isPropertyOfSelfOnChild(
                $statements_analyzer,
                $stmt,
                $context,
                $fq_class_name,
                $prop_name,
                false,
            );

        if ((!$naive_property_exists && !$is_property_of_self_on_child) || $inaccessible_property_read_by_getter) {
            // Resolve explicit shape properties before consulting other class-like types.
            // Keep final classes closed unless they provide a magic getter.
            if ($intersection_types !== []
                && (!$class_storage->final || $codebase->methods->methodExists($codebase, $get_method_id))
            ) {
                foreach ($intersection_types as $intersection_type) {
                    if (!$intersection_type instanceof TObjectWithProperties
                        || !isset($intersection_type->properties[$prop_name])
                    ) {
                        continue;
                    }

                    self::analyze(
                        $statements_analyzer,
                        $stmt,
                        $context,
                        $in_assignment,
                        $var_id,
                        $stmt_var_id,
                        $stmt_var_type,
                        $intersection_type,
                        $prop_name,
                        $has_valid_fetch_type,
                        $invalid_fetch_types,
                        $is_static_access,
                    );

                    // the shape only narrows the type: taint flows through the class's own property
                    $shape_type = $statements_analyzer->node_data->getType($stmt);

                    if ($shape_type) {
                        self::processTaints(
                            $statements_analyzer,
                            $stmt,
                            $shape_type,
                            $property_id,
                            $class_storage,
                            $in_assignment,
                            $context,
                        );

                        $statements_analyzer->node_data->setType($stmt, $shape_type);
                    }

                    return;
                }
            }

            $matched_mixin = false;

            // a `@property` of the class wins over its mixins
            if (!isset($class_storage->pseudo_property_get_types['$' . $prop_name])) {
                // a mixin's `@property` is read through the __get() of the class, or of the mixin for an interface
                $is_interface = $class_storage->is_interface;
                $has_magic_get = isset($class_storage->declaring_method_ids['__get']);

                $mixin = MixinLookup::findMember(
                    $codebase,
                    $class_storage,
                    $lhs_type_part,
                    static fn(ClassLikeStorage $mixin_storage): bool => $codebase->propertyExists(
                        $mixin_storage->name . '::$' . $prop_name,
                        !$in_assignment,
                        $statements_analyzer,
                        $context,
                        $codebase->collect_locations
                            ? new CodeLocation($statements_analyzer, $stmt)
                            : null,
                    ) || (isset($mixin_storage->pseudo_property_get_types['$' . $prop_name])
                        && ($is_interface ? isset($mixin_storage->declaring_method_ids['__get']) : $has_magic_get)),
                );

                if ($mixin !== null) {
                    $matched_mixin = true;

                    if ($class_storage->is_interface) {
                        $get_method_id = new MethodIdentifier($mixin['storage']->name, '__get');
                    }

                    ['type' => $lhs_type_part, 'storage' => $class_storage] = $mixin;
                    $fq_class_name = $class_storage->name;
                    $property_id = $fq_class_name . '::$' . $prop_name;
                    $naive_property_exists = !isset($class_storage->pseudo_property_get_types['$' . $prop_name]);
                }
            }

            // a `@property` the class reads through its own __get() wins over the types it is intersected with,
            // except over a hooked property of an interface, which is a real property of the object
            $class_reads_pseudo_property = isset($class_storage->pseudo_property_get_types['$' . $prop_name])
                && isset($class_storage->declaring_method_ids['__get'])
                && self::findInterfaceWithPropertyHook($codebase, $lhs_type_part, $prop_name, false) === null;

            if (!$matched_mixin
                && !$class_reads_pseudo_property
                && $intersection_types !== []
                && !$class_storage->final
            ) {
                // $has_valid_fetch_type may already be true for another type of the union
                $intersection_has_property = false;

                foreach ($intersection_types as $intersection_type) {
                    $part_is_missing = false;
                    $part_with_siblings = self::withSiblingParts(
                        $codebase,
                        $lhs_type_part,
                        $intersection_types,
                        $intersection_type,
                    );

                    // an interface of enums has no properties, so another part of the intersection answers for it
                    if ($part_with_siblings !== $intersection_type
                        && $part_with_siblings instanceof TNamedObject
                        && self::anotherIntersectionPartMayHaveProperty($codebase, $part_with_siblings, $prop_name)
                    ) {
                        continue;
                    }

                    self::analyze(
                        $statements_analyzer,
                        $stmt,
                        $context,
                        $in_assignment,
                        $var_id,
                        $stmt_var_id,
                        $stmt_var_type,
                        $part_with_siblings,
                        $prop_name,
                        $intersection_has_property,
                        $invalid_fetch_types,
                        $is_static_access,
                        $missing_in_isset,
                        $class_exists,
                        $part_is_missing,
                    );

                    if ($intersection_has_property) {
                        $has_valid_fetch_type = true;
                        $has_missing_class = false;

                        return;
                    }

                    $has_missing_class = $has_missing_class || $part_is_missing;
                }

                // the missing class may have the property
                if ($has_missing_class) {
                    return;
                }
            }
        }

        $declaring_property_class = $codebase->properties->getDeclaringClassForProperty(
            $property_id,
            true,
            $statements_analyzer,
        );

        if (self::propertyFetchCanBeAnalyzed(
            $statements_analyzer,
            $codebase,
            $stmt,
            $context,
            $fq_class_name,
            $prop_name,
            $lhs_type_part,
            $property_id,
            $has_magic_getter,
            $stmt_var_id,
            $naive_property_exists,
            $is_property_of_self_on_child,
            $override_property_visibility,
            $class_exists,
            $declaring_property_class,
            $class_storage,
            $get_method_id,
            $in_assignment,
            $has_valid_fetch_type,
        ) === false) {
            return;
        }

        if ($codebase->store_node_types
            && !$context->collect_initializations
        ) {
            $codebase->analyzer->addNodeReference(
                $statements_analyzer->getFilePath(),
                $stmt->name,
                $property_id,
            );
        }

        if ($is_property_of_self_on_child) {
            $property_id = $context->self . '::$' . $prop_name;
        } elseif (!$naive_property_exists
            || (!$is_static_access
                // when property existence is asserted by a plugin it doesn't necessarily has storage
                && $codebase->properties->hasStorage($property_id)
                && $codebase->properties->getStorage($property_id)->is_static
            )
        ) {
            self::handleNonExistentProperty(
                $statements_analyzer,
                $codebase,
                $stmt,
                $context,
                $config,
                $class_storage,
                $prop_name,
                $lhs_type_part,
                $declaring_property_class,
                $property_id,
                $in_assignment,
                $stmt_var_id,
                $has_magic_getter,
                $var_id,
                $has_valid_fetch_type,
                $missing_in_isset,
            );

            return;
        }

        if (!$override_property_visibility) {
            if (ClassLikeAnalyzer::checkPropertyVisibility(
                $property_id,
                $context,
                $statements_analyzer,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
            ) === false) {
                return;
            }

            // unsetting a property is a write, so the set visibility applies
            if (UnsetAnalyzer::writesFetchedProperty(
                $context,
                $stmt,
                $codebase->properties->hasStorage($property_id)
                    ? $codebase->properties->getStorage($property_id)->type
                    : null,
            )
                && ClassLikeAnalyzer::checkPropertyVisibility(
                    $property_id,
                    $context,
                    $statements_analyzer,
                    new CodeLocation($statements_analyzer, $stmt),
                    $statements_analyzer->getSuppressedIssues(),
                    true,
                    true,
                ) === false
            ) {
                return;
            }
        }

        // FIXME: the following line look superfluous, but removing it makes
        // Psalm\Tests\PropertyTypeTest::testValidCode with data set "callInParentContext"
        // fail
        $declaring_property_class = $codebase->properties->getDeclaringClassForProperty(
            $property_id,
            true,
            $statements_analyzer,
        );

        if ($declaring_property_class === null) {
            return;
        }

        PropertyAccessAnalyzer::handleRename($statements_analyzer, $stmt, $declaring_property_class, $prop_name);

        $declaring_class_storage = $codebase->classlike_storage_provider->get(
            $declaring_property_class,
        );

        $unset_charged = false;

        $property_storage = $declaring_class_storage->properties[$prop_name] ?? null;

        $is_readonly = $property_storage !== null
            && $property_storage->readonly
            && !$property_storage->allow_private_mutation;

        self::checkWriteOnlyVirtualPropertyRead(
            $statements_analyzer,
            $stmt,
            $property_id,
            $property_storage,
            $declaring_class_storage,
        );

        if ($property_storage !== null) {
            PropertyAccessAnalyzer::checkDeprecation(
                $statements_analyzer,
                $stmt,
                $prop_name,
                $declaring_class_storage,
            );
        }

        PropertyAccessAnalyzer::checkDeclaredProperty(
            $statements_analyzer,
            $stmt,
            $context,
            $prop_name,
            $property_id,
            $declaring_class_storage,
            false,
        );

        if ($property_storage !== null) {
            if (UnsetAnalyzer::writesFetchedProperty($context, $stmt, $property_storage->type)) {
                $unset_charged = InstancePropertyAssignmentAnalyzer::trackPropertyImpurity(
                    $statements_analyzer,
                    $stmt,
                    $property_id,
                    $property_storage,
                    $declaring_class_storage,
                    $context,
                    $stmt_var_id,
                    $stmt->getAttribute(UnsetAnalyzer::TARGET_ATTRIBUTE) !== true,
                );
            }
        }

        $class_property_type = self::getClassPropertyType(
            $statements_analyzer,
            $codebase,
            $config,
            $context,
            $stmt,
            $class_storage,
            $declaring_class_storage,
            $property_id,
            $fq_class_name,
            $prop_name,
            $lhs_type_part,
        );

        if (!$in_assignment) {
            // reading a property through a type variable resolves it via its
            // accumulated bounds (a concrete shape is required here); writes
            // keep the variable so they record bounds instead
            $class_property_type = TypeVariableTracker::resolveTypeVariables($class_property_type, $codebase);
        }

        // a shape the object also has narrows what the property holds (`V&object{x: string}`), before the flags and
        // the taints of the fetch are set on it
        if (!$in_assignment) {
            foreach ($intersection_types as $intersection_type) {
                if ($intersection_type instanceof TObjectWithProperties
                    && isset($intersection_type->properties[$prop_name])
                ) {
                    $class_property_type = (Type::intersectUnionTypes(
                        $class_property_type,
                        $intersection_type->properties[$prop_name],
                        $codebase,
                    ) ?? $class_property_type)->setParentNodes($class_property_type->parent_nodes);
                }
            }
        }

        self::signalFetchMutation(
            $statements_analyzer,
            $stmt,
            $context,
            $stmt_var_id,
            $class_property_type,
            $class_storage,
            $unset_charged,
        );

        self::processTaints(
            $statements_analyzer,
            $stmt,
            $class_property_type,
            $property_id,
            $class_storage,
            $in_assignment,
            $context,
        );

        // PHP reads the property through __get() where it can't read it
        if (!$in_assignment && $property_storage !== null && !$has_magic_getter) {
            $class_property_type = self::addDeclaredSource(
                $statements_analyzer,
                $stmt,
                $class_property_type,
                $class_storage,
                $prop_name,
                $context,
            );
        }

        // a readonly property of an object that can't be replaced keeps its value after a call
        if ($class_storage->isMutationFree()
            || ($is_readonly
                && ($stmt->var instanceof PhpParser\Node\Expr\Variable
                    || $statements_analyzer->node_data->getType($stmt->var)?->has_mutations === false))
        ) {
            $class_property_type = $class_property_type->setProperties([
                'has_mutations' => false,
            ]);
        }

        $stmt_type = $statements_analyzer->node_data->getType($stmt);

        $has_valid_fetch_type = true;
        $statements_analyzer->node_data->setType(
            $stmt,
            Type::combineUnionTypes($class_property_type, $stmt_type),
        );
    }

    public static function checkWriteOnlyVirtualPropertyRead(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        string $property_id,
        ?PropertyStorage $property_storage,
        ClassLikeStorage $declaring_class_storage,
    ): void {
        if ($property_storage !== null
            && $property_storage->is_virtual
            && $property_storage->hook_set !== null
            && $property_storage->hook_get === null
            && !$property_storage->is_abstract
            && !$declaring_class_storage->is_interface
        ) {
            IssueBuffer::maybeAdd(
                new InaccessibleProperty(
                    'Cannot read write-only property ' . $property_id,
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * A dynamic property of an object (a database row, a decoded document), or of a value whose type isn't known,
     * holds what the object holds under that name, as an array does under a key
     */
    public static function getDynamicPropertyType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Union $stmt_var_type,
        string $prop_name,
    ): Union {
        $graph = $statements_analyzer->getDataFlowGraphWithSuppressed();

        if ($graph === null) {
            return Type::getMixed();
        }

        $var_property_id = ExpressionIdentifier::getExtendedVarId($stmt, null, $statements_analyzer)
            ?? '$object->' . $prop_name;

        $property_node = DataFlowNode::getForAssignment(
            $var_property_id,
            new CodeLocation($statements_analyzer, $stmt),
            null,
            self::getNodeLabel($statements_analyzer, $var_property_id),
        );
        $graph->addNode($property_node);

        foreach ($stmt_var_type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $property_node, 'arrayvalue-fetch-\'' . $prop_name . '\'');
        }

        return Type::getMixed()->setParentNodes([$property_node->id => $property_node]);
    }

    private static function propertyFetchCanBeAnalyzed(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        string $fq_class_name,
        string $prop_name,
        TNamedObject $lhs_type_part,
        string &$property_id,
        bool &$has_magic_getter,
        ?string $stmt_var_id,
        bool $naive_property_exists,
        bool $is_property_of_self_on_child,
        bool $override_property_visibility,
        bool $class_exists,
        ?string $declaring_property_class,
        ClassLikeStorage $class_storage,
        MethodIdentifier $get_method_id,
        bool $in_assignment,
        bool &$has_valid_fetch_type,
    ): bool {
        // the private property of the class the code is in is read directly, whatever the child has for __get()
        if (!$is_property_of_self_on_child
            && (!$naive_property_exists
                || PropertyAccessAnalyzer::isInaccessibleFromOutside(
                    $statements_analyzer,
                    $stmt,
                    $context,
                    $property_id,
                    $fq_class_name,
                    $stmt_var_id,
                    false,
                )
            )
            && PropertyAccessAnalyzer::magicMethodExists($statements_analyzer, $stmt, $context, $get_method_id)
        ) {
            $has_magic_getter = true;

            if (isset($class_storage->pseudo_property_get_types['$' . $prop_name])) {
                self::addPseudoPropertyType(
                    $statements_analyzer,
                    $codebase,
                    $stmt,
                    $context,
                    $class_storage,
                    $prop_name,
                    $lhs_type_part,
                    $declaring_property_class,
                    $property_id,
                    $in_assignment,
                    through_magic_getter: true,
                );

                $has_valid_fetch_type = true;

                return false;
            }

            $fake_method_call_type = self::analyzeMagicGetterCall(
                $statements_analyzer,
                $stmt,
                $context,
                $lhs_type_part,
                $prop_name,
            );

            if ($fake_method_call_type) {
                $stmt_type = $statements_analyzer->node_data->getType($stmt);
                $statements_analyzer->node_data->setType(
                    $stmt,
                    self::keepIssetOfMagicPropertyOpen(
                        $context,
                        Type::combineUnionTypes($fake_method_call_type, $stmt_type),
                    ),
                );
            } else {
                $statements_analyzer->node_data->setType($stmt, Type::getMixed());
            }

            /*
             * If we have an explicit list of all allowed magic properties on the class, and we're
             * not in that list, fall through
             */
            if (!($class_storage->hasSealedProperties($codebase->config))
                && !$override_property_visibility
            ) {
                $has_valid_fetch_type = true;

                return false;
            }

            if (!$class_exists) {
                $property_id = $lhs_type_part->value . '::$' . $prop_name;

                PropertyAccessAnalyzer::reportUndefinedProperty(
                    $statements_analyzer,
                    $stmt,
                    $property_id,
                    false,
                    through_magic_method: true,
                );

                return false;
            }
        }

        return true;
    }

    /**
     * What the `__get()` of $lhs_type_part returns for the property $stmt reads, analysed as a call
     */
    public static function analyzeMagicGetterCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        TNamedObject $lhs_type_part,
        string $prop_name,
    ): ?Union {
        // `__get` is called on this part of the receiver's type only
        $receiver_type = $statements_analyzer->node_data->getType($stmt->var);
        $statements_analyzer->node_data->setType(
            $stmt->var,
            $receiver_type?->setTypes([$lhs_type_part]) ?? new Union([$lhs_type_part]),
        );

        $fake_method_call = new VirtualMethodCall(
            $stmt->var,
            new VirtualIdentifier('__get', $stmt->name->getAttributes()),
            [
                new VirtualArg(
                    // the name as written keeps its type (`A::class` is a class-string)
                    $stmt->name instanceof PhpParser\Node\Expr
                        ? $stmt->name
                        : new VirtualString(
                            $prop_name,
                            $stmt->name->getAttributes(),
                        ),
                ),
            ],
        );

        $suppressed_issues = $statements_analyzer->getSuppressedIssues();

        if (!isset($suppressed_issues['InternalMethod'])) {
            $statements_analyzer->addSuppressedIssues(['InternalMethod']);
        }

        $var_id = ExpressionIdentifier::getExtendedVarId($stmt, $context->self, $statements_analyzer);

        MethodCallAnalyzer::analyze(
            $statements_analyzer,
            $fake_method_call,
            // a property that isset() or property_exists() found is read directly: the call changes nothing
            $var_id !== null && $context->hasFoundProperty($var_id) ? clone $context : $context,
            false,
        );

        if ($receiver_type !== null) {
            $statements_analyzer->node_data->setType($stmt->var, $receiver_type);
        }

        if (!isset($suppressed_issues['InternalMethod'])) {
            $statements_analyzer->removeSuppressedIssues(['InternalMethod']);
        }

        return $statements_analyzer->node_data->getType($fake_method_call);
    }

    /**
     * Whether a magic property is set is up to the object (__isset()), not to the type __get() returns
     *
     * @psalm-mutation-free
     */
    private static function keepIssetOfMagicPropertyOpen(Context $context, Union $type): Union
    {
        return $context->inside_isset && !$type->ignore_isset
            ? $type->setProperties(['ignore_isset' => true])
            : $type;
    }

    /**
     * @param bool|null $star_input where a template bound to a `*` of the object is a `*` again as a whole generic
     *                              argument: false for what is read from the object, and `never` for what is assigned
     *                              to the property (true); null for the type of the property with the bound
     */
    public static function localizePropertyType(
        Codebase $codebase,
        Union $class_property_type,
        TGenericObject $lhs_type_part,
        ClassLikeStorage $property_class_storage,
        ClassLikeStorage $property_declaring_class_storage,
        ?bool $star_input,
    ): Union {
        $written_type_part = $lhs_type_part;
        $lhs_type_part = StarProjection::resolveReads($lhs_type_part, $codebase);

        $template_types = CallAnalyzer::getTemplateTypesForCall(
            $codebase,
            $property_declaring_class_storage,
            $property_declaring_class_storage->name,
            $property_class_storage,
            $property_class_storage->template_types ?: [],
        );

        if ($template_types) {
            if ($property_class_storage->template_types) {
                foreach ($lhs_type_part->type_params as $param_offset => $lhs_param_type) {
                    $i = -1;

                    foreach ($property_class_storage->template_types as $calling_param_name => $_) {
                        $i++;

                        if ($i === $param_offset) {
                            $template_types[$calling_param_name][$property_class_storage->name] = $lhs_param_type;
                            break;
                        }
                    }
                }
            }

            // what the class passes to the declaring class (`@extends Base<list<U>>`), with the arguments of the
            // object for its own templates
            $lhs_template_types = [];
            $param_offset = 0;

            foreach ($property_class_storage->template_types ?? [] as $param_name => $_) {
                if (isset($lhs_type_part->type_params[$param_offset])) {
                    $lhs_template_types[$param_name][$property_class_storage->name]
                        = $lhs_type_part->type_params[$param_offset];
                }

                $param_offset++;
            }

            $extended_types = $property_class_storage->template_extended_params;

            // a template of a class in between (`@extends Two<string, W>`) is what the class passes to it
            $extended_template_types = [];

            foreach ($extended_types ?? [] as $extended_class => $extended_class_types) {
                foreach ($extended_class_types as $extended_name => $extended_type) {
                    $extended_template_types[$extended_name][$extended_class] = $extended_type;
                }
            }

            foreach ($template_types as $type_name => $_) {
                if (!isset($extended_types[$property_declaring_class_storage->name][$type_name])) {
                    continue;
                }

                $mapped_type = TypeExpander::expandUnion(
                    $codebase,
                    $extended_types[$property_declaring_class_storage->name][$type_name],
                    $property_class_storage->name,
                    $property_class_storage->name,
                    $property_class_storage->parent_class,
                );

                for ($depth = 0; $depth < 10; $depth++) {
                    $replaced_type = TemplateInferredTypeReplacer::replace(
                        $mapped_type,
                        new TemplateResult([], $extended_template_types),
                        $codebase,
                    );

                    if ($replaced_type->getId() === $mapped_type->getId()) {
                        break;
                    }

                    $mapped_type = $replaced_type;
                }

                $template_types[$type_name][$property_declaring_class_storage->name]
                    = TemplateInferredTypeReplacer::replace(
                        $mapped_type,
                        new TemplateResult([], $lhs_template_types),
                        $codebase,
                    );
            }

            $template_result = new TemplateResult([], $template_types);

            if ($star_input !== null) {
                ClassTemplateParamCollector::markStarBindings(
                    $template_result,
                    $codebase,
                    $property_class_storage,
                    $written_type_part,
                    $template_types,
                );
                $template_result = $template_result->withStarPosition($star_input);
            }

            $class_property_type = TemplateInferredTypeReplacer::replace(
                $class_property_type,
                $template_result,
                $codebase,
            );

            // a new `*` holds the bound of its own class' template
            if ($template_result->star_bindings !== []) {
                $class_property_type = TypeExpander::expandUnion(
                    $codebase,
                    $class_property_type,
                    $property_declaring_class_storage->name,
                    $property_declaring_class_storage->name,
                    $property_declaring_class_storage->parent_class,
                );
            }
        }

        return $class_property_type;
    }

    public static function processTaints(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Union &$type,
        string $property_id,
        ClassLikeStorage $class_storage,
        bool $in_assignment,
        ?Context $context = null,
    ): void {
        if (!$statements_analyzer->data_flow_graph) {
            return;
        }

        $property_id = InheritedMethodTaints::getPropertyIdInBody(
            $statements_analyzer->codebase,
            $context,
            $stmt,
            $property_id,
        );

        if (!$class_storage->specialize_instance) {
            if (!$statements_analyzer->taint_flow_graph || !NativeClassTaintAnalyzer::hasProperties($class_storage)) {
                self::processUnspecialTaints(
                    $statements_analyzer,
                    $stmt,
                    $type,
                    $property_id,
                    $in_assignment,
                );
            }

            if (!$in_assignment) {
                $type = NativeClassTaintAnalyzer::taintPropertyFetch(
                    $statements_analyzer,
                    $stmt,
                    $class_storage,
                    $type,
                );
            }

            return;
        }

        // The assignment node is keyed by location, so a temporary receiver needs only a label.
        $var_id = ExpressionIdentifier::getExtendedVarId(
            $stmt->var,
            null,
            $statements_analyzer,
        ) ?? 'object';

        $var_property_id = ExpressionIdentifier::getExtendedVarId(
            $stmt,
            null,
            $statements_analyzer,
        );

        $var_type = $statements_analyzer->node_data->getType($stmt->var);

        $graph = $statements_analyzer->getDataFlowGraphWithSuppressed();
        if (!$graph) {
            if ($var_type) {
                $statements_analyzer->node_data->setType($stmt->var, $var_type->setParentNodes([]));
            }
            return;
        }

        $var_location = new CodeLocation($statements_analyzer, $stmt->var);
        $property_location = new CodeLocation($statements_analyzer, $stmt);

        $var_node = DataFlowNode::getForAssignment(
            $var_id,
            $var_location,
            null,
            self::getNodeLabel($statements_analyzer, $var_id),
        );

        $graph->addNode($var_node);

        $var_property_id = $var_property_id ?: $var_id . '->$property';

        $property_node = DataFlowNode::getForAssignment(
            $var_property_id,
            $property_location,
            null,
            self::getNodeLabel($statements_analyzer, $var_property_id),
        );

        $graph->addNode($property_node);

        $graph->addPath(
            $var_node,
            $property_node,
            'property-fetch'
                . ($stmt->name instanceof PhpParser\Node\Identifier ? '-' . $stmt->name : ''),
        );

        if ($var_type && $var_type->parent_nodes) {
            foreach ($var_type->parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $var_node, '=');
            }
        }

        $type = $type->setParentNodes([$property_node->id => $property_node], true);
    }

    /**
     * Gives the read $stmt of a property the taints the plugins add to and remove from it, on a node of the read: the
     * type in scope stays without them, as the plugins may give the next read of the property others
     */
    public static function addPluginTaints(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch|PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        Context $context,
    ): void {
        if (!$statements_analyzer->taint_flow_graph
            || !($graph = $statements_analyzer->getDataFlowGraphWithSuppressed())
            || !($type = $statements_analyzer->node_data->getType($stmt))
        ) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $event = new AddRemoveTaintsEvent($stmt, $context, $statements_analyzer, $codebase);

        $added_taints = $codebase->config->eventDispatcher->dispatchAddTaints($event);
        $removed_taints = $codebase->config->eventDispatcher->dispatchRemoveTaints($event);

        if ($added_taints === 0 && $removed_taints === 0) {
            return;
        }

        $var_property_id = ExpressionIdentifier::getExtendedVarId($stmt, null, $statements_analyzer) ?? 'property';

        $read_node = DataFlowNode::getForAssignment(
            $var_property_id . ' read',
            new CodeLocation($statements_analyzer, $stmt),
            null,
            self::getNodeLabel($statements_analyzer, $var_property_id),
        );
        $graph->addNode($read_node);

        foreach ($type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $read_node, '=', $added_taints, $removed_taints);
        }

        $taints = $added_taints & ~$removed_taints;
        if ($taints !== 0 && !$graph instanceof VariableUseGraph) {
            $graph->addSource($read_node->setTaints($taints));
        }

        $statements_analyzer->node_data->setType($stmt, $type->setParentNodes([$read_node->id => $read_node]));
    }

    /**
     * Adds to what a read of the property $prop_name of an object of $class_storage gives the source of the taints the
     * property is a source of (see ClassLikeStorage::$property_taint_sources), in a taint analysis. Like any source,
     * it has only the taints the native type of the property can hold.
     */
    public static function addDeclaredSource(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch|PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        Union $type,
        ?ClassLikeStorage $class_storage,
        string $prop_name,
        Context $context,
    ): Union {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        if ($graph === null || $class_storage === null) {
            return $type;
        }

        $codebase = $statements_analyzer->codebase;
        $self = $context->self;

        // the code of a class reads its own private property on the objects of its children too
        if ($stmt instanceof PhpParser\Node\Expr\PropertyFetch
            && $self !== null
            && $self !== $class_storage->name
            && InheritedMethodTaints::isPrivateIn($codebase, $self, $prop_name)
            && $codebase->classlikes->classExtends($class_storage->name, $self)
        ) {
            $class_storage = $codebase->classlike_storage_provider->get($self);
        }

        $source_taints = $class_storage->property_taint_sources[$prop_name] ?? 0;
        if ($source_taints === 0) {
            return $type;
        }

        $declaring_class = $class_storage->declaring_property_ids[$prop_name] ?? null;
        $property = $declaring_class !== null
            ? $codebase->classlikes->getStorageFor($declaring_class)->properties[$prop_name] ?? null
            : null;

        $taints = $source_taints
            & ~($property?->signature_type?->getTaintsToRemove($codebase->getInputTaints()) ?? 0);
        if ($taints === 0) {
            return $type;
        }

        $taint_source = DataFlowNode::getForTaint(
            $class_storage->name . '::$' . $prop_name,
            new CodeLocation($statements_analyzer, $stmt),
            $taints,
        );
        $graph->addSource($taint_source);

        return $type->addParentNodes([$taint_source->id => $taint_source]);
    }

    /**
     * What the taint traces call the node of $var_id: the temporary variable of the receiver of a nullsafe operator is
     * shown as the code of the receiver. Only the taint graph shows its labels.
     */
    private static function getNodeLabel(StatementsAnalyzer $statements_analyzer, string $var_id): string
    {
        return $statements_analyzer->taint_flow_graph
            ? NullsafeAnalyzer::getDisplayName($var_id, $statements_analyzer->getFilePath())
            : $var_id;
    }

    public static function processUnspecialTaints(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Union &$type,
        string $property_id,
        bool $in_assignment,
    ): void {
        if (!$statements_analyzer->data_flow_graph) {
            return;
        }

        $data_flow_graph = $statements_analyzer->data_flow_graph;

        $var_property_id = ExpressionIdentifier::getExtendedVarId(
            $stmt,
            null,
            $statements_analyzer,
        );

        $property_location = new CodeLocation($statements_analyzer, $stmt);

        $var_property_id = $var_property_id ?: $property_id;

        $localized_property_node = DataFlowNode::getForAssignment(
            $var_property_id,
            $property_location,
            null,
            self::getNodeLabel($statements_analyzer, $var_property_id),
        );

        $data_flow_graph->addNode($localized_property_node);

        $property_node = DataFlowNode::getForPropertyFetch(
            $property_id,
            null,
        );

        $data_flow_graph->addNode($property_node);

        if ($in_assignment) {
            $data_flow_graph->addPath($localized_property_node, $property_node, 'property-assignment');
        } else {
            $data_flow_graph->addPath($property_node, $localized_property_node, 'property-fetch');

            if ($statements_analyzer->taint_flow_graph
                && $stmt instanceof PropertyFetch
                && $stmt->name instanceof PhpParser\Node\Identifier
            ) {
                // The object may have got its property through a parent class (see
                // InstancePropertyAssignmentAnalyzer::taintUnspecializedProperty())
                [$fq_class_name] = explode('::$', $property_id, 2);
                $prop_name = $stmt->name->name;
                $inheriting_node = $localized_property_node;

                foreach (InstancePropertyAssignmentAnalyzer::getPropertyAncestors(
                    $statements_analyzer->codebase,
                    $fq_class_name,
                    $prop_name,
                ) as $ancestor) {
                    $inherited_property_node = DataFlowNode::getForInheritedProperty($ancestor . '::$' . $prop_name);

                    $statements_analyzer->taint_flow_graph->addNode($inherited_property_node);
                    $statements_analyzer->taint_flow_graph->addPath(
                        $inherited_property_node,
                        $inheriting_node,
                        $inheriting_node === $localized_property_node ? 'property-fetch' : 'property-assignment',
                    );

                    $inheriting_node = $inherited_property_node;
                }
            }
        }

        $type = $type->setParentNodes([$localized_property_node->id => $localized_property_node], true);
    }

    private static function handleEnumName(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Union $stmt_var_type,
        ClassLikeStorage $class_storage,
        Atomic $lhs_type_part,
    ): void {
        $relevant_enum_case_names = self::getReachableEnumCaseNames($stmt_var_type, $class_storage, $lhs_type_part);

        if ($relevant_enum_case_names === []) {
            return;
        }

        if ($relevant_enum_case_names === null) {
            $relevant_enum_case_names = array_keys($class_storage->enum_cases);
        }

        $statements_analyzer->node_data->setType(
            $stmt,
            self::combineWithTypeOfEarlierParts(
                $statements_analyzer,
                $stmt,
                $relevant_enum_case_names === []
                    ? Type::getNonEmptyString()
                    : new Union(array_map(
                        static fn(string $name): TString => Type::getAtomicStringFromLiteral($name),
                        $relevant_enum_case_names,
                    )),
            ),
        );
    }

    private static function handleEnumValue(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Union $stmt_var_type,
        ClassLikeStorage $class_storage,
        Atomic $lhs_type_part,
    ): void {
        $relevant_enum_case_names = self::getReachableEnumCaseNames($stmt_var_type, $class_storage, $lhs_type_part);

        if ($relevant_enum_case_names === []) {
            return;
        }

        $enum_cases = $relevant_enum_case_names === null
            ? $class_storage->enum_cases
            : array_intersect_key($class_storage->enum_cases, array_flip($relevant_enum_case_names));

        $case_values = [];
        $taints = 0;

        foreach ($enum_cases as $enum_case) {
            $case_values[] = $enum_case->getValueType($statements_analyzer->codebase->classlikes);
            $taints |= $enum_case->taint_source_types;
        }

        /** @psalm-suppress ArgumentTypeCoercion */
        $type = self::combineWithTypeOfEarlierParts($statements_analyzer, $stmt, new Union($case_values));

        $graph = $taints === 0 ? null : $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph !== null) {
            $source = DataFlowNode::getForTaint(
                $class_storage->name . '::value',
                new CodeLocation($statements_analyzer, $stmt),
                $taints,
            );
            $graph->addSource($source);
            $type = $type->addParentNodes([$source->id => $source]);
        }

        $statements_analyzer->node_data->setType($stmt, $type);
    }

    /**
     * The type of an enum's `value` or `name` fetch is that of every part of the receiver together. A part that is
     * mixed already has its own fetch reported, and its type must not make the enum's value mixed too.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function combineWithTypeOfEarlierParts(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Union $type,
    ): Union {
        $earlier_parts = $statements_analyzer->node_data->getType($stmt);

        if ($earlier_parts === null || $earlier_parts->hasMixed()) {
            return $type;
        }

        return Type::combineUnionTypes($type, $earlier_parts);
    }

    /**
     * The names of the cases of the enum of $class_storage the receiver can be: null when it can be any of them,
     * and an empty list when $lhs_type_part is not the first atomic type of that enum (the first one stands for
     * all of them, so a union of many cases is not processed once per case).
     *
     * @return list<string>|null
     * @psalm-capabilities read-props
     */
    private static function getReachableEnumCaseNames(
        Union $stmt_var_type,
        ClassLikeStorage $class_storage,
        Atomic $lhs_type_part,
    ): ?array {
        $enum_name = strtolower($class_storage->name);
        $case_names = [];

        foreach ($stmt_var_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject || strtolower($atomic_type->value) !== $enum_name) {
                continue;
            }

            if ($case_names === [] && $atomic_type !== $lhs_type_part) {
                return [];
            }

            if (!$atomic_type instanceof TEnumCase) {
                return null;
            }

            $case_names[] = $atomic_type->case_name;
        }

        // the receiver is a template param or an intersection, which stands for the enum without naming its cases
        return $case_names === [] ? null : $case_names;
    }

    /**
     * Signals the capability fetching the property needs: reading it, or writing it when the fetch is unset
     * (unless the caller already charged that write)
     */
    public static function signalFetchMutation(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        Context $context,
        ?string $stmt_var_id,
        ?Union $fetched_type,
        ClassLikeStorage $class_storage,
        bool $unset_charged,
    ): void {
        if (self::isFreeToAccess($statements_analyzer, $stmt, $class_storage)) {
            return;
        }

        if (UnsetAnalyzer::writesFetchedProperty($context, $stmt, $fetched_type)) {
            if (!$unset_charged) {
                $statements_analyzer->signalMutation(
                    $stmt_var_id === '$this'
                        ? Capabilities::WRITE_THIS_PROPS
                        : Capabilities::WRITE_PROPS,
                    $context,
                    'unsetting a property on a mutable object',
                    ImpurePropertyAssignment::class,
                    $stmt,
                );
            }
        } else {
            $statements_analyzer->signalMutation(
                Capabilities::READ_PROPS,
                $context,
                'accessing a property on a mutable object',
                ImpurePropertyFetch::class,
                $stmt,
            );
        }
    }

    /**
     * Whether accessing a property of the object needs no capability: the object is immutable, or the
     * caller created it, from a class whose contract keeps its changes to itself or with a constructor that
     * can't keep a reference to it (see NewAnalyzer), so nobody else can see or change its properties. This
     * is the same waiver a method call on such an object gets, and writing its properties.
     */
    private static function isFreeToAccess(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
        ClassLikeStorage $class_storage,
    ): bool {
        return $class_storage->isMutationFree()
            || (MethodCallPurityAnalyzer::receiverAllowsInternalMutations($statements_analyzer, $stmt->var)
                && !MethodCallPurityAnalyzer::isFromGlobalState($statements_analyzer, $stmt->var));
    }

    private static function handleUndefinedProperty(
        Context $context,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        ?string $stmt_var_id,
        string $property_id,
        bool $has_magic_getter,
        ?string $var_id,
        bool &$missing_in_isset,
        ClassLikeStorage $class_storage,
    ): void {
        if ($context->inside_isset || $context->collect_initializations) {
            // isset() sees null where the object doesn't have the property
            $missing_in_isset = $missing_in_isset || ($context->inside_isset && !$has_magic_getter);

            $statements_analyzer->signalMutation(
                Capabilities::READ_PROPS, // Strange but matches previous code
                $context,
                'accessing a property on a mutable object',
                ImpurePropertyFetch::class,
                $stmt,
            );

            return;
        }

        // a property that isset() or property_exists() found is there, declared or not
        if ($var_id === null || !$context->hasFoundProperty($var_id)) {
            PropertyAccessAnalyzer::reportUndefinedProperty(
                $statements_analyzer,
                $stmt,
                $property_id,
                false,
                $stmt_var_id === '$this',
                $has_magic_getter,
            );
        }

        if (UnsetAnalyzer::writesFetchedProperty($context, $stmt, null)) {
            self::signalFetchMutation(
                $statements_analyzer,
                $stmt,
                $context,
                $stmt_var_id,
                null,
                $class_storage,
                false,
            );
        }

        // what the property of an earlier part of the type of the object holds flows on, and so does what a call of
        // __get() returns (see propertyFetchCanBeAnalyzed())
        $stmt_type = Type::getMixed()->setParentNodes(
            $statements_analyzer->node_data->getType($stmt)->parent_nodes ?? [],
        );

        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        if ($var_id) {
            $context->vars_in_scope[$var_id] = $stmt_type;
        }
    }

    /**
     * @param  array<Atomic>     $intersection_types
     */
    private static function handleNonExistentClass(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        TNamedObject &$lhs_type_part,
        string $prop_name,
        array $intersection_types,
        bool &$class_exists,
        bool &$interface_exists,
        string &$fq_class_name,
        bool &$override_property_visibility,
        Context $context,
        bool $intersected_with_class,
        bool $property_was_found,
    ): bool {
        if ($codebase->interfaceExists($lhs_type_part->value)) {
            $interface_exists = true;
            $interface_storage = $codebase->classlike_storage_provider->get($lhs_type_part->value);

            $override_property_visibility = $interface_storage->override_property_visibility;

            $intersects_with_enum = false;
            $intersects_with_shape_property = false;

            // of the classes the interface is intersected with, the one that declares the property wins,
            // then an interface with a matching hook, then any other class
            $property_name = $stmt->name instanceof PhpParser\Node\Identifier ? $stmt->name->name : null;

            $class_type = $property_name !== null
                ? self::findClassWithProperty($codebase, $intersection_types, $property_name)
                : null;

            if ($class_type !== null) {
                $lhs_type_part = $class_type;
                $fq_class_name = $class_type->value;
                $class_exists = true;
                return false;
            }

            $first_class_type = null;
            $intersects_with_final_class = false;

            foreach ($intersection_types as $intersection_type) {
                if ($intersection_type instanceof TObjectWithProperties
                    && $stmt->name instanceof PhpParser\Node\Identifier
                    && isset($intersection_type->properties[$stmt->name->name])
                ) {
                    $intersects_with_shape_property = true;
                }

                if ($intersection_type instanceof TNamedObject
                    && $codebase->classExists($intersection_type->value)
                ) {
                    $first_class_type ??= $intersection_type;
                    $intersects_with_final_class = $intersects_with_final_class
                        || $codebase->classlike_storage_provider->get($intersection_type->value)->final;
                } elseif ($intersection_type instanceof TNamedObject
                    && (in_array($intersection_type->value, ['UnitEnum', 'BackedEnum'], true)
                        || ($codebase->interfaceExists($intersection_type->value)
                            && in_array('UnitEnum', $codebase->getParentInterfaces($intersection_type->value), true))
                        || $codebase->classlikes->enumExists($intersection_type->value))
                ) {
                    $intersects_with_enum = true;
                }
            }

            $hook_interface = $first_class_type !== null
                && ($intersects_with_final_class || $intersects_with_shape_property)
                ? null
                : self::findInterfaceWithPropertyHook($codebase, $lhs_type_part, $prop_name, false);

            // In PHP Core enum interfaces have properties
            $is_enum_interface = in_array($fq_class_name, ['UnitEnum', 'BackedEnum'], true)
                || in_array('UnitEnum', $codebase->getParentInterfaces($fq_class_name), true)
                || $intersects_with_enum;

            $intersects_with_phantom_class = PropertyAccessAnalyzer::intersectsWithPhantomClass(
                $context,
                $intersection_types,
            );

            $pseudo_property_class = $intersects_with_phantom_class
                ? self::findClassWithPseudoProperty($codebase, $intersection_types, $prop_name, false)
                : null;

            $first_class_type = $pseudo_property_class ?? $first_class_type;

            // the class `class_exists()` found may have the property
            if ($hook_interface === null
                && !$is_enum_interface
                && !$intersects_with_shape_property
                && $pseudo_property_class === null
                && $intersects_with_phantom_class
                && self::findMixinWithProperty($codebase, $lhs_type_part, $prop_name) === null
            ) {
                $interface_exists = false;
                self::setTypeOfPhantomClassProperty($statements_analyzer, $stmt);

                return false;
            }

            if ($hook_interface === null && $first_class_type !== null) {
                $lhs_type_part = $first_class_type;
                $fq_class_name = $first_class_type->value;
                $class_exists = true;
                return false;
            }

            if ($hook_interface !== null) {
                $lhs_type_part = $hook_interface;
                $fq_class_name = $hook_interface->value;
            } elseif (!$is_enum_interface
                && !$intersects_with_shape_property
                && self::findMixinWithProperty($codebase, $lhs_type_part, $prop_name) === null
            ) {
                // the class the interface is intersected with answers for a property the interface can't have
                if ($intersected_with_class) {
                    $interface_exists = false;

                    return false;
                }

                $missing_class_type = $context->inside_isset
                    ? null
                    : self::findMissingClass($codebase, $intersection_types);

                // the missing class may have the property
                if ($missing_class_type !== null && PropertyAccessAnalyzer::reportUndefinedClass(
                    $statements_analyzer,
                    $stmt,
                    $missing_class_type,
                    false,
                )) {
                    $interface_exists = false;

                    return true;
                }

                // isset() and ?? only test whether the property is there, one that property_exists() found is
                if (!$context->inside_isset && !$property_was_found && IssueBuffer::accepts(
                    new NoInterfaceProperties(
                        'Interfaces cannot have properties',
                        new CodeLocation($statements_analyzer, $stmt),
                        $lhs_type_part->value,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                )) {
                    return false;
                }

                if (!$codebase->methodExists($fq_class_name . '::__set')) {
                    return false;
                }
            }
        }

        if (!$class_exists && !$interface_exists) {
            if (!$context->isPhantomClass($lhs_type_part->value)) {
                return PropertyAccessAnalyzer::reportUndefinedClass($statements_analyzer, $stmt, $lhs_type_part, false);
            }

            $declaring_class = self::findClassWithProperty($codebase, $intersection_types, $prop_name)
                ?? self::findClassWithPseudoProperty($codebase, $intersection_types, $prop_name, false);

            if ($declaring_class === null) {
                self::setTypeOfPhantomClassProperty($statements_analyzer, $stmt);

                return false;
            }

            $lhs_type_part = $declaring_class;
            $fq_class_name = $declaring_class->value;
            $class_exists = true;
        }

        return false;
    }

    /**
     * @param array<Atomic> $types
     */
    private static function findMissingClass(Codebase $codebase, array $types): ?TNamedObject
    {
        foreach ($types as $type) {
            if ($type instanceof TNamedObject
                && !$codebase->classlikes->classOrInterfaceOrEnumExists($type->value)
                && !ExpressionAnalyzer::isMock($type->value)
            ) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Nothing is known of the properties of a class `class_exists()` found
     */
    private static function setTypeOfPhantomClassProperty(
        StatementsAnalyzer $statements_analyzer,
        PropertyFetch $stmt,
    ): void {
        $statements_analyzer->node_data->setType(
            $stmt,
            self::combineWithTypeOfEarlierParts($statements_analyzer, $stmt, Type::getMixed()),
        );
    }

    /**
     * The first of the types that is a class declaring the property: of an interface intersected with classes, the
     * property read is the one of the class
     *
     * @param array<Atomic> $types
     */
    public static function findClassWithProperty(Codebase $codebase, array $types, string $prop_name): ?TNamedObject
    {
        foreach ($types as $type) {
            if ($type instanceof TNamedObject
                && $codebase->classExists($type->value)
                && isset($codebase->classlike_storage_provider->get($type->value)->declaring_property_ids[$prop_name])
            ) {
                return $type;
            }
        }

        return null;
    }

    /**
     * The first of the types that is a class whose `@property` stands for the property
     *
     * @param array<Atomic> $types
     */
    public static function findClassWithPseudoProperty(
        Codebase $codebase,
        array $types,
        string $prop_name,
        bool $is_write,
    ): ?TNamedObject {
        foreach ($types as $type) {
            if (!$type instanceof TNamedObject || !$codebase->classExists($type->value)) {
                continue;
            }

            $class_storage = $codebase->classlike_storage_provider->get($type->value);
            $pseudo_property_types = $is_write
                ? $class_storage->pseudo_property_set_types
                : $class_storage->pseudo_property_get_types;

            if (isset($pseudo_property_types['$' . $prop_name])
                && (isset($class_storage->declaring_method_ids[$is_write ? '__set' : '__get'])
                    || $codebase->config->use_phpdoc_property_without_magic_or_parent
                    || $class_storage->hasAttributeIncludingParents('AllowDynamicProperties', $codebase))
            ) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Since PHP 8.4 interfaces can declare hooked properties; checks every interface of an intersection.
     */
    public static function findInterfaceWithPropertyHook(
        Codebase $codebase,
        TNamedObject $lhs_type_part,
        string $prop_name,
        bool $is_write,
    ): ?TNamedObject {
        if ($codebase->analysis_php_version_id < 8_04_00) {
            return null;
        }

        foreach ([$lhs_type_part, ...$lhs_type_part->getIntersectionTypes()] as $type_part) {
            if (!$type_part instanceof TNamedObject || !$codebase->interfaceExists($type_part->value)) {
                continue;
            }

            $declaring_interface = $codebase->classlike_storage_provider->get($type_part->value)
                ->declaring_property_ids[$prop_name] ?? null;

            if ($declaring_interface === null) {
                continue;
            }

            $property = $codebase->classlike_storage_provider->get($declaring_interface)->properties[$prop_name];

            if (($is_write ? $property->hook_set : $property->hook_get) !== null) {
                return $type_part;
            }
        }

        return null;
    }

    /**
     * The mixin of the class that has the property, real or `@property`
     */
    public static function findMixinWithProperty(
        Codebase $codebase,
        TNamedObject $lhs_type_part,
        string $prop_name,
    ): ?TNamedObject {
        return MixinLookup::findMember(
            $codebase,
            $codebase->classlike_storage_provider->get($lhs_type_part->value),
            $lhs_type_part,
            static fn(ClassLikeStorage $mixin_storage): bool => $codebase->propertyExists(
                $mixin_storage->name . '::$' . $prop_name,
                true,
            ) || (isset($mixin_storage->pseudo_property_get_types['$' . $prop_name])
                && isset($mixin_storage->declaring_method_ids['__get'])),
        )['type'] ?? null;
    }

    /**
     * What a read of a property declared by `@property` or `@property-read` gives on an object of $lhs_type_part, with
     * the type arguments of the object for the templates of the class
     */
    public static function getPseudoPropertyReadType(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $prop_name,
        TNamedObject $lhs_type_part,
        ?string $declaring_property_class,
    ): Union {
        $stmt_type = TypeExpander::expandUnion(
            $codebase,
            $class_storage->pseudo_property_get_types['$' . $prop_name],
            $class_storage->name,
            $class_storage->name,
            $class_storage->parent_class,
        );

        if (count($template_types = $class_storage->getClassTemplateTypes()) !== 0) {
            if (!$lhs_type_part instanceof TGenericObject) {
                $lhs_type_part = new TGenericObject($lhs_type_part->value, $template_types);
            }

            $stmt_type = self::localizePropertyType(
                $codebase,
                $stmt_type,
                $lhs_type_part,
                $class_storage,
                $declaring_property_class
                    ? $codebase->classlike_storage_provider->get(
                        $declaring_property_class,
                    ) : $class_storage,
                false,
            );

            // reading a property through a type variable resolves it
            // via its accumulated bounds (a concrete shape is required
            // here)
            $stmt_type = TypeVariableTracker::resolveTypeVariables($stmt_type, $codebase);
        }

        return $stmt_type;
    }

    /**
     * Adds the type of a `@property` / `@property-read` to the fetch
     */
    private static function addPseudoPropertyType(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        ClassLikeStorage $class_storage,
        string $prop_name,
        TNamedObject $lhs_type_part,
        ?string $declaring_property_class,
        string $property_id,
        bool $in_assignment,
        bool $through_magic_getter = false,
    ): void {
        $stmt_type = self::getPseudoPropertyReadType(
            $codebase,
            $class_storage,
            $prop_name,
            $lhs_type_part,
            $declaring_property_class,
        );

        self::processTaints(
            $statements_analyzer,
            $stmt,
            $stmt_type,
            $property_id,
            $class_storage,
            $in_assignment,
            $context,
        );

        $combined_type = Type::combineUnionTypes($stmt_type, $statements_analyzer->node_data->getType($stmt));

        $statements_analyzer->node_data->setType(
            $stmt,
            $through_magic_getter ? self::keepIssetOfMagicPropertyOpen($context, $combined_type) : $combined_type,
        );
    }

    private static function handleNonExistentProperty(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        Config $config,
        ClassLikeStorage $class_storage,
        string $prop_name,
        TNamedObject $lhs_type_part,
        ?string $declaring_property_class,
        string $property_id,
        bool $in_assignment,
        ?string $stmt_var_id,
        bool $has_magic_getter,
        ?string $var_id,
        bool &$has_valid_fetch_type,
        bool &$missing_in_isset,
    ): void {
        if (($config->use_phpdoc_property_without_magic_or_parent
            || $class_storage->hasAttributeIncludingParents('AllowDynamicProperties', $codebase))
            && isset($class_storage->pseudo_property_get_types['$' . $prop_name])
        ) {
            self::addPseudoPropertyType(
                $statements_analyzer,
                $codebase,
                $stmt,
                $context,
                $class_storage,
                $prop_name,
                $lhs_type_part,
                $declaring_property_class,
                $property_id,
                $in_assignment,
            );

            $has_valid_fetch_type = true;

            return;
        }

        // only enums implement an interface of enums, and they have no other properties
        if ($class_storage->is_interface
            && (!self::isEnumInterface($codebase, $class_storage->name)
                || self::anotherIntersectionPartMayHaveProperty($codebase, $lhs_type_part, $prop_name))
        ) {
            return;
        }

        self::handleUndefinedProperty(
            $context,
            $statements_analyzer,
            $stmt,
            $stmt_var_id,
            $property_id,
            $has_magic_getter,
            $var_id,
            $missing_in_isset,
            $class_storage,
        );
    }

    /**
     * @psalm-pure
     */
    private static function findShapeWithProperty(
        TNamedObject $lhs_type_part,
        string $prop_name,
    ): ?TObjectWithProperties {
        foreach ($lhs_type_part->getIntersectionTypes() as $type_part) {
            if ($type_part instanceof TObjectWithProperties && isset($type_part->properties[$prop_name])) {
                return $type_part;
            }
        }

        return null;
    }

    /**
     * An interface of enums is read together with the other parts of the intersection it is in, as one of them
     * may have the property
     *
     * @param array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $parts
     */
    private static function withSiblingParts(
        Codebase $codebase,
        TNamedObject $primary,
        array $parts,
        Atomic $part,
    ): Atomic {
        if (!$part instanceof TNamedObject
            || !$codebase->interfaceExists($part->value)
            || !self::isEnumInterface($codebase, $part->value)
        ) {
            return $part;
        }

        unset($parts[$part->getKey()]);
        $parts[$primary->getKey()] = $primary->setIntersectionTypes([]);

        return $part->setIntersectionTypes([...$part->getIntersectionTypes(), ...$parts]);
    }

    private static function anotherIntersectionPartMayHaveProperty(
        Codebase $codebase,
        TNamedObject $lhs_type_part,
        string $prop_name,
    ): bool {
        foreach ($lhs_type_part->extra_types as $type_part) {
            if ($type_part instanceof TObjectWithProperties) {
                if (isset($type_part->properties[$prop_name])) {
                    return true;
                }

                continue;
            }

            // a callable or an iterable object is no more than its signature
            if ($type_part instanceof TCallableObject || $type_part instanceof TIterable) {
                continue;
            }

            if (!$type_part instanceof TNamedObject || !$codebase->classOrInterfaceOrEnumExists($type_part->value)) {
                return true;
            }

            $storage = $codebase->classlike_storage_provider->get($type_part->value);

            if (isset($storage->declaring_property_ids[$prop_name])
                || isset($storage->pseudo_property_get_types['$' . $prop_name])
                || isset($storage->declaring_method_ids['__get'])
                || self::findMixinWithProperty($codebase, $type_part, $prop_name) !== null
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the interface is UnitEnum or extends it: only enums implement it
     *
     * @psalm-pure
     */
    private static function isEnumInterface(Codebase $codebase, string $interface): bool
    {
        return strtolower($interface) === 'unitenum'
            || in_array('UnitEnum', $codebase->getParentInterfaces($interface), true);
    }

    /**
     * The interfaces that extend BackedEnum declare its `value`
     *
     * @psalm-capabilities read-props
     */
    private static function isBackedEnumInterface(Codebase $codebase, TNamedObject $lhs_type_part): bool
    {
        foreach ([$lhs_type_part, ...$lhs_type_part->extra_types] as $type_part) {
            if ($type_part instanceof TNamedObject
                && $codebase->classlike_storage_provider->has($type_part->value)
                && isset($codebase->classlike_storage_provider->get($type_part->value)->declaring_property_ids['value'])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Expands a property type for an object of $receiver_type: `self` of a property declared in a trait is the class
     * using it, `static` is the class of the object
     */
    public static function expandSelfAndStatic(
        Codebase $codebase,
        Union $property_type,
        ClassLikeStorage $declaring_class_storage,
        string $appearing_class,
        TNamedObject $receiver_type,
        bool $receiver_is_final,
    ): Union {
        $self_class_storage = $declaring_class_storage->is_trait
            ? $codebase->classlikes->getStorageFor($appearing_class) ?? $declaring_class_storage
            : $declaring_class_storage;

        return TypeExpander::expandUnion(
            $codebase,
            $property_type,
            $self_class_storage->name,
            $receiver_type,
            $self_class_storage->parent_class,
            true,
            false,
            $receiver_is_final,
        );
    }

    private static function getClassPropertyType(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Config $config,
        Context $context,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $declaring_class_storage,
        string $property_id,
        string $fq_class_name,
        string $prop_name,
        TNamedObject $lhs_type_part,
    ): Union {
        $class_property_type = $codebase->properties->getPropertyType(
            $property_id,
            false,
            $statements_analyzer,
            $context,
        );

        if (!$class_property_type) {
            if ($declaring_class_storage->location
                && $config->isInProjectDirs(
                    $declaring_class_storage->location->file_path,
                )
            ) {
                IssueBuffer::maybeAdd(
                    new MissingPropertyType(
                        'Property ' . $fq_class_name . '::$' . $prop_name
                        . ' does not have a declared type',
                        new CodeLocation($statements_analyzer, $stmt),
                        $property_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            $class_property_type = Type::getMixed();
        } else {
            $class_property_type = self::expandSelfAndStatic(
                $codebase,
                $class_property_type,
                $declaring_class_storage,
                $codebase->properties->getAppearingClassForProperty($property_id) ?? $fq_class_name,
                $lhs_type_part,
                $class_storage->final,
            );

            if (count($template_types = $declaring_class_storage->getClassTemplateTypes()) !== 0) {
                if (!$lhs_type_part instanceof TGenericObject) {
                    $lhs_type_part = new TGenericObject($lhs_type_part->value, $template_types);
                }

                $class_property_type = self::localizePropertyType(
                    $codebase,
                    $class_property_type,
                    $lhs_type_part,
                    $class_storage,
                    $declaring_class_storage,
                    false,
                );
            } elseif ($lhs_type_part instanceof TGenericObject) {
                $class_property_type = self::localizePropertyType(
                    $codebase,
                    $class_property_type,
                    $lhs_type_part,
                    $class_storage,
                    $declaring_class_storage,
                    false,
                );
            }
        }

        return $class_property_type;
    }
}
