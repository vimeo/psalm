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
            'addADefaultOfNullToAPropertyOfAClassWithoutConstructor74' => [
                'input' => '<?php
                    final class Service {
                        private $cache;

                        public function get(): object {
                            if ($this->cache === null) {
                                $this->cache = new stdClass();
                            }

                            return $this->cache;
                        }
                    }',
                'output' => '<?php
                    final class Service {
                        private ?stdClass $cache = null;

                        public function get(): object {
                            if ($this->cache === null) {
                                $this->cache = new stdClass();
                            }

                            return $this->cache;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addTheNullOfAPropertyOfAClassWithoutConstructorToItsDocblock56' => [
                'input' => '<?php
                    final class Service {
                        private $cache;

                        public function get(): object {
                            if ($this->cache === null) {
                                $this->cache = new stdClass();
                            }

                            return $this->cache;
                        }
                    }',
                'output' => '<?php
                    final class Service {
                        /**
                         * @var null|stdClass
                         */
                        private $cache;

                        public function get(): object {
                            if ($this->cache === null) {
                                $this->cache = new stdClass();
                            }

                            return $this->cache;
                        }
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addADefaultOfNullToAStaticProperty' => [
                'input' => '<?php
                    final class Init {
                        private static $loader;
                        private static $count;

                        public function __construct() {
                            self::$count = 1;
                        }

                        public static function getLoader(): object {
                            if (null !== self::$loader) {
                                return self::$loader;
                            }

                            return self::$loader = new stdClass();
                        }
                    }',
                'output' => '<?php
                    final class Init {
                        private static ?stdClass $loader = null;
                        private static ?int $count = null;

                        public function __construct() {
                            self::$count = 1;
                        }

                        public static function getLoader(): object {
                            if (null !== self::$loader) {
                                return self::$loader;
                            }

                            return self::$loader = new stdClass();
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addADefaultOfNullToThePropertiesTheConstructorMayReadOrLeaveUnset' => [
                'input' => '<?php
                    final class Service {
                        private $read;
                        private $read_by_method;
                        private $left;
                        private $checked;
                        private $set;

                        public function __construct(bool $stop) {
                            if ($this->read === null) {
                                $this->read = 1;
                            }

                            $this->setUp();
                            $this->checked = isset($this->checked) ? 3 : 4;
                            $this->set = 5;

                            if ($stop) {
                                return;
                            }

                            $this->left = 6;
                        }

                        private function setUp(): void {
                            if ($this->read_by_method === null) {
                                $this->read_by_method = 2;
                            }
                        }
                    }',
                'output' => '<?php
                    final class Service {
                        private ?int $read = null;
                        private ?int $read_by_method = null;
                        private ?int $left = null;
                        private int $checked;
                        private int $set;

                        public function __construct(bool $stop) {
                            if ($this->read === null) {
                                $this->read = 1;
                            }

                            $this->setUp();
                            $this->checked = isset($this->checked) ? 3 : 4;
                            $this->set = 5;

                            if ($stop) {
                                return;
                            }

                            $this->left = 6;
                        }

                        private function setUp(): void {
                            if ($this->read_by_method === null) {
                                $this->read_by_method = 2;
                            }
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addADefaultOfNullToThePropertiesAMethodOfAnotherClassLikeReadsFirst' => [
                'input' => '<?php
                    class Box {
                        public function __construct() {
                            $this->setUp();
                        }

                        protected function setUp(): void {}
                    }
                    final class Crate extends Box {
                        private $depth;
                        private $weight;

                        protected function setUp(): void {
                            $this->weight = 1;
                            echo $this->depth === null ? "first" : $this->weight;
                            $this->depth = 2;
                        }
                    }
                    trait ReadsWidth {
                        private function readWidth(): void {
                            echo $this->width === null ? "first" : "";
                        }
                    }
                    final class Shape {
                        use ReadsWidth;

                        private $width;
                        private $height;

                        public function __construct() {
                            $this->height = 3;
                            $this->readWidth();
                            $this->width = 4;
                        }
                    }
                    trait ReadsSizeInConstructor {
                        public function __construct() {
                            echo $this->size === null ? "first" : "";
                            $this->setSize();
                        }
                    }
                    final class Parcel {
                        use ReadsSizeInConstructor;

                        private $size;

                        private function setSize(): void {
                            $this->size = 5;
                        }
                    }',
                'output' => '<?php
                    class Box {
                        public function __construct() {
                            $this->setUp();
                        }

                        protected function setUp(): void {}
                    }
                    final class Crate extends Box {
                        private ?int $depth = null;
                        private int $weight;

                        protected function setUp(): void {
                            $this->weight = 1;
                            echo $this->depth === null ? "first" : $this->weight;
                            $this->depth = 2;
                        }
                    }
                    trait ReadsWidth {
                        private function readWidth(): void {
                            echo $this->width === null ? "first" : "";
                        }
                    }
                    final class Shape {
                        use ReadsWidth;

                        private ?int $width = null;
                        private int $height;

                        public function __construct() {
                            $this->height = 3;
                            $this->readWidth();
                            $this->width = 4;
                        }
                    }
                    trait ReadsSizeInConstructor {
                        public function __construct() {
                            echo $this->size === null ? "first" : "";
                            $this->setSize();
                        }
                    }
                    final class Parcel {
                        use ReadsSizeInConstructor;

                        private ?int $size = null;

                        private function setSize(): void {
                            $this->size = 5;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addADefaultOfNullToThePropertiesUnsetWhenTheConstructorRunsCodeThatMayReadThem' => [
                'input' => '<?php
                    class Service {
                        private $before;
                        private $after;

                        public function __construct() {
                            $this->before = 1;
                            $this->setUp();
                            $this->after = 2;
                        }

                        public function setUp(): void {
                            echo $this->after === null ? "first" : "";
                        }
                    }
                    final class Listener {
                        private $before;
                        private $after;
                        private $unread;

                        /** @param list<int> $items */
                        public function __construct(array $items) {
                            $this->before = 1;
                            array_map(fn(int $item): bool => $this->before === $item || $this->after === null, $items);
                            $this->after = 2;
                            $this->unread = 3;
                        }
                    }
                    final class Converter {
                        private $read_by_method;
                        private $unread;

                        /** @param list<int> $items */
                        public function __construct(array $items) {
                            array_map(fn(int $item): string => $this->convert($item), $items);
                            $this->read_by_method = 4;
                            $this->unread = 5;
                        }

                        private function convert(int $item): string {
                            return $this->read_by_method === null ? "first" : "";
                        }
                    }
                    class Report {
                        private $title;

                        public function __construct(bool $is_set) {
                            if ($is_set) {
                                $this->title = 1;
                                $this->log();
                            } else {
                                $this->log();
                                $this->title = 2;
                            }
                        }

                        public function log(): void {
                            echo $this->title === null ? "first" : "";
                        }
                    }
                    class Invoice {
                        private $total;

                        public function __construct(bool $is_set) {
                            if ($is_set) {
                                $this->total = 1;
                                $this->log();
                            }

                            $this->log();
                            $this->total = 2;
                        }

                        public function log(): void {
                            echo $this->total === null ? "first" : "";
                        }
                    }
                    class Command {
                        private $name = "";

                        public function setName(string $name): void {
                            $this->name = $name;
                        }
                    }
                    class ListCommand extends Command {
                        private $limit;

                        public function __construct() {
                            $this->setName("list");
                            $this->log();
                            $this->limit = 6;
                        }

                        public function log(): void {
                            echo "log";
                        }

                        public function getLimit(): int {
                            return $this->limit;
                        }
                    }',
                'output' => '<?php
                    class Service {
                        private int $before;
                        private ?int $after = null;

                        public function __construct() {
                            $this->before = 1;
                            $this->setUp();
                            $this->after = 2;
                        }

                        public function setUp(): void {
                            echo $this->after === null ? "first" : "";
                        }
                    }
                    final class Listener {
                        private int $before;
                        private ?int $after = null;
                        private int $unread;

                        /** @param list<int> $items */
                        public function __construct(array $items) {
                            $this->before = 1;
                            array_map(fn(int $item): bool => $this->before === $item || $this->after === null, $items);
                            $this->after = 2;
                            $this->unread = 3;
                        }
                    }
                    final class Converter {
                        private ?int $read_by_method = null;
                        private int $unread;

                        /** @param list<int> $items */
                        public function __construct(array $items) {
                            array_map(fn(int $item): string => $this->convert($item), $items);
                            $this->read_by_method = 4;
                            $this->unread = 5;
                        }

                        private function convert(int $item): string {
                            return $this->read_by_method === null ? "first" : "";
                        }
                    }
                    class Report {
                        private ?int $title = null;

                        public function __construct(bool $is_set) {
                            if ($is_set) {
                                $this->title = 1;
                                $this->log();
                            } else {
                                $this->log();
                                $this->title = 2;
                            }
                        }

                        public function log(): void {
                            echo $this->title === null ? "first" : "";
                        }
                    }
                    class Invoice {
                        private ?int $total = null;

                        public function __construct(bool $is_set) {
                            if ($is_set) {
                                $this->total = 1;
                                $this->log();
                            }

                            $this->log();
                            $this->total = 2;
                        }

                        public function log(): void {
                            echo $this->total === null ? "first" : "";
                        }
                    }
                    class Command {
                        private string $name = "";

                        public function setName(string $name): void {
                            $this->name = $name;
                        }
                    }
                    class ListCommand extends Command {
                        private int $limit;

                        public function __construct() {
                            $this->setName("list");
                            $this->log();
                            $this->limit = 6;
                        }

                        public function log(): void {
                            echo "log";
                        }

                        public function getLimit(): int {
                            return $this->limit;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addADefaultOfNullOnlyWhereTheConstructorThatRunsLeavesThePropertyUnset' => [
                'input' => '<?php
                    abstract class Shape {
                        protected $width;

                        abstract public function __construct();

                        public function setWidth(): void {
                            $this->width = 1;
                        }
                    }
                    class Box {
                        protected $height;

                        public function __construct() {
                            $this->setHeight();
                        }

                        protected function setHeight(): void {
                            $this->height = 2;
                        }
                    }
                    final class Crate extends Box {
                        private $depth;
                        private $weight;

                        protected function setHeight(): void {
                            parent::setHeight();
                            $this->depth = 3;
                        }

                        public function setWeight(): void {
                            $this->weight = 4;
                        }
                    }',
                'output' => '<?php
                    abstract class Shape {
                        protected ?int $width = null;

                        abstract public function __construct();

                        public function setWidth(): void {
                            $this->width = 1;
                        }
                    }
                    class Box {
                        protected int $height;

                        public function __construct() {
                            $this->setHeight();
                        }

                        protected function setHeight(): void {
                            $this->height = 2;
                        }
                    }
                    final class Crate extends Box {
                        private int $depth;
                        private ?int $weight = null;

                        protected function setHeight(): void {
                            parent::setHeight();
                            $this->depth = 3;
                        }

                        public function setWeight(): void {
                            $this->weight = 4;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'dontAddADefaultOfNullWhenPropertyNotSetInConstructorIsSuppressed' => [
                'input' => '<?php
                    final class Service {
                        private $set;
                        private $left;

                        public function __construct() {
                            $this->set = $this->getCount();
                        }

                        public function leave(): void {
                            $this->left = 1;
                        }

                        private function getCount(): int {
                            return 1;
                        }
                    }',
                'output' => '<?php
                    final class Service {
                        private int $set;
                        private ?int $left = null;

                        public function __construct() {
                            $this->set = $this->getCount();
                        }

                        public function leave(): void {
                            $this->left = 1;
                        }

                        private function getCount(): int {
                            return 1;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setCustomErrorLevel('PropertyNotSetInConstructor', TestConfig::REPORT_SUPPRESS);
                    $config->setCustomErrorLevel('MissingConstructor', TestConfig::REPORT_SUPPRESS);
                },
            ],
            'dontAddADefaultOfNullWithoutANativeType' => [
                'input' => '<?php
                    final class Options {
                        public $limit;

                        public function reset(): void {
                            $this->limit = 1.5;
                        }
                    }

                    function change(Options $options): void {
                        $options->limit = "none";
                    }',
                'output' => '<?php
                    final class Options {
                        /**
                         * @var float|null
                         */
                        public $limit;

                        public function reset(): void {
                            $this->limit = 1.5;
                        }
                    }

                    function change(Options $options): void {
                        $options->limit = "none";
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'dontAddNullToTheTypeOfAVirtualProperty' => [
                'input' => '<?php
                    final class Options {
                        private int $value = 0;
                        public $limit {
                            get => $this->value;
                            set(int $limit) {
                                $this->value = $limit;
                            }
                        }

                        public function reset(): void {
                            $this->limit = 1;
                        }
                    }',
                'output' => '<?php
                    final class Options {
                        private int $value = 0;

                        /**
                         * @var int
                         */
                        public $limit {
                            get => $this->value;
                            set(int $limit) {
                                $this->value = $limit;
                            }
                        }

                        public function reset(): void {
                            $this->limit = 1;
                        }
                    }',
                'php_version' => '8.4',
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
                        public bool|null $v;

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
            'addTheTypeBoolForADefaultOfTrueOrFalse' => [
                'input' => '<?php
                    class Options {
                        public $dry = true;
                        public $output = false;

                        public function setOutput(string $output): void {
                            $this->output = $output;
                        }
                    }',
                'output' => '<?php
                    class Options {
                        public bool $dry = true;
                        public string|bool $output = false;

                        public function setOutput(string $output): void {
                            $this->output = $output;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addTheDocblockTypeBoolForADefaultOfTrue' => [
                'input' => '<?php
                    class Options {
                        public $dry = true;
                    }',
                'output' => '<?php
                    class Options {
                        /**
                         * @var bool
                         */
                        public $dry = true;
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblocksOfPropertiesWrittenOutsideTheirClass' => [
                'input' => '<?php
                    interface HasSize {}
                    abstract class Settings {}
                    class Options extends Settings {
                        public $limit = 1;
                        public $offset = 2;
                        public $page = PHP_INT_MAX;
                        public $size = 4;
                        public $order = "asc";
                        public $handler = ArrayObject::class;
                        public $ratio = 1.5;
                        public $path = "a" . PHP_OS;
                        public static $count = 6;
                        public static $total = 7;
                    }
                    final class ChildOptions extends Options implements HasSize {}
                    class_alias(Options::class, "OptionsAlias");

                    /** @param Countable&Options $list */
                    function configure(Options $options, Settings $settings, ChildOptions $child, HasSize $sized, $list): void {
                        $options->limit = "none";
                        $settings->offset = "none";
                        settype($child->page, "string");
                        $sized->size = "none";
                        $list->order = "none";
                        $options->handler = "none";
                        $options->path = "none";
                        $options->ratio = "none";
                        OptionsAlias::$count = "none";
                        settype(ChildOptions::$total, "string");
                    }',
                'output' => '<?php
                    interface HasSize {}
                    abstract class Settings {}
                    class Options extends Settings {
                        /**
                         * @var int
                         */
                        public $limit = 1;

                        /**
                         * @var int
                         */
                        public $offset = 2;

                        /**
                         * @var int
                         */
                        public $page = PHP_INT_MAX;

                        /**
                         * @var int
                         */
                        public $size = 4;

                        /**
                         * @var string
                         */
                        public $order = "asc";

                        /**
                         * @var string
                         */
                        public $handler = ArrayObject::class;

                        /**
                         * @var float
                         */
                        public $ratio = 1.5;

                        /**
                         * @var string
                         */
                        public $path = "a" . PHP_OS;

                        /**
                         * @var int
                         */
                        public static $count = 6;

                        /**
                         * @var int
                         */
                        public static $total = 7;
                    }
                    final class ChildOptions extends Options implements HasSize {}
                    class_alias(Options::class, "OptionsAlias");

                    /** @param Countable&Options $list */
                    function configure(Options $options, Settings $settings, ChildOptions $child, HasSize $sized, $list): void {
                        $options->limit = "none";
                        $settings->offset = "none";
                        settype($child->page, "string");
                        $sized->size = "none";
                        $list->order = "none";
                        $options->handler = "none";
                        $options->path = "none";
                        $options->ratio = "none";
                        OptionsAlias::$count = "none";
                        settype(ChildOptions::$total, "string");
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblocksOfPropertiesOfTheOtherClassesAWriteMayBeTo' => [
                'input' => '<?php
                    final class Options {
                        public static $limit = 1;

                        public static function change(Page|self $object): void {
                            $class = get_class($object);
                            $class::$limit = "none";
                        }
                    }
                    final class Page {
                        public static $limit = 2;
                    }',
                'output' => '<?php
                    final class Options {
                        public static string|int $limit = 1;

                        public static function change(Page|self $object): void {
                            $class = get_class($object);
                            $class::$limit = "none";
                        }
                    }
                    final class Page {
                        /**
                         * @var int
                         */
                        public static $limit = 2;
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblocksOfPropertiesWrittenInAClone' => [
                'input' => '<?php
                    final class Options {
                        public $limit = 1;
                    }
                    final class Page {
                        public $offset = 2;
                    }
                    final class Size {
                        public $width = 3;
                    }

                    /** @param array<string, string> $values */
                    function change($options, Page $page, Size $size, string $name, array $values): array {
                        return [
                            clone($options, ["limit" => "none"]),
                            clone($page, [$name => "none"]),
                            clone($size, $values),
                        ];
                    }',
                'output' => '<?php
                    final class Options {
                        /**
                         * @var int
                         */
                        public $limit = 1;
                    }
                    final class Page {
                        /**
                         * @var int
                         */
                        public $offset = 2;
                    }
                    final class Size {
                        /**
                         * @var int
                         */
                        public $width = 3;
                    }

                    /** @param array<string, string> $values */
                    function change($options, Page $page, Size $size, string $name, array $values): array {
                        return [
                            clone($options, ["limit" => "none"]),
                            clone($page, [$name => "none"]),
                            clone($size, $values),
                        ];
                    }',
                'php_version' => '8.5',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblocksOfPropertiesWrittenOnAnObjectOfAnUnknownClass' => [
                'input' => '<?php
                    final class Options {
                        public $limit = 1;
                        private $offset = 2;

                        public function copyTo($other): void {
                            $other->offset = "none";
                        }
                    }

                    function limit($options): void {
                        $options->limit = "none";
                    }',
                'output' => '<?php
                    final class Options {
                        /**
                         * @var int
                         */
                        public $limit = 1;

                        /**
                         * @var int
                         */
                        private $offset = 2;

                        public function copyTo($other): void {
                            $other->offset = "none";
                        }
                    }

                    function limit($options): void {
                        $options->limit = "none";
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblocksOfPropertiesWrittenUnderAnUnknownName' => [
                'input' => '<?php
                    final class Options {
                        public $limit = 1;
                    }
                    final class Page {
                        public $offset = 2;
                    }
                    final class Size {
                        public $width = 3;
                    }
                    final class Order {
                        private $column = 4;

                        public function set($order, string $name): void {
                            $order->$name = "none";
                        }
                    }

                    function change(Options $options, Page $page, Size $size, string $name): void {
                        $options->$name = "none";
                        $page->{$name}["key"] = "none";
                        settype($size->$name, "string");
                    }',
                'output' => '<?php
                    final class Options {
                        /**
                         * @var int
                         */
                        public $limit = 1;
                    }
                    final class Page {
                        /**
                         * @var int
                         */
                        public $offset = 2;
                    }
                    final class Size {
                        /**
                         * @var int
                         */
                        public $width = 3;
                    }
                    final class Order {
                        /**
                         * @var int
                         */
                        private $column = 4;

                        public function set($order, string $name): void {
                            $order->$name = "none";
                        }
                    }

                    function change(Options $options, Page $page, Size $size, string $name): void {
                        $options->$name = "none";
                        $page->{$name}["key"] = "none";
                        settype($size->$name, "string");
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addTheTypesOfPropertiesOtherWritesCannotBeOf' => [
                'input' => '<?php
                    final class Options {
                        public $limit = 1;
                        protected $offset = 2;
                        private $page = 3;

                        public function next(): void {
                            $this->limit = 4;
                        }
                    }
                    final class Page {
                        public string $limit = "none";

                        public function reset(): void {
                            $this->limit = "";
                        }
                    }

                    interface HasSize {}
                    class Size {
                        public $width = 5;

                        public function reset(): void {
                            if ($this instanceof HasSize) {
                                $this->width = "none";
                            }
                        }
                    }
                    final class ChildSize extends Size implements HasSize {}

                    /** @param Page|false $other_page */
                    function change($object, string $name, ?Page $page, $other_page): void {
                        $page->limit = "";
                        $other_page->limit = "";
                        $object->page = "none";
                        $object->$name = "none";
                    }',
                'output' => '<?php
                    final class Options {
                        public int $limit = 1;
                        protected int $offset = 2;
                        private int $page = 3;

                        public function next(): void {
                            $this->limit = 4;
                        }
                    }
                    final class Page {
                        public string $limit = "none";

                        public function reset(): void {
                            $this->limit = "";
                        }
                    }

                    interface HasSize {}
                    class Size {
                        public string|int $width = 5;

                        public function reset(): void {
                            if ($this instanceof HasSize) {
                                $this->width = "none";
                            }
                        }
                    }
                    final class ChildSize extends Size implements HasSize {}

                    /** @param Page|false $other_page */
                    function change($object, string $name, ?Page $page, $other_page): void {
                        $page->limit = "";
                        $other_page->limit = "";
                        $object->page = "none";
                        $object->$name = "none";
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addTheTypesOfPropertiesTheConstructorOfAParentWrites' => [
                'input' => '<?php
                    class Shape {
                        protected $width;
                        private $height;

                        public function __construct() {
                            $this->width = 1;
                            $this->height = 2;
                        }
                    }
                    final class Box extends Shape {
                        private $height = "none";
                        private int $depth;

                        public function __construct() {
                            parent::__construct();
                            $this->depth = 3;
                        }

                        public function getSize(): string {
                            return $this->height . $this->depth;
                        }
                    }',
                'output' => '<?php
                    class Shape {
                        protected int $width;
                        private int $height;

                        public function __construct() {
                            $this->width = 1;
                            $this->height = 2;
                        }
                    }
                    final class Box extends Shape {
                        private string $height = "none";
                        private int $depth;

                        public function __construct() {
                            parent::__construct();
                            $this->depth = 3;
                        }

                        public function getSize(): string {
                            return $this->height . $this->depth;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addTheTypesTheClassWritesToItsOtherObjectsAndInAClosure' => [
                'input' => '<?php
                    final class Options {
                        private $limit = 1;
                        private $offset = 2;
                        private $page = 3;

                        public static function create(): self {
                            $options = new self();
                            $options->limit = "none";

                            return $options;
                        }

                        public function getReset(): Closure {
                            return function (): void {
                                $this->offset = "none";
                            };
                        }

                        public function withoutPage(): self {
                            return clone($this, ["page" => "none"]);
                        }
                    }
                    interface HasSize {}
                    class Size {
                        public $width = 4;

                        public function copyTo(HasSize&Size $other): void {
                            $other->width = 5;
                        }
                    }
                    final class ChildSize extends Size implements HasSize {}',
                'output' => '<?php
                    final class Options {
                        private string|int $limit = 1;
                        private string|int $offset = 2;
                        private string|int $page = 3;

                        public static function create(): self {
                            $options = new self();
                            $options->limit = "none";

                            return $options;
                        }

                        public function getReset(): Closure {
                            return function (): void {
                                $this->offset = "none";
                            };
                        }

                        public function withoutPage(): self {
                            return clone($this, ["page" => "none"]);
                        }
                    }
                    interface HasSize {}
                    class Size {
                        public int $width = 4;

                        public function copyTo(HasSize&Size $other): void {
                            $other->width = 5;
                        }
                    }
                    final class ChildSize extends Size implements HasSize {}',
                'php_version' => '8.5',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblocksOfPropertiesTheClassHasReferencesTo' => [
                'input' => '<?php
                    final class Options {
                        private $assigned = 1;
                        private static $total = 2;
                        private $bound = 3;
                        private $item = 4;
                        private $unset = 5;
                        private $returned = 6;
                        private $kept = 7;
                        private $value = 8;
                        private $destructured = 9;
                        private $yielded = 10;

                        public function change(string $name, int $value): void {
                            $values = [$value];
                            $assigned = &$this->assigned;
                            $assigned = "none";
                            $total = &self::$total;
                            $total = "none";
                            $this->bound = &$name;
                            $this->call([&$this->item]);
                            unset($this->unset);
                            $this->keep($this->kept);

                            foreach ($values as &$this->value) {
                            }

                            [&$this->destructured] = $values;
                        }

                        public function &getReturned() {
                            return $this->returned;
                        }

                        public function &getYielded(): Generator {
                            yield $this->yielded;
                        }

                        private function call(array $items): void {}

                        private function keep(int &$kept): void {
                            $GLOBALS["kept"] = &$kept;
                        }
                    }
                    final class Page {
                        public $bound = 10;
                    }
                    final class Size {
                        public $width = 11;

                        public function reset(): void {
                            foreach ($this as &$value) {
                                $value = "none";
                            }
                        }
                    }',
                'output' => '<?php
                    final class Options {
                        /**
                         * @var int
                         */
                        private $assigned = 1;

                        /**
                         * @var int
                         */
                        private static $total = 2;

                        /**
                         * @var int
                         */
                        private $bound = 3;

                        /**
                         * @var int
                         */
                        private $item = 4;

                        /**
                         * @var int
                         */
                        private $unset = 5;

                        /**
                         * @var int
                         */
                        private $returned = 6;

                        /**
                         * @var int
                         */
                        private $kept = 7;

                        /**
                         * @var int
                         */
                        private $value = 8;

                        /**
                         * @var int
                         */
                        private $destructured = 9;

                        /**
                         * @var int
                         */
                        private $yielded = 10;

                        public function change(string $name, int $value): void {
                            $values = [$value];
                            $assigned = &$this->assigned;
                            $assigned = "none";
                            $total = &self::$total;
                            $total = "none";
                            $this->bound = &$name;
                            $this->call([&$this->item]);
                            unset($this->unset);
                            $this->keep($this->kept);

                            foreach ($values as &$this->value) {
                            }

                            [&$this->destructured] = $values;
                        }

                        public function &getReturned() {
                            return $this->returned;
                        }

                        public function &getYielded(): Generator {
                            yield $this->yielded;
                        }

                        private function call(array $items): void {}

                        private function keep(int &$kept): void {
                            $GLOBALS["kept"] = &$kept;
                        }
                    }
                    final class Page {
                        public int $bound = 10;
                    }
                    final class Size {
                        /**
                         * @var int
                         */
                        public $width = 11;

                        public function reset(): void {
                            foreach ($this as &$value) {
                                $value = "none";
                            }
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addTheTypesOfPropertiesTheClassHasReferencesToTheItemsOf' => [
                'input' => '<?php
                    final class Options {
                        private $limits = [];
                        private $offset = 1;

                        public function change(): void {
                            $limit = &$this->limits["limit"];
                            $limit = "none";
                            unset($this->limits["limit"]);
                            settype($this->offset, "int");

                            foreach ($this->limits as &$value) {
                                $value = "none";
                            }
                        }
                    }',
                'output' => '<?php
                    final class Options {
                        /**
                         * @var array
                         */
                        private array $limits = [];
                        private int $offset = 1;

                        public function change(): void {
                            $limit = &$this->limits["limit"];
                            $limit = "none";
                            unset($this->limits["limit"]);
                            settype($this->offset, "int");

                            foreach ($this->limits as &$value) {
                                $value = "none";
                            }
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addTheTypesOfPropertiesOfATraversableIteratedByReference' => [
                'input' => '<?php
                    final class Options extends ArrayObject {
                        public $limit = 1;

                        public function reset(): void {
                            foreach ($this as &$value) {
                                $value = "none";
                            }
                        }
                    }',
                'output' => '<?php
                    final class Options extends ArrayObject {
                        public int $limit = 1;

                        public function reset(): void {
                            foreach ($this as &$value) {
                                $value = "none";
                            }
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblockOfAStaticType' => [
                'input' => '<?php
                    class Options {
                        private $parent = null;

                        public function nest(): static {
                            $options = new static();
                            $options->parent = $this;

                            return $options;
                        }
                    }',
                'output' => '<?php
                    class Options {
                        /**
                         * @var null|static
                         */
                        private $parent = null;

                        public function nest(): static {
                            $options = new static();
                            $options->parent = $this;

                            return $options;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblockOfAMissingClass80' => [
                'input' => '<?php
                    final class Form
                    {
                        private $value;

                        public function __construct()
                        {
                            $this->value = new Missing();
                        }
                    }',
                'output' => '<?php
                    final class Form
                    {
                        /**
                         * @var Missing
                         */
                        private $value;

                        public function __construct()
                        {
                            $this->value = new Missing();
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => false,
            ],
            'addTheGeneralDocblockOfAPropertyThatMayHoldAMissingClass80' => [
                'input' => '<?php
                    class Form
                    {
                        public $value = 1;

                        public $inherited = 1;

                        public function __construct(bool $missing)
                        {
                            if ($missing) {
                                $this->value = new Missing();
                                $this->inherited = new Missing();
                            }
                        }
                    }

                    class ChildForm extends Form
                    {
                        public $inherited = 1;
                    }

                    function reset_form(Form $form): void
                    {
                        $form->value = 2;
                    }',
                'output' => '<?php
                    class Form
                    {
                        /**
                         * @var Missing|int
                         */
                        public $value = 1;

                        /**
                         * @var Missing|int
                         */
                        public $inherited = 1;

                        public function __construct(bool $missing)
                        {
                            if ($missing) {
                                $this->value = new Missing();
                                $this->inherited = new Missing();
                            }
                        }
                    }

                    class ChildForm extends Form
                    {
                        /**
                         * @var int
                         */
                        public $inherited = 1;
                    }

                    function reset_form(Form $form): void
                    {
                        $form->value = 2;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => false,
            ],
            'dontAddATypeForTheResultOfACallThatReturnsNothing' => [
                'input' => '<?php
                    final class Options {
                        private $result;
                        private $outcome;
                        private static $last_result;
                        private static $last_outcome;

                        public function run(): void {
                            $this->result = self::reset();
                            self::$last_result = self::reset();
                            $this->outcome = self::fail();
                        }

                        public function runAgain(): void {
                            self::$last_outcome = self::fail();
                        }

                        private static function reset(): void {}

                        private static function fail(): never {
                            throw new Exception();
                        }
                    }',
                'output' => '<?php
                    final class Options {
                        private $result;
                        private $outcome;
                        private static $last_result;
                        private static $last_outcome;

                        public function run(): void {
                            $this->result = self::reset();
                            self::$last_result = self::reset();
                            $this->outcome = self::fail();
                        }

                        public function runAgain(): void {
                            self::$last_outcome = self::fail();
                        }

                        private static function reset(): void {}

                        private static function fail(): never {
                            throw new Exception();
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblocksOfPropertiesTheClassWritesUnderAnUnknownName' => [
                'input' => '<?php
                    final class Options {
                        private $limit = 1;

                        public function set(string $name, string $value): void {
                            $this->$name = $value;
                        }
                    }',
                'output' => '<?php
                    final class Options {
                        /**
                         * @var int
                         */
                        private $limit = 1;

                        public function set(string $name, string $value): void {
                            $this->$name = $value;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblocksOfPropertiesATraitOfTheClassWritesOrDeclares' => [
                'input' => '<?php
                    trait HasLimit {
                        private $limit = 1;
                    }
                    trait HasPaging {
                        use HasLimit;

                        public function reset(): void {
                            $this->offset = "none";
                        }
                    }
                    final class Options {
                        use HasPaging;

                        private $limit = 1;
                        private $offset = 2;
                        private $page = 3;
                    }
                    final class Page {
                        use MissingTrait;

                        private $limit = 1;

                        public function reset(): void {
                            $this->limit = "none";
                        }
                    }',
                'output' => '<?php
                    trait HasLimit {
                        private $limit = 1;
                    }
                    trait HasPaging {
                        use HasLimit;

                        public function reset(): void {
                            $this->offset = "none";
                        }
                    }
                    final class Options {
                        use HasPaging;

                        /**
                         * @var int
                         */
                        private $limit = 1;

                        /**
                         * @var int
                         */
                        private $offset = 2;
                        private int $page = 3;
                    }
                    final class Page {
                        use MissingTrait;

                        /**
                         * @var int
                         */
                        private $limit = 1;

                        public function reset(): void {
                            $this->limit = "none";
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addOnlyTheDocblocksOfPropertiesWithHooks' => [
                'input' => '<?php
                    final class Options {
                        private $page = 1;
                        public $limit = 1 {
                            set($limit) {
                                $this->limit = (int) $limit;
                            }
                        }
                        public $offset {
                            set(string $offset) {
                                $this->page = $offset;
                            }
                        }
                    }',
                'output' => '<?php
                    final class Options {
                        /**
                         * @var int
                         */
                        private $page = 1;

                        /**
                         * @var int
                         */
                        public $limit = 1 {
                            set($limit) {
                                $this->limit = (int) $limit;
                            }
                        }
                        public $offset {
                            set(string $offset) {
                                $this->page = $offset;
                            }
                        }
                    }',
                'php_version' => '8.4',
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
            'addADefaultOfNullWhenAChildConstructorLeavesThePropertyUnset' => [
                'input' => '<?php
                    class Base {
                        protected $cache;

                        public function __construct() {
                            $this->cache = 1;
                        }
                    }
                    class Child extends Base {
                        public function __construct() {}

                        public function get(): int {
                            return $this->cache === null ? 0 : 1;
                        }
                    }
                    class CallsParent extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }
                    class Plain extends Base {}
                    class Mid extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }
                    class Grand extends Mid {}
                    class Other {
                        protected $kept;

                        public function __construct() {
                            $this->kept = 2;
                        }
                    }
                    class OtherChild extends Other {
                        public function __construct() {
                            parent::__construct();
                        }
                    }
                    class OtherPlain extends Other {}',
                'output' => '<?php
                    class Base {
                        protected ?int $cache = null;

                        public function __construct() {
                            $this->cache = 1;
                        }
                    }
                    class Child extends Base {
                        public function __construct() {}

                        public function get(): int {
                            return $this->cache === null ? 0 : 1;
                        }
                    }
                    class CallsParent extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }
                    class Plain extends Base {}
                    class Mid extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }
                    class Grand extends Mid {}
                    class Other {
                        protected int $kept;

                        public function __construct() {
                            $this->kept = 2;
                        }
                    }
                    class OtherChild extends Other {
                        public function __construct() {
                            parent::__construct();
                        }
                    }
                    class OtherPlain extends Other {}',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addADefaultOfNullWhenAGrandchildInheritsAConstructorThatSkipsTheParentOne' => [
                'input' => '<?php
                    abstract class Base {
                        protected $cache;

                        public function __construct() {
                            $this->cache = 1;
                        }
                    }
                    class Mid extends Base {
                        public function __construct() {}
                    }
                    class Grand extends Mid {}',
                'output' => '<?php
                    abstract class Base {
                        protected ?int $cache = null;

                        public function __construct() {
                            $this->cache = 1;
                        }
                    }
                    class Mid extends Base {
                        public function __construct() {}
                    }
                    class Grand extends Mid {}',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addADefaultOfNullWhenATraitConstructorOfAChildLeavesThePropertyUnset' => [
                'input' => '<?php
                    trait EmptyConstructor {
                        public function __construct() {}
                    }
                    trait ParentConstructor {
                        public function __construct() {
                            parent::__construct();
                        }
                    }
                    class Base {
                        protected $cache;
                        protected $other;

                        public function __construct() {
                            $this->cache = 1;
                            $this->other = 2;
                        }
                    }
                    class Child extends Base {
                        use EmptyConstructor;
                    }
                    class Other extends Base {
                        use ParentConstructor;
                    }',
                'output' => '<?php
                    trait EmptyConstructor {
                        public function __construct() {}
                    }
                    trait ParentConstructor {
                        public function __construct() {
                            parent::__construct();
                        }
                    }
                    class Base {
                        protected ?int $cache = null;
                        protected ?int $other = null;

                        public function __construct() {
                            $this->cache = 1;
                            $this->other = 2;
                        }
                    }
                    class Child extends Base {
                        use EmptyConstructor;
                    }
                    class Other extends Base {
                        use ParentConstructor;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addADefaultOfNullWhenAChildInAnotherFileReplacesTheConstructor' => [
                'input' => '<?php
                    class Base {
                        protected $cache;
                        protected $kept;

                        public function __construct() {
                            $this->cache = 1;
                            $this->kept = 2;
                        }
                    }
                    class Kept extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
                'output' => '<?php
                    class Base {
                        protected ?int $cache = null;
                        protected ?int $kept = null;

                        public function __construct() {
                            $this->cache = 1;
                            $this->kept = 2;
                        }
                    }
                    class Kept extends Base {
                        public function __construct() {
                            parent::__construct();
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [
                    'child.php' => '<?php
                    class Child extends Base {
                        public function __construct() {}
                    }',
                ],
            ],
            'addNullToTheDocblockWhenAChildConstructorLeavesThePropertyUnset' => [
                'input' => '<?php
                    class Base {
                        protected $cache;

                        public function __construct() {
                            $this->cache = 1;
                        }
                    }
                    class Child extends Base {
                        public function __construct() {}
                    }',
                'output' => '<?php
                    class Base {
                        /**
                         * @var int|null
                         *
                         * @psalm-var 1|null
                         */
                        protected $cache;

                        public function __construct() {
                            $this->cache = 1;
                        }
                    }
                    class Child extends Base {
                        public function __construct() {}
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addADefaultOfNullWhenAChildConstructorCallsTheParentOneOnlySometimes' => [
                'input' => '<?php
                    class Base {
                        protected $cache;

                        public function __construct() {
                            $this->cache = 1;
                        }
                    }
                    class Child extends Base {
                        public function __construct(bool $load) {
                            if ($load) {
                                parent::__construct();
                            }
                        }
                    }',
                'output' => '<?php
                    class Base {
                        protected ?int $cache = null;

                        public function __construct() {
                            $this->cache = 1;
                        }
                    }
                    class Child extends Base {
                        public function __construct(bool $load) {
                            if ($load) {
                                parent::__construct();
                            }
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
            'addADefaultOfNullWhenAChildConstructorMentionsTheParentCallOnlyInAComment' => [
                'input' => '<?php
                    class Base {
                        protected $cache;

                        public function __construct() {
                            $this->cache = 1;
                        }
                    }
                    class Child extends Base {
                        public function __construct() {
                            // parent::__construct();
                        }
                    }',
                'output' => '<?php
                    class Base {
                        protected ?int $cache = null;

                        public function __construct() {
                            $this->cache = 1;
                        }
                    }
                    class Child extends Base {
                        public function __construct() {
                            // parent::__construct();
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingPropertyType'],
                'safe_types' => true,
            ],
        ];
    }
}
