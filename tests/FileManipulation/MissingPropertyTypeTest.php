<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Tests\TestConfig;

use function array_map;
use function implode;
use function range;

final class MissingPropertyTypeTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'leavePropertiesDeclaredTogetherUntouched' => [
                'input' => '<?php
                    class A {
                        public $v, $w;
                        public $x;

                        public function __construct() {
                            $this->v = 4;
                            $this->w = "hello";
                            $this->x = 5;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public $v, $w;

                        /**
                         * @var int
                         *
                         * @psalm-var 5
                         */
                        public $x;

                        public function __construct() {
                            $this->v = 4;
                            $this->w = "hello";
                            $this->x = 5;
                        }
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addTheTypesOfPropertiesOnTheSameLine' => [
                'input' => '<?php
                    class A {
                        public $a = 1; public $b = "x";
                    }',
                'output' => '<?php
                    class A {
                        public int $a = 1; public string $b = "x";
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addTheDocblocksOfPropertiesOnTheSameLine' => [
                'input' => '<?php
                    class A {
                        public $z;
                        public $a = 1; public $b = "x";
                    }',
                'output' => '<?php
                    class A {
                        public $z;

                        /**
                         * @var int
                         *
                         * @psalm-var 1
                         */
                        public $a = 1; /**
                         * @var string
                         *
                         * @psalm-var \'x\'
                         */
                        public $b = "x";
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addMissingUnionType56' => [
                'input' => '<?php
                    class A {
                        public $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            } else {
                                $this->v = "hello";
                            }
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @var int|string
                         *
                         * @psalm-var \'hello\'|4
                         */
                        public $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            } else {
                                $this->v = "hello";
                            }
                        }
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addAnArrayOfItsValuesForABigDefault' => [
                'input' => '<?php
                    class A {
                        public $tags = [' . implode(', ', array_map(static fn(int $i): string => "\"t$i\" => $i", range(0, 100))) . '];

                        public function reset(): void {
                            $this->tags = null;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @var int[]|null
                         *
                         * @psalm-var array<string, int>|null
                         */
                        public ?array $tags = [' . implode(', ', array_map(static fn(int $i): string => "\"t$i\" => $i", range(0, 100))) . '];

                        public function reset(): void {
                            $this->tags = null;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addAnArrayOfItsValuesForABigDefault56' => [
                'input' => '<?php
                    class A {
                        public $tags = [' . implode(', ', array_map(static fn(int $i): string => "\"t$i\" => $i", range(0, 100))) . '];

                        public function reset(): void {
                            $this->tags = null;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @var int[]|null
                         *
                         * @psalm-var array<string, int>|null
                         */
                        public $tags = [' . implode(', ', array_map(static fn(int $i): string => "\"t$i\" => $i", range(0, 100))) . '];

                        public function reset(): void {
                            $this->tags = null;
                        }
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyADocblockForABigArrayFromADocblock' => [
                'input' => '<?php
                    class A {
                        public $tags;

                        /** @param array{' . implode(', ', array_map(static fn(int $i): string => "t$i: int", range(0, 100))) . '} $tags */
                        public function __construct($tags) {
                            $this->tags = $tags;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @var int[]
                         *
                         * @psalm-var array<string, int>
                         */
                        public $tags;

                        /** @param array{' . implode(', ', array_map(static fn(int $i): string => "t$i: int", range(0, 100))) . '} $tags */
                        public function __construct($tags) {
                            $this->tags = $tags;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'dontAddMissingPropertyTypeSuppressedByTheConfig' => [
                'input' => '<?php
                    class A {
                        public $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            } else {
                                $this->v = "hello";
                            }
                        }
                    }',
                'output' => '<?php
                    class A {
                        public $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            } else {
                                $this->v = "hello";
                            }
                        }
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('MissingPropertyType', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'addMissingTypeWithTheBoundOfAConditionalParam80' => [
                'input' => '<?php
                    class A {
                        public $v;

                        public function __construct() {
                            $this->v = [];
                        }

                        /**
                         * @param list<int> $values
                         * @return ($values is non-empty-list ? true : bool)
                         */
                        public function set(array $values): bool {
                            $this->v = $values;
                            return $values !== [];
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @var int[]
                         *
                         * @psalm-var list<int>
                         */
                        public array $v;

                        public function __construct() {
                            $this->v = [];
                        }

                        /**
                         * @param list<int> $values
                         * @return ($values is non-empty-list ? true : bool)
                         */
                        public function set(array $values): bool {
                            $this->v = $values;
                            return $values !== [];
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => false,
            ],
            'addMissingTypeWithTheBoundOfTheUnderscorePurity80' => [
                'input' => '<?php
                    class A {
                        public $f;

                        /**
                         * @param Closure[_](): int $f
                         */
                        public function __construct(Closure $f) {
                            $this->f = $f;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @var Closure
                         *
                         * @psalm-var Closure[impure]():int
                         */
                        public $f;

                        /**
                         * @param Closure[_](): int $f
                         */
                        public function __construct(Closure $f) {
                            $this->f = $f;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => false,
            ],
            'dontAddMixedTypeOfAConditionalParam80' => [
                'input' => '<?php
                    class A {
                        public $v;

                        /**
                         * @return ($x is int ? true : bool)
                         */
                        public function set(mixed $x): bool {
                            $this->v = $x;
                            return is_int($x);
                        }
                    }',
                'output' => '<?php
                    class A {
                        public $v;

                        /**
                         * @return ($x is int ? true : bool)
                         */
                        public function set(mixed $x): bool {
                            $this->v = $x;
                            return is_int($x);
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => false,
            ],
            'addMissingNullableType56' => [
                'input' => '<?php
                    class A {
                        public $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            }
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @var int|null
                         *
                         * @psalm-var 4|null
                         */
                        public $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            }
                        }
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addMissingNullableTypeNoDefault74' => [
                'input' => '<?php
                    class A {
                        public $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            }
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @var int|null
                         *
                         * @psalm-var 4|null
                         */
                        public $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            }
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addMissingNullableTypeWithDefault74' => [
                'input' => '<?php
                    class A {
                        public $v = null;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            }
                        }
                    }',
                'output' => '<?php
                    class A {
                        public ?int $v = null;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            }
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addMissingUnionTypeSetInBranches74' => [
                'input' => '<?php
                    class A {
                        public $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            } else {
                                $this->v = "hello";
                            }
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @var int|string
                         *
                         * @psalm-var \'hello\'|4
                         */
                        public $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            } else {
                                $this->v = "hello";
                            }
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addMissingIntTypeSetInBranches74' => [
                'input' => '<?php
                    class A {
                        public $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            } else {
                                $this->v = 20;
                            }
                        }
                    }',
                'output' => '<?php
                    class A {
                        public int $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = 4;
                            } else {
                                $this->v = 20;
                            }
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addMissingTrueTypeSetInBranches82' => [
                'input' => '<?php
                    class A {
                        public $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = true;
                            } else {
                                $this->v = null;
                            }
                        }
                    }',
                'output' => '<?php
                    class A {
                        public true|null $v;

                        public function __construct() {
                            if (rand(0, 1)) {
                                $this->v = true;
                            } else {
                                $this->v = null;
                            }
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addMissingDocblockTypesSpacedProperly' => [
                'input' => '<?php
                    class A {
                        public $u;
                        public $v;

                        public function __construct(int $i, int $j) {
                            $this->u = $i;
                            $this->v = $j;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @var int
                         */
                        public $u;

                        /**
                         * @var int
                         */
                        public $v;

                        public function __construct(int $i, int $j) {
                            $this->u = $i;
                            $this->v = $j;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addMissingDocblockTypeBeforeTheCommentAfterTheDocblock' => [
                'input' => '<?php
                    class A {
                        /** The number */
                        // phpcs:ignore
                        public $u;

                        public function __construct(int $i) {
                            $this->u = $i;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * The number
                         *
                         * @var int
                         */
                        // phpcs:ignore
                        public $u;

                        public function __construct(int $i) {
                            $this->u = $i;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addMissingTypehintsSpacedProperly' => [
                'input' => '<?php
                    class A {
                        public $u;
                        public $v;

                        public function __construct(int $i, int $j) {
                            $this->u = $i;
                            $this->v = $j;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public int $u;
                        public int $v;

                        public function __construct(int $i, int $j) {
                            $this->u = $i;
                            $this->v = $j;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addMissingTypehintWithDefault' => [
                'input' => '<?php
                    class A {
                        public $u = false;

                        public function bar() {
                            $this->u = true;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public bool $u = false;

                        public function bar() {
                            $this->u = true;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblocksOfPropertiesAnAncestorDeclares' => [
                'input' => '<?php
                    interface HasSize {
                        public $size { get; set; }
                    }
                    trait HasHeight {
                        protected $height;
                    }
                    abstract class Shape implements HasSize {
                        use HasHeight;

                        protected $width;
                    }
                    abstract class Box extends Shape {}
                    final class Crate extends Box {
                        public $size = 1;
                        protected $height = 2;
                        protected $width = 3;
                    }
                    final class CrateException extends Exception {
                        protected $code = 4;
                        protected $message = "none";
                    }',
                'output' => '<?php
                    interface HasSize {
                        public $size { get; set; }
                    }
                    trait HasHeight {
                        protected $height;
                    }
                    abstract class Shape implements HasSize {
                        use HasHeight;

                        protected $width;
                    }
                    abstract class Box extends Shape {}
                    final class Crate extends Box {
                        /**
                         * @var int
                         */
                        public $size = 1;

                        /**
                         * @var int
                         */
                        protected $height = 2;

                        /**
                         * @var int
                         */
                        protected $width = 3;
                    }
                    final class CrateException extends Exception {
                        /**
                         * @var int
                         */
                        protected $code = 4;

                        /**
                         * @var string
                         */
                        protected $message = "none";
                    }',
                'php_version' => '8.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addTheTypesOfPropertiesPrivateInAnAncestor' => [
                'input' => '<?php
                    trait HasHeight {
                        private $height;
                    }
                    abstract class Shape {
                        use HasHeight;

                        private $width;
                    }
                    final class Box extends Shape {
                        public $height = 2;
                        protected $width = 3;
                    }',
                'output' => '<?php
                    trait HasHeight {
                        private $height;
                    }
                    abstract class Shape {
                        use HasHeight;

                        private $width;
                    }
                    final class Box extends Shape {
                        public int $height = 2;
                        protected int $width = 3;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblocksOfPropertiesADescendantDeclares' => [
                'input' => '<?php
                    interface HasDepth {
                        public $depth { get; set; }
                    }
                    class Shape {
                        public $height = 1;
                        protected $width = 2;
                        public $depth = 3;
                    }
                    abstract class Box extends Shape {}
                    final class Cube extends Box implements HasDepth {}
                    trait HasHeight {
                        public $height;
                    }
                    final class Crate extends Box {
                        use HasHeight;
                    }
                    final class Chest extends Box {
                        protected $width;
                    }',
                'output' => '<?php
                    interface HasDepth {
                        public $depth { get; set; }
                    }
                    class Shape {
                        /**
                         * @var int
                         */
                        public $height = 1;

                        /**
                         * @var int
                         */
                        protected $width = 2;

                        /**
                         * @var int
                         */
                        public $depth = 3;
                    }
                    abstract class Box extends Shape {}
                    final class Cube extends Box implements HasDepth {}
                    trait HasHeight {
                        public $height;
                    }
                    final class Crate extends Box {
                        use HasHeight;
                    }
                    final class Chest extends Box {
                        protected $width;
                    }',
                'php_version' => '8.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    // the taint analysis has the descendants of a class listed
                    $config->run_taint_analysis = false;
                },
            ],
            'addTheTypesOfPropertiesNoDescendantRedeclares' => [
                'input' => '<?php
                    class Shape {
                        public $height = 1;
                        private $width = 2;
                    }
                    final class Box extends Shape {
                        protected $width;
                    }',
                'output' => '<?php
                    class Shape {
                        public int $height = 1;
                        private int $width = 2;
                    }
                    final class Box extends Shape {
                        protected $width;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addMissingTypeWithAnEnumCaseDefault' => [
                'input' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                    }

                    class A {
                        public $suit = Suit::Hearts;

                        public function change(): void {
                            $this->suit = Suit::Spades;
                        }
                    }',
                'output' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                    }

                    class A {
                        /**
                         * @var Suit::Hearts|Suit::Spades
                         */
                        public Suit $suit = Suit::Hearts;

                        public function change(): void {
                            $this->suit = Suit::Spades;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'dontAddMissingPropertyTypeInTrait' => [
                'input' => '<?php
                    trait T {
                        public $u;
                    }
                    class A {
                        use T;

                        public function bar() {
                            $this->u = 5;
                        }
                    }',
                'output' => '<?php
                    trait T {
                        public $u;
                    }
                    class A {
                        use T;

                        public function bar() {
                            $this->u = 5;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'doNotAddCallablePropertyTypes' => [
                'input' => <<<'PHP'
                    <?php
                    class A {
                        public $u;
                        public $v;

                        public function __construct(?callable $u, callable $v) {
                            $this->u = $u;
                            $this->v = $v;
                        }
                    }
                PHP,
                'output' => <<<'PHP'
                    <?php
                    class A {
                        /**
                         * @var callable|null
                         *
                         * @psalm-var callable[impure]|null
                         */
                        public $u;

                        /**
                         * @var callable
                         *
                         * @psalm-var callable[impure]
                         */
                        public $v;

                        public function __construct(?callable $u, callable $v) {
                            $this->u = $u;
                            $this->v = $v;
                        }
                    }
                PHP,
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addClosurePropertyType' => [
                'input' => <<<'PHP'
                    <?php
                    class A {
                        public $u;
                        public function __construct(Closure $u) {
                            $this->u = $u;
                        }
                    }
                PHP,
                'output' => <<<'PHP'
                    <?php
                    class A {
                        public Closure $u;
                        public function __construct(Closure $u) {
                            $this->u = $u;
                        }
                    }
                PHP,
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
        ];
    }
}
