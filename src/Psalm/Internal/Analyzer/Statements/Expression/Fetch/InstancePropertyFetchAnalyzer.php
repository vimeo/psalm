<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Fetch;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeChainState;
use Psalm\Internal\Analyzer\Statements\Expression\PropertyAccessAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\UnsetAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\DynamicPropertyTaints;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\ArrayType;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\InvalidPropertyFetch;
use Psalm\Issue\MixedPropertyFetch;
use Psalm\Issue\NullPropertyFetch;
use Psalm\Issue\PossiblyInvalidPropertyFetch;
use Psalm\Issue\PossiblyNullPropertyFetch;
use Psalm\Issue\UninitializedProperty;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\Union;

use function array_any;
use function array_merge;
use function array_shift;
use function array_values;
use function count;
use function strtolower;

/**
 * @internal
 */
final class InstancePropertyFetchAnalyzer
{
    /**
     * The property an already analyzed fetch names: an identifier or a single string literal.
     *
     * @psalm-capabilities read-props
     */
    public static function getPropertyName(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
    ): ?string {
        if ($stmt->name instanceof PhpParser\Node\Identifier) {
            return $stmt->name->name;
        }

        $name_type = $statements_analyzer->node_data->getType($stmt->name);

        return $name_type && $name_type->isSingleStringLiteral()
            ? $name_type->getSingleStringLiteral()->value
            : null;
    }

