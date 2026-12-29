<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ExtensionRequirementTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->addFile(
            'base.php',
            '<?php
                namespace ExtensionRequirements\Base;

                class MyBaseClass { }
            ',
        );

        $this->addFile(
            'trait.php',
            '<?php
                namespace ExtensionRequirements\Trait;

                use ExtensionRequirements\Base\MyBaseClass as MyAliasedBaseClass;

                /** @psalm-require-extends MyAliasedBaseClass */
                trait ImposesExtensionRequirements { }
            ',
        );

        $this->addFile(
            'phpstan_trait.php',
            '<?php
                namespace ExtensionRequirements\Trait;

                use ExtensionRequirements\Base\MyBaseClass as MyAliasedBaseClass;

                /** @phpstan-require-extends MyAliasedBaseClass */
                trait ImposesPhpstanExtensionRequirements { }
            ',
        );

        $this->addFile(
            'generic_wider_trait.php',
            '<?php
                namespace ExtensionRequirements\Generic;

                /** @psalm-require-extends GenericBase<int|string> */
                trait ImposesWiderGenericExtensionRequirement { }
            ',
        );

        $this->addFile(
            'generic_covariant_trait.php',
            '<?php
                namespace ExtensionRequirements\Generic;

                /** @template-covariant T */
                class CovariantBase { }

                /** @psalm-require-extends CovariantBase<int|string> */
                trait ImposesCovariantExtensionRequirement { }
            ',
        );

        $this->addFile(
            'generic_trait.php',
            '<?php
                namespace ExtensionRequirements\Generic;

                /** @template T */
                class GenericBase { }

                /**
                 * @template T
                 * @psalm-require-extends GenericBase<T>
                 */
                trait ImposesGenericExtensionRequirement { }
            ',
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'extendsBaseClass' => [
                'code' => '<?php
                    use ExtensionRequirements\Base\MyBaseClass;
                    use ExtensionRequirements\Trait\ImposesExtensionRequirements;

                    class Valid extends MyBaseClass {
                        use ImposesExtensionRequirements;
                    }
                ',
            ],
            'extendsBaseClassWithPhpstanTag' => [
                'code' => '<?php
                    use ExtensionRequirements\Base\MyBaseClass;
                    use ExtensionRequirements\Trait\ImposesPhpstanExtensionRequirements;

                    class Valid extends MyBaseClass {
                        use ImposesPhpstanExtensionRequirements;
                    }
                ',
            ],
            'extendsBaseClassRequiredWithADescription' => [
                'code' => '<?php
                    use ExtensionRequirements\Base\MyBaseClass;

                    /** @psalm-require-extends MyBaseClass for its constructor */
                    trait ImposesDescribedRequirement { }

                    class Valid extends MyBaseClass {
                        use ImposesDescribedRequirement;
                    }
                ',
            ],
            'requiredClassUsesTheTraitItself' => [
                'code' => '<?php
                    /** @psalm-require-extends Model */
                    trait SavesItself {
                        public function saveTwice(): void {
                            $this->save();
                            $this->save();
                        }
                    }

                    class Model {
                        use SavesItself;

                        public function save(): void {}
                    }

                    /**
                     * @template T
                     * @psalm-require-extends Box<T>
                     */
                    trait Opens {}

                    /** @template T */
                    class Box {
                        /** @use Opens<T> */
                        use Opens;
                    }
                ',
            ],
            'requiredClassNamedInAnotherCase' => [
                'code' => '<?php
                    /** @psalm-require-extends model */
                    trait Saves {}

                    class Model {
                        use Saves;
                    }

                    class Post extends Model {
                        use Saves;
                    }
                ',
            ],
            'interfaceRequirementGivesTheMembersOfTheRequiredClass' => [
                'code' => '<?php
                    abstract class Model {
                        public int $id = 0;

                        public function save(): bool {
                            return true;
                        }
                    }

                    /** @psalm-require-extends Model */
                    interface SoftDeletes {}

                    interface Archivable extends SoftDeletes {}

                    final class Post extends Model implements Archivable {}

                    function delete(SoftDeletes $model): bool {
                        $model->id = 0;
                        return $model->save();
                    }

                    function archive(Archivable $model): int {
                        return $model->id;
                    }

                    /**
                     * @template T of SoftDeletes
                     * @param T $model
                     */
                    function restore(SoftDeletes $model): bool {
                        return $model->save();
                    }

                    function maybeDelete(object $o): bool {
                        return $o instanceof SoftDeletes && $o->save();
                    }

                    $saved = delete(new Post());',
                'assertions' => [
                    '$saved===' => 'bool',
                ],
            ],
            'interfaceInheritingSeveralRequirementsGivesTheMembersOfTheMostSpecificClass' => [
                'code' => '<?php
                    abstract class Model {}

                    abstract class User extends Model {
                        public string $email = "";

                        public function notify(): int {
                            return 1;
                        }
                    }

                    /** @psalm-require-extends Model */
                    interface SoftDeletes {}

                    /** @psalm-require-extends User */
                    interface Notifiable {}

                    interface Both extends SoftDeletes, Notifiable {}

                    /** @psalm-require-extends Model */
                    interface Own extends Notifiable {}

                    function both(Both $b): int {
                        $b->email = "a";
                        return $b->notify();
                    }

                    function own(Own $o): int {
                        $o->email = "a";
                        return $o->notify();
                    }',
            ],
            'propertyOfAMixinOfAnInterfaceThatRequiresAClassIsReadFromTheMixin' => [
                'code' => '<?php
                    abstract class Model {
                        public int $id = 0;
                    }

                    final class Builder {
                        public string $table = "";
                    }

                    /**
                     * @mixin Builder
                     * @psalm-require-extends Model
                     */
                    interface Queryable {}

                    function table(Queryable $q): string {
                        return $q->table;
                    }

                    function id(Queryable $q): int {
                        return $q->id;
                    }

                    function writtenByHand(Queryable&Model $q): string {
                        return $q->table;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'interfaceRequirementMetThroughAParentClass' => [
                'code' => '<?php
                    abstract class Model {}

                    abstract class Entity extends Model {}

                    /** @psalm-require-extends Model */
                    interface SoftDeletes {}

                    abstract class SoftDeletingEntity extends Entity implements SoftDeletes {}

                    final class Post extends SoftDeletingEntity {}

                    final class Model2 extends Model implements SoftDeletes {}',
            ],
            'genericRequirementWithTheSameTypeArgument' => [
                'code' => '<?php
                    use ExtensionRequirements\Generic\GenericBase;
                    use ExtensionRequirements\Generic\ImposesGenericExtensionRequirement;

                    /** @extends GenericBase<string> */
                    class Valid extends GenericBase {
                        /** @use ImposesGenericExtensionRequirement<string> */
                        use ImposesGenericExtensionRequirement;
                    }
                ',
            ],
            'genericRequirementKeepsTheTypeOfTheTemplateOfTheTrait' => [
                'code' => '<?php
                    /** @template T */
                    class A {
                        /** @param T $a */
                        public function __construct(protected readonly mixed $a) {}
                    }

                    /**
                     * @template T
                     * @psalm-require-extends A<T>
                     */
                    trait C {
                        /** @return T */
                        public function a() {
                            return $this->a;
                        }
                    }

                    /**
                     * @template T
                     * @extends A<T>
                     */
                    class B extends A {
                        /** @use C<T> */
                        use C;
                    }

                    /** @var B<string> $b */
                    $b = new B("x");
                    $result = $b->a();
                ',
                'assertions' => [
                    '$result' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'genericRequirementOfACovariantTemplateWithAWiderTypeArgument' => [
                'code' => '<?php
                    use ExtensionRequirements\Generic\CovariantBase;
                    use ExtensionRequirements\Generic\ImposesCovariantExtensionRequirement;

                    /** @extends CovariantBase<int> */
                    class Valid extends CovariantBase {
                        use ImposesCovariantExtensionRequirement;
                    }
                ',
            ],
            'extendsGenericBaseClass' => [
                'code' => '<?php
                    use ExtensionRequirements\Generic\GenericBase;
                    use ExtensionRequirements\Generic\ImposesGenericExtensionRequirement;

                    /**
                     * @template T
                     * @extends GenericBase<T>
                     */
                    class Valid extends GenericBase {
                        /** @use ImposesGenericExtensionRequirement<T> */
                        use ImposesGenericExtensionRequirement;
                    }
                ',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'extendsBaseClass' => [
                'code' => '<?php
                    use ExtensionRequirements\Trait\ImposesExtensionRequirements;

                    class Invalid {
                        use ImposesExtensionRequirements;
                    }
                ',
                'error_message' => 'requires using class to extend',
            ],
            'extendsBaseClassWithPhpstanTag' => [
                'code' => '<?php
                    use ExtensionRequirements\Trait\ImposesPhpstanExtensionRequirements;

                    class Invalid {
                        use ImposesPhpstanExtensionRequirements;
                    }
                ',
                'error_message' => 'requires using class to extend',
            ],
            'genericRequirementWithAnotherTypeArgument' => [
                'code' => '<?php
                    use ExtensionRequirements\Generic\GenericBase;
                    use ExtensionRequirements\Generic\ImposesGenericExtensionRequirement;

                    /** @extends GenericBase<string> */
                    class Invalid extends GenericBase {
                        /** @use ImposesGenericExtensionRequirement<int> */
                        use ImposesGenericExtensionRequirement;
                    }
                ',
                'error_message' => 'requires using class to extend ExtensionRequirements\Generic\GenericBase',
            ],
            'requiredClassUsesTheTraitWithAnotherTypeArgument' => [
                'code' => '<?php
                    /**
                     * @template U
                     * @psalm-require-extends Box<U>
                     */
                    trait Opens {}

                    /** @template T */
                    class Box {
                        /** @use Opens<int> */
                        use Opens;
                    }
                ',
                'error_message' => 'Opens requires using class to extend Box, but Box does not',
            ],
            'genericRequirementOfAnInvariantTemplateWithAWiderTypeArgument' => [
                'code' => '<?php
                    use ExtensionRequirements\Generic\GenericBase;
                    use ExtensionRequirements\Generic\ImposesWiderGenericExtensionRequirement;

                    /** @extends GenericBase<int> */
                    class Invalid extends GenericBase {
                        use ImposesWiderGenericExtensionRequirement;
                    }
                ',
                'error_message' => 'requires using class to extend ExtensionRequirements\Generic\GenericBase',
            ],
            'doesNotExtendGenericBaseClass' => [
                'code' => '<?php
                    use ExtensionRequirements\Generic\ImposesGenericExtensionRequirement;

                    /** @template T */
                    class Invalid {
                        /** @use ImposesGenericExtensionRequirement<T> */
                        use ImposesGenericExtensionRequirement;
                    }
                ',
                'error_message' => 'requires using class to extend ExtensionRequirements\Generic\GenericBase',
            ],
            'classImplementingAnInterfaceThatRequiresAClassItDoesNotExtend' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @psalm-require-extends Model */
                    interface SoftDeletes {}

                    final class Invalid implements SoftDeletes {}',
                'error_message' => 'ExtensionRequirementViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33 -'
                    . ' SoftDeletes requires implementing class to extend Model, but Invalid does not',
            ],
            'classImplementingAChildOfAnInterfaceThatRequiresAClassItDoesNotExtend' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @psalm-require-extends Model */
                    interface SoftDeletes {}

                    interface Archivable extends SoftDeletes {}

                    abstract class Invalid implements Archivable {}',
                'error_message' => 'ExtensionRequirementViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36 -'
                    . ' SoftDeletes requires implementing class to extend Model, but Invalid does not',
            ],
            'protectedPropertyOfTheClassAnInterfaceRequiresIsInaccessible' => [
                'code' => '<?php
                    abstract class Model {
                        protected int $id = 0;
                    }

                    /** @psalm-require-extends Model */
                    interface SoftDeletes {}

                    function delete(SoftDeletes $model): int {
                        return $model->id;
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'unparseableExtensionRequirementIsAnIssue' => [
                'code' => '<?php
                    /** @psalm-require-extends SomeBase< */
                    trait T {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:27 -'
                    . ' No generic params provided for type in docblock for T',
            ],
        ];
    }
}
