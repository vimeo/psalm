<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use Attribute;
use InvalidArgumentException;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\CircularReferenceException;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\AttributesAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\ExperimentalCodeUse;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NewAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\MixedToTypeVariableReplacer;
use Psalm\Issue\AmbiguousConstantInheritance;
use Psalm\Issue\CircularReference;
use Psalm\Issue\DeprecatedConstant;
use Psalm\Issue\ExperimentalConstant;
use Psalm\Issue\InaccessibleClassConstant;
use Psalm\Issue\InvalidClassConstantType;
use Psalm\Issue\InvalidConstantAssignmentValue;
use Psalm\Issue\InvalidOverride;
use Psalm\Issue\InvalidStringClass;
use Psalm\Issue\LessSpecificClassConstantType;
use Psalm\Issue\MissingOverrideAttribute;
use Psalm\Issue\NonStaticSelfCall;
use Psalm\Issue\OverriddenFinalConstant;
use Psalm\Issue\OverriddenInterfaceConstant;
use Psalm\Issue\ParentNotFound;
use Psalm\Issue\ParseError;
use Psalm\Issue\UndefinedClass;
use Psalm\Issue\UndefinedConstant;
use Psalm\IssueBuffer;
use Psalm\Storage\AttributeStorage;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Union;
use ReflectionProperty;

use function array_any;
use function array_intersect_key;
use function array_values;
use function assert;
use function count;
use function explode;
use function in_array;
use function ltrim;
use function strtolower;

/**
 * @internal
 */
final class ClassConstAnalyzer
{
    /**
     * The type the constant has in the classes that use the trait the code is in, null outside a trait or where one of
     * the classes doesn't have the constant
     *
     * @param-out bool $is_declared whether a subclass overriding the constant has to keep the returned type
     */
    private static function getConstantTypeOfTheClassesUsingTheTrait(
        StatementsAnalyzer $statements_analyzer,
        string $constant_name,
        bool $late_static_binding,
        bool &$is_declared,
    ): ?Union {
        $trait_analyzer = $statements_analyzer->getSource()->getSource();

        if (!$trait_analyzer instanceof TraitAnalyzer) {
            return null;
        }

        $codebase = $statements_analyzer->codebase;
        $traits = [strtolower($trait_analyzer->getFQCLN())];
        $types = [];
        $all_declared = true;

        for ($i = 0; isset($traits[$i]); $i++) {
            foreach ($codebase->classlike_storage_provider->getAll() as $user_storage) {
                if (!isset($user_storage->used_traits[$traits[$i]])) {
                    continue;
                }

                // `self` is never a trait: it is a class using the trait that uses this one
                if ($user_storage->is_trait) {
                    $user_trait_lc = strtolower($user_storage->name);

                    if (!in_array($user_trait_lc, $traits, true)) {
                        $traits[] = $user_trait_lc;
                    }

                    continue;
                }

                $user_constant = $user_storage->constants[$constant_name] ?? null;
                $binds_late = $late_static_binding && !$user_storage->final && !$user_constant?->final;

                $type = $codebase->classlikes->getClassConstantType(
                    $user_storage->name,
                    $constant_name,
                    ReflectionProperty::IS_PRIVATE,
                    $statements_analyzer,
                    [],
                    $binds_late,
                );

                if ($type === null) {
                    return null;
                }

                $all_declared = $all_declared && (!$binds_late || self::hasDeclaredType($user_constant));
                $types[] = TypeExpander::expandClassConstantType(
                    $codebase,
                    $type,
                    $user_storage->name,
                    $constant_name,
                );
            }
        }

        if ($types === []) {
            return null;
        }

        $is_declared = $all_declared;

        return Type::combineUnionTypeArray($types, $codebase);
    }

    /**
     * The declared type $type of the constant of $class_storage, which may name other constants (`self::ROLE_*`), with
     * its `self` and `parent` resolved in the class that declares the constant
     */
    public static function expandDeclaredType(
        Codebase $codebase,
        Union $type,
        ClassLikeStorage $class_storage,
        string $constant_name,
        bool $final = false,
    ): Union {
        $declaring_storage = $codebase->classlikes->getConstantDeclaringStorage($class_storage, $constant_name);

        return TypeExpander::expandUnion(
            $codebase,
            $type,
            $declaring_storage->name,
            $declaring_storage->name,
            $declaring_storage->parent_class,
            true,
            false,
            $final,
        );
    }

    /**
     * The type `static::NAME` has in the subclasses of $fq_class_name too, null where it is the value of the constant:
     * no subclass can give it another one
     */
    public static function getDeclaredTypeOfOverridableConstant(
        Codebase $codebase,
        string $fq_class_name,
        string $constant_name,
    ): ?Union {
        $class_storage = $codebase->classlikes->getStorageFor($fq_class_name);

        if ($class_storage === null || $class_storage->final) {
            return null;
        }

        $constant_storage = $class_storage->constants[$constant_name] ?? null;

        if ($constant_storage === null
            || $constant_storage->final
            || !self::hasDeclaredType($constant_storage)
        ) {
            return null;
        }

        try {
            $type = $codebase->classlikes->getClassConstantType(
                $fq_class_name,
                $constant_name,
                ReflectionProperty::IS_PRIVATE,
                null,
                [],
                true,
            );
        } catch (CircularReferenceException) {
            return null;
        }

        return $type === null
            ? null
            // a declared type may name its own constant (`@var static::NAME`): its `static` isn't late again
            : self::expandDeclaredType($codebase, $type, $class_storage, $constant_name, true);
    }

    /**
     * @psalm-pure
     */
    public static function hasDeclaredType(?ClassConstantStorage $constant): bool
    {
        return $constant !== null
            && ($constant->signature_type !== null || $constant->type?->from_docblock === true);
    }