    /**
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private static function getLiteralPropertyNames(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
    ): array {
        if ($stmt->name instanceof PhpParser\Node\Identifier
            || !($name_type = $statements_analyzer->node_data->getType($stmt->name))
        ) {
            return [];
        }

        return ExpressionIdentifier::getLiteralPropertyNames($name_type);
    }

    /**
     * The type of the object an analyzed fetch reads the property of
     */
    public static function getReceiverType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        ?string $stmt_var_id,
    ): ?Union {
        if ($stmt_var_id && $context->hasVariable($stmt_var_id)) {
            $stmt_var_type = $context->vars_in_scope[$stmt_var_id];
        } else {
            $stmt_var_type = $statements_analyzer->node_data->getType($stmt->var);
        }

        if (!$stmt_var_type) {
            return null;
        }

        $codebase = $statements_analyzer->codebase;

        // A bare type variable minted for a class template stands for the object
        // inferred at its construction site; resolve it so the property is
        // fetched on that object rather than being rejected as a non-object, as
        // MethodCallAnalyzer does for method-call receivers. Only top-level
        // variables resolve: one nested in a generic object stays live.
        $stmt_var_type = TypeVariableResolver::resolveTopLevel($stmt_var_type, $codebase);

        return TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $stmt_var_type);
    }

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        bool $in_assignment = false,
        bool $is_static_access = false,
        bool $other_parts_are_valid = false,
        ?string $name_in_messages = null,
    ): bool {
        NullsafeChainState::reset($stmt);

        $was_inside_general_use = $context->inside_general_use;
        $context->inside_general_use = true;

        if (!$stmt->name instanceof PhpParser\Node\Identifier) {
            // the name is read even in isset mode
            $was_inside_isset = $context->inside_isset;
            $context->inside_isset = false;

            if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->name, $context) === false) {
                $context->inside_general_use = $was_inside_general_use;
                $context->inside_isset = $was_inside_isset;

                return false;
            }

            $context->inside_isset = $was_inside_isset;
        }

        if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->var, $context) === false) {
            $context->inside_general_use = $was_inside_general_use;

            return false;
        }

        $context->inside_general_use = $was_inside_general_use;

        $receiver_state = NullsafeChainState::of($stmt->var);

        $prop_name = self::getPropertyName($statements_analyzer, $stmt);
        $prop_names = $prop_name !== null
            ? [$prop_name]
            : ($in_assignment ? [] : self::getLiteralPropertyNames($statements_analyzer, $stmt));

        $codebase = $statements_analyzer->codebase;

        $stmt_var_id = ExpressionIdentifier::getExtendedVarId(
            $stmt->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );
        $stmt_var_name = NullsafeAnalyzer::getDisplayName($stmt_var_id, $statements_analyzer->getFilePath());
        $var_id_in_message = $name_in_messages ?? $stmt_var_name;

        if ($stmt->name instanceof PhpParser\Node\Identifier) {
            $var_id = $stmt_var_id !== null ? $stmt_var_id . '->' . $stmt->name->name : null;
        } else {
            $var_id = ExpressionIdentifier::getExtendedVarId(
                $stmt,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );
        }

        if ($var_id && $context->hasVariable($var_id)) {
            self::handleScopedProperty(
                $context,
                $var_id,
                $statements_analyzer,
                $stmt,
                $codebase,
                $stmt_var_id,
                $in_assignment,
            );

            // the target of an assignment is written, and a `$object::$property` read is StaticPropertyFetchAnalyzer's
            if (!$in_assignment && !$is_static_access) {
                AtomicPropertyFetchAnalyzer::addPluginTaints($statements_analyzer, $stmt, $context);
            }

            return true;
        }

        $stmt_var_type = self::getReceiverType($statements_analyzer, $stmt, $context, $stmt_var_id);

        if (!$stmt_var_type) {
            return true;
        }

        if ($stmt_var_type->isNull() && $other_parts_are_valid) {
            IssueBuffer::maybeAdd(
                new PossiblyNullPropertyFetch(
                    'Cannot get property on possibly null variable '
                        . ExpressionIdentifier::getNameForMessage($var_id_in_message, $stmt->var) . ' of type null',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            $statements_analyzer->node_data->setType($stmt, Type::getNull());

            return true;
        }

        if ($stmt_var_type->isNull()) {
            IssueBuffer::maybeAdd(
                new NullPropertyFetch(
                    'Cannot get property on null variable '
                        . ExpressionIdentifier::getNameForMessage($var_id_in_message, $stmt->var),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            $statements_analyzer->node_data->setType($stmt, Type::getNull());

            return true;
        }

        if ($stmt_var_type->isNever()) {
            // a property of a value that can't exist is never fetched (a loop's first pass narrowing null away)
            $statements_analyzer->node_data->setType($stmt, Type::getNever());

            IssueBuffer::maybeAdd(
                new MixedPropertyFetch(
                    'Cannot fetch property on empty var ' . $stmt_var_name,
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return true;
        }

        if ($stmt_var_type->hasMixed()) {
            $statements_analyzer->countMixed($context, true);

            if ($stmt->name instanceof PhpParser\Node\Identifier) {
                $codebase->analyzer->addMixedMemberName(
                    '$' . $stmt->name->name,
                    $context->calling_method_id ?: $statements_analyzer->getFileName(),
                );
            }

            IssueBuffer::maybeAdd(
                new MixedPropertyFetch(
                    'Cannot fetch property on mixed var ' . $var_id_in_message,
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            $statements_analyzer->node_data->setType($stmt, Type::getMixed());

            if ($codebase->store_node_types
                && !$context->collect_initializations
            ) {
                $codebase->analyzer->addNodeType(
                    $statements_analyzer->getFilePath(),
                    $stmt->name,
                    $stmt_var_type->getId(),
                );
            }
        }

        $statements_analyzer->countMixed($context, false);

        $may_be_null = $stmt_var_type->isNullable() && !$stmt_var_type->ignore_nullable_issues;

        // we can only be sure that the variable is possibly null if we know the var_id
        if ($may_be_null
            && !$context->inside_isset
            && $stmt->name instanceof PhpParser\Node\Identifier
            // the null of a `?->` short-circuit is added to the result below, it is not a fetch on null
            && !$receiver_state->isNullOnlyByShortCircuit()
            // a static fetch reports its null class itself, on the whole type of the class
            && !$is_static_access
        ) {
            IssueBuffer::maybeAdd(
                new PossiblyNullPropertyFetch(
                    'Cannot get property on possibly null variable '
                        . ExpressionIdentifier::getNameForMessage($var_id_in_message, $stmt->var)
                        . ' of type ' . $stmt_var_type,
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if ($prop_names === [] || $prop_names === ['']) {
            if ($stmt_var_type->hasObjectType() && !$context->ignore_variable_property) {
                foreach ($stmt_var_type->getAtomicTypes() as $type) {
                    if ($type instanceof TNamedObject) {
                        $codebase->analyzer->addMixedMemberName(
                            strtolower($type->value) . '::$',
                            $context->calling_method_id ?: $statements_analyzer->getFileName(),
                        );
                    }
                }
            }

            $statements_analyzer->node_data->setType(
                $stmt,
                $stmt->name instanceof PhpParser\Node\Identifier
                    ? Type::getMixed()
                    : DynamicPropertyTaints::getFetchedType(
                        $statements_analyzer,
                        $stmt,
                        $stmt->name,
                        $stmt_var_type,
                        $context,
                    ),
            );

            if ($codebase->store_node_types
                && !$context->collect_initializations
            ) {
                $codebase->analyzer->addNodeType(
                    $statements_analyzer->getFilePath(),
                    $stmt->name,
                    $stmt_var_type->getId(),
                );
            }

            return true;
        }

        $invalid_fetch_types = [];
        // a static fetch is analysed in parts: the other types of the variable it is on may be objects
        $has_valid_fetch_type = $other_parts_are_valid;
        $missing_in_isset = false;
        $has_missing_class = false;

        // a name that is one of several literals reads the property of each of them
        foreach ($prop_names as $prop_name) {
            $var_atomic_types = $stmt_var_type->getAtomicTypes();

            while ($lhs_type_part = array_shift($var_atomic_types)) {
                if ($lhs_type_part instanceof TTemplateParam) {
                    $var_atomic_types = array_merge($var_atomic_types, $lhs_type_part->as->getAtomicTypes());
                    continue;
                }

                // only the object a callable may be has properties
                if ($lhs_type_part instanceof TCallable) {
                    $var_atomic_types = array_merge($var_atomic_types, AtomicParts::splitCallable($lhs_type_part));
                    continue;
                }

                if ($lhs_type_part instanceof TNamedObject) {
                    $lhs_type_part = ClassLikeAnalyzer::putExistingClassFirst(
                        $codebase,
                        $lhs_type_part,
                        static fn(ClassLikeStorage $storage): bool
                            => isset($storage->declaring_property_ids[$prop_name])
                            || isset($storage->pseudo_property_get_types['$' . $prop_name]),
                    );
                }

                $receiver_is_missing = false;

                AtomicPropertyFetchAnalyzer::analyze(
                    $statements_analyzer,
                    $stmt,
                    $context,
                    $in_assignment,
                    $var_id,
                    $stmt_var_id,
                    $stmt_var_type,
                    $lhs_type_part,
                    $prop_name,
                    $has_valid_fetch_type,
                    $invalid_fetch_types,
                    $is_static_access,
                    $missing_in_isset,
                    has_missing_class: $receiver_is_missing,
                );

                $has_missing_class = $has_missing_class || $receiver_is_missing;
            }
        }

        $stmt_type = $statements_analyzer->node_data->getType($stmt);

        // one missing class is enough for what the property holds to be unknown
        if ($has_missing_class && !$in_assignment && !$context->inside_isset && !$context->inside_unset) {
            return false;
        }

        // the value of an enum of a template type is one of the values of that type
        if ($prop_names === ['value']
            && !$in_assignment
            && $stmt_type !== null
            && $stmt_var_type->isSingleAtomic()
            && ($template = $stmt_var_type->getSingleAtomic()) instanceof TTemplateParam
            && $template->as->isSingleAtomic()
            && $template->as->getSingleAtomic() instanceof TNamedObject
            && TValueOf::getValueType($template->as, $codebase) !== null
        ) {
            $stmt_type = (new Union([new TTemplateValueOf(
                $template->param_name,
                $template->defining_class,
                new Union([$template]),
            )]))->setParentNodes($stmt_type->parent_nodes);
            $statements_analyzer->node_data->setType($stmt, $stmt_type);
        }

        // a member of the union (or a name) that has no such property gives null to isset(), whatever the others give,
        // and so does an object that may be null or not set; a property none of them declares stays unknown
        if ((($missing_in_isset && (!$stmt_var_type->isSingleAtomic() || count($prop_names) > 1))
                || ($context->inside_isset
                    && ($stmt_var_type->possibly_undefined
                        || ($may_be_null && $receiver_state === NullsafeChainState::None))))
            && $stmt_type
            && !$stmt_type->isNullable()
            && !$stmt_type->hasMixed()
        ) {
            $stmt_type = Type::combineUnionTypes($stmt_type, Type::getNull());
            $statements_analyzer->node_data->setType($stmt, $stmt_type);
        }

        $short_circuit_null = $receiver_state !== NullsafeChainState::None && $stmt_var_type->isNullable();

        if ($short_circuit_null) {
            $receiver_state->afterLink($stmt_type)->markOn($stmt);
        }

        // isset()/empty()/`??` only skip the null of the fetch itself, the `?->` short-circuit stays in the result
        // a static fetch on null throws, it has no null value
        if ($stmt_var_type->isNullable()
            && !$is_static_access
            && ($short_circuit_null || !$context->inside_isset)
            && $stmt_type
        ) {
            $stmt_type = $stmt_type->getBuilder()->addType(new TNull);

            if ($stmt_var_type->ignore_nullable_issues) {
                $stmt_type->ignore_nullable_issues = true;
            }
            $stmt_type = $stmt_type->freeze();
            $statements_analyzer->node_data->setType($stmt, $stmt_type);
        }

        if ($codebase->store_node_types
            && !$context->collect_initializations
            && ($stmt_type = $statements_analyzer->node_data->getType($stmt))
        ) {
            $codebase->analyzer->addNodeType(
                $statements_analyzer->getFilePath(),
                $stmt->name,
                $stmt_type->getId(),
            );
        }

        // a typed property of a class that has no constructor starts uninitialized, so isset() on it asks something
        if ($context->inside_isset
            && ($stmt_type = $statements_analyzer->node_data->getType($stmt))
            && !$stmt_type->ignore_isset
            && array_any(
                $prop_names,
                static fn(string $name): bool => self::isLeftUninitialized($codebase, $stmt_var_type, $name),
            )
        ) {
            $stmt_type = $stmt_type->setProperties(['ignore_isset' => true, 'initialized' => false]);
            $statements_analyzer->node_data->setType($stmt, $stmt_type);
        }

        if ($invalid_fetch_types) {
            $lhs_type_part = $invalid_fetch_types[0];

            if ($has_valid_fetch_type) {
                IssueBuffer::maybeAdd(
                    new PossiblyInvalidPropertyFetch(
                        'Cannot fetch property on possible non-object ' . $var_id_in_message . ' of type '
                            . $lhs_type_part,
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } else {
                IssueBuffer::maybeAdd(
                    new InvalidPropertyFetch(
                        'Cannot fetch property on non-object ' . $var_id_in_message . ' of type ' . $lhs_type_part,
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        // a fetch that was reported as a property of an interface does not make the property known: only isset() does
        if ($var_id
            && ($context->inside_isset
                || !($stmt->name instanceof PhpParser\Node\Identifier
                    && self::isUndeclaredInterfaceProperty($codebase, $stmt_var_type, $stmt->name->name)))
        ) {
            $context->vars_in_scope[$var_id] = self::keepInitializedByIsset(
                $context,
                $var_id,
                $statements_analyzer->node_data->getType($stmt) ?? Type::getMixed(),
            );
        }

        if (!$in_assignment && !$is_static_access) {
            AtomicPropertyFetchAnalyzer::addPluginTaints($statements_analyzer, $stmt, $context);
        }

        return true;
    }

    /**
     * isset() on a property doesn't initialize it where it is false: the branch where it is true does (see
     * SimpleAssertionReconciler), so the context keeps what it knew
     *
     * @psalm-capabilities read-props
     */
    private static function keepInitializedByIsset(Context $context, string $var_id, Union $type): Union
    {
        return $context->inside_isset && isset($context->vars_in_scope[$var_id])
            ? $type->setProperties(['initialized' => $context->vars_in_scope[$var_id]->initialized])
            : $type;
    }

    /**
     * Whether a typed property may be read before anything set it: it has no default, is not promoted, and no
     * constructor of the class or its parents assigns it
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function isLeftUninitialized(
        Codebase $codebase,
        Union $object_type,
        ?string $property_name,
    ): bool {
        if ($property_name === null || !$object_type->isSingleAtomic()) {
            return false;
        }

        $object_atomic = $object_type->getSingleAtomic();

        if (!$object_atomic instanceof TNamedObject || !$codebase->classExists($object_atomic->value)) {
            return false;
        }

        $storage = $codebase->classlike_storage_provider->get($object_atomic->value);

        if (!isset($storage->declaring_property_ids[$property_name])) {
            return false;
        }

        $declaring_storage = $codebase->classlike_storage_provider->get(
            $storage->declaring_property_ids[$property_name],
        );

        // what the constructor of a reflected builtin class initializes is not known
        if (!$declaring_storage->user_defined && !$declaring_storage->stubbed) {
            return false;
        }

        $property = $declaring_storage->properties[$property_name] ?? null;

        if ($property === null
            || $property->signature_type === null
            || $property->has_default
            || $property->is_promoted
            || $property->is_static
        ) {
            return false;
        }

        $class_storages = [$storage];

        foreach ($storage->parent_classes as $parent_class) {
            if ($codebase->classlike_storage_provider->has($parent_class)) {
                $class_storages[] = $codebase->classlike_storage_provider->get($parent_class);
            }
        }

        foreach ($class_storages as $class_storage) {
            if ($class_storage->methods['__construct']->this_property_mutations[$property_name] ?? false) {
                return false;
            }
        }

        return true;
    }

    private static function isUndeclaredInterfaceProperty(
        Codebase $codebase,
        Union $object_type,
        string $property_name,
    ): bool {
        foreach ($object_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNamedObject
                && self::isUndeclaredInterfacePropertyOf($codebase, $atomic_type, $property_name)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the type is an interface, intersected only with interfaces, none of which declares the property or
     * gives it with a shape or a mixin
     */
    public static function isUndeclaredInterfacePropertyOf(
        Codebase $codebase,
        TNamedObject $object_type,
        string $property_name,
    ): bool {
        $has_interface = false;

        foreach ([$object_type, ...array_values($object_type->getIntersectionTypes() ?: [])] as $part) {
            if ($part instanceof TObjectWithProperties) {
                if (isset($part->properties[$property_name])) {
                    return false;
                }

                continue;
            }

            if (!$part instanceof TNamedObject) {
                continue;
            }

            if ($codebase->classExists($part->value)) {
                return false;
            }

            if ($codebase->interfaceExists($part->value)) {
                $has_interface = true;

                if (isset($codebase->classlike_storage_provider->get($part->value)
                        ->declaring_property_ids[$property_name])
                    || AtomicPropertyFetchAnalyzer::findMixinWithProperty($codebase, $part, $property_name) !== null
                ) {
                    return false;
                }
            }
        }

        return $has_interface;
    }

    /**
     * The members of the type an array created by writing one of its offsets can be
     *
     * @psalm-capabilities read-props
     */
    private static function getArrayParts(Union $type): ?Union
    {
        $array_types = [];
        $changed = false;

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TArray || $atomic instanceof TKeyedArray || $atomic instanceof TClassStringMap) {
                $array_types[] = $atomic;
            } elseif ($atomic instanceof TIterable) {
                $array_types[] = new TArray([
                    ArrayType::refineKeyType($atomic->type_params[0]),
                    $atomic->type_params[1],
                ]);
                $changed = true;
            } else {
                $changed = true;
            }
        }

        if ($array_types === [] || !$changed) {
            return null;
        }

        return $type->setTypes($array_types);
    }

    private static function handleScopedProperty(
        Context $context,
        string $var_id,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Codebase $codebase,
        ?string $stmt_var_id,
        bool $in_assignment,
    ): void {
        $stmt_type = $context->vars_in_scope[$var_id];

        // writing an offset of a property that is still uninitialized creates an array; a type combined from several
        // branches is not from_property, and may hold what one of them assigned, and a closure may run once it is set
        if ($stmt_var_id === '$this'
            && $in_assignment
            && $statements_analyzer->getSource() instanceof MethodAnalyzer
            && !$stmt_type->initialized
            && $stmt_type->from_property
            && ($array_type = self::getArrayParts($stmt_type)) !== null
        ) {
            $stmt_type = $array_type;
            $context->vars_in_scope[$var_id] = $stmt_type;
        }

        // we don't need to check anything
        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        $statements_analyzer->countMixed($context, false);

        if ($codebase->store_node_types
            && !$context->collect_initializations
        ) {
            $codebase->analyzer->addNodeType(
                $statements_analyzer->getFilePath(),
                $stmt->name,
                $stmt_type->getId(),
            );
        }

        if ($stmt_var_id === '$this'
            && !$stmt_type->initialized
            && $context->collect_initializations
            && ($stmt_var_type = $statements_analyzer->node_data->getType($stmt->var))
            && $stmt_var_type->hasObjectType()
            && $stmt->name instanceof PhpParser\Node\Identifier
        ) {
            $source = $statements_analyzer->getSource();

            $property_id = null;

            foreach ($stmt_var_type->getAtomicTypes() as $lhs_type_part) {
                if ($lhs_type_part instanceof TNamedObject) {
                    if (!$codebase->classExists($lhs_type_part->value, null, $context)) {
                        continue;
                    }

                    $property_id = $lhs_type_part->value . '::$' . $stmt->name->name;
                }
            }

            if ($property_id
                && $source instanceof FunctionLikeAnalyzer
                && $source->getMethodName() === '__construct'
                && !$context->inside_unset
            ) {
                if ($context->inside_isset
                    // writing an offset creates an uninitialized property that accepts an array, unless it is readonly
                    || ($in_assignment
                        && ($stmt_type->hasArray() || $stmt_type->hasIterable())
                        && $codebase->properties->findStorage($property_id)?->native_readonly === false
                    )
                    || ($context->inside_assignment
                        && isset($context->vars_in_scope[$var_id])
                        && $context->vars_in_scope[$var_id]->isNullable()
                    )
                ) {
                    // only the type of the expression: the context keeps the property uninitialized where isset() is
                    // false, the branch where it holds is narrowed by SimpleAssertionReconciler
                    $stmt_type = $stmt_type->setProperties(['initialized' => true, 'ignore_isset' => true]);
                    $statements_analyzer->node_data->setType($stmt, $stmt_type);
                } else {
                    IssueBuffer::maybeAdd(
                        new UninitializedProperty(
                            'Cannot use uninitialized property ' . $var_id,
                            new CodeLocation($statements_analyzer, $stmt),
                            $var_id,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );

                    $stmt_type = $stmt_type->getBuilder()->addType(new TNull)->freeze();

                    $context->vars_in_scope[$var_id] = $stmt_type;
                    $statements_analyzer->node_data->setType($stmt, $stmt_type);
                }
            }
        }


        if (($stmt_var_type = $statements_analyzer->node_data->getType($stmt->var))
            && $stmt_var_type->hasObjectType()
            && $stmt->name instanceof PhpParser\Node\Identifier
        ) {
            // log the appearance
            foreach ($stmt_var_type->getAtomicTypes() as $lhs_type_part) {
                if ($lhs_type_part instanceof TNamedObject) {
                    $override_property_visibility = false;

                    if (!$codebase->classExists($lhs_type_part->value, null, $context)) {
                        if (!$codebase->interfaceExists($lhs_type_part->value, null, $context)) {
                            continue;
                        }

                        $interface_storage = $codebase->classlike_storage_provider->get($lhs_type_part->value);

                        // the property of an interface that neither declares it nor is intersected with a shape that
                        // has it is the one of its mixin
                        if (isset($interface_storage->declaring_property_ids[$stmt->name->name])) {
                            continue;
                        }

                        foreach ($lhs_type_part->getIntersectionTypes() ?: [] as $intersection_type) {
                            if ($intersection_type instanceof TObjectWithProperties
                                && isset($intersection_type->properties[$stmt->name->name])
                            ) {
                                continue 2;
                            }
                        }

                        $lhs_type_part = AtomicPropertyFetchAnalyzer::findMixinWithProperty(
                            $codebase,
                            $lhs_type_part,
                            $stmt->name->name,
                        );

                        if ($lhs_type_part === null
                            || !$codebase->classExists($lhs_type_part->value, null, $context)
                        ) {
                            continue;
                        }

                        $override_property_visibility = $interface_storage->override_property_visibility;
                    }

                    // the dynamic property holds what was assigned to it and what the object holds under its name
                    if ($codebase->classlikes->isUniversalObjectCrate($lhs_type_part->value, $stmt->name->name)) {
                        $stmt_type = $stmt_type->addParentNodes(AtomicPropertyFetchAnalyzer::getDynamicPropertyType(
                            $statements_analyzer,
                            $stmt,
                            $stmt_var_type,
                            $stmt->name->name,
                        )->parent_nodes);

                        $context->vars_in_scope[$var_id] = $stmt_type;
                        $statements_analyzer->node_data->setType($stmt, $stmt_type);

                        continue;
                    }

                    $property_id = $lhs_type_part->value . '::$' . $stmt->name->name;


                    $class_storage = $codebase->classlike_storage_provider->get($lhs_type_part->value);

                    AtomicPropertyFetchAnalyzer::processTaints(
                        $statements_analyzer,
                        $stmt,
                        $stmt_type,
                        InheritedMethodTaints::getPropertyIdInBody($codebase, $context, $stmt, $property_id),
                        $class_storage,
                        $in_assignment,
                    );

                    // a property read through __get() holds what the call returns, whatever narrowed its type
                    if (!$in_assignment
                        && $statements_analyzer->data_flow_graph
                        && !isset($class_storage->pseudo_property_get_types['$' . $stmt->name->name])
                        && ($codebase->properties->propertyExists($codebase, $property_id, true)
                            ? PropertyAccessAnalyzer::isInaccessibleFromOutside(
                                $statements_analyzer,
                                $stmt,
                                $context,
                                $property_id,
                                $lhs_type_part->value,
                                $stmt_var_id,
                                false,
                            )
                            : !PropertyAccessAnalyzer::isPropertyOfSelfOnChild(
                                $statements_analyzer,
                                $stmt,
                                $context,
                                $lhs_type_part->value,
                                $stmt->name->name,
                                false,
                            ))
                        && PropertyAccessAnalyzer::magicMethodExists(
                            $statements_analyzer,
                            $stmt,
                            $context,
                            new MethodIdentifier($lhs_type_part->value, '__get'),
                        )
                    ) {
                        $getter_type = AtomicPropertyFetchAnalyzer::analyzeMagicGetterCall(
                            $statements_analyzer,
                            $stmt,
                            $context,
                            $lhs_type_part,
                            $stmt->name->name,
                        );

                        if ($getter_type) {
                            $stmt_type = $stmt_type->addParentNodes($getter_type->parent_nodes);
                        }
                    }

                    $context->vars_in_scope[$var_id] = self::keepInitializedByIsset($context, $var_id, $stmt_type);
                    $statements_analyzer->node_data->setType($stmt, $stmt_type);

                    $declaring_property_class = $codebase->properties->getDeclaringClassForProperty(
                        $property_id,
                        true,
                        $statements_analyzer,
                    );

                    if ($declaring_property_class) {
                        $declaring_class_storage = $codebase->classlike_storage_provider->get(
                            $declaring_property_class,
                        );

                        AtomicPropertyFetchAnalyzer::checkWriteOnlyVirtualPropertyRead(
                            $statements_analyzer,
                            $stmt,
                            $property_id,
                            $declaring_class_storage->properties[$stmt->name->name] ?? null,
                            $declaring_class_storage,
                        );

                        PropertyAccessAnalyzer::checkDeprecation(
                            $statements_analyzer,
                            $stmt,
                            $stmt->name->name,
                            $declaring_class_storage,
                        );

                        PropertyAccessAnalyzer::checkDeclaredProperty(
                            $statements_analyzer,
                            $stmt,
                            $context,
                            $stmt->name->name,
                            $property_id,
                            $declaring_class_storage,
                            false,
                        );
                    }

                    $codebase->propertyExists(
                        $property_id,
                        true,
                        $statements_analyzer,
                        $context,
                        $codebase->collect_locations
                            ? new CodeLocation($statements_analyzer, $stmt)
                            : null,
                    );

                    if ($codebase->store_node_types
                        && !$context->collect_initializations
                    ) {
                        $codebase->analyzer->addNodeReference(
                            $statements_analyzer->getFilePath(),
                            $stmt->name,
                            $property_id,
                        );
                    }

                    // unsetting a property is a write, so the set visibility and readonly apply
                    if ($declaring_property_class !== null
                        && UnsetAnalyzer::writesFetchedProperty($context, $stmt, $stmt_type)
                    ) {
                        if (!$override_property_visibility) {
                            ClassLikeAnalyzer::checkPropertyVisibility(
                                $property_id,
                                $context,
                                $statements_analyzer,
                                new CodeLocation($statements_analyzer, $stmt),
                                $statements_analyzer->getSuppressedIssues(),
                                true,
                                true,
                            );
                        }

                        $declaring_class_storage = $codebase->classlike_storage_provider->get(
                            $declaring_property_class,
                        );

                        if (isset($declaring_class_storage->properties[$stmt->name->name])) {
                            InstancePropertyAssignmentAnalyzer::checkReadonlyPropertyWrite(
                                $statements_analyzer,
                                $stmt,
                                $property_id,
                                $declaring_class_storage->properties[$stmt->name->name],
                                $declaring_class_storage,
                                $context,
                                $stmt_var_type->reference_free && $stmt_var_type->allow_mutations,
                                $stmt->getAttribute(UnsetAnalyzer::TARGET_ATTRIBUTE) !== true,
                            );
                        }
                    }

                    AtomicPropertyFetchAnalyzer::signalFetchMutation(
                        $statements_analyzer,
                        $stmt,
                        $context,
                        $stmt_var_id,
                        $stmt_type,
                        $class_storage,
                        false,
                    );
                }
            }
        }

        // the type in scope keeps where the value came from, the read itself is still a source, also of what a
        // reference to the property takes
        if (!$in_assignment && $statements_analyzer->taint_flow_graph) {
            $stmt_type = self::addDeclaredSources($statements_analyzer, $stmt, $context, $stmt_var_id, $stmt_type);

            $statements_analyzer->node_data->setType($stmt, $stmt_type);
            $context->vars_in_scope[$var_id] = $stmt_type;
        }
    }

    /**
     * Adds the sources of the declared properties a read of a property in scope reads (`@psalm-taint-source`), not of
     * those an object reads through __get() instead
     */
    private static function addDeclaredSources(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        ?string $stmt_var_id,
        Union $stmt_type,
    ): Union {
        $prop_name = self::getPropertyName($statements_analyzer, $stmt);
        $stmt_var_type = $statements_analyzer->node_data->getType($stmt->var);

        if ($prop_name === null || $stmt_var_type === null) {
            return $stmt_type;
        }

        $codebase = $statements_analyzer->codebase;
        $lhs_type_parts = [];

        foreach ($stmt_var_type->getAtomicTypes() as $atomic) {
            // the object of a template type is one of its bound
            foreach ($atomic instanceof TTemplateParam ? $atomic->as->getAtomicTypes() : [$atomic] as $object_type) {
                if (!$object_type instanceof TNamedObject) {
                    continue;
                }

                // of an intersection, the read is of the class declaring the property, as in
                // AtomicPropertyFetchAnalyzer::analyze(), or else of the first type declaring it
                $members = [$object_type, ...$object_type->getIntersectionTypes()];
                $lhs_type_part = AtomicPropertyFetchAnalyzer::findClassWithProperty($codebase, $members, $prop_name);

                foreach ($lhs_type_part === null ? $members : [] as $member) {
                    if (!$member instanceof TNamedObject) {
                        continue;
                    }

                    $member_storage = $codebase->classlikes->getStorageFor($member->value);

                    if (isset($member_storage->declaring_property_ids[$prop_name])) {
                        $lhs_type_part = $member;
                        break;
                    }
                }

                $lhs_type_parts[] = $lhs_type_part ?? $object_type;
            }
        }

        foreach ($lhs_type_parts as $lhs_type_part) {
            if (!($class_storage = $codebase->classlikes->getStorageFor($lhs_type_part->value))) {
                continue;
            }

            // an interface without the property has it through its mixin
            if ($class_storage->is_interface && !isset($class_storage->declaring_property_ids[$prop_name])) {
                $mixin = AtomicPropertyFetchAnalyzer::findMixinWithProperty($codebase, $lhs_type_part, $prop_name);
                $class_storage = $mixin !== null ? $codebase->classlikes->getStorageFor($mixin->value) : null;

                if ($class_storage === null) {
                    continue;
                }
            }

            if (isset($class_storage->declaring_method_ids['__get'])
                && isset($class_storage->declaring_property_ids[$prop_name])
                && PropertyAccessAnalyzer::isInaccessibleFromOutside(
                    $statements_analyzer,
                    $stmt,
                    $context,
                    $class_storage->name . '::$' . $prop_name,
                    $class_storage->name,
                    $stmt_var_id,
                    false,
                )
            ) {
                continue;
            }

            $stmt_type = AtomicPropertyFetchAnalyzer::addDeclaredSource(
                $statements_analyzer,
                $stmt,
                $stmt_type,
                $class_storage,
                $prop_name,
                $context,
            );
        }

        return $stmt_type;
    }
}
