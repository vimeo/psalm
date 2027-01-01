<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Assignment;

use PhpParser;
use PhpParser\Node\Expr\StaticPropertyFetch;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\StaticPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\PropertyAccessAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\FileManipulation\PropertyWrites;
use Psalm\Internal\Incremental\ReadRecorder;
use Psalm\Issue\ImpureStaticProperty;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function array_any;
use function array_diff_key;
use function count;
use function strcspn;
use function strncasecmp;
use function strpos;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class StaticPropertyAssignmentAnalyzer
{
    /**
     * Checks the write of a static property the caller has fetched as the target of an assignment
     *
     * @param bool $is_rebound whether the property is bound to a reference, not assigned a value
     * @return bool false when a plugin says that the property is not visible
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        StaticPropertyFetch $stmt,
        ?PhpParser\Node\Expr $assignment_value,
        Union $assignment_value_type,
        Context $context,
        bool $is_rebound = false,
    ): bool {
        $statements_analyzer->signalMutation(
            Capabilities::WRITE_GLOBALS,
            $context,
            'writing a static property',
            ImpureStaticProperty::class,
            $stmt,
        );

        $class_type = $statements_analyzer->node_data->getType($stmt->class);
        $prop_name = InstancePropertyFetchAnalyzer::getPropertyName($statements_analyzer, $stmt) ?? '';

        PropertyWrites::record($statements_analyzer, $context, $stmt, $assignment_value_type);

        if ($class_type === null || $prop_name === '') {
            return true;
        }

        $codebase = $statements_analyzer->codebase;
        $assigned_properties = [];
        $stored_type = null;

        foreach (StaticPropertyFetchAnalyzer::getReceiverTypes($class_type) as $receiver_type) {
            $fq_class_names = StaticPropertyFetchAnalyzer::getClassNames($codebase, $receiver_type, $prop_name) ?? [];

            foreach ($fq_class_names as $fq_class_name) {
                $property_id = $fq_class_name . '::$' . $prop_name;

                if ($codebase->store_node_types && !$context->collect_initializations) {
                    $codebase->analyzer->addNodeReference(
                        $statements_analyzer->getFilePath(),
                        $stmt->class,
                        $fq_class_name,
                    );
                }

                if (!$codebase->propertyExists($property_id, false, $statements_analyzer, $context)) {
                    PropertyAccessAnalyzer::reportUndefinedProperty(
                        $statements_analyzer,
                        $stmt,
                        $property_id,
                        true,
                        is_static_property: true,
                    );

                    continue;
                }

                if (ClassLikeAnalyzer::checkPropertyVisibility(
                    $property_id,
                    $context,
                    $statements_analyzer,
                    new CodeLocation($statements_analyzer, $stmt),
                    $statements_analyzer->getSuppressedIssues(),
                    true,
                    true,
                ) === false) {
                    return false;
                }

                $assigned_property = self::getAssignedProperty(
                    $statements_analyzer,
                    $stmt,
                    $fq_class_name,
                    $prop_name,
                    $assignment_value_type,
                    $context,
                );

                $assigned_properties[] = $assigned_property;
                $stored_type = Type::combineUnionTypes(
                    $stored_type,
                    InstancePropertyAssignmentAnalyzer::getStoredType(
                        $codebase,
                        $assignment_value_type,
                        $assigned_property->native_type,
                    ),
                    $codebase,
                );
            }
        }

        self::addAssignedTypeToAliases($statements_analyzer, $stmt, $context, $assignment_value_type, $is_rebound);

        if ($stored_type === null || $assigned_properties === []) {
            return true;
        }

        $var_id = ExpressionIdentifier::getVarId($stmt, $context->self, $statements_analyzer);

        if ($var_id !== null) {
            $context->vars_in_scope[$var_id] = $stored_type;
        }

        InstancePropertyAssignmentAnalyzer::checkAssignedProperties(
            $statements_analyzer,
            $stmt,
            $assignment_value,
            $assignment_value_type,
            $context,
            $assigned_properties,
            $var_id,
        );

        return true;
    }

    /**
     * Records what is assigned to a static property that exists, and returns what the value is checked against
     */
    private static function getAssignedProperty(
        StatementsAnalyzer $statements_analyzer,
        StaticPropertyFetch $stmt,
        string $fq_class_name,
        string $prop_name,
        Union $assignment_value_type,
        Context $context,
    ): AssignedProperty {
        $codebase = $statements_analyzer->codebase;
        $property_id = $fq_class_name . '::$' . $prop_name;

        $class_storage = $codebase->classlike_storage_provider->get(
            (string) $codebase->properties->getDeclaringClassForProperty($property_id, false),
        );

        if ($graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
            InstancePropertyAssignmentAnalyzer::taintUnspecializedProperty(
                $statements_analyzer,
                $graph,
                $stmt,
                $property_id,
                $class_storage,
                $assignment_value_type,
                $context,
                null,
            );
        }

        $property_type = $codebase->properties->getPropertyType($property_id, true, $statements_analyzer, $context);

        if ($property_type === null) {
            $property_type = Type::getMixed();

            $source_analyzer = $statements_analyzer->getSource()->getSource();

            if ($source_analyzer instanceof ClassAnalyzer && $fq_class_name === $source_analyzer->getFQCLN()) {
                $source_analyzer->inferred_property_types[$prop_name] = Type::combineUnionTypes(
                    $assignment_value_type,
                    $source_analyzer->inferred_property_types[$prop_name] ?? null,
                );
            }
        } elseif (!$property_type->hasMixed()) {
            $property_type = AtomicPropertyFetchAnalyzer::expandSelfAndStatic(
                $codebase,
                $property_type,
                $class_storage,
                $property_id,
                $fq_class_name,
                $codebase->classlike_storage_provider->get(
                    $codebase->classlikes->getUnAliasedName($fq_class_name),
                )->final,
            );
        }

        return new AssignedProperty(
            $property_type,
            $property_id,
            $assignment_value_type,
            native_type: $class_storage->properties[$prop_name]->signature_type ?? null,
        );
    }

    /**
     * The id of the property $stmt names, for the class the code is in if it is `static::$p`: null if the class or the
     * property isn't named
     */
    public static function getPropertyId(
        StatementsAnalyzer $statements_analyzer,
        StaticPropertyFetch $stmt,
        Context $context,
    ): ?string {
        $self_class = $context->self ?? $statements_analyzer->getFQCLN();
        $property_id = ExpressionIdentifier::getVarId($stmt, $self_class, $statements_analyzer);

        // `static::$p` is a variable of its own, but the property it names is declared for the class the code is in
        if ($property_id !== null && strncasecmp($property_id, 'static::$', 9) === 0 && $self_class !== null) {
            return $self_class . substr($property_id, 6);
        }

        return $property_id;
    }

    /**
     * The property holds what is written through a reference to it, by a call or a foreach over its items
     */
    public static function taintPropertyWrittenByRef(
        StatementsAnalyzer $statements_analyzer,
        StaticPropertyFetch $stmt,
        Union $written_type,
        Context $context,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        $property_id = $graph === null ? null : self::getPropertyId($statements_analyzer, $stmt, $context);

        if ($graph === null || $property_id === null) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $declaring_class = $codebase->properties->getDeclaringClassForProperty($property_id, false);

        if ($declaring_class === null) {
            return;
        }

        InstancePropertyAssignmentAnalyzer::taintUnspecializedProperty(
            $statements_analyzer,
            $graph,
            $stmt,
            $property_id,
            $codebase->classlike_storage_provider->get($declaring_class),
            $written_type,
            $context,
            null,
        );
    }

    /**
     * `self::$p`, `static::$p`, `parent::$p`, `Foo::$p` and `$class::$p` can name the same property: once one of them
     * is written by name, the others hold the value too. They only may hold it when it is written through `$class::$p`,
     * or when they can also name another property
     *
     * @param bool $is_rebound whether the property is bound to a reference: what it referenced keeps its value
     * @param bool $is_written_later whether it still holds its value, until a closure is called
     */
    public static function addAssignedTypeToAliases(
        StatementsAnalyzer $statements_analyzer,
        StaticPropertyFetch $stmt,
        Context $context,
        Union $assignment_value_type,
        bool $is_rebound = false,
        bool $is_written_later = false,
    ): void {
        $prop_name = InstancePropertyFetchAnalyzer::getPropertyName($statements_analyzer, $stmt);

        if ($prop_name === null) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $written_class = null;

        if ($stmt->class instanceof PhpParser\Node\Name) {
            $written_id = ExpressionIdentifier::getVarId(
                $stmt,
                $context->self ?? $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($written_id === null) {
                return;
            }

            $written_class = substr($written_id, 0, (int) strpos($written_id, '::$'));
            $written_class_names = [self::resolveRelativeClass($context, $written_class)];
            $may_be_descendant = strtolower($written_class) === 'static';
        } else {
            $written_class_names = [];
            // of the class its type names
            $may_be_descendant = true;
            $class_type = $statements_analyzer->node_data->getType($stmt->class);

            foreach ($class_type ? StaticPropertyFetchAnalyzer::getReceiverTypes($class_type) : [] as $receiver_type) {
                if (!$receiver_type instanceof TNull) {
                    $written_class_names = [
                        ...$written_class_names,
                        ...StaticPropertyFetchAnalyzer::getClassNames($codebase, $receiver_type, $prop_name) ?? [null],
                    ];
                }
            }
        }

        $alias_classes = [];

        foreach ($context->getKnownVarIds() as $var_id) {
            $root_id = substr($var_id, 0, strcspn($var_id, '[-'));
            $separator = strpos($root_id, '::$');

            if ($separator !== false && substr($root_id, $separator + 3) === $prop_name) {
                $alias_classes[$root_id] = substr($root_id, 0, $separator);
            }
        }

        foreach ($alias_classes as $alias_id => $alias_class) {
            // what is known under the very name that is written is up to the caller
            if ($alias_class === $written_class) {
                continue;
            }

            $class_name = self::resolveRelativeClass($context, $alias_class);
            $alias_may_be_descendant = strtolower($alias_class) === 'static';

            if (!array_any(
                $written_class_names,
                static fn(?string $written_class_name): bool => self::mayBeTheSameProperty(
                    $codebase,
                    $written_class_name,
                    $may_be_descendant,
                    $class_name,
                    $alias_may_be_descendant,
                    $prop_name,
                ),
            )) {
                continue;
            }

            $declared_type = null;
            $native_type = null;

            if ($class_name !== null && $codebase->classlike_storage_provider->has($class_name)) {
                $declared_type = $codebase->properties->property_type_provider->getPropertyType(
                    $class_name,
                    $prop_name,
                    true,
                    $statements_analyzer,
                    $context,
                ) ?? InstancePropertyAssignmentAnalyzer::getExpandedPropertyType(
                    $codebase,
                    $class_name,
                    $prop_name,
                    $codebase->classlike_storage_provider->get($class_name),
                );
                $native_type = $codebase->properties->findStorage($class_name . '::$' . $prop_name)?->signature_type;
            }

            $assigned_type = $assignment_value_type->hasMixed()
                ? $declared_type ?? $assignment_value_type
                : InstancePropertyAssignmentAnalyzer::getStoredType($codebase, $assignment_value_type, $native_type);

            if ($declared_type !== null && !$declared_type->hasMixed()) {
                $assigned_type = InstancePropertyAssignmentAnalyzer::getTypesPossiblyIn(
                    $codebase,
                    $assigned_type,
                    $declared_type,
                );

                if ($assigned_type === null) {
                    // the value is for the property of another of the classes
                    if (count($written_class_names) > 1) {
                        continue;
                    }

                    // PHP may convert the value
                    $assigned_type = $declared_type;
                }
            }

            $existing_type = $context->vars_in_scope[$alias_id] ?? null;
            $context->removeDescendents(
                $alias_id,
                $existing_type ?? $assigned_type,
                $assigned_type,
                $statements_analyzer,
            );

            if ($existing_type === null) {
                continue;
            }

            if ($is_rebound) {
                $context->removePossibleReference($alias_id);
            }

            $is_the_same_property = $written_class !== null
                && !$is_written_later
                && self::isTheSameProperty(
                    $codebase,
                    self::resolveRelativeClass($context, $written_class),
                    $may_be_descendant,
                    $class_name,
                    $alias_may_be_descendant,
                    $prop_name,
                );

            if ($is_the_same_property || $assignment_value_type->hasMixed()) {
                // kept in scope, for the code after a branch to see that the branch wrote it
                $context->possibly_assigned_var_ids[$alias_id] = true;
                $context->vars_in_scope[$alias_id] = $assigned_type->setParentNodes($existing_type->parent_nodes);
            } else {
                InstancePropertyAssignmentAnalyzer::addTypeToPossibleAlias(
                    $codebase,
                    $context,
                    $alias_id,
                    $existing_type,
                    $assigned_type,
                    $declared_type,
                );
            }
        }
    }

    /**
     * @param ?string $first_class null when it is unknown
     * @param bool $first_may_be_descendant whether the first class can also be a descendant of $first_class, with a
     *                                      property of its own
     * @param ?string $second_class null when it is unknown
     */
    private static function mayBeTheSameProperty(
        Codebase $codebase,
        ?string $first_class,
        bool $first_may_be_descendant,
        ?string $second_class,
        bool $second_may_be_descendant,
        string $property_name,
    ): bool {
        if ($first_class === null || $second_class === null) {
            return true;
        }

        return Context::getStaticPropertyDeclaringClass($codebase, $first_class, $property_name)
                === Context::getStaticPropertyDeclaringClass($codebase, $second_class, $property_name)
            || ($first_may_be_descendant && self::classExtends($codebase, $second_class, $first_class))
            || ($second_may_be_descendant && self::classExtends($codebase, $first_class, $second_class));
    }

    /**
     * Whether two classes that mayBeTheSameProperty() accepts share the property, as far as the known classes tell
     */
    private static function isTheSameProperty(
        Codebase $codebase,
        ?string $first_class,
        bool $first_may_be_descendant,
        ?string $second_class,
        bool $second_may_be_descendant,
        string $property_name,
    ): bool {
        if ($first_class === null || $second_class === null) {
            return false;
        }

        return Context::getStaticPropertyDeclaringClass($codebase, $first_class, $property_name)
                === Context::getStaticPropertyDeclaringClass($codebase, $second_class, $property_name)
            && !($first_may_be_descendant
                && self::isRedeclaredByADescendant($codebase, $first_class, $property_name))
            && !($second_may_be_descendant
                && self::isRedeclaredByADescendant($codebase, $second_class, $property_name));
    }

    private static function isRedeclaredByADescendant(Codebase $codebase, string $class, string $property_name): bool
    {
        $storage_provider = $codebase->classlike_storage_provider;

        if (!$storage_provider->has($class)) {
            return false;
        }

        $declaring_class = Context::getStaticPropertyDeclaringClass($codebase, $class, $property_name);
        // the direct descendants only, unless the taint analysis may run
        $descendants = $storage_provider->get($class)->dependent_classlikes;
        ReadRecorder::descendants($class);
        $seen = [];

        while ($descendants !== []) {
            $seen += $descendants;
            $next_descendants = [];

            foreach ($descendants as $descendant => $_) {
                if (!$storage_provider->has($descendant)) {
                    continue;
                }

                // a private property is not inherited
                if ($codebase->properties->getDeclaringClassForProperty("$descendant::\$$property_name", true) !== null
                    && Context::getStaticPropertyDeclaringClass($codebase, $descendant, $property_name)
                        !== $declaring_class
                ) {
                    return true;
                }

                $next_descendants += $storage_provider->get($descendant)->dependent_classlikes;
                ReadRecorder::descendants($descendant);
            }

            $descendants = array_diff_key($next_descendants, $seen);
        }

        return false;
    }

    private static function classExtends(Codebase $codebase, string $class, string $possible_parent): bool
    {
        return $codebase->classOrInterfaceExists($class)
            && $codebase->classOrInterfaceExists($possible_parent)
            && $codebase->classExtends($class, $possible_parent);
    }

    /**
     * @return ?string null when the class that `self`, `static` or `parent` stands for is unknown
     * @psalm-capabilities read-props
     */
    private static function resolveRelativeClass(Context $context, string $class): ?string
    {
        return match (strtolower($class)) {
            'self', 'static' => $context->self,
            'parent' => $context->parent,
            default => $class,
        };
    }
}
