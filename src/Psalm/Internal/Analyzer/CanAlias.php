<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Override;
use PhpParser;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\FileManipulation;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Issue\InvalidClass;
use Psalm\Issue\ReservedWord;
use Psalm\IssueBuffer;

use function strtolower;

/**
 * @psalm-mutable
 * @internal
 */
trait CanAlias
{
    /**
     * @var array<lowercase-string, string>
     */
    private array $aliased_classes = [];

    /**
     * @var array<lowercase-string, string>
     */
    private array $aliased_classes_flipped = [];

    /**
     * @var array<lowercase-string, string>
     */
    private array $aliased_classes_flipped_replaceable = [];

    /**
     * @var array<lowercase-string, non-empty-string>
     */
    private array $aliased_functions = [];

    /**
     * @var array<string, string>
     */
    private array $aliased_constants = [];

    /** the aliases above, built again when a `use` changes them */
    private Aliases $aliases;

    public function visitUse(PhpParser\Node\Stmt\Use_ $stmt): void
    {
        $codebase = $this->getCodebase();

        foreach ($stmt->uses as $use) {
            $use_path = $use->name->toString();
            $use_alias = $use->alias->name ?? $use->name->getLast();
            $use_alias_lc = strtolower($use_alias);
            $use_type = $use->type !== PhpParser\Node\Stmt\Use_::TYPE_UNKNOWN ? $use->type : $stmt->type;

            $this->checkDeprecatedAlias($use, $use_alias, $use_type);

            switch ($use_type) {
                case PhpParser\Node\Stmt\Use_::TYPE_FUNCTION:
                    $this->aliased_functions[$use_alias_lc] = $use_path;
                    break;

                case PhpParser\Node\Stmt\Use_::TYPE_CONSTANT:
                    $this->aliased_constants[$use_alias] = $use_path;
                    break;

                case PhpParser\Node\Stmt\Use_::TYPE_NORMAL:
                    $use_path_lc = strtolower($use_path);

                    if ($codebase->store_node_types) {
                        $codebase->analyzer->addOffsetReference(
                            $this->getFilePath(),
                            (int) $use->getAttribute('startFilePos'),
                            (int) $use->getAttribute('endFilePos'),
                            $use_path,
                        );
                    }
                    if ($codebase->collect_locations) {
                        // register the path
                        $location = new CodeLocation($this, $use);
                        \Psalm\Internal\UnitLog::$unit === null
                            || \Psalm\Internal\UnitLog::add('names', 'use', [$use_path_lc, $location]);
                        $codebase->use_referencing_locations[$use_path_lc][$location->getHash()] = $location;
                    }

                    if ($codebase->alter_code) {
                        if (isset($codebase->class_transforms[$use_path_lc])) {
                            $new_fq_class_name = $codebase->class_transforms[$use_path_lc];

                            $file_manipulations = [];

                            $file_manipulations[] = new FileManipulation(
                                (int) $use->getAttribute('startFilePos'),
                                (int) $use->getAttribute('endFilePos') + 1,
                                $new_fq_class_name . ($use->alias ? ' as ' . $use_alias : ''),
                            );

                            FileManipulationBuffer::add($this->getFilePath(), $file_manipulations);
                        }

                        $this->aliased_classes_flipped_replaceable[$use_path_lc] = $use_alias;
                    }

                    $this->checkCasingOfUsedClassLike($use_path, $use);

                    $this->aliased_classes[$use_alias_lc] = $use_path;
                    $this->aliased_classes_flipped[$use_path_lc] = $use_alias;
                    break;
            }
        }

        $this->refreshAliases();
    }

    /**
     * The name a `use` statement gives is the one its alias stands for everywhere in the file: its casing is
     * reported here, once, and not where the alias is used (see ClassLikeAnalyzer)
     */
    private function checkCasingOfUsedClassLike(string $use_path, PhpParser\Node\UseItem $use): void
    {
        $classlikes = $this->getCodebase()->classlikes;

        if (($classlikes->classExists($use_path) && !$classlikes->classHasCorrectCasing($use_path))
            || ($classlikes->interfaceExists($use_path) && !$classlikes->interfaceHasCorrectCasing($use_path))
            || ($classlikes->enumExists($use_path) && !$classlikes->enumHasCorrectCasing($use_path))
        ) {
            IssueBuffer::maybeAdd(
                new InvalidClass(
                    'Class, interface or enum ' . $use_path . ' has wrong casing',
                    new CodeLocation($this, $use->name),
                    $use_path,
                ),
                $this->getSuppressedIssues(),
            );
        }
    }

    private function checkDeprecatedAlias(PhpParser\Node\UseItem $use, string $alias, int $type): void
    {
        $message = PhpDeprecations::getUseAliasMessage($alias, $type === PhpParser\Node\Stmt\Use_::TYPE_FUNCTION);

        if ($message !== null) {
            IssueBuffer::maybeAdd(
                new ReservedWord($message, new CodeLocation($this, $use->alias ?? $use), $alias),
                $this->getSuppressedIssues(),
            );
        }
    }

    public function visitGroupUse(PhpParser\Node\Stmt\GroupUse $stmt): void
    {
        $use_prefix = $stmt->prefix->toString();

        $codebase = $this->getCodebase();

        foreach ($stmt->uses as $use) {
            $use_path = $use_prefix . '\\' . $use->name->toString();
            $use_alias = $use->alias->name ?? $use->name->getLast();
            $use_type = $use->type !== PhpParser\Node\Stmt\Use_::TYPE_UNKNOWN ? $use->type : $stmt->type;

            $this->checkDeprecatedAlias($use, $use_alias, $use_type);

            switch ($use_type) {
                case PhpParser\Node\Stmt\Use_::TYPE_FUNCTION:
                    $this->aliased_functions[strtolower($use_alias)] = $use_path;
                    break;

                case PhpParser\Node\Stmt\Use_::TYPE_CONSTANT:
                    $this->aliased_constants[$use_alias] = $use_path;
                    break;

                case PhpParser\Node\Stmt\Use_::TYPE_NORMAL:
                    if ($codebase->collect_locations) {
                        // register the path
                        $location = new CodeLocation($this, $use);
                        \Psalm\Internal\UnitLog::$unit === null
                            || \Psalm\Internal\UnitLog::add('names', 'use', [strtolower($use_path), $location]);
                        $codebase->use_referencing_locations[strtolower($use_path)][$location->getHash()] = $location;
                    }

                    $this->checkCasingOfUsedClassLike($use_path, $use);

                    $this->aliased_classes[strtolower($use_alias)] = $use_path;
                    $this->aliased_classes_flipped[strtolower($use_path)] = $use_alias;
                    break;
            }
        }

        $this->refreshAliases();
    }

    /**
     * @psalm-mutation-free
     * @return array<lowercase-string, string>
     */
    #[Override]
    public function getAliasedClassesFlipped(): array
    {
        return $this->aliased_classes_flipped;
    }

    /**
     * @psalm-mutation-free
     * @return array<string, string>
     */
    #[Override]
    public function getAliasedClassesFlippedReplaceable(): array
    {
        return $this->aliased_classes_flipped_replaceable;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getAliases(): Aliases
    {
        return $this->aliases;
    }

    /** @psalm-capabilities read-props|write-this-props|write-refs */
    private function refreshAliases(): void
    {
        $this->aliases = new Aliases(
            $this->getNamespace(),
            $this->aliased_classes,
            $this->aliased_functions,
            $this->aliased_constants,
        );
    }
}