    /**
     * Whether the class the code names is missing, which is reported
     *
     * @param bool $is_class_name whether only the name of the class is read (`Foo::class`)
     */
    private static function isMissingClass(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Name $class,
        string $fq_class_name,
        bool $is_class_name,
        Context $context,
    ): bool {
        $fq_class_name_lc = strtolower($fq_class_name);

        if (isset($context->phantom_classes[$fq_class_name_lc])
            || ($is_class_name
                // PHP allows the name of a class that is missing, such as in the message about it
                && ($context->inside_class_exists || isset($context->negated_phantom_classes[$fq_class_name_lc])))
        ) {
            return false;
        }

        // code that Psalm can't read may declare the class
        if (!$context->check_classes
            && !$statements_analyzer->codebase->classlikes->classOrInterfaceOrEnumExists($fq_class_name, null, $context)
        ) {
            return false;
        }

        return ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
            $statements_analyzer,
            $fq_class_name,
            new CodeLocation($statements_analyzer, $class),
            $context,
            $statements_analyzer->getSuppressedIssues(),
            new ClassLikeNameOptions(
                false,
                true,
                context: $context,
                required_at_runtime: !$is_class_name,
            ),
        ) === false;
    }

    /**
     * Analyses `Foo::class`
     */
    private static function analyzeClassNameFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ClassConstFetch $stmt,
        PhpParser\Node\Name $class,
        string $fq_class_name,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if ($codebase->classlikes->classOrInterfaceOrEnumExists($fq_class_name, null, $context)) {
            $const_class_storage = $codebase->classlike_storage_provider->get(
                $codebase->classlikes->getUnAliasedName($fq_class_name),
            );
            ClassLikeAnalyzer::checkClassReferenceProhibitions(
                $statements_analyzer,
                $context,
                $const_class_storage,
                $const_class_storage->name,
                $class,
                new CodeLocation($statements_analyzer, $stmt),
                false,
            );

            // the literal keeps the spelling of an alias of an interface or an enum
            if (!$const_class_storage->is_interface && !$const_class_storage->is_enum) {
                $fq_class_name = $const_class_storage->name;
            }
        }

        if (strtolower($class->toString()) === 'static') {
            $static_named_object = new TNamedObject($fq_class_name, true);

            $statements_analyzer->node_data->setType(
                $stmt,
                new Union([
                    new TClassString($fq_class_name, $static_named_object),
                ]),
            );
        } else {
            $statements_analyzer->node_data->setType($stmt, Type::getLiteralClassString($fq_class_name, true));
        }

        self::addNodeReference($statements_analyzer, $context, $class, $fq_class_name);
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function addNodeReference(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node $node,
        string $reference,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if ($codebase->store_node_types && !$context->collect_initializations) {
            $codebase->analyzer->addNodeReference($statements_analyzer->getFilePath(), $node, $reference);
        }
    }

    /**
     * Analyses the name of `Foo::{$name}`
     */
    private static function analyzeDynamicName(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $name,
        Context $context,
    ): bool {
        $was_inside_general_use = $context->inside_general_use;
        $was_inside_isset = $context->inside_isset;

        $context->inside_general_use = true;
        // the name is read even in isset mode
        $context->inside_isset = false;

        $analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $name, $context);

        $context->inside_general_use = $was_inside_general_use;
        $context->inside_isset = $was_inside_isset;

        return $analyzed;
    }

    public static function analyzeFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ClassConstFetch $stmt,
        Context $context,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        $statements_analyzer->node_data->setType($stmt, Type::getMixed());

        if ($stmt->name instanceof PhpParser\Node\Expr
            && StatementsProvider::getPhpVersionIdOfFile($codebase, $statements_analyzer->getFilePath()) < 8_03_00
        ) {
            IssueBuffer::maybeAdd(
                new ParseError(
                    'Dynamically fetching class constants and enums requires PHP 8.3',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $is_class_name = $stmt->name instanceof PhpParser\Node\Identifier
            && $stmt->name->toLowerString() === 'class';

        if ($stmt->class instanceof PhpParser\Node\Name) {
            // the name is read whatever is wrong with the class
            if ($stmt->name instanceof PhpParser\Node\Expr
                && !self::analyzeDynamicName($statements_analyzer, $stmt->name, $context)
            ) {
                return false;
            }

            $class_name_lc = strtolower($stmt->class->toString());

            if ($class_name_lc === 'self' || $class_name_lc === 'static') {
                if (!$context->self) {
                    return !IssueBuffer::acceptsOrRecords(
                        new NonStaticSelfCall(
                            'Cannot use ' . $class_name_lc . ' outside class context',
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                $fq_class_name = $context->self;
            } elseif ($class_name_lc === 'parent') {
                $fq_class_name = $statements_analyzer->getParentFQCLN();

                if ($fq_class_name === null) {
                    return !IssueBuffer::acceptsOrRecords(
                        new ParentNotFound(
                            'Cannot fetch a class constant on parent as this class does not extend another',
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            } else {
                $fq_class_name = ClassLikeAnalyzer::getFQCLNFromNameReference(
                    $statements_analyzer,
                    $stmt->class,
                    $context,
                );

                if (self::isMissingClass(
                    $statements_analyzer,
                    $stmt->class,
                    $fq_class_name,
                    $is_class_name,
                    $context,
                )) {
                    return $is_class_name;
                }
            }

            $moved_class = false;

            if ($codebase->alter_code
                && !in_array($stmt->class->toString(), ['parent', 'static'], true)
            ) {
                $moved_class = $codebase->classlikes->handleClassLikeReferenceInMigration(
                    $codebase,
                    $statements_analyzer,
                    $stmt->class,
                    $fq_class_name,
                    $context,
                    false,
                    $stmt->class->toString() === 'self',
                );
            }

            if ($is_class_name) {
                self::analyzeClassNameFetch($statements_analyzer, $stmt, $stmt->class, $fq_class_name, $context);

                return true;
            }

            $fq_class_name = $codebase->classlikes->getUnAliasedName($fq_class_name);

            // if we're ignoring that the class doesn't exist, exit anyway
            if (!$codebase->classlikes->classOrInterfaceOrEnumExists($fq_class_name, null, $context)) {
                return true;
            }

            self::addNodeReference($statements_analyzer, $context, $stmt->class, $fq_class_name);

            if (!$stmt->name instanceof PhpParser\Node\Identifier) {
                return self::analyzeLiteralNamedFetch(
                    $statements_analyzer,
                    $stmt,
                    $stmt->name,
                    $context,
                    $fq_class_name,
                    $moved_class,
                    $class_name_lc === 'static',
                    $class_name_lc === 'static',
                );
            }

            return self::analyzeIdentifiedFetch(
                $statements_analyzer,
                $stmt,
                $stmt->name,
                $context,
                $fq_class_name,
                $moved_class,
                $class_name_lc === 'static',
            );
        }

        $was_inside_general_use = $context->inside_general_use;
        $context->inside_general_use = true;

        $class_analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $stmt->class, $context);
        $context->inside_general_use = $was_inside_general_use;

        if (!$class_analyzed
            || ($stmt->name instanceof PhpParser\Node\Expr
                && !self::analyzeDynamicName($statements_analyzer, $stmt->name, $context))
        ) {
            return false;
        }

        $lhs_type = $statements_analyzer->node_data->getType($stmt->class);

        if ($lhs_type === null) {
            return true;
        }

        $lhs_type = TypeExpander::expandTemplateKeyOfAndValueOf($statements_analyzer->codebase, $lhs_type);
        $lhs_type = self::filterClassOperandTypes($statements_analyzer, $stmt->class, $lhs_type);

        if ($lhs_type === null) {
            return true;
        }

        // ::class retrieves a class name; it is not a use of a string literal
        // instead of ::class. In particular, do not report a class-string made by Foo::class.
        if ($is_class_name) {
            self::setClassNameTypeOfExpression($statements_analyzer, $stmt, $lhs_type);

            return true;
        }

        // Check all union members, not just the single-type variable case below.
        if (!$codebase->config->allow_string_standin_for_class) {
            foreach ($lhs_type->getAtomicTypes() as $lhs_atomic_type) {
                $lhs_atomic_type = NewAnalyzer::getStringPart($lhs_atomic_type);

                if ($lhs_atomic_type instanceof TString
                    && !$lhs_atomic_type instanceof TClassString
                    && !$lhs_atomic_type instanceof TDependentGetClass
                    && !$lhs_atomic_type instanceof TLiteralClassString
                ) {
                    IssueBuffer::maybeAdd(
                        new InvalidStringClass(
                            'String cannot be used as a class',
                            new CodeLocation($statements_analyzer, $stmt->class),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                    break;
                }
            }
        }

        $lhs_classes = self::getClassesOfAVariable(
            $statements_analyzer,
            $codebase,
            $stmt->class,
            $stmt->name,
            $lhs_type,
        );

        if ($lhs_classes === null) {
            return true;
        }

        $stmt_types = [];

        // any other expression spans more than a class name, and may hold references of its own
        $lhs_names_the_class = $stmt->class instanceof PhpParser\Node\Expr\Variable;

        foreach ($lhs_classes as [$fq_class_name, $lhs_type_definite_class, $lhs_is_static]) {
            $fq_class_name = $codebase->classlikes->getUnAliasedName($fq_class_name);

            $moved_class = false;

            if ($codebase->alter_code && $lhs_names_the_class) {
                $moved_class = $codebase->classlikes->handleClassLikeReferenceInMigration(
                    $codebase,
                    $statements_analyzer,
                    $stmt->class,
                    $fq_class_name,
                    $context,
                );
            }

            // if we're ignoring that the class doesn't exist, exit anyway, and without the type of the classes before
            if (!$codebase->classlikes->classOrInterfaceOrEnumExists($fq_class_name, null, $context)) {
                $statements_analyzer->node_data->setType($stmt, Type::getMixed());

                return $context->isPhantomClass($fq_class_name)
                    || ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                        $statements_analyzer,
                        $fq_class_name,
                        new CodeLocation($statements_analyzer, $stmt->class),
                        $context,
                        $statements_analyzer->getSuppressedIssues(),
                        new ClassLikeNameOptions(
                            from_docblock: $lhs_type->from_docblock,
                            context: $context,
                        ),
                        $context->check_classes,
                    ) !== false;
            }

            if ($lhs_names_the_class) {
                self::addNodeReference($statements_analyzer, $context, $stmt->class, $fq_class_name);
            }

            // a class whose constant is not typed leaves the fetch mixed
            $statements_analyzer->node_data->setType($stmt, Type::getMixed());

            if (!$stmt->name instanceof PhpParser\Node\Identifier) {
                $analyzed = self::analyzeLiteralNamedFetch(
                    $statements_analyzer,
                    $stmt,
                    $stmt->name,
                    $context,
                    $fq_class_name,
                    $moved_class,
                    !$lhs_type_definite_class,
                    $lhs_is_static,
                );
            } else {
                $analyzed = self::analyzeIdentifiedFetch(
                    $statements_analyzer,
                    $stmt,
                    $stmt->name,
                    $context,
                    $fq_class_name,
                    $moved_class,
                    !$lhs_type_definite_class,
                );
            }

            if ($analyzed === false) {
                return false;
            }

            $stmt_types[] = $statements_analyzer->node_data->getType($stmt) ?? Type::getMixed();
        }

        // the constant of each class the expression may be, mixed as soon as one of them is not typed
        if (count($stmt_types) > 1) {
            $statements_analyzer->node_data->setType($stmt, Type::combineUnionTypeArray($stmt_types, $codebase));
        }

        return true;
    }

    private static function filterClassOperandTypes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $class,
        Union $type,
        bool $ignore_nullable_issues = false,
        bool $ignore_falsable_issues = false,
    ): ?Union {
        $ignore_nullable_issues = $ignore_nullable_issues || $type->ignore_nullable_issues;
        $ignore_falsable_issues = $ignore_falsable_issues || $type->ignore_falsable_issues;
        $remaining = [];

        foreach ($type->getAtomicTypes() as $key => $part) {
            if ($part instanceof TTemplateParam && $part->extra_types === []) {
                $bound = self::filterClassOperandTypes(
                    $statements_analyzer,
                    $class,
                    $part->as,
                    $ignore_nullable_issues,
                    $ignore_falsable_issues,
                );
                if ($bound !== null) {
                    $remaining[$key] = $part->replaceAs($bound);
                }
            } elseif ($part instanceof TInt
                || $part instanceof TFloat
                || $part instanceof TBool
                || $part instanceof TArray
                || $part instanceof TKeyedArray
                || $part instanceof TResource
                || $part instanceof TClosedResource
                || $part instanceof TNull
            ) {
                if (!($part instanceof TFalse && $ignore_falsable_issues)
                    && !($part instanceof TNull && $ignore_nullable_issues)
                ) {
                    $type_id = $part->getId();
                    IssueBuffer::maybeAdd(
                        new UndefinedClass(
                            'Type ' . $type_id . ' cannot be used as a class',
                            new CodeLocation($statements_analyzer, $class),
                            $type_id,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            } else {
                $remaining[$key] = $part;
            }
        }

        return $remaining === [] ? null : $type->setTypes($remaining);
    }

    /**
     * Gives `$object::class` the class-strings of the objects $object may be
     */
    private static function setClassNameTypeOfExpression(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ClassConstFetch $stmt,
        Union $lhs_type,
    ): void {
        $class_string_types = [];

        $has_mixed_or_object = false;

        foreach ($lhs_type->getAtomicTypes() as $lhs_atomic_type) {
            if ($lhs_atomic_type instanceof TNamedObject) {
                $class_string_types[] = new TClassString(
                    $lhs_atomic_type->value,
                    $lhs_atomic_type,
                );
            } elseif ($lhs_atomic_type instanceof TTemplateParam) {
                // a class-string has one class
                if (!$lhs_atomic_type->as->isSingleAtomic()) {
                    return;
                }

                $bound = $lhs_atomic_type->as->getSingleAtomic();
                $bound_object = $bound instanceof TNamedObject ? $bound : null;

                $class_string_types[] = TTemplateParamClass::ofTemplateBoundedByTemplate($lhs_atomic_type)
                    ?? new TTemplateParamClass(
                        $lhs_atomic_type->param_name,
                        $bound_object->value ?? 'object',
                        $bound_object,
                        $lhs_atomic_type->defining_class,
                    );
            } elseif ($lhs_atomic_type instanceof TObject
                || $lhs_atomic_type instanceof TMixed
            ) {
                $has_mixed_or_object = true;
            }
        }

        if ($has_mixed_or_object) {
            $statements_analyzer->node_data->setType($stmt, new Union([new TClassString()]));
        } elseif ($class_string_types !== []) {
            $statements_analyzer->node_data->setType($stmt, new Union($class_string_types));
        }
    }

    /**
     * Analyses `Foo::{$name}` (PHP 8.3) like `Foo::NAME` when `$name` holds literal names
     *
     * @param bool $may_be_a_subclass whether the constant read may be the one of a subclass of $fq_class_name
     * @param bool $is_static whether the class is `static`, as in `static::{$name}` or `$this::{$name}`
     */
    private static function analyzeLiteralNamedFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ClassConstFetch $stmt,
        PhpParser\Node\Expr $name,
        Context $context,
        string $fq_class_name,
        bool $moved_class,
        bool $may_be_a_subclass,
        bool $is_static,
    ): bool {
        $name_type = $statements_analyzer->node_data->getType($name);

        if ($name_type === null || !$name_type->allStringLiterals()) {
            return true;
        }

        $const_types = [];

        foreach ($name_type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TLiteralString) {
                return true;
            }

            // `Foo::{'class'}` is `Foo::class`
            if (strtolower($atomic->value) === 'class') {
                $const_types[] = new Union([
                    $may_be_a_subclass
                        ? new TClassString($fq_class_name, new TNamedObject($fq_class_name, $is_static))
                        : new TLiteralClassString($fq_class_name, true),
                ]);

                continue;
            }

            if ($atomic->value === '') {
                IssueBuffer::maybeAdd(
                    new UndefinedConstant(
                        'Constant ' . $fq_class_name . ':: is not defined',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                return true;
            }

            // a fetch of its own for each name, so that an undefined one leaves its fetch without a type
            $identifier = new PhpParser\Node\Identifier($atomic->value, $name->getAttributes());
            $fetch = new PhpParser\Node\Expr\ClassConstFetch($stmt->class, $identifier, $stmt->getAttributes());

            if (!self::analyzeIdentifiedFetch(
                $statements_analyzer,
                $fetch,
                $identifier,
                $context,
                $fq_class_name,
                $moved_class,
                $may_be_a_subclass,
            )) {
                return false;
            }

            $const_type = $statements_analyzer->node_data->getType($fetch);

            if ($const_type === null) {
                return true;
            }

            $const_types[] = $const_type;
        }

        $statements_analyzer->node_data->setType(
            $stmt,
            Type::combineUnionTypeArray($const_types, $statements_analyzer->codebase),
        );

        return true;
    }

    /**
     * Analyses `Foo::NAME`, `static::NAME` or `$foo::NAME` once the class is known to exist
     *
     * @param bool $may_be_a_subclass whether the constant read may be the one of a subclass of $fq_class_name
     */
    private static function analyzeIdentifiedFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ClassConstFetch $stmt,
        PhpParser\Node\Identifier $name,
        Context $context,
        string $fq_class_name,
        bool $moved_class,
        bool $may_be_a_subclass,
    ): bool {
        $codebase = $statements_analyzer->codebase;
        $const_name = $name->name;
        $const_id = $fq_class_name . '::' . $const_name;
        $fq_class_name_lc = strtolower($fq_class_name);

        self::addNodeReference($statements_analyzer, $context, $name, $const_id);

        $const_class_storage = $codebase->classlike_storage_provider->get($fq_class_name);
        $const_storage = $const_class_storage->constants[$const_name] ?? null;

        if ($const_class_storage->is_enum) {
            $case = $const_class_storage->enum_cases[$const_name] ?? null;
            if ($case && $case->deprecated) {
                IssueBuffer::maybeAdd(
                    new DeprecatedConstant(
                        "Enum Case $const_id is marked as deprecated",
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            // the class reference reports an experimental enum
            if ($case !== null
                && $case->experimental
                && !$const_class_storage->experimental
                && ExperimentalCodeUse::isReported(
                    $statements_analyzer,
                    $context->self,
                    $const_class_storage->name,
                    new CodeLocation($statements_analyzer, $stmt),
                )
            ) {
                IssueBuffer::maybeAdd(
                    new ExperimentalConstant(
                        "Enum Case $const_id is marked as experimental",
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        if ($fq_class_name === $context->self
            || (
                $statements_analyzer->getSource()->getSource() instanceof TraitAnalyzer &&
                $fq_class_name === $statements_analyzer->getSource()->getFQCLN()
            )
        ) {
            $class_visibility = ReflectionProperty::IS_PRIVATE;
        } elseif ($context->self &&
            ($codebase->classlikes->classExtends($context->self, $fq_class_name)
                || $codebase->classlikes->classExtends($fq_class_name, $context->self))
        ) {
            $class_visibility = ReflectionProperty::IS_PROTECTED;
        } else {
            $class_visibility = ReflectionProperty::IS_PUBLIC;
        }

        $late_static_binding = $may_be_a_subclass
            && !$const_class_storage->final
            && !$const_storage?->final;

        try {
            $class_constant_type = $codebase->classlikes->getClassConstantType(
                $fq_class_name,
                $const_name,
                $class_visibility,
                $statements_analyzer,
                [],
                $late_static_binding,
            );
        } catch (InvalidArgumentException) {
            return true;
        } catch (CircularReferenceException) {
            IssueBuffer::maybeAdd(
                new CircularReference(
                    'Constant ' . $const_id . ' contains a circular reference',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return true;
        }

        if (!$class_constant_type) {
            if ($fq_class_name !== $context->self) {
                $class_constant_type = $codebase->classlikes->getClassConstantType(
                    $fq_class_name,
                    $const_name,
                    ReflectionProperty::IS_PRIVATE,
                    $statements_analyzer,
                );
            }

            if ($class_constant_type) {
                $codebase->addReferenceToClassConstant(
                    $fq_class_name_lc,
                    $const_name,
                    new CodeLocation($statements_analyzer, $stmt),
                    $context,
                );

                IssueBuffer::maybeAdd(
                    new InaccessibleClassConstant(
                        'Constant ' . $const_id . ' is not visible in this context',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } elseif ($context->check_consts) {
                $codebase->addReferenceToMissingClassConstant(
                    $fq_class_name_lc,
                    $const_name,
                    new CodeLocation($statements_analyzer, $stmt),
                    $context,
                );

                IssueBuffer::maybeAdd(
                    new UndefinedConstant(
                        'Constant ' . $const_id . ' is not defined',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            return true;
        }

        ConstFetchAnalyzer::checkClassDeclaredLater(
            $statements_analyzer,
            $context,
            $stmt,
            $fq_class_name,
            $const_name,
        );

        if ($const_storage?->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
            ClassLikeAnalyzer::checkPrivateMemberThroughStatic(
                $statements_analyzer,
                $context,
                $stmt->class,
                'constant',
                $const_name,
            );
        }

        $codebase->addReferenceToClassConstant(
            $fq_class_name_lc,
            $const_name,
            $codebase->collect_locations ? new CodeLocation($statements_analyzer, $stmt) : null,
            $context,
            $statements_analyzer->getFilePath(),
        );

        if ($codebase->alter_code && !$moved_class) {
            self::renameFetch(
                $statements_analyzer,
                $stmt,
                $name,
                strtolower($codebase->classlikes->getConstantDeclaringStorage($const_class_storage, $const_name)->name),
            );
        }

        // the deprecation of the class covers its constants
        if (!ClassLikeAnalyzer::checkClassReferenceProhibitions(
            $statements_analyzer,
            $context,
            $const_class_storage,
            $fq_class_name,
            $stmt->class,
            new CodeLocation($statements_analyzer, $stmt),
        )) {
            if ($const_storage?->deprecated) {
                IssueBuffer::maybeAdd(
                    new DeprecatedConstant(
                        'Constant ' . $const_id . ' is deprecated',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } elseif (!$const_class_storage->user_defined) {
                $builtin_message = PhpDeprecations::getClassConstantMessage(
                    [
                        $const_class_storage->name,
                        ...array_values($const_class_storage->parent_classes),
                        ...array_values($const_class_storage->class_implements),
                    ],
                    $const_name,
                );

                if ($builtin_message !== null) {
                    IssueBuffer::maybeAdd(
                        new DeprecatedConstant(
                            $builtin_message,
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            }
        }

        // the class reference reports an experimental class
        if ($const_storage?->experimental === true
            && !$const_class_storage->experimental
            && ExperimentalCodeUse::isReported(
                $statements_analyzer,
                $context->self,
                $codebase->classlikes->getConstantDeclaringStorage($const_class_storage, $const_name)->name,
                new CodeLocation($statements_analyzer, $stmt),
            )
        ) {
            IssueBuffer::maybeAdd(
                new ExperimentalConstant(
                    'Constant ' . $const_id . ' is marked as experimental',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $class_keyword = $stmt->class instanceof PhpParser\Node\Name
            ? strtolower($stmt->class->toString())
            : null;

        $is_declared = $class_constant_type->from_docblock || self::hasDeclaredType($const_storage);
        $may_be_overridden = $late_static_binding;
        $using_classes_type = null;

        // a trait is analysed for each class using it, and each class gives the constant its own value: what the
        // code of the trait can rely on is the values they give it together
        if ($class_keyword === 'self'
            || $class_keyword === 'static'
            || ($stmt->class instanceof PhpParser\Node\Expr\Variable
                && $stmt->class->name === 'this'
                && $fq_class_name === $context->self)
        ) {
            $using_classes_type = self::getConstantTypeOfTheClassesUsingTheTrait(
                $statements_analyzer,
                $const_name,
                $may_be_a_subclass,
                $is_declared,
            );

            if ($using_classes_type !== null) {
                $class_constant_type = $using_classes_type;
                $may_be_overridden = $may_be_a_subclass;
            }
        }

        $taint_source = self::addTaintSource($statements_analyzer, $stmt, $const_id, $const_storage);

        if ($may_be_overridden && !$is_declared) {
            if ($taint_source !== null) {
                $statements_analyzer->node_data->setType(
                    $stmt,
                    Type::getMixed()->addParentNodes([$taint_source->id => $taint_source]),
                );
            }

            return true;
        }

        $stmt_type = $using_classes_type === null
            ? TypeExpander::expandClassConstantType($codebase, $class_constant_type, $fq_class_name, $const_name)
            : $class_constant_type;

        // a condition on `static::NAME` holds for the next `static::NAME`, not for `self::NAME`
        // (a subclass may override the constant)
        $var_id = match (true) {
            $class_keyword === 'static' => 'static::' . $const_name,
            $late_static_binding => null,
            default => $const_id,
        };

        if ($var_id !== null) {
            // `self::NAME` in a trait has the values of every class using it, and `Foo::NAME` the one of `Foo`
            if ($class_keyword === 'static'
                || (!$stmt_type->isSingleAtomic()
                    && !$statements_analyzer->getSource()->getSource() instanceof TraitAnalyzer)
            ) {
                // a constant is defined even if the `try` it was first read in stops before it
                $stmt_type = ($context->vars_in_scope[$var_id] ?? null)?->setPossiblyUndefined(false, false)
                    ?? $stmt_type;
            }

            $context->vars_in_scope[$var_id] = $stmt_type;

            if ($context->inside_conditional) {
                $context->cond_referenced_var_ids[$var_id] = true;
            }
        }

        if ($taint_source !== null) {
            $stmt_type = $stmt_type->addParentNodes([$taint_source->id => $taint_source]);
        }

        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        return true;
    }

    /**
     * Writes the new name of a constant that psalm-refactor moves or renames
     */
    private static function renameFetch(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ClassConstFetch $stmt,
        PhpParser\Node\Identifier $name,
        string $declaring_class_lc,
    ): void {
        $new_const_id = $statements_analyzer->codebase
            ->class_constant_transforms[$declaring_class_lc . '::' . $name->name] ?? null;

        if ($new_const_id === null) {
            return;
        }

        [$new_fq_class_name, $new_const_name] = explode('::', $new_const_id);

        $file_manipulations = [];

        if (strtolower($new_fq_class_name) !== $declaring_class_lc) {
            // an expression other than a variable (`$r->get()::C`) is more than a class name to replace
            if ($stmt->class instanceof PhpParser\Node\Expr
                && !$stmt->class instanceof PhpParser\Node\Expr\Variable
            ) {
                return;
            }

            $file_manipulations[] = new FileManipulation(
                (int) $stmt->class->getAttribute('startFilePos'),
                (int) $stmt->class->getAttribute('endFilePos') + 1,
                Type::getStringFromFQCLN(
                    $new_fq_class_name,
                    $statements_analyzer->getNamespace(),
                    $statements_analyzer->getAliasedClassesFlipped(),
                    null,
                ),
            );
        }

        $file_manipulations[] = new FileManipulation(
            (int) $name->getAttribute('startFilePos'),
            (int) $name->getAttribute('endFilePos') + 1,
            $new_const_name,
        );

        FileManipulationBuffer::add($statements_analyzer->getFilePath(), $file_manipulations);
    }

    private static function addTaintSource(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ClassConstFetch $stmt,
        string $const_id,
        ?ClassConstantStorage $const_storage,
    ): ?DataFlowNode {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($const_storage === null || $graph === null) {
            return null;
        }

        $taints = self::getTaints($statements_analyzer->codebase, $const_storage, []);

        if ($taints === 0) {
            return null;
        }

        $source = DataFlowNode::getForTaint(
            $const_id,
            new CodeLocation($statements_analyzer, $stmt),
            $taints,
        );
        $graph->addSource($source);

        return $source;
    }

    /**
     * The taints of the value of the constant, and of those of the constants it is made of
     *
     * @param array<string, true> $visited
     * @psalm-capabilities read-props
     */
    private static function getTaints(Codebase $codebase, ClassConstantStorage $const_storage, array $visited): int
    {
        $taints = $const_storage->taint_source_types;

        foreach ($const_storage->value_constants as [$class, $name]) {
            $id = $class . '::' . $name;

            if (isset($visited[$id])) {
                continue;
            }

            $visited[$id] = true;
            $value_storage = $codebase->classlikes->getStorageFor($class)->constants[$name] ?? null;

            if ($value_storage !== null) {
                $taints |= self::getTaints($codebase, $value_storage, $visited);
            }
        }

        return $taints;
    }

    public static function analyzeAssignment(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\ClassConst $stmt,
        Context $context,
    ): void {
        assert($context->self !== null);
        $class_storage = $statements_analyzer->codebase->classlike_storage_provider->get($context->self);

        if ($class_storage->has_visitor_issues) {
            return;
        }

        // the attributes are those of every constant of the statement
        $first_const = $stmt->consts[0] ?? null;

        if ($first_const) {
            // a constant named like an enum case has no storage
            $first_const_storage = $class_storage->constants[$first_const->name->name] ?? null;

            AttributesAnalyzer::analyze(
                $statements_analyzer,
                $context,
                $first_const_storage ?? $class_storage->enum_cases[$first_const->name->name],
                $stmt->attrGroups,
                Attribute::TARGET_CLASS_CONSTANT,
                ($first_const_storage->suppressed_issues ?? []) + $statements_analyzer->getSuppressedIssues(),
            );
        }

        foreach ($stmt->consts as $const) {
            ExpressionAnalyzer::analyze($statements_analyzer, $const->value, $context);

            // Check assigned type matches docblock type
            $const_storage = $class_storage->constants[$const->name->name] ?? null;
            if ($const_storage !== null
                && ($assigned_type = $statements_analyzer->node_data->getType($const->value))
            ) {
                $const_storage_type = $const_storage->type;

                if ($const_storage_type !== null
                    && $const_storage->stmt_location !== null
                    && $assigned_type !== $const_storage_type
                    // Check if this type was defined via a dockblock or type hint otherwise the inferred type
                    // should always match the assigned type and we don't even need to do additional checks
                    // There is an issue with constants over a certain length where additional values
                    // are added to fallback_params in the assigned_type but not in const_storage_type
                    // which causes a false flag for this error to appear. Usually happens with arrays
                    && ($const_storage_type->from_docblock || $const_storage_type->from_property)
                    && !UnionTypeComparator::isContainedBy(
                        $statements_analyzer->codebase,
                        // a value of unknown type may have the declared type
                        MixedToTypeVariableReplacer::replace($assigned_type),
                        self::expandDeclaredType(
                            $statements_analyzer->codebase,
                            $const_storage_type,
                            $class_storage,
                            $const->name->name,
                            $class_storage->final,
                        ),
                    )
                ) {
                    IssueBuffer::maybeAdd(
                        new InvalidConstantAssignmentValue(
                            "{$class_storage->name}::{$const->name->name} with declared type "
                            . "{$const_storage_type->getId()} cannot be assigned type {$assigned_type->getId()}",
                            $const_storage->stmt_location,
                            "{$class_storage->name}::{$const->name->name}",
                        ),
                        $const_storage->suppressed_issues,
                    );
                }
            }
        }
    }

    public static function analyze(
        ClassLikeStorage $class_storage,
        Codebase $codebase,
    ): void {
        if ($codebase->analysis_php_version_id >= 8_06_00) {
            self::checkOverrideAttributes($class_storage, $codebase);
            self::checkMissingOverrideAttributes($class_storage, $codebase);
        }

        foreach ($class_storage->constants as $const_name => $const_storage) {
            [$parent_classlike_storage, $parent_const_storage] = self::getOverriddenConstant(
                $class_storage,
                $const_storage,
                $const_name,
                $codebase,
            );

            $type_location = $const_storage->location ?? $const_storage->stmt_location;
            if ($type_location === null) {
                continue;
            }

            // a constant inherited as is overrides nothing
            if ($parent_const_storage !== null && $parent_const_storage !== $const_storage) {
                assert($parent_classlike_storage !== null);

                self::checkTypeOfOverride(
                    $codebase,
                    $class_storage,
                    $const_storage,
                    $parent_classlike_storage,
                    $parent_const_storage,
                    $const_name,
                    $type_location,
                );

                if ($parent_const_storage->final) {
                    IssueBuffer::maybeAdd(
                        new OverriddenFinalConstant(
                            "{$const_name} cannot be overridden because it is marked as final in "
                                . $parent_classlike_storage->name,
                            $type_location,
                            "{$class_storage->name}::{$const_name}",
                        ),
                        $const_storage->suppressed_issues,
                    );
                }
            }

            if ($const_storage->stmt_location !== null
                && $const_storage->final
                && StatementsProvider::getPhpVersionIdOfFile($codebase, $const_storage->stmt_location->file_path)
                    < 8_01_00
            ) {
                IssueBuffer::maybeAdd(
                    new ParseError(
                        "Class constants cannot be marked final before PHP 8.1",
                        $const_storage->stmt_location,
                    ),
                    $const_storage->suppressed_issues,
                );
            }
        }
    }

    /**
     * Checks that a constant keeps the type of the one it overrides
     */
    private static function checkTypeOfOverride(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        ClassConstantStorage $const_storage,
        ClassLikeStorage $parent_classlike_storage,
        ClassConstantStorage $parent_const_storage,
        string $const_name,
        CodeLocation $type_location,
    ): void {
        $const_id = "{$class_storage->name}::{$const_name}";
        $parent_const_id = "{$parent_classlike_storage->name}::{$const_name}";

        foreach ([$const_storage, $parent_const_storage] as $storage) {
            try {
                $codebase->classlikes->resolveConstant($storage);
            } catch (CircularReferenceException) {
                // reported on the constants themselves
            }
        }

        // without a docblock type, the type the parent constant declares natively is what overrides must keep
        $parent_signature_type = $parent_const_storage->signature_type;
        $parent_type = $parent_const_storage->type_location === null && $parent_signature_type !== null
            ? $parent_signature_type
            : $parent_const_storage->type;

        if ($const_storage->type !== null && $parent_type !== null) {
            // the same `self::A_*` names the constants of another class in the parent
            $expanded_type = self::expandDeclaredType(
                $codebase,
                $const_storage->type,
                $class_storage,
                $const_name,
            );

            if ($const_storage->unresolved_node !== null && !$const_storage->type->from_docblock) {
                // a value of unknown type may have the type of the parent
                $expanded_type = MixedToTypeVariableReplacer::replace($expanded_type);
            }

            $expanded_parent_type = self::expandDeclaredType(
                $codebase,
                $parent_type,
                $parent_classlike_storage,
                $const_name,
            );

            if (!UnionTypeComparator::isContainedBy($codebase, $expanded_type, $expanded_parent_type)) {
                $type_message = "The type \"{$const_storage->type->getId()}\" for $const_id ";
                $parent_message = " the type \"{$parent_type->getId()}\" inherited from $parent_const_id";

                IssueBuffer::maybeAdd(
                    UnionTypeComparator::isContainedBy($codebase, $expanded_parent_type, $expanded_type)
                        ? new LessSpecificClassConstantType(
                            $type_message . 'is more general than' . $parent_message,
                            $type_location,
                            $const_id,
                        )
                        : new InvalidClassConstantType(
                            $type_message . 'does not satisfy' . $parent_message,
                            $type_location,
                            $const_id,
                        ),
                    $const_storage->suppressed_issues,
                );

                return;
            }
        }

        // PHP requires an override of a natively typed constant to declare a native type the parent's contains
        $signature_type = $const_storage->signature_type;

        if ($parent_signature_type !== null
            && ($signature_type === null
                || !UnionTypeComparator::isContainedBy($codebase, $signature_type, $parent_signature_type))
        ) {
            IssueBuffer::maybeAdd(
                new InvalidClassConstantType(
                    ($signature_type === null
                        ? "$const_id must declare a native type contained in"
                        : "The native type \"{$signature_type->getId()}\" of $const_id is not contained in")
                        . " the native type \"{$parent_signature_type->getId()}\" of $parent_const_id",
                    $type_location,
                    $const_id,
                ),
                $const_storage->suppressed_issues,
            );
        }
    }

    /**
     * PHP 8.6 (RFC override_constants): #[\Override] on a constant or enum case needs a public or protected constant
     * of the same name in a parent class or an interface. A trait's own #[\Override] is not checked: the constant is
     * checked in the class using the trait, where Populator has copied it into the constants.
     */
    private static function checkOverrideAttributes(ClassLikeStorage $class_storage, Codebase $codebase): void
    {
        $constants = [];
        foreach ($class_storage->constants as $const_name => $const_storage) {
            if ($const_storage->attributes) {
                $constants[$const_name] = [$const_storage, $const_storage->attributes];
            }
        }

        foreach ($class_storage->enum_cases as $case_name => $case_storage) {
            if ($case_storage->attributes) {
                $constants[$case_name] = [null, $case_storage->attributes];
            }
        }

        foreach ($constants as $const_name => [$const_storage, $attributes]) {
            foreach ($attributes as $attribute) {
                if ($attribute->fq_class_name !== 'Override'
                    || self::overridesConstant($class_storage, $const_name, $const_storage, $codebase)
                ) {
                    continue;
                }

                IssueBuffer::maybeAdd(
                    new InvalidOverride(
                        ($const_storage === null ? 'Enum case ' : 'Class constant ')
                            . "{$class_storage->name}::{$const_name} does not match any parent constant",
                        $attribute->name_location,
                    ),
                    $const_storage->suppressed_issues ?? $class_storage->suppressed_issues,
                );
            }
        }
    }

    /**
     * PHP 8.6: a constant or enum case that overrides a public or protected constant of a parent class or an
     * interface needs #[\Override], as a method does. A constant inherited as is and one a trait gave the class are
     * not declared by it.
     */
    private static function checkMissingOverrideAttributes(ClassLikeStorage $class_storage, Codebase $codebase): void
    {
        if (!$codebase->config->ensure_override_attribute) {
            return;
        }

        foreach ($class_storage->constants as $const_name => $const_storage) {
            if ($const_storage->location === null
                || self::hasOverrideAttribute($const_storage->attributes)
                || !self::redeclaresConstant($class_storage, $const_name, $const_storage, $codebase)
            ) {
                continue;
            }

            foreach ($class_storage->used_traits as $used_trait) {
                $trait_const_location = $codebase->classlikes->getStorageFor($used_trait)
                    ->constants[$const_name]->location ?? null;

                if ($trait_const_location !== null
                    && $trait_const_location->getHash() === $const_storage->location->getHash()
                ) {
                    continue 2;
                }
            }

            self::reportMissingOverrideAttribute(
                'Class constant ' . $class_storage->name . '::' . $const_name,
                $const_storage->location,
                // the location of a constant is its item, not the statement the attribute goes before
                null,
                $const_storage->suppressed_issues,
                $codebase,
            );
        }

        foreach ($class_storage->enum_cases as $case_name => $case_storage) {
            if (!self::hasOverrideAttribute($case_storage->attributes)
                && self::redeclaresConstant($class_storage, $case_name, null, $codebase)
            ) {
                self::reportMissingOverrideAttribute(
                    'Enum case ' . $class_storage->name . '::' . $case_name,
                    $case_storage->stmt_location,
                    $case_storage->stmt_location,
                    $class_storage->suppressed_issues,
                    $codebase,
                );
            }
        }
    }

    /**
     * @param list<AttributeStorage> $attributes
     * @psalm-pure
     */
    private static function hasOverrideAttribute(array $attributes): bool
    {
        return array_any(
            $attributes,
            static fn(AttributeStorage $attribute): bool => $attribute->fq_class_name === 'Override',
        );
    }

    /**
     * @param array<string> $suppressed_issues
     */
    private static function reportMissingOverrideAttribute(
        string $member,
        CodeLocation $location,
        ?CodeLocation $stmt_location,
        array $suppressed_issues,
        Codebase $codebase,
    ): void {
        IssueBuffer::maybeAdd(
            new MissingOverrideAttribute($member . ' should have the "Override" attribute', $location),
            $suppressed_issues,
            true,
        );

        if ($stmt_location !== null
            && $codebase->shouldFixIssueType('MissingOverrideAttribute', $location->file_path, $suppressed_issues)
        ) {
            $idx = $stmt_location->getSelectionBounds()[0];
            FileManipulationBuffer::add($stmt_location->file_path, [
                new FileManipulation($idx, $idx, "#[\\Override]\n", true),
            ]);
        }
    }

    /**
     * Whether a public or protected constant of the same name, other than this one, is in a parent class or an
     * interface
     *
     * @psalm-capabilities read-props
     */
    private static function redeclaresConstant(
        ClassLikeStorage $class_storage,
        string $const_name,
        ?ClassConstantStorage $const_storage,
        Codebase $codebase,
    ): bool {
        return !in_array($const_storage, self::getInheritedConstants($class_storage, $const_name, $codebase), true)
            && self::overridesConstant($class_storage, $const_name, $const_storage, $codebase);
    }

    /**
     * The constants of this name in the parent classes and the interfaces
     *
     * @return list<ClassConstantStorage>
     * @psalm-capabilities read-props
     */
    private static function getInheritedConstants(
        ClassLikeStorage $class_storage,
        string $const_name,
        Codebase $codebase,
    ): array {
        $inherited_constants = [];

        foreach ([
            ...$class_storage->parent_classes,
            ...$class_storage->class_implements,
            ...$class_storage->parent_interfaces,
        ] as $ancestor) {
            $inherited = $codebase->classlikes->getStorageFor($ancestor)->constants[$const_name] ?? null;

            if ($inherited !== null) {
                $inherited_constants[] = $inherited;
            }
        }

        return $inherited_constants;
    }

    /**
     * A constant inherited as is (the very same storage) is not redeclared here, so it has nothing to check.
     *
     * @psalm-capabilities read-props
     */
    private static function overridesConstant(
        ClassLikeStorage $class_storage,
        string $const_name,
        ?ClassConstantStorage $const_storage,
        Codebase $codebase,
    ): bool {
        return array_any(
            self::getInheritedConstants($class_storage, $const_name, $codebase),
            static fn(ClassConstantStorage $inherited): bool => $inherited === $const_storage
                || $inherited->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE,
        );
    }

    /**
     * Get the const storage from the parent or interface that this class is overriding.
     *
     * @return array{ClassLikeStorage, ClassConstantStorage}|null
     */
    private static function getOverriddenConstant(
        ClassLikeStorage $class_storage,
        ClassConstantStorage $const_storage,
        string $const_name,
        Codebase $codebase,
    ): ?array {
        $overridden = null;
        $interface_overrides = [];

        foreach ($class_storage->class_implements ?: $class_storage->direct_interface_parents as $interface) {
            $interface_storage = $codebase->classlikes->getStorageFor($interface);
            $interface_const_storage = $interface_storage->constants[$const_name] ?? null;

            if ($interface_storage === null || $interface_const_storage === null) {
                continue;
            }

            if ($const_storage->location
                && $const_storage !== $interface_const_storage
                && StatementsProvider::getPhpVersionIdOfFile($codebase, $const_storage->location->file_path) < 8_01_00
            ) {
                $interface_overrides[strtolower($interface)] = new OverriddenInterfaceConstant(
                    "{$class_storage->name}::{$const_name} cannot override constant from $interface",
                    $const_storage->location,
                    "{$class_storage->name}::{$const_name}",
                );
            }

            if ($overridden !== null
                && $overridden[1] !== $interface_const_storage
                && !isset($overridden[0]->parent_interfaces[strtolower($interface)])
                && !isset($interface_storage->parent_interfaces[strtolower($overridden[0]->name)])
            ) {
                self::reportAmbiguousInheritance(
                    $codebase,
                    $class_storage,
                    $const_storage,
                    $const_name,
                    "$interface and {$overridden[0]->name}",
                );
            }

            $overridden = [$interface_storage, $interface_const_storage];
        }

        foreach ($class_storage->parent_classes as $parent_class) {
            $parent_class_storage = $codebase->classlikes->getStorageFor($parent_class);
            $parent_const_storage = $parent_class_storage->constants[$const_name] ?? null;

            if ($parent_class_storage === null
                || $parent_const_storage === null
                // a private constant isn't inherited
                || $parent_const_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
            ) {
                continue;
            }

            if ($overridden !== null
                && $overridden[1] !== $parent_const_storage
                && !isset($parent_class_storage->class_implements[strtolower($overridden[0]->name)])
            ) {
                self::reportAmbiguousInheritance(
                    $codebase,
                    $class_storage,
                    $const_storage,
                    $const_name,
                    "{$overridden[0]->name} and $parent_class",
                );
            }

            // If the parent is the one with the const that's overriding the interface const, and the parent
            // doesn't implement the interface, it's just an AmbiguousConstantInheritance, not an
            // OverriddenInterfaceConstant
            if ($parent_const_storage === $const_storage) {
                $interface_overrides = array_intersect_key(
                    $interface_overrides,
                    $parent_class_storage->class_implements,
                );
            }

            $overridden = [$parent_class_storage, $parent_const_storage];
            break;
        }

        foreach ($interface_overrides as $issue) {
            IssueBuffer::maybeAdd($issue, $const_storage->suppressed_issues);
        }

        return $overridden;
    }

    /**
     * PHP refuses a constant inherited from two places, unless the class declares its own
     */
    private static function reportAmbiguousInheritance(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        ClassConstantStorage $const_storage,
        string $const_name,
        string $origins,
    ): void {
        if ($const_storage->location === null
            || $codebase->classlikes->getConstantDeclaringStorage($class_storage, $const_name) === $class_storage
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new AmbiguousConstantInheritance(
                "Ambiguous inheritance of {$class_storage->name}::{$const_name} from $origins",
                $const_storage->location,
                "{$class_storage->name}::{$const_name}",
            ),
            $const_storage->suppressed_issues,
        );
    }

    /**
     * The types of an expression used as a class, with the objects that a template and a class-string stand for in
     * place of them
     *
     * @param array<string, array<string, Union>> $template_type_map
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function getObjectsAndNames(Union $type, array $template_type_map): array
    {
        $types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            // the class-string of a template bounded by a union only has one of its classes
            $bound = $atomic_type instanceof TTemplateParamClass
                ? $template_type_map[$atomic_type->param_name][$atomic_type->defining_class] ?? null
                : null;

            if ($bound !== null && !$bound->isSingleAtomic()) {
                $types = [...$types, ...self::getObjectsAndNames($bound, $template_type_map)];
            } elseif ($atomic_type instanceof TDependentGetClass) {
                $types = [...$types, ...self::getObjectsAndNames($atomic_type->as_type, $template_type_map)];
            } elseif ($atomic_type instanceof TTemplateParam && $atomic_type->extra_types === []) {
                $types = [...$types, ...self::getObjectsAndNames($atomic_type->as, $template_type_map)];
            } else {
                $types[] = $atomic_type instanceof TClassString && $atomic_type->as_type !== null
                    ? $atomic_type->as_type
                    : $atomic_type;
            }
        }

        return $types;
    }

    /**
     * The part of an intersection that has the constant, whatever the order of the intersection, and $type when none
     * has it
     *
     * @psalm-capabilities read-props
     */
    private static function getPartWithTheConstant(
        Codebase $codebase,
        TNamedObject $type,
        PhpParser\Node $name,
    ): TNamedObject {
        if ($type->extra_types === []) {
            return $type;
        }

        foreach ([$type, ...array_values($type->extra_types)] as $part) {
            $storage = $part instanceof TNamedObject ? $codebase->classlikes->getStorageFor($part->value) : null;

            if ($part instanceof TNamedObject
                && $storage !== null
                && (!$name instanceof PhpParser\Node\Identifier
                    || isset($storage->constants[$name->name])
                    || isset($storage->enum_cases[$name->name]))
            ) {
                return $part;
            }
        }

        return $type;
    }

    /**
     * Each class the operand may be an object or a name of, or null when a part is unresolved.
     *
     * @return list<array{string, bool, bool}>|null
     * @psalm-capabilities read-props
     */
    private static function getClassesOfAVariable(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr $class,
        PhpParser\Node $name,
        Union $lhs_type,
    ): ?array {
        $lhs_classes = [];

        $template_type_map = $statements_analyzer->getTemplateTypeMap() ?? [];

        foreach (self::getObjectsAndNames($lhs_type, $template_type_map) as $atomic_type) {
            if ($atomic_type instanceof TNamedObject) {
                $atomic_type = self::getPartWithTheConstant($codebase, $atomic_type, $name);
            }

            if ($atomic_type instanceof TNamedObject || $atomic_type instanceof TLiteralClassString) {
                $is_static = $atomic_type instanceof TNamedObject && $atomic_type->is_static;

                $lhs_classes[] = [
                    $atomic_type->value,
                    // `new static()` is of a definite class too, but not of a known one
                    $atomic_type->definite_class && !$is_static,
                    $is_static,
                ];
            } elseif ($atomic_type::class === TLiteralString::class
                && $codebase->config->allow_string_standin_for_class
                && $codebase->classlike_storage_provider->has(ltrim($atomic_type->value, '\\'))
            ) {
                $lhs_classes[] = [ltrim($atomic_type->value, '\\'), true, false];
            } elseif (!$atomic_type instanceof TNull) {
                return null;
            }
        }

        return $lhs_classes;
    }
}
