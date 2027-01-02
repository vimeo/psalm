<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Fetch;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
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
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\Union;

use function array_all;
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
    /** Set on a fetch that is compared to `null`, which is how to test that a property without native type is not set */
    public const COMPARED_TO_NULL = 'psalmComparedToNull';

    /**
     * Set on a fetch that takes a reference, which reads nothing: an uninitialized property that can hold null gets it
     */
    public const REFERENCE_TO_NULL_ATTRIBUTE = 'psalmReferenceToNull';

    /**
     * The property an already analyzed fetch names: an identifier or a single string literal.
     *
     * @psalm-capabilities read-props
     */
    public static function getPropertyName(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch|PhpParser\Node\Expr\StaticPropertyFetch $stmt,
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
            // the name is read even in isset() and unset()
            $was_inside_isset = $context->inside_isset;
            $context->inside_isset = false;
            $was_inside_unset = $context->inside_unset;
            $context->inside_unset = false;

            $name_analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $stmt->name, $context);

            $context->inside_isset = $was_inside_isset;
            $context->inside_unset = $was_inside_unset;

            if ($name_analyzed === false) {
                $context->inside_general_use = $was_inside_general_use;

                return false;
            }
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
                $stmt_var_id,
                $in_assignment,
            );

            // the target of an assignment is written, and a `$object::$property` read is StaticPropertyFetchAnalyzer's
            if (!$in_assignment && !$is_static_access) {
                AtomicPropertyFetchAnalyzer::addPluginTaints($statements_analyzer, $stmt, $context);
            }

            return true;
        }

        if ($stmt_var_id && $context->hasVariable($stmt_var_id)) {
            $stmt_var_type = $context->vars_in_scope[$stmt_var_id];
        } else {
            $stmt_var_type = $statements_analyzer->node_data->getType($stmt->var);
        }

        if (!$stmt_var_type) {
            return true;
        }

        // A bare type variable minted for a class template stands for the object
        // inferred at its construction site; resolve it so the property is
        // fetched on that object rather than being rejected as a non-object, as
        // MethodCallAnalyzer does for method-call receivers. Only top-level
        // variables resolve: one nested in a generic object stays live.
        $stmt_var_type = TypeVariableResolver::resolveTopLevel($stmt_var_type, $codebase);
        $stmt_var_type = TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $stmt_var_type);

        if ($stmt_var_type->isNull()) {
            $name_for_message = ExpressionIdentifier::getNameForMessage($var_id_in_message, $stmt->var);
            $code_location = new CodeLocation($statements_analyzer, $stmt);

            IssueBuffer::maybeAdd(
                $other_parts_are_valid
                    ? new PossiblyNullPropertyFetch(
                        'Cannot get property on possibly null variable ' . $name_for_message . ' of type null',
                        $code_location,
                    )
                    : new NullPropertyFetch(
                        'Cannot get property on null variable ' . $name_for_message,
                        $code_location,
                    ),
                $statements_analyzer->getSuppressedIssues(),
            );

            $statements_analyzer->node_data->setType($stmt, Type::getNull());

            return true;
        }

        if ($stmt_var_type->isNever()) {
            // a property of a value that can't exist is never fetched (a loop's first pass narrowing null away)
            $statements_analyzer->node_data->setType($stmt, CastAnalyzer::getNeverFrom($stmt_var_type));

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
                        . ' of type ' . (string) $stmt_var_type,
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

            self::addNodeType($statements_analyzer, $stmt, $context, $stmt_var_type);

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
                    $intersections = self::templateWithExtras($lhs_type_part);

                    if ($intersections !== null) {
                        $var_atomic_types = array_merge($var_atomic_types, $intersections);
                        continue;
                    }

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

        $stmt_type = self::addNulls(
            $statements_analyzer,
            $stmt,
            $context,
            $stmt_type,
            $stmt_var_type,
            $missing_in_isset && (!$stmt_var_type->isSingleAtomic() || count($prop_names) > 1),
            $is_static_access,
        );

        if ($stmt_type) {
            self::addNodeType($statements_analyzer, $stmt, $context, $stmt_type);
        }

        // a typed property of a class that has no constructor starts uninitialized, so isset() on it asks something
        if ($context->inside_isset
            && $stmt_type
            && !$stmt_type->ignore_isset
            && array_any(
                self::getObjects($stmt_var_type),
                static fn(TNamedObject $object_type): bool => array_any(
                    $prop_names,
                    static fn(string $name): bool => self::isLeftUninitialized($codebase, $object_type, $name),
                ),
            )
        ) {
            $stmt_type = $stmt_type->setProperties(['ignore_isset' => true, 'initialized' => false]);
            $statements_analyzer->node_data->setType($stmt, $stmt_type);
        }

        if ($invalid_fetch_types !== []) {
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
            $context->vars_in_scope[$var_id] = $stmt_type ?? Type::getMixed();
        }

        if (!$in_assignment && !$is_static_access) {
            AtomicPropertyFetchAnalyzer::addPluginTaints($statements_analyzer, $stmt, $context);
        }

        return true;
    }

    /**
     * The types a template intersected with extra types stands for: each bound type with the extra types, as
     * `T&Foo` with `T of A|B` is `(A&Foo)|(B&Foo)`, null when the bound cannot be intersected with the extra types
     *
     * @return list<Atomic>|null
     */
    private static function templateWithExtras(TTemplateParam $template): ?array
    {
        $extra_types = $template->extra_types;

        if ($extra_types === []) {
            return null;
        }

        $types = [];

        foreach ($template->as->getAtomicTypes() as $bound_type) {
            if ($bound_type instanceof TNamedObject || $bound_type instanceof TObjectWithProperties) {
                $types[] = $bound_type->setIntersectionTypes([
                    ...$bound_type->getIntersectionTypes(),
                    ...$extra_types,
                ]);
                continue;
            }

            if ($bound_type instanceof TTemplateParam) {
                $types[] = $bound_type->setIntersectionTypes([
                    ...$bound_type->getIntersectionTypes(),
                    ...$extra_types,
                ]);
                continue;
            }

            if ($bound_type instanceof TIterable
                || $bound_type instanceof TCallableObject
                || $bound_type instanceof TObject
                || $bound_type instanceof TMixed
            ) {
                $primary = null;
                $remaining = $extra_types;

                foreach ($remaining as $key => $extra_type) {
                    if ($extra_type instanceof TNamedObject || $extra_type instanceof TObjectWithProperties) {
                        $primary = $extra_type;
                        unset($remaining[$key]);
                        break;
                    }
                }

                if ($primary === null) {
                    $types[] = $bound_type;
                    continue;
                }

                if ($bound_type instanceof TIterable || $bound_type instanceof TCallableObject) {
                    $remaining[$bound_type->getKey()] = $bound_type;
                }

                $types[] = $primary->setIntersectionTypes([...$primary->getIntersectionTypes(), ...$remaining]);
                continue;
            }
        }

        return $types === [] ? null : $types;
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function addNodeType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        Union $type,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if ($codebase->store_node_types && !$context->collect_initializations) {
            $codebase->analyzer->addNodeType($statements_analyzer->getFilePath(), $stmt->name, $type->getId());
        }
    }

    /**
     * The objects of the type, a template being what it is bound to
     *
     * @return list<TNamedObject>
     * @psalm-pure
     */
    public static function getObjects(Union $type): array
    {
        $objects = [];
        $atomic_types = array_values($type->getAtomicTypes());

        while ($atomic_type = array_shift($atomic_types)) {
            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = [...$atomic_types, ...CastAnalyzer::getTemplateBoundAtomics($atomic_type)];
            } elseif ($atomic_type instanceof TNamedObject) {
                $objects[] = $atomic_type;
            }
        }

        return $objects;
    }

    /**
     * Whether a typed property may be read before anything set it: it has no default, is not promoted, and no
     * constructor of the class or its parents assigns it
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function isLeftUninitialized(
        Codebase $codebase,
        TNamedObject $object_type,
        string $property_name,
    ): bool {
        if (!$codebase->classExists($object_type->value)) {
            return false;
        }

        $storage = $codebase->classlike_storage_provider->get($object_type->value);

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

        return array_all(
            $class_storages,
            static fn(ClassLikeStorage $class_storage): bool => !(
                $class_storage->methods['__construct']->this_property_mutations[$property_name] ?? false
            ),
        );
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
                    || PropertyAccessAnalyzer::findMixinWithProperty($codebase, $part, $property_name, false) !== null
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

        $prop_name = self::getPropertyName($statements_analyzer, $stmt);
        $stmt_var_type = $statements_analyzer->node_data->getType($stmt->var);

        if ($prop_name !== null && $stmt_var_type !== null) {
            $stmt_type = AtomicPropertyFetchAnalyzer::narrowToEnumCases(
                $statements_analyzer->codebase,
                $stmt_type,
                $stmt_var_type,
                $prop_name,
            );
        }

        $was_initialized = $stmt_type->initialized;

        // we don't need to check anything
        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        $statements_analyzer->countMixed($context, false);

        self::addNodeType($statements_analyzer, $stmt, $context, $stmt_type);

        if ($prop_name !== null && $stmt_var_type !== null) {
            $object_types = self::getObjects($stmt_var_type);

            if ($stmt_var_id === '$this' && !$stmt_type->initialized && $context->collect_initializations) {
                $stmt_type = self::checkInitialized(
                    $statements_analyzer,
                    $stmt,
                    $context,
                    $var_id,
                    $prop_name,
                    $object_types,
                    $stmt_type,
                    $in_assignment,
                );
            }

            $parent_nodes = [];

            foreach ($object_types as $object_type) {
                $parent_nodes += self::checkScopedPropertyOf(
                    $statements_analyzer,
                    $stmt,
                    $context,
                    $object_type,
                    $prop_name,
                    $stmt_var_id,
                    $stmt_var_type,
                    $stmt_type,
                    $in_assignment,
                )->parent_nodes;
            }

            if ($object_types !== []) {
                $stmt_type = $stmt_type->setParentNodes($parent_nodes, true);
            }
        }

        $statements_analyzer->node_data->setType(
            $stmt,
            !$was_initialized
                && $prop_name !== null
                && $stmt_var_type !== null
                && $stmt_var_id === '$this'
                && $stmt->getAttribute(self::COMPARED_TO_NULL) === true
                && self::startsAsNull($statements_analyzer, $stmt_var_type, $prop_name)
                ? Type::combineUnionTypes($stmt_type, Type::getNull())
                : $stmt_type,
        );

        // isset() on a property doesn't initialize it where it is false: the branch where it is true does (see
        // SimpleAssertionReconciler), so the context keeps what it knew, as after the read of a property that a write
        // under another name may have initialized
        $context->vars_in_scope[$var_id] = $context->inside_isset
            || (!$in_assignment
                && $prop_name !== null
                && InstancePropertyAssignmentAnalyzer::isPossiblyInitialized($context, $prop_name, false))
            ? $stmt_type->setProperties(['initialized' => $was_initialized])
            : $stmt_type;
    }

    /**
     * Whether a property that the method has not set may be null: it has no native type, so PHP starts it at null.
     * A closure may run once it is set.
     *
     * @psalm-capabilities read-props
     */
    public static function startsAsNull(
        StatementsAnalyzer $statements_analyzer,
        Union $object_type,
        string $prop_name,
    ): bool {
        if (!$statements_analyzer->getSource() instanceof MethodAnalyzer) {
            return false;
        }

        foreach ($object_type->getAtomicTypes() as $object) {
            if ($object instanceof TNamedObject) {
                $storage = $statements_analyzer->codebase->properties->findStorage(
                    $object->value . '::$' . $prop_name,
                );

                return $storage !== null && $storage->signature_type === null && $storage->hook_get === null;
            }
        }

        return false;
    }

    /**
     * Reports the read of a property of `$this` that the constructor has not initialized yet, and returns its type
     *
     * @param list<TNamedObject> $object_types
     */
    private static function checkInitialized(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        string $var_id,
        string $prop_name,
        array $object_types,
        Union $stmt_type,
        bool $in_assignment,
    ): Union {
        $codebase = $statements_analyzer->codebase;
        $property_id = null;

        foreach ($object_types as $object_type) {
            if ($codebase->classExists($object_type->value, null, $context)) {
                $property_id = $object_type->value . '::$' . $prop_name;
            }
        }

        if ($property_id === null) {
            return $stmt_type;
        }

        $property_storage = $codebase->properties->findStorage($property_id);

        // the get hook gives the value
        if ($property_storage?->is_virtual === true
            && $property_storage->hook_get !== null
            && !$context->inside_isset
        ) {
            return $stmt_type->setProperties(['initialized' => true]);
        }

        if ($context->reads_of_unset_properties !== null
            && !$context->inside_isset
            && !$context->inside_unset
            && !$in_assignment
        ) {
            $context->reads_of_unset_properties->property_names[$prop_name] = true;
        }

        $source = $statements_analyzer->getSource();

        if (!$source instanceof FunctionLikeAnalyzer
            || $source->getMethodName() !== '__construct'
            || $context->inside_unset
        ) {
            return $stmt_type;
        }

        // the null of the type in scope may only come from a check before; a child class can give a template a null
        $declared_type = $property_storage?->type;
        $declared_nullable = $declared_type !== null
            && ($declared_type->isNullable() || ($declared_type->hasTemplate() && !$stmt_type->hasTemplate()));

        // null accepts an item where the property accepts the array it makes
        $written_type = $stmt_type->isNull() ? $declared_type ?? Type::getMixed() : $stmt_type;

        if ($context->inside_isset
            // writing an offset creates an uninitialized property that accepts an array, unless it is readonly
            || ($in_assignment
                && ($written_type->hasArray() || $written_type->hasIterable() || $written_type->hasMixed())
                && $property_storage?->native_readonly === false
            )
            || ($context->inside_assignment && $stmt_type->isNullable() && $declared_nullable)
        ) {
            return $stmt_type->setProperties(['initialized' => true, 'ignore_isset' => true]);
        }

        if (InstancePropertyAssignmentAnalyzer::isPossiblyInitialized(
            $context,
            $prop_name,
            $property_storage?->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE,
        )) {
            return $in_assignment ? $stmt_type : $stmt_type->setProperties(['initialized' => true]);
        }

        $signature_type = $property_storage?->signature_type;
        $can_hold_null = $signature_type === null || $signature_type->isNullable() || $signature_type->hasMixed();
        $is_set_to_null = $can_hold_null && $stmt->getAttribute(self::REFERENCE_TO_NULL_ATTRIBUTE) === true;

        // reading a property with a native type throws, only one without starts as null
        $starts_as_null = $signature_type === null;

        if (!$is_set_to_null && (!$starts_as_null || $stmt->getAttribute(self::COMPARED_TO_NULL) !== true)) {
            IssueBuffer::maybeAdd(
                new UninitializedProperty(
                    'Cannot use uninitialized property ' . $var_id,
                    new CodeLocation($statements_analyzer, $stmt),
                    $var_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        return $starts_as_null || $is_set_to_null
            ? $stmt_type->getBuilder()->addType(new TNull)->freeze()->setProperties(['ignore_nullable_issues' => false])
            : $stmt_type;
    }

    /**
     * Checks the fetch of a property whose type is in scope on one of the objects it is fetched on, and returns the
     * type with what flows into it from there
     */
    private static function checkScopedPropertyOf(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        TNamedObject $object_type,
        string $prop_name,
        ?string $stmt_var_id,
        Union $stmt_var_type,
        Union $stmt_type,
        bool $in_assignment,
    ): Union {
        $codebase = $statements_analyzer->codebase;
        $is_class = $codebase->classExists($object_type->value, null, $context);

        if (!$is_class && !$codebase->interfaceExists($object_type->value, null, $context)) {
            return $stmt_type;
        }

        $class_storage = $codebase->classlike_storage_provider->get($object_type->value);
        $override_property_visibility = !$is_class && $class_storage->override_property_visibility;
        $property_id = $object_type->value . '::$' . $prop_name;

        $property_exists = $codebase->propertyExists(
            $property_id,
            true,
            $statements_analyzer,
            $context,
            $codebase->collect_locations ? new CodeLocation($statements_analyzer, $stmt) : null,
        );

        $is_read_by_getter = PropertyAccessAnalyzer::callsMagicMethod(
            $statements_analyzer,
            $stmt,
            $context,
            $object_type->value,
            $prop_name,
            $property_exists,
            $stmt_var_id,
            new MethodIdentifier($object_type->value, '__get'),
            false,
        );

        // the object whose __get() is called, also for a property its mixin documents
        $getter_receiver = $is_read_by_getter && !isset($class_storage->pseudo_property_get_types['$' . $prop_name])
            ? $object_type
            : null;

        if (!$property_exists
            && PropertyAccessAnalyzer::isPropertyOfSelfOnChild(
                $statements_analyzer,
                $stmt,
                $context,
                $object_type->value,
                $prop_name,
                false,
            )
        ) {
            $property_id = $context->self . '::$' . $prop_name;
        } elseif (!$is_class
            || !$property_exists
            || $is_read_by_getter
            || PropertyAccessAnalyzer::isInheritedFromInterface($codebase, $object_type->value, $prop_name)
        ) {
            $intersection_types = $object_type->getIntersectionTypes();
            $receiver = null;

            // a shape only narrows the type
            if (AtomicPropertyFetchAnalyzer::findShapeWithProperty($intersection_types, $prop_name) === null) {
                $receiver = PropertyAccessAnalyzer::findPartDeclaringProperty(
                    $codebase,
                    $is_class ? $intersection_types : [$object_type, ...$intersection_types],
                    $prop_name,
                    $context->self,
                    false,
                );

                if ($receiver === null
                    && (!$property_exists || $is_read_by_getter)
                    && !isset($class_storage->pseudo_property_get_types['$' . $prop_name])
                ) {
                    $receiver = PropertyAccessAnalyzer::findMixinWithProperty(
                        $codebase,
                        $object_type,
                        $prop_name,
                        false,
                    )['type'] ?? null;
                } elseif ($receiver !== null) {
                    $getter_receiver = null;
                }
            }

            if ($receiver !== null) {
                $object_type = $receiver;
                $class_storage = $codebase->classlike_storage_provider->get($object_type->value);
                $property_id = $object_type->value . '::$' . $prop_name;
                $is_read_by_getter = !$codebase->propertyExists($property_id, true, $statements_analyzer, $context);
            } elseif (!$is_class && !$property_exists) {
                return $stmt_type;
            }
        }

        // the dynamic property holds what was assigned to it and what the object holds under its name
        if ($codebase->classlikes->isUniversalObjectCrate($object_type->value, $prop_name)) {
            return $stmt_type->addParentNodes(AtomicPropertyFetchAnalyzer::getDynamicPropertyType(
                $statements_analyzer,
                $stmt,
                $stmt_var_type,
                $prop_name,
            )->parent_nodes);
        }

        AtomicPropertyFetchAnalyzer::processTaints(
            $statements_analyzer,
            $stmt,
            $stmt_type,
            $property_id,
            $class_storage,
            $in_assignment,
            $context,
        );

        // a property read through __get() holds what the call returns, whatever narrowed its type
        if ($getter_receiver !== null && !$in_assignment && $statements_analyzer->data_flow_graph) {
            $getter_type = AtomicPropertyFetchAnalyzer::analyzeMagicGetterCall(
                $statements_analyzer,
                $stmt,
                $context,
                $getter_receiver,
                $prop_name,
            );

            if ($getter_type) {
                $stmt_type = $stmt_type->addParentNodes($getter_type->parent_nodes);
            }
        } elseif ($is_read_by_getter
            && !$in_assignment
            && $statements_analyzer->taint_flow_graph
            && isset($class_storage->pseudo_property_get_types['$' . $prop_name])
        ) {
            $stmt_type = $stmt_type->addParentNodes(AtomicPropertyFetchAnalyzer::getNodesOfDocumentedGetterCall(
                $statements_analyzer,
                $stmt,
                $context,
                $object_type,
                $prop_name,
            ));
        }

        if ($codebase->store_node_types && !$context->collect_initializations) {
            $codebase->analyzer->addNodeReference(
                $statements_analyzer->getFilePath(),
                $stmt->name,
                $property_id,
            );
        }

        $declaring_property_class = $codebase->properties->getDeclaringClassForProperty(
            $property_id,
            true,
            $statements_analyzer,
        );

        // __get() is what the code reads then, not the property it hides
        if ($declaring_property_class !== null && !$is_read_by_getter) {
            PropertyAccessAnalyzer::handleRename($statements_analyzer, $stmt, $declaring_property_class, $prop_name);

            $declaring_class_storage = $codebase->classlike_storage_provider->get($declaring_property_class);
            $property_storage = $declaring_class_storage->properties[$prop_name] ?? null;

            // the read is a source of its own, also of what a reference to the property takes
            if (!$in_assignment) {
                $stmt_type = AtomicPropertyFetchAnalyzer::addDeclaredSource(
                    $statements_analyzer,
                    $stmt,
                    $stmt_type,
                    $class_storage,
                    $prop_name,
                    $context,
                );
            }

            AtomicPropertyFetchAnalyzer::checkWriteOnlyVirtualPropertyRead(
                $statements_analyzer,
                $stmt,
                $property_id,
                $property_storage,
                $class_storage,
            );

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
                false,
            );

            // unsetting a property is a write, so the set visibility and readonly apply
            if (UnsetAnalyzer::writesFetchedProperty($context, $stmt, $stmt_type)) {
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

                if ($property_storage !== null) {
                    InstancePropertyAssignmentAnalyzer::checkReadonlyPropertyWrite(
                        $statements_analyzer,
                        $stmt,
                        $property_id,
                        $property_storage,
                        $declaring_class_storage,
                        $context,
                        $stmt_var_type->reference_free && $stmt_var_type->allow_mutations,
                        $stmt->getAttribute(UnsetAnalyzer::TARGET_ATTRIBUTE) !== true,
                    );
                }
            }
        } elseif (UnsetAnalyzer::writesFetchedProperty($context, $stmt, $stmt_type)
            && !isset($class_storage->declaring_method_ids['__unset'])
        ) {
            InstancePropertyAssignmentAnalyzer::checkDynamicPropertyWrite(
                $statements_analyzer,
                $stmt,
                $property_id,
                $class_storage,
                $context,
            );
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

        return $stmt_type;
    }

    /**
     * Adds to the type of the property the null that the fetch gives where the receiver is null or has no such property
     */
    private static function addNulls(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\PropertyFetch $stmt,
        Context $context,
        ?Union $stmt_type,
        Union $stmt_var_type,
        bool $may_be_missing,
        bool $is_static_access,
    ): ?Union {
        $receiver_state = NullsafeChainState::of($stmt->var);
        $may_be_null = $stmt_var_type->isNullable() && !$stmt_var_type->ignore_nullable_issues;

        // a member of the union (or a name) that has no such property gives null to isset(), whatever the others give,
        // and so does an object that may be null or not set; a property none of them declares stays unknown
        if (($may_be_missing
                || ($context->inside_isset
                    && ($stmt_var_type->possibly_undefined
                        || $stmt_var_type->possibly_undefined_from_try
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
            // an ignored null of the receiver does not hide the null of the property itself
            $ignore_null = $stmt_var_type->ignore_nullable_issues
                && ($stmt_type->ignore_nullable_issues || !$stmt_type->isNullable());

            $stmt_type = $stmt_type->getBuilder()->addType(new TNull)->freeze()
                ->setProperties(['ignore_nullable_issues' => $ignore_null]);
            $statements_analyzer->node_data->setType($stmt, $stmt_type);
        }

        return $stmt_type;
    }
}
