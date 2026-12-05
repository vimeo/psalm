<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\IssueBuffer;

use function array_map;
use function explode;

final class InheritedConstructorInitializationsTest extends TestCase
{
    public function testReusesTheResultOfASubclassResolvingTheSameNames(): void
    {
        $issues = $this->analyze(
            '<?php
            class Base {
                /** @var string */
                protected $a;
                /** @var string */
                protected $b;
                public function __construct() {
                    $this->configure();
                    $this->helper();
                }
                protected function configure(): void {}
                private function helper(): void {
                    $this->b = "b";
                }
            }
            class Plain1 extends Base {}
            class Plain2 extends Base {
                public function unrelated(): void {}
            }
            class Configured extends Base {
                protected function configure(): void {
                    $this->a = "a";
                }
            }
            class Plain3 extends Base {}',
        );

        $this->assertSame(
            [
                'PropertyNotSetInConstructor:4 Property Base::$a',
                'PropertyNotSetInConstructor:16 Property Plain1::$a',
                'PropertyNotSetInConstructor:17 Property Plain2::$a',
                'PropertyNotSetInConstructor:25 Property Plain3::$a',
            ],
            $issues,
        );

        $this->assertSame(
            2,
            $this->project_analyzer->getCodebase()->analyzer->inherited_constructor_initializations->getReuseCount(),
        );
    }

    public function testDoesNotReuseResultsWithAFileBasedPlugin(): void
    {
        $this->project_analyzer->getConfig()->plugin_paths = [__DIR__ . '/fixtures/plugin.php'];

        $this->analyze(
            '<?php
            class Base {
                /** @var string */
                protected $a;
                public function __construct() {}
            }
            class Plain1 extends Base {}
            class Plain2 extends Base {}',
        );

        $this->assertSame(
            0,
            $this->project_analyzer->getCodebase()->analyzer->inherited_constructor_initializations->getReuseCount(),
        );
    }

    public function testDoesNotReuseTheResultOfASubclassNamedByAnAlias(): void
    {
        $this->analyze(
            '<?php
            namespace Ns;

            use Ns\Parent1 as P;

            abstract class Base {
                /** @var string */
                protected $a;
                public function __construct() {
                    if ($this instanceof P) {
                        $this->a = "a";
                    }
                }
            }
            class Parent1 extends Base {}
            class Other1 extends Base {}
            class Other2 extends Base {}',
        );

        $this->assertSame(
            1,
            $this->project_analyzer->getCodebase()->analyzer->inherited_constructor_initializations->getReuseCount(),
        );
    }

    public function testDoesNotReuseTheResultOfASubclassNamedByAnAliasOfAnotherNamespace(): void
    {
        $this->analyze(
            '<?php
            namespace Other {
                use Other\Unrelated as P;

                class Unrelated {}
            }

            namespace Ns {
                use Ns\Parent1 as P;

                abstract class Base {
                    /** @var string */
                    protected $a;
                    public function __construct() {
                        if ($this instanceof P) {
                            $this->a = "a";
                        }
                    }
                }
                class Parent1 extends Base {}
                class Other1 extends Base {}
                class Other2 extends Base {}
            }',
        );

        $this->assertSame(
            1,
            $this->project_analyzer->getCodebase()->analyzer->inherited_constructor_initializations->getReuseCount(),
        );
    }

    public function testRecordsTheReferencesOfAReusedResult(): void
    {
        $this->project_analyzer->getCodebase()->reportUnusedCode();

        $this->analyze(
            '<?php
            class Base {
                /** @var string */
                protected $a;
                public function __construct() {
                    $this->configure();
                }
                protected function configure(): void {}
            }
            final class Plain1 extends Base {}
            final class Plain2 extends Base {}',
        );

        $codebase = $this->project_analyzer->getCodebase();

        $this->assertSame(
            1,
            $codebase->analyzer->inherited_constructor_initializations->getReuseCount(),
        );

        $referencing_nodes = $codebase->code_use_graph->getReferencingNodes(
            CodeUseGraph::functionLikeNode('plain2::configure'),
        );

        $this->assertArrayHasKey(CodeUseGraph::functionLikeNode('plain2::__construct'), $referencing_nodes);
    }

