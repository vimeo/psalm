<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ImplementationRequirementTest extends TestCase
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
                namespace ImplementationRequirements\Base;

                interface A { }
                interface B { }
            ',
        );

        $this->addFile(
            'trait.php',
            '<?php
                namespace ImplementationRequirements\Trait;

                use ImplementationRequirements\Base\A as MyAliasedInterfaceA;
                use ImplementationRequirements\Base\B as MyAliasedInterfaceB;

                /**
                 * @psalm-require-implements MyAliasedInterfaceA
                 * @psalm-require-implements MyAliasedInterfaceB
                 */
                trait ImposesImplementationRequirements { }
            ',
        );

        $this->addFile(
            'phpstan_trait.php',
            '<?php
                namespace ImplementationRequirements\Trait;

                use ImplementationRequirements\Base\A as MyAliasedInterfaceA;
                use ImplementationRequirements\Base\B as MyAliasedInterfaceB;

                /**
                 * @phpstan-require-implements MyAliasedInterfaceA
                 * @phpstan-require-implements MyAliasedInterfaceB
                 */
                trait ImposesPhpstanImplementationRequirements { }
            ',
        );

        $this->addFile(
            'generic_trait.php',
            '<?php
                namespace ImplementationRequirements\Generic;

                /** @template T */
                interface GenericA { }

                /**
                 * @template T
                 * @psalm-require-implements GenericA<T>
                 */
                trait ImposesGenericImplementationRequirement { }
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
            'implementsAllRequirements' => [
                'code' => '<?php
                    use ImplementationRequirements\Base\A;
                    use ImplementationRequirements\Base\B;
                    use ImplementationRequirements\Trait\ImposesImplementationRequirements;

                    class Valid implements A, B {
                        use ImposesImplementationRequirements;
                    }
                ',
            ],
            'implementsRequirementWithADescription' => [
                'code' => '<?php
                    use ImplementationRequirements\Base\A;

                    /** @psalm-require-implements A for its methods */
                    trait ImposesDescribedRequirement { }

                    class Valid implements A {
                        use ImposesDescribedRequirement;
                    }
                ',
            ],
            'implementsGenericRequirement' => [
                'code' => '<?php
                    use ImplementationRequirements\Generic\GenericA;
                    use ImplementationRequirements\Generic\ImposesGenericImplementationRequirement;

                    /**
                     * @template T
                     * @implements GenericA<T>
                     */
                    class Valid implements GenericA {
                        /** @use ImposesGenericImplementationRequirement<T> */
                        use ImposesGenericImplementationRequirement;
                    }
                ',
            ],
            'implementsGenericRequirementWithTheSameTypeArgument' => [
                'code' => '<?php
                    use ImplementationRequirements\Generic\GenericA;
                    use ImplementationRequirements\Generic\ImposesGenericImplementationRequirement;

                    /** @implements GenericA<string> */
                    class Valid implements GenericA {
                        /** @use ImposesGenericImplementationRequirement<string> */
                        use ImposesGenericImplementationRequirement;
                    }
                ',
            ],
            'implementsAllRequirementsWithPhpstanTags' => [
                'code' => '<?php
                    use ImplementationRequirements\Base\A;
                    use ImplementationRequirements\Base\B;
                    use ImplementationRequirements\Trait\ImposesPhpstanImplementationRequirements;

                    class Valid implements A, B {
                        use ImposesPhpstanImplementationRequirements;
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
            'doesNotImplementAnything' => [
                'code' => '<?php
                    use ImplementationRequirements\Trait\ImposesImplementationRequirements;

                    class Invalid {
                        use ImposesImplementationRequirements;
                    }
                ',
                'error_message' => 'requires using class to implement',
            ],
            'onlyImplementsOneRequirement' => [
                'code' => '<?php
                    use ImplementationRequirements\Trait\ImposesImplementationRequirements;
                    use ImplementationRequirements\Base\A;

                    class Invalid implements A {
                        use ImposesImplementationRequirements;
                    }
                ',
                'error_message' => 'requires using class to implement',
            ],
            'doesNotImplementGenericRequirement' => [
                'code' => '<?php
                    use ImplementationRequirements\Generic\ImposesGenericImplementationRequirement;

                    /** @template T */
                    class Invalid {
                        /** @use ImposesGenericImplementationRequirement<T> */
                        use ImposesGenericImplementationRequirement;
                    }
                ',
                'error_message' => 'requires using class to implement ImplementationRequirements\Generic\GenericA',
            ],
            'implementsGenericRequirementWithAnotherTypeArgument' => [
                'code' => '<?php
                    use ImplementationRequirements\Generic\GenericA;
                    use ImplementationRequirements\Generic\ImposesGenericImplementationRequirement;

                    /** @implements GenericA<string> */
                    class Invalid implements GenericA {
                        /** @use ImposesGenericImplementationRequirement<int> */
                        use ImposesGenericImplementationRequirement;
                    }
                ',
                'error_message' => 'requires using class to implement ImplementationRequirements\Generic\GenericA',
            ],
            'onlyImplementsOneRequirementWithPhpstanTags' => [
                'code' => '<?php
                    use ImplementationRequirements\Trait\ImposesPhpstanImplementationRequirements;
                    use ImplementationRequirements\Base\A;

                    class Invalid implements A {
                        use ImposesPhpstanImplementationRequirements;
                    }
                ',
                'error_message' => 'requires using class to implement',
            ],
            'unparseableImplementationRequirementIsAnIssue' => [
                'code' => '<?php
                    /** @psalm-require-implements SomeInterface< */
                    trait T {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:27 -'
                    . ' No generic params provided for type in docblock for T',
            ],
        ];
    }
}
