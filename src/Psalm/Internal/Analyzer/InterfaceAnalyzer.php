<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Attribute;
use InvalidArgumentException;
use LogicException;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\ClassConstAnalyzer;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\MissingTypeArgumentsChecker;
use Psalm\Internal\TypeVisitor\TypeChecker;
use Psalm\Issue\DeprecatedInterface;
use Psalm\Issue\MismatchingDocblockPropertyType;
use Psalm\Issue\ParseError;
use Psalm\Issue\UndefinedInterface;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Type\Union;
use UnexpectedValueException;

use function strtolower;

/**
 * @internal
 */
final class InterfaceAnalyzer extends ClassLikeAnalyzer
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        PhpParser\Node\Stmt\Interface_ $interface,
        SourceAnalyzer $source,
        string $fq_interface_name,
    ) {
        parent::__construct($interface, $source, $fq_interface_name);
    }

    public function analyze(?Context $global_context = null): void
    {
        if (!$this->class instanceof PhpParser\Node\Stmt\Interface_) {
            throw new LogicException('Something went badly wrong');
        }

        if (!self::isStorageDeclaration($this->storage, $this->class, $this->getFilePath())) {
            return;
        }

        $project_analyzer = $this->file_analyzer->project_analyzer;
        $codebase = $project_analyzer->getCodebase();

        self::registerDocblockSuppressions($this->storage, $this->getFilePath(), $codebase);

        $fq_interface_name = $this->getFQCLN();

        if (!$fq_interface_name) {
            throw new UnexpectedValueException('bad');
        }

        $class_storage = $codebase->classlike_storage_provider->get($fq_interface_name);
        $suppressed_issues = $class_storage->suppressed_issues + $this->getSuppressedIssues();

        if ($this->class->name
            && !self::checkClassLikeName(
                $this,
                'an interface',
                $this->class->name,
                $fq_interface_name,
                $suppressed_issues,
            )
        ) {
            return;
        }

        if ($codebase->alter_code) {
            $codebase->classlikes->handleTemplatesInMigration(
                $codebase,
                $this,
                $this->class->getDocComment(),
                null,
            );
        }

        $this->migrateDeclaration($codebase);

        $class_context = $this->createClassLikeContext($global_context);

        foreach ($this->class->extends as $extended_interface) {
            $extended_interface_name = self::getFQCLNFromNameObject(
                $extended_interface,
                $this->getAliases(),
            );

            $parent_reference_location = new CodeLocation($this, $extended_interface);

            if (self::checkFullyQualifiedClassLikeName(
                $this,
                $extended_interface_name,
                $parent_reference_location,
                $class_context,
                $suppressed_issues,
                new ClassLikeNameOptions(required_at_runtime: true),
            ) === false) {
                continue;
            }

            if ($codebase->alter_code) {
                $codebase->classlikes->handleClassLikeReferenceInMigration(
                    $codebase,
                    $this,
                    $extended_interface,
                    $extended_interface_name,
                    null,
                );
            }

            try {
                $extended_interface_storage = $codebase->classlike_storage_provider->get(
                    $codebase->classlikes->getUnAliasedName($extended_interface_name),
                );
            } catch (InvalidArgumentException) {
                continue;
            }

            $code_location = new CodeLocation(
                $this,
                $extended_interface,
            );

            if (!$extended_interface_storage->is_interface) {
                IssueBuffer::maybeAdd(
                    new UndefinedInterface(
                        $extended_interface_name . ' is not an interface',
                        $code_location,
                        $extended_interface_name,
                    ),
                    $suppressed_issues,
                );
            }

            if ($extended_interface_storage->deprecated
                || $codebase->classlikes->isDeprecatedAlias($extended_interface_name)
            ) {
                IssueBuffer::maybeAdd(
                    new DeprecatedInterface(
                        $extended_interface_name . ' is marked deprecated',
                        $code_location,
                        $extended_interface_name,
                    ),
                    $suppressed_issues,
                );
            }

            ExperimentalCodeUse::checkClass(
                $this,
                $fq_interface_name,
                $extended_interface_storage,
                $code_location,
                $suppressed_issues,
            );

            self::checkInternalInheritance(
                $extended_interface_storage,
                $extended_interface_name,
                $fq_interface_name,
                $code_location,
                $suppressed_issues,
            );

            if ($codebase->store_node_types && $extended_interface_name) {
                $bounds = $parent_reference_location->getSelectionBounds();

                $codebase->analyzer->addOffsetReference(
                    $this->getFilePath(),
                    $bounds[0],
                    $bounds[1],
                    $extended_interface_name,
                );
            }

            $this->checkTemplateParams(
                $extended_interface_storage,
                $code_location,
                $class_storage->template_type_extends_count[strtolower($extended_interface_storage->name)] ?? 0,
            );
        }

        $this->checkInheritors(
            'Interface ' . $fq_interface_name . ' is not an allowed inheritor of parent interface ',
            $class_storage->direct_interface_parents,
            $suppressed_issues,
        );

        $interface_context = new Context($this->getFQCLN());
        $interface_context->in_cli_only_class = $class_context->in_cli_only_class;

        AttributesAnalyzer::analyze(
            $this,
            $interface_context,
            $class_storage,
            $this->class->attrGroups,
            Attribute::TARGET_CLASS,
            $suppressed_issues,
        );

        self::reportDocblockIssues(
            $this,
            $class_storage,
            $suppressed_issues,
        );

        self::checkTemplateNames(
            $this,
            $class_storage,
            new CodeLocation($this, $this->class),
            $suppressed_issues,
        );

        self::checkMixins(
            $this,
            $class_storage,
            new CodeLocation($this, $this->class->name ?? $this->class, null, true),
            $suppressed_issues,
        );

        $member_stmts = [];
        foreach ($this->class->stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\ClassMethod) {
                $method_name_lc = strtolower($stmt->name->name);
                if (!isset($class_storage->methods[$method_name_lc])) {
                    // Storage was overwritten by a different class-like with the same FQCN
                    // (e.g., project declares interface X while vendor has class X).
                    // Skip analysis — DuplicateClass was already emitted during scanning.
                    continue;
                }

                $method_analyzer = new MethodAnalyzer($stmt, $this);

                $type_provider = new NodeDataProvider();

                $method_analyzer->analyze($interface_context, $type_provider);

                if ($stmt->name->name !== '__construct' && $stmt->name->name !== '__destruct') {
                    $actual_method_id = $method_analyzer->getMethodId();

                    ClassAnalyzer::analyzeClassMethodReturnType(
                        $stmt,
                        $method_analyzer,
                        $this,
                        $type_provider,
                        $codebase,
                        $class_storage,
                        $fq_interface_name,
                        $actual_method_id,
                        $actual_method_id,
                        $class_context,
                    );
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Property) {
                if ($codebase->alter_code) {
                    $codebase->classlikes->handleNativeTypeInMigration($codebase, $this, $stmt->type, $class_context);
                }

                // PHP 8.4+ allows interface properties with hooks
                if ($codebase->analysis_php_version_id >= 8_04_00 && $stmt->hooks !== []) {
                    foreach ($stmt->props as $prop) {
                        $this->renameProperty($codebase, $prop);

                        $storage = $class_storage->properties[$prop->name->name] ?? null;

                        if ($storage?->type && $storage->type_location && !$storage->inherited_type) {
                            $this->checkPropertyDocblockType($class_storage, $storage, $prop->name->name);
                            $this->checkPropertyType($class_storage, $storage, $storage->type, $storage->type_location);

                            if ($storage->signature_type
                                && $storage->signature_type_location
                                && $storage->signature_type->getId() !== $storage->type->getId()
                            ) {
                                $this->checkPropertyType(
                                    $class_storage,
                                    $storage,
                                    $storage->signature_type,
                                    $storage->signature_type_location,
                                );
                            }
                        }
                    }

                    continue;
                }

                IssueBuffer::maybeAdd(
                    new ParseError(
                        'Interfaces cannot have properties',
                        new CodeLocation($this, $stmt),
                    ),
                );

                return;
            } elseif ($stmt instanceof PhpParser\Node\Stmt\ClassConst) {
                if ($codebase->alter_code) {
                    $codebase->classlikes->handleNativeTypeInMigration($codebase, $this, $stmt->type, $class_context);
                }

                $member_stmts[] = $stmt;
                AttributesAnalyzer::reportArgumentErrors($this, $stmt->attrGroups, $suppressed_issues);
                self::checkDeprecatedConstantNames(
                    $this,
                    $stmt,
                    $suppressed_issues,
                );

                foreach ($stmt->consts as $const) {
                    $this->renameClassConstant($codebase, $const);
                }
            }
        }

        MethodComparator::comparePseudoMethods($codebase, $class_storage);

        $this->analyzeMemberStatements($member_stmts, $interface_context, null);

        ClassConstAnalyzer::analyze($this->storage, $this->getCodebase());
    }

    /**
     * Checks the docblock type of a property: its intersections and type arguments, and that it fits the native type
     */
    private function checkPropertyDocblockType(
        ClassLikeStorage $class_storage,
        PropertyStorage $property_storage,
        string $property_name,
    ): void {
        $codebase = $this->getCodebase();
        $type = $property_storage->type;
        $location = $property_storage->type_location;
        $suppressed_issues = $property_storage->suppressed_issues
            + $class_storage->suppressed_issues
            + $this->getSuppressedIssues();

        if ($type === null || $location === null) {
            return;
        }

        TypeChecker::checkDeferredIntersections($type, $this, $location, $suppressed_issues);

        MissingTypeArgumentsChecker::check(
            $codebase,
            $type,
            $class_storage->name . '::$' . $property_name,
            $location,
            $suppressed_issues,
        );

        $signature_type = $property_storage->signature_type;

        if ($signature_type === null || $signature_type->getId() === $type->getId()) {
            return;
        }

        $expanded_type = TypeExpander::expandUnion(
            $codebase,
            $type,
            $class_storage->name,
            $class_storage->name,
            null,
        );

        $comparison_result = new TypeComparisonResult();

        if (!UnionTypeComparator::isContainedBy(
            $codebase,
            $expanded_type,
            $signature_type,
            false,
            false,
            $comparison_result,
        ) && !$comparison_result->type_coerced_from_mixed
        ) {
            IssueBuffer::maybeAdd(
                new MismatchingDocblockPropertyType(
                    'Property ' . $class_storage->name . '::$' . $property_name
                        . ' has wrong type \'' . $expanded_type->getId()
                        . '\', should be \'' . $signature_type->getId() . '\'',
                    $location,
                ),
                $suppressed_issues,
            );
        }
    }

    /**
     * Checks the classes that the docblock type or the native type of a property names
     */
    private function checkPropertyType(
        ClassLikeStorage $class_storage,
        PropertyStorage $property_storage,
        Union $type,
        CodeLocation $location,
    ): void {
        (new TypeChecker(
            $this,
            $location,
            $property_storage->suppressed_issues + $class_storage->suppressed_issues,
            [],
            false,
        ))->check(TypeExpander::expandUnion(
            $this->getCodebase(),
            $type,
            $class_storage->name,
            $class_storage->name,
            null,
        ));
    }
}
