<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Tests\TestConfig;

final class ImmutableAnnotationAdditionTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'addImmutableNotPureToClassWithPropertiesOnly' => [
                'input' => '<?php
                    abstract class Event {
                        public string $name = "";
                    }',
                'output' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    abstract class Event {
                        public string $name = "";
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addImmutableBeforeTheCommentAfterTheDocblock' => [
                'input' => '<?php
                    /** An event */
                    // phpcs:ignore
                    abstract class Event {
                        public string $name = "";
                    }',
                'output' => '<?php
                    /**
                     * An event
                     *
                     * @psalm-immutable
                     */
                    // phpcs:ignore
                    abstract class Event {
                        public string $name = "";
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addImmutableToClassesOnTheSameLine' => [
                'input' => '<?php
                    abstract class A { public string $name = ""; } abstract class B { public string $name = ""; }',
                'output' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    abstract class A { public string $name = ""; } /**
                     * @psalm-immutable
                     */
                    abstract class B { public string $name = ""; }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addDifferentAnnotationsToClassesOnTheSameLine' => [
                'input' => '<?php
                    abstract class A { public string $name = ""; } final class B { public int $i = 0; public function inc(): void { $this->i++; } }',
                'output' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    abstract class A { public string $name = ""; } /**
                     * @psalm-capabilities read-props|write-this-props|write-refs
                     */
                    final class B { public int $i = 0; public function inc(): void { $this->i++; } }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'dontAddImmutableSuppressedByTheConfig' => [
                'input' => '<?php
                    abstract class Event {
                        public string $name = "";
                    }',
                'output' => '<?php
                    abstract class Event {
                        public string $name = "";
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('MissingImmutableAnnotation', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'dontAddImmutableSuppressedInTheDocblock' => [
                'input' => '<?php
                    /**
                     * @psalm-suppress MissingImmutableAnnotation
                     */
                    abstract class Event {
                        public string $name = "";
                    }',
                'output' => '<?php
                    /**
                     * @psalm-suppress MissingImmutableAnnotation
                     */
                    abstract class Event {
                        public string $name = "";
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'dontAddImmutableWhenMutatedThroughArrayElementReceiver' => [
                'input' => '<?php
                    class A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5(): int {
                            return $this->i + 5;
                        }
                    }

                    /** @param list<A> $arr */
                    function mutate(array $arr, int $idx): void {
                        $arr[$idx]->i = 5;
                    }',
                'output' => '<?php
                    class A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5(): int {
                            return $this->i + 5;
                        }
                    }

                    /** @param list<A> $arr */
                    function mutate(array $arr, int $idx): void {
                        $arr[$idx]->i = 5;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'inheritImmutabilityFromParent' => [
                'input' => '<?php
                    /** @psalm-external-mutation-free */
                    abstract class SomethingImmutable {
                        abstract public function someInteger() : int;
                    }

                    /**
                     * @psalm-suppress ImmutableDependency
                     */
                    class MutableImplementation extends SomethingImmutable {
                        private int $counter = 0;
                        /** @psalm-external-mutation-free */
                        public function someInteger() : int {
                            return ++$this->counter;
                        }
                    }',
                'output' => '<?php
                    /** @psalm-external-mutation-free */
                    abstract class SomethingImmutable {
                        abstract public function someInteger() : int;
                    }

                    /**
                     * @psalm-suppress ImmutableDependency
                     *
                     * @psalm-capabilities read-props|write-this-props|write-refs
                     */
                    class MutableImplementation extends SomethingImmutable {
                        private int $counter = 0;
                        /** @psalm-external-mutation-free */
                        public function someInteger() : int {
                            return ++$this->counter;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addImmutableAnnotationToAClassWithAnAbstractMethodThatReturnsNothing' => [
                'input' => '<?php
                    abstract class Task {
                        public function priority(): int {
                            return 1;
                        }

                        abstract public function run(): void;
                    }',
                'output' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    abstract class Task {
                        public function priority(): int {
                            return 1;
                        }

                        abstract public function run(): void;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addImmutableAnnotation' => [
                'input' => '<?php
                    class A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }',
                'output' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addImmutableAnnotationTrait' => [
                'input' => '<?php
                    trait A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }
                    class B {
                        use A;
                    }',
                'output' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    trait A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }
                    class B {
                        use A;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'noAddImmutableAnnotationTraitUnused' => [
                'input' => '<?php
                    trait A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }',
                'output' => '<?php
                    trait A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'noAddImmutableAnnotationTraitMutable' => [
                'input' => '<?php
                    trait A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function setI(int $i) : void {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            echo "Here";
                            return $this->i + 5;
                        }
                    }
                    final class B {
                        use A;
                    }',
                'output' => '<?php
                    trait A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function setI(int $i) : void {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            echo "Here";
                            return $this->i + 5;
                        }
                    }
                    final class B {
                        use A;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'dontAddClassContractThatASubclassExceeds' => [
                'input' => '<?php
                    abstract class Base {
                        /** @psalm-pure */
                        public function name(): string {
                            return "base";
                        }
                    }

                    final class Child extends Base {
                        public function shout(): void {
                            echo "hello";
                        }
                    }',
                'output' => '<?php
                    abstract class Base {
                        /** @psalm-pure */
                        public function name(): string {
                            return "base";
                        }
                    }

                    final class Child extends Base {
                        public function shout(): void {
                            echo "hello";
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addClassContractCoveringTheSubclasses' => [
                'input' => '<?php
                    class Base {
                        /** @psalm-pure */
                        public function name(): string {
                            return "base";
                        }
                    }

                    final class Child extends Base {
                        private int $count = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function increment(): void {
                            $this->count++;
                        }
                    }',
                'output' => '<?php
                    /**
                     * @psalm-capabilities read-props|write-this-props|write-refs
                     */
                    class Base {
                        /** @psalm-pure */
                        public function name(): string {
                            return "base";
                        }
                    }

                    final class Child extends Base {
                        private int $count = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function increment(): void {
                            $this->count++;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'dontAddClassContractBelowThePurityTemplateBound' => [
                'input' => '<?php
                    /** @psalm-purity-template P */
                    abstract class Handler {
                        /**
                         * @psalm-pure
                         * @psalm-purity-from-template P
                         */
                        abstract public function handle(string $input): string;
                    }',
                'output' => '<?php
                    /** @psalm-purity-template P */
                    abstract class Handler {
                        /**
                         * @psalm-pure
                         * @psalm-purity-from-template P
                         */
                        abstract public function handle(string $input): string;
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addClassContractCoveringThePurityTemplateBound' => [
                'input' => '<?php
                    /**
                     * @psalm-purity-template P <= read-props
                     */
                    abstract class Handler {
                        /**
                         * @psalm-pure
                         * @psalm-purity-from-template P
                         */
                        abstract public function handle(string $input): string;
                    }',
                'output' => '<?php
                    /**
                     * @psalm-purity-template P <= read-props
                     *
                     * @psalm-immutable
                     */
                    abstract class Handler {
                        /**
                         * @psalm-pure
                         * @psalm-purity-from-template P
                         */
                        abstract public function handle(string $input): string;
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addImmutableAnnotationAbstractClass' => [
                'input' => '<?php
                    abstract class A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }',
                'output' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    abstract class A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'noAddImmutableAnnotationInterface' => [
                'input' => '<?php
                    interface A {
                        public function getPlus5(): int;
                    }',
                'output' => '<?php
                    interface A {
                        public function getPlus5(): int;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'noAddImmutableAnnotationEnum' => [
                'input' => '<?php
                    enum A {
                        case A = 1;
                        case B = 2;
                    }',
                'output' => '<?php
                    enum A {
                        case A = 1;
                        case B = 2;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addImmutableAnnotationMutableUnset' => [
                'input' => '<?php
                    final class A {
                        private array $data;
                        public function __construct(array $data) {
                            $this->data = $data;
                        }
                        public function getData() : array {
                            return $this->data;
                        }
                        public function unsetData(string $key) : void {
                            unset($this->data[$key]);
                        }
                    }',
                'output' => '<?php
                    /**
                     * @psalm-capabilities read-props|write-this-props|write-refs
                     */
                    final class A {
                        private array $data;
                        public function __construct(array $data) {
                            $this->data = $data;
                        }
                        public function getData() : array {
                            return $this->data;
                        }
                        public function unsetData(string $key) : void {
                            unset($this->data[$key]);
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addPureAnnotationToFunctionWithExistingDocblock' => [
                'input' => '<?php
                    /**
                     * This is a class
                     * that is cool
                     *
                     * @Foo\Bar
                     */
                    class A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }',
                'output' => '<?php
                    /**
                     * This is a class
                     * that is cool
                     *
                     * @Foo\Bar
                     *
                     * @psalm-immutable
                     */
                    class A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'dontAddPureAnnotationWhenMethodHasImpurity' => [
                'input' => '<?php
                    class A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            echo $this->i;
                            return $this->i + 5;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlus5() {
                            echo $this->i;
                            return $this->i + 5;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addPureAnnotationWhenClassCanHoldMutableData' => [
                'input' => '<?php
                    /**
                     * @psalm-mutable
                     */
                    class B {
                        public int $i = 5;
                    }

                    class A {
                        public B $b;

                        public function __construct(B $b) {
                            $this->b = $b;
                        }

                        public function getPlus5() {
                            return $this->b->i + 5;
                        }
                    }

                    $b = new B();

                    $a = new A($b);

                    echo $a->getPlus5();

                    $b->i = 6;

                    echo $a->getPlus5();',
                'output' => '<?php
                    /**
                     * @psalm-mutable
                     */
                    class B {
                        public int $i = 5;
                    }

                    /**
                     * @psalm-immutable
                     */
                    class A {
                        public B $b;

                        public function __construct(B $b) {
                            $this->b = $b;
                        }

                        public function getPlus5() {
                            return $this->b->i + 5;
                        }
                    }

                    $b = new B();

                    $a = new A($b);

                    echo $a->getPlus5();

                    $b->i = 6;

                    echo $a->getPlus5();',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'doNotAddImmutableWhenInError' => [
                'input' => '<?php
                    class B {
                        public int $i = 5;
                    }

                    $b = new B();
                    $b->i = 6;

                    echo $a->i;',
                'output' => '<?php
                    class B {
                        public int $i = 5;
                    }

                    $b = new B();
                    $b->i = 6;

                    echo $a->i;',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'addPureAnnotationToClassThatExtends' => [
                'input' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class AParent {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function mutate() : void {
                            echo "hello";
                        }
                    }

                    class A extends AParent {
                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }',
                'output' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class AParent {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function mutate() : void {
                            echo "hello";
                        }
                    }

                    /**
                     * @psalm-immutable
                     */
                    class A extends AParent {
                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
            'dontAddPureAnnotationToClassThatExtends' => [

                'input' => '<?php
                    class AParent {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function mutate() : void {
                            echo "hello";
                        }
                    }

                    /** @psalm-mutable */
                    class A extends AParent {
                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }',
                'output' => '<?php
                    class AParent {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function mutate() : void {
                            echo "hello";
                        }
                    }

                    /** @psalm-mutable */
                    class A extends AParent {
                        public function getPlus5() {
                            return $this->i + 5;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['MissingImmutableAnnotation'],
                'safe_types' => true,
            ],
        ];
    }
}
