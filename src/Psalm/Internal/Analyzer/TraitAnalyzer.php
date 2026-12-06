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
use Psalm\Type;

use function assert;

/**
 * @internal
 */
final class TraitAnalyzer extends ClassLikeAnalyzer
{
    /**
     * @param ?string $parent_fq_class_name the parent of the class using the trait, which `parent` stands for in it
     * @psalm-mutation-free
     */
    public function __construct(
        Trait_ $class,
        SourceAnalyzer $source,
        string $fq_class_name,
        private readonly Aliases $aliases,
        ?string $parent_fq_class_name = null,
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
        assert($stmt->name !== null);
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

        ClassLikeAnalyzer::checkDeprecatedName($statements_analyzer, 'a trait', $stmt->name, $suppressed_issues);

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

        self::checkMixins(
            $statements_analyzer,
            $storage,
            new CodeLocation($statements_analyzer, $stmt->name, null, true),
            $storage->suppressed_issues + $statements_analyzer->getSuppressedIssues(),
        );
    }
}
