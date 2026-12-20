<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Fetch;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeChainState;
use Psalm\Internal\Analyzer\Statements\Expression\PropertyAccessAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\ImpureStaticProperty;
use Psalm\Issue\InvalidStringClass;
use Psalm\Issue\NonStaticSelfCall;
use Psalm\Issue\NullPropertyFetch;
use Psalm\Issue\ParentNotFound;
use Psalm\Issue\PossiblyNullPropertyFetch;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualPropertyFetch;
use Psalm\Node\Expr\VirtualStaticPropertyFetch;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\Name\VirtualFullyQualified;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

use function array_values;
use function count;
use function explode;
use function in_array;
use function ltrim;
use function strtolower;

/**
 * @internal
 */
final class StaticPropertyFetchAnalyzer
{
    /**
     * Marks the fetch while it is analysed as the target of an assignment, which reports a property that is not
     * defined. `.=` and `++` read the same node, so the mark is removed afterwards
     */
    public const ASSIGNMENT_TARGET_ATTRIBUTE = 'psalmStaticPropertyAssignmentTarget';

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        Context $context,
    ): bool {
        if (!self::analyzeFetch($statements_analyzer, $stmt, $context)) {
            return false;
        }

        if ($stmt->getAttribute(self::ASSIGNMENT_TARGET_ATTRIBUTE) !== true) {
            AtomicPropertyFetchAnalyzer::addPluginTaints($statements_analyzer, $stmt, $context);
        }

        return true;
    }

    /**
     * Analyses the expression that gives the name of the property (`A::$$name`)
     */
    private static function analyzeName(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr|PhpParser\Node\VarLikeIdentifier $name,
        Context $context,
    ): bool {
        if ($name instanceof PhpParser\Node\VarLikeIdentifier) {
            return true;
        }

        $was_inside_general_use = $context->inside_general_use;
        $context->inside_general_use = true;

        // the name is read even in isset mode
        $was_inside_isset = $context->inside_isset;
        $context->inside_isset = false;

        $analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $name, $context);

        $context->inside_general_use = $was_inside_general_use;
        $context->inside_isset = $was_inside_isset;

        return $analyzed;
    }

    /**
     * @return bool|null as ClassLikeAnalyzer::checkFullyQualifiedClassLikeName()
     */
    private static function checkClass(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Name $class,
        string $fq_class_name,
        Context $context,
    ): ?bool {
        if (!$context->check_classes
            || ClassLikeAnalyzer::checkTraitMemberAccess($statements_analyzer, $fq_class_name, $class)
        ) {
            return true;
        }

        return ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
            $statements_analyzer,
            $fq_class_name,
            new CodeLocation($statements_analyzer->getSource(), $class),
            $context,
            $statements_analyzer->getSuppressedIssues(),
            new ClassLikeNameOptions(context: $context, required_at_runtime: true),
        );
    }

    /**
     * Keeps the name of the class right where the method it is in is moved
     */
    private static function moveReferenceToClass(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Name $class,
        string $fq_class_name,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->getCodebase();

        if ($context->calling_method_id === null || !isset($codebase->methods_to_move[$context->calling_method_id])) {
            return;
        }

        $codebase->classlikes->airliftClassLikeReference(
            $fq_class_name,
            explode('::', $codebase->methods_to_move[$context->calling_method_id])[0],
            $statements_analyzer->getFilePath(),
            (int) $class->getAttribute('startFilePos'),
            (int) $class->getAttribute('endFilePos') + 1,
        );
    }

    private static function analyzeFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        Context $context,
    ): bool {
        if (!$stmt->class instanceof PhpParser\Node\Name) {
            return self::analyzeVariableStaticPropertyFetch($statements_analyzer, $stmt->class, $stmt, $context);
        }

        $codebase = $statements_analyzer->getCodebase();

        if (count($stmt->class->getParts()) === 1
            && in_array(strtolower($stmt->class->toString()), ['self', 'static', 'parent'], true)
        ) {
            if ($stmt->class->toString() === 'parent') {
                $fq_class_name = $statements_analyzer->getParentFQCLN();

                if ($fq_class_name === null) {
                    return !IssueBuffer::acceptsOrRecords(
                        new ParentNotFound(
                            'Cannot check property fetch on parent as this class does not extend another',
                            new CodeLocation($statements_analyzer->getSource(), $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            } else {
                if ($context->self === null) {
                    return !IssueBuffer::acceptsOrRecords(
                        new NonStaticSelfCall(
                            'Cannot use ' . strtolower($stmt->class->toString()) . ' outside class context',
                            new CodeLocation($statements_analyzer->getSource(), $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                $fq_class_name = $context->self;
            }

            if ($context->isPhantomClass($fq_class_name)) {
                return true;
            }
        } else {
            $fq_class_name = ClassLikeAnalyzer::getFQCLNFromNameReference($statements_analyzer, $stmt->class, $context);

            if ($context->isPhantomClass($fq_class_name)) {
                return true;
            }

            ConstFetchAnalyzer::checkClassDeclaredLater($statements_analyzer, $context, $stmt, $fq_class_name, null);

            $class_exists = self::checkClass($statements_analyzer, $stmt->class, $fq_class_name, $context);

            if ($class_exists !== true) {
                // a missing class that isn't reported doesn't stop the analysis
                return $class_exists === null
                    && self::analyzeName($statements_analyzer, $stmt->name, $context);
            }
        }

        $referenced_class_storage = $codebase->classlikes->getStorageFor($fq_class_name);

        if ($referenced_class_storage !== null) {
            ClassLikeAnalyzer::checkClassReferenceProhibitions(
                $statements_analyzer,
                $context,
                $referenced_class_storage,
                $referenced_class_storage->name,
                $stmt->class,
                new CodeLocation($statements_analyzer->getSource(), $stmt),
            );
        }

        if ($fq_class_name) {
            self::moveReferenceToClass($statements_analyzer, $stmt->class, $fq_class_name, $context);

            $statements_analyzer->node_data->setType(
                $stmt->class,
                new Union([new TNamedObject($fq_class_name)]),
            );
        }

        if ($stmt->name instanceof PhpParser\Node\VarLikeIdentifier) {
            $prop_name = $stmt->name->name;
        } else {
            if (!self::analyzeName($statements_analyzer, $stmt->name, $context)) {
                return false;
            }

            if (($stmt_name_type = $statements_analyzer->node_data->getType($stmt->name))
                && $stmt_name_type->isSingleStringLiteral()
            ) {
                $prop_name = $stmt_name_type->getSingleStringLiteral()->value;
            } else {
                $prop_name = null;
            }
        }

        if (!$prop_name) {
            if ($fq_class_name) {
                $codebase->analyzer->addMixedMemberName(
                    strtolower($fq_class_name) . '::$',
                    $context->calling_method_id ?: $statements_analyzer->getFileName(),
                );
            }

            return true;
        }

        if (!$fq_class_name
            || !$context->check_variables
            || ExpressionAnalyzer::isMock($fq_class_name)
        ) {
            return true;
        }

        return self::analyzeNamedProperty(
            $statements_analyzer,
            $stmt,
            $stmt->class,
            $context,
            $fq_class_name,
            $prop_name,
            $referenced_class_storage,
        );
    }

    private static function analyzeNamedProperty(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        PhpParser\Node\Name $class,
        Context $context,
        string $fq_class_name,
        string $prop_name,
        ?ClassLikeStorage $referenced_class_storage,
    ): bool {
        $codebase = $statements_analyzer->getCodebase();

        $var_id = ExpressionIdentifier::getVarId(
            $stmt,
            $context->self ?: $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        $property_id = $fq_class_name . '::$' . $prop_name;

        if ($codebase->store_node_types
            && !$context->collect_initializations
        ) {
            $codebase->analyzer->addNodeReference(
                $statements_analyzer->getFilePath(),
                $stmt->name,
                $property_id,
            );
        }

        $statements_analyzer->signalMutation(
            Capabilities::READ_GLOBALS,
            $context,
            'reading a static property',
            ImpureStaticProperty::class,
            $stmt,
        );

        if ($var_id && $context->hasVariable($var_id)) {
            $stmt_type = $context->vars_in_scope[$var_id];

            AtomicPropertyFetchAnalyzer::processUnspecialTaints(
                $statements_analyzer,
                $stmt,
                $stmt_type,
                $property_id,
                false,
            );

            // the type in scope keeps where the value came from, the read itself is still a source
            $stmt_type = AtomicPropertyFetchAnalyzer::addDeclaredSource(
                $statements_analyzer,
                $stmt,
                $stmt_type,
                $referenced_class_storage,
                $prop_name,
                $context,
            );

            $context->vars_in_scope[$var_id] = $stmt_type;
            $statements_analyzer->node_data->setType($stmt, $stmt_type);

            // the cached type skips the full analysis below, but every fetch is still checked and migrated
            $declaring_property_class = $codebase->properties->getDeclaringClassForProperty(
                $property_id,
                true,
                $statements_analyzer,
            );

            if ($declaring_property_class !== null) {
                $declaring_class_storage = $codebase->classlike_storage_provider->get($declaring_property_class);

                PropertyAccessAnalyzer::checkDeprecation(
                    $statements_analyzer,
                    $stmt,
                    $prop_name,
                    $declaring_class_storage,
                );

                if ($declaring_class_storage->properties[$prop_name]->is_static ?? false) {
                    PropertyAccessAnalyzer::checkDeclaredProperty(
                        $statements_analyzer,
                        $stmt,
                        $context,
                        $prop_name,
                        $property_id,
                        $declaring_class_storage,
                        false,
                    );
                }

                if ($codebase->alter_code) {
                    self::handleMigration(
                        $statements_analyzer,
                        $stmt,
                        $class,
                        $context,
                        $fq_class_name,
                        $declaring_property_class,
                        $prop_name,
                    );
                }
            }

            if ($codebase->collect_references) {
                // log the appearance
                $codebase->propertyExists(
                    $property_id,
                    true,
                    $statements_analyzer,
                    $context,
                    $codebase->collect_locations
                        ? new CodeLocation($statements_analyzer->getSource(), $stmt)
                        : null,
                );
            }

            if ($codebase->store_node_types
                && !$context->collect_initializations
            ) {
                $codebase->analyzer->addNodeType(
                    $statements_analyzer->getFilePath(),
                    $stmt->name,
                    $stmt_type->getId(),
                );
            }

            return true;
        }

        if (!$codebase->propertyExists(
            $property_id,
            true,
            $statements_analyzer,
            $context,
            $codebase->collect_locations
                ? new CodeLocation($statements_analyzer->getSource(), $stmt)
                : null,
        )
        ) {
            // the assignment reports the property that is not defined
            if ($context->inside_isset
                || !$context->check_classes
                || $stmt->getAttribute(self::ASSIGNMENT_TARGET_ATTRIBUTE) === true
            ) {
                return true;
            }

            PropertyAccessAnalyzer::reportUndefinedProperty(
                $statements_analyzer,
                $stmt,
                $property_id,
                false,
                is_static_property: true,
            );

            return true;
        }

        $declaring_property_class = $codebase->properties->getDeclaringClassForProperty(
            $fq_class_name . '::$' . $prop_name,
            true,
            $statements_analyzer,
        );

        if ($declaring_property_class === null) {
            return false;
        }

        $class_storage = $codebase->classlike_storage_provider->get($declaring_property_class);

        PropertyAccessAnalyzer::checkDeprecation(
            $statements_analyzer,
            $stmt,
            $prop_name,
            $class_storage,
        );

        $property = $class_storage->properties[$prop_name];

        if (!$property->is_static) {
            if ($context->inside_isset) {
                return true;
            }

            PropertyAccessAnalyzer::reportUndefinedProperty(
                $statements_analyzer,
                $stmt,
                $property_id,
                $context->inside_assignment,
                is_static_property: true,
            );

            return true;
        }

        PropertyAccessAnalyzer::checkDeclaredProperty(
            $statements_analyzer,
            $stmt,
            $context,
            $prop_name,
            $property_id,
            $class_storage,
            false,
        );

        if (ClassLikeAnalyzer::checkPropertyVisibility(
            $property_id,
            $context,
            $statements_analyzer,
            new CodeLocation($statements_analyzer->getSource(), $stmt),
            $statements_analyzer->getSuppressedIssues(),
        ) === false) {
            return false;
        }

        // unsetting a property is a write, so the set visibility applies
        if ($context->inside_unset
            && ClassLikeAnalyzer::checkPropertyVisibility(
                $property_id,
                $context,
                $statements_analyzer,
                new CodeLocation($statements_analyzer->getSource(), $stmt),
                $statements_analyzer->getSuppressedIssues(),
                true,
                true,
            ) === false
        ) {
            return false;
        }

        if ($codebase->alter_code) {
            self::handleMigration(
                $statements_analyzer,
                $stmt,
                $class,
                $context,
                $fq_class_name,
                $declaring_property_class,
                $prop_name,
            );
        }

        if ($var_id) {
            if ($property->type) {
                // `self` of a property declared in a trait is the class using it
                $self_class_storage = $class_storage->is_trait
                    ? $codebase->classlikes->getStorageFor(
                        $codebase->properties->getAppearingClassForProperty($property_id) ?? $fq_class_name,
                    ) ?? $class_storage
                    : $class_storage;

                $context->vars_in_scope[$var_id] = TypeExpander::expandUnion(
                    $codebase,
                    $property->type,
                    $self_class_storage->name,
                    $self_class_storage->name,
                    $self_class_storage->parent_class,
                );
            } else {
                $context->vars_in_scope[$var_id] = Type::getMixed();
            }

            $stmt_type = $context->vars_in_scope[$var_id];

            AtomicPropertyFetchAnalyzer::processUnspecialTaints(
                $statements_analyzer,
                $stmt,
                $stmt_type,
                $property_id,
                false,
            );
        } else {
            $stmt_type = Type::getMixed();
        }

        $stmt_type = AtomicPropertyFetchAnalyzer::addDeclaredSource(
            $statements_analyzer,
            $stmt,
            $stmt_type,
            $referenced_class_storage,
            $prop_name,
            $context,
        );

        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        if ($var_id !== null) {
            $context->vars_in_scope[$var_id] = $stmt_type;

            if ($codebase->store_node_types
                && !$context->collect_initializations
            ) {
                $codebase->analyzer->addNodeType(
                    $statements_analyzer->getFilePath(),
                    $stmt->name,
                    $stmt_type->getId(),
                );
            }
        }

        return true;
    }

    /**
     * Queues the class and property move rewrites for a static property reference (Psalter migrations).
     */
    public static function handleMigration(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        PhpParser\Node\Name $class_name,
        Context $context,
        string $fq_class_name,
        string $declaring_property_class,
        string $prop_name,
    ): void {
        $codebase = $statements_analyzer->getCodebase();
        $class_name_lc = strtolower($class_name->toString());

        if ($class_name_lc !== 'parent'
            && $class_name_lc !== 'static'
            && $codebase->classlikes->handleClassLikeReferenceInMigration(
                $codebase,
                $statements_analyzer,
                $class_name,
                $fq_class_name,
                $context,
                false,
                $class_name_lc === 'self',
            )
        ) {
            return;
        }

        $declaring_property_id = strtolower($declaring_property_class) . '::$' . $prop_name;
        $transformation = $codebase->property_transforms[$declaring_property_id] ?? null;

        if ($transformation === null) {
            return;
        }

        [$new_fq_class_name, $new_property_name] = explode('::$', $transformation);

        $file_manipulations = [];

        if (strtolower($new_fq_class_name) !== strtolower($declaring_property_class)) {
            $file_manipulations[] = new FileManipulation(
                (int) $class_name->getAttribute('startFilePos'),
                (int) $class_name->getAttribute('endFilePos') + 1,
                Type::getStringFromFQCLN(
                    $new_fq_class_name,
                    $statements_analyzer->getNamespace(),
                    $statements_analyzer->getAliasedClassesFlipped(),
                    null,
                ),
            );
        }

        $file_manipulations[] = new FileManipulation(
            (int) $stmt->name->getAttribute('startFilePos'),
            (int) $stmt->name->getAttribute('endFilePos') + 1,
            '$' . $new_property_name,
        );

        FileManipulationBuffer::add($statements_analyzer->getFilePath(), $file_manipulations);
    }

    private static function analyzeVariableStaticPropertyFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt_class,
        PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        Context $context,
    ): bool {
        NullsafeChainState::reset($stmt);

        $was_inside_general_use = $context->inside_general_use;

        $context->inside_general_use = true;

        ExpressionAnalyzer::analyze(
            $statements_analyzer,
            $stmt_class,
            $context,
        );

        $context->inside_general_use = $was_inside_general_use;

        $stmt_class_type = $statements_analyzer->node_data->getType($stmt_class) ?? Type::getMixed();

        $stmt_type = null;
        $other_atomic_types = [];
        $has_class_part = false;
        $is_abandoned = false;

        $codebase = $statements_analyzer->getCodebase();

        $receiver_state = NullsafeChainState::of($stmt_class);

        // the null of a `?->` short-circuit is added to the result below, it is not a fetch on null
        if (!$receiver_state->isNullOnlyByShortCircuit()) {
            self::checkNullClass(
                $statements_analyzer,
                $stmt,
                $stmt_class_type,
                ExpressionIdentifier::getExtendedVarId(
                    $stmt_class,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                ) ?? ExpressionIdentifier::getNameForMessage(null, $stmt_class),
            );
        }

        foreach ($stmt_class_type->getAtomicTypes() as $class_atomic_type) {
            // a fetch on null is an error, reported above
            if ($class_atomic_type instanceof TNull) {
                continue;
            }

            // The literal fast-path below otherwise bypasses the strict string-class policy.
            if ($class_atomic_type::class === TLiteralString::class
                && !$codebase->config->allow_string_standin_for_class
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidStringClass(
                        'String cannot be used as a class',
                        new CodeLocation($statements_analyzer->getSource(), $stmt_class),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            // `$object::$prop` is a static fetch on the object's class, so instance-only rules
            // (dynamic properties, __get, @property) don't apply
            $fq_class_names = $class_atomic_type instanceof TNamedObject
                ? [self::getClassNameFromObjectType($codebase, $class_atomic_type, $stmt->name)]
                : self::getClassNamesFromClassStringType($class_atomic_type);

            if ($fq_class_names !== null) {
                $fake_stmt_type = null;

                foreach ($fq_class_names as $fq_class_name) {
                    $new_stmt_name = new VirtualFullyQualified(
                        $fq_class_name,
                        $stmt_class->getAttributes(),
                    );

                    $fake_static_property = new VirtualStaticPropertyFetch(
                        $new_stmt_name,
                        $stmt->name,
                        $stmt->getAttributes(),
                    );

                    if (!self::analyzeFetch($statements_analyzer, $fake_static_property, $context)) {
                        $is_abandoned = true;
                    }

                    $fake_stmt_type = Type::combineUnionTypes(
                        $fake_stmt_type,
                        $statements_analyzer->node_data->getType($fake_static_property) ?? Type::getMixed(),
                        $codebase,
                    );
                }
            } elseif ($class_atomic_type instanceof TString) {
                // A string that doesn't name a known class can't be analyzed as an object either
                if (!$class_atomic_type instanceof TClassString
                    && !$class_atomic_type instanceof TDependentGetClass
                    && !$codebase->config->allow_string_standin_for_class
                ) {
                    IssueBuffer::maybeAdd(
                        new InvalidStringClass(
                            'String cannot be used as a class',
                            new CodeLocation($statements_analyzer->getSource(), $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                $fake_stmt_type = Type::getMixed();
            } else {
                $other_atomic_types[] = $class_atomic_type;

                continue;
            }

            $has_class_part = true;

            $stmt_type = $stmt_type
                ? Type::combineUnionTypes($stmt_type, $fake_stmt_type, $codebase)
                : $fake_stmt_type;
        }

        if ($other_atomic_types) {
            // the types that name no class are fetched from together, so that an object among them, or next to
            // them, makes an invalid one only possibly invalid
            $fake_var_name = '__fake_var_' . (string) $stmt->getAttribute('startFilePos');

            $fake_var = new VirtualVariable(
                $fake_var_name,
                $stmt_class->getAttributes(),
            );

            $context->vars_in_scope['$' . $fake_var_name] = new Union($other_atomic_types);

            $fake_instance_property = new VirtualPropertyFetch(
                $fake_var,
                $stmt->name,
                $stmt->getAttributes(),
            );

            InstancePropertyFetchAnalyzer::analyze(
                $statements_analyzer,
                $fake_instance_property,
                $context,
                false,
                true,
                $has_class_part,
                ExpressionIdentifier::getExtendedVarId(
                    $stmt_class,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                ) ?? ExpressionIdentifier::getNameForMessage(null, $stmt_class),
            );

            $fake_stmt_type = $statements_analyzer->node_data->getType($fake_instance_property) ?? Type::getMixed();

            $context->remove('$' . $fake_var_name);

            $stmt_type = $stmt_type
                ? Type::combineUnionTypes($stmt_type, $fake_stmt_type, $codebase)
                : $fake_stmt_type;
        }

        $stmt_type ??= Type::getMixed();

        // `?->` short-circuits the static fetch on its result too
        if ($receiver_state !== NullsafeChainState::None && $stmt_class_type->isNullable()) {
            $receiver_state->afterLink($stmt_type)->markOn($stmt);

            if (!$stmt_type->isNullable()) {
                $stmt_type = $stmt_type->getBuilder()->addType(new TNull)->freeze();
            }
        }

        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        return !$is_abandoned;
    }

    /**
     * Reports `$object::$property` on an object that is null or may be, as for `$object->property`
     */
    private static function checkNullClass(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        Union $stmt_class_type,
        string $class_name_for_message,
    ): void {
        if ($stmt_class_type->isNull()) {
            IssueBuffer::maybeAdd(
                new NullPropertyFetch(
                    'Cannot get property on null variable ' . $class_name_for_message,
                    new CodeLocation($statements_analyzer->getSource(), $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        } elseif ($stmt_class_type->isNullable() && !$stmt_class_type->ignore_nullable_issues) {
            IssueBuffer::maybeAdd(
                new PossiblyNullPropertyFetch(
                    'Cannot get property on possibly null variable ' . $class_name_for_message
                        . ' of type ' . $stmt_class_type->getId(),
                    new CodeLocation($statements_analyzer->getSource(), $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Returns the class to look up `$property` on in `$object::$property`: for an intersection,
     * the first of its classes that has the property.
     */
    public static function getClassNameFromObjectType(
        Codebase $codebase,
        TNamedObject $object_type,
        PhpParser\Node\Identifier|PhpParser\Node\Expr $prop_name,
    ): string {
        if ($prop_name instanceof PhpParser\Node\Identifier) {
            foreach ([$object_type, ...array_values($object_type->getIntersectionTypes())] as $type) {
                if ($type instanceof TNamedObject
                    && $codebase->properties->propertyExists(
                        $codebase,
                        $type->value . '::$' . $prop_name->name,
                        false,
                    )
                ) {
                    return $type->value;
                }
            }
        }

        return $object_type->value;
    }

    /**
     * Returns the classes named by a string type used as the class in `$class::$property`,
     * or null when the type does not name specific classes.
     *
     * @return non-empty-list<string>|null
     * @psalm-pure
     */
    public static function getClassNamesFromClassStringType(Atomic $class_type): ?array
    {
        if ($class_type instanceof TClassString) {
            return $class_type->as_type !== null ? [$class_type->as_type->value] : null;
        }

        if ($class_type instanceof TDependentGetClass) {
            $fq_class_names = [];

            foreach ($class_type->as_type->getAtomicTypes() as $object_type) {
                if (!$object_type instanceof TNamedObject) {
                    return null;
                }

                $fq_class_names[] = $object_type->value;
            }

            return $fq_class_names;
        }

        if ($class_type instanceof TLiteralString) {
            // A class string is always fully qualified, so "\Foo" and "Foo" name the same class
            $fq_class_name = ltrim($class_type->value, '\\');

            return $fq_class_name !== '' ? [$fq_class_name] : null;
        }

        return null;
    }
}
