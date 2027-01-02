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
use Psalm\Internal\Analyzer\Statements\Expression\Call\NewAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeChainState;
use Psalm\Internal\Analyzer\Statements\Expression\PropertyAccessAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\UnsetAnalyzer;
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
use Psalm\Node\VirtualNode;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Union;

use function array_values;
use function explode;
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
        if ($stmt->class instanceof PhpParser\Node\Name) {
            if (!self::analyzeName($statements_analyzer, $stmt->name, $context)
                || !self::analyzeFetch($statements_analyzer, $stmt, $stmt->class, $context)
            ) {
                return false;
            }
        } elseif (!self::analyzeVariableStaticPropertyFetch($statements_analyzer, $stmt->class, $stmt, $context)) {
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

        // the name is read even in isset() and unset()
        $was_inside_isset = $context->inside_isset;
        $context->inside_isset = false;
        $was_inside_unset = $context->inside_unset;
        $context->inside_unset = false;

        $analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $name, $context);

        $context->inside_general_use = $was_inside_general_use;
        $context->inside_isset = $was_inside_isset;
        $context->inside_unset = $was_inside_unset;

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
            new CodeLocation($statements_analyzer, $class),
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
        $codebase = $statements_analyzer->codebase;
        [$calling_fq_class_name, $calling_method_id] = $codebase->classlikes->getCodeAroundAnonymousClasses(
            $statements_analyzer,
            $context->calling_method_id,
        );

        // the class of `$object::$property` is not a name in the code, and `self`, `static` and `parent` in an
        // anonymous class move with it (the anonymous class has no name to write)
        if ($class instanceof VirtualNode
            || ($class->isSpecialClassName() && $calling_fq_class_name !== $statements_analyzer->getFQCLN())
            || $calling_method_id === null
            || !isset($codebase->methods_to_move[$calling_method_id])
        ) {
            return;
        }

        $codebase->classlikes->airliftClassLikeReference(
            $fq_class_name,
            explode('::', $codebase->methods_to_move[$calling_method_id])[0],
            $statements_analyzer->getFilePath(),
            (int) $class->getAttribute('startFilePos'),
            (int) $class->getAttribute('endFilePos') + 1,
        );
    }

    /**
     * Analyses the fetch once the expression that gives the name of the property, if any, is analysed
     */
    private static function analyzeFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        PhpParser\Node\Name $class,
        Context $context,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        if ($class->isSpecialClassName()) {
            $class_name_lc = strtolower($class->toString());

            if ($class_name_lc === 'parent') {
                $fq_class_name = $statements_analyzer->getParentFQCLN();

                if ($fq_class_name === null) {
                    return !IssueBuffer::acceptsOrRecords(
                        new ParentNotFound(
                            'Cannot check property fetch on parent as this class does not extend another',
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            } else {
                if ($context->self === null) {
                    return !IssueBuffer::acceptsOrRecords(
                        new NonStaticSelfCall(
                            'Cannot use ' . $class_name_lc . ' outside class context',
                            new CodeLocation($statements_analyzer, $stmt),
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
            $fq_class_name = ClassLikeAnalyzer::getFQCLNFromNameReference($statements_analyzer, $class, $context);

            if ($context->isPhantomClass($fq_class_name)) {
                return true;
            }

            ConstFetchAnalyzer::checkClassDeclaredLater($statements_analyzer, $context, $stmt, $fq_class_name, null);

            $class_exists = self::checkClass($statements_analyzer, $class, $fq_class_name, $context);

            if ($class_exists !== true) {
                // a missing class that isn't reported doesn't stop the analysis
                return $class_exists === null;
            }
        }

        $referenced_class_storage = $codebase->classlikes->getStorageFor($fq_class_name);

        if ($referenced_class_storage !== null) {
            ClassLikeAnalyzer::checkClassReferenceProhibitions(
                $statements_analyzer,
                $context,
                $referenced_class_storage,
                $referenced_class_storage->name,
                $class,
                new CodeLocation($statements_analyzer, $stmt),
            );
        }

        self::moveReferenceToClass($statements_analyzer, $class, $fq_class_name, $context);

        $statements_analyzer->node_data->setType($class, new Union([new TNamedObject($fq_class_name)]));

        $prop_name = InstancePropertyFetchAnalyzer::getPropertyName($statements_analyzer, $stmt) ?? '';

        if ($prop_name === '') {
            $codebase->analyzer->addMixedMemberName(
                strtolower($fq_class_name) . '::$',
                $context->calling_method_id ?: $statements_analyzer->getFileName(),
            );

            return true;
        }

        if (ExpressionAnalyzer::isMock($fq_class_name)) {
            return true;
        }

        return self::analyzeNamedProperty(
            $statements_analyzer,
            $stmt,
            $class,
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
        $codebase = $statements_analyzer->codebase;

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

        $type_in_scope = $var_id !== null && $context->hasVariable($var_id)
            ? $context->vars_in_scope[$var_id]
            : null;

        $declaring_property_class = $codebase->propertyExists(
            $property_id,
            true,
            $statements_analyzer,
            $context,
            $codebase->collect_locations
                ? new CodeLocation($statements_analyzer, $stmt)
                : null,
        )
            ? $codebase->properties->getDeclaringClassForProperty($property_id, true, $statements_analyzer)
            : null;

        $stmt_type = $type_in_scope;

        if ($declaring_property_class !== null) {
            $class_storage = $codebase->classlike_storage_provider->get($declaring_property_class);

            PropertyAccessAnalyzer::checkDeprecation(
                $statements_analyzer,
                $stmt,
                $prop_name,
                $class_storage,
            );

            // null for a property only a plugin knows
            $property = $class_storage->properties[$prop_name] ?? null;

            if ($property === null || $property->is_static) {
                $stmt_type ??= self::getDeclaredType(
                    $statements_analyzer,
                    $context,
                    $fq_class_name,
                    $prop_name,
                    $class_storage,
                    $property,
                );

                if (!self::checkAccess(
                    $statements_analyzer,
                    $stmt,
                    $context,
                    $prop_name,
                    $property_id,
                    $class_storage,
                    $stmt_type,
                    $type_in_scope !== null,
                )) {
                    return false;
                }

                if ($property?->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
                    ClassLikeAnalyzer::checkPrivateMemberThroughStatic(
                        $statements_analyzer,
                        $context,
                        $class,
                        'property',
                        '$' . $prop_name,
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
        }

        if ($stmt_type === null) {
            $is_instance_property = $declaring_property_class !== null;

            // the assignment reports the property that is not defined
            if (!$context->inside_isset
                && ($is_instance_property
                    || ($context->check_classes
                        && $stmt->getAttribute(self::ASSIGNMENT_TARGET_ATTRIBUTE) !== true))
            ) {
                PropertyAccessAnalyzer::reportUndefinedProperty(
                    $statements_analyzer,
                    $stmt,
                    $property_id,
                    $is_instance_property && $context->inside_assignment,
                    is_static_property: true,
                );
            }

            return true;
        }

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

        // the value read is set: a static property with a native type throws while it isn't initialised, one with
        // only `@var` starts as `null`; the property itself keeps its mark in scope
        $statements_analyzer->node_data->setType(
            $stmt,
            $stmt_type->initialized ? $stmt_type : $stmt_type->setProperties(['initialized' => true]),
        );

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
     * Checks the read of a static property that exists. Where it is not visible, only the read that puts its type in
     * scope reports it
     *
     * @return bool false when a plugin says that the property is not visible
     */
    private static function checkAccess(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        Context $context,
        string $prop_name,
        string $property_id,
        ClassLikeStorage $declaring_class_storage,
        Union $type,
        bool $is_in_scope,
    ): bool {
        PropertyAccessAnalyzer::checkDeclaredProperty(
            $statements_analyzer,
            $stmt,
            $context,
            $prop_name,
            $property_id,
            $declaring_class_storage,
            false,
        );

        if (!$is_in_scope
            && ClassLikeAnalyzer::checkPropertyVisibility(
                $property_id,
                $context,
                $statements_analyzer,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
            ) === false
        ) {
            return false;
        }

        // unsetting an element of the property is a write, so the set visibility applies
        return !UnsetAnalyzer::writesFetchedProperty($context, $stmt, $type)
            || ClassLikeAnalyzer::checkPropertyVisibility(
                $property_id,
                $context,
                $statements_analyzer,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
                true,
                true,
            ) !== false;
    }

    private static function getDeclaredType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $fq_class_name,
        string $prop_name,
        ClassLikeStorage $declaring_class_storage,
        ?PropertyStorage $property,
    ): Union {
        $codebase = $statements_analyzer->codebase;

        $type = $codebase->properties->property_type_provider->getPropertyType(
            $fq_class_name,
            $prop_name,
            true,
            $statements_analyzer,
            $context,
        ) ?? $property?->type;

        if ($type === null) {
            return Type::getMixed();
        }

        $self_class_storage = $codebase->properties->getSelfStorage(
            $declaring_class_storage,
            $fq_class_name . '::$' . $prop_name,
        );

        return AtomicPropertyFetchAnalyzer::evaluateUndecidedConditionals(
            $codebase,
            TypeExpander::expandUnion(
                $codebase,
                $type,
                $self_class_storage->name,
                $self_class_storage->name,
                $self_class_storage->parent_class,
            ),
        );
    }

    /**
     * Queues the class and property move rewrites for a static property reference (Psalter migrations).
     */
    private static function handleMigration(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        PhpParser\Node\Name $class_name,
        Context $context,
        string $fq_class_name,
        string $declaring_property_class,
        string $prop_name,
    ): void {
        $codebase = $statements_analyzer->codebase;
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

        $name_end = (int) $stmt->name->getAttribute('endFilePos');

        $file_manipulations[] = new FileManipulation(
            (int) $stmt->name->getAttribute('startFilePos'),
            $name_end + 1,
            match (true) {
                $stmt->name instanceof PhpParser\Node\VarLikeIdentifier => '$' . $new_property_name,
                // `A::${'name'}` ends after its name, which is an expression
                (int) $stmt->getAttribute('endFilePos') > $name_end => '\'' . $new_property_name . '\'',
                default => $new_property_name,
            },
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

        // unset() of an item of the property only reads the class
        $was_inside_unset = $context->inside_unset;
        $context->inside_unset = false;

        ExpressionAnalyzer::analyze(
            $statements_analyzer,
            $stmt_class,
            $context,
        );

        $context->inside_general_use = $was_inside_general_use;
        $context->inside_unset = $was_inside_unset;

        $stmt_class_type = $statements_analyzer->node_data->getType($stmt_class) ?? Type::getMixed();

        $stmt_type = null;
        $other_atomic_types = [];
        $is_abandoned = false;

        $codebase = $statements_analyzer->codebase;

        $receiver_state = NullsafeChainState::of($stmt_class);

        $class_name_for_message = ExpressionIdentifier::getNameForMessage(
            NullsafeAnalyzer::getDisplayName(
                ExpressionIdentifier::getExtendedVarId(
                    $stmt_class,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                ),
                $statements_analyzer->getFilePath(),
            ),
            $stmt_class,
        );

        // the null of a `?->` short-circuit is added to the result below, it is not a fetch on null
        if (!$receiver_state->isNullOnlyByShortCircuit()) {
            self::checkNullClass(
                $statements_analyzer,
                $stmt,
                $stmt_class_type,
                $class_name_for_message,
            );
        }

        foreach (self::getReceiverTypes($stmt_class_type) as $class_atomic_type) {
            // a fetch on null is an error, reported above
            if ($class_atomic_type instanceof TNull) {
                continue;
            }

            $class_atomic_type = NewAnalyzer::getStringPart($class_atomic_type);

            // the class of `object{a: int}&Foo` is `Foo`
            if ($class_atomic_type instanceof TObjectWithProperties) {
                $class_atomic_type = $class_atomic_type->getIntersectionWithClassFirst() ?? $class_atomic_type;
            }

            // The literal fast-path below otherwise bypasses the strict string-class policy.
            if ($class_atomic_type::class === TLiteralString::class
                && !$codebase->config->allow_string_standin_for_class
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidStringClass(
                        'String cannot be used as a class',
                        new CodeLocation($statements_analyzer, $stmt_class),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            // the other types are fetched from by InstancePropertyFetchAnalyzer, which analyses the name
            if ($stmt_type === null
                && ($class_atomic_type instanceof TNamedObject || $class_atomic_type instanceof TString)
                && !self::analyzeName($statements_analyzer, $stmt->name, $context)
            ) {
                return false;
            }

            // `$object::$prop` is a static fetch on the object's class, so instance-only rules
            // (dynamic properties, __get, @property) don't apply
            $fq_class_names = self::getClassNames(
                $codebase,
                $class_atomic_type,
                InstancePropertyFetchAnalyzer::getPropertyName($statements_analyzer, $stmt),
            );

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

                    if (!self::analyzeFetch($statements_analyzer, $fake_static_property, $new_stmt_name, $context)) {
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
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                $fake_stmt_type = Type::getMixed();
            } else {
                $other_atomic_types[] = $class_atomic_type;

                continue;
            }

            $stmt_type = Type::combineUnionTypes($stmt_type, $fake_stmt_type, $codebase);
        }

        if ($other_atomic_types !== []) {
            // the types that name no class are fetched from together, so that an object among them, or next to
            // them, makes an invalid one only possibly invalid
            $fake_var_name = '__fake_var_' . (string) $stmt->getAttribute('startFilePos');

            $fake_var = new VirtualVariable(
                $fake_var_name,
                $stmt_class->getAttributes(),
            );

            $context->vars_in_scope['$' . $fake_var_name] = new Union($other_atomic_types, [
                'kind_from_docblock' => $stmt_class_type->kind_from_docblock,
            ]);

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
                $stmt_type !== null,
                $class_name_for_message,
            );

            $fake_stmt_type = $statements_analyzer->node_data->getType($fake_instance_property) ?? Type::getMixed();

            $context->remove('$' . $fake_var_name);

            $stmt_type = Type::combineUnionTypes($stmt_type, $fake_stmt_type, $codebase);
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
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        } elseif ($stmt_class_type->isNullable() && !$stmt_class_type->ignore_nullable_issues) {
            IssueBuffer::maybeAdd(
                new PossiblyNullPropertyFetch(
                    'Cannot get property on possibly null variable ' . $class_name_for_message
                        . ' of type ' . $stmt_class_type->getId(),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * The types of the class of `$class::$property`, with the bound of a template that is always an object of a known
     * class in place of the template
     *
     * @return list<Atomic>
     * @psalm-pure
     */
    public static function getReceiverTypes(Union $class_type): array
    {
        $receiver_types = [];

        foreach ($class_type->getAtomicTypes() as $atomic_type) {
            $object_types = [];

            if ($atomic_type instanceof TTemplateParam) {
                foreach (self::getReceiverTypes($atomic_type->as) as $bound_type) {
                    if (!$bound_type instanceof TNamedObject) {
                        $object_types = [];

                        break;
                    }

                    foreach ($atomic_type->extra_types as $extra_type) {
                        $bound_type = $bound_type->addIntersectionType($extra_type);
                    }

                    $object_types[] = $bound_type;
                }
            }

            $receiver_types = [...$receiver_types, ...($object_types === [] ? [$atomic_type] : $object_types)];
        }

        return $receiver_types;
    }

    /**
     * Returns the classes to look up `$property` on in `$class::$property`, or null when the type does not name
     * specific classes.
     *
     * @return non-empty-list<string>|null
     */
    public static function getClassNames(Codebase $codebase, Atomic $class_type, ?string $prop_name): ?array
    {
        if ($class_type instanceof TObjectWithProperties) {
            $class_type = $class_type->getIntersectionWithClassFirst() ?? $class_type;
        }

        return $class_type instanceof TNamedObject
            ? [self::getClassNameFromObjectType($codebase, $class_type, $prop_name)]
            : self::getClassNamesFromClassStringType($class_type);
    }

    /**
     * Returns the class to look up `$property` on in `$object::$property`: for an intersection,
     * the first of its classes that has the property.
     */
    private static function getClassNameFromObjectType(
        Codebase $codebase,
        TNamedObject $object_type,
        ?string $prop_name,
    ): string {
        if ($prop_name !== null && $prop_name !== '') {
            foreach ([$object_type, ...array_values($object_type->getIntersectionTypes())] as $type) {
                if ($type instanceof TNamedObject
                    && $codebase->properties->propertyExists(
                        $codebase,
                        $type->value . '::$' . $prop_name,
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
    private static function getClassNamesFromClassStringType(Atomic $class_type): ?array
    {
        if ($class_type instanceof TTemplateParamClass) {
            $bound_objects = $class_type->getBoundNamedObjects();
            if ($bound_objects !== null) {
                $fq_class_names = [];
                foreach ($bound_objects as $bound_object) {
                    $fq_class_names[] = $bound_object->value;
                }
                return $fq_class_names;
            }
        }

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
