<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Attribute;
use Override;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\Trait_;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Type;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_keys;
use function array_pop;
use function array_push;
use function strtolower;

/**
 * @internal
 */
final class TraitAnalyzer extends ClassLikeAnalyzer
{
    /**
     * @var array<lowercase-string, array<lowercase-string, string>>|null the classes using each trait, also through
     *                                                                   other traits
     */
    private static ?array $users_of_traits = null;

    /** @var array<string, array<string, Union>> */
    private array $using_class_template_types = [];

    /**
     * @param ?string $parent_fq_class_name the parent of the class using the trait, which `parent` stands for in it
     * @param ?string $using_fq_class_name the class using the trait, that `self` stands for in it and whose templates
     *                                     are in scope in it
     * @psalm-mutation-free
     */
    public function __construct(
        Trait_ $class,
        SourceAnalyzer $source,
        string $fq_class_name,
        private readonly Aliases $aliases,
        ?string $parent_fq_class_name = null,
        public readonly ?string $using_fq_class_name = null,
    ) {
        parent::__construct($class, $source, $fq_class_name);

        $this->parent_fq_class_name = $parent_fq_class_name;

        if ($using_fq_class_name !== null) {
            $this->using_class_template_types
                = $source->getCodebase()->classlike_storage_provider->get($using_fq_class_name)->template_types ?? [];
        }
    }

    /**
     * The analyzer of a trait as part of a class using it, null if the trait was not scanned
     */
    public static function ofClassUsing(
        Codebase $codebase,
        FileAnalyzer $source,
        string $fq_trait_name,
        ?string $parent_fq_class_name,
        string $using_fq_class_name,
    ): ?self {
        $aliases = $codebase->classlike_storage_provider->get($fq_trait_name)->aliases;

        if ($aliases === null) {
            return null;
        }

        $node = $codebase->classlikes->getTraitNode($fq_trait_name);

        return new self($node, $source, $fq_trait_name, $aliases, $parent_fq_class_name, $using_fq_class_name);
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

    /**
     * Whether each part of `$this` is of a class that the class the trait is analysed for can't be, and that another
     * class using the trait is, extends or is extended by: `Invoice` or `Order&Invoice` after
     * `$this instanceof Invoice` in a trait used by `Order` and by `Invoice`, analysed for `Order`
     *
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    public function isOfAnotherUser(Codebase $codebase, Union $this_type, string $self): bool
    {
        foreach ($this_type->getAtomicTypes() as $this_atomic) {
            if (!$this_atomic instanceof TNamedObject) {
                return false;
            }

            $is_of_another_user = false;

            foreach ([$this_atomic, ...$this_atomic->extra_types] as $part) {
                if ($part instanceof TNamedObject
                    && self::isClass($codebase, $part->value)
                    && !self::areRelatedClasses($codebase, $self, $part->value)
                    && $this->isUsedByAClassRelatedTo($codebase, $part->value)
                ) {
                    $is_of_another_user = true;
                    break;
                }
            }

            if (!$is_of_another_user) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a class using the trait is the class, or extends it, or is extended by it: code of the trait for the
     * class runs there
     *
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    public function isUsedByAClassRelatedTo(Codebase $codebase, string $fq_class_name): bool
    {
        foreach (self::getUsers($codebase, $this->getFQCLN()) as $user) {
            if (self::areRelatedClasses($codebase, $user, $fq_class_name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The classes using the trait that aren't instances of the class or interface
     *
     * @return list<string>
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    public function getUsersNotOf(Codebase $codebase, string $fq_class_name): array
    {
        $class_lc = strtolower($fq_class_name);
        $users = [];

        foreach (self::getUsers($codebase, $this->getFQCLN()) as $user_lc => $user) {
            $user_storage = $codebase->classlike_storage_provider->get($user_lc);

            if ($user_lc !== $class_lc
                && !isset($user_storage->parent_classes[$class_lc])
                && !isset($user_storage->class_implements[$class_lc])
            ) {
                $users[] = $user;
            }
        }

        return $users;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isClass(Codebase $codebase, string $fq_class_name): bool
    {
        if (!$codebase->classlike_storage_provider->has($fq_class_name)) {
            return false;
        }

        $storage = $codebase->classlike_storage_provider->get($fq_class_name);

        return !$storage->is_interface && !$storage->is_trait && !$storage->is_enum;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function areRelatedClasses(Codebase $codebase, string $class, string $other_class): bool
    {
        $class_lc = strtolower($class);
        $other_class_lc = strtolower($other_class);

        return $class_lc === $other_class_lc
            || ($codebase->classlike_storage_provider->has($class_lc)
                && isset($codebase->classlike_storage_provider->get($class_lc)->parent_classes[$other_class_lc]))
            || ($codebase->classlike_storage_provider->has($other_class_lc)
                && isset($codebase->classlike_storage_provider->get($other_class_lc)->parent_classes[$class_lc]));
    }

    /**
     * @return array<lowercase-string, string> the classes using the trait, by their lowercase names
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    private static function getUsers(Codebase $codebase, string $trait): array
    {
        if (self::$users_of_traits === null) {
            $users_of_traits = [];

            foreach ($codebase->classlike_storage_provider::getAll() as $storage) {
                if ($storage->is_trait) {
                    continue;
                }

                $queue = array_keys($storage->used_traits);
                $seen = [];

                while (($trait_lc = array_pop($queue)) !== null) {
                    if (isset($seen[$trait_lc])) {
                        continue;
                    }

                    $seen[$trait_lc] = true;
                    $users_of_traits[$trait_lc][strtolower($storage->name)] = $storage->name;

                    if ($codebase->classlike_storage_provider->has($trait_lc)) {
                        array_push(
                            $queue,
                            ...array_keys($codebase->classlike_storage_provider->get($trait_lc)->used_traits),
                        );
                    }
                }
            }

            self::$users_of_traits = $users_of_traits;
        }

        return self::$users_of_traits[strtolower($trait)] ?? [];
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$users_of_traits = null;
    }

    public static function analyze(StatementsAnalyzer $statements_analyzer, Trait_ $stmt, Context $context): void
    {
        $codebase = $statements_analyzer->codebase;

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
            $suppressed_issues,
        );

        self::reportDocblockIssues(
            $statements_analyzer,
            $storage,
            $suppressed_issues,
            $stmt->getTraitUses(),
        );

        ClassAnalyzer::checkPropertiesOfUsedTraits($statements_analyzer, $storage);
        self::checkTemplateNames(
            $statements_analyzer,
            $storage,
            new CodeLocation($statements_analyzer, $stmt),
            $suppressed_issues,
        );

        self::checkMixins(
            $statements_analyzer,
            $storage,
            new CodeLocation($statements_analyzer, $stmt->name, null, true),
            $suppressed_issues,
        );
    }
}