    public function testRecordsTheMixedMemberNamesOfAReusedResult(): void
    {
        $this->analyze(
            '<?php
            class Base {
                /** @var string */
                protected $a;
                /** @param mixed $handler */
                public function __construct($handler) {
                    /** @psalm-suppress MixedMethodCall */
                    $handler->handle();
                }
            }
            final class Plain1 extends Base {}
            final class Plain2 extends Base {}',
        );

        $codebase = $this->project_analyzer->getCodebase();

        $this->assertSame(
            1,
            $codebase->analyzer->inherited_constructor_initializations->getReuseCount(),
        );

        $this->assertArrayHasKey('plain2::__construct', $codebase->analyzer->getMixedMemberNames()['handle'] ?? []);
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerSubclasses')]
    public function testReportsTheSameIssues(string $code, array $expected_issues): void
    {
        $this->assertSame($expected_issues, $this->analyze($code));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerSubclasses(): iterable
    {
        yield 'hookOverriddenAfterAPlainSubclass' => [
            '<?php
            abstract class Base {
                /** @var string */
                protected $a;
                public function __construct() {
                    $this->configure();
                }
                protected function configure(): void {}
            }
            class Plain extends Base {}
            class Configured extends Base {
                protected function configure(): void {
                    $this->a = "a";
                }
            }
            class Plain2 extends Base {}',
            [
                'PropertyNotSetInConstructor:4 Property Base::$a',
                'PropertyNotSetInConstructor:10 Property Plain::$a',
                'PropertyNotSetInConstructor:16 Property Plain2::$a',
            ],
        ];

        yield 'hookOverriddenBeforeAPlainSubclass' => [
            '<?php
            abstract class Base {
                /** @var string */
                protected $a;
                public function __construct() {
                    $this->configure();
                }
                protected function configure(): void {}
            }
            class Configured extends Base {
                protected function configure(): void {
                    $this->a = "a";
                }
            }
            class Configured2 extends Base {
                protected function configure(): void {
                    $this->a = "a";
                }
            }
            class Plain extends Base {}',
            [
                'PropertyNotSetInConstructor:4 Property Base::$a',
                'PropertyNotSetInConstructor:20 Property Plain::$a',
            ],
        ];

        yield 'hookTakenFromATrait' => [
            '<?php
            trait ConfiguresA {
                protected function configure(): void {
                    $this->a = "a";
                }
            }
            abstract class Base {
                /** @var string */
                protected $a;
                public function __construct() {
                    $this->configure();
                }
                protected function configure(): void {}
            }
            class Plain extends Base {}
            class Configured extends Base {
                use ConfiguresA;
            }
            class Plain2 extends Base {}',
            [
                'PropertyNotSetInConstructor:9 Property Base::$a',
                'PropertyNotSetInConstructor:15 Property Plain::$a',
                'PropertyNotSetInConstructor:19 Property Plain2::$a',
            ],
        ];

        yield 'hookOverriddenByAnIntermediateClass' => [
            '<?php
            abstract class Base {
                /** @var string */
                protected $a;
                /** @var string */
                protected $b;
                public function __construct() {
                    $this->configure();
                }
                protected function configure(): void {
                    $this->b = "b";
                }
            }
            class Plain extends Base {}
            abstract class Mid extends Base {
                protected function configure(): void {
                    $this->a = "a";
                }
            }
            class Leaf1 extends Mid {}
            class Leaf2 extends Mid {}
            class Plain2 extends Base {}',
            [
                'PropertyNotSetInConstructor:4 Property Base::$a',
                'PropertyNotSetInConstructor:14 Property Plain::$a',
                'PropertyNotSetInConstructor:20 Property Leaf1::$b',
                'PropertyNotSetInConstructor:21 Property Leaf2::$b',
                'PropertyNotSetInConstructor:22 Property Plain2::$a',
            ],
        ];

        yield 'staticMethodOverridden' => [
            '<?php
            abstract class Base {
                /** @var string */
                protected $a;
                public function __construct() {
                    if (static::initializes()) {
                        $this->a = "a";
                    } else {
                        return;
                    }
                }
                /** @return bool */
                public static function initializes() {
                    return false;
                }
            }
            class Plain extends Base {}
            class Initializing extends Base {
                /** @return true */
                public static function initializes() {
                    return true;
                }
            }
            class Plain2 extends Base {}',
            [
                'PropertyNotSetInConstructor:4 Property Base::$a',
                'PropertyNotSetInConstructor:17 Property Plain::$a',
                'PropertyNotSetInConstructor:18 Property Initializing::$a',
                'PropertyNotSetInConstructor:24 Property Plain2::$a',
            ],
        ];

        yield 'inheritedUninitialisedProperties' => [
            '<?php
            trait HasOutput {
                /** @var string */
                protected $output;
            }
            abstract class Base {
                use HasOutput;
                /** @var string */
                private $secret;
                /** @var string */
                protected $name;
                public function __construct() {
                    $this->setSecret();
                }
                private function setSecret(): void {
                    $this->secret = "s";
                }
            }
            class A extends Base {}
            class B extends Base {
                /** @var int */
                protected $own;
            }
            class C extends Base {}',
            [
                'PropertyNotSetInConstructor:11 Property Base::$name',
                'PropertyNotSetInConstructor:6 Property Base::$output',
                'PropertyNotSetInConstructor:19 Property A::$name',
                'PropertyNotSetInConstructor:19 Property A::$output',
                'PropertyNotSetInConstructor:22 Property B::$own',
                'PropertyNotSetInConstructor:20 Property B::$name',
                'PropertyNotSetInConstructor:20 Property B::$output',
                'PropertyNotSetInConstructor:24 Property C::$name',
                'PropertyNotSetInConstructor:24 Property C::$output',
            ],
        ];

        yield 'subclassNamedByTheSignatureOfACalledFunction' => [
            '<?php
            function takesParent(Parent1 $p): void {}
            abstract class Base {
                /** @var string */
                protected $a;
                public function __construct() {
                    takesParent($this);
                }
            }
            class Parent1 extends Base {}
            class Other extends Base {}',
            [
                'ArgumentTypeCoercion:7 Argument 1 of takesParent expects Parent1, but parent type Base&static provided',
                'PropertyNotSetInConstructor:5 Property Base::$a',
                'PropertyNotSetInConstructor:10 Property Parent1::$a',
                'InvalidArgument:7 Argument 1 of takesParent expects Parent1, but Other&static provided',
                'PropertyNotSetInConstructor:11 Property Other::$a',
            ],
        ];

        yield 'methodTakenFromAMixinOfTheSubclass' => [
            '<?php
            class Helper {
                public function setUp(): void {}
            }
            abstract class Base {
                /** @var string */
                protected $a;
                public function __construct() {
                    $this->setUp();
                }
            }
            /** @mixin Helper */
            class WithMixin extends Base {}
            class WithoutMixin extends Base {}',
            [
                'UndefinedMethod:9 Method Base::setUp does not exist',
                'PropertyNotSetInConstructor:7 Property Base::$a',
                'PropertyNotSetInConstructor:13 Property WithMixin::$a',
                'PropertyNotSetInConstructor:14 Property WithoutMixin::$a',
            ],
        ];

        yield 'methodCalledByACast' => [
            '<?php
            abstract class Base {
                /** @var "yes" */
                protected $a;
                public function __construct() {
                    $this->a = (string) $this;
                }
            }
            class Valid extends Base {
                /** @return "yes" */
                public function __toString(): string {
                    return "yes";
                }
            }
            class Invalid extends Base {
                /** @return "no" */
                public function __toString(): string {
                    return "no";
                }
            }',
            [
                'InvalidCast:6 Base&static cannot be cast to string',
                'PropertyTypeCoercion:6 $this->a expects \'\'yes\'\',  parent type \'string\' provided',
                'InvalidPropertyAssignmentValue:6 $this->a with declared type \'\'yes\'\' cannot be assigned type \'\'no\'\'',
            ],
        ];

        yield 'propertyRedeclaredBySubclasses' => [
            '<?php
            abstract class Base {
                /** @var string|null */
                protected $signature;
                /** @var string */
                protected $name;
                public function __construct() {
                    if ($this->signature !== null) {
                        $this->name = $this->signature;
                    }
                }
            }
            class A extends Base {
                /** @var string|null */
                protected $signature = "a";
            }
            class B extends Base {
                /** @var string|null */
                protected $signature = "b";
            }
            class C extends Base {
                /** @var string */
                protected $signature = "c";
            }',
            [
                'PropertyNotSetInConstructor:6 Property Base::$name',
                'PropertyNotSetInConstructor:13 Property A::$name',
                'PropertyNotSetInConstructor:17 Property B::$name',
                'NonInvariantDocblockPropertyType:23 Property C::$signature has type string, not invariant with Base::$signature of type null|string',
                'PropertyNotSetInConstructor:21 Property C::$name',
            ],
        ];

        yield 'magicAndPseudoMethods' => [
            '<?php
            abstract class Base {
                /** @var string */
                protected $a;
                public function __construct() {
                    $this->configure();
                }
                protected function configure(): void {}
            }
            class Plain extends Base {}
            /** @method void configure() */
            class Pseudo extends Base {}
            class Magic extends Base {
                /** @param list<mixed> $args */
                public function __call(string $name, array $args): void {}
            }',
            [
                'PropertyNotSetInConstructor:4 Property Base::$a',
                'PropertyNotSetInConstructor:10 Property Plain::$a',
                'PropertyNotSetInConstructor:12 Property Pseudo::$a',
                'PropertyNotSetInConstructor:13 Property Magic::$a',
            ],
        ];

        yield 'constructorOfATraitUsingThisStaticAndAnAbstractMethod' => [
            '<?php
            trait Initializes {
                /** @var string */
                protected $a;
                /** @var string */
                protected $b;
                public function __construct() {
                    $this->init();
                    $this->b = static::name();
                }
                abstract protected function init(): void;
                public static function name(): string {
                    return "n";
                }
            }
            abstract class Base {
                use Initializes;
            }
            class Lazy extends Base {
                protected function init(): void {}
            }
            class Eager extends Base {
                protected function init(): void {
                    $this->a = "a";
                }
            }
            class Lazy2 extends Lazy {}
            class Eager2 extends Eager {}
            class Eager3 extends Eager {}',
            [
                'PropertyNotSetInConstructor:16 Property Base::$a',
                'PropertyNotSetInConstructor:19 Property Lazy::$a',
                'PropertyNotSetInConstructor:22 Property Eager::$a',
                'PropertyNotSetInConstructor:27 Property Lazy2::$a',
                'PropertyNotSetInConstructor:28 Property Eager2::$a',
                'PropertyNotSetInConstructor:29 Property Eager3::$a',
            ],
        ];
    }

    /**
     * @return list<string> each issue as `type:line` and the start of its message
     */
    private function analyze(string $code): array
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context(), false);

        return array_map(
            static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from . ' '
                . explode(' is ', $issue->message, 2)[0],
            IssueBuffer::getIssuesDataForFile($file_path),
        );
    }
}
