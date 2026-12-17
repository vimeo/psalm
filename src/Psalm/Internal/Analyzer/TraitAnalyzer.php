<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Attribute;
use Override;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\Trait_;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Union;

/**
 * @internal
 */
final class TraitAnalyzer extends ClassLikeAnalyzer
{
    /** @var array<string, array<string, Union>> */
    private array $using_class_template_types = [];

    /**
     * @param ?string $parent_fq_class_name the parent of the class using the trait, which `parent` stands for in it
     * @param ?string $using_fq_class_name the class using the trait, whose templates are in scope in it
     * @psalm-mutation-free
     */
    public function __construct(
        Trait_ $class,
        SourceAnalyzer $source,
        string $fq_class_name,
        private readonly Aliases $aliases,
        ?string $parent_fq_class_name = null,
        ?string $using_fq_class_name = null,
    ) {
        $this->parent_fq_class_name = $parent_fq_class_name;
        $this->source = $source;
        $this->file_path = $source->getFilePath();
        $this->file_name = $source->getFileName();
        $this->file_analyzer = $source->getFileAnalyzer();
        $this->class = $class;
        $this->fq_class_name = $fq_class_name;
        $codebase = $source->getCodebase();
        $this->storage = $codebase->classlike_storage_provider->get($fq_class_name);

        if ($using_fq_class_name !== null) {
            $this->using_class_template_types
                = $codebase->classlike_storage_provider->get($using_fq_class_name)->template_types ?? [];
        }
    }

    /**
     * @psalm-mutation-free
     * @return array<string, array<string, Union>>
     */
    public function getUsingClassTemplateTypes(): array
    {
        return $this->using_class_template_types;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getNamespace(): ?string
    {
        return $this->aliases->namespace;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getAliases(): Aliases
    {
        return $this->aliases;
    }

    /**
     * @return array<lowercase-string, string>
     * @psalm-pure
     */
    #[Override]
    public function getAliasedClassesFlipped(): array
    {
        return [];
    }

    /**
     * @return array<string, string>
     * @psalm-pure
     */
    #[Override]
    public function getAliasedClassesFlippedReplaceable(): array
    {
        return [];
    }

    public static function analyze(StatementsAnalyzer $statements_analyzer, Trait_ $stmt, Context $context): void
    {
        $codebase = $statements_analyzer->getCodebase();

        $fq_trait_name = Type::getFQCLNFromString($stmt->name->name, $statements_analyzer->getAliases());

        if (!$codebase->classlike_storage_provider->has($fq_trait_name)) {
            return;
        }

        $storage = $codebase->classlike_storage_provider->get($fq_trait_name);

        if (!ClassLikeAnalyzer::isStorageDeclaration($storage, $stmt, $statements_analyzer->getFilePath())) {
            return;
        }

        ClassLikeAnalyzer::registerDocblockSuppressions($storage, $statements_analyzer->getFilePath(), $codebase);

        $suppressed_issues = $storage->suppressed_issues + $statements_analyzer->getSuppressedIssues();

        if ($codebase->config->restricted_capabilities !== Capabilities::NONE) {
            ClassLikeAnalyzer::checkCapabilityRestriction(
                $codebase->config,
                $storage,
                $statements_analyzer->getFilePath(),
                $suppressed_issues,
            );
        }

        if (!self::checkClassLikeName(
            $statements_analyzer,
            'a trait',
            $stmt->name,
            $fq_trait_name,
            $suppressed_issues,
        )) {
            return;
        }

        foreach ($stmt->stmts as $trait_stmt) {
            if ($trait_stmt instanceof ClassConst) {
                ClassLikeAnalyzer::checkDeprecatedConstantNames($statements_analyzer, $trait_stmt, $suppressed_issues);
            }
        }

        AttributesAnalyzer::analyze(
            $statements_analyzer,
            $context,
            $storage,
            $stmt->attrGroups,
            Attribute::TARGET_CLASS,
            $storage->suppressed_issues + $statements_analyzer->getSuppressedIssues(),
        );

        self::reportDocblockIssues(
            $statements_analyzer,
            $storage,
            $storage->suppressed_issues + $statements_analyzer->getSuppressedIssues(),
        );

        ClassAnalyzer::checkPropertiesOfUsedTraits($statements_analyzer, $storage);
        self::checkTemplateNames(
            $statements_analyzer,
            $storage,
            new CodeLocation($statements_analyzer, $stmt),
            $storage->suppressed_issues + $statements_analyzer->getSuppressedIssues(),
        );

        self::checkMixins(
            $statements_analyzer,
            $storage,
            new CodeLocation($statements_analyzer, $stmt->name, null, true),
            $storage->suppressed_issues + $statements_analyzer->getSuppressedIssues(),
        );
    }
}
